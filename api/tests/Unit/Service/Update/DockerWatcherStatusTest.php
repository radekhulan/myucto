<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Update;

use MyInvoice\Service\Update\DockerWatcherStatus;
use PHPUnit\Framework\TestCase;

/**
 * Heartbeat host-side watcheru Docker aktualizací (issue #577).
 *
 * Bez watcheru tlačítko Aktualizovat jen zapsalo příznak a UI ukazovalo
 * „Upgrade probíhá…", aniž by se cokoli dělo. Heartbeat dovoluje poznat, že
 * watcher neběží, a nabídnout ruční postup.
 */
final class DockerWatcherStatusTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/myucto-watcher-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function watcher(): DockerWatcherStatus
    {
        return new DockerWatcherStatus($this->dir);
    }

    private function heartbeat(int $ageS, int $interval = 30): void
    {
        file_put_contents($this->dir . '/upgrade-watcher.json', json_encode([
            'heartbeat_at' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - $ageS),
            'interval_s'   => $interval,
            'pid'          => 4242,
            'watcher'      => 'sh',
        ]));
    }

    private function flag(int $ageS, array $extra = []): void
    {
        file_put_contents($this->dir . '/upgrade-requested.json', json_encode($extra + [
            'target_version' => '9.9.9',
            'requested_at'   => date(\DateTimeInterface::ATOM, self::NOW - $ageS),
        ]));
    }

    public function testWithoutHeartbeatTheWatcherIsNotSeenNorAlive(): void
    {
        $s = $this->watcher()->read(self::NOW);

        self::assertFalse($s['seen']);
        self::assertFalse($s['alive']);
        self::assertNull($s['heartbeat_at']);
    }

    public function testFreshHeartbeatIsAlive(): void
    {
        $this->heartbeat(45);
        $s = $this->watcher()->read(self::NOW);

        self::assertTrue($s['seen']);
        self::assertTrue($s['alive']);
        self::assertSame(30, $s['interval_s']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW - 45), $s['heartbeat_at']);
    }

    public function testToleranceIsAtLeastTwoMinutes(): void
    {
        $this->heartbeat(120, 5);
        self::assertTrue($this->watcher()->read(self::NOW)['alive']);

        $this->heartbeat(121, 5);
        self::assertFalse($this->watcher()->read(self::NOW)['alive']);
    }

    public function testToleranceScalesWithLongInterval(): void
    {
        $this->heartbeat(170, 60);
        self::assertTrue($this->watcher()->read(self::NOW)['alive'], '3 × 60 s = 180 s tolerance');

        $this->heartbeat(181, 60);
        self::assertFalse($this->watcher()->read(self::NOW)['alive']);
    }

    public function testStaleHeartbeatIsSeenButNotAlive(): void
    {
        $this->heartbeat(600);
        $s = $this->watcher()->read(self::NOW);

        self::assertTrue($s['seen']);
        self::assertFalse($s['alive']);
        self::assertSame(600, $s['age_s']);
    }

    public function testBrokenHeartbeatFileIsIgnored(): void
    {
        file_put_contents($this->dir . '/upgrade-watcher.json', '{nope');
        $s = $this->watcher()->read(self::NOW);

        self::assertFalse($s['seen']);
        self::assertFalse($s['alive']);
    }

    public function testRunningUpgradeCountsAsAliveEvenWithoutHeartbeat(): void
    {
        $this->heartbeat(900);
        touch($this->dir . '/upgrade-inflight.json', self::NOW - 600);
        $s = $this->watcher()->read(self::NOW);

        self::assertTrue($s['busy']);
        self::assertTrue($s['alive']);

        touch($this->dir . '/upgrade-inflight.json', self::NOW - DockerWatcherStatus::INFLIGHT_TTL_S - 1);
        self::assertFalse($this->watcher()->read(self::NOW)['alive'], 'Zapomenutý inflight nesmí watcher držet naživu.');
    }

    public function testFlagIsStalledOnlyWhenOldAndWatcherSilent(): void
    {
        self::assertFalse($this->watcher()->isStalled(self::NOW), 'Bez příznaku není co zpracovat.');

        $this->flag(60);
        self::assertFalse($this->watcher()->isStalled(self::NOW), 'Watcher má čas převzít příznak.');

        $this->flag(300);
        self::assertTrue($this->watcher()->isStalled(self::NOW));

        $this->heartbeat(20);
        self::assertFalse($this->watcher()->isStalled(self::NOW), 'Živý watcher příznak převezme.');
    }

    public function testFlagAgeFallsBackToFileMtime(): void
    {
        file_put_contents($this->dir . '/upgrade-requested.json', '{"target_version":"9.9.9"}');
        touch($this->dir . '/upgrade-requested.json', self::NOW - 300);

        self::assertTrue($this->watcher()->isStalled(self::NOW));
    }

    public function testNativeFlagIsNeverWatcherStalled(): void
    {
        $this->flag(3000, ['mode' => 'native']);

        self::assertFalse($this->watcher()->isStalled(self::NOW));
    }
}
