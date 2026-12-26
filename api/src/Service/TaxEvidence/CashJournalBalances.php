<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

final class CashJournalBalances
{
    private array $opening = [];
    private array $accounts = [];
    private array $cutoffs = [];
    private array $pending = [];
    private int $next = 0;
    private array $changes = [];
    private array $adjustments = [];

    public function __construct(
        string $from,
        array $states,
        private readonly array $statementKeys,
        private readonly bool $preview = false,
    ) {
        $latest = [];
        foreach ($states as $state) {
            if ($state['effective_on'] > $from) {
                $this->pending[] = $state;
            } elseif (!$preview || $state['effective_on'] < $from) {
                $latest[$state['account_key']] = $state;
            }
        }
        foreach ($latest as $key => $state) {
            $instrument = $state['instrument'];
            $this->accounts[$key] = (float) $state['amount_czk'];
            $this->opening[$instrument] = round(($this->opening[$instrument] ?? 0.0) + $this->accounts[$key], 2);
            if ($instrument === 'cash') {
                $this->cutoffs['cash'][$state['effective_on']][] = (int) substr($key, 5);
            }
        }
        foreach ($statementKeys as $id => $key) {
            if (isset($latest[$key])) {
                $this->cutoffs['bank'][$latest[$key]['effective_on']][] = (int) $id;
            }
        }
    }

    public function cutoffs(string $instrument): array
    {
        return $this->cutoffs[$instrument] ?? [];
    }

    public function needsAccountHistory(): bool
    {
        return $this->preview || $this->pending !== [];
    }

    public function addHistory(string $instrument, int $ref, float $balance): void
    {
        $this->opening[$instrument] = round(($this->opening[$instrument] ?? 0.0) + $balance, 2);
        if ($this->needsAccountHistory()) {
            $this->addToAccount($instrument, $ref, $balance);
        }
    }

    private function addToAccount(string $instrument, int $ref, float $amount): void
    {
        $key = match ($instrument) {
            'bank' => $this->statementKeys[$ref] ?? null,
            'cash' => 'cash:' . $ref,
            default => null,
        };
        if ($key !== null) {
            $this->accounts[$key] = round(($this->accounts[$key] ?? 0.0) + $amount, 2);
        }
    }

    public function opening(): array
    {
        return $this->opening;
    }

    public function accounts(): array
    {
        return $this->accounts;
    }

    public function movement(array $row, float $signed): void
    {
        if (!isset($this->pending[$this->next])) return;
        $this->advanceTo($row['movement_date']);
        $this->addToAccount($row['instrument'], (int) $row['balance_ref'], $signed);
    }

    public function advanceTo(string $date): void
    {
        while (isset($this->pending[$this->next]) && $this->pending[$this->next]['effective_on'] <= $date) {
            $state = $this->pending[$this->next++];
            $key = $state['account_key'];
            $instrument = $state['instrument'];
            $previous = $this->accounts[$key] ?? 0.0;
            $state['amount_czk'] = (float) $state['amount_czk'];
            $difference = round($state['amount_czk'] - $previous, 2);
            $this->accounts[$key] = $state['amount_czk'];
            $this->adjustments[$instrument] = round(($this->adjustments[$instrument] ?? 0.0) + $difference, 2);
            $this->changes[] = $state + ['previous_czk' => $previous, 'difference_czk' => $difference];
        }
    }

    public function changes(): array
    {
        return $this->changes;
    }

    public function adjustments(): array
    {
        return $this->adjustments;
    }

    public function adjustment(): float
    {
        return round(array_sum($this->adjustments), 2);
    }
}
