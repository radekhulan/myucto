<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Report;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Invoice\PurchaseInvoiceCalculator;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Report\VatCrossCheckService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Identifikovaná osoba (§ 6g–6l ZDPH, issue #94) v DPH výkazech.
 *
 * Kontrakt DPHDP3 typu I:
 *   - VetaD typ_platce='I', vždy měsíčně (kvartální volba se ignoruje s warningem)
 *   - jen řádky samovyměření z přeshraničních přijatých plnění (ř. 3-6, 12-13)
 *   - ŽÁDNÁ Veta4 — bez nároku na odpočet, zrcadlový ř. 43 z klasifikace se
 *     tiše zahodí (to JE pointa režimu), daň se platí reálně (Veta6 dano_da)
 *   - tuzemské/jiné řádky (ř. 1, oddíl C…) se zahodí s warningem
 *   - KH: warning, že IO kontrolní hlášení nepodává
 *
 * Test dočasně přepne první supplier na neplátce+IO; tearDown vrací původní
 * hodnoty. Izolované období 2097-06 (KhDphTaxScenariosTest používá 2099).
 * Soft-skip pokud chybí cfg.php (CI runner bez DB).
 */
#[Group('integration')]
final class IdentifiedPersonDphTest extends TestCase
{
    private const YEAR = 2097;
    private const MONTH = 6;

    private Connection $db;
    private DphPriznaniBuilder $dph;
    private KontrolniHlaseniBuilder $kh;
    private PurchaseInvoiceRepository $purchases;
    private VatCrossCheckService $crossCheck;
    private PurchaseInvoiceCalculator $calculator;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private int $czId = 0;
    private int $deId = 0;
    private int $origVatPayer = 0;
    private int $origIdentified = 0;

    /** @var int[] */
    private array $clientIds = [];
    /** @var int[] */
    private array $invoiceIds = [];
    /** @var int[] */
    private array $purchaseIds = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection (CI runner skipne).');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db  = $container->get(Connection::class);
            $this->dph = $container->get(DphPriznaniBuilder::class);
            $this->kh  = $container->get(KontrolniHlaseniBuilder::class);
            $this->purchases = $container->get(PurchaseInvoiceRepository::class);
            $this->crossCheck = $container->get(VatCrossCheckService::class);
            $this->calculator = $container->get(PurchaseInvoiceCalculator::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $row = $pdo->query('SELECT id, is_vat_payer, is_identified FROM supplier ORDER BY id LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->supplierId = (int) ($row['id'] ?? 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId  = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = $this->countryId('CZ');
        $this->deId = $this->countryId('DE');
        if ($this->supplierId === 0 || $this->currencyId === 0 || $this->vatRateId === 0 || $this->userId === 0 || $this->czId === 0 || $this->deId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/currency/vat_rate/user/country) v DB.');
        }

        $this->origVatPayer   = (int) $row['is_vat_payer'];
        $this->origIdentified = (int) ($row['is_identified'] ?? 0);
        $pdo->prepare('UPDATE supplier SET is_vat_payer = 0, is_identified = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        // EPIC VH-04: výkazy čtou plátcovství K OBDOBÍ z supplier_vat_status_history —
        // holý UPDATE živého flagu už nestačí, jinak by baseline řádek (plátce) vyhrál.
        $this->setHistoryForTestYear(0);
    }

    /** Řádek historie plátcovství pro izolovaný rok testu (2097) — IO = neplátce s is_identified. */
    private function setHistoryForTestYear(int $isVatPayer): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_vat_payer = VALUES(is_vat_payer), is_identified = VALUES(is_identified)'
        )->execute([$this->supplierId, self::YEAR . '-01-01', $isVatPayer, $isVatPayer === 0 ? 1 : 0]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $pdo = $this->db->pdo();
        foreach ($this->invoiceIds as $id) {
            $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
        }
        foreach ($this->purchaseIds as $id) {
            $pdo->prepare('DELETE FROM purchase_invoice_items WHERE purchase_invoice_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM purchase_invoices WHERE id = ?')->execute([$id]);
        }
        foreach ($this->clientIds as $id) {
            $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
        }
        $pdo->prepare('UPDATE supplier SET is_vat_payer = ?, is_identified = ? WHERE id = ?')
            ->execute([$this->origVatPayer, $this->origIdentified, $this->supplierId]);
        $pdo->prepare('DELETE FROM supplier_vat_status_history WHERE supplier_id = ? AND effective_from = ?')
            ->execute([$this->supplierId, self::YEAR . '-01-01']);
        $this->db->close();
    }

    public function testIdentifiedPersonDphPriznaniTypeI(): void
    {
        $d = fn (int $day) => sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
        $euVend = $this->client('EU dodavatel IO', $this->deId, 'DE303030303', vendor: true);
        $czCust = $this->client('CZ odběratel IO', $this->czId, 'CZ40404044', customer: true);

        // Přijetí služby z EU (kód 24 → ř.12*, RC z kódu) — samovyměření 10000 × 21 %.
        // (* kód 24 mapuje na ř.12 — vědomá konvence projektu, viz session_state.)
        $this->purchase('IO-2097-001', $euVend, '24', false, $d(10), $d(10), [[10000, 0, 21]]);
        // Pořízení zboží z JČS (kód 23 → ř.3, RC) — samovyměření 8000 × 21 %.
        $this->purchase('IO-2097-002', $euVend, '23', true, $d(11), $d(11), [[8000, 0, 21]]);
        // Tuzemská vystavená s (chybnou) klasifikací kódu 1 — IO ji nevyplňuje,
        // musí vypadnout s warningem a NEsmí se objevit na ř.1.
        $this->sale('2097060001', $czCust, '1', $d(12), $d(12), [[5000, 1050, 21]]);

        $result = $this->dph->build($this->supplierId, self::YEAR, self::MONTH, 'monthly');
        $dp = (new \SimpleXMLElement($result['xml']))->DPHDP3;

        // ── VetaD: typ_platce I ──
        self::assertSame('I', (string) $dp->VetaD['typ_platce'], 'IO podává přiznání typu I');
        self::assertSame('I', (string) $result['summary']['typ_platce']);

        // ── Veta1: jen samovyměření (ř.3 + ř.12), žádný tuzemský výstup ř.1 ──
        self::assertSame('8000', (string) $dp->Veta1['p_zb23'], 'ř.3 pořízení zboží z JČS');
        self::assertSame('1680', (string) $dp->Veta1['dan_pzb23'], 'ř.3 samovyměřená daň 8000 × 21 %');
        self::assertSame('10000', (string) $dp->Veta1['p_sl23_z'], 'ř.12 přijetí služby');
        self::assertSame('2100', (string) $dp->Veta1['dan_psl23_z'], 'ř.12 samovyměřená daň');
        self::assertSame('', (string) $dp->Veta1['obrat23'], 'ř.1 tuzemský výstup IO nevyplňuje');

        // ── ŽÁDNÁ Veta4: bez nároku na odpočet (zrcadlový ř.43 zahozen) ──
        self::assertCount(0, $dp->Veta4, 'IO nemá nárok na odpočet — Veta4 nesmí existovat');

        // ── Veta6: daň se platí reálně (žádný odpočet ji nevynuluje) ──
        self::assertSame('3780', (string) $dp->Veta6['dan_zocelk'], 'ř.62 = 1680 + 2100');
        self::assertSame('0', (string) $dp->Veta6['odp_zocelk'], 'ř.63 odpočet = 0');
        self::assertSame('3780', (string) $dp->Veta6['dano_da'], 'ř.64 vlastní daň = plné samovyměření');

        // ── Warnings: IO info + vyhozený tuzemský řádek; ř.43 BEZ warningu (tichý) ──
        $warnings = implode("\n", $result['warnings']);
        self::assertStringContainsString('identifikované osoby', $warnings, 'IO info warning');
        self::assertStringContainsString('Řádek 1', $warnings, 'vyhozený tuzemský ř.1 hlásí warning');
        self::assertStringNotContainsString('Řádek 43', $warnings, 'tiché zahození mirror ř.43 (očekávané chování, ne chyba)');
    }

    /**
     * Tuzemské vydané faktury identifikované osoby jsou mimo DPH (bez daně, bez kódu).
     * Kontroly vydaných dokladů plátce (neklasifikovaný řádek 0 % „nezahrnut na ř. 50",
     * 0 % s kódem 1/2, dobropis § 42) se IO netýkají a přiznání typu I nesmí zaplevelit.
     */
    public function testIdentifiedPersonDomesticSalesRaiseNoPayerSalesWarnings(): void
    {
        $d = fn (int $day) => sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
        $euVend = $this->client('EU dodavatel IO 2', $this->deId, 'DE303030304', vendor: true);
        $czCust = $this->client('CZ odběratel IO 2', $this->czId, 'CZ40404045', customer: true);
        $this->purchase('IO-2097-010', $euVend, '24e', true, $d(5), $d(5), [[1000, 0, 21]]);
        $this->sale('2097060010', $czCust, null, $d(6), $d(6), [[3000, 0, 0]]);
        $this->sale('2097060011', $czCust, '1', $d(7), $d(7), [[2000, 0, 0]]);
        $this->sale('2097060012', $czCust, null, $d(8), $d(8), [[-500, 0, 0]], 'credit_note');

        $result = $this->dph->build($this->supplierId, self::YEAR, self::MONTH, 'monthly');
        $warnings = implode("\n", $result['warnings']);

        self::assertStringNotContainsString('neklasifikovaný řádek', $warnings);
        self::assertStringNotContainsString('sazbou 0 %', $warnings);
        self::assertStringNotContainsString('§ 42', $warnings);
        $dp = (new \SimpleXMLElement($result['xml']))->DPHDP3;
        self::assertSame('1000', (string) $dp->Veta1['p_sl23_e'], 'samovyměření služby z EU (ř. 5) zůstává');
    }

    public function testIdentifiedPersonAlwaysMonthly(): void
    {
        $result = $this->dph->build($this->supplierId, self::YEAR, self::MONTH, 'quarterly');
        self::assertSame('monthly', $result['summary']['period_type'], 'IO podává vždy měsíčně');
        self::assertStringContainsString('kalendářní měsíc', implode("\n", $result['warnings']));
        // VetaD musí mít mesic, ne ctvrt.
        $dp = (new \SimpleXMLElement($result['xml']))->DPHDP3;
        self::assertSame((string) self::MONTH, (string) $dp->VetaD['mesic']);
        self::assertSame('', (string) $dp->VetaD['ctvrt']);
    }

    public function testKontrolniHlaseniWarnsIdentifiedPersonNeverFiles(): void
    {
        $result = $this->kh->build($this->supplierId, self::YEAR, self::MONTH);
        self::assertStringContainsString(
            'Identifikovaná osoba kontrolní hlášení nepodává',
            implode("\n", $result['warnings']),
        );
    }

    /**
     * Identifikovaná osoba KH nepodává, smír přiznání s KH se proto přeskočí a podání
     * přiznání nezablokuje (dříve tuzemská faktura s kódem 1 vyrobila blokující rozdíl).
     */
    public function testCrossCheckSkipsKontrolniHlaseniForIdentifiedPerson(): void
    {
        $d = fn (int $day) => sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
        // Neplatný tvar českého DIČ: u plátce blokující nález kvůli KH, IO ho nepodává.
        $czCust = $this->client('CZ odběratel IO smír', $this->czId, 'CZ12', customer: true);
        $czVend = $this->client('CZ dodavatel IO smír', $this->czId, 'CZ40404047', vendor: true);
        $this->sale('2097060020', $czCust, '1', $d(12), $d(12), [[5000, 1050, 21]]);
        $this->purchase('IO-2097-020', $czVend, '40', false, $d(13), $d(13), [[2000, 420, 21]]);

        $checks = array_column($this->crossCheck->check($this->supplierId, self::YEAR, self::MONTH, 'monthly'), 'check');
        self::assertNotContains('dphdp3_vs_kh_domestic', $checks);
        self::assertNotContains('dphdp3_vs_kh_reverse_charge', $checks);
        self::assertNotContains('counterparty_dic_invalid', $checks);
    }

    public function testPayerKeepsTypePAndDeduction(): void
    {
        // Kontrola, že IO režim NEprosákl plátcům: přepni zpět na plátce a ověř P + Veta4.
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET is_vat_payer = 1, is_identified = 0 WHERE id = ?')
            ->execute([$this->supplierId]);
        $this->setHistoryForTestYear(1); // stav k období čte historii (EPIC VH-04)

        $d = fn (int $day) => sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
        $euVend = $this->client('EU dodavatel plátce', $this->deId, 'DE505050505', vendor: true);
        $this->purchase('IO-2097-100', $euVend, '23', true, $d(10), $d(10), [[8000, 0, 21]]);

        $result = $this->dph->build($this->supplierId, self::YEAR, self::MONTH, 'monthly');
        $dp = (new \SimpleXMLElement($result['xml']))->DPHDP3;
        self::assertSame('P', (string) $dp->VetaD['typ_platce']);
        self::assertSame('8000', (string) $dp->Veta4['nar_zdp23'], 'plátce má zrcadlový odpočet ř.43 (nar_zdp23, ne odp_rezim)');
        self::assertSame('1680', (string) $dp->Veta4['odp_sum_nar'], 'plátce má ř.46 součtový odpočet = ř.43');
    }

    /**
     * Issue #119: přenesená povinnost zatržená až po prvním uložení nechala na řádku
     * tuzemský kód 40. Kód řádku přebije hlavičku 24e, takže se daň nesamovyměří a
     * identifikované osobě doklad z přiznání zmizí. Smír DPH takový doklad vyjmenuje
     * a uložení položek kód řádku srovná na kód přenesené povinnosti z hlavičky.
     */
    public function testReverseChargeInvoiceWithDomesticItemCodeIsReportedAndFixedOnSave(): void
    {
        $d = fn (int $day) => sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
        $euVend = $this->client('EU dodavatel služby IO', $this->deId, 'DE606060606', vendor: true);
        $id = $this->purchase('IO-2097-200', $euVend, '24e', true, $d(15), $d(15), [[10000, 0, 21]]);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code = '40' WHERE purchase_invoice_id = ?")
            ->execute([$id]);

        $dp = (new \SimpleXMLElement($this->dph->build($this->supplierId, self::YEAR, self::MONTH, 'monthly')['xml']))->DPHDP3;
        self::assertSame('', (string) $dp->Veta1['p_sl23_e'], 'Řádek s kódem 40 se nesamovyměří (stav z issue #119).');
        $finding = $this->finding('reverse_charge_domestic_code');
        self::assertNotNull($finding, 'Smír DPH musí doklad s tuzemským kódem řádku vyjmenovat.');
        self::assertTrue($finding['blocking']);
        self::assertSame([$id], array_column($finding['documents'], 'invoice_id'));

        $item = $this->db->pdo()->prepare('SELECT description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_classification_code
                                             FROM purchase_invoice_items WHERE purchase_invoice_id = ?');
        $item->execute([$id]);
        $this->purchases->replaceItems($id, [(array) $item->fetch(\PDO::FETCH_ASSOC)]);
        $this->calculator->recompute($id);

        $code = $this->db->pdo()->prepare('SELECT vat_classification_code FROM purchase_invoice_items WHERE purchase_invoice_id = ?');
        $code->execute([$id]);
        self::assertSame('24e', $code->fetchColumn(), 'Uložení převezme kód přenesené povinnosti z hlavičky.');
        $dp = (new \SimpleXMLElement($this->dph->build($this->supplierId, self::YEAR, self::MONTH, 'monthly')['xml']))->DPHDP3;
        self::assertSame('10000', (string) $dp->Veta1['p_sl23_e'], 'ř.5 přijetí služby z EU');
        self::assertSame('2100', (string) $dp->Veta1['dan_psl23_e'], 'ř.5 samovyměřená daň');
        self::assertNull($this->finding('reverse_charge_domestic_code'));
    }

    /** Zatržení přenesené povinnosti bez poslaných položek (částečná úprava) srovná uložené řádky taky. */
    public function testReconcileWithoutHeaderCodeDerivesThirdCountryService(): void
    {
        $d = fn (int $day) => sprintf('%04d-%02d-%02d', self::YEAR, self::MONTH, $day);
        $usVend = $this->client('US dodavatel služby IO', $this->countryId('US'), null, vendor: true);
        $id = $this->purchase('IO-2097-201', $usVend, null, true, $d(16), $d(16), [[5000, 0, 21]]);
        $rate21 = (int) ($this->db->pdo()->query('SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code = '40', vat_rate_id = ? WHERE purchase_invoice_id = ?")
            ->execute([$rate21, $id]);

        self::assertSame(1, $this->purchases->reconcileReverseChargeItemCodes($id));
        $code = $this->db->pdo()->prepare('SELECT vat_classification_code FROM purchase_invoice_items WHERE purchase_invoice_id = ?');
        $code->execute([$id]);
        self::assertSame('24', $code->fetchColumn(), 'Služba ze 3. země se samovyměřuje na ř.12.');

        $this->db->pdo()->prepare('UPDATE purchase_invoices SET reverse_charge = 0 WHERE id = ?')->execute([$id]);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code = '40' WHERE purchase_invoice_id = ?")->execute([$id]);
        self::assertSame(0, $this->purchases->reconcileReverseChargeItemCodes($id), 'Bez přenesené povinnosti zůstává tuzemský kód.');
    }

    /** @return array<string,mixed>|null */
    private function finding(string $check): ?array
    {
        foreach ($this->crossCheck->check($this->supplierId, self::YEAR, self::MONTH, 'monthly') as $f) {
            if ($f['check'] === $check) {
                return $f;
            }
        }
        return null;
    }

    // ── helpers (vzor KhDphTaxScenariosTest) ─────────────────────────────────

    private function countryId(string $iso2): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM countries WHERE iso2 = ? LIMIT 1');
        $stmt->execute([$iso2]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function client(string $name, int $countryId, ?string $dic, bool $customer = false, bool $vendor = false): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, ?, "test@example.com", "cs", ?, ?, ?)'
        );
        $stmt->execute([$this->supplierId, $name, $countryId, $dic, $this->currencyId, $customer ? 1 : 0, $vendor ? 1 : 0]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->clientIds[] = $id;
        return $id;
    }

    /** @param list<array{0:float,1:float,2:float}> $items [base, vat, vat_rate_snapshot] */
    private function sale(string $varsymbol, int $clientId, ?string $code, string $issue, string $tax, array $items, string $type = 'invoice'): void
    {
        [$base, $vat, $with] = $this->sumItems($items);
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat,
                 status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, "issued", ?, ?)'
        );
        $stmt->execute([
            $this->supplierId, $varsymbol, $type, $clientId, $issue, $tax, $issue,
            $this->currencyId, $base, $vat, $with, $code, $this->userId,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->invoiceIds[] = $id;
        $this->insertItems('invoice_items', 'invoice_id', $id, $items);
    }

    /** @param list<array{0:float,1:float,2:float}> $items [base, vat, vat_rate_snapshot] */
    private function purchase(string $number, int $vendorId, ?string $code, bool $rc, string $issue, ?string $tax, array $items): int
    {
        [$base, $vat, $with] = $this->sumItems($items);
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, reverse_charge, vendor_snapshot,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, "invoice", ?, ?, ?, ?, ?, ?, "{}", ?, ?, ?, "received", ?, ?)'
        );
        $stmt->execute([
            $this->supplierId, $vendorId, $number, $issue, $tax, $issue, $issue,
            $this->currencyId, $rc ? 1 : 0, $base, $vat, $with, $code, $this->userId,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->purchaseIds[] = $id;
        $this->insertItems('purchase_invoice_items', 'purchase_invoice_id', $id, $items);
        return $id;
    }

    /**
     * @param list<array{0:float,1:float,2:float}> $items
     * @return array{0:float,1:float,2:float} [base, vat, with]
     */
    private function sumItems(array $items): array
    {
        $base = 0.0; $vat = 0.0;
        foreach ($items as $it) { $base += $it[0]; $vat += $it[1]; }
        return [$base, $vat, $base + $vat];
    }

    /** @param list<array{0:float,1:float,2:float}> $items */
    private function insertItems(string $table, string $fk, int $id, array $items): void
    {
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO {$table}
                ({$fk}, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Test položka IO', 1, 'ks', ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($items as $i => $it) {
            [$base, $vat, $snapshot] = $it;
            $stmt->execute([$id, $base, $this->vatRateId, $snapshot, $base, $vat, $base + $vat, $i]);
        }
    }
}
