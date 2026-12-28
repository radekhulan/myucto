<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

use MyInvoice\Http\IsoDate;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Tax\Return\StorableAmount;

/**
 * Kontrola hodnot daňového profilu před uložením. Prázdná hodnota je nula (u data nic). Hodnota shodná s uloženou
 * prochází vždy, starší údaj tak nebrání uložení jiných polí.
 */
final class TaxProfileInput
{
    private const MONTHS = 'Počet měsíců zadejte jako celé číslo od 0 do 12.';
    private const DATE = 'Zadejte existující datum ve tvaru RRRR-MM-DD.';
    private const TEXT = 'Text je delší, než kolik lze uložit. Zkraťte ho.';
    private const CHOICE = 'Vyberte hodnotu ze seznamu.';
    private const SHAPE = 'Údaj má nesprávný tvar.';
    private const MONTH = 'Měsíc zadejte jako číslo od 1 do 12.';
    private const MONTH_TWICE = 'Měsíc je zadaný dvakrát, ponechte ho jen jednou.';
    private const FLAG = 'Zadejte ano, nebo ne (true, false).';
    private const SPOUSE_MONTHS = 'Zadejte aspoň jeden měsíc, nebo manželku či manžela odeberte.';
    private const BIRTH_NUMBER = 'Rodné číslo zadejte jako 9 nebo 10 číslic, případně s lomítkem.';
    public const IDENTITY = 'Zadejte rodné číslo, nebo datum narození.';

    private const RATES = ['30', '40', '60', '80'];
    private const BANDS = ['none', 'band1', 'band2', 'band3'];
    private const MODES = ['pausal', 'actual'];
    private const STATUSES = ['inactive', 'main', 'secondary'];

    /** Sloupce DECIMAL(12,2). */
    private const MAX_SHORT = 9_999_999_999.99;

    private const AMOUNTS = [
        'actual_expenses' => StorableAmount::MAX_COLUMN, 'mortgage_interest' => self::MAX_SHORT,
        'pension_contrib' => self::MAX_SHORT, 'life_insurance' => self::MAX_SHORT, 'donations' => self::MAX_SHORT,
        'dip_contrib' => StorableAmount::MAX_COLUMN, 'long_term_care' => StorableAmount::MAX_COLUMN,
    ];
    private const MONTH_COUNTS = ['mortgage_months', 'disability_12_months', 'disability_3_months', 'ztpp_months', 'eet_surcharge_months', 'student_months'];

    /** Přepínače ano/ne na všech úrovních profilu. */
    private const FLAGS = [
        'use_actual_expenses', 'is_secondary', 'spouse_credit', 'mortgage_pre_2021', 'sales_evidence_credit', 'sickness_insured',
        'shared_household_proved', 'other_parent_not_claimed_proved', 'child_under_three_proved', 'income_proved',
        'birth_number_clear', 'claimed', 'ztpp', 'social_participates', 'health_minimum_applies', 'state_insured', 'employed', 'new_osvc',
    ];

    /** @var array<string,string> */
    private array $errors = [];

    private function __construct() {}

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed>|null $stored uložený profil
     * @return array<string,mixed> vstup s přepínači převedenými na true/false
     */
    public static function validated(array $data, ?array $stored): array
    {
        $check = new self();
        $data = $check->flags('', $data);
        $check->profile($data, $stored ?? []);
        if ($check->errors !== []) {
            throw new InvalidTaxProfileException($check->errors);
        }
        return $data;
    }

    /**
     * Text „false" je ne: PHP by ho jinak bralo jako vyplněnou hodnotu, tedy ano.
     *
     * @param array<string|int,mixed> $data
     * @return array<string|int,mixed>
     */
    private function flags(string $at, array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::FLAGS, true)) {
                $flag = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                if (!is_bool($flag)) {
                    $this->errors[$at . $key] = self::FLAG;
                    $flag = false;
                }
                $data[$key] = $flag;
            } elseif (is_array($value)) {
                $data[$key] = $this->flags($at . $key . '.', $value);
            }
        }
        return $data;
    }

    /** @param array<string,mixed> $data @param array<string,mixed> $stored */
    private function profile(array $data, array $stored): void
    {
        foreach (self::AMOUNTS as $key => $max) {
            $this->amount('', $data, $stored, $key, $max);
        }
        foreach (self::MONTH_COUNTS as $key) {
            $this->integer('', $data, $stored, $key, 0, 12, self::MONTHS);
        }
        $this->integer('', $data, $stored, 'children_count', 0, 255, 'Počet dětí zadejte jako celé číslo od 0 do 255.');
        $this->integer('', $data, $stored, 'sickness_monthly_base', 0, 4_294_967_295, 'Částku zadejte v celých korunách od 0 do 4 294 967 295.');

        $this->choice('', $data, 'activity_rate', self::RATES);
        $this->choice('', $data, 'flat_tax_band', self::BANDS);
        foreach (['activities', 'children', 'osvc_months'] as $list) {
            $this->shape($data, $list);
        }

        foreach ($this->rows($data, 'activities') as $i => $row) {
            $old = $this->storedRow($stored, 'activities', $row);
            $at = "activities.{$i}.";
            $this->amount($at, $row, $old, 'income', StorableAmount::MAX_COLUMN);
            $this->amount($at, $row, $old, 'expenses', StorableAmount::MAX_COLUMN);
            $this->integer($at, $row, $old, 'active_months', 0, 12, self::MONTHS);
            $this->choice($at, $row, 'expense_mode', self::MODES);
            $this->choice($at, $row, 'expense_rate', self::RATES);
            $this->text($at, $row, 'name', 190);
            $this->text($at, ['nace_code' => preg_replace('/\D/', '', is_scalar($row['nace_code'] ?? '') ? (string) ($row['nace_code'] ?? '') : '')], 'nace_code', 6);
            $this->text($at, $row, 'allocation_note', 500);
        }
        foreach ($this->rows($data, 'children') as $i => $row) {
            $at = "children.{$i}.";
            $this->person($at, $row);
            $this->amount($at, $row, $this->storedRow($stored, 'children', $row), 'preschool_expenses', self::MAX_SHORT);
            $claimed = [];
            foreach ($this->rows($row, 'months') as $j => $month) {
                if (empty($month['claimed'])) {
                    continue;
                }
                $this->month("{$at}months.{$j}.", $month, $claimed);
                $this->integer("{$at}months.{$j}.", $month, [], 'order', 1, 3, 'Pořadí dítěte zadejte jako číslo od 1 do 3.');
            }
        }
        if (is_array($data['spouse_claim'] ?? null)) {
            $spouse = $data['spouse_claim'];
            $old = is_array($stored['spouse_claim'] ?? null) ? $stored['spouse_claim'] : [];
            $this->person('spouse_claim.', $spouse);
            $this->integer('spouse_claim.', $spouse, $old, 'eligible_months', 0, 12, self::MONTHS);
            if (!isset($this->errors['spouse_claim.eligible_months']) && (float) ($spouse['eligible_months'] ?? 0) < 1) {
                $this->errors['spouse_claim.eligible_months'] = self::SPOUSE_MONTHS;
            }
            $this->amount('spouse_claim.', $spouse, $old, 'own_income', StorableAmount::MAX_COLUMN);
        } elseif (isset($data['spouse_claim'])) {
            $this->errors['spouse_claim'] = self::SHAPE;
        }
        $seen = [];
        $storedMonths = array_column($this->rows($stored, 'osvc_months'), null, 'month');
        foreach ($this->rows($data, 'osvc_months') as $i => $row) {
            $at = "osvc_months.{$i}.";
            $this->month($at, $row, $seen);
            $this->choice($at, $row, 'activity_status', self::STATUSES);
            $month = $row['month'] ?? null;
            $this->amount($at, $row, is_int($month) ? ($storedMonths[$month] ?? []) : [], 'assessment_base', StorableAmount::MAX_COLUMN);
            $this->text($at, $row, 'note', 500);
        }
    }

    /** @param array<string,mixed> $row */
    private function person(string $at, array $row): void
    {
        $this->text($at, $row, 'first_name', 36);
        $this->text($at, $row, 'last_name', 36);
        $this->text($at, $row, 'evidence_ref', 190);
        $number = $row['birth_number'] ?? null;
        if (!StorableAmount::isBlank($number) && !(is_scalar($number) && (str_contains((string) $number, TaxProfileRepository::MASK_CHAR)
            || preg_match('/^\d{9,10}$/D', preg_replace('~[\s/]~u', '', (string) $number) ?? '') === 1))) {
            $this->errors[$at . 'birth_number'] = self::BIRTH_NUMBER;
        }
        $date = $row['birth_date'] ?? null;
        if (!IsoDate::isBlank($date) && !(is_string($date) && IsoDate::isValid(trim($date)))) {
            $this->errors[$at . 'birth_date'] = self::DATE;
        }
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $stored */
    private function amount(string $at, array $row, array $stored, string $key, float $max): void
    {
        $error = StorableAmount::error($row[$key] ?? null, max: $max, tooLarge: $max === self::MAX_SHORT
            ? 'Částka je příliš vysoká, nejvyšší možná je 9 999 999 999,99 Kč.' : StorableAmount::LOSS_TOO_LARGE);
        if ($error !== null && !self::unchanged($row, $stored, $key)) {
            $this->errors[$at . $key] = $error;
        }
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $stored */
    private function integer(string $at, array $row, array $stored, string $key, int $min, int $max, string $message): void
    {
        $value = $row[$key] ?? null;
        if (StorableAmount::isBlank($value) || self::unchanged($row, $stored, $key)) {
            return;
        }
        $number = is_numeric($value) ? (float) $value : NAN;
        if ($number !== floor($number) || $number < $min || $number > $max) {
            $this->errors[$at . $key] = $message;
        }
    }

    /** @param array<string,mixed> $row @param array<int,true> $seen už zadané měsíce téhož seznamu */
    private function month(string $at, array $row, array &$seen): void
    {
        $this->integer($at, $row, [], 'month', 1, 12, self::MONTH);
        if (StorableAmount::isBlank($row['month'] ?? null)) {
            $this->errors[$at . 'month'] = self::MONTH;
        }
        if (isset($this->errors[$at . 'month'])) {
            return;
        }
        $month = (int) $row['month'];
        if (isset($seen[$month])) {
            $this->errors[$at . 'month'] = self::MONTH_TWICE;
        }
        $seen[$month] = true;
    }

    /** @param array<string,mixed> $row @param list<string> $allowed */
    private function choice(string $at, array $row, string $key, array $allowed): void
    {
        $value = $row[$key] ?? null;
        if (!StorableAmount::isBlank($value) && !(is_scalar($value) && in_array((string) $value, $allowed, true))) {
            $this->errors[$at . $key] = self::CHOICE;
        }
    }

    /** @param array<string,mixed> $data */
    private function shape(array $data, string $list): void
    {
        if (isset($data[$list]) && !is_array($data[$list])) {
            $this->errors[$list] = self::SHAPE;
        }
        foreach (is_array($data[$list] ?? null) ? array_values($data[$list]) : [] as $i => $row) {
            if (!is_array($row)) {
                $this->errors["{$list}.{$i}"] = self::SHAPE;
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function text(string $at, array $row, string $key, int $max): void
    {
        $value = $row[$key] ?? '';
        if (!is_scalar($value) || mb_strlen(trim((string) $value)) > $max) {
            $this->errors[$at . $key] = self::TEXT;
        }
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $stored */
    private static function unchanged(array $row, array $stored, string $key): bool
    {
        return isset($stored[$key]) && is_numeric($stored[$key]) && is_numeric($row[$key] ?? null)
            && round((float) $stored[$key], 2) === round((float) $row[$key], 2);
    }

    /** @param array<string,mixed> $data @return array<int,array<string,mixed>> */
    private function rows(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? array_filter(array_values($data[$key]), 'is_array') : [];
    }

    /** @param array<string,mixed> $stored @param array<string,mixed> $row @return array<string,mixed> */
    private function storedRow(array $stored, string $list, array $row): array
    {
        $id = $row['id'] ?? null;
        foreach (is_numeric($id) ? $this->rows($stored, $list) : [] as $old) {
            if ((int) $old['id'] === (int) $id) {
                return $old;
            }
        }
        return [];
    }
}
