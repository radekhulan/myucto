<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting;

use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemLoanPlanCsv;
use PHPUnit\Framework\TestCase;

final class OtherItemLoanPlanCsvTest extends TestCase
{
    private const PLAN = "Úvěr;Splatnost;Měna;Jistina\r\nPůjčka č. 3;2026-03-31;EUR;1234,56\r\n";

    public function testCzechExcelEncodingsPreserveReferenceAndAmount(): void
    {
        foreach (['UTF-8' => '', 'Windows-1250' => '', 'UTF-16LE' => "\xff\xfe", 'UTF-16BE' => "\xfe\xff"] as $encoding => $bom) {
            $result = OtherItemLoanPlanCsv::parse($bom . iconv('UTF-8', $encoding, self::PLAN));
            self::assertSame('Půjčka č. 3', $result[0]['loan_reference']);
            self::assertSame(1234.56, $result[0]['amount']);
        }
    }

    public function testInvalidBytesGiveFormatError(): void
    {
        try {
            OtherItemLoanPlanCsv::parse(iconv('UTF-8', 'Windows-1250', self::PLAN) . "\x81");
            self::fail('Neplatný vstup prošel.');
        } catch (OtherItemException $e) {
            self::assertSame('loan_plan_csv_format', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }
    }
}
