<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Upozornění náhledu na rozdílné posouzení úroku a sražené daně zaúčtovaných na samostatných řádcích (#402).
 * Jeden z řádků pak zůstane v základu daně a druhý se z něj vyloučí. Jen upozorňuje: do výsledku, otisků ani potvrzení
 * nevstupuje a potvrzení neblokuje.
 *
 *  - `interest_tax_in_base`: na účtu je samostatný řádek úroku nebo daně s konečnou srážkou a zároveň záporný výnos zdaněný
 *    v přiznání (nejspíš sražená daň, která základ neprávem snižuje). Čistý úrok nese daň v řádku a hlášku nevyvolá. Storno
 *    jiného výnosu na stejném účtu od daně odlišit nejde, hláška proto jen žádá o kontrolu.
 *  - `interest_gross_in_base`: na účtu je sražená daň s konečnou srážkou a kladný výnos zdaněný v přiznání, přitom v celém
 *    období není žádný úrok s konečnou srážkou. Úrok smí být na jiném účtu než daň, proto rozhoduje celé období; je-li
 *    konečnou srážkou zdaněný aspoň jeden úrok, nejde chybějící úrok jiné banky od běžného výnosu poznat a hláška mlčí.
 *
 * Záporný hrubý úrok s nulovou daní je storno úroku, nebo dřívější zápis řádku daně (pravidla jiný nepouštěla). Bez kladného
 * hrubého úroku v období se bere jako daň.
 *
 * Paměť je úměrná počtu účtů, ne řádků.
 */
final class J6InterestMismatch
{
    /** Nejvýše tolik řádků každé upozornění vyjmenuje. */
    public const int MAX_ROWS = 20;

    /**
     * Srážka z hrubého úroku pod 5 Kč se zaokrouhlí na nulu (při 19 i 21 %; při 19 % ještě do 6 Kč): daň k takovému úroku
     * nevznikla, úrok s daní 0 proto není samostatný řádek ani doklad o tom, že úrok zdaněné srážky v období je.
     */
    private const int TAXED_FROM_CENTS = 500;

    /** @var array<string,array{separate:bool, withheld:int, positive:bool, tax:array, negative:array}> */
    private array $accounts = [];
    private bool $interest = false;

    /** @param list<array<string,mixed>> $rows řádky výsledku kalkulátoru */
    public function add(array $rows): void
    {
        foreach ($rows as $row) {
            $code = $row['account_code'] ?? null;
            if (($row['kind'] ?? null) !== 'revenue' || !is_scalar($code) || ($row['classification']['regime'] ?? null) !== 'subject') continue;
            $method = $row['classification']['method'] ?? null;
            if ($method !== 'final_withholding' && $method !== 'return') continue;
            $account = &$this->accounts['a' . $code];
            $account ??= ['separate' => false, 'withheld' => 0, 'positive' => false, 'tax' => self::none(), 'negative' => self::none()];
            if ($method === 'return') {
                if ($row['amount_cents'] < 0) self::note($account['negative'], $row);
                else $account['positive'] = true;
            } else {
                $gross = $row['decision']['facts']['gross_interest_cents'] ?? 0;
                $withheld = $row['decision']['facts']['withholding_cents'] ?? 0;
                if ($gross > 0 && ($withheld !== 0 || $gross >= self::TAXED_FROM_CENTS)) $this->interest = true;
                if ($gross === 0 || ($withheld === 0 && abs($gross) >= self::TAXED_FROM_CENTS)) $account['separate'] = true;
                if ($gross === 0 || ($gross < 0 && $withheld === 0)) {
                    $account['withheld'] += $withheld - $gross;
                    self::note($account['tax'], $row);
                }
            }
            unset($account);
        }
    }

    /** @return list<array{code:string, account_code:string, count:int, amount_cents:int, rows:list<array{source_id:string, amount_cents:int}>}> */
    public function warnings(): array
    {
        $out = [];
        foreach ($this->accounts as $key => $account) {
            $code = substr($key, 1);
            if ($account['separate'] && $account['negative']['count'] > 0) {
                $out[] = ['code' => 'interest_tax_in_base', 'account_code' => $code] + $account['negative'];
            }
            if (!$this->interest && $account['positive'] && $account['withheld'] > 0) {
                $out[] = ['code' => 'interest_gross_in_base', 'account_code' => $code] + $account['tax'];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['account_code'], $b['account_code']));
        return $out;
    }

    private static function none(): array
    {
        return ['count' => 0, 'amount_cents' => 0, 'rows' => []];
    }

    private static function note(array &$list, array $row): void
    {
        ++$list['count'];
        $list['amount_cents'] += $row['amount_cents'];
        if (count($list['rows']) < self::MAX_ROWS) $list['rows'][] = ['source_id' => $row['id'], 'amount_cents' => $row['amount_cents']];
    }
}
