<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\BalanceDayFxRate;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Krok Kurzové rozdíly (vyhláška 500) s kurzem, který k rozvahovému dni neplatí:
 * uzávěrka před vyhlášením kurzu ČNB k 31. 12. dostane jen poslední známý kurz.
 * Takové přecenění se nezaúčtuje bez výslovného potvrzení s odůvodněním.
 * Klient ČNB je podvržený, aby test nešel na síť.
 */
#[Group('integration')]
final class FxBalanceDayRateTest extends TestCase
{
    private const YEAR = 2098;
    private const ENDS_ON = '2098-12-31';

    private Connection $db;
    private PostingService $posting;
    private AccountingPeriodRepository $periods;
    private ChartOfAccountsSeeder $seeder;
    private \DI\Container $container;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;
    private int $eurId = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        if (!$container instanceof \DI\Container) {
            self::markTestSkipped('Kontejner nepodporuje podvržení služby.');
        }
        $this->container = $container;
        $this->db = $container->get(Connection::class);
        $this->posting = $container->get(PostingService::class);
        $this->periods = $container->get(AccountingPeriodRepository::class);
        $this->seeder = $container->get(ChartOfAccountsSeeder::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT 'Synthetic balance day FX','Test 1','Test','10000','fx-balance-day@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry' FROM supplier ORDER BY id LIMIT 1");
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->seeder->seedForSupplier($this->supplierId);
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::ENDS_ON);
        $pdo->prepare("INSERT INTO currencies(supplier_id,code,label,symbol,name_cs,name_en,decimals,is_active,is_default) VALUES (?,'EUR','EUR','EUR','Euro','Euro',2,1,0)")
            ->execute([$this->supplierId]);
        $this->eurId = (int) $pdo->lastInsertId();
        $this->postEurInvoice();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testRateOlderThanBalanceDayIsRefusedWithPathToResolve(): void
    {
        $closing = $this->closingWithRate('2098-12-15');
        $closing->start($this->supplierId, $this->periodId, $this->rv(), $this->meta());

        $preview = $closing->fxPreview($this->supplierId, $this->periodId);
        self::assertTrue($preview['rate_info'][0]['stale']);
        self::assertSame(self::ENDS_ON, $preview['rate_info'][0]['expected_rate_date']);

        try {
            $closing->runFxRevaluation($this->supplierId, $this->periodId, [], $this->rv(), $this->meta());
            self::fail('Přecenění kurzem, který k rozvahovému dni neplatí, se nesmí zaúčtovat bez potvrzení.');
        } catch (ClosingException $e) {
            self::assertSame(BalanceDayFxRate::ERROR_CODE, $e->errorCode);
            self::assertSame('2098-12-15', $e->details['rates'][0]['rate_date']);
        }
        self::assertSame(0, $this->fxEntries());
    }

    public function testConfirmedStaleRateIsPostedAndAudited(): void
    {
        $closing = $this->closingWithRate('2098-12-15');
        $closing->start($this->supplierId, $this->periodId, $this->rv(), $this->meta());
        $reason = 'Mezitímní uzávěrka pro banku, po vyhlášení kurzu se přecení znovu.';

        $result = $closing->runFxRevaluation($this->supplierId, $this->periodId, [], $this->rv(), $this->meta(), ['stale_rate_reason' => $reason]);

        self::assertNotEmpty($result['entry_ids']);
        $stmt = $this->db->pdo()->prepare("SELECT payload FROM accounting_closing_steps WHERE supplier_id=? AND period_id=? AND step_key='fx_revaluation'");
        $stmt->execute([$this->supplierId, $this->periodId]);
        $payload = json_decode((string) $stmt->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($reason, $payload['stale_rate_confirmation']['reason']);
        self::assertSame($this->userId, $payload['stale_rate_confirmation']['confirmed_by']);
        $audit = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id=? AND action='accounting.fx_revalued' ORDER BY id DESC LIMIT 1");
        $audit->execute([$this->supplierId]);
        $logged = json_decode((string) $audit->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($reason, $logged['stale_rate_confirmation']['reason']);
        self::assertSame('2098-12-15', $logged['stale_rate_confirmation']['rates'][0]['rate_date']);
    }

    public function testRateForBalanceDayNeedsNoConfirmation(): void
    {
        $closing = $this->closingWithRate(self::ENDS_ON);
        $closing->start($this->supplierId, $this->periodId, $this->rv(), $this->meta());

        $result = $closing->runFxRevaluation($this->supplierId, $this->periodId, [], $this->rv(), $this->meta());

        self::assertNotEmpty($result['entry_ids']);
    }

    private function closingWithRate(string $rateDate): ClosingService
    {
        $cnb = $this->createStub(CnbExchangeRateClient::class);
        $cnb->method('getRate')->willReturn(['rate' => 25.10, 'rate_date' => $rateDate, 'fallback_used' => $rateDate !== self::ENDS_ON, 'source' => 'last_known']);
        $this->container->set(CnbExchangeRateClient::class, $cnb);
        return $this->container->get(ClosingService::class);
    }

    private function postEurInvoice(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,currency_default_id,is_customer,is_vendor)
            SELECT id,'Synthetic EU customer','Test','Test','10000',country_id,'eu-customer@example.com',?,1,0 FROM supplier WHERE id=?")->execute([$this->eurId, $this->supplierId]);
        $clientId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoices(supplier_id,varsymbol,invoice_type,client_id,issue_date,tax_date,due_date,currency_id,exchange_rate,reverse_charge,total_without_vat,total_vat,total_with_vat,status,vat_classification_code,created_by)
            VALUES (?,'2098000901','invoice',?,'2098-06-15','2098-06-15','2098-06-30',?,24.5,0,1000,0,1000,'issued','1',?)")
            ->execute([$this->supplierId, $clientId, $this->eurId, $this->userId]);
        $invoiceId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoice_items(invoice_id,description,quantity,unit,unit_price_without_vat,vat_rate_id,vat_rate_snapshot,total_without_vat,total_vat,total_with_vat,order_index)
            VALUES (?,'Synthetic service',1,'ks',1000,(SELECT id FROM vat_rates ORDER BY id LIMIT 1),0,1000,0,1000,0)")->execute([$invoiceId]);
        $this->posting->postDocument($this->supplierId, 'invoice', $invoiceId, $this->posting->buildFromInvoice($this->supplierId, $invoiceId), [
            'entry_date' => '2098-06-15',
            'posted_by' => $this->userId,
        ]);
    }

    private function fxEntries(): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id=? AND source_type='fx_revaluation'");
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    private function rv(): int
    {
        return (int) $this->periods->findById($this->supplierId, $this->periodId)['row_version'];
    }

    /** @return array{user_id:int, posted_by:int} */
    private function meta(): array
    {
        return ['user_id' => $this->userId, 'posted_by' => $this->userId];
    }
}
