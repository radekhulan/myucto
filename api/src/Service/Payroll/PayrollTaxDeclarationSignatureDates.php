<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use DateTimeImmutable;
use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollPeopleRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\People\PayrollPersonDataGapCatalog;
use PDO;

final class PayrollTaxDeclarationSignatureDates
{
    public const BATCH_SIZE = 100;
    private const SAVEPOINT = 'payroll_declaration_signature_dates';

    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $activity,
    ) {}

    /** @return array{items:list<array<string,mixed>>,next_after_id:?int,total:int} */
    public function preview(int $supplierId, ?string $period, int $afterId, int $limit): array
    {
        $start = $period === null ? null : $period . '-01';
        if ($start !== null && !IsoDate::isValid($start)) {
            throw new \InvalidArgumentException('Období musí být ve formátu RRRR-MM.');
        }
        $end = $start === null ? null : (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');
        $predicate = PayrollPersonDataGapCatalog::declarationSignatureMissingPredicate('declaration', $start, $end);
        $where = ' FROM payroll_person_tax_declarations declaration FORCE INDEX (uq_pp_tax_declaration_supplier_id)
                   WHERE declaration.supplier_id = ? AND ' . $predicate;
        $pdo = $this->db->pdo();

        $count = $pdo->prepare('SELECT COUNT(*)' . $where);
        $count->execute([$supplierId]);

        $limit = max(1, min($limit, self::BATCH_SIZE));
        $rows = $pdo->prepare(
            'SELECT page.id, page.employee_id,
                    ' . PayrollPeopleRepository::fullNameExpression() . ' AS full_name,
                    (SELECT emp.code FROM payroll_employments emp
                      WHERE emp.supplier_id = page.supplier_id AND emp.employee_id = page.employee_id
                      ORDER BY emp.is_primary DESC, emp.id LIMIT 1) AS employee_number,
                    page.effective_from, page.effective_to, page.row_version, page.effective_from AS suggested_signed_on
               FROM (
                    SELECT declaration.id, declaration.supplier_id, declaration.employee_id,
                           declaration.effective_from, declaration.effective_to, declaration.row_version'
                       . $where . '
                       AND declaration.id > ?
                     ORDER BY declaration.id
                     LIMIT ' . ($limit + 1) . '
               ) page
               JOIN payroll_employees employee
                 ON employee.supplier_id = page.supplier_id AND employee.id = page.employee_id
              ORDER BY page.id'
        );
        $rows->execute([$supplierId, max(0, $afterId)]);
        $items = $rows->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($items) > $limit;
        if ($hasMore) {
            array_pop($items);
        }
        foreach ($items as &$item) {
            $item['id'] = (int) $item['id'];
            $item['employee_id'] = (int) $item['employee_id'];
            $item['row_version'] = (int) $item['row_version'];
        }
        unset($item);

        return [
            'items' => $items,
            'next_after_id' => $hasMore ? $items[array_key_last($items)]['id'] : null,
            'total' => (int) $count->fetchColumn(),
        ];
    }

    /** @param list<mixed> $items */
    public function apply(int $supplierId, array $items, int $userId, ?string $ip, ?string $userAgent): int
    {
        $commands = $this->validatedRows($items);
        $pdo = $this->db->pdo();

        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $userId, $ip, $userAgent, $commands): int {
            $own = !$pdo->inTransaction();
            if ($own) {
                $pdo->beginTransaction();
            } else {
                $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
            }

            try {
                $ids = array_keys($commands);
                $rows = $this->lockDeclarations($supplierId, $ids);
                $this->assertWritable($commands, $rows);

                $set = implode(' ', array_fill(0, count($commands), 'WHEN ? THEN ?'));
                $params = [];
                foreach ($commands as $id => $command) {
                    array_push($params, $id, $command['signed_on']);
                }
                $placeholders = implode(',', array_fill(0, count($commands), '?'));
                $update = $pdo->prepare(
                    "UPDATE payroll_person_tax_declarations
                        SET signed_on = CASE id {$set} END,
                            row_version = row_version + 1,
                            updated_by = ?
                      WHERE supplier_id = ? AND id IN ({$placeholders}) AND signed_on IS NULL"
                );
                $update->execute([...$params, $userId, $supplierId, ...$ids]);
                if ($update->rowCount() !== count($commands)) {
                    throw new PayrollTaxDeclarationSignatureDatesException(
                        'stale_row_version',
                        'Prohlášení se mezitím změnilo. Obnovte seznam a zkontrolujte data podpisu.',
                        409,
                    );
                }

                foreach ($commands as $id => $command) {
                    $this->activity->log(
                        'payroll.tax_declaration_signature_date_filled',
                        $userId,
                        'payroll_employee',
                        (int) $rows[$id]['employee_id'],
                        [
                            'declaration_id' => $id,
                            'signed_on_before' => null,
                            'signed_on_after' => $command['signed_on'],
                            'source' => 'bulk_signature_date_fill',
                        ],
                        $ip,
                        $userAgent,
                        $supplierId,
                    );
                }
                if ($own) {
                    $pdo->commit();
                } else {
                    $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
                }

                return count($commands);
            } catch (\Throwable $exception) {
                if (TransactionFailure::rollbackIfAborted($pdo, $exception)) {
                    throw $exception;
                }
                if ($own) {
                    $pdo->rollBack();
                } else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                    $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
                }
                throw $exception;
            }
        });
    }

    /** @param list<mixed> $items @return array<int,array{index:int,version:int,signed_on:string,late_confirmed:bool}> */
    private function validatedRows(array $items): array
    {
        if ($items === [] || count($items) > self::BATCH_SIZE) {
            throw new PayrollTaxDeclarationSignatureDatesException(
                'validation_failed',
                'Vyberte 1 až 100 prohlášení k doplnění data.',
                422,
            );
        }
        $today = date('Y-m-d');
        $commands = [];
        $errors = [];
        foreach ($items as $index => $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $version = is_array($item) ? ($item['row_version'] ?? null) : null;
            $signedOn = is_array($item) ? ($item['signed_on'] ?? null) : null;
            $confirmed = is_array($item) ? ($item['acknowledge_late_signature'] ?? false) : false;
            if (!is_int($id) || $id <= 0 || !is_int($version) || $version <= 0 || isset($commands[$id])) {
                $errors["items.{$index}.id"] = ['Každé prohlášení uveďte jednou, včetně aktuální verze záznamu.'];
                continue;
            }
            if (!is_string($signedOn) || !IsoDate::isValid($signedOn) || $signedOn < '1000-01-01' || $signedOn > $today) {
                $errors["items.{$index}.signed_on"] = ['Zadejte platné datum podpisu, které není v budoucnosti.'];
                continue;
            }
            if (!is_bool($confirmed)) {
                $errors["items.{$index}.acknowledge_late_signature"] = ['Potvrzení pozdního podpisu musí být ano nebo ne.'];
                continue;
            }
            $commands[$id] = ['index' => $index, 'version' => $version, 'signed_on' => $signedOn, 'late_confirmed' => $confirmed];
        }
        if ($errors !== []) {
            throw new PayrollTaxDeclarationSignatureDatesException(
                'validation_failed',
                'Zkontrolujte údaje u označených prohlášení.',
                422,
                $errors,
            );
        }

        return $commands;
    }

    /** @param list<int> $ids @return array<int,array<string,mixed>> */
    private function lockDeclarations(int $supplierId, array $ids): array
    {
        $pdo = $this->db->pdo();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $persons = $pdo->prepare(
            "SELECT DISTINCT employee_id FROM payroll_person_tax_declarations
              WHERE supplier_id = ? AND id IN ({$placeholders})"
        );
        $persons->execute([$supplierId, ...$ids]);
        $employeeIds = $persons->fetchAll(PDO::FETCH_COLUMN);
        if ($employeeIds === []) {
            return [];
        }

        $employeePlaceholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $locks = $pdo->prepare(
            "SELECT id FROM payroll_employees WHERE supplier_id = ? AND id IN ({$employeePlaceholders}) ORDER BY id FOR UPDATE"
        );
        $locks->execute([$supplierId, ...$employeeIds]);
        $locks->closeCursor();

        $predicate = PayrollPersonDataGapCatalog::declarationSignatureMissingPredicate('declaration');
        $stmt = $pdo->prepare(
            "SELECT declaration.id, declaration.employee_id, declaration.effective_from, declaration.row_version
               FROM payroll_person_tax_declarations declaration
              WHERE declaration.supplier_id = ? AND declaration.id IN ({$placeholders})
                AND declaration.employee_id IN ({$employeePlaceholders}) AND {$predicate}
              ORDER BY declaration.id FOR UPDATE"
        );
        $stmt->execute([$supplierId, ...$ids, ...$employeeIds]);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }

    /**
     * @param array<int,array{index:int,version:int,signed_on:string,late_confirmed:bool}> $commands
     * @param array<int,array<string,mixed>> $rows
     */
    private function assertWritable(array $commands, array $rows): void
    {
        $stale = [];
        $late = [];
        foreach ($commands as $id => $command) {
            $row = $rows[$id] ?? null;
            $index = $command['index'];
            if ($row === null || (int) $row['row_version'] !== $command['version']) {
                $stale["items.{$index}.row_version"] = ['Prohlášení už není možné doplnit z tohoto náhledu.'];
            } elseif (!$command['late_confirmed'] && substr($command['signed_on'], 0, 7) > substr($row['effective_from'], 0, 7)) {
                $late["items.{$index}.signed_on"] = ['Podpis je až v pozdějším měsíci. Pro dřívější měsíce nedokládá podepsané prohlášení.'];
            }
        }
        if ($stale !== []) {
            throw new PayrollTaxDeclarationSignatureDatesException(
                'stale_row_version',
                'Prohlášení se mezitím změnilo. Obnovte seznam a zkontrolujte data podpisu.',
                409,
                $stale,
            );
        }
        if ($late !== []) {
            throw new PayrollTaxDeclarationSignatureDatesException(
                'late_signature_confirmation_required',
                'Potvrďte, že zadané pozdější datum odpovídá skutečnému podpisu.',
                409,
                $late,
            );
        }
    }
}
