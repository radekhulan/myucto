<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Report;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Report\ExternalVatFilingService;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Přiznání k DPH a hlášení podaná mimo MyÚčto: zápis za rozsah období, ochrana
 * podaného období, zámek účtování a auditní stopa.
 */
#[Group('integration')]
final class ExternalVatFilingServiceTest extends TestCase
{
    private const TODAY = '2092-02-10';

    private Connection $db;
    private ExternalVatFilingService $service;
    private \Psr\Container\ContainerInterface $container;
    private int $supplierId = 0;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->service = $this->container->get(ExternalVatFilingService::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,is_vat_payer,vat_period)
            SELECT 'Synthetic external VAT filing','Test 1','Test','10000','external-vat@example.com',country_id,default_currency_id,default_vat_rate_id,1,'monthly' FROM supplier ORDER BY id LIMIT 1");
        $this->supplierId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testRangeIsRecordedAsFiledProtectedLockedAndAudited(): void
    {
        $lookup = $this->container->get(FiledVatPeriodLookup::class);
        self::assertNull($lookup->describe($this->supplierId, '2091-05-10'));

        $result = $this->service->record($this->supplierId, ['dphdp3', 'dphkh1'], 'monthly', '2091-01', '2091-12', null,
            'Podáno z předchozího programu', null, [], self::TODAY);

        self::assertCount(24, $result['created']);
        self::assertSame([], $result['skipped']);
        self::assertSame('přiznání k DPH za 5/2091', $lookup->describe($this->supplierId, '2091-05-10'));
        self::assertSame('2091-12-31', $this->container->get(AccountingSupplierSettingsRepository::class)->getLockedUntil($this->supplierId));

        $row = $this->db->pdo()->prepare("SELECT status, submitted_at, submission_ref, summary_json FROM tax_submissions WHERE supplier_id=? AND form_code='dphdp3' AND period_year=2091 AND period_month=1");
        $row->execute([$this->supplierId]);
        $filed = $row->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('submitted', $filed['status']);
        self::assertSame('2091-02-26 00:00:00', $filed['submitted_at'], 'Bez data podání se uloží zákonný termín (25. 2. 2091 je neděle, posun na pondělí).');
        self::assertSame('Podáno mimo MyÚčto: Podáno z předchozího programu', $filed['submission_ref']);
        self::assertSame(ExternalVatFilingService::SOURCE, json_decode((string) $filed['summary_json'], true)['source']);

        $audit = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id=? AND action='report.submissions_recorded_outside'");
        $audit->execute([$this->supplierId]);
        $logged = json_decode((string) $audit->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(24, $logged['submission_ids']);
        self::assertSame('Podáno z předchozího programu', $logged['note']);
    }

    public function testAlreadyFiledAndUnfinishedPeriodsAreSkipped(): void
    {
        $this->service->record($this->supplierId, ['dphdp3'], 'monthly', '2091-11', '2091-11', null, 'První zápis', null, [], self::TODAY);

        $result = $this->service->record($this->supplierId, ['dphdp3'], 'monthly', '2091-11', '2092-02', '2092-02-01', 'Druhý zápis', null, [], self::TODAY);

        self::assertSame([[2091, 12], [2092, 1]], array_map(static fn (array $r): array => [$r['period_year'], $r['period_month']], $result['created']));
        self::assertSame(['already_filed', 'not_finished'], array_column($result['skipped'], 'reason'));
        self::assertSame('2092-02-01 00:00:00', $result['created'][0]['submitted_at']);
    }

    public function testQuarterlyRangeCoversTouchedQuarters(): void
    {
        $result = $this->service->record($this->supplierId, ['dphdp3'], 'quarterly', '2091-02', '2091-04', null, 'Čtvrtletní plátce', null, [], self::TODAY);

        self::assertSame([1, 2], array_column($result['created'], 'period_quarter'));
        self::assertSame('2091-04-25 00:00:00', $result['created'][0]['submitted_at'], 'Termín za 1. čtvrtletí je 25. dubna.');
    }

    public function testFilingDateBeforeEndOfRangeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->record($this->supplierId, ['dphdp3'], 'monthly', '2091-01', '2091-12', '2091-12-15', 'Chybné datum', null, [], self::TODAY);
    }
}
