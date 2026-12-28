<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;

/**
 * Tvar zdaňovacího období podle § 21a ZDP a odvození atributu `typ_zo` (DPPDP9).
 *
 * SSOT — dřív žila stejná úvaha jako `private` větvení uvnitř
 * {@see TaxReturnService::periodMeta()} a končila tichým fallbackem na „A"
 * (kalendářní rok) i pro období, které kalendářnímu roku vůbec neodpovídá.
 * Přiznání tak o zdaňovacím období tvrdilo nepravdu a nikdo se to nedozvěděl.
 * Klasifikace je teď zavolatelná zvenčí, takže ji vedle mety pro builder používá
 * i {@see UnsupportedCaseDetector} k tomu, aby na atypické období
 * upozornil. Finalizaci ani export to nezastaví.
 *
 * Dokumentace atributu `typ_zo` v `api/xsd/dppdp9_epo2.xsd` nese kritickou kontrolu
 * „pokud je hodnota A nebo B, nesmí být ZO delší než 1 rok".
 */
final class TaxPeriodShape
{
    /** Kalendářní rok — § 21a písm. a). */
    public const CALENDAR = 'calendar';
    /**
     * Období končící 31. 12., ale podstatně kratší než rok. Typicky první rok nově
     * vzniklého poplatníka (`typ_dapdpp` „M"), ale stejně vypadá i přechodné období
     * při návratu z hospodářského roku na kalendářní, které chce jiný typ přiznání.
     * Rozlišit je z dat samotného období nelze — proto vlastní tvar a varování.
     */
    public const SHORT_CALENDAR = 'short_calendar';
    /** Hospodářský rok — § 21a písm. b). */
    public const FISCAL = 'fiscal';
    /** Období delší než dvanáct měsíců — § 21a písm. d). */
    public const LONG = 'long';
    /** Zkrácené období, které neodpovídá ani kalendářnímu, ani hospodářskému roku. */
    public const ATYPICAL = 'atypical';
    /** Účetní období nebylo předáno — přiznání spadne na kalendářní rok. */
    public const MISSING = 'missing';

    /** Tvar období → hodnota atributu `typ_zo`. */
    private const TYP_ZO = [
        self::CALENDAR => 'A',
        // Zkrácené období končící 31. 12. je pro `typ_zo` pořád „A" (kratší než rok
        // kritickou kontrolu XSD neporušuje), ale ne tiše — detektor na něj varuje.
        self::SHORT_CALENDAR => 'A',
        self::FISCAL => 'B',
        self::LONG => 'D',
        // Atypické zkrácené období žádné písmeno § 21a nevystihuje. Posílá se
        // nejbezpečnější „A", ale NIKDY tiše — {@see UnsupportedCaseDetector}
        // na týž tvar upozorní varováním, přiznání se přesto vydá.
        self::ATYPICAL => 'A',
        self::MISSING => 'A',
    ];

    public static function classify(?string $startsOn, ?string $endsOn): string
    {
        $startsOn = substr(trim((string) $startsOn), 0, 10);
        $endsOn = substr(trim((string) $endsOn), 0, 10);
        if ($startsOn === '' || $endsOn === '') {
            return self::MISSING;
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startsOn);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $endsOn);
        if ($start === false || $end === false || $end < $start) {
            return self::MISSING;
        }
        if (FiscalCalendar::isLongerThanYear($startsOn, $endsOn)) {
            return self::LONG;
        }
        if (substr($endsOn, 5) === '12-31') {
            // Celý kalendářní rok začíná 1. ledna. Cokoli kratšího končící 31. 12. je buď
            // první rok nově vzniklého poplatníka, nebo přechodné období z hospodářského
            // roku — a to druhé chce jiný typ přiznání (§ 21a, § 38ma). Z dvojice dat je
            // od sebe nepoznáme, takže se to nezamlčí, ale ohlásí.
            return substr($startsOn, 5) === '01-01' ? self::CALENDAR : self::SHORT_CALENDAR;
        }
        if (FiscalCalendar::isFiscalYearShape($startsOn, $endsOn)) {
            return self::FISCAL;
        }

        return self::ATYPICAL;
    }

    /**
     * Období s označením `$label` může být obdobím přiznání: končí posledním dnem měsíce (jindy jen dnem před vstupem
     * do likvidace, to ví {@see FiscalCalendar::isBeforeSplit()}) a označení odpovídá
     * {@see FiscalCalendar}. Obvykle je to rok začátku, u období delšího než rok smí být i rokem konce (prodloužené první
     * období) a zkrácené první období hospodářského roku nese rok, ve kterém by celé období začalo.
     */
    public static function matchesLabel(?string $startsOn, ?string $endsOn, int $label, bool $beforeLiquidation = false): bool
    {
        $shape = self::classify($startsOn, $endsOn);
        if ($shape === self::MISSING) {
            return false;
        }
        $start = new \DateTimeImmutable((string) $startsOn);
        $end = new \DateTimeImmutable((string) $endsOn);
        if ((!$beforeLiquidation && $end->format('d') !== $end->format('t')) || $end >= $start->modify('+24 months')) {
            return false;
        }
        $year = (int) $start->format('Y');

        return FiscalPeriodKey::year($label) === $year || match ($shape) {
            self::LONG => $label === (int) $end->format('Y'),
            self::ATYPICAL => $label === $year - 1,
            default => false,
        };
    }

    /**
     * Rok, jehož sazba daně a roční konstanty platí pro zdaňovací období DPPO: řídí se PRVNÍM DNEM období (§ 21 odst. 7
     * ZDP), ne jeho označením. Od označení se liší prodloužené první období (10. 11. 2026 – 31. 12. 2027 má označení 2027)
     * a zkrácené první období hospodářského roku (1. 3. – 31. 7. 2024 s rokem od srpna má označení 2023). Hodnoty, které
     * zákon váže na konec období, odtud brát nejde: limit daru řeší {@see DppoReturnCalculator::donationCapPct()}, částky
     * slevy § 35 jsou ve všech letech stejné. Bez období platí označení.
     *
     * @param array<string,mixed>|null $period řádek účetního období (starts_on)
     */
    public static function constantsYear(?array $period, int $fiscalYear): int
    {
        $startsOn = trim((string) ($period['starts_on'] ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $startsOn) === 1 ? (int) substr($startsOn, 0, 4) : FiscalPeriodKey::year($fiscalYear);
    }

    public static function typZo(string $shape): string
    {
        return self::TYP_ZO[$shape] ?? 'A';
    }

    /**
     * `typ_zo` podle typu přiznání. U typů M a L pokyny chtějí písmeno zdaňovacího období, do něhož spadal poslední den
     * období, za které se přiznání podává, a u období delšího než dvanáct měsíců písmeno d): zkrácené období proto nese
     * B, když firma vznikla do hospodářského roku nebo z něj přechází. U B a C je to účetní rok, který vstup do likvidace
     * rozdělil; jeho konec se u části před vstupem předává v $yearEndsOn, jinak se odhadne z hranic části.
     */
    public static function typZoFor(?string $startsOn, ?string $endsOn, string $returnType, ?string $yearEndsOn = null): string
    {
        $shape = self::classify($startsOn, $endsOn);
        if (in_array($shape, [self::SHORT_CALENDAR, self::ATYPICAL], true)) {
            return match ($returnType) {
                DppoReturnType::FOUNDATION, DppoReturnType::LIQUIDATION => str_ends_with(substr((string) $endsOn, 0, 10), '-12-31') ? 'A' : 'B',
                DppoReturnType::PERIOD_CHANGE => str_ends_with(substr((string) $startsOn, 0, 10), '-01-01') ? 'A' : 'B',
                DppoReturnType::LIQUIDATION_ENTRY => str_ends_with(substr($yearEndsOn ?? (string) $endsOn, 0, 10), '-12-31')
                    || ($yearEndsOn === null && str_ends_with(substr((string) $startsOn, 0, 10), '-01-01')) ? 'A' : 'B',
                default => self::typZo($shape),
            };
        }

        return self::typZo($shape);
    }
}
