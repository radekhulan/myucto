<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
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
    ) {}

    public function documents(int $supplierId, string $from, string $until, int $offset): array
    {
        $this->guard->assertFeature($supplierId);
        $stmt = $this->db->pdo()->prepare("SELECT d.id,d.doc_number,d.doc_date,d.description,d.warehouse_id,w.name AS warehouse,
                CASE WHEN d.origin = 'inventory' THEN 'shortage' ELSE d.accounting_purpose END AS purpose,
                a.id AS assessment_id, a.nondeductible, a.vat_amount, a.income_treatment, a.vat_treatment
            FROM stock_documents d JOIN warehouses w ON w.id = d.warehouse_id AND w.supplier_id = d.supplier_id
            LEFT JOIN stock_tax_assessments a ON a.supplier_id = d.supplier_id AND a.active_document_id = d.id
            WHERE d.supplier_id = ? AND d.status = 'posted' AND d.doc_type = 'issue' AND d.journal_entry_id IS NOT NULL
                AND (d.origin = 'inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))
                AND d.doc_date BETWEEN ? AND ?
            ORDER BY d.doc_date DESC, d.id DESC LIMIT 51 OFFSET ?");
        $stmt->execute([$supplierId, $from, $until, $offset]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['rows' => array_slice($rows, 0, 50), 'has_more' => count($rows) > 50];
    }

    public function document(int $supplierId, int $documentId, bool $lock = false): array
    {
        if (!$lock) $this->guard->assertFeature($supplierId);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("SELECT d.id,d.doc_number,d.doc_date,d.description,d.warehouse_id,d.accounting_revision,d.status,w.name AS warehouse,
                CASE WHEN d.origin = 'inventory' THEN 'shortage' ELSE d.accounting_purpose END AS purpose
            FROM stock_documents d JOIN warehouses w ON w.id = d.warehouse_id AND w.supplier_id = d.supplier_id
            WHERE d.supplier_id = ? AND d.id = ? AND d.doc_type = 'issue' AND d.journal_entry_id IS NOT NULL
                AND (d.origin = 'inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))"
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $documentId]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Vhodná zaúčtovaná výdejka nebyla nalezena.', 404);
        $stmt = $pdo->prepare('SELECT l.id,l.stock_item_id,i.sku,i.name,l.qty,l.value_total FROM stock_document_lines l
            JOIN stock_items i ON i.id = l.stock_item_id AND i.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.document_id = ? ORDER BY l.line_no,l.id');
        $stmt->execute([$supplierId, $documentId]);
        $doc['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $doc['book_cost'] = StockValuation::cToDecimal(array_sum(array_map(static fn (array $row): int => StockValuation::valueToC((string) $row['value_total']), $doc['items'])));
        if (!$lock) {
            $doc['history'] = $this->history($supplierId, $documentId);
            $doc['vat_candidates'] = $this->vatCandidates($supplierId, array_unique(array_column($doc['items'], 'stock_item_id')), $doc['doc_date']);
        }
        return $doc;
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
        foreach ($rows as &$row) {
            foreach (['proof', 'protocol', 'document_snapshot'] as $name) {
                $row[$name] = $row[$name] === null ? null : json_decode($row[$name], true, flags: JSON_THROW_ON_ERROR);
            }
            $row['vat_sources'] = $sources[$row['id']] ?? [];
            $row['recoveries'] = $recoveries[$row['id']] ?? [];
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
            $compId = null;
            $compAmount = null;
            switch ($income) {
                case 'nondeductible':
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
                    if ($purpose !== 'normal_loss' || count($items) !== 1) StockTaxGuard::invalid();
                    $normId = StockTaxGuard::id($input['norm_id'] ?? null);
                    $normQty = array_sum($items);
                    $this->assertNorm($supplierId, $normId, $doc, (int) array_key_first($items), $normQty);
                    $nondeductible = 0;
                    break;
                case 'promotional_gift':
                    if ($purpose !== 'donation' || ($input['gift_requirements_confirmed'] ?? null) !== true
                        || count($doc['items']) !== 1) StockTaxGuard::invalid();
                    $unitValue = StockValuation::valueToC(StockTaxGuard::decimal($input['gift_unit_value'] ?? null, 2));
                    if ($unitValue <= 0 || $unitValue > 50_000 || array_sum($items) <= 0) StockTaxGuard::invalid();
                    $proof['gift_unit_value'] = StockValuation::cToDecimal($unitValue);
                    $nondeductible = 0;
                    break;
                default:
                    StockTaxGuard::invalid();
            }
            [$vatTreatment, $vatDate, $vatAmount, $vatSources] = $this->vat->assess($supplierId, $doc, $items, $input);
            if ($vatTreatment === 'external_document') {
                $proof['vat_document_ref'] = StockTaxGuard::text($input['vat_document_ref'] ?? null);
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
                $normId, $normQty === null ? null : StockValuation::tToDecimal($normQty), $vatTreatment, $vatDate, $vatAmount,
                json_encode($proof, JSON_THROW_ON_ERROR), $protocol === null ? null : json_encode($protocol, JSON_THROW_ON_ERROR),
                json_encode($snapshot, JSON_THROW_ON_ERROR), $actor]);
            $id = (int) $pdo->lastInsertId();
            if ($vatSources !== []) {
                $placeholders = implode(',', array_fill(0, count($vatSources), '(?,?,?,?,?,?,?,?,?,?,?,?)'));
                $params = array_merge(...array_map(static fn (array $source): array => [$supplierId, $id, ...$source], $vatSources));
                $pdo->prepare('INSERT INTO stock_tax_vat_sources
                    (supplier_id,assessment_id,stock_item_id,purchase_invoice_id,purchase_invoice_item_id,invoice_qty,stock_qty,claimed_vat,
                    claim_on,tax_point,deduction_until,evidence_ref) VALUES ' . $placeholders)->execute($params);
            }
            if ($vatTreatment === 'section77') {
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
            $q = $pdo->prepare('SELECT expense_on,nondeductible,purpose FROM stock_tax_assessments WHERE supplier_id=? AND id=? AND cancelled_at IS NULL FOR UPDATE');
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
            if (!in_array($original['purpose'], ['shortage', 'damage'], true) || $original['expense_on'] >= $period['starts_on']
                || $prior <= 0 || $prior > StockValuation::valueToC((string) $original['nondeductible'])) {
                throw new StockException('stock_tax_recovery_invalid', 'Doložte náhradu v pozdějším období a částku původního vyloučení z daňových nákladů.');
            }
            $revenue = $this->compensation($supplierId, $entryId, $period, $date);
            $q = $pdo->prepare('SELECT COALESCE(SUM(excluded_amount),0),MIN(prior_excluded_amount),MAX(recovery_on) FROM stock_tax_recoveries WHERE supplier_id=? AND assessment_id=? AND cancelled_at IS NULL');
            $q->execute([$supplierId, $assessmentId]);
            [$used, $previousLimit, $lastDate] = $q->fetch(PDO::FETCH_NUM);
            if ($lastDate !== null && $date < $lastDate) {
                throw new StockException('stock_tax_recovery_order', 'Náhrady evidujte v pořadí podle data zaúčtování.', 409);
            }
            if ($previousLimit !== null && StockValuation::valueToC((string) $previousLimit) !== $prior) {
                throw new StockException('stock_tax_recovery_limit_mismatch', 'Použijte stejnou částku vyloučenou v původním přiznání jako u již schválených náhrad.');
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
        }
        return $result;
    }

    private function assertNorm(int $supplierId, int $id, array $doc, int $item, int $qty): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT limit_qty FROM stock_tax_norms WHERE supplier_id=? AND id=? AND warehouse_id=? AND stock_item_id=?
            AND ? BETWEEN starts_on AND ends_on FOR UPDATE');
        $stmt->execute([$supplierId, $id, $doc['warehouse_id'], $item, $doc['doc_date']]);
        $limit = $stmt->fetchColumn();
        if ($limit === false) throw new StockException('stock_tax_norm_not_found', 'Norma neplatí pro tuto kartu, sklad nebo datum.');
        $stmt = $pdo->prepare('SELECT COALESCE(SUM(norm_qty),0) FROM stock_tax_assessments WHERE supplier_id=? AND norm_id=? AND cancelled_at IS NULL');
        $stmt->execute([$supplierId, $id]);
        $used = StockValuation::qtyToT((string) $stmt->fetchColumn());
        if ($qty <= 0 || $used + $qty > StockValuation::qtyToT((string) $limit)) {
            throw new StockException('stock_tax_norm_exceeded', 'Zadaný úbytek je nad zbývající normou. Úbytek do normy a manko rozdělte do samostatných výdejů.', 409);
        }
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
