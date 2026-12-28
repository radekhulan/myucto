<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Zahraniční příjmy a samostatný základ daně v přiznání DPPO (ř. 210, 320 a 331 až 335,
 * tabulka I přílohy č. 1 II. oddílu s jejími samostatnými přílohami).
 *
 * Nic z toho z účetnictví neplyne: metodu zamezení dvojího zdanění určuje smlouva a výši
 * uznatelné zahraniční daně potvrzení zahraničního správce daně. Proto ruční vstupy:
 *
 *  - `foreign_exempt_items`: příjmy s metodou vynětí po státech (ř. 210, i záporné),
 *  - `foreign_tax_full`: daň k úplnému zápočtu (tabulka I ř. 1),
 *  - `foreign_tax_states`: prostý zápočet po státech (samostatná příloha k tabulce I),
 *  - `separate_base_items`: příjmy do samostatného základu daně (§ 20b, ř. 331).
 *
 * Čistá třída bez databáze.
 */
final class DppoForeignIncome
{
    public const FIELDS = ['foreign_exempt_items', 'foreign_tax_full', 'foreign_tax_states', 'separate_base_items'];

    /** Sazba daně ze samostatného základu (§ 21 odst. 4 ZDP). */
    public const SEPARATE_RATE_PCT = 15;

    private const MAX_ROWS = 200;
    private const MAX_AMOUNT = 99_999_999_999_999;

    /**
     * Ověří a znormalizuje vstupy; vrací jen vyplněné klíče, takže přiznání bez zahraničních
     * příjmů má vstupy beze změny.
     *
     * @param array<string,mixed> $inputs
     * @return array<string,mixed>
     */
    public static function inputs(array $inputs): array
    {
        $out = [];
        foreach (self::rows($inputs, 'foreign_exempt_items') as $row) {
            $amount = self::amount($row['amount'] ?? 0, true);
            if ($amount === 0 && self::blank($row)) {
                continue;
            }
            if ($amount === 0) {
                self::error('U příjmu s metodou vynětí (ř. 210) vyplňte částku.');
            }
            $out['foreign_exempt_items'][] = ['country' => self::country($row), 'text' => self::text($row), 'amount' => $amount];
        }
        $full = self::amount($inputs['foreign_tax_full'] ?? 0);
        if ($full > 0) {
            $out['foreign_tax_full'] = $full;
        }
        $seen = [];
        foreach (self::rows($inputs, 'foreign_tax_states') as $row) {
            $values = ['tax' => self::amount($row['tax'] ?? 0), 'income' => self::amount($row['income'] ?? 0), 'expenses' => self::amount($row['expenses'] ?? 0)];
            if (array_sum($values) === 0 && self::blank($row)) {
                continue;
            }
            $country = self::country($row);
            if (isset($seen[$country])) {
                self::error('Stát ' . $country . ' je u prostého zápočtu uveden vícekrát. Příjmy, výdaje a daň z jednoho státu sečtěte.');
            }
            $seen[$country] = true;
            if ($values['income'] === 0 || $values['tax'] === 0) {
                self::error('U prostého zápočtu (stát ' . $country . ') vyplňte hrubé příjmy i daň zaplacenou v zahraničí.');
            }
            $out['foreign_tax_states'][] = ['country' => $country] + $values;
        }
        foreach (self::rows($inputs, 'separate_base_items') as $row) {
            $values = ['amount' => self::amount($row['amount'] ?? 0), 'acquisition_cost' => self::amount($row['acquisition_cost'] ?? 0),
                'foreign_tax' => self::amount($row['foreign_tax'] ?? 0)];
            if (array_sum($values) === 0 && self::blank($row)) {
                continue;
            }
            if ($values['amount'] === 0) {
                self::error('U příjmu do samostatného základu daně (ř. 331) vyplňte částku před zdaněním.');
            }
            $out['separate_base_items'][] = ['country' => self::country($row), 'text' => self::text($row)] + $values;
        }
        return $out;
    }

    /**
     * Ř. 210: úhrn příjmů a ztrát, u nichž se uplatňuje metoda vynětí.
     *
     * @param array<string,mixed> $foreign výstup {@see inputs()}
     */
    public static function exempt(array $foreign): float
    {
        return (float) array_sum(array_column($foreign['foreign_exempt_items'] ?? [], 'amount'));
    }

    /**
     * Tabulka I a ř. 320. Strop prostého zápočtu je daň na ř. 310 v poměru příjmů ze státu
     * zdroje k základu daně na ř. 220 (§ 38f odst. 3 ZDP), za každý stát zvlášť.
     *
     * @param array<string,mixed> $foreign
     * @return array{credit:float,table:?array<string,mixed>}
     */
    public static function credit(array $foreign, float $line220, float $line310): array
    {
        $full = (int) ($foreign['foreign_tax_full'] ?? 0);
        $states = $foreign['foreign_tax_states'] ?? [];
        if ($line220 < 0 || ($full === 0 && $states === [])) {
            return ['credit' => 0.0, 'table' => null];
        }
        $rows = [];
        foreach ($states as $state) {
            $net = $state['income'] - $state['expenses'];
            $limit = null;
            if ($net >= 0) {
                $limit = $line220 > 0 ? (int) min($state['tax'], TaxFormAmount::ceilKc($line310 * $net / $line220)) : 0;
            }
            $rows[] = ['country' => $state['country'], 'tax_310' => (int) $line310, 'base_220' => (int) $line220, 'tax' => $state['tax'],
                'income' => $state['income'], 'expenses' => $state['expenses'], 'net' => $net, 'credit' => $limit];
        }
        $simple = (int) array_sum(array_column($rows, 'tax'));
        $simpleCredit = (int) array_sum(array_column($rows, 'credit'));
        $total = $full + $simpleCredit;
        $credit = min($line310, (float) $total);
        return ['credit' => $credit, 'table' => [
            'full' => $full,
            'simple' => $simple,
            'simple_credit' => $simpleCredit,
            'total' => $total,
            // Nezapočtená daň: lze ji uplatnit jako náklad následujícího období (§ 24 odst. 2 písm. ch) ZDP).
            'unused' => ($simple - $simpleCredit) + (int) ($total - $credit),
            'states' => $rows,
        ]];
    }

    /**
     * Ř. 331 až 335: samostatný základ daně a daň z něj.
     *
     * @param array<string,mixed> $foreign
     * @return array{base:float,tax:float,credit:float,total:float}|null null = bez věcné náplně
     */
    public static function separate(array $foreign): ?array
    {
        $items = $foreign['separate_base_items'] ?? [];
        if ($items === []) {
            return null;
        }
        $base = 0;
        $credit = 0.0;
        foreach ($items as $item) {
            $income = max(0, $item['amount'] - $item['acquisition_cost']);
            $base += $income;
            $credit += min($item['foreign_tax'], TaxFormAmount::kc($income * self::SEPARATE_RATE_PCT / 100));
        }
        $rounded = intdiv($base, 1000) * 1000;
        $tax = TaxFormAmount::kc($rounded * self::SEPARATE_RATE_PCT / 100);
        $credit = min($tax, $credit);
        return ['base' => (float) $rounded, 'tax' => $tax, 'credit' => $credit, 'total' => $tax - $credit];
    }

    /**
     * Texty zvláštních příloh k ř. 210 a 331 (`VetaR`, jeden řádek nejvýš 72 znaků).
     *
     * @param array<string,mixed> $foreign
     * @return list<array{line:int,label:string}>
     */
    public static function appendix(array $foreign): array
    {
        $kc = static fn (int $value): string => number_format($value, 0, ',', ' ');
        $out = [];
        foreach ($foreign['foreign_exempt_items'] ?? [] as $item) {
            $tail = ' (' . $kc($item['amount']) . ' Kč)';
            $out[] = ['line' => 210, 'label' => self::fit($item['country'] . ' ' . $item['text'], $tail)];
        }
        foreach ($foreign['separate_base_items'] ?? [] as $item) {
            $out[] = ['line' => 331, 'label' => self::fit($item['country'] . ' ' . $item['text'], ' (příjem ' . $kc($item['amount']) . ' Kč)')];
            $detail = [];
            if ($item['acquisition_cost'] > 0) {
                $detail[] = 'nabývací cena ' . $kc($item['acquisition_cost']) . ' Kč';
            }
            if ($item['foreign_tax'] > 0) {
                $detail[] = 'zahr. daň ' . $kc($item['foreign_tax']) . ' Kč';
            }
            foreach ($detail as $text) {
                $out[] = ['line' => 331, 'label' => self::fit($item['country'], ': ' . $text)];
            }
        }
        return $out;
    }

    private static function fit(string $text, string $tail): string
    {
        return mb_substr(trim($text), 0, 72 - mb_strlen($tail)) . $tail;
    }

    /** @param array<string,mixed> $row */
    private static function blank(array $row): bool
    {
        foreach (['country', 'text'] as $field) {
            if (!StorableAmount::isBlank($row[$field] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $row */
    private static function country(array $row): string
    {
        $value = $row['country'] ?? '';
        $code = is_string($value) ? strtoupper(trim($value)) : '';
        if ($code === '') {
            self::error('U zahraničního příjmu vyplňte stát zdroje.');
        }
        if (!EpoCountryCodebook::exists($code)) {
            self::error('Kód státu „' . mb_substr($code, 0, 10) . '“ není v číselníku zemí EPO. Zadejte dvoupísmenný kód, například DE.');
        }
        return $code;
    }

    /** @param array<string,mixed> $row */
    private static function text(array $row): string
    {
        $text = $row['text'] ?? '';
        if (!is_string($text) || preg_match('/[\x00-\x1F]/u', $text) === 1) {
            self::error('Zkontrolujte popis zahraničního příjmu.');
        }
        return trim($text);
    }

    /**
     * @param array<string,mixed> $inputs
     * @return list<array<string,mixed>>
     */
    private static function rows(array $inputs, string $field): array
    {
        $rows = $inputs[$field] ?? [];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_ROWS || array_filter($rows, 'is_array') !== $rows) {
            self::error('Zkontrolujte formát a počet řádků zahraničních příjmů.');
        }
        return $rows;
    }

    private static function amount(mixed $value, bool $signed = false): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_numeric($value) || abs((float) $value) > self::MAX_AMOUNT || (!$signed && (float) $value < 0)) {
            self::error('Částky zahraničních příjmů zadejte v korunách' . ($signed ? '.' : ', bez znaménka minus.'));
        }
        return (int) TaxFormAmount::kc((float) $value);
    }

    private static function error(string $message): never
    {
        throw new TaxReturnException('validation_failed', $message, 422);
    }
}
