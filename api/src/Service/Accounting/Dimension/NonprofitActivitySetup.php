<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\LedgerReportRepository;
use MyInvoice\Repository\Statement504DataRepository;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Tax\Nonprofit\NonprofitSourceClassificationService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;

/**
 * Nastavení Činnosti spolku podle vyhlášky 504 jedné firmy (CLI `api/bin/setup-nonprofit-activity.php`):
 *   1. založí chybějící systémové dimenze ({@see SystemDimensionCatalog::ensureForFramework()}),
 *   2. hodnotám zvolené dimenze (výchozí Středisko) nastaví odvozenou Činnost podle kódu
 *      nebo předpony kódu ({@see DimensionImplicationService}),
 *   3. zaúčtovaným řádkům tříd 5 a 6 bez Činnosti ji doplní hromadným doplněním členění
 *      v režimu `derive` ({@see NonprofitSourceClassificationService}) se stejnou auditní stopou
 *      jako v aplikaci (dávka s odůvodněním, původ `derived`, odkaz `j6_bulk:<dávka>:implication:…`),
 *   4. ověří, že výkaz zisku a ztráty 504 Činnost na řádcích najde.
 *
 * Výchozí běh nic nezapíše: provede vše v transakci a vrátí ji zpět, takže náhled ukazuje
 * přesně to, co by se stalo. S `apply` se kroky 1 až 3 potvrdí v jedné transakci. Opakovaný
 * běh nic nezmění (dimenze existují, implikace jsou stejné, řádky Činnost mají).
 */
final class NonprofitActivitySetup
{
    public const ACTIVITIES = ['main', 'economic'];

    public function __construct(
        private readonly Connection $db,
        private readonly DimensionImplicationService $implications,
        private readonly NonprofitSourceClassificationService $classification,
        private readonly ActivityLogger $logger,
    ) {}

    /**
     * @param array<string,string> $map kód hodnoty => main|economic
     * @param array<string,string> $prefixes předpona kódu => main|economic (vyhrává nejdelší předpona)
     * @return array<string,mixed> zpráva o běhu
     */
    public function run(int $supplierId, array $map, array $prefixes, ?string $typeCode, ?string $from, bool $apply, ?int $actor = null, ?string $fallback = null): array
    {
        foreach ([...array_values($map), ...array_values($prefixes), ...($fallback === null ? [] : [$fallback])] as $activity) {
            if (!in_array($activity, self::ACTIVITIES, true)) {
                throw new \InvalidArgumentException('Činnost musí být main nebo economic, ne „' . $activity . '".');
            }
        }
        if ($from !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)) {
            throw new \InvalidArgumentException('--from musí být datum YYYY-MM-DD.');
        }
        $name = $this->supplierName($supplierId);
        $report = ['supplier_id' => $supplierId, 'supplier' => $name, 'apply' => $apply, 'from' => $from];
        // Jedna transakce (uvnitř cizí savepoint); náhled ji na konci vrátí zpět výjimkou,
        // kterou zachytí jen tento běh.
        $rollback = new \RuntimeException('nonprofit_activity_setup_dry_run');
        $preview = [];
        try {
            $report = (new DimensionPeriodGuard($this->db))->transaction(function () use ($report, $supplierId, $map, $prefixes, $typeCode, $from, $apply, $actor, $fallback, $rollback, &$preview): array {
                $report['system'] = $this->ensureSystem($supplierId, $actor);
                $report['type'] = $type = $this->sourceType($supplierId, $typeCode);
                $report['implications'] = $this->implications($supplierId, $type['id'], $map, $prefixes, $fallback, $actor);
                $report['periods'] = $this->classify($supplierId, $from, $apply, $actor);
                $this->logger->log('dimension.nonprofit_activity_setup', $actor, 'dimension', null, [
                    'via' => 'cli',
                    'type_id' => $type['id'],
                    'created_system' => $report['system']['created'],
                    'implications' => array_values(array_filter($report['implications'], static fn (array $row): bool => $row['action'] !== 'keep')),
                    'batches' => array_values(array_filter(array_column($report['periods'], 'batch_id'))),
                ], null, 'setup-nonprofit-activity', $supplierId);
                if (!$apply) {
                    $preview = $report;
                    throw $rollback;
                }
                return $report;
            });
        } catch (\RuntimeException $e) {
            if ($e !== $rollback) {
                throw $e;
            }
            $report = $preview;
        }
        $report['check'] = $apply ? $this->check($supplierId, $from) : null;
        return $report;
    }

    /** @return array{created:list<string>, types:array<string,int>} */
    private function ensureSystem(int $supplierId, ?int $actor): array
    {
        $missing = $this->missingSystem($supplierId);
        try {
            $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($supplierId, date('Y-m-d'), $actor);
        } catch (DimensionException $e) {
            throw new \RuntimeException('Systémové dimenze nejde založit: ' . $e->getMessage(), 0, $e);
        }
        if ($catalog === []) {
            throw new \RuntimeException('Firma k dnešnímu dni neúčtuje podle vyhlášky 504, systémové dimenze k ní nepatří.');
        }
        return ['created' => $missing, 'types' => array_map(static fn (array $type): int => $type['id'], $catalog)];
    }

    /** @return list<string> */
    private function missingSystem(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT system_key FROM dimension_types WHERE supplier_id = ? AND system_key IS NOT NULL');
        $stmt->execute([$supplierId]);
        $present = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        return array_values(array_filter(array_keys(SystemDimensionCatalog::DEFINITIONS), static fn (string $key): bool => !isset($present[$key])));
    }

    /** @return array{id:int, code:string, name:string} */
    private function sourceType(int $supplierId, ?string $typeCode): array
    {
        $types = array_filter((new DimensionRepository($this->db))->listTypes($supplierId), static fn (array $type): bool => empty($type['system_key']));
        foreach ($types as $type) {
            if ($typeCode !== null ? $type['code'] === $typeCode : $type['kind'] === 'cost_center') {
                return ['id' => (int) $type['id'], 'code' => (string) $type['code'], 'name' => (string) $type['name']];
            }
        }
        throw new \RuntimeException($typeCode === null
            ? 'Firma nemá dimenzi Středisko. Zvolte typ dimenze přes --type=<kód>.'
            : 'Firma nemá vlastní dimenzi s kódem „' . $typeCode . '".');
    }

    /**
     * @param array<string,string> $map
     * @param array<string,string> $prefixes
     * @return list<array{value_id:int, code:string, activity:?string, before:?string, action:string}>
     */
    private function implications(int $supplierId, int $typeId, array $map, array $prefixes, ?string $fallback, ?int $actor): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT semantic_key, id FROM dimension_values WHERE supplier_id = ? AND is_active = 1 AND semantic_key IN ('main','economic')
            AND type_id = (SELECT id FROM dimension_types WHERE supplier_id = ? AND system_key = 'activity')");
        $stmt->execute([$supplierId, $supplierId]);
        $targets = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $bySemantic = array_flip($targets);
        $current = [];
        foreach ($this->implications->list($supplierId) as $row) {
            $current[$row['source_value_id']] = $bySemantic[$row['target_value_id']] ?? null;
        }
        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $known = [];
        $out = [];
        foreach ((new DimensionRepository($this->db))->listValues($supplierId, $typeId, false) as $value) {
            $code = (string) $value['code'];
            $known[$code] = true;
            $activity = $map[$code] ?? null;
            foreach ($activity === null ? $prefixes : [] as $prefix => $candidate) {
                if (str_starts_with($code, (string) $prefix)) {
                    $activity = $candidate;
                    break;
                }
            }
            $activity ??= $fallback;
            $before = $current[(int) $value['id']] ?? null;
            $action = $activity === null ? 'skip' : ($before === $activity ? 'keep' : ($before === null ? 'set' : 'change'));
            if ($action === 'set' || $action === 'change') {
                $this->implications->set($supplierId, (int) $value['id'], $targets[$activity], $actor);
            }
            $out[] = ['value_id' => (int) $value['id'], 'code' => $code, 'activity' => $activity, 'before' => $before, 'action' => $action];
        }
        $unknown = array_diff(array_keys($map), array_keys($known));
        if ($unknown !== []) {
            throw new \RuntimeException('Dimenze nemá aktivní hodnoty s kódem: ' . implode(', ', $unknown) . '.');
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function classify(int $supplierId, ?string $from, bool $apply, ?int $actor): array
    {
        $map = $this->implications->map($supplierId);
        $stmt = $this->db->pdo()->prepare('SELECT id, starts_on, ends_on, status FROM accounting_periods WHERE supplier_id = ? AND ends_on >= ? ORDER BY starts_on');
        $stmt->execute([$supplierId, $from ?? '0000-01-01']);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $period) {
            $row = ['period_id' => (int) $period['id'], 'starts_on' => $period['starts_on'], 'ends_on' => $period['ends_on'],
                'line_count' => 0, 'derived' => 0, 'changed_lines' => null, 'skipped_lines' => null, 'batch_id' => null, 'note' => null];
            if (AccountingPeriodStatus::isClosed((string) $period['status'])) {
                $out[] = $row + ['status' => 'closed'];
                continue;
            }
            if ($map['by_value'] === []) {
                $out[] = ['note' => 'Žádná hodnota nemá odvozenou činnost.'] + $row + ['status' => 'skipped'];
                continue;
            }
            $body = ['mode' => 'derive', 'values' => [], 'filter' => ['date_from' => $from !== null && $from > $period['starts_on'] ? $from : null]];
            try {
                $preview = $this->classification->preview($supplierId, (int) $period['id'], $body);
            } catch (NonprofitTaxAssessmentException|DimensionException $e) {
                $out[] = ['note' => $e->getMessage()] + $row + ['status' => 'error'];
                continue;
            }
            $row['line_count'] = (int) $preview['line_count'];
            $row['derived'] = (int) ($preview['by_axis']['activity']['derived'] ?? 0);
            if ($preview['blocked'] !== null) {
                $out[] = ['note' => $preview['blocked']['message']] + $row + ['status' => 'blocked'];
                continue;
            }
            if ($row['derived'] === 0) {
                $out[] = $row + ['status' => 'nothing'];
                continue;
            }
            $result = $this->classification->apply($supplierId, (int) $period['id'], $body, $preview['plan_hash'],
                'Odvození Činnosti z implikací (setup-nonprofit-activity)', $actor);
            $row['changed_lines'] = (int) $result['changed_lines'];
            $row['skipped_lines'] = (int) $result['skipped_lines'];
            $row['batch_id'] = $apply ? (int) $result['batch_id'] : null;
            $out[] = $row + ['status' => $apply ? 'applied' : 'preview'];
        }
        return $out;
    }

    /**
     * Kontrola po provedení: řádky tříd 5 a 6 bez Činnosti a výkaz zisku a ztráty 504 po obdobích.
     *
     * @return array{missing_lines:int, periods:list<array{period_id:int, ok:bool, message:?string}>}
     */
    public function check(int $supplierId, ?string $from): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
               JOIN dimension_types t ON t.supplier_id = l.supplier_id AND t.system_key = 'activity'
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND e.entry_date >= ?
                AND (a.account_code LIKE '5%' OR a.account_code LIKE '6%')
                AND NOT EXISTS (SELECT 1 FROM journal_entry_line_dimensions d WHERE d.supplier_id = l.supplier_id AND d.line_id = l.id AND d.dimension_type_id = t.id)
                AND NOT EXISTS (SELECT 1 FROM journal_entry_line_dimension_splits s WHERE s.supplier_id = l.supplier_id AND s.line_id = l.id AND s.dimension_type_id = t.id)"
        );
        $stmt->execute([$supplierId, $from ?? '0000-01-01']);
        $missing = (int) $stmt->fetchColumn();
        $statement = new Statement504DataRepository($this->db, new LedgerReportRepository($this->db));
        $periods = $this->db->pdo()->prepare('SELECT id, starts_on, ends_on FROM accounting_periods WHERE supplier_id = ? AND ends_on >= ? ORDER BY starts_on');
        $periods->execute([$supplierId, $from ?? '0000-01-01']);
        $out = [];
        foreach ($periods->fetchAll(PDO::FETCH_ASSOC) as $period) {
            try {
                $statement->profitLines($supplierId, (string) $period['starts_on'], (string) $period['ends_on']);
                $out[] = ['period_id' => (int) $period['id'], 'ok' => true, 'message' => null];
            } catch (ReportException $e) {
                $out[] = ['period_id' => (int) $period['id'], 'ok' => false, 'message' => $e->getMessage()];
            }
        }
        return ['missing_lines' => $missing, 'periods' => $out];
    }

    private function supplierName(int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT company_name FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            throw new \RuntimeException('Firma #' . $supplierId . ' neexistuje.');
        }
        return (string) $name;
    }
}
