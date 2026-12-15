<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Klíč skupiny řádků podkladu pro rozhodnutí po skupinách (#402 bod 6). Jediné místo, které klíč skládá: souhrn skupin
 * i seznam řádků skupiny ({@see J6SourceGroupScan}) ho berou odsud, takže počty souhrnu a seznamu se shodují.
 *
 * Klíč je jen z polí neměnného snímku: větev pravidel ({@see NonprofitTaxRules::decisionBranch()}, u nákladu s pevnou
 * nulou uznatelné části `expense:zero`), účet řádku přesně (bez rozbalení analytik), činnost, druh činnosti a daňový
 * režim. Protistrana v klíči není: čte se ze současného deníku, takže by se souhrn mohl rozejít se snímkem; dar od obce
 * a od osoby na jednom účtu se oddělí výběrem řádků.
 */
final class J6SourceGroupKey
{
    /** Větve pravidel, které skupina zná; `unknown` = řádek neznámého druhu (pravidla ho odmítnou). */
    public const array BRANCHES = ['revenue', 'expense', 'expense:zero', 'fund_release', 'svj_owner', 'receipt', 'fund_decrease', 'unknown'];

    /**
     * Větve, jejichž řádky se rozhodují jen po řádku: zúčtování fondu a úbytek fondu odkazují na konkrétní přijetí,
     * platba SVJ má titul daný podkladem řádku, přijetí na fond potřebuje výsledek testu roku přijetí a neznámý druh
     * pravidla odmítnou.
     */
    private const array ROW_ONLY_BRANCHES = ['fund_release', 'svj_owner', 'receipt', 'fund_decrease', 'unknown'];

    /** Tvar sémantického klíče osy (činnost, režim). Neplatnou hodnotu osy nese řádek se zjištěním, i ten má svou skupinu. */
    private const string AXIS = '/^[a-z_]{1,32}$/D';

    /**
     * @param array<string,mixed> $row řádek podkladu ze snímku
     * @return array{branch:string, account_id:int, activity:?string, activity_kind_id:?int, tax_regime:?string}
     */
    public static function of(array $row): array
    {
        $branch = NonprofitTaxRules::decisionBranch($row);
        $kind = $branch['decision_kind'] ?? null;
        $name = $kind === null ? 'unknown' : $kind . (!empty($branch['deductible_fixed_zero']) ? ':zero' : '');
        $account = $row['account_id'] ?? null;
        if (!is_int($account) || $account <= 0) throw new \UnexpectedValueException('J6 source row has no account.');
        $activityKind = $row['activity_kind_id'] ?? null;
        return ['branch' => $name, 'account_id' => $account,
            'activity' => is_string($row['activity'] ?? null) ? $row['activity'] : null,
            'activity_kind_id' => is_int($activityKind) && $activityKind > 0 ? $activityKind : null,
            'tax_regime' => is_string($row['tax_regime'] ?? null) ? $row['tax_regime'] : null];
    }

    /**
     * Kanonický řetězec klíče: `větev|účet|činnost|druh činnosti|režim`, prázdná pole = neuvedeno.
     *
     * @param array{branch:string, account_id:int, activity:?string, activity_kind_id:?int, tax_regime:?string} $key
     */
    public static function encode(array $key): string
    {
        return implode('|', [$key['branch'], (string) $key['account_id'], $key['activity'] ?? '',
            $key['activity_kind_id'] === null ? '' : (string) $key['activity_kind_id'], $key['tax_regime'] ?? '']);
    }

    /**
     * Klíč z řetězce klienta. Jen tvar, který vytvoří {@see encode()}; jiný = neplatný požadavek (400).
     *
     * @return array{branch:string, account_id:int, activity:?string, activity_kind_id:?int, tax_regime:?string}
     */
    public static function decode(string $value): array
    {
        $parts = explode('|', $value);
        if (count($parts) !== 5) throw new \InvalidArgumentException('Source group key is invalid.');
        [$branch, $account, $activity, $activityKind, $regime] = $parts;
        $int = static fn (string $part): ?int => preg_match('/^[1-9][0-9]{0,18}$/D', $part) === 1 ? filter_var($part, FILTER_VALIDATE_INT) ?: null : null;
        $key = ['branch' => $branch, 'account_id' => $int($account), 'activity' => $activity === '' ? null : $activity,
            'activity_kind_id' => $activityKind === '' ? null : $int($activityKind), 'tax_regime' => $regime === '' ? null : $regime];
        if (!in_array($branch, self::BRANCHES, true) || $key['account_id'] === null
            || ($activityKind !== '' && $key['activity_kind_id'] === null)
            || ($key['activity'] !== null && preg_match(self::AXIS, $key['activity']) !== 1)
            || ($key['tax_regime'] !== null && preg_match(self::AXIS, $key['tax_regime']) !== 1)) {
            throw new \InvalidArgumentException('Source group key is invalid.');
        }
        return $key;
    }

    /**
     * Proč řádek nejde do skupinového zápisu (zůstává na rozhodnutí po řádku); null = jde. Řádek s jakýmkoli zjištěním
     * podkladu (`finding`), nebo větev, která se rozhoduje jen po řádku (název větve). Povinně neuznatelný náklad
     * výjimkou není: tvoří vlastní skupinu `expense:zero` a formulář nulu zamkne.
     *
     * @param list<string> $findingCodes kódy zjištění řádku
     */
    public static function exception(array $row, array $findingCodes): ?string
    {
        if ($findingCodes !== []) return 'finding';
        $branch = self::of($row)['branch'];
        return in_array($branch, self::ROW_ONLY_BRANCHES, true) ? $branch : null;
    }
}
