<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Payroll\PayrollPostingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * § 38h odst. 4 a § 38k odst. 4 ZDP — měsíční sleva na poplatníka jen s PODEPSANÝM
 * prohlášením.
 *
 * ── Odkud se to vzalo ───────────────────────────────────────────────────────
 * Reálný případ, ověřený proti dokladům účetní za 06/2026 (hromadný příkaz k úhradě
 * a JMHZ): aplikace uplatnila slevu i tam, kde prohlášení podepsané NENÍ. `tax_credit_taxpayer`
 * se četlo, `tax_declaration_signed` se ignorovalo, takže:
 *
 *     aplikace:  záloha na FÚ 0 Kč,   čistá mzda 1 561 Kč, k úhradě 4 460 Kč
 *     doklady:   záloha na FÚ 675 Kč, čistá mzda   886 Kč, k úhradě 5 135 Kč
 *
 * Za nesraženou zálohu ručí PLÁTCE (§ 38s ZDP), takže chyba jde přímo proti němu.
 * Opačným směrem je následek mírný — přeplatek se vrátí v ročním zúčtování — a proto
 * je bezpečný default „prohlášení NENÍ podepsané", ne naopak.
 *
 * Čísla v testu jsou ta z dokladů, ne dopočtená z kódu: kdyby se výpočet rozešel se
 * skutečností, test to musí ohlásit.
 */
#[Group('integration')]
final class PayrollDeclarationTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const YEAR = 2026;
    private const MONTH = 6;
    private const GROSS = 4500.0;

    private Connection $db;
    private PayrollPostingService $payroll;
    private AccountingPeriodRepository $periods;

    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db      = $c->get(Connection::class);
            $this->payroll = $c->get(PayrollPostingService::class);
            $this->periods = $c->get(AccountingPeriodRepository::class);
            $seeder        = $c->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        if (!$this->db->hasColumn('payroll_employees', 'tax_declaration_signed')) {
            $this->markTestSkipped('Migrace 1156 neproběhla.');
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier / user.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $seeder->seedForSupplier($this->supplierId);
        $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    /**
     * REGRESE: bez podepsaného prohlášení se sleva neuplatní ani tehdy, když má
     * zaměstnanec na kartě `tax_credit_taxpayer = 1`. Nárok na slevu a možnost uplatnit
     * ji U TOHOTO PLÁTCE jsou dvě různé věci.
     */
    public function testUnsignedDeclarationWithholdsFullAdvance(): void
    {
        $employeeId = $this->employee(creditClaimed: true, declarationSigned: false);

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );
        $b = $res['breakdown'];

        self::assertSame(675, (int) $b['advance_tax_withheld'], 'Na FÚ se odvede celá záloha.');
        self::assertSame(886, (int) $b['net'], 'Čistá mzda podle mzdového listu účetní.');
        self::assertSame(5135, (int) $b['remittance_total'], 'Celkem k úhradě podle příkazu účetní.');
    }

    /** S podepsaným prohlášením se sleva uplatní a záloha klesne na nulu. */
    public function testSignedDeclarationAppliesCredit(): void
    {
        $employeeId = $this->employee(creditClaimed: true, declarationSigned: true);

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );
        $b = $res['breakdown'];

        self::assertSame(0, (int) $b['advance_tax_withheld'], 'Sleva 2 570 > záloha 675 → sráží se nula.');
        self::assertSame(1561, (int) $b['net']);
        self::assertSame(4460, (int) $b['remittance_total']);
    }

    /**
     * Obě podmínky musí platit současně: kdo slevu neuplatňuje, nedostane ji ani
     * s podepsaným prohlášením.
     */
    public function testCreditNotClaimedMeansNoCreditEvenWhenSigned(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: true);

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        self::assertSame(675, (int) $res['breakdown']['advance_tax_withheld']);
    }

    /**
     * Bez zvoleného zaměstnance a bez výslovného příznaku se sleva NEUPLATNÍ. Dřív tu
     * byl opačný default, který právě tímhle způsobem vyrobil chybu v odvodu.
     */
    public function testAdHocPreviewDoesNotAssumeSignedDeclaration(): void
    {
        $preview = $this->payroll->preview(self::YEAR, self::MONTH, self::GROSS, 'employee');

        self::assertFalse($preview['taxpayer_credit']);
        self::assertSame(675, (int) $preview['breakdown']['advance_tax_withheld']);
    }

    /**
     * NÁHLED se zadaným zaměstnancem musí dát TOTÉŽ co zaúčtování. Dřív `preview()`
     * kartu vůbec nečetl — počítal z hodnot v požadavku a `post()` je pak přebil kartou.
     * Rozdíl byl tichý a po zavedení vazby na prohlášení narostl: náhled mohl slevu
     * uplatnit a zaúčtování ne.
     */
    public function testPreviewWithEmployeeMatchesPosting(): void
    {
        $employeeId = $this->employee(creditClaimed: true, declarationSigned: false);

        // Požadavek slevu VÝSLOVNĚ žádá — karta ji ale musí přebít, protože prohlášení
        // podepsané není.
        $preview = $this->payroll->preview(
            self::YEAR, self::MONTH, self::GROSS, 'employee',
            taxpayerCredit: true, childCount: 0, ytdSocialBase: null,
            supplierId: $this->supplierId, employeeId: $employeeId,
        );
        $posted = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId, true,
        );

        self::assertFalse($preview['taxpayer_credit'], 'Karta přebije požadavek.');
        self::assertSame(675, (int) $preview['breakdown']['advance_tax_withheld']);
        self::assertSame(
            $posted['breakdown']['advance_tax_withheld'],
            $preview['breakdown']['advance_tax_withheld'],
            'Náhled a zaúčtování se nesmí rozejít.',
        );
        self::assertSame($posted['breakdown']['net'], $preview['breakdown']['net']);
    }

    /**
     * Náhled mezd ukazoval syntetiku z kontace (521), zaúčtování ji ale přesměruje na
     * jedinou analytiku (521.001). Náhled musí ukázat účty, jak se zapíšou.
     */
    public function testPreviewShowsSingleAnalyticAsPosted(): void
    {
        $employeeId = $this->employee(creditClaimed: true, declarationSigned: true);
        // Bez dotazu na náhled předem: mapa analytik se v rámci požadavku drží v cache.
        $synthetic = '521';
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "DELETE c FROM chart_of_accounts c JOIN chart_of_accounts p ON p.id = c.parent_id
              WHERE c.supplier_id = ? AND p.account_code = ?"
        )->execute([$this->supplierId, $synthetic]);
        $pdo->prepare(
            "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, parent_id, tax_deductibility, is_active)
             SELECT supplier_id, ?, 'Synthetic only analytic', account_type, normal_side, id, 'deductible', 1
               FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?"
        )->execute([$synthetic . '.001', $this->supplierId, $synthetic]);

        $preview = $this->payroll->preview(
            self::YEAR, self::MONTH, self::GROSS, 'employee',
            supplierId: $this->supplierId, employeeId: $employeeId,
        );
        $codes = array_values(array_unique(array_column($preview['lines'], 'account_code')));
        self::assertContains($synthetic . '.001', $codes);
        self::assertNotContains($synthetic, $codes);

        $posted = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId, true,
        );
        $postedCodes = array_keys($this->accountSums((int) $posted['journal_entry_id']));
        sort($codes);
        sort($postedCodes);
        self::assertSame(array_map('strval', $postedCodes), array_map('strval', $codes));
    }

    /**
     * REGRESE: `tax_declaration_signed` musí z repository chodit jako BOOLEAN.
     * TINYINT bez castu leze z PDO jako `1`, přes JSON dorazí jako číslo a checkbox
     * ve frontendu (`v-model` porovnává s `true`) ho vykreslil jako NEzaškrtnutý —
     * uživatel viděl „prohlášení nepodepsané", zatímco server slevu uplatnil a
     * srazil nulu. Cast v `PayrollEmployeeRepository::cast()` se při migraci 1156
     * nedoplnil spolu se sloupcem.
     */
    public function testDeclarationFlagIsExposedAsBoolean(): void
    {
        $c = Bootstrap::buildContainer();
        $repo = $c->get(\MyInvoice\Repository\PayrollEmployeeRepository::class);

        $signedId = $this->employee(creditClaimed: true, declarationSigned: true);
        $unsignedId = $this->employee(creditClaimed: true, declarationSigned: false);

        self::assertTrue($repo->find($this->supplierId, $signedId)['tax_declaration_signed']);
        self::assertFalse($repo->find($this->supplierId, $unsignedId)['tax_declaration_signed']);

        foreach ($repo->listForTenant($this->supplierId) as $row) {
            self::assertIsBool($row['tax_declaration_signed'], 'Seznam musí vracet boolean, ne TINYINT.');
            self::assertIsBool($row['tax_credit_taxpayer']);
        }
    }

    /**
     * REGRESE: typ poplatníka se bere z KARTY, ne z požadavku.
     *
     * Slevy a počet dětí kartu respektovaly už dřív, typ poplatníka ne — formulář tak
     * mohl mít „zaměstnanec" (521/331), zatímco karta říká „jednatel-společník"
     * (522/366), a zaúčtovalo se na jiné účty, než co ukazoval náhled. Typ přitom
     * nerozhoduje o ničem jiném NEŽ o kontaci, takže rozpor byl přímo v tom jediném,
     * co ten údaj dělá.
     */
    public function testTaxpayerTypeComesFromEmployeeCardNotFromRequest(): void
    {
        $employeeId = $this->employee(
            creditClaimed: true, declarationSigned: true, taxpayerType: 'managing_partner',
        );

        $preview = $this->payroll->preview(
            self::YEAR, self::MONTH, self::GROSS, 'employee',
            taxpayerCredit: true, childCount: 0, ytdSocialBase: null,
            supplierId: $this->supplierId, employeeId: $employeeId,
        );
        $accounts = array_column($preview['lines'], 'account_code');

        self::assertSame('managing_partner', $preview['taxpayer_type'], 'Karta přebije požadavek.');
        self::assertContains('522', $accounts);
        self::assertContains('366', $accounts);
        self::assertNotContains('521', $accounts);
        self::assertNotContains('331', $accounts);
    }

    /** Zaúčtování musí sáhnout na tytéž účty jako náhled — jinak je náhled k ničemu. */
    public function testPostingUsesTaxpayerTypeFromCard(): void
    {
        $employeeId = $this->employee(
            creditClaimed: true, declarationSigned: true, taxpayerType: 'managing_partner',
        );

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        $stmt = $this->db->pdo()->prepare(
            'SELECT a.account_code
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.entry_id = ?'
        );
        $stmt->execute([$res['journal_entry_id']]);
        $accounts = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        self::assertContains('522', $accounts);
        self::assertNotContains('521', $accounts);
    }

    /**
     * Měsíční přeúčtování čisté mzdy (migrace 1178). Účetní to dělá jednou za rok ručním
     * zápočtem proti účtu společníka (v ostrých datech 366/365 k 31. 12.); s nastaveným
     * účtem to udělá zaúčtování samo každý měsíc a saldo 331 se vynuluje.
     */
    public function testNetSettlementAccountClosesPayableInSameEntry(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: false);
        $this->db->pdo()
            ->prepare('UPDATE payroll_employees SET net_settlement_account_code = ? WHERE id = ?')
            ->execute(['365', $employeeId]);

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        $sums = $this->accountSums((int) $res['journal_entry_id']);
        self::assertSame(886.0, $sums['365']['credit'] ?? null, 'Na 365 jde čistá mzda.');
        // 331: D 4 500 (hrubá) vs MD 2 939 + 675 + 886 → saldo přesně nula.
        self::assertSame(
            round(($sums['331']['debit'] ?? 0) - ($sums['331']['credit'] ?? 0), 2),
            0.0,
            'Závazek ze mzdy je zápočtem vypořádaný, na 331 nic nezůstává.',
        );
    }

    /** Bez zvoleného účtu se nesmí nic přidat — dosavadní zápis zůstává beze změny. */
    public function testWithoutSettlementAccountPayableRemains(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: false);

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        $sums = $this->accountSums((int) $res['journal_entry_id']);
        self::assertArrayNotHasKey('365', $sums);
        self::assertSame(
            round(($sums['331']['credit'] ?? 0) - ($sums['331']['debit'] ?? 0), 2),
            886.0,
            'Čistá mzda zůstává viset jako závazek.',
        );
    }

    /**
     * Zápočet patří do TÉHOŽ zápisu jako mzda — jinak by přeúčtování měsíce nebo storno
     * mzdy nechalo zápočet viset samostatně a saldo by se rozešlo.
     */
    public function testSettlementIsRewrittenTogetherWithPayroll(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: false);
        $first = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        $this->db->pdo()
            ->prepare('UPDATE payroll_employees SET net_settlement_account_code = ? WHERE id = ?')
            ->execute(['365', $employeeId]);
        $second = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, self::GROSS, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        self::assertSame(
            (int) $first['journal_entry_id'],
            (int) $second['journal_entry_id'],
            'Přeúčtování přepisuje týž zápis, nezakládá druhý.',
        );
        self::assertArrayHasKey('365', $this->accountSums((int) $second['journal_entry_id']));
    }

    /** @return array<string, array{debit?:float, credit?:float}> */
    private function accountSums(int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.account_code, l.side, SUM(l.amount) AS suma
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.entry_id = ?
              GROUP BY a.account_code, l.side'
        );
        $stmt->execute([$entryId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['account_code']][(string) $r['side']] = round((float) $r['suma'], 2);
        }
        return $out;
    }

    /**
     * REGRESE: nové sloupce z migrace 1175 musí z repository chodit ve správných PHP
     * typech. `tax_declaration_signed` na tohle doplatilo (TINYINT místo bool rozešel
     * UI se serverem), takže `auto_post` musí být bool a `monthly_gross` rozlišitelně
     * `null` — 0 Kč je jiný stav než „pravidelná mzda nesjednaná".
     */
    public function testAutoPostColumnsAreExposedInCorrectPhpTypes(): void
    {
        $repo = Bootstrap::buildContainer()
            ->get(\MyInvoice\Repository\PayrollEmployeeRepository::class);

        $withGross = $this->employee(
            creditClaimed: true, declarationSigned: true, monthlyGross: 42_000, autoPost: true,
        );
        $withoutGross = $this->employee(creditClaimed: true, declarationSigned: true);

        $a = $repo->find($this->supplierId, $withGross);
        self::assertSame(42_000, $a['monthly_gross']);
        self::assertTrue($a['auto_post']);

        $b = $repo->find($this->supplierId, $withoutGross);
        self::assertNull($b['monthly_gross'], 'Nevyplněná mzda nesmí spadnout na 0.');
        self::assertFalse($b['auto_post']);

        foreach ($repo->listForTenant($this->supplierId) as $row) {
            self::assertIsBool($row['auto_post'], 'Seznam musí vracet boolean, ne TINYINT.');
        }
    }

    /** Do výběru pro cron patří jen aktivní zaměstnanec s automatem A s částkou. */
    public function testAutoPostCandidatesRequireBothFlagAndAmount(): void
    {
        $repo = Bootstrap::buildContainer()
            ->get(\MyInvoice\Repository\PayrollEmployeeRepository::class);

        $ok = $this->employee(creditClaimed: true, declarationSigned: true, monthlyGross: 30_000, autoPost: true);
        $this->employee(creditClaimed: true, declarationSigned: true, monthlyGross: 30_000, autoPost: false);
        $this->employee(creditClaimed: true, declarationSigned: true, monthlyGross: null, autoPost: true);
        $this->employee(creditClaimed: true, declarationSigned: true, monthlyGross: 0, autoPost: true);

        $candidates = $repo->autoPostCandidates($this->supplierId);

        self::assertCount(1, $candidates);
        self::assertSame($ok, (int) $candidates[0]['id']);
    }

    // ── § 6 odst. 4 ZDP: srážková daň z DPP ──────────────────────────────────
    //
    // DPP do limitu u jednoho zaměstnavatele a BEZ podepsaného prohlášení tvoří
    // SAMOSTATNÝ ZÁKLAD DANĚ zdaněný srážkou. WithholdingTaxCalculator to uměl už dřív,
    // ale nikdo ho nevolal — firma s dohodáři musela mzdy počítat mimo systém.

    /**
     * DPP pod limitem bez prohlášení → srážková daň 15 %, ŽÁDNÉ pojistné.
     * Do limitu se z DPP sociální ani zdravotní neodvádí (od 1. 1. 2024).
     */
    public function testDppBelowLimitUsesWithholdingTaxAndNoInsurance(): void
    {
        $employeeId = $this->employee(creditClaimed: true, declarationSigned: false, employmentType: 'dpp');

        $r = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 8_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );
        $b = $r['breakdown'];

        self::assertSame(1_200, (int) $b['advance_tax_withheld'], '15 % z 8 000.');
        self::assertSame(6_800, (int) $b['net']);
        self::assertSame(0, (int) $b['employee_deductions'], 'Z DPP do limitu se pojistné neodvádí.');
        self::assertSame(0, (int) $b['employer_total']);
    }

    /**
     * PODEPSANÉ prohlášení srážku VYLUČUJE — příjem jde do zálohové daně i pod limitem,
     * jinak by zaměstnanec přišel o slevy, na které má nárok.
     */
    public function testDppWithSignedDeclarationUsesAdvanceTax(): void
    {
        $employeeId = $this->employee(creditClaimed: true, declarationSigned: true, employmentType: 'dpp');

        $r = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 8_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        // Sleva 2 570 > záloha 1 200 → sráží se nula. To u srážkové daně nastat nemůže.
        self::assertSame(0, (int) $r['breakdown']['advance_tax_withheld']);
    }

    /**
     * Nad limitem se CELÁ odměna daní běžným režimem, ne jen část nad limitem —
     * proto se nad limitem musí objevit i pojistné.
     *
     * Částka se ODVOZUJE z limitu roku, ne píše natvrdo: limit se od 2025 mění
     * s průměrnou mzdou (§ 6/4 ZDP → § 7a z. 187/2006) a test s pevnými 12 000 Kč
     * přestal platit hned, jak limit vyrostl na 12 000.
     */
    public function testDppOverLimitFallsBackToAdvanceRegime(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: false, employmentType: 'dpp');
        $overLimit = (float) \MyInvoice\Service\Tax\TaxConstants::forYear(self::YEAR)['dpp_withholding_limit'] + 1_000.0;

        $r = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, $overLimit, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        self::assertGreaterThan(0, (int) $r['breakdown']['employee_deductions'],
            'Nad limitem se odvádí pojistné jako u běžné mzdy.');
    }

    // ── § 59 ZOK: smlouva o výkonu funkce (migrace 1302) ─────────────────────
    //
    // Odměna člena statutárního orgánu je příjem podle § 6 odst. 1 písm. c) ZDP.
    // Písmeno a) § 6 odst. 4 (DPP) na ni nedopadá, písmeno b) ano: bez prohlášení
    // a pod rozhodnou částkou se sráží, jako u každého jiného vztahu. Zjednodušená
    // rekapitulace písmeno b) nepočítá (pojistné se u něj řídí sjednanou částkou,
    // kterou z jedné hrubé částky nezná), jen na něj upozorní. Účast na nemocenském
    // se řídí týmž rozhodným příjmem jako u ostatních (§ 6 odst. 1 z. 187/2006 ve
    // spojení s § 5 písm. a) bodem 20), takže se výpočet pojistného nemění.

    /**
     * Nízká odměna za výkon funkce bez prohlášení nesmí projít větví DPP (bez
     * pojistného) a rekapitulace musí říct, že patří pod § 6 odst. 4 písm. b).
     *
     * Dřív tu test tvrdil, že se „VŽDY daní zálohou“ a § 6 odst. 4 na výkon funkce
     * nedopadá — to písmeno b) vyvrací. Upozornění je to, co bez opravy chybělo.
     */
    public function testStatutoryBodyLowRemunerationIsTaxedByAdvanceNotWithholding(): void
    {
        $employeeId = $this->employee(
            creditClaimed: false, declarationSigned: false, employmentType: 'statutory_body',
        );

        $preview = $this->payroll->preview(
            self::YEAR, self::MONTH, 4_000.0, 'employee',
            taxpayerCredit: false, childCount: 0, ytdSocialBase: null,
            supplierId: $this->supplierId, employeeId: $employeeId,
        );

        self::assertArrayNotHasKey('withholding', $preview,
            'Výkon funkce nesmí projít větví DPP — ta nezná pojistné.');
        self::assertSame(600, (int) $preview['breakdown']['advance_tax_withheld']);
        self::assertGreaterThan(0, (int) $preview['breakdown']['employee_deductions'],
            'Srážkový režim DPP by pojistné vynuloval.');
        self::assertNotEmpty(
            array_filter(
                $preview['warnings'],
                static fn (string $w): bool => str_contains($w, '§ 6 odst. 4 písm. b)'),
            ),
            'Rekapitulace musí upozornit, že měsíc patří pod srážkovou daň podle písm. b).',
        );

        // Kontrast na TÉŽE částce: DPP srážkovou větví projde, výkon funkce ne.
        $dppId = $this->employee(
            creditClaimed: false, declarationSigned: false, employmentType: 'dpp',
        );
        $dpp = $this->payroll->preview(
            self::YEAR, self::MONTH, 4_000.0, 'employee',
            taxpayerCredit: false, childCount: 0, ytdSocialBase: null,
            supplierId: $this->supplierId, employeeId: $dppId,
        );
        self::assertArrayHasKey('withholding', $dpp, 'REGRESE: DPP režim musí zůstat beze změny.');
        self::assertSame(0, (int) $dpp['breakdown']['employee_deductions']);
    }

    /**
     * POD rozhodným příjmem (2026: 4 500 Kč) se sociální pojistné neodvádí ani
     * zaměstnancem, ani zaměstnavatelem — zdravotní ano, včetně doplatku do
     * minimálního vyměřovacího základu. Rozhodný příjem u člena statutárního orgánu
     * platí stejně jako u zaměstnance, takže se tu nesmí lišit nic než popisek vztahu.
     */
    public function testStatutoryBodyBelowParticipationThresholdSkipsSocialButNotHealth(): void
    {
        $employeeId = $this->employee(
            creditClaimed: false, declarationSigned: false, employmentType: 'statutory_body',
            taxpayerType: 'managing_partner',
        );

        $b = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 4_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        )['breakdown'];

        self::assertTrue((bool) $b['below_participation'], 'Zaměstnání malého rozsahu (§ 7).');
        self::assertSame(0, (int) $b['employee_social']);
        self::assertSame(0, (int) $b['employer_social']);
        self::assertSame(180, (int) $b['employee_health'], '4,5 % ze 4 000.');
        self::assertSame(2_484, (int) $b['health_min_topup'], 'Doplatek do minimální mzdy 22 400.');
        self::assertSame(600, (int) $b['advance_tax_withheld']);
    }

    /** NAD rozhodným příjmem se odvádí obojí — jako u kterékoli jiné odměny. */
    public function testStatutoryBodyAboveParticipationThresholdPaysBothInsurances(): void
    {
        $employeeId = $this->employee(
            creditClaimed: false, declarationSigned: false, employmentType: 'statutory_body',
            taxpayerType: 'managing_partner',
        );

        $b = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 30_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        )['breakdown'];

        self::assertFalse((bool) $b['below_participation']);
        self::assertSame(2_130, (int) $b['employee_social'], '7,1 % z 30 000.');
        self::assertSame(1_350, (int) $b['employee_health'], '4,5 % z 30 000.');
        self::assertSame(7_440, (int) $b['employer_social']);
        self::assertSame(4_500, (int) $b['advance_tax_withheld']);
    }

    /**
     * Kontace se řídí `taxpayer_type`, ne typem vztahu — jednatel účtuje 522/366
     * i s novou hodnotou v ENUMu.
     */
    public function testStatutoryBodyKeepsPostingDrivenByTaxpayerType(): void
    {
        $employeeId = $this->employee(
            creditClaimed: false, declarationSigned: false, employmentType: 'statutory_body',
            taxpayerType: 'managing_partner',
        );

        $res = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 30_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );
        // assertArrayHasKey, ne assertContains nad array_keys(): PHP z číselného
        // řetězcového klíče udělá int a striktní porovnání s '522' by neprošlo.
        $sums = $this->accountSums((int) $res['journal_entry_id']);

        self::assertArrayHasKey('522', $sums);
        self::assertArrayHasKey('366', $sums);
        self::assertArrayNotHasKey('521', $sums);
    }

    /** Hlavní pracovní poměr srážkovou daň nepoužívá ani pod limitem. */
    public function testHppIsUnaffectedByWithholding(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: false, employmentType: 'hpp');

        $r = $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 8_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        self::assertGreaterThan(0, (int) $r['breakdown']['employee_deductions']);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function employee(
        bool $creditClaimed,
        bool $declarationSigned,
        string $employmentType = 'hpp',
        string $taxpayerType = 'employee',
        ?int $monthlyGross = null,
        bool $autoPost = false,
    ): int {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, employment_type,
                 tax_declaration_signed, tax_credit_taxpayer, child_count,
                 monthly_gross, auto_post, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 1)'
        )->execute([
            $this->supplierId,
            'Testovací zaměstnanec',
            $taxpayerType,
            $employmentType,
            $declarationSigned ? 1 : 0,
            $creditClaimed ? 1 : 0,
            $monthlyGross,
            $autoPost ? 1 : 0,
        ]);

        return (int) $pdo->lastInsertId();
    }
    /**
     * Zaúčtování měsíce, který už zaevidovaný JE, částku NAHRADÍ — nepřičte.
     *
     * U dohody o provedení práce na tom záleží věcně: § 6 odst. 4 ZDP testuje ÚHRN
     * odměn od téhož plátce za kalendářní měsíc. Dvě dohody po 8 000 Kč jsou 16 000 Kč
     * a srážková daň se neuplatní, ačkoli ani jedna sama limit nepřekročí. Systém drží
     * jeden mzdový záznam na měsíc, takže úhrn musí zadat uživatel — a musí se o tom
     * dozvědět dřív, než první částku přepíše.
     */
    public function testPostingAnAlreadyRecordedMonthWarnsThatItReplaces(): void
    {
        $employeeId = $this->employee(creditClaimed: false, declarationSigned: false, employmentType: 'dpp');
        $this->payroll->post(
            $this->supplierId, self::YEAR, self::MONTH, 8_000.0, 'employee',
            ['user_id' => $this->userId], $employeeId,
        );

        $same = $this->payroll->preview(
            self::YEAR, self::MONTH, 8_000.0, 'employee', false, 0, null, $this->supplierId, $employeeId,
        );

        self::assertEqualsWithDelta(8_000.0, (float) $same['replaces_gross'], 0.01);
        // Varování o limitu DPP tu je vždy; jde o to, že se NEobjeví upozornění na přepis.
        self::assertStringNotContainsString('NAHRADÍ', implode("
", $same['warnings']),
            'Táž částka není přepis, na který je třeba upozornit.');

        // Druhá dohoda zadaná zvlášť by první NAHRADILA — na to se musí upozornit.
        $second = $this->payroll->preview(
            self::YEAR, self::MONTH, 9_000.0, 'employee', false, 0, null, $this->supplierId, $employeeId,
        );

        self::assertNotSame([], $second['warnings']);
        self::assertStringContainsString('NAHRADÍ', implode("\n", $second['warnings']));
    }
}
