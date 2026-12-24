<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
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
        $this->file('c-odmitnute.xml', '01.10.2024', '30.09.2025');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
        if ($this->supplierId > 0) {
            foreach (['income_tax_returns', 'accounting_periods', 'chart_of_accounts', 'supplier'] as $table) {
                $this->db->pdo()->exec("DELETE FROM {$table} WHERE " . ($table === 'supplier' ? 'id' : 'supplier_id') . " = {$this->supplierId}");
            }
        }
    }

    public function testFilingsAreSortedByAccountingPeriodAndRefusedOneIsReported(): void
    {
        $report = $this->report('--dry-run');

        self::assertSame([[2024, 'a-hospodarsky.xml'], [2025, 'b-zkracene.xml']],
            array_map(static fn (array $y): array => [$y['year'], basename($y['file'])], $report['years']));
        self::assertSame(['c-odmitnute.xml'], array_map(static fn (array $s): string => basename($s['file']), $report['skipped']));
        self::assertStringEndsWith('1. 10. 2024 – 30. 9. 2025 / 1. 7. 2024 – 30. 6. 2025, 1. 7. 2025 – 31. 12. 2025', $report['skipped'][0]['reason']);
    }

    public function testJsonReportWhenNoPeriodCanBeTakenOver(): void
    {
        unlink($this->dir . '/a-hospodarsky.xml');
        unlink($this->dir . '/b-zkracene.xml');
        $report = $this->report('--dry-run');
        self::assertSame([], $report['years']);
        self::assertSame('c-odmitnute.xml', basename($report['skipped'][0]['file']));
    }

    public function testYearOptionMeansTheYearOfTheAccountingPeriod(): void
    {
        [$code, $out] = $this->runScript('--dry-run', '--json', '--year=2024');
        self::assertSame(0, $code, $out);
        self::assertSame([2024], array_column(json_decode($out, true, 512, JSON_THROW_ON_ERROR)['years'], 'year'));
    }

    /** Rok s finálním přiznáním se přeskočí a další rok se převezme. */
    public function testRefusedYearDoesNotStopTheNextOne(): void
    {
        self::assertSame(['created', 'created'], array_column($this->report('--no-losses')['years'], 'status'));
        $this->db->pdo()->exec("UPDATE income_tax_returns SET status = 'final' WHERE supplier_id = {$this->supplierId} AND year = 2024");
        $this->db->pdo()->exec("DELETE FROM income_tax_returns WHERE supplier_id = {$this->supplierId} AND year = 2025");

        $report = $this->report('--no-losses');

        self::assertSame([[2025, 'created']], array_map(static fn (array $y): array => [$y['year'], $y['status']], $report['years']));
        self::assertStringContainsString('je finální', implode(' ', array_column($report['skipped'], 'reason')));

        [$code, $out] = $this->runScript('--dry-run', '--year=2024');
        self::assertSame(2, $code, 'Náhled finálního roku končí stejným kódem jako převzetí. ' . $out);
    }

    /** Jiný formulář v adresáři skript vypíše, převzetí tím ale neselže. */
    public function testOtherFormIsListedWithoutChangingTheExitCode(): void
    {
        unlink($this->dir . '/c-odmitnute.xml');
        file_put_contents($this->dir . '/dph.xml', '<Pisemnost><DPHDP3/></Pisemnost>');

        [$code, $out] = $this->runScript('--dry-run', '--json');

        self::assertSame(0, $code, $out);
        $report = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([2024, 2025], array_column($report['years'], 'year'));
        self::assertSame(['dph.xml'], array_map(static fn (array $s): string => basename($s['file']), $report['skipped']));
    }

    /** Opravné přiznání, které nejde přečíst, nesmí skript nahradit starším řádným. */
    public function testUnreadableNewerFilingBlocksTheOlderOne(): void
    {
        $xml = (string) file_get_contents($this->dir . '/b-zkracene.xml');
        $broken = (string) preg_replace('#<VetaO\b[^>]*/>#', '', str_replace('dapdpp_forma="B"', 'dapdpp_forma="O"', $xml), -1, $count);
        self::assertSame(1, $count);
        file_put_contents($this->dir . '/d-opravne.xml', $broken);

        $report = $this->report('--dry-run');

        self::assertSame([2024], array_column($report['years'], 'year'));
        self::assertContains('d-opravne.xml', array_map(static fn (array $s): string => basename($s['file']), $report['skipped']));
    }

    /** Textový výstup: upozornění na jiný začátek i důvod, proč není co převzít. */
    public function testPlainOutputShowsNoticeAndReasons(): void
    {
        $this->db->pdo()->exec("DELETE FROM accounting_periods WHERE supplier_id = {$this->supplierId} AND fiscal_year = 2024");
        $this->db->pdo()->exec("UPDATE accounting_periods SET starts_on = '2025-01-01' WHERE supplier_id = {$this->supplierId}");
        unlink($this->dir . '/a-hospodarsky.xml');
        unlink($this->dir . '/c-odmitnute.xml');
        [$code, $out] = $this->runScript('--dry-run');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('1. 7. 2025 – 31. 12. 2025 / 1. 1. 2025 – 31. 12. 2025', $out);

        $this->db->pdo()->exec("UPDATE accounting_periods SET ends_on = '2025-11-30' WHERE supplier_id = {$this->supplierId}");
        [$code, $out] = $this->runScript('--dry-run');
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('b-zkracene.xml: ', $out);
        self::assertStringContainsString('1. 7. 2025 – 31. 12. 2025 / 1. 1. 2025 – 30. 11. 2025', $out);
    }

    /** @return array<string,mixed> výstup --json; odmítnuté podání c-odmitnute.xml dává kód 2 */
    private function report(string ...$options): array
    {
        [$code, $out] = $this->runScript('--json', ...$options);
        self::assertSame(2, $code, $out);

        return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{0:int,1:string} návratový kód a výstup */
    private function runScript(string ...$options): array
    {
        $root = dirname(__DIR__, 5);
        $dbName = (string) $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn();
        self::assertStringContainsString('_test', $dbName, 'Podproces nesmí sáhnout na pracovní databázi.');
        $process = proc_open([PHP_BINARY, $root . '/api/bin/tax-return-import.php', '--supplier-id=' . $this->supplierId, '--filed=' . $this->dir, ...$options],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['MYINVOICE_DB_NAME' => $dbName] + getenv(), ['bypass_shell' => true]);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $out .= (string) stream_get_contents($pipes[2]);
        array_map('fclose', $pipes);

        return [proc_close($process), $out];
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
