<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use DateTimeImmutable;
use InvalidArgumentException;
use MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry;
use RuntimeException;

/** An attached Fio statement can verify a month within an aggregate GPC import. */
final class FioMonthlyStatementEvidence
{
    /** @return array{statement: array, transactions: list<array>}|null */
    public static function verify(array $statement, string $pdf, array $transactions, string $from, string $to): ?array
    {
        try {
            $text = (new BankStatementPdfParserRegistry([]))->extractText($pdf);
            // Some Fio PDFs return these glyphs in the wrong encoding in the text layer.
            $text = strtr($text, ['È' => 'Č', 'è' => 'č', 'ì' => 'ě', 'ù' => 'ů', 'ø' => 'ř']);
            $header = self::header($text, $from, $to);
            if ($header === null || AuthoritativeTransactionReconciler::account($header['account'], '2010')
                !== AuthoritativeTransactionReconciler::account($statement['account_number'], $statement['bank_code'])
                || ($statement['curr_balance'] !== null && StatementBalanceService::cents($statement['curr_balance']) !== $header['curr_balance'])) {
                return null;
            }
            $bankRows = self::movements($text, $from, $to);
        } catch (InvalidArgumentException | RuntimeException) {
            return null;
        }
        if ($bankRows === null) return null;

        $incoming = 0;
        $outgoing = 0;
        $expected = [];
        foreach ($bankRows as [$date, $cents]) {
            $expected[$date . ':' . $cents] = ($expected[$date . ':' . $cents] ?? 0) + 1;
            $incoming += max(0, $cents);
            $outgoing += max(0, -$cents);
        }
        if ($incoming !== $header['credit_total'] || $outgoing !== $header['debit_total']) return null;

        $verified = [];
        $usedReferences = [];
        foreach ($transactions as $row) {
            $date = $row['posted_at'];
            if ($date < $from || $date > $to) continue;
            if (!in_array($row['currency'], [null, '', 'CZK'], true)) return null;
            try {
                $cents = StatementBalanceService::cents($row['amount']);
            } catch (InvalidArgumentException) {
                return null;
            }
            $reference = (string) $row['bank_ref'];
            if ((int) $row['statement_id'] !== (int) $statement['id']) {
                // A bank reference proves this external row is already covered by the PDF.
                // Ordinary ignored movements in the original statement still affect the balance.
                if ($row['match_status'] === 'ignored' && ($bankRows[$reference] ?? null) === [$date, $cents]) continue;
                return null;
            }
            $key = $date . ':' . $cents;
            if (($expected[$key] ?? 0) === 0) return null;
            if ($reference !== '') {
                if (isset($usedReferences[$reference]) || ($bankRows[$reference] ?? null) !== [$date, $cents]) return null;
                $usedReferences[$reference] = true;
            }
            --$expected[$key];
            $verified[] = $row;
        }
        if (count($verified) !== count($bankRows)) return null;

        foreach (['prev_balance', 'curr_balance', 'credit_total', 'debit_total'] as $field) {
            $statement[$field] = number_format($header[$field] / 100, 2, '.', '');
        }
        // The attached bank evidence covers this month, but the original GPC covers a wider range.
        $statement['has_file'] = false;
        return ['statement' => $statement, 'transactions' => $verified];
    }

    private const DATE = '\d{1,2}\.\d{1,2}\.\d{4}';
    private const AMOUNT = '[+-]?(?:\d{1,3}(?:[ \x{00a0}\x{202f}]\d{3})+|\d+),\d{2}';

    private static function header(string $text, string $from, string $to): ?array
    {
        if (preg_match('/^BIC\h+FIOBCZPPXXX\h*$/mu', $text) !== 1
            || preg_match('/^Měna účtu\h+(?:Kč|CZK)\h*$/mu', $text) !== 1
            || preg_match('#^Číslo účtu:\h+([\d-]+)/2010\h*$#mu', $text, $account) !== 1
            || preg_match('/^Výpis za období\h+(' . self::DATE . ')\h*[-–]\h*(' . self::DATE . ')\h*$/mu', $text, $period) !== 1
            || self::date($period[1]) !== $from || self::date($period[2]) !== $to) {
            return null;
        }
        $header = ['account' => $account[1]];
        foreach (['Starý zůstatek' => 'prev_balance', 'Nový zůstatek' => 'curr_balance',
            'Suma příjmů' => 'credit_total', 'Suma výdajů' => 'debit_total'] as $label => $field) {
            if (preg_match('/^' . $label . '\h+(' . self::AMOUNT . ')\h*$/mu', $text, $value) !== 1) return null;
            $header[$field] = self::cents($value[1]);
        }
        if ($header['credit_total'] < 0 || $header['debit_total'] > 0
            || $header['prev_balance'] + $header['credit_total'] + $header['debit_total'] !== $header['curr_balance']) return null;
        $header['debit_total'] = -$header['debit_total'];
        return $header;
    }

    /** @return array<string, array{string, int}>|null */
    private static function movements(string $text, string $from, string $to): ?array
    {
        $start = strpos($text, 'Výpis operací');
        $end = strpos($text, 'konec sestavy', $start === false ? 0 : $start);
        if ($start === false || $end === false) return null;
        // A long card merchant name can wrap before the operation reference.
        preg_match_all('/^(' . self::DATE . ')\h+[^\r\n]+?\h+(' . self::AMOUNT . ')\h*\R'
            . self::DATE . '[^\r\n]*\R(?:(?!' . self::DATE . '|\d{8,40}(?=\h|$))[^\r\n]*\R){0,3}'
            . '(\d{8,40})(?=\h|$)/mu', substr($text, $start, $end - $start), $matches, PREG_SET_ORDER);
        $rows = [];
        foreach ($matches as [, $rawDate, $amount, $reference]) {
            $date = self::date($rawDate);
            if ($date === null || $date < $from || $date > $to || isset($rows[$reference])) return null;
            $rows[$reference] = [$date, self::cents($amount)];
        }
        return $rows;
    }

    private static function cents(string $amount): int
    {
        return StatementBalanceService::cents(ltrim(str_replace(',', '.', preg_replace('/\h/u', '', $amount)), '+'));
    }

    private static function date(string $value): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!j.n.Y', $value);
        return $date === false || DateTimeImmutable::getLastErrors() !== false ? null : $date->format('Y-m-d');
    }
}
