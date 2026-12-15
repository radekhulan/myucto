<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Mobile\QuickReceiptException;

final class ComgatePayoutCsv
{
    public const MAX_BYTES = 1_048_576;
    private const MAX_ROWS = 2000;
    private const REQUIRED = [
        'merchant', 'datum převodu', 'id comgate', 'metoda', 'produkt', 'variabilní symbol převodu',
        'měna', 'potvrzená částka', 'převedená částka', 'poplatek celkem',
    ];

    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new QuickReceiptException('pos_payout_file_size', 'Soubor může mít nejvýše 1 MB.');
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
            if (!mb_check_encoding($content, 'UTF-8')) {
                throw self::invalid(1);
            }
        } elseif (!mb_check_encoding($content, 'UTF-8')) {
            $content = @iconv('Windows-1250', 'UTF-8', $content);
            if ($content === false) {
                throw self::invalid(1);
            }
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 1) {
            throw self::invalid(1);
        }

        $offset = 0;
        $header = array_map(static fn (string $cell): string => mb_strtolower(trim($cell), 'UTF-8'),
            self::readRecord($content, $offset, 1));
        if (array_diff(self::REQUIRED, $header) !== [] || count(array_unique($header)) !== count($header)) {
            throw self::invalid(1);
        }
        $rows = [];
        $scope = null;
        $summary = null;
        $totals = ['gross' => 0, 'fee' => 0, 'net' => 0];
        $line = 2;
        while ($offset < strlen($content)) {
            if (strspn($content, "\r\n", $offset) === strlen($content) - $offset) {
                break;
            }
            if ($line > self::MAX_ROWS + 2) {
                throw new QuickReceiptException('pos_payout_row_limit', 'Výpis může mít nejvýše 2 000 položek.');
            }
            $values = self::readRecord($content, $offset, $line);
            if (count($values) !== count($header) || $summary !== null) {
                throw self::invalid($line);
            }
            $valuesByName = array_combine($header, array_map('trim', $values));
            $key = self::payoutKey($valuesByName, $line);
            if ($scope !== null && $scope !== $key) {
                throw self::invalid($line);
            }
            $scope = $key;
            $amounts = [
                'gross' => self::cents($valuesByName['potvrzená částka'], $line),
                'fee' => self::cents($valuesByName['poplatek celkem'], $line),
                'net' => self::cents($valuesByName['převedená částka'], $line),
            ];
            $merchant = $valuesByName['merchant'];
            $transactionId = $valuesByName['id comgate'];
            if ($merchant === '-' && $transactionId === ''
                && mb_strtolower($valuesByName['produkt'], 'UTF-8') === 'suma') {
                $summary = $amounts;
                if ($totals !== $summary) {
                    throw new QuickReceiptException('pos_payout_total_mismatch', 'Součty položek nesouhlasí s výpisem.', extra: ['row' => $line]);
                }
            } else {
                if (count($rows) >= self::MAX_ROWS) {
                    throw new QuickReceiptException('pos_payout_row_limit', 'Výpis může mít nejvýše 2 000 položek.');
                }
                if (preg_match('/^(?:[0-9]{1,20}|-)$/D', $merchant) !== 1
                    || ($transactionId !== '' && preg_match('/^[A-Z0-9]{4}(?:-[A-Z0-9]{4}){2}$/D', $transactionId) !== 1)) {
                    throw self::invalid($line);
                }
                $kind = self::kind($valuesByName, $amounts['gross'], $amounts['fee']);
                $rows[] = ['row' => $line, 'transaction_id' => $transactionId !== '' ? $transactionId : null,
                    'merchant' => $merchant !== '-' ? $merchant : null, 'kind' => $kind] + $amounts;
                foreach ($amounts as $column => $amount) {
                    $totals[$column] += $amount;
                }
            }
            $line++;
        }
        if ($scope === null || $rows === []) {
            throw self::invalid(2);
        }
        return $scope + ['totals' => $totals, 'statement_total_verified' => $summary !== null, 'rows' => $rows];
    }

    /** @return list<string> */
    private static function readRecord(string $content, int &$offset, int $line): array
    {
        $cell = '(?:"(?:[^"]++|"")*+"|[^;"\r\n]*+)';
        if (preg_match('/\G(' . $cell . '(?:;' . $cell . ')*)[\r]?(?:\n|\r|\z)/', $content, $matches, 0, $offset) !== 1
            || $matches[1] === '' || strlen($matches[1]) > 16_384) {
            throw self::invalid($line);
        }
        $offset += strlen($matches[0]);
        return str_getcsv($matches[1], ';', '"', '');
    }

    private static function payoutKey(array $values, int $line): array
    {
        $date = $values['datum převodu'];
        $currency = $values['měna'];
        $variableSymbol = $values['variabilní symbol převodu'];
        if (!IsoDate::isValid($date) || !in_array($currency, ['CZK', 'EUR'], true)
            || preg_match('/^[0-9]{1,12}$/D', $variableSymbol) !== 1) {
            throw self::invalid($line);
        }
        return ['payout_date' => $date, 'currency' => $currency, 'variable_symbol' => $variableSymbol];
    }

    private static function kind(array $values, int $gross, int $fee): string
    {
        $description = $values['metoda'] . ' ' . $values['produkt'];
        if (preg_match('/\b(?:refund\w*|vratka|storno|chargeback)\b/iu', $description) === 1) {
            return 'refund';
        }
        if (($gross === 0 && $fee !== 0) || preg_match('/\b(?:poplatek|fee)\b/iu', $description) === 1) {
            return 'fee';
        }
        return $gross > 0 && $values['merchant'] !== '-' && $values['id comgate'] !== '' ? 'payment' : 'other';
    }

    private static function cents(string $value, int $line): int
    {
        if (preg_match('/^(-?)([0-9]{1,10})[,.]([0-9]{2})$/D', $value, $match) !== 1) {
            throw self::invalid($line);
        }
        return ($match[1] === '-' ? -1 : 1) * ((int) $match[2] * 100 + (int) $match[3]);
    }

    private static function invalid(int $row): QuickReceiptException
    {
        return new QuickReceiptException('pos_payout_invalid_csv', 'Výpis Comgate má neplatný formát.', extra: ['row' => $row]);
    }
}
