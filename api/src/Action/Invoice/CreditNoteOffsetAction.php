<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Zápočet dobropisu proti opravované faktuře (issue #140):
 *
 *   GET    /api/invoices/{id}/credit-note-offset            — zápočty dokladu + zda jde započíst
 *   POST   /api/invoices/{id}/credit-note-offset            — započíst dobropis {id}
 *          tělo (volitelně): target_invoice_id = cílová faktura podle dohody o zápočtu,
 *          offset_on = datum účinnosti dohody (výchozí opravovaná faktura a datum dobropisu)
 *   DELETE /api/invoices/{id}/credit-note-offset            — zrušit zápočty dokladu
 *   (totéž pod /api/purchase-invoices/{id}/credit-note-offset)
 *
 * Při vystavení/přijetí dobropisu se zápočet dělá sám; endpoint slouží dobropisům z doby
 * před touto funkcí a vědomému zrušení (odběratel přesto zaplatil celou fakturu).
 */
final class CreditNoteOffsetAction
{
    /** Srozumitelná hláška k důvodu, proč zápočet nejde (UI má vlastní překlad podle kódu). */
    private const REASON_MESSAGES = [
        'not_credit_note'            => 'Doklad není dobropis.',
        'no_parent'                  => 'Dobropis nemá opravovanou fakturu. Vyberte fakturu, proti které se má započíst.',
        'credit_note_not_open'       => 'Dobropis není otevřený (je uhrazený, vrácený nebo stornovaný).',
        'credit_note_not_negative'   => 'Dobropis má kladnou částku k úhradě. Otočte znaménko položek (záporné množství nebo cena), jinak ho nelze započíst.',
        'already_offset'             => 'Dobropis už je započtený.',
        'parent_not_invoice'         => 'Opravovaný doklad není faktura.',
        'parent_not_open'            => 'Opravovaná faktura už je uhrazená. Dobropis vraťte penězi, nebo ho započtěte proti jiné otevřené faktuře téhož partnera.',
        'parent_remaining_too_low'   => 'Zbytek opravované faktury je nižší než dobropis.',
        'target_not_invoice'         => 'Cílový doklad zápočtu není faktura.',
        'target_not_open'            => 'Cílová faktura není otevřená.',
        'target_partner_mismatch'    => 'Cílová faktura patří jinému partnerovi než dobropis.',
        'target_remaining_too_low'   => 'Zbytek cílové faktury je nižší než dobropis.',
        'currency_mismatch'          => 'Dobropis a faktura mají různou měnu.',
        'exchange_rate_mismatch'     => 'Dobropis a faktura mají různý kurz; v podvojném účetnictví by na saldokontu zůstal kurzový rozdíl.',
        'saldo_account_mismatch'     => 'Dobropis a cílová faktura jsou zaúčtované na různých saldokontních účtech, zápočet bez účetního zápisu by je nevyrovnal.',
        'custom_offset_tax_evidence' => 'V daňové evidenci jde dobropis započíst jen s opravovanou fakturou k datu dobropisu. Zápočet s jinou fakturou je nepeněžní úhrada, kterou peněžní deník zatím neeviduje.',
        'invalid_offset_on'          => 'Datum zápočtu musí být platné datum ve tvaru RRRR-MM-DD.',
        'offset_before_documents'    => 'Datum zápočtu nesmí předcházet datu vystavení dobropisu ani faktury.',
        'period_closed'              => 'Datum zápočtu leží v uzavřeném nebo zamčeném účetním období.',
    ];

    public function __construct(
        private readonly CreditNoteOffsetService $offsets,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function getInvoice(Request $request, Response $response, array $args): Response
    {
        return $this->get($request, $response, 'invoice', (int) ($args['id'] ?? 0));
    }

    public function applyInvoice(Request $request, Response $response, array $args): Response
    {
        return $this->apply($request, $response, 'invoice', (int) ($args['id'] ?? 0));
    }

    public function revertInvoice(Request $request, Response $response, array $args): Response
    {
        return $this->revert($request, $response, 'invoice', (int) ($args['id'] ?? 0));
    }

    public function getPurchase(Request $request, Response $response, array $args): Response
    {
        return $this->get($request, $response, 'purchase_invoice', (int) ($args['id'] ?? 0));
    }

    public function applyPurchase(Request $request, Response $response, array $args): Response
    {
        return $this->apply($request, $response, 'purchase_invoice', (int) ($args['id'] ?? 0));
    }

    public function revertPurchase(Request $request, Response $response, array $args): Response
    {
        return $this->revert($request, $response, 'purchase_invoice', (int) ($args['id'] ?? 0));
    }

    private function get(Request $request, Response $response, string $docType, int $id): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId === 0 || $id <= 0) {
            return Json::error($response, 'invalid_id', 'Neplatné ID', 400);
        }
        return Json::ok($response, $this->offsets->forDocument($supplierId, $docType, $id));
    }

    private function apply(Request $request, Response $response, string $docType, int $id): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId === 0 || $id <= 0) {
            return Json::error($response, 'invalid_id', 'Neplatné ID', 400);
        }
        $userId = $this->userId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $rawTarget = $body['target_invoice_id'] ?? null;
        if ($rawTarget !== null && $rawTarget !== '' && (!is_numeric($rawTarget) || (int) $rawTarget <= 0)) {
            return Json::error($response, 'credit_note_offset_invalid_target', 'Neplatná cílová faktura zápočtu.', 422);
        }
        $targetId = $rawTarget === null || $rawTarget === '' ? null : (int) $rawTarget;
        $rawDate = $body['offset_on'] ?? null;
        if ($rawDate !== null && !is_string($rawDate)) {
            return Json::error($response, 'credit_note_offset_invalid_offset_on', self::REASON_MESSAGES['invalid_offset_on'], 422);
        }
        $offsetOn = $rawDate === null || trim($rawDate) === '' ? null : trim($rawDate);
        $result = $docType === 'invoice'
            ? $this->offsets->applyForInvoice($supplierId, $id, $userId, $targetId, $offsetOn)
            : $this->offsets->applyForPurchase($supplierId, $id, $userId, $targetId, $offsetOn);
        if ($result['offset_id'] === null) {
            $reason = (string) $result['reason'];
            return Json::error(
                $response,
                'credit_note_offset_' . $reason,
                self::REASON_MESSAGES[$reason] ?? 'Dobropis nelze započíst s fakturou.',
                $reason === 'invalid_offset_on' ? 422 : 409,
            );
        }
        $this->log($request, $docType, $id, 'credit_note_offset.applied', array_filter([
            'offset_id'         => $result['offset_id'],
            'target_invoice_id' => $targetId,
            'offset_on'         => $offsetOn,
        ], static fn (mixed $v): bool => $v !== null));
        return Json::ok($response, $this->offsets->forDocument($supplierId, $docType, $id));
    }

    private function revert(Request $request, Response $response, string $docType, int $id): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId === 0 || $id <= 0) {
            return Json::error($response, 'invalid_id', 'Neplatné ID', 400);
        }
        if ($this->offsets->revertBlockedByPeriod($supplierId, $docType, $id)) {
            return Json::error(
                $response,
                'credit_note_offset_period_closed',
                'Zápočet leží v uzavřeném nebo zamčeném účetním období, jeho zrušení by změnilo saldokonto uzavřeného období.',
                409,
            );
        }
        $count = $this->offsets->revertForDocument($supplierId, $docType, $id);
        if ($count === 0) {
            return Json::error($response, 'credit_note_offset_not_found', 'Doklad nemá zápočet dobropisu.', 404);
        }
        $this->log($request, $docType, $id, 'credit_note_offset.reverted', ['count' => $count]);
        return Json::ok($response, $this->offsets->forDocument($supplierId, $docType, $id));
    }

    private function userId(Request $request): ?int
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        return isset($user['id']) ? (int) $user['id'] : null;
    }

    /** @param array<string,mixed> $meta */
    private function log(Request $request, string $docType, int $id, string $event, array $meta): void
    {
        $this->logger->log(
            $event,
            $this->userId($request),
            $docType,
            $id,
            $meta,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
        );
    }
}
