<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache;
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
