<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Import\Takeover;

use MyInvoice\Service\Payroll\Import\Jmhz\JmhzReportLookup;
use MyInvoice\Service\Payroll\Import\Registration\RegistrationImportLookup;
use MyInvoice\Service\Payroll\Migration\PayrollMigrationReferenceTotals;
use MyInvoice\Service\Payroll\Migration\PayrollMigrationReferenceTotalsWriter;
use MyInvoice\Service\Payroll\Migration\PayrollMigrationTakeoverFacts;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverPersonLookup;

/**
 * Převzaté mzdy ze sestavy Money S3 „Vyúčtování mezd" (zdroj `money_s3`).
 *
 * Skládá TÝŽ tvar jako tabulkový import ({@see TakeoverTabularImportService}):
 * {@see PayrollMigrationReferenceTotals} s {@see PayrollMigrationTakeoverFacts},
 * jeden řádek = pracovní vztah × měsíc. Platnost měsíce tedy dál hlídají jejich
 * konstruktory a zapisuje {@see PayrollMigrationReferenceTotalsWriter}.
 *
 * ── Mapování polí sestavy (podle kódu pole) ────────────────────────────────
 * Pracovní poměr (Mzda pracovního poměru - souhrn):
 *  - 300 hrubá mzda, 400 / 420 vyměřovací základ sociálního / zdravotního
 *    pojištění, 405 sociální pojištění zaměstnance PO SLEVĚ (skutečně sražené,
 *    jako `KcSoc` u PAMICA; hlášení JMHZ nese pojistné před slevou pracujícího
 *    důchodce), 407 sociální pojištění zaměstnavatele po slevě (Money ho u osoby
 *    nezaokrouhluje; jako u PAMICA se bere, jak je, sestava ho stejně porovnává
 *    jen v úhrnu firmy), 423 / 425 zdravotní pojištění zaměstnance / zaměstnavatele,
 *  - 106 / 107 odpracované dny / hodiny (Money do nich počítá i placený svátek),
 *  - 2006 kód ELDP (první znak = druh činnosti), 2002 / 2003 začátek poměru
 *    a vstup do zaměstnání (párování vztahu), 108 dny nepřítomnosti.
 * Osoba (Vyúčtování - souhrn, za všechny její poměry):
 *  - 1000 čistá mzda, 1007 srážky, 1010 vyúčtování (k výplatě po srážkách
 *    a vyplacené záloze), 583 daň po slevách a daňovém zvýhodnění (záporná je
 *    bonus, záloha na daň je proto nejméně nula), 584 daňový bonus,
 *    655 + 705 + 755 srážková daň (dohody, ostatní, podíly).
 *
 * ── Co sestava NEMÁ ─────────────────────────────────────────────────────────
 *  - Období: zadá ho uživatel, jinak se vezme z názvu souboru (`10-2026`).
 *  - Trvání a druh vztahu: z `payroll_employments`, stejně jako tabulkový import.
 *  - Dny účasti na pojištění: účast dokládá kód ELDP nebo nenulový vyměřovací
 *    základ (stejné pravidlo jako u hlášení JMHZ); dny jsou trvání vztahu
 *    v měsíci podle evidence.
 *  - Vyloučené doby: druh nepřítomnosti sestava nenese, zapíše se nula
 *    a měsíc s nepřítomností se v náhledu ohlásí k ověření.
 *  - Výplatní termín: zůstane prázdný.
 *
 * ── Kdy se měsíc nepřevezme ─────────────────────────────────────────────────
 * Stejně jako u importu hlášení JMHZ: měsíc od období, od kterého mzdy počítá
 * MyÚčto, a měsíc vztahu převzatý už z jiného zdroje (převzetí by se sečetlo).
 * Takový měsíc náhled ukáže jako přeskočený s důvodem; nespárovaná osoba nebo
 * vztah je chyba, která zápis zastaví, stejně jako vadný řádek tabulky.
 */
final class MoneyS3PayrollStatementImport
{
    public const SOURCE = 'money_s3';

    public function __construct(
        private readonly MoneyS3PayrollStatementReader $reader,
        private readonly PayrollTakeoverPersonLookup $people,
        private readonly RegistrationImportLookup $lookup,
        private readonly JmhzReportLookup $takeoverLookup,
    ) {}

    /**
     * @return array{
     *   format:string,period:string,row_count:int,
     *   errors:list<array{row_number:int,error_code:string,field_name:?string,error_message:string}>,
     *   warnings:list<array{row_number:int,message:string}>,
     *   skipped:list<array{period:?string,label:string,reason:string}>,
     *   totals:list<PayrollMigrationReferenceTotals>,
     *   names:array<int|string,string>
     * }
     */
    public function prepare(int $supplierId, string $content, string $sourceName, ?string $period): array
    {
        $statement = $this->reader->read($content);
        $period = self::period($period, $sourceName);
        $errors = [];
        $warnings = [];
        $skipped = [];
        $totals = [];
        $names = [];

        if ($statement['accounting_year'] !== null && $statement['accounting_year'] !== (int) substr($period, 0, 4)) {
            $warnings[] = ['row_number' => 0, 'message' => sprintf(
                'Sestava je z účetního roku %d, ale importuje se jako období %s. Zkontrolujte zvolený měsíc.',
                $statement['accounting_year'],
                $period,
            )];
        }

        $parsedGross = 0;
        $relationCount = 0;
        foreach ($statement['people'] as $person) {
            foreach ($person['employments'] as $employment) {
                $relationCount++;
                try {
                    $parsedGross += self::minor($employment, '300');
                } catch (\InvalidArgumentException) {
                    // Vadnou částku ohlásí sestavení řádku níže.
                }
            }
        }
        $footerGross = $statement['footer_gross'];
        if ($footerGross !== null && $footerGross !== '') {
            $expected = self::minor(['300' => $footerGross], '300');
            if ($expected !== $parsedGross) {
                $errors[] = self::error(0, 'statement_incomplete', sprintf(
                    'Součet hrubých mezd zaměstnanců (%s Kč) nesedí s úhrnem sestavy (%s Kč). Sestava je neúplná '
                        . 'nebo poškozená; vyexportujte ji z Money znovu celou.',
                    self::crowns($parsedGross),
                    self::crowns($expected),
                ));
            }
        }

        $start = $this->takeoverLookup->moduleStartPeriod($supplierId);
        $start = $start === null ? null : substr($start, 0, 7);
        $sources = [];
        foreach ($statement['people'] as $person) {
            $position = $person['position'];
            $label = self::label($person['employee']);
            if ($person['employments'] === []) {
                continue;
            }
            $employeeId = $this->people->employeeId(
                $supplierId,
                self::nullable($person['employee']['10'] ?? null),
                self::nullable($person['employee']['97'] ?? null),
                self::nullable($person['employee']['3'] ?? null),
                self::nullable($person['employee']['2'] ?? null),
                self::date($person['employee']['9'] ?? null),
            );
            if ($employeeId === null) {
                $errors[] = self::error($position, 'person_unmatched', sprintf(
                    'Osoba %s v této firmě není (hledá se podle rodného čísla, OIČ a jména s datem narození). '
                        . 'Založte ji v Mzdy → Zaměstnanci, nebo ji naimportujte z registrací.',
                    $label,
                ));
                continue;
            }
            $name = $this->lookup->employeeName($supplierId, $employeeId) ?? $label;
            $candidates = self::overlapping($this->lookup->employments($supplierId, $employeeId), $period);
            if (count($person['employments']) > 1) {
                $warnings[] = ['row_number' => $position, 'message' => sprintf(
                    'Osoba %s má v sestavě %d pracovní poměry. Čistou mzdu, srážky, daň a výplatu sestava vede jen '
                        . 'za osobu; převezmou se u prvního poměru.',
                    $label,
                    count($person['employments']),
                )];
            }
            $used = [];
            foreach ($person['employments'] as $index => $employment) {
                $match = self::matchEmployment($candidates, $employment, count($person['employments']), $used);
                if ($match === null) {
                    $errors[] = self::error($position, 'employment_unmatched', sprintf(
                        'Pracovní poměr osoby %s se začátkem %s nemá v evidenci odpovídající vztah trvající v období %s.',
                        $label,
                        ($employment['2002'] ?? '') !== '' ? $employment['2002'] : '(neuveden)',
                        $period,
                    ));
                    continue;
                }
                $used[$match['id']] = true;
                $relationLabel = $match['code'] !== '' ? $name . ' · ' . $match['code'] : $name;
                if ($start !== null && $period >= $start) {
                    $skipped[] = ['period' => $period, 'label' => $relationLabel,
                        'reason' => "Měsíce od {$start} počítá MyÚčto, převzaté mzdy se za ně nezapisují."];
                    continue;
                }
                $sources[$match['id']] ??= $this->takeoverLookup->takeoverSources($supplierId, $match['id']);
                $other = array_values(array_diff($sources[$match['id']][$period] ?? [], [self::SOURCE]));
                if ($other !== []) {
                    $skipped[] = ['period' => $period, 'label' => $relationLabel,
                        'reason' => "Měsíc je u vztahu už převzatý ze zdroje „{$other[0]}“; převzetí ze sestavy "
                            . 'Money by se k němu přičetlo.'];
                    continue;
                }
                try {
                    $totals[] = self::total($period, $employeeId, $match, $employment, $index === 0 ? $person['statement'] : null);
                    $absence = self::decimal($employment, '108');
                } catch (\InvalidArgumentException $e) {
                    $errors[] = self::error($position, 'row_validation_failed', $label . ': ' . $e->getMessage());
                    continue;
                }
                $names[(string) $employeeId] = $name;
                if ($absence > 0) {
                    $warnings[] = ['row_number' => $position, 'message' => sprintf(
                        '%s: v měsíci je %s dnů nepřítomnosti. Sestava nenese jejich druh, vyloučené doby pro '
                            . 'evidenční list se proto zapíší jako nula; ověřte je a případně opravte ručním zadáním.',
                        $relationLabel,
                        rtrim(rtrim(number_format($absence, 2, ',', ''), '0'), ','),
                    )];
                }
            }
        }

        return [
            'format' => $statement['format'],
            'period' => $period,
            'row_count' => $relationCount,
            'errors' => $errors,
            'warnings' => $warnings,
            'skipped' => $skipped,
            'totals' => $totals,
            'names' => $names,
        ];
    }

    /**
     * Mzdové období sestavy: zadané uživatelem, jinak z názvu souboru
     * (`Vyúčtování mezd_10-2026.xml`, `mzdy 2026-10.csv`).
     */
    public static function period(?string $explicit, string $sourceName): string
    {
        $explicit = trim((string) $explicit);
        if ($explicit !== '') {
            if (preg_match('/^([0-9]{4})-(0[1-9]|1[0-2])$/D', $explicit) !== 1) {
                throw new \InvalidArgumentException('Období sestavy musí být ve tvaru YYYY-MM.');
            }
            $year = (int) substr($explicit, 0, 4);
            if ($year < 2000 || $year > 2200) {
                throw new \InvalidArgumentException('Rok převzaté mzdy není platný.');
            }

            return $explicit;
        }
        $name = basename(str_replace('\\', '/', $sourceName));
        if (preg_match('/(?<![0-9])(0?[1-9]|1[0-2])[-_.\/ ](20[0-9]{2})(?![0-9])/', $name, $match) === 1) {
            return sprintf('%04d-%02d', (int) $match[2], (int) $match[1]);
        }
        if (preg_match('/(?<![0-9])(20[0-9]{2})[-_.](0[1-9]|1[0-2])(?![0-9])/', $name, $match) === 1) {
            return sprintf('%04d-%02d', (int) $match[1], (int) $match[2]);
        }
        throw new \InvalidArgumentException(
            'Sestava Money „Vyúčtování mezd" nenese mzdové období a nejde ho poznat ani z názvu souboru. '
                . 'Zadejte měsíc sestavy.',
        );
    }

    /**
     * @param array<string,mixed> $employment vztah z evidence
     * @param array<int,string> $source pracovní poměr ze sestavy
     * @param array<int,string>|null $statement vyúčtování osoby; `null` u dalšího poměru téže osoby
     */
    private static function total(
        string $period,
        int $employeeId,
        array $employment,
        array $source,
        ?array $statement,
    ): PayrollMigrationReferenceTotals {
        $statement ??= [];
        $socialBase = self::minor($source, '400');
        $eldpCode = trim($source['2006'] ?? '');
        $participates = $eldpCode !== '' || $socialBase > 0;
        $start = $employment['actual_start_date'] ?? $employment['start_date'];
        $activity = preg_match('/^[0-9A-Z]/', $eldpCode) === 1 ? $eldpCode[0] : null;
        $workedDays = self::decimal($source, '106');
        $workedHours = self::decimal($source, '107');

        $facts = new PayrollMigrationTakeoverFacts(
            relationshipStartDate: $start,
            relationshipEndDate: $employment['end_date'],
            relationType: $employment['relation_type'],
            activityCode: $activity,
            pensionParticipation: $participates,
            insuranceDays: $participates ? self::spanDays($start, $employment['end_date'], $period) : 0,
            excludedDays: 0,
            workedDaysHundredths: max(0, (int) round($workedDays * 100)),
            workedMinutes: max(0, (int) round($workedHours * 60)),
            deductionsMinor: max(0, self::minor($statement, '1007')),
            netPayableMinor: self::minor($statement, '1010'),
        );

        return new PayrollMigrationReferenceTotals(
            $period,
            'employee:' . $employeeId,
            'employment:' . $employment['id'],
            $employeeId,
            (int) $employment['id'],
            self::minor($source, '300'),
            self::minor($statement, '1000'),
            $socialBase,
            self::minor($source, '420'),
            self::minor($source, '405'),
            self::minor($source, '423'),
            self::minor($source, '407'),
            self::minor($source, '425'),
            max(0, self::minor($statement, '583')),
            self::minor($statement, '655') + self::minor($statement, '705') + self::minor($statement, '755'),
            self::minor($statement, '584'),
            $facts,
        );
    }

    /**
     * Vztah z evidence k poměru ze sestavy. Sestava číslo poměru nenese, proto
     * rozhoduje začátek poměru (nebo vstup do zaměstnání); bez shody jen tehdy,
     * když má osoba v sestavě jediný poměr a v evidenci jediný vztah trvající
     * v období.
     *
     * @param list<array<string,mixed>> $candidates
     * @param array<int,string> $source
     * @param array<int,bool> $used
     * @return array<string,mixed>|null
     */
    private static function matchEmployment(array $candidates, array $source, int $sourceCount, array $used): ?array
    {
        $free = array_values(array_filter($candidates, static fn (array $row): bool => !isset($used[$row['id']])));
        $dates = array_filter([self::date($source['2002'] ?? null), self::date($source['2003'] ?? null)]);
        $byDate = array_values(array_filter($free, static function (array $row) use ($dates): bool {
            return in_array($row['actual_start_date'], $dates, true) || in_array($row['start_date'], $dates, true);
        }));
        if (count($byDate) === 1) {
            return $byDate[0];
        }
        if ($byDate === [] && $sourceCount === 1 && count($free) === 1) {
            return $free[0];
        }

        return null;
    }

    /**
     * Vztahy, které v období trvaly (bez rozpracovaných a stornovaných).
     *
     * @param list<array<string,mixed>> $employments
     * @return list<array<string,mixed>>
     */
    private static function overlapping(array $employments, string $period): array
    {
        $monthStart = $period . '-01';
        $monthEnd = date('Y-m-t', (int) strtotime($monthStart));

        return array_values(array_filter($employments, static function (array $row) use ($monthStart, $monthEnd): bool {
            $start = $row['actual_start_date'] ?? $row['start_date'];
            return in_array($row['status'], ['active', 'ended'], true)
                && ($start === null || $start <= $monthEnd)
                && ($row['end_date'] === null || $row['end_date'] >= $monthStart);
        }));
    }

    /** Dny trvání vztahu v měsíci období. */
    private static function spanDays(?string $start, ?string $end, string $period): int
    {
        $monthStart = $period . '-01';
        $monthEnd = date('Y-m-t', (int) strtotime($monthStart));
        $from = $start !== null && $start > $monthStart ? $start : $monthStart;
        $to = $end !== null && $end < $monthEnd ? $end : $monthEnd;
        if ($from > $to) {
            return 0;
        }

        return min(31, (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1);
    }

    /**
     * Částka pole v haléřích. Money píše desetinnou tečku a u pojistného
     * zaměstnavatele i tři desetinná místa (`8167.632`); zaokrouhluje se jednou,
     * na haléře.
     *
     * @param array<int,string> $record
     */
    private static function minor(array $record, string $code): int
    {
        $value = str_replace([' ', "\u{00A0}"], '', trim($record[$code] ?? ''));
        if ($value === '') {
            return 0;
        }
        if (preg_match('/^-?[0-9]{1,13}([.,][0-9]{1,6})?$/D', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('Pole %s sestavy není částka („%s").', $code, $value));
        }

        return (int) round((float) str_replace(',', '.', $value) * 100);
    }

    /** @param array<int,string> $record */
    private static function decimal(array $record, string $code): float
    {
        $value = str_replace(',', '.', trim($record[$code] ?? ''));
        if ($value === '') {
            return 0.0;
        }
        if (preg_match('/^[0-9]{1,6}(\.[0-9]{1,4})?$/D', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('Pole %s sestavy není nezáporné číslo („%s").', $code, $value));
        }

        return (float) $value;
    }

    /** `dd.mm.yyyy` → `YYYY-MM-DD`; jiný tvar nebo prázdno = `null`. */
    private static function date(?string $value): ?string
    {
        $value = trim((string) $value);
        $date = \DateTimeImmutable::createFromFormat('!d.m.Y', $value);
        if (!$date instanceof \DateTimeImmutable || $date->format('d.m.Y') !== $value) {
            return null;
        }

        return $date->format('Y-m-d');
    }

    private static function nullable(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @param array<int,string> $employee */
    private static function label(array $employee): string
    {
        $name = trim(($employee['3'] ?? '') . ' ' . ($employee['2'] ?? ''));
        $number = trim($employee['1'] ?? '');

        return '„' . ($name !== '' ? $name : 'bez jména') . '"' . ($number !== '' ? " (os. č. {$number})" : '');
    }

    private static function crowns(int $minor): string
    {
        return number_format($minor / 100, 2, ',', ' ');
    }

    /** @return array{row_number:int,error_code:string,field_name:?string,error_message:string} */
    private static function error(int $row, string $code, string $message): array
    {
        return ['row_number' => $row, 'error_code' => $code, 'field_name' => null, 'error_message' => $message];
    }
}
