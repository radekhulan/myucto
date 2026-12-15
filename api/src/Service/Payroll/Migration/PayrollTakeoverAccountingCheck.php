<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Migration;

use MyInvoice\Repository\Payroll\PayrollTakeoverAccountingRepository;
use MyInvoice\Service\Accounting\Payroll\PayrollPostingAccountResolver;
use MyInvoice\Service\Migration\Shared\ReconciliationTolerance;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;

/**
 * Převzaté mzdy proti účetnictví, po měsících.
 *
 * Převzaté mzdy vznikají z hlášení JMHZ, z převodu nebo z tabulkového importu,
 * účetnictví za tytéž měsíce obvykle z převodu deníku. Jestli spolu sedí, jinde
 * vidět není; rozdíl se dřív hledal jen ručním porovnáním obratů.
 *
 * ── Porovnávané dvojice ─────────────────────────────────────────────────────
 * Všechno na úrovni SYNTETIKY (účet včetně analytik), protože převody vedou
 * analytiky podle původní osnovy: rozdělení 336 na sociální a zdravotní
 * analytiku v převzatém deníku nemusí odpovídat tomu, co čte
 * {@see PayrollPostingAccountResolver} (na reálném převodu bylo prohozené).
 *
 *  - `gross_employment`: hrubé příjmy pracovních poměrů a dohod proti obratu
 *    MD − D nákladového účtu mezd (521). Dohody se účtují na týž účet, rozdělit
 *    je v účetnictví nejde.
 *  - `gross_statutory`: odměny statutárů a společníků proti 522/523, jen když je
 *    převzaté mzdy obsahují a firma je účtuje na jiný účet než mzdy.
 *  - `employer_insurance`: pojistné zaměstnavatele (sociální + zdravotní) proti
 *    obratu MD − D 524.
 *  - `insurance_payable`: pojistné zaměstnance i zaměstnavatele proti obratu Dal
 *    336. Jen Dal, protože MD nese úhrady pojistného.
 *  - `tax_payable`: záloha a srážková daň proti obratu Dal 342. Jen Dal: MD nese
 *    odvod finančnímu úřadu a daňový bonus (MD 342 / D 331).
 *
 * Neporovnává se čistá mzda proti 331 (účet nese i srážky, zálohy, náhrady
 * a úhrady, předpis od pohybů nejde spolehlivě oddělit) ani sociální a zdravotní
 * pojistné zvlášť (viz výše).
 *
 * ── Výběr zápisů ────────────────────────────────────────────────────────────
 * Podle data zápisu v měsíci mzdy. Převody datují mzdové zápisy (předpis mezd,
 * pojistného a daně) koncem měsíce, za který se mzda zúčtovala; úhrady jdou
 * v dalším měsíci a na porovnávané strany nepadají. Zápis s pojistným za leden
 * zaúčtovaný až v únoru se proto ukáže jako rozdíl v obou měsících; součet za
 * rok ho vyrovná. Bez konceptů, počátečních stavů, uzávěrky, storno dvojic
 * a peněžních pohybů (banka, pokladna, úhrady mezd), viz
 * {@see PayrollTakeoverAccountingRepository::journalTurnovers()}.
 *
 * Proč ne {@see \MyInvoice\Service\Migration\MoneyS3\MoneyS3PayrollTotals}: ty
 * počítá převod z deníku Money S3 při převodu (před zápisem do MyÚčta) a podle
 * příznaků mzdových dokladů Money. Tady jde o hotový deník libovolného původu.
 */
final class PayrollTakeoverAccountingCheck
{
    public const METRICS = ['gross_employment', 'gross_statutory', 'employer_insurance', 'insurance_payable', 'tax_payable'];

    public function __construct(
        private readonly PayrollTakeoverAccountingRepository $repository,
        private readonly PayrollPostingAccountResolver $accounts,
    ) {}

    /** @return array<string,mixed> */
    public function check(int $supplierId, int $year): array
    {
        $takeover = $this->repository->takeoverMonthly($supplierId, $year);
        if ($takeover === []) {
            return ['metrics' => [], 'months' => [], 'totals' => [], 'tolerance_minor' => self::toleranceMinor()];
        }

        $map = $this->accounts->forSupplier($supplierId)->toMap();
        $employment = self::synthetic($map['employment_gross_debit']);
        $groupAccount = [
            'employment' => $employment,
            'partner_dependent' => self::synthetic($map['partner_gross_debit']),
            'statutory_body' => self::synthetic(
                $this->repository->statutoryGrossDebitAccount($supplierId)
                    ?? (string) PayrollAccountingDefaults::defaultCode('statutory_gross_debit'),
            ),
        ];

        /** @var array<string,array<string,int>> $reference */
        $reference = [];
        $statutoryAccounts = [];
        foreach ($takeover as $row) {
            $period = $row['period'];
            $reference[$period] ??= array_fill_keys(self::METRICS, 0);
            $account = $groupAccount[$row['relation_group']] ?? $employment;
            if ($account === $employment) {
                $reference[$period]['gross_employment'] += $row['gross_minor'];
            } else {
                $reference[$period]['gross_statutory'] += $row['gross_minor'];
                $statutoryAccounts[$account] = true;
            }
            $reference[$period]['employer_insurance'] += $row['employer_insurance_minor'];
            $reference[$period]['insurance_payable'] += $row['insurance_minor'];
            $reference[$period]['tax_payable'] += $row['tax_minor'];
        }

        $metricAccounts = [
            'gross_employment' => ['accounts' => [$employment], 'side' => 'debit'],
            'gross_statutory' => ['accounts' => array_keys($statutoryAccounts), 'side' => 'debit'],
            'employer_insurance' => ['accounts' => [self::synthetic($map['employer_insurance_debit'])], 'side' => 'debit'],
            'insurance_payable' => ['accounts' => array_values(array_unique([
                self::synthetic($map['social_insurance_credit']),
                self::synthetic($map['health_insurance_credit']),
            ])), 'side' => 'credit'],
            'tax_payable' => ['accounts' => array_values(array_unique([
                self::synthetic($map['income_tax_credit']),
                self::synthetic($map['withholding_tax_credit']),
            ])), 'side' => 'credit'],
        ];
        if ($statutoryAccounts === []) {
            unset($metricAccounts['gross_statutory']);
        }
        $metrics = array_keys($metricAccounts);

        $synthetics = [];
        foreach ($metricAccounts as $definition) {
            foreach ($definition['accounts'] as $account) {
                $synthetics[] = (string) $account;
            }
        }
        $turnovers = $this->repository->journalTurnovers($supplierId, $year, $synthetics);

        ksort($reference);
        $months = [];
        $yearCells = array_fill_keys($metrics, [0, 0]);
        foreach ($reference as $period => $values) {
            $posted = isset($turnovers[$period]);
            $cells = [];
            foreach ($metrics as $metric) {
                $accounting = $this->accountingAmount($turnovers[$period] ?? [], $metricAccounts[$metric]);
                $cells[$metric] = self::cell($values[$metric], $accounting);
                $yearCells[$metric][0] += $values[$metric];
                $yearCells[$metric][1] += $accounting;
            }
            $differs = array_filter($cells, static fn (array $cell): bool => $cell['status'] === 'differs') !== [];
            $months[] = [
                'period' => $period,
                'status' => !$posted ? 'not_posted' : ($differs ? 'differs' : 'match'),
                'metrics' => $cells,
            ];
        }

        $totals = [];
        foreach ($metrics as $metric) {
            $totals[$metric] = self::cell($yearCells[$metric][0], $yearCells[$metric][1]);
        }

        return [
            'metrics' => array_map(
                static fn (string $metric): array => [
                    'metric' => $metric,
                    'accounts' => array_map('strval', $metricAccounts[$metric]['accounts']),
                    'side' => $metricAccounts[$metric]['side'],
                ],
                $metrics,
            ),
            'months' => $months,
            'totals' => $totals,
            'tolerance_minor' => self::toleranceMinor(),
        ];
    }

    /**
     * Náklad: obrat MD − D (oprava nákladu na Dal ho snižuje). Závazek: jen Dal.
     *
     * @param array<string,array{debit:int,credit:int}> $turnovers
     * @param array{accounts:list<int|string>,side:string} $definition
     */
    private function accountingAmount(array $turnovers, array $definition): int
    {
        $amount = 0;
        foreach ($definition['accounts'] as $account) {
            $sides = $turnovers[(string) $account] ?? ['debit' => 0, 'credit' => 0];
            $amount += $definition['side'] === 'debit' ? $sides['debit'] - $sides['credit'] : $sides['credit'];
        }

        return $amount;
    }

    /** @return array{reference_minor:int,accounting_minor:int,difference_minor:int,status:string,hint:?string} */
    private static function cell(int $reference, int $accounting): array
    {
        $difference = $reference - $accounting;
        $matches = abs($difference) <= self::toleranceMinor();

        return [
            'reference_minor' => $reference,
            'accounting_minor' => $accounting,
            'difference_minor' => $difference,
            'status' => $matches ? 'match' : 'differs',
            'hint' => match (true) {
                $matches => null,
                $accounting === 0 => 'not_posted',
                $accounting > $reference => 'accounting_higher',
                default => 'accounting_lower',
            },
        ];
    }

    /** Rozdíl do koruny včetně je zaokrouhlení, ne neshoda (stejná mez jako rekonciliace převodů). */
    private static function toleranceMinor(): int
    {
        return (int) round(ReconciliationTolerance::ROUNDING_DIFFERENCE * 100);
    }

    private static function synthetic(string $code): string
    {
        return substr(trim($code), 0, 3);
    }
}
