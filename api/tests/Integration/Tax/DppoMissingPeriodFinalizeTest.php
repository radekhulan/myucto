<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tax\Return\PreFinalizeCheckService;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * DPPO firmy s podvojným účetnictvím za rok, pro který v MyÚčtu neexistuje účetní období: přiznání by neslo
 * nuly nepodložené daty. Předfinalizační kontrola hlásí blokující nález bez výjimky a finalizace na serveru
 * ho vynutí stejnou podmínkou (žádné can_finalize=true a pak chyba). Po založení období přiznání projde.
 */
#[Group('integration')]
final class DppoMissingPeriodFinalizeTest extends TestCase
{
    private const YEAR = 2049;

    private Connection $db;
    private TaxReturnService $returns;
    private AccountingPeriodRepository $periods;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->returns = $container->get(TaxReturnService::class);
        $this->periods = $container->get(AccountingPeriodRepository::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $this->userId);

        $pdo->beginTransaction();
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $constants['year'] = self::YEAR;
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode)
            SELECT 'Bez období test s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'bez-obdobi@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345678', 'CZ12345678', 'double_entry'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testFinalizationWithoutAccountingPeriodIsBlockedLikeTheCheck(): void
    {
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        $check = array_column($state['prefinalize_check']['checks'], null, 'key')['period_status'];
        self::assertSame([PreFinalizeCheckService::BLOCKING, false, false], [$check['severity'], $check['ok'], $check['overrideable']]);
        self::assertTrue($check['value']['filed_import'], 'Nález nabízí převzetí podaného přiznání.');
        self::assertFalse($state['prefinalize_check']['can_finalize']);
        try {
            $this->returns->finalize($this->supplierId, self::YEAR, 'po', (int) $state['return']['row_version'], $this->userId);
            self::fail('Finalizace bez účetního období měla skončit chybou.');
        } catch (TaxReturnException $e) {
            self::assertSame('prefinalize_blocked', $e->errorCode);
            self::assertStringContainsString('neexistuje účetní období', $e->getMessage());
        }

        $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        $check = array_column($state['prefinalize_check']['checks'], null, 'key')['period_status'];
        self::assertNotSame(PreFinalizeCheckService::BLOCKING, $check['severity']);
        self::assertTrue($state['prefinalize_check']['can_finalize']);
        $final = $this->returns->finalize($this->supplierId, self::YEAR, 'po', (int) $state['return']['row_version'], $this->userId);
        self::assertSame('final', $final['return']['status']);
    }
}
