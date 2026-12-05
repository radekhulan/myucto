<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\OtherItemBalanceAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Účet ostatní položky podle strany: aktiva pro pohledávku, pasiva pro závazek, oboustranný
 * zúčtovací účet výkazu (normal_side NULL) kromě 341 a 343 pro obě. Stejnou matici
 * ověřuje frontend (`web/src/utils/__tests__/otherItemKind.spec.ts`).
 */
final class OtherItemBalanceAccountTest extends TestCase
{
    /** @return array<string,array{string,string,?string,string,bool}> */
    public static function cases(): array
    {
        return [
            'pohledávka na aktivech' => ['378', 'asset', 'debit', 'receivable', true],
            'závazek na aktivech' => ['378', 'asset', 'debit', 'payable', false],
            'závazek na pasivech' => ['379', 'liability', 'credit', 'payable', true],
            'pohledávka na pasivech' => ['379', 'liability', 'credit', 'receivable', false],
            'nárok na dotaci 346' => ['346', 'liability', null, 'receivable', true],
            'analytika nároku na dotaci' => ['346.100', 'liability', null, 'receivable', true],
            'vratka dotace 346' => ['346', 'liability', null, 'payable', true],
            'přeplatek pojistného 336' => ['336', 'liability', null, 'receivable', true],
            'závazek na 373' => ['373', 'asset', null, 'payable', true],
            'pohledávka na 345' => ['345', 'liability', null, 'receivable', true],
            'závazek na vnitřním zúčtování 395 výkaz nedělí' => ['395', 'asset', null, 'payable', false],
            'pohledávka na 395 podle typu' => ['395', 'asset', null, 'receivable', true],
            'závazek na spojovacím účtu 398' => ['398', 'asset', null, 'payable', false],
            'pohledávka na DPH 343 patří daňovému modulu' => ['343.100', 'liability', null, 'receivable', false],
            'závazek na DPH 343 dál podle typu' => ['343', 'liability', null, 'payable', true],
            'pohledávka na dani z příjmů 341' => ['341', 'liability', null, 'receivable', false],
            'závazek na penězích na cestě 261' => ['261', 'asset', null, 'payable', false],
            'závazek na goodwillu 015' => ['015', 'asset', null, 'payable', false],
            'pohledávka na odložené dani 481' => ['481', 'liability', null, 'receivable', false],
            'opravná položka s opačnou stranou' => ['391', 'asset', 'credit', 'receivable', true],
            'výnos bez strany' => ['691', 'revenue', null, 'receivable', false],
            'vlastní kapitál bez strany' => ['932', 'equity', null, 'payable', false],
            'neznámá strana dokladu' => ['346', 'liability', null, 'other', false],
        ];
    }

    #[DataProvider('cases')]
    public function testFitsSide(string $code, string $type, ?string $normalSide, string $side, bool $expected): void
    {
        self::assertSame($expected, OtherItemBalanceAccount::fitsSide($code, $type, $normalSide, $side));
    }

    /** Seznam zrcadlí frontend (`TWO_SIDED_ACCOUNTS` v `web/src/utils/otherItemKind.ts`). */
    public function testTwoSidedAccountsAreDualBalanceRowsWithoutTaxModule(): void
    {
        self::assertSame(['336', '342', '345', '346', '348', '373'], OtherItemBalanceAccount::twoSidedAccounts());
    }
}
