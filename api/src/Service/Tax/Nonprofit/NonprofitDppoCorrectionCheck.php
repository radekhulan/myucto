<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CorrectedCalculation;
use MyInvoice\Service\Tax\Return\PreFinalizeCheckService;

/**
 * Opravy nákladů (dobropisy, storna) zadané v posouzení J6 jinak, než jak se zacházelo s původním nákladem.
 *
 * Přiznání bere uznatelnost opravy z J6 a s původním nákladem ji neporovnává. Oprava uznaného nákladu zadaná jako neuznaná
 * proto sníží základ daně bez upozornění (§ 23 odst. 1 ZDP), opačně zadaná ho zvýší. Kontrola původ najde podle vazeb
 * ({@see CostCorrections::original()}) a dopad nechá spočítat výpočtem J6 ({@see J6CorrectedCalculation}): `lowered` = se
 * správným zadáním by základ vyšel vyšší, nebo to nejde vyloučit. Ostatní nálezy jsou jen k ověření.
 *
 * Mimo kontrolu jsou rezervy a opravné položky, aktivace, změna stavu zásob a uzávěrkové zápisy: na straně Dal mají
 * zůstatek běžně a původní náklad nemají.
 */
final readonly class NonprofitDppoCorrectionCheck
{
    /** Uznatelnost opravy neodpovídá původnímu nákladu a snižuje základ. */
    public const string LOWERED = 'lowered';
    /** Totéž, ale opravu na nedaňovém účtu nebo dokladu J6 jako uznanou nepřijme. */
    public const string FORCED = 'forced';
    /** Oprava dřívějšího nákladu ve fondu letošního nákladu omezila čerpání, a tím i jeho krácení. */
    public const string POOLED = 'pooled';
    /** Dopad rozporu výpočet J6 neurčil, nižší základ vyloučit nejde. */
    public const string UNKNOWN = 'unknown';
    /** Uznatelnost opravy neodpovídá původnímu nákladu, základ ale nesnižuje. */
    public const string DIFFERENT = 'different';
    /** Původní náklad byl uznaný jen zčásti nebo jde o odpis: poměr posoudí účetní. */
    public const string PARTIAL = 'partial';
    /** Původní náklad nebo jeho zacházení účetnictví neprokazuje. */
    public const string UNLINKED = 'unlinked';

    public const array BLOCKING = [self::LOWERED, self::FORCED, self::POOLED, self::UNKNOWN];

    /** @var array<string,string> důvod => co s nálezem udělat */
    private const array MESSAGES = [
        self::LOWERED => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad, a základ daně kvůli tomu vychází nižší. Nastavte u ní v daňovém posouzení uznatelnou část podle původního nákladu a posouzení znovu potvrďte.',
        self::FORCED => 'Oprava uznaného nákladu je na daňově neuznatelném účtu nebo dokladu, a základ daně kvůli tomu vychází nižší. Opravte účet nebo daňovou uznatelnost dokladu, pak v daňovém posouzení načtěte aktuální podklady a znovu ho potvrďte.',
        self::POOLED => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru. Snížila částku, kterou na něj jde čerpat, a základ daně kvůli tomu vychází nižší. V daňovém posouzení ji přesuňte do fondu jiného letošního nákladu téže činnosti, na který se nečerpá, a čerpání doplňte. Není-li takový náklad, zadejte hrazený náklad jako neuznatelný bez vazby na dotaci nebo dar a zdroj uveďte v jeho doložení.',
        self::UNKNOWN => 'Zadání opravy nákladu neodpovídá původnímu nákladu a program neumí spočítat, jak by základ daně vyšel se správným zadáním. Nižší základ proto nejde vyloučit. V daňovém posouzení nastavte uznatelnou část opravy podle původního nákladu. Je-li oprava nákladu z dřívějšího roku ve fondu nákladu hrazeného z dotace nebo daru, přesuňte ji do fondu jiného letošního nákladu téže činnosti.',
        self::DIFFERENT => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad. Základ daně kvůli tomu nevychází nižší, může být ale zbytečně vyšší. Uznatelnou část ověřte v daňovém posouzení.',
        self::PARTIAL => 'Původní náklad byl daňově uznaný jen zčásti nebo jde o odpis a uznatelná část opravy neodpovídá jeho poměru. Ověřte ji v daňovém posouzení podle toho, které části nákladu se oprava týká.',
        self::UNLINKED => 'Účetnictví neprokazuje, ke kterému nákladu oprava patří nebo jak byl daňově uznaný. Ověřte v daňovém posouzení, že uznatelná část opravy odpovídá původnímu nákladu.',
    ];
    private const string LOCKED = 'Období je uzavřené: nejdřív ho v uzávěrce znovu otevřete, jinak daňové posouzení změnit nejde.';

    public function __construct(
        private Connection $db,
        private AccountingPeriodRepository $periods,
        private TaxReturnRepository $returns,
        private NonprofitTaxAssessmentRepository $assessments,
        private J6FundingProjection $funding,
        private J6CorrectedCalculation $calculation,
    ) {}

    /**
     * Položky předfinalizační kontroly: rozpor, který snižuje základ, finalizaci zastaví, ostatní nálezy jen upozorní.
     *
     * @param array<string,mixed> $nonprofit podklady výpočtu 504
     * @return list<array<string,mixed>>
     */
    public function checks(int $supplierId, array $nonprofit, string $periodStatus): array
    {
        $findings = $this->findings($supplierId, $nonprofit);
        $locale = Locale::current();
        $out = [];
        foreach (['cost_corrections' => true, 'cost_corrections_review' => false] as $key => $blocking) {
            $items = array_values(array_filter($findings, static fn (array $item): bool => in_array($item['reason'], self::BLOCKING, true) === $blocking));
            if ($items === [] && !$blocking) continue;
            $issues = [];
            foreach (array_intersect_key(self::MESSAGES, array_flip(array_column($items, 'reason'))) as $message) $issues[] = ErrorCatalog::lookup($message, $locale);
            if ($items !== [] && !in_array($periodStatus, ['open', 'closing'], true)) $issues[] = ErrorCatalog::lookup(self::LOCKED, $locale);
            $out[] = ['key' => $key, 'severity' => $blocking ? PreFinalizeCheckService::BLOCKING : 'warning', 'ok' => $items === [],
                'value' => ['issues' => $issues, 'items' => $items, 'period_id' => $nonprofit['assessment']['period_id']]];
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $nonprofit podklady výpočtu 504 (`assessment`, `adjustments`)
     * @return list<array{reason:string,line_id:int,document:?string,date:string,account_code:string,amount:float}>
     */
    public function findings(int $supplierId, array $nonprofit): array
    {
        ['id' => $assessmentId, 'period_id' => $periodId, 'result' => $result] = $nonprofit['assessment'];
        $rows = array_column($result['rows'], null, 'id');
        $candidates = $this->candidates($supplierId, $periodId, $rows);
        $period = $candidates === [] ? null : $this->periods->findById($supplierId, $periodId);
        if ($period === null) return [];
        $corrections = CostCorrections::forLines($this->db, $supplierId, array_keys($candidates), $period, false);
        $originals = [];
        foreach (array_keys($candidates) as $line) {
            $original = $corrections->original($line);
            if ($original !== null) $originals[$line] = $original;
        }
        $expected = $this->expected($supplierId, $periodId, $rows, $nonprofit['adjustments'] ?? [], $candidates, $originals);
        $reasons = $lower = $other = [];
        foreach ($candidates as $line => $id) {
            $row = $rows[$id];
            $target = $expected[$line] ?? null;
            if ($target === null) {
                // Kladný řádek bez vazby je běžný náklad; neuznatelnost vynucená účtem nebo dokladem se zadáním nezmění.
                if ($row['amount_cents'] < 0 && NonprofitTaxRules::deductibleZeroReason($row) === null) $reasons[$id] = self::UNLINKED;
                continue;
            }
            $entered = $row['decision']['deductible_cents'];
            if ($entered === $target['cents']) continue;
            if (!$target['certain']) {
                $reasons[$id] = self::PARTIAL;
            } elseif ($entered > $target['cents']) {
                // Vyšší uznatelná část nákladu (u opravy méně záporná) výsledek snižuje.
                if (NonprofitTaxRules::deductibleZeroReason($row) !== null) $reasons[$id] = self::FORCED;
                else $lower[$id] = $target['cents'];
            } else {
                $other[$id] = $target['cents'];
            }
        }
        $pools = $this->drawnPools($supplierId, $assessmentId, $periodId, $rows, $originals);
        $current = $result['assessed_result_cents'];
        foreach ([[$lower, self::LOWERED], [$other, self::LOWERED]] as [$changes, $reason]) {
            if ($changes === []) continue;
            // Oprava dřívějšího nákladu do krácení letošního nepatří, se správným zadáním se proto počítá mimo jeho fond.
            [$funded, $unlinked] = self::released($pools, $changes, false);
            $corrected = $this->calculation->assessedResult($supplierId, $assessmentId, $changes + $funded, $unlinked);
            $found = $corrected === null ? self::UNKNOWN : ($corrected > $current ? $reason : self::DIFFERENT);
            foreach (array_keys($changes) as $id) $reasons[$id] = $found;
        }
        foreach ($pools as $pool) {
            if ($pool['raise'] === 0) continue;
            $changes = array_intersect_key($lower + $other, $pool['corrections']);
            [$funded, $unlinked] = self::released([$pool], $pool['corrections'], true);
            $corrected = $pool['costs'] === null ? null : $this->calculation->assessedResult($supplierId, $assessmentId, $changes + $funded, $unlinked);
            if ($corrected !== null && $corrected <= $current) continue;
            foreach (array_keys($pool['corrections']) as $id) $reasons[$id] = $corrected === null ? self::UNKNOWN : self::POOLED;
        }

        return $this->described($supplierId, $rows, $reasons);
    }

    /**
     * Opravy v podkladech: záporné nákladové řádky a storna dřívějších oprav.
     *
     * @param array<string,array<string,mixed>> $rows
     * @return array<int,string> řádek deníku => id řádku J6
     */
    private function candidates(int $supplierId, int $periodId, array $rows): array
    {
        $roles = new AccountingRoleProfile(AccountingFrameworkService::CZ_504);
        $skipped = ['56', '57', $roles->account('reserve.legal.expense'), $roles->account('provision.legal.expense')];
        $costs = [];
        foreach ($rows as $id => $row) {
            if ($row['kind'] !== 'expense' || ($row['line_id'] ?? null) === null || ($row['origin']['type'] ?? null) === 'closing') continue;
            foreach ($skipped as $prefix) if (str_starts_with((string) $row['account_code'], $prefix)) continue 2;
            $costs[(int) $row['line_id']] = (string) $id;
        }
        $out = array_filter($costs, static fn (string $id): bool => $rows[$id]['amount_cents'] < 0);
        $reversals = CostCorrections::reversalCosts($this->db, $supplierId, $periodId);
        $out += array_intersect_key($costs, $reversals);
        // Storno rozdělené společnou alokací vstupuje do podkladů jejími cíli.
        $allocated = array_keys(array_filter($reversals));
        $period = $allocated === [] ? null : $this->periods->findById($supplierId, $periodId);
        if ($period !== null) {
            $corrections = CostCorrections::forLines($this->db, $supplierId, $allocated, $period, false);
            foreach ($allocated as $line) $out += array_intersect_key($costs, array_fill_keys($corrections->assessed($line), true));
        }

        return $out;
    }

    /**
     * Uznatelná část oprav podle původního nákladu (se znaménkem řádku). `certain` = původní náklad byl uznaný celý, nebo vůbec.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param list<array<string,mixed>> $adjustments
     * @param array<int,string> $candidates
     * @param array<int,array<string,mixed>> $originals
     * @return array<int,array{cents:int,certain:bool}>
     */
    private function expected(int $supplierId, int $periodId, array $rows, array $adjustments, array $candidates, array $originals): array
    {
        $wanted = [];
        foreach ($originals as $original) foreach ($original['lines'] as $line) $wanted[$line['period_id']]['line:' . $line['line_id']] = true;
        $known = [];
        foreach ($wanted as $period => $ids) {
            $known += $period === $periodId ? self::deductible(array_intersect_key($rows, $ids), $adjustments, true) : $this->prior($supplierId, $period, $ids);
        }
        $out = $excess = [];
        foreach ($originals as $line => $original) {
            $amount = $deductible = 0;
            foreach ($original['lines'] as $item) {
                $source = $known['line:' . $item['line_id']] ?? null;
                if ($source === null) continue 2;
                $deductible += $source[0];
                $amount += $source[1];
            }
            if ($amount === 0) continue;
            $row = $rows[$candidates[$line]];
            $whole = $deductible === $amount;
            $out[$line] = ['cents' => $whole ? $row['amount_cents'] : (int) round($row['amount_cents'] * $deductible / $amount),
                'certain' => ($whole || $deductible === 0) && !str_starts_with((string) $row['account_code'], '551')];
            if ($deductible === 0 && $row['amount_cents'] < 0) {
                // Víc oprav, než kolik původní náklad činil: neuznaný díl už je vyčerpaný a zbytek patří do základu.
                $key = implode(',', array_column($original['lines'], 'line_id'));
                $excess[$key]['cents'] = max($excess[$key]['cents'] ?? 0, $original['corrected_cents'] - $original['total_cents']);
                $excess[$key]['lines'][] = $line;
            }
        }
        foreach ($excess as ['cents' => $cents, 'lines' => $lines]) {
            // Která z oprav nejdřív vyčerpala neuznaný díl, neříká nic jiného než pořadí: přebytek nesou poslední.
            rsort($lines);
            foreach ($lines as $line) {
                $part = min(max(0, $cents), -$rows[$candidates[$line]]['amount_cents']);
                $out[$line]['cents'] = -$part;
                $cents -= $part;
            }
        }

        return $out;
    }

    /**
     * Uznatelná část a částka nákladů po ručních úpravách přiznání. Letošní náklad se bere tak, jak je zadaný v J6: krácení
     * financováním i roční test se počítají až z celku včetně opravy.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param list<array<string,mixed>> $adjustments
     * @return array<string,array{int,int}>
     */
    private static function deductible(array $rows, array $adjustments, bool $entered): array
    {
        $out = [];
        foreach ($rows as $id => $row) {
            if ($row['kind'] === 'expense') $out[$id] = [$entered ? $row['decision']['deductible_cents'] : $row['deductible_cents'], $row['amount_cents']];
        }
        foreach ($adjustments as $adjustment) {
            $id = $adjustment['source_id'] ?? null;
            if ($adjustment['kind'] === 'expense_addback' && isset($out[$id])) $out[$id][0] = max(0, $out[$id][0] - $adjustment['amount_cents']);
        }

        return $out;
    }

    /**
     * Náklady dřívějšího období z posledního finálního přiznání, bez něj z potvrzeného posouzení J6.
     *
     * @param array<string,true> $ids
     * @return array<string,array{int,int}>
     */
    private function prior(int $supplierId, int $periodId, array $ids): array
    {
        $period = $this->periods->findById($supplierId, $periodId);
        if ($period === null) return [];
        $final = $this->returns->findLastFinalized($supplierId, (int) $period['fiscal_year'], 'po');
        if ($final !== null) {
            $nonprofit = $final['computed']['podklady']['nonprofit_calculation']['data']['nonprofit'] ?? null;

            // Přiznání mimo výpočet 504 náklady po řádcích nedokládá.
            return $nonprofit === null ? [] : self::deductible(array_intersect_key(array_column($nonprofit['assessment']['result']['rows'], null, 'id'), $ids), $nonprofit['adjustments'] ?? [], false);
        }
        $assessment = $this->assessments->latest($supplierId, $periodId);

        return ($assessment['status'] ?? null) !== 'confirmed' ? []
            : self::deductible($this->funding->rows($assessment, array_map(strval(...), array_keys($ids))), [], false);
    }

    /**
     * Fondy nákladů s opravou dřívějšího nákladu, na které se čerpá ze zdroje krátícího náklad. `raise` = o kolik by šlo čerpat
     * víc, kdyby oprava čistý náklad fondu nesnížila. `costs` null = krácení závisí na doloženém překryvu nebo ročním testu.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $originals
     * @return list<array{corrections:array<string,int>,costs:?array<string,int>,drawn:int,raise:int}>
     */
    private function drawnPools(int $supplierId, int $assessmentId, int $periodId, array $rows, array $originals): array
    {
        $prior = [];
        foreach ($originals as $line => $original) {
            if (!in_array($periodId, array_column($original['lines'], 'period_id'), true) && $rows['line:' . $line]['amount_cents'] < 0) $prior['line:' . $line] = -$rows['line:' . $line]['amount_cents'];
        }
        if ($prior === []) return [];
        $revision = $this->assessments->find($supplierId, $assessmentId);
        $facts = $this->funding->coverageFacts($revision);
        if ($facts['links'] === []) return [];
        $remaining = [];
        foreach ($this->funding->usagePages($revision) as $page) foreach ($page as $usage) $remaining[$usage['anchor']] = $usage['remaining_cents'];
        $out = [];
        foreach ($facts['cost_pools'] as $pool) {
            $members = array_fill_keys($pool['members'], true);
            $corrections = array_intersect_key($prior, $members);
            if ($corrections === []) continue;
            $drawn = 0;
            $costs = $sources = [];
            foreach ($facts['links'] as $link) {
                if (!isset($members[$link['cost_id']])) continue;
                $regime = $rows[$link['source_id']]['classification']['regime'] ?? null;
                if ($regime !== null && !NonprofitTaxRules::restrictsFundedCost($regime)) continue;
                $row = $rows[$link['cost_id']];
                $title = $rows[$link['source_id']]['decision']['title'] ?? null;
                if ($regime === null || $title === 'nonbusiness' || $row['decision']['deductible_cents'] !== $row['amount_cents']) $costs = null;
                if ($costs !== null) $costs[$link['cost_id']] = ($costs[$link['cost_id']] ?? 0) + $link['amount_cents'];
                $drawn += $link['amount_cents'];
                $sources[$link['source_id']] = $remaining[$link['source_id']] ?? 0;
            }
            if ($drawn === 0) continue;
            $net = array_sum(array_map(static fn (string $id): int => $rows[$id]['amount_cents'], $pool['members']));
            $raise = $drawn >= $net ? min(array_sum($corrections), array_sum($sources)) : 0;
            if ($costs !== null) {
                $left = $raise;
                foreach ($costs as $id => $cents) {
                    $more = min($left, $rows[$id]['amount_cents'] - $cents);
                    $costs[$id] = ['drawn' => $cents, 'raised' => $cents + $more, 'amount' => $rows[$id]['amount_cents']];
                    $left -= $more;
                }
            }
            $out[] = ['corrections' => $corrections, 'costs' => $costs, 'drawn' => $drawn, 'raise' => $raise];
        }

        return $out;
    }

    /**
     * Čerpání fondů, ve kterých je některá z oprav, zapsané přímo do uznatelné části celého uznaného nákladu. Vazba na zdroj
     * pak odpadne a oprava čerpání neomezuje.
     *
     * @param list<array<string,mixed>> $pools
     * @param array<string,int> $changes
     * @return array{array<string,int>,array<string,true>} uznatelná část nákladů, náklady bez vazby
     */
    private static function released(array $pools, array $changes, bool $raised): array
    {
        $deductible = $unlinked = [];
        foreach ($pools as $pool) {
            if ($pool['costs'] === null || array_intersect_key($pool['corrections'], $changes) === []) continue;
            foreach ($pool['costs'] as $id => $cost) {
                $deductible[$id] = $cost['amount'] - $cost[$raised ? 'raised' : 'drawn'];
                $unlinked[$id] = true;
            }
        }

        return [$deductible, $unlinked];
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,string> $reasons
     * @return list<array{reason:string,line_id:int,document:?string,date:string,account_code:string,amount:float}>
     */
    private function described(int $supplierId, array $rows, array $reasons): array
    {
        $documents = [];
        foreach (array_chunk(array_map(static fn (string $id): int => (int) $rows[$id]['line_id'], array_map(strval(...), array_keys($reasons))), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT l.id, COALESCE(NULLIF(e.document_no,''),e.description) AS document, e.entry_date AS entry_date
                FROM journal_entry_lines l JOIN journal_entries e ON e.id=l.entry_id
                WHERE l.supplier_id=? AND l.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute([$supplierId, ...$chunk]);
            $documents += $stmt->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        }
        $out = [];
        foreach ($reasons as $id => $reason) {
            $line = (int) $rows[$id]['line_id'];
            $out[] = ['reason' => $reason, 'line_id' => $line, 'document' => $documents[$line]['document'] ?? null, 'date' => (string) ($documents[$line]['entry_date'] ?? ''),
                'account_code' => (string) $rows[$id]['account_code'], 'amount' => $rows[$id]['amount_cents'] / 100];
        }

        return $out;
    }
}
