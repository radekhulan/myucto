<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Client\GetClientAction;
use MyInvoice\Action\Dashboard\SummaryAction;
use MyInvoice\Action\Project\GetProjectAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\Invoice\InvoiceRetention;
use MyInvoice\Service\Invoice\OverduePolicy;
use MyInvoice\Service\Invoice\ReminderService;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Support\Sql\RetentionSql;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Pozastávka a pohledávky po splatnosti: po splatnosti je jen ta část faktury, jejíž
 * splatnost uplynula. Uhrazená část „nyní" s pozastávkou splatnou později (nebo bez data,
 * „do dokončení díla") se nesmí objevit v upomínkách, KPI „po splatnosti", filtru seznamu,
 * souhrnu klienta a zakázky ani ve stáří pohledávek. Faktura přitom zůstává otevřená.
 *
 * Sada dokladů (dnes = CURDATE(), Celkem 1 000, pozastávka 100):
 *  A  splatnost −10, nic neuhrazeno, pozastávka +40      → po splatnosti 900 (část nyní)
 *  B  splatnost −10, uhrazeno 900, pozastávka +40         → není po splatnosti
 *  C  splatnost −20, uhrazeno 900, pozastávka −5          → po splatnosti 100 (5 dní)
 *  D  splatnost −10, uhrazeno 900, pozastávka bez data    → není po splatnosti nikdy
 *  E  bez pozastávky, Celkem 500, splatnost −10           → po splatnosti 500 (kontrola)
 *
 * Bez sdíleného pravidla {@see InvoiceRetention} / {@see RetentionSql} padá každý test:
 * B a D by byly po splatnosti a A by se počítala celou částkou. Data jsou syntetická.
 */
#[Group('integration')]
final class InvoiceRetentionReceivablesTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private PDO $pdo;
    private int $supplierId;
    private int $clientId;
    private int $projectId;
    /** @var array<string,int> */
    private array $ids = [];
    private string $today;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('Test vyžaduje nakonfigurovanou testovací DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->container->set(OverduePolicy::class, new OverduePolicy(
            new Config(['invoices' => ['overdue_includes_today' => false]]),
        ));
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->pdo->beginTransaction();
        $sourceId = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $sourceId, 'Spusť ci-seed.php pro syntetické testovací číselníky.');
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $sourceId);
        $currencyId = (int) $this->pdo->query("SELECT MIN(id) FROM currencies WHERE code = 'CZK'")->fetchColumn();
        $userId = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $countryId = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ'")->fetchColumn();
        $this->pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, main_email,
                country_id, currency_default_id, is_customer, is_vendor)
             VALUES (?, 'Testovací stavební odběratel', 'Testovací 1', 'Praha', '11000', 'retention@example.test', ?, ?, 1, 0)"
        )->execute([$this->supplierId, $countryId, $currencyId]);
        $this->clientId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO projects (client_id, name, currency_id) VALUES (?, 'Testovací dílo', ?)"
        )->execute([$this->clientId, $currencyId]);
        $this->projectId = (int) $this->pdo->lastInsertId();
        $this->today = (string) $this->pdo->query('SELECT CURDATE()')->fetchColumn();

        $insert = $this->pdo->prepare(
            "INSERT INTO invoices (supplier_id, varsymbol, invoice_type, client_id, project_id, issue_date, due_date,
                currency_id, total_without_vat, total_with_vat, paid_total, status, created_by,
                retention_mode, retention_amount, retention_due_date)
             VALUES (?, ?, 'invoice', ?, ?, CURDATE() - INTERVAL 30 DAY, CURDATE() + INTERVAL ? DAY,
                ?, ?, ?, ?, 'issued', ?, ?, ?, " . 'IF(? IS NULL, NULL, CURDATE() + INTERVAL ? DAY)' . ')'
        );
        $rows = [
            'A' => [-10, 1000, 0, 100, 40],
            'B' => [-10, 1000, 900, 100, 40],
            'C' => [-20, 1000, 900, 100, -5],
            'D' => [-10, 1000, 900, 100, null],
            'E' => [-10, 500, 0, 0, null],
        ];
        foreach ($rows as $key => [$dueOffset, $total, $paid, $retention, $retentionOffset]) {
            $insert->execute([
                $this->supplierId, 'RET-' . $key, $this->clientId, $this->projectId, $dueOffset,
                $currencyId, $total, $total, $paid, $userId,
                $retention > 0 ? 'amount' : null, $retention, $retentionOffset, $retentionOffset,
            ]);
            $this->ids[$key] = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testOverdueListFilterCountsOnlyPastDueParts(): void
    {
        $repo = $this->container->get(InvoiceRepository::class);
        $overdue = $repo->listGroupedByMonth(['supplier_id' => $this->supplierId, 'overdue' => true], 1, 50);
        self::assertEqualsCanonicalizing($this->idsOf('A', 'C', 'E'), $this->listedIds($overdue));

        $open = $repo->listGroupedByMonth(['supplier_id' => $this->supplierId, 'retention' => 'open'], 1, 50);
        self::assertEqualsCanonicalizing($this->idsOf('A', 'B', 'C', 'D'), $this->listedIds($open),
            'Faktura s neuhrazenou pozastávkou zůstává otevřená, i když část nyní je uhrazená.');
    }

    public function testDashboardKpiAndOverdueListUseOnlyPastDueAmount(): void
    {
        $action = $this->container->get(SummaryAction::class);
        $year = (int) substr($this->today, 0, 4);
        $kpi = new \ReflectionMethod($action, 'kpi')->invoke($action, $this->pdo, $year, $year - 1, $this->supplierId, true);
        self::assertSame(3, $kpi['overdue_count']);
        self::assertEquals(1500, $kpi['overdue_per_currency'][0]['total']);

        $rows = array_column(new \ReflectionMethod($action, 'overdue')->invoke($action, $this->pdo, $this->supplierId), null, 'id');
        self::assertEqualsCanonicalizing($this->idsOf('A', 'C', 'E'), array_keys($rows));
        self::assertEquals(900, $rows[$this->ids['A']]['amount_to_pay']);
        self::assertEquals(100, $rows[$this->ids['C']]['amount_to_pay']);
        self::assertSame(10, $rows[$this->ids['A']]['days_overdue']);
        self::assertSame(5, $rows[$this->ids['C']]['days_overdue'],
            'Prodlení s pozastávkou běží od její splatnosti, ne od splatnosti faktury.');
    }

    public function testAgingAndCashflowTreatRetentionAsSeparateInstalment(): void
    {
        $action = $this->container->get(SummaryAction::class);
        $aging = new \ReflectionMethod($action, 'agingReport')->invoke($action, $this->pdo, $this->supplierId)[0];
        self::assertEquals(300, $aging['current'], 'Pozastávky A, B (splatné později) a D (bez data).');
        self::assertSame(3, $aging['current_n']);
        self::assertEquals(1500, $aging['b1_30'], 'A část nyní 900 + C pozastávka 100 + E 500.');
        self::assertSame(3, $aging['b1_30_n']);

        $cashflow = new \ReflectionMethod($action, 'cashflowForecast')->invoke($action, $this->pdo, $this->supplierId)[0];
        self::assertEquals(0, $cashflow['in_30']);
        self::assertEquals(200, $cashflow['in_60'], 'Pozastávky A a B splatné za 40 dní.');

        $crm = $this->container->get(CrmAggregationService::class);
        $buckets = [];
        foreach ($crm->agingReceivables($this->supplierId) as $row) {
            $buckets[$row['bucket']] = $row['total'];
        }
        self::assertEquals(300, $buckets['not_due']);
        self::assertEquals(1500, $buckets['overdue_30']);

        $items = $crm->overdueReceivableItems($this->supplierId, $this->today);
        self::assertEqualsCanonicalizing($this->idsOf('A', 'C', 'E'), array_map('intval', array_column($items, 'doc_id')));
    }

    public function testClientAndProjectSummaryCountOnlyPastDueParts(): void
    {
        foreach ([[GetClientAction::class, $this->clientId], [GetProjectAction::class, $this->projectId]] as [$class, $id]) {
            $request = new ServerRequestFactory()->createServerRequest('GET', '/')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
                ->withAttribute('auth.effective_role', new EffectiveRole(0, 'Synthetic summary reader', 'staff', true, [
                    'clients' => 1, 'projects' => 1, 'invoices' => 1,
                ]));
            $response = ($this->container->get($class))($request, new Response(), ['id' => $id]);
            self::assertSame(200, $response->getStatusCode());
            $summary = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['unpaid_summary'][0];
            self::assertSame(3, $summary['overdue_count'], $class);
            self::assertEquals(1500, $summary['overdue_total'], $class);
            self::assertEquals(1500, $summary['overdue_total_czk'], $class);
            self::assertSame(5, $summary['unpaid_count'], $class);
        }
    }

    public function testReminderRefusesInvoiceWithOnlyRetentionNotYetDue(): void
    {
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('sendTemplate');
        $mailer->expects(self::never())->method('sendTemplateDetailed');
        $this->container->set(Mailer::class, $mailer);
        $service = $this->container->get(ReminderService::class);

        foreach (['B', 'D'] as $key) {
            try {
                $service->send($this->ids[$key]);
                self::fail("Faktura {$key} nesmí jít upomenout.");
            } catch (\DomainException $e) {
                self::assertSame('Zbývá uhradit jen pozastávka, která ještě není splatná.', $e->getMessage(), $key);
            }
        }
    }

    public function testRetentionStateKeepsInvoiceOpenAndPaymentsCoverNowPartFirst(): void
    {
        $repo = $this->container->get(InvoiceRepository::class);
        $b = $repo->find($this->ids['B']);
        self::assertSame('issued', $b['status']);
        self::assertEquals(0.0, $b['retention_state']['outstanding_now']);
        self::assertEquals(100.0, $b['retention_state']['outstanding']);
        self::assertFalse($b['retention_state']['is_overdue']);
        self::assertEquals(0.0, InvoiceRetention::payableNow($b, $this->today), 'Pozastávka před splatností se k platbě nevyzývá.');

        $a = $repo->find($this->ids['A']);
        self::assertEquals(900.0, $a['retention_state']['outstanding_now']);
        self::assertEquals(100.0, $a['retention_state']['outstanding']);
        self::assertEquals(900.0, InvoiceRetention::payableNow($a, $this->today));

        $c = $repo->find($this->ids['C']);
        self::assertTrue($c['retention_state']['is_overdue']);
        self::assertEquals(100.0, InvoiceRetention::payableNow($c, $this->today));
        self::assertSame($c['retention_due_date'], InvoiceRetention::payableDueDate($c));
    }

    /**
     * Parita SQL a PHP: částka po splatnosti, ochrana „je po splatnosti" a den, od kterého
     * prodlení běží, musí z obou implementací vyjít stejně pro obě hranice (< i <=).
     */
    public function testSqlAndPhpRulesAgree(): void
    {
        foreach (['<' => false, '<=' => true] as $operator => $includesToday) {
            $stmt = $this->pdo->prepare(
                'SELECT i.*, ' . RetentionSql::overdueAmount('i', $operator) . ' AS sql_overdue,
                        ' . RetentionSql::overdueGuard('i', $operator) . ' AS sql_guard,
                        ' . RetentionSql::overdueSince('i') . ' AS sql_since,
                        ' . RetentionSql::outstandingNow('i') . ' AS sql_now,
                        ' . RetentionSql::outstandingRetention('i') . ' AS sql_retention
                   FROM invoices i
                  WHERE i.supplier_id = ? AND i.due_date ' . $operator . ' CURDATE()'
            );
            $stmt->execute([$this->supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $php = InvoiceRetention::overdueAmount($row, $this->today, $includesToday);
                self::assertEqualsWithDelta($php, (float) $row['sql_overdue'], 0.005, $row['varsymbol'] . " {$operator}");
                self::assertSame($php > 0.005, (bool) $row['sql_guard'], $row['varsymbol'] . " {$operator}");
                self::assertEqualsWithDelta(InvoiceRetention::outstandingNow($row), (float) $row['sql_now'], 0.005, $row['varsymbol']);
                self::assertEqualsWithDelta(InvoiceRetention::outstandingRetention($row), (float) $row['sql_retention'], 0.005, $row['varsymbol']);
                $since = InvoiceRetention::overdueSince($row, $this->today, $includesToday);
                if ($since !== null) {
                    self::assertSame($since, substr((string) $row['sql_since'], 0, 10), $row['varsymbol']);
                }
            }
        }
    }

    /** @return list<int> */
    private function idsOf(string ...$keys): array
    {
        return array_map(fn (string $k): int => $this->ids[$k], $keys);
    }

    /** @return list<int> */
    private function listedIds(array $result): array
    {
        $ids = [];
        foreach ($result['data'] as $group) {
            foreach ($group['invoices'] as $invoice) {
                $ids[] = (int) $invoice['id'];
            }
        }
        return $ids;
    }
}
