<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\{AccountingPeriodRepository, ClosingRepository};
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\{ClosingException, ClosingService};
use MyInvoice\Service\Accounting\PostingService;
use PHPUnit\Framework\Attributes\{DataProvider, Group};
use PHPUnit\Framework\TestCase;

/**
 * Srážková daň z podílů na zisku při rozdělení výsledku hospodaření (§ 36 ZDP):
 * přesnost sazby, neplatný vstup sazby a podíly vydávané za jiný druh přídělu.
 */
#[Group('integration')]
final class ClosingProfitDistributionWithholdingTest extends TestCase
{
    private const YEAR = 2095;

    private Connection $db;
    private ClosingService $closing;
    private PostingService $posting;
    private ClosingRepository $balances;
    private AccountingPeriodRepository $periods;
    private int $supplier;
    private int $period;
    private int $userId;

    protected function setUp(): void
    {
        $c = Bootstrap::buildContainer();
        $this->db = $c->get(Connection::class);
        $this->closing = $c->get(ClosingService::class);
        $this->posting = $c->get(PostingService::class);
        $this->balances = $c->get(ClosingRepository::class);
        $this->periods = $c->get(AccountingPeriodRepository::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT 'Srazkova dan z podilu','Test 1','Test','10000','withholding-distribution@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry' FROM supplier ORDER BY id LIMIT 1");
        $this->supplier = (int) $pdo->lastInsertId();
        $c->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplier);
        $this->period = $this->periods->create($this->supplier, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
    }

    protected function tearDown(): void
    {
        if ($this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /**
     * Očekávání celočíselně: základ v celých Kč × procento / 100, dolů na celé Kč.
     *
     * @return iterable<string,array{float,float|string,float}>
     */
    public static function rates(): iterable
    {
        yield '35 % ze 180 Kč je přesně 63 Kč' => [180.0, 0.35, 63.0];
        yield '35 % z 1 180 Kč je přesně 413 Kč' => [1180.0, 0.35, 413.0];
        yield '15 % z 1 999,99 Kč: základ 1 999, daň 299,85 dolů' => [1999.99, 0.15, 299.0];
        yield 'sazba jako číselný text' => [1000.0, '0.15', 150.0];
        yield 'osvobozený podíl má výslovnou nulu' => [1000.0, 0, 0.0];
    }

    #[DataProvider('rates')]
    public function testWithholdingIsExactRateRoundedDown(float $profit, float|int|string $rate, float $expected): void
    {
        $this->openingWith431(-$profit);
        $result = $this->distribute([['account_code' => '364', 'amount' => $profit, 'kind' => 'shares']], ['withholding_rate' => $rate]);

        self::assertSame($expected, $result['withholding']);
        self::assertSame(-$expected, $this->balance('342') + 0.0);
        self::assertSame(-round($profit - $expected, 2), $this->balance('364'));
    }

    /** @return iterable<string,array{mixed}> */
    public static function invalidRates(): iterable
    {
        yield 'prázdné pole' => [''];
        yield 'desetinná čárka' => ['0,15'];
        yield 'text' => ['abc'];
        yield 'pole' => [[0.15]];
        yield 'logická hodnota' => [false];
    }

    #[DataProvider('invalidRates')]
    public function testNonNumericRateIsRejectedInsteadOfSkippingTax(mixed $rate): void
    {
        $this->openingWith431(-1000.0);
        try {
            $this->distribute([['account_code' => '364', 'amount' => 1000.0, 'kind' => 'shares']], ['withholding_rate' => $rate]);
            self::fail('Nečíselná sazba nesmí projít jako nulová srážková daň.');
        } catch (ClosingException $e) {
            self::assertSame('validation_failed', $e->errorCode);
            self::assertStringContainsString('Sazba srážkové daně', $e->getMessage());
        }
        self::assertSame(0.0, $this->balance('364'));
    }

    public function testPartnerSharesAccountCannotBeBookedAsRetainedProfit(): void
    {
        $this->openingWith431(-1000.0);
        foreach ([['kind' => 'retained'], []] as $kind) {
            try {
                $this->distribute([['account_code' => '364', 'amount' => 1000.0] + $kind]);
                self::fail('Příděl na závazky ke společníkům bez druhu podíl obchází srážkovou daň.');
            } catch (ClosingException $e) {
                self::assertSame('profit_share_kind_required', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
        }
        self::assertSame(0.0, $this->balance('364'));
    }

    /** Přesun na analytiku 431 výsledek nerozdělí, jen vynuluje zůstatek syntetiky. */
    public function testAllocationToAnalyticOfResultAccountIsRejected(): void
    {
        $this->openingWith431(-1000.0);
        $parent = (int) $this->db->pdo()->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='431'")->fetchColumn();
        $this->db->pdo()->exec("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type,normal_side,is_synthetic,parent_id)
            SELECT supplier_id,'431100','Analytika vysledku',account_type,normal_side,0,{$parent} FROM chart_of_accounts WHERE id={$parent}");
        try {
            $this->distribute([['account_code' => '431100', 'amount' => 1000.0, 'kind' => 'retained']]);
            self::fail('Příděl na analytiku 431 nesmí projít jako rozdělení výsledku.');
        } catch (ClosingException $e) {
            self::assertSame('validation_failed', $e->errorCode);
            self::assertStringContainsString('431', $e->getMessage());
        }
    }

    /** @param list<array<string,mixed>> $allocations @param array<string,mixed> $extra @return array<string,mixed> */
    private function distribute(array $allocations, array $extra = []): array
    {
        return $this->closing->runProfitDistribution($this->supplier, $this->period, [
            'decision_date' => self::YEAR . '-03-15',
            'target_row_version' => (int) $this->periods->findById($this->supplier, $this->period)['row_version'],
            'allocations' => $allocations,
        ] + $extra, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
    }

    private function balance(string $code): float
    {
        return $this->balances->accountBalance($this->supplier, $code, self::YEAR . '-12-31');
    }

    /** Převzatá otevírací rozvaha s výsledkem minulého roku na 431 (záporně = zisk). */
    private function openingWith431(float $balance431): void
    {
        $amount = abs($balance431);
        $this->posting->postDocument($this->supplier, 'opening', null, [
            ['account_code' => '221', 'side' => $balance431 < 0 ? 'debit' : 'credit', 'amount' => $amount],
            ['account_code' => '431', 'side' => $balance431 < 0 ? 'credit' : 'debit', 'amount' => $amount],
        ], ['entry_date' => self::YEAR . '-01-01', 'posted' => true, 'document_no' => 'PS-' . self::YEAR,
            'user_id' => $this->userId, 'posted_by' => $this->userId]);
    }
}
