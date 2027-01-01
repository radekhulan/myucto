<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Záporné řádky nákladů (opravy, dobropisy, aktivace, rozpuštění rezerv, odklady) ve fondech, na které se nečerpá, v posouzení
 * s čerpáním na jiný náklad. Posouzení o nich tvrdí, že na původní náklad se letos nečerpá; u řádku bez vazby na původní náklad
 * to program neověří, proto je náhled i doklad posouzení vypíšou ({@see J6FundingCapacity::unfundedCorrections()}).
 *
 * Členové a vazby se přidávají před řádky. Paměť je úměrná počtu členů fondů nákladů a vazeb.
 */
final class J6UnfundedCorrections
{
    /** @var array<string,string> člen fondu nákladů => kotva */
    private array $poolOf = [];
    /** @var array<string,string> kotva => doložení fondu */
    private array $evidence = [];
    /** @var array<string,true> fondy s kladným nákladem */
    private array $withCost = [];
    /** @var array<string,int> náklad => čerpání vazbami i modulem fondů, po odečtení storen */
    private array $used = [];
    /** @var array<string,array{source_id:string,line_id:int,account_code:string,date:string,amount_cents:int,deductible_cents:int,anchor:string}> */
    private array $negative = [];

    public function pool(string $anchor, string $evidence): void
    {
        $this->evidence[$anchor] = $evidence;
    }

    public function member(string $anchor, string $id): void
    {
        $this->poolOf[$id] = $anchor;
    }

    public function link(string $cost, int $amount): void
    {
        $this->used[$cost] = ($this->used[$cost] ?? 0) + $amount;
    }

    /** @param iterable<array<string,mixed>> $rows řádky výsledku kalkulátoru */
    public function add(iterable $rows): void
    {
        foreach ($rows as $row) {
            $release = $row['fund_release'] ?? null;
            if (is_array($release) && ($release['mode'] ?? null) === 'capital' && ($release['cost_line_id'] ?? null) !== null) {
                $this->link('line:' . $release['cost_line_id'], $row['amount_cents']);
            }
            $id = (string) $row['id'];
            $anchor = $this->poolOf[$id] ?? null;
            if ($anchor === null || $row['kind'] !== 'expense') continue;
            if ($row['amount_cents'] > 0) $this->withCost[$anchor] = true;
            elseif ($row['amount_cents'] < 0) $this->negative[$id] = ['source_id' => $id, 'line_id' => (int) $row['line_id'],
                'account_code' => (string) $row['account_code'], 'date' => (string) ($row['date'] ?? ''),
                'amount_cents' => $row['amount_cents'], 'deductible_cents' => (int) ($row['deductible_cents'] ?? 0), 'anchor' => $anchor];
        }
    }

    /**
     * `corrections_only` = řádek je ve fondu složeném jen z oprav.
     *
     * @return list<array{source_id:string,line_id:int,account_code:string,date:string,amount_cents:int,deductible_cents:int,anchor:string,corrections_only:bool,evidence:string}>
     */
    public function rows(): array
    {
        $used = array_filter($this->used, static fn (int $amount): bool => $amount > 0);
        if ($used === []) return [];
        $drawn = [];
        foreach ($used as $cost => $_) if (isset($this->poolOf[$cost])) $drawn[$this->poolOf[$cost]] = true;
        $out = [];
        foreach ($this->negative as $row) {
            if (!isset($drawn[$row['anchor']])) $out[] = $row + ['corrections_only' => !isset($this->withCost[$row['anchor']]),
                'evidence' => $this->evidence[$row['anchor']] ?? ''];
        }
        return $out;
    }

    /** Nejvýš tolik znaků doložení fondu u jednoho řádku dokladu; celé doložení je v důkazech posouzení. */
    private const int EVIDENCE_LENGTH = 300;

    /**
     * Část dokladu posouzení; bez oprav prázdná.
     *
     * @param list<array<string,mixed>> $rows {@see J6FundingCapacity::documentCorrections()}
     * @return array<string,array{0:list<string>,1:list<list<string>>}>
     */
    public static function table(array $rows): array
    {
        if ($rows === []) return [];
        return [self::TITLE => [['Doklad', 'Podklad', 'Účet', 'Datum', 'Částka Kč', 'Uznatelné Kč', 'Fond'],
            array_map(static fn (array $row): array => [$row['label'] !== '' ? $row['label'] : 'Bez čísla dokladu',
                mb_strimwidth($row['evidence'], 0, self::EVIDENCE_LENGTH, '…', 'UTF-8'), $row['account_code'], $row['date'],
                bcdiv((string) $row['amount_cents'], '100', 2), bcdiv((string) $row['deductible_cents'], '100', 2),
                $row['corrections_only'] ? 'Jen z oprav' : 'S nákladem bez čerpání'], $rows)]];
    }

    /**
     * Význam části {@see table()} do údajů o posouzení, jednou pro všechny řádky.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{string,string}>
     */
    public static function note(array $rows): array
    {
        return $rows === [] ? [] : [[self::TITLE, 'Řádků: ' . count($rows) . '. Na původní náklad se podle doložení v tomto období nečerpá. '
            . 'Program to u oprav bez vazby na původní doklad neověří.']];
    }

    private const string TITLE = 'Opravy bez čerpání';
}
