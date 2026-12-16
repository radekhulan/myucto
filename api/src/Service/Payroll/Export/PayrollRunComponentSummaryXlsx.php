<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Export;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class PayrollRunComponentSummaryXlsx
{
    /** @param array<string,mixed> $summary */
    public function export(array $summary): string
    {
        $workbook = new Spreadsheet();
        $sheet = $workbook->getActiveSheet();
        $sheet->setTitle('Souhrn složek');
        $sheet->setCellValueExplicit('A1', 'Souhrn běhu ' . $summary['run_id'] . ' podle složek', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A2', 'Období ' . substr($summary['period_start'], 0, 7) . ', revize ' . $summary['revision_no'], DataType::TYPE_STRING);
        foreach (['Kód', 'Mzdová složka', 'Osoby', 'Vstupy', 'Částka Kč'] as $index => $header) {
            $sheet->setCellValueExplicit([$index + 1, 4], $header, DataType::TYPE_STRING);
        }
        $at = 5;
        foreach ($summary['items'] as $row) {
            $sheet->setCellValueExplicit([1, $at], $row['code'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $at], $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $at], $row['employee_count'], DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([4, $at], $row['input_count'], DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([5, $at++], $row['amount_minor'] / 100, DataType::TYPE_NUMERIC);
        }
        $sheet->setCellValueExplicit([1, $at], 'Celkem', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit([5, $at], $summary['total_minor'] / 100, DataType::TYPE_NUMERIC);
        $sheet->getStyle("E5:E{$at}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('A4:E4')->getFont()->setBold(true);
        $sheet->getStyle("A{$at}:E{$at}")->getFont()->setBold(true);
        $sheet->freezePane('A5');
        foreach ([24, 38, 12, 12, 18] as $index => $width) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }

        $file = tempnam(sys_get_temp_dir(), 'payroll-run-components-');
        if ($file === false) {
            throw new \RuntimeException('Nelze vytvořit dočasný soubor pro souhrn mzdových složek.');
        }
        try {
            (new Xlsx($workbook))->save($file);
            $bytes = file_get_contents($file);
            if ($bytes === false) {
                throw new \RuntimeException('Souhrn mzdových složek nelze načíst.');
            }

            return $bytes;
        } finally {
            $workbook->disconnectWorksheets();
            @unlink($file);
        }
    }
}
