<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Update;

use MyInvoice\Service\Update\VersionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionServiceReleaseLocationTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function locations(): iterable
    {
        yield 'tag s v' => ['https://github.com/radekhulan/myucto/releases/tag/v7.3.0', '7.3.0'];
        yield 'tag bez v' => ['https://github.com/radekhulan/myucto/releases/tag/7.10.12', '7.10.12'];
        yield 'koncové lomítko' => ['https://github.com/radekhulan/myucto/releases/tag/v7.3.0/', '7.3.0'];
        yield 'seznam releasů bez vydání' => ['https://github.com/radekhulan/myucto/releases', null];
        yield 'předběžná verze' => ['https://github.com/radekhulan/myucto/releases/tag/v7.3.0-rc1', null];
        yield 'prázdná adresa' => ['', null];
    }

    #[DataProvider('locations')]
    public function testTagFromReleaseRedirect(string $location, ?string $expected): void
    {
        self::assertSame($expected, VersionService::tagFromReleaseLocation($location));
    }
}
