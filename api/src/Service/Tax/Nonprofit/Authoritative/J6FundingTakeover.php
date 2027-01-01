<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\Funding\CostCoverage;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaimMath;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingShare;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkLedger;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Plán převzetí průběžného čerpání (#403) do konceptu J6: fondy a vazby výnos → náklad. Nic nezapisuje a daňové zařazení výnosu,
 * uznatelnost nákladu ani uznatelnou část čerpání nerozhoduje.
 *
 * Zdroj z dimenzí nebo s položkami rozpočtu se převezme celý, nebo vůbec: částky jeho řádků na sobě závisejí ({@see FundingShare}).
 * U zdroje jen s vazbami se vynechají jednotlivé vazby. Náklady se sdružují podle skupiny oprav {@see CostCorrections::of()}, ne podle
 * dokladu z Grantů: řádky společné alokace patří ke svému zdrojovému řádku.
 */
final readonly class J6FundingTakeover
{
    private const string NO_ACTIVITY = '-';

    public function __construct(
        private Connection $db,
        private J6AssessmentDraftQueryService $queries,
        private J6DraftGate $gate,
        private J6DraftSourceStaleness $staleness,
        private J6SourceFilterScan $scan,
        private J6PeriodFundingService $funding,
        private NonprofitTaxDraftRepository $drafts,
        private NonprofitTaxSourceRepository $sources,
        private NonprofitTaxAssessmentRepository $assessments,
        private J6FundingProjection $projection,
        private FundingClaims $claims,
        private FundingWorkLedger $ledger,
    ) {}

    /**
     * Náhled převzetí vybraných zdrojů.
     *
     * @param list<int> $ids 1 až 50 zdrojů období
     * @return array{sources:list<array<string,mixed>>,pools:list<array{key:string,members:list<string>,added:list<string>}>,hash:string,revision:int}
     */
    public function plan(J6DraftContext $context, array $ids): array
    {
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $state = $this->gate->state($context->supplierId, $context->periodId, $draft, true, false, probeRules: false);
        $state['rules_changed'] ??= false;
        J6DraftAvailability::assert('group', $state);
        $this->staleness->assertCurrent($draft);
        $plan = $this->compute($context, $draft, $ids, false);
        $this->queries->assertCurrent($context);
        return $plan + ['hash' => NonprofitTaxRules::hash(['domain' => 'J6TAKEOVER', 'revision' => $context->revision, 'plan' => $plan]), 'revision' => $context->revision];
    }

    /** @param list<int> $ids @return array{sources:list<array<string,mixed>>,pools:list<array<string,mixed>>} */
    private function compute(J6DraftContext $context, array $draft, array $ids, bool $lock): array
    {
        $period = $this->sources->period($context->supplierId, $context->periodId, $lock);
        $period['id'] = (int) $period['id'];
        sort($ids);
        ['sources' => $sources, 'claims' => $stream] = $this->claims->handover($context->supplierId, $period, $ids, $lock);
        $claims = iterator_to_array($stream, false);
        ksort($sources);

        $plans = [];
        foreach ($sources as $id => $source) {
            $totals = $source['totals']['dimension'] ?? $source['totals']['eligible'] ?? null;
            $plans[$id] = ['id' => $id, 'title' => $source['title'], 'contract_ref' => $source['contract_ref'], 'whole' => $totals !== null,
                'received_cents' => $source['totals']['received_cents'], 'eligible_cents' => $totals['eligible_cents'] ?? null, 'cents' => 0, 'anchor' => null,
                'blocks' => array_values(array_map(static fn (array $reason): array => ['reason' => 'work', 'code' => $reason['code'], 'cents' => $reason['cents']],
                    array_filter($totals['reasons'] ?? [], static fn (array $reason): bool => $reason['class'] === 'blokuje'))),
                'skipped' => [], 'links' => []];
            if ($totals === null) foreach ($source['incomes'] as $income) if ($income['state'] !== FundingClaims::STATE_OK) $plans[$id]['blocks'][] = ['reason' => 'work', 'code' => 'income_review', 'cents' => $income['signed_cents']];
            if ($source['totals']['received_cents'] <= 0) $plans[$id]['blocks'][] = ['reason' => 'no_income'];
        }

        // U vazeb bez rozpočtu rozhoduje každá vazba sama, jinde důvod vazby už nese souhrn zdroje.
        $taken = [];
        foreach ($claims as $claim) {
            $code = FundingClaims::blocking($claim['reasons']);
            if ($code === null) $taken[] = $claim;
            elseif (!$plans[$claim['source_id']]['whole']) $plans[$claim['source_id']]['skipped'][] = ['key' => $claim['key'], 'reason' => 'work', 'code' => $code, 'cents' => $claim['claimed_cents']];
        }
        $taken = $this->withRivals($context->supplierId, $period, $taken, $lock);
        $facts = $this->facts($context, $draft, $period, $taken, $lock);
        $weights = $this->weights($context->supplierId, $taken, $facts, $plans, $lock);

        foreach ($plans as $id => &$plan) {
            if ($plan['blocks'] !== []) continue;
            $lines = $weights[$id] ?? [];
            if (!$plan['whole']) foreach ($lines as $line => $_) if (($reason = $facts->unfit($line)) !== null) {
                $plan['skipped'][] = ['key' => 'line:' . $line, 'cents' => $lines[$line]['cents']] + $reason;
                unset($lines[$line]);
            }
            $items = ($sources[$id]['totals']['dimension'] ?? $sources[$id]['totals']['eligible'] ?? [])['items'] ?? [];
            $plan['cents'] = min($plan['received_cents'], $plan['whole'] ? $plan['eligible_cents'] : array_sum(array_column($lines, 'cents')));
            foreach ($lines as $line => &$weight) $weight['item'] = $items === [] ? null : FundingClaimMath::itemOf($weight['code'], $items);
            unset($weight);
            $shares = FundingShare::lines($plan['cents'], array_column($items, 'limit_cents'), $lines);
            if ($shares === null) {
                $plan['blocks'][] = ['reason' => 'not_fitting', 'cents' => $plan['cents']];
                continue;
            }
            foreach (array_filter($shares) as $line => $cents) {
                if (($reason = $facts->unfit($line)) !== null) $plan['blocks'][] = ['line_id' => $line] + $reason;
                $plan['links'][$line] = $cents;
            }
        }
        unset($plan);

        $pools = $this->funding->draftPools($context);
        $links = array_map(static fn (array $link): int => $link['payload']['amount_cents'], $this->funding->draftLinks($context));
        $wanted = [];
        foreach ($plans as $id => &$plan) if ($plan['blocks'] === []) {
            $plan['blocks'] = $this->revenue($context, $draft, $sources[$id]['incomes'], $facts, $pools, $links, $plan, $wanted, $lock);
        }
        unset($plan);
        $this->coverage($context->supplierId, $facts, $links, $plans);
        $costs = [];
        foreach ($plans as &$plan) if ($plan['blocks'] === []) foreach ($plan['links'] as $line => $_) {
            $pool = $facts->pool($line);
            if ($pool === null) continue;
            $conflict = self::place('expense', $pool, $pools, $costs);
            if ($conflict !== null) $plan['blocks'][] = ['line_id' => $line] + $conflict;
        }
        unset($plan);

        // Fond patří jen zdroji, který projde; zastavený zdroj v konceptu nic nezmění.
        $out = [];
        foreach ($plans as $plan) if ($plan['blocks'] === []) {
            $add = isset($wanted[$plan['id']]) ? [$wanted[$plan['id']]] : [];
            foreach ($plan['links'] as $line => $_) if (($pool = $facts->pool($line)) !== null) $add[] = ['key' => self::poolKey('expense', $pool, $pools), 'members' => $pool];
            foreach ($add as ['key' => $key, 'members' => $members]) {
                $members = array_map(static fn (int $line): string => 'line:' . $line, $members);
                $out[$key] = array_values(array_unique([...$out[$key] ?? $pools[$key]['members'] ?? [], ...$members]));
                sort($out[$key], SORT_STRING);
            }
        }
        ksort($out);
        $changed = [];
        foreach ($out as $key => $members) if (($added = array_values(array_diff($members, $pools[$key]['members'] ?? []))) !== []) $changed[] = ['key' => (string) $key, 'members' => $members, 'added' => $added];

        return ['sources' => array_values(array_map(static function (array $plan) use ($links): array {
            $rows = [];
            foreach ($plan['blocks'] === [] ? $plan['links'] : [] as $line => $cents) {
                $key = 'line:' . $plan['anchor'] . '|line:' . $line;
                $rows[] = ['key' => $key, 'cents' => $cents, 'draft_cents' => $links[$key] ?? null];
            }
            return ['links' => $rows, 'state' => $plan['blocks'] === [] ? 'ready' : 'blocked'] + $plan;
        }, $plans)), 'pools' => $changed];
    }

    /**
     * Ruční částka se klade až na volnou část řádků, proto potřebuje nároky všech zdrojů na témže dokladu, i nevybraných.
     *
     * @param list<array<string,mixed>> $claims @return list<array<string,mixed>>
     */
    private function withRivals(int $supplier, array $period, array $claims, bool $lock): array
    {
        $manual = [];
        foreach ($claims as $claim) if ($claim['origin'] === 'manual') $manual[$claim['document_key']] = true;
        if ($manual === []) return $claims;
        $known = array_fill_keys(array_map(static fn (array $claim): string => $claim['source_id'] . '|' . $claim['key'], $claims), true);
        foreach ($this->claims->dimension($supplier, $period, $lock)?->documentsOf(array_map('strval', array_keys($manual))) ?? [] as $key => $document) {
            foreach ($document['accounts'] as $account => $group) foreach ($group['sources'] as $source => $row) {
                if (!isset($known[$source . '|' . $key . ':' . $account])) $claims[] = ['source_id' => $source, 'key' => $key . ':' . $account, 'document_key' => $key, 'account_id' => $account, 'account_code' => $group['code']] + $row;
            }
        }
        return $claims;
    }

    /** Stav nákladových řádků v opravách, v podkladech J6 a v krytí mimo J6. @param list<array<string,mixed>> $claims */
    private function facts(J6DraftContext $context, array $draft, array $period, array $claims, bool $lock): J6TakeoverCosts
    {
        $lines = [];
        foreach ($claims as $claim) foreach ($claim['lines'] as $line) if ($line['period_id'] === $period['id']) $lines[$line['line_id']] = true;
        $corrections = CostCorrections::forLines($this->db, $context->supplierId, array_keys($lines), $period, $lock);
        $all = $lines;
        foreach (array_keys($lines) as $line) {
            $state = $corrections->of($line);
            if ($state['group'] === null) continue;
            $all += array_fill_keys([...$corrections->assessed($line), ...$state['required'], ...$state['original'] ?? [], ...$corrections->limits($state['group'])[0]['costs']], true);
        }
        $rows = array_column(array_column($this->scan->rowsByLine($this->queries->sourceChunks($context), $context->supplierId, $draft['source_manifest_id'], array_keys($all)), 'row'), null, 'line_id');
        $releases = $this->funding->releases($context, $draft, array_map(static fn (int $line): string => 'line:' . $line, array_keys($all)));
        $amounts = [];
        $released = $releases === [] ? [] : $this->scan->rowsByLine($this->queries->sourceChunks($context), $context->supplierId, $draft['source_manifest_id'],
            array_map(static fn (string $id): int => (int) substr($id, 5), array_merge(...array_values($releases))));
        foreach ($releases as $cost => $ids) foreach ($ids as $id) $amounts[(int) substr($cost, 5)] = ($amounts[(int) substr($cost, 5)] ?? 0) + $released[(int) substr($id, 5)]['row']['amount_cents'];
        $direct = array_values(array_filter(array_keys($all), static function (int $line) use ($corrections): bool {
            $state = $corrections->of($line);
            return !$state['reversed'] && !$state['restored'];
        }));
        $coverage = new CostCoverage($this->db);
        return new J6TakeoverCosts($corrections, $rows, $amounts, $coverage->outsideAssessment($context->supplierId, array_keys($all), $direct),
            $coverage->outsideAssessment($context->supplierId, array_keys($all), []));
    }

    /**
     * Nárok každého zdroje na řádcích, které má J6 v podkladech. Nejdřív zdroje podle dimenzí a vazeb, pak ruční částky podle id zdroje.
     *
     * @param list<array<string,mixed>> $claims
     * @return array<int,array<int,array{code:string,cents:int}>> zdroj => řádek => účet a nárok
     */
    private function weights(int $supplier, array $claims, J6TakeoverCosts $facts, array &$plans, bool $lock): array
    {
        $out = $net = $basis = $manual = $codes = $used = [];
        $stop = static function (int $source, array $block) use (&$plans): void {
            if (isset($plans[$source])) $plans[$source]['blocks'][] = $block;
        };
        foreach ($claims as $claim) {
            $source = $claim['source_id'];
            if ($claim['origin'] === 'link') {
                foreach ($claim['lines'] as $line) foreach ($facts->passed($line['line_id'], $line['assigned_cents']) as $id => $cents) {
                    $out[$source][$id] = ['code' => $claim['account_code'], 'cents' => ($out[$source][$id]['cents'] ?? 0) + $cents];
                }
                continue;
            }
            $account = $claim['account_id'];
            $codes[$account] = $claim['account_code'];
            $groups = [];
            foreach ($claim['lines'] as $line) {
                $group = $facts->group($line['line_id']);
                if ($group === null) continue;
                $groups[$group] = true;
                if ($claim['origin'] === 'manual') {
                    $manual[$source][$group][$account][$line['line_id']] = true;
                    continue;
                }
                $net[$source][$group][$account] = ($net[$source][$group][$account] ?? 0) + $line['funded_share_cents'];
                if ($line['funded_share_cents'] > 0) $basis[$source][$group][$account][$line['line_id']] = $line['funded_share_cents'];
            }
            if ($claim['origin'] !== 'manual' || $claim['claimed_cents'] === 0) continue;
            // Ruční částka platí za doklad a účet; u dokladu s více skupinami oprav nejde poznat, ke které patří.
            if (count($groups) !== 1) $stop($source, ['reason' => 'manual_split', 'code' => $claim['account_code'], 'cents' => $claim['claimed_cents']]);
            else $net[$source][array_key_first($groups)][$account] = $claim['claimed_cents'];
        }
        ksort($net);
        foreach ([false, true] as $turn) foreach ($net as $source => $groups) foreach ($groups as $group => $accounts) {
            if (isset($manual[$source][$group]) !== $turn) continue;
            foreach (FundingShare::net($accounts) as $account => $cents) {
                if (isset($manual[$source][$group][$account])) {
                    $lines = array_keys($manual[$source][$group][$account]);
                    $taken = $this->ledger->allocatedOnLines($supplier, $lines, null, $lock);
                    $free = [];
                    foreach ($lines as $line) foreach ($facts->assessed($line) as $id) if (($amount = $facts->amount($id)) > 0 && $facts->valid($id)) {
                        $free[$id] = max(0, $amount - ($used[$id] ?? 0) - ($taken[$id] ?? 0));
                    }
                } else {
                    $free = $facts->own($basis[$source][$group][$account] ?? []);
                }
                ksort($free);
                $shares = FundingShare::split($cents, $free);
                if ($shares === null) {
                    $stop($source, ['reason' => 'lines_missing', 'code' => $codes[$account], 'cents' => $cents, 'free_cents' => array_sum($free)]);
                    continue;
                }
                foreach (array_filter($shares) as $line => $share) {
                    $used[$line] = ($used[$line] ?? 0) + $share;
                    $out[$source][$line] = ['code' => $codes[$account], 'cents' => ($out[$source][$line]['cents'] ?? 0) + $share];
                }
            }
        }
        return $out;
    }

    /**
     * Fond výnosů a jeho kotva: fond v konceptu, potvrzený zdroj, výnos s vazbami v konceptu, nejstarší kladný výnos.
     *
     * @param list<array<string,mixed>> $incomes @param array<string,array<string,mixed>> $pools @param array<string,int> $links
     * @param array<string,mixed> $plan @param array<int,array{key:string,members:list<int>}> $wanted výstup: fond zdroje
     * @return list<array<string,mixed>> důvody zastavení
     */
    private function revenue(J6DraftContext $context, array $draft, array $incomes, J6TakeoverCosts $facts, array $pools, array $links, array &$plan, array &$wanted, bool $lock): array
    {
        usort($incomes, static fn (array $a, array $b): int => [$a['date'], $a['line_id']] <=> [$b['date'], $b['line_id']]);
        $lines = array_map('intval', array_column($incomes, 'line_id'));
        $ids = array_map(static fn (int $line): string => 'line:' . $line, $lines);
        $rows = array_column(array_column($this->scan->rowsByLine($this->queries->sourceChunks($context), $context->supplierId, $draft['source_manifest_id'], $lines), 'row'), null, 'line_id');
        $blocks = [];
        foreach ($lines as $line) {
            if (($rows[$line]['kind'] ?? null) !== 'revenue') $blocks[] = ['reason' => 'income_missing', 'line_id' => $line];
            elseif (!NonprofitTaxRules::fundingSourceOwned($rows[$line])) $blocks[] = ['reason' => 'income_not_owned', 'line_id' => $line];
        }
        if ($blocks !== []) return $blocks;
        $titles = [];
        foreach ($this->drafts->records($context->supplierId, $context->draftId, 'decision', $ids) as $decision) $titles[(string) ($decision['payload']['title'] ?? '')] = true;
        if (count($titles) > 1 || count(array_unique(array_map(static fn (array $row): string => (string) ($row['activity_kind_id'] ?? self::NO_ACTIVITY), $rows))) > 1) return [['reason' => 'incomes_differ']];

        $held = array_keys(array_filter($pools, static fn (array $pool, string $key): bool => str_starts_with($key, 'revenue|') && array_intersect($pool['members'], $ids) !== [], ARRAY_FILTER_USE_BOTH));
        if (count($held) > 1) return [['reason' => 'incomes_in_pools', 'pools' => $held]];
        $linked = [];
        foreach ($links as $key => $_) if (in_array($source = (string) strstr($key, '|', true), $ids, true)) $linked[$source] = true;
        $confirmed = [];
        if ($held === []) foreach ($this->assessments->latestOfConfirmedPeriods($context->supplierId, $lock) as $row) {
            if ($row['status'] === 'confirmed') foreach ($this->projection->links($row, $ids, []) as $link) if (in_array($link['source_id'], $ids, true)) $confirmed[$link['source_id']] = true;
        }
        $positive = array_values(array_filter($lines, static fn (int $line): bool => $rows[$line]['amount_cents'] > 0));
        $anchor = match (true) {
            $held !== [] => substr($held[0], strlen('revenue|')),
            $confirmed !== [] => (string) array_key_first($confirmed),
            $linked !== [] => (string) array_key_first($linked),
            default => 'line:' . $positive[0],
        };
        if (count($confirmed) > 1 || array_diff(array_keys($linked), [$anchor]) !== []) return [['reason' => 'incomes_linked', 'incomes' => array_keys($linked + $confirmed)]];
        $plan['anchor'] = (int) substr($anchor, 5);
        if ($held !== [] || count($lines) > 1) $wanted[$plan['id']] = ['key' => 'revenue|' . $anchor, 'members' => $lines];
        return [];
    }

    /**
     * Krytí řádků a dokladů nad jejich částku: plánované vazby, ostatní vazby konceptu, modul fondů a krytí mimo J6.
     *
     * @param array<string,int> $links vazby konceptu @param array<int,array<string,mixed>> $plans
     */
    private function coverage(int $supplier, J6TakeoverCosts $facts, array $links, array &$plans): void
    {
        $own = $uses = $owners = [];
        foreach ($plans as $id => $plan) if ($plan['blocks'] === []) foreach ($plan['links'] as $line => $cents) {
            $own['line:' . $plan['anchor'] . '|line:' . $line] = true;
            $uses[$line] = ($uses[$line] ?? 0) + $cents;
            $owners[$line][] = $id;
        }
        foreach (array_diff_key($links, $own) as $key => $cents) {
            $line = (int) substr((string) strrchr((string) $key, '|'), 6);
            $uses[$line] = ($uses[$line] ?? 0) + $cents;
        }
        foreach ($facts->overcovered($uses, array_keys($owners)) as $line => $block) foreach ($owners[$line] as $id) {
            if ($plans[$id]['whole']) {
                $plans[$id]['blocks'][] = ['line_id' => $line] + $block;
                continue;
            }
            $plans[$id]['skipped'][] = ['key' => 'line:' . $line, 'cents' => $plans[$id]['links'][$line]] + $block;
            unset($plans[$id]['links'][$line]);
        }
    }

    /**
     * Zařadí fond nákladů do konceptu. Fond konceptu, který některého člena už má, se doplní; jsou-li takové fondy dva, rozhodne účetní.
     *
     * @param list<int> $members @param array<string,array<string,mixed>> $pools @param array<int,string> $placed
     * @return ?array<string,mixed> důvod zastavení
     */
    private static function place(string $kind, array $members, array $pools, array &$placed): ?array
    {
        $held = self::holders($kind, $members, $pools);
        if (count($held) > 1) return ['reason' => 'costs_in_pools', 'pools' => $held];
        foreach ($members as $member) $placed[$member] = $held[0] ?? $kind . '|line:' . $members[0];
        return null;
    }

    /** @param list<int> $members @param array<string,array<string,mixed>> $pools */
    private static function poolKey(string $kind, array $members, array $pools): string
    {
        return self::holders($kind, $members, $pools)[0] ?? $kind . '|line:' . $members[0];
    }

    /** @return list<string> */
    private static function holders(string $kind, array $members, array $pools): array
    {
        $ids = array_map(static fn (int $line): string => 'line:' . $line, $members);
        $out = [];
        foreach ($pools as $key => $pool) if (str_starts_with((string) $key, $kind . '|') && array_intersect($pool['members'], $ids) !== []) $out[] = (string) $key;
        return $out;
    }
}
