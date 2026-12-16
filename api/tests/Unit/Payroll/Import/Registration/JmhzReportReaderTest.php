<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Import\Registration;

use MyInvoice\Service\Payroll\Import\Jmhz\JmhzBatchItem;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzOpeningBalancePlanner;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzPayrollTakeover;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzReportReader;
use MyInvoice\Service\Payroll\Import\Registration\RegistrationImportFileException;
use PHPUnit\Framework\TestCase;

final class JmhzReportReaderTest extends TestCase
{
    private JmhzReportReader $reader;

    protected function setUp(): void
    {
        $this->reader = new JmhzReportReader();
    }

    /**
     * Kruh serializér → čtení: co aplikace do hlášení napíše, to import přečte
     * zpátky na stejné hodnoty (celé koruny, nárok na slevu, děti, pracoviště).
     */
    public function testSerializedReportIsReadBackToTheSourceValues(): void
    {
        $person = JmhzReportFixtures::person(['ztp_p_credit' => 4_790, 'social_discount' => 2_600]);
        $xml = JmhzReportFixtures::report([$person], 2026, 2);
        self::assertTrue(JmhzReportReader::isJmhz($xml));

        $file = $this->reader->read($xml);

        self::assertSame('2026-02', $file->period());
        self::assertSame('R', $file->submissionType);
        self::assertFalse($file->lenient);
        self::assertSame(JmhzReportFixtures::guid(1, 0), $file->submissionGuid);
        self::assertCount(1, $file->forms);
        $form = $file->forms[0];
        self::assertSame('bezPriznaku', $form->variant);
        self::assertSame(JmhzReportFixtures::guid(1, 101), $form->formGuid);
        self::assertTrue($form->primary);
        self::assertSame(RegistrationXmlFixtures::oic(7), $form->personIdentifier);
        self::assertSame('200000000000000000101', $form->employmentIdentifier);
        self::assertTrue($form->hasSummary);
        self::assertSame(40_000, $form->incomeTotal);
        self::assertSame(['base' => 40_000, 'computed' => 6_000, 'after_credits' => 2_163, 'bonus' => null], $form->advance);
        self::assertTrue($form->declarationSigned);
        self::assertSame(['taxpayer' => 2_570, 'ztp-p' => 4_790], $form->credits);
        self::assertSame(1_267, $form->childCredit['monthly']);
        self::assertSame(1_267, $form->childCredit['applied']);
        self::assertFalse($form->childCredit['other_caregiver']);
        self::assertSame([[
            'given_name' => 'Eliška',
            'family_name' => 'Testovací',
            'birth_date' => '2018-05-20',
            'birth_number' => null,
            'ztp_p' => false,
            'order' => '1',
        ]], $form->childCredit['children']);
        self::assertSame(40_000, $form->socialBase);
        self::assertTrue($form->socialDiscount);
        self::assertFalse($form->orchardDiscount);
        self::assertSame(['city' => 'Brno', 'municipality_code' => '582786', 'country_code' => 'CZ'], $form->workplace);
        self::assertFalse($form->apz);
        self::assertFalse($form->functionalBenefits);
        self::assertFalse($form->temporaryAssignment);
        self::assertSame(168_000, $form->workedMillihours);
        self::assertSame(21, $form->workedDays);
        self::assertSame(40_000, $form->taxableIncome);
        self::assertSame(40_000, $form->wage);
        self::assertSame(0, $form->irregularBonuses);
        self::assertSame(23_810, $form->averageHourlyMinor());
        self::assertSame('2026-02-01', $form->insuranceFrom);
    }

    public function testJmhzCannotBeImportedFor2025(): void
    {
        $january = JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 1);
        self::assertSame('2026-01', $this->reader->read($january)->period());
        $historical = str_replace('<rok>2026</rok>', '<rok>2025</rok>', $january);
        self::assertNotSame($january, $historical);

        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('od ledna 2026');
        $this->reader->read($historical);
    }

    public function testReads2027ReportIncludingSignedDeclarationAndNegativeWagePart(): void
    {
        $xml = str_replace(
            ['<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>', '<form:odmenyNepravidelne>0</form:odmenyNepravidelne>'],
            ['<form:prohlaseniPoplatnika>true</form:prohlaseniPoplatnika>'
                . '<form:prohlaseniPoplatnikaDane><form:datumPodpisu>2027-03-26+02:00</form:datumPodpisu>'
                . '<form:zakladniSleva>2570</form:zakladniSleva></form:prohlaseniPoplatnikaDane>',
                '<form:odmenyNepravidelne>-150</form:odmenyNepravidelne>'],
            self::xml2027(),
        );
        self::assertTrue(JmhzReportReader::isJmhz($xml));
        $file = $this->reader->read($xml);
        self::assertFalse($file->lenient);
        self::assertSame('2027-04', $file->period());
        self::assertSame('2027-05-05T09:30:00Z', $file->filledAt);
        self::assertSame('1234567890', $file->variableSymbol);
        self::assertCount(1, $file->forms);
        $form = $file->forms[0];
        self::assertSame('0195E2C4-1A2B-7C3D-8E4F-5A6B7C8D9E10', $form->formGuid);
        self::assertSame('2000000000000000000001', $form->employmentIdentifier);
        self::assertSame('1000000001', $form->personIdentifier);
        self::assertTrue($form->primary);
        self::assertTrue($form->declarationSigned);
        self::assertSame('2027-03-26', $form->declarationSignedOn);
        self::assertSame(['taxpayer' => 2570], $form->credits);
        self::assertSame(['base' => 1000, 'computed' => 150, 'after_credits' => 150, 'bonus' => null], $form->advance);
        self::assertNull($form->withholding);
        self::assertSame(1000, $form->taxableIncome);
        self::assertSame(0, $form->paragraph6Income);
        self::assertSame(1000, $form->uninsuredIncome);
        self::assertSame(-150, $form->irregularBonuses);
        self::assertSame('2027-04-01', $form->insuranceFrom);
        self::assertSame('2027-04-30', $form->insuranceTo);
        self::assertSame('CZ', $form->workplace['country_code']);
        self::assertSame('120', $form->workplace['jmhz_workplace_house_number']);
        self::assertSame('60200', $form->workplace['jmhz_workplace_postal_code']);
    }

    public function testReads2027SeparateBaseInTaxTotalsWithoutTreatingItAsOrdinaryAdvance(): void
    {
        $xml = (string) preg_replace(
            '#<form:zakladDane>1000</form:zakladDane>\s*<form:vypoctenaZaloha>150</form:vypoctenaZaloha>\s*<form:danZalohaPoSleve>150</form:danZalohaPoSleve>#',
            '<form:zakladDanePar6>1000</form:zakladDanePar6><form:srazenaDanPar6>150</form:srazenaDanPar6>',
            self::xml2027(),
        );
        $xml = str_replace(['<form:prijem>1000</form:prijem>', '<form:prijemPar6>0</form:prijemPar6>'],
            ['<form:prijem>0</form:prijem>', '<form:prijemPar6>1000</form:prijemPar6>'], $xml);
        $file = $this->reader->read($xml);
        $form = $file->forms[0];
        self::assertSame(0, $form->taxableIncome);
        self::assertSame(1000, $form->paragraph6Income);
        self::assertNull($form->advance);
        self::assertSame(['base' => 1000, 'tax' => 150], $form->withholding);
        $item = new JmhzBatchItem('test', $file, $form, 'jmhz.xml', hash('sha256', $xml), 0);
        $row = JmhzOpeningBalancePlanner::monthRow(4, [$item]);
        self::assertNull($row['reason']);
        self::assertSame(0, $row['row']['advance_base_minor_units']);
        self::assertSame(0, $row['row']['advance_tax_minor_units']);
        self::assertSame(100_000, $row['row']['withholding_base_minor_units']);
        self::assertSame(15_000, $row['row']['withholding_tax_minor_units']);
        $takeover = JmhzPayrollTakeover::totals($item, [$item], 1, [
            'id' => 1, 'start_date' => '2027-04-01', 'end_date' => null, 'relation_type' => 'dpp',
        ], 'T');
        self::assertSame(100_000, $takeover->grossMinor);
        self::assertSame(15_000, $takeover->withholdingTaxMinor);
    }

    public function testSavingsIn2027ComeFromTheReportedTotalAndAreNotAssignedToAProduct(): void
    {
        foreach ([500, 0, -1] as $amount) {
            $xml = str_replace('</form:prijmy>',
                "<form:prispevekZelSporeniOsvob>{$amount}</form:prispevekZelSporeniOsvob></form:prijmy>",
                self::xml2027(),
            );
            $file = $this->reader->read($xml);
            $form = $file->forms[0];
            self::assertNull($form->employerContributions);
            self::assertSame($amount, $form->oldAgeSavingsContribution());
            $item = new JmhzBatchItem('test', $file, $form, 'jmhz.xml', hash('sha256', $xml), 0);
            $row = ['id' => 1, 'start_date' => '2027-04-01', 'end_date' => null, 'relation_type' => 'hpp'];
            if ($amount < 0) {
                try {
                    JmhzPayrollTakeover::totals($item, [$item], 1, $row, '1');
                    self::fail('Převzatý měsíc nesmí nahradit zápornou částku nulou.');
                } catch (\InvalidArgumentException $exception) {
                    self::assertStringContainsString('spoření na stáří nesmí být záporný', $exception->getMessage());
                }
                continue;
            }
            $secondaryXml = (string) preg_replace('#<form:souhrnDataZec>.*?</form:souhrnDataZec>#s', '', $xml);
            $secondaryXml = str_replace('<form:primarniPpv>true', '<form:primarniPpv>false', $secondaryXml);
            $other = $this->reader->read($secondaryXml);
            $secondary = new JmhzBatchItem('other', $other, $other->forms[0], 'other.xml', hash('sha256', $secondaryXml), 1);
            $total = JmhzPayrollTakeover::totals($item, [$item, $secondary], 1, $row, '1');
            self::assertSame($amount * 100, $total->facts->oldAgeSavingsContributionMinor);
            $row['id'] = 2;
            $additional = JmhzPayrollTakeover::totals($secondary, [$item, $secondary], 1, $row, '1');
            self::assertSame(0, $additional->facts->oldAgeSavingsContributionMinor);
        }
        self::assertNull($this->reader->read(self::xml2027())->forms[0]->oldAgeSavingsContribution());
    }

    public function testRejects2027NamespaceFor2026ReportingPeriod(): void
    {
        $xml = str_replace('<rok>2027</rok>', '<rok>2026</rok>', self::xml2027());
        self::assertTrue(JmhzReportReader::isJmhz($xml));
        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('Jmenný prostor hlášení neodpovídá vykazovanému období');
        $this->reader->read($xml);
    }

    public function test2027FileRejectsIncorrectPackageInventory(): void
    {
        $xml = str_replace('<formularePocetVBaliku>3</formularePocetVBaliku>', '<formularePocetVBaliku>2</formularePocetVBaliku>', self::xml2027());
        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('Počet formulářů nebo pořadí balíku');
        $this->reader->read($xml);
    }

    public function test2027FileReportsRiskShiftCountAsArchivedWithoutMakingTheFileLenient(): void
    {
        $xml = str_replace(
            '</form:rozpad>',
            '<form:riziko><form:hodinyOdpracovanePocet>16</form:hodinyOdpracovanePocet>'
                . '<form:smenyOdpracovanePocet>2</form:smenyOdpracovanePocet>'
                . '<form:kategorizaceRizika>4</form:kategorizaceRizika></form:riziko></form:rozpad>',
            self::xml2027(),
        );
        $report = $this->reader->read($xml);
        self::assertFalse($report->lenient);
        self::assertCount(1, $report->warnings);
        self::assertStringContainsString('Počet směn při rizikové práci (10580) zůstane v archivovaném XML', $report->warnings[0]);
    }

    public function test2027OpeningBalanceRejectsADisagreementBetweenTheReportedSeparateBaseAndRelationshipIncome(): void
    {
        $xml = (string) preg_replace(
            '#<form:zakladDane>1000</form:zakladDane>\s*<form:vypoctenaZaloha>150</form:vypoctenaZaloha>\s*<form:danZalohaPoSleve>150</form:danZalohaPoSleve>#',
            '<form:zakladDanePar6>900</form:zakladDanePar6><form:srazenaDanPar6>135</form:srazenaDanPar6>',
            self::xml2027(),
        );
        $xml = str_replace(
            ['<form:prijem>1000</form:prijem>', '<form:prijemPar6>0</form:prijemPar6>'],
            ['<form:prijem>0</form:prijem>', '<form:prijemPar6>1000</form:prijemPar6>'],
            $xml,
        );
        $file = $this->reader->read($xml);
        $item = new JmhzBatchItem('separate', $file, $file->forms[0], 'synteticky.xml', hash('sha256', $xml), 0);
        $month = JmhzOpeningBalancePlanner::monthRow(4, [$item]);
        self::assertNull($month['row']);
        self::assertStringContainsString('10555', $month['reason']);
    }

    public function test2027FileRejectsAFormWithBothTypesOfRelationshipIncome(): void
    {
        $xml = str_replace('<form:prijemPar6>0</form:prijemPar6>', '<form:prijemPar6>1000</form:prijemPar6>', self::xml2027());
        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('10535 a 10555');
        $this->reader->read($xml);
    }

    public function test2027FileRejectsSignedDeclarationWithout10575(): void
    {
        $xml = str_replace(
            '<form:prohlaseniPoplatnika>false</form:prohlaseniPoplatnika>',
            '<form:prohlaseniPoplatnika>true</form:prohlaseniPoplatnika>',
            self::xml2027(),
        );
        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('10575');
        $this->reader->read($xml);
    }

    private static function xml2027(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/jmhz/report-2027.xml');
    }

    /**
     * NRO-02: vyloučené dny § 18 odst. 7 jsou 10366, ne úhrn vyloučených dob
     * 10357. Měsíc neplaceného volna má 10357 = 0 a 10366 = 31.
     */
    /** PRE-03 (W2): příznak slevy zaměstnavatele (10372) předchozího programu se čte. */
    public function testEmployerDiscountFlagIsRead(): void
    {
        $xml = JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2);
        self::assertFalse($this->reader->read($xml)->forms[0]->employerDiscount);

        $with = str_replace(
            '<form:slevaZamestnavateleEvidovana>false</form:slevaZamestnavateleEvidovana>',
            '<form:slevaZamestnavateleEvidovana>true</form:slevaZamestnavateleEvidovana>',
            $xml,
        );
        self::assertNotSame($xml, $with);
        self::assertTrue($this->reader->read($with)->forms[0]->employerDiscount);
    }

    /**
     * Příspěvky zaměstnavatele na produkty spoření na stáří (10292 až 10296) a pojištění
     * dlouhodobé péče (10418) se čtou z bloku `prispevekZamestnavatele`; koš § 6 odst. 9
     * písm. m) ZDP nese jen 10292 až 10296. Důvod uplatnění slevy zaměstnavatele se čte.
     */
    public function testEmployerContributionsAndDiscountReasonAreRead(): void
    {
        $plain = $this->reader->read(JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2))->forms[0];
        self::assertNull($plain->oldAgeSavingsContribution());

        $xml = JmhzReportFixtures::report([JmhzReportFixtures::person([
            'contributions' => ['10417' => 1_500, '10292' => 1_000, '10296' => 500, '10418' => 300],
        ])], 2026, 2);
        $form = $this->reader->read($xml)->forms[0];
        self::assertSame(['pension_supplementary' => 1_000, 'supplementary_savings' => 0, 'pension_insurance' => 0,
            'life_insurance' => 0, 'dip' => 500, 'long_term_care' => 300], $form->employerContributions);
        self::assertSame(1_500, $form->oldAgeSavingsContribution());

        $reason = str_replace(
            '</form:slevaZamestnavateleEvidovana>',
            '</form:slevaZamestnavateleEvidovana><form:slevaZamestnavateleRozpad><form:duvodUplatneni>B</form:duvodUplatneni></form:slevaZamestnavateleRozpad>',
            $xml,
        );
        self::assertSame(['B'], $this->reader->read($reason)->forms[0]->employerDiscountReasons);
    }

    public function testSection18ExcludedDaysAreReadFrom10366(): void
    {
        $xml = JmhzReportFixtures::withExcludedDays(
            JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2),
            '200000000000000000101',
            ['vylouceneDobyCelkem' => 0, 'vyloucenePar18' => 31, 'omluvenaNepritomnost' => 31],
            0,
        );

        $eldp = $this->reader->read($xml)->forms[0]->eldp;

        self::assertSame(0, $eldp['excluded_days']);
        self::assertSame(31, $eldp['sickness_excluded_days']);
    }

    public function testSection18ExcludedDaysDifferFromExcludedPeriods(): void
    {
        $xml = JmhzReportFixtures::withExcludedDays(
            JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2),
            '200000000000000000101',
            ['vylouceneDobyCelkem' => 4, 'docasNeschopnost' => 4, 'vyloucenePar18' => 19, 'omluvenaNepritomnost' => 15, 'pracovniNeschopnost' => 4],
        );

        $eldp = $this->reader->read($xml)->forms[0]->eldp;

        self::assertSame(4, $eldp['excluded_days']);
        self::assertSame(19, $eldp['sickness_excluded_days']);
        self::assertSame(4, $eldp['absence_days']['docasNeschopnost']);
        self::assertSame(4, $eldp['absence_days']['pracovniNeschopnost']);
    }

    /** Bez úhrnu 10366 se bere rozpad 10473 + 10474 + 10475; bez obojího je údaj neznámý. */
    public function testSection18ExcludedDaysFallBackToBreakdownOrStayUnknown(): void
    {
        $base = JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2);
        $breakdown = JmhzReportFixtures::withExcludedDays($base, '200000000000000000101', [
            'omluvenaNepritomnost' => 3, 'pracovniNeschopnost' => 10, 'vyplaceniDavek' => 5,
        ]);
        $onlyTotal = JmhzReportFixtures::withExcludedDays($base, '200000000000000000101', [
            'vylouceneDobyCelkem' => 6, 'docasNeschopnost' => 6,
        ]);

        self::assertSame(18, $this->reader->read($breakdown)->forms[0]->eldp['sickness_excluded_days']);
        self::assertNull($this->reader->read($onlyTotal)->forms[0]->eldp['sickness_excluded_days']);
        self::assertNull($this->reader->read($base)->forms[0]->eldp['sickness_excluded_days']);
    }

    public function testInsuranceStartInsideMonthIsRead(): void
    {
        $xml = JmhzReportFixtures::report([JmhzReportFixtures::person(['insurance_from' => '2026-03-16'])], 2026, 3);

        self::assertSame('2026-03-16', $this->reader->read($xml)->forms[0]->insuranceFrom);
    }

    public function testErrorsOnlyInsideUnreadBlocksAreAcceptedWithWarning(): void
    {
        $xml = preg_replace('#\s*<form:pocetDnu>\d+</form:pocetDnu>#', '', JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2), 1);

        $file = $this->reader->read((string) $xml);

        self::assertTrue($file->lenient);
        self::assertCount(1, $file->warnings);
        self::assertStringContainsString('převzal s varováním', $file->warnings[0]);
        self::assertSame(40_000, $file->forms[0]->wage);
    }

    public function testSchemaErrorInsideReadBlockRejectsTheWholeFile(): void
    {
        $xml = preg_replace('#\s*<form:mzdaZuctovana>\d+</form:mzdaZuctovana>#', '', JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2), 1);

        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('neodpovídá schématu');
        $this->reader->read((string) $xml);
    }

    public function testOneLineDocumentWithSchemaErrorCannotBeLocalizedAndIsRejected(): void
    {
        $xml = (string) preg_replace('#\s*<form:pocetDnu>\d+</form:pocetDnu>#', '', JmhzReportFixtures::report([JmhzReportFixtures::person()], 2026, 2), 1);
        $oneLine = (string) preg_replace('/>\s+</', '><', $xml);

        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('neodpovídá schématu');
        $this->reader->read($oneLine);
    }

    public function testDoctypeIsRejectedAndNotRecognisedAsReport(): void
    {
        $xml = "<?xml version=\"1.0\"?>\n<!DOCTYPE jmhz [<!ENTITY x SYSTEM \"file:///etc/passwd\">]>\n"
            . '<jmhz xmlns="http://schemas.cssz.cz/JMHZ/podani/1.0"/>';
        self::assertFalse(JmhzReportReader::isJmhz($xml));

        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('DOCTYPE');
        $this->reader->read($xml);
    }

    public function testForeignRootIsNotRecognised(): void
    {
        self::assertFalse(JmhzReportReader::isJmhz('<?xml version="1.0"?><jmhz xmlns="urn:example:other"/>'));
        self::assertFalse(JmhzReportReader::isJmhz('<REGZEC xmlns="http://schemas.cssz.cz/REGZEC/2025"/>'));
    }

    /** Rozbitý soubor s kořenem hlášení patří tomuhle čtení a odmítne se jako neplatné XML. */
    public function testMalformedReportIsRoutedHereAndRejected(): void
    {
        $xml = '<jmhz xmlns="http://schemas.cssz.cz/JMHZ/podani/1.0"><hlavicka>';
        self::assertTrue(JmhzReportReader::isJmhz($xml));

        $this->expectException(RegistrationImportFileException::class);
        $this->expectExceptionMessage('není platné XML');
        $this->reader->read($xml);
    }

    /** Useknutý soubor se pozná podle úvodní značky nezávisle na verzi libxml2. */
    public function testTruncatedReportRootIsRecognisedByItsStartTag(): void
    {
        self::assertTrue(JmhzReportReader::isJmhz(
            "<?xml version=\"1.0\"?>\n<j:jmhz xmlns:j=\"http://schemas.cssz.cz/JMHZ/podani/1.0\"><j:hlavicka>",
        ));
        self::assertFalse(JmhzReportReader::isJmhz('<jmhz xmlns="urn:example:other"><hlavicka>'));
        self::assertFalse(JmhzReportReader::isJmhz('<j:jmhz xmlns="http://schemas.cssz.cz/JMHZ/podani/1.0"><x>'));
        self::assertFalse(JmhzReportReader::isJmhz('<REGZEC xmlns="http://schemas.cssz.cz/JMHZ/podani/1.0"><x>'));
    }

    public function testCancellationFormsCarryNoBody(): void
    {
        $file = $this->reader->read(JmhzReportFixtures::componentCancellation(2026, 2, 1, 101, '2026-03-20T08:00:00Z'));

        self::assertSame('O', $file->submissionType);
        self::assertSame('S', $file->forms[0]->formType);
        self::assertFalse($file->forms[0]->hasBody());

        $storno = $this->reader->read(JmhzReportFixtures::submissionCancellation(2026, 2, 1, '2026-03-21T08:00:00Z'));
        self::assertSame('S', $storno->submissionType);
        self::assertSame([], $storno->forms);
    }
}
