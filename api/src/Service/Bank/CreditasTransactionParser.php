<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

final class CreditasTransactionParser
{
    /** Připsaný úrok: starší a současný kód typu pohybu. */
    private const INTEREST_CODES = ['9', 'UC2'];

    /**
     * @param list<array<string,mixed>> $transactions
     * @return array{header:array<string,mixed>,transactions:list<array<string,mixed>>}
     */
    public function parse(array $transactions, string $accountNumber, string $statementDate): array
    {
        if ($accountNumber === '' || strlen($accountNumber) > 42 || !$this->isDate($statementDate)) {
            throw new \InvalidArgumentException('Neplatná identita nebo datum výpisu CREDITAS.');
        }
        $parsed = [];
        $creditTotal = 0.0;
        $debitTotal = 0.0;
        foreach ($transactions as $transaction) {
            $parsedTransaction = $this->transaction($transaction);
            $parsed[] = $parsedTransaction;
            if ($parsedTransaction['amount'] >= 0) {
                $creditTotal += $parsedTransaction['amount'];
            } else {
                $debitTotal += abs($parsedTransaction['amount']);
            }
        }
        return [
            'header' => [
                'account_number' => $accountNumber,
                'statement_date' => $statementDate,
                'statement_number' => 'creditas-' . str_replace('-', '', $statementDate),
                'prev_balance' => null,
                'curr_balance' => null,
                'debit_total' => round($debitTotal, 2),
                'credit_total' => round($creditTotal, 2),
            ],
            'transactions' => $parsed,
        ];
    }

    /**
     * @param array<string,mixed> $transaction
     * @return array<string,mixed>
     */
    private function transaction(array $transaction): array
    {
        $id = $transaction['transactionId'] ?? null;
        $type = $transaction['type'] ?? null;
        $amount = $transaction['amount'] ?? null;
        $date = $transaction['effectiveDate'] ?? null;
        if (
            !is_string($id)
            || $id === ''
            || !in_array($type, ['CREDIT', 'DEBIT'], true)
            || !is_array($amount)
            || !isset($amount['value'], $amount['currency'])
            || !is_string($amount['value'])
            || !is_string($amount['currency'])
            || preg_match('/^[A-Z]{3}$/D', $amount['currency']) !== 1
            || !is_string($date)
            || !$this->isDate($date)
        ) {
            throw new \InvalidArgumentException('Neplatná transakce CREDITAS.');
        }
        $value = $this->amount($amount['value']);
        $bankOperation = ($transaction['category'] ?? null) === 'OTHER';
        if ($bankOperation) {
            $date = $this->bookingDate($date, $transaction['cardAuthorizationDate'] ?? null);
        }
        $partner = isset($transaction['partnerAccount']) && is_array($transaction['partnerAccount'])
            ? $transaction['partnerAccount']
            : [];
        return [
            'posted_at' => $date,
            'amount' => round($type === 'DEBIT' ? -$value : $value, 2),
            'currency' => $amount['currency'],
            'variable_symbol' => $this->optional($transaction, 'variableSymbol', 10),
            'constant_symbol' => $this->optional($transaction, 'constantSymbol', 4),
            'specific_symbol' => $this->optional($transaction, 'specificSymbol', 10),
            'counterparty_account' => $this->optional($partner, 'number', 42),
            'counterparty_bank' => $this->optional($partner, 'bankCode', 11),
            'counterparty_name' => $this->optional($partner, 'partnerName', 190),
            'description' => $this->description($transaction)
                ?? ($bankOperation && $type === 'CREDIT' && in_array($transaction['code'] ?? null, self::INTEREST_CODES, true) ? 'Úrok' : null),
            'bank_ref' => strlen($id) <= 40 ? $id : 'creditas:' . substr(hash('sha256', $id), 0, 32),
            ...$this->original($transaction, $amount['currency'], $type === 'DEBIT'),
            'metadata' => $transaction,
        ];
    }

    /**
     * U vlastních operací banky (úroky) je `effectiveDate` datum valuty: úrok za prosinec
     * zaúčtovaný 31. 12. má valutu 1. 1. Den zaúčtování nese druhé datum, někdy s příponou
     * „Z". Dokud ho banka nedoplní, jsou obě data stejná a den opraví až další stažení nebo
     * výpis ({@see BookingDateAligner}).
     */
    private function bookingDate(string $effective, mixed $other): string
    {
        $other = is_string($other) ? rtrim($other, 'Z') : '';
        if (!$this->isDate($other) || $other >= $effective) {
            return $effective;
        }
        $limit = (new \DateTimeImmutable($effective))->modify('-' . BookingDateAligner::MAX_SHIFT_DAYS . ' days')->format('Y-m-d');

        return $other >= $limit ? $other : $effective;
    }

    /**
     * Původní částka nákupu kartou v jiné měně, než je měna pohybu (eurový účet,
     * dolarová služba). Shodnou měnu ani nečitelnou hodnotu neukládá.
     *
     * @param array<string,mixed> $transaction
     * @return array{original_amount?: float, original_currency?: string}
     */
    private function original(array $transaction, string $currency, bool $debit): array
    {
        $original = $transaction['originalAmount'] ?? null;
        if (!is_array($original)
            || !is_string($original['value'] ?? null)
            || !is_string($original['currency'] ?? null)
            || preg_match('/^[A-Z]{3}$/D', $original['currency']) !== 1
            || $original['currency'] === $currency
        ) {
            return [];
        }
        try {
            $value = abs($this->amount($original['value']));
        } catch (\InvalidArgumentException) {
            return [];
        }
        return [
            'original_amount' => round($debit ? -$value : $value, 2),
            'original_currency' => $original['currency'],
        ];
    }

    private function amount(string $raw): float
    {
        if (preg_match('/^-?(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,8}))?$/D', $raw, $match) !== 1) {
            throw new \InvalidArgumentException('Neplatná částka transakce CREDITAS.');
        }
        $fraction = $match[2] ?? '';
        if (strlen(rtrim($fraction, '0')) > 2) {
            throw new \InvalidArgumentException('Částka transakce CREDITAS má nepodporovanou přesnost.');
        }
        $cents = ((int) $match[1] * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
        if ($cents === 0) {
            throw new \InvalidArgumentException('Částka transakce CREDITAS nesmí být nulová.');
        }
        return $cents / 100;
    }

    /** @param array<string,mixed> $data */
    private function optional(array $data, string $key, int $maxLength): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException('Neplatné pole transakce CREDITAS.');
        }
        return $value;
    }

    /** @param array<string,mixed> $transaction */
    private function description(array $transaction): ?string
    {
        foreach (['remittanceInfo', 'payersReference', 'codeI18N', 'userNote'] as $key) {
            $value = $this->optional($transaction, $key, 255);
            if ($value !== null) {
                return $value;
            }
        }
        return null;
    }

    private function isDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
