<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Update;

use MyInvoice\Service\Update\ReleaseHistoryService;
use MyInvoice\Service\Update\ReleaseNotes;
use PHPUnit\Framework\TestCase;

final class ReleaseHistoryServiceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/myucto-releases-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/api/resources/releases', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** @param list<string> $versions */
    private static function json(array $versions): string
    {
        return (string) json_encode(['schema' => 1, 'releases' => array_map(static fn (string $v): array => [
            'version' => $v, 'published_at' => '2026-12-01T10:00:00Z', 'summary' => "Popis $v",
            'notes_md' => "Text $v", 'url' => 'https://podvrzeno.example/' . $v,
        ], $versions)]);
    }

    /** @param list<string> $bundled */
    private function service(array $bundled, ?string $download = null): ReleaseHistoryService
    {
        file_put_contents($this->dir . '/api/resources/releases/releases.json', self::json($bundled));

        return new ReleaseHistoryService($this->dir, $this->dir . '/storage/releases.json', static fn (): ?string => $download);
    }

    public function testListsEveryReleaseBetweenRunningAndAvailableVersionFromNewest(): void
    {
        $history = $this->service(['7.9.0', '7.8.0'], self::json(['7.8.0', '7.10.0', '7.9.1', '7.9.0', '7.11.0']));
        self::assertTrue($history->refresh('7.11.0'));

        $changes = $history->between('7.9.0', '7.10.0');
        self::assertSame(['7.10.0', '7.9.1'], array_column($changes['releases'], 'version'));
        self::assertSame(2, $changes['count']);
        self::assertTrue($changes['complete']);
        self::assertSame('https://github.com/radekhulan/myucto/releases/tag/v7.10.0', $changes['releases'][0]['url'], 'Odkaz se ze souboru nepřebírá.');
    }

    public function testUnavailableHistoryIsReportedAndKeepsTargetNotes(): void
    {
        $history = $this->service(['7.9.0', '7.8.0']);
        self::assertFalse($history->refresh('7.10.0'));

        $changes = $history->between('7.9.0', '7.10.0', ['notes_md' => "## MyÚčto 7.10.0\n\nNové sestavy."]);
        self::assertFalse($changes['complete']);
        self::assertSame(['7.10.0'], array_column($changes['releases'], 'version'));
        self::assertSame('Nové sestavy.', $changes['releases'][0]['notes_md']);
    }

    public function testHistoryNotReachingInstalledVersionIsIncomplete(): void
    {
        self::assertFalse($this->service(['7.10.0', '7.9.0'])->between('6.0.0', '7.10.0')['complete']);
    }

    public function testRefreshRejectsForeignContentAndKeepsPreviousCache(): void
    {
        self::assertFalse($this->service(['7.9.0'], '<html>404</html>')->refresh('7.10.0'));
        self::assertFileDoesNotExist($this->dir . '/storage/releases.json');
        self::assertFalse($this->service(['7.9.0'], self::json(['7.9.9']))->refresh('7.10.0'), 'Soubor bez cílové verze není platná historie.');
        self::assertFalse($this->service(['7.9.0'])->refresh('../../7.1.0'));
    }

    public function testSummaryAndUserNotes(): void
    {
        $notes = "## MyÚčto 7.18.3\n\n**Přehled** firem.\nDruhý řádek.\n\n### Výkazy\n\n- Jedna.\n\n### Aktualizace vlastní instalace\n\nSpusťte `migrate.php`.\n\n### Mzdy\n\n- Dva.";
        self::assertSame('Přehled firem. Druhý řádek.', ReleaseNotes::summary($notes));
        self::assertSame('Výkazy, Mzdy', ReleaseNotes::summary("### Výkazy\n\n- x\n\n### Aktualizace\n\nx\n\n### Mzdy\n"));
        $user = ReleaseNotes::forUsers($notes);
        self::assertStringNotContainsString('migrate.php', $user);
        self::assertStringContainsString('### Mzdy', $user);
        self::assertStringNotContainsString('7.18.3', ReleaseNotes::body($notes));
    }
}
