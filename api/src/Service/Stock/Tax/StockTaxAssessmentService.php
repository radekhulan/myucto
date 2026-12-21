<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stock\StockAccountingTaxSettings;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxAssessmentService
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockTaxGuard $guard,
        private readonly StockTaxVat $vat,
        private readonly ActivityLogger $audit,
        private readonly StockTaxVatOrigins $origins,
        private readonly StockTaxRegister $register,
        private readonly StockTaxNormAssessment $normAssessment,
        private readonly StockTaxNormReclassification $reclassification,
        private readonly StockTaxGiftReview $giftReview,
    ) {}

    public function documents(int $supplierId, string $from, string $until, int $offset, bool $revaluedGifts = false): array
    {
        $this->guard->assertFeature($supplierId);
        $enabled = StockAccountingTaxSettings::appliesSql('d.supplier_id', 'd.doc_date');
        $scope = $revaluedGifts
            ? " AND " . StockTaxGiftReview::eligibleSql('a') . " AND d.id IN (
                SELECT b.target_document_id FROM stock_dated_cost_adjustments j
                JOIN stock_dated_cost_breakdown b ON b.supplier_id=j.supplier_id AND b.adjustment_id=j.id AND b.kind='expense'
                JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
                WHERE j.supplier_id=? AND j.entry_date BETWEEN ? AND ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            )" : ' AND d.doc_date BETWEEN ? AND ?';
        $stmt = $this->db->pdo()->prepare("SELECT d.id,d.doc_number,d.doc_date,d.description,d.warehouse_id,w.name AS warehouse,
                CASE WHEN d.origin = 'inventory' THEN 'shortage' ELSE d.accounting_purpose END AS purpose,
                a.id AS assessment_id, a.nondeductible, a.vat_amount, a.income_treatment, a.vat_treatment
            FROM stock_documents d JOIN warehouses w ON w.id = d.warehouse_id AND w.supplier_id = d.supplier_id
            LEFT JOIN stock_tax_assessments a ON a.supplier_id = d.supplier_id AND a.active_document_id = d.id
            WHERE d.supplier_id = ? AND d.status = 'posted' AND d.doc_type = 'issue' AND d.journal_entry_id IS NOT NULL
                AND (d.origin = 'inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))
                AND ($enabled OR a.id IS NOT NULL)
                $scope
            ORDER BY d.doc_date DESC, d.id DESC LIMIT 51 OFFSET ?");
        $stmt->execute($revaluedGifts ? [$supplierId, $supplierId, $from, $until, $offset] : [$supplierId, $from, $until, $offset]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['rows' => array_slice($rows, 0, 50), 'has_more' => count($rows) > 50];
    }

    public function document(int $supplierId, int $documentId, bool $lock = false): array
    {
        if (!$lock) $this->guard->assertFeature($supplierId);
        $pdo = $this->db->pdo();
        $enabled = StockAccountingTaxSettings::appliesSql('d.supplier_id', 'd.doc_date');
        $stmt = $pdo->prepare("SELECT d.id,d.doc_number,d.doc_date,d.description,d.warehouse_id,d.accounting_revision,d.status,d.origin,w.name AS warehouse,
                CASE WHEN d.origin = 'inventory' THEN 'shortage' ELSE d.accounting_purpose END AS purpose
            FROM stock_documents d JOIN warehouses w ON w.id = d.warehouse_id AND w.supplier_id = d.supplier_id
            WHERE d.supplier_id = ? AND d.id = ? AND d.doc_type = 'issue' AND d.journal_entry_id IS NOT NULL
                AND (d.origin = 'inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))
                AND ($enabled OR EXISTS (SELECT 1 FROM stock_tax_assessments a WHERE a.supplier_id=d.supplier_id AND a.stock_document_id=d.id))"
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $documentId]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Vhodná zaúčtovaná výdejka nebyla nalezena.', 404);
        $stmt = $pdo->prepare('SELECT l.id,l.stock_item_id,i.sku,i.name,l.qty,l.value_total,i.unit FROM stock_document_lines l
            JOIN stock_items i ON i.id = l.stock_item_id AND i.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.document_id = ? ORDER BY l.line_no,l.id');
        $stmt->execute([$supplierId, $documentId]);
        $doc['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $doc['book_cost'] = StockValuation::cToDecimal(array_sum(array_map(static fn (array $row): int => StockValuation::valueToC((string) $row['value_total']), $doc['items'])));
        if (!$lock) {
            $itemIds = array_unique(array_column($doc['items'], 'stock_item_id'));
            if (StockTaxNormAssessment::eligible($doc) && StockAccountingTaxSettings::enabledForDate($pdo, $supplierId, $doc['doc_date'])) {
                $doc['matching_norms'] = $this->register->norms($supplierId, $doc['doc_date'], (int) $doc['warehouse_id'], array_values($itemIds));
            }
            $doc['cost_adjustments'] = $this->costAdjustments($supplierId, $documentId);
            $doc['vat_payer'] = $this->vat->isPayer($supplierId, $doc['doc_date']);
            $doc['history'] = $this->history($supplierId, $documentId);
            foreach ($doc['history'] as $assessment) {
                if ($assessment['cancelled_at'] !== null || (int) $assessment['accounting_revision'] !== (int) $doc['accounting_revision']) continue;
                if ($doc['origin'] === 'inventory' && $assessment['income_treatment'] === 'approved_norm') {
                    $doc['norm_reclassification'] = $this->reclassification->proposal($supplierId, $assessment);
                }
                if ($doc['purpose'] === 'donation' && isset($assessment['proof']['gift_count'])) {
                    $doc['gift_revaluations'] = $this->giftReview->detail($supplierId, $assessment, $doc['cost_adjustments']);
                }
            }
            $doc['vat_linked_sources'] = $this->origins->linked($supplierId, $doc);
            $doc['vat_candidates'] = $this->vatCandidates($supplierId, array_unique(array_column($doc['items'], 'stock_item_id')), $doc['doc_date']);
        }
        return $doc;
    }

    public function previewVat(int $supplierId, int $documentId, array $input): array
    {
        $doc = $this->document($supplierId, $documentId);
        $items = [];
        foreach ($doc['items'] as $line) {
            $item = (int) $line['stock_item_id'];
            $items[$item] = ($items[$item] ?? 0) + StockValuation::qtyToT((string) $line['qty']);
        }
        $allocations = ($input['income_treatment'] ?? null) === 'approved_norm'
            ? $this->normAssessment->allocate($supplierId, $doc, $input) : [];
        [, $date, $amount, $sources] = $this->vat->assess($supplierId, $doc, $items, $input, $allocations, true);
        return ['vat_on' => $date, 'vat_amount' => $amount, 'sources' => array_map(static fn (array $source): array => [
            'purchase_invoice_id' => $source[1], 'purchase_invoice_item_id' => $source[2], 'invoice_qty' => $source[3],
            'stock_qty' => $source[4], 'claimed_vat' => $source[5], 'claim_on' => $source[6], 'deduction_until' => $source[8],
            'section76_provisional_percent' => $source[12], 'section76_final_percent' => $source[13],
        ], $sources)];
    }

    private function costAdjustments(int $supplierId, int $documentId): array
    {
        if (!$this->db->hasTable('stock_dated_cost_breakdown')) return [];
        $stmt = $this->db->pdo()->prepare("SELECT b.adjustment_id,e.id AS journal_entry_id,e.entry_date,SUM(b.amount) AS amount
            FROM stock_dated_cost_breakdown b
            JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
            JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
            WHERE b.supplier_id=? AND b.target_document_id=? AND b.kind='expense' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            GROUP BY b.adjustment_id,e.id,e.entry_date ORDER BY e.entry_date,b.adjustment_id");
        $stmt->execute([$supplierId, $documentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function vatCandidates(int $supplierId, array $items, string $lossDate): array
    {
        if ($items === []) return [];
        $marks = implode(',', array_fill(0, count($items), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT li.id,p.id purchase_invoice_id,p.vendor_invoice_number,p.issue_date,i.sku,li.quantity
            FROM purchase_invoice_items li JOIN purchase_invoices p ON p.id=li.purchase_invoice_id
            JOIN stock_items i ON i.id=li.stock_item_id AND i.supplier_id=p.supplier_id
            WHERE p.supplier_id=? AND li.stock_item_id IN ($marks) AND p.issue_date<=? AND li.quantity>0
                AND p.status NOT IN ('cancelled','draft') AND p.document_kind NOT IN ('advance','proforma','credit_note')
            ORDER BY p.issue_date DESC,p.id DESC,li.id LIMIT 50");
        $stmt->execute([$supplierId, ...array_values($items), $lossDate]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function history(int $supplierId, int $documentId): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM stock_tax_assessments WHERE supplier_id = ? AND stock_document_id = ? ORDER BY id DESC');
        $stmt->execute([$supplierId, $documentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return [];
        $ids = array_column($rows, 'id');
        $normAllocations = $this->normAssessment->history($supplierId, $ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM stock_tax_vat_sources WHERE supplier_id = ? AND assessment_id IN ($marks) ORDER BY id");
        $stmt->execute([$supplierId, ...$ids]);
        $sources = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $source) $sources[$source['assessment_id']][] = $source;
        $stmt = $pdo->prepare("SELECT id,assessment_id,journal_entry_id,recovery_on,excluded_amount,prior_excluded_amount,evidence_ref,approved_at,cancelled_at,cancel_reason
            FROM stock_tax_recoveries WHERE supplier_id=? AND assessment_id IN ($marks) ORDER BY recovery_on,id");
        $stmt->execute([$supplierId, ...$ids]);
        $recoveries = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $recovery) $recoveries[$recovery['assessment_id']][] = $recovery;
        $stmt = $pdo->prepare("SELECT id,assessment_id,original_vat_on,reviewed_on,amount,reason,evidence_ref,journal_entry_id,approved_amount,approved_at
            FROM stock_tax_vat_reviews WHERE supplier_id=? AND assessment_id IN ($marks)");
        $stmt->execute([$supplierId, ...$ids]);
        $reviews = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'assessment_id');
        foreach ($rows as &$row) {
            foreach (['proof', 'protocol', 'document_snapshot'] as $name) {
                $row[$name] = $row[$name] === null ? null : json_decode($row[$name], true, flags: JSON_THROW_ON_ERROR);
            }
            $row['vat_sources'] = $sources[$row['id']] ?? [];
            $row['norm_allocations'] = $normAllocations[$row['id']] ?? [];
            $row['vat_external_stale'] = $row['cancelled_at'] === null && $row['vat_treatment'] === 'external_document'
                && !$this->vat->stillHasExternalDocument($supplierId, $row['expense_on'], $row['proof']);
            $row['recoveries'] = $recoveries[$row['id']] ?? [];
            $row['vat_review'] = $reviews[$row['id']] ?? null;
            $row['vat_followup'] = $row['cancelled_at'] === null && $row['vat_on'] !== null
                ? $this->vat->subsequentCredits($supplierId, $row['vat_on'], $row['vat_sources']) : [];
            $row['vat_filed'] = $row['cancelled_at'] === null && $row['vat_on'] !== null && $this->guard->isVatFiled($supplierId, $row['vat_on']);
            $row['vat_return_filed'] = $row['vat_filed'] && $this->guard->hasFiledVatReturn($supplierId, $row['vat_on']);
            foreach ($row['vat_sources'] as &$source) {
                $source['calculation'] = $source['calculation'] !== null ? json_decode($source['calculation'], true, flags: JSON_THROW_ON_ERROR) : null;
            }
            unset($source);
            unset($row['request_hash'], $row['active_document_id'], $row['active_compensation_id']);
        }
        return $rows;
    }

    public function approve(int $supplierId, int $documentId, array $input, int $actor): int
    {
        $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        return $this->guard->transaction($supplierId, function () use ($supplierId, $documentId, $input, $actor, $hash): int {
            $pdo = $this->db->pdo();
            $doc = $this->document($supplierId, $documentId, true);
            $q = $pdo->prepare('SELECT id, request_hash FROM stock_tax_assessments WHERE supplier_id = ? AND active_document_id = ? FOR UPDATE');
            $q->execute([$supplierId, $documentId]);
            if ($existing = $q->fetch(PDO::FETCH_ASSOC)) {
                if (hash_equals($existing['request_hash'], $hash)) return (int) $existing['id'];
                throw new StockException('stock_tax_assessment_active', 'Výdejka už má schválené posouzení. Pro změnu je nejprve zrušte.', 409);
            }
            if ($doc['status'] !== 'posted' || ($input['accounting_revision'] ?? null) !== (int) $doc['accounting_revision']) {
                throw new StockException('stock_tax_document_changed', 'Pohyb se mezitím změnil. Načtěte jeho aktuální stav.', 409);
            }
            $period = $this->guard->period($supplierId, $doc['doc_date']);
            $this->guard->assertFeature($supplierId, $doc['doc_date']);
            $purpose = $doc['purpose'];
            $items = [];
            foreach ($doc['items'] as $line) {
                $item = (int) $line['stock_item_id'];
                $items[$item] = ($items[$item] ?? 0) + StockValuation::qtyToT((string) $line['qty']);
            }
            $book = StockValuation::valueToC($doc['book_cost']);
            $proof = [
                'reason' => StockTaxGuard::text($input['reason'] ?? null, 4000),
                'evidence_ref' => StockTaxGuard::text($input['evidence_ref'] ?? null),
            ];
            $protocol = $this->protocol($purpose, $input['protocol'] ?? null);
            $income = $input['income_treatment'] ?? null;
            $normId = null;
            $normQty = null;
            $allocations = [];
            $compId = null;
            $compAmount = null;
            switch ($income) {
                case 'nondeductible':
                    if ($purpose === 'donation' && ($input['gift_above_limit'] ?? false) === true) {
                        if (($input['gift_requirements_confirmed'] ?? null) !== true) StockTaxGuard::invalid();
                        $proof += $this->giftValue($supplierId, $doc, $input, $book, false);
                        $proof['gift_above_limit'] = 1;
                    }
                    $nondeductible = $book;
                    break;
                case 'compensated':
                    if (!in_array($purpose, ['shortage', 'damage'], true)) StockTaxGuard::invalid();
                    $compId = StockTaxGuard::id($input['compensation_entry_id'] ?? null);
                    $compAmount = $this->compensation($supplierId, $compId, $period);
                    $nondeductible = max(0, $book - $compAmount);
                    break;
                case 'qualifying_damage':
                    if (!in_array($purpose, ['shortage', 'damage'], true)
                        || !in_array($input['damage_basis'] ?? null, ['natural_disaster','unknown_offender'], true)) StockTaxGuard::invalid();
                    $proof['damage_basis'] = $input['damage_basis'];
                    $proof['authority_ref'] = StockTaxGuard::text($input['authority_ref'] ?? null);
                    $nondeductible = 0;
                    break;
                case 'documented_disposal':
                    if ($purpose !== 'disposal' || $protocol === null) StockTaxGuard::invalid();
                    $nondeductible = 0;
                    break;
                case 'approved_norm':
                    $allocations = $this->normAssessment->allocate($supplierId, $doc, $input);
                    if (!array_key_exists('norm_allocations', $input)) {
                        $legacy = reset($allocations);
                        $normId = $legacy['norm_id'];
                        $normQty = $legacy['norm_qty'];
                        $proof['loss_qty'] = $legacy['loss_qty'];
                    }
                    $nondeductible = $book - array_sum(array_map(StockTaxNormAssessment::deductible(...), $allocations));
                    break;
                case 'promotional_gift':
                    if ($purpose !== 'donation' || ($input['gift_requirements_confirmed'] ?? null) !== true) StockTaxGuard::invalid();
                    $proof += $this->giftValue($supplierId, $doc, $input, $book);
                    $nondeductible = 0;
                    break;
                default:
                    StockTaxGuard::invalid();
            }
            [$vatTreatment, $vatDate, $vatAmount, $vatSources, $vatProof] = $this->vat->assess($supplierId, $doc, $items, $input, $allocations);
            $proof += $vatProof;
            if ($vatTreatment === 'section77' && $protocol !== null && $vatDate !== $protocol['performed_on']) {
                $reason = $input['vat_date_reason'] ?? null;
                if (!is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason)) > 255) {
                    throw new StockException('stock_tax_vat_date_reason', 'Zdůvodněte, proč se den zjištění pro DPH liší od data v protokolu.');
                }
                $proof['vat_date_reason'] = trim($reason);
            }
            if (($vatProof['gift_vat_basis'] ?? null) === 'economic_gift' && ($income !== 'promotional_gift')) {
                $proof += $this->giftValue($supplierId, $doc, $input, $book);
            }
            if ($vatTreatment === 'section77' && $income !== 'nondeductible') {
                // Náhrada kryje celou škodu včetně vyrovnání DPH, teprve pak je i náklad z DPH daňový (§ 24 odst. 2 písm. l) ZDP).
                $covered = $income !== 'compensated' || $compAmount >= $book + StockValuation::valueToC((string) $vatAmount);
                $deductible = $input['vat_expense_deductible'] ?? ($nondeductible === 0 && $covered ? true : null);
                if (!is_bool($deductible)) {
                    throw new StockException('stock_tax_vat_expense_decision', 'Samostatně posuďte daňovou uznatelnost nákladu z vyrovnání DPH.');
                }
                $proof['vat_expense_deductible'] = $deductible ? 1 : 0;
                $proof['vat_expense_basis'] = StockTaxGuard::text($input['vat_expense_basis'] ?? $proof['reason']);
            }
            $snapshot = $doc;
            $snapshot['stock_document_id'] = $snapshot['id'];
            unset($snapshot['id']);
            foreach ($snapshot['items'] as &$snapshotItem) {
                $snapshotItem['stock_document_line_id'] = $snapshotItem['id'];
                unset($snapshotItem['id']);
            }
            unset($snapshotItem);
            $stmt = $pdo->prepare('INSERT INTO stock_tax_assessments
                (supplier_id,stock_document_id,accounting_revision,expense_on,purpose,book_cost,nondeductible,income_treatment,
                request_hash,compensation_entry_id,compensation_amount,norm_id,norm_qty,vat_treatment,vat_on,vat_amount,proof,protocol,document_snapshot,approved_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$supplierId, $documentId, $doc['accounting_revision'], $doc['doc_date'], $purpose, $doc['book_cost'],
                StockValuation::cToDecimal($nondeductible), $income, $hash, $compId, $compAmount === null ? null : StockValuation::cToDecimal($compAmount),
                $normId, $normQty, $vatTreatment, $vatDate, $vatAmount,
                json_encode($proof, JSON_THROW_ON_ERROR), $protocol === null ? null : json_encode($protocol, JSON_THROW_ON_ERROR),
                json_encode($snapshot, JSON_THROW_ON_ERROR), $actor]);
            $id = (int) $pdo->lastInsertId();
            if ($allocations !== [] && $normId === null) $this->normAssessment->save($supplierId, $id, $allocations);
            if ($vatSources !== []) {
                $placeholders = implode(',', array_fill(0, count($vatSources), '(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'));
                $params = array_merge(...array_map(static fn (array $source): array => [$supplierId, $id, ...$source], $vatSources));
                $pdo->prepare('INSERT INTO stock_tax_vat_sources
                    (supplier_id,assessment_id,stock_item_id,purchase_invoice_id,purchase_invoice_item_id,invoice_qty,stock_qty,claimed_vat,
                    claim_on,tax_point,deduction_until,evidence_ref,original_vat,deduction_before_section76,section76_provisional_percent,
                    section76_final_percent,calculation) VALUES ' . $placeholders)->execute($params);
            }
            if ($vatTreatment === 'section77' && StockValuation::valueToC($vatAmount) > 0) {
                $journal = $this->vat->post($supplierId, $id, $vatDate, $vatAmount, $input['vat_expense_account'] ?? null, $actor);
                $pdo->prepare('UPDATE stock_tax_assessments SET vat_journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
                    ->execute([$journal, $supplierId, $id]);
            }
            $this->audit->log('stock.tax.approved', $actor, 'stock_tax_assessment', $id, ['stock_document_id' => $documentId, 'income' => $income, 'vat' => $vatTreatment], supplierId: $supplierId);
            return $id;
        });
    }

    public function cancel(int $supplierId, int $id, string $reason, int $actor, bool $canPost = true): void
    {
        $this->guard->transaction($supplierId, function () use ($supplierId, $id, $reason, $actor, $canPost): void {
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare('SELECT expense_on,vat_on,vat_journal_entry_id,cancelled_at FROM stock_tax_assessments WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $stmt->execute([$supplierId, $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Posouzení nebylo nalezeno.', 404);
            if ($row['cancelled_at'] !== null) return;
            if ($row['vat_journal_entry_id'] !== null && !$canPost) {
                throw new StockException('forbidden', 'Ke stornu vyrovnání odpočtu potřebujete oprávnění zaúčtovat do deníku.', 403);
            }
            $linked = $pdo->prepare('SELECT journal_entry_id FROM stock_tax_norm_reclassifications WHERE supplier_id=? AND assessment_id=? AND journal_entry_id IS NOT NULL');
            $linked->execute([$supplierId, $id]);
            if ($linked->fetchColumn() !== false) {
                throw new StockException('stock_tax_norm_reclassification_linked', 'Před zrušením posouzení vyřešte navázané ruční přeúčtování.', 409);
            }
            $stmt = $pdo->prepare('SELECT id FROM stock_tax_recoveries WHERE supplier_id=? AND assessment_id=? AND cancelled_at IS NULL FOR UPDATE');
            $stmt->execute([$supplierId, $id]);
            if ($stmt->fetchColumn() !== false) {
                throw new StockException('stock_tax_recovery_in_use', 'Nejprve zrušte schválené náhrady z pozdějších období.', 409);
            }
            $this->guard->period($supplierId, $row['expense_on']);
            if ($row['vat_on'] !== null) {
                $this->guard->period($supplierId, $row['vat_on']);
                $this->guard->assertVatOpen($supplierId, $row['vat_on']);
            }
            if ($row['vat_journal_entry_id'] !== null) {
                $this->vat->reverse($supplierId, $id, (int) $row['vat_journal_entry_id'], $row['vat_on'], $actor);
            }
            $pdo->prepare('UPDATE stock_tax_assessments SET cancelled_at=CURRENT_TIMESTAMP(6),cancelled_by=?,cancel_reason=? WHERE supplier_id=? AND id=?')
                ->execute([$actor, $reason, $supplierId, $id]);
            $this->audit->log('stock.tax.cancelled', $actor, 'stock_tax_assessment', $id, ['reason' => $reason], supplierId: $supplierId);
        });
    }

    public function approveRecovery(int $supplierId, int $assessmentId, array $input, int $actor): int
    {
        $entryId = StockTaxGuard::id($input['journal_entry_id'] ?? null);
        $date = StockTaxGuard::date($input['recovery_on'] ?? null);
        $evidence = StockTaxGuard::text($input['evidence_ref'] ?? null);
        $priorAmount = StockTaxGuard::decimal($input['prior_excluded_amount'] ?? null, 2);
        $prior = StockValuation::valueToC($priorAmount);
        return $this->guard->transaction($supplierId, function () use ($supplierId, $assessmentId, $entryId, $date, $evidence, $priorAmount, $prior, $actor): int {
            $pdo = $this->db->pdo();
            $q = $pdo->prepare("SELECT a.expense_on,a.purpose,a.income_treatment FROM stock_tax_assessments a
                JOIN stock_documents d ON d.supplier_id=a.supplier_id AND d.id=a.active_document_id
                    AND d.accounting_revision=a.accounting_revision AND d.status='posted'
                WHERE a.supplier_id=? AND a.id=? AND a.cancelled_at IS NULL FOR UPDATE");
            $q->execute([$supplierId, $assessmentId]);
            $original = $q->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Schválené posouzení nebylo nalezeno.', 404);
            $q = $pdo->prepare('SELECT id,assessment_id,recovery_on,prior_excluded_amount,evidence_ref FROM stock_tax_recoveries WHERE supplier_id=? AND active_journal_entry_id=? FOR UPDATE');
            $q->execute([$supplierId, $entryId]);
            $existing = $q->fetch(PDO::FETCH_ASSOC);
            if ($existing && (int) $existing['assessment_id'] === $assessmentId && $existing['recovery_on'] === $date
                && StockValuation::valueToC((string) $existing['prior_excluded_amount']) === $prior && $existing['evidence_ref'] === $evidence) {
                return (int) $existing['id'];
            }
            $period = $this->guard->period($supplierId, $date);
            $limit = $this->incomeExclusionThrough($supplierId, $assessmentId, $date);
            if (!in_array($original['purpose'], ['shortage', 'damage'], true) || $original['expense_on'] >= $period['starts_on']
                || !in_array($original['income_treatment'], ['nondeductible', 'compensated'], true) || $prior <= 0 || $prior > $limit) {
                throw new StockException('stock_tax_recovery_invalid', 'Doložte náhradu v pozdějším období a částku vyloučenou z daňových nákladů včetně přecenění.');
            }
            $revenue = $this->compensation($supplierId, $entryId, $period, $date);
            $q = $pdo->prepare('SELECT SUM(excluded_amount) OVER (),prior_excluded_amount,recovery_on FROM stock_tax_recoveries
                WHERE supplier_id=? AND assessment_id=? AND cancelled_at IS NULL ORDER BY recovery_on DESC,id DESC LIMIT 1');
            $q->execute([$supplierId, $assessmentId]);
            [$used, $previousLimit, $lastDate] = $q->fetch(PDO::FETCH_NUM) ?: [0, null, null];
            if ($lastDate !== null) {
                if ($date < $lastDate) {
                    throw new StockException('stock_tax_recovery_order', 'Náhrady evidujte v pořadí podle data zaúčtování.', 409);
                }
                $previousCap = $this->incomeExclusionThrough($supplierId, $assessmentId, $lastDate);
                if ($prior > StockValuation::valueToC((string) $previousLimit) + max(0, $limit - $previousCap)) {
                    throw new StockException('stock_tax_recovery_limit_mismatch', 'Doloženou částku lze navýšit do výše pozdějších vyloučených nákladů.');
                }
            }
            $exclude = min($revenue, $prior - StockValuation::valueToC((string) $used));
            if ($exclude <= 0) {
                throw new StockException('stock_tax_recovery_limit_exceeded', 'Původní nedaňový náklad je již v evidenci náhrad plně vyčerpán.', 409);
            }
            $pdo->prepare('INSERT INTO stock_tax_recoveries (supplier_id,assessment_id,journal_entry_id,recovery_on,excluded_amount,prior_excluded_amount,evidence_ref,approved_by) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$supplierId, $assessmentId, $entryId, $date, StockValuation::cToDecimal($exclude), $priorAmount, $evidence, $actor]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('stock.tax.recovery.approved', $actor, 'stock_tax_recovery', $id, ['assessment_id' => $assessmentId, 'journal_entry_id' => $entryId], supplierId: $supplierId);
            return $id;
        });
    }

    public function cancelRecovery(int $supplierId, int $id, string $reason, int $actor): void
    {
        $this->guard->transaction($supplierId, function () use ($supplierId, $id, $reason, $actor): void {
            $pdo = $this->db->pdo();
            $q = $pdo->prepare('SELECT recovery_on,cancelled_at FROM stock_tax_recoveries WHERE supplier_id=? AND id=? FOR UPDATE');
            $q->execute([$supplierId, $id]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Schválená náhrada nebyla nalezena.', 404);
            if ($row['cancelled_at'] !== null) return;
            $this->guard->period($supplierId, $row['recovery_on']);
            $pdo->prepare('UPDATE stock_tax_recoveries SET cancelled_at=CURRENT_TIMESTAMP(6),cancelled_by=?,cancel_reason=? WHERE supplier_id=? AND id=?')
                ->execute([$actor, $reason, $supplierId, $id]);
            $this->audit->log('stock.tax.recovery.cancelled', $actor, 'stock_tax_recovery', $id, ['reason' => $reason], supplierId: $supplierId);
        });
    }

    private function incomeExclusionThrough(int $supplierId, int $assessmentId, string $date): int
    {
        $dated = $this->db->hasTable('stock_dated_cost_breakdown')
            ? StockTaxCostHistory::expenseAdjustmentSql('a.supplier_id', 'a.stock_document_id', '?') : '0';
        $stmt = $this->db->pdo()->prepare('SELECT ' . StockTaxCostHistory::recoveryLimitSql('a', $dated)
            . ' FROM stock_tax_assessments a WHERE a.supplier_id=? AND a.id=?');
        $stmt->execute($dated === '0' ? [$supplierId, $assessmentId] : [$date, $supplierId, $assessmentId]);
        return StockValuation::valueToC((string) $stmt->fetchColumn());
    }

    private function giftValue(int $supplierId, array $document, array $input, int $book, bool $withinLimit = true): array
    {
        $qty = count($document['items']) === 1 ? StockValuation::qtyToT((string) $document['items'][0]['qty']) : null;
        $count = isset($input['gift_count']) && $input['gift_count'] !== null ? StockTaxGuard::id($input['gift_count'])
            : ($qty !== null && $qty % 1000 === 0 ? intdiv($qty, 1000) : 0);
        if ($count <= 0 || $count > 99999999999) StockTaxGuard::invalid();
        if (array_any($document['items'], static fn (array $row): bool =>
            StockValuation::qtyToT((string) $row['qty']) < $count * 1000
                || StockValuation::qtyToT((string) $row['qty']) % ($count * 1000) !== 0)) {
            throw new StockException('stock_tax_gift_count', 'Počet kusů nebo stejných sad musí odpovídat položkám výdejky.');
        }
        $links = $this->origins->linked($supplierId, $document);
        $rows = $links === [] ? [] : $this->origins->invoiceRows($supplierId, array_column($links, 'source_id'));
        $net = 0;
        $covered = 0;
        foreach ($links as $link) {
            $row = $rows[$link['source_id']] ?? null;
            $baseQty = $row === null ? 0 : $this->origins->baseQuantity($row);
            if ($baseQty <= 0 || !isset($row['net_czk'])) continue;
            $issuedQty = StockValuation::qtyToT((string) $link['qty']);
            $net += StockValuation::proportionalValue(StockValuation::valueToC((string) $row['net_czk']), $issuedQty, $baseQty);
            $covered += $issuedQty;
        }
        $issued = array_sum(array_map(static fn (array $row): int => StockValuation::qtyToT((string) $row['qty']), $document['items']));
        $hasNetEvidence = $issued > 0 && $issued === $covered;
        $giftValue = $hasNetEvidence ? $net : $book;
        $unitValue = StockValuation::proportionalValue($giftValue, 1, $count);
        if (!$withinLimit && $giftValue <= 50_000 * $count) {
            throw new StockException('stock_tax_gift_value', 'Doložená hodnota jednoho předmětu nebo sady musí převyšovat 500 Kč bez DPH.');
        }
        if (($withinLimit && $giftValue > 50_000 * $count) || isset($input['gift_unit_value']) && $input['gift_unit_value'] !== ''
            && StockValuation::valueToC(StockTaxGuard::decimal($input['gift_unit_value'], 2)) !== $unitValue) {
            throw new StockException('stock_tax_gift_value', 'Doložená hodnota jednoho předmětu nebo sady musí odpovídat ocenění a nepřekročit 500 Kč bez DPH.');
        }
        return [
            'gift_unit_value' => StockValuation::cToDecimal($unitValue), 'gift_count' => $count,
            'gift_base_total' => StockValuation::cToDecimal($giftValue),
            'gift_matches_book' => $giftValue === $book ? 1 : 0, 'gift_purchase_item_ids' => $hasNetEvidence ? array_keys($rows) : [],
        ];
    }

    private function protocol(string $purpose, mixed $raw): ?array
    {
        if (!in_array($purpose, ['shortage','damage','disposal'], true) && $raw === null) return null;
        if (!is_array($raw)) StockTaxGuard::invalid();
        $result = [];
        foreach (['cause','procedure','place','disposition','responsible_person','evidence_ref'] as $field) {
            $result[$field] = StockTaxGuard::text($raw[$field] ?? null, 1000);
        }
        $result['performed_on'] = StockTaxGuard::date($raw['performed_on'] ?? null);
        $time = $raw['time'] ?? null;
        if (!is_string($time) || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) !== 1) StockTaxGuard::invalid();
        $result['time'] = $time;
        if ($purpose === 'disposal') {
            if (!in_array($raw['restricted_goods'] ?? null, ['not_present','cannot_be_circulated'], true)) StockTaxGuard::invalid();
            $result['restricted_goods'] = $raw['restricted_goods'];
            if ($raw['restricted_goods'] === 'cannot_be_circulated') {
                $result['restricted_goods_ref'] = StockTaxGuard::text($raw['restricted_goods_ref'] ?? null, 1000);
            }
        }
        return $result;
    }

    private function compensation(int $supplierId, int $entryId, array $period, ?string $date = null): int
    {
        $pdo = $this->db->pdo();
        $lock = $pdo->prepare('SELECT id FROM journal_entries WHERE supplier_id=? AND id=? FOR UPDATE NOWAIT');
        $lock->execute([$supplierId, $entryId]);
        $lock->fetchColumn();
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN l.side='credit' AND c.account_code LIKE '648%' THEN l.signed_amount ELSE 0 END),0) revenue,
                COALESCE(SUM(CASE WHEN l.side='debit' AND (c.account_code LIKE '335%' OR c.account_code LIKE '378%') THEN l.signed_amount ELSE 0 END),0) claim
            FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id AND l.supplier_id=e.supplier_id
            JOIN chart_of_accounts c ON c.id=l.account_id AND c.supplier_id=l.supplier_id
            WHERE e.supplier_id=? AND e.id=? AND e.period_id=? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND (? IS NULL OR e.entry_date=?)
                AND NOT EXISTS (SELECT 1 FROM journal_entries original WHERE original.supplier_id=e.supplier_id AND original.reversed_by=e.id)
                AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals pair WHERE pair.supplier_id=e.supplier_id AND pair.entry_id=e.id)
                AND NOT EXISTS (SELECT 1 FROM stock_tax_assessments a WHERE a.supplier_id=e.supplier_id AND a.active_compensation_id=e.id)
                AND NOT EXISTS (SELECT 1 FROM stock_tax_recoveries r WHERE r.supplier_id=e.supplier_id AND r.active_journal_entry_id=e.id)");
        $stmt->execute([$supplierId, $entryId, $period['id'], $date, $date]);
        $totals = $stmt->fetch(PDO::FETCH_ASSOC);
        $value = StockValuation::valueToC((string) $totals['revenue']);
        if ($value <= 0 || $value !== StockValuation::valueToC((string) $totals['claim'])) {
            throw new StockException('stock_tax_compensation_invalid', 'Vyberte jedinečný zaúčtovaný předpis náhrady MD 335 nebo 378 / D 648 s odpovídajícím datem a účetním obdobím.');
        }
        return $value;
    }
}
