<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Auth;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Auth\SystemWriteTokenFeature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SystemWriteTokenFeatureTest extends TestCase
{
    #[DataProvider('instances')]
    public function testFullWriteAvailabilityAndEffectiveFlag(string $url, array $api, bool $enabled, array $myeet = []): void
    {
        $feature = new SystemWriteTokenFeature(new Config(['app' => ['url' => $url], 'api' => $api, 'myeet' => $myeet]));

        self::assertSame($enabled, $feature->isEnabled());
        self::assertSame($enabled, $feature->appliesTo([
            'allow_system_write' => true,
            'scope' => 'read_write',
            'audience' => 'api',
        ]));
        self::assertFalse($feature->appliesTo(['allow_system_write' => true, 'scope' => 'read']));
        self::assertFalse($feature->appliesTo(['allow_system_write' => false, 'scope' => 'read_write']));
        self::assertFalse($feature->appliesTo(['allow_system_write' => true, 'scope' => 'read_write', 'audience' => 'mcp']));
    }

    public static function instances(): array
    {
        return [
            'MyEET with explicit opt-in' => ['https://eet.myucto.online', ['allow_system_write_tokens' => true], false],
            'MyEET with default options' => ['https://EET.MYUCTO.ONLINE./', [], false],
            'MyEET sandbox on another host' => ['https://eet-sandbox.example.test', ['allow_system_write_tokens' => true], false, ['sale_managed' => true]],
            'standard installation default' => ['https://ucto.example.test', [], true],
            'standard installation with MyEET defaults' => ['https://ucto.example.test', [], true, ['sale_managed' => false]],
            'standard installation disabled' => ['https://ucto.example.test', ['allow_system_write_tokens' => false], false],
        ];
    }
}
