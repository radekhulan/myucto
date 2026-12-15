<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tuzemská vydaná faktura neplátce / identifikované osoby je mimo DPH. Řádek se sazbou
 * 0 % bez kódu dostane „mimo", jinak by ho přiznání hlásilo jako neklasifikovaný řádek
 * „nezahrnutý na ř. 50". Plátce i služba do EU (SH) zůstávají beze změny.
 *
 * Vše v jedné transakci, tearDown rollbackne.
 */
#[Group('integration')]
final class NonPayerSaleClassificationTest extends TestCase
{
    private const DATE = '2093-07-15';

    private Connection $db;
    private InvoiceRepository $repo;
    private \MyInvoice\Service\Invoice\InvoiceCreditNoteDraft $creditNotes;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private int $rate0 = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->repo = $container->get(InvoiceRepository::class);
            $this->creditNotes = $container->get(\MyInvoice\Service\Invoice\InvoiceCreditNoteDraft::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->rate0 = (int) ($pdo->query("SELECT id FROM vat_rates WHERE country = 'CZ' AND rate_percent = 0 AND is_reverse_charge = 0 AND valid_to IS NULL ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$this->supplierId, $this->currencyId, $this->userId, $this->rate0], true)) {
            $this->markTestSkipped('Chybí základní data (supplier/currency/user/sazba 0 %) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testIdentifiedPersonDomesticZeroRateLineIsOutsideVat(): void
    {
        $this->tenantStatus(payer: false, identified: true);

        self::assertSame('mimo', $this->itemCode('CZ'));
        self::assertSame('22', $this->itemCode('DE'), 'služba do EU jde do souhrnného hlášení');
    }

    public function testPayerDomesticZeroRateLineStaysUnclassified(): void
    {
        $this->tenantStatus(payer: true, identified: false);

        self::assertNull($this->itemCode('CZ'), 'osvobozené plnění nebo mimo předmět si plátce volí sám');
    }

    /**
     * Dobropis zapisuje položky sám, mimo replaceItems: řádek bez kódu (starší faktura)
     * dostane u firmy mimo DPH k datu původního plnění také „mimo".
     */
    public function testCreditNoteOfNonPayerGetsOutsideCodeForUnclassifiedLine(): void
    {
        $this->tenantStatus(payer: false, identified: false);
        $invoiceId = $this->invoiceId('CZ');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE invoice_items SET vat_classification_code = NULL WHERE invoice_id = ?')->execute([$invoiceId]);

        $invoice = $this->repo->find($invoiceId);
        self::assertNotNull($invoice);
        $cnId = $this->creditNotes->create($invoice, $this->userId, 'test', self::DATE);

        $code = $pdo->query('SELECT vat_classification_code FROM invoice_items WHERE invoice_id = ' . $cnId . " AND item_kind = 'standard'")->fetchColumn();
        self::assertSame('mimo', $code);
    }

    private function tenantStatus(bool $payer, bool $identified): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_vat_payer = VALUES(is_vat_payer), is_identified = VALUES(is_identified)'
        )->execute([$this->supplierId, '2093-01-01', $payer ? 1 : 0, $identified ? 1 : 0]);
    }

    private function invoiceId(string $iso2): int
    {
        $pdo = $this->db->pdo();
        $countryId = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = " . $pdo->quote($iso2) . ' LIMIT 1')->fetchColumn();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Odběratel neplátce", "Test 1", "Praha", "11000", ?, "np@example.invalid", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $countryId, $this->currencyId]);
        $clientId = (int) $pdo->lastInsertId();

        $id = $this->repo->createDraft([
            'invoice_type' => 'invoice',
            'client_id' => $clientId,
            'issue_date' => self::DATE,
            'tax_date' => self::DATE,
            'due_date' => self::DATE,
            'currency_id' => $this->currencyId,
            'reverse_charge' => false,
            'language' => 'cs',
        ], $this->userId);
        $this->repo->replaceItems($id, [[
            'description' => 'Konzultace', 'quantity' => 1, 'unit' => 'hod',
            'unit_price_without_vat' => 1000, 'vat_rate_id' => $this->rate0,
        ]]);

        return $id;
    }

    private function itemCode(string $iso2): ?string
    {
        $id = $this->invoiceId($iso2);
        $code = $this->db->pdo()->query('SELECT vat_classification_code FROM invoice_items WHERE invoice_id = ' . $id)->fetchColumn();
        return $code === false || $code === null ? null : (string) $code;
    }
}
