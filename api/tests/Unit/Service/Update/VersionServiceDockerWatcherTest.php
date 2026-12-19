<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Update;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Update\NativeUpdateService;
use MyInvoice\Service\Update\VersionService;
use PHPUnit\Framework\TestCase;

/**
 * Docker upgrade z UI a host-side watcher (issue #577): rozpracovaný upgrade,
 * ruční zrušení a návod v hlášce prošlého příznaku. Žádná z cest nesahá do
 * databáze, spojení se proto jen sestaví.
 */
final class VersionServiceDockerWatcherTest extends TestCase
{
    private string $dataDir;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('MYINVOICE_DATA_DIR');
        $this->dataDir = sys_get_temp_dir() . '/myucto-version-' . bin2hex(random_bytes(6));
        mkdir($this->dataDir . '/storage', 0775, true);
        putenv('MYINVOICE_DATA_DIR=' . $this->dataDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dataDir . '/storage/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dataDir . '/storage');
        @rmdir($this->dataDir);
        putenv($this->previousDataDir === false ? 'MYINVOICE_DATA_DIR' : 'MYINVOICE_DATA_DIR=' . $this->previousDataDir);
    }

    private function service(): VersionService
    {
        return new VersionService(new Connection(new Config([])), new NativeUpdateService());
    }

    public function testWatcherReadsHeartbeatFromDataDirStorage(): void
    {
        $service = $this->service();
        self::assertSame($this->dataDir . '/storage/upgrade-watcher.json', $service->dockerWatcher()->heartbeatPath());

        file_put_contents($service->dockerWatcher()->heartbeatPath(), json_encode([
            'heartbeat_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'interval_s'   => 30,
        ]));
        self::assertTrue($service->dockerWatcher()->read()['alive']);
    }

    public function testUpgradeTakenOverByWatcherStaysInProgress(): void
    {
        $service = $this->service();
        self::assertFalse($service->isUpgradeInProgress());

        file_put_contents($this->dataDir . '/storage/upgrade-inflight.json', '{"target_version":"999.0.0"}');
        self::assertTrue($service->isUpgradeInProgress(), 'Watcher příznak převzal a běží docker-update.');

        touch($this->dataDir . '/storage/upgrade-inflight.json', time() - 3600);
        self::assertFalse($service->isUpgradeInProgress(), 'Zapomenutý inflight nesmí UI zaseknout.');
    }

    public function testCancelClearsInflightToo(): void
    {
        $service = $this->service();
        file_put_contents($this->dataDir . '/storage/upgrade-inflight.json', '{}');

        self::assertTrue($service->cancelUpgrade()['cleared']);
        self::assertFileDoesNotExist($this->dataDir . '/storage/upgrade-inflight.json');
        self::assertFalse($service->isUpgradeInProgress());
    }

    public function testExpiredDockerFlagTellsHowToUpdateManually(): void
    {
        $service = $this->service();
        file_put_contents($service->upgradeFlagPath(), json_encode([
            'target_version' => '999.0.0',
            'requested_at'   => date(\DateTimeInterface::ATOM, time() - 3600),
        ]));

        self::assertFalse($service->isUpgradeInProgress());
        self::assertFileDoesNotExist($service->upgradeFlagPath());
        $message = (string) ($service->loadUpgradeResult()['message'] ?? '');
        self::assertStringContainsString('bash cmd/docker-update.sh', $message);
        self::assertStringContainsString('docker-install-watcher.sh', $message);
    }
}
