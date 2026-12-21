<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockLedgerReader;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxRegister
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockTaxGuard $guard,
        private readonly PostingService $posting,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly StockLedgerReader $ledger,
        private readonly ActivityLogger $audit,
    ) {}

    public function norms(int $supplierId, string $date, ?int $warehouse = null, ?array $items = null): array
    {
        $this->guard->assertFeature($supplierId, $date);
        if ($items === []) return [];
        $scope = $items === null ? '' : ' AND n.warehouse_id=? AND n.stock_item_id IN ('
            . implode(',', array_fill(0, count($items), '?')) . ')';
        $q = $this->db->pdo()->prepare('SELECT n.*, i.name AS item, i.sku, w.name AS warehouse,
                n.limit_qty
                  - COALESCE((SELECT SUM(a.norm_qty) FROM stock_tax_assessments a
                      WHERE a.supplier_id=n.supplier_id AND a.norm_id=n.id AND a.cancelled_at IS NULL),0)
                  - COALESCE((SELECT SUM(x.norm_qty) FROM stock_tax_norm_allocations x
                      JOIN stock_tax_assessments a ON a.supplier_id=x.supplier_id AND a.id=x.assessment_id
                      WHERE x.supplier_id=n.supplier_id AND x.norm_id=n.id AND a.cancelled_at IS NULL),0) AS remaining_qty
            FROM stock_tax_norms n JOIN stock_items i ON i.id=n.stock_item_id AND i.supplier_id=n.supplier_id
            JOIN warehouses w ON w.id=n.warehouse_id AND w.supplier_id=n.supplier_id
            WHERE n.supplier_id=? AND ? BETWEEN n.starts_on AND n.ends_on' . $scope . ' ORDER BY i.sku,w.name,n.id'
            . ($items === null ? ' LIMIT 200' : ''));
        $q->execute($items === null ? [$supplierId, $date] : [$supplierId, $date, $warehouse, ...$items]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createNorm(int $supplierId, array $input, int $actor): int
    {
        $date = StockTaxGuard::date($input['entry_date'] ?? null);
        $item = StockTaxGuard::id($input['stock_item_id'] ?? null);
        $warehouse = StockTaxGuard::id($input['warehouse_id'] ?? null);
        $quantity = StockTaxGuard::decimal($input['limit_qty'] ?? null, 3);
        if (StockValuation::qtyToT($quantity) <= 0) StockTaxGuard::invalid();
        $reason = StockTaxGuard::text($input['reason'] ?? null, 4000);
        $evidence = StockTaxGuard::text($input['evidence_ref'] ?? null);
        return $this->guard->transaction($supplierId, function () use ($supplierId, $date, $item, $warehouse, $quantity, $reason, $evidence, $actor): int {
            $period = $this->guard->period($supplierId, $date);
            $this->guard->assertFeature($supplierId, $date);
            $this->scope($supplierId, $warehouse, $item);
            if ($period['starts_on'] !== $date) {
                throw new StockException('stock_tax_norm_start', 'Normu nastavte k prvnímu dni účetního období.');
            }
            $pdo = $this->db->pdo();
            $q = $pdo->prepare('SELECT id,limit_qty,rationale,evidence_ref FROM stock_tax_norms WHERE supplier_id=? AND warehouse_id=? AND stock_item_id=? AND starts_on=? FOR UPDATE');
            $q->execute([$supplierId, $warehouse, $item, $date]);
            if ($existing = $q->fetch(PDO::FETCH_ASSOC)) {
                if (StockValuation::qtyToT((string) $existing['limit_qty']) === StockValuation::qtyToT($quantity)
                    && $existing['rationale'] === $reason && $existing['evidence_ref'] === $evidence) return (int) $existing['id'];
                throw new StockException('stock_tax_norm_exists', 'Pro tuto kartu, sklad a období je už schválená norma.', 409);
            }
            $pdo->prepare('INSERT INTO stock_tax_norms (supplier_id,warehouse_id,stock_item_id,starts_on,ends_on,limit_qty,rationale,evidence_ref,approved_by)
                VALUES (?,?,?,?,?,?,?,?,?)')->execute([$supplierId, $warehouse, $item, $date, $period['ends_on'], $quantity, $reason, $evidence, $actor]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('stock.tax.norm_approved', $actor, 'stock_tax_norm', $id, [], supplierId: $supplierId);
            return $id;
        });
    }

    public function allowances(int $supplierId, string $date): array
    {
        $this->guard->assertFeature($supplierId);
        $stmt = $this->db->pdo()->prepare("SELECT c.*, i.sku, i.name AS item, w.name AS warehouse,
                    c.amount-COALESCE(SUM(r.amount),0) remaining_amount
            FROM stock_tax_allowance_events c JOIN stock_items i ON i.id=c.stock_item_id AND i.supplier_id=c.supplier_id
            JOIN warehouses w ON w.id=c.warehouse_id AND w.supplier_id=c.supplier_id
            LEFT JOIN stock_tax_allowance_events r ON r.supplier_id=c.supplier_id AND r.creation_id=c.id AND r.entry_date<=?
            WHERE c.supplier_id=? AND c.kind='create' AND c.entry_date<=? GROUP BY c.id
            ORDER BY c.entry_date DESC,c.id DESC LIMIT 200");
        $stmt->execute([$date, $supplierId, $date]);
        $creations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $this->db->pdo()->prepare("SELECT r.id,r.creation_id,r.entry_date,r.amount,r.reason,r.evidence_ref,r.stock_document_id,r.journal_entry_id
            FROM stock_tax_allowance_events r WHERE r.supplier_id=? AND r.kind='release' AND r.entry_date<=?
            ORDER BY r.entry_date DESC,r.id DESC LIMIT 200");
        $stmt->execute([$supplierId, $date]);
        return ['creations' => $creations, 'releases' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function postAllowance(int $supplierId, array $body, int $actor): int
    {
        $date = StockTaxGuard::date($body['entry_date'] ?? null);
        $key = $body['request_key'] ?? null;
        $kind = $body['kind'] ?? null;
        if (!is_string($key) || preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key) !== 1
            || !in_array($kind, ['create','release'], true)) StockTaxGuard::invalid();
        $fingerprint = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        $reason = StockTaxGuard::text($body['reason'] ?? null, 4000);
        $evidence = StockTaxGuard::text($body['evidence_ref'] ?? null);
        return $this->guard->transaction($supplierId, function () use ($supplierId, $body, $date, $kind, $reason, $evidence, $key, $fingerprint, $actor): int {
            $pdo = $this->db->pdo();
            $q = $pdo->prepare('SELECT id,request_hash FROM stock_tax_allowance_events WHERE supplier_id=? AND request_key=? FOR UPDATE');
            $q->execute([$supplierId, $key]);
            if ($existing = $q->fetch(PDO::FETCH_ASSOC)) {
                if (hash_equals($existing['request_hash'], $fingerprint)) return (int) $existing['id'];
                throw new StockException('stock_tax_request_reused', 'Opakovaný požadavek má změněné údaje. Obnovte formulář.', 409);
            }
            $this->guard->period($supplierId, $date);
            if ($kind === 'create') {
                $this->guard->assertFeature($supplierId, $date);
                \MyInvoice\Service\Stock\StockAccountingFeatures::assertNoPlannedB($pdo, $supplierId, $date);
                $item = StockTaxGuard::id($body['stock_item_id'] ?? null);
                $warehouse = StockTaxGuard::id($body['warehouse_id'] ?? null);
                $gross = max(0, $this->bookValue($supplierId, $warehouse, $item, $date));
                $estimated = StockValuation::valueToC(StockTaxGuard::decimal($body['estimated_value'] ?? null, 2));
                $available = $this->allowanceBalance($supplierId, $warehouse, $item, $date);
                $amount = $gross - $estimated - $available;
                $creation = $doc = null;
            } else {
                $creation = StockTaxGuard::id($body['creation_id'] ?? null);
                $q = $pdo->prepare("SELECT warehouse_id,stock_item_id,amount,entry_date FROM stock_tax_allowance_events
                    WHERE supplier_id=? AND id=? AND kind='create' FOR UPDATE");
                $q->execute([$supplierId, $creation]);
                $source = $q->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_allowance_missing', 'Původní opravná položka nebyla nalezena.', 404);
                $warehouse = (int) $source['warehouse_id'];
                $item = (int) $source['stock_item_id'];
                $gross = $estimated = null;
                $amount = StockValuation::valueToC(StockTaxGuard::decimal($body['amount'] ?? null, 2));
                $q = $pdo->prepare('SELECT COALESCE(SUM(amount),0),MAX(entry_date) FROM stock_tax_allowance_events WHERE supplier_id=? AND creation_id=?');
                $q->execute([$supplierId, $creation]);
                [$released, $lastRelease] = $q->fetch(PDO::FETCH_NUM);
                if ($date < $source['entry_date'] || ($lastRelease !== null && $date < $lastRelease)
                    || $amount > StockValuation::valueToC((string) $source['amount']) - StockValuation::valueToC((string) $released)) {
                    throw new StockException('stock_tax_allowance_balance', 'Rozpuštění nelze datovat před tvorbu nebo dřívější rozpuštění a částka nesmí překročit zůstatek.', 409);
                }
                $doc = isset($body['stock_document_id']) ? StockTaxGuard::id($body['stock_document_id']) : null;
                if ($doc !== null) {
                    $q = $pdo->prepare("SELECT l.id FROM stock_documents d JOIN stock_document_lines l ON l.supplier_id=d.supplier_id AND l.document_id=d.id
                        WHERE d.supplier_id=? AND d.id=? AND d.status='posted' AND d.doc_type='issue' AND d.warehouse_id=? AND l.stock_item_id=? AND d.doc_date=? LIMIT 1");
                    $q->execute([$supplierId, $doc, $warehouse, $item, $date]);
                    if ($q->fetchColumn() === false) throw new StockException('stock_tax_allowance_source', 'Výdejka neodpovídá datu, skladu a kartě opravné položky.');
                }
            }
            $type = $this->scope($supplierId, $warehouse, $item);
            if ($amount <= 0) throw new StockException('stock_tax_allowance_balance', 'Částka musí být kladná a tvorba vyžaduje doložené snížení hodnoty pod účetní ocenění.', 409);
            $asset = match ($type) { 'material' => '191', 'product' => '194', default => '196' };
            $expense = $this->posting->redirectedAccountCode($supplierId, '559Z', $date, true);
            $account = array_find($this->accounts->idToAccountMap($supplierId, $date, true), static fn (array $row): bool => $row['code'] === $expense);
            if (($account['tax_deductibility'] ?? null) !== 'non_deductible') {
                throw new StockException('stock_tax_allowance_account', 'Pro účetní opravné položky nastavte nedaňový účet 559Z.');
            }
            $money = StockValuation::cToDecimal($amount);
            $pdo->prepare('INSERT INTO stock_tax_allowance_events(supplier_id,warehouse_id,stock_item_id,entry_date,kind,creation_id,gross_value,estimated_value,
                amount,reason,evidence_ref,stock_document_id,request_key,request_hash,approved_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$supplierId, $warehouse, $item, $date, $kind, $creation,
                    $gross === null ? null : StockValuation::cToDecimal($gross), $estimated === null ? null : StockValuation::cToDecimal($estimated),
                    $money, $reason, $evidence, $doc, $key, $fingerprint, $actor]);
            $id = (int) $pdo->lastInsertId();
            $debit = $kind === 'create' ? $expense : $asset;
            $credit = $kind === 'create' ? $asset : $expense;
            $journal = $this->posting->postDocument($supplierId, 'stock_tax', $id, [
                ['account_code' => $debit, 'side' => 'debit', 'amount' => $money],
                ['account_code' => $credit, 'side' => 'credit', 'amount' => $money],
            ], ['entry_date' => $date, 'document_date' => $date, 'posted_by' => $actor, 'user_id' => $actor,
                'description' => $kind === 'create' ? 'Tvorba účetní opravné položky k zásobám' : 'Rozpuštění účetní opravné položky k zásobám']);
            $pdo->prepare('UPDATE stock_tax_allowance_events SET journal_entry_id=? WHERE supplier_id=? AND id=?')->execute([$journal, $supplierId, $id]);
            $this->audit->log('stock.tax.allowance_posted', $actor, 'stock_tax_allowance', $id, ['kind' => $kind, 'amount' => $money, 'journal_entry_id' => $journal], supplierId: $supplierId);
            return $id;
        });
    }

    private function scope(int $supplierId, int $warehouse, int $item): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT i.item_type FROM stock_items i JOIN warehouses w ON w.supplier_id=i.supplier_id
            WHERE i.supplier_id=? AND i.id=? AND w.id=? AND i.is_stocked=1');
        $stmt->execute([$supplierId, $item, $warehouse]);
        $type = $stmt->fetchColumn();
        if (!in_array($type, ['goods','material','product'], true)) throw new StockException('stock_tax_allowance_source', 'Vyberte sklad a skladovanou kartu své firmy.');
        return (string) $type;
    }

    private function bookValue(int $supplierId, int $warehouse, int $item, string $date): int
    {
        $value = 0;
        foreach ($this->ledger->stream($supplierId, $warehouse, $item, $date) as $line) {
            $value += (int) $line['direction'] * StockValuation::valueToC((string) $line['value_total']);
        }
        return $value;
    }

    private function allowanceBalance(int $supplierId, int $warehouse, int $item, string $date): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM(CASE WHEN kind='create' THEN amount ELSE -amount END),0), MAX(entry_date)
            FROM stock_tax_allowance_events WHERE supplier_id=? AND warehouse_id=? AND stock_item_id=?");
        $stmt->execute([$supplierId, $warehouse, $item]);
        [$balance, $last] = $stmt->fetch(PDO::FETCH_NUM);
        if ($last !== null && $last > $date) throw new StockException('stock_tax_allowance_balance', 'K této kartě a skladu už existuje pozdější opravná položka nebo její rozpuštění.', 409);
        return StockValuation::valueToC((string) $balance);
    }
}
