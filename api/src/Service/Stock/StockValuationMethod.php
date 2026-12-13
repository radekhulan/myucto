<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use PDO;

final class StockValuationMethod
{
    /** @return array{method:'weighted_average'|'fifo'|'mixed',fifo_from:?string} */
    public static function forSupplier(PDO $pdo, int $supplierId, string $to, ?string $from = null): array
    {
        $stmt = $pdo->prepare('SELECT stock_fifo_accounting_from FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $configured = $stmt->fetchColumn();
        return self::forDates(is_string($configured) ? $configured : null, $to, $from);
    }

    /** @return array{method:'weighted_average'|'fifo'|'mixed',fifo_from:?string} */
    public static function forDates(?string $fifoFrom, string $to, ?string $from = null): array
    {
        if ($fifoFrom === null || $fifoFrom > $to) {
            return ['method' => 'weighted_average', 'fifo_from' => null];
        }
        return ['method' => $from !== null && $from < $fifoFrom ? 'mixed' : 'fifo', 'fifo_from' => $fifoFrom];
    }

    /**
     * @param array{method:string,fifo_from:?string} $data
     * @return array{valuation_method?:array{method:string,fifo_from:?string}}
     */
    public static function field(array $data): array
    {
        return $data['method'] === 'weighted_average' ? [] : ['valuation_method' => $data];
    }

    /** @param ?array{method:string,fifo_from:?string} $data */
    public static function exportLabel(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }
        if ($data['method'] === 'weighted_average') {
            return 'Účetní ocenění: vážený průměr';
        }
        $date = (new \DateTimeImmutable((string) $data['fifo_from']))->format('d.m.Y');
        return $data['method'] === 'mixed'
            ? 'Účetní ocenění: vážený průměr, od ' . $date . ' FIFO'
            : 'Účetní ocenění: FIFO od ' . $date;
    }
}
