<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use PDO;

/** @phpstan-import-type AgreementTemplateInput from \MyInvoice\Service\Payroll\PayrollEmploymentValidator */
final class PayrollAgreementTemplateRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
    ) {}

    /** @return list<array<string,mixed>> */
    public function listForSupplier(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, name, active, relation_type, remuneration_type, hourly_rate_minor,
                    monthly_gross_minor, weekly_hours, work_place, regular_workplace, row_version
               FROM payroll_agreement_templates
              WHERE supplier_id = ? ORDER BY active DESC, name, id'
        );
        $stmt->execute([$supplierId]);

        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['active'] = (bool) $row['active'];
            $row['row_version'] = (int) $row['row_version'];
            foreach (['hourly_rate_minor', 'monthly_gross_minor'] as $field) {
                $row[$field] = $row[$field] === null ? null : (int) $row[$field];
            }
            $row['weekly_hours'] = $row['weekly_hours'] === null ? null : (string) $row['weekly_hours'];
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param AgreementTemplateInput $data @return array<string,mixed> */
    public function create(int $supplierId, array $data, ?int $userId): array
    {
        return $this->mutate(function (PDO $pdo) use ($supplierId, $data, $userId): array {
            $pdo->prepare(
                'INSERT INTO payroll_agreement_templates
                    (supplier_id, name, active, relation_type, remuneration_type, hourly_rate_minor,
                     monthly_gross_minor, weekly_hours, work_place, regular_workplace)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$supplierId, ...self::values($data)]);
            $id = (int) $pdo->lastInsertId();
            $this->audit('created', $supplierId, $id, $userId, 1, $data['active']);
            return ['id' => $id, 'row_version' => 1] + $data;
        });
    }

    /** @param AgreementTemplateInput $data @return array<string,mixed>|null */
    public function update(int $supplierId, int $id, int $version, array $data, ?int $userId): ?array
    {
        return $this->mutate(function (PDO $pdo) use ($supplierId, $id, $version, $data, $userId): ?array {
            $stmt = $pdo->prepare(
                'UPDATE payroll_agreement_templates
                    SET name = ?, active = ?, relation_type = ?, remuneration_type = ?, hourly_rate_minor = ?,
                        monthly_gross_minor = ?, weekly_hours = ?, work_place = ?, regular_workplace = ?,
                        row_version = row_version + 1
                  WHERE supplier_id = ? AND id = ? AND row_version = ?'
            );
            $stmt->execute([...self::values($data), $supplierId, $id, $version]);
            if ($stmt->rowCount() !== 1) {
                return null;
            }
            $this->audit('updated', $supplierId, $id, $userId, $version + 1, $data['active']);
            return ['id' => $id, 'row_version' => $version + 1] + $data;
        });
    }

    public function delete(int $supplierId, int $id, int $version, ?int $userId): bool
    {
        return $this->mutate(function (PDO $pdo) use ($supplierId, $id, $version, $userId): bool {
            $stmt = $pdo->prepare('DELETE FROM payroll_agreement_templates WHERE supplier_id = ? AND id = ? AND row_version = ?');
            $stmt->execute([$supplierId, $id, $version]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            $this->audit('deleted', $supplierId, $id, $userId, $version, null);
            return true;
        });
    }

    public function version(int $supplierId, int $id): ?int
    {
        $stmt = $this->db->pdo()->prepare('SELECT row_version FROM payroll_agreement_templates WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $id]);
        $version = $stmt->fetchColumn();
        return $version === false ? null : (int) $version;
    }

    /** @param AgreementTemplateInput $data @return list<string|int|null> */
    private static function values(array $data): array
    {
        return [
            $data['name'], (int) $data['active'], $data['relation_type'], $data['remuneration_type'],
            $data['hourly_rate_minor'], $data['monthly_gross_minor'], $data['weekly_hours'],
            $data['work_place'], $data['regular_workplace'],
        ];
    }

    private function audit(string $action, int $supplierId, int $id, ?int $userId, int $version, ?bool $active): void
    {
        $this->logger->log(
            'payroll.agreement_template.' . $action,
            $userId,
            'payroll_agreement_template',
            $id,
            ['row_version' => $version, 'active' => $active],
            supplierId: $supplierId,
        );
    }

    /**
     * @template T
     * @param callable(PDO):T $operation
     * @return T
     */
    private function mutate(callable $operation): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $operation($pdo);
        }
        return TransactionFailure::retrying($pdo, function () use ($pdo, $operation): mixed {
            $pdo->beginTransaction();
            try {
                $result = $operation($pdo);
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });
    }
}
