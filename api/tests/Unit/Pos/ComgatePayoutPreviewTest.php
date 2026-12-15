<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Pos;

use MyInvoice\Action\Mobile\ComgatePayoutPreviewAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Pos\ComgatePayoutCsv;
use MyInvoice\Service\Pos\ComgatePayoutPreview;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

final class ComgatePayoutPreviewTest extends TestCase
{
    private const HEADER = 'Merchant;Datum založení;Datum zaplacení;Datum převodu;Měsíc fakturace;ID ComGate;Metoda;Produkt;Popis;E-mail plátce;Variabilní symbol plátce;Variabilní symbol převodu;ID od klienta;Měna;Potvrzená částka;Převedená částka;Poplatek celkem;Poplatek mezibankovní;Poplatek asociace;Poplatek zpracovatel;Typ karty';
    private const FIRST = '111111;2026-04-23 14:10:29;2026-04-23 14:10:29;2026-04-27;;TEST-EX01-FIXT;Karta online;;"Pomocný popis; ""zboží""";payer@example.invalid;;123000179;internal.;CZK;119,00;117,81;1,19;0,24;0,38;0,57;EU_CONSUMER';
    private const REFUND = '111111;;;2026-04-27;;TEST-RE01-FIXT;Refundace;;;;;;;CZK;-20,00;-20,10;0,10;;;;';
    private const FEE = '-;;;2026-04-27;;;Poplatek;;;;;;;CZK;0,00;-0,50;0,50;;;;';
    private const SUMMARY = '-;;;2026-04-27;;;;suma;-;-;-;123000179;-;CZK;99,00;97,21;1,79;0,24;0,38;1,17;';

    public function testOfficialCsvShapeAcceptsWindows1250AndVerifiesSignedTotals(): void
    {
        $csv = $this->statement(self::FIRST, $this->adjustment(self::REFUND), $this->adjustment(self::FEE), self::SUMMARY);
        $encoded = iconv('UTF-8', 'Windows-1250', str_replace("\n", "\r\n", $csv));
        self::assertIsString($encoded);
        $result = ComgatePayoutCsv::parse($encoded);
        self::assertSame(['gross' => 9900, 'fee' => 179, 'net' => 9721], $result['totals']);
        self::assertTrue($result['statement_total_verified']);
        self::assertSame(['payment', 'refund', 'fee'], array_column($result['rows'], 'kind'));
        self::assertStringNotContainsString('example.invalid', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('internal.', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testTypedExportWithBomKeepsSourceNetForFeesBilledSeparately(): void
    {
        $row = str_replace('CZK;119,00;117,81', 'EUR;119.00;119.00', self::FIRST);
        $typed = "\xEF\xBB\xBF" . 'typ;' . self::HEADER . "\n1;" . $row . "\n";
        $result = ComgatePayoutCsv::parse($typed);
        self::assertSame('EUR', $result['currency']);
        self::assertSame(['gross' => 11900, 'fee' => 119, 'net' => 11900], $result['totals']);
        self::assertFalse($result['statement_total_verified']);
    }

    #[DataProvider('malformed')]
    public function testRejectsMalformedInput(string $contents, string $code, int $row): void
    {
        try {
            ComgatePayoutCsv::parse($contents);
            self::fail('Neplatný výpis byl přijat.');
        } catch (QuickReceiptException $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame($row, $e->extra['row']);
        }
    }

    public static function malformed(): iterable
    {
        yield 'blank heading' => ["\n" . self::FIRST, 'pos_payout_invalid_csv', 1];
        yield 'partial data' => [self::HEADER . "\n" . substr(self::FIRST, 0, -7 - strlen(';EU_CONSUMER')), 'pos_payout_invalid_csv', 2];
        yield 'duplicate columns' => [self::HEADER . ';Měna' . "\n" . self::FIRST . ';CZK', 'pos_payout_invalid_csv', 1];
        yield 'malformed quote' => [self::HEADER . "\n" . str_replace('""zboží"""', '"zboží', self::FIRST), 'pos_payout_invalid_csv', 2];
        yield 'invalid date' => [self::HEADER . "\n" . str_replace('2026-04-27', '2026-04-31', self::FIRST), 'pos_payout_invalid_csv', 2];
        yield 'partial digit' => [self::HEADER . "\n" . str_replace('119,00', '119,0', self::FIRST), 'pos_payout_invalid_csv', 2];
        yield 'multiple payouts' => [self::HEADER . "\n" . self::FIRST . "\n" . str_replace('123000179', '123000180', self::FIRST), 'pos_payout_invalid_csv', 3];
        yield 'totals mismatch' => [self::HEADER . "\n" . self::FIRST . "\n" . self::SUMMARY, 'pos_payout_total_mismatch', 3];
    }

    public function testMatchesExactProviderAmountCurrencyCompanyAndDeviceWithoutChangingRecords(): void
    {
        [$service, $pdo] = $this->service();
        $row = static fn (string $suffix, string $gross = '119,00'): string => str_replace(
            ['EX01', '119,00'], [$suffix, $gross], self::FIRST,
        );
        $csv = $this->statement(self::FIRST, $row('FOR1'), $row('DEV2'), $row('EX02'), $row('AMNT', '199,00'),
            $row('PEND'), $row('UNCO'), $row('DUPL'), $row('DUPL'));
        $before = $pdo->query('SELECT * FROM pos_terminal_attempts ORDER BY provider_transaction_id')->fetchAll(PDO::FETCH_ASSOC);
        $preview = $service->preview(1, 21, $csv);
        self::assertSame([
            'matched', 'unmatched', 'unmatched', 'unmatched', 'amount_mismatch',
            'pending_receipt', 'unconfirmed', 'duplicate', 'duplicate',
        ], array_column($preview['rows'], 'status'));
        self::assertSame(1, $preview['matched_count']);
        self::assertSame(301, $preview['rows'][0]['invoice_id']);
        self::assertSame('P-TEST-1', $preview['rows'][0]['invoice_number']);
        self::assertNull($preview['rows'][1]['device_name']);
        self::assertNull($preview['rows'][2]['recorded_amount']);
        self::assertSame(11900, $preview['rows'][4]['recorded_amount']);
        self::assertSame($preview, $service->preview(1, 21, $csv));
        self::assertSame(2, $service->preview(1, null, $csv)['matched_count']);
        self::assertSame('currency_mismatch', $service->preview(1, 21, $this->statement(str_replace('CZK', 'EUR', self::FIRST)))['rows'][0]['status']);
        self::assertSame($before, $pdo->query('SELECT * FROM pos_terminal_attempts ORDER BY provider_transaction_id')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testRejectsDeviceOfAnotherCompany(): void
    {
        [$service] = $this->service();
        $this->expectExceptionMessage('Vyberte pokladní zařízení této firmy.');
        $service->preview(1, 23, $this->statement(self::FIRST));
    }

    public function testActionRequiresSessionAndPermissionsAndAcceptsUploadedCsv(): void
    {
        [$service] = $this->service();
        $action = new ComgatePayoutPreviewAction($service);
        $request = new ServerRequestFactory()->createServerRequest('POST', '/api/pos/comgate/payout-preview')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 1)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withQueryParams(['device_id' => '21']);
        self::assertSame(403, $action($request, new Response())->getStatusCode());
        self::assertSame(403, $action($request->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer'), new Response())->getStatusCode());

        $file = new UploadedFile(new StreamFactory()->createStream($this->statement(self::FIRST)), 'payout.csv', 'text/csv');
        $session = $request->withUploadedFiles(['file' => $file])->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        self::assertSame(403, $action($session->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 2, 'role' => 'client']), new Response())->getStatusCode());
        $response = $action($session, new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(1, json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['matched_count']);
    }

    private function service(): array
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE eet_devices (supplier_id INTEGER, id INTEGER, name TEXT)');
        $pdo->exec('CREATE TABLE pos_terminal_attempts (supplier_id INTEGER, device_id INTEGER, receipt_id INTEGER,
            provider_transaction_id TEXT UNIQUE, status TEXT, amount_cents INTEGER)');
        $pdo->exec('CREATE TABLE quick_receipts (supplier_id INTEGER, id INTEGER, invoice_id INTEGER)');
        $pdo->exec('CREATE TABLE invoices (supplier_id INTEGER, id INTEGER, varsymbol TEXT)');
        $pdo->exec("INSERT INTO eet_devices VALUES (1, 21, 'První pokladna'), (1, 22, 'Druhá pokladna'), (2, 23, 'Jiná firma')");
        $pdo->exec("INSERT INTO invoices VALUES (1, 301, 'P-TEST-1'), (2, 302, 'P-TEST-2')");
        $pdo->exec('INSERT INTO quick_receipts VALUES (1, 101, 301), (2, 102, 302)');
        $pdo->exec("INSERT INTO pos_terminal_attempts VALUES
            (1, 21, 101, 'TEST-EX01-FIXT', 'completed', 11900), (2, 23, 102, 'TEST-FOR1-FIXT', 'completed', 11900),
            (1, 22, 101, 'TEST-DEV2-FIXT', 'completed', 11900), (1, 21, 101, 'TEST-AMNT-FIXT', 'completed', 11900),
            (1, 21, NULL, 'TEST-PEND-FIXT', 'paid', 11900), (1, 21, NULL, 'TEST-UNCO-FIXT', 'pending', 11900),
            (1, 21, 101, 'TEST-DUPL-FIXT', 'completed', 11900)");
        $db = $this->createStub(Connection::class);
        $db->method('pdo')->willReturn($pdo);
        return [new ComgatePayoutPreview($db), $pdo];
    }

    private function statement(string ...$lines): string
    {
        return self::HEADER . "\n" . implode("\n", $lines) . "\n";
    }

    private function adjustment(string $row): string
    {
        $cells = explode(';', $row);
        $cells[11] = '123000179';
        return implode(';', $cells);
    }
}
