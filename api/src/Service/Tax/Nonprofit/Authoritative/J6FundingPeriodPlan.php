<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Rozřazení fondů a vazeb financování mezi konceptem a záznamy uloženými k období (#402 bod 8). Nečte ani nezapisuje:
 * náhled i zápis jdou týmž rozřazením, zápis provede jen zásah, který třídě patří ({@see EFFECTS}).
 *
 * Fond platí jen celý, se všemi členy. Člen smí být nejvýš v jednom fondu téhož druhu, proto se střety posuzují proti stavu
 * po celé akci, ne po jednotlivých fondech: výsledek nezávisí na pořadí klíčů.
 *
 * @phpstan-type Mine array{record_hash:string, origin:?int, members?:list<string>, fact_hash?:?string, error?:?array}
 * @phpstan-type Saved array{id:int, state:string, record_hash:string, fact_hash:string, members?:list<string>, fits?:bool}
 */
final class J6FundingPeriodPlan
{
    /** Co zápis udělá se záznamem dané třídy; `choice` = jen po výslovné volbě (přepsat uložené). */
    public const array EFFECTS = [
        'save' => ['new' => 'write', 'overwrite' => 'choice', 'new_with_overwrite' => 'choice', 'link' => 'link',
            'same' => null, 'stale' => null, 'refused' => null, 'conflict' => null, 'absent' => null],
        'apply' => ['write' => 'write', 'update' => 'write', 'replace' => 'write', 'link' => 'link',
            'removed' => 'delete', 'confirm_removed' => 'delete', 'conflict_removed' => 'delete',
            'confirm' => null, 'conflict' => null, 'cancelled' => null, 'kept' => null, 'manual' => null, 'resave' => null, 'same' => null],
    ];

    /** Otisk fondu uloženého k období: na rozdíl od otisku v konceptu nese i členy. @param list<string> $members */
    public static function poolHash(string $key, array $payload, array $members): string
    {
        sort($members, SORT_STRING);
        return NonprofitTaxRules::hash(['domain' => 'J6PERIOD.pool', 'key' => $key, 'payload' => $payload, 'members' => $members]);
    }

    /**
     * Otisk opor, na kterých záznam stojí. Id verze do něj nevstupuje: zrušení a stejné nové uložení opory nemění.
     *
     * @param list<list<?string>> $supports [řádek, record_hash, fact_hash] nebo jiný řádek otisků
     */
    public static function supportHash(array $supports): string
    {
        usort($supports, static fn (array $a, array $b): int => NonprofitTaxRules::canonicalJson($a) <=> NonprofitTaxRules::canonicalJson($b));
        return NonprofitTaxRules::hash(['domain' => 'J6PERIOD.supports', 'supports' => $supports]);
    }

    /**
     * Uložení k období. Třída nezávisí na volbě přepsat: co bez ní nejde, má vlastní třídu.
     *
     * @param array<string,Mine> $mine záznamy konceptu; `error` = nejde uložit (nevyřízený člen, neplatné složení)
     * @param array<string,Saved> $saved nejvyšší verze uložených
     * @return array<string,array{class:string, conflicts?:list<string>}>
     */
    public static function save(array $mine, array $saved): array
    {
        $out = [];
        foreach ($mine as $key => $own) {
            $theirs = $saved[$key] ?? null;
            $active = $theirs !== null && $theirs['state'] === 'active';
            $out[$key] = ['class' => match (true) {
                $own['origin'] !== null && $own['origin'] !== ($theirs['id'] ?? null), $own['origin'] !== null && !$active => 'stale',
                ($own['error'] ?? null) !== null => 'refused',
                !$active => 'new',
                hash_equals($theirs['record_hash'], $own['record_hash']) && hash_equals($theirs['fact_hash'], (string) ($own['fact_hash'] ?? ''))
                    => $own['origin'] === null ? 'link' : 'same',
                default => 'overwrite',
            }];
        }
        foreach ($saved as $key => $theirs) if (!isset($mine[$key]) && $theirs['state'] === 'active') $out[$key] = ['class' => 'absent'];
        $written = static fn (array $classes): array => array_keys(array_filter($out, static fn (array $item): bool => in_array($item['class'], $classes, true)));
        $refused = self::saveConflicts($written(['new', 'overwrite']), $mine, $saved);
        // Bez přepsání zůstanou odlišné uložené fondy, jak jsou, a mohou držet člena fondu, který by se jinak uložil.
        $waiting = self::saveConflicts($written(['new']), $mine, $saved);
        foreach ($out as $key => &$item) {
            if (isset($refused[$key])) $item = ['class' => 'conflict', 'conflicts' => $refused[$key]];
            elseif ($item['class'] === 'new' && isset($waiting[$key])) $item = ['class' => 'new_with_overwrite', 'conflicts' => $waiting[$key]];
        }
        unset($item);
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Použití uložených v konceptu.
     *
     * @param array<string,Mine> $mine
     * @param array<string,Saved> $saved nejvyšší verze uložených; `fits` = opory sedí
     * @param bool $replace nahradit odlišné ruční záznamy uloženými
     * @return array<string,array{class:string, conflicts?:list<string>}>
     */
    public static function apply(array $mine, array $saved, bool $replace): array
    {
        $out = [];
        foreach ($mine + $saved as $key => $_) {
            $own = $mine[$key] ?? null;
            $theirs = $saved[$key] ?? null;
            $active = $theirs !== null && $theirs['state'] === 'active';
            $fits = $active && ($theirs['fits'] ?? false);
            $out[$key] = ['class' => match (true) {
                $own === null => match (true) { !$active => 'cancelled', $fits => 'write', default => 'confirm' },
                $own['origin'] !== null => match (true) { !$active => 'removed', !$fits => 'confirm_removed', $own['origin'] === $theirs['id'] => 'same', default => 'update' },
                $theirs === null => 'manual',
                !$active => 'kept',
                hash_equals($theirs['record_hash'], $own['record_hash']) => $fits ? 'link' : 'resave',
                default => $fits && $replace ? 'replace' : 'manual',
            }];
        }
        // Člen ve dvou platných uložených fondech (přerušené uložení): nejde říct, který platí, nezapíše se žádný.
        $savedPools = self::holders(array_filter($saved, static fn (array $record): bool => $record['state'] === 'active'));
        do {
            $again = false;
            $staying = self::holders(array_intersect_key($mine, array_filter($out,
                static fn (array $item): bool => self::EFFECTS['apply'][$item['class']] === null || self::EFFECTS['apply'][$item['class']] === 'link')));
            foreach ($out as $key => $item) {
                if (self::EFFECTS['apply'][$item['class']] !== 'write') continue;
                $conflicts = self::others($key, $saved[$key]['members'] ?? [], $staying) + self::others($key, $saved[$key]['members'] ?? [], $savedPools);
                if ($conflicts === []) continue;
                // Starší převzatá verze zůstat nesmí: uložení by ji odmítlo jako zastaralou. Ruční fond zůstává, a proto může zastavit další.
                $out[$key] = ['class' => $item['class'] === 'update' ? 'conflict_removed' : 'conflict', 'conflicts' => self::names($conflicts)];
                $again = true;
            }
        } while ($again);
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Zapisované fondy, jejichž člen by po akci byl i v jiném uloženém fondu. Odmítnutý fond nechá u období svou uloženou
     * podobu, a ta může zastavit další; proto se počítá, dokud střety přibývají.
     *
     * @param list<string> $writes
     * @return array<string,list<string>> klíč => fondy, se kterými je ve střetu
     */
    private static function saveConflicts(array $writes, array $mine, array $saved): array
    {
        $refused = [];
        do {
            $again = false;
            $target = array_filter($saved, static fn (array $record): bool => $record['state'] === 'active');
            foreach ($writes as $key) if (!isset($refused[$key])) $target[$key] = $mine[$key];
            $holders = self::holders($target);
            // Dva fondy konceptu s týmž členem: střet mají oba, ne jen ten pozdější.
            foreach ($writes as $key) {
                if (isset($refused[$key])) continue;
                $conflicts = self::others($key, $mine[$key]['members'] ?? [], $holders);
                if ($conflicts === []) continue;
                $refused[$key] = self::names($conflicts);
                $again = true;
            }
        } while ($again);
        return $refused;
    }

    /** Fondy podle druhu a člena. Vazby členy nemají. @return array<string,array<string,true>> `druh|člen` => klíče fondů */
    private static function holders(array $records): array
    {
        $out = [];
        foreach ($records as $key => $record) foreach ($record['members'] ?? [] as $member) $out[self::member((string) $key, $member)][$key] = true;
        return $out;
    }

    /** @return array<string,true> jiné fondy než $key, které drží některého z členů */
    private static function others(string $key, array $members, array $holders): array
    {
        $out = [];
        foreach ($members as $member) $out += $holders[self::member($key, $member)] ?? [];
        unset($out[$key]);
        return $out;
    }

    /** @param array<string,true> $pools @return list<string> */
    private static function names(array $pools): array
    {
        ksort($pools, SORT_STRING);
        return array_map('strval', array_keys($pools));
    }

    private static function member(string $key, string $member): string
    {
        return strstr($key, '|', true) . '|' . $member;
    }
}
