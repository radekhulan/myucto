<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Pair;

use MyInvoice\Action\Accounting\EntryFormAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\Accounting\Pair\JournalPairConversionJob;
use MyInvoice\Service\Accounting\Pair\JournalPairConversionService;
use MyInvoice\Service\ActivityLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class ScheduledConversionTest extends TestCase
{
    use PairConversionFixture;

    private JournalPairConversionService $service;
    private EntryFormAction $action;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->service = new JournalPairConversionService($this->db, $this->container->get(ActivityLogger::class), static fn (): ?string => null);
        $this->action = new EntryFormAction($this->container->get(EntryFormService::class), $this->service, $this->db);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
    }

    public function testFutureSwitchConvertsAlreadyPostedEntriesAndSkipsDraftsAndEarlierDates(): void
    {
        $earlier = $this->invoiceOneToMany('2098-01-01');
        $inside = $this->invoiceOneToMany('2098-02-01');
        $ambiguous = $this->manyToMany('2098-02-02');
        $draft = $this->entry('2098-03-01', [['518', 'debit', '10.00'], ['221', 'credit', '10.00']], posted: false);

        $saved = $this->schedule('2098-01-02', 'single');
        $runId = $saved['conversion']['run_id'];
        $run = $this->service->run($this->supplierId, $runId);
        self::assertSame('2098-01-02', $run['date_from']);
        self::assertSame('2098-02-02', $run['date_to']);
        self::assertSame('composite', $saved['entry_form']);
        self::assertSame('2098-01-02', $saved['history'][0]['valid_from']);

        $this->container->get(JournalPairConversionJob::class)->run($runId);
        self::assertSame(1, $this->service->run($this->supplierId, $runId)['counts']['converted']);
        self::assertSame([1, 1, 2, 2], $this->sortedPairs($inside));
        self::assertSame([null, null, null], array_column($this->lines($earlier), 'pair_no'));
        self::assertSame([null, null], array_column($this->lines($draft), 'pair_no'));
        self::assertSame('composite_mn', $this->assessment($ambiguous)['status']);
    }

    public function testFutureSwitchWithoutPostedEntriesDoesNotQueueAConversion(): void
    {
        $this->entry('2098-02-01', [['518', 'debit', '10.00'], ['221', 'credit', '10.00']], posted: false);

        $saved = $this->schedule('2098-01-02', 'single');
        self::assertNull($saved['conversion']);
        self::assertSame([], $this->service->runs($this->supplierId));
        self::assertSame('2098-01-02', $saved['history'][0]['valid_from']);
    }

    public function testAutomaticConversionDoesNotDiscardAQueuedManualRun(): void
    {
        $id = $this->invoiceOneToMany('2098-02-01');
        $manual = $this->service->apply($this->supplierId, '2098-01-01', '2098-03-01', $this->actorId);
        $automatic = $this->schedule('2098-01-02', 'single')['conversion']['run_id'];
        self::assertNotSame($manual, $automatic);
        self::assertSame('queued', $this->service->run($this->supplierId, $manual)['status']);

        $job = $this->container->get(JournalPairConversionJob::class);
        $job->run($automatic);
        $job->run($manual);

        self::assertSame([1, 1, 2, 2], $this->sortedPairs($id));
        self::assertSame(1, $this->service->run($this->supplierId, $automatic)['counts']['converted']);
        self::assertSame(0, $this->service->run($this->supplierId, $manual)['counts']['converted']);
        self::assertSame(1, $this->service->run($this->supplierId, $manual)['counts']['paired']);
    }

    public function testScheduledRunStopsAtItsOwnFormBoundaryWhenHistoryChangesDuringTheBatch(): void
    {
        $inside = $this->invoiceOneToMany('2098-02-01');
        $afterComposite = $this->manyToMany('2098-05-01');
        $afterLaterSingle = $this->invoiceOneToMany('2098-08-01');
        $firstRun = $this->schedule('2098-01-02', 'single')['conversion']['run_id'];
        $laterRun = null;
        $logger = $this->createMock(ActivityLogger::class);
        $logger->expects(self::once())->method('log')->willReturnCallback(function (string $action) use (&$laterRun): void {
            self::assertSame(JournalPairConversionJob::AUDIT_CONVERTED, $action);
            self::assertNull($this->schedule('2098-04-01', 'composite')['conversion']);
            $laterRun = $this->schedule('2098-07-01', 'single')['conversion']['run_id'];
        });
        $job = new JournalPairConversionJob($this->db, $this->container->get(JournalEntryRepository::class),
            $this->container->get(EntryFormService::class), $logger);

        $job->run($firstRun);

        $counts = $this->service->run($this->supplierId, $firstRun)['counts'];
        self::assertSame(1, $counts['converted']);
        self::assertSame(2, $counts['skipped_composite_form']);
        self::assertSame([1, 1, 2, 2], $this->sortedPairs($inside));
        self::assertNull($this->assessment($afterComposite));
        self::assertSame([null, null, null], array_column($this->lines($afterLaterSingle), 'pair_no'));

        self::assertIsInt($laterRun);
        $this->container->get(JournalPairConversionJob::class)->run($laterRun);
        self::assertSame([1, 1, 2, 2], $this->sortedPairs($afterLaterSingle));
        self::assertNull($this->assessment($afterComposite));
    }

    public static function protections(): array
    {
        return [
            'zámek k datu' => [false, JournalPairConversionJob::REASON_DATE_LOCKED],
            'uzavřené období' => [true, JournalPairConversionJob::REASON_CLOSED_PERIOD],
        ];
    }

    #[DataProvider('protections')]
    public function testScheduledConversionKeepsEntriesProtectedAfterScheduling(bool $closePeriod, string $reason): void
    {
        $id = $this->invoiceOneToMany('2098-02-01');
        $before = $this->lines($id);
        $runId = $this->schedule('2098-01-02', 'single')['conversion']['run_id'];
        if ($closePeriod) {
            $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$this->openPeriodId]);
        } else {
            $this->db->pdo()->prepare(
                'INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)'
            )->execute([$this->supplierId, '2098-02-01']);
        }

        $this->container->get(JournalPairConversionJob::class)->run($runId);

        self::assertSame($before, $this->lines($id));
        self::assertSame('ineligible', $this->assessment($id)['status']);
        self::assertSame($reason, $this->assessment($id)['reason']);
    }

    private function schedule(string $date, string $form): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/accounting/entry-form')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actorId, 'role' => 'admin'])
            ->withAttribute('auth.effective_role', new EffectiveRole(0, 'Test', 'staff', true, ['accounting' => 2], 'admin'))
            ->withParsedBody(['valid_from' => $date, 'entry_form' => $form]);
        $response = $this->action->schedule($request, new Response());
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function sortedPairs(int $entryId): array
    {
        $pairs = array_map('intval', array_column($this->lines($entryId), 'pair_no'));
        sort($pairs);
        return $pairs;
    }

    private function assessment(int $entryId): ?array
    {
        $query = $this->db->pdo()->prepare('SELECT status, reason FROM journal_entry_pair_status WHERE supplier_id = ? AND entry_id = ?');
        $query->execute([$this->supplierId, $entryId]);
        return $query->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}
