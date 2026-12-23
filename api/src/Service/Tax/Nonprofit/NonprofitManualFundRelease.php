<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use PDO;

/**
 * Ruční zúčtování fondu: řádek výnosu na 648 Zúčtování fondů s řádkem fondu na opačné straně téže dvojice
 * (`pair_no`), u řádku bez dvojice kdekoli v zápisu. Storno (debet 648 proti kreditu fondu) je zúčtováním se
 * záporným znaménkem. Jedno pravidlo pro stránkovanou čtečku J6 (párování výnosu s fondem) a společnou alokaci,
 * která zúčtování fondu nepřeúčtuje: cíle alokačního zápisu řádek fondu nemají, J6 by je nespárovala a výnos
 * z osvobozeného daru by posoudila jako běžný výnos.
 */
final class NonprofitManualFundRelease
{
    /** Zúčtování fondů podle směrné účtové osnovy pro neziskové účetní jednotky (vyhláška č. 504/2002 Sb.). */
    public const string RELEASE_ACCOUNT = '648';

    /** Účet fondů rámce 504. */
    public static function fundAccount(): string
    {
        return (new AccountingRoleProfile(AccountingFrameworkService::CZ_504))->account('result.funds');
    }

    /** Účet fondu nebo zúčtování fondu (648); `$fundAccount` = {@see fundAccount()}, čte se jednou pro celou dávku řádků. */
    public static function fundOrRelease(string $accountCode, string $fundAccount): bool
    {
        return str_starts_with($accountCode, $fundAccount) || str_starts_with($accountCode, self::RELEASE_ACCOUNT);
    }

    /**
     * Zaznamená řádek fondu do rozsahu zápisu nebo dvojice: první (nejnižší) řádek fondu na každé straně.
     * Rozsah, který ještě nevznikl (`null`), založí.
     */
    public static function markFund(?array &$scope, string $side, int $lineId): void
    {
        $scope['fund'][$side] = min($scope['fund'][$side] ?? PHP_INT_MAX, $lineId);
    }

    /**
     * Řádek fondu na opačné straně řádku 648: z jeho dvojice, u řádku bez dvojice z celého zápisu.
     *
     * @param array<string,mixed> $entry rozsah zápisu s dvojicemi v `pairs` ({@see markFund()})
     */
    public static function fundLineOpposite(array $entry, mixed $pairNo, string $side): ?int
    {
        $scope = $pairNo !== null ? ($entry['pairs'][(int) $pairNo] ?? []) : $entry;
        return $scope['fund'][$side === 'credit' ? 'debit' : 'credit'] ?? null;
    }

    /**
     * Které z daných řádků jsou na účtu zúčtování fondů (648), bez ohledu na řádek fondu v zápisu. Čte se po primárním
     * klíči; zámek je sdílený jako v {@see releaseLines()}.
     *
     * @param list<int> $lineIds
     * @return list<array{id:int|string,entry_id:int|string,pair_no:int|string|null,side:string}>
     */
    public static function releaseAccountLines(Connection $db, int $supplierId, array $lineIds, bool $lock): array
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        sort($lineIds, SORT_NUMERIC);
        $suffix = $lock ? ' LOCK IN SHARE MODE' : '';
        $lines = [];
        foreach (array_chunk($lineIds, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->pdo()->prepare("SELECT l.id, l.entry_id, l.pair_no, l.side FROM journal_entry_lines l
                JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                WHERE l.supplier_id=? AND l.id IN ({$marks}) AND a.account_code LIKE ? ORDER BY l.id" . $suffix);
            $stmt->execute([$supplierId, ...$chunk, self::RELEASE_ACCOUNT . '%']);
            array_push($lines, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        return $lines;
    }

    /**
     * Které z daných řádků jsou ručním zúčtováním fondu. Čte řádky 648 a řádky fondu jejich zápisů.
     * Zámek je sdílený: brání změně řádků zápisu do konce transakce volajícího, ale výhradně nezamyká řádek účtu
     * fondu, na který se souběžně účtuje (kontrola cizího klíče bere sdílený zámek). Řádky fondu se čtou po indexu
     * zápisu, ne po účtu (ten by v RR zamkl všechny řádky fondu firmy).
     *
     * @param list<int> $lineIds
     * @return array<int,int> id řádku 648 => id řádku fondu
     */
    public static function releaseLines(Connection $db, int $supplierId, array $lineIds, bool $lock): array
    {
        $releases = self::releaseAccountLines($db, $supplierId, $lineIds, $lock);
        $suffix = $lock ? ' LOCK IN SHARE MODE' : '';
        if ($releases === []) return [];
        $entryIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['entry_id'], $releases)));
        sort($entryIds, SORT_NUMERIC);
        $entries = [];
        foreach (array_chunk($entryIds, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->pdo()->prepare("SELECT l.entry_id, l.pair_no, l.side, MIN(l.id) AS line_id
                FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry)
                JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                WHERE l.supplier_id=? AND l.entry_id IN ({$marks}) AND a.account_code LIKE ?
                GROUP BY l.entry_id, l.pair_no, l.side ORDER BY l.entry_id" . $suffix);
            $stmt->execute([$supplierId, ...$chunk, self::fundAccount() . '%']);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fund) {
                $entryId = (int) $fund['entry_id'];
                self::markFund($entries[$entryId], $fund['side'], (int) $fund['line_id']);
                if ($fund['pair_no'] !== null) {
                    self::markFund($entries[$entryId]['pairs'][(int) $fund['pair_no']], $fund['side'], (int) $fund['line_id']);
                }
            }
        }
        $out = [];
        foreach ($releases as $release) {
            $fundLine = self::fundLineOpposite($entries[(int) $release['entry_id']] ?? [], $release['pair_no'], $release['side']);
            if ($fundLine !== null) $out[(int) $release['id']] = $fundLine;
        }
        return $out;
    }
}
