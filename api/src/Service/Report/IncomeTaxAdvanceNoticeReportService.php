<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Tax\Return\TaxReturnService;

/**
 * Podklady pro PDF „Placení záloh dle §38a zákona č. 586/1992 Sb." (uzávěrkový balíček,
 * část `income_tax_advances`). Jen pro poplatníky PO — DPFO §38a se v systému negeneruje
 * (viz {@see \MyInvoice\Service\Tax\Return\TaxAdvanceScheduleService}, docblok třídy).
 *
 * Daň za rok a doplatek/přeplatek čerpá ze STEJNÉHO výpočtu jako DPPO přiznání
 * ({@see TaxReturnService::previewReadOnly()}, summary — total_tax/balance_due).
 *
 * Termíny a výše záloh na PŘÍŠTÍ zdaňovací období NEbere ze syrové predikce kalkulátoru
 * (next_advances), ale z persistovaného předpisu ({@see TaxReturnService::taxAdvancesReadOnly()}) —
 * ten jako jediný zohledňuje případný override rozhodnutím finančního úřadu (§174 daňového
 * řádu, #43): predikce je jen odhad z právě počítaného přiznání, kdežto schválený override je
 * skutečná stanovená výše. Chybějící předpis se jen spočítá.
 *
 * Sestava nic nezapisuje: nezakládá přiznání, nepáruje platby a uložené předpisy nepřepočítává,
 * nezaplacené mohou mít ručně upravenou výši.
 */
final class IncomeTaxAdvanceNoticeReportService
{
    public function __construct(
        private readonly TaxReturnService $taxReturns,
        private readonly Connection $db,
    ) {}

    /**
     * @return array{
     *   supplier: array{company_name:string,dic:string,ic:string},
     *   year: int, period_year: int, total_tax: float, balance_due: float,
     *   regime: string, advances: list<array{due_date:string,amount:float,status:string}>,
     * }
     */
    public function build(int $supplierId, int $year): array
    {
        $supplier = $this->loadSupplier($supplierId);

        $computed = $this->taxReturns->previewReadOnly($supplierId, $year, 'po')['result'];
        $summary = (array) ($computed['summary'] ?? []);
        $totalTax = round((float) ($summary['total_tax'] ?? 0), 2);
        $balanceDue = round((float) ($summary['balance_due'] ?? 0), 2);

        // Rok rozdělený vstupem do likvidace má zálohy ve dvou obdobích, z přiznání za část před vstupem se zálohy neodvozují.
        $periodYears = $this->taxReturns->advanceYears($supplierId, $year, 'po');
        $periodYear = $periodYears[0] ?? (new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId)->next($year);
        $advances = [];
        foreach ($periodYears as $advanceYear) {
            array_push($advances, ...$this->taxReturns->taxAdvancesReadOnly($supplierId, $advanceYear, 'po', $computed));
        }

        $regime = match (count($advances)) {
            4 => 'quarterly',
            2 => 'semiannual',
            1 => 'annual',
            0 => 'none',
            default => 'other',
        };

        return [
            'supplier' => [
                'company_name' => (string) ($supplier['company_name'] ?? ''),
                'dic' => (string) ($supplier['dic'] ?? ''),
                'ic' => (string) ($supplier['ic'] ?? ''),
            ],
            'year' => $year,
            'period_year' => $periodYear,
            'total_tax' => $totalTax,
            'balance_due' => $balanceDue,
            'regime' => $regime,
            'advances' => $advances,
        ];
    }

    /** @return array<string,mixed> */
    private function loadSupplier(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT company_name, ic, dic FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? [] : $row;
    }
}
