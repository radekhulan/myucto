<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\JournalEntryDocuments;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\DimensionSplitAllocation;
use MyInvoice\Service\Accounting\Funding\NativeCostCoverage;
use PDO;

/**
 * Nároky zdrojů, které berou náklady z hodnot dimenzí (#403), za jedno účetní období. Objekt je na jedno čtení
 * ({@see self::open()}): drží nastavení zdrojů a jejich filtry, vlastní transakci ani snímek neotevírá.
 *
 * Náklad zdroje je součet dílů řádků deníku se znaménkem podle jejich vlastních dimenzí, stejně jako ve Výsledovce. Mezi řádky se nic
 * nepřenáší a záporný díl se neořezává. Doklad (faktura i se svými dobropisy a storny) slouží jen k tomu, aby:
 * - se přímo navázaná oprava téhož období řadila do platnosti zdroje podle data původního zápisu ({@see self::relate()}),
 * - se oprava, u které z účetních dat neplyne, komu patří, ukázala k dořešení ({@see self::unresolved()}); částka se neodhaduje,
 * - šla místo dílu z dimenzí zadat ruční částka za doklad a účet ({@see self::manual()}).
 *
 * „Nákladový doklad“ je doklad, jehož původní zápisy (bez storen a dobropisů) dávají v období dohromady kladný náklad. Interní doklad, který
 * náklad jen přesouvá, a společná alokace jím nejsou.
 */
final class FundingDimensionClaims
{
    /** Účty zdroje podle role. */
    private const PREFIXES = ['action' => 'action_account_prefixes', 'funded' => 'account_prefixes'];
    /** Po tolika zápisech a dokladech se hledají vazby a čtou řádky dokladů. */
    private const LOOKUP = 2500;
    /** Nejvýš tolik řádků v jednom čtení dílů: jejich čísla jsou parametry dotazu a těch smí být 65 535. */
    private const LINES = 20000;
    /** Po tolika zápisech se čtou díly vybraných zápisů; od desetinásobku je levnější přečíst celé období. */
    private const ENTRIES = 5000;
    /** Nejvýš tolik podmínek v jednom hledání zápisů (UNION ALL). */
    private const FILTERS = 25;
    /** Mez řetězu storen; skutečné řetězy mají jednotky kroků, delší je cyklus v datech. */
    private const CHAIN = 64;

    /**
     * Důvody: `blocks` = zdroj nejde převzít do J6, `open` = výsledek zdroje není konečný.
     */
    public const REASONS = [
        'value_unavailable' => ['blocks' => true, 'open' => true],
        'value_outside_branch' => ['blocks' => true, 'open' => true],
        'income_review' => ['blocks' => true, 'open' => true],
        'exception_stale' => ['blocks' => true, 'open' => true],
        'exception_account' => ['blocks' => true, 'open' => true],
        'overclaimed' => ['blocks' => true, 'open' => true],
        'group_unreadable' => ['blocks' => true, 'open' => true],
        'unresolved_correction' => ['blocks' => true, 'open' => true],
        'later_correction' => ['blocks' => false, 'open' => false],
        'earlier_correction' => ['blocks' => false, 'open' => false],
        'unlinked_correction' => ['blocks' => false, 'open' => false],
        'discount_elsewhere' => ['blocks' => false, 'open' => false],
    ];

    /** @var array<int,array<string,mixed>> zdroj => nastavení, `action` a `funded` = klíče filtrů, `reasons` = důvody podmínek */
    private array $sources = [];
    /** @var array<int,DimensionFilter> */
    private array $filters = [];
    /** @var array<int,array<string,list<int>>> filtr => role => zdroje */
    private array $use = [];
    /** @var array<string,array<int,array{code:string,sources:array<int,array<string,mixed>>}>> doklad => účet => ruční částky zdrojů */
    private array $exceptions = [];
    /** @var ?array<int,array<int,int>> zápis => řádek => částka vazeb zdrojů bez dimenzí */
    private ?array $links = null;
    /** @var array<int,array<int,array<int,int>>> */
    private array $criteria = [];
    /** @var array<string,bool> */
    private array $matched = [];

    /** @param array{id:int,starts_on:string,ends_on:string} $period */
    private function __construct(private readonly Connection $db, private readonly int $supplier, private readonly array $period, private readonly bool $lock) {}

    /**
     * @param array<int,array<string,mixed>> $sources všechny aktivní zdroje období s podmínkami (kvůli souběhu nároků), podle id
     * @param array{id:int,starts_on:string,ends_on:string} $period
     * @param bool $lock zamykací čtení souvislostí; volající pak drží zámek období od začátku transakce
     */
    public static function open(Connection $db, DimensionService $dimensions, int $supplier, array $period, array $sources, bool $lock = false): self
    {
        $self = new self($db, $supplier, $period, $lock);
        $sets = $keys = [];
        foreach ($sources as $id => $source) {
            $conditions = $source['conditions'];
            foreach (['action' => $conditions['action'], 'funded' => self::fundedValues($conditions)] as $role => $values) {
                $values = array_column($values, 'value_id');
                sort($values, SORT_NUMERIC);
                $key = implode(',', $values);
                $keys[$key] ??= count($keys);
                $sets[$keys[$key]] = $values;
                $source[$role] = $keys[$key];
            }
            $self->sources[$id] = $source + ['reasons' => []];
        }
        ksort($self->sources, SORT_NUMERIC);
        $found = $dimensions->filtersFor($supplier, $sets);
        $self->filters = array_filter($found);
        foreach ($self->sources as &$source) {
            if ($found[$source['action']] === null || $found[$source['funded']] === null) {
                $source['action'] = $source['funded'] = null;
                $source['reasons']['value_unavailable'] = true;
            }
            if ($source['reasons'] === [] && !self::withinAction($source['conditions'], $found[$source['action']])) $source['reasons']['value_outside_branch'] = true;
        }
        unset($source);
        foreach ($self->sources as $id => $source) foreach (self::PREFIXES as $role => $_) if ($source[$role] !== null) $self->use[$source[$role]][$role][] = $id;
        $self->loadExceptions();
        return $self;
    }

    /**
     * Podmínky „hrazeno ze zdroje“: podmínky akce, kde typ uvedený i ve zúžení nahradí jeho užší hodnoty.
     *
     * @param array{action:list<array{type_id:int,value_id:int}>,funded:list<array{type_id:int,value_id:int}>} $conditions
     * @return list<array{type_id:int,value_id:int}>
     */
    public static function fundedValues(array $conditions): array
    {
        $narrowed = array_column($conditions['funded'], 'type_id');
        return [...array_filter($conditions['action'], static fn(array $c): bool => !in_array($c['type_id'], $narrowed, true)), ...$conditions['funded']];
    }

    /** Zužující hodnota typu, který je i v podmínce akce, musí ležet ve větvi akce. */
    public static function withinAction(array $conditions, DimensionFilter $action): bool
    {
        foreach ($conditions['funded'] as $condition) {
            $criterion = $action->criterion($condition['type_id']);
            if ($criterion !== null && !in_array($condition['value_id'], $criterion->valueIds, true)) return false;
        }
        return true;
    }

    // ---------------------------------------------------------------- souhrny a stránka

    /**
     * Souhrny vybraných zdrojů a pořadí jejich skupin pro stránkování ({@see self::page()}). Ostatní zdroje období se počítají jen
     * na dokladech, kterých se vybrané týkají; výsledek nezávisí na tom, které zdroje se čtou spolu.
     *
     * @param list<int> $ids @param ?array<int,list<string>> $index výstup: řaditelné klíče skupin podle zdroje
     * @return array<int,array<string,mixed>> podle zdroje
     */
    public function totals(array $ids, ?array &$index = null): array
    {
        $index = array_fill_keys($ids, []);
        $totals = array_map(static fn(array $source): array => ['claimed_cents' => 0, 'action_cents' => 0, 'group_count' => 0, 'reasons' => array_map(static fn(): array => ['count' => 1, 'cents' => 0], $source['reasons'])],
            array_intersect_key($this->sources, $index));
        foreach ($this->read($ids, false) as $doc) foreach ($doc['accounts'] as $account => $group) foreach (array_intersect_key($group['sources'], $totals) as $id => $row) {
            foreach (['claimed_cents', 'action_cents'] as $field) $totals[$id][$field] += $row[$field];
            ++$totals[$id]['group_count'];
            foreach ($row['reasons'] as $code => $cents) {
                $reason = &$totals[$id]['reasons'][$code];
                $reason = ['count' => ($reason['count'] ?? 0) + 1, 'cents' => ($reason['cents'] ?? 0) + $cents];
                unset($reason);
            }
            $index[$id][] = $row['order'] . '|' . $group['code'] . '|' . $account . '|' . $doc['key'];
        }
        foreach ($index as &$rows) sort($rows, SORT_STRING);
        return $totals;
    }

    /**
     * Skupiny zdroje podle klíčů z {@see self::totals()}, ve stejném pořadí.
     *
     * @param list<string> $index @return list<array<string,mixed>>
     */
    public function page(int $source, array $index): array
    {
        $rows = array_map(static fn(string $row): array => array_slice(explode('|', $row, 5), 3), $index);
        $docs = $this->documentsOf(array_values(array_unique(array_column($rows, 1))));
        $out = [];
        foreach ($rows as [$account, $key]) if (isset($docs[$key]['accounts'][(int) $account]['sources'][$source])) $out[] = array_diff_key(self::row($docs[$key], (int) $account, $source), ['document_entries' => true]);
        return $out;
    }

    /** Skupina jednoho zdroje bez údajů ostatních zdrojů. @return array<string,mixed> */
    private static function row(array $doc, int $account, int $source): array
    {
        $group = $doc['accounts'][$account];
        return ['key' => $doc['key'] . ':' . $account, 'document_key' => $doc['key'], 'document_type' => $doc['type'], 'document_id' => $doc['id'], 'entry_id' => $doc['entry_id'], 'date' => $doc['date'],
            'account_id' => $account, 'account_code' => $group['code'], 'document_entries' => $doc['entries']] + array_diff_key($group['sources'][$source], ['order' => true]);
    }

    /**
     * Všechny skupiny vybraných zdrojů s řádky, po dávkách.
     *
     * @param list<int> $sources @return \Generator<int,array<string,mixed>> `source_id`, `document_entries` = zápisy dokladu, a tvar {@see self::page()}
     */
    public function claims(array $sources): \Generator
    {
        foreach ($this->read($sources, true) as $doc) foreach ($doc['accounts'] as $account => $group) foreach (array_intersect_key($group['sources'], array_flip($sources)) as $source => $_) {
            yield ['source_id' => $source] + self::row($doc, $account, $source);
        }
    }

    /**
     * Doklady s nároky všech zdrojů a volnou částkou ({@see self::compute()}); doklad, který v období nemá náklad ani ruční částku, chybí.
     *
     * @param list<string> $keys @return array<string,array<string,mixed>> podle klíče dokladu
     */
    public function documentsOf(array $keys): array
    {
        $out = [];
        foreach (array_chunk($keys, self::LOOKUP) as $chunk) {
            $docs = $this->context($chunk);
            $owner = [];
            foreach ($docs as $key => $doc) foreach ($doc['entries'] as $entry => $row) if ($row['period'] === $this->period['id']) $owner[$entry] = $key;
            if ($owner !== []) foreach ($this->stream(array_keys($owner)) as $entry => $data) self::attach($docs[$owner[$entry]], $entry, $data);
            foreach ($this->finish($docs, true) as $doc) if ($doc['accounts'] !== []) $out[$doc['key']] = $doc;
        }
        return $out;
    }

    /** Účet patří mezi způsobilé účty zdroje. */
    public function eligible(int $source, string $code): bool
    {
        return self::matches($code, $this->sources[$source]['account_prefixes']);
    }

    /** Účet patří mezi účty nákladů akce zdroje. */
    public function inAction(int $source, string $code): bool
    {
        return self::matches($code, $this->sources[$source]['action_account_prefixes']);
    }

    // ---------------------------------------------------------------- čtení období

    /**
     * Doklady, na které vybrané zdroje dosáhnou podmínkou nebo ruční částkou. Doklad se vydá, jakmile proud mine jeho poslední zápis,
     * takže v paměti zůstávají jen rozečtené doklady.
     *
     * @param list<int> $ids @param bool $whole i s řádky, které zdrojům nic nedávají (detail a převzetí do J6)
     * @return \Generator<int,array<string,mixed>>
     */
    private function read(array $ids, bool $whole): \Generator
    {
        $open = $buffer = [];
        $rest = array_filter($this->exceptions, static fn(array $accounts): bool => array_any($accounts, static fn(array $account): bool => array_intersect_key($account['sources'], array_flip($ids)) !== []));
        $flush = function (bool $end) use (&$open, &$buffer, &$rest, $whole): \Generator {
            $last = $end ? PHP_INT_MAX : (int) array_key_last($buffer);
            $rows = $own = [];
            $keys = $this->keys(array_keys($buffer), $own, $rows);
            $open += $this->context(array_values(array_diff(array_unique($keys), array_keys($open))), $keys, $own, $rows);
            foreach ($buffer as $entry => $data) self::attach($open[$keys[$entry]], $entry, $data);
            $buffer = $ready = [];
            foreach ($open as $key => $doc) if ($doc['last'] <= $last) $ready[$key] = $doc;
            $open = array_diff_key($open, $ready);
            $rest = array_diff_key($rest, $ready);
            yield from $this->finish($ready, $whole);
        };
        foreach ($this->touched(array_fill_keys($ids, true)) as $entry => $data) {
            $buffer[$entry] = $data;
            if (count($buffer) === self::LOOKUP) yield from $flush(false);
        }
        yield from $flush(true);
        // Ruční částka mimo podmínky zdroje a doklad, kterému mezitím zmizely zápisy.
        foreach (array_chunk(array_map(strval(...), array_keys($rest)), self::LOOKUP) as $keys) yield from $this->documentsOf($keys);
    }

    /** Přidá dokladu řádky a díly jednoho zápisu z proudu. */
    private static function attach(array &$doc, int $entry, array $data): void
    {
        foreach ($data['lines'] as $line => [$account, $cents]) if ($cents !== 0) $doc['lines'][$line] = [$entry, $account, $cents];
        $doc['codes'] += $data['codes'];
        $doc['shares'] += $data['shares'];
    }

    /** Zápisy, na které vybrané zdroje svými podmínkami dosáhnou, i s díly „hrazeno“ ostatních zdrojů. @param array<int,true> $wanted */
    private function touched(array $wanted): \Generator
    {
        $own = $funded = [];
        foreach ($this->sources as $id => $source) if ($source['action'] !== null) {
            $funded[] = $source['funded'];
            if (isset($wanted[$id])) array_push($own, $source['action'], $source['funded']);
        }
        if ($own === []) return;
        $filters = array_values(array_unique([...$own, ...$funded]));
        if (array_diff($filters, $own) === []) {
            yield from $this->stream(null, $filters);
            return;
        }
        $entries = $this->reached($own);
        ksort($entries);
        if (count($entries) > 10 * self::ENTRIES) {
            foreach ($this->stream(null, $filters) as $entry => $data) if (isset($entries[$entry])) yield $entry => $data;
            return;
        }
        foreach (array_chunk(array_keys($entries), self::ENTRIES) as $chunk) yield from $this->stream($chunk, $filters);
    }

    /**
     * Zápisy období s nákladovým řádkem v některém z filtrů, stejné jako v {@see self::stream()}. Jen čísla zápisů, díly se
     * neskládají, proto stačí {@see DimensionFilter::lineSource()} po jednotlivých filtrech.
     *
     * @param list<int> $filters @return array<int,true>
     */
    private function reached(array $filters): array
    {
        $out = [];
        foreach (array_chunk(array_intersect_key($this->filters, array_flip($filters)), self::FILTERS) as $chunk) {
            $parts = $params = [];
            foreach ($chunk as $filter) {
                [$lines, $lineParams] = $filter->lineSource($this->supplier, 's', $this->period['starts_on'], $this->period['ends_on']);
                $parts[] = "SELECT s.entry_id, s.account_id FROM {$lines}";
                array_push($params, ...$lineParams);
            }
            $stmt = $this->db->pdo()->prepare('SELECT DISTINCT z.entry_id FROM (' . implode(' UNION ALL ', $parts) . ') z
                JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = z.account_id AND ' . self::costAccount('a') . '
                JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = z.entry_id AND e.supplier_id = ? AND e.posted_at IS NOT NULL AND e.period_id = ? AND e.source_type NOT IN (' . self::excluded() . ')');
            $stmt->execute([...$params, $this->supplier, $this->period['id']]);
            while (($entry = $stmt->fetchColumn()) !== false) $out[(int) $entry] = true;
        }
        return $out;
    }

    /**
     * Díly nákladových řádků podle filtrů, po zápisech: celé období, nebo jen vybrané zápisy (i z jiných období).
     *
     * @param ?list<int> $entries
     * @param ?list<int> $filters jen tyto filtry
     * @return \Generator<int,array{date:string,codes:array<int,string>,lines:array<int,array{0:int,1:int}>,shares:array<int,array<int,int>>}>
     */
    private function stream(?array $entries = null, ?array $filters = null): \Generator
    {
        if ($entries === null) {
            yield from $this->parts(null, $filters);
            return;
        }
        // Dávka končí vždy celým zápisem, řádky jednoho zápisu se nesmí rozdělit.
        $batch = [];
        foreach ($this->costLines($entries) as $lines) {
            if ($batch !== [] && count($batch) + count($lines) > self::LINES) {
                yield from $this->parts($batch, $filters);
                $batch = [];
            }
            array_push($batch, ...$lines);
        }
        if ($batch !== []) yield from $this->parts($batch, $filters);
    }

    /** @param ?list<int> $lineIds null = celé období @param ?list<int> $filters @return \Generator<int,array<string,mixed>> */
    private function parts(?array $lineIds, ?array $filters): \Generator
    {
        $wanted = $filters === null ? $this->filters : array_intersect_key($this->filters, array_flip($filters));
        if ($wanted === []) return;
        [$lines, $params] = $lineIds === null ? DimensionFilter::manyLineSource($wanted, $this->supplier, 'z', $this->period['starts_on'], $this->period['ends_on'])
            : DimensionFilter::manyLineSourceOf($wanted, $this->supplier, 'z', $lineIds);
        $stmt = $this->db->pdo()->prepare("SELECT z.entry_id, z.id, z.k, z.account_id, a.account_code, e.entry_date,
                ROUND(z.line_signed_amount * 100) * IF(z.side = 'debit', 1, -1), ROUND(z.signed_amount * 100) * IF(z.side = 'debit', 1, -1)
            FROM {$lines}
            JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = z.account_id AND " . self::costAccount('a') . '
            JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = z.entry_id AND e.supplier_id = ? AND e.posted_at IS NOT NULL' . ($lineIds === null ? ' AND e.period_id = ?' : '') . ' AND e.source_type NOT IN (' . self::excluded() . ')
            ORDER BY z.entry_id, z.id, z.k');
        $stmt->execute([...$params, $this->supplier, ...($lineIds === null ? [$this->period['id']] : [])]);
        $current = null;
        $data = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $entry = (int) $row[0];
            if ($entry !== $current) {
                if ($current !== null) yield $current => $data;
                $current = $entry;
                $data = ['date' => $row[5], 'codes' => [], 'lines' => [], 'shares' => []];
            }
            [$line, $account] = [(int) $row[1], (int) $row[3]];
            $data['codes'][$account] = $row[4];
            $data['lines'][$line] = [$account, (int) $row[6]];
            $data['shares'][$line][(int) $row[2]] = (int) $row[7];
        }
        if ($current !== null) yield $current => $data;
    }

    // ---------------------------------------------------------------- souvislosti dokladu

    /**
     * Doklady se zápisy všech období a vazbami oprav. Zápis patří právě k jednomu dokladu ({@see self::keys()}).
     *
     * @param list<string> $keys @param array<int,string> $known už zjištěné klíče zápisů, `$own` a `$rows` k nim
     * @return array<string,array<string,mixed>>
     */
    private function context(array $keys, array $known = [], array $own = [], array $rows = []): array
    {
        if ($keys === []) return [];
        $found = array_fill_keys($this->entriesOf($keys), true) + array_intersect($known, $keys);
        $links = [];
        for ($next = array_keys($found), $step = 0; $next !== [] && $step < self::CHAIN; ++$step) {
            $by = [];
            foreach ($this->reversals($next, true) as $link) {
                $links[$link['id'] . '/' . $link['by'] . '/' . (int) $link['whole']] ??= $link;
                $by[$link['by']] = true;
            }
            $next = array_keys(array_diff_key($by, $found));
            $found += $by;
        }
        $others = array_keys(array_diff_key($found, $rows));
        if ($others !== []) {
            $otherOwn = $otherRows = [];
            $known += $this->keys($others, $otherOwn, $otherRows);
            $own += $otherOwn;
            $rows += $otherRows;
        }
        $docs = array_fill_keys($keys, []);
        foreach ($found as $entry => $_) if (isset($known[$entry]) && isset($docs[$known[$entry]]) && $rows[$entry]['posted']) {
            $docs[$known[$entry]][$entry] = ['date' => $rows[$entry]['date'], 'period' => $rows[$entry]['period'],
                'credit_note' => $own[$entry] === $known[$entry] ? null : (int) substr((string) strstr($own[$entry], ':'), 1), 'corrects' => null, 'pair' => false, 'broken' => $rows[$entry]['broken']];
        }
        $out = [];
        $owned = [];
        foreach ($links as $link) if (isset($known[$link['id']], $known[$link['by']]) && $known[$link['id']] === $known[$link['by']]) $owned[$known[$link['id']]][] = $link;
        foreach ($docs as $key => $entries) {
            $entries = $this->relate($entries, $owned[$key] ?? []);
            $current = array_keys(array_filter($entries, fn(array $entry): bool => $entry['period'] === $this->period['id']));
            $out[$key] = ['key' => (string) $key, 'entries' => $entries, 'last' => $current === [] ? 0 : max($current), 'lines' => [], 'codes' => [], 'shares' => []];
        }
        return $out;
    }

    /**
     * Jediné místo, kde se čtou vazby storen: storno celého zápisu (`reversed_by`), oprava dvojice jednoduchého zápisu
     * (`journal_pair_reversals`), zrušení společné alokace (`joint_allocation_cancellations`) a protidoklad skladového dokladu
     * ({@see self::stockReversals()}).
     *
     * @param list<int> $entries @param bool $forward true = storna daných zápisů, false = zápisy, které dané zápisy stornují
     * @return list<array{id:int,by:int,whole:bool,source_type:string,source_id:?int,unsettled?:int,replaced?:bool}> `whole` = storno celého zápisu, ne jen dvojice, `replaced` = nový náklad je v témže zápisu
     */
    private function reversals(array $entries, bool $forward): array
    {
        $out = [];
        foreach (array_chunk($entries, self::LOOKUP) as $chunk) {
            $marks = self::marks($chunk);
            $header = 'JOIN journal_entries o FORCE INDEX (uq_je_supplier_id) ON o.supplier_id = r.supplier_id AND o.id = ';
            $stmt = $this->db->pdo()->prepare('SELECT o.id, o.reversed_by, 1, o.source_type, o.source_id, 0 FROM journal_entries o FORCE INDEX (' . ($forward ? 'uq_je_supplier_id' : 'idx_je_supplier_reversed_by') . ")
                    WHERE o.supplier_id = ? AND o." . ($forward ? 'id' : 'reversed_by') . " IN ({$marks}) AND o.reversed_by IS NOT NULL
                UNION ALL SELECT o.id, r.reversal_entry_id, 0, o.source_type, o.source_id, r.replacement_pair_no IS NOT NULL FROM journal_pair_reversals r FORCE INDEX (" . ($forward ? 'PRIMARY' : 'idx_jpr_reversal') . ") {$header} r.entry_id
                    WHERE r.supplier_id = ? AND r." . ($forward ? 'entry_id' : 'reversal_entry_id') . " IN ({$marks})
                UNION ALL SELECT o.id, c.reversal_entry_id, 1, o.source_type, o.source_id, 0 FROM " . ($forward ? 'joint_allocation_batches r FORCE INDEX (uq_joint_batch_entry) STRAIGHT_JOIN joint_allocation_cancellations c FORCE INDEX (uq_joint_cancel_batch)'
                        : 'joint_allocation_cancellations c FORCE INDEX (uq_joint_cancel_entry) STRAIGHT_JOIN joint_allocation_batches r FORCE INDEX (PRIMARY)') . " ON c.batch_id = r.id AND c.supplier_id = r.supplier_id {$header} r.journal_entry_id
                    WHERE r.supplier_id = ? AND " . ($forward ? 'r.journal_entry_id' : 'c.reversal_entry_id') . " IN ({$marks}) AND c.reversal_entry_id IS NOT NULL
                ORDER BY 1, 2");
            $stmt->execute([$this->supplier, ...$chunk, $this->supplier, ...$chunk, $this->supplier, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $by, $whole, $type, $source, $replaced]) $out[] = ['id' => (int) $id, 'by' => (int) $by, 'whole' => (bool) $whole, 'replaced' => (bool) $replaced, 'source_type' => $type, 'source_id' => $source === null ? null : (int) $source];
            array_push($out, ...$this->stockReversals($chunk, $forward));
        }
        return $out;
    }

    /**
     * Storno skladového dokladu ruší čistý stav dokladu i s jeho rozdílovými úpravami a vazbu nese jen doklad. Proběhlo-li v témže období,
     * patří úpravy k původnímu zápisu a protidoklad je ruší také; jinak jsou úpravy samostatné. `unsettled` je náklad téhož dokladu z dodatečného
     * ocenění: to rozepisuje rozdíl na víc dokladů, proto se k žádnému nepřiřazuje a protidoklad ho neruší.
     *
     * @param list<int> $entries @return list<array<string,mixed>>
     */
    private function stockReversals(array $entries, bool $forward): array
    {
        $marks = self::marks($entries);
        $stmt = $this->db->pdo()->prepare('SELECT o.id, c.journal_entry_id, a.journal_entry_id, o.source_type, o.source_id, o.period_id = r.period_id,
                (SELECT ROUND(SUM(b.amount) * 100) FROM stock_dated_cost_breakdown b FORCE INDEX (idx_sdcb_target) WHERE b.supplier_id = d.supplier_id AND b.target_document_id = d.id AND b.kind = \'expense\')
            FROM (SELECT ' . ($forward ? 's.id AS document_id FROM stock_documents s FORCE INDEX (fk_sd_entry)' : 'x.id AS document_id FROM stock_documents s FORCE INDEX (fk_sd_entry) STRAIGHT_JOIN stock_documents x FORCE INDEX (idx_sd_reversal) ON x.reversal_document_id = s.id') . "
                    WHERE s.supplier_id = ? AND s.journal_entry_id IN ({$marks})
                UNION SELECT document_id FROM stock_accounting_adjustments FORCE INDEX (uq_stock_adjustment_entry) WHERE supplier_id = ? AND journal_entry_id IN ({$marks})) k
            STRAIGHT_JOIN stock_documents d FORCE INDEX (PRIMARY) ON d.id = k.document_id AND d.supplier_id = ?
            STRAIGHT_JOIN stock_documents c FORCE INDEX (PRIMARY) ON c.id = d.reversal_document_id AND c.supplier_id = d.supplier_id
            STRAIGHT_JOIN journal_entries o FORCE INDEX (PRIMARY) ON o.id = d.journal_entry_id AND o.supplier_id = d.supplier_id
            STRAIGHT_JOIN journal_entries r FORCE INDEX (PRIMARY) ON r.id = c.journal_entry_id AND r.supplier_id = d.supplier_id
            LEFT JOIN stock_accounting_adjustments a FORCE INDEX (uq_stock_adjustment_revision) ON a.supplier_id = d.supplier_id AND a.document_id = d.id AND a.journal_entry_id IS NOT NULL AND o.period_id = r.period_id
            ORDER BY o.id, a.journal_entry_id");
        $stmt->execute([$this->supplier, ...$entries, $this->supplier, ...$entries, $this->supplier]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $by, $adjustment, $type, $source, $same, $dated]) {
            $link = ['id' => (int) $id, 'by' => (int) $by, 'whole' => true, 'source_type' => $type, 'source_id' => $source === null ? null : (int) $source];
            $out[] = $link + ($same ? ['unsettled' => (int) $dated] : []);
            if ($adjustment === null) continue;
            $out[] = ['by' => (int) $adjustment, 'whole' => false] + $link;
            $out[] = ['id' => (int) $adjustment] + $link;
        }
        return $out;
    }

    /**
     * Doplní zápisům jednoho dokladu:
     * - `corrects` = zápis, který stornuje, `pair` = jen jeho dvojici,
     * - `effective` = datum pro platnost zdroje. Storno a dobropis téhož období mají datum původního zápisu, za každé platné storno převezme
     *   datum původního zápisu právě jeden nový zápis dokladu (nejdřív nejstarší datum; je-li náhrada už v opravném zápisu, žádný další), vše ostatní má datum vlastní,
     * - `earlier` = oprava nákladu z jiného období, `later` = přímo navázaná oprava z dalšího období,
     * - `live` = zápis v období platí (není stornem ani stornovaný), `reposted` = nové zaúčtování po stornu,
     * - `unsettled` = jen u skladového dokladu stornovaného v témže období: náklad, který jeho protidoklad neruší ({@see self::stockReversals()}),
     * - `unreadable` = storna tvoří cyklus nebo řetěz delší než mez.
     *
     * @param array<int,array<string,mixed>> $entries @param list<array<string,mixed>> $links vazby z {@see self::reversals()} @return array<int,array<string,mixed>>
     */
    private function relate(array $entries, array $links): array
    {
        ksort($entries);
        $links = array_filter($links, static fn(array $link): bool => isset($entries[$link['id']], $entries[$link['by']]));
        $reversedBy = [];
        // Storno celého zápisu má přednost před opravou dvojice, mezi stejnými rozhoduje starší zápis.
        foreach ([true, false] as $whole) foreach ($links as ['id' => $id, 'by' => $by, 'whole' => $all]) if ($all === $whole) {
            if ($whole) $reversedBy[$id] ??= $by;
            if ($entries[$by]['corrects'] !== null) continue;
            $entries[$by]['corrects'] = $id;
            $entries[$by]['pair'] = !$whole;
        }
        foreach ($links as $link) if (isset($link['unsettled'])) $entries[$link['id']]['unsettled'] = $link['unsettled'];
        $original = static fn(array $entry): bool => $entry['corrects'] === null && $entry['credit_note'] === null;
        $first = [];
        foreach ($entries as $entry) if ($original($entry)) $first[$entry['period']] = min($first[$entry['period']] ?? $entry['date'], $entry['date']);
        // Kolikrát za sebou je zápis v témže období stornovaný; lichý počet = neplatí.
        $undone = static function (int $id) use ($entries, $reversedBy): int {
            for ($by = $reversedBy[$id] ?? null, $count = 0; isset($entries[$by]) && $entries[$by]['period'] === $entries[$id]['period'] && $count < self::CHAIN; ++$count) $by = $reversedBy[$by] ?? null;
            return $count;
        };
        $vacant = $posted = [];
        foreach (array_filter($links, static fn(array $link): bool => !($link['replaced'] ?? false)) as ['id' => $id, 'by' => $by]) if ($original($entries[$id]) && $entries[$id]['period'] === $entries[$by]['period'] && $undone($by) % 2 === 0) $vacant[$id . '/' . $by] = [$id, $by];
        foreach ($entries as $id => $entry) if ($original($entry)) {
            $from = null;
            foreach ($vacant as $key => [$of, $by]) if ($by < $id && isset($posted[$of]) && $entries[$of]['period'] === $entry['period'] && ($from === null || $posted[$of][0] < $posted[$vacant[$from][0]][0])) $from = $key;
            $posted[$id] = $from === null ? [$entry['date'], false] : [$posted[$vacant[$from][0]][0], true];
            unset($vacant[$from ?? '']);
        }
        // [datum, oprava jiného období, nečitelné, nové zaúčtování]
        $origin = static function (int $id) use ($entries, $first, $posted): array {
            for ($step = 0; ($corrects = $entries[$id]['corrects']) !== null; ++$step) {
                if ($step === self::CHAIN) return [$entries[$id]['date'], false, true, false];
                if ($entries[$corrects]['period'] !== $entries[$id]['period']) return [$entries[$id]['date'], true, false, false];
                $id = $corrects;
            }
            $entry = $entries[$id];
            if ($entry['credit_note'] !== null) return [$first[$entry['period']] ?? $entry['date'], $first !== [] && !isset($first[$entry['period']]), false, false];
            return [$posted[$id][0], false, false, $posted[$id][1]];
        };
        $period = $this->period['id'];
        $out = [];
        foreach ($entries as $id => $entry) {
            [$date, $earlier, $unreadable, $reposted] = $origin($id);
            $later = false;
            if ($entry['date'] > $this->period['ends_on']) {
                for ($at = $id, $step = 0; !$later && $step < self::CHAIN; ++$step) {
                    $corrects = $entries[$at]['corrects'];
                    if ($corrects === null) {
                        $later = $entries[$at]['credit_note'] !== null && isset($first[$period]);
                        $date = $first[$period] ?? $date;
                        break;
                    }
                    $later = $entries[$corrects]['period'] === $period;
                    if ($later) $date = $origin($corrects)[0];
                    $at = $corrects;
                }
            }
            $out[$id] = $entry + ['effective' => $date, 'earlier' => $earlier, 'later' => $later, 'live' => ($entry['corrects'] === null || $entry['pair']) && $undone($id) % 2 === 0, 'reposted' => $reposted, 'unreadable' => $unreadable || $entry['broken']];
        }
        return $out;
    }

    /** Zápisy dokladů podle klíče, u faktury i zápisy jejích dobropisů. @param list<string> $keys @return list<int> */
    private function entriesOf(array $keys): array
    {
        $out = $documents = [];
        foreach ($keys as $key) $documents[(string) strstr($key, ':', true)][] = (int) substr((string) strstr($key, ':'), 1);
        foreach ($documents as $type => $all) {
            foreach (array_chunk($all, self::LOOKUP) as $ids) {
                if ($type === 'purchase_invoice') $ids = [...$ids, ...$this->column("SELECT id FROM purchase_invoices FORCE INDEX (idx_pi_parent) WHERE parent_purchase_invoice_id IN (" . self::marks($ids) . ") AND supplier_id = ? AND document_kind = 'credit_note'", [...$ids, $this->supplier])];
                $marks = self::marks($ids);
                $found = match ($type) {
                    'entry' => $this->column("SELECT id FROM journal_entries FORCE INDEX (uq_je_supplier_id) WHERE supplier_id = ? AND id IN ({$marks})", [$this->supplier, ...$ids]),
                    JournalEntryDocuments::INTERNAL_DOCUMENT => $this->column("SELECT journal_entry_id FROM internal_documents WHERE supplier_id = ? AND id IN ({$marks}) AND journal_entry_id IS NOT NULL", [$this->supplier, ...$ids]),
                    default => $this->column("SELECT id FROM journal_entries FORCE INDEX (idx_je_supplier_source) WHERE supplier_id = ? AND source_type = ? AND source_id IN ({$marks})", [$this->supplier, $type, ...$ids]),
                };
                if (in_array($type, ['invoice', 'purchase_invoice'], true)) {
                    $found = [...$found, ...$this->column("SELECT entry_id FROM journal_document_postings FORCE INDEX (uq_jdp_doc_entry) WHERE supplier_id = ? AND doc_type = ? AND doc_id IN ({$marks})", [$this->supplier, $type, ...$ids]),
                        ...(new JournalEntryDocuments($this->db))->detachedEntries($this->supplier, $type, $ids)];
                } elseif ($type === 'other_item') {
                    $found = [...$found, ...$this->column("SELECT entry_id FROM journal_settlement_allocations WHERE supplier_id = ? AND doc_type = 'other_item' AND kind = 'origin' AND released_on IS NULL AND doc_id IN ({$marks})", [$this->supplier, ...$ids])];
                }
                foreach ($found as $id) $out[$id] = true;
            }
        }
        return array_keys($out);
    }

    /** @return list<int> */
    private function column(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Klíč dokladu zápisů: doklad (u dobropisu jeho faktura), jinak zdroj původního zápisu, jinak sám původní zápis. Storno patří
     * k dokladu zápisu, který ruší.
     *
     * @param list<int> $entries @param ?array<int,string> $own výstup: klíč před převedením dobropisu na fakturu
     * @param ?array<int,array{period:int,date:string,posted:bool,broken:bool}> $rows výstup: hlavičky zápisů @return array<int,string>
     */
    public function keys(array $entries, ?array &$own = null, ?array &$rows = null): array
    {
        $own = $rows = [];
        foreach (array_chunk($entries, self::LOOKUP) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT id, source_type, source_id, period_id, entry_date, posted_at IS NOT NULL AS posted FROM journal_entries FORCE INDEX (uq_je_supplier_id) WHERE supplier_id = ? AND id IN (' . self::marks($chunk) . ')' . ($this->lock ? ' LOCK IN SHARE MODE' : ''));
            $stmt->execute([$this->supplier, ...$chunk]);
            $found = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[(int) $row['id']] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'] === null ? null : (int) $row['source_id']];
                $rows[(int) $row['id']] = ['period' => (int) $row['period_id'], 'date' => $row['entry_date'], 'posted' => (bool) $row['posted']];
            }
            $owners = (new JournalEntryDocuments($this->db))->owners($this->supplier, $found);
            [$roots, $broken] = $this->roots(array_diff_key($found, $owners));
            foreach ($found as $id => $source) {
                $rows[$id]['broken'] = isset($broken[$id]);
                $root = $roots[$id] ?? ['id' => $id] + $source;
                $own[$id] = match (true) {
                    isset($owners[$id]) => $owners[$id]['type'] . ':' . $owners[$id]['id'],
                    $root['source_id'] !== null => $root['source_type'] . ':' . $root['source_id'],
                    default => 'entry:' . $root['id'],
                };
            }
        }
        return $this->invoices($own);
    }

    /**
     * Původní zápis storna bez dokladu. Storno v cyklu nebo v řetězu delším než mez ho nemá, zůstane samo a jeho doklad je nečitelný.
     *
     * @param array<int,mixed> $entries @return array{0:array<int,array{id:int,source_type:string,source_id:?int}>,1:array<int,int>} [původní zápisy, nečitelná storna]
     */
    private function roots(array $entries): array
    {
        $roots = [];
        $at = array_combine(array_keys($entries), array_keys($entries));
        for ($step = 0; $at !== []; ++$step) {
            $targets = [];
            foreach ($this->reversals(array_values(array_unique($at)), false) as $link) $targets[$link['by']] ??= ['id' => $link['id'], 'source_type' => $link['source_type'], 'source_id' => $link['source_id']];
            if ($step === self::CHAIN) {
                $broken = array_filter($at, static fn(int $id): bool => isset($targets[$id]));
                return [array_diff_key($roots, $broken), $broken];
            }
            $next = [];
            foreach ($at as $entry => $id) if (isset($targets[$id])) {
                $roots[$entry] = $targets[$id];
                $next[$entry] = $targets[$id]['id'];
            }
            $at = $next;
        }
        return [$roots, []];
    }

    /** Klíč dobropisu nahradí klíčem jeho faktury. @template K of array-key @param array<K,string> $keys @return array<K,string> */
    public function invoices(array $keys): array
    {
        $ids = [];
        foreach ($keys as $key) if (str_starts_with($key, 'purchase_invoice:')) $ids[(int) substr($key, 17)] = true;
        $parents = [];
        foreach (array_chunk(array_keys($ids), self::LOOKUP) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT id, parent_purchase_invoice_id FROM purchase_invoices FORCE INDEX (PRIMARY) WHERE supplier_id = ? AND id IN (' . self::marks($chunk) . ") AND document_kind = 'credit_note' AND parent_purchase_invoice_id IS NOT NULL");
            $stmt->execute([$this->supplier, ...$chunk]);
            $parents += $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $parents === [] ? $keys : array_map(static fn(string $key): string => str_starts_with($key, 'purchase_invoice:') && isset($parents[(int) substr($key, 17)]) ? 'purchase_invoice:' . $parents[(int) substr($key, 17)] : $key, $keys);
    }

    /**
     * Dočte, co výpočet dokladu potřebuje navíc, a spočítá ho. Všechny nákladové řádky a hodnoty dimenzí stačí číst u dokladů, kde
     * mohou výsledek změnit: záporný řádek, ruční částka, vazba zdroje bez dimenzí, pozdější oprava a řádek rozpadlý mezi zdroje.
     *
     * @param array<string,array<string,mixed>> $docs @return \Generator<int,array<string,mixed>>
     */
    private function finish(array $docs, bool $whole): \Generator
    {
        $this->loadLinks();
        $current = $later = $full = $valued = [];
        foreach ($docs as $key => $doc) {
            foreach ($doc['entries'] as $entry => $row) {
                if ($row['period'] === $this->period['id']) $current[$entry] = $key;
                elseif ($row['later']) $later[$entry] = $key;
            }
            if ($whole || isset($this->exceptions[$key])) $full[$key] = true;
        }
        foreach (array_keys(array_intersect_key($this->links, $current)) as $entry) $full[$current[$entry]] = true;
        foreach (array_chunk(array_keys($current), self::LOOKUP) as $chunk) {
            foreach ($this->column('SELECT DISTINCT l.entry_id FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = l.account_id AND ' . self::costAccount('a') . '
                WHERE l.supplier_id = ? AND l.entry_id IN (' . self::marks($chunk) . ") AND (l.side = 'credit' OR l.is_red_storno = 1)", [$this->supplier, ...$chunk]) as $entry) $full[$current[$entry]] = $valued[$current[$entry]] = true;
        }
        foreach ($docs as $key => $doc) if (!isset($valued[$key]) && array_any($doc['lines'], fn(array $line, int $id): bool => $this->divided($doc['shares'][$id] ?? [], abs($line[2])))) $valued[$key] = true;
        $laterLines = [];
        foreach ($later === [] ? [] : $this->stream(array_keys($later)) as $data) $laterLines += $data['shares'];
        // Souběh s ruční částkou nebo vazbou sčítá nároky všech zdrojů; zápisy, na které čtené zdroje nedosáhly, proud nevydal.
        $checked = array_intersect_key($this->exceptions, $docs) + array_fill_keys(array_intersect_key($current, $this->links), true);
        $missing = array_filter($current, static fn(string $key): bool => isset($checked[$key]));
        foreach (array_intersect_key($docs, $checked) as $doc) foreach ($doc['lines'] as [$entry]) unset($missing[$entry]);
        if ($missing !== []) foreach ($this->stream(array_keys($missing)) as $entry => $data) self::attach($docs[$missing[$entry]], $entry, $data);
        $entries = array_filter($current, static fn(string $key): bool => isset($full[$key])) + $later;
        foreach (array_chunk(array_keys($entries), self::LOOKUP) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT l.id, l.entry_id, l.account_id, a.account_code, ROUND(l.signed_amount * 100) * IF(l.side = 'debit', 1, -1) FROM journal_entries e FORCE INDEX (uq_je_supplier_id) JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
                JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = l.account_id AND " . self::costAccount('a') . ' WHERE e.supplier_id = ? AND e.id IN (' . self::marks($chunk) . ') AND e.source_type NOT IN (' . self::excluded() . ') AND l.amount <> 0');
            $stmt->execute([$this->supplier, ...$chunk]);
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $doc = &$docs[$entries[(int) $row[1]]];
                $doc['codes'][(int) $row[2]] = $row[3];
                $doc[isset($later[(int) $row[1]]) ? 'later' : 'lines'][(int) $row[0]] = [(int) $row[1], (int) $row[2], (int) $row[4]];
                if (isset($laterLines[(int) $row[0]])) $doc['shares'][(int) $row[0]] = $laterLines[(int) $row[0]];
                unset($doc);
            }
        }
        $owner = [];
        foreach ($docs as $key => $doc) foreach ((isset($valued[$key]) ? $doc['lines'] : []) + ($doc['later'] ?? []) as $line => $_) $owner[$line] = $key;
        $this->loadValues($docs, $owner);
        foreach ($docs as $doc) yield $this->compute($doc, $whole);
    }

    /** Řádek, na kterém se dva různé filtry „hrazeno“ mohou potkat jen v části rozpadu; ostatní souběhy pozná {@see self::shared()} z dílů. @param array<int,int> $shares */
    private function divided(array $shares, int $amount): bool
    {
        $parts = [];
        foreach ($shares as $filter => $share) if (isset($this->use[$filter]['funded']) && $share !== 0 && abs($share) < $amount) $parts[] = $filter;
        foreach ($parts as $i => $a) foreach (array_slice($parts, $i + 1) as $b) if ($this->meet($a, $b)) return true;
        return false;
    }

    /** Dva filtry se můžou potkat: v žádném společném typu nemají hodnoty zcela různé. */
    private function meet(int $a, int $b): bool
    {
        return $this->matched["$a/$b"] ??= !array_any(array_intersect_key($this->criteria($a), $this->criteria($b)), fn(array $values, int $type): bool => array_intersect_key($values, $this->criteria($b)[$type]) === []);
    }

    /**
     * Doplní `values` řádků: řádek => typ => hodnota => haléře. Středisko zadané jen textem se počítá jako hodnota, na kterou je
     * navázané, stejně jako ve filtru.
     *
     * @param array<string,array<string,mixed>> $docs @param array<int,string> $owner řádek => doklad
     */
    private function loadValues(array &$docs, array $owner): void
    {
        foreach (array_chunk(array_keys($owner), self::LOOKUP) as $chunk) {
            [$parts, $params] = DimensionSplitAllocation::linePartsSql($this->supplier, $chunk);
            $marks = self::marks($chunk);
            $stmt = $this->db->pdo()->prepare("SELECT p.line_id, p.type_id, p.value_id, ROUND(p.amount * 100) FROM ({$parts}) p
                UNION ALL SELECT l.id, d.dimension_type_id, d.dimension_value_id, ROUND(l.amount * 100) FROM journal_entry_lines l FORCE INDEX (PRIMARY) JOIN journal_entry_line_dimensions d ON d.line_id = l.id
                    WHERE l.supplier_id = ? AND l.id IN ({$marks})
                UNION ALL SELECT l.id, c.type_id, MIN(c.id), ROUND(l.amount * 100) FROM journal_entry_lines l FORCE INDEX (PRIMARY) JOIN (" . DimensionRepository::costCenterLinksSql() . ") c ON c.supplier_id = l.supplier_id AND c.code = l.cost_center
                    WHERE l.supplier_id = ? AND l.id IN ({$marks})
                      AND NOT EXISTS (SELECT 1 FROM journal_entry_line_dimensions d WHERE d.line_id = l.id AND d.dimension_type_id = c.type_id)
                      AND NOT EXISTS (SELECT 1 FROM journal_entry_line_dimension_splits d WHERE d.line_id = l.id AND d.dimension_type_id = c.type_id)
                    GROUP BY l.id, c.type_id, l.amount");
            $stmt->execute([...$params, $this->supplier, ...$chunk, $this->supplier, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$line, $type, $value, $cents]) $docs[$owner[$line]]['values'][(int) $line][(int) $type][(int) $value] = (int) $cents;
        }
    }

    private function loadLinks(): void
    {
        if ($this->links !== null) return;
        $this->links = [];
        $stmt = $this->db->pdo()->prepare("SELECT l.entry_id, l.id, SUM(x.amount_cents) FROM nonprofit_funding_work_sources s JOIN nonprofit_funding_work_allocations x ON x.supplier_id = s.supplier_id AND x.source_id = s.id AND x.status = 'active' AND x.line_id IS NOT NULL
            JOIN journal_entry_lines l FORCE INDEX (PRIMARY) ON l.id = x.linked_line_id AND l.supplier_id = x.supplier_id WHERE s.supplier_id = ? AND s.period_id = ? AND s.status = 'active' GROUP BY l.entry_id, l.id");
        $stmt->execute([$this->supplier, $this->period['id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$entry, $line, $cents]) $this->links[(int) $entry][(int) $line] = (int) $cents;
    }

    private function loadExceptions(): void
    {
        if ($this->sources === []) return;
        $stmt = $this->db->pdo()->prepare("SELECT x.id, x.source_id, x.doc_type, x.doc_id, x.account_id, x.amount_cents, x.action_cents, x.unresolved_cents, x.reason, x.row_version, COALESCE(a.account_code, '') AS account_code
            FROM nonprofit_funding_work_exceptions x FORCE INDEX (idx_nfwe_source) LEFT JOIN chart_of_accounts a ON a.id = x.account_id AND a.supplier_id = x.supplier_id
            WHERE x.supplier_id = ? AND x.source_id IN (" . self::marks($this->sources) . ") AND x.status = 'active'");
        $stmt->execute([$this->supplier, ...array_keys($this->sources)]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $account = &$this->exceptions[$row['doc_type'] . ':' . $row['doc_id']][(int) $row['account_id']];
            $account['code'] = $row['account_code'];
            $account['sources'][(int) $row['source_id']] = ['id' => (int) $row['id'], 'row_version' => (int) $row['row_version'], 'amount_cents' => (int) $row['amount_cents'],
                'action_cents' => $row['action_cents'] === null ? null : (int) $row['action_cents'], 'unresolved_cents' => (int) $row['unresolved_cents'], 'reason' => $row['reason']];
            unset($account);
        }
    }

    // ---------------------------------------------------------------- výpočet dokladu

    /**
     * Nároky všech zdrojů na doklad. `available` je čistá částka účtu v platnosti zdroje, `room_cents` kolik z účtu ještě nikdo
     * nenárokuje bez překryvu jmenovaných zdrojů, `free` kolik jde ještě navázat na řádek, `unresolved` kolik má zdroj na celém dokladu k dořešení.
     *
     * @param array<string,mixed> $doc @param bool $whole výsledek i s řádky
     * @return array{key:string,type:string,id:int,entry_id:int,date:string,unreadable:bool,unresolved:array<int,int>,entries:array<int,array<string,mixed>>,accounts:array<int,array{code:string,net_cents:int,room_cents:int,free:array<int,int>,available:array<int,int>,sources:array<int,array<string,mixed>>}>}
     */
    private function compute(array $doc, bool $whole): array
    {
        ['key' => $key, 'entries' => $entries, 'lines' => $lines, 'shares' => $shares] = $doc;
        $exceptions = $this->exceptions[$key] ?? [];
        $codes = $doc['codes'] + array_map(static fn(array $account): string => $account['code'], $exceptions);
        ksort($lines);
        uksort($codes, static fn(int $a, int $b): int => [$codes[$a], $a] <=> [$codes[$b], $b]);
        $unreadable = array_any($entries, fn(array $entry): bool => $entry['unreadable'] && $entry['period'] === $this->period['id']);

        // Součty: účet => čistá částka; zdroj => účet => díly.
        $net = $linked = $rounded = $live = $parts = $reached = $twice = $common = $spread = $order = [];
        $cost = 0;
        $undone = $exceptions === [] ? [] : self::undoneLines($entries, $lines, $shares);
        $tied = array_any($entries, fn(array $entry, int $id): bool => isset($this->links[$id]));
        foreach ($lines as $line => [$entry, $account, $cents]) {
            $head = $entries[$entry];
            $net[$account] = ($net[$account] ?? 0) + $cents;
            $linked[$account] = ($linked[$account] ?? 0) + ($this->links[$entry][$line] ?? 0);
            if ($head['corrects'] === null && $head['credit_note'] === null) $cost += $cents;
            if ($head['live']) $live[$account] = true;
            $on = [];
            foreach ($shares[$line] ?? [] as $filter => $share) if ($share !== 0) foreach ($this->use[$filter] ?? [] as $role => $sources) foreach ($sources as $id) {
                if (!$this->covers($id, $role, $codes[$account], $head['effective'])) continue;
                $part = &$parts[$id][$account];
                $part ??= ['action' => 0, 'funded' => 0, 'positive' => 0, 'kept' => 0, 'divided_action' => 0, 'divided_funded' => 0, 'earlier_action' => 0, 'earlier_funded' => 0];
                $part[$role] += $share;
                if (abs($share) < abs($cents) && !$head['earlier']) ++$part['divided_' . $role];
                if ($head['earlier']) $part['earlier_' . $role] += $share;
                if ($role === 'funded') {
                    if ($head['live'] && $share > 0) $part['positive'] += $share;
                    if ($head['live'] && $share > 0 && !isset($undone[$line])) $part['kept'] += $share;
                    $reached[$id][$account] = true;
                    $on[$id] = [$filter, $share];
                }
                unset($part);
                $order[$id] ??= $head['date'] . '|' . sprintf('%020d', $entry);
            }
            if ($whole || $tied || isset($exceptions[$account])) $spread[$account][$line] = [$on, $cents, $doc['values'][$line] ?? [], $this->links[$entry][$line] ?? 0];
            if (count($on) > 1) foreach ($on as $id => [$filter, $share]) {
                if (abs($share) < abs($cents)) $rounded[$account] = ($rounded[$account] ?? 0) + 1;
                foreach ($on as $other => [$with, $otherShare]) if ($other !== $id && !isset($exceptions[$account]['sources'][$id]) && !isset($exceptions[$account]['sources'][$other])) {
                    $both = $this->shared($filter, $share, $with, $otherShare, $cents, $doc['values'][$line] ?? []);
                    $twice[$id][$account] = ($twice[$id][$account] ?? 0) + $both;
                    if ($both !== 0 && abs($both) < abs($cents)) $common[$id][$account] = ($common[$id][$account] ?? 0) + 1;
                }
            }
        }

        $unsettled = 0;
        foreach ($entries as $entry) if (isset($entry['unsettled']) && $entry['period'] === $this->period['id']) $unsettled += abs($entry['unsettled']) + array_sum(array_map(abs(...), $net));
        $accounts = [];
        foreach ($codes as $account => $code) $accounts[$account] = ['code' => $code, 'net_cents' => $net[$account] ?? 0, 'room_cents' => 0, 'free' => [], 'available' => [], 'reached' => [], 'sources' => []];
        $manualOf = [];
        foreach ($exceptions as $account => $group) foreach ($group['sources'] as $id => $manual) $manualOf[$id][$account] = $manual;
        $unresolvedOf = $within = [];
        foreach ($whole || $exceptions !== [] ? $this->sources : array_intersect_key($this->sources, $parts) as $id => $source) {
            $available = array_map(static fn(): int => 0, $codes);
            foreach ($lines as [$entry, $account, $cents]) if ($entries[$entry]['effective'] >= $source['valid_from'] && $entries[$entry]['effective'] <= $source['valid_to']) {
                $available[$account] += $cents;
                $within[$id][$account] = true;
            }
            foreach ($available as $account => $cents) $accounts[$account]['available'][$id] = $cents;
            if (!isset($parts[$id]) && !isset($manualOf[$id])) continue;
            $own = $parts[$id] ?? [];
            foreach ($own as $account => $_) if (isset($reached[$id][$account])) $accounts[$account]['reached'][$id] = true;
            $manuals = $manualOf[$id] ?? [];
            $open = $own === [] || $unreadable ? [] : $this->unresolved($source, $doc, $own, $codes, $cost > 0);
            // Stornovaný skladový doklad má dát nulu; co po stornu zůstalo, se nikam nepřiřazuje.
            if ($unsettled > 0 && $own !== [] && !$unreadable) $open[array_key_first($own)] = ($open[array_key_first($own)] ?? 0) + $unsettled;
            $unresolvedOf[$id] = $total = array_sum($open);
            // Ruční částka spor vyřídí, jen platí-li pro jeho dnešní výši a zná-li zdroj s podílem i náklady akce (podíl mohl přibýt až po ní).
            $shared = FundingClaimMath::needsAction($source) && array_any($codes, fn(string $code): bool => $this->inAction($id, $code));
            if (array_any($manuals, static fn(array $manual): bool => $manual['unresolved_cents'] === $total && ($manual['action_cents'] !== null || !$shared))) $open = [];
            $laterCents = $own === [] ? [] : $this->laterCents($source, $doc, $codes);
            foreach ($codes as $account => $code) {
                $part = $own[$account] ?? ['action' => 0, 'funded' => 0, 'positive' => 0, 'kept' => 0, 'divided_action' => 0, 'divided_funded' => 0, 'earlier_action' => 0, 'earlier_funded' => 0];
                $manual = $manuals[$account] ?? null;
                [$claimed, $action] = $this->manual($source, $code, $part, $manual, $available[$account], $cost > 0, array_sum($net) === 0);
                $reasons = [];
                $empty = $unsettled === 0 && ($net[$account] ?? 0) === 0 && ($cost > 0 || !isset($live[$account]));
                if ($manual !== null && ($empty || !isset($within[$id][$account]))) $reasons['exception_stale'] = $manual['amount_cents'];
                if ($manual !== null && !self::matches($code, $source['account_prefixes'])) $reasons['exception_account'] = $manual['amount_cents'];
                if (($twice[$id][$account] ?? 0) > self::tolerance($common[$id][$account] ?? 0)) $reasons['overclaimed'] = min($twice[$id][$account], $part['positive']);
                if (isset($open[$account])) $reasons['unresolved_correction'] = $open[$account];
                if (($laterCents[$account] ?? 0) !== 0) $reasons['later_correction'] = $laterCents[$account];
                $earlier = $part['earlier_funded'] !== 0 ? $part['earlier_funded'] : $part['earlier_action'];
                if ($earlier !== 0) $reasons['earlier_correction'] = $earlier;
                elseif ($cost <= 0 && array_sum($net) < 0 && ($claimed < 0 || $action < 0)) $reasons['unlinked_correction'] = $claimed < 0 ? $claimed : $action;
                if ($unreadable && $own !== []) $reasons = ['group_unreadable' => $part['funded']];
                if ($claimed === 0 && $action === 0 && $reasons === [] && $manual === null && $part['positive'] === 0) continue;
                $accounts[$account]['sources'][$id] = ['net_cents' => $available[$account], 'dimension_cents' => $part['funded'], 'claimed_cents' => $claimed, 'action_cents' => $action, 'origin' => $manual === null ? 'dimension' : 'manual',
                    'later_cents' => $laterCents[$account] ?? 0, 'unresolved_cents' => $total, 'exception' => $manual, 'reasons' => $reasons, 'positive' => $part['positive'], 'order' => $order[$id] ?? $this->period['starts_on'] . '|' . sprintf('%020d', 0)];
            }
            $elsewhere = $unreadable ? 0 : $this->elsewhere($source, $doc, $codes);
            if ($elsewhere > 0) foreach ($accounts as $account => $group) if (($group['sources'][$id]['claimed_cents'] ?? 0) > 0) {
                $accounts[$account]['sources'][$id]['reasons']['discount_elsewhere'] = $elsewhere;
                break;
            }
        }

        foreach ($accounts as $account => &$group) {
            // Nárok nad čistou částku se hlídá, jen je-li v dokladu částka zadaná ručně; součet dílů z dimenzí ji dá vždy sám.
            $over = array_sum(array_column($group['sources'], 'claimed_cents')) + ($linked[$account] ?? 0) - $group['net_cents'];
            $tolerance = self::tolerance($rounded[$account] ?? 0);
            $manual = isset($exceptions[$account]) || ($linked[$account] ?? 0) > 0;
            [$overlaps, $explained, $group['free']] = $unreadable ? [[], 0, []] : $this->overlaps($group['sources'], $spread[$account] ?? [], $tolerance);
            $group['room_cents'] = $over - $explained > 0 && $over - $explained <= $tolerance ? 0 : $explained - $over;
            foreach ($group['free'] as &$free) $free = min($free, $group['room_cents']);
            unset($free);
            if ($manual) foreach ($overlaps as $id => $cents) $group['sources'][$id]['reasons']['overclaimed'] = max($cents, $group['sources'][$id]['reasons']['overclaimed'] ?? 0);
            // Co vysvětlí překryv jmenovaných zdrojů, se ostatních netýká.
            if (!$unreadable && $group['room_cents'] < 0 && $manual) foreach ($group['sources'] as &$row) {
                if ($row['claimed_cents'] > 0 || $cost <= 0 && $row['positive'] > 0 && $row['exception'] === null) $row['reasons']['overclaimed'] = max($over, $row['reasons']['overclaimed'] ?? 0);
            }
            unset($row);
            $group['sources'] = array_filter($group['sources'], static fn(array $row): bool => $row['claimed_cents'] !== 0 || $row['action_cents'] !== 0 || $row['reasons'] !== [] || $row['exception'] !== null);
            foreach ($group['sources'] as $id => &$row) {
                unset($row['positive']);
                uksort($row['reasons'], static fn(string $a, string $b): int => array_search($a, array_keys(self::REASONS), true) <=> array_search($b, array_keys(self::REASONS), true));
                if (!$whole) continue;
                $row['lines'] = $row['later_lines'] = [];
                foreach (['lines' => $lines, 'later_lines' => $doc['later'] ?? []] as $field => $from) foreach ($from as $line => [$entry, $at, $cents]) if ($at === $account) $row[$field][] = $this->describe($line, $entry, $entries[$entry], $account, $group['code'], $cents, $this->sources[$id], $shares[$line] ?? []);
            }
            unset($row);
        }
        unset($group);
        $first = $dates = $related = [];
        foreach ($lines + ($doc['later'] ?? []) as $line => [$entry, $account]) {
            $head = $entries[$entry];
            $related[$entry] ??= ['date' => $head['date'], 'line_id' => $line, 'account_id' => $account, 'later' => $head['later'], 'current' => $head['period'] === $this->period['id'], 'credit_note' => $head['credit_note'] !== null, 'corrects' => $head['corrects']];
            if ($head['period'] !== $this->period['id']) continue;
            $first[] = $entry;
            $dates[] = $head['date'];
        }
        return ['key' => $key, 'type' => (string) strstr($key, ':', true), 'id' => (int) substr((string) strstr($key, ':'), 1), 'entry_id' => $first === [] ? 0 : min($first), 'date' => $dates === [] ? $this->period['starts_on'] : min($dates),
            'unreadable' => $unreadable, 'unresolved' => $unresolvedOf, 'entries' => $related, 'accounts' => $accounts];
    }

    /**
     * Řádky, které zrušila oprava dvojice, i s jejich protějšky v opravném zápisu. Zápis po ní platí dál, proto se hledají podle účtu
     * a dílů. @return array<int,true>
     */
    private static function undoneLines(array $entries, array $lines, array $shares): array
    {
        $pairs = array_filter($entries, static fn(array $entry): bool => $entry['live'] && ($entry['pair'] ?? false) && ($entries[$entry['corrects']]['live'] ?? false));
        if ($pairs === []) return [];
        $of = $out = [];
        foreach ($lines as $line => [$entry]) $of[$entry][] = $line;
        foreach ($pairs as $id => $entry) foreach ($of[$id] ?? [] as $line) foreach ($of[$entry['corrects']] ?? [] as $original) {
            if (isset($out[$original]) || $lines[$original][1] !== $lines[$line][1]) continue;
            if (array_map(static fn(int $share): int => -$share, $shares[$line] ?? []) != ($shares[$original] ?? [])) continue;
            $out[$original] = $out[$line] = true;
            break;
        }
        return $out;
    }

    /** Kolik haléřů může dát samotné zaokrouhlení: nejvýš půl za každý sčítaný díl rozděleného řádku. Mění jen hlášení, ne částky. */
    private static function tolerance(int $divided): int
    {
        return intdiv($divided, 2);
    }

    /** Účet a datum patří zdroji v dané roli. */
    private function covers(int $source, string $role, string $code, string $date): bool
    {
        if ($date < $this->sources[$source]['valid_from'] || $date > $this->sources[$source]['valid_to']) return false;
        return $this->matched["$source:$role:$code"] ??= self::matches($code, $this->sources[$source][self::PREFIXES[$role]]);
    }

    /** Kolik z řádku berou dva zdroje zároveň, se znaménkem řádku. @param array<int,array<int,int>> $values typ => hodnota => haléře */
    private function shared(int $a, int $shareA, int $b, int $shareB, int $cents, array $values): int
    {
        if ($a === $b) return $shareA;
        if (!$this->meet($a, $b)) return 0;
        if (abs($shareA) === abs($cents)) return $shareB;
        if (abs($shareB) === abs($cents)) return $shareA;
        $criteria = $this->criteria($a);
        foreach ($this->criteria($b) as $type => $allowed) $criteria[$type] = isset($criteria[$type]) ? array_intersect_key($criteria[$type], $allowed) : $allowed;
        return self::fit($values, $criteria, abs($cents))[0] * ($cents < 0 ? -1 : 1);
    }

    /**
     * Překryv zdrojů na účtu: dohromady nárokují víc, než na kolik jejich podmínky společně dosáhnou.
     * Skupina začíná dvojicí, která se na některém řádku potká, přibere zdroje, které přesah zvětší, a vypustí ty, bez kterých není menší. Nulový nárok se nepočítá.
     * Vazba na řádek je ruční částka, která dosáhne jen na svůj řádek.
     *
     * @param array<int,array<string,mixed>> $claims nároky na účet podle zdroje @param array<int,array{0:array<int,array{0:int,1:int}>,1:int,2:array<int,array<int,int>>,3:int}> $spread řádky účtu: zdroj => [filtr, díl], částka, hodnoty, navázáno
     * @return array{0:array<int,int>,1:int,2:array<int,int>} zdroj => přesah, nejvýš jeho nárok; přesah všech těchto zdrojů dohromady; řádek => kolik na něj jde ještě navázat (záporné = o kolik je přečerpaný)
     */
    private function overlaps(array $claims, array $spread, int $tolerance): array
    {
        $claims = array_filter($claims, static fn(array $row): bool => $row['claimed_cents'] > 0);
        ksort($claims);
        // Řádky, které celé patří týmž zdrojům, se sčítají jednou.
        $merged = [];
        foreach ($spread as $line => [$on, $cents, $values]) if ($on !== []) {
            $key = array_any($on, static fn(array $part): bool => abs($part[1]) !== abs($cents)) ? $line : 'z' . implode(',', array_keys($on));
            $merged[$key] ??= [$on, 0, $values];
            $merged[$key][1] += $cents;
        }
        // Zdroj => jeho řádky; potkat se můžou jen zdroje téhož řádku, jejichž podmínky si neodporují.
        $rowsOf = $near = [];
        foreach ($merged as $line => [$on]) foreach ($on = array_intersect_key($on, $claims) as $a => [$filter]) {
            $rowsOf[$a][$line] = true;
            foreach ($on as $b => [$with]) if ($a !== $b && !isset($near[$a][$b]) && $this->meet($filter, $with)) $near[$a][$b] = true;
        }
        $cache = [];
        $reach = function (array $ids) use ($merged, $rowsOf, &$cache): int {
            ksort($ids);
            $key = implode(',', array_keys($ids));
            if (isset($cache[$key])) return $cache[$key];
            $sum = 0;
            foreach (array_replace([], ...array_values(array_intersect_key($rowsOf, $ids))) as $line => $_) {
                [$on, $cents, $values] = $merged[$line];
                $sum += is_string($line) ? $cents : $this->reach(array_column(array_intersect_key($on, $ids), 1, 0), $cents, $values);
            }
            return $cache[$key] = $sum;
        };
        $own = [];
        foreach ($claims as $id => $_) $own[$id] = $reach([$id => true]);
        $meets = static fn(int $a, int $b): bool => isset($near[$a][$b]) && $own[$a] + $own[$b] - $reach([$a => true, $b => true]) > $tolerance;
        $excess = static fn(array $ids): int => array_sum(array_column(array_intersect_key($claims, $ids), 'claimed_cents')) - $reach($ids);
        $out = $groups = [];
        foreach ($claims as $a => $_) foreach ($near[$a] ?? [] as $b => $_) {
            if ($b <= $a || array_any($groups, static fn(array $ids): bool => isset($ids[$a], $ids[$b])) || !$meets($a, $b)) continue;
            $ids = [$a => true, $b => true];
            $over = $excess($ids);
            foreach ($claims as $id => $_) if (!isset($ids[$id]) && array_any(array_keys($ids), static fn(int $in): bool => $meets($in, $id)) && ($more = $excess($ids + [$id => true])) > $over) {
                $ids[$id] = true;
                $over = $more;
            }
            foreach (array_keys($ids) as $id) if (count($ids) > 2 && ($less = $excess(array_diff_key($ids, [$id => true]))) >= $over) {
                unset($ids[$id]);
                $over = $less;
            }
            if ($over <= $tolerance) continue;
            $groups[] = $ids;
            foreach ($ids as $id => $_) $out[$id] = max($out[$id] ?? 0, min($over, $claims[$id]['claimed_cents']));
        }
        $explained = $out === [] ? 0 : $excess($out);

        // Řádek omezuje jeho vlastní částka a nejtěsnější skupina zdrojů, která na něj dosáhne, i s vazbami na jejich ostatní řádky.
        // Překryv samotných zdrojů, který je tu i bez vazeb, řádku na volném zbytku neubírá.
        $links = array_filter($spread, static fn(array $row): bool => $row[3] > 0);
        $part = fn(array $row, array $ids): int => $this->reach(array_column(array_intersect_key($row[0], $ids), 1, 0), $row[1], $row[2]);
        $tied = static fn(array $row, array $ids): int => max(0, $row[3] - $row[1] + $part($row, $ids));
        $foreign = [];
        if ($out !== []) foreach ($claims as $id => $_) if (!isset($foreign[$id])) {
            $least = array_map(static fn(int $in): int => self::tightest($in, $near, static fn(array $ids): int => -$excess($ids))[0], array_keys($met = self::met($id, $near)));
            $foreign += array_fill_keys(array_keys($met), min(0, ...$least));
        }
        $left = $free = $same = [];
        foreach ($spread as $line => $row) {
            if ($row[1] <= 0) continue;
            $free[$line] = $row[1] - $row[3];
            // Řádkům bez vazby, které celé patří svým zdrojům, zbývá stejně.
            $plain = $row[3] === 0 && !array_any($row[0], static fn(array $part): bool => abs($part[1]) !== $row[1]);
            $rest = static function (array $ids) use ($row, $plain, &$left, $excess, $part, $tied, $links): int {
                ksort($ids);
                $key = implode(',', array_keys($ids));
                $left[$key] ??= -$excess($ids) - array_sum(array_map(static fn(array $link): int => $tied($link, $ids), $links));
                return $plain ? $left[$key] : $left[$key] + $tied($row, $ids) + $row[1] - $part($row, $ids) - $row[3];
            };
            foreach (array_intersect_key($row[0], $claims) as $in => $_) {
                [$room, $ids] = $plain ? $same[$in] ??= self::tightest($in, $near, $rest) : self::tightest($in, $near, $rest);
                $over = ($foreign[$in] ?? 0) - $room;
                $free[$line] = min($free[$line], $over > 0 && $over <= $tolerance ? 0 : -$over);
                if ($row[3] > 0 && $over > $tolerance) foreach ($ids as $id => $_) $out[$id] = max($out[$id] ?? 0, min(-$room, $claims[$id]['claimed_cents']));
            }
        }
        return [$out, $explained, $free];
    }

    /** Zdroj a všechny, s kterými se může potkat, i přes jiné zdroje. @param array<int,array<int,bool>> $near @return array<int,true> */
    private static function met(int $source, array $near): array
    {
        for ($all = [$source => true], $next = [$source]; $next !== [];) foreach ($near[array_pop($next)] ?? [] as $id => $_) if (!isset($all[$id])) {
            $all[$id] = true;
            $next[] = $id;
        }
        return $all;
    }

    /**
     * Skupina zdrojů s daným zdrojem, které zbývá nejmíň. Čím víc zdrojů skupina má, tím víc další zdroj ubere; zdroj, který nic neubere
     * ani té největší, proto do ní nepatří, a zdroj, který ubere i té nejmenší, ano. Zkoušet obojí je potřeba jen u zbylých.
     *
     * @param array<int,array<int,bool>> $near s kým se zdroj může potkat @param \Closure(array<int,true>):int $rest kolik skupině zbývá
     * @param ?array<int,true> $in @param ?array<int,true> $all @return array{0:int,1:array<int,true>}
     */
    private static function tightest(int $source, array $near, \Closure $rest, ?array $in = null, ?array $all = null): array
    {
        $in ??= [$source => true];
        $all ??= self::met($source, $near);
        $least = $rest($in);
        $most = $rest($all);
        for ($changed = true; $changed;) {
            $changed = false;
            foreach (array_diff_key($all, $in) as $id => $_) {
                if (($without = $rest(array_diff_key($all, [$id => true]))) <= $most) {
                    unset($all[$id]);
                    $most = $without;
                } elseif (($with = $rest($in + [$id => true])) <= $least) {
                    $in[$id] = true;
                    $least = $with;
                } else continue;
                $changed = true;
            }
        }
        $open = array_key_first(array_diff_key($all, $in));
        if ($open === null) return [$least, $in];
        $with = self::tightest($source, $near, $rest, $in + [$open => true], $all);
        $without = self::tightest($source, $near, $rest, $in, array_diff_key($all, [$open => true]));
        return $with[0] < $without[0] ? $with : $without;
    }

    /** Na kolik z řádku dosáhne aspoň jeden z filtrů, se znaménkem řádku. @param array<int,int> $shares filtr => díl @param array<int,array<int,int>> $values */
    private function reach(array $shares, int $cents, array $values): int
    {
        if (array_any($shares, static fn(int $share): bool => abs($share) === abs($cents))) return $cents;
        $filters = array_keys($shares);
        foreach ($filters as $i => $a) foreach (array_slice($filters, $i + 1) as $b) if ($this->meet($a, $b)) return (int) round(self::union(array_map($this->criteria(...), $filters), $values, abs($cents)) * $cents);
        return array_sum($shares);
    }

    /** Podíl řádku, který splní aspoň jednu sadu podmínek. @param list<array<int,array<int,int>>> $sets @param array<int,array<int,int>> $values */
    private static function union(array $sets, array $values, int $amount): float
    {
        if ($sets === []) return 0.0;
        if (in_array([], $sets, true)) return 1.0;
        $type = array_key_first($sets[0]);
        $sum = 0.0;
        foreach (($values[$type] ?? []) + [0 => $amount - array_sum($values[$type] ?? [])] as $value => $cents) {
            if ($cents === 0) continue;
            $rest = [];
            foreach ($sets as $set) if (!isset($set[$type]) || isset($set[$type][$value])) $rest[] = array_diff_key($set, [$type => true]);
            $sum += $cents / $amount * self::union($rest, $values, $amount);
        }
        return $sum;
    }

    /**
     * Díl řádku, který podmínkám patří, a díl, kterému některá hodnota chybí a vyplněné podmínkám neodporují.
     *
     * @param array<int,array<int,int>> $values @param array<int,array<int,int>> $criteria @return array{0:int,1:int}
     */
    private static function fit(array $values, array $criteria, int $amount): array
    {
        $inside = $possible = (float) $amount;
        foreach ($criteria as $type => $allowed) {
            $in = array_sum(array_intersect_key($values[$type] ?? [], $allowed));
            $inside *= $in / $amount;
            $possible *= ($in + $amount - array_sum($values[$type] ?? [])) / $amount;
        }
        return [(int) round($inside), (int) round($possible) - (int) round($inside)];
    }

    /**
     * K dořešení u zdroje, který z dokladu něco bere, a jen u nákladového dokladu: účet => částka.
     * a) Řádky účtu, kterým chybí hodnota a jejichž vyplněné hodnoty podmínce neodporují, jsou dohromady záporné. Storno a nové zaúčtování
     *    neoznačeného řádku se tím vyruší samy.
     * b) Díl zdroje za celý doklad je záporný; patří k účtu, kde je nejnižší.
     * Oprava nákladu z jiného období se sem nepočítá, má vlastní upozornění. Haléře ze zaokrouhlení dílů se nehlásí.
     *
     * @param array<int,array<string,int>> $parts @param array<int,string> $codes @return array<int,int>
     */
    private function unresolved(array $source, array $doc, array $parts, array $codes, bool $costs): array
    {
        if (!$costs) return [];
        $out = [];
        foreach (self::PREFIXES as $role => $_) {
            $missing = $divided = [];
            foreach ($doc['lines'] as $line => [$entry, $account, $cents]) {
                $head = $doc['entries'][$entry];
                if ($head['earlier'] || !isset($doc['values']) || !$this->covers($source['id'], $role, $codes[$account], $head['effective'])) continue;
                $open = self::fit($doc['values'][$line] ?? [], $this->criteria($source[$role]), abs($cents))[1];
                $missing[$account] = ($missing[$account] ?? 0) + $open * ($cents < 0 ? -1 : 1);
                if ($open !== 0 && $open !== abs($cents)) $divided[$account] = ($divided[$account] ?? 0) + 1;
            }
            foreach ($missing as $account => $cents) if ($cents < -self::tolerance($divided[$account] ?? 0)) $out[$account] = max($out[$account] ?? 0, -$cents);
        }
        $below = [];
        foreach (self::PREFIXES as $role => $_) {
            $sums = array_map(static fn(array $part): int => $part[$role] - $part['earlier_' . $role], $parts);
            if (array_sum($sums) < min(-self::tolerance(array_sum(array_column($parts, 'divided_' . $role))), array_sum($below))) $below = $sums;
        }
        if ($below !== []) {
            $account = array_search(min($below), $below, true);
            $out[$account] = ($out[$account] ?? 0) - array_sum($below);
        }
        return $out;
    }

    /** Přímo navázané opravy z dalšího období, které zdroji patří nebo patřit můžou. @param array<int,string> $codes @return array<int,int> účet => haléře */
    private function laterCents(array $source, array $doc, array $codes): array
    {
        $out = [];
        foreach ($doc['later'] ?? [] as $line => [$entry, $account, $cents]) foreach (['funded', 'action'] as $role) {
            if (!$this->covers($source['id'], $role, $codes[$account], $doc['entries'][$entry]['effective'])) continue;
            $out[$account] = ($out[$account] ?? 0) + array_sum(self::fit($doc['values'][$line] ?? [], $this->criteria($source[$role]), abs($cents))) * ($cents < 0 ? -1 : 1);
            break;
        }
        return $out;
    }

    /** Záporný náklad dokladu na účtech, které zdroj nehradí, a jeho hodnoty podmínce neodporují (sleva zaúčtovaná jinam). @param array<int,string> $codes */
    private function elsewhere(array $source, array $doc, array $codes): int
    {
        if (!isset($doc['values']) || $source['account_prefixes'] === [] || $source['funded'] === null) return 0;
        $sums = [];
        foreach ($doc['lines'] as $line => [$entry, $account, $cents]) {
            $head = $doc['entries'][$entry];
            if ($head['earlier'] || self::matches($codes[$account], $source['account_prefixes']) || $head['effective'] < $source['valid_from'] || $head['effective'] > $source['valid_to']) continue;
            $sums[$account] = ($sums[$account] ?? 0) + array_sum(self::fit($doc['values'][$line] ?? [], $this->criteria($source['funded']), abs($cents))) * ($cents < 0 ? -1 : 1);
        }
        return -array_sum(array_filter($sums, static fn(int $cents): bool => $cents < 0));
    }

    /**
     * Hrazeno a náklady akce skupiny. Náklady akce jsou jen na účtech akce; ruční částka je na nich zvýší nejméně na hrazenou, jinde jen
     * když je uživatel vyplní. Ruční částka nahradí díl „hrazeno“, nejvýš do čisté částky účtu. Nula podle součtu nákladů dokladu: nákladový
     * doklad i samostatné snížení vyřadí celé, u přesunu (součet nula) jen kladné díly. Záporné tam ubývají dál, jinak by přesunutý
     * náklad zůstal i v původním dokladu. Náklady akce tam snižuje vždy, ani zadat jinak je nejde.
     *
     * @param array<string,int> $part @param ?array<string,mixed> $manual @param bool $costs nákladový doklad @param bool $moves náklady celého dokladu dají nulu
     * @return array{0:int,1:int}
     */
    private function manual(array $source, string $code, array $part, ?array $manual, int $net, bool $costs, bool $moves): array
    {
        if ($manual === null) return [$part['funded'], $part['action']];
        $limit = max(0, $net);
        $claimed = match (true) {
            !self::matches($code, $source['account_prefixes']) => 0,
            $manual['amount_cents'] === 0 && !$costs && $moves => $part['funded'] - $part['kept'],
            default => min($manual['amount_cents'], $limit),
        };
        $action = match (true) {
            $costs && $manual['action_cents'] !== null => max($claimed, min($manual['action_cents'], $limit)),
            !self::matches($code, $source['action_account_prefixes']) => $part['action'],
            $costs => min(max($part['action'], $claimed), $limit),
            $claimed > 0 => max($part['action'], $claimed),
            default => $part['action'],
        };
        return [$claimed, $action];
    }

    /** Řádek skupiny pro detail a převzetí do J6. @param array<string,mixed> $head zápis řádku @param array<int,int> $shares */
    private function describe(int $line, int $entry, array $head, int $account, string $code, int $cents, array $source, array $shares): array
    {
        $share = fn(string $role): int => $source[$role] !== null && $this->covers($source['id'], $role, $code, $head['effective']) ? $shares[$source[$role]] ?? 0 : 0;
        return ['line_id' => $line, 'entry_id' => $entry, 'period_id' => $head['period'], 'date' => $head['date'], 'effective_date' => $head['effective'], 'account_id' => $account, 'signed_cents' => $cents,
            'action_share_cents' => $share('action'), 'funded_share_cents' => $share('funded'),
            'role' => match (true) { $head['corrects'] !== null => 'reversal', $head['credit_note'] !== null => 'credit_note', $head['reposted'] => 'reposted', default => 'original' },
            'corrects_entry_id' => $head['corrects'], 'credit_note_id' => $head['credit_note']];
    }

    // ---------------------------------------------------------------- pomocné

    /** @return array<int,array<int,int>> typ => povolené hodnoty filtru */
    private function criteria(int $filter): array
    {
        if (isset($this->criteria[$filter])) return $this->criteria[$filter];
        $out = [];
        foreach ($this->filters[$filter]->criteria() as $criterion) $out[$criterion->typeId] = array_flip($criterion->valueIds);
        return $this->criteria[$filter] = $out;
    }

    /** @param list<string> $prefixes */
    private static function matches(string $code, array $prefixes): bool
    {
        if ($prefixes === []) return true;
        foreach ($prefixes as $prefix) if (str_starts_with($code, $prefix)) return true;
        return false;
    }

    /** Nákladové řádky podle zápisu. @param list<int> $entries @return array<int,list<int>> */
    private function costLines(array $entries): array
    {
        $out = [];
        foreach (array_chunk($entries, self::LOOKUP) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT l.id, l.entry_id FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = l.account_id AND ' . self::costAccount('a') . ' WHERE l.supplier_id = ? AND l.entry_id IN (' . self::marks($chunk) . ')');
            $stmt->execute([$this->supplier, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $entry) $out[(int) $entry][] = (int) $id;
        }
        ksort($out);
        return $out;
    }

    /** Nákladové účty, které čte i J6 (5 bez 59). */
    private static function costAccount(string $alias): string
    {
        return "{$alias}.account_code LIKE '5%' AND {$alias}.account_code NOT LIKE '59%'";
    }

    private static function excluded(): string
    {
        return "'" . implode("','", NativeCostCoverage::EXCLUDED_INCOME_SOURCES) . "'";
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
