<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Setup;

use MyInvoice\Service\Accounting\Bank\BankAnalyticResolver;
use MyInvoice\Service\Accounting\SaldoAccounts;
use MyInvoice\Service\Automation\RuleProposalService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Bankovní návrhy asistenta nastavení: úhrady dokladů se nenavrhují a pravidlo vznikne
 * jen tam, kde ušetří práci. Data jsou syntetická, účty protistran jen testovací.
 */
#[Group('integration')]
final class SetupBankRuleProposalsTest extends BankPostingTestCase
{
    private RuleProposalService $proposals;
    private int $statementId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proposals = $this->container->get(RuleProposalService::class);
        $this->statementId = $this->statement();
    }

    public function testSaldoAccountsCompareBySyntheticPrefix(): void
    {
        self::assertTrue(SaldoAccounts::isSaldo('311'));
        self::assertTrue(SaldoAccounts::isSaldo('311.000'));
        self::assertTrue(SaldoAccounts::isSaldo('321.200'));
        self::assertTrue(SaldoAccounts::isSaldo('325100'));
        self::assertFalse(SaldoAccounts::isSaldo('331.000'));
        self::assertFalse(SaldoAccounts::isSaldo('336'));
        self::assertFalse(SaldoAccounts::isSaldo('221.100'));
        self::assertFalse(SaldoAccounts::isSaldo('518'));
        self::assertFalse(SaldoAccounts::isSaldo(null));
    }

    public function testValidateRejectsSaldoAnalyticAccounts(): void
    {
        foreach ([['221.100', '311.000'], ['321.200', '221.100'], ['221.100', '311D']] as [$debit, $credit]) {
            try {
                $this->proposals->validate($this->supplierId, [
                    'name' => 'Úhrada', 'direction' => 'incoming', 'counterparty_account' => '1000000005',
                    'debit_account_code' => $debit, 'credit_account_code' => $credit,
                ]);
                self::fail("Účet {$debit}/{$credit} musí být odmítnut jako saldokonto.");
            } catch (\InvalidArgumentException $e) {
                self::assertSame('saldo_forbidden', $e->getMessage());
            }
        }
    }

    public function testInvoicePaymentsAreNeverProposed(): void
    {
        $account = '1000000005';
        foreach ([-2, -3, -4, -5] as $monthsAgo) {
            $tx = $this->tx($account, 1210.0, $monthsAgo);
            $this->postBank($tx, '221.100', '311D', 1210.0);
        }
        $this->tx($account, 1210.0, -1);

        foreach ([false, true] as $worthwhile) {
            self::assertNull($this->cluster($account, $worthwhile));
        }
    }

    public function testRecurringPaymentWithOpenTransactionIsProposedWithComputedConfidence(): void
    {
        $account = '2000000018';
        foreach ([-2, -3, -4, -5, -6, -7, -8, -9, -10] as $monthsAgo) {
            $tx = $this->tx($account, -500.0, $monthsAgo);
            $this->postBank($tx, '518.990', '221.100', 500.0);
        }
        $odd = $this->tx($account, -520.0, -11);
        $this->postBank($odd, '501.900', '221.100', 520.0);
        $this->tx($account, -500.0, -1);

        $cluster = $this->cluster($account, true);
        self::assertNotNull($cluster);
        self::assertSame('518.990', $cluster['proposal']['debit_account_code']);
        self::assertSame('221', $cluster['proposal']['credit_account_code']);
        self::assertSame('Syntetická protistrana', $cluster['proposal']['name']);
        self::assertSame([375.0, 650.0], [$cluster['proposal']['amount_min'], $cluster['proposal']['amount_max']]);
        self::assertSame(0.9, $cluster['confidence']);
        self::assertSame(9, $cluster['agreeing_count']);
        self::assertSame(10, $cluster['posted_count']);
        self::assertSame(1, $cluster['open_recent_count']);
        self::assertSame(5520.0, $cluster['amount_total']);
        self::assertCount(3, $cluster['recent_samples']);
    }

    public function testPaymentsPostedAsInvoiceSettlementWithFeeAreNotProposed(): void
    {
        $account = '2000000050';
        $this->postLines($this->tx($account, 1000.0, -5), [['221.100', 'debit', 1000.0], ['568', 'credit', 1000.0]]);
        foreach ([-2, -3, -4] as $monthsAgo) {
            $this->postLines($this->tx($account, 990.0, $monthsAgo), [
                ['221.100', 'debit', 990.0], ['568', 'debit', 10.0], ['311D', 'credit', 1000.0],
            ]);
        }
        $this->tx($account, 990.0, -1);

        foreach ([false, true] as $worthwhile) {
            self::assertNull($this->cluster($account, $worthwhile));
        }
    }

    public function testInstalmentsPostedOnSeveralLinesAreNotProposed(): void
    {
        $account = '2000000069';
        $this->postBank($this->tx($account, -1000.0, -5), '518.990', '221.100', 1000.0);
        foreach ([-2, -3, -4] as $monthsAgo) {
            $this->postLines($this->tx($account, -1000.0, $monthsAgo), [
                ['518.990', 'debit', 900.0], ['568', 'debit', 100.0], ['221.100', 'credit', 1000.0],
            ]);
        }
        $this->tx($account, -1000.0, -1);

        foreach ([false, true] as $worthwhile) {
            self::assertNull($this->cluster($account, $worthwhile));
        }
        self::assertGreaterThan(0, $this->proposals->analyze($this->supplierId, 60, true)['skipped']['inconsistent']);
    }

    public function testBankSideIsPlainSyntheticSoOtherOwnAccountGetsItsAnalytic(): void
    {
        $other = '1800000002';
        $this->ownAccount(self::ACCOUNT, '981');
        $this->ownAccount($other, '982');
        $resolver = $this->container->get(BankAnalyticResolver::class);
        $bankA = $resolver->analyticCodeFor($this->supplierId, ['recipient_account' => self::ACCOUNT, 'recipient_bank' => self::BANK_CODE]);
        self::assertSame('221.981', $bankA);

        $account = '2000000018';
        foreach ([-2, -3, -4] as $monthsAgo) {
            $this->postBank($this->tx($account, -700.0, $monthsAgo), '518.990', $bankA, 700.0);
        }
        $this->tx($account, -700.0, -1);
        $cluster = $this->cluster($account, true);
        self::assertNotNull($cluster);
        self::assertSame('221', $cluster['proposal']['credit_account_code']);
        $this->proposals->validate($this->supplierId, $cluster['proposal']);

        $lines = $resolver->apply($this->supplierId, ['recipient_account' => $other, 'recipient_bank' => self::BANK_CODE], [
            ['account_code' => $cluster['proposal']['debit_account_code'], 'side' => 'debit', 'amount' => 700.0],
            ['account_code' => $cluster['proposal']['credit_account_code'], 'side' => 'credit', 'amount' => 700.0],
        ]);
        self::assertSame('221.982', $lines[1]['account_code'], 'Pohyb z druhého vlastního účtu patří na jeho analytiku.');
    }

    public function testRuleWithoutOpenWorkOrRecentActivityIsNotProposed(): void
    {
        $allPosted = '2000000026';
        foreach ([-1, -2, -3] as $monthsAgo) {
            $this->postBank($this->tx($allPosted, -300.0, $monthsAgo), '518.990', '221.100', 300.0);
        }
        self::assertNotNull($this->cluster($allPosted, false));
        self::assertNull($this->cluster($allPosted, true));

        $stale = '2000000034';
        foreach ([-14, -15, -16] as $monthsAgo) {
            $this->postBank($this->tx($stale, -300.0, $monthsAgo), '518.990', '221.100', 300.0);
        }
        $this->tx($stale, -300.0, -13);
        self::assertNull($this->cluster($stale, true));

        $rare = '2000000042';
        $this->postBank($this->tx($rare, -300.0, -2), '518.990', '221.100', 300.0);
        $this->tx($rare, -300.0, -1);
        self::assertNull($this->cluster($rare, true));
    }

    public function testVariableSymbolClusterNeedsThreeDifferentMonths(): void
    {
        $sameMonth = '7700012345';
        foreach ([0, 1, 2] as $day) {
            $tx = $this->tx(null, -800.0, -2, ['variable_symbol' => $sameMonth, 'day' => 5 + $day]);
            $this->postBank($tx, '518.990', '221.100', 800.0);
        }
        $this->tx(null, -800.0, -2, ['variable_symbol' => $sameMonth, 'day' => 20]);
        self::assertNull($this->clusterByKey('out:vs:' . $sameMonth, true));

        $monthly = '7700054321';
        foreach ([-2, -3, -4] as $monthsAgo) {
            $this->postBank($this->tx(null, -800.0, $monthsAgo, ['variable_symbol' => $monthly]), '518.990', '221.100', 800.0);
        }
        $this->tx(null, -800.0, -1, ['variable_symbol' => $monthly]);
        self::assertNotNull($this->clusterByKey('out:vs:' . $monthly, true));
    }

    /**
     * Reference z výpisu delší než VS (sloupec pravidla má 10 znaků) nesmí být kritériem:
     * založení pravidla by skončilo chybou 1406 a zkrácená by chytala jiné platby. Shluk
     * i návrh pak stojí na textu zprávy a pravidlo jde založit.
     */
    public function testReferenceLongerThanVariableSymbolIsNotRuleCriterion(): void
    {
        $reference = '770001234567890';
        foreach ([-2, -3, -4] as $monthsAgo) {
            $this->postBank($this->tx(null, -800.0, $monthsAgo, ['variable_symbol' => $reference]), '518.990', '221.100', 800.0);
        }
        $this->tx(null, -800.0, -1, ['variable_symbol' => $reference]);

        self::assertNull($this->clusterByKey('out:vs:' . $reference, false));
        $cluster = $this->clusterByKey('out:message:synteticka platba', false);
        self::assertNotNull($cluster);
        self::assertNull($cluster['proposal']['variable_symbol']);
        self::assertSame('synteticka platba', $cluster['proposal']['message_contains']);

        $result = $this->proposals->apply($this->supplierId, $this->userId, [$cluster['proposal']], false, true);
        self::assertSame(1, $result['created']);
    }

    /** @param array<string,mixed> $over */
    private function tx(?string $account, float $amount, int $monthsAgo, array $over = []): int
    {
        $date = (new \DateTimeImmutable('first day of this month'))
            ->modify(($monthsAgo >= 0 ? '+' : '') . $monthsAgo . ' months')
            ->modify('+' . (int) ($over['day'] ?? 9) . ' days');
        return $this->transaction($this->statementId, $amount, [
            'posted_at' => $date->format('Y-m-d'),
            'counterparty_account' => $account,
            'counterparty_bank' => $account !== null ? '0100' : null,
            'counterparty_name' => 'Syntetická protistrana',
            'description' => 'Syntetická platba',
            'variable_symbol' => $over['variable_symbol'] ?? null,
        ]);
    }

    private function postBank(int $txId, string $debit, string $credit, float $amount): void
    {
        $this->postLines($txId, [[$debit, 'debit', $amount], [$credit, 'credit', $amount]]);
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    private function postLines(int $txId, array $lines): void
    {
        foreach ($lines as $line) {
            $this->ensureAccount($line[0]);
        }
        $map = $this->accounts->codeToIdMap($this->supplierId, null, true);
        $this->journal->insert([
            'supplier_id' => $this->supplierId,
            'period_id' => $this->periodId,
            'entry_date' => self::YEAR . '-06-10',
            'document_no' => 'BANK-' . $txId,
            'description' => 'Syntetické zaúčtování pohybu',
            'source_type' => 'bank',
            'source_id' => $txId,
            'posted_at' => date('Y-m-d H:i:s'),
            'posted_by' => $this->userId,
        ], array_map(static fn (array $line): array => [
            'account_id' => $map[$line[0]]['id'], 'side' => $line[1], 'amount' => $line[2],
        ], $lines));
    }

    /** Analytiku, kterou osnova čisté DB nemá, založí pod její syntetikou (transakce testu ji vrátí). */
    private function ensureAccount(string $code): void
    {
        if ($this->accounts->codeExists($this->supplierId, $code, true)) {
            return;
        }
        $parent = $this->accounts->findByCode($this->supplierId, substr($code, 0, 3));
        self::assertNotNull($parent, 'Syntetický účet ' . substr($code, 0, 3) . ' v osnově chybí.');
        $this->accounts->insert($this->supplierId, [
            'account_code' => $code,
            'name' => 'Syntetická analytika ' . $code,
            'account_type' => $parent['account_type'],
            'normal_side' => $parent['normal_side'],
            'parent_id' => (int) $parent['id'],
        ]);
    }

    private function ownAccount(string $account, string $suffix): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id FROM supplier_bank_accounts WHERE supplier_id = ? AND account_canonical = ? LIMIT 1');
        $stmt->execute([$this->supplierId, $account]);
        $id = (int) ($stmt->fetchColumn() ?: 0);
        if ($id > 0) {
            $pdo->prepare('UPDATE supplier_bank_accounts SET analytic_suffix = ? WHERE id = ?')->execute([$suffix, $id]);
            return;
        }
        $pdo->prepare(
            'INSERT INTO supplier_bank_accounts
                (supplier_id, label, account_number, bank_code, bank_code_norm, currency,
                 account_canonical, kind, analytic_suffix, source, is_active)
             VALUES (?, ?, ?, ?, ?, "CZK", ?, "current", ?, "manual", 1)'
        )->execute([$this->supplierId, 'Test ' . $suffix, $account, self::BANK_CODE, self::BANK_CODE, $account, $suffix]);
    }

    /** @return array<string,mixed>|null */
    private function cluster(string $account, bool $worthwhile): ?array
    {
        foreach ($this->proposals->analyze($this->supplierId, 60, true, $worthwhile)['clusters'] as $cluster) {
            if (($cluster['counterparty_account'] ?? null) === $account) {
                return $cluster;
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function clusterByKey(string $key, bool $worthwhile): ?array
    {
        foreach ($this->proposals->analyze($this->supplierId, 60, true, $worthwhile)['clusters'] as $cluster) {
            if ($cluster['key'] === $key) {
                return $cluster;
            }
        }
        return null;
    }
}
