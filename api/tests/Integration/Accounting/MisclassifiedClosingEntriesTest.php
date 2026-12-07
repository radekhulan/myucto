<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\MisclassifiedClosingEntries;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Tax\Return\DppoBooksFingerprint;
use MyInvoice\Service\Tax\Return\PreFinalizeCheckService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Uzávěrka původního systému převedená jako ruční zápis (převod 5xx/6xx na 710 a VH na 702):
 * VH pro DPPO vyšel 0 bez varování. Kontrola ji najde (DPPO blokuje, uzávěrka hlásí nález)
 * a přeznačení na převzatou uzávěrku vrátí skutečný VH; přeznačení jde vrátit zpět.
 */
#[Group('integration')]
final class MisclassifiedClosingEntriesTest extends TestCase
{
    private const YEAR = 2095;

    private Connection $db;
    private MisclassifiedClosingEntries $service;
    private \Psr\Container\ContainerInterface $container;
    private int $supplierId = 0;
    private int $periodId = 0;
    /** @var array<string,int> */
    private array $accounts = [];
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje - test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->service = new MisclassifiedClosingEntries($this->db, $this->container->get(ActivityLogger::class));
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($czId === 0 || $currencyId === 0 || $vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare(
            "INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, taxpayer_type, is_vat_payer, vat_period, accounting_mode)
             VALUES ('Převzatá uzávěrka a.s.', 'Testovací 1', 'Praha', '11000', ?, 'uzaverka@example.com', ?, ?, 'po', 0, 'quarterly', 'double_entry')"
        )->execute([$czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, ?, ?, ?, 'open')"
        )->execute([$this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31']);
        $this->periodId = (int) $pdo->lastInsertId();
        foreach ([
            '311' => 'asset', '321' => 'liability', '411' => 'equity', '518' => 'expense', '602' => 'revenue',
            '701' => 'closing', '702' => 'closing', '710' => 'closing',
        ] as $code => $type) {
            $pdo->prepare(
                "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, tax_deductibility) VALUES (?, ?, ?, ?, 'deductible')"
            )->execute([$this->supplierId, (string) $code, 'Účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testManualClosingZeroesDppoProfitUntilRelabelledAndRelabelCanBeReverted(): void
    {
        $this->entry('06-15', [['311', 'debit', 10000.0], ['602', 'credit', 10000.0]]);
        $this->entry('06-20', [['518', 'debit', 4000.0], ['321', 'credit', 4000.0]]);
        $closing = $this->entry('12-31', [
            ['710', 'debit', 4000.0], ['518', 'credit', 4000.0],
            ['602', 'debit', 10000.0], ['710', 'credit', 10000.0],
            ['710', 'debit', 6000.0], ['702', 'credit', 6000.0],
        ], 'ZAV - Převod nákladů a výnosů -> 710, VH -> 702');

        $fingerprint = new DppoBooksFingerprint($this->db);
        self::assertSame(0.0, $fingerprint->profitBeforeTax($this->supplierId, self::YEAR . '-01-01', self::YEAR . '-12-31'));

        $period = $this->period();
        $check = $this->service->check($this->supplierId, $period);
        self::assertFalse($check['ok']);
        self::assertTrue($check['blocking']);
        self::assertSame([$closing], $check['value']['relabel_ids']);
        self::assertSame($closing, $check['value']['items'][0]['doc_id']);
        self::assertSame(20000.0, $check['value']['items'][0]['amount']);

        $dppo = $this->container->get(PreFinalizeCheckService::class)->run($this->supplierId, self::YEAR, 'po', [], [
            'result' => ['summary' => ['total_tax' => 0.0, 'vh' => 0.0]],
            'podklady' => ['vh' => 0.0, 'accounting_mode' => 'double_entry'],
            'warnings' => [],
        ]);
        $byKey = array_column($dppo['checks'], null, 'key');
        self::assertSame(PreFinalizeCheckService::BLOCKING, $byKey[MisclassifiedClosingEntries::CHECK_KEY]['severity']);
        self::assertFalse($byKey[MisclassifiedClosingEntries::CHECK_KEY]['ok']);
        self::assertFalse($dppo['can_finalize']);

        $closingChecks = $this->container->get(ClosingService::class)->checkFindings($this->supplierId, $this->periodId, MisclassifiedClosingEntries::CHECK_KEY);
        self::assertFalse($closingChecks['ok']);
        self::assertSame('warning', $closingChecks['severity']);

        $this->service->relabel($this->supplierId, $this->periodId, [$closing], 'Uzávěrka převzatá z POHODY', false, ['user_id' => null]);
        self::assertSame(6000.0, $fingerprint->profitBeforeTax($this->supplierId, self::YEAR . '-01-01', self::YEAR . '-12-31'));
        self::assertTrue($this->service->check($this->supplierId, $this->period())['ok']);
        self::assertSame([$closing], (new ClosingRepository($this->db))->takenOverClosingEntryIds($this->supplierId, $this->periodId));
        self::assertSame(1, $this->audits('accounting.taken_over_closing_marked'));
        self::assertSame([$closing], $this->service->relabeledEntryIds($this->supplierId, $this->periodId));
        self::assertSame([$closing], $this->container->get(ClosingService::class)->state($this->supplierId, $this->periodId)['relabeled_closing_entry_ids']);

        $this->service->relabel($this->supplierId, $this->periodId, [$closing], 'Omylem přeznačeno', true, ['user_id' => null]);
        self::assertSame(0.0, $fingerprint->profitBeforeTax($this->supplierId, self::YEAR . '-01-01', self::YEAR . '-12-31'));
        self::assertFalse($this->service->check($this->supplierId, $this->period())['ok']);
        self::assertSame(1, $this->audits('accounting.taken_over_closing_reverted'));
    }

    public function testOpeningOnlyManualEntryIsReportedButNotRelabelable(): void
    {
        $opening = $this->entry('01-01', [['311', 'debit', 500.0], ['701', 'credit', 500.0], ['701', 'debit', 500.0], ['411', 'credit', 500.0]]);
        $check = $this->service->check($this->supplierId, $this->period());
        self::assertFalse($check['ok']);
        self::assertFalse($check['blocking']);
        self::assertSame('opening', $check['value']['items'][0]['kind']);
        self::assertSame([], $check['value']['relabel_ids']);

        $this->expectRelabelError('entries_not_relabelable', [$opening], 'Důvod', false);
    }

    public function testRevertTouchesOnlyEntriesRelabelledByTheAction(): void
    {
        $imported = $this->entry('12-31', [['602', 'debit', 100.0], ['710', 'credit', 100.0]]);
        $this->db->pdo()->prepare("UPDATE journal_entries SET source_type = 'closing' WHERE id = ?")->execute([$imported]);
        self::assertSame([], $this->service->relabeledEntryIds($this->supplierId, $this->periodId));
        $this->expectRelabelError('entries_not_relabelable', [$imported], 'Důvod', true);
    }

    public function testClosedPeriodAndMissingReasonAreRefused(): void
    {
        $closing = $this->entry('12-31', [['602', 'debit', 100.0], ['710', 'credit', 100.0]]);
        $this->expectRelabelError('validation_failed', [$closing], '  ', false);
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$this->periodId]);
        $this->expectRelabelError('period_closed', [$closing], 'Důvod', false);
    }

    /** @param list<int> $ids */
    private function expectRelabelError(string $code, array $ids, string $reason, bool $revert): void
    {
        try {
            $this->service->relabel($this->supplierId, $this->periodId, $ids, $reason, $revert, ['user_id' => null]);
            self::fail('Očekávána chyba ' . $code);
        } catch (ClosingException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    /** @return array<string,mixed> */
    private function period(): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM accounting_periods WHERE id = ?');
        $stmt->execute([$this->periodId]);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function audits(string $action): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM activity_log WHERE supplier_id = ? AND action = ? AND entity_type = 'accounting_period' AND entity_id = ?");
        $stmt->execute([$this->supplierId, $action, $this->periodId]);
        return (int) $stmt->fetchColumn();
    }

    /** @param list<array{0:string,1:string,2:float}> $lines [účet, strana, částka] */
    private function entry(string $day, array $lines, string $description = 'Zápis'): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, description, source_type, posted_at)
             VALUES (?, ?, ?, ?, ?, 'manual', NOW())"
        )->execute([$this->supplierId, $this->periodId, self::YEAR . '-' . $day, 'ID' . str_replace('-', '', $day), $description]);
        $entryId = (int) $pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, line_no) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($lines as $n => [$code, $side, $amount]) {
            $ins->execute([$entryId, $this->supplierId, $this->accounts[$code], $side, $amount, $n + 1]);
        }
        return $entryId;
    }
}
