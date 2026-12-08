<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitFundDecreases;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Řádky fondu v legacy podkladu J6 (zjištění `fund_*_requires_paged`) a storna úbytků fondu se čtou jen ve firmě
 * posouzení: storno (`reversed_by`, storno dvojice) se dohledá po indexu firmy, ne materializací storen všech firem.
 */
final class J6FundLinesCompanyScopeTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private PDO $pdo;
    private int $actor;
    /** @var array<int,int> firma => období 2025 */
    private array $periods = [];
    /** @var array<int,array<int,int>> firma => dimenze */
    private array $dimensions = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        self::assertSame((string) getenv('MYINVOICE_DB_NAME'), (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testFundFindingsWithAndWithoutReversalsReadOnlyTheCompany(): void
    {
        $supplier = $this->nonprofit();
        $other = $this->nonprofit();
        $receipt = $this->post($supplier, [['221', 'debit', '1000.00'], ['911', 'credit', '1000.00']]);
        $reversedReceipt = $this->post($supplier, [['221', 'debit', '500.00'], ['911', 'credit', '500.00']]);
        $receiptReversal = $this->post($supplier, [['221', 'credit', '500.00'], ['911', 'debit', '500.00']]);
        $this->reverse($supplier, $reversedReceipt, $receiptReversal);
        $release = $this->post($supplier, [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $reversedRelease = $this->post($supplier, [['911', 'debit', '200.00'], ['648', 'credit', '200.00']]);
        $releaseReversal = $this->post($supplier, [['648', 'debit', '200.00'], ['911', 'credit', '200.00']]);
        $this->reverse($supplier, $reversedRelease, $releaseReversal);
        $decrease = $this->post($supplier, [['911', 'debit', '150.00'], ['221', 'credit', '150.00']]);
        $reversedDecrease = $this->post($supplier, [['911', 'debit', '50.00'], ['221', 'credit', '50.00']]);
        $decreaseReversal = $this->post($supplier, [['911', 'credit', '50.00'], ['221', 'debit', '50.00']]);
        $this->reverse($supplier, $reversedDecrease, $decreaseReversal);
        // Druhá firma se stejnými stornovanými zápisy fondu: do výsledku ani do čtení nesmí vstoupit.
        for ($i = 0; $i < 25; $i++) {
            $original = $this->post($other, [['911', 'debit', '10.00'], ['221', 'credit', '10.00']]);
            $this->reverse($other, $original, $this->post($other, [['911', 'credit', '10.00'], ['221', 'debit', '10.00']]));
        }

        $line = fn (int $entry, string $account): int => $this->lineOf($supplier, $entry, $account);
        $findings = array_values(array_filter($this->container->get(NonprofitTaxSourceRepository::class)
            ->snapshot($supplier, $this->periods[$supplier])['findings'], static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        usort($findings, static fn (array $a, array $b): int => $a['line_id'] <=> $b['line_id']);
        self::assertSame([
            ['line_id' => $line($receipt, '911'), 'code' => 'fund_receipt_requires_paged'],
            ['line_id' => $line($reversedReceipt, '911'), 'code' => 'fund_receipt_requires_paged'],
            ['line_id' => $line($receiptReversal, '911'), 'code' => 'fund_receipt_requires_paged'],
            ['line_id' => $line($release, '648'), 'code' => 'fund_release_requires_paged'],
            ['line_id' => $line($reversedRelease, '648'), 'code' => 'fund_release_requires_paged'],
            ['line_id' => $line($releaseReversal, '648'), 'code' => 'fund_release_requires_paged'],
            ['line_id' => $line($decrease, '911'), 'code' => 'fund_debit_requires_paged'],
            ['line_id' => $line($decreaseReversal, '911'), 'code' => 'fund_receipt_requires_paged'],
        ], $findings, 'Storno přijetí je přijetím (stornem), stornovaný úbytek ani jeho storno úbytkem nejsou.');

        $decreases = $this->container->get(NonprofitFundDecreases::class);
        $fundLines = [$line($receipt, '911'), $line($reversedRelease, '911'), $line($releaseReversal, '911'), $line($decrease, '911')];
        self::assertSame([$line($reversedRelease, '911') => true, $line($releaseReversal, '911') => true],
            $decreases->voidedFundLines($supplier, $fundLines), 'Stornovaný zápis i jeho storno jsou zrušené, ostatní ne.');
        self::assertSame([$line($reversedDecrease, '911') => true],
            $decreases->reversedLines($supplier, [$line($decrease, '911'), $line($reversedDecrease, '911'), $line($decreaseReversal, '911')]));

        $ownReversed = (int) $this->pdo->query('SELECT COUNT(*) FROM journal_entries WHERE reversed_by IS NOT NULL AND supplier_id=' . $supplier)->fetchColumn();
        $reads = $this->reversalReadsPerLookup($supplier);
        self::assertNotSame([], $reads);
        self::assertLessThanOrEqual($ownReversed, max($reads),
            'Poddotaz na storno čte nejvýš storna firmy posouzení, ne materializaci zápisů všech firem.');
    }

    /**
     * Řádky `journal_entries`, které poddotazy na storno (`o`, `ro`) přečetly v jednom průchodu (ANALYZE `r_rows`).
     *
     * @return list<float>
     */
    private function reversalReadsPerLookup(int $supplier): array
    {
        $sql = (new \ReflectionMethod(NonprofitTaxSourceRepository::class, 'fundLinesSql'))->invoke(null, $supplier);
        $stmt = $this->pdo->prepare('ANALYZE FORMAT=JSON ' . $sql);
        $stmt->execute([$supplier, '2025-01-01', '2025-12-31', '911%', '911%', '911%', '911%']);
        $plan = json_decode((string) $stmt->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        $reads = [];
        $walk = static function (array $node) use (&$walk, &$reads): void {
            foreach ($node as $key => $value) {
                if (!is_array($value)) continue;
                if ($key === 'table' && in_array($value['table_name'] ?? '', ['o', 'ro'], true)) $reads[] = (float) ($value['r_rows'] ?? 0);
                $walk($value);
            }
        };
        $walk($plan);
        return $reads;
    }

    private function nonprofit(): int
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$supplier]);
        $this->periods[$supplier] = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework)
            VALUES(?,'2025-01-01','cz_504')")->execute([$supplier]);
        $axes = $this->container->get(SystemDimensionCatalog::class)->ensureForFramework($supplier, '2025-01-01');
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SPORT','Syntetická činnost')")
            ->execute([$axes['activity_kind']['id'], $supplier]);
        $this->dimensions[$supplier] = [$axes['activity']['id'] => $axes['activity']['values']['main'],
            $axes['activity_kind']['id'] => (int) $this->pdo->lastInsertId(),
            $axes['tax_regime']['id'] => $axes['tax_regime']['values']['subject']];
        foreach (['221' => 'asset', '911' => 'equity', '648' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$supplier, $code, 'Syntetický účet ' . $code, $type]);
        }
        return $supplier;
    }

    /** @param list<array{0:string,1:string,2:string}> $lines @return int zápis */
    private function post(int $supplier, array $lines): int
    {
        $prepared = [];
        foreach ($lines as [$account, $side, $amount]) {
            $line = ['account_code' => $account, 'side' => $side, 'amount' => $amount];
            if ($account[0] === '6') {
                $line += ['dimensions' => $this->dimensions[$supplier],
                    'dimension_origins' => array_fill_keys(array_keys($this->dimensions[$supplier]), ['origin' => 'explicit', 'ref' => null])];
            }
            $prepared[] = $line;
        }
        return $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, $prepared,
            ['entry_date' => '2025-03-01', 'description' => 'Syntetický zápis', 'posted' => true, 'posted_by' => $this->actor]);
    }

    private function reverse(int $supplier, int $original, int $reversal): void
    {
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$reversal, $supplier, $original]);
    }

    private function lineOf(int $supplier, int $entry, string $account): int
    {
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code=?');
        $stmt->execute([$supplier, $entry, $account]);
        return (int) $stmt->fetchColumn();
    }
}
