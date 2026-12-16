<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use PHPUnit\Framework\TestCase;

/**
 * Nabídka přijetí kontroluje každého kandidáta jen nad řádky historie, které jeho výsledek mohou ovlivnit: velikost
 * stavu předaného kontrole (a tedy práce na kandidáta) nezávisí na velikosti historie čerpání. Řádky historie, které
 * neprojdou samy o sobě (zúčtování, které nepřevzalo rozhodnutí přijetí, a rozporná doložená prohlášení téhož čerpání),
 * zůstávají u každého kandidáta, aby výsledek byl týž jako nad celou historií.
 */
final class GiftElectionOfferStateTest extends TestCase
{
    public function testCandidateStateDoesNotGrowWithHistory(): void
    {
        $sizes = [];
        foreach ([50, 5000] as $history) {
            $state = $this->state($history);
            $index = $this->invoke('offerIndex', $state);
            $candidate = self::release(100003, 900001) + ['current' => true];
            $draft = [['fund_revenue' => true, 'line' => 700001] + self::release(100003, 900002) + ['current' => true]];
            $offer = $this->invoke('offerState', $state, $index, [$candidate, ...$draft]);
            $sizes[$history] = [count($offer['releases']), count($offer['receipts']), count($offer['manual']), count($offer['reversal_rows']),
                array_sum(array_map('count', $offer['drawn']))];
            $origins = array_unique(array_column($offer['releases'], 'origin'));
            sort($origins);
            // Přijetí kandidáta, zúčtování, které nepřevzalo rozhodnutí svého přijetí, a rozporná prohlášení téhož čerpání.
            self::assertSame([100003, 200000, 300000], $origins, (string) $history);
            self::assertSame([100003, 200000], array_keys($offer['receipts']));
            self::assertSame([700001], array_column($offer['reversal_rows'], 'reversed_line'));
            self::assertSame($state['elections'], $offer['elections']);
        }
        self::assertSame([4, 2, 1, 1, 2], $sizes[50]);
        self::assertSame($sizes[50], $sizes[5000], 'Stav kandidáta je stejně velký při 50 i 5 000 čerpáních historie.');
    }

    private function invoke(string $method, mixed ...$args): array
    {
        return (new \ReflectionMethod(NonprofitGiftElectionGuard::class, $method))->invoke(null, ...$args);
    }

    /** Historie: `$count` přijetí po jednom čerpání, zúčtování 200000 s jiným titulem než přijetí a dvě rozporná prohlášení 300000. */
    private function state(int $count): array
    {
        $receipts = $releases = $manual = $reversals = $assessed = [];
        for ($i = 0; $i < $count; ++$i) {
            $origin = 100000 + $i;
            $receipts[$origin] = self::receipt($origin);
            $assessed[$origin] = 5;
            $row = self::release($origin, 500000 + $i) + ['period' => 1, 'current' => false, 'effective' => true, 'revision' => 10];
            $releases[] = $row;
            $manual[] = $row;
            $reversals[] = ['reversed_line' => 600000 + $i, 'classification' => ['subject', 'already_taxed', 'zdp_23_4d'], 'period' => 1];
        }
        $receipts[200000] = self::receipt(200000);
        $releases[] = ['title' => 'other_taxable'] + self::release(200000, 800000) + ['period' => 1, 'current' => false, 'effective' => true, 'revision' => 10];
        foreach ([true, false] as $position => $claim) {
            $releases[] = ['documented' => true, 'claim_exemption' => $claim, 'own' => 300000] + self::release(300000, 800001 + $position)
                + ['period' => 1, 'current' => false, 'effective' => false, 'revision' => 10 + $position];
        }
        $reversals[] = ['reversed_line' => 700001, 'classification' => ['subject', 'already_taxed', 'zdp_23_4d'], 'period' => 1];
        return ['binds' => true, 'elections' => [100003 => false], 'bound' => [], 'receipts' => $receipts, 'assessed' => $assessed, 'releases' => $releases,
            'drawn' => [1 => array_fill_keys(array_keys($receipts), 1000)], 'manual' => $manual, 'fund_revenues' => [], 'reversal_rows' => $reversals,
            'effective_revisions' => [], 'current_read' => false];
    }

    private static function receipt(int $origin): array
    {
        return ['origin' => $origin, 'own' => $origin, 'line' => $origin, 'title' => 'gift', 'claim_exemption' => false, 'receipt' => true,
            'release' => false, 'asset' => false, 'settled' => 'subject', 'documented' => false, 'amount' => 100000, 'current' => false];
    }

    private static function release(int $origin, int $line): array
    {
        return ['origin' => $origin, 'own' => $line, 'line' => $line, 'fund_line' => $line + 1, 'reversed_line' => null, 'fund_revenue' => false,
            'fund_release_known' => true, 'classification' => ['subject', 'already_taxed', 'zdp_23_4d'], 'returned' => false, 'date' => '2025-07-01',
            'source_line' => null, 'title' => 'gift', 'claim_exemption' => false, 'receipt' => false, 'release' => true, 'asset' => false,
            'settled' => 'subject', 'documented' => false, 'amount' => 10000];
    }
}
