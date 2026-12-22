<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Support;

use MyInvoice\Support\PaymentMethods;
use PHPUnit\Framework\TestCase;

final class PaymentMethodsTest extends TestCase
{
    public function testCardOnlineBelongsOnlyToIssuedDocuments(): void
    {
        self::assertSame(['card_online'], array_values(array_diff(PaymentMethods::ALL, PaymentMethods::PURCHASE)));
        self::assertSame([], array_diff(PaymentMethods::PURCHASE, PaymentMethods::ALL));

        self::assertTrue(PaymentMethods::isValid('card_online'));
        self::assertFalse(PaymentMethods::isValidPurchase('card_online'));
        // Předvolba dodavatele a vytěžený doklad píšou do ENUMu, který hodnotu nemá.
        self::assertNull(PaymentMethods::normalizeNullable('card_online'));
        // Vydaný doklad ji nesmí tiše změnit na převod, tiskl by se s účtem a QR.
        self::assertSame('card_online', PaymentMethods::normalize('card_online'));
        self::assertFalse(PaymentMethods::isBankTransfer('card_online'));
    }

    public function testDatabaseEnumsMatchBothDomains(): void
    {
        $snapshot = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/db/schema.snapshot.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        foreach ([
            ['invoices', 'payment_method', PaymentMethods::ALL],
            ['purchase_invoices', 'payment_method', PaymentMethods::PURCHASE],
            ['clients', 'default_payment_method', PaymentMethods::PURCHASE],
        ] as [$table, $column, $domain]) {
            preg_match_all("/'([^']+)'/", (string) strstr($snapshot['tables'][$table]['columns'][$column], ')', true), $m);
            self::assertSame($domain, $m[1], "$table.$column");
        }
    }
}
