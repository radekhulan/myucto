<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PHPUnit\Framework\TestCase;

/**
 * Náhled a zápis rozhodnutí uložených k období vycházejí z téhož plánu. Test projde všechny kombinace stavu konceptu, uloženého záznamu, řádku
 * a doložení činnosti a padne, když by zápis udělal něco, co třída vypsaná v náhledu neříká.
 */
final class J6PeriodRecordPlanTest extends TestCase
{
    /** Co o třídě říká text v náhledu. Schválně opsané: změna zásahu ve službě si vynutí i kontrolu textu. */
    private const array ROW_SAYS = [
        'save' => ['new' => 'write', 'overwrite' => 'write', 'new_with_activity' => 'write', 'link' => 'link'],
        'apply' => ['write' => 'write', 'update' => 'write', 'replace' => 'write', 'link' => 'link',
            'removed' => 'delete', 'confirm_removed' => 'delete', 'refused_removed' => 'delete'],
    ];
    private const array ACTIVITY_SAYS = [
        'save' => ['new' => 'write', 'overwrite' => 'write', 'link' => 'link'],
        'apply' => ['write' => 'write', 'update' => 'write', 'link' => 'link', 'removed' => 'delete'],
    ];
    private const array CHOICE = ['save' => ['overwrite', 'new_with_activity'], 'apply' => ['replace']];
    private const string ID = 'line:1';
    private const string KIND = '5';

    public function testWritingDoesOnlyWhatThePreviewSays(): void
    {
        $seen = ['save' => [], 'apply' => []];
        $seenActivities = ['save' => [], 'apply' => []];
        $cases = 0;
        foreach (['save', 'apply'] as $mode) foreach (self::cases() as $name => $case) {
            $plans = [];
            foreach ([false, true] as $chosen) {
                $cases++;
                $label = "{$mode} / {$name} / " . ($chosen ? 's volbou' : 'bez volby');
                $step = $plans[(int) $chosen] = self::plan($mode, $case, $chosen);
                self::assertSame(1, array_sum($step['counts']), "Řádek má právě jednu třídu: {$label}");
                $class = (string) array_key_first($step['counts']);
                $seen[$mode][$class] = true;
                $says = self::ROW_SAYS[$mode][$class] ?? null;
                if (!$chosen && in_array($class, self::CHOICE[$mode], true)) $says = null;
                self::assertSame($says, self::effect($step, 'writes', 'links', 'deletes', self::ID), "Zásah do řádku ({$class}): {$label}");
                if ($says === 'delete') self::assertSame([self::ID], array_column($step['items'], 'source_id'), "Odebraný řádek je jmenovaný: {$label}");

                self::assertLessThanOrEqual(1, count($step['activity_items']), "Činnost má nejvýš jednu třídu: {$label}");
                $activity = $step['activity_items'][0]['class'] ?? null;
                if ($activity !== null) $seenActivities[$mode][$activity] = true;
                $says = self::ACTIVITY_SAYS[$mode][$activity ?? ''] ?? null;
                if (!$chosen && in_array($activity, self::CHOICE[$mode], true)) $says = null;
                self::assertSame($says, self::effect($step, 'activities', 'activity_links', 'activity_deletes', self::KIND), "Zásah do činnosti ({$activity}): {$label}");

                self::assertDifferencesShown($case, $step, $label);
                $mode === 'apply' ? self::assertDraftAfterwards($case, $step, $chosen, $label) : self::assertPeriodAfterwards($case, $step, $chosen, $label);
            }
            if ($mode === 'save') self::assertChoiceOnlyAdds($plans, $name);
        }
        foreach (['save', 'apply'] as $mode) {
            self::assertSame([], array_diff(array_keys(J6PeriodRecordService::ROW_EFFECTS[$mode]), array_keys($seen[$mode])), "Kombinace pokryjí každou třídu řádku: {$mode}");
            self::assertSame([], array_diff(array_keys(J6PeriodRecordService::ACTIVITY_EFFECTS[$mode]), array_keys($seenActivities[$mode])), "Kombinace pokryjí každou třídu činnosti: {$mode}");
        }
        self::assertGreaterThan(1000, $cases);
    }

    /** Co se podle otisku liší, má v náhledu vypsané rozdíly; shodný obsah žádné, a liší-li se pak jen řádek, náhled to řekne. */
    private static function assertDifferencesShown(array $case, array $step, string $label): void
    {
        foreach ([['own', 'saved', $step['items'][0] ?? null], ['ownActivity', 'savedActivity', $step['activity_items'][0] ?? null]] as [$own, $saved, $item]) {
            if ($item === null || $case[$own] === null || $case[$saved] === null) continue;
            $equal = $case[$own]['record_hash'] === $case[$saved]['record_hash'];
            self::assertSame($equal, $item['differences'] === [], "Rozdíly odpovídají otisku ({$own}): {$label}");
            if ($own === 'own' && $equal && $case['saved']['fact_hash'] !== $case['fact']) {
                self::assertTrue($item['row_changed'] ?? false, "Shodný obsah jiného stavu řádku: {$label}");
            }
        }
    }

    /** Rozdíl se pozná stejně jako otisk: podle pole i typu hodnoty, ne podle pořadí klíčů. */
    public function testDifferencesNameEveryFieldTheHashSees(): void
    {
        $base = ['title' => 'donation', 'evidence' => 'Smlouva', 'deductible_cents' => 0, 'facts' => ['claim_exemption' => true, 'receipt' => ['line_id' => 7, 'regime' => 'subject']]];
        $differences = new \ReflectionMethod(J6PeriodRecordService::class, 'differences');
        $cases = [
            [$base, []],
            [array_reverse($base, true), []],
            [['evidence' => 'Jiná smlouva'] + $base, [['field' => 'evidence', 'draft' => 'Smlouva', 'saved' => 'Jiná smlouva']]],
            [['cohort' => ''] + $base, [['field' => 'cohort', 'saved' => '']]],
            [['deductible_cents' => '0'] + $base, [['field' => 'deductible_cents', 'draft' => 0, 'saved' => '0']]],
            [['facts' => ['claim_exemption' => false, 'receipt' => ['line_id' => 7]]] + $base,
                [['field' => 'facts.claim_exemption', 'draft' => true, 'saved' => false], ['field' => 'facts.receipt.regime', 'draft' => 'subject']]],
            [['facts' => []] + $base, [['field' => 'facts.claim_exemption', 'draft' => true], ['field' => 'facts.receipt.line_id', 'draft' => 7],
                ['field' => 'facts.receipt.regime', 'draft' => 'subject']]],
            [array_diff_key($base, ['facts' => 1]) + ['facts' => ['claim_exemption' => true, 'receipt' => []]],
                [['field' => 'facts.receipt.line_id', 'draft' => 7], ['field' => 'facts.receipt.regime', 'draft' => 'subject']]],
        ];
        foreach ($cases as $index => [$saved, $expected]) {
            self::assertSame($expected, $differences->invoke(null, $base, $saved), "Případ {$index}");
            self::assertSame($expected === [], NonprofitTaxRules::hash($base) === NonprofitTaxRules::hash($saved), "Otisk případu {$index}");
        }
        // Prázdná část proti chybějící je pro otisk rozdíl, i když je jediný.
        self::assertSame([['field' => 'facts', 'draft' => []]], $differences->invoke(null, ['title' => 'business', 'facts' => []], ['title' => 'business']));
        // Skupina pojmenovaná číslem dělá z mapy v PHP seznam.
        self::assertSame([['field' => 'cohorts.member', 'saved' => 'B']], $differences->invoke(null, ['cohorts' => ['A']], ['cohorts' => ['0' => 'A', 'member' => 'B']]));
    }

    /** Každá třída má v náhledu svůj text v obou jazycích. */
    public function testEveryClassHasItsText(): void
    {
        $silent = new \ReflectionClassConstant(J6PeriodRecordService::class, 'SILENT')->getValue();
        foreach (['cs', 'en'] as $locale) {
            $texts = json_decode((string) file_get_contents(dirname(__DIR__, 5) . "/web/src/i18n/{$locale}.json"), true, 512, JSON_THROW_ON_ERROR)['nonprofitTaxPeriodRecords'];
            foreach (['save', 'apply'] as $mode) {
                foreach (array_keys(J6PeriodRecordService::ROW_EFFECTS[$mode]) as $class) {
                    self::assertNotSame('', $texts[$mode]['classes'][$class] ?? '', "{$locale} {$mode}.classes.{$class}");
                    if (!in_array($class, $silent, true)) self::assertNotSame('', $texts[$mode]['reasons'][$class] ?? '', "{$locale} {$mode}.reasons.{$class}");
                }
                foreach (array_keys(J6PeriodRecordService::ACTIVITY_EFFECTS[$mode]) as $class) {
                    self::assertNotSame('', $texts[$mode]['activities'][$class] ?? '', "{$locale} {$mode}.activities.{$class}");
                }
            }
        }
    }

    /** Po použití nezůstane převzaté rozhodnutí z neplatné verze a ruční odlišné se bez volby nezmění. */
    private static function assertDraftAfterwards(array $case, array $step, bool $chosen, string $label): void
    {
        foreach ([['own', 'saved', self::effect($step, 'writes', 'links', 'deletes', self::ID)],
            ['ownActivity', 'savedActivity', self::effect($step, 'activities', 'activity_links', 'activity_deletes', self::KIND)]] as [$own, $saved, $effect]) {
            $mine = $case[$own];
            $theirs = $case[$saved];
            $valid = $theirs !== null && $theirs['state'] === 'active';
            if ($effect === 'write' || $effect === 'link') {
                self::assertTrue($valid, "Převzít jde jen platná verze ({$own}): {$label}");
                if ($own === 'own') self::assertSame($case['fact'], $theirs['fact_hash'], "Převzít jde jen rozhodnutí nezměněného řádku: {$label}");
            }
            // Volbu nahradit náhled nabízí podle třídy `manual`: s ní se takový řádek opravdu nahradí, nebo řekne, že se změnil.
            if ($own === 'own' && !$chosen && in_array((string) array_key_first($step['counts']), ['manual', 'manual_refused'], true) && $valid && !isset($step['items'][0]['row_changed'])) {
                self::assertSame('write', self::effect(self::plan('apply', $case, true), 'writes', 'links', 'deletes', self::ID), "Nabídnuté nahrazení má účinek: {$label}");
            }
            if ($mine === null) continue;
            if ($mine['period_record_id'] !== null && (!$valid || $mine['period_record_id'] !== $theirs['id'])) {
                self::assertContains($effect, ['write', 'delete'], "Převzaté z neplatné verze nezůstane ({$own}): {$label}");
            }
            if ($mine['period_record_id'] === null && (!$chosen || $own === 'ownActivity')) {
                self::assertContains($effect, [null, 'link'], "Ruční se bez volby nemění ({$own}): {$label}");
                if ($effect === 'link') self::assertSame($theirs['record_hash'], $mine['record_hash'], "Spojit jde jen shodné ({$own}): {$label}");
            }
        }
    }

    /** Uložení nezapíše odlišné od platné verze bez volby a spojí jen záznam, který je u období platný a ve všem shodný. */
    private static function assertPeriodAfterwards(array $case, array $step, bool $chosen, string $label): void
    {
        foreach ([['own', 'saved', self::effect($step, 'writes', 'links', 'deletes', self::ID)],
            ['ownActivity', 'savedActivity', self::effect($step, 'activities', 'activity_links', 'activity_deletes', self::KIND)]] as [$own, $saved, $effect]) {
            $mine = $case[$own];
            $theirs = $case[$saved];
            $valid = $theirs !== null && $theirs['state'] === 'active';
            $same = $valid && $mine !== null && $mine['record_hash'] === $theirs['record_hash'] && $theirs['fact_hash'] === $case[$own === 'own' ? 'fact' : 'none'];
            self::assertNotSame('delete', $effect, "Uložení nic neodebírá ({$own}): {$label}");
            if ($effect !== null) self::assertNotNull($mine, "Uložit jde jen záznam konceptu ({$own}): {$label}");
            if ($effect === 'link') self::assertTrue($same, "Spojit jde jen platný a shodný ({$own}): {$label}");
            if ($effect === 'write') {
                self::assertFalse($same, "Shodný se znovu nezapisuje ({$own}): {$label}");
                if ($valid) self::assertTrue($chosen, "Platný se bez volby nepřepíše ({$own}): {$label}");
                self::assertContains($mine['period_record_id'], [null, $theirs['id'] ?? null], "Zastaralý se neukládá ({$own}): {$label}");
            }
        }
    }

    /** Uložení se počítá v náhledu s volbou přepsat; bez ní zápis udělá totéž nebo méně. */
    private static function assertChoiceOnlyAdds(array $plans, string $name): void
    {
        foreach ([['writes', 'links', 'deletes', self::ID], ['activities', 'activity_links', 'activity_deletes', self::KIND]] as [$writes, $links, $deletes, $key]) {
            self::assertContains(self::effect($plans[0], $writes, $links, $deletes, $key), [null, self::effect($plans[1], $writes, $links, $deletes, $key)],
                "Zápis bez volby neudělá nic navíc proti náhledu: {$name}");
        }
    }

    private static function effect(array $step, string $writes, string $links, string $deletes, string $key): ?string
    {
        $effects = array_keys(array_filter(['write' => isset($step[$writes][$key]), 'link' => isset($step[$links][$key]), 'delete' => in_array($key, array_map('strval', $step[$deletes]), true)]));
        self::assertLessThanOrEqual(1, count($effects), 'Záznam má nejvýš jeden zásah.');
        return $effects[0] ?? null;
    }

    private static function plan(string $mode, array $case, bool $chosen): array
    {
        $step = ['mode' => $mode, 'chosen' => $chosen, 'counts' => [], 'items' => [], 'activity_items' => [], 'writes' => [], 'links' => [], 'deletes' => [],
            'activities' => [], 'activity_links' => [], 'activity_deletes' => []];
        $keyed = static fn (?array $record, string $key): array => $record === null ? [] : [$key => $record];
        return new \ReflectionMethod(J6PeriodRecordService::class, $mode === 'save' ? 'planSave' : 'planApply')->invoke(null, $step,
            ['profile' => 'non_vpp', 'manual' => false, 'asserted' => 'non_vpp'], [self::ID => $case['row']], $keyed($case['own'], self::ID), $keyed($case['saved'], self::ID),
            $keyed($case['ownActivity'], self::KIND), $keyed($case['savedActivity'], self::KIND), $chosen);
    }

    /** @return iterable<string,array<string,mixed>> */
    private static function cases(): iterable
    {
        foreach (['výnos' => self::row(), 'výnos bez druhu činnosti' => ['activity_kind_id' => null] + self::row(), 'úbytek fondu' => ['kind' => 'fund_decrease'] + self::row()] as $name => $row) {
            foreach (self::states($row, $name === 'výnos') as $state => $case) yield "{$name}: {$state}" => $case;
        }
    }

    /** @return iterable<string,array<string,mixed>> */
    private static function states(array $source, bool $withActivity): iterable
    {
        $fact = J6SourceFactProjection::hash($source);
        $good = ['title' => 'business', 'evidence' => 'Syntetická faktura'];
        $payloads = ['platné' => $good, 's kohortou' => ['cohort' => 'member'] + $good, 'odmítnuté' => ['evidence' => ''] + $good];
        $other = ['jiné' => ['evidence' => 'Jiná syntetická faktura'] + $good, 'jiné s kohortou' => ['cohort' => 'member'] + $good, 'jiné odmítnuté' => ['evidence' => '', 'title' => 'cost']];
        $activities = ['doložená' => ['evidence' => 'Syntetický popis'], 'nedoložená' => ['evidence' => '']];
        $otherActivities = ['jiná' => ['evidence' => 'Jiný syntetický popis'], 'jiná s kohortou' => ['evidence' => 'Syntetický popis', 'cohorts' => ['member' => 'Syntetický ceník']],
            'doložená zčásti' => ['evidence' => 'Syntetický popis', 'cohorts' => ['member' => 'Syntetický ceník', 'guest' => '']]];
        $rows = iterator_to_array(self::pairs($payloads, $other, ['' => $fact, ' změněný řádek' => str_repeat('0', 64)]));
        // Doložení se načítá jen k řádkům, které na činnosti stojí.
        $kinds = $withActivity ? iterator_to_array(self::pairs($activities, $otherActivities, ['' => null])) : ['žádná' => [null, null]];
        foreach ($rows as $row => [$own, $saved]) foreach ($kinds as $kind => [$ownActivity, $savedActivity]) {
            yield "řádek {$row}; činnost {$kind}" => ['row' => $source, 'fact' => $fact, 'none' => null, 'own' => $own, 'saved' => $saved, 'ownActivity' => $ownActivity, 'savedActivity' => $savedActivity];
        }
    }

    /** Dvojice koncept × období: nic, ruční (shodné i jiné), převzaté z platné i z dřívější verze proti ničemu, platné a zrušené verzi. */
    private static function pairs(array $savedPayloads, array $otherPayloads, array $facts): iterable
    {
        foreach ($savedPayloads as $name => $payload) foreach ($facts as $fact => $hash) foreach (['nic', 'active', 'cancelled'] as $state) {
            if ($state === 'nic' && $fact !== '') continue;
            $saved = $state === 'nic' ? null : ['id' => 20, 'version_no' => 2, 'state' => $state, 'fact_hash' => $hash, 'row' => null, 'author' => 'Uživatel alena',
                'created_at' => '2026-12-24 10:00:00', 'note' => null] + self::record($payload);
            $period = "{$state} {$name}{$fact}";
            yield "bez konceptu × {$period}" => [null, $saved];
            foreach (['shodné' => $payload] + $otherPayloads as $own => $mine) foreach (['ruční' => null, 'z platné' => 20, 'z dřívější' => 10] as $from => $origin) {
                if ($origin === 20 && ($state !== 'active' || $own !== 'shodné')) continue;
                yield "{$own} {$from} × {$period}" => [['period_record_id' => $origin] + self::record($mine), $saved];
            }
        }
    }

    private static function record(array $payload): array { return ['payload' => $payload, 'record_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))]; }

    private static function row(): array
    {
        return ['id' => self::ID, 'line_id' => 1, 'kind' => 'revenue', 'account_id' => 1, 'account_code' => '602', 'date' => '2026-05-01', 'amount_cents' => 10000,
            'activity' => 'main', 'activity_kind_id' => self::KIND, 'tax_regime' => 'subject'];
    }
}
