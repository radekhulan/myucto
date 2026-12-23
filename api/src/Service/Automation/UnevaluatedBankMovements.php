<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Bank\BankTransactionPostingScope;
use PDO;

/**
 * Nevyhodnocené bankovní pohyby: z výpisu firmy, v otevřeném a nezamčeném období,
 * nezaúčtované, neignorované a bez jakéhokoli návrhu zaúčtování. Fronta kokpitu je
 * pro ně prázdná, i když účetně hotové nejsou.
 */
final class UnevaluatedBankMovements
{
    public function __construct(
        private readonly Connection $db,
        private readonly BankPostingService $posting,
    ) {}

    /**
     * @param list<int> $supplierIds
     * @return array<int,array{count:int,oldest:?string}>
     */
    public function countBySupplier(array $supplierIds): array
    {
        $supplierIds = array_values(array_unique(array_map('intval', $supplierIds)));
        if ($supplierIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($supplierIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT bs.supplier_id, COUNT(*) n, MIN(bt.posted_at) oldest
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id=bt.statement_id
              WHERE bs.supplier_id IN ({$marks})
                AND " . BankTransactionPostingScope::unevaluatedSql() . "
              GROUP BY bs.supplier_id"
        );
        $stmt->execute($supplierIds);
        $result = [];
        foreach ($supplierIds as $id) {
            $result[$id] = ['count' => 0, 'oldest' => null];
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['supplier_id']] = ['count' => (int) $row['n'], 'oldest' => $row['oldest'] === null ? null : (string) $row['oldest']];
        }
        return $result;
    }

    /**
     * @return array{candidates:int,posted:int,suggested:int,skipped:int}
     */
    public function evaluate(int $supplierId, ?int $userId, bool $autoPost = false, ?callable $onBatch = null): array
    {
        $report = ['candidates' => 0, 'posted' => 0, 'suggested' => 0, 'skipped' => 0];
        $lastDate = '1000-01-01';
        $lastId = 0;
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.id, bt.posted_at FROM bank_statements bs
               JOIN bank_transactions bt ON bt.statement_id = bs.id
              WHERE bs.supplier_id = ? AND (bt.posted_at > ? OR (bt.posted_at = ? AND bt.id > ?))
                AND ' . BankTransactionPostingScope::unevaluatedSql() . '
              ORDER BY bt.posted_at, bt.id LIMIT 200'
        );
        do {
            $stmt->execute([$supplierId, $lastDate, $lastDate, $lastId]);
            $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($batch as $row) {
                $lastId = (int) $row['id'];
                $lastDate = (string) $row['posted_at'];
                $result = $this->posting->handleTransaction($lastId, $userId, !$autoPost, evaluationSupplierId: $supplierId);
                ++$report['candidates'];
                ++$report[$result['action']];
            }
            if ($onBatch !== null) {
                $onBatch($report);
            }
        } while (count($batch) === 200);
        return $report;
    }
}
