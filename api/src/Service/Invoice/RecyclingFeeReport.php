<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Http\IsoDate;
use PDO;

/**
 * Souhrn recyklačních příspěvků za období podle typu a skupiny kolektivního systému
 * (podklad k hlášení kolektivnímu systému, § 73 z. 542/2020 Sb.).
 *
 * Zdrojem jsou řádky příspěvků vystavených faktur a dobropisů ({@see RecyclingFeeLines}),
 * období podle data zdanitelného plnění (`effective_tax_date`), stejně jako prodeje karet
 * ({@see \MyInvoice\Service\Stock\StockSalesReportService}). Dobropis jde vždy záporně,
 * částka v Kč přes kurz dokladu.
 */
final class RecyclingFeeReport
{
    private const SIGN = "CASE WHEN i.invoice_type = 'credit_note' THEN -1 ELSE 1 END";

    public function __construct(private readonly Connection $db) {}

    /**
     * @return array{date_from:string, date_to:string, types:list<array<string,mixed>>,
     *               categories:list<array<string,mixed>>, totals:array<string,float|int>}
     */
    public function summary(int $supplierId, string $dateFrom, string $dateTo): array
    {
        $out = [
            'date_from'  => $dateFrom,
            'date_to'    => $dateTo,
            'types'      => [],
            'categories' => [],
            'totals'     => ['sold_quantity' => 0.0, 'returned_quantity' => 0.0, 'quantity' => 0.0, 'weight_kg' => 0.0, 'amount_czk' => 0.0, 'documents' => 0],
        ];
        if (!$this->db->hasColumn('invoice_items', 'fee_type_id')) {
            return $out;
        }
        $to = (new \DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d');
        $qty = 'ABS(ii.quantity)';
        $amountCzk = "CASE WHEN cur.code = 'CZK' OR i.exchange_rate IS NULL THEN ABS(ii.total_without_vat)
                           ELSE ROUND(ABS(ii.total_without_vat) * i.exchange_rate, 2) END";
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.id AS fee_type_id, t.code, t.name, t.collective_category, t.rate_basis,
                    SUM(CASE WHEN i.invoice_type = 'credit_note' THEN 0 ELSE {$qty} END) AS sold_quantity,
                    SUM(CASE WHEN i.invoice_type = 'credit_note' THEN {$qty} ELSE 0 END) AS returned_quantity,
                    SUM(" . self::SIGN . " * {$qty} * COALESCE(ii.fee_weight_kg, 0)) AS weight_kg,
                    SUM(" . self::SIGN . " * {$amountCzk}) AS amount_czk,
                    COUNT(DISTINCT i.id) AS documents
               FROM invoices i
               JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.fee_type_id IS NOT NULL
               JOIN stock_fee_types t ON t.id = ii.fee_type_id AND t.supplier_id = i.supplier_id
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.invoice_type IN ('invoice','credit_note')
                AND i.status NOT IN ('draft','cancelled')
                AND i.effective_tax_date >= ? AND i.effective_tax_date < ?
              GROUP BY t.id, t.code, t.name, t.collective_category, t.rate_basis
              ORDER BY t.collective_category IS NULL, t.collective_category, t.name"
        );
        $stmt->execute([$supplierId, $dateFrom, $to]);
        $categories = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $row = [
                'fee_type_id'         => (int) $r['fee_type_id'],
                'code'                => (string) $r['code'],
                'name'                => (string) $r['name'],
                'collective_category' => $r['collective_category'] !== null ? (string) $r['collective_category'] : null,
                'rate_basis'          => (string) $r['rate_basis'],
                'sold_quantity'       => round((float) $r['sold_quantity'], 3),
                'returned_quantity'   => round((float) $r['returned_quantity'], 3),
                'quantity'            => round((float) $r['sold_quantity'] - (float) $r['returned_quantity'], 3),
                'weight_kg'           => round((float) $r['weight_kg'], 4),
                'amount_czk'          => round((float) $r['amount_czk'], 2),
                'documents'           => (int) $r['documents'],
            ];
            $out['types'][] = $row;
            $key = $row['collective_category'] ?? '';
            $categories[$key] ??= ['collective_category' => $row['collective_category'], 'sold_quantity' => 0.0, 'returned_quantity' => 0.0, 'quantity' => 0.0, 'weight_kg' => 0.0, 'amount_czk' => 0.0];
            foreach (['sold_quantity', 'returned_quantity', 'quantity', 'weight_kg', 'amount_czk'] as $f) {
                $categories[$key][$f] = round($categories[$key][$f] + $row[$f], $f === 'amount_czk' ? 2 : 4);
                $out['totals'][$f] = round($out['totals'][$f] + $row[$f], $f === 'amount_czk' ? 2 : 4);
            }
        }
        $out['categories'] = array_values($categories);
        // Počet dokladů celkem zvlášť: doklad se zbožím víc typů by se v součtu po typech počítal víckrát.
        $docs = $this->db->pdo()->prepare(
            "SELECT COUNT(DISTINCT i.id)
               FROM invoices i
               JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.fee_type_id IS NOT NULL
              WHERE i.supplier_id = ?
                AND i.invoice_type IN ('invoice','credit_note')
                AND i.status NOT IN ('draft','cancelled')
                AND i.effective_tax_date >= ? AND i.effective_tax_date < ?"
        );
        $docs->execute([$supplierId, $dateFrom, $to]);
        $out['totals']['documents'] = (int) $docs->fetchColumn();
        return $out;
    }

    /**
     * @param array<string,mixed> $query
     * @return array{0:string, 1:string}
     * @throws \InvalidArgumentException
     */
    public static function period(array $query, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $from = trim((string) ($query['date_from'] ?? '')) ?: $today->format('Y') . '-01-01';
        $to = trim((string) ($query['date_to'] ?? '')) ?: $today->format('Y-m-d');
        if (!IsoDate::isValid($from) || !IsoDate::isValid($to)) {
            throw new \InvalidArgumentException('Neplatné datum (formát RRRR-MM-DD).');
        }
        if ($from > $to) {
            throw new \InvalidArgumentException('Začátek období je po jeho konci.');
        }
        return [$from, $to];
    }
}
