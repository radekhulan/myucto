<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Cash;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Daňový režim pokladního dokladu (rozpad DPH, 343) má jen plátce k datu plnění.
 * Neplátce ani identifikovaná osoba si z hotovostního nákupu DPH neodečte a tržbu
 * s DPH nevede, rozhoduje stav k DUZP, ne dnešní stav firmy.
 */
#[Group('integration')]
final class CashNonPayerVatModeTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const YEAR = 2099;

    private Connection $db;
    private CashDocumentService $service;
    private CashRegisterService $registers;
    private VatLedgerService $ledger;
    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 5);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->service = $container->get(CashDocumentService::class);
            $this->registers = $container->get(CashRegisterService::class);
            $this->ledger = $container->get(VatLedgerService::class);
            $periods = $container->get(AccountingPeriodRepository::class);
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($sourceSupplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier / user.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $seeder->seedForSupplier($this->supplierId);
        $periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        // Plátce do konce června, od července identifikovaná osoba.
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);
        $this->setVatPayerAt($pdo, $this->supplierId, self::YEAR . '-07-01', false, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testVatModeRejectedWhenNotPayerAtTaxDate(): void
    {
        $reg = $this->makeRegister();
        try {
            $this->service->create($this->supplierId, $this->purchase($reg, self::YEAR . '-08-10'), $this->userId);
            self::fail('Identifikovaná osoba nesmí uložit pokladní nákup s DPH.');
        } catch (CashException $e) {
            self::assertSame('not_vat_payer_at_date', $e->errorCode);
            self::assertStringContainsString('10. 8. 2099', $e->getMessage());
        }

        $res = $this->service->create($this->supplierId, [
            'register_id' => $reg, 'purpose' => 'purchase', 'doc_type' => 'out',
            'issue_date' => self::YEAR . '-08-10', 'description' => 'Nákup bez DPH',
            'total_amount' => 1210.00, 'vat_mode' => 'none',
        ], $this->userId);
        self::assertSame('posted', $res['status'], 'Stejný nákup bez DPH projde.');
    }

    public function testVatModeAllowedWhilePayerAtTaxDate(): void
    {
        $reg = $this->makeRegister();
        $res = $this->service->create($this->supplierId, $this->purchase($reg, self::YEAR . '-06-10'), $this->userId);
        self::assertSame('posted', $res['status'], 'K červnovému DUZP byla firma plátcem.');
    }

    public function testDraftCannotBePostedAfterPayerStatusEnds(): void
    {
        $reg = $this->makeRegister();
        $res = $this->service->create(
            $this->supplierId,
            ['post' => false] + $this->purchase($reg, self::YEAR . '-06-20'),
            $this->userId,
        );
        // Zpětná registrace: plátcovství skončilo už v půli června.
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, self::YEAR . '-06-15', false);

        $this->expectException(CashException::class);
        $this->expectExceptionMessageMatches('/plátcem DPH/');
        $this->service->post($this->supplierId, $res['id'], $this->userId);
    }

    public function testLedgerSkipsCashPurchaseOutsidePayerPeriod(): void
    {
        $reg = $this->makeRegister();
        $this->service->create($this->supplierId, $this->purchase($reg, self::YEAR . '-06-20'), $this->userId);
        self::assertCount(1, $this->cashRows(), 'Plátce: odpočet z hotovostního nákupu je v evidenci.');

        // Plátcovství zpětně skončilo před DUZP: evidence odpočet nesmí nést.
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, self::YEAR . '-06-15', false);
        self::assertCount(0, $this->cashRows(), 'Neplátce k DUZP: nákup do evidence DPH nepatří.');
    }

    /** @return list<array<string,mixed>> */
    private function cashRows(): array
    {
        $rows = [];
        foreach ($this->ledger->rows($this->supplierId, self::YEAR . '-06-01', self::YEAR . '-06-30') as $r) {
            if (($r['document_kind'] ?? '') === 'cash') {
                $rows[] = $r;
            }
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    private function purchase(int $registerId, string $date): array
    {
        return [
            'register_id' => $registerId,
            'purpose' => 'purchase',
            'doc_type' => 'out',
            'issue_date' => $date,
            'tax_date' => $date,
            'description' => 'Hotovostní nákup',
            'total_amount' => 1210.00,
            'vat_mode' => 'vat',
            'vat_lines' => [['vat_rate' => 21, 'base_amount' => 1000.00, 'vat_amount' => 210.00]],
        ];
    }

    private function makeRegister(): int
    {
        return $this->registers->create($this->supplierId, [
            'name' => 'Pokladna neplátce ' . uniqid(),
            'account_code' => '211',
            'currency_code' => 'CZK',
            'is_default' => true,
        ]);
    }
}
