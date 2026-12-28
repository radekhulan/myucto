<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Cash;

use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\NumberSeries\NumberSeriesAllocator;
use MyInvoice\Service\NumberSeries\NumberSeriesException;
use MyInvoice\Service\NumberSeries\NumberSeriesKinds;
use MyInvoice\Service\NumberSeries\NumberSeriesSelection;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\CashDocumentRepository;
use MyInvoice\Repository\CashRegisterRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\DocumentRoundingAccounts;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\TaxEvidence\TaxEvidenceYearLock;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Service\Accounting\AdvancePaidAccount;
use MyInvoice\Service\Accounting\Closing\DocumentSeriesService;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\FxSettlementPosting;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Vat\VatRateResolver;
use MyInvoice\Service\Accounting\PurchasePayableAccount;
use MyInvoice\Service\Invoice\InvoiceMath;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Mobile\PosShiftCashLedger;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Service\Currency\CnbRateDeviationChecker;
use MyInvoice\Service\Eet\EetCashDocumentRecorder;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Eet\EetHistoryGuard;
use MyInvoice\Service\Eet\EetReceiptRecords;
use MyInvoice\Service\Vat\VatStatusService;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use DateTimeImmutable;
use PDO;

/**
 * Pokladní doklady PPD/VPD (mini-epic POKLADNA #14). Vytvoření + zaúčtování
 * v JEDNÉ transakci (O2), zaúčtování VÝHRADNĚ přes {@see PostingService}
 * (source_type='cash', idempotence na ('cash', doc.id)). Buildery per účel
 * (§3.4), přesná rovnost Σ(base+vat)==total (O6), storno = protizápis + úklid
 * invoice_payments / PF statusu (§3.6). Chyby jako {@see CashException}.
 */
final class CashDocumentService
{
    /** @var array<string,list<string>> účel → povolené směry (matice §3.5). */
    private const PURPOSE_MATRIX = [
        'sale'             => ['in'],
        'purchase'         => ['out'],
        // `out` = výplata dokladu k vyplacení ({@see RefundDocument}), jen se zapnutým
        // `supplier.allow_refund_invoices`; hlídá validateInvoiceRefund().
        'invoice_payment'  => ['in', 'out'],
        // `in` = VRATKA úhrady (vrácené zboží, přeplatek): peněžní deník s ní počítá
        // (snižuje daňový výdaj) a bez ní nemá vrácená hotovost jak vzniknout s vazbou
        // na fakturu — jako „ostatní pohyb" by se párování ztratilo.
        'purchase_payment' => ['out', 'in'],
        'transfer'         => ['in', 'out'],
        'other'            => ['in', 'out'],
        'payroll'          => ['in', 'out'],
    ];

    /** Rozsah nároku na odpočet DPH řádku (§ 75/76) — zrcadlo ENUM v migraci 1120. */
    private const VAT_DEDUCTIONS = ['full', 'none', 'proportional', 'reduced'];

    /** Uznatelnost řádku pro daň z příjmů (§ 24/25), nezávislá na DPH — migrace 1120. */
    private const TAX_TREATMENTS = ['deductible', 'non_deductible', 'not_expense'];

    public function __construct(
        private readonly Connection $db,
        private readonly PostingService $posting,
        private readonly DocumentSeriesService $series,
        private readonly PostingRuleRepository $rules,
        private readonly InvoicePaymentService $invoicePayments,
        private readonly PurchaseInvoiceRepository $purchaseInvoices,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly TaxConstantsRepository $taxConstants,
        private readonly CashRegisterRepository $registers,
        private readonly CashDocumentRepository $documents,
        private readonly CashRegisterService $cashRegisters,
        private readonly CashRulePresets $rulePresets,
        private readonly CnbExchangeRateClient $cnb,
        private readonly CnbRateDeviationChecker $rateChecker,
        private readonly DocumentLockService $documentLocks,
        private readonly VatStatusService $vatStatus,
        private readonly InvoicePdfRenderer $invoicePdf,
        private readonly \MyInvoice\Service\Accounting\AdvanceSettlementSync $advanceSettlement,
        private readonly \MyInvoice\Service\PurchaseInvoice\PurchasePaidStatusRestore $paidStatusRestore,
        private readonly EetCashDocumentRecorder $eet,
        private readonly NumberSeriesSelection $numberSeriesSelection,
        private readonly NumberSeriesAllocator $numberSeries,
        private readonly PosShiftCashLedger $shiftLedger,
    ) {}

    /**
     * Vytvoří doklad; `data['post'] ?? true` → create + post v jedné transakci (O2).
     *
     * @return array{id:int, doc_number:?string, journal_entry_id:?int, status:string, warnings:list<string>}
     */
    public function create(
        int $supplierId,
        array $data,
        ?int $userId,
        ?string $receivedAt = null,
        ?int $existingEventId = null,
        ?string $receiptContactContext = null,
        ?\Closure $audit = null,
    ): array
    {
        // Výdej čísla zamyká horký řádek řady PPD/VPD (firma × řada × rok). Souběžný doklad
        // ho pod REPEATABLE READ posune a zámek skončí chybou 1020; vlastní transakce se
        // proto při odvolání zopakuje celá. V cizí transakci chybu dostane její vlastník.
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): array => $this->createOnce($supplierId, $data, $userId, $receivedAt, $existingEventId, $receiptContactContext, $audit),
        );
    }

    public function previewCreate(int $supplierId, array $data): array
    {
        $doc = $this->fillPartnerFromLinkedDocument($supplierId, $this->normalize($data));
        $register = $this->requireActiveRegister($supplierId, $doc['register_id']);
        $doc = $this->resolveCurrency($doc, $register);
        $this->validateDoc($supplierId, $doc, $doc['vat_lines'], $register);
        return $doc;
    }

    /** @return array<string,mixed> */
    private function createOnce(
        int $supplierId, array $data, ?int $userId, ?string $receivedAt, ?int $existingEventId, ?string $receiptContactContext,
        ?\Closure $audit,
    ): array
    {
        $doc = $this->previewCreate($supplierId, $data);

        $post = array_key_exists('post', $data) ? (bool) $data['post'] : true;

        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($existingEventId !== null) {
                if (!$post) {
                    throw new \LogicException('Přiřazení původní platby vyžaduje zaúčtování pokladního dokladu.');
                }
                $this->eet->lockQuickReceiptPayment($supplierId, $existingEventId, $doc);
            }
            $docId = $this->documents->insert($supplierId, $doc, $userId);
            $this->documents->replaceVatLines($docId, $doc['vat_mode'] === 'vat' ? $doc['vat_lines'] : []);
            // Řada z číselníku: volba z hlavičky, jinak výchozí řada uživatele pro pokladnu.
            self::seriesGuard(fn () => $this->numberSeriesSelection->apply(
                'cash_documents', $supplierId, $docId, $data,
                NumberSeriesKinds::cashKind((string) $doc['doc_type']), (int) $doc['register_id'], $userId, isNew: true,
            ));

            if ($post) {
                $result = $this->doPost($supplierId, $docId, $userId, self::eetDeviceId($data), $receivedAt, $existingEventId, $receiptContactContext);
            } else {
                $result = ['doc_number' => null, 'journal_entry_id' => null, 'status' => 'draft', 'warnings' => []];
            }
            $audit?->__invoke($docId);
            if ($ownTx) {
                $pdo->commit();
            }
            return array_merge(['id' => $docId], $result);
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Úprava draftu (jen status=draft). */
    public function updateDraft(int $supplierId, int $id, array $data): void
    {
        $existing = $this->documents->find($supplierId, $id);
        if ($existing === null) {
            throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
        }
        if ($existing['status'] !== 'draft') {
            throw new CashException('doc_not_draft', 'Upravovat lze jen rozpracovaný (draft) doklad.');
        }
        $linesInherited = !array_key_exists('vat_lines', $data);
        $doc = $this->fillPartnerFromLinkedDocument(
            $supplierId,
            $this->normalize($this->mergeDraftInput($supplierId, $id, $existing, $data)),
        );
        if ($linesInherited && $doc['vat_lines'] !== []) {
            // Nezměněný rozpad si drží i klasifikaci řádků, kterou normalize() nenese.
            $stored = $this->documents->vatLinesFor($id);
            if (count($stored) === count($doc['vat_lines'])) {
                foreach ($stored as $i => $line) {
                    $doc['vat_lines'][$i]['vat_classification_code'] = $line['vat_classification_code'];
                }
            }
        }
        $register = $this->requireActiveRegister($supplierId, $doc['register_id']);
        $doc = $this->resolveCurrency($doc, $register);
        if ($linesInherited && $doc['vat_lines'] !== [] && $doc['currency_code'] !== 'CZK') {
            $doc['vat_lines'] = $this->documents->vatLinesFor($id);
            $doc['total_amount'] = round((float) $existing['total_amount'], 2);
        }
        $this->validateDoc($supplierId, $doc, $doc['vat_lines'], $register);

        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $this->documents->updateHeader($supplierId, $id, $doc);
            $this->documents->replaceVatLines($id, $doc['vat_mode'] === 'vat' ? $doc['vat_lines'] : []);
            // Řada patří druhu a pokladně: po změně směru nebo pokladny se volba bez nové
            // volby vrací na výchozí řadu.
            if (!array_key_exists('number_series_id', $data)
                && ((int) $doc['register_id'] !== (int) $existing['register_id'] || $doc['doc_type'] !== $existing['doc_type'])) {
                $data['number_series_id'] = null;
            }
            self::seriesGuard(fn () => $this->numberSeriesSelection->apply(
                'cash_documents', $supplierId, $id, $data,
                NumberSeriesKinds::cashKind((string) $doc['doc_type']), (int) $doc['register_id'],
            ));
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Částečná úprava draftu (issue #113): chybějící klíč = uložená hodnota, explicitní
     * null/'' = smazat. Uložené částky a rozpad DPH jsou v CZK, vstup v měně pokladny —
     * u valutové pokladny se proto dědí amount_foreign, kurz jen beze změny data a měny
     * (jinak nový kurz ČNB) a rozpad DPH jen beze změny částky, kurzu, data a směru. Vazby na faktury a protiúčet
     * patří k účelu dokladu, při změně účelu se nedědí.
     *
     * @param array<string,mixed> $existing
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function mergeDraftInput(int $supplierId, int $id, array $existing, array $data): array
    {
        $purposeChanged = array_key_exists('purpose', $data) && (string) $data['purpose'] !== (string) $existing['purpose'];
        foreach (['register_id', 'doc_type', 'purpose', 'issue_date', 'description', 'partner_name',
            'partner_ic', 'partner_dic', 'vat_mode', 'project_id'] as $key) {
            if (!array_key_exists($key, $data)) {
                $data[$key] = $existing[$key];
            }
        }
        if (!$purposeChanged) {
            foreach (['invoice_id', 'purchase_invoice_id'] as $key) {
                if (!array_key_exists($key, $data)) {
                    $data[$key] = $existing[$key];
                }
            }
            // Pravidlo a ruční protiúčet se vylučují: pošle-li klient jedno, druhé se nedědí.
            if (!array_key_exists('rule_key', $data) && !array_key_exists('counter_account_code', $data)) {
                $data['rule_key'] = $existing['rule_key'];
                $data['counter_account_code'] = $existing['counter_account_code'];
            }
        }

        $register = $this->requireActiveRegister($supplierId, (int) $data['register_id']);
        $currency = strtoupper(trim((string) ($register['currency_code'] ?? 'CZK')));
        $sameCurrency = $currency === strtoupper((string) ($existing['currency_code'] ?? 'CZK'));
        $czkUnchanged = $sameCurrency
            && !array_key_exists('amount_foreign', $data) && !array_key_exists('total_amount', $data)
            && !array_key_exists('fx_rate', $data)
            && (string) $data['issue_date'] === (string) $existing['issue_date']
            && (string) $data['doc_type'] === (string) $existing['doc_type'];
        if ($currency === 'CZK') {
            if (!array_key_exists('total_amount', $data)) {
                $data['total_amount'] = $existing['total_amount'];
            }
        } else {
            if ($sameCurrency && !array_key_exists('amount_foreign', $data) && !array_key_exists('total_amount', $data)) {
                $data['amount_foreign'] = $existing['amount_foreign'];
            }
            if ($sameCurrency && !array_key_exists('fx_rate', $data)
                && (string) $data['issue_date'] === (string) $existing['issue_date']) {
                $data['fx_rate'] = $existing['fx_rate'];
            }
        }

        if (($data['vat_mode'] ?? 'none') === 'vat') {
            if (!array_key_exists('tax_date', $data) && $existing['tax_date'] !== null) {
                $data['tax_date'] = $existing['tax_date'];
            }
            if (!array_key_exists('vat_lines', $data) && $existing['vat_mode'] === 'vat') {
                // Uložený rozpad je v CZK: zdědit jde jen beze změny částky, kurzu, data a směru,
                // updateDraft() pak převezme uložené CZK řádky i celkovou částku beze změny.
                if ($currency !== 'CZK' && !$czkUnchanged) {
                    throw new CashException('validation', 'U dokladu s DPH ve valutové pokladně pošlete při změně částky, kurzu, data nebo směru i rozpad vat_lines v měně pokladny.');
                }
                $data['vat_lines'] = $this->documents->vatLinesFor($id);
            }
        }
        return $data;
    }

    public function deleteDraft(int $supplierId, int $id): void
    {
        $existing = $this->documents->find($supplierId, $id);
        if ($existing === null) {
            throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
        }
        if ($existing['status'] !== 'draft') {
            throw new CashException('doc_not_draft', 'Smazat lze jen rozpracovaný (draft) doklad.');
        }
        $this->documents->deleteDraft($supplierId, $id);
    }

    /**
     * TVRDÉ smazání dokladu v jakémkoli stavu — na rozdíl od storna (které nechává
     * doklad i protizápis v evidenci) zmizí doklad i jeho účetní zápisy beze stopy.
     * Použitelné jen v otevřeném a neuzamčeném období; audit stopu drží activity log.
     *
     * Vydané číslo řady se NEVRACÍ (`DocumentSeriesService` dekrement nemá a mít nemá —
     * souběžný výdej by čísla kolidoval), takže po smazání zůstane v řadě PPD/VPD trvalá
     * díra. Volající to musí uživateli ohlásit (`doc_number` ve výsledku, H-4).
     *
     * @return array{deleted_entry_ids:list<int>, doc_number:?string}
     */
    public function deleteDocument(int $supplierId, int $id): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
            (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockClaims($supplierId);
            (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertSourceMutable($supplierId, 'cash', $id);
            $doc = $this->documents->lockForPost($supplierId, $id);
            if ($doc === null) {
                throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
            }
            $this->shiftLedger->assertMayDelete($supplierId, $id);
            $docEntryIds = array_values(array_filter([(int) ($doc['journal_entry_id'] ?? 0), (int) ($doc['reversal_entry_id'] ?? 0)]));
            (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->assertPostingEntriesMutable($supplierId, $docEntryIds);
            (new \MyInvoice\Service\Accounting\Allocation\JointAllocationUseGuard($this->db))->assertEntriesMutable($supplierId, $docEntryIds);
            // Stejně jako mazání v deníku: okruh párování a rozpad saldokonta by smazání odneslo kaskádou.
            (new \MyInvoice\Service\Accounting\JournalPairingUseGuard($this->db))->assertEntriesFree($supplierId, $docEntryIds);
            (new \MyInvoice\Service\Accounting\JournalSettlementUseGuard($this->db))->assertEntriesFree($supplierId, $docEntryIds);
            $this->assertTaxDateUnlocked($supplierId, (string) ($doc['tax_date'] ?? $doc['issue_date']));
            $this->assertNoFollowUpDocuments($supplierId, $doc);
            $eetConflict = (new EetHistoryGuard($this->db))->cashDocumentConflict($supplierId, $id);
            if ($eetConflict !== null) {
                throw new CashException(EetHistoryGuard::ERROR_CODE, $eetConflict, 409);
            }

            // Vazba na fakturu: úhradu zrušit dřív, než zmizí sám doklad.
            $this->releaseInvoicePayment($supplierId, $id, $doc);
            $this->reopenRefund($supplierId, $doc);
            if ($doc['purpose'] === 'purchase_payment' && $doc['purchase_invoice_id'] !== null && $doc['doc_type'] !== 'in') {
                // Stejné pravidlo jako u storna: PF zpět do stavu před úhradou dle
                // tvaru dokladu (zaúčtovaný → 'booked', journal-free DE → 'received').
                $this->purchaseInvoices->setStatus(
                    (int) $doc['purchase_invoice_id'],
                    $doc['journal_entry_id'] !== null ? 'booked' : 'received',
                    $supplierId,
                    null,
                );
            }

            // Protizápis mazat první — jeho reversed_by ukazuje na původní zápis.
            $entryIds = [];
            foreach (['reversal_entry_id', 'journal_entry_id'] as $col) {
                if ($doc[$col] === null) {
                    continue;
                }
                $entryId = (int) $doc[$col];
                $this->assertEntryPeriodOpen($supplierId, $entryId);
                $this->documents->deleteJournalEntry($supplierId, $entryId);
                $entryIds[] = $entryId;
            }

            $docNumber = self::nullableString($doc['doc_number'] ?? null);
            $this->documents->deleteDocument($supplierId, $id);
            $this->restorePaidAfterRefundRemoved($supplierId, $doc);
            $this->syncAdvanceCoveredStatus($supplierId, $doc);

            if ($ownTx) {
                $pdo->commit();
            }
            return ['deleted_entry_ids' => $entryIds, 'doc_number' => $docNumber];
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof \MyInvoice\Service\Property\PropertyException && $e->errorCode === 'property_not_found') {
                throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
            }
            throw $e;
        }
    }

    /** Zápis smazat jen v otevřeném období — zavřené/uzamčené se nesmí měnit. */
    private function assertEntryPeriodOpen(int $supplierId, int $entryId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT p.status
               FROM journal_entries je
               JOIN accounting_periods p ON p.id = je.period_id AND p.supplier_id = je.supplier_id
              WHERE je.id = ? AND je.supplier_id = ?'
        );
        $stmt->execute([$entryId, $supplierId]);
        $status = $stmt->fetchColumn();
        if ($status !== false && (string) $status !== 'open') {
            throw new CashException(
                'period_not_open',
                'Účetní zápis dokladu je v období „' . $status . '“ — smazat lze jen doklad v otevřeném období.',
                409,
            );
        }
    }

    /** Detail dokladu vč. vat_lines, registru a čísel vázaných faktur. */
    public function get(int $supplierId, int $id): array
    {
        $doc = $this->documents->find($supplierId, $id);
        if ($doc === null) {
            throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
        }
        $doc['vat_lines'] = $this->documents->vatLinesFor($id);
        $register = $this->registers->find($supplierId, (int) $doc['register_id']);
        $doc['register'] = $register !== null
            ? ['id' => (int) $register['id'], 'name' => (string) $register['name'], 'account_code' => (string) $register['account_code']]
            : null;
        $doc['invoice_number'] = $doc['invoice_id'] !== null ? $this->invoiceNumber($supplierId, (int) $doc['invoice_id']) : null;
        $doc['purchase_invoice_number'] = $doc['purchase_invoice_id'] !== null
            ? $this->purchaseNumber($supplierId, (int) $doc['purchase_invoice_id']) : null;
        return $doc;
    }

    /**
     * @return array{items:list<array<string,mixed>>, total:int, page:int, per_page:int}
     */
    public function listDocuments(int $supplierId, array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $res = $this->documents->listDocuments($supplierId, $filters, $perPage, ($page - 1) * $perPage);
        return [
            'items'    => $res['items'],
            'total'    => $res['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ] + (isset($res['insights']) ? ['insights' => $res['insights']] : []);
    }

    /**
     * Zaúčtuje draft (samostatná /post cesta pro budoucí draft UI).
     * V daňové evidenci (DE §6) je `journal_entry_id` null (journal-free post path).
     *
     * @return array{doc_number:string, journal_entry_id:?int, warnings:list<string>}
     */
    public function postPropertyClearing(\MyInvoice\Service\Property\Payments\Workflow\PaymentClearingIntent $intent): array
    {
        $intent->assertConnection($this->db);
        $proof = $intent->current('cash');
        $supplier = $intent->supplier;
        $doc = $proof['snapshot']['source']['native_draft'];
        $register = $proof['snapshot']['source']['register'];
        $this->assertTaxDateUnlocked($supplier, (string) ($doc['tax_date'] ?? $doc['issue_date']));
        $this->validateDoc($supplier, $doc, [], $register);
        if ($this->supplierAccountingMode($supplier) === 'tax_evidence') throw new CashException('validation', 'Tento předpis vyžaduje účetní deník.');
        if ($proof['workflow']['cash_document_id'] === null) {
            $intent = $this->documents->insertPropertyClearing($intent);
            $proof = $intent->current('cash');
        }
        $id = (int) $proof['workflow']['cash_document_id'];
        $this->shiftLedger->recordPosted($supplier, ['id' => $id] + $doc, null, null);
        $vat = $this->db->pdo()->prepare('SELECT id FROM cash_document_vat_lines WHERE cash_document_id=? FOR UPDATE');
        $vat->execute([$id]);
        if ($vat->fetchColumn() !== false) throw new CashException('validation', 'Clearingový doklad nesmí obsahovat řádky DPH.');
        $number = $doc['doc_number'] ?? null;
        if ($number === null) {
            $year = (int) substr($doc['issue_date'], 0, 4);
            $scope = !empty($register['own_series']) ? (int) $register['id'] : 0;
            if ($scope > 0 && !$this->cashRegisters->ensureOwnSeries($supplier, $scope, $year)) $scope = 0;
            $number = $this->series->next($supplier, $doc['doc_type'] === 'in' ? 'cash_in' : 'cash_out', $year, $scope);
        }
        $entry = (new \MyInvoice\Repository\JournalEntryRepository($this->db, new \MyInvoice\Service\ActivityLogger($this->db)))->insertPropertyClearing($intent, $number);
        $this->documents->markPosted($supplier, $id, $number, $entry);
        return ['id' => $id, 'journal_entry_id' => $entry, 'doc_number' => $number];
    }

    /**
     * Chyba číselníku řad (neplatná nebo ukončená řada) je validační chyba pokladny.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private static function seriesGuard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (NumberSeriesException $e) {
            throw new CashException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
    }

    /** @param ?int $eetDeviceId zařízení EET, když pokladna žádné namapované nemá */
    public function post(int $supplierId, int $id, ?int $userId, ?int $eetDeviceId = null): array
    {
        // Viz create(): výdej čísla řady je horký řádek, odvolanou vlastní transakci zopakuje.
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): array => $this->postOnce($supplierId, $id, $userId, $eetDeviceId),
        );
    }

    /** @return array{doc_number:string, journal_entry_id:?int, warnings:list<string>} */
    private function postOnce(int $supplierId, int $id, ?int $userId, ?int $eetDeviceId = null): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $result = $this->doPost($supplierId, $id, $userId, $eetDeviceId);
            if ($ownTx) {
                $pdo->commit();
            }
            return [
                'doc_number'       => (string) $result['doc_number'],
                'journal_entry_id' => $result['journal_entry_id'] !== null ? (int) $result['journal_entry_id'] : null,
                'warnings'         => $result['warnings'],
            ] + (isset($result['eet_refund']) ? ['eet_refund' => $result['eet_refund']] : []);
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Storno zaúčtovaného dokladu (protizápis + úklid vazeb). `meta.reason` povinný.
     * V daňové evidenci (DE §6) je storno bez protizápisu → `reversal_entry_id` null.
     *
     * M-14: storno vrací `warnings` stejným kanálem jako zaúčtování — dvě situace,
     * které jinak proběhnou tiše a uživatel je zjistí až v knize:
     *  - protizápis skončil u JINÉHO data než původní zápis (H-2/H-3: PostingService
     *    ho posune do otevřeného data, když je původní období zamčené),
     *  - po stornu je pokladna v mínusu (stornem příjmu se z pokladny odebírají peníze,
     *    které už mohly být vydané dalšími doklady).
     *
     * @return array{reversal_entry_id:?int, warnings:list<string>}
     */
    public function reverse(int $supplierId, int $id, array $meta, ?int $userId): array
    {
        $reason = mb_trim((string) ($meta['reason'] ?? ''));
        if ($reason === '') {
            throw new CashException('reason_required', 'Důvod storna je povinný.');
        }
        $entryDate = isset($meta['entry_date']) && $meta['entry_date'] !== null && $meta['entry_date'] !== ''
            ? (string) $meta['entry_date'] : null;

        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertSourceMutable($supplierId, 'cash', $id);
            $doc = $this->documents->lockForPost($supplierId, $id);
            if ($doc === null) {
                throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
            }

            // Storno se řídí ULOŽENÝM tvarem dokladu (journal_entry_id), NE aktuálním
            // účetním režimem firmy: accounting_mode je přepínatelný kdykoli (SettingsAction),
            // takže doklad zaúčtovaný v podvojném účetnictví (journal_entry_id vyplněno) musí
            // vždy dostat protizápis — i po přepnutí na daňovou evidenci — a naopak journal-free
            // doklad (DE §6) se vždy stornuje bez posting enginu. Draft má journal_entry_id NULL,
            // takže gate na status='posted' zůstává v obou režimech správný.
            if ($doc['status'] !== 'posted') {
                throw new CashException('doc_not_posted', 'Stornovat lze jen zaúčtovaný doklad.');
            }
            if ($this->hasPayrollMatches($supplierId, $id)) {
                throw new CashException(
                    'cash_payroll_match_exists',
                    'Pokladní doklad je spárován se mzdou. Pro vrácené peníze vystavte samostatný opačný doklad a spárujte jej jako mzdovou vratku.',
                    409,
                );
            }
            $allocated = $pdo->prepare(
                'SELECT 1 FROM other_item_allocations WHERE supplier_id = ? AND cash_document_id = ? LIMIT 1 FOR UPDATE'
            );
            $allocated->execute([$supplierId, $id]);
            if ($allocated->fetchColumn()) {
                throw new CashException('payment_allocated', 'Nejprve zrušte přiřazení platby k ostatní pohledávce nebo závazku.', 409);
            }
            // H-3: zámek se posuzuje nad datem PROTIZÁPISU, ne nad datem původního dokladu.
            // Doklad v uzamčeném období stornovat LZE — PostingService::reverse() (B8) je na to
            // stavěný a protizápis si sám posune do otevřeného data. Kontrolou nad původním
            // `tax_date` se tahle schopnost vypínala a jedinou cestou zůstávalo tvrdé smazání.
            // U journal-free dokladu (daňová evidence) posting engine neběží, takže kontrolu
            // musíme udělat tady — pro obě větve nad týmž datem.
            $hasJournal = $doc['journal_entry_id'] !== null;
            if (!$hasJournal) {
                if ($doc['purpose'] === 'payroll') {
                    $this->assertPayrollTaxEvidenceYearOpen($supplierId, $doc['issue_date']);
                }
                $this->assertTaxDateUnlocked($supplierId, $entryDate ?? date('Y-m-d'));
            }
            $this->assertNoFollowUpDocuments($supplierId, $doc);
            $this->shiftLedger->recordReversed($supplierId, $doc, $userId);

            // H-2: `entry_date` se předává TAK, JAK přišlo (tedy i null). PostingService pak
            // protizápis datuje datem původního zápisu a na dnešek ho posune až tehdy, když
            // je původní datum zamčené (B8). Dosazením dneška se tenhle návrh vypínal a storno
            // březnového dokladu padalo do listopadu, zatímco DPH se opravila v březnu.
            //
            // Protizápis jen když byl doklad zaúčtován do deníku; jinak storno bez posting enginu.
            $reversalId = $hasJournal
                ? $this->posting->reverse($supplierId, (int) $doc['journal_entry_id'], [
                    'entry_date'  => $entryDate,
                    'description' => 'Storno ' . $doc['doc_number'] . ': ' . $reason,
                    'user_id'     => $userId,
                    'posted_by'   => $userId,
                ])
                : null;

            // EET-05: storno PPD s evidovanou tržbou = vrácení peněz z pokladny → záporná
            // oprava celé neopravené části, idempotentně vázaná na doklad. Musí předejít
            // zrušení úhrady faktury: tržbu s neopravenou částkou úhrada drží.
            try {
                $this->eet->afterReverse($supplierId, $id, isset($meta['eet_correction_reason']) ? (string) $meta['eet_correction_reason'] : null,
                    $userId, 'Storno ' . $doc['doc_number'] . ': ' . $reason, self::eetDeviceId($meta));
            } catch (EetCommandException $e) {
                throw new CashException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
            }

            $this->releaseInvoicePayment($supplierId, $id, $doc);
            $this->reopenRefund($supplierId, $doc);
            if ($doc['purpose'] === 'purchase_payment' && $doc['purchase_invoice_id'] !== null && $doc['doc_type'] !== 'in') {
                // PF vrátit do stavu PŘED úhradou dle tvaru dokladu: zaúčtovaný (journal) byl
                // 'booked', journal-free (daňová evidence, PF se neúčtuje) byl 'received'.
                $this->purchaseInvoices->setStatus(
                    (int) $doc['purchase_invoice_id'],
                    $hasJournal ? 'booked' : 'received',
                    $supplierId,
                    null,
                );
            }
            if ($reversalId === null) {
                $this->documents->markReversedNoJournal($supplierId, $id);
            } else {
                $this->documents->markReversed($supplierId, $id, $reversalId);
                $this->advanceSettlement->afterCashDocument($supplierId, $doc, $userId);
            }
            $this->restorePaidAfterRefundRemoved($supplierId, $doc);
            $this->syncAdvanceCoveredStatus($supplierId, $doc);

            $warnings = $this->collectReversalWarnings($supplierId, $doc, $reversalId, $entryDate);

            if ($ownTx) {
                $pdo->commit();
            }
            return ['reversal_entry_id' => $reversalId, 'warnings' => $warnings];
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Doúčtuje HISTORICKÝ pokladní doklad zaúčtovaný v éře daňové evidence
     * (status='posted', journal_entry_id NULL) do deníku — pro CLI backfill po
     * přepnutí firmy na podvojné účetnictví (audit 2026-07 G5). Používá STEJNOU
     * cestu jako běžné zaúčtování (buildLines() + PostingService), ale bez
     * side-effectů (úhrady faktur) — ty proběhly už při původním zaúčtování
     * dokladu v daňové evidenci. Idempotentní: doklad s journal_entry_id už
     * vyplněným vrací beze změny (already=true).
     *
     * @return array{journal_entry_id:int, already:bool}
     */
    public function backfillJournal(int $supplierId, int $id): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $result = $this->doBackfillJournal($supplierId, $id);
            if ($ownTx) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Čisté sestavení účetních řádků pro doúčtování historického dokladu
     * (dry-run náhled backfillu, žádný zápis) — stejná logika (buildLines())
     * jako {@see doBackfillJournal()}.
     *
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    public function previewBackfillLines(int $supplierId, int $id): array
    {
        $doc = $this->documents->find($supplierId, $id);
        if ($doc === null) {
            throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
        }
        $register = $this->registers->find($supplierId, (int) $doc['register_id']);
        if ($register === null) {
            throw new CashException('register_not_found', 'Pokladna nenalezena.', 404);
        }
        $doc['vat_lines'] = $this->documents->vatLinesFor($id);
        $lines = $this->buildLines($supplierId, $doc, (string) $register['account_code']);
        return $this->attachCashFx($lines, $doc, (string) $register['account_code']);
    }

    /**
     * Našeptávač nezaplacených FV/PF (jen CZK) pro úhradu hotově (C5a).
     *
     * @return list<array<string,mixed>>
     */
    public function searchUnpaid(int $supplierId, string $kind, string $q, int $limit = 20, bool $refundable = false): array
    {
        $limit = max(1, min(50, $limit));
        $like = '%' . addcslashes(trim($q), '%_\\') . '%';
        $pdo = $this->db->pdo();

        if ($kind === 'invoice' && $refundable) {
            // Výdajový doklad k vydanému dokladu = výplata dokladu k vyplacení (dobropis
            // nebo vyúčtování se zápornou částkou). Bez zapnuté volby dodavatele nic.
            if (!RefundDocument::enabledForSupplier($pdo, $supplierId)) {
                return [];
            }
            $stmt = $pdo->prepare(
                "SELECT i.id, i.varsymbol AS number, i.issue_date, i.amount_to_pay, i.paid_total,
                        i.invoice_type, cur.code AS currency, c.company_name AS partner_name,
                        c.ic AS partner_ic, c.dic AS partner_dic
                   FROM invoices i
                   JOIN currencies cur ON cur.id = i.currency_id
                   JOIN clients c ON c.id = i.client_id
                  WHERE i.supplier_id = ?
                    AND " . RefundDocument::openRefundSql('i') . "
                    AND cur.code = 'CZK'
                    AND (i.varsymbol LIKE ? OR c.company_name LIKE ?)
                  ORDER BY i.issue_date DESC, i.id DESC
                  LIMIT " . $limit
            );
            $stmt->execute([$supplierId, $like, $like]);
            return array_map(static function (array $r): array {
                $refund = RefundDocument::refundAmount($r);
                return [
                    'id'            => (int) $r['id'],
                    'kind'          => 'invoice',
                    'number'        => (string) ($r['number'] ?? ''),
                    'partner_name'  => (string) ($r['partner_name'] ?? ''),
                    'partner_ic'    => self::nullableString($r['partner_ic'] ?? null),
                    'partner_dic'   => self::nullableString($r['partner_dic'] ?? null),
                    'total'         => $refund,
                    'paid'          => 0.0,
                    'remaining'     => $refund,
                    'currency_code' => (string) $r['currency'],
                    'issued_on'     => (string) $r['issue_date'],
                    'invoice_type'  => (string) $r['invoice_type'],
                    'is_proforma'   => false,
                    'is_refund'     => true,
                ];
            }, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        }

        if ($kind === 'invoice') {
            $stmt = $pdo->prepare(
                "SELECT i.id, i.varsymbol AS number, i.issue_date, i.amount_to_pay, i.paid_total,
                        i.invoice_type, i.exchange_rate, i.import_amount_to_pay_czk, cur.code AS currency, c.company_name AS partner_name,
                        c.ic AS partner_ic, c.dic AS partner_dic
                   FROM invoices i
                   JOIN currencies cur ON cur.id = i.currency_id
                   JOIN clients c ON c.id = i.client_id
                  WHERE i.supplier_id = ?
                    AND i.status NOT IN ('draft','cancelled')
                    -- M-3: proforma (zálohová) se hotově hradit SMÍ — validateInvoicePayment()
                    -- i buildInvoicePayment() pro ni mají vlastní větev (inkaso zálohy 211/324,
                    -- B5) a je otestovaná, jen z UI nešla vybrat. Volající ji pozná podle
                    -- `invoice_type` a musí uživatele upozornit, že úhrada spustí kaskádu
                    -- finálního dokladu / DDKP. Platební kalendář platebním cílem není
                    -- (zrcadlo CashSettlementService::NON_SETTLEABLE_INVOICE_TYPES).
                    AND i.invoice_type NOT IN ('payment_calendar','rent_calendar','advance_calendar')
                    -- Cizoměnová faktura se z korunové pokladny hradí korunami s kurzovým
                    -- rozdílem (foreignInvoiceSettlement); zálohová ne.
                    AND (cur.code = 'CZK' OR (i.invoice_type <> 'proforma' AND i.exchange_rate > 0))
                    AND (i.amount_to_pay - i.paid_total) > 0.005
                    AND " . \MyInvoice\Service\Invoice\InvoiceOtherItemPayments::notLinkedSql('i') . "
                    AND (i.varsymbol LIKE ? OR c.company_name LIKE ?)
                  ORDER BY i.issue_date DESC, i.id DESC
                  LIMIT " . $limit
            );
            $stmt->execute([$supplierId, $like, $like]);
            return array_map(static function (array $r): array {
                $total = (float) $r['amount_to_pay'];
                $paid = (float) $r['paid_total'];
                return [
                    'id'            => (int) $r['id'],
                    'kind'          => 'invoice',
                    'number'        => (string) ($r['number'] ?? ''),
                    'partner_name'  => (string) ($r['partner_name'] ?? ''),
                    'partner_ic'    => self::nullableString($r['partner_ic'] ?? null),
                    'partner_dic'   => self::nullableString($r['partner_dic'] ?? null),
                    'total'         => round($total, 2),
                    'paid'          => round($paid, 2),
                    'remaining'     => round($total - $paid, 2),
                    'currency_code' => (string) $r['currency'],
                    'issued_on'     => (string) $r['issue_date'],
                    'invoice_type'  => (string) $r['invoice_type'],
                    // Úhrada proformy spustí vystavení finální faktury / DDKP — UI to musí
                    // uživateli ukázat dřív, než doklad založí (M-3).
                    'is_proforma'   => (string) $r['invoice_type'] === 'proforma',
                ] + self::foreignSettlementHint(
                    (string) $r['currency'], (float) ($r['exchange_rate'] ?? 0), round($total - $paid, 2),
                    $r['import_amount_to_pay_czk'] === null ? null
                        : IssuedCzkAmounts::allocated($r, round($total - $paid, 2), (float) $r['exchange_rate'], $paid),
                );
            }, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        }

        if ($kind === 'purchase_invoice') {
            // Vratka úhrady míří na fakturu, která JE zaplacená — běžný filtr „zbývá
            // uhradit" by ji vyfiltroval. Pro vratku se proto nabízí to, na čem už
            // nějaká úhrada visí; H-1 filtr platí jen pro úhradu.
            // Zbytek = SSOT {@see PurchaseSettledExpr} (banka, pokladna i oba zápočty) —
            // dřív tu byla vlastní kopie bez zápočtů, takže zčásti započtenou fakturu
            // našeptávač nabízel k úhradě celou.
            $nominalSql = PurchaseSettledExpr::remaining('pi');
            $remainingSql = $refundable ? $nominalSql
                : "CASE WHEN cur.code = 'CZK' AND pi.document_kind IN ('invoice','receipt') AND pi.rounding <> 0
                        THEN (" . PurchaseSettledExpr::unsettledAmount('pi') . ") ELSE ({$nominalSql}) END";
            // Cizoměnový doklad: vratka jen v korunách (validatePurchaseRefund), úhrada
            // korunami jen celé neuhrazené faktury nebo účtenky (foreignPurchaseSettlement).
            $currencyFilter = $refundable
                ? "AND cur.code = 'CZK'"
                : "AND (cur.code = 'CZK' OR (pi.document_kind IN ('invoice','receipt') AND pi.exchange_rate > 0
                        AND ({$remainingSql}) > pi.amount_to_pay - 0.005))";
            $settlementFilter = $refundable
                ? "AND ({$remainingSql}) < pi.amount_to_pay - 0.005"
                : "AND ({$remainingSql}) > 0.005";
            $stmt = $pdo->prepare(
                "SELECT pi.id, pi.vendor_invoice_number, pi.varsymbol, pi.issue_date, pi.total_with_vat, pi.rounding,
                        ({$remainingSql}) AS remaining, pi.exchange_rate,
                        pi.document_kind, cur.code AS currency, c.company_name AS partner_name,
                        c.ic AS partner_ic, c.dic AS partner_dic
                   FROM purchase_invoices pi
                   JOIN currencies cur ON cur.id = pi.currency_id
                   JOIN clients c ON c.id = pi.vendor_id
                  -- DDKP (§ 28 ZDPH) není platební cíl: peníze odešly už na zálohové
                  -- faktuře, doklad jen nese nárok na odpočet DPH (343/314) a závazek
                  -- na 321 nikdy nezaložil. Bez filtru by ho našeptávač nabídl k úhradě
                  -- hotově a zaúčtoval 321 MD / 211 D → fantomové saldo. Stejné pravidlo
                  -- drží BankPostingService (protiúčet) i PurchaseInvoiceRepository
                  -- (příkaz k úhradě). Zálohová PF ('advance') se hotově platit SMÍ.
                  WHERE pi.supplier_id = ?
                    AND pi.status IN ('received','booked','paid')
                    AND pi.document_kind <> 'tax_document'
                    " . $currencyFilter . "
                    " . $settlementFilter . "
                    AND (pi.vendor_invoice_number LIKE ? OR pi.varsymbol LIKE ? OR c.company_name LIKE ?)
                  ORDER BY pi.issue_date DESC, pi.id DESC
                  LIMIT " . $limit
            );
            $stmt->execute([$supplierId, $like, $like, $like]);
            return array_map(static function (array $r) use ($refundable): array {
                // M-10/H-1: `remaining` se počítá (zbytek po záloze a už zaúčtovaných
                // úhradách), `paid` z něj plyne — dřív se obojí vracelo napevno z brutto.
                $total = (float) $r['total_with_vat'];
                if (!$refundable && self::usesPurchaseCashRounding($r)) {
                    $total += (float) $r['rounding'];
                }
                $remaining = round((float) $r['remaining'], 2);
                return [
                    'id'            => (int) $r['id'],
                    'kind'          => 'purchase_invoice',
                    'number'        => (string) ($r['vendor_invoice_number'] ?? $r['varsymbol'] ?? ''),
                    'partner_name'  => (string) ($r['partner_name'] ?? ''),
                    'partner_ic'    => self::nullableString($r['partner_ic'] ?? null),
                    'partner_dic'   => self::nullableString($r['partner_dic'] ?? null),
                    'total'         => round($total, 2),
                    'paid'          => round($total - $remaining, 2),
                    'remaining'     => $remaining,
                    'currency_code' => (string) $r['currency'],
                    'issued_on'     => (string) $r['issue_date'],
                    'document_kind' => (string) $r['document_kind'],
                ] + self::foreignSettlementHint((string) $r['currency'], (float) ($r['exchange_rate'] ?? 0), $remaining);
            }, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        }

        throw new CashException('validation', 'Neplatný typ dokladu (invoice|purchase_invoice).');
    }

    /**
     * Údaje pro korunovou úhradu cizoměnového dokladu v našeptávači: kurz dokladu,
     * zbytek v korunách podle něj (výchozí částka pokladního dokladu) a kurzová
     * tolerance, ve které koruny uhradí celý zbytek ({@see FxPaymentSettlement}).
     * U korunového dokladu nic.
     *
     * @return array<string,float>
     */
    private static function foreignSettlementHint(string $currency, float $rate, float $remaining, ?float $amountCzk = null): array
    {
        if (strtoupper($currency) === FxPaymentSettlement::LOCAL_CURRENCY || $rate <= 0.0) {
            return [];
        }
        $expected = $amountCzk ?? FxPaymentSettlement::expectedLocalAmount($remaining, $rate);
        return [
            'exchange_rate' => $rate,
            'remaining_czk' => $expected,
            'czk_tolerance' => round(FxPaymentSettlement::matchTolerance($expected), 2),
        ];
    }

    // ── post (v transakci volajícího) ──────────────────────────────────────────

    /**
     * @return array{doc_number:string, journal_entry_id:?int, status:string, warnings:list<string>}
     */
    private function doPost(
        int $supplierId,
        int $id,
        ?int $userId,
        ?int $eetDeviceId = null,
        ?string $receivedAt = null,
        ?int $existingEventId = null,
        ?string $receiptContactContext = null,
    ): array
    {
        $doc = $this->documents->lockForPost($supplierId, $id);
        if ($doc === null) {
            throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
        }

        $taxEvidence = $this->supplierAccountingMode($supplierId) === 'tax_evidence';

        // Idempotence dvojkliku: už zaúčtovaný doklad se NIKDY nepřeúčtovává (B2).
        // Rozhoduje POUZE status='posted' (ne režim ani journal_entry_id) — re-post
        // legitimně zaúčtovaného dokladu vrací idempotentně v OBOU režimech a nikdy
        // nehodí doc_not_draft.
        if ($doc['status'] !== 'draft') {
            if ($doc['status'] === 'posted') {
                return [
                    'doc_number'       => (string) $doc['doc_number'],
                    'journal_entry_id' => $doc['journal_entry_id'] !== null ? (int) $doc['journal_entry_id'] : null,
                    'status'           => 'posted',
                    'warnings'         => [],
                ];
            }
            throw new CashException('doc_not_draft', 'Zaúčtovat lze jen rozpracovaný (draft) doklad.');
        }
        $this->assertTaxDateUnlocked($supplierId, (string) ($doc['tax_date'] ?? $doc['issue_date']));
        if ($doc['purpose'] === 'payroll') {
            $this->assertPayrollTaxEvidenceYearOpen($supplierId, $doc['issue_date']);
        }

        $register = $this->requireActiveRegister($supplierId, (int) $doc['register_id']);
        $doc['vat_lines'] = $this->documents->vatLinesFor($id);
        // Korunová úhrada cizoměnového dokladu: částka v měně dokladu se určuje tady, pod
        // zámkem dokladu a ze zbytku k datu zaúčtování, a uloží se s dokladem. Zápis,
        // úhrada faktury i pozdější doúčtování se pak řídí touž hodnotou.
        $doc['settled_document_amount'] = $this->validateDoc($supplierId, $doc, $doc['vat_lines'], $register);
        $this->shiftLedger->recordPosted($supplierId, $doc, $userId, $receivedAt, $existingEventId);

        $docNumber = $doc['doc_number'];
        // Nová řada z číselníku (volba na dokladu, výchozí řada pokladny nebo druhu). Víc řad
        // jedné pokladny sdílí její pokladní knihu i zůstatek, liší se jen číslem dokladu.
        $native = $docNumber === null
            ? self::seriesGuard(fn () => $this->numberSeries->nativeFor(
                $supplierId,
                NumberSeriesKinds::cashKind((string) $doc['doc_type']),
                $doc['number_series_id'] ?? null,
                new \DateTimeImmutable((string) $doc['issue_date']),
                (int) $doc['register_id'],
            ))
            : null;
        if ($native !== null) {
            $docNumber = $this->numberSeries->allocate(
                $supplierId, $native, new \DateTimeImmutable((string) $doc['issue_date']), 'PF',
                (int) substr((string) $doc['issue_date'], 0, 4),
            );
        }
        if ($docNumber === null) {
            $seriesCode = $doc['doc_type'] === 'in' ? 'cash_in' : 'cash_out';
            $fiscalYear = (int) substr((string) $doc['issue_date'], 0, 4);
            // L-3: pokladna s vlastní řadou čerpá číslo ze své řady (register_id > 0),
            // ostatní z jedné společné řady firmy (0) — dosavadní chování.
            $seriesScope = !empty($register['own_series']) ? (int) $register['id'] : 0;
            if ($seriesScope > 0) {
                // Řada pokladny musí pro daný rok existovat s vlastním prefixem — lazy
                // ensure() uvnitř next() zná jen výchozí PPD/VPD a vyrobil by číslo
                // kolidující s firemní řadou. Pro rok, ve kterém pokladna už čísla
                // z firemní řady vydala, vlastní řada nevznikne a doklad ji nepoužije.
                if (!$this->cashRegisters->ensureOwnSeries($supplierId, $seriesScope, $fiscalYear)) {
                    $seriesScope = 0;
                }
            }
            $docNumber = $this->series->next($supplierId, $seriesCode, $fiscalYear, $seriesScope);
        }
        $usedSeries = $native !== null ? (int) $native['id'] : null;
        if (($doc['number_series_id'] ?? null) !== $usedSeries && $doc['doc_number'] === null) {
            $this->db->pdo()->prepare('UPDATE cash_documents SET number_series_id = ? WHERE id = ? AND supplier_id = ?')
                ->execute([$usedSeries, $id, $supplierId]);
        }
        $this->documents->setSettledDocumentAmount($supplierId, $id, $doc['settled_document_amount']);

        // Daňová evidence (DE §6, R6): posted doklad BEZ journalu a BEZ posting enginu /
        // kontroly účetního období (v DE období neexistují; zámek je booked_at, R14).
        // Side-effecty úhrad FV/PF (anotace pro peněžní deník, noha A) zůstávají shodné.
        if ($taxEvidence) {
            $invoicePaymentId = $this->applySideEffects($supplierId, $id, $doc, $docNumber, $userId);
            $eetRefund = $this->recordEetSale($supplierId, $doc, $docNumber, $invoicePaymentId, $eetDeviceId, $userId, $receivedAt, $existingEventId, $receiptContactContext);
            $this->documents->markPostedNoJournal($supplierId, $id, $docNumber);
            $this->syncAdvanceCoveredStatus($supplierId, $doc);

            return self::withEetRefund([
                'doc_number'       => $docNumber,
                'journal_entry_id' => null,
                'status'           => 'posted',
                'warnings'         => $this->collectWarnings($supplierId, $doc, (string) $register['account_code']),
            ], $eetRefund);
        }

        $lines = $this->buildLines($supplierId, $doc, (string) $register['account_code']);
        $lines = $this->attachCashFx($lines, $doc, (string) $register['account_code']);

        $entryId = $this->posting->postDocument($supplierId, 'cash', (int) $doc['id'], $lines, [
            'entry_date'    => (string) $doc['issue_date'],
            'document_date' => (string) ($doc['tax_date'] ?? $doc['issue_date']),
            'document_no'   => $docNumber,
            // Samotné `cash_documents.description` je u desítek dokladů shodné
            // („Tržba v hotovosti"); do deníku patří i číslo dokladu, pokladna a
            // účastník (§11/1/b) — skládá je SSOT
            // {@see \MyInvoice\Service\Accounting\JournalDescriptionBuilder}.
            'description'   => \MyInvoice\Service\Accounting\JournalDescriptionBuilder::forCashRow(
                array_merge($doc, ['doc_number' => $docNumber, 'register_name' => $register['name'] ?? null]),
            ),
            'posted'        => true,
            'user_id'       => $userId,
            'posted_by'     => $userId,
        ]);

        $invoicePaymentId = $this->applySideEffects($supplierId, $id, $doc, $docNumber, $userId);
        $eetRefund = $this->recordEetSale($supplierId, $doc, $docNumber, $invoicePaymentId, $eetDeviceId, $userId, $receivedAt, $existingEventId, $receiptContactContext);
        $this->documents->markPosted($supplierId, $id, $docNumber, $entryId);
        $this->syncAdvanceCoveredStatus($supplierId, $doc);
        // Hotovostní úhrada zálohy po zaúčtování konečné faktury → doplnit její zúčtování.
        $settled = $this->advanceSettlement->afterCashDocument($supplierId, $doc, $userId);
        $warnings = $this->collectWarnings($supplierId, $doc, (string) $register['account_code']);
        if (!$settled && $doc['purpose'] === 'purchase_payment' && $doc['doc_type'] === 'in') {
            $warnings[] = 'cash.warning.advance_refund_unsettled';
        }

        return self::withEetRefund([
            'doc_number'       => $docNumber,
            'journal_entry_id' => $entryId,
            'status'           => 'posted',
            'warnings'         => $warnings,
        ], $eetRefund);
    }

    /**
     * Výsledek zaúčtování doplněný o vrácení peněz k dobropisu zaevidované do EET.
     *
     * @param array<string,mixed> $result
     * @param array<string,mixed>|null $eetRefund
     * @return array<string,mixed>
     */
    private static function withEetRefund(array $result, ?array $eetRefund): array
    {
        if ($eetRefund === null) {
            return $result;
        }
        if (($eetRefund['warning'] ?? null) !== null) {
            $result['warnings'][] = 'cash.warning.eet_refund_partial';
        }
        $result['eet_refund'] = $eetRefund;
        return $result;
    }

    /**
     * @return array{journal_entry_id:int, already:bool}
     */
    private function doBackfillJournal(int $supplierId, int $id): array
    {
        $doc = $this->documents->lockForPost($supplierId, $id);
        if ($doc === null) {
            throw new CashException('validation', 'Pokladní doklad nenalezen.', 404);
        }
        if ($doc['status'] !== 'posted') {
            throw new CashException('doc_not_posted', 'Doúčtovat historii lze jen u zaúčtovaného dokladu.');
        }
        if ($doc['journal_entry_id'] !== null) {
            return ['journal_entry_id' => (int) $doc['journal_entry_id'], 'already' => true];
        }

        $register = $this->registers->find($supplierId, (int) $doc['register_id']);
        if ($register === null) {
            throw new CashException('register_not_found', 'Pokladna nenalezena.', 404);
        }
        $doc['vat_lines'] = $this->documents->vatLinesFor($id);
        $lines = $this->buildLines($supplierId, $doc, (string) $register['account_code']);
        $lines = $this->attachCashFx($lines, $doc, (string) $register['account_code']);

        $entryId = $this->posting->postDocument($supplierId, 'cash', (int) $doc['id'], $lines, [
            'entry_date'    => (string) $doc['issue_date'],
            'document_date' => (string) ($doc['tax_date'] ?? $doc['issue_date']),
            'document_no'   => (string) $doc['doc_number'],
            'description'   => \MyInvoice\Service\Accounting\JournalDescriptionBuilder::forCashRow(
                array_merge($doc, ['register_name' => $register['name'] ?? null]),
            ),
            'posted'        => true,
        ]);

        $this->documents->markPosted($supplierId, $id, (string) $doc['doc_number'], $entryId);

        return ['journal_entry_id' => $entryId, 'already' => false];
    }

    /**
     * Úhrada přijatého dokladu v hotovosti se změnila: datum úhrady podle plateb
     * a stav konečné faktury kryté zálohou (v téže transakci).
     *
     * @param array<string,mixed> $doc
     */
    private function syncAdvanceCoveredStatus(int $supplierId, array $doc): void
    {
        if (($doc['purpose'] ?? null) === 'purchase_payment' && ($doc['purchase_invoice_id'] ?? null) !== null) {
            (new \MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus($this->db))
                ->afterPaymentsChanged($supplierId, [(int) $doc['purchase_invoice_id']]);
        }
    }

    /**
     * Zrušená pokladní vratka k přijaté faktuře úhradu zvyšuje: plně krytá faktura se
     * vrací do „uhrazeno" stejně jako po odpárování bankovní vratky. Stav před vratkou
     * nastavením „booked"/„received" vrátit nejde, faktura mohla být uhrazená i předtím.
     * Koncept vratky úhradu nesnižoval, jeho smazání stav nemění.
     *
     * @param array<string,mixed> $doc stav dokladu PŘED stornem/smazáním
     */
    private function restorePaidAfterRefundRemoved(int $supplierId, array $doc): void
    {
        if (($doc['status'] ?? null) === 'posted'
            && ($doc['purpose'] ?? null) === 'purchase_payment' && ($doc['doc_type'] ?? null) === 'in'
            && ($doc['purchase_invoice_id'] ?? null) !== null) {
            $this->paidStatusRestore->afterRefundRemoved($supplierId, [(int) $doc['purchase_invoice_id']]);
        }
    }

    /**
     * Tržba EET z PPD (EET-05) v transakci zaúčtování. Úhrada faktury, kterou právě
     * založil {@see applySideEffects()}, dostane stejnou platební událost. Výdajový
     * doklad k dobropisu je vrácení peněz: záporné opravy tržeb opravované faktury
     * (EET-08); vrací jejich souhrn.
     *
     * @param array<string,mixed> $doc
     * @return array<string,mixed>|null
     */
    private function recordEetSale(
        int $supplierId,
        array $doc,
        string $docNumber,
        ?int $invoicePaymentId,
        ?int $eetDeviceId,
        ?int $userId,
        ?string $receivedAt,
        ?int $existingEventId,
        ?string $receiptContactContext,
    ): ?array
    {
        try {
            if (($doc['doc_type'] ?? null) === 'out') {
                return $this->eet->afterRefundPost($supplierId, ['doc_number' => $docNumber] + $doc, $eetDeviceId, $userId);
            }
            $this->eet->afterPost($supplierId, ['doc_number' => $docNumber] + $doc, $invoicePaymentId, $eetDeviceId, $userId,
                $receivedAt, $existingEventId, $receiptContactContext);
            return null;
        } catch (EetCommandException $e) {
            throw new CashException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        }
    }

    /** @param array<string,mixed> $data */
    private static function eetDeviceId(array $data): ?int
    {
        $id = $data['eet_device_id'] ?? null;
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * Side-effecty úhrad faktur (v téže transakci). Vrací id založené úhrady faktury.
     */
    private function applySideEffects(int $supplierId, int $id, array $doc, string $docNumber, ?int $userId): ?int
    {
        if ($doc['purpose'] === 'invoice_payment' && $doc['invoice_id'] !== null && $doc['doc_type'] === 'out') {
            // Výplata dokladu k vyplacení: `invoice_payments` nese jen kladné úhrady,
            // vrácení se eviduje stavem dokladu stejně jako u dobropisu.
            $this->invoicePayments->markCreditNoteRefunded(
                (int) $doc['invoice_id'],
                $supplierId,
                (string) $doc['issue_date'],
            );
        } elseif ($doc['purpose'] === 'invoice_payment' && $doc['invoice_id'] !== null) {
            // Platba faktury se eviduje v měně faktury: u korunové úhrady cizoměnové
            // faktury je to uhrazená částka v její měně, ne přijaté koruny.
            $res = $this->invoicePayments->recordPayment(
                (int) $doc['invoice_id'],
                (float) ($doc['settled_document_amount'] ?? $doc['total_amount']),
                (string) $doc['issue_date'],
                ['source' => 'cash', 'note' => $docNumber, 'created_by' => $userId],
            );
            $this->documents->setInvoicePaymentId($supplierId, $id, (int) $res['payment_id']);
            return (int) $res['payment_id'];
        } elseif ($doc['purpose'] === 'purchase_payment' && $doc['purchase_invoice_id'] !== null) {
            $pfId = (int) $doc['purchase_invoice_id'];
            if ($doc['doc_type'] === 'in') {
                // Vratka: faktura přestala být uhrazená v plné výši. Doklad v tuhle chvíli
                // ještě nemusí být v DB označený jako posted, takže se jeho vliv přičte
                // ručně — zbytek bez něj PLUS vrácená částka.
                $remaining = self::cents($this->purchaseRemaining($supplierId, $pfId, $id))
                    + self::cents((float) $doc['total_amount']);
                if ($remaining > 0) {
                    $this->purchaseInvoices->setStatus(
                        $pfId,
                        $doc['journal_entry_id'] !== null ? 'booked' : 'received',
                        $supplierId,
                        null,
                    );
                }
            } else {
                $this->purchaseInvoices->setStatus($pfId, 'paid', $supplierId, (string) $doc['issue_date']);
            }
        }
        return null;
    }

    /** @return list<string> */
    private function collectWarnings(int $supplierId, array $doc, string $accountCode): array
    {
        $warnings = [];
        $balance = $this->supplierAccountingMode($supplierId) === 'tax_evidence'
            ? $this->cashRegisters->documentsSignedTotal(
                $supplierId,
                (int) $doc['register_id'],
                (string) $doc['issue_date'],
            )
            : $this->accountBalance($supplierId, $accountCode, (string) $doc['issue_date']);
        if (self::cents($balance) < 0) {
            $warnings[] = 'cash.warning.negative_balance';
        }
        if ($doc['purpose'] === 'sale' && $doc['vat_mode'] === 'vat'
            && self::cents($doc['total_amount']) > self::cents((float) $this->taxConstants
                ->forYear((int) substr((string) $doc['issue_date'], 0, 4))['kh_item_threshold'])
        ) {
            $dic = trim((string) ($doc['partner_dic'] ?? ''));
            if ($dic === '') {
                $warnings[] = 'cash.warning.dic_missing_over_10k';
            } elseif (!KontrolniHlaseniBuilder::isValidCzechDic($dic)) {
                // M-9: doklad s českou sazbou DPH je tuzemské zdanitelné plnění (místo
                // plnění = pult), takže nad prahem míří do KH A.4 — a tam patří jen české
                // DIČ. Cizí VAT ID by se osekalo na číslice a vydávalo za české. Nebrání
                // se zaúčtování; doklad je platný a bez DIČ patří do sumační A.5.
                $warnings[] = 'cash.warning.dic_not_czech';
            }
        }
        // M-2: zákon č. 254/2004 Sb., o omezení plateb v hotovosti — jedna platba téhož
        // dne mezi týmiž osobami nad 270 000 Kč se musí provést bezhotovostně. Není to
        // účetní chyba (doklad je platný a zaúčtovat se má), ale povinnost plátce →
        // varování, NEblokovat. Práh je per rok v `tax_constants`, ne natvrdo.
        $cashLimit = (float) ($this->taxConstants
            ->forYear((int) substr((string) $doc['issue_date'], 0, 4))['cash_payment_limit'] ?? 0);
        if ($cashLimit > 0 && self::cents($doc['total_amount']) > self::cents($cashLimit)) {
            $warnings[] = 'cash.warning.over_cash_limit';
        }
        // Valutový doklad s RUČNÍM kurzem, který se liší od denního ČNB nad práh (§C —
        // stejný audit jako u faktur): varování, NEblokovat (ČNB-fetchnutý kurz sedí → null).
        if (strtoupper((string) ($doc['currency_code'] ?? 'CZK')) !== 'CZK'
            && $this->rateChecker->deviationWarning(
                $supplierId,
                (string) $doc['currency_code'],
                (string) $doc['issue_date'],
                (float) ($doc['fx_rate'] ?? 0),
            ) !== null
        ) {
            $warnings[] = 'cash.warning.fx_rate_deviation';
        }
        return $warnings;
    }

    /**
     * M-14: varování ke STORNU. Volá se uvnitř transakce po `markReversed*()`, takže
     * zůstatek už vidí stav po stornu.
     *
     * `reversal_date_shifted` je jediná zpětná vazba na chování B8 v
     * {@see PostingService::reverse()} — protizápis se do otevřeného data posune
     * potichu a bez tohohle varování se uživatel o rozdílu dozví až z deníku.
     * Hlásí se JEN automatický posun: datum, které uživatel zadal sám, není překvapení.
     *
     * @param array<string,mixed> $doc doklad ve stavu PŘED stornem (z lockForPost)
     * @param ?string $requestedDate datum protizápisu zadané volajícím (null = nechal na enginu)
     * @return list<string>
     */
    private function collectReversalWarnings(int $supplierId, array $doc, ?int $reversalId, ?string $requestedDate): array
    {
        $warnings = [];
        // Zůstatek se posuzuje ke dni, kdy storno reálně mění stav peněz. U journal
        // dokladu je to datum protizápisu (může být pozdější než doklad), u journal-free
        // dokladu (daňová evidence) doklad ze součtu vypadne rovnou k datu vystavení.
        $balanceDate = (string) $doc['issue_date'];

        if ($reversalId !== null && $doc['journal_entry_id'] !== null) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT (SELECT entry_date FROM journal_entries WHERE id = ? AND supplier_id = ?) AS reversal_date,
                        (SELECT entry_date FROM journal_entries WHERE id = ? AND supplier_id = ?) AS original_date'
            );
            $stmt->execute([$reversalId, $supplierId, (int) $doc['journal_entry_id'], $supplierId]);
            $dates = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $reversalDate = $dates['reversal_date'] ?? null;
            $originalDate = $dates['original_date'] ?? null;
            if ($reversalDate !== null) {
                $balanceDate = max($balanceDate, (string) $reversalDate);
                if ($requestedDate === null && $originalDate !== null
                    && (string) $reversalDate !== (string) $originalDate
                ) {
                    $warnings[] = 'cash.warning.reversal_date_shifted';
                }
            }
        }

        // Zůstatek se čte STEJNOU cestou jako u zaúčtování (M-1/L-7 — jedna definice).
        // Registr se hledá přes find() (ne requireActiveRegister) — deaktivovaná
        // pokladna se stornovat smí a varování musí přijít i pro ni.
        $register = $this->registers->find($supplierId, (int) $doc['register_id']);
        $balance = $this->supplierAccountingMode($supplierId) === 'tax_evidence'
            ? $this->cashRegisters->documentsSignedTotal($supplierId, (int) $doc['register_id'], $balanceDate)
            : ($register !== null
                ? $this->accountBalance($supplierId, (string) $register['account_code'], $balanceDate)
                : 0.0);
        if (self::cents($balance) < 0) {
            $warnings[] = 'cash.warning.negative_balance_after_reverse';
        }

        return $warnings;
    }

    // ── buildery zaúčtování (§3.4) ──────────────────────────────────────────────

    /**
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function buildLines(int $supplierId, array $doc, string $cashAccount): array
    {
        $total = round((float) $doc['total_amount'], 2);
        $vatMode = $doc['vat_mode'] === 'vat';
        $vatLines = $doc['vat_lines'] ?? [];
        $baseSum = $vatMode ? $this->sumBase($vatLines) : $total;

        return match ($doc['purpose']) {
            'sale' => $this->buildSale($supplierId, $doc, $cashAccount, $total, $baseSum, $vatMode ? $vatLines : []),
            'purchase' => $this->buildPurchase($supplierId, $doc, $cashAccount, $total, $baseSum, $vatMode ? $vatLines : []),
            'invoice_payment' => $this->buildInvoicePayment($supplierId, $doc, $cashAccount, $total),
            'purchase_payment' => $this->buildPurchasePayment($supplierId, $doc, $cashAccount, $total),
            'transfer' => $doc['doc_type'] === 'in'
                ? [
                    $this->line($cashAccount, 'debit', $total),
                    $this->line($this->ruleAccount($supplierId, 'cash.transfer.frombank', 'credit', '261'), 'credit', $total),
                ]
                : [
                    $this->line($this->ruleAccount($supplierId, 'cash.deposit.cashtobank', 'debit', '261'), 'debit', $total),
                    $this->line($cashAccount, 'credit', $total),
                ],
            'other' => $this->buildOther($supplierId, $doc, $cashAccount, $total),
            'payroll' => throw new CashException('invalid_purpose_type', 'Historickou výplatu mzdy z daňové evidence posuďte při přechodu na účetnictví v rámci mzdových závazků.'),
            default => throw new CashException('invalid_purpose_type', 'Neznámý účel dokladu.'),
        };
    }

    /**
     * @param list<array<string,mixed>> $vatLines
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function buildSale(int $supplierId, array $doc, string $cashAccount, float $total, float $baseSum, array $vatLines): array
    {
        $revenue = $this->ruleAccount($supplierId, 'cash.revenue', 'credit', '602');
        $lines = [$this->line($cashAccount, 'debit', $total)];
        $lines[] = $this->line($revenue, 'credit', $baseSum);
        $taxAccounts = $this->posting->vatPostingCodes($supplierId, 'output');
        foreach ($vatLines as $vl) {
            $rate = VatRateResolver::rateKey((float) $vl['vat_rate']);
            $lines[] = $this->line($taxAccounts['rates'][$rate] ?? $taxAccounts['common'], 'credit', (float) $vl['vat_amount']);
        }
        return $lines;
    }

    /**
     * @param list<array<string,mixed>> $vatLines
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function buildPurchase(int $supplierId, array $doc, string $cashAccount, float $total, float $baseSum, array $vatLines): array
    {
        $expense = $doc['counter_account_code'] ?? $this->ruleAccount($supplierId, 'cash.purchase', 'debit', '501');
        $lines = [$this->line($expense, 'debit', $baseSum)];
        $taxAccounts = $this->posting->vatPostingCodes($supplierId, 'input');
        foreach ($vatLines as $vl) {
            $rate = VatRateResolver::rateKey((float) $vl['vat_rate']);
            $lines[] = $this->line($taxAccounts['rates'][$rate] ?? $taxAccounts['common'], 'debit', (float) $vl['vat_amount']);
        }
        $lines[] = $this->line($cashAccount, 'credit', $total);
        return $lines;
    }

    /**
     * Úhrada vydané faktury hotově: běžná FV → 211/311, proforma (zálohová) → inkaso
     * přijaté zálohy 211/324 (B5 — proforma není daňový doklad, nemá saldokonto 311).
     *
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function buildInvoicePayment(int $supplierId, array $doc, string $cashAccount, float $total): array
    {
        $invoiceId = $doc['invoice_id'] !== null ? (int) $doc['invoice_id'] : null;
        $refund = $doc['doc_type'] === 'out';
        $receivable = $this->ruleAccount($supplierId, 'payment.receivable.cash', 'credit', '311');
        if (!$refund && ($doc['settled_document_amount'] ?? null) !== null && $invoiceId !== null) {
            return $this->buildForeignSettlement($supplierId, $doc, $cashAccount, $total, 'invoice', $invoiceId, $receivable);
        }
        if (!$refund && $invoiceId !== null && $this->invoiceType($supplierId, $invoiceId) === 'proforma') {
            return [
                $this->line($cashAccount, 'debit', $total),
                $this->line(OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'invoice', $invoiceId)['account_code']
                    ?? $this->ruleAccount($supplierId, 'advance.received.collection', 'credit', '324'), 'credit', $total),
            ];
        }
        if ($invoiceId !== null) {
            $receivable = $this->fxSettlement()->saldoAccountOrFallback($supplierId, 'invoice', $invoiceId, $receivable);
        }
        return $refund
            ? [$this->line($receivable, 'debit', $total), $this->line($cashAccount, 'credit', $total)]
            : [$this->line($cashAccount, 'debit', $total), $this->line($receivable, 'credit', $total)];
    }

    /**
     * Úhrada přijaté faktury hotově: běžná PF → 321/211, zálohová PF (document_kind=advance)
     * → poskytnutá záloha 314/211 (B5), účet zálohy podle karty dodavatele ({@see AdvancePaidAccount}). Závazek se bere z účtu, na kterém doklad vznikl
     * ({@see PurchasePayableAccount::forPayment}), např. 325 u účtenky.
     *
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function buildPurchasePayment(int $supplierId, array $doc, string $cashAccount, float $total): array
    {
        $kind = $doc['purchase_invoice_id'] !== null
            ? $this->purchaseDocumentKind($supplierId, (int) $doc['purchase_invoice_id'])
            : 'invoice';
        // DDKP NAVÁZANÝ NA ZÁLOHOVOU FAKTURU nemá závazek 321 ani vlastní úhradu (účtuje jen
        // 343/314) — peníze odešly už na záloze. Bez tohoto guardu by spadl do běžné větve
        // a zaúčtoval fantomové 321 MD / 211 D proti dokladu, který 321 nikdy nezaložil.
        // Zrcadlo BankPostingService::ddkp_not_payable; našeptávač DDKP nenabízí, tohle je
        // pojistka proti přímému volání API.
        if ($kind === 'tax_document') {
            throw new CashException(
                'ddkp_not_payable',
                'Daňový doklad k platbě (DDKP) se neplatí samostatně — úhradu navaž na '
                    . 'zálohovou fakturu (document_kind=advance), ke které DDKP patří.',
            );
        }
        // Vratka úhrady (příjmový doklad) je týž zápis opačným směrem: peníze se vracejí
        // do pokladny a závazek (resp. poskytnutá záloha) se o vrácenou částku obnoví.
        $refund = $doc['doc_type'] === 'in';

        // Samostatný DDKP (bez zálohové faktury) vlastní úhradu naopak MÁ — platí se jako
        // záloha na 314. Zrcadlo bankovní větve.
        if ($kind === 'advance' || $kind === 'tax_document_standalone') {
            $advance = (new AdvancePaidAccount($this->db, $this->rules))->forPayment(
                $supplierId,
                $doc['purchase_invoice_id'] !== null ? (int) $doc['purchase_invoice_id'] : null,
            );
            return $refund
                ? [
                    $this->line($cashAccount, 'debit', $total),
                    $this->line($advance, 'credit', $total),
                ]
                : [
                    $this->line($advance, 'debit', $total),
                    $this->line($cashAccount, 'credit', $total),
                ];
        }
        $payable = $this->ruleAccount($supplierId, 'payment.payable.cash', 'debit', '321');
        if (!$refund && ($doc['settled_document_amount'] ?? null) !== null && $doc['purchase_invoice_id'] !== null) {
            $invoiceId = (int) $doc['purchase_invoice_id'];
            $invoice = $this->purchaseInvoices->find($invoiceId, $supplierId);
            if (($invoice['currency'] ?? null) === FxPaymentSettlement::LOCAL_CURRENCY) {
                return $this->buildRoundedPurchasePayment($supplierId, $doc, $invoice, $cashAccount, $payable, $total);
            }
            $payable = (new PurchasePayableAccount($this->db))->forPayment($supplierId, $invoiceId, $payable);
            return $this->buildForeignSettlement(
                $supplierId, $doc, $cashAccount, $total, 'purchase_invoice', $invoiceId, $payable,
            );
        }
        if ($doc['purchase_invoice_id'] !== null) {
            $payable = $this->fxSettlement()->saldoAccountOrFallback($supplierId, 'purchase_invoice', (int) $doc['purchase_invoice_id'], $payable);
        }
        return $refund
            ? [
                $this->line($cashAccount, 'debit', $total),
                $this->line($payable, 'credit', $total),
            ]
            : [
                $this->line($payable, 'debit', $total),
                $this->line($cashAccount, 'credit', $total),
            ];
    }

    private function buildRoundedPurchasePayment(
        int $supplierId,
        array $doc,
        array $invoice,
        string $cashAccount,
        string $payable,
        float $total,
    ): array {
        $invoiceId = (int) $invoice['id'];
        $nominal = (float) $doc['settled_document_amount'];
        $difference = self::cents($total) - self::cents($nominal);
        $fx = $this->fxSettlement();
        $payable = $fx->saldoAccountOrFallback($supplierId, 'purchase_invoice', $invoiceId, $payable);
        if ($difference === 0 || $this->purchasePostingIncludesRounding($supplierId, $invoice, $payable, $difference)) {
            return [$this->line($payable, 'debit', $total), $this->line($cashAccount, 'credit', $total)];
        }

        $profile = AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, (string) $doc['issue_date']);
        return [
            $this->line($payable, 'debit', $nominal),
            $this->line($cashAccount, 'credit', $total),
            FxSettlementPosting::supplementaryLine(DocumentRoundingAccounts::resolve($this->rules, $supplierId, $difference > 0, $profile),
                $difference > 0 ? 'debit' : 'credit', abs($difference) / 100),
        ];
    }

    private function purchasePostingIncludesRounding(int $supplierId, array $invoice, string $payable, int $difference): bool
    {
        try {
            $posting = $this->fxSettlement()->predpis(
                $supplierId, 'purchase_invoice', (int) $invoice['id'], true, 'Doklad nemá zaúčtovaný předpis.',
            );
        } catch (\MyInvoice\Service\Accounting\PostingException $exception) {
            if ($exception->errorCode !== 'document_not_posted') {
                throw $exception;
            }
            return false;
        }
        if ($posting['opening'] ?? false) {
            return false;
        }
        $payableCents = 0;
        foreach ((new DocumentPostingGroup($this->db))->lines($supplierId, $posting['entry_ids']) as $line) {
            if ($line['account_code'] === $payable) {
                $payableCents += self::cents((float) $line['amount']) * ($line['side'] === 'credit' ? 1 : -1);
            }
        }
        return $payableCents === self::cents((float) $invoice['amount_to_pay']) + $difference;
    }

    private function invoiceType(int $supplierId, int $invoiceId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT invoice_type FROM invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$invoiceId, $supplierId]);
        $v = $stmt->fetchColumn();
        return $v === false ? 'invoice' : (string) $v;
    }

    /**
     * Druh dokladu pro výběr saldokontního účtu. SAMOSTATNÝ daňový doklad k platbě
     * (bez vazby na zálohovou fakturu) se vrací jako `tax_document_standalone` — je to
     * jediný doklad, který k té platbě existuje, takže se platí a účtuje jako záloha.
     */
    private function purchaseDocumentKind(int $supplierId, int $pfId): string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT document_kind, parent_purchase_invoice_id
               FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$pfId, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return 'invoice';
        }
        $kind = (string) $row['document_kind'];

        return $kind === 'tax_document' && $row['parent_purchase_invoice_id'] === null
            ? 'tax_document_standalone'
            : $kind;
    }

    /**
     * Korunová úhrada cizoměnové faktury nebo účtenky z korunové pokladny. Zrcadlo
     * bankovní korunové úhrady (`BankPostingService::buildIncomingCzkFx()` u vydané,
     * `buildOutgoingCzkCardFx()` u přijaté): saldokonto (311 / závazek dokladu) se
     * odúčtuje uhrazenou částkou v měně dokladu kurzem předpisu, pokladna skutečně
     * přijatými nebo vydanými korunami a rozdíl je realizovaný kurzový zisk 663 nebo
     * ztráta 563. Předpis, jeho saldokontní účet, kurz i řádek kurzového rozdílu dává
     * sdílený {@see FxSettlementPosting}, stejně jako bance.
     *
     * @return list<array<string,mixed>>
     */
    private function buildForeignSettlement(
        int $supplierId,
        array $doc,
        string $cashAccount,
        float $total,
        string $docType,
        int $docId,
        string $saldoAccount,
    ): array {
        $fx = $this->fxSettlement();
        $table = $docType === 'invoice' ? 'invoices' : 'purchase_invoices';
        $snapshot = $docType === 'invoice' ? ', d.import_amount_to_pay_czk, d.paid_total' : '';
        $stmt = $this->db->pdo()->prepare(
            "SELECT d.exchange_rate, d.amount_to_pay, cur.code AS currency{$snapshot}
               FROM {$table} d JOIN currencies cur ON cur.id = d.currency_id
              WHERE d.id = ? AND d.supplier_id = ?"
        );
        $stmt->execute([$docId, $supplierId]);
        $header = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($header === false || strtoupper((string) $header['currency']) === FxPaymentSettlement::LOCAL_CURRENCY) {
            throw new CashException('validation', 'Cizoměnovou úhradu lze zaúčtovat jen k dokladu v cizí měně.');
        }
        $label = $docType === 'invoice' ? 'Vydaná faktura #' : 'Přijatá faktura #';
        $saldo = $fx->predpisSaldo(
            $supplierId,
            $fx->predpis($supplierId, $docType, $docId, false, $label . $docId . ' nemá zaúčtovaný předpis.'),
            $saldoAccount,
        );
        $rate = $fx->predpisFxRate($supplierId, $saldo, $header);
        $foreign = round((float) $doc['settled_document_amount'], 2);
        $amountCzk = $docType === 'invoice'
            ? IssuedCzkAmounts::allocated($header, $foreign, $rate, (float) $header['paid_total'])
            : FxPaymentSettlement::expectedLocalAmount($foreign, $rate);
        $due = (float) $header['amount_to_pay'];
        $previous = $docType === 'invoice' ? (float) $header['paid_total']
            : fn (): float => $due - $this->purchaseRemaining($supplierId, $docId, (int) $doc['id']);
        $amountCzk = $fx->carryingAmount($supplierId, $saldo, $docType, $docId, (string) $doc['issue_date'],
            $due, $previous, $foreign, $amountCzk);
        $saldoLine = FxSettlementPosting::withFxTrace(
            $this->line($saldo['code'], $docType === 'invoice' ? 'credit' : 'debit', $amountCzk),
            strtoupper((string) $header['currency']),
            $rate,
            $foreign,
        );
        $lines = $docType === 'invoice'
            ? [$this->line($cashAccount, 'debit', $total), $saldoLine]
            : [$saldoLine, $this->line($cashAccount, 'credit', $total)];
        $fx->appendFxDifference($lines, $supplierId, (string) $doc['issue_date'], 0.0, $docType === 'invoice');

        return $lines;
    }

    private ?FxSettlementPosting $fxSettlement = null;

    private function fxSettlement(): FxSettlementPosting
    {
        return $this->fxSettlement ??= new FxSettlementPosting(
            $this->db,
            $this->rules,
            new \MyInvoice\Repository\JournalEntryRepository($this->db, new \MyInvoice\Service\ActivityLogger($this->db)),
        );
    }

    /**
     * @return list<array{account_code:string, side:string, amount:float}>
     */
    private function buildOther(int $supplierId, array $doc, string $cashAccount, float $total): array
    {
        $counter = $this->resolveOtherCounter($supplierId, $doc);
        return $doc['doc_type'] === 'in'
            ? [$this->line($cashAccount, 'debit', $total), $this->line($counter, 'credit', $total)]
            : [$this->line($counter, 'debit', $total), $this->line($cashAccount, 'credit', $total)];
    }

    /** Protiúčet pro purpose=other: buď volný účet, nebo neúčtově-211 strana kontace. */
    private function resolveOtherCounter(int $supplierId, array $doc): string
    {
        $counterCode = $doc['counter_account_code'] ?? null;
        if ($counterCode !== null && $counterCode !== '') {
            return (string) $counterCode;
        }
        $rule = $this->rules->resolve($supplierId, (string) $doc['rule_key']);
        if ($rule === null) {
            throw new CashException('counter_account_invalid', 'Kontace ' . (string) $doc['rule_key'] . ' neexistuje.');
        }
        $debit = (string) ($rule['debit_account_code'] ?? '');
        $credit = (string) ($rule['credit_account_code'] ?? '');
        if (str_starts_with($debit, '211')) {
            return $credit;
        }
        if (str_starts_with($credit, '211')) {
            return $debit;
        }
        return $debit !== '' ? $debit : $credit;
    }

    /** Účet z kontace (per-tenant override) s fallbackem; strana = debit|credit. */
    private function ruleAccount(int $supplierId, string $ruleKey, string $side, string $fallback): string
    {
        $rule = $this->rules->resolve($supplierId, $ruleKey);
        $code = $rule[$side . '_account_code'] ?? null;
        return $code !== null && $code !== '' ? (string) $code : $fallback;
    }

    /**
     * @return array{account_code:string, side:string, amount:float}
     */
    private function line(string $code, string $side, float $amount): array
    {
        return ['account_code' => $code, 'side' => $side, 'amount' => round($amount, 2)];
    }

    // ── validace (§3.5) ─────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $doc
     * @param list<array<string,mixed>> $vatLines
     * @param array<string,mixed> $register
     * @return ?float uhrazená částka v měně faktury, pokud se liší od částky pokladního dokladu
     */
    private function validateDoc(int $supplierId, array $doc, array $vatLines, array $register): ?float
    {
        $settledDocumentAmount = null;
        $purpose = (string) $doc['purpose'];
        $docType = (string) $doc['doc_type'];
        $vatMode = (string) $doc['vat_mode'];

        if (!isset(self::PURPOSE_MATRIX[$purpose]) || !in_array($docType, ['in', 'out'], true)) {
            throw new CashException('invalid_purpose_type', 'Neplatná kombinace typu a účelu dokladu.');
        }
        if (!in_array($docType, self::PURPOSE_MATRIX[$purpose], true)) {
            throw new CashException('invalid_purpose_type', 'Účel „' . $purpose . '" nelze použít pro tento typ dokladu.');
        }
        if ($purpose === 'payroll') {
            if ($this->supplierAccountingMode($supplierId) !== 'tax_evidence') {
                throw new CashException('invalid_purpose_type', 'Účel Výplata mzdy bez kontace je dostupný jen v daňové evidenci.');
            }
            if (($doc['rule_key'] ?? null) !== null || ($doc['counter_account_code'] ?? null) !== null) {
                throw new CashException('counter_account_invalid', 'U výplaty mzdy v daňové evidenci se kontace ani protiúčet nezadávají.');
            }
            if (strtoupper((string) ($register['currency_code'] ?? 'CZK')) !== 'CZK') {
                throw new CashException('foreign_register_purpose_unsupported', 'Hotovostní výplatu mzdy evidujte v korunové pokladně.');
            }
        }
        // Valutová pokladna v1: jen prodej/nákup/ostatní pohyb účtované jedním kurzem
        // (žádný kurzový rozdíl při zaúčtování). Úhrady faktur (saldokonto 311/321 → FX
        // rozdíl §24/6) a převody přes 261 (peníze na cestě) vyžadují korunovou pokladnu.
        if (strtoupper((string) ($register['currency_code'] ?? 'CZK')) !== 'CZK'
            && !in_array($purpose, ['sale', 'purchase', 'other'], true)
        ) {
            throw new CashException(
                'foreign_register_purpose_unsupported',
                'Valutová pokladna zatím podporuje jen prodej, nákup a ostatní pohyb — úhrady faktur a převody veďte v korunové pokladně.',
            );
        }
        if (self::cents($doc['total_amount']) <= 0) {
            throw new CashException('validation', 'Částka dokladu musí být větší než 0.');
        }
        if (!self::isDate((string) $doc['issue_date'])) {
            throw new CashException('validation', 'Datum vystavení je povinné.');
        }
        // Zakázka (issue #29) — BOLA guard. Pokladna nemá Action-level TenantReferenceGuard
        // (jediná zapisovací cesta je tahle služba), takže vazbu na tenanta ověřujeme tady.
        // `projects` vlastní supplier_id nemá, scope jde přes clients.supplier_id.
        if (($doc['project_id'] ?? null) !== null) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT 1 FROM projects p JOIN clients c ON c.id = p.client_id
                  WHERE p.id = ? AND c.supplier_id = ?'
            );
            $stmt->execute([(int) $doc['project_id'], $supplierId]);
            if ($stmt->fetchColumn() === false) {
                throw new CashException('invalid_reference', 'Zakázka neexistuje nebo nepatří této firmě.');
            }
        }
        if (trim((string) $doc['description']) === '') {
            throw new CashException('validation', 'Popis (obsah účetního případu) je povinný.');
        }

        // Vazby na faktury dle účelu.
        if ($purpose === 'invoice_payment') {
            if ($doc['invoice_id'] === null || $doc['purchase_invoice_id'] !== null) {
                throw new CashException('validation', 'Úhrada FV vyžaduje právě jedno invoice_id.');
            }
            if ($docType === 'out') {
                $this->validateInvoiceRefund($supplierId, (int) $doc['invoice_id'], (float) $doc['total_amount']);
            } else {
                $settledDocumentAmount = $this->validateInvoicePayment($supplierId, (int) $doc['invoice_id'], (float) $doc['total_amount']);
            }
        } elseif ($purpose === 'purchase_payment') {
            if ($doc['purchase_invoice_id'] === null || $doc['invoice_id'] !== null) {
                throw new CashException('validation', 'Úhrada PF vyžaduje právě jedno purchase_invoice_id.');
            }
            if ($doc['doc_type'] === 'in') {
                $this->validatePurchaseRefund($supplierId, (int) $doc['purchase_invoice_id'], (float) $doc['total_amount']);
            } else {
                $settledDocumentAmount = $this->validatePurchasePayment($supplierId, (int) $doc['purchase_invoice_id'], (float) $doc['total_amount']);
            }
        } else {
            if ($doc['invoice_id'] !== null || $doc['purchase_invoice_id'] !== null) {
                throw new CashException('validation', 'Vazba na fakturu je povolena jen u úhrady FV/PF.');
            }
        }

        // DPH.
        if ($vatMode === 'vat') {
            if (!in_array($purpose, ['sale', 'purchase'], true)) {
                throw new CashException('vat_purpose_not_allowed', 'Daňový režim je povolen jen pro prodej a nákup.');
            }
            // Daňový režim (odpočet/odvod přes 343) má jen plátce k datu plnění. Neplátce
            // i identifikovaná osoba vedou hotovostní nákup i tržbu v celé částce bez DPH.
            $vatDate = (string) (($doc['tax_date'] ?? null) ?: $doc['issue_date']);
            if (!$this->vatStatus->isVatPayerAt($supplierId, $vatDate)) {
                throw new CashException(
                    VatStatusService::NOT_PAYER_AT_DATE,
                    VatStatusService::notPayerAtDateMessage(
                        $vatDate,
                        'Přepněte doklad na režim bez DPH, nebo opravte datum zdanitelného plnění.',
                    ),
                    422,
                    ['date' => $vatDate],
                );
            }
            $this->validateVatLines($doc, $vatLines);
            // Nad prahem KH spadá doklad do B.2, kam patří evidenční číslo
            // dodavatele, ne interní číslo VPD. Přesně 10 000 Kč je ještě B.3.
            $khThreshold = (float) $this->taxConstants
                ->forYear((int) substr((string) $doc['issue_date'], 0, 4))['kh_item_threshold'];
            if ($purpose === 'purchase' && self::cents($doc['total_amount']) > self::cents($khThreshold)) {
                throw new CashException(
                    'purchase_vat_over_10k',
                    sprintf('Daňový nákup nad %.0f Kč zaevidujte jako přijatou fakturu a uhraďte režimem Úhrada faktury (§30 ZDPH).', $khThreshold),
                );
            }
        } elseif ($vatLines !== []) {
            // Řádky DPH bez daňového režimu = nekonzistence vstupu.
            throw new CashException('validation', 'DPH rozpad je povolen jen u daňového dokladu.');
        }

        // purpose=other: právě jedno z rule_key / counter_account_code, protiúčet platný.
        if ($purpose === 'other') {
            $this->validateOther($supplierId, $doc, $register);
        }
        if ($purpose === 'purchase' && $doc['counter_account_code'] !== null) {
            $account = $this->accounts->findByCode($supplierId, $doc['counter_account_code']);
            if ($account === null || empty($account['is_active'])
                || !str_starts_with($doc['counter_account_code'], '5') || $account['account_type'] !== 'expense') {
                throw new CashException('counter_account_invalid', 'Nákladový účet musí být aktivní účet třídy 5 v osnově firmy.');
            }
        }

        return $settledDocumentAmount;
    }

    /** @return ?float uhrazená částka v měně faktury u korunové úhrady cizoměnové faktury, jinak null */
    private function validateInvoicePayment(int $supplierId, int $invoiceId, float $amount): ?float
    {
        // FOR UPDATE (M-5): bez zámku hlavičky vidí dvě souběžné hotovostní úhrady téže
        // faktury tentýž `remaining` a obě projdou → faktura se přeplatí. Zamyká se
        // SAMOSTATNĚ jen řádek `invoices` (MariaDB neumí `FOR UPDATE OF t`, join na
        // sdílený číselník `currencies` by zamykal i jeho řádky). Transakce už běží
        // (create/post), zámek se drží do jejího konce.
        $this->lockRow('invoices', $invoiceId, $supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.status, i.invoice_type, i.amount_to_pay, i.paid_total, i.other_item_id, i.exchange_rate,
                    i.import_amount_to_pay_czk, cur.code AS currency
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ? AND i.supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($inv === false) {
            throw new CashException('invoice_not_found', 'Vydaná faktura nenalezena.', 404);
        }
        // Úhrada faktury kryté ostatní pohledávkou patří pohledávce (migrace 2246).
        if ($inv['other_item_id'] !== null) {
            throw new CashException('invoice_covered_by_other_item',
                'Faktura je navázaná na ostatní pohledávku. Pokladní doklad přiřaďte pohledávce, faktura úhradu převezme.', 409);
        }
        // Proforma (zálohová) se hotově hradit SMÍ (B5 — inkaso zálohy 211/324); jen
        // draft/cancelled zůstávají zakázané.
        if (in_array((string) $inv['status'], ['draft', 'cancelled'], true)) {
            throw new CashException('invoice_invalid_status', 'Fakturu v tomto stavu nelze hradit hotově.');
        }
        $remaining = self::cents($inv['amount_to_pay']) - self::cents($inv['paid_total']);
        if ((string) $inv['currency'] !== FxPaymentSettlement::LOCAL_CURRENCY) {
            return $this->foreignInvoiceSettlement($inv, $amount, $remaining);
        }
        if (self::cents($amount) > $remaining) {
            throw new CashException('amount_exceeds_remaining', 'Částka převyšuje zbývající úhradu faktury.');
        }
        return null;
    }

    /**
     * Korunová úhrada cizoměnové VYDANÉ faktury z korunové pokladny — stejná pravidla
     * jako bankovní korunová platba ({@see FxPaymentSettlement}). Koruny v kurzové
     * toleranci vůči zbytku (kurz dokladu) uhradí celý zbytek, rozdíl je kurzový. Menší
     * částka je částečná úhrada přepočtená kurzem dokladu, jako u banky
     * ({@see FxPaymentSettlement::amountInInvoiceCurrency()}).
     *
     * Zálohová faktura (proforma) se korunami z pokladny hradit nesmí: inkaso zálohy
     * jde na 324 bez předpisu, takže kurz úhrady není proti čemu vyrovnat. Banka ji
     * odmítá stejně (`BankPostingService::buildIncomingCzkFx()`).
     *
     * @param array<string,mixed> $inv
     */
    private function foreignInvoiceSettlement(array $inv, float $amount, int $remainingCents): float
    {
        if ((string) $inv['invoice_type'] === 'proforma') {
            throw new CashException(
                'foreign_currency_proforma',
                'Cizoměnovou zálohovou fakturu z pokladny uhradit nelze — inkaso zálohy v cizí měně zaúčtujte v bance.',
            );
        }
        $currency = strtoupper((string) $inv['currency']);
        $rate = IssuedCzkAmounts::settlementRate($inv);
        if ($rate <= 0.0) {
            throw new CashException('fx_rate_unavailable', 'Faktura nemá kurz pro přepočet korunové úhrady.');
        }
        if ($remainingCents <= 0) {
            throw new CashException('amount_exceeds_remaining', 'Faktura je už uhrazená, není co hradit.');
        }
        $remaining = $remainingCents / 100;
        $full = FxPaymentSettlement::isFullCzkSettlement($amount, $remaining, $currency, $rate, FxPaymentSettlement::LOCAL_CURRENCY);
        $settled = FxPaymentSettlement::amountInInvoiceCurrency($amount, $currency, $rate, FxPaymentSettlement::LOCAL_CURRENCY, $remaining, $full);
        if (self::cents($settled) <= 0) {
            throw new CashException('validation', 'Částka úhrady je po přepočtu do měny faktury nulová.');
        }
        if (self::cents($settled) > $remainingCents) {
            $expected = FxPaymentSettlement::expectedLocalAmount($remaining, $rate);
            throw new CashException(
                'fx_amount_out_of_tolerance',
                sprintf(
                    'Korunová částka převyšuje zbytek faktury %.2f %s (podle kurzu dokladu %.2f Kč) i s kurzovou tolerancí.',
                    $remaining, $currency, $expected,
                ),
                422,
                [
                    'remaining' => round($remaining, 2),
                    'currency_code' => $currency,
                    'expected_czk' => $expected,
                    'tolerance_czk' => round(FxPaymentSettlement::matchTolerance($expected), 2),
                ],
            );
        }
        return $settled;
    }

    /**
     * Výplata dokladu k vyplacení v hotovosti (výdajový doklad s účelem `invoice_payment`).
     * Jen se zapnutým `supplier.allow_refund_invoices` a jen v plné výši: vrácení se
     * eviduje stavem dokladu, částečnou výplatu by nebylo kde držet.
     * Výplata v CZK je vyhrazená korunovým dokladům. Pro cizí měnu chybí doložená
     * vazba vratky na nominál a kurz původního předpisu.
     */
    private function validateInvoiceRefund(int $supplierId, int $invoiceId, float $amount): void
    {
        if (!RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId)) {
            throw new CashException(
                'refund_not_enabled',
                'Výplatu dokladu v hotovosti povolíte v Nastavení volbou „Povolit vyúčtování s částkou k vyplacení“.',
            );
        }
        $this->lockRow('invoices', $invoiceId, $supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.status, i.invoice_type, i.amount_to_pay, cur.code AS currency
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ? AND i.supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($inv === false) {
            throw new CashException('invoice_not_found', 'Vydaná faktura nenalezena.', 404);
        }
        if (!RefundDocument::isRefundDocument($inv)) {
            throw new CashException('invalid_purpose_type', 'Výdajový doklad lze navázat jen na doklad k vyplacení (záporná částka k úhradě).');
        }
        if (!RefundDocument::isOpenRefund($inv)) {
            throw new CashException('invoice_invalid_status', 'Doklad v tomto stavu nelze vyplatit v hotovosti.');
        }
        if ((string) $inv['currency'] !== 'CZK') {
            throw new CashException('foreign_currency_invoice', 'Výplatu cizoměnového dokladu k vyplacení z pokladny nelze zaúčtovat.');
        }
        $refund = self::cents(RefundDocument::refundAmount($inv));
        if (self::cents($amount) !== $refund) {
            throw new CashException(
                'partial_refund',
                sprintf('Doklad lze v hotovosti vyplatit jen v plné výši (%.2f Kč).', $refund / 100),
                422,
                ['remaining' => round($refund / 100, 2)],
            );
        }
    }

    /**
     * Storno i smazání dokladu ruší jeho úhradu faktury. Doklad ji nejdřív odpojí, jinak by
     * ji InvoicePaymentService odmítl smazat jako platbu ze živého pokladního dokladu.
     * Platbu, která už neexistuje (smazaná mimo doklad), přeskočí: peníze z faktury už
     * zmizely a doklad musí jít stornovat i smazat.
     *
     * @param array<string,mixed> $doc
     */
    private function releaseInvoicePayment(int $supplierId, int $id, array $doc): void
    {
        if ($doc['invoice_payment_id'] === null) {
            return;
        }
        $paymentId = (int) $doc['invoice_payment_id'];
        $this->documents->setInvoicePaymentId($supplierId, $id, null);
        if ($this->invoicePayments->findPayment($paymentId) !== null) {
            $this->invoicePayments->deletePayment($paymentId);
        }
    }

    /**
     * Storno nebo smazání výplaty dokladu k vyplacení vrátí doklad mezi otevřené,
     * stejně jako smazaná úhrada vrací fakturu u příjmového dokladu.
     *
     * @param array<string,mixed> $doc
     */
    private function reopenRefund(int $supplierId, array $doc): void
    {
        if (($doc['purpose'] ?? null) !== 'invoice_payment' || ($doc['doc_type'] ?? null) !== 'out'
            || ($doc['invoice_id'] ?? null) === null
        ) {
            return;
        }
        $stmt = $this->db->pdo()->prepare(
            "UPDATE invoices
                SET status = IF(sent_at IS NOT NULL, 'sent', 'issued'), paid_at = NULL
              WHERE id = ? AND supplier_id = ? AND status = 'paid'
                AND " . RefundDocument::refundDocumentSql('')
        );
        $stmt->execute([(int) $doc['invoice_id'], $supplierId]);
        if ($stmt->rowCount() > 0) {
            $this->invoicePdf->invalidate((int) $doc['invoice_id'], 'invalidate_unmark_paid');
        }
    }

    /** @return ?float nominální úhrada, pokud se liší od skutečné částky v pokladně */
    private function validatePurchasePayment(int $supplierId, int $purchaseInvoiceId, float $amount): ?float
    {
        // FOR UPDATE (M-5) — viz komentář ve validateInvoicePayment().
        $this->lockRow('purchase_invoices', $purchaseInvoiceId, $supplierId);
        $pf = $this->purchaseInvoices->find($purchaseInvoiceId, $supplierId);
        if ($pf === null) {
            throw new CashException('invoice_not_found', 'Přijatá faktura nenalezena.', 404);
        }
        if (!in_array((string) $pf['status'], ['received', 'booked'], true)) {
            throw new CashException('invoice_invalid_status', 'Přijatou fakturu v tomto stavu nelze hradit hotově.');
        }
        if ((string) $pf['currency'] !== FxPaymentSettlement::LOCAL_CURRENCY) {
            return $this->foreignPurchaseSettlement($supplierId, $purchaseInvoiceId, $pf, $amount);
        }
        // H-1: platebním cílem je ZBYTEK (`amount_to_pay` = brutto − uhrazená záloha,
        // generovaný sloupec migrace 0026, mínus už zaúčtované úhrady), ne brutto. Proti
        // brutto by faktura krytá zálohou odmítla správnou částku a přijala tu, která
        // na 321 nadělá fantomový debetní zůstatek ve výši zálohy.
        $remaining = self::cents($this->purchaseRemaining($supplierId, $purchaseInvoiceId));
        if ($remaining <= 0) {
            throw new CashException(
                'nothing_to_settle',
                'Přijatá faktura už je vypořádaná (zálohou nebo jinou úhradou) — není co hradit.',
            );
        }
        $payable = self::usesPurchaseCashRounding($pf)
            ? self::cents($this->purchaseRemaining($supplierId, $purchaseInvoiceId, includingRounding: true))
            : $remaining;
        $actual = self::cents($amount);
        if ($actual !== $payable && $actual !== $remaining) {
            throw new CashException(
                'partial_purchase_payment',
                sprintf('Přijatou fakturu lze hotově uhradit jen v plné zbývající výši (%.2f Kč).', $payable / 100),
                422,
                // Zbytek musí projít i do `error.params` — FE u tohohle kódu zobrazuje
                // překlad, ne serverovou zprávu, takže bez toho se částka ztratí.
                ['remaining' => round($payable / 100, 2)],
            );
        }
        return $actual !== $remaining ? $remaining / 100 : null;
    }

    public static function usesPurchaseCashRounding(array $invoice): bool
    {
        return ($invoice['currency'] ?? null) === FxPaymentSettlement::LOCAL_CURRENCY
            && in_array($invoice['document_kind'] ?? null, ['invoice', 'receipt'], true)
            && self::cents((float) ($invoice['rounding'] ?? 0)) !== 0;
    }

    /**
     * Korunová úhrada cizoměnové PŘIJATÉ faktury nebo účtenky z korunové pokladny.
     * Pravidla jsou táž jako u bankovní korunové platby (párování v
     * `BankStatementAction`, zaúčtování `BankPostingService::buildOutgoingCzkCardFx()`):
     *
     *   - jen v plné výši zbytku: koruny se musí vejít do kurzové tolerance vůči zbytku
     *     přepočtenému kurzem dokladu ({@see FxPaymentSettlement::isFullCzkSettlement()}),
     *   - jen na dosud neuhrazený doklad: měnu a kurz předchozí částečné úhrady nejde
     *     bezpečně doložit (`cross_currency_partial_unsupported` jako v bance),
     *   - jen faktura a účtenka: zálohová faktura (314) a daňový doklad k platbě nemají
     *     předpis na závazku, proti kterému by šel kurzový rozdíl vyrovnat.
     *
     * Vrací uhrazenou částku v měně dokladu (celý zbytek).
     *
     * @param array<string,mixed> $pf
     */
    private function foreignPurchaseSettlement(int $supplierId, int $purchaseInvoiceId, array $pf, float $amount): float
    {
        if (!in_array((string) ($pf['document_kind'] ?? ''), ['invoice', 'receipt'], true)) {
            throw new CashException(
                'foreign_currency_invoice',
                'Z korunové pokladny lze uhradit jen cizoměnovou fakturu nebo účtenku — zálohu nebo daňový doklad k platbě v cizí měně zaúčtujte v bance.',
            );
        }
        $currency = strtoupper((string) $pf['currency']);
        $rate = (float) ($pf['exchange_rate'] ?? 0);
        if ($rate <= 0.0) {
            throw new CashException('fx_rate_unavailable', 'Doklad nemá kurz pro přepočet korunové úhrady.');
        }
        $remainingCents = self::cents($this->purchaseRemaining($supplierId, $purchaseInvoiceId));
        if ($remainingCents <= 0) {
            throw new CashException(
                'nothing_to_settle',
                'Přijatá faktura už je vypořádaná (zálohou nebo jinou úhradou) — není co hradit.',
            );
        }
        if ($remainingCents !== self::cents((float) $pf['amount_to_pay'])) {
            throw new CashException(
                'cross_currency_partial_unsupported',
                'Částečně uhrazený cizoměnový doklad nelze doplatit korunami z pokladny — měnu a kurz předchozí úhrady nelze bezpečně doložit.',
            );
        }
        $remaining = $remainingCents / 100;
        if (!FxPaymentSettlement::isFullCzkSettlement($amount, $remaining, $currency, $rate, FxPaymentSettlement::LOCAL_CURRENCY)) {
            $expected = FxPaymentSettlement::expectedLocalAmount($remaining, $rate);
            throw new CashException(
                'fx_amount_out_of_tolerance',
                sprintf(
                    'Cizoměnový doklad lze z pokladny uhradit jen celý: %.2f %s je podle kurzu dokladu %.2f Kč, korunová částka se smí lišit nejvýš o kurzovou toleranci.',
                    $remaining, $currency, $expected,
                ),
                422,
                [
                    'remaining' => round($remaining, 2),
                    'currency_code' => $currency,
                    'expected_czk' => $expected,
                    'tolerance_czk' => round(FxPaymentSettlement::matchTolerance($expected), 2),
                ],
            );
        }
        return round($remaining, 2);
    }

    /**
     * SSOT zbytku k hotovostní úhradě PŘIJATÉ faktury — používá ho našeptávač
     * ({@see searchUnpaid()}), validace ({@see validatePurchasePayment()}) i hotovostní
     * vyrovnání ({@see CashSettlementService::syncPurchase()}).
     *
     * `amount_to_pay` je generovaný sloupec `total_with_vat − advance_paid_amount`, takže
     * záloha je odečtená už v něm; navíc se odečtou úhrady všemi kanály podle
     * {@see PurchaseSettledExpr} — banka, pokladna ve stavu 'posted' i oba zápočty.
     * `$excludeCashDocumentId` vynechá vlastní doklad, aby reconcile vyrovnání nepočítal
     * svou vlastní úhradu proti sobě.
     */
    /**
     * Vratka úhrady přijaté faktury (příjmový doklad s účelem `purchase_payment`):
     * dodavatel vrací hotovost za vrácené zboží nebo přeplatek.
     *
     * Na rozdíl od úhrady se NEVYŽADUJE plná výše — vrací se, co se vrací — ale nesmí
     * přesáhnout to, co je na faktuře zaplaceno. Jinak by na 321 vznikl debetní
     * zůstatek a v peněžním deníku záporný výdaj bez podkladu.
     * U cizího dokladu z korunové vratky neplyne částka v měně dokladu ani kurz,
     * kterým se má obnovit závazek. Původní úhrada mohla použít jiný kurz.
     */
    private function validatePurchaseRefund(int $supplierId, int $purchaseInvoiceId, float $amount, ?int $excludeCashDocumentId = null): void
    {
        $this->lockRow('purchase_invoices', $purchaseInvoiceId, $supplierId);
        $pf = $this->purchaseInvoices->find($purchaseInvoiceId, $supplierId);
        if ($pf === null) {
            throw new CashException('invoice_not_found', 'Přijatá faktura nenalezena.', 404);
        }
        if ((string) $pf['currency'] !== 'CZK') {
            throw new CashException('foreign_currency_invoice', 'Vratku k cizoměnovému dokladu z pokladny nelze zaúčtovat.');
        }

        $paid =self::cents((float) $pf['amount_to_pay'])
            - self::cents($this->purchaseRemaining($supplierId, $purchaseInvoiceId, $excludeCashDocumentId));
        if ($paid <= 0) {
            throw new CashException(
                'nothing_to_refund',
                'Na přijaté faktuře není co vracet — žádná úhrada k ní zatím není zaúčtovaná.',
            );
        }
        if (self::cents($amount) > $paid) {
            throw new CashException(
                'refund_exceeds_paid',
                sprintf('Vratka nesmí přesáhnout uhrazenou částku (%.2f Kč).', $paid / 100),
                422,
                ['paid' => round($paid / 100, 2)],
            );
        }
    }

    public function purchaseRemaining(int $supplierId, int $purchaseInvoiceId, ?int $excludeCashDocumentId = null, bool $includingRounding = false): float
    {
        // Vratka (doc_type='in') zbytek k úhradě naopak ZVYŠUJE — řeší to SSOT.
        $excluded = $excludeCashDocumentId ?? 0;
        $remaining = $includingRounding
            ? PurchaseSettledExpr::unsettledAmount('pi', excludeCashDocumentId: $excluded)
            : 'pi.amount_to_pay - (' . PurchaseSettledExpr::settled('pi', excludeCashDocumentId: $excluded) . ')';
        $stmt = $this->db->pdo()->prepare(
            "SELECT ({$remaining}) AS remaining
               FROM purchase_invoices pi
              WHERE pi.id = ? AND pi.supplier_id = ?"
        );
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? 0.0 : round((float) $row['remaining'], 2);
    }

    /**
     * Zamkne jediný řádek tabulky pro zbytek transakce (`SELECT id … FOR UPDATE`).
     * Samostatný dotaz bez joinů — MariaDB nemá `FOR UPDATE OF t`, takže join na
     * číselník by zamykal i jeho řádky. Název tabulky je vždy interní literál.
     */
    private function lockRow(string $table, int $id, int $supplierId): void
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM {$table} WHERE id = ? AND supplier_id = ? FOR UPDATE"
        );
        $stmt->execute([$id, $supplierId]);
        $stmt->fetchAll();
    }

    /**
     * @param list<array<string,mixed>> $vatLines
     */
    private function validateVatLines(array $doc, array $vatLines): void
    {
        if ($vatLines === []) {
            throw new CashException('vat_rate_invalid', 'Daňový doklad vyžaduje aspoň jeden řádek DPH.');
        }
        $year = (int) substr((string) ($doc['tax_date'] ?? $doc['issue_date']), 0, 4);
        $constants = $this->taxConstants->forYear($year);
        $allowed = [];
        foreach (['vat_rate_standard', 'vat_rate_reduced'] as $key) {
            $rate = round((float) ($constants[$key] ?? 0), 2);
            if ($rate > 0) {
                $allowed[] = $rate;
            }
        }
        $sumCents = 0;
        foreach ($vatLines as $vl) {
            $rate = round((float) $vl['vat_rate'], 2);
            if ($rate <= 0 || !in_array($rate, $allowed, true)) {
                throw new CashException('vat_rate_invalid', 'Sazba DPH ' . $rate . ' % není v číselníku pro rok ' . $year . '.');
            }
            $sumCents += self::cents($vl['base_amount']) + self::cents($vl['vat_amount']);
        }
        if ($sumCents !== self::cents($doc['total_amount'])) {
            throw new CashException('vat_lines_mismatch', 'Σ(základ+daň) rozpadu se musí přesně rovnat celkové částce.');
        }
    }

    /**
     * @param array<string,mixed> $doc
     * @param array<string,mixed> $register
     */
    private function validateOther(int $supplierId, array $doc, array $register): void
    {
        $ruleKey = $doc['rule_key'] ?? null;
        $counter = $doc['counter_account_code'] ?? null;
        $hasRule = $ruleKey !== null && $ruleKey !== '';
        $hasCounter = $counter !== null && $counter !== '';
        if ($hasRule === $hasCounter) {
            throw new CashException('counter_account_invalid', 'Zadejte buď kontaci, nebo protiúčet (právě jedno).');
        }
        if ($hasCounter) {
            $account = $this->accounts->findByCode($supplierId, (string) $counter);
            if ($account === null || empty($account['is_active'])) {
                throw new CashException('counter_account_invalid', 'Protiúčet ' . (string) $counter . ' není v osnově nebo je neaktivní.');
            }
            if ((string) $counter === (string) $register['account_code']) {
                throw new CashException('counter_account_invalid', 'Protiúčet nesmí být účet pokladny.');
            }
        } elseif ($this->rules->resolve($supplierId, (string) $ruleKey) === null) {
            throw new CashException('counter_account_invalid', 'Kontace ' . (string) $ruleKey . ' neexistuje.');
        } elseif (!$this->rulePresets->isAllowedForOther($supplierId, (string) $ruleKey)) {
            // Bez tohoto filtru by prošla i kontace bez nohy na 211 (např. bankovní
            // strana převodu 261/221) a resolveOtherCounter() by z ní odvodil
            // nesmyslný protiúčet.
            throw new CashException(
                'counter_account_invalid',
                'Kontace ' . (string) $ruleKey . ' se netýká pokladny nebo ji řeší vlastní účel dokladu.',
            );
        }

        // Valutová pokladna: účel „ostatní" nesmí obejít blok úhrad/převodů přes protiúčet
        // saldokonta/peněz na cestě (261/311/321/314/324) — ty vyžadují korunovou pokladnu
        // (FX rozdíl §24/6 / dvojí konverze). Platí i pro kontaci (resolveOtherCounter).
        if (strtoupper((string) ($register['currency_code'] ?? 'CZK')) !== 'CZK') {
            $effectiveCounter = $this->resolveOtherCounter($supplierId, $doc);
            if (preg_match('/^(?:261|311|321|314|324)/', $effectiveCounter) === 1) {
                throw new CashException(
                    'foreign_register_purpose_unsupported',
                    'Valutová pokladna zatím podporuje jen prodej, nákup a ostatní pohyb — úhrady faktur a převody (protiúčet 261/311/321/314/324) veďte v korunové pokladně.',
                );
            }
        }
    }

    // ── pomocné ─────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function requireActiveRegister(int $supplierId, int $registerId): array
    {
        $register = $this->registers->find($supplierId, $registerId);
        if ($register === null) {
            throw new CashException('register_not_found', 'Pokladna nenalezena.', 404);
        }
        if (empty($register['is_active'])) {
            throw new CashException('register_inactive', 'Pokladna je neaktivní.');
        }
        return $register;
    }

    /**
     * M-1/L-7: zůstatek pokladny má JEDNU definici — {@see CashRegisterService::balance()}.
     * Dřív tu byl duplikát, který volal `accountOpening()` BEZ `excludeClosing`, takže
     * v uzavřeném roce započítal i uzávěrkový převod 211 → 702 a k rozvahovému dni vyšel
     * na 0 Kč. Varování `cash.warning.negative_balance` pak nikdy nevyskočilo, ačkoli
     * banner v pokladní knize (`CashBookAction::minRunningDelta`) zápor hlásil.
     */
    private function accountBalance(int $supplierId, string $accountCode, string $date): float
    {
        return $this->cashRegisters->balance($supplierId, $accountCode, $date);
    }

    /**
     * Účetní režim firmy (Epic DE §2.1). `tax_evidence` = daňová evidence OSVČ
     * (kasová báze, no-journal post path §6), `double_entry` = podvojné účetnictví.
     */
    private function supplierAccountingMode(int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $mode = $stmt->fetchColumn();
        return $mode === 'tax_evidence' ? 'tax_evidence' : 'double_entry';
    }

    private function invoiceNumber(int $supplierId, int $invoiceId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT varsymbol FROM invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$invoiceId, $supplierId]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }

    private function purchaseNumber(int $supplierId, int $purchaseInvoiceId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT vendor_invoice_number FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }

    /**
     * Podklad pro PDF pokladního dokladu (§5.5) — doklad + firma + zaúčtování
     * (MD/D účty pro patičku). Jen zaúčtované/stornované doklady (draft nemá PDF).
     *
     * @return array{document:array<string,mixed>, supplier:array<string,mixed>,
     *   posting:list<array{side:string, amount:float, account_code:string, account_name:string}>,
     *   eet:list<array<string,mixed>>, generated_at:string}
     */
    public function pdfData(int $supplierId, int $id): array
    {
        $doc = $this->get($supplierId, $id);
        if ((string) $doc['status'] === 'draft') {
            throw new CashException('doc_not_draft', 'PDF lze vystavit jen pro zaúčtovaný doklad.');
        }
        $posting = $doc['journal_entry_id'] !== null
            ? $this->loadPostingLines($supplierId, (int) $doc['journal_entry_id'])
            : [];
        return [
            // Doklad uložený bez partnera (před doplňováním z faktury) ukáže na PDF
            // odběratele/dodavatele placené faktury; v DB se nic nepřepisuje.
            'document'     => $this->fillPartnerFromLinkedDocument($supplierId, $doc),
            'supplier'     => $this->loadSupplier($supplierId, (string) $doc['issue_date']),
            'posting'      => $posting,
            // Údaje evidence tržby jako na účtence pro zákazníka; bez tržby prázdné.
            'eet'          => (new EetReceiptRecords($this->db))->forCashDocument($supplierId, $id),
            'generated_at' => date('Y-m-d'),
        ];
    }

    /**
     * Úhrada faktury bez partnera převezme odběratele (FV) nebo dodavatele (PF) placeného
     * dokladu, stejně jako automatické vyrovnání v {@see CashSettlementService}. Partner
     * zadaný uživatelem má přednost; doplní se jen prázdné údaje.
     *
     * @param array<string,mixed> $doc
     * @return array<string,mixed>
     */
    private function fillPartnerFromLinkedDocument(int $supplierId, array $doc): array
    {
        if (self::nullableString($doc['partner_name'] ?? null) !== null) {
            return $doc;
        }
        $purpose = (string) ($doc['purpose'] ?? '');
        if ($purpose === 'invoice_payment' && ($doc['invoice_id'] ?? null) !== null) {
            $sql = 'SELECT c.company_name, c.ic, c.dic FROM invoices i
                      JOIN clients c ON c.id = i.client_id
                     WHERE i.id = ? AND i.supplier_id = ?';
            $linkedId = (int) $doc['invoice_id'];
        } elseif ($purpose === 'purchase_payment' && ($doc['purchase_invoice_id'] ?? null) !== null) {
            $sql = 'SELECT c.company_name, c.ic, c.dic FROM purchase_invoices pi
                      JOIN clients c ON c.id = pi.vendor_id
                     WHERE pi.id = ? AND pi.supplier_id = ?';
            $linkedId = (int) $doc['purchase_invoice_id'];
        } else {
            return $doc;
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$linkedId, $supplierId]);
        $partner = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($partner)) {
            return $doc;
        }
        $doc['partner_name'] = self::nullableString($partner['company_name']);
        $doc['partner_ic'] = self::nullableString($doc['partner_ic'] ?? null) ?? self::nullableString($partner['ic']);
        $doc['partner_dic'] = self::nullableString($doc['partner_dic'] ?? null) ?? self::nullableString($partner['dic']);
        return $doc;
    }

    /** @return array<string,mixed> */
    private function loadSupplier(int $supplierId, string $atDate): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT company_name, street, city, zip, ic, dic, is_vat_payer
               FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return [];
        }
        // Patička PDF nese plátcovství k datu vystavení DOKLADU (historie),
        // ne dnešní cache — doklad z období plátcovství ho musí ukazovat i po zrušení registrace.
        $row['is_vat_payer'] = $this->vatStatus->isVatPayerAt($supplierId, $atDate) ? 1 : 0;
        return $row;
    }

    /**
     * @return list<array{side:string, amount:float, account_code:string, account_name:string}>
     */
    private function loadPostingLines(int $supplierId, int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT jel.side, jel.signed_amount AS amount, coa.account_code, coa.name AS account_name
               FROM journal_entry_lines jel
               JOIN chart_of_accounts coa ON coa.id = jel.account_id
              WHERE jel.entry_id = ? AND jel.supplier_id = ?
              ORDER BY jel.line_no ASC, jel.id ASC'
        );
        $stmt->execute([$entryId, $supplierId]);
        return array_map(static fn (array $r): array => [
            'side'         => (string) $r['side'],
            'amount'       => (float) $r['amount'],
            'account_code' => (string) $r['account_code'],
            'account_name' => (string) ($r['account_name'] ?? ''),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @param list<array<string,mixed>> $vatLines
     */
    private function sumBase(array $vatLines): float
    {
        $sum = 0.0;
        foreach ($vatLines as $vl) {
            $sum += (float) $vl['base_amount'];
        }
        return round($sum, 2);
    }

    /**
     * Finalizuje měnu/kurz/částky dokladu dle MĚNY POKLADNY (§11 valutová pokladna).
     *
     * CZK pokladna: currency_code='CZK', fx_rate=1, amount_foreign=NULL, total_amount
     * beze změny (chování v1 zcela zachováno). Valutová pokladna: total_amount =
     * amount_foreign × kurz ČNB k datu vystavení (CZK ekvivalent = autoritativní pro
     * deník i CZK zůstatek); kurz z klienta ČNB (cache-first), nebo ruční fx_rate override.
     *
     * @param array<string,mixed> $doc
     * @param array<string,mixed> $register
     * @return array<string,mixed>
     */
    private function resolveCurrency(array $doc, array $register): array
    {
        $currency = strtoupper(trim((string) ($register['currency_code'] ?? 'CZK')));
        if ($currency === 'CZK') {
            $doc['currency_code']  = 'CZK';
            $doc['fx_rate']        = 1.0;
            $doc['amount_foreign'] = null;
            return $doc;
        }

        // Nepodporovaný účel odmítni DŘÍV, než se řeší kurz. Kurz na výsledku nic nemění
        // (doklad stejně neprojde) a lookup ČNB by přebil skutečný důvod technickým
        // 'fx_rate_unavailable' — uživatel by pak doplňoval kurz do dokladu, který
        // valutová pokladna nepodpoří tak jako tak. validateDoc() kontrolu opakuje
        // (defense-in-depth pro ostatní vstupní body), je idempotentní.
        if (!in_array((string) ($doc['purpose'] ?? ''), ['sale', 'purchase', 'other'], true)) {
            throw new CashException(
                'foreign_register_purpose_unsupported',
                'Valutová pokladna zatím podporuje jen prodej, nákup a ostatní pohyb — úhrady faktur a převody veďte v korunové pokladně.',
            );
        }

        // Částka v cizí měně: primárně amount_foreign; fallback total_amount (FE, které
        // valutovou pokladnu neumí, pošle částku jako total_amount).
        $foreign = round((float) ($doc['amount_foreign'] ?? $doc['total_amount'] ?? 0), 2);
        if (self::cents($foreign) <= 0) {
            throw new CashException('validation', 'Částka v cizí měně musí být větší než 0.');
        }
        $rate = (float) ($doc['fx_rate'] ?? 0);
        if ($rate <= 0) {
            $info = $this->cnb->getRate($currency, new DateTimeImmutable((string) $doc['issue_date']));
            if ($info === null) {
                throw new CashException(
                    'fx_rate_unavailable',
                    'Kurz ČNB pro měnu ' . $currency . ' k ' . (string) $doc['issue_date'] . ' není k dispozici — doplňte kurz.',
                );
            }
            $rate = (float) $info['rate'];
        }
        $doc['currency_code']  = $currency;
        $doc['fx_rate']        = round($rate, 6);
        $doc['amount_foreign'] = $foreign;

        // DPH rozpad: §4/12 — daň se NEPOČÍTÁ cizím kurzem, jen se HOTOVÝ rozpad (základ+daň
        // per sazba) převede kurzem DOKLADU na CZK. CZK total = Σ převedených řádků (invariant
        // Σ(základ+daň)_CZK == total_amount_CZK je pak splněn přesně z konstrukce). Bez DPH:
        // total = amount_foreign × kurz.
        if (($doc['vat_mode'] ?? 'none') === 'vat' && !empty($doc['vat_lines'])) {
            [$doc['vat_lines'], $doc['total_amount']] = $this->convertVatLinesToCzk($doc['vat_lines'], $rate);
        } else {
            $doc['total_amount'] = round($foreign * $rate, 2);
        }
        return $doc;
    }

    /**
     * Převede DPH rozpad z měny dokladu na CZK kurzem dokladu (§4/12): každý řádek
     * base_amount/vat_amount × kurz, zaokrouhlený na haléře. CZK total = Σ(základ+daň)
     * všech řádků → přesná rovnost s total_amount (žádné dodatečné dorovnání 648/548;
     * doklad se skládá z položek, ne naopak). Cizoměnové částky rozpadu jsou jen
     * pro zobrazení (v DB se ukládá CZK, jako u faktury).
     *
     * @param list<array<string,mixed>> $lines
     * @return array{0: list<array{vat_rate:float, base_amount:float, vat_amount:float}>, 1: float}
     */
    private function convertVatLinesToCzk(array $lines, float $rate): array
    {
        $out = [];
        $totalCents = 0;
        foreach ($lines as $l) {
            $baseCents = (int) round(((float) $l['base_amount']) * $rate * 100.0);
            $vatCents  = (int) round(((float) $l['vat_amount']) * $rate * 100.0);
            $out[] = [
                'vat_rate'    => round((float) $l['vat_rate'], 2),
                'base_amount' => $baseCents / 100.0,
                'vat_amount'  => $vatCents / 100.0,
                // Klasifikace odpočtu / uznatelnosti přepočtem měny neprochází změnou (M-7).
                // Totéž platí o příznaku majetku pro ř. 47 (migrace 1784).
                'vat_deduction'         => $l['vat_deduction'] ?? 'full',
                'vat_deduction_percent' => $l['vat_deduction_percent'] ?? 100.0,
                'tax_treatment'         => $l['tax_treatment'] ?? 'deductible',
                'is_fixed_asset'        => !empty($l['is_fixed_asset']),
            ];
            $totalCents += $baseCents + $vatCents;
        }
        return [$out, $totalCents / 100.0];
    }

    /**
     * Doplní cizoměnovou stopu (currency_code/fx_rate/amount_foreign) na řádek analytiky
     * pokladny (211<suffix>) u valutového dokladu — nosič cizoměnové pozice pro přecenění
     * §24/6 (ClosingRepository::bankProposals ho vidí a FxRevaluationService přecení). CZK
     * doklad → beze změny (chování v1 zachováno). Protiúčty (602/501/343/261…) zůstávají CZK.
     *
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     * @return list<array<string,mixed>>
     */
    private function attachCashFx(array $lines, array $doc, string $cashAccount): array
    {
        $currency = strtoupper((string) ($doc['currency_code'] ?? 'CZK'));
        if ($currency === 'CZK' || ($doc['amount_foreign'] ?? null) === null) {
            return $lines;
        }
        $foreign = abs(round((float) $doc['amount_foreign'], 2));
        $rate = (float) ($doc['fx_rate'] ?? 0);
        foreach ($lines as $i => $line) {
            if (($line['account_code'] ?? null) === $cashAccount) {
                $lines[$i]['currency_code']  = $currency;
                $lines[$i]['fx_rate']        = $rate;
                $lines[$i]['amount_foreign'] = $foreign;
            }
        }
        return $lines;
    }

    /**
     * Normalizuje vstup na kanonický tvar (klíče shodné s DB řádkem doc).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function normalize(array $data): array
    {
        $purpose = (string) ($data['purpose'] ?? '');
        $docType = (string) ($data['doc_type'] ?? '');
        $vatMode = ($data['vat_mode'] ?? 'none') === 'vat' ? 'vat' : 'none';
        $issueDate = trim((string) ($data['issue_date'] ?? ''));
        $taxDate = $vatMode === 'vat'
            ? (self::isDate((string) ($data['tax_date'] ?? '')) ? (string) $data['tax_date'] : $issueDate)
            : null;

        $vatLines = [];
        if ($vatMode === 'vat' && is_array($data['vat_lines'] ?? null)) {
            foreach ($data['vat_lines'] as $vl) {
                if (!is_array($vl)) {
                    continue;
                }
                // M-7: rozsah nároku na odpočet (§ 75/76) a uznatelnost pro daň z příjmů
                // (§ 24/25). Migrace 1120 sloupce zavedla a peněžní deník i
                // TaxExpenseAllocationCalculator je čtou, ale žádná cesta je nezapisovala —
                // hotovostní nákup byl proto v daňové evidenci VŽDY plně daňový a odpočet
                // vždy 100 %. Analogie `purchase_invoice_vat_allocations`.
                $vatLines[] = [
                    'vat_rate'    => round((float) ($vl['vat_rate'] ?? 0), 2),
                    'base_amount' => round((float) ($vl['base_amount'] ?? 0), 2),
                    'vat_amount'  => round((float) ($vl['vat_amount'] ?? 0), 2),
                    'vat_deduction'         => self::enumOrDefault(
                        $vl['vat_deduction'] ?? null,
                        self::VAT_DEDUCTIONS,
                        'full',
                    ),
                    'vat_deduction_percent' => self::percent($vl['vat_deduction_percent'] ?? null),
                    'tax_treatment'         => self::enumOrDefault(
                        $vl['tax_treatment'] ?? null,
                        self::TAX_TREATMENTS,
                        'deductible',
                    ),
                    // L-4: hotovostní pořízení dlouhodobého majetku (ř. 47 přiznání,
                    // doplňující údaj k odpočtu). Příznak dává smysl jen u výdajového
                    // dokladu — u příjmového je to tržba, ne pořízení (migrace 1784).
                    'is_fixed_asset'        => $docType === 'out' && !empty($vl['is_fixed_asset']),
                ];
            }
            $vatLines = self::recomputeVatLines($vatLines);
        }

        return [
            'register_id'          => (int) ($data['register_id'] ?? 0),
            'doc_type'             => $docType,
            'purpose'              => $purpose,
            'issue_date'           => $issueDate,
            'tax_date'             => $taxDate,
            'partner_name'         => self::nullableString($data['partner_name'] ?? null),
            'partner_ic'           => self::nullableString($data['partner_ic'] ?? null),
            'partner_dic'          => self::nullableString($data['partner_dic'] ?? null),
            'description'          => trim((string) ($data['description'] ?? '')),
            'vat_mode'             => $vatMode,
            'total_amount'         => round((float) ($data['total_amount'] ?? 0), 2),
            // Měna/kurz/cizoměnová částka se finalizují v resolveCurrency() dle měny
            // pokladny; tady jen surový passthrough vstupu (valutová pokladna).
            'currency_code'        => 'CZK',
            'fx_rate'              => isset($data['fx_rate']) && (float) $data['fx_rate'] > 0 ? round((float) $data['fx_rate'], 6) : null,
            'amount_foreign'       => isset($data['amount_foreign']) && $data['amount_foreign'] !== null && $data['amount_foreign'] !== ''
                ? round((float) $data['amount_foreign'], 2) : null,
            'rule_key'             => self::nullableString($data['rule_key'] ?? null),
            'counter_account_code' => self::nullableString($data['counter_account_code'] ?? null),
            // Zakázka (issue #29) — hotovostní náklad akce (vstupenky, drobné nákupy).
            'project_id'           => isset($data['project_id']) && (int) $data['project_id'] > 0 ? (int) $data['project_id'] : null,
            'invoice_id'           => isset($data['invoice_id']) && (int) $data['invoice_id'] > 0 ? (int) $data['invoice_id'] : null,
            'purchase_invoice_id'  => isset($data['purchase_invoice_id']) && (int) $data['purchase_invoice_id'] > 0 ? (int) $data['purchase_invoice_id'] : null,
            'status'               => 'draft',
            'vat_lines'            => $vatLines,
        ];
    }

    /**
     * Přepočte rozpad DPH na backendu podle § 37 odst. 2 — daň koeficientem z ceny
     * včetně daně, základ jako zbytek. Autoritativní je tedy jen BRUTTO řádku
     * (`base + vat`) a sazba; poslaný rozpad se přepíše.
     *
     * Proč: pokladna byla jediné místo, kde byla hodnota z frontendu autoritativní.
     * `validateVatLines()` ověřovala pouze `Σ(základ+daň) == celkem`, takže při brutto
     * 121 Kč a sazbě 21 % projde **12 101** různých rozpadů, přestože zákonný je právě
     * jeden (daň 21,00). Klient — vlastní i cizí přes API — tak mohl odvést libovolně
     * nízkou daň. Kontrola součtu tuhle třídu chyb nezachytí z principu.
     *
     * Proč se tím nerozbije zadání ZDOLA (§ 37/1): přepočet je vůči němu idempotentní.
     * Změřeno na 10 000 000 kombinací (0,01–50 000 Kč × sazby 12 a 21 %) —
     * `private/scripts/cash_vat_split_sweep.php`: **nula** rozdílů. Rozpad zadaný zdola
     * projde přepočtem shora beze změny, takže oba režimy frontendu zůstávají platné.
     *
     * Počítá se SSOT `InvoiceMath::compute()` v režimu shora — týž kód, kterým se
     * počítají faktury, včetně distribuce zaokrouhlovacího rezidua per sazba (dva řádky
     * téže sazby dají dohromady přesně daň z jejich součtu). Vlastní varianta vzorce by
     * byla přesně ta divergence duplicit, kterou má audit vymýtit.
     *
     * Volá se v `normalize()`, tedy v MĚNĚ DOKLADU a před `resolveCurrency()`:
     * podle § 4 odst. 12 se daň cizím kurzem nepočítá, kurzem se převádí až hotový rozpad.
     *
     * @param list<array{vat_rate:float, base_amount:float, vat_amount:float}> $lines
     * @return list<array{vat_rate:float, base_amount:float, vat_amount:float}>
     */
    private static function recomputeVatLines(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $items = [];
        foreach ($lines as $l) {
            $items[] = [
                'quantity'                => 1,
                'unit_price_without_vat'  => round($l['base_amount'] + $l['vat_amount'], 2),
                'vat_rate_snapshot'       => $l['vat_rate'],
            ];
        }

        $computed = InvoiceMath::compute($items, false, true)['items'];

        $out = [];
        foreach ($lines as $i => $l) {
            // Přepočet se týká jen ČÁSTEK — klasifikace odpočtu / uznatelnosti (M-7)
            // i příznak majetku pro ř. 47 (L-4) jsou vstup uživatele a přes přepočet
            // musí projít beze změny.
            $out[] = [
                'vat_rate'    => $l['vat_rate'],
                'base_amount' => $computed[$i]['base'],
                'vat_amount'  => $computed[$i]['vat'],
                'vat_deduction'         => $l['vat_deduction'] ?? 'full',
                'vat_deduction_percent' => $l['vat_deduction_percent'] ?? 100.0,
                'tax_treatment'         => $l['tax_treatment'] ?? 'deductible',
                'is_fixed_asset'        => !empty($l['is_fixed_asset']),
            ];
        }
        return $out;
    }

    /** @param list<string> $allowed */
    private static function enumOrDefault(mixed $value, array $allowed, string $default): string
    {
        $v = is_string($value) ? strtolower(trim($value)) : '';
        return in_array($v, $allowed, true) ? $v : $default;
    }

    /** Koeficient odpočtu v procentech, ořezaný do 0–100 (default plný nárok). */
    private static function percent(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 100.0;
        }
        return round(max(0.0, min(100.0, (float) $value)), 2);
    }

    /**
     * M-4: úhrada ZÁLOHOVÉ faktury hotově spouští kaskádu — {@see applySideEffects()}
     * vystaví buď finální fakturu z proformy, nebo daňový doklad k přijaté platbě
     * (§ 28 ZDPH). Storno ani tvrdé smazání pokladního dokladu tyhle doklady zrušit
     * neumí (jsou v DPH evidenci a mají vlastní číselnou řadu), takže by po sobě
     * nechalo vystavenou fakturu proti proformě vrácené do neuhrazeného stavu.
     *
     * Odmítáme proto s návodem, co zrušit dřív — symetricky k tomu, jak se
     * {@see CashSettlementService::NON_SETTLEABLE_INVOICE_TYPES} proformám vyhýbá.
     * Stornovaný navazující doklad překážka není.
     *
     * @param array<string,mixed> $doc
     */
    private function assertNoFollowUpDocuments(int $supplierId, array $doc): void
    {
        if (($doc['purpose'] ?? null) !== 'invoice_payment' || ($doc['invoice_id'] ?? null) === null) {
            return;
        }
        $invoiceId = (int) $doc['invoice_id'];
        if ($this->invoiceType($supplierId, $invoiceId) !== 'proforma') {
            return;
        }

        // Finální faktura z proformy: vazba parent_invoice_id (FinalFromProformaCreator), nebo
        // faktura čerpající proformu odpočtovým řádkem spolu s dalšími zálohami.
        $finalRow = \MyInvoice\Service\Invoice\AdvanceDrawLinks::firstFinalOf(
            $this->db->pdo(), $supplierId, $invoiceId, ['draft', 'issued', 'sent', 'reminded', 'paid'],
        );
        $final = $finalRow === null ? false : (string) ($finalRow['varsymbol'] ?? '');
        if ($final !== false) {
            throw new CashException(
                'followup_document_exists',
                'K této úhradě zálohy už je vystavena finální faktura ' . (string) $final
                    . ' — zrušte nejdřív ji, teprve pak pokladní doklad.',
                409,
            );
        }

        // DDKP k TÉTO platbě (jiné platby téže proformy překážka nejsou).
        if (($doc['invoice_payment_id'] ?? null) === null) {
            return;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT td.varsymbol
               FROM invoice_payments ip
               JOIN invoices td ON td.id = ip.tax_document_invoice_id AND td.supplier_id = ?
              WHERE ip.id = ? AND td.status <> 'cancelled'
              LIMIT 1"
        );
        $stmt->execute([$supplierId, (int) $doc['invoice_payment_id']]);
        $ddkp = $stmt->fetchColumn();
        if ($ddkp !== false) {
            throw new CashException(
                'followup_document_exists',
                'K této úhradě zálohy už je vystaven daňový doklad k přijaté platbě '
                    . (string) $ddkp . ' — zrušte nejdřív jeho, teprve pak pokladní doklad.',
                409,
            );
        }
    }

    private function hasPayrollMatches(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM payroll_payment_matches WHERE supplier_id = ? AND cash_document_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$supplierId, $id]);
        return $stmt->fetchColumn() !== false;
    }

    private function assertPayrollTaxEvidenceYearOpen(int $supplierId, string $date): void
    {
        try {
            TaxEvidenceYearLock::assertOpenForMovementMutation($this->db, $supplierId, $date, isTaxEvidenceDocument: true);
        } catch (\DomainException $e) {
            throw new CashException(TaxEvidenceYearLock::ERROR_CODE, $e->getMessage(), 409);
        }
    }

    private function assertTaxDateUnlocked(int $supplierId, string $date): void
    {
        if ($this->documentLocks->forDate($supplierId, $date)->dateLocked) {
            throw new CashException(
                'date_locked',
                'Daňové období je uzamčené; pokladní doklad v něm nelze zaúčtovat ani stornovat.',
                409,
            );
        }
    }

    private static function nullableString(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }

    private static function isDate(string $v): bool
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v;
    }

    private static function cents(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100.0);
    }
}
