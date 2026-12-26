<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use InvalidArgumentException;
use MyInvoice\Support\CzechTextEncoding;
use MyInvoice\Support\Slugifier;
use MyInvoice\Support\Spreadsheet\SafeSpreadsheetReader;
use MyInvoice\Support\Spreadsheet\SpreadsheetLimitException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Psr\Http\Message\UploadedFileInterface;

final class CashJournalOpeningImport
{
    private const MAX_ROWS = 100;
    private const LIMIT_MESSAGE = 'Soubor může obsahovat nejvýše 100 řádků pod hlavičkou.';
    private const HEADER_MESSAGE = 'Použijte sloupce Typ, Účet/pokladna, Měna, Zůstatek a volitelně Hodnota v CZK.';

    public static function parse(UploadedFileInterface $file): array
    {
        $bytes = CashJournalOpeningUpload::bytes($file);
        $matrix = match (strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION))) {
            'csv' => self::csv($bytes),
            'xlsx' => self::xlsx($bytes),
            default => throw new InvalidArgumentException('Nahrajte soubor CSV nebo XLSX.'),
        };
        $columns = self::columns(array_shift($matrix) ?? []);
        $result = [];
        foreach ($matrix as $index => $cells) {
            $row = $index + 2;
            $cells = array_map('trim', $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if (count($cells) !== count($columns)) {
                throw new InvalidArgumentException("Řádek $row má jiný počet sloupců než hlavička.");
            }
            $data = array_combine($columns, $cells);
            $instrument = match (mb_strtolower($data['instrument'])) {
                'banka', 'bank' => 'bank',
                'pokladna', 'cash' => 'cash',
                default => throw new InvalidArgumentException("Řádek $row musí mít typ Banka nebo Pokladna."),
            };
            $account = $data['account'];
            if ($account === '' || mb_strlen($account) > 255 || preg_match('/[\p{C}]|^=/u', $account)) {
                throw new InvalidArgumentException("Řádek $row musí obsahovat číslo účtu s kódem banky, IBAN nebo název pokladny.");
            }
            $currency = strtoupper($data['currency']);
            if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
                throw new InvalidArgumentException("Řádek $row musí mít třípísmenný kód měny.");
            }
            $amount = self::amount($data['amount'], $row);
            $czk = ($data['amount_czk'] ?? '') === '' ? null : self::amount($data['amount_czk'], $row);
            if ($currency === 'CZK') {
                $czk ??= $amount;
                if ($czk !== $amount) {
                    throw new InvalidArgumentException("Řádek $row má odlišný zůstatek a hodnotu v CZK.");
                }
            }
            if ($czk !== null && ($amount <=> 0) !== ($czk <=> 0)) {
                throw new InvalidArgumentException("Řádek $row musí mít u obou částek stejné znaménko.");
            }
            $result[] = [
                'row' => $row,
                'instrument' => $instrument,
                'account' => $account,
                'currency' => $currency,
                'amount' => $amount,
                'amount_czk' => $czk,
            ];
        }
        if ($result === []) {
            throw new InvalidArgumentException('Pod hlavičkou chybí počáteční zůstatky.');
        }
        return $result;
    }

    private static function columns(array $headers): array
    {
        $columns = [];
        foreach ($headers as $header) {
            $column = match (strtolower(Slugifier::transliterate(trim($header)))) {
                'typ', 'type', 'instrument' => 'instrument',
                'ucet/pokladna', 'ucet / pokladna', 'ucet', 'account', 'account/cash' => 'account',
                'mena', 'currency' => 'currency',
                'zustatek', 'balance', 'amount' => 'amount',
                'hodnota v czk', 'hodnota v kc', 'amount czk', 'amount_czk', 'balance czk' => 'amount_czk',
                default => throw new InvalidArgumentException(self::HEADER_MESSAGE),
            };
            if (in_array($column, $columns, true)) {
                throw new InvalidArgumentException(self::HEADER_MESSAGE);
            }
            $columns[] = $column;
        }
        if (array_diff(['instrument', 'account', 'currency', 'amount'], $columns)) {
            throw new InvalidArgumentException(self::HEADER_MESSAGE);
        }
        return $columns;
    }

    private static function amount(string $value, int $row): string
    {
        $value = str_replace(["\u{00A0}", "\u{202F}"], ' ', $value);
        if (!preg_match('/^([+-]?)(\d{1,12}|\d{1,3}(?: \d{3}){1,3})(?:[,.](\d{1,2}))?$/D', $value, $parts)) {
            throw new InvalidArgumentException("Řádek $row obsahuje neplatnou částku. Použijte nejvýše 12 číslic a 2 desetinná místa.");
        }
        $whole = ltrim(str_replace(' ', '', $parts[2]), '0');
        $amount = ($whole === '' ? '0' : $whole) . '.' . str_pad($parts[3] ?? '', 2, '0');
        return $parts[1] === '-' && $amount !== '0.00' ? '-' . $amount : $amount;
    }

    private static function csv(string $bytes): array
    {
        $text = CzechTextEncoding::toUtf8($bytes);
        if ($text === null || str_contains($text, "\0")) {
            throw new InvalidArgumentException('Soubor CSV nelze přečíst. Uložte jej v kódování UTF-8.');
        }
        $lines = preg_split('/\r\n|\r|\n/', rtrim($text, "\r\n"), self::MAX_ROWS + 2);
        if (count($lines) > self::MAX_ROWS + 1) {
            throw new InvalidArgumentException(self::LIMIT_MESSAGE);
        }
        $delimiter = str_contains($lines[0], ';') ? ';' : (str_contains($lines[0], "\t") ? "\t" : ',');
        $matrix = [];
        foreach ($lines as $index => $line) {
            if (strlen($line) > 4096 || substr_count($line, '"') % 2 !== 0) {
                throw new InvalidArgumentException('Zkontrolujte délku a uvozovky na řádku ' . ($index + 1) . '.');
            }
            $matrix[] = $line === '' ? [] : str_getcsv($line, $delimiter, '"', '');
        }
        return $matrix;
    }

    private static function xlsx(string $bytes): array
    {
        $reader = new SafeSpreadsheetReader(self::MAX_ROWS + 1, 5, 8_000_000, 256);
        $book = null;
        try {
            $book = $reader->load($bytes, [SafeSpreadsheetReader::TYPE_XLSX], false);
            if ($book->getSheetCount() !== 1) {
                throw new InvalidArgumentException('Importujte pouze jeden list XLSX.');
            }
            $sheet = $book->getSheet(0);
            $numeric = [];
            $matrix = $reader->matrix($sheet, static function (Cell $cell) use (&$numeric): string {
                $value = $cell->getValue();
                if (in_array($cell->getDataType(), [DataType::TYPE_FORMULA, DataType::TYPE_ERROR], true)
                    || (!is_string($value) && !is_int($value) && !is_float($value))
                    || (!is_string($value) && Date::isDateTimeFormat($cell->getStyle()->getNumberFormat()))) {
                    throw new InvalidArgumentException('Do buňky ' . $cell->getCoordinate() . ' vložte text nebo číslo bez vzorce.');
                }
                if (!is_string($value)) {
                    $numeric[Coordinate::columnIndexFromString($cell->getColumn()) - 1] = $cell->getCoordinate();
                }
                return (string) $value;
            });
            $account = array_search('account', self::columns($matrix[0] ?? []), true);
            if (isset($numeric[$account])) {
                throw new InvalidArgumentException("Účet nebo pokladnu v buňce $numeric[$account] zadejte jako text.");
            }
            return $matrix;
        } catch (SpreadsheetLimitException $e) {
            throw new InvalidArgumentException($e->reason === 'too_many_rows' ? self::LIMIT_MESSAGE : $e->getMessage(), 0, $e);
        } finally {
            $book?->disconnectWorksheets();
        }
    }
}
