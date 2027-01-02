<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxPeriodRecordRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Fondy a vazby financování uložené k období (#402 bod 8). Navazují na rozhodnutí řádků ({@see J6PeriodRecordService}):
 * pořadí je rozhodnutí, fondy, vazby. Záznam platí, jen když sedí všechny opory, na kterých byl uložen (rozhodnutí členů,
 * u dřívějších let řádek potvrzeného posouzení); jinak čeká na potvrzení účetní. Částka vazby se nikdy nemění.
 *
 * Zápis nemá kurzor: každá dávka znovu rozřadí celý druh ({@see J6FundingPeriodPlan}) a provede další nehotovou část.
 * Přerušený zápis proto pokračuje tam, kde skončil. Fond se vždy zapisuje celý.
 */
final readonly class J6PeriodFundingService
{
    /** Fondů a vazeb v jedné dávce, členů nejvýš tolik, pokud nejde o jediný fond. */
    private const int BATCH = 500;
    /** Kolik důvodů a řádků náhledu nese odpověď; počet je vždy úplný. */
    private const int REASONS = 100;
    public const int ITEMS = 100;

    /** Třídy, po kterých je záznam konceptu v poslední uložené podobě; uložení s přepsáním k nim přidá {@see OVERWRITTEN}. */
    private const array SETTLED = ['save' => ['same', 'link', 'new'], 'apply' => ['same', 'link', 'write', 'update', 'replace']];
    private const array OVERWRITTEN = ['overwrite', 'new_with_overwrite'];
    /** Tyto třídy odpověď jen počítá. */
    private const array SILENT = ['same', 'new', 'write', 'link'];

    public function __construct(
        private NonprofitTaxDraftRepository $drafts,
        private NonprofitTaxPeriodRecordRepository $records,
        private J6PeriodRecordService $decisions,
        private J6PriorFundingRows $prior,
        private DimensionPeriodGuard $periods,
        private J6DraftGate $gate,
        private J6AssessmentDraftQueryService $queries,
        private J6SourceFilterScan $scan,
        private J6DraftSourceStaleness $staleness,
        private J6HttpCursor $cursors,
        private Connection $db,
    ) {}

    /**
     * Náhled, nic nezapisuje. Počítá se stavem po předchozích krocích téhož průchodu: rozhodnutí a fondy, které se teprve
     * uloží nebo použijí, bere jako hotové.
     *
     * @param 'pool'|'link' $kind
     * @param 'save'|'apply' $mode
     * @param ?string $key jen jeden záznam (z panelu Financování); předchozí kroky musí být hotové
     */
    public function plan(string $kind, string $mode, J6DraftContext $context, bool $replace, ?string $key = null, int $offset = 0): array
    {
        self::input($kind, $mode, $offset);
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $state = $this->gate->state($context->supplierId, $context->periodId, $draft, true, false, probeRules: false);
        $state['rules_changed'] ??= false;
        J6DraftAvailability::assert('group', $state);
        $this->staleness->assertCurrent($draft);
        $head = $this->records->head($context->supplierId, $context->periodId);
        $view = $this->evaluate($kind, $mode, $context, $draft, $replace, $key, $key === null, null, false);
        $this->queries->assertCurrent($context);
        return $this->response($context, $view, $mode, $replace, $offset, true) + ['revision' => $context->revision, 'head' => $head,
            'check' => $this->cursors->encode(self::binding($context), ['at' => time(), 'prior' => $view['prior'], 'unproven' => $view['unproven'], 'years' => $view['years']])];
    }

    /**
     * Zápis další dávky v jedné transakci; `remaining` = kolik zásahů ještě zbývá.
     *
     * @param 'pool'|'link' $kind
     * @param 'save'|'apply' $mode
     * @param bool $replace uložení: přepsat odlišné uložené; použití: nahradit odlišné ruční
     */
    public function write(string $kind, string $mode, J6DraftContext $context, bool $replace, int $expectedHead, string $check, ?string $key = null): array
    {
        self::input($kind, $mode, 0);
        $checked = $this->cursors->decode($check, self::binding($context));
        if (!is_array($checked) || !is_int($checked['at'] ?? null) || $checked['at'] > time() || time() - $checked['at'] > J6PeriodRecordService::CHECK_TTL_SECONDS) {
            throw self::expired();
        }
        return $this->transaction(function () use ($kind, $mode, $context, $replace, $expectedHead, $checked, $key): array {
            ['draft' => $draft] = $this->gate->enter('group', $context->supplierId, $context->periodId, $context->draftId, $context->actor,
                $context->revision, $context->sourceInputHash);
            $this->records->assertHead($context->supplierId, $context->periodId, $expectedHead);
            $view = $this->evaluate($kind, $mode, $context, $draft, $replace, $key, false, $checked, true);
            [$revision, $done] = $mode === 'save' ? $this->store($context, $draft, $view, $replace) : $this->copy($context, $view);
            return $this->response($context, $view, $mode, $replace, 0, false) + ['revision' => $revision, 'done' => $done,
                'remaining' => count(self::pending($view, $mode, $replace)) - $done,
                'head' => $this->records->head($context->supplierId, $context->periodId, true)];
        });
    }

    /**
     * Výpis změn od uložení před převzetím záznamu k úpravě: původní a dnešní částka, zaniklý řádek, jiné rozhodnutí,
     * u vazby i uznatelná část nákladu a čerpání, které ji kryje. Funguje i pro koncept bez doložené identity.
     */
    public function takePlan(J6DraftContext $context, int $recordId, int $offset = 0): array
    {
        if ($offset < 0) throw new \InvalidArgumentException('Period funding page is invalid.');
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $state = $this->gate->state($context->supplierId, $context->periodId, $draft, true, false, probeRules: false);
        $state['rules_changed'] ??= false;
        J6DraftAvailability::assert('group', $state);
        $this->staleness->assertCurrent($draft);
        $head = $this->records->head($context->supplierId, $context->periodId);
        $record = $this->funding($context, $recordId);
        $key = $record['record_key'];
        $isLink = $record['record_kind'] === 'link';
        $releases = $isLink ? $this->releases($context, $draft, [explode('|', $key)[1]]) : [];
        $pools = $isLink ? $this->linkPools($context, $record) : [];
        // U vazby i členové fondů, na kterých stojí: jejich změna ji zastaví také.
        $was = array_column(array_merge($record['row']['supports'], ...array_map(static fn (array $pool): array => $pool['row']['supports'], array_values(array_filter($pools)))), null, 'source_id');
        $ids = array_map('strval', array_keys($was));
        foreach ($releases as $lines) array_push($ids, ...$lines);
        $ids = array_values(array_unique($ids));
        $supports = $this->supports('apply', $context, $draft, $ids, false, false, null, false, false);
        $found = $this->classified($context, $draft, $ids, $supports);
        $changes = [];
        foreach ($ids as $id) {
            $before = $was[$id] ?? null;
            $now = $found[$id] ?? null;
            $state = match (true) {
                $before === null => 'added',
                // Důvod, proč rok neplatí, má přednost: jeho řádky se pak ani nečtou.
                $before['prior'] && $supports['lines'][$id]['reason'] !== null => $supports['lines'][$id]['reason'],
                $now === null => $supports['lines'][$id]['prior'] ? 'prior_missing' : 'vanished',
                $before['prior'] => ($before['support'][2] === $now['fact_hash'] ? null : 'changed'),
                $before['support'][2] !== $now['fact_hash'] => 'changed',
                $now['decision'] === null => 'undecided',
                $before['support'][1] !== $now['decision'] => 'differs',
                default => null,
            };
            if ($state !== null) $changes[] = ['source_id' => $id, 'reason' => $state, 'saved_cents' => $before['amount_cents'] ?? null, 'current_cents' => $now['amount_cents'] ?? null];
        }
        array_push($changes, ...array_map(static fn (array $reason): array => $reason + ['saved_cents' => null, 'current_cents' => null], $isLink
            ? array_map(static fn (string $pool): array => ['pool' => $pool, 'reason' => 'pool_cancelled'], array_map('strval', array_keys($pools, null, true))) : self::changedDrawdowns($record, $supports)));
        if ($isLink && $changes === [] && !hash_equals($record['fact_hash'], self::linkSupportHash(array_column($record['row']['supports'], 'support'), $record['row']['pools'], $pools))) {
            $changes[] = ['reason' => 'supports_changed', 'saved_cents' => null, 'current_cents' => null];
        }
        $page = array_slice($changes, $offset, self::ITEMS);
        $conflicts = $this->takeConflicts($context, $record);
        $this->queries->assertCurrent($context);
        return ['record' => J6PeriodRecordService::view($record), 'changes' => $page, 'change_count' => count($changes), 'entries' => $this->entries($context->supplierId, [['record_key' => $key, 'reasons' => $page, 'conflicts' => $conflicts]]),
            'conflicts' => $conflicts, 'replaces' => $this->takeReplaces($context, $record), 'revision' => $context->revision, 'head' => $head]
            + ($isLink ? ['cost' => ['saved' => array_intersect_key($record['row'], ['deductible_cents' => 1, 'released_cents' => 1]), 'current' => self::costOf($key, $releases, $found)]] : []);
    }

    /** Uložené fondy, na kterých vazba stojí; null = u období ho někdo zrušil. @return array<string,?array<string,mixed>> */
    private function linkPools(J6DraftContext $context, array $record): array
    {
        $keys = $record['row']['pools'];
        $saved = $keys === [] ? [] : $this->records->latest($context->supplierId, $context->periodId, $record['posture_key'], 'pool', $keys);
        $out = [];
        foreach ($keys as $key) $out[$key] = ($saved[$key]['state'] ?? null) === 'active' ? $saved[$key] : null;
        return $out;
    }

    /** Dřívější čerpání zdroje pod doloženou úpravou: opory členů jako při uložení, čerpání dnešní. @return list<array{reason:string}> */
    private static function changedDrawdowns(array $record, array $supports): array
    {
        if (!isset($record['payload']['payload']['prior_period_review'])) return [];
        $drawdowns = ($supports['drawdowns'])();
        if ($drawdowns === false) return [['reason' => 'prior_unproven']];
        $list = array_column($record['row']['supports'], 'support');
        foreach ($record['payload']['members'] as $member) array_push($list, ...($drawdowns[$member] ?? []));
        return hash_equals($record['fact_hash'], J6FundingPeriodPlan::supportHash($list)) ? [] : [['reason' => 'drawdowns_changed']];
    }

    /** Zapíše obsah uloženého záznamu do konceptu celý jako ruční kopii bez původu. @param bool $replace nahradit odlišný ruční záznam */
    public function take(J6DraftContext $context, int $recordId, bool $replace, int $expectedHead): array
    {
        return $this->transaction(function () use ($context, $recordId, $replace, $expectedHead): array {
            $this->gate->enter('group', $context->supplierId, $context->periodId, $context->draftId, $context->actor, $context->revision, $context->sourceInputHash);
            $this->records->assertHead($context->supplierId, $context->periodId, $expectedHead);
            $record = $this->funding($context, $recordId);
            if ($this->takeConflicts($context, $record) !== []) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_period_funding_conflict', 'Některý řádek fondu už je v konceptu v jiném fondu. Nejdřív ho z něj odeberte.', 409);
            }
            if (!$replace && $this->takeReplaces($context, $record)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_period_funding_manual', 'Koncept má na tomto místě vlastní ruční záznam. Potvrďte jeho nahrazení.', 409);
            }
            $draft = $this->drafts->copyPeriodRecords($context->supplierId, $context->draftId, $context->revision,
                [$record['record_kind'] => [$record['record_key'] => ['id' => null] + $record]], []);
            return ['revision' => $draft['revision_no'], 'head' => $expectedHead];
        });
    }

    /** Poslední verze fondu nebo vazby, i zrušená a pod jiným postavením. */
    private function funding(J6DraftContext $context, int $recordId): array
    {
        $record = $this->records->current($context->supplierId, $context->periodId, $recordId);
        if (!in_array($record['record_kind'], ['pool', 'link'], true)) throw new \InvalidArgumentException('Record is not a funding record.');
        return $record;
    }

    /** @return list<string> jiné fondy konceptu téhož druhu, které drží některého ze členů */
    private function takeConflicts(J6DraftContext $context, array $record): array
    {
        if ($record['record_kind'] === 'link') return [];
        $members = array_fill_keys($record['payload']['members'], true);
        $kind = strstr($record['record_key'], '|', true) . '|';
        $out = [];
        foreach ($this->draftPools($context) as $id => $pool) {
            if ($id !== $record['record_key'] && str_starts_with((string) $id, $kind) && array_intersect_key($members, array_flip($pool['members'])) !== []) $out[] = (string) $id;
        }
        return $out;
    }

    /** Nahradilo by převzetí odlišný ruční záznam konceptu? */
    private function takeReplaces(J6DraftContext $context, array $record): bool
    {
        $key = $record['record_key'];
        if ($record['record_kind'] === 'link') {
            $own = $this->drafts->records($context->supplierId, $context->draftId, 'link', [$key])[$key] ?? null;
            return $own !== null && $own['period_record_id'] === null && !hash_equals($record['record_hash'], $own['record_hash']);
        }
        $own = $this->draftPools($context)[$key] ?? null;
        return $own !== null && $own['origin'] === null && !hash_equals($record['record_hash'], J6FundingPeriodPlan::poolHash($key, $own['payload'], $own['members']));
    }

    /**
     * Uložené fondy a vazby, které koncept nepoužívá v dnešní platné podobě. Výpočet by je mlčky vynechal (náklad by zůstal
     * celý uznatelný), proto je potvrzení konceptu nechá výslovně odsouhlasit. Ručně odlišný záznam s týmž klíčem v seznamu není.
     *
     * Náhled i potvrzení počítají seznam touto metodou; platnost podkladů dřívějších let tu neověřuje, to dělá výpočet.
     *
     * @return array{count:int, hash:?string, rows:list<array<string,mixed>>}
     */
    public function missing(J6DraftContext $context, array $draft, bool $lock): array
    {
        $postures = $this->records->fundingPostures($context->supplierId, $context->periodId, $lock);
        if ($postures === []) return ['count' => 0, 'hash' => null, 'rows' => []];
        $posture = J6DraftRestorePlanner::posture($draft['header']);
        $today = ($posture['identity'] ?? '') === '' ? null : $posture['key'];
        $views = [];
        if ($today !== null) {
            $link = $this->evaluate('link', 'apply', $context, $draft, false, null, false, ['prior' => null, 'unproven' => []], $lock);
            $views = ['pool' => $link['pool_view'], 'link' => $link];
        } else {
            $views = ['pool' => ['draft' => $this->draftPools($context), 'saved' => []], 'link' => ['draft' => $this->draftLinks($context), 'saved' => []]];
        }
        $rows = [];
        foreach ($views as $kind => $view) {
            foreach ($view['draft'] + $view['saved'] as $id => $_) {
                $own = $view['draft'][$id] ?? null;
                $saved = $view['saved'][$id] ?? null;
                $active = ($saved['state'] ?? null) === 'active';
                $reason = match (true) {
                    $own === null => $active ? 'missing' : null,
                    $own['origin'] !== null && (!$active || $own['origin'] !== $saved['id']) => 'outdated',
                    $active && hash_equals($saved['record_hash'], $view['mine'][$id]['record_hash']) && !in_array($view['classes'][$id]['class'], ['same', 'link'], true) => 'support',
                    default => null,
                };
                if ($reason !== null) $rows[] = ['record_kind' => $kind, 'record_key' => (string) $id, 'reason' => $reason, 'saved' => $saved, 'origin' => $own['origin'] ?? null,
                    'draft_hash' => $own === null ? null : ($view['mine'][$id]['record_hash'] ?? null), 'reasons' => $view['notes'][$id] ?? []];
            }
            foreach ($postures as $other) {
                if ($other === $today) continue;
                foreach (self::active($this->records->all($context->supplierId, $context->periodId, $other, $kind, $lock)) as $id => $saved) {
                    if (isset($view['draft'][$id]) || ($view['saved'][$id]['state'] ?? null) === 'active') continue;
                    $rows[] = ['record_kind' => $kind, 'record_key' => (string) $id, 'reason' => 'other_posture', 'saved' => $saved, 'origin' => null, 'draft_hash' => null, 'reasons' => []];
                }
            }
        }
        if ($rows === []) return ['count' => 0, 'hash' => null, 'rows' => []];
        $identity = array_map(static fn (array $row): array => [$row['record_kind'], $row['record_key'], $row['saved']['posture_key'] ?? $today, $row['origin'], $row['saved']['id'] ?? null,
            $row['reason'], $row['draft_hash']], $rows);
        usort($identity, static fn (array $a, array $b): int => NonprofitTaxRules::canonicalJson($a) <=> NonprofitTaxRules::canonicalJson($b));
        return ['count' => count($rows), 'hash' => NonprofitTaxRules::hash(['domain' => 'J6PERIOD.missing', 'rows' => $identity]), 'rows' => $rows];
    }

    /**
     * Stránka seznamu {@see missing()} pro odpověď; `head` potřebuje zrušení uloženého záznamu přímo ze seznamu. `settles` říká,
     * že záznam, jehož opory teď nesedí, vyřeší použití uložených s celým konceptem (bez nahrazení ručních).
     */
    public function missingPage(J6DraftContext $context, array $draft, array $missing, int $offset): array
    {
        $listed = array_slice($missing['rows'], $offset, self::ITEMS);
        $after = [];
        if (array_filter($listed, static fn (array $row): bool => $row['reasons'] !== []) !== []) {
            $view = $this->evaluate('link', 'apply', $context, $draft, false, null, true, ['prior' => null, 'unproven' => []], false);
            $after = ['pool' => $view['pool_view']['classes'], 'link' => $view['classes']];
        }
        $shown = $this->savedViews($context, array_column($listed, 'saved'), true);
        $rows = array_map(static fn (array $row): array => ['record_kind' => $row['record_kind'], 'record_key' => $row['record_key'], 'reason' => $row['reason'],
            'reasons' => array_slice($row['reasons'], 0, self::REASONS), 'reason_count' => count($row['reasons']),
            'settles' => $row['reasons'] !== [] && in_array($after[$row['record_kind']][$row['record_key']]['class'] ?? null, self::SETTLED['apply'], true),
            'saved' => $row['saved'] === null ? null : $shown[$row['saved']['id']]], $listed);
        return ['count' => $missing['count'], 'hash' => $missing['hash'], 'rows' => $rows, 'entries' => $this->entries($context->supplierId, $rows),
            'next' => $offset + self::ITEMS < $missing['count'] ? $offset + self::ITEMS : null, 'head' => $this->records->head($context->supplierId, $context->periodId)];
    }

    /**
     * Stav fondů nebo vazeb jedné stránky konceptu proti období: `none` jen v konceptu, `same` převzatý v poslední verzi,
     * `outdated` převzatý ve starší nebo zrušené verzi, `equal` ruční se stejným obsahem, `differs` ruční odlišný,
     * `cancelled` ruční, uložený někdo zrušil. Platnost opor neříká, tu vypisuje {@see missing()}.
     *
     * @param list<array<string,mixed>> $rows řádky stránky {@see NonprofitTaxDraftRepository::fundingPoolPage()} nebo fundingLinkPage()
     * @return array<string,string> podle klíče záznamu
     */
    public function pageStates(J6DraftContext $context, array $draft, string $kind, array $rows): array
    {
        $own = [];
        foreach ($rows as $row) $own[$kind === 'pool' ? $row['pool_kind'] . '|' . $row['anchor'] : $row['source_id'] . '|' . $row['cost_id']] = $row;
        $posture = J6DraftRestorePlanner::posture($draft['header']);
        if ($own === [] || ($posture['identity'] ?? '') === '') return array_fill_keys(array_keys($own), 'none');
        $keys = array_map('strval', array_keys($own));
        $saved = $this->records->latest($context->supplierId, $context->periodId, $posture['key'], $kind, $keys);
        $members = $kind === 'pool' && $saved !== [] ? $this->drafts->poolMembers($context->supplierId, $context->draftId, array_map('strval', array_keys($saved))) : [];
        $out = [];
        foreach ($own as $key => $row) {
            $theirs = $saved[$key] ?? null;
            $active = ($theirs['state'] ?? null) === 'active';
            $out[$key] = match (true) {
                $row['period_record_id'] !== null => $active && $row['period_record_id'] === $theirs['id'] ? 'same' : 'outdated',
                $theirs === null => 'none',
                !$active => 'cancelled',
                hash_equals($theirs['record_hash'], $kind === 'pool' ? J6FundingPeriodPlan::poolHash((string) $key, $row['payload'], $members[$key]) : $row['record_hash']) => 'equal',
                default => 'differs',
            };
        }
        return $out;
    }

    /** Uložené záznamy stránky pro odpověď. @param list<?array> $records @return array<int,array<string,mixed>> podle id */
    private function savedViews(J6DraftContext $context, array $records, bool $dependents): array
    {
        $records = array_values(array_filter($records));
        return array_column($dependents ? $this->decisions->views($context->supplierId, $context->periodId, $records) : array_map(J6PeriodRecordService::view(...), $records), null, 'id');
    }

    /** Doklady řádků, o kterých odpověď mluví. @return array<string,array{document_no:?string, description:?string}> */
    public function entries(int $supplierId, array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            foreach ([$item['record_key'], ...($item['conflicts'] ?? [])] as $key) foreach (explode('|', $key) as $part) if (str_starts_with($part, 'line:')) $ids[$part] = true;
            foreach ($item['reasons'] ?? [] as $reason) {
                if (isset($reason['source_id'])) $ids[$reason['source_id']] = true;
                if (isset($reason['pool'])) $ids[explode('|', $reason['pool'])[1]] = true;
            }
        }
        return $this->decisions->entries($supplierId, array_map('strval', array_keys($ids)));
    }

    /**
     * Rozřazení všech záznamů druhu i s oporami.
     *
     * @param bool $assumed počítat s výsledkem předchozích kroků, které se teprve provedou
     * @param ?array{prior:?string, unproven:list<int>, years?:list<int>} $checked dřívější roky ověřené náhledem (`prior` null = bez ověření); null = ověřit teď
     */
    private function evaluate(string $kind, string $mode, J6DraftContext $context, array $draft, bool $replace, ?string $key, bool $assumed, ?array $checked, bool $lock): array
    {
        $posture = J6PeriodRecordService::posture($draft['header']);
        $pools = $this->draftPools($context);
        $savedPools = $this->records->all($context->supplierId, $context->periodId, $posture, 'pool', $lock);
        $links = $kind === 'link' ? $this->draftLinks($context) : [];
        $savedLinks = $kind === 'link' ? $this->records->all($context->supplierId, $context->periodId, $posture, 'link', $lock) : [];

        // Řádky, na kterých záznamy stojí: při uložení podle konceptu, při použití podle uložených.
        $members = [];
        foreach ($mode === 'save' ? $pools : self::active($savedPools) as $pool) array_push($members, ...($pool['members'] ?? $pool['payload']['members']));
        $ends = $costs = [];
        foreach (array_keys($mode === 'save' ? $links : self::active($savedLinks)) as $link) {
            [$source, $cost] = explode('|', (string) $link);
            array_push($ends, $source, $cost);
            $costs[$cost] = true;
        }
        $releases = $kind === 'link' ? $this->releases($context, $draft, array_map('strval', array_keys($costs))) : [];
        foreach ($releases as $lines) array_push($ends, ...$lines);
        $supports = $this->supports($mode, $context, $draft, array_values(array_unique([...$members, ...$ends])), $assumed, $replace, $checked, $lock);

        $mine = $theirs = $notes = [];
        foreach ($pools as $id => $pool) {
            $mine[$id] = ['record_hash' => J6FundingPeriodPlan::poolHash((string) $id, $pool['payload'], $pool['members']), 'origin' => $pool['origin'], 'members' => $pool['members']];
            if ($mode !== 'save') continue;
            [$hash, $reasons] = $this->poolSupport($pool['payload'], $pool['members'], $supports);
            $mine[$id]['fact_hash'] = $hash;
            $same = ($savedPools[$id]['state'] ?? null) === 'active' && $hash !== null && hash_equals($savedPools[$id]['record_hash'], $mine[$id]['record_hash'])
                && hash_equals($savedPools[$id]['fact_hash'], $hash);
            $mine[$id]['error'] = $reasons !== [] ? self::unsettled() : ($same ? null : true); // true = složení se teprve posoudí
            $notes[$id] = $reasons;
        }
        if ($mode === 'save') $this->checkCompositions($context, $draft, $pools, $mine, $supports);
        foreach ($savedPools as $id => $record) {
            $theirs[$id] = self::savedRow($record, $record['payload']['members']);
            if ($mode !== 'apply' || $record['state'] !== 'active') continue;
            [$hash, $reasons] = $this->poolSupport($record['payload']['payload'], $record['payload']['members'], $supports);
            $theirs[$id]['fits'] = $hash !== null && hash_equals($record['fact_hash'], $hash);
            $notes[$id] = $theirs[$id]['fits'] || $reasons !== [] ? $reasons : self::changedSupports($record, $supports);
        }
        $classes = $this->classify($mode, $mine, $theirs, $replace, $kind === 'pool' ? $key : null);
        $base = ['prior' => $supports['prior'], 'unproven' => $supports['unproven'], 'years' => $supports['years'], 'supports' => $supports];
        $view = $base + ['kind' => 'pool', 'classes' => $classes, 'mine' => $mine, 'draft' => $pools, 'saved' => $savedPools, 'notes' => $notes];
        if ($kind === 'pool') return $view;

        $settled = [];
        foreach ($pools + $savedPools as $id => $_) {
            $settled[$id] = in_array($classes[$id]['class'] ?? null, $assumed ? [...self::SETTLED[$mode], ...($mode === 'save' && $replace ? self::OVERWRITTEN : [])] : ($mode === 'save' ? ['same'] : ['same', 'link']), true);
        }
        return $base + ['kind' => 'link', 'pool_view' => $view] + $this->evaluateLinks($mode, $links, $savedLinks, $mode === 'save' ? $mine : $theirs, $settled, $releases, $supports, $replace, $key);
    }

    private static function linkSupportHash(array $lines, array $poolKeys, array $pools): string
    {
        foreach ($poolKeys as $pool) {
            $lines[] = ['pool', $pool, $pools[$pool]['fact_hash'] ?? null];
        }
        return J6FundingPeriodPlan::supportHash($lines);
    }

    /** Vazby stojí na zdroji, nákladu, čerpáních modulu fondů na týž náklad (mění uznatelnou část) a na fondech obou konců. */
    private function evaluateLinks(string $mode, array $links, array $saved, array $pools, array $settled, array $releases, array $supports, bool $replace, ?string $key): array
    {
        $holders = [];
        if ($mode === 'save') {
            foreach ($pools as $id => $pool) foreach ($pool['members'] as $member) $holders[strstr((string) $id, '|', true) . '|' . $member][] = (string) $id;
        }
        $mine = $theirs = $notes = $lists = [];
        $support = static function (string $id, array $poolKeys) use ($releases, $supports, $pools): array {
            [$source, $cost] = explode('|', $id);
            $list = $reasons = [];
            foreach (array_unique([$source, $cost, ...($releases[$cost] ?? [])]) as $line) {
                $item = $supports['lines'][$line];
                if ($item['support'] === null) $reasons[] = ['source_id' => $line, 'reason' => $item['reason']];
                else $list[] = $item['support'];
            }
            return [$reasons === [] ? self::linkSupportHash($list, $poolKeys, $pools) : null, $reasons];
        };
        foreach ($links as $id => $link) {
            $mine[$id] = ['record_hash' => $link['record_hash'], 'origin' => $link['origin']];
            if ($mode !== 'save') continue;
            [$source, $cost] = explode('|', (string) $id);
            $poolKeys = array_values(array_unique([...($holders['revenue|' . $source] ?? []), ...($holders['expense|' . $cost] ?? [])]));
            sort($poolKeys, SORT_STRING);
            [$hash, $reasons] = $support((string) $id, $poolKeys);
            foreach ($poolKeys as $pool) if (!($settled[$pool] ?? false)) $reasons[] = ['pool' => $pool, 'reason' => 'pool_unsaved'];
            $sourcePools = $holders['revenue|' . $source] ?? [];
            if ($sourcePools !== [] && !in_array('revenue|' . $source, $sourcePools, true)) $reasons[] = ['source_id' => $source, 'reason' => 'not_anchor'];
            if ($sourcePools === [] && ($supports['lines'][$source]['prior'] ?? false)) $reasons[] = ['source_id' => $source, 'reason' => 'prior_without_pool'];
            $mine[$id] += ['fact_hash' => $hash, 'error' => $reasons === [] ? null : self::unsettled()];
            $notes[$id] = $reasons;
            $lists[$id] = $poolKeys;
        }
        foreach ($saved as $id => $record) {
            $theirs[$id] = self::savedRow($record);
            if ($mode !== 'apply' || $record['state'] !== 'active') continue;
            // Fond, který vznikl až po uložení vazby, použití nebrání; proto se porovnává s fondy, na kterých stála.
            [$hash, $reasons] = $support((string) $id, $record['row']['pools']);
            foreach ($record['row']['pools'] as $pool) if (!($settled[$pool] ?? false)) $reasons[] = ['pool' => $pool, 'reason' => 'pool_missing'];
            $theirs[$id]['fits'] = $reasons === [] && hash_equals($record['fact_hash'], (string) $hash);
            $notes[$id] = $theirs[$id]['fits'] || $reasons !== [] ? $reasons : self::changedSupports($record, $supports);
        }
        return ['classes' => $this->classify($mode, $mine, $theirs, $replace, $key), 'mine' => $mine, 'draft' => $links, 'saved' => $saved,
            'notes' => $notes, 'link_pools' => $lists, 'releases' => $releases];
    }

    /** Rozřazení; s $key jen jednoho záznamu proti ostatním tak, jak jsou. */
    private function classify(string $mode, array $mine, array $saved, bool $replace, ?string $key): array
    {
        if ($key === null) return $mode === 'save' ? J6FundingPeriodPlan::save($mine, $saved) : J6FundingPeriodPlan::apply($mine, $saved, $replace);
        if ($mode === 'save') {
            $classes = J6FundingPeriodPlan::save(array_intersect_key($mine, [$key => 1]), $saved);
        } else {
            // Ostatní fondy konceptu zůstanou a ostatní uložené se nezapisují; střet s oběma ale platí.
            foreach ($mine as $id => &$own) if ($id !== $key) $own['origin'] = null;
            unset($own);
            foreach ($saved as $id => &$record) if ($id !== $key) $record['fits'] = false;
            unset($record);
            $classes = J6FundingPeriodPlan::apply($mine, $saved, $replace);
            // Jeden záznam se použitím z konceptu neodebere, i když jeho opory nesedí: nápravou jsou často jen rozhodnutí členů,
            // která tento krok nepoužívá. Odebere se jen zrušený. Do té doby ho vypisuje seznam nepoužitých.
            $kept = ['confirm_removed' => 'confirm', 'conflict_removed' => 'conflict'][$classes[$key]['class'] ?? ''] ?? null;
            if ($kept !== null) $classes[$key]['class'] = $kept;
        }
        return array_intersect_key($classes, [$key => 1]);
    }

    /**
     * Opory řádků: rozhodnutí uložené k období, u dřívějších let řádek posledního potvrzeného posouzení.
     *
     * @return array{lines:array<string,array{support:?list<string>, reason:?string, record:?int, prior:bool, row?:array}>, drawdowns:\Closure, prior:string, unproven:list<int>, years:list<int>}
     */
    private function supports(string $mode, J6DraftContext $context, array $draft, array $ids, bool $assumed, bool $replace, ?array $checked, bool $lock, bool $settle = true): array
    {
        $periods = $this->prior->periods($context->supplierId, $ids);
        $heads = $this->prior->heads($context->supplierId, $context->periodId, $lock);
        $digest = J6PriorFundingRows::digest($heads);
        if (($checked['prior'] ?? null) !== null && !hash_equals($checked['prior'], $digest)) throw self::expired();
        $current = $earlier = $lines = [];
        foreach ($ids as $id) {
            $period = $periods[$id] ?? null;
            if ($period === $context->periodId) $current[] = $id;
            elseif ($period !== null && isset($heads[$period])) $earlier[$id] = $period;
            else $lines[$id] = ['support' => null, 'reason' => $period === null ? 'vanished' : 'prior_unconfirmed', 'record' => null, 'prior' => $period !== null];
        }
        // Převzetí k úpravě uložená rozhodnutí nečte: koncept bez doložené identity je používat nemůže, a přesto převzít smí.
        if (!$settle) foreach ($current as $id) $lines[$id] = ['support' => null, 'reason' => null, 'record' => null, 'prior' => false];
        else foreach ($this->decisions->settle($mode, $context, $draft, $current, $assumed, $replace, $lock) as $id => $item) $lines[$id] = $item + ['prior' => false];
        $years = array_values(array_unique(array_values($earlier)));
        // Token jiného druhu nebo jiného obsahu konceptu nemusel ověřit všechny roky, na kterých zápis stojí.
        if (($checked['prior'] ?? null) !== null && array_diff($years, $checked['years'] ?? []) !== []) throw self::expired();
        $unproven = ($checked['prior'] ?? null) !== null ? $checked['unproven'] : $this->prior->unproven($heads, $years, verifyLedger: $checked === null);
        // Neplatný rok se už nečte: starší formát posouzení by místo důvodu u fondu skončil chybou celého náhledu.
        $rows = $this->prior->rows($heads, array_filter($earlier, static fn (int $period): bool => !in_array($period, $unproven, true)));
        foreach ($earlier as $id => $period) {
            $row = $rows[$id] ?? null;
            $reason = match (true) { $heads[$period]['status'] !== 'confirmed' => 'prior_unconfirmed', in_array($period, $unproven, true) => 'prior_unproven', $row === null => 'prior_missing', default => null };
            $lines[$id] = ['support' => $reason === null ? [$id, 'prior', $row['fact_hash']] : null, 'reason' => $reason, 'record' => null, 'prior' => true, 'row' => $row['row'] ?? null];
        }
        $memo = null;
        // Čerpání dřívějších let čte jen fond s doloženou úpravou; pro všechny takové fondy najednou.
        $drawdowns = function () use (&$memo, $heads, $ids): array|false {
            try {
                return $memo ??= $this->prior->drawdowns($heads, $ids);
            } catch (NonprofitTaxAssessmentException) {
                return $memo = false; // Rok ve starším formátu posouzení: čerpání nejde ověřit, fond tedy nestojí na doloženém stavu.
            }
        };
        return ['lines' => $lines, 'drawdowns' => $drawdowns, 'prior' => $digest, 'unproven' => $unproven, 'years' => $years];
    }

    /** @return array{0:?string, 1:list<array<string,string>>} otisk opor fondu a důvody, proč nesedí */
    private function poolSupport(array $payload, array $members, array $supports): array
    {
        $list = $reasons = [];
        foreach ($members as $member) {
            $item = $supports['lines'][$member];
            if ($item['support'] === null) $reasons[] = ['source_id' => $member, 'reason' => $item['reason']];
            else $list[] = $item['support'];
        }
        if ($reasons !== []) return [null, $reasons];
        // Částku doložené úpravy výpočet proti schodku neověřuje, zastaralá by se použila mlčky.
        if (isset($payload['prior_period_review'])) {
            $drawdowns = ($supports['drawdowns'])();
            if ($drawdowns === false) return [null, [['reason' => 'prior_unproven']]];
            foreach ($members as $member) array_push($list, ...($drawdowns[$member] ?? []));
        }
        return [J6FundingPeriodPlan::supportHash($list), []];
    }

    /** Opory, které jsou vyřízené, ale jinak než při uložení. */
    private static function changedSupports(array $record, array $supports): array
    {
        $out = [];
        foreach ($record['row']['supports'] as $saved) {
            $now = $supports['lines'][$saved['source_id']]['support'] ?? null;
            if ($now !== null && $now !== $saved['support']) $out[] = ['source_id' => $saved['source_id'], 'reason' => 'changed'];
        }
        return $out === [] ? [['reason' => 'supports_changed']] : $out;
    }

    /**
     * Složení fondů, které se mají uložit, podle pravidel výpočtu ({@see J6FundingResolver::assertPoolComposition()}).
     * Shodné s uloženým se znovu neposuzují: jejich členové se nezměnili.
     */
    private function checkCompositions(J6DraftContext $context, array $draft, array $pools, array &$mine, array $supports): void
    {
        $open = array_filter($mine, static fn (array $own): bool => ($own['error'] ?? null) === true);
        if ($open === []) return;
        $ids = [];
        foreach ($open as $own) array_push($ids, ...$own['members']);
        $found = $this->classified($context, $draft, $ids, $supports);
        foreach ($open as $id => $own) {
            try {
                NonprofitTaxRules::evidence($pools[$id]['payload']['evidence'] ?? null);
                $rows = [];
                foreach ($own['members'] as $member) $rows[$member] = $found[$member]['row'] ?? throw $found[$member]['error'];
                [$summary, $regimes] = self::composition((string) $id, $rows);
                J6FundingResolver::assertPoolComposition($summary);
                J6FundingResolver::assertPoolRegimes($regimes);
                $mine[$id]['error'] = null;
            } catch (NonprofitTaxAssessmentException $refused) {
                $mine[$id]['error'] = ['code' => $refused->errorCode, 'field' => $refused->field, 'message' => $refused->getMessage()];
            }
        }
    }

    /**
     * Zařazené řádky podle rozhodnutí konceptu; `amount_cents` má i řádek, který zařadit nejde. Zaniklý řádek v mapě chybí,
     * řádek z dřívějška se bere z výsledku jeho roku.
     *
     * @param list<string> $ids
     * @return array<string,array{row:?array<string,mixed>, amount_cents:int, fact_hash:string, decision:?string, error:?NonprofitTaxAssessmentException}>
     */
    private function classified(J6DraftContext $context, array $draft, array $ids, array $supports): array
    {
        $out = $lines = [];
        foreach (array_unique($ids) as $id) {
            if (!$supports['lines'][$id]['prior']) $lines[(int) substr($id, 5)] = $id;
            elseif (($row = $supports['lines'][$id]['row'] ?? null) !== null) {
                $out[$id] = ['row' => $row, 'amount_cents' => $row['amount_cents'], 'fact_hash' => (string) ($supports['lines'][$id]['support'][2] ?? ''), 'decision' => 'prior', 'error' => null];
            }
        }
        if ($lines === []) return $out;
        $found = $this->scan->rowsByLine($this->queries->sourceChunks($context), $context->supplierId, $draft['source_manifest_id'], array_keys($lines));
        $decided = $this->drafts->records($context->supplierId, $context->draftId, 'decision', array_values($lines));
        $kinds = [];
        foreach ($found as $item) if (isset($item['row']['activity_kind_id'])) $kinds[(string) $item['row']['activity_kind_id']] = true;
        $activities = $this->drafts->records($context->supplierId, $context->draftId, 'activity', array_map('strval', array_keys($kinds)));
        $rules = J6DraftRestorePlanner::posture($draft['header']);
        foreach ($found as $line => $item) {
            $id = $lines[$line];
            $row = $error = null;
            try {
                if (isset($decided[$id])) $row = J6AuthoritativeCalculator::classifyRow($item['row'], $decided[$id]['payload'], $rules['profile'], $rules['manual'],
                    $rules['asserted'], static fn (string $kind): ?array => $activities[$kind]['payload'] ?? null);
            } catch (NonprofitTaxAssessmentException $refused) {
                $error = $refused;
            }
            $out[$id] = ['row' => $row, 'amount_cents' => $item['row']['amount_cents'], 'fact_hash' => J6SourceFactProjection::hash($item['row']),
                'decision' => $decided[$id]['record_hash'] ?? null, 'error' => $error];
        }
        return $out;
    }

    /**
     * Souhrn členů fondu ve tvaru, jaký výpočet skládá v databázi ({@see J6FundingResolver::declaredPools()}), a počet režimů.
     * Zúčtování s přijetím v ročním testu má před výpočtem jen zástupný režim, proto se nepočítá; rozhodne náhled výpočtu.
     *
     * @param array<string,array<string,mixed>> $rows zařazené řádky členů
     * @return array{0:array<string,mixed>, 1:int}
     */
    public static function composition(string $key, array $rows): array
    {
        [$kind, $anchor] = explode('|', $key);
        $revenue = $kind === 'revenue';
        $activities = $titles = $regimes = [];
        $unowned = $eligible = $negative = 0;
        foreach ($rows as $row) {
            if ($row['amount_cents'] < 0) $negative++;
            $title = $row['decision']['title'] ?? null;
            $activities[(string) ($row['activity_kind_id'] ?? '')] = true;
            if ($revenue && $title !== null) $titles[(string) $title] = true;
            if ($revenue && !NonprofitTaxRules::fundingSourceOwned($row)) $unowned++;
            if ($revenue ? $row['kind'] === 'revenue' && in_array($title, NonprofitTaxRules::FUNDING_SOURCE_TITLES, true) : $row['kind'] === 'expense') $eligible++;
            if ($revenue && J6AuthoritativeCalculator::receiptTestReference($row, $row['decision']) === null) $regimes[(string) $row['classification']['regime']] = true;
        }
        $count = count($rows);
        $anchored = isset($rows[$anchor]);
        return [['pool_kind' => $kind, 'member_count' => $count, 'source_count' => $count, 'current_count' => $count, 'unowned_count' => $unowned,
            'anchor_count' => $anchored ? 1 : 0, 'valid_anchor_count' => $anchored && $rows[$anchor]['amount_cents'] > 0 ? 1 : 0, 'negative_count' => $negative,
            'eligible_count' => $eligible, 'activity_count' => count($activities), 'title_count' => count($titles)], count($regimes)];
    }

    /**
     * Řádky čerpání modulu fondů na zadané náklady ve snímku konceptu, i storna (náklad nese původní událost).
     *
     * @param list<string> $costs
     * @return array<string,list<string>> náklad => řádky výnosu
     */
    public function releases(J6DraftContext $context, array $draft, array $costs): array
    {
        $lines = array_map(static fn (string $cost): int => (int) substr($cost, 5), $costs);
        $entries = J6InBatch::fetchAll($this->db->pdo(), 'SELECT entry_id FROM nonprofit_capital_events WHERE supplier_id=? AND cost_line_id IN ({in})',
            [$context->supplierId], $lines, [], \PDO::FETCH_COLUMN);
        array_push($entries, ...J6InBatch::fetchAll($this->db->pdo(), 'SELECT ev.entry_id FROM nonprofit_capital_events o
            JOIN nonprofit_capital_events ev ON ev.supplier_id=o.supplier_id AND ev.original_id=o.id WHERE o.supplier_id=? AND o.cost_line_id IN ({in})',
            [$context->supplierId], $lines, [], \PDO::FETCH_COLUMN));
        if ($entries === []) return [];
        $candidates = J6InBatch::fetchAll($this->db->pdo(), 'SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id IN ({in})',
            [$context->supplierId], array_filter($entries), [], \PDO::FETCH_COLUMN);
        $out = [];
        foreach ($this->scan->rowsByLine($this->queries->sourceChunks($context), $context->supplierId, $draft['source_manifest_id'], array_map('intval', $candidates)) as $item) {
            $cost = $item['row']['fund_release']['cost_line_id'] ?? null;
            if ($cost !== null) $out['line:' . $cost][] = (string) $item['row']['id'];
        }
        return $out;
    }

    /** Zapíše další dávku k období a konceptu připíše původ; obsah ani revize konceptu se nemění. @return array{0:int, 1:int} */
    private function store(J6DraftContext $context, array $draft, array $view, bool $replace): array
    {
        $posture = J6PeriodRecordService::posture($draft['header']);
        $origins = [];
        $batch = $this->batch($view, 'save', $replace);
        $lines = [];
        foreach ($batch as $id) if ($view['classes'][$id]['class'] !== 'link') array_push($lines, ...self::linesOf($view, $id));
        $found = $this->classified($context, $draft, $lines, $view['supports']);
        foreach ($batch as $id) {
            $previous = $view['saved'][$id] ?? null;
            if ($view['classes'][$id]['class'] === 'link') {
                $origins[$id] = $previous['id'];
                continue;
            }
            $own = $view['draft'][$id];
            $origins[$id] = $this->records->append($context->supplierId, $context->periodId, $posture, $view['kind'], (string) $id,
                ['payload' => $view['kind'] === 'pool' ? ['payload' => $own['payload'], 'members' => $own['members']] : $own['payload'],
                    'record_hash' => $view['mine'][$id]['record_hash'], 'fact_hash' => $view['mine'][$id]['fact_hash'], 'row' => self::row($view, $id, $found)],
                $previous, $context->actor);
        }
        $this->drafts->linkPeriodRecords($context->supplierId, $context->draftId, $view['kind'], $origins);
        return [$context->revision, count($origins)];
    }

    /** Řádky, na kterých ukládaný záznam stojí. @return list<string> */
    private static function linesOf(array $view, string $id): array
    {
        if ($view['kind'] === 'pool') return $view['draft'][$id]['members'];
        [$source, $cost] = explode('|', $id);
        return array_values(array_unique([$source, $cost, ...($view['releases'][$cost] ?? [])]));
    }

    /** Opory a částky uloženého záznamu pro výpis změn; popis dokladu ani řádku se neukládá, čte se živě. */
    private static function row(array $view, string $id, array $found): array
    {
        $supports = [];
        $sum = 0;
        foreach (self::linesOf($view, $id) as $line) {
            $item = $view['supports']['lines'][$line];
            $sum += $amount = $found[$line]['amount_cents'];
            $supports[] = ['source_id' => $line, 'support' => $item['support'], 'record' => $item['record'], 'prior' => $item['prior'], 'amount_cents' => $amount];
        }
        if ($view['kind'] === 'pool') return ['supports' => $supports, 'member_count' => count($supports), 'net_cents' => $sum];
        return ['supports' => $supports, 'pools' => $view['link_pools'][$id]] + self::costOf($id, $view['releases'], $found);
    }

    /** Uznatelná část nákladu vazby před financováním a čerpání modulu fondů, které ji už kryje. */
    private static function costOf(string $id, array $releases, array $found): array
    {
        $cost = explode('|', $id)[1];
        $released = 0;
        foreach ($releases[$cost] ?? [] as $line) $released += $found[$line]['amount_cents'] ?? 0;
        return ['deductible_cents' => $found[$cost]['row']['deductible_cents'] ?? null, 'released_cents' => $released];
    }

    /** Další dávka do konceptu: u fondů nejdřív všechno, co odchází, teprve potom nové fondy, každý celý. @return array{0:int, 1:int} */
    private function copy(J6DraftContext $context, array $view): array
    {
        $deletes = $leaving = [];
        foreach ($view['classes'] as $id => $item) {
            $effect = J6FundingPeriodPlan::EFFECTS['apply'][$item['class']];
            if ($effect === 'delete') $deletes[] = (string) $id;
            elseif ($effect === 'write' && $view['kind'] === 'pool' && isset($view['draft'][$id])) $leaving[] = (string) $id;
        }
        $kind = $view['kind'];
        if ($deletes !== [] || $leaving !== []) {
            $batch = array_slice([...$deletes, ...$leaving], 0, self::BATCH);
            // Odebrání fondu, který se teprve nahradí, není hotový zásah: čeká na něj zápis v další dávce.
            return [$this->drafts->copyPeriodRecords($context->supplierId, $context->draftId, $context->revision, [], [$kind => $batch])['revision_no'],
                count(array_intersect($batch, $deletes))];
        }
        $writes = $links = [];
        foreach ($this->batch($view, 'apply', true) as $id) {
            if ($view['classes'][$id]['class'] === 'link') $links[$id] = $view['saved'][$id]['id'];
            else $writes[$id] = $view['saved'][$id];
        }
        $revision = $context->revision;
        if ($writes !== []) $revision = $this->drafts->copyPeriodRecords($context->supplierId, $context->draftId, $context->revision, [$kind => $writes], [])['revision_no'];
        $this->drafts->linkPeriodRecords($context->supplierId, $context->draftId, $kind, $links);
        return [$revision, count($writes) + count($links)];
    }

    /** Zásahy, které zápis s touto volbou provede. @return list<string> */
    private static function pending(array $view, string $mode, bool $replace): array
    {
        $out = [];
        foreach ($view['classes'] as $id => $item) {
            $effect = J6FundingPeriodPlan::EFFECTS[$mode][$item['class']];
            if ($effect === 'choice' ? $replace : $effect !== null) $out[] = (string) $id;
        }
        return $out;
    }

    /** Nejvýš BATCH záznamů a tolik celých fondů, kolik se vejde do BATCH členů; vždy aspoň jeden. @return list<string> */
    private function batch(array $view, string $mode, bool $replace): array
    {
        $out = [];
        $size = 0;
        foreach (self::pending($view, $mode, $replace) as $id) {
            $size += $view['kind'] === 'pool' && $view['classes'][$id]['class'] !== 'link'
                ? count($mode === 'save' ? $view['draft'][$id]['members'] : $view['saved'][$id]['payload']['members']) : 1;
            if ($out !== [] && $size > self::BATCH) break;
            $out[] = $id;
        }
        return $out;
    }

    /** `changes` = zásahy s touto volbou; `replaceable` = odlišné ruční záznamy, které by volba nahradila. */
    /** @param bool $dependents u uložených fondů i počet vazeb, které na nich stojí; potřebuje ho náhled, ze kterého jde fond zrušit */
    private function response(J6DraftContext $context, array $view, string $mode, bool $replace, int $offset, bool $dependents): array
    {
        $counts = $items = [];
        $replaceable = 0;
        foreach ($view['classes'] as $id => $item) {
            $counts[$item['class']] = ($counts[$item['class']] ?? 0) + 1;
            $saved = $view['saved'][$id] ?? null;
            if ($item['class'] === 'manual' && ($saved['state'] ?? null) === 'active' && ($view['notes'][$id] ?? []) === []) $replaceable++;
            if (in_array($item['class'], self::SILENT, true) && ($saved['state'] ?? null) !== 'cancelled') continue;
            if ($item['class'] === 'manual' && $saved === null) continue;
            $items[] = [(string) $id, $item, $saved];
        }
        $listed = array_slice($items, $offset, self::ITEMS);
        $shown = $this->savedViews($context, array_column($listed, 2), $dependents);
        $page = array_map(static function (array $entry) use ($view, $shown): array {
            [$id, $item, $saved] = $entry;
            $reasons = $view['notes'][$id] ?? [];
            $error = $view['mine'][$id]['error'] ?? null;
            return ['record_kind' => $view['kind'], 'record_key' => $id, 'class' => $item['class'], 'conflicts' => $item['conflicts'] ?? [],
                'reasons' => array_slice($reasons, 0, self::REASONS), 'reason_count' => count($reasons), 'error' => $item['class'] === 'refused' ? $error : null,
                'saved' => $saved === null ? null : $shown[$saved['id']]];
        }, $listed);
        return ['counts' => $counts, 'items' => $page, 'entries' => $this->entries($context->supplierId, $page), 'item_count' => count($items), 'replaceable' => $replaceable,
            'changes' => count(self::pending($view, $mode, $replace))];
    }

    /** @return array<string,array{payload:array, origin:?int, members:list<string>}> */
    public function draftPools(J6DraftContext $context): array
    {
        $out = [];
        $after = null;
        do {
            $page = $this->drafts->fundingPoolPage($context->supplierId, $context->draftId, $after);
            foreach ($page as $row) $out[$row['pool_kind'] . '|' . $row['anchor']] = ['payload' => $row['payload'], 'origin' => $row['period_record_id'], 'members' => []];
            $after = $page === [] ? null : $page[array_key_last($page)];
        } while (count($page) === self::BATCH);
        foreach ($this->drafts->poolMembers($context->supplierId, $context->draftId, array_map('strval', array_keys($out))) as $key => $members) {
            sort($members, SORT_STRING);
            $out[$key]['members'] = $members;
        }
        return $out;
    }

    /** @return array<string,array{payload:array, origin:?int, record_hash:string}> */
    public function draftLinks(J6DraftContext $context): array
    {
        $out = [];
        $after = null;
        do {
            $page = $this->drafts->fundingLinkPage($context->supplierId, $context->draftId, $after);
            foreach ($page as $row) $out[$row['source_id'] . '|' . $row['cost_id']] = ['payload' => $row['payload'], 'origin' => $row['period_record_id'], 'record_hash' => $row['record_hash']];
            $after = $page === [] ? null : $page[array_key_last($page)];
        } while (count($page) === self::BATCH);
        return $out;
    }

    private static function savedRow(array $record, ?array $members = null): array
    {
        return ['id' => $record['id'], 'state' => $record['state'], 'record_hash' => $record['record_hash'], 'fact_hash' => $record['fact_hash']]
            + ($members === null ? [] : ['members' => $members]);
    }

    private static function active(array $records): array
    {
        return array_filter($records, static fn (array $record): bool => $record['state'] === 'active');
    }

    private static function unsettled(): array
    {
        return ['code' => 'nonprofit_tax_period_funding_unsettled', 'field' => null, 'message' => 'Nejdřív uložte k období to, na čem záznam stojí.'];
    }

    private static function expired(): NonprofitTaxAssessmentException
    {
        return new NonprofitTaxAssessmentException('nonprofit_tax_period_records_check_expired', 'Ověření podkladů vypršelo. Vytvořte náhled znovu a pokračujte.', 409);
    }

    private static function binding(J6DraftContext $context): array
    {
        return ['actor_id' => $context->actor, 'supplier_id' => $context->supplierId, 'period_id' => $context->periodId,
            'object_kind' => 'draft', 'object_id' => $context->draftId, 'kind' => 'period_funding', 'source_input_hash' => $context->sourceInputHash];
    }

    private static function input(string $kind, string $mode, int $offset): void
    {
        if (!in_array($kind, ['pool', 'link'], true) || !in_array($mode, ['save', 'apply'], true) || $offset < 0) throw new \InvalidArgumentException('Period funding request is invalid.');
    }

    private function transaction(callable $work): mixed
    {
        return TransactionFailure::retrying($this->db->pdo(), fn (): mixed => $this->periods->transaction($work));
    }
}
