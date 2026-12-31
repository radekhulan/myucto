<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollLiabilityBalance;
use MyInvoice\Service\Payment\CzechBankAccountValidator;
use MyInvoice\Service\Payment\IbanValidator;
use MyInvoice\Service\Payroll\Deadline\PayrollLevyDeadlinePolicy;
use MyInvoice\Service\Payroll\Deadline\PayrollLevyPaymentDate;
use PDO;

final class PayrollPaymentQueryService
{
    /**
     * Tvrdý strop tabulky platebních závazků. Za jeden měsíc vzniká závazek na
     * každou čistou mzdu plus odvody za každou instituci a každou exekuci —
     * u větší firmy jsou to tisíce řádků v jediné odpovědi.
     */
    public const LIST_MAX_LIMIT = 200;

    public const LIST_DEFAULT_LIMIT = 50;

    /** Co umí sestavení platební dávky, to musí jít na obrazovce i vybrat. */
    public const BATCHABLE_LIABILITY_KINDS = [
        'net_wage',
        ...PayrollPaymentBatchBuilder::INSTITUTION_LIABILITY_KINDS,
    ];

    private readonly PayrollPaymentBatchQueryService $batchQueries;

    private readonly PayrollLevyDeadlinePolicy $deadlines;

    public function __construct(
        private readonly Connection $db,
        ?PayrollPaymentBatchQueryService $batchQueries = null,
    ) {
        $this->deadlines = new PayrollLevyDeadlinePolicy();
        $this->batchQueries = $batchQueries
            ?? new PayrollPaymentBatchQueryService(
                $db,
                new CzechBankAccountValidator(),
                new IbanValidator(),
            );
    }

    /** @return list<array<string,mixed>> */
    public function payerOptions(int $supplierId): array
    {
        return $this->batchQueries->payerOptions($supplierId);
    }

    /** @return list<array<string,mixed>> */
    public function batchesForPeriod(
        int $supplierId,
        string $period,
    ): array {
        return $this->batchQueries->batchesForPeriod(
            $supplierId,
            $period,
        );
    }

    /**
     * @return array{items:list<array{
     *   id:int,
     *   run_id:int,
     *   revision_id:int,
     *   revision_no:int,
     *   employee_id:?int,
     *   employee_name:?string,
     *   recipient_name:?string,
     *   institution_type:?string,
     *   institution_code:?string,
     *   liability_kind:string,
     *   direction:string,
     *   recipient_kind:string,
     *   payment_target_status:string,
     *   payment_target_masked:?string,
     *   batch_eligibility:string,
     *   batch_block_reason:?string,
     *   revision_kind:string,
     *   due_on:string,
     *   statutory_due_on:?string,
     *   is_shifted:?bool,
     *   payment_on:string,
     *   currency_code:string,
     *   amount_minor:int,
     *   allocated_minor:int,
     *   settled_minor:int,
     *   state:string,
     *   created_at:string
     * }>,total:int,totals:array{
     *   amount_minor:int,allocated_minor:int,settled_minor:int
     * }}
     */
    public function listForPeriod(
        int $supplierId,
        string $period,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
    ): array {
        if ($supplierId <= 0) {
            throw new \InvalidArgumentException('Firma musí být kladné číslo.');
        }
        if (preg_match('/^(20[0-9]{2}|21[0-9]{2})-(0[1-9]|1[0-2])$/D', $period) !== 1) {
            throw new \InvalidArgumentException('Mzdové období musí mít tvar RRRR-MM.');
        }
        // Strop se klampuje i tady, ne jen na HTTP hranici, aby ho nešlo
        // objednat ani jinou cestou než akcí.
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);

        $balances = PayrollLiabilityBalance::withBalances(
            PayrollLiabilityBalance::scope('run.period_start = CONCAT(?, "-01")'),
        );
        $allocated = '(SELECT COALESCE(SUM(allocation.amount_minor), 0)
                         FROM payroll_payment_allocations allocation
                        WHERE allocation.supplier_id = liability.supplier_id
                          AND allocation.liability_id = liability.id
                          AND ' . PayrollPaymentBatchDiscardScope::activeAllocation('allocation') . ')';
        $effectiveAmount = '(balance.settled_minor + balance.uncovered_minor)';
        $statement = $this->db->pdo()->prepare(
            $balances . ' SELECT liability.id, revision.run_id, liability.revision_id,
                    revision.revision_no, revision.revision_kind,
                    balance.period_start,
                    liability.employee_id,
                    employee.full_name AS employee_name,
                    COALESCE(
                      employee.full_name,
                      institution_account.institution_name
                    ) AS recipient_name,
                    institution.institution_type,
                    institution.institution_code,
                    liability.liability_kind, liability.direction,
                    CASE
                      WHEN liability.recipient_reference LIKE "employee-cash:%"
                        THEN "cash"
                      ELSE "bank"
                    END AS recipient_kind,
                    (
                      liability.liability_kind = "net_wage"
                      AND liability.recipient_reference LIKE "employee-cash:%"
                      AND ' . $allocated . ' = 0
                      AND EXISTS (
                        SELECT 1 FROM payroll_payout_rules bank_rule
                         WHERE bank_rule.supplier_id = liability.supplier_id
                           AND bank_rule.employee_id = liability.employee_id
                           AND bank_rule.is_active = 1
                           AND bank_rule.destination_kind = "bank"
                      )
                      AND NOT EXISTS (
                        SELECT 1 FROM payroll_payout_rules cash_rule
                         WHERE cash_rule.supplier_id = liability.supplier_id
                           AND cash_rule.employee_id = liability.employee_id
                           AND cash_rule.is_active = 1
                           AND cash_rule.destination_kind <> "bank"
                      )
                    ) AS payout_changed_to_bank,
                    COALESCE(
                      institution_account.bank_account_masked,
                      employee_account.bank_account_masked
                    ) AS payment_target_masked,
                    liability.due_on, liability.currency_code, liability.created_at,
                    ' . $effectiveAmount . ' AS amount_minor,
                    LEAST(' . $allocated . ', ' . $effectiveAmount . ') AS allocated_minor,
                    balance.settled_minor,
                    (
                      SELECT settlement_signal.origin
                        FROM payroll_payment_settlement_signals settlement_signal
                       WHERE settlement_signal.supplier_id = liability.supplier_id
                         AND settlement_signal.liability_id = liability.id
                         AND settlement_signal.resolved_at IS NULL
                       ORDER BY settlement_signal.origin = "manual" DESC,
                                settlement_signal.id ASC
                       LIMIT 1
                    ) AS settlement_signal_origin,
                    (
                      SELECT settlement_signal.paid_on
                        FROM payroll_payment_settlement_signals settlement_signal
                       WHERE settlement_signal.supplier_id = liability.supplier_id
                         AND settlement_signal.liability_id = liability.id
                         AND settlement_signal.resolved_at IS NULL
                       ORDER BY settlement_signal.origin = "manual" DESC,
                                settlement_signal.id ASC
                       LIMIT 1
                    ) AS settlement_signal_paid_on
               FROM balances balance
               JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = balance.supplier_id AND liability.id = balance.id
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = liability.supplier_id AND revision.id = liability.revision_id
               LEFT JOIN payroll_employees employee
                 ON employee.supplier_id = liability.supplier_id
                AND employee.id = liability.employee_id
               LEFT JOIN payroll_person_accounts employee_account
                 ON employee_account.supplier_id = liability.supplier_id
                AND employee_account.id = CASE
                  WHEN liability.recipient_reference
                    LIKE "employee-account:%"
                  THEN CAST(SUBSTRING_INDEX(
                    liability.recipient_reference, ":", -1
                  ) AS UNSIGNED)
                  ELSE NULL
                END
               LEFT JOIN payroll_institution_accounts institution_account
                 ON institution_account.supplier_id = liability.supplier_id
                AND institution_account.id = CASE
                  WHEN liability.recipient_reference
                    LIKE "institution:%:account:%"
                  THEN CAST(SUBSTRING_INDEX(
                    liability.recipient_reference, ":", -1
                  ) AS UNSIGNED)
                  ELSE NULL
                END
               LEFT JOIN payroll_institutions institution
                 ON institution.supplier_id =
                    institution_account.supplier_id
                AND institution.id = institution_account.institution_id
              WHERE ' . $effectiveAmount . ' > 0
              ORDER BY liability.due_on, employee.full_name, liability.id
              LIMIT ? OFFSET ?'
        );
        $statement->bindValue(1, $supplierId, PDO::PARAM_INT);
        $statement->bindValue(2, $period, PDO::PARAM_STR);
        $statement->bindValue(3, $limit, PDO::PARAM_INT);
        $statement->bindValue(4, $offset, PDO::PARAM_INT);
        $statement->execute();

        // Součty se počítají nad CELÝM obdobím, ne nad stránkou. Jsou to
        // peníze — číslo „celkem k úhradě", které by ve skutečnosti znamenalo
        // „celkem na téhle stránce", je horší než žádné. Znaménko se řídí
        // směrem stejně jako u jednotlivého řádku: příchozí závazek částku
        // odečítá.
        $signed = static fn (string $expression): string =>
            'COALESCE(SUM(CASE WHEN liability.direction = "incoming"
                               THEN -(' . $expression . ')
                               ELSE (' . $expression . ') END), 0)';
        $countStatement = $this->db->pdo()->prepare(
            $balances . ' SELECT COUNT(*) AS row_count,
                    ' . $signed($effectiveAmount) . ' AS amount_minor,
                    ' . $signed('LEAST(' . $allocated . ', ' . $effectiveAmount . ')') . ' AS allocated_minor,
                    ' . $signed('balance.settled_minor') . ' AS settled_minor
               FROM balances balance
               JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = balance.supplier_id AND liability.id = balance.id
              WHERE ' . $effectiveAmount . ' > 0',
        );
        $countStatement->execute([$supplierId, $period]);
        $aggregate = self::row($countStatement->fetch(PDO::FETCH_ASSOC));
        $total = self::integer($aggregate, 'row_count');
        $totals = [
            'amount_minor' => self::integer($aggregate, 'amount_minor'),
            'allocated_minor' => self::integer($aggregate, 'allocated_minor'),
            'settled_minor' => self::integer($aggregate, 'settled_minor'),
        ];

        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = self::row($row);
            $amount = self::integer($row, 'amount_minor');
            $allocated = self::integer($row, 'allocated_minor');
            $settled = self::integer($row, 'settled_minor');
            if ($amount <= 0 || $allocated < 0 || $allocated > $amount
                || $settled < 0 || $settled > $amount || ($row['direction'] === 'outgoing' && $settled > $allocated)
            ) {
                throw new \UnexpectedValueException(
                    'Součty platebního závazku jsou mimo povolené meze.',
                );
            }
            $employeeId = self::nullableInteger($row, 'employee_id');
            $employeeName = $row['employee_name'] ?? null;
            if ($employeeName !== null && !is_string($employeeName)) {
                throw new \UnexpectedValueException(
                    'Jméno osoby u platebního závazku není text.',
                );
            }
            $result[] = [
                'id' => self::integer($row, 'id'),
                'run_id' => self::integer($row, 'run_id'),
                'revision_id' => self::integer($row, 'revision_id'),
                'revision_no' => self::integer($row, 'revision_no'),
                'employee_id' => $employeeId,
                'employee_name' => $employeeName,
                'recipient_name' => self::nullableText(
                    $row,
                    'recipient_name',
                ),
                'institution_type' => self::nullableText(
                    $row,
                    'institution_type',
                ),
                'institution_code' => self::nullableText(
                    $row,
                    'institution_code',
                ),
                'liability_kind' => self::text($row, 'liability_kind'),
                'direction' => self::text($row, 'direction'),
                'recipient_kind' => self::text($row, 'recipient_kind'),
                // Schválená mzda drží výplatu v hotovosti, karta osoby už účet.
                'payout_changed_to_bank' => self::integer($row, 'payout_changed_to_bank') === 1,
                'payment_target_status' => 'ready',
                'payment_target_masked' => self::nullableText(
                    $row,
                    'payment_target_masked',
                ),
                'batch_eligibility' =>
                    self::text($row, 'direction') === 'outgoing'
                    && in_array(
                        self::text($row, 'liability_kind'),
                        self::BATCHABLE_LIABILITY_KINDS,
                        true,
                    )
                        ? 'ready'
                        : 'blocked',
                'batch_block_reason' =>
                    self::text($row, 'direction') === 'incoming'
                        ? 'unsupported_direction'
                        : (
                            in_array(
                                self::text($row, 'liability_kind'),
                                self::BATCHABLE_LIABILITY_KINDS,
                                true,
                            )
                                ? null
                                : 'unsupported_liability_kind'
                        ),
                'revision_kind' => self::text(
                    $row,
                    'revision_kind',
                ),
                'due_on' => self::text($row, 'due_on'),
                ...$this->deadlineFields(
                    self::text($row, 'liability_kind'),
                    self::text($row, 'period_start'),
                    self::text($row, 'due_on'),
                ),
                'currency_code' => self::text($row, 'currency_code'),
                'amount_minor' => $amount,
                'allocated_minor' => $allocated,
                'settled_minor' => $settled,
                'state' => self::state($amount, $allocated, $settled),
                // Provizorní důkaz úhrady (avízo / ruční prohlášení). NENÍ to
                // platba: `settled_minor` ani `state` se jím nemění, jen
                // uživatel vidí, že peníze už odešly.
                'settlement_signal' => self::nullableText(
                    $row,
                    'settlement_signal_origin',
                ),
                'settlement_signal_paid_on' => self::nullableText(
                    $row,
                    'settlement_signal_paid_on',
                ),
                'created_at' => self::text($row, 'created_at'),
            ];
        }

        return ['items' => $result, 'total' => $total, 'totals' => $totals];
    }

    /**
     * Zákonný termín vs. datum příkazu.
     *
     * `due_on` je poslední ZÁKONNÝ den. Lhůta u pojistného i u zálohové a
     * srážkové daně je ale splněna až PŘIPSÁNÍM na účet instituce, takže
     * příkaz musí odejít dřív — `payment_on`. Aby uživatel v UI viděl obojí a
     * pochopil, proč se datum příkazu liší od termínu, prostupujeme sem
     * i `statutory_due_on` (termín PŘED posunem na pracovní den) a `is_shifted`
     * z {@see PayrollLevyDeadlinePolicy}.
     *
     * U závazků bez modelované lhůty (čistá mzda, exekuce, insolvence,
     * povinné spoření) i u období před účinností rulesetu zůstává datum
     * příkazu rovné `due_on` a zákonná pole jsou `null` — dohadovat se tady
     * o termínu by bylo horší než ho nezobrazit.
     *
     * @return array{
     *   statutory_due_on:?string,is_shifted:?bool,payment_on:string
     * }
     */
    private function deadlineFields(
        string $liabilityKind,
        string $periodStart,
        string $dueOn,
    ): array {
        $levy = PayrollLevyPaymentDate::levyForLiabilityKind($liabilityKind);
        if ($levy === null) {
            return [
                'statutory_due_on' => null,
                'is_shifted' => null,
                'payment_on' => $dueOn,
            ];
        }
        try {
            $window = $this->deadlines->forPeriod($levy, $periodStart);
            $statutoryDueOn = $window->statutoryDueOn;
            $isShifted = $window->isShifted;
        } catch (\Throwable) {
            $statutoryDueOn = null;
            $isShifted = null;
        }
        try {
            $paymentOn = PayrollLevyPaymentDate::forDueOn($dueOn);
        } catch (\InvalidArgumentException) {
            $paymentOn = $dueOn;
        }

        return [
            'statutory_due_on' => $statutoryDueOn,
            'is_shifted' => $isShifted,
            'payment_on' => $paymentOn,
        ];
    }

    /** @return array<string,mixed> */
    private static function row(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new \UnexpectedValueException(
                'Databáze vrátila neplatný platební závazek.',
            );
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(
                    'Platební závazek nemá textové klíče.',
                );
            }
            $result[$key] = $item;
        }

        return $result;
    }

    private static function state(int $amount, int $allocated, int $settled): string
    {
        if ($settled === $amount) {
            return 'settled';
        }
        if ($settled > 0) {
            return 'partially_settled';
        }
        if ($allocated === $amount) {
            return 'batched';
        }
        if ($allocated > 0) {
            return 'partially_batched';
        }

        return 'open';
    }

    /** @param array<string,mixed> $row */
    private static function integer(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException("Hodnota {$key} není celé číslo.");
        }
        $validated = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($validated)) {
            throw new \UnexpectedValueException("Hodnota {$key} není celé číslo.");
        }

        return $validated;
    }

    /** @param array<string,mixed> $row */
    private static function nullableInteger(array $row, string $key): ?int
    {
        return ($row[$key] ?? null) === null ? null : self::integer($row, $key);
    }

    /** @param array<string,mixed> $row */
    private static function nullableText(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new \UnexpectedValueException(
                "Hodnota {$key} není text.",
            );
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new \UnexpectedValueException("Hodnota {$key} není neprázdný text.");
        }

        return $value;
    }
}
