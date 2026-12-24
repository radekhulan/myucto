<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Http\IsoDate;
use MyInvoice\Repository\AccountingPeriodRepository;

/**
 * Do kterého roku aplikace patří podané přiznání k DPPO: rozhoduje účetní období firmy se stejným začátkem a koncem,
 * ne rok konce období. Hospodářský rok 1. 7. 2025 – 30. 6. 2026 má v aplikaci označení 2025.
 *
 * Jediné pravidlo pro porovnání ({@see DppoReconciliationService}), převzetí
 * ({@see \MyInvoice\Service\Migration\Shared\FiledDppoImporter}) i hromadné převody.
 */
final class FiledDppoPeriod
{
    public const MISSING = 'V podaném přiznání chybí začátek nebo konec zdaňovacího období, nebo nejde o platné datum (zdobd_od, zdobd_do). Rok přiznání proto nejde určit.';
    public const REVERSED = 'V podaném přiznání končí zdaňovací období dřív, než začíná (zdobd_od, zdobd_do).';
    public const DIFFERS = 'Zdaňovací období podaného přiznání neodpovídá účetnímu období v aplikaci. Zkontrolujte soubor a data účetního období. Podané přiznání / účetní období: ';
    public const OTHER_START = 'Podané přiznání začíná jiným dnem než účetní období v aplikaci, končí stejně. Zkontrolujte den vzniku firmy a začátek účetního období. Podané přiznání / účetní období: ';
    public const UNKNOWN = 'Pro zdaňovací období podaného přiznání není v aplikaci účetní období. Nejdřív založte účetní období s těmito daty: ';

    /** @var array<int,list<array<string,mixed>>> období firem načtená touto instancí; instance žije jen po dobu jedné akce */
    private array $loaded = [];

    public function __construct(private readonly AccountingPeriodRepository $periods) {}

    /**
     * Označení roku, do kterého podání patří, a případné upozornění. Neodhaduje: nejde-li rok určit, vyhodí chybu 422.
     *
     * @return array{0:int,1:?string}
     */
    public function resolve(int $supplierId, ?string $from, ?string $to): array
    {
        if ($from === null || $to === null || !IsoDate::isValid($from) || !IsoDate::isValid($to)) {
            throw new TaxReturnException('filed_period_missing', self::MISSING, 422);
        }
        if ($to < $from) {
            throw new TaxReturnException('filed_period_missing', self::REVERSED, 422);
        }
        // Jen celý nebo zkrácený kalendářní rok má rok určený už daty; bez účetního období ho aplikace i počítá jako kalendářní.
        $calendarYear = str_ends_with($to, '-12-31') && substr($from, 0, 4) === substr($to, 0, 4) ? (int) substr($to, 0, 4) : null;
        $different = [];
        foreach ($this->loaded[$supplierId] ??= $this->periods->listForTenant($supplierId) as $period) {
            $starts = substr((string) $period['starts_on'], 0, 10);
            $ends = substr((string) $period['ends_on'], 0, 10);
            if ($starts === $from && $ends === $to) {
                return [(int) $period['fiscal_year'], null];
            }
            // Označení obsazené jiným obdobím: přiznání by se počítalo z jeho účetnictví.
            if (($starts <= $to && $ends >= $from) || (int) $period['fiscal_year'] === $calendarYear) {
                $different[$starts] = ['year' => (int) $period['fiscal_year'], 'ends' => $ends, 'range' => self::range($starts, $ends)];
            }
        }
        if ($different !== []) {
            ksort($different);
            $ranges = self::range($from, $to) . ' / ' . implode(', ', array_column($different, 'range'));
            $starts = (string) array_key_first($different);
            // Jediné dotčené období se stejným koncem a začátkem v témže roce (den vzniku proti 1. 1., první zápis převedeného
            // deníku): rok i sazba jsou jednoznačné, řídí se prvním dnem období (§ 21 odst. 7 ZDP).
            if (count($different) === 1 && $different[$starts]['ends'] === $to && substr($starts, 0, 4) === substr($from, 0, 4)) {
                return [$different[$starts]['year'], self::OTHER_START . $ranges];
            }
            throw new TaxReturnException('filed_period_differs', self::DIFFERS . $ranges, 422);
        }

        return [$calendarYear ?? throw new TaxReturnException('filed_period_unknown', self::UNKNOWN . self::range($from, $to), 422), null];
    }

    private static function range(string $from, string $to): string
    {
        return (new \DateTimeImmutable($from))->format('j. n. Y') . ' – ' . (new \DateTimeImmutable($to))->format('j. n. Y');
    }
}
