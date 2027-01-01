<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Portfolio;

use DateTimeImmutable;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Portfolio\PortfolioSetupService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class PortfolioSetupServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \PDO $pdo;
    private PortfolioSetupService $setup;
    private int $company;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->pdo = $container->get(Connection::class)->pdo();
        $this->setup = $container->get(PortfolioSetupService::class);
        $this->pdo->beginTransaction();
        $this->company = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->company(['taxpayer_type' => 'po', 'is_vat_payer' => 1, 'financial_office_code' => '458', 'workplace_code' => '2707',
            'opr_jmeno' => 'Eva', 'opr_prijmeni' => 'Ukázková', 'opr_postaveni' => 'jednatelka']);
    }

    protected function tearDown(): void
    {
        $this->pdo->rollBack();
    }

    public function testCompleteCompanyHasNoIssue(): void
    {
        self::assertSame([], $this->codes());
    }

    public function testMissingOfficeAndSignerAreReportedOnlyForVatPayer(): void
    {
        $this->company(['financial_office_code' => null, 'workplace_code' => null, 'opr_prijmeni' => null]);
        self::assertSame(['tax_office_missing', 'signer_missing'], $this->codes());
        self::assertSame([], $this->setup->issues([], [$this->company], new DateTimeImmutable('2087-03-01')), 'Bez práva na výkazy DPH se daňové údaje neukazují.');

        $this->company(['is_vat_payer' => 0, 'is_identified' => 0]);
        self::assertSame([], $this->codes());
    }

    public function testWorkplaceCodeInTheOfficeFieldIsInvalidAndMigrationSplitsIt(): void
    {
        $this->company(['financial_office_code' => '2707', 'workplace_code' => null]);
        self::assertSame(['tax_office_invalid'], $this->codes());

        $sql = (string) file_get_contents(dirname(__DIR__, 4) . '/db/migrations/2561_supplier_tax_office_from_workplace.sql');
        $this->pdo->exec(substr($sql, (int) strpos($sql, 'UPDATE supplier')));
        $row = $this->pdo->query('SELECT financial_office_code, workplace_code FROM supplier WHERE id = ' . $this->company)->fetch(\PDO::FETCH_NUM);
        self::assertSame(['458', '2707'], array_map(strval(...), $row));
        self::assertSame([], $this->codes());
    }

    public function testRepresentativeReplacesTheSigner(): void
    {
        $this->company(['opr_prijmeni' => null]);
        $this->pdo->prepare("INSERT INTO supplier_tax_representation_history (supplier_id, effective_from, represented, representative_type, representative_code, representative_first_name, representative_last_name)
            VALUES (?, '2087-01-01', 1, 'F', '5a', 'Jan', 'Zástupce')")->execute([$this->company]);
        self::assertSame([], $this->codes());
    }

    public function testPostedWagesWithoutActivePayrollAreReportedWithReachableLink(): void
    {
        $this->company(['payroll_enabled' => 0]);
        $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2087, '2087-01-01', '2087-12-31', 'open')")->execute([$this->company]);
        $period = (int) $this->pdo->lastInsertId();
        $accounts = [];
        foreach (['521.900' => ['expense', 'debit'], '331.900' => ['liability', 'credit']] as $code => [$type, $side]) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side) VALUES (?, ?, ?, ?, ?)')
                ->execute([$this->company, $code, 'Fixture', $type, $side]);
            $accounts[$side] = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_date, document_no, description, source_type, posted_at) VALUES (?, ?, '2087-01-31', '2087-01-31', 'FIX-1', 'Fixture', 'manual', NOW())")
            ->execute([$this->company, $period]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ($accounts as $side => $account) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount) VALUES (?, ?, ?, ?, 1000)')
                ->execute([$entry, $this->company, $account, $side]);
        }

        $issues = fn (string $today): array => $this->setup->issues([], [$this->company], new DateTimeImmutable($today))[$this->company] ?? [];
        self::assertSame([['code' => 'payroll_missing', 'link' => '/admin/settings?tab=accounting#settings-payroll']], $issues('2087-03-01'));
        self::assertSame([], $issues('2087-07-01'), 'Starší mzdy už se nehlásí.');

        $this->company(['payroll_enabled' => 1]);
        self::assertSame('/payroll/settings', $issues('2087-03-01')[0]['link']);
        $this->pdo->prepare("INSERT INTO payroll_module_state (supplier_id, status, start_period) VALUES (?, 'active', '2087-01-01')")->execute([$this->company]);
        self::assertSame([], $issues('2087-03-01'));
    }

    private function codes(): array
    {
        return array_column($this->setup->issues([$this->company], [$this->company], new DateTimeImmutable('2087-03-01'))[$this->company] ?? [], 'code');
    }

    /** @param array<string, scalar|null> $values */
    private function company(array $values): void
    {
        $this->pdo->prepare('UPDATE supplier SET ' . implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($values))) . ' WHERE id = ?')
            ->execute([...array_values($values), $this->company]);
    }
}
