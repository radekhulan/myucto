<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Accounting\Reports\DppoAppendixXmlParser;
use MyInvoice\Service\Epo\EpoSchemaCatalog;
use MyInvoice\Service\Epo\EpoSubmissionPayloadBuilder;
use MyInvoice\Service\Epo\EpoSubmissionXmlComparator;
use MyInvoice\Service\Epo\Isds\TaxIsdsRouting;
use MyInvoice\Service\Migration\MoneyS3\MoneyS3BatchUploads;
use MyInvoice\Service\Migration\Shared\FiledDppoFiling;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Tax\Return\DppoEpoXmlParser;
use MyInvoice\Service\Tax\Return\DppoStatementPdf;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnReportBuilder;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\TestCase;

final class Dppo2026ArchivedXmlTest extends TestCase
{
    private const XML = '<Pisemnost><DPPD10 verzePis="01.01.01">'
        . '<VetaD dokument="D10" typ_dapdpp="M" typ_zo="A" typ_popldpp="1" dapdpp_forma="B" k_uladis="DPP"'
        . ' c_ufo_cil="451" zdobd_od="01.01.2026" zdobd_do="31.12.2026" uv_rozsah_rozv="Z"/>'
        . '<VetaP rod_c="12345678" zkrobchjm="Krajina s.r.o."/>'
        . '<VetaO kc_ii200_200="790000" kc_ii_242="120000"/>'
        . '<VetaF kc_dpp_b_6odsk="40500"/>'
        . '<VetaJ pr1f_sl_1_r6_od="01.01.2026" pr1f_sl_1_r6_do="31.12.2026" pr1f_sl_2_r6="130000"'
        . ' pr1f_sl_4_r6="120000" pr1f_sl_4_r7="120000" pr1f_sl_5_r6="10000" pr1f_sl_5_r7="10000"/>'
        . '<VetaUA c_radku="1" kc_netto="790"/>'
        . '<VetaJA ovlos_nazev="Výzkum a.s." ovlos_ic="87654321" ovlos_stat="CZ" ovlos_castka="80000"/>'
        . '</DPPD10></Pisemnost>';

    public function testReadsNewFormUnderExistingArchiveKey(): void
    {
        $result = (new DppoEpoXmlParser())->parse(self::XML);

        self::assertSame('dppdp9', $result['form_code']);
        self::assertSame('D10', $result['dokument']);
        self::assertSame(790000.0, $result['lines'][200]);
        self::assertSame(120000.0, $result['lines'][242]);
        self::assertSame(40500, $result['table_b']['kc_dpp_b_6odsk']);
        self::assertSame([
            'name' => 'Výzkum a.s.', 'identifier' => '87654321', 'country' => 'CZ', 'expenses' => 80000,
        ], $result['deductions']['rnd_group'][0]);
        self::assertSame([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'entitlement' => 130000,
            'used_before' => 0, 'applied' => 120000, 'remaining' => 10000,
        ], $result['deductions']['rnd_periods'][0]);
    }

    public function testReadsOlderDeductionDetailWithoutTreatingSumAsAPeriod(): void
    {
        $xml = str_replace(
            ['DPPD10', 'dokument="D10"', '_r6', '_r7', '<VetaJA'],
            ['DPPDP9', 'dokument="DP9"', '_r4', '_r5', '<Unsupported'],
            self::XML,
        );
        $result = (new DppoEpoXmlParser())->parse($xml);

        self::assertCount(1, $result['deductions']['rnd_periods']);
        self::assertSame(120000, $result['deductions']['rnd_periods'][0]['applied']);
        self::assertSame([], $result['deductions']['rnd_group']);
    }

    public function testReadsCompanyIdentityAndStatementsFromNewForm(): void
    {
        $filing = FiledDppoFiling::parse(self::XML);
        $statements = (new DppoAppendixXmlParser())->parse(self::XML);

        self::assertSame('12345678', $filing->ic);
        self::assertSame(2026, $filing->year());
        self::assertSame('12345678', $statements['ic']);
        self::assertSame('small', $statements['scope']);
        self::assertSame(790, $statements['appendix']['VetaUA'][1]['kc_netto']);
    }

    /**
     * Přiznání s vlastním PDF na limitu 10 MiB má v base64 14 MB. Projde celou cestou i se
     * starší libxml, která textový uzel nad 10 MB bez LIBXML_PARSEHUGE odmítne.
     */
    public function testReturnWithLargestAllowedPdfPassesEveryReader(): void
    {
        $xml = str_replace('</DPPD10>', '<Prilohy><PredepsanaPriloha cislo="1" nazev="Příloha" jm_souboru="priloha.pdf" kod="PP_OPISPUV" kodovani="base64">'
            . base64_encode(str_repeat('x', DppoStatementPdf::MAX_BYTES)) . '</PredepsanaPriloha></Prilohy></DPPD10>', self::XML);
        self::assertGreaterThan(10_000_000, strlen($xml));

        $schema = (new XmlSchemaValidator())->validate($xml, 'dppdp9');
        self::assertSame('passed', $schema['status'], implode(' | ', $schema['errors']));
        self::assertSame('passed', EpoSchemaCatalog::check($xml)['status']);
        self::assertSame('D10', (new DppoEpoXmlParser())->parse($xml)['dokument']);
        self::assertSame(2026, FiledDppoFiling::parse($xml)->year());
        self::assertSame('12345678', (new DppoAppendixXmlParser())->parse($xml)['ic']);
        self::assertSame('dppd10', (new EpoSubmissionXmlComparator())->identifyForm($xml));
        self::assertSame('451', TaxIsdsRouting::officeCodeFromXml($xml));
        self::assertSame('DPPD10', (new TaxReturnReportBuilder())->build([
            'type' => 'po', 'year' => 2026, 'form_code' => 'dppdp9', 'xml' => $xml,
        ])['xml_form_code']);
        self::assertGreaterThanOrEqual(strlen($xml), MoneyS3BatchUploads::MAX_FILING_BYTES);
    }

    public function testRejectsOldDocumentCodeWithinNewForm(): void
    {
        try {
            (new DppoEpoXmlParser())->parse(str_replace('dokument="D10"', 'dokument="DP9"', self::XML));
            self::fail('Nový formulář se starým dokumentem nepatří do této datové věty.');
        } catch (TaxReturnException $e) {
            self::assertSame('wrong_form', $e->errorCode);
            self::assertStringContainsString('DP9', $e->getMessage());
        }
    }

    public function testDistinguishesFormVersionsAndComparesNewDeductionFields(): void
    {
        $comparator = new EpoSubmissionXmlComparator();
        $same = $comparator->compareFiledContent(self::XML, self::XML);
        self::assertSame('dppd10', $same['form_code']);
        self::assertTrue($same['form_match']);
        self::assertSame(0, $same['difference_count']);

        $changed = $comparator->compareFiledContent(self::XML, str_replace('ovlos_castka="80000"', 'ovlos_castka="85000"', self::XML));
        self::assertSame(1, $changed['difference_count']);
        self::assertStringEndsWith('/VetaJA[1]@ovlos_castka', $changed['differences'][0]['path']);

        $old = str_replace(['DPPD10', 'dokument="D10"'], ['DPPDP9', 'dokument="DP9"'], self::XML);
        self::assertFalse($comparator->compareFiledContent(self::XML, $old)['form_match']);
    }

    public function testTaxQueueRoutesNewXmlUnderExistingAgenda(): void
    {
        self::assertSame(TaxIsdsRouting::GROUP_INCOME, TaxIsdsRouting::groupFor('dppdp9'));
        self::assertSame('451', TaxIsdsRouting::officeCodeFromXml(self::XML));
        self::assertSame(self::XML, (new EpoSubmissionPayloadBuilder())->build([
            'form_code' => 'dppdp9', 'xml_content' => self::XML,
        ]));
        $validated = (new SubmissionArtifactValidator(new XmlSchemaValidator()))->validateArtifact(
            'DPPDP9',
            ['filename' => 'DPPO-2026.xml', 'mime' => 'application/xml', 'bytes' => self::XML],
        );
        self::assertSame('passed', $validated['status'], implode(' | ', $validated['errors']));
    }

    public function testPdfSourceShowsPhysicalFormAndDeductionDetails(): void
    {
        $report = (new TaxReturnReportBuilder())->build([
            'type' => 'po', 'year' => 2026, 'form_code' => 'dppdp9', 'xml' => self::XML,
        ]);

        self::assertSame('DPPDP9', $report['form_code']);
        self::assertSame('DPPD10', $report['xml_form_code']);
        $tables = array_column($report['tables'], null, 'title');
        self::assertSame(120000, $tables['Odpočet na podporu výzkumu a vývoje']['rows'][0]['cells'][4]['value']);
        self::assertSame(80000, $tables['Odpočtový celek pro výzkum a vývoj']['rows'][0]['cells'][3]['value']);
    }
}
