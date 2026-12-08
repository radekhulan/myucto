<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Currency;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Krok po migracích a aktualizaci `api/bin/backfill-cnb-rates.php --gaps --apply` (spouští
 * ho auto-backfill v `migrate.php`): nedostupná ČNB ho nesmí ukončit chybou, jinak by
 * nativní aktualizace i start Docker kontejneru skončily jako neúspěšné.
 *
 * Podproces běží nad testovací databází s `MYINVOICE_CNB_OFFLINE=1`, takže síť nevolá
 * a každé stažení ročního souboru „selže".
 */
#[Group('integration')]
final class CnbRateGapsPostUpdateTest extends TestCase
{
    public function testNetworkFailureDoesNotFailPostUpdateStep(): void
    {
        $root = dirname(__DIR__, 4);
        if (!is_file($root . '/cfg.php') && getenv('MYINVOICE_DB_NAME') === false) {
            $this->markTestSkipped('Test vyžaduje DB connection.');
        }
        $env = getenv();
        $env['MYINVOICE_CNB_OFFLINE'] = '1';
        $env['MYINVOICE_REDIS_ENABLED'] = 'false';

        $process = proc_open(
            [PHP_BINARY, $root . '/api/bin/backfill-cnb-rates.php', '--gaps', '--apply'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, $stdout . $stderr);
        $from = ((int) date('Y') - 1) . '-01-01';
        self::assertMatchesRegularExpression(
            '/Kurzy ČNB od ' . preg_quote($from, '/') . ' \(.*\): (\d+) prac\. dnů bez kurzu, 0 doplněno, (\d+) chybí\./u',
            $stdout,
            $stderr,
        );
        preg_match('/: (\d+) prac\. dnů bez kurzu/u', $stdout, $m);
        if ((int) $m[1] > 0) {
            self::assertStringContainsString('Stažení ročního souboru ČNB selhalo', $stderr);
        }
    }
}
