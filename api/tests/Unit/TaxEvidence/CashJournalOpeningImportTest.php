<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\TaxEvidence;

use InvalidArgumentException;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningImport;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningProof;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

final class CashJournalOpeningImportTest extends TestCase
{
    private const HEADER = "Typ;Účet/pokladna;Měna;Zůstatek;Hodnota v CZK\r\n";
    private const PDF = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n";

    public function testCzechCsvPreservesNumbersAndRowPositions(): void
    {
        $csv = "\xef\xbb\xbf" . self::HEADER . "Banka;0000123/0800;czk;-12\u{00a0}345,60;\r\n\r\n"
            . "Pokladna;\"Prodejna; hlavní\";EUR;100,5;2 510,00\r\n";
        self::assertSame([
            ['row' => 2, 'instrument' => 'bank', 'account' => '0000123/0800', 'currency' => 'CZK', 'amount' => '-12345.60', 'amount_czk' => '-12345.60'],
            ['row' => 4, 'instrument' => 'cash', 'account' => 'Prodejna; hlavní', 'currency' => 'EUR', 'amount' => '100.50', 'amount_czk' => '2510.00'],
        ], CashJournalOpeningImport::parse(self::upload($csv, 'zůstatky.CSV')));
    }

    public function testOptionalCzkAndLocalizedColumns(): void
    {
        $csv = "Currency,Account,Type,Balance\nusd,CZ1234567890123456789012,bank,\"999999999999,99\"";
        $row = CashJournalOpeningImport::parse(self::upload($csv, 'a.csv'))[0];
        self::assertSame('999999999999.99', $row['amount']);
        self::assertNull($row['amount_czk']);
        $csv = iconv('UTF-8', 'Windows-1250', "Typ\tÚčet\tMěna\tZůstatek\nPokladna\tTřešť\tCZK\t-0");
        $row = CashJournalOpeningImport::parse(self::upload($csv, 'b.csv'))[0];
        self::assertSame('Třešť', $row['account']);
        self::assertSame('0.00', $row['amount_czk']);
    }

    public function testHundredRowsAreAccepted(): void
    {
        $csv = self::HEADER . str_repeat("Pokladna;P;CZK;1;\n", 100);
        self::assertCount(100, CashJournalOpeningImport::parse(self::upload($csv, 'a.csv')));
    }

    public function testXlsx(): void
    {
        $rows = CashJournalOpeningImport::parse(self::upload(self::xlsx(24.07), 'a.xlsx'));
        self::assertSame([
            ['row' => 2, 'instrument' => 'bank', 'account' => '0000123/0800', 'currency' => 'EUR', 'amount' => '24.07', 'amount_czk' => '600.10'],
        ], $rows);
    }

    #[DataProvider('invalidImports')]
    public function testInvalidImport(string $bytes, string $filename = 'a.csv'): void
    {
        $this->expectException(InvalidArgumentException::class);
        CashJournalOpeningImport::parse(self::upload($bytes, $filename));
    }

    public static function invalidImports(): iterable
    {
        yield 'duplicate column' => ["Typ;Účet;Měna;Zůstatek;Amount\nBanka;001/0100;CZK;0;0"];
        yield 'missing rows' => [self::HEADER];
        yield 'unknown type' => [self::HEADER . 'Typ;Hlavní;EUR;1;25'];
        yield 'missing account' => [self::HEADER . 'Banka;;EUR;1;25'];
        yield 'missing currency' => [self::HEADER . 'Pokladna;Hlavní;;1;25'];
        yield 'amount too big' => [self::HEADER . 'Pokladna;P;CZK;1000000000000;'];
        yield 'precision' => [self::HEADER . 'Pokladna;P;CZK;0.001;'];
        yield 'mismatched CZK' => [self::HEADER . 'Pokladna;P;CZK;2;3'];
        yield 'wrong sign' => [self::HEADER . 'Pokladna;P;EUR;-2;50'];
        yield 'ambiguous thousands' => [self::HEADER . 'Pokladna;P;CZK;1 2;'];
        yield 'formula CSV' => [self::HEADER . 'Pokladna;P;CZK;=2+2;'];
        yield 'unmatched quote' => [self::HEADER . 'Pokladna;"P;CZK;1;'];
        yield 'extra column' => [self::HEADER . 'Pokladna;P;CZK;1;1;2'];
        yield 'too many rows' => [self::HEADER . str_repeat("Pokladna;P;CZK;1;\n", 101)];
        yield 'extension' => [self::HEADER . 'Pokladna;P;CZK;1;', 'a.xls'];
        yield 'fake workbook' => ['not xlsx', 'a.xlsx'];
    }

    #[DataProvider('invalidWorkbooks')]
    public function testInvalidWorkbook(float|string $amount, bool $secondSheet, string|int $account): void
    {
        $this->expectException(InvalidArgumentException::class);
        CashJournalOpeningImport::parse(self::upload(self::xlsx($amount, $secondSheet, $account), 'a.xlsx'));
    }

    public static function invalidWorkbooks(): iterable
    {
        yield 'formula Excel' => ['=3+4', false, '0000123/0800'];
        yield 'multiple sheets' => [10, true, '0000123/0800'];
        yield 'numeric account' => [10, false, 123];
    }

    public function testProofPreservesOriginalBytesAndRemovesPath(): void
    {
        $pdf = "\xef\xbb\xbf " . self::PDF;
        $file = self::upload($pdf, '..\\folder/Výpis.PDF');
        self::assertSame(['name' => 'Výpis.PDF', 'mime' => 'application/pdf', 'bytes' => $pdf], CashJournalOpeningProof::read($file));
        foreach (['png' => 'image/png', 'jpeg' => 'image/jpeg'] as $ext => $mime) {
            $image = imagecreatetruecolor(3, 3);
            ob_start();
            $ext === 'png' ? imagepng($image) : imagejpeg($image);
            $bytes = ob_get_clean();
            self::assertSame($mime, CashJournalOpeningProof::read(self::upload($bytes, 'scan.' . $ext))['mime']);
        }
    }

    #[DataProvider('invalidProofs')]
    public function testInvalidProof(string $bytes, string $name, ?int $size = null, int $error = UPLOAD_ERR_OK): void
    {
        $this->expectException(InvalidArgumentException::class);
        CashJournalOpeningProof::read(self::upload($bytes, $name, $size, $error));
    }

    public static function invalidProofs(): iterable
    {
        yield 'empty' => ['', 'empty.pdf'];
        yield 'wrong extension' => [self::PDF, 'scan.jpg'];
        yield 'disallowed file' => [self::PDF, 'file.php'];
        yield 'header injection' => [self::PDF, "scan\r\nname.pdf"];
        yield 'invalid first character' => [self::PDF, '"scan.pdf'];
        yield 'PDF with active prefix' => ['<html>' . self::PDF, 'file.pdf'];
        yield 'truncated PDF' => ['%PDF-1.7', 'file.pdf'];
        yield 'truncated PNG' => ["\x89PNG\r\n\x1A\n", 'scan.png'];
        yield 'partial upload' => [self::PDF, 'scan.pdf', null, UPLOAD_ERR_PARTIAL];
        yield 'size mismatch' => [self::PDF, 'scan.pdf', 2];
    }

    public function testActualSizeLimitEvenWithSmallReportedSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('5 MiB');
        CashJournalOpeningProof::read(self::upload(str_repeat('x', 5 * 1024 * 1024 + 1), 'scan.pdf', 1));
    }

    private static function upload(string $bytes, string $name, ?int $size = null, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream($bytes), $name, 'text/plain', $size ?? strlen($bytes), $error);
    }

    private static function xlsx(float|string $amount, bool $secondSheet = false, string|int $account = '0000123/0800'): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['Type', 'Account', 'Currency', 'Balance', 'Amount CZK'],
            ['bank', $account, 'EUR', $amount, 600.10],
        ]);
        if ($secondSheet) {
            $book->createSheet();
        }
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas(false);
        ob_start();
        $writer->save('php://output');
        $book->disconnectWorksheets();
        return ob_get_clean();
    }
}
