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

    public function testRepeatedCardPaymentSuggestsOnlyReceiptsUpToPostingOldestFirst(): void
    {
        $candidates = [
            $this->cardCandidate(17, '2026-12-05', 1),
            $this->cardCandidate(16, '2026-12-03', 1),
            $this->cardCandidate(18, '2026-12-06', 2),
            $this->cardCandidate(15, '2026-12-01', 3),
        ];

        $kept = $this->invokeStatic('withoutLaterCardReceipts', [$candidates, '2026-12-04']);
        usort($kept, static fn (array $a, array $b): int => self::compare($a, $b));

        self::assertSame([15, 16], array_column($kept, 'purchase_invoice_id'));
    }

    public function testLaterCardReceiptStaysCandidateWithoutEarlierOne(): void
    {
        $candidates = [$this->cardCandidate(21, '2026-12-05', 1), $this->cardCandidate(22, '2026-12-06', 2)];

        $kept = $this->invokeStatic('withoutLaterCardReceipts', [$candidates, '2026-12-04']);

        self::assertSame([21, 22], array_column($kept, 'purchase_invoice_id'));
    }

    public function testLaterCardReceiptWithMatchingSymbolIsKept(): void
    {
        $later = $this->cardCandidate(31, '2026-12-05', 1);
        $later['signals']['vs_exact'] = MatchScorer::W_VS_EXACT;

        $kept = $this->invokeStatic('withoutLaterCardReceipts', [[$this->cardCandidate(30, '2026-12-03', 1), $later], '2026-12-04']);

        self::assertSame([30, 31], array_column($kept, 'purchase_invoice_id'));
    }

    public function testNonCardTieKeepsNearestDateFirst(): void
    {
        $near = ['score' => 0.35, '_date_distance' => 1, 'purchase_invoice_id' => 2];
        $older = ['score' => 0.35, '_date_distance' => 9, 'purchase_invoice_id' => 1];

        self::assertLessThan(0, self::compare($near, $older));
    }

    /** @return array<string,mixed> */
    private function cardCandidate(int $id, string $issued, int $distance): array
    {
        return [
            'type' => 'purchase_invoice', 'invoice_id' => null, 'purchase_invoice_id' => $id,
            'signals' => ['amount_remaining' => MatchScorer::W_AMOUNT_REMAINING, 'due_proximity' => MatchScorer::W_DUE_PROXIMITY],
            'flags' => [], 'score' => 0.35, '_date_distance' => $distance, '_card_issue_date' => $issued,
        ];
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $b */
    private static function compare(array $a, array $b): int
    {
        return (new \ReflectionMethod(MatchCandidateProvider::class, 'compareRanked'))->invoke(null, $a, $b);
    }

    /** @param list<mixed> $args */
    private function invokeStatic(string $method, array $args): mixed
    {
        return (new \ReflectionMethod(MatchCandidateProvider::class, $method))->invokeArgs(null, $args);
    }

    /** @param list<mixed> $args */
    private function invoke(string $method, array $args): mixed
    {
        $reflection = new \ReflectionMethod($this->provider, $method);
        return $reflection->invokeArgs($this->provider, $args);
    }
}
