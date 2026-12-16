<?php

declare(strict_types=1);

namespace MyInvoice\Action\Bank;

use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Bank\AdvancesFromPaymentsPlanner;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Invoice\ProformaPaymentDocuments;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as Psr7Response;

/**
 * Zálohy z bankovních plateb (variabilní symbol = číslo zákazníka).
 *
 *   GET  /api/bank-statements/{id}/advances-from-payments  náhled po příchozích platbách výpisu
 *   POST /api/bank-statements/{id}/advances-from-payments  body: {items: [{transaction_id, client_id}]}
 *
 * Ke každé potvrzené platbě v JEDNÉ transakci: zálohová faktura odběratele (datum vystavení
 * = den platby, částka = platba, platební VS = číslo zákazníka), její vystavení, spárování
 * platby stejnou cestou jako ruční párování (úhrada, zaúčtování a návazné kroky shodné)
 * a u plátce DPH vystavení daňového dokladu k přijaté platbě s DUZP = den platby. Každý krok
 * jde přes akci, kterou by uživatel použil ručně, takže platí stejné brány (uzavřené období,
 * číselné řady, plátcovství, přenesená povinnost). Děkovný e-mail za úhradu se neposílá,
 * platby jsou historické. Selže-li krok, platba se vrátí celá a ve
 * výsledku je důvod; ostatní platby dávky to nezastaví.
 *
 * Náhled i provedení počítá {@see AdvancesFromPaymentsPlanner}; provedení si platbu
 * před zápisem zamkne a prověří znovu, takže změna mezi náhledem a potvrzením (spárování
 * jinde, nová záloha, podané období) platbu přeskočí. Odběratel z potvrzení musí sedět
 * s náhledem.
 */
final class AdvancesFromPaymentsAction
{
    /** Nejvíc plateb v jednom požadavku na provedení; UI posílá větší výběr po dávkách. */
    public const MAX_EXECUTE = 25;

    public function __construct(
        private readonly Connection $db,
        private readonly AdvancesFromPaymentsPlanner $planner,
        private readonly CreateInvoiceAction $createInvoice,
        private readonly IssueInvoiceAction $issueInvoice,
        private readonly BankStatementAction $bank,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function preview(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->denied($request, $response)) !== null) {
            return $denied;
        }
        try {
            $plan = $this->planner->plan(SupplierGuard::currentId($request), (int) ($args['id'] ?? 0));
        } catch (\DomainException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        }
        return Json::ok($response, $plan + ['execute_limit' => self::MAX_EXECUTE]);
    }

    public function execute(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->denied($request, $response)) !== null) {
            return $denied;
        }
        $items = self::items((array) ($request->getParsedBody() ?? []));
        if ($items === null) {
            return Json::error($response, 'validation_failed', sprintf(
                'Pošlete 1 až %d různých plateb (items: transaction_id, client_id) z náhledu.',
                self::MAX_EXECUTE,
            ), 422);
        }
        $supplierId = SupplierGuard::currentId($request);
        $statementId = (int) ($args['id'] ?? 0);
        try {
            $this->planner->plan($supplierId, $statementId, []);
        } catch (\DomainException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        }

        $rows = [];
        foreach ($items as $txId => $clientId) {
            $rows[] = $this->processOne($request, $supplierId, $statementId, $txId, $clientId);
        }
        $summary = AdvancesFromPaymentsPlanner::summary($rows);
        $summary['created'] = count(array_filter($rows, static fn (array $r): bool => !empty($r['created'])));
        return Json::ok($response, ['rows' => $rows, 'summary' => $summary]);
    }

    /**
     * Jedna platba = jedna transakce. Odvolaná transakce (deadlock, konflikt snapshotu)
     * ani chyba kroku nezastaví zbytek dávky; platba se vrátí celá.
     *
     * @return array<string,mixed>
     */
    private function processOne(Request $request, int $supplierId, int $statementId, int $txId, int $clientId): array
    {
        $pdo = $this->db->pdo();
        $fallback = ['transaction_id' => $txId, 'client_id' => $clientId, 'ready' => false, 'created' => false];
        if ($pdo->inTransaction()) {
            // Každá platba potřebuje vlastní transakci; cizí by ji při chybě kroku nevrátila celou.
            throw new \LogicException('Zálohy z plateb se zpracovávají každá ve vlastní transakci.');
        }
        // Vystavení čísluje doklady v transakci volajícího; pod REPEATABLE READ by zámek
        // počítadla řady po souběžném vystavení skončil chybou 1020 (NumberSeriesGapGuard).
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM bank_transactions WHERE id = ? FOR UPDATE')->execute([$txId]);
            $row = $this->planner->plan($supplierId, $statementId, [$txId])['rows'][0] ?? null;
            if ($row === null) {
                $this->rollback();
                return $fallback + ['reason' => 'not_found'];
            }
            if (!$row['ready']) {
                $this->rollback();
                return $row + ['created' => false];
            }
            if ((int) $row['client_id'] !== $clientId) {
                $this->rollback();
                return ['ready' => false, 'reason' => 'customer_changed', 'created' => false] + $row;
            }

            $created = $this->create($request, $supplierId, $statementId, $row);

            $this->logger->log('bank.advance_from_payment', self::userId($request), 'bank_transaction', $txId, [
                'proforma_id'     => $created['proforma_id'],
                'tax_document_id' => $created['tax_document_id'],
                'client_id'       => $clientId,
                'amount'          => $row['amount'],
            ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId);

            $pdo->commit();
            return ['created' => true] + $created + $row;
        } catch (AdvanceStepFailed $e) {
            $this->rollback();
            return ['ready' => false, 'reason' => 'step_failed', 'detail' => $e->getMessage(), 'step' => $e->step, 'created' => false]
                + ($row ?? $fallback);
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                return ['ready' => false, 'reason' => 'conflict', 'created' => false] + ($row ?? $fallback);
            }
            $this->rollback();
            // Neočekávaná chyba jedné platby nesmí zahodit výsledky už zpracovaných plateb
            // dávky (stejně jako hromadné odečtení záloh podle VS); platba se vrátila celá.
            error_log(sprintf('Záloha z platby #%d selhala: %s', $txId, $e->getMessage()));
            $detail = $e instanceof \PDOException ? null : mb_substr($e->getMessage(), 0, 300);
            return ['ready' => false, 'reason' => 'failed', 'detail' => $detail, 'created' => false]
                + ($row ?? $fallback);
        }
    }

    /**
     * Záloha → vystavení → spárování platby (vznikne koncept daňového dokladu) → jeho vystavení.
     *
     * @param array<string,mixed> $row řádek náhledu připravený ke zpracování
     * @return array{proforma_id:int, proforma_varsymbol:?string, tax_document_id:?int, tax_document_varsymbol:?string}
     */
    private function create(Request $request, int $supplierId, int $statementId, array $row): array
    {
        $base = $request->withQueryParams([]);
        $date = (string) $row['posted_at'];
        $item = $row['item'];
        $body = [
            'invoice_type'            => 'proforma',
            'client_id'               => (int) $row['client_id'],
            'currency_id'             => $this->czkCurrency($supplierId, $statementId),
            'issue_date'              => $date,
            'tax_date'                => $date,
            'due_date'                => $date,
            'payment_method'          => 'bank_transfer',
            'payment_variable_symbol' => VariableSymbolNormalizer::forPayment((string) $row['variable_symbol']),
            'prices_include_vat'      => true,
            'rounding_mode'           => 'none',
            'items'                   => [[
                'description'            => $item['description'],
                'quantity'               => 1,
                'unit'                   => $item['unit'],
                'unit_price_without_vat' => $row['amount'],
                'vat_rate_id'            => $item['vat_rate_id'],
            ]],
        ];
        $proforma = $this->call('create_proforma', ($this->createInvoice)($base->withParsedBody($body), new Psr7Response()));
        $proformaId = (int) $proforma['id'];
        if (abs((float) ($proforma['amount_to_pay'] ?? 0) - (float) $row['amount']) > 0.005) {
            throw new AdvanceStepFailed('create_proforma', 'Částka zálohové faktury nesouhlasí s platbou.');
        }

        $issued = $this->call('issue_proforma', ($this->issueInvoice)($base->withParsedBody([]), new Psr7Response(), ['id' => (string) $proformaId]));

        $match = $this->call('match_payment', $this->bank->manualMatch(
            $base->withParsedBody(['invoice_id' => $proformaId])
                ->withAttribute(BankStatementAction::PROFORMA_DOCUMENT_MODE, ProformaPaymentDocuments::MODE_ALWAYS_TAX_DOCUMENT)
                // Platby jsou historické; poděkování by hromadně obeslalo odběratele.
                ->withAttribute(BankStatementAction::SUPPRESS_PAYMENT_THANKS, true),
            new Psr7Response(),
            ['id' => (string) $row['transaction_id']],
        ));
        if (($match['matched'] ?? false) !== true || !empty($match['partial_payment'])) {
            throw new AdvanceStepFailed('match_payment', 'Platbu se nepodařilo spárovat celou se zálohovou fakturou.');
        }

        $taxDocumentId = isset($match['tax_document_id']) ? (int) $match['tax_document_id'] : null;
        $taxDocumentVs = null;
        if ($row['tax_document'] && $taxDocumentId === null) {
            throw new AdvanceStepFailed('tax_document', 'Daňový doklad k přijaté platbě nevznikl (přenesená daňová povinnost nebo jiná podmínka).');
        }
        if ($taxDocumentId !== null) {
            $taxDocument = $this->call('issue_tax_document', ($this->issueInvoice)($base->withParsedBody([]), new Psr7Response(), ['id' => (string) $taxDocumentId]));
            $taxDocumentVs = isset($taxDocument['varsymbol']) ? (string) $taxDocument['varsymbol'] : null;
        }

        return [
            'proforma_id'            => $proformaId,
            'proforma_varsymbol'     => isset($issued['varsymbol']) ? (string) $issued['varsymbol'] : null,
            'tax_document_id'        => $taxDocumentId,
            'tax_document_varsymbol' => $taxDocumentVs,
        ];
    }

    /**
     * Výsledek dílčí akce; chyba (4xx/5xx) zastaví platbu s hláškou akce.
     *
     * @return array<string,mixed>
     */
    private function call(string $step, Response $result): array
    {
        $result->getBody()->rewind();
        $payload = json_decode((string) $result->getBody(), true);
        if ($result->getStatusCode() >= 400 || !is_array($payload)) {
            $message = is_array($payload) ? (string) ($payload['error']['message'] ?? '') : '';
            throw new AdvanceStepFailed($step, $message !== '' ? $message : 'Krok se nepodařil.');
        }
        return $payload;
    }

    /** Korunová měna firmy, přednostně s účtem výpisu (QR a údaje k platbě na záloze). */
    private function czkCurrency(int $supplierId, int $statementId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT c.id FROM currencies c
               LEFT JOIN bank_statements bs ON bs.id = ?
              WHERE c.supplier_id = ? AND c.code = 'CZK'
              ORDER BY (c.account_number <> '' AND c.account_number = bs.account_number) DESC, c.is_active DESC, c.is_default DESC, c.id
              LIMIT 1"
        );
        $stmt->execute([$statementId, $supplierId]);
        $id = (int) $stmt->fetchColumn();
        if ($id <= 0) {
            throw new AdvanceStepFailed('create_proforma', 'Firma nemá v číselníku měn korunu (CZK).');
        }
        return $id;
    }

    private function rollback(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    /** Stejná práva jako ruční párování a založení i vystavení faktury, jen z webového rozhraní. */
    private function denied(Request $request, Response $response): ?Response
    {
        if (RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'invoices.create', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'invoices.issue', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Chybí oprávnění pro párování banky nebo vystavení faktury.', 403);
        }
        // Interní akce webového rozhraní (mimo veřejné API): hromadně vystavuje daňové doklady.
        // Agendová brána: projde relace i token s plným zápisem, ostatní tokeny ne.
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Vystavení záloh z plateb je dostupné jen z webového rozhraní.');
        }
        if (SupplierGuard::currentId($request) <= 0) {
            return Json::error($response, 'no_supplier', 'Chybí kontext firmy.', 400);
        }
        return null;
    }

    /**
     * @param array<string,mixed> $body
     * @return ?array<int,int> transaction_id => client_id
     */
    private static function items(array $body): ?array
    {
        $items = $body['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_EXECUTE) {
            return null;
        }
        $out = [];
        foreach ($items as $item) {
            $txId = is_array($item) ? ($item['transaction_id'] ?? null) : null;
            $clientId = is_array($item) ? ($item['client_id'] ?? null) : null;
            if (!is_int($txId) || $txId <= 0 || !is_int($clientId) || $clientId <= 0 || isset($out[$txId])) {
                return null;
            }
            $out[$txId] = $clientId;
        }
        return $out;
    }

    private static function userId(Request $request): ?int
    {
        $id = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        return $id > 0 ? $id : null;
    }
}

/** Dílčí krok zpracování platby selhal; platba se vrátí celá. */
final class AdvanceStepFailed extends \RuntimeException
{
    public function __construct(public readonly string $step, string $message)
    {
        parent::__construct($message);
    }
}
