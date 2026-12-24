<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\Return\TaxConstants;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Skript tax-return-import.php řadí podání podle účetních období firmy a odmítnuté podání nezastaví ostatní. */
#[Group('integration')]
final class TaxReturnImportCliTest extends TestCase
{
    private Connection $db;
    private int $supplierId = 0;
    private string $dir = '';

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $pdo = $this->db->pdo();
        // Podproces má vlastní spojení, data proto musí být potvrzená; uklízí tearDown().
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode)
            SELECT 'Skriptová s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'skript-dppo@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345679', 'CZ12345679', 'double_entry'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $periods = $container->get(AccountingPeriodRepository::class);
        $periods->create($this->supplierId, 2024, '2024-07-01', '2025-06-30');
        $periods->create($this->supplierId, 2025, '2025-07-01', '2025-12-31');
        $this->dir = sys_get_temp_dir() . '/dppo-cli-' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0755, true);
        $this->file('a-hospodarsky.xml', '01.07.2024', '30.06.2025');
        $this->file('b-zkracene.xml', '01.07.2025', '31.12.2025');
        $this->file('c-odmitnute.xml', '01.01.2025', '31.12.2025');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if ($this->dir !== '') {
            rmdir($this->dir);
        }
        if ($this->supplierId > 0) {
            foreach (['accounting_periods', 'chart_of_accounts', 'supplier'] as $table) {
                $this->db->pdo()->exec("DELETE FROM {$table} WHERE " . ($table === 'supplier' ? 'id' : 'supplier_id') . " = {$this->supplierId}");
            }
        }
    }

    public function testFilingsAreSortedByAccountingPeriodAndRefusedOneIsReported(): void
    {
        $report = $this->report();

        self::assertSame([[2024, 'a-hospodarsky.xml'], [2025, 'b-zkracene.xml']],
            array_map(static fn (array $y): array => [$y['year'], basename($y['file'])], $report['years']));
        self::assertSame(['c-odmitnute.xml'], array_map(static fn (array $s): string => basename($s['file']), $report['skipped']));
        self::assertStringEndsWith('1. 1. 2025 – 31. 12. 2025 / 1. 7. 2024 – 30. 6. 2025, 1. 7. 2025 – 31. 12. 2025', $report['skipped'][0]['reason']);
    }

    public function testYearOptionMeansTheYearOfTheAccountingPeriod(): void
    {
        self::assertSame([2024], array_column($this->report('--year=2024')['years'], 'year'));
    }

    /** @return array<string,mixed> */
    private function report(string ...$options): array
    {
        $root = dirname(__DIR__, 5);
        $dbName = (string) $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn();
        self::assertStringContainsString('_test', $dbName, 'Podproces nesmí sáhnout na pracovní databázi.');
        $process = proc_open([PHP_BINARY, $root . '/api/bin/tax-return-import.php', '--supplier-id=' . $this->supplierId, '--filed=' . $this->dir, '--dry-run', '--json', ...$options],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['MYINVOICE_DB_NAME' => $dbName] + getenv(), ['bypass_shell' => true]);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        array_map('fclose', $pipes);
        self::assertSame(0, proc_close($process), $out . $error);

        return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    }

    private function file(string $name, string $from, string $to): void
    {
        $calc = (new DppoReturnCalculator())->compute(['vh' => 10_000], [], TaxConstants::forYear(2024));
        $xml = (new DppoXmlBuilder())->build([
            'company_name' => 'Skriptová s.r.o.', 'street' => 'Zkušební 1', 'city' => 'Vzorov', 'zip' => '10000',
            'country_iso2' => 'CZ', 'ic' => '12345679', 'dic' => 'CZ12345679', 'taxpayer_type' => 'po', 'financial_office_code' => '451',
        ], 2024, $calc)['xml'];
        file_put_contents($this->dir . '/' . $name, str_replace(['01.01.2024', '31.12.2024'], [$from, $to], $xml));
    }
}
