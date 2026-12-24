<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Funding;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\JournalEntryDocuments;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\PostingException;
use PDO;

/**
 * Opravy nákladových řádků v jednom účetním období: navázané dobropisy přijaté faktury a storna (celého zápisu
 * i dvojice jednoduchého zápisu). Podle nich posouzení J6 pozná, zda fond nákladů obsahuje náklad i všechny jeho opravy,
 * a kolik z faktury nebo původního zápisu po opravách zbývá ({@see \MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity}).
 *
 * Platí jen pro krytí v J6. Rozhoduje datum zápisu opravy. Oprava po konci období náklad posuzovaného roku nemění a vrací se zvlášť jako pozdější;
 * dobropis stornovaný až po konci období v něm naopak platí. Doklad zápisu určuje {@see JournalEntryDocuments}, takže
 * se najde i u převzatých dokladů s více zápisy a u zápisu odpojeného při opravě v uzavřeném období.
 *
 * Skupina = všechny zápisy jedné faktury (včetně dobropisů, storen a nového zaúčtování), u ostatních zápisů původní zápis
 * a jeho storna. Ostatním modulům (SVJ, kapitál, daňová úspora) dál platí {@see NativeCostCoverage::forCost()}.
 */
final class CostCorrections
{
    private const int BATCH = 500;
    /** Pojistka proti cyklu v datech; skutečné řetězy storen mají jednotky kroků. */
    private const int MAX_DEPTH = 64;

    /** @var array<int,array{id:int,period_id:int,entry_date:string,source_type:string,source_id:?int,reversed_by:?int}> */
    private array $entries = [];
    /** @var array<int,array<int,array{0:int,1:int}>> zápis => opravená dvojice => [opravný zápis, jeho zrcadlová dvojice] */
    private array $pairs = [];
    /** @var array<int,array<int,array{0:int,1:int}>> opravný zápis => jeho zrcadlová dvojice => [původní zápis, dvojice] */
    private array $mirrors = [];
    /** @var array<int,int> storno celého zápisu => původní zápis */
    private array $reverses = [];
    /** @var array<int,string> zápis => skupina */
    private array $groupOf = [];
    /** @var array<string,list<int>> */
    private array $groups = [];
    /** @var array<int,int> zápis dobropisu nebo jeho opravy => dobropis */
    private array $noteOf = [];
    /** @var array<int,string> doklad => druh */
    private array $kinds = [];
    /** @var array<int,int> doklad => faktura (dobropis patří ke své faktuře) */
    private array $roots = [];
    /** @var array<int,array{type:string,id:int}> */
    private array $owners = [];
    /** @var array<int,array<string,mixed>> */
    private array $lines = [];
    /** @var array<int,list<int>> */
    private array $linesOf = [];

    /** @param array{id:int|string,ends_on:string} $period */
    private function __construct(private readonly Connection $db, private readonly int $supplier, private readonly array $period, private readonly bool $lock) {}

    /**
     * @param list<int> $lineIds nákladové řádky posuzovaného období
     * @param array{id:int|string,ends_on:string} $period
     * @param bool $lock zamykající čtení (potvrzení); náhled čte bez zámků
     */
    public static function forLines(Connection $db, int $supplier, array $lineIds, array $period, bool $lock): self
    {
        $self = new self($db, $supplier, $period, $lock);
        $self->load(array_values(array_unique($lineIds)));
        return $self;
    }

    /**
     * Opravy jednoho kladného nákladového řádku.
     *
     * - `blocked`: financovat ho nejde: doklad nejde určit, je to dobropis bez vazby na fakturu, nebo faktura má dobropis
     *   bez nákladového řádku (nelze ho dát do fondu),
     * - `reversed`: řádek je k poslednímu dni období stornovaný,
     * - `required`: řádky oprav, které musí být ve stejném fondu,
     * - `original`: u řádku dobropisu nákladové řádky faktury, z nichž aspoň jeden musí být ve stejném fondu, jinak null,
     * - `group`: skupina, na kterou platí strop {@see group()}; null = do konce období v ní žádná oprava není.
     *
     * @return array{blocked:bool,reversed:bool,required:list<int>,original:?list<int>,group:?string}
     */
    public function of(int $lineId): array
    {
        $line = $this->lines[$lineId] ?? null;
        if ($line === null) return ['blocked' => true, 'reversed' => false, 'required' => [], 'original' => null, 'group' => null];
        $entry = $this->entries[$line['entry_id']];
        $group = $this->groupOf[$entry['id']];
        $until = $this->period['ends_on'];
        $chain = $this->chain($entry['id'], $line['pair_no'], $until);
        $required = [];
        foreach ($chain as [$step, $pair]) foreach ($this->costLines([$step], $pair) as $id) if ($this->lines[$id]['cost_cents'] < 0) $required[] = $id;
        $corrected = false;
        $original = $unpooled = [];
        foreach ($this->groups[$group] as $id) {
            if ($this->entries[$id]['entry_date'] > $until) continue;
            $correction = isset($this->reverses[$id]) || isset($this->mirrors[$id]);
            if ($correction || isset($this->noteOf[$id])) $corrected = true;
            if (!isset($this->noteOf[$id])) {
                $original[] = $id;
                continue;
            }
            $costs = $this->costLines([$id]);
            foreach ($costs as $cost) if ($this->valid($cost, $until)) $required[] = $cost;
            if (!$correction && count($this->chain($id, null, $until)) % 2 === 0) {
                $unpooled[$this->noteOf[$id]] = ($unpooled[$this->noteOf[$id]] ?? true) && $costs === [];
            }
        }
        $note = $this->corrected($lineId) === null && isset($this->noteOf[$entry['id']]);
        $foreign = $entry['source_type'] === 'purchase_invoice' && $entry['source_id'] !== null
            && !in_array($this->kinds[$entry['source_id']] ?? null, ['invoice', 'receipt'], true);
        return [
            'blocked' => $foreign && !$note || in_array(true, $unpooled, true),
            'reversed' => count($chain) % 2 === 1,
            'required' => array_values(array_unique($required)),
            'original' => $note ? $this->costLines($original) : null,
            'group' => $corrected ? $group : null,
        ];
    }

    /**
     * Strop skupiny: součet jejích nákladových řádků v období po opravách, přímé krytí ve vlastních zápisech a kladné řádky,
     * jejichž krytí se do stropu počítá. Storno zápisu z dřívějšího období se nepočítá: opravuje náklad onoho roku a nový
     * zápis téže faktury v tomto období by jinak financovat nešel.
     *
     * @return array{net_cents:int,direct_cents:int,costs:list<int>}
     */
    public function group(string $group): array
    {
        $net = $direct = 0;
        $costs = [];
        foreach ($this->groups[$group] as $entry) {
            if (!$this->inPeriod($entry)) continue;
            foreach ($this->linesOf[$entry] ?? [] as $id) {
                $line = $this->lines[$id];
                $origin = $this->corrected($id);
                if ($origin !== null && !$this->inPeriod($origin)) continue;
                if (self::cost($line)) {
                    $net += $line['cost_cents'];
                    if ($line['cost_cents'] > 0) $costs[] = $id;
                } elseif (NativeCostCoverage::isCoverageAccount($line['account_code'])) {
                    $direct -= $line['cost_cents'];
                }
            }
        }
        return ['net_cents' => max(0, $net), 'direct_cents' => max(0, $direct), 'costs' => $costs];
    }

    /**
     * Opravy zaúčtované po konci období, které samy nejsou zrušené: řádky dobropisů a storna zápisů posuzovaného období.
     * Náklad posuzovaného roku nemění.
     *
     * @return list<array{line_id:int,account_code:string,amount_cents:int}> částka se znaménkem nákladu
     */
    public function later(): array
    {
        $out = [];
        foreach ($this->costLines(array_keys($this->entries)) as $id) {
            $line = $this->lines[$id];
            $entry = $line['entry_id'];
            if ($this->entries[$entry]['entry_date'] <= $this->period['ends_on'] || !$this->valid($id, '9999-12-31', true)) continue;
            $origin = $this->corrected($id);
            if ($origin === null ? !isset($this->noteOf[$entry]) || isset($this->mirrors[$entry]) : !$this->inPeriod($origin)) continue;
            $out[$id] = ['line_id' => $id, 'account_code' => $line['account_code'], 'amount_cents' => $line['cost_cents']];
        }
        ksort($out);
        return array_values($out);
    }

    /** Řádek nákladů, které čte J6 (5 bez 59). */
    private static function cost(array $line): bool
    {
        return str_starts_with($line['account_code'], '5') && !str_starts_with($line['account_code'], '59');
    }

    /** @param list<int> $entries @param int|null $pair jen řádky této dvojice @return list<int> nákladové řádky zápisů */
    private function costLines(array $entries, ?int $pair = null): array
    {
        $out = [];
        foreach ($entries as $entry) foreach ($this->linesOf[$entry] ?? [] as $id) {
            $line = $this->lines[$id];
            if (self::cost($line) && $line['cost_cents'] !== 0 && ($pair === null || $line['pair_no'] === $pair)) $out[] = $id;
        }
        return $out;
    }

    private function inPeriod(int $entry): bool
    {
        return $this->entries[$entry]['period_id'] === (int) $this->period['id'];
    }

    /**
     * Řetěz oprav dvojice (bez čísla dvojice celého zápisu) do data včetně. Lichý počet kroků = zrušeno, sudý = platí.
     * Storno celého zápisu přenáší čísla dvojic; storno bez nich ruší zápis jako celek.
     *
     * @return list<array{0:int,1:?int}> opravný zápis a jeho dvojice
     */
    private function chain(int $entry, ?int $pair, string $until): array
    {
        $steps = [];
        while (count($steps) < self::MAX_DEPTH) {
            $next = $pair === null ? null : $this->pairs[$entry][$pair] ?? null;
            if ($next === null) {
                $reversal = $this->entries[$entry]['reversed_by'];
                if ($reversal === null) return $steps;
                $next = [$reversal, $pair !== null && in_array($pair, array_map(fn (int $id): ?int => $this->lines[$id]['pair_no'], $this->linesOf[$reversal] ?? []), true) ? $pair : null];
            }
            if (!isset($this->entries[$next[0]]) || $this->entries[$next[0]]['entry_date'] > $until) return $steps;
            $steps[] = $next;
            [$entry, $pair] = $next;
        }
        self::reject();
    }

    /** Zápis, který řádek stornuje; null = řádek sám není stornem. */
    private function corrected(int $line): ?int
    {
        $entry = $this->lines[$line]['entry_id'];
        return $this->reverses[$entry] ?? $this->mirrors[$entry][$this->lines[$line]['pair_no'] ?? 0][0] ?? null;
    }

    /** Řádek k datu platí: není zrušený, a bez `$corrections` ani sám není opravou. */
    private function valid(int $line, string $until, bool $corrections = false): bool
    {
        return ($corrections || $this->corrected($line) === null)
            && count($this->chain($this->lines[$line]['entry_id'], $this->lines[$line]['pair_no'], $until)) % 2 === 0;
    }

    /** @param list<int> $lineIds */
    private function load(array $lineIds): void
    {
        $start = [];
        foreach (array_chunk($lineIds, self::BATCH) as $chunk) {
            foreach ($this->column('SELECT entry_id FROM journal_entry_lines FORCE INDEX (PRIMARY) WHERE supplier_id=? AND id IN (' . self::marks($chunk) . ')', $chunk) as $id) $start[(int) $id] = true;
        }
        if ($start === []) return;
        $this->follow(array_keys($start));
        $this->own(array_keys($this->entries));
        $documents = $this->documents();
        if ($documents !== []) {
            $this->follow($this->documentEntries($documents));
            $this->own(array_keys($this->entries));
        }
        $this->assignGroups();
        $this->loadLines();
    }

    /** Načte zápisy se všemi jejich storny a opravami oběma směry. @param list<int> $ids */
    private function follow(array $ids): void
    {
        $seen = array_fill_keys($ids, true);
        for ($depth = 0; $ids !== [] && $depth < self::MAX_DEPTH; ++$depth) {
            $next = [];
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                $marks = self::marks($chunk);
                foreach ($this->rows("SELECT id,period_id,entry_date,source_type,source_id,reversed_by FROM journal_entries FORCE INDEX (uq_je_supplier_id)
                    WHERE supplier_id=? AND id IN ({$marks}) AND posted_at IS NOT NULL ORDER BY id", $chunk) as $row) {
                    $id = (int) $row['id'];
                    $this->entries[$id] = ['id' => $id, 'period_id' => (int) $row['period_id'], 'entry_date' => $row['entry_date'], 'source_type' => $row['source_type'],
                        'source_id' => $row['source_id'] === null ? null : (int) $row['source_id'],
                        'reversed_by' => $row['reversed_by'] === null ? null : (int) $row['reversed_by']];
                    if ($row['reversed_by'] !== null) {
                        $this->reverses[(int) $row['reversed_by']] = $id;
                        $next[(int) $row['reversed_by']] = true;
                    }
                }
                foreach ($this->column("SELECT id FROM journal_entries FORCE INDEX (idx_je_supplier_reversed_by) WHERE supplier_id=? AND reversed_by IN ({$marks})", $chunk) as $id) $next[(int) $id] = true;
                foreach (['entry_id' => 'PRIMARY', 'reversal_entry_id' => 'idx_jpr_reversal'] as $column => $index) {
                    foreach ($this->rows("SELECT entry_id,pair_no,reversal_entry_id,reversal_pair_no FROM journal_pair_reversals FORCE INDEX ({$index})
                        WHERE supplier_id=? AND {$column} IN ({$marks})", $chunk) as $row) {
                        $this->pairs[(int) $row['entry_id']][(int) $row['pair_no']] = [(int) $row['reversal_entry_id'], (int) $row['reversal_pair_no']];
                        $this->mirrors[(int) $row['reversal_entry_id']][(int) $row['reversal_pair_no']] = [(int) $row['entry_id'], (int) $row['pair_no']];
                        $next[(int) $row['entry_id']] = $next[(int) $row['reversal_entry_id']] = true;
                    }
                }
            }
            $ids = array_keys(array_diff_key($next, $seen, $this->entries));
            $seen += $next;
        }
        if ($ids !== []) self::reject();
    }

    /** Doklad každého zápisu; zajímá nás jen přijatá faktura a její dobropis. @param list<int> $ids */
    private function own(array $ids): void
    {
        $sources = array_intersect_key($this->entries, array_flip(array_diff($ids, array_keys($this->owners))));
        foreach (array_chunk($sources, self::BATCH, true) as $chunk) {
            $this->owners += (new JournalEntryDocuments($this->db))->owners($this->supplier,
                array_map(static fn (array $entry): array => ['source_type' => $entry['source_type'], 'source_id' => $entry['source_id']], $chunk));
        }
    }

    /**
     * Faktury zápisů a jejich navázané dobropisy.
     *
     * @return array<int,int> doklad => faktura
     */
    private function documents(): array
    {
        $ids = [];
        foreach ($this->owners as $owner) if ($owner['type'] === 'purchase_invoice') $ids[$owner['id']] = true;
        foreach (array_chunk(array_keys($ids), self::BATCH) as $chunk) {
            foreach ($this->rows('SELECT id,document_kind,parent_purchase_invoice_id AS parent FROM purchase_invoices FORCE INDEX (PRIMARY)
                WHERE supplier_id=? AND id IN (' . self::marks($chunk) . ')', $chunk) as $row) {
                $this->kinds[(int) $row['id']] = $row['document_kind'];
                if ($row['document_kind'] !== 'credit_note') $this->roots[(int) $row['id']] = (int) $row['id'];
                elseif ($row['parent'] !== null) $this->roots[(int) $row['id']] = (int) $row['parent'];
            }
        }
        foreach (array_chunk(array_values(array_unique($this->roots)), self::BATCH) as $chunk) {
            foreach ($this->rows("SELECT id,parent_purchase_invoice_id AS parent FROM purchase_invoices FORCE INDEX (idx_pi_parent)
                WHERE supplier_id=? AND parent_purchase_invoice_id IN (" . self::marks($chunk) . ") AND document_kind='credit_note'", $chunk) as $row) {
                $this->kinds[(int) $row['id']] = 'credit_note';
                $this->roots[(int) $row['id']] = (int) $row['parent'];
                $this->roots[(int) $row['parent']] ??= (int) $row['parent'];
            }
        }
        return $this->roots;
    }

    /** @param array<int,int> $documents @return list<int> zápisy dokladů, které ještě nejsou načtené */
    private function documentEntries(array $documents): array
    {
        $out = [];
        foreach (array_chunk(array_keys($documents), self::BATCH) as $chunk) {
            $marks = self::marks($chunk);
            foreach ($this->column("SELECT id FROM journal_entries FORCE INDEX (idx_je_supplier_source) WHERE supplier_id=? AND source_type='purchase_invoice'
                AND source_id IN ({$marks})", $chunk) as $id) $out[(int) $id] = true;
            foreach ($this->column("SELECT entry_id FROM journal_document_postings FORCE INDEX (uq_jdp_doc_entry) WHERE supplier_id=? AND doc_type='purchase_invoice'
                AND doc_id IN ({$marks})", $chunk) as $id) $out[(int) $id] = true;
        }
        foreach ((new JournalEntryDocuments($this->db))->detachedEntries($this->supplier, 'purchase_invoice', array_keys($documents)) as $id) $out[$id] = true;
        return array_keys(array_diff_key($out, $this->entries));
    }

    private function assignGroups(): void
    {
        foreach ($this->entries as $id => $entry) {
            $owner = $this->owners[$id] ?? null;
            $document = $owner !== null && $owner['type'] === 'purchase_invoice' ? $owner['id'] : null;
            if ($document !== null && isset($this->roots[$document])) {
                $group = 'purchase:' . $this->roots[$document];
                if ($this->kinds[$document] === 'credit_note') $this->noteOf[$id] = $document;
            } else {
                $group = 'entry:' . $this->origin($id);
            }
            $this->groupOf[$id] = $group;
            $this->groups[$group][] = $id;
        }
    }

    /** Začátek řetězu storen a oprav, ke kterému zápis patří. */
    private function origin(int $entry): int
    {
        for ($depth = 0; $depth < self::MAX_DEPTH; ++$depth) {
            $previous = $this->reverses[$entry] ?? (isset($this->mirrors[$entry]) ? reset($this->mirrors[$entry])[0] : null);
            if ($previous === null) return $entry;
            $entry = $previous;
        }
        self::reject();
    }

    private function loadLines(): void
    {
        foreach (array_chunk(array_keys($this->entries), self::BATCH) as $chunk) {
            foreach ($this->rows('SELECT l.id,l.entry_id,l.pair_no,l.side,l.amount,l.is_red_storno,a.account_code
                FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                WHERE l.supplier_id=? AND l.entry_id IN (' . self::marks($chunk) . ') ORDER BY l.id', $chunk) as $row) {
                $id = (int) $row['id'];
                $this->lines[$id] = ['entry_id' => (int) $row['entry_id'], 'pair_no' => $row['pair_no'] === null ? null : (int) $row['pair_no'],
                    'account_code' => $row['account_code'], 'cost_cents' => JournalLineAmount::signedCents($row) * ($row['side'] === 'debit' ? 1 : -1)];
                $this->linesOf[(int) $row['entry_id']][] = $id;
            }
        }
    }

    /** @param list<int|string> $params @return list<array<string,mixed>> */
    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql . ($this->lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$this->supplier, ...$params]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<int|string> $params @return list<int|string> */
    private function column(string $sql, array $params): array
    {
        return array_map(static fn (array $row): int|string => reset($row), $this->rows($sql, $params));
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function reject(): never
    {
        throw new PostingException('accounting_cost_coverage_source_invalid', 'Řetěz storen nákladu je v deníku zacyklený. Opravte vazby storen v účetnictví.', 409);
    }
}
