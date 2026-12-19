<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Host-side watcher Docker aktualizací a jeho registrace (issue #577).
 *
 * Instalace bez klonu (manuál § 3.5.1) watcher vůbec neměla, tlačítko
 * Aktualizovat proto jen zapsalo příznak a UI viselo na „Upgrade probíhá…".
 * Watcher teď v každém kole píše heartbeat, funguje z klonu i z jedné složky
 * vedle compose souboru a `docker-install-watcher.sh` z něj dělá službu systemd.
 *
 * `docker` je tu zástupný skript: `compose exec` spouští příkaz lokálně ve složce
 * simulující kontejner (MYINVOICE_DATA_DIR = <kontejner>/data).
 */
final class DockerUpdateWatcherScriptTest extends TestCase
{
    private string $root;
    private string $tmp;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Watcher pro bash se testuje na Unixu (zástupný docker je bash skript).');
        }
        if ($this->runProcess('bash -c "command -v timeout"')[2] !== 0) {
            self::markTestSkipped('Chybí `timeout` (coreutils).');
        }
        $this->root = dirname(__DIR__, 4);
        $this->tmp  = sys_get_temp_dir() . '/myucto-watcher-script-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/container/data/storage', 0775, true);
        mkdir($this->tmp . '/bin', 0775, true);
        file_put_contents($this->tmp . '/bin/docker', <<<'BASH'
#!/usr/bin/env bash
[[ "$1" == compose ]] || exit 0
shift
if [[ "$1" == -f ]]; then printf '%s\n' "$2" >> "$FAKE_ROOT/compose-files.log"; shift 2; else echo default >> "$FAKE_ROOT/compose-files.log"; fi
op="$1"; shift
case "$op" in
  ps) exit 0 ;;
  exec)
    if [[ "${FAKE_DOWN:-0}" == 1 ]]; then echo "service \"app\" is not running" >&2; exit 1; fi
    [[ "$1" == -T ]] && shift
    shift
    cd "$FAKE_ROOT/container" && MYINVOICE_DATA_DIR="$FAKE_ROOT/container/data" exec "$@"
    ;;
esac
BASH);
        chmod($this->tmp . '/bin/docker', 0755);
    }

    protected function tearDown(): void
    {
        if (!isset($this->tmp) || !is_dir($this->tmp)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        @rmdir($this->tmp);
    }

    /** @return array<string, array{bool}> */
    public static function layoutProvider(): array
    {
        return [
            'klon repa (cmd/)'      => [false],
            'instalace bez klonu'   => [true],
        ];
    }

    /** Připraví instalaci a vrátí složku se skripty. */
    private function install(bool $standalone): string
    {
        $installDir = $this->tmp . '/install';
        $scriptDir = $standalone ? $installDir : $installDir . '/cmd';
        mkdir($scriptDir, 0775, true);
        file_put_contents($installDir . '/docker-compose.production.yml', "services:\n  app:\n    image: ghcr.io/radekhulan/myucto:latest\n");
        foreach (['docker-update-watcher.sh', 'docker-install-watcher.sh'] as $file) {
            copy($this->root . '/cmd/' . $file, $scriptDir . '/' . $file);
        }
        file_put_contents(
            $scriptDir . '/docker-update.sh',
            "#!/usr/bin/env bash\nprintf '%s|%s' \"\$MYINVOICE_TARGET_VERSION\" \"\$PWD\" > \"\$FAKE_ROOT/update-ran\"\n",
        );

        return $scriptDir;
    }

    /** @return array{0:string,1:string,2:int} */
    private function runWatcher(string $scriptDir, int $seconds, array $extraEnv = []): array
    {
        $env = getenv();
        $env['PATH'] = $this->tmp . '/bin' . PATH_SEPARATOR . getenv('PATH');
        $env['FAKE_ROOT'] = $this->tmp;
        $env['MYINVOICE_WATCHER_INTERVAL'] = '1';
        $env = $extraEnv + $env;

        return $this->runProcess(
            'timeout ' . $seconds . ' bash ' . escapeshellarg($scriptDir . '/docker-update-watcher.sh'),
            $env,
        );
    }

    #[DataProvider('layoutProvider')]
    public function testWatcherWritesHeartbeatAndRunsUpdateFromItsOwnFolder(bool $standalone): void
    {
        $scriptDir = $this->install($standalone);
        $storage = $this->tmp . '/container/data/storage';
        file_put_contents($storage . '/upgrade-requested.json', '{"target_version":"9.9.9","requested_at":"2026-01-01T00:00:00+00:00"}');

        [$out, $err] = $this->runWatcher($scriptDir, 4);

        self::assertFileExists($this->tmp . '/update-ran', $out . $err);
        self::assertSame('9.9.9|' . realpath($this->tmp . '/install'), file_get_contents($this->tmp . '/update-ran'));

        $result = json_decode((string) file_get_contents($storage . '/upgrade-result.json'), true);
        self::assertSame('applied', $result['status'] ?? null, $out . $err);
        self::assertFileDoesNotExist($storage . '/upgrade-requested.json');
        self::assertFileDoesNotExist($storage . '/upgrade-inflight.json');

        $heartbeat = json_decode((string) file_get_contents($storage . '/upgrade-watcher.json'), true);
        self::assertIsArray($heartbeat, $out . $err);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $heartbeat['heartbeat_at']);
        self::assertLessThan(30, abs(time() - (int) strtotime((string) $heartbeat['heartbeat_at'])));
        self::assertSame(1, $heartbeat['interval_s']);
        self::assertIsInt($heartbeat['pid']);

        // Bez běžícího stacku a bez výchozího compose souboru patří watcher na production.yml.
        $composeFiles = array_unique(array_filter(explode("\n", (string) file_get_contents($this->tmp . '/compose-files.log'))));
        self::assertSame(['docker-compose.production.yml'], array_values($composeFiles));
    }

    public function testWatcherSurvivesStoppedContainer(): void
    {
        $scriptDir = $this->install(true);

        [$out, $err, $rc] = $this->runWatcher($scriptDir, 3, ['FAKE_DOWN' => '1']);

        self::assertSame(124, $rc, 'Watcher musí běžet dál, dokud ho nezastaví timeout. ' . $out . $err);
        self::assertFileDoesNotExist($this->tmp . '/container/data/storage/upgrade-watcher.json');
    }

    #[DataProvider('layoutProvider')]
    public function testInstallerUnitPointsToInstallRootAndWatcher(bool $standalone): void
    {
        $scriptDir = $this->install($standalone);
        $installDir = realpath($this->tmp . '/install');

        [$out, $err, $rc] = $this->runProcess('bash ' . escapeshellarg($scriptDir . '/docker-install-watcher.sh') . ' --print-unit');

        self::assertSame(0, $rc, $err);
        self::assertStringContainsString("WorkingDirectory={$installDir}\n", $out);
        self::assertMatchesRegularExpression(
            '~^ExecStart=/\S*bash "' . preg_quote(realpath($scriptDir) . '/docker-update-watcher.sh', '~') . '"$~m',
            $out,
        );
        self::assertStringContainsString("Restart=always\n", $out);
        self::assertStringContainsString("After=", $out);
    }

    public function testGhcrInstallerRegistersWatcherUnlessOptedOut(): void
    {
        $ghcr = (string) file_get_contents($this->root . '/cmd/docker-ghcr.sh');

        self::assertStringContainsString('--no-watcher) INSTALL_WATCHER=0', $ghcr);
        self::assertStringContainsString('bash "${SCRIPT_DIR}/docker-install-watcher.sh"', $ghcr);
        foreach (['cmd/docker-update.sh', 'cmd/docker-update-watcher.sh', 'cmd/docker-install-watcher.sh', 'cmd/lib/image-tag.sh'] as $rel) {
            self::assertStringContainsString($rel, $ghcr, 'Instalace bez klonu si musí stáhnout ' . $rel);
        }
    }

    public function testPowerShellWatcherWritesHeartbeatInTheSamePoll(): void
    {
        $ps1 = (string) file_get_contents($this->root . '/cmd/docker-update-watcher.ps1');
        $sh = (string) file_get_contents($this->root . '/cmd/docker-update-watcher.sh');

        preg_match("/\\\$pollSh = '([^']+)'/", $ps1, $ps1Poll);
        preg_match("/POLL_SH='([^']+)'/", $sh, $shPoll);
        self::assertNotEmpty($ps1Poll[1] ?? null);
        self::assertSame($shPoll[1] ?? null, $ps1Poll[1], 'Heartbeat a test příznaku musí být v obou watcherech stejné.');
        self::assertStringContainsString("(Join-Path \$PSScriptRoot 'docker-update.ps1')", $ps1);
    }

    /** @return array{0:string,1:string,2:int} */
    private function runProcess(string $command, ?array $env = null): array
    {
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->tmp ?? sys_get_temp_dir(), $env);
        self::assertIsResource($proc, 'proc_open selhal pro: ' . $command);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [$stdout, $stderr, proc_close($proc)];
    }
}
