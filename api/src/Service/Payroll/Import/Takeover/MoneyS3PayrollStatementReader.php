<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Import\Takeover;

use MyInvoice\Service\Payroll\Import\Attendance\AttendanceCp1250;

/**
 * Čtení tiskové sestavy Money S3 „Vyúčtování mezd" (Id `VYUCTON`) exportované
 * jako XML nebo CSV.
 *
 * ── Proč sestava ────────────────────────────────────────────────────────────
 * Mzdy osob vede Money v šifrované databázi agendy, takže převod ze zálohy
 * bere jen firemní úhrny z deníku. Sestava „Vyúčtování mezd" je jediný běžně
 * dostupný export, který nese úhrny PO ZAMĚSTNANCÍCH a jejich pracovních
 * poměrech za měsíc.
 *
 * ── Tvar sestavy ────────────────────────────────────────────────────────────
 * Money skládá sestavu jako opakované skupiny sourozenců, ne jako vnořené
 * záznamy: kontejner `Detail1` (Středisko) nese za sebou `Header` střediska,
 * kontejner zaměstnanců a sumaci střediska; kontejner zaměstnanců nese za sebou
 * `Header` osoby, `Detail1` (Pracovní poměry) a `Detail2` (Vyúčtování) další
 * osoby atd. Každý `Header` proto otevírá nový záznam a následující sourozenci
 * patří k němu.
 *
 * Pole jsou prvky `<_NNNN Name="popis">hodnota</_NNNN>`. Kód pole je v názvu
 * prvku a čte se podle něj; popis je jen pro lidi. CSV je plochý opis téhož:
 * řádek `cesta;0;popisy…` je hlavička sekce a `cesta;1;hodnoty…` její záznam.
 * Kódy v CSV nejsou, proto se sloupce najdou podle popisů z tabulek níže —
 * jsou to přesné popisy, které Money dává týmž kódům v XML, takže oba formáty
 * dávají tytéž záznamy.
 *
 * Období sestava nenese (pole Měsíc a Rok osoby Money v exportu nevyplňuje);
 * určuje ho volající.
 */
final class MoneyS3PayrollStatementReader
{
    public const REPORT_ID = 'VYUCTON';

    /** Cesty sekcí v CSV. */
    private const CSV_CENTRE = 'Detail 1 - Header';
    private const CSV_EMPLOYEE = 'Detail 1 - Detail 1 - Header';
    private const CSV_EMPLOYMENT = 'Detail 1 - Detail 1 - Detail 1 - Detail 2 - Header';
    private const CSV_STATEMENT = 'Detail 1 - Detail 1 - Detail 2 - Detail 2 - Header';
    private const CSV_FOOTER = 'Footer';

    /** Hlavička střediska. */
    public const CENTRE_FIELDS = [
        '2100' => 'Středisko - zkratka',
        '40023' => 'Účetní rok',
    ];

    /** Titul zaměstnance - osobní údaje. */
    public const EMPLOYEE_FIELDS = [
        '1' => 'Osobní číslo',
        '2' => 'Příjmení',
        '3' => 'Jméno',
        '9' => 'Datum narození',
        '10' => 'Rodné číslo',
        '97' => 'OIČ (IK MPSV)',
    ];

    /** Mzda pracovního poměru - souhrn (jeden záznam = jeden pracovní poměr). */
    public const EMPLOYMENT_FIELDS = [
        '2000' => 'Pracovní poměr - popis',
        '2001' => 'Pracovní poměr - druh',
        '2002' => 'Datum začátku prac. poměru',
        '2003' => 'Datum vstupu do zaměstnání',
        '2004' => 'Datum ukončení',
        '2006' => 'Kód ELDP',
        '300' => 'Hrubá mzda',
        '400' => 'Soc. poj. - vyměřovací základ',
        '405' => 'Soc. poj. - zaměstnanec - po sl.',
        '407' => 'Soc. poj. - zaměstnav. - částka po sl.',
        '420' => 'Zdr. poj. - vyměřovací základ',
        '423' => 'Zdr. poj. - zaměstnanec - částka',
        '425' => 'Zdr. poj. - zaměstnavatel - částka',
        '104' => 'Pracovních dnů',
        '106' => 'Odpracovaných dnů',
        '107' => 'Odpracovaných hodin',
        '108' => 'Nepřítomnosti - celkem dnů',
    ];

    /** Vyúčtování - souhrn (jeden záznam = jedna osoba za všechny její poměry). */
    public const STATEMENT_FIELDS = [
        '300' => 'Hrubá mzda - celkem',
        '1000' => 'Čistá mzda',
        '1006' => 'Záloha',
        '1007' => 'Srážky',
        '1010' => 'Vyúčtování',
        '583' => 'DZ - Daň po slevách a daň. zvýh.',
        '584' => 'DZ - Daňový bonus',
        '655' => 'DSD - Srážková daň',
        '705' => 'DSO - Srážková daň',
        '755' => 'DSP - Srážková daň',
    ];

    /** Závěr vyúčtování mezd (úhrn za firmu). */
    public const FOOTER_FIELDS = [
        '300' => 'Hrubá mzda',
    ];

    /**
     * Pozná sestavu podle obsahu, ne podle přípony: XML s kořenem
     * `REPORT Id="VYUCTON"`, nebo CSV, jehož sekce mají cesty sestavy.
     */
    public static function isStatement(string $content): bool
    {
        $head = substr(self::stripBom($content), 0, 4096);
        if (preg_match('/^\s*(<\?xml[^>]*\?>\s*)?<REPORT\b[^>]*\bId\s*=\s*"' . self::REPORT_ID . '"/', $head) === 1) {
            return true;
        }

        return str_starts_with($head, self::CSV_CENTRE . ';0;')
            && str_contains($content, "\n" . self::CSV_EMPLOYMENT . ';0;')
            && str_contains($content, "\n" . self::CSV_STATEMENT . ';0;');
    }

    /**
     * @return array{
     *   format:'xml'|'csv',
     *   accounting_year:?int,
     *   footer_gross:?string,
     *   people:list<array{
     *     position:int,
     *     centre:?string,
     *     employee:array<int,string>,
     *     employments:list<array<int,string>>,
     *     statement:?array<int,string>
     *   }>
     * }
     */
    public function read(string $content): array
    {
        $content = self::stripBom($content);
        if (str_contains($content, "\0")) {
            throw new \InvalidArgumentException('Soubor obsahuje nepovolené binární znaky.');
        }
        $trimmed = ltrim($content);

        return str_starts_with($trimmed, '<') ? $this->readXml($trimmed) : $this->readCsv($content);
    }

    /** @return array{format:'xml',accounting_year:?int,footer_gross:?string,people:list<array<string,mixed>>} */
    private function readXml(string $content): array
    {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $content) === 1) {
            throw new \InvalidArgumentException('Sestava Money nesmí obsahovat DTD.');
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($content, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $document->documentElement;
        if (!$loaded || $root === null || $root->nodeName !== 'REPORT' || $root->getAttribute('Id') !== self::REPORT_ID) {
            throw new \InvalidArgumentException('Soubor není sestava Money S3 „Vyúčtování mezd" (REPORT Id="VYUCTON").');
        }

        $people = [];
        $accountingYear = null;
        $footerGross = null;
        foreach (self::elements($root) as $node) {
            if ($node->nodeName === 'Footer') {
                $footerGross = self::fields($node, self::FOOTER_FIELDS)['300'] ?? null;
                continue;
            }
            if ($node->nodeName !== 'Detail1') {
                continue;
            }
            // Středisko: Header střediska, kontejner zaměstnanců, sumace — opakovaně.
            $centre = null;
            foreach (self::elements($node) as $part) {
                if ($part->nodeName === 'Header') {
                    $header = self::fields($part, self::CENTRE_FIELDS);
                    $centre = $header['2100'] ?? null;
                    $accountingYear ??= self::year($header['40023'] ?? null);
                    continue;
                }
                if ($part->nodeName !== 'Detail1') {
                    continue;
                }
                $person = null;
                foreach (self::elements($part) as $item) {
                    if ($item->nodeName === 'Header') {
                        if ($person !== null) {
                            $people[] = $person;
                        }
                        $person = [
                            'position' => count($people) + 1,
                            'centre' => $centre,
                            'employee' => self::fields($item, self::EMPLOYEE_FIELDS),
                            'employments' => [],
                            'statement' => null,
                        ];
                        continue;
                    }
                    if ($person === null) {
                        continue;
                    }
                    if ($item->nodeName === 'Detail1') {
                        foreach (self::elements($item) as $summary) {
                            $summaryHeader = $summary->nodeName === 'Detail2' ? self::firstHeader($summary) : null;
                            if ($summaryHeader !== null) {
                                $person['employments'][] = self::fields($summaryHeader, self::EMPLOYMENT_FIELDS);
                            }
                        }
                    } elseif ($item->nodeName === 'Detail2') {
                        foreach (self::elements($item) as $summary) {
                            $summaryHeader = $summary->nodeName === 'Detail2' ? self::firstHeader($summary) : null;
                            if ($summaryHeader !== null && $person['statement'] === null) {
                                $person['statement'] = self::fields($summaryHeader, self::STATEMENT_FIELDS);
                            }
                        }
                    }
                }
                if ($person !== null) {
                    $people[] = $person;
                }
            }
        }

        return [
            'format' => 'xml',
            'accounting_year' => $accountingYear,
            'footer_gross' => $footerGross,
            'people' => $people,
        ];
    }

    /** @return array{format:'csv',accounting_year:?int,footer_gross:?string,people:list<array<string,mixed>>} */
    private function readCsv(string $content): array
    {
        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = AttendanceCp1250::toUtf8($content);
            if ($converted === null) {
                throw new \InvalidArgumentException('Sestava Money není v kódování UTF-8 ani Windows-1250.');
            }
            $content = $converted;
        }
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];

        $columns = [];
        $people = [];
        $person = null;
        $centre = null;
        $accountingYear = null;
        $footerGross = null;
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ';', '"', '');
            $section = (string) ($cells[0] ?? '');
            $kind = (string) ($cells[1] ?? '');
            $values = array_map(static fn (?string $cell): string => (string) $cell, array_slice($cells, 2));
            if ($kind === '0') {
                $columns[$section] = $values;
                continue;
            }
            if ($kind !== '1') {
                continue;
            }
            $fields = match ($section) {
                self::CSV_CENTRE => self::CENTRE_FIELDS,
                self::CSV_EMPLOYEE => self::EMPLOYEE_FIELDS,
                self::CSV_EMPLOYMENT => self::EMPLOYMENT_FIELDS,
                self::CSV_STATEMENT => self::STATEMENT_FIELDS,
                self::CSV_FOOTER => self::FOOTER_FIELDS,
                default => null,
            };
            if ($fields === null) {
                continue;
            }
            if (!isset($columns[$section])) {
                throw new \InvalidArgumentException(sprintf(
                    'Řádek %d sestavy Money nemá před sebou hlavičku sekce „%s".',
                    $index + 1,
                    $section,
                ));
            }
            $record = self::csvFields($columns[$section], $values, $fields, $section);
            switch ($section) {
                case self::CSV_CENTRE:
                    $centre = $record['2100'] ?? null;
                    $accountingYear ??= self::year($record['40023'] ?? null);
                    break;
                case self::CSV_EMPLOYEE:
                    if ($person !== null) {
                        $people[] = $person;
                    }
                    $person = [
                        'position' => count($people) + 1,
                        'centre' => $centre,
                        'employee' => $record,
                        'employments' => [],
                        'statement' => null,
                    ];
                    break;
                case self::CSV_EMPLOYMENT:
                    if ($person !== null) {
                        $person['employments'][] = $record;
                    }
                    break;
                case self::CSV_STATEMENT:
                    if ($person !== null && $person['statement'] === null) {
                        $person['statement'] = $record;
                    }
                    break;
                case self::CSV_FOOTER:
                    $footerGross = $record['300'] ?? null;
                    break;
            }
        }
        if ($person !== null) {
            $people[] = $person;
        }
        if ($people === []) {
            throw new \InvalidArgumentException('Sestava Money neobsahuje žádného zaměstnance.');
        }

        return [
            'format' => 'csv',
            'accounting_year' => $accountingYear,
            'footer_gross' => $footerGross,
            'people' => $people,
        ];
    }

    /**
     * Hodnoty záznamu CSV podle kódů: sloupec se najde podle popisu kódu
     * v hlavičce sekce.
     *
     * @param list<string> $header
     * @param list<string> $values
     * @param array<int,string> $fields kód => popis
     * @return array<int,string>
     */
    private static function csvFields(array $header, array $values, array $fields, string $section): array
    {
        $positions = array_flip(array_map(self::normalizeLabel(...), $header));
        $record = [];
        foreach ($fields as $code => $label) {
            $position = $positions[self::normalizeLabel($label)] ?? null;
            if ($position === null) {
                if (in_array($code, ['40023', '2100', '97'], true)) {
                    continue;
                }
                throw new \InvalidArgumentException(sprintf(
                    'Sestavě Money chybí v sekci „%s" sloupec „%s". Exportujte celou sestavu Vyúčtování mezd.',
                    $section,
                    $label,
                ));
            }
            $record[(string) $code] = trim($values[$position] ?? '');
        }

        return $record;
    }

    /**
     * Hodnoty listových polí prvku podle kódu (`_300` → `300`), jen ty, které
     * import potřebuje.
     *
     * @param array<int,string> $fields kód => popis
     * @return array<int,string>
     */
    private static function fields(\DOMElement $element, array $fields): array
    {
        $record = [];
        foreach (self::elements($element) as $child) {
            $name = $child->nodeName;
            if (!str_starts_with($name, '_')) {
                continue;
            }
            $code = substr($name, 1);
            if (array_key_exists($code, $fields) && !array_key_exists($code, $record)) {
                $record[$code] = trim($child->textContent);
            }
        }

        return $record;
    }

    private static function firstHeader(\DOMElement $element): ?\DOMElement
    {
        foreach (self::elements($element) as $child) {
            if ($child->nodeName === 'Header') {
                return $child;
            }
        }

        return null;
    }

    /** @return list<\DOMElement> */
    private static function elements(\DOMElement $parent): array
    {
        $result = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $result[] = $child;
            }
        }

        return $result;
    }

    private static function normalizeLabel(string $label): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($label)));
    }

    private static function year(?string $value): ?int
    {
        $value = trim((string) $value);

        return preg_match('/^[0-9]{4}$/D', $value) === 1 ? (int) $value : null;
    }

    private static function stripBom(string $content): string
    {
        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }
}
