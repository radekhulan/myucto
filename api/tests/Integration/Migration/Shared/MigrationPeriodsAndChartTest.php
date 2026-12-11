<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration\Shared;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Shared\ChartAccountCreator;
use MyInvoice\Service\Migration\Shared\MigrationPeriods;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class MigrationPeriodsAndChartTest extends SharedMigrationDbTestCase
{
    public function testCreatesPeriodOnceAndRemembersOnlyNew(): void
    {
        $supplier = $this->supplier();
        $periods = new MigrationPeriods(new AccountingPeriodRepository($this->db));
        $p = new ImportProtocol('import');
        $remembered = [];
        $adopted = [];

        $created = $periods->ensure($supplier, 2024, '2024-03-15', '2024-12-31', $p, 'journal',
            static function (int $id) use (&$remembered): void { $remembered[] = $id; },
            static function (int $id) use (&$adopted): void { $adopted[] = $id; }, true);
        self::assertSame(['starts_on' => '2024-03-15', 'ends_on' => '2024-12-31', 'status' => 'open', 'locked' => false], array_diff_key($created, ['id' => 0]));
        self::assertSame([$created['id']], $remembered);
        self::assertSame([], $adopted);

        $again = $periods->ensure($supplier, 2024, '2024-01-01', '2024-12-31', $p, 'journal',
            static function (int $id) use (&$remembered): void { $remembered[] = $id; },
            static function (int $id) use (&$adopted): void { $adopted[] = $id; }, true);
        self::assertSame($created, $again, 'existující období se nemění, hranice zůstávají');
        self::assertSame([$created['id']], $remembered);
        self::assertSame([$created['id']], $adopted);

        $step = self::step($p, 'journal');
        self::assertSame(1, $step['counts']['periods_created'] ?? null);
        self::assertSame(['period_bounds_differ'], array_column($step['messages'], 'code'));

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$created['id']]);
        self::assertTrue($periods->ensure($supplier, 2024, '2024-01-01', '2024-12-31', $p, 'journal', static fn (int $id) => null)['locked']);
        self::assertSame(['2025-01-01', '2025-12-31'], MigrationPeriods::calendarYear(2025));
    }

    public function testFiscalYearSettingShapesMigratedPeriods(): void
    {
        $supplier = $this->supplier();
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 8 WHERE id = ?')->execute([$supplier]);
        $periods = new MigrationPeriods(new AccountingPeriodRepository($this->db));
        $p = new ImportProtocol('import');

        $spring = $periods->ensureForDate($supplier, '2025-03-14', $p, 'journal', static fn (int $id) => null);
        self::assertSame(['2024-08-01', '2025-07-31', 2024], [$spring['starts_on'], $spring['ends_on'], $spring['fiscal_year']]);

        $autumn = $periods->ensureForDate($supplier, '2025-09-02', $p, 'journal', static fn (int $id) => null);
        self::assertSame(['2025-08-01', '2026-07-31', 2025], [$autumn['starts_on'], $autumn['ends_on'], $autumn['fiscal_year']]);

        $same = $periods->ensureForDate($supplier, '2024-08-01', $p, 'journal', static fn (int $id) => null);
        self::assertSame($spring['id'], $same['id'], 'datum uvnitř existujícího období ho najde, nový řádek nevzniká');
        self::assertSame(2, self::step($p, 'journal')['counts']['periods_created'] ?? null);
    }

    public function testCalendarSettingKeepsCalendarPeriods(): void
    {
        $supplier = $this->supplier();
        $periods = new MigrationPeriods(new AccountingPeriodRepository($this->db));

        $period = $periods->ensureForDate($supplier, '2025-03-14', new ImportProtocol('import'), 'journal', static fn (int $id) => null);

        self::assertSame(['2025-01-01', '2025-12-31', 2025], [$period['starts_on'], $period['ends_on'], $period['fiscal_year']]);
    }

    public function testExistingFiscalPeriodsWinOverDefaultSetting(): void
    {
        $supplier = $this->supplier();
        $repo = new AccountingPeriodRepository($this->db);
        $repo->create($supplier, 2024, '2024-08-01', '2025-07-31');

        self::assertSame(8, $repo->fiscalCalendar($supplier)->startMonth(), 'tvar existujících období rozhoduje i bez nastavení');
        $next = $repo->ensureOpenPeriodFor($supplier, '2025-10-01');
        self::assertSame(['2025-08-01', '2026-07-31'], [(string) $next['starts_on'], (string) $next['ends_on']]);
    }

    public function testSyntheticTakesTypeFromSiblingAndAnalyticFromParent(): void
    {
        $supplier = $this->supplier();
        $accounts = new ChartOfAccountsRepository($this->db);
        $accounts->insert($supplier, ['account_code' => '601', 'name' => 'Tržby za výrobky', 'account_type' => 'revenue', 'normal_side' => 'credit', 'is_synthetic' => true, 'parent_id' => null, 'is_active' => true]);
        $creator = new ChartAccountCreator($accounts);
        $p = new ImportProtocol('import');

        $created = $creator->createSynthetic($supplier, '604', 'Tržby za zboží', $p, 'chart', true);
        self::assertNotNull($created);
        self::assertSame('601', $created['sibling']);
        $row = $accounts->findById($supplier, $created['id']);
        self::assertSame(['604', 'revenue', 'credit'], [(string) $row['account_code'], (string) $row['account_type'], (string) $row['normal_side']]);

        $analytic = $creator->createAnalytic($supplier, '604.100', str_repeat('x', 200), $row);
        $child = $accounts->findById($supplier, $analytic);
        self::assertSame([(int) $created['id'], 190], [(int) $child['parent_id'], mb_strlen((string) $child['name'])]);

        self::assertNull($creator->createSynthetic($supplier, '901', 'Podrozvaha', $p, 'chart'), 'bez sourozence typ nejde odvodit');
        $messages = self::step($p, 'chart')['messages'];
        self::assertSame(['synthetic_created', 'unknown_synthetic'], array_column($messages, 'code'));
        self::assertSame(['account' => '604', 'type_from' => '601'], $messages[0]['context']);
    }

    public function testSourceTypeAndNormalSideOverrideSiblingDefaults(): void
    {
        $supplier = $this->supplier();
        $accounts = new ChartOfAccountsRepository($this->db);
        $parentId = $accounts->insert($supplier, ['account_code' => '221', 'name' => 'Banky',
            'account_type' => 'asset', 'normal_side' => 'debit', 'is_synthetic' => true]);
        $creator = new ChartAccountCreator($accounts);
        $protocol = new ImportProtocol('stereo_nx');

        $closing = $creator->createSynthetic($supplier, '701', 'Počáteční účet', $protocol, 'chart',
            false, 'closing', null, true);
        self::assertNotNull($closing);
        $closingRow = $accounts->findById($supplier, $closing['id']);
        self::assertSame('closing', $closingRow['account_type']);
        self::assertNull($closingRow['normal_side']);

        $analyticId = $creator->createAnalytic($supplier, '221kb', 'Banka',
            $accounts->findById($supplier, $parentId), null, true);
        self::assertNull($accounts->findById($supplier, $analyticId)['normal_side']);
    }

    public function testAnalyticInheritsNonDeductibilityFromSynthetic(): void
    {
        $supplier = $this->supplier();
        $accounts = new ChartOfAccountsRepository($this->db);
        $representation = $accounts->insert($supplier, ['account_code' => '513', 'name' => 'Náklady na reprezentaci',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => true, 'tax_deductibility' => 'non_deductible']);
        $services = $accounts->insert($supplier, ['account_code' => '518', 'name' => 'Ostatní služby',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => true]);
        $creator = new ChartAccountCreator($accounts);

        $imported = $creator->createAnalytic($supplier, '513.000', 'Náklady na reprezentaci', $accounts->findById($supplier, $representation));
        self::assertSame('non_deductible', $accounts->findById($supplier, $imported)['tax_deductibility'], 'převod: analytika pod nedaňovou 513 je nedaňová');

        $manual = $accounts->insert($supplier, ['account_code' => '513.100', 'name' => 'Pohoštění',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => false, 'parent_id' => $representation]);
        self::assertSame('non_deductible', $accounts->findById($supplier, $manual)['tax_deductibility'], 'ruční založení dědí stejně');

        $deductible = $creator->createAnalytic($supplier, '518.000', 'Ostatní služby', $accounts->findById($supplier, $services));
        self::assertSame('deductible', $accounts->findById($supplier, $deductible)['tax_deductibility']);

        $explicit = $creator->createAnalytic($supplier, '518.990', 'Nedaňové služby', $accounts->findById($supplier, $services), null, false, 'non_deductible');
        self::assertSame('non_deductible', $accounts->findById($supplier, $explicit)['tax_deductibility'], 'příznak ze zdroje má přednost');
    }

    public function testTemplateAnalyticTakesSourceNameButKeepsAccountantName(): void
    {
        $supplier = $this->supplier();
        $accounts = new ChartOfAccountsRepository($this->db);
        $material = $accounts->insert($supplier, ['account_code' => '501', 'name' => 'Spotřeba materiálu',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => true]);
        $fuel = $accounts->insert($supplier, ['account_code' => '501.100', 'name' => 'PHM — pohonné hmoty',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => false, 'parent_id' => $material]);
        $other = $accounts->insert($supplier, ['account_code' => '501.900', 'name' => 'Materiál kancelář',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => false, 'parent_id' => $material]);
        $creator = new ChartAccountCreator($accounts);

        self::assertTrue($creator->adoptSourceName($supplier, $accounts->findById($supplier, $fuel), 'Drobný hmotný majetek'));
        self::assertSame('Drobný hmotný majetek', $accounts->findById($supplier, $fuel)['name'], 'název ze šablony nahradí název ze zdroje');
        self::assertFalse($creator->adoptSourceName($supplier, $accounts->findById($supplier, $fuel), 'Pohonné hmoty'), 'převzatý název už další převod nemění');

        self::assertFalse($creator->adoptSourceName($supplier, $accounts->findById($supplier, $other), 'Ostatní materiál Money'));
        self::assertSame('Materiál kancelář', $accounts->findById($supplier, $other)['name'], 'název od účetní zůstává');
        self::assertFalse($creator->adoptSourceName($supplier, $accounts->findById($supplier, $material), 'Materiál'), 'syntetika drží směrnou osnovu');
    }

    /** @return array<string,mixed> */
    private static function step(ImportProtocol $p, string $key): array
    {
        foreach ($p->toArray()['steps'] as $step) {
            if ($step['key'] === $key) {
                return $step;
            }
        }
        self::fail("Krok {$key} v protokolu chybí.");
    }
}
