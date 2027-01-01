<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Krok uzávěrky „Převod podílu na výsledku hospodaření společníkům" (v.o.s. a k.s.,
 * ČÚS 002 body 2.2.4 a 2.2.5, § 112 a § 126 ZOK). Izolovaný supplier v transakci
 * s rollbackem (vzor ClosingWorkflowTest).
 */
#[Group('integration')]
final class ClosingPartnerShareTest extends TestCase
{
    private const YEAR = 2096;
    private const ENDS_ON = self::YEAR . '-12-31';

    private Connection $db;
    private PostingService $posting;
    private ClosingService $closing;
    private AccountingPeriodRepository $periods;
    private JournalEntryRepository $journal;
    private TaxReturnRepository $taxReturns;
    private FinancialStatementService $statements;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->posting = $container->get(PostingService::class);
            $this->closing = $container->get(ClosingService::class);
            $this->periods = $container->get(AccountingPeriodRepository::class);
            $this->journal = $container->get(JournalEntryRepository::class);
            $this->taxReturns = $container->get(TaxReturnRepository::class);
            $this->statements = $container->get(FinancialStatementService::class);
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $currencyId === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $stmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, legal_form)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, ?, ?, ?, ?)'
        );
        $stmt->execute(['Podíl společníků test', $czId, 'partner-share@example.com', $currencyId, $vatRateId, '111']);
        $this->supplierId = (int) $pdo->lastInsertId();
        $seeder->seedForSupplier($this->supplierId);
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::ENDS_ON);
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

    public function testGeneralPartnershipTransfersWholeProfitAndClosesWithZeroResult(): void
    {
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();

        $state = $this->closing->state($this->supplierId, $this->periodId);
        self::assertSame('vos', $state['partnership']);
        $order = $state['step_order'];
        self::assertSame(array_search('close_books', $order, true) - 1, array_search('partner_share', $order, true));
        self::assertGreaterThan(array_search('income_tax', $order, true), array_search('partner_share', $order, true));
        self::assertFalse($state['can_close'], 'Bez převodu podílu se v.o.s. uzavřít nesmí.');

        $partners = [['name' => 'Společník A', 'share_pct' => 60], ['name' => 'Společník B', 'share_pct' => 40]];
        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, $partners);
        self::assertTrue($preview['applicable']);
        self::assertSame([], $preview['blockers']);
        self::assertSame(6000.0, $preview['required_amount']);
        self::assertSame('profit', $preview['kind']);
        self::assertSame(['364.001', '364.002'], array_column($preview['partners'], 'account_code'));
        self::assertSame([3600.0, 2400.0], array_column($preview['partners'], 'amount'));

        $run = $this->closing->runPartnerShare($this->supplierId, $this->periodId, $partners, $this->rv(), $this->meta());
        $lines = $this->entryLines((int) $run['entry_id']);
        self::assertSame(6000.0, $this->sideAmount($lines, '596', 'debit'));
        self::assertSame(3600.0, $this->sideAmount($lines, '364.001', 'credit'));
        self::assertSame(2400.0, $this->sideAmount($lines, '364.002', 'credit'));
        self::assertSame('Společník A', $this->accountName('364.001'));

        $vzz = $this->statements->incomeStatement($this->supplierId, $this->periodId, self::ENDS_ON, 'full');
        self::assertSame(600000, $this->cents($vzz['rows'], 'M.'));
        self::assertSame(600000, $this->cents($vzz['rows'], 'VHPO'));
        self::assertSame(0, $this->cents($vzz['rows'], 'VH'));
        $this->db->pdo()->prepare("INSERT INTO statement_function_map (supplier_id, account_prefix, function_code) VALUES (?, '518', 'administration')")
            ->execute([$this->supplierId]);
        $purpose = $this->statements->incomeStatementByFunction($this->supplierId, $this->periodId, self::ENDS_ON, 'full');
        self::assertSame(600000, $this->cents($purpose['rows'], 'K.'));
        self::assertSame(0, $this->cents($purpose['rows'], 'VH'));
        $bs = $this->statements->balanceSheet($this->supplierId, $this->periodId, self::ENDS_ON, 'full');
        self::assertSame(600000, $this->cents($bs['liabilities'], 'P.C.II.8.1.'));

        $this->completeInventory();
        self::assertTrue($this->closing->state($this->supplierId, $this->periodId)['can_close']);
        $closed = $this->closeBooks();
        self::assertSame(0.0, (float) $closed['profit'], 'Po převodu má v.o.s. nulový výsledek za účetní období.');
    }

    /** Náhled ukazuje výsledkový účet po přesměrování syntetiky na jedinou analytiku jako zápis. */
    public function testPreviewShowsResultAccountRedirectedToSingleAnalytic(): void
    {
        $parent = (int) $this->db->pdo()->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '596'")->fetchColumn();
        $this->db->pdo()->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, tax_deductibility, parent_id, is_synthetic, is_active)
                                   SELECT supplier_id, '596.100', 'Syntetický převod podílu', account_type, normal_side, 'deductible', id, 0, 1 FROM chart_of_accounts WHERE id = ?")
            ->execute([$parent]);
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();
        $partners = [['name' => 'Společník A']];
        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, $partners);
        self::assertSame('596.100', $preview['debit_account']);
        $run = $this->closing->runPartnerShare($this->supplierId, $this->periodId, $partners, $this->rv(), $this->meta());
        self::assertSame(6000.0, $this->sideAmount($this->entryLines((int) $run['entry_id']), '596.100', 'debit'));
    }

    public function testGeneralPartnershipLossBecomesReceivableSplitEquallyWithWarning(): void
    {
        $this->bookResult(1000.00, 3500.01);
        $this->runStepsUntilPartnerShare();
        $partners = [['name' => 'Společník A'], ['name' => 'Společník B'], ['name' => 'Společník C']];

        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, $partners);
        self::assertSame(-2500.01, $preview['to_book']);
        self::assertSame('loss', $preview['kind']);
        self::assertContains('equal_split', $preview['warnings']);
        self::assertSame('355', $preview['partner_account']);

        $run = $this->closing->runPartnerShare($this->supplierId, $this->periodId, $partners, $this->rv(), $this->meta());
        $lines = $this->entryLines((int) $run['entry_id']);
        self::assertSame(2500.01, $this->sideAmount($lines, '596', 'credit'));
        self::assertSame(833.34, $this->sideAmount($lines, '355.001', 'debit'));
        self::assertSame(833.34, $this->sideAmount($lines, '355.002', 'debit'));
        self::assertSame(833.33, $this->sideAmount($lines, '355.003', 'debit'));
        $bs = $this->statements->balanceSheet($this->supplierId, $this->periodId, self::ENDS_ON, 'full');
        self::assertSame(250001, (int) round($this->assetNet($bs['assets'], 'C.II.2.4.1.') * 100), 'Úhrada ztráty společníky je pohledávka za společníky.');

        $closed = $this->closeBooks();
        self::assertSame(0.0, (float) $closed['profit']);
    }

    public function testLimitedPartnershipTransfersGeneralPartnersShareFromTaxReturnBeforeTax(): void
    {
        $this->setLegalForm('113');
        $this->taxReturns->create($this->supplierId, self::YEAR, 'po', ['general_partner_share_pct' => 40], $this->userId);
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilIncomeTax();
        $this->closing->runIncomeTax($this->supplierId, $this->periodId, 760.0, $this->rv(), $this->meta());

        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, [['name' => 'Komplementář']]);
        self::assertSame('ks', $preview['form']);
        self::assertSame(6000.0, $preview['profit_before_tax']);
        self::assertSame(5240.0, $preview['profit_after_tax']);
        self::assertSame(0.4, $preview['share']);
        self::assertTrue($preview['share_explicit']);
        self::assertSame(2400.0, $preview['to_book']);
        self::assertNotContains('statutory_share', $preview['warnings']);

        $this->closing->runPartnerShare($this->supplierId, $this->periodId, [['name' => 'Komplementář']], $this->rv(), $this->meta());
        $closed = $this->closeBooks();
        self::assertSame(2840.0, (float) $closed['profit'], 'Komanditistům zůstává výsledek po dani a po převodu komplementářům.');
    }

    public function testLimitedPartnershipWithoutShareUsesStatutoryHalfWithWarning(): void
    {
        $this->setLegalForm('113');
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();

        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, []);
        self::assertSame(0.5, $preview['share']);
        self::assertFalse($preview['share_explicit']);
        self::assertSame(3000.0, $preview['to_book']);
        self::assertContains('statutory_share', $preview['warnings']);
        self::assertContains('partners_missing', $preview['warnings']);

        $run = $this->closing->runPartnerShare($this->supplierId, $this->periodId, [], $this->rv(), $this->meta());
        $lines = $this->entryLines((int) $run['entry_id']);
        self::assertSame(3000.0, $this->sideAmount($lines, '364', 'credit'));
    }

    public function testLimitedPartnershipLossTransfersOnlyGeneralPartnersShare(): void
    {
        $this->setLegalForm('113');
        $this->bookResult(1000.00, 5000.00);
        $this->runStepsUntilPartnerShare();

        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, [['name' => 'Komplementář']]);
        self::assertSame(-2000.0, $preview['to_book']);
        self::assertContains('ks_loss', $preview['warnings']);
        $this->closing->runPartnerShare($this->supplierId, $this->periodId, [['name' => 'Komplementář']], $this->rv(), $this->meta());
        $closed = $this->closeBooks();
        self::assertSame(-2000.0, (float) $closed['profit'], 'Komanditisté ztrátu nenesou, zůstává ve společnosti.');
    }

    public function testLimitedLiabilityCompanyHasNoPartnerShareStep(): void
    {
        $this->setLegalForm('112');
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();

        $state = $this->closing->state($this->supplierId, $this->periodId);
        self::assertNull($state['partnership']);
        self::assertNotContains('partner_share', $state['step_order']);
        self::assertTrue($state['can_close']);
        self::assertFalse($this->closing->partnerSharePreview($this->supplierId, $this->periodId)['applicable']);
        try {
            $this->closing->runPartnerShare($this->supplierId, $this->periodId, [], $this->rv(), $this->meta());
            self::fail('S.r.o. převod podílu na 596 neúčtuje.');
        } catch (ClosingException $e) {
            self::assertSame('partner_share_not_applicable', $e->errorCode);
        }
    }

    public function testRunRequiresPrecedingStepsAndCloseRequiresTransfer(): void
    {
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilIncomeTax();

        $preview = $this->closing->partnerSharePreview($this->supplierId, $this->periodId, []);
        self::assertSame(['income_tax'], $preview['blockers'][0]['steps']);
        try {
            $this->closing->runPartnerShare($this->supplierId, $this->periodId, [], $this->rv(), $this->meta());
            self::fail('Převod podílu jde až po dani z příjmů.');
        } catch (ClosingException $e) {
            self::assertSame('partner_share_steps_first', $e->errorCode);
        }
        $this->closing->confirmStep($this->supplierId, $this->periodId, 'income_tax', 'skipped', null, $this->rv(), $this->meta());
        try {
            $this->closing->closeBooks($this->supplierId, $this->periodId, $this->rv(), $this->meta());
            self::fail('V.o.s. bez převodu podílu knihy neuzavře.');
        } catch (ClosingException $e) {
            self::assertSame('closing_steps_incomplete', $e->errorCode);
        }
    }

    public function testRerunRewritesEntryAndRevertRemovesIt(): void
    {
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();
        $first = $this->closing->runPartnerShare($this->supplierId, $this->periodId, [['name' => 'Společník A'], ['name' => 'Společník B']], $this->rv(), $this->meta());
        $second = $this->closing->runPartnerShare($this->supplierId, $this->periodId, [['name' => 'Společník A', 'share_pct' => 75], ['name' => 'Společník B', 'share_pct' => 25]], $this->rv(), $this->meta());
        self::assertSame($first['entry_id'], $second['entry_id']);
        self::assertSame($first['document_no'], $second['document_no']);
        $lines = $this->entryLines((int) $second['entry_id']);
        self::assertSame(4500.0, $this->sideAmount($lines, '364.001', 'credit'));
        self::assertSame(1500.0, $this->sideAmount($lines, '364.002', 'credit'));
        self::assertSame(6000.0, $this->sideAmount($lines, '596', 'debit'));
        self::assertSame('step', $this->closing->partnerSharePreview($this->supplierId, $this->periodId)['partners_source']);

        $this->closing->revertStep($this->supplierId, $this->periodId, 'partner_share', $this->rv(), $this->meta());
        self::assertNull($this->journal->findBySource($this->supplierId, 'partner_share', $this->periodId));
        $state = $this->closing->state($this->supplierId, $this->periodId);
        self::assertSame('pending', $this->stepStatus($state, 'partner_share'));
        self::assertFalse($state['can_close']);
    }

    public function testCloseBooksRejectsTransferThatNoLongerMatchesResult(): void
    {
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();
        $this->closing->runPartnerShare($this->supplierId, $this->periodId, [['name' => 'Společník A']], $this->rv(), $this->meta());
        $this->manual([self::l('221', 'debit', 500.00), self::l('602', 'credit', 500.00)], self::YEAR . '-12-20', true);

        $state = $this->closing->state($this->supplierId, $this->periodId);
        self::assertContains('partner_share_stale', $state['close_blockers']);
        self::assertFalse($state['can_close']);
        self::assertTrue($this->closing->partnerSharePreview($this->supplierId, $this->periodId)['stale']);
        try {
            $this->closing->closeBooks($this->supplierId, $this->periodId, $this->rv(), $this->meta());
            self::fail('Převod podílu po změně výsledku musí uzavření knih zablokovat.');
        } catch (ClosingException $e) {
            self::assertSame('partner_share_stale', $e->errorCode);
        }

        $this->closing->runPartnerShare($this->supplierId, $this->periodId, [['name' => 'Společník A']], $this->rv(), $this->meta());
        $this->completeInventory();
        $closed = $this->closing->closeBooks($this->supplierId, $this->periodId, $this->rv(), $this->meta());
        self::assertSame(0.0, (float) $closed['profit']);
    }

    public function testInvalidPartnerSharesAreRejected(): void
    {
        $this->bookResult(10000.00, 4000.00);
        $this->runStepsUntilPartnerShare();
        foreach ([
            'partner_share_pct_sum' => [['name' => 'A', 'share_pct' => 60], ['name' => 'B', 'share_pct' => 30]],
            'partner_share_pct_incomplete' => [['name' => 'A', 'share_pct' => 60], ['name' => 'B']],
            'partner_share_duplicate' => [['name' => 'A'], ['name' => 'a']],
            'partner_share_name_required' => [['name' => ' ']],
        ] as $code => $partners) {
            try {
                $this->closing->runPartnerShare($this->supplierId, $this->periodId, $partners, $this->rv(), $this->meta());
                self::fail('Očekávána chyba ' . $code);
            } catch (ClosingException $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
    }

    // ── pomocné ──────────────────────────────────────────────────────────────

    private function bookResult(float $revenue, float $expense): void
    {
        $this->manual([self::l('221', 'debit', $revenue), self::l('602', 'credit', $revenue)], self::YEAR . '-03-01');
        $this->manual([self::l('518', 'debit', $expense), self::l('221', 'credit', $expense)], self::YEAR . '-03-05');
    }

    private function setLegalForm(string $form): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET legal_form = ? WHERE id = ?')->execute([$form, $this->supplierId]);
    }

    private function runStepsUntilIncomeTax(): void
    {
        $sid = $this->supplierId;
        $pid = $this->periodId;
        $this->closing->start($sid, $pid, $this->rv(), $this->meta());
        $this->completeInventory();
        $this->closing->runPrecheck($sid, $pid, $this->rv(), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'depreciation', 'skipped', null, $this->rv(), $this->meta());
        $this->closing->runFxRevaluation($sid, $pid, [], $this->rv(), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'estimates', 'skipped', null, $this->rv(), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'deferrals', 'skipped', null, $this->rv(), $this->meta());
        $this->closing->confirmStep($sid, $pid, 'provisions', 'skipped', null, $this->rv(), $this->meta());
    }

    private function runStepsUntilPartnerShare(): void
    {
        $this->runStepsUntilIncomeTax();
        $this->closing->confirmStep($this->supplierId, $this->periodId, 'income_tax', 'skipped', null, $this->rv(), $this->meta());
    }

    private function completeInventory(): void
    {
        $items = [];
        foreach ($this->closing->inventoryPreview($this->supplierId, $this->periodId)['rows'] as $r) {
            $items[(int) $r['account_id']] = ['counted_balance' => (float) $r['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $this->closing->saveInventory($this->supplierId, $this->periodId, $this->rv(), ['complete' => true], $items, ['user_id' => $this->userId]);
    }

    private function manual(array $lines, string $date, bool $intoClosing = false): int
    {
        return $this->posting->postDocument($this->supplierId, 'manual', null, $lines,
            ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId, 'allow_closing_period' => $intoClosing]);
    }

    /** @return array<string,mixed> */
    private function closeBooks(): array
    {
        // Převod podílu mění zůstatky 364/355, inventarizace se proto dokončuje až po něm.
        $this->completeInventory();
        return $this->closing->closeBooks($this->supplierId, $this->periodId, $this->rv(), $this->meta());
    }

    /** @return array{account_code:string, side:string, amount:float} */
    private static function l(string $code, string $side, float $amount): array
    {
        return ['account_code' => $code, 'side' => $side, 'amount' => $amount];
    }

    private function rv(): int
    {
        return (int) $this->periods->findById($this->supplierId, $this->periodId)['row_version'];
    }

    /** @return array{user_id:int, posted_by:int} */
    private function meta(): array
    {
        return ['user_id' => $this->userId, 'posted_by' => $this->userId];
    }

    /** @param array<string,mixed> $state */
    private function stepStatus(array $state, string $key): string
    {
        foreach ($state['steps'] as $s) {
            if ($s['step_key'] === $key) {
                return (string) $s['status'];
            }
        }
        return 'pending';
    }

    private function accountName(string $code): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT name FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $stmt->execute([$this->supplierId, $code]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : (string) $name;
    }

    /** @return list<array{account_code:string, side:string, amount:float}> */
    private function entryLines(int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.account_code, l.side, l.amount
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.entry_id = ? AND l.supplier_id = ?'
        );
        $stmt->execute([$entryId, $this->supplierId]);
        return array_map(static fn (array $r): array => [
            'account_code' => (string) $r['account_code'],
            'side' => (string) $r['side'],
            'amount' => (float) $r['amount'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param list<array{account_code:string, side:string, amount:float}> $lines */
    private function sideAmount(array $lines, string $code, string $side): float
    {
        $sum = 0.0;
        foreach ($lines as $l) {
            if ($l['account_code'] === $code && $l['side'] === $side) {
                $sum += $l['amount'];
            }
        }
        return round($sum, 2);
    }

    /** @param list<array<string,mixed>> $rows */
    private function assetNet(array $rows, string $code): ?float
    {
        foreach ($rows as $row) {
            if ((string) $row['row_code'] === $code) {
                return (float) $row['net'];
            }
        }
        return null;
    }

    /** @param list<array<string,mixed>> $rows */
    private function cents(array $rows, string $code): ?int
    {
        foreach ($rows as $row) {
            if ((string) $row['row_code'] === $code) {
                return (int) round(((float) $row['amount']) * 100.0);
            }
        }
        return null;
    }
}
