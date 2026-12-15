<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Export;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Export\AbraFlexiXmlExporter;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Export do ABRA Flexi nad skutečnými doklady v databázi: přibalení zálohy mimo výběr,
 * přeskočení dokladů, které nejsou pohledávkou, a klasifikace DPH z číselníku.
 */
#[Group('integration')]
final class AbraFlexiExportTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private AbraFlexiXmlExporter $exporter;
    private int $supplierId;
    private int $clientId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->exporter = $container->get(AbraFlexiXmlExporter::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, 1);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
             VALUES (?, 'Odběratel testu s.r.o.', 'Testovací 1', 'Praha', '11000',
                     (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1), 'odberatel@example.test',
                     (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1))"
        )->execute([$this->supplierId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testAdvanceOutsideSelectionIsAddedBeforeInvoice(): void
    {
        $advanceId = $this->insertInvoice('proforma', '92609001', '2026-09-20');
        $invoiceId = $this->insertInvoice('invoice', '2610001', '2026-10-05', $advanceId, 121.0);

        $result = $this->exporter->export([$invoiceId], $this->supplierId, '2026-10');

        self::assertSame('abra-flexi-2026-10.xml', $result['filename']);
        $xml = simplexml_load_string($result['content']);
        self::assertSame(['92609001', '2610001'], array_map('strval', $xml->xpath('//faktura-vydana/kod')));
        self::assertSame(['code:92609001'], array_map('strval', $xml->xpath('//odpocet/doklad')));
        self::assertSame(['121.00'], array_map('strval', $xml->xpath('//odpocet/castkaMen')));
        self::assertSame('code:01-02', (string) $xml->xpath('//faktura-vydana[2]//clenDph')[0]);
        self::assertSame('code:A.5.', (string) $xml->xpath('//faktura-vydana[2]//clenKonVykDph')[0]);
    }

    public function testCancelledAdvanceIsNeitherExportedNorDeducted(): void
    {
        $advanceId = $this->insertInvoice('proforma', '92609001', '2026-09-20');
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$advanceId]);
        $invoiceId = $this->insertInvoice('invoice', '2610001', '2026-10-05', $advanceId, 121.0);

        $xml = simplexml_load_string($this->exporter->export([$invoiceId], $this->supplierId, '2026-10')['content']);

        self::assertCount(1, $xml->xpath('//faktura-vydana'));
        self::assertCount(0, $xml->xpath('//odpocet'));
        self::assertSame('Uhrazeno zálohou: 121.00 CZK', (string) $xml->xpath('//faktura-vydana/poznam')[0]);
    }

    public function testAdvanceOfAnotherSupplierIsNotExported(): void
    {
        $ownSupplierId = $this->supplierId;
        $this->supplierId = $this->createIsolatedSupplier($this->db->pdo(), 1);
        $foreignAdvanceId = $this->insertInvoice('proforma', '92609001', '2026-09-20');
        $this->supplierId = $ownSupplierId;
        $invoiceId = $this->insertInvoice('invoice', '2610001', '2026-10-05', $foreignAdvanceId, 121.0);

        $xml = simplexml_load_string($this->exporter->export([$invoiceId], $this->supplierId, '2026-10')['content']);

        self::assertSame(['2610001'], array_map('strval', $xml->xpath('//faktura-vydana/kod')));
    }

    public function testSelectedAdvanceIsNotDuplicated(): void
    {
        $advanceId = $this->insertInvoice('proforma', '92610001', '2026-10-01');
        $invoiceId = $this->insertInvoice('invoice', '2610001', '2026-10-05', $advanceId, 121.0);

        $result = $this->exporter->export([$advanceId, $invoiceId], $this->supplierId, '2026-10');

        self::assertCount(2, simplexml_load_string($result['content'])->xpath('//faktura-vydana'));
    }

    public function testCalendarsAndCancellationsAreSkipped(): void
    {
        $ids = [
            $this->insertInvoice('cancellation', 'S2610001', '2026-10-05'),
            $this->insertInvoice('rent_calendar', 'K2610001', '2026-10-05'),
            $this->insertInvoice('advance_calendar', 'K2610002', '2026-10-05'),
        ];

        $this->expectExceptionMessage('Žádné doklady k exportu');
        $this->exporter->export($ids, $this->supplierId, '2026-10');
    }

    private function insertInvoice(string $type, string $number, string $date, ?int $parentId = null, float $advancePaid = 0.0): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO invoices (invoice_type, varsymbol, client_id, supplier_id, parent_invoice_id, issue_date, tax_date,
                                   due_date, currency_id, status, total_without_vat, total_vat, total_with_vat, advance_paid_amount)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1), 'sent', 100, 21, 121, ?)"
        )->execute([$type, $number, $this->clientId, $this->supplierId, $parentId, $date, $date, $date, $advancePaid]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                                        vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, vat_classification_code)
             VALUES (?, 'Služba', 1, 'ks', 100, (SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1), 21, 100, 21, 121, '1')"
        )->execute([$id]);
        return $id;
    }
}
