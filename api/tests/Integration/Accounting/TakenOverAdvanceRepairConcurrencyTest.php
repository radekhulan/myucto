<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\PaidWithoutPaymentRepair;
use MyInvoice\Service\PurchaseInvoice\TakenOverAdvanceRepair;
use MyInvoice\Tests\Support\OwnedSandboxDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oprava převzatých faktur s odpočtem zálohy podruhé a souběžná práce uživatele: druhé spojení
 * commituje, proto vlastní kopie testovací DB.
 */
#[Group('integration')]
final class TakenOverAdvanceRepairConcurrencyTest extends TestCase
{
    use OwnedSandboxDatabase;

    private const SANDBOX = 'adv_repair_lock';
    private const YEAR = 2099;

    public function testRepairWaitsForUserChangeAndRetriesAfterDeadlock(): void
    {
        $db = self::sandboxConnection(self::SANDBOX);
        $container = Bootstrap::buildContainer();
        $container->set(Config::class, self::sandboxConfig(self::SANDBOX));
        $container->set(Connection::class, $db);
        $pdo = $db->pdo();
        try {
            [$supplier, $final, $other] = $this->fixture($db, $container);
            $repair = $container->get(TakenOverAdvanceRepair::class);
            $candidate = $repair->run($supplier, false)[0];
            self::assertSame($final, $candidate['final_id']);
            $header = static fn (): array => array_map(strval(...), $pdo->query("SELECT advance_purchase_invoice_id, advance_paid_amount FROM purchase_invoices WHERE id = {$final}")->fetch(\PDO::FETCH_NUM));

            // Uživatel fakturu přepojuje na jinou zálohu se stejnou částkou, oprava čeká na jeho zámek.
            $skipped = $this->whileLocked("UPDATE purchase_invoices SET advance_purchase_invoice_id = {$other} WHERE id = {$final}",
                static fn (): bool => $repair->repair($candidate));
            self::assertFalse($skipped);
            self::assertSame([(string) $other, '1210.00'], $header());

            // Databáze první pokus odvolá, druhý projde celý.
            $logger = new class ($db) extends ActivityLogger {
                public int $calls = 0;

                public function log(string $action, ?int $userId = null, ?string $entityType = null, ?int $entityId = null, ?array $payload = null,
                    ?string $ip = null, ?string $userAgent = null, ?int $supplierId = null): void
                {
                    if (++$this->calls === 1) {
                        $deadlock = new \PDOException('Deadlock');
                        $deadlock->errorInfo = ['40001', 1213, 'Deadlock'];
                        throw $deadlock;
                    }
                    parent::log($action, $userId, $entityType, $entityId, $payload, $ip, $userAgent, $supplierId);
                }
            };
            $rows = (new TakenOverAdvanceRepair($db, $container->get(PaidWithoutPaymentRepair::class), $logger))->run($supplier, true);
            self::assertSame([[$final], 2], [array_column($rows, 'final_id'), $logger->calls]);
            self::assertSame([(string) $other, '0.00'], $header());
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $db->close();
        }
    }

    /** Spustí operaci ve chvíli, kdy jiné spojení drží zámek nepotvrzené změny. */
    private function whileLocked(string $sql, callable $operation): bool
    {
        $ready = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'adv-repair-' . bin2hex(random_bytes(4));
        $config = self::sandboxConfig(self::SANDBOX);
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/LockedUpdateWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv() + [
                'LOCK_WORKER_HOST' => (string) $config->get('db.host'), 'LOCK_WORKER_PORT' => (string) $config->get('db.port', 3306),
                'LOCK_WORKER_DB' => (string) $config->get('db.name'), 'LOCK_WORKER_USER' => (string) $config->get('db.user'),
                'LOCK_WORKER_PASS' => (string) $config->get('db.pass', ''), 'LOCK_WORKER_SQL' => $sql, 'LOCK_WORKER_READY' => $ready,
            ]);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            for ($deadline = microtime(true) + 20; !is_file($ready) && microtime(true) < $deadline; clearstatcache(true, $ready)) {
                usleep(50000);
            }
            self::assertFileExists($ready, 'Souběžná změna nezamkla fakturu.');
            return $operation();
        } finally {
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            @unlink($ready);
            self::assertSame(0, $exit, $stderr);
        }
    }

    /** @return array{0:int, 1:int, 2:int} firma, poškozená faktura, jiná uhrazená záloha */
    private function fixture(Connection $db, \Psr\Container\ContainerInterface $container): array
    {
        $pdo = $db->pdo();
        $supplier = (int) $pdo->query("SELECT id FROM supplier WHERE accounting_mode = 'double_entry' ORDER BY id LIMIT 1")->fetchColumn();
        $currency = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $user = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        if ($supplier === 0 || $currency === 0 || $country === 0 || $user === 0) {
            self::markTestSkipped('Chybí základní data (firma v podvojném účetnictví, měna, země, uživatel).');
        }
        $pdo->beginTransaction();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $periods = $container->get(AccountingPeriodRepository::class);
        $period = $periods->findByYear($supplier, self::YEAR)['id'] ?? $periods->create($supplier, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $pdo->prepare('INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Syntetický dodavatel opravy", "Test 1", "Praha", "11000", ?, "t@example.com", "cs", ?, 0, 1)')->execute([$supplier, $country, $currency]);
        $vendor = (int) $pdo->lastInsertId();
        $date = self::YEAR . '-06-10';
        $document = static function (string $number, string $kind, ?int $advance, float $paid) use ($pdo, $supplier, $vendor, $currency, $user, $date): int {
            $pdo->prepare('INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, varsymbol, vendor_snapshot, document_kind, vat_deduction, issue_date, tax_date,
                    due_date, received_at, currency_id, reverse_charge, is_fixed_asset, total_without_vat, total_vat, total_with_vat, status, paid_at, created_by,
                    advance_purchase_invoice_id, advance_paid_amount, advance_paid_amount_source)
                 VALUES (?, ?, ?, ?, "{}", ?, "full", ?, ?, ?, ?, ?, 0, 0, 1210, 0, 1210, "paid", ?, ?, ?, ?, IF(? > 0, "linked", NULL))')
                ->execute([$supplier, $vendor, $number, $number, $kind, $date, $date, $date, $date, $currency, $date, $user, $advance, $paid, $paid]);
            return (int) $pdo->lastInsertId();
        };
        $advance = $document('ZF-OPRAVA-A', 'advance', null, 0);
        $other = $document('ZF-OPRAVA-B', 'advance', null, 0);
        $final = $document('FA-OPRAVA', 'invoice', $advance, 1210);
        $map = $container->get(ChartOfAccountsRepository::class)->codeToIdMap($supplier);
        $entry = $container->get(JournalEntryRepository::class)->insert([
            'supplier_id' => $supplier, 'period_id' => (int) $period, 'entry_date' => $date, 'document_no' => 'OPRAVA', 'description' => 'Převzatý zápis',
            'source_type' => 'purchase_invoice', 'source_id' => $final, 'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $user,
        ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2]],
            [['518', 'debit', 2210.0], ['321', 'credit', 1210.0], ['314', 'credit', 1000.0]]));
        $pdo->prepare("INSERT INTO money_s3_import_map (supplier_id, kind, money_key, target_id) VALUES (?, 'journal_entry', 'synth|oprava', ?)")->execute([$supplier, $entry]);
        $pdo->commit();
        return [$supplier, $final, $other];
    }
}
