<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Service\Export\CsvWriter;
use Slim\Psr7\Stream;

final class StockCutoffExport
{
    public function __construct(private readonly StockCutoffReport $report) {}

    public function csv(int $supplierId, string $date, ?string $fingerprint, bool $english): Stream
    {
        $file = fopen('php://temp', 'w+b');
        try {
            fwrite($file, "\xEF\xBB\xBF");
            $write = static function (array $row) use ($file): void {
                fputcsv($file, array_map(static fn ($value) => is_string($value) && !is_numeric($value) ? CsvWriter::safe($value) : $value, $row), ';', '"', '');
            };
            $write($english
                ? ['Section', 'Type', 'Evidence', 'Stock document ID', 'Stock document', 'Movement date', 'Stock line ID', 'Invoice ID',
                    'Invoice', 'Tax date from invoice', 'Invoice line ID', 'Revenue posting date', 'SKU', 'Item', 'Quantity', 'Unit',
                    'Value to review', 'Currency', 'Posting date', 'Journal entry ID', 'Journal line ID', 'Account', 'Side', 'Amount CZK',
                    'Dimensions', 'Related movements', 'Related movements count', 'Original stock line ID', 'Reversed entry ID']
                : ['Sekce', 'Druh', 'Podklad', 'ID skladového dokladu', 'Skladový doklad', 'Datum pohybu', 'ID skladového řádku', 'ID faktury',
                    'Faktura', 'DUZP dle faktury', 'ID řádku faktury', 'Datum zaúčtování výnosu', 'Kód', 'Karta', 'Množství', 'MJ',
                    'Částka k posouzení', 'Měna', 'Datum zaúčtování nákladu', 'ID zápisu', 'ID řádku deníku', 'Účet', 'Strana', 'Částka Kč',
                    'Dimenze', 'Související pohyby', 'Počet souvisejících pohybů', 'ID původního skladového řádku', 'ID stornovaného zápisu']);
            $report = $this->report->report($supplierId, $date, expectedFingerprint: $fingerprint, export: static function (string $section, array $row) use ($write): void {
                $write([
                    $section, $row['kind'] ?? $row['cost_kind'], $row['evidence'] ?? null, $row['document_id'], $row['doc_number'],
                    $row['doc_date'], $row['stock_line_id'] ?? null, $row['invoice_id'], $row['invoice_number'] ?? null,
                    $row['invoice_date'] ?? null, $row['invoice_line_id'] ?? null, $row['revenue_date'] ?? null, $row['sku'] ?? null, $row['name'] ?? null,
                    $row['quantity'] ?? null, $row['unit'] ?? null, $row['value_to_review'] ?? null, $row['currency'] ?? null,
                    $row['entry_date'] ?? null, $row['journal_entry_id'] ?? null, $row['journal_line_id'] ?? null, $row['account_code'] ?? null,
                    $row['side'] ?? null, $row['amount'] ?? null,
                    implode(', ', array_map(static fn (array $dim): string => $dim['type'] . ': ' . $dim['value'], $row['dimensions'] ?? [])),
                    implode(', ', array_map(static fn (array $ref): string => $ref['id'] . ' ' . $ref['number'] . ' ' . $ref['date'], $row['related_documents'] ?? [])),
                    $row['source_count'] ?? null, $row['original_line_id'] ?? null, $row['reverses_entry_id'] ?? null,
                ]);
            });
            $write(['starts_on', $report['starts_on']]);
            $write(['as_of', $report['as_of']]);
            $write(['exceptions_count', $report['exceptions_count']]);
            $write(['costs_count', $report['costs_count']]);
            $write(['cost_total', $report['cost_total']]);
            $write(['fingerprint', $report['fingerprint']]);
            rewind($file);
            return new Stream($file);
        } catch (\Throwable $error) {
            fclose($file);
            throw $error;
        }
    }
}
