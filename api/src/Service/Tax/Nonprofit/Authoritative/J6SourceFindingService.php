<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotCursor;
use PDO;

/**
 * Zjištění podkladů daňového posouzení za období mimo koncept: souhrn po účtu a kódu
 * a stránkovaný seznam řádků se zjištěním.
 *
 * Zjištění vznikají jen ve stránkovaném čtení podkladů (NonprofitTaxSnapshotBatchReader),
 * proto souhrn běží v témže průchodu jako otisk podkladů (J6CurrentProviderFactory::fingerprint)
 * a vrací jeho hlavičku beze změny. Nic nezapisuje a podklady nezamyká.
 */
final readonly class J6SourceFindingService
{
    /** Kolik řádků deníku jedno volání seznamu nejvýše prohledá, než vrátí kurzor pro pokračování. */
    public const SCAN_BUDGET = 20000;

    /** Údaje zápisu pro štítek; zdroj pro proklik jsou všechna pole source_* deníku (viz journalSourceLink ve frontendu). */
    private const ENTRY_FIELDS = ['document_no', 'description'];

    public function __construct(private Connection $db, private J6CurrentProviderFactory $current, private JournalEntryRepository $journal) {}

    /**
     * Souhrn zjištění po účtu × kódu, počítaný v řádcích. Zjištění patří vždy stránce
     * svého řádku, takže počet řádků se zjištěním jde sečíst po stránkách bez seznamu
     * všech řádků v paměti.
     *
     * @return array{source: array<string,mixed>, line_count: int, groups: list<array{account_id:int, account_code:string, account_name:?string, code:string, line_count:int}>}
     */
    public function summary(int $supplierId, int $periodId): array
    {
        $groups = [];
        $lineCount = 0;
        $fingerprint = $this->current->fingerprint($supplierId, $periodId, false,
            function (array $rows, array $findings) use ($supplierId, &$groups, &$lineCount): void {
                if ($findings === []) return;
                $accounts = array_column([...$rows, ...$this->entryLines($supplierId, $rows, $findings)], null, 'line_id');
                $lines = [];
                foreach ($findings as $finding) {
                    // Zápis odúčtovaný v jiném okně během průchodu: stejně jako v seznamu řádků se vynechá.
                    $row = $accounts[$finding['line_id']] ?? null;
                    if ($row === null) continue;
                    $key = $row['account_code'] . "\0" . $finding['code'];
                    $groups[$key] ??= ['account_id' => $row['account_id'], 'account_code' => $row['account_code'],
                        'account_name' => null, 'code' => $finding['code'], 'line_count' => 0];
                    ++$groups[$key]['line_count'];
                    $lines[$finding['line_id']] = true;
                }
                $lineCount += count($lines);
            });
        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => [$a['account_code'], $a['code']] <=> [$b['account_code'], $b['code']]);
        $names = $this->accountNames($supplierId, array_values(array_unique(array_column($groups, 'account_id'))));
        foreach ($groups as &$group) $group['account_name'] = $names[$group['account_id']] ?? null;
        unset($group);
        return ['source' => $fingerprint->toArray(), 'line_count' => $lineCount, 'groups' => $groups];
    }

    /**
     * Řádky se zjištěním v pořadí podkladů. Filtr podle kódu nejde do SQL (zjištění vznikají
     * až v PHP), proto volání prohledá nejvýše SCAN_BUDGET řádků deníku a vrátí kurzor,
     * od kterého se pokračuje; `next_cursor` null znamená konec období.
     *
     * @return array{rows: list<array<string,mixed>>, next_cursor: ?array{entry_date:string, entry_id:int, line_id:int}}
     */
    public function lines(int $supplierId, int $periodId, ?string $code, ?string $account, ?SnapshotCursor $after, int $limit): array
    {
        if ($limit < 1 || $limit > 500) throw new \InvalidArgumentException('Finding page limit must be between 1 and 500.');
        $out = [];
        $scanned = 0;
        $cursor = $after;
        $next = null;
        do {
            $page = $this->current->page($supplierId, $periodId, $cursor, 500);
            $scanned += $page->scannedCount;
            $codes = [];
            foreach ($page->findings as $finding) $codes[$finding['line_id']][] = $finding['code'];
            $last = null;
            $rows = $page->rows;
            $extra = $this->entryLines($supplierId, $rows, $page->findings);
            if ($extra !== []) {
                // Pořadí podkladů (datum, zápis, řádek) je i pořadí kurzoru.
                $rows = [...$rows, ...$extra];
                usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['entry_id'], $a['line_id']] <=> [$b['date'], $b['entry_id'], $b['line_id']]);
            }
            foreach ($rows as $row) {
                $lineCodes = $codes[$row['line_id']] ?? [];
                if ($lineCodes === [] || ($code !== null && !in_array($code, $lineCodes, true))
                    || ($account !== null && $row['account_code'] !== $account)) continue;
                if ($last !== null) {
                    // Stránka je plná a za ní je ještě shodný řádek: pokračuje se za posledním vráceným.
                    $next = new SnapshotCursor($last['date'], $last['entry_id'], $last['line_id']);
                    break 2;
                }
                $out[] = ['line_id' => $row['line_id'], 'entry_id' => $row['entry_id'], 'line_no' => $row['line_no'],
                    'date' => $row['date'], 'account_code' => $row['account_code'], 'kind' => $row['kind'],
                    'amount_cents' => $row['amount_cents'], 'codes' => $lineCodes];
                if (count($out) === $limit) $last = $row;
            }
            if ($last !== null) {
                // Plná stránka bez dalšího shodného řádku v téže stránce podkladů: konec období
                // znamená konec seznamu, jinak se pokračuje od dalšího čtení podkladů.
                $next = $page->nextCursor === null ? null : new SnapshotCursor($last['date'], $last['entry_id'], $last['line_id']);
                break;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null && $scanned < self::SCAN_BUDGET);
        if (count($out) < $limit) $next = $cursor;
        return ['rows' => $this->withEntries($supplierId, $out), 'next_cursor' => $next?->toArray()];
    }

    /**
     * Řádky deníku se zjištěním, které podklad mezi svými řádky nemá: nejednoznačný složený zápis fondu
     * (`fund_entry_ambiguous`) se nehádá ani jako přijetí, ani jako úbytek, uživatel ho ale musí najít a opravit.
     * Částka má znaménko jako u řádků fondu (kredit kladně).
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array{line_id:int, code:string}> $findings
     * @return list<array<string,mixed>>
     */
    private function entryLines(int $supplierId, array $rows, array $findings): array
    {
        $ids = array_values(array_diff(array_unique(array_column($findings, 'line_id')), array_column($rows, 'line_id')));
        if ($ids === []) return [];
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.entry_id, l.line_no, l.account_id, a.account_code, e.entry_date, l.side, l.signed_amount AS amount
            FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        return array_map(static fn (array $line): array => ['line_id' => (int) $line['id'], 'entry_id' => (int) $line['entry_id'],
            'line_no' => (int) $line['line_no'], 'account_id' => (int) $line['account_id'], 'account_code' => (string) $line['account_code'],
            'date' => (string) $line['entry_date'], 'kind' => 'fund',
            'amount_cents' => (int) round((float) $line['amount'] * 100) * ($line['side'] === 'credit' ? 1 : -1)], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param list<int> $ids @return array<int,string> */
    private function accountNames(int $supplierId, array $ids): array
    {
        if ($ids === []) return [];
        $stmt = $this->db->pdo()->prepare('SELECT id, name FROM chart_of_accounts WHERE supplier_id=? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $names[(int) $row['id']] = (string) $row['name'];
        return $names;
    }

    /**
     * Číslo dokladu, popis a zdroj zápisu pro celou stránku přímo z deníku
     * ({@see JournalEntryRepository::paginate()} s filtrem entry_ids), aby proklik vedl na tentýž
     * prvotní doklad jako v deníku (výpis banky, pokladní doklad, karta majetku, vyrovnaný doklad
     * zápočtu, u protizápisu zdroj stornovaného zápisu). Zápis, který mezi čtením podkladů
     * a obohacením zmizel (odúčtování v jiném okně), se ze stránky vynechá.
     */
    private function withEntries(int $supplierId, array $rows): array
    {
        $ids = array_values(array_unique(array_column($rows, 'entry_id')));
        if ($ids === []) return [];
        $entries = array_column($this->journal->paginate($supplierId, ['entry_ids' => $ids], count($ids), 0)['items'], null, 'id');
        $out = [];
        foreach ($rows as $row) {
            $entry = $entries[$row['entry_id']] ?? null;
            if ($entry === null) continue;
            foreach (self::ENTRY_FIELDS as $key) $row[$key] = $entry[$key] ?? null;
            // Všechna pole zdroje, ne výčet: nový druh prokliku v deníku (např. časové rozlišení) platí i tady.
            foreach ($entry as $key => $value) if (str_starts_with((string) $key, 'source_')) $row[$key] = $value;
            $out[] = $row;
        }
        return $out;
    }
}
