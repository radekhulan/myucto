<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Import;

use MyInvoice\Service\Payroll\Import\Takeover\MoneyS3PayrollStatementImport;
use MyInvoice\Service\Payroll\Import\Takeover\MoneyS3PayrollStatementReader;
use MyInvoice\Service\Payroll\Import\Takeover\TakeoverTabularImportService;
use PHPUnit\Framework\TestCase;

/**
 * Sestava Money S3 „Vyúčtování mezd" ve dvou exportech: XML (UTF-8 s BOM) a CSV
 * (Windows-1250). Fixture je syntetická a má strukturu reálného exportu: dvě
 * střediska, tři zaměstnanci, opakované skupiny sourozenců místo vnořených záznamů.
 */
final class MoneyS3PayrollStatementReaderTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../Fixtures/MoneyS3/payroll-statement/vyuctovani-mezd-03-2026';

    public function testXmlAndCsvExportGiveTheSameRecords(): void
    {
        $reader = new MoneyS3PayrollStatementReader();
        $xml = $reader->read(self::content('xml'));
        $csv = $reader->read(self::content('csv'));

        self::assertSame('xml', $xml['format']);
        self::assertSame('csv', $csv['format']);
        unset($xml['format'], $csv['format']);
        self::assertEquals($xml, $csv);
    }

    public function testRecordsAreReadByFieldCodeAcrossCentres(): void
    {
        $statement = (new MoneyS3PayrollStatementReader())->read(self::content('xml'));

        self::assertSame(2026, $statement['accounting_year']);
        self::assertSame('85000', $statement['footer_gross']);
        self::assertCount(3, $statement['people']);
        self::assertSame(['VYR', 'VYR', 'ADM'], array_column($statement['people'], 'centre'));
        self::assertSame(['00101', '00102', '00103'], array_map(
            static fn (array $person): string => $person['employee']['1'],
            $statement['people'],
        ));

        $first = $statement['people'][0];
        self::assertSame('915614-0004', $first['employee']['10']);
        self::assertSame('14.06.1991', $first['employee']['9']);
        self::assertCount(1, $first['employments']);
        self::assertSame('40000', $first['employments'][0]['300']);
        self::assertSame('2840', $first['employments'][0]['405']);
        self::assertSame('9920', $first['employments'][0]['407']);
        self::assertSame('01.02.2020', $first['employments'][0]['2002']);
        self::assertSame('1++', $first['employments'][0]['2006']);
        self::assertSame('31930', $first['statement']['1000']);
        self::assertSame('3430', $first['statement']['583']);
        self::assertSame('30930', $first['statement']['1010']);

        $gross = 0;
        foreach ($statement['people'] as $person) {
            foreach ($person['employments'] as $employment) {
                $gross += (int) $employment['300'];
            }
        }
        self::assertSame(85_000, $gross, 'Součet poměrů musí dát úhrn sestavy.');
    }

    public function testStatementIsRecognizedByContentNotByExtension(): void
    {
        self::assertTrue(MoneyS3PayrollStatementReader::isStatement(self::content('xml')));
        self::assertTrue(MoneyS3PayrollStatementReader::isStatement(self::content('csv')));
        self::assertFalse(MoneyS3PayrollStatementReader::isStatement(TakeoverTabularImportService::template()));
        self::assertFalse(MoneyS3PayrollStatementReader::isStatement(
            '<?xml version="1.0"?><REPORT Id="JINA_SESTAVA"><Detail1/></REPORT>',
        ));
    }

    public function testCsvWithoutRequiredColumnIsRejected(): void
    {
        $csv = str_replace("Hrub\xE1 mzda;", 'Jina mzda;', self::content('csv'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Hrubá mzda');
        (new MoneyS3PayrollStatementReader())->read($csv);
    }

    public function testDoctypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MoneyS3PayrollStatementReader())->read(
            '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><REPORT Id="VYUCTON"/>',
        );
    }

    public function testPeriodComesFromUserOrFileName(): void
    {
        self::assertSame('2026-09', MoneyS3PayrollStatementImport::period(null, 'Vyúčtování mezd_9-2026  FIRMA.xml'));
        self::assertSame('2026-10', MoneyS3PayrollStatementImport::period('', 'Vyúčtování mezd_FIRMA 10-2026.csv'));
        self::assertSame('2026-03', MoneyS3PayrollStatementImport::period(null, 'mzdy 2026-03.xml'));
        self::assertSame('2025-12', MoneyS3PayrollStatementImport::period('2025-12', 'Vyúčtování mezd_10-2026.xml'));

        $this->expectException(\InvalidArgumentException::class);
        MoneyS3PayrollStatementImport::period(null, 'vyuctovani.xml');
    }

    private static function content(string $extension): string
    {
        $content = file_get_contents(self::FIXTURE . '.' . $extension);
        self::assertIsString($content);

        return $content;
    }
}
