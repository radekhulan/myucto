<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Věcný otisk řádku podkladů J6 pro obnovu konceptu (#451): rozhoduje, zda rozhodnutí řádku
 * platí i pro aktuální podklady. Otisk se počítá z výčtu věcných polí řádku snímku
 * (NonprofitTaxSnapshotBatchReader::page), ne z celého řádku: popisné údaje (kód a název hodnoty
 * dimenze) ani identita řádku (id, pořadí v zápisu, zápis) věcnou změnou nejsou. Přejmenování
 * dimenze proto rozhodnutí nezahodí, změna částky, účtu, data, dimenze nebo původu ano.
 *
 * Odkazy řádku na sebe (`*line_id` rovné vlastnímu id) se normalizují na „self“, odkazy na jiný
 * řádek zůstávají věcné. Nové pole řádku snímku se do otisku dostane jen doplněním výčtu; že výčet pokrývá
 * všechna pole řádků skutečného snímku (i řádků fondu), hlídá J6FundGiftReceiptTest::testEverySnapshotRowFieldIsClassifiedForRestore.
 */
final class J6SourceFactProjection
{
    /**
     * Pole řádku snímku, která do otisku vstupují (kromě axes a provenance, ty mají vlastní projekci).
     * Nové pole, které starší snímky nemají, změní otisk všech řádků rozpracovaných konceptů (null proti
     * hodnotě) a jejich rozhodnutí by skončila v návrzích; takové pole doplňte tak, aby chybějící hodnota
     * a výchozí hodnota daly stejnou projekci, nebo zvyšte doménu otisku vědomě. Totéž platí pro rozhodnutí uložená k období
     * (nonprofit_tax_period_records.fact_hash): změna otisku je všechna pošle k potvrzení.
     */
    public const array FACT_FIELDS = ['account_id', 'account_code', 'date', 'kind', 'amount_cents', 'activity',
        'activity_kind_id', 'tax_regime', 'mandatory_non_deductible', 'neutral', 'origin', 'source_type',
        'source_id', 'allocation', 'module_facts', 'fund_release'];

    /** Identita a pořadí řádku; do otisku nevstupují. */
    public const array IDENTITY_FIELDS = ['id', 'line_id', 'entry_id', 'line_no'];

    /** Části přiřazení dimenze, které jsou věcné (kód a název hodnoty jsou popisné). */
    private const array AXIS_FIELDS = ['type_id', 'value_id', 'semantic_key', 'assignment_origin', 'assignment_origin_ref'];

    public static function of(array $row): array
    {
        $self = (int) ($row['line_id'] ?? 0);
        $out = [];
        foreach (self::FACT_FIELDS as $field) $out[$field] = $row[$field] ?? null;
        $out['axes'] = self::axes($row['axes'] ?? []);
        $out['provenance'] = self::provenance($row['provenance'] ?? [], $row['allocation'] ?? null);
        return self::normalizeSelf($out, $self);
    }

    public static function hash(array $row): string
    {
        return NonprofitTaxRules::hash(['domain' => 'J6RESTORE.fact.v1', 'fact' => self::of($row)]);
    }

    private static function axes(mixed $axes): array
    {
        if (!is_array($axes)) return [];
        $out = [];
        foreach ($axes as $axis => $value) {
            if (!is_array($value)) continue;
            $out[(string) $axis] = array_intersect_key($value, array_flip(self::AXIS_FIELDS));
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Původ členění: u společné alokace je provenance celá projekce (už je v poli allocation),
     * jinak přiřazení dimenzí a rozpady (typ, hodnota, podíl).
     */
    private static function provenance(mixed $provenance, mixed $allocation): array
    {
        if (!is_array($provenance) || $allocation !== null) return [];
        $splits = [];
        foreach ((array) ($provenance['splits'] ?? []) as $split) {
            if (!is_array($split)) continue;
            $splits[] = [(int) ($split['dimension_type_id'] ?? 0), (int) ($split['dimension_value_id'] ?? 0), (string) ($split['share'] ?? '')];
        }
        sort($splits);
        return ['axes' => self::axes($provenance['axes'] ?? []), 'splits' => $splits];
    }

    private static function normalizeSelf(array $value, int $self): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) $value[$key] = self::normalizeSelf($item, $self);
            elseif ($self > 0 && is_string($key) && str_ends_with($key, 'line_id') && (int) $item === $self && (is_int($item) || ctype_digit((string) $item))) {
                $value[$key] = 'self';
            }
        }
        return $value;
    }
}
