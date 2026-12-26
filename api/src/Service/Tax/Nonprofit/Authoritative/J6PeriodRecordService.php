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
 * Rozhodnutí uložená k období (#402 bod 8): ověřená kopie rozhodnutí a činností z konceptu k období (`save`) a zpět do
 * kteréhokoli konceptu období (`apply`). Obecné pravidlo pro budoucí řádky neexistuje: řádek, který nikdo neuložil, nebo
 * jehož věcný otisk ({@see J6SourceFactProjection}) uloženému neodpovídá, zůstane na rozhodnutí účetního.
 *
 * Krok zpracuje jeden chunk snímku konceptu, nebo zadané řádky. Náhled i zápis jdou týmž rozřazením. Že podklad odpovídá
 * dnešnímu deníku, ověří první krok náhledu (průchod celého období) a vydá token; zápis ho vyžaduje a pod zámkem období
 * ověří už jen revizi konceptu a stav období (`expected_head`).
 */
final readonly class J6PeriodRecordService
{
    /** Platnost ověření podkladů pro zápis po dávkách; po vypršení se vytvoří nový náhled a pokračuje se. */
    public const int CHECK_TTL_SECONDS = 1800;

    /**
     * Co zápis udělá se záznamem dané třídy; null = nic. Jediné místo, kde se zásah určuje: náhled vypisuje třídu a zápis provede jen zásah,
     * který jí patří, takže nemůže udělat nic, co náhled neřekl. Dva různé zásahy proto nikdy nenesou stejnou třídu. `choice` = zápis jen po výslovné volbě.
     */
    public const array ROW_EFFECTS = [
        'save' => ['new' => 'write', 'overwrite' => 'choice', 'new_with_activity' => 'choice', 'link' => 'link',
            'same' => null, 'undecided' => null, 'stale' => null, 'refused' => null, 'activity_conflict' => null],
        'apply' => ['write' => 'write', 'update' => 'write', 'replace' => 'write', 'link' => 'link',
            'removed' => 'delete', 'confirm_removed' => 'delete', 'refused_removed' => 'delete',
            'confirm' => null, 'refused' => null, 'cancelled' => null, 'kept' => null, 'manual' => null, 'manual_refused' => null,
            'saved_refused' => null, 'resave' => null, 'same' => null, 'undecided' => null],
    ];
    /** Totéž pro doložení činností; činnost beze změny se nevypisuje. */
    public const array ACTIVITY_EFFECTS = [
        'save' => ['new' => 'write', 'overwrite' => 'choice', 'link' => 'link', 'stale' => null, 'refused' => null],
        'apply' => ['write' => 'write', 'update' => 'write', 'link' => 'link', 'removed' => 'delete', 'manual' => null, 'kept' => null, 'cancelled' => null],
    ];

    /** Pole rozhodnutí s řádkem přijetí daru na fond. */
    private const string RECEIPT_LINE = 'facts.receipt.line_id';

    /** Tyto řádky odpověď jen počítá, ostatní jmenuje. Nové uložení se jmenuje, když rozhodnutí u období předtím někdo zrušil. */
    private const array SILENT = ['undecided', 'same', 'new', 'new_with_activity', 'write', 'link'];

    public function __construct(
        private NonprofitTaxDraftRepository $drafts,
        private NonprofitTaxPeriodRecordRepository $records,
        private DimensionPeriodGuard $periods,
        private J6DraftGate $gate,
        private J6AssessmentDraftQueryService $queries,
        private J6SourceFilterScan $scan,
        private J6DraftSourceStaleness $staleness,
        private J6HttpCursor $cursors,
        private Connection $db,
        private J6SourcePageContext $lines,
    ) {}

    /** Klíč postavení konceptu; ruční koncept bez doložené identity uložená rozhodnutí používat nemůže. */
    public static function posture(array $header): string
    {
        return self::postureKey($header) ?? throw new NonprofitTaxAssessmentException('nonprofit_tax_period_records_posture',
            'Ruční koncept nemá doložené postavení poplatníka. Doplňte právní profil a koncept obnovte.', 409);
    }

    /** Totéž bez výjimky; null = koncept bez doložené identity, uložená rozhodnutí pro něj neplatí. */
    public static function postureKey(array $header): ?string
    {
        $posture = J6DraftRestorePlanner::posture($header);
        return $posture['identity'] === null || $posture['identity'] === '' ? null : $posture['key'];
    }

    /**
     * Krok náhledu, nic nezapisuje. První krok (`after` null) ověří, že koncept odpovídá dnešnímu deníku, a vydá `check`.
     * Další kroky nesou `head` prvního: náhled složený ze dvou stavů období by dovolil přepsat rozhodnutí, které nikdo neviděl.
     *
     * @param 'save'|'apply' $mode
     * @param array{group:?string, source_ids:?list<string>} $scope
     */
    public function plan(string $mode, J6DraftContext $context, array $scope, ?int $after, bool $replace, ?int $expectedHead = null): array
    {
        $this->input($mode, $scope, $after);
        if ($after !== null && $expectedHead === null) throw new \InvalidArgumentException('Period record plan requires its head.');
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $state = $this->gate->state($context->supplierId, $context->periodId, $draft, true, false, probeRules: false);
        $state['rules_changed'] ??= false;
        J6DraftAvailability::assert('group', $state);
        $chunks = $this->queries->sourceChunks($context);
        if ($after === null) $this->staleness->assertCurrent($draft);
        $head = $this->records->head($context->supplierId, $context->periodId);
        if ($expectedHead !== null && $head !== $expectedHead) throw NonprofitTaxPeriodRecordRepository::changed();
        $step = $this->step($mode, $context, $draft, $chunks, $scope, $after, $replace, true, false);
        $this->queries->assertCurrent($context);
        $step['items'] = $this->withEntries($context->supplierId, $step['items']);
        return $this->result($step) + ['revision' => $context->revision, 'head' => $head, 'posture' => $step['posture'],
            'invalidated' => $after === null ? $this->invalidated($mode, $context, $step['posture']) : null,
            'affected_funding' => $mode === 'save' && ($scope['group'] !== null || $scope['source_ids'] !== null)
                ? $this->affectedFunding($context, $step['posture'], $step['writes']) : ['pool' => [], 'link' => []],
            'check' => $after === null ? $this->cursors->encode(self::checkBinding($context), time()) : null];
    }

    /**
     * Rozhodnutí, která přestanou platit kvůli doložení činnosti: uložení počítá platná rozhodnutí období proti činnosti konceptu,
     * použití převzatá rozhodnutí konceptu proti činnosti, která v něm po použití bude. Počítá se jednou za průchod a za celé období
     * i celý koncept, tedy včetně řádků, které průchod sám zpracuje. `pending` = doložení se teprve změní, a to jen když ho průchod
     * zapíše: první krok to neví, platí proto až s činností v `activities` některého kroku. Ruční rozhodnutí konceptu ohlásí jen u řádků průchodu
     * (`manual_refused`, při nahrazení `own_refused`), ostatní náhled výpočtu.
     *
     * @return list<array{activity_kind_id:string, decisions:int, pending:bool}>
     */
    private function invalidated(string $mode, J6DraftContext $context, string $posture): array
    {
        $counts = $mode === 'save' ? $this->records->cohorts($context->supplierId, $context->periodId, $posture)
            : $this->records->adoptedCohorts($context->supplierId, $context->draftId);
        $kinds = array_map('strval', array_keys($counts));
        $own = $this->drafts->records($context->supplierId, $context->draftId, 'activity', $kinds);
        $saved = $this->records->latest($context->supplierId, $context->periodId, $posture, 'activity', $kinds);
        $out = [];
        foreach ($kinds as $kind) {
            $mine = $own[$kind] ?? null;
            $theirs = $saved[$kind] ?? null;
            if ($mode === 'save') {
                // Činnost, kterou uložení nezapíše, rozhodnutí období nemění.
                if ($mine === null || !self::documented($mine['payload']) || self::outdated($mine, $theirs)) continue;
                $payload = $mine['payload'];
                $before = $theirs !== null && $theirs['state'] === 'active' ? $theirs['payload'] : null;
            } else {
                $payload = self::effective($mine, $theirs);
                $before = $mine['payload'] ?? null;
            }
            $broken = array_sum(array_diff_key($counts[$kind], array_fill_keys(self::accepted($payload), true)));
            if ($broken > 0) $out[] = ['activity_kind_id' => $kind, 'decisions' => $broken, 'pending' => $payload !== $before];
        }
        return $out;
    }

    /**
     * Zápis jednoho kroku v jedné transakci.
     *
     * @param 'save'|'apply' $mode
     * @param array{group:?string, source_ids:?list<string>} $scope
     * @param bool $replace uložení: přepsat odlišné uložené rozhodnutí; použití: nahradit ruční rozhodnutí uloženým
     */
    public function write(string $mode, J6DraftContext $context, array $scope, ?int $after, bool $replace, int $expectedHead, string $check): array
    {
        $this->input($mode, $scope, $after);
        $this->assertChecked($context, $check);
        return $this->transaction(function () use ($mode, $context, $scope, $after, $replace, $expectedHead): array {
            ['draft' => $draft] = $this->gate->enter('group', $context->supplierId, $context->periodId, $context->draftId, $context->actor,
                $context->revision, $context->sourceInputHash);
            $this->records->assertHead($context->supplierId, $context->periodId, $expectedHead);
            $step = $this->step($mode, $context, $draft, $this->queries->sourceChunks($context), $scope, $after, $replace, $replace, true);
            $revision = $mode === 'save' ? $this->store($context, $step) : $this->copy($context, $step);
            return $this->result($step) + ['revision' => $revision,
                'head' => $this->records->head($context->supplierId, $context->periodId, true)];
        });
    }

    /**
     * Zruší uložená rozhodnutí. Koncept k tomu není potřeba; rozhodnutí převzatá do konceptů odebere až jejich další použití.
     *
     * @param list<int> $ids
     */
    public function cancel(int $supplierId, int $periodId, array $ids, string $note, int $expectedHead, int $actor): int
    {
        return $this->transaction(function () use ($supplierId, $periodId, $ids, $note, $expectedHead, $actor): int {
            $statuses = $this->periods->lockPeriods($supplierId);
            if (!isset($statuses[$periodId])) throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
            if (!in_array($statuses[$periodId], ['open', 'closing'], true)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_period_locked', 'V uzamčeném období nelze upravovat koncept daňového posouzení.', 409);
            }
            $this->records->assertHead($supplierId, $periodId, $expectedHead);
            $this->records->cancel($supplierId, $periodId, $ids, $note, $actor);
            return $this->records->head($supplierId, $periodId, true);
        });
    }

    /** Zápis odvolaný souběhem (1020, 1213) se zopakuje v nové transakci; zamykací čtení prázdného období drží mezeru indexu. */
    private function transaction(callable $work): mixed
    {
        return TransactionFailure::retrying($this->db->pdo(), fn (): mixed => $this->periods->transaction($work));
    }

    /**
     * Uložená rozhodnutí a činnosti, které v podkladech konceptu už nejsou (řádek smazaný nebo přeúčtovaný na nové id).
     * Stránka projde nejvýš $limit uložených rozhodnutí v pořadí uložení, takže čte jen chunky, ve kterých leží; první přidá činnosti.
     *
     * Podklady se ověří nejvýš jednou za průchod seznamem: další stránky nesou `check` první, která zaniklý záznam našla.
     *
     * @return array{rows:list<array<string,mixed>>, next:?int, check:?string}
     */
    public function vanished(J6DraftContext $context, int $after, int $limit, ?string $check = null): array
    {
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $chunks = $this->queries->sourceChunks($context);
        $posture = self::posture($draft['header']);
        // Činnosti patří celé na první stránku: jejich druhy se hledají v celém snímku, a ten se smí projít jen jednou za seznam.
        $gone = $after === 0 ? $this->vanishedActivities($context, $posture, $chunks) : [];
        $records = $this->records->page($context->supplierId, $context->periodId, $posture, 'decision', $after, $limit);
        $lines = array_map(static fn (array $record): int => self::line($record['record_key']), $records);
        $found = $this->scan->rowsByLine($chunks, $context->supplierId, $draft['source_manifest_id'], $lines);
        foreach ($records as $record) if (!isset($found[self::line($record['record_key'])])) $gone[] = $record;
        // Zaniklý řádek nebo činnost smí vypsat jen koncept podle dnešního deníku (řádku se mohlo změnit datum nebo druh).
        if ($check !== null && !$this->isChecked($context, $check)) $check = null;
        if ($gone !== [] && $check === null) {
            $this->staleness->assertCurrent($draft);
            $check = $this->cursors->encode(self::checkBinding($context), time());
        }
        return ['rows' => $this->views($context->supplierId, $context->periodId, $gone), 'check' => $check, 'next' => count($records) === $limit ? $records[array_key_last($records)]['id'] : null];
    }

    /**
     * Uložené záznamy pro odpověď; činnost nese `dependents`, počet rozhodnutí, která na ní stojí, rozhodnutí `entry`, doklad řádku,
     * a `funding`, klíče platných fondů a vazeb, které jeho zrušením přestanou platit.
     *
     * @param list<array<string,mixed>> $records
     * @return list<array<string,mixed>>
     */
    public function views(int $supplierId, int $periodId, array $records): array
    {
        $kinds = array_values(array_unique(array_column(array_filter($records, static fn (array $r): bool => $r['record_kind'] === 'activity'), 'record_key')));
        $dependents = $this->records->dependents($supplierId, $periodId, $kinds);
        $entries = $this->entries($supplierId, array_column(array_filter($records, static fn (array $r): bool => $r['record_kind'] === 'decision'), 'record_key'));
        $standing = $this->fundingOn($supplierId, $periodId, array_filter($records, static fn (array $r): bool => $r['record_kind'] === 'decision'));
        $funding = $this->fundingViews($supplierId, $periodId, array_filter($records, static fn (array $r): bool => in_array($r['record_kind'], ['pool', 'link'], true)));
        return array_map(static fn (array $r): array => $funding[$r['id']] ?? self::view($r)
            + ($r['record_kind'] === 'activity' ? ['dependents' => $dependents[$r['posture_key']][$r['record_key']] ?? 0]
                : ['entry' => $entries[$r['record_key']] ?? null, 'funding' => $standing[$r['posture_key']][$r['record_key']] ?? ['pool' => [], 'link' => []]]), $records);
    }

    /**
     * Platné fondy a vazby, které stojí na zadaných rozhodnutích, i vazby přes fond.
     *
     * @return array<string,array<string,array{pool:list<string>, link:list<string>}>> postavení => řádek => klíče
     */
    private function fundingOn(int $supplierId, int $periodId, array $decisions): array
    {
        $wanted = [];
        foreach ($decisions as $record) if ($record['state'] === 'active') $wanted[$record['posture_key']][$record['record_key']] = true;
        $out = [];
        foreach ($wanted === [] ? [] : array_intersect($this->records->fundingPostures($supplierId, $periodId), array_map('strval', array_keys($wanted))) as $posture) {
            $byPool = [];
            foreach (['pool', 'link'] as $kind) {
                foreach ($this->records->all($supplierId, $periodId, $posture, $kind) as $key => $record) {
                    if ($record['state'] !== 'active') continue;
                    $lines = array_intersect_key(array_fill_keys(array_column($record['row']['supports'], 'source_id'), true), $wanted[$posture]);
                    foreach ($record['row']['pools'] ?? [] as $pool) $lines += $byPool[$pool] ?? [];
                    if ($kind === 'pool') $byPool[$key] = $lines;
                    foreach ($lines as $line => $_) {
                        $out[$posture][$line] ??= ['pool' => [], 'link' => []];
                        $out[$posture][$line][$kind][] = (string) $key;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Platné fondy a vazby období, které stojí na jiné podobě ukládaných rozhodnutí. Počítá je jen uložení části řádků: s celým
     * konceptem se ukládají i fondy a vazby a jejich náhled to řekne sám.
     *
     * @param array<string,array> $writes
     * @return array{pool:list<string>, link:list<string>}
     */
    private function affectedFunding(J6DraftContext $context, string $posture, array $writes): array
    {
        $support = [];
        foreach ($writes as $id => [$mine, $previous, $fact]) if ($previous !== null) $support[(string) $id] = [(string) $id, $mine['record_hash'], $fact];
        $out = ['pool' => [], 'link' => []];
        if ($support === []) return $out;
        foreach (['pool', 'link'] as $kind) {
            foreach ($this->records->all($context->supplierId, $context->periodId, $posture, $kind) as $key => $record) {
                if ($record['state'] !== 'active') continue;
                $hit = array_intersect($record['row']['pools'] ?? [], $out['pool']) !== [];
                foreach ($record['row']['supports'] as $saved) $hit = $hit || (isset($support[$saved['source_id']]) && $support[$saved['source_id']] !== $saved['support']);
                if ($hit) $out[$kind][] = (string) $key;
            }
        }
        return $out;
    }

    /** Fondy a vazby s doklady klíče; fond i s počtem platných vazeb, které na něm stojí (zrušením fondu přestanou platit). */
    private function fundingViews(int $supplierId, int $periodId, array $records): array
    {
        if ($records === []) return [];
        $ids = [];
        foreach ($records as $record) foreach (explode('|', $record['record_key']) as $part) if (str_starts_with($part, 'line:')) $ids[$part] = true;
        $entries = $this->entries($supplierId, array_map('strval', array_keys($ids)));
        $links = [];
        foreach (array_unique(array_column(array_filter($records, static fn (array $r): bool => $r['record_kind'] === 'pool'), 'posture_key')) as $posture) {
            foreach ($this->records->all($supplierId, $periodId, $posture, 'link') as $link) {
                if ($link['state'] === 'active') foreach ($link['row']['pools'] as $pool) $links[$posture][$pool] = ($links[$posture][$pool] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($records as $record) {
            $out[$record['id']] = self::view($record) + ['entries' => array_intersect_key($entries, array_flip(explode('|', $record['record_key'])))]
                + ($record['record_kind'] === 'pool' ? ['dependents' => $links[$record['posture_key']][$record['record_key']] ?? 0] : []);
        }
        return $out;
    }

    /** Řádky náhledu s dokladem; doklad dostane i řádek přijetí, na který rozdílné hodnoty odkazují. */
    private function withEntries(int $supplierId, array $items): array
    {
        $ids = array_column($items, 'source_id');
        foreach ($items as $item) foreach ($item['differences'] ?? [] as $difference) {
            if ($difference['field'] === self::RECEIPT_LINE) array_push($ids, ...array_map(self::sourceId(...), array_values(array_intersect_key($difference, ['draft' => 1, 'saved' => 1]))));
        }
        $entries = $this->entries($supplierId, array_values(array_unique($ids)));
        foreach ($items as &$item) {
            $item['entry'] = $entries[$item['source_id']] ?? null;
            foreach ($item['differences'] ?? [] as $index => $difference) {
                if ($difference['field'] !== self::RECEIPT_LINE) continue;
                foreach (['draft', 'saved'] as $side) $item['differences'][$index][$side . '_entry'] = $entries[self::sourceId($difference[$side] ?? null)] ?? null;
            }
        }
        unset($item);
        return $items;
    }

    private static function sourceId(mixed $line): string { return is_int($line) ? 'line:' . $line : ''; }

    /**
     * Doklad a popis zápisu řádků podle dnešního deníku, stejně jako v tabulce podkladů; smazaný řádek v mapě chybí.
     *
     * @param list<string> $sourceIds
     * @return array<string,array{document_no:?string, description:?string}>
     */
    public function entries(int $supplierId, array $sourceIds): array
    {
        $out = [];
        foreach (array_chunk($sourceIds, 4 * J6SourcePageContext::MAX_ROWS) as $batch) {
            foreach ($this->lines->forLines($supplierId, $batch) as $id => $line) $out[$id] = ['document_no' => $line['document_no'], 'description' => $line['description']];
        }
        return $out;
    }

    /**
     * Pole, ve kterých se obsah konceptu liší od uloženého. Hodnoty se porovnávají kanonickým zápisem, ze kterého vzniká `record_hash`:
     * prázdný výsledek proto znamená shodný otisk a naopak. Chybějící strana znamená, že pole v záznamu není.
     *
     * @return list<array{field:string, draft?:mixed, saved?:mixed}>
     */
    private static function differences(array $mine, array $theirs): array
    {
        $draft = self::fields($mine);
        $saved = self::fields($theirs);
        $out = [];
        foreach (array_keys($draft + $saved) as $field) {
            $sides = (array_key_exists($field, $draft) ? ['draft' => $draft[$field]] : []) + (array_key_exists($field, $saved) ? ['saved' => $saved[$field]] : []);
            if (count($sides) === 2 && NonprofitTaxRules::canonicalJson([$sides['draft']]) === NonprofitTaxRules::canonicalJson([$sides['saved']])) continue;
            // Prázdná část (`facts: []`) proti vyplněné: rozdíl říkají její pole.
            if (count($sides) === 1 && current($sides) === []
                && array_any(array_keys(isset($sides['draft']) ? $saved : $draft), static fn (int|string $other): bool => str_starts_with((string) $other, $field . '.'))) continue;
            $out[] = ['field' => (string) $field] + $sides;
        }
        return $out;
    }

    /** Obsah záznamu rozepsaný na pole s tečkovou cestou, stejnou jako u chyb pravidel (`facts.receipt.regime`). @return array<string,mixed> */
    private static function fields(array $payload, string $prefix = ''): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_array($value) && $value !== []) $out += self::fields($value, $prefix . $key . '.');
            else $out[$prefix . $key] = $value;
        }
        return $out;
    }

    /** Uložený záznam pro odpověď; fond a vazba nesou jen počty a částky, seznam členů a opor ne. */
    public static function view(array $record): array
    {
        if ($record['record_kind'] === 'pool') $record['payload'] = $record['payload']['payload'];
        if ($record['record_kind'] === 'pool') {
            $cents = array_column($record['row']['supports'], 'amount_cents');
            $record['row'] += ['source_cents' => array_sum(array_filter($cents, static fn (int $c): bool => $c > 0)), 'refund_cents' => array_sum(array_filter($cents, static fn (int $c): bool => $c < 0))];
        }
        if (in_array($record['record_kind'], ['pool', 'link'], true)) unset($record['row']['supports']);
        return array_intersect_key($record, array_flip(['id', 'record_kind', 'record_key', 'version_no', 'state', 'payload', 'row', 'note',
            'author', 'created_at', 'activity_kind_id', 'posture_key']));
    }

    /** @return list<array<string,mixed>> uložené činnosti, jejichž druh v podkladech není */
    private function vanishedActivities(J6DraftContext $context, string $posture, callable $chunks): array
    {
        $activities = [];
        $after = 0;
        do {
            $page = $this->records->page($context->supplierId, $context->periodId, $posture, 'activity', $after, NonprofitTaxPeriodRecordRepository::MAX_BATCH);
            foreach ($page as $record) $activities[] = $record;
            $after = $page === [] ? 0 : $page[array_key_last($page)]['id'];
        } while (count($page) === NonprofitTaxPeriodRecordRepository::MAX_BATCH);
        if ($activities === []) return [];
        $kinds = self::activityKinds($chunks, array_column($activities, 'record_key'));
        return array_values(array_filter($activities, static fn (array $record): bool => !isset($kinds[$record['record_key']])));
    }

    /**
     * Které ze zadaných druhů činnosti podklady konceptu obsahují; po nalezení posledního se snímek dál nečte.
     *
     * @param list<string> $wanted
     * @return array<string,true>
     */
    private static function activityKinds(callable $chunks, array $wanted): array
    {
        $missing = array_fill_keys($wanted, true);
        $kinds = [];
        $after = -1;
        do {
            $page = $chunks($after);
            foreach ($page['rows'] as $row) {
                $kind = (string) ($row['activity_kind_id'] ?? '');
                if (!isset($missing[$kind])) continue;
                $kinds[$kind] = true;
                unset($missing[$kind]);
            }
            $after = $page['next_cursor'];
        } while ($after !== null && $missing !== []);
        return $kinds;
    }

    private function input(string $mode, array $scope, ?int $after): void
    {
        if (!in_array($mode, ['save', 'apply'], true)) throw new \InvalidArgumentException('Period record mode is invalid.');
        if ($scope['group'] !== null && $scope['source_ids'] !== null) throw new \InvalidArgumentException('Period record scope is ambiguous.');
        if ($scope['group'] !== null) J6SourceGroupKey::decode($scope['group']);
        if ($scope['source_ids'] !== null) {
            $ids = $scope['source_ids'];
            if ($ids === [] || !array_is_list($ids) || count($ids) > NonprofitTaxPeriodRecordRepository::MAX_BATCH || $after !== null) {
                throw new \InvalidArgumentException('Source ids exceed their bound.');
            }
            foreach ($ids as $id) self::line($id);
            if (count(array_unique($ids)) !== count($ids)) throw new \InvalidArgumentException('Source ids must be unique.');
        }
        if ($after !== null && $after < 0) throw new \InvalidArgumentException('Period record cursor is invalid.');
    }

    private static function line(mixed $sourceId): int
    {
        if (!is_string($sourceId) || preg_match('/^line:([1-9][0-9]{0,17})$/D', $sourceId, $match) !== 1) throw new \InvalidArgumentException('Source id is invalid.');
        return (int) $match[1];
    }

    private static function checkBinding(J6DraftContext $context): array
    {
        // Bez revize: tu mění každá dávka použití. Snímek určuje otisk podkladů.
        return ['actor_id' => $context->actor, 'supplier_id' => $context->supplierId, 'period_id' => $context->periodId,
            'object_kind' => 'draft', 'object_id' => $context->draftId, 'kind' => 'period_records', 'source_input_hash' => $context->sourceInputHash];
    }

    private function isChecked(J6DraftContext $context, string $check): bool
    {
        $at = $this->cursors->decode($check, self::checkBinding($context));
        return is_int($at) && $at <= time() && time() - $at <= self::CHECK_TTL_SECONDS;
    }

    private function assertChecked(J6DraftContext $context, string $check): void
    {
        if (!$this->isChecked($context, $check)) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_period_records_check_expired',
                'Ověření podkladů vypršelo. Vytvořte náhled znovu a pokračujte.', 409);
        }
    }

    /**
     * Rozřazení řádků jednoho kroku. `counts` a `items` jsou pro odpověď, `writes`, `links`, `deletes` a `activities` pro zápis.
     *
     * @param bool $overwrite uložení smí přepsat odlišné uložené (náhled je vždy rozřadí jako `overwrite`)
     */
    private function step(string $mode, J6DraftContext $context, array $draft, callable $chunks, array $scope, ?int $after, bool $replace,
        bool $overwrite, bool $lock): array
    {
        $posture = self::posture($draft['header']);
        [$rows, $next] = $this->rows($context, $draft, $chunks, $scope, $after);
        $ids = array_keys($rows);
        $own = $this->drafts->records($context->supplierId, $context->draftId, 'decision', $ids);
        $saved = $this->records->latest($context->supplierId, $context->periodId, $posture, 'decision', $ids, $lock);
        $rules = J6DraftRestorePlanner::posture($draft['header']);
        $kinds = [];
        foreach ($rows as $id => $row) {
            $kind = (string) ($row['activity_kind_id'] ?? '');
            if ($kind !== '' && !isset($kinds[$kind]) && self::standsOnActivity($row, [$own[$id] ?? null, $saved[$id] ?? null], $rules)) $kinds[$kind] = $kind;
        }
        $ownActivities = $this->drafts->records($context->supplierId, $context->draftId, 'activity', array_values($kinds));
        $savedActivities = $this->records->latest($context->supplierId, $context->periodId, $posture, 'activity', array_values($kinds), $lock);
        $step = ['mode' => $mode, 'chosen' => $mode === 'save' ? $overwrite : $replace, 'posture' => $posture, 'counts' => [], 'items' => [], 'activity_items' => [], 'writes' => [], 'links' => [], 'deletes' => [],
            'activities' => [], 'activity_links' => [], 'activity_deletes' => [], 'next' => $next];
        return $mode === 'save'
            ? self::planSave($step, $rules, $rows, $own, $saved, $ownActivities, $savedActivities, $overwrite)
            : self::planApply($step, $rules, $rows, $own, $saved, $ownActivities, $savedActivities, $replace);
    }

    /**
     * Rozhodnutí řádků, na kterých stojí fondy a vazby: `support` = otisky rozhodnutí uloženého k období, když ho koncept nese
     * převzaté v poslední platné verzi, jinak `reason`. S $assumed se počítá stav po předchozím kroku (uložení nebo použití
     * rozhodnutí), který se teprve provede: posoudí ho totéž rozřazení, jaké pak zapisuje.
     *
     * @param list<string> $ids
     * @return array<string,array{support:?list<string>, reason:?string, record:?int}>
     */
    public function settle(string $mode, J6DraftContext $context, array $draft, array $ids, bool $assumed, bool $replace, bool $lock): array
    {
        $posture = self::posture($draft['header']);
        $own = $this->drafts->records($context->supplierId, $context->draftId, 'decision', $ids);
        $saved = $this->records->latest($context->supplierId, $context->periodId, $posture, 'decision', $ids, $lock);
        $out = [];
        $open = [];
        // Krok použití smí odebrat i rozhodnutí v poslední verzi (změněné doložení činnosti), proto projde rozřazením také.
        $recheck = $assumed && $mode === 'apply';
        foreach ($ids as $id) {
            $mine = $own[$id] ?? null;
            $theirs = $saved[$id] ?? null;
            if ($mine !== null && $mine['period_record_id'] !== null && $theirs !== null && $theirs['state'] === 'active' && $mine['period_record_id'] === $theirs['id']) {
                $out[$id] = ['support' => [$id, $theirs['record_hash'], (string) $theirs['fact_hash']], 'reason' => null, 'record' => $theirs['id']];
                if ($recheck) $open[] = $id;
            } else {
                $open[] = $id;
            }
        }
        if ($open === []) return $out;
        $chunks = $this->queries->sourceChunks($context);
        $rows = $this->scan->rowsByLine($chunks, $context->supplierId, $draft['source_manifest_id'], array_map(self::line(...), $open));
        $present = [];
        foreach ($open as $id) {
            $row = $rows[self::line($id)]['row'] ?? null;
            $mine = $own[$id] ?? null;
            $theirs = $saved[$id] ?? null;
            $out[$id] ??= ['support' => null, 'record' => null, 'reason' => match (true) {
                $row === null => 'vanished',
                $theirs !== null && $theirs['state'] === 'active' && !hash_equals((string) $theirs['fact_hash'], J6SourceFactProjection::hash($row)) => 'changed',
                $mine === null => 'undecided',
                $theirs === null || $theirs['state'] !== 'active' => 'unsaved',
                hash_equals($theirs['record_hash'], $mine['record_hash']) => 'not_applied',
                default => 'differs',
            }];
            if ($row !== null) $present[self::line($id)] = $id;
        }
        if (!$assumed) return $out;
        // V pořadí podkladů: dávka pak čte jen své sousední části, ne skoro všechny.
        $present = array_values(array_intersect_key(array_replace($rows, $present), $present));
        foreach (array_chunk($present, NonprofitTaxPeriodRecordRepository::MAX_BATCH) as $batch) {
            $step = $this->step($mode, $context, $draft, $chunks, ['group' => null, 'source_ids' => $batch], null, $replace, $replace, $lock);
            foreach ($step['links'] as $id => $_) $out[$id] = ['support' => [(string) $id, $saved[$id]['record_hash'], (string) $saved[$id]['fact_hash']], 'reason' => null, 'record' => $saved[$id]['id']];
            foreach ($step['writes'] as $id => $write) {
                $out[$id] = $mode === 'save' ? ['support' => [(string) $id, $write[0]['record_hash'], $write[2]], 'reason' => null, 'record' => null]
                    : ['support' => [(string) $id, $write['record_hash'], (string) $write['fact_hash']], 'reason' => null, 'record' => $write['id']];
            }
            // Převzaté rozhodnutí, které krok odebere, oporou nezůstane.
            foreach ($step['deletes'] as $id) $out[$id] = ['support' => null, 'record' => null, 'reason' => $out[$id]['reason'] ?? 'changed'];
        }
        return $out;
    }

    /** @return array{0:array<string,array<string,mixed>>, 1:?int} řádky kroku podle source_id a pokračování */
    private function rows(J6DraftContext $context, array $draft, callable $chunks, array $scope, ?int $after): array
    {
        $rows = [];
        if ($scope['source_ids'] !== null) {
            $lines = array_map(self::line(...), $scope['source_ids']);
            $found = $this->scan->rowsByLine($chunks, $context->supplierId, $draft['source_manifest_id'], $lines);
            if (count($found) !== count($lines)) $this->staleness->assertCurrent($draft);
            foreach ($scope['source_ids'] as $id) {
                $rows[$id] = $found[self::line($id)]['row'] ?? throw new NonprofitTaxAssessmentException('nonprofit_tax_period_rows_invalid',
                    'Řádek v podkladech konceptu není. Načtěte podklady znovu.', 422, null, $id);
            }
            return [$rows, null];
        }
        $page = $chunks($after ?? -1);
        foreach ($page['rows'] as $row) {
            if ($scope['group'] !== null && J6SourceGroupKey::encode(J6SourceGroupKey::of($row)) !== $scope['group']) continue;
            $rows[(string) $row['id']] = $row;
        }
        return [$rows, $page['next_cursor']];
    }

    private static function planSave(array $step, array $rules, array $rows, array $own, array $saved,
        array $ownActivities, array $savedActivities, bool $overwrite): array
    {
        $used = [];
        foreach ($rows as $id => $row) if (isset($own[$id], $row['activity_kind_id'])) $used[(string) $row['activity_kind_id']] = true;
        // Doložení činnosti jde s řádkem: bez něj by rozhodnutí druhému autorovi pravidla výpočtu odmítla.
        $blocked = [];
        $replaced = [];
        $items = [];
        foreach (array_map('strval', array_keys($used)) as $kind) {
            $mine = $ownActivities[$kind] ?? null;
            $theirs = $savedActivities[$kind] ?? null;
            if ($mine === null) continue; // Nedoložený druh odmítnou pravidla u řádku.
            if (self::outdated($mine, $theirs)) {
                $blocked[$kind] = true;
                $items[$kind] = ['stale', $mine, $theirs];
            } elseif ($theirs !== null && $theirs['state'] === 'active' && hash_equals($theirs['record_hash'], $mine['record_hash'])) {
                if ($mine['period_record_id'] === null) {
                    // Stejně jako při použití: od zápisu se doložení řídí uloženou verzí a náhled to řekne předem.
                    $items[$kind] = ['link', $mine, $theirs];
                }
            } elseif (!self::documented($mine['payload'])) {
                $blocked[$kind] = true;
                $items[$kind] = ['refused', $mine, $theirs];
            } elseif ($theirs === null || $theirs['state'] !== 'active') {
                $items[$kind] = ['new', $mine, $theirs]; // Zrušená verze: náhled řekne, kdo a proč ji zrušil.
            } else {
                $items[$kind] = ['overwrite', $mine, $theirs,
                    ['removed_cohorts' => array_values(array_diff(self::cohorts($theirs['payload']), self::cohorts($mine['payload'])))]];
                // Řádky, které na ní stojí, se bez přepsání neuloží, ani když u období samy ještě nejsou.
                $replaced[$kind] = true;
                if (!$overwrite) $blocked[$kind] = true;
            }
        }
        $activity = static fn (string $kind): ?array => $ownActivities[$kind]['payload'] ?? null;
        // Druhy, na kterých stojí aspoň jeden přijatý řádek; úbytek fondu a přijetí mimo roční test na činnosti nestojí.
        $needed = [];
        foreach ($rows as $id => $row) {
            $mine = $own[$id] ?? null;
            if ($mine === null) {
                self::add($step, 'undecided', $id, $row);
                continue;
            }
            $theirs = $saved[$id] ?? null;
            $fact = J6SourceFactProjection::hash($row);
            if (self::outdated($mine, $theirs)) {
                self::add($step, 'stale', $id, $row, $mine, $theirs);
                continue;
            }
            $active = $theirs !== null && $theirs['state'] === 'active';
            $same = $active && hash_equals($theirs['record_hash'], $mine['record_hash']) && hash_equals((string) $theirs['fact_hash'], $fact);
            ['error' => $error, 'kind' => $kind] = self::judge($row, $mine['payload'], $rules, $activity);
            if ($error !== null) {
                self::add($step, 'refused', $id, $row, $mine, $theirs, $error, $same);
                continue;
            }
            if ($kind !== null) $needed[$kind] = true;
            if ($same) {
                self::add($step, $mine['period_record_id'] === null ? 'link' : 'same', $id, $row, $mine, $theirs);
                continue;
            }
            if ($kind !== null && isset($blocked[$kind])) {
                self::add($step, 'activity_conflict', $id, $row, $mine, $theirs);
                continue;
            }
            self::add($step, match (true) { $active => 'overwrite', $kind !== null && isset($replaced[$kind]) => 'new_with_activity', default => 'new' }, $id, $row, $mine, $theirs, kind: $kind);
        }
        // Činnost, jejíž řádky pravidla všechny odmítla, se k období neukládá.
        foreach (array_intersect_key($items, $needed) as $kind => $item) self::addActivity($step, $item[0], (string) $kind, $item[1], $item[2], $item[3] ?? []);
        return $step;
    }

    private static function planApply(array $step, array $rules, array $rows, array $own, array $saved, array $ownActivities,
        array $savedActivities, bool $replace): array
    {
        // Doložení druhů činnosti po tomto kroku; rozhodnutí se posuzují proti němu.
        $effective = [];
        foreach (array_map('strval', array_keys($ownActivities + $savedActivities)) as $kind) {
            $mine = $ownActivities[$kind] ?? null;
            $theirs = $savedActivities[$kind] ?? null;
            $active = $theirs !== null && $theirs['state'] === 'active';
            $effective[$kind] = self::effective($mine, $theirs);
            // Vlastní doložení nad zrušeným zůstává (`kept`) a bez vlastního rozhodnutí neprojdou (`cancelled`): autor má vědět, kdo a proč ho zrušil.
            $class = match (true) {
                $mine === null => $active ? 'write' : 'cancelled',
                $mine['period_record_id'] !== null => match (true) { !$active => 'removed', $theirs['id'] === $mine['period_record_id'] => null, default => 'update' },
                $theirs === null => null,
                !$active => 'kept',
                default => hash_equals($theirs['record_hash'], $mine['record_hash']) ? 'link' : 'manual',
            };
            if ($class !== null) self::addActivity($step, $class, $kind, $mine, $theirs);
        }
        $activity = static fn (string $kind): ?array => $effective[$kind] ?? null;
        foreach ($rows as $id => $row) {
            $mine = $own[$id] ?? null;
            $theirs = $saved[$id] ?? null;
            $active = $theirs !== null && $theirs['state'] === 'active';
            $origin = $mine['period_record_id'] ?? null;
            if ($origin !== null && !$active) {
                self::add($step, 'removed', $id, $row, $mine, $theirs);
                continue;
            }
            // Doložení činnosti se mohlo změnit v tomto i dřívějším kroku: vlastní rozhodnutí se posoudí proti platnému.
            $broken = $mine === null ? null : self::judge($row, $mine['payload'], $rules, $activity)['error'];
            if ($origin !== null && $origin === $theirs['id']) {
                self::add($step, $broken === null ? 'same' : 'refused_removed', $id, $row, $mine, $theirs, $broken);
                continue;
            }
            if ($mine === null && $theirs !== null && !$active) {
                // Bez rozhodnutí v konceptu: jeho obsah a důvod zrušení se ukáže u řádku.
                self::add($step, 'cancelled', $id, $row, null, $theirs);
                continue;
            }
            if (!$active) {
                self::add($step, match (true) { $mine === null => 'undecided', $broken !== null => 'manual_refused', $theirs !== null => 'kept', default => 'manual' }, $id, $row, $mine, $theirs, $broken);
                continue;
            }
            $fits = hash_equals((string) $theirs['fact_hash'], J6SourceFactProjection::hash($row));
            if ($mine !== null && $origin === null) {
                if ($broken === null && hash_equals($theirs['record_hash'], $mine['record_hash'])) {
                    self::add($step, $fits ? 'link' : 'resave', $id, $row, $mine, $theirs);
                    continue;
                }
                $error = $fits ? self::judge($row, $theirs['payload'], $rules, $activity)['error'] : null;
                if ($error !== null) {
                    // Uložené neprojde (typicky kvůli vlastnímu doložení činnosti), nahradit jím ruční proto nejde ani s volbou: důvod patří k uloženému.
                    self::add($step, 'saved_refused', $id, $row, $mine, $theirs, $error);
                    if ($broken !== null) $step['items'][array_key_last($step['items'])]['own_refused'] = true;
                    continue;
                }
                if (!$replace || !$fits) {
                    self::add($step, $broken === null ? 'manual' : 'manual_refused', $id, $row, $mine, $theirs, $broken);
                    continue;
                }
                self::add($step, 'replace', $id, $row, $mine, $theirs);
                continue;
            }
            $error = $fits ? self::judge($row, $theirs['payload'], $rules, $activity)['error'] : null;
            if (!$fits || $error !== null) {
                // Dřívější verze v konceptu zůstat nesmí: uložení by ji odmítlo jako zastaralou a použití by ji nikdy nenahradilo.
                self::add($step, ($fits ? 'refused' : 'confirm') . ($mine !== null ? '_removed' : ''), $id, $row, $mine, $theirs, $error);
                continue;
            }
            self::add($step, $mine === null ? 'write' : 'update', $id, $row, $mine, $theirs);
        }
        return $step;
    }

    /** Uloží rozřazené záznamy k období a konceptu připíše původ. Obsah ani revize konceptu se nemění. */
    private function store(J6DraftContext $context, array $step): int
    {
        $append = fn (string $kind, string $key, array $record, ?array $previous): int => $this->records->append($context->supplierId, $context->periodId,
            $step['posture'], $kind, $key, $record, $previous, $context->actor);
        $origins = ['activity' => $step['activity_links'], 'decision' => $step['links']];
        foreach ($step['activities'] as $kind => [$mine, $previous]) {
            $origins['activity'][$kind] = $append('activity', (string) $kind, ['payload' => $mine['payload'], 'record_hash' => $mine['record_hash']], $previous);
        }
        foreach ($step['writes'] as $id => [$mine, $previous, $fact, $row, $kind]) {
            $origins['decision'][$id] = $append('decision', (string) $id, ['payload' => $mine['payload'], 'record_hash' => $mine['record_hash'], 'fact_hash' => $fact,
                'activity_kind_id' => $kind, 'row' => self::summary($row)], $previous);
        }
        foreach ($origins as $kind => $map) $this->drafts->linkPeriodRecords($context->supplierId, $context->draftId, $kind, $map);
        return $context->revision;
    }

    /** Zkopíruje uložené záznamy do konceptu; krok, který obsah konceptu nemění, revizi nezvýší. */
    private function copy(J6DraftContext $context, array $step): int
    {
        $revision = $context->revision;
        if ($step['writes'] !== [] || $step['deletes'] !== [] || $step['activities'] !== [] || $step['activity_deletes'] !== []) {
            $revision = $this->drafts->copyPeriodRecords($context->supplierId, $context->draftId, $context->revision,
                ['activity' => $step['activities'], 'decision' => $step['writes']],
                ['activity' => $step['activity_deletes'], 'decision' => $step['deletes']])['revision_no'];
        }
        foreach (['activity' => $step['activity_links'], 'decision' => $step['links']] as $kind => $map) {
            $this->drafts->linkPeriodRecords($context->supplierId, $context->draftId, $kind, $map);
        }
        return $revision;
    }

    /**
     * Týká se doložení činnosti řádku? Výnosu a nákladu vždy, i nerozhodnutého; fondu jen když se na ně pravidla ptají
     * (úbytek fondu nikdy, přijetí jen v ročním testu). Řádek fondu tak do konceptu činnost nepřinese ani ji neodebere.
     *
     * @param list<?array<string,mixed>> $records
     */
    private static function standsOnActivity(array $row, array $records, array $rules): bool
    {
        if (!in_array($row['kind'] ?? null, ['receipt', 'fund_decrease'], true)) return true;
        foreach ($records as $record) {
            if ($record !== null && self::judge($row, $record['payload'], $rules, static fn (): ?array => null)['kind'] !== null) return true;
        }
        return false;
    }

    /** Záznam konceptu převzatý z verze, která u období už neplatí. */
    private static function outdated(array $mine, ?array $theirs): bool
    {
        return $mine['period_record_id'] !== null && $mine['period_record_id'] !== ($theirs['id'] ?? null);
    }

    /** Doložení činnosti v konceptu po použití uložených: ruční zůstává, jinak platí uložené (null = žádné nebo zrušené). */
    private static function effective(?array $mine, ?array $theirs): ?array
    {
        if ($mine !== null && $mine['period_record_id'] === null) return $mine['payload'];
        return $theirs !== null && $theirs['state'] === 'active' ? $theirs['payload'] : null;
    }

    /** Doložení činnosti a všech jejích kohort platí podle pravidel výpočtu. */
    private static function documented(array $payload): bool
    {
        return count(self::accepted($payload)) === max(1, count(self::cohorts($payload)));
    }

    /**
     * Kohorty rozhodnutí, která s tímto doložením činnosti platí ('' = bez kohorty), podle J6AuthoritativeCalculator::activityGroup():
     * doložené kohorty vyžadují jednu z nich, bez nich žádná být nesmí.
     *
     * @return list<string>
     */
    private static function accepted(?array $payload): array
    {
        if (!self::proven($payload['evidence'] ?? null)) return [];
        $cohorts = (array) ($payload['cohorts'] ?? []);
        if ($cohorts === []) return [''];
        // Kohortu bez označení pravidla nepřijmou, i kdyby ji činnost nesla.
        return array_values(array_diff(array_map('strval', array_keys(array_filter($cohorts, self::proven(...)))), ['']));
    }

    private static function proven(mixed $evidence): bool
    {
        try {
            NonprofitTaxRules::evidence($evidence);
            return true;
        } catch (NonprofitTaxAssessmentException) {
            return false;
        }
    }

    /** @return list<string> */
    private static function cohorts(array $payload): array { return array_map('strval', array_keys((array) ($payload['cohorts'] ?? []))); }

    /**
     * Posouzení rozhodnutí řádku pravidly výpočtu ({@see J6AuthoritativeCalculator::classifyRow()}): `error` null = přijato,
     * `kind` je druh činnosti, na jehož doložení se pravidla ptala (null = rozhodnutí na činnosti nestojí).
     *
     * @return array{error:?array, kind:?string}
     */
    private static function judge(array $row, array $payload, array $rules, callable $activity): array
    {
        $used = null;
        $error = null;
        try {
            J6AuthoritativeCalculator::classifyRow($row, $payload, $rules['profile'], $rules['manual'], $rules['asserted'],
                static function (string $kind) use ($activity, &$used): ?array {
                    $used = $kind;
                    return $activity($kind);
                });
        } catch (NonprofitTaxAssessmentException $caught) {
            $error = ['code' => $caught->errorCode, 'field' => $caught->field, 'message' => $caught->getMessage()];
        }
        return ['error' => $error, 'kind' => $used];
    }

    private static function add(array &$step, string $class, string $id, array $row, ?array $mine = null, ?array $theirs = null, ?array $error = null, bool $same = false, ?string $kind = null): void
    {
        $step['counts'][$class] = ($step['counts'][$class] ?? 0) + 1;
        switch (self::effect(self::ROW_EFFECTS, $step, $class)) {
            case 'write': $step['writes'][$id] = $step['mode'] === 'save' ? [$mine, $theirs, J6SourceFactProjection::hash($row), $row, $kind] : $theirs; break;
            case 'link': $step['links'][$id] = $theirs['id']; break;
            case 'delete': $step['deletes'][] = $id; break;
        }
        $cancelled = $theirs !== null && $theirs['state'] === 'cancelled';
        if ((in_array($class, self::SILENT, true) && !$cancelled) || ($class === 'manual' && $theirs === null)) return;
        $step['items'][] = ['source_id' => $id, 'class' => $class, 'row' => self::summary($row), 'title' => $mine['payload']['title'] ?? null,
            'saved' => self::savedView($theirs), 'error' => $error] + ($same ? ['same' => true] : [])
            + ($mine !== null && $theirs !== null ? ['differences' => self::differences($mine['payload'], $theirs['payload'])] : [])
            // Zrušené jde převzít do editoru a ručním rozhodnutím nahradit uložené pro jiný stav řádku nejde: řekne se to předem.
            // Od uloženého se rozhodnutí konceptu může lišit i jen stavem řádku.
            + ($theirs !== null && ($cancelled || $mine !== null) && !hash_equals((string) $theirs['fact_hash'], J6SourceFactProjection::hash($row)) ? ['row_changed' => true] : []);
    }

    private static function addActivity(array &$step, string $class, string $kind, ?array $mine, ?array $theirs, array $more = []): void
    {
        $step['activity_items'][] = ['activity_kind_id' => $kind, 'class' => $class, 'saved' => self::savedView($theirs)] + $more
            + ($mine !== null && $theirs !== null ? ['differences' => self::differences($mine['payload'], $theirs['payload'])] : []);
        switch (self::effect(self::ACTIVITY_EFFECTS, $step, $class)) {
            case 'write': $step['activities'][$kind] = $step['mode'] === 'save' ? [$mine, $theirs] : $theirs; break;
            case 'link': $step['activity_links'][$kind] = $theirs['id']; break;
            case 'delete': $step['activity_deletes'][] = $kind; break;
        }
    }

    /** Zásah třídy v tomto průchodu; třída bez záznamu v tabulce je chyba programu a zápis zastaví. */
    private static function effect(array $effects, array $step, string $class): ?string
    {
        if (!array_key_exists($class, $effects[$step['mode']])) throw new \LogicException("Unknown period record class {$class}.");
        $effect = $effects[$step['mode']][$class];
        return $effect === 'choice' ? ($step['chosen'] ? 'write' : null) : $effect;
    }

    private static function savedView(?array $record): ?array
    {
        return $record === null ? null : ['id' => $record['id'], 'version_no' => $record['version_no'], 'state' => $record['state'],
            'payload' => $record['payload'], 'row' => $record['row'], 'author' => $record['author'], 'created_at' => $record['created_at'], 'note' => $record['note']];
    }

    /** Popis řádku pro porovnání původního a nového stavu. */
    private static function summary(array $row): array
    {
        return ['line_id' => $row['line_id'] ?? null, 'account_code' => $row['account_code'] ?? null, 'date' => $row['date'] ?? null,
            'kind' => $row['kind'] ?? null, 'amount_cents' => $row['amount_cents'] ?? null, 'activity' => $row['activity'] ?? null,
            'activity_kind_id' => $row['activity_kind_id'] ?? null, 'tax_regime' => $row['tax_regime'] ?? null,
            'group' => J6SourceGroupKey::encode(J6SourceGroupKey::of($row))];
    }

    private function result(array $step): array
    {
        // Kolik záznamů krok zapíše, smaže nebo spojí s uloženými; třídy řádků to samy neřeknou (řádek k potvrzení jen odebírá převzaté).
        $changes = 0;
        foreach (['writes', 'links', 'deletes', 'activities', 'activity_links', 'activity_deletes'] as $part) $changes += count($step[$part]);
        return ['counts' => $step['counts'], 'items' => $step['items'], 'activities' => $step['activity_items'], 'next' => $step['next'], 'changes' => $changes];
    }
}
