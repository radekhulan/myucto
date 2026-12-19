<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\InvoiceItemDescriptionSuggestAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Našeptávač dříve použitých popisů položek (`GET /api/invoices/item-descriptions`,
 * migrace 2480, issue #446): jen popisy aktuální firmy, jen se zapnutou volbou firmy,
 * bez textových a slevových řádků, nejnovější použití první a každý popis jednou.
 */
#[Group('integration')]
final class InvoiceItemDescriptionSuggestTest extends StockTestCase
{
    public function testReturnsOnlyCurrentCompanyDescriptionsNewestFirst(): void
    {
        $sid = $this->createSupplier();
        $other = $this->createSupplier();
        $this->enable($sid);
        $this->enable($other);

        $first = $this->invoiceDraft($sid, $this->client($sid));
        $this->line($first, 'Servis kotle, roční prohlídka a seřízení');
        $this->line($first, 'Doprava technika');
        $this->line($first, 'Servis – poznámka k zakázce', 'text');
        $this->line($first, 'Sleva 10 % servis', 'discount');
        $second = $this->invoiceDraft($sid, $this->client($sid));
        $this->line($second, 'Servis tepelného čerpadla');
        $this->line($second, 'servis kotle, roční prohlídka a seřízení');
        $foreign = $this->invoiceDraft($other, $this->client($other));
        $this->line($foreign, 'Servis cizí firmy');

        self::assertSame(
            ['servis kotle, roční prohlídka a seřízení', 'Servis tepelného čerpadla'],
            $this->suggest($sid, 'servis'),
            'Nejnovější použití první, stejný popis jen jednou, bez textového a slevového řádku a bez cizí firmy.',
        );
        self::assertSame(['Servis cizí firmy'], $this->suggest($other, 'servis'));
        self::assertSame(['servis kotle, roční prohlídka a seřízení'], $this->suggest($sid, 'servis', 1));
        self::assertSame([], $this->suggest($sid, 's'), 'Jeden znak nic nehledá.');
        self::assertSame([], $this->suggest($sid, '%'), 'Zástupné znaky LIKE se berou doslova.');
    }

    public function testDisabledCompanyGetsEmptyListAndClientRoleIsRejected(): void
    {
        $sid = $this->createSupplier();
        $invoice = $this->invoiceDraft($sid, $this->client($sid));
        $this->line($invoice, 'Servis kotle');

        self::assertSame([], $this->suggest($sid, 'servis'), 'Výchozí vypnutá volba nic nenabízí.');

        $this->enable($sid);
        self::assertSame(['Servis kotle'], $this->suggest($sid, 'servis'));

        $res = $this->call($sid, ['q' => 'servis'], 'client');
        self::assertSame(403, $res->getStatusCode());

        self::assertSame(422, $this->call($sid, ['q' => 'servis', 'limit' => 'x'])->getStatusCode());
        self::assertSame(422, $this->call($sid, ['q' => str_repeat('a', 101)])->getStatusCode());
        self::assertSame(422, $this->call($sid, ['q' => ['a']])->getStatusCode());
    }

    // ── pomocné ─────────────────────────────────────────────────────────────

    private function enable(int $supplierId): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET invoice_item_description_suggest = 1 WHERE id = ?')->execute([$supplierId]);
    }

    private function line(int $invoiceId, string $description, string $kind = 'standard'): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index, item_kind)
             VALUES (?, ?, 1, 100, ?, ?, 100, 21, 121, 0, ?)'
        )->execute([$invoiceId, $description, $this->vatRateId, $this->vatRatePercent, $kind]);
    }

    /** @return list<string> */
    private function suggest(int $supplierId, string $query, ?int $limit = null): array
    {
        $res = $this->call($supplierId, ['q' => $query] + ($limit !== null ? ['limit' => (string) $limit] : []));
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $res->getBody()->rewind();
        $body = (array) json_decode((string) $res->getBody(), true);
        return array_map(static fn (array $row): string => (string) $row['description'], (array) ($body['data'] ?? $body));
    }

    /** @param array<string,mixed> $query */
    private function call(int $supplierId, array $query, string $role = 'admin'): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/invoices/item-descriptions')
            ->withQueryParams($query)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        return $this->container->get(InvoiceItemDescriptionSuggestAction::class)($request, new Response());
    }
}
