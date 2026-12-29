<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Posting;

use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\Payroll\PayrollPostingReconciliationRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryResultRepository;
use MyInvoice\Service\Payroll\ControlTotals\PayrollControlTotalsService;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Service\Payroll\Travel\BusinessTripMaterializer;

/**
 * MZ-18-W07 — odvozený read model, nic nemění. Pro dané období porovná tři
 * nezávislé zdroje pravdy:
 *  - schválenou mzdovou revizi (kontrolní součty {@see PayrollControlTotalsService},
 *    MZ-13-W06 — znovupoužité, ne přepočítané);
 *  - skutečně zaúčtovaný deník (`journal_entries`/`journal_entry_lines`,
 *    source_type='payroll'), napříč VŠEMI revizemi běhu (oprava účtuje jen
 *    rozdíl, takže teprve součet odpovídá aktuální mzdě);
 *  - platební závazky a jejich vypořádání z MZ-17.
 *
 * Kategorie kopírují kontační matici `private/Mzdy/04-UCETNI-MUSTEK.md`:
 * hrubé mzdy (521/522/523), zákonné náklady zaměstnavatele (524), sociální +
 * zdravotní pojištění (336), daň (342), ostatní srážky a exekuce (obě pod
 * prefixem 379, od Ú-14 na vlastních analytikách 379.100/379.200, u starších
 * firem dál na společné 379 a rozlišené jen analytickou dimenzí
 * MZ-SR-/MZ-EX-) a čistá mzda (331/366).
 * K nim přibylo povinné spoření u rizikové práce (527), zápočet čisté mzdy na
 * účet společníka (365) a tři INFORMATIVNÍ řádky, které se záměrně s ničím
 * neporovnávají: nepeněžní plnění bez účetního dopadu, pohledávka za správcem
 * daně z převisu bonusů (§ 35d odst. 5) a závazky placené mimo mzdový můstek.
 *
 * POROVNÁVAJÍ SE TŘI OSY, ne dvě: mzda ↔ deník, mzda ↔ závazky a nově
 * i deník ↔ závazky. První dvě samy o sobě propustily stav, kdy se zůstatek
 * účtu rozešel se skutečně vzniklým závazkem, aniž by to kterákoli z nich
 * ukázala.
 *
 * Období, kde se ještě neúčtovalo (daňová evidence nebo neuzavřený/neschválený
 * měsíc), NENÍ rozdíl — vrací se stav bez kategorií a s vysvětlujícím stavem.
 */
final class PayrollPostingReconciliationService
{
    /**
     * Sloupce, které kategorie vůbec MÁ. Chybějící sloupec je `null`, ne nula —
     * „tuhle stranu neznáme" je něco jiného než „na téhle straně je nula".
     *
     * @var list<string>
     */
    private const ALL_COLUMNS = ['payroll', 'journal', 'payments'];

    /**
     * @var array<string,array{
     *   prefixes:list<string>,
     *   dimension:?string,
     *   nature:'expense'|'liability',
     *   informational?:bool,
     *   columns?:list<string>
     * }>
     */
    private const CATEGORIES = [
        'gross_wages' => [
            'prefixes' => PayrollPostingAccountPolicy::GROSS_WAGE_PREFIXES,
            'dimension' => null,
            'nature' => 'expense',
        ],
        'employer_contributions' => [
            'prefixes' => PayrollPostingAccountPolicy::EMPLOYER_CONTRIBUTION_PREFIXES,
            'dimension' => null,
            'nature' => 'expense',
        ],
        'social_health_insurance' => [
            'prefixes' => PayrollPostingAccountPolicy::SOCIAL_HEALTH_INSURANCE_PREFIXES,
            'dimension' => null,
            'nature' => 'liability',
        ],
        /*
         * Daň ze závislé činnosti — zálohová I srážková, dohromady.
         *
         * Od Ú-13 mají obě daně vlastní účet (342.100 / 342.200), takže se
         * jejich SALDO dá konečně dohledat odděleně. Kategorie zůstává jedna
         * a je to záměr: páruje se přes LEFT(account_code, 3), takže obě
         * analytiky spadnou pod 342 a firma, která rozpad nemá (všechny
         * založené před Ú-13), vidí přesně totéž číslo jako dřív. Dělit
         * kategorii podle účtu nejde — který účet je která daň, ví teprve
         * kontace té které firmy, a u zaúčtované revize navíc kontace
         * ZMRAZENÁ ve snapshotu, ne ta dnešní.
         */
        'income_tax' => [
            'prefixes' => PayrollPostingAccountPolicy::INCOME_TAX_PREFIXES,
            'dimension' => null,
            'nature' => 'liability',
        ],
        'other_deductions' => [
            'prefixes' => PayrollPostingAccountPolicy::OTHER_DEDUCTION_PREFIXES,
            'dimension' => 'deduction',
            'nature' => 'liability',
        ],
        'enforcement' => [
            'prefixes' => PayrollPostingAccountPolicy::OTHER_DEDUCTION_PREFIXES,
            'dimension' => 'enforcement',
            'nature' => 'liability',
        ],
        'net_wage' => [
            'prefixes' => PayrollPostingAccountPolicy::NET_WAGE_PREFIXES,
            'dimension' => null,
            'nature' => 'liability',
        ],
        /*
         * Povinný příspěvek na spoření u rizikové práce (z. č. 324/2025 Sb.).
         * Sleduje se NÁKLADOVÁ strana (527). Závazková strana se od Ú-14 sice
         * dá oddělit (379.300), ale JEN u firmy, která rozpad má: starší firma
         * účtuje příspěvek dál na společnou 379 a rozlišit ho tam nejde —
         * analytickou dimenzi `MZ-SR-`/`MZ-EX-` příspěvek nemá, protože patří
         * zaměstnavateli, ne zaměstnanci. Kategorie proto zůstává na 527, kde
         * je porovnání platné pro všechny firmy stejně.
         *
         * POZOR: 527 je běžný účet zákonných sociálních nákladů. Firma, která
         * si na 527 zaúčtuje i jinou mzdovou složku vlastní předkontací, uvidí
         * v této kategorii rozdíl — řešením je analytika (527.100 pro spoření),
         * ne vypnutí kontroly. Je to odvozený read model, na samotné účtování
         * to nemá vliv.
         */
        'risky_savings' => [
            'prefixes' => PayrollPostingAccountPolicy::RISKY_SAVINGS_PREFIXES,
            'dimension' => null,
            'nature' => 'expense',
        ],
        /*
         * INFORMATIVNÍ řádek, ne porovnání. Nepeněžní plnění bez vlastní
         * předkontace (1 % vstupní ceny vozidla podle § 6 odst. 6 ZDP,
         * hodnota přechodného ubytování …) se ZÁMĚRNĚ neúčtuje — náklad je
         * v knihách už ze zdrojového dokladu, viz
         * {@see PayrollPostingLineBuilder::isAccountingNeutral()}. Číslo se
         * proto ukazuje, ale nemá deníkovou ani platební stranu, takže z něj
         * nikdy nevznikne rozdíl.
         */
        'non_monetary_neutral' => [
            'prefixes' => [],
            'dimension' => null,
            'nature' => 'expense',
            'informational' => true,
            'columns' => ['payroll'],
        ],
        /*
         * Zápočet čisté mzdy na účet společníka (331/366 MD / 365 D).
         *
         * Mzdová strana ho počítá {@see PayrollPartnerSettlementResolver} ze
         * zmrazených výplatních pravidel, deník ho drží na 365. Je to plnohodnotné
         * POROVNÁNÍ, ne informativní řádek: zápočet se účtuje, takže se dá ověřit.
         * Platební strana ho ale mít nesmí — zápočtem se nic nevyplácí (viz
         * PayrollNetWageLiabilityMaterializer), proto sloupec plateb chybí.
         *
         * Kategorie `net_wage` má tutéž částku ODEČTENOU: deník i platby jsou
         * o zápočet nižší než kontrolní součet čisté mzdy MZ-13, který o způsobu
         * vypořádání nic neví. Bez toho měla firma se zápočtem trvalý rozdíl.
         */
        'partner_settlement' => [
            'prefixes' => PayrollPostingAccountPolicy::PARTNER_SETTLEMENT_PREFIXES,
            'dimension' => null,
            'nature' => 'liability',
            'columns' => ['payroll', 'journal'],
        ],
        /*
         * Pohledávka za správcem daně z převisu daňových bonusů nad odvodem
         * záloh (§ 35d odst. 5). NENÍ to chyba a nesmí se umlčet: kontrolní
         * součty odvod clampují nulou (zápornou zálohu nelze zaplatit), deník
         * na 342 clamp nemá. Rozdíl se proto neschovává — vykazuje se jako
         * vlastní, pojmenovaná POLOŽKA a kategorie `income_tax` už porovnává
         * čistý (clampem nedotčený) odvod, takže všechny tři sloupce mluví
         * o jednom čísle.
         */
        'tax_bonus_receivable' => [
            'prefixes' => [],
            'dimension' => null,
            'nature' => 'liability',
            'informational' => true,
            'columns' => ['payroll'],
        ],
        /*
         * Závazky, které se PLATÍ, ale ÚČTUJÍ se mimo mzdový můstek: zákonné
         * pojištění odpovědnosti zaměstnavatele (§ 205d zákoníku práce, vyhl.
         * 125/1993 Sb.) a benefity placené třetí straně. Účtují se vlastním
         * dokladem (přijatá faktura, interní doklad; pojištění odpovědnosti
         * vlastním předpisem `payroll_accident_insurance` za čtvrtletí, ne
         * zápisem revize), takže mzdová ani deníková
         * strana tu být NEMŮŽE — kdyby se doplnila kategorie s porovnáním,
         * vyrobila by trvalý falešný rozdíl. Vykazují se proto jmenovitě jako
         * NEÚČTOVANÉ; účetní tak vidí, že o nich modul ví, a nehledá je jinde.
         */
        'unposted_liabilities' => [
            'prefixes' => [],
            'dimension' => null,
            'nature' => 'liability',
            'informational' => true,
            'columns' => ['payments'],
        ],
    ];

    /**
     * Mapa kategorie → druhy platebních závazků.
     *
     * Musí pokrýt VŠECHNY druhy, které umí vzniknout (viz
     * PayrollRunPaymentSettlementService::KIND_LABELS), jinak zaplacený závazek
     * z obrazovky beze stopy zmizí. `statutory_insurance`, `benefit` a `other`
     * se ale v můstku NEÚČTUJÍ, takže patří do informativní kategorie
     * `unposted_liabilities`, ne mezi porovnávané.
     *
     * @var array<string,list<string>>
     */
    private const PAYMENT_LIABILITY_KINDS = [
        'social_health_insurance' => ['social_insurance', 'health_insurance'],
        'income_tax' => ['advance_tax', 'withholding_tax'],
        'other_deductions' => ['deduction'],
        'enforcement' => ['enforcement', 'insolvency'],
        'net_wage' => ['net_wage'],
        'risky_savings' => ['risky_savings'],
        'unposted_liabilities' => ['statutory_insurance', 'benefit', 'other'],
    ];

    public function __construct(
        private readonly PayrollPostingReconciliationRepository $repository,
        private readonly PayrollControlTotalsService $controlTotals,
        private readonly PayrollStatutoryResultRepository $statutoryResults,
        private readonly AccountingModeRepository $accountingModes,
        private readonly PayrollPartnerSettlementResolver $partnerSettlements =
            new PayrollPartnerSettlementResolver(),
    ) {}

    /** @return array<string,mixed> */
    public function forPeriod(int $supplierId, string $period): array
    {
        if ($supplierId <= 0) {
            throw new \InvalidArgumentException(
                'Firma reconciliace mzdového účtování musí být kladné číslo.',
            );
        }
        if (preg_match(
            '/^(20[0-9]{2}|21[0-9]{2})-(0[1-9]|1[0-2])$/D',
            $period,
        ) !== 1) {
            throw new \InvalidArgumentException(
                'Mzdové období musí mít tvar RRRR-MM.',
            );
        }
        $periodStart = $period . '-01';
        $year = (int) substr($period, 0, 4);
        $accountingMode = $this->accountingModes->forYear($supplierId, $year);

        $envelope = [
            // v2: přibyla třetí osa `diff_journal_payments_minor`, kategorie
            // `partner_settlement`, `tax_bonus_receivable` a
            // `unposted_liabilities`, a `payroll_minor` smí být `null`
            // (kategorie, která mzdovou stranu z podstaty nemá).
            'schema_version' => 'payroll-posting-reconciliation.v2',
            'supplier_id' => $supplierId,
            'period' => $period,
            'accounting_mode' => $accountingMode,
            'run' => null,
            'revision' => null,
            'journal_state' => 'no_revision',
            'payments_state' => 'not_materialized',
            'overall_status' => 'info',
            'categories' => [],
        ];

        $runs = $this->repository->findRuns($supplierId, $periodStart);
        $results = [];
        $employmentCounts = [];
        foreach ($runs as $run) {
            $result = $this->forRun($supplierId, $run, $envelope, $employmentCounts);
            $results[] = [
                'office_id' => $run['office_id'],
                'office_name' => $run['office_name'],
                'run' => ['id' => $run['id'], 'status' => $run['status']],
                'revision' => $result['revision'],
                'journal_state' => $result['journal_state'],
                'payments_state' => $result['payments_state'],
                'overall_status' => $result['overall_status'],
                'categories' => $result['categories'],
            ];
        }
        if (count($results) === 1) {
            return array_replace($result, ['runs' => $results, 'overlapping_employment_ids' => []]);
        }
        $envelope['runs'] = $results;
        $overlap = array_keys(array_filter($employmentCounts, static fn (int $count): bool => $count > 1));
        sort($overlap, SORT_NUMERIC);
        $envelope['overlapping_employment_ids'] = $overlap;
        if ($overlap !== []) {
            $envelope['overall_status'] = 'diff';
            return $envelope;
        }
        return $this->aggregateRuns($envelope, $results);
    }

    /**
     * @param array{id:int,office_id:?int,office_name:?string,status:string,current_revision_no:int} $run
     * @param array<string,mixed> $envelope
     * @param array<int,int> $employmentCounts
     * @return array<string,mixed>
     */
    private function forRun(int $supplierId, array $run, array $envelope, array &$employmentCounts): array
    {
        $accountingMode = $envelope['accounting_mode'];
        if ($run['current_revision_no'] <= 0) {
            return $envelope;
        }
        $envelope['run'] = [
            'id' => $run['id'],
            'status' => $run['status'],
        ];

        $revision = $this->repository->findRevisionByNo(
            $supplierId,
            $run['id'],
            $run['current_revision_no'],
        );
        if ($revision === null) {
            return $envelope;
        }
        $envelope['revision'] = [
            'id' => $revision['id'],
            'revision_no' => $run['current_revision_no'],
            'status' => $revision['status'],
        ];
        if (!in_array($revision['status'], ['approved', 'superseded'], true)) {
            // Otevřený/neschválený mzdový měsíc — legitimní „nezaúčtováno", ne rozdíl.
            return $envelope;
        }

        $controlTotals = $this->controlTotals->forApprovedRevision(
            $supplierId,
            $revision['id'],
        );
        $resultSnapshot = $this->verifiedResultSnapshot($revision);
        $inputSnapshot = $this->verifiedInputSnapshot($revision);
        $employments = [];
        foreach ($inputSnapshot['people'] ?? [] as $person) {
            foreach ($person['employments'] ?? [] as $employment) {
                $employmentId = (int) ($employment['employment']['id'] ?? 0);
                if ($employmentId > 0) {
                    $employments[$employmentId] = true;
                }
            }
        }
        foreach ($employments as $employmentId => $_included) {
            $employmentCounts[$employmentId] = ($employmentCounts[$employmentId] ?? 0) + 1;
        }
        $enforcementTotal = $this->enforcementWithheldTotal($resultSnapshot);
        // Paušál plátce mzdy (§ 270 odst. 2 o. s. ř.) se oprávněnému neposílá.
        // U revize, jejíž snapshot nese výnosový účet paušálu, ho můstek z 379
        // převede na výnos — závazek vůči oprávněným je pak sraženo MÍNUS
        // paušál, stejně jako platební strana. Starší revize zůstávají beze změny.
        $employerAccounts = $inputSnapshot['employer']['accounting_accounts'] ?? [];
        $enforcementPayable = PayrollAccountingDefaults::snapshotAllowsSplit(
            is_array($employerAccounts) ? $employerAccounts : [],
            'enforcement_fee_revenue_credit',
        )
            ? $enforcementTotal - $this->enforcementFeeTotal($resultSnapshot)
            : $enforcementTotal;
        $employerContributions = $this->employerContributions(
            $supplierId,
            $revision['id'],
        );
        $nonMonetaryNeutral = $this->neutralNonMonetaryTotal($resultSnapshot);
        $partnerSettlement = $this->partnerSettlements->totalForRevision(
            $inputSnapshot,
            $resultSnapshot,
        );

        $liabilitiesByKind = [];
        foreach ($controlTotals->liabilities as $liability) {
            $liabilitiesByKind[(string) $liability['liability_kind']] =
                (int) $liability['amount_minor'];
        }
        $taxBonusReceivable = $liabilitiesByKind['tax_bonus_receivable'] ?? 0;
        $payrollByCategory = [
            // Kontrolní součet MZ-13 je HRUBÝ příjem VČETNĚ nepeněžních
            // složek bez předkontace, deník je ale z definice nemá — jinak by
            // se náklad zaúčtoval podruhé. Porovnává se proto ÚČTOVATELNÁ
            // hrubá mzda; vyloučená částka nemizí, vykazuje ji informativní
            // kategorie `non_monetary_neutral`.
            //
            // Odpočet zálohy na pracovní cestu je v kontrolním součtu záporná
            // složka, ale hrubou mzdou ani nákladem není — můstek ho účtuje
            // mimo nákladové účty (MD 331 / D 335). Vrací se proto zpátky.
            'gross_wages' => (int) $controlTotals->company['source_amount_minor']
                - $nonMonetaryNeutral
                - $this->travelAdvanceOffsetTotal($resultSnapshot),
            'employer_contributions' => $employerContributions,
            'social_health_insurance' =>
                ($liabilitiesByKind['social_insurance'] ?? 0)
                + ($liabilitiesByKind['health_insurance'] ?? 0),
            // ČISTÝ odvod daně, tedy včetně případného záporu. Kontrolní
            // součty drží odvod clampnutý nulou (zaplatit zápornou částku
            // nelze) a převis vykazují zvlášť jako pohledávku za FÚ; deník na
            // 342 clamp nemá. Porovnává se proto rozdíl obojího — jinak by
            // firmě, které bonusy převýší zálohy, trvale svítil rozdíl.
            'income_tax' =>
                ($liabilitiesByKind['advance_tax'] ?? 0)
                + ($liabilitiesByKind['withholding_tax'] ?? 0)
                - $taxBonusReceivable,
            'other_deductions' => $liabilitiesByKind['standard_deduction'] ?? 0,
            'enforcement' => $enforcementPayable,
            // Zápočet na účet společníka se nevyplácí ani nezůstává na 331/366 —
            // deník i platební strana jsou o něj nižší. Vlastní kategorie
            // `partner_settlement` ho vykazuje a porovnává samostatně.
            'net_wage' => ($liabilitiesByKind['net_wage'] ?? 0)
                - $enforcementTotal
                - $partnerSettlement,
            'risky_savings' => $this->riskySavingsTotal($resultSnapshot),
            'non_monetary_neutral' => $nonMonetaryNeutral,
            'partner_settlement' => $partnerSettlement,
            'tax_bonus_receivable' => $taxBonusReceivable,
            'unposted_liabilities' => 0,
        ];

        $revisionIds = $this->repository->revisionIdsForRun(
            $supplierId,
            $run['id'],
        );
        $journalPosted = $this->repository->currentRevisionHasEffectivePostingBatch(
            $supplierId,
            $revision['id'],
        );
        $journalState = $accountingMode !== 'double_entry'
            ? 'not_applicable'
            : ($journalPosted ? 'posted' : 'unposted');
        $journalByCategory = $journalState === 'posted'
            ? $this->journalByCategory(
                $this->repository->journalTotals($supplierId, $revisionIds),
                $this->repository->grossDebitAccounts($supplierId, $revisionIds),
            )
            : [];

        $liabilityRows = $this->repository->liabilityTotals(
            $supplierId,
            $revisionIds,
        );
        $paymentsMaterialized = $liabilityRows !== [];
        $paymentsByCategory = $this->paymentsByCategory($liabilityRows);
        // Platební strana daně je stejně jako kontrolní součet clampnutá na
        // nule — závazek na zaplacení zápornou částku být nemůže. Aby se
        // porovnávalo totéž číslo jako v deníku a na mzdové straně, odečte se
        // i tady převis bonusů. Sloupec „zaplaceno" zůstává tím, čím je:
        // skutečně odeslanou částkou.
        if (isset($paymentsByCategory['income_tax'])) {
            $paymentsByCategory['income_tax']['liability'] -= $taxBonusReceivable;
        }

        $categories = [];
        $hasDiff = false;
        $hasMatch = false;
        foreach (self::CATEGORIES as $key => $definition) {
            $informational = ($definition['informational'] ?? false) === true;
            $columns = $definition['columns'] ?? self::ALL_COLUMNS;
            $payrollMinor = in_array('payroll', $columns, true)
                ? $payrollByCategory[$key]
                : null;
            $journalMinor = in_array('journal', $columns, true)
                && $journalState === 'posted'
                    ? ($journalByCategory[$key] ?? 0)
                    : null;
            $liabilityApplicable = in_array('payments', $columns, true)
                && isset(self::PAYMENT_LIABILITY_KINDS[$key])
                && $paymentsMaterialized;
            $paymentsLiabilityMinor = $liabilityApplicable
                ? ($paymentsByCategory[$key]['liability'] ?? 0)
                : null;
            $paymentsPaidMinor = $liabilityApplicable
                ? ($paymentsByCategory[$key]['paid'] ?? 0)
                : null;

            $diffJournal = $informational
                || $payrollMinor === null
                || $journalMinor === null
                    ? null
                    : $payrollMinor - $journalMinor;
            $diffPayments = $informational
                || $payrollMinor === null
                || $paymentsLiabilityMinor === null
                    ? null
                    : $payrollMinor - $paymentsLiabilityMinor;
            // TŘETÍ OSA (Ú-16): deník ↔ platební závazek. Mzda ↔ deník
            // a mzda ↔ závazky se dosud porovnávaly každá zvlášť, takže se
            // zůstatky 331/336/342/379 mohly rozejít se skutečně vzniklými
            // závazky, aniž by to kterákoli z prvních dvou os ukázala.
            $diffJournalPayments = $informational
                || $journalMinor === null
                || $paymentsLiabilityMinor === null
                    ? null
                    : $journalMinor - $paymentsLiabilityMinor;

            $diffs = [$diffJournal, $diffPayments, $diffJournalPayments];
            $comparable = array_filter(
                $diffs,
                static fn (?int $diff): bool => $diff !== null,
            );
            // Informativní kategorie mají všechny rozdíly `null`, takže
            // spadnou do `not_applicable` — nikdy z nich nevznikne rozdíl.
            if ($comparable === []) {
                $status = 'not_applicable';
            } elseif (array_filter($comparable) !== []) {
                $status = 'diff';
                $hasDiff = true;
            } else {
                $status = 'match';
                $hasMatch = true;
            }

            $categories[] = [
                'key' => $key,
                'payroll_minor' => $payrollMinor,
                'journal_minor' => $journalMinor,
                'payments_liability_minor' => $paymentsLiabilityMinor,
                'payments_paid_minor' => $paymentsPaidMinor,
                'diff_payroll_journal_minor' => $diffJournal,
                'diff_payroll_payments_minor' => $diffPayments,
                'diff_journal_payments_minor' => $diffJournalPayments,
                'status' => $status,
            ];
        }

        $envelope['journal_state'] = $journalState;
        $envelope['payments_state'] = $paymentsMaterialized
            ? 'materialized'
            : 'not_materialized';
        $envelope['overall_status'] = $hasDiff
            ? 'diff'
            : ($hasMatch ? 'reconciled' : 'info');
        $envelope['categories'] = $categories;

        return $envelope;
    }

    /** @param list<array<string,mixed>> $results @return array<string,mixed> */
    private function aggregateRuns(array $envelope, array $results): array
    {
        $reconciled = array_values(array_filter($results, static fn (array $result): bool => $result['categories'] !== []));
        if ($reconciled === []) {
            return $envelope;
        }

        $allPosted = !in_array(false, array_map(
            static fn (array $result): bool => $result['journal_state'] === 'posted',
            $reconciled,
        ), true);
        $allMaterialized = !in_array(false, array_map(
            static fn (array $result): bool => $result['payments_state'] === 'materialized',
            $reconciled,
        ), true);
        $envelope['journal_state'] = $envelope['accounting_mode'] !== 'double_entry'
            ? 'not_applicable'
            : ($allPosted ? 'posted' : 'unposted');
        $envelope['payments_state'] = $allMaterialized ? 'materialized' : 'not_materialized';
        $statuses = array_column($reconciled, 'overall_status');
        $envelope['overall_status'] = in_array('diff', $statuses, true) ? 'diff'
            : (count($reconciled) === count($results) && !in_array('info', $statuses, true) ? 'reconciled' : 'info');

        foreach ($reconciled[0]['categories'] as $index => $category) {
            $parts = array_column(array_column($reconciled, 'categories'), $index);
            foreach (array_keys($category) as $column) {
                if (str_ends_with($column, '_minor')) {
                    $values = array_column($parts, $column);
                    $category[$column] = in_array(null, $values, true) ? null : array_sum($values);
                }
            }
            $statuses = array_column($parts, 'status');
            $category['status'] = in_array('diff', $statuses, true) ? 'diff'
                : (in_array('match', $statuses, true) ? 'match' : 'not_applicable');
            $envelope['categories'][] = $category;
        }
        return $envelope;
    }

    private function employerContributions(
        int $supplierId,
        int $revisionId,
    ): int {
        $social = $this->statutoryResults->find(
            $supplierId,
            $revisionId,
            'social_insurance',
        );
        $health = $this->statutoryResults->find(
            $supplierId,
            $revisionId,
            'health_insurance',
        );
        if ($social === null || $health === null) {
            throw new \DomainException(
                'Schválená revize nemá zákonný výsledek pojistného.',
            );
        }

        return $this->nonNegativeMinorField(
            $social['result_snapshot'] ?? null,
            'employer_contribution_minor_units',
        ) + $this->nonNegativeMinorField(
            $health['result_snapshot'] ?? null,
            'employer_contribution_minor_units',
        );
    }

    private function nonNegativeMinorField(mixed $snapshot, string $field): int
    {
        if (!is_array($snapshot)) {
            throw new \UnexpectedValueException(
                "Zákonný výsledek nemá platný výsledný snapshot ({$field}).",
            );
        }
        $value = $snapshot[$field] ?? null;
        if (!is_int($value) || $value < 0) {
            throw new \UnexpectedValueException(
                "Zákonný výsledek nemá platné pole {$field}.",
            );
        }

        return $value;
    }

    /**
     * Exekuční/insolvenční srážky nejsou součástí MZ-13 kontrolních součtů
     * (ty počítají čistou mzdu PŘED exekucí) — částka se čte přímo z už
     * hash-ověřeného výsledného snapshotu schválené revize, ne přepočítává.
     *
     * @param array<string,mixed> $decoded ověřený výsledný snapshot revize
     */
    private function enforcementWithheldTotal(array $decoded): int
    {
        return $this->enforcementResultSum($decoded, 'total_withheld_minor_units');
    }

    /** @param array<string,mixed> $decoded ověřený výsledný snapshot revize */
    private function enforcementFeeTotal(array $decoded): int
    {
        return $this->enforcementResultSum($decoded, 'employer_flat_fee_minor_units');
    }

    /** @param array<string,mixed> $decoded */
    private function enforcementResultSum(array $decoded, string $field): int
    {
        if (!is_array($decoded['people'] ?? null)) {
            throw new \UnexpectedValueException(
                'Výsledný snapshot revize nemá seznam osob.',
            );
        }

        $total = 0;
        foreach ($decoded['people'] as $person) {
            if (!is_array($person)) {
                throw new \UnexpectedValueException(
                    'Výsledný snapshot revize má neplatnou osobu.',
                );
            }
            $enforcement = $person['enforcement'] ?? null;
            if (!is_array($enforcement)) {
                continue;
            }
            $result = $enforcement['result'] ?? null;
            if (!is_array($result) || ($result['status'] ?? null) !== 'supported') {
                continue;
            }
            $withheld = $result[$field] ?? null;
            if (!is_int($withheld) || $withheld < 0) {
                throw new \UnexpectedValueException(
                    'Exekuční výsledek osoby má neplatnou částku.',
                );
            }
            $total += $withheld;
        }

        return $total;
    }

    /**
     * @param array{result_snapshot_json:?string,result_snapshot_hash:?string} $revision
     * @return array<string,mixed>
     */
    private function verifiedResultSnapshot(array $revision): array
    {
        return $this->verifiedSnapshot(
            $revision['result_snapshot_json'],
            $revision['result_snapshot_hash'],
            'Výsledný',
        );
    }

    /**
     * @param array{input_snapshot_json:?string,input_snapshot_hash:?string} $revision
     * @return array<string,mixed>
     */
    private function verifiedInputSnapshot(array $revision): array
    {
        return $this->verifiedSnapshot(
            $revision['input_snapshot_json'] ?? null,
            $revision['input_snapshot_hash'] ?? null,
            'Vstupní',
        );
    }

    /** @return array<string,mixed> */
    private function verifiedSnapshot(
        ?string $json,
        ?string $hash,
        string $label,
    ): array {
        if ($json === null || $hash === null
            || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1
            || !hash_equals($hash, hash('sha256', $json))
        ) {
            throw new \DomainException(
                "{$label} snapshot schválené revize nemá platný otisk.",
            );
        }
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \UnexpectedValueException(
                "{$label} snapshot revize není objekt.",
            );
        }

        return $decoded;
    }

    /**
     * Povinný příspěvek na spoření u rizikové práce se — stejně jako exekuce —
     * nepočítá do MZ-13 kontrolních součtů. Čte se z téhož hash-ověřeného
     * výsledného snapshotu, ze kterého ho účtuje
     * {@see PayrollPostingLineBuilder} i platí MZ-17, takže všechny tři sloupce
     * obrazovky mluví o jedné a téže částce.
     *
     * @param array<string,mixed> $decoded ověřený výsledný snapshot revize
     */
    private function riskySavingsTotal(array $decoded): int
    {
        $statutory = $decoded['statutory'] ?? null;
        if (!is_array($statutory) || array_is_list($statutory)) {
            return 0;
        }
        $rows = $statutory['risky_savings'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            return 0;
        }
        $total = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['status'] ?? null) !== 'calculated') {
                continue;
            }
            $contribution = $row['contribution_minor'] ?? null;
            if (!is_int($contribution) || $contribution < 0) {
                throw new \UnexpectedValueException(
                    'Povinné spoření revize má neplatnou částku.',
                );
            }
            $total += $contribution;
        }

        return $total;
    }

    /**
     * Kolik z hrubého příjmu se VĚDOMĚ nezaúčtovalo?
     *
     * {@see PayrollPostingLineBuilder} nepeněžní složku BEZ vlastní
     * předkontace neúčtuje vůbec — náklad je v knihách už ze zdrojového
     * dokladu (faktura za ubytování, odpis vozidla) a vynucená dvojice
     * MD 5xx / D 331 by ho zaúčtovala podruhé. Kontrolní součty MZ-13 ale
     * takovou složku do `source_amount_minor` počítají, protože pro daň
     * a pojistné je to příjem. Bez tohoto odpočtu by každé období s 1 %
     * ze soukromě užívaného vozidla trvale svítilo rozdílem.
     *
     * Počítá se z TÝCHŽ dat, ze kterých se rozhoduje můstek: vstup bez
     * účetní předkontace se účtuje jen do výše peněžního plnění, zbytek
     * (`source − cash`) se neúčtuje. Vstup s předkontací se účtuje celý,
     * takže se sem nezapočítá — nepeněžní benefit s vlastní kontací do
     * porovnání dál patří.
     *
     * Chybějící nebo neúplný rozpad znamená NULU, tedy dosavadní chování:
     * porovnávaná mzdová strana se nikdy nesníží na základě dat, kterým
     * nerozumíme.
     *
     * @param array<string,mixed> $decoded ověřený výsledný snapshot revize
     */
    private function neutralNonMonetaryTotal(array $decoded): int
    {
        $total = 0;
        foreach ($this->objectList($decoded['people'] ?? null) as $person) {
            foreach ($this->objectList($person['employments'] ?? null) as $employment) {
                foreach ($this->objectList($employment['inputs'] ?? null) as $input) {
                    $accounting = $input['accounting'] ?? null;
                    if (is_array($accounting)
                        && ($accounting['debit_code'] ?? null) !== null
                    ) {
                        continue;
                    }
                    $totals = $input['totals'] ?? null;
                    if (!is_array($totals)) {
                        continue;
                    }
                    $source = $totals['source_amount_minor'] ?? null;
                    $cash = $totals['cash_payable_minor'] ?? null;
                    if (!is_int($source) || !is_int($cash)) {
                        continue;
                    }
                    $unposted = $source - $cash;
                    if ($unposted > 0) {
                        $total += $unposted;
                    }
                }
            }
        }

        return $total;
    }

    /**
     * Součet odpočtů záloh na pracovní cesty (záporné číslo, nebo nula).
     *
     * @param array<string,mixed> $decoded ověřený výsledný snapshot revize
     */
    private function travelAdvanceOffsetTotal(array $decoded): int
    {
        $total = 0;
        foreach ($this->objectList($decoded['people'] ?? null) as $person) {
            foreach ($this->objectList($person['employments'] ?? null) as $employment) {
                foreach ($this->objectList($employment['inputs'] ?? null) as $input) {
                    if (($input['component_code'] ?? null)
                        !== BusinessTripMaterializer::COMPONENT_ADVANCE
                    ) {
                        continue;
                    }
                    $source = is_array($input['totals'] ?? null)
                        ? ($input['totals']['source_amount_minor'] ?? null)
                        : null;
                    if (is_int($source)) {
                        $total += $source;
                    }
                }
            }
        }

        return $total;
    }

    /** @return list<array<string,mixed>> */
    private function objectList(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    /**
     * @param list<array{account_code:string,prefix:string,dimension:string,side:string,amount_minor:int}> $rows
     * @param list<string> $grossDebitAccounts
     * @return array<string,int>
     */
    private function journalByCategory(array $rows, array $grossDebitAccounts): array
    {
        $result = array_fill_keys(array_keys(self::CATEGORIES), 0);
        $grossDebitAccountSet = array_fill_keys($grossDebitAccounts, true);
        foreach ($grossDebitAccounts as $account) {
            PayrollPostingAccountPolicy::assertGrossCostAccountIsUnambiguous($account);
        }
        foreach ($rows as $row) {
            foreach (self::CATEGORIES as $key => $definition) {
                // Účtotvorná dimenze (Firma → Dimenze) může alokaci na syntetiku (518)
                // zaúčtovat na její analytiku (518.100) — deník se pak páruje přes syntetiku.
                $matchesGrossAllocation = $key === 'gross_wages'
                    && (isset($grossDebitAccountSet[$row['account_code']])
                        || isset($grossDebitAccountSet[$row['prefix']]));
                if (!$matchesGrossAllocation
                    && !in_array($row['prefix'], $definition['prefixes'], true)
                ) {
                    continue;
                }
                if ($definition['dimension'] !== null
                    && $definition['dimension'] !== $row['dimension']
                ) {
                    continue;
                }
                $signed = $row['side'] === 'debit'
                    ? $row['amount_minor']
                    : -$row['amount_minor'];
                $natural = $definition['nature'] === 'expense'
                    ? $signed
                    : -$signed;
                $result[$key] += $natural;
            }
        }

        return $result;
    }

    /**
     * @param list<array{liability_kind:string,liability_minor:int,paid_minor:int}> $rows
     * @return array<string,array{liability:int,paid:int}>
     */
    private function paymentsByCategory(array $rows): array
    {
        $byKind = [];
        foreach ($rows as $row) {
            $byKind[$row['liability_kind']] = $row;
        }
        $result = [];
        foreach (self::PAYMENT_LIABILITY_KINDS as $category => $kinds) {
            $liability = 0;
            $paid = 0;
            foreach ($kinds as $kind) {
                $liability += $byKind[$kind]['liability_minor'] ?? 0;
                $paid += $byKind[$kind]['paid_minor'] ?? 0;
            }
            $result[$category] = ['liability' => $liability, 'paid' => $paid];
        }

        return $result;
    }
}
