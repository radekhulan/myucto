<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Http\IsoDate;

final class EpoFormPeriods
{
    public const DPPO_FIRST_START = '2021-01-01';
    /** Řádné přiznání (typ A) končí o den dřív než ostatní typy. */
    public const DPPO_LAST_START_REGULAR = '2025-12-30';
    public const DPPO_LAST_START_OTHER = '2025-12-31';
    /** @var list<int> */
    public const DPFO_YEARS = [2024, 2025];

    /** @return 'dppdp9'|'dppd10'|null */
    public static function dppoFormCode(string $startsOn, string $returnType = 'A', ?string $endsOn = null): ?string
    {
        if (!IsoDate::isValid($startsOn) || ($endsOn !== null && (!IsoDate::isValid($endsOn) || $endsOn < $startsOn))) {
            return null;
        }

        $regularPeriod = strtoupper($returnType) === 'A';
        $latestDppdp9 = $regularPeriod ? self::DPPO_LAST_START_REGULAR : self::DPPO_LAST_START_OTHER;
        if ($startsOn >= self::DPPO_FIRST_START && $startsOn <= $latestDppdp9) {
            return 'dppdp9';
        }
        if (str_starts_with($startsOn, '2026-')) {
            return 'dppd10';
        }
        if (str_starts_with($startsOn, '2027-')) {
            $partOfPeriod = $endsOn === null ? !$regularPeriod : $endsOn < (new \DateTimeImmutable($startsOn))->modify('+1 year -1 day')->format('Y-m-d');
            return $partOfPeriod ? 'dppd10' : null;
        }
        return null;
    }

    public static function dppoAcceptsStart(string $startsOn, string $returnType = 'A', ?string $endsOn = null): bool
    {
        return self::dppoFormCode($startsOn, $returnType, $endsOn) !== null;
    }

    public static function dpfoAcceptsYear(int $year): bool
    {
        return in_array($year, self::DPFO_YEARS, true);
    }

    public static function dppoUnsupportedWarning(string $startsOn): string
    {
        if (!IsoDate::isValid($startsOn)) {
            return 'Pro výběr struktury EPO pro DPPO chybí platné datum začátku období.';
        }
        if ($startsOn < self::DPPO_FIRST_START) {
            return 'Zveřejněná struktura EPO pro DPPO přijímá jen období začínající od '
                . self::czDate(self::DPPO_FIRST_START) . '. Přiznání za období od ' . self::czDate($startsOn)
                . ' se podává na starším vzoru tiskopisu, který MyÚčto negeneruje. Vyplňte ho přímo '
                . 'v aplikaci EPO podle výpočtu z MyÚčta.';
        }
        return 'Pro přiznání k DPPO za období od ' . self::czDate($startsOn)
            . ' není dostupná odpovídající podporovaná struktura EPO.';
    }

    public static function dpfoUnsupportedWarning(int $year): string
    {
        if ($year < min(self::DPFO_YEARS)) {
            return 'Zveřejněná struktura EPO pro DPFO přijímá jen roky ' . implode(' a ', self::DPFO_YEARS)
                . '. Přiznání za rok ' . $year . ' se podává na starším vzoru tiskopisu, který MyÚčto negeneruje. '
                . 'Vyplňte ho přímo v aplikaci EPO podle výpočtu z MyÚčta.';
        }
        return 'Zveřejněná struktura EPO pro DPFO přijímá jen roky ' . implode(' a ', self::DPFO_YEARS)
            . '. Přiznání za rok ' . $year . ' EPO zatím odmítne. Finanční správa vydává novou verzi obvykle '
            . 'na začátku roku, do té doby lze přiznání vyplnit přímo v aplikaci EPO podle výpočtu z MyÚčta.';
    }

    private static function czDate(string $iso): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $iso));
        return $d . '. ' . $m . '. ' . $y;
    }
}
