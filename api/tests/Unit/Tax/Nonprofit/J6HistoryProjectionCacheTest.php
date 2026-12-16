<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use PHPUnit\Framework\TestCase;

/** Mezipaměť ověřeného čtení potvrzené revize: jiná revize nebo jiný kořenový otisk výsledku nikdy nečte starou položku. */
final class J6HistoryProjectionCacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'j6-history-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $dir) @rmdir($dir);
        @rmdir($this->directory);
    }

    /**
     * Otisk kódu v klíči pokrývá vše, co převod řádků historie volá mimo vlastní třídy (NonprofitGiftElectionGuard::rowsOf
     * a electionRow): každá cizí třída volaná v jejich kódu (mimo komentáře) je v otisku souborem, nebo její konstanta hodnotou.
     */
    public function testCodeIdentityCoversEverythingTheProjectionCalls(): void
    {
        $identity = J6HistoryProjectionCache::codeIdentity();
        $guard = new \ReflectionClass(NonprofitGiftElectionGuard::class);
        $file = (string) $guard->getFileName();
        $source = (string) file_get_contents($file);
        $uses = [];
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+(\w+))?;/m', $source, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) $uses[$match[2] ?? '' ?: substr((string) strrchr('\\' . $match[1], '\\'), 1)] = $match[1];
        $lines = explode("\n", $source);
        $references = [];
        foreach (['rowsOf', 'electionRow'] as $method) {
            $reflection = $guard->getMethod($method);
            $body = implode("\n", array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
            $tokens = array_values(array_filter(token_get_all('<?php ' . $body), static fn ($token): bool => !is_array($token)
                || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)));
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) continue;
                if (!is_array($tokens[$i + 1] ?? null) || $tokens[$i + 1][0] !== T_DOUBLE_COLON || !is_array($tokens[$i + 2] ?? null)) continue;
                if (in_array(strtolower($token[1]), ['self', 'static', 'parent'], true)) continue;
                $class = ltrim($uses[$token[1]] ?? $guard->getNamespaceName() . '\\' . $token[1], '\\');
                $references[$class . '::' . $tokens[$i + 2][1]] = $class;
            }
        }
        self::assertNotEmpty($references, 'Kód převodu nečte žádnou cizí třídu: test nic nekontroluje.');
        foreach ($references as $reference => $class) {
            [, $member] = explode('::', $reference);
            $covered = in_array($class, $identity['classes'], true)
                || ((new \ReflectionClass($class))->hasConstant($member) && array_key_exists($reference, $identity['constants'])
                    && $identity['constants'][$reference] === constant($reference));
            self::assertTrue($covered, "Převod řádků historie čte {$reference}, otisk kódu mezipaměti ho nepokrývá.");
        }
    }

    public function testEntryIsBoundToRevisionAndResultRoot(): void
    {
        $cache = new J6HistoryProjectionCache($this->directory);
        $reads = 0;
        $produce = static function (array $rows) use (&$reads): callable {
            return static function () use ($rows, &$reads): iterable { ++$reads; yield from $rows; };
        };
        $root = ['manifest_id' => 7, 'root_hash' => str_repeat('a', 64)];
        self::assertSame([['line' => 1]], $cache->rows(3, 10, $root, $produce([['line' => 1]])));
        self::assertSame([['line' => 1]], $cache->rows(3, 10, $root, $produce([['line' => 99]])), 'Táž revize a otisk: položka z mezipaměti.');
        self::assertSame(1, $reads);
        self::assertSame([['line' => 2]], $cache->rows(3, 10, ['root_hash' => str_repeat('b', 64)] + $root, $produce([['line' => 2]])),
            'Přepsaný výsledek revize (jiný kořenový otisk) se čte znovu.');
        self::assertSame([['line' => 3]], $cache->rows(3, 10, ['manifest_id' => 8] + $root, $produce([['line' => 3]])), 'Jiný manifest výsledku.');
        self::assertSame([['line' => 4]], $cache->rows(3, 11, $root, $produce([['line' => 4]])), 'Jiná revize se stejným otiskem.');
        self::assertSame([['line' => 5]], $cache->rows(4, 10, $root, $produce([['line' => 5]])), 'Jiná firma.');
        self::assertSame(5, $reads);
    }

    public function testEntriesPerCompanyAreCapped(): void
    {
        $cache = new J6HistoryProjectionCache($this->directory);
        for ($revision = 1; $revision <= J6HistoryProjectionCache::MAX_ENTRIES + 3; ++$revision) {
            $cache->rows(3, $revision, ['manifest_id' => 1, 'root_hash' => str_repeat('c', 64)], static fn (): iterable => [['line' => $revision]]);
        }
        self::assertCount(J6HistoryProjectionCache::MAX_ENTRIES, glob($cache->supplierDirectory(3) . DIRECTORY_SEPARATOR . 'rev-*.json') ?: []);
    }

    public function testDamagedEntryIsReadAgain(): void
    {
        $cache = new J6HistoryProjectionCache($this->directory);
        $root = ['manifest_id' => 7, 'root_hash' => str_repeat('d', 64)];
        $cache->rows(3, 10, $root, static fn (): iterable => [['line' => 1]]);
        foreach (glob($cache->supplierDirectory(3) . DIRECTORY_SEPARATOR . 'rev-*.json') ?: [] as $file) file_put_contents($file, '{"poškozeno"');
        self::assertSame([['line' => 2]], $cache->rows(3, 10, $root, static fn (): iterable => [['line' => 2]]));
    }
}
