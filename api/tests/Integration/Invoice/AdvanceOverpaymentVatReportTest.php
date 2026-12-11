<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\AdvancePartialDrawdown;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Invoice\PaymentTaxDocumentCreator;
use MyInvoice\Service\Invoice\ProformaPaymentDocuments;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Roční vyúčtování odečítající všechny měsíční zálohy s daňovými doklady k platbě a končící
 * přeplatkem: v přiznání k DPH i kontrolním hlášení za období DUZP vyúčtování vyjde záporný
 * rozdíl plnění a odpočtů § 37a, daň záloh zůstává v obdobích jejich DDKP.
 */
#[Group('integration')]
final class AdvanceOverpaymentVatReportTest extends TestCase
{
    private const YEAR = 2085;

    private Connection $db;
    private InvoicePaymentService $payments;
    private PaymentTaxDocumentCreator $taxDocCreator;
    private AdvancePartialDrawdown $drawdown;
    private DphPriznaniBuilder $dph;
    private KontrolniHlaseniBuilder $kh;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $rate21Id = 0;
    private int $rate12Id = 0;
    private int $userId = 0;
    private int $clientId = 0;
    /** @var int[] */
    private array $invoiceIds = [];
    /** @var array<string,mixed> */
    private array $origSupplier = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db            = $c->get(Connection::class);
            $this->payments      = $c->get(InvoicePaymentService::class);
            $this->taxDocCreator = $c->get(PaymentTaxDocumentCreator::class);
            $this->drawdown      = $c->get(AdvancePartialDrawdown::class);
            $this->dph           = $c->get(DphPriznaniBuilder::class);
            $this->kh            = $c->get(KontrolniHlaseniBuilder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->rate21Id   = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 AND valid_to IS NULL AND is_reverse_charge = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->rate12Id   = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 12 AND valid_to IS NULL AND is_reverse_charge = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId             = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->currencyId === 0 || $this->rate21Id === 0
            || $this->rate12Id === 0 || $this->userId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }

        $this->origSupplier = $pdo->query(
            "SELECT is_vat_payer, is_identified, dic, proforma_payment_document, accounting_mode, allow_refund_invoices FROM supplier WHERE id = {$this->supplierId}"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        // Výkazy DPH na formě účetnictví nezávisí. Zálohy tu hradí ruční úhrada, kterou podvojné
        // účetnictví čerpat nedovolí (advance_receipt_not_posted), proto daňová evidence.
        // Vyúčtování s přeplatkem je doklad k vyplacení, který firma musí povolovat.
        $pdo->prepare("UPDATE supplier SET is_vat_payer = 1, is_identified = 0, dic = 'CZ12345678', proforma_payment_document = ?, accounting_mode = 'tax_evidence', allow_refund_invoices = 1 WHERE id = ?")
            ->execute([ProformaPaymentDocuments::MODE_MANUAL, $this->supplierId]);

        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                 language, currency_default_id, is_customer)
             VALUES (?, "Odběratel ročního vyúčtování", "Test 1", "Praha", "11000", ?, "CZ11111118",
                     "zalohy@example.com", "cs", ?, 1)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($this->origSupplier !== []) {
            $pdo->prepare('UPDATE supplier SET is_vat_payer = ?, is_identified = ?, dic = ?, proforma_payment_document = ?, accounting_mode = ?, allow_refund_invoices = ? WHERE id = ?')
                ->execute([
                    $this->origSupplier['is_vat_payer'],
                    $this->origSupplier['is_identified'],
                    $this->origSupplier['dic'],
                    $this->origSupplier['proforma_payment_document'],
                    $this->origSupplier['accounting_mode'],
                    $this->origSupplier['allow_refund_invoices'],
                    $this->supplierId,
                ]);
        }
        foreach (array_reverse($this->invoiceIds) as $id) {
            $pdo->prepare('DELETE FROM invoice_payments WHERE invoice_id = ?')->execute([$id]);
            $pdo->prepare('UPDATE invoice_items SET advance_invoice_id = NULL WHERE advance_invoice_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
        }
        if ($this->clientId > 0) {
            $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$this->clientId]);
        }
        $this->db->close();
    }

    public function testOverpaidAnnualBillingReportsNegativeBaseAndVatInItsPeriod(): void
    {
        // Dvanáct měsíčních záloh po 1 000 Kč (21 %), každá s DDKP v měsíci úhrady.
        $advances = [];
        for ($m = 1; $m <= 12; $m++) {
            $date = sprintf('%d-%02d-05', self::YEAR, $m);
            $pf = $this->document('proforma', sprintf('%d%02d0001', self::YEAR, $m), $date, [[826.45, 173.55, '1', $this->rate21Id, 21.0]], 'issued', null);
            $this->advanceTaxDocument($pf, 1000.00, sprintf('%d-%02d-10', self::YEAR, $m), sprintf('%d%02d0101', self::YEAR, $m));
            $advances[] = $pf;
        }
        $january = $this->returnTotals(1);
        self::assertSame(826, $january['obrat23'], 'DDKP lednové zálohy je v přiznání za leden.');
        self::assertSame(174, $january['dan23']);

        // Roční vyúčtování s DUZP 31. 12.: plnění 8 509,50 + 1 787,00, odečte všech 12 záloh celých.
        $finalId = $this->document('invoice', null, self::YEAR . '-12-31', [[8509.50, 1787.00, '1', $this->rate21Id, 21.0]], 'draft', self::YEAR . '-12-31');
        $this->drawdown->applyFull($this->supplierId, $finalId, $advances);
        $this->db->pdo()->prepare("UPDATE invoices SET varsymbol = ?, status = 'issued' WHERE id = ?")->execute([self::YEAR . '129901', $finalId]);
        $amount = (float) $this->db->pdo()->query("SELECT amount_to_pay FROM invoices WHERE id = {$finalId}")->fetchColumn();
        self::assertEqualsWithDelta(-1703.50, $amount, 0.001, 'Přeplatek k vrácení.');

        $row = $this->khRow(12, $finalId);
        self::assertSame('A.5', $row['section'], 'Výsledek vyúčtování |−1 703,50| je do 10 000 Kč: souhrnná věta A.5 i s DIČ odběratele.');
        self::assertEqualsWithDelta(-1407.90, $row['base21'], 0.001, 'Základ 8 509,50 − 12 × 826,45.');
        self::assertEqualsWithDelta(-295.60, $row['vat21'], 0.001, 'DPH 1 787,00 − 12 × 173,55.');

        $december = $this->returnTotals(12);
        // ř. 1 za prosinec zaokrouhlí součet řádku: DDKP prosincové zálohy 826,45 a výsledek vyúčtování −1 407,90.
        self::assertSame(-581, $december['obrat23'], 'ř. 1 za prosinec: DDKP prosincové zálohy a záporný výsledek vyúčtování.');
        self::assertSame(-122, $december['dan23'], 'Daň 173,55 − 295,60.');
    }

    /** @return array{obrat23:int, dan23:int, obrat5:int, dan5:int} */
    private function returnTotals(int $month): array
    {
        $xml = new \SimpleXMLElement($this->dph->build($this->supplierId, self::YEAR, $month, 'monthly')['xml']);
        $veta = $xml->DPHDP3->Veta1;
        return [
            'obrat23' => (int) ($veta['obrat23'] ?? 0),
            'dan23'   => (int) ($veta['dan23'] ?? 0),
            'obrat5'  => (int) ($veta['obrat5'] ?? 0),
            'dan5'    => (int) ($veta['dan5'] ?? 0),
        ];
    }

    private function advanceTaxDocument(int $proformaId, float $amount, string $date, string $varsymbol): void
    {
        $paid = $this->payments->recordPayment($proformaId, $amount, $date, ['source' => 'manual']);
        $taxDocId = $this->taxDocCreator->createForPayment($paid['payment_id'], $this->userId);
        $this->invoiceIds[] = $taxDocId;
        $this->db->pdo()->prepare("UPDATE invoices SET varsymbol = ?, status = 'paid', paid_at = ? WHERE id = ?")
            ->execute([$varsymbol, $date, $taxDocId]);
    }

    /** @return array<string,mixed> */
    private function khRow(int $month, int $invoiceId): array
    {
        foreach ($this->kh->sectionDocuments($this->supplierId, self::YEAR, $month)['sections'] as $section => $data) {
            foreach ($data['rows'] as $row) {
                if ((int) ($row['invoice_id'] ?? 0) === $invoiceId) {
                    return $row + ['section' => $section];
                }
            }
        }
        self::fail("Doklad #{$invoiceId} chybí v soupisu KH.");
    }

    /** @param list<array{0:float,1:float,2:string,3:int,4:float}> $items [základ, DPH, kód, id sazby, sazba] */
    private function document(string $type, ?string $varsymbol, string $date, array $items, string $status, ?string $taxDate): int
    {
        $pdo = $this->db->pdo();
        $base = array_sum(array_column($items, 0));
        $vat = array_sum(array_column($items, 1));
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat,
                 status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->supplierId, $varsymbol, $type, $this->clientId, $date, $taxDate, $date, $this->currencyId,
            round($base, 2), round($vat, 2), round($base + $vat, 2), $status, $items[0][2], $this->userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        $this->invoiceIds[] = $id;

        $stmt = $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, vat_classification_code, order_index)
             VALUES (?, "Dílo", 1, "ks", ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($items as $i => [$itemBase, $itemVat, $code, $rateId, $rate]) {
            $stmt->execute([$id, $itemBase, $rateId, $rate, $itemBase, $itemVat, $itemBase + $itemVat, $code, $i]);
        }
        return $id;
    }
}
