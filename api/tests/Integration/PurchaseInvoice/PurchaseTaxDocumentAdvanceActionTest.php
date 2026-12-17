<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Action\PurchaseInvoice\TaxDocumentAdvanceAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher as M;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Tests\Integration\TaxEvidence\CashJournalTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Vazba samostatného přijatého DDKP na zálohu z detailu DDKP
 * (GET/POST/DELETE /api/purchase-invoices/{id}/tax-document-advance, {@see TaxDocumentAdvanceAction}).
 * Uhrazený (převzatý) DDKP jde navázat bez úpravy dokladu, DPH ani zápis se nemění.
 */
#[Group('integration')]
final class PurchaseTaxDocumentAdvanceActionTest extends CashJournalTestCase
{
    private int $statementId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statementId = $this->statement($this->supplierId, $this->accountA);
    }

    public function testSuggestsAdvanceLinksPaidTaxDocumentWithoutChangingVatAndUnlinks(): void
    {
        $other = $this->advance(1210.0, '2099-03-01');
        $advance = $this->advance(1210.0, '2099-04-08', [['2099-04-23', 1210.0]]);
        $td = $this->taxDocument(1210.0, '2099-04-23');
        $vatBefore = $this->vatRows();
        self::assertNotSame([], $vatBefore, 'DDKP je v evidenci DPH.');

        $candidates = $this->call('candidates', $td)['candidates'];
        self::assertSame([$advance, $other], array_column($candidates, 'id'));
        self::assertTrue($candidates[0]['suggested']);
        self::assertSame(M::KEY_PAYMENT, $candidates[0]['key']);
        self::assertFalse($candidates[1]['suggested']);

        $linked = $this->call('link', $td, ['advance_id' => $advance]);
        self::assertSame($advance, $linked['parent_purchase_invoice_id']);
        self::assertSame($advance, $linked['linked_parent']['id'] ?? null);
        self::assertSame('paid', $linked['status']);
        self::assertSame($vatBefore, $this->vatRows(), 'Vazba nemění evidenci DPH DDKP.');
        self::assertSame(1, $this->audit('purchase_invoice.tax_document_advance_linked', $td));
        $fits = array_column($this->call('candidates', $this->taxDocument(1.0, '2099-04-24'))['candidates'], 'fits', 'id');
        self::assertSame([$other => true, $advance => false], $fits, 'Do zálohy pokryté DDKP se další kladný DDKP nevejde.');

        $this->call('link', $td, ['advance_id' => $other], 409);

        $unlinked = $this->call('unlink', $td);
        self::assertNull($unlinked['parent_purchase_invoice_id']);
        self::assertSame(1, $this->audit('purchase_invoice.tax_document_advance_unlinked', $td));
        $this->call('unlink', $td, status: 409);
    }

    public function testRejectsIneligibleAdvancesAndKeepsSettledAdvanceLinked(): void
    {
        $advance = $this->advance(1210.0, '2099-04-08');
        $td = $this->taxDocument(1210.0, '2099-04-23');
        $otherVendor = $this->advance(1210.0, '2099-04-08', vendor: $this->client($this->supplierId, 'Dodavatel B s.r.o.'));
        $cancelled = $this->advance(1210.0, '2099-04-08', status: 'cancelled');
        $small = $this->advance(1000.0, '2099-04-08');

        $this->call('link', $td, ['advance_id' => $otherVendor], 422);
        $this->call('link', $td, ['advance_id' => $cancelled], 409);
        $this->call('link', $td, ['advance_id' => $small], 422);
        $this->call('link', $td, ['advance_id' => $td], 422);
        $this->call('link', $td, [], 400);
        $this->call('link', $this->taxDocument(1210.0, '2099-04-23', status: 'draft'), ['advance_id' => $advance], 409);
        $this->call('candidates', $advance, status: 404);

        $negative = $this->taxDocument(-100.0, '2099-05-01');
        $this->call('link', $negative, ['advance_id' => $advance], 422);
        $this->call('link', $td, ['advance_id' => $advance]);
        $this->call('link', $negative, ['advance_id' => $advance]);

        $final = $this->purchaseInvoice($this->supplierId, ['without' => 2000.0, 'with' => 2420.0, 'issue_date' => '2099-05-10']);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ? WHERE id = ?')->execute([$advance, $final]);
        $this->call('unlink', $td, status: 409);

        $standalone = $this->taxDocument(605.0, '2099-06-01');
        $settlesFinal = $this->purchaseInvoice($this->supplierId, ['without' => 1000.0, 'with' => 1210.0, 'issue_date' => '2099-06-10']);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ? WHERE id = ?')->execute([$standalone, $settlesFinal]);
        $this->call('link', $standalone, ['advance_id' => $this->advance(605.0, '2099-05-20')], 409);
    }

    /** @param list<array{string,float}> $payments */
    private function advance(float $total, string $issue, array $payments = [], ?int $vendor = null, string $status = 'paid'): int
    {
        $id = $this->purchaseInvoice($this->supplierId, ['document_kind' => 'advance', 'without' => $total, 'issue_date' => $issue, 'status' => $status]);
        if ($vendor !== null) {
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET vendor_id = ? WHERE id = ?')->execute([$vendor, $id]);
        }
        foreach ($payments as [$date, $amount]) {
            $this->paymentMatch($this->supplierId, $this->bankTx($this->statementId, -$amount, ['posted_at' => $date]), $id, $amount);
        }
        return $id;
    }

    private function taxDocument(float $total, string $date, string $status = 'paid'): int
    {
        $base = round($total / 1.21, 2);
        $vat = round($total - $base, 2);
        $id = $this->purchaseInvoice($this->supplierId, ['document_kind' => 'tax_document', 'without' => $base, 'with' => $total, 'issue_date' => $date, 'status' => $status]);
        $rate = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, ?, 1, ?, ?, 21, ?, ?, ?, 0)'
        )->execute([$id, 'Daňový doklad k uhrazené záloze', $base, $rate, $base, $vat, $total]);
        return $id;
    }

    /** @return list<array<string,mixed>> řádky evidence DPH bez odkazu na rodiče */
    private function vatRows(): array
    {
        return array_map(static function (array $r): array {
            unset($r['parent_purchase_invoice_id'], $r['parent_vendor_invoice_number']);
            return $r;
        }, $this->container->get(VatLedgerService::class)->rows($this->supplierId, '2099-01-01', '2099-12-31'));
    }

    private function audit(string $action, int $id): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM activity_log WHERE supplier_id = ? AND action = ? AND entity_id = ?');
        $stmt->execute([$this->supplierId, $action, $id]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function call(string $action, int $id, array $body = [], int $status = 200): array
    {
        $method = ['candidates' => 'GET', 'link' => 'POST', 'unlink' => 'DELETE'][$action];
        $request = (new ServerRequestFactory())->createServerRequest($method, "/api/purchase-invoices/{$id}/tax-document-advance")
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withParsedBody($body);
        $response = $this->container->get(TaxDocumentAdvanceAction::class)->$action($request, new Response(), ['id' => $id]);
        return $this->data($response, $status);
    }

    /** @return array<string,mixed> */
    private function data(ResponseInterface $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
