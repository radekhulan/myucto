<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Service\Submission\AgendaReceiptCapability;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Tax\Return\CsszPrehledForm;
use MyInvoice\Service\Tax\Return\CsszPrehledXmlBuilder;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Epic DP v2 (issue #19), Fáze 3 — vygenerovaná datová věta ČSSZ „Přehled OSVČ"
 * musí projít validací proti schématu ČSSZ svého ročníku (2025: api/xsd/osvc25.xsd,
 * 2026: api/xsd/osvc26.xsd, obě s importem baseTypes2.xsd). Ročník → schéma drží
 * CsszPrehledForm; XSD jsou v repu, takže se nové testy nepřeskakují.
 */
#[Group('integration')]
final class CsszPrehledXmlBuilderXsdTest extends TestCase
{
    private function sampleSupplier(): array
    {
        return [
            'company_name' => 'Jan Novák',
            'street' => 'Krátká 12/3',
            'street_number_pop' => '',
            'street_number_orient' => '',
            'city' => 'Praha',
            'zip' => '110 00',
            'country_iso2' => 'CZ',
            'dic' => 'CZ7801011234', // RČ 780101/1234 → 1978-01-01
            'data_box_id' => 'abcdefg',
            'email' => 'jan@example.com',
            'phone' => '+420 601 002 003',
            'cssz_vsdp' => '1234567890',
            'cssz_ossz_code' => '222',
        ];
    }

    /** Přehled pojistného ve tvaru InsuranceSummaryService::build() (hlavní činnost). */
    private function sampleSummary(bool $secondary = false): array
    {
        // Konzistentní data: VZ = 55 % daňového základu (nad minimem), pojistné 29,2 % VZ.
        return [
            'year' => 2025,
            'tax_base_7' => 480000.0,
            'is_secondary' => $secondary,
            'social' => [
                'assessment_base' => 264000.0, // 0.55 × 480000
                'min_base' => 160000.0,
                'insurance' => 77088.0,        // 0.292 × 264000
                'advances_paid' => 60000.0,
                'balance_due' => 17088.0,
                'monthly_advance' => 6424.0,
                'participates' => true,
            ],
            'rates' => ['social_assessment_pct' => 0.55, 'social_rate' => 0.292],
        ];
    }

    private function buildXml(bool $secondary = false, array $meta = []): array
    {
        return (new CsszPrehledXmlBuilder())->build(
            $this->sampleSupplier(),
            2025,
            $this->sampleSummary($secondary),
            ['productVersion' => '1.0', 'fill_date' => '2026-04-15'] + $meta,
        );
    }

    public function testCannotBuildReturnForYearWithoutPublishedSchema(): void
    {
        $this->expectException(TaxReturnException::class);
        $this->expectExceptionMessage('za rok 2027');
        (new CsszPrehledXmlBuilder())->build($this->sampleSupplier(), 2027, $this->sampleSummary());
    }

    /** Ročník → form_code je jediné místo pravidla; validátor má XSD pro každý ročník. */
    public function testEverySupportedYearHasSchemaAndAgenda(): void
    {
        $validator = new XmlSchemaValidator();
        foreach (CsszPrehledForm::supportedYears() as $year) {
            $form = CsszPrehledForm::forYear($year);
            self::assertSame(sprintf('osvc%02d', $year % 100), $form['form_code']);
            self::assertSame('http://schemas.cssz.cz/OSVC' . $year, $form['namespace']);
            self::assertSame($form['xsd'], CsszPrehledForm::SCHEMA_FILES[$form['form_code']]);
            self::assertSame($form['form_code'], CsszPrehledForm::AGENDA_SCHEMAS[strtoupper($form['form_code'])]);
            self::assertTrue($validator->hasSchema($form['form_code']), $form['form_code']);
            self::assertTrue((new SubmissionArtifactValidator($validator))->hasSchemaFor(strtoupper($form['form_code'])));
            self::assertSame(AgendaReceiptCapability::ProcessingProtocol, AgendaReceiptCapability::forAgenda(strtoupper($form['form_code'])));
        }
        self::assertSame([2025, 2026], CsszPrehledForm::supportedYears());
    }

    /** @param array<string,mixed> $meta */
    private function build2026(array $meta = [], ?array $summary = null): array
    {
        $summary ??= $this->sampleSummary();
        $summary['year'] = 2026;
        return (new CsszPrehledXmlBuilder())->build(
            $this->sampleSupplier(),
            2026,
            $summary,
            ['productVersion' => '1.0', 'fill_date' => '2027-04-15'] + $meta,
        );
    }

    private function assertValid(string $xml, string $formCode): void
    {
        $validation = (new XmlSchemaValidator())->validate($xml, $formCode);
        self::assertSame('passed', $validation['status'], 'XSD chyby: ' . implode(' | ', $validation['errors']));
    }

    /** Přehled za 2026 = datová věta OSVC26 (nový namespace, povinný oddíl H). */
    public function test2026UsesOsvc26AndPassesItsSchema(): void
    {
        $xml = $this->build2026()['xml'];
        self::assertStringContainsString('xmlns="http://schemas.cssz.cz/OSVC2026"', $xml);
        self::assertStringContainsString('rok="2026"', $xml);
        $this->assertValid($xml, 'osvc26');
        // Věta OSVC26 není platná OSVC25 (jiný namespace), validace musí jít podle ročníku.
        self::assertSame('failed', (new XmlSchemaValidator())->validate($xml, 'osvc25')['status']);
    }

    /** OSVC26.xsd: `prizn` i `prizn/pov` (ř. 39) jsou povinné; bez nich věta neprojde. */
    public function test2026EmitsMandatoryPriznSection(): void
    {
        $xml = $this->build2026()['xml'];
        $prizn = $this->extractBlock($xml, 'prizn');
        self::assertStringContainsString('<pov>A</pov>', $prizn);
        self::assertStringNotContainsString('<por>', $prizn);
        self::assertStringNotContainsString('<meldat>', $prizn);

        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $node = $dom->getElementsByTagName('prizn')->item(0);
        $node->parentNode->removeChild($node);
        self::assertSame('failed', (new XmlSchemaValidator())->validate((string) $dom->saveXML(), 'osvc26')['status']);
    }

    /** DV_OSVC26 `prizn.meldat`: při ř. 39 = „N" se vždy dodá 2. 8. 2027. */
    public function test2026NonFilerGetsFixedDeadline(): void
    {
        $xml = $this->build2026(['tax_return_required' => false, 'tax_advisor' => true])['xml'];
        $prizn = $this->extractBlock($xml, 'prizn');
        self::assertStringContainsString('<pov>N</pov>', $prizn);
        self::assertStringContainsString('<meldat>2027-08-02</meldat>', $prizn);
        // ř. 40 a 41 jsou aktivní jen při ř. 39 = „A".
        self::assertStringNotContainsString('<por>', $prizn);
        $this->assertValid($xml, 'osvc26');
    }

    public function test2026TaxAdvisorAndExtendedDeadline(): void
    {
        $xml = $this->build2026(['tax_advisor' => true, 'extended_deadline' => '2027-10-01'])['xml'];
        $prizn = $this->extractBlock($xml, 'prizn');
        self::assertMatchesRegularExpression('#<pov>A</pov>\s*<por>A</por>\s*<meldat>2027-10-01</meldat>#', $prizn);
        $this->assertValid($xml, 'osvc26');
    }

    /** Přehled za 2025 zůstává OSVC25 (oddíl H nepovinný, nevyplňuje se). */
    public function test2025StaysOsvc25(): void
    {
        $xml = $this->buildXml()['xml'];
        self::assertStringContainsString('xmlns="http://schemas.cssz.cz/OSVC2025"', $xml);
        self::assertStringNotContainsString('<prizn>', $xml);
        $this->assertValid($xml, 'osvc25');
        self::assertSame('failed', (new XmlSchemaValidator())->validate($xml, 'osvc26')['status']);
    }

    /** Oficiální vzor ČSSZ (api/xsd/osvc26-example.xml) projde stejným schématem jako náš výstup. */
    public function testOfficialSample2026PassesSchema(): void
    {
        $this->assertValid($this->officialSample2026(), 'osvc26');
    }

    /**
     * Scénář vzoru OSVC26 (hlavní SVČ celý rok, základ 600 000 Kč, zálohy 72 000 Kč) dává
     * v oddílu D stejná čísla jako vzor ČSSZ. Prázdná hodnota = 0 (vzor nechává vzza prázdné).
     */
    public function test2026MatchesOfficialSampleAmounts(): void
    {
        $summary = [
            'year' => 2026,
            'tax_base_7' => 600000.0,
            'is_secondary' => false,
            'social' => [
                'min_base' => 205668.0,
                'max_base' => 2350416.0,
                'advances_paid' => 72000.0,
                'participates' => true,
            ],
            'rates' => ['social_assessment_pct' => 0.55, 'social_rate' => 0.292],
        ];
        $ours = $this->pvvValues($this->build2026([], $summary)['xml']);
        self::assertSame($this->pvvValues($this->officialSample2026()), $ours);
    }

    private function officialSample2026(): string
    {
        $path = dirname(__DIR__, 3) . '/xsd/osvc26-example.xml';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    /** @return array<string,float> */
    private function pvvValues(string $xml): array
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $pvv = $dom->getElementsByTagName('pvv')->item(0);
        self::assertInstanceOf(\DOMElement::class, $pvv);
        $out = ['pri' => (float) $pvv->getAttribute('pri')];
        foreach ($pvv->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            if ($child->hasAttribute('h') || $child->hasAttribute('v')) {
                $out[$child->localName . '.h'] = (float) $child->getAttribute('h');
                $out[$child->localName . '.v'] = (float) $child->getAttribute('v');
            } else {
                $out[$child->localName] = (float) trim($child->textContent);
            }
        }
        return $out;
    }

    /** ř. 27 minimální VZ = ř. 25, je-li vyšší než zákonné minimum (Zadání OSVC25 i OSVC26). */
    public function testMinimumBaseLineTakesComputedBaseWhenHigher(): void
    {
        $xml = $this->buildXml()['xml'];
        self::assertStringContainsString('<mvz>264000</mvz>', $xml);
        // Při nízkém základu zůstává zákonné minimum.
        $summary = $this->sampleSummary();
        $summary['tax_base_7'] = 100000.0;
        $low = (new CsszPrehledXmlBuilder())->build($this->sampleSupplier(), 2025, $summary, [])['xml'];
        self::assertStringContainsString('<mvz>160000</mvz>', $low);
        self::assertStringContainsString('<uvz>160000</uvz>', $low);
    }

    /** ř. 24 a 26 se při jediném druhu činnosti nevyplňují (Zadání OSVC25/26). */
    public function testSplitLinesStayEmptyForSingleActivity(): void
    {
        $xml = $this->buildXml()['xml'];
        self::assertMatchesRegularExpression('/<rdza h="" v=""\s*\/>/', $xml);
        self::assertMatchesRegularExpression('/<dvz h="" v=""\s*\/>/', $xml);
        self::assertMatchesRegularExpression('/<vvz h="264000" v=""\s*\/>/', $xml);
    }

    public function testStructure(): void
    {
        $xml = $this->buildXml()['xml'];
        self::assertStringContainsString('xmlns="http://schemas.cssz.cz/OSVC2025"', $xml);
        self::assertStringContainsString('for="prehledosvc"', $xml);
        self::assertStringContainsString('dep="222"', $xml);
        self::assertStringContainsString('vsdp="1234567890"', $xml);
        self::assertStringContainsString('typ="N"', $xml);
        self::assertStringContainsString('bno="7801011234"', $xml);
        self::assertStringContainsString('den="1978-01-01"', $xml);
        self::assertStringContainsString('<druc>H</druc>', $xml);
        self::assertStringContainsString('pri="480000"', $xml); // daňový základ (atribut pvv)
        self::assertStringContainsString('<poj>77088</poj>', $xml);
        self::assertStringContainsString('<ned>17088</ned>', $xml);
        self::assertStringContainsString('<uvz>264000</uvz>', $xml);
    }

    public function testAcademicTitleUsesDedicatedCsszAttribute(): void
    {
        $supplier = $this->sampleSupplier();
        $supplier['company_name'] = 'MUDr. Josef Novák';
        $xml = (new CsszPrehledXmlBuilder())->build($supplier, 2025, $this->sampleSummary(), [])['xml'];
        self::assertStringContainsString('sur="Novák"', $xml);
        self::assertStringContainsString('fir="Josef"', $xml);
        self::assertStringContainsString('tit="MUDr."', $xml);
    }

    public function testPersonTitleFromSettingsTakesPrecedence(): void
    {
        $supplier = $this->sampleSupplier();
        $supplier['person_title'] = 'Ing.';
        $xml = (new CsszPrehledXmlBuilder())->build($supplier, 2025, $this->sampleSummary(), [])['xml'];
        self::assertStringContainsString('tit="Ing."', $xml);

        $supplier['company_name'] = 'MUDr. Josef Novák';
        $xml = (new CsszPrehledXmlBuilder())->build($supplier, 2025, $this->sampleSummary(), [])['xml'];
        self::assertStringContainsString('tit="Ing."', $xml);
        self::assertStringContainsString('sur="Novák"', $xml);
    }

    public function testMaximumAssessmentBaseIsReflectedInCsszXml(): void
    {
        $summary = $this->sampleSummary();
        $summary['tax_base_7'] = 10000000.0;
        $summary['social']['max_base'] = 2234736.0;
        $xml = (new CsszPrehledXmlBuilder())->build($this->sampleSupplier(), 2025, $summary, [])['xml'];
        self::assertStringContainsString('<uvz>2234736</uvz>', $xml);
        self::assertStringContainsString('<poj>652543</poj>', $xml);
    }

    /** 400 000 × 0,55 je ve float 220000.00000000003; VZ ani pojistné nesmí vyskočit o korunu. */
    public function testAssessmentBaseRoundingIgnoresFloatNoise(): void
    {
        $summary = $this->sampleSummary();
        $summary['tax_base_7'] = 400000.0;
        $xml = (new CsszPrehledXmlBuilder())->build($this->sampleSupplier(), 2025, $summary, [])['xml'];
        self::assertStringContainsString('<uvz>220000</uvz>', $xml);
        self::assertStringContainsString('<poj>64240</poj>', $xml);
    }

    public function testSecondaryActivityUsesVColumn(): void
    {
        $xml = $this->buildXml(true)['xml'];
        self::assertStringContainsString('<druc>V</druc>', $xml);
        // Vyměřovací základ ve sloupci vedlejší (v), hlavní (h) prázdný.
        self::assertMatchesRegularExpression('/<vvz h="" v="264000"\s*\/>/', $xml);
    }

    public function testPassesXsd(): void
    {
        $validator = new XmlSchemaValidator();
        if (!$validator->hasSchema('osvc25')) {
            self::markTestSkipped('XSD osvc25.xsd není k dispozici.');
        }
        $validation = $validator->validate($this->buildXml()['xml'], 'osvc25');
        self::assertSame('passed', $validation['status'], 'XSD chyby: ' . implode(' | ', $validation['errors']));
        self::assertEmpty($validation['errors']);
    }

    public function testSecondaryPassesXsd(): void
    {
        $validator = new XmlSchemaValidator();
        if (!$validator->hasSchema('osvc25')) {
            self::markTestSkipped('XSD osvc25.xsd není k dispozici.');
        }
        $validation = $validator->validate($this->buildXml(true)['xml'], 'osvc25');
        self::assertSame('passed', $validation['status'], 'XSD chyby: ' . implode(' | ', $validation['errors']));
    }

    /** Vedlejší činnost bez účasti (pod rozhodnou částkou) → VZ, minimum i pojistné 0. */
    public function testNonParticipatingZeroesAll(): void
    {
        $summary = [
            'year' => 2025,
            'tax_base_7' => 40000.0,
            'is_secondary' => true,
            'social' => [
                'assessment_base' => 0.0,
                'min_base' => 133434.0, // konstanta minima (nezaokrouhluje se na 0)
                'insurance' => 0.0,
                'advances_paid' => 0.0,
                'balance_due' => 0.0,
                'participates' => false,
            ],
            'rates' => ['social_assessment_pct' => 0.55, 'social_rate' => 0.292],
        ];
        $built = (new CsszPrehledXmlBuilder())->build($this->sampleSupplier(), 2025, $summary, ['fill_date' => '2026-04-15']);
        // mvz musí být 0 (jinak uvz=0 < mvz poruší cross-kontrolu uvz=max(vvz,mvz)).
        self::assertStringContainsString('<mvz>0</mvz>', $built['xml']);
        self::assertStringContainsString('<uvz>0</uvz>', $built['xml']);
        self::assertStringContainsString('<poj>0</poj>', $built['xml']);
        $validator = new XmlSchemaValidator();
        if ($validator->hasSchema('osvc25')) {
            self::assertSame('passed', $validator->validate($built['xml'], 'osvc25')['status']);
        }
    }

    /**
     * OSVČ zahájená v půli roku (hlavní činnost od července) → mesc/mesv = 6, měsíce
     * leden–červen v hlavc bloku prázdné (neaktivní), červenec–prosinec 'A'.
     */
    public function testMidYearStartUsesRealMonthCounts(): void
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $active = $m >= 7;
            $months[] = [
                'month' => $m,
                'activity_status' => $active ? 'main' : 'inactive',
                'social_participates' => $active,
                'health_minimum_applies' => $active,
            ];
        }
        $summary = $this->sampleSummary();
        $summary['months'] = $months;

        $built = (new CsszPrehledXmlBuilder())->build(
            $this->sampleSupplier(),
            2025,
            $summary,
            ['productVersion' => '1.0', 'fill_date' => '2026-04-15'],
        );
        $xml = $built['xml'];

        // Hlavní činnost → druc H, mesc/mesv v hlavním sloupci = 6, vedlejší prázdný.
        self::assertStringContainsString('<druc>H</druc>', $xml);
        self::assertMatchesRegularExpression('/<mesc h="6" v=""\s*\/>/', $xml);
        self::assertMatchesRegularExpression('/<mesv h="6" v=""\s*\/>/', $xml);

        // hlavc: leden–červen prázdné, červenec–prosinec 'A'.
        $hlavc = $this->extractBlock($xml, 'hlavc');
        self::assertMatchesRegularExpression('/<m1\s*\/>/', $hlavc);
        self::assertMatchesRegularExpression('/<m6\s*\/>/', $hlavc);
        self::assertStringContainsString('<m7>A</m7>', $hlavc);
        self::assertStringContainsString('<m12>A</m12>', $hlavc);

        // vedc blok existuje, ale všechny měsíce prázdné (žádná vedlejší činnost).
        $vedc = $this->extractBlock($xml, 'vedc');
        self::assertMatchesRegularExpression('/<m7\s*\/>/', $vedc);
        self::assertStringNotContainsString('<m7>A</m7>', $vedc);

        // ř. 23 průměrný měsíční základ = ř. 20 / ř. 22 → 480 000 / 6.
        self::assertStringContainsString('<mesp>80000.00</mesp>', $xml);

        // Bez per-month dat = původní celoroční chování (12 měsíců).
        $wholeYear = $this->buildXml()['xml'];
        self::assertMatchesRegularExpression('/<mesc h="12" v=""\s*\/>/', $wholeYear);

        if (($validator = new XmlSchemaValidator())->hasSchema('osvc25')) {
            self::assertSame('passed', $validator->validate($xml, 'osvc25')['status']);
        }
    }

    private function extractBlock(string $xml, string $tag): string
    {
        self::assertSame(1, preg_match('#<' . $tag . '>(.*?)</' . $tag . '>#s', $xml, $m), "blok $tag nenalezen");
        return $m[1];
    }

    public function testMissingIdentifiersWarn(): void
    {
        $supplier = $this->sampleSupplier();
        unset($supplier['cssz_vsdp'], $supplier['cssz_ossz_code']);
        $built = (new CsszPrehledXmlBuilder())->build($supplier, 2025, $this->sampleSummary(), []);
        self::assertNotEmpty(array_filter($built['warnings'], fn ($w) => str_contains($w, 'OSSZ')));
        self::assertNotEmpty(array_filter($built['warnings'], fn ($w) => str_contains($w, 'variabilní symbol')));
    }

    public function testOpravnyPrehled(): void
    {
        $xml = $this->buildXml(false, ['typ' => 'O', 'opr_date' => '2026-05-01', 'opr_reason' => 'Oprava VZ'])['xml'];
        self::assertStringContainsString('typ="O"', $xml);
        self::assertStringContainsString('datopr="2026-05-01"', $xml);
        self::assertStringContainsString('duvod="Oprava VZ"', $xml);
    }
}
