<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\Return\DpfoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Výdaje § 10 se omezují příjmem za druh příjmu (§ 10 odst. 4 ZDP), ne za položku. */
final class Section10RowsTest extends TestCase
{
    /** @return iterable<string, array{list<array<string,mixed>>, float, int, ?string}> položky, základ, počet řádků přílohy, upozornění */
    public static function cases(): iterable
    {
        $gain = ['income' => 100000, 'expenses' => 40000];
        $loss = ['income' => 50000, 'expenses' => 80000];
        $car = ['kind_code' => 'C', 'text' => 'Prodej auta'];
        yield 'stejný druh' => [[$car + $gain, $car + $loss], 30000.0, 1, null];
        yield 'jedna souhrnná' => [[$car + ['income' => 150000, 'expenses' => 120000]], 30000.0, 1, null];
        yield 'různé druhy' => [[$car + $gain, ['kind_code' => 'D', 'text' => 'Prodej akcií'] + $loss], 60000.0, 2, null];
        yield 'ziskové položky zůstanou samostatné' => [[$car + $gain, $car + $gain], 120000.0, 2, null];
        yield 'společné jmění druh nemění' => [[$car + $gain, $car + ['code' => 'S'] + $loss], 30000.0, 1, null];
        yield 'zahraniční zvlášť' => [[$car + $gain, $car + ['code' => 'Z'] + $loss], 60000.0, 2, 'kódem P'];
        yield 'obě zahraniční' => [[$car + ['code' => 'Z'] + $gain, $car + ['code' => 'Z'] + $loss], 30000.0, 1, null];
        yield 'F stejný popis' => [[['kind_code' => 'F', 'text' => 'Výhry  v kasinu'] + $gain, ['kind_code' => 'F', 'text' => 'výhry v kasinu'] + $loss], 30000.0, 1, null];
        yield 'F různý popis' => [[['kind_code' => 'F', 'text' => 'Výhry v kasinu'] + $gain, ['kind_code' => 'F', 'text' => 'Odstupné'] + $loss], 60000.0, 2, 'stejný konkrétní popis'];
        yield 'F obecný popis' => [[['kind_code' => 'F', 'text' => 'Ostatní příjmy'] + $gain, ['kind_code' => 'F', 'text' => 'Ostatní příjmy'] + $loss], 60000.0, 2, 'stejný konkrétní popis'];
        yield 'bez druhu' => [[['text' => 'Prodej'] + $gain, ['text' => 'Prodej'] + $loss], 60000.0, 2, null];
    }

    /** @param list<array<string,mixed>> $items */
    #[DataProvider('cases')]
    public function testCalculatorAndXmlShareTheLimit(array $items, float $base, int $rows, ?string $warning): void
    {
        $calc = (new DpfoReturnCalculator())->compute(['expense_mode' => 'actual'], ['s10_items' => $items], [], ['year' => 2025] + TaxConstants::forYear(2025));
        self::assertSame($base, $calc['s10']['base']);
        self::assertSame($base, $calc['fields']['kc_zd10']);
        $sectionWarnings = implode("\n", array_filter($calc['warnings'], static fn (string $w): bool => str_contains($w, 'Ostatní příjmy § 10, druh')));
        $warning === null ? self::assertSame('', $sectionWarnings) : self::assertStringContainsString($warning, $sectionWarnings);

        $xml = (new DpfoXmlBuilder())->build(['financial_office_code' => '451'], 2025, $calc)['xml'];
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $nodes = iterator_to_array($dom->getElementsByTagName('VetaJ'));
        self::assertCount($rows, $nodes);
        $summary = $dom->getElementsByTagName('VetaV')->item(0);
        self::assertInstanceOf(\DOMElement::class, $summary);
        // Kontroly EPO: ř. 209 = ř. 207 − ř. 208 = součet kladných rozdílů, sloupce 2 a 3 = zadané úhrny.
        $sum = static fn (string $attribute): int => (int) array_sum(array_map(static fn (\DOMElement $j): int => (int) $j->getAttribute($attribute), $nodes));
        self::assertSame((int) $base, (int) $summary->getAttribute('kc_zd10p'));
        self::assertSame((int) $base, array_sum(array_map(static fn (\DOMElement $j): int => max(0, (int) $j->getAttribute('rozdil10')), $nodes)));
        self::assertSame((int) $base, (int) $summary->getAttribute('kc_prij10') - (int) $summary->getAttribute('kc_vyd10'));
        self::assertSame((int) array_sum(array_column($items, 'income')), $sum('prijmy10'));
        self::assertSame((int) array_sum(array_column($items, 'expenses')), $sum('vydaje10'));
    }

    public function testMergedRowKeepsCodeAndDescriptions(): void
    {
        $calc = (new DpfoReturnCalculator())->compute(['expense_mode' => 'actual'], ['s10_items' => [
            ['kind_code' => 'C', 'text' => 'Obraz', 'income' => 100, 'expenses' => 0],
            ['kind_code' => 'D', 'text' => '', 'income' => 10, 'expenses' => 0],
            ['kind_code' => 'C', 'code' => 'S', 'text' => 'Loď', 'income' => 0, 'expenses' => 50],
            ['kind_code' => '', 'text' => 'Bez druhu', 'income' => 5, 'expenses' => 0],
        ]], [], ['year' => 2025] + TaxConstants::forYear(2025));
        self::assertSame(['Obraz, Loď', 'S', [1, 3]], [$calc['s10_items'][0]['text'], $calc['s10_items'][0]['code'], $calc['s10_items'][0]['item_numbers']]);
        $warnings = implode("\n", (new DpfoXmlBuilder())->build(['financial_office_code' => '451'], 2025, $calc)['warnings']);
        self::assertStringContainsString('č. 2 nemá(jí) vyplněný druh příjmu', $warnings);
        self::assertStringContainsString('č. 4 nemá(jí) vyplněný kód druhu', $warnings);
    }

    public function testRoundingAloneDoesNotJoinRows(): void
    {
        $calc = (new DpfoReturnCalculator())->compute(['expense_mode' => 'actual'], ['s10_items' => [
            ['kind_code' => 'C', 'text' => 'Obraz', 'income' => 100.60, 'expenses' => 10],
            ['kind_code' => 'C', 'text' => 'Loď', 'income' => 100.60, 'expenses' => 10],
        ]], [], ['year' => 2025] + TaxConstants::forYear(2025));
        self::assertSame(['Obraz', 'Loď'], array_column($calc['s10_items'], 'text'));
    }
}
