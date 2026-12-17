<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Allocation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease;
use PDO;

/**
 * Změna zápisu nesmí udělat ruční zúčtování fondu ze zdroje společné alokace, která byla zrušena v jiném účetním
 * období, než je období alokace. Takové zrušení vzniklo před omezením data zrušení
 * ({@see JointAllocationSourceEligibility::assertReleaseAccountCancelPeriod()}). Zdroj, který by se zúčtováním fondu
 * stal až po zrušení, by J6 v obou obdobích nemohlo vyrovnat se zrušením alokace: zrušení nejde vzít zpět.
 *
 * Rozhoduje výsledný stav podle kritéria J6 ({@see NonprofitManualFundRelease::fundLineOpposite()}): řádek 648 proti
 * řádku fondu ve stejné dvojici, u řádku bez dvojice v celém zápisu. Zápis, ve kterém byl zdroj takové dávky na 648
 * (podle `entry_id` ve snímku dávky), nesmí změnou získat další zúčtování fondu: nesmí přibýt řádek zúčtování (počet
 * podle strany a znaménka; přepis zápisu i výměna řádků zakládají nová `id`) a zúčtováním se nesmí stát řádek, který
 * v zápisu zůstává. Hlídá se celý zápis, ne jen zdrojový řádek, protože po přepisu se zdroj podle `id` nepozná.
 * Změna, která zúčtování ruší, snížení jeho částky nebo oprava analytiky existujícího zúčtování prochází.
 */
final class JointAllocationLegacyCancellationGuard
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<array<string,mixed>> $currentLines řádky zápisu před změnou (s `id` a `account_id`)
     * @param list<array<string,mixed>> $replacementLines řádky po změně (zachované řádky s `id`, nové bez něj)
     */
    public function assertEntryChange(int $supplierId, int $entryId, array $currentLines, array $replacementLines): void
    {
        $accountIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['account_id'], [...$currentLines, ...$replacementLines])));
        if ($accountIds === []) return;
        $marks = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, account_code FROM chart_of_accounts WHERE supplier_id = ? AND id IN ({$marks})");
        $stmt->execute([$supplierId, ...$accountIds]);
        $codes = array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $before = self::releases($currentLines, $codes);
        $after = self::releases($replacementLines, $codes);
        // Řádek, který v zápisu zůstává a zúčtováním nově je (třeba prohozením protistran dvou dvojic s 648).
        $existing = array_flip(array_map(static fn (array $l): int => (int) $l['id'], $currentLines));
        $grows = array_diff_key(array_intersect_key($after['ids'], $existing), $before['ids']) !== [];
        $counted = array_count_values($before['kinds']);
        foreach (array_count_values($after['kinds']) as $kind => $count) {
            if ($count > ($counted[$kind] ?? 0)) $grows = true;
        }
        // Sloučení dvojic nebo přepis s novými `id` může zúčtování rozšířit beze změny počtu řádků
        // (221/648 300 + 911/648 100 → 911/648 400). Rozhoduje proto i součet částek podle druhu.
        foreach ($after['cents'] as $kind => $cents) {
            if ($cents > ($before['cents'][$kind] ?? 0)) $grows = true;
        }
        if (!$grows) return;
        $sources = $this->crossPeriodCancelledSources($supplierId, $entryId);
        if ($sources !== []) {
            throw new PostingException('allocation_legacy_cancellation_fund_change',
                'Výnos na účtu 648 v tomto zápisu byl zdrojem společné alokace zrušené v jiném účetním období, než je období alokace. Změna, po které v zápisu nově vzniká zúčtování fondu, proto není možná: daňové posouzení by výnos nemohlo vyrovnat se zrušením alokace.',
                409, ['entry_id' => $entryId, 'line_ids' => $sources]);
        }
    }

    /**
     * Řádky 648, které jsou v daném stavu zápisu zúčtováním fondu: jejich `id` (u řádků, které ho mají), druh podle
     * strany a znaménka a součet částek podle druhu v haléřích, podle kterých se počítá přírůstek.
     * @param list<array<string,mixed>> $lines
     * @param array<int,string> $codes
     * @return array{ids:array<int,true>,kinds:list<string>,cents:array<string,int>}
     */
    private static function releases(array $lines, array $codes): array
    {
        $fund = NonprofitManualFundRelease::fundAccount();
        $entry = null;
        foreach ($lines as $i => $line) {
            if (!str_starts_with($codes[(int) $line['account_id']] ?? '', $fund)) continue;
            // Identifikátor řádku fondu rozhodnutí neovlivní, rozhoduje jen, zda řádek fondu existuje.
            NonprofitManualFundRelease::markFund($entry, (string) $line['side'], $i + 1);
            if (($line['pair_no'] ?? null) !== null) {
                NonprofitManualFundRelease::markFund($entry['pairs'][(int) $line['pair_no']], (string) $line['side'], $i + 1);
            }
        }
        $out = ['ids' => [], 'kinds' => [], 'cents' => []];
        if ($entry === null) return $out;
        foreach ($lines as $line) {
            if (str_starts_with($codes[(int) $line['account_id']] ?? '', NonprofitManualFundRelease::RELEASE_ACCOUNT)
                && NonprofitManualFundRelease::fundLineOpposite($entry, $line['pair_no'] ?? null, (string) $line['side']) !== null) {
                $kind = $line['side'] . '|' . (!empty($line['is_red_storno']) ? 1 : 0);
                $out['kinds'][] = $kind;
                $out['cents'][$kind] = ($out['cents'][$kind] ?? 0) + abs(JournalLineAmount::cents($line['amount'] ?? 0));
                if (isset($line['id'])) $out['ids'][(int) $line['id']] = true;
            }
        }
        return $out;
    }

    /**
     * Zdrojové řádky na 648 (podle snímku dávky) v zápisu, jejichž alokace má zápis zrušení v jiném účetním období
     * než alokace. Období zrušení se bere z jeho zápisu, stejně jako v J6. Vazba zdroje na dávku po zrušení zaniká,
     * proto se zdroje čtou ze snímků zrušených dávek firmy; dotaz běží jen u změny, která přidává zúčtování fondu.
     * @return list<int>
     */
    private function crossPeriodCancelledSources(int $supplierId, int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT s.id
            FROM joint_allocation_cancellations c
            JOIN joint_allocation_batches b ON b.supplier_id = c.supplier_id AND b.id = c.batch_id
            JOIN journal_entries r ON r.supplier_id = c.supplier_id AND r.id = c.reversal_entry_id
            JOIN JSON_TABLE(b.snapshot_json, '$.source_lines[*]' COLUMNS (id BIGINT UNSIGNED PATH '$.id', entry_id BIGINT UNSIGNED PATH '$.entry_id', account_code VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.account_code')) s
            WHERE c.supplier_id = ? AND s.entry_id = ? AND s.account_code LIKE ?
              AND r.period_id <> CAST(JSON_VALUE(b.snapshot_json, '$.period_id') AS UNSIGNED)
            ORDER BY s.id");
        $stmt->execute([$supplierId, $entryId, NonprofitManualFundRelease::RELEASE_ACCOUNT . '%']);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
