<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Allocation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease;
use PDO;

/**
 * Zápis, jehož výnos na účtu zúčtování fondů (648) byl zdrojem společné alokace zrušené v jiném účetním období, než
 * je období alokace, nesmí změnit řádky fondu. Takové zrušení vzniklo před omezením data zrušení
 * ({@see JointAllocationSourceEligibility::assertReleaseAccountCancelPeriod()}). Doplněním nebo změnou řádku fondu by
 * se zdroj stal zúčtováním fondu a J6 by cíle alokace v obou obdobích nemohlo vyrovnat: zrušení nejde vzít zpět.
 * Kontroluje se jen změna, která mění řádky fondu v zápisu s řádkem 648; ostatní změny zápisu tím nejsou dotčené.
 */
final class JointAllocationLegacyCancellationGuard
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<array<string,mixed>> $currentLines řádky zápisu před změnou (s `id` a `account_id`)
     * @param list<array<string,mixed>> $replacementLines řádky po změně
     */
    public function assertEntryChange(int $supplierId, array $currentLines, array $replacementLines): void
    {
        $accountIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['account_id'], [...$currentLines, ...$replacementLines])));
        if ($accountIds === []) return;
        $marks = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, account_code FROM chart_of_accounts WHERE supplier_id = ? AND id IN ({$marks})");
        $stmt->execute([$supplierId, ...$accountIds]);
        $codes = array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $fund = NonprofitManualFundRelease::fundAccount();
        $releaseLineIds = [];
        foreach ($currentLines as $line) {
            if (str_starts_with($codes[(int) $line['account_id']] ?? '', NonprofitManualFundRelease::RELEASE_ACCOUNT)) {
                $releaseLineIds[] = (int) $line['id'];
            }
        }
        if ($releaseLineIds === [] || self::fundLines($currentLines, $codes, $fund) === self::fundLines($replacementLines, $codes, $fund)) {
            return;
        }
        $sources = $this->crossPeriodCancelledSources($supplierId, $releaseLineIds);
        if ($sources !== []) {
            throw new PostingException('allocation_legacy_cancellation_fund_change',
                'Výnos na účtu 648 v tomto zápisu byl zdrojem společné alokace zrušené v jiném účetním období, než je období alokace. Řádky fondu v zápisu proto nelze přidat ani změnit, daňové posouzení by výnos nemohlo vyrovnat se zrušením alokace.',
                409, ['line_ids' => $sources]);
        }
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param array<int,string> $codes
     * @return list<string> setříděné otisky řádků fondu (účet, strana, částka, znaménko, dvojice)
     */
    private static function fundLines(array $lines, array $codes, string $fund): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (!str_starts_with($codes[(int) $line['account_id']] ?? '', $fund)) continue;
            $out[] = implode('|', [(int) $line['account_id'], (string) $line['side'], sprintf('%.2f', (float) $line['amount']),
                !empty($line['is_red_storno']) ? 1 : 0, $line['pair_no'] ?? '']);
        }
        sort($out);
        return $out;
    }

    /**
     * Které z řádků byly zdrojem alokace, jejíž zrušení je v jiném účetním období než alokace (podle snímku dávky).
     * @param list<int> $lineIds
     * @return list<int>
     */
    private function crossPeriodCancelledSources(int $supplierId, array $lineIds): array
    {
        $marks = implode(',', array_fill(0, count($lineIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT s.id
            FROM joint_allocation_cancellations c
            JOIN joint_allocation_batches b ON b.supplier_id = c.supplier_id AND b.id = c.batch_id
            JOIN JSON_TABLE(b.snapshot_json, '$.source_lines[*]' COLUMNS (id BIGINT UNSIGNED PATH '$.id')) s
            JOIN accounting_periods p ON p.supplier_id = c.supplier_id AND p.starts_on <= c.target_date AND p.ends_on >= c.target_date
            WHERE c.supplier_id = ? AND s.id IN ({$marks})
              AND p.id <> CAST(JSON_VALUE(b.snapshot_json, '$.period_id') AS UNSIGNED)
            ORDER BY s.id");
        $stmt->execute([$supplierId, ...$lineIds]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
