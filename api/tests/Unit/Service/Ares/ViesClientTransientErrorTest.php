<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ares;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Service\Ares\CrpDphClient;
use MyInvoice\Service\Ares\ViesClient;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Přetížené VIES odpovídá `isValid: false` s `userError: MS_MAX_CONCURRENT_REQ`.
 * Import pak platného plátce se zahraniční registrací v ČR (CZ680000001) označil
 * za neplátce a zakázal odpočet DPH.
 */
final class ViesClientTransientErrorTest extends TestCase
{
    public function testOverloadedViesAnswerIsNotDefinitive(): void
    {
        foreach (['MS_MAX_CONCURRENT_REQ', 'MS_UNAVAILABLE', 'TIMEOUT', 'SERVICE_UNAVAILABLE', 'GLOBAL_MAX_CONCURRENT_REQ'] as $error) {
            self::assertFalse(
                ViesClient::isDefinitiveRestAnswer(['isValid' => false, 'userError' => $error, 'name' => '---']),
                $error,
            );
        }
    }

    public function testValidAndInvalidAnswersAreDefinitive(): void
    {
        self::assertTrue(ViesClient::isDefinitiveRestAnswer(['isValid' => true, 'userError' => 'VALID']));
        self::assertTrue(ViesClient::isDefinitiveRestAnswer(['isValid' => false, 'userError' => 'INVALID']));
        self::assertTrue(ViesClient::isDefinitiveRestAnswer(['isValid' => false, 'userError' => 'INVALID_INPUT']));
        self::assertTrue(ViesClient::isDefinitiveRestAnswer(['isValid' => true]));
        self::assertFalse(ViesClient::isDefinitiveRestAnswer(['userError' => 'VALID']));
    }

    public function testCzDicFallsBackToVatPayerRegistryWhenViesGivesNoAnswer(): void
    {
        $r = $this->makeClient(crpdphPayload: ['found' => true, 'unreliable' => false, 'accounts' => [], 'fu_code' => '463'])
            ->lookup('CZ680000001');

        self::assertSame('crpdph', $r['source']);
        self::assertTrue($r['valid']);
        self::assertFalse($r['group_registration']);
    }

    public function testCzDicUnknownToRegistryStaysInvalidFromRegistry(): void
    {
        $r = $this->makeClient(crpdphPayload: ['found' => false, 'unreliable' => null, 'accounts' => [], 'fu_code' => ''])
            ->lookup('CZ680000001');

        self::assertSame('crpdph', $r['source']);
        self::assertFalse($r['valid']);
    }

    public function testForeignDicWithoutAnswerStaysUnknown(): void
    {
        $r = $this->makeClient(crpdphPayload: ['found' => true, 'unreliable' => false, 'accounts' => [], 'fu_code' => ''])
            ->lookup('DE123456789');

        self::assertSame('error', $r['source']);
    }

    /** @param array<string,mixed> $crpdphPayload */
    private function makeClient(array $crpdphPayload): ViesClient
    {
        $config = new Config([
            'vies' => ['rest_api' => '', 'wsdl' => '', 'cache_ttl' => 86400, 'timeout' => 8],
            'ares' => ['api' => '', 'timeout' => 5],
            'crpdph' => ['endpoint' => '', 'cache_ttl' => 86400],
        ]);

        $empty = $this->createStub(PDOStatement::class);
        $empty->method('execute')->willReturn(true);
        $empty->method('fetchColumn')->willReturn(false);
        $registry = $this->createStub(PDOStatement::class);
        $registry->method('execute')->willReturn(true);
        $registry->method('fetch')->willReturn(['payload' => json_encode($crpdphPayload), 'checked_epoch' => 1780000000]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(
            static fn (string $sql) => str_contains($sql, 'crpdph_cache') ? $registry : $empty,
        );

        $connection = new Connection($config);
        $ref = new \ReflectionProperty(Connection::class, 'pdo');
        $ref->setValue($connection, $pdo);

        return new ViesClient(
            $config,
            $connection,
            new NullLogger(),
            new AresClient($config, $connection, new NullLogger()),
            new CrpDphClient($config, $connection, new NullLogger()),
        );
    }
}
