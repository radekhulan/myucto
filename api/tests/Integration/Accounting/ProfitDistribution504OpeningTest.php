<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\{AccountingPeriodRepository, ClosingRepository, JournalEntryRepository};
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\{ClosingException, ClosingService, ClosingSourceId};
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Nezisková organizace (504) v prvním roce v MyÚčtu: výsledek minulého roku přišel na 931
 * převzatou otevírací rozvahou a předchozí období v MyÚčtu není. Zahájení uzávěrky ho
 * odmítne (profit_not_distributed), takže rozhodnutí o výsledku musí jít zaznamenat
 * z počátečních stavů stejně jako rozdělení výsledku u 500
 * ({@see ClosingProfitDistributionOpeningTest}).
 */
#[Group('integration')]
final class ProfitDistribution504OpeningTest extends TestCase
{
    private Connection $db;
    private ClosingService $service;
    private AccountingPeriodRepository $periods;
    private int $supplier;
    private int $target;
    private array $catalog;
    private array $kinds;

    protected function setUp(): void
    {
        $c = Bootstrap::buildContainer();
        $this->db = $c->get(Connection::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT 'Synthetic first year nonprofit','Test 1','Test','10000','first-year-504@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry' FROM supplier ORDER BY id LIMIT 1");
        $this->supplier = (int) $pdo->lastInsertId();
        $c->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplier);
        foreach (['901', '911', '931', '932', '933', '961', '962'] as $code) {
            $pdo->prepare("INSERT IGNORE INTO chart_of_accounts(supplier_id,account_code,name,account_type,is_active) VALUES (?,?,?,'equity',1)")->execute([$this->supplier, $code, 'Synthetic ' . $code]);
        }
        $this->periods = $c->get(AccountingPeriodRepository::class);
        $this->target = $this->periods->create($this->supplier, 2025, '2025-07-01', '2026-06-30');
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES (?,'2025-07-01','cz_504')")->execute([$this->supplier]);
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2025-07-01');
        foreach (['main', 'economic'] as $kind) {
            $pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES (?,?,?,?)')
                ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'synthetic_' . $kind, 'Synthetic ' . $kind]);
            $this->kinds[$kind] = (int) $pdo->lastInsertId();
        }
        $this->service = $c->get(ClosingService::class);
        $this->opening('main', 100.01, 'credit');
        $this->opening('economic', 50.02, 'debit');
    }

    protected function tearDown(): void
    {
        if ($this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
    }

    public function testFirstYearDecisionFromOpeningUnblocksClosingStart(): void
    {
        try {
            $this->service->start($this->supplier, $this->target, $this->rv());
            self::fail('Nevypořádaný výsledek z počátečních stavů musí zahájení zastavit.');
        } catch (ClosingException $e) {
            self::assertSame('profit_not_distributed', $e->errorCode);
        }
        self::assertFalse($this->undistributedCheck());

        $preview = $this->service->profitDistributionPreview($this->supplier, $this->target);
        self::assertSame('cz_504', $preview['accounting_framework']);
        self::assertSame('opening', $preview['source']);
        self::assertNull($preview['approved_period']);
        self::assertSame(2024, $preview['source_fiscal_year']);
        self::assertSame($this->target, $preview['target_period']['id']);
        self::assertCount(2, $preview['cells']);
        self::assertEqualsCanonicalizing([10001, -5002], array_column($preview['cells'], 'available_cents'));
        self::assertNull($preview['decision']);

        $posted = $this->service->runProfitDistribution($this->supplier, $this->target, $this->body($preview));
        $journal = Bootstrap::buildContainer()->get(JournalEntryRepository::class);
        $entry = $journal->findBySource($this->supplier, 'profit_distribution', ClosingSourceId::openingProfitDistribution($this->target));
        self::assertSame($posted['entry_id'], (int) $entry['id']);
        self::assertStringContainsString('2024', (string) $entry['description']);
        self::assertNull($journal->findBySource($this->supplier, 'profit_distribution', $this->target), 'Klíč rozhodnutí o výsledku tohoto roku zůstává volný.');

        $stmt = $this->db->pdo()->prepare("SELECT a.account_code,l.side,l.amount,d.dimension_value_id FROM journal_entry_lines l
            JOIN chart_of_accounts a ON a.id=l.account_id JOIN journal_entry_line_dimensions d ON d.line_id=l.id
            WHERE l.entry_id=? AND d.dimension_type_id=? ORDER BY l.id");
        $stmt->execute([$posted['entry_id'], $this->catalog['activity']['id']]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        self::assertEqualsCanonicalizing(['931', '931', '932', '932'], array_column($rows, 'account_code'));
        self::assertEqualsCanonicalizing(['100.01', '100.01', '50.02', '50.02'], array_column($rows, 'amount'));
        self::assertSame(0.0, Bootstrap::buildContainer()->get(ClosingRepository::class)->accountBalance($this->supplier, '931', '2026-06-30'));

        $after = $this->service->profitDistributionPreview($this->supplier, $this->target);
        self::assertSame($posted['entry_id'], $after['existing_entry_id']);
        self::assertSame('SYN-DECISION-1', $after['decision']['decision_reference']);
        self::assertSame($posted['entry_id'], $after['decision']['entry_id']);
        self::assertTrue($this->undistributedCheck());

        self::assertSame('closing', $this->service->start($this->supplier, $this->target, $this->rv())['status']);
    }

    public function testFirstYearDecisionIsIdempotentAndRevertable(): void
    {
        $preview = $this->service->profitDistributionPreview($this->supplier, $this->target);
        $posted = $this->service->runProfitDistribution($this->supplier, $this->target, $this->body($preview));
        $again = $this->service->runProfitDistribution($this->supplier, $this->target,
            $this->body($this->service->profitDistributionPreview($this->supplier, $this->target)));
        self::assertSame($posted['entry_id'], $again['entry_id']);
        $count = $this->db->pdo()->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id=? AND source_type='profit_distribution'");
        $count->execute([$this->supplier]);
        self::assertSame(1, (int) $count->fetchColumn());

        $this->service->revertProfitDistribution($this->supplier, $this->target, $this->rv());
        self::assertNull(Bootstrap::buildContainer()->get(JournalEntryRepository::class)
            ->findBySource($this->supplier, 'profit_distribution', ClosingSourceId::openingProfitDistribution($this->target)));
        $reverted = $this->service->profitDistributionPreview($this->supplier, $this->target);
        self::assertNull($reverted['existing_entry_id']);
        self::assertNull($reverted['decision']);
        self::assertSame($preview['snapshot_hash'], $reverted['snapshot_hash']);
        self::assertArrayNotHasKey('opening_result_decision', $this->openNextPayload());
        self::assertFalse($this->undistributedCheck());
    }

    public function testFirstYearDecisionRecordSurvivesOpenNextAndItsRevert(): void
    {
        $posted = $this->service->runProfitDistribution($this->supplier, $this->target,
            $this->body($this->service->profitDistributionPreview($this->supplier, $this->target)));
        $this->service->start($this->supplier, $this->target, $this->rv());
        $items = [];
        foreach ($this->service->inventoryPreview($this->supplier, $this->target)['rows'] as $row) {
            $items[(int) $row['account_id']] = ['counted_balance' => (float) $row['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $this->service->saveInventory($this->supplier, $this->target, $this->rv(), ['complete' => true], $items);
        $this->service->runPrecheck($this->supplier, $this->target, $this->rv());
        $this->service->confirmStep($this->supplier, $this->target, 'depreciation', 'skipped', null, $this->rv());
        $fx = $this->service->fxPreview($this->supplier, $this->target);
        $this->service->runFxRevaluation($this->supplier, $this->target, [], $this->rv(), [], ['snapshot_hash' => $fx['snapshot_hash']]);
        foreach (['estimates', 'deferrals', 'provisions', 'income_tax'] as $step) $this->service->confirmStep($this->supplier, $this->target, $step, 'skipped', null, $this->rv());
        $actor = (int) $this->db->pdo()->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        \MyInvoice\Tests\Support\NonprofitTaxAssessmentFixture::confirm(Bootstrap::buildContainer(), $this->supplier, $this->target, $actor);
        $this->service->closeBooks($this->supplier, $this->target, $this->rv());
        $this->service->openNext($this->supplier, $this->target, $this->rv());
        self::assertSame($posted['entry_id'], $this->openNextPayload()['opening_result_decision']['entry_id'] ?? null);

        $this->service->revertStep($this->supplier, $this->target, 'open_next', $this->rv());
        self::assertSame($posted['entry_id'], $this->openNextPayload()['opening_result_decision']['entry_id'] ?? null);
        $this->service->revertStep($this->supplier, $this->target, 'close_books', $this->rv());
        self::assertSame('SYN-DECISION-1', $this->service->profitDistributionPreview($this->supplier, $this->target)['decision']['decision_reference'] ?? null);
    }

    private function undistributedCheck(): bool
    {
        foreach ($this->service->runPrecheck($this->supplier, $this->target, $this->rv())['checks'] as $check) {
            if ($check['key'] === 'vh_431_undistributed') return $check['ok'];
        }
        self::fail('Kontrola vh_431_undistributed chybí.');
    }

    /** @return array<string,mixed> */
    private function openNextPayload(): array
    {
        $step = Bootstrap::buildContainer()->get(ClosingRepository::class)->resultDecisionOpeningStep($this->supplier, $this->target);
        return is_array($step['payload'] ?? null) ? $step['payload'] : [];
    }

    private function body(array $preview): array
    {
        return ['decision_date' => '2025-09-01', 'decision_reference' => 'SYN-DECISION-1', 'decision_authority' => 'Synthetic authorised body',
            'target_row_version' => $preview['target_period']['row_version'], 'snapshot_hash' => $preview['snapshot_hash'],
            'allocations' => array_map(static fn (array $cell): array => [
                'cell_key' => $cell['key'], 'role' => 'result.retained_profit', 'amount' => abs($cell['available'])], $preview['cells'])];
    }

    private function rv(): int
    {
        return (int) $this->periods->findById($this->supplier, $this->target)['row_version'];
    }

    private function opening(string $activity, float $amount, string $side): void
    {
        $dims = $this->dims($activity);
        Bootstrap::buildContainer()->get(PostingService::class)->postDocument($this->supplier, 'opening', null, [
            ['account_code' => '931', 'side' => $side, 'amount' => $amount, 'dimensions' => $dims],
            ['account_code' => '221', 'side' => $side === 'debit' ? 'credit' : 'debit', 'amount' => $amount, 'dimensions' => $dims],
        ], ['entry_date' => '2025-07-01', 'posted' => true]);
    }

    private function dims(string $activity): array
    {
        return [$this->catalog['activity']['id'] => $this->catalog['activity']['values'][$activity],
            $this->catalog['activity_kind']['id'] => $this->kinds[$activity],
            $this->catalog['tax_regime']['id'] => $this->catalog['tax_regime']['values']['subject']];
    }
}
