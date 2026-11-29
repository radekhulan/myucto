<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\License\LicenseClient;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\License\LicenseTokenVerifier;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class CrmActionItemDismissalTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private int $supplierId;
    private int $userId;

    protected function setUp(): void
    {
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        self::assertGreaterThan(0, $this->userId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
            $this->db->close();
        }
    }

    public function testHistoricalDismissalLeavesNewAccountingPeriodProblemVisible(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', accounting_enabled = 1 WHERE id = ?")
            ->execute([$this->supplierId]);
        $crm = new CrmAggregationService($this->db);
        $type = 'accounting_period_missing';
        self::assertSame('Založ účetní období', $this->item($crm, $type)['title'] ?? null);

        $crm->dismissActionItem($this->supplierId, $this->userId, $type, 'historical');
        self::assertNull($this->item($crm, $type));

        $year = (int) date('Y') - 1;
        $pdo->prepare(
            "INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
             VALUES (?, ?, ?, ?, 'open')"
        )->execute([$this->supplierId, $year, "$year-01-01", "$year-12-31"]);
        self::assertSame('Otevři účetní období pro letošek', $this->item($crm, $type)['title'] ?? null);
    }

    public function testLicenseDismissalPersistsAndAllowsNewWarning(): void
    {
        $this->setTrialStart('-90 days');
        $crm = $this->licenseCrm();
        $type = 'license';
        self::assertSame('Zkušební období skončilo', $this->item($crm, $type)['title'] ?? null);
        foreach (['day', 'week', 'forever'] as $mode) {
            $crm->dismissActionItem($this->supplierId, $this->userId, $type, $mode);
            self::assertNull($this->item($crm, $type), $mode);
            $crm->restoreActionItem($this->supplierId, $this->userId, $type);
            self::assertNotNull($this->item($crm, $type), $mode);
        }

        $crm->dismissActionItem($this->supplierId, $this->userId, $type, 'historical');
        self::assertNull($this->item($crm, $type));

        $this->setTrialStart('-58 days');
        self::assertSame('Zkušební období končí', $this->item($this->licenseCrm(), $type)['title'] ?? null);
    }

    private function setTrialStart(string $offset): void
    {
        $this->db->pdo()->prepare(
            'UPDATE license SET license_key = NULL, token = NULL, token_payload = NULL, trial_started_at = ? WHERE id = 1'
        )->execute([(new \DateTimeImmutable($offset))->format('Y-m-d H:i:s')]);
    }

    private function licenseCrm(): CrmAggregationService
    {
        return new CrmAggregationService($this->db, license: new LicenseService(
            $this->db,
            new Config([]),
            new LicenseTokenVerifier(),
            $this->createStub(LicenseClient::class),
        ));
    }

    private function item(CrmAggregationService $crm, string $type): ?array
    {
        foreach ($crm->actionItems($this->supplierId, $this->userId)['items'] as $item) {
            if ($item['type'] === $type) {
                return $item;
            }
        }
        return null;
    }
}
