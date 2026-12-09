<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\InternalDocumentException;
use MyInvoice\Service\Accounting\Recurring\InternalDocumentScheduleService;
use MyInvoice\Service\Accounting\Recurring\RecurringEntryDetector;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Opakovaný interní doklad: termíny výskytů, idempotentní generování, rovnou zaúčtování
 * (i s chybou uloženou k plánu) a návrh opakování z ručních zápisů deníku.
 */
#[Group('integration')]
final class InternalDocumentScheduleTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const YEAR = 2094;

    private Connection $db;
    private PDO $pdo;
    private \Psr\Container\ContainerInterface $container;
    private InternalDocumentScheduleService $schedules;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('Test vyžaduje místní databázi.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        $this->userId = (int) ($this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        if ($source === 0) {
            $this->markTestSkipped('Chybí firma v testovací DB.');
        }
        $this->pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->periodId = (int) $this->container->get(AccountingPeriodRepository::class)
            ->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->schedules = $this->container->get(InternalDocumentScheduleService::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testOccurrenceDatesClampToMonthEndAndSkipDayBeforeStart(): void
    {
        self::assertSame('2094-02-28', InternalDocumentScheduleService::occurrenceDate('2094-01-15', 31, 1));
        self::assertSame('2094-04-30', InternalDocumentScheduleService::occurrenceDate('2094-01-15', 31, 3));
        self::assertSame('2095-01-10', InternalDocumentScheduleService::occurrenceDate('2094-01-15', 10, 12));
        // Den 10 je před začátkem 15. 1., první výskyt je až v únoru; den 20 ještě v lednu.
        self::assertSame(1, InternalDocumentScheduleService::firstIndex('2094-01-15', 10));
        self::assertSame(0, InternalDocumentScheduleService::firstIndex('2094-01-15', 20));
    }

    public function testGenerateCreatesDraftsOncePerOccurrenceWithPeriodTitle(): void
    {
        $schedule = $this->schedules->create($this->supplierId, [
            'template' => $this->template('Nájem kanceláře', 12000.0),
            'frequency' => 'monthly',
            'day_of_month' => 31,
            'starts_on' => self::YEAR . '-01-01',
            'ends_on' => self::YEAR . '-04-30',
            'mode' => 'draft',
        ], $this->userId ?: null);
        self::assertSame(self::YEAR . '-01-31', $schedule['next_on']);

        $first = $this->schedules->generate($this->supplierId, (int) $schedule['id'], self::YEAR . '-03-15', $this->userId ?: null);
        self::assertCount(2, $first['created_ids']);
        self::assertSame([], $first['posted_ids']);
        $again = $this->schedules->generate($this->supplierId, (int) $schedule['id'], self::YEAR . '-03-15', $this->userId ?: null);
        self::assertSame([], $again['created_ids'], 'Druhý běh do stejného data nic nevytvoří.');

        $rest = $this->schedules->generate($this->supplierId, (int) $schedule['id'], self::YEAR . '-12-31', $this->userId ?: null);
        self::assertCount(2, $rest['created_ids'], 'Konec opakování 30. 4. zastaví generování po dubnu.');

        $docs = $this->pdo->prepare("SELECT document_date, status FROM internal_documents WHERE supplier_id = ? ORDER BY document_date");
        $docs->execute([$this->supplierId]);
        $rows = $docs->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([self::YEAR . '-01-31', self::YEAR . '-02-28', self::YEAR . '-03-31', self::YEAR . '-04-30'],
            array_column($rows, 'document_date'));
        self::assertSame(['draft'], array_values(array_unique(array_column($rows, 'status'))));

        $detail = $this->schedules->get($this->supplierId, (int) $schedule['id']);
        self::assertTrue($detail['finished']);
        self::assertCount(4, $detail['occurrences']);
    }

    public function testPostModePostsDocumentsAndKeepsErrorOnSchedule(): void
    {
        $schedule = $this->schedules->create($this->supplierId, [
            'template' => $this->template('Úroky z úvěru', 850.5),
            'frequency' => 'quarterly',
            'day_of_month' => 31,
            'starts_on' => self::YEAR . '-10-01',
            'mode' => 'post',
        ], $this->userId ?: null);

        // Prosinec 2094 je v otevřeném období, leden 2095 v uzavřeném: koncept zůstane
        // a chyba se uloží k plánu místo toho, aby shodila celý běh.
        $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, ?, ?, ?, 'closed')")
            ->execute([$this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31']);
        $result = $this->schedules->generate($this->supplierId, (int) $schedule['id'], (self::YEAR + 1) . '-02-01', $this->userId ?: null);
        self::assertCount(2, $result['created_ids']);
        self::assertCount(1, $result['posted_ids']);
        self::assertNotSame([], $result['errors']);

        $entry = $this->pdo->prepare("SELECT COUNT(*) FROM internal_documents WHERE supplier_id = ? AND status = 'posted' AND journal_entry_id IS NOT NULL");
        $entry->execute([$this->supplierId]);
        self::assertSame(1, (int) $entry->fetchColumn());
        $detail = $this->schedules->get($this->supplierId, (int) $schedule['id']);
        self::assertNotNull($detail['last_error']);
    }

    public function testScheduleFromSourceDocumentCopiesLinesAndShiftsMonthInTitle(): void
    {
        $source = $this->container->get(\MyInvoice\Service\Accounting\InternalDocumentService::class)->create($this->supplierId, [
            'kind' => 'other',
            'title' => 'Nájem kanceláře 01/' . self::YEAR,
            'document_date' => self::YEAR . '-01-31',
            'entry_date' => self::YEAR . '-01-31',
        ] + $this->template('', 9000.0), $this->userId ?: null);

        $schedule = $this->schedules->create($this->supplierId, [
            'source_document_id' => (int) $source['id'],
            'title_sync_period' => true,
            'frequency' => 'monthly',
            'day_of_month' => 31,
            'starts_on' => self::YEAR . '-02-01',
            'mode' => 'draft',
        ], $this->userId ?: null);
        self::assertSame((int) $source['id'], $schedule['source_document_id']);
        self::assertSame(9000.0, (float) $schedule['amount']);
        self::assertSame('Nájem kanceláře 02/' . self::YEAR, $schedule['next_title']);

        $this->schedules->generate($this->supplierId, (int) $schedule['id'], self::YEAR . '-03-31', $this->userId ?: null);
        $titles = $this->pdo->prepare('SELECT title FROM internal_documents WHERE supplier_id = ? AND id <> ? ORDER BY document_date');
        $titles->execute([$this->supplierId, (int) $source['id']]);
        self::assertSame(['Nájem kanceláře 02/' . self::YEAR, 'Nájem kanceláře 03/' . self::YEAR], $titles->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testUnbalancedTemplateAndPausedScheduleAreRejected(): void
    {
        $template = $this->template('Nevyrovnaný', 100.0);
        $template['lines'][1]['amount'] = 90.0;
        try {
            $this->schedules->create($this->supplierId, [
                'template' => $template, 'frequency' => 'monthly', 'day_of_month' => 1, 'starts_on' => self::YEAR . '-01-01', 'mode' => 'draft',
            ], null);
            self::fail('Nevyrovnaná šablona projít nesmí.');
        } catch (InternalDocumentException $e) {
            self::assertSame(422, $e->httpStatus);
        }

        $schedule = $this->schedules->create($this->supplierId, [
            'template' => $this->template('Pauza', 100.0), 'frequency' => 'yearly', 'day_of_month' => 1, 'starts_on' => self::YEAR . '-01-01', 'mode' => 'draft',
        ], null);
        $this->schedules->update($this->supplierId, (int) $schedule['id'], ['status' => 'paused']);
        $this->expectException(InternalDocumentException::class);
        $this->schedules->generate($this->supplierId, (int) $schedule['id'], self::YEAR . '-12-31', null);
    }

    public function testDetectorOffersMonthlyManualEntriesAndSkipsExcludedAccounts(): void
    {
        foreach (['05', '06', '07', '08'] as $month) {
            $this->manualEntry(self::YEAR . "-{$month}-01", "Nájem kancelář {$month}/" . self::YEAR, [['518', 'debit', 15000.0], ['321', 'credit', 15000.0]]);
            // Samovyměření DPH se opakuje taky, ale opakovaný doklad z něj být nesmí.
            $this->manualEntry(self::YEAR . "-{$month}-15", "Přiznání DPH FP č. {$month}", [['343', 'debit', 210.0], ['343', 'credit', 210.0]]);
        }
        // Jen dva měsíce po sobě nestačí.
        foreach (['07', '08'] as $month) {
            $this->manualEntry(self::YEAR . "-{$month}-20", 'Pokuta parkování', [['545', 'debit', 500.0], ['321', 'credit', 500.0]]);
        }

        $detector = new RecurringEntryDetector($this->db);
        $candidates = $detector->detect($this->supplierId, self::YEAR . '-08-31');
        self::assertCount(1, $candidates);
        self::assertSame(4, $candidates[0]['run']);
        self::assertSame(1, $candidates[0]['day_of_month']);
        self::assertSame(15000.0, $candidates[0]['last_amount']);
        $accounts = array_map(
            static fn (array $a): string => ($a['side'] === 'debit' ? 'D' : 'C') . substr($a['account_code'], 0, 3), $candidates[0]['accounts']);
        sort($accounts);
        self::assertSame(['C321', 'D518'], $accounts);

        // Plán se stejnými účty návrh schová; odmítnutí taky.
        $schedule = $this->schedules->create($this->supplierId, [
            'template' => $this->template('Nájem', 15000.0), 'frequency' => 'monthly', 'day_of_month' => 1, 'starts_on' => self::YEAR . '-09-01', 'mode' => 'draft',
        ], null);
        self::assertSame([], $detector->detect($this->supplierId, self::YEAR . '-08-31'));
        $this->schedules->delete($this->supplierId, (int) $schedule['id']);
        self::assertCount(1, $detector->detect($this->supplierId, self::YEAR . '-08-31'));
        $detector->dismiss($this->supplierId, $candidates[0]['signature'], $this->userId ?: null);
        self::assertSame([], $detector->detect($this->supplierId, self::YEAR . '-08-31'));
    }

    /** @return array<string,mixed> */
    private function template(string $title, float $amount): array
    {
        return [
            'kind' => 'other',
            'title' => $title,
            'lines' => [
                ['account_code' => $this->code('518'), 'side' => 'debit', 'amount' => $amount],
                ['account_code' => $this->code('321'), 'side' => 'credit', 'amount' => $amount],
            ],
        ];
    }

    /** Nejkratší účet osnovy s danou předponou (seeder zakládá syntetiku i analytiky). */
    private function code(string $prefix): string
    {
        $stmt = $this->pdo->prepare("SELECT account_code FROM chart_of_accounts WHERE supplier_id = ? AND account_code LIKE ? ORDER BY LENGTH(account_code) DESC, account_code LIMIT 1");
        $stmt->execute([$this->supplierId, $prefix . '%']);
        $code = $stmt->fetchColumn();
        self::assertIsString($code, "Osnova nemá účet {$prefix}.");
        return $code;
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    private function manualEntry(string $date, string $description, array $lines): int
    {
        $this->pdo->prepare(
            "INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, description, source_type, posted_at)
             VALUES (?, ?, ?, ?, ?, 'manual', NOW())"
        )->execute([$this->supplierId, $this->periodId, $date, 'ID' . str_replace('-', '', $date), $description]);
        $entryId = (int) $this->pdo->lastInsertId();
        $ins = $this->pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, line_no) VALUES (?, ?, ?, ?, ?, ?)');
        $account = $this->pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        foreach ($lines as $n => [$prefix, $side, $amount]) {
            $account->execute([$this->supplierId, $this->code($prefix)]);
            $ins->execute([$entryId, $this->supplierId, (int) $account->fetchColumn(), $side, $amount, $n + 1]);
        }
        return $entryId;
    }
}
