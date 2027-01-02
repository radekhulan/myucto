<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Funding;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Repository\JournalEntryDocuments;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6CancelledBatchSources;
use PDO;

/**
 * Opravy nákladových řádků v jednom účetním období: navázané dobropisy přijaté faktury a storna (celého zápisu
 * i dvojice jednoduchého zápisu). Podle nich posouzení J6 pozná, zda fond nákladů obsahuje náklad i všechny jeho opravy,
 * a kolik z faktury nebo původního zápisu po opravách zbývá ({@see \MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity}).
 *
 * Stropy platí jen pro krytí v J6; původní náklad opravy ({@see original()}) z týchž vazeb čte i kontrola přiznání 504. Rozhoduje datum zápisu opravy. Oprava po konci období náklad posuzovaného roku nemění a vrací se zvlášť jako pozdější;
 * dobropis stornovaný až po konci období v něm naopak platí. Doklad zápisu určuje {@see JournalEntryDocuments}, takže
 * se najde i u převzatých dokladů s více zápisy a u zápisu odpojeného při opravě v uzavřeném období.
 *
 * Skupina = všechny zápisy jedné faktury (včetně dobropisů, storen a nového zaúčtování), u ostatních zápisů původní zápis
 * a jeho storna. Řádky platné společné alokace (kompenzace a cíle) patří do skupiny svého zdrojového řádku: strop faktury tak
 * platí i pro její rozdělené řádky a rozdělený dobropis ji sníží svými cíli. Ostatním modulům (SVJ, kapitál, daňová úspora) dál platí {@see NativeCostCoverage::forCost()}.
 */
final class CostCorrections
{
    /** Dobropis bez vazby na fakturu. */
    public const string BLOCKED_UNLINKED = 'unlinked';
    /** Faktura s dobropisem, který nemá žádný nákladový řádek, takže ho do fondu nákladů nejde dát. */
    public const string BLOCKED_WITHOUT_COST = 'without_cost';
    /** Doklad jiného druhu než faktura a účtenka, nebo doklad, který už neexistuje. */
    public const string BLOCKED_DOCUMENT = 'document';

    /** Opravu dokládá storno zápisu nebo dvojice. */
    public const string REVERSAL = 'reversal';
    /** Opravu dokládá dobropis k faktuře nebo účtence. */
    public const string CREDIT_NOTE = 'credit_note';

    private const string FOREVER = '9999-12-31';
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
    /** @var list<int> */
    private array $requested = [];
    /** @var array<int,int> kompenzace nebo cíl společné alokace (a jejich zrušení v jiném období) => zdrojový řádek */
    private array $sourceOf = [];
    /** @var array<int,list<int>> zdrojový řádek => jeho kompenzace, cíle a jejich zrušení v jiném období */
    private array $derived = [];
    /** @var array<int,true> dávky společné alokace, které už jsou načtené */
    private array $projected = [];
    /** @var array<int,array<int,string>> zdrojový řádek => cílový řádek => buňka klíče (činnost, druh, daňový režim) */
    private array $targets = [];
    /** @var array<int,true> zápisy platných společných alokací; jejich řádky mají skupinu podle zdroje, ne podle zápisu */
    private array $allocations = [];

    /** @var ?array<int,string> faktura => druh, i když její zápis není mezi vyžádanými řádky */
    private ?array $rootKinds = null;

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
        $self->requested = array_values(array_unique($lineIds));
        $self->load($self->requested);
        return $self;
    }

    /**
     * Opravy jednoho kladného nákladového řádku.
     *
     * - `blocked`: proč ho financovat nejde ani s opravou ve fondu (konstanty `BLOCKED_*`), jinak null,
     * - `reversed`: řádek je k poslednímu dni období stornovaný,
     * - `required`: řádky oprav, které musí být ve stejném fondu,
     * - `original`: u řádku dobropisu nákladové řádky faktury, z nichž aspoň jeden musí být ve stejném fondu, jinak null,
     * - `restored`: řádek je storno storna, které obnovilo letošní náklad (přímé krytí už nese obnovený náklad),
     * - `corrected`: do konce období je ve skupině nákladu oprava, platí tedy stropy {@see limits()},
     * - `group`: skupina nákladu, null = řádek není zaúčtovaný.
     *
     * @return array{blocked:?string,reversed:bool,required:list<int>,original:?list<int>,restored:bool,corrected:bool,group:?string}
     */
    public function of(int $lineId): array
    {
        $line = $this->lines[$lineId] ?? null;
        if ($line === null) return ['blocked' => self::BLOCKED_DOCUMENT, 'reversed' => false, 'required' => [], 'original' => null, 'restored' => false, 'corrected' => false, 'group' => null];
        // O opravách a dokladu cíle společné alokace rozhoduje její zdrojový řádek.
        $source = $this->sourceOf[$lineId] ?? $lineId;
        $line = $this->lines[$source];
        $entry = $this->entries[$line['entry_id']];
        $group = $this->groupOf[$entry['id']];
        $until = $this->period['ends_on'];
        $chain = $this->chain($entry['id'], $line['pair_no'], $until);
        $required = [];
        foreach ($chain as [$step, $pair]) foreach ($this->costLines([$step], $pair) as $id) if ($this->lines[$id]['cost_cents'] < 0) $required[] = $id;
        $corrected = false;
        $original = $posted = $costed = [];
        foreach ($this->groups[$group] as $id) {
            if ($this->entries[$id]['entry_date'] > $until) continue;
            $correction = isset($this->reverses[$id]) || isset($this->mirrors[$id]);
            $noteId = $this->noteOf[$id] ?? null;
            if ($correction || $noteId !== null) $corrected = true;
            if ($noteId === null) {
                $original[] = $id;
                continue;
            }
            $costs = $this->costLines([$id]);
            // Na náklady mohl dobropis přejít i přeúčtováním dvojice, rozhodují proto všechny jeho zápisy.
            foreach ($costs as $cost) {
                if (!$this->valid($cost, $until)) continue;
                $costed[$noteId] = true;
                // Dobropis z dřívějšího období do letošního fondu dát nejde, do celkového stropu se ale počítá.
                if ($this->inPeriod($id)) $required[] = $cost;
            }
            if (!$correction && count($this->chain($id, null, $until)) % 2 === 0) $posted[$noteId] = true;
        }
        $note = $this->corrected($source) === null && isset($this->noteOf[$entry['id']]);
        $owner = $this->owners[$entry['id']] ?? null;
        $kind = $this->kinds[$owner['id'] ?? 0] ?? null;
        return [
            'blocked' => match (true) {
                ($owner['type'] ?? null) === 'purchase_invoice' && !isset($this->noteOf[$entry['id']]) && !in_array($kind, ['invoice', 'receipt'], true)
                    => $kind === 'credit_note' ? self::BLOCKED_UNLINKED : self::BLOCKED_DOCUMENT,
                array_diff_key($posted, $costed) !== [] => self::BLOCKED_WITHOUT_COST,
                default => null,
            },
            'reversed' => count($chain) % 2 === 1,
            'required' => $this->allocatedTo(array_values(array_unique($required)), $lineId, $until),
            'original' => $note ? $this->allocatedTo($this->costLines($original), $lineId, $until) : null,
            'restored' => $line['cost_cents'] > 0 && $this->corrected($source) !== null && $this->inPeriod($this->root($source)),
            'corrected' => $corrected,
            'group' => $group,
        ];
    }

    /**
     * Stropy čerpání skupiny ke konci období; platit musí oba.
     *
     * 1. Letošní: nákladové řádky období po opravách. Letošní opravy zápisů z dřívějšího období (storno, storno storna) strop
     *    nesnižují, opravují náklad onoho roku a nový zápis téže faktury by jinak financovat nešel. Sčítají se proto za každý
     *    původní zápis zvlášť.
     * 2. Celkový {@see total()}: nový zápis nejde financovat výš, než kolik faktura po dřívějším dobropisu stojí.
     *
     * @return list<array{net_cents:int,direct_cents:int,costs:list<int>}> čistý náklad, přímé krytí ve vlastních zápisech
     *     a kladné řádky, jejichž krytí se do stropu počítá
     */
    public function limits(string $group): array
    {
        $net = $direct = 0;
        $earlier = $costs = [];
        foreach ($this->groupLines($group) as $id) {
            $line = $this->lines[$id];
            $cost = self::cost($line);
            if (!$this->current($id) || (!$cost && !NativeCostCoverage::isCoverageAccount($line['account_code']))) continue;
            if ($cost && $line['cost_cents'] > 0) $costs[] = $id;
            $root = $this->root($id);
            if (!$this->inPeriod($root)) $earlier[$root][(int) $cost] = ($earlier[$root][(int) $cost] ?? 0) + $line['cost_cents'];
            elseif ($cost) $net += $line['cost_cents'];
            else $direct -= $line['cost_cents'];
        }
        foreach ($earlier as $sums) {
            $net += max(0, $sums[1] ?? 0);
            $direct += max(0, -($sums[0] ?? 0));
        }
        return [['net_cents' => max(0, $net), 'direct_cents' => max(0, $direct), 'costs' => $costs], $this->total($group, $this->period['ends_on'])];
    }

    /**
     * Celkové stropy ke konci každého pozdějšího období, ve kterém skupina má zápis. Pozdější oprava posuzované období nemění;
     * strop se proto použije jen tehdy, když pozdější období z téže faktury samo čerpá. Bez něj by výsledek závisel na tom,
     * v jakém pořadí se roky potvrdí.
     *
     * @return list<array{net_cents:int,direct_cents:int,costs:list<int>,later:list<int>}> `later` = řádky pozdějších období
     */
    public function laterLimits(string $group): array
    {
        $ends = [];
        foreach ($this->groupLines($group) as $id) {
            $entry = $this->entries[$this->lines[$id]['entry_id']];
            if ($entry['entry_date'] > $this->period['ends_on']) $ends[$entry['period_id']] = max($ends[$entry['period_id']] ?? '', $entry['entry_date']);
        }
        sort($ends, SORT_STRING);
        $out = [];
        foreach ($ends as $until) {
            $limit = $this->total($group, $until);
            $limit['later'] = array_values(array_filter($limit['costs'],
                fn (int $id): bool => $this->entries[$this->lines[$id]['entry_id']]['entry_date'] > $this->period['ends_on']));
            if ($limit['later'] !== []) $out[] = $limit;
        }
        return $out;
    }

    /**
     * Co z faktury nebo zápisu k datu zbývá ze všech let a řádky, které k němu platí. Čerpání na řádek mezitím stornovaný se
     * nepočítá, uvolní ho storno v roce, ve kterém je zaúčtované.
     *
     * @return array{net_cents:int,direct_cents:int,costs:list<int>}
     */
    private function total(string $group, string $until): array
    {
        $net = $direct = 0;
        $costs = [];
        foreach ($this->groupLines($group) as $id) {
            $line = $this->lines[$id];
            if ($this->entries[$line['entry_id']]['entry_date'] > $until) continue;
            if (self::cost($line)) {
                $net += $line['cost_cents'];
                // Cíl společné alokace platí, dokud platí její zdroj.
                $source = $this->lines[$this->sourceOf[$id] ?? $id];
                if ($line['cost_cents'] > 0 && count($this->chain($source['entry_id'], $source['pair_no'], $until)) % 2 === 0) $costs[] = $id;
            } elseif (NativeCostCoverage::isCoverageAccount($line['account_code'])) {
                $direct -= $line['cost_cents'];
            }
        }
        return ['net_cents' => max(0, $net), 'direct_cents' => max(0, $direct), 'costs' => $costs];
    }

    /**
     * Náklad, který řádek opravuje: storno určuje řádek se stejným účtem a opačnou částkou, dobropis jen doklad, tedy všechny
     * jeho nákladové řádky platné ke konci období. Řádky převzaté společnou alokací zastupují její cíle.
     *
     * Null = původ z vazeb jednoznačně neplyne: řádek bez vazby, řádek přesunutý alokací z jiného období, storno obnoveného
     * nákladu a náklad, jehož zrušení a obnovení je v různých obdobích.
     *
     * @return ?array{basis:string,lines:list<array{line_id:int,entry_id:int,period_id:int,entry_date:string,account_code:string,amount_cents:int}>,
     *     document:list<array{line_id:int,entry_id:int,period_id:int,entry_date:string,account_code:string,amount_cents:int}>,total_cents:int,corrected_cents:int,standing:bool}
     *     `document` = všechny řádky opravovaného dokladu, u alokovaného i díly jiných činností,
     *     `total_cents` = opravovaná částka před opravami, `corrected_cents` = její opravy do konce období, i z dřívějších let,
     *     `standing` = opravu samu do konce období nic nerušilo
     */
    public function original(int $lineId): ?array
    {
        $source = $this->sourceOf[$lineId] ?? $lineId;
        if (!isset($this->lines[$lineId], $this->lines[$source]) || $this->moved($lineId)) return null;
        ['entry_id' => $entry, 'pair_no' => $pair, 'account_code' => $account, 'cost_cents' => $amount] = $this->lines[$source];
        $until = $this->period['ends_on'];
        $reversed = $this->corrected($source);
        if ($reversed !== null) {
            $basis = self::REVERSAL;
            $found = array_filter($this->costLines([$reversed], isset($this->reverses[$entry]) ? null : $this->mirrors[$entry][$pair ?? 0][1]),
                fn (int $id): bool => $this->lines[$id]['account_code'] === $account && $this->lines[$id]['cost_cents'] === -$amount);
            if ($amount < 0) foreach ($found as $id) if ($this->corrected($id) !== null) return null;
        } elseif ($amount < 0 && isset($this->noteOf[$entry]) && in_array($this->rootKind($this->roots[$this->noteOf[$entry]]), ['invoice', 'receipt'], true)) {
            $basis = self::CREDIT_NOTE;
            $found = [];
            foreach ($this->costLines(array_filter($this->groups[$this->groupOf[$entry]], fn (int $id): bool => !isset($this->noteOf[$id]))) as $id) {
                $origin = $this->entries[$this->lines[$id]['entry_id']];
                if ($this->lines[$id]['cost_cents'] <= 0 || $origin['entry_date'] > $until || !$this->valid($id, $until)) continue;
                foreach ($this->chain($origin['id'], $this->lines[$id]['pair_no'], $until) as [$step]) {
                    if ($this->entries[$step]['period_id'] !== $origin['period_id']) return null;
                }
                $found[] = $id;
            }
        } else {
            return null;
        }
        if ($found === []) return null;
        $total = $basis === self::REVERSAL ? abs($amount) : array_sum(array_map(fn (int $id): int => $this->lines[$id]['cost_cents'], $found));
        $corrected = $basis === self::REVERSAL ? $total : 0;
        // Dobropis neurčuje řádek dokladu, porovnává se proto s celým dokladem. Storna se netýká: může patřit k novému zaúčtování.
        if ($basis === self::CREDIT_NOTE) foreach ($this->costLines(array_filter($this->groups[$this->groupOf[$entry]] ?? [], fn (int $id): bool => isset($this->noteOf[$id]))) as $id) {
            if ($this->entries[$this->lines[$id]['entry_id']]['entry_date'] <= $until && $this->standing($id, $until)) $corrected -= $this->lines[$id]['cost_cents'];
        }
        $lines = $this->allocatedTo(array_values($found), $lineId, $until);
        $document = $basis === self::CREDIT_NOTE ? $this->allocatedTo(array_values($found), 0, $until) : $lines;
        foreach ([...$lines, ...$document] as $id) if ($this->moved($id)) return null;
        $described = fn (array $ids): array => array_map(function (int $id): array {
            $entry = $this->entries[$this->lines[$id]['entry_id']];

            return ['line_id' => $id, 'entry_id' => $entry['id'], 'period_id' => $entry['period_id'], 'entry_date' => $entry['entry_date'],
                'account_code' => $this->lines[$id]['account_code'], 'amount_cents' => $this->lines[$id]['cost_cents']];
        }, $ids);

        return ['basis' => $basis, 'lines' => $described($lines), 'document' => $described($document), 'total_cents' => $total, 'corrected_cents' => $corrected, 'standing' => $this->standing($source, $until)];
    }

    /** Zdrojový řádek cíle společné alokace, jinak řádek sám. */
    public function source(int $lineId): int
    {
        return $this->sourceOf[$lineId] ?? $lineId;
    }

    /** Řádky, kterými vyžádaný řádek vstupuje do podkladů J6: cíle společné alokace, jinak on sám. @return list<int> */
    public function assessed(int $lineId): array
    {
        return isset($this->lines[$lineId]) ? $this->allocatedTo([$lineId], $lineId, $this->period['ends_on']) : [];
    }

    /**
     * Kladné nákladové řádky storen v období, tedy i storna dřívějších oprav.
     *
     * @return array<int,bool> řádek => částku převzala společná alokace
     */
    public static function reversalCosts(Connection $db, int $supplier, int $period): array
    {
        $cost = 'c.supplier_id = ce.supplier_id AND c.entry_id = ce.id AND IF(c.side = \'debit\', c.signed_amount, -c.signed_amount) > 0
                  JOIN chart_of_accounts a ON a.id = c.account_id AND a.supplier_id = c.supplier_id AND a.account_code LIKE \'5%\' AND a.account_code NOT LIKE \'59%\'';
        $allocated = 'EXISTS (SELECT 1 FROM joint_allocation_source_claims sc WHERE sc.supplier_id = c.supplier_id AND sc.line_id = c.id) AS allocated';
        // Čte se od storen, kterých je zlomek zápisů; od řádků by plán procházel celý deník.
        $stmt = $db->pdo()->prepare('SELECT c.id, ' . $allocated . '
                  FROM journal_entries oe FORCE INDEX (idx_je_supplier_reversed_by)
                  STRAIGHT_JOIN journal_entries ce ON ce.supplier_id = oe.supplier_id AND ce.id = oe.reversed_by
                  STRAIGHT_JOIN journal_entry_lines c FORCE INDEX (idx_jel_supplier_entry) ON ' . $cost . '
                 WHERE oe.supplier_id = ? AND oe.reversed_by IS NOT NULL AND ce.period_id = ?
                 UNION
                SELECT c.id, ' . $allocated . '
                  FROM journal_pair_reversals r
                  STRAIGHT_JOIN journal_entries ce ON ce.supplier_id = r.supplier_id AND ce.id = r.reversal_entry_id
                  STRAIGHT_JOIN journal_entry_lines c FORCE INDEX (idx_jel_supplier_entry) ON ' . $cost . ' AND c.pair_no = r.reversal_pair_no
                 WHERE r.supplier_id = ? AND ce.period_id = ?');
        $stmt->execute([$supplier, $period, $supplier, $period]);

        return array_map(static fn (mixed $allocated): bool => (bool) $allocated, $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private function rootKind(int $document): ?string
    {
        if ($this->rootKinds === null) {
            $this->rootKinds = [];
            foreach (array_chunk(array_values(array_unique($this->roots)), self::BATCH) as $chunk) {
                foreach ($this->links('SELECT id,document_kind FROM purchase_invoices FORCE INDEX (PRIMARY) WHERE supplier_id=? AND id IN (' . self::marks($chunk) . ')', $chunk) as $row) {
                    $this->rootKinds[(int) $row['id']] = $row['document_kind'];
                }
            }
        }

        return $this->rootKinds[$document] ?? null;
    }

    /** Řádek patří posuzovanému období. */
    public function current(int $line): bool
    {
        return $this->inPeriod($this->lines[$line]['entry_id']);
    }

    /**
     * Opravy předaných nákladů zaúčtované po konci období, které stav nákladu proti konci období mění: storno řádku, nový
     * dobropis jeho faktury a storno dobropisu, který v období platil. Náklad posuzovaného roku nemění.
     *
     * @return list<array{line_id:int,account_code:string,amount_cents:int}> částka se znaménkem nákladu
     */
    public function later(): array
    {
        $out = $groups = [];
        foreach ($this->requested as $id) {
            if (!isset($this->lines[$id])) continue;
            $out += $this->laterReversal($this->sourceOf[$id] ?? $id);
            $groups[$this->groupOf[$this->lines[$this->sourceOf[$id] ?? $id]['entry_id']]] = true;
        }
        foreach (array_keys($groups) as $group) {
            foreach ($this->costLines(array_filter($this->groups[$group], fn (int $entry): bool => isset($this->noteOf[$entry]))) as $id) {
                if ($this->corrected($id) !== null) continue;
                if ($this->entries[$this->lines[$id]['entry_id']]['entry_date'] <= $this->period['ends_on']) $out += $this->laterReversal($id);
                elseif ($this->valid($id, self::FOREVER)) $out[$id] = true;
            }
        }
        ksort($out);
        return array_map(fn (int $id): array => ['line_id' => $id, 'account_code' => $this->lines[$id]['account_code'],
            'amount_cents' => $this->lines[$id]['cost_cents']], array_keys($out));
    }

    /**
     * Řádky storna, které řádek zrušilo nebo obnovilo až po konci období. Storno zápisu bez čísel dvojic má řádky za celý
     * zápis, vyberou se z nich zrcadla tohoto řádku (účet a částka); neodpovídá-li žádný, všechny.
     *
     * @return array<int,true>
     */
    private function laterReversal(int $line): array
    {
        ['entry_id' => $entry, 'pair_no' => $pair, 'account_code' => $account, 'cost_cents' => $amount] = $this->lines[$line];
        $now = count($this->chain($entry, $pair, $this->period['ends_on']));
        $all = $this->chain($entry, $pair, self::FOREVER);
        if ((count($all) - $now) % 2 === 0) return [];
        [$reversal, $mirror] = $all[$now];
        $lines = $this->costLines([$reversal], $mirror);
        $sign = $now % 2 === 0 ? -1 : 1;
        $exact = array_filter($lines, fn (int $id): bool => $this->lines[$id]['account_code'] === $account && $this->lines[$id]['cost_cents'] === $sign * $amount);
        return array_fill_keys($exact === [] ? $lines : $exact, true);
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

    /** Zápis na začátku řetězu oprav, ke kterému řádek patří (u řádku bez opravy jeho vlastní zápis). */
    private function root(int $line): int
    {
        ['entry_id' => $entry, 'pair_no' => $pair] = $this->lines[$line];
        for ($depth = 0; $depth < self::MAX_DEPTH; ++$depth) {
            if (isset($this->reverses[$entry])) $entry = $this->reverses[$entry];
            elseif (isset($this->mirrors[$entry][$pair ?? 0])) [$entry, $pair] = $this->mirrors[$entry][$pair];
            else return $entry;
        }
        self::reject();
    }

    /** Všechny řádky skupiny včetně kompenzací a cílů společných alokací jejích řádků. @return list<int> */
    private function groupLines(string $group): array
    {
        $out = [];
        foreach ($this->groups[$group] as $entry) $out = [...$out, ...$this->linesOf[$entry] ?? []];
        foreach ($out as $source) foreach ($this->derived[$source] ?? [] as $id) if (isset($this->lines[$id])) $out[] = $id;
        return $out;
    }

    /**
     * Řádek jen přeřazuje náklad z jiného období: společná alokace dřívějšího zdroje nebo její zrušení v dalším roce (starší
     * data). V tomto období z něj nic nepřibývá (součet s kompenzací je nula), financuje se v období svého zdroje.
     */
    public function moved(int $line): bool
    {
        $source = $this->sourceOf[$line] ?? null;
        return $source !== null && $this->entries[$this->lines[$source]['entry_id']]['period_id'] !== $this->entries[$this->lines[$line]['entry_id']]['period_id'];
    }

    /**
     * Řádek dokazatelně patří k původnímu nákladu: je to kompenzace rozděleného nákladu, storno zápisu s nákladem nebo dobropis
     * k faktuře s nákladem (i z dřívějšího období a rozdělený společnou alokací). Ručně zapsaná oprava, dobropis bez faktury
     * ani záporný řádek původního dokladu vazbu nemají. Na rozdíl od {@see original()} neřeší, který z řádků dokladu oprava snižuje.
     */
    public function linked(int $line): bool
    {
        $source = $this->sourceOf[$line] ?? $line;
        if (!isset($this->lines[$line], $this->lines[$source])) return false;
        if ($source !== $line && $this->lines[$source]['cost_cents'] > 0) return true;
        $entry = $this->lines[$source]['entry_id'];
        if (!isset($this->noteOf[$entry]) && $this->corrected($source) === null) return false;
        foreach ($this->costLines($this->groups[$this->groupOf[$entry]]) as $id) {
            if ($this->lines[$id]['cost_cents'] > 0 && !isset($this->noteOf[$this->lines[$id]['entry_id']]) && $this->corrected($id) === null) return true;
        }
        return false;
    }

    /** Oprava podle vazby snižuje jen náklad jiného období: žádný z řádků, které opravuje, do posuzovaného období nepatří ({@see original()}). */
    public function earlier(int $line): bool
    {
        $original = $this->original($line);

        return $original !== null && !in_array((int) $this->period['id'], array_column($original['lines'], 'period_id'), true);
    }

    /**
     * Opravy v činnosti, ve které jejich doklad nemá dost vlastního nákladu: jeho řádky této činnosti dávají za posuzované období záporný součet.
     * Oprava pak aspoň zčásti patří k nákladu dokladu v jiné činnosti. Stornovaný náklad a náklad převzatý společnou alokací se v součtu vyruší samy.
     * Řádky zápisu z dřívějšího období součet nesnižují, opravují náklad onoho roku (stejně jako v {@see limits()}).
     *
     * @param list<int> $lines navázané opravy
     * @return list<int>
     */
    public function misplaced(array $lines): array
    {
        $groups = [];
        foreach ($lines as $line) if (($group = $this->of($line)['group']) !== null) $groups[$group][] = $line;
        $rows = [];
        foreach (array_keys($groups) as $group) {
            $rows[$group] = array_values(array_filter(array_unique($this->groupLines($group)),
                fn (int $id): bool => $this->current($id) && self::cost($this->lines[$id]) && !$this->moved($id)));
        }
        $kinds = self::activityKinds($this->db, $this->supplier, array_merge($lines, ...array_values($rows)));
        $out = [];
        foreach ($groups as $group => $own) {
            $net = $earlier = [];
            foreach ($rows[$group] as $id) {
                $kind = $kinds[$id] ?? 0;
                $root = $this->root($id);
                if ($this->inPeriod($root)) $net[$kind] = ($net[$kind] ?? 0) + $this->lines[$id]['cost_cents'];
                else $earlier[$root][$kind] = ($earlier[$root][$kind] ?? 0) + $this->lines[$id]['cost_cents'];
            }
            foreach ($earlier as $sums) foreach ($sums as $kind => $cents) $net[$kind] = ($net[$kind] ?? 0) + max(0, $cents);
            foreach ($own as $line) if (($net[$kinds[$line] ?? 0] ?? 0) < 0) $out[] = $line;
        }

        return $out;
    }

    /** Druh činnosti řádků deníku. @param list<int> $lines @return array<int,int> */
    public static function activityKinds(Connection $db, int $supplier, array $lines): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($lines)), self::BATCH) as $ids) {
            $stmt = $db->pdo()->prepare("SELECT d.line_id,d.dimension_value_id FROM journal_entry_line_dimensions d
                JOIN dimension_types t ON t.id=d.dimension_type_id AND t.system_key='activity_kind' WHERE t.supplier_id=? AND d.line_id IN (" . self::marks($ids) . ')');
            $stmt->execute([$supplier, ...$ids]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $line => $kind) $out[(int) $line] = (int) $kind;
        }

        return $out;
    }

    /** Kompenzace rozděleného nákladu: jen vyrovnává svůj zdrojový řádek, náklad přešel na cíle alokace. */
    public function offset(int $line): bool
    {
        $source = $this->sourceOf[$line] ?? null;

        return $source !== null && isset($this->lines[$line], $this->lines[$source]) && $this->lines[$line]['cost_cents'] < 0 && $this->lines[$source]['cost_cents'] > 0;
    }

    /** Řádek je cíl společné alokace a rozdělené jsou všechny náklady jeho faktury z tohoto období; dobropis pak jde rozdělit stejně. */
    public function fullyAllocated(int $line): bool
    {
        $source = $this->sourceOf[$line] ?? 0;
        if (!isset($this->targets[$source][$line])) return false;
        $entries = array_filter($this->groups[$this->groupOf[$this->lines[$source]['entry_id']]], fn (int $entry): bool => !isset($this->noteOf[$entry]));
        foreach ($this->costLines($entries) as $id) if ($this->current($id) && $this->valid($id, $this->period['ends_on']) && $this->allocatedLines($id, $this->period['ends_on']) === []) return false;
        return true;
    }

    /** Cíle, které k datu nesou částku řádku převzatého společnou alokací. @return array<int,string> cíl => buňka klíče */
    private function allocatedLines(int $line, string $until): array
    {
        return array_filter($this->targets[$line] ?? [], fn (int $target): bool => $this->entries[$this->lines[$target]['entry_id']]['entry_date'] <= $until, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Řádky opravy (nebo opravené faktury), jak vstupují do podkladů J6: místo řádku převzatého společnou alokací jeho cíle.
     * Je-li alokací rozdělený i sám náklad, stačí mu cíle téže buňky klíče; nemá-li je oprava, patří k němu všechny.
     *
     * @param list<int> $lines @return list<int>
     */
    private function allocatedTo(array $lines, int $cost, string $until): array
    {
        $cell = $this->targets[$this->sourceOf[$cost] ?? 0][$cost] ?? null;
        $out = [];
        foreach ($lines as $id) {
            $targets = $this->allocatedLines($id, $until);
            if ($targets === []) {
                $out[] = $id;
                continue;
            }
            $same = $cell === null ? [] : array_keys($targets, $cell, true);
            $out = [...$out, ...($same === [] ? array_keys($targets) : $same)];
        }
        return array_values(array_unique($out));
    }

    /** Řádek opravy, který do data nic nezrušilo ani znovu neobnovilo: jen u něj je zřejmé, který zápis opravu nese. */
    private function standing(int $line, string $until): bool
    {
        return $this->corrected($line) === null && $this->chain($this->lines[$line]['entry_id'], $this->lines[$line]['pair_no'], $until) === [];
    }

    /** Řádek k datu platí: není zrušený ani sám není opravou. */
    private function valid(int $line, string $until): bool
    {
        return $this->corrected($line) === null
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
        $start += array_fill_keys($this->allocationSources(array_keys($start), $lineIds), true);
        $this->follow(array_keys($start));
        $this->own(array_keys($this->entries));
        $documents = $this->documents();
        if ($documents !== []) {
            $this->follow($this->documentEntries($documents));
            $this->own(array_keys($this->entries));
        }
        $this->loadLines(array_keys($this->entries));
        $this->loadAllocations();
        $this->assignGroups();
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
                    foreach ($this->links("SELECT entry_id,pair_no,reversal_entry_id,reversal_pair_no FROM journal_pair_reversals FORCE INDEX ({$index})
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
            $notes = $this->column("SELECT id FROM purchase_invoices FORCE INDEX (idx_pi_parent)
                WHERE supplier_id=? AND parent_purchase_invoice_id IN (" . self::marks($chunk) . ") AND document_kind='credit_note'", $chunk);
            foreach (array_chunk($notes, self::BATCH) as $ids) {
                foreach ($this->rows('SELECT id,document_kind,parent_purchase_invoice_id AS parent FROM purchase_invoices FORCE INDEX (PRIMARY)
                    WHERE supplier_id=? AND id IN (' . self::marks($ids) . ')', $ids) as $row) {
                    if ($row['document_kind'] !== 'credit_note' || $row['parent'] === null) continue;
                    $this->kinds[(int) $row['id']] = 'credit_note';
                    $this->roots[(int) $row['id']] = (int) $row['parent'];
                    $this->roots[(int) $row['parent']] ??= (int) $row['parent'];
                }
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
        foreach (array_diff_key($this->entries, $this->allocations) as $id => $entry) {
            $owner = $this->owners[$id] ?? null;
            $document = $owner !== null && $owner['type'] === 'purchase_invoice' ? $owner['id'] : null;
            if ($document !== null && isset($this->roots[$document])) {
                $group = 'purchase:' . $this->roots[$document];
                if (($this->kinds[$document] ?? null) === 'credit_note') $this->noteOf[$id] = $document;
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

    /** @param list<int> $entries */
    private function loadLines(array $entries): void
    {
        foreach (array_chunk($entries, self::BATCH) as $chunk) {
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

    /**
     * Zápisy zdrojových řádků, ze kterých požadované cíle společných alokací vznikly.
     *
     * @param list<int> $entries @param list<int> $lineIds @return list<int>
     */
    private function allocationSources(array $entries, array $lineIds): array
    {
        $batches = [];
        foreach (array_chunk($entries, self::BATCH) as $chunk) {
            $marks = self::marks($chunk);
            $batches = [...$batches, ...$this->column("SELECT b.id FROM joint_allocation_batches b
                LEFT JOIN joint_allocation_cancellations c ON c.supplier_id=b.supplier_id AND c.batch_id=b.id AND c.reversal_entry_id IS NOT NULL
                WHERE b.supplier_id=? AND b.journal_entry_id IN ({$marks}) AND c.id IS NULL", $chunk),
                ...$this->crossPeriodCancellations("b.journal_entry_id IN ({$marks})", $chunk),
                ...$this->crossPeriodCancellations("c.reversal_entry_id IN ({$marks})", $chunk)];
        }
        $this->project($batches);
        $sources = array_values(array_unique(array_intersect_key($this->sourceOf, array_flip($lineIds))));
        $out = [];
        foreach (array_chunk($sources, self::BATCH) as $chunk) {
            $out = [...$out, ...$this->column('SELECT DISTINCT entry_id FROM journal_entry_lines FORCE INDEX (PRIMARY) WHERE supplier_id=? AND id IN (' . self::marks($chunk) . ')', $chunk)];
        }
        return $out;
    }

    /**
     * Dávky zrušené v jiném období, než ve kterém vznikly (starší data, nové takové zrušení modul alokací odmítne). V roce
     * alokace pro J6 platí a v roce zrušení jsou v podkladech řádky zrušení, proto patří ke zdroji v obou. Dávka zrušená v
     * témže období se vyruší a nenačítá se.
     *
     * @param list<int> $params @return list<int>
     */
    private function crossPeriodCancellations(string $condition, array $params): array
    {
        return $this->column("SELECT c.batch_id FROM joint_allocation_cancellations c
            JOIN joint_allocation_batches b FORCE INDEX (PRIMARY) ON b.supplier_id=c.supplier_id AND b.id=c.batch_id
            JOIN journal_entries a FORCE INDEX (PRIMARY) ON a.supplier_id=c.supplier_id AND a.id=b.journal_entry_id
            JOIN journal_entries r FORCE INDEX (PRIMARY) ON r.supplier_id=c.supplier_id AND r.id=c.reversal_entry_id
            WHERE c.supplier_id=? AND r.period_id<>a.period_id AND {$condition}", $params);
    }

    /** Společné alokace načtených řádků a jejich zápisy. Nárok zdroje se zrušením alokace maže, zdroje zrušené dávky určuje její snímek. */
    private function loadAllocations(): void
    {
        $batches = [];
        foreach (array_chunk(array_keys($this->lines), self::BATCH) as $chunk) {
            $batches = [...$batches, ...$this->column('SELECT DISTINCT sc.batch_id FROM joint_allocation_source_claims sc
                JOIN joint_allocation_batches b ON b.supplier_id=sc.supplier_id AND b.id=sc.batch_id
                WHERE sc.supplier_id=? AND sc.line_id IN (' . self::marks($chunk) . ') AND b.journal_entry_id IS NOT NULL', $chunk)];
        }
        foreach ((new J6CancelledBatchSources($this->db))->forBatches($this->supplier, $this->crossPeriodCancellations('1=1', [])) as $batch => $sources) {
            if (array_intersect_key(array_flip($sources), $this->lines) !== []) $batches[] = $batch;
        }
        $this->project($batches);
        $missing = array_keys(array_diff_key($this->allocations, $this->entries));
        if ($missing === []) return;
        $this->follow($missing);
        $this->loadLines($missing);
    }

    /** Vazby kompenzací a cílů na zdrojové řádky z neměnné projekce dávek. @param list<int> $batches */
    private function project(array $batches): void
    {
        $repository = new JointAllocationReadRepository($this->db);
        foreach (array_chunk(array_values(array_diff(array_unique($batches), array_keys($this->projected))), self::BATCH) as $chunk) {
            $this->projected += array_fill_keys($chunk, true);
            $projections = $repository->ledgerProjectionsForBatches($this->supplier, $chunk, $this->lock);
            foreach ($projections as $projection) foreach ($projection as $id => $line) {
                if ($line['role'] === 'source') continue;
                $this->sourceOf[$id] = (int) $line['source_line_id'];
                $this->derived[(int) $line['source_line_id']][] = $id;
                $this->allocations[$line['journal_entry_id']] = true;
                if ($line['role'] === 'target') $this->targets[(int) $line['source_line_id']][$id] = implode(':', array_column($line['axes'], 'value_id'));
            }
        }
    }

    /** Řádky podle klíče, při potvrzení se zámkem. @param list<int|string> $params @return list<array<string,mixed>> */
    private function rows(string $sql, array $params): array
    {
        return $this->links($sql . ($this->lock ? ' FOR UPDATE' : ''), $params);
    }

    /**
     * Vyhledání vazeb bez zámku: podmínka na sloupec, který je většinou NULL (rodič faktury, storno zápisu), by zamkla i mezeru
     * v indexu a zdržela vkládání dokladů jiných firem. Storno i dobropis zaúčtuje jen ten, kdo drží zámek období firmy;
     * potvrzení ho bere jako první, takže čtení vidí jejich poslední stav.
     *
     * @param list<int|string> $params @return list<array<string,mixed>>
     */
    private function links(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$this->supplier, ...$params]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<int|string> $params @return list<int> */
    private function column(string $sql, array $params): array
    {
        return array_map(static fn (array $row): int => (int) reset($row), $this->links($sql, $params));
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
