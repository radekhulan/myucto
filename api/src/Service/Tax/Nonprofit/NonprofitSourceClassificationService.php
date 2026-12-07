<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleEngine;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Nonprofit\Membership\MembershipException;
use MyInvoice\Service\Property\Charges\Issuance\IssuanceException;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use PDO;

/**
 * Hromadné doplnění členění podkladů daňového posouzení (J6): činnost, druh činnosti
 * a předběžné daňové zařazení pro všechny řádky se zjištěním, které odpovídají filtru.
 *
 * Řádky se berou ze stejného stránkovaného čtení podkladů jako Zjištění podkladů
 * ({@see \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService}), takže se
 * změní přesně ty řádky, které posouzení hlásí. U každé osy rozhoduje:
 *   - řádek osu nemá nebo nese neplatnou hodnotu → dostane hodnotu z pravidla dimenze
 *     (je-li zvolené použití pravidel a pravidlo na účet pamatuje), jinak zvolenou hodnotu,
 *   - řádek osu nese s neznámým původem → stejná hodnota dostane doložený původ, jiná se nahradí,
 *   - řádek osu nese s doloženým původem → nic se nemění (rozhodnutí se nepřebíjí).
 * Řádky společné alokace a rozdělené řádky se přeskočí, ty řeší společná alokace.
 *
 * Zápis jde po zápisech přes {@see DimensionService::classifyEntryLines()}, tedy stejnými
 * pojistkami jako ruční úprava zápisu (uzavřené a zmrazené období, povinné dimenze, účtotvorná
 * dimenze, moduly vlastnící řádky). Odmítnutý zápis se přeskočí s důvodem. Přiřazení nese
 * odkaz na rozhodnutí `j6_bulk:<id>` v `nonprofit_source_classification_batches`.
 */
final class NonprofitSourceClassificationService
{
    public const AXES = ['activity', 'activity_kind', 'tax_regime'];
    private const PAGE = 500;
    private const SAMPLE = 20;
    private const PARTNER_SOURCES = ['invoice' => ['invoices', 'client_id'], 'purchase_invoice' => ['purchase_invoices', 'vendor_id'],
        'other_item' => ['other_items', 'partner_id']];

    public function __construct(
        private readonly Connection $db,
        private readonly J6CurrentProviderFactory $current,
        private readonly DimensionService $dimensions,
        private readonly DimensionRuleService $rules,
    ) {}

    /**
     * Náhled: kolik řádků a jak se změní. `plan_hash` potvrzuje přesně tento plán při provedení.
     *
     * @return array<string,mixed>
     */
    public function preview(int $supplierId, int $periodId, array $body): array
    {
        $request = $this->request($supplierId, $periodId, $body);
        $plan = $this->plan($supplierId, $periodId, $request);
        unset($plan['entries']);
        return $plan + ['blocked' => $this->blocked($supplierId, $periodId), 'rules_available' => $request['rules'] !== []];
    }

    /**
     * Provede rozhodnutí potvrzené náhledem. Plán se spočítá znovu; liší-li se od náhledu
     * (podklady se mezitím změnily), nic se nezapíše a uživatel potvrdí nový náhled.
     *
     * @return array<string,mixed>
     */
    public function apply(int $supplierId, int $periodId, array $body, string $planHash, string $reason, ?int $userId): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new NonprofitTaxAssessmentException('nonprofit_source_classification_reason', 'Uveďte odůvodnění rozhodnutí (nejvýše 500 znaků).', 422);
        }
        $request = $this->request($supplierId, $periodId, $body);
        if (($blocked = $this->blocked($supplierId, $periodId)) !== null) {
            throw new NonprofitTaxAssessmentException($blocked['code'], $blocked['message'], 409);
        }
        $plan = $this->plan($supplierId, $periodId, $request);
        if (!hash_equals($plan['plan_hash'], $planHash)) {
            throw new NonprofitTaxAssessmentException('nonprofit_source_classification_changed', 'Podklady se od náhledu změnily. Zobrazte náhled znovu a potvrďte ho.', 409);
        }
        if ($plan['entries'] === []) {
            throw new NonprofitTaxAssessmentException('nonprofit_source_classification_empty', 'Filtru neodpovídá žádný řádek, kterému by rozhodnutí doplnilo členění.', 422);
        }
        $this->db->pdo()->prepare('INSERT INTO nonprofit_source_classification_batches (supplier_id, period_id, filter, assignments, reason, created_by)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([$supplierId, $periodId, json_encode($request['filter'], JSON_THROW_ON_ERROR),
            json_encode(['values' => $request['values'], 'apply_rules' => $request['apply_rules']], JSON_THROW_ON_ERROR), $reason, $userId]);
        $batchId = (int) $this->db->pdo()->lastInsertId();
        $reference = 'j6_bulk:' . $batchId;
        $changed = $documented = 0;
        $skipped = [];
        foreach ($plan['entries'] as $entryId => $lines) {
            $assignments = [];
            foreach ($lines as $lineId => $axes) {
                foreach ($axes as $assignment) {
                    $assignments[$lineId][$assignment['type_id']] = ['value_id' => $assignment['value_id'], 'origin' => $assignment['origin'],
                        'ref' => $assignment['rule_id'] === null ? $reference : $reference . ':rule:' . $assignment['rule_id']];
                }
            }
            try {
                $result = $this->dimensions->classifyEntryLines($supplierId, (int) $entryId, $assignments);
            } catch (DimensionException|PostingException|JointAllocationException|MembershipException|IssuanceException $e) {
                $skipped[] = ['entry_id' => (int) $entryId, 'lines' => count($lines), 'code' => $e->errorCode, 'message' => $e->getMessage()];
                continue;
            }
            $changed += $result['changed'];
            $documented += $result['documented'];
        }
        $result = ['batch_id' => $batchId, 'line_count' => $plan['line_count'], 'changed_lines' => $changed, 'documented_assignments' => $documented,
            'skipped_entries' => count($skipped), 'skipped_lines' => array_sum(array_column($skipped, 'lines')), 'skipped' => array_slice($skipped, 0, 200)];
        $this->db->pdo()->prepare('UPDATE nonprofit_source_classification_batches SET result = ? WHERE supplier_id = ? AND id = ?')
            ->execute([json_encode($result, JSON_THROW_ON_ERROR), $supplierId, $batchId]);
        return $result;
    }

    /**
     * Ověřený požadavek: filtr, hodnoty os (typ a hodnota firmy) a pravidla dimenzí systémových os.
     *
     * @return array{filter:array<string,mixed>, values:array<string,array{type_id:int,value_id:int}>, apply_rules:bool, types:array<string,int>, rules:list<array<string,mixed>>}
     */
    private function request(int $supplierId, int $periodId, array $body): array
    {
        if (!(new DimensionRepository($this->db))->enabled($supplierId)) {
            throw new NonprofitTaxAssessmentException('dimensions_disabled', 'Dimenze nejsou u firmy zapnuté (Nastavení firmy).', 409);
        }
        $period = $this->period($supplierId, $periodId);
        $raw = is_array($body['filter'] ?? null) ? $body['filter'] : [];
        $accounts = [];
        foreach (is_array($raw['accounts'] ?? null) ? $raw['accounts'] : [] as $account) {
            $account = trim((string) $account);
            if ($account === '') continue;
            if (!preg_match('/^[0-9][0-9A-Za-z.]{0,31}$/D', $account)) throw new \InvalidArgumentException('Invalid account filter.');
            $accounts[$account] = $account;
        }
        $sources = [];
        foreach (is_array($raw['source_types'] ?? null) ? $raw['source_types'] : [] as $source) {
            $source = (string) $source;
            if (!preg_match('/^[a-z_]{1,40}$/D', $source)) throw new \InvalidArgumentException('Invalid source filter.');
            $sources[$source] = $source;
        }
        $partner = isset($raw['partner_id']) && $raw['partner_id'] !== null && $raw['partner_id'] !== '' ? (int) $raw['partner_id'] : null;
        if ($partner !== null && $partner <= 0) throw new \InvalidArgumentException('Invalid partner filter.');
        $from = $this->date($raw['date_from'] ?? null) ?? $period['starts_on'];
        $to = $this->date($raw['date_to'] ?? null) ?? $period['ends_on'];
        if ($from < $period['starts_on'] || $to > $period['ends_on'] || $from > $to) {
            throw new NonprofitTaxAssessmentException('nonprofit_source_classification_dates', 'Rozsah dat musí ležet v účetním období.', 422);
        }
        $filter = ['accounts' => array_values($accounts), 'source_types' => array_values($sources), 'partner_id' => $partner,
            'date_from' => $from, 'date_to' => $to];
        sort($filter['accounts']);
        sort($filter['source_types']);

        $stmt = $this->db->pdo()->prepare("SELECT id, system_key FROM dimension_types WHERE supplier_id = ? AND system_key IN ('activity','activity_kind','tax_regime') AND is_active = 1");
        $stmt->execute([$supplierId]);
        $types = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $types[(string) $row['system_key']] = (int) $row['id'];
        $values = [];
        $rawValues = is_array($body['values'] ?? null) ? $body['values'] : [];
        foreach (self::AXES as $axis) {
            $valueId = isset($rawValues[$axis]) && $rawValues[$axis] !== null && $rawValues[$axis] !== '' ? (int) $rawValues[$axis] : null;
            if ($valueId === null) continue;
            if (!isset($types[$axis])) {
                throw new NonprofitTaxAssessmentException('nonprofit_source_classification_type', 'Firma nemá systémovou dimenzi této osy. Zapněte ji v Nastavení dimenzí.', 422);
            }
            $check = $this->db->pdo()->prepare('SELECT semantic_key FROM dimension_values WHERE supplier_id = ? AND type_id = ? AND id = ? AND is_active = 1');
            $check->execute([$supplierId, $types[$axis], $valueId]);
            $semantic = $check->fetchColumn();
            if ($semantic === false) {
                throw new NonprofitTaxAssessmentException('nonprofit_source_classification_value', 'Zvolená hodnota nepatří dimenzi firmy nebo je uzavřená.', 422);
            }
            $allowed = ['activity' => ['main', 'economic'], 'tax_regime' => ['subject', 'out_of_scope', 'exempt']][$axis] ?? null;
            if ($allowed !== null && !in_array($semantic, $allowed, true)) {
                throw new NonprofitTaxAssessmentException('nonprofit_source_classification_value', 'Zvolená hodnota nemá význam, který daňové posouzení uznává.', 422);
            }
            $values[$axis] = ['type_id' => $types[$axis], 'value_id' => $valueId];
        }
        $applyRules = (bool) ($body['apply_rules'] ?? false);
        $systemTypes = array_flip($types);
        $rules = array_values(array_filter($this->rules->usableRules($supplierId),
            static fn (array $rule): bool => isset($systemTypes[$rule['dimension_type_id']]) && $rule['default_value_id'] !== null));
        if ($values === [] && !($applyRules && $rules !== [])) {
            throw new NonprofitTaxAssessmentException('nonprofit_source_classification_nothing', 'Zvolte alespoň jednu hodnotu nebo použití pravidel dimenzí.', 422);
        }
        return ['filter' => $filter, 'values' => $values, 'apply_rules' => $applyRules, 'types' => $types, 'rules' => $rules];
    }

    /**
     * Plán po řádcích ze stránkovaného čtení podkladů. Do paměti jde jen plán řádků se změnou
     * (podmnožina řádků se zjištěním), ne celé podklady.
     *
     * @return array{line_count:int, assignment_count:int, by_axis:array<string,array<string,int>>, accounts:list<array<string,mixed>>,
     *               untouched_lines:int, sample:list<array<string,mixed>>, plan_hash:string, entries:array<int,array<int,list<array<string,mixed>>>>}
     */
    private function plan(int $supplierId, int $periodId, array $request): array
    {
        $filter = $request['filter'];
        $byAxis = [];
        foreach (self::AXES as $axis) $byAxis[$axis] = ['set' => 0, 'replace' => 0, 'document' => 0, 'from_rule' => 0, 'kept' => 0];
        $entries = $accounts = $sample = [];
        $lineCount = $assignmentCount = $untouched = 0;
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$filter, $request['values'], $request['apply_rules']], JSON_THROW_ON_ERROR));
        $cursor = null;
        do {
            $page = $this->current->page($supplierId, $periodId, $cursor, self::PAGE);
            $codes = [];
            foreach ($page->findings as $finding) $codes[$finding['line_id']][$finding['code']] = true;
            $candidates = [];
            foreach ($page->rows as $row) {
                $lineCodes = $codes[$row['line_id']] ?? [];
                if ($lineCodes === [] || isset($lineCodes['joint_allocation_required']) || isset($lineCodes['joint_dimensions_changed'])
                    || ($row['allocation'] ?? null) !== null || !$this->matches($row, $filter)) continue;
                $candidates[] = $row + ['codes' => $lineCodes];
            }
            $partners = $filter['partner_id'] === null ? [] : $this->partners($supplierId, $candidates);
            foreach ($candidates as $row) {
                if ($filter['partner_id'] !== null && ($partners[$row['source_type'] . ':' . $row['source_id']] ?? null) !== $filter['partner_id']) continue;
                $axes = $this->lineAssignments($row, $request, $byAxis);
                if ($axes === []) { ++$untouched; continue; }
                ++$lineCount;
                $assignmentCount += count($axes);
                $entries[(int) $row['entry_id']][(int) $row['line_id']] = $axes;
                $key = $row['account_code'];
                $accounts[$key] ??= ['account_code' => $key, 'line_count' => 0, 'amount_cents' => 0];
                ++$accounts[$key]['line_count'];
                $accounts[$key]['amount_cents'] += (int) $row['amount_cents'];
                if (count($sample) < self::SAMPLE) {
                    $sample[] = ['line_id' => (int) $row['line_id'], 'entry_id' => (int) $row['entry_id'], 'date' => $row['date'],
                        'account_code' => $row['account_code'], 'amount_cents' => (int) $row['amount_cents'], 'source_type' => $row['source_type'],
                        'axes' => array_map(static fn (array $a): array => ['axis' => $a['axis'], 'action' => $a['action'], 'value_id' => $a['value_id'], 'rule_id' => $a['rule_id']], $axes)];
                }
                hash_update($hash, json_encode([(int) $row['line_id'], (int) $row['entry_id'], $axes], JSON_THROW_ON_ERROR));
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        ksort($accounts, SORT_STRING);
        return ['line_count' => $lineCount, 'assignment_count' => $assignmentCount, 'by_axis' => $byAxis, 'accounts' => array_values($accounts),
            'untouched_lines' => $untouched, 'sample' => $sample, 'plan_hash' => hash_final($hash), 'entries' => $entries];
    }

    /**
     * Přiřazení jednoho řádku po osách podle zjištění. Hodnota z pravidla má přednost před
     * zvolenou hodnotou, protože ji firma pro účet výslovně určila.
     *
     * @return list<array{axis:string, type_id:int, value_id:int, origin:string, rule_id:?int, action:string}>
     */
    private function lineAssignments(array $row, array $request, array &$byAxis): array
    {
        $out = [];
        foreach (self::AXES as $axis) {
            $typeId = $request['types'][$axis] ?? null;
            if ($typeId === null) continue;
            $missing = isset($row['codes']['missing_' . $axis]) || isset($row['codes']['invalid_' . $axis]);
            $unknown = isset($row['codes']['unknown_' . $axis . '_origin']);
            if (!$missing && !$unknown) continue;
            $current = $missing ? null : (int) ($row['axes'][$axis]['value_id'] ?? 0);
            $rule = $request['apply_rules'] ? $this->ruleValue($request['rules'], $typeId, (string) $row['account_code'], (string) $row['date']) : null;
            $target = $rule ?? (isset($request['values'][$axis]) ? ['value_id' => $request['values'][$axis]['value_id'], 'rule_id' => null] : null);
            if ($target === null) { ++$byAxis[$axis]['kept']; continue; }
            $action = $current === null ? 'set' : ($current === $target['value_id'] ? 'document' : 'replace');
            ++$byAxis[$axis][$action];
            if ($target['rule_id'] !== null) ++$byAxis[$axis]['from_rule'];
            $out[] = ['axis' => $axis, 'type_id' => $typeId, 'value_id' => $target['value_id'],
                'origin' => $target['rule_id'] === null ? 'explicit' : 'rule_default', 'rule_id' => $target['rule_id'], 'action' => $action];
        }
        return $out;
    }

    /** @return array{value_id:int, rule_id:int}|null */
    private function ruleValue(array $rules, int $typeId, string $accountCode, string $date): ?array
    {
        $rules = array_values(array_filter($rules, static fn (array $rule): bool => $rule['dimension_type_id'] === $typeId));
        if ($rules === []) return null;
        $line = DimensionRuleEngine::apply($rules, [['account_code' => $accountCode, 'dimensions' => []]], $date, null)['lines'][0] ?? [];
        $valueId = $line['dimensions'][$typeId] ?? null;
        $ref = (string) ($line['dimension_origins'][$typeId]['ref'] ?? '');
        if ($valueId === null || !str_starts_with($ref, 'rule:')) return null;
        return ['value_id' => (int) $valueId, 'rule_id' => (int) substr($ref, 5)];
    }

    private function matches(array $row, array $filter): bool
    {
        if ($row['date'] < $filter['date_from'] || $row['date'] > $filter['date_to']) return false;
        if ($filter['source_types'] !== [] && !in_array((string) $row['source_type'], $filter['source_types'], true)) return false;
        if ($filter['accounts'] === []) return true;
        foreach ($filter['accounts'] as $prefix) {
            if (str_starts_with((string) $row['account_code'], $prefix)) return true;
        }
        return false;
    }

    /** @return array<string,int> 'typ:id' zdroje => partner (adresář) dokladu */
    private function partners(int $supplierId, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (isset(self::PARTNER_SOURCES[$row['source_type']]) && $row['source_id'] !== null) $ids[$row['source_type']][(int) $row['source_id']] = (int) $row['source_id'];
        }
        $out = [];
        foreach ($ids as $source => $list) {
            [$table, $column] = self::PARTNER_SOURCES[$source];
            $stmt = $this->db->pdo()->prepare("SELECT id, {$column} FROM {$table} WHERE supplier_id = ? AND id IN (" . implode(',', array_fill(0, count($list), '?')) . ')');
            $stmt->execute([$supplierId, ...array_values($list)]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $partner]) if ($partner !== null) $out[$source . ':' . $id] = (int) $partner;
        }
        return $out;
    }

    /** Uzavřené období nebo období se zaúčtovaným uzavřením knih dimenze nemění ({@see \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard::assertMutable()}). */
    private function blocked(int $supplierId, int $periodId): ?array
    {
        $period = $this->period($supplierId, $periodId);
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM journal_entries je WHERE je.supplier_id = ? AND je.period_id = ? AND '
            . ClosingSourceId::closeBooksSql('je') . ' AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL LIMIT 1');
        $stmt->execute([$supplierId, $periodId]);
        if (AccountingPeriodStatus::isClosed((string) $period['status']) || $stmt->fetchColumn() !== false) {
            return ['code' => 'period_not_open', 'message' => 'Dimenze uzavřeného účetního období nelze měnit. Nejprve znovu otevřete účetní knihy.'];
        }
        return null;
    }

    /** @return array{starts_on:string, ends_on:string, status:string} */
    private function period(int $supplierId, int $periodId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT starts_on, ends_on, status FROM accounting_periods WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $periodId]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$period) throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        return $period;
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!\MyInvoice\Http\IsoDate::isValid((string) $value)) throw new \InvalidArgumentException('Invalid date.');
        return (string) $value;
    }
}
