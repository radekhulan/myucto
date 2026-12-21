<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoEpoXmlParser;
use MyInvoice\Service\Tax\Return\DppoForeignIncome;
use MyInvoice\Service\Tax\Return\DppoReconciliationDiffBuilder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zahraniční příjmy (ř. 210, 320, tabulka I) a samostatný základ daně (ř. 331 až 335).
 * Očekávané částky jsou spočtené ručně podle vzorců na tiskopisu a § 38f ZDP.
 */
final class DppoForeignIncomeTest extends TestCase
{
    /** Dividenda 100 000 Kč ve výsledku hospodaření: do obecného základu nepatří, daň 15 % zvlášť. */
    public function testDividendIsTaxedInSeparateBaseWithoutRaisingAdvances(): void
    {
        $without = $this->calc(['vh' => 1_000_000]);
        $with = $this->calc(['vh' => 1_100_000], [
            'manual_decrease_items' => [['text' => 'Zahraniční dividenda', 'amount' => 100_000, 'line' => 130]],
            'separate_base_items' => [['country' => 'SK', 'text' => 'Podíl na zisku', 'amount' => 100_000]],
        ]);
        $l = $this->lines($with);

        self::assertSame(1_000_000.0, $l[200]);
        self::assertSame([331 => 100_000.0, 333 => 15_000.0, 334 => 0.0, 335 => 15_000.0], array_intersect_key($l, array_flip([331, 333, 334, 335])));
        self::assertSame(225_000.0, $l[340]);
        self::assertSame(210_000.0, $l[360], 'Zálohy se počítají bez daně ze samostatného základu.');
        self::assertSame($without['next_advances'], $with['next_advances']);
        self::assertSame(225_000.0, $with['balance_due']);
        self::assertStringNotContainsString('ř. 130', implode("\n", $with['warnings']));

        $o = $this->xml($with)->getElementsByTagName('VetaO')->item(0);
        self::assertSame('210000', $o->getAttribute('kc_ii320_330'));
        self::assertSame('15', $o->getAttribute('kc_ii_332'));
        self::assertSame('15000', $o->getAttribute('kc_ii_335'));
        self::assertSame('225000', $o->getAttribute('kc_ii_340'));
    }

    public function testSeparateBaseUsesAcquisitionCostRoundingAndCreditPerIncome(): void
    {
        $r = DppoForeignIncome::separate(DppoForeignIncome::inputs(['separate_base_items' => [
            // Vypořádací podíl 90 500 − 50 000 = 40 500; strop zápočtu 6 075.
            ['country' => 'AT', 'text' => 'Vypořádací podíl', 'amount' => 90_500, 'acquisition_cost' => 50_000, 'foreign_tax' => 9_000],
            // Dividenda 10 400, daň 520 se započte celá.
            ['country' => 'SK', 'text' => 'Dividenda', 'amount' => 10_400, 'foreign_tax' => 520],
            // Nabývací cena nad příjmem ostatní příjmy nesnižuje.
            ['country' => 'PL', 'text' => 'Likvidační zůstatek', 'amount' => 5_000, 'acquisition_cost' => 20_000],
        ]]));

        self::assertSame(['base' => 50_000.0, 'tax' => 7_500.0, 'credit' => 6_595.0, 'total' => 905.0], $r);
    }

    /** Ztráta z běžné činnosti dani ze samostatného základu nebrání (dokumentace XSD k ř. 340). */
    public function testTaxLossStillReportsSeparateBaseTax(): void
    {
        $r = $this->calc(['vh' => -50_000], [
            'separate_base_items' => [['country' => 'SK', 'text' => 'Podíl na zisku', 'amount' => 20_000, 'foreign_tax' => 1_000]],
            'foreign_tax_states' => [['country' => 'DE', 'tax' => 5_000, 'income' => 30_000, 'expenses' => 0]],
        ]);
        self::assertSame(2_000.0, $r['tax']);
        self::assertStringContainsString('Při daňové ztrátě se zahraniční daň nezapočítává', implode("\n", $r['warnings']));

        $dom = $this->xml($r);
        $o = $dom->getElementsByTagName('VetaO')->item(0);
        self::assertSame('2000', $o->getAttribute('kc_ii_340'));
        self::assertSame('0', $o->getAttribute('kc_ii_360'));
        foreach (['kc_ii300_310', 'kc_ii310_320', 'kc_ii320_330'] as $attribute) {
            self::assertFalse($o->hasAttribute($attribute), $attribute);
        }
        self::assertSame(0, $dom->getElementsByTagName('VetaN')->length);
    }

    public function testExemptIncomeReducesLine220AndMayTurnItToLoss(): void
    {
        $r = $this->calc(['vh' => 500_000], ['foreign_exempt_items' => [
            ['country' => 'DE', 'text' => 'Stálá provozovna', 'amount' => 200_000],
            ['country' => 'AT', 'text' => 'Ztráta provozovny', 'amount' => -50_000],
        ]]);
        $l = $this->lines($r);
        self::assertSame([200 => 500_000.0, 210 => 150_000.0, 220 => 350_000.0, 250 => 350_000.0], array_intersect_key($l, array_flip([200, 210, 220, 250])));
        self::assertSame(73_500.0, $r['tax']);
        self::assertSame(350_000.0, $r['summary']['base_after_partners'], 'Ztráta a její evidence se řídí ř. 220.');

        $dom = $this->xml($r);
        self::assertSame('150000', $dom->getElementsByTagName('VetaO')->item(0)->getAttribute('kc_ii250_210'));
        self::assertSame(['210', '210'], array_map(static fn (\DOMElement $e): string => $e->getAttribute('c_radku'), iterator_to_array($dom->getElementsByTagName('VetaR'))));
        self::assertSame('AT Ztráta provozovny (-50 000 Kč)', $dom->getElementsByTagName('VetaR')->item(1)->getAttribute('t_prilohy'));

        $loss = $this->calc(['vh' => 100_000], ['foreign_exempt_items' => [['country' => 'DE', 'text' => 'Provozovna', 'amount' => 160_000]]]);
        $o = $this->xml($loss)->getElementsByTagName('VetaO')->item(0);
        self::assertSame('-60000', $o->getAttribute('kc_ii_220'));
        self::assertFalse($o->hasAttribute('kc_ii320_330'), 'Ř. 330 se při ztrátě na ř. 220 nevyplňuje, i když je ř. 200 kladný.');
    }

    /** Prostý zápočet: strop se počítá za každý stát zvlášť (§ 38f), úplný zápočet bez stropu státu. */
    public function testCreditIsLimitedPerStateAndTransferredToTableI(): void
    {
        $r = $this->calc(['vh' => 1_000_000], [
            'foreign_tax_full' => 1_000,
            'foreign_tax_states' => [
                // 210 000 × 100 000 / 1 000 000 = 21 000, zaplaceno 30 000.
                ['country' => 'DE', 'tax' => 30_000, 'income' => 150_000, 'expenses' => 50_000],
                // Strop 10 500, zaplaceno 5 000.
                ['country' => 'SK', 'tax' => 5_000, 'income' => 50_000, 'expenses' => 0],
                // Ztráta ve státě zdroje: ř. 7 se nevyplňuje.
                ['country' => 'PL', 'tax' => 2_000, 'income' => 10_000, 'expenses' => 15_000],
            ],
        ]);
        $l = $this->lines($r);
        self::assertSame(27_000.0, $l[320]);
        self::assertSame(183_000.0, $l[340]);
        self::assertSame(183_000.0, $l[360]);

        $dom = $this->xml($r);
        $n = $dom->getElementsByTagName('VetaN')->item(0);
        self::assertSame(['3', '1000', '37000', '26000', '27000', '11000'], array_map($n->getAttribute(...), ['poc_zvl_pr_i', 'pr1i_1', 'pr1i_2', 'pr1i_3', 'pr1i_4', 'kc_dppd17_g17']));
        $z = $dom->getElementsByTagName('VetaZ');
        self::assertSame(['DE', '210000', '1000000', '30000', '150000', '50000', '100000', '21000'], array_map($z->item(0)->getAttribute(...),
            ['zvl_pr_i_k_stat', 'zvl_pr_i_r1', 'zvl_pr_i_r2', 'zvl_pr_i_r3', 'zvl_pr_i_r4', 'zvl_pr_i_r5', 'zvl_pr_i_r6', 'zvl_pr_i_r7']));
        self::assertFalse($z->item(2)->hasAttribute('zvl_pr_i_r7'));
        $d = $dom->getElementsByTagName('VetaD')->item(0);
        self::assertSame('3', $d->getAttribute('sam_pr'));
        self::assertSame('1', $d->getAttribute('p_pr_2od'));
        self::assertSame('183000', $dom->getElementsByTagName('VetaO')->item(0)->getAttribute('kc_ii320_330'));
    }

    public function testCreditNeverExceedsTaxOnLine310(): void
    {
        $r = $this->calc(['vh' => 100_000], ['foreign_tax_full' => 50_000]);
        self::assertSame(21_000.0, $this->lines($r)[320]);
        self::assertSame(0.0, $r['tax']);
        self::assertSame('29000', $this->xml($r)->getElementsByTagName('VetaN')->item(0)->getAttribute('kc_dppd17_g17'));
    }

    public function testProjectionUsesSameForeignIncome(): void
    {
        $inputs = [
            'foreign_exempt_items' => [['country' => 'DE', 'text' => 'Provozovna', 'amount' => 100_000]],
            'foreign_tax_full' => 7_000,
            'separate_base_items' => [['country' => 'SK', 'text' => 'Dividenda', 'amount' => 10_000]],
        ];
        $projected = $this->calc(['vh' => 900_000, 'closing_projection' => ['is_projection' => true, 'vh_projected' => 800_000]], $inputs);
        self::assertSame($this->calc(['vh' => 800_000], $inputs)['tax'], $projected['projection']['projected_tax']);
    }

    public function testMismatchWithLine130IsReported(): void
    {
        $only130 = $this->calc(['vh' => 100_000], ['manual_decrease_items' => [['text' => 'Dividenda', 'amount' => 10_000, 'line' => 130]]]);
        self::assertStringContainsString('samostatný základ daně je prázdný', implode("\n", $only130['warnings']));
        $onlyBase = $this->calc(['vh' => 100_000], ['separate_base_items' => [['country' => 'SK', 'text' => 'Dividenda', 'amount' => 10_000]]]);
        self::assertStringContainsString('jinak se zdaní dvakrát', implode("\n", $onlyBase['warnings']));
    }

    /** Přiznání bez zahraničních příjmů nedostane nové řádky ani klíče (uložené výpočty a důkazy 504). */
    public function testReturnWithoutForeignIncomeIsUnchanged(): void
    {
        $r = $this->calc(['vh' => 100_000]);
        self::assertSame([], array_intersect(array_column($r['lines'], 'line'), [210, 220, 320, 331, 333, 334, 335]));
        self::assertArrayNotHasKey('foreign_tax_credit', $r);
        self::assertSame([], DppoForeignIncome::inputs(['foreign_exempt_items' => [['country' => '', 'text' => '', 'amount' => 0]], 'foreign_tax_full' => 0]));
    }

    public function testParserAndReconciliationReadOwnXmlBack(): void
    {
        $r = $this->calc(['vh' => 1_000_000], [
            'foreign_exempt_items' => [['country' => 'DE', 'text' => 'Provozovna', 'amount' => 100_000]],
            'foreign_tax_full' => 1_000,
            'foreign_tax_states' => [['country' => 'SK', 'tax' => 5_000, 'income' => 50_000, 'expenses' => 1_000]],
            'separate_base_items' => [['country' => 'SK', 'text' => 'Dividenda', 'amount' => 10_000]],
        ]);
        $parsed = (new DppoEpoXmlParser())->parse((string) $this->xml($r)->saveXML());
        self::assertSame(['foreign_tax_full' => 1_000, 'foreign_tax_states' => [['country' => 'SK', 'tax' => 5_000, 'income' => 50_000, 'expenses' => 1_000]]], $parsed['foreign_tax']);
        $diff = (new DppoReconciliationDiffBuilder())->build($r['lines'], DppoReconciliationDiffBuilder::filedLines($parsed));
        self::assertSame(0, $diff['mismatched'], json_encode(array_filter($diff['rows'], static fn (array $row): bool => !$row['match'])));
        self::assertNotContains('kc_ii_331', array_keys($parsed['extra']));
    }

    /** @param array<string,mixed> $inputs */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputsAreRejected(array $inputs, string $message): void
    {
        $this->expectException(TaxReturnException::class);
        $this->expectExceptionMessage($message);
        DppoForeignIncome::inputs($inputs);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string}> */
    public static function invalidInputs(): iterable
    {
        yield 'neznámý stát' => [['foreign_exempt_items' => [['country' => 'XQ', 'amount' => 1]]], 'není v číselníku'];
        yield 'chybí stát' => [['separate_base_items' => [['text' => 'Dividenda', 'amount' => 1]]], 'vyplňte stát'];
        yield 'stát dvakrát' => [['foreign_tax_states' => [['country' => 'DE', 'tax' => 1, 'income' => 2], ['country' => 'de', 'tax' => 1, 'income' => 2]]], 'vícekrát'];
        yield 'daň bez příjmu' => [['foreign_tax_states' => [['country' => 'DE', 'tax' => 1]]], 'hrubé příjmy'];
        yield 'záporná daň' => [['foreign_tax_full' => -1], 'bez znaménka minus'];
        yield 'text místo částky' => [['separate_base_items' => [['country' => 'DE', 'amount' => 'sto']]], 'v korunách'];
        yield 'jiný tvar' => [['foreign_tax_states' => ['DE']], 'formát'];
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $inputs
     * @return array<string,mixed>
     */
    private function calc(array $data, array $inputs = []): array
    {
        return (new DppoReturnCalculator())->compute(
            $data + ['period' => ['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']],
            $inputs,
            TaxConstants::forYear(2025),
        );
    }

    /** @return array<int,float> */
    private function lines(array $result): array
    {
        return array_column($result['lines'], 'value', 'line');
    }

    private function xml(array $result): \DOMDocument
    {
        $built = (new DppoXmlBuilder())->build(
            ['company_name' => 'Syntetická s.r.o.', 'ic' => '12345678', 'dic' => 'CZ12345678', 'financial_office_code' => '451', 'city' => 'Praha', 'zip' => '11000', 'street' => 'Testovací 1', 'country_iso2' => 'CZ'],
            2025, $result, ['zdobd_od' => '01.01.2025', 'zdobd_do' => '31.12.2025'],
        );
        $validation = (new XmlSchemaValidator())->validate($built['xml'], 'dppdp9');
        self::assertSame('passed', $validation['status'], implode("\n", $validation['errors']));
        $dom = new \DOMDocument();
        $dom->loadXML($built['xml']);
        return $dom;
    }
}
