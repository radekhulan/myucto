<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use PHPUnit\Framework\TestCase;

/**
 * Uzávěrky různých firem jedné instance běží současně nad sdílenými tabulkami deníku.
 * Transakci odvolanou souběhem (MariaDB 1020 „Record has changed since last read")
 * kroky uzávěrky vracely jako chybu serveru 500; vnější transakce se má zopakovat.
 */
final class ClosingTransactionRetryTest extends TestCase
{
    private function tx(ClosingService $closing, callable $work): mixed
    {
        return (new \ReflectionMethod($closing, 'tx'))->invoke($closing, $work);
    }

    private static function aborted(): \PDOException
    {
        $e = new \PDOException('SQLSTATE[HY000]: General error: 1020 Record has changed since last read');
        $e->errorInfo = ['HY000', 1020, 'Record has changed since last read'];
        return $e;
    }

    public function testAbortedOuterTransactionIsRetried(): void
    {
        $closing = Bootstrap::buildContainer()->get(ClosingService::class);
        $attempts = 0;
        $result = $this->tx($closing, function () use (&$attempts): array {
            $attempts++;
            if ($attempts === 1) {
                throw self::aborted();
            }
            return ['ok' => true];
        });

        self::assertSame(2, $attempts);
        self::assertTrue($result['ok']);
    }

    public function testOtherErrorsAreNotRetried(): void
    {
        $closing = Bootstrap::buildContainer()->get(ClosingService::class);
        $attempts = 0;
        try {
            $this->tx($closing, function () use (&$attempts): never {
                $attempts++;
                throw new \RuntimeException('jiná chyba');
            });
            self::fail('Chyba se má propsat.');
        } catch (\RuntimeException) {
        }
        self::assertSame(1, $attempts);
    }
}
