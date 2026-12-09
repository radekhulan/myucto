<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Vat;

use MyInvoice\Action\Client\ClientDocumentDicAction;
use MyInvoice\Action\Document\PartnerFromCardAction;
use MyInvoice\Action\PurchaseInvoice\GetPurchaseInvoiceAction;
use MyInvoice\Action\Report\KontrolniHlaseniAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Report\VatCrossCheckService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * DIČ dodavatele na dokladu (snapshot) proti kartě: AI uložila na doklad německé DIČ,
 * karta dodavatele má později opravené české. Kniha DPH a KH berou DIČ z dokladu, takže
 * v B.2 by šlo `dic_dod` s číslicemi cizího DIČ. Kontrola KH to musí zablokovat, převzetí
 * údajů z karty doklad opravit a v podaném období DPH se doklad měnit nesmí.
 * Firmy i DIČ jsou vymyšlené; vše běží v transakci, která se na konci vrací.
 */
#[Group('integration')]
final class CounterpartyDicFlowTest extends TestCase
{
    private const YEAR = 2047;
    private const MONTH = 7;
    private const CARD_DIC = 'CZ68400001';
    private const FOREIGN_DIC = 'DE999999999';

    private Connection $db;
    private VatCrossCheckService $crossCheck;
    private KontrolniHlaseniAction $khAction;
    private PartnerFromCardAction $fromCard;
    private GetPurchaseInvoiceAction $getPurchase;
    private ClientDocumentDicAction $clientDic;
    private PurchaseInvoiceRepository $purchases;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private int $deId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db          = $c->get(Connection::class);
            $this->crossCheck  = $c->get(VatCrossCheckService::class);
            $this->khAction    = $c->get(KontrolniHlaseniAction::class);
            $this->fromCard    = $c->get(PartnerFromCardAction::class);
            $this->getPurchase = $c->get(GetPurchaseInvoiceAction::class);
            $this->clientDic   = $c->get(ClientDocumentDicAction::class);
            $this->purchases   = $c->get(PurchaseInvoiceRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId  = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->deId       = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'DE' LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$this->supplierId, $this->currencyId, $this->vatRateId, $this->userId, $this->deId], true)) {
            $this->markTestSkipped('Chybí základní data (supplier/currency/vat_rate/user/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare("UPDATE supplier SET is_vat_payer = 1, is_identified = 0, vat_period = 'monthly' WHERE id = ?")
            ->execute([$this->supplierId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testForeignSnapshotDicBlocksKhAndTakingCardFixesLedgerAndXml(): void
    {
        $vendor = $this->vendor();
        $id = $this->purchase($vendor, self::FOREIGN_DIC);

        $finding = $this->finding($this->crossCheck->khCheck($this->supplierId, self::YEAR, self::MONTH, 'monthly'), 'counterparty_dic_invalid');
        self::assertNotNull($finding, 'Tuzemské plnění s DIČ jiného státu musí kontrola KH najít.');
        self::assertTrue($finding['blocking']);
        $doc = $finding['documents'][0];
        self::assertSame($id, $doc['invoice_id']);
        self::assertSame('foreign_prefix', $doc['issue']);
        self::assertSame(self::FOREIGN_DIC, $doc['document_dic']);
        self::assertSame(self::CARD_DIC, $doc['card_dic']);
        self::assertTrue($doc['can_take_card']);
        self::assertNull($doc['blocked']);
        self::assertNotNull($this->finding($this->crossCheck->check($this->supplierId, self::YEAR, self::MONTH, 'monthly'), 'counterparty_dic_invalid'),
            'Stejný nález patří i do kontrol přiznání.');

        $blocked = $this->khDownload();
        self::assertSame(409, $blocked['status'], 'Stažení KH s cizím DIČ u tuzemského plnění je blokované.');
        self::assertStringContainsString('DIČ protistrany', (string) ($blocked['body']['error']['message'] ?? ''));
        $acknowledged = $this->khXml(['acknowledge_mismatch' => '1']);
        self::assertStringNotContainsString('dic_dod="999999999"', $acknowledged, 'Číslice cizího DIČ nesmí do KH projít jako české DIČ.');

        $detail = $this->data($this->getPurchase->__invoke($this->request('GET', "/api/purchase-invoices/{$id}"), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame(self::FOREIGN_DIC, $detail['vendor_dic'], 'Detail ukazuje DIČ, které jde do Knihy DPH.');
        self::assertSame(self::CARD_DIC, $detail['vendor_card_dic']);
        self::assertTrue($detail['vendor_dic_check']['identity_differs']);

        $preview = $this->data($this->fromCard->purchasePreview($this->request('GET', '/'), new Psr7Response(), ['id' => (string) $id]));
        self::assertFalse($preview['same']);
        $dicRow = array_values(array_filter($preview['fields'], static fn (array $f): bool => $f['field'] === 'dic'))[0];
        self::assertSame([self::FOREIGN_DIC, self::CARD_DIC, true], [$dicRow['document'], $dicRow['card'], $dicRow['differs']]);

        $applied = $this->call($this->fromCard->purchaseApply($this->request('POST', '/'), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame(200, $applied['status'], json_encode($applied['body']) ?: '');
        self::assertTrue($applied['body']['data']['changed'] ?? $applied['body']['changed'] ?? false);
        self::assertSame(self::CARD_DIC, $this->purchases->find($id, $this->supplierId)['vendor_dic']);
        self::assertSame(1, (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM activity_log WHERE action = 'purchase_invoice.vendor_taken_from_card' AND entity_id = {$id}"
        )->fetchColumn(), 'Převzetí se zapíše do historie dokladu.');

        self::assertNull($this->finding($this->crossCheck->khCheck($this->supplierId, self::YEAR, self::MONTH, 'monthly'), 'counterparty_dic_invalid'));
        $xml = $this->khXml();
        self::assertStringContainsString('dic_dod="68400001"', $xml, 'Po převzetí jde do B.2 české DIČ z karty.');

        $again = $this->call($this->fromCard->purchaseApply($this->request('POST', '/'), new Psr7Response(), ['id' => (string) $id]));
        self::assertFalse($again['body']['data']['changed'] ?? $again['body']['changed'] ?? true, 'Shodný doklad hlásí, že údaje odpovídají kartě.');
    }

    public function testFiledPeriodDisablesTakingCard(): void
    {
        $vendor = $this->vendor();
        $id = $this->purchase($vendor, self::FOREIGN_DIC);
        $this->fileKh();

        $detail = $this->data($this->getPurchase->__invoke($this->request('GET', "/api/purchase-invoices/{$id}"), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame('filed', $detail['vendor_dic_check']['blocked']['reason'] ?? null);

        $finding = $this->finding($this->crossCheck->khCheck($this->supplierId, self::YEAR, self::MONTH, 'monthly'), 'counterparty_dic_invalid');
        self::assertSame('filed', $finding['documents'][0]['blocked']['reason'] ?? null);

        $applied = $this->call($this->fromCard->purchaseApply($this->request('POST', '/'), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame(409, $applied['status']);
        self::assertSame('period_filed', $applied['body']['error']['code'] ?? null);
        self::assertSame(self::FOREIGN_DIC, $this->purchases->find($id, $this->supplierId)['vendor_dic'], 'Doklad v podaném období zůstává beze změny.');
    }

    public function testCardDicChangeOffersOnlyUnfiledDocuments(): void
    {
        $vendor = $this->vendor();
        $old = 'CZ68400002';
        $july = $this->purchase($vendor, $old);
        $june = $this->purchase($vendor, $old, sprintf('%04d-%02d-15', self::YEAR, self::MONTH - 1), 'JUNE-1');
        $this->fileKh(self::MONTH - 1);

        $preview = $this->data($this->clientDic->preview($this->request('GET', '/', ['old_dic' => $old]), new Psr7Response(), ['id' => (string) $vendor]));
        $byId = array_column($preview['documents'], 'blocked_reason', 'invoice_id');
        self::assertArrayHasKey($july, $byId);
        self::assertNull($byId[$july]);
        self::assertStringStartsWith('filed:', (string) $byId[$june]);
        self::assertSame(1, $preview['updatable']);

        $result = $this->data($this->clientDic->apply(
            $this->request('POST', '/')->withParsedBody(['old_dic' => $old]),
            new Psr7Response(),
            ['id' => (string) $vendor],
        ));
        self::assertSame(1, $result['updated']);
        self::assertSame(self::CARD_DIC, $this->purchases->find($july, $this->supplierId)['vendor_dic']);
        self::assertSame($old, $this->purchases->find($june, $this->supplierId)['vendor_dic']);
    }

    public function testDraftSaveRefreshesVendorSnapshotFromCard(): void
    {
        $vendor = $this->vendor();
        $id = $this->purchase($vendor, self::FOREIGN_DIC, status: 'draft');
        $row = $this->purchases->find($id, $this->supplierId);
        $payload = array_intersect_key($row, array_flip([
            'vendor_id', 'vendor_invoice_number', 'document_kind', 'issue_date', 'tax_date', 'due_date', 'currency_id', 'vat_classification_code',
        ])) + ['note_above_items' => 'upraveno'];

        self::assertTrue($this->purchases->updateDraft($id, $payload, $this->supplierId));

        self::assertSame(self::CARD_DIC, $this->purchases->find($id, $this->supplierId)['vendor_dic'], 'Uložení konceptu obnoví údaje dodavatele z karty.');
    }

    private function vendor(): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                 language, currency_default_id, is_customer, is_vendor, is_vat_payer)
             VALUES (?, "Musterfirma GmbH", "Teststraße 1", "Berlin", "10115", ?, ?, "test@example.com", "cs", ?, 0, 1, 1)'
        )->execute([$this->supplierId, $this->deId, self::CARD_DIC, $this->currencyId]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    private function purchase(int $vendorId, string $snapshotDic, ?string $date = null, string $number = 'KHDIC-1', string $status = 'received'): int
    {
        $date ??= sprintf('%04d-%02d-15', self::YEAR, self::MONTH);
        $snapshot = json_encode([
            'id' => $vendorId, 'company_name' => 'Musterfirma GmbH', 'dic' => $snapshotDic,
            'street' => 'Teststraße 1', 'city' => 'Berlin', 'zip' => '10115', 'country_iso2' => 'DE',
        ], JSON_UNESCAPED_UNICODE);
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, reverse_charge, vendor_snapshot, vendor_is_vat_payer,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code, vat_deduction, created_by)
             VALUES (?, ?, ?, "invoice", ?, ?, ?, ?, ?, 0, ?, 1, 20000, 4200, 24200, ?, "40", "full", ?)'
        )->execute([$this->supplierId, $vendorId, $number, $date, $date, $date, $date, $this->currencyId, $snapshot, $status, $this->userId]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, vat_classification_code, order_index)
             VALUES (?, "Služba", 1, "ks", 20000, ?, 21, 20000, 4200, 24200, "40", 0)'
        )->execute([$id, $this->vatRateId]);

        return $id;
    }

    private function fileKh(int $month = self::MONTH): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO tax_submissions
                (supplier_id, form_code, period_year, period_month, period_quarter, form_variant,
                 xml_content, xml_size_bytes, xml_sha256, validation_status, status, submitted_at,
                 summary_json, generated_by)
             VALUES (?, 'dphkh1', ?, ?, NULL, 'B', '<test/>', 7, ?, 'passed', 'submitted', '2047-12-20 09:00:00', '{}', ?)"
        )->execute([$this->supplierId, self::YEAR, $month, hash('sha256', 'khdic-' . $month), $this->userId]);
    }

    /**
     * @param list<array<string,mixed>> $findings
     * @return array<string,mixed>|null
     */
    private function finding(array $findings, string $check): ?array
    {
        foreach ($findings as $f) {
            if (($f['check'] ?? null) === $check) {
                return $f;
            }
        }
        return null;
    }

    /**
     * @param array<string,string> $extraQuery
     * @return array{status:int, body:array<string,mixed>}
     */
    private function khDownload(array $extraQuery = []): array
    {
        return $this->call($this->khAction->download($this->request('GET', '/api/reports/dphkh1', $this->period() + $extraQuery), new Psr7Response()));
    }

    /** @param array<string,string> $extraQuery */
    private function khXml(array $extraQuery = []): string
    {
        $resp = $this->khAction->download($this->request('GET', '/api/reports/dphkh1', $this->period() + $extraQuery), new Psr7Response());
        $resp->getBody()->rewind();
        $body = (string) $resp->getBody();
        self::assertSame(200, $resp->getStatusCode(), $body);

        return $body;
    }

    /** @return array<string,string> */
    private function period(): array
    {
        return ['year' => (string) self::YEAR, 'month' => (string) self::MONTH, 'period' => 'monthly'];
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function call(ResponseInterface $resp): array
    {
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);

        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /** @return array<string,mixed> */
    private function data(ResponseInterface $resp): array
    {
        $result = $this->call($resp);
        self::assertSame(200, $result['status'], json_encode($result['body']) ?: '');

        return (array) ($result['body']['data'] ?? $result['body']);
    }

    /** @param array<string,string> $query */
    private function request(string $method, string $path, array $query = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $path)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withQueryParams($query);
    }
}
