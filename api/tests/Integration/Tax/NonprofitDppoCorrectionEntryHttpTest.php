<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Tests\Support\NonprofitDppoCorrectionScenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Uznatelnost opravy nákladu zadaná v posouzení J6 jinak, než jakou má původní náklad, mění základ daně. */
final class NonprofitDppoCorrectionEntryHttpTest extends TestCase
{
    use NonprofitDppoCorrectionScenario;

    /**
     * Částky v haléřích; nájem 1 000 Kč je zdanitelný.
     *
     * @return array<string, array{original:array{int,int}, credit:int, other?:int, current?:bool, corrected?:int, test?:array{int,int}, entries:array<int,int>}>
     *     původní náklad a jeho uznatelná část, letošní oprava, jiný neuznaný náklad, původní náklad je letošní, loňská oprava,
     *     příjmy a náklady činnosti v ročním testu, uznatelná část opravy v J6 => základ daně v Kč
     */
    public static function corrections(): array
    {
        return [
            'loni uznaný náklad' => ['original' => [1900, 1900], 'credit' => 1900, 'entries' => [0 => 1000, 1900 => 1019]],
            'loni neuznaný náklad 100, z něj už opraveno 80' => ['original' => [10000, 0], 'credit' => 4000, 'corrected' => 8000, 'entries' => [0 => 1000, 2000 => 1020]],
            'loni uznaný náklad, ř. 40 zůstane kladný' => ['original' => [11900, 11900], 'credit' => 11900, 'other' => 50000, 'entries' => [0 => 1000, 11900 => 1119]],
            'loni neuznaný náklad' => ['original' => [1900, 0], 'credit' => 1900, 'entries' => [1900 => 1019, 0 => 1000]],
            'letošní uznaný náklad' => ['original' => [11900, 11900], 'credit' => 11900, 'other' => 50000, 'current' => true, 'entries' => [0 => 881, 11900 => 1000]],
            'loni neuznaný náklad v činnosti s ročním testem' => ['original' => [1900, 0], 'credit' => 1900, 'test' => [10000, 11000], 'entries' => [1900 => 1009, 0 => 1000]],
        ];
    }

    /** První zadání je chybné a dnes projde, druhé odpovídá původnímu nákladu. */
    #[DataProvider('corrections')]
    public function testBaseFollowsEntry(array $original, int $credit, array $entries, int $other = 0, bool $current = false, int $corrected = 0, array $test = []): void
    {
        $kc = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');
        $invoice = $this->purchase();
        $allowed = [];
        if (!$current) {
            $period = $this->period;
            $this->period = $this->previousPeriod();
            $prior = [$this->post('518', $kc($original[0]), '2025-06-01', $invoice) => $original[1]];
            if ($corrected > 0) $prior[$this->post('518', $kc(-$corrected), '2025-06-02', $this->purchase($invoice))] = 0;
            [$status, $body] = $this->assess([], [], $prior);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            $this->period = $period;
        } else {
            $allowed[$this->post('518', $kc($original[0]), source: $invoice)] = $original[1];
        }
        $this->post('602', '1000.00');
        if ($other > 0) $allowed[$this->post('518', $kc($other))] = 0;
        $line = $this->post('518', $kc(-$credit), source: $this->purchase($invoice));
        if ($test !== []) $this->nonbusiness = [$this->post('602', $kc($test[0])), $this->post('518', $kc($test[1])), $line];
        foreach ($entries as $deductible => $base) {
            $this->confirm([], [], $allowed + [$line => -$deductible]);
            self::assertSame([$base, true], [$this->taxBase(), $this->check()['can_finalize']], 'uznáno ' . $deductible);
        }
    }

    /**
     * Dotace 100 na letošní náklad 100 a oprava 30 loňského nákladu. Ve společném fondu jde čerpat jen 70 a základ vyjde
     * o 30 nižší, i když je oprava uznaného nákladu zadaná správně; mimo něj (oprava u jiného nákladu, nebo náklad neuznaný bez vazby na dotaci) ho určuje.
     *
     * @return array<string, array{string, int, int}> cesta, uznatelná část opravy, základ v Kč
     */
    public static function funded(): array
    {
        return ['společný fond, uznaný' => ['shared', 3000, 1000],
            'fond jiného nákladu, uznaný' => ['other', 3000, 1030], 'fond jiného nákladu, neuznaný' => ['other', 0, 1000],
            'bez vazby na dotaci, uznaný' => ['direct', 3000, 1030], 'bez vazby na dotaci, neuznaný' => ['direct', 0, 1000]];
    }

    /** Oprava neuznaného nákladu ve společném fondu: neuznatelná část už čerpání nepokryje a J6 posouzení odmítne. */
    public function testNonDeductibleCorrectionPooledWithFundedCostIsRefused(): void
    {
        [$cost, $credit] = $this->ledger();
        [$status, $body] = $this->assess([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => 0]);
        self::assertSame([422, 'nonprofit_tax_facts_incomplete'], [$status, $body['error']['code']]);
    }

    #[DataProvider('funded')]
    public function testCorrectionBesideFundedCost(string $way, int $deductible, int $base): void
    {
        [$cost, $credit] = $this->ledger();
        $allowed = [$credit => -$deductible];
        if ($way === 'shared') {
            $this->confirm([[$this->grant, $cost, 7000]], [[$cost, $credit]], $allowed);
        } elseif ($way === 'other') {
            $this->post('602', '50.00');
            $this->confirm([[$this->grant, $cost, 10000]], [[$this->post('518', '50.00'), $credit]], $allowed);
        } else {
            $this->confirm([], [], $allowed + [$cost => 0]);
        }
        self::assertSame([$base, true], [$this->taxBase(), $this->check()['can_finalize']]);
    }
}
