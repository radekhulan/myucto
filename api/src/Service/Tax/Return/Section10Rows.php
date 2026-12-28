<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Řádky tabulky § 10 Přílohy č. 2 a výdaje omezené příjmem za druh příjmu (§ 10 odst. 4 ZDP).
 * Jediné místo pro kalkulátor i {@see DpfoXmlBuilder}: ř. 209 musí být součtem kladných rozdílů řádků,
 * proto se položky téhož druhu spojí do jednoho řádku, a to jen když tím základ klesne.
 */
final class Section10Rows
{
    /** Písmeno sbírá různé druhy příjmů, stejný druh dokládá až stejný popis položky. */
    private const COLLECTIVE_KIND = 'F';
    /** Paušální výdaje zemědělské výroby a zahraniční příjmy (§ 25 odst. 1 písm. i) ZDP) se s ostatními nespojují. */
    private const SEPARATE_CODES = ['P', 'Z'];
    private const TEXT_LENGTH = 50;

    /**
     * @param list<array<string,mixed>> $items
     * @return array{rows:list<array<string,mixed>>,income:float,expenses:float,warnings:list<string>}
     */
    public static function build(array $items): array
    {
        $entries = [];
        $groups = [];
        foreach (array_values(array_filter($items, is_array(...))) as $i => $item) {
            $entries[$i] = $item;
            $key = self::groupKey($item);
            $groups[$key ?? 'item:' . $i][] = $i;
        }

        $rows = [];
        $merged = false;
        foreach ($groups as $indexes) {
            $separate = array_map(static fn (int $i): array => self::row($entries[$i], $entries[$i]['income'] ?? 0, $entries[$i]['expenses'] ?? 0), $indexes);
            // Bez výdajů nad příjem by spojení měnilo základ jen zaokrouhlením.
            $joined = array_sum(array_column($separate, 'disallowed_expenses')) > 0.0 ? self::joined(array_map(static fn (int $i): array => $entries[$i], $indexes)) : null;
            if ($joined !== null && self::base([$joined]) < self::base($separate)) {
                $rows[$indexes[0]] = $joined + ['item_numbers' => array_map(static fn (int $i): int => $i + 1, $indexes)];
                $merged = true;
                continue;
            }
            foreach ($indexes as $position => $i) {
                $rows[$i] = $separate[$position];
            }
        }
        ksort($rows);
        if ($merged) {
            foreach ($rows as $i => $row) {
                $rows[$i] += ['item_numbers' => [$i + 1]];
            }
        }
        $rows = array_values($rows);

        return [
            'rows' => $rows,
            'income' => (float) array_sum(array_column($rows, 'income')),
            'expenses' => (float) array_sum(array_column($rows, 'expenses')),
            'warnings' => self::warnings($rows),
        ];
    }

    /** Null = položku nejde doloženě přiřadit k druhu ostatních. */
    private static function groupKey(array $item): ?string
    {
        $kind = Section10Codebook::normalizeKind($item['kind_code'] ?? '');
        if ($kind === '') {
            return null;
        }
        $code = Section10Codebook::normalizeCode($item['code'] ?? '');
        $key = $kind . '|' . (in_array($code, self::SEPARATE_CODES, true) ? $code : '');
        if ($kind !== self::COLLECTIVE_KIND) {
            return $key;
        }
        $text = self::normalized(self::text($item));
        $generic = array_map(self::normalized(...), ['', Section10Codebook::LEGACY_ITEM_TEXT, (string) Section10Codebook::kindLabel($kind), 'Jiné ostatní příjmy', 'Ostatní příjmy', 'Ostatní', 'Jiné']);
        return in_array($text, $generic, true) ? null : $key . '|' . $text;
    }

    /** @return array<string,mixed> */
    private static function row(array $item, mixed $income, mixed $expenses): array
    {
        $income = max(0.0, TaxFormAmount::kc(round((float) $income, 2)));
        $claimed = max(0.0, TaxFormAmount::kc(round((float) $expenses, 2)));
        $allowed = min($income, $claimed);
        return array_merge($item, [
            'income' => $income,
            'expenses' => $allowed,
            'allowed_expenses' => $allowed,
            'disallowed_expenses' => $claimed - $allowed,
        ]);
    }

    /** @param non-empty-list<array<string,mixed>> $items @return array<string,mixed> */
    private static function joined(array $items): array
    {
        $texts = array_values(array_unique(array_filter(array_map(self::text(...), $items), static fn (string $text): bool => $text !== '')));
        $text = implode(', ', $texts);
        if (mb_strlen($text) > self::TEXT_LENGTH) {
            $text = (string) Section10Codebook::kindLabel(Section10Codebook::normalizeKind($items[0]['kind_code'] ?? ''));
        }
        $codes = array_values(array_filter(array_map(static fn (array $item): string => Section10Codebook::normalizeCode($item['code'] ?? ''), $items)));
        $references = array_unique(array_filter(array_map(static fn (array $item): string => trim((string) ($item['evidence_ref'] ?? '')), $items)));
        $sum = static fn (string $part): float => (float) array_sum(array_map(static fn (array $item): float => max(0.0, round((float) ($item[$part] ?? 0), 2)), $items));

        return self::row([
            'kind_code' => $items[0]['kind_code'] ?? '',
            'code' => $codes[0] ?? '',
            'text' => $text,
            'evidence_ref' => implode(', ', $references),
        ], $sum('income'), $sum('expenses'));
    }

    /** @param list<array<string,mixed>> $rows */
    private static function base(array $rows): float
    {
        return (float) array_sum(array_column($rows, 'income')) - (float) array_sum(array_column($rows, 'expenses'));
    }

    /**
     * Ztrátová položka vedle ziskové stejného písmene, kterou aplikace sama spojit nesmí.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<string>
     */
    private static function warnings(array $rows): array
    {
        $loss = [];
        $profit = [];
        foreach ($rows as $row) {
            $kind = Section10Codebook::normalizeKind($row['kind_code'] ?? '');
            if ($kind === '') {
                continue;
            }
            if ($row['disallowed_expenses'] > 0.0) {
                $loss[$kind] = true;
            } elseif ($row['income'] > $row['expenses']) {
                $profit[$kind] = true;
            }
        }
        $warnings = [];
        foreach (array_keys(array_intersect_key($loss, $profit)) as $kind) {
            $warnings[] = 'Ostatní příjmy § 10, druh ' . $kind . ': výdaje jedné položky převyšují její příjem a zisk jiné položky stejného písmene nesnižují. '
                . ($kind === self::COLLECTIVE_KIND
                    ? 'Písmeno F může spojovat různé druhy příjmů. Jde-li o stejný druh, uveďte u obou položek stejný konkrétní popis.'
                    : 'Položky s kódem P (zemědělská výroba s výdaji procentem) nebo Z (zdroj v zahraničí) aplikace s ostatními nespojuje. '
                        . 'Patří-li podle § 10 odst. 4 ZDP k jednomu druhu příjmu, zadejte je jako jednu položku.');
        }
        return $warnings;
    }

    private static function text(array $item): string
    {
        foreach (['text', 'kind', 'label'] as $key) {
            $text = trim((string) ($item[$key] ?? ''));
            if ($text !== '') {
                return $text;
            }
        }
        return '';
    }

    private static function normalized(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
