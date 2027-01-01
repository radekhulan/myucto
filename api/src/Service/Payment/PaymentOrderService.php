<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payment;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientBankAccountRepository;
use MyInvoice\Repository\PaymentOrderRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\RefundPaymentRepository;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Export\ExportFilename;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Pdf\PaymentOrderPdfRenderer;
use MyInvoice\Support\PaymentMethods;

/**
 * Platební příkazy (payment orders) — hromadné generování příkazu k úhradě z
 * nezaplacených přijatých faktur.
 *
 * Tok: kandidáti (nezaplacené faktury + ověření účtu) → výběr + účet plátce + datum
 * → snapshot dávky (payment_orders + items) → export CSV / PDF / ABO(KPC) / SEPA.
 * Po vytvoření se faktury označí `payment_ordered_at` („Zařazeno k úhradě");
 * status se NEpřeklápí na paid (to dělá až párování výpisu), pokud uživatel výslovně
 * nezvolí `mark_paid`.
 *
 * ABO/KPC je tuzemský CZK platební styk → dávka má jednu měnu (= měna účtu plátce);
 * cizí měny (EUR…) lze exportovat do CSV/PDF, a je-li plátce i příjemce identifikován
 * přes IBAN, i do SEPA XML (`SepaPaymentOrderWriter`, ISO 20022 pain.001.001.03).
 */
final class PaymentOrderService
{
    public function archiveAfterBankCancellation(int $id, int $supplierId, int $userId): bool
    {
        return $this->orders->archiveAfterBankCancellation($id, $supplierId, $userId);
    }

    public function delete(int $id, int $supplierId): string
    {
        $refundIds = [];
        foreach ((array) ($this->orders->find($id, $supplierId)['items'] ?? []) as $item) {
            if (($item['invoice_id'] ?? null) !== null) {
                $refundIds[] = (int) $item['invoice_id'];
            }
        }
        $result = $this->orders->deleteUnsubmitted($id, $supplierId);
        if ($result === 'deleted' && $refundIds !== []) {
            $this->refunds->clearPaymentOrdered($refundIds, $supplierId);
        }
        return $result;
    }

    public function __construct(
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly PaymentOrderRepository $orders,
        private readonly VatRegistryAccountCheck $vatRegistry,
        private readonly AboPaymentOrderWriter $abo,
        private readonly PaymentOrderCsvWriter $csv,
        private readonly PaymentOrderPdfRenderer $pdf,
        private readonly SepaPaymentOrderWriter $sepa,
        private readonly IbanValidator $ibanValidator,
        private readonly Connection $db,
        private readonly RefundPaymentRepository $refunds,
        private readonly ClientBankAccountRepository $clientAccounts,
        private readonly CzechBankAccountValidator $czechAccounts,
        private readonly TaxPaymentCandidates $taxes,
        private readonly OtherPayablePaymentCandidates $otherPayables,
    ) {}

    /**
     * Kandidáti do příkazu + dostupné účty plátce. Volitelný filtr měny. Stránkovaně
     * (server-side pagination) — `$perPage`/`$offset` řídí LIMIT/OFFSET nad kandidáty,
     * `total` je COUNT přes STEJNÝ filtr (bez LIMIT).
     *
     * Defaultně jen faktury hrazené převodem — inkaso (SIPO) si dodavatel strhne sám a
     * příkaz by znamenal dvojí platbu. `$includeNonTransfer` filtr vypne (opt-out), aby
     * šla najít a opravit faktura s chybně nastavenou formou úhrady.
     *
     * @return array{payer_accounts: list<array<string,mixed>>, candidates: list<array<string,mixed>>, total: int}
     */
    public function candidates(int $supplierId, ?string $currency = null, int $perPage = 50, int $offset = 0, bool $includeNonTransfer = false): array
    {
        $payerAccounts = $this->orders->payerAccounts($supplierId);
        $rows = $this->invoices->listPaymentCandidates($supplierId, $currency, $perPage, $offset, $includeNonTransfer);
        $total = $this->invoices->countPaymentCandidates($supplierId, $currency, $includeNonTransfer);

        $candidates = [];
        foreach ($rows as $r) {
            $payee = [
                'account_number' => $r['payment_account_number'] ?? null,
                'bank_code'      => $r['payment_bank_code'] ?? null,
                'iban'           => $r['payment_iban'] ?? null,
                'bic'            => $r['payment_bic'] ?? null,
            ];
            $hasCz   = ($payee['account_number'] ?? '') !== '' && ($payee['bank_code'] ?? '') !== '';
            $hasIban = ($payee['iban'] ?? '') !== '';

            $candidates[] = [
                'id'                     => $r['id'],
                'vendor_id'              => $r['vendor_id'],
                'vendor_company_name'    => $r['vendor_company_name'],
                'vendor_dic'             => $r['vendor_dic'],
                'vendor_invoice_number'  => $r['vendor_invoice_number'],
                'varsymbol'              => $r['varsymbol'],
                'document_kind'          => $r['document_kind'],
                'issue_date'             => $r['issue_date'],
                'due_date'               => $r['due_date'],
                'currency'               => $r['currency'],
                'currency_symbol'        => $r['currency_symbol'],
                // Částka PO zaokrouhlení dokladu (issue #166) — zaokrouhlení se
                // vede mimo amount_to_pay, doplníme ho zde, ať UI i příkaz ukazují
                // a předepisují skutečnou úhradu.
                'amount_to_pay'          => round((float) $r['amount_to_pay'] + (float) ($r['rounding'] ?? 0), 2),
                'total_with_vat'         => $r['total_with_vat'],
                'account_number'         => $payee['account_number'],
                'bank_code'              => $payee['bank_code'],
                'iban'                   => $payee['iban'],
                'bic'                    => $payee['bic'],
                'variable_symbol'        => $this->variableSymbol($r),
                'constant_symbol'        => $r['payment_constant_symbol'] ?? null,
                'payment_account_source' => $r['payment_account_source'] ?? null,
                'payment_ordered_at'     => $r['payment_ordered_at'] ?? null,
                'payment_method'         => PaymentMethods::normalize($r['payment_method'] ?? null),
                'payment_method_source'  => PaymentMethods::normalizeSource($r['payment_method_source'] ?? null),
                'has_account'            => $hasCz || $hasIban,
                'has_pdf'                => (bool) ($r['has_pdf'] ?? false),
                // Otevírá náhled dokladu v drawer; null u nezaúčtovaných dokladů
                // a v daňové evidenci, kde deník neexistuje — tam se jde na detail.
                'journal_entry_id'       => $r['journal_entry_id'] ?? null,
                'abo_eligible'           => $hasCz && strtoupper((string) $r['currency']) === 'CZK',
                'sepa_eligible'          => $hasIban && $this->ibanValidator->isValid((string) $payee['iban']),
                'can_verify'             => $this->canVerify((string) ($r['vendor_dic'] ?? '')),
                'account_verified'       => $this->verify((string) ($r['vendor_dic'] ?? ''), $payee),
            ];
        }

        $result = ['payer_accounts' => $payerAccounts, 'candidates' => $candidates, 'total' => $total];
        $result['tax_candidates'] = $currency === null || strtoupper($currency) === 'CZK'
            ? $this->taxes->list($supplierId)
            : [];
        $result['other_candidates'] = $currency === null || strtoupper($currency) === 'CZK'
            ? $this->otherPayables->list($supplierId)
            : [];
        if (RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId)) {
            $result['refund_candidates'] = $currency === null || strtoupper($currency) === 'CZK'
                ? $this->refundCandidates($supplierId)
                : [];
        }

        return $result;
    }

    /**
     * Vystavené doklady k vyplacení (vratky odběratelům) do platebního příkazu.
     * Volající ručí za zapnutý `supplier.allow_refund_invoices`.
     *
     * @return list<array<string,mixed>>
     */
    public function refundCandidates(int $supplierId): array
    {
        $out = [];
        foreach ($this->refunds->listCandidates($supplierId) as $r) {
            $payee = $this->suggestedRefundAccounts((int) $r['client_id'], $supplierId)[0] ?? null;
            $out[] = $this->refundCandidateRow($r, $payee);
        }
        return $out;
    }

    /**
     * Účty klienta pro vratku, seřazené podle důvěryhodnosti: ručně zadaný, z registru
     * plátců DPH, naučený z výpisu. Jen aktivní.
     *
     * @return list<array{id:int, account_number:?string, bank_code:?string, iban:?string, bic:null,
     *                    source:string, account_verified:string}>
     */
    public function suggestedRefundAccounts(int $clientId, int $supplierId): array
    {
        $rows = array_values(array_filter(
            $this->clientAccounts->listForClient($clientId, $supplierId),
            static fn (array $a): bool => (bool) ($a['is_active'] ?? false),
        ));
        $rank = static fn (array $a): int => !empty($a['source_manual']) ? 0 : (!empty($a['source_vat_registry']) ? 1 : 2);
        usort($rows, static fn (array $a, array $b): int => [$rank($a), $a['id']] <=> [$rank($b), $b['id']]);

        $out = [];
        foreach ($rows as $a) {
            $payee = $this->czechPayee((string) ($a['account_number'] ?? ''), $a['bank_code'] ?? null, $a['iban'] ?? null);
            $out[] = [
                'id'               => (int) $a['id'],
                'account_number'   => $payee['account_number'],
                'bank_code'        => $payee['bank_code'],
                'iban'             => $payee['iban'],
                'bic'              => null,
                'source'           => match ($rank($a)) { 0 => 'manual', 1 => 'vat_registry', default => 'bank_statement' },
                'account_verified' => !empty($a['source_vat_registry']) ? 'verified' : 'na',
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed>      $r
     * @param array<string,mixed>|null $payee
     * @return array<string,mixed>
     */
    private function refundCandidateRow(array $r, ?array $payee): array
    {
        $hasCz = ($payee['account_number'] ?? '') !== '' && ($payee['bank_code'] ?? '') !== '';
        $hasIban = ($payee['iban'] ?? '') !== '';

        return [
            'id'                     => $r['id'],
            'invoice_type'           => $r['invoice_type'],
            'client_id'              => $r['client_id'],
            'client_company_name'    => $r['client_company_name'],
            'varsymbol'              => $r['varsymbol'],
            'issue_date'             => $r['issue_date'],
            'due_date'               => $r['due_date'],
            'currency'               => $r['currency'],
            'currency_symbol'        => $r['currency_symbol'],
            'amount_to_pay'          => RefundDocument::refundAmount($r),
            'total_with_vat'         => $r['total_with_vat'],
            'account_number'         => $payee['account_number'] ?? null,
            'bank_code'              => $payee['bank_code'] ?? null,
            'iban'                   => $payee['iban'] ?? null,
            'bic'                    => null,
            'variable_symbol'        => VariableSymbolNormalizer::forPayment((string) ($r['varsymbol'] ?? '')),
            'payment_account_source' => $payee['source'] ?? null,
            'payment_ordered_at'     => $r['payment_ordered_at'] ?? null,
            'payment_method'         => PaymentMethods::normalize($r['payment_method'] ?? null),
            'has_account'            => $hasCz || $hasIban,
            'abo_eligible'           => $hasCz,
            'account_verified'       => $payee['account_verified'] ?? 'na',
        ];
    }

    /**
     * Rozloží uložený účet na český tvar pro ABO. CZ IBAN převede na předčíslí-číslo/kód.
     *
     * @return array{account_number:?string, bank_code:?string, iban:?string}
     */
    private function czechPayee(string $account, ?string $bankCode, ?string $iban): array
    {
        $account = trim($account);
        $bankCode = trim((string) $bankCode);
        $iban = strtoupper((string) preg_replace('/\s+/', '', (string) $iban));
        $compact = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $account));
        if ($iban === '' && preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+$/', $compact) === 1) {
            $iban = $compact;
        }
        if (str_contains($account, '/')) {
            [$account, $inline] = array_pad(explode('/', $account, 2), 2, '');
            $account = trim($account);
            $bankCode = $bankCode !== '' ? $bankCode : trim($inline);
        }
        if ($iban !== '' && ($account === '' || $compact === $iban)) {
            $account = '';
            if (str_starts_with($iban, 'CZ') && strlen($iban) === 24) {
                $prefix = ltrim(substr($iban, 8, 6), '0');
                $account = ($prefix !== '' ? $prefix . '-' : '') . ltrim(substr($iban, 14, 10), '0');
                $bankCode = substr($iban, 4, 4);
            }
        }
        $account = (string) $this->czechAccount($account, $bankCode);

        return [
            'account_number' => $account !== '' ? $account : null,
            'bank_code'      => $bankCode !== '' ? $bankCode : null,
            'iban'           => $iban !== '' ? $iban : null,
        ];
    }

    /**
     * Český účet (kód banky = 4 číslice) v kanonickém tvaru `předčíslí-číslo` bez
     * vodicích nul. Účty naučené z GPC výpisu jsou uložené 16místně
     * (`0000002000145305`); ostatní hodnoty zůstávají, jak jsou.
     */
    private function czechAccount(?string $account, ?string $bankCode): ?string
    {
        if ($account === null || preg_match('/^\d{4}$/D', trim((string) $bankCode)) !== 1) {
            return $account;
        }
        return AccountNumberNormalizer::czechNational($account) ?? $account;
    }

    /**
     * Ručně zadaný účet příjemce vratky: český účet s kontrolou modulo 11, nebo CZ IBAN.
     *
     * @param array<string,mixed> $input
     * @return array{account_number:string, bank_code:string, iban:?string}
     * @throws \InvalidArgumentException
     */
    public function refundPayeeFromInput(array $input): array
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', (string) ($input['iban'] ?? '')));
        $payee = $this->czechPayee((string) ($input['account_number'] ?? ''), $input['bank_code'] ?? null, $iban !== '' ? $iban : null);
        if ($payee['iban'] !== null && !$this->ibanValidator->isValid($payee['iban'])) {
            throw new \InvalidArgumentException('IBAN není platný.');
        }
        if ($payee['account_number'] === null || $payee['bank_code'] === null) {
            throw new \InvalidArgumentException('Zadejte český účet příjemce (číslo a kód banky).');
        }
        $parsed = $this->czechAccounts->parse($payee['account_number'] . '/' . $payee['bank_code']);

        return ['account_number' => $parsed['account_number'], 'bank_code' => $parsed['bank_code'], 'iban' => $payee['iban']];
    }

    /**
     * Vytvoří (uloží) platební příkaz ze zvolených faktur.
     *
     * @param array{invoice_ids?:list<int>, other_items?:list<int|array{id:int, installment_id?:?int}>,
     *              payer_currency_id?:int, payment_date?:string,
     *              tax_payment_dates?:array<string,string>,
     *              constant_symbol?:?string, note?:?string, mark_paid?:bool} $input
     * Daň se platí k vlastnímu datu (`tax_payment_dates`, klíč `vat:ID` / `advance:ID`), bez něj
     * k datu příkazu, a když chybí i to, ke své splatnosti. Soubor pro banku nese jediné datum,
     * proto položky s jiným datem tvoří samostatný příkaz; `orders` je vrací všechny.
     *
     * @return array{order_id:int, view:array<string,mixed>, orders:list<array<string,mixed>>,
     *               skipped:list<array{id:int,reason:string}>, clamped_date:bool}
     *
     * @throws \InvalidArgumentException při neplatném vstupu / prázdné dávce
     */
    public function create(int $supplierId, array $input, ?int $userId): array
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($input['invoice_ids'] ?? []))));
        $refundIds = array_values(array_unique(array_map('intval', (array) ($input['refund_invoice_ids'] ?? []))));
        $taxVatIds = array_values(array_unique(array_map('intval', (array) ($input['tax_submission_ids'] ?? []))));
        $taxAdvanceIds = array_values(array_unique(array_map('intval', (array) ($input['tax_advance_ids'] ?? []))));
        // Ostatní závazky: ID závazku, nebo {id, installment_id} se splátkou, kterou
        // uživatel v seznamu viděl (OtherPayablePaymentCandidates::items).
        $otherItems = array_values(array_filter(
            (array) ($input['other_items'] ?? []),
            static fn (mixed $entry): bool => is_int($entry) || is_string($entry) || is_array($entry),
        ));
        if ($ids === [] && $refundIds === [] && $taxVatIds === [] && $taxAdvanceIds === [] && $otherItems === []) {
            throw new \InvalidArgumentException('Není vybrána žádná faktura.');
        }
        if (count($ids) + count($refundIds) + count($taxVatIds) + count($taxAdvanceIds) + count($otherItems) > 500) {
            throw new \InvalidArgumentException('Najednou lze zařadit maximálně 500 faktur.');
        }

        $payerCurrencyId = (int) ($input['payer_currency_id'] ?? 0);
        $payer = $payerCurrencyId > 0 ? $this->orders->payerAccount($payerCurrencyId, $supplierId) : null;
        if ($payer === null) {
            throw new \InvalidArgumentException('Vyberte platný účet plátce.');
        }
        $orderCurrency = strtoupper((string) $payer['code']);

        // Datum splatnosti: ABO nesmí mít datum v minulosti → ořízni na dnešek.
        $today = date('Y-m-d');
        $paymentDate = (string) ($input['payment_date'] ?? '');
        $paymentDate = $paymentDate !== '' ? date('Y-m-d', strtotime($paymentDate)) : $today;
        $clamped = false;
        if ($paymentDate < $today) {
            $paymentDate = $today;
            $clamped = true;
        }
        $taxDates = [];
        foreach ((array) ($input['tax_payment_dates'] ?? []) as $key => $value) {
            $parsed = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                throw new \InvalidArgumentException('Datum platby daně není platné.');
            }
            if ($value < $today) {
                $value = $today;
                $clamped = true;
            }
            $taxDates[(string) $key] = $value;
        }
        $taxFallbackDate = (string) ($input['payment_date'] ?? '') !== '' ? $paymentDate : null;

        $batchKs = $this->digitsOrNull((string) ($input['constant_symbol'] ?? ''));

        $items = [];
        $skipped = [];
        $validIds = [];
        $riskRows = [];
        $riskDecisions = [];
        $submittedDecisions = is_array($input['vat_risk_decisions'] ?? null) ? $input['vat_risk_decisions'] : [];
        $versions = (new \MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard($this->db))->versions($supplierId, $ids);
        $payerDic = $ids === [] ? null : $this->supplierDic($supplierId);
        foreach ($ids as $id) {
            $inv = $this->invoices->find($id, $supplierId);
            if ($inv === null) {
                $skipped[] = ['id' => $id, 'reason' => 'not_found'];
                continue;
            }
            if (!array_key_exists($id, $versions)) {
                $skipped[] = ['id' => $id, 'reason' => 'payment_not_released'];
                continue;
            }
            if (strtoupper((string) ($inv['currency'] ?? '')) !== $orderCurrency) {
                $skipped[] = ['id' => $id, 'reason' => 'currency_mismatch'];
                continue;
            }
            // Pojistka proti dvojí platbě: faktura hrazená jinak než převodem (inkaso/SIPO,
            // karta, dobírka, zápočet) se do příkazu NIKDY nedostane, ani když ji uživatel
            // vybere ve výpisu se zapnutým opt-outem (`include_non_transfer`) nebo když se
            // forma úhrady změnila mezi načtením seznamu a odesláním výběru.
            if (!PaymentMethods::isBankTransfer($inv['payment_method'] ?? null)) {
                $skipped[] = ['id' => $id, 'reason' => 'direct_debit'];
                continue;
            }
            $amount = (float) ($inv['amount_to_pay'] ?? 0);
            if ($amount <= 0) {
                $skipped[] = ['id' => $id, 'reason' => 'nothing_to_pay'];
                continue;
            }
            // Zaokrouhlení dokladu se vede mimo amount_to_pay → přičti ho, ať
            // se předepíše částka PO zaokrouhlení (issue #166).
            $amount = round($amount + (float) ($inv['rounding'] ?? 0), 2);
            $account = $inv['payment_account_number'] ?? null;
            $bank    = $inv['payment_bank_code'] ?? null;
            $iban    = $inv['payment_iban'] ?? null;
            $hasCz   = ($account ?? '') !== '' && ($bank ?? '') !== '';
            if (!$hasCz && ($iban ?? '') === '') {
                $skipped[] = ['id' => $id, 'reason' => 'no_account'];
                continue;
            }

            $check = $this->vatRegistry->checkInvoice($inv);
            $registryStatus = $check['account_verified'];
            $vs = $this->variableSymbol($inv);
            $message = (string) ($inv['vendor_invoice_number'] ?? '');
            if ($message === '') {
                $message = $vs;
            }

            $item = [
                'purchase_invoice_id' => $id,
                'flow_release_version' => $versions[$id],
                'payee_name'          => $inv['vendor_company_name'] ?? null,
                'payee_account_number' => $account,
                'payee_bank_code'     => $bank,
                'payee_iban'          => $iban,
                'payee_bic'           => $inv['payment_bic'] ?? null,
                'amount'              => $amount,
                'currency'            => $orderCurrency,
                'variable_symbol'     => $vs !== '' ? $vs : null,
                'constant_symbol'     => $batchKs ?? $this->digitsOrNull((string) ($inv['payment_constant_symbol'] ?? '')),
                'specific_symbol'     => null,
                'message'             => $message !== '' ? $message : null,
                'account_verified'    => $registryStatus,
            ];
            if (VatRegistryAccountCheck::requiresConfirmation($registryStatus)
                && VatRegistryAccountCheck::recipientLiable($this->db->pdo(), $supplierId, $inv)) {
                $split = VatSecurityPayment::prepare($inv, $check, $amount, $payerDic);
                $fingerprint = hash('sha256', json_encode([$item, $check['dic'], $split, $payerCurrencyId], JSON_THROW_ON_ERROR));
                $decision = $submittedDecisions[$id] ?? [];
                $choice = is_array($decision) ? ($decision['choice'] ?? null) : null;
                if (!is_array($decision) || ($decision['fingerprint'] ?? null) !== $fingerprint
                    || !in_array($choice, ['pay', 'split'], true) || ($choice === 'split' && $split === null)) {
                    $riskRows[] = [
                        'id' => $id,
                        'document_number' => (string) ($inv['vendor_invoice_number'] ?? $id),
                        'vendor' => $item['payee_name'],
                        'account' => $hasCz ? $this->czechAccount($account, $bank) . '/' . $bank : $iban,
                        'currency' => $orderCurrency,
                        'amount' => $amount,
                        'status' => $registryStatus,
                        'fingerprint' => $fingerprint,
                        'split' => $split === null ? null : [
                            'supplier_amount' => $split['supplier_amount'],
                            'tax_amount' => $split['tax_item']['amount'],
                            'tax_account' => $split['tax_item']['payee_account_number'] . '/' . $split['tax_item']['payee_bank_code'],
                            'tax_office' => $split['tax_item']['payee_name'],
                        ],
                    ];
                    continue;
                }
                $riskDecisions[] = ['id' => $id, 'status' => $registryStatus, 'choice' => $choice];
                $item['vat_risk_confirmed'] = true;
                if ($choice === 'split') {
                    if (!empty($input['mark_paid'])) {
                        throw new \InvalidArgumentException('Dělenou úhradu označí jako zaplacenou až kontrola obou skutečných plateb.');
                    }
                    $item['amount'] = $split['supplier_amount'];
                    $items[] = ['flow_release_version' => $versions[$id]] + $split['tax_item'];
                }
            }
            $items[] = $item;
            $validIds[] = $id;
        }

        if ($riskRows !== []) {
            throw new VatPaymentReviewRequired($riskRows);
        }

        $refundValidIds = [];
        if ($refundIds !== []) {
            [$refundItems, $refundValidIds, $refundSkipped] = $this->refundItems(
                $supplierId,
                $refundIds,
                $orderCurrency,
                (array) ($input['refund_accounts'] ?? []),
                $batchKs,
            );
            array_push($items, ...$refundItems);
            array_push($skipped, ...$refundSkipped);
        }

        if ($taxVatIds !== [] || $taxAdvanceIds !== []) {
            [$taxItems, $taxSkipped] = $this->taxes->items($supplierId, $taxVatIds, $taxAdvanceIds, $orderCurrency, $batchKs);
            foreach ($taxItems as $taxItem) {
                $key = $taxItem['tax_submission_id'] !== null
                    ? 'vat:' . $taxItem['tax_submission_id']
                    : 'advance:' . $taxItem['tax_advance_schedule_id'];
                $taxItem['payment_date'] = $taxDates[$key] ?? $taxFallbackDate ?? max($taxItem['due_date'] ?? $today, $today);
                $items[] = $taxItem;
            }
            array_push($skipped, ...$taxSkipped);
        }

        // Ostatní závazek dostane stav „v platebním příkazu" samotnou položkou příkazu;
        // mark_paid se na něj neuplatní, uhrazení zapisuje až párování bankovního pohybu.
        if ($otherItems !== []) {
            [$otherOrderItems, $otherSkipped] = $this->otherPayables->items($supplierId, $otherItems, $orderCurrency, $batchKs);
            array_push($items, ...$otherOrderItems);
            array_push($skipped, ...$otherSkipped);
        }

        if ($items === []) {
            throw new \InvalidArgumentException('Žádná z vybraných faktur není pro příkaz použitelná.');
        }

        $groups = [];
        foreach ($items as $it) {
            $groups[$it['payment_date'] ?? $paymentDate][] = $it;
        }
        ksort($groups);
        // Datum příkazu (faktury) má přednost před samostatnými příkazy daní.
        if (isset($groups[$paymentDate])) {
            $groups = [$paymentDate => $groups[$paymentDate]] + $groups;
        }
        $total = array_sum(array_map(static fn (array $it): float => (float) $it['amount'], $groups[$paymentDate] ?? []));

        $batchReview = false;
        if ($validIds !== [] && \MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard::managed($this->db, $supplierId)) {
            $settings = (new \MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository($this->db,
                new \MyInvoice\Repository\DimensionRepository($this->db)))->get($supplierId);
            $limit = $settings['batch_limit_czk'] ?? null;
            $batchReview = $limit !== null && ($orderCurrency !== 'CZK' || round($total, 2) >= (float) $limit);
            if ($batchReview && !$userId) throw new \InvalidArgumentException('Dávku s kontrolou musí připravit přihlášený uživatel.');
        }
        if (!empty($input['mark_paid']) && ($batchReview || array_filter(array_column($items, 'flow_release_version')))) {
            throw new \InvalidArgumentException('U kontrolované platby vypněte označení za zaplacené. Úhradu potvrďte až po zaplacení.');
        }
        $header = [
            'supplier_id'          => $supplierId,
            'currency'             => $orderCurrency,
            'payer_currency_id'    => $payerCurrencyId,
            'payer_account_number' => $payer['account_number'] ?? null,
            'payer_bank_code'      => $payer['bank_code'] ?? null,
            'payer_iban'           => $payer['iban'] ?? null,
            'payer_bic'            => $payer['bic'] ?? null,
            'payer_account_label'  => $payer['label'] ?? null,
            'note'                 => $this->nullableString($input['note'] ?? null),
            'created_by_user_id'   => $userId,
        ];
        $orderIds = $this->createOrders($header, $groups, $paymentDate, $batchReview, !empty($input['mark_paid']));

        // „Zařazeno k úhradě" + volitelný flip na zaplaceno.
        $this->invoices->markPaymentOrdered($validIds, $supplierId);
        if (!empty($input['mark_paid'])) {
            foreach ($validIds as $id) {
                $this->invoices->setStatus($id, 'paid', $supplierId, $paymentDate);
            }
        }
        // Vratka se jako vyplacená NEoznačuje ani s mark_paid: vyplaceno je až
        // spárováním odchozí platby z výpisu, nebo ručním označením na dokladu.
        $this->refunds->markPaymentOrdered($refundValidIds, $supplierId);

        $orders = array_map(fn (int $id): array => $this->view($id, $supplierId) ?? [], $orderIds);

        return [
            'order_id'     => $orderIds[0],
            'view'         => $orders[0],
            'orders'       => $orders,
            'skipped'      => $skipped,
            'clamped_date' => $clamped,
            'vat_risk_decisions' => $riskDecisions,
        ];
    }

    /**
     * Příkazy podle data platby vzniknou všechny, nebo žádný.
     *
     * @param array<string,mixed> $header
     * @param non-empty-array<string,list<array<string,mixed>>> $groups
     * @return non-empty-list<int>
     */
    private function createOrders(array $header, array $groups, string $paymentDate, bool $batchReview, bool $markPaid): array
    {
        $pdo = $this->db->pdo();
        $own = count($groups) > 1 && !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ids = [];
            foreach ($groups as $date => $items) {
                $main = $date === $paymentDate;
                $ids[] = $this->orders->create($header + [
                    'flow_batch_review' => $main && $batchReview,
                    'payment_date'      => $date,
                    'total_amount'      => array_sum(array_map(static fn (array $it): float => (float) $it['amount'], $items)),
                    // „Zaplaceno" patří fakturám; daň potvrdí až výpis a označený příkaz by nešel poslat do banky.
                    'mark_paid'         => $main && $markPaid,
                ], $items);
            }
            if ($own) {
                $pdo->commit();
            }
            return $ids;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Položky vratek odběratelům. Příjemce = klient dokladu, účet z `$accounts[id]`
     * (ruční volba), jinak nejdůvěryhodnější účet z karty klienta. VS = číslo dokladu,
     * aby se odchozí platba z výpisu spárovala sama.
     *
     * @param list<int>                        $ids
     * @param array<int|string,mixed>          $accounts
     * @return array{0:list<array<string,mixed>>, 1:list<int>, 2:list<array<string,mixed>>}
     */
    private function refundItems(int $supplierId, array $ids, string $orderCurrency, array $accounts, ?string $batchKs): array
    {
        $items = [];
        $valid = [];
        $skipped = [];
        $enabled = RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId);
        foreach ($ids as $id) {
            $skip = static function (string $reason) use (&$skipped, $id): void {
                $skipped[] = ['id' => $id, 'reason' => $reason, 'document' => 'invoice'];
            };
            if (!$enabled) {
                $skip('refund_disabled');
                continue;
            }
            $inv = $this->refunds->find($id, $supplierId);
            if ($inv === null) {
                $skip('not_found');
                continue;
            }
            if (!RefundDocument::isOpenRefund($inv)) {
                $skip('nothing_to_pay');
                continue;
            }
            if (strtoupper((string) $inv['currency']) !== 'CZK' || $orderCurrency !== 'CZK') {
                $skip('currency_mismatch');
                continue;
            }
            if (PaymentMethods::normalize($inv['payment_method'] ?? null) === 'cash') {
                $skip('cash');
                continue;
            }

            $manual = $accounts[$id] ?? $accounts[(string) $id] ?? null;
            if (is_array($manual)) {
                try {
                    $payee = $this->refundPayeeFromInput($manual) + ['account_verified' => 'na'];
                } catch (\InvalidArgumentException) {
                    $skip('invalid_account');
                    continue;
                }
            } else {
                $payee = $this->suggestedRefundAccounts((int) $inv['client_id'], $supplierId)[0] ?? null;
            }
            $hasCz = ($payee['account_number'] ?? '') !== '' && ($payee['bank_code'] ?? '') !== '';
            if ($payee === null || (!$hasCz && ($payee['iban'] ?? '') === '')) {
                $skip('no_account');
                continue;
            }

            $vs = VariableSymbolNormalizer::forPayment((string) ($inv['varsymbol'] ?? ''));
            $items[] = [
                'purchase_invoice_id'  => null,
                'invoice_id'           => $id,
                'payee_name'           => $inv['client_company_name'] ?? null,
                'payee_account_number' => $payee['account_number'] ?? null,
                'payee_bank_code'      => $payee['bank_code'] ?? null,
                'payee_iban'           => $payee['iban'] ?? null,
                'payee_bic'            => null,
                'amount'               => RefundDocument::refundAmount($inv),
                'currency'             => $orderCurrency,
                'variable_symbol'      => $vs !== '' ? $vs : null,
                'constant_symbol'      => $batchKs,
                'specific_symbol'      => null,
                'message'              => $this->nullableString($inv['varsymbol'] ?? null),
                'account_verified'     => (string) ($payee['account_verified'] ?? 'na'),
            ];
            $valid[] = $id;
        }

        return [$items, $valid, $skipped];
    }

    /**
     * Kanonický pohled na uloženou dávku (pro frontend i writery). NULL když neexistuje.
     *
     * @return array<string,mixed>|null
     */
    public function view(int $orderId, int $supplierId): ?array
    {
        $order = $this->orders->find($orderId, $supplierId);
        if ($order === null) {
            return null;
        }
        $supplier = $this->supplierInfo($supplierId);

        $items = [];
        foreach ((array) $order['items'] as $it) {
            $item = [
                'purchase_invoice_id' => $it['purchase_invoice_id'],
                'payee_name'          => $it['payee_name'],
                'account_number'      => $this->czechAccount($it['payee_account_number'], $it['payee_bank_code']),
                'bank_code'           => $it['payee_bank_code'],
                'iban'                => $it['payee_iban'],
                'bic'                 => $it['payee_bic'],
                'amount'              => $it['amount'],
                'currency'            => $it['currency'],
                'variable_symbol'     => $it['variable_symbol'],
                'constant_symbol'     => $it['constant_symbol'],
                'specific_symbol'     => $it['specific_symbol'],
                'message'             => $it['message'],
                'account_verified'    => $it['account_verified'],
                'vat_security_payment' => (bool) ($it['vat_security_payment'] ?? false),
            ];
            foreach (['invoice_id', 'tax_submission_id', 'tax_advance_schedule_id', 'other_item_id', 'other_item_installment_id'] as $target) {
                if (($it[$target] ?? null) !== null) {
                    $item[$target] = $it[$target];
                }
            }
            $items[] = $item;
        }

        return [
            'id'           => $order['id'],
            'currency'     => $order['currency'],
            'flow_batch_pending' => !PaymentOrderRepository::batchAllowed($order),
            'flow_batch_version' => !empty($order['flow_batch_review']) ? PaymentOrderRepository::batchVersion($order) : null,
            'flow_batch_creator' => (int) ($order['created_by_user_id'] ?? 0),
            'payment_date' => $order['payment_date'],
            'created_at'   => $order['created_at'],
            'note'         => $order['note'],
            'mark_paid'    => $order['mark_paid'],
            'total_amount' => $order['total_amount'],
            'item_count'   => $order['item_count'],
            'payer'        => [
                'account_number' => $this->czechAccount($order['payer_account_number'], $order['payer_bank_code']),
                'bank_code'      => $order['payer_bank_code'],
                'iban'           => $order['payer_iban'],
                'bic'            => $order['payer_bic'],
                'label'          => $order['payer_account_label'],
            ],
            'supplier'     => $supplier,
            'items'        => $items,
        ];
    }

    /**
     * Historie dávek (bez položek), stránkovaně.
     *
     * @return array{0: list<array<string,mixed>>, 1: int} [rows, total]
     */
    public function history(int $supplierId, int $perPage = 50, int $offset = 0): array
    {
        return [
            $this->orders->history($supplierId, $perPage, $offset),
            $this->orders->countHistory($supplierId),
        ];
    }

    /**
     * „Jen označit" — zařadí vybrané faktury k úhradě (payment_ordered_at) BEZ vytvoření
     * dávky/exportu. Volitelně rovnou paid. Vrací počet skutečně označených (vlastněných).
     *
     * Vratky odběratelům (`$refundInvoiceIds`) dostanou jen razítko „předáno k vyplacení",
     * `$markPaid` se na ně neuplatní.
     *
     * @param list<int> $invoiceIds
     * @param list<int> $refundInvoiceIds
     */
    public function markOrdered(int $supplierId, array $invoiceIds, bool $markPaid, array $refundInvoiceIds = []): int
    {
        $refundValid = [];
        if ($refundInvoiceIds !== [] && RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId)) {
            foreach (array_unique(array_map('intval', $refundInvoiceIds)) as $id) {
                $refund = $this->refunds->find($id, $supplierId);
                if ($refund !== null && RefundDocument::isOpenRefund($refund)
                    && PaymentMethods::normalize($refund['payment_method'] ?? null) !== 'cash') {
                    $refundValid[] = $id;
                }
            }
            $this->refunds->markPaymentOrdered($refundValid, $supplierId);
        }
        if ($invoiceIds === []) {
            return count($refundValid);
        }

        $valid = [];
        foreach (array_unique(array_map('intval', $invoiceIds)) as $id) {
            $invoice = $this->invoices->find($id, $supplierId);
            if ($invoice === null) {
                continue;
            }
            // Faktura hrazená jinak než převodem (inkaso, karta, zápočet…) se do příkazu
            // nezařazuje — a nesmí tedy dostat ani razítko „Zařazeno k úhradě". Bez téhle
            // pojistky by ji tam dostalo „Jen označit" ve chvíli, kdy má uživatel zapnuté
            // zobrazení nepřevodových faktur (opt-out u kandidátů).
            if (!PaymentMethods::isBankTransfer($invoice['payment_method'] ?? null)) {
                continue;
            }
            $valid[] = $id;
        }
        if ($valid === []) {
            return count($refundValid);
        }
        $this->invoices->markPaymentOrdered($valid, $supplierId);
        if ($markPaid) {
            foreach ($valid as $id) {
                $this->invoices->setStatus($id, 'paid', $supplierId);
            }
        }
        return count($valid) + count($refundValid);
    }

    /**
     * Vyrenderuje dávku do zvoleného formátu.
     *
     * @return array{filename:string, content_type:string, bytes:string}|null
     * @throws \RuntimeException při nepodporovaném formátu / nevhodných datech pro ABO / SEPA
     */
    public function download(int $orderId, int $supplierId, string $format): ?array
    {
        $view = $this->view($orderId, $supplierId);
        if ($view === null) {
            return null;
        }
        if ($view['flow_batch_pending']) {
            throw new \RuntimeException('Příkaz musí před exportem schválit druhá osoba v historii platebních příkazů.');
        }
        if (!(new \MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard($this->db))->orderAllowed($supplierId, $orderId)) {
            throw new \RuntimeException('Platba již není uvolněna pro původní údaje. Zkontrolujte doklady a sestavte nový příkaz.');
        }
        $datePart = ExportFilename::sanitize((string) $view['payment_date'], 'prikaz');
        return $this->render($view, $format, 'platebni-prikaz-' . $orderId . '-' . $datePart);
    }

    public function approveBatch(int $supplierId, int $id, int $userId, string $version): bool
    {
        return $this->orders->approveBatch($supplierId, $id, $userId, $version);
    }

    public function registryReviewStillValid(array $order): bool
    {
        foreach ($order['items'] as $item) {
            if ($item['purchase_invoice_id'] === null || !empty($item['vat_security_payment'])) {
                continue;
            }
            $invoice = $this->invoices->find((int) $item['purchase_invoice_id'], (int) $order['supplier_id']);
            if ($invoice === null) {
                return false;
            }
            $payee = ['account_number' => $item['payee_account_number'], 'bank_code' => $item['payee_bank_code'], 'iban' => $item['payee_iban']];
            $status = $this->verify((string) ($invoice['vendor_dic'] ?? ''), $payee);
            if ($status === 'na' && VatRegistryAccountCheck::requiresConfirmation($item['account_verified'])) {
                $status = $item['account_verified'];
            }
            if (VatRegistryAccountCheck::requiresConfirmation($status)
                && VatRegistryAccountCheck::recipientLiable($this->db->pdo(), (int) $order['supplier_id'], $invoice)
                && (empty($item['vat_risk_confirmed']) || $item['account_verified'] !== $status)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,mixed> $view
     * @return array{filename:string, content_type:string, bytes:string}
     * @throws \RuntimeException
     */
    private function render(array $view, string $format, string $base): array
    {
        // Writery odmítají nevhodná data InvalidArgumentException (LogicException);
        // ven jde jako RuntimeException, kterou akce vrací jako 422 s textem chyby.
        try {
            return $this->renderFormat($view, $format, $base);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string,mixed> $view
     * @return array{filename:string, content_type:string, bytes:string}
     */
    private function renderFormat(array $view, string $format, string $base): array
    {
        return match ($format) {
            'csv' => [
                'filename'     => $base . '.csv',
                'content_type' => 'text/csv; charset=utf-8',
                'bytes'        => $this->csv->build($view),
            ],
            'pdf', 'pdf_qr' => [
                'filename'     => $base . ($format === 'pdf_qr' ? '-qr.pdf' : '.pdf'),
                'content_type' => 'application/pdf',
                'bytes'        => $this->pdf->render($view + ['with_qr' => $format === 'pdf_qr']),
            ],
            'abo', 'kpc' => [
                'filename'     => $base . '.kpc',
                'content_type' => 'text/plain; charset=utf-8',
                'bytes'        => $this->abo->build($this->toAboInput($view)),
            ],
            'sepa' => [
                'filename'     => $base . '.xml',
                'content_type' => 'application/xml; charset=utf-8',
                'bytes'        => $this->sepa->build($this->toSepaInput($view)),
            ],
            default => throw new \RuntimeException('Nepodporovaný formát: ' . $format),
        };
    }

    /**
     * Mapuje kanonický pohled na vstup pro SepaPaymentOrderWriter (ISO 20022 pain.001.001.03).
     *
     * @param array<string,mixed> $view
     * @return array<string,mixed>
     */
    private function toSepaInput(array $view): array
    {
        // SEPA Credit Transfer je EUR-only scheme (skutečná SEPA clearing síť platí
        // jen pro EUR) — zrcadlí guard toAboInput() pro CZK. Bez tohoto by přímé
        // API volání (mimo FE gate na EUR účtu plátce) vygenerovalo XML s
        // Ccy="CZK" + SvcLvl/Cd=SEPA, které banka odmítne nebo zpracuje chybně.
        if (strtoupper((string) $view['currency']) !== 'EUR') {
            throw new \RuntimeException('SEPA export je možný jen pro EUR příkazy.');
        }
        $payer = (array) $view['payer'];
        $supplier = (array) $view['supplier'];

        $items = [];
        foreach ((array) $view['items'] as $it) {
            $items[] = [
                'payee_name'      => $it['payee_name'],
                'iban'            => $it['iban'],
                'bic'             => $it['bic'],
                'amount'          => $it['amount'],
                'variable_symbol' => $it['variable_symbol'],
                'message'         => $it['message'],
            ];
        }

        return [
            'order_id'       => $view['id'],
            'initiator_name' => $supplier['company_name'] ?? null,
            'payer_name'     => $supplier['company_name'] ?? null,
            'payer_iban'     => (string) ($payer['iban'] ?? ''),
            'payer_bic'      => $payer['bic'] ?? null,
            'payment_date'   => (string) $view['payment_date'],
            'currency'       => (string) $view['currency'],
            'items'          => $items,
        ];
    }

    /**
     * Mapuje kanonický pohled na vstup pro AboPaymentOrderWriter.
     *
     * @param array<string,mixed> $view
     * @return array<string,mixed>
     */
    private function toAboInput(array $view): array
    {
        if (strtoupper((string) $view['currency']) !== 'CZK') {
            throw new \RuntimeException('ABO/KPC export je možný jen pro CZK příkazy.');
        }
        $payer = (array) $view['payer'];
        $supplier = (array) $view['supplier'];

        $items = [];
        foreach ((array) $view['items'] as $it) {
            $items[] = [
                'account_number'  => $it['account_number'],
                'bank_code'       => $it['bank_code'],
                'amount'          => $it['amount'],
                'variable_symbol' => $it['variable_symbol'],
                'constant_symbol' => $it['constant_symbol'],
                'specific_symbol' => $it['specific_symbol'],
                'message'         => $it['message'],
                'vat_security_payment' => $it['vat_security_payment'] ?? false,
                // Dodavatelský příkaz smí jít i bez VS (dobropis, platba na
                // základě smlouvy) — writer je od té doby fail-closed, takže
                // se to musí povolit výslovně. Mzdové odvody tuhle výjimku
                // NEMAJÍ, tam je symbol povinný.
                'allow_missing_variable_symbol' => true,
            ];
        }

        return [
            'client_name'          => $supplier['company_name'] ?? '',
            'client_number'        => $supplier['abo_client_number'] ?? null,
            'file_number'          => str_pad((string) ((int) $view['id'] % 1000000), 6, '0', STR_PAD_LEFT),
            'payer_account_number' => (string) ($payer['account_number'] ?? ''),
            'payer_bank_code'      => (string) ($payer['bank_code'] ?? ''),
            'payment_date'         => (string) $view['payment_date'],
            'items'                => $items,
        ];
    }

    /**
     * On-demand kontrola účtu jedné faktury proti zveřejněným účtům plátce DPH (CRPDPH).
     * Vrací stav + seznam zveřejněných účtů (k ručnímu porovnání). NULL když faktura není.
     *
     * @return array{account_verified:string, found:bool, unreliable:?bool,
     *               accounts:list<string>, dic:?string}|null
     */
    public function verifyInvoiceAccount(int $supplierId, int $invoiceId): ?array
    {
        $inv = $this->invoices->find($invoiceId, $supplierId);
        if ($inv === null) {
            return null;
        }
        return $this->vatRegistry->check($inv['vendor_dic'] ?? null, VatRegistryAccountCheck::invoicePayee($inv));
    }

    private function canVerify(string $dic): bool
    {
        return VatRegistryAccountCheck::dicDigits($dic) !== null;
    }

    private function verify(string $vendorDic, array $payee): string
    {
        return $this->vatRegistry->check($vendorDic, $payee)['account_verified'];
    }

    /** VS pro platbu: payment_variable_symbol → vendor_invoice_number → varsymbol. */
    private function variableSymbol(array $inv): string
    {
        return VariableSymbolNormalizer::forPurchasePayment($inv);
    }

    private function supplierDic(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT dic FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return $this->nullableString($stmt->fetchColumn());
    }

    /** @return array{company_name:?string, abo_client_number:?string} */
    private function supplierInfo(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT company_name, abo_client_number FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return [
            'company_name'      => $row['company_name'] ?? null,
            'abo_client_number' => $row['abo_client_number'] ?? null,
        ];
    }

    private function digitsOrNull(string $s): ?string
    {
        $d = (string) preg_replace('/\D/', '', $s);
        return $d === '' ? null : $d;
    }

    private function nullableString(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);
        return $s === '' ? null : mb_substr($s, 0, 255);
    }
}
