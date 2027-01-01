<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\Funding\CostCoverage;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaimMath;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingShare;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkLedger;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Převzetí průběžného čerpání (#403) do konceptu J6: fondy a vazby výnos → náklad. Daňové zařazení výnosu, uznatelnost nákladu ani
 * uznatelnou část čerpání nerozhoduje. Zápis spočítá plán znovu pod zámkem a provede ho, jen když je shodný s náhledem.
 *
 * Koncept nepozná, kdo částku zapsal, proto se nic nepřepíše potichu: vyšší částku a vazbu, která už v čerpání není, rozhodne účetní
 * (`keep` ponechat, `use` použít čerpání), nižší zůstane, dokud si čerpání nevyžádá.
 *
 * Zdroj z dimenzí nebo s položkami rozpočtu se převezme celý, nebo vůbec: částky jeho řádků na sobě závisejí ({@see FundingShare}).
 * U zdroje jen s vazbami se vynechají jednotlivé vazby. Náklady se sdružují podle skupiny oprav {@see CostCorrections::of()}, ne podle
 * dokladu z Grantů: řádky společné alokace patří ke svému zdrojovému řádku.
 */
final readonly class J6FundingTakeover
{
    private const string NO_ACTIVITY = '-';
    public const array CHOICES = ['keep', 'use'];
    /** Stavy vazby, které bez volby zapsat nejde. */
    private const array UNDECIDED = ['higher', 'gone'];
    /** Kolik záporných řádků mimo fondy náhled vypíše; počet je vždy úplný. */
    private const int LISTED = 100;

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
        private DimensionPeriodGuard $periods,
    ) {}

    /**
     * Náhled převzetí vybraných zdrojů.
     *
     * @param list<int> $ids 1 až 50 zdrojů období
     * @param array{links?:array<string,string>,sources?:array<int,string>,pools?:list<int>} $choices volby vazeb a celých zdrojů; `pools` = zdroje,
     *     jejichž dobropisy bez vazby na fakturu mají jít do společného fondu s převzatými náklady
     * @return array<string,mixed> `hash` potvrzuje zápis ({@see write()})
     */
    public function plan(J6DraftContext $context, array $ids, array $choices = []): array
    {
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $state = $this->gate->state($context->supplierId, $context->periodId, $draft, true, false, probeRules: false);
        $state['rules_changed'] ??= false;
        J6DraftAvailability::assert('group', $state);
        $this->staleness->assertCurrent($draft);
        $plan = $this->computed($context, $draft, $ids, $choices, false);
        $this->queries->assertCurrent($context);
        return $plan + ['hash' => self::hash($context, $plan, $choices), 'revision' => $context->revision];
    }

    /**
     * Zapíše převzetí všech vybraných zdrojů v jedné transakci a jedné revizi; nemá-li co změnit, revize zůstane.
     *
     * @param list<int> $ids @param array<string,mixed> $choices jako v {@see plan()} @param string $hash otisk náhledu
     * @return array{revision:int,written:int,removed:int,pools:int}
     */
    public function write(J6DraftContext $context, array $ids, array $choices, string $hash): array
    {
        return TransactionFailure::retrying($this->db->pdo(), fn (): array => $this->periods->transaction(function () use ($context, $ids, $choices, $hash): array {
            ['draft' => $draft] = $this->gate->enter('group', $context->supplierId, $context->periodId, $context->draftId, $context->actor, $context->revision, $context->sourceInputHash);
            $this->staleness->assertCurrent($draft);
            $plan = $this->computed($context, $draft, $ids, $choices, true);
            if (!hash_equals(self::hash($context, $plan, $choices), $hash)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_funding_takeover_changed', 'Čerpání, účetnictví nebo koncept se od náhledu změnily. Zkontrolujte nový náhled převzetí.', 409);
            }
            $links = $deletes = $pools = $evidence = [];
            foreach ($plan['sources'] as $source) foreach ($source['links'] as $link) {
                if ($link['choice'] === null && in_array($link['state'], self::UNDECIDED, true)) {
                    throw new NonprofitTaxAssessmentException('nonprofit_tax_funding_takeover_choice', 'U každé vazby, která je v konceptu vyšší nebo v čerpání už není, zvolte Ponechat, nebo Použít čerpání.', 422);
                }
                $evidence[$source['id']] = self::evidence($source);
                if ($link['final_cents'] === $link['draft_cents']) continue;
                if ($link['final_cents'] === 0) {
                    $deletes[] = $link['key'];
                    continue;
                }
                // Nová částka maže uznatelnou část čerpání: platila pro původní a J6 si ji vyžádá znovu.
                $payload = ['amount_cents' => $link['final_cents'], 'evidence' => $evidence[$source['id']]];
                $links[$link['key']] = ['id' => null, 'payload' => $payload, 'record_hash' => NonprofitTaxDraftRepository::recordDigest('link', explode('|', $link['key']), $payload)];
            }
            $current = $this->funding->draftPools($context);
            foreach ($plan['pools'] as $pool) $pools[$pool['key']] = ['id' => null, 'payload' => ['payload' => $current[$pool['key']]['payload'] ?? ['evidence' => $evidence[$pool['source_id']]], 'members' => $pool['members']]];
            $revision = $context->revision;
            if ($links !== [] || $deletes !== [] || $pools !== []) {
                $revision = $this->drafts->copyPeriodRecords($context->supplierId, $context->draftId, $context->revision, ['pool' => $pools, 'link' => $links], ['link' => $deletes])['revision_no'];
            }
            return ['revision' => $revision, 'written' => count($links), 'removed' => count($deletes), 'pools' => count($pools)];
        }));
    }

    /** Otisk celého plánu s důvody, volnými částkami, volbami a revizí konceptu. */
    private static function hash(J6DraftContext $context, array $plan, array $choices): string
    {
        $choices += ['links' => [], 'sources' => [], 'pools' => []];
        sort($choices['pools']);
        return NonprofitTaxRules::hash(['domain' => 'J6TAKEOVER', 'revision' => $context->revision, 'plan' => $plan, 'choices' => $choices]);
    }

    private static function evidence(array $source): string
    {
        return mb_substr('Průběžné čerpání: ' . $source['title'] . (($source['contract_ref'] ?? '') === '' ? '' : ', smlouva ' . $source['contract_ref']) . ', stav k ' . date('j. n. Y'), 0, 2000);
    }

    /** Chyby čtení z Grantů a účetnictví ve tvaru, který akce J6 vracejí. */
    private function computed(J6DraftContext $context, array $draft, array $ids, array $choices, bool $lock): array
    {
        try {
            return $this->compute($context, $draft, $ids, $choices + ['links' => [], 'sources' => [], 'pools' => []], $lock);
        } catch (FundingWorkException | PostingException $e) {
            throw new NonprofitTaxAssessmentException($e->errorCode, $e->getMessage(), $e->httpStatus, previous: $e);
        } catch (JointAllocationException $e) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', $e->getMessage(), 409, previous: $e);
        }
    }

    /** @param list<int> $ids @return array{sources:list<array<string,mixed>>,pools:list<array<string,mixed>>} */
    private function compute(J6DraftContext $context, array $draft, array $ids, array $choices, bool $lock): array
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
                'notices' => array_values(array_map(static fn (array $reason): array => ['code' => $reason['code'], 'cents' => $reason['cents']],
                    array_filter($totals['reasons'] ?? [], static fn (array $reason): bool => $reason['class'] !== 'blokuje'))),
                'affects_base' => false, 'unlinked' => [], 'joined' => false, 'skipped' => [], 'links' => []];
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
        foreach ($taken as $claim) if (isset($plans[$claim['source_id']], $claim['reasons']['unlinked_correction'])) foreach ($claim['lines'] as $line) {
            if ($facts->amount($line['line_id']) < 0 && $line['funded_share_cents'] < 0) $plans[$claim['source_id']]['unlinked'][] = $line['line_id'];
        }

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
            // Na rozdělení základ daně nezávisí, jen když jsou všechny náklady plně uznatelné a v jedné činnosti.
            $plan['affects_base'] = $plan['cents'] < array_sum(array_column($lines, 'cents')) && !$facts->uniform(array_keys($lines));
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
        foreach ($plans as $id => &$plan) {
            $plan['links'] = $plan['blocks'] === [] ? self::compared($plan, $links, $choices['links'], $choices['sources'][$id] ?? null) : [];
            $total = array_sum(array_column($plan['links'], 'final_cents'));
            if ($total > $plan['cents']) $plan['blocks'][] = ['reason' => 'source_exceeded', 'cents' => $total, 'free_cents' => $plan['cents']];
        }
        unset($plan);
        $this->coverage($facts, $links, $plans);
        $changed = $this->pools($facts, $pools, $plans, $wanted, $choices['pools']);

        foreach ($plans as &$plan) {
            // Zastavený zdroj v konceptu nic nezmění, ani své dřívější vazby.
            if ($plan['blocks'] !== []) $plan['links'] = [];
            foreach ($plan['links'] as $line => &$row) $row['deductible'] = $row['state'] === 'gone' ? null : $facts->deductible($line, $row['final_cents']);
            unset($row);
            $plan = ['state' => $plan['blocks'] === [] ? 'ready' : 'blocked', 'unused_cents' => max(0, $plan['received_cents'] - $plan['cents']), 'links' => array_values($plan['links'])] + $plan;
        }
        unset($plan);

        return ['sources' => array_values($plans), 'pools' => $changed, 'corrections' => $this->corrections($context, $pools, $changed)];
    }

    /**
     * Vazby zdroje proti konceptu: `new`, `same`, `lower`, `higher`, `gone` (v čerpání už není). `final_cents` = částka po zápisu, 0 = odebrat;
     * u nerozhodnuté vazby počítá s čerpáním, zápis ji stejně odmítne.
     *
     * @param array<string,int> $links @param array<string,string> $choices @return array<int,array<string,mixed>> podle řádku nákladu
     */
    private static function compared(array $plan, array $links, array $choices, ?string $all): array
    {
        $prefix = 'line:' . $plan['anchor'] . '|line:';
        $drafted = [];
        foreach ($links as $key => $cents) if (str_starts_with((string) $key, $prefix)) $drafted[(int) substr((string) $key, strlen($prefix))] = $cents;
        // Vazba vynechaná kvůli stavu nákladu zůstává v konceptu beze změny, jen zmizelá z čerpání se rozhoduje.
        $skipped = array_column($plan['skipped'], null, 'key');
        $out = [];
        foreach ($plan['links'] + array_map(static fn (): int => 0, $drafted) as $line => $cents) {
            if ($cents === 0 && isset($skipped['line:' . $line])) continue;
            $draft = $drafted[$line] ?? null;
            $state = match (true) { $draft === null => 'new', $cents === 0 => 'gone', $draft === $cents => 'same', $draft < $cents => 'lower', default => 'higher' };
            $choice = in_array($state, ['new', 'same'], true) ? null : ($choices[$prefix . $line] ?? $all);
            $kept = $choice === 'keep' || $choice === null && $state === 'lower';
            $out[$line] = ['key' => $prefix . $line, 'state' => $state, 'choice' => $choice, 'cents' => $cents, 'draft_cents' => $draft, 'final_cents' => $kept ? $draft : $cents];
        }
        ksort($out);
        return $out;
    }

    /**
     * Fondy k doplnění. Fondy, které sdílejí řádek, splynou; řádek smí být v konceptu jen v jednom.
     *
     * @param array<string,array<string,mixed>> $pools @param array<int,array<string,mixed>> $plans
     * @param array<int,array{key:string,members:list<int>}> $wanted fondy výnosů @param list<int> $joined
     * @return list<array{key:string,source_id:int,members:list<string>,added:list<string>}>
     */
    private function pools(J6TakeoverCosts $facts, array $pools, array &$plans, array $wanted, array $joined): array
    {
        do {
            $sets = [];
            $stopped = false;
            foreach ($plans as $id => &$plan) if ($plan['blocks'] === []) {
                $own = [];
                $costs = array_keys(array_filter($plan['links'], static fn (array $row): bool => $row['state'] !== 'gone' && $row['final_cents'] > 0));
                foreach ($costs as $line) if (($pool = $facts->pool($line)) !== null) $own[] = $pool;
                if ($costs !== [] && $plan['unlinked'] !== [] && in_array($id, $joined, true)) {
                    $plan['joined'] = true;
                    if (!$facts->sameActivity([...$costs, ...$plan['unlinked']])) {
                        $plan['blocks'][] = ['reason' => 'joined_activities'];
                        $stopped = true;
                        continue;
                    }
                    $own = [array_values(array_unique([...$costs, ...$plan['unlinked'], ...array_merge(...$own)]))];
                }
                foreach ($own as $members) $sets[] = ['members' => $members, 'sources' => [$id]];
            }
            unset($plan);
            $out = [];
            foreach (self::merged($sets) as ['members' => $members, 'sources' => $owners]) {
                $ids = array_map(static fn (int $line): string => 'line:' . $line, $members);
                $held = array_map('strval', array_keys(array_filter($pools, static fn (array $pool, string $key): bool => str_starts_with($key, 'expense|') && array_intersect($pool['members'], $ids) !== [], ARRAY_FILTER_USE_BOTH)));
                if (count($held) > 1) {
                    foreach ($owners as $id) $plans[$id]['blocks'][] = ['reason' => 'costs_in_pools', 'pools' => $held];
                    $stopped = true;
                    continue;
                }
                $positive = array_filter($members, static fn (int $line): bool => $facts->amount($line) > 0);
                $out[] = ['key' => $held[0] ?? 'expense|line:' . min($positive), 'source_id' => min($owners), 'members' => $ids];
            }
        } while ($stopped);
        foreach ($wanted as $id => $pool) if ($plans[$id]['blocks'] === []) $out[] = ['key' => $pool['key'], 'source_id' => $id, 'members' => array_map(static fn (int $line): string => 'line:' . $line, $pool['members'])];
        $changed = [];
        foreach ($out as $pool) {
            $current = $pools[$pool['key']]['members'] ?? [];
            $added = array_values(array_diff($pool['members'], $current));
            if ($added === []) continue;
            sort($added, SORT_STRING);
            $members = [...$current, ...$added];
            sort($members, SORT_STRING);
            $changed[] = ['members' => $members, 'added' => $added] + $pool;
        }
        usort($changed, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
        return $changed;
    }

    /** @param list<array{members:list<int>,sources:list<int>}> $sets @return list<array{members:list<int>,sources:list<int>}> */
    private static function merged(array $sets): array
    {
        $out = $at = [];
        foreach ($sets as $n => $set) {
            foreach (array_unique(array_intersect_key($at, array_flip($set['members']))) as $other) {
                $set = ['members' => array_values(array_unique([...$out[$other]['members'], ...$set['members']])), 'sources' => array_values(array_unique([...$out[$other]['sources'], ...$set['sources']]))];
                unset($out[$other]);
            }
            $out[$n] = $set;
            foreach ($set['members'] as $member) $at[$member] = $n;
        }
        return array_values($out);
    }

    /**
     * Záporné řádky, které ani po převzetí nebudou v žádném fondu: J6 kvůli nim odmítne každé financování, sám ale hlásí jen první.
     *
     * @param array<string,array<string,mixed>> $pools @param list<array{members:list<string>}> $changed
     * @return array{count:int,rows:list<array<string,mixed>>}
     */
    private function corrections(J6DraftContext $context, array $pools, array $changed): array
    {
        $pooled = array_fill_keys(array_merge(...array_column($pools, 'members'), ...array_column($changed, 'members')), true);
        $read = $this->queries->sourceChunks($context);
        $found = [];
        for ($after = -1; $after !== null; $after = $page['next_cursor']) {
            $page = $read($after);
            foreach ($page['rows'] as $row) if (($row['amount_cents'] ?? 0) < 0 && in_array($row['kind'], ['revenue', 'expense'], true) && !isset($pooled[$row['id']])) $found[$row['id']] = $row;
        }
        $revenues = array_keys(array_filter($found, static fn (array $row): bool => $row['kind'] === 'revenue'));
        $decisions = $revenues === [] ? [] : $this->drafts->records($context->supplierId, $context->draftId, 'decision', array_map('strval', $revenues));
        $rows = array_values(array_filter($found, static fn (array $row): bool => NonprofitTaxRules::fundingCorrection($row, $decisions[$row['id']]['payload']['title'] ?? null)));
        return ['count' => count($rows), 'rows' => array_map(static fn (array $row): array => ['source_id' => $row['id'], 'kind' => $row['kind'], 'account_code' => $row['account_code'] ?? null, 'cents' => $row['amount_cents']], array_slice($rows, 0, self::LISTED))];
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
        $deductible = array_map(static fn (array $record): mixed => $record['payload']['deductible_cents'] ?? null,
            $rows === [] ? [] : $this->drafts->records($context->supplierId, $context->draftId, 'decision', array_map(static fn (int $line): string => 'line:' . $line, array_keys($rows))));
        return new J6TakeoverCosts($corrections, $rows, $deductible, $amounts, $coverage->outsideAssessment($context->supplierId, array_keys($all), $direct),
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
     * Krytí řádků a dokladů nad jejich částku: převzaté vazby, ostatní vazby konceptu, modul fondů a krytí mimo J6.
     *
     * @param array<string,int> $links vazby konceptu @param array<int,array<string,mixed>> $plans
     */
    private function coverage(J6TakeoverCosts $facts, array $links, array &$plans): void
    {
        $own = $uses = $owners = [];
        foreach ($plans as $id => $plan) if ($plan['blocks'] === []) foreach ($plan['links'] as $line => $row) {
            $own[$row['key']] = true;
            $uses[$line] = ($uses[$line] ?? 0) + $row['final_cents'];
            if ($row['state'] !== 'gone') $owners[$line][] = $id;
        }
        foreach (array_diff_key($links, $own) as $key => $cents) {
            $line = (int) substr((string) strrchr((string) $key, ':'), 1);
            $uses[$line] = ($uses[$line] ?? 0) + $cents;
        }
        foreach ($facts->overcovered($uses, array_keys($owners)) as $line => $block) foreach ($owners[$line] as $id) {
            if ($plans[$id]['whole']) {
                $plans[$id]['blocks'][] = ['line_id' => $line] + $block;
                continue;
            }
            $plans[$id]['skipped'][] = ['key' => 'line:' . $line, 'cents' => $plans[$id]['links'][$line]['cents']] + $block;
            unset($plans[$id]['links'][$line]);
        }
    }
}
