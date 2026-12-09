<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Setup;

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
        self::assertTrue(SaldoAccounts::isSaldo('379100'));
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
        self::assertSame(0.9, $cluster['confidence']);
        self::assertSame(9, $cluster['agreeing_count']);
        self::assertSame(10, $cluster['posted_count']);
        self::assertSame(1, $cluster['open_recent_count']);
        self::assertSame(5520.0, $cluster['amount_total']);
        self::assertCount(3, $cluster['recent_samples']);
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
        $map = $this->accounts->codeToIdMap($this->supplierId);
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
        ], [
            ['account_id' => $map[$debit]['id'], 'side' => 'debit', 'amount' => $amount],
            ['account_id' => $map[$credit]['id'], 'side' => 'credit', 'amount' => $amount],
        ]);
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
