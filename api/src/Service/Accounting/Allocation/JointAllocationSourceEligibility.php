<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Allocation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease;

final class JointAllocationSourceEligibility
{
    public static function assert(array $line, string $targetDate, string $framework): void
    {
        if ($line['posted_at'] === null || $line['reversed_by'] !== null || in_array($line['source_type'], ['closing', 'opening'], true)
            || !in_array($line['account_type'], ['expense', 'revenue'], true)) {
            throw new JointAllocationException('allocation_source_ineligible', 'Alokovat lze účinný zaúčtovaný výsledkový řádek mimo uzávěrku a otevření.', 409);
        }
        if ($targetDate < $line['source_date']) {
            throw new JointAllocationException('allocation_backdating', 'Přeúčtování nesmí předcházet zdrojovému účetnímu případu.', 409);
        }
        if ($framework !== AccountingFrameworkService::CZ_504) {
            throw new JointAllocationException('allocation_framework_unsupported', 'Zdrojový řádek musí být zaúčtován v rámci 504.');
        }
        if (!empty($line['claim_batch_id']) || !empty($line['allocation_batch_id']) || !empty($line['cancellation_id'])) {
            throw new JointAllocationException('allocation_source_in_use', 'Řádek již patří k neměnné alokaci.', 409);
        }
        if (bccomp($line['amount'], '0', 2) === 0 && bccomp($line['amount_foreign'] ?? '0', '0', 2) === 0) {
            throw new JointAllocationException('allocation_empty_source', 'Zdrojový řádek nemá částku v účetní ani cizí měně.');
        }
    }

    /**
     * Ruční zúčtování fondu (i jeho storno) nelze alokovat: přeúčtování na stejném účtu vezme cílům vazbu na řádek
     * fondu a J6 by výnos z daru posoudila jako běžný výnos podle buňky klíče. Kritérium sdílí s J6
     * ({@see NonprofitManualFundRelease}). Zápisy modulu fondů chrání CapitalUseGuard.
     *
     * @param list<int> $lineIds
     * @return list<int> řádky, které jsou zúčtováním fondu
     */
    public static function fundReleaseLineIds(Connection $db, int $supplierId, array $lineIds, bool $lock): array
    {
        return array_keys(NonprofitManualFundRelease::releaseLines($db, $supplierId, $lineIds, $lock));
    }

    /** @param list<int> $lineIds */
    public static function assertNoFundRelease(Connection $db, int $supplierId, array $lineIds): void
    {
        $refused = self::fundReleaseLineIds($db, $supplierId, $lineIds, true);
        if ($refused !== []) {
            throw new JointAllocationException('allocation_source_fund_release',
                'Zúčtování fondu (výnos 648 proti řádku fondu) nelze společně alokovat. Činnost a předběžné daňové zařazení určete přímo na zápisu zúčtování.', 409,
                ['line_ids' => $refused]);
        }
    }
}
