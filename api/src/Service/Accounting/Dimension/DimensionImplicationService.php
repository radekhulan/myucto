<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionRepository;
use PDO;

/**
 * Implikace hodnot dimenzí (Firma → Dimenze): hodnota vlastní dimenze, typicky Středisko,
 * určuje hodnotu systémové Činnosti rámce vyhlášky 504.
 *
 * Činnost je u 504 povinná na každém řádku tříd 5 a 6 ze všech zdrojů
 * ({@see SystemDimensionSourcePolicy}), i u mezd a automatických zápisů, které výchozí
 * hodnoty pravidel podle účtu nedostávají. Implikace ji doplní řádku, který ji nemá:
 *   • jediná hodnota s implikací → Činnost s původem `derived` a odkazem `implication:<hodnota>`,
 *   • rozpad typu (50 : 50 na dvě střediska) → rozpad Činnosti ve stejném poměru; podíly
 *     hodnot se stejnou činností se sečtou (původ `derived`, odkaz `implication:type:<typ>`),
 *   • řádek bez firemní hodnoty, jen s textovým střediskem (mzdy), se dohledá přes
 *     hodnotu typu Středisko navázanou na číselník středisek.
 * Rozpad, ve kterém některá hodnota implikaci nemá, se nepoužije (činnost by pokryla jen
 * část řádku). Dají-li dva typy řádku různou činnost, nedoplní se nic a zaúčtování
 * zastaví povinná dimenze: rozpor rozhodne účetní, ne pořadí typů.
 *
 * Uplatňuje ji {@see DimensionStamper} při razítkování všech zdrojů včetně mezd
 * (řádky mezd jdou do deníku přes {@see \MyInvoice\Service\Accounting\PostingService::postDocument()}),
 * ruční úprava dimenzí zápisu ({@see DimensionService}) a hromadné doplnění členění
 * zaúčtovaných řádků ({@see \MyInvoice\Service\Tax\Nonprofit\NonprofitSourceClassificationService}).
 */
final class DimensionImplicationService
{
    /** Účty, na kterých je Činnost povinná ({@see SystemDimensionSourcePolicy::activityRule()}). */
    public const ACTIVITY_MASK = '5,6';

    /** Systémové typy, které lze implikací odvodit. */
    public const TARGET_SYSTEM_KEYS = ['activity'];

    private const UNITS = 10_000_000_000;

    public function __construct(private readonly Connection $db) {}

    /**
     * Implikace firmy připravené pro {@see derive()}. Zdrojová hodnota, kterou firma už nevidí
     * (opustila skupinu), a neaktivní cílová hodnota se neuplatní.
     *
     * @return array{type_id:?int, by_value:array<int,int>, by_cost_center:array<string,int>}
     */
    public function map(int $supplierId): array
    {
        $empty = ['type_id' => null, 'by_value' => [], 'by_cost_center' => []];
        $stmt = $this->db->pdo()->prepare("SELECT id FROM dimension_types WHERE supplier_id = ? AND system_key = 'activity' AND is_active = 1");
        $stmt->execute([$supplierId]);
        $typeId = (int) $stmt->fetchColumn();
        if ($typeId === 0) {
            return $empty;
        }
        $group = (new DimensionRepository($this->db))->groupIdOf($supplierId) ?? 0;
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.source_value_id, i.target_value_id, st.kind AS source_kind, cc.code AS cost_center_code
               FROM dimension_value_implications i
               JOIN dimension_values tv ON tv.id = i.target_value_id AND tv.type_id = i.target_type_id AND tv.supplier_id = i.supplier_id AND tv.is_active = 1
               JOIN dimension_values sv ON sv.id = i.source_value_id AND (sv.supplier_id = i.supplier_id OR sv.supplier_group_id = ?)
               JOIN dimension_types st ON st.id = sv.type_id
               LEFT JOIN cost_centers cc ON cc.id = sv.cost_center_id AND cc.supplier_id = i.supplier_id
              WHERE i.supplier_id = ? AND i.target_type_id = ?
              ORDER BY i.source_value_id"
        );
        $stmt->execute([$group, $supplierId, $typeId]);
        $map = ['type_id' => $typeId, 'by_value' => [], 'by_cost_center' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map['by_value'][(int) $row['source_value_id']] = (int) $row['target_value_id'];
            if ($row['source_kind'] === 'cost_center' && $row['cost_center_code'] !== null) {
                $map['by_cost_center'][(string) $row['cost_center_code']] ??= (int) $row['source_value_id'];
            }
        }
        return $map;
    }

    /** @return list<array{id:int, source_value_id:int, target_type_id:int, target_value_id:int, updated_at:string}> */
    public function list(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, source_value_id, target_type_id, target_value_id, updated_at FROM dimension_value_implications WHERE supplier_id = ? ORDER BY source_value_id, target_type_id'
        );
        $stmt->execute([$supplierId]);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'source_value_id' => (int) $r['source_value_id'],
            'target_type_id' => (int) $r['target_type_id'],
            'target_value_id' => (int) $r['target_value_id'],
            'updated_at' => (string) $r['updated_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Nastaví (nebo s `null` zruší) Činnost odvozenou z hodnoty vlastní dimenze.
     *
     * @return array{before:?int, after:?int, target_type_id:int} hodnota Činnosti před a po změně
     */
    public function set(int $supplierId, int $sourceValueId, ?int $targetValueId, ?int $actor = null): array
    {
        $repo = new DimensionRepository($this->db);
        $source = $repo->valuesByIds($supplierId, [$sourceValueId])[$sourceValueId] ?? null;
        if ($source === null) {
            throw new DimensionException('not_found', 'Hodnota dimenze nenalezena.', 404);
        }
        $types = array_column($repo->listTypes($supplierId), null, 'id');
        if (!empty($types[$source['type_id']]['system_key'] ?? null)) {
            throw new DimensionException('implication_source_system', 'Činnost lze odvodit jen z hodnoty vlastní dimenze, ne ze systémové.', 422);
        }
        $stmt = $this->db->pdo()->prepare("SELECT id FROM dimension_types WHERE supplier_id = ? AND system_key = 'activity'");
        $stmt->execute([$supplierId]);
        $targetTypeId = (int) $stmt->fetchColumn();
        if ($targetTypeId === 0) {
            throw new DimensionException('implication_target_missing', 'Firma nemá systémovou dimenzi Činnost. Založte systémové dimenze tlačítkem ve Firma → Dimenze (jen účetnictví podle vyhlášky 504).', 409);
        }
        if ($targetValueId !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT semantic_key, is_active FROM dimension_values WHERE id = ? AND type_id = ? AND supplier_id = ?');
            $stmt->execute([$targetValueId, $targetTypeId, $supplierId]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($target === false || !in_array($target['semantic_key'], ['main', 'economic'], true) || (int) $target['is_active'] !== 1) {
                throw new DimensionException('invalid_dimension', 'Odvozená činnost musí být hlavní nebo hospodářská činnost firmy.', 422);
            }
        }
        return (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $sourceValueId, $targetTypeId, $targetValueId, $actor): array {
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare('SELECT id, target_value_id FROM dimension_value_implications WHERE supplier_id = ? AND source_value_id = ? AND target_type_id = ? FOR UPDATE');
            $stmt->execute([$supplierId, $sourceValueId, $targetTypeId]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $before = $current === null ? null : (int) $current['target_value_id'];
            if ($targetValueId === null) {
                if ($current !== null) {
                    $pdo->prepare('DELETE FROM dimension_value_implications WHERE supplier_id = ? AND id = ?')->execute([$supplierId, (int) $current['id']]);
                }
            } elseif ($current === null) {
                $pdo->prepare('INSERT INTO dimension_value_implications (supplier_id, source_value_id, target_type_id, target_value_id, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$supplierId, $sourceValueId, $targetTypeId, $targetValueId, $actor, $actor]);
            } elseif ($before !== $targetValueId) {
                $pdo->prepare('UPDATE dimension_value_implications SET target_value_id = ?, updated_by = ? WHERE supplier_id = ? AND id = ?')
                    ->execute([$targetValueId, $actor, $supplierId, (int) $current['id']]);
            }
            return ['before' => $before, 'after' => $targetValueId, 'target_type_id' => $targetTypeId];
        });
    }

    /**
     * Doplní Činnost řádkům zápisu (s `account_id`), které ji nemají. Bez implikací beze změny.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public function apply(int $supplierId, array $lines, ?array $map = null): array
    {
        $map ??= $this->map($supplierId);
        if ($map['type_id'] === null || $map['by_value'] === [] || $lines === []) {
            return $lines;
        }
        return self::applyWithCodes($lines, $map, $this->accountCodes($supplierId, $lines));
    }

    /**
     * Odvozená Činnost zaúčtovaných řádků (hromadné doplnění členění). Čte dimenze, rozpady,
     * textové středisko a účet řádků po dávkách, jen řádky firmy.
     *
     * @param list<int> $lineIds
     * @return array<int,array{dimensions?:array<int,int>, dimension_splits?:array<int,array<int,float>>, dimension_origins?:array<int,array{origin:string,ref:?string}>, dimension_split_origins?:array<int,array<int,array{origin:string,ref:?string}>>}>
     */
    public function deriveForLines(int $supplierId, array $lineIds, ?array $map = null): array
    {
        $map ??= $this->map($supplierId);
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        if ($map['type_id'] === null || $map['by_value'] === [] || $lineIds === []) {
            return [];
        }
        $assignments = new DimensionAssignmentRepository($this->db);
        $out = [];
        foreach (array_chunk($lineIds, 1000) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare("SELECT l.id, l.cost_center, a.account_code FROM journal_entry_lines l
                JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
                WHERE l.supplier_id = ? AND l.id IN ({$marks})");
            $stmt->execute([$supplierId, ...$chunk]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $dims = $assignments->lineDimensions($supplierId, $chunk);
            $splits = $assignments->lineSplits($supplierId, $chunk);
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if (!self::activityAccount((string) $row['account_code'])) {
                    continue;
                }
                $derived = self::derive(['dimensions' => $dims[$id] ?? [], 'dimension_splits' => $splits[$id] ?? [], 'cost_center' => $row['cost_center']], $map);
                if ($derived !== null) {
                    $out[$id] = $derived;
                }
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param array{type_id:?int, by_value:array<int,int>, by_cost_center:array<string,int>} $map
     * @param array<int,string> $accountCodes id účtu => kód
     * @return list<array<string,mixed>>
     */
    public static function applyWithCodes(array $lines, array $map, array $accountCodes): array
    {
        foreach ($lines as $i => $line) {
            if (!self::activityAccount((string) ($accountCodes[(int) ($line['account_id'] ?? 0)] ?? ''))) {
                continue;
            }
            $derived = self::derive($line, $map);
            if ($derived === null) {
                continue;
            }
            foreach ($derived as $field => $byType) {
                foreach ($byType as $typeId => $value) {
                    $lines[$i][$field][$typeId] = $value;
                }
            }
            if (isset($lines[$i]['dimensions'])) {
                ksort($lines[$i]['dimensions']);
            }
            if (isset($lines[$i]['dimension_splits'])) {
                ksort($lines[$i]['dimension_splits']);
            }
        }
        return array_values($lines);
    }

    /**
     * Odvozená Činnost jednoho řádku, nebo `null` (řádek ji má, implikace chybí, je neúplná nebo rozporná).
     *
     * @param array<string,mixed> $line `dimensions`, `dimension_splits`, volitelně `cost_center`
     * @param array{type_id:?int, by_value:array<int,int>, by_cost_center:array<string,int>} $map
     * @return array{dimensions?:array<int,int>, dimension_splits?:array<int,array<int,float>>, dimension_origins?:array<int,array{origin:string,ref:?string}>, dimension_split_origins?:array<int,array<int,array{origin:string,ref:?string}>>}|null
     */
    public static function derive(array $line, array $map): ?array
    {
        $activity = $map['type_id'];
        if ($activity === null || $map['by_value'] === [] || DimensionRuleEngine::hasType($line, $activity)) {
            return null;
        }
        /** @var list<array{units:array<int,int>, ref:string}> $candidates */
        $candidates = [];
        $hasCostCenterValue = false;
        foreach ((array) ($line['dimensions'] ?? []) as $typeId => $valueId) {
            $valueId = (int) $valueId;
            if ((int) $typeId === $activity || $valueId <= 0) {
                continue;
            }
            if (in_array($valueId, $map['by_cost_center'], true)) {
                $hasCostCenterValue = true;
            }
            if (isset($map['by_value'][$valueId])) {
                $candidates[] = ['units' => [$map['by_value'][$valueId] => self::UNITS], 'ref' => 'implication:' . $valueId];
            }
        }
        foreach ((array) ($line['dimension_splits'] ?? []) as $typeId => $shares) {
            if ((int) $typeId === $activity || !is_array($shares) || $shares === []) {
                continue;
            }
            $units = [];
            $complete = true;
            foreach ($shares as $valueId => $share) {
                $target = $map['by_value'][(int) $valueId] ?? null;
                if ($target === null) {
                    $complete = false;
                    break;
                }
                $units[$target] = ($units[$target] ?? 0) + (int) round((float) $share * self::UNITS);
            }
            if ($complete && ($units = self::normalizeUnits($units)) !== null) {
                $candidates[] = ['units' => $units, 'ref' => 'implication:type:' . (int) $typeId];
            }
        }
        $costCenter = trim((string) ($line['cost_center'] ?? ''));
        if ($candidates === [] && !$hasCostCenterValue && $costCenter !== '' && isset($map['by_cost_center'][$costCenter])) {
            $source = $map['by_cost_center'][$costCenter];
            $candidates[] = ['units' => [$map['by_value'][$source] => self::UNITS], 'ref' => 'implication:' . $source];
        }
        if ($candidates === []) {
            return null;
        }
        $units = $candidates[0]['units'];
        ksort($units);
        foreach ($candidates as $candidate) {
            $other = $candidate['units'];
            ksort($other);
            if ($other !== $units) {
                return null;
            }
        }
        $origin = ['origin' => 'derived', 'ref' => $candidates[0]['ref']];
        if (count($units) === 1) {
            return ['dimensions' => [$activity => (int) array_key_first($units)], 'dimension_origins' => [$activity => $origin]];
        }
        $shares = [];
        $origins = [];
        foreach ($units as $valueId => $part) {
            $shares[(int) $valueId] = round($part / self::UNITS, 10);
            $origins[(int) $valueId] = $origin;
        }
        return ['dimension_splits' => [$activity => $shares], 'dimension_split_origins' => [$activity => $origins]];
    }

    public static function activityAccount(string $accountCode): bool
    {
        return DimensionAccountMask::parse(self::ACTIVITY_MASK)->matches($accountCode);
    }

    /**
     * Podíly v desetimiliardtinách: součet musí dát celek (tolerance miliontiny jako u rozpadu,
     * {@see DimensionService::normalizeSplits()}), zbytek po zaokrouhlení dostane největší podíl.
     *
     * @param array<int,int> $units
     * @return array<int,int>|null
     */
    private static function normalizeUnits(array $units): ?array
    {
        $units = array_filter($units, static fn (int $part): bool => $part > 0);
        $total = array_sum($units);
        if ($units === [] || abs($total - self::UNITS) > self::UNITS / 1_000_000) {
            return null;
        }
        if ($total !== self::UNITS) {
            $biggest = array_keys($units, max($units), true)[0];
            $units[$biggest] += self::UNITS - $total;
        }
        return $units;
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @return array<int,string> id účtu => kód
     */
    private function accountCodes(int $supplierId, array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) ($l['account_id'] ?? 0), $lines))));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, account_code FROM chart_of_accounts WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = (string) $r['account_code'];
        }
        return $out;
    }
}
