<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\JournalEntryDocuments;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\DimensionSplitAllocation;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\Funding\NativeCostCoverage;
use MyInvoice\Service\Accounting\PostingException;
use PDO;

/**
 * Nároky zdrojů, které berou náklady z hodnot dimenzí (#403), za jedno účetní období. Objekt je na jedno čtení
 * ({@see self::open()}): drží nastavení zdrojů a jejich filtry, vlastní transakci ani snímek neotevírá.
 *
 * Skupina = doklad a účet. Doklad určuje {@see CostCorrections} (u faktury všechny její zápisy a dobropisy), nad ním
 * u ostatních zápisů jejich doklad nebo zdroj, bez dokladu původní zápis. Výpočet skupiny ({@see self::compute()}):
 * čistá částka po opravách v období, díl z dimenzí a místo něj případně ruční výjimka. Komu patří záporné řádky dokladu, určuje jen
 * {@see FundingDocumentParts}.
 * Oprava zaúčtovaná až po konci období částku nemění, dokud ji uživatel nevypořádá.
 *
 * Nárok se počítá dvakrát: `claimed` po vypořádání pozdějších oprav a `closing` bez něj (stav ke konci období pro J6).
 *
 * Proudem se sčítá jen zápis, u kterého je doloženo, že je jediným zápisem svého dokladu a nemá opravu, dobropis, alokaci, výjimku
 * ani vazbu na řádek ({@see self::proven()}). Všechno ostatní jde po dávkách přes `CostCorrections`. Obě cesty musí dát stejný výsledek
 * a zápis smí být jen v jedné; kdyby byl v obou, zdroj dostane blokující důvod `counted_twice`.
 */
final class FundingDimensionClaims
{
    /** Účty zdroje podle role. */
    private const PREFIXES = ['action' => 'action_account_prefixes', 'funded' => 'account_prefixes'];
    private const BATCH = 500;
    /** Po tolika zápisech a dokladech se hledají vazby dokladů. */
    private const LOOKUP = 2500;
    /** Nejvýš tolik řádků v jednom čtení dílů: jejich čísla jsou parametry dotazu a těch smí být 65 535. */
    private const LINES = 20000;
    /** Po tolika zápisech se čtou díly vybraných zápisů; od desetinásobku je levnější přečíst celé období. */
    private const ENTRIES = 5000;
    /** Nejvýš tolik podmínek v jednom hledání zápisů (UNION ALL). */
    private const FILTERS = 25;

    /**
     * Důvody: `blocks` = zdroj nejde převzít do J6, `open` = výsledek zdroje není konečný.
     */
    public const REASONS = [
        'value_unavailable' => ['blocks' => true, 'open' => true],
        'value_outside_branch' => ['blocks' => true, 'open' => true],
        'income_review' => ['blocks' => true, 'open' => true],
        'later_income_review' => ['blocks' => false, 'open' => true],
        'exception_stale' => ['blocks' => true, 'open' => true],
        'exception_account' => ['blocks' => true, 'open' => true],
        'overclaimed' => ['blocks' => true, 'open' => true],
        'counted_twice' => ['blocks' => true, 'open' => true],
        'group_unreadable' => ['blocks' => true, 'open' => true],
        'later_correction' => ['blocks' => false, 'open' => true],
        'unlinked_correction' => ['blocks' => false, 'open' => false],
        'correction_without_value' => ['blocks' => false, 'open' => false],
        'transferred' => ['blocks' => false, 'open' => false],
        'moved_from_other_period' => ['blocks' => false, 'open' => false],
    ];

    /** @var array<int,array<string,mixed>> zdroj => nastavení, `action` a `funded` = klíče filtrů, `reasons` = důvody podmínek */
    private array $sources = [];
    /** @var array<int,DimensionFilter> */
    private array $filters = [];
    /** @var array<string,array<int,array{code:string,sources:array<int,array<string,array<string,mixed>>>}>> doklad => účet => výjimky zdrojů podle druhu */
    private array $exceptions = [];
    /** @var ?array<int,true> zápisy období s opravou, dobropisem, alokací, výjimkou nebo vazbou */
    private ?array $affected = null;
    /** @var array<int,array<int,array<int,int>>> */
    private array $criteria = [];
    /** @var ?array<int,list<array<int,int>>> */
    private ?array $branches = null;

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
        $wanted = array_fill_keys($ids, true);
        $index = array_fill_keys($ids, []);
        $totals = array_intersect_key($this->emptyTotals(), $wanted);
        $use = $this->filterUse();
        $slow = $counted = [];
        foreach ($this->sorted($this->touched($wanted)) as $entry => [$data, $proven]) {
            if (!$proven || ($groups = $this->plain($data, $use)) === null) {
                $slow[] = $entry;
                continue;
            }
            $counted[$entry] = implode(',', array_keys(array_intersect_key($groups, $wanted)));
            foreach (array_intersect_key($groups, $wanted) as $id => $accounts) foreach ($accounts as $account => [$claimed, $action]) {
                foreach (['claimed_cents' => $claimed, 'closing_claimed_cents' => $claimed, 'action_cents' => $action, 'closing_action_cents' => $action, 'group_count' => 1] as $field => $value) $totals[$id][$field] += $value;
                $index[$id][] = $data['date'] . '|' . sprintf('%020d', $entry) . '|' . $data['codes'][$account] . '|' . $account . '|';
            }
        }
        $exceptions = array_filter($this->exceptions, static fn(array $accounts): bool => array_any($accounts, static fn(array $account): bool => array_intersect_key($account['sources'], $wanted) !== []));
        foreach ($this->documents($this->keys($slow), null, $exceptions) as $doc) {
            $this->assertCountedOnce($doc, $counted, $totals);
            foreach ($doc['accounts'] as $account => $group) foreach (array_intersect_key($group['sources'], $totals) as $id => $row) {
                foreach (['claimed_cents', 'action_cents', 'closing_claimed_cents', 'closing_action_cents'] as $field) $totals[$id][$field] += $row[$field];
                ++$totals[$id]['group_count'];
                foreach ($row['reasons'] as $code => $cents) {
                    $reason = &$totals[$id]['reasons'][$code];
                    $reason = ['count' => ($reason['count'] ?? 0) + 1, 'cents' => ($reason['cents'] ?? 0) + $cents];
                    unset($reason);
                }
                $index[$id][] = $doc['date'] . '|' . sprintf('%020d', $doc['entry_id']) . '|' . $group['code'] . '|' . $account . '|' . $doc['key'];
            }
        }
        foreach ($index as &$rows) sort($rows, SORT_STRING);
        return $totals;
    }

    /** @return array<int,array<string,mixed>> */
    private function emptyTotals(): array
    {
        return array_map(static fn(array $source): array => ['claimed_cents' => 0, 'action_cents' => 0, 'closing_claimed_cents' => 0, 'closing_action_cents' => 0, 'group_count' => 0,
            'reasons' => array_map(static fn(): array => ['count' => 1, 'cents' => 0], $source['reasons'])], $this->sources);
    }

    /**
     * Skupiny zdroje podle klíčů z {@see self::totals()}, ve stejném pořadí.
     *
     * @param list<string> $index @return list<array<string,mixed>>
     */
    public function page(int $source, array $index): array
    {
        $entries = $keys = [];
        foreach ($index as $row) {
            [, $entry, , , $key] = explode('|', $row, 5);
            if ($key === '') $entries[(int) $entry] = true;
            else $keys[$key] = true;
        }
        // Zápis může patřit k víc dokladům (společná alokace), doklad z dohledané cesty proto určuje klíč, ne zápis.
        $entryKeys = $this->keys(array_keys($entries));
        $found = [];
        foreach ($this->documentsOf(array_keys($entries), array_map(strval(...), array_keys($keys))) as $doc) {
            foreach ($doc['accounts'] as $account => $group) if (isset($group['sources'][$source])) $found[$doc['key'] . '|' . $account] = array_diff_key(self::row($doc, $account, $source), ['document_entries' => true]);
        }
        $out = [];
        foreach ($index as $row) {
            [, $entry, , $account, $key] = explode('|', $row, 5);
            if (($item = $found[($key !== '' ? $key : $entryKeys[(int) $entry] ?? '') . '|' . $account] ?? null) !== null) $out[] = $item;
        }
        return $out;
    }

    /** Skupina jednoho zdroje bez údajů ostatních zdrojů. @return array<string,mixed> */
    private static function row(array $doc, int $account, int $source): array
    {
        $group = $doc['accounts'][$account];
        $row = $group['sources'][$source];
        unset($group['sources']);
        return ['key' => $doc['key'] . ':' . $account, 'document_key' => $doc['key'], 'document_type' => $doc['type'], 'document_id' => $doc['id'], 'entry_id' => $doc['entry_id'], 'date' => $doc['date'],
            'account_id' => $account, 'account_code' => $group['code'], 'document_entries' => $doc['entries']] + $row;
    }

    /**
     * Všechny skupiny vybraných zdrojů s řádky a rozdělením, po dávkách.
     *
     * @param list<int> $sources @return \Generator<int,array<string,mixed>> `source_id`, `document_entries` = zápisy dokladu, a tvar {@see self::page()}
     */
    public function claims(array $sources): \Generator
    {
        $wanted = array_flip($sources);
        $use = $this->filterUse();
        $slow = $shares = $counted = [];
        $ignored = array_fill_keys($sources, ['reasons' => []]);
        $plain = $plainShares = [];
        foreach ($this->sorted($this->stream()) as $entry => [$data, $proven]) {
            if (!$proven || ($groups = $this->plain($data, $use)) === null) {
                $slow[] = $entry;
                $shares += $data['shares'];
            } elseif (array_intersect_key($groups, $wanted) !== []) {
                $plain[] = $entry;
                $counted[$entry] = '';
                $plainShares += $data['shares'];
                if (count($plain) < self::BATCH) continue;
                yield from $this->rows($this->simple($plain, $plainShares), $wanted);
                $plain = $plainShares = [];
            }
        }
        if ($plain !== []) yield from $this->rows($this->simple($plain, $plainShares), $wanted);
        yield from $this->rows((function () use ($slow, $shares, $counted, $ignored): \Generator {
            foreach ($this->documents($this->keys($slow), $shares, $this->exceptions) as $doc) {
                // Díly zápisu sečteného proudem tu nejsou, doklad se kvůli blokujícímu důvodu dočte celý.
                if (array_intersect_key($counted, $doc['entries']) !== []) $doc = $this->documentsOf([], [$doc['key']])[$doc['key']] ?? $doc;
                $this->assertCountedOnce($doc, $counted, $ignored);
                yield $doc;
            }
        })(), $wanted);
    }

    /** @param iterable<array<string,mixed>> $docs @param array<int,int> $wanted */
    private function rows(iterable $docs, array $wanted): \Generator
    {
        foreach ($docs as $doc) foreach ($doc['accounts'] as $account => $group) foreach (array_intersect_key($group['sources'], $wanted) as $source => $_) {
            yield ['source_id' => $source] + self::row($doc, $account, $source);
        }
    }

    /**
     * Doklady daných zápisů a klíčů s nároky všech zdrojů a volnou částkou ({@see self::compute()}).
     *
     * @param list<int> $entries @param list<string> $keys @return array<string,array<string,mixed>> podle klíče dokladu
     */
    public function documentsOf(array $entries, array $keys = []): array
    {
        $out = [];
        foreach ($this->documents([...$this->keys($entries), ...$keys], null) as $doc) $out[$doc['key']] = $doc;
        return $out;
    }

    /** Účet patří mezi způsobilé účty zdroje. */
    public function eligible(int $source, string $code): bool
    {
        return self::matches($code, $this->sources[$source]['account_prefixes']);
    }

    // ---------------------------------------------------------------- zápis bez souvislostí

    /** Zápisy proudu s tím, jestli smí jít bez dohledání souvislostí; rozhoduje se po dávkách. @return \Generator<int,array{0:array<string,mixed>,1:bool}> */
    private function sorted(iterable $stream): \Generator
    {
        $flush = function (array $buffer): \Generator {
            $proven = $this->proven(array_keys($buffer));
            foreach ($buffer as $entry => $data) yield $entry => [$data, isset($proven[$entry])];
        };
        $buffer = [];
        foreach ($stream as $entry => $data) {
            $buffer[$entry] = $data;
            if (count($buffer) < self::LOOKUP) continue;
            yield from $flush($buffer);
            $buffer = [];
        }
        if ($buffer !== []) yield from $flush($buffer);
    }

    /**
     * Zápisy, u kterých je doloženo, že stojí samy: bez opravy, řádku snižujícího náklady, dobropisu, alokace, výjimky a vazby na řádek a jejich doklad nemá
     * přes žádnou vazbu (zdroj zápisu, skupina zaúčtování, odpojený zápis, interní doklad) jiný zápis, ani v jiném období.
     * Co se nedoloží, dohledá se celé: chybějící vazba tak může výpočet jen zpomalit, ne zdvojit náklad.
     *
     * @param list<int> $entries @return array<int,true>
     */
    private function proven(array $entries): array
    {
        $entries = array_keys(array_diff_key(array_fill_keys($entries, true), $this->affected()));
        if ($entries !== []) $entries = array_values(array_diff($entries, $this->column('SELECT DISTINCT l.entry_id FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = l.account_id AND ' . self::costAccount('a') . "
            WHERE l.supplier_id = ? AND l.entry_id IN (" . self::marks($entries) . ") AND (l.side = 'credit' OR l.is_red_storno = 1)", [$this->supplier, ...$entries])));
        if ($entries === []) return [];
        // Zápis se počítá k dokladu, kterému patří, i k tomu, na který sám odkazuje.
        $sources = [];
        $owners = $this->keys($entries, $sources);
        $related = $this->entriesOf(array_values(array_unique([...$owners, ...$sources])));
        $others = array_values(array_diff($related, $entries));
        $otherSources = [];
        $otherOwners = $this->keys($others, $otherSources);
        $count = [];
        foreach ([...$entries, ...$others] as $entry) foreach (array_unique([$owners[$entry] ?? $otherOwners[$entry] ?? '', $sources[$entry] ?? $otherSources[$entry] ?? '']) as $key) $count[$key] = ($count[$key] ?? 0) + 1;
        $found = array_fill_keys($related, true);
        $out = [];
        foreach ($entries as $entry) if (isset($found[$entry], $owners[$entry], $sources[$entry]) && $count[$owners[$entry]] === 1 && $count[$sources[$entry]] === 1) $out[$entry] = true;
        return $out;
    }

    /**
     * Pojistka výsledku: doklad s dohledanými souvislostmi nesmí nést zápis, který už se sečetl proudem. Zdroje na obou stranách
     * dostanou blokující důvod, dvojí součet nikdy neprojde tiše.
     *
     * @param array<int,string> $counted zápis sečtený proudem => jeho zdroje @param array<int,array<string,mixed>> $totals
     */
    private function assertCountedOnce(array &$doc, array $counted, array &$totals): void
    {
        $twice = array_intersect_key($counted, $doc['entries']);
        if ($twice === []) return;
        foreach (array_filter(explode(',', implode(',', $twice))) as $id) if (isset($totals[(int) $id])) $totals[(int) $id]['reasons']['counted_twice'] ??= ['count' => 1, 'cents' => 0];
        foreach ($doc['accounts'] as &$group) foreach ($group['sources'] as &$row) $row['reasons']['counted_twice'] = $row['closing_claimed_cents'];
    }

    /** @return array<int,array{0:list<int>,1:list<int>}> filtr => [zdroje, jejichž náklady akce určuje; zdroje, kterým určuje hrazeno] */
    private function filterUse(): array
    {
        $use = [];
        foreach ($this->sources as $id => $source) foreach (['action', 'funded'] as $role => $name) if ($source[$name] !== null) $use[$source[$name]][$role][] = $id;
        return $use;
    }

    /**
     * Nároky na zápis bez oprav, alokací, výjimek a vazeb: čistá částka je součet řádků, doklad má jediné datum. Null = zdroje
     * dohromady chtějí víc, než nesou řádky, které výpočet vidí; doklad se pak dohledá celý.
     *
     * @return ?array<int,array<int,array{0:int,1:int}>> zdroj => účet => [hrazeno, náklady akce]
     */
    private function plain(array $data, array $use): ?array
    {
        $out = $net = $claimed = [];
        foreach ($data['lines'] as $line => [$account, $cents]) {
            $net[$account] = ($net[$account] ?? 0) + $cents;
            foreach ($data['shares'][$line] as $filter => $share) foreach ($use[$filter] as $role => $sources) foreach ($sources as $id) {
                $source = $this->sources[$id];
                if ($data['date'] < $source['valid_from'] || $data['date'] > $source['valid_to']) continue;
                if (!self::matches($data['codes'][$account], $source[$role === 0 ? 'action_account_prefixes' : 'account_prefixes'])) continue;
                $out[$id][$account] ??= [0, 0];
                if ($role === 1) {
                    $out[$id][$account][0] += $share;
                    $claimed[$account] = ($claimed[$account] ?? 0) + $share;
                } else {
                    $out[$id][$account][1] += $share;
                }
            }
        }
        foreach ($claimed as $account => $cents) if ($cents > $net[$account]) return null;
        foreach ($out as $id => $accounts) foreach ($accounts as $account => [$funded, $action]) {
            if ($funded === 0 && $action === 0) unset($out[$id][$account]);
            else $out[$id][$account][1] = max($action, $funded);
        }
        return array_filter($out);
    }

    /** @param list<string> $prefixes */
    private static function matches(string $code, array $prefixes): bool
    {
        if ($prefixes === []) return true;
        foreach ($prefixes as $prefix) if (str_starts_with($code, $prefix)) return true;
        return false;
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
     * Zápisy období, u kterých nestačí jejich vlastní řádky: storna, společné alokace i zrušené, vazba zdroje bez dimenzí a doklad
     * s výjimkou. Řádek snižující náklady, dobropis a doklad s více zápisy pozná {@see self::proven()} jen u čtených zápisů; hledat je
     * tady by znamenalo číst řádky a faktury firmy za všechny roky.
     *
     * @return array<int,true>
     */
    private function affected(): array
    {
        if ($this->affected !== null) return $this->affected;
        $s = $this->supplier;
        $p = $this->period['id'];
        $queries = [
            // Storna a opravy dvojic, původní zápis i oprava.
            ['SELECT id FROM journal_entries FORCE INDEX (idx_je_supplier_reversed_by) WHERE supplier_id = ? AND reversed_by IS NOT NULL AND period_id = ?', [$s, $p]],
            ['SELECT r.id FROM journal_entries o FORCE INDEX (idx_je_supplier_reversed_by) JOIN journal_entries r FORCE INDEX (PRIMARY) ON r.id = o.reversed_by AND r.period_id = ? WHERE o.supplier_id = ? AND o.reversed_by IS NOT NULL', [$p, $s]],
            ...array_map(static fn(string $column): array => ["SELECT e.id FROM journal_pair_reversals r JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = r.{$column} AND e.period_id = ? WHERE r.supplier_id = ?", [$p, $s]], ['entry_id', 'reversal_entry_id']),
            // Společné alokace, jejich zdroje a zrušení.
            ['SELECT e.id FROM joint_allocation_batches b JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = b.journal_entry_id AND e.period_id = ? WHERE b.supplier_id = ?', [$p, $s]],
            ['SELECT e.id FROM joint_allocation_cancellations c JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = c.reversal_entry_id AND e.period_id = ? WHERE c.supplier_id = ?', [$p, $s]],
            // Zrušení nárok na zdrojový řádek smaže, zdroj zrušené dávky zná jen její snímek.
            ["SELECT e.id FROM joint_allocation_cancellations c JOIN joint_allocation_batches b ON b.supplier_id = c.supplier_id AND b.id = c.batch_id
                JOIN JSON_TABLE(b.snapshot_json, '$.plan.sources[*]' COLUMNS(line_id BIGINT UNSIGNED PATH '$.source_line_id')) j JOIN journal_entry_lines l FORCE INDEX (PRIMARY) ON l.id = j.line_id AND l.supplier_id = c.supplier_id
                JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = l.entry_id AND e.period_id = ? WHERE c.supplier_id = ?", [$p, $s]],
            ['SELECT e.id FROM joint_allocation_source_claims c JOIN journal_entry_lines l FORCE INDEX (PRIMARY) ON l.id = c.line_id JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = l.entry_id AND e.period_id = ? WHERE c.supplier_id = ?', [$p, $s]],
            ["SELECT x.entry_id FROM nonprofit_funding_work_allocations x JOIN nonprofit_funding_work_sources w ON w.supplier_id = x.supplier_id AND w.id = x.source_id AND w.status = 'active' AND w.period_id = ?
                WHERE x.supplier_id = ? AND x.status = 'active'", [$p, $s]],
        ];
        $out = [];
        foreach ($queries as [$sql, $params]) {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(int) $id] = true;
        }
        if ($this->exceptions !== []) $out += array_fill_keys($this->entriesOf(array_keys($this->exceptions)), true);
        return $this->affected = $out;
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

    /** Klíč dokladu zápisů: doklad (u dobropisu jeho faktura), jinak zdroj zápisu, jinak sám zápis. @param list<int> $entries @param ?array<int,string> $sources výstup: klíč podle samotného odkazu zápisu @return array<int,string> */
    public function keys(array $entries, ?array &$sources = null): array
    {
        $out = $raw = [];
        foreach (array_chunk($entries, self::LOOKUP) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT id, source_type, source_id FROM journal_entries FORCE INDEX (uq_je_supplier_id) WHERE supplier_id = ? AND id IN (' . self::marks($chunk) . ')');
            $stmt->execute([$this->supplier, ...$chunk]);
            $found = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $found[(int) $row['id']] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'] === null ? null : (int) $row['source_id']];
            $owners = (new JournalEntryDocuments($this->db))->owners($this->supplier, $found);
            foreach ($found as $id => $source) {
                $out[$id] = self::key($owners[$id] ?? null, $source['source_type'], $source['source_id'], $id);
                $raw[$id] = self::key(null, $source['source_type'], $source['source_id'], $id);
            }
        }
        $sources = $this->invoices($raw);
        return $this->invoices($out);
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

    /** @param ?array{type:string,id:int} $owner */
    private static function key(?array $owner, string $type, ?int $id, int $entry): string
    {
        return match (true) {
            $owner !== null => $owner['type'] . ':' . $owner['id'],
            $id !== null => $type . ':' . $id,
            default => 'entry:' . $entry,
        };
    }

    /**
     * Doklady s dohledanými opravami, po dávkách. Doklad se vždy sestaví ze všech svých zápisů; storno nebo alokace může vést
     * k dokladu, který v seznamu není. Vadné vazby oprav (zacyklené storno, poškozený snímek alokace)
     * vyřadí jen svůj doklad; chyba databáze projde ven.
     *
     * @param array<string> $keys @param ?array<int,array<int,int>> $shares řádek => filtr => díl; null = dočíst k dokladům
     * @param ?array<string,mixed> $exceptions doklady výjimek, které už žádný zápis mít nemusí; s nimi se doplní i doklady souvislostí
     * @return \Generator<int,array<string,mixed>>
     */
    private function documents(array $keys, ?array $shares, ?array $exceptions = null): \Generator
    {
        $queue = array_fill_keys($keys, true);
        if ($exceptions !== null) $queue += array_fill_keys(array_keys($exceptions), true);
        $done = [];
        while ($queue !== []) {
            $batch = array_slice($queue, 0, self::BATCH, true);
            $queue = array_diff_key($queue, $batch);
            $done += $batch;
            $others = [];
            yield from $this->batch(array_map(strval(...), array_keys($batch)), $shares, $others);
            if ($exceptions !== null) $queue += array_diff_key($others, $done);
        }
    }

    /** @param list<string> $keys @param array<string,true> $others výstup: doklady, ke kterým vedly opravy a alokace */
    private function batch(array $keys, ?array $shares, array &$others): \Generator
    {
        $entries = $this->entriesOf($keys);
        try {
            $docs = $this->corrected($entries);
        } catch (PostingException|JointAllocationException $e) {
            if (TransactionFailure::lockConflict($e)) throw $e;
            if (count($keys) > 1) {
                foreach (array_chunk($keys, intdiv(count($keys) + 1, 2)) as $half) yield from $this->batch($half, $shares, $others);
                return;
            }
            $docs = [$keys[0] => ['key' => $keys[0], 'groups' => $this->ownLines($entries), 'unreadable' => true]];
        }
        $others += array_fill_keys(array_keys($docs), true);
        $wanted = [];
        foreach ($keys as $key) if (isset($docs[$key]) || isset($this->exceptions[$key])) $wanted[$key] = $docs[$key] ?? ['key' => $key, 'groups' => []];
        $lines = $own = [];
        foreach ($wanted as $doc) foreach ($doc['groups'] as $group) foreach ($group['lines'] as $line) if ($line['period_id'] === $this->period['id']) {
            $lines[] = $line['line_id'];
            $own[$line['entry_id']] = $line['date'];
        }
        $links = $this->links($lines);
        if ($shares === null) {
            $shares = [];
            if ($own !== []) foreach ($this->stream(array_keys($own)) as $data) $shares += $data['shares'];
        }
        $shares += $this->laterShares($wanted);
        $this->loadValues($wanted);
        foreach ($wanted as $doc) yield $this->compute($doc, $shares, $links);
    }

    /** @param list<int> $entries @return array<string,array<string,mixed>> */
    private function corrected(array $entries): array
    {
        $corrections = CostCorrections::forLines($this->db, $this->supplier, array_merge(...array_values($this->costLines($entries))), $this->period, $this->lock);
        $docs = [];
        foreach ($corrections->costGroups() as $name => $group) {
            $group['lines'] = array_values(array_filter($group['lines'], static fn(array $line): bool => !in_array($line['source_type'], NativeCostCoverage::EXCLUDED_INCOME_SOURCES, true)));
            if ($group['lines'] === []) continue;
            $key = self::key($group['owner'], $group['origin']['type'], $group['origin']['id'], $group['root']);
            $docs[$key] ??= ['key' => $key, 'groups' => []];
            $docs[$key]['groups'][$name] = $group;
        }
        return $docs;
    }

    /**
     * Doklady zápisů bez souvislostí, jen z jejich vlastních řádků.
     *
     * @param list<int> $entries @return \Generator<int,array<string,mixed>>
     */
    private function simple(array $entries, array $shares): \Generator
    {
        $keys = $this->keys($entries);
        foreach ($this->ownLines($entries) as $name => $group) yield $this->compute(['key' => $keys[$group['root']], 'groups' => [$name => $group]], $shares, []);
    }

    /** Skupiny ve tvaru {@see CostCorrections::costGroups()} sestavené z vlastních řádků zápisů. @param list<int> $entries @return array<string,array<string,mixed>> */
    private function ownLines(array $entries): array
    {
        $out = [];
        foreach (array_chunk($entries, self::BATCH) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT l.id, l.entry_id, l.account_id, a.account_code, e.entry_date, e.source_type, ROUND(l.signed_amount * 100) * IF(l.side = 'debit', 1, -1) AS cents
                FROM journal_entries e FORCE INDEX (uq_je_supplier_id) JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
                JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = l.account_id AND " . self::costAccount('a') . '
                WHERE e.supplier_id = ? AND e.id IN (' . self::marks($chunk) . ') AND e.period_id = ? AND e.posted_at IS NOT NULL AND e.source_type NOT IN (' . self::excluded() . ') AND l.amount <> 0 ORDER BY e.id, l.id');
            $stmt->execute([$this->supplier, ...$chunk, $this->period['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $entry = (int) $row['entry_id'];
                $cents = (int) $row['cents'];
                $group = $out['entry:' . $entry] ?? ['root' => $entry, 'linked' => true, 'cap_cents' => 0, 'lines' => []];
                $group['cap_cents'] += $cents;
                $group['lines'][] = ['line_id' => (int) $row['id'], 'entry_id' => $entry, 'period_id' => $this->period['id'], 'date' => $row['entry_date'], 'source_type' => $row['source_type'], 'account_id' => (int) $row['account_id'],
                    'account_code' => $row['account_code'], 'cents' => $cents, 'root_period' => $this->period['id'], 'root_date' => $row['entry_date'], 'note' => null, 'corrects' => null, 'source' => null, 'moved' => false, 'usable' => $cents > 0];
                $out['entry:' . $entry] = $group;
            }
        }
        return $out;
    }

    /** Nákladové řádky podle zápisu. @param list<int> $entries @return array<int,list<int>> */
    private function costLines(array $entries): array
    {
        $out = [];
        foreach (array_chunk($entries, self::BATCH) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT l.id, l.entry_id FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) JOIN chart_of_accounts a FORCE INDEX (PRIMARY) ON a.id = l.account_id AND ' . self::costAccount('a') . ' WHERE l.supplier_id = ? AND l.entry_id IN (' . self::marks($chunk) . ')');
            $stmt->execute([$this->supplier, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $entry) $out[(int) $entry][] = (int) $id;
        }
        return $out;
    }

    /** Díly oprav z dalších období: o kolik vypořádání sníží náklady akce. @return array<int,array<int,int>> */
    private function laterShares(array $docs): array
    {
        $entries = $filters = [];
        foreach ($this->sources as $source) if ($source['action'] !== null) $filters[$source['action']] = true;
        foreach ($docs as $doc) {
            foreach ($doc['groups'] as $group) foreach ($group['lines'] as $line) if ($line['date'] > $this->period['ends_on']) $entries[$line['entry_id']] = true;
        }
        $out = [];
        if ($entries !== []) foreach ($this->stream(array_keys($entries), array_keys($filters)) as $data) $out += $data['shares'];
        return $out;
    }

    /** Částky vazeb zdrojů bez dimenzí na řádcích. @param list<int> $lines @return array<int,int> */
    private function links(array $lines): array
    {
        $out = [];
        foreach (array_chunk($lines, self::BATCH) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT x.linked_line_id, SUM(x.amount_cents) FROM nonprofit_funding_work_allocations x JOIN nonprofit_funding_work_sources s ON s.supplier_id = x.supplier_id AND s.id = x.source_id AND s.status = 'active'
                WHERE x.supplier_id = ? AND x.status = 'active' AND x.line_id IS NOT NULL AND x.linked_line_id IN (" . self::marks($chunk) . ') GROUP BY x.linked_line_id');
            $stmt->execute([$this->supplier, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$line, $sum]) $out[(int) $line] = (int) $sum;
        }
        return $out;
    }

    private function loadExceptions(): void
    {
        if ($this->sources === []) return;
        $stmt = $this->db->pdo()->prepare("SELECT x.id, x.source_id, x.kind, x.doc_type, x.doc_id, x.account_id, x.amount_cents, x.later_cents, x.reason, x.row_version, COALESCE(a.account_code, '') AS account_code
            FROM nonprofit_funding_work_exceptions x FORCE INDEX (idx_nfwe_source) LEFT JOIN chart_of_accounts a ON a.id = x.account_id AND a.supplier_id = x.supplier_id
            WHERE x.supplier_id = ? AND x.source_id IN (" . self::marks($this->sources) . ") AND x.status = 'active'");
        $stmt->execute([$this->supplier, ...array_keys($this->sources)]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $account = &$this->exceptions[$row['doc_type'] . ':' . $row['doc_id']][(int) $row['account_id']];
            $account['code'] = $row['account_code'];
            $account['sources'][(int) $row['source_id']][$row['kind']] = ['id' => (int) $row['id'], 'row_version' => (int) $row['row_version'], 'amount_cents' => (int) $row['amount_cents'],
                'later_cents' => $row['later_cents'] === null ? null : (int) $row['later_cents'], 'reason' => $row['reason']];
            unset($account);
        }
    }

    // ---------------------------------------------------------------- výpočet dokladu

    /**
     * Nároky všech zdrojů na doklad. `available` je čistá částka účtu v platnosti zdroje, `room_cents` kolik z ní ještě nikdo nenárokuje.
     *
     * @param array{key:string,groups:array<string,array<string,mixed>>,unreadable?:bool} $doc
     * @param array<int,array<int,int>> $shares @param array<int,int> $links
     * @return array{key:string,type:string,id:int,entry_id:int,date:string,unreadable:bool,accounts:array<int,array{code:string,net_cents:int,room_cents:int,available:array<int,int>,sources:array<int,array<string,mixed>>}>}
     */
    private function compute(array $doc, array $shares, array $links): array
    {
        $key = (string) $doc['key'];
        $exceptions = $this->exceptions[$key] ?? [];
        $codes = array_map(static fn(array $account): string => $account['code'], $exceptions);
        $lines = [];
        foreach ($doc['groups'] as $name => $group) foreach ($group['lines'] as $line) {
            $lines[$line['line_id']] = $line + ['group' => $name];
            $codes[$line['account_id']] = $line['account_code'];
        }
        ksort($lines);
        uksort($codes, static fn(int $a, int $b): int => [$codes[$a], $a] <=> [$codes[$b], $b]);
        $split = isset($doc['values']);
        $scopes = $views = [];
        $scope = function (?array $source) use (&$scopes, $doc, $codes): array {
            [$from, $to] = $source === null ? [$this->period['starts_on'], $this->period['ends_on']] : [$source['valid_from'], $source['valid_to']];
            return $scopes["$from|$to"] ??= $this->scope($doc, $codes, $from, $to);
        };
        // Doklad očima zdroje a role; bez zdroje celý, s `$union` očima několika zdrojů dohromady.
        $view = function (?array $source, string $role = 'funded', array $union = [], array $excluded = [], string $parts = 'parts', ?int $before = null) use (&$views, $scope, $codes): array {
            $of = $source === null ? array_map(fn(int $id): array => $this->sources[$id], $union) : [$source];
            $key = "$parts|$role|" . ($source === null ? '' : $source['valid_from'] . $source['valid_to']);
            foreach ($of as $one) $key .= '|' . $one[$role] . ':' . implode(',', $one[self::PREFIXES[$role]]);
            $key .= '|' . implode(',', array_keys($excluded)) . '|' . $before;
            if (isset($views[$key])) return $views[$key];
            $selectors = array_map(fn(array $one): array => $this->selector($one, $role, $codes), $of);
            if ($selectors === []) $selectors = [['criteria' => [], 'accounts' => array_map(static fn(): bool => true, $codes)]];
            return $views[$key] = $scope($source)[$parts]->view($selectors, $excluded, $before);
        };
        $full = $split ? $view(null) : $scope(null);
        $rows = [];
        foreach ($this->sources as $id => $source) {
            $own = array_map(static fn(array $account): array => $account['sources'][$id] ?? [], $exceptions);
            $rows[$id] = !empty($doc['unreadable']) ? $this->unreadableRows($source, $lines, $shares, array_filter($own))
                : $this->sourceRows($source, $scope($source), $split ? $view : null, $lines, $shares, $codes, $own, str_starts_with($key, 'purchase_invoice:'));
        }
        $accounts = [];
        foreach ($codes as $account => $code) {
            $sources = [];
            foreach ($rows as $id => $byAccount) if (isset($byAccount[$account])) $sources[$id] = $byAccount[$account];
            $accounts[$account] = ['code' => $code, 'net_cents' => $full['net'][$account], 'room_cents' => max(0, $full['net'][$account]),
                'available' => array_map(static fn(array $source): int => ($split && $source['funded'] !== null ? $view($source) : $scope($source))['net'][$account], $this->sources), 'sources' => $sources];
        }
        if (empty($doc['unreadable'])) {
            foreach (['claimed_cents' => 'assigned', 'closing_claimed_cents' => 'closing_assigned'] as $field => $assigned) $this->assign($accounts, $field, $assigned, $doc, $scope, $split ? $view : null, $lines, $shares, $links);
            if ($split) $this->unassigned($accounts, $view);
        }
        foreach ($accounts as &$group) $group['sources'] = array_filter($group['sources'], static fn(array $row): bool => $row['reasons'] !== [] || empty($row['idle']));
        unset($group);
        $dates = $entries = $related = [];
        foreach ($lines as $lineId => $line) {
            $related[$line['entry_id']] ??= ['date' => $line['date'], 'line_id' => $lineId, 'account_id' => $line['account_id'], 'later' => $line['date'] > $this->period['ends_on'], 'current' => $line['period_id'] === $this->period['id'],
                'credit_note' => $line['note'] !== null, 'corrects' => $line['corrects'], 'allocation' => $line['source'] !== null];
            if ($line['period_id'] !== $this->period['id']) continue;
            $dates[] = $line['date'];
            $entries[] = $line['entry_id'];
        }
        foreach ($accounts as &$group) foreach ($group['sources'] as $id => &$row) {
            $row['lines'] = $row['later_lines'] = [];
            foreach ($lines as $lineId => $line) if ($codes[$line['account_id']] === $group['code'] && $line['account_id'] === $row['account_id']) $row[$line['date'] > $this->period['ends_on'] ? 'later_lines' : 'lines'][] = $this->describe($line, $this->sources[$id], $shares[$lineId] ?? [], $row, $lines);
            unset($row['account_id'], $row['idle'], $row['positive_cents']);
        }
        unset($group, $row);
        return ['key' => $key, 'type' => (string) strstr($key, ':', true), 'id' => (int) substr((string) strstr($key, ':'), 1), 'entry_id' => $entries === [] ? 0 : min($entries),
            'date' => $dates === [] ? $this->period['starts_on'] : min($dates), 'unreadable' => !empty($doc['unreadable']), 'entries' => $related, 'accounts' => $accounts];
    }

    /** Výběr zdroje pro {@see FundingDocumentParts}. @param array<int,string> $codes @return array{criteria:array<int,array<int,mixed>>,accounts:array<int,bool>} */
    private function selector(array $source, string $role, array $codes): array
    {
        return ['criteria' => $source[$role] === null ? [] : $this->criteria($source[$role]), 'accounts' => array_map(static fn(string $code): bool => self::matches($code, $source[self::PREFIXES[$role]]), $codes)];
    }

    /** @return array<int,array<int,int>> typ => povolené hodnoty filtru */
    private function criteria(int $filter): array
    {
        if (isset($this->criteria[$filter])) return $this->criteria[$filter];
        $out = [];
        foreach ($this->filters[$filter]->criteria() as $criterion) $out[$criterion->typeId] = array_flip($criterion->valueIds);
        return $this->criteria[$filter] = $out;
    }

    /** Typy dimenzí, podle kterých některý zdroj období vybírá, a jejich větve. @return array<int,list<array<int,int>>> */
    private function branches(): array
    {
        if ($this->branches !== null) return $this->branches;
        $out = [];
        foreach (array_keys($this->filters) as $filter) foreach ($this->criteria($filter) as $type => $values) $out[$type][implode(',', array_keys($values))] = $values;
        ksort($out);
        return $this->branches = array_map(array_values(...), $out);
    }

    /**
     * Stav dokladu pro zdroj s danou platností. O platnosti rozhoduje datum původního zápisu, oprava jde s ním; dobropis se počítá,
     * je-li v platnosti aspoň jeden platný zápis jeho faktury.
     *
     * Doklad se zápornými řádky (`values`) dělí {@see FundingDocumentParts}: `parts` ke konci období, `settled` i s pozdějšími opravami.
     *
     * @param array<string,mixed> $doc @param array<int,string> $codes účty v pevném pořadí
     * @return array{net:array<int,int>,later:array<int,int>,raw:array<int,int>,lines:array<int,true>,later_lines:array<int,true>,moved:array<int,true>,parts:?FundingDocumentParts,settled:?FundingDocumentParts}
     */
    private function scope(array $doc, array $codes, string $from, string $to): array
    {
        $zero = array_map(static fn(): int => 0, $codes);
        $raw = $net = $later = $capped = $zero;
        $lines = $laterLines = $moved = $split = $settled = [];
        $period = $this->period['id'];
        $inside = static fn(array $line): bool => $line['root_period'] === $period && $line['root_date'] >= $from && $line['root_date'] <= $to;
        foreach ($doc['groups'] as $group) {
            // Dobropis faktury s nákladem řídí faktura, dobropis bez původního nákladu jeho vlastní datum.
            $invoice = $group['linked'] && array_any($group['lines'], static fn(array $line): bool => $line['note'] === null && $line['corrects'] === null && $line['cents'] > 0 && $inside($line));
            $sums = $zero;
            foreach ($group['lines'] as $line) {
                if ($line['moved']) {
                    if ($line['period_id'] === $period) $moved[$line['line_id']] = true;
                    continue;
                }
                if (!($line['note'] !== null && $group['linked'] ? $invoice : $inside($line))) continue;
                $now = $line['period_id'] === $period;
                if ($now) {
                    $lines[$line['line_id']] = true;
                    $sums[$line['account_id']] += $line['cents'];
                } elseif ($line['date'] > $this->period['ends_on']) {
                    $laterLines[$line['line_id']] = true;
                    $later[$line['account_id']] += $line['cents'];
                } else {
                    continue;
                }
                if (!isset($doc['values'])) continue;
                $settled[] = $part = ['account' => $line['account_id'], 'cents' => $line['cents'], 'correction' => $group['linked'] && ($line['note'] !== null || $line['corrects'] !== null), 'values' => $doc['values'][$line['line_id']] ?? []];
                if ($now) $split[] = $part;
            }
            $kept = array_sum($sums) > 0 ? FundingClaimMath::cap($sums, $group['cap_cents']) : $sums;
            foreach ($sums as $account => $cents) {
                $raw[$account] += $cents;
                $net[$account] += $kept[$account];
                $capped[$account] += $kept[$account] - $cents;
            }
        }
        $parts = fn(array $lines): FundingDocumentParts => new FundingDocumentParts($lines, $this->branches(), str_starts_with((string) $doc['key'], 'purchase_invoice:'), $capped, $zero);
        return ['net' => $net, 'later' => $later, 'raw' => $raw, 'lines' => $lines, 'later_lines' => $laterLines, 'moved' => $moved,
            'parts' => isset($doc['values']) ? $now = $parts($split) : null, 'settled' => match (true) { !isset($doc['values']) => null, $laterLines === [] => $now, default => $parts($settled) }];
    }

    /**
     * Dokladům, které nesou záporný řádek, doplní `values`: řádek => typ => hodnota => haléře. Středisko zadané jen textem se
     * počítá jako hodnota, na kterou je navázané, stejně jako ve filtru.
     *
     * @param array<string,array<string,mixed>> $docs
     */
    private function loadValues(array &$docs): void
    {
        $owner = [];
        foreach ($docs as $key => $doc) {
            $lines = array_filter(array_merge(...array_values(array_map(static fn(array $group): array => $group['lines'], $doc['groups']))), static fn(array $line): bool => !$line['moved']);
            if (!empty($doc['unreadable']) || !array_any($lines, static fn(array $line): bool => $line['cents'] < 0)) continue;
            $docs[$key]['values'] = [];
            foreach ($lines as $line) $owner[$line['line_id']] = $key;
        }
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

    /**
     * Skupiny dokladu pro jeden zdroj; skupina, na kterou zdroj nic nemá, chybí.
     *
     * @param array<string,mixed> $scope @param ?callable $view pohled zdroje na doklad se zápornými řádky, jinak null
     * @param array<int,array<string,array<string,mixed>>> $exceptions účet => druh => výjimka
     * @return array<int,array<string,mixed>>
     */
    private function sourceRows(array $source, array $scope, ?callable $view, array $lines, array $shares, array $codes, array $exceptions, bool $invoice): array
    {
        $zero = array_map(static fn(): int => 0, $codes);
        $action = $funded = $laterAction = $zero;
        $touched = $moved = [];
        foreach (self::PREFIXES as $role => $prefixes) {
            if ($source[$role] === null) continue;
            foreach ([[$scope['lines'], &$$role], ...($role === 'action' ? [[$scope['later_lines'], &$laterAction]] : [])] as [$ids, &$sums]) {
                foreach ($ids as $line => $_) {
                    $share = $shares[$line][$source[$role]] ?? 0;
                    $account = $lines[$line]['account_id'];
                    if ($share === 0 || !self::matches($codes[$account], $source[$prefixes])) continue;
                    $sums[$account] += $share;
                    $touched[$account] = true;
                }
                unset($sums);
            }
            foreach ($scope['moved'] as $line => $_) {
                $share = $shares[$line][$source[$role]] ?? 0;
                if ($share > 0 && self::matches($codes[$lines[$line]['account_id']], $source[$prefixes])) $moved[$lines[$line]['account_id']] = max($moved[$lines[$line]['account_id']] ?? 0, $share);
            }
        }
        $excluded = array_filter($exceptions, static fn(array $kinds): bool => ($kinds['manual']['amount_cents'] ?? null) === 0);
        ['net' => $nets, 'later' => $laters, 'raw' => $raw] = $scope;
        $actionNets = $nets;
        $positive = $dimension = $zero;
        if ($view !== null && $source['funded'] !== null) {
            $seen = $view($source);
            ['claim' => $dimension, 'net' => $nets, 'positive' => $positive] = $seen;
            $settledNets = $view($source, parts: 'settled', before: $seen['outside'])['net'];
            // Pozdější oprava smí náklad snížit nejvýš na nulu, stejně jako oprava v období.
            if (array_sum($nets) >= 0) $settledNets = FundingClaimMath::transfer($settledNets, false);
            foreach ($nets as $account => $cents) {
                $laters[$account] = $settledNets[$account] - $cents;
                $raw[$account] = $cents - $seen['transferred'][$account];
            }
            // Ruční nula u přesunu vyřadí jen náklad; co ze zdroje odešlo jinam, ubývá dál, jinak by zůstalo i v původním dokladu.
            $funded = $excluded === [] || $invoice ? $dimension : $view($source, excluded: array_filter($excluded, static fn(int $account): bool => $positive[$account] > 0, ARRAY_FILTER_USE_KEY))['claim'];
            ['claim' => $action, 'net' => $actionNets, 'outside' => $outside] = $view($source, 'action');
            $settledAction = $view($source, 'action', parts: 'settled', before: $outside)['claim'];
        } else {
            foreach ($nets as $account => $cents) {
                $settledAction[$account] = min($action[$account] + $laterAction[$account], $cents + $laters[$account]);
                $action[$account] = min($action[$account], $cents);
                $dimension[$account] = $funded[$account] = min($funded[$account], $cents);
            }
        }
        $out = [];
        foreach ($codes as $account => $_) {
            $net = $nets[$account];
            $later = $laters[$account];
            $manual = $exceptions[$account]['manual'] ?? null;
            $settlement = $exceptions[$account]['settlement'] ?? null;
            // Zúžené účty zdroje ruční částku nezruší, jen přestane platit a čeká na kontrolu.
            $ineligible = $manual !== null && !self::matches($codes[$account], $source['account_prefixes']);
            $claimed = match (true) { $manual === null => $funded[$account], $ineligible => 0, $manual['amount_cents'] === 0 => $positive[$account] > 0 ? min(0, $funded[$account]) : 0, default => min($manual['amount_cents'], $net) };
            // Hrazený náklad je i nákladem akce: ruční částka a účet, který do nákladů akce jinak nepatří. Díl z dimenzí akce obsahuje
            // vždycky, jen přeúčtování uvnitř akce ho v jednom dokladu může mít vyšší; náklady akce se tím nezvyšují.
            $outsideAction = !self::matches($codes[$account], $source['action_account_prefixes']);
            $covered = $claimed > 0 && ($manual !== null || $outsideAction || $view === null);
            $cost = match (true) { $covered => max($action[$account], $claimed), $claimed < 0 && $outsideAction => $claimed, default => $action[$account] };
            $settled = $settlement === null ? $claimed : min($claimed, $settlement['amount_cents']);
            $matched = $settlement !== null && $settlement['later_cents'] === $later;
            $settledCost = $matched && $net >= 0 ? ($covered && $settled > 0 ? max($settled, $settledAction[$account]) : $settledAction[$account]) : $cost;
            $reasons = [];
            if ($net === 0 && $positive[$account] === 0 && ($manual !== null || $settlement !== null)) $reasons['exception_stale'] = $manual['amount_cents'] ?? $settlement['amount_cents'];
            if ($ineligible) $reasons['exception_account'] = $manual['amount_cents'];
            if ($settlement === null ? $later !== 0 && ($claimed !== 0 || $cost !== 0) : !$matched) $reasons['later_correction'] = $later;
            if ($claimed < 0 || $cost < 0) $reasons['unlinked_correction'] = $claimed < 0 ? min($net, $claimed) : $actionNets[$account];
            if ($net !== $raw[$account] && (isset($touched[$account]) || $claimed !== 0)) $reasons['transferred'] = $net - $raw[$account];
            if (isset($moved[$account])) $reasons['moved_from_other_period'] = $moved[$account];
            $idle = $claimed === 0 && $cost === 0 && $reasons === [] && $manual === null && $settlement === null;
            // Nulový nárok může skrývat kladný díl, který si bere i jiný zdroj; bez překryvu se řádek zahodí.
            if ($idle && $positive[$account] === 0) continue;
            $out[$account] = ['account_id' => $account, 'net_cents' => $net, 'transferred_cents' => $net - $raw[$account], 'dimension_cents' => $dimension[$account], 'claimed_cents' => $settled, 'action_cents' => $settledCost,
                'closing_claimed_cents' => $claimed, 'closing_action_cents' => $cost, 'origin' => $manual === null ? 'dimension' : 'manual', 'later_cents' => $later,
                'later_action_cents' => $settledAction[$account] - $action[$account], 'exception' => $manual, 'settlement' => $settlement, 'reasons' => $reasons, 'assigned' => [], 'closing_assigned' => [],
                'idle' => $idle, 'positive_cents' => $manual === null ? $positive[$account] : max(0, $claimed)];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function unreadableRows(array $source, array $lines, array $shares, array $exceptions): array
    {
        $accounts = array_fill_keys(array_keys($exceptions), 0);
        foreach ($lines as $id => $line) foreach (['action', 'funded'] as $role) if ($source[$role] !== null && isset($shares[$id][$source[$role]])) $accounts[$line['account_id']] = ($accounts[$line['account_id']] ?? 0) + $line['cents'];
        $out = [];
        foreach ($accounts as $account => $cents) $out[$account] = ['account_id' => $account, 'net_cents' => 0, 'transferred_cents' => 0, 'dimension_cents' => 0, 'claimed_cents' => 0, 'action_cents' => 0, 'closing_claimed_cents' => 0,
            'closing_action_cents' => 0, 'origin' => isset($exceptions[$account]['manual']) ? 'manual' : 'dimension', 'later_cents' => 0, 'later_action_cents' => 0, 'exception' => $exceptions[$account]['manual'] ?? null,
            'settlement' => $exceptions[$account]['settlement'] ?? null, 'reasons' => ['group_unreadable' => $cents], 'assigned' => [], 'closing_assigned' => []];
        return $out;
    }

    /**
     * Rozdělí nároky všech zdrojů na řádky dokladu a označí přečerpání. Nejdřív se odečtou vazby zdrojů bez dimenzí. Součet nároků
     * nesmí přesáhnout čistou částku účtu ani to, co jde na platné řádky rozdělit. Zaokrouhlení rozpadu není přečerpání: díl
     * zdroje se na řádku liší nejvýš o půl haléře, tolerance je proto haléř na každé dva zdroje s dílem téhož řádku.
     *
     * U dokladu se zápornými řádky (`$view`) je čistá částka z pohledu zdrojů s kladným nárokem na účet; protože ten je pro každý účet
     * jiný, hlídá se stejně i celý doklad. Navíc se hlídají kladné díly, viz bod 4 u {@see FundingDocumentParts}.
     */
    private function assign(array &$accounts, string $field, string $into, array $doc, callable $scope, ?callable $view, array $lines, array $shares, array $links): void
    {
        $claimsOf = static fn(array $group): array => array_filter(array_map(static fn(array $row): int => $row[$field], $group['sources']), static fn(int $cents): bool => $cents > 0);
        $union = static fn(array $ids): array => $view(null, 'funded', $ids);
        $full = $scope(null);
        $claiming = array_keys(array_replace([], ...array_values(array_map($claimsOf, $accounts))));
        $document = $view === null ? $full : $union($claiming);
        $caps = [];
        // Záporný původní řádek může patřit jinému zdroji, čistá částka skupiny pak kladným nárokům strop nedává; hlídá je účet a doklad.
        foreach ($doc['groups'] as $name => $group) $caps[$name] = array_any($group['lines'], static fn(array $line): bool => $line['cents'] < 0 && $line['note'] === null && $line['corrects'] === null)
            ? array_sum(array_map(static fn(array $line): int => max(0, $line['cents']), $group['lines'])) : $group['cap_cents'];
        $free = $groupOf = $linked = [];
        foreach ($lines as $id => $line) {
            if (!$line['usable'] || !isset($full['lines'][$id])) continue;
            $link = $links[$id] ?? 0;
            $free[$id] = max(0, $line['cents'] - $link);
            $groupOf[$id] = $line['group'];
            $caps[$line['group']] -= $link;
            $linked[$line['account_id']] = ($linked[$line['account_id']] ?? 0) + $link;
        }
        // Kolik na celém dokladu zbývá; u dokladu bez záporných řádků to plyne už z účtů.
        $rest = PHP_INT_MAX;
        if ($view !== null) $rest = array_sum(array_map(static fn(int $cents): int => max(0, $cents), $document['net'])) - array_sum(array_map(static fn(array $group): int => array_sum($claimsOf($group)), $accounts)) - array_sum($linked);
        foreach ($accounts as $account => &$group) {
            $claims = $claimsOf($group);
            $total = array_sum($claims) + ($linked[$account] ?? 0);
            $net = max(0, ($view === null ? $full : $union(array_keys($claims)))['net'][$account]);
            if ($view !== null) $this->overlap($group['sources'], $account, $linked[$account] ?? 0, $union);
            if ($field === 'closing_claimed_cents') $group['room_cents'] = min($net - $total, $rest);
            if ($claims === []) continue;
            $own = [];
            $rounded = [];
            foreach ($claims as $id => $_) {
                $source = $this->sources[$id];
                $own[$id] = [];
                foreach ($scope($source)['lines'] as $line => $_line) {
                    if (!isset($free[$line]) || $lines[$line]['account_id'] !== $account) continue;
                    $share = $source['funded'] !== null && self::matches($group['code'], $source['account_prefixes']) ? $shares[$line][$source['funded']] ?? 0 : 0;
                    $own[$id][$line] = $share;
                    if ($share > 0 && $share < $lines[$line]['cents']) $rounded[$line] = ($rounded[$line] ?? 0) + 1;
                }
                ksort($own[$id]);
            }
            ['assigned' => $assigned, 'unplaced' => $unplaced, 'free' => $free, 'caps' => $caps] = FundingClaimMath::distribute($claims, $own, $free, $groupOf, $caps);
            $tolerance = array_sum(array_map(static fn(int $sources): int => intdiv($sources, 2), $rounded));
            $over = max($total - $net, -$rest, array_sum($unplaced));
            foreach ($claims as $id => $_) {
                $group['sources'][$id][$into] = $assigned[$id];
                if ($over > $tolerance) $group['sources'][$id]['reasons']['overclaimed'] = max($over, $group['sources'][$id]['reasons']['overclaimed'] ?? 0);
            }
        }
        unset($group);
    }

    /**
     * Kladný díl nárokovaný dvakrát (bod 4 u {@see FundingDocumentParts}), po ručních částkách a vazbách. Označí jen zdroje, kterých se
     * překryv týká.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function overlap(array &$rows, int $account, int $linked, \Closure $union): void
    {
        $claims = array_filter(array_map(static fn(array $row): int => $row['positive_cents'], $rows));
        if ($claims === []) return;
        $dimension = array_values(array_filter(array_keys($claims), static fn(int $id): bool => $rows[$id]['origin'] === 'dimension'));
        $of = static fn(array $ids): int => $ids === [] ? 0 : $union($ids)['positive'][$account];
        $shared = $of($dimension);
        $twice = array_sum(array_intersect_key($claims, array_flip($dimension))) - $shared;
        // Co je navíc kvůli ručním částkám a vazbám, týká se všech zdrojů účtu.
        $manual = array_sum($claims) + $linked - $union([])['positive'][$account] - $twice;
        foreach ($claims as $id => $cents) {
            $over = $twice > 0 && in_array($id, $dimension, true) && $cents + $of(array_values(array_diff($dimension, [$id]))) > $shared ? $twice + max(0, $manual) : $manual;
            if ($over > 0) $rows[$id]['reasons']['overclaimed'] = max($over, $rows[$id]['reasons']['overclaimed'] ?? 0);
        }
    }

    /** Oprava bez hodnoty, kterou žádný zdroj nenese: zdroje s nárokem na dokladu dostanou upozornění, částky se nemění. @param array<int,array<string,mixed>> $accounts */
    private function unassigned(array &$accounts, callable $view): void
    {
        $first = $borne = [];
        foreach ($accounts as $account => $group) foreach ($group['sources'] as $id => $row) if ($row['closing_claimed_cents'] > 0) $first[$id] ??= $account;
        foreach ($first as $id => $_) $borne[$id] = $view($this->sources[$id])['borne'];
        foreach ($first as $id => $account) {
            $rest = $view($this->sources[$id])['missing'] - array_sum($borne);
            if ($rest > 0) $accounts[$account]['sources'][$id]['reasons']['correction_without_value'] = $rest;
        }
    }

    /** Řádek skupiny pro detail a převzetí do J6. */
    private function describe(array $line, array $source, array $shares, array $row, array $lines): array
    {
        $share = fn(string $role, string $prefixes): int => $source[$role] !== null && self::matches($line['account_code'], $source[$prefixes]) ? $shares[$source[$role]] ?? 0 : 0;
        return ['line_id' => $line['line_id'], 'entry_id' => $line['entry_id'], 'period_id' => $line['period_id'], 'date' => $line['date'], 'account_id' => $line['account_id'], 'signed_cents' => $line['cents'],
            'action_share_cents' => $share('action', 'action_account_prefixes'), 'funded_share_cents' => $share('funded', 'account_prefixes'),
            'role' => match (true) {
                $line['source'] !== null => 'allocation',
                $line['corrects'] !== null => 'reversal',
                $line['note'] !== null => 'credit_note',
                array_any($lines, static fn(array $other): bool => $other['corrects'] !== null && $other['note'] === null && $other['corrects'] < $line['entry_id'] && $other['corrects'] !== $line['entry_id']) => 'reposted',
                default => 'original',
            },
            'corrects_entry_id' => $line['corrects'], 'credit_note_id' => $line['note'], 'source_line_id' => $line['source'],
            'assigned_cents' => $row['assigned'][$line['line_id']] ?? 0, 'closing_assigned_cents' => $row['closing_assigned'][$line['line_id']] ?? 0];
    }

    // ---------------------------------------------------------------- pomocné

    /** @param array<int,int> $a @param array<int,int> $b @return array<int,int> */
    private static function add(array $a, array $b): array
    {
        foreach ($b as $account => $cents) $a[$account] = ($a[$account] ?? 0) + $cents;
        return $a;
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
