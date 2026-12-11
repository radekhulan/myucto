<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\BackgroundProcess;
use MyInvoice\Service\BackgroundSpawnFailure;
use MyInvoice\Service\PhpCliLocator;
use MyInvoice\Service\ProcessSpawnSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;

/**
 * Hosting s `disable_functions = exec,…` v php.ini pro PHP-FPM: úlohy na pozadí
 * se tiše nespouštěly a hlásilo se „PHP CLI binárka nenalezena". Zakázané
 * spouštění procesů se musí poznat a nahlásit jako takové, a import, který se
 * nespustil, nesmí zůstat viset ve stavu `queued`.
 */
final class ProcessSpawnSupportTest extends TestCase
{
    private string $errorLog = '';

    protected function setUp(): void
    {
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', tempnam(sys_get_temp_dir(), 'spawn-test-') ?: '');
    }

    protected function tearDown(): void
    {
        $log = (string) ini_get('error_log');
        ini_set('error_log', $this->errorLog);
        if ($log !== '' && is_file($log)) {
            @unlink($log);
        }
        ProcessSpawnSupport::overrideForTests(null);
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function directives(): iterable
    {
        yield 'Linux, hosting zakazuje exec' => ['exec,system,passthru,shell_exec,proc_open,popen', 'Linux', ['exec']];
        yield 'Linux, exec povolený' => ['system,passthru,shell_exec,proc_open,popen', 'Linux', []];
        yield 'Linux, prázdná direktiva' => ['', 'Linux', []];
        yield 'mezery a velká písmena' => [' System , EXEC ', 'Linux', ['exec']];
        yield 'podřetězec není zákaz' => ['shell_exec,pcntl_exec', 'Linux', []];
        yield 'Windows potřebuje i popen' => ['popen', 'Windows', ['popen']];
        yield 'Windows bez obou' => ['exec,popen', 'Windows', ['exec', 'popen']];
        yield 'Windows povolené' => ['system', 'Windows', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('directives')]
    public function testDetectsDisabledFunctionsFromDirective(string $directive, string $os, array $expected): void
    {
        self::assertSame($expected, ProcessSpawnSupport::disabledIn($directive, $os, static fn (): bool => true));
    }

    public function testMissingFunctionCountsAsDisabled(): void
    {
        self::assertSame(['exec'], ProcessSpawnSupport::disabledIn('', 'Linux', static fn (string $f): bool => $f !== 'exec'));
    }

    public function testMessageNamesTheDirectiveAndPhpExeOnlyOnWindows(): void
    {
        $posix = ProcessSpawnSupport::message('Linux');
        self::assertStringContainsString('disable_functions', $posix);
        self::assertStringContainsString('exec', $posix);
        self::assertStringContainsString('PHP-FPM', $posix);
        self::assertStringNotContainsString('php.exe', $posix);

        $windows = ProcessSpawnSupport::message('Windows');
        self::assertStringContainsString('disable_functions', $windows);
        self::assertStringContainsString('popen', $windows);
    }

    public function testCliNotFoundHintsPhpExeOnlyOnWindows(): void
    {
        ProcessSpawnSupport::overrideForTests('', 'Linux');
        self::assertStringNotContainsString('php.exe', BackgroundSpawnFailure::phpCliNotFound()->message);

        ProcessSpawnSupport::overrideForTests('', 'Windows');
        self::assertStringContainsString('php.exe', BackgroundSpawnFailure::phpCliNotFound()->message);
    }

    public function testDisabledExecIsNotReportedAsMissingCliBinary(): void
    {
        ProcessSpawnSupport::overrideForTests('exec,system', 'Linux');

        self::assertNull(PhpCliLocator::resolve());
        $unavailable = BackgroundSpawnFailure::forCliUnavailable();
        self::assertNotNull($unavailable);
        self::assertSame('process_spawn_disabled', $unavailable->code);
        self::assertSame(ProcessSpawnSupport::MESSAGE_POSIX, $unavailable->message);

        self::assertFalse(BackgroundProcess::spawnPhp(__FILE__, [], null, null, $diag));
        self::assertStringStartsWith('process spawn disabled', (string) $diag);
        self::assertStringContainsString('exec', (string) $diag);

        $failure = BackgroundProcess::start(__FILE__);
        self::assertNotNull($failure);
        self::assertSame(BackgroundSpawnFailure::CODE_DISABLED, $failure->code);
    }

    public function testDiagnosticMapsToReadableFailure(): void
    {
        ProcessSpawnSupport::overrideForTests('', 'Linux');

        self::assertSame('process_spawn_disabled', BackgroundProcess::failureFromDiag('process spawn disabled (disable_functions: exec)')->code);
        self::assertSame('no_php_cli', BackgroundProcess::failureFromDiag('php cli not found (PHP_BINARY=/usr/sbin/php-fpm8.5)')->code);
        $generic = BackgroundProcess::failureFromDiag('exec rc=127');
        self::assertSame('spawn_failed', $generic->code);
        self::assertSame('exec rc=127', $generic->diag);
        self::assertStringNotContainsString('rc=127', $generic->message);
    }

    public function testUnstartedImportWorkerMarksJobFailedWithReadableReason(): void
    {
        ProcessSpawnSupport::overrideForTests('exec', 'Linux');
        $jobs = $this->createMock(ImportJobRepository::class);
        $jobs->expects(self::once())->method('markFailed')->with(42, ProcessSpawnSupport::MESSAGE_POSIX);

        $failure = BackgroundProcess::startImportWorker($jobs, 42);

        self::assertNotNull($failure);
        $response = $failure->respond(new Response());
        self::assertSame(500, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('process_spawn_disabled', $body['error']['code']);
        self::assertSame(ProcessSpawnSupport::MESSAGE_POSIX, $body['error']['message']);
    }

    public function testMessagesHaveEnglishTranslations(): void
    {
        foreach ([
            ProcessSpawnSupport::MESSAGE_POSIX,
            ProcessSpawnSupport::MESSAGE_WINDOWS,
            BackgroundSpawnFailure::MESSAGE_NO_PHP_CLI_POSIX,
            BackgroundSpawnFailure::MESSAGE_NO_PHP_CLI_WINDOWS,
            BackgroundSpawnFailure::MESSAGE_FAILED,
        ] as $message) {
            self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), $message);
        }
    }
}
