<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\TaxReturnSnapshotJson;
use PHPUnit\Framework\TestCase;

final class TaxReturnSnapshotJsonTest extends TestCase
{
    public function testSmallAndOtherDecreeSnapshotsKeepThePlainJson(): void
    {
        $snapshot = self::snapshot(2);
        self::assertSame(self::plain($snapshot), TaxReturnSnapshotJson::encode($snapshot));
        self::assertSame($snapshot, TaxReturnSnapshotJson::decode(self::plain($snapshot)));

        $snapshot['podklady']['accounting_decree'] = '500';
        self::assertSame(self::plain($snapshot), TaxReturnSnapshotJson::encode($snapshot, 1));
        self::assertSame('{"computed":{"tax":1}}', TaxReturnSnapshotJson::encode(['computed' => ['tax' => 1]], 1));
    }

    /** Výchozí max_allowed_packet je 16 MB. */
    public function testLarge504SnapshotFitsDefaultPacketAndRoundTrips(): void
    {
        $snapshot = self::snapshot(4000);
        self::assertGreaterThan(16 * 1024 * 1024, strlen(self::plain($snapshot)));

        $stored = TaxReturnSnapshotJson::encode($snapshot);
        self::assertLessThan(4 * 1024 * 1024, strlen($stored));
        self::assertSame('504', json_decode($stored, true)['podklady']['accounting_decree']);
        self::assertSame($snapshot, TaxReturnSnapshotJson::decode($stored));

        $damaged = json_decode($stored, true);
        $damaged['sha256'] = str_repeat('0', 64);
        $this->expectException(\JsonException::class);
        TaxReturnSnapshotJson::decode((string) json_encode($damaged));
    }

    public function testDifferentCopyOfRowsIsStoredSeparately(): void
    {
        $snapshot = self::snapshot(3);
        $snapshot['computed']['nonprofit']['assessment']['result']['rows'][1]['amount_cents'] = 7;
        unset($snapshot['podklady']['nonprofit']);
        $stored = TaxReturnSnapshotJson::encode($snapshot, 1);
        self::assertSame([0], json_decode($stored, true)['shared_rows']);
        self::assertSame($snapshot, TaxReturnSnapshotJson::decode($stored));
    }

    private static function plain(array $snapshot): string
    {
        return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> */
    private static function snapshot(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['id' => 'line:' . $i, 'amount_cents' => 80000 + $i, 'evidence' => str_repeat('Syntetický doklad / ', 80) . $i];
        }
        $nonprofit = ['assessment' => ['id' => 1, 'result' => ['schema' => 'j6', 'rows' => $rows, 'findings' => []]], 'bridge' => []];
        return ['computed' => ['tax' => 12.5, 'nonprofit' => $nonprofit, 'lines' => []],
            'podklady' => ['accounting_decree' => '504', 'nonprofit' => $nonprofit, 'nonprofit_calculation' => ['data' => ['nonprofit' => $nonprofit], 'version' => 3]],
            'warnings' => []];
    }
}
