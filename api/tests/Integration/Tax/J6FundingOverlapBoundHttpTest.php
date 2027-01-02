<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CorrectedCalculation;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6DecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6SourceProvider;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoCorrectionCheck;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Tests\Support\NonprofitDppoCorrectionScenario;
use MyInvoice\Tests\Support\NonprofitDppoAcceptanceFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Uznatelné části čerpání krátících zdrojů nesmějí dohromady přesáhnout uznatelnou část nákladu. Dřív
 * vyšel uznatelný náklad záporný a mohl otočit roční test činnosti.
 */
final class J6FundingOverlapBoundHttpTest extends TestCase
{
    use NonprofitDppoCorrectionScenario;

    /**
     * Náklad 10 000, uznatelných 2 000, dvě dotace po 2 000. Druhá část: součet přesně na mezi, haléř nad ní a pod ní.
     *
     * @return array<string,array{int,int,?int}> části obou čerpání, součet v chybě (null = projde)
     */
    public static function sums(): array
    {
        return ['dvakrát celá uznatelná část' => [200000, 200000, 400000], 'o haléř víc' => [100001, 100000, 200001],
            'přesně na mezi' => [100000, 100000, null], 'pod mezí' => [100000, 50000, null]];
    }

    #[DataProvider('sums')]
    public function testSumOfTwoGrantsIsLimitedByDeductiblePart(int $first, int $second, ?int $sum): void
    {
        [$cost, $funding] = $this->twoGrants($first, $second);
        $outcome = $this->assess($funding, [], [$cost => 200000]);
        if ($sum !== null) {
            $this->assertRefused($outcome, $cost, $sum, 200000);
            return;
        }
        self::assertSame(200, $outcome[0], json_encode($outcome[1], JSON_UNESCAPED_UNICODE));
        self::assertSame([200000 - $first - $second, $first + $second - 200000], [$this->rows()['line:' . $cost]['deductible_cents'], $this->stored()['assessed_result_cents']]);
    }

    /** Zdaněný zdroj náklad nekrátí, do součtu se nepočítá. */
    public function testTaxedSourceDoesNotCount(): void
    {
        [$cost, $funding] = $this->twoGrants(200000, 200000);
        $this->taxedGifts = [$this->otherGrants[0] => 'separate_taxable_income'];
        $this->otherGrants = [];
        [$status, $body] = $this->assess($funding, [], [$cost => 200000]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame([0, 200000], [$this->rows()['line:' . $cost]['deductible_cents'], $this->stored()['assessed_result_cents']]);
    }

    /**
     * Roční test téže činnosti s dalším nákladem 1 500. Platné zadání výsledek testu mění oběma směry. Součet
     * nad mezí se odmítne před testem, ať by činnost vyšla v předmětu daně, nebo mimo něj (dřív prošel a dal základ 1 500).
     *
     * @return array<string,array{string,int,?string,?int}> výnos činnosti, část každého čerpání, režim (null = odmítnuto), výsledek
     */
    public static function annualTests(): array
    {
        return ['ztráta při nejvyšším součtu' => ['1000.00', 100000, 'out_of_scope', 0], 'ztráta bez krácení' => ['1000.00', 0, 'out_of_scope', 0],
            'ztráta s překročením' => ['1000.00', 200000, null, null], 'zisk díky krácení' => ['1600.00', 100000, 'subject', 10000],
            'bez krácení ztráta' => ['1600.00', 0, 'out_of_scope', 0], 'zisk s překročením' => ['1600.00', 200000, null, null]];
    }

    #[DataProvider('annualTests')]
    public function testExceededSumIsRefusedBeforeAnnualTest(string $revenue, int $overlap, ?string $regime, ?int $result): void
    {
        [$cost, $funding] = $this->twoGrants($overlap, $overlap);
        $this->nonbusiness = [$income = $this->post('602', $revenue), $cost, $this->post('518', '1500.00')];
        $outcome = $this->assess($funding, [], [$cost => 200000]);
        if ($regime === null) {
            $this->assertRefused($outcome, $cost, 400000, 200000);
            return;
        }
        self::assertSame(200, $outcome[0], json_encode($outcome[1], JSON_UNESCAPED_UNICODE));
        self::assertSame([$regime, $result], [$this->rows()['line:' . $income]['classification']['regime'], $this->stored()['assessed_result_cents']]);
    }

    /**
     * Oprava loňského, plně uznaného nákladu (−30) nesmí být ve fondu letošního nákladu (100, uznatelných 60), na který se čerpá 70 s částí 50.
     * Ve fondu jen z oprav čerpání neomezuje: z nákladu zbude 10 a oprava základ zvýší o 30.
     */
    public function testCorrectionOfPriorYearCostIsRefusedInFundedPool(): void
    {
        [$cost, $credit] = $this->ledger(10000);
        $funding = [[$this->grant, $cost, 7000, 5000]];
        [$status, $refused] = $this->assess($funding, [[$cost, $credit]], [$cost => 6000, $credit => -3000]);
        self::assertSame([422, 'nonprofit_tax_review_required', 'line:' . $credit], [$status, $refused['error']['code'], $refused['error']['source_id']]);
        self::assertStringContainsString('k nákladu z jiného období', $refused['error']['message']);
        $this->confirm($funding, [[$credit]], [$cost => 6000, $credit => -3000]);
        self::assertSame(1020, $this->taxBase());
    }

    /**
     * Otevřená věc, dnešní chování: patří-li oprava −5 000 k nákladu 10 000 (uznatelných 6 000) v témže fondu, zbývá z něj uznatelných
     * 1 000 a část čerpání 3 000 ho převyšuje, základ je o 2 000 vyšší. Rozhodne až vazba opravy na původní náklad.
     */
    public function testCorrectedCostPoolKeepsItsResult(): void
    {
        $this->grant = $this->post('602', '3000.00');
        [$cost, $credit] = [$this->post('518', '10000.00'), $this->post('518', '-5000.00')];
        [$status, $body] = $this->assess([[$this->grant, $cost, 300000, 300000]], [[$cost, $credit]], [$cost => 600000]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame([300000, 200000], [$this->rows()['line:' . $cost]['deductible_cents'], $this->stored()['assessed_result_cents']]);
    }

    /**
     * Potvrzené posouzení přes mez (vzniklo dřív, než mez platila) se čte a převádí beze změny, ale obnovený koncept se stejným zadáním náhled odmítne.
     */
    public function testConfirmedAssessmentOverTheBoundKeepsItsResult(): void
    {
        [$cost, $funding] = $this->twoGrants(200000, 200000);
        [$id, $inputHash, $stored] = $this->confirmedWithoutBound($funding, [], [$cost => 200000]);
        self::assertSame(200000, $stored['assessed_result_cents'], 'Uznatelný náklad −2 000 Kč.');
        self::assertSame(200000, $this->recalculated([], []), 'Kontrola oprav počítá starší posouzení stejně.');
        $raw = fn (): array => $this->pdo->query('SELECT input_hash,request_hash,SHA2(snapshot_json,256) s,SHA2(assessment_json,256) a,SHA2(result_json,256) r
            FROM nonprofit_tax_assessments WHERE id=' . $id)->fetch(\PDO::FETCH_ASSOC);
        $before = $raw();

        $this->convert($id, $inputHash);
        self::assertSame($before['a'] . $before['r'] . $before['s'], $raw()['a'] . $raw()['r'] . $raw()['s']);
        $paged = $this->pdo->query('SELECT * FROM nonprofit_tax_assessments WHERE id=' . $id)->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(200000, $this->stored()['assessed_result_cents']);
        self::assertSame(array_column($stored['rows'], 'deductible_cents', 'id'), array_column($this->stored()['rows'], 'deductible_cents', 'id'));
        self::assertSame(200000, $this->recalculated([], []));
        self::assertNotEmpty($this->property('container')->get(J6AssessmentReadService::class)->verify($this->supplier, $this->period, $id)->summary, 'Ověření stránkované revize.');

        $this->assertRefused($this->assess($funding, [], [$cost => 200000]), $cost, 400000, 200000);
        $draft = $this->http('GET', '/api/accounting/periods/' . $this->period . '/nonprofit-tax/draft')[1]['draft'];
        $path = '/api/accounting/periods/' . $this->period . '/nonprofit-tax/drafts/' . $draft['id'];
        [$status, $plan] = $this->http('POST', $path . '/restore-preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($plan, JSON_UNESCAPED_UNICODE));
        [$status, $restored] = $this->http('POST', $path . '/restore', ['expected_revision' => $draft['revision_no'], 'plan_hash' => $plan['plan_hash']]);
        self::assertSame(200, $status, json_encode($restored, JSON_UNESCAPED_UNICODE));
        $this->assertRefused($this->http('POST', $path . '/preview', ['expected_revision' => $restored['draft']['revision_no']]), $cost, 400000, 200000);
        self::assertSame($paged, $this->pdo->query('SELECT * FROM nonprofit_tax_assessments WHERE id=' . $id)->fetch(\PDO::FETCH_ASSOC), 'Odmítnutý koncept potvrzené posouzení nemění.');
    }

    /**
     * Celá kontrola přiznání: dobropis 30 k loni uznané faktuře má letos v posouzení uznatelnou část 0. Posouzení uložené dřív,
     * než mez součtu platila, se počítá beze změny, i když je součet nad ní.
     *
     * @return array<string,array{string,int,bool,?string}> další náklad činnosti, část každého čerpání, v předmětu daně, důvod
     */
    public static function storedTurns(): array
    {
        return ['nad mezí, v předmětu daně' => ['3000.00', 200000, true, NonprofitDppoCorrectionCheck::LOWERED], 'nad mezí, mimo předmět' => ['5000.00', 200000, false, null],
            'na mezi' => ['3000.00', 100000, false, null]];
    }

    #[DataProvider('storedTurns')]
    public function testPrefinalizeCheckKeepsReasonOfAssessmentStoredWithoutBound(string $other, int $part, bool $subject, ?string $reason): void
    {
        [$current, $this->period] = [$this->period, $this->previousPeriod()];
        $first = $this->post('518', '100.00', '2025-06-01', $invoice = $this->purchase());
        $this->confirmedWithoutBound([], [], [$first => 10000]);
        $this->period = $current;
        [$cost, $funding] = $this->twoGrants($part, $part);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->nonbusiness = [$this->post('602', '1000.00'), $cost, $next = $this->post('518', $other), $credit];
        $this->confirmedWithoutBound($funding, [[$next, $credit]], [$cost => 200000, $credit => 0]);
        NonprofitDppoAcceptanceFixture::accept($this->property('db'), $this->supplier, $this->actor);

        self::assertSame([0, $subject ? 'subject' : 'out_of_scope'], [$this->stored()['assessed_result_cents'], $this->rows()['line:' . $cost]['classification']['regime']]);
        $checks = array_column($this->check()['checks'], null, 'key');
        self::assertSame($reason === null ? [] : [$credit => $reason], array_column($checks['cost_corrections']['value']['items'], 'reason', 'line_id'));
    }

    /** Další období čerpá zbytek dotace z posouzení přes mez: z 2 500 je vyčerpáno 2 000, zbývá přesně 500. */
    public function testNextPeriodDrawsRemainderFromAssessmentOverTheBound(): void
    {
        [$current, $this->period] = [$this->period, $this->previousPeriod()];
        [$cost, $funding] = $this->twoGrants(200000, 200000, '2500.00', '2025-06-01');
        [$id, $inputHash] = $this->confirmedWithoutBound($funding, [], [$cost => 200000]);
        $this->convert($id, $inputHash);
        [$this->period, $this->priorGrant, $this->otherGrants] = [$current, true, []];
        $next = $this->post('518', '800.00');
        [$status, $body] = $this->assess([[$this->grant, $next, 50001]], []);
        self::assertSame([422, true], [$status, str_starts_with($body['error']['message'], 'Čerpání překračuje čistý zdroj')], json_encode($body, JSON_UNESCAPED_UNICODE));
        [$status, $body] = $this->assess([[$this->grant, $next, 50000]], []);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** Nové potvrzení starou cestou i stránkované potvrzení bez náhledu mez mají. */
    public function testNewConfirmationAlwaysHasTheBound(): void
    {
        [$cost, $funding] = $this->twoGrants(200000, 200000);
        $container = $this->property('container');
        $snapshot = $container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->period, true);
        $legacy = fn (int $overlap): array => $container->get(NonprofitTaxAssessmentService::class)->confirm($this->supplier, $this->period,
            $this->assessment($snapshot, [[...array_slice($funding[0], 0, 3), $overlap], [...array_slice($funding[1], 0, 3), $overlap]], [], [$cost => 200000]),
            $snapshot['input_hash'], 'Synthetic', 'synthetic-legacy-' . $overlap, $this->actor);
        $draft = null;
        $paged = function () use ($container, $funding, $cost, &$draft): mixed {
            $this->assess($funding, [], [$cost => 200000]);
            $draft = $this->http('GET', '/api/accounting/periods/' . $this->period . '/nonprofit-tax/draft')[1]['draft'];
            return $container->get(J6AssessmentConfirmationService::class)->confirm(new J6DraftContext($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
                $this->actor, $draft['source_input_hash']), 'synthetic-paged', 'Synthetic', null);
        };
        foreach (['stará cesta' => static fn (): array => $legacy(200000), 'stránkovaná cesta' => $paged] as $name => $confirm) {
            try {
                $confirm();
                self::fail($name . ': nové potvrzení přes mez nesmí projít.');
            } catch (NonprofitTaxAssessmentException $error) {
                self::assertArrayHasKey('overlap_sum_cents', $error->context, $name . ': ' . $error->getMessage());
            }
        }
        self::assertSame(0, $this->assessmentId());
        self::assertSame(0, $legacy(100000)['result']['assessed_result_cents']);
    }

    /**
     * Výnos 1 000 s nákladem 10 000 (uznatelných 2 000, dvě dotace s částí 2 000) a dalším nákladem, po druhé i dar, který podle ročního testu krátí náklad
     * zdaňované činnosti. Součet nad mezí odmítne náhled i potvrzení; na mezi projde a uložené posouzení vyjde stejně při ověření, po převodu i v kontrole oprav.
     *
     * @return array<string,array{string,bool,int}> další náklad činnosti, dar hradí náklad zdaňované činnosti, základ na mezi
     */
    public static function newAssessments(): array
    {
        return ['jedna činnost' => ['1500.00', false, 0], 'dar krátí zdaňovanou činnost' => ['2500.00', true, 190000]];
    }

    #[DataProvider('newAssessments')]
    public function testNewAssessmentIsRefusedOverTheBoundAndReproducibleOnIt(string $other, bool $gift, int $result): void
    {
        [$cost, $funding] = $this->twoGrants(200000, 200000);
        $income = $this->post('602', '1000.00');
        $this->nonbusiness = [$income, $cost, $this->post('518', $other)];
        if ($gift) {
            $this->taxedGifts = [$income => 'nonbusiness_activity'];
            $this->post('602', '2000.00');
            $funding[] = [$income, $this->post('518', '1000.00'), 100000, 100000];
            $this->post('518', '100.00');
        }
        $this->assertRefused($this->assess($funding, [], [$cost => 200000]), $cost, 400000, 200000);
        $service = $this->property('container')->get(NonprofitTaxAssessmentService::class);
        $snapshot = $this->property('container')->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->period, true);
        try {
            $service->preview($this->supplier, $this->period, $this->assessment($snapshot, $funding, [], [$cost => 200000]));
            self::fail('Náhled starou cestou musí součet nad mezí odmítnout.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame(['overlap_sum_cents' => 400000, 'overlap_max_cents' => 200000], $error->context, $error->getMessage());
        }

        [$funding[0][3], $funding[1][3]] = [100000, 100000];
        $stored = $service->confirm($this->supplier, $this->period, $this->assessment($snapshot, $funding, [], [$cost => 200000]), $snapshot['input_hash'], 'Synthetic', 'na-mezi', $this->actor);
        self::assertSame([$result, $result, $result], [$stored['result']['assessed_result_cents'], $this->stored()['assessed_result_cents'], $this->recalculated([], [])]);
        $this->convert($stored['id'], $snapshot['input_hash']);
        self::assertSame([$result, $result], [$this->stored()['assessed_result_cents'], $this->recalculated([], [])]);
        self::assertNotEmpty($this->property('container')->get(J6AssessmentReadService::class)->verify($this->supplier, $this->period, $stored['id'])->summary);
    }

    /**
     * Dar, o kterém rozhoduje roční test, vyjde zdanitelný a náklad (1 000, uznatelných 500) nekrátí. Před testem se to neví, proto se jeho část 200 vedle
     * dotace 400 odmítne. Snížení části daru na 100 výsledek nemění; snížení části dotace ano, protože dotace krátí vždy.
     */
    public function testLoweringPartOfGiftTaxedByTheTestKeepsTheResult(): void
    {
        $this->grant = $this->post('602', '400.00');
        $gift = $this->post('602', '200.00');
        $cost = $this->post('518', '1000.00');
        $this->taxedGifts = [$gift => 'nonbusiness_activity'];
        $this->nonbusiness = [$gift, $this->post('518', '50.00')];
        $container = $this->property('container');
        $snapshot = $container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->period, true);
        $funding = fn (int $grant, int $part): array => [[$this->grant, $cost, 40000, $grant], [$gift, $cost, 20000, $part]];
        $result = function (int $grant, int $part, bool $new) use ($container, $snapshot, $funding, $cost): array {
            $result = $container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxCalculator::class)->calculate($snapshot, $this->assessment($snapshot, $funding($grant, $part), [], [$cost => 50000]), $new);
            foreach ($result['funding'] as &$link) unset($link['deductible_funded_cents']);

            return $result;
        };
        $this->assertRefused($this->assess($funding(40000, 20000), [], [$cost => 50000]), $cost, 60000, 50000);
        $original = $result(40000, 20000, false);
        self::assertSame($original, $result(40000, 10000, true), 'Kromě zadané části daru se výsledek neliší.');
        self::assertSame($original['assessed_result_cents'] - 10000, $result(30000, 20000, true)['assessed_result_cents'], 'Nižší část dotace nechá uznatelných o 100 víc.');

        [$status, $body] = $this->assess($funding(40000, 10000), [], [$cost => 50000]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame(['subject', 10000, $original['assessed_result_cents']], [$this->rows()['line:' . $gift]['classification']['regime'], $this->rows()['line:' . $cost]['deductible_cents'],
            $this->stored()['assessed_result_cents']]);
    }

    /** Vstup nového posouzení ověřují právě cesty, na kterých nový výsledek vzniká; přepočet uložených ho nevolá. Nové volání výpočtu patří do jednoho ze seznamů. */
    public function testEveryNewAssessmentPathChecksTheInput(): void
    {
        $calls = ['new' => [], 'stored' => []];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (!str_contains($code, 'J6AuthoritativeCalculator') && !str_contains($code, 'NonprofitTaxCalculator')) continue;
            preg_match_all('/(?:->calculator|forConnection\([^)]*\)|->authoritative)->calculate(?:LegacyArray)?\([^;]*;/', $code, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$call, $offset]) {
                preg_match_all('/\bfunction\s+(\w+)\s*\(/', substr($code, 0, $offset), $names);
                $calls[str_contains($call, 'ewAssessment') ? 'new' : 'stored'][] = $file->getBasename('.php') . '::' . end($names[1]);
            }
        }
        array_walk($calls, static function (array &$list): void { sort($list); });
        self::assertSame(['new' => ['J6AssessmentConfirmationService::confirm', 'J6AssessmentPreviewService::prepare', 'NonprofitTaxAssessmentService::calculate', 'NonprofitTaxCalculator::calculate'],
            'stored' => ['J6AssessmentReadService::verify', 'J6CorrectedCalculation::result', 'J6FundingCapacity::assertHistoricalReceipt', 'J6LegacyAssessmentConversionService::convert',
                'J6LegacyAssessmentConversionService::convert', 'NonprofitFundingCloneScrubber::capture', 'NonprofitFundingCloneScrubber::rewrite']], $calls);
    }

    public function testMessageIsTranslated(): void
    {
        foreach ([NonprofitTaxAssessmentException::MSG_OVERLAP_COST, NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT, NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL] as $message) {
            self::assertNotSame($message, \MyInvoice\I18n\ErrorCatalog::lookup($message, 'en'));
        }
    }

    /** @return array{int, list<array{int,int,int,int}>} náklad 10 000 a dvě čerpání po 2 000 */
    private function twoGrants(int $first, int $second, string $grant = '2000.00', string $date = '2025-08-01'): array
    {
        $this->grant = $this->post('602', $grant, $date);
        $this->otherGrants = [$this->post('602', '2000.00', $date)];
        $cost = $this->post('518', '10000.00', $date);

        return [$cost, [[$this->grant, $cost, 200000, $first], [$this->otherGrants[0], $cost, 200000, $second]]];
    }

    /** @param array{0:int,1:array<string,mixed>} $outcome */
    private function assertRefused(array $outcome, int $row, int $sum, int $max): void
    {
        [$status, $body] = $outcome;
        $error = $body['error'] ?? [];
        self::assertSame([422, 'nonprofit_tax_facts_incomplete', NonprofitTaxAssessmentException::MSG_OVERLAP_COST, 'line:' . $row, 'deductible_funded_cents', $sum, $max], [$status, $error['code'] ?? null, $error['message'] ?? null,
            $error['source_id'] ?? null, $error['field'] ?? null, $error['overlap_sum_cents'] ?? null, $error['overlap_max_cents'] ?? null], json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame(['line:' . $row], array_keys($error['lines']));
    }

    private function stored(): array
    {
        return $this->property('container')->get(NonprofitDppoAssessmentSource::class)->historicalView($this->supplier, $this->assessmentId())['result'];
    }

    private function convert(int $assessment, string $inputHash): void
    {
        [$status, $body] = $this->http('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-tax/assessments/' . $assessment . '/convert',
            ['expected_storage_version' => 'legacy_json_v1', 'expected_input_hash' => $inputHash, 'reason' => 'Syntetický převod']);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string,array<string,mixed>> */
    private function rows(): array { return array_column($this->stored()['rows'], null, 'id'); }

    /**
     * Potvrzené starší posouzení téhož zadání jako {@see assess()}, spočtené bez meze.
     *
     * @return array{int, string, array<string,mixed>} id, otisk podkladů, výsledek
     */
    private function confirmedWithoutBound(array $funding, array $pools, array $deductible): array
    {
        $container = $this->property('container');
        $snapshot = $container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->period, true);
        $assessment = $this->assessment($snapshot, $funding, $pools, $deductible);
        $sources = new LegacyArrayJ6SourceProvider($snapshot);
        $ids = array_column($snapshot['sources'], 'id');
        $sink = new LegacyArrayJ6CalculationSink($assessment, $ids, [$this->property('kind') . ':'], $ids);
        $container->get(J6AuthoritativeCalculator::class)->calculate($sources,
            new LegacyArrayJ6DecisionProvider($assessment, $this->supplier, $this->period, $sources->inputHash()), $sink);
        $result = $sink->result();
        $request = NonprofitTaxRules::hash(['action' => 'confirm', 'period_id' => $this->period, 'assessment' => $assessment, 'input_hash' => $snapshot['input_hash'],
            'reason' => 'Synthetic', 'actor' => $this->actor, 'expected_assessment_id' => null]);
        $this->pdo->prepare("INSERT INTO nonprofit_tax_assessments(supplier_id,period_id,revision_no,status,reason,ruleset,storage_version,input_hash,request_hash,idempotency_key,
            snapshot_json,assessment_json,result_json,created_by) VALUES(?,?,1,'confirmed','Synthetic',?,'legacy_json_v1',?,?,?,?,?,?,?)")
            ->execute([$this->supplier, $this->period, NonprofitTaxRules::VERSION, $snapshot['input_hash'], $request, 'bez-meze' . $this->period,
                NonprofitTaxRules::canonicalJson($snapshot), NonprofitTaxRules::canonicalJson($assessment), NonprofitTaxRules::canonicalJson($result), $this->actor]);

        return [(int) $this->pdo->lastInsertId(), $snapshot['input_hash'], $result];
    }

    /** Zadání staré cesty se stejným obsahem jako {@see assess()}. */
    private function assessment(array $snapshot, array $funding, array $pools, array $deductible): array
    {
        $id = static fn (int $line): string => 'line:' . $line;
        $decisions = [];
        foreach ($snapshot['sources'] as $source) {
            $line = (int) substr($source['id'], 5);
            $tested = in_array($line, $this->nonbusiness, true);
            $decisions[$source['id']] = $source['kind'] === 'expense'
                ? ['title' => $tested ? 'nonbusiness_cost' : 'cost', 'evidence' => 'Synthetic cost', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $deductible[$line] ?? $source['amount_cents']]
                : ($line === $this->grant || in_array($line, $this->otherGrants, true) ? ['title' => 'public_operating_grant', 'evidence' => 'Synthetic grant', 'facts' => ['public_budget' => true]]
                    : (isset($this->taxedGifts[$line]) ? ['title' => 'gift', 'evidence' => 'Synthetic gift', 'facts' => ['claim_exemption' => false, 'asset_purpose' => false,
                    'income_treatment' => $this->taxedGifts[$line], 'income_attribution_evidence' => 'Synthetic attribution']] : ($tested ? ['title' => 'nonbusiness', 'evidence' => 'Synthetic income'] : ['title' => 'rent', 'evidence' => 'Synthetic lease'])));
        }
        return ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic statutes'],
            'activities' => [(string) $this->property('kind') => ['evidence' => 'Synthetic activity']], 'decisions' => $decisions, 'funding_sources' => [],
            'funding_costs' => array_map(static fn (array $pool): array => ['anchor' => $id($pool[0]), 'members' => array_map($id, $pool), 'evidence' => 'Synthetic pool'], $pools),
            'funding' => array_map(static fn (array $link): array => ['source_id' => $id($link[0]), 'cost_id' => $id($link[1]), 'amount_cents' => $link[2],
                'deductible_funded_cents' => $link[3], 'evidence' => 'Synthetic grant use'], $funding)];
    }
}
