<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Support;

use MyInvoice\Support\Sql\LockingReadIndexes;
use PHPUnit\Framework\TestCase;

final class LockingReadIndexesTest extends TestCase
{
    /** Poddotazy hledají úhrady i podle bankovního pohybu; bez jeho indexu se zamkla celá tabulka. */
    public function testPaymentMatchesMayUseBankTransactionIndex(): void
    {
        $sql = LockingReadIndexes::apply('SELECT 1 FROM payment_matches npm WHERE npm.bank_transaction_id = 1 FOR UPDATE');
        self::assertMatchesRegularExpression('/payment_matches npm FORCE INDEX \([^)]*\bidx_pm_tx\b[^)]*\)/', $sql);
        self::assertStringContainsString('idx_pm_supplier_purchase', $sql);
    }
}
