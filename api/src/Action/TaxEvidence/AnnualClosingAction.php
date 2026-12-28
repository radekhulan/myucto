<?php

declare(strict_types=1);

namespace MyInvoice\Action\TaxEvidence;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\TaxEvidence\AnnualClosingService;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningService;
use MyInvoice\Service\TaxEvidence\InvalidAnnualClosingException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AnnualClosingAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly AnnualClosingService $service,
        private readonly Connection $db,
        private readonly CashJournalOpeningService $openings,
    ) {}

    public function get(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, $args, function (int $sid, int $year): array {
            $closing = $this->service->get($sid, $year);
            if ($closing['status'] === 'draft' && ($values = $this->openings->closingSuggestions($sid, $year))) {
                $closing['journal_suggestions'] = $values;
            }
            return $closing;
        });
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        return $this->run($request, $response, $args, fn (int $sid, int $year) => $this->service->save(
            $sid, $year, $body, (int) ($body['row_version'] ?? 0), $this->userId($request)
        ));
    }

    public function finalize(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        return $this->run($request, $response, $args, fn (int $sid, int $year) => $this->service->finalize(
            $sid, $year, (int) ($body['row_version'] ?? 0), $this->userId($request)
        ));
    }

    public function reopen(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::mayOverridePeriodProtection($request)) {
            return Json::error($response, 'period_closed',
                'Uzavřený rok daňové evidence lze znovu otevřít jen v aplikaci, přes API token ne.', 409);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        return $this->run($request, $response, $args, fn (int $sid, int $year) => $this->service->reopen(
            $sid, $year, (int) ($body['row_version'] ?? 0)
        ));
    }

    private function run(Request $request, Response $response, array $args, callable $callback): Response
    {
        $supplierId = $this->currentSupplierId($request);
        $year = (int) ($args['year'] ?? 0);
        if (!$this->requireTaxEvidenceForYear($this->db, $supplierId, $year, $response, $error)) {
            return $error;
        }
        try {
            $closing = $callback($supplierId, $year);
            // Prázdná mapa by v JSON byla `[]` a hodnoty dopsané klientem do pole by se při uložení ztratily.
            foreach (['checklist', 'opening_balances', 'closing_balances', 'source_snapshot'] as $key) {
                if (($closing[$key] ?? null) === []) {
                    $closing[$key] = new \stdClass();
                }
            }
            return Json::ok($response, $closing);
        } catch (InvalidAnnualClosingException $e) {
            return Json::error($response, 'tax_evidence_closing_invalid', $e->getMessage(), 422, ['fields' => array_map(
                static fn (string $message): array => [ErrorCatalog::lookup($message, Locale::current())], $e->fields)]);
        } catch (\DomainException $e) {
            return Json::error($response, 'tax_evidence_closing_invalid', $e->getMessage(), 422);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'tax_evidence_closing_failed', $e->getMessage(), 500);
        }
    }
}
