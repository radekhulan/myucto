<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\Tax\Return\TaxAdvanceScheduleService;
use PDO;

/**
 * Měsíční přehled klientovi (Fáze F, audit 2026-07, P3 návrh) — PDF balíček nad
 * JIŽ EXISTUJÍCÍMI sestavami, žádná duplicitní účetní/daňová logika:
 *
 *   - výsledovka měsíc + YTD → FinancialStatementService::incomeStatement()
 *     (YTD = přímý výstup; „měsíc" je rozdíl dvou YTD snímků — konec měsíce
 *     minus den před jeho začátkem, viz monthOnlyRows()),
 *   - rozvaha k poslednímu dni měsíce → FinancialStatementService::balanceSheet(),
 *   - otevřené pohledávky a závazky → SaldoService::build() (D6),
 *   - DPH k úhradě + termín podání → DphPriznaniBuilder::build() (jen plátci DPH,
 *     read-only náhled bez archivace do tax_submissions),
 *   - nadcházející daňové termíny → TaxAdvanceScheduleService::upcoming() (E9).
 */
final class MonthlyReportService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly FinancialStatementService $statements,
        private readonly SaldoService $saldo,
        private readonly DphPriznaniBuilder $dph,
        private readonly TaxAdvanceScheduleService $advances,
    ) {}

    private const LEGACY_OVERDUE_LIMIT = 10;

    /**
     * `$accrualSpread` = průběžné časové rozlišení mimo deník ve výsledovce i rozvaze. Měsíc je
     * dál rozdíl dvou YTD snímků, každý s rozlišením ke svému dni, takže za měsíc vyjde
     * poměrná část dokladu za ten měsíc. Rámec 504 volbu neuplatní (viz FinancialStatementService).
     * `$inventoryValuation` = průběžné ocenění zásob mimo deník stejným způsobem: každý snímek
     * má zásoby oceněné ke svému dni, měsíc tak nese změnu stavu zásob za měsíc.
     *
     * @return array<string,mixed>
     * @throws ReportException 404 pokud firma nebo účetní období neexistuje
     */
    public function build(int $supplierId, int $year, int $month, ?string $comment = null, bool $accrualSpread = false, bool $inventoryValuation = false): array
    {
        if ($month < 1 || $month > 12) {
            throw new ReportException('invalid_month', 'Měsíc musí být 1–12.', 422);
        }
        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEndFull = (new \DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
        $today = date('Y-m-d');
        $asOf = min($monthEndFull, $today);

        $period = $this->periods->findForDate($supplierId, $asOf);
        if ($period === null) {
            throw new ReportException('period_not_found', 'Účetní období pro ' . $asOf . ' neexistuje.', 404);
        }
        $periodId = (int) $period['id'];

        $entity = $this->loadEntity($supplierId);

        $incomeYtd = $this->statements->incomeStatement($supplierId, $periodId, $asOf, 'auto', null, $accrualSpread, $inventoryValuation);
        $is504 = ($incomeYtd['accounting_framework'] ?? '') === 'cz_504';
        $prevAsOf = (new \DateTimeImmutable($monthStart))->modify('-1 day')->format('Y-m-d');
        $incomeMonth = $prevAsOf >= (string) $period['starts_on']
            ? $this->monthOnlyRows($incomeYtd, $this->statements->incomeStatement($supplierId, $periodId, $prevAsOf, 'auto', null, $accrualSpread, $inventoryValuation))
            : $incomeYtd['rows']; // leden fiskálního roku = měsíc == YTD

        $balanceSheet = $is504
            ? $this->statements->accountView($supplierId, $periodId, $asOf)
            : $this->statements->balanceSheet($supplierId, $periodId, $asOf, 'auto', null, $accrualSpread, $inventoryValuation);

        $saldoData = $this->saldo->build($supplierId, $periodId, $asOf);
        [$receivables, $receivablesOverdue] = $this->openBalances($saldoData['accounts'], ['311', '315', '314'], '311');
        [$payables, $payablesOverdue] = $this->openBalances($saldoData['accounts'], ['321', '325', '324'], '321');

        $vat = $this->buildVatSection($supplierId, $year, $month);
        $upcomingDeadlines = $this->advances->upcoming($supplierId, 8);

        return ($is504 ? ['accounting_framework' => 'cz_504', 'view_kind' => 'management'] : []) + [
            'entity'              => $entity,
            'period'              => ['year' => $year, 'month' => $month, 'as_of' => $asOf],
            'generated_at'        => date('Y-m-d H:i'),
            'comment'             => $comment !== null && trim($comment) !== '' ? trim($comment) : null,
            'income_statement_ytd'   => $incomeYtd,
            'income_statement_month' => $incomeMonth,
            'balance_sheet'          => $balanceSheet,
            'receivables_open'       => $receivables,
            'payables_open'          => $payables,
            'receivables_overdue'    => $receivablesOverdue,
            'payables_overdue'       => $payablesOverdue,
            'vat'                    => $vat,
            'upcoming_deadlines'     => $upcomingDeadlines,
        ];
    }

    /**
     * Rozdíl dvou YTD snímků výsledovky (stejné row_code) = částka za samotný měsíc.
     * Žádná nová účetní logika — jen odečet dvou už správně spočtených kumulativních
     * sestav; row metadata (label/level/row_type) se přebírá z novějšího snímku.
     *
     * @param array<string,mixed> $ytd
     * @param array<string,mixed> $prev
     * @return list<array<string,mixed>>
     */
    private function monthOnlyRows(array $ytd, array $prev): array
    {
        if (($ytd['accounting_framework'] ?? '') === 'cz_504') {
            return \MyInvoice\Service\Accounting\Reports\Statement504PeriodComparison::difference($ytd, $prev);
        }
        $prevByCode = [];
        foreach ((array) $prev['rows'] as $r) {
            $prevByCode[(string) $r['row_code']] = (float) $r['amount'];
        }
        $out = [];
        foreach ((array) $ytd['rows'] as $r) {
            $code = (string) $r['row_code'];
            $out[] = [
                'row_code'     => $code,
                'display_code' => $r['display_code'],
                'label'        => $r['label'],
                'level'        => $r['level'],
                'row_type'     => $r['row_type'],
                'amount'       => round((float) $r['amount'] - ($prevByCode[$code] ?? 0.0), 2),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $accounts
     * @param list<string> $accountCodes
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>} Otevřené položky a původní výběr pro API.
     */
    private function openBalances(array $accounts, array $accountCodes, string $legacyAccount): array
    {
        $items = [];
        $overdue = [];
        foreach ($accounts as $account) {
            $code = (string) $account['account']['code'];
            if (!in_array($code, $accountCodes, true)) {
                continue;
            }
            foreach ($account['partners'] as $partner) {
                foreach ($partner['items'] as $item) {
                    $items[] = [
                        'account_code' => $code,
                        'partner_name' => $partner['partner_name'],
                        'doc_type' => $item['doc_type'],
                        'doc_id' => $item['doc_id'],
                        'doc_no' => $item['doc_no'],
                        'issue_date' => $item['issue_date'],
                        'due_date' => $item['due_date'] ?: null,
                        'currency_code' => $item['currency_code'],
                        'remaining_czk' => $item['remaining_czk'],
                        'days_overdue' => $item['days_overdue'],
                        'kind' => $item['kind'],
                        'label' => $item['label'],
                    ];
                    if ($code === $legacyAccount && $item['days_overdue'] > 0) {
                        $overdue[] = $item + ['partner_name' => $partner['partner_name']];
                    }
                }
            }
        }
        usort($items, static fn (array $a, array $b): int => ($b['days_overdue'] <=> $a['days_overdue'])
            ?: (($a['due_date'] ?? '9999-12-31') <=> ($b['due_date'] ?? '9999-12-31')));
        usort($overdue, static fn (array $a, array $b): int => $b['days_overdue'] <=> $a['days_overdue']);
        return [$items, array_slice($overdue, 0, self::LEGACY_OVERDUE_LIMIT)];
    }

    /**
     * DPH k úhradě + termín — jen pro plátce DPH. Read-only náhled (DphPriznaniBuilder::build
     * nezapisuje do DB), selhání (chybějící nastavení období apod.) se v reportu jen přeskočí,
     * ať kolaps DPH sekce neshodí zbytek přehledu.
     *
     * @return array<string,mixed>|null
     */
    private function buildVatSection(int $supplierId, int $year, int $month): ?array
    {
        // EPIC VH-04: plátcovství BĚHEM reportovaného měsíce, ne živý flag ani jen
        // poslední den — při zrušení registrace uprostřed měsíce se poslední přiznání
        // pořád podává a přehled o něm musí říct.
        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEnd = (new \DateTimeImmutable($monthStart))
            ->modify('last day of this month')->format('Y-m-d');
        if (!\MyInvoice\Service\Vat\VatStatusService::payerDuring($this->db->pdo(), $supplierId, $monthStart, $monthEnd)) {
            return null;
        }
        try {
            $res = $this->dph->build($supplierId, $year, $month);
        } catch (\Throwable) {
            return null;
        }
        $summary = $res['summary'];
        return [
            'period'              => $summary['period'],
            'period_type'         => $summary['period_type'],
            'tax_due'             => $summary['tax_due'],
            'is_excess_deduction' => $summary['is_excess_deduction'],
            'submission_deadline' => $summary['submission_deadline'],
        ];
    }

    /**
     * @return array{name:string, ico:?string, address:string}
     */
    private function loadEntity(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT company_name, street, city, zip, ic FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new ReportException('supplier_not_found', 'Firma #' . $supplierId . ' neexistuje.', 404);
        }
        $address = array_filter([
            trim((string) ($row['street'] ?? '')),
            trim(trim((string) ($row['zip'] ?? '')) . ' ' . trim((string) ($row['city'] ?? ''))),
        ], static fn (string $part): bool => $part !== '');
        return [
            'name'    => (string) $row['company_name'],
            'ico'     => $row['ic'],
            'address' => implode(', ', $address),
        ];
    }
}
