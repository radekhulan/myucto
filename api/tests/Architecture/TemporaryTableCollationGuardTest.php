<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Tests\Support\SourceCorpus;
use PhpToken;
use PHPUnit\Framework\TestCase;

/**
 * Textový sloupec dočasné tabulky bez výslovné kolace dostane výchozí kolaci DATABÁZE,
 * ne kolaci tabulek aplikace. Na instalaci s jinou výchozí kolací (utf8mb4_uca1400_ai_ci,
 * utf8mb4_czech_ci) pak porovnání se sloupcem tabulky padá na chybu 1267. Takhle padal
 * převod středisek a zakázek z Money S3.
 *
 * Pravidlo je schválně jednoduché a definici tabulky neskládá: v souboru, který zakládá dočasnou
 * tabulku, musí mít COLLATE hned u sebe KAŽDÝ textový typ v řetězci. Platí to i pro typ
 * v proměnné, konstantě nebo skládaném SQL; kolace za závorkou tabulky nestačí. Řetězec, který
 * typem začíná (`'VARCHAR(160) …'`), se kontroluje v celém kódu, protože ho může vložit jiná třída.
 * Textové sloupce JSON_TABLE hlídá {@see JsonTableCollationGuardTest}.
 */
final class TemporaryTableCollationGuardTest extends TestCase
{
    private const CREATE = '/\bCREATE\s+(?:OR\s+REPLACE\s+)?TEMPORARY\s+TABLE\b/i';

    /**
     * Textový typ kdekoli v řetězci, i s délkou připojenou zvenku (`'VARCHAR(' . $n`). TEXT malými
     * písmeny jen s pokračováním definice, aby jím nebyla věta v hlášce ani klíč `$row['text']`.
     */
    private const TYPE = '(?<!\w)(?<!\bAS\s)(?:(?:N?(?:VAR)?CHAR|CHARACTER(?!\s+SET))\b|(?:ENUM|SET)(?=\s*\()'
        . '|(?-i:(?:TINY|MEDIUM|LONG)?TEXT|ENUM)\b|(?<=[\w`?]\s)(?:TINY|MEDIUM|LONG)?TEXT(?=\s*(?:[,()]|$|' . self::CONTINUATION . ')))';

    private const CONTINUATION = '(?:CHARACTER|CHARSET|COLLATE|NOT|NULL|DEFAULT|CHECK|COMMENT|PRIMARY|UNIQUE)\b';

    /** Řetězec, který je sám typem sloupce. */
    private const TYPE_LITERAL = '^\s*(?:(?:NATIONAL\s+)?(?:N?(?:VAR)?CHAR|CHARACTER(?:\s+VARYING)?)\s*\('
        . '|(?-i:(?:TINY|MEDIUM|LONG)?TEXT)\s+' . self::CONTINUATION . ')';

    /** Tabulka z dotazu: SELECT, AS, nebo cokoli vloženého až za definici. */
    private const FROM_SELECT = '/\b(?:SELECT|AS)\b|\bENGINE\s*=\s*\w+\s*\?|\)\s*\?\s*$/i';

    /** Zbytek definice sloupce po čárku nebo závorku tabulky, i s vnořenými závorkami. */
    private const REST = '(?:[^(),]|\((?:[^()]|\([^()]*\))*\))*';

    /**
     * Tabulka z výsledku dotazu (CREATE … SELECT) typy nevypisuje. Klíč `soubor::metoda`,
     * hodnota je důvod, proč v ní kolace databáze nerozhoduje.
     *
     * @var array<string,string>
     */
    private const SELECT_ALLOWLIST = [
        'src/Service/Tax/Nonprofit/Authoritative/J6WorkingStore.php::stream'
            => 'Sloupce přebírají kolaci dotazu a tabulka se jen čte podle číselného pořadí, s ničím se neporovnává.',
        'src/Service/Tax/Nonprofit/Authoritative/J6FundingResolver.php::usageRows'
            => 'Textové sloupce mají kolaci v definici, z dotazu přibývá jen součet a počet.',
    ];

    public function testTextualColumnsOfTemporaryTablesDeclareCollation(): void
    {
        $offenders = [];
        $selects = [];
        $tables = 0;
        foreach (['src', 'bin'] as $directory) {
            foreach (SourceCorpus::sources(dirname(__DIR__, 2) . '/' . $directory) as $file => $source) {
                if (preg_match('/\bTEMPORARY\b|[\'"]\s*(?:NATIONAL|N?(?:VAR)?CHAR|CHARACTER|(?:TINY|MEDIUM|LONG)?TEXT\s)/i', $source) !== 1) {
                    continue;
                }
                $result = self::scan($source);
                $tables += $result['tables'];
                foreach ($result['selects'] as $method) {
                    $selects[] = "{$directory}/{$file}::{$method}";
                }
                foreach ($result['offenders'] as $offender) {
                    $offenders[] = "{$directory}/{$file}::{$offender}";
                }
            }
        }

        self::assertGreaterThan(10, $tables, 'Brána nenašla dočasné tabulky, tiše by prošla.');
        self::assertSame([], $offenders, "Textový typ dočasné tabulky bez COLLATE. Doplň k němu CHARACTER SET a COLLATE\n"
            . "sloupce, se kterým se porovnává:\n" . implode("\n", $offenders));
        self::assertEqualsCanonicalizing(array_keys(self::SELECT_ALLOWLIST), array_values(array_unique($selects)),
            'CREATE TEMPORARY TABLE … SELECT přebírá kolaci výrazů. Uveď u nich kolaci a metodu zapiš s důvodem.');
    }

    public function testScannerRecognisesMissingCollation(): void
    {
        $scan = static fn (string $body): array => self::scan("<?php class X { function f(\$pdo, \$t) { {$body} } }");
        $number = ' $pdo->exec("CREATE TEMPORARY TABLE t (a INT)");';

        foreach ([
            'sloupec' => '$pdo->exec("CREATE TEMPORARY TABLE t (id INT, code VARCHAR(50) NULL) ENGINE=InnoDB");',
            'jen znaková sada' => '$pdo->exec("CREATE TEMPORARY TABLE t (code CHAR(2) CHARACTER SET utf8mb4 NOT NULL)");',
            'druhý sloupec' => '$pdo->exec("CREATE TEMPORARY TABLE t (a TEXT COLLATE utf8mb4_bin, b LONGTEXT)");',
            'výčet' => '$pdo->exec("CREATE OR REPLACE TEMPORARY TABLE IF NOT EXISTS t (a ENUM(\'x\',\'y\') NOT NULL)");',
            'národní znaky' => '$pdo->exec("CREATE TEMPORARY TABLE t (a CHARACTER VARYING(5), n INT)");',
            'proměnná uvnitř' => '$pdo->exec("CREATE TEMPORARY TABLE {$t} (a VARCHAR(5))");',
            'délka v proměnné' => '$pdo->exec("CREATE TEMPORARY TABLE t (a VARCHAR($t) NULL)");',
            'délka v konstantě' => '$pdo->exec("CREATE TEMPORARY TABLE t (a VARCHAR(" . self::N . ") NULL)");',
            'délka přes sprintf' => '$pdo->exec(sprintf("CREATE TEMPORARY TABLE t (a VARCHAR(%d) NULL)", 5));',
            'výčet z proměnné' => '$pdo->exec("CREATE TEMPORARY TABLE t (a ENUM($t) NOT NULL)");',
            'jméno v proměnné' => '$pdo->exec("CREATE TEMPORARY TABLE t ($t text NOT NULL)");',
            'text s komentářem a délkou' => '$pdo->exec("CREATE TEMPORARY TABLE t (a text(500) COMMENT \'x\')");',
            'znak bez délky' => '$pdo->exec("CREATE TEMPORARY TABLE t (a CHAR NOT NULL)");',
            'skládaný řetězec' => '$pdo->exec(\'CREATE TEMPORARY TABLE \' . $t . \' (a VARCHAR(5)) ENGINE=InnoDB\');',
            'SQL komentář před sloupcem' => '$pdo->exec("CREATE TEMPORARY TABLE t (id INT, -- id zápisu\n code VARCHAR(50) NULL)");',
            'kolace jen v SQL komentáři' => '$pdo->exec("CREATE TEMPORARY TABLE t (code VARCHAR(50) /* COLLATE */ NULL -- COLLATE doplnit\n)");',
            'kolace jiného výrazu' => '$pdo->exec("CREATE TEMPORARY TABLE t (a VARCHAR(5)) COLLATE=utf8mb4_bin");',
            'typ v proměnné' => '$id = "VARCHAR(160) NOT NULL"; $pdo->exec("CREATE TEMPORARY TABLE t (a $id PRIMARY KEY)");',
            'holý typ v proměnné' => '$type = "LONGTEXT"; $pdo->exec("CREATE TEMPORARY TABLE t (a $type)");',
            'sloupce v proměnné' => '$c = "(code VARCHAR(50) NULL)"; $pdo->exec("CREATE TEMPORARY TABLE t " . $c);',
            'sloupce z volání' => '$pdo->exec("CREATE TEMPORARY TABLE t (" . implode(",", ["id INT", "code VARCHAR(50)"]) . ")");',
            'přilepený sloupec' => '$c = ", code VARCHAR(50)"; $pdo->exec("CREATE TEMPORARY TABLE t (id INT$c)");',
            'větev switch' => 'switch ($t) { case "x": $pdo->exec("CREATE TEMPORARY TABLE t (a VARCHAR(5))"); }',
            'typ pro jinou třídu' => '$type = "VARCHAR(50) NOT NULL";',
            'text pro jinou třídu' => '$type = "LONGTEXT NOT NULL";',
        ] as $case => $body) {
            self::assertSame(['f'], array_map(static fn (string $o): string => explode(' ', $o)[0], $scan($body)['offenders']), $case);
        }
        foreach ([
            'čísla' => $number,
            'kolace sloupce' => '$pdo->exec("CREATE TEMPORARY TABLE t (a VARCHAR(5) CHARACTER SET ascii COLLATE ascii_bin CHECK(a IN (\'x\',\'y\')), n INT)");',
            'výčet s kolací' => '$pdo->exec("CREATE TEMPORARY TABLE t (a ENUM(\'x\',\'y\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL)");',
            'jiné typy' => '$pdo->exec("CREATE TEMPORARY TABLE t (a DECIMAL(14,2), c JSON, d VARBINARY(8), KEY ix(a,d))");',
            'věta a klíč pole' => $number . ' $m = "Text střediska, delší text není povolen."; $x = $t["text"];',
            'přetypování' => $number . ' $pdo->query("SELECT CAST(a AS CHAR(5)) FROM t");',
            'komentář' => '/* CREATE TEMPORARY TABLE t (a VARCHAR(5)) */ $pdo->exec("DROP TEMPORARY TABLE t");',
            'trvalá tabulka' => '$pdo->exec("CREATE TABLE t (a VARCHAR(5))");',
        ] as $case => $body) {
            self::assertSame([], $scan($body)['offenders'], $case);
        }
        foreach ([
            '"CREATE TEMPORARY TABLE t AS SELECT UPPER(code) AS code FROM x"',
            '"CREATE TEMPORARY TABLE t (PRIMARY KEY(n)) ENGINE=InnoDB AS SELECT 1 AS n"',
            '"CREATE TEMPORARY TABLE $t (n INT) " . "SELECT 1 AS n"',
            '"CREATE TEMPORARY TABLE t AS " . $t',
            '"CREATE TEMPORARY TABLE t (n INT) ENGINE=InnoDB " . $this->sql()',
            '"CREATE TEMPORARY TABLE t (n INT) {$t}"',
        ] as $sql) {
            self::assertSame(['f'], $scan('$pdo->exec(' . $sql . ');')['selects'], $sql);
        }
        self::assertSame([], $scan($number . ' $pdo->query("SELECT 1");')['selects']);
        self::assertSame(['list'], self::scan('<?php class X { function stream() {} function &list($p) { $f = function () {}; '
            . '$p->exec("CREATE TEMPORARY TABLE t AS SELECT code FROM x"); } }')['selects'], 'Výjimka jedné metody nesmí krýt druhou.');
    }

    /** @return array{tables:int,offenders:list<string>,selects:list<string>} */
    private static function scan(string $source): array
    {
        $literals = self::literals($source);
        $out = ['tables' => 0, 'offenders' => [], 'selects' => []];
        $statements = [];
        foreach ($literals as [$method, $statement, $text]) {
            $statements[$statement] = [$method, ($statements[$statement][1] ?? '') . ' ' . $text];
        }
        foreach ($statements as [$method, $text]) {
            if (preg_match(self::CREATE, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $out['tables']++;
            if (preg_match(self::FROM_SELECT, substr($text, $match[0][1])) === 1) {
                $out['selects'][] = $method;
            }
        }
        // Mimo soubory s dočasnou tabulkou jen řetězec, který je sám typem sloupce.
        $type = $out['tables'] > 0 ? self::TYPE : self::TYPE_LITERAL;
        foreach ($literals as [$method, , $text]) {
            preg_match_all('/(?:' . $type . ')' . self::REST . '/i', $text, $definitions);
            foreach ($definitions[0] as $definition) {
                if (preg_match('/\bCOLLATE\b/i', $definition) !== 1) {
                    $out['offenders'][] = $method . ' „' . trim($definition) . '“';
                }
            }
        }
        return $out;
    }

    /**
     * Řetězce ze zdrojového kódu bez SQL komentářů; vložená proměnná je v nich `?`.
     *
     * @return list<array{string,int,string}> metoda, pořadí příkazu PHP (po středník) a text; připojený výraz je `?`
     */
    private static function literals(string $source): array
    {
        $out = [];
        $method = '';
        $statement = 0;
        $open = null;
        $depth = 0;
        $tokens = PhpToken::tokenize($source);
        $add = static function (string $text) use (&$out, &$method, &$statement): void {
            $out[] = [$method, $statement, (string) preg_replace('~/\*.*?\*/|(?:--\s|#)[^\n]*~s', ' ', $text)];
        };
        foreach ($tokens as $i => $token) {
            if ($open !== null) {
                if ($depth === 0 && ($token->text === '"' || $token->is(T_END_HEREDOC))) {
                    $add($open);
                    $open = null;
                } elseif ($token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif ($depth > 0) {
                    $depth += ['{' => 1, '}' => -1][$token->text] ?? 0;
                    $open .= $depth === 0 ? '?' : '';
                } elseif ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                    $open .= stripcslashes($token->text);
                } elseif ($token->is(T_VARIABLE)) {
                    $open .= '?';
                }
            } elseif ($token->text === '"' || $token->is(T_START_HEREDOC)) {
                $open = '';
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $add(stripcslashes(substr($token->text, 1, -1)));
            } elseif ($token->text === '.') {
                for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j]->isIgnorable(); $j++);
                if (isset($tokens[$j]) && $tokens[$j]->text !== '"' && !$tokens[$j]->is([T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC])) {
                    $add('?');
                }
            } elseif ($token->text === ';') {
                $statement++;
            } elseif ($token->is(T_FUNCTION)) {
                for ($j = $i + 1; isset($tokens[$j]) && ($tokens[$j]->isIgnorable() || $tokens[$j]->text === '&'); $j++);
                // Jméno metody smí být i vyhrazené slovo (`list`); závorka znamená closure.
                if (isset($tokens[$j]) && $tokens[$j]->text !== '(') {
                    $method = $tokens[$j]->text;
                }
            }
        }
        return $out;
    }
}
