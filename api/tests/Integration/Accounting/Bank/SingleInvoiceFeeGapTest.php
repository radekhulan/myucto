<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Bank\Match\MatchCandidateProvider;
use MyInvoice\Service\Bank\Match\MatchSuggestionService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Platební brána pošle jednu fakturu nižší o stržený poplatek: návrh párování nabídne
 * rozdíl jako poplatek 568, přijetí uhradí fakturu celou a zaúčtování dá MD 221 čistou
 * platbu, MD 568 poplatek a D 311 celou fakturu.
 */
#[Group('integration')]
final class SingleInvoiceFeeGapTest extends BankPostingTestCase
{
    public function testGatewayShortPaymentIsMatchedInFullWithFeePosting(): void
    {
        $client = $this->client('Zákazník e-shopu s.r.o.');
        $invoice = $this->saleInvoice('20990077', $client, 1000.00);
        $this->postPredpis('invoice', $invoice, '311', '602', 1000.00);
        $tx = $this->transaction($this->statement(), 980.00, [
            'variable_symbol' => '20990077',
            'counterparty_name' => 'Comgate Payments, a.s.',
            'description' => 'Výplata plateb',
        ]);

        $row = $this->db->pdo()->query('SELECT * FROM bank_transactions WHERE id = ' . $tx)->fetch(\PDO::FETCH_ASSOC);
        $row['supplier_id'] = $this->supplierId;
        $candidates = $this->container->get(MatchCandidateProvider::class)->candidatesFor($this->supplierId, $row);
        $fee = array_values(array_filter($candidates, static fn (array $c): bool => in_array('fee_gap', $c['flags'], true)));
        self::assertCount(1, $fee);
        self::assertSame(20.0, $fee[0]['fee_amount']);
        self::assertFalse($fee[0]['deterministic_core']);

        // Stejné kroky jako MatchSuggestionService::accept() (ta si otevírá vlastní
        // transakci, kterou test v transakci vnořit nemůže): ruční použití kandidáta
        // a návrh zaúčtování poplatku.
        $pdo = $this->db->pdo();
        $matcher = $this->container->get(MatchSuggestionService::class);
        $result = (new \ReflectionMethod($matcher, 'applyCandidate'))->invoke($matcher, $this->supplierId, $row, $fee[0], $this->userId, true);
        self::assertTrue($result['matched']);
        $matcher->createFeePostingSuggestion($this->supplierId, $tx, (float) $fee[0]['fee_amount']);

        self::assertSame('1000.00', (string) $pdo->query('SELECT paid_total FROM invoices WHERE id = ' . $invoice)->fetchColumn());
        $suggestion = $pdo->query("SELECT id, amount, note FROM bank_posting_suggestions WHERE bank_transaction_id = {$tx} AND status = 'pending'")
            ->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['fee_gap', '20.00'], [$suggestion['note'], (string) $suggestion['amount']]);

        $byAcc = $this->linesByAccountCode($this->service->approveSuggestion($this->supplierId, (int) $suggestion['id'], $this->meta()));
        self::assertEqualsWithDelta(980.00, $byAcc['221']['debit'], 0.001);
        self::assertEqualsWithDelta(20.00, $byAcc['568']['debit'], 0.001);
        self::assertEqualsWithDelta(1000.00, $byAcc['311']['credit'], 0.001);
    }

    public function testCustomerShortPaymentIsNotTreatedAsFee(): void
    {
        $invoice = $this->saleInvoice('20990078', $this->client('Odběratel s.r.o.'), 1000.00);
        $tx = $this->transaction($this->statement(), 980.00, ['variable_symbol' => '20990078', 'counterparty_name' => 'Odběratel s.r.o.']);
        $row = $this->db->pdo()->query('SELECT * FROM bank_transactions WHERE id = ' . $tx)->fetch(\PDO::FETCH_ASSOC);
        $row['supplier_id'] = $this->supplierId;

        $candidates = $this->container->get(MatchCandidateProvider::class)->candidatesFor($this->supplierId, $row);
        self::assertNotSame([], $candidates);
        self::assertSame($invoice, $candidates[0]['invoice_id']);
        foreach ($candidates as $candidate) {
            self::assertNotContains('fee_gap', $candidate['flags']);
        }
    }
}
