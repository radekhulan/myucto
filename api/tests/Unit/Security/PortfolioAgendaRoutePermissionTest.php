<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Security;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RoutePermissionMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Agendy klientů nejsou vázané na X-Supplier-Id: zápisové právo
 * `dashboard.portfolio.agendas` ověřuje služba u každé firmy zvlášť. Middleware proto
 * na zápisových routách chce jen čtení přehledu, jinak by rozhodovala náhodně zvolená
 * aktuální firma.
 */
final class PortfolioAgendaRoutePermissionTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        yield 'pravidlo' => ['PUT', '/api/portfolio/agendas/12/vat/rule'];
        yield 'období' => ['PUT', '/api/portfolio/agendas/12/vat/period'];
        yield 'hlídat od' => ['PUT', '/api/portfolio/obligations/watch-from'];
        yield 'nastavit automaticky' => ['POST', '/api/portfolio/agendas/auto-setup'];
    }

    #[DataProvider('routes')]
    public function testAgendaWriteRoutesDeferCompanyPermissionToService(string $method, string $path): void
    {
        $route = (new RoutePermissionMap())->match($method, $path);

        self::assertNotNull($route, $method . ' ' . $path);
        self::assertSame('dashboard.portfolio', $route->key, $method . ' ' . $path);
        self::assertSame(AccessLevel::READ, $route->minimum, $method . ' ' . $path);
    }
}
