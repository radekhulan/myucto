<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxAdvanceOverrideRepository;
use MyInvoice\Repository\TaxAdvanceScheduleRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Tax\Return\TaxAdvanceScheduleService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * E9 (audit 2026-07) — správa záloh na daň a pojistné. Ověřuje:
 *  - vygenerování předpisů §38a z finalizovaného DPPO se správnou periodicitou/splatností,
 *  - měsíční OSVČ zálohy (soc./zdrav.) se splatnostmi (konec měsíce / 8. den násl. měsíce),
 *  - párování odchozí bankovní platby přes VS (= DIČ) a předvyplnění do přiznání.
 *
 * Izolovaný supplier, transakce s rollbackem v tearDown, soft-skip bez cfg.php.
 */
#[Group('integration')]
final class TaxAdvanceScheduleServiceTest extends TestCase
{
    private Connection $db;
    private TaxAdvanceScheduleService $service;
    private TaxAdvanceScheduleRepository $repo;
    private TaxAdvanceOverrideRepository $overrides;
    private TaxReturnRepository $returns;
    private \MyInvoice\Service\Tax\Return\TaxReturnService $taxReturns;
    private \MyInvoice\Service\Tax\Return\PaidTaxAdvances $paidAdvances;
    private \MyInvoice\Service\Tax\Return\DppoReturnDataProvider $dppo;
    private int $supplierId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->service = $c->get(TaxAdvanceScheduleService::class);
            $this->repo = $c->get(TaxAdvanceScheduleRepository::class);
            $this->overrides = $c->get(TaxAdvanceOverrideRepository::class);
            $this->returns = $c->get(TaxReturnRepository::class);
            $this->dppo = $c->get(\MyInvoice\Service\Tax\Return\DppoReturnDataProvider::class);
            $this->paidAdvances = $c->get(\MyInvoice\Service\Tax\Return\PaidTaxAdvances::class);
            $this->taxReturns = $c->get(\MyInvoice\Service\Tax\Return\TaxReturnService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($czId === 0 || $currencyId === 0 || $vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $constants['year'] = 2100;
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([2100, json_encode($constants, JSON_UNESCAPED_UNICODE)]);

        $stmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, dic, default_currency_id, default_vat_rate_id)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, "advtest@example.com", ?, ?, ?)'
        );
        $stmt->execute(['Zálohy test s.r.o.', $czId, 'CZ12345678', $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testPoTaxAdvancesQuarterlyPeriodicityAndDueDates(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $counts = $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        self::assertSame(4, $counts['tax']);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertCount(4, $rows);
        $due = array_map(fn ($r) => $r['due_date'], $rows);
        self::assertSame(['2101-06-15', '2101-09-15', '2101-12-15', '2102-03-15'], $due);
        foreach ($rows as $r) {
            self::assertSame('tax', $r['advance_kind']);
            self::assertSame(50000.0, $r['amount']);
            self::assertSame('12345678', $r['variable_symbol']); // kmenová část DIČ
        }
    }

    /**
     * Zálohové období končí lhůtou pro přiznání za období před změnou roku (1. 10., § 38a odst. 1 a § 38ma ZDP). Vstup do
     * likvidace zdaňovací období nedělí, splatnosti se nemění, jen patří pod část roku, ve které leží.
     *
     * @param list<array{0:int,1:string,2:string}> $periods
     * @param array<int,list<string>> $expected
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[[2101, '2101-01-01', '2101-06-30'], [21012, '2101-07-01', '2102-06-30']], [2101 => ['2101-06-15', '2101-09-15'], 21012 => []]])]
    #[\PHPUnit\Framework\Attributes\TestWith([[[2101, '2101-01-01', '2101-04-14'], [21012, '2101-04-15', '2101-12-31']], [2101 => [], 21012 => ['2101-06-15', '2101-09-15', '2101-12-15', '2102-03-15']]])]
    #[\PHPUnit\Framework\Attributes\TestWith([[[2101, '2101-01-01', '2101-08-31'], [21012, '2101-09-01', '2101-12-31']], [2101 => ['2101-06-15'], 21012 => ['2101-09-15', '2101-12-15', '2102-03-15']]])]
    public function testPoAdvancesFollowChangedAccountingYear(array $periods, array $expected): void
    {
        $repository = new \MyInvoice\Repository\AccountingPeriodRepository($this->db);
        $repository->create($this->supplierId, 2100, '2100-01-01', '2100-12-31');
        foreach ($periods as $period) {
            $repository->create($this->supplierId, ...$period);
        }
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        self::assertSame(array_sum(array_map('count', $expected)), $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result)['tax']);
        foreach ($expected as $year => $due) {
            self::assertSame($due, array_column($this->repo->listForYear($this->supplierId, $year, 'po'), 'due_date'), (string) $year);
        }
        // Z přiznání za část před vstupem do likvidace se zálohy neodvozují, z období před změnou roku ano.
        $isSplit = $periods[1][2] === '2101-12-31';
        self::assertSame($isSplit ? [] : [21012], $this->service->advanceYears($this->supplierId, 'po', 2101));
        self::assertSame($isSplit ? 2100 : 2101, $this->service->sourceYear($this->supplierId, 'po', 21012));
    }

    public function testPoSemiannualRegime(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertCount(2, $rows);
        self::assertSame(['2101-06-15', '2101-12-15'], array_map(fn ($r) => $r['due_date'], $rows));
    }

    /**
     * 15. 6. 2025 je neděle: lhůta zálohy § 38a končí podle § 33 odst. 4 daňového řádu
     * v pondělí 16. 6. Stejně pro predikci z přiznání i pro rozhodnutí finančního úřadu.
     */
    public function testPoAdvanceDueOnWeekendMovesToNextWorkingDay(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 14300.0, 'total' => 28600.0]];
        $this->service->generateFromReturn($this->supplierId, 2024, 'po', null, $result);
        self::assertSame(['2025-06-16', '2025-12-15'], array_map(fn ($r) => $r['due_date'], $this->repo->listForYear($this->supplierId, 2025, 'po')));

        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2025, '2025-01-01', 20000.0, 'quarterly', null, 'fu_decision');
        $this->service->generateFromReturn($this->supplierId, 2024, 'po', null, []);
        self::assertSame(['2025-03-17', '2025-06-16', '2025-09-15', '2025-12-15'],
            array_map(fn ($r) => $r['due_date'], $this->repo->listForYear($this->supplierId, 2025, 'po')));
    }

    public function testPoExtendedFilingDeadlineMovesAdvancePeriod(): void
    {
        $quarterly = ['next_advances' => [
            'regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0,
            'filing_deadline' => '2101-07-01',
        ]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $quarterly);
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertSame(
            ['2101-09-15', '2101-12-15', '2102-03-15', '2102-06-15'],
            array_map(fn ($r) => $r['due_date'], $rows)
        );

        $semiannual = ['next_advances' => [
            'regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0,
            'filing_deadline' => '2101-07-01',
        ]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $semiannual);
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertSame(['2101-12-15', '2102-06-15'], array_map(fn ($r) => $r['due_date'], $rows));
    }

    public function testFoMonthlyInsuranceAdvancesDueDates(): void
    {
        $counts = $this->service->generateFromReturn($this->supplierId, 2100, 'fo', null, []);
        self::assertSame(12, $counts['social']);
        self::assertSame(12, $counts['health']);

        $rows = $this->service->listForYear($this->supplierId, 2101, 'fo');
        $social = array_values(array_filter($rows, fn ($r) => $r['advance_kind'] === 'social'));
        $health = array_values(array_filter($rows, fn ($r) => $r['advance_kind'] === 'health'));
        self::assertCount(12, $social);
        self::assertCount(12, $health);

        // Sociální: poslední den měsíce, za který se platí.
        self::assertSame('2101-01-31', $social[0]['due_date']);
        self::assertSame('2101-02-28', $social[1]['due_date']);
        // Zdravotní: do 8. dne následujícího měsíce; prosinec → 8. 1. dalšího roku.
        self::assertSame('2101-02-08', $health[0]['due_date']);
        self::assertSame('2102-01-08', $health[11]['due_date']);
        // Minimální zálohy jsou kladné i bez příjmů (počítá se z minim).
        self::assertGreaterThan(0.0, $social[0]['amount']);
        self::assertGreaterThan(0.0, $health[0]['amount']);
    }

    public function testFoNewInsuranceAdvanceStartsInFilingMonth(): void
    {
        $previousSocial = [];
        $previousHealth = [];
        for ($month = 1; $month <= 12; $month++) {
            $previousSocial[] = ['seq_no' => $month, 'amount' => 999999.0, 'due_date' => sprintf('2100-%02d-28', $month), 'variable_symbol' => null];
            $previousHealth[] = ['seq_no' => $month, 'amount' => 888888.0, 'due_date' => sprintf('2100-%02d-08', $month), 'variable_symbol' => null];
        }
        $this->repo->replacePlanned($this->supplierId, 'fo', 'social', 2100, $previousSocial, null);
        $this->repo->replacePlanned($this->supplierId, 'fo', 'health', 2100, $previousHealth, null);

        $this->service->generateFromReturn($this->supplierId, 2100, 'fo', null, []);
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'fo');
        $social = array_values(array_filter($rows, static fn (array $row): bool => $row['advance_kind'] === 'social'));
        $health = array_values(array_filter($rows, static fn (array $row): bool => $row['advance_kind'] === 'health'));
        $effectiveMonth = (int) (new \DateTimeImmutable('today'))->format('n');

        if ($effectiveMonth > 1) {
            self::assertSame(999999.0, $social[0]['amount']);
            self::assertSame(888888.0, $health[0]['amount']);
        }
        self::assertLessThan(999999.0, $social[$effectiveMonth - 1]['amount']);
        self::assertLessThan(888888.0, $health[$effectiveMonth - 1]['amount']);
    }

    public function testMatchOutgoingPaymentByVariableSymbolAndPrefill(): void
    {
        // Předpisy §38a za 2101.
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);

        // Účet supplera + výpis + odchozí platba s VS = DIČ, poblíž splatnosti 15. 6.
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertGreaterThanOrEqual(1, $res['matched']);
        self::assertSame(50000.0, $res['totals']['tax']);

        // Právě jeden předpis je zaplacený.
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        $paid = array_filter($rows, fn ($r) => $r['status'] === 'paid');
        self::assertCount(1, $paid);

        // Předvyplnění do rozpracovaného přiznání 2101.
        $this->returns->create($this->supplierId, 2101, 'po', [], null);
        $applied = $this->returns->applyAutoMatchedAdvancesIfEmpty($this->supplierId, 2101, 'po', $res['totals']);
        self::assertSame(['tax'], $applied['applied']);
        self::assertSame([], $applied['skipped']);
        self::assertFalse($applied['conflict']);
        $row = $this->returns->find($this->supplierId, 2101, 'po');
        self::assertSame(50000.0, (float) ($row['inputs']['tax_paid_advances'] ?? 0));
    }

    public function testWrongVariableSymbolIsNotMatched(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        // VS neodpovídá DIČ → nesmí se spárovat.
        $this->seedTransaction($stmtId, '2101-06-14', -24000.0, '99999999');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(0.0, $res['totals']['tax']);
    }

    /**
     * F1 regrese (adversariální review 2026-07): dvě odchozí platby se STEJNÝM VS, ale
     * RŮZNOU částkou, obě v okně kolem splatnosti — časově bližší má ŠPATNOU částku.
     * Matcher musí přednostně spárovat transakci se SHODNOU částkou, i když je časově dál.
     */
    public function testAmountMatchTakesPriorityOverDateProximity(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');

        // Splatnost 2101-06-15. Časově bližší (1 den) transakce má JINOU částku (chybná
        // shoda by ji vybrala podle pouhé blízkosti data). Vzdálenější (3 dny) transakce má
        // PŘESNOU částku předpisu — ta musí vyhrát.
        $this->seedTransaction($stmtId, '2101-06-14', -12345.0, '12345678'); // blíž datu, špatná částka
        $this->seedTransaction($stmtId, '2101-06-12', -50000.0, '12345678'); // dál od data, správná částka

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(1, $res['matched']);
        self::assertSame(50000.0, $res['totals']['tax']);
        self::assertFalse($res['details'][0]['amount_mismatch']);
        self::assertSame('2101-06-12', $res['details'][0]['paid_on']);

        // Špatná-částka transakce zůstala NEspárovaná (jen jeden předpis byl due v okně).
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        $paid = array_values(array_filter($rows, fn ($r) => $r['status'] === 'paid'));
        self::assertCount(1, $paid);
        self::assertSame(50000.0, $paid[0]['paid_amount']);
    }

    /**
     * F1 + audit 2026-07 — u DANĚ §38a (VS = DIČ nese i doplatky a DPH) platba s částkou
     * MIMO toleranční pásmo predikce se NESMÍ spárovat naslepo: předpis zůstává 'planned',
     * úhrada se vrací jen jako NÁVRH (`suggested`/`needs_review`) k ručnímu potvrzení a do
     * zaplacených záloh (`totals.tax`) se NIC tiše nezapíše.
     */
    public function testTaxAmountFarOffIsNotAutoMatchedButSuggested(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 40000.0, 'total' => 80000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        // Jediná transakce v okně, ale s částkou hluboko mimo pásmo (20 000 vs predikce 40 000 = −50 %).
        $this->seedTransaction($stmtId, '2101-06-14', -20000.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(1, $res['suggested']);
        self::assertSame(0.0, $res['totals']['tax']);
        self::assertTrue($res['details'][0]['suggested']);
        self::assertTrue($res['details'][0]['needs_review']);
        self::assertTrue($res['details'][0]['amount_mismatch']);
        self::assertSame('uncertain', $res['details'][0]['match_confidence']);

        // Předpis zůstal nezaplacený (žádné tiché započtení).
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertCount(0, array_filter($rows, fn ($r) => $r['status'] === 'paid'));
    }

    /**
     * Audit 2026-07 (jádro nálezu): DOPLATEK daně minulého roku (velká částka, STEJNÝ
     * VS = DIČ, stejné okno kolem splatnosti) se NESMÍ spárovat jako záloha §38a.
     */
    public function testTaxArrearsLargeAmountIsNotMatchedAsAdvance(): void
    {
        // Predikce čtvrtletní zálohy 150 000; doplatek 600 000 (≈ 4×) nese stejný VS.
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 150000.0, 'total' => 600000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -600000.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(0.0, $res['totals']['tax']);
        // Doplatek se objeví jen jako návrh k ověření, ne jako zaplacená záloha.
        self::assertSame(1, $res['suggested']);
        self::assertTrue($res['details'][0]['suggested']);
    }

    /**
     * Audit 2026-07: reálná záloha (predikce +20 %) se spáruje, ale cizí platba na FÚ
     * se stejným VS a jinou částkou (41 250 vs 150 000) NE — vybere se ta amount-konzistentní.
     */
    public function testRealAdvanceChosenOverForeignPaymentWithSameVs(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 150000.0, 'total' => 300000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        // Cizí platba blíž datu (41 250) i reálná záloha dál od data (180 000 = predikce +20 %).
        $this->seedTransaction($stmtId, '2101-06-15', -41250.0, '12345678');
        $this->seedTransaction($stmtId, '2101-06-12', -180000.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(1, $res['matched']);
        self::assertSame(180000.0, $res['totals']['tax']);
        self::assertFalse($res['details'][0]['amount_mismatch']);
        self::assertSame('2101-06-12', $res['details'][0]['paid_on']);
    }

    /**
     * F3 (audit 2026-07): předpis roku Y NESMÍ konzumovat zálohu splatnou v roce Y+1
     * (nese stejný VS = DIČ). Čtvrtletní předpis 2101 má 4. splatnost 2102-03-15;
     * platba z března 2102 se do přiznání 2101 NEsmí připsat.
     */
    public function testTaxPaymentFromNextCalendarYearIsNotCreditedToPeriodYear(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        // 4. předpis je splatný 2102-03-15 (viz testPoTaxAdvancesQuarterlyPeriodicityAndDueDates).
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertSame('2102-03-15', end($rows)['due_date']);

        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        // Přesná částka, v datovém okně 4. předpisu, ALE kalendářní rok 2102 ≠ periodYear 2101.
        $this->seedTransaction($stmtId, '2102-03-14', -50000.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(0.0, $res['totals']['tax']);
    }

    /**
     * Fix #2 (audit 2026-07): součet zaplacených záloh bere do `exact` JEN jisté shody; nejisté
     * (uncertain) vrací zvlášť, aby se tiše nezapočítaly do předvyplněného přiznání.
     */
    public function testPaidTotalsCountsOnlyExactConfidence(): void
    {
        $rows = [
            ['seq_no' => 1, 'amount' => 50000.0, 'due_date' => '2101-06-15', 'variable_symbol' => '12345678'],
            ['seq_no' => 2, 'amount' => 50000.0, 'due_date' => '2101-09-15', 'variable_symbol' => '12345678'],
        ];
        $this->repo->replacePlanned($this->supplierId, 'po', 'tax', 2101, $rows, null);
        $planned = $this->repo->plannedForMatching($this->supplierId, 'po', 'tax', 2101);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $tx1 = $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678');
        $tx2 = $this->seedTransaction($stmtId, '2101-09-14', -30000.0, '12345678');

        $this->repo->markPaid($this->supplierId, (int) $planned[0]['id'], 50000.0, '2101-06-14', $tx1, 'exact');
        $this->repo->markPaid($this->supplierId, (int) $planned[1]['id'], 30000.0, '2101-09-14', $tx2, 'uncertain');

        $totals = $this->service->paidTotals($this->supplierId, 'po', 2101);
        self::assertSame(50000.0, $totals['exact']['tax']);
        self::assertSame(30000.0, $totals['uncertain']['tax']);
    }

    /** Zaplacený předpis (třeba převzatý) má pořadí 1 a jinou splatnost než první nový předpis. */
    public function testNewPrescriptionSurvivesSequenceTakenByPaidOne(): void
    {
        $this->repo->replacePlanned($this->supplierId, 'po', 'tax', 2101, [
            ['seq_no' => 1, 'amount' => 30000.0, 'due_date' => '2101-03-15', 'variable_symbol' => '12345678'],
        ], null);
        $paid = $this->repo->plannedForMatching($this->supplierId, 'po', 'tax', 2101);
        $this->repo->markPaidManual($this->supplierId, (int) $paid[0]['id'], 30000.0, '2101-03-14');

        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 40000.0, 'total' => 80000.0]];
        for ($run = 1; $run <= 2; $run++) {
            $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
            self::assertSame(
                [['2101-03-15', 30000.0, 'paid'], ['2101-06-15', 40000.0, 'planned'], ['2101-12-15', 40000.0, 'planned']],
                array_map(static fn (array $r): array => [$r['due_date'], $r['amount'], $r['status']],
                    $this->repo->listForYear($this->supplierId, 2101, 'po')),
            );
        }
    }

    /**
     * F3 regrese (adversariální review 2026-07): účetní zadá ruční hodnotu zaplacených
     * záloh (znala úhradu, kterou modul netrackuje), párování pak najde NIŽŠÍ částku —
     * ruční hodnota se NESMÍ tiše přepsat. Návrh z banky se vrátí ve `skipped`, aby ho
     * mohla FE nabídnout k ověření, ale `inputs.tax_paid_advances` zůstane 45000.
     */
    public function testManualValueIsNotSilentlyOverwrittenByLowerBankMatch(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 40000.0, 'total' => 80000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -40000.0, '12345678');

        $created = $this->returns->create($this->supplierId, 2101, 'po', ['tax_paid_advances' => 45000.0], null);

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(40000.0, $res['totals']['tax']);

        $applied = $this->returns->applyAutoMatchedAdvancesIfEmpty($this->supplierId, 2101, 'po', $res['totals']);
        self::assertSame([], $applied['applied']);
        self::assertSame(['tax'], $applied['skipped']);
        self::assertFalse($applied['conflict']);

        $row = $this->returns->find($this->supplierId, 2101, 'po');
        // Ruční hodnota zůstala nedotčená — NEpřepsáno na 40000.
        self::assertSame(45000.0, (float) $row['inputs']['tax_paid_advances']);
        self::assertSame((int) $created['row_version'], (int) $row['row_version']);
    }

    /**
     * Předvyplnění z dřívějšího párování (první záloha) další spárovaná záloha zvýší: v přiznání
     * jinak zůstala částka z poloviny roku a doplatek daně vyšel o zbylé zálohy vyšší.
     */
    public function testEarlierAutoPrefillGrowsWithNextMatchedAdvance(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678');
        $taxReturns = $this->taxReturns;

        $this->returns->create($this->supplierId, 2101, 'po', [], null);
        $first = $taxReturns->matchAdvancePayments($this->supplierId, 2101, 'po');
        self::assertSame(['tax'], $first['applied']);
        $row = $this->returns->find($this->supplierId, 2101, 'po');
        self::assertSame(50000.0, (float) $row['inputs']['tax_paid_advances']);

        $this->seedTransaction($stmtId, '2101-09-14', -50000.0, '12345678');
        $second = $taxReturns->matchAdvancePayments($this->supplierId, 2101, 'po');
        self::assertSame(['tax'], $second['applied']);
        self::assertSame(100000.0, (float) $this->returns->find($this->supplierId, 2101, 'po')['inputs']['tax_paid_advances']);
    }

    /**
     * Přiznání uložené před značkou předvyplnění: částka rovná součtu prvních jistých záloh je
     * dřívější předvyplnění a zvýší se. Jiná (ruční) částka zůstane a vrátí se jako návrh.
     */
    public function testLegacyPrefillEqualToEarlierAdvancesIsRaised(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678');
        $this->seedTransaction($stmtId, '2101-09-14', -50000.0, '12345678');
        $this->seedTransaction($stmtId, '2101-12-14', -50000.0, '12345678');
        $taxReturns = $this->taxReturns;

        $this->returns->create($this->supplierId, 2101, 'po', ['tax_paid_advances' => 100000.0], null);
        $res = $taxReturns->matchAdvancePayments($this->supplierId, 2101, 'po');
        self::assertSame(['tax'], $res['applied']);
        self::assertSame(150000.0, (float) $this->returns->find($this->supplierId, 2101, 'po')['inputs']['tax_paid_advances']);

    }

    public function testManualValueNotEqualToEarlierAdvancesStays(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678');
        $this->seedTransaction($stmtId, '2101-09-14', -50000.0, '12345678');
        $taxReturns = $this->taxReturns;

        $this->returns->create($this->supplierId, 2101, 'po', ['tax_paid_advances' => 70000.0], null);
        $res = $taxReturns->matchAdvancePayments($this->supplierId, 2101, 'po');
        self::assertSame([], $res['applied']);
        self::assertSame(['tax'], $res['skipped_existing']);
        self::assertSame(70000.0, (float) $this->returns->find($this->supplierId, 2101, 'po')['inputs']['tax_paid_advances']);
    }

    /**
     * Čtení bez zápisu (odhad daně ve výkazech, daňová evidence, predikce peněz) bere zálohy
     * stejně jako přiznání: dřívější předvyplnění nahradí evidence, ruční údaj zůstane a vrátí se
     * jako nesoulad.
     */
    public function testReadOnlyInputsResolvePaidAdvancesLikeTheReturn(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678');
        $this->seedTransaction($stmtId, '2101-09-14', -50000.0, '12345678');
        $this->service->matchPayments($this->supplierId, 2101, 'po');

        $created = $this->returns->create($this->supplierId, 2101, 'po', ['tax_paid_advances' => 50000.0], null);
        $read = $this->taxReturns->readOnlyInputs($this->supplierId, 2101, 'po');
        self::assertSame(100000.0, (float) $read['inputs']['tax_paid_advances']);
        self::assertSame('schedules', $read['advances_source']);
        self::assertSame([], $read['advances_mismatch']);

        $this->returns->updateInputs($this->supplierId, 2101, 'po', ['tax_paid_advances' => 70000.0], (int) $created['row_version']);
        $manual = $this->taxReturns->readOnlyInputs($this->supplierId, 2101, 'po');
        self::assertSame(70000.0, (float) $manual['inputs']['tax_paid_advances']);
        self::assertSame(['tax' => ['return' => 70000.0, 'evidence' => 100000.0]], $manual['advances_mismatch']);
        self::assertCount(1, \MyInvoice\Service\Tax\Return\TaxReturnService::paidAdvancesMismatchWarnings($manual['advances_mismatch']));
    }

    // ── #43 — rozhodnutí FÚ o změně výše záloh (§174 DŘ) + realita ──────────────

    /**
     * #43 jádro: FÚ na žádost SNÍŽIL zálohy na 85 000. Predikce §38a je čtvrtletní
     * ~150 000 → reálná platba 85 000 leží MIMO pásmo ±30 % kolem predikce a #39 ji
     * (správně) odmítne jako nejistou. Po zadání override rozhodnutím FÚ (85 000) se
     * předpisy přepočítají na tuto výši a TÁŽ platba 85 000 se napáruje jako 'exact'.
     */
    public function testFuOverrideMakesReducedAdvanceMatchAsExact(): void
    {
        // Predikce: čtvrtletní zálohy 150 000 z poslední známé daně.
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 150000.0, 'total' => 600000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);

        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        // Reálná (FÚ snížená) záloha 85 000, poblíž splatnosti 15. 6.
        $this->seedTransaction($stmtId, '2101-06-14', -85000.0, '12345678');

        // BEZ override: 85 000 vs predikce 150 000 = −43 % → nespáruje, jen návrh.
        $before = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $before['matched']);
        self::assertSame(0.0, $before['totals']['tax']);
        self::assertSame(1, $before['suggested']);

        // Zadej override rozhodnutím FÚ a přepočti předpisy na 85 000.
        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', 85000.0, 'quarterly', 'č.j. FÚ', 'fu_decision');
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);

        // Předpisy teď nesou override výši.
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertNotEmpty($rows);
        self::assertSame(85000.0, $rows[0]['amount']);

        // Táž platba 85 000 se teď napáruje jako jistá (exact).
        $after = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(1, $after['matched']);
        self::assertSame(85000.0, $after['totals']['tax']);
        self::assertFalse($after['details'][0]['amount_mismatch']);
        self::assertSame('exact', $after['details'][0]['match_confidence']);
    }

    /**
     * #43 ochrana #39 zachována: i s override 85 000 se doplatek daně min. roku (0,6 M)
     * ani cizí platba (41 250) se stejným VS = DIČ NEnapárují jako záloha — tolerance se
     * počítá proti override částce, ne proti násobkům.
     */
    public function testFuOverrideStillRejectsArrearsAndForeignPayment(): void
    {
        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', 85000.0, 'quarterly', null, 'fu_decision');
        // I s prázdnou predikcí override sám nasadí předpisy (viz #42).
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, []);
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertSame(85000.0, $rows[0]['amount']);

        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        // Doplatek daně 600 000 i cizí platba 41 250 — obě se stejným VS, obě mimo pásmo.
        $this->seedTransaction($stmtId, '2101-06-14', -600000.0, '12345678');
        $this->seedTransaction($stmtId, '2101-06-16', -41250.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(0.0, $res['totals']['tax']);
    }

    /**
     * #42: náhled/párování záloh roku 2101 BEZ finalizace přiznání 2100 — override
     * rozhodnutím FÚ sám nasadí předpisy nezávisle na finalizaci a reálné platby se napárují.
     */
    public function testOverrideSeedsAdvancesWithoutFinalizedReturn(): void
    {
        // Žádné přiznání 2100 (draft ani final). Jen rozhodnutí FÚ: pololetní 85 000.
        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', 85000.0, 'semiannual', null, 'fu_decision');
        $counts = $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, []);
        self::assertSame(2, $counts['tax']);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertCount(2, $rows);
        self::assertSame(['2101-06-15', '2101-12-15'], array_map(fn ($r) => $r['due_date'], $rows));
        self::assertSame([85000.0, 85000.0], array_map(fn ($r) => $r['amount'], $rows));

        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -85000.0, '12345678');
        $this->seedTransaction($stmtId, '2101-12-15', -85000.0, '12345678');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(2, $res['matched']);
        self::assertSame(170000.0, $res['totals']['tax']);
    }

    /** #43 — override je tenant-izolovaný: nepřeteče na jiného supplera. */
    public function testOverrideTenantIsolation(): void
    {
        $other = $this->seedSecondSupplier();
        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', 85000.0, 'quarterly', null, 'fu_decision');

        self::assertNotNull($this->service->activeTaxOverride($this->supplierId, 'po', 2101));
        self::assertNull($this->service->activeTaxOverride($other, 'po', 2101));

        // Generování pro druhého supplera override prvního neuvidí → žádné předpisy.
        $this->service->generateFromReturn($other, 2100, 'po', null, []);
        self::assertCount(0, $this->repo->listForYear($other, 2101, 'po'));
    }

    /** #43 bod 3 — hromadné „vše zaplaceno" ručně potvrdí předpisy a započte je (exact). */
    public function testConfirmAllManuallyMarksPaidAndCountsInTotals(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 40000.0, 'total' => 80000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);

        $confirmed = $this->service->confirmAllPaidManual($this->supplierId, 'po', 2101, 'tax');
        self::assertSame(2, $confirmed);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        foreach ($rows as $r) {
            self::assertSame('paid', $r['status']);
            self::assertSame('manual', $r['paid_source']);
            self::assertSame(40000.0, $r['paid_amount']);
        }
        $totals = $this->service->paidTotals($this->supplierId, 'po', 2101);
        self::assertSame(80000.0, $totals['exact']['tax']);
    }

    /** #43 bod 3 — ruční úprava výše NEzaplaceného předpisu + ruční potvrzení + zrušení. */
    public function testManualAmountEditConfirmAndUnconfirm(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        $id = (int) $rows[0]['id'];

        // Úprava výše u nezaplaceného předpisu.
        self::assertTrue($this->service->updatePlannedAmount($this->supplierId, $id, 30000.0));
        self::assertSame(30000.0, $this->repo->findById($this->supplierId, $id)['amount']);

        // Ruční potvrzení bez zadané částky → použije předepsanou (30 000) a splatnost.
        self::assertTrue($this->service->confirmPaidManual($this->supplierId, $id, null, null));
        $paid = $this->repo->findById($this->supplierId, $id);
        self::assertSame('paid', $paid['status']);
        self::assertSame('manual', $paid['paid_source']);
        self::assertSame(30000.0, $paid['paid_amount']);
        self::assertSame($rows[0]['due_date'], $paid['paid_on']);

        // Úprava výše na zaplaceném předpisu už neprojde.
        self::assertFalse($this->service->updatePlannedAmount($this->supplierId, $id, 99999.0));

        // Zrušení potvrzení → zpět na planned.
        self::assertTrue($this->service->unconfirmManual($this->supplierId, $id));
        self::assertSame('planned', $this->repo->findById($this->supplierId, $id)['status']);
    }

    // ── Párování dle účtu FÚ (předčíslí berního účtu) — 2026-07 ─────────────────

    /**
     * Párování dle účtu FÚ: odchozí platba na účet s předčíslím 7704 (DPPO) a VS = DIČ
     * poblíž splatnosti se spáruje jako záloha §38a (jistá shoda).
     */
    public function testTaxAdvanceMatchesByFuAccountPrefix7704(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678', '7704-77627311');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(1, $res['matched']);
        self::assertSame(50000.0, $res['totals']['tax']);
        self::assertSame('exact', $res['details'][0]['match_confidence']);
    }

    /**
     * Uzavření známé mezery: platba DPH nese STEJNÝ VS = DIČ i PŘESNĚ částku zálohy a padne
     * do okna kolem splatnosti, ale předčíslí protiúčtu je 705 (DPH), ne 7704 (DPPO) → NESMÍ
     * se spárovat jako záloha na daň z příjmů ani se nabídnout jako návrh.
     */
    public function testDphPaymentWithSameVsIsExcludedByFuAccountPrefix(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -50000.0, '12345678', '705-77627311');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(0.0, $res['totals']['tax']);
        self::assertSame(0, $res['suggested']);
    }

    /**
     * Doplatek DPPO (předčíslí 7704, VS = DIČ, ale ~4× výše zálohy poblíž splatnosti) projde
     * filtrem předčíslí, ale spadne MIMO toleranční pásmo částky → vrátí se jen jako NÁVRH
     * (`suggested`), NEspáruje se tiše jako záloha.
     */
    public function testTaxArrearsOnFu7704IsSuggestedNotMatched(): void
    {
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-06-14', -200000.0, '12345678', '7704-77627311');

        $res = $this->service->matchPayments($this->supplierId, 2101, 'po');
        self::assertSame(0, $res['matched']);
        self::assertSame(0.0, $res['totals']['tax']);
        self::assertSame(1, $res['suggested']);
        self::assertTrue($res['details'][0]['suggested']);
    }

    /**
     * CHYBA #1 (start zálohového období): nový poplatník, přiznání předchozího roku podáno
     * poradcem (lhůta 1. 7.) → první zálohové období začíná až po ní. Override s
     * `effective_from` = 1. 9. dá jen zálohy 15. 9. a 15. 12. — ŽÁDNÁ fantomová 15. 6. a
     * žádné přetečení do dalšího roku.
     */
    public function testOverrideDrivenScheduleStartsAtEffectiveFromNoPhantom(): void
    {
        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2101, '2101-09-01', 180000.0, 'quarterly', 'č.j. FÚ', 'fu_decision');
        $counts = $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, []);
        self::assertSame(2, $counts['tax']);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertSame(['2101-09-15', '2101-12-15'], array_map(fn ($r) => $r['due_date'], $rows));
        self::assertSame([180000.0, 180000.0], array_map(fn ($r) => $r['amount'], $rows));
    }

    /**
     * Zrcadlo opačné chyby (rok s celoročním obdobím, effective 1. 1.): čtvrtletní override
     * musí zahrnout i PRVNÍ zálohu 15. 3. (dřív ji default lhůta 1. 4. vynechala a předpis
     * přetekl do dalšího kalendářního roku).
     */
    public function testOverrideDrivenScheduleIncludesFirstQuarterFromJanuary(): void
    {
        $this->overrides->upsert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', 85000.0, 'quarterly', null, 'fu_decision');
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, []);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        self::assertSame(
            ['2101-03-15', '2101-06-15', '2101-09-15', '2101-12-15'],
            array_map(fn ($r) => $r['due_date'], $rows)
        );
        self::assertSame([85000.0, 85000.0, 85000.0, 85000.0], array_map(fn ($r) => $r['amount'], $rows));
    }

    // ── #46 — rozhodnutí FÚ s rozsahem OD-DO (effective_to) ─────────────────────

    /**
     * #46 jádro: rozhodnutí platí jen pro období [OD, DO]. Splatnost UVNITŘ rozsahu nese
     * částku rozhodnutí, splatnost MIMO rozsah spadá zpět na predikci §38a z přiznání.
     * Override [1. 1. – 30. 6.] 100 000 čtvrtletně + predikce 50 000 čtvrtletně:
     *   15. 3. a 15. 6. (uvnitř) → 100 000; 15. 9. a 15. 12. (mimo) → 50 000 z predikce.
     */
    public function testOverrideWithEffectiveToUsesPredictionOutsideRange(): void
    {
        $this->overrides->insert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', '2101-06-30', 100000.0, 'quarterly', 'č.j. FÚ', 'fu_decision');
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, $result);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        $byDue = [];
        foreach ($rows as $r) {
            $byDue[$r['due_date']] = $r['amount'];
        }
        // Uvnitř rozsahu → částka rozhodnutí.
        self::assertSame(100000.0, $byDue['2101-03-15'] ?? null);
        self::assertSame(100000.0, $byDue['2101-06-15'] ?? null);
        // Mimo rozsah → predikce §38a.
        self::assertSame(50000.0, $byDue['2101-09-15'] ?? null);
        self::assertSame(50000.0, $byDue['2101-12-15'] ?? null);
    }

    /**
     * #46 překryv (obrana v generování): dvě otevřená rozhodnutí, novější (pozdější
     * effective_from) VYHRÁVÁ na sdílené splatnosti — generování nikdy nezdvojí předpis.
     * A [od 1. 1.] 100 000, B [od 1. 7.] 200 000: 15. 3./15. 6. = 100 000 (jen A),
     * 15. 9./15. 12. = 200 000 (B přebíjí A).
     */
    public function testOverlapNewerEffectiveFromWinsAtGeneration(): void
    {
        $this->overrides->insert($this->supplierId, 'po', 'tax', 2101, '2101-01-01', null, 100000.0, 'quarterly', null, 'fu_decision');
        $this->overrides->insert($this->supplierId, 'po', 'tax', 2101, '2101-07-01', null, 200000.0, 'quarterly', null, 'fu_decision');
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, []);

        $rows = $this->repo->listForYear($this->supplierId, 2101, 'po');
        $byDue = [];
        foreach ($rows as $r) {
            $byDue[$r['due_date']] = $r['amount'];
        }
        self::assertSame(100000.0, $byDue['2101-03-15'] ?? null);
        self::assertSame(100000.0, $byDue['2101-06-15'] ?? null);
        self::assertSame(200000.0, $byDue['2101-09-15'] ?? null);
        self::assertSame(200000.0, $byDue['2101-12-15'] ?? null);
    }

    /** #46: validace při zápisu zabrání překryvu rozsahů rozhodnutí (nejednoznačná výše). */
    public function testCreateTaxOverrideRejectsOverlappingRange(): void
    {
        $this->service->createTaxOverride($this->supplierId, 'po', '2101-01-01', '2101-06-30', 100000.0, 'quarterly', null, 'fu_decision');

        $this->expectException(\MyInvoice\Service\Tax\Return\TaxReturnException::class);
        $this->expectExceptionMessageMatches('/překrývá|overlap/u');
        // Rozsah [1. 6. – 31. 12.] se protíná s [1. 1. – 30. 6.] → musí selhat.
        $this->service->createTaxOverride($this->supplierId, 'po', '2101-06-01', '2101-12-31', 200000.0, 'quarterly', null, 'fu_decision');
    }

    /** #46: sousední (nepřekrývající se) rozsahy projdou; effective_to se uloží a přečte. */
    public function testAdjacentRangesAllowedAndEffectiveToRoundTrips(): void
    {
        $a = $this->service->createTaxOverride($this->supplierId, 'po', '2101-01-01', '2101-06-30', 100000.0, 'quarterly', null, 'fu_decision');
        $b = $this->service->createTaxOverride($this->supplierId, 'po', '2101-07-01', null, 200000.0, 'quarterly', null, 'fu_decision');

        self::assertSame('2101-06-30', $a['effective_to']);
        self::assertNull($b['effective_to']);
        self::assertCount(2, $this->service->listTaxOverrides($this->supplierId, 'po'));
    }

    /**
     * Hospodářský rok 4/2100 až 3/2101 (§ 38a odst. 3 a 4 ZDP): zálohy jsou splatné 15. den
     * 3., 6., 9. a 12. měsíce zdaňovacího období, tedy v 6., 9., 12. a 3. měsíci kalendáře.
     * Bez zadané lhůty končí zálohové období tři měsíce po konci období (1. 7. 2101).
     */
    public function testFiscalYearAdvancesFollowTaxPeriod(): void
    {
        $this->fiscalYear(2100);

        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null,
            ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]]);
        self::assertSame(['2101-09-15', '2102-03-15'], $this->dueDates(2101));

        $quarterly = ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0];
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, ['next_advances' => $quarterly]);
        self::assertSame(['2101-09-15', '2101-12-15', '2102-03-15', '2102-06-15'], $this->dueDates(2101));

        // S poradcem do 1. 10. 2101 začíná zálohové období až prosincovou zálohou.
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null,
            ['next_advances' => $quarterly + ['filing_deadline' => '2101-10-03']]);
        self::assertSame(['2101-12-15', '2102-03-15', '2102-06-15', '2102-09-15'], $this->dueDates(2101));
    }

    /** Založené období příštího roku má přednost; druhá pololetní záloha je v jeho 12. měsíci. */
    public function testFiscalYearOverrideStaysWithinTaxPeriod(): void
    {
        $this->fiscalYear(2100);
        $this->fiscalYear(2101);
        // Rozhodnutí účinné až v druhé polovině období (leden 2102) období 2101 pořád protíná.
        $this->overrides->insert($this->supplierId, 'po', 'tax', 2102, '2102-01-01', null, 20000.0, 'quarterly', null, 'fu_decision');
        self::assertNotNull($this->service->activeTaxOverride($this->supplierId, 'po', 2101));
        self::assertNull($this->service->activeTaxOverride($this->supplierId, 'po', 2100));

        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null, []);
        self::assertSame(['2102-03-15'], $this->dueDates(2101));
    }

    /** Rozhodnutí účinné od ledna 2102 patří do období 4/2101 až 3/2102, přepočet ho nesmí minout. */
    public function testOverrideEntryRebuildsFiscalYearContainingItsStart(): void
    {
        $this->fiscalYear(2100);
        $this->fiscalYear(2101);
        $saved = $this->taxReturns->createAdvanceOverrideEntry($this->supplierId, 'po', [
            'effective_from' => '2102-01-01', 'effective_to' => null, 'amount' => 20000, 'periodicity' => 'quarterly',
        ])['override'];
        self::assertSame(['2102-03-15'], $this->dueDates(2101));

        $this->taxReturns->deleteAdvanceOverrideEntry($this->supplierId, 'po', (int) $saved['id']);
        self::assertSame([], $this->dueDates(2101));
    }

    /** Rok 2101 nemá konstanty: předpisy daně z rozhodnutí FÚ vzniknou, pojistné zůstane původní a ruční přepočet to ohlásí. */
    public function testOverrideOfAPersonWorksForYearWithoutConstants(): void
    {
        $this->db->pdo()->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date) VALUES (?, 'fo', 'social', 2102, 1, 1234, '2102-02-28')")
            ->execute([$this->supplierId]);
        $amounts = fn (string $kind): array => array_values(array_map(fn (array $r): float => (float) $r['amount'],
            array_filter($this->repo->listForYear($this->supplierId, 2102, 'fo'), fn (array $r): bool => $r['advance_kind'] === $kind)));

        $saved = $this->taxReturns->createAdvanceOverrideEntry($this->supplierId, 'fo', [
            'effective_from' => '2102-01-01', 'effective_to' => '2102-12-31', 'amount' => 20000, 'periodicity' => 'semiannual',
        ])['override'];
        self::assertSame([[20000.0, 20000.0], [1234.0]], [$amounts('tax'), $amounts('social')]);

        $this->overrides->updateById($this->supplierId, (int) $saved['id'], 2102, '2102-01-01', '2102-12-31', 30000.0, 'semiannual', null, 'fu_decision');
        try {
            $this->taxReturns->generateAdvanceSchedulesForPeriod($this->supplierId, 2102, 'fo');
            self::fail('Chybějící konstanty se musí ohlásit.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
            self::assertSame('missing_tax_constants', $e->errorCode);
        }
        self::assertSame([[30000.0, 30000.0], [1234.0]], [$amounts('tax'), $amounts('social')]);
    }

    /** Přehled pojistného může selhat i jinak než chybějícími konstantami; předpisy daně na něm nezávisí. */
    public function testTaxAdvancesAreStoredWhenInsuranceSummaryFails(): void
    {
        $broken = (new \ReflectionClass(\MyInvoice\Service\Tax\Return\InsuranceSummaryService::class))->newInstanceWithoutConstructor();
        $service = new TaxAdvanceScheduleService($this->repo, $broken, $this->db, new \MyInvoice\Repository\TaxConstantsRepository($this->db), $this->overrides, $this->paidAdvances);
        $failure = null;
        try {
            $service->generateFromReturn($this->supplierId, 2100, 'fo', null, ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]]);
        } catch (\Error $failure) {
        }
        self::assertStringContainsString('must not be accessed before initialization', (string) $failure?->getMessage());
        self::assertSame(['2101-06-15', '2101-12-15'], $this->dueDates(2101, 'fo'));
    }

    /** FO má zdaňovací období vždy kalendářní rok, i kdyby účetní období bylo jiné. */
    public function testNaturalPersonAdvancesStayOnCalendarYear(): void
    {
        $this->fiscalYear(2100);
        $this->service->generateFromReturn($this->supplierId, 2100, 'fo', null,
            ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]]);
        self::assertSame(['2101-06-15', '2101-12-15'], $this->dueDates(2101, 'fo'));
    }

    /** Platba 15. 3. v hospodářském roce 4/2101 až 3/2102 je záloha téhož období. */
    public function testFiscalYearMarchPaymentIsMatchedWithinPeriod(): void
    {
        $this->fiscalYear(2100);
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null,
            ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]]);
        $this->seedBankAccount('1000000005', '0100');
        $stmtId = $this->seedStatement('1000000005', '0100');
        $this->seedTransaction($stmtId, '2101-09-14', -24000.0, '12345678');
        $this->seedTransaction($stmtId, '2102-03-14', -24000.0, '12345678');

        self::assertSame(48000.0, $this->service->matchPayments($this->supplierId, 2101, 'po')['totals']['tax']);
    }

    /**
     * § 38a odst. 1 ZDP: na daň období se započtou zálohy splatné v jeho průběhu. Březnová
     * záloha 2102 z předpisů roku 2101 patří na daň roku 2102, ne 2101.
     */
    public function testMarchAdvanceIsCreditedToYearOfItsDueDate(): void
    {
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null,
            ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]]);
        self::assertSame(4, $this->service->confirmAllPaidManual($this->supplierId, 'po', 2101, 'tax'));

        $totals = $this->service->paidTotals($this->supplierId, 'po', 2101);
        self::assertSame(150000.0, $totals['exact']['tax']);
        self::assertSame(['2102-03-15'], array_column($totals['other_period'], 'due_date'));
        self::assertSame(50000.0, $this->service->paidTotals($this->supplierId, 'po', 2102)['exact']['tax']);
        self::assertStringContainsString('50 000,00 Kč z předpisů roku 2101', $this->advanceWarnings(2101));
    }

    /** Bankovní platba březnové zálohy se spáruje při práci s rokem, ve kterém je splatná. */
    public function testMarchPaymentIsMatchedInYearOfItsDueDate(): void
    {
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null,
            ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]]);
        $this->seedBankAccount('1000000005', '0100');
        $this->seedTransaction($this->seedStatement('1000000005', '0100'), '2102-03-14', -50000.0, '12345678');

        self::assertSame(0.0, $this->service->matchPayments($this->supplierId, 2101, 'po')['totals']['tax']);
        self::assertSame(50000.0, $this->service->matchPayments($this->supplierId, 2102, 'po')['totals']['tax']);
    }

    /**
     * Opožděná záloha se započte, jen když byla zaplacená do lhůty pro podání (§ 38a odst. 1).
     * Bez zadané lhůty 2. 5. 2102 (1. 5. je svátek), po zadání prodloužené lhůty do 1. 7. ano.
     */
    public function testLateAdvanceIsLeftOutWithWarning(): void
    {
        $this->returns->create($this->supplierId, 2101, 'po', [], null);
        $rows = array_map(static fn (int $seq, string $due): array => [
            'seq_no' => $seq, 'amount' => 40000.0, 'due_date' => $due, 'variable_symbol' => '12345678',
        ], [1, 2, 3], ['2101-06-15', '2101-09-15', '2101-12-15']);
        $this->repo->replacePlanned($this->supplierId, 'po', 'tax', 2101, $rows, null);
        [$onTime, $delayed, $late] = $this->repo->listForYear($this->supplierId, 2101, 'po');
        $this->service->confirmPaidManual($this->supplierId, $onTime['id'], null, '2101-06-14');
        $this->service->confirmPaidManual($this->supplierId, $delayed['id'], null, '2102-04-20');
        $this->service->confirmPaidManual($this->supplierId, $late['id'], null, '2102-06-10');

        $totals = $this->service->paidTotals($this->supplierId, 'po', 2101);
        self::assertSame(80000.0, $totals['exact']['tax']);
        self::assertSame([['due_date' => '2101-12-15', 'paid_on' => '2102-06-10', 'amount' => 40000.0]], $totals['late']);
        self::assertStringContainsString('40 000,00 Kč uhrazených po lhůtě', $this->advanceWarnings(2101));
        self::assertStringContainsString('uhrazených po lhůtě pro podání přiznání 2. 5. 2102',
            implode("\n", $this->dppo->gather($this->supplierId, 2101)['warnings']), 'Upozornění je i v podkladech přiznání.');
        self::assertSame(80000.0, $this->taxReturns->resolvePaidAdvances($this->supplierId, 2101, 'po', [])['inputs']['tax_paid_advances']);
        // Ruční údaj má přednost.
        self::assertSame(120000.0, $this->taxReturns->resolvePaidAdvances($this->supplierId, 2101, 'po', ['tax_paid_advances' => 120000.0])['inputs']['tax_paid_advances']);

        $draft = $this->returns->find($this->supplierId, 2101, 'po');
        $this->returns->updateInputs($this->supplierId, 2101, 'po', ['filing_deadline' => '2102-07-03'], (int) $draft['row_version']);
        self::assertSame(120000.0, $this->service->paidTotals($this->supplierId, 'po', 2101)['exact']['tax']);
        self::assertSame('', $this->advanceWarnings(2101));
    }

    /** Lhůta pro podání se u hospodářského roku počítá od konce období, s poradcem šest měsíců. */
    public function testStatutoryFilingDeadlineFollowsTaxPeriod(): void
    {
        self::assertSame('2027-05-03', $this->paidAdvances->filingDeadline($this->supplierId, 'po', 2026));

        $this->fiscalYear(2026);
        self::assertSame('2027-08-02', $this->paidAdvances->filingDeadline($this->supplierId, 'po', 2026));
        self::assertSame('2027-05-03', $this->paidAdvances->filingDeadline($this->supplierId, 'fo', 2026));
        (new \MyInvoice\Service\Tax\Return\TaxRepresentationService($this->db))
            ->upsert($this->supplierId, '2027-01-01', true, 'F', 'Jan', 'Poradce', evNumber: '1234', code: '4b', birthDate: '1980-01-01');
        self::assertSame('2027-10-01', $this->paidAdvances->filingDeadline($this->supplierId, 'po', 2026));
    }

    /**
     * Hospodářský rok 7/2024 - 6/2025 s poradcem: lhůta šest měsíců končí 1. 1. 2026, pro svátek
     * 2. 1. 2026 (§ 136 odst. 2 a § 33 odst. 4 DŘ). Zálohové období začíná až po ní (§ 38a odst. 1 ZDP),
     * 15. 12. 2025 tedy podle nového přiznání splatná není. 15. 3. 2026 je neděle.
     */
    public function testAdvisorDeadlineShiftsAdvancesOfFiscalYearWithoutEnteredDeadline(): void
    {
        $periods = new \MyInvoice\Repository\AccountingPeriodRepository($this->db);
        $periods->create($this->supplierId, 2024, '2024-07-01', '2025-06-30');
        $periods->create($this->supplierId, 2025, '2025-07-01', '2026-06-30');
        $result = ['next_advances' => ['regime' => 'quarterly', 'count' => 4, 'amount' => 50000.0, 'total' => 200000.0]];

        $this->service->generateFromReturn($this->supplierId, 2024, 'po', null, $result);
        self::assertSame(['2025-12-15', '2026-03-16', '2026-06-15', '2026-09-15'], $this->dueDates(2025));

        $this->advisor('2025-01-01');
        $this->service->generateFromReturn($this->supplierId, 2024, 'po', null, $result);
        self::assertSame(['2026-03-16', '2026-06-15', '2026-09-15', '2026-12-15'], $this->dueDates(2025));

        // Zadaná lhůta má přednost před zákonnou.
        $result['next_advances']['filing_deadline'] = '2025-10-01';
        $this->service->generateFromReturn($this->supplierId, 2024, 'po', null, $result);
        self::assertSame(['2025-12-15', '2026-03-16', '2026-06-15', '2026-09-15'], $this->dueDates(2025));
    }

    /** Povinný audit prodlužuje lhůtu stejně jako poradce: po 1. 7. 2101 je první záloha 15. 9. */
    public function testStatutoryAuditShiftsAdvances(): void
    {
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, statutory_audit) VALUES (?, 1)
            ON DUPLICATE KEY UPDATE statutory_audit = 1')->execute([$this->supplierId]);
        $this->service->generateFromReturn($this->supplierId, 2100, 'po', null,
            ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0]]);
        self::assertSame(['2101-12-15', '2102-06-15'], $this->dueDates(2101));
    }

    /** Výpočet DPFO nese vždy 1. 4.; s poradcem platí 1. 7. 2101 a pololetní záloha 15. 6. 2101 splatná není. */
    public function testAdvisorDeadlineShiftsAdvancesOfNaturalPerson(): void
    {
        $result = ['next_advances' => ['regime' => 'semiannual', 'count' => 2, 'amount' => 24000.0, 'total' => 48000.0, 'filing_deadline' => '2101-04-01']];
        $this->service->generateFromReturn($this->supplierId, 2100, 'fo', null, $result);
        self::assertSame(['2101-06-15', '2101-12-15'], $this->dueDates(2101, 'fo'));

        $this->advisor('2100-01-01');
        $this->service->generateFromReturn($this->supplierId, 2100, 'fo', null, $result);
        self::assertSame(['2101-12-15', '2102-06-15'], $this->dueDates(2101, 'fo'));
    }

    private function advisor(string $from): void
    {
        (new \MyInvoice\Service\Tax\Return\TaxRepresentationService($this->db))
            ->upsert($this->supplierId, $from, true, 'F', 'Jan', 'Poradce', evNumber: '1234', code: '4b', birthDate: '1980-01-01');
    }

    /** Předvyplnění, které už evidence nedokládá, z rozpracovaného přiznání zmizí; ruční údaj ne. */
    public function testStalePrefillIsClearedWhenNoAdvanceCounts(): void
    {
        $this->returns->create($this->supplierId, 2101, 'po', ['tax_paid_advances' => 40000.0, 'tax_paid_advances_auto' => 40000.0], null);
        $this->returns->applyAutoMatchedAdvancesIfEmpty($this->supplierId, 2101, 'po', ['tax' => 0.0]);
        $inputs = $this->returns->find($this->supplierId, 2101, 'po')['inputs'];
        self::assertSame(0.0, (float) $inputs['tax_paid_advances']);
        self::assertArrayNotHasKey('tax_paid_advances_auto', $inputs);

        $this->returns->create($this->supplierId, 2102, 'po', ['tax_paid_advances' => 40000.0], null);
        $this->returns->applyAutoMatchedAdvancesIfEmpty($this->supplierId, 2102, 'po', ['tax' => 0.0]);
        self::assertSame(40000.0, (float) $this->returns->find($this->supplierId, 2102, 'po')['inputs']['tax_paid_advances']);
    }

    private function fiscalYear(int $label): void
    {
        (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))
            ->create($this->supplierId, $label, $label . '-04-01', ($label + 1) . '-03-31');
    }

    /** @return list<string> */
    private function dueDates(int $periodYear, string $type = 'po'): array
    {
        return array_column(array_filter($this->repo->listForYear($this->supplierId, $periodYear, $type),
            static fn (array $r): bool => $r['advance_kind'] === 'tax'), 'due_date');
    }

    private function advanceWarnings(int $year): string
    {
        return implode("\n", $this->paidAdvances->warnings($this->supplierId, 'po', $year));
    }

    private function seedSecondSupplier(): int
    {
        $pdo = $this->db->pdo();
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $stmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, dic, default_currency_id, default_vat_rate_id)
             VALUES (?, "Druhá 2", "Brno", "60200", ?, "adv2@example.com", ?, ?, ?)'
        );
        $stmt->execute(['Druhá s.r.o.', $czId, 'CZ87654321', $currencyId, $vatRateId]);
        return (int) $pdo->lastInsertId();
    }

    private function seedBankAccount(string $account, string $bank): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
              VALUES (?, "CZK", "CZK test", "Kc", "Koruna", "Koruna", ?, ?)'
        );
        $stmt->execute([$this->supplierId, $account, $bank]);
    }

    private function seedStatement(string $account, string $bank): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO bank_statements (file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count)
             VALUES (?, ?, ?, ?, "CZK", "2101-12-31", 1)'
        );
        $stmt->execute(['test.gpc', hash('sha256', uniqid('advtest', true)), $account, $bank]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function seedTransaction(int $statementId, string $postedAt, float $amount, string $vs, ?string $counterpartyAccount = null): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol, counterparty_account)
             VALUES (?, ?, ?, "CZK", ?, ?)'
        );
        $stmt->execute([$statementId, $postedAt, $amount, $vs, $counterpartyAccount]);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
