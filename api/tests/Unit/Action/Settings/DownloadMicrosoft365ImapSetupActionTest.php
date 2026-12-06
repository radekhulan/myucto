<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Settings;

use MyInvoice\Bootstrap;
use MyInvoice\Routes;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class DownloadMicrosoft365ImapSetupActionTest extends TestCase
{
    public function testTheApplicationRouteDownloadsTheBundledPowerShellScript(): void
    {
        $app = AppFactory::create();
        Routes::register($app);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/public/microsoft365-imap-setup');

        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="MyUcto-Microsoft365-IMAP-Setup.ps1"', $response->getHeaderLine('Content-Disposition'));
        $script = file_get_contents(Bootstrap::rootDir() . '/tools/scripts/MyUcto-Microsoft365-IMAP-Setup.ps1');
        self::assertIsString($script);
        self::assertStringStartsWith("\xEF\xBB\xBF#requires", $script);
        self::assertSame($script, (string) $response->getBody());
    }
}
