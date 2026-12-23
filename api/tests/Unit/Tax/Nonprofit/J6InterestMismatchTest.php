<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6InterestMismatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Upozornění na úrok a sraženou daň posouzené rozdílně (#402). Syntetické částky: hrubý úrok 100 Kč, srážka 19 Kč. */
final class J6InterestMismatchTest extends TestCase
{
    /** Řádky [účet, metoda, částka, hrubý úrok, sražená daň] => očekávaná upozornění [kód, účet, počet, součet]. */
    public static function cases(): iterable
    {
        $gross = ['644', 'final_withholding', 10000, 10000, 0];
        $net = ['644', 'final_withholding', 8100, 10000, 1900];
        $tax = ['644', 'final_withholding', -1900, 0, 1900];
        $taxInBase = ['644', 'return', -1900, null, null];
        $interestInBase = ['644', 'return', 10000, null, null];
        yield 'daň zůstala v základu' => [[$gross, $taxInBase, $taxInBase], [['interest_tax_in_base', '644', 2, -3800]]];
        yield 'pořadí řádků nerozhoduje' => [[$taxInBase, $gross], [['interest_tax_in_base', '644', 1, -1900]]];
        yield 'úrok zůstal v základu' => [[$interestInBase, $tax], [['interest_gross_in_base', '644', 1, -1900]]];
        // Dřívější zápis řádku daně (hrubý −19, daň 0) se chová jako daň, ne jako úrok.
        $oldTax = ['644', 'final_withholding', -1900, -1900, 0];
        yield 'úrok v základu a dřívější zápis daně' => [[$interestInBase, $oldTax], [['interest_gross_in_base', '644', 1, -1900]]];
        yield 'jen část daní v základu, úrok na jiném účtu' => [[['662', 'final_withholding', 10000, 10000, 0], $tax, $taxInBase], [['interest_tax_in_base', '644', 1, -1900]]];
        yield 'storno jiného výnosu vedle správně posouzené dvojice (jen ke kontrole)' => [[$gross, $tax, ['644', 'return', -50000, null, null]],
            [['interest_tax_in_base', '644', 1, -50000]]];
        yield 'storno úroku vedle úroku s konečnou srážkou' => [[$gross, ['644', 'final_withholding', -10000, -10000, 0], $interestInBase], []];
        yield 'daň na jiném účtu než zdaněný úrok' => [[$tax, ['662', 'return', 10000, null, null]], []];
        yield 'shodné posouzení' => [[$gross, $tax], []];
        yield 'oba v základu (široký VPP)' => [[$interestInBase, $taxInBase], []];
        yield 'čistý úrok a storno jiného výnosu' => [[$net, $taxInBase], []];
        yield 'úrok se srážkou zaokrouhlenou na nulu a storno jiného výnosu' => [[['644', 'final_withholding', 499, 499, 0], $taxInBase], []];
        yield 'úrok bez srážky nezakryje úrok ponechaný v základu' => [[['644', 'final_withholding', 400, 400, 0], $interestInBase, $tax], [['interest_gross_in_base', '644', 1, -1900]]];
        yield 'nejmenší zdaněný úrok' => [[['644', 'final_withholding', 500, 500, 0], $taxInBase], [['interest_tax_in_base', '644', 1, -1900]]];
        yield 'běžné storno bez konečné srážky' => [[$interestInBase, ['644', 'return', -10000, null, null]], []];
        yield 'záporný výnos na jiném účtu' => [[$gross, ['602', 'return', -1900, null, null]], []];
        yield 'daň na jiném účtu než úrok' => [[['662', 'final_withholding', 10000, 10000, 0], $tax, $interestInBase], []];
        // Dvě banky na jednom účtu: úrok druhé zůstal v základu a její daň má konečnou srážku. Od běžného výnosu ho odlišit nejde,
        // jakmile má v období konečnou srážku aspoň jeden úrok, a upozornění proto záměrně mlčí.
        yield 'dvě banky, úrok druhé zůstal v základu' => [[$gross, $tax, ['644', 'return', 20000, null, null], ['644', 'final_withholding', -3800, 0, 3800]], []];
        yield 'daň a její storno' => [[$interestInBase, $tax, ['644', 'final_withholding', 1900, 0, -1900]], []];
        yield 'jen daň bez zdaněného výnosu na účtu' => [[$tax], []];
    }

    #[DataProvider('cases')]
    public function testWarnsOnlyWhenInterestAndItsTaxAreAssessedDifferently(array $rows, array $expected): void
    {
        $rows = array_map(self::row(...), $rows, array_keys($rows));
        foreach ([[$rows], array_map(static fn (array $row): array => [$row], $rows)] as $pages) {
            $check = new J6InterestMismatch();
            foreach ($pages as $page) $check->add($page);
            self::assertSame($expected, array_map(static fn (array $w): array => [$w['code'], $w['account_code'], $w['count'], $w['amount_cents']], $check->warnings()));
        }
    }

    public function testListsAtMostTwentyRowsAndCountsAll(): void
    {
        $check = new J6InterestMismatch();
        $check->add([self::row(['644', 'final_withholding', 10000, 10000, 0], 0)]);
        for ($index = 1; $index <= 25; $index++) $check->add([self::row(['644', 'return', -100, null, null], $index)]);
        [$warning] = $check->warnings();
        self::assertSame([25, -2500, J6InterestMismatch::MAX_ROWS, ['source_id' => 'line:1', 'amount_cents' => -100]],
            [$warning['count'], $warning['amount_cents'], count($warning['rows']), $warning['rows'][0]]);
    }

    /** Náklady, osvobozené a jinak zdaněné výnosy se neposuzují. */
    public function testIgnoresOtherRows(): void
    {
        $check = new J6InterestMismatch();
        $other = self::row(['644', 'return', -1900, null, null], 1);
        $check->add([self::row(['644', 'final_withholding', 10000, 10000, 0], 0), ['kind' => 'expense'] + $other,
            ['classification' => ['regime' => 'exempt', 'method' => 'none']] + $other, ['classification' => ['regime' => 'subject', 'method' => 'already_taxed']] + $other]);
        self::assertSame([], $check->warnings());
    }

    private static function row(array $spec, int $index): array
    {
        [$account, $method, $amount, $gross, $withheld] = $spec;
        return ['id' => 'line:' . $index, 'kind' => 'revenue', 'account_code' => $account, 'amount_cents' => $amount,
            'classification' => ['regime' => 'subject', 'method' => $method],
            'decision' => ['facts' => $gross === null ? [] : ['gross_interest_cents' => $gross, 'withholding_cents' => $withheld]]];
    }
}
