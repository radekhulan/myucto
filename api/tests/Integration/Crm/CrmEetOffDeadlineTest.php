<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Crm\CrmAggregationService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Upozornění na lhůtu pro přihlášení k EET OFF: jen fyzická osoba v 1. pásmu paušálu,
 * která tržby neeviduje ani není vyňatá, a jen v okně před lhůtou (10. ledna posunuté
 * na pracovní den). Vedení EET je volba firmy, proto jde položku trvale skrýt.
 */
#[Group('integration')]
final class CrmEetOffDeadlineTest extends TestCase
{
    private Connection $db;
    private CrmAggregationService $crm;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->crm = $c->get(CrmAggregationService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $countryId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query("SELECT id FROM vat_rates WHERE code = 'CZ-21' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($countryId === 0 || $vatRateId === 0 || $currencyId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí předpoklady (country/vat/currency/user).');
        }
        $pdo->prepare(
            'INSERT INTO supplier
                (company_name, street, city, zip, country_id, email, default_currency_id,
                 default_vat_rate_id, taxpayer_type, is_vat_payer, vat_period, flat_tax_band)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
        )->execute([
            '__CRM_EET_OFF_TEST__', 'Test 1', 'Praha', '11000', $countryId,
            'crm-eet-off@example.invalid', $currencyId, $vatRateId, 'fo', 'monthly', 'band1',
        ]);
        $this->supplierId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->supplierId > 0) {
            $pdo = $this->db->pdo();
            $pdo->prepare('DELETE FROM crm_action_item_dismissals WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM eet_certificates WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM eet_settings WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$this->supplierId]);
        }
    }

    public function testShownBeforeDeadlineWithShiftToWorkingDay(): void
    {
        // 10. 1. 2027 je neděle → lhůta pondělí 11. 1. 2027.
        $item = $this->crm->eetOffDeadlineItem($this->supplierId, new \DateTimeImmutable('2026-12-09 10:00:00'));

        self::assertNotNull($item);
        self::assertSame('eet_off_deadline', $item['type']);
        self::assertSame(33, $item['days']);
        self::assertSame('medium', $item['severity']);
        self::assertStringContainsString('2027', $item['title']);
        self::assertStringContainsString('11. 1. 2027', $item['title']);

        $lastDay = $this->crm->eetOffDeadlineItem($this->supplierId, new \DateTimeImmutable('2027-01-11 08:00:00'));
        self::assertNotNull($lastDay);
        self::assertSame('high', $lastDay['severity']);
    }

    public function testHiddenOutsideWindowAndAfterDeadline(): void
    {
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, new \DateTimeImmutable('2027-01-12 08:00:00')));
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, new \DateTimeImmutable('2027-06-01 08:00:00')));
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, new \DateTimeImmutable('2026-11-01 08:00:00')));
    }

    public function testOnlyForFirstFlatTaxBandNaturalPerson(): void
    {
        $now = new \DateTimeImmutable('2026-12-09 10:00:00');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET flat_tax_band = 'band2' WHERE id = ?")->execute([$this->supplierId]);
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, $now));

        $pdo->prepare("UPDATE supplier SET flat_tax_band = 'none', taxpayer_type = 'po' WHERE id = ?")->execute([$this->supplierId]);
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, $now));
    }

    public function testCompanyThatRecordsSalesOrIsExemptGetsNoNotice(): void
    {
        $now = new \DateTimeImmutable('2026-12-09 10:00:00');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO eet_settings (supplier_id, enabled, regime) VALUES (?, 1, 'standard')")->execute([$this->supplierId]);
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, $now));

        $pdo->prepare("UPDATE eet_settings SET enabled = 0, regime = 'exempt' WHERE supplier_id = ?")->execute([$this->supplierId]);
        self::assertNull($this->crm->eetOffDeadlineItem($this->supplierId, $now));

        $pdo->prepare("UPDATE eet_settings SET regime = 'eet_off' WHERE supplier_id = ?")->execute([$this->supplierId]);
        self::assertNotNull($this->crm->eetOffDeadlineItem($this->supplierId, $now), 'Firma v EET OFF oznámení teprve podává.');
    }

    public function testNotRelevantDismissalHidesItForGood(): void
    {
        $now = new \DateTimeImmutable('2026-12-09 10:00:00');
        $types = static fn (array $result): array => array_column($result['items'] ?? $result, 'type');

        self::assertContains('eet_off_deadline', $types($this->crm->actionItems($this->supplierId, $this->userId, $now)));

        $this->crm->dismissActionItem($this->supplierId, $this->userId, 'eet_off_deadline', 'forever');
        self::assertNotContains('eet_off_deadline', $types($this->crm->actionItems($this->supplierId, $this->userId, $now)));
    }

    private function certificate(string $environment, string $notAfter, string $status = 'active'): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO eet_certificates (supplier_id, environment, eic, fingerprint_sha256, not_before, not_after, p12_enc, password_enc, status)
             VALUES (?, ?, 'CZ00000019', ?, '2026-01-01 00:00:00', ?, 'x', 'x', ?)"
        )->execute([$this->supplierId, $environment, bin2hex(random_bytes(32)), $notAfter, $status]);
    }

    public function testCertificateExpiryOnlyWithEnabledEvidenceAndItsEnvironment(): void
    {
        $now = new \DateTimeImmutable('2027-11-20 10:00:00');
        $this->certificate('production', '2027-12-10 20:14:41');
        self::assertNull($this->crm->eetCertificateExpiryItem($this->supplierId, $now), 'Bez zapnuté evidence se neupozorňuje.');

        $this->db->pdo()->prepare("INSERT INTO eet_settings (supplier_id, enabled, environment, regime) VALUES (?, 1, 'production', 'standard')")
            ->execute([$this->supplierId]);
        $item = $this->crm->eetCertificateExpiryItem($this->supplierId, $now);
        self::assertNotNull($item);
        self::assertSame('eet_certificate_expiry', $item['type']);
        self::assertSame(20, $item['days']);
        self::assertSame('medium', $item['severity']);
        self::assertStringContainsString('10. 12. 2027', $item['title']);

        self::assertNull($this->crm->eetCertificateExpiryItem($this->supplierId, new \DateTimeImmutable('2027-11-01 10:00:00')), 'Mimo okno 30 dní.');
        self::assertSame('high', $this->crm->eetCertificateExpiryItem($this->supplierId, new \DateTimeImmutable('2027-12-11 10:00:00'))['severity']);

        // Nový certifikát v jiném prostředí nepomůže, ve stejném prostředí upozornění zruší.
        $this->certificate('playground', '2028-12-10 00:00:00');
        self::assertNotNull($this->crm->eetCertificateExpiryItem($this->supplierId, $now));
        $this->certificate('production', '2028-12-10 00:00:00');
        self::assertNull($this->crm->eetCertificateExpiryItem($this->supplierId, $now));
    }
}
