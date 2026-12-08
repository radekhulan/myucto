<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Report;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Vat\VatClearingService;
use MyInvoice\Service\Report\ExternalVatFilingService;
use MyInvoice\Service\Report\VatClearingPreviewChanged;
use MyInvoice\Service\Tax\VatPaymentInstruction;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Přiznání k DPH a hlášení podaná mimo MyÚčto: zápis za rozsah období, ochrana
 * podaného období, zámek účtování a auditní stopa. Vyrovnání DPH podle náhledu
 * (VatClearingAssessment): jen vybrané `post`/`recompute`, před posunem zámku, bez zdvojení
 * cizího vyrovnání z převzatého deníku.
 */
#[Group('integration')]
final class ExternalVatFilingServiceTest extends TestCase
{
    private const TODAY = '2092-02-10';

    private Connection $db;
    private ExternalVatFilingService $service;
    private \Psr\Container\ContainerInterface $container;
    private int $supplierId = 0;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->service = $this->container->get(ExternalVatFilingService::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,is_vat_payer,vat_period)
            SELECT 'Synthetic external VAT filing','Test 1','Test','10000','external-vat@example.com',country_id,default_currency_id,default_vat_rate_id,1,'monthly' FROM supplier ORDER BY id LIMIT 1");
        $this->supplierId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testRangeIsRecordedAsFiledProtectedLockedAndAudited(): void
    {
        $lookup = $this->container->get(FiledVatPeriodLookup::class);
        self::assertNull($lookup->describe($this->supplierId, '2091-05-10'));

        $result = $this->service->record($this->supplierId, ['dphdp3', 'dphkh1'], 'monthly', '2091-01', '2091-12', null,
            'Podáno z předchozího programu', null, [], self::TODAY);

        self::assertCount(24, $result['created']);
        self::assertSame([], $result['skipped']);
        self::assertSame('přiznání k DPH za 5/2091', $lookup->describe($this->supplierId, '2091-05-10'));
        self::assertSame('2091-12-31', $this->container->get(AccountingSupplierSettingsRepository::class)->getLockedUntil($this->supplierId));

        $row = $this->db->pdo()->prepare("SELECT status, submitted_at, submission_ref, summary_json FROM tax_submissions WHERE supplier_id=? AND form_code='dphdp3' AND period_year=2091 AND period_month=1");
        $row->execute([$this->supplierId]);
        $filed = $row->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('submitted', $filed['status']);
        self::assertSame('2091-02-26 00:00:00', $filed['submitted_at'], 'Bez data podání se uloží zákonný termín (25. 2. 2091 je neděle, posun na pondělí).');
        self::assertSame('Podáno mimo MyÚčto: Podáno z předchozího programu', $filed['submission_ref']);
        self::assertSame(ExternalVatFilingService::SOURCE, json_decode((string) $filed['summary_json'], true)['source']);

        $audit = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id=? AND action='report.submissions_recorded_outside'");
        $audit->execute([$this->supplierId]);
        $logged = json_decode((string) $audit->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(24, $logged['submission_ids']);
        self::assertSame('Podáno z předchozího programu', $logged['note']);
    }

    public function testAlreadyFiledAndUnfinishedPeriodsAreSkipped(): void
    {
        $this->service->record($this->supplierId, ['dphdp3'], 'monthly', '2091-11', '2091-11', null, 'První zápis', null, [], self::TODAY);

        $result = $this->service->record($this->supplierId, ['dphdp3'], 'monthly', '2091-11', '2092-02', '2092-02-01', 'Druhý zápis', null, [], self::TODAY);

        self::assertSame([[2091, 12], [2092, 1]], array_map(static fn (array $r): array => [$r['period_year'], $r['period_month']], $result['created']));
        self::assertSame(['already_filed', 'not_finished'], array_column($result['skipped'], 'reason'));
        self::assertSame('2092-02-01 00:00:00', $result['created'][0]['submitted_at']);
    }

    public function testQuarterlyRangeCoversTouchedQuarters(): void
    {
        $result = $this->service->record($this->supplierId, ['dphdp3'], 'quarterly', '2091-02', '2091-04', null, 'Čtvrtletní plátce', null, [], self::TODAY);

        self::assertSame([1, 2], array_column($result['created'], 'period_quarter'));
        self::assertSame('2091-04-25 00:00:00', $result['created'][0]['submitted_at'], 'Termín za 1. čtvrtletí je 25. dubna.');
    }

    public function testFilingDateBeforeEndOfRangeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->record($this->supplierId, ['dphdp3'], 'monthly', '2091-01', '2091-12', '2091-12-15', 'Chybné datum', null, [], self::TODAY);
    }

    // ── vyrovnání DPH ─────────────────────────────────────────────────────────

    private PostingService $posting;

    /** Firma s podvojným účetnictvím, osnovou s analytikami DPH a otevřeným rokem 2091. */
    private function doubleEntry(string $vatPeriod = 'monthly'): void
    {
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2091, '2091-01-01', '2091-12-31');
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry', vat_period = ?, is_vat_payer = 1, is_identified = 0,
                                   dic = 'CZ12345679', financial_office_code = '451' WHERE id = ?")
            ->execute([$vatPeriod, $this->supplierId]);
        $this->posting = $this->container->get(PostingService::class);
    }

    private function bookOutputVat(float $amount, string $date, int $sourceId): void
    {
        $this->posting->postDocument($this->supplierId, 'manual', $sourceId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '343.200', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => $date, 'description' => 'DPH na výstupu']);
    }

    private function bookClearing(float $amount, string $date, int $sourceId, bool $takenOver = false): void
    {
        $this->posting->postDocument($this->supplierId, 'manual', $sourceId, [
            ['account_code' => '343.200', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '343.900', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => $date, 'description' => 'Převod DPH']);
        if ($takenOver) {
            $this->takeOver($sourceId);
        }
    }

    private function takeOver(int $sourceId): void
    {
        $entry = $this->db->pdo()->query("SELECT id FROM journal_entries WHERE supplier_id = {$this->supplierId} AND source_type = 'manual' AND source_id = {$sourceId}")->fetchColumn();
        $this->db->pdo()->prepare("INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, 'journal_entry', ?, ?)")
            ->execute([$this->supplierId, 'synth|' . $sourceId, (int) $entry]);
    }

    /** @return list<array<string,mixed>> */
    private function clearingEntries(): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT id, entry_date, source_id FROM journal_entries WHERE supplier_id = ? AND source_type = 'vat_clearing' ORDER BY id");
        $stmt->execute([$this->supplierId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $options */
    private function recordReturns(string $periodicity, string $from, string $to, array $options): array
    {
        return $this->service->record($this->supplierId, ['dphdp3'], $periodicity, $from, $to, null,
            'Podáno z předchozího programu', null, [], self::TODAY, $options);
    }

    /** Náhled → klíč období → zápis s vyrovnáním podle náhledu. */
    private function previewFor(string $periodicity, string $from, string $to): array
    {
        $preview = $this->service->preview($this->supplierId, ['dphdp3'], $periodicity, $from, $to, self::TODAY);
        return [array_column($preview['periods'], null, 'period_key'), $preview['preview_hash']];
    }

    public function testClearingIsPostedAtPeriodEndBeforeLockAndLinkedToFiling(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920001);
        [$periods, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertSame('post', $periods['2091-03']['recommendation']);
        self::assertTrue($periods['2091-03']['preselected']);
        self::assertEqualsWithDelta(10000.00, $periods['2091-03']['settlement'], 0.001);
        self::assertEqualsWithDelta(10000.00, $periods['2091-03']['unsettled_balance'], 0.001);

        $result = $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => true]);

        self::assertSame('posted', $result['clearing'][0]['status']);
        $entries = $this->clearingEntries();
        self::assertCount(1, $entries);
        self::assertSame('2091-03-31', $entries[0]['entry_date'], 'Zúčtování ke konci období.');
        self::assertSame('2091-03-31', $result['locked_until'], 'Zámek se posunul až po zúčtování.');
        $run = $this->db->pdo()->prepare('SELECT trigger_source, submission_id FROM vat_clearing_runs WHERE supplier_id = ?');
        $run->execute([$this->supplierId]);
        $runRow = $run->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(VatClearingService::TRIGGER_EXTERNAL_FILED, $runRow['trigger_source']);
        self::assertSame($result['created'][0]['id'], (int) $runRow['submission_id'], 'Běh odkazuje na zapsané podání.');
    }

    public function testClearingInsidePeriodPostsNothingEvenWhenClientSendsTrue(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920011);
        $this->bookClearing(10000.00, '2091-03-31', 920012);
        [$periods, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertSame('already_cleared', $periods['2091-03']['recommendation']);
        self::assertFalse($periods['2091-03']['preselected']);
        self::assertSame('settlement', $periods['2091-03']['foreign'][0]['kind']);

        $result = $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => true]);

        self::assertSame('skipped', $result['clearing'][0]['status']);
        self::assertSame([], $this->clearingEntries());
    }

    public function testTakenOverPeriodClearedInNextMonthIsRefused(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920021);
        $this->takeOver(920021);
        $this->bookClearing(10000.00, '2091-04-20', 920022, true);
        [$periods, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertSame('foreign_found', $periods['2091-03']['recommendation']);
        self::assertTrue($periods['2091-03']['taken_over']);
        self::assertFalse($periods['2091-03']['preselected']);
        self::assertFalse($periods['2091-03']['foreign'][0]['inside_period']);

        $result = $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => true]);

        self::assertSame('skipped', $result['clearing'][0]['status']);
        self::assertSame('foreign_found', $result['clearing'][0]['recommendation']);
        self::assertSame([], $this->clearingEntries(), 'Server cizí vyrovnání nezdvojí.');
    }

    /**
     * POHODA převádí daň uvnitř období na vlastní analytiku 343.000 (ne na 343.900). Náhled
     * ji započte jako daň té analytiky a zbytek je přesně částka převodu: období je
     * vyrovnané zdrojem, nic se nezaúčtuje.
     */
    public function testTakenOverTransferToOwnAnalyticIsAlreadyCleared(): void
    {
        $this->doubleEntry();
        $accounts = $this->container->get(\MyInvoice\Repository\ChartOfAccountsRepository::class);
        $accounts->insert($this->supplierId, [
            'account_code' => '343.000', 'name' => 'DPH z převodu', 'account_type' => 'liability', 'normal_side' => null,
            'parent_id' => $accounts->findByCode($this->supplierId, '343')['id'],
        ]);
        $this->posting->postDocument($this->supplierId, 'manual', 920101, [
            ['account_code' => '343.100', 'side' => 'debit', 'amount' => 2503.00],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 2503.00],
        ], ['entry_date' => '2091-03-10', 'description' => 'DPH na vstupu']);
        $this->takeOver(920101);
        $this->posting->postDocument($this->supplierId, 'manual', 920102, [
            ['account_code' => '343.000', 'side' => 'debit', 'amount' => 2503.00],
            ['account_code' => '343.100', 'side' => 'credit', 'amount' => 2503.00],
        ], ['entry_date' => '2091-03-31', 'description' => 'Převod DPH']);
        $this->takeOver(920102);

        [$periods] = $this->previewFor('monthly', '2091-03', '2091-03');

        self::assertSame('already_cleared', $periods['2091-03']['recommendation']);
        self::assertSame('transfer', $periods['2091-03']['foreign'][0]['kind']);
        self::assertTrue($periods['2091-03']['foreign'][0]['inside_period']);
    }

    /**
     * POHODA daň na zúčtovací účet nepřevádí, platí ji bankou rovnou na 343.000. Převzaté
     * období uhrazené po konci na jiný účet 343 je vypořádané zdrojem: zúčtovací doklad
     * MyÚčta by daň převedl podruhé na 343.900.
     */
    public function testTakenOverPeriodPaidToSourceSettlementAccountIsForeign(): void
    {
        $this->doubleEntry();
        $accounts = $this->container->get(\MyInvoice\Repository\ChartOfAccountsRepository::class);
        $accounts->insert($this->supplierId, [
            'account_code' => '343.000', 'name' => 'DPH zúčtování s FÚ', 'account_type' => 'liability', 'normal_side' => null,
            'parent_id' => $accounts->findByCode($this->supplierId, '343')['id'],
        ]);
        $this->bookOutputVat(10000.00, '2091-03-10', 920111);
        $this->takeOver(920111);
        $this->posting->postDocument($this->supplierId, 'bank', 920112, [
            ['account_code' => '343.000', 'side' => 'debit', 'amount' => 10000.00],
            ['account_code' => '221', 'side' => 'credit', 'amount' => 10000.00],
        ], ['entry_date' => '2091-04-25', 'description' => 'Úhrada DPH']);

        [$periods] = $this->previewFor('monthly', '2091-03', '2091-03');

        self::assertSame('foreign_found', $periods['2091-03']['recommendation']);
        self::assertSame('payment', $periods['2091-03']['foreign'][0]['kind']);
        self::assertEqualsWithDelta(10000.00, $periods['2091-03']['foreign'][0]['amount'], 0.001);
    }

    public function testTakenOverPeriodWithoutForeignClearingIsOfferedButNotPreselected(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920031);
        $this->takeOver(920031);
        [$periods] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertSame('post', $periods['2091-03']['recommendation']);
        self::assertTrue($periods['2091-03']['taken_over']);
        self::assertFalse($periods['2091-03']['preselected']);
    }

    public function testLockedPeriodWithFiledReturnAllowsOnlyTheClearing(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920041);
        $this->container->get(AccountingSupplierSettingsRepository::class)->setLockedUntil($this->supplierId, '2091-06-30');
        [$periods, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertSame('post', $periods['2091-03']['recommendation']);
        self::assertTrue($periods['2091-03']['writable_lock_exception']);

        $result = $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => true]);

        self::assertSame('posted', $result['clearing'][0]['status']);
        self::assertCount(1, $this->clearingEntries());
        try {
            $this->bookOutputVat(10.00, '2091-03-31', 920042);
            self::fail('Výjimka ze zámku platí jen pro zúčtování DPH.');
        } catch (PostingException $e) {
            self::assertSame('date_locked', $e->errorCode);
        }
    }

    public function testLockedPeriodWithoutFilingIsBlocked(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920045);
        $this->container->get(AccountingSupplierSettingsRepository::class)->setLockedUntil($this->supplierId, '2091-06-30');

        $assessment = $this->container->get(\MyInvoice\Service\Accounting\Vat\VatClearingAssessment::class)
            ->assess($this->supplierId, 2091, 3, 'monthly');

        self::assertSame('blocked_locked', $assessment['recommendation'], 'Bez podaného přiznání výjimka neplatí.');
        self::assertSame('post', $assessment['content_recommendation']);
    }

    public function testChangedPreviewIsRejected(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920051);
        [, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');
        $this->bookOutputVat(500.00, '2091-03-20', 920052);

        $this->expectException(VatClearingPreviewChanged::class);
        $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => true]);
    }

    public function testQuarterOfTodayMonthlyPayerIsClearedAsQuarter(): void
    {
        $this->doubleEntry('monthly');
        $this->bookOutputVat(1000.00, '2091-01-10', 920061);
        $this->bookOutputVat(2000.00, '2091-03-10', 920062);
        [$periods, $hash] = $this->previewFor('quarterly', '2091-01', '2091-03');
        self::assertSame(['2091-Q1'], array_keys($periods));
        self::assertEqualsWithDelta(3000.00, $periods['2091-Q1']['settlement'], 0.001, 'Celé čtvrtletí, ne jen březen.');

        $this->recordReturns('quarterly', '2091-01', '2091-03', ['clearing' => ['2091-Q1' => true], 'preview_hash' => $hash, 'can_post' => true]);

        $entries = $this->clearingEntries();
        self::assertCount(1, $entries);
        self::assertSame(VatClearingService::sourceIdFor(2091, 3, 'quarterly'), (int) $entries[0]['source_id']);
    }

    public function testDeclaredTaxIsStoredComparedAndUsedForPayment(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920071);
        [$periods] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertNotNull($periods['2091-03']['tax_due'], 'Náhled nese daň podle přiznání MyÚčta.');

        $result = $this->recordReturns('monthly', '2091-03', '2091-03', ['declared' => ['2091-03' => '9500.00']]);

        $row = $this->db->pdo()->prepare('SELECT * FROM tax_submissions WHERE id = ?');
        $row->execute([$result['created'][0]['id']]);
        $submission = $row->fetch(\PDO::FETCH_ASSOC);
        $summary = json_decode((string) $submission['summary_json'], true);
        self::assertSame(9500.0, (float) $summary['declared_tax']);
        self::assertSame('9500.00', number_format((float) $result['declared'][0]['declared_tax'], 2, '.', ''));
        self::assertEqualsWithDelta(9500.00 - (float) $periods['2091-03']['tax_due'], (float) $result['declared'][0]['difference'], 0.001);
        // Daň podle přiznání MyÚčta se počítá z dokladů; ruční zápisy v deníku ji nemají.
        self::assertEqualsWithDelta(0.0, (float) $periods['2091-03']['tax_due'], 0.001);
        self::assertTrue($result['declared'][0]['warning'], 'Rozdíl nad 1 Kč se ukáže.');
        self::assertSame([], $this->clearingEntries(), 'Částka z EPO sama nic nezaúčtuje.');

        $payment = VatPaymentInstruction::describe($submission);
        self::assertEqualsWithDelta(9500.00, $payment['payable'], 0.001, 'Podání bez XML platí částku z EPO.');
        self::assertSame('12345679', $payment['variable_symbol']);
        self::assertNotNull($payment['account'], 'Účet finančního úřadu podle firmy.');
    }

    public function testWithoutPostingPermissionNothingIsPosted(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920081);
        [, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');

        $result = $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => false]);

        self::assertSame('forbidden', $result['clearing'][0]['status']);
        self::assertSame([], $this->clearingEntries());
        self::assertCount(1, $result['created'], 'Podání se zapsalo, vyrovnání převezme kontrola uzávěrky.');
    }

    public function testRepeatedRecordingDoesNotDuplicateClearing(): void
    {
        $this->doubleEntry();
        $this->bookOutputVat(10000.00, '2091-03-10', 920091);
        [, $hash] = $this->previewFor('monthly', '2091-03', '2091-03');
        $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hash, 'can_post' => true]);

        [$periods, $hashAgain] = $this->previewFor('monthly', '2091-03', '2091-03');
        self::assertTrue($periods['2091-03']['already_filed']);
        self::assertSame('already_cleared', $periods['2091-03']['recommendation']);
        $again = $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'preview_hash' => $hashAgain, 'can_post' => true]);

        self::assertSame('already_filed', $again['skipped'][0]['reason']);
        self::assertSame([], $again['clearing']);
        self::assertCount(1, $this->clearingEntries());
    }

    public function testClearingRequiresPreviewHash(): void
    {
        $this->doubleEntry();
        $this->expectException(\InvalidArgumentException::class);
        $this->recordReturns('monthly', '2091-03', '2091-03', ['clearing' => ['2091-03' => true], 'can_post' => true]);
    }
}
