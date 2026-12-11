<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Admin;

use MyInvoice\Action\Admin\RunCronJobAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Cron\CronCatalog;
use MyInvoice\Service\ProcessSpawnSupport;
use MyInvoice\Service\System\ManagedModeGuard;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Ruční spuštění cronu na hostingu se zakázaným exec hlásilo „PHP CLI binárka
 * nenalezena … php.exe" i na Linuxu, kde binárka existovala. Odpověď musí
 * pojmenovat skutečnou příčinu a direktivu, kterou upravit.
 */
final class RunCronJobActionSpawnDisabledTest extends TestCase
{
    private string $dataDir = '';

    protected function setUp(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/run-cron-spawn-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        ProcessSpawnSupport::overrideForTests(null);
        foreach ((array) glob($this->dataDir . '/log/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->dataDir . '/log');
        @rmdir($this->dataDir);
    }

    public function testDisabledExecIsReportedWithItsOwnCodeAndDirective(): void
    {
        ProcessSpawnSupport::overrideForTests('exec,system,passthru,shell_exec,proc_open,popen', 'Linux');
        $logger = $this->createMock(ActivityLogger::class);
        $logger->expects(self::never())->method('log');
        $config = new Config([], $this->dataDir);
        $action = new RunCronJobAction($logger, $config, new ManagedModeGuard($config));

        $script = CronCatalog::scripts()[0];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/admin/cron-jobs/' . $script . '/run')
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Superadmin', 'superadmin', true, [], 'superadmin'));

        $response = $action($request, new Response(), ['script' => $script]);

        self::assertSame(500, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('process_spawn_disabled', $body['error']['code']);
        self::assertStringContainsString('disable_functions', $body['error']['message']);
        self::assertStringNotContainsString('php.exe', $body['error']['message']);
        self::assertStringNotContainsString('nenalezena', $body['error']['message']);
    }
}
