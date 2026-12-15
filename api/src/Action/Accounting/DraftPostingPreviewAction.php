<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\CreatePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\UpdatePurchaseInvoiceAction;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\DocumentEntryDate;
use MyInvoice\Service\Accounting\InvoicePostingProposal;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\UnbalancedEntryException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as Psr7Response;

/**
 * Náhled zápisu faktury přímo v editoru, ještě před uložením.
 *
 *   POST /api/accounting/journal/draft-posting-preview/{invoices|purchase-invoices}
 *   tělo: { "doc_id": 123 | null, "document": { …stejné tělo jako uložení dokladu… } }
 *
 * Náhled si nic nepočítá sám. V transakci, která se vždy odvolá, doklad ULOŽÍ tytéž
 * akce jako tlačítko Uložit (založení / úprava), převede ho z konceptu do stavu, ve
 * kterém se účtuje, a řádky sestaví {@see InvoicePostingProposal} — tentýž výpočet,
 * jaký použije „Zaúčtovat". Validace, zámky období a podané DPH tak hlásí náhled
 * stejně jako uložení a výsledek se nemůže rozejít se zápisem, který pak vznikne.
 *
 * Zaúčtovaný doklad se nesimuluje: jeho úprava by šla přes přeúčtování a náhled
 * vrátí jen odkaz na živý zápis (`already_posted`).
 */
final class DraftPostingPreviewAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    /**
     * Atribut požadavku, podle kterého uložení v náhledu vynechá zásahy mimo databázi (PDF)
     * a vedlejší přepočty (statistiky, kontrola přílohy, fronta AI).
     */
    public const ATTR = 'draft_posting_preview';

    /** Souběh s jiným zápisem dokladu: náhled stačí zopakovat. */
    public const CONFLICT_CODE = 'preview_conflict_retry';

    public function __construct(
        private readonly Connection $db,
        private readonly InvoicePostingProposal $proposal,
        private readonly PurchaseInvoiceRepository $purchases,
        private readonly CreatePurchaseInvoiceAction $createPurchase,
        private readonly UpdatePurchaseInvoiceAction $updatePurchase,
        private readonly CreateInvoiceAction $createInvoice,
        private readonly UpdateInvoiceAction $updateInvoice,
        private readonly PostingService $posting,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Náhled zápisu je jen pro účetní.', 403);
        }

        $isPurchase = (string) ($args['source'] ?? '') === 'purchase-invoices';
        $sourceType = $isPurchase ? 'purchase_invoice' : 'invoice';
        $table = $isPurchase ? 'purchase_invoices' : 'invoices';
        $body = (array) ($request->getParsedBody() ?? []);
        $docId = (int) ($body['doc_id'] ?? 0);
        $document = is_array($body['document'] ?? null) ? $body['document'] : null;
        if ($document === null) {
            return Json::error($response, 'validation_failed', 'Chybí tělo dokladu (document).', 422);
        }

        // Náhled ukládá doklad stejně jako Uložit, proto potřebuje stejné právo.
        $permission = ($isPurchase ? 'purchase_invoices' : 'invoices') . ($docId > 0 ? '' : '.create');
        if (!$this->requirePermission($request, $response, $permission, AccessLevel::WRITE, $err)) return $err;

        if ($docId > 0) {
            $exists = $this->db->pdo()->prepare("SELECT 1 FROM {$table} WHERE id = ? AND supplier_id = ?");
            $exists->execute([$docId, $supplierId]);
            if ($exists->fetchColumn() === false) {
                return Json::error($response, 'not_found', 'Doklad nenalezen.', 404);
            }
            $posted = $this->postedEntryId($supplierId, $sourceType, $docId);
            if ($posted !== null) {
                return Json::ok($response, self::payload($sourceType, $docId, null, [], true, $posted));
            }
        }

        // Podání z příchozí schránky by uložení dokončilo i se soubory — to do náhledu nepatří.
        unset($document['submission_id']);

        $pdo = $this->db->pdo();
        // Náhrada řádků faktury maže položky s FULLTEXT. MariaDB 12.3.3 po návratu
        // k savepointu může spadnout při dalším zápisu do týchž řádků.
        if ($pdo->inTransaction()) {
            throw new \LogicException('Náhled zápisu vyžaduje vlastní transakci.');
        }
        $pdo->beginTransaction();
        try {
            return $this->simulate($request, $response, $supplierId, $isPurchase, $sourceType, $docId, $document);
        } catch (\Throwable $e) {
            TransactionFailure::rollbackIfAborted($pdo, $e);
            if (TransactionFailure::lockConflict($e)) {
                return self::conflict($response);
            }
            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * Uloží doklad akcí Uložit, převede koncept do účtovaného stavu a sestaví návrh
     * zápisu. Běží uvnitř transakce náhledu, kterou volající vždy odvolá.
     *
     * @param array<string,mixed> $document
     */
    private function simulate(Request $request, Response $response, int $supplierId, bool $isPurchase, string $sourceType, int $docId, array $document): Response
    {
        $pdo = $this->db->pdo();
        $saveRequest = $request
            ->withMethod($docId > 0 ? 'PUT' : 'POST')
            ->withParsedBody($document)
            ->withQueryParams([])
            ->withAttribute(self::ATTR, true);
        $saved = match (true) {
            $isPurchase && $docId > 0 => ($this->updatePurchase)($saveRequest, new Psr7Response(), ['id' => (string) $docId]),
            $isPurchase               => ($this->createPurchase)($saveRequest, new Psr7Response()),
            $docId > 0                => ($this->updateInvoice)($saveRequest, new Psr7Response(), ['id' => (string) $docId]),
            default                   => ($this->createInvoice)($saveRequest, new Psr7Response()),
        };
        if ($saved->getStatusCode() >= 300) {
            // Chyba uložení (validace, zámek období, podané DPH) je i odpovědí náhledu.
            return $saved;
        }
        if (!$pdo->inTransaction()) {
            // Transakci ukončila MariaDB (odvolaný snapshot nebo deadlock), jejíž chybu
            // někde v uložení spolkl široký catch. Náhled se dá zopakovat.
            error_log('Náhled zápisu ' . $sourceType . ' #' . $docId . ': uložení ukončilo transakci náhledu.');
            return self::conflict($response);
        }
        $saved->getBody()->rewind();
        $savedDoc = (array) json_decode((string) $saved->getBody(), true);
        $id = (int) ($savedDoc['id'] ?? 0);
        if ($id <= 0) {
            throw new \LogicException('Uložení v náhledu zápisu nevrátilo doklad.');
        }

        // Koncept se neúčtuje. Přijatá faktura přejde do „přijato" toutéž cestou jako
        // tlačítko Přijmout, vydaná do stavu vystavená (vystavení přiděluje číslo
        // a snapshoty, částky ani kurz nemění).
        if ($isPurchase) {
            if ((string) ($savedDoc['status'] ?? '') === 'draft') {
                $this->purchases->setStatus($id, 'received', $supplierId);
            }
        } elseif ((string) ($savedDoc['status'] ?? '') === 'draft') {
            $pdo->prepare("UPDATE invoices SET status = 'issued' WHERE id = ? AND supplier_id = ? AND status = 'draft'")
                ->execute([$id, $supplierId]);
        }

        $entryDate = $this->proposal->documentDate($supplierId, $sourceType, $id);
        if ($entryDate === null) {
            return Json::error($response, 'not_found', 'Doklad nenalezen.', 404);
        }
        try {
            // Náhled ukazuje řádky tak, jak je zápis uloží (analytika, dvojice), ne surový návrh.
            $lines = $this->proposal->prepared(
                $supplierId,
                $sourceType,
                $id,
                $this->proposal->lines($supplierId, $sourceType, $id, $entryDate),
                $entryDate,
            );
        } catch (PostingException|UnbalancedEntryException $e) {
            // `stage: posting` odliší chybu zaúčtování (smíšené protiúčty, neplatný účet...)
            // od chyby uložení dokladu (neúplný formulář), aby ji editor ukázal hned v náhledu.
            $failed = $this->mapPostingError($response, $e);
            $failed->getBody()->rewind();
            $decoded = (array) json_decode((string) $failed->getBody(), true);
            $decoded['error']['stage'] = 'posting';
            return Json::ok(new Psr7Response(), $decoded, $failed->getStatusCode());
        }

        return Json::ok($response, self::payload(
            $sourceType,
            $docId > 0 ? $docId : null,
            $entryDate,
            $this->proposal->describe($supplierId, $lines),
            InvoicePostingProposal::balanced($lines),
            null,
            $this->itemDefaultAccounts($supplierId, $isPurchase, $id, $entryDate),
            $this->posting->syntheticsWithAnalytics(
                $supplierId,
                array_map(static fn (array $l): string => (string) $l['account_code'], $lines),
                $entryDate,
            ),
            $isPurchase ? (new DocumentEntryDate($this->db))->previewVatMismatch($supplierId, $id, $entryDate) : null,
        ));
    }

    /**
     * @return list<array{order_index:int, account_code:string}>
     */
    private function itemDefaultAccounts(int $supplierId, bool $isPurchase, int $id, string $entryDate): array
    {
        [$table, $parent, $column] = $isPurchase
            ? ['purchase_invoice_items', 'purchase_invoice_id', 'expense_account_code']
            : ['invoice_items', 'invoice_id', 'revenue_account_code'];
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE {$table} SET {$column} = NULL WHERE {$parent} = ?")->execute([$id]);
        try {
            $accounts = $isPurchase
                ? $this->posting->purchaseItemExpenseAccounts($supplierId, $id, $entryDate)
                : $this->posting->issuedItemRevenueAccounts($supplierId, $id, $entryDate)['accounts'];
        } catch (PostingException) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT id, order_index FROM {$table} WHERE {$parent} = ? ORDER BY order_index, id");
        $stmt->execute([$id]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $code = $accounts[(int) $row['id']] ?? null;
            if ($code === null || $code === '') continue;
            $out[] = ['order_index' => (int) $row['order_index'], 'account_code' => (string) $code];
        }

        return $out;
    }

    private static function conflict(Response $response): Response
    {
        return Json::error($response, self::CONFLICT_CODE, 'Doklad se právě mění jinde, zkuste náhled znovu.', 409);
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param list<array{order_index:int, account_code:string}> $itemDefaults
     * @return array<string,mixed>
     */
    /**
     * @param list<string> $syntheticWithAnalytics
     * @param array{entry_date:string, vat_date:string}|null $vatPeriodMismatch
     */
    private static function payload(string $sourceType, ?int $docId, ?string $entryDate, array $lines, bool $balanced, ?int $alreadyPosted, array $itemDefaults = [], array $syntheticWithAnalytics = [], ?array $vatPeriodMismatch = null): array
    {
        return [
            'source_type'    => $sourceType,
            'doc_id'         => $docId,
            'entry_date'     => $entryDate,
            'lines'          => $lines,
            'balanced'       => $balanced,
            'already_posted' => $alreadyPosted,
            'item_defaults'  => $itemDefaults,
            'synthetic_with_analytics' => $syntheticWithAnalytics,
            'vat_period_mismatch' => $vatPeriodMismatch,
        ];
    }

    private function postedEntryId(int $supplierId, string $sourceType, int $docId): ?int
    {
        $group = (new DocumentPostingGroup($this->db))->active($supplierId, $sourceType, $docId);
        if ($group !== []) return (int) $group[0]['id'];
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM journal_entries
              WHERE supplier_id = ? AND source_type = ? AND source_id = ? AND reversed_by IS NULL
              LIMIT 1'
        );
        $stmt->execute([$supplierId, $sourceType, $docId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }
}
