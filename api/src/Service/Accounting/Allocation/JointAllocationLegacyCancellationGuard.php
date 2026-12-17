<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Allocation;

use MyInvoice\Infrastructure\Database\Connection;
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
 * (podle `entry_id` ve snímku dávky), nesmí změnou získat další zúčtování fondu. Řádky se porovnávají podle obsahu
 * (účet, strana, částka, znaménko), ne podle `id`: přepis zápisu i výměna řádků zakládají nová `id`. Změna, která
 * zúčtování ruší nebo se ho netýká, prochází.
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
        $before = array_count_values(self::releases($currentLines, $codes));
        $grows = false;
        foreach (array_count_values(self::releases($replacementLines, $codes)) as $release => $count) {
            if ($count > ($before[$release] ?? 0)) $grows = true;
        }
        if (!$grows) return;
        $sources = $this->crossPeriodCancelledSources($supplierId, $entryId);
        if ($sources !== []) {
            throw new PostingException('allocation_legacy_cancellation_fund_change',
                'Výnos na účtu 648 v tomto zápisu byl zdrojem společné alokace zrušené v jiném účetním období, než je období alokace. Změna, která z něj dělá zúčtování fondu, proto není možná: daňové posouzení by výnos nemohlo vyrovnat se zrušením alokace.',
                409, ['line_ids' => $sources]);
        }
    }

    /**
     * Otisky (účet, strana, částka, znaménko) řádků 648, které jsou v daném stavu zápisu zúčtováním fondu.
     * @param list<array<string,mixed>> $lines
     * @param array<int,string> $codes
     * @return list<string>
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
        if ($entry === null) return [];
        $out = [];
        foreach ($lines as $line) {
            if (str_starts_with($codes[(int) $line['account_id']] ?? '', NonprofitManualFundRelease::RELEASE_ACCOUNT)
                && NonprofitManualFundRelease::fundLineOpposite($entry, $line['pair_no'] ?? null, (string) $line['side']) !== null) {
                $out[] = implode('|', [(int) $line['account_id'], (string) $line['side'], sprintf('%.2f', (float) $line['amount']), !empty($line['is_red_storno']) ? 1 : 0]);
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
            JOIN JSON_TABLE(b.snapshot_json, '$.source_lines[*]' COLUMNS (id BIGINT UNSIGNED PATH '$.id', entry_id BIGINT UNSIGNED PATH '$.entry_id', account_code VARCHAR(20) PATH '$.account_code')) s
            JOIN journal_entries r ON r.supplier_id = c.supplier_id AND r.id = c.reversal_entry_id
            WHERE c.supplier_id = ? AND s.entry_id = ? AND s.account_code LIKE ?
              AND r.period_id <> CAST(JSON_VALUE(b.snapshot_json, '$.period_id') AS UNSIGNED)
            ORDER BY s.id");
        $stmt->execute([$supplierId, $entryId, NonprofitManualFundRelease::RELEASE_ACCOUNT . '%']);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
