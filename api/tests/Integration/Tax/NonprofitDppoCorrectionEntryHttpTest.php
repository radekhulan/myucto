<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoCorrectionCheck;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Tests\Support\J6CalculatorFactory;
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
     * Dotace na letošní náklad 100 a oprava 30 loňského nákladu 100. Ve společném fondu jde čerpat jen 70; jestli se použilo víc,
     * účetnictví neříká, kontrola proto jen upozorní (`pooled`).
     *
     * @return array<string, array{way:string, original:?int, deductible:int, base:int, reason:?string, grant?:string, drawn?:int, pooled?:bool}>
     *     cesta, uznatelná část loňského nákladu (null = loňský rok bez posouzení), uznatelná část opravy, základ v Kč, nález
     */
    public static function funded(): array
    {
        $unlinked = NonprofitDppoCorrectionCheck::UNLINKED;

        return [
            'společný fond, uznaný náklad' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 1000, 'reason' => null, 'pooled' => true],
            'společný fond, neznámé zacházení' => ['way' => 'shared', 'original' => null, 'deductible' => 3000, 'base' => 1000, 'reason' => $unlinked, 'pooled' => true],
            'společný fond, neuznaný náklad: základ je správný' => ['way' => 'shared', 'original' => 0, 'deductible' => 3000, 'base' => 1000, 'reason' => NonprofitDppoCorrectionCheck::DIFFERENT, 'pooled' => true],
            'společný fond, dotace vyčerpaná' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 1000, 'reason' => null, 'grant' => '70.00'],
            'společný fond, dotace zbývá jen zčásti' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 1000, 'reason' => null, 'grant' => '85.00', 'pooled' => true],
            'společný fond, na náklad se čerpá méně' => ['way' => 'shared', 'original' => 10000, 'deductible' => 3000, 'base' => 980, 'reason' => null, 'drawn' => 5000],
            'fond jiného nákladu, uznaný' => ['way' => 'other', 'original' => 10000, 'deductible' => 3000, 'base' => 1030, 'reason' => null],
            'fond jiného nákladu, neuznaný' => ['way' => 'other', 'original' => 0, 'deductible' => 0, 'base' => 1000, 'reason' => null],
            'fond oprav, uznaný' => ['way' => 'separate', 'original' => 10000, 'deductible' => 3000, 'base' => 1030, 'reason' => null],
            'fond oprav, uznaný s nulou: základ je nižší' => ['way' => 'separate', 'original' => 10000, 'deductible' => 0, 'base' => 1000, 'reason' => NonprofitDppoCorrectionCheck::LOWERED],
            'fond oprav, neuznaný' => ['way' => 'separate', 'original' => 0, 'deductible' => 0, 'base' => 1000, 'reason' => null],
            'fond oprav, neuznaný jako uznaný' => ['way' => 'separate', 'original' => 0, 'deductible' => 3000, 'base' => 1030, 'reason' => NonprofitDppoCorrectionCheck::DIFFERENT],
            'fond oprav, neznámé zacházení' => ['way' => 'separate', 'original' => null, 'deductible' => 3000, 'base' => 1030, 'reason' => $unlinked],
            'bez vazby na dotaci, uznaný' => ['way' => 'direct', 'original' => 10000, 'deductible' => 3000, 'base' => 1030, 'reason' => null],
            'bez vazby na dotaci, neuznaný' => ['way' => 'direct', 'original' => 0, 'deductible' => 0, 'base' => 1000, 'reason' => null],
            'bez vazby na dotaci, neznámé zacházení' => ['way' => 'direct', 'original' => null, 'deductible' => 3000, 'base' => 1030, 'reason' => $unlinked],
        ];
    }

    #[DataProvider('funded')]
    public function testCorrectionBesideFundedCost(string $way, ?int $original, int $deductible, int $base, ?string $reason, string $grant = '100.00', int $drawn = 7000, bool $pooled = false): void
    {
        [$cost, $credit] = $this->ledger($original, $grant);
        $allowed = [$credit => -$deductible];
        if ($way === 'shared') {
            $this->confirmEarlier([[$this->grant, $cost, $drawn]], [[$cost, $credit]], $allowed);
        } elseif ($way === 'other') {
            $this->post('602', '50.00');
            $this->confirm([[$this->grant, $cost, 10000]], [[$this->post('518', '50.00'), $credit]], $allowed);
        } elseif ($way === 'separate') {
            $this->confirm([[$this->grant, $cost, 10000]], [[$credit]], $allowed);
        } else {
            $this->confirm([], [], $allowed + [$cost => 0]);
        }
        self::assertSame([$base, $reason === null ? [] : [$credit => $reason], $pooled ? [$credit] : []], [$this->taxBase(), $this->reasons(), $this->pooled()]);
        if ($reason === NonprofitDppoCorrectionCheck::LOWERED) {
            self::assertFalse($this->check()['can_finalize']);
            return;
        }
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Oba výklady téhož fondu: použilo se jen 70, nebo celých 100. Text je uvede oba a netvrdí, že základ vychází nižší. */
    public function testBothReadingsOfLimitedDrawingCanBeFinalized(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->post('602', '50.00');
        $other = $this->post('518', '50.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([1000, [], [$credit], true], [$this->taxBase(), $this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
        $text = implode(' ', array_column($this->check()['checks'], null, 'key')['cost_corrections_review']['value']['issues']);
        foreach (['čerpání doplňte podle skutečnosti', 'základ daně se nemění', 'čerpání neměňte'] as $part) self::assertStringContainsString($part, $text);
        self::assertStringNotContainsString('nižší', $text);
        foreach ([7000 => 1000, 10000 => 1030] as $drawn => $base) {
            $this->confirm([[$this->grant, $cost, $drawn]], [[$other, $credit]], [$credit => -3000]);
            self::assertSame([$base, [], []], [$this->taxBase(), $this->reasons(), $this->pooled()]);
        }
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /**
     * Rozhodnutí: oprava, která strop snížila na nulu, upozornění nedostane. Na náklad se nečerpá a stejně vypadá i správné
     * řešení, kdy se oprava přesune do fondu nákladu, na který se nečerpá. Kontrola to nerozliší.
     */
    public function testCorrectionThatLeavesNothingToDrawIsNotReported(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $this->grant = $this->post('602', '100.00');
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-100.00', source: $this->purchase($invoice));
        $this->confirm([], [[$cost, $credit]]);
        self::assertSame([[], [], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Dotace přijatá loni a čerpaná letos: chybná oprava dokončení zastaví, vyčerpaný fond jen upozorní a dokončení projde. */
    public function testGrantOfPriorYearWithCostCorrection(): void
    {
        $current = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $first = $this->post('518', '100.00', '2025-06-01', $invoice);
        $this->grant = $this->post('602', '150.00', '2025-06-01');
        $this->priorGrant = true;
        [$status, $body] = $this->assess([], [], [$first => 10000]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $current;
        $this->post('602', '1000.00');
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));

        $this->post('602', '50.00');
        $this->confirm([[$this->grant, $cost, 10000]], [[$this->post('518', '50.00'), $credit]], [$credit => 0]);
        self::assertSame([1000, [$credit => NonprofitDppoCorrectionCheck::LOWERED], false], [$this->taxBase(), $this->reasons(), $this->check()['can_finalize']]);
        $this->assertFinalizationStopped();

        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([1000, [], [$credit], true], [$this->taxBase(), $this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
        // Neuznaná oprava ve vlastním fondu vedle čerpání loňské dotace: výsledek klesne právě o opravu.
        $line = 'line:' . $credit;
        self::assertSame($this->recalculated([], []) - 3000, $this->recalculated([$line => ['deductible_cents' => 0]], [$line => true]));
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Spolufinancování: fond vyplnila celá první dotace, druhá zůstala nenavázaná, protože se na náklad nevešla. */
    public function testPoolFilledByOneGrantWhileAnotherRemains(): void
    {
        [$cost, $credit] = $this->ledger(10000, '70.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([], $this->pooled());
        $this->otherGrants = [$this->post('602', '50.00')];
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Uznatelná část se bere po všech kráceních a strop plní i čerpání modulu fondů; jejich řádky jsou dodané. */
    public function testFundModuleReducesDeductiblePartAndCeiling(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->confirmEarlier([[$this->grant, $cost, 5000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([], $this->pooled());
        $assessment = $this->nonprofit()['assessment'];
        $rows = array_column($assessment['result']['rows'], null, 'id');
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        $period = $this->property('container')->get(AccountingPeriodRepository::class)->findById($this->supplier, $this->period);
        $limited = fn (array $rows): array => array_keys((new \ReflectionMethod($check, 'pools'))->invoke($check, $this->supplier, $assessment['id'], $period, $rows,
            [$credit => ['lines' => [['period_id' => 0]]]])['limited']);
        self::assertSame([], $limited($rows));
        $release = ['kind' => 'revenue', 'amount_cents' => 2000, 'decision' => ['title' => 'gift'], 'classification' => ['regime' => 'exempt']];
        $rows['line:0'] = $release + ['fund_release' => ['mode' => 'capital', 'cost_line_id' => $cost]];
        self::assertSame(['line:' . $credit], $limited($rows));
        $excluded = $rows;
        $excluded['line:' . $cost]['deductible_cents'] = 0;
        self::assertSame([], $limited($excluded));
    }

    /** Zúčtování modulu fondů na jiný náklad není zdroj se zbytkem. */
    public function testFundModuleReleaseIsNotRemainingSource(): void
    {
        [$cost, $credit] = $this->ledger(10000, '70.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        $assessment = $this->nonprofit()['assessment'];
        $rows = array_column($assessment['result']['rows'], null, 'id');
        $rows['line:0'] = ['kind' => 'revenue', 'amount_cents' => 1000, 'decision' => ['title' => 'gift'], 'classification' => ['regime' => 'exempt'],
            'fund_release' => ['mode' => 'capital', 'cost_line_id' => 0]];
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        $revision = $this->property('container')->get(NonprofitTaxAssessmentRepository::class)->find($this->supplier, $assessment['id']);
        self::assertFalse((new \ReflectionMethod($check, 'restrictingRemainder'))->invoke($check, $revision, $rows));
    }

    /** Oprava neuznaného nákladu ve společném fondu: neuznatelná část už čerpání nepokryje a J6 posouzení odmítlo i podle dřívějších pravidel. */
    public function testNonDeductibleCorrectionPooledWithFundedCostIsRefused(): void
    {
        [$cost, $credit] = $this->ledger(0);
        $this->calculator->earlierRules = true;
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
        $this->reverse($correction, $cancel);
        $this->confirm([], []);
        self::assertSame([900, [$cancel => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
        $this->confirm([], [], [$cancel => 0]);
        self::assertSame([1000, []], [$this->taxBase(), $this->reasons()]);
    }

    /** Storno dřívější opravy, u které není známé loňské zacházení, se ohlásí k ověření. */
    public function testCancelledCorrectionWithUnknownTreatmentWarns(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $correction = $this->post('518', '-100.00', '2025-06-01');
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '100.00');
        $this->reverse($correction, $cancel);
        $this->confirm([], []);
        self::assertSame([$cancel => NonprofitDppoCorrectionCheck::UNLINKED], $this->reasons());
    }

    /**
     * Dvě opravy zadané opačně chybně: loni uznaný náklad jako neuznaný a loni neuznaný jako uznaný. Rozhoduje společný výsledek.
     *
     * @return array<string, array{int, int, int}> oprava uznaného, oprava neuznaného nákladu v haléřích, základ v Kč
     */
    public static function oppositeMistakes(): array
    {
        return ['přesné vyrušení' => [3000, 3000, 1030], 'základ zůstane nižší' => [5000, 3000, 1030], 'základ zůstane vyšší' => [3000, 5000, 1050]];
    }

    #[DataProvider('oppositeMistakes')]
    public function testOppositeMistakesAreJudgedTogether(int $allowed, int $disallowed, int $base): void
    {
        $kc = static fn (int $cents): string => number_format(-$cents / 100, 2, '.', '');
        [$first, $second] = $this->priorInvoices([10000, 0]);
        $credits = [$this->post('518', $kc($allowed), source: $this->purchase($first)), $this->post('518', $kc($disallowed), source: $this->purchase($second))];
        $this->confirm([], [], [$credits[0] => 0, $credits[1] => -$disallowed]);
        $lower = $allowed > $disallowed;
        self::assertSame([$base, array_fill_keys($credits, $lower ? NonprofitDppoCorrectionCheck::LOWERED : NonprofitDppoCorrectionCheck::DIFFERENT)], [$this->taxBase(), $this->reasons()]);
        if ($lower) $this->assertFinalizationStopped();
        else self::assertTrue($this->check()['can_finalize']);
        // Opravená jen chyba, která základ zvyšovala: další kontrola druhou zastaví.
        $this->confirm([], [], [$credits[0] => 0, $credits[1] => 0]);
        self::assertSame([1000, [$credits[0] => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
        $this->assertFinalizationStopped();
        $this->confirm([], [], [$credits[0] => -$allowed, $credits[1] => 0]);
        self::assertSame([1000 + $allowed / 100, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Nejistý nález (zčásti uznaný náklad) prokázaný rozpor nevyruší. */
    public function testUncertainMistakeDoesNotOffsetProvenOne(): void
    {
        [$first, $second] = $this->priorInvoices([10000, 5000]);
        $credits = [$this->post('518', '-30.00', source: $this->purchase($first)), $this->post('518', '-60.00', source: $this->purchase($second))];
        $this->confirm([], [], [$credits[0] => 0, $credits[1] => -6000]);
        self::assertSame([$credits[0] => NonprofitDppoCorrectionCheck::LOWERED, $credits[1] => NonprofitDppoCorrectionCheck::PARTIAL], $this->reasons());
        $this->assertFinalizationStopped();
    }

    /** Neuznaná faktura stornovaná a znovu zaúčtovaná: dobropis patří k novému zaúčtování, storno jím přečerpané není. */
    public function testRepostedInvoiceWithCreditNotePasses(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', '2025-06-01', $invoice);
        [$status, $body] = $this->assess([], [], [$cost => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '-100.00');
        $this->reverse($cost, $cancel);
        $again = $this->post('518', '100.00');
        $this->pdo->prepare("UPDATE journal_entries SET source_type='purchase_invoice', source_id=? WHERE id=(SELECT entry_id FROM journal_entry_lines WHERE id=?)")->execute([$invoice, $again]);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->confirm([], [], [$cancel => 0, $again => 0, $credit => 0]);
        self::assertSame([1000, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /**
     * Loňská faktura letos stornovaná a znovu zaúčtovaná, nový zápis hradí dotace: storno patří do fondu jen z oprav a základ mění jen tím, co bylo
     * loni uznatelné. Ve fondu s novým zápisem ho posouzení odmítne.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([0, 1000])]
    #[\PHPUnit\Framework\Attributes\TestWith([10000, 1100])]
    public function testReversalOfPriorPostingStaysApartFromFundedRepostedInvoice(int $prior, int $base): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', '2025-06-01', $invoice);
        [$status, $body] = $this->assess([], [], [$cost => $prior]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $this->grant = $this->post('602', '100.00');
        $cancel = $this->post('518', '-100.00');
        $this->reverse($cost, $cancel);
        $again = $this->post('518', '100.00');
        $foreign = $this->post('518', '200.00');
        $this->pdo->prepare("UPDATE journal_entries SET source_type='purchase_invoice', source_id=? WHERE id=(SELECT entry_id FROM journal_entry_lines WHERE id=?)")->execute([$invoice, $again]);
        $deductible = [$cancel => -$prior, $foreign => 0];
        [$status, $body] = $this->assess([[$this->grant, $again, 10000]], [[$again, $foreign, $cancel]], $deductible);
        self::assertSame([422, 'nonprofit_tax_review_required', 'line:' . $cancel], [$status, $body['error']['code'] ?? null, $body['error']['source_id'] ?? null]);
        $this->confirm([[$this->grant, $again, 10000]], [[$cancel]], $deductible);
        self::assertSame([$base, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Dobropis z příštího roku dřívější rok nemění, i když je zaúčtovaný před jeho finalizací. */
    public function testLaterCreditNoteDoesNotChangeEarlierYear(): void
    {
        [$invoice] = $this->priorInvoices([0]);
        $credit = $this->post('518', '-80.00', source: $this->purchase($invoice));
        $this->nextPeriod('2027-06-30');
        $this->post('518', '-40.00', '2026-08-01', $this->purchase($invoice));
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([1000, []], [$this->taxBase(), $this->reasons()]);
    }

    /** Dobropis přesahuje neuznaný řádek dokladu: rozdíl prokazatelně patří do základu, zbytek jen odpovídá mezím. */
    public function testCreditNoteBeyondNonDeductiblePartOfInvoice(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00']], '2025-06-01', $invoice);
        [$status, $body] = $this->assess([], [], [$costs[0] => 10000, $costs[1] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credit = $this->post('518', '-100.00', source: $this->purchase($invoice));
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->assertFinalizationStopped();
        $this->confirm([], [], [$credit => -9000]);
        self::assertSame([[], true], [array_diff($this->reasons(), [NonprofitDppoCorrectionCheck::PARTIAL]), $this->check()['can_finalize']]);
    }

    /** Část téhož dokladu opravil už loňský dobropis: neuznané může být nejvýš tolik, kolik měl neuznaného celý doklad. */
    public function testSecondCreditNoteOfPartlyDeductibleInvoice(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00']], '2025-06-01', $invoice);
        $first = $this->post('518', '-10.00', '2025-06-02', $this->purchase($invoice));
        [$status, $body] = $this->assess([], [], [$costs[0] => 10000, $costs[1] => 0, $first => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credit = $this->post('518', '-90.00', source: $this->purchase($invoice));
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->confirm([], [], [$credit => -8000]);
        self::assertSame([[$credit => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /**
     * Meze dobropisů zčásti uznaného dokladu 518 100 Kč uznaných a 513 10 Kč neuznaných na dodaných řádcích.
     *
     * @param array<int,array{string,int,int,bool}> $notes řádek => účet, částka, zadaná uznatelná část, platí k závěru období
     * @param array<int,int> $expected řádky s prokázaným rozporem => správná uznatelná část
     */
    #[DataProvider('mixedDocuments')]
    public function testCreditNotesOfPartlyDeductibleInvoice(array $notes, array $expected, array $forced = []): void
    {
        $row = static fn (string $account, int $cents, int $deductible, bool $forced = false): array => ['kind' => 'expense', 'account_code' => $account, 'amount_cents' => $cents,
            'mandatory_non_deductible' => $forced, 'decision' => ['deductible_cents' => $deductible, 'title' => 'cost']];
        $rows = ['line:1' => $row('518', 10000, 10000), 'line:2' => $row('513', 1000, 0)];
        $candidates = $originals = [];
        foreach ($notes as $line => [$account, $cents, $deductible, $standing]) {
            $rows["line:$line"] = $row($account, $cents, $deductible, in_array($line, $forced, true));
            $candidates[$line] = "line:$line";
            $originals[$line] = ['basis' => CostCorrections::CREDIT_NOTE, 'document' => $document = [['line_id' => 1, 'period_id' => $this->period, 'account_code' => '518'], ['line_id' => 2, 'period_id' => $this->period, 'account_code' => '513']], 'lines' => $document,
                'total_cents' => 11000, 'corrected_cents' => 11000, 'standing' => $standing];
        }
        $found = (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class), $this->supplier, $this->period, $rows, [], $candidates, $originals);
        self::assertSame($expected, array_map(static fn (array $target): int => $target['cents'], array_filter($found,
            static fn (array $target, int $line): bool => $target['certain'] && $target['cents'] !== $notes[$line][2], ARRAY_FILTER_USE_BOTH)));
    }

    /** @return array<string, array{0:array<int,array{string,int,int,bool}>,1:array<int,int>,2?:list<int>}> */
    public static function mixedDocuments(): array
    {
        return [
            'platný dobropis' => [[3 => ['518', -9000, 0, true]], [3 => -8000]],
            'zrušený dobropis nic neprokazuje' => [[3 => ['518', -9000, 0, false]], []],
            'zrušený dobropis neovlivní platný' => [[3 => ['518', -9000, 0, false], 4 => ['518', -9000, 0, true]], [4 => -8000]],
            'dva dobropisy se sčítají' => [[3 => ['518', -6000, 0, true], 4 => ['518', -5000, -5000, true]], [3 => -5000]],
            'poměr zaokrouhlený po řádcích' => [[3 => ['518', -3670, -3336, true], 4 => ['518', -3670, -3336, true], 5 => ['518', -3660, -3327, true]], []],
            'uznané víc, než doklad měl' => [[3 => ['518', -10500, -10500, true]], [3 => -10000]],
            'opraví se řádek s účtem uznané části' => [[3 => ['518', -10000, -9000, true], 4 => ['513', -1000, 0, true]], [3 => -10000]],
            'změnitelný řádek má přednost před účtem' => [[3 => ['513', -10000, -9000, true], 4 => ['518', -1000, 0, true]], [3 => -10000], [4]],
            'ubere se řádku s jiným účtem' => [[3 => ['513', -1000, -1000, true], 4 => ['518', -10000, -10000, true]], [3 => 0]],
            'nedaňový řádek je až poslední' => [[3 => ['518', -10000, -9000, true], 4 => ['518', -1000, 0, true]], [3 => -10000], [4]],
        ];
    }

    /**
     * Faktura s řádky hlavní činnosti (mimo předmět daně) a hospodářské: dobropis se porovná s řádkem stejné činnosti. Loni
     * vyřazený náklad hlavní činnosti proto z hospodářské nedělá zčásti uznanou. Vazba činnost nedokládá, takže jen upozorní.
     */
    public function testCreditNoteFollowsTheActivityOfTheInvoiceLine(): void
    {
        $split = [['518', '60.00'], ['518', '40.00', ['activity' => 'economic']]];
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        [$mission] = $this->postLines($split, '2025-06-01', $invoice);
        $this->post('602', '1000.00', '2025-06-01');
        $this->nonbusiness = [$this->post('602', '100.00', '2025-06-01'), $this->post('518', '300.00', '2025-06-01'), $mission];
        [$status, $body] = $this->assess([], []);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $main = $this->post('518', '-60.00', source: $this->purchase($invoice));
        [$economic] = $this->postLines([['518', '-40.00', ['activity' => 'economic']]], source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $main];
        $this->confirm([], [], [$economic => 0]);
        self::assertSame([1000, [$economic => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->taxBase(), $this->reasons(), $this->check()['can_finalize']]);
        $this->confirm([], []);
        self::assertSame([1040, []], [$this->taxBase(), $this->reasons()]);
        // Hospodářský řádek na nedaňovém dokladu: uznaná část opravy v činnosti mimo předmět daně do základu nic nevrací.
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=(SELECT e.source_id FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id WHERE l.id=?)')->execute([$economic]);
        $this->confirm([], [], [$economic => 0]);
        self::assertSame([1000, [$economic => NonprofitDppoCorrectionCheck::PARTIAL]], [$this->taxBase(), $this->reasons()]);
    }

    /**
     * Doklad 518 100 Kč uznaných v hlavní činnosti a 518 10 Kč neuznaných v hospodářské. Rozdíl nepřipadne jiné činnosti
     * a prokázané je jen to, co platí pro celý doklad: dobropis může patřit i k řádku jiné činnosti.
     *
     * @param list<array{0:string,1:int,2:int,3?:string}> $notes činnost, částka, zadaná uznatelná část a účet
     * @param array<int,int> $expected řádky s prokázaným rozporem => správná uznatelná část
     */
    #[DataProvider('activities')]
    public function testCreditNotesOfInvoiceWithTwoActivities(array $notes, array $expected): void
    {
        $row = static fn (string $activity, int $cents, int $deductible): array => ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => $cents, 'activity' => $activity,
            'activity_kind_id' => 1, 'decision' => ['deductible_cents' => $deductible, 'title' => 'cost']];
        $rows = ['line:1' => $row('main', 10000, 10000), 'line:2' => $row('economic', 1000, 0)];
        $candidates = $originals = [];
        foreach ($notes as $index => $note) {
            $line = 3 + $index;
            $rows["line:$line"] = ['account_code' => $note[3] ?? '518'] + $row($note[0], $note[1], $note[2]);
            $candidates[$line] = "line:$line";
            $originals[$line] = ['basis' => CostCorrections::CREDIT_NOTE, 'document' => $document = [['line_id' => 1, 'period_id' => $this->period, 'account_code' => '518'], ['line_id' => 2, 'period_id' => $this->period, 'account_code' => '518']], 'lines' => $document,
                'total_cents' => 11000, 'corrected_cents' => 11000, 'standing' => true];
        }
        $found = (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class), $this->supplier, $this->period, $rows, [], $candidates, $originals);
        self::assertSame($expected, array_map(static fn (array $target): int => $target['cents'], array_filter($found,
            static fn (array $target, int $line): bool => $target['certain'] && $target['cents'] !== $notes[$line - 3][2], ARRAY_FILTER_USE_BOTH)));
    }

    /** @return array<string, array{list<array{0:string,1:int,2:int,3?:string}>, array<int,int>}> */
    public static function activities(): array
    {
        return [
            'rozdíl patří hlavní činnosti' => [[['main', -10000, 0], ['economic', -1000, 0]], [3 => -10000]],
            'jiný účet' => [[['main', -10000, 0, '501'], ['economic', -1000, 0]], [3 => -10000]],
            'částka neuznaného řádku v jiné činnosti' => [[['main', -1000, 0]], []],
            'uznané víc, než doklad měl, ale ve dvou činnostech' => [[['main', -10500, -10500]], []],
            'větší než díl činnosti' => [[['economic', -5000, 0]], [3 => -4000]],
            'dva dobropisy dohromady větší než díl činnosti' => [[['economic', -800, -800], ['economic', -800, -800]], []],
            'činnost, kterou doklad nemá' => [[['other', -5000, 0]], [3 => -4000]],
        ];
    }

    /** Dobropis rozdělený jiným klíčem než faktura: činnosti se poměrem liší, celý doklad ale sedí. Chybu v součtu pozná dál. */
    public function testAllocatedCreditNoteWithAnotherKey(): void
    {
        $row = static fn (string $activity, int $cents, int $deductible): array => ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => $cents, 'activity' => $activity,
            'activity_kind_id' => 1, 'decision' => ['deductible_cents' => $deductible, 'title' => 'cost']];
        $line = fn (int $id): array => ['line_id' => $id, 'period_id' => $this->period, 'account_code' => '518'];
        $proven = function (int $entered) use ($row, $line): array {
            $rows = ['line:1' => $row('main', 6000, 6000), 'line:2' => $row('main', 600, 0), 'line:3' => $row('economic', 4000, 4000), 'line:4' => $row('economic', 400, 0),
                'line:5' => $row('economic', -1200, $entered), 'line:6' => $row('economic', -600, 0), 'line:7' => $row('main', -800, -800), 'line:8' => $row('main', -400, 0)];
            $note = ['basis' => CostCorrections::CREDIT_NOTE, 'document' => array_map($line, [1, 2, 3, 4]), 'total_cents' => 11000, 'corrected_cents' => 3000, 'standing' => true];
            [$main, $economic] = [$note + ['lines' => array_map($line, [1, 2])], $note + ['lines' => array_map($line, [3, 4])]];
            $found = (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class),
                $this->supplier, $this->period, $rows, [], [5 => 'line:5', 6 => 'line:6', 7 => 'line:7', 8 => 'line:8'], [5 => $economic, 6 => $economic, 7 => $main, 8 => $main]);

            return array_filter($found, static fn (array $target): bool => $target['certain']);
        };
        self::assertSame([[], true], [$proven(-1200), $proven(0) !== []]);
    }

    /**
     * Hlavní činnost byla loni mimo předmět daně, z faktury 100 Kč je proto uznaných jen 40 Kč hospodářské. Letošní jiný klíč
     * ani celý dobropis v hlavní činnosti správné zadání 40 Kč nezpochybní.
     */
    public function testCreditNoteWithinDocumentBoundsIsNotProvenByOnePart(): void
    {
        $row = static fn (string $activity, int $cents, int $deductible): array => ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => $cents, 'activity' => $activity,
            'activity_kind_id' => 1, 'decision' => ['deductible_cents' => $deductible, 'title' => 'cost']];
        $line = fn (int $id): array => ['line_id' => $id, 'period_id' => $this->period, 'account_code' => '518'];
        $note = ['basis' => CostCorrections::CREDIT_NOTE, 'document' => [$line(1), $line(2)], 'total_cents' => 10000, 'corrected_cents' => 10000, 'standing' => true];
        $expected = fn (array $rows, array $originals): array => (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class),
            $this->supplier, $this->period, ['line:1' => $row('main', 6000, 0), 'line:2' => $row('economic', 4000, 4000)] + $rows, [], array_combine(array_keys($originals), array_keys($rows)), $originals);
        $found = $expected(['line:3' => $row('main', -5000, 0), 'line:4' => $row('economic', -5000, -4000)], [3 => $note + ['lines' => [$line(1)]], 4 => $note + ['lines' => [$line(2)]]]);
        self::assertSame([false, false], array_values(array_column($found, 'certain')));
        $found = $expected(['line:3' => $row('main', -10000, -4000)], [3 => $note + ['lines' => [$line(1), $line(2)]]]);
        self::assertSame([-4000, false], [$found[3]['cents'], $found[3]['certain']]);
        // Jiný klíč ve dvou řádcích: odhad 0 a 30 Kč by byl pod mezí 40 Kč, správné zadání proto odpovídá.
        $found = $expected(['line:3' => $row('main', -7000, -1000), 'line:4' => $row('economic', -3000, -3000)], [3 => $note + ['lines' => [$line(1)]], 4 => $note + ['lines' => [$line(2)]]]);
        self::assertSame([-1000, -3000], [$found[3]['cents'], $found[4]['cents']]);
    }

    /** Letošní faktura s hlavní činností mimo předmět daně: základ snížilo jen 40 Kč, víc se dobropisem v hospodářské nevrací. */
    public function testCreditNoteOfCurrentInvoiceWithActivityOutOfScope(): void
    {
        $this->post('602', '1000.00');
        $invoice = $this->purchase();
        [$main] = $this->postLines([['518', '60.00'], ['518', '40.00', ['activity' => 'economic']]], source: $invoice);
        [$credit] = $this->postLines([['518', '-50.00', ['activity' => 'economic']]], source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $main];
        $this->confirm([], [], [$credit => -4000]);
        self::assertSame([[$credit => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Přeplacený neuznaný doklad: rozdíl připadne platnému dobropisu, ne zrušenému. */
    public function testOverpaymentBelongsToStandingCreditNote(): void
    {
        $row = static fn (int $cents): array => ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => $cents, 'decision' => ['deductible_cents' => 0, 'title' => 'cost']];
        $line = [['line_id' => 1, 'period_id' => $this->period, 'account_code' => '518']];
        $note = ['basis' => CostCorrections::CREDIT_NOTE, 'lines' => $line, 'document' => $line, 'total_cents' => 10000, 'corrected_cents' => 12000];
        $found = (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class), $this->supplier, $this->period,
            ['line:1' => $row(10000), 'line:3' => $row(-2000), 'line:4' => $row(-2000)], [], [3 => 'line:3', 4 => 'line:4'], [3 => $note + ['standing' => true], 4 => $note + ['standing' => false]]);
        self::assertSame([-2000, 0], [$found[3]['cents'], $found[4]['cents']]);
    }

    /** Nedaňový dobropis smíšené faktury: vejde-li se do neuznané části, je v pořádku. Co přesahuje, do základu patří. */
    public function testForcedCreditNoteOfPartlyDeductibleInvoice(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00']], '2025-06-01', $invoice);
        [$status, $body] = $this->assess([], [], [$costs[1] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credit = $this->nonDeductibleCredit($invoice, '-5.00');
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
        $large = $this->nonDeductibleCredit($invoice, '-50.00');
        $this->confirm([], [], [$credit => 0, $large => 0]);
        self::assertContains(NonprofitDppoCorrectionCheck::FORCED, $this->reasons());
        $this->assertFinalizationStopped();
    }

    /** Loni byl náklad uznaný ze 40 %: každý řádek nedaňového dobropisu se do neuznané části vejde, dohromady ne. */
    public function testForcedCreditNoteLinesAreAddedUp(): void
    {
        [$invoice] = $this->priorInvoices([4000]);
        $credits = $this->postLines([['518', '-60.00'], ['518', '-40.00']], source: $note = $this->purchase($invoice));
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=?')->execute([$note]);
        $this->confirm([], [], array_fill_keys($credits, 0));
        self::assertSame([array_fill_keys($credits, NonprofitDppoCorrectionCheck::PARTIAL), true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Zčásti uznaná faktura i její dobropisy celé v činnosti mimo předmět daně: správné zadání se nevypíše. */
    public function testForcedCreditNoteEntirelyOutOfScopeIsNotReported(): void
    {
        $this->post('602', '1000.00');
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '100.00']], source: $invoice);
        $credit = $this->post('518', '-100.00', source: $this->purchase($invoice));
        $forced = $this->nonDeductibleCredit($invoice, '-100.00');
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), ...$costs, $credit, $forced];
        $this->confirm([], [], [$costs[1] => 0, $forced => 0]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Hlavní činnost byla mimo předmět daně loni i letos: její dobropis zadaný jako uznaný do základu nic nevrací, neuznanou část proto vyčerpá. */
    public function testForcedCreditNoteBesideCreditNoteOutOfScopeWarns(): void
    {
        $economic = ['activity' => 'economic'];
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '60.00'], ['518', '40.00', $economic], ['518', '1.00', $economic]], '2025-06-01', $invoice);
        $this->post('602', '1000.00', '2025-06-01');
        $this->nonbusiness = [$this->post('602', '100.00', '2025-06-01'), $this->post('518', '300.00', '2025-06-01'), $costs[0]];
        [$status, $body] = $this->assess([], [], [$costs[2] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $main = $this->post('518', '-60.00', source: $this->purchase($invoice));
        [$forced] = $this->postLines([['518', '-40.00', $economic]], source: $note = $this->purchase($invoice));
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=?')->execute([$note]);
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $main];
        $this->confirm([], [], [$forced => 0]);
        self::assertSame([[$forced => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Hospodářská činnost má na faktuře vše uznané: neuznaná část hlavní činnosti nulu jejího dobropisu nevysvětlí. */
    public function testForcedCreditNoteOfFullyDeductibleActivityWarns(): void
    {
        $this->post('602', '1000.00');
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '60.00'], ['518', '40.00', ['activity' => 'economic']]], source: $invoice);
        [$forced] = $this->postLines([['518', '-40.00', ['activity' => 'economic']]], source: $note = $this->purchase($invoice));
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=?')->execute([$note]);
        $this->confirm([], [], [$costs[0] => 0, $forced => 0]);
        self::assertSame([[$forced => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** U nedaňového dobropisu bez známého nákladu je nula obvyklá a jinak zadat nejde, k ověření se proto nevypíše. */
    public function testForcedCreditNoteOfUnknownCostIsNotReported(): void
    {
        $this->post('602', '1000.00');
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $this->post('518', '100.00', '2025-06-01', $invoice = $this->purchase());
        $this->period = $period;
        $this->confirm([], [], [$this->nonDeductibleCredit(null, '-10.00') => 0, $this->nonDeductibleCredit($invoice, '-10.00') => 0]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Řádek hospodářské činnosti na téže faktuře nesmí zakrýt dobropis, který by hlavní činnost vrátil do předmětu daně. */
    public function testForcedCreditNoteOutOfScopeOnSharedInvoiceWarns(): void
    {
        $this->post('602', '1000.00');
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '100.00'], ['518', '10.00', ['activity' => 'economic']]], source: $invoice);
        $forced = $this->nonDeductibleCredit($invoice, '-200.00');
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '50.00'), $costs[0], $costs[1], $forced];
        $this->confirm([], [], [$costs[1] => 0, $forced => 0]);
        self::assertSame([[$forced => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Hlavní činnost byla loni v předmětu daně a letos není: její uznaný dobropis neuznanou část faktury nevyčerpá. */
    public function testForcedCreditNoteWhenActivityLeftScopeIsNotReported(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $economic = ['activity' => 'economic'];
        $costs = $this->postLines([['518', '60.00'], ['518', '40.00', $economic], ['518', '6.00'], ['518', '4.00', $economic]], '2025-06-01', $invoice);
        [$status, $body] = $this->assess([], [], [$costs[2] => 0, $costs[3] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credits = $this->postLines([['518', '-60.00'], ['518', '-40.00', $economic]], source: $this->purchase($invoice));
        $forced = $this->postLines([['518', '-6.00'], ['518', '-4.00', $economic]], source: $note = $this->purchase($invoice));
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=?')->execute([$note]);
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $credits[0], $forced[0]];
        $this->confirm([], [], array_fill_keys($forced, 0));
        self::assertSame([], array_intersect_key($this->reasons(), array_flip($forced)));
        self::assertTrue($this->check()['can_finalize']);
    }

    /** Neuznanou část vyčerpal už loňský dobropis, letošní nedaňový se do ní proto nevejde. */
    public function testForcedCreditNoteAfterPriorCreditNoteWarns(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00']], '2025-06-01', $invoice);
        $first = $this->post('518', '-10.00', '2025-06-02', $this->purchase($invoice));
        [$status, $body] = $this->assess([], [], [$costs[1] => 0, $first => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credit = $this->nonDeductibleCredit($invoice, '-10.00');
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([[$credit => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Storno zčásti uznaného nákladu na dokladu mezitím označeném jako nedaňový: nula správně být nemůže. */
    public function testForcedReversalOfPartlyDeductibleCostWarns(): void
    {
        [$invoice] = $this->priorInvoices([4000]);
        $cost = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN journal_entries e ON e.id=l.entry_id JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE e.supplier_id={$this->supplier} AND e.source_type='purchase_invoice' AND e.source_id=$invoice AND a.account_code='518'")->fetchColumn();
        $this->reverse($cost, $cancel = $this->post('518', '-100.00'));
        // Storno přebírá daňovou uznatelnost dokladu, jehož zápis ruší.
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=?')->execute([$invoice]);
        $this->confirm([], [], [$cancel => 0]);
        self::assertSame([[$cancel => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Uznaná část zrušeného dobropisu se s neuznanou částí platného nevyrovná. */
    public function testCancelledCreditNoteDoesNotMakeRoomForForcedOne(): void
    {
        $row = static fn (int $cents, int $deductible): array => ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => $cents, 'decision' => ['deductible_cents' => $deductible, 'title' => 'cost']];
        $line = [['line_id' => 1, 'period_id' => $this->period, 'account_code' => '518']];
        $note = ['basis' => CostCorrections::CREDIT_NOTE, 'lines' => $line, 'document' => $line, 'total_cents' => 10000, 'corrected_cents' => 7000];
        $fits = fn (int $credit): bool => (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class), $this->supplier, $this->period,
            ['line:1' => $row(10000, 4000), 'line:3' => $row(-7000, $credit), 'line:4' => $row(-2000, -2000)], [], [3 => 'line:3', 4 => 'line:4'], [3 => $note + ['standing' => true], 4 => $note + ['standing' => false]])[3]['fits'];
        self::assertSame([false, true], [$fits(0), $fits(-1000)]);
    }

    /** Faktura celá uznaná v obou činnostech: dobropis vrátí hlavní činnost do předmětu daně, zadání nulou proto zastaví. */
    public function testCorrectionReturningActivityIntoScopeOnSharedInvoice(): void
    {
        $this->post('602', '1000.00');
        $invoice = $this->purchase();
        [$main] = $this->postLines([['518', '150.00'], ['518', '10.00', ['activity' => 'economic']]], source: $invoice);
        $credit = $this->post('518', '-100.00', source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $main, $credit];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->assertFinalizationStopped();
    }

    /** Nedaňový dobropis celého nákladu, který byl loni uznaný z 80 %: nula správně být nemůže. */
    public function testForcedCreditNoteLargerThanNonDeductiblePartWarns(): void
    {
        [$invoice] = $this->priorInvoices([8000]);
        $credit = $this->nonDeductibleCredit($invoice, '-100.00');
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([[$credit => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
        self::assertStringContainsString('opravte nejdřív účet', implode(' ', array_column($this->check()['checks'], null, 'key')['cost_corrections_review']['value']['issues']));
    }

    /** Letošní faktura celá v činnosti mimo předmět daně základ nesnížila, její dobropis v hospodářské činnosti proto nic nevrací. */
    public function testCreditNoteOfInvoiceEntirelyOutOfScope(): void
    {
        $this->post('602', '1000.00');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        [$main, $economic] = $this->postLines([['518', '-30.00'], ['518', '-20.00', ['activity' => 'economic']]], source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $cost, $main];
        $this->confirm([], [], [$economic => 0]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Hlavní činnost je letos mimo předmět daně: nula u jejího řádku základ nemění a rozdíl nepřejde na správně zadanou hospodářskou. */
    public function testDifferenceStaysWithActivityOutOfScope(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00', ['activity' => 'economic']], ['518', '10.00', ['activity' => 'economic']]], '2025-06-01', $invoice);
        $this->post('602', '1000.00', '2025-06-01');
        [$status, $body] = $this->assess([], [], [$costs[2] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        [$main, $economic] = $this->postLines([['518', '-100.00'], ['518', '-20.00', ['activity' => 'economic']]], source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $main];
        $this->confirm([], [], [$main => 0, $economic => -1000]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
        $this->confirm([], [], [$main => 0, $economic => 0]);
        self::assertSame([$economic => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->assertFinalizationStopped();
    }

    /** Ztrátovou činnost by správná uznatelná část opravy mohla vrátit do předmětu daně, nejistý rozdíl se proto vypíše. */
    public function testUncertainCorrectionOfActivityNearZeroIsReported(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '100.00']], '2025-06-01', $invoice);
        [$status, $body] = $this->assess([], [], [$costs[1] => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credit = $this->post('518', '-80.00', source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '130.00'), $credit];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame('out_of_scope', array_column($this->nonprofit()['assessment']['result']['rows'], null, 'id')['line:' . $credit]['classification']['regime']);
        self::assertSame([[$credit => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Loni byla hlavní činnost mimo předmět daně: její díl alokované faktury odhad hospodářské činnosti nezkreslí. */
    public function testAllocatedCreditNoteWithActivityOutOfScope(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00']], '2025-06-01', $invoice);
        [$main, $economic] = $this->allocate($costs[0], '2025-06-01');
        [$mainRest, $economicRest] = $this->allocate($costs[1], '2025-06-01');
        $this->post('602', '1000.00', '2025-06-01');
        $this->nonbusiness = [$this->post('602', '100.00', '2025-06-01'), $this->post('518', '300.00', '2025-06-01'), $main, $mainRest];
        [$status, $body] = $this->assess([], [], [$mainRest => 0, $economicRest => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        [$main, $economic] = $this->allocate($this->post('518', '-100.00', source: $this->purchase($invoice)));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $main];
        $this->confirm([], [], [$economic => 0]);
        self::assertSame([[$economic => NonprofitDppoCorrectionCheck::PARTIAL], true], [$this->reasons(), $this->check()['can_finalize']]);
        $this->confirm([], [], [$economic => -3636]);
        self::assertSame([], $this->reasons());
    }

    /** Faktura i dobropis rozdělené společnou alokací: meze platí pro celý doklad, ne pro každý díl zvlášť. */
    public function testAllocatedCreditNoteOfPartlyDeductibleInvoice(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $costs = $this->postLines([['518', '100.00'], ['518', '10.00']], '2025-06-01', $invoice);
        $deductible = array_fill_keys($this->allocate($costs[0], '2025-06-01'), null);
        $non = array_fill_keys($this->allocate($costs[1], '2025-06-01'), 0);
        foreach (array_keys($deductible) as $line) $deductible[$line] = (int) round(100 * (float) $this->pdo->query("SELECT amount FROM journal_entry_lines WHERE id=$line")->fetchColumn());
        [$status, $body] = $this->assess([], [], $deductible + $non);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $credits = $this->allocate($this->post('518', '-90.00', source: $this->purchase($invoice)));
        $this->confirm([], [], array_fill_keys($credits, 0));
        self::assertSame([true, false], [in_array(NonprofitDppoCorrectionCheck::LOWERED, $this->reasons(), true), $this->check()['can_finalize']]);
    }

    /** Oprava uznaného nákladu zadaná titulem „vyloučený náklad“: dopad jde spočítat a hláška je přesná. */
    public function testCorrectionEnteredAsExcludedCostIsCalculated(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->titles = [$credit => 'excluded_cost'];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([1000, [$credit => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
    }

    /** Nedaňový dobropis v činnosti, kterou roční test vyřadí z předmětu daně: základ nemění, nález proto není. */
    public function testForcedCorrectionOutOfScopePasses(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $credit = $this->nonDeductibleCredit($invoice, '-19.00');
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $credit];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Hrazený náklad zadaný jako neuznaný čerpání nekrátí, oprava ve stejném fondu proto základ nesnižuje. */
    public function testPoolOfNonDeductibleFundedCostPasses(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$cost => 0, $credit => -3000]);
        self::assertSame([1030, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Hrazený náklad je neuznaný celý, chybně zadaná oprava ve stejném fondu proto základ snižuje i při vyčerpané dotaci. */
    public function testMistakeInPoolOfNonDeductibleFundedCostIsStopped(): void
    {
        [$cost, $credit] = $this->ledger(10000, '70.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$cost => 0, $credit => 0]);
        self::assertSame([1000, [$credit => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
        $this->assertFinalizationStopped();
    }

    /** Čerpání v celých korunách pod stropem fondu je čerpání do stropu. */
    public function testDrawingRoundedToCrownsIsLimitedByThePool(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->confirmEarlier([[$this->grant, $cost, 6950]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit]], [$this->reasons(), $this->pooled()]);
    }

    /** Fond plní i zdaněný dar, který náklad nekrátí: oprava přesto omezila čerpání dotace. */
    public function testPoolFilledByTaxedGiftIsLimited(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $gift = $this->post('602', '20.00');
        $this->taxedGifts = [$gift => 'separate_taxable_income'];
        $this->confirmEarlier([[$this->grant, $cost, 5000], [$gift, $cost, 2000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Dar v ročním testu, který činnost vyřadí z předmětu daně: krátí náklad stejně jako dotace. */
    public function testPoolFundedByGiftInAnnualTestWarns(): void
    {
        [$cost, $credit, $gift] = $this->giftInAnnualTest();
        $this->confirmEarlier([[$gift, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Dar z ročního testu na náklad zadaný jako neuznaný nic nekrátí, přiznání je správně. */
    public function testGiftInAnnualTestOnNonDeductibleCostPasses(): void
    {
        [$cost, $credit, $gift] = $this->giftInAnnualTest();
        $this->confirmEarlier([[$gift, $cost, 7000]], [[$cost, $credit]], [$cost => 0, $credit => -3000]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Zčásti uznaný hrazený náklad: vyšší čerpání mohlo krýt i uznanou část, kontrola upozorní. */
    #[DataProvider('remainingGrants')]
    public function testPartlyDeductibleFundedCostWarns(string $grant): void
    {
        [$cost, $credit] = $this->ledger(10000, $grant);
        $this->confirmEarlier([[$this->grant, $cost, 7000, 5000]], [[$cost, $credit]], [$cost => 6000, $credit => -3000]);
        self::assertSame([[], [$credit]], [$this->reasons(), $this->pooled()]);
        // Kryje-li čerpání celou uznatelnou část, vyšší čerpání už nic nezmění.
        $this->confirmEarlier([[$this->grant, $cost, 7000, 6000]], [[$cost, $credit]], [$cost => 6000, $credit => -3000]);
        self::assertSame([], $this->pooled());
        $this->confirmEarlier([[$this->grant, $cost, 7000, 5000]], [[$cost, $credit]], [$cost => 6000, $credit => -3000]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** @return array<string, array{string}> */
    public static function remainingGrants(): array
    {
        return ['zbytek na část nákladu' => ['85.00'], 'zbytek na celý náklad' => ['100.00']];
    }

    /** Náklad činnosti mimo předmět daně uznatelnou část po ročním testu nemá, upozornění proto není. */
    public function testFundedCostOutOfScopeIsNotReported(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->nonbusiness = [$cost, $credit, $this->post('518', '300.00')];
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Hrazený náklad s letošním dobropisem téže faktury. */
    public function testFundedCostWithCurrentCreditNoteWarns(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $this->grant = $this->post('602', '120.00');
        $cost = $this->post('518', '100.00', source: $current = $this->purchase());
        $note = $this->post('518', '-30.00', source: $this->purchase($current));
        $credit = $this->post('518', '-20.00', source: $this->purchase($invoice));
        $this->confirmEarlier([[$this->grant, $cost, 5000]], [[$cost, $note, $credit]]);
        self::assertSame([[$credit], true], [$this->pooled(), $this->check()['can_finalize']]);
        // Dva hrazené náklady v jednom fondu, z toho jeden neuznaný.
        $other = $this->post('518', '50.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000], [$this->grant, $other, 3000]], [[$cost, $note, $other, $credit]], [$other => 0]);
        self::assertSame([1020, [$credit], true], [$this->taxBase(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Dva hrazené náklady v jednom fondu: na který by zbytek dotace připadl, účetnictví neříká. */
    public function testTwoFundedCostsInOnePoolWarn(): void
    {
        [$cost, $credit] = $this->ledger(10000, '150.00');
        $other = $this->post('518', '50.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000], [$this->grant, $other, 5000]], [[$cost, $other, $credit]]);
        self::assertSame([[$credit], true], [$this->pooled(), $this->check()['can_finalize']]);
    }

    /** Ve ztrátě: chybně zadaná oprava ztrátu zvyšuje, přiznání se zastaví. */
    public function testMistakeThatIncreasesTheLossStops(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $this->post('518', '2000.00');
        $credit = $this->post('518', '-100.00', source: $this->purchase($invoice));
        $this->confirm([], [], [$credit => 0]);
        self::assertSame(-100000, $this->nonprofit()['assessment']['result']['assessed_result_cents']);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        self::assertFalse($this->check()['can_finalize']);
    }

    /** Počet dotazů kontroly nezávisí na počtu oprav a chybně zadané se přepočtou všechny najednou. */
    public function testQueryCountDoesNotGrowWithCorrections(): void
    {
        $invoices = $this->priorInvoices(array_fill(0, 8, 10000));
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        $asked = fn (): int => (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
        $counts = [];
        foreach ([array_slice($invoices, 0, 1), array_slice($invoices, 1)] as $corrected) {
            foreach ($corrected as $invoice) $this->post('518', '-10.00', source: $this->purchase($invoice));
            $this->confirm([], []);
            $nonprofit = $this->nonprofit();
            $check->findings($this->supplier, $nonprofit);
            $before = $asked();
            self::assertSame([], $check->findings($this->supplier, $nonprofit));
            $counts[] = $asked() - $before;
        }
        self::assertGreaterThan(1, $counts[0]);
        self::assertSame($counts[0], $counts[1]);
        $credits = array_map(intval(...), $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN journal_entries e ON e.id=l.entry_id JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.supplier_id=" . $this->supplier . ' AND e.period_id=' . $this->period . " AND a.account_code='518' AND l.is_red_storno=1")->fetchAll(\PDO::FETCH_COLUMN));
        self::assertCount(8, $credits);
        $counts = [];
        foreach ([1, 8] as $wrong) {
            $this->confirm([], [], array_fill_keys(array_slice($credits, 0, $wrong), 0));
            $nonprofit = $this->nonprofit();
            $check->findings($this->supplier, $nonprofit);
            $before = $asked();
            self::assertCount($wrong, $check->findings($this->supplier, $nonprofit));
            $counts[] = $asked() - $before;
        }
        self::assertSame($counts[0], $counts[1]);
    }

    /** Prokázaný rozpor v uznatelné části zastaví i vedle fondu s omezeným čerpáním, ten zůstane jen v upozornění. */
    public function testProvenMistakeBesideLimitedPoolStops(): void
    {
        [$first, $second] = $this->priorInvoices([10000, 10000]);
        $this->grant = $this->post('602', '85.00');
        [$cost, $other] = [$this->post('518', '100.00'), $this->post('518', '50.00')];
        $credit = $this->post('518', '-30.00', source: $this->purchase($first));
        $wrong = $this->post('518', '-30.00', source: $this->purchase($second));
        $this->confirmEarlier([[$this->grant, $cost, 7000, 5000]], [[$cost, $credit], [$other, $wrong]], [$cost => 6000, $wrong => 0]);
        self::assertSame([[$wrong], [$credit]], array_map(fn (string $key): array => array_column(array_column($this->check()['checks'], null, 'key')[$key]['value']['items'], 'line_id'), ['cost_corrections', 'cost_corrections_review']));
        self::assertSame([[$wrong => NonprofitDppoCorrectionCheck::LOWERED], [$credit]], [$this->reasons(), $this->pooled()]);
        $this->assertFinalizationStopped();
    }

    /** Dotace společná pro náklad mimo předmět daně a pro zdaněný náklad: upozorní jen u zdaněného, ať jsou řádky v jakémkoli pořadí. */
    public function testSharedGrantWithCostOutOfScopeWarnsInAnyOrder(): void
    {
        [$first, $second] = $this->priorInvoices([10000, 10000]);
        $this->grant = $this->post('602', '170.00');
        $costs = [$this->post('518', '100.00'), $this->post('518', '100.00')];
        $credits = [$this->post('518', '-30.00', source: $this->purchase($first)), $this->post('518', '-30.00', source: $this->purchase($second))];
        $loss = $this->post('518', '300.00');
        foreach ([0, 1] as $outside) {
            $this->nonbusiness = [$costs[$outside], $credits[$outside], $loss];
            $this->confirmEarlier([[$this->grant, $costs[0], 7000], [$this->grant, $costs[1], 7000]], [[$costs[0], $credits[0]], [$costs[1], $credits[1]]]);
            self::assertSame([[$credits[1 - $outside]], true], [$this->pooled(), $this->check()['can_finalize']]);
        }
    }

    /** Osvobozený dar krátí náklad stejně jako dotace. */
    public function testPoolFundedByExemptGiftWarns(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->exemptGift = true;
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Opravené zadání, které J6 nepřijme: dopad se určit nedá a přiznání se zastaví. */
    public function testImpactThatCannotBeCalculatedStops(): void
    {
        [, $credit] = $this->ledger(10000);
        $this->confirm([], [], [$credit => -3000]);
        $assessment = $this->nonprofit()['assessment'];
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        $id = 'line:' . $credit;
        self::assertSame([$id => NonprofitDppoCorrectionCheck::UNKNOWN], (new \ReflectionMethod($check, 'impact'))->invoke($check, $this->supplier, $assessment['id'],
            array_column($assessment['result']['rows'], null, 'id'), [$id => ['cents' => -900000, 'certain' => true, 'title' => null]], [], [], $assessment['result']['assessed_result_cents']));
        self::assertContains(NonprofitDppoCorrectionCheck::UNKNOWN, NonprofitDppoCorrectionCheck::BLOCKING);
    }

    /** Náklad správy SVJ mimo předmět daně je neuznatelný ze zákona, uznatelnost jeho opravy se neposuzuje. */
    public function testStatutoryNonDeductibleOwnerCostIsSkipped(): void
    {
        $row = ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => -3000, 'origin' => ['type' => 'manual']];
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        self::assertSame([1 => 'line:1'], (new \ReflectionMethod($check, 'candidates'))->invoke($check, $this->supplier, $this->period,
            ['line:1' => $row + ['line_id' => 1], 'line:2' => $row + ['line_id' => 2, 'svj_owner_facts' => ['legal_basis' => 'synthetic']]]));
    }

    /** Fond plní i přímé krytí v zápisu nákladu, které výsledek J6 neukazuje. */
    public function testPoolFilledByDirectCoverageIsLimited(): void
    {
        [, $credit] = $this->ledger(10000);
        $this->account('648', 'revenue');
        [$cost] = $this->postLines([['518', '100.00'], ['648', '40.00']]);
        $this->confirmEarlier([[$this->grant, $cost, 3000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Zbytek dotace společné pro dva fondy: upozorní u obou. */
    public function testRemainingGrantSharedByTwoPoolsWarns(): void
    {
        [$first, $second] = $this->priorInvoices([10000, 10000]);
        $this->grant = $this->post('602', '170.00');
        $costs = [$this->post('518', '100.00'), $this->post('518', '100.00')];
        $credits = [$this->post('518', '-30.00', source: $this->purchase($first)), $this->post('518', '-30.00', source: $this->purchase($second))];
        $funding = [[$this->grant, $costs[0], 7000], [$this->grant, $costs[1], 7000]];
        $pools = [[$costs[0], $credits[0]], [$costs[1], $credits[1]]];
        // Na neuznaném nákladu vyšší čerpání nic nemění.
        foreach ([0, 1] as $excluded) {
            $this->confirmEarlier($funding, $pools, [$costs[$excluded] => 0]);
            self::assertSame([[$credits[1 - $excluded]], true], [$this->pooled(), $this->check()['can_finalize']]);
        }
        $this->confirmEarlier($funding, $pools);
        self::assertSame([$credits, true], [$this->pooled(), $this->check()['can_finalize']]);
    }

    /** Zdaněný dar náklad nekrátí: upozornění je jen tehdy, když vedle něj zbývá zdroj, který krátí. */
    public function testPoolFundedOnlyByTaxedGift(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $gift = $this->post('602', '100.00');
        $this->taxedGifts = [$gift => 'separate_taxable_income'];
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->confirmEarlier([[$gift, $cost, 7000]], [[$cost, $credit]]);
        self::assertSame([[], []], [$this->reasons(), $this->pooled()]);
        $this->grant = $this->post('602', '50.00');
        $this->confirmEarlier([[$gift, $cost, 7000]], [[$cost, $credit]]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Dar začne náklad krátit až po opravě jiné chyby, která drží činnost v zisku: ohlásí to následující kontrola. */
    public function testGiftRestrictingAfterAnotherFixIsReportedByTheNextCheck(): void
    {
        [$first, $second] = $this->priorInvoices([10000, 0]);
        $gift = $this->post('602', '100.00');
        $this->taxedGifts = [$gift => 'nonbusiness_activity'];
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-30.00', source: $this->purchase($first));
        $wrong = $this->post('518', '-30.00', source: $this->purchase($second));
        $this->nonbusiness = [$mission = $this->post('518', '110.00'), $wrong];
        $pools = [[$cost, $credit], [$mission, $wrong]];
        $this->confirmEarlier([[$gift, $cost, 7000]], $pools, [$wrong => -3000]);
        self::assertSame([$wrong => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->assertFinalizationStopped();
        $this->confirmEarlier([[$gift, $cost, 7000]], $pools, [$wrong => 0]);
        self::assertSame([[], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Přímé krytí v zápisu, který je stornovaný až v dalším roce, letos platí. */
    public function testDirectCoverageReversedNextYearStillCounts(): void
    {
        [, $credit] = $this->ledger(10000);
        $this->nextPeriod('2027-06-30');
        $this->account('648', 'revenue');
        [$cost] = $this->postLines([['518', '100.00'], ['648', '40.00']]);
        $this->reverse($cost, $this->postLines([['518', '-100.00'], ['648', '-40.00']], '2026-08-01')[0]);
        $this->confirmEarlier([[$this->grant, $cost, 3000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([[], [$credit]], [$this->reasons(), $this->pooled()]);
    }

    /** O tom, zda přímé krytí platí, rozhoduje stav nákladu ke konci období: storno zápisu i dvojice a obnovený náklad. */
    public function testDirectCoverageFollowsTheStateAtPeriodEnd(): void
    {
        $this->nextPeriod('2027-06-30');
        $this->account('648', 'revenue');
        $post = fn (string $sign = '', string $date = '2025-08-01'): int => $this->postLines([['518', $sign . '100.00'], ['648', $sign . '40.00']], $date)[0];
        $pair = function (int $line, int $reversal): void {
            $entry = fn (int $id): int => (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . $id)->fetchColumn();
            // Dvojici tvoří náklad s protiúčtem, tedy první dva řádky zápisu.
            $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id IN (?,?) AND line_no<=2')->execute([$this->supplier, $entry($line), $entry($reversal)]);
            $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no) VALUES(?,?,1,?,1)')->execute([$this->supplier, $entry($line), $entry($reversal)]);
        };
        $lines = ['platí' => $post(), 'storno v období' => $post(), 'storno po období' => $post(), 'dvojice v období' => $post(), 'dvojice po období' => $post(), 'obnovený' => $post()];
        $this->reverse($lines['storno v období'], $post('-'));
        $this->reverse($lines['storno po období'], $post('-', '2026-08-01'));
        $pair($lines['dvojice v období'], $post('-'));
        $pair($lines['dvojice po období'], $post('-', '2026-08-01'));
        $this->reverse($lines['obnovený'], $cancel = $post('-'));
        $this->reverse($cancel, $lines['storno storna'] = $post());
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        $period = $this->property('container')->get(AccountingPeriodRepository::class)->findById($this->supplier, $this->period);
        $covered = (new \ReflectionMethod($check, 'outside'))->invoke($check, $this->supplier, array_values($lines), $period);
        self::assertSame(['platí' => 4000, 'storno v období' => 0, 'storno po období' => 4000, 'dvojice v období' => 0, 'dvojice po období' => 4000, 'obnovený' => 4000, 'storno storna' => 0],
            array_map(static fn (int $line): int => $covered[$line] ?? 0, $lines));
    }

    /** Režim zdroje, který mezi letošními řádky není, se čte z uloženého posouzení; chybějící řádek je tu odebraný. */
    #[DataProvider('storedSources')]
    public function testRegimeOfSourceOutsideCurrentRowsComesFromTheAssessment(bool $taxed): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $source = $this->grant;
        if ($taxed) {
            $this->taxedGifts = [$source => 'separate_taxable_income'];
            $this->grant = 0;
        }
        $this->confirmEarlier([[$source, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        $assessment = $this->nonprofit()['assessment'];
        $rows = array_column($assessment['result']['rows'], null, 'id');
        unset($rows['line:' . $source]);
        $check = $this->property('container')->get(NonprofitDppoCorrectionCheck::class);
        $revision = $this->property('container')->get(NonprofitTaxAssessmentRepository::class)->find($this->supplier, $assessment['id']);
        self::assertSame(!$taxed, (new \ReflectionMethod($check, 'restrictingRemainder'))->invoke($check, $revision, $rows));
    }

    /** @return array<string, array{bool}> */
    public static function storedSources(): array
    {
        return ['zdaněný dar' => [true], 'dotace' => [false]];
    }

    /**
     * Rozhodnutí: loňské posouzení dokládá, jak se náklad loni uplatnil, i když se podklady loňského roku potom změnily.
     * Jiná změna loňska by jinak kontrolu vypnula.
     */
    public function testLaterChangeOfPriorYearKeepsItsAssessmentAsEvidence(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->post('518', '1.00', '2025-06-02');
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->assertFinalizationStopped();
    }

    /** Rozhodnutí: dotaci z dřívějšího roku bez vazby letošní posouzení neobsahuje, na její zbytek kontrola neupozorní. */
    public function testUnlinkedPriorYearGrantIsNotPartOfTheAssessment(): void
    {
        $current = $this->period;
        $this->period = $this->previousPeriod();
        $this->post('518', '100.00', '2025-06-01', $invoice = $this->purchase());
        $this->grant = $this->post('602', '50.00', '2025-06-01');
        [$status, $body] = $this->assess([], []);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $current;
        $this->post('602', '1000.00');
        $this->grant = $this->post('602', '70.00');
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]]);
        self::assertSame([[], [], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
    }

    /** Hrazený náklad je v činnosti jediný: oprava jde podle hlášky do fondu jen z oprav a čerpání zůstane. */
    public function testAdviceWithoutAnotherCostCanBeFollowed(): void
    {
        [$cost, $credit] = $this->ledger(0, '70.00');
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit]], [$credit => -3000]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::DIFFERENT], $this->reasons());
        $item = array_column($this->check()['checks'], null, 'key')['cost_corrections_review']['value']['items'][0];
        self::assertStringContainsString('přesuňte ji nejdřív do samostatného fondu nákladů', $item['issue']);
        $this->confirm([[$this->grant, $cost, 7000]], [[$credit]], [$credit => 0]);
        self::assertSame([970, [], []], [$this->taxBase(), $this->reasons(), $this->pooled()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Starší nestránkované posouzení: přepočet dá totéž co uložený výsledek a opravu přesune mimo fond hrazeného nákladu. */
    public function testCorrectedCalculationOfUnpagedAssessment(): void
    {
        $row = static fn (int $id, string $kind, int $cents): array => ['id' => 'line:' . $id, 'line_id' => $id, 'kind' => $kind, 'amount_cents' => $cents, 'activity' => 'main',
            'activity_kind_id' => 1, 'tax_regime' => 'subject', 'mandatory_non_deductible' => false, 'module_facts' => []];
        $snapshot = ['supplier_id' => $this->supplier, 'period' => ['id' => $this->period, 'fiscal_year' => 2026, 'starts_on' => '2025-07-01', 'ends_on' => '2026-06-30'],
            'frameworks' => ['cz_504'], 'ruleset' => NonprofitTaxRules::VERSION, 'assessment_support' => ['automatic' => true, 'documented_manual' => false,
                'automatic_from' => NonprofitTaxRules::AUTOMATIC_FROM, 'automatic_to' => NonprofitTaxRules::AUTOMATIC_TO],
            'sources' => [$row(1, 'revenue', 10000), $row(2, 'expense', 10000), $row(3, 'expense', -3000)], 'findings' => [], 'accounting_result_cents' => 3000, 'ledger' => [],
            'dimensions' => [], 'joint_projections' => [], 'source_references' => [], 'neutral_line_ids' => [], 'funding_history' => [], 'funding_reference_sources' => []];
        $snapshot['input_hash'] = NonprofitTaxRules::hash($snapshot);
        $cost = static fn (int $cents): array => ['title' => 'cost', 'evidence' => 'Synthetic cost', 'deductible_cents' => $cents, 'legal_basis' => 'zdp_24_1'];
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic statutes'], 'activities' => ['1' => ['evidence' => 'Synthetic activity']],
            'decisions' => ['line:1' => ['title' => 'gift', 'evidence' => 'Synthetic gift', 'deductible_cents' => 10000, 'legal_basis' => 'zdp_19b_2_b',
                'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Synthetic election']], 'line:2' => $cost(10000), 'line:3' => $cost(-3000)],
            'funding_sources' => [['anchor' => 'line:1', 'members' => ['line:1'], 'evidence' => 'Synthetic source']],
            'funding_costs' => [['anchor' => 'line:2', 'members' => ['line:2', 'line:3'], 'evidence' => 'Synthetic pool']],
            'funding' => [['source_id' => 'line:1', 'cost_id' => 'line:2', 'amount_cents' => 7000, 'evidence' => 'Synthetic use']]];
        $gift = $this->assertUnpagedRecalculation($snapshot, $assessment, 99);

        // Tentýž dar z dřívějšího roku, ze kterého už se 30 čerpalo: letošních 70 ho vyčerpá přesně.
        array_shift($snapshot['sources']);
        $snapshot['accounting_result_cents'] = -7000;
        $snapshot['funding_reference_sources'] = [$gift + ['reference_current' => true]];
        $snapshot['funding_history'] = [['status' => 'confirmed', 'current' => true, 'usage' => [['anchor' => 'line:1', 'members' => ['line:1'], 'drawdown_cents' => 3000]]]];
        unset($snapshot['input_hash'], $assessment['decisions']['line:1']);
        $snapshot['input_hash'] = NonprofitTaxRules::hash($snapshot);
        $this->assertUnpagedRecalculation($snapshot, $assessment, 100);
    }

    /** @return array<string,mixed> posouzený řádek daru, je-li letošní */
    private function assertUnpagedRecalculation(array $snapshot, array $assessment, int $revision): array
    {
        $stored = J6CalculatorFactory::legacy()->calculate($snapshot, $assessment);
        $this->pdo->prepare("INSERT INTO nonprofit_tax_assessments(supplier_id,period_id,revision_no,status,reason,ruleset,storage_version,input_hash,request_hash,idempotency_key,
            snapshot_json,assessment_json,result_json,created_by) VALUES(?,?,?,'confirmed','Synthetic',?,'legacy_json_v1',?,?,?,?,?,?,?)")
            ->execute([$this->supplier, $this->period, $revision, NonprofitTaxRules::VERSION, $snapshot['input_hash'], hash('sha256', 'unpaged' . $revision), 'unpaged' . $revision,
                NonprofitTaxRules::canonicalJson($snapshot), NonprofitTaxRules::canonicalJson($assessment), NonprofitTaxRules::canonicalJson($stored), $this->actor]);
        self::assertSame($stored['assessed_result_cents'], $this->recalculated([], []));
        $correct = ['line:3' => ['deductible_cents' => 0]];
        self::assertNull($this->recalculated($correct, []));
        self::assertSame($stored['assessed_result_cents'] - 3000, $this->recalculated($correct, ['line:3' => true]));

        return array_column($stored['rows'], null, 'id')['line:1'] ?? [];
    }

    /** Běžný dobropis ztrátové činnosti, která není předmětem daně loni ani letos, není nález ani vedle skutečné chyby jinde. */
    public function testCorrectionOfActivityOutOfScopeIsNotReported(): void
    {
        $current = $this->period;
        $this->period = $this->previousPeriod();
        $taxed = $this->purchase();
        $mission = $this->purchase();
        $this->post('518', '100.00', '2025-06-01', $taxed);
        $this->nonbusiness = [$this->post('602', '100.00', '2025-06-01'), $this->post('518', '300.00', '2025-06-01', $mission)];
        [$status, $body] = $this->assess([], []);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $current;
        $this->post('602', '1000.00');
        $credit = $this->post('518', '-30.00', source: $this->purchase($mission));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '300.00'), $credit];
        $this->confirm([], []);
        self::assertSame([1000, []], [$this->taxBase(), $this->reasons()]);
        $wrong = $this->post('518', '-30.00', source: $this->purchase($taxed));
        $this->confirm([], [], [$wrong => 0]);
        self::assertSame([$wrong => NonprofitDppoCorrectionCheck::LOWERED], $this->reasons());
        $this->assertFinalizationStopped();
    }

    /** Oprava, se kterou činnost v ročním testu vyjde v zisku, základ mění a kontrola ji vypíše. */
    public function testCorrectionThatBringsActivityIntoScopeIsReported(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '100.00'), $this->post('518', '110.00'), $credit];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([1000, [$credit => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
        $this->assertFinalizationStopped();
        $this->confirm([], []);
        self::assertSame([1020, []], [$this->taxBase(), $this->reasons()]);
    }

    /** Nedaňový dobropis vyrovnaný jinou chybou: rada pošle na účet nebo doklad, v posouzení to opravit nejde. */
    public function testForcedCorrectionOffsetByAnotherMistakePointsToTheDocument(): void
    {
        [$first, $second] = $this->priorInvoices([10000, 0]);
        $forced = $this->nonDeductibleCredit($first, '-30.00');
        $other = $this->post('518', '-50.00', source: $this->purchase($second));
        $this->confirm([], [], [$forced => 0]);
        self::assertSame([[$forced => NonprofitDppoCorrectionCheck::FORCED_OFFSET, $other => NonprofitDppoCorrectionCheck::DIFFERENT], true], [$this->reasons(), $this->check()['can_finalize']]);
        self::assertStringContainsString('daňovou uznatelnost dokladu', implode(' ', array_column($this->check()['checks'], null, 'key')['cost_corrections_review']['value']['issues']));
    }

    /**
     * Letošní dobropis a jeho storno, obojí zadané opačně než původní náklad: storno se řídí opraveným dobropisem. J6 přesné
     * storno téhož období z podkladů vyřazuje, zůstává jen při jiném členění nebo ve starším posouzení; řádky jsou proto dodané.
     */
    #[DataProvider('chains')]
    public function testReversedCorrectionFollowsTheOriginalCost(int $original, int $entered): void
    {
        $row = static fn (int $cents, int $deductible): array => ['kind' => 'expense', 'account_code' => '518', 'amount_cents' => $cents, 'decision' => ['deductible_cents' => $deductible, 'title' => 'cost']];
        $rows = ['line:1' => $row(10000, $original), 'line:2' => $row(-10000, -$entered), 'line:3' => $row(10000, $entered)];
        if ($entered === 0) $rows['line:2']['decision']['title'] = $rows['line:3']['decision']['title'] = 'excluded_cost';
        $from = fn (int $line, string $basis): array => ['basis' => $basis, 'document' => $lines = [['line_id' => $line, 'period_id' => $this->period, 'account_code' => '518']], 'lines' => $lines, 'total_cents' => 10000, 'corrected_cents' => $basis === CostCorrections::REVERSAL ? 10000 : 0, 'standing' => true];
        $expected = (new \ReflectionMethod(NonprofitDppoCorrectionCheck::class, 'expected'))->invoke($this->property('container')->get(NonprofitDppoCorrectionCheck::class),
            $this->supplier, $this->period, $rows, [], [3 => 'line:3', 2 => 'line:2'], [3 => $from(2, CostCorrections::REVERSAL), 2 => $from(1, CostCorrections::CREDIT_NOTE)]);
        self::assertSame([-$original, $original], [$expected[2]['cents'], $expected[3]['cents']]);
        self::assertSame([true, true], [$expected[2]['certain'], $expected[3]['certain']]);
        // Titul původního nákladu převezme i storno, s „vyloučeným nákladem“ by přepočet uznatelnou část odmítl.
        if ($original !== 0) self::assertSame(['cost', 'cost'], [$expected[2]['title'], $expected[3]['title']]);
    }

    /** @return array<string, array{int, int}> uznatelná část původního nákladu a zadaná u opravy a jejího storna */
    public static function chains(): array
    {
        return ['uznaný náklad' => [10000, 0], 'neuznaný náklad' => [0, 10000]];
    }

    /** Dobropis rozdělený společnou alokací se posuzuje po jejích řádcích podle loňské faktury. */
    public function testAllocatedCreditNoteFollowsTheInvoice(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $targets = $this->allocate($this->post('518', '-30.00', source: $this->purchase($invoice)));
        $this->confirm([], [], array_fill_keys($targets, 0));
        $reasons = array_fill_keys($targets, NonprofitDppoCorrectionCheck::LOWERED);
        ksort($reasons);
        self::assertSame([1000, $reasons], [$this->taxBase(), $this->reasons()]);
        $this->assertFinalizationStopped();
        $this->confirm([], []);
        self::assertSame([1030, []], [$this->taxBase(), $this->reasons()]);
    }

    /** Zacházení z dřívějšího roku určuje finální přiznání i s ručním připočtením; přiznání mimo výpočet 504 ho nedokládá. */
    public function testPriorTreatmentComesFromTheFinalReturn(): void
    {
        [, $credit] = $this->ledger(10000);
        $this->confirm([], [], [$credit => -3000]);
        $nonprofit = $this->nonprofit();
        $reasons = fn (): array => array_column($this->property('container')->get(NonprofitDppoCorrectionCheck::class)->findings($this->supplier, $nonprofit), 'reason', 'line_id');
        self::assertSame([], $reasons());
        $prior = 'line:' . $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN journal_entries e ON e.id=l.entry_id JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE e.supplier_id={$this->supplier} AND e.period_id<>{$this->period} AND a.account_code='518'")->fetchColumn();
        $row = ['id' => $prior, 'kind' => 'expense', 'amount_cents' => 10000, 'deductible_cents' => 10000, 'decision' => ['title' => 'cost']];
        $data = ['nonprofit' => ['assessment' => ['result' => ['rows' => [$row]]], 'adjustments' => [['kind' => 'expense_addback', 'source_id' => $prior, 'amount_cents' => 10000]]]];
        $this->pdo->prepare("INSERT INTO income_tax_returns(supplier_id,year,taxpayer_type,status,computed) VALUES(?,2025,'po','final',?)")
            ->execute([$this->supplier, json_encode(['podklady' => ['nonprofit_calculation' => ['data' => $data]]], JSON_THROW_ON_ERROR)]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::DIFFERENT], $reasons());
        $this->pdo->prepare("UPDATE income_tax_returns SET computed='{}' WHERE supplier_id=? AND year=2025")->execute([$this->supplier]);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::UNLINKED], $reasons());
    }

    /**
     * Rozhodnutí: storno dvou stejných částek na stejném účtu, z nichž byla uznaná jen jedna, neříká, který řádek ruší který
     * náklad. Kontrola původ nehádá a jen upozorní, stejně jako u odpisu, kde se uznatelná část řídí daňovým odpisem.
     */
    #[DataProvider('ambiguous')]
    public function testAmbiguousReversalOnlyWarns(string $account, array $deductible): void
    {
        $current = $this->period;
        $this->period = $this->previousPeriod();
        if ($account !== '518') $this->account($account, 'expense');
        $costs = $this->postLines(array_fill(0, count($deductible), [$account, '100.00']), '2025-06-01');
        [$status, $body] = $this->assess([], [], array_combine($costs, $deductible));
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $current;
        $this->post('602', '1000.00');
        $reversals = $this->postLines(array_fill(0, count($deductible), [$account, '-100.00']));
        $this->reverse($costs[0], $reversals[0]);
        $this->confirm([], [], array_fill_keys($reversals, 0));
        self::assertSame([array_fill_keys($reversals, NonprofitDppoCorrectionCheck::PARTIAL), true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** @return array<string, array{string, list<int>}> účet a uznatelné části loňských řádků po 100 Kč */
    public static function ambiguous(): array
    {
        return ['stejné částky' => ['518', [10000, 0]], 'odpis' => ['551', [10000]]];
    }

    /** Každá hláška kontroly má anglický text. */
    public function testMessagesAreTranslated(): void
    {
        $texts = array_filter((new \ReflectionClass(NonprofitDppoCorrectionCheck::class))->getConstants(\ReflectionClassConstant::IS_PRIVATE), static fn (mixed $value): bool => is_array($value) || (is_string($value) && str_contains($value, ' ')));
        $messages = array_filter(array_merge(...array_map(static fn (mixed $value): array => array_values((array) $value), array_values($texts))), static fn (string $text): bool => str_contains($text, ' '));
        self::assertGreaterThanOrEqual(12, count($messages));
        foreach ($messages as $message) self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'));
        $locale = Locale::current();
        Locale::set('en');
        try {
            $message = (new \ReflectionMethod(TaxReturnService::class, 'blockingMessage'))->invoke(null, [['key' => 'cost_corrections', 'value' => ['issues' => ['Synthetic issue.']]]]);
        } finally {
            Locale::set($locale);
        }
        self::assertSame('The tax return cannot be finalized. Synthetic issue.', $message);
    }

    /** Neosvobozený dar přijatý na fond se zdaní mimo výsledek J6 (ř. 30): rozhoduje základ včetně něj. */
    public function testGiftReceivedInFundCountsIntoTheBase(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $this->account('911', 'equity');
        $gift = $this->post('911', '1000.00');
        $this->taxedGifts = [$gift => 'nonbusiness_activity'];
        $credit = $this->post('518', '-100.00', source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('518', '1050.00'), $credit];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([1000, [$credit => NonprofitDppoCorrectionCheck::LOWERED]], [$this->taxBase(), $this->reasons()]);
        $this->assertFinalizationStopped();
        $this->confirm([], [], [$credit => -10000]);
        self::assertSame([1050, []], [$this->taxBase(), $this->reasons()]);
    }

    /**
     * Nedaňový dobropis ve zdaněné kohortě a v kohortě mimo předmět daně téže činnosti.
     *
     * @return array<string, array{string, ?string}>
     */
    public static function cohorts(): array
    {
        return ['zdaněná kohorta' => ['other', NonprofitDppoCorrectionCheck::FORCED], 'kohorta mimo předmět daně' => ['loss', null]];
    }

    #[DataProvider('cohorts')]
    public function testForcedCorrectionIsJudgedInItsCohort(string $cohort, ?string $reason): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $loss = [$this->post('602', '100.00'), $this->post('518', '300.00')];
        $other = [$this->post('602', '500.00'), $this->post('518', '200.00')];
        $credit = $this->nonDeductibleCredit($invoice, '-60.00');
        $this->nonbusiness = [...$loss, ...$other, $credit];
        $this->cohorts = array_fill_keys($loss, 'loss') + [$credit => $cohort];
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([1300, $reason === null ? [] : [$credit => $reason]], [$this->taxBase(), $this->reasons()]);
        self::assertSame($reason === null, $this->check()['can_finalize']);
    }

    /** Nedaňový dobropis vyšší než kterýkoli náklad ztrátové činnosti základ nemění a přiznání nezastaví. */
    public function testForcedCorrectionLargerThanAnyCostIsCalculated(): void
    {
        [$invoice] = $this->priorInvoices([10000]);
        $this->nonbusiness = [$this->post('602', '100.00')];
        for ($i = 0; $i < 6; ++$i) $this->nonbusiness[] = $this->post('518', '50.00');
        $this->nonbusiness[] = $credit = $this->nonDeductibleCredit($invoice, '-60.00');
        $this->confirm([], [], [$credit => 0]);
        self::assertSame([[], true], [$this->reasons(), $this->check()['can_finalize']]);
    }

    /** Ruční připočtení na ř. 40, které chybu v zadání vyrovnalo, dá správný základ a přiznání nezastaví. */
    public function testManualAddbackSettlesTheMistake(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $correction = $this->post('518', '-100.00', '2025-06-01');
        [$status, $body] = $this->assess([], [], [$correction => 0]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '100.00');
        $this->reverse($correction, $cancel);
        $this->confirm([], []);
        $nonprofit = $this->nonprofit();
        $reasons = fn (int $cents): array => array_column($this->property('container')->get(NonprofitDppoCorrectionCheck::class)->findings($this->supplier,
            ['adjustments' => [['kind' => 'expense_addback', 'source_id' => 'line:' . $cancel, 'amount_cents' => $cents]]] + $nonprofit), 'reason');
        self::assertSame([NonprofitDppoCorrectionCheck::DIFFERENT], $reasons(10000));
        self::assertSame([NonprofitDppoCorrectionCheck::LOWERED], $reasons(5000));
    }

    /** Porušené loňské posouzení nezabrání načtení přiznání a kontrola řekne, že neproběhla. */
    public function testDamagedPriorAssessmentIsReportedInsteadOfFailing(): void
    {
        [, $credit] = $this->ledger(10000);
        $this->confirm([], [], [$credit => -3000]);
        self::assertSame([], $this->reasons());
        $nonprofit = $this->nonprofit();
        $columns = $this->pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='nonprofit_tax_assessments' AND column_name<>'id'")->fetchAll(\PDO::FETCH_COLUMN);
        $damage = function (string $receipt, string $key) use ($columns, &$valid): void {
            $values = array_map(static fn (string $column): string => match ($column) {
                'idempotency_key' => "'$key'", 'revision_no' => '(SELECT MAX(r.revision_no)+1 FROM nonprofit_tax_assessments r WHERE r.supplier_id=a.supplier_id AND r.period_id=a.period_id)', 'j6_receipt_json' => $receipt, default => "`$column`",
            }, $columns);
            $this->pdo->prepare('INSERT INTO nonprofit_tax_assessments(`' . implode('`,`', $columns) . '`) SELECT ' . implode(',', $values)
                . ' FROM nonprofit_tax_assessments a WHERE id=?')->execute([$valid]);
        };
        $valid = (int) $this->pdo->query('SELECT MAX(id) FROM nonprofit_tax_assessments WHERE supplier_id=' . $this->supplier . ' AND period_id<>' . $this->period)->fetchColumn();
        $damage('NULL', 'damaged');
        $check = array_column($this->check()['checks'], null, 'key')['cost_corrections_review'];
        self::assertSame([false, 'warning', 'check_failed'], [$check['ok'], $check['severity'], $check['value']['reason']]);
        self::assertStringContainsString('nepodařilo zkontrolovat', $check['value']['issues'][0]);
        self::assertSame(930, $this->taxBase());
        foreach (['schema' => "'{}'", 'manifest' => "JSON_SET(j6_receipt_json,'$.snapshot.manifest_id',0)"] as $key => $receipt) {
            $damage($receipt, $key);
            self::assertSame(['check_failed'], array_column(array_column($this->property('container')->get(NonprofitDppoCorrectionCheck::class)->checks($this->supplier, $nonprofit), 'value'), 'reason'));
        }
    }

    /** Vazby storen poškozené až po potvrzení posouzení: kontrola nespadne a nesvítí jako splněná. */
    public function testBrokenLinkIsReportedInsteadOfFailing(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $cost = $this->post('518', '100.00', '2025-06-01');
        [$status, $body] = $this->assess([], [], [$cost => 10000]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '-100.00');
        $this->reverse($cost, $cancel);
        $this->confirm([], []);
        $container = $this->property('container');
        $nonprofit = $this->nonprofit();
        $check = $container->get(NonprofitDppoCorrectionCheck::class);
        self::assertSame([['cost_corrections', true]], array_map(static fn (array $item): array => [$item['key'], $item['ok']], $check->checks($this->supplier, $nonprofit)));
        $this->reverse($cancel, $cost);
        $broken = $check->checks($this->supplier, $nonprofit);
        self::assertSame([['cost_corrections_review', 'warning', false, 'check_failed']],
            array_map(static fn (array $item): array => [$item['key'], $item['severity'], $item['ok'], $item['value']['reason'] ?? null], $broken));
    }

    /** Omezené čerpání a jiná chyba, která základ zvyšuje: vypíše se obojí, finalizaci nic nebrání. */
    public function testLimitedPoolBesideAnotherMistakeIsReported(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $other = $this->post('518', '50.00', source: $invoice = $this->purchase());
        $second = $this->post('518', '-50.00', source: $this->purchase($invoice));
        $this->confirmEarlier([[$this->grant, $cost, 7000]], [[$cost, $credit], [$other, $second]], [$credit => -3000, $other => 0, $second => -5000]);
        self::assertSame([[$second => NonprofitDppoCorrectionCheck::DIFFERENT], [$credit], true], [$this->reasons(), $this->pooled(), $this->check()['can_finalize']]);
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
            $this->account($account, 'expense');
            $this->post($account, '-10.00');
        }
        // Náklady příštích období, které zaúčtovala uzávěrka, opravou nákladu nejsou.
        foreach (['prepaid_expense_accrual', 'small_asset_accrual'] as $type) {
            $this->pdo->prepare('UPDATE journal_entries SET source_type=? WHERE id=(SELECT entry_id FROM journal_entry_lines WHERE id=?)')->execute([$type, $this->post('518', '-50.00')]);
        }
        $this->confirm([], []);
        $check = $this->check();
        self::assertTrue($check['can_finalize']);
        $document = $this->pdo->query("SELECT COALESCE(NULLIF(e.document_no,''),e.description) FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id WHERE l.id=" . $credit)->fetchColumn();
        self::assertNotEmpty($document);
        $value = array_column($check['checks'], null, 'key')['cost_corrections_review']['value'];
        self::assertSame([['reason' => NonprofitDppoCorrectionCheck::UNLINKED, 'line_id' => $credit, 'document' => $document, 'date' => '2025-08-01', 'account_code' => '518', 'amount' => -30,
            'issue' => $value['issues'][0]]], $value['items']);
    }

    /** Odklad nákladu na příští období (MD 381) opravou není, ani po rozdělení alokací. Zrušení dohadu a rozpuštění odloženého dobropisu ano. */
    public function testDeferredCostIsNotCorrection(): void
    {
        $this->post('602', '1000.00');
        foreach (['381', '389'] as $account) $this->account($account, 'asset');
        $this->post('518', '500.00');
        $red = $this->post('518', '-50.00');
        $this->contra($red, '381');
        // Asistent uzávěrky účtuje kladně MD 381 / D 518.
        $assisted = $this->post('518', '-40.00');
        $this->contra($assisted, '381');
        $this->pdo->prepare("UPDATE journal_entry_lines SET side=IF(side='debit','credit','debit'), is_red_storno=0 WHERE entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)")->execute([$assisted]);
        $estimate = $this->post('518', '-60.00');
        $this->contra($estimate, '389');
        $release = $this->post('518', '-20.00');
        $this->pdo->prepare("UPDATE journal_entries SET source_type='prepaid_expense_accrual', source_id=? WHERE id=(SELECT entry_id FROM journal_entry_lines WHERE id=?)")
            ->execute([ClosingSourceId::PREPAID_EXPENSE_RELEASE_BASE + $this->period, $release]);
        $this->confirm([], []);
        self::assertSame(array_fill_keys([$estimate, $release], NonprofitDppoCorrectionCheck::UNLINKED), $this->reasons());
    }

    /** Odklad a zrušený dohad v jednom zápisu: ve dvojicích se pozná odklad, ve složeném zápisu se vypíše obojí. */
    public function testDeferredCostBesideCancelledEstimate(): void
    {
        $this->post('602', '1000.00');
        $this->post('518', '500.00');
        foreach (['381', '389'] as $account) $this->account($account, 'asset');
        [$deferred, $estimate] = $this->postLines([['518', '-50.00'], ['518', '-400.00']]);
        $this->contra($deferred, '381');
        $this->contra($estimate, '389');
        $pair = $this->pdo->prepare('UPDATE journal_entry_lines d JOIN journal_entry_lines l ON l.entry_id=d.entry_id AND d.line_no IN (l.line_no, l.line_no+1) SET d.pair_no=? WHERE l.id=?');
        foreach ([1 => $deferred, 2 => $estimate] as $no => $line) $pair->execute([$no, $line]);
        $this->confirm([], []);
        self::assertSame([$estimate => NonprofitDppoCorrectionCheck::UNLINKED], $this->reasons());
        foreach ([$deferred, $estimate] as $line) $pair->execute([null, $line]);
        $this->confirm([], []);
        self::assertSame(array_fill_keys([$deferred, $estimate], NonprofitDppoCorrectionCheck::UNLINKED), $this->reasons());
    }

    /**
     * Složený ruční zápis: strana => účet a částka. Vypíše se jen to, co nejde přiřadit k odkladu.
     *
     * @param list<array{string,string,string}> $lines
     */
    #[DataProvider('compoundEntries')]
    public function testCompoundEntryWithDeferral(array $lines, bool $reported): void
    {
        $this->post('602', '5000.00');
        foreach (['381', '389'] as $account) $this->account($account, 'asset');
        $catalog = $this->property('catalog');
        $dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'], $catalog['activity_kind']['id'] => $this->property('kind'),
            $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
        $entry = (int) $this->property('container')->get(PostingService::class)->postDocument($this->supplier, 'manual', null, array_map(static fn (array $line): array => ['side' => $line[0],
            'account_code' => $line[1], 'amount' => $line[2], 'dimensions' => $dimensions, 'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])], $lines),
            ['entry_date' => '2025-08-01', 'posted_by' => $this->actor, 'description' => 'Synthetic entry']);
        $credit = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id=$entry AND l.side='credit' AND a.account_code='518'")->fetchColumn();
        self::assertGreaterThan(0, $credit);
        $this->confirm([], []);
        self::assertSame($reported ? [$credit => NonprofitDppoCorrectionCheck::UNLINKED] : [], $this->reasons());
    }

    /** @return array<string, array{list<array{string,string,string}>, bool}> */
    public static function compoundEntries(): array
    {
        return [
            'odklad i rozpuštění loňského' => [[['debit', '381', '100.00'], ['debit', '518', '80.00'], ['credit', '518', '100.00'], ['credit', '381', '80.00']], false],
            'odklad i stejné rozpuštění' => [[['debit', '381', '100.00'], ['debit', '518', '100.00'], ['credit', '518', '100.00'], ['credit', '381', '100.00']], false],
            'přebytek dohadu vedle zálohy na příští rok' => [[['debit', '389', '500.00'], ['debit', '381', '900.00'], ['credit', '221', '1300.00'], ['credit', '518', '100.00']], true],
            'odklad při platbě ponížené o přeplatek' => [[['debit', '381', '1000.00'], ['credit', '221', '900.00'], ['credit', '518', '100.00']], true],
            'odklad pokryje jen část snížení' => [[['debit', '381', '100.00'], ['debit', '518', '50.00'], ['credit', '518', '150.00']], true],
            // Rozhodnutí: přeúčtování mezi náklady vedle odkladu opravou není.
            'odklad, rozpuštění a přeúčtování nákladu' => [[['debit', '381', '100.00'], ['debit', '518', '50.00'], ['credit', '518', '100.00'], ['credit', '381', '50.00']], false],
        ];
    }

    /** Storno loňského ručního rozpuštění má původní náklad: při neznámém zacházení se vypíše, i když má účty odkladu. */
    public function testCancelledReleaseIsReported(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $this->account('381', 'asset');
        $release = $this->post('518', '50.00', '2025-06-01');
        $this->contra($release, '381');
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '-50.00');
        $this->contra($cancel, '381');
        $this->reverse($release, $cancel);
        $this->confirm([], []);
        self::assertSame([$cancel => NonprofitDppoCorrectionCheck::UNLINKED], $this->reasons());
    }

    /** Ruční odklad rozdělený společnou alokací: protiúčet 381 je jen v původním zápisu. */
    public function testAllocatedDeferralIsNotCorrection(): void
    {
        $this->post('602', '1000.00');
        $this->account('381', 'asset');
        $deferred = $this->post('518', '-50.00');
        $this->contra($deferred, '381');
        $this->allocate($deferred);
        $this->confirm([], []);
        self::assertSame([], $this->reasons());
    }

    /** Storno loňského odkladu při neznámém loňském zacházení. */
    public function testCancelledDeferralIsNotCorrection(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $this->account('381', 'asset');
        $deferred = $this->post('518', '-50.00', '2025-06-01');
        $this->contra($deferred, '381');
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '50.00');
        $this->contra($cancel, '381');
        $this->reverse($deferred, $cancel);
        $this->confirm([], []);
        self::assertSame([], $this->reasons());
    }

    /** Storno loňského přeúčtování mezi náklady odkladem není: bez účtu 381 se vypíšou oba řádky. */
    public function testCancelledReclassificationIsReported(): void
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $this->account('511', 'expense');
        $moved = $this->post('518', '-50.00', '2025-06-01');
        $this->contra($moved, '511');
        $this->period = $period;
        $this->post('602', '1000.00');
        $cancel = $this->post('518', '50.00');
        $this->contra($cancel, '511');
        $this->reverse($moved, $cancel);
        $this->confirm([], []);
        self::assertArrayHasKey($cancel, $this->reasons());
        self::assertSame([NonprofitDppoCorrectionCheck::UNLINKED, NonprofitDppoCorrectionCheck::UNLINKED], array_values($this->reasons()));
    }

    /** Náhradní postup z upozornění na fond: uznaný původní náklad, opravu není kam přesunout. */
    public function testPooledAdviceWithoutAnotherCostCanBeFollowed(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->confirm([], [[$cost, $credit]], [$cost => 0, $credit => -3000]);
        self::assertSame([1030, [], []], [$this->taxBase(), $this->reasons(), $this->pooled()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** V uzavřeném období hláška pošle nejdřív období otevřít, po otevření a opravě zadání přiznání projde. */
    public function testClosedPeriodCanBeReopenedAndCorrected(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $this->nextPeriod('2099-12-31');
        $this->confirm([], [], [$cost => 0, $credit => 0]);
        $open = (string) $this->pdo->query('SELECT status FROM accounting_periods WHERE id=' . $this->period)->fetchColumn();
        $this->periodStatus('closed');
        self::assertStringContainsString('nejdřív ho v uzávěrce znovu otevřete', $this->issues());
        $this->periodStatus('reviewed');
        self::assertStringContainsString('zrušte kontrolu', $this->issues());
        $this->periodStatus('closed');
        $this->assertFinalizationStopped();
        $this->periodStatus($open);
        self::assertStringNotContainsString('uzavřené', $this->issues());
        $this->confirm([], [], [$cost => 0, $credit => -3000]);
        self::assertSame([1030, []], [$this->taxBase(), $this->reasons()]);
        self::assertSame('final', $this->finalize($this->draft())['return']['status']);
    }

    /** Schválené období ani období po lhůtě uzávěrka znovu neotevře, hláška to proto neradí. */
    public function testPeriodThatCannotBeReopenedIsNotAdvisedToReopen(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $next = $this->nextPeriod('2099-12-31');
        $this->confirm([], [], [$cost => 0, $credit => 0]);
        $this->periodStatus('approved');
        self::assertStringContainsString('už znovu otevřít nejde', $this->issues());
        self::assertStringNotContainsString('nejdřív ho v uzávěrce', $this->issues());
        self::assertStringContainsString('mimo tento výpočet', $this->issues());
        $this->periodStatus('closed');
        self::assertStringContainsString('nejdřív ho v uzávěrce', $this->issues());
        $this->pdo->prepare("UPDATE accounting_periods SET ends_on='2026-07-31' WHERE id=?")->execute([$next]);
        self::assertStringContainsString('už znovu otevřít nejde', $this->issues());
    }

    /** Nálezy se s finálním přiznáním neukládají, a to ani do snímku a seznamu kontrol. */
    public function testFindingsStayOutsideStoredReturn(): void
    {
        $this->post('602', '1000.00');
        $credit = $this->post('518', '-30.00');
        $this->confirm([], []);
        self::assertSame([$credit => NonprofitDppoCorrectionCheck::UNLINKED], $this->reasons());
        $this->finalize($this->draft());
        $stmt = $this->pdo->prepare("SELECT * FROM income_tax_returns WHERE supplier_id=? AND status='final'");
        $stmt->execute([$this->supplier]);
        $stored = json_encode($stmt->fetchAll(\PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
        self::assertStringContainsString('prefinalize_check', $stored);
        self::assertStringNotContainsString('cost_corrections', $stored);
    }

    /**
     * Loňské faktury na 100 Kč s danou uznatelnou částí a letošní nájem 1 000 Kč.
     *
     * @param list<int> $deductible
     * @return list<int> doklady
     */
    private function priorInvoices(array $deductible): array
    {
        $period = $this->period;
        $this->period = $this->previousPeriod();
        $invoices = $allowed = [];
        foreach ($deductible as $cents) $allowed[$this->post('518', '100.00', '2025-06-01', $invoices[] = $this->purchase())] = $cents;
        [$status, $body] = $this->assess([], [], $allowed);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->period = $period;
        $this->post('602', '1000.00');

        return $invoices;
    }

    /** @return array{int, int, int} hrazený náklad, oprava dřívějšího nákladu a dar ztrátové nepodnikatelské činnosti */
    private function giftInAnnualTest(): array
    {
        [$cost, $credit] = $this->ledger(10000);
        $gift = $this->post('602', '100.00');
        $this->taxedGifts = [$gift => 'nonbusiness_activity'];
        $this->nonbusiness = [$this->post('518', '300.00')];

        return [$cost, $credit, $gift];
    }

    private function nonDeductibleCredit(?int $invoice, string $amount): int
    {
        $credit = $this->post('518', $amount, source: $note = $this->purchase($invoice));
        $this->pdo->prepare('UPDATE purchase_invoices SET tax_deductible=0 WHERE id=?')->execute([$note]);

        return $credit;
    }

    /** Rozdělí řádek klíčem 3 : 2 mezi hlavní a hospodářskou činnost. @return list<int> cílové řádky */
    private function allocate(int $line, string $date = '2025-09-01'): array
    {
        $db = $this->property('db');
        $catalog = $this->property('catalog');
        $cell = fn (string $activity, string $weight): array => ['activity' => $catalog['activity']['values'][$activity], 'activity_kind' => $this->property('kind'),
            'tax_regime' => $catalog['tax_regime']['values']['subject'], 'weight' => $weight];
        $key = (new JointAllocationKeyRepository($db))->create($this->supplier, 'SYN' . $line, 'Synthetic key', ['valid_from' => '2025-01-01', 'valid_to' => '2028-01-01',
            'basis' => 'fixed', 'explanation' => 'Synthetic key', 'cells' => [$cell('main', '3'), $cell('economic', '2')]])['id'];
        $preview = (new JointAllocationPreviewService($db))->preview($this->supplier, $key, $date, [$line]);
        $batch = (new JointAllocationService($db, new JointAllocationJournalAdapter($this->property('container')->get(JournalEntryRepository::class))))->apply($this->supplier,
            ['key_version_id' => $key, 'target_date' => $date, 'source_line_ids' => [$line], 'preview_hash' => $preview['preview_hash'],
                'idempotency_key' => 'allocate-' . $line, 'reason' => 'Synthetic allocation']);

        return array_column(array_filter((new JointAllocationReadRepository($db))->ledgerProjection($this->supplier, (int) $batch['id']),
            static fn (array $row): bool => $row['role'] === 'target'), 'line_id');
    }

    /** Protiúčet řádku: v zápisu následuje hned za ním. */
    private function contra(int $line, string $account): void
    {
        $this->pdo->prepare('UPDATE journal_entry_lines d JOIN journal_entry_lines l ON l.entry_id=d.entry_id AND d.line_no=l.line_no+1
            SET d.account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code=?) WHERE l.id=?')->execute([$this->supplier, $account, $line]);
    }

    private function account(string $code, string $type): void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,'Synthetic account',?)")->execute([$this->supplier, $code, $type]);
    }

    /** @return array<string,mixed> podklady výpočtu 504 */
    private function nonprofit(): array
    {
        return $this->property('container')->get(TaxReturnService::class)->nonprofitDraft($this->supplier, 2026, [])['podklady']['nonprofit'];
    }

    private function reverse(int $line, int $reversal): void
    {
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=(SELECT entry_id FROM journal_entry_lines WHERE id=?) WHERE id=(SELECT entry_id FROM journal_entry_lines WHERE id=?)')
            ->execute([$reversal, $line]);
    }

    private function nextPeriod(string $endsOn): int
    {
        $next = $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2027, '2026-07-01', '2027-06-30');
        $this->pdo->prepare('UPDATE accounting_periods SET ends_on=? WHERE id=?')->execute([$endsOn, $next]);

        return $next;
    }

    private function periodStatus(string $status): void
    {
        $this->pdo->prepare('UPDATE accounting_periods SET status=? WHERE id=?')->execute([$status, $this->period]);
    }

    private function issues(): string
    {
        return implode(' ', $this->blocking()['value']['issues']);
    }

    private function draft(): array
    {
        return $this->property('container')->get(TaxReturnService::class)->getReturn($this->supplier, 2026, 'po', $this->actor);
    }

    private function blocking(): array
    {
        return array_column($this->check()['checks'], null, 'key')['cost_corrections'];
    }

    /** @return array<int,string> řádek deníku => důvod kromě omezeného čerpání ({@see pooled()}), blokující má přednost */
    private function reasons(): array
    {
        $checks = array_column($this->check()['checks'], null, 'key');
        $review = array_filter($checks['cost_corrections_review']['value']['items'] ?? [], static fn (array $item): bool => $item['reason'] !== NonprofitDppoCorrectionCheck::POOLED);
        $reasons = array_column([...$review, ...$checks['cost_corrections']['value']['items']], 'reason', 'line_id');
        ksort($reasons);

        return $reasons;
    }

    /** @return list<int> opravy, které omezily čerpání ve fondu */
    private function pooled(): array
    {
        $items = array_column($this->check()['checks'], null, 'key')['cost_corrections_review']['value']['items'] ?? [];
        $lines = array_column(array_filter($items, static fn (array $item): bool => $item['reason'] === NonprofitDppoCorrectionCheck::POOLED), 'line_id');
        sort($lines);

        return $lines;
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
