<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Mobile;

use MyInvoice\Action\Mobile\QuickReceiptAction;
use MyInvoice\Bootstrap;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\DocumentLock;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mobile\QuickReceiptService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Clock\MockClock;

#[Group('integration')]
final class QuickReceiptRecoveryActionTest extends TestCase
{
    public function testClosedPeriodOnlyLetsConfirmedPaymentReachRecoveryValidation(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje.');
        }
        $container = Bootstrap::buildContainer();
        $locks = $this->createStub(DocumentLockService::class);
        $locks->method('forDate')->willReturn(new DocumentLock(
            booked: false,
            bookedAt: null,
            posted: false,
            journalEntryId: null,
            inClosedPeriod: true,
            inClosingPeriod: false,
            periodStatus: 'closed',
        ));
        $action = new QuickReceiptAction(
            $container->get(QuickReceiptService::class),
            $locks,
            $container->get(ActivityLogger::class),
            $container->get(IpMatcher::class),
            new MockClock('2026-11-02T10:00:00+01:00'),
        );
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/mobile/receipts')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 1)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');

        foreach ([[], ['payment_received' => false], ['payment_received' => 'true']] as $input) {
            $denied = $action($request->withParsedBody($input), new Response());
            self::assertSame(409, $denied->getStatusCode());
            self::assertSame('period_closed', json_decode((string) $denied->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        }

        $admitted = $action($request->withParsedBody(['payment_received' => true]), new Response());
        self::assertSame(400, $admitted->getStatusCode());
        self::assertSame('idempotency_key_required', json_decode((string) $admitted->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }
}
