<?php

declare(strict_types=1);

namespace MyInvoice\Service\Renumber;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\NumberSeries\NumberSeriesTemplate;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberSeries;
use MyInvoice\Service\TaxEvidence\TaxEvidenceYearLock;
use PDO;

/**
 * Společný postup přečíslování dokladů jednoho měsíce v agendách, jejichž řady běží
 * po letech (pokladna, ostatní pohledávky a závazky, interní doklady).
 *
 * Dosavadní řady deníku čísluje rok a řada v číselníku může běžet po letech i bez
 * resetu, takže čísla jednoho měsíce nejde rozdat „od jedničky" bez zásahu do jiných
 * měsíců. Přečíslování proto vezme čísla, která automaticky očíslované doklady měsíce
 * v dané řadě už mají, seřadí je vzestupně a rozdá je dokladům podle data dokladu
 * (při shodě podle id). Množina čísel řady se nemění: jiné měsíce, počítadlo řady ani
 * kontrola úplnosti řady se nedotknou a nevznikne díra ani duplicita.
 *
 * Mimo přečíslování zůstávají ručně zadaná a převzatá čísla (neodpovídají šabloně žádné
 * řady) a doklady, které agenda vyřadí sama (`keep_reason`, např. doklad předaný ven).
 * Jejich čísla se nepřesouvají. Měsíc, jehož doklad nebo zápis dokladu v deníku leží
 * v uzavřeném či uzavíraném účetním období, v datu uzamčeném k datu, nebo v roce
 * s dokončenou roční uzávěrkou daňové evidence, se nepřečísluje vůbec.
 *
 * Kopie čísla v deníku (číslo dokladu a popis zápisu, storno i přeúčtování) se přepíší
 * ve stejné transakci jako číslo dokladu; popis jen v celém slově. Text řádků hromadné
 * úhrady přepíše agenda, jejíž číslo ho nese ({@see rewriteSharedCopies()}).
 */
abstract class AgendaRenumberService
{
    public function __construct(
        protected readonly Connection $db,
        private readonly DocumentLockService $locks,
        private readonly ActivityLogger $activity,
    ) {}

    /** Akce auditního záznamu, např. `cash_document.renumbered`. */
    abstract protected function auditAction(): string;

    /** Tabulka dokladů agendy. */
    abstract protected function table(): string;

    /** Sloupec čísla dokladu (unikátní v rámci firmy). */
    abstract protected function numberColumn(): string;

    /** Tabulka má sloupec `row_version` (optimistický zámek editoru). */
    abstract protected function hasRowVersion(): bool;

    /** `source_type` zápisů deníku, které doklad vlastní přes `source_id`; null = jen zápisy uvedené na dokladu. */
    abstract protected function journalSourceType(): ?string;

    /**
     * Ověří a normalizuje rozsah přečíslování (pokladna, strana).
     *
     * @param array<string,mixed> $scope
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     */
    abstract protected function normalizeScope(int $supplierId, array $scope): array;

    /**
     * Řady agendy pro rozsah: klíč řady => regex celého čísla, skupina 1 = čítač.
     *
     * @param array<string,mixed> $scope
     * @return array<string,string>
     */
    abstract protected function seriesPatterns(int $supplierId, array $scope): array;

    /**
     * Doklady měsíce s číslem seřazené podle data dokladu a id. Řádek nese `id`, `number`,
     * `doc_date`, `ref_dates` (další data pro zámek období), `entry_ids` (zápisy deníku
     * uvedené na dokladu), `keep_reason` (důvod, proč číslo zůstává, jinak null)
     * a popisná pole pro {@see describe()}. S `$forUpdate` řádky zamkne.
     *
     * @param array<string,mixed> $scope
     * @return list<array<string,mixed>>
     */
    abstract protected function monthRows(int $supplierId, string $from, string $to, array $scope, bool $forUpdate): array;

    /**
     * Popis dokladu pro náhled.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    abstract protected function describe(array $row): array;

    /** Kopie čísla mimo deník, kterou agenda drží navíc (v transakci přečíslování). */
    protected function rewriteOtherCopies(int $supplierId, int $id, string $old, string $new): void
    {
    }

    /**
     * Kopie čísla, kterou sdílí víc dokladů (text řádků hromadné úhrady). Dostane všechny
     * přesuny naráz, aby prohození čísel dvou dokladů nepřepsalo jedno druhým.
     * Agendy, jejichž číslo se do textu úhrad nepíše (pokladna, interní doklady,
     * ostatní položky, viz {@see PaymentLineTexts}), nic nepřepisují.
     *
     * @param list<array{id:int, old:string, new:string}> $moves
     */
    protected function rewriteSharedCopies(int $supplierId, array $moves): void
    {
    }

    protected function legacySelectionPrefix(string $legacyKey): string
    {
        return str_starts_with($legacyKey, 'doc:') ? 'legacy:' . substr($legacyKey, 4) . ':' : 'unused:';
    }

    protected function legacyKeepNumberShape(): bool { return false; }

    protected function suitableLegacyPattern(string $key, array $row): bool { return true; }

    /**
     * Náhled přečíslování (nic nezapisuje).
     *
     * @param array<string,mixed> $scope
     * @return array{period: string, changes: list<array<string,mixed>>, kept: list<array<string,mixed>>, blocked: list<array<string,mixed>>}
     */
    public function preview(int $supplierId, string $period, array $scope = []): array
    {
        $plan = $this->plan($supplierId, $period, $scope, false);
        unset($plan['entries']);
        return $plan;
    }

    /**
     * Přečísluje měsíc. Vrací stejný tvar jako {@see preview()} + počet změněných dokladů.
     *
     * @param array<string,mixed> $scope
     * @return array{period: string, changes: list<array<string,mixed>>, kept: list<array<string,mixed>>, blocked: list<array<string,mixed>>, renumbered: int}
     * @throws \DomainException měsíc obsahuje doklad v uzavřeném nebo uzamčeném období
     */
    public function renumber(int $supplierId, string $period, array $scope, ?int $userId): array
    {
        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }
        try {
            $plan = $this->plan($supplierId, $period, $scope, true);
            if (!empty($plan['scope']['internal_receipts']) && !isset($scope['plan_hash'])) {
                throw new \DomainException('Přečíslování interních příjmů vyžaduje potvrzený náhled.');
            }
            if (isset($scope['plan_hash']) && $scope['plan_hash'] !== $plan['plan_hash']) {
                throw new \DomainException('Náhled přečíslování se změnil. Před potvrzením jej načtěte znovu.');
            }
            if ($plan['blocked'] !== []) {
                throw new \DomainException('Období obsahuje uzavřený nebo uzamčený doklad a nelze je přečíslovat.');
            }
            $moves = array_values(array_filter($plan['changes'], static fn (array $c): bool => $c['changed']));

            $table = $this->table();
            $column = $this->numberColumn();
            $version = $this->hasRowVersion() ? ', row_version = row_version + 1' : '';
            // Dvoufázově kvůli unikátnímu indexu čísla: čísla se mezi doklady měsíce vyměňují.
            $tmp = $pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE id = ? AND supplier_id = ?");
            foreach ($moves as $m) {
                $tmp->execute(['~RN' . $m['id'], $m['id'], $supplierId]);
            }
            $final = $pdo->prepare("UPDATE {$table} SET {$column} = ?{$version} WHERE id = ? AND supplier_id = ?");
            foreach ($moves as $m) {
                $final->execute([$m['new_number'], $m['id'], $supplierId]);
                $this->rewriteJournal($supplierId, array_keys($plan['entries'][$m['id']] ?? []), (string) $m['number'], (string) $m['new_number']);
                $this->rewriteOtherCopies($supplierId, (int) $m['id'], (string) $m['number'], (string) $m['new_number']);
            }
            $this->rewriteSharedCopies($supplierId, array_map(static fn (array $m): array => [
                'id' => (int) $m['id'], 'old' => (string) $m['number'], 'new' => (string) $m['new_number'],
            ], $moves));

            if ($moves !== []) {
                $this->activity->log($this->auditAction(), $userId, 'supplier', $supplierId, [
                    'period'  => $plan['period'],
                    'scope'   => $plan['scope'],
                    'changes' => array_map(static fn (array $m): array => [
                        'id' => $m['id'], 'from' => $m['number'], 'to' => $m['new_number'],
                    ], $moves),
                ], null, null, $supplierId);
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        unset($plan['entries']);
        return $plan + ['renumbered' => count($moves)];
    }

    /**
     * @param array<string,mixed> $scope
     * @return array{period: string, scope: array<string,mixed>, changes: list<array<string,mixed>>, kept: list<array<string,mixed>>, blocked: list<array<string,mixed>>, entries: array<int, array<int,string>>}
     */
    private function plan(int $supplierId, string $period, array $scope, bool $forUpdate): array
    {
        $period = self::normalizePeriod($period);
        $lastPeriod = isset($scope['period_to']) && $scope['period_to'] !== '' ? self::normalizePeriod((string) $scope['period_to']) : $period;
        if ($lastPeriod < $period) {
            throw new \InvalidArgumentException('Konec období nesmí být před začátkem.');
        }
        $seriesId = self::seriesId($scope['number_series_id'] ?? null);
        $scope = $this->normalizeScope($supplierId, $scope);
        $scope['period_to'] = $lastPeriod;
        $scope['number_series_id'] = $seriesId;
        $from = substr($period, 0, 4) . '-' . substr($period, 4, 2) . '-01';
        $to = (new \DateTimeImmutable(substr($lastPeriod, 0, 4) . '-' . substr($lastPeriod, 4, 2) . '-01'))->format('Y-m-t');
        $scope['date_from'] = $from;
        $scope['date_to'] = $to;

        $patterns = $this->seriesPatterns($supplierId, $scope);
        $selection = $seriesId === null ? null : $this->selectedSeries($supplierId, $seriesId, $patterns);
        $scope['series_storage'] = $selection['storage'] ?? null;
        $rows = $this->monthRows($supplierId, $from, $to, $scope, $forUpdate);
        $entries = $this->journalEntries($supplierId, $rows);
        $native = $this->nativeSeries($supplierId, $patterns);

        /** @var array<string, list<array<string,mixed>>> $groups */
        $groups = [];
        $kept = [];
        foreach ($rows as $row) {
            $match = $this->matchSeries($row, $patterns, $native);
            if ($selection !== null && ($match === null || !str_starts_with($match['key'], $selection['key']))) {
                if ($selection['storage'] !== 'native' || (int) ($row['number_series_id'] ?? 0) !== $seriesId) {
                    continue;
                }
            }
            if ($match === null || $row['keep_reason'] !== null) {
                $kept[] = $this->describe($row) + ['reason' => $row['keep_reason'] ?? (!empty($row['number_series_id']) ? 'number_outside_period' : 'manual_number')];
                continue;
            }
            $groups[$match['key']][] = $row + ['counter' => $match['counter']];
        }

        // Po uzávěrce (i rozpracované) se čísla nemění: podvojné účetnictví podle stavu
        // účetního období dokladu i jeho zápisů, daňová evidence podle roční uzávěrky.
        $yearClosed = [];
        $blocked = [];
        foreach ($groups as $members) {
            foreach ($members as $row) {
                $dates = [(string) $row['doc_date'], ...$row['ref_dates'], ...array_values($entries[(int) $row['id']] ?? [])];
                $year = (int) substr((string) $row['doc_date'], 0, 4);
                $yearClosed[$year] ??= TaxEvidenceYearLock::isFinal($this->db, $supplierId, $year);
                $reason = $yearClosed[$year] ? 'year_closed' : $this->lockReason($supplierId, $dates);
                if ($reason !== null) {
                    $blocked[] = $this->describe($row) + ['reason' => $reason];
                }
            }
        }

        $changes = [];
        foreach ($groups as $key => $members) {
            $numbers = $members;
            usort($numbers, static fn (array $a, array $b): int
                => [$a['counter'], (string) $a['number']] <=> [$b['counter'], (string) $b['number']]);
            usort($members, static fn (array $a, array $b): int
                => [$a['doc_date'], $a['counter'], $a['id']] <=> [$b['doc_date'], $b['counter'], $b['id']]);
            foreach ($members as $i => $row) {
                $new = (string) $numbers[$i]['number'];
                $changes[] = $this->describe($row) + [
                    'new_number' => $new,
                    'series'     => $key,
                    'changed'    => $new !== (string) $row['number'],
                    '_order'     => [(string) $row['doc_date'], (int) $row['id']],
                ];
            }
        }
        usort($changes, static fn (array $a, array $b): int => $a['_order'] <=> $b['_order']);
        $changes = array_map(static function (array $c): array {
            unset($c['_order']);
            return $c;
        }, $changes);

        return [
            'period'  => $period,
            'period_to' => $lastPeriod,
            'scope'   => $scope,
            'changes' => $changes,
            'kept'    => $kept,
            'blocked' => $blocked,
            'entries' => $entries,
            'plan_hash' => hash('sha256', json_encode([$supplierId, $scope, $changes, $kept, $blocked], JSON_THROW_ON_ERROR)),
        ];
    }

    public static function seriesId(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new \InvalidArgumentException('Vyberte platnou číselnou řadu.');
        }
        return $id;
    }

    private function selectedSeries(int $supplierId, int $id, array $patterns): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT storage, legacy_key FROM number_series WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $id]);
        $series = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($series !== false) {
            if ($series['storage'] === 'native' && isset($patterns['native:' . $id])) {
                return ['storage' => 'native', 'key' => 'native:' . $id . ':'];
            }
            if ($series['storage'] === 'legacy' && !empty($series['legacy_key'])) {
                $prefix = $this->legacySelectionPrefix($series['legacy_key']);
                if (array_any(array_keys($patterns), static fn (string $key): bool => str_starts_with($key, $prefix))) {
                    return ['storage' => 'legacy', 'key' => $prefix];
                }
            }
        }
        throw new \InvalidArgumentException('Vybraná řada nepatří k této agendě nebo pokladně.');
    }

    private function nativeSeries(int $supplierId, array $patterns): array
    {
        $ids = [];
        foreach (array_keys($patterns) as $key) {
            if (str_starts_with($key, 'native:')) {
                $ids[] = (int) substr($key, 7);
            }
        }
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, template, prefix, period FROM number_series WHERE supplier_id = ? AND id IN ($marks)");
        $stmt->execute([$supplierId, ...$ids]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    private function matchSeries(array $row, array $patterns, array $native): ?array
    {
        $id = (int) ($row['number_series_id'] ?? 0);
        $number = (string) $row['number'];
        if ($id > 0) {
            $series = $native[$id] ?? null;
            if ($series === null || preg_match($patterns['native:' . $id], $number, $parts) !== 1) {
                return null;
            }
            $date = new \DateTimeImmutable($row['doc_date']);
            $year = isset($row['series_year']) ? (int) $row['series_year'] : null;
            $counter = (int) $parts[1];
            $prefixes = str_contains($series['template'], '{PP}') ? PurchaseNumberSeries::TAX_PREFIXES : ['PF'];
            foreach ($prefixes as $prefix) {
                if (NumberSeriesTemplate::render($series['template'], $series['prefix'], $date, $counter, $prefix, $year) === $number) {
                    $bucket = NumberSeriesTemplate::periodKey($series['period'], $date, $year);
                    $shape = NumberSeriesTemplate::render($series['template'], $series['prefix'], $date, 0, $prefix, $year);
                    return ['key' => 'native:' . $id . ':' . $bucket . ':' . $shape, 'counter' => $counter];
                }
            }
            return null;
        }

        foreach ($patterns as $key => $regex) {
            if (!str_starts_with($key, 'native:') && $this->suitableLegacyPattern($key, $row)
                && preg_match($regex, $number, $parts, PREG_OFFSET_CAPTURE) === 1) {
                [$counter, $position] = $parts[1] ?? ['0', 0];
                $shape = $this->legacyKeepNumberShape() ? ':' . substr_replace($number, '<číslo>', $position, strlen($counter)) : '';
                return ['key' => $key . $shape, 'counter' => (int) $counter];
            }
        }
        return null;
    }

    /** @param list<string> $dates */
    private function lockReason(int $supplierId, array $dates): ?string
    {
        $found = null;
        foreach (array_unique(array_filter($dates, static fn (string $d): bool => $d !== '')) as $date) {
            $lock = $this->locks->forDate($supplierId, substr($date, 0, 10));
            $reason = match (true) {
                $lock->inClosedPeriod  => 'period_closed',
                $lock->inClosingPeriod => 'period_closing',
                $lock->dateLocked      => 'date_locked',
                default                => null,
            };
            if ($reason === 'period_closed') {
                return $reason;
            }
            $found ??= $reason;
        }
        return $found;
    }

    /**
     * Zápisy deníku dokladů: přes `source_type`/`source_id`, zápisy uvedené na dokladu
     * a jejich storna (storno nese `source_id` NULL, k originálu ho váže `reversed_by`).
     *
     * @param list<array<string,mixed>> $rows
     * @return array<int, array<int,string>> id dokladu => [id zápisu => datum zápisu]
     */
    private function journalEntries(int $supplierId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $pdo = $this->db->pdo();
        /** @var array<int,int> $owner id zápisu => id dokladu */
        $owner = [];
        foreach ($rows as $row) {
            foreach ($row['entry_ids'] as $entryId) {
                $owner[(int) $entryId] = (int) $row['id'];
            }
        }
        $source = $this->journalSourceType();
        if ($source !== null) {
            foreach (array_chunk(array_map(static fn (array $r): int => (int) $r['id'], $rows), 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare(
                    "SELECT id, source_id FROM journal_entries
                      WHERE supplier_id = ? AND source_type = ? AND source_id IN ({$in})"
                );
                $stmt->execute([$supplierId, $source, ...$chunk]);
                while (($e = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $owner[(int) $e['id']] ??= (int) $e['source_id'];
                }
            }
        }

        $result = [];
        $pending = array_keys($owner);
        // Dvě kola: zápisy dokladu, pak jejich storna.
        for ($round = 0; $round < 2 && $pending !== []; $round++) {
            $next = [];
            foreach (array_chunk($pending, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare(
                    "SELECT id, entry_date, reversed_by FROM journal_entries WHERE supplier_id = ? AND id IN ({$in})"
                );
                $stmt->execute([$supplierId, ...$chunk]);
                while (($e = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $id = (int) $e['id'];
                    $doc = $owner[$id];
                    $result[$doc][$id] = (string) $e['entry_date'];
                    $reversal = $e['reversed_by'] !== null ? (int) $e['reversed_by'] : null;
                    if ($reversal !== null && !isset($owner[$reversal])) {
                        $owner[$reversal] = $doc;
                        $next[] = $reversal;
                    }
                }
            }
            $pending = $next;
        }
        return $result;
    }

    /**
     * Přepíše kopie čísla v zápisech dokladu: číslo dokladu (i `STORNO …`) a popis.
     * Popis se mění jen v celém slově, aby VPD-2026-0001 nepřepsal začátek VPD-2026-00010.
     *
     * @param list<int> $entryIds
     */
    private function rewriteJournal(int $supplierId, array $entryIds, string $old, string $new): void
    {
        if ($entryIds === []) {
            return;
        }
        $pattern = '(?<![0-9A-Za-z])' . preg_quote($old, '/') . '(?![0-9A-Za-z])';
        $in = implode(',', array_fill(0, count($entryIds), '?'));
        $this->db->pdo()->prepare(
            "UPDATE journal_entries
                SET document_no = CASE
                        WHEN document_no = ? THEN ?
                        WHEN document_no = CONCAT('STORNO ', ?) THEN CONCAT('STORNO ', ?)
                        ELSE document_no END,
                    description = REGEXP_REPLACE(description, ?, ?),
                    row_version = row_version + 1
              WHERE supplier_id = ? AND id IN ({$in})
                AND (document_no IN (?, CONCAT('STORNO ', ?)) OR description REGEXP ?)"
        )->execute([$old, $new, $old, $new, $pattern, $new, $supplierId, ...$entryIds, $old, $old, $pattern]);
    }

    /**
     * Regex čísla dosavadní roční řady deníku ({@see \MyInvoice\Service\Accounting\Closing\DocumentSeriesService::format()}),
     * skupina 1 = čítač.
     */
    protected static function legacyRegex(string $prefix, int $fiscalYear, ?string $template): string
    {
        $template = trim((string) $template);
        if ($template === '') {
            $template = \MyInvoice\Service\Accounting\Closing\DocumentSeriesService::DEFAULT_TEMPLATE;
        }
        $parts = preg_split('/(\{C+\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $regex = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{C+\}$/', $part) === 1) {
                $regex .= '(\d+)';
                continue;
            }
            $regex .= preg_quote(strtr($part, [
                '{PREFIX}' => $prefix,
                '{YYYY}'   => (string) $fiscalYear,
                '{YY}'     => substr((string) $fiscalYear, -2),
            ]), '/');
        }
        return '/^' . $regex . '$/D';
    }

    /**
     * Regexy dosavadních ročních řad deníku: všechny roky a rozsahy (`register_id`).
     *
     * @param list<string> $codes
     * @param list<int>|null $registerIds null = všechny rozsahy
     * @return array<string,string>
     */
    protected function legacyPatterns(int $supplierId, array $codes, ?array $registerIds = null): array
    {
        $in = implode(',', array_fill(0, count($codes), '?'));
        $sql = "SELECT series_code, register_id, fiscal_year, prefix, number_format
                  FROM accounting_document_series
                 WHERE supplier_id = ? AND series_code IN ({$in})";
        $params = [$supplierId, ...$codes];
        if ($registerIds !== null) {
            $sql .= ' AND register_id IN (' . implode(',', array_fill(0, count($registerIds), '?')) . ')';
            $params = [...$params, ...$registerIds];
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY fiscal_year DESC, series_code, register_id');
        $stmt->execute($params);
        $out = [];
        while (($r = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $key = 'legacy:' . $r['series_code'] . ':' . $r['register_id'] . ':' . $r['fiscal_year'];
            $out[$key] = self::legacyRegex((string) $r['prefix'], (int) $r['fiscal_year'],
                $r['number_format'] !== null ? (string) $r['number_format'] : null);
        }
        return $out;
    }

    /**
     * Regexy nových (nativních) řad číselníku daných druhů.
     *
     * @param list<string> $kinds
     * @return array<string,string>
     */
    protected function nativePatterns(int $supplierId, array $kinds, int $registerId = 0): array
    {
        if (!$this->db->hasTable('number_series')) {
            return [];
        }
        $in = implode(',', array_fill(0, count($kinds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, template, prefix FROM number_series
              WHERE supplier_id = ? AND doc_kind IN ({$in}) AND storage = 'native' AND template IS NOT NULL
                AND (scope_type = 'company' OR (scope_type = 'cash_register' AND scope_id = ?))
              ORDER BY sort_order, id"
        );
        $stmt->execute([$supplierId, ...$kinds, $registerId]);
        $out = [];
        while (($r = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $out['native:' . $r['id']] = \MyInvoice\Service\NumberSeries\NumberSeriesTemplate::counterRegex(
                (string) $r['template'], $r['prefix'] !== null ? (string) $r['prefix'] : null, null, null,
            );
        }
        return $out;
    }

    /**
     * @param list<mixed> $ids
     * @return list<int>
     */
    protected static function entryIds(mixed ...$ids): array
    {
        return array_values(array_map('intval', array_filter($ids, static fn (mixed $v): bool => $v !== null && (int) $v > 0)));
    }

    public static function normalizePeriod(string $period): string
    {
        $digits = preg_replace('/\D/', '', $period) ?? '';
        if (!preg_match('/^(\d{4})(0[1-9]|1[0-2])$/', $digits)) {
            throw new \InvalidArgumentException('Období musí být ve tvaru RRRR-MM.');
        }
        return $digits;
    }
}
