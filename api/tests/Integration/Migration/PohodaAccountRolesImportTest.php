<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Pohoda\PohodaExport;
use MyInvoice\Service\Migration\Pohoda\PohodaImporter;
use MyInvoice\Service\Migration\Shared\MigrationAccountRoleReconciler;
use MyInvoice\Tests\Fixtures\Pohoda\SyntheticPohodaExport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Krok osnovy převodu z POHODY posoudí role účtů ({@see MigrationAccountRoleReconciler}):
 * osnova zdroje vede pod 501.100 drobný majetek a pod 345.100 daň z nemovitostí.
 * Izolovaná firma, transakce s rollbackem.
 */
#[Group('integration')]
final class PohodaAccountRolesImportTest extends TestCase
{
    private Connection $db;
    private PohodaImporter $importer;
    private string $tmp = '';
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje - test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->importer = $container->get(PohodaImporter::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $this->userId = (int) ($this->db->pdo()->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pohoda_roles_' . bin2hex(random_bytes(5));
        mkdir($this->tmp, 0755, true);
        $this->db->pdo()->beginTransaction();
        $this->inTx = true;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmp);
        }
    }

    public function testChartStepReportsAndDisablesRolesWithForeignMeaning(): void
    {
        $supplierId = $this->supplier();
        $dir = SyntheticPohodaExport::write($this->tmp);
        $chart = $dir . '/02_uctova_osnova.xml';
        $content = (string) file_get_contents($chart);
        file_put_contents($chart, str_replace('</lst:listAccount>', (string) iconv('UTF-8', 'Windows-1250',
            '<lst:itemAccount id="501100" code="501100" name="Drobný hmotný majetek"/>'
            . '<lst:itemAccount id="345100" code="345100" name="Daň z nabytí nemovitých věcí"/>') . '</lst:listAccount>', $content));

        $protocol = $this->importer->run($supplierId, $this->userId, PohodaExport::open($dir), false);
        self::assertFalse($protocol->hasErrors(), (string) json_encode($protocol->toArray()['steps'], JSON_UNESCAPED_UNICODE));

        $roles = [];
        foreach ($protocol->toArray()['steps'] as $step) {
            foreach ($step['messages'] ?? [] as $message) {
                if ($message['code'] === MigrationAccountRoleReconciler::CODE) {
                    $roles[$message['context']['role']] = $message['context']['action'];
                }
            }
        }
        ksort($roles);
        self::assertSame(['fuel' => 'disabled', 'oss' => 'warned'], $roles);
        $stmt = $this->db->pdo()->prepare('SELECT fuel_account_code FROM accounting_supplier_settings WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        self::assertNull($stmt->fetchColumn(), 'PHM nesmí potichu jít na drobný majetek');
    }

    private function supplier(): int
    {
        $pdo = $this->db->pdo();
        $cz = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $czk = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRate = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0 || $cz === 0 || $czk === 0 || $vatRate === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, dic, is_vat_payer, default_currency_id, default_vat_rate_id, accounting_mode)
             VALUES (?, "Účetní 12", "Brno", "60200", ?, "prevod@example.invalid", ?, ?, 1, ?, ?, "tax_evidence")'
        )->execute([SyntheticPohodaExport::NAME, $cz, SyntheticPohodaExport::ICO, 'CZ' . SyntheticPohodaExport::ICO, $czk, $vatRate]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, 'CZK', 'CZK', 'Kč', 'Česká koruna', 'Czech Koruna', 2, 1, 1)"
        )->execute([$id]);
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $id]);
        return $id;
    }
}
