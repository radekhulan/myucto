<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Service\Tax\Return\CsszPrehledXmlBuilder;
use MyInvoice\Service\Tax\Return\DpfoFilingDuty;
use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\Return\SocialInsuranceCalculator;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Přehled OSVČ za 2026 (OSVC26): oddíl F (ř. 35–37, element `zal`) a ř. 39/40 oddílu H
 * odvozené z výpočtu DPFO. Hodnoty podle oficiálního vzoru `api/xsd/osvc26-example.xml`
 * a Zadání pro programátory OSVC26.
 */
#[Group('integration')]
final class CsszPrehled2026SectionsFHTest extends TestCase
{
    /** @return array<string,mixed> */
    private function supplier(): array
    {
        return [
            'company_name' => 'Jan Novák',
            'street' => 'Krátká 12/3',
            'city' => 'Praha',
            'zip' => '110 00',
            'country_iso2' => 'CZ',
            'dic' => 'CZ7801011234',
            'cssz_vsdp' => '1234567890',
            'cssz_ossz_code' => '222',
        ];
    }

    /**
     * Podklad ve tvaru InsuranceSummaryService::build() pro vzor OSVC26 (600 000 Kč, celý rok).
     *
     * @param array<string,mixed> $taxReturn
     * @return array<string,mixed>
     */
    private function summary(float $base = 600000.0, array $taxReturn = ['required' => true, 'electronic' => false]): array
    {
        $social = (new SocialInsuranceCalculator())->compute(
            $base, false, 72000, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027),
        );
        return [
            'year' => 2026,
            'tax_base_7' => $base,
            'is_secondary' => false,
            'social' => $social,
            'tax_return' => $taxReturn,
            'rates' => ['social_assessment_pct' => 0.55, 'social_rate' => 0.292],
        ];
    }

    /** @param array<string,mixed> $summary */
    private function build(array $summary, array $meta = []): array
    {
        return (new CsszPrehledXmlBuilder())->build($this->supplier(), 2026, $summary, ['fill_date' => '2027-04-15'] + $meta);
    }

    private function element(string $xml, string $path): ?\DOMElement
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('o', 'http://schemas.cssz.cz/OSVC2026');
        $node = $xp->query($path)->item(0);
        return $node instanceof \DOMElement ? $node : null;
    }

    public function testSectionFMatchesOfficialSample(): void
    {
        $xml = $this->build($this->summary())['xml'];
        $zal = $this->element($xml, '/o:OSVC/o:prehledosvc/o:zal');
        self::assertNotNull($zal, 'Oddíl F (zal) chybí.');
        // Vzor: <zal ved="H" vz="27500" dp="8030" np="743" />
        self::assertSame('H', $zal->getAttribute('ved'));
        self::assertSame('27500', $zal->getAttribute('vz'));
        self::assertSame('8030', $zal->getAttribute('dp'));
        self::assertSame('743', $zal->getAttribute('np'));
        $validation = (new XmlSchemaValidator())->validate($xml, 'osvc26');
        self::assertSame('passed', $validation['status'], implode(' | ', $validation['errors']));
    }

    public function testSicknessPremiumBoundsOfRow37(): void
    {
        $calc = new SocialInsuranceCalculator();
        // Minimum: VZ 205 668 / 12 = 17 139 × 2,7 % = 463 → nad minimem; nulový základ dá stejné.
        $low = $calc->compute(0, false, 0, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(463.0, $low['monthly_sickness_premium']);
        // Strop: ř. 28 = 2 350 416 → 195 868 × 2,7 % = 5 288,44 → 5 289 Kč.
        $high = $calc->compute(9000000, false, 0, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(5289.0, $high['monthly_sickness_premium']);
        // Výkon méně než ve 4 měsících → 0.
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[] = ['month' => $m, 'activity_status' => $m <= 3 ? 'main' : 'inactive', 'social_participates' => $m <= 3];
        }
        $short = $calc->compute(100000, false, 0, false, null, TaxConstants::forYear(2026), $months, TaxConstants::forYear(2027));
        self::assertSame(0.0, $short['monthly_sickness_premium']);
        // Vedlejší SVČ pod rozhodnou částkou: bez důchodového pojištění ani nemocenské, oddíl F se nevyplňuje.
        $secondary = $calc->compute(50000, true, 0, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertSame(0.0, $secondary['monthly_sickness_premium']);
    }

    public function testRow37MinimumIs270InAdvanceYear2027(): void
    {
        // Vedlejší SVČ celý rok s VZ jen o málo nad minimem: 64 644 / 12 = 5 387 × 2,7 % = 146 → minimum 270 Kč (2027).
        $r = (new SocialInsuranceCalculator())->compute(117600, true, 0, false, null, TaxConstants::forYear(2026), [], TaxConstants::forYear(2027));
        self::assertTrue($r['participates']);
        self::assertSame(270.0, $r['monthly_sickness_premium']);
    }

    public function testRow39FollowsDpfoFilingDuty(): void
    {
        $xml = $this->build($this->summary(600000.0, ['required' => false, 'electronic' => false]))['xml'];
        self::assertSame('N', $this->element($xml, '//o:prizn/o:pov')?->textContent);
        self::assertSame('2027-08-02', $this->element($xml, '//o:prizn/o:meldat')?->textContent);

        $xml = $this->build($this->summary(600000.0, ['required' => true, 'electronic' => true]))['xml'];
        self::assertSame('A', $this->element($xml, '//o:prizn/o:pov')?->textContent);
        self::assertSame('A', $this->element($xml, '//o:prizn/o:elektr')?->textContent);
        $validation = (new XmlSchemaValidator())->validate($xml, 'osvc26');
        self::assertSame('passed', $validation['status'], implode(' | ', $validation['errors']));
    }

    public function testFilingDutyRuleOfSection38g(): void
    {
        $c = TaxConstants::forYear(2026);
        self::assertFalse(DpfoFilingDuty::required(50000, 0, $c), 'Příjmy 50 000 Kč hranici nepřesahují.');
        self::assertTrue(DpfoFilingDuty::required(50001, 0, $c));
        self::assertTrue(DpfoFilingDuty::required(10000, 1, $c), 'Daňová ztráta zakládá povinnost i pod hranicí.');
        self::assertFalse(DpfoFilingDuty::required(90000, 0, TaxConstants::forYear(2027)), 'Od 2027 je hranice 100 000 Kč.');

        $calc = (new DpfoReturnCalculator())->compute(
            ['s7_income' => 30000, 's7_expenses' => 18000, 'expense_mode' => 'pausal', 'expense_rate' => 60],
            [], [], $c,
        );
        self::assertFalse($calc['filing_duty']);
        $loss = (new DpfoReturnCalculator())->compute(
            ['s7_income' => 30000, 's7_expenses' => 40000, 'expense_mode' => 'actual', 'expense_rate' => 0],
            [], [], $c,
        );
        self::assertTrue($loss['filing_duty']);
    }
}
