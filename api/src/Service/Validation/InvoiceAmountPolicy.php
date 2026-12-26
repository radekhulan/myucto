<?php

declare(strict_types=1);

namespace MyInvoice\Service\Validation;

use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\InvoiceMath;
use MyInvoice\Service\Invoice\InvoiceRounding;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Invoice\TimeBilling;

final class InvoiceAmountPolicy
{
    public const MANUAL_PRICE_MISSING_MESSAGE = 'Některé řádky čekají na zadání ceny. Doplňte je, než fakturu vystavíte.';
    public const NON_POSITIVE_DRAFT_MESSAGE = 'Pro tento doklad musí být částka k úhradě kladná. Pro opravu původní faktury použijte dobropis.';
    public const NON_POSITIVE_MARK_PAID_MESSAGE = 'Fakturu s částkou k úhradě 0 nebo méně nelze označit jako zaplacenou.';
    public const NON_POSITIVE_REMINDER_MESSAGE = 'Upomínat lze jen faktury s kladnou částkou k úhradě.';

    public const ITEM_QUANTITY_ZERO_MESSAGE = 'Množství nesmí být 0.';
    public const ITEM_TEXT_QUANTITY_ZERO_MESSAGE = 'Řádek bez množství použijte jako textový řádek.';
    public const ITEM_BOTH_NEGATIVE_MESSAGE = 'Záporné množství i záporná cena zároveň nejsou povolené.';

    /** Pod tuto hodnotu považuj qty za 0 (InvoiceMath::round2 stejně zaokrouhlí na 2 desetinná místa). */
    private const QTY_EPSILON = 1e-9;

    public static function requiresPositiveDraftAmountToPay(string $invoiceType, mixed $parentInvoiceId = null): bool
    {
        if (!in_array($invoiceType, ['invoice', 'proforma'], true)) {
            return false;
        }

        // Finální daňový doklad k zaplacené proformě je vedený jako `invoice`
        // s parent_invoice_id a typicky amount_to_pay = 0 po odečtu zálohy.
        if ($invoiceType === 'invoice' && (int) $parentInvoiceId > 0) {
            return false;
        }

        return true;
    }

    /**
     * Záloha, kterou konečná faktura vyúčtovává: vazba dokladu (`parent_invoice_id`), nebo
     * u faktury čerpající víc záloh záloha vyznačená na odpočtovém řádku
     * ({@see \MyInvoice\Support\Sql\AdvanceDrawSql}). Faktura krytá zálohami se posuzuje stejně
     * bez ohledu na to, kolik záloh čerpá.
     */
    public static function advanceLinkId(array $invoice): ?int
    {
        $parent = (int) ($invoice['parent_invoice_id'] ?? 0);
        if ($parent > 0) {
            return $parent;
        }
        foreach ((array) ($invoice['items'] ?? []) as $item) {
            if (is_array($item) && (int) ($item['advance_invoice_id'] ?? 0) > 0) {
                return (int) $item['advance_invoice_id'];
            }
        }
        return null;
    }

    public const ZERO_CONFIRMATION_MESSAGE = 'Potvrďte prosím nulovou částku faktury (confirm_zero_invoice = true).';

    public static function requiresPositiveAmountToPay(string $invoiceType): bool
    {
        return in_array($invoiceType, ['invoice', 'proforma'], true);
    }

    /**
     * @param array<int, float> $vatRates
     * @param bool    $allowRefundInvoice `supplier.allow_refund_invoices`: faktura s aspoň
     *                jedním kladným řádkem smí skončit zápornou částkou (doklad k vyplacení)
     * @param ?string $currency kód měny dokladu; bez něj se k vyplacení nezaokrouhluje
     * @param bool    $allowZeroInvoice faktura smí mít po
     *                zaokrouhlení nulovou částku k úhradě, nejde-li jen o záporné řádky
     */
    public static function validatePositiveAmountToPay(
        array $data,
        array $vatRates,
        bool $allowRefundInvoice = false,
        ?string $currency = null,
        bool $allowZeroInvoice = false,
    ): ?string {
        $type = (string) ($data['invoice_type'] ?? 'invoice');
        if (!self::requiresPositiveDraftAmountToPay($type, self::advanceLinkId($data))) {
            return null;
        }

        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return null;
        }

        // Malformed items přispějí 0 — per-item errors se reportují jinde (validateItem).
        // Nevracíme null, aby kontrola pozitivity nebyla závislá na pořadí validátorů
        // a uživatel viděl všechny chyby naráz.
        $mathItems = [];
        foreach ($items as $item) {
            // Řádek „cenu zadá člověk" zatím bez ceny do součtu nepatří, ostatní řádky ano. Hlídá ho
            // vystavení: příznak nese jen koncept (replaceItems ho jinde neuloží, force-edit vystavené
            // ho zahodí) a každá cesta, která vystavuje existující koncept, volá hasMissingManualPrice():
            // IssueInvoiceAction (UI, API v1, MCP `issue_invoice`), AutoIssueAndSendService (schválení
            // výkazu) a už žádost o schválení (RequestApprovalAction). Pravidelná faktura, účtenka a
            // storno vystavují vlastní nově založený doklad bez příznaku; kopie, dobropis a konečná
            // faktura ze zálohy ho nepřenáší.
            if (is_array($item) && self::isMissingManualPrice($item)) {
                continue;
            }
            if (
                !is_array($item)
                || InvoiceItemKind::isText($item)
                || !isset($item['quantity'], $item['unit_price_without_vat'], $item['vat_rate_id'])
                || !is_numeric($item['quantity'])
                || !is_numeric($item['unit_price_without_vat'])
                || !is_numeric($item['vat_rate_id'])
            ) {
                continue;
            }

            try {
                $durationMinutes = TimeBilling::durationMinutes($item);
            } catch (\InvalidArgumentException) {
                $durationMinutes = null;
            }

            $vatRateId = (int) $item['vat_rate_id'];
            $mathItems[] = [
                'quantity' => (float) $item['quantity'],
                'duration_minutes' => $durationMinutes,
                'unit_price_without_vat' => (float) $item['unit_price_without_vat'],
                'vat_rate_snapshot' => $vatRates[$vatRateId] ?? 0.0,
            ];
        }

        if ($mathItems === []) {
            return null;
        }

        $computed = InvoiceMath::compute($mathItems, !empty($data['reverse_charge']));
        // Sleva na úrovni dokladu (0–100 %) sníží celkovou částku — kontrola pozitivity
        // musí počítat s částkou PO slevě (sleva se materializuje až v repo při uložení).
        $discount = max(0.0, min(100.0, (float) ($data['discount_percent'] ?? 0)));
        $withVat = round((float) $computed['totals']['with_vat'] * (1 - $discount / 100.0), 2);
        $advance = round((float) ($data['advance_paid_amount'] ?? 0), 2);
        $amountToPay = round($withVat - $advance, 2);

        if ($amountToPay > 0) {
            return null;
        }
        if (($allowRefundInvoice || $allowZeroInvoice) && $type === 'invoice' && self::hasNonNegativeItem($items)) {
            $mode = (string) ($data['rounding_mode'] ?? 'auto');
            if ($currency !== null && in_array($mode, InvoiceRounding::MODES, true)) {
                $amountToPay = round($amountToPay + InvoiceRounding::adjustment(
                    $amountToPay,
                    $mode,
                    $currency,
                    (string) ($data['payment_method'] ?? ''),
                    $type,
                ), 2);
            }
            if ($allowRefundInvoice && $amountToPay < 0 && self::hasPositiveItem($items)) {
                return null;
            }
            if ($allowZeroInvoice && $advance === 0.0 && $amountToPay === 0.0) {
                return null;
            }
        }

        return self::NON_POSITIVE_DRAFT_MESSAGE;
    }

    /**
     * Řádek „cenu zadá člověk" (faktura z příjemky), kterému ještě chybí cena: součet může být
     * kladný díky ostatním řádkům, plnění za 0 Kč by ale odešlo odběrateli.
     *
     * @param array<int, mixed> $items
     */
    public static function hasMissingManualPrice(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item) && self::isMissingManualPrice($item)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $item */
    private static function isMissingManualPrice(array $item): bool
    {
        return !empty($item['manual_price']) && (float) ($item['unit_price_without_vat'] ?? 0) === 0.0;
    }

    /**
     * Aspoň jeden řádek s kladnou částkou (množství × cena). Rozlišuje vyúčtování,
     * ve kterém odpočty převážily plnění, od dokladu bez plnění, který patří na dobropis.
     *
     * @param array<mixed> $items
     */
    public static function hasPositiveItem(array $items): bool
    {
        return self::maxItemAmount($items) > 0;
    }

    /**
     * Aspoň jeden řádek, který není záporný (stačí i zboží za 0 Kč). Doklad jen ze záporných
     * řádků, který se na nulu teprve zaokrouhlí, patří na dobropis.
     *
     * @param array<mixed> $items
     */
    private static function hasNonNegativeItem(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item) && InvoiceItemKind::of($item) === InvoiceItemKind::STANDARD
                && is_numeric($item['quantity'] ?? null) && (float) $item['quantity'] > 0
                && is_numeric($item['unit_price_without_vat'] ?? null) && (float) $item['unit_price_without_vat'] >= 0) {
                return true;
            }
        }
        return false;
    }

    /** @param array<mixed> $items */
    private static function maxItemAmount(array $items): float
    {
        $max = -INF;
        foreach ($items as $item) {
            if (!is_array($item) || InvoiceItemKind::isText($item)
                || !is_numeric($item['quantity'] ?? null) || !is_numeric($item['unit_price_without_vat'] ?? null)) {
                continue;
            }
            $max = max($max, round((float) $item['quantity'] * (float) $item['unit_price_without_vat'], 2));
        }
        return $max;
    }

    /**
     * Uložená faktura k vyplacení, kterou smí vystavit dodavatel se zapnutým
     * `allow_refund_invoices` (volající to ověří sám): typ `invoice`, záporná částka
     * k úhradě po zaokrouhlení a aspoň jeden kladný řádek. Proforma nikdy.
     */
    public static function isAllowedRefundInvoice(array $invoice): bool
    {
        return (string) ($invoice['invoice_type'] ?? 'invoice') === 'invoice'
            && round((float) ($invoice['amount_to_pay'] ?? 0), 2) < 0
            && self::hasPositiveItem((array) ($invoice['items'] ?? []));
    }

    /**
     * Fakturu krytou zálohou řeší {@see shouldAutoMarkPaidOnIssue()}.
     */
    public static function isZeroInvoice(array $invoice): bool
    {
        return (string) ($invoice['invoice_type'] ?? 'invoice') === 'invoice'
            && self::advanceLinkId($invoice) === null
            && isset($invoice['amount_to_pay'])
            && (float) ($invoice['advance_paid_amount'] ?? 0) === 0.0
            && !self::hasMissingManualPrice((array) ($invoice['items'] ?? []))
            && round((float) ($invoice['amount_to_pay'] ?? 0), 2) === 0.0
            && self::hasNonNegativeItem((array) ($invoice['items'] ?? []));
    }

    /**
     * Strict — vrátí true jen pro doklady s amount_to_pay > 0.
     * Vhodné pro reminder gating (na finální doklad k záloze upomínat nedává smysl).
     */
    public static function hasPositiveAmountToPay(array $invoice): bool
    {
        $type = (string) ($invoice['invoice_type'] ?? 'invoice');
        if (!self::requiresPositiveAmountToPay($type)) {
            return true;
        }

        return (float) ($invoice['amount_to_pay'] ?? 0) > 0;
    }

    /**
     * Vhodné pro mark-paid / bank-match flow:
     * finální daňový doklad k zaplacené proformě má amount_to_pay = 0 by design,
     * ale označit jako zaplacený (manuálně nebo přes bank match) je legitimní bookkeeping.
     */
    public static function canBeMarkedPaid(array $invoice): bool
    {
        $type = (string) ($invoice['invoice_type'] ?? 'invoice');
        if ($type === 'invoice' && self::advanceLinkId($invoice) !== null) {
            return true;
        }
        // Doklad k vyplacení se „zaplatí" vrácením peněz zákazníkovi (InvoicePaymentService::markRefunded).
        return self::hasPositiveAmountToPay($invoice) || RefundDocument::isRefundDocument($invoice);
    }

    /**
     * Má se doklad při vystavení (draft → issued) rovnou označit jako zaplacený?
     * Platí pro finální daňový doklad k zaplacené proformě plně pokrytý zálohou
     * (amount_to_pay <= 0): inkaso (kasová metoda — cash-flow, limit paušální daně)
     * se totiž promítá přes daňový doklad, ne přes proformu, a doklad by jinak zbytečně
     * visel jako nezaplacený/po splatnosti. Dobropisy (type=credit_note, rovněž nekladný
     * amount_to_pay) sem NEpatří — automaticky „zaplacené" být nesmí (vrácení peněz).
     * Totéž platí pro fakturu k vyplacení bez parent_invoice_id, i když čerpá zálohy
     * odpočtovými řádky (vyúčtování s přeplatkem záloh čerpaných celých, přeplatek zůstává
     * na její pohledávce k vrácení, {@see \MyInvoice\Service\Invoice\AdvanceOverpaymentPolicy});
     * s vazbou na proformu (přeplatek zůstává na záloze) se označí jako dosud.
     */
    public static function shouldAutoMarkPaidOnIssue(array $invoice): bool
    {
        // 'tax_document' = daňový doklad k přijaté platbě — z podstaty dokumentuje
        // už přijatou úplatu (advance_paid_amount = brutto platby → amount_to_pay = 0),
        // takže se při vystavení označí jako zaplacený stejně jako finál krytý zálohou.
        return in_array((string) ($invoice['invoice_type'] ?? ''), ['invoice', 'tax_document'], true)
            && self::advanceLinkId($invoice) !== null
            && (float) ($invoice['amount_to_pay'] ?? 0) <= 0.0
            && !RefundDocument::isRefundDocument($invoice);
    }

    /**
     * Sdílená per-item validace (volaná z InvoiceValidation, RecurringTemplateAction
     * a přijatých faktur). `$allowText` povoluje textový řádek.
     * Caller odpovídá za is_array($item) check.
     *
     * @return array<string, string[]> err keyed by "items.{$index}.{field}"
     */
    public static function validateItem(array $item, int $index, bool $allowText = false): array
    {
        $err = [];

        $description = is_string($item['description'] ?? null) ? trim($item['description']) : '';
        if ($allowText && InvoiceItemKind::isText($item)) {
            if ($description === '') {
                $err["items.{$index}.description"][] = 'Textový řádek potřebuje text';
            }
            return $err;
        }

        $normalizedItem = null;
        try {
            $normalizedItem = TimeBilling::normalizeInvoiceItem($item);
        } catch (\InvalidArgumentException $e) {
            $err["items.{$index}.duration_minutes"][] = $e->getMessage();
        }

        if (empty($item['description']) || $description === '') {
            $err["items.{$index}.description"][] = 'Popis je povinný';
        }

        $qty = (float) ($item['quantity'] ?? 0);
        if (abs($qty) < self::QTY_EPSILON) {
            $err["items.{$index}.quantity"][] = $allowText && $description !== ''
                ? self::ITEM_TEXT_QUANTITY_ZERO_MESSAGE
                : self::ITEM_QUANTITY_ZERO_MESSAGE;
        }

        if (!isset($item['vat_rate_id']) || !is_numeric($item['vat_rate_id'])) {
            $err["items.{$index}.vat_rate_id"][] = 'DPH sazba je povinná';
        }

        if (!isset($item['unit_price_without_vat']) || !is_numeric($item['unit_price_without_vat'])) {
            $err["items.{$index}.unit_price_without_vat"][] = 'Jednotková cena je povinná';
        } else {
            $price = (float) $item['unit_price_without_vat'];
            $signedQty = $normalizedItem !== null && $normalizedItem['duration_minutes'] !== null
                ? (float) $normalizedItem['quantity']
                : $qty;
            if ($signedQty < 0 && $price < 0) {
                $err["items.{$index}.quantity"][] = self::ITEM_BOTH_NEGATIVE_MESSAGE;
                $err["items.{$index}.unit_price_without_vat"][] = self::ITEM_BOTH_NEGATIVE_MESSAGE;
            }
        }

        return $err;
    }
}
