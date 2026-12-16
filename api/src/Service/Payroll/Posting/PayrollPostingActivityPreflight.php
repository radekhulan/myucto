<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Posting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleEngine;
use MyInvoice\Service\Accounting\Dimension\DimensionStamper;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionSourcePolicy;

final class PayrollPostingActivityPreflight
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingFrameworkService $frameworks,
        private readonly AccountingModeRepository $modes,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly PayrollPostingLineBuilder $lineBuilder,
    ) {}

    public function activityType(int $supplierId, string $postingDate): ?int
    {
        if ($this->modes->forYear($supplierId, (int) substr($postingDate, 0, 4)) !== 'double_entry'
            || $this->frameworks->forDate($supplierId, $postingDate) !== AccountingFrameworkService::CZ_504
        ) {
            return null;
        }
        $statement = $this->db->pdo()->prepare(
            "SELECT id FROM dimension_types WHERE supplier_id = ? AND system_key = 'activity'",
        );
        $statement->execute([$supplierId]);

        return (int) $statement->fetchColumn() ?: null;
    }

    /** @return list<int> ID vztahů, 0 pro účetní řádek bez přiřazeného vztahu. */
    public function missing(int $supplierId, string $postingDate, int $typeId, array $snapshot, ?array $dryRun): array
    {
        $sets = $dryRun['statutory']['posting_sets'] ?? null;
        if ($sets === null) {
            return [];
        }
        $preview = $this->lineBuilder->build($snapshot, $dryRun, $sets, $snapshot['employer']['accounting_accounts']);
        $accountIds = $this->accounts->codeToIdMap($supplierId, $postingDate);
        $rule = SystemDimensionSourcePolicy::activityRule($typeId);
        $lines = [];
        foreach ($preview->targetAllocations as $allocation) {
            $code = $allocation['account_code'];
            if (!isset($accountIds[$code])) {
                continue;
            }
            $lines[] = [
                'account_id' => (int) $accountIds[$code]['id'],
                'account_code' => $code,
                'side' => $allocation['signed_minor'] > 0 ? 'debit' : 'credit',
                'amount' => bcdiv((string) abs($allocation['signed_minor']), '100', 2),
                'cost_center' => $allocation['cost_center'] ?? null,
                'project_id' => null,
                'dimensions' => $allocation['dimensions'] ?? [],
                'allocation_key' => $allocation['allocation_key'],
            ];
        }
        $resolved = (new DimensionStamper($this->db))->stamp($supplierId, 'payroll', null, $lines, null, $postingDate);
        $missing = [];
        foreach ($resolved as $line) {
            if (DimensionRuleEngine::apply([$rule], [$line], $postingDate, null, false)['violations'] === []) {
                continue;
            }
            preg_match('/(?:^|:)employment:(\d+):/', $line['allocation_key'], $match);
            $missing[(int) ($match[1] ?? 0)] = true;
        }

        return array_keys($missing);
    }
}
