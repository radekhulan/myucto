<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank;

use Mpdf\Mpdf;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\GpcExporter;
use MyInvoice\Service\Bank\StatementBalanceService;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class FioStatementBalanceTest extends TestCase
{
    private const ACCOUNT = '1000000005';

    public function testAttachedMonthlyStatementReplacesAggregateOpeningAndExcludesOnlyProvenCopies(): void
    {
        $result = $this->balance('ignored');

        self::assertSame('confirmed', $result['status']);
        self::assertEquals(1000, $result['opening']);
        self::assertEquals(850, $result['closing']);
        self::assertSame([1, 2], array_column($result['transactions'], 'id'));
    }

    #[TestWith(['unmatched', '12345678902'])]
    #[TestWith(['ignored', '12345678903'])]
    public function testUnconfirmedExtraMovementIsNotSilentlyRemoved(string $status, string $reference): void
    {
        $result = $this->balance($status, copyReference: $reference);

        self::assertNotSame('confirmed', $result['status']);
        self::assertSame([1, 2, 3], array_column($result['transactions'], 'id'));
    }

    public function testVerifiedMonthDoesNotCarryForwardAnOlderAggregateBalance(): void
    {
        $result = $this->balance(null, ['id' => 2, 'statement_date' => '2026-06-30', 'curr_balance' => '1500.00']);

        self::assertSame('confirmed', $result['status']);
        self::assertEquals(1000, $result['opening']);
        self::assertEquals(850, $result['closing']);
    }

    public function testPdfCannotHideConflictingClosingOfPreviousOfficialStatement(): void
    {
        $result = $this->balance(null, [
            'id' => 2, 'statement_number' => '006', 'statement_date' => '2026-06-30', 'curr_balance' => '1500.00',
        ]);

        self::assertSame('mismatch', $result['status']);
        self::assertEquals(500, $result['difference']);
        self::assertEquals(1000, $result['opening']);
        self::assertEquals(850, $result['closing']);
        $this->expectExceptionMessage('gpc_balance_unavailable');
        (new GpcExporter())->export($result);
    }

    public function testMatchedPdfReportsDifferentClosingOfAggregateGpc(): void
    {
        $result = $this->balance(null, aggregateClosing: '900.00', olderAmount: '-950.00');

        self::assertSame('mismatch', $result['status']);
        self::assertEquals(50, $result['difference']);
        self::assertEquals(1000, $result['opening']);
        self::assertEquals(850, $result['closing']);
        $this->expectExceptionMessage('gpc_balance_unavailable');
        (new GpcExporter())->export($result);
    }

    #[TestWith(['1000000128', '1 000,00'])]
    #[TestWith([self::ACCOUNT, '1 005,00'])]
    public function testUnrelatedOrInvalidPdfDoesNotReplaceAggregateBalance(string $pdfAccount, string $pdfOpening): void
    {
        $result = $this->balance(null, aggregateClosing: '900.00', olderAmount: '-950.00', pdfAccount: $pdfAccount, pdfOpening: $pdfOpening);

        self::assertSame('confirmed', $result['status']);
        self::assertEquals(1050, $result['opening']);
        self::assertEquals(900, $result['closing']);
        self::assertArrayNotHasKey('fio_month_verified', $result);
    }

    private function balance(
        ?string $copyStatus,
        ?array $earlierStatement = null,
        string $copyReference = '12345678902',
        string $aggregateClosing = '850.00',
        string $olderAmount = '-1000.00',
        string $pdfAccount = self::ACCOUNT,
        string $pdfOpening = '1 000,00',
    ): array {
        $statement = [
            'id' => 1, 'source' => 'gpc', 'account_number' => self::ACCOUNT, 'bank_code' => '2010',
            'currency' => 'CZK', 'statement_number' => '000', 'statement_date' => '2026-07-31',
            'prev_balance' => '2000.00', 'curr_balance' => $aggregateClosing, 'credit_total' => '0.00',
            'debit_total' => number_format(150 - (float) $olderAmount, 2, '.', ''), 'has_pdf' => true, 'has_file' => false,
        ];
        $rows = [
            ['id' => 4, 'statement_id' => 1, 'posted_at' => '2026-06-05', 'amount' => $olderAmount, 'bank_ref' => null, 'match_status' => 'unmatched'],
            ['id' => 1, 'statement_id' => 1, 'posted_at' => '2026-07-06', 'amount' => '-100.00', 'bank_ref' => null, 'match_status' => 'manual'],
            ['id' => 2, 'statement_id' => 1, 'posted_at' => '2026-07-07', 'amount' => '-50.00', 'bank_ref' => null, 'match_status' => 'ignored'],
        ];
        if ($copyStatus !== null) {
            $rows[] = ['id' => 3, 'statement_id' => 2, 'posted_at' => '2026-07-07', 'amount' => '-50.00',
                'bank_ref' => $copyReference, 'match_status' => $copyStatus];
        }
        $rows = array_map(static fn (array $row) => $row + ['currency' => 'CZK'], $rows);
        $statements = $earlierStatement === null ? [$statement] : [$earlierStatement + [
            'source' => 'gpc', 'statement_number' => '000', 'prev_balance' => null,
            'credit_total' => null, 'debit_total' => null, 'has_file' => false,
        ], $statement];

        $pdf = new Mpdf([
            'tempDir' => sys_get_temp_dir() . '/myucto-fio-test',
            ...MpdfFontConfig::options(),
        ]);
        $pdf->WriteHTML(<<<HTML
            <div>Číslo účtu: {$pdfAccount}/2010</div>
            <div>BIC FIOBCZPPXXX</div>
            <div>Měna účtu Kč</div>
            <div>Výpis za období 1.7.2026-31.7.2026</div>
            <div>Starý zůstatek {$pdfOpening}</div>
            <div>Suma příjmů 0,00</div>
            <div>Suma výdajů -150,00</div>
            <div>Nový zůstatek 850,00</div>
            <div>Výpis operací</div>
            <div>6.7.2026 Platba kartou -100,00</div>
            <div>6.7.2026 Nákup v obchodě</div>
            <div>12345678901 VS: 1</div>
            <div>7.7.2026 Platba kartou -50,00</div>
            <div>7.7.2026 Nákup v obchodě</div>
            <div>Druhá část názvu obchodníka</div>
            <div>12345678902 VS: 2</div>
            <div>===== konec sestavy =====</div>
            HTML);

        $connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
        $balances = new StatementBalanceService($connection);
        return new ReflectionMethod($balances, 'calculateSnapshot')
            ->invoke($balances, $statement, $statements, $rows, [], $pdf->Output('', 'S'));
    }
}
