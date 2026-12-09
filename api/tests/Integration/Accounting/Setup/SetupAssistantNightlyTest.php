<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Setup;

use MyInvoice\Repository\AccountingSetupRepository;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Setup\AccountingSetupNightlyAnalysis;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Noční příprava návrhů: firma bez historie se přeskočí, nedávný běh se neopakuje,
 * běžící úloha má přednost a bez nových dokladů se analýza nespouští.
 */
#[Group('integration')]
final class SetupAssistantNightlyTest extends BankPostingTestCase
{
    public function testNightlyAnalysisRunsOnlyWhenItCanBringSomethingNew(): void
    {
        $nightly = $this->container->get(AccountingSetupNightlyAnalysis::class);
        $now = new \DateTimeImmutable();
        $supplierId = $this->cloneSupplier('double_entry');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplierId);
        $periodId = $this->periods->create($supplierId, (int) $now->format('Y'), $now->format('Y') . '-01-01', $now->format('Y') . '-12-31');
        $this->db->pdo()->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->userId, $supplierId]);
        self::assertSame('little_history', $nightly->skipReason($supplierId, $now));

        $this->db->pdo()->prepare(
            "INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, description, source_type, source_id, posted_at, posted_by)
             SELECT ?, ?, CURDATE(), CONCAT('SYN-', seq), 'Syntetický doklad', 'purchase_invoice', 900000 + seq, NOW(), ?
               FROM (SELECT 1 seq UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7
                     UNION SELECT 8 UNION SELECT 9 UNION SELECT 10 UNION SELECT 11 UNION SELECT 12 UNION SELECT 13 UNION SELECT 14
                     UNION SELECT 15 UNION SELECT 16 UNION SELECT 17 UNION SELECT 18 UNION SELECT 19 UNION SELECT 20) s"
        )->execute([$supplierId, $periodId, $this->userId]);
        self::assertNull($nightly->skipReason($supplierId, $now));

        $jobs = $this->container->get(ImportJobRepository::class);
        $running = $jobs->create($supplierId, 'accounting_history_reclassification', [], $this->userId);
        $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'running', started_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$running]);
        self::assertSame('busy', $nightly->skipReason($supplierId, $now));
        $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'completed' WHERE id = ?")->execute([$running]);

        $setup = $this->container->get(AccountingSetupRepository::class);
        $job = $jobs->create($supplierId, 'accounting_setup_analysis', [], $this->userId);
        $runId = $setup->createRun($supplierId, $job, [], 1, $this->userId);
        $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'completed' WHERE id = ?")->execute([$job]);
        self::assertSame('recent_run', $nightly->skipReason($supplierId, $now));
        self::assertSame('no_new_documents', $nightly->skipReason($supplierId, $now->modify('+31 days')));

        $this->db->pdo()->prepare('UPDATE accounting_setup_runs SET created_at = ? WHERE id = ?')
            ->execute([$now->modify('-40 days')->format('Y-m-d H:i:s'), $runId]);
        $this->statement(null, null, $supplierId);
        self::assertNull($nightly->skipReason($supplierId, $now), 'Nový výpis po posledním běhu je důvod analýzu zopakovat.');
        self::assertSame([$supplierId], $nightly->run([$supplierId], $now, true)['started']);
    }
}
