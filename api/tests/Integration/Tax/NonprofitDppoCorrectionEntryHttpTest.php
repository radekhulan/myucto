<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoCorrectionCheck;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Tests\Support\NonprofitDppoCorrectionScenario;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oprava nákladu zadaná v posouzení J6 jinak, než jak se zacházelo s původním nákladem: snižuje-li to základ daně, přiznání
 * nejde finalizovat; po opravě zadání projde.
 */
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

    /** První zadání je chybné, druhé odpovídá původnímu nákladu. Zastaví jen to, které základ snižuje. */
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
        $correct = end($entries);
        foreach ($entries as $deductible => $base) {
            $this->confirm([], [], $allowed + [$line => -$deductible]);
            $reasons = match (true) {
                $base === $correct => [],
                $base < $correct => [$line => NonprofitDppoCorrectionCheck::LOWERED],
                default => [$line => NonprofitDppoCorrectionCheck::DIFFERENT],
            };
            self::assertSame([$base, $base >= $correct, $reasons], [$this->taxBase(), $this->check()['can_finalize'], $this->reasons()], 'uznáno ' . $deductible);
            if ($base < $correct) $this->assertFinalizationStopped();
        }
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /**
     * Dotace na letošní náklad 100 a oprava 30 loňského nákladu 100. Ve společném fondu jde čerpat jen 70.
     *
     * @return array<string, array{way:string, original:?int, deductible:int, base:int, reason:?string, grant?:string, drawn?:int}>
     *     cesta, uznatelná část loňského nákladu (null = loňský rok bez posouzení), uznatelná část opravy, základ v Kč, nález
     */
    public static function funded(): array
    {
        $unlinked = NonprofitDppoCorrectionCheck::UNLINKED;

        return [
            'společný fond, uznaný náklad: 1 000 místo 1 030' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 1000, 'reason' => NonprofitDppoCorrectionCheck::POOLED],
            'společný fond, neznámé zacházení' => ['way' => 'shared', 'original' => null, 'deductible' => 3000, 'base' => 1000, 'reason' => NonprofitDppoCorrectionCheck::POOLED],
            'společný fond, neuznaný náklad: základ je správný' => ['way' => 'shared', 'original' => 0, 'deductible' => 3000, 'base' => 1000, 'reason' => NonprofitDppoCorrectionCheck::DIFFERENT],
            'společný fond, dotace vyčerpaná' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 1000, 'reason' => null, 'grant' => '70.00'],
            'společný fond, na náklad se čerpá méně' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 980, 'reason' => null, 'drawn' => 5000],
            'fond jiného nákladu, uznaný' => ['way' => 'other', 'original' => 10000, 'deductible' => 3000, 'base' => 1030, 'reason' => null],
            'fond jiného nákladu, neuznaný' => ['way' => 'other', 'original' => 0, 'deductible' => 0, 'base' => 1000, 'reason' => null],
            'bez vazby na dotaci, uznaný' => ['way' => 'direct', 'original' => 10000, 'deductible' => 3000, 'base' => 1030, 'reason' => null],
            'bez vazby na dotaci, neuznaný' => ['way' => 'direct', 'original' => 0, 'deductible' => 0, 'base' => 1000, 'reason' => null],
            'bez vazby na dotaci, neznámé zacházení' => ['way' => 'direct', 'original' => null, 'deductible' => 3000, 'base' => 1030, 'reason' => $unlinked],
        ];
    }

    #[DataProvider('funded')]
    public function testCorrectionBesideFundedCost(string $way, ?int $original, int $deductible, int $base, ?string $reason, string $grant = '100.00', int $drawn = 7000): void
    {
        [$cost, $credit] = $this->ledger($original, $grant);
        $allowed = [$credit => -$deductible];
        if ($way === 'shared') {
            $this->confirm([[$this->grant, $cost, $drawn]], [[$cost, $credit]], $allowed);
        } elseif ($way === 'other') {
            $this->post('602', '50.00');
            $this->confirm([[$this->grant, $cost, 10000]], [[$this->post('518', '50.00'), $credit]], $allowed);
        } else {
            $this->confirm([], [], $allowed + [$cost => 0]);
        }
        self::assertSame([$base, $reason === null ? [] : [$credit => $reason]], [$this->taxBase(), $this->reasons()]);
        if ($reason === NonprofitDppoCorrectionCheck::POOLED) $this->assertFinalizationStopped();
        else self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Oprava neuznaného nákladu ve společném fondu: neuznatelná část už čerpání nepokryje a J6 posouzení odmítne. */
    public function testNonDeductibleCorrectionPooledWithFundedCostIsRefused(): void
    {
        [$cost, $credit] = $this->ledger(0);
        [$status, $body] = $this->assess([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => 0]);
        self::assertSame([422, 'nonprofit_tax_facts_incomplete'], [$status, $body['error']['code']]);
    }

    /** Loni neuznaný náklad opravený o 100, letos se oprava stornuje: zadaná jako uznaná základ sníží o 100. */
    public function testCancelledCorrectionKeepsItsTreatment(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $correction = $this->post('518', '-100.00', '2025-06-01');
        [$status, $body] = $this->assess([], [], [$correction => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '100.00');
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=(SELECT entry_id FROM journal_entry_lines WHERE id=?) WHERE id=(SELECT entry_id FROM journal_entry_lines WHERE id=?)')
            ->execute([$cancel, $correction]);
        $this->confirm([], []);
        self::assertSame([900, [$cancel => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
        $this->confirm([], [], [$cancel => 0]);
        self::assertSame([1000, []], [$this->taxBase(), $this->reasons()]);
    }

    /** Dvě opačně chybné opravy se vyruší jen součtem: ta, která základ snižuje, finalizaci zastaví i tak. */
    public function testOppositeMistakesDoNotHideEachOther(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        [$first, $second] = [$this->purchase(), $this->purchase()];
        $costs = [$this->post('518', '100.00', '2025-06-01', $first), $this->post('518', '100.00', '2025-06-01', $second)];
        [$status, $body] = $this->assess([], [], [$costs[0] => 10000, $costs[1] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credits = [$this->post('518', '-30.00', '2025-08-01', $this->purchase($first)), $this->post('518', '-30.00', '2025-08-01', $this->purchase($second))];
        $this->confirm([], [], [$credits[0] => 0, $credits[1] => -3000]);
        $reasons = $this->reasons();
        ksort($reasons);
        self::assertSame([1030, [$credits[0] => NonprofitDppoCorrectionCheck::LOWERED, $credits[1] => NonprofitDppoCorrectionCheck::DIFFERENT]], [$this->taxBase(), $reasons]);
        $this->assertFinalizationStopped();
        $this->confirm([], [], [$credits[0] => -3000, $credits[1] => 0]);
        self::assertSame([1030, []], [$this->taxBase(), $this->reasons()]);
    }

    /** Dobropis označený jako nedaňový J6 uznat nedovolí: hláška pošle opravit doklad a po opravě přiznání projde. */
    public function testCorrectionOnNonDeductibleDocumentIsFixedOnTheDocument(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $deductible = fn (int $value) => $this->pdo->prepare("UPDATE purchase_invoices SET tax_deductible=? WHERE supplier_id=? AND document_kind='credit_note'")->execute([$value, $this->supplier]);
        $deductible(0);
        $this->confirm([], [], [$cost => 0, $credit => 0]);
        self::assertSame([1000, [$credit => NonprofitDppoCorrectionCheck::FORCED]], [$this->taxBase(), $this->reasons()]);
        self::assertStringContainsString('daňovou uznatelnost dokladu', implode(' ', $this->blocking()['value']['issues']));
        $this->assertFinalizationStopped();
        self::assertSame(422, $this->assess([], [], [$cost => 0, $credit => -3000])[0]);
        $deductible(1);
        $this->confirm([], [], [$cost => 0, $credit => -3000]);
        self::assertSame([1030, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Zčásti uznaný náklad jen upozorní, stejný poměr neupozorní vůbec. */
    public function testPartlyDeductibleOriginalOnlyWarns(): void
    {
        [, $credit] = $this->ledger(6000);
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([[$credit => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
        $this->confirm([], [], [$credit => -1800]);
        self::assertSame([], $this->reasons());
    }

    /** Oprava bez vazby upozorní s dokladem, datem a částkou; rozpuštění rezervy, aktivace ani změna stavu zásob ne. */
    public function testUnlinkedCorrectionWarnsWithDocument(): void
    {
        $this->post('602', '1000.00');
        $credit = $this->post('518', '-30.00');
        foreach (['556', '559', '571'] as $account) {
            $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,'Synthetic account','expense')")->execute([$this->supplier, $account]);
            $this->post($account, '-10.00');
        }
        $this->confirm([], []);
        $check = $this->check();
        self::assertTrue($check['can_finalize']);
        $document = $this->pdo->query("SELECT COALESCE(NULLIF(e.document_no,''),e.description) FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id WHERE l.id=" . $credit)->fetchColumn();
        self::assertNotEmpty($document);
        self::assertSame([['reason' => NonprofitDppoCorrectionCheck::UNLINKED, 'line_id' => $credit, 'document' => $document, 'date' => '2025-08-01', 'account_code' => '518', 'amount' => -30]],
            array_column($check['checks'], null, 'key')['cost_corrections_review']['value']['items']);
    }

    /** V uzavřeném období hláška pošle nejdřív období otevřít, po otevření a opravě zadání přiznání projde. */
    public function testClosedPeriodCanBeReopenedAndCorrected(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->confirm([], [], [$cost => 0, $credit => 0]);
        $status = fn (string $to) => $this->pdo->prepare('UPDATE accounting_periods SET status=? WHERE id=?')->execute([$to, $this->period]);
        $open = (string) $this->pdo->query('SELECT status FROM accounting_periods WHERE id=' . $this->period)->fetchColumn();
        $status('closed');
        self::assertStringContainsString('nejdřív ho v uzávěrce znovu otevřete', implode(' ', $this->blocking()['value']['issues']));
        $this->assertFinalizationStopped();
        $status($open);
        self::assertStringNotContainsString('uzavřené', implode(' ', $this->blocking()['value']['issues']));
        $this->confirm([], [], [$cost => 0, $credit => -3000]);
        self::assertSame([1030, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Nálezy se do podkladů, varování ani otisku přiznání neukládají. */
    public function testFindingsStayOutsideStoredReturn(): void
    {
        $this->post('602', '1000.00');
        $this->post('518', '-30.00');
        $this->confirm([], []);
        $final = $this->finalize($this->draft());
        self::assertStringNotContainsString('cost_corrections', json_encode([$final['podklady'] ?? [], $final['computed'] ?? [], $final['return']], JSON_THROW_ON_ERROR));
    }

    private function draft(): array
    {
        return $this->property('container')->get(TaxReturnService::class)->getReturn($this->supplier, 2026, 'po', $this->actor);
    }

    private function blocking(): array
    {
        return array_column($this->check()['checks'], null, 'key')['cost_corrections'];
    }

    /** @return array<int,string> řádek deníku => důvod */
    private function reasons(): array
    {
        $checks = array_column($this->check()['checks'], null, 'key');

        return array_column([...$checks['cost_corrections']['value']['items'], ...$checks['cost_corrections_review']['value']['items'] ?? []], 'reason', 'line_id');
    }

    private function assertFinalizationStopped(): void
    {
        try {
            $this->finalize($this->draft());
        } catch (TaxReturnException $error) {
            self::assertSame('prefinalize_blocked', $error->errorCode);
            self::assertStringContainsString($this->blocking()['value']['issues'][0], $error->getMessage());

            return;
        }
        self::fail('Přiznání s nižším základem nesmí projít finalizací.');
    }
}
