<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Pohoda\DocumentLinker;
use MyInvoice\Service\Migration\Pohoda\PohodaExport;
use MyInvoice\Service\Migration\Pohoda\PohodaImporter;
use MyInvoice\Service\Migration\Pohoda\PohodaTaxEvidenceModeRepair;
use MyInvoice\Tests\Fixtures\Pohoda\SyntheticPohodaExport;
use MyInvoice\Tests\Support\SyntheticCnbRates;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oprava firmy, jejíž agendu daňové evidence převod převedl postupem podvojného účetnictví
 * ({@see PohodaTaxEvidenceModeRepair}): po opravě má firma stejné doklady, úhrady a vazby
 * jako po převodu téhož exportu postupem daňové evidence.
 */
#[Group('integration')]
#[Group('db')]
final class PohodaTaxEvidenceModeRepairTest extends TestCase
{
    use SyntheticCnbRates;
    private Connection $db;
    private PohodaImporter $importer;
    private PohodaTaxEvidenceModeRepair $repair;
    private string $tmp = '';
    private int $userId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $czId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje - test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->useSyntheticCnbRates($container);
            $this->db = $container->get(Connection::class);
            $this->importer = $container->get(PohodaImporter::class);
            $this->repair = $container->get(PohodaTaxEvidenceModeRepair::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $this->currencyId === 0 || $this->vatRateId === 0 || $this->czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pohoda_de_repair_' . bin2hex(random_bytes(5));
        mkdir($this->tmp, 0755, true);
        $pdo->beginTransaction();
        $this->inTx = true;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && !$this->db->pdo()->inTransaction()) {
            $this->purgeSyntheticCnbRates($this->db);
        }
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmp);
        }
    }

    public function testRepairedFirmMatchesTaxEvidenceConversion(): void
    {
        $wrong = $this->converted('wrong', false);
        $right = $this->converted('right', true);
        self::assertSame('double_entry', $this->row('SELECT accounting_mode FROM supplier WHERE id = ?', [$wrong])['accounting_mode']);
        // Zbytek úhrady bez pohybu, jak ho podvojný převod zapisuje k dokladu uhrazenému v POHODĚ jinak než bankou nebo pokladnou.
        $this->db->pdo()->prepare("INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, note, source, created_by)
                SELECT supplier_id, id, '2026-02-15', 100, 'CZK', ?, 'settlement', ? FROM invoices WHERE supplier_id = ? AND varsymbol = '26FV0001'")
            ->execute([DocumentLinker::REMAINDER_NOTE, $this->userId, $wrong]);
        self::assertNotSame($this->state($right), $this->state($wrong), 'Chybný převod se od převodu daňové evidence musí lišit, jinak test nic neověří.');

        $dry = $this->repair->run($wrong, false, $this->userId);
        self::assertSame('would_repair', $dry['status'], (string) $dry['reason']);
        self::assertSame('double_entry', $this->row('SELECT accounting_mode FROM supplier WHERE id = ?', [$wrong])['accounting_mode']);

        $result = $this->repair->run($wrong, true, $this->userId);
        self::assertSame('repaired', $result['status'], (string) $result['reason']);
        self::assertSame($dry['counts'], $result['counts']);
        self::assertSame($this->state($right), $this->state($wrong));
        $supplier = $this->row('SELECT accounting_mode, accounting_starts_on, accounting_activation_status, auto_post_invoices, auto_post_purchases FROM supplier WHERE id = ?', [$wrong]);
        self::assertSame(['accounting_mode' => 'tax_evidence', 'accounting_starts_on' => null, 'accounting_activation_status' => 'none', 'auto_post_invoices' => 0, 'auto_post_purchases' => 0],
            array_merge($supplier, ['auto_post_invoices' => (int) $supplier['auto_post_invoices'], 'auto_post_purchases' => (int) $supplier['auto_post_purchases']]));
        self::assertSame('tax_evidence', $this->row("SELECT accounting_mode FROM supplier_accounting_modes WHERE supplier_id = ? AND effective_from = '2026-01-01'", [$wrong])['accounting_mode']);
        foreach (['accounting_periods', 'journal_entries'] as $table) {
            self::assertSame(0, (int) $this->row("SELECT COUNT(*) AS n FROM {$table} WHERE supplier_id = ?", [$wrong])['n'], $table);
        }

        $again = $this->repair->run($wrong, true, $this->userId);
        self::assertSame('nothing', $again['status']);
        self::assertSame('nothing', $this->repair->run($right, false)['status']);
    }

    public function testRefusesFirmThatWasNotConvertedAsDoubleEntryByMistake(): void
    {
        $wrong = $this->converted('legal', false);
        $this->db->pdo()->prepare("UPDATE supplier SET taxpayer_type = 'po' WHERE id = ?")->execute([$wrong]);
        self::assertSame('refused', $this->repair->run($wrong, false)['status']);

        $own = $this->converted('own', false);
        $period = (int) $this->row('SELECT id FROM accounting_periods WHERE supplier_id = ?', [$own])['id'];
        $this->db->pdo()->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, description, source_type) VALUES (?, ?, '2026-03-01', 'Vlastní zápis', 'manual')")
            ->execute([$own, $period]);
        $refused = $this->repair->run($own, true);
        self::assertSame('refused', $refused['status']);
        self::assertStringContainsString('Deník firmy má 1 zápisů', (string) $refused['reason']);
        self::assertSame('double_entry', $this->row('SELECT accounting_mode FROM supplier WHERE id = ?', [$own])['accounting_mode']);

        self::assertSame('refused', $this->repair->run($this->supplier(), false)['status']);
    }

    /**
     * Export agendy daňové evidence s úhradami bankou, pokladnou (i přeplatkem), zápočtem
     * a doklady v cizí měně. `$taxEvidence = false` napodobí export, u kterého převod typ
     * agendy nepoznal (rychlý export MDB do verze 7.1.1): převede ho postupem podvojného účetnictví.
     */
    private function converted(string $name, bool $taxEvidence): int
    {
        $root = $this->tmp . '/' . $name;
        $dir = SyntheticPohodaExport::writeTaxEvidence($root);
        SyntheticPohodaExport::withPurchasePaidByCash($dir);
        SyntheticPohodaExport::withIssuedPaidByCash($dir, 1220.0);
        SyntheticPohodaExport::withPurchaseSettledByOffset($dir);
        SyntheticPohodaExport::withForeignCurrencyDocuments($dir);
        if (!$taxEvidence) {
            $units = $root . '/' . PohodaExport::UNITS_FILE;
            file_put_contents($units, str_replace('<acu:unitType>singleEntry</acu:unitType>', '<acu:unitType>doubleEntry</acu:unitType>', (string) file_get_contents($units)));
        }
        $export = PohodaExport::open($dir);
        self::assertSame($taxEvidence, PohodaImporter::isTaxEvidenceAgenda($export));
        $supplierId = $this->supplier();
        $protocol = $this->importer->run($supplierId, $this->userId, $export, false);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $this->db->pdo()->prepare("INSERT INTO pohoda_imports (supplier_id, mode, status, agenda_year, protocol) VALUES (?, 'import', ?, 2026, ?)")
            ->execute([$supplierId, $protocol->status(), json_encode($protocol->toArray(), JSON_UNESCAPED_UNICODE)]);
        return $supplierId;
    }

    /**
     * Doklady, jejich úhrady a vazby pohybů podle čísel dokladů (id se mezi firmami liší).
     *
     * @return array<string,mixed>
     */
    private function state(int $supplierId): array
    {
        $all = function (string $sql) use ($supplierId): array {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(array_fill(0, substr_count($sql, '?'), $supplierId));
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        };
        return [
            'mode' => $all('SELECT accounting_mode, accounting_activation_status FROM supplier WHERE id = ?'),
            'invoices' => $all("SELECT i.varsymbol, i.status, i.paid_total, i.paid_at, i.booked_at, c.code,
                    (SELECT GROUP_CONCAT(CONCAT(ip.source, ':', ip.amount, ':', ip.paid_on) ORDER BY ip.source, ip.amount, ip.paid_on) FROM invoice_payments ip WHERE ip.invoice_id = i.id) AS payments
                FROM invoices i JOIN currencies c ON c.id = i.currency_id WHERE i.supplier_id = ? ORDER BY i.varsymbol"),
            'purchases' => $all("SELECT pi.varsymbol, pi.status, pi.paid_at, pi.booked_at, pi.settled_outside_amount, ROUND(COALESCE(pi.paid_amount_invoice_ccy, 0), 2) AS paid, c.code
                FROM purchase_invoices pi JOIN currencies c ON c.id = pi.currency_id WHERE pi.supplier_id = ? ORDER BY pi.varsymbol"),
            'matches' => $all("SELECT bt.amount, COALESCE(i.varsymbol, pi.varsymbol) AS document, pm.amount AS matched
                FROM payment_matches pm JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                LEFT JOIN invoices i ON i.id = pm.invoice_id LEFT JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id
                WHERE pm.supplier_id = ? ORDER BY document, bt.amount"),
            'transactions' => $all("SELECT t.amount, t.match_status, t.matched_invoice_id IS NULL AS no_invoice FROM bank_transactions t JOIN bank_statements s ON s.id = t.statement_id
                WHERE s.supplier_id = ? ORDER BY t.posted_at, t.amount, t.match_status"),
            'cash' => $all("SELECT cd.doc_number, cd.purpose, cd.rule_key, COALESCE(i.varsymbol, pi.varsymbol) AS document, cd.invoice_payment_id IS NULL AS no_payment
                FROM cash_documents cd LEFT JOIN invoices i ON i.id = cd.invoice_id LEFT JOIN purchase_invoices pi ON pi.id = cd.purchase_invoice_id
                WHERE cd.supplier_id = ? ORDER BY cd.doc_number"),
            'other_items' => $all('SELECT document_no, note FROM other_items WHERE supplier_id = ? ORDER BY document_no'),
            'tax_evidence_years' => $all("SELECT pohoda_key FROM pohoda_import_map WHERE supplier_id = ? AND kind = 'tax_evidence_year'"),
        ];
    }

    /**
     * @param list<mixed> $params
     * @return array<string,mixed>
     */
    private function row(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row, $sql);
        return $row;
    }

    private function supplier(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, dic, is_vat_payer, default_currency_id, default_vat_rate_id, accounting_mode, taxpayer_type)
             VALUES (?, "Účetní 12", "Brno", "60200", ?, "prevod@example.invalid", ?, ?, 1, ?, ?, "tax_evidence", "fo")'
        )->execute([SyntheticPohodaExport::NAME, $this->czId, SyntheticPohodaExport::ICO, 'CZ' . SyntheticPohodaExport::ICO, $this->currencyId, $this->vatRateId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, 'CZK', 'CZK', 'Kč', 'Česká koruna', 'Czech Koruna', 2, 1, 1)"
        )->execute([$id]);
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $id]);
        return $id;
    }

    private function explain(ImportProtocol $protocol): string
    {
        return (string) json_encode(['steps' => $protocol->toArray()['steps'], 'preflight' => $protocol->get('preflight')], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
