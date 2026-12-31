<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use DomainException;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use PDO;

/**
 * Vyplatí hotovostní mzdovou dávku z pokladny: každému zaměstnanci zaúčtuje
 * výdajový pokladní doklad a hned jím doloží úhradu čisté mzdy.
 */
final class PayrollCashPayoutService
{
    public function __construct(
        private readonly Connection $db,
        private readonly CashDocumentService $cashDocuments,
        private readonly PayrollPaymentPostingService $posting,
        private readonly PayrollPaymentReconciliationService $reconciliation,
        private readonly AccountingModeRepository $accountingModes,
    ) {}

    /**
     * Volající drží transakci: doklady a jejich spárování vzniknou společně.
     *
     * @return array{
     *   documents:list<array{id:int,doc_number:?string,employee_name:string,amount_minor:int}>,
     *   skipped:list<string>,
     *   warnings:list<string>,
     *   allocation_ids:list<int>
     * }
     */
    public function pay(
        int $supplierId,
        int $batchId,
        int $registerId,
        string $paidOn,
        int $userId,
    ): array {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Hotovostní výplata vyžaduje otevřenou transakci.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if ($date === false || $date->format('Y-m-d') !== $paidOn) {
            throw new \InvalidArgumentException('Zadejte platné datum výplaty.');
        }
        if ($date > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException(
                'Datum výplaty nesmí být v budoucnosti. Doklad vystavte v den, kdy mzdy předáte.',
            );
        }
        $payments = $this->openPayments($supplierId, $batchId);
        if ($payments === []) {
            throw new DomainException('Všechny mzdy z této dávky už mají doloženou výplatu.');
        }

        $doubleEntry = $this->accountingModes->forYear(
            $supplierId,
            (int) $date->format('Y'),
        ) === 'double_entry';
        $documents = [];
        $skipped = [];
        $warnings = [];
        $allocationIds = [];
        foreach ($payments as $payment) {
            $parts = [$payment['open_minor']];
            if ($doubleEntry) {
                $this->posting->lockNetWageRun($supplierId, 'allocation', $payment['allocation_id']);
                $parts = $this->posting->netWageSplit(
                    $supplierId,
                    $payment['liability_id'],
                    $payment['open_minor'],
                );
                if ($parts === []) {
                    $skipped[] = $payment['employee_name'];
                    continue;
                }
            }
            foreach ($parts as $account => $amountMinor) {
                $document = $this->cashDocuments->create($supplierId, [
                    'register_id' => $registerId,
                    'doc_type' => 'out',
                    'purpose' => $doubleEntry ? 'other' : 'payroll',
                    'issue_date' => $paidOn,
                    'partner_name' => $payment['employee_name'],
                    'description' => 'Výplata mzdy za ' . $payment['period_label'],
                    'total_amount' => bcdiv((string) $amountMinor, '100', 2),
                    'counter_account_code' => $doubleEntry ? (string) $account : null,
                    'post' => true,
                ], $userId);
                $this->reconciliation->match(new PayrollPaymentReconciliationCommand(
                    $supplierId,
                    $payment['allocation_id'],
                    $amountMinor,
                    PayrollPaymentEvidenceReference::cash($document['id']),
                    'payroll-cash-payout:' . $payment['allocation_id'] . ':' . $document['id'],
                    $userId,
                ));
                $documents[] = [
                    'id' => $document['id'],
                    'doc_number' => $document['doc_number'],
                    'employee_name' => $payment['employee_name'],
                    'amount_minor' => $amountMinor,
                ];
                array_push($warnings, ...$document['warnings']);
            }
            $allocationIds[] = $payment['allocation_id'];
        }

        return [
            'documents' => $documents,
            'skipped' => $skipped,
            'warnings' => array_values(array_unique($warnings)),
            'allocation_ids' => $allocationIds,
        ];
    }

    /**
     * @return list<array{allocation_id:int,liability_id:int,employee_name:string,period_label:string,open_minor:int}>
     */
    private function openPayments(int $supplierId, int $batchId): array
    {
        $pdo = $this->db->pdo();
        $batch = $pdo->prepare(
            'SELECT batch.channel, batch.direction, batch.currency_code,
                    ' . PayrollPaymentBatchDiscardScope::activeBatch('batch') . ' AS is_active
               FROM payroll_payment_batches batch
              WHERE batch.supplier_id = ? AND batch.id = ? FOR UPDATE',
        );
        $batch->execute([$supplierId, $batchId]);
        $row = $batch->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Mzdový příkaz nebyl nalezen v aktuální firmě.');
        }
        if ($row['channel'] !== 'cash' || $row['direction'] !== 'outgoing'
            || $row['currency_code'] !== 'CZK' || !(bool) $row['is_active']
        ) {
            throw new DomainException(
                'Z pokladny jde vyplatit jen platná hotovostní dávka v Kč.',
            );
        }

        $statement = $pdo->prepare(
            'SELECT allocation.id AS allocation_id, liability.id AS liability_id,
                    employee.full_name, run.period_start,
                    allocation.amount_minor - COALESCE((
                      SELECT SUM(payment_match.amount_minor)
                        FROM payroll_payment_matches payment_match
                       WHERE payment_match.supplier_id = allocation.supplier_id
                         AND payment_match.allocation_id = allocation.id
                    ), 0) AS open_minor
               FROM payroll_payment_items item
               JOIN payroll_payment_allocations allocation
                 ON allocation.supplier_id = item.supplier_id AND allocation.item_id = item.id
               JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = allocation.supplier_id AND liability.id = allocation.liability_id
                AND liability.liability_kind = "net_wage"
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = liability.supplier_id AND revision.id = liability.revision_id
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id AND run.id = revision.run_id
               JOIN payroll_employees employee
                 ON employee.supplier_id = liability.supplier_id AND employee.id = liability.employee_id
              WHERE item.supplier_id = ? AND item.batch_id = ?
             HAVING open_minor > 0
              ORDER BY employee.full_name, allocation.id',
        );
        $statement->execute([$supplierId, $batchId]);

        return array_map(static fn (array $payment): array => [
            'allocation_id' => (int) $payment['allocation_id'],
            'liability_id' => (int) $payment['liability_id'],
            'employee_name' => (string) $payment['full_name'],
            'period_label' => (new \DateTimeImmutable((string) $payment['period_start']))->format('n/Y'),
            'open_minor' => (int) $payment['open_minor'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }
}
