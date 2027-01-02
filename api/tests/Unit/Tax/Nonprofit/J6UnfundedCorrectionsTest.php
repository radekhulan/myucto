<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6UnfundedCorrections;
use PHPUnit\Framework\TestCase;

/** Výběr záporných řádků fondů, na které se nečerpá: čerpání = vazba i modul fondů po odečtení storna. */
final class J6UnfundedCorrectionsTest extends TestCase
{
    public function testCapitalReleaseIsADrawdownUntilItIsReversed(): void
    {
        self::assertSame([], $this->listed([]), 'Bez čerpání posouzení o opravách nic netvrdí.');
        self::assertSame(['line:8' => true, 'line:9' => false], $this->listed([5000]));
        self::assertSame([], $this->listed([5000, -5000]), 'Řízené storno čerpání ruší.');
    }

    /** Fond, na jehož náklad se čerpá, opravy započítává, proto se nevypisuje. */
    public function testPoolWithDrawdownIsNotListed(): void
    {
        self::assertSame(['line:8' => true], $this->listed([5000], 'line:2'));
        $pools = $this->pools();
        $pools->link('line:2', 100);
        $pools->add([$this->row(2, 6000), $this->row(8, -3000), $this->row(9, -1000)]);
        self::assertSame(['line:8'], array_column($pools->rows(), 'source_id'));
    }

    /** @return array<string,bool> řádek => fond je jen z oprav */
    private function listed(array $releases, string $cost = 'line:1'): array
    {
        $pools = $this->pools();
        $rows = [$this->row(1, 10000), $this->row(2, 6000), $this->row(8, -3000), $this->row(9, -1000)];
        foreach ($releases as $index => $cents) $rows[] = ['kind' => 'revenue', 'fund_release' => ['mode' => 'capital', 'cost_line_id' => (int) substr($cost, 5)]] + $this->row(20 + $index, $cents);
        $pools->add($rows);

        return array_column($pools->rows(), 'corrections_only', 'source_id');
    }

    private function pools(): J6UnfundedCorrections
    {
        $pools = new J6UnfundedCorrections();
        foreach (['line:8' => ['line:8'], 'line:2' => ['line:2', 'line:9']] as $anchor => $members) {
            $pools->pool($anchor, 'Syntetické doložení');
            foreach ($members as $member) $pools->member($anchor, $member);
        }

        return $pools;
    }

    private function row(int $line, int $cents): array
    {
        return ['id' => 'line:' . $line, 'line_id' => $line, 'kind' => 'expense', 'account_code' => '518', 'date' => '2026-06-01', 'amount_cents' => $cents, 'deductible_cents' => $cents];
    }
}
