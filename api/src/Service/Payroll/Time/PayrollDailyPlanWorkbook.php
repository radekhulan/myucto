<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Time;

use MyInvoice\Support\Spreadsheet\SafeSpreadsheetReader;
use MyInvoice\Support\Spreadsheet\SpreadsheetLimitException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class PayrollDailyPlanWorkbook
{
    private const HEADERS = ['Osobní číslo', 'Datum', 'Začátek', 'Konec', 'Přestávka (min)', 'Typ', 'Poznámka'];
    private const COLUMNS = ['code', 'date', 'start', 'end', 'break_minutes', 'type', 'note'];

    /** @return list<array<string,string|int>> */
    public function read(string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > 5_000_000) {
            throw new \InvalidArgumentException('Zvolte neprázdný soubor XLSX nejvýše 5 MB.');
        }
        try {
            $reader = new SafeSpreadsheetReader(2001, count(self::HEADERS));
            $workbook = $reader->load($bytes, [SafeSpreadsheetReader::TYPE_XLSX], true);
            try {
                $calendar = $workbook->getExcelCalendar();
                $rows = $reader->matrix($workbook->getSheet(0), static function (Cell $cell) use ($calendar): string {
                    if ($cell->getDataType() === DataType::TYPE_FORMULA || $cell->getDataType() === DataType::TYPE_ERROR) {
                        return "\0";
                    }
                    $value = $cell->getValue();
                    $column = Coordinate::columnIndexFromString($cell->getColumn());
                    if ($cell->getRow() > 1 && (is_float($value) || is_int($value))) {
                        if ($column === 2 && $value >= 1 && $value <= 2_958_465 && floor($value) === (float) $value) {
                            return Date::excelToDateTimeObject($value, null, $calendar)->format('Y-m-d');
                        }
                        if (($column === 3 || $column === 4) && $value >= 0 && $value < 1) {
                            $minutes = (int) round($value * 1440);
                            if (abs($minutes - $value * 1440) < 0.00001 && $minutes < 1440) {
                                return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
                            }
                        }
                    }
                    return trim((string) $value);
                });
            } finally {
                $workbook->disconnectWorksheets();
            }
        } catch (SpreadsheetLimitException $e) {
            throw new \InvalidArgumentException($e->getMessage(), previous: $e);
        }
        if (($rows[0] ?? null) !== self::HEADERS) {
            throw new \InvalidArgumentException('Záhlaví prvního listu neodpovídá šabloně Plán a nepřítomnosti po dnech.');
        }
        $result = [];
        foreach (array_slice($rows, 1, preserve_keys: true) as $index => $cells) {
            if (array_filter($cells, static fn (string $cell): bool => $cell !== '') !== []) {
                $result[] = ['row_number' => $index + 1] + array_combine(self::COLUMNS, $cells);
            }
        }
        if ($result === []) {
            throw new \InvalidArgumentException('Soubor neobsahuje žádné směny ani nepřítomnosti.');
        }
        return $result;
    }

    public function template(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Plán a nepřítomnosti');
        $sheet->fromArray([self::HEADERS, ['ZAM-001', '2026-09-01', '08:00', '16:30', 30, 'směna', 'Ukázkový řádek']], null, 'A1', true);
        $sheet->getStyle('A1:G1')->getFont()->setBold(true);
        foreach (['A' => 17, 'B' => 14, 'C' => 13, 'D' => 13, 'E' => 20, 'F' => 21, 'G' => 43] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getStyle('A2:A2001')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->freezePane('A2');
        $notes = $spreadsheet->createSheet()->setTitle('Pokyny');
        $notes->fromArray([
            ['Každý řádek představuje jeden den pracovního vztahu. Ukázkový řádek nahraďte vlastními údaji.'],
            ['Osobní číslo zadejte jako kód pracovního vztahu, zejména má-li osoba více vztahů.'],
            ['Povolené typy: směna, dovolená, lékař, nemoc, OČR, neplacené volno, svátek.'],
            ['Směna vyžaduje časy a čistá délka se počítá po odečtu přestávky. Konec před začátkem je další den.'],
            ['U nepřítomnosti znamenají prázdné časy celý den. S časy se odečte uvedený počet minut.'],
            ['Nemoc a OČR zadejte po všech kalendářních dnech včetně dnů volna.'],
            ['Svátek je pouze potvrzení zákonného svátku. Práci ve svátek zapište v evidenci odpracovaného času.'],
        ]);
        $notes->getColumnDimension('A')->setWidth(125);

        $file = tempnam(sys_get_temp_dir(), 'daily-plan-');
        if ($file === false) {
            throw new \RuntimeException('Šablonu se nepodařilo vytvořit.');
        }
        try {
            (new Xlsx($spreadsheet))->save($file);
            $result = file_get_contents($file);
            if ($result === false) {
                throw new \RuntimeException('Šablonu se nepodařilo načíst.');
            }
            return $result;
        } finally {
            unlink($file);
            $spreadsheet->disconnectWorksheets();
        }
    }
}
