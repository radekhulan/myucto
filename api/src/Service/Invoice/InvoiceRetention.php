<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

/**
 * Pozastávka na vystavené faktuře (migrace 2409): odběratel zadrží část ceny do
 * dokončení díla nebo do dne sjednaného ve smlouvě.
 *
 * Pozastávka je jen rozdělení pohledávky na dvě splatnosti. Základ daně, DPH, součty
 * dokladu, evidenci DPH ani účetní deník nemění:
 *   - „k úhradě nyní" = amount_to_pay − retention_amount se splatností due_date,
 *   - pozastávka = retention_amount se splatností retention_due_date; NULL znamená
 *     „do dokončení díla / dle smlouvy", tedy bez automatické splatnosti.
 * Úhrady kryjí nejdřív část „nyní", pozastávku až nakonec. Faktura zůstává otevřenou
 * pohledávkou, dokud není uhrazená i pozastávka.
 *
 * SQL protějšek pro dotazy na pohledávky je {@see \MyInvoice\Support\Sql\RetentionSql};
 * obě strany drží stejná pravidla a hlídá je RetentionSqlParityTest.
 */
final class InvoiceRetention
{
    public const MODE_PERCENT = 'percent';
    public const MODE_AMOUNT  = 'amount';
    public const MODES = [self::MODE_PERCENT, self::MODE_AMOUNT];
    public const NOTE_MAX_LENGTH = 255;

    /** Pozastávku nese jen běžná faktura; záloha, dobropis, kalendáře ani penále ne. */
    public const INVOICE_TYPES = ['invoice'];

    /** Klíče pozastávky v těle požadavku (API, editor). */
    public const INPUT_KEYS = ['retention_mode', 'retention_percent', 'retention_amount', 'retention_due_date', 'retention_note'];

    private const EPSILON = 0.005;

    /** @param array<string,mixed> $body */
    public static function inputPresent(array $body): bool
    {
        foreach (self::INPUT_KEYS as $key) {
            if (array_key_exists($key, $body)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Částečný PUT: tělo, které pozastávku řeší jen zčásti (typicky jen `retention_due_date`
     * po dokončení díla), doplní o uložené hodnoty. Tělo bez klíčů pozastávky nechá být,
     * uložená pozastávka pak zůstane beze změny.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $existing
     * @return array<string,mixed>
     */
    public static function mergeStored(array $body, array $existing): array
    {
        if (!self::inputPresent($body)) {
            return $body;
        }
        // Volání bez režimu, které posílá jen částku nebo procento, režim mění.
        if (!array_key_exists('retention_mode', $body)) {
            if (array_key_exists('retention_percent', $body) && $body['retention_percent'] !== null && $body['retention_percent'] !== '') {
                $body['retention_mode'] = self::MODE_PERCENT;
            } elseif (array_key_exists('retention_amount', $body) && $body['retention_amount'] !== null && $body['retention_amount'] !== '') {
                $body['retention_mode'] = self::MODE_AMOUNT;
            }
        }
        foreach (self::INPUT_KEYS as $key) {
            if (!array_key_exists($key, $body) && array_key_exists($key, $existing)) {
                $body[$key] = $existing[$key];
            }
        }

        return $body;
    }

    /**
     * Vstup pozastávky v kanonickém tvaru. Režim null (nebo nulová částka bez režimu)
     * pozastávku ruší. Volá se nad tělem, které prošlo {@see \MyInvoice\Service\Validation\InvoiceValidation::retention()}.
     *
     * @param array<string,mixed> $body
     * @return array{mode:?string, percent:?float, amount:float, due_date:?string, note:?string}
     */
    public static function input(array $body): array
    {
        $mode = $body['retention_mode'] ?? null;
        $mode = is_string($mode) && in_array($mode, self::MODES, true) ? $mode : null;
        // Režim se odvozuje z částky či procenta jen tehdy, když klíč chybí. Výslovné
        // `retention_mode: null` pozastávku ruší i proti uloženým hodnotám z mergeStored().
        $inferMode = $mode === null && !array_key_exists('retention_mode', $body);
        if ($inferMode && is_numeric($body['retention_percent'] ?? null) && (float) $body['retention_percent'] > 0) {
            $mode = self::MODE_PERCENT;
        } elseif ($inferMode && is_numeric($body['retention_amount'] ?? null) && (float) $body['retention_amount'] > 0) {
            $mode = self::MODE_AMOUNT;
        }
        if ($mode === null) {
            return ['mode' => null, 'percent' => null, 'amount' => 0.0, 'due_date' => null, 'note' => null];
        }
        $due = trim((string) ($body['retention_due_date'] ?? ''));
        $note = trim((string) ($body['retention_note'] ?? ''));

        return [
            'mode'     => $mode,
            'percent'  => $mode === self::MODE_PERCENT ? round((float) $body['retention_percent'], 2) : null,
            'amount'   => $mode === self::MODE_AMOUNT ? round((float) $body['retention_amount'], 2) : 0.0,
            'due_date' => $due === '' ? null : $due,
            'note'     => $note === '' ? null : mb_substr($note, 0, self::NOTE_MAX_LENGTH),
        ];
    }

    /**
     * Pozastávka musí být kladná a menší než částka k úhradě dokladu, jinak by z faktury
     * nezbylo nic k úhradě „nyní". Null = v pořádku.
     */
    public static function amountViolation(float $retention, float $amountToPay): ?string
    {
        if ($retention <= 0) {
            return 'Pozastávka musí být kladná.';
        }
        if ($retention >= round($amountToPay, 2) - self::EPSILON) {
            return 'Pozastávka musí být menší než částka k úhradě dokladu.';
        }

        return null;
    }

    public static function supportsType(?string $invoiceType): bool
    {
        return in_array((string) $invoiceType, self::INVOICE_TYPES, true);
    }

    /** @param array<string,mixed> $invoice */
    public static function has(array $invoice): bool
    {
        return self::supportsType($invoice['invoice_type'] ?? 'invoice') && self::amount($invoice) > self::EPSILON;
    }

    /** @param array<string,mixed> $invoice */
    public static function amount(array $invoice): float
    {
        return round((float) ($invoice['retention_amount'] ?? 0), 2);
    }

    /**
     * Částka pozastávky ze vstupu: procento z celkové částky dokladu (Celkem), nebo
     * pevná částka. Zaokrouhlená na 2 desetinná místa v měně dokladu.
     */
    public static function computeAmount(string $mode, ?float $percent, ?float $amount, float $totalWithVat): float
    {
        if ($mode === self::MODE_PERCENT) {
            return round($totalWithVat * (float) $percent / 100, 2);
        }

        return round((float) $amount, 2);
    }

    /**
     * K úhradě nyní: částka dokladu bez pozastávky (před započtením úhrad).
     *
     * @param array<string,mixed> $invoice
     */
    public static function amountNow(array $invoice): float
    {
        $toPay = (float) ($invoice['amount_to_pay'] ?? 0);
        if (!self::has($invoice)) {
            return round($toPay, 2);
        }

        return round(max(0.0, $toPay - self::amount($invoice)), 2);
    }

    /**
     * Neuhrazený zbytek části „nyní". Úhrady kryjí nejdřív tuhle část.
     *
     * @param array<string,mixed> $invoice
     */
    public static function outstandingNow(array $invoice): float
    {
        $paid = (float) ($invoice['paid_total'] ?? 0);
        if (!self::has($invoice)) {
            return round((float) ($invoice['amount_to_pay'] ?? 0) - $paid, 2);
        }

        return round(max(0.0, self::amountNow($invoice) - $paid), 2);
    }

    /**
     * Neuhrazená část pozastávky. Pozastávka se hradí až po celé části „nyní".
     *
     * @param array<string,mixed> $invoice
     */
    public static function outstandingRetention(array $invoice): float
    {
        if (!self::has($invoice)) {
            return 0.0;
        }
        $remaining = (float) ($invoice['amount_to_pay'] ?? 0) - (float) ($invoice['paid_total'] ?? 0);

        return round(min(self::amount($invoice), max(0.0, $remaining)), 2);
    }

    /**
     * Je pozastávka splatná k danému dni? `$strict` = po splatnosti (den splatnosti se
     * nepočítá), jinak splatná (den splatnosti už ano). Bez data splatnosti nikdy.
     *
     * @param array<string,mixed> $invoice
     */
    public static function retentionDue(array $invoice, string $today, bool $strict): bool
    {
        $due = $invoice['retention_due_date'] ?? null;
        if (!self::has($invoice) || $due === null || $due === '') {
            return false;
        }
        $due = substr((string) $due, 0, 10);

        return $strict ? $due < $today : $due <= $today;
    }

    /**
     * Částka po splatnosti k danému dni; 0, není-li doklad po splatnosti. Pro doklad po
     * splatnosti zrcadlí {@see \MyInvoice\Support\Sql\RetentionSql::overdueAmount()}.
     *
     * @param array<string,mixed> $invoice
     */
    public static function overdueAmount(array $invoice, string $today, bool $includesToday = false): float
    {
        $due = substr((string) ($invoice['due_date'] ?? ''), 0, 10);
        if ($due === '' || !($includesToday ? $due <= $today : $due < $today)) {
            return 0.0;
        }
        $remaining = (float) ($invoice['amount_to_pay'] ?? 0) - (float) ($invoice['paid_total'] ?? 0);
        if (!self::has($invoice)) {
            return round($remaining, 2);
        }
        $notYetDue = self::retentionDue($invoice, $today, !$includesToday) ? 0.0 : self::amount($invoice);

        return round(max(0.0, $remaining - $notYetDue), 2);
    }

    /**
     * Den, od kterého se počítá prodlení s dlužnou částkou (upomínky, „X dní po splatnosti"):
     * splatnost faktury, dokud není uhrazená část „nyní", potom splatnost pozastávky.
     * Null = nic není po splatnosti.
     *
     * @param array<string,mixed> $invoice
     */
    public static function overdueSince(array $invoice, string $today, bool $includesToday = false): ?string
    {
        if (self::overdueAmount($invoice, $today, $includesToday) <= self::EPSILON) {
            return null;
        }
        if (!self::has($invoice) || self::outstandingNow($invoice) > self::EPSILON) {
            return substr((string) $invoice['due_date'], 0, 10);
        }

        return substr((string) $invoice['retention_due_date'], 0, 10);
    }

    /**
     * Kolik má odběratel zaplatit teď (výzva k platbě v PDF, e-mailu, na web faktuře a QR).
     * Bez pozastávky zbytek dokladu. S pozastávkou zbytek části „nyní" a k němu pozastávka,
     * jakmile je splatná (dnem splatnosti). Před splatností pozastávky, nebo když datum
     * splatnosti nemá, výzva ani QR na pozastávku nevzniknou.
     *
     * @param array<string,mixed> $invoice
     */
    public static function payableNow(array $invoice, ?string $today = null): float
    {
        if (!self::has($invoice)) {
            return round((float) ($invoice['amount_to_pay'] ?? $invoice['total_with_vat'] ?? 0) - (float) ($invoice['paid_total'] ?? 0), 2);
        }
        $today ??= (new \DateTimeImmutable('today'))->format('Y-m-d');
        $retention = self::retentionDue($invoice, $today, false) ? self::outstandingRetention($invoice) : 0.0;

        return round(self::outstandingNow($invoice) + $retention, 2);
    }

    /**
     * Splatnost částky z {@see payableNow()} (datum do QR platby).
     *
     * @param array<string,mixed> $invoice
     */
    public static function payableDueDate(array $invoice): ?string
    {
        if (self::has($invoice) && self::outstandingNow($invoice) <= self::EPSILON) {
            $due = $invoice['retention_due_date'] ?? null;

            return $due === null || $due === '' ? null : substr((string) $due, 0, 10);
        }
        $due = $invoice['due_date'] ?? null;

        return $due === null || $due === '' ? null : substr((string) $due, 0, 10);
    }

    /**
     * Stav pozastávky pro API a UI; null u dokladu bez pozastávky.
     *
     * @param array<string,mixed> $invoice
     * @return array{amount:float, amount_now:float, outstanding_now:float, outstanding:float,
     *     paid:bool, due_date:?string, is_due:bool, is_overdue:bool}|null
     */
    public static function state(array $invoice, ?string $today = null): ?array
    {
        if (!self::has($invoice)) {
            return null;
        }
        $today ??= (new \DateTimeImmutable('today'))->format('Y-m-d');
        $outstanding = self::outstandingRetention($invoice);
        $open = in_array((string) ($invoice['status'] ?? ''), ['issued', 'sent', 'reminded'], true);

        return [
            'amount'          => self::amount($invoice),
            'amount_now'      => self::amountNow($invoice),
            'outstanding_now' => self::outstandingNow($invoice),
            'outstanding'     => $outstanding,
            'paid'            => $outstanding <= self::EPSILON || ($invoice['status'] ?? '') === 'paid',
            'due_date'        => ($invoice['retention_due_date'] ?? null) ? substr((string) $invoice['retention_due_date'], 0, 10) : null,
            'is_due'          => $open && $outstanding > self::EPSILON && self::retentionDue($invoice, $today, false),
            'is_overdue'      => $open && $outstanding > self::EPSILON && self::retentionDue($invoice, $today, true),
        ];
    }
}
