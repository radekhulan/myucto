<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Service\Integration\WebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Codebook\UnitPrecision;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\StockDocumentRepository;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Repository\StockLandedCostRepository;
use MyInvoice\Repository\StockTakeRepository;
use MyInvoice\Repository\StockTrackingRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Accounting\Closing\DocumentSeriesService;
use PDO;

/**
 * Skladové doklady PRI/VYD/PRE (Epic SKLAD) — lifecycle draft → posted → reversed
 * (vzor CashDocumentService). Způsob B: post/reverse NEGENERUJE deníkový zápis,
 * jen skladovou evidenci (stock_levels + skladová kniha).
 *
 * Souběh (B3, ZÁVAZNÉ pořadí zámků): hlavička dokladu FOR UPDATE → řádky
 * stock_levels přes StockLevelService::lockLevels (deterministicky
 * (warehouse_id, stock_item_id) ASC; u převodky OBA sklady v jednom zámku)
 * → číselná řada (DocumentSeriesService FOR UPDATE) až PO kontrole zásob
 * (číslo řady se při 409 nesmí propálit). Deadlock 1213 → jeden retry celé
 * transakce (jen když transakci vlastníme).
 *
 * Storno (§4.4) = protidoklad v PŮVODNÍ ceně (hodnotově neutrální) se stejným
 * doc_date; mutace stavů při stornu probíhá výhradně replayem ledgeru
 * (StockRecomputeService), který storno-výdeje drží ve fixní původní hodnotě.
 *
 * Activity log neřeší service, ale volající Action (vzor CashDocumentService).
 */
final class StockDocumentService
{
    /** Volby řádku příjemky, které po zaúčtování zapisují na kartu; nastavit je smí jen `stock.items.write`. */
    public const CARD_WRITE_OPTIONS = ['remember_seller_code', 'fill_intrastat'];

    private const DOC_TYPES = ['receipt', 'issue', 'transfer'];
    private const ORIGINS   = ['manual', 'invoice', 'credit_note', 'purchase_invoice', 'inventory', 'purchase_order'];

    /** doc_type → kód číselné řady (PRI/VYD/PRE). */
    private const SERIES = [
        'receipt'  => 'stock_in',
        'issue'    => 'stock_out',
        'transfer' => 'stock_transfer',
    ];

    /** doc_type protidokladu při stornu. */
    private const REVERSE_TYPE = [
        'receipt'  => 'issue',
        'issue'    => 'receipt',
        'transfer' => 'transfer',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly StockLevelService $levels,
        private readonly StockDocumentRepository $docs,
        private readonly DocumentSeriesService $series,
        private readonly AccountingPeriodRepository $periods,
        private readonly StockRecomputeService $recompute,
        private readonly \MyInvoice\Repository\StockValuationSnapshotRepository $snapshots,
        private readonly WarehouseRepository $warehouses,
        private readonly StockItemRepository $items,
        private readonly StockTakeRepository $takes,
        private readonly StockLandedCostRepository $landedCosts,
        private readonly StockReferenceGuard $references,
        private readonly PurchaseOrderStateService $orderStates,
        private readonly \MyInvoice\Service\Eshop\Pricing\CatalogPriceJobService $priceJobs,
        private readonly FulfillmentSourceClaimGuard $fulfillmentClaims,
        private readonly TrackingAllocationService $tracking,
        private readonly StockCommitmentService $commitments,
        private readonly UnitPrecision $unitPrecision,
        private readonly ReceiptCardUpdater $cardUpdates,
        private readonly StockAcquisitionCostService $acquisitionCosts,
        private readonly StockLocationService $locations,
        private readonly StockTrackingRepository $trackingStock,
        private readonly StockFifoService $fifo,
        private readonly StockFifoAccountingService $fifoAccounting,
        private readonly StockFifoBookValuation $fifoBook,
        private readonly StockAccountingPosting $stockPosting,
        private readonly StockWarehouseAnalytics $analytics,
        private readonly StockDatedCostAdjustment $datedCosts,
    ) {}

    // ── CRUD draftu ──────────────────────────────────────────────────────────────

    /**
     * Založí draft dokladu (hlavička + řádky). B10: neaktivní karta blokuje
     * NOVÉ řádky draftu (422) — post existujícího draftu neblokuje.
     *
     * `checkUnitDecimals` zapíná kontrolu desetinných míst množství podle jednotky
     * karty (2036). Zapíná ji jen ruční zadání (HTTP); automatické doklady k fakturám,
     * importy, inventury a kompletace převádějí už vzniklá data a zůstávají beze změny.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed> doklad vč. řádků
     */
    public function create(int $supplierId, array $body, ?int $userId, bool $blockInactiveItems = true, bool $checkUnitDecimals = false): array
    {
        // blockInactiveItems=false: auto-výdejka k FV (B10/§5.7 — deaktivovaná karta
        // ve starém draftu vystavení NEblokuje, jen post vrátí warning).
        [$header, $lines] = $this->validateBody($supplierId, $body, blockInactiveItems: $blockInactiveItems, checkUnitDecimals: $checkUnitDecimals);
        $header['created_by'] = $userId;

        return $this->runInTransaction(function () use ($supplierId, $header, $lines, $body): array {
            $costs = [];
            if ($header['doc_type'] === 'receipt'
                && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $header['doc_date'], currentRead: true)) {
                $costs = $body['landed_costs'] ?? [];
                self::assertLandedCostList('receipt', $costs);
            }
            $id = $this->docs->insertHeader($supplierId, $header);
            foreach ($lines as $line) {
                $line['document_id'] = $id;
                $this->docs->insertLine($supplierId, $line);
            }
            if ($costs !== []) {
                $this->acquisitionCosts->applyLandedCosts($supplierId, $id, $header['doc_date'], $costs, allocate: false);
                $persisted = $this->landedCosts->listForDocument($supplierId, $id);
                $this->reallocateLandedCosts($supplierId, $id, $header['doc_date'], $persisted);
            }
            $doc = $this->docs->findWithLines($supplierId, $id);
            if ($doc === null) {
                throw new StockException('not_found', 'Skladový doklad se nepodařilo založit.', 500);
            }
            if ($costs !== []) {
                $doc['landed_costs'] = $persisted;
            }
            return $doc;
        });
    }

    /**
     * Úprava draftu (jen status=draft) — přepis hlavičky + replace řádků.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function updateDraft(int $supplierId, int $id, array $body, ?int $userId, bool $checkUnitDecimals = false): array
    {
        return $this->runInTransaction(function () use ($supplierId, $id, $body, $checkUnitDecimals): array {
            $existing = $this->docs->lockForPost($supplierId, $id);
            if ($existing === null) {
                throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
            }
            $this->fulfillmentClaims->assertMutable($supplierId, $id);
            if ($existing['status'] !== 'draft') {
                throw new StockException('not_draft', 'Upravovat lze jen rozpracovaný (draft) doklad.', 409);
            }
            // Vynechaný klíč ponechá uloženou hodnotu, explicitní null/"" ji smaže.
            foreach (['doc_type', 'origin', 'warehouse_id', 'warehouse_to_id', 'doc_date', 'description',
                'partner_name', 'invoice_id', 'purchase_invoice_id', 'purchase_order_id', 'stock_take_id',
                'allow_over_delivery', 'accounting_purpose'] as $key) {
                if (!array_key_exists($key, $body)) {
                    $body[$key] = $existing[$key];
                }
            }
            // B10 blokuje jen řádky poslané v těle; vynechané řádky jsou už uložené.
            $linesSent = array_key_exists('lines', $body);
            if (!$linesSent) {
                $body['lines'] = $this->docs->lines($supplierId, $id);
            }
            // Desetinná místa (2036) jen u poslaných řádků, uložené zůstávají, jak jsou.
            [$header, $lines] = $this->validateBody($supplierId, $body, blockInactiveItems: $linesSent, checkUnitDecimals: $checkUnitDecimals && $linesSent);
            // Poslané landed_costs nahradí uložené vedlejší náklady (přidání, úprava i smazání).
            // Příjemka s uloženými náklady jimi řídí extra_cost řádků, poslané extra_cost se nebere.
            $costsSent = array_key_exists('landed_costs', $body);
            if ($costsSent) {
                self::assertLandedCostList($header['doc_type'], $body['landed_costs']);
            }
            $storedCosts = $this->landedCosts->listForDocument($supplierId, $id);
            // Příjemka bez uložených nákladů drží extra_cost řádků tak, jak je klient poslal
            // (ruční částky i náklad rozpuštěný editorem); seznam by je přepsal.
            $stockA = $header['doc_type'] === 'receipt' && StockAccountingMethod::isA(
                $this->db->pdo(), $supplierId, $header['doc_date'], currentRead: true,
            );
            if ($stockA && !$costsSent && $storedCosts === []) {
                self::assertDocumentedExtraCost($lines, []);
            }
            if (!$stockA && $costsSent && $storedCosts === [] && $body['landed_costs'] !== []) {
                throw new StockException('invalid_document', 'Seznam vedlejších nákladů jde upravit jen u příjemky, která uložené náklady má. Jinak je zadejte do řádků.', 422);
            }
            if (!$this->docs->updateDraftHeader($supplierId, $id, $header)) {
                throw new StockException('not_draft', 'Doklad se během úpravy změnil.', 409);
            }
            $this->docs->replaceLines($supplierId, $id, $lines);
            if ($costsSent) {
                $this->acquisitionCosts->replaceLandedCosts($supplierId, $id, array_values($body['landed_costs']));
            }
            $persistedCosts = $this->landedCosts->listForDocument($supplierId, $id);
            // Smazání posledního nákladu vynuluje jeho podíl.
            if ($persistedCosts !== [] || $storedCosts !== [] || ($stockA && $costsSent)) {
                $this->reallocateLandedCosts($supplierId, $id, (string) $header['doc_date'], $persistedCosts);
            }
            $doc = $this->docs->findWithLines($supplierId, $id);
            if ($doc === null) {
                throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
            }
            if ($doc['doc_type'] === 'receipt') {
                $doc['landed_costs'] = $persistedCosts;
            }
            return $doc;
        });
    }

    /** Seznam vedlejších nákladů z těla úpravy: jen u příjemky, každá položka s kladnou částkou. */
    private static function assertLandedCostList(string $docType, mixed $costs): void
    {
        if ($docType !== 'receipt' || !is_array($costs) || !array_is_list($costs)) {
            throw new StockException('invalid_document', 'Vedlejší náklady patří jen ke konceptu příjemky jako seznam.', 422);
        }
        foreach ($costs as $i => $cost) {
            $amount = is_array($cost) ? ($cost['amount'] ?? null) : null;
            if (!is_numeric($amount) || !((float) $amount >= 0.01 && (float) $amount <= 999_999_999_999.99)) {
                throw new StockException('invalid_document', 'Částka vedlejšího nákladu musí být od 0,01 do 999 999 999 999,99.', 422, ['index' => $i]);
            }
            $description = $cost['description'] ?? null;
            if ($description !== null && (!is_string($description) || mb_strlen($description, 'UTF-8') > 255)) {
                throw new StockException('invalid_document', 'Popis vedlejšího nákladu musí být text o nejvýše 255 znacích.', 422, ['index' => $i]);
            }
        }
    }

    private static function assertDocumentedExtraCost(array $lines, array $costs): void
    {
        $allocated = array_sum(array_map(
            static fn (array $line): int => StockValuation::valueToC($line['extra_cost'] ?? '0'),
            $lines,
        ));
        $documented = array_sum(array_map(
            static fn (array $cost): int => StockValuation::valueToC($cost['amount']),
            $costs,
        ));
        if ($allocated !== $documented) {
            throw new StockException('stock_landed_cost_source',
                'Vedlejší náklad způsobu A musí odkazovat na zaúčtovanou položku přijaté faktury.', 422);
        }
    }

    /** @param list<array<string,mixed>> $costs */
    private function reallocateLandedCosts(int $supplierId, int $documentId, string $docDate, array $costs, array $preserveExtra = []): void
    {
        $lines = $this->docs->lines($supplierId, $documentId);
        if ($lines === []) {
            return;
        }
        $allocLines = array_map(LandedCostAllocator::receiptBasis(...), $lines);
        $allocCosts = array_map(static fn (array $cost): array => [
            'amount' => StockValuation::valueToC((string) $cost['amount']),
            'allocation' => (string) $cost['allocation'],
        ], $costs);
        $extraPerLine = LandedCostAllocator::allocate($allocLines, $allocCosts);
        foreach ($lines as $index => $line) {
            $baseC = $allocLines[$index]['value'];
            $extraC = ($extraPerLine[$index] ?? 0) + ($preserveExtra[$index] ?? 0);
            $this->docs->updateLineValuation(
                $supplierId,
                (int) $line['id'],
                (string) $line['unit_cost'],
                StockValuation::cToDecimal($baseC + $extraC),
                StockValuation::cToDecimal($extraC),
                $docDate,
            );
        }
    }

    private function exactReceiptLines(int $supplierId, int $documentId, array $lines, array $amounts): array
    {
        $costs = $this->landedCosts->listForDocument($supplierId, $documentId);
        $preserve = self::unallocatedLandedCosts($lines, $costs);
        $base = array_map(static fn (array $line): array =>
            LandedCostAllocator::receiptBasis($line, StockValuation::valueToC($amounts[$line['id']])), $lines);
        $allocation = LandedCostAllocator::allocate($base, array_map(static fn (array $cost): array => [
            'amount' => StockValuation::valueToC($cost['amount']), 'allocation' => $cost['allocation'],
        ], $costs));
        foreach ($lines as $index => &$line) {
            $value = $base[$index]['value'];
            $extra = ($allocation[$index] ?? 0) + $preserve[$index];
            $line['unit_cost'] = StockValuation::microToDecimal(StockValuation::avgUnitCostMicro($base[$index]['qty'], $value));
            $line['extra_cost'] = StockValuation::cToDecimal($extra);
            $line['value_total'] = StockValuation::cToDecimal($value + $extra);
        }
        unset($line);
        return $lines;
    }

    public function canUpdateBookLandedCosts(int $supplierId, array $document): bool
    {
        if ($document['status'] !== 'posted' || $document['doc_type'] !== 'receipt'
            || !in_array($document['origin'], ['manual', 'purchase_invoice', 'purchase_order'], true)) return false;
        $dated = ($document['accounting_purpose'] ?? null) === 'receipt'
            && StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'settlements');
        $periodFilter = $dated ? '' : " AND p.status = 'open' AND p.approved_at IS NULL";
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM stock_documents d JOIN supplier s ON s.id = d.supplier_id
            JOIN accounting_periods p ON p.supplier_id = d.supplier_id AND d.doc_date BETWEEN p.starts_on AND p.ends_on
                $periodFilter
            WHERE d.id = ? AND d.supplier_id = ? AND d.status = 'posted'
              AND (d.doc_date >= s.stock_fifo_accounting_from OR d.accounting_purpose = 'receipt')
              AND (d.accounting_purpose IS NULL OR d.accounting_purpose = 'receipt')
              AND (s.stock_history_locked_until IS NULL OR d.doc_date > s.stock_history_locked_until)
              AND d.history_import_job_id IS NULL AND d.fifo_assembly_issue_document_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM product_assemblies a WHERE a.supplier_id = d.supplier_id AND a.receipt_document_id = d.id)
              AND NOT EXISTS (SELECT 1 FROM fulfillment_returns r WHERE r.supplier_id = d.supplier_id AND r.receipt_document_id = d.id)
              AND NOT EXISTS (SELECT 1 FROM stock_documents original FORCE INDEX (idx_sd_reversal)
                  WHERE original.supplier_id = d.supplier_id AND original.reversal_document_id = d.id)
              AND NOT EXISTS (SELECT 1 FROM stock_document_lines l WHERE l.supplier_id = d.supplier_id AND l.document_id = d.id
                  AND l.fifo_return_issue_line_id IS NOT NULL)");
        $stmt->execute([(int) $document['id'], $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Důvod, proč u zaúčtované příjemky oceněné účetním FIFO nejde upravit vedlejší
     * náklady, aby ho UI ukázalo místo zmizelého tlačítka. Zatím jen uzávěrka období.
     */
    public function bookLandedCostsLockedReason(int $supplierId, array $document): ?string
    {
        if ($document['status'] !== 'posted' || $document['doc_type'] !== 'receipt'
            || !in_array($document['origin'], ['manual', 'purchase_invoice', 'purchase_order'], true)) return null;
        $stmt = $this->db->pdo()->prepare('SELECT stock_fifo_accounting_from FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $from = $stmt->fetchColumn();
        $date = (string) $document['doc_date'];
        if (($document['accounting_purpose'] ?? null) !== 'receipt'
            && (!is_string($from) || $date < $from)) return null;
        $period = $this->periods->findForDate($supplierId, $date);
        return $period !== null && ($period['status'] !== 'open' || $period['approved_at'] !== null) ? 'period_closed' : null;
    }

    public function previewBookLandedCosts(int $supplierId, int $documentId, array $costs, ?int $actorId, int $expectedRevision, ?string $correctionDate = null): array
    {
        return $this->runInTransaction(function () use ($supplierId, $documentId, $costs, $actorId, $expectedRevision, $correctionDate): array {
            $pdo = $this->db->pdo();
            $pdo->exec('SAVEPOINT stock_landed_preview');
            try {
                return $this->updateBookLandedCosts($supplierId, $documentId, $costs, $actorId, $expectedRevision, preview: true, correctionDate: $correctionDate);
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT stock_landed_preview');
                    $pdo->exec('RELEASE SAVEPOINT stock_landed_preview');
                }
            }
        });
    }

    public function updateBookLandedCosts(int $supplierId, int $documentId, array $costs, ?int $actorId,
                                        ?int $expectedRevision = null, ?string $expectedImpact = null, bool $preview = false, ?string $correctionDate = null): array
    {
        return $this->runInTransaction(function () use ($supplierId, $documentId, $costs, $actorId, $expectedRevision, $expectedImpact, $preview, $correctionDate): array {
            $pdo = $this->db->pdo();
            StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $correctionDate);
            $doc = $this->docs->lockForPost($supplierId, $documentId);
            if ($doc === null) {
                throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
            }
            if ($doc['status'] !== 'posted' || $doc['doc_type'] !== 'receipt'
                || !in_array($doc['origin'], ['manual', 'purchase_invoice', 'purchase_order'], true)) {
                throw new StockException('fifo_landed_costs_unavailable', 'Náklady lze změnit jen u zaúčtované nákupní nebo ruční příjemky.', 409);
            }
            if ($expectedRevision !== null && (int) $doc['landed_costs_revision'] !== $expectedRevision) {
                throw new StockException('stock_document_changed', 'Příjemka se mezitím změnila. Obnovte ji a upravte náklady znovu.', 409);
            }
            self::assertLandedCostList('receipt', $costs);
            $date = (string) $doc['doc_date'];
            $accountingA = StockAccountingMethod::isA($pdo, $supplierId, $date, currentRead: true);
            $canDate = $accountingA && $doc['accounting_purpose'] === 'receipt'
                && StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements');
            if ($correctionDate !== null || ($canDate && $this->datedCosts->requiresDatedCost($supplierId, $doc))) {
                if (!$canDate || !$this->canUpdateBookLandedCosts($supplierId, $doc)) {
                    throw new StockException('fifo_landed_costs_unavailable', 'Dodatečné ocenění vyžaduje běžnou nákupní příjemku a povolené vypořádání způsobu A.', 409);
                }
                return $this->updateDatedLandedCosts($supplierId, $doc, $costs, $actorId, $correctionDate ?? date('Y-m-d'), $expectedImpact, $preview);
            }
            $this->guardHistoryUnlocked($supplierId, $date);
            $this->guardPeriodOpen($supplierId, $date);
            $start = $this->fifoAccounting->lockForMovement($supplierId, $date);
            if ($preview && !$accountingA) {
                throw new StockException('stock_analytics_unavailable', 'Náhled účetního dopadu je dostupný u příjemky ve způsobu A.', 409);
            }
            $threshold = $preview || $expectedImpact !== null ? (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM stock_accounting_adjustments')->fetchColumn() : null;
            if ((!$accountingA && $start === null) || !$this->canUpdateBookLandedCosts($supplierId, $doc)) {
                throw new StockException('fifo_landed_costs_unavailable',
                    'Náklady lze upravit u běžné příjemky ve způsobu A nebo oceněné účetním FIFO.', 409);
            }
            $warehouse = (int) $doc['warehouse_id'];
            $this->warehouses->lockForStockOperation($supplierId, [$warehouse]);
            $this->guardNoOpenStockTake($supplierId, $warehouse, null);
            $lines = $this->docs->lines($supplierId, $documentId);
            $previous = $this->landedCosts->listForDocument($supplierId, $documentId);
            $preserve = self::unallocatedLandedCosts($lines, $previous);
            if ($canDate) {
                $pdo->exec('SAVEPOINT stock_landed_historical_change');
            }
            try {
                $this->acquisitionCosts->replaceLandedCosts($supplierId, $documentId, $costs);
                $saved = $this->landedCosts->listForDocument($supplierId, $documentId);
                $this->reallocateLandedCosts($supplierId, $documentId, $date, $saved, $preserve);
                $this->revalueReceipt($supplierId, $documentId, $date, $lines, $actorId, $start, $accountingA);
            } catch (StockException $error) {
                if (!$canDate || !in_array($error->errorCode, ['stock_landed_cost_later_period', 'stock_tax_assessment_active', 'stock_recompute_locked_period'], true)) {
                    throw $error;
                }
                $pdo->exec('ROLLBACK TO SAVEPOINT stock_landed_historical_change');
                return $this->updateDatedLandedCosts($supplierId, $doc, $costs, $actorId, date('Y-m-d'), $expectedImpact, $preview);
            } finally {
                if ($canDate && $pdo->inTransaction()) {
                    $pdo->exec('RELEASE SAVEPOINT stock_landed_historical_change');
                }
            }
            if ($threshold !== null) {
                $impact = $this->landedCostImpact($supplierId, $threshold);
                if ($preview) {
                    return $impact;
                }
                if (!hash_equals($impact['fingerprint'], $expectedImpact ?? '')) {
                    throw new StockException('stock_impact_changed', 'Podklady přecenění se změnily. Znovu zobrazte náhled dopadu.', 409);
                }
            }
            $pdo->prepare('UPDATE stock_documents SET landed_costs_revision = landed_costs_revision + 1
                WHERE supplier_id = ? AND id = ?')->execute([$supplierId, $documentId]);
            $this->fifoAccounting->logLandedCostChange($supplierId, $documentId, $actorId, count($saved));
            return ['landed_costs' => $saved] + $this->docs->findWithLines($supplierId, $documentId);
        });
    }

    private function updateDatedLandedCosts(int $supplierId, array $doc, array $costs, ?int $actorId, string $date,
                                            ?string $expectedImpact, bool $preview): array
    {
        if (!self::isDate($date) || !$this->datedCosts->dateAvailable($supplierId, $date, true) || $date < $doc['doc_date']) {
            throw new StockException('stock_dated_cost_period', 'Vyberte pozdější datum v otevřeném nezamčeném období způsobu A.', 409);
        }
        $this->guardHistoryUnlocked($supplierId, $date);
        $pdo = $this->db->pdo();
        $id = (int) $doc['id'];
        $stmt = $pdo->prepare('SELECT MAX(entry_date) FROM stock_dated_cost_adjustments WHERE supplier_id = ? AND document_id = ?');
        $stmt->execute([$supplierId, $id]);
        if (($stmt->fetchColumn() ?? '') > $date) {
            throw new StockException('stock_dated_cost_history', 'Datum nesmí předcházet poslední dodatečné úpravě této příjemky.', 409);
        }
        $previous = array_column($this->acquisitionCosts->landedCostReclassifications($supplierId, $id, $date), null, 'key');
        $this->acquisitionCosts->replaceLandedCosts($supplierId, $id, $costs, $date);
        $current = array_column($this->acquisitionCosts->landedCostReclassifications($supplierId, $id, $date), null, 'key');
        $components = [];
        foreach ($current + $previous as $key => $component) {
            $delta = ($current[$key]['amount'] ?? 0) - ($previous[$key]['amount'] ?? 0);
            if ($delta !== 0) {
                $components[] = array_replace($component, ['amount' => $delta]);
            }
        }
        $plan = $components === [] ? [
            'rows' => [], 'fingerprint' => hash('sha256', $id . '|' . $date), 'stock' => 0, 'expense' => 0,
        ] : $this->datedCosts->plan($supplierId, $doc, $date, $components);
        if ($preview) {
            $rows = [];
            foreach (array_slice($plan['rows'], 0, 250) as $row) {
                $rows[] = array_replace($row, [
                    'document_id' => $id, 'doc_number' => $doc['doc_number'], 'doc_date' => $date, 'doc_type' => $doc['doc_type'],
                    'old_amount' => '0.00', 'new_amount' => StockValuation::cToDecimal($plan['stock'] + $plan['expense']), 'dimensions' => [],
                ]);
            }
            return ['rows' => $rows, 'has_more' => count($plan['rows']) > 250, 'fingerprint' => $plan['fingerprint'], 'correction_date' => $date,
                'stock_value' => StockValuation::cToDecimal($plan['stock']), 'expense_value' => StockValuation::cToDecimal($plan['expense']),
                'breakdown' => StockDatedCostAdjustment::breakdown($plan)];
        }
        if ($expectedImpact === null || !hash_equals($plan['fingerprint'], $expectedImpact)) {
            throw new StockException('stock_impact_changed', 'Podklady přecenění se změnily. Znovu zobrazte náhled dopadu.', 409);
        }
        $this->datedCosts->apply($supplierId, $doc, $plan, $actorId);
        $pdo->prepare('UPDATE stock_documents SET landed_costs_revision = landed_costs_revision + 1
            WHERE supplier_id = ? AND id = ?')->execute([$supplierId, $id]);
        $saved = $this->landedCosts->listForDocument($supplierId, $id);
        $this->fifoAccounting->logLandedCostChange($supplierId, $id, $actorId, count($saved));
        return ['landed_costs' => $saved, 'correction_date' => $date] + $this->docs->findWithLines($supplierId, $id);
    }

    private function landedCostImpact(int $supplierId, int $afterId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT d.id AS document_id, d.doc_number, d.doc_date, d.doc_type,
                   j.old_amount, j.new_amount, l.line_text, a.account_code, l.side, l.signed_amount AS amount,
                   (SELECT JSON_ARRAYAGG(JSON_OBJECT('type_id', x.dimension_type_id, 'value_id', x.dimension_value_id,
                       'type_name', t.name, 'value_name', v.name) ORDER BY x.dimension_type_id)
                    FROM journal_entry_line_dimensions x
                    JOIN dimension_types t ON t.id = x.dimension_type_id
                    JOIN dimension_values v ON v.id = x.dimension_value_id AND v.type_id = x.dimension_type_id
                    WHERE x.supplier_id = l.supplier_id AND x.line_id = l.id) AS dimensions
            FROM stock_accounting_adjustments j
            JOIN stock_documents d ON d.supplier_id = j.supplier_id AND d.id = j.document_id
            JOIN journal_entry_lines l ON l.supplier_id = j.supplier_id AND l.entry_id = j.journal_entry_id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE j.supplier_id = ? AND j.id > ?
            ORDER BY d.doc_date, d.id, l.line_no, l.id");
        $stmt->execute([$supplierId, $afterId]);
        $rows = [];
        $hash = hash_init('sha256');
        $count = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['dimensions'] = json_decode($row['dimensions'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
            if (++$count <= 250) {
                $rows[] = $row;
            }
        }
        return ['rows' => $rows, 'has_more' => $count > 250, 'fingerprint' => hash_final($hash)];
    }

    /** @param array<int,string> $amounts */
    public function correctReceiptBase(int $supplierId, int $receiptId, array $amounts, ?int $actorId): void
    {
        $this->runInTransaction(function () use ($supplierId, $receiptId, $amounts, $actorId): void {
            $doc = $this->docs->lockForPost($supplierId, $receiptId);
            if ($doc === null || $doc['accounting_purpose'] !== 'receipt') {
                throw new StockException('stock_receipt_correction_unavailable', 'Oprava ceny vyžaduje potvrzenou nákupní příjemku způsobu A.', 409);
            }
            $date = $doc['doc_date'];
            $this->guardHistoryUnlocked($supplierId, $date);
            $this->guardPeriodOpen($supplierId, $date);
            if (!StockAccountingMethod::isA($this->db->pdo(), $supplierId, $date, currentRead: true)
                || !$this->canUpdateBookLandedCosts($supplierId, $doc)) {
                throw new StockException('stock_receipt_correction_unavailable', 'Oprava ceny vyžaduje potvrzenou nákupní příjemku způsobu A.', 409);
            }
            $start = $this->fifoAccounting->lockForMovement($supplierId, $date);
            $warehouse = (int) $doc['warehouse_id'];
            $this->warehouses->lockForStockOperation($supplierId, [$warehouse]);
            $this->guardNoOpenStockTake($supplierId, $warehouse, null);
            $lines = $this->docs->lines($supplierId, $receiptId);
            $byId = array_column($lines, null, 'id');
            if (array_diff_key($amounts, $byId) !== []) {
                throw new StockException('invalid_reference', 'Oprava ceny odkazuje na řádek mimo tuto příjemku.', 422);
            }

            $costs = $this->landedCosts->listForDocument($supplierId, $receiptId);
            $preserve = self::unallocatedLandedCosts($lines, $costs);
            $changed = false;
            foreach ($amounts as $lineId => $amount) {
                if (!is_string($amount) || preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $amount) !== 1) {
                    throw new StockException('invalid_document', 'Základní hodnota řádku musí být nezáporná částka v Kč.', 422);
                }
                $line = $byId[$lineId];
                $base = StockValuation::valueToC($amount);
                $extra = StockValuation::valueToC($line['extra_cost']);
                if ($base + $extra === StockValuation::valueToC($line['value_total'])) {
                    continue;
                }
                $quantity = StockValuation::qtyToT($line['qty']);
                $this->docs->updateLineValuation(
                    $supplierId, $lineId, StockValuation::microToDecimal(StockValuation::avgUnitCostMicro($quantity, $base)),
                    StockValuation::cToDecimal($base + $extra), $line['extra_cost'], $date,
                );
                $changed = true;
            }
            if ($changed) {
                $this->reallocateLandedCosts($supplierId, $receiptId, $date, $costs, $preserve);
                $this->revalueReceipt($supplierId, $receiptId, $date, $lines, $actorId, $start, true);
            }
        });
    }

    private function revalueReceipt(int $supplierId, int $documentId, string $date, array $lines, ?int $actorId,
                                   ?string $start, bool $accountingA): void
    {
        $items = array_map('intval', array_column($lines, 'stock_item_id'));
        if ($accountingA) {
            StockDatedCostAdjustment::assertCanChange($this->db->pdo(), $supplierId, $date, $items, includingDay: true);
        }
        $changed = $start === null
            ? $this->fifoBook->revalueAverage($supplierId, $date, $items)
            : $this->fifoBook->revalue($supplierId, $start, $date, $items);
        if ($accountingA) {
            $this->stockPosting->synchronize($supplierId, [$documentId, ...$changed], $actorId, landedCosts: [
                $documentId => $this->acquisitionCosts->landedCostReclassifications($supplierId, $documentId),
            ]);
        }
    }

    private static function unallocatedLandedCosts(array $lines, array $costs): array
    {
        $base = array_map(LandedCostAllocator::receiptBasis(...), $lines);
        $previousAllocated = LandedCostAllocator::allocate($base, array_map(static fn (array $cost): array => [
            'amount' => StockValuation::valueToC((string) $cost['amount']), 'allocation' => (string) $cost['allocation'],
        ], $costs));
        $preserve = [];
        foreach ($lines as $index => $line) {
            $extra = StockValuation::valueToC((string) $line['extra_cost']) - ($previousAllocated[$index] ?? 0);
            if ($extra < 0) {
                throw new StockException('fifo_landed_costs_unavailable', 'Dosavadní rozpis vedlejších nákladů nesouhlasí s příjemkou.', 409);
            }
            $preserve[$index] = $extra;
        }
        return $preserve;
    }

    public function deleteDraft(int $supplierId, int $id, ?int $userId): bool
    {
        return $this->runInTransaction(function () use ($supplierId, $id): bool {
            $existing = $this->docs->lockForPost($supplierId, $id);
            if ($existing === null) {
                throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
            }
            $this->fulfillmentClaims->assertMutable($supplierId, $id);
            if ($existing['status'] !== 'draft') {
                throw new StockException('not_draft', 'Smazat lze jen rozpracovaný (draft) doklad.');
            }
            return $this->docs->deleteDraft($supplierId, $id);
        });
    }

    // ── post (§4.3) ──────────────────────────────────────────────────────────────

    /**
     * Zaúčtuje draft: guardy → zámky levels → případný replay (backdating §3.2)
     * → kontrola dostupnosti → aplikace pohybů → číslo řady → posted. Idempotence
     * dvojkliku (B2): už posted doklad se vrátí beze změny.
     *
     * Zápisy na kartu vyžádané volbami na řádcích příjemky běží až po potvrzení zaúčtování
     * a na všech cestách. `$canWriteCards` = false předává jen HTTP vrstva, když volající
     * nemá `stock.items.write`: doklad se zaúčtuje, karta se nezmění a vrátí se varování.
     *
     * @return array<string,mixed> doklad vč. řádků + warnings
     */
    public function post(
        int $supplierId,
        int $id,
        ?int $userId,
        bool $canWriteCards = true,
        ?string $ip = null,
        ?string $userAgent = null,
        array $fifoReturnSources = [],
        ?int $fifoAssemblyIssueId = null,
        bool $assemblyIssue = false,
        bool $openingBalance = false,
    ): array
    {
        $justPosted = false;
        $posted = $this->runInTransaction(function () use ($supplierId, $id, $userId, &$justPosted, $fifoReturnSources, $fifoAssemblyIssueId, $assemblyIssue, $openingBalance): array {
            return $this->doPost($supplierId, $id, $userId, justPosted: $justPosted,
                fifoReturnSources: $fifoReturnSources, fifoAssemblyIssueId: $fifoAssemblyIssueId,
                assemblyIssue: $assemblyIssue, openingBalance: $openingBalance);
        });
        if ($justPosted) {
            $posted['warnings'] = [...$posted['warnings'], ...$this->applyCardUpdates($supplierId, $posted, $canWriteCards, $userId, $ip, $userAgent)];
        }
        return $posted;
    }

    /**
     * Příjemka je už zaúčtovaná a potvrzená, chyba zápisu na kartu ji nesmí vrátit.
     *
     * @param array<string,mixed> $posted
     * @return list<string> varování
     */
    private function applyCardUpdates(int $supplierId, array $posted, bool $canWriteCards, ?int $userId, ?string $ip, ?string $userAgent): array
    {
        $id = (int) $posted['id'];
        $wants = static fn (string $option): bool => array_filter($posted['lines'] ?? [], static fn (array $l): bool => $l[$option] === true) !== [];
        $steps = [
            ['remember_seller_code', 'rememberSellerCodes', 'Kód dodavatele se ke kartě nepodařilo uložit, příjemka je zaúčtovaná.'],
            ['fill_intrastat', 'fillIntrastat', 'Údaje pro Intrastat se na kartu nepodařilo doplnit, příjemka je zaúčtovaná.'],
        ];
        $warnings = [];
        foreach ($steps as [$option, $method, $failure]) {
            if (!$wants($option)) {
                continue;
            }
            try {
                $warnings = [...$warnings, ...$this->runInTransaction(fn (): array => $this->cardUpdates->{$method}($supplierId, $id, $canWriteCards, $userId, $ip, $userAgent))];
            } catch (\Throwable $e) {
                error_log($failure . ' Příjemka #' . $id . ': ' . $e->getMessage());
                $warnings[] = $failure;
            }
        }
        return $warnings;
    }

    public function postFulfillmentShipment(int $supplierId, int $id, int $shipmentId, ?int $userId): array
    {
        return $this->runInTransaction(function () use ($supplierId, $id, $shipmentId, $userId): array {
            $allowance = $this->fulfillmentClaims->bindShipmentDocument($supplierId, $shipmentId, $id);
            return $this->doPost($supplierId, $id, $userId, $allowance, shipment: true);
        });
    }

    public function assignSerials(
        int $supplierId,
        int $itemId,
        int $warehouseId,
        ?int $locationId,
        array $serialNumbers,
        ?int $userId,
    ): array {
        if (!array_is_list($serialNumbers) || $serialNumbers === [] || count($serialNumbers) > 1000) {
            throw new StockException('invalid_tracking_allocations', 'Zadejte 1 až 1000 sériových čísel.', 422);
        }
        $allocations = [];
        foreach ($serialNumbers as $serial) {
            if (!is_string($serial) || trim($serial) === '') {
                throw new StockException('tracking_identity_required', 'Každé sériové číslo musí být neprázdný text.', 422);
            }
            $allocations[] = ['serial_number' => trim($serial), 'quantity' => '1', 'location_id' => $locationId];
        }
        usort($allocations, static fn (array $a, array $b): int => strcmp($a['serial_number'], $b['serial_number']));
        $date = date('Y-m-d');
        return $this->runInTransaction(function () use ($supplierId, $itemId, $warehouseId, $allocations, $date, $userId): array {
            $item = $this->trackingStock->item($supplierId, $itemId);
            if ($item === null) {
                throw new StockException('not_found', 'Skladová karta nenalezena.', 404);
            }
            if ($item['tracking_mode'] !== 'serial') {
                throw new StockException('tracking_mode_mismatch', 'Na kartě musí být zapnuté sledování sériových čísel.', 422);
            }
            $this->guardHistoryUnlocked($supplierId, $date);
            $this->guardPeriodOpen($supplierId, $date);
            $this->requireActiveWarehouse($supplierId, $warehouseId);
            $this->warehouses->lockForStockOperation($supplierId, [$warehouseId]);
            $this->requireActiveWarehouse($supplierId, $warehouseId);
            $this->guardNoOpenStockTake($supplierId, $warehouseId, null);
            $this->levels->lockLevels($supplierId, [['warehouse_id' => $warehouseId, 'stock_item_id' => $itemId]]);
            $count = count($allocations);
            $this->requireSerialRemainder($supplierId, $itemId, $warehouseId, $count * 1000);
            $trackingJson = $this->tracking->normalizeDraftInput($supplierId, $itemId, $allocations);
            $documentId = $this->docs->insertHeader($supplierId, [
                'doc_type' => 'transfer',
                'origin' => 'serial_assignment',
                'warehouse_id' => $warehouseId,
                'warehouse_to_id' => $warehouseId,
                'doc_date' => $date,
                'description' => 'Přiřazení sériových čísel',
                'created_by' => $userId,
            ]);
            $line = [
                'document_id' => $documentId,
                'stock_item_id' => $itemId,
                'qty' => (string) $count,
                'line_no' => 1,
                'tracking_input_json' => $trackingJson,
            ];
            $lineId = $this->docs->insertLine($supplierId, $line);
            $this->tracking->postLine($supplierId, 'receipt', $warehouseId, null, [
                'id' => $lineId,
                'tracking_mode' => 'serial',
                'tracking_allocations' => json_decode($trackingJson, true, 512, JSON_THROW_ON_ERROR),
            ] + $line);
            $number = $this->series->next($supplierId, self::SERIES['transfer'], (int) substr($date, 0, 4));
            if (!$this->docs->markPosted($supplierId, $documentId, $number, $userId)) {
                throw new StockException('invalid_document', 'Přiřazení se nepodařilo uložit.', 500);
            }
            WebhookEvents::enqueue($this->db->pdo(), $supplierId, WebhookEvents::STOCK_POSTED, [
                'stock_document_id' => $documentId, 'document_type' => 'transfer', 'warehouse_id' => $warehouseId,
            ]);
            return ['document_id' => $documentId, 'assigned' => $count];
        });
    }

    /** @return array<string,mixed> */
    private function doPost(
        int $supplierId,
        int $id,
        ?int $userId,
        array $shipmentAllowance = [],
        bool &$justPosted = false,
        array $fifoReturnSources = [],
        ?int $fifoAssemblyIssueId = null,
        bool $assemblyIssue = false,
        bool $openingBalance = false,
        bool $shipment = false,
    ): array
    {
        $doc = $this->docs->lockForPost($supplierId, $id);
        if ($doc === null) {
            throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
        }
        $this->fulfillmentClaims->assertMutable($supplierId, $id);

        // Idempotence dvojkliku (B2) — posted doklad se NIKDY nepřeúčtovává.
        if ($doc['status'] === 'posted') {
            $posted = $this->docs->findWithLines($supplierId, $id) ?? $doc;
            $posted['warnings'] = [];
            return $posted;
        }
        if ($doc['status'] === 'reversed') {
            throw new StockException('already_reversed', 'Stornovaný doklad nelze zaúčtovat.');
        }
        if ($doc['status'] !== 'draft') {
            throw new StockException('not_draft', 'Zaúčtovat lze jen rozpracovaný (draft) doklad.');
        }

        $docType = (string) $doc['doc_type'];
        if (!in_array($docType, self::DOC_TYPES, true)) {
            throw new StockException('invalid_document', 'Neznámý typ skladového dokladu.');
        }
        $warehouseId   = (int) $doc['warehouse_id'];
        $warehouseToId = $doc['warehouse_to_id'] !== null ? (int) $doc['warehouse_to_id'] : null;
        $docDate       = (string) $doc['doc_date'];
        $locationTransfer = $docType === 'transfer' && $warehouseToId === $warehouseId;

        $lines = $this->docs->lines($supplierId, $id);
        if ($lines === []) {
            throw new StockException('invalid_document', 'Doklad nemá žádné řádky.');
        }

        $lockedOrders = $this->orderStates->lockForLines($supplierId, $lines);
        if ($docType === 'receipt') {
            $this->orderStates->assertReceiptAllowed($supplierId, $doc, $lines, $lockedOrders);
        }

        // 2a) Sklady musí být platné i v okamžiku post (mohly být deaktivovány po draftu).
        $this->requireActiveWarehouse($supplierId, $warehouseId);
        if ($docType === 'transfer') {
            if ($warehouseToId === null) {
                throw new StockException('invalid_document', 'Převodka vyžaduje cílový sklad.');
            }
            $this->requireActiveWarehouse($supplierId, $warehouseToId);
        }

        // 2b) Zámek účetního období (jen double_entry; tax_evidence řeší doc-lock jinde).
        $this->guardHistoryUnlocked($supplierId, $docDate);
        $this->guardPeriodOpen($supplierId, $docDate);
        $accountingFifo = $locationTransfer ? null : $this->fifoAccounting->lockForMovement($supplierId, $docDate);
        $accountingA = !$locationTransfer && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $docDate, currentRead: true);
        $items = array_map('intval', array_column($lines, 'stock_item_id'));
        if ($accountingA) {
            if (!$locationTransfer) {
                StockDatedCostAdjustment::assertCanChange($this->db->pdo(), $supplierId, $docDate, $items);
            }
            $this->items->lockAccountingTypes($supplierId, $items);
            if ($openingBalance && $this->fifoBook->hasLaterMovements($supplierId, $docDate, $items, opening: true)) {
                throw new StockException('stock_accounting_opening_locked', 'Počáteční stav nelze měnit po navazujícím skladovém pohybu.', 409);
            }
        }
        $purpose = $openingBalance ? 'opening' : ($accountingA
            ? $this->stockPosting->purpose($doc, $shipment, $fifoReturnSources !== [], $fifoAssemblyIssueId !== null, $assemblyIssue, $lines)
            : null);
        if ($openingBalance || $accountingA) {
            $this->db->pdo()->prepare('UPDATE stock_documents SET accounting_purpose = ? WHERE supplier_id = ? AND id = ?')
                ->execute([$purpose, $supplierId, $id]);
        }
        if ($doc['doc_type'] === 'receipt') {
            StockDirectConsumption::guardReceipt($this->db->pdo(), $supplierId, array_column($lines, 'purchase_invoice_item_id'));
        }
        if ($purpose === 'receipt') {
            $costs = $this->landedCosts->listForDocument($supplierId, $id);
            self::assertDocumentedExtraCost($lines, $costs);
            $this->docs->snapshotAccountingWeight($supplierId, $id);
            if (in_array('by_weight', array_column($costs, 'allocation'), true)) {
                $this->reallocateLandedCosts($supplierId, $id, $docDate, $costs);
                $lines = $this->docs->lines($supplierId, $id);
            }
        }
        $linkedAmounts = $purpose === 'receipt' ? $this->acquisitionCosts->linkedReceiptAmounts($supplierId, $doc, $lines) : [];
        if ($linkedAmounts !== []) {
            $lines = $this->exactReceiptLines($supplierId, $id, $lines, $linkedAmounts);
        } elseif ($purpose === 'receipt' && $doc['purchase_order_id'] === null) {
            foreach ($lines as $line) {
                if (self::receiptValueC($line) <= 0) {
                    throw new StockException('stock_receipt_cost_required', 'Příjemka způsobu A vyžaduje doloženou pořizovací cenu.', 422,
                        ['line_id' => (int) $line['id']]);
                }
            }
        }
        $fifoStart = $locationTransfer || $accountingFifo !== null ? null : $this->fifo->lockStartDate($supplierId);

        // 2c) Otevřená inventura na dotčených skladech blokuje pohyby (A13).
        $this->warehouses->lockForStockOperation($supplierId, array_filter([$warehouseId, $warehouseToId]));
        $this->guardNoOpenStockTake($supplierId, $warehouseId, $warehouseToId);
        $this->locations->validateLines($supplierId, $docType, $warehouseId, $warehouseToId, $lines, lock: true);

        // 3) Zámky VŠECH dotčených stavů jedním lockLevels (převodka: oba sklady).
        $pairs = $this->buildPairs($docType, $warehouseId, $warehouseToId, $lines);
        $warehouseLevels = $this->levels->lockLevels($supplierId, $pairs);
        $recordsFifo = $this->fifo->prepare($supplierId, $fifoStart, $docDate, $warehouseLevels);

        // 4) Backdating (§3.2): starší doc_date než poslední pohyb karty → replay
        //    NEJDŘÍV (normalizace stavů + guard uzavřených období), pod drženými zámky.
        $backdated = [];
        $replayAverage = $accountingA && $accountingFifo === null
            && ($purpose === 'customer_return' || $purpose === 'assembly_receipt'
                || $this->fifoBook->hasLaterMovements($supplierId, $docDate, $items));
        if (!$locationTransfer) {
            if ($accountingFifo === null) {
                $this->snapshots->invalidate($supplierId, $pairs, $docDate);
            }
            if ($accountingFifo === null && !$accountingA) {
                foreach ($pairs as $pair) {
                    $last = $this->docs->lastPostedDocDateForItem($supplierId, $pair['warehouse_id'], $pair['stock_item_id']);
                    if ($last !== null && $docDate < $last) {
                        $backdated[] = $pair;
                    }
                }
                foreach ($backdated as $pair) {
                    $this->recompute->replay($supplierId, $pair['warehouse_id'], $pair['stock_item_id'], $docDate);
                }
                if ($backdated !== []) {
                    $warehouseLevels = $this->levels->lockLevels($supplierId, $pairs);
                }
            }
            $this->assertAvailability($supplierId, $docType, $warehouseId, $lines, $shipmentAllowance);
        }

        $this->locations->applyDocument($supplierId, $docType, $warehouseId, $warehouseToId, $docDate, $lines, $warehouseLevels);
        if (!$locationTransfer) {
            foreach ($lines as $line) {
                $this->tracking->postLine($supplierId, $docType, $warehouseId, $warehouseToId, $line, $docDate);
            }
            foreach ($lines as $line) {
                $receiptValue = $linkedAmounts !== [] ? StockValuation::valueToC($line['value_total']) : null;
                if ($accountingFifo === null) {
                    $valueC = $this->applyLine($supplierId, $docType, $warehouseId, $warehouseToId, $docDate, $line, $receiptValue);
                    if ($recordsFifo) {
                        $this->fifo->recordLine($supplierId, $doc, $line, $valueC,
                            $fifoReturnSources[(int) $line['id']] ?? null, $fifoAssemblyIssueId);
                    }
                } elseif ($docType === 'receipt') {
                    $this->docs->updateLineValuation($supplierId, (int) $line['id'], (string) $line['unit_cost'],
                        StockValuation::cToDecimal($receiptValue ?? self::receiptValueC($line)), (string) $line['extra_cost'], $docDate);
                }
            }
            if ($accountingFifo !== null || $accountingA) {
                $this->fifoBook->rememberSources($supplierId, $id, $fifoReturnSources, $fifoAssemblyIssueId);
            }
        }

        // 7) Číslo řady až PO kontrolách (B3) + přepnutí do posted.
        $docNumber = $this->series->next($supplierId, self::SERIES[$docType], (int) substr($docDate, 0, 4));
        if (!$this->docs->markPosted($supplierId, $id, $docNumber, $userId, preciseOrder: $accountingA)) {
            throw new StockException('not_draft', 'Doklad se nepodařilo zaúčtovat (souběžná změna stavu).', 409);
        }

        // 4b) Backdated doklad je teď součástí skladové knihy → finální replay
        //     zařadí jeho pohyby chronologicky, přecení pozdější výdeje (§3.2)
        //     a zvaliduje non-negative v každém historickém kroku. Selhání →
        //     rollback celé transakce vč. čísla řady.
        foreach ($backdated as $pair) {
            $this->recompute->replay($supplierId, $pair['warehouse_id'], $pair['stock_item_id'], $docDate);
        }
        if ($accountingA) {
            $this->stockPosting->rememberPlan($supplierId, $doc, $lines, $purpose);
        }
        $changed = match (true) {
            $accountingFifo !== null => $this->fifoBook->revalue($supplierId, $accountingFifo, $docDate, $items),
            $replayAverage => $this->fifoBook->revalueAverage($supplierId, $docDate, $items),
            default => [],
        };
        if ($accountingA) {
            $costs = $purpose === 'receipt' ? $this->acquisitionCosts->landedCostReclassifications($supplierId, $id) : [];
            $this->stockPosting->synchronize($supplierId, [$id, ...$changed], $userId, $id, [$id => $costs]);
        }

        // 7b) Stav objednávek dotčených tímhle pohybem — UVNITŘ téže transakce.
        //     Kdyby se přepočet dělal až po commitu, existovalo by okno, ve kterém
        //     zboží na skladě leží, ale objednávka pořád tvrdí, že je na cestě.
        if (!$locationTransfer) {
            $this->recomputeTouchedOrders($supplierId, $lines);
            $this->priceJobs->enqueue($supplierId, array_column($lines, 'stock_item_id'));
        }

        $posted = $this->docs->findWithLines($supplierId, $id);
        if ($posted === null) {
            throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
        }
        $posted['warnings'] = $this->collectPostWarnings($supplierId, $lines);
        WebhookEvents::enqueue($this->db->pdo(), $supplierId, WebhookEvents::STOCK_POSTED, [
            'stock_document_id' => $id, 'document_type' => $docType, 'warehouse_id' => $warehouseId,
        ]);
        $justPosted = true;
        return $posted;
    }

    // ── reverse (§4.4) ───────────────────────────────────────────────────────────

    /**
     * Storno = protidoklad v PŮVODNÍ ceně: opačný doc_type (převodka s prohozenými
     * sklady), stejné řádky/hodnoty, doc_date původního dokladu. Stavy přepočte
     * replay (storno-výdeje fixně, bez přecenění). Storno v uzavřeném období → 409;
     * storno příjemky s už vydaným zbožím → 409 insufficient_stock.
     *
     * @param array<string,mixed> $meta volitelně ['reason' => string]
     * @return array{original:array<string,mixed>, reversal:array<string,mixed>}
     */
    public function reverse(int $supplierId, int $id, array $meta, ?int $userId, bool $assemblyOperation = false): array
    {
        return $this->runInTransaction(function () use ($supplierId, $id, $meta, $userId, $assemblyOperation): array {
            $orig = $this->docs->lockForPost($supplierId, $id);
            if ($orig === null) {
                throw new StockException('not_found', 'Skladový doklad nenalezen.', 404);
            }
            $this->fulfillmentClaims->assertReversible($supplierId, $id);
            if (!$assemblyOperation) {
                $assembly = $this->db->pdo()->prepare('SELECT id FROM product_assemblies WHERE supplier_id = ? AND (issue_document_id = ? OR receipt_document_id = ?) LIMIT 1');
                $assembly->execute([$supplierId, $id, $id]);
                if ($assembly->fetchColumn() !== false) throw new StockException('assembly_reversal_required', 'Doklady kompletace se stornují společně z jejího detailu.', 409);
            }
            if ($orig['status'] === 'reversed') {
                throw new StockException('already_reversed', 'Doklad už byl stornován.');
            }
            if ($orig['status'] !== 'posted') {
                throw new StockException('not_posted', 'Stornovat lze jen zaúčtovaný doklad.');
            }

            $origLines = $this->docs->lines($supplierId, $id);
            if ($origLines === []) {
                throw new StockException('invalid_document', 'Doklad nemá žádné řádky.');
            }

            $origType    = (string) $orig['doc_type'];
            $this->orderStates->lockForLines($supplierId, $origLines);
            $counterType = self::REVERSE_TYPE[$origType]
                ?? throw new StockException('invalid_document', 'Neznámý typ skladového dokladu.');
            $docDate = (string) $orig['doc_date'];

            // Protidoklad: receipt↔issue na témž skladu; převodka s prohozenými sklady.
            if ($origType === 'transfer') {
                $counterWh   = (int) $orig['warehouse_to_id'];
                $counterWhTo = (int) $orig['warehouse_id'];
                if ($counterWh <= 0) {
                    throw new StockException('invalid_document', 'Převodka nemá cílový sklad.');
                }
            } else {
                $counterWh   = (int) $orig['warehouse_id'];
                $counterWhTo = null;
            }

            // Guardy shodné s post: období (storno v uzavřeném období → 409),
            // otevřená inventura na dotčených skladech.
            $this->guardHistoryUnlocked($supplierId, $docDate);
            $this->guardPeriodOpen($supplierId, $docDate);
            $accountingA = StockAccountingMethod::isA($this->db->pdo(), $supplierId, $docDate, currentRead: true);
            if ($accountingA && $this->docs->isReversalDocument($supplierId, $id)) {
                throw new StockException('stock_reversal_already_counter', 'Storno nelze stornovat. Pro obnovení pohybu založte nový skladový doklad.', 409);
            }
            if ($accountingA && $origType === 'issue') {
                StockReturnMatchGuard::stock($this->db->pdo(), $supplierId, $id);
            }
            $items = array_map('intval', array_column($origLines, 'stock_item_id'));
            if ($accountingA && !($origType === 'transfer' && $counterWh === $counterWhTo)) {
                StockDatedCostAdjustment::assertCanChange($this->db->pdo(), $supplierId, $docDate, $items, includingDay: true);
            }
            if ($accountingA && $orig['accounting_purpose'] === 'opening'
                && $this->fifoBook->hasLaterMovements($supplierId, $docDate, $items, opening: true)) {
                throw new StockException('stock_accounting_opening_locked', 'Počáteční stav nelze měnit po navazujícím skladovém pohybu.', 409);
            }
            if ($origType === 'receipt' && $orig['accounting_purpose'] === 'receipt') {
                StockPurchaseMatchingService::guardReceiptReversal($this->db->pdo(), $supplierId, $id);
            }
            $locationTransfer = $counterType === 'transfer' && $counterWh === $counterWhTo;
            $accountingFifo = $locationTransfer ? null : $this->fifoAccounting->lockForMovement($supplierId, $docDate);
            $fifoStart = $locationTransfer || $accountingFifo !== null ? null : $this->fifo->lockStartDate($supplierId);
            $this->warehouses->lockForStockOperation($supplierId, array_filter([$counterWh, $counterWhTo]));
            $this->guardNoOpenStockTake($supplierId, $counterWh, $counterWhTo);

            // Zámky všech dotčených stavů (u převodky oba sklady dohromady).
            $pairs = $this->buildPairs($counterType, $counterWh, $counterWhTo, $origLines);
            $warehouseLevels = $this->levels->lockLevels($supplierId, $pairs);
            $recordsFifo = $this->fifo->prepare($supplierId, $fifoStart, $docDate, $warehouseLevels);
            if ($orig['origin'] === 'serial_assignment'
                && $this->trackingStock->serialAssignmentWasUsed($supplierId, (int) $origLines[0]['id'])) {
                throw new StockException('serial_assignment_already_used', 'Přiřazení nelze stornovat, některé sériové číslo už bylo vydáno nebo převedeno.', 409);
            }
            if (!$locationTransfer) {
                if ($accountingFifo === null) $this->snapshots->invalidate($supplierId, $pairs, $docDate);
                $this->assertAvailability($supplierId, $counterType, $counterWh, $origLines);
            }

            $reason      = trim((string) ($meta['reason'] ?? ''));
            $description = 'Storno ' . (string) ($orig['doc_number'] ?? ('#' . $id))
                . ($reason !== '' ? ' — ' . $reason : '');

            $counterId = $this->docs->insertHeader($supplierId, [
                'doc_type'            => $counterType,
                'origin'              => (string) $orig['origin'],
                'warehouse_id'        => $counterWh,
                'warehouse_to_id'     => $counterWhTo,
                'doc_date'            => $docDate,
                'description'         => mb_substr($description, 0, 255),
                'partner_name'        => $orig['partner_name'],
                'invoice_id'          => $orig['invoice_id'],
                'purchase_invoice_id' => $orig['purchase_invoice_id'],
                // Protidoklad musí nést i vazbu na objednávku, jinak se storno
                // ztratí ze seznamu příjemek objednávky (§6, R-1).
                'purchase_order_id'   => $orig['purchase_order_id'],
                'stock_take_id'       => $orig['stock_take_id'],
                'created_by'          => $userId,
            ]);
            $counterLines = [];
            foreach ($origLines as $line) {
                // Stejné hodnoty (hodnotová neutralita §4.4) — NEpřeceňuje se.
                //
                // KRITICKÉ: `purchase_order_line_id` a `invoice_item_id` se MUSÍ
                // zkopírovat do protidokladu. Obojí „na cestě" i „rezervováno" je
                // ODVOZENÉ ze `stock_document_lines` vzorcem
                // SUM(receipt) − SUM(issue) přes tuhle vazbu, takže bez ní se
                // protidoklad nemá k čemu přiřadit a zboží se TIŠE nevrátí ani na
                // cestu, ani do rezervací — bez chyby, bez varování, jen jiné číslo
                // na kartě. Regresi hlídá InTransitTest (R-1 + zrcadlový případ
                // výdejky), který bez těchhle dvou řádků padá.
                $counterLine = [
                    'document_id'              => $counterId,
                    'stock_item_id'            => (int) $line['stock_item_id'],
                    'qty'                      => (string) $line['qty'],
                    'unit_cost'                => (string) $line['unit_cost'],
                    'value_total'              => (string) $line['value_total'],
                    'extra_cost'               => (string) $line['extra_cost'],
                    'invoice_item_id'          => $line['invoice_item_id'],
                    'purchase_invoice_item_id' => $line['purchase_invoice_item_id'],
                    'purchase_order_line_id'   => $line['purchase_order_line_id'],
                    'source_description'       => $line['source_description'],
                    'source_qty'               => $line['source_qty'],
                    'line_no'                  => (int) $line['line_no'],
                    'note'                     => $line['note'],
                    'tracking_input_json'      => $line['tracking_input_json'] ?? null,
                    'location_id'              => $origType === 'transfer' ? $line['location_to_id'] : $line['location_id'],
                    'location_to_id'           => $origType === 'transfer' ? $line['location_id'] : null,
                    'tracking_mode'            => $line['tracking_mode'],
                    'original_line_id'         => (int) $line['id'],
                ];
                if ($accountingA && $line['accounting_posting_plan'] !== null) {
                    $plan = $line['accounting_posting_plan'];
                    [$plan['debit'], $plan['credit']] = [$plan['credit'], $plan['debit']];
                    if (isset($plan['resolved_dimensions'])) {
                        [$plan['resolved_dimensions']['debit'], $plan['resolved_dimensions']['credit']] =
                            [$plan['resolved_dimensions']['credit'] ?? [], $plan['resolved_dimensions']['debit'] ?? []];
                    }
                    $counterLine['accounting_posting_plan'] = $plan;
                    $counterLine['accounting_purpose'] = $line['accounting_purpose'];
                    $counterLine['accounting_dimensions'] = $line['accounting_dimensions'];
                }
                $counterLineId = $this->docs->insertLine($supplierId, $counterLine);
                $counterLines[] = ['id' => $counterLineId] + $counterLine;
                $this->tracking->reverseLine($supplierId, (int) $line['id'], $counterLineId);
                if ($recordsFifo) {
                    $this->fifo->reverseLine($supplierId, (int) $line['id'],
                        ['doc_type' => $counterType, 'warehouse_id' => $counterWh, 'warehouse_to_id' => $counterWhTo, 'doc_date' => $docDate],
                        ['id' => $counterLineId] + $counterLine);
                }
            }
            if ($orig['origin'] === 'serial_assignment') {
                $this->requireSerialRemainder($supplierId, (int) $origLines[0]['stock_item_id'], $counterWh, 0);
            } elseif (!$locationTransfer && $counterType !== 'receipt') {
                $this->guardUntrackedReversal($supplierId, $counterWh, $counterLines);
            }
            $this->locations->applyDocument(
                $supplierId,
                $counterType,
                $counterWh,
                $counterWhTo,
                $docDate,
                $locationTransfer ? array_reverse($counterLines) : $counterLines,
                $warehouseLevels,
                reversal: true,
            );

            $docNumber = $this->series->next($supplierId, self::SERIES[$counterType], (int) substr($docDate, 0, 4));
            if (!$this->docs->markPosted($supplierId, $counterId, $docNumber, $userId, preciseOrder: $accountingA)) {
                throw new StockException('invalid_document', 'Protidoklad se nepodařilo zaúčtovat.', 500);
            }
            if (!$this->docs->markReversed($supplierId, $id, $counterId)) {
                throw new StockException('not_posted', 'Doklad se nepodařilo označit jako stornovaný (souběžná změna stavu).', 409);
            }

            // Mutace stavů VÝHRADNĚ replayem: markReversed už ukazuje na protidoklad
            // (is_reversal detekce), takže storno-výdeje jdou ve FIXNÍ původní ceně;
            // validace non-negative + uzavřených období v každém kroku. Selhání →
            // rollback celé transakce (vč. čísla řady i statusů).
            $changed = [];
            if (!$locationTransfer) {
                if ($accountingFifo !== null) {
                    $changed = $this->fifoBook->revalue($supplierId, $accountingFifo, $docDate, $items);
                } elseif ($accountingA) {
                    $changed = $this->fifoBook->revalueAverage($supplierId, $docDate, $items);
                } else {
                    foreach ($pairs as $pair) {
                        $this->recompute->replay($supplierId, $pair['warehouse_id'], $pair['stock_item_id'], $docDate);
                    }
                }
                $this->recomputeTouchedOrders($supplierId, $origLines);
                $this->priceJobs->enqueue($supplierId, array_column($origLines, 'stock_item_id'));
            }

            $original = $this->docs->findWithLines($supplierId, $id);
            $reversal = $this->docs->findWithLines($supplierId, $counterId);
            if ($original === null || $reversal === null) {
                throw new StockException('not_found', 'Skladový doklad nenalezen.', 500);
            }
            if ($accountingA) {
                $this->stockPosting->synchronize($supplierId, $changed, $userId);
                if (($orig['journal_entry_id'] ?? null) !== null || ($orig['accounting_revision'] ?? 0) > 0) {
                    $this->stockPosting->reverse($supplierId, $id, $reversal, $userId);
                    $reversal = $this->docs->findWithLines($supplierId, $counterId) ?? $reversal;
                }
            }
            WebhookEvents::enqueue($this->db->pdo(), $supplierId, WebhookEvents::STOCK_REVERSED, [
                'stock_document_id' => $id, 'document_type' => $origType, 'warehouse_id' => (int) $orig['warehouse_id'],
                'reversal_stock_document_id' => $counterId,
            ]);
            return ['original' => $original, 'reversal' => $reversal];
        });
    }

    private function guardUntrackedReversal(int $supplierId, int $warehouseId, array $counterLines): void
    {
        $serialLines = array_filter($counterLines, static fn (array $line): bool => $line['tracking_mode'] === 'serial');
        if ($serialLines === []) {
            return;
        }
        $allocations = $this->tracking->canonicalAllocationsForLines($supplierId, array_column($serialLines, 'id'), 'out');
        $outgoing = [];
        $untracked = [];
        foreach ($serialLines as $line) {
            $itemId = $line['stock_item_id'];
            $quantityT = StockValuation::qtyToT($line['qty']);
            $outgoing[$itemId] = ($outgoing[$itemId] ?? 0) + $quantityT;
            $trackedT = array_sum(array_map(StockValuation::qtyToT(...),
                array_column($allocations[$line['id']] ?? [], 'quantity')));
            $untracked[$itemId] = ($untracked[$itemId] ?? 0) + $quantityT - $trackedT;
        }
        foreach ($untracked as $itemId => $quantityT) {
            if ($quantityT > 0) {
                $this->requireSerialRemainder($supplierId, $itemId, $warehouseId, $outgoing[$itemId]);
            }
        }
    }

    private function requireSerialRemainder(int $supplierId, int $itemId, int $warehouseId, int $requiredT): void
    {
        $remainderT = $this->trackingStock->serialRemainders($supplierId, $itemId, $warehouseId)[0]['remainderT'] ?? 0;
        if ($remainderT < $requiredT) {
            throw new StockException('serial_assignment_insufficient_stock', 'Na skladě není dost kusů bez sériového čísla.', 409, [
                'warehouse_id' => $warehouseId,
                'stock_item_id' => $itemId,
                'available_quantity' => StockValuation::tToDecimal(max(0, $remainderT)),
                'required_quantity' => StockValuation::tToDecimal($requiredT),
            ]);
        }
    }

    /**
     * Přepočte stav objednávek, na jejichž řádky doklad odkazuje.
     *
     * `partially_received` / `received` nesmí nastavit nikdo jiný než
     * {@see PurchaseOrderStateService} — proto se sem jen deleguje. Volá se
     * z `post()` i `reverse()` a VŽDY uvnitř transakce, která hýbe skladem.
     *
     * @param list<array<string,mixed>> $lines
     */
    private function recomputeTouchedOrders(int $supplierId, array $lines): void
    {
        $this->orderStates->recomputeForLines($supplierId, $lines);
    }

    /**
     * Dvojice (sklad, karta) všech noh dokladu — převodka přidává cílový sklad
     * KAŽDÉHO řádku (zámky obou skladů v jednom lockLevels, lock-order B3).
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array{warehouse_id:int, stock_item_id:int}>
     */
    private function buildPairs(string $docType, int $warehouseId, ?int $warehouseToId, array $lines): array
    {
        $pairs = [];
        foreach ($lines as $line) {
            $itemId = (int) $line['stock_item_id'];
            $pairs[$warehouseId . ':' . $itemId] = [
                'warehouse_id'  => $warehouseId,
                'stock_item_id' => $itemId,
            ];
            if ($docType === 'transfer' && $warehouseToId !== null) {
                $pairs[$warehouseToId . ':' . $itemId] = [
                    'warehouse_id'  => $warehouseToId,
                    'stock_item_id' => $itemId,
                ];
            }
        }
        return array_values($pairs);
    }

    /**
     * Agregovaná kontrola dostupnosti výdejových noh per (sklad, karta) —
     * VŠECHNY nedostatky najednou v jedné 409 (A3). Volat pod zámkem levels
     * (a po případném normalizačním replayi).
     *
     * @param list<array<string,mixed>> $lines
     */
    private function assertAvailability(int $supplierId, string $docType, int $sourceWarehouseId, array $lines, array $shipmentAllowance = []): void
    {
        if ($docType === 'receipt') {
            return;
        }

        /** @var array<int,array{qtyT:int, sku:string, name:string}> $need */
        $need = [];
        foreach ($lines as $line) {
            $itemId = (int) $line['stock_item_id'];
            $qtyT   = StockValuation::qtyToT((string) $line['qty']);
            if (!isset($need[$itemId])) {
                $need[$itemId] = [
                    'qtyT' => 0,
                    'sku'  => (string) ($line['sku'] ?? ''),
                    'name' => (string) ($line['name'] ?? ''),
                ];
            }
            $need[$itemId]['qtyT'] += $qtyT;
        }

        $pairs = array_map(static fn (int $itemId): array => ['warehouse_id' => $sourceWarehouseId, 'stock_item_id' => $itemId], array_keys($need));
        $committed = $this->commitments->committedForPairs($supplierId, $pairs);
        $shortages = [];
        foreach ($need as $itemId => $n) {
            // Locking read — čerstvý stav, ne stale RR snapshot (CRITICAL 1).
            $cur = $this->levels->currentForUpdate($supplierId, $sourceWarehouseId, $itemId);
            $key = $sourceWarehouseId . ':' . $itemId;
            $availableT = $cur['qtyT'] - ($committed[$key] ?? 0) + ($shipmentAllowance[$key] ?? 0);
            if ($n['qtyT'] > $availableT) {
                $shortages[] = [
                    'stock_item_id' => $itemId,
                    'sku'           => $n['sku'],
                    'name'          => $n['name'],
                    'requested'     => StockValuation::tToDecimal($n['qtyT']),
                    'available'     => StockValuation::tToDecimal($availableT),
                ];
            }
        }
        if ($shortages !== []) {
            throw new StockException('insufficient_stock', 'Nedostatek zásob pro výdej.', 409, StockShortageDetails::enrich($this->db->pdo(), $supplierId, $sourceWarehouseId, $shortages));
        }
    }

    /**
     * Aplikuje jeden řádek na stavy a přepíše jeho vypočtené ocenění.
     * Převodka = výdej ze zdroje (klouzavý průměr) + příjem na cíl ve STEJNÉ
     * hodnotě (hodnotově neutrální přesun).
     *
     * @param array<string,mixed> $line
     */
    private function applyLine(int $supplierId, string $docType, int $warehouseId, ?int $warehouseToId, string $docDate, array $line, ?int $receiptValue = null): int
    {
        $itemId = (int) $line['stock_item_id'];
        $qtyT   = StockValuation::qtyToT((string) $line['qty']);
        if ($qtyT <= 0) {
            throw new StockException('invalid_document', 'Množství řádku musí být větší než 0.', 422, [[
                'line_id' => (int) $line['id'],
                'qty'     => (string) $line['qty'],
            ]]);
        }
        $context = ['sku' => (string) ($line['sku'] ?? ''), 'name' => (string) ($line['name'] ?? '')];

        if ($docType === 'receipt') {
            // Hodnota řádku = round(qty × zadaná PC, 2) + rozpuštěné extra náklady (B7).
            $lineValueC = $receiptValue ?? self::receiptValueC($line);
            $res = $this->levels->applyReceipt($supplierId, $warehouseId, $itemId, $qtyT, $lineValueC);
            // unit_cost zůstává ZADANÁ pořizovací cena (schéma); value_total vč. extra.
            $this->docs->updateLineValuation(
                $supplierId,
                (int) $line['id'],
                (string) $line['unit_cost'],
                $res['value_total'],
                (string) $line['extra_cost'],
                $docDate,
            );
            return $lineValueC;
        }

        if ($docType === 'issue') {
            $res = $this->levels->applyIssue($supplierId, $warehouseId, $itemId, $qtyT, $context);
            $this->docs->updateLineValuation(
                $supplierId,
                (int) $line['id'],
                $res['unit_cost'],
                $res['value_total'],
                (string) $line['extra_cost'],
                $docDate,
            );
            return $res['lineValueC'];
        }

        // transfer: výdej ze zdroje, příjem na cíl v hodnotě výdeje (neutralita).
        if ($warehouseToId === null) {
            throw new StockException('invalid_document', 'Převodka vyžaduje cílový sklad.');
        }
        $issueRes = $this->levels->applyIssue($supplierId, $warehouseId, $itemId, $qtyT, $context);
        $this->levels->applyReceipt($supplierId, $warehouseToId, $itemId, $qtyT, $issueRes['lineValueC']);
        $this->docs->updateLineValuation(
            $supplierId,
            (int) $line['id'],
            $issueRes['unit_cost'],
            $issueRes['value_total'],
            (string) $line['extra_cost'],
            $docDate,
        );
        return $issueRes['lineValueC'];
    }

    private static function receiptValueC(array $line): int
    {
        return StockValuation::valueToC(round((float) $line['qty'] * (float) $line['unit_cost'], 2))
            + StockValuation::valueToC((string) $line['extra_cost']);
    }

    /**
     * B10: neaktivní karta post existujícího draftu neblokuje — jen warning.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<string>
     */
    private function collectPostWarnings(int $supplierId, array $lines): array
    {
        $itemIds = array_values(array_unique(array_map(
            static fn (array $l): int => (int) $l['stock_item_id'],
            $lines,
        )));
        $inactive = [];
        foreach ($this->itemsMeta($supplierId, $itemIds) as $meta) {
            if (!$meta['is_active']) {
                $inactive[] = $meta['sku'];
            }
        }
        return $inactive !== []
            ? ['stock.warning.inactive_item:' . implode(',', $inactive)]
            : [];
    }

    // ── interní: guardy ─────────────────────────────────────────────────────────

    /**
     * Zámek účetního období (B9, jen double_entry): doc_date v období
     * closing/closed → 409. tax_evidence nemá období (doc-lock řeší
     * DocumentLockService mimo tuto službu).
     */
    private function guardPeriodOpen(int $supplierId, string $docDate): void
    {
        if (!$this->isDoubleEntry($supplierId)) {
            return;
        }
        $pdo = $this->db->pdo();
        $accountingA = StockAccountingMethod::isA($pdo, $supplierId, $docDate, currentRead: true);
        $period = $accountingA ? $this->periods->findForDateForUpdate($supplierId, $docDate)
            : $this->periods->findForDate($supplierId, $docDate);
        if ($accountingA) {
            $stmt = $pdo->prepare('SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id = ? FOR UPDATE');
            $stmt->execute([$supplierId]);
            $lockedUntil = $stmt->fetchColumn();
            if (is_string($lockedUntil) && $docDate <= $lockedUntil) {
                throw new StockException('stock_recompute_locked_period', 'Doklad spadá do období uzamčeného k datu.', 409,
                    ['doc_date' => $docDate, 'locked_until' => $lockedUntil]);
            }
        }
        if ($period !== null && ($period['status'] !== 'open' || $period['approved_at'] !== null)) {
            throw new StockException(
                'stock_recompute_locked_period',
                'Doklad spadá do uzavřeného účetního období — proveď korekci dokladem k dnešnímu datu.',
                409,
                ['doc_date' => $docDate, 'period_status' => (string) $period['status']],
            );
        }
    }

    /**
     * Převzatá historie skladu (import z jiného programu) je uzavřená: doklad s datem do
     * jejího posledního dne by ji přecenil a rozbil vyrovnání se stavem, ze kterého firma
     * pokračuje. Platí i pro storno převzatého dokladu, ten se vrací jen celým importem.
     */
    private function guardHistoryUnlocked(int $supplierId, string $docDate): void
    {
        StockFifoAccountingService::lockSupplierForStock($this->db->pdo(), $supplierId, $docDate);
        // Sdílený zámek: import historie mění hranici pod zámkem firmy, doklad ji tak nepřečte zastaralou.
        $stmt = $this->db->pdo()->prepare('SELECT stock_history_locked_until FROM supplier WHERE id = ? LOCK IN SHARE MODE');
        $stmt->execute([$supplierId]);
        $lockedUntil = $stmt->fetchColumn();
        if (is_string($lockedUntil) && $docDate <= $lockedUntil) {
            throw new StockException(
                $lockedUntil === StockHistoryImportService::LOCK_RUNNING ? 'stock_history_import_running' : 'stock_history_locked',
                $lockedUntil === StockHistoryImportService::LOCK_RUNNING
                    ? 'Probíhá převzetí nebo vrácení historie skladu. Doklad zaúčtujte po jeho dokončení.'
                    : 'Doklad spadá do převzaté historie skladu (do ' . $lockedUntil . '). Opravu proveďte dokladem s pozdějším datem.',
                409,
                ['doc_date' => $docDate, 'locked_until' => $lockedUntil],
            );
        }
        $this->analytics->guardHistory($supplierId, $docDate);
        $accountingA = StockAccountingMethod::isA($this->db->pdo(), $supplierId, $docDate, currentRead: true);
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM stock_accounting_methods m
            WHERE m.supplier_id = ? AND m.starts_on > ? AND (m.method = 'A' OR ?)
              AND EXISTS (SELECT 1 FROM stock_documents d WHERE d.supplier_id = m.supplier_id
                  AND d.doc_date >= m.starts_on AND d.status IN ('posted', 'reversed')
                  AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id))
            LIMIT 1");
        $stmt->execute([$supplierId, $docDate, (int) $accountingA]);
        if ($stmt->fetchColumn()) {
            throw new StockException('stock_accounting_opening_locked', 'Doklad by změnil zásoby již převzaté v následujícím způsobu účtování.', 409,
                ['doc_date' => $docDate]);
        }
    }

    /** Otevřená inventura (status=counting) na dotčeném skladu blokuje pohyby (A13). */
    private function guardNoOpenStockTake(int $supplierId, int $warehouseId, ?int $warehouseToId): void
    {
        foreach (array_unique(array_filter([$warehouseId, $warehouseToId])) as $wh) {
            if ($this->takes->hasOpenCounting($supplierId, (int) $wh)) {
                throw new StockException(
                    'stock_take_in_progress',
                    'Na skladu probíhá inventura — dokončete ji před zaúčtováním pohybu.',
                    409,
                    ['warehouse_id' => (int) $wh],
                );
            }
        }
    }

    private function isDoubleEntry(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $mode = $stmt->fetchColumn();
        return $mode !== false && (string) $mode === 'double_entry';
    }

    /** @return array<string,mixed> */
    private function requireActiveWarehouse(int $supplierId, int $warehouseId): array
    {
        $warehouse = $this->warehouses->find($supplierId, $warehouseId);
        if ($warehouse === null) {
            throw new StockException('invalid_document', 'Sklad nenalezen.', 422, ['warehouse_id' => $warehouseId]);
        }
        if (empty($warehouse['is_active'])) {
            throw new StockException('invalid_document', 'Sklad je neaktivní.', 422, ['warehouse_id' => $warehouseId]);
        }
        return $warehouse;
    }

    // ── interní: validace + normalizace vstupu ──────────────────────────────────

    /**
     * Volby na řádku berou hodnotu z řádku přijaté faktury: smí to být jen řádek faktury,
     * ze které příjemka vznikla, jinak by šlo připojit cizí řádek a jeho údaj zapsat na kartu.
     *
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $lines
     */
    private function assertCardSourceIsOwnInvoice(int $supplierId, array $header, array $lines): void
    {
        $itemIds = [];
        foreach ($lines as $line) {
            foreach (self::CARD_WRITE_OPTIONS as $option) {
                if ($line[$option] === true) {
                    $itemIds[] = (int) ($line['purchase_invoice_item_id'] ?? 0);
                }
            }
        }
        if ($itemIds === []) {
            return;
        }
        $message = 'Údaje na kartu lze vzít jen z řádku přijaté faktury, ze které příjemka vznikla.';
        if ($header['doc_type'] !== 'receipt' || $header['purchase_invoice_id'] === null || in_array(0, $itemIds, true)) {
            throw new StockException('invalid_document', $message, 422);
        }
        $itemIds = array_values(array_unique($itemIds));
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM purchase_invoice_items pii
               JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id
              WHERE pi.supplier_id = ? AND pi.id = ? AND pii.id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ')'
        );
        $stmt->execute([$supplierId, $header['purchase_invoice_id'], ...$itemIds]);
        if ((int) $stmt->fetchColumn() !== count($itemIds)) {
            throw new StockException('invalid_document', $message, 422, ['purchase_invoice_item_ids' => $itemIds]);
        }
    }

    /**
     * @param array<string,mixed> $body
     * @return array{0:array<string,mixed>, 1:list<array<string,mixed>>} [hlavička, řádky]
     */
    private function validateBody(int $supplierId, array $body, bool $blockInactiveItems, bool $checkUnitDecimals = false): array
    {
        $docType = (string) ($body['doc_type'] ?? '');
        if (!in_array($docType, self::DOC_TYPES, true)) {
            throw new StockException('invalid_document', 'Neplatný typ dokladu (receipt|issue|transfer).');
        }
        $origin = (string) ($body['origin'] ?? 'manual');
        if (!in_array($origin, self::ORIGINS, true)) {
            throw new StockException('invalid_document', 'Neplatný původ dokladu.');
        }
        $docDate = trim((string) ($body['doc_date'] ?? ''));
        if (!self::isDate($docDate)) {
            throw new StockException('invalid_document', 'Datum dokladu je povinné (YYYY-MM-DD).');
        }
        $description = trim((string) ($body['description'] ?? ''));
        if ($description === '') {
            throw new StockException('invalid_document', 'Popis (obsah účetního případu) je povinný.');
        }

        $warehouseId = (int) ($body['warehouse_id'] ?? 0);
        $this->requireActiveWarehouse($supplierId, $warehouseId);

        $warehouseToId = null;
        if ($docType === 'transfer') {
            $warehouseToId = (int) ($body['warehouse_to_id'] ?? 0);
            if ($warehouseToId <= 0) {
                throw new StockException('invalid_document', 'Převodka vyžaduje cílový sklad.');
            }
            $this->requireActiveWarehouse($supplierId, $warehouseToId);
        }

        $rawLines = is_array($body['lines'] ?? null) ? $body['lines'] : [];
        if ($rawLines === []) {
            throw new StockException('invalid_document', 'Doklad musí mít aspoň jeden řádek.');
        }

        $itemIds = [];
        foreach ($rawLines as $rl) {
            if (is_array($rl)) {
                $itemIds[] = (int) ($rl['stock_item_id'] ?? 0);
            }
        }
        $meta = $this->itemsMeta($supplierId, array_values(array_unique($itemIds)));

        // Desetinná místa množství podle jednotky karty (2036): množství řádku je
        // v základní jednotce karty, `stock_items.unit` je volný text párovaný
        // s číselníkem bez ohledu na velikost písmen. Nic se nezaokrouhluje.
        if ($checkUnitDecimals) {
            $rows = [];
            foreach ($rawLines as $rl) {
                $id = is_array($rl) ? (int) ($rl['stock_item_id'] ?? 0) : 0;
                $rows[] = is_array($rl) ? ['qty' => $rl['qty'] ?? null, 'unit' => $meta[$id]['unit'] ?? '', 'stock_item_id' => $id] : null;
            }
            $tooPrecise = $this->unitPrecision->check($rows, 'qty');
            if ($tooPrecise !== []) {
                throw new StockException('quantity_decimals', UnitPrecision::ERROR_MESSAGE, 400, $tooPrecise);
            }
        }

        $hasLineAccounting = $docType === 'issue' && $origin === 'manual'
            && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $docDate);
        $lines    = [];
        $lineNo   = 1;
        $missing  = [];
        $inactive = [];
        foreach ($rawLines as $rl) {
            if (!is_array($rl)) {
                continue;
            }
            $itemId = (int) ($rl['stock_item_id'] ?? 0);
            if ($itemId <= 0 || !isset($meta[$itemId])) {
                $missing[] = $itemId;
                continue;
            }
            if ($blockInactiveItems && !$meta[$itemId]['is_active']) {
                // B10: neaktivní karta blokuje NOVÉ řádky draftu.
                $inactive[] = ['stock_item_id' => $itemId, 'sku' => $meta[$itemId]['sku'], 'name' => $meta[$itemId]['name']];
                continue;
            }
            if ($meta[$itemId]['item_type'] === 'service') {
                throw new StockException('service_item_no_stock', 'Služba nevede zásobu, na skladový doklad nepatří.', 422, [[
                    'stock_item_id' => $itemId,
                    'sku'           => $meta[$itemId]['sku'],
                ]]);
            }

            $qtyT = StockValuation::qtyToT((string) ($rl['qty'] ?? '0'));
            if ($qtyT <= 0) {
                throw new StockException('invalid_document', 'Množství řádku musí být větší než 0.', 422, [[
                    'stock_item_id' => $itemId,
                    'qty'           => (string) ($rl['qty'] ?? '0'),
                ]]);
            }

            // Výdej/převodka: ocenění se počítá při post() — draft drží 0 (A6).
            $unitCostMicro = 0;
            $extraC        = 0;
            if ($docType === 'receipt') {
                $unitCost = (float) ($rl['unit_cost'] ?? 0);
                if ($unitCost < 0) {
                    throw new StockException('invalid_document', 'Pořizovací cena nesmí být záporná.', 422, [[
                        'stock_item_id' => $itemId,
                    ]]);
                }
                $unitCostMicro = (int) round($unitCost * StockValuation::MICRO);
                $extraC        = StockValuation::valueToC((string) ($rl['extra_cost'] ?? '0'));
                if ($extraC < 0) {
                    throw new StockException('invalid_document', 'Vedlejší náklady nesmí být záporné.', 422, [[
                        'stock_item_id' => $itemId,
                    ]]);
                }
            }
            $qty      = StockValuation::tToDecimal($qtyT);
            $unitCost = StockValuation::microToDecimal($unitCostMicro);
            // Informativní hodnota draftu příjemky (post() ji přepočítá závazně).
            $valueC = $docType === 'receipt'
                ? StockValuation::valueToC(round((float) $qty * (float) $unitCost, 2)) + $extraC
                : 0;

            $linePurpose = $hasLineAccounting ? ($rl['accounting_purpose'] ?? null) : null;
            if ($linePurpose === '') {
                $linePurpose = null;
            }
            if ($linePurpose !== null && !in_array($linePurpose, StockAccountingPosting::MANUAL_ISSUE_PURPOSES, true)) {
                throw new StockException('stock_accounting_purpose_invalid', 'Neplatný účel řádku výdejky.', 422, ['line_no' => $lineNo]);
            }
            $dimensions = $hasLineAccounting ? ($rl['accounting_dimensions'] ?? []) : [];
            if (!is_array($dimensions) || count($dimensions) > 32) {
                throw new StockException('stock_dimension_invalid', 'Neplatné členění řádku výdejky.', 422, ['line_no' => $lineNo]);
            }
            foreach ($dimensions as $typeId => $valueId) {
                if (!is_int($typeId) || $typeId <= 0 || !is_int($valueId) || $valueId <= 0) {
                    throw new StockException('stock_dimension_invalid', 'Neplatné členění řádku výdejky.', 422, ['line_no' => $lineNo]);
                }
            }

            $lines[] = [
                'accounting_purpose'       => $linePurpose,
                'accounting_dimensions'    => $dimensions,
                'stock_item_id'            => $itemId,
                'qty'                      => $qty,
                'unit_cost'                => $unitCost,
                'value_total'              => StockValuation::cToDecimal($valueC),
                'extra_cost'               => StockValuation::cToDecimal($extraC),
                'invoice_item_id'          => isset($rl['invoice_item_id']) && (int) $rl['invoice_item_id'] > 0 ? (int) $rl['invoice_item_id'] : null,
                'purchase_invoice_item_id' => isset($rl['purchase_invoice_item_id']) && (int) $rl['purchase_invoice_item_id'] > 0 ? (int) $rl['purchase_invoice_item_id'] : null,
                'purchase_order_line_id'   => isset($rl['purchase_order_line_id']) && (int) $rl['purchase_order_line_id'] > 0 ? (int) $rl['purchase_order_line_id'] : null,
                'remember_seller_code'     => ($rl['remember_seller_code'] ?? false) === true,
                'fill_intrastat'           => ($rl['fill_intrastat'] ?? false) === true,
                'source_description'       => self::nullableString($rl['source_description'] ?? null),
                'source_qty'               => isset($rl['source_qty']) && $rl['source_qty'] !== null && $rl['source_qty'] !== ''
                    ? StockValuation::tToDecimal(StockValuation::qtyToT((string) $rl['source_qty'])) : null,
                'line_no'                  => $lineNo++,
                'note'                     => self::nullableString($rl['note'] ?? null),
                'tracking_mode'            => $meta[$itemId]['tracking_mode'],
                'location_id'              => StockLocationService::id($rl['location_id'] ?? null),
                'location_to_id'           => StockLocationService::id($rl['location_to_id'] ?? null),
                'tracking_input_json'      => $this->tracking->normalizeDraftInput(
                    $supplierId,
                    $itemId,
                    is_array($rl['tracking_allocations'] ?? null) ? $rl['tracking_allocations'] : [],
                ),
            ];
        }

        if ($missing !== []) {
            throw new StockException('invalid_document', 'Skladová karta nenalezena.', 422, ['stock_item_ids' => $missing]);
        }
        if ($inactive !== []) {
            throw new StockException('invalid_document', 'Neaktivní skladovou kartu nelze přidat na doklad.', 422, $inactive);
        }
        if ($lines === []) {
            throw new StockException('invalid_document', 'Doklad musí mít aspoň jeden řádek.');
        }

        $purpose = $body['accounting_purpose'] ?? null;
        if ($purpose === '') {
            $purpose = null;
        }
        if ($purpose !== null && ($docType !== 'issue' || !in_array($purpose, StockAccountingPosting::MANUAL_ISSUE_PURPOSES, true))) {
            throw new StockException('stock_accounting_purpose_invalid', 'Neplatný účel skladového dokladu.', 422);
        }

        $header = [
            'accounting_purpose'  => $purpose,
            'doc_type'            => $docType,
            'origin'              => $origin,
            'warehouse_id'        => $warehouseId,
            'warehouse_to_id'     => $warehouseToId,
            'doc_date'            => $docDate,
            'description'         => mb_substr($description, 0, 255),
            'partner_name'        => self::nullableString($body['partner_name'] ?? null),
            'invoice_id'          => isset($body['invoice_id']) && (int) $body['invoice_id'] > 0 ? (int) $body['invoice_id'] : null,
            'purchase_invoice_id' => isset($body['purchase_invoice_id']) && (int) $body['purchase_invoice_id'] > 0 ? (int) $body['purchase_invoice_id'] : null,
            'purchase_order_id'   => isset($body['purchase_order_id']) && (int) $body['purchase_order_id'] > 0 ? (int) $body['purchase_order_id'] : null,
            'stock_take_id'       => isset($body['stock_take_id']) && (int) $body['stock_take_id'] > 0 ? (int) $body['stock_take_id'] : null,
            'status'              => 'draft',
            'allow_over_delivery' => !empty($body['allow_over_delivery']),
        ];

        $this->locations->validateLines($supplierId, $docType, $warehouseId, $warehouseToId, $lines);
        $this->assertReferencesOwned($supplierId, $header, $lines);
        if ($header['doc_type'] === 'receipt') {
            StockDirectConsumption::guardReceipt($this->db->pdo(), $supplierId, array_column($lines, 'purchase_invoice_item_id'));
        }
        $this->assertCardSourceIsOwnInvoice($supplierId, $header, $lines);

        return [$header, $lines];
    }

    /**
     * Vazby dokladu do jiných agend (FV, PF, inventura) musí patřit témuž tenantovi.
     *
     * `warehouse_id` a `stock_item_id` mají vlastní kontrolu výš
     * (requireActiveWarehouse / itemsMeta); tyhle sloupce ji do opravy R2 neměly
     * a zapisovaly se rovnou z těla requestu (security report 2026-08, S102).
     * Únik z toho nebyl — všechny čtecí cesty skladu nesou `supplier_id` —, ale
     * trvalý zápis přes hranici firmy ano, a ten se stane únikem první den, kdy
     * na některý z těch sloupců někdo napíše JOIN.
     *
     * @param array<string,mixed>       $header
     * @param list<array<string,mixed>> $lines
     */
    private function assertReferencesOwned(int $supplierId, array $header, array $lines): void
    {
        $refs = [];
        foreach (array_keys(StockReferenceGuard::DIRECT) as $column) {
            $refs[$column] = $header[$column] ?? null;
        }
        foreach (array_keys(StockReferenceGuard::VIA_PARENT) as $column) {
            $refs[$column] = array_map(static fn (array $line): mixed => $line[$column] ?? null, $lines);
        }

        $bad = $this->references->violations($supplierId, $refs);
        if ($bad !== []) {
            throw new StockException(
                'invalid_reference',
                'Doklad odkazuje na záznam mimo vaši firmu.',
                422,
                $bad,
            );
        }
    }

    /**
     * Dávkové meta karet (validace + obohacení chyb) — přímý SQL místo N×find
     * (StockItemRepository je paralelní task; fallback dle zadání epicu).
     *
     * @param list<int> $itemIds
     * @return array<int,array{sku:string, name:string, is_active:bool, item_type:string, unit:string}>
     */
    private function itemsMeta(int $supplierId, array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, sku, name, item_type, is_active, supplier_id, unit, tracking_mode
               FROM stock_items WHERE supplier_id = ? AND id IN ($place)"
        );
        $stmt->execute(array_merge([$supplierId], $ids));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int) $r['id']] = [
                'sku'       => (string) $r['sku'],
                'name'      => (string) $r['name'],
                'is_active' => (bool) $r['is_active'],
                'item_type' => (string) $r['item_type'],
                'unit'      => (string) $r['unit'],
                'tracking_mode' => (string) $r['tracking_mode'],
            ];
        }
        return $out;
    }

    // ── interní: transakce ──────────────────────────────────────────────────────

    /**
     * Nested-tx vzor (CashDocumentService) + jeden retry celé transakce při
     * deadlocku 1213 / lock-wait timeoutu (§4.2) — jen když transakci vlastníme
     * (vnořené volání retry nechává na vlastníkovi transakce).
     *
     * Izolace READ COMMITTED (jen když transakci vlastníme): pod výchozím
     * REPEATABLE READ by čtení po lockLevels vracela stale snapshot a obešla by
     * celý zámkový návrh B3 (review CRITICAL 1). SET … bez SESSION platí pro
     * NÁSLEDUJÍCÍ transakci. POZN.: vnořený volající (issue hook FV) MUSÍ svou
     * obalující transakci spustit rovněž v READ COMMITTED.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function runInTransaction(callable $fn)
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }

        for ($attempt = 0; ; $attempt++) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            try {
                $result = $fn();
                $pdo->commit();
                return $result;
            } catch (\PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $mysqlCode = (int) ($e->errorInfo[1] ?? 0);
                if ($attempt === 0 && ($mysqlCode === 1213 || $mysqlCode === 1205)) {
                    continue; // jeden retry celé transakce (B3)
                }
                throw $e;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
    }

    // ── pomocné ─────────────────────────────────────────────────────────────────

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
}
