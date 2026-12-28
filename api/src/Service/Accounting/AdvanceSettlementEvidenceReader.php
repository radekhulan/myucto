<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Support\Sql\CashSettledAmountSql;
use PDO;

final class AdvanceSettlementEvidenceReader
{
    public function __construct(private readonly Connection $db) {}

    public function forFxItem(int $supplierId, array $item, string $asOf, bool $currentRead = false): array
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Advance evidence requires a caller snapshot transaction.');
        if ($currentRead) (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        $type = (string) $item['doc_type'];
        if (!in_array($type, ['invoice', 'purchase_invoice'], true)) throw new \InvalidArgumentException('Invalid advance document type.');
        $direction = $type === 'invoice' ? 'sale' : 'purchase';
        $table = $type === 'invoice' ? 'invoices' : 'purchase_invoices';
        $link = $type === 'invoice' ? 'parent_invoice_id' : 'advance_purchase_invoice_id';
        $kind = $type === 'invoice' ? 'invoice_type' : 'document_kind';
        $document = $this->rows("SELECT d.*,cur.code AS currency_code FROM {$table} d JOIN currencies cur ON cur.id=d.currency_id WHERE d.supplier_id=? AND d.id=?", [$supplierId, (int) $item['doc_id']], $currentRead)[0] ?? null;
        if ($document === null) throw new \RuntimeException('Advance document is missing.');
        $none = ['complete' => true, 'findings' => [], 'active' => false, 'applied_foreign' => '0.00', 'applied_czk' => '0.00', 'members' => [], 'sources' => []];
        if ((string) $document[$kind] !== 'invoice') return $none;
        $parentId = (int) ($document[$link] ?? 0);
        // Přijatá faktura s víc zálohami (PurchaseAdvanceLinks) hlavičku nemá: s uhrazenou
        // zálohou v hlavičce skončí jako nedoložená (advance_lineage_missing), kurzový rozdíl
        // se pak dopočítat odmítne a nic neodhaduje.
        if ($parentId === 0) {
            return bccomp((string) $document['advance_paid_amount'], '0', 2) === 0 ? $none
                : array_replace($none, ['complete' => false, 'findings' => ['advance_lineage_missing']]);
        }
        $parent = $this->rows("SELECT d.*,cur.code AS currency_code FROM {$table} d JOIN currencies cur ON cur.id=d.currency_id WHERE d.supplier_id=? AND d.id=?", [$supplierId, $parentId], $currentRead)[0] ?? null;
        if ($parent === null || (string) $parent[$kind] !== ($direction === 'sale' ? 'proforma' : 'advance')) {
            return array_replace($none, ['complete' => false, 'findings' => ['advance_parent_unproven']]);
        }
        $children = $this->rows("SELECT id FROM {$table} WHERE supplier_id=? AND {$link}=? AND {$kind}='invoice' AND status NOT IN ('draft','cancelled') ORDER BY id", [$supplierId, $parentId], $currentRead);
        $findings = [];
        if (count($children) !== 1 || (int) $children[0]['id'] !== (int) $document['id']) $findings[] = 'advance_final_membership_unproven';
        if (strtoupper((string) $parent['currency_code']) !== strtoupper((string) $document['currency_code'])) $findings[] = 'advance_document_currency_conflict';
        $rate = (string) $parent['exchange_rate'];
        if (!is_numeric($rate) || bccomp($rate, '0', 12) <= 0) return array_replace($none, ['complete' => false, 'findings' => ['advance_rate_missing']]);
        $receipts = $this->receiptMembers($supplierId, $direction, $parentId, $asOf, $currentRead);
        $sources = [];
        $available = [];
        $availableForeign = [];
        $unitValues = [];
        $seen = [];
        foreach ($receipts as &$receipt) {
            $identity = $receipt['source_type'] . ':' . ($receipt['representation'] ?? 'native') . ':' . $receipt['member_id'];
            if (isset($seen[$identity])) { $findings[] = 'advance_receipt_entry_ambiguous'; continue; }
            $seen[$identity] = true;
            $currency = strtoupper((string) $receipt['currency']);
            $amount = JournalLineAmount::decimal($receipt['amount']);
            if ($receipt['source_type'] === 'cash') {
                if ($currency === strtoupper((string) $parent['currency_code']) && $receipt['amount_foreign'] !== null) $amount = JournalLineAmount::decimal($receipt['amount_foreign']);
                elseif ($currency === 'CZK') $amount = JournalLineAmount::decimal(bcdiv($amount, $rate, 16));
                else $findings[] = 'advance_receipt_currency_unproven';
                if (($direction === 'sale' && $receipt['cash_type'] === 'out') || ($direction === 'purchase' && $receipt['cash_type'] === 'in')) $amount = bcsub('0', $amount, 2);
            } elseif ($currency !== strtoupper((string) $parent['currency_code'])) {
                if ($currency === 'CZK') $amount = JournalLineAmount::decimal(bcdiv($amount, $rate, 16));
                else $findings[] = 'advance_receipt_currency_unproven';
            }
            if ($receipt['source_type'] === 'bank' && $receipt['bank_amount'] !== null
                && (($direction === 'purchase' && bccomp((string) $receipt['bank_amount'], '0', 2) > 0)
                    || ($direction === 'sale' && bccomp((string) $receipt['bank_amount'], '0', 2) < 0))) $amount = bcsub('0', $amount, 2);
            $receipt['document_amount'] = $amount;
            $allocation = JournalLineAmount::decimal(bcmul($amount, $rate, 16));
            $entryId = (int) $receipt['entry_id'];
            $sources[$entryId] ??= $this->entryLines($supplierId, $entryId, $currentRead);
            $candidates = [];
            $refund = bccomp($allocation, '0', 2) < 0;
            $receiptSide = ($direction === 'sale') !== $refund ? 'credit' : 'debit';
            foreach ($sources[$entryId] as $line) {
                if (!in_array($line['account_type'], ['asset', 'liability', 'equity'], true)) continue;
                if ($line['side'] !== $receiptSide) continue;
                $accountId = (int) $line['account_id'];
                $candidates[$accountId] = bcadd($candidates[$accountId] ?? '0.00', (string) $line['signed_amount'], 2);
            }
            if (count($candidates) !== 1) { $findings[] = 'advance_receipt_account_unproven'; continue; }
            $accountId = (int) array_key_first($candidates);
            $share = '1';
            if ($receipt['source_type'] === 'bank') {
                $pool = $this->bankAllocation($supplierId, $direction, $parentId, $receipt, $parent, $currentRead);
                array_push($findings, ...$pool['findings']);
                $receipt['pool'] = $pool;
                $share = $pool['share'];
            }
            $exactAllocation = bcmul($candidates[$accountId], $share, 16);
            $allocation = JournalLineAmount::decimal($exactAllocation);
            if (bccomp($exactAllocation, $allocation, 12) !== 0) $findings[] = 'advance_receipt_allocation_rounding_unproven';
            if ($refund) $allocation = bcsub('0', $allocation, 2);
            $availableForeign[$accountId] = bcadd($availableForeign[$accountId] ?? '0.00', $amount, 2);
            if (bccomp($amount, '0', 2) !== 0) $unitValues[$accountId][] = [$allocation, $amount];
            $available[$accountId] = bcadd($available[$accountId] ?? '0.00', $allocation, 2);
            $receipt['account_id'] = $accountId;
            $receipt['allocated_czk'] = $allocation;
        }
        unset($receipt);
        foreach ($available as $amount) if (bccomp($amount, '0', 2) < 0) $findings[] = 'advance_refund_exceeds_receipts';
        $taxChildren = $direction === 'sale'
            ? $this->rows("SELECT d.id,d.exchange_rate,cur.code AS currency_code FROM invoices d JOIN currencies cur ON cur.id=d.currency_id WHERE d.supplier_id=? AND d.invoice_type='tax_document' AND (d.parent_invoice_id=? OR EXISTS (SELECT 1 FROM invoice_payments p WHERE p.supplier_id=d.supplier_id AND p.invoice_id=? AND p.tax_document_invoice_id=d.id" . ($currentRead ? ' FOR UPDATE' : '') . ')) ORDER BY d.id', [$supplierId, $parentId, $parentId], $currentRead)
            : $this->rows("SELECT d.id,d.exchange_rate,cur.code AS currency_code FROM purchase_invoices d JOIN currencies cur ON cur.id=d.currency_id WHERE d.supplier_id=? AND d.document_kind='tax_document' AND d.parent_purchase_invoice_id=? ORDER BY d.id", [$supplierId, $parentId], $currentRead);
        foreach ($taxChildren as $taxChild) {
            $taxEntries = $this->rows('SELECT e.id FROM journal_entries e LEFT JOIN journal_entries rev ON rev.id=e.reversed_by AND rev.supplier_id=e.supplier_id WHERE e.supplier_id=? AND e.source_type=? AND e.source_id=? AND e.posted_at IS NOT NULL AND e.entry_date<=? AND (e.reversed_by IS NULL OR rev.entry_date>?) ORDER BY e.id', [$supplierId, $type, (int) $taxChild['id'], $asOf, $asOf], $currentRead);
            foreach ($taxEntries as $taxEntry) {
                $entryId = (int) $taxEntry['id'];
                $sources[$entryId] = $this->entryLines($supplierId, $entryId, $currentRead);
                foreach ($sources[$entryId] as $line) {
                    $counterId = (int) $line['account_id'];
                    if (!isset($available[$counterId])) continue;
                    $amount = $line['side'] === ($direction === 'sale' ? 'debit' : 'credit') ? (string) $line['signed_amount'] : bcsub('0', (string) $line['signed_amount'], 2);
                    $available[$counterId] = bcsub($available[$counterId], $amount, 2);
                    $taxRate = (string) $taxChild['exchange_rate'];
                    if (strtoupper((string) $taxChild['currency_code']) !== strtoupper((string) $parent['currency_code']) || bccomp($taxRate, '0', 12) <= 0) {
                        $findings[] = 'advance_tax_currency_unproven';
                        continue;
                    }
                    $taxForeign = JournalLineAmount::decimal(bcdiv($amount, $taxRate, 16));
                    if (bccomp(JournalLineAmount::decimal(bcmul($taxForeign, $taxRate, 16)), $amount, 2) !== 0) $findings[] = 'advance_tax_valuation_unproven';
                    foreach (['-0.01', '0.01'] as $adjacent) {
                        if (bccomp(JournalLineAmount::decimal(bcmul(bcadd($taxForeign, $adjacent, 2), $taxRate, 16)), $amount, 2) === 0) $findings[] = 'advance_tax_valuation_unproven';
                    }
                    $availableForeign[$counterId] = bcsub($availableForeign[$counterId], $taxForeign, 2);
                }
            }
        }
        $entries = $this->rows('SELECT e.id FROM journal_entries e LEFT JOIN journal_entries rev ON rev.id=e.reversed_by AND rev.supplier_id=e.supplier_id WHERE e.supplier_id=? AND e.source_type=? AND e.source_id=? AND e.posted_at IS NOT NULL AND e.entry_date<=? AND (e.reversed_by IS NULL OR rev.entry_date>?) ORDER BY e.id', [$supplierId, $type, (int) $document['id'], $asOf, $asOf], $currentRead);
        $originals = [];
        $settlement = '0.00';
        $settlementFx = '0.00';
        $counter = [];
        $accountId = (int) $item['account_id'];
        foreach ($entries as $entry) {
            $entryId = (int) $entry['id'];
            $sources[$entryId] = $this->entryLines($supplierId, $entryId, $currentRead);
            foreach ($sources[$entryId] as $line) {
                if ((int) $line['account_id'] === $accountId) {
                    if ($line['currency_code'] === $item['currency_code']) $originals[] = $line;
                    elseif ($line['currency_code'] === null && $line['side'] === ($direction === 'sale' ? 'credit' : 'debit')) $settlement = bcadd($settlement, (string) $line['signed_amount'], 2);
                } elseif (isset($available[(int) $line['account_id']]) && $line['side'] === ($direction === 'sale' ? 'debit' : 'credit')) {
                    $counter[(int) $line['account_id']] = bcadd($counter[(int) $line['account_id']] ?? '0.00', (string) $line['signed_amount'], 2);
                } elseif (($line['line_text'] ?? null) === PostingService::ADVANCE_FX_LINE_TEXT
                    && in_array($line['account_type'], ['revenue', 'expense'], true)) {
                    $settlementFx = $line['side'] === ($direction === 'sale' ? 'debit' : 'credit')
                        ? bcsub($settlementFx, (string) $line['signed_amount'], 2)
                        : bcadd($settlementFx, (string) $line['signed_amount'], 2);
                }
            }
        }
        if (count($originals) !== 1) $findings[] = 'advance_original_allocation_unproven';
        $counterTotal = '0.00';
        foreach ($counter as $counterId => $amount) {
            if (bccomp($amount, $available[$counterId], 2) > 0) $findings[] = 'advance_settlement_exceeds_receipts';
            $counterTotal = bcadd($counterTotal, $amount, 2);
        }
        if (bccomp($settlement, bcsub($counterTotal, $settlementFx, 2), 2) !== 0) $findings[] = 'advance_settlement_pair_unproven';
        $applied = bcadd($settlement, $available[$accountId] ?? '0.00', 2);
        $foreign = $availableForeign[$accountId] ?? '0.00';
        foreach ($counter as $counterId => $amount) {
            $poolCzk = $available[$counterId];
            $poolForeign = $availableForeign[$counterId];
            if (bccomp($amount, $poolCzk, 2) === 0) {
                $foreign = bcadd($foreign, $poolForeign, 2);
                continue;
            }
            if (bccomp($poolCzk, '0', 2) <= 0) { $findings[] = 'advance_settlement_valuation_unproven'; continue; }
            $values = $unitValues[$counterId];
            [$firstCzk, $firstForeign] = $values[0];
            foreach ($values as [$czk, $fx]) {
                if (bccomp(bcmul($czk, $firstForeign, 4), bcmul($firstCzk, $fx, 4), 4) !== 0) $findings[] = 'advance_settlement_valuation_unproven';
            }
            if ($taxChildren !== []) $findings[] = 'advance_partial_tax_settlement_unproven';
            $foreign = bcadd($foreign, JournalLineAmount::decimal(bcdiv(bcmul($amount, $poolForeign, 16), $poolCzk, 16)), 2);
        }
        if (bccomp($foreign, JournalLineAmount::decimal($item['amount_foreign']), 2) > 0 || bccomp($foreign, '0', 2) < 0) $findings[] = 'advance_settlement_amount_conflict';
        return ['complete' => $findings === [], 'findings' => array_values(array_unique($findings)), 'active' => true, 'parent_id' => $parentId,
            'applied_foreign' => $foreign, 'applied_czk' => $applied, 'members' => $receipts, 'sources' => $sources];
    }

    private function bankAllocation(int $supplierId, string $direction, int $parentId, array $receipt, array $parent, bool $currentRead): array
    {
        $bankId = (int) $receipt['source_id'];
        $bank = $this->rows("SELECT bt.amount,UPPER(COALESCE(NULLIF(bt.currency,''),bs.currency)) AS currency FROM bank_transactions bt JOIN bank_statements bs ON bs.id=bt.statement_id WHERE bs.supplier_id=? AND bt.id=?", [$supplierId, $bankId], $currentRead)[0] ?? null;
        if ($bank === null || bccomp((string) $bank['amount'], '0', 2) === 0) return ['share' => '0', 'findings' => ['advance_receipt_bank_missing'], 'members' => []];
        $capacity = JournalLineAmount::decimal($bank['amount']);
        if (bccomp($capacity, '0', 2) < 0) $capacity = bcsub('0', $capacity, 2);
        $native = $this->rows('SELECT id,invoice_id,amount,currency FROM invoice_payments WHERE supplier_id=? AND bank_transaction_id=? ORDER BY id', [$supplierId, $bankId], $currentRead);
        $legacy = $this->rows('SELECT id,invoice_id,purchase_invoice_id,amount FROM payment_matches WHERE supplier_id=? AND bank_transaction_id=? ORDER BY id', [$supplierId, $bankId], $currentRead);
        $findings = [];
        $nativeByInvoice = [];
        $claims = [];
        foreach ($native as $member) $nativeByInvoice[(int) $member['invoice_id']][] = $member;
        $legacyByInvoice = [];
        foreach ($legacy as $member) {
            if ($member['invoice_id'] !== null) $legacyByInvoice[(int) $member['invoice_id']] = bcadd($legacyByInvoice[(int) $member['invoice_id']] ?? '0.00', (string) $member['amount'], 2);
        }
        foreach ($nativeByInvoice as $invoiceId => $members) {
            $amount = '0.00';
            $documentAmount = '0.00';
            foreach ($members as $member) $documentAmount = bcadd($documentAmount, (string) $member['amount'], 2);
            $currencies = array_unique(array_map(static fn (array $r): string => strtoupper((string) $r['currency']), $members));
            if (count($currencies) !== 1) $findings[] = 'advance_receipt_currency_unproven';
            if ($currencies === [(string) $bank['currency']]) {
                $amount = $documentAmount;
                if (isset($legacyByInvoice[$invoiceId]) && bccomp($amount, $legacyByInvoice[$invoiceId], 2) !== 0) $findings[] = 'advance_receipt_representation_conflict';
            } elseif (isset($legacyByInvoice[$invoiceId])) {
                $amount = $legacyByInvoice[$invoiceId];
                $doc = $this->rows('SELECT d.exchange_rate,c.code FROM invoices d JOIN currencies c ON c.id=d.currency_id WHERE d.supplier_id=? AND d.id=?', [$supplierId, $invoiceId], $currentRead)[0];
                if (!\MyInvoice\Service\Bank\FxPaymentSettlement::isFullCzkSettlement((float) $amount, (float) $documentAmount, (string) $doc['code'], (float) $doc['exchange_rate'], (string) $bank['currency'])) $findings[] = 'advance_receipt_representation_conflict';
            } elseif (count($native) === 1 && $legacy === [] && $invoiceId === $parentId && $direction === 'sale'
                && \MyInvoice\Service\Bank\FxPaymentSettlement::isFullCzkSettlement((float) $capacity, (float) $documentAmount, (string) $parent['currency_code'], (float) $parent['exchange_rate'], (string) $bank['currency'])) {
                $amount = $capacity;
            } else {
                $findings[] = 'advance_receipt_bank_allocation_unproven';
            }
            $claims['invoice:' . $invoiceId] = $amount;
        }
        foreach ($legacy as $member) {
            if ($member['invoice_id'] !== null && isset($nativeByInvoice[(int) $member['invoice_id']])) continue;
            $key = $member['invoice_id'] !== null ? 'invoice:' . $member['invoice_id'] : 'purchase_invoice:' . $member['purchase_invoice_id'];
            $claims[$key] = bcadd($claims[$key] ?? '0.00', (string) $member['amount'], 2);
        }
        $total = '0.00';
        foreach ($claims as $claim) {
            if (bccomp($claim, '0', 2) < 0) $findings[] = 'advance_receipt_pool_conflict';
            $total = bcadd($total, $claim, 2);
        }
        if (bccomp($total, $capacity, 2) > 0) $findings[] = 'advance_receipt_pool_conflict';
        $key = ($direction === 'sale' ? 'invoice:' : 'purchase_invoice:') . $parentId;
        $own = $claims[$key] ?? '0.00';
        if ($direction === 'sale' && isset($nativeByInvoice[$parentId]) && count($nativeByInvoice[$parentId]) > 1) {
            $sum = '0.00';
            foreach ($nativeByInvoice[$parentId] as $member) $sum = bcadd($sum, (string) $member['amount'], 2);
            $own = bcmul($own, bcdiv((string) $receipt['amount'], $sum, 16), 16);
        } elseif ($direction === 'purchase' || ($receipt['representation'] ?? '') === 'payment_match') {
            $own = (string) $receipt['amount'];
        }
        return ['share' => bcdiv($own, $capacity, 16), 'findings' => array_values(array_unique($findings)), 'capacity' => $capacity, 'claims' => $claims, 'members' => ['native' => $native, 'legacy' => $legacy]];
    }

    private function receiptMembers(int $supplierId, string $direction, int $parentId, string $asOf, bool $currentRead): array
    {
        $bank = $direction === 'sale'
            ? "ip.id AS member_id,ip.amount,ip.currency,ip.bank_transaction_id AS source_id,NULL AS bank_amount"
            : "pm.id AS member_id,pm.amount,UPPER(COALESCE(NULLIF(bt.currency,''),NULLIF(bs.currency,''),'CZK')) AS currency,pm.bank_transaction_id AS source_id,bt.amount AS bank_amount";
        $out = [];
        foreach (['bank' => $bank, 'cash' => "cd.id AS member_id,cd.total_amount AS amount,cd.currency_code AS currency,cd.id AS source_id,NULL AS bank_amount,cd.amount_foreign,cd.doc_type AS cash_type"] as $source => $select) {
            $sql = $this->receiptSql($direction, $source, $select . ',je.id AS entry_id,je.entry_date', $asOf, $currentRead);
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute([$supplierId, $parentId, $asOf, $asOf]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[] = ['source_type' => $source, ...$row];
        }
        if ($direction === 'sale') {
            $lock = $currentRead ? ' FOR UPDATE' : '';
            $legacy = $this->rows("SELECT pm.id AS member_id,pm.amount,UPPER(COALESCE(NULLIF(bt.currency,''),bs.currency)) AS currency,pm.bank_transaction_id AS source_id,bt.amount AS bank_amount,je.id AS entry_id,je.entry_date
                FROM payment_matches pm JOIN bank_transactions bt ON bt.id=pm.bank_transaction_id JOIN bank_statements bs ON bs.id=bt.statement_id AND bs.supplier_id=pm.supplier_id
                JOIN journal_entries je ON je.supplier_id=pm.supplier_id AND je.source_type='bank' AND je.source_id=pm.bank_transaction_id
                LEFT JOIN journal_entries rev ON rev.id=je.reversed_by AND rev.supplier_id=je.supplier_id
                WHERE pm.supplier_id=? AND pm.invoice_id=? AND je.posted_at IS NOT NULL AND je.entry_date<=? AND (je.reversed_by IS NULL OR rev.entry_date>?)
                AND NOT EXISTS (SELECT 1 FROM invoice_payments ip WHERE ip.supplier_id=pm.supplier_id AND ip.invoice_id=pm.invoice_id AND ip.bank_transaction_id=pm.bank_transaction_id{$lock}) ORDER BY pm.id,je.id", [$supplierId, $parentId, $asOf, $asOf], $currentRead);
            foreach ($legacy as $row) $out[] = ['source_type' => 'bank', 'representation' => 'payment_match', ...$row];
        }
        return $out;
    }

    private function entryLines(int $supplierId, int $entryId, bool $currentRead): array
    {
        return $this->rows('SELECT l.id,l.account_id,l.side,l.signed_amount,l.signed_amount_foreign,l.currency_code,l.line_text,a.account_type FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id AND a.supplier_id=l.supplier_id WHERE l.supplier_id=? AND l.entry_id=? ORDER BY l.line_no,l.id', [$supplierId, $entryId], $currentRead);
    }

    private function rows(string $sql, array $params, bool $currentRead): array
    {
        $stmt = $this->db->pdo()->prepare($sql . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function postedAdvanceReceived(int $supplierId, int $proformaId): float
    {
        $bank = $this->scalarFloat(
            $this->receiptSql('sale', 'bank', 'COALESCE(SUM(ip.amount), 0)'),
            [$supplierId, $proformaId],
        );
        $cashAmount = CashSettledAmountSql::sale('scd', 'si', 'scur');
        $cash = $this->scalarFloat(
            $this->receiptSql('sale', 'cash', "COALESCE(SUM((SELECT {$cashAmount}
                FROM cash_documents scd JOIN invoices si ON si.id = scd.invoice_id AND si.supplier_id = scd.supplier_id JOIN currencies scur ON scur.id = si.currency_id
               WHERE scd.id = cd.id AND scd.supplier_id = cd.supplier_id)), 0)"),
            [$supplierId, $proformaId],
        );
        return round($bank + $cash, 2);
    }

    /**
     * Korunová hodnota konkrétní bankovní alokace ve stejné měně jako záloha.
     * Čte se z živého zápisu na účtu zálohy (u karty ze zápisu vypořádání).
     * Stejný pohyb může platit několik dokladů, proto se řádek hledá podle
     * měny a nominálu alokace, nikoli jen podle účtu celého zápisu.
     *
     * Poskytnutá záloha může být uhrazená i z účtu v jiné měně (korunová platba eurové
     * zálohy, BankPostingService::foreignAdvanceLine). Řádek účtu zálohy pak nese stopu
     * v měně zálohy s uhrazenou částkou podle {@see \MyInvoice\Support\Sql\PurchaseSettledExpr::bankAmountSql()};
     * podle ní se alokace dohledá. `native_foreign` a `local_czk` drží tytéž úhrady tak,
     * jak je oceňuje {@see postedAdvancePaid()} (v měně zálohy, resp. v Kč z korunového účtu).
     *
     * @param 'sale'|'purchase' $side
     * @return array{foreign:float, czk:float, native_foreign?:float, local_czk?:float, other?:int}
     */
    public function tracedBankAdvance(int $supplierId, string $side, int $advanceId, string $currency, string $account): array
    {
        if ($side === 'purchase') {
            return $this->tracedPurchaseBankAdvance($supplierId, $advanceId, $currency, $account);
        }
        $isSale = $side === 'sale';
        $member = $isSale ? 'ip' : 'pm';
        $bankCurrency = "UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK'))";
        $source = $isSale ? "UPPER(ip.currency)" : $bankCurrency;
        $members = $this->receiptSql($side, 'bank',
            "{$member}.id, {$member}.amount, {$member}.supplier_id, je.id AS entry_id, je.source_id, je.posted_at, {$source} AS currency");
        $cardSettlement = Card\CardSettlementService::SOURCE_SETTLEMENT;
        $sql = "WITH members AS ({$members})
                SELECT m.id, m.amount, MIN(l.amount) AS czk, MAX(l.amount) AS max_czk
                  FROM members m
             LEFT JOIN journal_entries card ON card.supplier_id = m.supplier_id
                       AND card.source_type = '{$cardSettlement}' AND card.source_id = m.source_id
                       AND card.reversed_by IS NULL AND card.posted_at IS NOT NULL
                  JOIN journal_entry_lines l ON l.supplier_id = m.supplier_id
                       AND l.entry_id = COALESCE(card.id, m.entry_id)
                       AND l.side = ? AND l.currency_code = m.currency
                       AND l.amount_foreign = m.amount AND l.is_red_storno = 0
                  JOIN chart_of_accounts a ON a.supplier_id = m.supplier_id AND a.id = l.account_id AND a.account_code = ?
                 WHERE m.currency = ? AND m.posted_at IS NOT NULL
                 GROUP BY m.id, m.amount";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $advanceId, $isSale ? 'credit' : 'debit', $account, $currency]);
        $total = ['foreign' => 0.0, 'czk' => 0.0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['czk'] !== $row['max_czk']) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Zaúčtované alokace zálohy se stejnou cizoměnovou částkou mají různé korunové částky. Zúčtujte zálohu ručně.',
                );
            }
            $total['foreign'] += (float) $row['amount'];
            $total['czk'] += (float) $row['czk'];
        }
        return array_map(static fn (float $amount): float => round($amount, 2), $total);
    }

    /** @return array{foreign:float, czk:float, native_foreign:float, local_czk:float, other:int} */
    private function tracedPurchaseBankAdvance(int $supplierId, int $advanceId, string $currency, string $account): array
    {
        $members = $this->receiptSql('purchase', 'bank',
            "pm.id, pm.amount, pm.supplier_id, je.id AS entry_id, je.source_id, je.posted_at,
             UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK')) AS currency");
        $settled = \MyInvoice\Support\Sql\PurchaseSettledExpr::bankAmountSql('spm', 'sbt', 'sbs', 'adv', 'advc');
        $cardSettlement = Card\CardSettlementService::SOURCE_SETTLEMENT;
        $sql = "WITH members AS ({$members}),
                valued AS (
                    SELECT m.id, m.amount, m.supplier_id, m.entry_id, m.source_id, m.posted_at, m.currency,
                           ROUND({$settled}, 2) AS foreign_amount
                      FROM members m
                      JOIN payment_matches spm ON spm.id = m.id
                      JOIN bank_transactions sbt ON sbt.id = spm.bank_transaction_id
                      JOIN bank_statements sbs ON sbs.id = sbt.statement_id
                      JOIN purchase_invoices adv ON adv.id = spm.purchase_invoice_id AND adv.supplier_id = spm.supplier_id
                      JOIN currencies advc ON advc.id = adv.currency_id
                     WHERE m.posted_at IS NOT NULL
                )
                SELECT v.id, v.amount, v.currency, MIN(v.foreign_amount) AS foreign_amount, MIN(l.amount) AS czk, MAX(l.amount) AS max_czk
                  FROM valued v
             LEFT JOIN journal_entries card ON card.supplier_id = v.supplier_id
                       AND card.source_type = '{$cardSettlement}' AND card.source_id = v.source_id
                       AND card.reversed_by IS NULL AND card.posted_at IS NOT NULL
                  JOIN journal_entry_lines l ON l.supplier_id = v.supplier_id
                       AND l.entry_id = COALESCE(card.id, v.entry_id)
                       AND l.side = 'debit' AND l.currency_code = ?
                       AND l.amount_foreign = v.foreign_amount AND l.is_red_storno = 0
                       AND (v.currency = ? OR l.amount = v.amount OR v.currency <> 'CZK')
                  JOIN chart_of_accounts a ON a.supplier_id = v.supplier_id AND a.id = l.account_id AND a.account_code = ?
                 GROUP BY v.id, v.amount, v.currency";
        $stmt = $this->db->pdo()->prepare($sql);
        $currency = strtoupper($currency);
        $stmt->execute([$supplierId, $advanceId, $currency, $currency, $account]);
        $total = ['foreign' => 0.0, 'czk' => 0.0, 'native_foreign' => 0.0, 'local_czk' => 0.0];
        $other = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['czk'] !== $row['max_czk']) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Zaúčtované alokace zálohy se stejnou cizoměnovou částkou mají různé korunové částky. Zúčtujte zálohu ručně.',
                );
            }
            $total['foreign'] += (float) $row['foreign_amount'];
            $total['czk'] += (float) $row['czk'];
            if ($row['currency'] === $currency) {
                $total['native_foreign'] += (float) $row['amount'];
            } elseif ($row['currency'] === 'CZK') {
                $total['local_czk'] += (float) $row['amount'];
            } else {
                $other++;
            }
        }
        return [...array_map(static fn (float $amount): float => round($amount, 2), $total), 'other' => $other];
    }

    /**
     * Přijatá záloha převzatá z počátečních stavů: proforma navázaná na živý zaúčtovaný
     * otevírací zápis ({@see \MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments}),
     * uhrazená ještě v předchozím systému. Úhrada je evidovaná jen v `invoice_payments`
     * (ruční, označení zaplacení, převod), ne bankou ani pokladnou, a s datem PŘED datem
     * otevíracího zápisu. Zůstatek takové zálohy nese otevírací zápis na 324, ne bankovní
     * zápis MyÚčta. Pozdější ruční úhrada se nepočítá: po otevření knih musí úhradu
     * zálohy zaúčtovat banka nebo pokladna ({@see postedAdvanceReceived()}).
     *
     * Částka je v měně proformy, stejně jako u {@see postedAdvanceReceived()}.
     */
    public function openingAdvanceReceived(int $supplierId, int $proformaId): float
    {
        return round($this->scalarFloat(
            "SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip
               JOIN invoices p ON p.id = ip.invoice_id AND p.supplier_id = ip.supplier_id AND p.invoice_type = 'proforma'
              WHERE ip.supplier_id = ? AND ip.invoice_id = ? AND " . self::openingReceiptSql('ip', 'p'),
            [$supplierId, $proformaId],
        ), 2);
    }

    /**
     * Přijatá záloha, kterou může zúčtovat konečná faktura: úhrady zaúčtované bankou
     * nebo pokladnou ({@see postedAdvanceReceived()}) a úhrady převzaté z počátečních
     * stavů ({@see openingAdvanceReceived()}). V měně proformy.
     */
    public function advanceReceived(int $supplierId, int $proformaId): float
    {
        return round($this->postedAdvanceReceived($supplierId, $proformaId) + $this->openingAdvanceReceived($supplierId, $proformaId)
            + $this->takenOverSettlementReceived($supplierId, $proformaId), 2);
    }

    public function importedAdvanceReceivedCzk(int $supplierId, int $proformaId, string $accountCode): float
    {
        $accounts = 'fca.account_code = x.account_code OR fca.account_code LIKE x.account_pattern';
        $bank = self::proformaBankReceiptCzkSql($accounts);
        $cash = self::proformaCashReceiptCzkSql($accounts);
        $fallback = IssuedCzkAmounts::allocationSql('ipf', 'ip.amount', 'ROUND(ip.amount * ipf.exchange_rate, 2)');
        $stmt = $this->db->pdo()->prepare(
            "WITH params AS (SELECT :account AS account_code, :account_pattern AS account_pattern)
             SELECT COALESCE(SUM(COALESCE({$bank}, {$cash}, CASE WHEN " . self::openingReceiptSql('ip', 'ipf') . ' OR '
                . self::takenOverSettlementReceiptSql('ip') . " THEN {$fallback} END)), 0)
               FROM invoice_payments ip
               CROSS JOIN params x
               JOIN invoices ipf ON ipf.id = ip.invoice_id AND ipf.supplier_id = ip.supplier_id
              WHERE ip.supplier_id = :supplier AND ip.invoice_id = :invoice"
        );
        $stmt->execute(['account' => $accountCode, 'account_pattern' => $accountCode . '.%', 'supplier' => $supplierId, 'invoice' => $proformaId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    public static function proformaBankReceiptCzkSql(string $accounts, ?string $asOf = null): string
    {
        $bankWhere = "fe.supplier_id = ip.supplier_id AND fe.source_type = 'bank' AND fe.source_id = ip.bank_transaction_id";
        $bank = self::proformaReceiptCzkSql('FROM journal_entries fe', $bankWhere, $accounts, $asOf);
        $allocated = "({$bank} * ip.amount / NULLIF((SELECT SUM(fip.amount) FROM invoice_payments fip
                                                        WHERE fip.supplier_id = ip.supplier_id
                                                          AND fip.bank_transaction_id = ip.bank_transaction_id), 0))";
        $trace = self::proformaReceiptCzkSql('FROM journal_entries fe',
            $bankWhere . " AND fl.side = 'credit' AND fl.currency_code = ip.currency AND fl.signed_amount_foreign = ip.amount",
            $accounts, $asOf, 'CASE WHEN MIN(fl.signed_amount) = MAX(fl.signed_amount) THEN MIN(fl.signed_amount) END');
        return "CASE WHEN ipf.import_amount_to_pay_czk IS NOT NULL THEN COALESCE({$trace}, {$allocated}) ELSE {$allocated} END";
    }

    public static function proformaCashReceiptCzkSql(string $accounts, ?string $asOf = null): string
    {
        return self::proformaReceiptCzkSql("FROM cash_documents fcd
                JOIN journal_entries fe ON fe.supplier_id = fcd.supplier_id AND fe.source_type = 'cash' AND fe.source_id = fcd.id",
            'fcd.supplier_id = ip.supplier_id AND fcd.invoice_payment_id = ip.id', $accounts, $asOf);
    }

    private static function proformaReceiptCzkSql(string $from, string $where, string $accounts, ?string $asOf, string $amount = "SUM(CASE WHEN fl.side = 'credit' THEN fl.signed_amount ELSE 0 END)"): string
    {
        $live = $asOf === null ? 'fe.reversed_by IS NULL'
            : "fe.entry_date <= {$asOf} AND (fe.reversed_by IS NULL OR frev.entry_date > {$asOf})";
        return "(SELECT {$amount}
                {$from}
                JOIN journal_entry_lines fl ON fl.entry_id = fe.id AND fl.supplier_id = fe.supplier_id
                JOIN chart_of_accounts fca ON fca.id = fl.account_id
           LEFT JOIN journal_entries frev ON frev.id = fe.reversed_by
               WHERE {$where} AND fe.posted_at IS NOT NULL AND {$live} AND ({$accounts}))";
    }

    /**
     * Přijatá záloha zápočtem převzatým z jiného programu: evidovaná platba zálohy `settlement`
     * se zápočtem (`invoice_settlements`) navázaným na převzatý zápis, který zálohu přijal na
     * straně Dal zálohového účtu (Money S3 vede úhradu zálohy interním dokladem, např.
     * MD 325 / D 324). Zálohu na 324 nese převzatý deník stejně jako bankovní zápis, konečná
     * faktura ji proto smí zúčtovat. V měně proformy.
     */
    public function takenOverSettlementReceived(int $supplierId, int $proformaId): float
    {
        return round($this->scalarFloat(
            "SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip
               JOIN invoices p ON p.id = ip.invoice_id AND p.supplier_id = ip.supplier_id AND p.invoice_type = 'proforma'
              WHERE ip.supplier_id = ? AND ip.invoice_id = ? AND " . self::takenOverSettlementReceiptSql('ip'),
            [$supplierId, $proformaId],
        ), 2);
    }

    /**
     * SQL podmínka „platba `$payment` (alias `invoice_payments`) je zápočet převzatý z jiného
     * programu, jehož převzatý zápis přijal zálohu" ({@see takenOverSettlementReceived()}).
     * Účet zálohy: `$accountId` (SQL výraz, saldokonto) nebo syntetický účet 324; `$asOf` =
     * SQL výraz rozvahového dne, zápis po něm (nebo stornovaný k němu) se nepočítá.
     */
    public static function takenOverSettlementReceiptSql(string $payment, ?string $accountId = null, ?string $asOf = null): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $payment) !== 1 || ($accountId !== null && preg_match('/^[a-z_][a-z0-9_.]*$/', $accountId) !== 1)
            || ($asOf !== null && preg_match('/^[a-z_][a-z0-9_.]*$/', $asOf) !== 1)) {
            throw new \InvalidArgumentException('Neplatný alias.');
        }
        $account = $accountId !== null
            ? "(tsa.id = {$accountId} OR tsa.parent_id = {$accountId})"
            : "COALESCE(tsp.account_code, tsa.account_code) LIKE '324%'";
        $live = $asOf !== null
            ? "tse.entry_date <= {$asOf} AND (tse.reversed_by IS NULL OR tsrev.entry_date > {$asOf})"
            : 'tse.reversed_by IS NULL';
        return "{$payment}.source = 'settlement' AND EXISTS (
                    SELECT 1 FROM invoice_settlements tsr
                      JOIN journal_entries tse ON tse.id = tsr.journal_entry_id AND tse.supplier_id = tsr.supplier_id
                      JOIN journal_entry_lines tsl ON tsl.entry_id = tse.id AND tsl.supplier_id = tse.supplier_id
                      JOIN chart_of_accounts tsa ON tsa.id = tsl.account_id
                      LEFT JOIN chart_of_accounts tsp ON tsp.id = tsa.parent_id
                      LEFT JOIN journal_entries tsrev ON tsrev.id = tse.reversed_by
                     WHERE tsr.supplier_id = {$payment}.supplier_id AND tsr.doc_type = 'invoice' AND tsr.doc_id = {$payment}.invoice_id
                       AND tsr.invoice_payment_id = {$payment}.id AND tsr.status = 'confirmed'
                       AND tse.posted_at IS NOT NULL AND {$live}
                       AND tsl.side = 'credit' AND {$account}
                       AND " . TakenOverRecord::journalEntrySql('tse') . ')';
    }

    /**
     * SQL podmínka „úhrada `$payment` (alias `invoice_payments`) proformy `$proforma` je
     * převzatá z počátečních stavů" ({@see openingAdvanceReceived()}). `$asOf` = SQL výraz
     * rozvahového dne (saldokonto); otevírací zápis po něm se nepočítá.
     */
    public static function openingReceiptSql(string $payment, string $proforma, ?string $asOf = null): string
    {
        foreach ([$payment, $proforma] as $alias) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $alias) !== 1) {
                throw new \InvalidArgumentException('Neplatný alias.');
            }
        }
        return "{$payment}.bank_transaction_id IS NULL AND {$payment}.source IN ('manual', 'mark_paid', 'legacy')
                AND NOT EXISTS (SELECT 1 FROM cash_documents orc
                                 WHERE orc.supplier_id = {$payment}.supplier_id AND orc.invoice_payment_id = {$payment}.id)
                AND EXISTS (SELECT 1 FROM journal_entry_document_links orl
                              JOIN journal_entries ore ON ore.id = orl.entry_id AND ore.supplier_id = orl.supplier_id
                             WHERE orl.supplier_id = {$proforma}.supplier_id AND orl.doc_type = 'invoice' AND orl.doc_id = {$proforma}.id
                               AND ore.source_type = 'opening' AND ore.posted_at IS NOT NULL AND ore.reversed_by IS NULL
                               AND {$payment}.paid_on < ore.entry_date"
            . ($asOf !== null ? " AND ore.entry_date <= {$asOf}" : '') . ')';
    }

    /**
     * Zaúčtované úhrady poskytnuté zálohy v Kč po odečtení vratek od dodavatele. Pokladní
     * doklad se bere v Kč, jak je v deníku (`total_amount` je korunová částka i u valutové
     * pokladny). Vratka zaúčtovaná po `$refundsUntil` se nepočítá: k tomu dni byla záloha
     * zaplacená celá.
     */
    public function postedAdvancePaid(
        int $supplierId,
        array $advance,
        \Closure $rateResolver,
        ?string $czkAccount = null,
        ?string $refundsUntil = null,
    ): float {
        $advanceId = (int) $advance['id'];
        $advanceCurrency = strtoupper((string) ($advance['currency_code'] ?? 'CZK'));
        $txCurrency = "UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK'))";
        $signed = '(CASE WHEN bt.amount > 0 THEN -pm.amount ELSE pm.amount END)';
        $bankUntil = $refundsUntil === null ? '' : ' AND (bt.amount <= 0 OR je.entry_date <= ?)';
        $cashUntil = $refundsUntil === null ? '' : " AND (cd.doc_type = 'out' OR je.entry_date <= ?)";
        $until = $refundsUntil === null ? [] : [$refundsUntil];
        $bank = $this->receiptSql('purchase', 'bank', "{$txCurrency} AS currency, COALESCE(SUM({$signed}), 0) AS amount")
            . "{$bankUntil} GROUP BY {$txCurrency}";
        $bankParams = [$supplierId, $advanceId, ...$until];
        if ($czkAccount !== null) {
            $cardSource = Card\CardSettlementService::SOURCE_SETTLEMENT;
            $proof = "{$txCurrency} <> 'CZK' AND bt.amount = -pm.amount
                AND bt.original_currency = 'CZK' AND bt.original_amount <> 0 AND je.posted_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM payment_matches other
                    WHERE other.supplier_id = pm.supplier_id AND other.bank_transaction_id = bt.id AND other.id <> pm.id)
                AND EXISTS (SELECT 1 FROM journal_entry_lines l
                    JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
                   WHERE l.supplier_id = pm.supplier_id AND a.account_code = ? AND l.side = 'debit'
                     AND l.is_red_storno = 0 AND l.currency_code IS NULL AND l.amount = ABS(bt.original_amount)
                     AND l.entry_id = COALESCE((SELECT card.id FROM journal_entries card
                         WHERE card.supplier_id = pm.supplier_id AND card.source_type = '{$cardSource}' AND card.source_id = bt.id
                           AND card.reversed_by IS NULL AND card.posted_at IS NOT NULL), je.id))";
            $receipts = $this->receiptSql('purchase', 'bank',
                "{$txCurrency} AS currency, {$signed} AS amount, ABS(bt.original_amount) AS original_amount, ({$proof}) AS proven_czk") . $bankUntil;
            $bank = "SELECT CASE WHEN r.proven_czk THEN 'CZK' ELSE r.currency END AS currency,
                            SUM(CASE WHEN r.proven_czk THEN r.original_amount ELSE r.amount END) AS amount
                       FROM ({$receipts}) r GROUP BY CASE WHEN r.proven_czk THEN 'CZK' ELSE r.currency END";
            array_unshift($bankParams, $czkAccount);
        }
        $stmt = $this->db->pdo()->prepare(
            $bank . ' UNION ALL '
            . $this->receiptSql('purchase', 'cash', "'CZK', COALESCE(SUM(" . CashSettledAmountSql::purchaseSign('cd') . ' * cd.total_amount), 0)')
            . $cashUntil
        );
        $stmt->execute([...$bankParams, $supplierId, $advanceId, ...$until]);

        $czk = (float) (OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'purchase_invoice', $advanceId)['opening_amount'] ?? 0.0);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = (float) $row['amount'];
            if ((int) round($amount * 100) === 0) {
                continue;
            }
            $currency = (string) $row['currency'];
            if ($currency === 'CZK') {
                $czk += $amount;
            } elseif ($currency === $advanceCurrency) {
                $czk += round($amount * $rateResolver($advance), 2);
            } else {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Úhrada poskytnuté zálohy #' . $advanceId . ' je v měně ' . $currency . ', jiné než měna zálohy ('
                        . $advanceCurrency . ') i koruna — zúčtování zálohy nejde ocenit automaticky, zaúčtuj ho ručně.',
                );
            }
        }
        return round($czk, 2);
    }

    private function receiptSql(string $direction, string $source, string $select, ?string $asOf = null, bool $currentRead = false): string
    {
        if (!in_array($direction, ['sale', 'purchase'], true) || !in_array($source, ['bank', 'cash'], true)) throw new \InvalidArgumentException('Invalid advance receipt projection.');
        if ($source === 'cash') {
            $from = 'cash_documents cd';
            $alias = 'cd';
            $sourceId = 'cd.id';
            $documentId = $direction === 'sale' ? 'cd.invoice_id' : 'cd.purchase_invoice_id';
        } elseif ($direction === 'sale') {
            $from = 'invoice_payments ip';
            $alias = 'ip';
            $sourceId = 'ip.bank_transaction_id';
            $documentId = 'ip.invoice_id';
        } else {
            $from = 'payment_matches pm JOIN bank_transactions bt ON bt.id=pm.bank_transaction_id JOIN bank_statements bs ON bs.id=bt.statement_id';
            $alias = 'pm';
            $sourceId = 'pm.bank_transaction_id';
            $documentId = 'pm.purchase_invoice_id';
        }
        $reversal = $asOf === null ? '' : ' LEFT JOIN journal_entries rev ON rev.id=je.reversed_by AND rev.supplier_id=je.supplier_id';
        $live = $asOf === null ? 'je.reversed_by IS NULL' : 'je.posted_at IS NOT NULL AND je.entry_date<=? AND (je.reversed_by IS NULL OR rev.entry_date>?)';
        return "SELECT {$select} FROM {$from} JOIN journal_entries je ON je.supplier_id={$alias}.supplier_id AND je.source_type='{$source}' AND je.source_id={$sourceId}{$reversal} WHERE {$alias}.supplier_id=? AND {$documentId}=? AND {$live}"
            . ($currentRead ? ' FOR UPDATE' : '');
    }

    private function scalarFloat(string $sql, array $params): float
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (float) $stmt->fetchColumn();
    }
}
