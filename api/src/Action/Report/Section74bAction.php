<?php

declare(strict_types=1);

namespace MyInvoice\Action\Report;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Tax\BadDebt\Section74bException;
use MyInvoice\Service\Tax\BadDebt\Section74bService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * § 74b ZDPH — korekce odpočtu u neuhrazených závazků dlužníka (audit §2.5).
 *
 *   GET    /api/reports/s74b/preview?year=2026&month=5              — READ-ONLY dry-run náhled korekcí
 *   POST   /api/reports/s74b/record   { year, month, purchase_invoice_ids? } — VĚDOMÉ zaevidování do ledgeru
 *   POST   /api/reports/s74b/external { year, month, purchase_invoice_ids, note? } — opraveno mimo MyÚčto
 *   DELETE /api/reports/s74b/external/{id}                               — vrácení označení mimo MyÚčto
 *
 * Náhled nic nezapisuje ani neúčtuje. Zaevidování zapíše pohyby korekce + auditní stopu
 * a teprve poté se korekce promítne do DPHDP3 (ř. 34 + ř. 40/41) a KH (B.2, zdph_44 podle {@see \MyInvoice\Service\Report\KontrolniHlaseniBuilder::section74bCorrectionCode()}).
 * Bez `purchase_invoice_ids` zaeviduje jen řádky `selected_by_default` (patří do zvoleného
 * období); doklady s lhůtou uplynulou dřív se evidují jen výslovným výběrem. Označení mimo
 * MyÚčto se do přiznání ani KH nepromítá. Zápisové akce nejsou dostupné přes API token
 * ({@see \MyInvoice\Middleware\ApiScopeMiddleware} BEARER_READ_ONLY).
 *
 * ⚠️ Citlivý daňový výstup — pomůcka. Před podáním ověřit s účetní/poradcem.
 */
final class Section74bAction
{
    public function __construct(
        private readonly Section74bService $service,
    ) {}

    /** GET náhled (dry-run) — účetní|admin (reports READ). */
    public function preview(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'reports', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        [$year, $month, $err] = $this->period($request);
        if ($err !== null) {
            return Json::error($response, 'validation_failed', $err, 400);
        }
        try {
            $result = $this->service->previewAging($supplierId, $year, $month);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'build_failed', $e->getMessage(), 500);
        }
        return Json::ok($response, $result);
    }

    /** POST zaevidování období — mění účetní evidenci, proto reports.finalize WRITE. */
    public function record(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.finalize', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $userId = $this->userId($request);

        $body = (array) ($request->getParsedBody() ?? []);
        [$year, $month, $err] = $this->bodyPeriod($body);
        if ($err !== null) {
            return Json::error($response, 'validation_failed', $err, 400);
        }
        $ids = null;
        if (array_key_exists('purchase_invoice_ids', $body)) {
            $ids = self::idList($body['purchase_invoice_ids']);
            if ($ids === null) {
                return Json::error($response, 'validation_failed', 'Seznam purchase_invoice_ids musí obsahovat kladná celá čísla.', 422);
            }
        }
        try {
            $result = $this->service->recordAging($supplierId, $year, $month, $userId, $ids);
        } catch (Section74bException $e) {
            return self::rejected($response, $e);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'build_failed', $e->getMessage(), 500);
        }
        return Json::ok($response, $result);
    }

    /** POST označení vybraných snížení jako provedených mimo MyÚčto — reports.finalize WRITE. */
    public function markExternal(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.finalize', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        [$year, $month, $err] = $this->bodyPeriod($body);
        if ($err !== null) {
            return Json::error($response, 'validation_failed', $err, 400);
        }
        $ids = self::idList($body['purchase_invoice_ids'] ?? null);
        if ($ids === null) {
            return Json::error($response, 'validation_failed', 'Seznam purchase_invoice_ids musí obsahovat kladná celá čísla.', 422);
        }
        $note = $body['note'] ?? null;
        if ($note !== null && !is_string($note)) {
            return Json::error($response, 'validation_failed', 'Neplatný požadavek.', 422);
        }
        try {
            $result = $this->service->markExternal($supplierId, $year, $month, $ids, $note, $this->userId($request));
        } catch (Section74bException $e) {
            return self::rejected($response, $e);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'build_failed', $e->getMessage(), 500);
        }
        return Json::ok($response, $result);
    }

    /** DELETE vrácení označení mimo MyÚčto — reports.finalize WRITE. */
    public function undoExternal(Request $request, Response $response, array $args = []): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.finalize', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return Json::error($response, 'validation_failed', 'Neplatné id.', 400);
        }
        try {
            $result = $this->service->undoExternal(SupplierGuard::currentId($request), $id, $this->userId($request));
        } catch (Section74bException $e) {
            return self::rejected($response, $e);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'build_failed', $e->getMessage(), 500);
        }
        return Json::ok($response, $result);
    }

    private static function rejected(Response $response, Section74bException $e): Response
    {
        return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
    }

    private function userId(Request $request): ?int
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        return (int) ($user['id'] ?? 0) ?: null;
    }

    /**
     * Neprázdný seznam kladných celých čísel (i jako číselné řetězce), jinak null.
     *
     * @return list<int>|null
     */
    private static function idList(mixed $raw): ?array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $v) {
            if (is_int($v)) {
                $id = $v;
            } elseif (is_string($v) && preg_match('/^[1-9][0-9]{0,18}$/', $v) === 1) {
                $id = (int) $v;
            } else {
                return null;
            }
            if ($id <= 0) {
                return null;
            }
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * @param array<string,mixed> $body
     * @return array{0:int,1:int,2:?string} [year, month, error|null]
     */
    private function bodyPeriod(array $body): array
    {
        $year  = (int) ($body['year']  ?? 0);
        $month = (int) ($body['month'] ?? 0);
        if ($month < 1 || $month > 12 || $year < 2020 || $year > 2050) {
            return [0, 0, 'Neplatný rok/měsíc.'];
        }
        return [$year, $month, null];
    }

    /** @return array{0:int,1:int,2:?string} [year, month, error|null] */
    private function period(Request $request): array
    {
        $q = $request->getQueryParams();
        $year  = (int) ($q['year']  ?? date('Y'));
        $month = (int) ($q['month'] ?? date('n'));
        if ($month < 1 || $month > 12 || $year < 2020 || $year > 2050) {
            return [0, 0, 'Neplatný rok/měsíc.'];
        }
        return [$year, $month, null];
    }
}
