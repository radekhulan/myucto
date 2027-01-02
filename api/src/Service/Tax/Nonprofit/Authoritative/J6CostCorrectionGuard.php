<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Pravidla pro opravy nákladů, na které se čerpá, v novém posouzení (náhled i potvrzení). Jen odmítají zadání, výsledek nemění;
 * přepočet uloženého posouzení je nepoužije, mohlo vzniknout dřív, než platila.
 */
final readonly class J6CostCorrectionGuard
{
    /** Opravy vedle nákladu, na který čerpá modul fondů ({@see besideCapital()}). */
    public const string BESIDE_CAPITAL = 'funding_correction_beside_capital';
    /** Na hrazené náklady fondu se čerpá víc, než z nich po opravách zbývá ({@see assertCorrectedCosts()}). */
    public const string OVERDRAWN = 'funding_corrected_overdrawn';
    /** Opravený doklad má hrazené i nehrazené řádky a hrazené by samy meze nesplnily ({@see assertCorrectedCosts()}). */
    public const string MIXED_ROWS = 'funding_corrected_rows';

    /** @param ?J6CostOrigins $origins null = o původu oprav není nic prokázané */
    public function __construct(private J6WorkingStore $store, private ?J6CostOrigins $origins) {}

    /**
     * Oprava, která podle vazby snižuje jen náklad jiného období, nesmí být ve fondu, na který se čerpá: snížila by čistou částku letošního
     * nákladu, ke kterému nepatří, a s ní i to, co z něj jde zaplatit. Patří do fondu jen z oprav. Čerpá se vazbou nebo modulem fondů, bez ohledu
     * na režim zdroje. Volá se po {@see J6FundingResolver::prepare()}.
     */
    public function assertNoEarlierCorrections(): void
    {
        $lines = [];
        foreach ($this->store->stream("SELECT s.source_id FROM {resolved_pool_members} m JOIN {sources} s ON s.source_id=m.member_id AND s.current_row=1
                WHERE m.pool_kind='expense' AND s.amount_cents<0 AND m.anchor IN (SELECT e.cost_anchor FROM {funding_link_eval} e
                    UNION SELECT c.anchor FROM (" . J6FundingResolver::capitalDrawnSql() . ") k JOIN {resolved_pool_members} c ON c.pool_kind='expense' AND c.member_id=k.cost_id
                        WHERE k.drawn_cents<>0)", [], 'source_id') as $row) {
            $lines[self::line($row['source_id'])] = (string) $row['source_id'];
        }
        if ($lines === [] || $this->origins === null) return;
        foreach ($this->origins->of(array_keys($lines)) as $line => $origin) {
            if ($origin['earlier']) throw NonprofitTaxAssessmentException::earlierCorrectionInFundedPool($lines[$line]);
        }
    }

    /**
     * Posouzení bez financování, ve kterém modul fondů krátí náklad: oprava téhož nákladu mimo fondy by nechala uznatelnou i část, kterou modul
     * fondů zaplatil. Odmítne se oprava kráceného nákladu a oprava bez vazby v jeho činnosti, je-li náklad uznatelný jen zčásti nebo je činnost
     * v ročním testu. U plně uznatelného nákladu mimo test rozdíl v základu dává jen čerpání nad náklad po opravě, proto se jen upozorní. Oprava,
     * která prokazatelně patří jinému nákladu nebo jinému období, a kompenzace společné alokace se vynechají. Oprava hrazeného dokladu v jiné činnosti
     * patří k jeho platnému nákladu v té činnosti; když tam doklad žádný nemá, opravuje hrazený náklad a posuzuje se stejně. Řešením je fond nákladů, pak platí
     * {@see J6FundingResolver::prepare()} jako u každého financování.
     *
     * @param list<array<string,mixed>> $costs náklady, které čerpání po odečtení storen krátí, v podobě před krácením
     * @return list<array{source_id:string,account_code:string,amount_cents:int}> řádky k upozornění
     */
    public function besideCapital(array $costs): array
    {
        if ($costs === []) return [];
        $known = $this->origins?->of(array_map(static fn (array $cost): int => self::line($cost['id']), $costs)) ?? [];
        $activities = $documents = [];
        foreach ($costs as $cost) {
            $activity = (string) $cost['activity_kind_id'];
            $strict = ($cost['classification']['regime'] ?? null) === 'pending' || ($cost['deductible_cents'] !== 0 && $cost['deductible_cents'] !== $cost['amount_cents']);
            $activities[$activity] = ($activities[$activity] ?? false) || $strict;
            $document = $known[self::line($cost['id'])]['document'] ?? null;
            if ($document !== null) $documents[$document][$activity] = ($documents[$document][$activity] ?? false) || $strict;
        }
        $rows = [];
        foreach ($this->store->stream("SELECT s.source_id,s.activity_kind_id,s.amount_cents,COALESCE(JSON_VALUE(s.row_json,'$.account_code'),'') AS account_code
                FROM {sources} s WHERE s.current_row=1 AND s.kind='expense' AND s.amount_cents<0", [], 'source_id') as $row) {
            $rows[self::line($row['source_id'])] = $row;
        }
        $origins = $rows === [] ? [] : $this->origins?->of(array_keys($rows)) ?? [];
        $paidBy = $moved = [];
        foreach ($rows as $line => $row) {
            $origin = $origins[$line] ?? null;
            if ($origin === null || !$origin['linked']) continue;
            $paidBy[$line] = $origin['offset'] || $origin['earlier'] ? [] : $documents[$origin['document']] ?? [];
            if ($paidBy[$line] !== [] && !isset($paidBy[$line][(string) $row['activity_kind_id']])) $moved[] = $line;
        }
        $costsOf = $moved === [] ? [] : $this->origins?->costs($moved) ?? [];
        $out = [];
        foreach ($rows as $line => $row) {
            $activity = (string) $row['activity_kind_id'];
            $strict = $activities[$activity] ?? null;
            if (isset($paidBy[$line])) {
                $paid = $paidBy[$line];
                $strict = $paid[$activity] ?? null;
                if ($strict === null && $paid !== [] && !$this->hasCost($costsOf[$line] ?? [], $activity)) {
                    $strict = in_array(true, $paid, true);
                    if ($strict) throw NonprofitTaxAssessmentException::capitalCorrectionInOtherActivity((string) $row['source_id']);
                }
            }
            if ($strict === null) continue;
            if ($strict) throw NonprofitTaxAssessmentException::correctionBesideCapital((string) $row['source_id']);
            $out[] = ['source_id' => (string) $row['source_id'], 'account_code' => (string) $row['account_code'], 'amount_cents' => (int) $row['amount_cents']];
        }

        return $out;
    }

    /** @param list<int> $lines náklady dokladu */
    private function hasCost(array $lines, string $activity): bool
    {
        foreach (J6InBatch::chunks(array_map(static fn (int $line): string => 'line:' . $line, $lines)) as $ids) {
            if ($this->store->scalar('SELECT 1 FROM {sources} WHERE current_row=1 AND activity_kind_id=? AND source_id IN (' . J6InBatch::marks($ids) . ') LIMIT 1', [$activity, ...$ids]) !== false) return true;
        }

        return false;
    }

    /**
     * Fond s opravou, na jehož náklad čerpá zdroj, který ho krátí: uznatelná část, která z hrazeného dokladu po čerpání a opravách zbývá, nesmí
     * převýšit jeho nezaplacenou částku, jinak by zůstalo uznatelné i to, co zaplatil zdroj osvobozený nebo mimo předmět daně. Platí pro každý
     * hrazený doklad zvlášť. Cizí nehrazené náklady ve fondu a jejich opravy se nepočítají. Oprava s vazbou se počítá u svého dokladu. U opravy bez
     * vazby program neví, jaká její část ke kterému dokladu patří, doklad proto musí vyhovět při každém rozdělení ({@see excess()}).
     *
     * Čerpání nad čistou částku hrazených dokladů základ jen zvyšuje, proto se na ně upozorní. V ročním testu by ale mohlo změnit výsledek
     * celé činnosti, tam se odmítne. Volá se po {@see J6FundingResolver::assertResolvedOverlap()}.
     *
     * @return array<string,list<array{source_id:string,account_code:string,amount_cents:int}>> kód upozornění => řádky
     */
    public function assertCorrectedCosts(): array
    {
        $restricts = NonprofitTaxRules::costRestrictingRegimesSql();
        $pools = $funded = $lines = [];
        foreach ($this->store->stream("SELECT m.anchor,s.source_id,s.amount_cents,s.deductible_cents,s.regime='pending' AS tested,COALESCE(JSON_VALUE(s.row_json,'$.account_code'),'') AS account_code,
                    COALESCE(CAST(JSON_VALUE(s.row_json,'$.fund_exempt_cents') AS SIGNED),0)+COALESCE(k.funded_cents,0) AS capital_cents,
                    COALESCE(e.amount_cents,0) AS funded_cents,COALESCE(e.overlap_cents,0) AS overlap_cents
                FROM {resolved_pool_members} m JOIN {sources} s ON s.source_id=m.member_id AND s.current_row=1
                LEFT JOIN {resolved_capital} k ON k.cost_id=s.source_id
                LEFT JOIN (SELECT l.cost_id,SUM(l.amount_cents) AS amount_cents,SUM(l.overlap_cents) AS overlap_cents FROM {funding_link_eval} l
                    JOIN {sources} src ON src.source_id=l.source_anchor WHERE src.regime IN ($restricts) GROUP BY l.cost_id) e ON e.cost_id=s.source_id
                WHERE m.pool_kind='expense' AND m.anchor IN (SELECT x.anchor FROM {resolved_pool_members} x JOIN {sources} n ON n.source_id=x.member_id
                    WHERE x.pool_kind='expense' AND n.amount_cents<0)", [], 'anchor,source_id') as $row) {
            $line = self::line($row['source_id']);
            $amount = (int) $row['amount_cents'];
            $paid = (int) $row['capital_cents'];
            $deductible = (int) $row['deductible_cents'];
            if ($amount > 0) $deductible = min($deductible, $amount - $paid);
            $paid += (int) $row['funded_cents'];
            $pools[$row['anchor']][$line] = ['source_id' => (string) $row['source_id'], 'account_code' => (string) $row['account_code'], 'correction' => $amount < 0,
                'tested' => (bool) $row['tested'], 'funded' => $paid > 0, 'left' => $amount - $paid, 'deductible' => $deductible - (int) $row['overlap_cents']];
            if ($paid > 0) $funded[$row['anchor']] = true;
        }
        $pools = array_intersect_key($pools, $funded);
        foreach ($pools as $rows) array_push($lines, ...array_keys($rows));
        $origins = $lines === [] ? [] : $this->origins?->of($lines) ?? [];
        $out = [];
        foreach ($pools as $rows) foreach ($this->assertPool($rows, $origins) as $code => $row) $out[$code] = [...$out[$code] ?? [], ...$row];

        return $out;
    }

    /**
     * @param array<int,array{source_id:string,account_code:string,correction:bool,tested:bool,funded:bool,left:int,deductible:int}> $rows členové fondu po čerpání
     * @param array<int,array{document:?string,linked:bool,earlier:bool,offset:bool}> $origins
     * @return array<string,list<array{source_id:string,account_code:string,amount_cents:int}>>
     */
    private function assertPool(array $rows, array $origins): array
    {
        $documents = $known = $loose = [];
        foreach ($rows as $line => $row) {
            $document = $origins[$line]['document'] ?? $row['source_id'];
            if (!$row['correction']) $documents[$document][] = $row;
            elseif ($origins[$line]['linked'] ?? false) $known[$document][] = $row;
            else $loose[] = $row;
        }
        // Jediný doklad ve fondu: oprava podle doložení fondu patří k němu celá.
        if (count($documents) === 1) {
            $document = array_key_first($documents);
            $known[$document] = [...$known[$document] ?? [], ...$loose];
            $loose = [];
        }
        $out = [];
        $total = ['left' => 0, 'deductible' => 0];
        $tested = false;
        $first = null;
        foreach ($documents as $document => $costs) {
            $paid = array_values(array_filter($costs, static fn (array $row): bool => $row['funded']));
            if ($paid === []) continue;
            $first ??= $paid[0];
            $own = $known[$document] ?? [];
            $all = self::sum([...$costs, ...$own]);
            $excess = self::excess($all, $loose);
            // Haléř je zaokrouhlení: uznatelné části dokladů a společné opravy se zaokrouhlují každá zvlášť.
            if ($excess > ($loose === [] ? 0 : 1)) throw NonprofitTaxAssessmentException::correctedCostExceeded($paid[0]['source_id'], $excess);
            $excess = count($paid) === count($costs) ? 0 : self::excess(self::sum([...$paid, ...$own]), $loose);
            if ($excess > 0) $out[self::MIXED_ROWS][] = self::notice($paid[0], $excess);
            $total = ['left' => $total['left'] + $all['left'], 'deductible' => $total['deductible'] + $all['deductible']];
            $tested = $tested || array_any([...$costs, ...$own, ...$loose], static fn (array $row): bool => $row['tested']);
        }
        if ($first === null) return $out;
        $correction = self::sum($loose);
        $over = -min($total['left'] + $correction['left'], $total['deductible'] + $correction['deductible']);
        if ($over <= 0) return $out;
        if ($tested) throw NonprofitTaxAssessmentException::correctedCostOverdrawn($first['source_id'], $over);
        $out[self::OVERDRAWN][] = self::notice($first, $over);

        return $out;
    }

    /**
     * O kolik může uznatelný zbytek dokladu převýšit jeho nezaplacenou částku (nejméně nulu), patří-li k němu z každé opravy bez vazby libovolný
     * podíl. S podílem oprav klesá uznatelný zbytek a nejvýš stejně rychle roste jeho rozdíl proti nezaplacené částce. Největší překročení je tam,
     * kde se obě hodnoty potkají; nejdřív se proto přidávají opravy s největší neuznatelnou částí na korunu uznatelné.
     *
     * @param array{left:int,deductible:int} $document
     * @param list<array{left:int,deductible:int}> $loose
     */
    private static function excess(array $document, array $loose): int
    {
        $rest = $document['deductible'];
        $over = $rest - $document['left'];
        $parts = array_map(static fn (array $row): array => [-$row['deductible'], $row['deductible'] - $row['left']], $loose);
        usort($parts, static fn (array $a, array $b): int => bccomp(bcmul((string) $b[1], (string) $a[0], 0), bcmul((string) $a[1], (string) $b[0], 0), 0));
        foreach ($parts as [$deductible, $other]) {
            if ($over >= $rest || $other <= 0) break;
            if ($over + $other <= $rest - $deductible) {
                $rest -= $deductible;
                $over += $other;
                continue;
            }

            return max(0, (int) bcdiv(bcadd(bcmul((string) $rest, (string) $other, 0), bcmul((string) $over, (string) $deductible, 0), 0), (string) ($deductible + $other), 0));
        }

        return max(0, min($rest, $over));
    }

    /** @param list<array{left:int,deductible:int}> $rows @return array{left:int,deductible:int} */
    private static function sum(array $rows): array
    {
        return ['left' => array_sum(array_column($rows, 'left')), 'deductible' => array_sum(array_column($rows, 'deductible'))];
    }

    /** @return array{source_id:string,account_code:string,amount_cents:int} */
    private static function notice(array $row, int $cents): array
    {
        return ['source_id' => $row['source_id'], 'account_code' => $row['account_code'], 'amount_cents' => $cents];
    }

    private static function line(string $sourceId): int
    {
        return (int) substr($sourceId, strlen('line:'));
    }
}
