<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Import\Attendance;

use MyInvoice\Service\Payroll\Export\PayrollInputXlsxExporter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class AttendanceReportXlsx
{
    public const MIME = PayrollInputXlsxExporter::MIME;

    /** @param array<string,mixed> $detail */
    public function export(array $detail): string
    {
        $spreadsheet = new Spreadsheet();
        $summary = $spreadsheet->getActiveSheet();
        $summary->setTitle('Souhrn');
        $counts = $detail['report']['counts'];
        $this->row($summary, 1, ['Dávka importu', $detail['batch']['id']]);
        $this->row($summary, 2, ['Období', $detail['batch']['period']]);
        $this->row($summary, 3, ['Zapsané vztahy', $counts['written']]);
        $this->row($summary, 4, ['Přeskočené osoby', $counts['skipped']]);
        $this->row($summary, 5, ['Zapsané mzdové vstupy', $counts['inputs_written']]);
        $this->row($summary, 6, ['Schváleno', $counts['approved']]);
        $this->row($summary, 7, ['Chyby a výjimky', $counts['errors']]);
        $summary->getColumnDimension('A')->setWidth(30);
        $summary->getColumnDimension('B')->setWidth(20);

        $issues = $spreadsheet->createSheet()->setTitle('Výsledek');
        $this->row($issues, 1, ['Stav', 'Osoba', 'Vztah ID', 'Datum', 'Význam', 'Podklad nebo řádek', 'Výsledek']);
        foreach ($detail['report']['entries'] as $index => $entry) {
            $this->row($issues, $index + 2, [
                match ($entry['status']) {
                    'approved' => 'Schváleno',
                    'already_approved' => 'Již schváleno',
                    'skipped' => 'Přeskočeno',
                    'warning' => 'Upozornění',
                    default => 'Výjimka',
                },
                $entry['person'], $entry['employment_id'], $entry['date'],
                $entry['meaning'], $entry['source'], $entry['message'],
            ]);
        }
        $this->columns($issues, [18, 30, 12, 14, 28, 42, 75], count($detail['report']['entries']) + 1);

        $written = $spreadsheet->createSheet()->setTitle('Zapsané podklady');
        $this->row($written, 1, ['Osoba', 'Vztah', 'Význam', 'Mzdová složka', 'Hodiny', 'Částka v haléřích', 'Podklad']);
        foreach ($detail['rows'] as $index => $row) {
            $this->row($written, $index + 2, [
                $row['employee_name'], $row['employment_code'], $row['meaning'], $row['component_code'],
                $row['hours'] !== null ? (float) $row['hours'] : null, $row['amount_minor'], $row['source'],
            ]);
        }
        $this->columns($written, [30, 18, 28, 30, 12, 20, 42], count($detail['rows']) + 1);

        $file = tempnam(sys_get_temp_dir(), 'attendance-report-');
        if ($file === false) {
            throw new \RuntimeException('Dočasný soubor protokolu docházky nelze vytvořit.');
        }
        try {
            (new Xlsx($spreadsheet))->save($file);
            $bytes = file_get_contents($file);
            if ($bytes === false) {
                throw new \RuntimeException('Protokol docházky nelze načíst.');
            }

            return $bytes;
        } finally {
            $spreadsheet->disconnectWorksheets();
            @unlink($file);
        }
    }

    /** @param list<string|int|float|null> $values */
    private function row(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $index => $value) {
            if ($value !== null) {
                $sheet->setCellValueExplicit([$index + 1, $row], $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
            }
        }
    }

    /** @param list<int> $widths */
    private function columns(Worksheet $sheet, array $widths, int $lastRow): void
    {
        foreach ($widths as $index => $width) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $sheet->getStyle('A1:G1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:G' . $lastRow);
    }
}
