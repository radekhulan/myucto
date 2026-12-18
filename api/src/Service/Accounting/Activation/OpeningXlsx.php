<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Activation;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Payroll\Component\PayrollInputTabularParser;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class OpeningXlsx
{
    private const BALANCE = ['Účet', 'Název', 'MD', 'Dal', 'Dimenze'];
    private const DOCUMENTS = [
        'Typ', 'Číslo dokladu', 'VS', 'IČO', 'Název partnera', 'Datum vystavení', 'DUZP', 'Splatnost',
        'Měna', 'Částka celkem', 'Zbývá uhradit', 'Kurz', 'Účet',
    ];
    private const DATES = ['Datum vystavení', 'DUZP', 'Splatnost'];

    public function __construct(private readonly Connection $db, private readonly PayrollInputTabularParser $parser) {}

    public function template(string $kind): Spreadsheet
    {
        $columns = $kind === 'balance' ? self::BALANCE : self::DOCUMENTS;
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($columns);
        foreach ($columns as $index => $column) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->getColumnDimension($letter)->setWidth(max(16, mb_strlen($column) + 3));
            if (in_array($column, ['Účet', 'Číslo dokladu', 'VS', 'IČO'], true)) {
                $sheet->getStyle($letter . ':' . $letter)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }
            if (in_array($column, self::DATES, true)) {
                $sheet->getStyle($letter . ':' . $letter)->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            }
        }
        $sheet->getStyle('A1:' . Coordinate::stringFromColumnIndex(count($columns)) . '1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        return $book;
    }

    public function writeTemplate(string $kind, string $path): void
    {
        $book = $this->template($kind);
        try {
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function rows(string $kind, string $content): array
    {
        $required = $kind === 'balance' ? ['Účet', 'MD', 'Dal'] : self::DOCUMENTS;
        try {
            $rows = $this->parser->parse('xlsx', $content, $required, 8, self::DATES, 500)['rows'];
        } catch (\InvalidArgumentException|\PhpOffice\PhpSpreadsheet\Exception $e) {
            throw new PostingException('opening_xlsx_invalid', $e->getMessage(), 422);
        }
        if ($rows === [] || count($rows) > 500) {
            throw new PostingException('opening_xlsx_size', 'Soubor musí obsahovat 1 až 500 datových řádků.', 422);
        }
        return $rows;
    }

    public function wasImported(int $supplierId, string $kind, string $hash): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM accounting_opening_xlsx_imports WHERE supplier_id = ? AND import_kind = ? AND file_hash = UNHEX(?)');
        $stmt->execute([$supplierId, $kind, $hash]);
        return $stmt->fetchColumn() !== false;
    }

    public function register(int $supplierId, string $kind, string $hash): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new PostingException('opening_xlsx_invalid', 'Neplatný otisk importního souboru.', 422);
        }
        $stmt = $this->db->pdo()->prepare('INSERT IGNORE INTO accounting_opening_xlsx_imports (supplier_id, import_kind, file_hash) VALUES (?, ?, UNHEX(?))');
        $stmt->execute([$supplierId, $kind, $hash]);
        if ($stmt->rowCount() !== 1) {
            throw new PostingException('opening_xlsx_duplicate', 'Tento soubor již byl importován.', 409);
        }
    }

    public static function number(string $raw, int $decimals = 2): ?float
    {
        $raw = str_replace([' ', "\u{00a0}", "\u{202f}", ','], ['', '', '', '.'], trim($raw));
        return preg_match('/^\d{1,10}(?:\.\d{1,' . $decimals . '})?$/D', $raw) ? (float) $raw : null;
    }

    public static function date(string $raw): ?string
    {
        if (preg_match('/^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})$/D', $raw, $parts)) {
            $raw = sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
        }
        return $raw >= '1000-01-01' && IsoDate::isValid($raw) ? $raw : null;
    }
}
