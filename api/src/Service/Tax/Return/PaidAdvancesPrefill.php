<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Jediný zdroj pravdy pro otázku „je částka zaplacených záloh v přiznání předvyplnění
 * z evidence záloh, nebo ruční údaj?".
 *
 * Párování záloh zapisuje do rozpracovaného přiznání součet jistě spárovaných záloh. Ten
 * ruční údaj není: s každou další zaplacenou zálohou musí růst. Dřív se ale bral jako ruční
 * a zůstal napořád ve výši z doby prvního párování (např. dvě ze čtyř záloh), takže přiznání,
 * odhad daně ve výkazech i predikce peněz počítaly doplatek vyšší o zbylé zálohy.
 *
 * Předvyplnění se pozná:
 *   - značkou `<pole>_auto` s předvyplněnou částkou, dokud pole nikdo neupravil
 *     (ruční úprava značku zneplatní, viz TaxReturnService::sanitizeInputs),
 *   - u přiznání uloženého před značkou: částka rovná součtu prvních N jistě spárovaných
 *     záloh v pořadí úhrady, a jen když evidence mezitím narostla.
 *
 * Volají ji {@see \MyInvoice\Repository\TaxReturnRepository::applyAutoMatchedAdvancesIfEmpty()}
 * (zápis do přiznání) i {@see TaxReturnService::resolvePaidAdvances()} (čtení bez zápisu).
 */
final class PaidAdvancesPrefill
{
    public const FIELDS = ['tax' => 'tax_paid_advances', 'social' => 'social_paid_advances', 'health' => 'health_paid_advances'];

    /**
     * @param array<string,mixed> $inputs ruční vstupy přiznání
     * @param list<float> $earlier součty prvních N jistých záloh druhu (bez celkového)
     */
    public static function isEarlierPrefill(array $inputs, string $field, float $evidence, array $earlier): bool
    {
        $existing = round((float) ($inputs[$field] ?? 0), 2);
        if ($existing <= 0.0) {
            return false;
        }
        if (isset($inputs[$field . '_auto'])) {
            return abs(round((float) $inputs[$field . '_auto'], 2) - $existing) < 0.005;
        }
        return round($evidence, 2) > $existing
            && in_array($existing, array_map(static fn ($v): float => round((float) $v, 2), $earlier), true);
    }

    /**
     * Součty prvních N jistě spárovaných zaplacených záloh podle druhu v pořadí úhrady,
     * bez celkového součtu.
     *
     * @param list<array<string,mixed>> $schedules předpisy roku (TaxAdvanceScheduleRepository::listForYear)
     * @return array<string,list<float>>
     */
    public static function earlierTotals(array $schedules): array
    {
        $paid = array_values(array_filter(
            $schedules,
            static fn (array $s): bool => ($s['status'] ?? '') === 'paid' && ($s['match_confidence'] ?? 'exact') !== 'uncertain',
        ));
        usort($paid, static fn (array $a, array $b): int => [(string) ($a['paid_on'] ?? $a['due_date']), (string) $a['due_date']]
            <=> [(string) ($b['paid_on'] ?? $b['due_date']), (string) $b['due_date']]);
        $out = [];
        $sum = [];
        foreach ($paid as $s) {
            $kind = (string) $s['advance_kind'];
            $sum[$kind] = round(($sum[$kind] ?? 0.0) + (float) $s['paid_amount'], 2);
            $out[$kind][] = $sum[$kind];
        }
        foreach (array_keys($out) as $kind) {
            array_pop($out[$kind]);
        }
        return $out;
    }
}
