<?php

declare(strict_types=1);

namespace MyInvoice\Service;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Repository\ImportJobRepository;

/**
 * Fire-and-forget spuštění PHP CLI skriptu na pozadí (import worker, cron skripty).
 *
 * Jednotný a ověřený mechanismus (shodný s funkčním admin/cron-jobs spawnem):
 *   - Windows: `popen("start /B /D <cwd> \"\" <php> <script> <args> >> <log> 2>&1")`.
 *     popen sám obaluje příkaz do `cmd.exe /c`, takže `start /B` proces odpojí
 *     a vrátí se hned. POZOR: NEpřidávat vlastní `cmd /c` prefix (dvojitý cmd +
 *     ruční uvozovky proces nespustí — to byl bug import workeru).
 *   - POSIX: `nohup … &`.
 *
 * php se hledá přes PhpCliLocator (pod IIS/FastCGI je PHP_BINARY = php-cgi.exe
 * a holé `php` není na PATH).
 */
final class BackgroundProcess
{
    /**
     * Spustí skript jako {@see spawnPhp()}, ale místo bool vrátí čitelný důvod
     * neúspěchu (null = spuštěno). Technický detail zapíše do error logu.
     *
     * @param list<string|int> $args
     */
    public static function start(
        string $scriptPath,
        array $args = [],
        ?string $logPath = null,
        ?string $cwd = null,
    ): ?BackgroundSpawnFailure {
        if (self::spawnPhp($scriptPath, $args, $logPath, $cwd, $diag)) {
            return null;
        }
        $failure = self::failureFromDiag($diag);
        error_log('[background] ' . basename($scriptPath) . ' se nespustil: ' . $failure->diag);

        return $failure;
    }

    /**
     * Spustí `api/bin/import-worker.php --job-id=N`. Když se worker nespustí,
     * označí job v `import_jobs` jako selhaný s čitelným důvodem, aby nevisel
     * ve stavu `queued`, a důvod vrátí (null = spuštěno).
     */
    public static function startImportWorker(ImportJobRepository $jobs, int $jobId): ?BackgroundSpawnFailure
    {
        // POZOR: root z Bootstrap::rootDir(), NE dirname(__DIR__, …) z akce —
        // špatně odvozená cesta api/api/bin/… neexistovala a worker se nikdy
        // nespustil (job uvízl „queued").
        $root = Bootstrap::rootDir();
        $failure = self::start(
            $root . '/api/bin/import-worker.php',
            ['--job-id=' . $jobId],
            RuntimePaths::log('import-worker.log'),
            $root,
        );
        if ($failure !== null) {
            $jobs->markFailed($jobId, $failure->message);
        }

        return $failure;
    }

    /** Převede diagnostiku z {@see spawnPhp()} na důvod pro uživatele. */
    public static function failureFromDiag(?string $diag): BackgroundSpawnFailure
    {
        $diag = (string) $diag;
        if (str_starts_with($diag, 'process spawn disabled')) {
            return new BackgroundSpawnFailure(BackgroundSpawnFailure::CODE_DISABLED, ProcessSpawnSupport::message(), $diag);
        }
        if (str_starts_with($diag, 'php cli not found')) {
            return BackgroundSpawnFailure::phpCliNotFound($diag);
        }

        return BackgroundSpawnFailure::spawnFailed($diag);
    }

    /**
     * @param list<string|int> $args argumenty skriptu (např. ['--job-id=3'])
     * @param string|null      $diag krátký diagnostický popis (out-param, pro log);
     *                               převod na hlášku dělá {@see failureFromDiag()}
     */
    public static function spawnPhp(
        string $scriptPath,
        array $args = [],
        ?string $logPath = null,
        ?string $cwd = null,
        ?string &$diag = null,
    ): bool {
        $diag = null;
        if (ProcessSpawnSupport::isDisabled()) {
            $diag = ProcessSpawnSupport::diag();
            return false;
        }
        $php = PhpCliLocator::resolve();
        if ($php === null) {
            $diag = 'php cli not found (PHP_BINARY=' . PHP_BINARY . ')';
            return false;
        }
        $cwd = $cwd ?? Bootstrap::rootDir();
        $logPath = $logPath ?? ($cwd . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'background.log');

        $argStr = '';
        foreach ($args as $a) {
            $argStr .= ' ' . escapeshellarg((string) $a);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf(
                'start /B /D %s "" %s %s%s >> %s 2>&1',
                escapeshellarg($cwd),
                escapeshellarg($php),
                escapeshellarg($scriptPath),
                $argStr,
                escapeshellarg($logPath),
            );
            $proc = @popen($cmd, 'r');
            if ($proc === false) {
                $diag = 'popen returned false';
                return false;
            }
            @pclose($proc);
            $diag = 'popen ok';
            return true;
        }

        $cmd = sprintf(
            'cd %s && nohup %s %s%s >> %s 2>&1 &',
            escapeshellarg($cwd),
            escapeshellarg($php),
            escapeshellarg($scriptPath),
            $argStr,
            escapeshellarg($logPath),
        );
        @exec($cmd, $_out, $rc);
        $diag = 'exec rc=' . $rc;
        return $rc === 0;
    }
}
