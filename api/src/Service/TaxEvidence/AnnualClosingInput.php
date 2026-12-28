<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Tax\Return\StorableAmount;

/** Kontrola uzávěrky daňové evidence před uložením. Prázdná hodnota je nula, u druhu a směru úpravy výchozí volba. */
final class AnnualClosingInput
{
    public const BALANCE_KEYS = ['fixed_assets', 'cash', 'bank', 'inventory', 'receivables', 'other_assets', 'liabilities', 'reserves', 'depreciation'];
    public const KINDS = ['setoff', 'barter', 'in_kind_income', 'debt_forgiveness', 'private_use', 'shortage', 'damage', 'inventory', 'receivable', 'payable', 'section23_other'];
    public const DIRECTIONS = ['increase', 'decrease', 'neutral'];

    private const SHAPE = 'Údaj má nesprávný tvar.';
    private const UNKNOWN = 'Neznámá položka, zkontrolujte její název.';
    private const CHOICE = 'Vyberte hodnotu ze seznamu.';
    private const FLAG = 'Zadejte ano, nebo ne (true, false).';
    private const DATE = 'Zadejte existující datum v uzavíraném roce.';
    private const TEXT = 'Text je delší, než kolik lze uložit. Zkraťte ho.';

    /** @var array<string,string> */
    private array $errors = [];

    private function __construct() {}

    /**
     * @param array<string,mixed> $data
     * @param list<string> $checklistKeys
     */
    public static function assertValid(array $data, int $year, array $checklistKeys): void
    {
        $check = new self();
        foreach ($check->section($data, 'checklist') as $key => $value) {
            if (!in_array($key, $checklistKeys, true)) {
                $check->errors["checklist.{$key}"] = self::UNKNOWN;
            } elseif (!in_array($value, [true, false, 1, 0, '1', '0', '', null], true)) {
                $check->errors["checklist.{$key}"] = self::FLAG;
            }
        }
        foreach (['opening_balances', 'closing_balances'] as $section) {
            foreach ($check->section($data, $section) as $key => $value) {
                $check->set("{$section}.{$key}", in_array($key, self::BALANCE_KEYS, true) ? self::amount($value) : self::UNKNOWN);
            }
        }
        foreach ($check->section($data, 'unsupported_cases') as $i => $text) {
            $check->text("unsupported_cases.{$i}", $text, 500);
        }
        foreach ($check->section($data, 'adjustments') as $i => $item) {
            $check->adjustment("adjustments.{$i}", $item, $year);
        }
        if ($check->errors !== []) {
            throw new InvalidAnnualClosingException($check->errors);
        }
    }

    private function adjustment(string $at, mixed $item, int $year): void
    {
        if (!is_array($item)) {
            $this->errors[$at] = self::SHAPE;
            return;
        }
        $date = $item['adjustment_on'] ?? null;
        if (!is_string($date) || !IsoDate::isValid(trim($date)) || (int) substr(trim($date), 0, 4) !== $year) {
            $this->errors["{$at}.adjustment_on"] = self::DATE;
        }
        foreach (['kind' => self::KINDS, 'direction' => self::DIRECTIONS] as $key => $allowed) {
            if (!StorableAmount::isBlank($item[$key] ?? null) && !in_array($item[$key], $allowed, true)) {
                $this->errors["{$at}.{$key}"] = self::CHOICE;
            }
        }
        $this->set("{$at}.amount", self::amount($item['amount'] ?? null));
        $this->text("{$at}.description", $item['description'] ?? '', 500);
        $this->text("{$at}.evidence_ref", $item['evidence_ref'] ?? '', 190);
    }

    private static function amount(mixed $value): ?string
    {
        return StorableAmount::error($value, tooLarge: StorableAmount::LOSS_TOO_LARGE, max: StorableAmount::MAX_COLUMN);
    }

    private function text(string $path, mixed $value, int $max): void
    {
        $this->set($path, !is_scalar($value ?? '') || mb_strlen(trim((string) $value)) > $max ? self::TEXT : null);
    }

    private function set(string $path, ?string $error): void
    {
        if ($error !== null) {
            $this->errors[$path] = $error;
        }
    }

    /** @param array<string,mixed> $data @return array<int|string,mixed> */
    private function section(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (is_array($value)) {
            return $value;
        }
        $this->errors[$key] = self::SHAPE;
        return [];
    }
}
