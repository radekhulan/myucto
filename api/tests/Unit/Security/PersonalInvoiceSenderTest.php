<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Security;

use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class PersonalInvoiceSenderTest extends TestCase
{
    public function testOnlySignedInUserCanUsePersonalAddress(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/invoices/1/send');
        $session = $request->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        self::assertFalse(RequestAuthorization::canUsePersonalInvoiceSender($session));
        $user = $session->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 42]);
        self::assertTrue(RequestAuthorization::canUsePersonalInvoiceSender($user));
        self::assertFalse(RequestAuthorization::canUsePersonalInvoiceSender(RequestAuthorization::asBearer($user)));
        self::assertFalse(RequestAuthorization::canUsePersonalInvoiceSender(RequestAuthorization::asBackground($user)));
        self::assertFalse(RequestAuthorization::canUsePersonalInvoiceSender($user->withoutAttribute(AuthMiddleware::ATTR_METHOD)));
    }
}
