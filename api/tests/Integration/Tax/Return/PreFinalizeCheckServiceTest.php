<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Return\PreFinalizeCheckService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Fáze E návrh E10 (audit 2026-07): předfinalizační kontrolní checklist DPPO/DPFO.
 * Minimální fixtures v deníku (bez modulu majetku), rollbackovaná transakce,
 * soft-skip bez cfg.php / DB / migrace daně z příjmů.
 *
 * vh_vs_statement kontrola závisí na naseedovaném mapování výkazů (FinancialStatementService),
 * které v testovací DB nemusí být — ověřujeme jen její přítomnost, ne výsledek.
 */
#[Group('integration')]
final class PreFinalizeCheckServiceTest extends TestCase
{
    private const YEAR = 2096;

    private Connection $db;
    private PreFinalizeCheckService $service;
    private \Psr\Container\ContainerInterface $container;
    private int $supplierId = 0;
    private int $periodId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 5);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->container = $c;
            $this->db = $c->get(Connection::class);
            $this->service = $c->get(PreFinalizeCheckService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        foreach (['chart_of_accounts', 'journal_entries', 'journal_entry_lines', 'accounting_periods'] as $t) {
            if ($pdo->query("SHOW TABLES LIKE '$t'")->fetch() === false) {
                $this->markTestSkipped("Tabulka $t (podvojné účetnictví) chybí.");
            }
        }
        if ($pdo->query("SHOW COLUMNS FROM chart_of_accounts LIKE 'tax_deductibility'")->fetch() === false) {
            $this->markTestSkipped('Migrace 1030 (tax_deductibility) neproběhla.');
        }
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($czId === 0 || $currencyId === 0 || $vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data.');
        }

        $pdo->beginTransaction();
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $constants['year'] = self::YEAR;
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);
        $this->inTx = true;
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, taxpayer_type, is_vat_payer, vat_period)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, ?, ?, ?, "po", 1, "quarterly")'
        )->execute(['E10 checklist', $czId, 'e10@example.com', $currencyId, $vatRateId]);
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

    public function testHappyPathAllChecksPass(): void
    {
        $this->mkPeriod('closed');
        $acc543 = $this->mkAccount('543', 'Dary', 'expense', 'deductible');
        $acc321 = $this->mkAccount('321', 'Dodavatelé', 'liability', 'deductible');
        // Obrat 543 = 5 000, který sedí se zadanými dary §20/8.
        $this->mkPostedEntry([[$acc543, 'debit', 5000.0], [$acc321, 'credit', 5000.0]]);
        // DPH přiznání za všechna 4 čtvrtletí archivována.
        foreach ([1, 2, 3, 4] as $q) {
            $this->mkVatSubmission($q);
        }

        $inputs = ['donation_items' => [['text' => 'Dar nadaci', 'amount' => 5000.0]]];
        $res = $this->service->run($this->supplierId, self::YEAR, 'po', $inputs, $this->computation(12345.0));
        $byKey = array_column($res['checks'], null, 'key');

        self::assertTrue($byKey['period_status']['ok']);
        self::assertTrue($byKey['depreciation_551']['ok'], '0 obrat 551 = 0 účetních odpisů.');
        self::assertTrue($byKey['donations_543']['ok'], '543 obrat 5000 = dary 5000.');
        self::assertTrue($byKey['non_deductible_accounts']['ok']);
        self::assertSame(0, $byKey['non_deductible_accounts']['value']['count']);
        self::assertTrue($byKey['vat_returns_filed']['ok']);
        self::assertArrayHasKey('vh_vs_statement', $byKey);
    }

    public function testWarningScenarios(): void
    {
        $this->mkPeriod('open'); // otevřené období → warning
        $acc551 = $this->mkAccount('551', 'Odpisy DHM', 'expense', 'deductible');
        $acc543 = $this->mkAccount('543', 'Dary', 'expense', 'deductible');
        $acc513 = $this->mkAccount('513', 'Reprezentace', 'expense', 'non_deductible');
        $acc321 = $this->mkAccount('321', 'Dodavatelé', 'liability', 'deductible');
        // 551 obrat 10 000 bez zaúčtování v modulu majetku (depreciation_entries) → rozdíl.
        $this->mkPostedEntry([[$acc551, 'debit', 10000.0], [$acc321, 'credit', 10000.0]]);
        // 543 obrat 2 000, ale dary v přiznání nezadány → rozdíl.
        $this->mkPostedEntry([[$acc543, 'debit', 2000.0], [$acc321, 'credit', 2000.0]]);
        // Nedaňový účet 513 s obratem 3 000 → výčet (drill-down).
        $this->mkPostedEntry([[$acc513, 'debit', 3000.0], [$acc321, 'credit', 3000.0]]);
        // DPH: chybí 4. čtvrtletí.
        foreach ([1, 2, 3] as $q) {
            $this->mkVatSubmission($q);
        }

        $res = $this->service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(0.0));
        $byKey = array_column($res['checks'], null, 'key');

        self::assertFalse($byKey['period_status']['ok']);
        self::assertSame('warning', $byKey['period_status']['severity']);
        self::assertSame('open', $byKey['period_status']['value']['status']);

        self::assertFalse($byKey['depreciation_551']['ok']);
        self::assertEqualsWithDelta(10000.0, $byKey['depreciation_551']['value']['diff'], 0.01);

        self::assertFalse($byKey['donations_543']['ok']);
        self::assertEqualsWithDelta(2000.0, $byKey['donations_543']['value']['turnover'], 0.01);

        self::assertSame(1, $byKey['non_deductible_accounts']['value']['count']);
        self::assertSame('513', $byKey['non_deductible_accounts']['value']['accounts'][0]['account_code']);
        self::assertEqualsWithDelta(3000.0, $byKey['non_deductible_accounts']['value']['accounts'][0]['turnover'], 0.01);

        self::assertFalse($byKey['vat_returns_filed']['ok']);
        self::assertSame(['2096-Q4'], $byKey['vat_returns_filed']['value']['missing']);
        self::assertSame(
            ['action' => 'record_external_vat_filing', 'periodicity' => 'quarterly', 'from' => '2096-10', 'to' => '2096-10'],
            $byKey['vat_returns_filed']['value']['remedy'],
        );
    }

    /** Vygenerované nebo stažené XML podáním není; počítá se jen prokazatelně podané přiznání. */
    public function testGeneratedXmlIsNotFiledReturn(): void
    {
        $this->mkPeriod('closed');
        foreach ([1, 2, 3] as $q) {
            $this->mkVatSubmission($q);
        }
        $this->mkVatSubmission(4, 'generated');

        $byKey = array_column($this->service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(0.0))['checks'], null, 'key');

        self::assertFalse($byKey['vat_returns_filed']['ok']);
        self::assertSame(['2096-Q4'], $byKey['vat_returns_filed']['value']['missing']);
    }

    /** Přiznání podaná mimo MyÚčto (předchozí program, EPO) kontrolu splní. */
    public function testReturnsRecordedOutsideMyUctoSatisfyCheck(): void
    {
        $this->mkPeriod('closed');
        $before = array_column($this->service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(0.0))['checks'], null, 'key');
        self::assertSame(['2096-Q1', '2096-Q2', '2096-Q3', '2096-Q4'], $before['vat_returns_filed']['value']['missing']);

        $remedy = $before['vat_returns_filed']['value']['remedy'];
        $this->container->get(\MyInvoice\Service\Report\ExternalVatFilingService::class)->record(
            $this->supplierId, ['dphdp3'], $remedy['periodicity'], $remedy['from'], $remedy['to'], null,
            'Podáno z předchozího programu', null, [], '2097-03-01',
        );

        $after = array_column($this->service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(0.0))['checks'], null, 'key');
        self::assertTrue($after['vat_returns_filed']['ok']);
        self::assertSame(['2096-Q1', '2096-Q2', '2096-Q3', '2096-Q4'], $after['vat_returns_filed']['value']['submitted']);
    }

    /**
     * Hospodářský rok 1. 9. 2095 až 31. 8. 2096 (fiscal_year 2095): přiznání k DPH se čekají
     * za měsíce zdaňovacího období, ne za kalendářní rok 2095.
     */
    public function testFiscalYearExpectsVatPeriodsOfTaxPeriod(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET vat_period = 'monthly' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2095, '2095-09-01', '2096-08-31', 'closed')")
            ->execute([$this->supplierId]);
        $insert = $pdo->prepare(
            "INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_month, xml_content, xml_size_bytes, xml_sha256, validation_status, status)
             VALUES (?, 'dphdp3', ?, ?, '<x/>', 4, REPEAT('a',64), 'passed', 'submitted')"
        );
        foreach ([[2095, 9], [2095, 10], [2095, 11], [2095, 12], [2096, 1], [2096, 2], [2096, 3], [2096, 4], [2096, 5], [2096, 6], [2096, 7], [2096, 8]] as [$y, $m]) {
            $insert->execute([$this->supplierId, $y, $m]);
        }

        $byKey = array_column($this->service->run($this->supplierId, 2095, 'po', [], $this->computation(0.0))['checks'], null, 'key');

        self::assertTrue($byKey['vat_returns_filed']['ok'], json_encode($byKey['vat_returns_filed']['value'], JSON_THROW_ON_ERROR));
        self::assertSame(12, $byKey['vat_returns_filed']['value']['expected']);
        self::assertSame('2095-09', $byKey['vat_returns_filed']['value']['submitted'][0]);
        self::assertSame('2096-08', $byKey['vat_returns_filed']['value']['submitted'][11]);
    }

    public function testExpenseModeTransitionAndMissingFoSourcesWarnWithoutBlocking(): void
    {
        $computation = $this->computation(0.0);
        $computation['podklady']['accounting_mode'] = 'tax_evidence';
        $computation['podklady']['blocking_issues'] = [['key' => 'missing_source', 'message' => 'Chybí podklad pro příjem.']];
        $computation['warnings'][] = 'BLOKUJÍCÍ KONTROLA §23 odst. 8 ZDP: změna režimu.';

        $result = $this->service->run($this->supplierId, self::YEAR, 'fo', [], $computation);
        $byKey = array_column($result['checks'], null, 'key');
        self::assertFalse($byKey['missing_source']['ok']);
        self::assertSame('Chybí podklad pro příjem.', $byKey['missing_source']['value']['message']);
        self::assertFalse($byKey['expense_mode_transition_23_8']['ok']);
        self::assertStringStartsWith('VAROVÁNÍ §23 odst. 8 ZDP:', $byKey['expense_mode_transition_23_8']['value']['message']);
        self::assertSame('warning', $byKey['expense_mode_transition_23_8']['severity']);
        self::assertTrue($result['can_finalize']);
        self::assertSame(0, $result['summary']['blocker']);
        foreach ($result['checks'] as $check) {
            if (!$check['ok']) {
                self::assertSame('warning', $check['severity']);
            }
        }
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    /** @return array{result:array<string,mixed>,podklady:array<string,mixed>,warnings:list<string>} */
    /**
     * Limit vlastního příjmu manžela/ky (§ 35ba odst. 1 písm. b) musí pocházet
     * z ročníkových konstant, ne z literálu v kódu.
     *
     * Do fáze F2 tu bylo natvrdo `<= 68000`, zatímco konstanta `spouse_income_limit`
     * existovala, byla editovatelná v číselníku daňových konstant (TaxConstantsAction)
     * a NIKDO ji nečetl — úprava limitu tedy byla tichý no-op. Test proto limit
     * pro testovaný rok posune a ověří, že kontrola změnu respektuje v OBOU směrech.
     */
    public function testSpouseIncomeLimitComesFromTaxConstants(): void
    {
        $this->mkPeriod('closed');
        $this->setSpouseIncomeLimit(90_000.0);

        $spouse = static fn (float $ownIncome): array => ['profile' => ['spouse_claim' => [
            'first_name'               => 'Jana',
            'last_name'                => 'Nováková',
            'birth_date'               => '1990-01-01',
            'own_income'               => $ownIncome,
            'income_proved'            => 1,
            'shared_household_proved'  => 1,
            'child_under_three_proved' => 1,
        ]]];

        // 80 000 je nad starým literálem 68 000, ale pod novým limitem 90 000.
        $res = $this->service->run(
            $this->supplierId,
            self::YEAR,
            'fo',
            [],
            ['result' => [], 'podklady' => $spouse(80_000.0), 'warnings' => []],
        );
        $byKey = array_column($res['checks'], null, 'key');
        self::assertTrue(
            $byKey['dpfo_spouse']['ok'],
            'Příjem 80 000 Kč je pod limitem 90 000 Kč z konstant — kontrola nesmí blokovat.',
        );

        // A nad novým limitem musí pořád blokovat, ať test neprojde jen tím, že nic nekontroluje.
        $res = $this->service->run(
            $this->supplierId,
            self::YEAR,
            'fo',
            [],
            ['result' => [], 'podklady' => $spouse(90_000.01), 'warnings' => []],
        );
        $byKey = array_column($res['checks'], null, 'key');
        self::assertFalse(
            $byKey['dpfo_spouse']['ok'],
            'Příjem nad limitem z konstant musí finalizaci blokovat.',
        );
    }

    private function setSpouseIncomeLimit(float $limit): void
    {
        $pdo = $this->db->pdo();
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $constants['year'] = self::YEAR;
        $constants['spouse_income_limit'] = $limit;
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * Výsledovku se nepodařilo sestavit: kontrola VH nesmí svítit jako splněná ani jako
     * „netýká se", nese důvod `check_failed`.
     */
    public function testVhVsStatementReportsFailureWhenStatementThrows(): void
    {
        $this->mkPeriod('closed');
        $statements = $this->createStub(\MyInvoice\Service\Accounting\Reports\FinancialStatementService::class);
        $statements->method('incomeStatement')->willThrowException(new \RuntimeException('mapování výkazu chybí'));
        $statements->method('balanceSheet')->willThrowException(new \RuntimeException('mapování výkazu chybí'));
        $service = new PreFinalizeCheckService(
            $this->db,
            $this->container->get(\MyInvoice\Repository\AccountingPeriodRepository::class),
            $statements,
            $this->container->get(\MyInvoice\Repository\TaxConstantsRepository::class),
            $this->container->get(\MyInvoice\Service\Tax\Return\UnsupportedCaseDetector::class),
            $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoCorrectionCheck::class),
        );
        $previous = ini_set('error_log', '/dev/null');
        try {
            $byKey = array_column($service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(1000.0))['checks'], null, 'key');
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertFalse($byKey['vh_vs_statement']['ok']);
        self::assertSame('warning', $byKey['vh_vs_statement']['severity']);
        self::assertArrayNotHasKey('na', $byKey['vh_vs_statement']);
        self::assertSame('check_failed', $byKey['vh_vs_statement']['value']['reason']);
    }

    /** Bez úplné přílohy závěrky 504 by uzamčení skončilo chybou; kontrola ji musí ohlásit předem s cestou k doplnění. */
    public function testIncompleteNonprofitNotesBlockFinalization(): void
    {
        $this->mkPeriod('closed');
        $check = function (?array $missing, array $inputs = []): ?array {
            $computation = $this->computation(1000.0);
            if ($missing !== null) {
                $computation['podklady']['nonprofit_calculation']['entity_proof']['notes'] = ['missing' => $missing, 'accounting_framework' => 'cz_504'];
            }
            $result = $this->service->run($this->supplierId, self::YEAR, 'po', $inputs, $computation);
            return array_column($result['checks'], null, 'key')['nonprofit_notes'] ?? null;
        };

        $incomplete = $check(['n504_mission', 'n504_funds']);
        self::assertSame(PreFinalizeCheckService::BLOCKING, $incomplete['severity']);
        self::assertFalse($incomplete['ok']);
        self::assertSame(2, $incomplete['value']['missing']);
        self::assertIsInt($incomplete['value']['period_id']);
        self::assertTrue($check([])['ok']);
        self::assertTrue($check(['n504_mission'], ['statement_pdf' => ['sha256' => str_repeat('a', 64)]])['ok'], 'Vlastní PDF přílohu nahrazuje.');
        self::assertNull($check(null), 'Firmy mimo vyhlášku 504 se kontrola netýká.');
    }

    /**
     * Kód FÚ se kontroluje i u DPPO, včetně neziskové organizace (504): DPPDP9 nese
     * `c_ufo_cil` stejně jako DPFDP7 a EPO neplatný kód odmítne. Dřív se kontrola
     * volala jen u DPFO.
     */
    public function testTaxOfficeCheckedForCorporateReturn(): void
    {
        $this->mkPeriod('closed');
        $pdo = $this->db->pdo();
        $check = fn (): array => array_column(
            $this->service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(1000.0))['checks'], null, 'key'
        )['tax_office_code'] ?? [];

        $missing = $check();
        self::assertNotSame([], $missing, 'DPPO musí mít kontrolu kódu FÚ.');
        self::assertFalse($missing['ok']);
        self::assertSame('missing', $missing['value']['problem']);

        $pdo->prepare("UPDATE supplier SET financial_office_code = '2000' WHERE id = ?")->execute([$this->supplierId]);
        self::assertSame('office_unknown', $check()['value']['problem']);

        $pdo->prepare("UPDATE supplier SET financial_office_code = '451', workplace_code = '2301' WHERE id = ?")->execute([$this->supplierId]);
        self::assertSame('workplace_mismatch', $check()['value']['problem']);

        $pdo->prepare("UPDATE supplier SET workplace_code = '2001' WHERE id = ?")->execute([$this->supplierId]);
        self::assertTrue($check()['ok']);

        $pdo->prepare("UPDATE supplier SET tax_accounting_decree = '504', financial_office_code = '2707', workplace_code = NULL WHERE id = ?")
            ->execute([$this->supplierId]);
        $nonprofit = $check();
        self::assertFalse($nonprofit['ok'], 'Nezisková organizace (504) jde stejnou kontrolou.');
        self::assertSame('office_unknown', $nonprofit['value']['problem']);
    }

    /** Oprávněná osoba právnické osoby: nález s odkazem do nastavení, zástupce FO ji nepotřebuje. */
    public function testCorporateSignerChecked(): void
    {
        $this->mkPeriod('closed');
        $pdo = $this->db->pdo();
        $check = fn (): array => array_column(
            $this->service->run($this->supplierId, self::YEAR, 'po', [], $this->computation(1000.0))['checks'], null, 'key'
        )['corporate_signer'] ?? [];

        self::assertFalse($check()['ok'] ?? true, 'Firma bez oprávněné osoby musí mít nález.');
        $pdo->prepare("UPDATE supplier SET opr_jmeno = 'Jan', opr_prijmeni = 'Jednatel', opr_postaveni = 'jednatel' WHERE id = ?")
            ->execute([$this->supplierId]);
        self::assertTrue($check()['ok']);
        self::assertArrayNotHasKey('corporate_signer', array_column(
            $this->service->run($this->supplierId, self::YEAR, 'fo', [], $this->computation(1000.0))['checks'], null, 'key'
        ));
    }

    /**
     * DPPO firmy s podvojným účetnictvím za rok bez účetního období nese nuly nepodložené daty: blokující nález
     * bez výjimky (500 i 504) s cestou k převzetí podaného přiznání. Jiný tvar období (první zkrácený rok,
     * přechodné období hospodářského roku) blokaci nespouští, DPFO a firma bez podvojného účetnictví mají
     * jen upozornění.
     */
    public function testMissingPeriodBlocksCorporateDoubleEntryReturn(): void
    {
        $pdo = $this->db->pdo();
        $periodCheck = function (string $type = 'po'): array {
            $run = $this->service->run($this->supplierId, self::YEAR, $type, [], $this->computation(0.0));
            return [array_column($run['checks'], null, 'key')['period_status'], $run['can_finalize']];
        };

        $pdo->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplierId]);
        [$check, $canFinalize] = $periodCheck();
        self::assertSame('warning', $check['severity'], 'Firma bez podvojného účetnictví: jen upozornění.');
        self::assertTrue($canFinalize);

        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        [$check, $canFinalize] = $periodCheck();
        self::assertSame(PreFinalizeCheckService::BLOCKING, $check['severity']);
        self::assertFalse($check['ok']);
        self::assertFalse($check['overrideable']);
        self::assertSame(['status' => 'missing', 'filed_import' => true], $check['value']);
        self::assertFalse($canFinalize, 'Kontrola i finalizace musí blokaci hlásit stejně.');

        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, ?, 'cz_504')")
            ->execute([$this->supplierId, self::YEAR . '-01-01']);
        [$check, $canFinalize] = $periodCheck();
        self::assertSame(PreFinalizeCheckService::BLOCKING, $check['severity'], 'Nezisková organizace (504) jde stejnou blokací.');
        self::assertFalse($canFinalize);

        [$check, $canFinalize] = $periodCheck('fo');
        self::assertSame('warning', $check['severity'], 'DPFO s podvojným účetnictvím: jen upozornění.');

        // Přechodné období hospodářského roku i první zkrácený rok mají vlastní účetní období roku.
        foreach ([[self::YEAR . '-01-01', self::YEAR . '-06-30'], [self::YEAR . '-06-01', self::YEAR . '-12-31']] as [$startsOn, $endsOn]) {
            $pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, ?, ?, ?, 'closed')")
                ->execute([$this->supplierId, self::YEAR, $startsOn, $endsOn]);
            [$check, $canFinalize] = $periodCheck();
            self::assertTrue($check['ok'], "Období {$startsOn} až {$endsOn} blokaci nespouští.");
            self::assertNotSame(PreFinalizeCheckService::BLOCKING, $check['severity']);
            $pdo->prepare('DELETE FROM accounting_periods WHERE supplier_id = ?')->execute([$this->supplierId]);
        }
    }

    public function testUnbalancedAppendixSheetPointsToUnfinishedPriorYear(): void
    {
        $sheet = static fn (int $id, int $year, float $assets, float $liabilities, float $profit, ?int $prev): array => [
            'as_of' => $year . '-12-31',
            'prev_period' => $prev === null ? null : ['id' => $prev, 'fiscal_year' => $year - 1],
            'checks' => ['assets_net' => $assets, 'liabilities_total' => $liabilities, 'profit_current' => $profit],
        ];
        $check = function (array $sheets, string $type = 'po', array $podklady = []): array {
            $statements = $this->createStub(\MyInvoice\Service\Accounting\Reports\FinancialStatementService::class);
            $statements->method('incomeStatement')->willReturn(['checks' => ['profit_current' => 0.0]]);
            $statements->method('balanceSheet')->willReturnCallback(
                static fn (int $supplierId, int $periodId): array => $sheets[$periodId] ?? throw new \RuntimeException('mapování výkazu chybí')
            );
            $service = new PreFinalizeCheckService(
                $this->db,
                $this->container->get(\MyInvoice\Repository\AccountingPeriodRepository::class),
                $statements,
                $this->container->get(\MyInvoice\Repository\TaxConstantsRepository::class),
                $this->container->get(\MyInvoice\Service\Tax\Return\UnsupportedCaseDetector::class),
                $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoCorrectionCheck::class),
            );
            $computation = $this->computation(0.0);
            $computation['podklady'] = $podklady + $computation['podklady'];
            $previous = ini_set('error_log', '/dev/null');
            try {
                $res = $service->run($this->supplierId, self::YEAR, $type, [], $computation);
            } finally {
                ini_set('error_log', (string) $previous);
            }
            return array_column($res['checks'], null, 'key')['balance_sheet_balanced'];
        };
        $this->mkPeriod('open');
        $id = $this->periodId;

        self::assertTrue($check([$id => $sheet($id, self::YEAR, 500.0, 500.0, 50.0, -1)])['ok']);

        $one = $check([
            $id => $sheet($id, self::YEAR, 500.0, 530.5, 50.0, -1),
            -1 => $sheet(-1, self::YEAR - 1, 400.0, 400.0, -30.5, -2),
        ]);
        self::assertFalse($one['ok']);
        self::assertSame('warning', $one['severity']);
        self::assertSame(-30.5, $one['value']['diff']);
        self::assertSame(self::YEAR - 1, $one['value']['prior_year']);
        self::assertSame($id, $one['value']['period_id']);

        $two = $check([
            $id => $sheet($id, self::YEAR, 600.0, 500.0, 0.0, -1),
            -1 => $sheet(-1, self::YEAR - 1, 440.0, 400.0, 60.0, -2),
            -2 => $sheet(-2, self::YEAR - 2, 400.0, 400.0, 40.0, null),
        ]);
        self::assertSame(self::YEAR - 2, $two['value']['prior_year'], 'První na řadě je nejstarší neuzavřený rok.');

        $other = $check([
            $id => $sheet($id, self::YEAR, 600.0, 500.0, 0.0, -1),
            -1 => $sheet(-1, self::YEAR - 1, 400.0, 400.0, 7.0, null),
        ]);
        self::assertFalse($other['ok']);
        self::assertNull($other['value']['prior_year']);

        $failed = $check([]);
        self::assertFalse($failed['ok']);
        self::assertSame('check_failed', $failed['value']['reason']);

        self::assertFalse($check([$id => $sheet($id, self::YEAR, 2.0, 1.0, 0.0, null)], 'fo')['ok'], 'Přílohu nese i DPFO s účetnictvím.');
        self::assertTrue($check([], 'fo', ['accounting_mode' => 'tax_evidence'])['na']);
    }

    private function computation(float $vh): array
    {
        return [
            'result' => ['summary' => ['total_tax' => 0.0, 'vh' => $vh]],
            'podklady' => ['vh' => $vh, 'accounting_mode' => 'double_entry'],
            'warnings' => [],
        ];
    }

    private function mkPeriod(string $status): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31', $status]);
        $this->periodId = (int) $pdo->lastInsertId();
    }

    private function mkAccount(string $code, string $name, string $type, string $deductibility): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, tax_deductibility)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, $code, $name, $type, $deductibility]);
        return (int) $pdo->lastInsertId();
    }

    /** @param list<array{0:int,1:string,2:float}> $lines [accountId, side, amount] */
    private function mkPostedEntry(array $lines): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO journal_entries (supplier_id, period_id, entry_date, source_type, posted_at)
             VALUES (?, ?, ?, 'manual', NOW())"
        )->execute([$this->supplierId, $this->periodId, self::YEAR . '-06-15']);
        $entryId = (int) $pdo->lastInsertId();
        $ins = $pdo->prepare(
            'INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, line_no)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $n = 0;
        foreach ($lines as [$accountId, $side, $amount]) {
            $ins->execute([$entryId, $this->supplierId, $accountId, $side, $amount, $n++]);
        }
    }

    private function mkVatSubmission(int $quarter, string $status = 'submitted'): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_quarter, xml_content, xml_size_bytes, xml_sha256, validation_status, status)
             VALUES (?, 'dphdp3', ?, ?, '<x/>', 4, REPEAT('a',64), 'passed', ?)"
        )->execute([$this->supplierId, self::YEAR, $quarter, $status]);
    }
}
