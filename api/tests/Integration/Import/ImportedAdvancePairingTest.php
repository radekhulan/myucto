<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\ImportedAdvancePairing;
use MyInvoice\Service\Import\InvoiceImportService;
use MyInvoice\Service\Invoice\AdvanceVsDrawdown;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Import vyúčtování záloh z Pohoda XML (dodávky energií): konečná faktura odečítá měsíční
 * zálohy řádky `<inv:invoiceAdvancePaymentItem>` s dnem platby v poznámce, číslo zákazníka
 * je jen v textu dokladu a VS faktury je její číslo. Zálohy (proformy s platebním VS = číslo
 * zákazníka) i daňové doklady k platbě v MyÚčtu už jsou.
 *
 * Hlídá: párovací klíč, dohledání odběratele bez IČO (pořadí jména, adresa, klíč), úplné
 * automatické čerpání, přeplatek, rozpis chybějících plateb, opakovaný import a odkaz
 * ze zdrojového systému, účet pro vrácení přeplatku a originál PDF.
 *
 * Data jsou syntetická, všechno běží v transakci, kterou tearDown vrátí.
 */
#[Group('integration')]
final class ImportedAdvancePairingTest extends BankPostingTestCase
{
    private const KEY = '900111';
    private const PAID = ['03-15', '04-15', '05-15'];

    private InvoiceImportService $import;
    private int $rate21 = 0;
    private string $supplierIc = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->import = $this->container->get(InvoiceImportService::class);
        $pdo = $this->db->pdo();
        $this->rate21 = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 AND valid_to IS NULL AND is_reverse_charge = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->rate21 === 0) {
            self::markTestSkipped('Chybí sazba DPH 21 %.');
        }
        $stmt = $pdo->prepare("SELECT id FROM currencies WHERE supplier_id = ? AND code = 'CZK' ORDER BY is_default DESC, id LIMIT 1");
        $stmt->execute([$this->supplierId]);
        $czk = (int) ($stmt->fetchColumn() ?: 0);
        if ($czk === 0) {
            self::markTestSkipped('Firma nemá měnu CZK.');
        }
        $this->currencyId = $czk;
        $ic = $pdo->prepare('SELECT ic FROM supplier WHERE id = ?');
        $ic->execute([$this->supplierId]);
        $this->supplierIc = preg_replace('/\D/', '', (string) $ic->fetchColumn()) ?: '';
        if ($this->supplierIc === '') {
            $this->supplierIc = '12345678';
            $pdo->prepare('UPDATE supplier SET ic = ? WHERE id = ?')->execute([$this->supplierIc, $this->supplierId]);
        }
        $this->setRefundsAllowed(true);
    }

    public function testFullyPairedSettlementIsIssuedOnExistingCardWithReversedName(): void
    {
        $card = $this->person('Testovací Jana', 'Lipová 7', 'Testov', '12345');
        $this->advances($card, self::PAID);

        $r = $this->importOne($this->xml('2099000101', supplyBase: 2500.123456));

        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        self::assertSame($card, (int) $r['client_id'], 'Jméno v opačném pořadí se stejnou adresou je táž karta.');
        $inv = $this->row((int) $r['invoice_id']);
        self::assertSame('sent', $inv['status'], implode(' ', $r['warnings']));
        self::assertSame('2099000101', $inv['varsymbol'], 'VS faktury zůstává její číslo.');
        self::assertSame(self::KEY, $inv['advance_pairing_symbol']);
        self::assertStringContainsString('Vyúčtování klienta č. ' . self::KEY, (string) $inv['note_above_items']);
        self::assertEqualsWithDelta(25.15, (float) $inv['amount_to_pay'], 0.001);
        self::assertSame(3, $this->deductionLines((int) $r['invoice_id']));
        self::assertEqualsWithDelta(-2479.35, $this->deductionBase((int) $r['invoice_id']), 0.001, 'Základ odpočtu z DDKP.');
        self::assertStringContainsString('spárovali', implode(' ', $r['notes']));
        self::assertTrue(ImportedAdvancePairing::ISSUE_WHEN_FULLY_PAIRED);
    }

    public function testOverpaymentBecomesRefundSettlement(): void
    {
        $card = $this->person('Jana Testovací', 'Lipová 7', 'Testov', '12345');
        $this->advances($card, self::PAID);

        $r = $this->importOne($this->xml('2099000102', supplyBase: 2219.6));

        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        $inv = $this->row((int) $r['invoice_id']);
        self::assertSame('sent', $inv['status'], implode(' ', $r['warnings']));
        self::assertEqualsWithDelta(-314.28, (float) $inv['amount_to_pay'], 0.001, 'Přeplatek k vrácení.');
    }

    public function testOverpaymentWithoutRefundsAllowedStaysDraft(): void
    {
        $this->setRefundsAllowed(false);
        $card = $this->person('Jana Testovací', 'Lipová 7', 'Testov', '12345');
        $this->advances($card, self::PAID);

        $r = $this->importOne($this->xml('2099000103', supplyBase: 2219.6));

        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        self::assertSame('draft', $this->row((int) $r['invoice_id'])['status']);
        self::assertSame(0, $this->deductionLines((int) $r['invoice_id']), 'Nic se nečerpá zčásti.');
        self::assertStringContainsString('přeplatkem', implode(' ', $r['warnings']));
    }

    public function testMissingLatestPaymentIsItemisedAndBulkActionPairsItLater(): void
    {
        $card = $this->person('Jana Testovací', 'Lipová 7', 'Testov', '12345');
        $this->advances($card, ['03-15', '04-15']);

        $r = $this->importOne($this->xml('2099000104', supplyBase: 2500.123456));

        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        $id = (int) $r['invoice_id'];
        $inv = $this->row($id);
        self::assertSame('draft', $inv['status']);
        self::assertSame(self::KEY, $inv['advance_pairing_symbol']);
        self::assertSame(0, $this->deductionLines($id));
        $warnings = implode(' ', $r['warnings']);
        self::assertStringContainsString(
            'Platba z 15. 5. 2099 ve výši 1 000,00 Kč: chybí zálohová faktura nebo daňový doklad k přijaté platbě s VS ' . self::KEY,
            $warnings,
        );
        self::assertStringNotContainsString('Platba z 15. 3. 2099', $warnings, 'Spárovatelné platby se nevypisují.');
        self::assertStringContainsString('Odečíst zálohu', $warnings);

        // Účetní zálohu i DDKP k poslední platbě vystaví zpětně, pak hromadná akce podle VS.
        $this->advances($card, ['05-15'], issueDate: self::YEAR . '-06-20');
        $vs = $this->container->get(AdvanceVsDrawdown::class);
        $preview = $vs->previewOne($this->supplierId, $id);
        self::assertTrue($preview['ready'], (string) $preview['message']);
        self::assertCount(3, $preview['advances']);
        self::assertEqualsWithDelta(25.15, $preview['amount_to_pay_after'], 0.001);
    }

    public function testCustomerFoundByPairingKeyDespiteChangedName(): void
    {
        $card = $this->person('Jana Nováková', 'Lipová 7', 'Testov', '12345');
        $this->advances($card, self::PAID);

        $r = $this->importOne($this->xml('2099000105', supplyBase: 2500.123456));

        self::assertSame($card, (int) $r['client_id'], 'Zálohy pod číslem zákazníka určují kartu.');
        self::assertSame('sent', $this->row((int) $r['invoice_id'])['status']);
    }

    public function testSameNameElsewhereCreatesNewCardWithWarning(): void
    {
        $card = $this->person('Jana Testovací', 'Dlouhá 1', 'Jinov', '54321');

        $r = $this->importOne($this->xml('2099000106', supplyBase: 2500.123456));

        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        self::assertNotSame($card, (int) $r['client_id']);
        self::assertStringContainsString('adresa na dokladu', implode(' ', $r['warnings']));
        self::assertSame('draft', $this->row((int) $r['invoice_id'])['status'], 'Nová karta zálohy nemá.');
    }

    public function testReimportIsSkippedAndExtIdChangeIsReported(): void
    {
        $card = $this->person('Jana Testovací', 'Lipová 7', 'Testov', '12345');
        $this->advances($card, self::PAID);
        $xml = $this->xml('2099000107', supplyBase: 2500.123456, extId: 'SRC-7001');

        $first = $this->importOne($xml);
        self::assertSame('created', $first['status'], (string) ($first['reason'] ?? ''));
        self::assertSame('SRC-7001', $this->row((int) $first['invoice_id'])['import_ext_ref']);

        $again = $this->importOne($xml);
        self::assertSame('skipped', $again['status']);
        self::assertSame(3, $this->deductionLines((int) $first['invoice_id']), 'Opakovaný import čerpání nemění.');

        $renumbered = $this->importOne($this->xml('2099000177', supplyBase: 2500.123456, extId: 'SRC-7001'));
        self::assertSame('skipped', $renumbered['status'], 'Týž doklad ze zdroje pod jiným číslem.');
        self::assertSame((int) $first['invoice_id'], (int) $renumbered['invoice_id']);

        $changed = $this->importOne($this->xml('2099000107', supplyBase: 2600.0, extId: 'SRC-7002'));
        self::assertSame('skipped', $changed['status']);
        self::assertStringContainsString('jiný odkaz ze zdrojového systému', implode(' ', $changed['warnings']));
    }

    public function testRefundAccountAndCompanionPdfAreTakenOver(): void
    {
        $card = $this->person('Jana Testovací', 'Lipová 7', 'Testov', '12345');
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
        $out = $this->import->importBundle([
            ['name' => 'vyuctovani-108.xml', 'content' => $this->xml('2099000108', supplyBase: 2500.123456, account: ['123457', '0100'])],
            ['name' => 'vyuctovani-108.pdf', 'content' => $pdf],
        ], $this->supplierId, $this->userId, 'issued');

        self::assertCount(1, $out['results'], 'PDF ke stejnojmennému XML není samostatný doklad.');
        $r = $out['results'][0];
        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        self::assertNotEmpty($this->row((int) $r['invoice_id'])['imported_pdf_path']);
        self::assertStringContainsString('originál PDF', implode(' ', $r['notes']));
        $acc = $this->db->pdo()->prepare('SELECT COUNT(*) FROM client_bank_accounts WHERE client_id = ? AND account_number LIKE ?');
        $acc->execute([$card, '%123457%']);
        self::assertSame(1, (int) $acc->fetchColumn());
    }

    // ── fixtury ──────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function importOne(string $xml): array
    {
        $out = $this->import->importBundle([['name' => 'vyuctovani.xml', 'content' => $xml]], $this->supplierId, $this->userId, 'issued');
        self::assertCount(1, $out['results']);
        return $out['results'][0];
    }

    private function setRefundsAllowed(bool $allowed): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = ? WHERE id = ?')->execute([(int) $allowed, $this->supplierId]);
    }

    private function person(string $name, string $street, string $city, string $zip): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, ?, ?, ?, ?, "odberatel@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $name, $street, $city, $zip, $this->czId, $this->currencyId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Měsíční zálohy po 1 000 Kč s platebním VS = číslo zákazníka, zaplacené bankou v dané dny,
     * každá s DDKP 826,45 + 173,55 ke dni platby.
     *
     * @param list<string> $paidDays měsíc-den v roce YEAR
     */
    private function advances(int $client, array $paidDays, ?string $issueDate = null): void
    {
        static $seq = 0;
        $pdo = $this->db->pdo();
        foreach ($paidDays as $day) {
            $seq++;
            $paid = self::YEAR . '-' . $day;
            $proforma = $this->document('proforma', 'ZF' . self::YEAR . sprintf('%04d', $seq), $client, $issueDate ?? $paid, null);
            $pdo->prepare('UPDATE invoices SET payment_variable_symbol = ? WHERE id = ?')->execute([self::KEY, $proforma]);
            $tx = $this->transaction($this->statement(), 1000.00, [
                'match_status' => 'auto_exact', 'matched_invoice_id' => $proforma, 'posted_at' => $paid, 'variable_symbol' => self::KEY,
            ]);
            $this->invoicePayment($proforma, $tx, 1000.00);
            $pdo->prepare('UPDATE invoice_payments SET paid_on = ?, variable_symbol = ? WHERE bank_transaction_id = ?')
                ->execute([$paid, self::KEY, $tx]);
            $res = $this->service->handleTransaction($tx, $this->userId);
            self::assertSame('posted', $res['action'], 'Úhrada zálohy se má zaúčtovat: ' . ($res['reason'] ?? ''));
            $pdo->prepare("UPDATE invoices SET paid_total = 1000, status = 'paid' WHERE id = ?")->execute([$proforma]);
            $ddkp = $this->document('tax_document', 'DD' . self::YEAR . sprintf('%04d', $seq), $client, $paid, $proforma);
            $pdo->prepare('UPDATE invoice_payments SET tax_document_invoice_id = ? WHERE bank_transaction_id = ?')->execute([$ddkp, $tx]);
        }
    }

    private function document(string $type, string $number, int $clientId, string $date, ?int $parentId): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, prices_include_vat, total_without_vat, total_vat, total_with_vat,
                 paid_total, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1, 826.45, 173.55, 1000.00, 0, "issued", "1", ?)'
        )->execute([$this->supplierId, $number, $type, $parentId, $clientId, $date, $date, $date, $this->currencyId, $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code)
             VALUES (?, 'Záloha na dodávku plynu', 1, 'ks', 826.45, ?, 21, 826.45, 173.55, 1000.00, 0, '1')"
        )->execute([$id, $this->rate21]);
        return $id;
    }

    /**
     * Syntetické vyúčtování ve tvaru exportu dodavatele energií: plnění bez DPH v nezaokrouhlené
     * jednotkové ceně, tři odpočty záloh po 1 000 Kč se dnem platby v poznámce, nezaokrouhlená
     * rekapitulace a `liquidation` = částka k úhradě.
     *
     * @param array{0:string,1:string}|null $account
     */
    private function xml(string $number, float $supplyBase, ?string $extId = null, ?array $account = null): string
    {
        $year = self::YEAR;
        $advanceBase = 826.446281;
        $advanceVat = 173.553719;
        $advances = '';
        foreach (self::PAID as $day) {
            $advances .= <<<ADV
                    <inv:invoiceAdvancePaymentItem>
                      <inv:text>Záloha</inv:text>
                      <inv:quantity>1</inv:quantity>
                      <inv:rateVAT>high</inv:rateVAT>
                      <inv:homeCurrency>
                        <typ:unitPrice>-{$advanceBase}</typ:unitPrice>
                        <typ:price>-{$advanceBase}</typ:price>
                        <typ:priceVAT>-{$advanceVat}</typ:priceVAT>
                        <typ:priceSum>-1000</typ:priceSum>
                      </inv:homeCurrency>
                      <inv:note>Platba zákazníka č. 900111, (platba přijata {$year}-{$day})</inv:note>
                    </inv:invoiceAdvancePaymentItem>

                ADV;
        }
        $supplyVat = $supplyBase * 0.21;
        $base = $supplyBase - 3 * $advanceBase;
        $vat = $supplyVat - 3 * $advanceVat;
        $sum = $base + $vat;
        $extXml = $extId !== null ? "<inv:extId><typ:ids>{$extId}</typ:ids><typ:exSystemName>Transformace</typ:exSystemName></inv:extId>" : '';
        $accXml = $account !== null
            ? "<inv:paymentAccount><typ:accountNo>{$account[0]}</typ:accountNo><typ:bankCode>{$account[1]}</typ:bankCode></inv:paymentAccount>"
            : '';

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <dat:dataPack xmlns:dat="http://www.stormware.cz/schema/version_2/data.xsd"
                          xmlns:inv="http://www.stormware.cz/schema/version_2/invoice.xsd"
                          xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd"
                          version="2.0" id="T1" ico="{$this->supplierIc}" application="Transformace">
              <dat:dataPackItem version="2.0" id="T1-1">
                <inv:invoice version="2.0">
                  <inv:invoiceHeader>
                    {$extXml}
                    <inv:invoiceType>issuedInvoice</inv:invoiceType>
                    <inv:number><typ:numberRequested>{$number}</typ:numberRequested></inv:number>
                    <inv:symVar>{$number}</inv:symVar>
                    <inv:date>{$year}-06-10</inv:date>
                    <inv:dateTax>{$year}-05-31</inv:dateTax>
                    <inv:dateDue>{$year}-06-24</inv:dateDue>
                    <inv:text>Vyúčtování klienta č. 900111</inv:text>
                    <inv:partnerIdentity>
                      <typ:address>
                        <typ:company>Jana Testovací</typ:company>
                        <typ:city>Testov</typ:city>
                        <typ:street>Lipová 7</typ:street>
                        <typ:zip>12345</typ:zip>
                        <typ:email>odberatel@example.test</typ:email>
                      </typ:address>
                    </inv:partnerIdentity>
                    {$accXml}
                    <inv:liquidation><typ:amountHome>{$sum}</typ:amountHome></inv:liquidation>
                  </inv:invoiceHeader>
                  <inv:invoiceDetail>
                    <inv:invoiceItem>
                      <inv:text>Dodávka zemního plynu</inv:text>
                      <inv:quantity>1</inv:quantity>
                      <inv:payVAT>false</inv:payVAT>
                      <inv:rateVAT>high</inv:rateVAT>
                      <inv:homeCurrency><typ:unitPrice>{$supplyBase}</typ:unitPrice></inv:homeCurrency>
                    </inv:invoiceItem>
            {$advances}
                  </inv:invoiceDetail>
                  <inv:invoiceSummary>
                    <inv:homeCurrency>
                      <typ:priceNone>0</typ:priceNone>
                      <typ:priceHigh>{$base}</typ:priceHigh>
                      <typ:priceHighVAT rate="21">{$vat}</typ:priceHighVAT>
                      <typ:priceHighSum>{$sum}</typ:priceHighSum>
                    </inv:homeCurrency>
                  </inv:invoiceSummary>
                </inv:invoice>
              </dat:dataPackItem>
            </dat:dataPack>
            XML;
    }

    /** @return array<string,mixed> */
    private function row(int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$invoiceId, $this->supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    private function deductionLines(int $invoiceId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ? AND advance_invoice_id IS NOT NULL');
        $stmt->execute([$invoiceId]);
        return (int) $stmt->fetchColumn();
    }

    private function deductionBase(int $invoiceId): float
    {
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(SUM(total_without_vat), 0) FROM invoice_items WHERE invoice_id = ? AND advance_invoice_id IS NOT NULL');
        $stmt->execute([$invoiceId]);
        return round((float) $stmt->fetchColumn(), 2);
    }
}
