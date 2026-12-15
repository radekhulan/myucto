<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Security;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RoutePermissionMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sloučení karet partnerů zdrojovou kartu archivuje: route chce právo archivace
 * (akce navíc ověří zápis klientů přes RequestAuthorization::canMergeClients). Náhled
 * a přehled duplicit stačí číst.
 */
final class ClientMergeRoutePermissionTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, AccessLevel}> */
    public static function routes(): iterable
    {
        yield 'duplicity' => ['GET', '/api/clients/duplicates', 'clients', AccessLevel::READ];
        yield 'náhled sloučení' => ['GET', '/api/clients/5/merge-preview', 'clients', AccessLevel::READ];
        yield 'sloučení' => ['POST', '/api/clients/5/merge', 'clients.archive', AccessLevel::WRITE];
    }

    #[DataProvider('routes')]
    public function testRoutePermission(string $method, string $path, string $key, AccessLevel $minimum): void
    {
        $route = (new RoutePermissionMap())->match($method, $path);

        self::assertNotNull($route, $method . ' ' . $path);
        self::assertSame($key, $route->key, $method . ' ' . $path);
        self::assertSame($minimum, $route->minimum, $method . ' ' . $path);
    }
}
