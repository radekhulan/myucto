<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationUseGuard;
use MyInvoice\Service\Property\Charges\Issuance\IssuanceJournalProof;
use MyInvoice\Service\Property\Payments\PaymentJournalProof;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6ReversedPairs;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stránka zachycení podkladů J6 čte účty, zápisy a řádky deníku pevným indexem a v pevném pořadí spojení. Bez nich volil
 * optimalizátor při nulových statistikách tabulek index začínající firmou a pro každý řádek přečetl všechny účty nebo
 * všechny zápisy firmy. Statistiky tabulek test v transakci neřídí, proto se hlídá text dotazů; počet přečtených záznamů
 * měří J6SnapshotPageReadsTest. Kontrola jde po řetězcích SQL v kódu čtečky: komentář ji nesplní ani neshodí; podmínky
 * vkládané z jiných tříd a názvy tabulek v proměnných nevidí. Bez pevného indexu zůstávají záměrně podmínka počátečního
 * stavu fondu (NonprofitFundOpening) a připojení účtu v NonprofitManualFundRelease: při skutečných statistikách by
 * index čtení zvýšil.
 */
final class J6SnapshotReaderIndexGuardTest extends TestCase
{
    /** Povolené indexy a sloupec, který v podmínce tabulky musí stát vedle firmy. */
    private const array TABLES = [
        'chart_of_accounts' => ['uq_coa_supplier_id' => 'id'],
        'journal_entries' => ['uq_je_supplier_id' => 'id', 'idx_je_supplier_reversed_by' => 'reversed_by'],
        'journal_entry_lines' => ['PRIMARY' => 'id', 'idx_jel_supplier_entry' => 'entry_id', 'idx_jel_supplier_entry_pair' => 'entry_id'],
    ];

    private const string STATEMENT = "\0";

    public function testLedgerTablesHaveFixedIndexAndJoinOrder(): void
    {
        $code = (string) file_get_contents((string) (new \ReflectionClass(NonprofitTaxSnapshotBatchReader::class))->getFileName());
        self::assertSame([], self::loose($code), 'Tabulka deníku nebo účtů bez pevného indexu po klíči nebo bez pevného pořadí spojení.');
        // Bez tabulek v kódu by kontrola nic nehlídala (přesun SQL jinam).
        foreach (array_keys(self::TABLES) as $table) self::assertMatchesRegularExpression("/JOIN\\s+{$table}\\b/", self::sql($code));
    }

    /** Dotazy na řádky zápisů mimo čtečku: `IN` nebo chybějící index by zámkem vzal celou tabulku, i řádky jiných firem. */
    #[DataProvider('lines')]
    public function testEntryLinesHaveFixedIndex(string $class, string $name): void
    {
        $code = self::method($class, $name);
        self::assertMatchesRegularExpression('/(?:FROM|JOIN)\s+journal_entry_lines\b/', self::sql($code));
        self::assertSame([], self::loose($code));
    }

    /** @return array<string,array{class-string,string}> */
    public static function lines(): array
    {
        return [
            'společný dotaz zámků' => [JointAllocationReadRepository::class, 'entryLinesSql'],
            'řádky předpisů' => [IssuanceJournalProof::class, 'ledgerLinesSql'],
            'řádky stornovaného páru' => [J6ReversedPairs::class, 'lines'],
            'alokace stornovaného páru' => [J6ReversedPairs::class, 'jointLineIds'],
        ];
    }

    /** Zachycení společné alokace, změna zápisu při účtování i kontrola předpisů a úhrad SVJ zamykají řádky jen dotazem po jednotlivých zápisech. */
    #[DataProvider('locks')]
    public function testEntryLineLocksUseQueryPerEntry(string $class, string $name, string $owner = JointAllocationReadRepository::class, string $query = 'entryLinesSql'): void
    {
        $code = self::method($class, $name);
        self::assertDoesNotMatchRegularExpression('/\bjournal_entry_lines\b/', self::sql($code));
        self::assertSame(1, preg_match_all('/prepare\((?:self|JointAllocationReadRepository|IssuanceJournalProof)::' . $query . '\(/', $code));
        // Zámek musí nést právě tento dotaz, ne jen jiný dotaz téže metody (hlavičky zápisů).
        self::assertMatchesRegularExpression('/::' . $query . '\([^;]*\)\s*\.\s*(?:\' FOR UPDATE\'|\$suffix\b|\(\$currentRead \? \' FOR UPDATE\' : \'\'\))/', $code, 'Bez zámku by řádky mezi kontrolou a zápisem změnil souběh.');
        // Proměnná se zámkem má jediné přiřazení a při aktuálním čtení zámek opravdu nese.
        if (preg_match('/::' . $query . '\([^;]*\$suffix\b/', $code) === 1) {
            self::assertSame(1, preg_match_all('/\$suffix\s*\.?=(?!=)/', $code));
            self::assertMatchesRegularExpression('/\$suffix\s*=\s*\$currentRead\s*\?\s*\' FOR UPDATE\'\s*:\s*\'\'\s*;/', $code);
        }
        self::assertStringNotContainsString(' IN ', self::sql(self::method($owner, $query)));
    }

    /**
     * @return array<string,array{0:class-string,1:string,2?:class-string,3?:string}>
     */
    public static function locks(): array
    {
        return [
            'zachycení společné alokace' => [JointAllocationReadRepository::class, 'lineIdsForEntries'],
            'změna zápisu při účtování' => [JointAllocationUseGuard::class, 'assertEntriesMutableKeepingLegacySources'],
            'kontrola zápisů předpisů' => [IssuanceJournalProof::class, 'assertEntries', IssuanceJournalProof::class, 'ledgerLinesSql'],
            'kontrola zápisů úhrad' => [PaymentJournalProof::class, 'readFresh', IssuanceJournalProof::class, 'ledgerLinesSql'],
        ];
    }

    /** Od 200 zápisů věří databáze jen uloženým statistikám; při nulových by prostý `IN` se zámkem vzal i řádky jiných firem. */
    public function testLockingLineListsOutsideExceptions(): void
    {
        // Výjimka patří metodě a má důvod.
        $exceptions = [
            'DocumentPostingGroup::lines', // zápisy jednoho dokladu, vedlejší náklady příjemky nejvýš desítky
            'FxLedgerPositionProof::accountLines', // zápisy jednoho dokladu
            'JournalPairConversionJob::classifyBatch', // se zámkem vždy jediný zápis, dávka se čte bez zámku
            'LegalClosing504Repository::verifiedSourceLineIds', // opravné položky: táž transakce dřív čte saldokonto a to při nulových statistikách zamkne celou tabulku; odložená daň: jednotky zápisů ročně
            'SampleDimensionPurger::purge', // řádky čte bez zámku, zamyká jiné tabulky
        ];
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') continue;
            $code = (string) file_get_contents($file->getPathname());
            if (!str_contains($code, 'journal_entry_lines')) continue;
            foreach (self::lockedLists($code) as $name) $found[] = $file->getBasename('.php') . '::' . $name;
        }
        sort($found);
        self::assertSame($exceptions, $found, 'Řádky deníku podle seznamu zápisů zamykej dotazem po zápisech s pevným indexem.');
    }

    public function testRecognizesLockedList(): void
    {
        $method = static fn (string $body): array => self::lockedLists("<?php\nfinal class X\n{\n    public function a(): void\n    {\n        {$body}\n    }\n}\n");
        $read = 'SELECT id FROM journal_entry_lines%s WHERE supplier_id=? AND entry_id IN (?)';
        self::assertSame(['a'], $method("\$q = '" . sprintf($read, '') . " FOR UPDATE';"));
        self::assertSame(['a'], $method("\$q = '" . sprintf($read, ' l') . "' . \$suffix;"));
        self::assertSame([], $method("\$q = '" . sprintf($read, '') . "';"));
        self::assertSame([], $method("\$q = '" . sprintf($read, ' l FORCE INDEX (idx_jel_supplier_entry)') . " FOR UPDATE';"));
        self::assertSame(['a'], $method("\$q = '" . sprintf($read, '') . " LOCK IN SHARE MODE';"));
        self::assertSame(['a'], $method("\$this->rows('" . sprintf($read, '') . "', [1], \$current);"));
        self::assertSame(['a'], $method("\$this->rows('" . sprintf($read, '') . "', [1], \$this->currentRead);"));
        self::assertSame(['a'], $method("\$q = '" . sprintf($read, '') . "'; if (\$x) \$q .= ' FOR UPDATE';"));
        self::assertSame(['a'], $method("\$q = '" . sprintf($read, ' FORCE INDEX (PRIMARY)') . " FOR UPDATE';"));
        self::assertSame(['a'], $method("\$q = '" . sprintf($read, '') . "'; \$this->rows(\$q, [1], \$currentRead);"));
        self::assertSame(['a'], $method("\$q = 'SELECT 1 FROM journal_entry_lines WHERE journal_entry_lines.entry_id IN (?) FOR UPDATE';"));
        self::assertSame([], $method("\$q = 'SELECT 1 FROM x JOIN journal_entry_lines l FORCE INDEX (PRIMARY) ON l.id=x.line_id WHERE x.entry_id IN (?) FOR UPDATE';"));
        self::assertSame([], $method("// " . sprintf($read, '') . " FOR UPDATE\n        \$q = 1;"));
    }

    /** @return list<string> metody, které zamykají řádky deníku podle seznamu zápisů bez pevného indexu */
    private static function lockedLists(string $code): array
    {
        $plain = '';
        foreach (token_get_all($code) as $token) $plain .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        $found = [];
        foreach (array_slice((array) preg_split('/\bfunction\s+(?=\w+\s*\()/', $plain), 1) as $method) {
            // Zámek se hledá v celé metodě: k dotazu může přibýt až dalším příkazem nebo při jeho použití.
            if (preg_match('/\bFOR UPDATE\b|\bLOCK IN SHARE MODE\b|->(?:lock\(\)|currentRead\b)|\$(?:lock|suffix|current|currentRead|forUpdate)\b/', $method) !== 1) continue;
            foreach (explode(';', $method) as $statement) {
                // Podmínka na zápis se počítá jen u řádků deníku, ne u jiné tabulky téhož dotazu.
                preg_match_all('/\b(?:FROM|JOIN)\s+journal_entry_lines\b(?:\s+(?:AS\s+)?(?!(?:FORCE|WHERE|ON|JOIN|STRAIGHT_JOIN|LEFT|INNER)\b)(\w+))?+(?!\s+FORCE INDEX \(idx_jel_supplier_entry(?:_pair)?\))/i', $statement, $tables, PREG_SET_ORDER);
                $listed = array_filter($tables, static fn (array $table): bool => preg_match('/(?<![\w.])(?:' . ($table[1] ?? 'journal_entry_lines') . '\.)?entry_id\s+IN\s*\(/i', $statement) === 1);
                if ($listed !== []) $found[] = (string) preg_replace('/\W.*/s', '', $method);
            }
        }
        return array_values(array_unique($found));
    }

    private static function method(string $class, string $name): string
    {
        $method = new \ReflectionMethod($class, $name);
        $lines = array_slice((array) file((string) $method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        return "<?php\n" . implode('', $lines);
    }

    #[DataProvider('samples')]
    public function testRecognizesLooseQuery(string $code, int $loose): void
    {
        self::assertCount($loose, self::loose("<?php\n" . $code));
    }

    /** @return array<string,array{string,int}> */
    public static function samples(): array
    {
        $on = 'ON a.supplier_id=l.supplier_id AND a.id=l.account_id';
        $lines = 'FROM journal_entry_lines l FORCE INDEX (PRIMARY)';
        $page = 'WHERE l.supplier_id=1 AND l.id IN (1)';
        $account = "chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) {$on}";
        $pair = "journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry_pair) JOIN {$account}";
        $entry = 'STRAIGHT_JOIN journal_entries e FORCE INDEX';
        return [
            'účet bez indexu' => ["\$q = 'SELECT 1 {$lines} STRAIGHT_JOIN chart_of_accounts a {$on} {$page}';", 1],
            'účet bez indexu za proměnnou a na více řádcích' => ["\$q = \"SELECT STRAIGHT_JOIN {\$x} {$lines}\n  LEFT JOIN\n chart_of_accounts AS a\n {$on} {$page}\";", 1],
            'účet bez indexu v závorce' => ["\$q = 'SELECT STRAIGHT_JOIN 1 {$lines} LEFT JOIN (chart_of_accounts a JOIN x) {$on} {$page}';", 1],
            'účet ve zpětných uvozovkách' => ["\$q = 'SELECT STRAIGHT_JOIN 1 {$lines} JOIN `chart_of_accounts` a {$on} {$page}';", 1],
            'účet s USING' => ["\$q = 'SELECT STRAIGHT_JOIN 1 {$lines} JOIN chart_of_accounts a USING (supplier_id) {$page}';", 1],
            'účet s jiným indexem' => ["\$q = 'SELECT 1 {$lines} STRAIGHT_JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_code) {$on} {$page}';", 1],
            'čtení účtů bez indexu' => ["\$q = 'SELECT 1 FROM chart_of_accounts WHERE supplier_id=1 AND id IN (1)';", 1],
            'čtení všech účtů firmy' => ["\$q = 'SELECT 1 FROM chart_of_accounts FORCE INDEX (uq_coa_supplier_id) WHERE supplier_id=1';", 1],
            'index jen v komentáři' => ["// STRAIGHT_JOIN {$account}\n\$q = 'SELECT 1 {$lines} STRAIGHT_JOIN chart_of_accounts a {$on} {$page}';", 1],
            'zápis s indexem období' => ["\$q = 'SELECT 1 {$lines} {$entry} (idx_je_supplier_period) ON e.supplier_id=1 AND e.id=l.entry_id {$page}';", 1],
            'zápis podle id indexem data' => ["\$q = 'SELECT 1 {$lines} {$entry} (idx_je_supplier_entry_date) ON e.supplier_id=1 AND e.id=l.entry_id {$page}';", 1],
            'zápis podle id indexem storna' => ["\$q = 'SELECT 1 {$lines} {$entry} (idx_je_supplier_reversed_by) ON e.supplier_id=1 AND e.id=l.entry_id {$page}';", 1],
            'zápis bez podmínky na firmu' => ["\$q = 'SELECT 1 {$lines} {$entry} (uq_je_supplier_id) ON e.id=l.entry_id {$page}';", 1],
            'řádky deníku bez indexu' => ["\$q = 'SELECT 1 FROM journal_entry_lines l {$page}';", 1],
            'řádky zápisu čtené primárním klíčem' => ["\$q = 'SELECT 1 {$lines} WHERE l.supplier_id=1 AND l.entry_id IN (1)';", 1],
            'řádky připojené podle zápisu primárním klíčem' => ["\$q = 'SELECT 1 FROM x STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (PRIMARY) ON l.supplier_id=1 AND l.entry_id=x.id {$page}';", 1],
            'sloupec indexu až v podmínce další tabulky' => ["\$q = 'SELECT 1 FROM x STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (PRIMARY) ON l.supplier_id=1 AND l.entry_id=x.id STRAIGHT_JOIN y ON l.id=y.id';", 1],
            'podmínka stránky jen v poddotazu' => ["\$q = 'SELECT 1 {$lines} WHERE EXISTS (SELECT 1 FROM x WHERE l.supplier_id=1 AND l.id=x.id)';", 1],
            'podmínka stránky až v dalším dotazu' => ["\$q = 'SELECT 1 {$lines}'; \$r = 'SELECT 1 FROM x {$page}';", 1],
            'zbytek řádků firmy podle id' => ["\$q = 'SELECT 1 {$lines} WHERE l.supplier_id=1 AND l.id>1';", 1],
            'podmínka zrušená přes OR' => ["\$q = 'SELECT 1 {$lines} WHERE l.supplier_id=1 AND l.id=1 OR l.side=2';", 1],
            'spojení bez vlastní podmínky' => ["\$q = 'SELECT 1 {$lines} {$entry} (uq_je_supplier_id) STRAIGHT_JOIN x ON e.supplier_id=1 AND e.id=x.id {$page}';", 1],
            'první dotaz sjednocení bez podmínky' => ["\$q = 'SELECT 1 {$lines} UNION SELECT 1 {$lines} {$page}';", 1],
            'dva dotazy v jednom příkazu' => ["\$q = \$x ? 'SELECT 1 {$lines}' : 'SELECT 1 {$lines} {$page}';", 1],
            'spojení čárkou' => ["\$q = 'SELECT STRAIGHT_JOIN 1 {$lines}, chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) {$page} AND a.supplier_id=1 AND a.id=l.account_id';", 1],
            'malá písmena' => ["\$q = 'select 1 {$lines} join chart_of_accounts a {$on} {$page}';", 1],
            'spojení bez pevného pořadí' => ["\$q = 'SELECT 1 {$lines} JOIN {$account} {$page}';", 1],
            'poddotaz bez pevného pořadí' => ["\$q = 'SELECT STRAIGHT_JOIN 1 FROM x WHERE NOT EXISTS (SELECT 1 {$lines} JOIN {$account} {$page})';", 1],
            'závorka s podmínkou podle jiného sloupce' => ["\$q = 'SELECT STRAIGHT_JOIN 1 FROM x LEFT JOIN ({$pair}) ON l.supplier_id=1 AND l.id=x.id';", 1],
            'závorka s podmínkou podle zápisu' => ["\$q = 'SELECT STRAIGHT_JOIN 1 FROM x LEFT JOIN ({$pair}) ON l.supplier_id=1 AND l.entry_id=x.id';", 0],
            'vnořená závorka' => ["\$q = 'SELECT STRAIGHT_JOIN 1 FROM x LEFT JOIN (({$pair}) JOIN y ON y.id=l.id) ON l.supplier_id=1 AND l.entry_id=x.id';", 0],
            'pořadí po vloženém poddotazu platí dál' => ["\$q = 'SELECT DISTINCT STRAIGHT_JOIN 1 {$lines} LEFT JOIN x ON NOT EXISTS (SELECT 1 FROM y) LEFT JOIN (x JOIN {$account}) ON 1=1 {$page}';", 0],
            'pevné indexy a pořadí' => ["\$q = 'SELECT 1 {$lines} STRAIGHT_JOIN {$account} {$entry} (uq_je_supplier_id) ON e.supplier_id=l.supplier_id AND e.id=l.entry_id {$page}';", 0],
            'seznam klíčů skládaný v PHP' => ["\$q = \"SELECT 1 {$lines} WHERE l.supplier_id=? AND l.id IN ({\$marks}) ORDER BY l.id\" . \$lock;", 0],
            'stránka zápisů podle data' => ["\$q = 'SELECT 1 FROM journal_entries e FORCE INDEX (idx_je_supplier_entry_date) WHERE e.supplier_id=1 AND e.entry_date>=1';", 0],
            'dotaz jen v komentáři' => ["/* SELECT 1 {$lines} JOIN chart_of_accounts a {$on} */ \$q = 'SELECT 1';", 0],
        ];
    }

    /** @return list<string> výskyty tabulek bez povoleného indexu, bez podmínky na jeho sloupce nebo bez pevného pořadí spojení */
    private static function loose(string $code): array
    {
        $loose = [];
        foreach (explode(self::STATEMENT, self::sql($code)) as $sql) {
            preg_match_all('/`?\b(' . implode('|', array_keys(self::TABLES)) . ')\b/i', $sql, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($found as [[, $at], [$name]]) {
                $before = rtrim(substr($sql, 0, $at));
                $source = rtrim($before, "( \t\r\n");
                $join = preg_match('/JOIN$/i', $source) === 1;
                $fixed = preg_match('/\G`?\w+`?(?:\s+(?:AS\s+)?(?!FORCE\b)(\w+))?\s+FORCE INDEX \((\w+)\)/i', $sql, $m, 0, $at) === 1;
                // Podle data se čte jen stránka zápisů (FROM); zápis připojený podle id by tak četl všechny zápisy firmy.
                $column = self::TABLES[strtolower($name)][$m[2] ?? ''] ?? (!$join && ($m[2] ?? '') === 'idx_je_supplier_entry_date' ? 'entry_date' : null);
                if (!$fixed || $column === null || ($join ? !(preg_match('/STRAIGHT_JOIN$/i', $source) === 1 || self::fixedOrder($before)) : preg_match('/\bFROM$/i', $source) !== 1)
                    || !self::restricts(self::condition(substr($sql, $at), $join, substr_count($before, '(', strlen($source))), $m[1], $column)) {
                    $loose[] = trim((string) preg_replace('/\s+/', ' ', substr($source, -20) . ' ' . substr($sql, $at, 90)));
                }
            }
        }
        return $loose;
    }

    /** Podmínka tabulky na začátku $sql: u spojení jeho ON, jinak WHERE téhož dotazu. Tabulku na začátku závorek určuje až ON za nimi. */
    private static function condition(string $sql, bool $join, int $brackets): string
    {
        do { $sql = (string) preg_replace('/\((?:[^()]*)\)/', '[]', $sql, -1, $count); } while ($count > 0);
        $sql = (string) preg_split('/\b(?:UNION|SELECT)\b/i', explode(')', $sql)[$join ? $brackets : 0] ?? '')[0];
        if ($join) $sql = (string) preg_split('/\b(?:\w+_)?JOIN\b|\bWHERE\b/i', $sql)[0];
        return preg_split($join ? '/\bON\b/i' : '/\bWHERE\b/i', $sql, 2)[1] ?? '';
    }

    private static function restricts(string $condition, string $alias, string $column): bool
    {
        // OR mimo závorky podmínku na klíč ruší; rozsah je přípustný jen u data, rozsah podle id by četl zbytek firmy.
        if (preg_match('/\bOR\b/i', $condition) === 1) return false;
        foreach (['supplier_id' => '(?:=|IN\b)', $column => $column === 'entry_date' ? '(?:=|>=|<(?!>))' : '(?:=|IN\b)'] as $name => $operator) {
            if (preg_match('/(?<![\w.])' . ($alias === '' ? '' : $alias . '\.') . $name . '\s*' . $operator . '/i', $condition) !== 1) return false;
        }
        return true;
    }

    /** Má SELECT, do kterého spojení na konci $sql patří, STRAIGHT_JOIN? Uzavřené poddotazy před spojením se přeskočí. */
    private static function fixedOrder(string $sql): bool
    {
        $depth = $outer = 0;
        preg_match_all('/[()]|\bSELECT\b((?:\s+DISTINCT)?\s+STRAIGHT_JOIN\b)?/i', $sql, $tokens, PREG_SET_ORDER);
        foreach (array_reverse($tokens) as $token) {
            if ($token[0] === ')') ++$depth;
            elseif ($token[0] === '(') $outer = min($outer, --$depth);
            elseif ($depth === $outer) return isset($token[1]);
        }
        return false;
    }

    /** Řetězce z kódu bez komentářů; příkazy PHP od sebe dělí {@see STATEMENT}. */
    private static function sql(string $code): string
    {
        $sql = '';
        foreach (token_get_all($code) as $token) {
            if ($token === ';') $sql .= self::STATEMENT;
            elseif (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) $sql .= $token[1] . "\n";
        }
        return $sql;
    }
}
