<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Období, která přijímají připnuté struktury EPO přiznání k dani z příjmů. Hranice jsou
 * kritické kontroly z dokumentace atributů v XSD (`api/xsd/dppdp9_epo2.xsd` u `zdobd_od`,
 * `api/xsd/dpfdp7_epo2.xsd` u `rok`). Pozdější období EPO odmítne, dokud Finanční správa
 * nevydá novou verzi struktury; po jejím připnutí se hranice posune tady.
 *
 * Jediné místo pro tuto hranici: blokace DPPO 504 ({@see Dppo504CapabilityService}) i
 * varování v XML DPPO a DPFO ({@see DppoXmlBuilder}, {@see DpfoXmlBuilder}).
 */
final class EpoFormPeriods
{
    public const DPPO_FIRST_START = '2021-01-01';
    /** Řádné přiznání (typ A) končí o den dřív než ostatní typy. */
    public const DPPO_LAST_START_REGULAR = '2025-12-30';
    public const DPPO_LAST_START_OTHER = '2025-12-31';
    /** @var list<int> */
    public const DPFO_YEARS = [2024, 2025];

    /** @param string $startsOn YYYY-MM-DD */
    public static function dppoAcceptsStart(string $startsOn, string $returnType = 'A'): bool
    {
        $latest = strtoupper($returnType) === 'A' ? self::DPPO_LAST_START_REGULAR : self::DPPO_LAST_START_OTHER;
        return $startsOn >= self::DPPO_FIRST_START && $startsOn <= $latest;
    }

    public static function dpfoAcceptsYear(int $year): bool
    {
        return in_array($year, self::DPFO_YEARS, true);
    }

    public static function dppoUnsupportedWarning(string $startsOn): string
    {
        if ($startsOn < self::DPPO_FIRST_START) {
            return 'Zveřejněná struktura EPO pro DPPO přijímá jen období začínající od '
                . self::czDate(self::DPPO_FIRST_START) . '. Přiznání za období od ' . self::czDate($startsOn)
                . ' se podává na starším vzoru tiskopisu, který MyÚčto negeneruje. Vyplňte ho přímo '
                . 'v aplikaci EPO podle výpočtu z MyÚčta.';
        }
        return 'Zveřejněná struktura EPO pro DPPO přijímá jen období začínající do '
            . self::czDate(self::DPPO_LAST_START_REGULAR) . '. Přiznání za období od ' . self::czDate($startsOn)
            . ' EPO zatím odmítne. Finanční správa vydává novou verzi obvykle na začátku roku, do té doby '
            . 'lze přiznání vyplnit přímo v aplikaci EPO podle výpočtu z MyÚčta.';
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
