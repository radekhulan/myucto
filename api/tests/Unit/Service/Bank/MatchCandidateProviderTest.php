<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\Match\CounterpartyMapService;
use MyInvoice\Service\Bank\Match\MatchCandidateProvider;
use MyInvoice\Service\Bank\Match\MatchScorer;
use MyInvoice\Service\Bank\Match\SubsetSumSolver;
use PHPUnit\Framework\TestCase;

final class MatchCandidateProviderTest extends TestCase
{
    private MatchCandidateProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new MatchCandidateProvider(
            $this->createStub(Connection::class),
            $this->createStub(CounterpartyMapService::class),
            new SubsetSumSolver(),
            new MatchScorer(),
        );
    }

    public function testAmountMismatchCannotBecomeDeterministicSingle(): void
    {
        $candidate = $this->invoke('finalize', [[
            'type' => 'invoice',
            'signals' => [
                'vs_exact' => MatchScorer::W_VS_EXACT,
                'invoice_no_in_message' => MatchScorer::W_INVOICE_NO_IN_MSG,
                'known_account' => MatchScorer::W_KNOWN_ACCOUNT,
            ],
            'flags' => [],
        ]]);

        self::assertSame(0.85, $candidate['score']);
        self::assertFalse($candidate['deterministic_core']);
        self::assertSame('suggest', (new MatchScorer())->decide([$candidate]));
    }

    public function testMultipleExactSubsetsAreNeverDeterministic(): void
    {
        $base = [];
        foreach ([[1, 600.0], [2, 400.0], [3, 700.0], [4, 300.0]] as [$id, $amount]) {
            $base[] = [
                'type' => 'invoice', 'invoice_id' => $id, 'invoice_ids' => null,
                'purchase_invoice_id' => null, 'signals' => ['amount_remaining' => 0.3],
                'flags' => [], 'fee_amount' => null, 'overpayment_amount' => null,
                'display' => ['ref' => (string) $id, 'party' => 'Test', 'amount' => $amount,
                    'currency' => 'CZK', 'due_date' => '2099-01-01', 'paid' => false],
                '_client_id' => 7, '_converted' => $amount, '_remaining' => $amount,
                '_ref_digits' => (string) $id, '_date_distance' => 0, '_promoted' => false,
            ];
        }

        $candidates = $this->invoke('splitCandidates', [
            $base,
            ['amount' => 1000.0, 'variable_symbol' => null],
            1000.0,
            'CZK',
            null,
        ]);
        $exact = array_values(array_filter($candidates, static fn (array $candidate): bool => $candidate['fee_amount'] === null));

        self::assertGreaterThan(1, count($exact));
        foreach ($exact as $candidate) self::assertFalse($candidate['deterministic_core']);
    }

    public function testEqualScoreSuggestsOldestUnpaidDocumentFirst(): void
    {
        $candidates = [
            $this->candidate(17, '2026-12-05', 1),
            $this->candidate(16, '2026-12-01', 3),
            $this->candidate(18, '2026-12-06', 2),
            $this->candidate(15, '2026-11-28', 6, 0.30),
        ];

        usort($candidates, static fn (array $a, array $b): int => self::compare($a, $b));

        self::assertSame([16, 17, 18, 15], array_column($candidates, 'purchase_invoice_id'));
    }

    public function testEqualScoreAndDateFallsBackToNearestThenId(): void
    {
        $candidates = [$this->candidate(2, '2026-12-03', 3), $this->candidate(3, '2026-12-03', 1), $this->candidate(1, '2026-12-03', 1)];

        usort($candidates, static fn (array $a, array $b): int => self::compare($a, $b));

        self::assertSame([1, 3, 2], array_column($candidates, 'purchase_invoice_id'));
    }

    /** @return array<string,mixed> */
    private function candidate(int $id, string $due, int $distance, float $score = 0.35): array
    {
        return ['purchase_invoice_id' => $id, 'score' => $score, '_date_distance' => $distance, '_sort_date' => $due];
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $b */
    private static function compare(array $a, array $b): int
    {
        return (new \ReflectionMethod(MatchCandidateProvider::class, 'compareRanked'))->invoke(null, $a, $b);
    }

    /** @param list<mixed> $args */
    /**
     * Faktura s pozastávkou: platba ve výši části k úhradě nyní (bez pozastávky) je
     * shoda částky, ne nedoplatek; bez pozastávky by stejná platba shodu neměla.
     */
    public function testRetentionInvoiceMatchesAmountDueNow(): void
    {
        $row = [
            'id' => 41, 'candidate_type' => 'invoice', 'invoice_type' => 'invoice', 'currency' => 'CZK',
            'amount_to_pay' => 1210.0, 'paid_total' => 0.0, 'ref' => '20260041', 'payment_vs' => null,
            'final_ref' => null, 'party' => 'Testovací odběratel', 'client_id' => 7,
            'due_date' => '2026-12-01', 'issue_date' => '2026-11-17', 'exchange_rate' => null,
            'retention_mode' => 'amount', 'retention_amount' => 121.0, 'retention_due_date' => '2027-12-01',
        ];
        $tx = ['amount' => 1089.0, 'variable_symbol' => '20260041', 'description' => '', 'bank_ref' => '',
            'counterparty_name' => '', 'card_last4' => null];

        $candidate = $this->invoke('singleCandidate', [$tx, $row, 1089.0, 'CZK', '2026-12-02', null, true]);
        self::assertNotNull($candidate);
        self::assertArrayHasKey('amount_remaining', $candidate['signals']);
        self::assertContains('retention_now', $candidate['flags']);
        self::assertEqualsWithDelta(1089.0, $candidate['display']['amount_now'], 0.001);
        self::assertNull($candidate['overpayment_amount']);

        $plain = $row;
        $plain['retention_mode'] = null;
        $plain['retention_amount'] = 0.0;
        $plain['retention_due_date'] = null;
        $candidate = $this->invoke('singleCandidate', [$tx, $plain, 1089.0, 'CZK', '2026-12-02', null, true]);
        self::assertArrayNotHasKey('amount_remaining', $candidate['signals'] ?? []);
        self::assertNotContains('retention_now', $candidate['flags'] ?? []);
    }

    /**
     * Brána pošle fakturu nižší o stržený poplatek: návrh nese poplatek 568 a nikdy se
     * nepoužije automaticky. Stejný rozdíl od odběratele je nedoplatek, ne poplatek.
     */
    public function testGatewayShortPaymentOffersFeeOnlyForGatewayCounterparty(): void
    {
        $row = [
            'id' => 52, 'candidate_type' => 'invoice', 'invoice_type' => 'invoice', 'currency' => 'CZK',
            'amount_to_pay' => 1000.0, 'paid_total' => 0.0, 'ref' => '20260052', 'payment_vs' => null,
            'final_ref' => null, 'party' => 'Odběratel e-shopu', 'client_id' => 9,
            'due_date' => '2026-12-01', 'issue_date' => '2026-11-17', 'exchange_rate' => null,
            'retention_mode' => null, 'retention_amount' => 0.0, 'retention_due_date' => null,
        ];
        $tx = ['amount' => 980.0, 'variable_symbol' => '20260052', 'description' => 'Výplata platby', 'bank_ref' => '',
            'counterparty_name' => 'Comgate Payments, a.s.', 'card_last4' => null];

        $candidate = $this->invoke('singleCandidate', [$tx, $row, 980.0, 'CZK', '2026-12-02', null, true]);
        self::assertContains('fee_gap', $candidate['flags']);
        self::assertSame(20.0, $candidate['fee_amount']);
        self::assertFalse($this->invoke('finalize', [$candidate])['deterministic_core'], 'Poplatek potvrzuje člověk.');

        $customer = $this->invoke('singleCandidate', [['counterparty_name' => 'Jan Novák'] + $tx, $row, 980.0, 'CZK', '2026-12-02', null, true]);
        self::assertNotContains('fee_gap', $customer['flags']);
        self::assertNull($customer['fee_amount']);

        $tooBig = $this->invoke('singleCandidate', [['amount' => 950.0] + $tx, $row, 950.0, 'CZK', '2026-12-02', null, true]);
        self::assertNull($tooBig['fee_amount'], 'Rozdíl nad 3 % poplatek není.');
    }

    private function invoke(string $method, array $args): mixed
    {
        $reflection = new \ReflectionMethod($this->provider, $method);
        return $reflection->invokeArgs($this->provider, $args);
    }
}
