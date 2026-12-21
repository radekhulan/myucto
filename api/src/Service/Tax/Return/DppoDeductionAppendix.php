<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use DOMDocument;
use DOMElement;
use MyInvoice\Http\IsoDate;

final class DppoDeductionAppendix
{
    private const TABLES = ['rnd_periods' => ['pr1f', 242], 'education_periods' => ['pr1fc', 243]];
    private const RND_LIMIT = 50_000_000;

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
            if ($expenses > self::RND_LIMIT) self::error('Výdaje pro zvýšenou sazbu v odpočtovém celku přesahují 50 milionů Kč.');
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
            if (count($rows) >= $total) {
                self::error(sprintf('Tabulka F pro ř. %d má ve formuláři %s místo nejvýše pro %d období, vyplněno je %d. Odeberte období se zaniklým nebo vyčerpaným nárokem.',
                    $line, strtoupper($code), $total - 1, count($rows)));
            }
            $applied = array_sum(array_column($rows, 'applied'));
            if ($applied !== (int) ($lines[$line] ?? 0)) {
                self::error(sprintf('Součet čerpání v tabulce F (%s Kč) se liší od vypočteného ř. %d (%s Kč). Upravte sloupec Uplatněno nyní.',
                    self::kc($applied), $line, self::kc((int) ($lines[$line] ?? 0))));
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

    /**
     * Nároky po lhůtě § 34 odst. 4 ZDP: 5 následujících období, u nároků z období započatých
     * před rokem 2026 jen 3 (čl. VII bod 7 zákona č. 360/2025 Sb.). Počítají se období firmy.
     *
     * @param array<string,mixed> $deductions
     * @param list<array{starts_on:string,ends_on:string}> $periods známá období firmy
     * @return list<string>
     */
    public static function expired(array $deductions, string $start, array $periods): array
    {
        foreach (self::TABLES as $field => $_) {
            $periods = [...$periods, ...($deductions[$field] ?? [])];
        }
        $issues = [];
        foreach (self::TABLES as $field => [, $line]) {
            foreach ($deductions[$field] ?? [] as $row) {
                if ($row['ends_on'] >= $start) continue;
                $limit = $row['starts_on'] < '2026-01-01' ? 3 : 5;
                $elapsed = self::periodsBetween($row['ends_on'], $start, $periods) + 1;
                $claim = sprintf('Ř. %d, nárok za období %s až %s: lhůta je %d období po jeho vzniku a toto je %d. období.',
                    $line, self::date($row['starts_on']), self::date($row['ends_on']), $limit, $elapsed);
                if ($elapsed > $limit && $row['applied'] > 0) {
                    $issues[] = $claim . ' Částku Uplatněno nyní vynulujte a zaškrtněte Nárok na zbytek zanikl, nebo období odeberte.';
                } elseif ($elapsed >= $limit && $row['remaining'] > 0) {
                    $issues[] = $claim . ' Zbytek už nejde převést do dalšího období, zaškrtněte Nárok na zbytek zanikl.';
                }
            }
        }
        return $issues;
    }

    /** Počet období mezi vznikem nároku a vykazovaným obdobím; neznámý úsek se počítá po celých rocích, aby lhůta nevyšla kratší. */
    private static function periodsBetween(string $originEnd, string $start, array $periods): int
    {
        usort($periods, static fn(array $a, array $b): int => $a['starts_on'] <=> $b['starts_on']);
        $gap = static function (\DateTimeImmutable $from, \DateTimeImmutable $to): int {
            $diff = $from->diff($to);
            return $diff->y > 0 ? $diff->y : (int) ($diff->m > 0);
        };
        $current = new \DateTimeImmutable($start);
        $cursor = (new \DateTimeImmutable($originEnd))->modify('+1 day');
        $count = 0;
        foreach ($periods as $period) {
            $from = new \DateTimeImmutable($period['starts_on']);
            if ($from < $cursor || $from >= $current) continue;
            $count += $gap($cursor, $from) + 1;
            $cursor = (new \DateTimeImmutable($period['ends_on']))->modify('+1 day');
        }
        return $count + ($cursor < $current ? $gap($cursor, $current) : 0);
    }

    public static function controllers(DOMDocument $dom, array $calc, string $code, string $endsOn, array &$warnings): array
    {
        $rows = $calc['deductions']['rnd_group'] ?? [];
        if (!$rows) return [];
        $elements = [];
        // Celek má právě jednu ovládající osobu (§ 34aa odst. 1), víc řádků tedy znamená víc celků, každý s vlastním limitem.
        if (array_sum(array_column($rows, 'expenses')) > self::RND_LIMIT) {
            $warnings[] = 'Výdaje za všechny odpočtové celky přesahují 50 milionů Kč. Víc celků uvádí jen společně ovládaný poplatník '
                . '(§ 34a odst. 4 ZDP). Osoby ze stejného celku nahraďte jednou nejvýše postavenou ovládající osobou.';
        }
        foreach ($rows as $row) {
            if (!EpoCountryCodebook::isValid($row['country'], $endsOn)) self::error('Ověřte kód státu ovládající osoby podle číselníku zemí EPO ke konci období.');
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

    private static function kc(int $amount): string
    {
        return number_format($amount, 0, ',', ' ');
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
