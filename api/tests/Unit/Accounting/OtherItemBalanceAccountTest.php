<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\OtherItemBalanceAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Účet ostatní položky podle strany: aktiva pro pohledávku, pasiva pro závazek, oboustranný
 * rozvahový účet (normal_side NULL) pro obě. Stejnou matici ověřuje frontend
 * (`web/src/utils/__tests__/otherItemKind.spec.ts`).
 */
final class OtherItemBalanceAccountTest extends TestCase
{
    /** @return array<string,array{string,?string,string,bool}> */
    public static function cases(): array
    {
        return [
            'pohledávka na aktivech' => ['asset', 'debit', 'receivable', true],
            'závazek na aktivech' => ['asset', 'debit', 'payable', false],
            'závazek na pasivech' => ['liability', 'credit', 'payable', true],
            'pohledávka na pasivech' => ['liability', 'credit', 'receivable', false],
            'nárok na dotaci 346' => ['liability', null, 'receivable', true],
            'vratka dotace 346' => ['liability', null, 'payable', true],
            'závazek na oboustranném 395' => ['asset', null, 'payable', true],
            'pohledávka na oboustranném 395' => ['asset', null, 'receivable', true],
            'opravná položka s opačnou stranou' => ['asset', 'credit', 'receivable', true],
            'výnos bez strany' => ['revenue', null, 'receivable', false],
            'vlastní kapitál bez strany' => ['equity', null, 'payable', false],
            'neznámá strana dokladu' => ['liability', null, 'other', false],
        ];
    }

    #[DataProvider('cases')]
    public function testFitsSide(string $type, ?string $normalSide, string $side, bool $expected): void
    {
        self::assertSame($expected, OtherItemBalanceAccount::fitsSide($type, $normalSide, $side));
    }
}
