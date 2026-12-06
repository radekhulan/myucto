<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use PHPUnit\Framework\TestCase;

/**
 * Řádky úhrad na straně „Účetní doklad": rozdíl proti „Uhrazeno" se nikdy neztratí
 * a zápočet dobropisu na fakturu se ukáže jen tam, kde ho počítá paidAmount().
 */
final class AccountingDocumentPaymentRowsTest extends TestCase
{
    private const BANK = ['channel' => 'bank', 'date' => '2099-06-20', 'reference' => 'výpis 1', 'amount' => 400.0];
    private const CN = ['channel' => 'credit_note_applied', 'date' => '2099-06-21', 'reference' => 'PF-1', 'amount' => -300.0];

    public function testMatchingRowsHaveNoExtraRow(): void
    {
        self::assertSame(['Banka'], array_column(AccountingDocumentService::paymentRows([self::BANK], 400.0, false, false), 'channel'));
    }

    /** Rozchod settled() a rozpisu (kanál, který rozpis nezná) zůstane na straně vidět. */
    public function testUnexplainedDifferenceIsPrinted(): void
    {
        $rows = AccountingDocumentService::paymentRows([self::BANK], 500.0, false, false);

        self::assertSame(['Banka', 'Nevysvětlený rozdíl proti stavu úhrad'], array_column($rows, 'channel'));
        self::assertSame(100.0, $rows[1]['amount']);
    }

    public function testSpecialCasesOfPaidAmount(): void
    {
        self::assertSame([['Uhrazeno zálohou', 121.0]], array_map(
            static fn (array $r): array => [$r['channel'], $r['amount']],
            AccountingDocumentService::paymentRows([], 121.0, true, false),
        ));
        self::assertSame([['Označeno jako uhrazené bez úhrady', 100.0]], array_map(
            static fn (array $r): array => [$r['channel'], $r['amount']],
            AccountingDocumentService::paymentRows([], 100.0, false, true),
        ));
    }

    public function testCreditNoteAppliedOnlyWhenPaidWithoutSettlement(): void
    {
        self::assertSame(['Započteno na fakturu'], array_column(AccountingDocumentService::paymentRows([self::CN], -300.0, false, true), 'channel'));
        // Mimo zvláštní případ ho paidAmount() nepočítá: řádek se vynechá a nevznikne ani rozdíl.
        self::assertSame([], AccountingDocumentService::paymentRows([self::CN], 0.0, false, false));
    }
}
