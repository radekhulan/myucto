<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Accounting;

use MyInvoice\Action\Accounting\Closing\ClosingAction;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * Náhled kurzových rozdílů navrhuje devizové zůstatky i na analytických účtech
 * (`211.200`, `221.100`) a průvodce je posílá zpět do kroku. Validace přijímala jen
 * číslice, takže krok Kurzové rozdíly skončil 422 u každé firmy s analytikou.
 */
final class ClosingFxBankRowsTest extends TestCase
{
    /** @return array<string,mixed>|null */
    private function parse(mixed $rows): ?array
    {
        $action = (new \ReflectionClass(ClosingAction::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($action, 'parseBankRows');
        $err = null;
        $args = [$rows, (new ResponseFactory())->createResponse(), &$err];
        return $method->invokeArgs($action, $args);
    }

    public function testAnalyticAccountFromProposalIsAccepted(): void
    {
        $rows = $this->parse([
            ['account_code' => '211.200', 'currency_code' => 'EUR', 'foreign_balance' => 289.2],
            ['account_code' => '221100', 'currency_code' => 'usd', 'foreign_balance' => '10'],
        ]);

        self::assertSame([
            ['account_code' => '211.200', 'currency_code' => 'EUR', 'foreign_balance' => 289.2],
            ['account_code' => '221100', 'currency_code' => 'USD', 'foreign_balance' => 10.0],
        ], $rows);
    }

    public function testInvalidAccountCodesAreRejected(): void
    {
        foreach (['21', 'abc', '221.100.200.1', '221 100'] as $code) {
            self::assertNull(
                $this->parse([['account_code' => $code, 'currency_code' => 'EUR', 'foreign_balance' => 1]]),
                $code,
            );
        }
    }
}
