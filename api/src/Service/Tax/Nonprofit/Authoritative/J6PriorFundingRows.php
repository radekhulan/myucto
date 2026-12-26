<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PDO;

/**
 * Zdroje financování z dřívějších let pro fondy a vazby uložené k období (#402 bod 8): řádek výsledku posledního potvrzeného
 * posouzení roku a dřívější čerpání zdroje. Ověření podkladů roku ({@see J6RevisionCurrency::proven()}) čte celý jeho deník,
 * proto běží jen v náhledu; zápis porovná poslední posouzení ({@see heads()}) s těmi, která náhled ověřil.
 */
final readonly class J6PriorFundingRows
{
    public function __construct(
        private Connection $db,
        private NonprofitTaxPagedAssessmentRepository $assessments,
        private J6HistoricProviderFactory $historic,
        private J6RevisionCurrency $currency,
    ) {}

    /**
     * Období řádků deníku; smazaný řádek v mapě chybí.
     *
     * @param list<string> $sourceIds
     * @return array<string,int>
     */
    public function periods(int $supplierId, array $sourceIds): array
    {
        $lines = [];
        foreach ($sourceIds as $id) if (preg_match('/^line:([1-9][0-9]{0,17})$/D', $id, $match) === 1) $lines[] = (int) $match[1];
        $out = [];
        // Pevné pořadí od zadaných řádků: optimalizátor by u malého počtu období četl deník celé firmy.
        foreach (J6InBatch::fetchAll($this->db->pdo(), 'SELECT l.id,p.id AS period_id FROM journal_entry_lines l
            STRAIGHT_JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            STRAIGHT_JOIN accounting_periods p ON p.supplier_id=e.supplier_id AND e.entry_date BETWEEN p.starts_on AND p.ends_on
            WHERE l.supplier_id=? AND l.id IN ({in})', [$supplierId], $lines) as $row) $out['line:' . $row['id']] = (int) $row['period_id'];
        return $out;
    }

    /**
     * Poslední posouzení období, která skončila před začátkem $periodId. Zápis je čte zamykacím čtením pod zámkem období.
     *
     * @return array<int,array<string,mixed>> období => posouzení, i odvolané
     */
    public function heads(int $supplierId, int $periodId, bool $lock): array
    {
        $startsOn = $this->assessments->periodBounds($supplierId, $periodId, $lock)['starts_on'];
        $out = [];
        $after = 0;
        do {
            $rows = $this->assessments->effectiveBeforePage($supplierId, $periodId, $startsOn, $after, 100, $lock);
            foreach ($rows as $assessment) $out[$after = $assessment['period_id']] = $assessment;
        } while (count($rows) === 100);
        return $out;
    }

    /** Otisk posledních posouzení dřívějších let. @param array<int,array<string,mixed>> $heads */
    public static function digest(array $heads): string
    {
        return NonprofitTaxRules::hash(['domain' => 'J6PERIOD.prior', 'heads' => array_map(static fn (array $row): array => [$row['period_id'], $row['id']], array_values($heads))]);
    }

    /**
     * Období ze zadaných, jejichž posouzení dnes zdrojem financování být nesmí. Čte podklady těch let.
     *
     * @param array<int,array<string,mixed>> $heads
     * @param list<int> $periods
     * @return list<int>
     */
    public function unproven(array $heads, array $periods, bool $verifyLedger): array
    {
        $memo = [];
        $out = [];
        foreach (array_unique($periods) as $period) {
            $head = $heads[$period] ?? null;
            if ($head === null || !self::usable($head)) continue;
            if ($head['storage_version'] !== 'paged_v2' || $head['graph_receipt'] === null
                || ($verifyLedger && !$this->currency->proven($head, false, $memo))) $out[] = $period;
        }
        return $out;
    }

    /**
     * Řádky výsledku, které smějí být zdrojem financování; řádek, který potvrzené posouzení nenese, v mapě chybí.
     *
     * @param array<int,array<string,mixed>> $heads
     * @param array<string,int> $wanted řádek => období
     * @return array<string,array{row:array<string,mixed>, fact_hash:string}>
     */
    public function rows(array $heads, array $wanted): array
    {
        $out = [];
        foreach (self::byPeriod($wanted) as $period => $ids) {
            if (!isset($heads[$period]) || !self::usable($heads[$period])) continue;
            foreach ($this->resultRows($heads[$period], 'result') as $row) {
                $id = (string) ($row['id'] ?? '');
                if (!isset($ids[$id])) continue;
                unset($ids[$id]);
                if (($row['kind'] ?? null) === 'revenue' && in_array($row['decision']['title'] ?? null, NonprofitTaxRules::FUNDING_SOURCE_TITLES, true)) {
                    $out[$id] = ['row' => $row, 'fact_hash' => NonprofitTaxRules::hash(['domain' => 'J6PERIOD.priorRow',
                        'fact' => J6SourceFactProjection::of($row), 'decision' => $row['decision'], 'regime' => $row['classification']['regime'] ?? null])];
                }
                if ($ids === []) break;
            }
        }
        return $out;
    }

    /**
     * Dřívější čerpání zdrojů, jejichž člen je mezi zadanými: člen => otisky čerpání po letech.
     *
     * @param array<int,array<string,mixed>> $heads
     * @param list<string> $members
     * @return array<string,list<list<string>>>
     */
    public function drawdowns(array $heads, array $members): array
    {
        $wanted = array_fill_keys($members, true);
        $out = [];
        if ($wanted === []) return $out;
        foreach ($heads as $period => $head) {
            if (!self::usable($head)) continue;
            foreach ($this->resultRows($head, 'usage') as $row) {
                if (!isset($wanted[$row['member_id']])) continue;
                $out[$row['member_id']][] = ['drawdown', (string) $period, $row['anchor'], $row['member_id'], (string) $row['drawdown_cents']];
            }
        }
        return $out;
    }

    private static function usable(array $head): bool
    {
        return $head['status'] === 'confirmed';
    }

    /** @return iterable<array<string,mixed>> */
    private function resultRows(array $assessment, string $kind): iterable
    {
        return $this->historic->create($this->assessments->binding($assessment), J6ReadMode::HISTORIC)->calculation->rows($kind);
    }

    /** @param array<string,int> $wanted @return array<int,array<string,true>> */
    private static function byPeriod(array $wanted): array
    {
        $out = [];
        foreach ($wanted as $id => $period) $out[$period][$id] = true;
        return $out;
    }
}
