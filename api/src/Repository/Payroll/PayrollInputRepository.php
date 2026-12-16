<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Component\PayrollBenefitBasketService;
use MyInvoice\Service\Payroll\Component\PayrollBenefitBasketSplit;
use MyInvoice\Service\Payroll\Component\PayrollBenefitExemptionBasket;
use MyInvoice\Service\Payroll\Component\PayrollFoodServiceTipService;
use MyInvoice\Service\Payroll\Component\PayrollComponentDefinitionFactory;
use MyInvoice\Service\Payroll\Component\PayrollMealAllocationException;
use MyInvoice\Service\Payroll\Component\PayrollMealShiftEvidenceService;
use MyInvoice\Service\Payroll\Component\PayrollNegativeAmountPolicy;
use MyInvoice\Service\Payroll\Component\PayrollWholeCrowns;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use PDO;
use PDOException;

final class PayrollInputRepository
{
    public const LIST_DEFAULT_LIMIT = 25;
    public const LIST_MAX_LIMIT = 200;
    /**
     * Strop jedné dávky hromadného schválení.
     *
     * Odpovídá stropu rychlého zadávání (PayrollQuickInputValidator) —
     * jedna obrazovka mezd se tak schválí jedním požadavkem i u firmy s 500
     * zaměstnanci, ale zámky nad `payroll_inputs` nedrží celý měsíc naráz.
     */
    public const APPROVE_BATCH_MAX = 500;
    private const APPROVE_BATCH_SAVEPOINT = 'payroll_input_approve_batch';
    private const CANCEL_BATCH_SAVEPOINT = 'payroll_input_cancel_batch';
    /**
     * Časový rozpočet jednoho požadavku hromadné akce podle filtru (s).
     *
     * Hluboko pod nejnižším stropem stacku (Apache 60 s) — dávka se dokončí
     * a vrátí kurzor, místo aby ji server utnul uprostřed.
     */
    public const FILTER_BATCH_TIME_BUDGET = 20.0;

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollComponentDefinitionFactory $definitionFactory,
        private readonly PayrollBenefitBasketService $baskets,
        private readonly PayrollMealShiftEvidenceService $mealEvidence,
        private readonly PayrollFoodServiceTipService $tips,
    ) {}

    /**
     * Mzdové vstupy měsíce bez zrušených.
     *
     * Zrušený vstup se nevypisuje — jinak by zůstal v seznamu viset a uživatel by
     * neměl jak poznat, že už neplatí. Do blokátoru mzdového běhu se nepočítá už
     * tím, že {@see \MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBatchLoader}
     * počítá výhradně `status = "draft"`.
     *
     * Zúžení na jeden pracovní vztah (`$employmentId`) padá do TÉHOŽ dotazu jako
     * stránkování. Dokud filtroval prohlížeč nad načtenou stránkou, vztah z jiné
     * strany se tiše neprojevil: seznam zůstal celý, nebo vyšel prázdný, a obojí
     * vypadá jako legitimní výsledek.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function list(
        int $supplierId,
        string $periodStart,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        ?int $employmentId = null,
    ): array {
        return $this->listFiltered(
            $supplierId,
            new PayrollInputFilter($periodStart, $employmentId),
            $limit,
            $offset,
        );
    }

    /**
     * Výpis podle celého filtru — stránka i `total` z TÉHOŽ WHERE.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function listFiltered(
        int $supplierId,
        PayrollInputFilter $filter,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
    ): array {
        // Strop se klampuje i tady, ne jen na HTTP hranici: repozitář volá
        // i jiný kód než akce a „nekonečný" seznam nesmí jít objednat nikudy.
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $where = $filter->where($supplierId);

        $total = $this->summary($supplierId, $filter)['total'];

        // Nad rozsahem měsíců se historie čte odzadu — nejnovější období nahoře,
        // jako u seskupení `period`. Bez toho se osm měsíců téže složky
        // promíchalo podle `input.id` a řádek nešlo zařadit do měsíce.
        // U jediného měsíce je `period_start` konstanta, takže se řazení nemění.
        $order = $filter->periodEnd === null
            ? 'employee.full_name, employment.code, component.code, input.id'
            : 'input.period_start DESC, employee.full_name, employment.code, component.code, input.id';

        $stmt = $this->db->pdo()->prepare(
            'SELECT input.*, employee.full_name AS employee_name,
                    employment.code AS employment_code,
                    employment.relation_type,
                    component.code AS component_code,
                    component.name AS component_name,
                    component.component_kind,
                    component.value_kind
             ' . self::FILTER_FROM . '
              WHERE ' . $where['sql']
            . ' ORDER BY ' . $order . '
              LIMIT ? OFFSET ?'
        );
        $position = self::bindAll($stmt, $where['params']);
        $stmt->bindValue($position++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($position, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items' => array_map(
                self::cast(...),
                PayrollTimeValue::rows(
                    $stmt->fetchAll(PDO::FETCH_ASSOC),
                    'payroll_inputs',
                ),
            ),
            'total' => $total,
        ];
    }

    /**
     * Souhrn za CELÝ filtr, ne za zobrazenou stránku.
     *
     * Počet konceptů ze stránky dřív rozhodoval, jestli se „Schválit vše" vůbec
     * ukáže: na straně bez konceptu tlačítko zmizelo, i když jich měsíc držel
     * stovky a mzdový běh na nich stál.
     *
     * @return array{total:int,draft_total:int,amount_total_minor:int,
     *   draft_amount_total_minor:int}
     */
    public function summary(int $supplierId, PayrollInputFilter $filter): array
    {
        $where = $filter->where($supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(input.status = "draft"), 0) AS draft_total,
                    COALESCE(SUM(input.amount_minor), 0) AS amount_total_minor,
                    COALESCE(SUM(CASE WHEN input.status = "draft"
                                      THEN input.amount_minor END), 0)
                        AS draft_amount_total_minor
             ' . self::FILTER_FROM . '
              WHERE ' . $where['sql']
        );
        self::bindAll($stmt, $where['params']);
        $stmt->execute();
        $row = PayrollTimeValue::row(
            $stmt->fetch(PDO::FETCH_ASSOC) ?: [],
            'payroll_inputs_summary',
        );

        return [
            'total' => (int) ($row['total'] ?? 0),
            'draft_total' => (int) ($row['draft_total'] ?? 0),
            'amount_total_minor' => (int) ($row['amount_total_minor'] ?? 0),
            'draft_amount_total_minor' => (int) ($row['draft_amount_total_minor'] ?? 0),
        ];
    }

    /**
     * SKUTEČNÉ rozpětí období řádků filtru; `null`, když filtr nevrací nic.
     *
     * Meze filtru na popisek období nestačí. Rozsah „vše" se posílá jako
     * 1990-01…2099-12, protože `period` je na serveru povinné — je to technický
     * sentinel, který v hlavičce sestavy ani v názvu souboru nemá co dělat.
     * Rozpětí dat je navíc věcně přesnější: u pololetní historie řekne
     * „01/2026 – 06/2026", ne meze, ve kterých se náhodou hledalo.
     *
     * @return array{from:string,to:string}|null
     */
    public function periodSpan(int $supplierId, PayrollInputFilter $filter): ?array
    {
        $where = $filter->where($supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT MIN(input.period_start) AS period_from,
                    MAX(input.period_start) AS period_to
             ' . self::FILTER_FROM . '
              WHERE ' . $where['sql']
        );
        self::bindAll($stmt, $where['params']);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['period_from'] === null || $row['period_to'] === null) {
            return null;
        }

        return [
            'from' => (string) $row['period_from'],
            'to' => (string) $row['period_to'],
        ];
    }

    /**
     * Souhrnné řádky podle zaměstnance, složky nebo období — stránkují se samy,
     * `total` je počet skupin.
     *
     * U pěti set lidí je to jediný způsob, jak projít měsíc bez listování dvaceti
     * stranami po pětadvaceti řádcích: jeden řádek na člověka, rozbalí se jen ten,
     * u kterého je něco k řešení. Nad rozsahem měsíců dělá `period` totéž pro
     * historii jednoho vztahu: řádek na měsíc, klíč `YYYYMM`, popisek `YYYY-MM`.
     *
     * @return array{items:list<array{key:int,label:string,secondary:?string,
     *   count:int,draft_count:int,amount_minor:int}>,total:int}
     */
    public function groups(
        int $supplierId,
        PayrollInputFilter $filter,
        string $groupBy,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
    ): array {
        if (!in_array($groupBy, PayrollInputFilter::GROUP_BY, true)) {
            throw new \InvalidArgumentException(
                'group_by smí být employee, component nebo period.',
            );
        }
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $where = $filter->where($supplierId);
        // `$keySelect` je zvlášť, protože u období se seskupuje podle data, ale
        // klíč musí zůstat celočíselný jako u ostatních skupin — prohlížeč má
        // pro všechny skupiny jeden tvar řádku.
        [$key, $keySelect, $label, $secondary, $order] = match ($groupBy) {
            'employee' => [
                'input.employee_id',
                'input.employee_id',
                'MIN(employee.full_name)',
                'GROUP_CONCAT(DISTINCT employment.code ORDER BY employment.code SEPARATOR ", ")',
                'label, group_key',
            ],
            'component' => [
                'input.component_id',
                'input.component_id',
                'MIN(component.name)',
                'MIN(component.code)',
                'secondary, group_key',
            ],
            // Nejnovější měsíc nahoře: historii vztahu čte člověk odzadu.
            'period' => [
                'input.period_start',
                'EXTRACT(YEAR_MONTH FROM MIN(input.period_start))',
                'DATE_FORMAT(MIN(input.period_start), "%Y-%m")',
                'NULL',
                'group_key DESC',
            ],
        };

        $count = $this->db->pdo()->prepare(
            'SELECT COUNT(DISTINCT ' . $key . ')
             ' . self::FILTER_FROM . '
              WHERE ' . $where['sql']
        );
        self::bindAll($count, $where['params']);
        $count->execute();
        $total = (int) $count->fetchColumn();

        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $keySelect . ' AS group_key,
                    ' . $label . ' AS label,
                    ' . $secondary . ' AS secondary,
                    COUNT(*) AS item_count,
                    COALESCE(SUM(input.status = "draft"), 0) AS draft_count,
                    COALESCE(SUM(input.amount_minor), 0) AS amount_minor
             ' . self::FILTER_FROM . '
              WHERE ' . $where['sql'] . '
              GROUP BY ' . $key . '
              ORDER BY ' . $order . '
              LIMIT ? OFFSET ?'
        );
        $position = self::bindAll($stmt, $where['params']);
        $stmt->bindValue($position++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($position, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach (PayrollTimeValue::rows($stmt->fetchAll(PDO::FETCH_ASSOC), 'payroll_input_groups') as $row) {
            $items[] = [
                'key' => (int) $row['group_key'],
                'label' => (string) $row['label'],
                'secondary' => $row['secondary'] === null ? null : (string) $row['secondary'],
                'count' => (int) $row['item_count'],
                'draft_count' => (int) $row['draft_count'],
                'amount_minor' => (int) $row['amount_minor'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Nabídka pro filtr: složky a importní dávky, které se v měsíci vyskytují.
     *
     * Počítá se nad celým měsícem (případně zúženým na vztah), ne nad aktuálním
     * filtrem — jinak by po výběru jedné složky zmizely ostatní a nešlo by
     * přidat druhou.
     *
     * Rozsah měsíců se sem musí propsat ze stejného důvodu: nabídka počítaná jen
     * z prvního měsíce by u historie vztahu zamlčela složky, které se objevily
     * později, a uživatel by podle nich neměl jak filtrovat.
     *
     * @return array{components:list<array{id:int,code:string,name:string,count:int}>,
     *   imports:list<array{id:int,source_name:string,created_at:string,count:int}>}
     */
    public function facets(
        int $supplierId,
        string $periodStart,
        ?int $employmentId = null,
        ?string $periodEnd = null,
    ): array {
        $period = $periodEnd === null
            ? 'input.period_start = ?'
            : 'input.period_start BETWEEN ? AND ?';
        $narrowing = $employmentId === null ? '' : ' AND input.employment_id = ?';
        $params = [$supplierId, $periodStart];
        if ($periodEnd !== null) {
            $params[] = $periodEnd;
        }
        if ($employmentId !== null) {
            $params[] = $employmentId;
        }
        $components = $this->db->pdo()->prepare(
            'SELECT component.id, component.code, component.name, COUNT(*) AS item_count
               FROM payroll_inputs input
               JOIN payroll_component_definitions component
                 ON component.supplier_id = input.supplier_id
                AND component.id = input.component_id
              WHERE input.supplier_id = ? AND ' . $period . '
                AND input.status <> "cancelled"' . $narrowing . '
              GROUP BY component.id, component.code, component.name
              ORDER BY component.code'
        );
        $components->execute($params);
        $imports = $this->db->pdo()->prepare(
            'SELECT batch.id, batch.source_name, batch.created_at, COUNT(*) AS item_count
               FROM payroll_inputs input
               JOIN payroll_input_imports batch
                 ON batch.supplier_id = input.supplier_id
                AND batch.id = input.import_id
              WHERE input.supplier_id = ? AND ' . $period . '
                AND input.status <> "cancelled"' . $narrowing . '
              GROUP BY batch.id, batch.source_name, batch.created_at
              ORDER BY batch.created_at DESC, batch.id DESC'
        );
        $imports->execute($params);

        return [
            'components' => array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'code' => (string) $row['code'],
                    'name' => (string) $row['name'],
                    'count' => (int) $row['item_count'],
                ],
                PayrollTimeValue::rows($components->fetchAll(PDO::FETCH_ASSOC), 'facet_components'),
            ),
            'imports' => array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'source_name' => (string) $row['source_name'],
                    'created_at' => (string) $row['created_at'],
                    'count' => (int) $row['item_count'],
                ],
                PayrollTimeValue::rows($imports->fetchAll(PDO::FETCH_ASSOC), 'facet_imports'),
            ),
        ];
    }

    /**
     * Jedna dávka exportu: TÝŽ filtr i řazení jako výpis, jen bez stropu
     * stránky. Export si ji volá po dávkách, ať se deset tisíc řádků nenačítá
     * do paměti naráz; `input.id` na konci řazení drží dávky stabilní.
     *
     * @return list<array<string,mixed>>
     */
    public function exportPage(
        int $supplierId,
        PayrollInputFilter $filter,
        int $limit,
        int $offset,
    ): array {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $where = $filter->where($supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT input.id, input.employee_id, input.row_version, input.amount_minor,
                    input.quantity_milliunits, input.status, input.source_kind,
                    input.import_id, input.external_id,
                    employee.full_name AS employee_name,
                    employment.code AS employment_code,
                    employment.relation_type,
                    component.code AS component_code,
                    component.name AS component_name,
                    component.component_kind,
                    batch.source_name AS import_name
             ' . self::FILTER_FROM . '
               LEFT JOIN payroll_input_imports batch
                 ON batch.supplier_id = input.supplier_id
                AND batch.id = input.import_id
              WHERE ' . $where['sql']
            . ' ORDER BY employee.full_name, employment.code, component.code, input.id
              LIMIT ? OFFSET ?'
        );
        $position = self::bindAll($stmt, $where['params']);
        $stmt->bindValue($position++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($position, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(
            self::cast(...),
            PayrollTimeValue::rows($stmt->fetchAll(PDO::FETCH_ASSOC), 'payroll_input_export'),
        );
    }

    /**
     * Čitelné názvy pro popis filtru v hlavičce exportu: místo `employee_id=8`
     * jméno, místo `component_id=5,7` kódy složek. Co ve firmě neexistuje,
     * se vrátí jako null a popis ukáže aspoň číslo.
     *
     * @return array{employee:?string,employment:?string,components:array<int,string>,import:?string}
     */
    public function exportFilterLabels(int $supplierId, PayrollInputFilter $filter): array
    {
        $pdo = $this->db->pdo();
        $employee = null;
        if ($filter->employeeId !== null) {
            $stmt = $pdo->prepare(
                'SELECT full_name FROM payroll_employees WHERE supplier_id = ? AND id = ?'
            );
            $stmt->execute([$supplierId, $filter->employeeId]);
            $value = $stmt->fetchColumn();
            $employee = $value === false ? null : (string) $value;
        }
        $employment = null;
        if ($filter->employmentId !== null) {
            $stmt = $pdo->prepare(
                'SELECT CONCAT(employee.full_name, " · ", employment.code)
                   FROM payroll_employments employment
                   JOIN payroll_employees employee
                     ON employee.supplier_id = employment.supplier_id
                    AND employee.id = employment.employee_id
                  WHERE employment.supplier_id = ? AND employment.id = ?'
            );
            $stmt->execute([$supplierId, $filter->employmentId]);
            $value = $stmt->fetchColumn();
            $employment = $value === false ? null : (string) $value;
        }
        $components = [];
        if ($filter->componentIds !== []) {
            $stmt = $pdo->prepare(
                'SELECT id, code, name FROM payroll_component_definitions
                  WHERE supplier_id = ? AND id IN ('
                . implode(', ', array_fill(0, count($filter->componentIds), '?')) . ')'
            );
            $stmt->execute([$supplierId, ...$filter->componentIds]);
            foreach (PayrollTimeValue::rows($stmt->fetchAll(PDO::FETCH_ASSOC), 'export_components') as $row) {
                $components[(int) $row['id']] = $row['code'] . ' ' . $row['name'];
            }
        }
        $import = null;
        if ($filter->importId !== null) {
            $stmt = $pdo->prepare(
                'SELECT source_name FROM payroll_input_imports WHERE supplier_id = ? AND id = ?'
            );
            $stmt->execute([$supplierId, $filter->importId]);
            $value = $stmt->fetchColumn();
            $import = $value === false ? null : (string) $value;
        }

        return [
            'employee' => $employee,
            'employment' => $employment,
            'components' => $components,
            'import' => $import,
        ];
    }

    /** Spojení, nad kterými stojí WHERE z {@see PayrollInputFilter::where()}. */
    private const FILTER_FROM = 'FROM payroll_inputs input
               JOIN payroll_employees employee
                 ON employee.supplier_id = input.supplier_id
                AND employee.id = input.employee_id
               JOIN payroll_employments employment
                 ON employment.supplier_id = input.supplier_id
                AND employment.id = input.employment_id
               JOIN payroll_component_definitions component
                 ON component.supplier_id = input.supplier_id
                AND component.id = input.component_id';

    /**
     * @param list<int|string> $params
     * @return int další volná pozice
     */
    private static function bindAll(\PDOStatement $stmt, array $params): int
    {
        $position = 1;
        foreach ($params as $param) {
            $stmt->bindValue(
                $position++,
                $param,
                is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR,
            );
        }

        return $position;
    }

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT input.*, employee.full_name AS employee_name,
                    employment.code AS employment_code,
                    employment.relation_type,
                    component.code AS component_code,
                    component.name AS component_name,
                    component.component_kind,
                    component.value_kind
               FROM payroll_inputs input
               JOIN payroll_employees employee
                 ON employee.supplier_id = input.supplier_id
                AND employee.id = input.employee_id
               JOIN payroll_employments employment
                 ON employment.supplier_id = input.supplier_id
                AND employment.id = input.employment_id
               JOIN payroll_component_definitions component
                 ON component.supplier_id = input.supplier_id
                AND component.id = input.component_id
              WHERE input.supplier_id = ? AND input.id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false
            ? null
            : self::cast(PayrollTimeValue::row($row, 'payroll_input'));
    }

    /**
     * Původ vstupu tak, jak je uložený — `find()` otisk podkladu záměrně
     * nevrací, takže se čte zvlášť.
     *
     * @return array{source_kind:string,external_id:?string,
     *   source_snapshot_json:?string,source_snapshot_hash:?string}
     */
    private function sourceOrigin(int $supplierId, int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT source_kind, external_id,
                    source_snapshot_json, source_snapshot_hash
               FROM payroll_inputs
              WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException('Mzdový vstup se nepodařilo načíst.');
        }

        return [
            'source_kind' => (string) $row['source_kind'],
            'external_id' => $row['external_id'] === null
                ? null
                : (string) $row['external_id'],
            'source_snapshot_json' => $row['source_snapshot_json'] === null
                ? null
                : (string) $row['source_snapshot_json'],
            'source_snapshot_hash' => $row['source_snapshot_hash'] === null
                ? null
                : (string) $row['source_snapshot_hash'],
        ];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function create(int $supplierId, array $data, ?int $userId, bool $sourceAlreadyGuarded = false): array
    {
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) $pdo->beginTransaction();
        try {
            if (!$sourceAlreadyGuarded) (new PayrollHourlyWageCollisionGuard($this->db))->externalInputs($supplierId, (string) $data['period_start'], [$data]);
            $result = $this->createUnchecked($supplierId, $data, $userId);
            if ($owns) $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($owns && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function createUnchecked(int $supplierId, array $data, ?int $userId): array
    {
        $this->assertValidReferences($supplierId, $data);
        try {
            $stmt = $this->db->pdo()->prepare(
                'INSERT INTO payroll_inputs
                    (supplier_id, employee_id, employment_id, component_id,
                     period_start, source_period_start, amount_minor,
                     quantity_milliunits, source_kind, external_id,
                     source_snapshot_json, source_snapshot_hash, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $supplierId,
                $data['employee_id'],
                $data['employment_id'],
                $data['component_id'],
                $data['period_start'],
                $data['source_period_start'],
                $data['amount_minor'],
                $data['quantity_milliunits'],
                $data['source_kind'],
                $data['external_id'],
                $data['source_snapshot_json'] ?? null,
                $data['source_snapshot_hash'] ?? null,
                $userId,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new \InvalidArgumentException(
                    'Externí mzdový vstup už byl pro tento vztah a měsíc importován.',
                    previous: $e,
                );
            }
            throw $e;
        }

        return $this->find($supplierId, (int) $this->db->pdo()->lastInsertId())
            ?? throw new \RuntimeException('Mzdový vstup se nepodařilo načíst.');
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    public function update(
        int $supplierId,
        int $id,
        array $data,
        int $expectedVersion,
        bool $sourceAlreadyGuarded = false,
    ): ?array {
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) $pdo->beginTransaction();
        try {
            if (!$sourceAlreadyGuarded) (new PayrollHourlyWageCollisionGuard($this->db))->externalInputs($supplierId, (string) $data['period_start'], [$data]);
            $result = $this->updateUnchecked($supplierId, $id, $data, $expectedVersion);
            if ($owns) $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($owns && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string,mixed> $data @return array<string,mixed>|null */
    private function updateUnchecked(int $supplierId, int $id, array $data, int $expectedVersion): ?array
    {
        $this->assertValidReferences($supplierId, $data);
        $current = $this->find($supplierId, $id);
        if ($current === null) {
            return null;
        }
        if ($current['status'] !== 'draft') {
            throw new \DomainException('Upravit lze jen rozpracovaný mzdový vstup.');
        }
        $currentVersion = PayrollTimeValue::int(
            $current['row_version'] ?? null,
            'row_version',
        );
        if ($currentVersion !== $expectedVersion) {
            throw new PayrollInputConflictException($currentVersion);
        }
        /*
         * Původ vstupu (odkud se vzal a jaký podklad na to má) se úpravou
         * částky nemění — patří k němu. Validátor formuláře ho ale nezná
         * a dosazoval `manual` + prázdný snímek, což u konceptu z importu nebo
         * z pravidelné složky porušilo databázový CHECK a vrátilo neošetřenou
         * pětistovku bez hlášky. Držíme proto hodnoty z uloženého řádku.
         */
        $origin = $this->sourceOrigin($supplierId, $id);
        $sourceKind = $origin['source_kind'];
        $sourceSnapshotJson = $origin['source_snapshot_json'];
        $sourceSnapshotHash = $origin['source_snapshot_hash'];
        $externalId = $sourceKind === 'manual'
            ? $data['external_id']
            : $origin['external_id'];
        try {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE payroll_inputs
                    SET employee_id = ?, employment_id = ?, component_id = ?,
                        period_start = ?, source_period_start = ?, amount_minor = ?,
                        quantity_milliunits = ?, source_kind = ?, external_id = ?,
                        source_snapshot_json = ?, source_snapshot_hash = ?,
                        row_version = row_version + 1
                  WHERE supplier_id = ? AND id = ? AND row_version = ?
                    AND status = "draft"'
            );
            $stmt->execute([
                $data['employee_id'],
                $data['employment_id'],
                $data['component_id'],
                $data['period_start'],
                $data['source_period_start'],
                $data['amount_minor'],
                $data['quantity_milliunits'],
                $sourceKind,
                $externalId,
                $sourceSnapshotJson,
                $sourceSnapshotHash,
                $supplierId,
                $id,
                $expectedVersion,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new \InvalidArgumentException(
                    'Externí mzdový vstup už byl pro tento vztah a měsíc importován.',
                    previous: $e,
                );
            }
            if ((string) $e->getCode() === 'HY000'
                && (int) ($e->errorInfo[1] ?? 0) === 3819
            ) {
                throw new \InvalidArgumentException(
                    'Úpravu odmítlo pravidlo integrity mzdového vstupu. Zkuste '
                    . 'vstup místo úpravy zrušit a zadat znovu.',
                    previous: $e,
                );
            }
            throw $e;
        }
        if ($stmt->rowCount() !== 1) {
            $latest = $this->find($supplierId, $id);
            throw new PayrollInputConflictException(
                $latest === null
                    ? $expectedVersion
                    : PayrollTimeValue::int(
                        $latest['row_version'] ?? null,
                        'row_version',
                    ),
            );
        }
        return $this->find($supplierId, $id);
    }

    /** @return array<string,mixed>|null */
    public function approve(
        int $supplierId,
        int $id,
        int $expectedVersion,
        ?int $userId,
    ): ?array {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT input.id AS input_id,
                        input.row_version AS input_row_version,
                        input.status AS input_status,
                        input.employee_id,
                        input.component_id,
                        input.amount_minor, input.quantity_milliunits,
                        input.period_start,
                        component.code,
                        component.name,
                        component.component_kind,
                        component.value_kind,
                        component.frequency_kind,
                        component.tax_treatment,
                        component.social_participation_treatment,
                        component.social_treatment,
                        component.health_participation_treatment,
                        component.health_treatment,
                        component.average_earning_treatment,
                        component.enforcement_treatment,
                        component.jmhz_treatment,
                        component.statistics_treatment,
                        component.accounting_debit_code,
                        component.accounting_credit_code,
                        component.annual_limit_minor,
                        component.exemption_basket,
                        component.exemption_basis,
                        component.valid_from,
                        component.valid_to,
                        component.row_version AS component_row_version
                   FROM payroll_inputs input
                   JOIN payroll_component_definitions component
                     ON component.supplier_id = input.supplier_id
                    AND component.id = input.component_id
                  WHERE input.supplier_id = ? AND input.id = ?
                  FOR UPDATE'
            );
            $stmt->execute([$supplierId, $id]);
            $raw = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($raw === false) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return null;
            }
            $row = PayrollTimeValue::row($raw, 'payroll_input_approval');
            $currentVersion = PayrollTimeValue::int(
                $row['input_row_version'] ?? null,
                'input_row_version',
            );
            if ($currentVersion !== $expectedVersion) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if (PayrollTimeValue::string(
                $row['input_status'] ?? null,
                'input_status',
            ) !== 'draft') {
                throw new PayrollInputApprovalException(
                    'input_state_conflict',
                    'Schválit lze jen rozpracovaný mzdový vstup.',
                );
            }

            $employeeId = PayrollTimeValue::int($row['employee_id'] ?? null, 'employee_id');
            $plan = $this->approvalPlan(
                $pdo,
                $supplierId,
                $row,
                $employeeId,
                PayrollTimeValue::int($row['amount_minor'] ?? null, 'amount_minor'),
                PayrollTimeValue::string($row['period_start'] ?? null, 'period_start'),
                $row['quantity_milliunits'] === null ? null : (int) $row['quantity_milliunits'],
            );

            $update = $pdo->prepare(
                'UPDATE payroll_inputs
                    SET status = "approved",
                        component_snapshot_json = ?,
                        component_snapshot_hash = ?,
                        benefit_basket = ?,
                        benefit_exempt_minor = ?,
                        benefit_taxable_minor = ?,
                        benefit_allocation_json = ?,
                        approved_by = ?,
                        approved_at = NOW(),
                        row_version = row_version + 1
                  WHERE supplier_id = ? AND id = ? AND row_version = ?
                    AND status = "draft"'
            );
            $update->execute([
                ...$plan['columns'],
                $userId,
                $supplierId,
                $id,
                $expectedVersion,
            ]);
            if ($update->rowCount() !== 1) {
                throw new PayrollInputConflictException($currentVersion);
            }
            $this->recordBenefitAccumulator(
                $pdo,
                $supplierId,
                $id,
                $employeeId,
                PayrollTimeValue::int($row['component_id'] ?? null, 'component_id'),
                PayrollTimeValue::string($row['period_start'] ?? null, 'period_start'),
                PayrollTimeValue::int($row['amount_minor'] ?? null, 'amount_minor'),
                $plan,
            );
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
            throw $e;
        }

        return $this->find($supplierId, $id);
    }

    /**
     * Založí mzdový vstup rovnou schválený — JEDNÍM zápisem.
     *
     * ── Proč jedním ────────────────────────────────────────────────────────────
     * Založit koncept a hned ho schválit druhým příkazem znamená DVA bumpy
     * `row_version`. Prohlížeč přitom dostane zpátky verzi, se kterou příště
     * přijde na uložení, takže každá druhá editace téhož pole skončila na 409
     * „Mzdový vstup mezitím změnil jiný uživatel." — což byla nepravda, změnil
     * ho tentýž požadavek. Při 500 zaměstnancích × 3 pole to bylo navíc 1 500
     * zbytečných bumpů verzí na jedno uložení.
     *
     * Zmrazený snímek definice složky ani jeho SHA-256 se tím nemění: počítá je
     * táž cesta jako u samostatného schválení ({@see approvalPlan()}) a
     * odpovídají definici v okamžiku schválení. Jen se zapíšou v témže INSERTu.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function createApproved(int $supplierId, array $data, ?int $userId, bool $sourceAlreadyGuarded = false, bool $internalStandby = false, bool $internalTermination = false): array
    {
        $this->assertValidReferences($supplierId, $data, $internalStandby, $internalTermination);
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (!$sourceAlreadyGuarded) (new PayrollHourlyWageCollisionGuard($this->db))->externalInputs($supplierId, (string) $data['period_start'], [$data]);
            $employeeId = PayrollTimeValue::int($data['employee_id'] ?? null, 'employee_id');
            $componentId = PayrollTimeValue::int($data['component_id'] ?? null, 'component_id');
            $amountMinor = PayrollTimeValue::int($data['amount_minor'] ?? null, 'amount_minor');
            $periodStart = PayrollTimeValue::string(
                $data['period_start'] ?? null,
                'period_start',
            );
            $plan = $this->approvalPlan(
                $pdo,
                $supplierId,
                $this->componentDefinitionRow($pdo, $supplierId, $componentId),
                $employeeId,
                $amountMinor,
                $periodStart,
                ($data['quantity_milliunits'] ?? null) === null ? null : (int) $data['quantity_milliunits'],
            );
            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO payroll_inputs
                        (supplier_id, employee_id, employment_id, component_id,
                         period_start, source_period_start, amount_minor,
                         quantity_milliunits, source_kind, external_id,
                         source_snapshot_json, source_snapshot_hash, created_by,
                         status, component_snapshot_json, component_snapshot_hash,
                         benefit_basket, benefit_exempt_minor, benefit_taxable_minor,
                         benefit_allocation_json, approved_by, approved_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                             "approved", ?, ?, ?, ?, ?, ?, ?, NOW())'
                );
                $stmt->execute([
                    $supplierId,
                    $data['employee_id'],
                    $data['employment_id'],
                    $data['component_id'],
                    $data['period_start'],
                    $data['source_period_start'],
                    $data['amount_minor'],
                    $data['quantity_milliunits'],
                    $data['source_kind'],
                    $data['external_id'],
                    $data['source_snapshot_json'] ?? null,
                    $data['source_snapshot_hash'] ?? null,
                    $userId,
                    ...$plan['columns'],
                    $userId,
                ]);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    throw new \InvalidArgumentException(
                        'Externí mzdový vstup už byl pro tento vztah a měsíc importován.',
                        previous: $e,
                    );
                }
                throw $e;
            }
            $id = (int) $pdo->lastInsertId();
            $this->recordBenefitAccumulator(
                $pdo,
                $supplierId,
                $id,
                $employeeId,
                $componentId,
                $periodStart,
                $amountMinor,
                $plan,
            );
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->find($supplierId, $id)
            ?? throw new \RuntimeException('Mzdový vstup se nepodařilo načíst.');
    }

    /**
     * Interní hromadný zápis chráněných výsledků hodinové mzdy. Volající drží
     * v jedné transakci zámky vztahů a vlastní nároky za příslušné období.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,int> externí identifikátor => id vstupu
     */
    public function createApprovedHourlyBatch(int $supplierId, string $periodStart, array $rows, ?int $userId): array
    {
        if ($rows === []) return [];
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) throw new \LogicException('Hodinové mzdové vstupy vyžadují transakci.');
        $codes = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['component_code'], $rows)));
        foreach ($codes as $code) {
            if (!in_array($code, \MyInvoice\Service\Payroll\PayrollHourlyWageComponents::GENERATED, true)) throw new \InvalidArgumentException('Neznámá složka hodinového výpočtu.');
        }
        $codeIn = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $pdo->prepare("SELECT *, id AS component_id, row_version AS component_row_version FROM payroll_component_definitions WHERE supplier_id = ? AND code IN ($codeIn) AND is_active = 1 AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?) ORDER BY code, valid_from DESC FOR UPDATE");
        $stmt->execute([$supplierId, ...$codes, $periodStart, $periodStart]);
        $components = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $code = (string) $row['code'];
            if (isset($components[$code])) throw new \InvalidArgumentException('Mzdová složka nemá jednoznačnou účinnou verzi.');
            if (!\MyInvoice\Service\Payroll\PayrollHourlyWageComponents::isUsableDefinition($row)) {
                throw new \InvalidArgumentException('Chráněná složka hodinové mzdy nemá platnou klasifikaci.');
            }
            $components[$code] = $row;
        }
        $values = [];
        $params = [];
        $externalIds = [];
        $employmentIds = [];
        foreach ($rows as $row) {
            $code = (string) ($row['component_code'] ?? '');
            if (!isset($components[$code]) || !in_array($code, \MyInvoice\Service\Payroll\PayrollHourlyWageComponents::GENERATED, true)) {
                throw new \InvalidArgumentException('Chybí chráněná mzdová složka pro hodinový výpočet.');
            }
            $component = $components[$code];
            $plan = $this->approvalPlan($pdo, $supplierId, $component, (int) $row['employee_id'], (int) $row['amount_minor'], $periodStart);
            $snapshot = (string) $row['source_snapshot_json'];
            $external = (string) $row['external_id'];
            $externalIds[] = 'time:' . $external;
            $employmentIds[(int) $row['employment_id']] = true;
            $values[] = '(?, ?, ?, ?, ?, ?, ?, NULL, "time", ?, ?, ?, ?, "approved", ?, ?, ?, ?, ?, ?, ?, NOW())';
            array_push($params, $supplierId, $row['employee_id'], $row['employment_id'], $component['component_id'],
                $periodStart, $row['source_period_start'], $row['amount_minor'], $external, $snapshot,
                hash('sha256', $snapshot, true), $userId);
            array_push($params, ...$plan['columns']);
            $params[] = $userId;
        }
        $pdo->prepare('INSERT INTO payroll_inputs (supplier_id, employee_id, employment_id, component_id, period_start, source_period_start, amount_minor, quantity_milliunits, source_kind, external_id, source_snapshot_json, source_snapshot_hash, created_by, status, component_snapshot_json, component_snapshot_hash, benefit_basket, benefit_exempt_minor, benefit_taxable_minor, benefit_allocation_json, approved_by, approved_at) VALUES ' . implode(',', $values))->execute($params);
        $employeeIn = implode(',', array_fill(0, count($employmentIds), '?'));
        $externalIn = implode(',', array_fill(0, count($externalIds), '?'));
        $select = $pdo->prepare("SELECT id, external_id FROM payroll_inputs FORCE INDEX (uq_payroll_input_external) WHERE supplier_id = ? AND employment_id IN ($employeeIn) AND period_start = ? AND external_dedupe_key IN ($externalIn)");
        $select->execute([$supplierId, ...array_keys($employmentIds), $periodStart, ...$externalIds]);
        $ids = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $item) $ids[(string) $item['external_id']] = (int) $item['id'];
        if (count($ids) !== count($rows)) throw new \RuntimeException('Vložené hodinové mzdové vstupy se nepodařilo jednoznačně načíst.');
        return $ids;
    }

    /**
     * Přepíše mzdový vstup a schválí ho — opět JEDNÍM zápisem, jeden bump verze.
     *
     * Bere koncept i vlastní dosud nezamčený schválený vstup. Vracet schválený
     * vstup nejdřív do konceptu a teprve pak ho přepsat by byly tři zápisy a
     * tři bumpy verze; kontroly, kvůli kterým to vracení existovalo, se dělají
     * pořád — jen dřív, jako podmínka, a bez mezistavu.
     *
     * Benefit se sem nepustí: schválením vznikl akumulátor čerpající roční koš
     * § 6 odst. 9 ZDP a ten uvolňuje výhradně {@see reverseBenefit()}.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    public function updateApproved(
        int $supplierId,
        int $id,
        array $data,
        int $expectedVersion,
        ?int $userId,
        bool $sourceAlreadyGuarded = false,
    ): ?array {
        $this->assertValidReferences($supplierId, $data);
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (!$sourceAlreadyGuarded) (new PayrollHourlyWageCollisionGuard($this->db))->externalInputs($supplierId, (string) $data['period_start'], [$data]);
            $stmt = $pdo->prepare(
                'SELECT id, status, row_version, period_start
                   FROM payroll_inputs
                  WHERE supplier_id = ? AND id = ?
                  FOR UPDATE'
            );
            $stmt->execute([$supplierId, $id]);
            $raw = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($raw === false) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return null;
            }
            $current = PayrollTimeValue::row($raw, 'payroll_input_update_approved');
            $status = PayrollTimeValue::string($current['status'] ?? null, 'status');
            $currentVersion = PayrollTimeValue::int(
                $current['row_version'] ?? null,
                'row_version',
            );
            if (!in_array($status, ['draft', 'approved'], true)) {
                throw new \DomainException(PayrollInputLockGuidance::message(
                    $pdo,
                    $supplierId,
                    $status,
                    PayrollTimeValue::string($current['period_start'] ?? null, 'period_start'),
                    'přepsat',
                ));
            }
            if ($currentVersion !== $expectedVersion) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($status === 'approved') {
                // Tytéž zábrany, které hlídají rušení konceptu: vstup zmrazený
                // v revizi běhu, navázaný na vyúčtování cesty nebo na řádek
                // importu se přepsat nesmí.
                if ($this->hasActiveBenefit($pdo, $supplierId, $id)) {
                    throw new \DomainException(
                        'Schválený benefit čerpá roční koš osvobození; opravit ho lze '
                        . 'jen stornem v měsíčních vstupech.',
                    );
                }
                $this->assertNoMovement(
                    $pdo,
                    $supplierId,
                    $id,
                    PayrollTimeValue::string(
                        $current['period_start'] ?? null,
                        'period_start',
                    ),
                );
            }

            $employeeId = PayrollTimeValue::int($data['employee_id'] ?? null, 'employee_id');
            $componentId = PayrollTimeValue::int($data['component_id'] ?? null, 'component_id');
            $amountMinor = PayrollTimeValue::int($data['amount_minor'] ?? null, 'amount_minor');
            $periodStart = PayrollTimeValue::string(
                $data['period_start'] ?? null,
                'period_start',
            );
            $plan = $this->approvalPlan(
                $pdo,
                $supplierId,
                $this->componentDefinitionRow($pdo, $supplierId, $componentId),
                $employeeId,
                $amountMinor,
                $periodStart,
                ($data['quantity_milliunits'] ?? null) === null ? null : (int) $data['quantity_milliunits'],
            );
            try {
                $update = $pdo->prepare(
                    'UPDATE payroll_inputs
                        SET employee_id = ?, employment_id = ?, component_id = ?,
                            period_start = ?, source_period_start = ?, amount_minor = ?,
                            quantity_milliunits = ?, source_kind = ?, external_id = ?,
                            source_snapshot_json = ?, source_snapshot_hash = ?,
                            status = "approved",
                            component_snapshot_json = ?,
                            component_snapshot_hash = ?,
                            benefit_basket = ?,
                            benefit_exempt_minor = ?,
                            benefit_taxable_minor = ?,
                            benefit_allocation_json = ?,
                            approved_by = ?,
                            approved_at = NOW(),
                            row_version = row_version + 1
                      WHERE supplier_id = ? AND id = ? AND row_version = ?
                        AND status IN ("draft", "approved")'
                );
                $update->execute([
                    $data['employee_id'],
                    $data['employment_id'],
                    $data['component_id'],
                    $data['period_start'],
                    $data['source_period_start'],
                    $data['amount_minor'],
                    $data['quantity_milliunits'],
                    $data['source_kind'],
                    $data['external_id'],
                    $data['source_snapshot_json'] ?? null,
                    $data['source_snapshot_hash'] ?? null,
                    ...$plan['columns'],
                    $userId,
                    $supplierId,
                    $id,
                    $expectedVersion,
                ]);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    throw new \InvalidArgumentException(
                        'Externí mzdový vstup už byl pro tento vztah a měsíc importován.',
                        previous: $e,
                    );
                }
                throw $e;
            }
            if ($update->rowCount() !== 1) {
                throw new PayrollInputConflictException($currentVersion);
            }
            $this->recordBenefitAccumulator(
                $pdo,
                $supplierId,
                $id,
                $employeeId,
                $componentId,
                $periodStart,
                $amountMinor,
                $plan,
            );
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->find($supplierId, $id);
    }

    /**
     * Definice mzdové složky v podobě, ze které umí továrna sestavit snapshot.
     *
     * Tvar sloupců je záměrně TENTÝŽ jako v dotazu {@see approve()} — snapshot
     * se z něj počítá stejně, ať se schvaluje samostatně, nebo rovnou při
     * zadání. Rozejít se ty dvě cesty nesmějí: hash by přestal odpovídat.
     *
     * @return array<string,mixed>
     */
    private function componentDefinitionRow(
        PDO $pdo,
        int $supplierId,
        int $componentId,
    ): array {
        $stmt = $pdo->prepare(
            'SELECT id AS component_id,
                    code,
                    name,
                    component_kind,
                    value_kind,
                    frequency_kind,
                    tax_treatment,
                    social_participation_treatment,
                    social_treatment,
                    health_participation_treatment,
                    health_treatment,
                    average_earning_treatment,
                    enforcement_treatment,
                    jmhz_treatment,
                    statistics_treatment,
                    accounting_debit_code,
                    accounting_credit_code,
                    annual_limit_minor,
                    exemption_basket,
                    exemption_basis,
                    valid_from,
                    valid_to,
                    row_version AS component_row_version
               FROM payroll_component_definitions
              WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $componentId]);
        $raw = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($raw === false) {
            throw new \InvalidArgumentException('Mzdová složka nepatří této firmě.');
        }

        return PayrollTimeValue::row($raw, 'payroll_component_definition');
    }

    /**
     * Vše, co schválení zapisuje do řádku — spočítané, ale ještě nezapsané.
     *
     * Oddělením od samotného zápisu může tytéž hodnoty použít i INSERT, který
     * vstup rovnou zakládá schválený. `columns` jsou parametry v pořadí
     * `component_snapshot_json, component_snapshot_hash, benefit_basket,
     * benefit_exempt_minor, benefit_taxable_minor, benefit_allocation_json`.
     *
     * @param array<string,mixed> $componentRow
     * @return array{columns:list<mixed>,is_benefit:bool}
     */
    private function approvalPlan(
        PDO $pdo,
        int $supplierId,
        array $componentRow,
        int $employeeId,
        int $amountMinor,
        string $periodStart,
        ?int $quantityMilliunits = null,
    ): array {
        $definition = $this->definitionFactory->fromArray($componentRow);
        try {
            $definition->impact(new \MyInvoice\Service\Payroll\Calculation\Money(
                $amountMinor,
            ));
        } catch (\DomainException $e) {
            throw new PayrollInputApprovalException(
                'input_requires_manual_review',
                $e->getMessage(),
            );
        }
        $componentId = PayrollTimeValue::int(
            $componentRow['component_id'] ?? null,
            'component_id',
        );
        $taxYear = (int) substr($periodStart, 0, 4);
        $split = null;
        $entitlement = null;
        if ($definition->annualLimitMinor !== null
            || $definition->exemptionBasket !== null
        ) {
            $this->lockEmployee($pdo, $supplierId, $employeeId);
        }
        // Vlastní strop zaměstnavatele. NENÍ to daňová hranice: zákon
        // poskytnutí nad limit nezakazuje, jen ho zdaňuje. Zůstává proto
        // tvrdou zábranou schválení a hlídá se dál per složka.
        if ($definition->annualLimitMinor !== null) {
            $used = $this->annualBenefitTotal(
                $supplierId,
                $employeeId,
                $componentId,
                $taxYear,
            );
            if ($used + max(0, $amountMinor) > $definition->annualLimitMinor) {
                throw new PayrollInputApprovalException(
                    'benefit_limit_exceeded',
                    'Schválením by byl překročen roční limit benefitu.',
                );
            }
        }
        // Zákonný koš podle § 6 odst. 9 ZDP. Neblokuje: nadlimitní část je
        // běžný zdanitelný příjem a rozpad se zmrazí na vstupu, aby ho
        // výpočet běhu nemusel dopočítávat z historie schvalování.
        //
        // Výjimka je jediná a je fail-closed: u příspěvku na stravování stojí
        // strop na POČTU SMĚN S NÁROKEM, a ten se bez uzavřené docházky
        // odhadovat nesmí — jinak by se osvobodila i nadlimitní část.
        if ($definition->exemptionBasket !== null) {
            $entitlements = 0;
            try {
                if ($definition->exemptionBasket->scalesWithShifts()) {
                    $entitlement = $this->mealEvidence->forPeriod(
                        $supplierId,
                        $employeeId,
                        $periodStart,
                    );
                    if (!$entitlement->complete) {
                        throw new PayrollInputApprovalException(
                            'meal_shift_evidence_incomplete',
                            'Osvobozený příspěvek na stravování je podle § 6 odst. 9 '
                            . 'písm. b) ZDP limitovaný za jednu směnu. Chybí podklad '
                            . 'o odpracovaných směnách: '
                            . implode(', ', $entitlement->missing)
                            . '. Uzavřete docházku období a schvalte vstup znovu.',
                        );
                    }
                    $entitlements = $entitlement->allocationCount($quantityMilliunits, $amountMinor);
                }
                $split = $this->basketSplit(
                    $supplierId,
                    $employeeId,
                    $definition->exemptionBasket,
                    $periodStart,
                    $amountMinor,
                    $entitlements,
                );
            } catch (PayrollMealAllocationException $e) {
                throw new PayrollInputApprovalException('meal_allocation_unverified', $e->getMessage());
            } catch (\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException $e) {
                /*
                 * Stravné na nový rok ještě nevyšlo, takže osvobozenou část
                 * příspěvku na stravování (§ 6 odst. 9 písm. b) ZDP) nelze
                 * určit. Bezpečná cesta: celé plnění se zdaní a pojistí jako
                 * mzda (nic se neosvobodí bez doloženého limitu) s poznámkou
                 * v rozpadu; po vyhlášení se osvobozená část dorovná opravou.
                 */
                if ($this->baskets->limitAwaitsPublication($definition->exemptionBasket, $periodStart)) {
                    $taxed = $this->baskets->splitWithLimit($definition->exemptionBasket, 0, 0, $amountMinor);
                    $split = new \MyInvoice\Service\Payroll\Component\PayrollBenefitBasketSplit(
                        basket: $taxed->basket,
                        limitMinor: null,
                        usedBeforeMinor: 0,
                        amountMinor: $taxed->amountMinor,
                        exemptMinor: 0,
                        taxableMinor: $taxed->amountMinor,
                        shiftEntitlements: $entitlement?->count(),
                        allocation: [
                            'exemption_deferred' => 'limit_awaits_publication',
                            'note' => 'Limit osvobození za směnu (stravné MPSV) pro rok '
                                . substr($periodStart, 0, 4) . ' ještě nebyl vyhlášen. Plnění je celé'
                                . ' zdaněno a pojištěno jako mzda; osvobozenou část dorovnejte'
                                . ' opravou po vyhlášení vyhlášky.',
                        ],
                    );
                } else {
                throw new PayrollInputApprovalException(
                    'benefit_basket_limit_unavailable',
                    'Limit koše osvobození není pro rozhodné období k dispozici, '
                    . 'rozpad plnění proto nelze určit: ' . $e->getMessage(),
                );
                }
            }
        }
        $snapshot = [
            ...$definition->snapshot(),
            'component_id' => $componentId,
            'component_row_version' => PayrollTimeValue::int(
                $componentRow['component_row_version'] ?? null,
                'component_row_version',
            ),
            'valid_from' => PayrollTimeValue::string(
                $componentRow['valid_from'] ?? null,
                'valid_from',
            ),
            'valid_to' => $componentRow['valid_to'] === null
                ? null
                : PayrollTimeValue::string($componentRow['valid_to'], 'valid_to'),
        ];
        $json = CanonicalJson::encode($snapshot);
        $benefitAllocation = $split?->allocation;
        if ($benefitAllocation !== null && $entitlement !== null) {
            $benefitAllocation = [
                ...$benefitAllocation,
                'entitlement_basis' => $entitlement->basis,
                'entitlement_snapshot' => $entitlement->jsonSerialize(),
            ];
        }

        return [
            'columns' => [
                $json,
                hash('sha256', $json, true),
                $split?->basket->value,
                $split?->exemptMinor,
                $split?->taxableMinor,
                $benefitAllocation === null
                    ? null
                    : CanonicalJson::encode($benefitAllocation),
            ],
            // Spropitné benefitem není, ale jeho měsíční koš se čerpá stejným
            // akumulátorem jako koše benefitů.
            'is_benefit' => $definition->kind->isBenefit()
                || $definition->exemptionBasket === PayrollBenefitExemptionBasket::FoodServiceTips,
        ];
    }

    /**
     * Rozpad plnění proti zákonnému koši, jak by se zmrazil při schválení.
     *
     * Jediná cesta pro schválení i náhled vstupu. Koš spropitného
     * (§ 6 odst. 9 písm. g) ZDP) bere strop z evidence tržeb firmy, ostatní koše
     * z rulesetu.
     *
     * @throws \MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException limit nelze určit
     */
    public function basketSplit(
        int $supplierId,
        int $employeeId,
        PayrollBenefitExemptionBasket $basket,
        string $periodStart,
        int $amountMinor,
        int $shiftEntitlements = 0,
    ): PayrollBenefitBasketSplit {
        $used = $this->basketTotal(
            $supplierId,
            $employeeId,
            $basket,
            (int) substr($periodStart, 0, 4),
            $periodStart,
        );
        if ($basket->limitFromCompanyEvidence()) {
            return $this->baskets->splitWithLimit(
                $basket,
                $this->tips->limitMinor($supplierId, $employeeId, $periodStart),
                $used,
                $amountMinor,
            );
        }

        return $this->baskets->split(
            $basket,
            $periodStart,
            $used,
            $amountMinor,
            $shiftEntitlements,
            $basket->scalesWithShifts()
                ? $this->mealBasketEntitlements($supplierId, $employeeId, $basket, $periodStart)
                : null,
        );
    }

    /**
     * Roční akumulátor čerpání koše osvobození. `INSERT IGNORE` drží
     * idempotenci: druhé schválení téhož vstupu koš nečerpá podruhé.
     *
     * @param array{columns:list<mixed>,is_benefit:bool} $plan
     */
    private function recordBenefitAccumulator(
        PDO $pdo,
        int $supplierId,
        int $inputId,
        int $employeeId,
        int $componentId,
        string $periodStart,
        int $amountMinor,
        array $plan,
    ): void {
        if (!$plan['is_benefit']) {
            return;
        }
        $pdo->prepare(
            'INSERT IGNORE INTO payroll_benefit_accumulators
                (supplier_id, employee_id, component_id, input_id,
                 tax_year, amount_minor)
             VALUES (?, ?, ?, ?, YEAR(?), ?)'
        )->execute([
            $supplierId,
            $employeeId,
            $componentId,
            $inputId,
            $periodStart,
            $amountMinor,
        ]);
    }

    /**
     * Hromadné schválení mzdových vstupů.
     *
     * Pojistka k tomu, že se vstup schvaluje rovnou při zadání
     * ({@see \MyInvoice\Repository\Payroll\PayrollQuickInputRepository::save()}):
     * vstupy, které vznikly dřív nebo je zadal někdo bez práva `payroll.approve`,
     * by se jinak musely odklikat po jednom. Při 500 zaměstnancích je to tisíc
     * kliků a mzdový běh drží blokátor `draft_inputs_present`.
     *
     * Verze si dávka zjišťuje sama — prohlížeč seznam verzí nemá a posílat ho
     * jen kvůli tomu by hromadné schválení zase rozbilo na jednotlivé kusy.
     * Optimistický zámek tím nemizí: schvaluje se přesně to, co je v tu chvíli
     * ve stavu `draft`, a přepis cizí změny nehrozí — schválení částku nemění.
     *
     * Idempotentní: už schválený nebo uzamčený vstup se hlásí jako přeskočený,
     * ne jako chyba. Opakované odeslání téže dávky tedy nic nerozbije.
     *
     * Transakční s výhradou: celá dávka běží v jedné transakci, ale jeden
     * neschvalitelný vstup (překročený limit benefitu, chybějící docházka)
     * nesmí shodit zbytek. Takový vstup se vrátí na savepoint a jde do `failed`.
     *
     * @param list<int> $ids
     * @return array{
     *   approved:list<int>,
     *   skipped:list<array{id:int,code:string,message:string}>,
     *   failed:list<array{id:int,code:string,message:string}>
     * }
     */
    public function approveBatch(int $supplierId, array $ids, ?int $userId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > self::APPROVE_BATCH_MAX) {
            throw new \InvalidArgumentException(sprintf(
                'Najednou lze schválit nejvýše %d mzdových vstupů.',
                self::APPROVE_BATCH_MAX,
            ));
        }
        $approved = [];
        $skipped = [];
        $failed = [];
        if ($ids === []) {
            return ['approved' => $approved, 'skipped' => $skipped, 'failed' => $failed];
        }

        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $state = $pdo->prepare(
                'SELECT status, row_version
                   FROM payroll_inputs
                  WHERE supplier_id = ? AND id = ?
                  FOR UPDATE'
            );
            foreach ($ids as $id) {
                if ($id <= 0) {
                    $failed[] = [
                        'id' => $id,
                        'code' => 'not_found',
                        'message' => 'Mzdový vstup nebyl nalezen.',
                    ];
                    continue;
                }
                $state->execute([$supplierId, $id]);
                $row = $state->fetch(PDO::FETCH_ASSOC);
                $state->closeCursor();
                if ($row === false) {
                    $failed[] = [
                        'id' => $id,
                        'code' => 'not_found',
                        'message' => 'Mzdový vstup nebyl nalezen.',
                    ];
                    continue;
                }
                $status = (string) $row['status'];
                if ($status === 'approved' || $status === 'locked') {
                    $skipped[] = [
                        'id' => $id,
                        'code' => 'already_approved',
                        'message' => 'Mzdový vstup už je schválený.',
                    ];
                    continue;
                }
                if ($status !== 'draft') {
                    $skipped[] = [
                        'id' => $id,
                        'code' => 'input_state_conflict',
                        'message' => 'Schválit lze jen rozpracovaný mzdový vstup.',
                    ];
                    continue;
                }
                $pdo->exec('SAVEPOINT ' . self::APPROVE_BATCH_SAVEPOINT);
                try {
                    $this->approve($supplierId, $id, (int) $row['row_version'], $userId);
                    $pdo->exec('RELEASE SAVEPOINT ' . self::APPROVE_BATCH_SAVEPOINT);
                    $approved[] = $id;
                } catch (PayrollInputApprovalException $e) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::APPROVE_BATCH_SAVEPOINT);
                    $failed[] = [
                        'id' => $id,
                        'code' => $e->errorCode,
                        'message' => $e->getMessage(),
                    ];
                } catch (PayrollInputConflictException $e) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::APPROVE_BATCH_SAVEPOINT);
                    $failed[] = [
                        'id' => $id,
                        'code' => 'row_version_conflict',
                        'message' => $e->getMessage(),
                    ];
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return ['approved' => $approved, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Identifikátory konceptů měsíce — podklad pro „Schválit vše".
     *
     * Vrací se přesně to, co počítá blokátor `draft_inputs_present`, tedy
     * `status = "draft"`. Strop je tvrdý: dávka se schvaluje v jedné transakci
     * a neomezená by držela zámky nad celou firmou.
     *
     * @return list<int>
     */
    public function draftInputIds(
        int $supplierId,
        string $periodStart,
        ?int $employmentId = null,
        int $limit = self::APPROVE_BATCH_MAX,
    ): array {
        $limit = max(1, min(self::APPROVE_BATCH_MAX, $limit));
        $narrowing = $employmentId === null ? '' : ' AND employment_id = ?';
        $stmt = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_inputs
              WHERE supplier_id = ?
                AND period_start = ?
                AND status = "draft"' . $narrowing
            . ' ORDER BY id
              LIMIT ' . $limit
        );
        $params = [$supplierId, $periodStart];
        if ($employmentId !== null) {
            $params[] = $employmentId;
        }
        $stmt->execute($params);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Koncepty odpovídající filtru za kurzorem `$afterId`, vzestupně podle id.
     *
     * Kurzor místo OFFSETu: neschválený koncept (limit benefitu, docházka)
     * zůstává konceptem, takže by ho OFFSET potkal v každém kole znovu a
     * dávka by se točila na místě.
     *
     * @return list<int>
     */
    public function draftInputIdsByFilter(
        int $supplierId,
        PayrollInputFilter $filter,
        int $afterId = 0,
        int $limit = self::APPROVE_BATCH_MAX,
    ): array {
        $drafts = $filter->draftsOnly();
        if ($drafts === null) {
            return [];
        }
        $limit = max(1, min(self::APPROVE_BATCH_MAX, $limit));
        $where = $drafts->where($supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT input.id
             ' . self::FILTER_FROM . '
              WHERE ' . $where['sql'] . ' AND input.id > ?
              ORDER BY input.id
              LIMIT ' . $limit
        );
        $position = self::bindAll($stmt, $where['params']);
        $stmt->bindValue($position, max(0, $afterId), PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Hromadné schválení VŠECH konceptů odpovídajících filtru.
     *
     * Dřív šlo schválit najednou nejvýš {@see APPROVE_BATCH_MAX} konceptů
     * a zbytek zůstal viset bez hlášky — u firmy s 500 lidmi a třemi složkami
     * z docházky je to třetina měsíce. Teď se měsíc projde po dávkách: každá
     * dávka má vlastní transakci ({@see approveBatch()}), takže zámky nad
     * `payroll_inputs` nedrží celý měsíc naráz, a schválení každého vstupu jde
     * TOUŽ cestou jako jednotlivé — s limity benefitů, košem osvobození
     * i kontrolou docházky u stravného.
     *
     * Jeden požadavek má časový rozpočet; když nestačí, vrátí `complete = false`
     * a kurzor `next_after_id`, od kterého prohlížeč pokračuje. Webový server by
     * jinak požadavek utnul uprostřed a výsledek by se ztratil.
     *
     * @return array{
     *   approved:list<int>,
     *   skipped:list<array{id:int,code:string,message:string}>,
     *   failed:list<array{id:int,code:string,message:string}>,
     *   remaining:int,
     *   complete:bool,
     *   next_after_id:int
     * }
     */
    public function approveByFilter(
        int $supplierId,
        PayrollInputFilter $filter,
        ?int $userId,
        int $afterId = 0,
        float $timeBudgetSeconds = self::FILTER_BATCH_TIME_BUDGET,
    ): array {
        $result = $this->walkDraftsByFilter(
            $supplierId,
            $filter,
            $afterId,
            $timeBudgetSeconds,
            fn (array $ids): array => $this->approveBatch($supplierId, $ids, $userId),
            'approved',
        );

        return [
            'approved' => $result['done'],
            'skipped' => $result['skipped'],
            'failed' => $result['failed'],
            'remaining' => $result['remaining'],
            'complete' => $result['complete'],
            'next_after_id' => $result['next_after_id'],
        ];
    }

    /**
     * Hromadné zrušení konceptů podle výčtu — protějšek {@see approveBatch()}.
     *
     * Každý vstup jde TOUŽ cestou jako jednotlivé zrušení ({@see cancel()}):
     * vstup navázaný na vyúčtování cesty nebo zmrazený v revizi běhu se nezruší
     * a skončí ve `failed` s důvodem, zbytek dávky to nezastaví.
     *
     * @param list<int> $ids
     * @return array{
     *   cancelled:list<int>,
     *   skipped:list<array{id:int,code:string,message:string}>,
     *   failed:list<array{id:int,code:string,message:string}>
     * }
     */
    public function cancelBatch(int $supplierId, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > self::APPROVE_BATCH_MAX) {
            throw new \InvalidArgumentException(sprintf(
                'Najednou lze zrušit nejvýše %d mzdových vstupů.',
                self::APPROVE_BATCH_MAX,
            ));
        }
        $cancelled = [];
        $skipped = [];
        $failed = [];
        if ($ids === []) {
            return ['cancelled' => $cancelled, 'skipped' => $skipped, 'failed' => $failed];
        }

        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $state = $pdo->prepare(
                'SELECT status, row_version
                   FROM payroll_inputs
                  WHERE supplier_id = ? AND id = ?
                  FOR UPDATE'
            );
            foreach ($ids as $id) {
                $state->execute([$supplierId, $id]);
                $row = $state->fetch(PDO::FETCH_ASSOC);
                $state->closeCursor();
                if ($id <= 0 || $row === false) {
                    $failed[] = [
                        'id' => $id,
                        'code' => 'not_found',
                        'message' => 'Mzdový vstup nebyl nalezen.',
                    ];
                    continue;
                }
                $status = (string) $row['status'];
                if ($status === 'cancelled') {
                    $skipped[] = [
                        'id' => $id,
                        'code' => 'already_cancelled',
                        'message' => 'Mzdový vstup už je zrušený.',
                    ];
                    continue;
                }
                if ($status !== 'draft') {
                    $skipped[] = [
                        'id' => $id,
                        'code' => 'input_state_conflict',
                        'message' => 'Zrušit lze jen rozpracovaný mzdový vstup.',
                    ];
                    continue;
                }
                $pdo->exec('SAVEPOINT ' . self::CANCEL_BATCH_SAVEPOINT);
                try {
                    $this->cancel($supplierId, $id, (int) $row['row_version']);
                    $pdo->exec('RELEASE SAVEPOINT ' . self::CANCEL_BATCH_SAVEPOINT);
                    $cancelled[] = $id;
                } catch (PayrollInputCancellationException $e) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::CANCEL_BATCH_SAVEPOINT);
                    $failed[] = ['id' => $id, 'code' => $e->errorCode, 'message' => $e->getMessage()];
                } catch (PayrollInputConflictException $e) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::CANCEL_BATCH_SAVEPOINT);
                    $failed[] = ['id' => $id, 'code' => 'row_version_conflict', 'message' => $e->getMessage()];
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return ['cancelled' => $cancelled, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Hromadné zrušení VŠECH konceptů odpovídajících filtru — po dávkách a se
     * stejným časovým rozpočtem jako {@see approveByFilter()}.
     *
     * @return array{
     *   cancelled:list<int>,
     *   skipped:list<array{id:int,code:string,message:string}>,
     *   failed:list<array{id:int,code:string,message:string}>,
     *   remaining:int,
     *   complete:bool,
     *   next_after_id:int
     * }
     */
    public function cancelByFilter(
        int $supplierId,
        PayrollInputFilter $filter,
        int $afterId = 0,
        float $timeBudgetSeconds = self::FILTER_BATCH_TIME_BUDGET,
    ): array {
        $result = $this->walkDraftsByFilter(
            $supplierId,
            $filter,
            $afterId,
            $timeBudgetSeconds,
            fn (array $ids): array => $this->cancelBatch($supplierId, $ids),
            'cancelled',
        );

        return [
            'cancelled' => $result['done'],
            'skipped' => $result['skipped'],
            'failed' => $result['failed'],
            'remaining' => $result['remaining'],
            'complete' => $result['complete'],
            'next_after_id' => $result['next_after_id'],
        ];
    }

    /**
     * Společná smyčka hromadných akcí nad filtrem: dávky po
     * {@see APPROVE_BATCH_MAX} za kurzorem id, dokud je co dělat a čas.
     *
     * @param callable(list<int>):array<string,mixed> $batch
     * @return array{
     *   done:list<int>,
     *   skipped:list<array{id:int,code:string,message:string}>,
     *   failed:list<array{id:int,code:string,message:string}>,
     *   remaining:int,
     *   complete:bool,
     *   next_after_id:int
     * }
     */
    private function walkDraftsByFilter(
        int $supplierId,
        PayrollInputFilter $filter,
        int $afterId,
        float $timeBudgetSeconds,
        callable $batch,
        string $doneKey,
    ): array {
        $started = microtime(true);
        $cursor = max(0, $afterId);
        $done = [];
        $skipped = [];
        $failed = [];
        $complete = false;
        while (true) {
            $ids = $this->draftInputIdsByFilter($supplierId, $filter, $cursor);
            if ($ids === []) {
                $complete = true;
                break;
            }
            $result = $batch($ids);
            array_push($done, ...$result[$doneKey]);
            array_push($skipped, ...$result['skipped']);
            array_push($failed, ...$result['failed']);
            $cursor = max($ids);
            if (count($ids) < self::APPROVE_BATCH_MAX) {
                $complete = true;
                break;
            }
            if (microtime(true) - $started >= $timeBudgetSeconds) {
                break;
            }
        }
        $drafts = $filter->draftsOnly();

        return [
            'done' => $done,
            'skipped' => $skipped,
            'failed' => $failed,
            'remaining' => $drafts === null ? 0 : $this->summary($supplierId, $drafts)['total'],
            'complete' => $complete,
            'next_after_id' => $cursor,
        ];
    }

    /**
     * Vrátí schválený vstup zpět do konceptu, aby ho šlo přepsat.
     *
     * Bez téhle cesty by se rychlé zadávání zaseklo hned, jak se vstup začal
     * ukládat rovnou jako schválený: `update()` i `cancel()` berou jen koncept,
     * takže by uživatel svoji vlastní částku už nikdy neopravil.
     *
     * Bezpečné je to jen do okamžiku, kdy vstup vstoupí do mzdového běhu.
     * Uzamčený (`locked`) vstup se sem nedostane vůbec a schválený se odmítne,
     * jakmile visí ve zmrazeném snímku revize, na vyúčtování cesty nebo na
     * řádku importu — přesně ty kontroly, které hlídají i rušení konceptu.
     *
     * Benefit se nevrací nikdy: schválením vznikl akumulátor čerpající roční
     * koš § 6 odst. 9 ZDP a ten uvolňuje výhradně {@see reverseBenefit()}.
     */
    public function revertToDraft(int $supplierId, int $id, int $expectedVersion): void
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT id, status, row_version, period_start
                   FROM payroll_inputs
                  WHERE supplier_id = ? AND id = ?
                  FOR UPDATE'
            );
            $stmt->execute([$supplierId, $id]);
            $raw = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($raw === false) {
                throw new \DomainException('Mzdový vstup nebyl nalezen.');
            }
            $row = PayrollTimeValue::row($raw, 'payroll_input_revert');
            $status = PayrollTimeValue::string($row['status'] ?? null, 'status');
            $currentVersion = PayrollTimeValue::int(
                $row['row_version'] ?? null,
                'row_version',
            );
            if ($status === 'draft') {
                throw new \DomainException('Mzdový vstup už je koncept; opravte ho přímo.');
            }
            if ($status !== 'approved') {
                throw new \DomainException(PayrollInputLockGuidance::message(
                    $pdo,
                    $supplierId,
                    $status,
                    PayrollTimeValue::string($row['period_start'] ?? null, 'period_start'),
                    'vrátit do konceptu',
                ));
            }
            if ($currentVersion !== $expectedVersion) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($this->hasActiveBenefit($pdo, $supplierId, $id)) {
                throw new \DomainException(
                    'Schválený benefit čerpá roční koš osvobození; opravit ho lze '
                    . 'jen stornem v měsíčních vstupech.',
                );
            }
            $this->assertNoMovement(
                $pdo,
                $supplierId,
                $id,
                PayrollTimeValue::string($row['period_start'] ?? null, 'period_start'),
            );
            $update = $pdo->prepare(
                'UPDATE payroll_inputs
                    SET status = "draft",
                        component_snapshot_json = NULL,
                        component_snapshot_hash = NULL,
                        benefit_basket = NULL,
                        benefit_exempt_minor = NULL,
                        benefit_taxable_minor = NULL,
                        benefit_allocation_json = NULL,
                        approved_by = NULL,
                        approved_at = NULL,
                        row_version = row_version + 1
                  WHERE supplier_id = ? AND id = ? AND row_version = ?
                    AND status = "approved"'
            );
            $update->execute([$supplierId, $id, $expectedVersion]);
            if ($update->rowCount() !== 1) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Storno SCHVÁLENÉHO benefitního vstupu a uvolnění ročního koše.
     *
     * ── Proč to musí jít ────────────────────────────────────────────────────────
     * Schválením benefitu vzniká řádek `payroll_benefit_accumulators`, který navždy
     * čerpá roční koš osvobození podle § 6 odst. 9 ZDP. Když účetní zjistí, že
     * plnění bylo jiné nebo že nebylo vůbec, musí jít koš vrátit — jinak se
     * zaměstnanci až do konce roku nesprávně zdaňuje všechno další plnění.
     * `status = 'reversed'` byl v enumu od migrace 1210, ale nikdo ho nenastavoval:
     * `cancel()` bere jen koncept a jiná cesta neexistovala.
     *
     * ── Co se NEPŘEPOČÍTÁVÁ ─────────────────────────────────────────────────────
     * Zmrazený rozpad (`benefit_basket`, `benefit_exempt_minor`,
     * `benefit_taxable_minor`) i `amount_minor` akumulátoru zůstávají beze změny.
     * Storno je stavový přechod, ne oprava historie — dřív schválené vstupy se
     * zpětně nepřepočítávají a nikdy nesmějí. Opravné plnění je NOVÝ vstup
     * s vlastním rozpadem proti koši, který se právě uvolnil.
     *
     * ── Co blokuje ──────────────────────────────────────────────────────────────
     * Vstup zmrazený ve schválené revizi mzdového běhu. Ten už je na výplatní
     * pásce, v zákonných výsledcích i v účetní dávce; uvolnit jeho koš by
     * rozhodilo zdanění měsíce, který je hotový. Oprava takového plnění patří do
     * opravné revize běhu, ne do storna vstupu.
     *
     * Operace je idempotentní: druhé storno už jen vrátí stav.
     *
     * @return array<string,mixed>|null null, když vstup neexistuje
     */
    public function reverseBenefit(
        int $supplierId,
        int $id,
        int $expectedVersion,
        int $userId,
        string $reason,
        bool $mealOnly = false,
        ?bool &$didReverse = null,
    ): ?array {
        $didReverse = false;
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 190) {
            throw new \InvalidArgumentException(
                'Důvod storna benefitu musí mít 1 až 190 znaků.',
            );
        }
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT id, status, row_version, period_start, benefit_basket
                   FROM payroll_inputs
                  WHERE supplier_id = ? AND id = ?
                  FOR UPDATE'
            );
            $stmt->execute([$supplierId, $id]);
            $raw = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($raw === false) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return null;
            }
            $row = PayrollTimeValue::row($raw, 'payroll_benefit_reversal');
            $status = PayrollTimeValue::string($row['status'] ?? null, 'status');
            $currentVersion = PayrollTimeValue::int(
                $row['row_version'] ?? null,
                'row_version',
            );
            if ($mealOnly && $row['benefit_basket'] !== 'meal_per_shift') {
                throw new PayrollInputCancellationException(
                    'input_state_conflict',
                    'Vybraný vstup není příspěvek na stravování s evidovaným čerpáním.',
                );
            }
            if ($status === 'cancelled' && !$this->hasActiveBenefit($pdo, $supplierId, $id)) {
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return $this->find($supplierId, $id);
            }
            if ($currentVersion !== $expectedVersion) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($status !== 'approved') {
                throw new PayrollInputCancellationException(
                    'input_state_conflict',
                    $status === 'locked'
                        ? PayrollInputLockGuidance::message($pdo, $supplierId, $status, (string) $row['period_start'], 'stornovat')
                        : 'Stornovat lze jen schválený mzdový vstup.',
                );
            }
            if (!$this->hasActiveBenefit($pdo, $supplierId, $id)) {
                throw new PayrollInputCancellationException(
                    'input_state_conflict',
                    'Vstup nečerpá roční koš osvobození; není co stornovat.',
                );
            }
            $this->assertNotFrozenInApprovedRevision(
                $pdo,
                $supplierId,
                $id,
                PayrollTimeValue::string($row['period_start'] ?? null, 'period_start'),
            );
            $update = $pdo->prepare(
                'UPDATE payroll_inputs
                    SET status = "cancelled", row_version = row_version + 1
                  WHERE supplier_id = ? AND id = ? AND row_version = ?
                    AND status = "approved"'
            );
            $update->execute([$supplierId, $id, $expectedVersion]);
            if ($update->rowCount() !== 1) {
                throw new PayrollInputConflictException($currentVersion);
            }
            $reverse = $pdo->prepare(
                'UPDATE payroll_benefit_accumulators
                    SET status = "reversed",
                        reversed_at = NOW(),
                        reversed_by = ?,
                        reversal_reason = ?
                  WHERE supplier_id = ? AND input_id = ? AND status = "active"'
            );
            $reverse->execute([$userId, $reason, $supplierId, $id]);
            if ($reverse->rowCount() !== 1) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            $didReverse = true;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->find($supplierId, $id);
    }

    private function hasActiveBenefit(PDO $pdo, int $supplierId, int $id): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1
               FROM payroll_benefit_accumulators
              WHERE supplier_id = ? AND input_id = ? AND status = "active"
              LIMIT 1
              FOR UPDATE'
        );
        $stmt->execute([$supplierId, $id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Zrušení vlastního konceptu mzdového vstupu.
     *
     * Jde cestou `status = "cancelled"`, ne tvrdého DELETE — schéma pro to bylo
     * navržené už v migraci 1210: hodnota je v enumu, CHECK ji vyjímá z povinnosti
     * mít snapshot složky a generovaný `external_dedupe_key` se u ní nuluje, takže
     * se uvolní i unikátní klíč externího vstupu. Zachová se tím auditní stopa
     * a odpadne řešení cizích klíčů.
     *
     * Blokovat smí jen důkaz pohybu: rozpracovaný vstup bez schválení a bez
     * navázané evidence zrušit lze, cokoliv dál v řetězci ne. Operace je
     * idempotentní — druhé zrušení už jen vrátí stav.
     *
     * @return array<string,mixed>|null null, když vstup neexistuje
     */
    public function cancel(int $supplierId, int $id, int $expectedVersion): ?array
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT id, status, approved_at, row_version, period_start
                   FROM payroll_inputs
                  WHERE supplier_id = ? AND id = ?
                  FOR UPDATE'
            );
            $stmt->execute([$supplierId, $id]);
            $raw = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($raw === false) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return null;
            }
            $row = PayrollTimeValue::row($raw, 'payroll_input_cancellation');
            $status = PayrollTimeValue::string($row['status'] ?? null, 'status');
            if ($status === 'cancelled') {
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return $this->find($supplierId, $id);
            }
            $currentVersion = PayrollTimeValue::int(
                $row['row_version'] ?? null,
                'row_version',
            );
            if ($currentVersion !== $expectedVersion) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($status !== 'draft' || $row['approved_at'] !== null) {
                throw new PayrollInputCancellationException(
                    'input_state_conflict',
                    'Zrušit lze jen rozpracovaný mzdový vstup.',
                );
            }
            $this->assertNoMovement(
                $pdo,
                $supplierId,
                $id,
                PayrollTimeValue::string($row['period_start'] ?? null, 'period_start'),
            );
            $update = $pdo->prepare(
                'UPDATE payroll_inputs
                    SET status = "cancelled", row_version = row_version + 1
                  WHERE supplier_id = ? AND id = ? AND row_version = ?
                    AND status = "draft"'
            );
            $update->execute([$supplierId, $id, $expectedVersion]);
            if ($update->rowCount() !== 1) {
                throw new PayrollInputConflictException($currentVersion);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->find($supplierId, $id);
    }

    /**
     * Zrušení SCHVÁLENÉHO vstupu, který ještě nevstoupil do mzdového běhu.
     *
     * Kontrola před během posílá vstup na skončeném vztahu „zrušit, nebo zadat
     * na trvající vztah" — schválený vstup ale `cancel()` odmítal a výpis vstupů
     * u něj nenabízel žádnou akci. Jedinou cestou bylo vyprázdnit pole
     * v rychlém zadávání, na které kontrola neodkazuje. Tady se to děje
     * v jedné transakci týmiž kroky jako tam: návrat do konceptu
     * ({@see revertToDraft()} hlídá zmrazenou revizi, vyúčtování cesty, import
     * i benefit) a zrušení konceptu.
     *
     * @return array<string,mixed>|null null, když vstup neexistuje
     */
    public function cancelApproved(int $supplierId, int $id, int $expectedVersion): ?array
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $this->revertToDraft($supplierId, $id, $expectedVersion);
            $input = $this->cancel($supplierId, $id, $expectedVersion + 1);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $input;
    }

    /**
     * Hromadně zaokrouhlí haléřové vstupy období nahoru na celé koruny
     * ({@see PayrollWholeCrowns}), aby je přijalo měsíční hlášení.
     *
     * Bere jen vstupy, které by hlášení zablokovaly (stejné pravidlo jako
     * kontrola běhu), a opravuje je týmiž cestami jako ruční úprava: koncept
     * přes {@see update()}, schválený přes {@see updateApproved()} se všemi jejich
     * zábranami (zmrazená revize běhu, vyúčtování cesty, benefit). Uzamčený
     * vstup, vstup s otiskem podkladu (pravidelná složka, hodinová mzda,
     * náhrada) a schválený vstup bez práva schvalovat se nemění a vrátí se
     * s důvodem. Každý vstup ve vlastní transakci, jeden nezdar dávku nezastaví.
     *
     * @return array{rounded:list<array{id:int,employee_name:string,component_name:string,from_minor:int,to_minor:int}>,
     *   skipped:list<array{id:int,employee_name:string,component_name:string,amount_minor:int,reason:string}>, preview_hash:string}
     */
    public function roundUpToWholeCrowns(
        int $supplierId,
        string $periodStart,
        ?int $employmentId,
        bool $includeApproved,
        ?int $userId,
        ?PayrollInputFilter $filter = null,
        bool $preview = false,
        ?string $previewHash = null,
    ): array {
        $filter ??= new PayrollInputFilter($periodStart, $employmentId);
        if ($filter->periodStart !== $periodStart || $filter->periodEnd !== null || $filter->employmentId !== $employmentId) {
            throw new \InvalidArgumentException('Filtr neodpovídá období nebo vztahu.');
        }
        $where = $filter->where($supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT input.id, input.status, input.row_version, input.amount_minor,
                    input.employee_id, input.employment_id, input.component_id,
                    input.period_start, input.source_period_start, input.quantity_milliunits,
                    input.source_kind, input.external_id,
                    input.source_snapshot_json IS NOT NULL AS has_source_snapshot,
                    input.benefit_taxable_minor,
                    component.jmhz_treatment, component.tax_treatment, component.exemption_basket,
                    employee.full_name AS employee_name, component.name AS component_name,
                    (' . $where['sql'] . ') AS selected
               ' . self::FILTER_FROM . '
              WHERE input.supplier_id = ? AND input.period_start = ?
                AND input.status IN ("draft", "approved", "locked")
                AND MOD(input.amount_minor, 100) <> 0
              ORDER BY employee.full_name, input.id'
        );
        self::bindAll($stmt, [...$where['params'], $supplierId, $periodStart]);
        $stmt->execute();
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Osvobozený benefit v koši (stravenkový paušál na zákonném limitu)
            // haléře nést smí; zaokrouhlení nahoru by z něj udělalo přebytek
            // nad limit.
            if (PayrollWholeCrowns::required(
                $row,
                $row['benefit_taxable_minor'] === null ? null : (int) $row['benefit_taxable_minor'],
            )) {
                $rows[] = $row + [
                    'group' => $row['employment_id'] . ':' . $row['component_id'],
                    'amount_minor' => (int) $row['amount_minor'],
                ];
            }
        }

        $hash = hash('sha256', json_encode(
            [$supplierId, $includeApproved, $filter->toArray(), $rows],
            JSON_THROW_ON_ERROR,
        ));
        if ($previewHash !== null && !hash_equals($hash, $previewHash)) {
            throw new \InvalidArgumentException('Vstupy se změnily. Zkontrolujte nový náhled zaokrouhlení.');
        }
        $rounded = [];
        $skipped = [];
        foreach (PayrollWholeCrowns::blockingInputs($rows) as $key) {
            $row = $rows[$key];
            if (!(bool) $row['selected']) {
                continue;
            }
            $id = (int) $row['id'];
            $from = (int) $row['amount_minor'];
            $status = (string) $row['status'];
            $describe = [
                'id' => $id,
                'employee_name' => (string) $row['employee_name'],
                'component_name' => (string) $row['component_name'],
            ];
            $reason = match (true) {
                $status === 'locked' => PayrollInputLockGuidance::message(
                    $this->db->pdo(),
                    $supplierId,
                    $status,
                    $periodStart,
                    'zaokrouhlit',
                ),
                (int) $row['has_source_snapshot'] === 1
                    => 'Částka vzniká výpočtem nebo z pravidelné složky; opravte ji tam, odkud vstup vznikl.',
                $status === 'approved' && !$includeApproved
                    => 'Schválený vstup smí zaokrouhlit jen uživatel s právem schvalovat vstupy.',
                default => null,
            };
            if ($reason !== null) {
                $skipped[] = $describe + ['amount_minor' => $from, 'reason' => $reason];
                continue;
            }
            $to = PayrollWholeCrowns::roundUpMinor($from);
            if ($preview) {
                $rounded[] = $describe + ['from_minor' => $from, 'to_minor' => $to];
                continue;
            }
            $data = [
                'employee_id' => (int) $row['employee_id'],
                'employment_id' => (int) $row['employment_id'],
                'component_id' => (int) $row['component_id'],
                'period_start' => (string) $row['period_start'],
                'source_period_start' => $row['source_period_start'],
                'amount_minor' => $to,
                'quantity_milliunits' => $row['quantity_milliunits'] === null
                    ? null
                    : (int) $row['quantity_milliunits'],
                'source_kind' => (string) $row['source_kind'],
                'external_id' => $row['external_id'],
                'source_snapshot_json' => null,
                'source_snapshot_hash' => null,
            ];
            try {
                $updated = $status === 'approved'
                    ? $this->updateApproved($supplierId, $id, $data, (int) $row['row_version'], $userId)
                    : $this->update($supplierId, $id, $data, (int) $row['row_version']);
            } catch (PayrollInputConflictException) {
                $skipped[] = $describe + [
                    'amount_minor' => $from,
                    'reason' => 'Vstup mezitím změnil někdo jiný; načtěte vstupy znovu.',
                ];
                continue;
            } catch (\DomainException|\InvalidArgumentException $e) {
                $skipped[] = $describe + ['amount_minor' => $from, 'reason' => $e->getMessage()];
                continue;
            }
            if ($updated === null) {
                continue;
            }
            $rounded[] = $describe + ['from_minor' => $from, 'to_minor' => $to];
        }

        return ['rounded' => $rounded, 'skipped' => $skipped, 'preview_hash' => $hash];
    }

    /**
     * Důkaz pohybu, který zrušení konceptu zakazuje.
     *
     * Materializace pracovní cesty a import si drží vazbu na řádek zdroje
     * a schválená revize běhu má vstup zmrazený ve svém snapshotu. Nic z toho
     * se nesmí utrhnout od záznamu, na který ukazuje.
     *
     * Roční akumulátor benefitu se tu NEKONTROLUJE. Vzniká výhradně schválením
     * ({@see approve()}) a sem se dojde jen u vstupu ve stavu `draft`, takže by
     * ta větev nemohla nikdy nastat — kontrola, která nemá co chytit, vypadá
     * jako ochrana a není. Akumulátor hlídá `reverseBenefit()`, kde je jediná
     * cesta ke schválenému benefitu, a zpět do konceptu se vstup nedostane.
     */
    private function assertNoMovement(
        PDO $pdo,
        int $supplierId,
        int $id,
        string $periodStart,
    ): void {
        $travel = $pdo->prepare(
            'SELECT 1
               FROM payroll_travel_compensation_links
              WHERE supplier_id = ? AND input_id = ?
              LIMIT 1'
        );
        $travel->execute([$supplierId, $id]);
        if ($travel->fetchColumn() !== false) {
            throw new PayrollInputCancellationException(
                'input_has_movement',
                'Vstup je navázaný na vyúčtování pracovní cesty, proto ho tady nelze změnit ani zrušit. '
                . 'Opravte vyúčtování cesty; vstup se podle něj upraví.',
            );
        }

        /*
         * Řádek importu tu dřív zrušení blokoval. Byla to past bez východiska:
         * import zakládá vstupy rovnou jako KONCEPTY, takže špatně naimportovaný
         * řádek nešlo zrušit, nešlo smazat, držel běh na blokátoru
         * „draft_inputs_present" a jedinou cestou dál bylo schválit chybnou
         * částku. Vazba přitom není pohyb peněz — je to stopa po souboru, a ta
         * zrušením konceptu nikam nemizí (vstup zůstává, jen ve stavu
         * `cancelled`).
         */
        $this->assertNotFrozenInApprovedRevision($pdo, $supplierId, $id, $periodStart);
    }

    /**
     * Vstup zmrazený v revizi mzdového běhu se nesmí utrhnout od snapshotu,
     * který na něj ukazuje — ani zrušením konceptu, ani stornem benefitu.
     */
    private function assertNotFrozenInApprovedRevision(
        PDO $pdo,
        int $supplierId,
        int $id,
        string $periodStart,
    ): void {
        $frozen = $pdo->prepare(
            'SELECT 1
               FROM payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE revision.supplier_id = ?
                AND run.period_start = ?
                AND revision.status <> "abandoned"
                -- Nikdy neschválená revize ZRUŠENÉHO běhu vstup nedrží: zrušení
                -- vstupy odemyká a hláška zamčeného vstupu radí „Zrušit běh,
                -- vstup opravit, Začít z opravených vstupů". Bez téhle výjimky
                -- oprava po zrušení skončila na „zmrazený v revizi" a cesta
                -- ven nevedla.
                AND NOT (run.status = "cancelled" AND revision.status IN ("snapshot", "calculated", "reviewed"))
                AND NOT EXISTS (
                    SELECT 1
                      FROM payroll_run_revisions open_correction
                     WHERE open_correction.supplier_id = run.supplier_id
                       AND open_correction.run_id = run.id
                       AND open_correction.revision_no = run.current_revision_no
                       AND open_correction.revision_kind = "correction"
                       AND open_correction.status IN ("snapshot", "calculated", "reviewed")
                )
                AND JSON_CONTAINS(
                        COALESCE(
                            JSON_EXTRACT(
                                revision.input_snapshot_json,
                                "$.people[*].employments[*].inputs[*].id"
                            ),
                            JSON_ARRAY()
                        ),
                        ?
                    )
              LIMIT 1'
        );
        $frozen->execute([$supplierId, $periodStart, (string) $id]);
        if ($frozen->fetchColumn() !== false) {
            // Zábranu sdílí zrušení, oprava, zaokrouhlení i vrácení do konceptu.
            // Věta „zrušit ho nelze" se ukazovala i tomu, kdo vstup jen opravoval
            // nebo zaokrouhloval; teď říká obojí a vede na běh, který vstup drží.
            throw new PayrollInputCancellationException(
                'input_has_movement',
                PayrollInputLockGuidance::message($pdo, $supplierId, 'locked', $periodStart, 'změnit ani zrušit'),
            );
        }
    }

    /**
     * Úhrn zákonného koše osvobození za rok — NAPŘÍČ VŠEMI SLOŽKAMI téhož koše
     * a napříč všemi vztahy téže osoby u téhož zaměstnavatele.
     *
     * Klíč akumulátoru je `employee_id`, ne `employment_id`, takže souběžné
     * vztahy sdílí koš samy od sebe. Sčítá se HRUBÁ částka plnění, ne jen její
     * osvobozená část: koš čerpá celé plnění a další plnění se proti němu
     * poměřuje stejně.
     */
    public function annualBasketTotal(
        int $supplierId,
        int $employeeId,
        PayrollBenefitExemptionBasket $basket,
        int $year,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(accumulator.amount_minor), 0)
               FROM payroll_benefit_accumulators accumulator
               JOIN payroll_component_definitions component
                 ON component.supplier_id = accumulator.supplier_id
                AND component.id = accumulator.component_id
              WHERE accumulator.supplier_id = ?
                AND accumulator.employee_id = ?
                AND accumulator.tax_year = ?
                AND accumulator.status = "active"
                AND component.exemption_basket = ?'
        );
        $stmt->execute([$supplierId, $employeeId, $year, $basket->value]);

        return PayrollTimeValue::int(
            $stmt->fetchColumn(),
            'annual_basket_total',
        ) + $this->takenOverBasketTotal($supplierId, $employeeId, $basket, $year);
    }

    /**
     * Čerpání koše v převzatých měsících roku (`payroll_migration_reference_totals`): rok
     * přechodu má část měsíců spočítanou předchozím programem a limit platí za celý rok.
     * Převzaté měsíce leží před začátkem vedení mezd, takže se s akumulátory vstupů
     * nepřekrývají. Měsíc vztahu převzatý z víc zdrojů (převod i import hlášení) se počítá
     * jednou. Převzaté čerpání nesou jen roční koše ({@see TAKEN_OVER_BASKET_COLUMNS}):
     * měsíční koše se v měsících před začátkem vedení mezd neprojeví.
     */
    private function takenOverBasketTotal(
        int $supplierId,
        int $employeeId,
        PayrollBenefitExemptionBasket $basket,
        int $year,
    ): int {
        if (!isset(self::TAKEN_OVER_BASKET_COLUMNS[$basket->value])) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(contribution), 0) FROM (' . self::takenOverBasketSql($basket, true) . ') taken_over'
        );
        $stmt->execute([$supplierId, $employeeId, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)]);

        return PayrollTimeValue::int($stmt->fetchColumn(), 'taken_over_basket_total');
    }

    /**
     * Roční koš → sloupec převzatého čerpání v `payroll_migration_reference_totals`.
     */
    public const TAKEN_OVER_BASKET_COLUMNS = [
        'old_age_savings' => 'old_age_savings_contribution_minor',
        'non_cash_health' => 'non_cash_health_benefit_minor',
        'non_cash_leisure' => 'non_cash_leisure_benefit_minor',
    ];

    /**
     * Převzaté měsíce s čerpáním ročního koše: jeden řádek za osobu, měsíc a vztah
     * (`employee_id`, `period_start`, `contribution`). Sdílí ho roční úhrn koše
     * ({@see annualBasketTotal()}) i přehled čerpání košů
     * ({@see PayrollBenefitBasketOverviewRepository}), aby „vyčerpáno" znamenalo na obou
     * místech totéž.
     *
     * Parametry v pořadí: firma, [osoba], první den roku, první den dalšího roku.
     */
    public static function takenOverBasketSql(
        PayrollBenefitExemptionBasket $basket,
        bool $oneEmployee,
        bool $includeUnknown = false,
    ): string
    {
        $column = self::TAKEN_OVER_BASKET_COLUMNS[$basket->value]
            ?? throw new \InvalidArgumentException('Koš nemá převzaté čerpání.');

        return 'SELECT employee_id, period_start, MAX(' . $column . ') AS contribution
                  FROM payroll_migration_reference_totals
                 WHERE supplier_id = ?'
                 . ($oneEmployee ? ' AND employee_id = ?' : ' AND employee_id IS NOT NULL') . '
                   AND period_start >= ?
                   AND period_start < ?'
                 . ($includeUnknown ? '' : ' AND ' . $column . ' IS NOT NULL') . '
                 GROUP BY employee_id, period_start, COALESCE(employment_id, external_relationship_ref)';
    }

    public static function takenOverOldAgeSavingsSql(bool $oneEmployee): string
    {
        return self::takenOverBasketSql(PayrollBenefitExemptionBasket::OldAgeSavings, $oneEmployee);
    }

    /**
     * Úhrn koše za MĚSÍC — protějšek {@see annualBasketTotal()} pro koše, jejichž
     * rozhodným obdobím je kalendářní měsíc (§ 6 odst. 9 písm. b) a i) ZDP).
     *
     * Období se bere z mzdového VSTUPU, ne z akumulátoru: ten nese jen zdaňovací
     * rok. Zpětný vstup do minulého měsíce se proto poměřuje proti tomu měsíci,
     * ne proti měsíci, ve kterém se zadával.
     */
    public function monthlyBasketTotal(
        int $supplierId,
        int $employeeId,
        PayrollBenefitExemptionBasket $basket,
        string $periodStart,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(accumulator.amount_minor), 0)
               FROM payroll_benefit_accumulators accumulator
               JOIN payroll_inputs input
                 ON input.supplier_id = accumulator.supplier_id
                AND input.id = accumulator.input_id
               JOIN payroll_component_definitions component
                 ON component.supplier_id = accumulator.supplier_id
                AND component.id = accumulator.component_id
              WHERE accumulator.supplier_id = ?
                AND accumulator.employee_id = ?
                AND accumulator.status = "active"
                AND input.period_start = ?
                AND component.exemption_basket = ?'
        );
        $stmt->execute([$supplierId, $employeeId, $periodStart, $basket->value]);

        return PayrollTimeValue::int(
            $stmt->fetchColumn(),
            'monthly_basket_total',
        );
    }

    /**
     * Počet nároků zmrazený u dříve schválených příspěvků stejného měsíce.
     * Neauditovatelný legacy nebo rozdílný počet je pojmenovaný blocker, ne
     * příležitost znovu použít měsíční pooling.
     */
    public function mealBasketEntitlements(
        int $supplierId,
        int $employeeId,
        PayrollBenefitExemptionBasket $basket,
        string $periodStart,
    ): ?int {
        $stmt = $this->db->pdo()->prepare(
            'SELECT input.benefit_allocation_json
               FROM payroll_benefit_accumulators accumulator
               JOIN payroll_inputs input
                 ON input.supplier_id = accumulator.supplier_id
                AND input.id = accumulator.input_id
               JOIN payroll_component_definitions component
                 ON component.supplier_id = accumulator.supplier_id
                AND component.id = accumulator.component_id
              WHERE accumulator.supplier_id = ?
                AND accumulator.employee_id = ?
                AND accumulator.status = "active"
                AND input.period_start = ?
                AND component.exemption_basket = ?'
        );
        $stmt->execute([$supplierId, $employeeId, $periodStart, $basket->value]);
        $expected = null;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            if (!is_string($json)) {
                throw new \MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException(
                    'Dříve schválený příspěvek nemá auditovatelnou alokaci na jednotlivé nároky.',
                );
            }
            $allocation = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $count = is_array($allocation) ? ($allocation['entitlement_count'] ?? null) : null;
            if (!is_int($count) || $count < 0) {
                throw new \MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException(
                    'Dříve schválený příspěvek nemá platný počet nároků v auditní alokaci.',
                );
            }
            if ($expected !== null && $expected !== $count) {
                throw new \MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException(
                    'Dříve schválené příspěvky používají rozdílný počet nároků.',
                );
            }
            $expected = $count;
        }

        return $expected;
    }

    /**
     * Dosud vyčerpaný úhrn koše za jeho ROZHODNÉ OBDOBÍ.
     *
     * Které to je, říká samo ustanovení
     * ({@see PayrollBenefitExemptionBasket::accumulatesPerMonth()}), ne volající.
     */
    public function basketTotal(
        int $supplierId,
        int $employeeId,
        PayrollBenefitExemptionBasket $basket,
        int $year,
        string $periodStart,
    ): int {
        return $basket->accumulatesPerMonth()
            ? $this->monthlyBasketTotal($supplierId, $employeeId, $basket, $periodStart)
            : $this->annualBasketTotal($supplierId, $employeeId, $basket, $year);
    }

    public function annualBenefitTotal(
        int $supplierId,
        int $employeeId,
        int $componentId,
        int $year,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0)
               FROM payroll_benefit_accumulators
              WHERE supplier_id = ?
                AND employee_id = ?
                AND component_id = ?
                AND tax_year = ?
                AND status = "active"'
        );
        $stmt->execute([$supplierId, $employeeId, $componentId, $year]);
        return PayrollTimeValue::int(
            $stmt->fetchColumn(),
            'annual_benefit_total',
        );
    }

    /**
     * Složky náhrad, které smí založit VÝHRADNĚ materializace schválené absence.
     *
     * Ruční částka na nich je daňová vada, ne jen nepořádek:
     *
     *  - `NAHRADA_MZDY_DPN` je klasifikovaná jako osvobozená, ale § 6 odst. 9
     *    písm. p) ZDP osvobozuje náhradu při dočasné pracovní neschopnosti jen
     *    DO VÝŠE MINIMÁLNÍHO NÁROKU podle § 192 odst. 2 ZP. Vyšší náhradu, kterou
     *    § 192 odst. 3 ZP dovoluje sjednat, by bylo nutné rozdělit na osvobozenou
     *    zákonnou část a zdanitelný nadlimit; aplikace to zatím neumí, a ručně
     *    zadaná částka by se tiše celá neodvedla. Nadstandardní část proto patří
     *    na běžnou zdanitelnou složku, dokud rozpad neexistuje.
     *  - `NAHRADA_MZDY_DOVOLENA` musí sedět na hodiny odepsané z knihy dovolené
     *    a na zmrazený průměrný výdělek. Ruční částka by obojí rozešla a na
     *    pásce by zůstal řádek, ke kterému nevede žádný podklad.
     *
     * Materializace jde přes `absence` (původní vstup) a `correction` (reverzace).
     */
    private const ABSENCE_ONLY_CODES = ['NAHRADA_MZDY_DPN', 'NAHRADA_MZDY_DOVOLENA'];

    /**
     * Složky, jejichž osvobození doložil rozpad zdrojového programu, a které proto
     * smí založit jen import (`import`) nebo jeho oprava (`correction`). Ruční
     * částka by obešla limit za směnu § 6 odst. 9 písm. b) ZDP, který u vlastních
     * vstupů hlídá {@see PayrollMealShiftEvidenceService} na složce PRISPEVEK_STRAVOVANI.
     * Převzatá náhrada výdajů je mimo daň jen proto, že ji tak posoudil zdrojový program;
     * ruční částka by bez dokladu obešla daň i pojistné.
     *
     * @var array<string,string> kód => důvod odmítnutí ručního vstupu
     */
    private const IMPORT_ONLY_CODES = [
        'PRISPEVEK_STRAVOVANI_PREVZATY' => 'Převzatý příspěvek na stravování vzniká jen převodem mezd. Vlastní příspěvek zadejte '
            . 'na složku Příspěvek na stravování, osvobození se pak spočítá ze směn.',
        'NAHRADA_VYDAJU_PREVZATA' => 'Převzatá náhrada výdajů vzniká jen převodem mezd. Vlastní cestovní náhradu zadejte '
            . 'vyúčtováním pracovní cesty, jinou náhradu na složku, jejíž daňový režim odpovídá dokladu.',
    ];

    /**
     * Kontrola referencí mzdového vstupu.
     *
     * Kromě příslušnosti k firmě hlídá i stav vztahu: na `archived` ani `no_show`
     * se mzdový vstup zakládat nesmí. Nabídka vztahů ve formuláři je odfiltrovaná
     * stejně, tohle je serverová pojistka — klient není zdroj pravdy.
     *
     * @param array<string,mixed> $data
     */
    public function assertValidReferences(int $supplierId, array $data, bool $internalStandby = false, bool $internalTermination = false): void
    {
        if (!$internalTermination && str_starts_with(strtolower((string) ($data['external_id'] ?? '')), 'termination:')) {
            throw new \InvalidArgumentException('Identifikátor termination: je vyhrazen nároku při skončení pracovního vztahu.');
        }
        if (!$internalStandby && str_starts_with(strtolower((string) ($data['external_id'] ?? '')), 'standby:')) {
            throw new \InvalidArgumentException('Identifikátor standby: je vyhrazen výpočtu pracovní pohotovosti.');
        }
        if (str_starts_with(strtolower((string) ($data['external_id'] ?? '')), 'hourly-wage:')) {
            throw new \InvalidArgumentException('Identifikátor hourly-wage: je vyhrazen výpočtu hodinové mzdy.');
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT employment.status, component.code
               FROM payroll_employments employment
               JOIN payroll_component_definitions component
                 ON component.supplier_id = employment.supplier_id
                AND component.id = ?
                AND component.is_active = 1
                AND component.valid_from <= ?
                AND (component.valid_to IS NULL OR component.valid_to >= ?)
              WHERE employment.supplier_id = ?
                AND employment.id = ?
                AND employment.employee_id = ?'
        );
        $stmt->execute([
            $data['component_id'],
            $data['period_start'],
            $data['period_start'],
            $supplierId,
            $data['employment_id'],
            $data['employee_id'],
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \InvalidArgumentException(
                'Zaměstnanec, vztah nebo účinná mzdová složka nepatří této firmě.'
            );
        }
        if (in_array((string) $row['status'], ['archived', 'no_show'], true)) {
            throw new \InvalidArgumentException(
                'Pracovní vztah je archivovaný nebo nenastoupil; mzdový vstup na něj založit nelze.'
            );
        }
        if ((new PayrollHourlyWageCollisionGuard($this->db))->reservedForCalculation($supplierId, (int) $data['employment_id'], (string) $data['period_start'], (string) $row['code'])) {
            throw new \InvalidArgumentException('U hodinového vztahu tato složka vzniká pouze výpočtem hodinové mzdy a nelze ji zadat ručně ani importem.');
        }
        if (in_array((string) $row['code'], self::ABSENCE_ONLY_CODES, true)
            && !in_array((string) ($data['source_kind'] ?? ''), ['absence', 'correction'], true)
        ) {
            throw new \InvalidArgumentException(
                'Náhradu mzdy při DPN ani za dovolenou nelze zadat ručně; vzniká ze schválené absence.'
            );
        }
        if (isset(self::IMPORT_ONLY_CODES[(string) $row['code']])
            && !in_array((string) ($data['source_kind'] ?? ''), ['import', 'correction'], true)
        ) {
            throw new \InvalidArgumentException(self::IMPORT_ONLY_CODES[(string) $row['code']]);
        }
    }

    /**
     * Záporná částka u složky, kterou by kvůli ní zastavil zákonný výpočet,
     * se odmítne už při uložení ({@see PayrollNegativeAmountPolicy}).
     *
     * Volají ji cesty, kde částku zadává účetní (formulář vstupu, rychlé
     * zadání, náhled). Převody z předchozího programu a vstupy odvozené
     * z docházky nebo nepřítomností ji nevolají: nesou historii nebo rozdíl,
     * který posoudí výpočet běhu.
     *
     * @param array<string,mixed> $data
     */
    public function assertNegativeAmountAllowed(int $supplierId, array $data): void
    {
        $amount = $data['amount_minor'] ?? null;
        if (!is_int($amount) || $amount >= 0) {
            return;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT code, name, tax_treatment, social_treatment, health_treatment
               FROM payroll_component_definitions
              WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $data['component_id'] ?? 0]);
        $component = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($component)) {
            return;
        }
        PayrollNegativeAmountPolicy::assertAllowed($component, $amount);
    }

    private function lockEmployee(PDO $pdo, int $supplierId, int $employeeId): void
    {
        $stmt = $pdo->prepare(
            'SELECT id
               FROM payroll_employees
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE'
        );
        $stmt->execute([$supplierId, $employeeId]);
        if ($stmt->fetchColumn() === false) {
            throw new \InvalidArgumentException(
                'Zaměstnanec nepatří této firmě.'
            );
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function cast(array $row): array
    {
        foreach ([
            'id',
            'supplier_id',
            'employee_id',
            'employment_id',
            'component_id',
            'amount_minor',
            'quantity_milliunits',
            'import_id',
            'row_version',
            'created_by',
            'approved_by',
            'benefit_exempt_minor',
            'benefit_taxable_minor',
        ] as $key) {
            if (($row[$key] ?? null) !== null) {
                $row[$key] = PayrollTimeValue::int($row[$key], $key);
            }
        }
        unset($row['component_snapshot_hash'], $row['source_snapshot_hash']);
        return $row;
    }

}
