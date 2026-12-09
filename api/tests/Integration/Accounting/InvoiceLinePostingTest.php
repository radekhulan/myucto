<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\DraftPostingPreviewAction;
use MyInvoice\Action\Accounting\JournalAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\CreatePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\UpdatePurchaseInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\OwnedSandboxDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Zaúčtování zadané už na řádku faktury: protiúčet a předkontace řádku (migrace 2265)
 * a náhled zápisu v editoru z neuloženého stavu.
 *
 * Hlídá tři věci: řádek s účty se zaúčtuje podle nich, doklad bez nových polí se
 * zaúčtuje přesně jako dřív a náhled v editoru dá tytéž řádky, jaké pak vzniknou
 * zaúčtováním, aniž by cokoli uložil. Testy náhledu používají vlastní kopii testovací DB.
 */
#[Group('integration')]
final class InvoiceLinePostingTest extends TestCase
{
    use IsolatedSupplierTrait;
    use OwnedSandboxDatabase;

    private const DATE = '2026-03-02';

    private Connection $db;
    private PostingService $posting;
    private JournalAction $journal;
    private DraftPostingPreviewAction $preview;
    private CreatePurchaseInvoiceAction $createPurchase;
    private UpdatePurchaseInvoiceAction $updatePurchase;
    private CreateInvoiceAction $createInvoice;
    private UpdateInvoiceAction $updateInvoice;
    private PurchaseInvoiceRepository $purchases;

    private int $supplierId = 0;
    private int $vendorId = 0;
    private int $clientId = 0;
    private int $userId = 0;
    private int $currencyId = 0;
    private int $rate21 = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $ownsTransactions = in_array('fulltext-transactions', $this->groups(), true);
        try {
            $c = Bootstrap::buildContainer();
            if ($ownsTransactions) {
                $c->set(Config::class, self::sandboxConfig('posting_preview'));
                $c->set(Connection::class, self::sandboxConnection('posting_preview'));
            }
            $this->db = $c->get(Connection::class);
            $this->posting = $c->get(PostingService::class);
            $this->journal = $c->get(JournalAction::class);
            $this->preview = $c->get(DraftPostingPreviewAction::class);
            $this->createPurchase = $c->get(CreatePurchaseInvoiceAction::class);
            $this->updatePurchase = $c->get(UpdatePurchaseInvoiceAction::class);
            $this->createInvoice = $c->get(CreateInvoiceAction::class);
            $this->updateInvoice = $c->get(UpdateInvoiceAction::class);
            $this->purchases = $c->get(PurchaseInvoiceRepository::class);
            $seeder = $c->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->rate21 = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE UPPER(iso2) = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $sourceCurrency = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$source, $this->userId, $this->rate21, $czId, $sourceCurrency], true)) {
            $this->markTestSkipped('Chybí základní data.');
        }

        if (!$ownsTransactions) {
            $pdo->beginTransaction();
        }
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '2020-01-01', true);
        $seeder->seedForSupplier($this->supplierId);

        $pdo->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             SELECT ?, code, label, symbol, name_cs, name_en, decimals, 1, 1 FROM currencies WHERE id = ?'
        )->execute([$this->supplierId, $sourceCurrency]);
        $this->currencyId = (int) $pdo->lastInsertId();

        // Bez DIČ: založení přijaté faktury jinak sahá na CRPDPH (síť).
        $client = $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Testovací 1", "Praha", "11000", ?, ?, "cs", ?, ?, ?)'
        );
        $client->execute([$this->supplierId, 'TEST dodavatel řádků', $czId, 'vendor@example.test', $this->currencyId, 0, 1]);
        $this->vendorId = (int) $pdo->lastInsertId();
        $client->execute([$this->supplierId, 'TEST odběratel řádků', $czId, 'customer@example.test', $this->currencyId, 1, 0]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    /** Firma, která nová pole nepoužije: zápis přijaté faktury přesně jako dřív. */
    public function testPurchaseWithoutLineFieldsPostsAsBefore(): void
    {
        $id = $this->receivedPurchase([$this->purchaseItem()]);

        self::assertSame(
            ['518|debit|10000.00', '343.100|debit|2100.00', '321|credit|12100.00'],
            self::signature($this->posting->buildFromPurchaseInvoice($this->supplierId, $id)),
        );
    }

    /** Firma, která nová pole nepoužije: zápis vydané faktury přesně jako dřív. */
    public function testIssuedWithoutLineFieldsPostsAsBefore(): void
    {
        $id = $this->issuedInvoice([$this->saleItem()]);

        self::assertSame(
            ['311|debit|12100.00', '602|credit|10000.00', '343.200|credit|2100.00'],
            self::signature($this->posting->buildFromInvoice($this->supplierId, $id)),
        );
    }

    /** BEZ OPRAVY PADÁ: protiúčet řádku se ignoroval a závazek šel vždy na 321. */
    public function testPurchaseLineCounterAccountReplacesPayable(): void
    {
        $id = $this->receivedPurchase([$this->purchaseItem(['expense_account_code' => '501', 'counter_account_code' => '325'])]);

        self::assertSame(
            ['501|debit|10000.00', '343.100|debit|2100.00', '325|credit|12100.00'],
            self::signature($this->posting->buildFromPurchaseInvoice($this->supplierId, $id)),
        );
    }

    /** BEZ OPRAVY PADÁ: předkontace řádku doplní účet MD i protiúčet, ruční účet má přednost. */
    public function testPurchaseLineRuleFillsMissingAccounts(): void
    {
        $this->rule('test.line.material', '501', '325');
        $id = $this->receivedPurchase([
            $this->purchaseItem(['posting_rule_key' => 'test.line.material']),
            $this->purchaseItem(['posting_rule_key' => 'test.line.material', 'expense_account_code' => '548', 'unit_price_without_vat' => 1000]),
        ]);

        self::assertSame(
            ['501|debit|10000.00', '548|debit|1000.00', '343.100|debit|2310.00', '325|credit|13310.00'],
            self::signature($this->posting->buildFromPurchaseInvoice($this->supplierId, $id)),
        );
    }

    /** Dva různé závazky by úhrada neuzavřela: zaúčtování to odmítne. */
    public function testPurchaseMixedCounterAccountsAreRejected(): void
    {
        $id = $this->receivedPurchase([
            $this->purchaseItem(['counter_account_code' => '325']),
            $this->purchaseItem(['counter_account_code' => '321']),
        ]);

        try {
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $id);
            self::fail('Různé protiúčty řádků musí zaúčtování odmítnout.');
        } catch (PostingException $e) {
            self::assertSame('mixed_counter_accounts', $e->errorCode);
            self::assertSame(
                'Řádky dokladu mají různé protiúčty (325, 321). Všechny řádky přijaté faktury musí mít stejný účet závazku, jinak by doklad úhrada neuzavřela.',
                $e->getMessage(),
            );
        }
    }

    /** Protiúčet přijaté faktury musí být závazek, ne náklad ani DPH. */
    public function testPurchaseCounterMustBeLiability(): void
    {
        $id = $this->receivedPurchase([$this->purchaseItem(['counter_account_code' => '518'])]);

        $this->expectException(PostingException::class);
        $this->posting->buildFromPurchaseInvoice($this->supplierId, $id);
    }

    /** BEZ OPRAVY PADÁ: předkontace řádku vydané faktury určí výnosový účet řádku. */
    public function testIssuedLineRuleFillsRevenueAccount(): void
    {
        $id = $this->issuedInvoice([
            $this->saleItem(['posting_rule_key' => 'invoice.goods.issued']),
            $this->saleItem(),
        ]);

        self::assertSame(
            ['311|debit|24200.00', '604|credit|10000.00', '602|credit|10000.00', '343.200|credit|4200.00'],
            self::signature($this->posting->buildFromInvoice($this->supplierId, $id)),
        );
    }

    /** Úhrada vydané faktury odúčtuje 311: protiúčet mimo ni by saldo neuzavřel. */
    public function testIssuedCounterOutsideReceivableIsRejected(): void
    {
        $id = $this->issuedInvoice([$this->saleItem(['counter_account_code' => '315'])]);

        try {
            $this->posting->buildFromInvoice($this->supplierId, $id);
            self::fail('Protiúčet mimo pohledávku 311 musí zaúčtování odmítnout.');
        } catch (PostingException $e) {
            self::assertSame('invalid_counter_account', $e->errorCode);
            self::assertSame(
                'Protiúčet 315 nejde u vydané faktury použít. Zvolte pohledávku 311 nebo její analytiku, jinak by fakturu úhrada neuzavřela.',
                $e->getMessage(),
            );
        }
    }

    /** Neplatný tvar protiúčtu je validační chyba uložení, ne chyba databáze. */
    public function testInvalidCounterFormatIsSaveValidationError(): void
    {
        $res = self::decode(($this->createPurchase)(
            $this->request('POST', $this->purchasePayload([$this->purchaseItem(['counter_account_code' => 'abc; DROP'])])),
            new Psr7Response(),
        ));

        self::assertSame(400, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
    }

    /**
     * JÁDRO: náhled v editoru z NEULOŽENÉHO stavu nic nezapíše a dá přesně tytéž řádky,
     * jaké vzniknou uložením, přijetím a zaúčtováním.
     */
    #[Group('fulltext-transactions')]
    public function testDraftPreviewMatchesPostingAndWritesNothing(): void
    {
        $payload = $this->purchasePayload([
            $this->purchaseItem(['expense_account_code' => '501', 'counter_account_code' => '325']),
            $this->purchaseItem(['unit_price_without_vat' => 333.33]),
        ]);
        $before = $this->purchaseCount();

        $preview = $this->draftPreview('purchase-invoices', null, $payload);

        self::assertSame(200, $preview['status'], json_encode($preview['body'], JSON_UNESCAPED_UNICODE));
        self::assertTrue($preview['body']['balanced']);
        self::assertSame($before, $this->purchaseCount(), 'Náhled nesmí doklad uložit.');

        $created = self::decode(($this->createPurchase)($this->request('POST', $payload), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $created['body']['id'];
        $this->purchases->setStatus($id, 'received', $this->supplierId);
        $posted = self::decode($this->journal->postPurchase(
            $this->request('POST', []),
            new Psr7Response(),
            ['id' => (string) $id],
        ));
        self::assertSame(200, $posted['status'], json_encode($posted['body'], JSON_UNESCAPED_UNICODE));

        self::assertSame(self::signature($this->journalLines($id)), self::signature($preview['body']['lines']));
        self::assertContains('325|credit|12503.33', self::signature($preview['body']['lines']));
    }

    /**
     * BEZ OPRAVY PADÁ: syntetika s jedinou analytikou. Náhled ukazoval účet z návrhu
     * (602, 325), zaúčtování ho ale přesměruje na analytiku (602.100, 325.100). Náhled
     * musí ukázat přesně zapsané účty, u vydané i přijaté faktury.
     */
    #[Group('fulltext-transactions')]
    public function testDraftPreviewShowsAnalyticAccountsAsPosted(): void
    {
        $this->analytic('602', '602.100');
        $this->analytic('325', '325.100');

        $sale = $this->invoicePayload([$this->saleItem(['unit_price_without_vat' => 300])]);
        $preview = $this->draftPreview('invoices', null, $sale);
        self::assertSame(200, $preview['status'], json_encode($preview['body'], JSON_UNESCAPED_UNICODE));
        $created = self::decode(($this->createInvoice)($this->request('POST', $sale), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $invoiceId = (int) $created['body']['id'];
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ?")->execute([$invoiceId]);
        $posted = self::decode($this->journal->postInvoice($this->request('POST', []), new Psr7Response(), ['id' => (string) $invoiceId]));
        self::assertSame(200, $posted['status'], json_encode($posted['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(self::signature($this->journalLines($invoiceId, 'invoice')), self::signature($preview['body']['lines']));
        self::assertContains('602.100|credit|300.00', self::signature($preview['body']['lines']));

        $purchase = $this->purchasePayload([$this->purchaseItem(['counter_account_code' => '325'])]);
        $preview = $this->draftPreview('purchase-invoices', null, $purchase);
        self::assertSame(200, $preview['status'], json_encode($preview['body'], JSON_UNESCAPED_UNICODE));
        $id = $this->receivedPurchase([$this->purchaseItem(['counter_account_code' => '325'])]);
        $posted = self::decode($this->journal->postPurchase($this->request('POST', []), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame(200, $posted['status'], json_encode($posted['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(self::signature($this->journalLines($id)), self::signature($preview['body']['lines']));
        self::assertContains('325.100|credit|12100.00', self::signature($preview['body']['lines']));
    }

    /** Náhled nového konceptu vydané faktury: koncept se pro náhled bere jako vystavený. */
    #[Group('fulltext-transactions')]
    public function testDraftPreviewOfNewIssuedInvoice(): void
    {
        $preview = $this->draftPreview('invoices', null, $this->invoicePayload([$this->saleItem(['posting_rule_key' => 'invoice.goods.issued'])]));

        self::assertSame(200, $preview['status'], json_encode($preview['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(
            ['311|debit|12100.00', '604|credit|10000.00', '343.200|credit|2100.00'],
            self::signature($preview['body']['lines']),
        );
    }

    public function testIssuedInvoiceRejectsInvalidDatesBeforeResolvingDefaultsOrWriting(): void
    {
        $payload = $this->invoicePayload([$this->saleItem()]);
        $created = self::decode(($this->createInvoice)($this->request('POST', $payload), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $created['body']['id'];

        $withoutDueDate = $payload;
        unset($withoutDueDate['due_date']);
        foreach ([
            ['issue_date', ['issue_date' => ''] + $payload],
            ['issue_date', ['issue_date' => 'neplatné datum'] + $withoutDueDate],
            ['tax_date', ['tax_date' => ''] + $payload],
        ] as [$field, $invalid]) {
            $response = self::decode(($this->createInvoice)($this->request('POST', $invalid), new Psr7Response()));
            self::assertSame(400, $response['status']);
            self::assertArrayHasKey($field, $response['body']['error']['fields']);
        }

        $response = self::decode(($this->updateInvoice)(
            $this->request('PUT', ['issue_date' => '', 'invoice_type' => 'proforma']),
            new Psr7Response(),
            ['id' => (string) $id],
        ));
        self::assertSame(400, $response['status']);
        self::assertArrayHasKey('issue_date', $response['body']['error']['fields']);
    }

    public function testCreatePurchaseWithBlankReceivedDateUsesIssueDate(): void
    {
        $payload = $this->purchasePayload([$this->purchaseItem()]);
        $payload['received_at'] = '';

        $created = self::decode(($this->createPurchase)($this->request('POST', $payload), new Psr7Response()));

        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(self::DATE, $created['body']['received_at']);
        self::assertSame('import', $created['body']['received_at_source']);
    }

    #[Group('fulltext-transactions')]
    public function testBlankReceivedDatePreservesSavedDateInPreviewAndUpdate(): void
    {
        $payload = $this->purchasePayload([$this->purchaseItem()]);
        $receivedAt = '2026-03-05';
        $payload['received_at'] = $receivedAt;
        $created = self::decode(($this->createPurchase)($this->request('POST', $payload), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $created['body']['id'];

        $original = $this->draftPreview('purchase-invoices', $id, $payload);
        $preview = $this->draftPreview('purchase-invoices', $id, ['received_at' => ''] + $payload);
        self::assertSame(200, $original['status'], json_encode($original['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame($original, $preview);
        $row = $this->purchases->find($id, $this->supplierId);
        self::assertSame('draft', $row['status']);
        self::assertSame($receivedAt, $row['received_at']);
        self::assertSame('manual', $row['received_at_source']);

        foreach (['', null, '  '] as $blank) {
            $updated = self::decode(($this->updatePurchase)(
                $this->request('PUT', ['received_at' => $blank, 'received_at_source' => 'import']),
                new Psr7Response(),
                ['id' => (string) $id],
            ));
            self::assertSame(200, $updated['status'], json_encode($updated['body'], JSON_UNESCAPED_UNICODE));
            self::assertSame($receivedAt, $updated['body']['received_at']);
            self::assertSame('manual', $updated['body']['received_at_source']);
        }
    }

    /** Chyba uložení (tady chybějící dodavatel) je odpovědí náhledu, nic se neuloží. */
    #[Group('fulltext-transactions')]
    public function testDraftPreviewReturnsSaveValidationError(): void
    {
        $payload = $this->purchasePayload([$this->purchaseItem()]);
        unset($payload['vendor_id']);

        $preview = $this->draftPreview('purchase-invoices', null, $payload);

        self::assertSame(400, $preview['status']);
    }

    /** Chyba zaúčtování (smíšené protiúčty) nese `stage: posting`, chyba uložení ne. */
    #[Group('fulltext-transactions')]
    public function testDraftPreviewMarksPostingErrorStage(): void
    {
        $preview = $this->draftPreview('purchase-invoices', null, $this->purchasePayload([
            $this->purchaseItem(['counter_account_code' => '325']),
            $this->purchaseItem(['counter_account_code' => '321']),
        ]));

        self::assertSame(422, $preview['status'], json_encode($preview['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('mixed_counter_accounts', $preview['body']['error']['code']);
        self::assertSame('posting', $preview['body']['error']['stage']);
        self::assertStringContainsString('různé protiúčty', $preview['body']['error']['message']);

        $payload = $this->purchasePayload([$this->purchaseItem()]);
        unset($payload['vendor_id']);
        $saveError = $this->draftPreview('purchase-invoices', null, $payload);
        self::assertArrayNotHasKey('stage', $saveError['body']['error'] ?? []);
    }

    /** Zaúčtovaný doklad se nesimuluje, náhled jen odkáže na živý zápis. */
    #[Group('fulltext-transactions')]
    public function testDraftPreviewOfPostedDocumentReturnsEntry(): void
    {
        $id = $this->receivedPurchase([$this->purchaseItem()]);
        $posted = self::decode($this->journal->postPurchase($this->request('POST', []), new Psr7Response(), ['id' => (string) $id]));
        self::assertSame(200, $posted['status'], json_encode($posted['body'], JSON_UNESCAPED_UNICODE));

        $preview = $this->draftPreview('purchase-invoices', $id, $this->purchasePayload([$this->purchaseItem()]));

        self::assertSame(200, $preview['status']);
        self::assertSame((int) $posted['body']['id'], $preview['body']['already_posted']);
        self::assertSame([], $preview['body']['lines']);
    }

    #[Group('fulltext-transactions')]
    public function testDraftPreviewReturnsDefaultAccountOfEachItem(): void
    {
        $items = [
            $this->purchaseItem(['expense_kind' => 'material', 'order_index' => 0]),
            $this->purchaseItem(['expense_kind' => 'service', 'unit_price_without_vat' => 3000, 'order_index' => 1]),
        ];
        $auto = $this->draftPreview('purchase-invoices', null, $this->purchasePayload($items));
        $items[0]['expense_account_code'] = '548';
        $manual = $this->draftPreview('purchase-invoices', null, $this->purchasePayload($items));

        self::assertSame(200, $manual['status'], json_encode($manual['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame($auto['body']['item_defaults'], $manual['body']['item_defaults']);
        self::assertSame([0, 1], array_column($manual['body']['item_defaults'], 'order_index'));
        [$material, $service] = array_column($manual['body']['item_defaults'], 'account_code');
        self::assertContains($material . '|debit|10000.00', self::signature($auto['body']['lines']));
        self::assertContains($service . '|debit|3000.00', self::signature($auto['body']['lines']));
        self::assertContains('548|debit|10000.00', self::signature($manual['body']['lines']));

        $sale = [
            $this->saleItem(['order_index' => 0]),
            $this->saleItem(['unit_price_without_vat' => 3000, 'order_index' => 1]),
        ];
        $auto = $this->draftPreview('invoices', null, $this->invoicePayload($sale));
        $sale[0]['revenue_account_code'] = '604';
        $manual = $this->draftPreview('invoices', null, $this->invoicePayload($sale));

        self::assertSame(200, $manual['status'], json_encode($manual['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame($auto['body']['item_defaults'], $manual['body']['item_defaults']);
        self::assertSame([0, 1], array_column($manual['body']['item_defaults'], 'order_index'));
        $default = $manual['body']['item_defaults'][0]['account_code'];
        self::assertNotSame('604', $default);
        self::assertContains($default . '|credit|13000.00', self::signature($auto['body']['lines']));
        self::assertContains('604|credit|10000.00', self::signature($manual['body']['lines']));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param list<array<string,mixed>> $lines @return list<string> */
    private static function signature(array $lines): array
    {
        return array_map(
            static fn (array $l): string => $l['account_code'] . '|' . $l['side'] . '|' . number_format((float) $l['amount'], 2, '.', ''),
            $lines,
        );
    }

    private function analytic(string $synthetic, string $code): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
             SELECT supplier_id, ?, CONCAT('Analytika ', ?), account_type, normal_side, 0, id, 1
               FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?"
        )->execute([$code, $code, $this->supplierId, $synthetic]);
    }

    private function rule(string $key, string $debit, string $credit): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
             VALUES (?, ?, "Test předkontace řádku", ?, ?, 0, 1)'
        )->execute([$this->supplierId, $key, $debit, $credit]);
    }

    /** @param list<array<string,mixed>> $items */
    private function receivedPurchase(array $items): int
    {
        $created = self::decode(($this->createPurchase)($this->request('POST', $this->purchasePayload($items)), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $created['body']['id'];
        $this->purchases->setStatus($id, 'received', $this->supplierId);

        return $id;
    }

    /** @param list<array<string,mixed>> $items */
    private function issuedInvoice(array $items): int
    {
        $created = self::decode(($this->createInvoice)($this->request('POST', $this->invoicePayload($items)), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $created['body']['id'];
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ?")->execute([$id]);

        return $id;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function purchasePayload(array $items): array
    {
        static $seq = 0;
        $seq++;

        return [
            'vendor_id'             => $this->vendorId,
            'vendor_invoice_number' => 'LINE-' . $seq,
            'document_kind'         => 'invoice',
            'issue_date'            => self::DATE,
            'tax_date'              => self::DATE,
            'due_date'              => self::DATE,
            'received_at'           => self::DATE,
            'currency_id'           => $this->currencyId,
            'reverse_charge'        => false,
            'prices_include_vat'    => false,
            'items'                 => $items,
        ];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function invoicePayload(array $items): array
    {
        return [
            'client_id'          => $this->clientId,
            'invoice_type'       => 'invoice',
            'issue_date'         => self::DATE,
            'tax_date'           => self::DATE,
            'due_date'           => self::DATE,
            'currency_id'        => $this->currencyId,
            'prices_include_vat' => false,
            'items'              => $items,
        ];
    }

    /** @param array<string,mixed> $override @return array<string,mixed> */
    private function purchaseItem(array $override = []): array
    {
        return $override + [
            'description'            => 'Služba',
            'quantity'               => 1,
            'unit'                   => 'ks',
            'unit_price_without_vat' => 10000,
            'vat_rate_id'            => $this->rate21,
        ];
    }

    /** @param array<string,mixed> $override @return array<string,mixed> */
    private function saleItem(array $override = []): array
    {
        return $override + [
            'description'            => 'Zboží',
            'quantity'               => 1,
            'unit'                   => 'ks',
            'unit_price_without_vat' => 10000,
            'vat_rate_id'            => $this->rate21,
        ];
    }

    /**
     * @param array<string,mixed> $document
     * @return array{status:int, body:array<string,mixed>}
     */
    private function draftPreview(string $source, ?int $docId, array $document): array
    {
        return self::decode(($this->preview)(
            $this->request('POST', ['doc_id' => $docId, 'document' => $document]),
            new Psr7Response(),
            ['source' => $source],
        ));
    }

    /** @return list<array<string,mixed>> */
    private function journalLines(int $purchaseId, string $sourceType = 'purchase_invoice'): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.account_code, l.side, l.amount
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.supplier_id = ? AND e.source_type = ? AND e.source_id = ? AND e.reversed_by IS NULL
              ORDER BY l.line_no, l.id"
        );
        $stmt->execute([$this->supplierId, $sourceType, $purchaseId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function purchaseCount(): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM purchase_invoices WHERE supplier_id = ?');
        $stmt->execute([$this->supplierId]);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string,mixed> $body */
    private function request(string $method, array $body): ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, '/api/test')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private static function decode(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
