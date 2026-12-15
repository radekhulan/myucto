<?php

declare(strict_types=1);

use MyInvoice\Action\Mobile\PosPriceQuotesAction;
use MyInvoice\Bootstrap;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Eet\EetCredentialProvider;
use MyInvoice\Service\Eet\Transport\EetTransportInterface;
use MyInvoice\Tests\Support\ScriptedEetTransport;
use Psr\Clock\ClockInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $supplier, $cashier, $quote, $ready, $start] = $argv;
$container = Bootstrap::buildContainer();
$container->set(EetTransportInterface::class, new ScriptedEetTransport());
$container->set(EetCredentialProvider::class, ScriptedEetTransport::credentials());
$container->set(ClockInterface::class, new MockClock(new DateTimeImmutable('2026-11-02T10:00:00+01:00')));
$action = $container->get(PosPriceQuotesAction::class);
$request = (new ServerRequestFactory())->createServerRequest('POST', '/api/pos/pricing/quotes/' . $quote . '/complete')
    ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
    ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => (int) $cashier, 'is_superadmin' => true])
    ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Superadmin', 'superadmin', true, [], 'superadmin'))
    ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, (int) $supplier)
    ->withParsedBody(['received_at' => '2026-11-02T10:00:00+01:00']);
touch($ready);
$deadline = microtime(true) + 10;
while (!is_file($start)) {
    if (microtime(true) > $deadline) {
        exit(3);
    }
    usleep(1000);
}
$response = $action->complete($request, new Response(), ['quote' => $quote]);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)], JSON_THROW_ON_ERROR);
