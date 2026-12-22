<?php

declare(strict_types=1);

namespace MyInvoice\Service\Validation;

use MyInvoice\Service\Invoice\InvoiceItemKind;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Tax\Vat\EuAcquisitionTaxDate;
use MyInvoice\Support\PaymentMethods;
use MyInvoice\Support\PublicAuthorityFeeText;

/**
 * Validace přijaté faktury. Vrací mapu pole → list chyb (CZ texty z ErrorCatalog jsou pro
 * runtime API messages; tato validace vrací technické zprávy, které jdou přes ErrorCatalog
 * v Json::error).
 */
final class PurchaseInvoiceValidation
{
    public const ALLOWED_DOC_KINDS = ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'];
    public const ALLOWED_STATUSES  = ['draft', 'received', 'booked', 'paid', 'cancelled'];

    /** Klasifikační kódy v režimu samovyměření příjemcem: tuzemský § 92 (5 stavební
     *  práce, 5c odpad a šrot § 92c, 5d nemovitá věc § 92d, 5s19 a 5s20 elektřina a plyn
     *  obchodníkovi § 92ea), pořízení zboží z JČS (23), služba z EU/3. země (24, 24e),
     *  dovoz zboží ze 3. země (25). Autoritativní seznam pro evidenci DPH staví
     *  VatLedgerService z číselníku (`is_reverse_charge = 1`); tady jde jen o potlačení
     *  varování, takže stačí seed. */
    public const REVERSE_CHARGE_CODES = ['5', '5c', '5d', '5s19', '5s20', '23', '24', '24e', '25'];

    /**
     * Je doklad v režimu přenesení daňové povinnosti / samovyměření? Rozpozná se
     * příznakem `reverse_charge` nebo klasifikačním kódem hlavičky. U reverse charge
     * je dodavatel z pohledu české DPH neplátce ze své podstaty (nefakturuje českou
     * DPH), ale příjemce si daň samovyměří a smí ji odečíst (§ 72/73) — proto se u něj
     * nesmí hlásit „od neplátce nelze odpočíst".
     *
     * @param array<string,mixed> $invoice
     */
    public static function isReverseCharge(array $invoice): bool
    {
        if (!empty($invoice['reverse_charge'])) {
            return true;
        }
        return in_array((string) ($invoice['vat_classification_code'] ?? ''), self::REVERSE_CHARGE_CODES, true);
    }

    /**
     * Režim odpočtu, když ho volající neurčil. Od neplátce DPH nárok na odpočet není
     * (§ 72/1) — výjimkou je reverse charge, kde si příjemce daň samovyměří a odečte.
     * Neznámé plátcovství (null) se nehádá, zůstává plný nárok.
     *
     * @param array<string,mixed> $invoice
     */
    public static function defaultVatDeduction(?bool $vendorIsVatPayer, array $invoice): string
    {
        return $vendorIsVatPayer === false && !self::isReverseCharge($invoice) ? 'none' : 'full';
    }

    /**
     * @param array<int, float>|null $vatRates
     * @return array<string, string[]>
     */
    public static function invoice(array $data, ?array $vatRates = null): array
    {
        $err = [];

        if (empty($data['vendor_id']) || !is_numeric($data['vendor_id']) || (int) $data['vendor_id'] <= 0) {
            $err['vendor_id'][] = 'Dodavatel je povinný';
        }

        $vendorInvNum = trim((string) ($data['vendor_invoice_number'] ?? ''));
        if ($vendorInvNum === '') {
            $err['vendor_invoice_number'][] = 'Číslo dokladu od dodavatele je povinné';
        } elseif (strlen($vendorInvNum) > 50) {
            $err['vendor_invoice_number'][] = 'Číslo dokladu má max 50 znaků';
        } elseif (preg_match('/[\x00-\x1f\x7f]/', $vendorInvNum)) {
            // Bez kontrolních znaků (anti-injection / log poisoning)
            $err['vendor_invoice_number'][] = 'Číslo dokladu obsahuje neplatné znaky';
        }

        if (isset($data['document_kind'])) {
            $kind = (string) $data['document_kind'];
            if (!in_array($kind, self::ALLOWED_DOC_KINDS, true)) {
                $err['document_kind'][] = 'Neplatný typ dokladu';
            }
        }

        // Forma úhrady (migrace 1128) — whitelist; neznámá hodnota je chyba, ať uživatel
        // vidí, že se jeho volba neuložila. Repository navíc padá na 'bank_transfer'.
        if (array_key_exists('payment_method', $data) && $data['payment_method'] !== null && $data['payment_method'] !== '') {
            if (!PaymentMethods::isValidPurchase($data['payment_method'])) {
                $err['payment_method'][] = 'Neplatný způsob úhrady';
            }
        }

        if (isset($data['currency_id']) && (int) $data['currency_id'] <= 0) {
            $err['currency_id'][] = 'Neplatné currency_id';
        }

        $err += self::headerDates($data);

        // Manuální varsymbol — volitelný
        if (array_key_exists('varsymbol', $data) && $data['varsymbol'] !== null && $data['varsymbol'] !== '') {
            $vs = (string) $data['varsymbol'];
            if (strlen($vs) > 20) {
                $err['varsymbol'][] = 'Varsymbol má max 20 znaků';
            }
            if (preg_match('/[\x00-\x1f\x7f]/', $vs)) {
                $err['varsymbol'][] = 'Varsymbol obsahuje neplatné znaky';
            }
        }

        $payment = $data['payment'] ?? null;
        if ($payment !== null && !is_array($payment)) {
            $err['payment'][] = 'Neplatné platební údaje';
        } elseif (is_array($payment)) {
            foreach (['account_number' => 34, 'bank_code' => 10, 'iban' => 34, 'bic' => 11, 'variable_symbol' => 20] as $field => $limit) {
                $value = $payment[$field] ?? null;
                if ($value === null) {
                    continue;
                }
                if (!is_string($value) && !is_int($value)) {
                    $err["payment.{$field}"][] = 'Neplatný platební údaj';
                } elseif (mb_strlen(trim((string) $value)) > $limit) {
                    $err["payment.{$field}"][] = "Platební údaj může mít nejvýše {$limit} znaků";
                }
            }
        }

        // Multi-currency platba
        if (!empty($data['payment_currency_id']) && (int) $data['payment_currency_id'] <= 0) {
            $err['payment_currency_id'][] = 'Neplatné payment_currency_id';
        }
        if (isset($data['payment_exchange_rate']) && $data['payment_exchange_rate'] !== null && $data['payment_exchange_rate'] !== '') {
            $r = (float) $data['payment_exchange_rate'];
            if ($r <= 0 || $r > 100000) {
                $err['payment_exchange_rate'][] = 'Kurz platby je mimo rozumný rozsah';
            }
        }
        if (isset($data['exchange_rate']) && $data['exchange_rate'] !== null && $data['exchange_rate'] !== '') {
            $r = (float) $data['exchange_rate'];
            if ($r <= 0 || $r > 100000) {
                $err['exchange_rate'][] = 'Kurz faktury je mimo rozumný rozsah';
            }
        }

        $err = array_merge($err, self::items($data['items'] ?? [], $vatRates));

        $advance = (float) ($data['advance_paid_amount'] ?? 0);
        if ($advance < 0) {
            $err['advance_paid_amount'][] = 'Záloha nesmí být záporná';
        }

        // Notes — omezit velikost (anti-DoS na DB)
        foreach (['note_above_items', 'note_below_items'] as $f) {
            if (isset($data[$f]) && is_string($data[$f]) && strlen($data[$f]) > 65535) {
                $err[$f][] = 'Poznámka přesahuje 64 KB';
            }
        }

        return $err;
    }

    public static function items(mixed $items, ?array $vatRates): array
    {
        $err = [];
        if (!is_array($items)) {
            $err['items'][] = 'items musí být pole';
        } else {
            foreach (array_values($items) as $i => $item) {
                if (!is_array($item)) {
                    $err["items.{$i}"][] = 'Neplatná položka';
                    continue;
                }
                $itemErrors = InvoiceAmountPolicy::validateItem($item, $i, allowText: true);
                if (InvoiceItemKind::isText($item)) {
                    foreach (['quantity', 'unit_price_without_vat', 'duration_minutes'] as $field) {
                        if (isset($item[$field]) && (!is_numeric($item[$field]) || (float) $item[$field] !== 0.0)) {
                            $itemErrors["items.{$i}.{$field}"][] = 'U textového řádku vynechte množství, cenu a dobu trvání nebo zadejte nulu.';
                        }
                    }
                }
                if (!empty($itemErrors)) {
                    $err = array_merge($err, $itemErrors);
                }
                // VAT rate musí existovat v číselníku
                if ($vatRates !== null && !InvoiceItemKind::isText($item)) {
                    $rateId = (int) ($item['vat_rate_id'] ?? 0);
                    if ($rateId === 0 || !array_key_exists($rateId, $vatRates)) {
                        $err["items.{$i}.vat_rate_id"][] = 'Neznámá DPH sazba';
                    }
                }
            }
        }
        return $err;
    }

    /** @return array<string, string[]> */
    public static function headerDates(array $data): array
    {
        $err = [];
        foreach ([
            'issue_date' => ['Datum vystavení je povinné', 'Neplatné datum vystavení'],
            'due_date' => ['Datum splatnosti je povinné', 'Neplatné datum splatnosti'],
        ] as $field => [$required, $invalid]) {
            $date = $data[$field] ?? null;
            if ($date === null || $date === '') {
                $err[$field][] = $required;
            } elseif (!IsoDate::isValidOptional($date)) {
                $err[$field][] = $invalid;
            }
        }

        foreach ([
            'tax_date' => 'Neplatné DUZP',
            'received_at' => 'Neplatné datum přijetí',
            'delivery_date' => 'Neplatné datum dodání',
            'exchange_rate_date' => 'Neplatné datum kurzu',
        ] as $field => $message) {
            if (!IsoDate::isValidOptional($data[$field] ?? null)) {
                $err[$field][] = $message;
            }
        }
        return $err;
    }

    /**
     * Non-blocking varování k uložené faktuře (vyhodnocuje se PO recompute, nad
     * skutečně uloženými sumami). UI je zobrazí jako upozornění — neblokují uložení.
     *
     * @param array<string,mixed> $invoice Záznam z PurchaseInvoiceRepository::find().
     * @return list<string>
     */
    public static function warnings(array $invoice): array
    {
        $warn = [];

        // Dobropis (opravný daňový doklad) má dle metodiky záporné částky. Kladný
        // součet typicky znamená dvojí negaci (záporné množství I cena zároveň) →
        // base = qty × price vyjde kladně a ve výkazech DPH/KH by se plnění přičetlo
        // místo odečtení (DPHDP3 ř. 40, KH B.2). Záporné znaménko stačí na jedné
        // straně: −1 ks × 1000, nebo 1 ks × −1000. Viz issue #35.
        if ((string) ($invoice['document_kind'] ?? 'invoice') === 'credit_note') {
            $totalBase = (float) ($invoice['total_without_vat'] ?? 0);
            if ($totalBase > 0.005) {
                $warn[] = 'credit_note_positive_total';
            }
        }

        // Poplatek orgánu veřejné moci v nulové sazbě — plnění mimo předmět daně
        // (§ 5 odst. 4 ZDPH). Doklad zůstane bez klasifikace a nevstoupí do přiznání
        // ani KH; u zahraničního soudu/úřadu se ZÁMĚRNĚ nesamovyměřuje (§ 9 odst. 1
        // se na orgán veřejné moci nevztahuje). Upozornění to říká nahlas, ať uživatel
        // pozná, že prázdná klasifikace je záměr, a mohl ji přepsat, když jde přece
        // o běžnou službu. Viz issue #30.
        foreach ((array) ($invoice['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if ((float) ($item['vat_rate_snapshot'] ?? 0) > 0.0) {
                continue;
            }
            if (PublicAuthorityFeeText::indicatesPublicAuthorityFee((string) ($item['description'] ?? ''))) {
                $warn[] = 'public_authority_fee_out_of_scope';
                break;
            }
        }

        // Doklad, který nese daň (nebo je v režimu samovyměření), ale nemá klasifikaci,
        // ve výkazech TIŠE ZMIZÍ — VatClassificationMapper řádek bez kódu přeskočí.
        // Stává se to u sazby, kterou český číselník nezná (cizí 19 %), a u dokladu
        // se zahraničním dodavatelem, jehož zemi se nepodařilo určit. Osvobozené
        // tuzemské plnění a plnění mimo předmět daně sem nepatří — u nich je prázdná
        // klasifikace správný výsledek, proto se ptáme jen na nenulovou sazbu nebo RC.
        if (self::hasUnclassifiedTaxableLine($invoice)) {
            $warn[] = 'missing_vat_classification';
        }

        // § 25 ZDPH u pořízení zboží z JČS (audit VAT klasifikací 2026-08, nález M-7).
        // Zákonné DUZP je 15. den měsíce následujícího po měsíci pořízení (dřív den
        // vystavení dokladu), takže se počítá z DATA DODÁNÍ. Bez něj se nic nedomýšlí:
        // z data vystavení měsíc pořízení určit nelze a tichý odhad by přesunul daň
        // do jiného období — i s kurzem ČNB (§ 4 odst. 8). Proto jen varování.
        if (EuAcquisitionTaxDate::appliesTo($invoice)) {
            $delivery = trim((string) ($invoice['delivery_date'] ?? ''));
            $issue = trim((string) ($invoice['issue_date'] ?? ''));
            if ($delivery === '') {
                $warn[] = 'eu_acquisition_delivery_date_missing';
            } else {
                $expected = EuAcquisitionTaxDate::for($delivery, $issue);
                $taxDate = trim((string) ($invoice['tax_date'] ?? ''));
                if ($expected !== null && $taxDate !== '' && $taxDate !== $expected) {
                    $warn[] = 'eu_acquisition_tax_date_mismatch';
                }
            }
        }

        return $warn;
    }

    /**
     * Nese doklad řádek s daní (nebo v režimu samovyměření) bez klasifikačního kódu?
     * Kód se hledá na řádku i na hlavičce — výkazy čtou COALESCE(položka, hlavička).
     *
     * @param array<string,mixed> $invoice
     */
    private static function hasUnclassifiedTaxableLine(array $invoice): bool
    {
        $headerCode = trim((string) ($invoice['vat_classification_code'] ?? ''));
        if ($headerCode !== '') {
            return false;
        }
        $isRc = !empty($invoice['reverse_charge']);
        foreach ((array) ($invoice['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (trim((string) ($item['vat_classification_code'] ?? '')) !== '') {
                continue;
            }
            if ($isRc || (float) ($item['vat_rate_snapshot'] ?? 0) > 0.0) {
                return true;
            }
        }
        return false;
    }
}
