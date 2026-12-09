<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankPostingBackfill;
use MyInvoice\Service\Bank\BankTransactionPostingScope;
use PDO;

/**
 * Nevyhodnocené bankovní pohyby: z výpisu firmy, v otevřeném a nezamčeném období,
 * nezaúčtované, neignorované a bez jakéhokoli návrhu zaúčtování. Fronta kokpitu je
 * pro ně prázdná, i když účetně hotové nejsou; „Vyhodnotit" je pošle stejným enginem
 * jako import ({@see BankPostingBackfill}), pravidla jen jako návrh.
 */
final class UnevaluatedBankMovements
{
    public function __construct(
        private readonly Connection $db,
        private readonly BankPostingBackfill $backfill,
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
            "SELECT bs.supplier_id, COUNT(*) n, MIN(DATE(bt.posted_at)) oldest
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id=bt.statement_id
              WHERE bs.supplier_id IN ({$marks})
                AND bt.source='statement' AND bt.match_status <> 'ignored'
                AND " . BankTransactionPostingScope::noMigrationReviewSql('bt') . "
                AND NOT " . BankTransactionPostingScope::existsSql('bs.supplier_id', 'bt.id') . "
                AND NOT EXISTS (SELECT 1 FROM bank_posting_suggestions bps
                                 WHERE bps.supplier_id=bs.supplier_id AND bps.bank_transaction_id=bt.id
                                   AND bps.status IN ('pending','needs_input','blocked','approved','auto_posted'))
                AND EXISTS (SELECT 1 FROM accounting_periods ap
                             WHERE ap.supplier_id=bs.supplier_id AND ap.status='open'
                               AND DATE(bt.posted_at) BETWEEN ap.starts_on AND ap.ends_on)
                AND NOT EXISTS (SELECT 1 FROM accounting_supplier_settings aset
                                 WHERE aset.supplier_id=bs.supplier_id AND aset.locked_until IS NOT NULL
                                   AND DATE(bt.posted_at) <= aset.locked_until)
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
     * Vyhodnotí pohyby otevřených období: spárované platby zaúčtuje, ostatním vytvoří
     * návrh podle pravidel (bez automatického zaúčtování), zbytek dá do fronty k zásahu.
     *
     * @return array{candidates:int,posted:int,suggested:int,skipped:int}
     */
    public function evaluate(int $supplierId, ?int $userId): array
    {
        $from = $this->countBySupplier([$supplierId])[$supplierId]['oldest'] ?? null;
        if ($from === null) {
            return ['candidates' => 0, 'posted' => 0, 'suggested' => 0, 'skipped' => 0];
        }
        $report = $this->backfill->run($supplierId, $from, true, true, $userId);
        return [
            'candidates' => (int) $report['candidates'],
            'posted' => (int) $report['posted'],
            'suggested' => (int) $report['suggested'],
            'skipped' => (int) $report['skipped'],
        ];
    }
}
