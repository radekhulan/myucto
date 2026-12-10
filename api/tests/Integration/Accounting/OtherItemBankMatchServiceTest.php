<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\EntryForm\EntryForm;
use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\Accounting\JournalSettlementService;
use MyInvoice\Service\Accounting\OtherItemBankMatchService;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemForeignBalance;
use MyInvoice\Service\Accounting\OtherItemScheduleService;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Bank\OtherItemPaymentMatchReader;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Párování bankovního pohybu s ostatní pohledávkou / závazkem z dialogu „Spárovat"
 * u pohybu. Syntetická firma, syntetický účet 1000000005/0100, období 2099.
 */
#[Group('integration')]
final class OtherItemBankMatchServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private OtherItemService $items;
    private OtherItemBankMatchService $service;
    private int $supplierId;
    private int $statementId;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->items = $container->get(OtherItemService::class);
        $this->service = $container->get(OtherItemBankMatchService::class);
        $this->pdo = $this->db->pdo();
        $this->pdo->beginTransaction();
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->supplierId]);
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2099, '2099-01-01', '2099-12-31');
        $this->pdo->prepare(
            'INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, statement_date, currency)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, 'synteticky-vypis', hash('sha256', uniqid('', true)),
            '1000000005', '0100', '2099-01-20', 'CZK']);
        $this->statementId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testIncomingPaymentIsOfferedPostedAgainstReceivableAndAllocated(): void
    {
        $item = $this->postedItem(['side' => 'receivable', 'kind' => 'claim', 'title' => 'Syntetická pohledávka',
            'counter_account_code' => '602']);
        $other = $this->postedItem(['side' => 'receivable', 'kind' => 'claim', 'title' => 'Jiná pohledávka',
            'counter_account_code' => '602', 'amount' => 999]);
        $txId = $this->transaction(1200);

        $candidates = $this->service->candidates($this->supplierId, $txId);
        self::assertSame([$item], array_column($candidates, 'id'), 'Bez hledání jen shoda částky nebo VS.');
        self::assertSame('other_item', $candidates[0]['type']);
        self::assertSame('receivable', $candidates[0]['side']);
        self::assertEqualsWithDelta(1200.0, $candidates[0]['amount'], 0.001);
        self::assertContains($other, array_column(
            $this->service->candidates($this->supplierId, $txId, 'Jiná'), 'id'), 'Hledání ignoruje částku.');
        self::assertSame([], $this->service->candidates($this->supplierId, $this->transaction(-1200)),
            'Odchozí platba pohledávku nenabízí.');

        $result = $this->service->match($this->supplierId, $txId, $item, null, [], true);
        self::assertEqualsWithDelta(0.0, (float) $result['remaining_amount'], 0.001);
        self::assertCount(1, $this->items->allocations($this->supplierId, $item));
        self::assertContains('315:credit:1200.00', $this->bankLines($txId));
        $linked = OtherItemPaymentMatchReader::byTransactions($this->pdo, $this->supplierId, [$txId]);
        self::assertSame([$item], array_column($linked[$txId] ?? [], 'other_item_id'), 'Řádek pohybu ukáže navázanou položku.');
        self::assertSame([], OtherItemPaymentMatchReader::byTransactions($this->pdo, $this->supplierId + 100000, [$txId]));
        self::assertSame([], $this->service->candidates($this->supplierId, $txId),
            'Plně přiřazený pohyb už nic nenabízí.');
    }

    public function testAmountMatchIsListedBeforeSharedVariableSymbol(): void
    {
        $first = $this->postedItem(['variable_symbol' => '2099001', 'amount' => 1200, 'due_on' => '2099-01-10']);
        $later = $this->postedItem(['variable_symbol' => '2099001', 'amount' => 300, 'due_on' => '2099-01-30']);
        $this->pdo->prepare('UPDATE bank_transactions SET variable_symbol = ? WHERE id = ?')
            ->execute(['2099001', $txId = $this->transaction(-1200)]);
        self::assertSame([$first, $later], array_column($this->service->candidates($this->supplierId, $txId), 'id'));
    }

    public function testPaymentDirectionMustMatchItemSide(): void
    {
        $item = $this->postedItem(['side' => 'receivable', 'kind' => 'claim', 'title' => 'Syntetická pohledávka',
            'counter_account_code' => '602']);
        try {
            $this->service->match($this->supplierId, $this->transaction(-1200), $item, null, [], true);
            self::fail('Odchozí platba nesmí uhradit pohledávku.');
        } catch (OtherItemException $e) {
            self::assertSame('payment_direction', $e->errorCode);
        }
        self::assertCount(0, $this->items->allocations($this->supplierId, $item));
    }

    public function testUnpostedPaymentNeedsAccountingPermission(): void
    {
        $item = $this->postedItem();
        $txId = $this->transaction(-1200);
        try {
            $this->service->match($this->supplierId, $txId, $item, null, [], false);
            self::fail('Bez práva k účetnictví se pohyb nesmí zaúčtovat.');
        } catch (OtherItemException $e) {
            self::assertSame('posting_forbidden', $e->errorCode);
        }
        self::assertSame([], $this->bankLines($txId));
        self::assertCount(0, $this->items->allocations($this->supplierId, $item));

        $this->service->match($this->supplierId, $txId, $item, null, [], true);
        self::assertContains('325:debit:1200.00', $this->bankLines($txId));
    }

    public function testUnpostedPaymentLargerThanDebtIsRejected(): void
    {
        $item = $this->postedItem();
        $txId = $this->transaction(-1500);
        self::assertContains($item, array_column(
            $this->service->candidates($this->supplierId, $txId, 'Syntetické'), 'id'));
        try {
            $this->service->match($this->supplierId, $txId, $item, null, [], true);
            self::fail('Celý pohyb proti závazku by vytvořil přeplatek na saldokontu.');
        } catch (OtherItemException $e) {
            self::assertSame('payment_exceeds_item', $e->errorCode);
        }
        self::assertSame([], $this->bankLines($txId));
    }

    public function testPartialPaymentLeavesRemainingDebt(): void
    {
        $item = $this->postedItem();
        $txId = $this->transaction(-500);
        $result = $this->service->match($this->supplierId, $txId, $item, null, [], true);
        self::assertEqualsWithDelta(700.0, (float) $result['remaining_amount'], 0.001);
        self::assertContains('325:debit:500.00', $this->bankLines($txId));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testEuroInstallmentBooksSeparateComponentsAndClearsPrincipalAtItsCarryingValue(bool $single): void
    {
        $this->enableEuroStatement();
        if ($single) {
            Bootstrap::buildContainer()->get(EntryFormService::class)->seedInstallationDefault($this->supplierId, EntryForm::Single);
        }
        $item = $this->postedItem(['kind' => 'loan', 'title' => 'Syntetický EUR úvěr', 'amount' => 100,
            'currency' => 'EUR', 'exchange_rate' => 25]);
        $schedules = Bootstrap::buildContainer()->get(OtherItemScheduleService::class);
        $schedules->setInstallments($this->supplierId, $item, [
            ['due_on' => '2099-01-20', 'principal_amount' => 40, 'interest_amount' => 5, 'fee_amount' => 1],
            ['due_on' => '2099-02-20', 'principal_amount' => 60, 'interest_amount' => 0, 'fee_amount' => 0],
        ]);
        $txId = $this->transaction(-46, 'EUR');
        $candidates = $this->service->candidates($this->supplierId, $txId);
        self::assertSame([$item], array_column($candidates, 'id'));
        self::assertSame('EUR', $candidates[0]['currency']);
        self::assertFalse($candidates[0]['requires_payment_components']);

        $part = $this->service->match($this->supplierId, $txId, $item, null, [], true);
        self::assertEqualsWithDelta(60.0, (float) $part['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:1196.00:EUR:46.00',
            '325:debit:1000.00:EUR:40.00',
            '562:debit:130.00::',
            '568:debit:26.00::',
            '563:debit:40.00::',
        ], $this->bankCurrencyLines($txId));
        $allocation = $this->items->allocations($this->supplierId, $item)[0];
        self::assertEquals(40, $allocation['amount']);
        self::assertEquals(5, $allocation['interest_amount']);
        self::assertEquals(1, $allocation['fee_amount']);

        $lastTx = $this->transaction(-60, 'EUR', '2099-02-20');
        $last = $this->service->match($this->supplierId, $lastTx, $item, null, [], true);
        self::assertEqualsWithDelta(0.0, (float) $last['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:1680.00:EUR:60.00',
            '325:debit:1500.00:EUR:60.00',
            '563:debit:180.00::',
        ], $this->bankCurrencyLines($lastTx));
    }

    public function testEuroGainAndComponentsArePairedInSingleEntryForm(): void
    {
        $this->enableEuroStatement();
        Bootstrap::buildContainer()->get(EntryFormService::class)
            ->seedInstallationDefault($this->supplierId, EntryForm::Single);
        $item = $this->postedItem(['kind' => 'loan', 'amount' => 100, 'currency' => 'EUR', 'exchange_rate' => 30]);
        $txId = $this->transaction(-46, 'EUR');
        $result = $this->service->match($this->supplierId, $txId, $item, null, [], true,
            ['principal_amount' => 40, 'interest_amount' => 5, 'fee_amount' => 1]);
        self::assertSame(60.0, (float) $result['remaining_amount']);
        self::assertEqualsCanonicalizing([
            '221:credit:1196.00:EUR:46.00',
            '325:debit:1200.00:EUR:40.00',
            '562:debit:130.00::',
            '568:debit:26.00::',
            '663:credit:160.00::',
        ], $this->bankCurrencyLines($txId));
    }

    public function testEuroBankMatchAcceptsVerifiedComponentsAndRejectsAnEmailNotice(): void
    {
        $this->enableEuroStatement();
        $item = $this->postedItem(['kind' => 'loan', 'title' => 'Syntetický úvěr bez kalendáře',
            'amount' => 100, 'currency' => 'EUR', 'exchange_rate' => 25]);
        $txId = $this->transaction(-108, 'EUR');
        $components = ['principal_amount' => 100, 'interest_amount' => 7, 'fee_amount' => 1];
        $candidates = $this->service->candidates($this->supplierId, $txId, 'bez kalendáře');
        self::assertTrue($candidates[0]['requires_payment_components']);
        $notice = $this->transaction(-108, 'EUR');
        $this->pdo->prepare("UPDATE bank_transactions SET source = 'email_notice' WHERE id = ?")->execute([$notice]);
        self::assertSame([], $this->service->candidates($this->supplierId, $notice, 'bez kalendáře'));
        try {
            $this->service->match($this->supplierId, $notice, $item, null, [], true, $components);
            self::fail('Avízo nesmí uhradit závazek.');
        } catch (OtherItemException $e) {
            self::assertSame('foreign_payment_currency', $e->errorCode);
        }
        self::assertSame([], $this->bankCurrencyLines($notice));

        foreach ([
            'eur_components_required' => null,
            'invalid_payment_components' => array_replace($components, ['interest_amount' => null]),
        ] as $code => $input) {
            try {
                $this->service->match($this->supplierId, $txId, $item, null, [], true, $input);
                self::fail('Složky úhrady musí být doloženy.');
            } catch (OtherItemException $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
        self::assertSame([], $this->bankCurrencyLines($txId));

        $result = $this->service->match($this->supplierId, $txId, $item, null, [], true, $components);
        self::assertEqualsWithDelta(0.0, (float) $result['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:2808.00:EUR:108.00',
            '325:debit:2500.00:EUR:100.00',
            '562:debit:182.00::',
            '568:debit:26.00::',
            '563:debit:100.00::',
        ], $this->bankCurrencyLines($txId));

        $interestTx = $this->transaction(-7, 'EUR', '2099-02-20');
        $interest = $this->service->match($this->supplierId, $interestTx, $item, null, [], true,
            ['principal_amount' => 0, 'interest_amount' => 7, 'fee_amount' => 0]);
        self::assertEqualsWithDelta(0.0, (float) $interest['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:196.00:EUR:7.00',
            '562:debit:196.00::',
        ], $this->bankCurrencyLines($interestTx));
    }

    public function testBalanceItemFromJournalLineIsPostedAgainstItsAccount(): void
    {
        $id = $this->balanceItem(1000.0);
        $txId = $this->transaction(-1000);

        $result = $this->service->match($this->supplierId, $txId, $id, null, [], true);

        self::assertEqualsWithDelta(0.0, (float) $result['remaining_amount'], 0.001);
        self::assertContains('325:debit:1000.00', $this->bankLines($txId), 'Bez zaúčtování by saldokonto ukazovalo dluh dál.');
    }

    public function testEuroMatchSettlesAdoptedLoanWithoutPostingItsDraw(): void
    {
        $this->enableEuroStatement();
        $id = $this->balanceItem(2475.0, 'EUR');
        $item = $this->items->get($this->supplierId, $id);
        self::assertSame('confirmed', $item['status']);
        self::assertNull($item['journal_entry_id']);
        self::assertSame('461', $item['account_code']);

        $txId = $this->transaction(-41, 'EUR');
        $candidates = $this->service->candidates($this->supplierId, $txId, 'Syntetický zůstatek');
        self::assertSame([$id], array_column($candidates, 'id'));
        self::assertTrue($candidates[0]['requires_payment_components']);
        $result = $this->service->match($this->supplierId, $txId, $id, null, [], true,
            ['principal_amount' => 40, 'interest_amount' => 1, 'fee_amount' => 0]);

        self::assertEqualsWithDelta(60.0, (float) $result['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:1066.00:EUR:41.00',
            '461:debit:990.00:EUR:40.00',
            '562:debit:26.00::',
            '563:debit:50.00::',
        ], $this->bankCurrencyLines($txId));
        $container = Bootstrap::buildContainer();
        $journal = $container->get(JournalEntryRepository::class);
        self::assertNull($journal->findBySource($this->supplierId, 'other_item', $id));

        $bank = $container->get(BankPostingService::class);
        $entryId = (int) $journal->findBySource($this->supplierId, 'bank', $txId)['id'];
        foreach ([
            fn () => $bank->prepareRepostLines($this->supplierId, $txId, [], true),
            fn () => $bank->prepareEntryDeletion($this->supplierId, $txId, $entryId, []),
            fn () => $bank->repostMatchedInPlace($this->supplierId, $txId),
        ] as $rewrite) {
            try {
                $rewrite();
                self::fail('Párování v EUR se opravuje stornem.');
            } catch (PostingException $e) {
                self::assertSame('foreign_payment_managed', $e->errorCode);
            }
        }
    }

    public function testBalanceItemRejectsPaymentPostedElsewhere(): void
    {
        $id = $this->balanceItem(1000.0);
        $txId = $this->transaction(-1000);
        $this->postElsewhere($txId);

        self::assertSame([], $this->service->candidates($this->supplierId, $txId, 'Syntetický zůstatek'));
        try {
            $this->service->match($this->supplierId, $txId, $id, null, [], true);
            self::fail('Pohyb zaúčtovaný jinam nesmí uhradit položku ze zůstatku.');
        } catch (OtherItemException $e) {
            self::assertSame('payment_not_posted', $e->errorCode);
        }
    }

    public function testPaymentPostedElsewhereIsNotOfferedForPostedItem(): void
    {
        $this->postedItem();
        $txId = $this->transaction(-1200);
        $this->postElsewhere($txId);
        self::assertSame([], $this->service->candidates($this->supplierId, $txId, 'Syntetické'));
    }

    public function testPennyAboveDebtIsNotLeftOnTheAccount(): void
    {
        $item = $this->postedItem();
        $txId = $this->transaction(-1200.01);
        try {
            $this->service->match($this->supplierId, $txId, $item, null, [], true);
            self::fail('Haléř navíc by zůstal viset na účtu položky.');
        } catch (OtherItemException $e) {
            self::assertSame('payment_exceeds_item', $e->errorCode);
        }
        self::assertSame([], $this->bankLines($txId));
    }

    public function testTaxEvidenceAllocatesOnlyDebtFromLargerPayment(): void
    {
        $item = $this->postedItem();
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplierId]);
        $this->pdo->prepare('UPDATE other_items SET journal_entry_id = NULL WHERE id = ?')->execute([$item]);
        $result = $this->service->match($this->supplierId, $this->transaction(-1500), $item, null, [], true);
        self::assertEqualsWithDelta(0.0, (float) $result['remaining_amount'], 0.001);
    }

    public function testEveryOriginalItemOfASplitPaymentRemainsAvailableAfterReversal(): void
    {
        $first = $this->postedItem(['amount' => 300]);
        $second = $this->postedItem(['amount' => 400]);
        $txId = $this->transaction(-700);
        foreach ([[$first, 300], [$second, 400]] as [$id, $amount]) {
            $this->pdo->prepare(
                "INSERT INTO other_item_allocations (supplier_id, other_item_id, bank_transaction_id, amount, payment_on, reversed_on)
                 VALUES (?, ?, ?, ?, '2099-01-20', '2099-01-21')"
            )->execute([$this->supplierId, $id, $txId, $amount]);
        }
        $offered = array_column($this->service->candidates($this->supplierId, $txId, 'Syntetické'), 'id');
        sort($offered);
        self::assertSame([$first, $second], $offered);
    }

    public function testEuroItemPaidFromCzkAccountReleasesCarryingAndRealisesFxDifference(): void
    {
        $this->euroRates();
        $item = $this->postedItem(['title' => 'Syntetický EUR úrok', 'amount' => 100, 'currency' => 'EUR', 'exchange_rate' => 25]);
        $txId = $this->transaction(-1310);
        $candidates = $this->service->candidates($this->supplierId, $txId, 'EUR úrok');
        self::assertSame([$item], array_column($candidates, 'id'));
        self::assertTrue($candidates[0]['requires_foreign_amount']);
        self::assertSame([], array_column($candidates[0]['match_reasons'], null), 'Kč a EUR se podle částky neshodují.');
        $offered = array_column(array_filter($this->items->paymentCandidates($this->supplierId, $item, '', 20),
            static fn (array $row): bool => $row['currency'] === 'CZK'), 'id');
        self::assertSame([$txId], $offered, 'Detail eurové položky nabízí i nezaúčtovaný korunový pohyb.');

        foreach ([
            'foreign_amount_required' => null,
            'foreign_payment_rate_implausible' => 5,
        ] as $code => $amount) {
            try {
                $this->service->match($this->supplierId, $txId, $item, null, [], true, null, $amount);
                self::fail('Korunová úhrada potřebuje věrohodnou částku v EUR.');
            } catch (OtherItemException $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
        self::assertSame([], $this->bankCurrencyLines($txId));

        $part = $this->service->match($this->supplierId, $txId, $item, null, [], true, null, 50);
        self::assertEqualsWithDelta(50.0, (float) $part['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:1310.00::',
            '325:debit:1250.00:EUR:50.00',
            '563:debit:60.00::',
        ], $this->bankCurrencyLines($txId));
        $allocation = $this->items->allocations($this->supplierId, $item)[0];
        self::assertEquals(50, $allocation['amount']);
        self::assertSame(1250.0, $allocation['principal_czk']);
        $balance = new OtherItemForeignBalance($this->db);
        self::assertSame(['amount' => 50.0, 'amount_czk' => 1250.0], $balance->beforePayment($this->supplierId, $part, '2099-01-21'));

        $czkItem = $this->postedItem(['amount' => 5000]);
        self::assertNotContains($txId, array_column($this->items->paymentCandidates($this->supplierId, $czkItem, '', 20), 'id'),
            'Korunový pohyb eurové úhrady je spotřebovaný celý.');
        try {
            $this->items->allocate($this->supplierId, $czkItem, ['bank_transaction_id' => $txId, 'amount' => 100], null);
            self::fail('Zbytek korunového pohybu v Kč neexistuje.');
        } catch (OtherItemException $e) {
            self::assertSame('payment_used', $e->errorCode);
        }

        $lastTx = $this->transaction(-1200, 'CZK', '2099-02-20');
        $last = $this->service->match($this->supplierId, $lastTx, $item, null, [], true, null, 50);
        self::assertEqualsWithDelta(0.0, (float) $last['remaining_amount'], 0.001);
        self::assertEqualsCanonicalizing([
            '221:credit:1200.00::',
            '325:debit:1250.00:EUR:50.00',
            '663:credit:50.00::',
        ], $this->bankCurrencyLines($lastTx));
        self::assertSame(['amount' => 0.0, 'amount_czk' => 0.0], $balance->beforePayment($this->supplierId, $last, '2099-02-21'));
    }

    public function testCzkPaymentOfEuroInstallmentConvertsComponentsAtTheBankRate(): void
    {
        $this->euroRates();
        $item = $this->postedItem(['kind' => 'loan', 'title' => 'Syntetický EUR úvěr', 'amount' => 100,
            'currency' => 'EUR', 'exchange_rate' => 25]);
        $txId = $this->transaction(-1300);
        $result = $this->service->match($this->supplierId, $txId, $item, null, [], true,
            ['principal_amount' => 40, 'interest_amount' => 9, 'fee_amount' => 1]);
        self::assertEqualsWithDelta(60.0, (float) $result['remaining_amount'], 0.001);
        // Kurz banky 1 300 Kč / 50 EUR = 26 Kč/EUR: úrok 234 Kč, poplatek 26 Kč, jistina 1 040 Kč proti účetní hodnotě 1 000 Kč.
        self::assertEqualsCanonicalizing([
            '221:credit:1300.00::',
            '325:debit:1000.00:EUR:40.00',
            '562:debit:234.00::',
            '568:debit:26.00::',
            '563:debit:40.00::',
        ], $this->bankCurrencyLines($txId));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOneEuroMovementSettlesSeveralItemsWithPerItemProofAndJointReversal(bool $single): void
    {
        $this->enableEuroStatement();
        if ($single) {
            Bootstrap::buildContainer()->get(EntryFormService::class)->seedInstallationDefault($this->supplierId, EntryForm::Single);
        }
        $first = $this->postedItem(['title' => 'Syntetický úrok leden', 'amount' => 100, 'currency' => 'EUR', 'exchange_rate' => 25]);
        $second = $this->postedItem(['title' => 'Syntetický úrok únor', 'amount' => 30, 'currency' => 'EUR', 'exchange_rate' => 27]);
        $txId = $this->transaction(-130, 'EUR');
        $candidates = $this->service->candidates($this->supplierId, $txId, 'Syntetický úrok');
        self::assertEqualsCanonicalizing([$first, $second], array_column($candidates, 'id'));
        self::assertFalse($candidates[0]['requires_foreign_amount']);

        try {
            $this->service->match($this->supplierId, $txId, $first, null, [], true, null, 100,
                [['other_item_id' => $second, 'foreign_amount' => 20]]);
            self::fail('Úhrady položek musí dát dohromady celý eurový pohyb.');
        } catch (OtherItemException $e) {
            self::assertSame('foreign_payment_amount', $e->errorCode);
        }
        self::assertSame([], $this->bankCurrencyLines($txId));

        $result = $this->service->match($this->supplierId, $txId, $first, null, [], true, null, 100,
            [['other_item_id' => $second, 'foreign_amount' => 30]]);
        self::assertEqualsWithDelta(0.0, (float) $result['remaining_amount'], 0.001);
        // Banka 130 EUR x 26 = 3 380 Kč, odúčtováno 2 500 + 810 Kč, kurzová ztráta 70 Kč.
        self::assertEqualsCanonicalizing([
            '221:credit:3380.00:EUR:130.00',
            '325:debit:3310.00:EUR:130.00',
            '563:debit:70.00::',
        ], $this->bankCurrencyLines($txId));
        $balance = new OtherItemForeignBalance($this->db);
        foreach ([$first, $second] as $id) {
            $item = $this->items->get($this->supplierId, $id);
            self::assertEqualsWithDelta(0.0, (float) $item['remaining_amount'], 0.001);
            self::assertSame(['amount' => 0.0, 'amount_czk' => 0.0], $balance->beforePayment($this->supplierId, $item, '2099-01-21'));
        }
        $allocation = $this->items->allocations($this->supplierId, $second)[0];
        self::assertSame(810.0, $allocation['principal_czk']);
        self::assertSame(2, $allocation['fx_entry_items']);
        self::assertTrue(OtherItemPaymentMatchReader::byTransactions($this->pdo, $this->supplierId, [$txId])[$txId][0]['whole_movement']);

        $this->items->unallocate($this->supplierId, $second, (int) $allocation['id']);
        self::assertSame([], $this->bankCurrencyLines($txId), 'Storno zruší celý zápis pohybu.');
        foreach ([[$first, 100.0, 2500.0], [$second, 30.0, 810.0]] as [$id, $eur, $czk]) {
            $item = $this->items->get($this->supplierId, $id);
            self::assertEqualsWithDelta($eur, (float) $item['remaining_amount'], 0.001);
            self::assertSame(['amount' => $eur, 'amount_czk' => $czk], $balance->beforePayment($this->supplierId, $item, '2099-01-21'));
        }
    }

    /** Předpis na řádku ručního zápisu, jako položka založená ze zůstatku při převodu. */
    private function balanceItem(float $amount, string $currency = 'CZK'): int
    {
        $period = (int) Bootstrap::buildContainer()->get(AccountingPeriodRepository::class)->findByYear($this->supplierId, 2099)['id'];
        $accounts = $this->pdo->prepare(
            'SELECT account_code, id FROM chart_of_accounts WHERE supplier_id = ? AND account_code IN (?, ?)'
        );
        $euro = $currency === 'EUR';
        $debit = $euro ? '221' : '518';
        $credit = $euro ? '461' : '325';
        $foreign = $euro ? ['currency_code' => 'EUR', 'fx_rate' => 24.75, 'amount_foreign' => $amount / 24.75] : [];
        $accounts->execute([$this->supplierId, $debit, $credit]);
        $map = $accounts->fetchAll(PDO::FETCH_KEY_PAIR);
        $entry = Bootstrap::buildContainer()->get(JournalEntryRepository::class)->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $period, 'entry_date' => '2099-01-01',
            'document_no' => 'ZUSTATEK-1', 'description' => 'Syntetický zůstatek', 'source_type' => 'manual',
            'source_id' => null, 'posted_at' => '2099-01-01 00:00:00', 'posted_by' => null,
        ], [
            ['account_id' => (int) $map[$debit], 'side' => 'debit', 'amount' => $amount] + $foreign,
            ['account_id' => (int) $map[$credit], 'side' => 'credit', 'amount' => $amount] + $foreign,
        ]);
        $line = $this->pdo->prepare('SELECT id FROM journal_entry_lines WHERE entry_id = ? AND side = "credit"');
        $line->execute([$entry]);
        $settlement = Bootstrap::buildContainer()->get(JournalSettlementService::class);
        return (int) $settlement->createOtherItem($this->supplierId, [
            'line_id' => (int) $line->fetchColumn(), 'amount' => $amount, 'title' => 'Syntetický zůstatek',
        ], null)['item']['id'];
    }

    private function postElsewhere(int $txId): void
    {
        Bootstrap::buildContainer()->get(BankPostingService::class)->postManual($this->supplierId, $txId,
            ['debit_account_code' => '518', 'credit_account_code' => '221'], []);
    }

    /** @param array<string,mixed> $changes */
    private function postedItem(array $changes = []): int
    {
        $draft = $this->items->create($this->supplierId, array_replace([
            'side' => 'payable', 'kind' => 'rent', 'title' => 'Syntetické nájemné',
            'issued_on' => '2099-01-01', 'accounting_on' => '2099-01-01',
            'due_on' => '2099-01-20', 'currency' => 'CZK', 'amount' => 1200,
            'counter_account_code' => '518',
        ], $changes), null);
        $this->items->post($this->supplierId, (int) $draft['id'], null);
        return (int) $draft['id'];
    }

    private function enableEuroStatement(): void
    {
        $this->pdo->prepare("UPDATE bank_statements SET currency = 'EUR', account_number = '3000000004' WHERE id = ?")
            ->execute([$this->statementId]);
        $this->pdo->prepare(
            "INSERT INTO supplier_bank_accounts (supplier_id, account_canonical, account_number, bank_code, bank_code_norm, currency)
             VALUES (?, '3000000004', '3000000004', '0100', '0100', 'EUR')"
        )->execute([$this->supplierId]);
        $this->pdo->exec(
            "INSERT INTO exchange_rates (rate_date, currency_code, rate)
             VALUES ('2099-01-20', 'EUR', 26), ('2099-02-20', 'EUR', 28) ON DUPLICATE KEY UPDATE rate = VALUES(rate)"
        );
    }

    private function euroRates(): void
    {
        $this->pdo->exec(
            "INSERT INTO exchange_rates (rate_date, currency_code, rate)
             VALUES ('2099-01-20', 'EUR', 26), ('2099-02-20', 'EUR', 28) ON DUPLICATE KEY UPDATE rate = VALUES(rate)"
        );
    }

    private function transaction(float $amount, string $currency = 'CZK', string $date = '2099-01-20'): int
    {
        $this->pdo->prepare(
            'INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, match_status, counterparty_name, description)
             VALUES (?, ?, ?, ?, "unmatched", "Syntetický partner", "Syntetická platba")'
        )->execute([$this->statementId, $date, $amount, $currency]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<string> řádky živého bankovního zápisu jako „účet:strana:částka" (bez analytiky) */
    private function bankLines(int $txId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT CONCAT(SUBSTRING_INDEX(a.account_code, '.', 1), ':', l.side, ':', CAST(l.amount AS CHAR))
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.supplier_id = ? AND e.source_type = 'bank' AND e.source_id = ? AND e.reversed_by IS NULL
              ORDER BY l.id"
        );
        $stmt->execute([$this->supplierId, $txId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> */
    private function bankCurrencyLines(int $txId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT CONCAT(LEFT(a.account_code, 3), ':', l.side, ':', SUM(l.amount), ':', COALESCE(l.currency_code, ''),
                           ':', COALESCE(CAST(SUM(l.amount_foreign) AS CHAR), ''))
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE e.supplier_id = ? AND e.source_type = 'bank' AND e.source_id = ? AND e.reversed_by IS NULL
              GROUP BY LEFT(a.account_code, 3), l.side, l.currency_code"
        );
        $stmt->execute([$this->supplierId, $txId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
