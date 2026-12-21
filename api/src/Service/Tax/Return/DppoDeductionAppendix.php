<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use DOMDocument;
use DOMElement;
use MyInvoice\Http\IsoDate;

final class DppoDeductionAppendix
{
    private const TABLES = ['rnd_periods' => ['pr1f', 242], 'education_periods' => ['pr1fc', 243]];

    public static function inputs(array $inputs): array
    {
        $result = [];
        foreach (self::TABLES as $field => [, $line]) {
            $rows = self::rows($inputs, $field, 6);
            if (!$rows) continue;
            $out = [];
            foreach ($rows as $item) {
                $start = $item['starts_on'] ?? '';
                $end = $item['ends_on'] ?? '';
                if (!is_string($start) || !is_string($end) || !IsoDate::isValid($start) || !IsoDate::isValid($end) || $start > $end) {
                    self::error("U ř. $line vyplňte platné období vzniku odpočtu.");
                }
                $total = self::amount($item['entitlement'] ?? null);
                $previous = self::amount($item['used_before'] ?? 0);
                $applied = self::amount($item['applied'] ?? 0);
                $balance = $total - $previous - $applied;
                $remaining = self::amount($item['remaining'] ?? $balance);
                if ($total === 0 || $balance < 0 || ($remaining !== 0 && $remaining !== $balance)) {
                    self::error("U ř. $line ověřte nárok, dřívější čerpání, částku za toto období a převáděný zůstatek.");
                }
                $out[] = ['starts_on' => $start, 'ends_on' => $end, 'entitlement' => $total,
                    'used_before' => $previous, 'applied' => $applied, 'remaining' => $remaining];
            }
            usort($out, static fn(array $a, array $b): int => $a['starts_on'] <=> $b['starts_on']);
            foreach ($out as $i => $row) {
                if ($i > 0 && $row['starts_on'] <= $out[$i - 1]['ends_on']) {
                    self::error("Období se na ř. $line překrývají. Nároky za stejné období sečtěte.");
                }
            }
            $result[$field] = $out;
        }
        foreach (['partner_education', 'partner_rnd', 'partner_credits'] as $field) {
            if (isset($inputs[$field]) && $inputs[$field] !== '') $result[$field] = self::amount($inputs[$field]);
        }
        $seen = [];
        foreach (self::rows($inputs, 'rnd_group', 999) as $row) {
            $name = is_string($row['name'] ?? null) ? trim($row['name']) : '';
            $id = $row['identifier'] ?? '';
            $country = is_string($row['country'] ?? null) ? strtoupper(trim($row['country'])) : '';
            if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1F]/u', $name)
                || !is_string($id) || !preg_match('/^[0-9]{0,20}$/D', $id) || !preg_match('/^[A-Z]{2}$/D', $country)) {
                self::error('U ovládající osoby ověřte název, dvoupísmenný kód země a případný číselný identifikátor.');
            }
            $key = $country . ':' . mb_strtolower(preg_replace('/\s+/u', ' ', $name));
            $idKey = $country . ':id:' . $id;
            if (isset($seen[$key]) || ($id !== '' && isset($seen[$idKey]))) self::error('Ovládající osoba je uvedena vícekrát.');
            $seen[$key] = true;
            if ($id !== '') $seen[$idKey] = true;
            $expenses = self::amount($row['expenses'] ?? null);
            if ($expenses > 50_000_000) self::error('Výdaje pro zvýšenou sazbu v odpočtovém celku přesahují 50 milionů Kč.');
            $result['rnd_group'][] = ['name' => $name, 'identifier' => $id, 'country' => $country, 'expenses' => $expenses];
        }
        return $result;
    }

    public static function table(DOMDocument $dom, array $calc, string $code, string $start, string $end): ?DOMElement
    {
        $data = self::inputs($calc['deductions'] ?? []);
        $total = $code === 'dppd10' ? 7 : 5;
        $element = $dom->createElement('VetaJ');
        $lines = array_column($calc['lines'] ?? [], 'value', 'line');
        foreach (self::TABLES as $field => [$prefix, $line]) {
            $rows = $data[$field] ?? [];
            if (!$rows) continue;
            if (count($rows) >= $total || array_sum(array_column($rows, 'applied')) !== (int) ($lines[$line] ?? 0)) {
                self::error("Součet čerpání v tabulce F musí odpovídat vypočtenému ř. $line. Ověřte také počet období ve zvoleném vzoru.");
            }
            foreach ($rows as $i => $row) {
                $current = $row['starts_on'] === $start && $row['ends_on'] === $end;
                if ((!$current && $row['ends_on'] >= $start) || ($current && $row['used_before'] !== 0)) {
                    self::error("Na ř. $line lze uvést jen předchozí období nebo právě vykazované období bez dřívějšího čerpání.");
                }
                $r = $i + 1;
                $element->setAttribute("{$prefix}_sl_1_r{$r}_od", self::date($row['starts_on']));
                $element->setAttribute("{$prefix}_sl_1_r{$r}_do", self::date($row['ends_on']));
                foreach ([2 => 'entitlement', 3 => 'used_before', 4 => 'applied', 5 => 'remaining'] as $column => $key) {
                    $element->setAttribute("{$prefix}_sl_{$column}_r{$r}", (string) $row[$key]);
                }
            }
            foreach ([4 => 'applied', 5 => 'remaining'] as $column => $key) {
                $sum = array_sum(array_column($rows, $key));
                self::amount($sum);
                $element->setAttribute("{$prefix}_sl_{$column}_r{$total}", (string) $sum);
            }
        }
        return $element->hasAttributes() ? $element : null;
    }

    public static function controllers(DOMDocument $dom, array $calc, string $code, string $endsOn, array &$warnings): array
    {
        $rows = $calc['deductions']['rnd_group'] ?? [];
        if (!$rows) return [];
        $countries = [];
        $source = dirname(__DIR__, 4) . '/resources/ciselniky/zeme.txt';
        foreach (file($source, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            [, $from, $to, $country] = explode('|', $line, 5);
            if ($from <= $endsOn && ($to === '' || $to >= $endsOn)) $countries[$country] = true;
        }
        $elements = [];
        foreach ($rows as $row) {
            if (!isset($countries[$row['country']])) self::error('Ověřte kód státu ovládající osoby podle číselníku zemí EPO ke konci období.');
            if ($row['identifier'] === '') $warnings[] = 'U ovládající osoby ' . $row['name'] . ' doplňte identifikační číslo, bylo-li přiděleno.';
            if ($code !== 'dppd10') self::error('Údaje o odpočtovém celku patří do formuláře DPPD10.');
            $element = $dom->createElement('VetaJA');
            $element->setAttribute('ovlos_nazev', $row['name']);
            if ($row['identifier'] !== '') $element->setAttribute('ovlos_ic', $row['identifier']);
            $element->setAttribute('ovlos_stat', $row['country']);
            $element->setAttribute('ovlos_castka', (string) $row['expenses']);
            $elements[] = $element;
        }
        return $elements;
    }

    private static function date(string $iso): string
    {
        return implode('.', array_reverse(explode('-', $iso)));
    }

    private static function rows(array $inputs, string $field, int $max): array
    {
        $rows = $inputs[$field] ?? [];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > $max || array_filter($rows, 'is_array') !== $rows) {
            self::error('Zkontrolujte formát a počet řádků v příloze odpočtů.');
        }
        return $rows;
    }

    private static function amount(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value) && !is_float($value)) || !preg_match('/^\d{1,14}$/D', (string) $value)) {
            self::error('Částky v tabulce odpočtů uvádějte v celých nezáporných korunách.');
        }
        return (int) $value;
    }

    private static function error(string $message): never
    {
        throw new TaxReturnException('dppo_deduction_appendix_invalid', $message, 422);
    }
}
