<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\TaxPeriodShape;
use MyInvoice\Service\Tax\Return\UnsupportedCaseDetector;
use PHPUnit\Framework\TestCase;

/**
 * P-1 (private/DANE-PLAN.md) — každý vědomě nepodporovaný případ musí být VIDĚT.
 * Dřív prošly všechny tiše: přiznání se stavělo natvrdo jako typ poplatníka 1,
 * typ přiznání A a účetní vyhláška 500/2002 Sb.
 *
 * Ke každému řádku tabulky P-1 je tu test, který ověřuje, že nález vznikne a s jakou
 * závažností. Všechna data v testu jsou vymyšlená.
 */
final class UnsupportedCaseDetectorTest extends TestCase
{
    /** Běžná s.r.o. — sídlo v ČR, kalendářní rok, žádné příznaky. */
    private function ordinaryPo(array $overrides = []): array
    {
        return $overrides + [
            'taxpayer_type' => 'po',
            'cz_nace_code' => '62020',
            'country_iso2' => 'CZ',
            'epo_taxpayer_code' => null,
            'tax_entity_status' => 'normal',
            'tax_entity_status_date' => null,
            'tax_accounting_decree' => '500',
            'tax_investment_incentive' => 0,
            'tax_atad_cfc' => 0,
            'tax_public_benefit' => 0,
            'tax_cooperating_person' => 0,
            'tax_foreign_income_credit' => 0,
        ];
    }

    private function ordinaryFo(array $overrides = []): array
    {
        return $overrides + $this->ordinaryPo(['taxpayer_type' => 'fo', 'cz_nace_code' => '620200']);
    }

    /** @return array<string,mixed> */
    private function calendarPeriod(int $year = 2025): array
    {
        return ['period' => ['starts_on' => sprintf('%04d-01-01', $year), 'ends_on' => sprintf('%04d-12-31', $year)]];
    }

    /** @param list<array<string,mixed>> $findings */
    private function keys(array $findings): array
    {
        return array_column($findings, 'key');
    }

    /** @param list<array{key:string,action:string}> $findings */
    private function action(array $findings, string $key): string
    {
        return (string) (array_column($findings, 'action', 'key')[$key] ?? '');
    }

    /** @param list<array{key:string,message:string}> $findings */
    private function message(array $findings, string $key): string
    {
        return (string) (array_column($findings, 'message', 'key')[$key] ?? '');
    }

    /** @param list<array<string,mixed>> $findings */
    private function severity(array $findings, string $key): ?string
    {
        foreach ($findings as $f) {
            if ($f['key'] === $key) {
                return $f['severity'];
            }
        }

        return null;
    }

    /** @param list<array<string,mixed>> $findings */
    private function blockers(array $findings): array
    {
        return array_values(array_filter(
            $findings,
            static fn (array $f): bool => $f['severity'] === 'blocker',
        ));
    }

    // ── Kontrolní vzorek: běžná firma nesmí mít nález ────────────────────

    /** Bez tohohle testu by šlo kontrolu „splnit" tím, že hlásí nález každé firmě. */
    public function testOrdinaryLimitedCompanyHasNoBlockingFindings(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier($this->ordinaryPo(), 'po', $this->calendarPeriod());
        self::assertSame([], $this->blockers($findings), 'Běžná s.r.o. nesmí mít blokující nález.');
    }

    /** Totéž pro OSVČ v daňové evidenci. */
    public function testOrdinarySoleTraderHasNoBlockingFindings(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryFo(),
            'fo',
            ['accounting_mode' => 'tax_evidence', 'closing' => ['status' => 'final', 'unsupported_cases' => []]],
        );
        self::assertSame([], $this->blockers($findings));
    }

    /** Výslovně potvrzený typ 1 nesmí nic rozsvítit — jinak by účetní neměla jak nález zavřít. */
    public function testExplicitlyConfirmedOrdinaryTaxpayerTypeIsClean(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['epo_taxpayer_code' => '1']),
            'po',
            $this->calendarPeriod(),
        );
        self::assertSame([], $findings);
    }

    // ── Typ poplatníka (typ_popldpp) ──────────────────────────────────────────

    /** Každý kód číselníku mimo „1" aplikace neumí, ale umožní pokračovat s varováním. */
    public function testEveryNonDefaultTaxpayerTypeWarns(): void
    {
        foreach (['0', '2', '3', '4', '5', '6', '7', '8', '9'] as $code) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['epo_taxpayer_code' => $code]),
                'po',
                $this->calendarPeriod(),
            );
            self::assertContains('taxpayer_type_unsupported', $this->keys($findings), "typ poplatníka $code");
            self::assertSame(
                UnsupportedCaseDetector::SEVERITY_WARNING,
                $this->severity($findings, 'taxpayer_type_unsupported'),
            );
        }
    }

    /** Hodnota mimo číselník (EPO ji odmítne kritickou kontrolou). */
    public function testTaxpayerTypeOutsideCodebookWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['epo_taxpayer_code' => 'X']),
            'po',
            $this->calendarPeriod(),
        );
        self::assertContains('taxpayer_type_invalid', $this->keys($findings));
        self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'taxpayer_type_invalid'));
    }

    // ── Investiční fond, penzijní společnost, zdravotní pojišťovna, banka ─────

    /** Podezření z dat (NACE finančního sektoru) při nepotvrzeném typu poplatníka vyvolá varování. */
    public function testFinancialSectorNaceWithUndeclaredTaxpayerTypeWarns(): void
    {
        foreach (['64190', '64300', '65110', '65300', '66300'] as $nace) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['cz_nace_code' => $nace]),
                'po',
                $this->calendarPeriod(),
            );
            self::assertContains('taxpayer_type_undeclared', $this->keys($findings), "NACE $nace");
            self::assertSame(
                UnsupportedCaseDetector::SEVERITY_WARNING,
                $this->severity($findings, 'taxpayer_type_undeclared'),
            );
        }
    }

    /** Po výslovném potvrzení typu 1 zbyde jen varování — nález musí jít zavřít. */
    public function testFinancialSectorNaceWithConfirmedOrdinaryTypeWarnsOnly(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['cz_nace_code' => '64190', 'epo_taxpayer_code' => '1']),
            'po',
            $this->calendarPeriod(),
        );
        self::assertSame([], $this->blockers($findings));
        self::assertContains('financial_sector_nace', $this->keys($findings));
    }

    /** Holdingy a leasing účtují podle vyhlášky 500 — nesmí spadnout do falešně pozitivních. */
    public function testOrdinaryFinanceAdjacentNaceIsNotFlagged(): void
    {
        foreach (['64200', '64910', '64920', '66190'] as $nace) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['cz_nace_code' => $nace]),
                'po',
                $this->calendarPeriod(),
            );
            self::assertSame([], $findings, "NACE $nace nesmí vyvolat nález.");
        }
    }

    /** Účetní vyhláška 501/502/503 — mimo rámec 504 aplikace umí jen 500 a do přiznání píše uv_vyhl=500. */
    public function testForeignAccountingDecreeWarns(): void
    {
        foreach (['501', '502', '503', '504', '325', '410'] as $decree) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['tax_accounting_decree' => $decree]),
                'po',
                $this->calendarPeriod(),
            );
            self::assertContains('accounting_decree_unsupported', $this->keys($findings), "vyhláška $decree");
            self::assertSame(
                UnsupportedCaseDetector::SEVERITY_WARNING,
                $this->severity($findings, 'accounting_decree_unsupported'),
            );
            self::assertStringContainsString('s účetním rámcem 504', $this->message($findings, 'accounting_decree_unsupported'));
            $action = $this->action($findings, 'accounting_decree_unsupported');
            self::assertStringContainsString('Nastavení → Daně a účetnictví → Účetní vyhláška závěrky', $action);
        }
    }

    // ── Veřejně prospěšný poplatník (§ 17a) ───────────────────────────────────

    public function testPublicBenefitTaxpayerWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['tax_public_benefit' => 1]),
            'po',
            $this->calendarPeriod(),
        );
        self::assertContains('public_benefit', $this->keys($findings));
        self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'public_benefit'));
        self::assertStringContainsString('umí v podvojném účetnictví s účetním rámcem 504', $this->message($findings, 'public_benefit'));
        self::assertStringContainsString('Vztahuje-li se na vás vyhláška č. 504/2002 Sb.', $this->action($findings, 'public_benefit'));
        self::assertStringContainsString('převodem rámce', $this->action($findings, 'public_benefit'));
    }

    /** Vypnutý příznak není tichý předpoklad — NACE organizací sdružujících osoby varuje. */
    public function testPublicBenefitSuspicionFromNaceWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['cz_nace_code' => '94991']),
            'po',
            $this->calendarPeriod(),
        );
        self::assertContains('public_benefit_suspected', $this->keys($findings));
        self::assertSame(
            UnsupportedCaseDetector::SEVERITY_WARNING,
            $this->severity($findings, 'public_benefit_suspected'),
        );
    }

    // ── Likvidace, insolvence, fúze (typ_dapdpp) ──────────────────────────────

    public function testLaterEntityStatusDoesNotBlockEarlierReturn(): void
    {
        foreach (['liquidation', 'insolvency', 'transformation'] as $status) {
            foreach (['po', 'fo'] as $type) {
                $findings = UnsupportedCaseDetector::detectForSupplier(
                    $this->ordinaryPo(['tax_entity_status' => $status, 'tax_entity_status_date' => '2026-01-01']),
                    $type,
                    $type === 'po' ? $this->calendarPeriod() : ['year' => 2025, 'accounting_mode' => 'tax_evidence'],
                );
                self::assertNotContains('entity_status_unsupported', $this->keys($findings), "$status / $type");
            }
        }
    }

    public function testEntityStatusAtPeriodEndAndUnknownDatesStillBlock(): void
    {
        foreach (['2025-12-31', '2025-01-01', '', '2026-02-30'] as $date) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['tax_entity_status' => 'liquidation', 'tax_entity_status_date' => $date]),
                'po',
                $this->calendarPeriod(),
            );
            self::assertContains('entity_status_unsupported', $this->keys($findings), $date);
        }
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['tax_entity_status' => 'liquidation', 'tax_entity_status_date' => '2026-01-01']),
            'po',
        );
        self::assertContains('entity_status_unsupported', $this->keys($findings));
    }

    public function testEntityStatusWarnsBothReturnTypes(): void
    {
        foreach (['liquidation', 'insolvency', 'transformation'] as $status) {
            foreach (['po', 'fo'] as $type) {
                $supplier = $this->ordinaryPo(['tax_entity_status' => $status, 'tax_entity_status_date' => '2025-04-01']);
                $findings = UnsupportedCaseDetector::detectForSupplier(
                    $supplier,
                    $type,
                    $type === 'po' ? $this->calendarPeriod() : ['accounting_mode' => 'tax_evidence'],
                );
                self::assertContains('entity_status_unsupported', $this->keys($findings), "$status / $type");
                self::assertSame(
                    UnsupportedCaseDetector::SEVERITY_WARNING,
                    $this->severity($findings, 'entity_status_unsupported'),
                );
            }
        }
    }

    /** Hláška musí účetní říct, jaký typ přiznání úřad čeká — ne jen „nepodporujeme". */
    public function testLiquidationMessageNamesExpectedReturnTypes(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['tax_entity_status' => 'liquidation', 'tax_entity_status_date' => '2025-04-01']),
            'po',
            $this->calendarPeriod(),
        );
        $message = '';
        foreach ($findings as $f) {
            if ($f['key'] === 'entity_status_unsupported') {
                $message = $f['message'];
            }
        }
        self::assertStringContainsString('B (', $message);
        self::assertStringContainsString('C (', $message);
        self::assertStringContainsString('2025-04-01', $message);
    }

    /** DPFO typy přiznání z číselníku DPPO nemá; insolvenci rozlišují kódy na ř. 04. */
    public function testSoleTraderStatusDoesNotUseCorporateReturnTypes(): void
    {
        foreach (['liquidation', 'insolvency', 'transformation'] as $status) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['tax_entity_status' => $status, 'tax_entity_status_date' => '2025-04-01']),
                'fo',
                ['year' => 2025, 'accounting_mode' => 'tax_evidence'],
            );
            $message = $this->message($findings, 'entity_status_unsupported');
            self::assertStringContainsString('2025-04-01', $message, $status);
            self::assertStringContainsString('za celý kalendářní rok', $message, $status);
            self::assertStringNotContainsString('typ přiznání', $message, $status);
            self::assertStringNotContainsString('typ A', $message, $status);
            $action = $this->action($findings, 'entity_status_unsupported');
            if ($status === 'insolvency') {
                self::assertStringContainsString('Přiznání za rok před úpadkem', $message);
                self::assertStringContainsString('v průběhu insolvence zachované (§ 244 odst. 2)', $message);
                self::assertStringContainsString('přiznání za zbytek roku úpadku ověřte u finančního úřadu', $action);
                self::assertStringContainsString('Kód G doplňte v portálu EPO u přiznání za rok před úpadkem', $action);
                self::assertStringContainsString('vraťte v nastavení firmy stav „běžný"', $action);
                self::assertStringContainsString('elektronický formulář podat nejde', $action);
            } else {
                self::assertStringContainsString('pro právnické osoby', $message, $status);
                self::assertStringNotContainsString('EPO', $action, $status);
                self::assertStringContainsString('ř. 04 kód O', $action, $status);
            }
        }
    }

    // ── ATAD / CFC a investiční pobídky ───────────────────────────────────────

    public function testAtadCfcWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['tax_atad_cfc' => 1]),
            'po',
            $this->calendarPeriod(),
        );
        self::assertContains('atad_cfc', $this->keys($findings));
        self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'atad_cfc'));
    }

    public function testInvestmentIncentiveWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['tax_investment_incentive' => 1]),
            'po',
            $this->calendarPeriod(),
        );
        self::assertContains('investment_incentive', $this->keys($findings));
        self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'investment_incentive'));
        $text = $this->message($findings, 'investment_incentive');
        self::assertStringContainsString('podle nastavení firmy', $text, 'Zadaný typ 0, 8 nebo 9 do XML jde.');
        self::assertStringNotContainsString('typ poplatníka 1 místo', $text);
    }

    // ── Sídlo mimo ČR (DPPO i DPFO) ───────────────────────────────────────────

    public function testForeignSeatWarnsForBothReturnTypes(): void
    {
        foreach (['po', 'fo'] as $type) {
            $findings = UnsupportedCaseDetector::detectForSupplier(
                $this->ordinaryPo(['country_iso2' => 'SK']),
                $type,
                $type === 'po' ? $this->calendarPeriod() : ['accounting_mode' => 'tax_evidence'],
            );
            self::assertContains('foreign_seat', $this->keys($findings), "typ $type");
            self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'foreign_seat'));
        }
    }

    public function testForeignSeatWarningIsSilentForCzechSeat(): void
    {
        self::assertNull(UnsupportedCaseDetector::foreignSeatWarning('CZ'));
        self::assertNull(UnsupportedCaseDetector::foreignSeatWarning(''));
        self::assertNotNull(UnsupportedCaseDetector::foreignSeatWarning('de'));
    }

    // ── Hospodářský rok / zkrácené a atypické období ──────────────────────────

    /** Tichá díra P-1: atypické zkrácené období spadlo na „A" bez jediného slova. */
    public function testAtypicalShortPeriodWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(),
            'po',
            ['period' => ['starts_on' => '2025-01-01', 'ends_on' => '2025-06-30']],
        );
        self::assertContains('tax_period_atypical', $this->keys($findings));
        self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'tax_period_atypical'));
    }

    /** Období delší než dvanáct měsíců — typ přiznání A ho popsat nesmí. */
    public function testOverlongPeriodWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(),
            'po',
            ['period' => ['starts_on' => '2024-10-01', 'ends_on' => '2025-12-31']],
        );
        self::assertContains('tax_period_atypical', $this->keys($findings));
    }

    /** Prodloužené první období (§ 3 odst. 2 ZoÚ) je řádné „A" s typem zdaňovacího období „D". */
    public function testProlongedFirstPeriodIsNotAtypical(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(),
            'po',
            ['period' => ['starts_on' => '2026-11-10', 'ends_on' => '2027-12-31', 'is_first' => true]],
        );
        self::assertSame(['return_type_undecided', 'tax_period_prolonged_first'], $this->keys($findings));
        self::assertStringContainsString('pole Typ přiznání', $this->action($findings, 'tax_period_prolonged_first'));
        $founded = UnsupportedCaseDetector::detectForSupplier($this->ordinaryPo(), 'po', [
            'period' => ['starts_on' => '2026-11-10', 'ends_on' => '2027-12-31', 'is_first' => true], 'return_type' => self::returnType('M', 'founded'),
        ]);
        self::assertSame(['tax_period_prolonged_first'], $this->keys($founded));
        self::assertStringContainsString('typem přiznání „M"', $this->message($founded, 'tax_period_prolonged_first'));
        self::assertSame('D', TaxPeriodShape::typZo(TaxPeriodShape::classify('2026-11-10', '2027-12-31')));
        self::assertSame(2026, TaxPeriodShape::constantsYear(['starts_on' => '2026-11-10', 'ends_on' => '2027-12-31'], 2027));
        self::assertSame(2027, TaxPeriodShape::constantsYear(null, 2027));
        // Sazba je účinná k prvnímu dni období (§ 21 odst. 7 ZDP), označení roku nerozhoduje.
        self::assertSame(2048, TaxPeriodShape::constantsYear(['starts_on' => '2048-07-01', 'ends_on' => '2049-06-30'], 2049));
        self::assertSame(2026, TaxPeriodShape::constantsYear(['starts_on' => '2026-03-10', 'ends_on' => '2026-12-31'], 2026));
        self::assertSame(2024, TaxPeriodShape::constantsYear(['starts_on' => '2024-03-01', 'ends_on' => '2024-07-31'], 2023));

        // Delší než patnáct měsíců prodloužené první období být nemůže.
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(),
            'po',
            ['period' => ['starts_on' => '2026-09-01', 'ends_on' => '2027-12-31', 'is_first' => true]],
        );
        self::assertContains('tax_period_atypical', $this->keys($findings));
    }

    public function testFiscalYearWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(),
            'po',
            ['period' => ['starts_on' => '2025-04-01', 'ends_on' => '2026-03-31']],
        );
        self::assertContains('tax_period_fiscal_year', $this->keys($findings));
        self::assertSame(
            UnsupportedCaseDetector::SEVERITY_WARNING,
            $this->severity($findings, 'tax_period_fiscal_year'),
        );
    }

    public function testMissingPeriodWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier($this->ordinaryPo(), 'po', []);
        self::assertContains('tax_period_missing', $this->keys($findings));
    }

    /** První období v aplikaci: bez známého vzniku se aplikace ptá na typ přiznání, rozhodnutý případ je čistý. */
    public function testShortFirstCalendarYearAsksOnlyUntilDecided(): void
    {
        $podklady = ['period' => ['starts_on' => '2025-03-15', 'ends_on' => '2025-12-31', 'is_first' => true]];
        self::assertSame(['return_type_undecided'], $this->keys(UnsupportedCaseDetector::detectForSupplier($this->ordinaryPo(), 'po', $podklady)));
        foreach ([self::returnType('M', 'founded'), self::returnType('M', 'input'), self::returnType('A', 'input'), self::returnType('L', 'input')] as $type) {
            self::assertSame([], UnsupportedCaseDetector::detectForSupplier($this->ordinaryPo(), 'po', $podklady + ['return_type' => $type]));
        }
    }

    /** @return array{code:string,source:string,first_period:bool,founded_on:?string,needs_choice:bool} */
    private static function returnType(string $code, string $source): array
    {
        return ['code' => $code, 'source' => $source, 'first_period' => true, 'founded_on' => null, 'needs_choice' => false];
    }

    /**
     * Tentýž tvar období, ale poplatník už dřív účtoval — jde tedy o přechod
     * z hospodářského roku na kalendářní, který chce jiný typ přiznání (§ 21a, § 38ma).
     * Rozhodnutí je na uživateli (pole Typ přiznání).
     */
    public function testShortCalendarYearAfterEarlierPeriodWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(),
            'po',
            ['period' => ['starts_on' => '2025-04-01', 'ends_on' => '2025-12-31', 'is_first' => false]],
        );
        self::assertContains('tax_period_short_calendar', $this->keys($findings));
        $text = $this->message($findings, 'tax_period_short_calendar');
        self::assertStringContainsString('„M" za období od vzniku poplatníka', $text);
        self::assertStringContainsString('„L" za období předcházející změně zdaňovacího období', $text);
        self::assertStringNotContainsString('To sedí', $text);
        self::assertStringContainsString('vyberte Typ přiznání', $this->action($findings, 'tax_period_short_calendar'));
        self::assertSame(['warning'], array_values(array_unique(array_column($findings, 'severity'))));
    }

    // ── Fotovoltaika § 30b / § 24 odst. 2 písm. v) ────────────────────────────

    public function testPhotovoltaicNaceWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo(['cz_nace_code' => '35110']),
            'po',
            $this->calendarPeriod(),
        );
        self::assertContains('photovoltaic_30b', $this->keys($findings));
        self::assertSame(UnsupportedCaseDetector::SEVERITY_WARNING, $this->severity($findings, 'photovoltaic_30b'));
        $text = $this->message($findings, 'photovoltaic_30b');
        self::assertStringContainsString('příznak fotovoltaiky', $text, 'Ř. 9 plní karta s příznakem § 30b.');
        self::assertStringContainsString('nehmotný majetek pořízený od roku 2021', $text);
        self::assertStringNotContainsString('zůstanou prázdné', $text);
        self::assertStringContainsString('Zkontrolujte příznak fotovoltaiky na kartách majetku', $this->action($findings, 'photovoltaic_30b'));
    }

    // ── DPFO ──────────────────────────────────────────────────────────────────

    /**
     * FO v podvojném účetnictví: účetní výkazy (VetaUA/UB/UD) přiznání nese
     * ({@see \MyInvoice\Service\Tax\Return\StatementAppendixBuilder}), nepodporovaný případ to není.
     */
    public function testFoInDoubleEntryBookkeepingIsSupported(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryFo(),
            'fo',
            ['accounting_mode' => 'double_entry'],
        );
        self::assertNotContains('fo_double_entry_statements', $this->keys($findings));
    }

    public function testCooperatingPersonWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryFo(['tax_cooperating_person' => 1]),
            'fo',
            ['accounting_mode' => 'tax_evidence'],
        );
        self::assertContains('cooperating_person_13', $this->keys($findings));
        self::assertSame(
            UnsupportedCaseDetector::SEVERITY_WARNING,
            $this->severity($findings, 'cooperating_person_13'),
        );
    }

    public function testForeignIncomeCreditWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryFo(['tax_foreign_income_credit' => 1]),
            'fo',
            ['accounting_mode' => 'tax_evidence'],
        );
        self::assertContains('foreign_income_credit_38f', $this->keys($findings));
        self::assertSame(
            UnsupportedCaseDetector::SEVERITY_WARNING,
            $this->severity($findings, 'foreign_income_credit_38f'),
        );
    }

    /** Vypnutý příznak + samostatný základ § 16a = podezření z dat, musí varovat. */
    public function testForeignIncomeSuspicionFromSeparateBaseWarns(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryFo(),
            'fo',
            ['accounting_mode' => 'tax_evidence'],
            [],
            ['s16a_separate_base' => 40000],
        );
        self::assertContains('foreign_income_suspected', $this->keys($findings));
        self::assertSame(
            UnsupportedCaseDetector::SEVERITY_WARNING,
            $this->severity($findings, 'foreign_income_suspected'),
        );
    }

    /** Ruční `unsupported_cases` z roční uzávěrky se slévá do stejného seznamu. */
    public function testManualUnsupportedCasesFromAnnualClosingWarn(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryFo(),
            'fo',
            [
                'accounting_mode' => 'tax_evidence',
                'closing' => [
                    'status' => 'final',
                    'unsupported_cases' => [['label' => 'Vymyšlená situace k ručnímu dopočtu']],
                ],
            ],
        );
        self::assertContains('manual_unsupported_cases', $this->keys($findings));
        self::assertSame(
            UnsupportedCaseDetector::SEVERITY_WARNING,
            $this->severity($findings, 'manual_unsupported_cases'),
        );
        $message = '';
        foreach ($findings as $f) {
            if ($f['key'] === 'manual_unsupported_cases') {
                $message = $f['message'];
            }
        }
        self::assertStringContainsString('Vymyšlená situace k ručnímu dopočtu', $message);
    }

    /** Nález musí účetní říct, co má udělat — prázdný `action` je k ničemu. */
    public function testEveryFindingCarriesActionableInstruction(): void
    {
        $findings = UnsupportedCaseDetector::detectForSupplier(
            $this->ordinaryPo([
                'epo_taxpayer_code' => '4',
                'tax_entity_status' => 'liquidation',
                'tax_atad_cfc' => 1,
                'tax_investment_incentive' => 1,
                'tax_public_benefit' => 1,
                'country_iso2' => 'AT',
                'tax_accounting_decree' => '501',
            ]),
            'po',
            ['period' => ['starts_on' => '2025-01-01', 'ends_on' => '2025-05-31']],
        );
        self::assertGreaterThanOrEqual(6, count($findings));
        foreach ($findings as $f) {
            self::assertNotSame('', trim($f['message']), $f['key']);
            self::assertNotSame('', trim($f['action']), $f['key']);
            self::assertContains(
                $f['severity'],
                [UnsupportedCaseDetector::SEVERITY_WARNING],
            );
        }
    }
}
