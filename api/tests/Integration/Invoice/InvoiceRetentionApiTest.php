<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\SetInvoiceRetentionAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Invoice\InvoiceRetention;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Qr\PaymentQrDueDate;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Support\PaymentMethods;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Pozastávka přes API faktury: uložení, přepočet procenta, validace, brána vystavení,
 * dodatečná splatnost po vystavení, kopie dokladu a PDF s QR platbou jen na část
 * k úhradě nyní. Pozastávka nikdy nemění základ, DPH ani součty dokladu.
 *
 * Bez obalové transakce (akce končí přepočtem revenue cache s vlastní transakcí),
 * úklid v tearDown přes vlastního klienta. Data jsou syntetická.
 */
#[Group('integration')]
final class InvoiceRetentionApiTest extends TestCase
{
    private const ISSUE_DATE = '2096-04-10';
    private const DUE_DATE   = '2096-05-10';

    private ContainerInterface $container;
    private Connection $db;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->vatRateId  = (int) ($pdo->query(
            "SELECT id FROM vat_rates WHERE UPPER(COALESCE(country, 'CZ')) = 'CZ' AND rate_percent > 0 AND is_reverse_charge = 0 AND (valid_to IS NULL OR valid_to >= '2096-04-10') ORDER BY rate_percent DESC, id LIMIT 1"
        )->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0 || $this->vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier / users / vat_rates).');
        }
        $stmt = $pdo->prepare(
            "SELECT id FROM currencies WHERE supplier_id = ? AND is_active = 1 AND code = 'CZK' ORDER BY is_default DESC, id LIMIT 1"
        );
        $stmt->execute([$this->supplierId]);
        $this->currencyId = (int) $stmt->fetchColumn();
        if ($this->currencyId === 0) {
            $this->markTestSkipped('Dodavatel nemá aktivní CZK.');
        }
        $countryId = (int) ($pdo->query("SELECT id FROM countries WHERE UPPER(iso2) = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "TEST pozastávka (PHPUnit)", "Testovaci 1", "Praha", "11000", ?,
                     "retention@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $countryId, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db) || $this->clientId === 0) {
            return;
        }
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE client_id = ?)')
            ->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM invoices WHERE client_id = ?')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM client_revenue_cache WHERE client_id = ?')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$this->clientId]);
        $this->db->close();
    }

    /** Procentní pozastávka se počítá z Celkem a nemění součty ani základ či DPH. */
    public function testPercentRetentionIsComputedFromTotalAndLeavesTotalsUntouched(): void
    {
        $plain = $this->createInvoice($this->payload());
        $id = $this->createInvoice($this->payload(['retention_mode' => 'percent', 'retention_percent' => 10, 'retention_note' => 'Dle smlouvy o dílo']));

        $plainRow = $this->row($plain);
        $row = $this->row($id);
        foreach (['total_without_vat', 'total_vat', 'total_with_vat', 'amount_to_pay'] as $col) {
            self::assertEqualsWithDelta((float) $plainRow[$col], (float) $row[$col], 0.005, "Pozastávka nesmí měnit {$col}.");
        }
        self::assertSame('percent', $row['retention_mode']);
        self::assertEqualsWithDelta(round((float) $row['total_with_vat'] * 0.1, 2), (float) $row['retention_amount'], 0.001);
        self::assertSame('Dle smlouvy o dílo', $row['retention_note']);

        $state = $this->container->get(InvoiceRepository::class)->find($id)['retention_state'];
        self::assertEqualsWithDelta((float) $row['amount_to_pay'] - (float) $row['retention_amount'], $state['amount_now'], 0.005);
        self::assertNull($this->container->get(InvoiceRepository::class)->find($plain)['retention_state']);
    }

    /** Změna položek přepočte procento; pevná částka zůstane; PUT bez klíčů pozastávku zachová. */
    public function testUpdateRecomputesPercentKeepsFixedAmountAndPreservesOmittedKeys(): void
    {
        $id = $this->createInvoice($this->payload(['retention_mode' => 'percent', 'retention_percent' => 5]));
        $res = $this->put($id, $this->payload([], [2000.0]));
        self::assertSame(200, $res['status'], $this->dump($res));
        $row = $this->row($id);
        self::assertEqualsWithDelta(round((float) $row['total_with_vat'] * 0.05, 2), (float) $row['retention_amount'], 0.001);

        $res = $this->put($id, $this->payload(['retention_mode' => 'amount', 'retention_amount' => 300]));
        self::assertSame(200, $res['status'], $this->dump($res));
        $res = $this->put($id, $this->payload([], [4000.0]));
        self::assertSame(200, $res['status'], $this->dump($res));
        $row = $this->row($id);
        self::assertSame('amount', $row['retention_mode'], 'PUT bez klíčů pozastávky ji musí zachovat.');
        self::assertEqualsWithDelta(300.0, (float) $row['retention_amount'], 0.001);

        $res = $this->put($id, $this->payload(['retention_mode' => null]));
        self::assertSame(200, $res['status'], $this->dump($res));
        $row = $this->row($id);
        self::assertNull($row['retention_mode']);
        self::assertEqualsWithDelta(0.0, (float) $row['retention_amount'], 0.001);
        self::assertNull($row['retention_due_date']);
    }

    public function testValidationRejectsInvalidRetention(): void
    {
        $cases = [
            'částka = k úhradě' => [['retention_mode' => 'amount', 'retention_amount' => 99999], 'retention_amount'],
            'nulové procento'   => [['retention_mode' => 'percent', 'retention_percent' => 0], 'retention_percent'],
            'sto procent'       => [['retention_mode' => 'percent', 'retention_percent' => 100], 'retention_percent'],
            'záporná částka'    => [['retention_mode' => 'amount', 'retention_amount' => -5], 'retention_amount'],
            'splatnost dřív'    => [['retention_mode' => 'amount', 'retention_amount' => 100, 'retention_due_date' => '2096-05-09'], 'retention_due_date'],
            'zálohová faktura'  => [['invoice_type' => 'proforma', 'tax_date' => null, 'retention_mode' => 'amount', 'retention_amount' => 100], 'retention_mode'],
            'neznámý režim'     => [['retention_mode' => 'half'], 'retention_mode'],
        ];
        $before = $this->invoiceCount();
        foreach ($cases as $label => [$override, $field]) {
            $res = $this->post($this->payload($override));
            self::assertSame(400, $res['status'], $label . ': ' . $this->dump($res));
            self::assertSame('validation_failed', $res['body']['error']['code'] ?? null, $label);
            self::assertArrayHasKey($field, $res['body']['error']['fields'] ?? [], $label . ': ' . $this->dump($res));
        }
        self::assertSame($before, $this->invoiceCount(), 'Odmítnutý požadavek nesmí nechat koncept.');

        $id = $this->createInvoice($this->payload());
        $res = $this->put($id, $this->payload(['retention_mode' => 'amount', 'retention_amount' => 99999]));
        self::assertSame(400, $res['status'], $this->dump($res));
        self::assertNull($this->row($id)['retention_mode'], 'Odmítnutý PUT nesmí pozastávku uložit.');
    }

    /** Vystavení hlídá pozastávku i u dokladu, který se k ní dostal mimo editor. */
    public function testIssueRejectsRetentionNotBelowAmountToPay(): void
    {
        $id = $this->createInvoice($this->payload(['retention_mode' => 'amount', 'retention_amount' => 100]));
        $this->db->pdo()->prepare('UPDATE invoices SET retention_amount = amount_to_pay WHERE id = ?')->execute([$id]);
        $issue = $this->container->get(IssueInvoiceAction::class);
        $res = self::decode($issue($this->request('POST', []), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame(422, $res['status'], $this->dump($res));
        self::assertSame('retention_invalid', $res['body']['error']['code'] ?? null);
        self::assertSame('draft', $this->row($id)['status']);
    }

    /** Po vystavení jde doplnit splatnost pozastávky (dokončení díla), výše zůstává. */
    public function testRetentionDueDateCanBeSetAfterIssue(): void
    {
        $action = $this->container->get(SetInvoiceRetentionAction::class);
        $id = $this->createInvoice($this->payload(['retention_mode' => 'amount', 'retention_amount' => 150]));
        $call = fn (int $invoiceId, array $body): array => self::decode(
            $action($this->request('PUT', $body), new Psr7Response(), ['id' => (string) $invoiceId])
        );

        self::assertSame('not_editable', $call($id, ['retention_due_date' => '2096-12-31'])['body']['error']['code'] ?? null);

        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['RET' . $id, $id]);
        $res = $call($id, ['retention_due_date' => '2096-04-30']);
        self::assertSame(400, $res['status'], 'Splatnost pozastávky před splatností faktury: ' . $this->dump($res));

        $res = $call($id, ['retention_due_date' => '2096-12-31', 'retention_note' => 'Předání díla']);
        self::assertSame(200, $res['status'], $this->dump($res));
        $row = $this->row($id);
        self::assertSame('2096-12-31', $row['retention_due_date']);
        self::assertSame('Předání díla', $row['retention_note']);
        self::assertEqualsWithDelta(150.0, (float) $row['retention_amount'], 0.001);

        $res = $call($id, ['retention_due_date' => null]);
        self::assertSame(200, $res['status'], $this->dump($res));
        self::assertNull($this->row($id)['retention_due_date']);
        self::assertSame('Předání díla', $this->row($id)['retention_note'], 'Vynechaný klíč zůstává.');

        $plain = $this->createInvoice($this->payload());
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ?")->execute([$plain]);
        self::assertSame('no_retention', $call($plain, ['retention_due_date' => '2096-12-31'])['body']['error']['code'] ?? null);
    }

    /** Kopie faktury pozastávku převezme a procento přepočte; starou splatnost jen když sedí. */
    public function testCloneCarriesRetentionTerms(): void
    {
        $id = $this->createInvoice($this->payload([
            'retention_mode' => 'percent', 'retention_percent' => 5,
            'retention_due_date' => '2096-06-30', 'retention_note' => 'Záruka',
        ]));
        $bulk = $this->container->get(BulkReissueAction::class);

        $copy = $this->row($bulk->cloneOne($id, '2096-04-20', false, $this->userId));
        self::assertSame('draft', $copy['status']);
        self::assertSame('percent', $copy['retention_mode']);
        self::assertEqualsWithDelta(round((float) $copy['total_with_vat'] * 0.05, 2), (float) $copy['retention_amount'], 0.001);
        self::assertSame('Záruka', $copy['retention_note']);
        self::assertSame('2096-06-30', $copy['retention_due_date']);

        $late = $this->row($bulk->cloneOne($id, '2096-08-01', false, $this->userId));
        self::assertSame('percent', $late['retention_mode']);
        self::assertNull($late['retention_due_date'], 'Splatnost pozastávky před splatností kopie se nepřebírá.');
    }

    /**
     * PDF: Celkem beze změny, řádek pozastávky se splatností, „K úhradě nyní" a QR platba
     * jen na tuto část. Po úhradě části nyní QR před splatností pozastávky nevznikne.
     */
    public function testPdfShowsRetentionAndQrCoversOnlyAmountDueNow(): void
    {
        $id = $this->createInvoice($this->payload([
            'retention_mode' => 'percent', 'retention_percent' => 10, 'retention_due_date' => '2097-05-10',
        ]));
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['20969' . str_pad((string) ($id % 100000), 5, '0', STR_PAD_LEFT), $id]);
        $repo = $this->container->get(InvoiceRepository::class);
        $renderer = $this->container->get(InvoicePdfRenderer::class);
        $invoice = $repo->find($id);
        $html = $renderer->renderHtml($invoice, includeCss: false);
        $text = html_entity_decode(strip_tags($html));

        self::assertStringContainsString('Pozastávka 10', $text);
        self::assertStringContainsString('splatná 10. 5. 2097', preg_replace('/\s+/u', ' ', $text));
        self::assertStringContainsString('K úhradě nyní', $text);

        $now = InvoiceRetention::payableNow($invoice);
        self::assertEqualsWithDelta((float) $invoice['amount_to_pay'] - (float) $invoice['retention_amount'], $now, 0.005);
        $bank = $renderer->resolveBank($invoice);
        if ($bank === null) {
            self::markTestIncomplete('Dodavatel nemá bankovní účet, QR se nevykreslí.');
        }
        $qrs = $this->qrUris($html);
        self::assertCount(1, $qrs, 'Faktura s pozastávkou má jeden QR kód.');
        self::assertSame($this->expectedQr($renderer, $invoice, $now), $qrs[0], 'QR musí znít na část k úhradě nyní.');
        self::assertNotSame($this->expectedQr($renderer, $invoice, (float) $invoice['amount_to_pay']), $qrs[0]);

        $this->db->pdo()->prepare('UPDATE invoices SET paid_total = amount_to_pay - retention_amount WHERE id = ?')->execute([$id]);
        $paidNow = $repo->find($id);
        self::assertEqualsWithDelta(0.0, InvoiceRetention::payableNow($paidNow), 0.005);
        self::assertSame([], $this->qrUris($renderer->renderHtml($paidNow, includeCss: false)),
            'Pozastávka před splatností se QR platbou nevyzývá.');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function qrUris(string $html): array
    {
        preg_match_all('/<img src="(data:image\/png;base64,[^"]+)" alt="QR"/', $html, $m);
        return $m[1];
    }

    private function expectedQr(InvoicePdfRenderer $renderer, array $invoice, float $amount): ?string
    {
        $supplier = $renderer->resolveSupplier($invoice);
        $vs = VariableSymbolNormalizer::forInvoicePayment($invoice);
        $settings = $this->container->get(\MyInvoice\Repository\SupplierPaymentQrSettingsRepository::class)->find($this->supplierId);
        return $this->container->get(QrPaymentGenerator::class)->generate(
            'CZK',
            $amount,
            $vs,
            (array) $renderer->resolveBank($invoice),
            (string) ($supplier['display_name'] ?? $supplier['company_name'] ?? 'MyÚčto.cz'),
            PaymentQrDueDate::parse(InvoiceRetention::payableDueDate($invoice)),
            message: QrPaymentGenerator::invoiceMessage($vs, $invoice['language'] ?? null),
            includeDueDate: (bool) ($settings[\MyInvoice\Repository\SupplierPaymentQrSettingsRepository::INVOICE_FIELD] ?? false),
        );
    }

    /**
     * @param array<string,mixed> $override
     * @param list<float>|null $prices
     * @return array<string,mixed>
     */
    private function payload(array $override = [], ?array $prices = null): array
    {
        $items = [];
        foreach ($prices ?? [10000.0, 2500.0] as $i => $price) {
            $items[] = [
                'description'            => 'Stavební práce ' . ($i + 1) . ' (PHPUnit)',
                'quantity'               => 1,
                'unit'                   => 'ks',
                'unit_price_without_vat' => $price,
                'vat_rate_id'            => $this->vatRateId,
            ];
        }
        return array_merge([
            'invoice_type'       => 'invoice',
            'client_id'          => $this->clientId,
            'issue_date'         => self::ISSUE_DATE,
            'tax_date'           => self::ISSUE_DATE,
            'due_date'           => self::DUE_DATE,
            'currency_id'        => $this->currencyId,
            'reverse_charge'     => false,
            'prices_include_vat' => false,
            'payment_method'     => PaymentMethods::DEFAULT,
            'language'           => 'cs',
            'items'              => $items,
        ], $override);
    }

    private function createInvoice(array $body): int
    {
        $res = $this->post($body);
        self::assertSame(201, $res['status'], $this->dump($res));
        return (int) $res['body']['id'];
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function post(array $body): array
    {
        return self::decode(($this->container->get(CreateInvoiceAction::class))($this->request('POST', $body), new Psr7Response()));
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function put(int $id, array $body): array
    {
        return self::decode(($this->container->get(UpdateInvoiceAction::class))(
            $this->request('PUT', $body), new Psr7Response(), ['id' => (string) $id]
        ));
    }

    private function request(string $method, array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, '/api/invoices')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody($body);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private static function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function invoiceCount(): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM invoices WHERE client_id = ?');
        $stmt->execute([$this->clientId]);
        return (int) $stmt->fetchColumn();
    }

    private function dump(array $res): string
    {
        return json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '';
    }
}
