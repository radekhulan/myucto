<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Migration\Shared\FiledDppoImporter;
use MyInvoice\Service\Tax\Return\DppoReconciliationService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tax\Return\UnpaidLiabilityService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Období se daní konstantami roku prvního dne (§ 21 odst. 7 ZDP), i když nese jiné označení roku.
 * Období 10. 11. 2023 – 31. 12. 2024 má sazbu 19 %, ne 21 %.
 * Porovnání s podaným přiznáním, převzetí a posouzení aktuálnosti musí počítat jako přiznání.
 */
#[Group('integration')]
final class DppoPeriodConstantsTest extends TestCase
{
    private Connection $db;
    private \Psr\Container\ContainerInterface $container;
    private TaxReturnService $returns;
    private int $supplierId = 0;
    private int $periodId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->returns = $this->container->get(TaxReturnService::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM tax_constants WHERE year BETWEEN 2023 AND 2028');
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode)
            SELECT 'Prodloužené období s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'obdobi-dppo@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345679', 'CZ12345679', 'double_entry'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @return array<string,array{0:int,1:string,2:string,3:float}> označení, začátek, konec, daň ze základu 700 000 Kč */
    public static function periods(): array
    {
        return [
            'prodloužené' => [2024, '2023-11-10', '2024-12-31', 133000.0],
            'kalendářní' => [2024, '2024-01-01', '2024-12-31', 147000.0],
            'zkrácené první' => [2024, '2024-03-10', '2024-12-31', 147000.0],
            'zkrácené první 2023' => [2023, '2023-11-10', '2023-12-31', 133000.0],
        ];
    }

    #[DataProvider('periods')]
    public function testReconciliationUsesTheSameTaxAsTheReturn(int $year, string $from, string $to, float $tax): void
    {
        $xml = $this->filedXml($year, $from, $to, $tax);

        $result = $this->container->get(DppoReconciliationService::class)->reconcile($this->supplierId, $year, $xml);

        self::assertSame($tax, $this->row($result['diff'], 290)['our_value']);
        self::assertSame([], $this->mismatches($result['diff']));
    }

    #[DataProvider('periods')]
    public function testImportPreviewUsesTheSameTaxAsTheReturn(int $year, string $from, string $to, float $tax): void
    {
        $xml = $this->filedXml($year, $from, $to, $tax);

        $result = $this->container->get(FiledDppoImporter::class)->preview($this->supplierId, $xml, $year);

        self::assertSame($tax, $this->row($result['diff'], 290)['our_value']);
        self::assertSame([], $this->mismatches($result['diff']));
    }

    /**
     * Drobná změna VH, po které vyjde stejný zaokrouhlený základ, přiznání nezneplatní. Zaokrouhlení se bere z roku
     * prvního dne: přepsané zaokrouhlení pro rok označení nesmí z přiznání udělat zastaralé.
     */
    public function testSmallProfitChangeKeepsFinalReturnValidInProlongedPeriod(): void
    {
        $this->constants(2024, ['rounding_base_po' => 1]);
        $this->books(2024, '2023-11-10', '2024-12-31');
        $draft = $this->returns->getReturn($this->supplierId, 2024, 'po', $this->userId);
        $final = $this->returns->finalize($this->supplierId, 2024, 'po', (int) $draft['return']['row_version'], $this->userId);
        self::assertSame(133000.0, (float) $final['computed']['summary']['total_tax']);
        $this->db->pdo()->prepare('UPDATE income_tax_returns SET books_fingerprint = NULL WHERE supplier_id = ?')->execute([$this->supplierId]);

        $this->post('2024-11-20', '311', '602', 7.95);
        self::assertSame('vh_differs_tax_same', $this->booksReason());

        $this->post('2024-11-21', '311', '602', 50000);
        self::assertSame('vh_differs_tax_changed', $this->booksReason());
    }

    /** Lhůta nezaplacených dluhů platí podle znění účinného k prvnímu dni období. */
    public function testUnpaidLiabilityPeriodFollowsTheFirstDay(): void
    {
        $this->constants(2024, ['unpaid_liability_aging_months' => 12]);
        $this->books(2024, '2023-11-10', '2024-12-31');
        $service = $this->container->get(UnpaidLiabilityService::class);
        self::assertSame(30, $service->preview($this->supplierId, 2024, '2024-12-31')['aging_months']);
        $this->db->pdo()->prepare("UPDATE accounting_periods SET starts_on = '2024-01-01' WHERE id = ?")->execute([$this->periodId]);
        self::assertSame(12, $service->preview($this->supplierId, 2024, '2024-12-31')['aging_months']);
    }

    /** Zkrácené první období hospodářského roku má označení roku PŘED svým začátkem, sazbu ale roku prvního dne. */
    public function testShortFirstPeriodOfFiscalYearHasTheRateOfItsFirstDay(): void
    {
        $this->books(2023, '2024-03-01', '2024-07-31');
        $state = $this->returns->getReturn($this->supplierId, 2023, 'po', $this->userId);
        self::assertSame(147000.0, (float) $state['computed']['summary']['total_tax']);
        self::assertSame(2024, $state['constants_year']);
        // Návrh daně v uzávěrce vychází stejně jako přiznání.
        $preview = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class)->incomeTaxPreview($this->supplierId, $this->periodId);
        self::assertSame([147000.0, 0.21], [(float) $preview['suggested_amount'], $preview['rate_hint']]);
    }

    /** Daň i pravidla ztráty jsou z roku prvního dne, konstanty roku označení (2028) nejsou potřeba. */
    public function testConstantsOfTheLabelYearAreNotNeeded(): void
    {
        $this->books(2028, '2027-11-10', '2028-12-31');
        $state = $this->returns->getReturn($this->supplierId, 2028, 'po', $this->userId);
        self::assertSame(147000.0, (float) $state['computed']['summary']['total_tax']);
        self::assertArrayNotHasKey('loss_allocation_error', $state['podklady']);
        self::assertSame(2027, $state['constants_year']);
    }

    /** Přiznání finalizované dřívější sazbou zůstává, jak bylo podáno. */
    public function testFinalizedReturnKeepsItsTax(): void
    {
        $this->constants(2024, ['corporate_tax_rate' => 0.19]);
        $this->books(2023, '2024-03-01', '2024-07-31');
        $draft = $this->returns->getReturn($this->supplierId, 2023, 'po', $this->userId);
        $this->returns->finalize($this->supplierId, 2023, 'po', (int) $draft['return']['row_version'], $this->userId);
        $row = fn (): array => $this->db->pdo()->query('SELECT * FROM income_tax_returns WHERE supplier_id = ' . $this->supplierId)->fetch(\PDO::FETCH_ASSOC);
        $before = $row();
        $this->db->pdo()->exec('DELETE FROM tax_constants WHERE year = 2024');

        $state = $this->returns->getReturn($this->supplierId, 2023, 'po', $this->userId);

        self::assertSame('final', $state['return']['status']);
        self::assertSame(133000.0, (float) $state['computed']['summary']['total_tax']);
        self::assertSame($before, $row());
    }

    /** Rok konstant se od označení liší jen u prodlouženého a u zkráceného prvního období hospodářského roku. */
    public function testConstantsYearFollowsTheFirstDay(): void
    {
        $constants = new TaxConstantsRepository($this->db);
        $forPeriod = static fn (string $from, string $to, int $year): array => $constants->forTaxPeriod(['starts_on' => $from, 'ends_on' => $to], $year);

        self::assertSame($constants->forExactYear(2023), $forPeriod('2023-11-10', '2024-12-31', 2024));
        self::assertSame($constants->forExactYear(2024), $forPeriod('2024-01-01', '2024-12-31', 2024));
        self::assertSame($constants->forExactYear(2024), $forPeriod('2024-03-10', '2024-12-31', 2024));
        // Hospodářský rok má označení roku, ve kterém začíná.
        self::assertSame($constants->forExactYear(2023), $forPeriod('2023-07-01', '2024-06-30', 2023));
        self::assertSame($constants->forExactYear(2023), $forPeriod('2023-07-01', '2024-06-30', 2024));
        self::assertSame($constants->forExactYear(2024), $forPeriod('2024-03-01', '2024-07-31', 2023));
        self::assertSame($constants->forExactYear(2024), $constants->forTaxPeriod(null, 2024));
    }

    /** @param array<string,mixed> $override */
    private function constants(int $year, array $override): void
    {
        $this->db->pdo()->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?)')->execute([$year, json_encode(['year' => $year] + $override)]);
    }

    private function booksReason(): string
    {
        return $this->returns->getReturn($this->supplierId, 2024, 'po', $this->userId)['books_current_reason'];
    }

    /** XML přiznání s výnosem 1 000 000 Kč a nákladem 300 000 Kč, jak ho aplikace sama sestaví. */
    private function filedXml(int $year, string $from, string $to, float $tax): string
    {
        $this->books($year, $from, $to);
        $this->returns->getReturn($this->supplierId, $year, 'po', $this->userId);
        $xml = $this->returns->buildXml($this->supplierId, $year, 'po')['xml'];
        self::assertStringContainsString('kc_ii280_290="' . (int) $tax . '"', $xml);
        return $xml;
    }

    private function books(int $year, string $from, string $to): void
    {
        $this->periodId = (new AccountingPeriodRepository($this->db))->create($this->supplierId, $year, $from, $to);
        $this->post($to, '311', '602', 1000000);
        $this->post($to, '518', '321', 300000);
    }

    private function post(string $date, string $debit, string $credit, float $amount): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type) VALUES (?, ?, ?, NOW(), 'manual')")
            ->execute([$this->supplierId, $this->periodId, $date]);
        $entry = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount)
            SELECT ?, supplier_id, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        foreach ([[$debit, 'debit'], [$credit, 'credit']] as [$code, $side]) {
            $insert->execute([$entry, $side, $amount, $this->supplierId, $code]);
            self::assertSame(1, $insert->rowCount());
        }
    }

    /** @param array<string,mixed> $diff @return array<string,mixed> */
    private function row(array $diff, int $line): array
    {
        return array_column($diff['rows'], null, 'line')[$line];
    }

    /** @param array<string,mixed> $diff @return list<int> */
    private function mismatches(array $diff): array
    {
        return array_values(array_column(array_filter($diff['rows'], static fn (array $row): bool => !$row['match']), 'line'));
    }
}
