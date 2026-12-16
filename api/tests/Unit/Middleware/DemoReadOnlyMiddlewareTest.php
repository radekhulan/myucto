<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Middleware;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\DemoReadOnlyMiddleware;
use MyInvoice\Security\RoutePermissionMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class DemoReadOnlyMiddlewareTest extends TestCase
{
    public function testDisabledModeDoesNotChangeRequests(): void
    {
        $response = $this->middleware(false)->process(
            $this->request('POST', '/api/invoices'),
            $this->handler(),
        );

        self::assertSame(204, $response->getStatusCode());
    }

    #[DataProvider('allowedRequestProvider')]
    public function testAllowsReadAndTechnicalRequests(string $method, string $path): void
    {
        $response = $this->middleware(true)->process($this->request($method, $path), $this->handler());

        self::assertSame(204, $response->getStatusCode(), $method . ' ' . $path);
    }

    public static function allowedRequestProvider(): array
    {
        return [
            ['GET', '/api/invoices'],
            ['GET', '/api/user/dashboard-layouts/home'],
            ['POST', '/api/dashboard-widgets/query'],
            ['HEAD', '/api/reports/dph'],
            ['OPTIONS', '/api/invoices'],
            ['POST', '/api/auth/login'],
            ['POST', '/api/auth/logout'],
            ['POST', '/api/accounting/payroll/preview'],
            ['POST', '/api/tax-return/dpfo/reconcile'],
            ['POST', '/api/catalog/products/batch'],
            ['POST', '/api/catalog/prices/batch'],
            ['POST', '/api/stock/items/42/neighbors'],
        ];
    }

    #[DataProvider('blockedRequestProvider')]
    public function testBlocksBusinessAndAccountMutations(string $method, string $path): void
    {
        $response = $this->middleware(true)->process($this->request($method, $path), $this->handler());

        self::assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
        self::assertStringContainsString('demo_read_only', (string) $response->getBody());
    }

    public static function blockedRequestProvider(): array
    {
        return [
            ['POST', '/api/invoices'],
            ['PUT', '/api/user/dashboard-layouts/home'],
            ['DELETE', '/api/user/dashboard-layouts/portal'],
            ['PUT', '/api/v1/user/dashboard-layouts/home'],
            ['POST', '/api/catalog/exports'],
            ['PUT', '/api/purchase-invoices/1'],
            ['PATCH', '/api/accounting/journal/1/description'],
            ['DELETE', '/api/clients/1'],
            ['POST', '/api/auth/change-password'],
            ['POST', '/api/auth/totp/setup'],
            ['POST', '/api/auth/forgot'],
            ['POST', '/api/auth/setup'],
            ['POST', '/api/public/approval/abc/decide'],
            ['POST', '/api/admin/cron-jobs/cron-cleanup/run'],
            ['POST', '/api/stock/reports/value-trend-jobs'],
            ['POST', '/api/stock/reports/value-trend-jobs/7/cancel'],
        ];
    }

    public function testMarksAllowedRequestAsDemo(): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $status = DemoReadOnlyMiddleware::enabled($request) ? 204 : 500;
                return (new ResponseFactory())->createResponse($status);
            }
        };

        $response = $this->middleware(true)->process($this->request('GET', '/api/clients/1/vat-status'), $handler);
        self::assertSame(204, $response->getStatusCode());
    }

    #[DataProvider('instanceSmtpReadProvider')]
    public function testDemoSuperadminCannotReadInstanceSmtpSettings(string $method, string $path): void
    {
        $handlerCalled = false;
        $handler = new class($handlerCalled) implements RequestHandlerInterface {
            public function __construct(private bool &$called) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;
                return (new ResponseFactory())->createResponse(204);
            }
        };
        $request = $this->request($method, $path)->withAttribute(
            AuthMiddleware::ATTR_USER,
            ['id' => 1, 'role' => 'superadmin'],
        );

        $response = $this->middleware(true)->process($request, $handler);

        self::assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
        self::assertFalse($handlerCalled, 'Denied SMTP read must not reach the action handler.');
    }

    public static function instanceSmtpReadProvider(): array
    {
        return [
            ['GET', '/api/admin/instance-smtp/targets'],
            ['HEAD', '/api/admin/instance-smtp/targets'],
            ['GET', '/api/%61dmin/instance-smtp/targets'],
            ['HEAD', '/api/%61dmin/instance-smtp/targets'],
            ['GET', '/api/instance-admin/smtp'],
            ['HEAD', '/api/instance-admin/smtp'],
            ['GET', '/api/%69nstance-admin/%73mtp'],
            ['HEAD', '/api/%69nstance-admin/%73mtp'],
            ['GET', '/api/instance-admin/suppliers/7/smtp'],
            ['HEAD', '/api/instance-admin/suppliers/7/smtp'],
            ['GET', '/api/instance-admin/suppliers/7/%73mtp'],
            ['HEAD', '/api/instance-admin/suppliers/7/%73mtp'],
        ];
    }

    /**
     * Uživatelé a jejich aktivní relace jsou na ukázkové instanci skutečné účty
     * (e-maily, IP adresy, zařízení), ne demo data: ani superadmin je nepřečte.
     */
    #[DataProvider('usersAndSessionsProvider')]
    public function testDemoSuperadminCannotReachUsersOrSessions(string $method, string $path): void
    {
        $handlerCalled = false;
        $handler = new class($handlerCalled) implements RequestHandlerInterface {
            public function __construct(private bool &$called) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;
                return (new ResponseFactory())->createResponse(204);
            }
        };
        $request = $this->request($method, $path)->withAttribute(
            AuthMiddleware::ATTR_USER,
            ['id' => 1, 'role' => 'superadmin'],
        );

        $response = $this->middleware(true)->process($request, $handler);

        self::assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
        self::assertFalse($handlerCalled, 'Users and sessions must not reach the action handler in demo.');
    }

    public static function usersAndSessionsProvider(): array
    {
        return [
            ['GET', '/api/admin/users'],
            ['HEAD', '/api/admin/users'],
            ['GET', '/api/admin/users/1/technical-suppliers'],
            ['GET', '/api/admin/users/license-usage'],
            ['GET', '/api/license-usage'],
            ['GET', '/api/admin/user-sessions'],
            ['HEAD', '/api/admin/user-sessions'],
            ['GET', '/api/%61dmin/user-sessions'],
            ['POST', '/api/admin/user-sessions/terminate'],
            ['DELETE', '/api/admin/user-sessions/abc123'],
        ];
    }

    public function testInstanceSmtpPathPassesThroughWhenDemoIsDisabled(): void
    {
        $called = false;
        $handler = new class($called) implements RequestHandlerInterface {
            public function __construct(private bool &$called) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;
                return (new ResponseFactory())->createResponse(204);
            }
        };
        $request = $this->request('GET', '/api/instance-admin/smtp')->withAttribute(
            AuthMiddleware::ATTR_USER,
            ['id' => 1, 'role' => 'superadmin'],
        );

        $response = $this->middleware(false)->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertTrue($called, 'With demo disabled the request should reach the handler.');
    }

    public function testPasswordTokenIsBlockedWithoutReviewAccountException(): void
    {
        $response = $this->middleware(true)->process($this->request('POST', '/api/v1/auth/password-token'), $this->handler());

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('demo_read_only', (string) $response->getBody());
    }

    public function testPasswordTokenPassesWithReviewAccountException(): void
    {
        // E-mail ze seznamu kontroluje akce (middleware tělo nečte); ostatní zápisy dál neprojdou.
        $middleware = $this->middleware(true, ['password_token_emails' => ['review@example.com']]);

        self::assertSame(204, $middleware->process($this->request('POST', '/api/auth/password-token'), $this->handler())->getStatusCode());
        self::assertSame(403, $middleware->process($this->request('POST', '/api/invoices'), $this->handler())->getStatusCode());
        self::assertSame(403, $middleware->process($this->request('POST', '/api/auth/change-password'), $this->handler())->getStatusCode());
    }

    /** @param array<string,mixed> $demo */
    private function middleware(bool $enabled, array $demo = []): DemoReadOnlyMiddleware
    {
        return new DemoReadOnlyMiddleware(
            new Config(['demo' => ['enabled' => $enabled] + $demo]),
            new RoutePermissionMap(),
            new ResponseFactory(),
        );
    }

    private function request(string $method, string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path);
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new ResponseFactory())->createResponse(204);
            }
        };
    }
}
