<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Export;

use MyInvoice\Service\Payroll\Export\PayrollPeriodExportEntry;
use MyInvoice\Service\Payroll\Export\PayrollPeriodExportEntryName;
use PHPUnit\Framework\TestCase;

final class PayrollPeriodExportEntryNameTest extends TestCase
{
    public function testDocumentIsFoundByKindPeriodAndPersonalNumber(): void
    {
        $document = ['suggested_filename' => 'vyplatni-paska-2026-12-64937552526b.pdf', 'employee_code' => 'ZAM 12'];

        self::assertSame(
            'documents/vyplatni-paska-2026-12-zam-12-000235.pdf',
            PayrollPeriodExportEntryName::document($document, 235, 'pdf'),
        );
        self::assertSame(
            'documents/nahrazene/vyplatni-paska-2026-12-zam-12-000234.pdf',
            PayrollPeriodExportEntryName::document($document + ['superseded' => 1], 234, 'pdf'),
        );
        self::assertSame('documents/document-000009.pdf', PayrollPeriodExportEntryName::document([], 9, 'pdf'));
    }

    public function testSubmissionFolderNamesAgendaAndPeriod(): void
    {
        $artifact = [
            'environment' => 'test',
            'agenda_code' => 'HOZ_2026',
            'period_start' => '2026-12-01',
            'artifact_kind' => 'outbound_xml',
        ];

        self::assertSame(
            'submissions/test/hoz-2026-2026-12-000041/podani-000069.xml',
            PayrollPeriodExportEntryName::submissionArtifact($artifact, 41, 69, 'xml'),
        );
        self::assertSame(
            'submissions/test/hoz-2026-2026-12-000041/odpoved-uradu-000070.xml',
            PayrollPeriodExportEntryName::submissionArtifact(['artifact_kind' => 'receipt_original'] + $artifact, 41, 70, 'xml'),
        );
    }

    public function testPaymentKeepsTheExtensionTheBankImports(): void
    {
        $name = PayrollPeriodExportEntryName::payment('mzdy-platby-2027-01-19-5.kpc', 4, 'txt');

        self::assertSame('payments/mzdy-platby-2027-01-19-5-000004.kpc', $name);
        self::assertSame($name, (new PayrollPeriodExportEntry($name, 'x', 'text/plain', 'payroll_payment_export', 4))->name);
        self::assertSame('payments/payment-order-000004.txt', PayrollPeriodExportEntryName::payment('../Zlý název', 4, 'txt'));
    }
}
