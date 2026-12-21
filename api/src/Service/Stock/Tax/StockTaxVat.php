<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Vat\VatPostingAccounts;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

final class StockTaxVat
{
    public const SOURCE_TYPE = 'stock_tax_vat';

    public function __construct(
        private readonly Connection $db,
        private readonly StockTaxGuard $guard,
        private readonly VatLedgerService $ledger,
        private readonly VatStatusService $status,
        private readonly PostingService $posting,
        private readonly PostingRuleRepository $rules,
        private readonly AccountDefinitionRepository $accounts,
    ) {}

    public function post(int $supplierId, int $assessmentId, string $date, string $amount, mixed $expense, int $actor): int
    {
        $chart = $this->accounts->listForDate($supplierId, $date, true);
        $active = array_filter($chart, static fn (array $account): bool => (bool) $account['is_active']);
        $byCode = array_column($active, null, 'account_code');
        $account = is_string($expense) ? ($byCode[$expense] ?? null) : null;
        if (($account['account_type'] ?? null) !== 'expense'
            || in_array((int) $account['id'], array_map('intval', array_column($active, 'parent_id')), true)) {
            throw new StockException('stock_tax_vat_expense_account', 'Vyberte aktivní nákladový účet k datu vyrovnání DPH.');
        }
        $rules = $this->rules->effectiveMap($supplierId, 'invoice.vat.') + $this->rules->effectiveMap($supplierId, 'vat.clearing.');
        $input = VatPostingAccounts::common($rules, 'input');
        if (!isset($byCode[$input]) || $input === VatPostingAccounts::settlement($rules)
            || VatPostingAccounts::rootCode($chart, $input) !== PostingService::VAT_SYNTHETIC) {
            throw new StockException('stock_tax_vat_input_account', 'Pro vyrovnání odpočtu nastavte aktivní účet vstupní DPH ve skupině 343.');
        }
        return $this->posting->postDocument($supplierId, self::SOURCE_TYPE, $assessmentId, [
            ['account_code' => $expense, 'side' => 'debit', 'amount' => $amount],
            ['account_code' => $input, 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => $date, 'document_date' => $date, 'posted_by' => $actor, 'user_id' => $actor,
            'description' => 'Vyrovnání odpočtu DPH u zásob (§ 77)']);
    }

    public function reverse(int $supplierId, int $assessmentId, int $journalId, string $date, int $actor): void
    {
        $this->posting->reverseStockTaxVat($supplierId, $journalId, $assessmentId, [
            'entry_date' => $date, 'posted_by' => $actor, 'user_id' => $actor,
            'description' => 'Storno vyrovnání odpočtu DPH u zásob (§ 77)',
        ]);
    }

    public function assess(int $supplierId, array $document, array $items, array $input): array
    {
        $decision = $input['vat_treatment'] ?? null;
        if (!in_array($decision, ['not_applicable', 'documented_loss', 'external_document', 'section77'], true)) {
            StockTaxGuard::invalid();
        }
        if ($decision !== 'section77') {
            if (!empty($input['vat_sources']) || !empty($input['vat_on'])) StockTaxGuard::invalid();
            return [$decision, null, null, []];
        }
        if (!in_array($document['purpose'], ['shortage', 'damage', 'disposal'], true)) {
            throw new StockException('stock_tax_vat_basis', '§ 77 lze tady použít pro nedoložené nebo nepotvrzené zničení, ztrátu či odcizení zásob.');
        }
        $date = StockTaxGuard::date($input['vat_on'] ?? null);
        if (empty($this->status->statusAt($supplierId, $date)['is_vat_payer'])) {
            throw new StockException('stock_tax_vat_basis', 'Účetní musí potvrdit den zjištění a plátcovství k tomuto dni.');
        }
        $this->guard->period($supplierId, $date);
        $this->guard->assertVatOpen($supplierId, $date);
        $sources = $input['vat_sources'] ?? null;
        if (!is_array($sources) || !array_is_list($sources) || count($sources) < 1 || count($sources) > 50) StockTaxGuard::invalid();

        $byId = [];
        foreach ($sources as $row) {
            if (!is_array($row)) StockTaxGuard::invalid();
            $id = StockTaxGuard::id($row['purchase_invoice_item_id'] ?? null);
            if (isset($byId[$id])) StockTaxGuard::invalid();
            $byId[$id] = $row;
        }
        $original = $this->originRows($supplierId, array_keys($byId));
        $purchaseIds = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['purchase_invoice_id'], $original)));
        $evidence = $this->ledger->stockPurchaseDeductionRows($supplierId, $purchaseIds);
        $remaining = $items;
        $total = 0;
        $proved = [];
        foreach ($byId as $id => $row) {
            $origin = $original[$id] ?? null;
            $vat = $evidence[$id] ?? null;
            if ($origin === null || $vat === null || $vat['exchange_rate_missing'] || $vat['is_fixed_asset'] || $vat['vat_deduction_none']) {
                throw new StockException('stock_tax_vat_origin_missing', 'U řádku nebyl dohledán doložitelný původ uplatněného odpočtu.');
            }
            $item = (int) $origin['stock_item_id'];
            $invoiceQty = StockValuation::qtyToT(StockTaxGuard::decimal($row['invoice_qty'] ?? null, 3));
            $stockQty = StockValuation::qtyToT(StockTaxGuard::decimal($row['stock_qty'] ?? null, 3));
            $claimed = StockValuation::valueToC(StockTaxGuard::decimal($row['claimed_vat'] ?? null, 2));
            $usedQty = StockValuation::qtyToT((string) $origin['used_qty']);
            $purchaseQty = StockValuation::qtyToT((string) $origin['quantity']);
            $maxClaim = StockValuation::valueToC((string) $vat['deduction_vat_czk']);
            $usedVat = StockValuation::valueToC((string) $origin['used_vat']);
            if ($invoiceQty <= 0 || $stockQty <= 0 || $claimed <= 0 || $purchaseQty <= 0 || $invoiceQty > $purchaseQty - $usedQty
                || $stockQty > ($remaining[$item] ?? 0) || $claimed > $maxClaim - $usedVat
                || $claimed > (int) round($maxClaim * ($invoiceQty / $purchaseQty))) {
                throw new StockException('stock_tax_vat_origin_exceeded', 'Rozpis přesahuje doložené množství nebo skutečně uplatněný odpočet na zdrojovém řádku.');
            }
            $claimOn = StockTaxGuard::date($vat['claim_date']);
            $taxPoint = StockTaxGuard::date($vat['tax_date']);
            $deductionUntil = StockTaxGuard::date($row['deduction_until'] ?? null);
            $maxUntil = $taxPoint >= '2025-01-01' ? ((int) substr($taxPoint, 0, 4) + 2) . '-12-31'
                : (new \DateTimeImmutable($taxPoint))->modify('first day of next month')->modify('+3 years -1 day')->format('Y-m-d');
            if ($claimOn > $date || $deductionUntil < $date || $deductionUntil > $maxUntil) {
                throw new StockException('stock_tax_vat_deadline', 'Zadaná lhůta odpočtu nebo den uplatnění odpočtu neodpovídají datu vyrovnání.');
            }
            $remaining[$item] -= $stockQty;
            $total += $claimed;
            $proved[] = [$item, (int) $origin['purchase_invoice_id'], $id, StockValuation::tToDecimal($invoiceQty),
                StockValuation::tToDecimal($stockQty), StockValuation::cToDecimal($claimed), $claimOn, $taxPoint, $deductionUntil,
                StockTaxGuard::text($row['evidence_ref'] ?? null)];
        }
        if (array_sum($remaining) !== 0) {
            throw new StockException('stock_tax_vat_origin_incomplete', 'Původ odpočtu musí pokrýt všechny kusy, pro které posouzení vyrovnání schvalujete.');
        }
        return [$decision, $date, StockValuation::cToDecimal($total), $proved];
    }

    private function originRows(int $supplierId, array $sourceIds): array
    {
        $marks = implode(',', array_fill(0, count($sourceIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT pi.id, pi.purchase_invoice_id, pi.stock_item_id, pi.quantity,
                COALESCE(SUM(IF(a.id IS NULL, 0, u.invoice_qty)), 0) AS used_qty,
                COALESCE(SUM(IF(a.id IS NULL, 0, u.claimed_vat)), 0) AS used_vat
            FROM purchase_invoice_items pi JOIN purchase_invoices p ON p.id = pi.purchase_invoice_id
            LEFT JOIN stock_tax_vat_sources u ON u.supplier_id = p.supplier_id AND u.purchase_invoice_item_id = pi.id
            LEFT JOIN stock_tax_assessments a ON a.supplier_id = u.supplier_id AND a.id = u.assessment_id AND a.cancelled_at IS NULL
            WHERE p.supplier_id = ? AND pi.id IN ($marks) GROUP BY pi.id, pi.purchase_invoice_id, pi.stock_item_id, pi.quantity");
        $stmt->execute([$supplierId, ...$sourceIds]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }
}
