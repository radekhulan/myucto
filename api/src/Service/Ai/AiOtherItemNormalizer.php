<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

/**
 * Serverová kontrola návrhů ostatních pohledávek a závazků od AI (Účetnictví → Ostatní
 * pohledávky a závazky). Návrh nic nezakládá; koncept založí až uživatel běžným
 * `POST /api/accounting/other-items`. Hodnoty mimo povolené číselníky se opraví nebo
 * položka vypadne, splátky se zkontrolují stejně jako v OtherItemScheduleService
 * (vzestupné termíny od vzniku, součet na haléř = částka).
 */
final class AiOtherItemNormalizer
{
    public const MAX_ITEMS = 20;
    public const MAX_INSTALLMENTS = 120;
    private const MAX_AMOUNT = 999999999999.99;
    private const KINDS = ['other', 'rent', 'loan', 'deposit', 'insurance', 'fee', 'claim'];
    private const INSTALLMENT_COMPONENTS = ['principal_amount', 'interest_amount', 'fee_amount'];

    /**
     * @param mixed                                    $raw        pole položek tak, jak je vrátil model
     * @param array<string,string>                     $chartNames kód účtu => název
     * @param array<string,array{id:int,name:string}> $partners   IČO => klient firmy
     * @param list<string>                             $hiddenKinds skryté vestavěné druhy `strana:kód` — návrh
     *                                                              by šel uložit jen jako jiná pohledávka / jiný závazek
     * @return list<array<string,mixed>>
     */
    public static function normalize(mixed $raw, array $chartNames, string $today, array $partners, array $hiddenKinds = []): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice(array_values($raw), 0, self::MAX_ITEMS) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $side = in_array($item['side'] ?? null, ['receivable', 'payable'], true) ? (string) $item['side'] : null;
            $amount = is_numeric($item['amount'] ?? null) ? round((float) $item['amount'], 2) : 0.0;
            $title = trim((string) ($item['title'] ?? ''));
            $rawCurrency = array_key_exists('currency', $item) ? $item['currency'] : 'CZK';
            $currency = is_string($rawCurrency) ? strtoupper(trim($rawCurrency)) : '';
            if ($side === null || !is_finite($amount) || $amount <= 0 || $amount > self::MAX_AMOUNT || $title === ''
                || !in_array($currency, ['CZK', 'EUR'], true)) {
                continue;
            }
            $cents = (int) round($amount * 100);
            $rate = self::exchangeRate($currency, $amount, $item['exchange_rate'] ?? null);
            $kind = in_array($item['kind'] ?? null, self::KINDS, true) ? (string) $item['kind'] : 'other';
            if (in_array($side . ':' . $kind, $hiddenKinds, true)) {
                $kind = 'other';
            }
            $issued = self::date($item['issued_on'] ?? null, $today);
            $due = self::date($item['due_on'] ?? null, $issued);
            if ($due < $issued) {
                $due = $issued;
            }
            $ico = preg_replace('/\D+/', '', (string) ($item['partner_ico'] ?? '')) ?? '';
            $partner = $ico !== '' ? ($partners[$ico] ?? null) : null;
            $partnerName = trim((string) ($item['partner_name'] ?? ''));
            $vs = preg_replace('/\D+/', '', (string) ($item['variable_symbol'] ?? '')) ?? '';
            $unknown = [];
            $account = self::account($item['account_code'] ?? null, $chartNames, $unknown);
            $counter = self::account($item['counter_account_code'] ?? null, $chartNames, $unknown);

            [$installments, $valid] = self::installments($item['installments'] ?? [], $issued, $cents);

            $note = trim((string) ($item['note'] ?? ''));
            $out[] = [
                'side' => $side,
                'kind' => $kind,
                'title' => mb_substr($title, 0, 255),
                'partner_id' => $partner['id'] ?? null,
                'partner_name' => $partner['name'] ?? ($partnerName !== '' ? mb_substr($partnerName, 0, 190) : null),
                'partner_ico' => $ico !== '' ? $ico : null,
                'amount' => (float) ($cents / 100),
                'currency' => $currency,
                'exchange_rate' => $rate,
                'amount_czk' => $rate === null ? null : round($amount * $rate, 2),
                'issued_on' => $issued,
                'due_on' => $due,
                'variable_symbol' => $vs !== '' ? substr($vs, 0, 20) : null,
                'account_code' => $account,
                'account_name' => $account !== null ? ($chartNames[$account] ?? null) : null,
                'counter_account_code' => $counter,
                'counter_account_name' => $counter !== null ? ($chartNames[$counter] ?? null) : null,
                'note' => $note !== '' ? mb_substr($note, 0, 2000) : null,
                'installments' => $installments,
                'installments_valid' => $valid,
                'unknown_accounts' => $unknown,
            ];
        }
        return $out;
    }

    private static function exchangeRate(string $currency, float $amount, mixed $raw): ?float
    {
        if ($currency === 'CZK') return 1.0;
        if (!is_numeric($raw)) return null;
        $rate = (float) $raw;
        $converted = round($amount * $rate, 2);
        return is_finite($rate) && $rate > 0 && $rate < 10_000_000_000 && round($rate, 8) === $rate
            && $converted > 0 && $converted <= self::MAX_AMOUNT ? $rate : null;
    }

    private static function installments(mixed $raw, string $issued, int $itemCents): array
    {
        if (!is_array($raw) || count($raw) > self::MAX_INSTALLMENTS) return [[], false];
        $installments = [];
        $principalCents = 0;
        $previous = '';
        $valid = true;
        foreach ($raw as $row) {
            $normalized = self::installment($row);
            if ($normalized === null) {
                $valid = false;
                continue;
            }
            $date = $normalized['due_on'];
            if ($date <= $previous || $date < $issued) $valid = false;
            $previous = $date;
            $principalCents += (int) round(($normalized['principal_amount'] ?? $normalized['amount']) * 100);
            $installments[] = $normalized;
        }
        if (count($installments) < 2) {
            $only = $installments[0] ?? null;
            return [[], $valid && ($only['principal_amount'] ?? null) === null];
        }
        return [$installments, $valid && $principalCents === $itemCents];
    }

    private static function installment(mixed $row): ?array
    {
        if (!is_array($row)) return null;
        $date = self::date($row['due_on'] ?? null, '');
        $total = self::installmentAmount($row['amount'] ?? null);
        if ($date === '' || $total === null || $total <= 0) return null;
        $result = ['due_on' => $date, 'amount' => $total / 100.0];
        $parts = array_filter(array_intersect_key($row, array_flip(self::INSTALLMENT_COMPONENTS)),
            static fn (mixed $value): bool => $value !== null);
        if ($parts === []) return $result;
        $sum = 0;
        foreach (self::INSTALLMENT_COMPONENTS as $field) {
            $part = self::installmentAmount($parts[$field] ?? null);
            if ($part === null) return null;
            $sum += $part;
            $result[$field] = $part / 100.0;
        }
        return $sum === $total ? $result : null;
    }

    private static function installmentAmount(mixed $value): ?int
    {
        if (!is_numeric($value)) return null;
        $amount = (float) $value;
        return !is_finite($amount) || $amount < 0 || $amount > self::MAX_AMOUNT || round($amount, 2) !== $amount
            ? null : (int) round($amount * 100);
    }

    /**
     * @param array<string,string> $chartNames
     * @param list<string>         $unknown
     */
    private static function account(mixed $value, array $chartNames, array &$unknown): ?string
    {
        $code = preg_replace('/\s+/u', '', (string) ($value ?? '')) ?? '';
        if ($code === '' || mb_strlen($code) > 20) {
            return null;
        }
        if ($chartNames !== [] && !array_key_exists($code, $chartNames) && !in_array($code, $unknown, true)) {
            $unknown[] = $code;
        }
        return $code;
    }

    private static function date(mixed $value, string $fallback): string
    {
        $v = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $v;
        }
        return $fallback;
    }
}
