<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Repository\Section74bCorrectionRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Repository\VatCoefficientRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Vat\VatPostingAccounts;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use MyInvoice\Service\Vat\VatStatusService;

final class StockTaxVat
{
    public const SOURCE_TYPE = 'stock_tax_vat';

    public function __construct(
        private readonly StockTaxGuard $guard,
        private readonly VatLedgerService $ledger,
        private readonly VatStatusService $status,
        private readonly PostingService $posting,
        private readonly PostingRuleRepository $rules,
        private readonly AccountDefinitionRepository $accounts,
        private readonly VatCoefficientRepository $coefficients,
        private readonly TaxSubmissionRepository $submissions,
        private readonly Section74bCorrectionRepository $section74b,
        private readonly StockTaxVatOrigins $origins,
    ) {}

    public function isPayer(int $supplierId, string $date): bool
    {
        return !empty($this->status->statusAt($supplierId, $date)['is_vat_payer']);
    }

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

    public function assess(int $supplierId, array $document, array $items, array $input, array $normAllocations = [], bool $preview = false): array
    {
        $decision = $input['vat_treatment'] ?? null;
        if (!in_array($decision, ['not_applicable', 'documented_loss', 'external_document', 'section77'], true)) {
            StockTaxGuard::invalid();
        }
        if ($decision !== 'section77') {
            if (!empty($input['vat_sources']) || !empty($input['vat_on'])) StockTaxGuard::invalid();
            return [$decision, null, null, [], $this->otherTreatment($supplierId, $document, $input)];
        }
        if (!in_array($document['purpose'], ['shortage', 'damage', 'disposal', 'normal_loss'], true)) {
            throw new StockException('stock_tax_vat_basis', '§ 77 lze tady použít pro nedoložené nebo nepotvrzené zničení, ztrátu či odcizení zásob.');
        }
        $date = StockTaxGuard::date($input['vat_on'] ?? null);
        if (!$this->isPayer($supplierId, $date)) {
            throw new StockException('stock_tax_vat_basis', 'Zkontrolujte datum zjištění ztráty nebo zničení a plátcovství k tomuto dni.');
        }
        $this->guard->period($supplierId, $date, !$preview);
        if (!$preview) $this->guard->assertVatOpen($supplierId, $date);

        $normQty = [];
        foreach ($normAllocations as $item => $allocation) {
            $normQty[$item] = StockValuation::qtyToT($allocation['norm_qty']);
            $items[$item] -= $normQty[$item];
        }
        if (array_sum($items) <= 0) {
            throw new StockException('stock_tax_vat_basis', 'Vyrovnání odpočtu se u normovaného úbytku týká jen nedoloženého množství nad normu.');
        }
        $items = array_filter($items);
        $links = $this->origins->linked($supplierId, $document);
        if (($input['vat_source_method'] ?? null) === 'documented_estimate') {
            $relevantLinks = array_filter($links, static fn (array $link): bool => isset($items[$link['stock_item_id']]));
            return $this->estimated($supplierId, $date, $items, $relevantLinks, $input);
        }
        $sources = $input['vat_sources'] ?? [];
        if (!is_array($sources) || !array_is_list($sources) || count($sources) > 50) StockTaxGuard::invalid();
        $selected = [];
        foreach ($sources as $row) {
            if (!is_array($row)) StockTaxGuard::invalid();
            $id = StockTaxGuard::id($row['purchase_invoice_item_id'] ?? null);
            if (isset($selected[$id])) StockTaxGuard::invalid();
            $selected[$id] = $row;
        }

        $linked = array_column($links, null, 'source_id');
        foreach ($linked as $id => $link) {
            if (!isset($normQty[$link['stock_item_id']])) $selected[$id] ??= ['stock_qty' => StockValuation::tToDecimal(StockValuation::qtyToT((string) $link['qty']))];
        }
        if ($selected === []) StockTaxGuard::invalid();
        $original = $this->origins->invoiceRows($supplierId, array_keys($selected));
        $purchaseIds = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['purchase_invoice_id'], $original)));
        $credits = $purchaseIds === [] ? [] : $this->origins->creditInvoices($supplierId, $purchaseIds);
        $evidence = $this->ledger->stockPurchaseDeductionRows($supplierId, array_values(array_unique([...$purchaseIds, ...array_column($credits, 'id')])));
        $net74b = $this->section74b->netCorrectedByInvoice($supplierId, $purchaseIds, $date);
        $includingCurrent = $this->section74b->netCorrectedByInvoice(
            $supplierId, $purchaseIds, (new \DateTimeImmutable($date))->modify('first day of next month')->format('Y-m-d')
        );
        $sourceTotals = [];
        $itemIds = $this->origins->itemIds($supplierId, $purchaseIds);
        $claimedTotals = [];
        $creditTotals = [];
        $creditLines = [];
        $years = array_unique(array_map(static fn (string $d): int => (int) substr($d, 0, 4), array_filter(array_column($evidence, 'claim_date'))));
        $previousYears = array_map(static fn (int $year): int => $year - 1, $years);
        $coefficients = $this->coefficients->byYears($supplierId, array_values(array_unique([...$years, ...$previousYears])));
        $filed = $this->submissions->filedDphCoefficients($supplierId, $years);

        foreach ($evidence as $id => $vat) {
            $invoice = (int) $vat['invoice_id'];
            if (isset($credits[$id])) {
                if ($vat['claim_date'] !== null && $vat['claim_date'] <= $date) {
                    $credit = $credits[$id];
                    foreach ($this->creditParts($credit, $vat, $purchaseIds) as $parent => $part) {
                        $creditLines[$parent][] = [$id, $credit['stock_item_id'], $part];
                        $creditTotals[$parent][$id] = $part;
                    }
                }
                continue;
            }
            if ($vat['claim_date'] === null || $vat['claim_date'] > $date || $vat['vat_deduction_none']) continue;
            $sourceTotals[$invoice][$id] = $vat;
        }
        foreach ($sourceTotals as $invoice => $rows) {
            if (($net74b[$invoice] ?? 0) <= 0) continue;
            foreach ([...array_values($rows), ...array_values($creditTotals[$invoice] ?? [])] as $vat) {
                if (!$this->hasDeductionLine($vat)) continue;
                [, , $percent] = $this->coefficient($date, $vat, $coefficients, $filed);
                $claimedTotals[$invoice] = ($claimedTotals[$invoice] ?? 0) + $this->applyPercent(
                    StockValuation::valueToC((string) $vat['deduction_vat_czk']), $percent
                );
            }
        }

        $remaining = $items;
        $total = 0;
        $usedLinked = [];
        $proved = [];
        foreach ($selected as $id => $row) {
            $origin = $original[$id] ?? null;
            $vat = $evidence[$id] ?? null;
            if ($origin === null || $vat === null && $origin['deduction_mode'] !== 'none'
                || $vat !== null && ($vat['exchange_rate_missing'] || $vat['is_fixed_asset'])) {
                throw new StockException('stock_tax_vat_origin_missing', 'U řádku nebyl dohledán doložitelný zdroj odpočtu.');
            }
            $item = (int) $origin['stock_item_id'];
            $invoice = (int) $origin['purchase_invoice_id'];
            $purchaseQty = StockValuation::qtyToT((string) $origin['quantity']);
            $purchaseBase = $this->origins->baseQuantity($origin);
            $usedQty = StockValuation::qtyToT((string) $origin['used_qty']);
            $usedStock = StockValuation::qtyToT((string) $origin['used_stock_qty']);
            $stockQty = StockValuation::qtyToT(StockTaxGuard::decimal($row['stock_qty'] ?? null, 3));
            $linkQty = isset($linked[$id]) ? StockValuation::qtyToT((string) $linked[$id]['qty']) : null;
            if ($purchaseQty <= 0 || $purchaseBase <= 0 || $stockQty <= 0 || $stockQty > $purchaseBase - $usedStock
                || $stockQty > ($remaining[$item] ?? 0) || $linkQty !== null && (!isset($normQty[$item]) ? $stockQty !== $linkQty : $stockQty > $linkQty)) {
                $this->quantityError();
            }
            $invoiceQty = StockValuation::proportionalValue($purchaseQty, $usedStock + $stockQty, $purchaseBase) - $usedQty;
            if ($invoiceQty < 0 || isset($row['invoice_qty'])
                && StockValuation::qtyToT(StockTaxGuard::decimal($row['invoice_qty'], 3)) !== $invoiceQty) {
                $this->quantityError();
            }
            $claimOn = $vat['claim_date'] ?? $origin['issue_date'];
            $taxPoint = $vat['tax_date'] ?? $origin['tax_date'] ?? $claimOn;
            $limit = $this->deductionLimit($supplierId, $taxPoint);
            $deductionUntil = !empty($row['deduction_until']) ? StockTaxGuard::date($row['deduction_until']) : $limit;
            if ($claimOn > $date || $deductionUntil < $date || $deductionUntil > $limit) {
                throw new StockException('stock_tax_vat_deadline', 'Lhůta nebo den uplatnění odpočtu neodpovídají datu zjištění ztráty.');
            }

            [$provisional, $final, $percent] = $vat === null ? [null, null, 100] : $this->coefficient($date, $vat, $coefficients, $filed);
            $originalVat = StockValuation::valueToC((string) ($vat['vat_before_section75_czk'] ?? 0));
            $after75 = $vat !== null && $this->hasDeductionLine($vat) ? StockValuation::valueToC((string) $vat['deduction_vat_czk']) : 0;
            $credit = 0;
            $creditIds = [];
            foreach ($creditLines[$invoice] ?? [] as [$creditId, $creditItem, $creditVat]) {
                if (!$this->hasDeductionLine($creditVat) || (float) $creditVat['vat_rate'] !== (float) ($vat['vat_rate'] ?? 0)) continue;
                if ($creditItem !== null && (int) $creditItem !== $item) continue;
                $matching = array_filter($sourceTotals[$invoice] ?? [], static fn (array $source): bool =>
                    (float) $source['vat_rate'] === (float) $creditVat['vat_rate'] &&
                    ($creditItem === null || (int) ($itemIds[$source['line_id']] ?? 0) === (int) $creditItem));
                if (count($matching) !== 1) {
                    throw new StockException('stock_tax_vat_credit_ambiguous', 'Na fakturu navazuje dobropis. Doložte rozpis opravy odpočtu podle jednotlivých položek.');
                }
                $credit += StockValuation::valueToC((string) $creditVat['deduction_vat_czk']);
                $creditIds[] = $creditId;
            }
            if (abs(($net74b[$invoice] ?? 0.0) - ($includingCurrent[$invoice] ?? 0.0)) >= 0.005) {
                throw new StockException('stock_tax_vat_74b_period', 'V období zjištění existuje oprava podle § 74b. Doložte pořadí a skutečný zůstatek odpočtu.');
            }
            $netBefore76 = max(0, $after75 + $credit);
            $onSource = $this->applyPercent($netBefore76, $percent);
            $source74b = StockValuation::valueToC((string) max(0.0, $net74b[$invoice] ?? 0.0));
            $adjustment74b = $source74b > 0 && ($claimedTotals[$invoice] ?? 0) > 0
                ? StockValuation::proportionalValue($source74b, $onSource, $claimedTotals[$invoice]) : 0;
            $effective = max(0, $onSource - $adjustment74b);
            $claimed = $this->part($effective, $usedStock, $stockQty, $purchaseBase);
            $usedVat = StockValuation::valueToC((string) $origin['used_vat']);
            $unspent = $effective - $usedVat;
            $section74bPart = $this->part($onSource, $usedStock, $stockQty, $purchaseBase) - $claimed;
            if ($claimed > max(0, $unspent)) {
                throw new StockException('stock_tax_vat_review_required', 'Původní odpočet se změnil. Před schválením posuďte dřívější vyrovnání.');
            }
            if (isset($row['claimed_vat']) && $row['claimed_vat'] !== ''
                && $claimed !== StockValuation::valueToC(StockTaxGuard::decimal($row['claimed_vat'], 2))) {
                throw new StockException('stock_tax_vat_amount_mismatch', 'Částka se liší od vypočteného vyrovnání odpočtu.',
                    422, ['purchase_invoice_item_id' => $id, 'amount' => StockValuation::cToDecimal($claimed)]);
            }
            $remaining[$item] -= $stockQty;
            if ($linkQty !== null) $usedLinked[$item] = ($usedLinked[$item] ?? 0) + $stockQty;
            $total += $claimed;
            $calculation = [
                'invoice_unit' => $origin['unit'], 'stock_unit' => $origin['base_unit'], 'native_link' => $linkQty !== null,
                'original_qty' => $origin['quantity'], 'original_stock_qty' => StockValuation::tToDecimal($purchaseBase),
                'section75_percent' => $vat['section75_percent'] ?? null, 'rate' => $vat['vat_rate'] ?? null,
                'after_section75' => StockValuation::cToDecimal($after75), 'credit' => StockValuation::cToDecimal($credit),
                'credit_item_ids' => $creditIds, 'section74b' => StockValuation::cToDecimal($adjustment74b),
                'section74b_part' => StockValuation::cToDecimal($section74bPart),
                'used_vat' => StockValuation::cToDecimal($usedVat), 'used_stock_qty' => StockValuation::tToDecimal($usedStock),
            ];
            $proved[] = [$item, $invoice, $id, StockValuation::tToDecimal($invoiceQty), StockValuation::tToDecimal($stockQty),
                StockValuation::cToDecimal($claimed), $claimOn, $taxPoint, $deductionUntil,
                $linkQty !== null && empty($row['evidence_ref']) ? 'Nativní vazba' : StockTaxGuard::text($row['evidence_ref'] ?? null),
                StockValuation::cToDecimal($originalVat), StockValuation::cToDecimal($this->part($netBefore76, $usedStock, $stockQty, $purchaseBase)),
                $provisional, $final, json_encode($calculation, JSON_THROW_ON_ERROR)];
        }
        $linkedQuantity = [];
        foreach ($linked as $link) {
            $item = (int) $link['stock_item_id'];
            $linkedQuantity[$item] = ($linkedQuantity[$item] ?? 0) + StockValuation::qtyToT((string) $link['qty']);
        }
        $incomplete = false;
        foreach ($linkedQuantity as $item => $quantity) {
            $incomplete = $incomplete || ($usedLinked[$item] ?? 0) < $quantity - ($normQty[$item] ?? 0);
        }
        if (array_sum($remaining) !== 0 || $incomplete) {
            throw new StockException('stock_tax_vat_origin_incomplete', 'Rozpis musí pokrýt všechny kusy, na něž se vyrovnání vztahuje.');
        }
        return [$decision, $date, StockValuation::cToDecimal($total), $proved, []];
    }

    public function deductionLimit(int $supplierId, string $taxPoint): string
    {
        $year = (int) substr($taxPoint, 0, 4);
        if ($year >= 2025) return ($year + 2) . '-12-31';
        $month = (int) substr($taxPoint, 5, 2);
        $quarter = (int) ceil($month / 3);
        if ($month % 3 !== 0 && $this->submissions->findLatestForPeriod(
            $supplierId, 'dphdp3', $year, null, $quarter, ['B', 'O', 'D', 'E']
        ) !== null) {
            $month = $quarter * 3;
        }
        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year + 3, $month)))->format('Y-m-t');
    }

    public function subsequentCredits(int $supplierId, string $lossDate, array $sources): array
    {
        if ($sources === []) return [];
        $invoiceIds = array_values(array_unique(array_map('intval', array_column($sources, 'purchase_invoice_id'))));
        $credits = $this->origins->creditInvoices($supplierId, $invoiceIds);
        $creditIds = array_values(array_unique(array_map('intval', array_column($credits, 'id'))));
        if ($creditIds === []) return [];
        $result = [];
        foreach ($this->ledger->stockPurchaseDeductionRows($supplierId, $creditIds) as $lineId => $row) {
            if (!isset($credits[$lineId]) || $row['claim_date'] <= $lossDate || !$this->hasDeductionLine($row)) continue;
            $invoice = (int) $row['invoice_id'];
            foreach ($this->creditParts($credits[$lineId], $row, $invoiceIds) as $parent => $part) {
                $key = $invoice . ':' . $parent;
                $result[$key] ??= [
                    'purchase_invoice_id' => $parent,
                    'credit_invoice_id' => $invoice, 'claim_on' => $row['claim_date'], 'deduction_vat' => 0.0,
                ];
                $result[$key]['deduction_vat'] = round($result[$key]['deduction_vat'] + (float) $part['deduction_vat_czk'], 2);
            }
        }
        return array_values($result);
    }

    private function creditParts(array $credit, array $vat, array $purchaseIds): iterable
    {
        $base = array_sum($credit['shares']);
        $remaining = StockValuation::valueToC((string) $vat['deduction_vat_czk']);
        foreach ($credit['shares'] as $parent => $weight) {
            $part = StockValuation::proportionalValue($remaining, $weight, $base);
            $remaining -= $part;
            $base -= $weight;
            if (in_array($parent, $purchaseIds, true)) {
                $vat['deduction_vat_czk'] = StockValuation::cToDecimal($part);
                yield $parent => $vat;
            }
        }
    }

    private function quantityError(): never
    {
        throw new StockException('stock_tax_vat_origin_exceeded', 'Množství neodpovídá původnímu dokladu, doloženému převodu jednotek nebo již vyčerpanému množství.');
    }

    private function part(int $amount, int $used, int $quantity, int $total): int
    {
        return StockValuation::proportionalValue($amount, $used + $quantity, $total)
            - StockValuation::proportionalValue($amount, $used, $total);
    }

    private function applyPercent(int $amount, int $percent): int
    {
        return StockValuation::proportionalValue($amount, $percent, 100);
    }

    private function hasDeductionLine(array $vat): bool
    {
        $line = $vat['is_reverse_charge'] ? $vat['dphdp3_line_secondary'] : $vat['dphdp3_line'];
        return !$vat['vat_deduction_none'] && in_array($line, ['40','41','42','43','44','40k','41k','42k','43k','44k'], true);
    }

    private function coefficient(string $lossDate, array $vat, array $coefficients, array $filed): array
    {
        if (!str_ends_with($vat['dphdp3_line_secondary'] ?? '', 'k') && !str_ends_with($vat['dphdp3_line'] ?? '', 'k')) {
            return [null, null, 100];
        }
        return $this->reducedCoefficient($lossDate, $vat['claim_date'], $coefficients, $filed);
    }

    private function reducedCoefficient(string $lossDate, string $claimDate, array $coefficients, array $filed): array
    {
        $year = (int) substr($claimDate, 0, 4);
        $month = (int) substr($claimDate, 5, 2);
        $row = $coefficients[$year] ?? [];
        $prev = $coefficients[$year - 1] ?? [];
        $final = $filed[$year]['final_percent'] ?? (($row['settled_at'] ?? null) !== null ? $row['final_percent'] : null);
        $provisional = $filed[$year]['months'][$month] ?? $filed[$year]['quarters'][(int) ceil($month / 3)] ?? $row['provisional_percent']
            ?? (($prev['settled_at'] ?? null) !== null ? $prev['final_percent'] : null);
        if ($final === null && ($provisional === null || $year < (int) substr($lossDate, 0, 4))) {
            throw new StockException('stock_tax_vat_coefficient_missing', 'Doložte platný koeficient § 76 z roku původního odpočtu.');
        }
        return [$provisional, $final, (int) ($final ?? $provisional)];
    }

    public function stillHasExternalDocument(int $supplierId, string $date, array $proof): bool
    {
        if (!isset($proof['vat_invoice_id'], $proof['vat_document_on'], $proof['vat_document_amount'])) return false;
        try {
            $this->otherTreatment($supplierId, ['doc_date' => $date], ['vat_treatment' => 'external_document'] + $proof);
            return true;
        } catch (StockException) {
            return false;
        }
    }

    private function otherTreatment(int $supplierId, array $document, array $input): array
    {
        if (($input['vat_treatment'] ?? null) === 'external_document') {
            $id = StockTaxGuard::id($input['vat_invoice_id'] ?? null);
            $taxDate = StockTaxGuard::date($input['vat_document_on'] ?? null);
            $amount = StockValuation::valueToC(StockTaxGuard::decimal($input['vat_document_amount'] ?? null, 2));
            $rows = $this->ledger->iterateRows($supplierId, $taxDate, $taxDate, false, ['sale' => [$id]]);
            $total = 0;
            foreach ($rows as $row) {
                if (in_array($row['dphdp3_line'], ['1', '2'], true)) {
                    $total += StockValuation::valueToC((string) $row['vat_czk']);
                }
            }
            if ($amount <= 0 || $amount !== $total || $taxDate !== $document['doc_date']) {
                throw new StockException('stock_tax_vat_gift_document', 'Ověřte doklad v Knize DPH, částku na ř. 1 nebo 2 a datum bezúplatného dodání.');
            }
            return ['vat_invoice_id' => $id, 'vat_document_on' => $taxDate, 'vat_document_amount' => StockValuation::cToDecimal($total)];
        }
        if ($document['purpose'] === 'donation' && !empty($this->status->statusAt($supplierId, $document['doc_date'])['is_vat_payer'])) {
            $basis = $input['gift_vat_basis'] ?? null;
            if ($input['vat_treatment'] !== 'not_applicable'
                || !in_array($basis, ['no_deduction', 'economic_gift', 'business_sample'], true)) {
                throw new StockException('stock_tax_vat_gift_basis', 'Potvrďte důvod, proč dar nevstupuje do výstupní DPH.');
            }
            if ($basis === 'no_deduction') {
                $sources = $this->origins->linked($supplierId, $document);
                $origins = $sources === [] ? [] : $this->origins->invoiceRows($supplierId, array_column($sources, 'source_id'));
                $invoices = array_values(array_unique(array_map('intval', array_column($origins, 'purchase_invoice_id'))));
                $evidence = $this->ledger->stockPurchaseDeductionRows($supplierId, $invoices);
                foreach ($origins as $id => $origin) {
                    if (isset($evidence[$id]) && $this->hasDeductionLine($evidence[$id]) && $evidence[$id]['deduction_vat_czk'] > 0) {
                        throw new StockException('stock_tax_vat_gift_basis', 'Na známém zdroji je uplatněný odpočet DPH. Doložte jiný důvod nebo výstupní doklad.');
                    }
                }
            }
            return ['gift_vat_basis' => $basis, 'gift_vat_ref' => StockTaxGuard::text($input['gift_vat_ref'] ?? null)];
        }
        return [];
    }

    private function estimated(int $supplierId, string $date, array $items, array $links, array $input): array
    {
        if ($links !== []) {
            throw new StockException('stock_tax_vat_native_origin', 'U výdejky s dohledaným původem použijte nativní vazbu.');
        }
        $method = $input['vat_estimate_method'] ?? null;
        if (!in_array($method, ['fifo', 'weighted_average'], true)) StockTaxGuard::invalid();
        $amount = StockTaxGuard::decimal($input['vat_estimate_amount'] ?? null, 2);
        $estimate = [
            'method' => $method, 'approved_amount' => $amount, 'source_quantities' => $items,
            'evidence_ref' => StockTaxGuard::text($input['vat_calculation_ref'] ?? null),
            'reason' => StockTaxGuard::text($input['vat_calculation_reason'] ?? null, 4000),
        ];
        if (!empty($input['vat_estimate_reduced_base']) || !empty($input['vat_estimate_claim_on'])) {
            $claimOn = StockTaxGuard::date($input['vat_estimate_claim_on'] ?? null);
            $before76 = StockValuation::valueToC(StockTaxGuard::decimal($input['vat_estimate_reduced_base'] ?? null, 2));
            if ($claimOn > $date || $before76 <= 0) StockTaxGuard::invalid();
            $year = (int) substr($claimOn, 0, 4);
            [$provisional, $final, $percent] = $this->reducedCoefficient($date, $claimOn,
                $this->coefficients->byYears($supplierId, [$year, $year - 1]), $this->submissions->filedDphCoefficients($supplierId, [$year]));
            $claimed = $this->applyPercent($before76, $percent);
            if ($claimed > StockValuation::valueToC($amount)) {
                throw new StockException('stock_tax_vat_amount_mismatch', 'Doložená krácená část přesahuje celkové vyrovnání odpočtu.');
            }
            $estimate['section76'] = [
                'claim_on' => $claimOn, 'deduction_before_section76' => StockValuation::cToDecimal($before76),
                'claimed_vat' => StockValuation::cToDecimal($claimed),
                'section76_provisional_percent' => $provisional, 'section76_final_percent' => $final,
            ];
        }
        return ['section77', $date, $amount, [], ['estimated_vat' => $estimate]];
    }
}
