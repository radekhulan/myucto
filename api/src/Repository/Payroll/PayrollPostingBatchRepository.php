<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\AccountingPeriodProvisioner;
use MyInvoice\Service\Payroll\Employment\PayrollOpenAgreements;
use MyInvoice\Service\Payroll\Posting\PayrollPostingPreview;
use PDO;

final class PayrollPostingBatchRepository
{
    private int $savepointSequence = 0;

    public function __construct(
        private readonly Connection $db,
        // Zakládá chybějící účetní období stejnou cestou jako ostatní
        // zaúčtovací služby — viz openMissingAccountingPeriod().
        private readonly AccountingPeriodRepository $accountingPeriods,
    ) {}

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        $savepoint = null;
        if ($ownTransaction) {
            $pdo->beginTransaction();
        } else {
            $savepoint = 'payroll_posting_' . ++$this->savepointSequence;
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $result = $callback();
            if ($ownTransaction) {
                $pdo->commit();
            } elseif ($savepoint !== null) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (\Throwable $exception) {
            $this->rollBack($ownTransaction, $savepoint);
            throw $exception;
        }
    }

    /**
     * @return array{
     *   run_id:int,
     *   revision_no:int,
     *   revision_status:string,
     *   current_revision_no:int,
     *   period_start:string,
     *   input_snapshot_hash:string,
     *   result_snapshot_hash:string
     * }|null
     */
    public function lockRevisionContext(int $supplierId, int $revisionId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT revision.run_id, revision.revision_no,
                    revision.status AS revision_status,
                    revision.input_snapshot_hash,
                    revision.result_snapshot_hash,
                    run.current_revision_no, run.period_start
               FROM payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE revision.supplier_id = ? AND revision.id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $revisionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if (!is_array($row)) {
            throw new \UnexpectedValueException(
                'Databáze vrátila neplatný kontext mzdové revize.',
            );
        }

        return [
            'run_id' => self::databaseInt($row['run_id'] ?? null, 'run_id'),
            'revision_no' => self::databaseInt(
                $row['revision_no'] ?? null,
                'revision_no',
            ),
            'revision_status' => self::databaseString(
                $row['revision_status'] ?? null,
                'revision_status',
            ),
            'current_revision_no' => self::databaseInt(
                $row['current_revision_no'] ?? null,
                'current_revision_no',
            ),
            'period_start' => self::databaseString(
                $row['period_start'] ?? null,
                'period_start',
            ),
            'input_snapshot_hash' => self::databaseHash(
                $row['input_snapshot_hash'] ?? null,
                'input_snapshot_hash',
            ),
            'result_snapshot_hash' => self::databaseHash(
                $row['result_snapshot_hash'] ?? null,
                'result_snapshot_hash',
            ),
        ];
    }

    /**
     * @return array{
     *   id:int,
     *   status:string,
     *   target_hash:string,
     *   journal_entry_id:?int
     * }|null
     */
    public function findByRevisionForUpdate(
        int $supplierId,
        int $revisionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, target_hash, journal_entry_id
               FROM payroll_posting_batches
              WHERE supplier_id = ? AND revision_id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $revisionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }
        if (!is_array($row)) {
            throw new \UnexpectedValueException(
                'Databáze vrátila neplatnou účetní dávku.',
            );
        }

        return [
            'id' => self::databaseInt($row['id'] ?? null, 'id'),
            'status' => self::databaseString($row['status'] ?? null, 'status'),
            'target_hash' => self::databaseString(
                $row['target_hash'] ?? null,
                'target_hash',
            ),
            'journal_entry_id' => self::nullableDatabaseInt(
                $row['journal_entry_id'] ?? null,
                'journal_entry_id',
            ),
        ];
    }

    public function resolveEntryDate(
        int $supplierId,
        string $payrollPeriodEnd,
    ): string {
        $periodEnd = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $payrollPeriodEnd,
        );
        if ($periodEnd === false
            || $periodEnd->format('Y-m-d') !== $payrollPeriodEnd
        ) {
            throw new \InvalidArgumentException(
                'Konec mzdového období není platné datum.',
            );
        }
        if ($this->accountingPeriods->findForDateForUpdate($supplierId, $payrollPeriodEnd) === null) {
            $this->accountingPeriods->assertCanAutomaticallyOpenForPosting($supplierId, $payrollPeriodEnd);
        }

        $lock = $this->db->pdo()->prepare(
            'SELECT locked_until
               FROM accounting_supplier_settings
              WHERE supplier_id = ?'
        );
        $lock->execute([$supplierId]);
        $lockedUntil = $lock->fetchColumn();
        $minimum = $periodEnd;
        if (is_string($lockedUntil) && $lockedUntil !== '') {
            $lockedDate = \DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $lockedUntil,
            );
            if ($lockedDate === false
                || $lockedDate->format('Y-m-d') !== $lockedUntil
            ) {
                throw new \UnexpectedValueException(
                    'Účetní zámek firmy nemá platné datum.',
                );
            }
            $afterLock = $lockedDate->modify('+1 day');
            if ($afterLock > $minimum) {
                $minimum = $afterLock;
            }
        }

        $statement = $this->db->pdo()->prepare(
            'SELECT starts_on, ends_on, fiscal_year
               FROM accounting_periods
              WHERE supplier_id = ?
                AND status = "open"
                AND ends_on >= ?
              ORDER BY
                CASE WHEN ? BETWEEN starts_on AND ends_on THEN 0 ELSE 1 END,
                starts_on,
                id
              LIMIT 1
              FOR UPDATE'
        );
        $minimumDate = $minimum->format('Y-m-d');
        $statement->execute([$supplierId, $minimumDate, $minimumDate]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $row = $this->openMissingAccountingPeriod($supplierId, $minimum);
        }
        if (!is_array($row)) {
            $year = (int) $minimum->format('Y');
            throw new \DomainException(sprintf(
                // „Účetnictví → Uzávěrka" je skutečný název položky menu (routa
                // /accounting/periods); dřívější „Účetnictví → Účetní období" byl
                // název stránky, ne cesty, a v menu se tak nikde nejmenuje.
                'Účetní období roku %d je uzavřené, takže do něj mzdový předpis nejde zaúčtovat.'
                . ' Otevřete období v Účetnictví → Uzávěrka, nebo mzdu zaúčtujte'
                . ' do následujícího otevřeného roku.',
                $year,
            ));
        }
        $startsOn = self::databaseString(
            $row['starts_on'] ?? null,
            'starts_on',
        );
        $endsOn = self::databaseString($row['ends_on'] ?? null, 'ends_on');
        $entryDate = $startsOn > $minimumDate ? $startsOn : $minimumDate;
        if ($entryDate > $endsOn) {
            throw new \DomainException(
                'Pro mzdový předpis není dostupné otevřené účetní datum.',
            );
        }
        $this->assertSameFiscalYear(
            $supplierId,
            $payrollPeriodEnd,
            self::databaseInt($row['fiscal_year'] ?? null, 'fiscal_year'),
            $entryDate,
        );

        return $entryDate;
    }

    /**
     * Založí chybějící účetní období roku, do kterého mzda věcně patří.
     *
     * Zakládá se JEN rok, pro který v evidenci žádné období není. Existující
     * (a tedy uzavřený nebo zamčený) rok se neotevírá — o tom rozhoduje účetní,
     * ne mzdový běh. Vrací tentýž tvar řádku jako hlavní dotaz, nebo `null`,
     * když založit nelze.
     *
     * @return array<string,mixed>|null
     */
    private function openMissingAccountingPeriod(
        int $supplierId,
        \DateTimeImmutable $minimum,
    ): ?array {
        $year = (int) $minimum->format('Y');
        $pdo = $this->db->pdo();

        $existing = $pdo->prepare(
            'SELECT 1 FROM accounting_periods WHERE supplier_id = ? AND fiscal_year = ?'
        );
        $existing->execute([$supplierId, $year]);
        if ($existing->fetchColumn() !== false) {
            return null;
        }
        $minimumDate = $minimum->format('Y-m-d');
        if ($this->accountingPeriods->findForDateForUpdate($supplierId, $minimumDate) !== null) {
            return null;
        }
        $this->accountingPeriods->assertCanAutomaticallyOpenForPosting($supplierId, $minimumDate);

        $this->accountingPeriods->create(
            $supplierId,
            $year,
            sprintf('%04d-01-01', $year),
            sprintf('%04d-12-31', $year),
            AccountingPeriodProvisioner::REASON_POSTING,
        );

        $reload = $pdo->prepare(
            'SELECT starts_on, ends_on, fiscal_year
               FROM accounting_periods
              WHERE supplier_id = ?
                AND status = "open"
                AND ends_on >= ?
              ORDER BY
                CASE WHEN ? BETWEEN starts_on AND ends_on THEN 0 ELSE 1 END,
                starts_on,
                id
              LIMIT 1
              FOR UPDATE'
        );
        $reload->execute([$supplierId, $minimumDate, $minimumDate]);
        $row = $reload->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Posun na první otevřené období NESMÍ přejít hranici účetního roku.
     *
     * Zamčené nebo uzavřené prosincové období dosud znamenalo, že se lednový
     * (a jakýkoli jiný) mzdový náklad tiše přesunul do PRVNÍHO otevřeného
     * období — klidně do dalšího roku. Náklad by se tím vykázal v období, se
     * kterým věcně ani časově nesouvisí (§ 3 odst. 1 ZoÚ), zkreslil by výsledek
     * hospodaření obou let a základ daně z příjmů.
     *
     * Uvnitř JEDNOHO účetního roku je posun v pořádku — tam jde jen o volbu
     * dne, ne o změnu období, se kterým náklad souvisí. Přes hranici roku se
     * proto zaúčtování ODMÍTNE a účetní musí vědomě rozhodnout: otevřít
     * období, nebo mzdu zaúčtovat jako dohadnou položku minulého roku.
     *
     * Kontroluje se jen tehdy, když účetní rok mzdového období vůbec známe.
     * Firma, která na mzdové období nemá založené účetní období, dosavadní
     * chování nemění — není proti čemu měřit.
     */
    private function assertSameFiscalYear(
        int $supplierId,
        string $payrollPeriodEnd,
        int $entryFiscalYear,
        string $entryDate,
    ): void {
        $statement = $this->db->pdo()->prepare(
            'SELECT fiscal_year
               FROM accounting_periods
              WHERE supplier_id = ?
                AND ? BETWEEN starts_on AND ends_on
              ORDER BY id
              LIMIT 1'
        );
        $statement->execute([$supplierId, $payrollPeriodEnd]);
        $payrollFiscalYear = $statement->fetchColumn();
        if ($payrollFiscalYear === false || $payrollFiscalYear === null) {
            return;
        }
        if ((int) $payrollFiscalYear === $entryFiscalYear) {
            return;
        }

        throw new \DomainException(
            "Mzdový předpis za období do " . PayrollOpenAgreements::czechDate($payrollPeriodEnd) . " by se zaúčtoval "
            . "k " . PayrollOpenAgreements::czechDate($entryDate) . ", tedy do jiného účetního roku ({$entryFiscalYear} "
            . "místo {$payrollFiscalYear}). Časová souvislost nákladu podle § 3 "
            . 'odst. 1 zákona o účetnictví to nedovoluje; otevřete účetní '
            . 'období mzdy, nebo mzdu zaúčtujte ručně jako dohadnou položku.',
        );
    }

    /**
     * @return array{
     *   id:int,
     *   allocations:list<array{
     *     allocation_key:string,
     *     account_code:string,
     *     signed_minor:int,
     *     description:string
     *   }>
     * }|null
     */
    public function latestEffectiveBefore(
        int $supplierId,
        int $runId,
        int $revisionNo,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT batch.id
               FROM payroll_posting_batches batch
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = batch.supplier_id
                AND revision.id = batch.revision_id
              WHERE batch.supplier_id = ?
                AND batch.run_id = ?
                AND revision.revision_no < ?
                AND batch.status IN ("posted", "no_change")
              ORDER BY revision.revision_no DESC
              LIMIT 1
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $runId, $revisionNo]);
        $batchId = $statement->fetchColumn();
        if ($batchId === false) {
            return null;
        }

        return [
            'id' => (int) $batchId,
            'allocations' => $this->allocations($supplierId, (int) $batchId),
        ];
    }

    public function insertPrepared(
        int $supplierId,
        int $runId,
        int $revisionId,
        ?int $previousBatchId,
        string $entryDate,
        PayrollPostingPreview $preview,
        ?int $createdBy,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_posting_batches
                (supplier_id, run_id, revision_id, previous_batch_id,
                 entry_date, status, target_hash, delta_hash, created_by)
             VALUES (?, ?, ?, ?, ?, "prepared", ?, ?, ?)'
        );
        $statement->execute([
            $supplierId,
            $runId,
            $revisionId,
            $previousBatchId,
            $entryDate,
            $preview->targetHash,
            $preview->deltaHash,
            $createdBy,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * @param list<array{
     *   allocation_key:string,
     *   account_code:string,
     *   signed_minor:int,
     *   description:string,
     *   cost_center?:string
     * }> $allocations
     */
    public function insertAllocations(
        int $supplierId,
        int $batchId,
        array $allocations,
    ): void {
        if ($allocations === []) {
            return;
        }
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_posting_allocations
                (supplier_id, batch_id, allocation_key, account_code,
                 signed_minor, description, cost_center, dimensions)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($allocations as $allocation) {
            $dimensions = $allocation['dimensions'] ?? [];
            $statement->execute([
                $supplierId,
                $batchId,
                $allocation['allocation_key'],
                $allocation['account_code'],
                $allocation['signed_minor'],
                $allocation['description'],
                $allocation['cost_center'] ?? null,
                $dimensions === []
                    ? null
                    : json_encode((object) $dimensions, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function markPosted(
        int $supplierId,
        int $batchId,
        int $journalEntryId,
    ): void {
        $statement = $this->db->pdo()->prepare(
            'UPDATE payroll_posting_batches
                SET status = "posted", journal_entry_id = ?, posted_at = NOW()
              WHERE supplier_id = ? AND id = ? AND status = "prepared"'
        );
        $statement->execute([$journalEntryId, $supplierId, $batchId]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Účetní dávku se nepodařilo označit jako zaúčtovanou.');
        }
    }

    public function markNoChange(int $supplierId, int $batchId): void
    {
        $statement = $this->db->pdo()->prepare(
            'UPDATE payroll_posting_batches
                SET status = "no_change", posted_at = NOW()
              WHERE supplier_id = ? AND id = ? AND status = "prepared"'
        );
        $statement->execute([$supplierId, $batchId]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Bezezměnovou účetní dávku se nepodařilo dokončit.');
        }
    }

    /**
     * @return list<array{
     *   allocation_key:string,
     *   account_code:string,
     *   signed_minor:int,
     *   description:string,
     *   cost_center?:string
     * }>
     */
    private function allocations(int $supplierId, int $batchId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT allocation_key, account_code, signed_minor, description,
                    cost_center, dimensions
               FROM payroll_posting_allocations
              WHERE supplier_id = ? AND batch_id = ?
              ORDER BY allocation_key'
        );
        $statement->execute([$supplierId, $batchId]);

        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException(
                    'Databáze vrátila neplatnou účetní alokaci.',
                );
            }
            $allocation = [
                'allocation_key' => self::databaseString(
                    $row['allocation_key'] ?? null,
                    'allocation_key',
                ),
                'account_code' => self::databaseString(
                    $row['account_code'] ?? null,
                    'account_code',
                ),
                'signed_minor' => self::databaseInt(
                    $row['signed_minor'] ?? null,
                    'signed_minor',
                ),
                'description' => self::databaseString(
                    $row['description'] ?? null,
                    'description',
                ),
            ];
            // Klíč se dosazuje jen když středisko opravdu je — alokace dávek
            // bez střediska tak zůstávají tvarově shodné s tím, co postavil
            // PayrollPostingLineBuilder, a `target_hash` se nerozejde.
            if (($row['cost_center'] ?? null) !== null) {
                $allocation['cost_center'] = self::databaseString(
                    $row['cost_center'],
                    'cost_center',
                );
            }
            if (($row['dimensions'] ?? null) !== null) {
                $allocation['dimensions'] = self::databaseDimensions($row['dimensions']);
            }
            $result[] = $allocation;
        }

        return $result;
    }

    /**
     * Které dvojice typ → hodnota firemní dimenze firma dnes NEMŮŽE použít.
     *
     * Hodnota je zmrazená ve snapshotu revize. Mezitím mohla být smazána
     * (zápis deníku by spadl na FK), převedena pod jiný typ, nebo firma
     * opustila skupinu firem a hodnota skupiny jí už nepatří.
     *
     * @param list<array{type_id:int,value_id:int}> $pairs
     * @return list<array{type_id:int,value_id:int}>
     */
    public function unusableDimensionValues(int $supplierId, array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }
        $valueIds = array_values(array_unique(array_column($pairs, 'value_id')));
        $statement = $this->db->pdo()->prepare(
            'SELECT value.type_id, value.id
               FROM dimension_values value
               JOIN supplier firm ON firm.id = ?
              WHERE value.id IN (' . implode(',', array_fill(0, count($valueIds), '?')) . ')
                AND (value.supplier_id = firm.id
                     OR (value.supplier_group_id IS NOT NULL
                         AND value.supplier_group_id = firm.supplier_group_id))'
        );
        $statement->execute([$supplierId, ...$valueIds]);
        $usable = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $usable[(int) $row['id']] = (int) $row['type_id'];
        }
        $result = [];
        foreach ($pairs as $pair) {
            if (($usable[$pair['value_id']] ?? null) !== $pair['type_id']) {
                $result[] = $pair;
            }
        }

        return $result;
    }

    /** @return array<int,int> typ firemní dimenze → hodnota */
    private static function databaseDimensions(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($decoded) || $decoded === []) {
            throw new \UnexpectedValueException('Databáze vrátila neplatné dimenze alokace.');
        }
        $result = [];
        foreach ($decoded as $typeId => $valueId) {
            if (!is_int($typeId) || !is_int($valueId)) {
                throw new \UnexpectedValueException('Databáze vrátila neplatné dimenze alokace.');
            }
            $result[$typeId] = $valueId;
        }
        ksort($result, SORT_NUMERIC);

        return $result;
    }

    private static function databaseInt(mixed $value, string $field): int
    {
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není celé číslo.",
            );
        }
        $normalized = filter_var($value, FILTER_VALIDATE_INT);
        if ($normalized === false) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není celé číslo.",
            );
        }

        return $normalized;
    }

    private static function nullableDatabaseInt(mixed $value, string $field): ?int
    {
        return $value === null ? null : self::databaseInt($value, $field);
    }

    private static function databaseString(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není text.",
            );
        }

        return $value;
    }

    private static function databaseHash(mixed $value, string $field): string
    {
        $hash = self::databaseString($value, $field);
        if (preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není SHA-256.",
            );
        }

        return $hash;
    }

    private function rollBack(
        bool $ownTransaction,
        ?string $savepoint,
    ): void
    {
        $pdo = $this->db->pdo();
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        } elseif ($savepoint !== null && $pdo->inTransaction()) {
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
    }
}
