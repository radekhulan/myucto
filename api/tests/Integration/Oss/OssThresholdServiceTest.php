<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Oss;

use MyInvoice\Bootstrap;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Oss\OssThresholdService;
use MyInvoice\Service\Oss\OssThresholdItems;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Celounijní práh 10 000 EUR pro přeshraniční B2C plnění — § 8 odst. 3 / § 10i ZDPH.
 *
 * OSS byl čistý ruční přepínač bez vazby na obrat; manuál sám přiznával, že „MyÚčto
 * nehlídá překročení prahu 10 000 EUR". Uživatel se mohl minout oběma směry — fakturovat
 * s českou daní i po vzniku povinnosti, nebo zdaňovat v cizině dřív, než mu vznikla.
 *
 * Nejdůležitější je {@see testDomesticallyInvoicedB2cCountsTowardThreshold()}: do prahu
 * se musí počítat i plnění, která ještě NEJSOU označená jako OSS. Kdyby se sčítala jen
 * ta označená, sledování by bylo k ničemu — před registrací žádná neexistují, takže
 * by práh nikdy nemohl být překročen.
 */
#[Group('integration')]
final class OssThresholdServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private \Psr\Container\ContainerInterface $container;
    private MockClock $clock;
    private OssThresholdService $service;
    private OssThresholdItems $items;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $eurId = 0;
    private int $rate21Id = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = $this->container = Bootstrap::buildContainer();
            $this->clock = new MockClock('2099-12-31 12:00:00 Europe/Prague');
            $c->set(ClockInterface::class, $this->clock);
            $this->db      = $c->get(Connection::class);
            $this->service = $c->get(OssThresholdService::class);
            $this->items = $c->get(OssThresholdItems::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->eurId  = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'EUR' LIMIT 1")->fetchColumn() ?: 0);
        $this->rate21Id = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0 || $this->userId === 0 || $this->eurId === 0 || $this->rate21Id === 0) {
            $this->markTestSkipped('Chybí základní data (supplier / users / měna EUR / sazba 21 %).');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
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

    public function testUndocumentedServiceIsNotConfirmedTurnover(): void
    {
        $this->sale($this->euConsumer('DE'), '2099-02-01', 11000.0, classification: null);
        $result = $this->service->progress($this->supplierId, 2099);
        self::assertSame(0.0, $result['total_eur']);
        self::assertSame(1, $result['unclassified_rows']);
        self::assertFalse($result['exceeded_in_either_year']);
    }

    /** Bez plnění je práh nedotčený a nic se nehlásí. */
    public function testNoSuppliesMeansNoWarning(): void
    {
        $p = $this->service->progress($this->supplierId, 2099);

        self::assertSame(0.0, $p['total_eur']);
        self::assertFalse($p['exceeded']);
        self::assertSame([], $p['warnings']);
    }

    /**
     * Plnění fakturované s českou daní (tedy BEZ příznaku OSS) se do prahu počítá.
     * Bez toho by práh nikdy nemohl být překročen a celé sledování by bylo mrtvé.
     */
    public function testDomesticallyInvoicedB2cCountsTowardThreshold(): void
    {
        $client = $this->euConsumer('DE');
        $this->sale($client, '2099-03-15', 4000.0, ossApplicable: false);

        $p = $this->service->progress($this->supplierId, 2099);

        self::assertEqualsWithDelta(4000.0, $p['total_eur'], 0.01);
        self::assertFalse($p['exceeded']);
    }

    /** B2B (odběratel s DIČ) do prahu nepatří — tam se uplatní reverse-charge. */
    public function testB2bSupplyIsExcluded(): void
    {
        $client = $this->euConsumer('DE', dic: 'DE123456789');
        $this->sale($client, '2099-03-15', 9000.0);

        self::assertSame(0.0, $this->service->progress($this->supplierId, 2099)['total_eur']);
    }

    /** Tuzemský odběratel do celounijního prahu nepatří. */
    public function testDomesticCustomerIsExcluded(): void
    {
        $client = $this->euConsumer('CZ');
        $this->sale($client, '2099-03-15', 9000.0);

        self::assertSame(0.0, $this->service->progress($this->supplierId, 2099)['total_eur']);
    }

    /** Překročení nese datum — účetní potřebuje vědět, od kdy povinnost vznikla. */
    public function testExceedingReportsTheDateItHappened(): void
    {
        $client = $this->euConsumer('AT');
        $this->sale($client, '2099-02-10', 6000.0);
        $this->sale($client, '2099-08-20', 5000.0);

        $p = $this->service->progress($this->supplierId, 2099);

        self::assertTrue($p['exceeded']);
        self::assertSame('2099-08-20', $p['exceeded_on'], 'Rozhodné je plnění, kterým součet práh přesáhl.');
        self::assertStringContainsString('20. 8. 2099', implode("\n", $p['warnings']));
    }

    /** Blízko prahu se varuje dřív, než je pozdě. */
    public function testNearThresholdWarnsInAdvance(): void
    {
        $client = $this->euConsumer('SK');
        $this->sale($client, '2099-05-10', 8500.0);

        $p = $this->service->progress($this->supplierId, 2099);

        self::assertFalse($p['exceeded']);
        self::assertTrue($p['near_threshold']);
        self::assertStringContainsString('85', implode("\n", $p['warnings']));
    }

    /** Práh je ROČNÍ — plnění z jiného roku se nepřičítá. */
    public function testThresholdIsPerCalendarYear(): void
    {
        $client = $this->euConsumer('PL');
        $this->sale($client, '2098-11-10', 9000.0);
        $this->sale($client, '2099-01-10', 3000.0);

        self::assertEqualsWithDelta(3000.0, $this->service->progress($this->supplierId, 2099)['total_eur'], 0.01);
        self::assertEqualsWithDelta(9000.0, $this->service->progress($this->supplierId, 2098)['total_eur'], 0.01);
    }

    /** Rozpad po zemích seřazený sestupně — kde obrat vzniká, je pro registraci podstatné. */
    public function testBreakdownByCountryIsSortedByAmount(): void
    {
        $this->sale($this->euConsumer('DE'), '2099-03-01', 2000.0);
        $this->sale($this->euConsumer('AT'), '2099-03-02', 5000.0);

        $by = $this->service->progress($this->supplierId, 2099)['by_country'];

        self::assertSame('AT', $by[0]['country']);
        self::assertSame('DE', $by[1]['country']);
    }

    /** Storno a koncept se do prahu nepočítají — nejde o uskutečněná plnění. */
    public function testCancelledAndDraftAreExcluded(): void
    {
        $client = $this->euConsumer('NL');
        $this->sale($client, '2099-03-01', 9000.0, status: 'cancelled');
        $this->sale($client, '2099-03-02', 9000.0, status: 'draft');

        self::assertSame(0.0, $this->service->progress($this->supplierId, 2099)['total_eur']);
    }

    /**
     * Zapnutý OSS pod prahem není chyba (registrace je dobrovolná), ale musí zaznít —
     * při zapnutém režimu bez skutečné registrace míří daň do nesprávného státu.
     */
    public function testOssEnabledBelowThresholdIsFlagged(): void
    {
        $this->sale($this->euConsumer('DE'), '2099-03-01', 1000.0);

        $w = implode("\n", $this->service->progress($this->supplierId, 2099, true)['warnings']);

        self::assertStringContainsString('Dobrovolná registrace', $w);
    }

    /** Překročený práh při vypnutém OSS je opačná, závažnější strana téhož. */
    public function testExceededWithOssDisabledIsFlagged(): void
    {
        $this->sale($this->euConsumer('DE'), '2099-03-01', 12000.0);

        $w = implode("\n", $this->service->progress($this->supplierId, 2099, false)['warnings']);

        self::assertStringContainsString('není zapnutý', $w);
    }

    public function testFutureSupplyCanBeReviewedButOnlyCountsOnItsTaxDate(): void
    {
        $this->clock->modify('2099-06-01 23:55:00');
        $client = $this->euConsumer('DE');
        $this->sale($client, '2099-06-01', 8000);
        $this->sale($client, '2099-06-02', 2000.01);
        $this->sale($client, '2099-06-03', 300, classification: null);
        self::assertSame(3, $this->items->page($this->supplierId, 2099, 1, 10, 'all', false)['total']);
        $p = $this->service->progress($this->supplierId, 2099);
        self::assertSame(8000.0, $p['total_eur']);
        self::assertSame(0, $p['unclassified_rows']);
        self::assertFalse($p['exceeded']);
        $this->clock->modify('+10 minutes');
        $p = $this->service->progress($this->supplierId, 2099);
        self::assertSame('2099-06-02', $p['exceeded_on']);
        self::assertSame(10000.01, $p['total_eur']);
    }

    public function testBothYearsAreAssessedSeparatelyIncludingBoundaryAndHistoricalCrossing(): void
    {
        $client = $this->euConsumer('AT');
        $this->sale($client, '2098-09-21', 10000.00, classification: 'tbe_service');
        $this->sale($client, '2099-01-21', 7999.99);
        $report = $this->service->progress($this->supplierId, 2099, false);
        self::assertFalse($report['near_threshold'], 'Zaokrouhlené zobrazení 80 % nesmí spustit upozornění.');
        self::assertFalse($report['exceeded_in_either_year']);
        self::assertTrue($report['previous_year']['near_threshold']);
        self::assertSame(10000.0, $report['previous_year']['total_eur']);
        $this->sale($client, '2098-09-22', 0.01);
        $this->sale($client, '2099-01-22', 0.01);
        $report = $this->service->progress($this->supplierId, 2099, false);
        self::assertTrue($report['near_threshold']);
        self::assertFalse($report['exceeded']);
        self::assertTrue($report['exceeded_in_either_year']);
        self::assertSame('2098-09-22', $report['previous_year']['exceeded_on']);
        self::assertStringContainsString('není zapnutý', implode(' ', $report['warnings']));
    }

    public function testNorthernIrelandIsAReviewCandidateAndCanBeConfirmedForGoodsOnly(): void
    {
        $ni = $this->euConsumer('GB');
        $gb = $this->euConsumer('GB');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE clients SET zip=? WHERE id=?')->execute(['BT1 1AA', $ni]);
        $this->sale($ni, '2099-01-03', 400, classification: null);
        $ordinary = $this->sale($gb, '2099-01-04', 500, classification: null);
        $hinted = $this->sale($gb, '2099-01-05', 600, classification: null);
        $pdo->prepare("UPDATE invoice_items SET oss_consumer_country='XI' WHERE invoice_id=?")->execute([$hinted]);
        $snapshot = $this->sale($gb, '2099-01-02', 700, classification: null);
        $pdo->prepare("UPDATE invoices SET client_snapshot=JSON_OBJECT('country_iso2',' xi ') WHERE id=?")->execute([$snapshot]);
        $rows = $this->items->page($this->supplierId, 2099, 1, 10, 'all', false)['items'];
        self::assertCount(3, $rows);
        self::assertSame('XI', $rows[2]['country']);
        self::assertNotContains($ordinary, array_column($rows, 'invoice_id'));
        self::assertSame(4, $this->items->page($this->supplierId, 2099, 1, 10, 'all', true)['total']);
        self::assertSame(3, $this->service->progress($this->supplierId, 2099)['unclassified_rows']);
        $row = $rows[0];
        $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'distance_goods', 'XI');
        self::assertSame([['country'=>'XI', 'amount_eur'=>600.0]], $this->service->progress($this->supplierId, 2099)['by_country']);
        $this->expectException(\InvalidArgumentException::class);
        $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'tbe_service', 'XI');
    }

    public function testDomesticBillingAddressCanBeReviewedWithoutChangingInvoiceOrOss(): void
    {
        $id = $this->sale($this->euConsumer('CZ'), '2099-05-01', 500.00, classification: null);
        self::assertSame(0, $this->items->page($this->supplierId, 2099, 1, 10, 'unclassified', false)['total']);
        $row = $this->items->page($this->supplierId, 2099, 1, 10, 'unclassified', true)['items'][0];
        $pdo = $this->db->pdo();
        $snapshot = fn () => $pdo->query("SELECT i.*, ii.* FROM invoices i JOIN invoice_items ii ON ii.invoice_id=i.id WHERE i.id=$id")->fetch();
        $before = $snapshot();
        $flag = fn () => $pdo->query('SELECT oss_enabled FROM supplier WHERE id=' . $this->supplierId)->fetchColumn();
        $beforeFlag = $flag();
        $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'distance_goods', 'DE');
        self::assertSame([['country' => 'DE', 'amount_eur' => 500.0]], $this->service->progress($this->supplierId, 2099)['by_country']);
        self::assertSame($before, $snapshot());
        self::assertSame($beforeFlag, $flag());
        $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], null, null);
        self::assertSame(0.0, $this->service->progress($this->supplierId, 2099)['total_eur']);
    }

    public function testChangesToDocumentInvalidateDecisionAndBlockStaleSave(): void
    {
        $id = $this->sale($this->euConsumer('SK'), '2099-01-02', 100.00);
        $row = $this->items->page($this->supplierId, 2099, 1, 10, 'classified', false)['items'][0];
        $this->db->pdo()->prepare('UPDATE invoice_items SET description = ? WHERE invoice_id = ?')->execute(['Změněné plnění', $id]);
        $report = $this->service->progress($this->supplierId, 2099);
        self::assertSame(0.0, $report['total_eur']);
        self::assertSame(1, $report['unclassified_rows']);
        $this->expectException(\DomainException::class);
        $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'distance_goods', $row['country']);
    }

    public function testInvoiceReverseChargeAndAdvanceDocumentsAreNeverCandidates(): void
    {
        $client = $this->euConsumer('DE');
        $rc = $this->sale($client, '2099-04-01', 3000, classification: null);
        $advance = $this->sale($client, '2099-04-02', 4000, classification: null);
        $this->db->pdo()->prepare('UPDATE invoices SET reverse_charge=1 WHERE id=?')->execute([$rc]);
        $this->db->pdo()->prepare("UPDATE invoices SET invoice_type='tax_document' WHERE id=?")->execute([$advance]);
        self::assertSame(0, $this->items->page($this->supplierId, 2099, 1, 10, 'all', true)['total']);
        self::assertSame(0, $this->service->progress($this->supplierId, 2099)['unclassified_rows']);
    }

    public function testCzkUsesFixedThresholdAndDiscountCannotTemporarilyCrossItWithinOneInvoice(): void
    {
        $id = $this->sale($this->euConsumer('AT'), '2099-03-04', 256531.00, classification: null);
        $pdo = $this->db->pdo();
        $pdo->exec("UPDATE invoices SET currency_id=(SELECT MIN(id) FROM currencies WHERE code='CZK') WHERE id=$id");
        $pdo->exec("INSERT INTO invoice_items (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
            SELECT invoice_id,'Sleva',1,-1,vat_rate_id,21,-1,-0.21,-1.21,2 FROM invoice_items WHERE invoice_id=$id");
        foreach ($this->items->page($this->supplierId, 2099, 1, 10, 'all', false)['items'] as $row) {
            $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'distance_goods', $row['country']);
        }
        $report = $this->service->progress($this->supplierId, 2099);
        self::assertSame(10000.0, $report['total_eur']);
        self::assertFalse($report['exceeded']);
    }

    public function testMixedInvoiceSharesItsMaterializedDiscountByVatAndOssGroup(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->sale($this->euConsumer('AT'), '2040-03-04', 10000, classification: null);
        $insert = $pdo->prepare("INSERT INTO invoice_items (invoice_id, description, quantity, unit_price_without_vat,
            vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, item_kind, oss_applicable, order_index)
            VALUES (?, ?, 1, ?, ?, 21, ?, 0, ?, ?, ?, 2)");
        foreach ([['Ostatní služba',10000,'standard',0], ['Hlavičková sleva',-2000,'discount',0],
            ['Jiná skupina OSS',3000,'standard',1], ['Sleva jiné skupiny',-30,'discount',1]] as [$name,$net,$kind,$oss]) {
            $insert->execute([$id,$name,$net,$this->rate21Id,$net,$net,$kind,$oss]);
        }
        $rows = $this->items->page($this->supplierId, 2040, 1, 10, 'all', false)['items'];
        self::assertCount(3, $rows);
        self::assertSame([9000.0,9000.0,2970.0], array_column($rows, 'amount'));
        foreach ($rows as $row) {
            $type = $row['description'] === 'Plnění' ? 'distance_goods' : 'excluded';
            $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId,
                $row['fingerprint'], $type, $type === 'excluded' ? null : 'AT');
        }
        self::assertSame(9000.0, $this->service->progress($this->supplierId, 2040)['total_eur']);
    }

    public function testCurrencyCoverageAndLaterCreditDoNotEraseEarlierCrossing(): void
    {
        $client = $this->euConsumer('PL');
        $this->sale($client, '2040-05-01', 10001);
        $credit = $this->sale($client, '2040-07-01', 2000, classification: null);
        $foreign = $this->sale($client, '2040-08-01', 128.265, classification: null);
        $pdo = $this->db->pdo();
        $pdo->exec("UPDATE invoices SET invoice_type='credit_note' WHERE id=$credit");
        $pdo->prepare("INSERT INTO currencies (supplier_id,code,label,name_cs,name_en,symbol)
             VALUES (?,'USD','USD','Dolar','Dollar','USD') ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)")->execute([$this->supplierId]);
        $usd = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE invoices SET exchange_rate=NULL, currency_id=? WHERE id=?')->execute([$usd, $foreign]);
        foreach ($this->items->page($this->supplierId, 2040, 1, 10, 'unclassified', false)['items'] as $row) {
            $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'tbe_service', 'PL');
        }
        $p = $this->service->progress($this->supplierId, 2040);
        self::assertSame(8001.0, $p['total_eur']);
        self::assertSame(1, $p['unconverted_rows']);
        self::assertSame('2040-05-01', $p['exceeded_on']);
        $pdo->exec("UPDATE invoice_items SET import_tax_base_czk=2565.30 WHERE invoice_id=$foreign");
        $row = $this->items->page($this->supplierId, 2040, 1, 10, 'unclassified', false)['items'][0];
        $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], 'tbe_service', 'PL');
        $p = $this->service->progress($this->supplierId, 2040);
        self::assertSame(8101.0, $p['total_eur']);
        self::assertSame(0, $p['unconverted_rows']);
    }

    public function testHttpThresholdAndDecisionsRespectSessionPermissionSupplierAndFilingGates(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET oss_enabled=0 WHERE id=?')->execute([$this->supplierId]);
        $this->sale($this->euConsumer('DE'), '2040-02-01', 10200, classification: null);
        $app = \Slim\Factory\AppFactory::create(null, $this->container);
        \MyInvoice\Routes::register($app);
        $app->add(new \MyInvoice\Middleware\ApiScopeMiddleware(new \Slim\Psr7\Factory\ResponseFactory()));
        $call = function (string $method, string $path, int $rights, array $body = [], string $auth = 'session', ?int $supplier = null) use ($app): array {
            $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, '/api/reports/oss' . $path)
                ->withQueryParams(['year' => '2040', 'quarter' => '1'])->withParsedBody($body)
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, $auth === 'session' ? 'session' : 'bearer')
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write', 'system_write' => $auth === 'system_write'])
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->userId])
                ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier ?? $this->supplierId)
                ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(1, 'Účetní', 'staff', true, ['reports' => $rights, 'reports.export' => $rights]));
            $response = $app->handle($request);
            return [$response->getStatusCode(), json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
        };
        self::assertSame(403, $call('GET', '/threshold', 0)[0]);
        [$status, $summary] = $call('GET', '/threshold', 1);
        self::assertSame(200, $status);
        self::assertSame(1, $summary['unclassified_rows']);
        self::assertSame(2039, $summary['previous_year']['year']);
        foreach (['/preview', '', '/submissions', '/reconciliation', '/evidence', '/evidence/export'] as $filing) {
            [$status, $denied] = $call('GET', $filing, 2);
            self::assertSame(409, $status, $filing);
            self::assertSame('oss_disabled', $denied['error']['code']);
        }
        $list = '/threshold/items';
        self::assertSame(403, $call('GET', $list, 0)[0]);
        [$status, $data] = $call('GET', $list, 1);
        self::assertSame(200, $status);
        $row = $data['items'][0];
        $item = $list . '/' . $row['invoice_item_id'];
        $body = ['classification'=>'distance_goods', 'fingerprint'=>$row['fingerprint'], 'destination_country'=>'PL'];
        self::assertSame(403, $call('PUT', $item, 1, $body)[0]);
        foreach (['bearer','system_write'] as $auth) {
            self::assertSame(403, $call('GET', $list, 2, auth: $auth)[0]);
            self::assertSame(403, $call('PUT', $item, 2, $body, $auth)[0]);
        }
        $otherSupplier = $this->createIsolatedSupplier($this->db->pdo(), $this->supplierId);
        self::assertSame(0, $call('GET', $list, 1, supplier: $otherSupplier)[1]['total']);
        self::assertSame(404, $call('PUT', $item, 2, $body, supplier: $otherSupplier)[0]);
        self::assertSame(400, $call('PUT', $item, 2, ['destination_country'=>null] + $body)[0]);
        self::assertSame(400, $call('PUT', $item, 2, ['destination_country'=>'CZ'] + $body)[0]);
        self::assertSame(409, $call('PUT', $item, 2, ['fingerprint'=>str_repeat('0', 64)] + $body)[0]);
        self::assertSame(200, $call('PUT', $item, 2, $body)[0]);
        $report = $call('GET', '/threshold', 1)[1];
        self::assertTrue($report['exceeded']);
        self::assertSame('PL', $report['by_country'][0]['country']);
        self::assertSame(409, $call('GET', '/preview', 2)[0]);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function euConsumer(string $iso2, ?string $dic = null): int
    {
        $pdo = $this->db->pdo();
        $countryId = (int) ($pdo->query(
            "SELECT id FROM countries WHERE UPPER(iso2) = '" . strtoupper($iso2) . "' LIMIT 1"
        )->fetchColumn() ?: 0);
        if ($countryId === 0) {
            self::markTestSkipped('Stát ' . $iso2 . ' není v číselníku zemí.');
        }

        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Mesto", "11000", ?, ?, "c@example.com", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, 'Spotřebitel ' . $iso2, $countryId, $dic, $this->eurId]);

        return (int) $pdo->lastInsertId();
    }

    /** Prodej v EUR, ať přepočet nezávisí na dostupnosti kurzu ČNB pro fiktivní rok. */
    private function sale(
        int $clientId,
        string $taxDate,
        float $baseEur,
        bool $ossApplicable = false,
        string $status = 'issued',
        ?string $classification = 'distance_goods',
    ): int {
        $pdo = $this->db->pdo();
        $vat = round($baseEur * 0.21, 2);
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, client_id, varsymbol, invoice_type, issue_date, tax_date,
                 due_date, currency_id, reverse_charge,
                 client_snapshot, supplier_snapshot,
                 total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, "invoice", ?, ?, ?, ?, 0, "{}", "{}", ?, ?, ?, ?, ?)'
        )->execute([
            $this->supplierId, $clientId, substr(md5($taxDate . $baseEur . $clientId), 0, 10),
            $taxDate, $taxDate, $taxDate, $this->eurId,
            $baseEur, $vat, $baseEur + $vat, $status, $this->userId,
        ]);
        $invoiceId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat,
                 order_index, oss_applicable)
             VALUES (?, "Plnění", 1, ?, ?, 21.00, ?, ?, ?, 1, ?)'
        )->execute([
            $invoiceId, $baseEur, $this->rate21Id, $baseEur, $vat, $baseEur + $vat,
            $ossApplicable ? 1 : 0,
        ]);

        if ($classification !== null) {
            $rows = $this->items->page($this->supplierId, (int) substr($taxDate, 0, 4), 1, 100, 'all', false)['items'];
            foreach ($rows as $row) {
                if ($row['invoice_id'] === $invoiceId) {
                    $this->items->classify($this->supplierId, $row['invoice_item_id'], $this->userId, $row['fingerprint'], $classification, $row['country']);
                    break;
                }
            }
        }
        return $invoiceId;
    }
}
