<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tag;

use MyInvoice\Action\Client\ListClientsAction;
use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Project\ListProjectsAction;
use MyInvoice\Action\SalesQuote\QuoteAction;
use MyInvoice\Action\Tag\EntityTagSettingsAction;
use MyInvoice\Action\Tag\SetEntityTagsAction;
use MyInvoice\Action\Tag\SuggestEntityTagsAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\EntityTagRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\ProjectRepository;
use MyInvoice\Repository\RecurringTemplateRepository;
use MyInvoice\Repository\TagTarget;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\Bulk\BulkTransaction;
use MyInvoice\Service\SalesQuote\QuoteWorkflow;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Firemní štítky s barvou a kategoriemi: číselník v Nastavení, přiřazení u klientů,
 * zakázek a nabídek, filtr a hledání v seznamech a kopie štítků při klonování faktury.
 */
#[Group('integration')]
final class EntityTagTest extends StockTestCase
{
    private EntityTagRepository $tags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tags = $this->container->get(EntityTagRepository::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->supplierIds as $sid) {
                $pdo = $this->db->pdo();
                $pdo->prepare('DELETE FROM sales_quotes WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE FROM recurring_invoice_templates WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE p FROM projects p JOIN clients c ON c.id = p.client_id WHERE c.supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    public function testAssigningByNameExtendsCategoryAndSuggestFollowsCategories(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $settings = $this->container->get(EntityTagSettingsAction::class);
        $created = $this->json($settings->create($this->request($sid, [
            'name' => 'VIP', 'color' => '#DC2626', 'categories' => ['invoices'],
        ]), new Response()), 201);
        self::assertSame('#dc2626', $created['color']);
        self::assertSame(['invoices'], $created['categories']);

        $suggest = $this->container->get(SuggestEntityTagsAction::class);
        $forClients = $this->json($suggest($this->request($sid)->withQueryParams(['q' => 'V']), new Response(), ['tag_category' => 'clients']));
        self::assertSame([], $forClients, 'Štítek bez kategorie Klienti se u klientů nenabízí.');

        $client = $this->client($sid);
        $this->assign(TagTarget::Client, $sid, $client, ['vip', 'Nový']);
        $tag = $this->tags->find($sid, $created['id']);
        self::assertSame(['invoices', 'clients'], $tag['categories'], 'Přiřazení podle názvu rozšíří kategorie štítku.');
        self::assertSame('VIP', $tag['name'], 'Kolace sjednotí velikost písmen a zachová původní název.');

        $forClients = $this->json($suggest($this->request($sid)->withQueryParams(['q' => '']), new Response(), ['tag_category' => 'clients']));
        self::assertSame(['Nový', 'VIP'], array_column($forClients, 'name'));
        $forProjects = $this->json($suggest($this->request($sid)->withQueryParams(['q' => '']), new Response(), ['tag_category' => 'projects']));
        self::assertSame([], $forProjects);
    }

    public function testSettingsValidateRejectDuplicatesAndRemovedCategoryDropsAssignments(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $settings = $this->container->get(EntityTagSettingsAction::class);

        $invalid = $settings->create($this->request($sid, ['name' => ' ', 'color' => 'red', 'categories' => ['unknown']]), new Response());
        self::assertSame(422, $invalid->getStatusCode());
        self::assertEqualsCanonicalizing(['name', 'color', 'categories'], array_keys($this->body($invalid)['error']['fields']));

        $tag = $this->json($settings->create($this->request($sid, ['name' => 'Servis', 'categories' => ['clients', 'invoices']]), new Response()), 201);
        self::assertSame(EntityTagRepository::DEFAULT_COLOR, $tag['color']);
        $duplicate = $settings->create($this->request($sid, ['name' => 'SERVIS', 'categories' => ['clients']]), new Response());
        self::assertSame(409, $duplicate->getStatusCode());
        self::assertSame('duplicate_tag', $this->body($duplicate)['error']['code']);

        $client = $this->client($sid);
        $invoice = $this->invoiceDraft($sid, $client);
        $this->assign(TagTarget::Client, $sid, $client, ['Servis']);
        $this->assign(TagTarget::Invoice, $sid, $invoice, ['Servis']);
        $detail = $this->json($settings->get($this->request($sid), new Response(), ['id' => (string) $tag['id']]));
        self::assertSame(1, $detail['usage']['clients']);
        self::assertSame(1, $detail['usage']['invoices']);

        $updated = $this->json($settings->update($this->request($sid, ['categories' => ['invoices']]), new Response(), ['id' => (string) $tag['id']]));
        self::assertSame(['invoices'], $updated['categories']);
        self::assertSame([], $this->tags->forEntities(TagTarget::Client, $sid, [$client])[$client] ?? []);
        self::assertSame(['Servis'], array_column($this->tags->forEntities(TagTarget::Invoice, $sid, [$invoice])[$invoice] ?? [], 'name'));

        $foreign = $this->createSupplier(stockEnabled: false);
        self::assertSame(404, $settings->get($this->request($foreign), new Response(), ['id' => (string) $tag['id']])->getStatusCode());
        self::assertSame(404, $settings->delete($this->request($foreign), new Response(), ['id' => (string) $tag['id']])->getStatusCode());
        self::assertSame(403, $settings->list($this->clientRequest($sid), new Response())->getStatusCode());

        self::assertSame(200, $settings->delete($this->request($sid), new Response(), ['id' => (string) $tag['id']])->getStatusCode());
        self::assertSame([], $this->tags->forEntities(TagTarget::Invoice, $sid, [$invoice])[$invoice] ?? []);
    }

    public function testClientListFiltersSearchesAndIncludesTags(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $tagged = $this->client($sid, 'Alfa s.r.o.');
        $plain = $this->client($sid, 'Beta s.r.o.');
        $this->assign(TagTarget::Client, $sid, $tagged, ['Stálý zákazník']);
        $tagId = $this->tags->forEntities(TagTarget::Client, $sid, [$tagged])[$tagged][0]['id'];
        $list = $this->container->get(ListClientsAction::class);

        $filtered = $this->json($list($this->request($sid)->withQueryParams(['tag_ids' => (string) $tagId, 'include_tags' => '1']), new Response()));
        self::assertSame([$tagged], array_column($filtered['data'], 'id'));
        self::assertSame('Stálý zákazník', $filtered['data'][0]['tags'][0]['name']);

        $untagged = $this->json($list($this->request($sid)->withQueryParams(['tag_ids' => 'none']), new Response()));
        self::assertSame([$plain], array_column($untagged['data'], 'id'));
        self::assertArrayNotHasKey('tags', $untagged['data'][0], 'Bez include_tags zůstává odpověď beze změny.');

        $searched = $this->json($list($this->request($sid)->withQueryParams(['q' => 'zákazník']), new Response()));
        self::assertSame([$tagged], array_column($searched['data'], 'id'));

        self::assertSame(422, $list($this->request($sid)->withQueryParams(['tag_ids' => 'x']), new Response())->getStatusCode());
    }

    public function testProjectTagsAreScopedThroughClientAndFilterable(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $client = $this->client($sid);
        $projects = $this->container->get(ProjectRepository::class);
        $project = $projects->create([
            'client_id' => $client, 'name' => 'Web', 'currency_id' => $this->currencyIdFor($sid), 'tags' => ['Interní'],
        ]);
        $other = $projects->create(['client_id' => $client, 'name' => 'Aplikace', 'currency_id' => $this->currencyIdFor($sid)]);
        self::assertSame(['Interní'], array_column($this->tags->forEntities(TagTarget::Project, $sid, [$project])[$project] ?? [], 'name'));

        $set = $this->container->get(SetEntityTagsAction::class);
        $args = ['id' => (string) $other, 'tag_category' => 'projects'];
        $result = $this->json($set($this->request($sid, ['tags' => ['Externí']]), new Response(), $args));
        self::assertSame(['Externí'], array_column($result['tags'], 'name'));

        $foreign = $this->createSupplier(stockEnabled: false);
        self::assertSame(404, $set($this->request($foreign, ['tags' => ['Cizí']]), new Response(), $args)->getStatusCode());
        self::assertSame(403, $set($this->clientRequest($sid, ['tags' => []]), new Response(), $args)->getStatusCode());
        self::assertSame(400, $set($this->request($sid, []), new Response(), $args)->getStatusCode());

        $list = $this->container->get(ListProjectsAction::class);
        $tagId = $this->tags->forEntities(TagTarget::Project, $sid, [$project])[$project][0]['id'];
        $filtered = $this->json($list($this->request($sid)->withQueryParams(['filter' => ['tag_ids' => (string) $tagId]]), new Response(), []));
        self::assertSame([$project], array_column($filtered['data'], 'id'));
        self::assertSame('Interní', $filtered['data'][0]['tags'][0]['name']);
        $searched = $this->json($list($this->request($sid)->withQueryParams(['q' => 'Extern']), new Response(), []));
        self::assertSame([$other], array_column($searched['data'], 'id'));
    }

    public function testQuoteTagsAreSavedFilteredAndEditableAfterDraft(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $workflow = $this->container->get(QuoteWorkflow::class);
        $tagged = $workflow->create($sid, $this->userId, $this->quoteBody($sid) + ['tags' => ['Poptávka']]);
        $plain = $workflow->create($sid, $this->userId, $this->quoteBody($sid));

        $action = $this->container->get(QuoteAction::class);
        $tagId = $this->tags->forEntities(TagTarget::SalesQuote, $sid, [$tagged])[$tagged][0]['id'];
        $list = $this->json($action->list($this->quoteRequest($sid)->withQueryParams(['tag_ids' => (string) $tagId]), new Response()));
        self::assertSame([$tagged], array_column($list['items'], 'id'));
        self::assertSame('Poptávka', $list['items'][0]['tags'][0]['name']);
        $search = $this->json($action->list($this->quoteRequest($sid)->withQueryParams(['search' => 'poptáv']), new Response()));
        self::assertSame([$tagged], array_column($search['items'], 'id'));

        $this->db->pdo()->prepare("UPDATE sales_quotes SET status = 'sent' WHERE id = ?")->execute([$plain]);
        $set = $this->container->get(SetEntityTagsAction::class);
        $set($this->request($sid, ['tags' => ['Odesláno']]), new Response(), ['id' => (string) $plain, 'tag_category' => 'sales_quotes']);
        self::assertSame(['Odesláno'], array_column($this->tags->forEntities(TagTarget::SalesQuote, $sid, [$plain])[$plain] ?? [], 'name'));
    }

    public function testClonedInvoiceCopiesTags(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $source = $this->invoiceDraft($sid, $this->client($sid));
        $this->assign(TagTarget::Invoice, $sid, $source, ['Opakovaná', 'Projekt A']);

        $clone = $this->container->get(BulkReissueAction::class)->cloneOne($source, '2099-07-10', false, $this->userId);
        self::assertNotSame($source, $clone);
        self::assertSame(
            ['Opakovaná', 'Projekt A'],
            array_column($this->tags->forEntities(TagTarget::Invoice, $sid, [$clone])[$clone] ?? [], 'name'),
        );
    }

    public function testInvoiceAndRecurringSearchFindTagNameOnlyForInternalSearch(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $client = $this->client($sid, 'Gama s.r.o.');
        $tagged = $this->invoiceDraft($sid, $client);
        $this->invoiceDraft($sid, $client);
        $this->assign(TagTarget::Invoice, $sid, $tagged, ['Údržba serveru']);
        $invoices = $this->container->get(InvoiceRepository::class);
        $search = ['supplier_id' => $sid, 'q' => 'serveru'];
        self::assertSame([$tagged], $invoices->listIds($search + ['search_tags' => true], 50)['ids']);
        self::assertSame([], $invoices->listIds($search, 50)['ids'], 'Bez search_tags (klientská role) se v názvu štítku nehledá.');

        $templates = $this->container->get(RecurringTemplateRepository::class);
        $base = [
            'supplier_id' => $sid, 'client_id' => $client, 'project_id' => null, 'frequency' => 'monthly',
            'day_of_month' => null, 'end_of_month' => false, 'anchor_date' => '2099-06-01', 'next_run_date' => '2099-06-01',
            'end_date' => null, 'invoice_type' => 'invoice', 'currency_id' => $this->currencyIdFor($sid), 'language' => 'cs',
            'payment_method' => 'bank_transfer', 'reverse_charge' => false, 'payment_due_days' => 14,
            'note_above_items' => null, 'note_below_items' => null, 'increment_month_in_descriptions' => false,
            'auto_issue' => false, 'auto_send_email' => false, 'status' => 'paused',
        ];
        $taggedTpl = $templates->create($base + ['name' => 'Měsíční paušál'], $this->userId);
        $templates->create($base + ['name' => 'Jiná šablona'], $this->userId);
        $this->assign(TagTarget::RecurringTemplate, $sid, $taggedTpl, ['Údržba serveru']);
        $tagId = $this->tags->forEntities(TagTarget::RecurringTemplate, $sid, [$taggedTpl])[$taggedTpl][0]['id'];
        $ids = static fn (array $result): array => array_map(intval(...), array_column($result['data'], 'id'));

        self::assertSame([$taggedTpl], $ids($templates->list($search + ['search_tags' => true])));
        self::assertSame([], $ids($templates->list($search)));
        // Hledání se skládá s dalšími filtry; parametry dotazu musí sedět i v kombinaci.
        self::assertSame([$taggedTpl], $ids($templates->list($search + [
            'search_tags' => true, 'client_id' => $client, 'tag_ids' => (string) $tagId,
        ])));
    }

    /** @param list<string> $names */
    private function assign(TagTarget $target, int $sid, int $id, array $names): void
    {
        $pdo = $this->db->pdo();
        BulkTransaction::run($pdo, fn () => $this->tags->replace($target, $sid, $id, $names));
    }

    private function quoteBody(int $sid): array
    {
        $row = [
            'kind' => 'work', 'description' => 'Konzultace', 'quantity' => 1, 'unit' => 'h',
            'unit_price' => 1000, 'vat_rate_id' => $this->vatRateId, 'vat_rate' => (float) $this->vatRatePercent,
        ];
        return [
            'title' => 'Syntetická nabídka', 'client_id' => $this->client($sid),
            'currency_id' => $this->currencyIdFor($sid), 'language' => 'cs', 'valid_until' => date('Y-m-d', strtotime('+5 days')),
            'sections' => [['title' => 'Základ', 'kind' => 'required', 'items' => [$row]]],
        ];
    }

    private function request(int $sid, array $body = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/test')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $sid)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);
    }

    private function quoteRequest(int $sid): ServerRequestInterface
    {
        return $this->request($sid)->withAttribute('auth.effective_role', new EffectiveRole(0, 'Obchod', 'staff', true, [
            'sales_quotes' => 1, 'sales_quotes.write' => 2, 'clients' => 1, 'projects' => 1, 'invoices' => 1,
        ], 'custom'));
    }

    private function clientRequest(int $sid, array $body = []): ServerRequestInterface
    {
        return $this->request($sid, $body)->withAttribute('auth.effective_role', new EffectiveRole(0, 'Klient', 'client', true, [], 'client'));
    }

    private function json(ResponseInterface $response, int $status = 200): array
    {
        $body = $this->body($response);
        self::assertSame($status, $response->getStatusCode(), json_encode($body, JSON_UNESCAPED_UNICODE));
        return $body;
    }

    private function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
