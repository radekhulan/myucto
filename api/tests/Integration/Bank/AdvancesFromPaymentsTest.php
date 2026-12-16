<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Action\Bank\AdvancesFromPaymentsAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Invoice\AdvancePairingClients;
use MyInvoice\Service\Invoice\AdvancePartialDrawdown;
use MyInvoice\Service\Mail\PaymentThanksOutbox;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Zálohy z bankovních plateb: platba s VS = číslo zákazníka → zálohová faktura odběratele,
 * spárování platby a daňový doklad k přijaté platbě (DUZP = den platby), každá platba ve vlastní
 * transakci, opakované spuštění nic nezdvojí.
 *
 * Odběratele určuje číslo zákazníka na jeho dřívějších zálohách ({@see AdvancePairingClients}),
 * stejně jako import konečné faktury, takže vzniklé zálohy odečte pozdější vyúčtování podle VS.
 */
#[Group('integration')]
final class AdvancesFromPaymentsTest extends StockTestCase
{
    private const DATE = '2026-11-12';

    private int $supplierId = 0;
    private int $statementId = 0;
    private int $clientA = 0;

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($this->supplierIds as $sid) {
                $pdo->prepare('DELETE FROM bank_statements WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE FROM tax_submissions WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE FROM activity_log WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare("DELETE FROM mail_outbox WHERE JSON_VALUE(payload, '$.supplier_id') = ?")->execute([(string) $sid]);
                $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE FROM invoice_counters WHERE supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    public function testPreviewExplainsEveryPaymentAndExecutionCreatesAdvanceWithTaxDocumentOnce(): void
    {
        // Výchozí režim firmy zakládá po doplacení zálohy vyúčtovací fakturu; hromadná akce
        // slibuje daňový doklad k platbě, takže ho musí vystavit i tady.
        $this->fixture(proformaMode: 'final_on_full_payment');
        $pdo = $this->db->pdo();

        $clientB = $this->client($this->supplierId, 'Odběratel B');
        $clientC = $this->client($this->supplierId, 'Odběratel C');
        $this->issuedProforma($clientB, '260300', 500.0, 'paid');
        $this->issuedProforma($clientC, '260300', 500.0, 'paid');
        // Neuhrazená záloha na 1 200 Kč: platbu na ni je třeba spárovat, ne vystavit další.
        $unpaid = $this->issuedProforma($this->clientA, '260289', 1200.0, 'issued', 'Dodávka plynu - záloha');

        $ready = $this->tx(1500.0, '0000260289');
        $ambiguous = $this->tx(800.0, '260300');
        $unknown = $this->tx(700.0, '999999');
        $this->tx(-100.0, '260289');
        $ignored = $this->tx(1500.0, '260289', 'ignored');
        $existing = $this->tx(1200.0, '260289');
        $foreign = $this->tx(50.0, '260289', 'unmatched', 'EUR');

        $preview = $this->json($this->action()->preview($this->request('GET'), new Psr7Response(), ['id' => (string) $this->statementId]));
        $rows = array_column($preview['rows'], null, 'transaction_id');

        self::assertSame(6, $preview['summary']['incoming']);
        self::assertSame(1, $preview['summary']['outgoing']);
        self::assertSame(1, $preview['summary']['ready']);
        self::assertTrue($rows[$ready]['ready']);
        self::assertSame($this->clientA, $rows[$ready]['client_id']);
        self::assertTrue($rows[$ready]['tax_document']);
        self::assertSame('Dodávka plynu - záloha', $rows[$ready]['item']['description']);
        self::assertEqualsWithDelta(21.0, $rows[$ready]['item']['vat_rate'], 0.001);
        self::assertSame('ambiguous_customer', $rows[$ambiguous]['reason']);
        self::assertCount(2, $rows[$ambiguous]['candidates']);
        self::assertSame('unknown_customer', $rows[$unknown]['reason']);
        self::assertSame('ignored', $rows[$ignored]['reason']);
        self::assertSame('proforma_exists', $rows[$existing]['reason']);
        self::assertSame($unpaid, $rows[$existing]['existing_proforma']['id']);
        self::assertSame('currency', $rows[$foreign]['reason']);

        $result = $this->json($this->action()->execute(
            $this->request('POST', ['items' => [['transaction_id' => $ready, 'client_id' => $this->clientA]]]),
            new Psr7Response(),
            ['id' => (string) $this->statementId],
        ));
        $row = $result['rows'][0];
        self::assertTrue($row['created'], json_encode($row, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame(1, $result['summary']['created']);

        $proforma = $this->invoice((int) $row['proforma_id']);
        self::assertSame('proforma', $proforma['invoice_type']);
        self::assertSame($this->clientA, (int) $proforma['client_id']);
        self::assertSame('paid', $proforma['status']);
        self::assertSame(self::DATE, $proforma['issue_date']);
        self::assertSame('0000260289', $proforma['payment_variable_symbol']);
        self::assertSame(1, (int) $proforma['prices_include_vat']);
        self::assertEqualsWithDelta(1500.0, (float) $proforma['total_with_vat'], 0.001);
        self::assertNotEmpty($proforma['varsymbol']);

        $payment = $pdo->prepare('SELECT invoice_id, tax_document_invoice_id, paid_on, source FROM invoice_payments WHERE bank_transaction_id = ?');
        $payment->execute([$ready]);
        $paymentRow = $payment->fetch(PDO::FETCH_ASSOC);
        self::assertSame((int) $row['proforma_id'], (int) $paymentRow['invoice_id']);
        self::assertSame('bank', $paymentRow['source']);
        self::assertSame((int) $row['tax_document_id'], (int) $paymentRow['tax_document_invoice_id']);

        $taxDocument = $this->invoice((int) $row['tax_document_id']);
        self::assertSame('tax_document', $taxDocument['invoice_type']);
        self::assertSame((int) $row['proforma_id'], (int) $taxDocument['parent_invoice_id']);
        self::assertSame('paid', $taxDocument['status']);
        self::assertSame(self::DATE, $taxDocument['tax_date']);
        self::assertNotEmpty($taxDocument['varsymbol']);
        self::assertEqualsWithDelta(1500.0, (float) $taxDocument['total_with_vat'], 0.001);
        self::assertEqualsWithDelta(260.33, (float) $taxDocument['total_vat'], 0.01);
        self::assertSame(0, $this->invoiceCount("invoice_type = 'invoice' AND parent_invoice_id = " . (int) $row['proforma_id']),
            'Vyúčtovací faktura nesmí vzniknout, platba je jen záloha.');

        $match = $pdo->prepare('SELECT match_status, matched_invoice_id FROM bank_transactions WHERE id = ?');
        $match->execute([$ready]);
        self::assertSame(['match_status' => 'manual', 'matched_invoice_id' => (int) $row['proforma_id']],
            array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $match->fetch(PDO::FETCH_ASSOC)));

        // Historické platby: hromadná akce nesmí odběratelům poslat děkovný e-mail za úhradu.
        $thanks = $pdo->prepare(
            "SELECT COUNT(*) FROM mail_outbox WHERE template = ? AND JSON_VALUE(payload, '$.invoice_id') = ?"
        );
        $thanks->execute([PaymentThanksOutbox::TEMPLATE, (string) $row['proforma_id']]);
        self::assertSame(0, (int) $thanks->fetchColumn(), 'Děkovný e-mail za úhradu se nesmí zařadit.');

        // Pozdější vyúčtování odběratele s VS = číslo zákazníka zálohu i s DDKP navrhne k odečtení.
        $final = $this->container->get(InvoiceRepository::class)->createDraft([
            'invoice_type' => 'invoice', 'client_id' => $this->clientA, 'currency_id' => $this->currencyIdFor($this->supplierId),
            'issue_date' => '2026-12-31', 'tax_date' => '2026-12-31', 'due_date' => '2027-01-14',
            'payment_variable_symbol' => '260289', 'prices_include_vat' => true,
        ], $this->userId);
        $candidates = array_column(
            $this->container->get(AdvancePartialDrawdown::class)->candidates($this->supplierId, $final),
            null,
            'id',
        );
        self::assertTrue($candidates[(int) $row['proforma_id']]['suggested'] ?? false, 'Záloha musí sedět na odečtení podle VS.');
        self::assertEqualsWithDelta(1500.0, $candidates[(int) $row['proforma_id']]['available'], 0.001);

        // Opakované spuštění: platba je spárovaná, nic dalšího nevznikne.
        $proformas = $this->invoiceCount("invoice_type = 'proforma'");
        $again = $this->json($this->action()->execute(
            $this->request('POST', ['items' => [['transaction_id' => $ready, 'client_id' => $this->clientA]]]),
            new Psr7Response(),
            ['id' => (string) $this->statementId],
        ));
        self::assertFalse($again['rows'][0]['created']);
        self::assertSame('already_matched', $again['rows'][0]['reason']);
        self::assertSame($proformas, $this->invoiceCount("invoice_type = 'proforma'"));
        self::assertSame(1, $this->invoiceCount("invoice_type = 'invoice'"), 'Jen koncept vyúčtování z testu.');
        self::assertSame(1, $this->invoiceCount("invoice_type = 'tax_document'"));
    }

    public function testFiledVatPeriodRefusesThePayment(): void
    {
        $this->fixture();
        $tx = $this->tx(1500.0, '260289');
        $this->db->pdo()->prepare(
            "INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_month, form_variant, status,
                                          xml_content, xml_size_bytes, xml_sha256)
             VALUES (?, 'dphdp3', 2026, 11, 'B', 'submitted', '<x/>', 4, ?)"
        )->execute([$this->supplierId, hash('sha256', '<x/>')]);

        $preview = $this->json($this->action()->preview($this->request('GET'), new Psr7Response(), ['id' => (string) $this->statementId]));
        self::assertSame('vat_period_filed', $preview['rows'][0]['reason']);
        self::assertStringContainsString('11/2026', (string) $preview['rows'][0]['detail']);

        $result = $this->json($this->action()->execute(
            $this->request('POST', ['items' => [['transaction_id' => $tx, 'client_id' => $this->clientA]]]),
            new Psr7Response(),
            ['id' => (string) $this->statementId],
        ));
        self::assertFalse($result['rows'][0]['created']);
        self::assertSame(1, $this->invoiceCount("invoice_type = 'proforma'"), 'Zůstane jen původní záloha z fixture.');
    }

    public function testNonVatPayerGetsAdvanceWithoutTaxDocument(): void
    {
        $this->fixture(vatPayer: false);
        $tx = $this->tx(1500.0, '260289');

        $result = $this->json($this->action()->execute(
            $this->request('POST', ['items' => [['transaction_id' => $tx, 'client_id' => $this->clientA]]]),
            new Psr7Response(),
            ['id' => (string) $this->statementId],
        ));
        $row = $result['rows'][0];
        self::assertTrue($row['created'], json_encode($row, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertNull($row['tax_document_id']);
        self::assertEqualsWithDelta(0.0, (float) $row['item']['vat_rate'], 0.001);
        $proforma = $this->invoice((int) $row['proforma_id']);
        self::assertSame('paid', $proforma['status']);
        self::assertEqualsWithDelta(0.0, (float) $proforma['total_vat'], 0.001);
        self::assertSame(0, $this->invoiceCount("invoice_type = 'tax_document'"));
    }

    /**
     * Firma se skladem: vystavení zálohy ani daňového dokladu skladem nehýbe, takže smí běžet
     * v transakci platby. Bez toho skladová větev vystavení otevírala vlastní transakci uvnitř
     * cizí a každá platba skončila chybou.
     */
    public function testStockEnabledCompanyProcessesPaymentInOneTransaction(): void
    {
        $this->fixture(stockEnabled: true);
        $tx = $this->tx(1500.0, '260289');

        $result = $this->json($this->action()->execute(
            $this->request('POST', ['items' => [['transaction_id' => $tx, 'client_id' => $this->clientA]]]),
            new Psr7Response(),
            ['id' => (string) $this->statementId],
        ));
        $row = $result['rows'][0];
        self::assertTrue($row['created'], json_encode($row, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('paid', $this->invoice((int) $row['tax_document_id'])['status']);
    }

    public function testExecutionRejectsCustomerChangedSincePreview(): void
    {
        $this->fixture();
        $tx = $this->tx(1500.0, '260289');
        $other = $this->client($this->supplierId, 'Jiný odběratel');

        $result = $this->json($this->action()->execute(
            $this->request('POST', ['items' => [['transaction_id' => $tx, 'client_id' => $other]]]),
            new Psr7Response(),
            ['id' => (string) $this->statementId],
        ));
        self::assertFalse($result['rows'][0]['created']);
        self::assertSame('customer_changed', $result['rows'][0]['reason']);
        self::assertSame(1, $this->invoiceCount("invoice_type = 'proforma'"));
    }

    public function testApiTokenAndMissingInvoiceRightsAreRejected(): void
    {
        $this->fixture();
        $tx = $this->tx(1500.0, '260289');
        $body = ['items' => [['transaction_id' => $tx, 'client_id' => $this->clientA]]];

        $bearer = $this->request('POST', $body)->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertGreaterThanOrEqual(400, $this->action()->execute($bearer, new Psr7Response(), ['id' => (string) $this->statementId])->getStatusCode());

        $readonly = $this->request('GET')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'readonly']);
        self::assertSame(403, $this->action()->preview($readonly, new Psr7Response(), ['id' => (string) $this->statementId])->getStatusCode());
        self::assertSame(1, $this->invoiceCount("invoice_type = 'proforma'"));
    }

    public function testPairingLookupResolvesCustomerNumberInBatch(): void
    {
        $this->fixture();
        $clientB = $this->client($this->supplierId, 'Odběratel B');
        $this->issuedProforma($clientB, '777', 100.0, 'paid');

        $found = AdvancePairingClients::lookup($this->db->pdo(), $this->supplierId, ['260289', '000777', '123']);
        self::assertSame([$this->clientA], array_column($found['260289'], 'id'));
        self::assertSame([$clientB], array_column($found['000777'], 'id'));
        self::assertArrayNotHasKey('123', $found);
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    private function fixture(bool $vatPayer = true, bool $stockEnabled = false, string $proformaMode = 'always_tax_document'): void
    {
        $pdo = $this->db->pdo();
        $this->supplierId = $this->createSupplier(stockEnabled: $stockEnabled);
        $pdo->prepare('UPDATE supplier SET is_vat_payer = ?, proforma_payment_document = ? WHERE id = ?')
            ->execute([$vatPayer ? 1 : 0, $proformaMode, $this->supplierId]);
        $pdo->prepare(
            "INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
             VALUES (?, '2000-01-01', ?, 0)"
        )->execute([$this->supplierId, $vatPayer ? 1 : 0]);
        $pdo->prepare("UPDATE currencies SET account_number = '1000000005', bank_code = '0100' WHERE id = ?")
            ->execute([$this->currencyIdFor($this->supplierId)]);

        $this->clientA = $this->client($this->supplierId, 'Odběratel A');
        $this->issuedProforma($this->clientA, '260289', 1500.0, 'paid', 'Dodávka plynu - záloha', $vatPayer);

        $pdo->prepare(
            "INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date)
             VALUES (?, 'zalohy.gpc', ?, '1000000005', '0100', 'CZK', ?)"
        )->execute([$this->supplierId, hash('sha256', uniqid('advpay', true)), self::DATE]);
        $this->statementId = (int) $pdo->lastInsertId();
    }

    private function issuedProforma(int $clientId, string $paymentVs, float $gross, string $status, string $description = 'Záloha', bool $withVat = true): int
    {
        $pdo = $this->db->pdo();
        $rateId = $withVat ? $this->vatRateId : (int) $pdo->query("SELECT id FROM vat_rates WHERE code = 'CZ-0'")->fetchColumn();
        $rate = $withVat ? (float) $this->vatRatePercent : 0.0;
        $net = round($gross / (1 + $rate / 100), 2);
        $pdo->prepare(
            "INSERT INTO invoices (invoice_type, varsymbol, payment_variable_symbol, client_id, supplier_id, issue_date, due_date,
                                   currency_id, status, prices_include_vat, total_without_vat, total_vat, total_with_vat,
                                   paid_total, created_by)
             VALUES ('proforma', ?, ?, ?, ?, '2026-10-12', '2026-10-12', ?, ?, 1, ?, ?, ?, ?, ?)"
        )->execute([
            'ZF' . random_int(100000, 999999), $paymentVs, $clientId, $this->supplierId, $this->currencyIdFor($this->supplierId),
            $status, $net, round($gross - $net, 2), $gross, $status === 'paid' ? $gross : 0, $this->userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                                        total_without_vat, total_vat, total_with_vat, order_index, item_kind)
             VALUES (?, ?, 1, '', ?, ?, ?, ?, ?, ?, 0, 'standard')"
        )->execute([$id, $description, $gross, $rateId, $rate, $net, round($gross - $net, 2), $gross]);
        return $id;
    }

    private function tx(float $amount, string $vs, string $status = 'unmatched', string $currency = 'CZK'): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol, counterparty_name, match_status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->statementId, self::DATE, $amount, $currency, $vs, 'Plátce zálohy', $status]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function invoice(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function invoiceCount(string $where): int
    {
        return (int) $this->db->pdo()->query("SELECT COUNT(*) FROM invoices WHERE supplier_id = {$this->supplierId} AND {$where}")->fetchColumn();
    }

    private function action(): AdvancesFromPaymentsAction
    {
        return $this->container->get(AdvancesFromPaymentsAction::class);
    }

    /** @param array<string,mixed>|null $body */
    private function request(string $method, ?array $body = null): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/bank-statements/' . $this->statementId . '/advances-from-payments')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        return $body !== null ? $request->withParsedBody($body) : $request;
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertLessThan(400, $response->getStatusCode(), (string) $response->getBody());
        return $data;
    }
}
