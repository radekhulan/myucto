<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Export\CsvWriter;
use Slim\Psr7\Stream;

final class StockReconciliationExport
{
    public function __construct(private readonly StockAccountingReconciliation $reports) {}

    public function csv(int $supplierId, array $period, string $date): Stream
    {
        $file = fopen('php://temp', 'w+b');
        fwrite($file, "\xEF\xBB\xBF");
        fputcsv($file, ['Verze', 'Firma ID', 'Ke dni', 'Kontrola', 'Účet', 'Datum dokladu', 'Doklad', 'Skladový doklad ID',
            'Přijatá faktura ID', 'Sklad Kč', 'Účetnictví Kč', 'Rozdíl Kč', 'Aktuální stav Kč', 'Otisk položek',
            'Sklad', 'Karta', 'Množství', 'Brutto Kč', 'Opravná položka Kč', 'Netto Kč', 'Stav opravné položky'], ';', '"', '');
        $money = static fn ($value) => $value === null ? '' : number_format((float) $value, 2, ',', '');
        $write = static function (string $kind, array $row) use ($file, $date, $supplierId, $money): void {
            fputcsv($file, [
                1, $supplierId, $date, $kind, CsvWriter::safe($row['account'] ?? $row['code'] ?? ''),
                $row['entry_date'] ?? $row['doc_date'] ?? '', CsvWriter::safe($row['document_no'] ?? $row['doc_number'] ?? ''),
                $row['document_id'] ?? $row['id'] ?? '', $row['purchase_invoice_id'] ?? '', $money($row['stock'] ?? null),
                $money($row['book'] ?? $row['balance'] ?? null), $money($row['difference'] ?? null),
                $money($row['current_stock'] ?? null), $row['review_fingerprint'] ?? '', CsvWriter::safe($row['warehouse'] ?? ''),
                CsvWriter::safe($row['sku'] ?? ''), $row['quantity'] ?? '', $money($row['gross'] ?? null),
                $money($row['correction'] ?? null), $money($row['net'] ?? null), $row['status'] ?? '',

            ], ';', '"', '');
        };
        $report = $this->reports->report($supplierId, $period, $date, export: static function (string $kind, array $row) use ($write): void {
            $write(match ($kind) {
                'missing' => 'Chybějící zápis',
                'allowance' => 'Opravná položka',
                default => 'Pořízení k prověření',
            }, $row + ['account' => $row['account_code'] ?? $row['code'] ?? '']);
        });
        foreach ($report['allowances']['accounts'] as $code => $row) {
            $write('Účty opravných položek', ['account' => $code, 'stock' => $row['register']] + $row);
        }
        $write('Celkem zásoby brutto, korekce a netto', $report['allowances']);
        foreach ($report['pending'] as $code => $amount) $write('Zůstatek pořízení', ['code' => $code, 'book' => $amount]);
        foreach ($report['analytics'] as $row) $write('Analytika', $row);
        foreach ($report['rows'] as $row) $write('Syntetika', $row);
        $total = ['review_fingerprint' => $report['review_fingerprint']];
        foreach (['stock', 'book', 'difference'] as $key) $total[$key] = array_sum(array_column($report['rows'], $key));
        $write($report['ok'] ? 'Celkem zásoby, zůstatky souhlasí' : 'Celkem zásoby, vyžaduje kontrolu', $total);
        rewind($file);
        return new Stream($file);
    }
}
