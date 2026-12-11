<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration\Shared;

use MyInvoice\Action\Accounting\AccountRolesAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Roles\AccountRoleDiagnostics;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Shared\MigrationAccountRoleReconciler;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Role účtů po převodu osnovy: zdroj vede pod číslem analytiky ze šablony jiný obsah
 * (syntetická osnova ve stylu Money S3: 501.100 drobný majetek, 336.100 zdravotní…).
 */
#[Group('integration')]
final class MigrationAccountRoleReconcilerTest extends SharedMigrationDbTestCase
{
    private ChartOfAccountsRepository $accounts;
    private MigrationAccountRoleReconciler $reconciler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new ChartOfAccountsRepository($this->db);
        $this->reconciler = $this->container->get(MigrationAccountRoleReconciler::class);
    }

    public function testConflictingRolesAreRedirectedDisabledOrReported(): void
    {
        $supplier = $this->convertedFirm();
        $protocol = new ImportProtocol('import');

        $result = $this->reconciler->reconcile($supplier, $this->sourceChart(), $protocol, 'chart', 'Money S3');

        $actions = array_column($result, 'action', 'role');
        ksort($actions);
        self::assertSame([
            'fuel' => 'redirected',
            'oss' => 'warned',
            'payroll.health_insurance_credit' => 'warned',
            'payroll.social_insurance_credit' => 'warned',
            'vat_output' => 'redirected',
            'vehicle_repair' => 'disabled',
        ], $actions);
        self::assertSame(['501.600', null], $this->settings($supplier), 'PHM podle zdroje, servis vozidel bez důkazu vypnutý');

        $output = (new PostingRuleRepository($this->db))->listOverrides($supplier, 'invoice.vat.output');
        self::assertSame('343.500', $output['invoice.vat.output'][0]['credit_account_code'] ?? null, 'DPH výstup podle jediné předkontace po sazbě');
        self::assertSame('311', $output['invoice.vat.output'][0]['debit_account_code'] ?? null, 'druhá strana z globální šablony');
        self::assertSame([], (new PostingRuleRepository($this->db))->listOverrides($supplier, 'oss.'), 'účet OSS převod nevymýšlí');

        $messages = array_values(array_filter($this->messages($protocol), static fn (array $m): bool => $m['code'] === MigrationAccountRoleReconciler::CODE));
        self::assertCount(6, $messages);
        $social = array_values(array_filter($messages, static fn (array $m): bool => ($m['context']['role'] ?? '') === 'payroll.social_insurance_credit'))[0];
        self::assertStringContainsString('336.200', $social['text'], 'radí účet, který zdroj pro roli vede');
        self::assertStringContainsString('Mzdy → Nastavení mezd', $social['text']);
    }

    public function testRepeatedRunKeepsDecisionsAndAccountantChoice(): void
    {
        $supplier = $this->convertedFirm();
        $this->reconciler->reconcile($supplier, $this->sourceChart(), new ImportProtocol('import'), 'chart', 'Money S3');
        $this->db->pdo()->prepare('UPDATE accounting_supplier_settings SET vehicle_repair_account_code = ? WHERE supplier_id = ?')
            ->execute(['511.100', $supplier]);
        $this->db->pdo()->prepare('UPDATE accounting_supplier_settings SET fuel_account_code = ? WHERE supplier_id = ?')
            ->execute(['501.900', $supplier]);

        $again = $this->reconciler->reconcile($supplier, $this->sourceChart(), new ImportProtocol('import'), 'chart', 'Money S3');

        $actions = array_column($again, 'action', 'role');
        ksort($actions);
        self::assertSame([
            'oss' => 'warned',
            'payroll.health_insurance_credit' => 'warned',
            'payroll.social_insurance_credit' => 'warned',
            'vehicle_repair' => 'disabled',
        ], $actions, 'přesměrované role se už neřeší, výchozí servis vozidel se znovu vypne');
        self::assertSame(['501.900', null], $this->settings($supplier), 'volba účetní (501.900) zůstává');
    }

    public function testTemplateMeaningInSourceChangesNothing(): void
    {
        $supplier = $this->convertedFirm();
        $protocol = new ImportProtocol('import');

        $result = $this->reconciler->reconcile($supplier, [
            '501.100' => 'Pohonné hmoty', '343.200' => 'DPH na výstupu', '336.100' => 'Sociální zabezpečení',
            '345.100' => 'DPH OSS jiné členské státy', '379.400' => 'Zákonné úrazové pojištění',
        ], $protocol, 'chart', 'Money S3');

        self::assertSame([], $result);
        self::assertSame(['501.100', '511.100'], $this->settings($supplier));
    }

    /**
     * Diagnostika vidí totéž u firmy převedené dřív (bez opravy převodem) a nehlásí nic
     * u firmy s názvy ze šablony. U DPH pozná rozpor i bez názvu: účet daně na vstupu
     * podle předkontací po sazbách nesmí nést DPH na výstupu.
     */
    public function testDiagnosticsFindsRolesWithForeignMeaning(): void
    {
        $converted = $this->convertedFirm();
        $template = $this->templateFirm('00000027');
        $opposite = $this->templateFirm('00000035');
        (new PostingRuleRepository($this->db))->upsertOverride($opposite, 'invoice.vat.input.12', '343.200', null, 'DPH vstup 12 %');

        $findings = (new AccountRoleDiagnostics($this->db))->findings([$converted, $template, $opposite]);

        $bySupplier = [];
        foreach ($findings as $finding) {
            $bySupplier[$finding['supplier_id']][] = $finding['role'] . ' ' . $finding['account'];
        }
        foreach ($bySupplier as &$list) {
            sort($list);
        }
        unset($list);
        self::assertSame([
            $converted => [
                'fuel 501.100', 'oss 345.100', 'payroll.accident_insurance_credit 379.400',
                'payroll.health_insurance_credit 336.200', 'payroll.social_insurance_credit 336.100',
                'vat_output 343.200', 'vehicle_repair 511.100',
            ],
            $opposite => ['vat_output 343.200'],
        ], $bySupplier);

        $check = (new AccountRoleDiagnostics($this->db))->check();
        self::assertSame(AccountRoleDiagnostics::CHECK, $check['id']);
        self::assertSame('warn', $check['status']);
    }

    /** Role účtů v UI: přehled s posouzením a nastavení PHM; ostatní role se tu nenastavují. */
    public function testAccountRolesEndpointShowsVerdictAndSetsSettingRole(): void
    {
        $supplier = $this->convertedFirm();
        $action = $this->container->get(AccountRolesAction::class);
        $request = fn (string $method, string $role = '', array $body = []): \Psr\Http\Message\ServerRequestInterface => (new ServerRequestFactory())
            ->createServerRequest($method, '/api/accounting/account-roles' . ($role !== '' ? '/' . $role : ''))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);

        $list = json_decode((string) $action->list($request('GET'), new Psr7Response())->getBody(), true)['roles'] ?? [];
        $verdicts = [];
        foreach ($list as $role) {
            foreach ($role['accounts'] as $account) {
                $verdicts[$role['key']] = $account['verdict'];
            }
        }
        self::assertSame('conflict', $verdicts['fuel'] ?? null);
        self::assertSame('conflict', $verdicts['oss'] ?? null);
        self::assertSame('consistent', $verdicts['material_residual'] ?? null);

        self::assertSame(422, $action->update($request('PUT', 'fuel', ['account_code' => '501']), new Psr7Response(), ['role' => 'fuel'])->getStatusCode(), 'syntetika s analytikami ne');
        self::assertSame(422, $action->update($request('PUT', 'oss', ['account_code' => '345.100']), new Psr7Response(), ['role' => 'oss'])->getStatusCode(), 'OSS se nastavuje v předkontacích');
        self::assertSame(200, $action->update($request('PUT', 'fuel', ['account_code' => '501.600']), new Psr7Response(), ['role' => 'fuel'])->getStatusCode());
        self::assertSame('501.600', $this->settings($supplier)[0]);
        self::assertSame(200, $action->update($request('PUT', 'vehicle_repair', ['account_code' => null]), new Psr7Response(), ['role' => 'vehicle_repair'])->getStatusCode());
        self::assertSame(['501.600', null], $this->settings($supplier));
    }

    /** Firma po převodu osnovy ve stylu Money S3: názvy analytik ze zdroje. */
    private function convertedFirm(): int
    {
        $supplier = $this->templateFirm('00000019');
        $rename = [
            '501.100' => 'Drobný hmotný majetek',
            '511.100' => 'Opravy a udržování - ostatní',
            '343.100' => 'DPH vstup základní sazba',
            '343.200' => 'DPH vstup snížená sazba',
            '345.100' => 'Daň z nabytí nemovitých věcí',
            '336.100' => 'Zúčtování se zdravotními pojišťovnami',
            '336.200' => 'Sociální zabezpečení',
            '379.400' => 'Jiné dluhy - půjčka',
        ];
        foreach ($rename as $code => $name) {
            $this->db->pdo()->prepare('UPDATE chart_of_accounts SET name = ? WHERE supplier_id = ? AND account_code = ?')
                ->execute([$name, $supplier, $code]);
        }
        $this->analytic($supplier, '501', '501.600', 'Pohonné hmoty');
        $this->analytic($supplier, '343', '343.500', 'DPH výstup základní sazba');
        (new PostingRuleRepository($this->db))->upsertOverride($supplier, 'invoice.vat.output.21', null, '343.500', 'DPH výstup 21 %');
        return $supplier;
    }

    private function templateFirm(string $ico): int
    {
        $supplier = $this->supplier($ico, 'Role účtů ' . $ico . ' s.r.o.');
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$supplier]);
        $this->db->pdo()->prepare('INSERT IGNORE INTO accounting_supplier_settings (supplier_id) VALUES (?)')->execute([$supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($supplier, '2025-01-01');
        return $supplier;
    }

    /** @return array<string,string> osnova zdroje: kód ve tvaru MyÚčta => název */
    private function sourceChart(): array
    {
        return [
            '501.100' => 'Drobný hmotný majetek',
            '501.600' => 'Pohonné hmoty',
            '511.100' => 'Opravy a udržování - ostatní',
            '343.100' => 'DPH vstup základní sazba',
            '343.200' => 'DPH vstup snížená sazba',
            '343.500' => 'DPH výstup základní sazba',
            '345.100' => 'Daň z nabytí nemovitých věcí',
            '336.100' => 'Zúčtování se zdravotními pojišťovnami',
            '336.200' => 'Sociální zabezpečení',
        ];
    }

    private function analytic(int $supplier, string $parentCode, string $code, string $name): void
    {
        $parent = $this->accounts->findByCode($supplier, $parentCode);
        self::assertNotNull($parent);
        $this->accounts->insert($supplier, ['account_code' => $code, 'name' => $name, 'account_type' => $parent['account_type'],
            'normal_side' => $parent['normal_side'], 'is_synthetic' => false, 'parent_id' => (int) $parent['id'], 'is_active' => true]);
    }

    /** @return array{0:?string,1:?string} */
    private function settings(int $supplier): array
    {
        $row = $this->row('SELECT fuel_account_code, vehicle_repair_account_code FROM accounting_supplier_settings WHERE supplier_id = ?', [$supplier]);
        return [$row['fuel_account_code'] ?? null, $row['vehicle_repair_account_code'] ?? null];
    }

    /** @return list<array<string,mixed>> */
    private function messages(ImportProtocol $protocol): array
    {
        $out = [];
        foreach ($protocol->toArray()['steps'] as $step) {
            foreach ($step['messages'] ?? [] as $message) {
                $out[] = $message;
            }
        }
        return $out;
    }
}
