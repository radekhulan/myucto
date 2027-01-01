<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Service\Accounting\Dimension\DimensionValueLabel;
use MyInvoice\Service\Accounting\JournalLineAmount;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * XLSX export účetních sestav (Epic F2 §4.2).
 *
 * Vstupem každé metody je výstup příslušné report service (spec §2.4–2.7),
 * výstupem {bytes, filename, mime}. Vzor stylování dle LogbookSummaryExportService
 * (titulek bold 14, hlavička bold + fill EEEEEE, thin borders, čísla vpravo,
 * autosize sloupců).
 */
final class ReportXlsxExporter
{
    private const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Nad tolik buněk tabulky se mřížka a zarovnání dávají jen hlavičce (viz finishTable). */
    private const STYLED_CELLS_MAX = 50000;

    private const THOUSANDS_NOTE = 'Hodnoty jsou v celých tisících Kč, zaokrouhleny po řádcích (§4 odst. 3 vyhl. č. 500/2002 Sb.);'
        . ' součtové řádky se počítají z hodnot v Kč — proti součtu zaokrouhlených položek může vzniknout rozdíl ±1 tis. Kč.';

    /**
     * @param array<string,mixed> $data výstup GeneralLedgerService::build()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function generalLedger(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $fy = !empty($data['all_periods']) ? 'všechna období' : (string) ($data['period']['fiscal_year'] ?? '');
        $sheet->setTitle('Hlavní kniha');
        $sheet->setCellValue('A1', 'Hlavní kniha — fiskální rok ' . $fy);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sub = 'Období: ' . $this->czDate((string) ($data['from'] ?? '')) . ' – ' . $this->czDate((string) ($data['to'] ?? ''));
        if (!empty($data['analytics'])) {
            $sub .= ' (rozpad po analytikách)';
        }
        // Kód „0“ (třída 0) je platná mez, proto porovnání s prázdným řetězcem, ne empty().
        $accountFrom = (string) ($data['account_from'] ?? '');
        $accountTo = (string) ($data['account_to'] ?? '');
        if ($accountFrom !== '' || $accountTo !== '') {
            $sub .= ' · Účty: ' . ($accountFrom !== '' ? $accountFrom : '…') . ' - ' . ($accountTo !== '' ? $accountTo : '…');
        }
        $sheet->setCellValue('A2', $sub);
        if ((int) ($data['draft_count'] ?? 0) > 0) {
            $sheet->setCellValue('A3', 'V rozsahu je ' . (int) $data['draft_count'] . ' nezaúčtovaných konceptů — nejsou zahrnuty.');
            $sheet->getStyle('A3')->getFont()->setItalic(true);
        }
        $this->dimensionLine($sheet, 'A4', $data);

        $months = array_values($data['months'] ?? []);
        $headers = ['Účet', 'Název', 'PS MD', 'PS D'];
        foreach ($months as $m) {
            $headers[] = $m . ' MD';
            $headers[] = $m . ' D';
        }
        array_push($headers, 'Obrat MD', 'Obrat D', 'KS MD', 'KS D');
        $cols = count($headers);
        $head = 5;
        $this->headerRow($sheet, $head, $headers);

        $monthTotals = [];
        $r = $head + 1;
        foreach ($data['accounts'] ?? [] as $acc) {
            $sheet->setCellValueExplicit([1, $r], (string) $acc['account_code'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $acc['name'], DataType::TYPE_STRING);
            $sheet->setCellValue([3, $r], (float) $acc['opening_md']);
            $sheet->setCellValue([4, $r], (float) $acc['opening_d']);
            $c = 5;
            foreach ($months as $m) {
                $md = (float) ($acc['months'][$m]['md'] ?? 0);
                $d = (float) ($acc['months'][$m]['d'] ?? 0);
                $sheet->setCellValue([$c, $r], $md);
                $sheet->setCellValue([$c + 1, $r], $d);
                $monthTotals[$m]['md'] = ($monthTotals[$m]['md'] ?? 0.0) + $md;
                $monthTotals[$m]['d'] = ($monthTotals[$m]['d'] ?? 0.0) + $d;
                $c += 2;
            }
            $sheet->setCellValue([$c, $r], (float) $acc['turnover_md']);
            $sheet->setCellValue([$c + 1, $r], (float) $acc['turnover_d']);
            $sheet->setCellValue([$c + 2, $r], (float) $acc['closing_md']);
            $sheet->setCellValue([$c + 3, $r], (float) $acc['closing_d']);
            $r++;
        }

        $t = $data['totals'] ?? [];
        $sheet->setCellValue([1, $r], 'SOUČTY');
        $sheet->setCellValue([3, $r], (float) ($t['opening_md'] ?? 0));
        $sheet->setCellValue([4, $r], (float) ($t['opening_d'] ?? 0));
        $c = 5;
        foreach ($months as $m) {
            $sheet->setCellValue([$c, $r], (float) ($monthTotals[$m]['md'] ?? 0));
            $sheet->setCellValue([$c + 1, $r], (float) ($monthTotals[$m]['d'] ?? 0));
            $c += 2;
        }
        $sheet->setCellValue([$c, $r], (float) ($t['turnover_md'] ?? 0));
        $sheet->setCellValue([$c + 1, $r], (float) ($t['turnover_d'] ?? 0));
        $sheet->setCellValue([$c + 2, $r], (float) ($t['closing_md'] ?? 0));
        $sheet->setCellValue([$c + 3, $r], (float) ($t['closing_d'] ?? 0));
        $this->boldRow($sheet, $r, $cols);

        $this->finishTable($sheet, $head, $r, $cols, 3);

        return $this->out($ss, 'hlavni-kniha-' . (!empty($data['all_periods']) ? 'vse' : $fy) . '.xlsx');
    }

    /**
     * @param array<string,mixed> $data výstup TrialBalanceService::build()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function trialBalance(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $fy = (string) ($data['period']['fiscal_year'] ?? '');
        $sheet->setTitle('Obratová předvaha');
        $sheet->setCellValue('A1', 'Obratová předvaha — fiskální rok ' . $fy);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', 'Období: ' . $this->czDate((string) ($data['from'] ?? '')) . ' – ' . $this->czDate((string) ($data['to'] ?? '')));
        $this->dimensionLine($sheet, 'A3', $data);

        $headers = ['Účet', 'Název', 'PS MD', 'PS D', 'Obrat MD', 'Obrat D', 'KS MD', 'KS D'];
        $cols = count($headers);
        $head = 4;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['rows'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) $row['account_code'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValue([3, $r], (float) $row['ps_md']);
            $sheet->setCellValue([4, $r], (float) $row['ps_d']);
            $sheet->setCellValue([5, $r], (float) $row['turnover_md']);
            $sheet->setCellValue([6, $r], (float) $row['turnover_d']);
            $sheet->setCellValue([7, $r], (float) $row['ks_md']);
            $sheet->setCellValue([8, $r], (float) $row['ks_d']);
            $r++;
        }

        $t = $data['totals'] ?? [];
        $sheet->setCellValue([1, $r], 'SOUČTY');
        $sheet->setCellValue([3, $r], (float) ($t['ps_md'] ?? 0));
        $sheet->setCellValue([4, $r], (float) ($t['ps_d'] ?? 0));
        $sheet->setCellValue([5, $r], (float) ($t['turnover_md'] ?? 0));
        $sheet->setCellValue([6, $r], (float) ($t['turnover_d'] ?? 0));
        $sheet->setCellValue([7, $r], (float) ($t['ks_md'] ?? 0));
        $sheet->setCellValue([8, $r], (float) ($t['ks_d'] ?? 0));
        $this->boldRow($sheet, $r, $cols);

        $this->finishTable($sheet, $head, $r, $cols, 3);

        $checks = $data['checks'] ?? [];
        $cr = $r + 2;
        $sheet->setCellValue("A{$cr}", 'Kontroly');
        $sheet->getStyle("A{$cr}")->getFont()->setBold(true);
        $cr++;
        $sheet->setCellValue("A{$cr}", 'Obraty vyrovnány (Σ obrat MD = Σ obrat D): ' . $this->yesNo((bool) ($checks['turnover_balanced'] ?? false)));
        $cr++;
        $sheet->setCellValue("A{$cr}", 'Shoda s obratem deníku (deník MD ' . $this->czMoney((float) ($checks['journal_turnover_md'] ?? 0))
            . ' / D ' . $this->czMoney((float) ($checks['journal_turnover_d'] ?? 0)) . '): ' . $this->yesNo((bool) ($checks['matches_journal'] ?? false)));
        $cr++;
        $sheet->setCellValue("A{$cr}", 'Bilanční kontinuita počátečních stavů (Σ PS MD = Σ PS D): ' . $this->yesNo((bool) ($checks['opening_balanced'] ?? false)));
        if ((int) ($data['draft_count'] ?? 0) > 0) {
            $cr++;
            $sheet->setCellValue("A{$cr}", 'V rozsahu je ' . (int) $data['draft_count'] . ' nezaúčtovaných konceptů — nejsou zahrnuty.');
            $sheet->getStyle("A{$cr}")->getFont()->setItalic(true);
        }

        return $this->out($ss, 'obratova-predvaha-' . $fy . '.xlsx');
    }

    /**
     * Inventarizace rozvahových účtů (§29–30 ZoÚ) a časové rozlišení. Z {@see BalanceInventoryService::buildWithSaved()}
     * jde vyplněný protokol se skutečným stavem, rozdílem, poznámkou a podpisy; nenapočítaný
     * účet má pole prázdná k ručnímu doplnění. Hodnoty protokolu jsou orientované jako na
     * obrazovce, ne jako MD − D, jinak by podepsaný rozdíl pasivního účtu měl opačné znaménko.
     *
     * @param array<string,mixed> $data výstup BalanceInventoryService::build() nebo buildWithSaved()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function balanceInventory(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $fy = (string) ($data['period']['fiscal_year'] ?? '');
        $title = (string) ($data['report_title'] ?? 'Inventarizace rozvahových účtů');
        $sheet->setTitle(mb_substr($title, 0, 31));
        $sheet->setCellValue('A1', $title . ' k rozvahovému dni ' . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $inv = $data['inventory'] ?? null;
        $sheet->setCellValueExplicit('A5', sprintf(
            'Odpovědná osoba: %s · Datum inventury: %s · Protokol: %s · Stav: %s',
            (string) (($inv['responsible_person'] ?? '') ?: '_________________'),
            ($inv['inventory_date'] ?? null) ? $this->czDate((string) $inv['inventory_date']) : '_________________',
            (string) (($inv['protocol_ref'] ?? '') ?: '_________________'),
            match ($inv['status'] ?? 'not_started') {
                'completed' => 'dokončeno',
                'in_progress' => 'rozpracováno',
                default => 'bez uložené inventury',
            },
        ), DataType::TYPE_STRING);
        $sheet->getStyle('A5')->getFont()->setItalic(true);
        if (($inv['note'] ?? null) !== null) {
            $sheet->setCellValueExplicit('A6', 'Poznámka: ' . (string) $inv['note'], DataType::TYPE_STRING);
        }

        $headers = ['Účet', 'Název', 'Strana', 'KZ MD', 'KZ D', 'Skutečný stav', 'Rozdíl', 'Vyřešeno', 'Poznámka', 'Způsob doložení'];
        $cols = count($headers);
        $head = 7;
        $this->headerRow($sheet, $head, $headers);

        $sideLabel = static fn (array $row): string => array_key_exists('normal_side', $row)
            ? match ($row['normal_side']) { 'debit' => 'MD', 'credit' => 'Dal', default => '±' }
            : '';
        $r = $head + 1;
        foreach ($data['protocol_rows'] ?? $data['rows'] ?? [] as $row) {
            $kind = (string) ($row['kind'] ?? 'account');
            $sheet->setCellValueExplicit([1, $r], ($kind === 'analytic' ? '    ' : '') . (string) $row['account_code'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], $sideLabel($row), DataType::TYPE_STRING);
            $sheet->setCellValue([4, $r], (float) $row['ks_md']);
            $sheet->setCellValue([5, $r], (float) $row['ks_d']);
            if (($row['counted_display'] ?? null) !== null) {
                $sheet->setCellValue([6, $r], (float) $row['counted_display']);
                $sheet->setCellValue([7, $r], (float) $row['difference_display']);
            } else {
                $sheet->setCellValueExplicit([6, $r], '', DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([7, $r], '', DataType::TYPE_STRING);
            }
            $sheet->setCellValueExplicit([8, $r], array_key_exists('resolved', $row) ? ($row['resolved'] ? 'ano' : 'ne') : '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([9, $r], (string) ($row['item_note'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([10, $r], (string) $row['documentation_hint'], DataType::TYPE_STRING);
            if ($kind === 'synthetic') {
                $this->boldRow($sheet, $r, $cols);
            }
            $r++;
        }

        $t = $data['totals'] ?? [];
        $sheet->setCellValue([1, $r], 'CELKEM (' . (int) ($data['count'] ?? 0) . ' účtů)');
        $sheet->setCellValue([4, $r], (float) ($t['ks_md'] ?? 0));
        $sheet->setCellValue([5, $r], (float) ($t['ks_d'] ?? 0));
        $this->boldRow($sheet, $r, $cols);
        $this->finishTable($sheet, $head, $r, $cols, 4);

        $nr = $r + 2;
        if ((int) ($data['draft_count'] ?? 0) > 0) {
            $sheet->setCellValue("A{$nr}", 'V období je ' . (int) $data['draft_count'] . ' nezaúčtovaných konceptů — nejsou zahrnuty do zůstatků.');
            $sheet->getStyle("A{$nr}")->getFont()->setItalic(true);
            $nr++;
        }
        if (($inv['status'] ?? 'not_started') === 'not_started') {
            $sheet->setCellValue("A{$nr}", 'Podklad z účetních zůstatků. Doložte skutečný stav inventurním soupisem.');
            $sheet->getStyle("A{$nr}")->getFont()->setBold(true);
            $nr++;
        }
        if ($inv !== null) {
            $sheet->setCellValue("A{$nr}", 'Účetní zůstatky jsou v KZ MD a KZ D. Skutečný stav a rozdíl jsou na normální straně účtu; účet se stranou ± znaménkově (kladně MD, záporně Dal).');
            $nr++;
        }
        $nr++;
        $sheet->setCellValueExplicit("A{$nr}", 'Inventarizaci provedl (datum, podpis): ______________________________', DataType::TYPE_STRING);
        $nr += 2;
        $sheet->setCellValueExplicit("A{$nr}", 'Schválil, odpovědná osoba' . (($inv['responsible_person'] ?? '') !== '' && ($inv['responsible_person'] ?? null) !== null ? ' ' . (string) $inv['responsible_person'] : '') . ' (datum, podpis): ______________________________', DataType::TYPE_STRING);

        return $this->out($ss, 'inventarizace-uctu-' . $fy . '.xlsx');
    }

    /**
     * Soupis otevřených položek k inventarizaci.
     *
     * @param array<string,mixed> $data výstup OpenItemsService::listing()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function openItemsList(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $sheet->setTitle('Otevřené položky');
        $sheet->setCellValue('A1', 'Soupis otevřených položek k ' . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);
        $sheet->setCellValue('A5', 'Zůstatek účtu je se znaménkem podle typu účtu.');

        $headers = ['Účet', 'Datum', 'Doklad', 'Popis', 'Partner', 'VS', 'Protiúčet', 'Okruh', 'Otevřeno MD', 'Otevřeno Dal'];
        $cols = count($headers);
        $head = 7;
        $this->headerRow($sheet, $head, $headers);
        $r = $head + 1;
        foreach ($data['accounts'] ?? [] as $acc) {
            $sheet->setCellValueExplicit([1, $r], (string) $acc['account']['code'] . ' ' . (string) $acc['account']['name'], DataType::TYPE_STRING);
            $this->boldRow($sheet, $r, $cols);
            $r++;
            foreach ($acc['items'] as $item) {
                $sheet->setCellValueExplicit([1, $r], (string) $item['account_code'], DataType::TYPE_STRING);
                $sheet->setCellValue([2, $r], $this->czDate((string) $item['entry_date']));
                $sheet->setCellValueExplicit([3, $r], (string) $item['document_no'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([4, $r], (string) $item['description'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([5, $r], (string) ($item['partner'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([6, $r], (string) ($item['variable_symbol'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([7, $r], (string) ($item['counter_accounts'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([8, $r], !empty($item['pairing_id']) ? '#' . $item['pairing_id'] : '', DataType::TYPE_STRING);
                $sheet->setCellValue([$item['side'] === 'debit' ? 9 : 10, $r], (float) $item['open_amount']);
                $r++;
            }
            $sheet->setCellValue([1, $r], 'Celkem ' . (string) $acc['account']['code'] . ' · otevřených položek ' . (int) $acc['open_count']
                . ' · zůstatek účtu ' . $this->czMoney((float) $acc['balance_signed'])
                . ($acc['matches'] ? '' : ' · rozdíl proti zůstatku ' . $this->czMoney((float) $acc['difference'])));
            $sheet->setCellValue([9, $r], (float) $acc['open_md']);
            $sheet->setCellValue([10, $r], (float) $acc['open_d']);
            $this->boldRow($sheet, $r, $cols);
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, $cols, 9);

        return $this->out($ss, 'otevrene-polozky-' . $asOf . '.xlsx');
    }

    /**
     * Nevyúčtované zálohy k datu: řádky záloh, součty po měnách a srovnání se zálohovým účtem.
     *
     * @param array<string,mixed> $data výstup UnsettledAdvancesService::exportData()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function unsettledAdvances(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $issued = ($data['side'] ?? '') === UnsettledAdvancesService::SIDE_ISSUED;
        $sheet->setTitle($issued ? 'Vydané zálohy' : 'Přijaté zálohy');
        $sheet->setCellValue('A1', ($issued ? 'Nevyúčtované vydané zálohy k ' : 'Nevyúčtované přijaté zálohy k ') . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $recon = $data['reconciliation'] ?? null;
        if (is_array($recon)) {
            $sheet->setCellValue('A2', 'Zůstatek účtu ' . $recon['account_code'] . ': ' . $this->czMoney((float) $recon['balance'])
                . ' · zálohy na účtu celkem: ' . $this->czMoney((float) $recon['documents_total_czk'])
                . ($recon['matches'] ? ' · souhlasí' : ' · rozdíl ' . $this->czMoney((float) $recon['difference'])));
        }
        if (!empty($data['truncated'])) {
            $sheet->setCellValue('A3', 'Export obsahuje jen prvních ' . UnsettledAdvancesService::EXPORT_MAX_ROWS . ' řádků.');
        }

        $headers = ['Doklad', 'Interní číslo', $issued ? 'Odběratel' : 'Dodavatel', 'VS platby', 'Vystaveno', 'Splatnost', 'Měna',
            'Částka', 'Uhrazeno', 'Datum úhrady', 'Neuhrazeno', 'DDKP', 'Konečné faktury', 'Vyúčtováno', 'Zbývá',
            'Zbývá základ (DDKP)', 'Zbývá DPH (DDKP)', 'Zbývá na zálohovém účtu', 'Zbývá na účtu v Kč', 'Stáří (dny)', 'Stav'];
        $cols = count($headers);
        $head = 5;
        $this->headerRow($sheet, $head, $headers);
        $r = $head + 1;
        $money = static function (Worksheet $sheet, int $col, int $row, mixed $v): void {
            if ($v !== null) {
                $sheet->setCellValue([$col, $row], (float) $v);
            }
        };
        foreach ($data['items'] ?? [] as $item) {
            $sheet->setCellValueExplicit([1, $r], (string) $item['number'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) ($item['internal_number'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) $item['partner_name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($item['payment_vs'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue([5, $r], $this->czDate((string) $item['issue_date']));
            $sheet->setCellValue([6, $r], $this->czDate((string) $item['due_date']));
            $sheet->setCellValueExplicit([7, $r], (string) $item['currency'], DataType::TYPE_STRING);
            $money($sheet, 8, $r, $item['amount']);
            $money($sheet, 9, $r, $item['paid']);
            $sheet->setCellValue([10, $r], $this->czDate((string) ($item['paid_on'] ?? '')));
            $money($sheet, 11, $r, $item['unpaid']);
            $sheet->setCellValueExplicit([12, $r], implode(', ', array_column($item['tax_documents'], 'number')), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([13, $r], implode(', ', array_column($item['finals'], 'number')), DataType::TYPE_STRING);
            $money($sheet, 14, $r, $item['drawn']);
            $money($sheet, 15, $r, $item['remaining']);
            $money($sheet, 16, $r, $item['remaining_base']);
            $money($sheet, 17, $r, $item['remaining_vat']);
            $money($sheet, 18, $r, $item['remaining_on_account']);
            $money($sheet, 19, $r, $item['remaining_czk']);
            $sheet->setCellValue([20, $r], (int) $item['age_days']);
            $sheet->setCellValueExplicit([21, $r], UnsettledAdvancesService::stateLabel((string) $item['state']), DataType::TYPE_STRING);
            $r++;
        }
        foreach ($data['totals'] ?? [] as $t) {
            $sheet->setCellValueExplicit([1, $r], 'Celkem ' . $t['currency'] . ' (' . (int) $t['count'] . ')', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([7, $r], (string) $t['currency'], DataType::TYPE_STRING);
            $money($sheet, 8, $r, $t['amount']);
            $money($sheet, 9, $r, $t['paid']);
            $money($sheet, 11, $r, $t['unpaid']);
            $money($sheet, 14, $r, $t['drawn']);
            $money($sheet, 15, $r, $t['remaining']);
            $money($sheet, 16, $r, $t['remaining_base']);
            $money($sheet, 17, $r, $t['remaining_vat']);
            $money($sheet, 18, $r, $t['remaining_on_account']);
            $money($sheet, 19, $r, $t['remaining_czk']);
            $this->boldRow($sheet, $r, $cols);
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, $cols, 8);

        return $this->out($ss, UnsettledAdvancesService::exportFilename((string) ($data['side'] ?? ''), $asOf) . '.xlsx');
    }

    /**
     * Inventarizace dlouhodobého majetku k rozvahovému dni (§29–30 ZoÚ, uzávěrkový
     * balíček #33) — soupis karet majetku s pořizovací cenou, oprávkami a ZC.
     *
     * @param array<string,mixed> $data výstup AssetInventoryReportService::build()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function assetInventory(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $fy = (string) ($data['period']['fiscal_year'] ?? '');
        $sheet->setTitle('Dlouhodobý majetek');
        $sheet->setCellValue('A1', 'Inventarizace dlouhodobého majetku k rozvahovému dni ' . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $headers = ['Inv. číslo', 'Název', 'Pořízeno', 'Zařazeno', 'Pořizovací cena', 'Oprávky', 'Zůstatková cena', 'Stav'];
        $cols = count($headers);
        $head = 6;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['rows'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) ($row['inventory_number'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], $this->czDate((string) $row['acquisition_date']), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], $this->czDate((string) ($row['put_into_use_date'] ?? '')), DataType::TYPE_STRING);
            $sheet->setCellValue([5, $r], (float) $row['input_price']);
            $sheet->setCellValue([6, $r], (float) $row['acc_amount']);
            $sheet->setCellValue([7, $r], (float) $row['net_book_value']);
            $sheet->setCellValueExplicit([8, $r], (string) $row['status'], DataType::TYPE_STRING);
            $r++;
        }

        $t = $data['totals'] ?? [];
        $sheet->setCellValue([1, $r], 'CELKEM (' . (int) ($data['count'] ?? 0) . ' karet)');
        $sheet->setCellValue([5, $r], (float) ($t['input_price'] ?? 0));
        $sheet->setCellValue([6, $r], (float) ($t['acc_amount'] ?? 0));
        $sheet->setCellValue([7, $r], (float) ($t['net_book_value'] ?? 0));
        $this->boldRow($sheet, $r, $cols);
        $this->finishTable($sheet, $head, $r, $cols, 5);

        return $this->out($ss, 'inventarizace-majetku-' . $fy . '.xlsx');
    }

    /**
     * @param array<string,mixed> $data výstup AccountStatementService::build()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function accountStatement(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $acc = $data['account'] ?? [];
        $code = (string) ($acc['code'] ?? '');
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        $sheet->setTitle('Opis účtu ' . $code);
        $sheet->setCellValue('A1', 'Opis účtu ' . $code . ' — ' . (string) ($acc['name'] ?? ''));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', 'Období: ' . $this->czDate($from) . ' – ' . $this->czDate($to));
        $sheet->setCellValue('A3', 'Počáteční zůstatek: ' . $this->czMoney((float) ($data['opening_balance_signed'] ?? $data['opening_balance'] ?? 0))
            . ' · zůstatek se znaménkem podle typu účtu');
        $filter = $data['counter_filter'] ?? null;
        $notes = $data['scope_notes'] ?? [];
        if ($filter !== null) {
            $notes[] = 'Filtr protiúčtu: ' . (string) $filter['account_code'] . ' ' . (string) $filter['name'];
        }
        if ($notes !== []) {
            $sheet->setCellValueExplicit('A4', implode(' · ', $notes), DataType::TYPE_STRING);
        }

        $headers = ['Datum', 'Doklad', 'Popis', 'Partner', 'VS', 'Protiúčet', 'MD', 'D', 'Zůstatek', 'Okruh'];
        $cols = count($headers);
        $head = 5;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['items'] ?? [] as $item) {
            $sheet->setCellValue([1, $r], $this->czDate((string) $item['entry_date']));
            $sheet->setCellValueExplicit([2, $r], (string) $item['document_no'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) $item['description'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($item['partner'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([5, $r], (string) ($item['variable_symbol'] ?? ''), DataType::TYPE_STRING);
            // Jednoduchý zápis: složený zápis M : N, který nejde rozložit, nese značku.
            $counterLabel = (string) ($item['counter_accounts'] ?? '') . (($item['pair_status'] ?? null) === JournalLineContext::PAIR_STATUS_COMPOSITE ? ' (M : N)' : '');
            $sheet->setCellValueExplicit([6, $r], $counterLabel, DataType::TYPE_STRING);
            if (($item['side'] ?? '') === 'debit') {
                $sheet->setCellValue([7, $r], (float) $item['amount']);
            } else {
                $sheet->setCellValue([8, $r], (float) $item['amount']);
            }
            $sheet->setCellValue([9, $r], (float) ($item['balance_signed'] ?? $item['balance']));
            if (!empty($item['balance_unusual'])) {
                $sheet->getStyle([9, $r])->getFont()->getColor()->setRGB('B91C1C');
            }
            if (!empty($item['pairing_id'])) {
                $sheet->setCellValueExplicit([10, $r], '#' . $item['pairing_id'], DataType::TYPE_STRING);
            }
            $r++;
        }

        $sheet->setCellValue([1, $r], 'Obraty / konečný zůstatek');
        $sheet->setCellValue([7, $r], (float) ($data['turnover_md'] ?? 0));
        $sheet->setCellValue([8, $r], (float) ($data['turnover_d'] ?? 0));
        $sheet->setCellValue([9, $r], (float) ($data['closing_balance_signed'] ?? $data['closing_balance'] ?? 0));
        $this->boldRow($sheet, $r, $cols);

        $this->finishTable($sheet, $head, $r, $cols, 7);

        if (($data['counter_totals'] ?? []) !== []) {
            $tr = $r + 2;
            $sheet->setCellValue("A{$tr}", ($data['layout'] ?? null) === 'pairs'
                ? 'Součty podle protiúčtu (dvojice jednoduchého zápisu celou částkou, starší zápisy po dílech, M : N poměrem)'
                : 'Součty podle protiúčtu (dvojice se shodnou částkou patří své dvojici, ostatní řádky se dělí poměrem)');
            $sheet->getStyle("A{$tr}")->getFont()->setBold(true);
            $tr++;
            foreach ($data['counter_totals'] as $row) {
                $sheet->setCellValueExplicit([6, $tr], (string) ($row['account_code'] ?? 'bez protiúčtu'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $tr], (string) ($row['name'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValue([7, $tr], (float) $row['md']);
                $sheet->setCellValue([8, $tr], (float) $row['d']);
                $tr++;
            }
        }

        if (isset($data['dimension_breakdown'])) {
            $this->accountStatementDimensionSheet($ss->createSheet(), $data['dimension_breakdown'], $notes);
            $ss->setActiveSheetIndex(0);
        }

        return $this->out($ss, 'opis-uctu-' . $code . '-' . $from . '-' . $to . '.xlsx');
    }

    private function accountStatementDimensionSheet(Worksheet $sheet, array $breakdown, array $notes): void
    {
        $sheet->setTitle('Rozpad podle dimenze');
        $sheet->setCellValueExplicit('A1', 'Rozpad podle: ' . $breakdown['type_name'], DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true);
        if ($notes !== []) {
            $sheet->setCellValueExplicit('A2', implode(' · ', $notes), DataType::TYPE_STRING);
        }
        if (!$breakdown['matches']) {
            $sheet->setCellValue('A3', 'Součet rozpadu nesouhlasí se součtem výpisu účtu.');
            $sheet->getStyle('A3')->getFont()->getColor()->setRGB('B91C1C');
        }
        $head = 4;
        $this->headerRow($sheet, $head, ['Hodnota dimenze', 'Počáteční stav', 'Obrat MD', 'Obrat D', 'Konečný stav']);
        $r = $head + 1;
        $rows = [...$breakdown['rows'], $breakdown['totals'] + ['value_id' => null]];
        foreach ($rows as $index => $row) {
            $label = $row['value_id'] !== null ? trim($row['code'] . ' ' . $row['name'])
                : ($index === array_key_last($rows) ? 'Celkem' : 'Bez dimenze');
            $sheet->setCellValueExplicit([1, $r], $label, DataType::TYPE_STRING);
            $sheet->fromArray([$row['opening_balance_signed'], $row['turnover_md'], $row['turnover_d'], $row['closing_balance_signed']], null, 'B' . $r, true);
            $r++;
        }
        $this->boldRow($sheet, $r - 1, 5);
        $this->finishTable($sheet, $head, $r - 1, 5, 2);
        $sheet->getStyle("B" . ($head + 1) . ":E" . ($r - 1))->getNumberFormat()->setFormatCode('#,##0.00');
    }

    /**
     * @param array<string,mixed> $data výstup FinancialStatementService::balanceSheet()
     * @param 'czk'|'thousands' $unit pracovní Kč (default) / celé tisíce Kč (§4/3 vyhl. 500/2002, F4 R17)
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function balanceSheet(array $data, string $unit = 'czk'): array
    {
        if (Statement504Presentation::accepts($data)) return (new Statement504XlsxExporter())->export($data, $unit, 'balance');
        StatementExportPolicy::assertSupported($data);
        $thousands = $unit === 'thousands';
        if ($thousands) {
            foreach ($data['assets'] ?? [] as $i => $row) {
                foreach (['gross', 'correction', 'net', 'prev_net'] as $k) {
                    $data['assets'][$i][$k] = $this->toThousands($row[$k] ?? 0);
                }
            }
            foreach ($data['liabilities'] ?? [] as $i => $row) {
                foreach (['amount', 'prev_amount'] as $k) {
                    $data['liabilities'][$i][$k] = $this->toThousands($row[$k] ?? 0);
                }
            }
            foreach (['assets_net', 'liabilities_total'] as $k) {
                if (isset($data['checks'][$k])) {
                    $data['checks'][$k] = $this->toThousands($data['checks'][$k]);
                }
            }
        }

        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $sheet->setTitle('Rozvaha');
        $sheet->setCellValue('A1', 'ROZVAHA ' . $this->scopeLabel((string) ($data['scope'] ?? 'full')) . ' k ' . $this->czDate($asOf)
            . ($thousands ? ' (v celých tisících Kč)' : ' (v Kč)'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);
        $this->dimensionLine($sheet, 'A5', $data);
        $this->accrualSpreadLine($sheet, 'A5', $data);

        $head = 6;
        $headers = ['Označení', 'Položka', 'Brutto', 'Korekce', 'Netto', 'Minulé obd.'];
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['assets'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) $row['display_code'], DataType::TYPE_STRING);
            $sheet->setCellValue([2, $r], str_repeat('    ', (int) $row['level']) . (string) $row['label']);
            $sheet->setCellValue([3, $r], (float) $row['gross']);
            $sheet->setCellValue([4, $r], (float) $row['correction']);
            $sheet->setCellValue([5, $r], (float) $row['net']);
            $sheet->setCellValue([6, $r], (float) $row['prev_net']);
            if (($row['row_type'] ?? 'detail') !== 'detail') {
                $this->boldRow($sheet, $r, 6);
            }
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, 6, 3);

        $head2 = $r + 1;
        $headers2 = ['Označení', 'Položka', 'Běžné obd.', 'Minulé obd.'];
        $this->headerRow($sheet, $head2, $headers2);

        $r = $head2 + 1;
        foreach ($data['liabilities'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) $row['display_code'], DataType::TYPE_STRING);
            $sheet->setCellValue([2, $r], str_repeat('    ', (int) $row['level']) . (string) $row['label']);
            $sheet->setCellValue([3, $r], (float) $row['amount']);
            $sheet->setCellValue([4, $r], (float) $row['prev_amount']);
            if (($row['row_type'] ?? 'detail') !== 'detail') {
                $this->boldRow($sheet, $r, 4);
            }
            $r++;
        }
        $this->finishTable($sheet, $head2, $r - 1, 4, 3);

        $checks = $data['checks'] ?? [];
        $cr = $r + 1;
        $sheet->setCellValue("A{$cr}", 'Kontrola: AKTIVA netto ' . $this->czAmount((float) ($checks['assets_net'] ?? 0), $thousands)
            . ' = PASIVA ' . $this->czAmount((float) ($checks['liabilities_total'] ?? 0), $thousands) . ': ' . $this->yesNo((bool) ($checks['balanced'] ?? false)));
        $sheet->getStyle("A{$cr}")->getFont()->setBold(true);
        if ($thousands) {
            $cr++;
            $sheet->setCellValue("A{$cr}", self::THOUSANDS_NOTE);
            $sheet->getStyle("A{$cr}")->getFont()->setItalic(true);
        }

        return $this->out($ss, 'rozvaha-' . $asOf . '.xlsx');
    }

    /**
     * Přehled o peněžních tocích (§ 18/2 ZoÚ) — souhrn + rozpis po činnostech.
     *
     * Volbu jednotky `thousands` tahle sestava nemá: peněžní toky se sestavují v Kč
     * a zaokrouhlení na tisíce by rozbilo právě tu rovnici, kvůli které výkaz existuje
     * (počáteční stav + čistý tok = konečný stav).
     *
     * @param array<string,mixed> $data výstup CashFlowStatementService::build() + `entity`
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function cashFlow(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $from = (string) ($data['period']['starts_on'] ?? '');
        $to = (string) ($data['period']['ends_on'] ?? '');
        $sheet->setTitle('Peněžní toky');
        $sheet->setCellValue('A1', 'PŘEHLED O PENĚŽNÍCH TOCÍCH za ' . $this->czDate($from) . ' – ' . $this->czDate($to) . ' (v Kč)');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $head = 6;
        $this->headerRow($sheet, $head, ['Položka', 'Částka']);
        $summary = [
            ['P. Počáteční stav peněžních prostředků', (float) ($data['opening'] ?? 0), true],
            ['Z. Čistý peněžní tok z provozní činnosti', (float) ($data['operating'] ?? 0), false],
            ['A. Čistý peněžní tok z investiční činnosti', (float) ($data['investing'] ?? 0), false],
            ['B. Čistý peněžní tok z finanční činnosti', (float) ($data['financing'] ?? 0), false],
            ['N. Nezařazeno', (float) ($data['unclassified'] ?? 0), false],
            ['F. Čisté zvýšení / snížení peněžních prostředků', (float) ($data['net_change'] ?? 0), true],
            ['R. Konečný stav peněžních prostředků', (float) ($data['closing'] ?? 0), true],
        ];
        $r = $head + 1;
        foreach ($summary as [$label, $value, $strong]) {
            $sheet->setCellValue([1, $r], $label);
            $sheet->setCellValue([2, $r], $value);
            if ($strong) {
                $this->boldRow($sheet, $r, 2);
            }
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, 2, 2);

        $groups = [
            'operating'    => 'Provozní činnost',
            'investing'    => 'Investiční činnost',
            'financing'    => 'Finanční činnost',
            'unclassified' => 'Nezařazeno',
        ];
        foreach ($groups as $key => $label) {
            $rows = $data['breakdown'][$key] ?? [];
            if (!is_array($rows) || $rows === []) {
                continue;
            }
            $r++;
            $sheet->setCellValue([1, $r], $label);
            $this->boldRow($sheet, $r, 3);
            $head2 = ++$r;
            $this->headerRow($sheet, $head2, ['Účet', 'Položka', 'Částka']);
            $r = $head2 + 1;
            foreach ($rows as $row) {
                $sheet->setCellValueExplicit([1, $r], (string) $row['account_code'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
                $sheet->setCellValue([3, $r], (float) $row['amount']);
                $r++;
            }
            $this->finishTable($sheet, $head2, $r - 1, 3, 3);
        }

        $r += 2;
        $sheet->setCellValue("A{$r}", 'Kontrola: počáteční stav + čistý tok = konečný stav: '
            . $this->yesNo((bool) ($data['reconciles'] ?? false)));
        $sheet->getStyle("A{$r}")->getFont()->setBold(true);

        return $this->out($ss, 'penezni-toky-' . $from . '.xlsx');
    }

    /**
     * Přehled o změnách vlastního kapitálu (§ 18/2 ZoÚ, § 44 vyhl. 500/2002 Sb.).
     *
     * @param array<string,mixed> $data výstup EquityChangesStatementService::build() + `entity`
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function equityChanges(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $from = (string) ($data['period']['starts_on'] ?? '');
        $to = (string) ($data['period']['ends_on'] ?? '');
        $sheet->setTitle('Změny vlastního kapitálu');
        $sheet->setCellValue('A1', 'PŘEHLED O ZMĚNÁCH VLASTNÍHO KAPITÁLU za ' . $this->czDate($from) . ' – ' . $this->czDate($to) . ' (v Kč)');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $head = 6;
        $this->headerRow($sheet, $head, ['Účet', 'Složka', 'Počáteční stav', 'Zvýšení', 'Snížení', 'Konečný stav']);

        $r = $head + 1;
        foreach ($data['rows'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) $row['account_code'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValue([3, $r], (float) $row['opening']);
            $sheet->setCellValue([4, $r], (float) $row['increase']);
            $sheet->setCellValue([5, $r], (float) $row['decrease']);
            $sheet->setCellValue([6, $r], (float) $row['closing']);
            $r++;
        }

        $totals = $data['totals'] ?? [];
        $sheet->setCellValue([2, $r], 'Celkem');
        $sheet->setCellValue([3, $r], (float) ($totals['opening'] ?? 0));
        $sheet->setCellValue([4, $r], (float) ($totals['increase'] ?? 0));
        $sheet->setCellValue([5, $r], (float) ($totals['decrease'] ?? 0));
        $sheet->setCellValue([6, $r], (float) ($totals['closing'] ?? 0));
        $this->boldRow($sheet, $r, 6);
        $this->finishTable($sheet, $head, $r, 6, 3);

        $cr = $r + 2;
        $sheet->setCellValue("A{$cr}", 'Kontrola po složkách (PS + zvýšení − snížení = KS): '
            . $this->yesNo((bool) ($data['reconciles'] ?? false)));
        $sheet->getStyle("A{$cr}")->getFont()->setBold(true);

        return $this->out($ss, 'zmeny-vlastniho-kapitalu-' . $from . '.xlsx');
    }

    /**
     * @param array<string,mixed> $data výstup FinancialStatementService::incomeStatement()
     * @param 'czk'|'thousands' $unit pracovní Kč (default) / celé tisíce Kč (§4/3 vyhl. 500/2002, F4 R17)
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function incomeStatement(array $data, string $unit = 'czk'): array
    {
        if (Statement504Presentation::accepts($data)) return (new Statement504XlsxExporter())->export($data, $unit, 'profit_loss');
        StatementExportPolicy::assertSupported($data);
        $thousands = $unit === 'thousands';
        if ($thousands) {
            foreach ($data['rows'] ?? [] as $i => $row) {
                foreach (['amount', 'prev_amount'] as $k) {
                    $data['rows'][$i][$k] = $this->toThousands($row[$k] ?? 0);
                }
            }
            foreach (['profit_current', 'net_turnover'] as $k) {
                if (isset($data['checks'][$k])) {
                    $data['checks'][$k] = $this->toThousands($data['checks'][$k]);
                }
            }
        }

        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        // Metoda slouží OBĚMA členěním výsledovky — účelové má jiné řádky i jinou přílohu
        // vyhlášky, takže se musí poznat i z hlavičky sešitu.
        $isPurpose = ($data['statement_type'] ?? '') === 'income_statement_purpose';
        $sheet->setTitle($isPurpose ? 'VZZ účelové' : 'Výkaz zisku a ztráty');
        $sheet->setCellValue('A1', 'VÝKAZ ZISKU A ZTRÁTY ' . $this->scopeLabel((string) ($data['scope'] ?? 'full'))
            . ($isPurpose ? ', účelové členění' : ', druhové členění')
            . ' ke dni ' . $this->czDate($asOf)
            . ($thousands ? ' (v celých tisících Kč)' : ' (v Kč)'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);
        $this->dimensionLine($sheet, 'A5', $data);
        $this->accrualSpreadLine($sheet, 'A5', $data);

        $head = 6;
        $headers = ['Označení', 'Položka', 'Běžné obd.', 'Minulé obd.'];
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['rows'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) $row['display_code'], DataType::TYPE_STRING);
            $sheet->setCellValue([2, $r], str_repeat('    ', max(0, (int) $row['level'] - 1)) . (string) $row['label']);
            $sheet->setCellValue([3, $r], (float) $row['amount']);
            $sheet->setCellValue([4, $r], (float) $row['prev_amount']);
            if (($row['row_type'] ?? 'detail') !== 'detail') {
                $this->boldRow($sheet, $r, 4);
            }
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, 4, 3);

        $checks = $data['checks'] ?? [];
        $cr = $r + 1;
        $sheet->setCellValue("A{$cr}", 'Výsledek hospodaření za účetní období: ' . $this->czAmount((float) ($checks['profit_current'] ?? 0), $thousands));
        $cr++;
        $sheet->setCellValue("A{$cr}", 'Čistý obrat za účetní období: ' . $this->czAmount((float) ($checks['net_turnover'] ?? 0), $thousands));
        if ($thousands) {
            $cr++;
            $sheet->setCellValue("A{$cr}", self::THOUSANDS_NOTE);
            $sheet->getStyle("A{$cr}")->getFont()->setItalic(true);
        }

        return $this->out($ss, 'vysledovka-' . $asOf . '.xlsx');
    }

    private const ACCOUNT_CLASS_LABELS = [
        '0' => 'Dlouhodobý majetek',
        '1' => 'Zásoby',
        '2' => 'Krátkodobý finanční majetek a peněžní prostředky',
        '3' => 'Zúčtovací vztahy',
        '4' => 'Kapitálové účty a dlouhodobé závazky',
    ];

    private const ACCOUNT_RESULT_LABELS = [
        'operating_profit'  => 'Provozní výsledek hospodaření',
        'financial_profit'  => 'Finanční výsledek hospodaření',
        'profit_before_tax' => 'Výsledek hospodaření před zdaněním',
        'profit_after_tax'  => 'Výsledek hospodaření po zdanění',
        'profit_row'        => 'Výsledek hospodaření',
    ];

    private const ACCOUNT_SECTION_LABELS = [
        'operating'  => 'Provozní činnost',
        'financial'  => 'Finanční činnost',
        'unassigned' => 'Účty nezařazené ve výkazu',
        'tax'        => 'Daň z příjmů',
        'transfer'   => 'Převod podílu na výsledku hospodaření společníkům',
    ];

    /**
     * Rozvaha nebo výsledovka po účtech (pracovní sestava, ne zákonný výkaz) ve stejném tvaru
     * jako na obrazovce: řádky `columns.*.lines` z {@see StatementAccountColumns} beze změny.
     *
     * @param array<string,mixed> $data výstup FinancialStatementService::accountView() se sloupci
     * @param 'balance'|'profit_loss' $part
     * @param 'czk'|'thousands' $unit
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function accountView(array $data, string $part, string $unit = 'czk'): array
    {
        if (Statement504Presentation::accepts($data)) return (new Statement504XlsxExporter())->export($data, $unit, $part);
        StatementExportPolicy::assertSupported($data);
        $columns = $data['columns'] ?? throw new \LogicException('Export po účtech potřebuje sloupcový pohled.');
        $thousands = $unit === 'thousands';
        $amount = fn (float|int $v): float|int => $thousands ? $this->toThousands($v) : (float) $v;

        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $isBalance = $part === 'balance';
        $sheet->setTitle($isBalance ? 'Rozvaha po účtech' : 'Výsledovka po účtech');
        $sheet->setCellValue('A1', ($isBalance ? 'ROZVAHA PO ÚČTECH' : 'VÝSLEDOVKA PO ÚČTECH')
            . ' ke dni ' . $this->czDate($asOf) . ($thousands ? ' (v celých tisících Kč)' : ' (v Kč)'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);
        $sheet->setCellValue('A5', 'Zůstatky účtů před uzavřením účetních knih (bez uzávěrkového zápisu), se znaménkem podle typu účtu. Červeně = neobvyklá strana.'
            . (!empty($data['accrual_spread']['applied']) || !empty($data['inventory_valuation']['applied'])
                ? ' Žlutě a hvězdičkou = účet obsahuje úpravu mimo deník ('
                    . implode(', ', array_filter([
                        !empty($data['accrual_spread']['applied']) ? 'průběžné časové rozlišení a odpisy' : null,
                        !empty($data['inventory_valuation']['applied']) ? 'průběžné ocenění zásob' : null,
                    ])) . ').'
                : ''));
        $sheet->getStyle('A5')->getFont()->setSize(9)->setItalic(true);
        $this->dimensionLine($sheet, 'A6', $data);
        $this->accrualSpreadLine($sheet, 'A6', $data);

        $head = 8;
        $sheet->setCellValue([1, $head - 1], $isBalance ? 'AKTIVA' : 'NÁKLADY');
        $sheet->setCellValue([7, $head - 1], $isBalance ? 'PASIVA' : 'VÝNOSY');
        $sheet->getStyle('A' . ($head - 1) . ':L' . ($head - 1))->getFont()->setBold(true);
        $monthLabel = 'Obrat ' . substr((string) $columns['month_from'], 5, 2) . '/' . substr((string) $columns['month_from'], 0, 4);
        $ytdLabel = 'Obrat od ' . $this->czDate((string) $columns['ytd_from']);
        $side = ['Účet', 'Název', 'Počáteční stav', $monthLabel, $ytdLabel, 'Konečný stav'];
        $this->headerRow($sheet, $head, [...$side, ...$side]);

        $r = $head + 1;
        $writeAmounts = function (array $values, int $firstCol) use ($sheet, &$r, $amount): void {
            foreach (['ps', 'month', 'ytd', 'ks'] as $i => $k) {
                $sheet->setCellValue([$firstCol + $i, $r], $amount($values[$k]));
            }
        };
        $writeCell = function (?array $cell, int $firstCol) use ($sheet, &$r, $writeAmounts): void {
            if ($cell === null) {
                return;
            }
            if ($cell['kind'] === 'class') {
                $class = (string) $cell['class'];
                $sheet->setCellValueExplicit([$firstCol, $r], 'Třída ' . $class . ' · ' . (self::ACCOUNT_CLASS_LABELS[$class] ?? ''), DataType::TYPE_STRING);
            } else {
                $sheet->setCellValueExplicit([$firstCol, $r], ($cell['kind'] === 'analytic' ? '    ' : '') . (string) $cell['account_code']
                    . (isset($cell['spread']) ? ' *' : ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([$firstCol + 1, $r], (string) $cell['name'], DataType::TYPE_STRING);
            }
            if (isset($cell['spread']) && $cell['kind'] !== 'class') {
                $sheet->getStyle([$firstCol + 3, $r, $firstCol + 5, $r])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEF3C7');
            }
            $writeAmounts($cell, $firstCol + 2);
            if ($cell['kind'] !== 'analytic') {
                for ($c = $firstCol; $c < $firstCol + 6; $c++) {
                    if ($sheet->cellExists([$c, $r])) {
                        $sheet->getStyle([$c, $r])->getFont()->setBold(true);
                    }
                }
            }
            foreach (['ps' => 2, 'ks' => 5] as $k => $offset) {
                if (!empty($cell[$k . '_unusual'])) {
                    $sheet->getStyle([$firstCol + $offset, $r])->getFont()->getColor()->setRGB('B91C1C');
                }
            }
        };

        foreach ($columns[$isBalance ? 'balance' : 'profit_loss']['lines'] as $line) {
            switch ($line['kind']) {
                case 'cells':
                    $writeCell($line['left'], 1);
                    $writeCell($line['right'], 7);
                    break;
                case 'section':
                    $sheet->setCellValue([1, $r], self::ACCOUNT_SECTION_LABELS[(string) $line['key']] ?? (string) $line['key']);
                    $this->boldRow($sheet, $r, 12);
                    break;
                case 'total':
                    $sheet->setCellValue([1, $r], self::accountColumnsLabel($line, 'left'));
                    $writeAmounts($line['left'], 3);
                    $sheet->setCellValue([7, $r], self::accountColumnsLabel($line, 'right'));
                    $writeAmounts($line['right'], 9);
                    $this->boldRow($sheet, $r, 12);
                    break;
                case 'result':
                    $sheet->setCellValue([7, $r], $line['key'] === 'profit_row'
                        ? 'Výsledek hospodaření k ' . $this->czDate($asOf)
                        : (self::ACCOUNT_RESULT_LABELS[(string) $line['key']] ?? (string) $line['key']));
                    $writeAmounts($line['amounts'], 9);
                    $this->boldRow($sheet, $r, 12);
                    break;
            }
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, 12, 1);
        $sheet->getStyle("A{$head}:B" . ($r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $sheet->getStyle("G{$head}:H" . ($r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        if (empty($data['checks']['profit_matches'])) {
            $cr = $r + 1;
            $sheet->setCellValue("A{$cr}", 'Výsledek hospodaření z rozvahových účtů ('
                . $this->czMoney((float) ($data['checks']['profit_balance'] ?? 0))
                . ') se neshoduje s výsledkem z výsledkových účtů ('
                . $this->czMoney((float) ($data['checks']['profit_loss'] ?? 0)) . ').');
            $sheet->getStyle("A{$cr}")->getFont()->setBold(true);
        }

        return $this->out($ss, ($isBalance ? 'rozvaha' : 'vysledovka') . '-po-uctech-' . $asOf . '.xlsx');
    }

    /** @param array<string,mixed> $line */
    private static function accountColumnsLabel(array $line, string $side): string
    {
        return match ($line['key']) {
            'balance' => $side === 'left' ? 'Aktiva celkem' : 'Pasiva celkem',
            'balance_with_result' => $side === 'left' ? 'Aktiva celkem' : 'Pasiva s výsledkem hospodaření',
            'activities' => $side === 'left' ? 'Náklady celkem za všechny činnosti' : 'Výnosy celkem za všechny činnosti',
            default => $side === 'left' ? 'Náklady celkem' : 'Výnosy celkem',
        };
    }

    /**
     * Peněžní deník daňové evidence (Epic DE A3) — výstup CashJournalService::build().
     * List řádků (datum/doklad/protistrana/popis/příjem/výdaj/zůstatek/klasifikace),
     * pod nimi součtové kbelíky a prominentní blok blokujících varování (R10).
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function cashJournal(array $data): array
    {
        $labels = [
            'income_taxable' => 'Daňový příjem', 'income_exempt' => 'Osvobozený příjem',
            'income_nontax' => 'Nedaňový příjem', 'expense_taxable' => 'Daňový výdaj',
            'expense_nontax' => 'Nedaňový výdaj', 'transfer' => 'Převod',
            'private' => 'Soukromé', 'nezarazeno' => 'NEZAŘAZENO',
        ];
        $year = (string) ($data['year'] ?? '');

        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Peněžní deník');
        $sheet->setCellValue('A1', 'Peněžní deník — rok ' . $year);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', 'Období: ' . $this->czDate((string) ($data['from'] ?? '')) . ' – ' . $this->czDate((string) ($data['to'] ?? '')));

        $filtered = ($data['classification'] ?? null) !== null;
        if ($filtered) {
            $sheet->setCellValue('A3', 'Filtrovaný přehled — ' . $labels[$data['classification']]
                . '. Zobrazeno ' . $data['filtered_rows'] . ' z ' . $data['total_rows'] . ' pohybů. Zůstatky jsou za celý deník.');
            $sheet->mergeCells('A3:H3');
            $sheet->getStyle('A3')->getFont()->setBold(true);
            $sheet->getStyle('A3')->getAlignment()->setWrapText(true);
            $sheet->getRowDimension(3)->setRowHeight(32);
        }

        $warnings = $data['warnings'] ?? [];
        $head = 4;
        if (!empty($warnings)) {
            $sheet->setCellValue('A4', '⚠ Nezařazené pohyby (' . count($warnings) . ') — mimo daňový základ, riziko podhodnocení příjmu:');
            $sheet->getStyle('A4')->getFont()->setBold(true)->getColor()->setRGB('B91C1C');
            $wr = 5;
            foreach ($warnings as $w) {
                $line = ($w['blocking'] ?? false ? '● ' : '○ ')
                    . $this->czDate((string) ($w['date'] ?? ''))
                    . (isset($w['count']) ? ' (' . (int) $w['count'] . '×)' : '')
                    . ' ' . (string) ($w['message'] ?? '');
                $sheet->setCellValueExplicit("A{$wr}", $line, DataType::TYPE_STRING);
                $sheet->getStyle("A{$wr}")->getFont()->getColor()->setRGB('7F1D1D');
                $wr++;
            }
            $head = $wr + 1;
        }

        $headers = ['Datum', 'Doklad', 'Protistrana', 'Popis', 'Příjem', 'Výdaj', 'Zůstatek', 'Klasifikace', 'Číslo dodavatele'];
        $cols = count($headers);
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['rows'] ?? [] as $row) {
            $sheet->setCellValue([1, $r], $this->czDate((string) ($row['date'] ?? '')));
            $sheet->setCellValueExplicit([2, $r], (string) ($row['doc_no'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) ($row['partner'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($row['description'] ?? ''), DataType::TYPE_STRING);
            if (($row['income'] ?? null) !== null) {
                $sheet->setCellValue([5, $r], (float) $row['income']);
            }
            if (($row['expense'] ?? null) !== null) {
                $sheet->setCellValue([6, $r], (float) $row['expense']);
            }
            $sheet->setCellValue([7, $r], (float) ($row['running_balance'] ?? 0));
            $sheet->setCellValueExplicit([8, $r], $labels[$row['bucket'] ?? ''] ?? (string) ($row['bucket'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([9, $r], (string) ($row['vendor_doc_no'] ?? ''), DataType::TYPE_STRING);
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, $cols, 5);

        $t = $data['totals'] ?? [];
        $tr = $r + 1;
        $sheet->setCellValue("A{$tr}", $filtered ? 'Souhrn za celé období' : 'Součty za období');
        $sheet->getStyle("A{$tr}")->getFont()->setBold(true);
        foreach ([
            'Počáteční zůstatek' => (float) ($data['opening_balance'] ?? 0),
            'Daňové příjmy'      => (float) ($t['prijem_danovy'] ?? 0),
            'Osvobozené příjmy'  => (float) ($t['prijem_osvobozeny'] ?? 0),
            'Nedaňové příjmy'    => (float) ($t['prijem_nedanovy'] ?? 0),
            'Daňové výdaje'      => (float) ($t['vydaj_danovy'] ?? 0),
            'Nedaňové výdaje'    => (float) ($t['vydaj_nedanovy'] ?? 0),
            'Převody'            => (float) ($t['prevody'] ?? 0),
            'Soukromé'           => (float) ($t['private'] ?? 0),
            'Nezařazeno'         => (float) ($t['nezarazeno'] ?? 0),
            ...(!empty($data['balance_changes']) ? ['Změny počátečních stavů' => (float) $data['balance_adjustment']] : []),
            'Konečný zůstatek'   => (float) ($data['closing_balance'] ?? 0),
        ] as $label => $val) {
            $tr++;
            $sheet->setCellValue("A{$tr}", $label);
            $sheet->setCellValue("B{$tr}", $val);
            $sheet->getStyle("B{$tr}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
        $tr++;
        $sheet->setCellValue("A{$tr}", 'Daňový základ (příjmy − výdaje)');
        $sheet->setCellValue("B{$tr}", (float) ($t['net'] ?? 0));
        $sheet->getStyle("A{$tr}:B{$tr}")->getFont()->setBold(true);
        $sheet->getStyle("B{$tr}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        if (!empty($data['balance_changes'])) {
            $head = $tr + 2;
            $sheet->setCellValue("A{$head}", 'Změny počátečních stavů mimo příjmy a výdaje');
            $sheet->getStyle("A{$head}")->getFont()->setBold(true);
            $this->headerRow($sheet, ++$head, ['Platí od', 'Účet nebo pokladna', 'Měna', 'Původní stav v Kč', 'Nový stav v Kč', 'Rozdíl v Kč']);
            $r = $head;
            foreach ($data['balance_changes'] as $change) {
                ++$r;
                $sheet->setCellValue([1, $r], $this->czDate($change['effective_on']));
                $sheet->setCellValueExplicit([2, $r], $change['label'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $r], $change['currency'], DataType::TYPE_STRING);
                $sheet->setCellValue([4, $r], $change['previous_czk']);
                $sheet->setCellValue([5, $r], $change['amount_czk']);
                $sheet->setCellValue([6, $r], $change['difference_czk']);
            }
            $this->finishTable($sheet, $head, $r, 6, 4);
        }

        return $this->out($ss, 'penezni-denik-' . $year . '.xlsx');
    }

    /**
     * Pohledávky a závazky (Epic DE A3) — výstup ReceivablesPayablesService::build().
     * Řádky per (měna, strana, kbelík); nativní částky bez CZK přepočtu (R13). KPI pod tabulkou.
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function receivablesPayables(array $data): array
    {
        $bucketLabels = [
            'not_due' => 'Do splatnosti', '1-30' => '1–30 dní po splatnosti',
            '31-90' => '31–90 dní po splatnosti', '90+' => '90+ dní po splatnosti',
        ];

        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Pohledávky a závazky');
        $sheet->setCellValue('A1', 'Pohledávky a závazky');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', 'Aging podle splatnosti, nativně per měna (bez CZK přepočtu)');

        $head = 4;
        $headers = ['Strana', 'Měna', 'Kbelík', 'Počet', 'Částka'];
        $cols = count($headers);
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach (['receivables' => 'Pohledávky', 'payables' => 'Závazky'] as $side => $sideLabel) {
            foreach ($data[$side] ?? [] as $row) {
                $sheet->setCellValueExplicit([1, $r], $sideLabel, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([2, $r], (string) $row['currency'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $r], $bucketLabels[$row['bucket']] ?? (string) $row['bucket'], DataType::TYPE_STRING);
                $sheet->setCellValue([4, $r], (int) $row['count']);
                $sheet->setCellValue([5, $r], (float) $row['total']);
                $r++;
            }
        }
        $this->finishTable($sheet, $head, max($head, $r - 1), $cols, 4);

        $kpis = $data['kpis'] ?? [];
        $kr = $r + 1;
        $sheet->setCellValue("A{$kr}", 'Ukazatele');
        $sheet->getStyle("A{$kr}")->getFont()->setBold(true);
        foreach ([
            'DSO — průměrná doba inkasa (dní)'          => (float) ($kpis['dso']['avg_days'] ?? 0),
            'DPO — průměrná doba úhrady závazků (dní)'   => (float) ($kpis['dpo']['avg_days'] ?? 0),
            'Platební morálka (% včas)'                  => (float) ($kpis['punctuality']['on_time_pct'] ?? 0),
        ] as $label => $val) {
            $kr++;
            $sheet->setCellValue("A{$kr}", $label);
            $sheet->setCellValue("B{$kr}", $val);
            $sheet->getStyle("B{$kr}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        return $this->out($ss, 'pohledavky-zavazky.xlsx');
    }

    /**
     * Saldokonto / inventarizační protokol (audit 2026-07, D6/1) — výstup
     * SaldoService::build(). Per účet: blok konfrontace (zůstatek HK vs. Σ otevřených
     * položek + rozdíl) a rozpad otevřených položek per partner.
     *
     * `$flat` (task #2, D6/2 — plochý seznam dokladů): jeden list se všemi
     * otevřenými položkami napříč účty/partnery jako řádky (bez seskupení),
     * seřazený dle splatnosti — pracovní export k saldokontu, ne zákonný
     * inventarizační protokol (ten zůstává jen v grouped podobě, viz `saldo()`
     * bez příznaku a `SaldoPdfRenderer`).
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function saldo(array $data, bool $flat = false): array
    {
        return $flat ? $this->saldoFlat($data) : $this->saldoGrouped($data);
    }

    /**
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    private function saldoGrouped(array $data): array
    {
        $asOf = (string) ($data['as_of'] ?? '');
        $title = (string) ($data['report_title'] ?? 'Saldokonto');
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle(mb_substr($title, 0, 31));
        $sheet->setCellValue('A1', $title . ' — inventarizační protokol k ' . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $entity = $data['entity'] ?? [];
        $sheet->setCellValueExplicit('A2', (string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), DataType::TYPE_STRING);
        $sheet->setCellValue('A3', 'Sestaveno: ' . (string) ($entity['prepared_at'] ?? ''));
        $sheet->getStyle('A3')->getFont()->setSize(9)->setItalic(true);

        $headers = ['Doklad', 'Vystaveno', 'Splatnost', 'Dní po spl.', 'Částka', 'Uhrazeno', 'Zbývá (Kč)'];
        $cols = count($headers);
        $r = 5;

        foreach ($data['accounts'] ?? [] as $acc) {
            $account = $acc['account'] ?? [];
            $sheet->setCellValue("A{$r}", 'Účet ' . (string) ($account['code'] ?? '') . ' — ' . (string) ($account['name'] ?? ''));
            $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11);
            $r++;

            $matches = (bool) ($acc['matches'] ?? false);
            $sheet->setCellValue("A{$r}", 'Zůstatek HK: ' . $this->czMoney((float) ($acc['gl_balance'] ?? 0))
                . '  |  Σ otevřených položek: ' . $this->czMoney((float) ($acc['open_items_total'] ?? 0))
                . '  |  Rozdíl: ' . ($matches ? '✓ ' : '✗ ') . $this->czMoney((float) ($acc['difference'] ?? 0)));
            $sheet->getStyle("A{$r}")->getFont()->setBold(true)->getColor()->setRGB($matches ? '166534' : 'B91C1C');
            $r++;

            $head = $r;
            $this->headerRow($sheet, $head, $headers);
            $r++;

            $first = $r;
            foreach ($acc['partners'] ?? [] as $p) {
                $sheet->setCellValueExplicit([1, $r], (string) ($p['partner_name'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValue([7, $r], (float) ($p['total_remaining'] ?? 0));
                $this->boldRow($sheet, $r, $cols);
                $r++;
                foreach ($p['items'] ?? [] as $it) {
                    $ccy = (string) ($it['currency_code'] ?? 'CZK');
                    $docNo = (string) ($it['doc_no'] ?? '');
                    if ($ccy !== 'CZK') {
                        $docNo .= ' (' . $this->czMoney((float) ($it['amount_foreign'] ?? 0)) . ' ' . $ccy . ')';
                    }
                    [$docNo, $amount, $paid] = $this->saldoItemCells($it, $docNo);
                    $sheet->setCellValueExplicit([1, $r], $docNo, DataType::TYPE_STRING);
                    $sheet->setCellValue([2, $r], $this->czDate((string) ($it['issue_date'] ?? '')));
                    $sheet->setCellValue([3, $r], $this->czDate((string) ($it['due_date'] ?? '')));
                    $sheet->setCellValue([4, $r], (int) ($it['days_overdue'] ?? 0) > 0 ? (int) $it['days_overdue'] : '');
                    $sheet->setCellValue([5, $r], $amount);
                    $sheet->setCellValue([6, $r], $paid);
                    $sheet->setCellValue([7, $r], (float) ($it['remaining_czk'] ?? 0));
                    $r++;
                }
            }
            if ($r > $first) {
                $this->finishTable($sheet, $head, $r - 1, $cols, 4);
            }
            $r += 1; // mezera mezi účty
        }

        return $this->out($ss, 'saldokonto-' . $asOf . '.xlsx');
    }

    /**
     * Plochý seznam otevřených položek napříč účty/partnery (task #2, D6/2) —
     * jeden řádek na doklad, bez seskupení, seřazeno dle splatnosti (stejné
     * výchozí řazení jako flat pohled ve Saldokonto.vue).
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    /**
     * Popis a částky řádku saldokonta. Záloha čekající na vyúčtování nemá „částku
     * a úhradu" jako faktura: Částka = přijatá/poskytnutá platba, Uhrazeno = daň
     * z daňového dokladu k platbě a popis to řekne slovy. Zbývá (základ zálohy se
     * znaménkem) zůstává, aby součet seděl na hlavní knihu.
     *
     * @param array<string,mixed> $it
     * @return array{0:string, 1:float, 2:float}
     */
    private function saldoItemCells(array $it, string $docNo): array
    {
        if (($it['kind'] ?? 'document') !== 'advance_pending') {
            return [$docNo . (($it['kind'] ?? '') === 'overpaid' ? ' - přeplaceno' : ''), (float) ($it['booked_czk'] ?? 0), (float) ($it['paid_czk'] ?? 0)];
        }
        $vat = (float) ($it['advance_vat_czk'] ?? 0);
        $label = $docNo . ' — ' . (string) ($it['label'] ?? '');
        if (abs($vat) >= 0.005) {
            $label .= ' (Uhrazeno = DPH z daňového dokladu k platbě)';
        }
        return [$label, (float) ($it['advance_payment_czk'] ?? 0), $vat];
    }

    private function saldoFlat(array $data): array
    {
        $asOf = (string) ($data['as_of'] ?? '');
        $title = (string) ($data['report_title'] ?? 'Saldokonto');
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle(mb_substr($title . ' — doklady', 0, 31));
        $sheet->setCellValue('A1', $title . ' — otevřené položky k ' . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $entity = $data['entity'] ?? [];
        $sheet->setCellValueExplicit('A2', (string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), DataType::TYPE_STRING);
        $sheet->setCellValue('A3', 'Sestaveno: ' . (string) ($entity['prepared_at'] ?? ''));
        $sheet->getStyle('A3')->getFont()->setSize(9)->setItalic(true);

        // Pohledávky a závazky jsou opačné strany salda — jeden seznam řazený dle
        // splatnosti je stavěl vedle sebe a odlišoval jen kódem účtu v prvním sloupci.
        // Každá strana proto dostane vlastní blok se součtem, shodně s UI.
        /** @var array{receivable:list<array<string,mixed>>, payable:list<array<string,mixed>>} $bySide */
        $bySide = ['receivable' => [], 'payable' => []];
        foreach ($data['accounts'] ?? [] as $acc) {
            $accountCode = (string) ($acc['account']['code'] ?? '');
            $side = (string) ($acc['account']['normal_side'] ?? 'debit') === 'credit' ? 'payable' : 'receivable';
            foreach ($acc['partners'] ?? [] as $p) {
                $partnerName = (string) ($p['partner_name'] ?? '');
                foreach ($p['items'] ?? [] as $it) {
                    $bySide[$side][] = $it + ['account_code' => $accountCode, 'partner_name' => $partnerName];
                }
            }
        }

        $headers = ['Účet', 'Partner', 'Doklad', 'Vystaveno', 'Splatnost', 'Dní po spl.', 'Měna', 'Částka', 'Uhrazeno', 'Zbývá (Kč)'];
        $cols = count($headers);
        $labels = [
            'receivable' => ['Pohledávky — co dluží nám', 'Pohledávky celkem'],
            'payable'    => ['Závazky — co dlužíme my', 'Závazky celkem'],
        ];

        $r = 5;
        foreach ($bySide as $side => $rows) {
            if ($rows === []) {
                continue;
            }
            usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['due_date'] ?? ''), (string) ($b['due_date'] ?? '')));

            $sheet->setCellValue("A{$r}", $labels[$side][0]);
            $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11);
            $r++;

            $head = $r;
            $this->headerRow($sheet, $head, $headers);
            $r++;

            $total = 0.0;
            foreach ($rows as $it) {
                $ccy = (string) ($it['currency_code'] ?? 'CZK');
                [$docNo, $amount, $paid] = $this->saldoItemCells($it, (string) ($it['doc_no'] ?? ''));
                $sheet->setCellValueExplicit([1, $r], (string) ($it['account_code'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([2, $r], (string) ($it['partner_name'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $r], $docNo, DataType::TYPE_STRING);
                $sheet->setCellValue([4, $r], $this->czDate((string) ($it['issue_date'] ?? '')));
                $sheet->setCellValue([5, $r], $this->czDate((string) ($it['due_date'] ?? '')));
                $sheet->setCellValue([6, $r], (int) ($it['days_overdue'] ?? 0) > 0 ? (int) $it['days_overdue'] : '');
                $sheet->setCellValueExplicit([7, $r], $ccy, DataType::TYPE_STRING);
                $sheet->setCellValue([8, $r], $amount);
                $sheet->setCellValue([9, $r], $paid);
                $sheet->setCellValue([10, $r], (float) ($it['remaining_czk'] ?? 0));
                $total += (float) ($it['remaining_czk'] ?? 0);
                $r++;
            }

            $sheet->setCellValueExplicit([1, $r], $labels[$side][1], DataType::TYPE_STRING);
            $sheet->setCellValue([10, $r], round($total, 2));
            $this->boldRow($sheet, $r, $cols);
            $this->finishTable($sheet, $head, $r, $cols, 6);
            $r += 2; // mezera mezi stranami salda
        }

        return $this->out($ss, 'saldokonto-doklady-' . $asOf . '.xlsx');
    }

    /**
     * Účetní deník (audit 2026-07, nález „Export a tisk účetního deníku") — výstup
     * JournalExportService::build(). Jeden řádek per zápis (hlavička), následovaný
     * řádkem MD/Dal per účet — jako zákonná kniha (§13 ZoÚ).
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function journal(array $data): array
    {
        if (($data['layout'] ?? null) === 'pairs') {
            return $this->journalPairs($data);
        }
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Účetní deník');
        $sheet->setCellValue('A1', 'Účetní deník');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $entity = $data['entity'] ?? [];
        $sheet->setCellValueExplicit('A2', (string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), DataType::TYPE_STRING);
        $filters = $data['filters'] ?? [];
        $sub = 'Období: ' . JournalSourceLabel::period($this->czDate((string) ($filters['date_from'] ?? '')), $this->czDate((string) ($filters['date_to'] ?? '')));
        if (!empty($filters['source_type'])) {
            $sub .= ' · Zdroj: ' . JournalSourceLabel::label((string) $filters['source_type']);
        }
        $sheet->setCellValue('A3', $sub);

        $headers = ['Datum', 'Doklad', 'Popis', 'Původ', 'Účet', 'Název', 'MD', 'Dal'];
        $cols = count($headers);
        $head = 5;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['entries'] ?? [] as $entry) {
            $desc = (string) ($entry['description'] ?? '');
            if (!empty($entry['reversed_by'])) $desc .= ' [stornováno #' . (int) $entry['reversed_by'] . ']';
            if (empty($entry['posted_at'])) $desc .= ' [koncept]';

            $sheet->setCellValue([1, $r], $this->czDate((string) $entry['entry_date']));
            $sheet->setCellValueExplicit([2, $r], (string) ($entry['document_no'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], $desc, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($entry['automation_origin'] ?? 'ručně'), DataType::TYPE_STRING);
            // Bez filtru na účet je entry['amount'] Σ MD = Σ Dal celého (vyváženého)
            // zápisu — duplikace do obou sloupců je tedy pravdivá. S filtrem na účet
            // (amount_side != null, JournalEntryRepository::forExport) jde o NETTO
            // částku a stranu JEN filtrovaného účtu — psát ji do obou sloupců by
            // tvrdilo Σ MD = Σ Dal i pro tenhle jeden účet, což u zápisu s víc nohama
            // na různých účtech neplatí (nález „ČÁSTKA u filtru na účet"). Proto jde
            // vždy jen do sloupce odpovídajícího straně; řádky pod ní ukazují detail
            // za VŠECHNY účty zápisu beze změny.
            $amountSide = $entry['amount_side'] ?? null;
            if ($amountSide === null || $amountSide === 'debit') {
                $sheet->setCellValue([7, $r], (float) $entry['amount']);
            }
            if ($amountSide === null || $amountSide === 'credit') {
                $sheet->setCellValue([8, $r], (float) $entry['amount']);
            }
            $this->boldRow($sheet, $r, $cols);
            $r++;

            foreach ($entry['lines'] ?? [] as $line) {
                $sheet->setCellValueExplicit([5, $r], (string) ($line['account_code'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([6, $r], (string) ($line['account_name'] ?? ''), DataType::TYPE_STRING);
                $lineAmount = JournalLineAmount::signed($line);
                if (($line['side'] ?? '') === 'debit') {
                    $sheet->setCellValue([7, $r], $lineAmount);
                } else {
                    $sheet->setCellValue([8, $r], $lineAmount);
                }
                $r++;
            }
        }
        $this->finishTable($sheet, $head, max($head, $r - 1), $cols, 7);

        $t = $data['totals'] ?? [];
        $tr = $r + 1;
        $sheet->setCellValue("A{$tr}", 'Počet zápisů: ' . (int) ($t['count'] ?? 0));
        $sheet->getStyle("A{$tr}")->getFont()->setBold(true);
        $sheet->setCellValue("G{$tr}", (float) ($t['debit'] ?? 0));
        $sheet->setCellValue("H{$tr}", (float) ($t['credit'] ?? 0));
        $sheet->getStyle("G{$tr}:H{$tr}")->getFont()->setBold(true);

        return $this->out($ss, 'ucetni-denik-' . (string) ($filters['date_from'] ?? '') . '_' . (string) ($filters['date_to'] ?? '') . '.xlsx');
    }

    /**
     * Soupiska dokladů z filtru Deníku (#356) — výstup JournalDocumentListService::build().
     * Jeden řádek na prvotní doklad; hlavička nese filtr, datum vytvoření a stav podkladu.
     * Soupiska zdroje financování (buildFromShares()) má místo filtru hlavičku zdroje, a sčítá-li
     * vazby ke kontrole zvlášť, sloupec Ke kontrole. Soupiska z Deníku se tím nemění.
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function journalDocumentList(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Soupiska dokladů');
        $headers = ['Pořadí', 'Druh dokladu', 'Naše číslo', 'Číslo protistrany', 'Datum', 'Protistrana', 'IČO', 'Popis',
            'Účty', 'Zápisy deníku', 'K ověření', 'Měna', 'Celkem dokladu', 'DPH reverse charge (Kč)', 'K doložení (Kč)'];
        $funding = isset($data['funding']) && is_array($data['funding']) ? $data['funding'] : null;
        $review = (bool) ($funding['separate_review'] ?? false);
        if ($review) {
            $headers[] = 'Ke kontrole (Kč)';
        }
        $base = count($headers);
        // Soupiska v balíčku podkladů (JournalDocumentPackageService) má navíc odkaz na složku
        // s originály, stav podkladu a úhradu; samostatná soupiska XLSX zůstává beze změny.
        $package = isset($data['package']) && is_array($data['package']) ? $data['package'] : null;
        if ($package !== null) {
            array_push($headers, 'Podklady v balíčku', 'Stav podkladu', 'Úhrada', 'Doložení úhrady');
        }
        $cols = count($headers);
        $lastCol = Coordinate::stringFromColumnIndex($cols);

        $entity = $data['entity'] ?? [];
        $filters = $data['filters'] ?? [];
        $sub = 'Období: ' . JournalSourceLabel::period($this->czDate((string) ($filters['date_from'] ?? '')), $this->czDate((string) ($filters['date_to'] ?? '')))
            . ' · Účty soupisky: ' . (string) ($filters['line_account_from'] ?? '') . ' až ' . (string) ($filters['line_account_to'] ?? '');
        if (!empty($filters['dimension'])) {
            // Popisek filtru už nese „(vč. podřízených)“, má-li hodnota podřízené (DimensionService::filter).
            $sub .= ' · Dimenze: ' . (string) $filters['dimension']
                . (($filters['dimension_descendants'] ?? true) ? '' : ' (bez podřízených)');
        }
        $journal = (array) ($filters['journal'] ?? []);
        $intro = $funding !== null ? $this->fundingIntro($funding, $entity) : [
            ['Soupiska dokladů', true],
            [(string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), false],
            [$sub, false],
            ['Další filtr Deníku: ' . ($journal === [] ? 'žádný' : implode(' · ', $journal)), false],
            ['Pracovní podklad, stav k ' . (string) ($entity['prepared_at'] ?? '')
                . (!empty($entity['prepared_by']) ? ' · Vytvořil: ' . (string) $entity['prepared_by'] : '')
                . ((int) ($filters['drafts_excluded'] ?? 0) > 0 ? ' · Nezaúčtované koncepty (nezahrnuty): ' . (int) $filters['drafts_excluded'] : ''), false],
            ['Částka k doložení vychází ze zaúčtovaných řádků deníku v rozsahu účtů soupisky a v dimenzi filtru (u rozpadu jen díl dimenze); '
                . 'u výnosových účtů Dal − MD, u ostatních MD − Dal, vratky a storna se znaménkem. '
                . 'Doklady s nulovou částkou (úplné storno), koncepty a uzavření a otevření knih soupiska vynechává.', false],
        ];
        foreach ($intro as $i => [$text, $title]) {
            $row = $i + 1;
            $sheet->setCellValueExplicit("A{$row}", $text, DataType::TYPE_STRING);
            // Sloučení přes šířku tabulky: dlouhý text jinak roztáhne úzký sloupec Pořadí.
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->getStyle("A{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            if ($title) {
                $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(14);
            }
        }
        if ($funding !== null) {
            // Volné texty zdroje (účel, doložení): sloučené buňce Excel výšku sám nepřizpůsobí.
            foreach ($intro as $i => [$text, $title]) {
                if (!$title) $sheet->getRowDimension($i + 1)->setRowHeight(min(405, 15 * array_sum(array_map(
                    static fn(string $line): int => max(1, (int) ceil(mb_strlen($line) / 150)), explode("\n", $text)))));
            }
        }
        $sheet->getRowDimension(count($intro))->setRowHeight(30);

        $head = count($intro) + 2;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['documents'] ?? [] as $i => $doc) {
            $sheet->setCellValue([1, $r], $i + 1);
            $sheet->setCellValueExplicit([2, $r], (string) $doc['kind_label'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) ($doc['our_no'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($doc['counterparty_no'] ?? ''), DataType::TYPE_STRING);
            $date = (string) ($doc['date'] ?? '');
            if ($date !== '') {
                // Skutečné datum, aby šlo v Excelu řadit a filtrovat; u zápisu bez dokladu je to
                // datum zápisu (sloupec K ověření to uvádí).
                $sheet->setCellValue([5, $r], ExcelDate::PHPToExcel(new \DateTimeImmutable($date)));
                $sheet->getStyle([5, $r])->getNumberFormat()->setFormatCode('dd.mm.yyyy');
            }
            $sheet->setCellValueExplicit([6, $r], (string) ($doc['partner_name'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([7, $r], (string) ($doc['partner_ic'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([8, $r], (string) ($doc['description'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([9, $r], (string) ($doc['accounts'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([10, $r], (string) ($doc['entry_labels'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([11, $r], implode('; ', $doc['checks'] ?? []), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([12, $r], (string) ($doc['document_currency'] ?? ''), DataType::TYPE_STRING);
            if (($doc['document_total'] ?? null) !== null) {
                $sheet->setCellValue([13, $r], (float) $doc['document_total']);
            }
            if (($doc['self_assessed_vat'] ?? null) !== null) {
                $sheet->setCellValue([14, $r], (float) $doc['self_assessed_vat']);
            }
            $sheet->setCellValue([15, $r], (float) $doc['amount']);
            if ($review) {
                $sheet->setCellValue([16, $r], (float) $doc['review_amount']);
            }
            if ($package !== null) {
                $row = $package['rows'][$i] ?? [];
                $folder = $row['folder'] ?? null;
                if (is_string($folder) && $folder !== '') {
                    // Relativní odkaz: funguje po rozbalení ZIPu, soupiska leží v jeho kořeni.
                    $sheet->setCellValueExplicit([$base + 1, $r], $folder, DataType::TYPE_STRING);
                    $sheet->getCell([$base + 1, $r])->getHyperlink()->setUrl($folder);
                }
                $sheet->setCellValueExplicit([$base + 2, $r], (string) ($row['status'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([$base + 3, $r], (string) ($row['payment'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([$base + 4, $r], (string) ($row['evidence'] ?? ''), DataType::TYPE_STRING);
            }
            $r++;
        }
        if (($data['documents'] ?? []) === []) {
            $sheet->setCellValueExplicit("A{$r}", $funding !== null ? 'Zdroj nemá přiřazený žádný doklad.' : 'Filtru neodpovídá žádný doklad s částkou k doložení.', DataType::TYPE_STRING);
            $sheet->mergeCells("A{$r}:{$lastCol}{$r}");
            $r++;
        }
        $this->finishTable($sheet, $head, max($head, $r - 1), $cols, 13);
        if ($package !== null) {
            $sheet->getStyle([$base + 1, $head, $cols, max($head, $r - 1)])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        }

        $t = $data['totals'] ?? [];
        $tr = $r + 1;
        $sheet->setCellValue("A{$tr}", 'Počet dokladů: ' . (int) ($t['count'] ?? 0) . ' · k ověření: ' . (int) ($t['to_check'] ?? 0));
        $sheet->mergeCells("A{$tr}:L{$tr}");
        $sheet->getStyle("A{$tr}")->getFont()->setBold(true);
        $sheet->setCellValue("O{$tr}", (float) ($t['amount'] ?? 0));
        $sheet->getStyle("O{$tr}")->getFont()->setBold(true);
        if ($review) {
            $sheet->setCellValue("P{$tr}", (float) ($t['review'] ?? 0));
            $sheet->getStyle("P{$tr}")->getFont()->setBold(true);
        }

        if ($package !== null) {
            $check = $ss->createSheet();
            $check->setTitle('Kontrolní seznam');
            $check->setCellValue('A1', 'Kontrolní seznam balíčku podkladů');
            $check->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $check->setCellValueExplicit('A2', 'Doklady jsou uvedené pořadím a naším číslem ze soupisky. Stav k '
                . (string) ($entity['prepared_at'] ?? '') . '.', DataType::TYPE_STRING);
            $this->headerRow($check, 4, ['Kontrola', 'Počet', 'Doklady']);
            $cr = 5;
            foreach ((array) ($package['checklist'] ?? []) as [$text, $count, $docs]) {
                $check->setCellValueExplicit([1, $cr], (string) $text, DataType::TYPE_STRING);
                $check->setCellValue([2, $cr], (int) $count);
                $check->setCellValueExplicit([3, $cr], (string) $docs, DataType::TYPE_STRING);
                $check->getStyle([1, $cr, 3, $cr])->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
                $cr++;
            }
            $check->getColumnDimension('A')->setWidth(70);
            $check->getColumnDimension('B')->setWidth(10);
            $check->getColumnDimension('C')->setWidth(80);
            $this->documentPayments($ss->createSheet(), (array) ($package['payments'] ?? []), (bool) ($package['payment_files'] ?? false));
            $ss->setActiveSheetIndex(0);
        }

        // Data filtru ověřila akce (IsoDate), meze období jdou z databáze.
        return $this->out($ss, 'soupiska-dokladu-' . ((string) ($filters['date_from'] ?? '') ?: 'vse') . '_' . ((string) ($filters['date_to'] ?? '') ?: 'vse') . '.xlsx');
    }

    /**
     * Úvodní řádky soupisky zdroje financování; uvádí jen údaje, které evidence zdroje má.
     *
     * @param array<string,mixed> $funding hlavička z FundingDocumentListService
     * @param array<string,mixed> $entity
     * @return list<array{0:string, 1:bool}>
     */
    private function fundingIntro(array $funding, array $entity): array
    {
        $kc = static fn(float $value): string => number_format($value, 2, ',', ' ') . ' Kč';
        $join = static fn(array $parts): string => implode(' · ', array_filter($parts, static fn(?string $part): bool => $part !== null));
        $optional = static fn(string $label, ?string $value): ?string => $value === null || trim($value) === '' ? null : $label . ': ' . trim($value);
        $range = fn(string $from, string $to): string => JournalSourceLabel::period($this->czDate($from), $this->czDate($to));
        $review = (bool) $funding['separate_review'];
        $notCurrent = (float) ($funding['not_current'] ?? 0);
        return [
            ['Soupiska dokladů zdroje', true],
            [(string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), false],
            [$join(['Zdroj: ' . $funding['title'] . ' (' . $funding['kind'] . ')', $optional('Účel', $funding['purpose'])]), false],
            [$join([$optional('Poskytovatel', $funding['provider']), $optional('IČO poskytovatele', $funding['provider_ic']),
                $optional('Smlouva nebo rozhodnutí', $funding['contract'] ?? $funding['evidence'])]), false],
            [$join([$funding['period_from'] === null ? null : 'Účetní období: ' . $range((string) $funding['period_from'], (string) $funding['period_to']),
                'Způsobilé náklady: ' . $range((string) $funding['valid_from'], (string) $funding['valid_to'])]), false],
            [$join(['Rozpočet: ' . $kc((float) $funding['budget']), 'Čerpání: ' . $kc((float) $funding['drawdown']), 'Zbývá: ' . $kc((float) $funding['remaining']),
                $notCurrent !== 0.0 ? 'Z čerpání připadá na neaktuální posouzení: ' . $kc($notCurrent) : null]), false],
            [$join(['Druh podkladu: ' . $funding['basis'], 'Stav: ' . $funding['status'], 'Vytvořeno: ' . (string) ($entity['prepared_at'] ?? ''),
                $optional('Vytvořil', $entity['prepared_by'] ?? null)]), false],
            ['Částka k doložení je díl nákladu přiřazený tomuto zdroji, celková částka dokladu zůstává celá. '
                . ($review ? 'Vazby ke kontrole se do ní nepočítají, jejich součet je ve sloupci Ke kontrole a důvod ve sloupci K ověření.'
                    : 'Zahrnuje i použití z posouzení, které už není aktuální; takový doklad má důvod ve sloupci K ověření.'), false],
        ];
    }

    /**
     * List „Úhrady“ balíčku podkladů: řádek na úhradu dokladu soupisky ({@see JournalDocumentPaymentsService}).
     * Částka, na kterou chybí právo, je v buňce textem.
     *
     * @param list<array<string,mixed>> $rows
     * @param bool $withFiles balíček přikládá doklady o úhradě: navíc sloupec s nimi
     */
    private function documentPayments(Worksheet $sheet, array $rows, bool $withFiles): void
    {
        $sheet->setTitle('Úhrady');
        $sheet->setCellValue('A1', 'Úhrady dokladů soupisky');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $columns = [
            ['Pořadí', 'index'], ['Naše číslo', 'our_no'], ['Způsob', 'channel'], ['Datum', 'date'], ['Započteno na doklad', 'amount'],
            ['Úhrada zálohy', 'advance_amount'], ['Měna', 'currency'], ['Částka pohybu', 'movement_amount'], ['Díl pro doklad', 'movement_part'],
            ['Měna pohybu', 'movement_currency'], ['Plátce', 'payer'], ['Příjemce', 'payee'], ['Účet protistrany', 'account'],
            ['Variabilní symbol', 'variable_symbol'], ['Zpráva', 'message'], ['Číslo výpisu / dokladu / dohody', 'reference'], ['Poznámka', 'notes'],
        ];
        if ($withFiles) {
            $columns[] = ['Doklad o úhradě', 'files'];
        }
        $cols = count($columns);
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        $sheet->mergeCells("A1:{$lastCol}1"); // dlouhý text jinak roztáhne úzký sloupec Pořadí
        foreach ([
            2 => 'Údaje jsou z evidence úhrad v MyÚčtu. ' . ($withFiles
                ? 'Soubory připojené k bankovnímu pohybu, pokladnímu dokladu nebo zápisu platby jsou ve složce dokladu v podsložce uhrady. Soubor platby společné pro víc dokladů je jen u prvního z nich, ostatní uvádějí jeho cestu. PDF výpisu z banky ani vyúčtování GoPay se nepřikládá.'
                : 'Balíček doklady o úhradě (potvrzení o platbě, výpis z banky) nepřikládá.'),
            3 => 'Započtená částka je v měně dokladu, částka a díl pohybu v měně pohybu, bez přepočtu; platba dodavateli nebo úhrada závazku kladně, vratka záporně, u pohledávky kladně přijatá platba. '
                . 'Sloupec Úhrada zálohy uvádí úhrady zálohové faktury v plné výši, i když ji čerpá víc dokladů, proto ho nesčítejte.',
        ] as $row => $text) {
            $sheet->setCellValueExplicit("A{$row}", $text, DataType::TYPE_STRING);
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->getStyle("A{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        }
        $head = 5;
        $this->headerRow($sheet, $head, array_column($columns, 0));
        $r = $head + 1;
        foreach ($rows as $row) {
            foreach ($columns as $c => [, $key]) {
                $value = $key === 'notes' ? implode('; ', $row['notes']) : $row[$key];
                if ($value === null || $value === '') {
                    continue;
                }
                if ($key === 'date') {
                    $sheet->setCellValue([$c + 1, $r], ExcelDate::PHPToExcel(new \DateTimeImmutable((string) $value)));
                    $sheet->getStyle([$c + 1, $r])->getNumberFormat()->setFormatCode('dd.mm.yyyy');
                } elseif (is_int($value) || is_float($value)) {
                    $sheet->setCellValue([$c + 1, $r], $value);
                } else {
                    $sheet->setCellValueExplicit([$c + 1, $r], (string) $value, DataType::TYPE_STRING);
                    if ($key === 'files') {
                        $sheet->getCell([$c + 1, $r])->getHyperlink()->setUrl((string) $row['files_folder']);
                    }
                }
            }
            $r++;
        }
        if ($rows === []) {
            $sheet->setCellValueExplicit("A{$r}", 'K dokladům soupisky není žádná zobrazitelná úhrada.', DataType::TYPE_STRING);
            $sheet->mergeCells("A{$r}:{$lastCol}{$r}");
            $r++;
        }
        $this->finishTable($sheet, $head, $r - 1, $cols, 5);
        $sheet->getStyle("J{$head}:{$lastCol}" . ($r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        foreach ($withFiles ? ['message', 'notes', 'files'] : ['message', 'notes'] as $key) { // volný text by automatickou šířkou roztáhl list
            $col = Coordinate::stringFromColumnIndex((int) array_search($key, array_column($columns, 1), true) + 1);
            $sheet->getColumnDimension($col)->setAutoSize(false)->setWidth(45);
            $sheet->getStyle("{$col}{$head}:{$col}" . ($r - 1))->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        }
    }

    /**
     * Účetní deník jednoduchého zápisu (`layout = 'pairs'`, JournalExportService::build()):
     * hlavička zápisu a pod ní jeden řádek na dvojici se sloupci Účet MD, Účet Dal a Částka.
     * Zápis M : N, který jde jen v původním tvaru, má v popisu značku a řádky po účtech
     * (účet ve sloupci své strany). Červené storno má zápornou částku.
     *
     * @param array<string,mixed> $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    private function journalPairs(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Účetní deník');
        $sheet->setCellValue('A1', 'Účetní deník');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $entity = $data['entity'] ?? [];
        $sheet->setCellValueExplicit('A2', (string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), DataType::TYPE_STRING);
        $filters = $data['filters'] ?? [];
        $sub = 'Období: ' . JournalSourceLabel::period($this->czDate((string) ($filters['date_from'] ?? '')), $this->czDate((string) ($filters['date_to'] ?? '')));
        if (!empty($filters['source_type'])) {
            $sub .= ' · Zdroj: ' . JournalSourceLabel::label((string) $filters['source_type']);
        }
        $sheet->setCellValue('A3', $sub);

        $headers = ['Datum', 'Doklad', 'Popis', 'Původ', 'Dvojice', 'Účet MD', 'Název MD', 'Účet Dal', 'Název Dal', 'Částka', 'Text', 'Středisko'];
        $cols = count($headers);
        $head = 5;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['entries'] ?? [] as $entry) {
            $desc = (string) ($entry['description'] ?? '');
            if (!empty($entry['reversed_by'])) $desc .= ' [stornováno #' . (int) $entry['reversed_by'] . ']';
            if (empty($entry['posted_at'])) $desc .= ' [koncept]';
            $composite = ($entry['pair_status'] ?? null) === JournalLineContext::PAIR_STATUS_COMPOSITE;
            if ($composite) $desc .= ' [složený zápis M : N]';

            $sheet->setCellValue([1, $r], $this->czDate((string) $entry['entry_date']));
            $sheet->setCellValueExplicit([2, $r], (string) ($entry['document_no'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], $desc, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($entry['automation_origin'] ?? 'ručně'), DataType::TYPE_STRING);
            // Stejný význam částky hlavičky jako v deníku po řádcích (viz journal()).
            $sheet->setCellValue([10, $r], (float) $entry['amount']);
            $this->boldRow($sheet, $r, $cols);
            $r++;

            if (!$composite) {
                foreach ($entry['pairs'] ?? [] as $pair) {
                    $sheet->setCellValue([5, $r], (int) $pair['pair_no']);
                    $sheet->setCellValueExplicit([6, $r], (string) $pair['debit_account_code'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit([7, $r], (string) $pair['debit_account_name'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit([8, $r], (string) $pair['credit_account_code'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit([9, $r], (string) $pair['credit_account_name'], DataType::TYPE_STRING);
                    $sheet->setCellValue([10, $r], (float) $pair['amount']);
                    $sheet->setCellValueExplicit([11, $r], (string) ($pair['text'] ?? ''), DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit([12, $r], (string) ($pair['cost_center'] ?? ''), DataType::TYPE_STRING);
                    $r++;
                }
                continue;
            }
            foreach ($entry['lines'] ?? [] as $line) {
                $debit = ($line['side'] ?? '') === 'debit';
                $sheet->setCellValueExplicit([$debit ? 6 : 8, $r], (string) ($line['account_code'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([$debit ? 7 : 9, $r], (string) ($line['account_name'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValue([10, $r], JournalLineAmount::signed($line));
                $sheet->setCellValueExplicit([12, $r], (string) ($line['cost_center'] ?? ''), DataType::TYPE_STRING);
                $r++;
            }
        }
        $this->finishTable($sheet, $head, max($head, $r - 1), $cols, 10);

        $t = $data['totals'] ?? [];
        $tr = $r + 1;
        $sheet->setCellValue("A{$tr}", 'Počet zápisů: ' . (int) ($t['count'] ?? 0));
        $sheet->getStyle("A{$tr}")->getFont()->setBold(true);
        $sheet->setCellValue("J{$tr}", (float) ($t['debit'] ?? 0));
        $sheet->getStyle("J{$tr}")->getFont()->setBold(true);

        return $this->out($ss, 'ucetni-denik-' . (string) ($filters['date_from'] ?? '') . '_' . (string) ($filters['date_to'] ?? '') . '.xlsx');
    }

    /**
     * Soupis drobného majetku k datu (§DM Sestavy 1) — podklad k inventarizaci.
     *
     * @param array<string,mixed> $data výstup SmallAssetReportService::inventory()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function smallAssetInventory(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $asOf = (string) ($data['as_of'] ?? '');
        $sheet->setTitle('Drobný majetek');
        $sheet->setCellValue('A1', 'Soupis drobného majetku ke dni ' . $this->czDate($asOf));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $headers = ['Umístění', 'Název', 'Inv. číslo', 'Doklad', 'Dodavatel', 'Pořízeno', 'Zařazeno', 'Množství', 'Cena bez DPH', 'Odpovědná osoba'];
        $cols = count($headers);
        $head = 6;
        $this->headerRow($sheet, $head, $headers);

        $r = $head + 1;
        foreach ($data['groups'] ?? [] as $group) {
            foreach ($group['rows'] ?? [] as $row) {
                $sheet->setCellValueExplicit([1, $r], (string) ($group['location'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $r], (string) ($row['inventory_number'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([4, $r], (string) ($row['document_ref'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([5, $r], (string) ($row['vendor_name'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([6, $r], $this->czDate((string) $row['acquisition_date']), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([7, $r], $this->czDate((string) ($row['put_into_use_date'] ?? '')), DataType::TYPE_STRING);
                $sheet->setCellValue([8, $r], (float) $row['quantity']);
                $sheet->setCellValue([9, $r], (float) $row['price']);
                $sheet->setCellValueExplicit([10, $r], (string) ($row['responsible_person'] ?? ''), DataType::TYPE_STRING);
                $r++;
            }
        }

        $sheet->setCellValue([1, $r], 'CELKEM (' . (int) ($data['count'] ?? 0) . ' položek)');
        $sheet->setCellValue([9, $r], (float) ($data['total'] ?? 0));
        $this->boldRow($sheet, $r, $cols);
        $this->finishTable($sheet, $head, $r, $cols, 8);

        $nr = $r + 2;
        $sheet->setCellValue("A{$nr}", 'Evidence drobného majetku dle §28 odst. 5 ZoÚ a ČÚS 013;'
            . ' majetek pod hranicí 80 000 Kč (§26 odst. 2 ZDP) účtovaný jednorázově na účet 501.');
        $sheet->getStyle("A{$nr}")->getFont()->setSize(9)->setItalic(true);

        return $this->out($ss, 'soupis-drobneho-majetku-' . $asOf . '.xlsx');
    }

    /**
     * Přírůstky a úbytky drobného majetku za období (§DM Sestavy 2).
     *
     * @param array<string,mixed> $data výstup SmallAssetReportService::movements()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function smallAssetMovements(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        $sheet->setTitle('Přírůstky a úbytky');
        $sheet->setCellValue('A1', 'Přírůstky a úbytky drobného majetku ' . $this->czDate($from) . ' – ' . $this->czDate($to));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $headers = ['Datum', 'Název', 'Doklad', 'Dodavatel / důvod', 'Množství', 'Cena bez DPH'];
        $cols = count($headers);

        $r = 6;
        $sheet->setCellValue("A{$r}", 'Přírůstky (' . (int) ($data['additions_count'] ?? 0) . ')');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true);
        $head = ++$r;
        $this->headerRow($sheet, $head, $headers);
        $r++;
        foreach ($data['additions'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], $this->czDate((string) $row['acquisition_date']), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) ($row['document_ref'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($row['vendor_name'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue([5, $r], (float) $row['quantity']);
            $sheet->setCellValue([6, $r], (float) $row['price']);
            $r++;
        }
        $sheet->setCellValue([1, $r], 'PŘÍRŮSTKY CELKEM');
        $sheet->setCellValue([6, $r], (float) ($data['additions_total'] ?? 0));
        $this->boldRow($sheet, $r, $cols);
        $this->finishTable($sheet, $head, $r, $cols, 5);

        $r += 2;
        $sheet->setCellValue("A{$r}", 'Úbytky (' . (int) ($data['disposals_count'] ?? 0) . ')');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true);
        $head = ++$r;
        $this->headerRow($sheet, $head, $headers);
        $r++;
        foreach ($data['disposals'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], $this->czDate((string) ($row['disposed_at'] ?? '')), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) ($row['document_ref'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([4, $r], (string) ($row['disposal_reason'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue([5, $r], (float) $row['quantity']);
            $sheet->setCellValue([6, $r], (float) $row['price']);
            $r++;
        }
        $sheet->setCellValue([1, $r], 'ÚBYTKY CELKEM');
        $sheet->setCellValue([6, $r], (float) ($data['disposals_total'] ?? 0));
        $this->boldRow($sheet, $r, $cols);
        $this->finishTable($sheet, $head, $r, $cols, 5);

        return $this->out($ss, 'drobny-majetek-pohyby-' . $from . '_' . $to . '.xlsx');
    }

    /**
     * Rozpis 501 dle druhu výdaje (§DM Sestavy 3) — porovnatelné s 501.100 / 501.200.
     *
     * @param array<string,mixed> $data výstup SmallAssetReportService::expenseBreakdown()
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function smallAssetExpenseBreakdown(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        $sheet->setTitle('Rozpis 501');
        $sheet->setCellValue('A1', 'Rozpis účtu 501 dle druhu výdaje ' . $this->czDate($from) . ' – ' . $this->czDate($to));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);

        $headers = ['Datum', 'Doklad', 'Dodavatel', 'Popis položky', 'Množství', 'Částka bez DPH'];
        $cols = count($headers);

        $r = 6;
        foreach ($data['groups'] ?? [] as $group) {
            $kind = (string) ($group['expense_kind'] ?? '');
            $sheet->setCellValue("A{$r}", $this->expenseKindLabel($kind) . ' — ' . (int) ($group['document_count'] ?? 0) . ' dokladů');
            $sheet->getStyle("A{$r}")->getFont()->setBold(true);
            $head = ++$r;
            $this->headerRow($sheet, $head, $headers);
            $r++;
            foreach ($group['rows'] ?? [] as $row) {
                $sheet->setCellValueExplicit([1, $r], $this->czDate((string) $row['doc_date']), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([2, $r], (string) ($row['document_ref'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $r], (string) ($row['vendor_name'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([4, $r], (string) $row['description'], DataType::TYPE_STRING);
                $sheet->setCellValue([5, $r], (float) $row['quantity']);
                $sheet->setCellValue([6, $r], (float) $row['amount']);
                $r++;
            }
            $sheet->setCellValue([1, $r], mb_strtoupper($this->expenseKindLabel($kind), 'UTF-8') . ' CELKEM');
            $sheet->setCellValue([6, $r], (float) ($group['total'] ?? 0));
            $this->boldRow($sheet, $r, $cols);
            $this->finishTable($sheet, $head, $r, $cols, 5);
            $r += 2;
        }

        $sheet->setCellValue([1, $r], 'ÚČET 501 CELKEM');
        $sheet->setCellValue([6, $r], (float) ($data['total'] ?? 0));
        $this->boldRow($sheet, $r, $cols);

        $nr = $r + 2;
        $sheet->setCellValue("A{$nr}", 'Zdrojem jsou řádky přijatých faktur (expense_kind), ne karty evidence;'
            . ' stornované doklady nejsou zahrnuty.');
        $sheet->getStyle("A{$nr}")->getFont()->setSize(9)->setItalic(true);

        return $this->out($ss, 'rozpis-501-' . $from . '_' . $to . '.xlsx');
    }

    private function expenseKindLabel(string $kind): string
    {
        return match ($kind) {
            'small_asset' => 'Drobný majetek (501.200)',
            'material' => 'Materiál včetně PHM (501.100)',
            default => $kind,
        };
    }

    /**
     * @param array<string,mixed> $data
     */
    private function entityHeader(Worksheet $sheet, array $data): void
    {
        $entity = $data['entity'] ?? [];
        $sheet->setCellValueExplicit('A2', (string) ($entity['name'] ?? '') . ' — IČO: ' . (string) ($entity['ico'] ?? ''), DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A3', (string) ($entity['address'] ?? ''), DataType::TYPE_STRING);
        $sheet->setCellValue('A4', 'Okamžik sestavení: ' . (string) ($entity['prepared_at'] ?? '')
            . ' · verze výkazu: ' . (string) ($data['version_code'] ?? ''));
        $sheet->getStyle('A4')->getFont()->setSize(9)->setItalic(true);
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function dimensionAnalyticsTable(array $table): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle(mb_substr($table['title'], 0, 31));
        $sheet->setCellValueExplicit('A1', $table['title'], DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValueExplicit('A2', $table['subtitle'], DataType::TYPE_STRING);
        $head = 4;
        $this->headerRow($sheet, $head, $table['headers']);
        $r = $head + 1;
        foreach ([...$table['rows'], $table['totals']] as $row) {
            foreach ($row as $column => $value) {
                if (is_string($value)) {
                    $sheet->setCellValueExplicit([$column + 1, $r], (string) $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue([$column + 1, $r], (float) $value);
                }
            }
            $r++;
        }
        $this->boldRow($sheet, $r - 1, count($table['headers']));
        $this->finishTable($sheet, $head, $r - 1, count($table['headers']), 2);
        return $this->out($ss, $table['filename'] . '.xlsx');
    }

    /**
     * Výsledovka po dimenzi: strom hodnot (výnosy, náklady, výsledek) a na druhém listu
     * rozpad po syntetických účtech (řádky = účty, sloupce = kořeny sestavy).
     *
     * @param array<string,mixed> $data výstup DimensionProfitService::build() s `matrix` + `entity`
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function dimensionProfit(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        $typeName = (string) ($data['type']['name'] ?? '');
        $sheet->setTitle('Výsledovka po dimenzi');
        $sheet->setCellValue('A1', 'VÝSLEDOVKA PO DIMENZI ' . $typeName . ' za ' . $this->czDate($from) . ' – ' . $this->czDate($to) . ' (v Kč)');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);
        $companies = count($data['supplier_ids'] ?? []);
        if ($companies > 1) {
            $sheet->setCellValue('A5', 'Součet za ' . $companies . ' firem skupiny');
        }

        $head = 6;
        // Odhad do konce roku: sloupce za výsledkem, v hlavičce označené jako nezaúčtované.
        $estimate = ($data['estimate']['applicable'] ?? false) === true;
        $estimateColumns = [];
        if ($estimate) {
            if (($data['estimate']['posted_later_from'] ?? null) !== null) {
                $estimateColumns['posted_later'] = 'Zaúčtováno od ' . $this->czDate((string) $data['estimate']['posted_later_from']);
            }
            $estimateColumns['accruals'] = 'Odhad časového rozlišení (nezaúčtováno)';
            $estimateColumns['depreciation'] = 'Odhad odpisů (nezaúčtováno)';
            if (!empty($data['estimate']['has_other'])) {
                $estimateColumns['other'] = 'Odhad ostatní uzávěrky (nezaúčtováno)';
            }
            $estimateColumns['result'] = 'Odhad VH do konce roku (odhad, nezaúčtováno)';
            $sheet->setCellValue('A5', 'Sloupce odhadu nejsou v účetnictví: přebírají náhled uzávěrky a plán odpisů, daň z příjmů se po hodnotách nerozpočítává.');
        }
        $cols = 6 + count($estimateColumns);
        $this->headerRow($sheet, $head, ['Kód', $typeName !== '' ? $typeName : 'Hodnota', 'Odpovědná osoba', 'Výnosy', 'Náklady', 'Výsledek', ...array_values($estimateColumns)]);
        $writeEstimate = function (int $r, ?array $values) use ($sheet, $estimateColumns): void {
            $c = 7;
            foreach (array_keys($estimateColumns) as $key) {
                $sheet->setCellValue([$c++, $r], (float) ($values[$key] ?? 0));
            }
        };
        $r = $head + 1;
        foreach ($data['rows'] ?? [] as $row) {
            $sheet->setCellValueExplicit([1, $r], (string) $row['code'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], str_repeat('    ', (int) $row['depth']) . (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $r], (string) ($row['responsible_user_name'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue([4, $r], (float) $row['total']['revenue']);
            $sheet->setCellValue([5, $r], (float) $row['total']['cost']);
            $sheet->setCellValue([6, $r], (float) $row['total']['result']);
            if ($estimate) {
                $writeEstimate($r, $row['estimate']['total'] ?? null);
            }
            if (!empty($row['has_children'])) {
                $this->boldRow($sheet, $r, $cols);
            }
            $r++;
        }
        if (empty($data['restricted'])) {
            $sheet->setCellValue([2, $r], 'Bez hodnoty');
            $sheet->setCellValue([4, $r], (float) ($data['unassigned']['revenue'] ?? 0));
            $sheet->setCellValue([5, $r], (float) ($data['unassigned']['cost'] ?? 0));
            $sheet->setCellValue([6, $r], (float) ($data['unassigned']['result'] ?? 0));
            if ($estimate) {
                $writeEstimate($r, $data['unassigned_estimate'] ?? null);
            }
            $r++;
        }
        $sheet->setCellValue([2, $r], 'Celkem');
        $sheet->setCellValue([4, $r], (float) ($data['totals']['revenue'] ?? 0));
        $sheet->setCellValue([5, $r], (float) ($data['totals']['cost'] ?? 0));
        $sheet->setCellValue([6, $r], (float) ($data['totals']['result'] ?? 0));
        if ($estimate) {
            $writeEstimate($r, $data['totals_estimate'] ?? null);
        }
        $this->boldRow($sheet, $r, $cols);
        $this->finishTable($sheet, $head, $r, $cols, 4);

        $matrix = $data['matrix'] ?? null;
        if (is_array($matrix)) {
            $ms = $ss->createSheet();
            $ms->setTitle('Po účtech');
            $ms->setCellValue('A1', 'Rozpad po účtech — ' . $typeName . ', ' . $this->czDate($from) . ' – ' . $this->czDate($to));
            $ms->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $headers = ['Účet', 'Název'];
            $columns = $matrix['columns'] ?? [];
            $labels = DimensionValueLabel::fullAll(array_filter($columns, static fn (array $col): bool => $col['value_id'] !== null));
            foreach ($columns as $i => $col) {
                $headers[] = $col['value_id'] === null ? 'Bez hodnoty' : $labels[$i];
            }
            $headers[] = 'Celkem';
            $cols = count($headers);
            $mh = 3;
            $this->headerRow($ms, $mh, $headers);
            $r = $mh + 1;
            $section = null;
            foreach ($matrix['rows'] ?? [] as $row) {
                if ($row['account_type'] !== $section) {
                    $section = $row['account_type'];
                    $ms->setCellValue([2, $r], $section === 'revenue' ? 'Výnosy' : 'Náklady');
                    $this->boldRow($ms, $r, $cols);
                    $r++;
                }
                $ms->setCellValueExplicit([1, $r], (string) $row['code'], DataType::TYPE_STRING);
                $ms->setCellValueExplicit([2, $r], (string) $row['name'], DataType::TYPE_STRING);
                foreach ($row['cells'] as $i => $v) {
                    $ms->setCellValue([3 + $i, $r], (float) $v);
                }
                $ms->setCellValue([$cols, $r], (float) $row['total']);
                $r++;
            }
            $ms->setCellValue([2, $r], 'Výsledek');
            foreach ($matrix['results'] ?? [] as $i => $v) {
                $ms->setCellValue([3 + $i, $r], (float) $v);
            }
            $ms->setCellValue([$cols, $r], (float) ($matrix['total_result'] ?? 0));
            $this->boldRow($ms, $r, $cols);
            $this->finishTable($ms, $mh, $r, $cols, 3);
        }

        if (!empty($data['companies'])) {
            $cs = $ss->createSheet();
            $cs->setTitle('Po firmách');
            $cs->setCellValue('A1', 'VÝSLEDOVKA PO FIRMÁCH ' . $typeName . ' za ' . $this->czDate($from) . ' – ' . $this->czDate($to));
            $cs->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $head = 3;
            $this->headerRow($cs, $head, ['Firma', 'Výnosy', 'Náklady', 'Výsledek']);
            $r = $head + 1;
            foreach ($data['companies'] as $company) {
                if (abs((float) $company['revenue']) < 0.005 && abs((float) $company['cost']) < 0.005) continue;
                $cs->setCellValueExplicit([1, $r], (string) $company['name'], DataType::TYPE_STRING);
                $cs->setCellValue([2, $r], (float) $company['revenue']);
                $cs->setCellValue([3, $r], (float) $company['cost']);
                $cs->setCellValue([4, $r], (float) $company['result']);
                $r++;
            }
            $cs->setCellValue([1, $r], 'Celkem');
            $cs->setCellValue([2, $r], (float) $data['totals']['revenue']);
            $cs->setCellValue([3, $r], (float) $data['totals']['cost']);
            $cs->setCellValue([4, $r], (float) $data['totals']['result']);
            $this->boldRow($cs, $r, 4);
            $this->finishTable($cs, $head, $r, 4, 2);
        }

        return $this->out($ss, 'vysledovka-po-dimenzi-' . $from . '.xlsx');
    }

    /**
     * Peněžní tok po dimenzi nepřímou metodou (manažerská sestava).
     *
     * @param array<string,mixed> $data výstup DimensionCashFlowService::build() + `dimension`, `entity`
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function dimensionCashFlow(array $data): array
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        $sheet->setTitle('Peněžní tok po dimenzi');
        $sheet->setCellValue('A1', 'PENĚŽNÍ TOK (NEPŘÍMÁ METODA) za ' . $this->czDate($from) . ' – ' . $this->czDate($to) . ' (v Kč)');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->entityHeader($sheet, $data);
        $label = (string) ($data['dimension']['label'] ?? '');
        $companies = count($data['supplier_ids'] ?? []);
        $sheet->setCellValueExplicit('A5', ($label !== '' ? 'Dimenze: ' . $label : 'Celá firma')
            . ($companies > 1 ? ' · součet za ' . $companies . ' firem skupiny' : ''), DataType::TYPE_STRING);

        $head = 6;
        $this->headerRow($sheet, $head, ['Účet', 'Položka', 'Částka']);
        $r = $head + 1;
        $line = function (string $code, string $label, float $amount, bool $strong) use ($sheet, &$r): void {
            $sheet->setCellValueExplicit([1, $r], $code, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $r], $label, DataType::TYPE_STRING);
            $sheet->setCellValue([3, $r], $amount);
            if ($strong) {
                $this->boldRow($sheet, $r, 3);
            }
            $r++;
        };
        $accounts = function (array $group) use ($line): void {
            foreach ($group['accounts'] ?? [] as $a) {
                $line((string) $a['account_code'], '    ' . (string) $a['name'], (float) $a['amount'], false);
            }
        };
        $line('', 'Výsledek hospodaření', (float) ($data['profit'] ?? 0), false);
        $line('', 'Úpravy o nepeněžní operace', (float) ($data['non_cash']['total'] ?? 0), false);
        $accounts($data['non_cash'] ?? []);
        $line('', 'Změna pracovního kapitálu', (float) ($data['working_capital']['total'] ?? 0), false);
        $accounts($data['working_capital'] ?? []);
        $line('', 'A. Peněžní tok z provozní činnosti', (float) ($data['operating'] ?? 0), true);
        $line('', 'B. Peněžní tok z investiční činnosti', (float) ($data['investing']['total'] ?? 0), true);
        $accounts($data['investing'] ?? []);
        $line('', 'C. Peněžní tok z finanční činnosti', (float) ($data['financing']['total'] ?? 0), true);
        $accounts($data['financing'] ?? []);
        $line('', 'Čistý peněžní tok (A + B + C)', (float) ($data['net_cash_flow'] ?? 0), true);
        $line('', 'Pohyb na peněžních účtech ve výběru', (float) ($data['cash_movement'] ?? 0), false);
        $line('', 'Rozdíl: peníze bez hodnoty dimenze', (float) ($data['untagged_cash'] ?? 0), false);
        $this->finishTable($sheet, $head, $r - 1, 3, 3);

        return $this->out($ss, 'penezni-tok-po-dimenzi-' . $from . '.xlsx');
    }

    /**
     * Řádek „Dimenze: …" u sestavy filtrované na hodnotu dimenze — bez něj by výkaz
     * za jeden projekt v sešitu vypadal jako výkaz celé firmy.
     *
     * @param array<string,mixed> $data
     */
    private function dimensionLine(Worksheet $sheet, string $cell, array $data): void
    {
        $label = (string) ($data['dimension']['label'] ?? '');
        if ($label === '') {
            return;
        }
        $sheet->setCellValueExplicit($cell, 'Dimenze: ' . $label . ' (jen řádky s touto hodnotou, rozpad poměrem)', DataType::TYPE_STRING);
        $sheet->getStyle($cell)->getFont()->setBold(true);
    }

    /**
     * Poznámka výkazu s průběžným časovým rozlišením a průběžným oceněním zásob mimo deník
     * (obě volby do jedné buňky). Výkaz za hodnotu dimenze volby neuplatní, takže řádek
     * dimenze a tahle poznámka se v buňce nepotkají.
     *
     * @param array<string,mixed> $data
     */
    private function accrualSpreadLine(Worksheet $sheet, string $cell, array $data): void
    {
        $spread = $data['accrual_spread'] ?? null;
        $inventory = self::inventoryValuationText($data);
        if (!is_array($spread) || empty($spread['applied'])) {
            if ($inventory !== null) {
                $sheet->setCellValueExplicit($cell, $inventory, DataType::TYPE_STRING);
                $sheet->getStyle($cell)->getFont()->setBold(true);
            }
            return;
        }
        $money = static fn (mixed $v): string => number_format((float) $v, 2, ',', ' ') . ' Kč';
        $depreciation = (float) ($spread['depreciation'] ?? 0);
        $later = is_array($spread['later_dated'] ?? null) ? $spread['later_dated'] : null;
        $sheet->setCellValueExplicit($cell, 'Průběžné časové rozlišení a odpisy mimo deník: náklady a výnosy dokladů s obdobím od–do'
            . ' rozložené poměrně podle dnů do rozvahového dne, zbytek jako náklady příštích období ('
            . $money($spread['prepaid_expense'] ?? 0) . ') a výnosy příštích období (' . $money($spread['deferred_revenue'] ?? 0)
            . ').' . ((int) round($depreciation * 100) !== 0
                ? ' Účetní odpisy majetku za uplynulé měsíce, které ještě nejsou zaúčtované: ' . $money($depreciation) . '.'
                : '')
            . ($later !== null && (int) ($later['entries'] ?? 0) > 0
                ? ' Rozpuštění a odpisy zaúčtované s datem po rozvahovém dni jsou započtené za uplynulou dobu: výnosy příštích období '
                    . $money($later['deferred_revenue'] ?? 0) . ', náklady příštích období ' . $money($later['prepaid_expense'] ?? 0)
                    . ', odpisy ' . $money($later['depreciation'] ?? 0) . '.'
                : '')
            . (isset($spread['vh_effect']) ? ' Výsledek hospodaření se úpravou mění o ' . $money($spread['vh_effect']) . '.' : '')
            . ' Úprava není zaúčtovaná v deníku, nejde o výkaz účetní závěrky.'
            . ($inventory !== null ? ' ' . $inventory : ''), DataType::TYPE_STRING);
        $sheet->getStyle($cell)->getFont()->setBold(true);
    }

    /**
     * Text poznámky průběžného ocenění zásob ({@see InterimInventoryAdjustment}); null, když
     * volba není zapnutá. Stejné sdělení jako PDF (`_inventory_valuation_note.twig`).
     *
     * @param array<string,mixed> $data
     */
    private static function inventoryValuationText(array $data): ?string
    {
        $iv = $data['inventory_valuation'] ?? null;
        if (!is_array($iv) || empty($iv['requested'])) {
            return null;
        }
        $money = static fn (mixed $v): string => number_format((float) $v, 2, ',', ' ') . ' Kč';
        return match ((string) ($iv['status'] ?? '')) {
            'applied' => 'Průběžné ocenění zásob mimo deník: zásoby ze skladové evidence k datu výkazu, jako by proběhl krok uzávěrky Zásoby'
                . ' (materiál ' . $money($iv['closing']['material'] ?? 0) . ', zboží ' . $money($iv['closing']['goods'] ?? 0)
                . ', výrobky ' . $money($iv['closing']['product'] ?? 0) . ').'
                . ((int) round(((float) ($iv['shortage'] ?? 0)) * 100) !== 0 || (int) round(((float) ($iv['surplus'] ?? 0)) * 100) !== 0
                    ? ' Inventurní manka ' . $money($iv['shortage'] ?? 0) . ' na 549, přebytky ' . $money($iv['surplus'] ?? 0) . ' na 648.'
                    : '')
                . ' Výsledek hospodaření se úpravou mění o ' . $money($iv['vh_effect'] ?? 0) . '. Úprava není zaúčtovaná v deníku.',
            'unavailable' => 'Průběžné ocenění zásob není k dispozici: skladová evidence k datu výkazu není úplná. Výkaz je bez ocenění zásob.',
            'posted' => 'Krok uzávěrky Zásoby za toto období už proběhl, zásoby nese deník a výkaz je neupravuje.',
            default => null,
        };
    }

    /**
     * @param list<string> $headers
     */
    private function headerRow(Worksheet $sheet, int $row, array $headers): void
    {
        foreach ($headers as $i => $h) {
            $sheet->setCellValue([$i + 1, $row], $h);
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$last}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEEEEE');
    }

    private function boldRow(Worksheet $sheet, int $row, int $cols): void
    {
        // Jen vyplněné buňky: styl na prázdnou buňku by ji zbytečně založil (viz finishTable).
        for ($c = 1; $c <= $cols; $c++) {
            if ($sheet->cellExists([$c, $row])) {
                $sheet->getStyle([$c, $row])->getFont()->setBold(true);
            }
        }
    }

    private function finishTable(Worksheet $sheet, int $headRow, int $lastRow, int $cols, int $firstNumCol): void
    {
        if ($lastRow < $headRow) {
            $lastRow = $headRow;
        }
        $last = Coordinate::stringFromColumnIndex($cols);
        $numFirst = Coordinate::stringFromColumnIndex($firstNumCol);
        // Styl na rozsah založí objekt buňky i pro každou prázdnou buňku — deník s 55 tis.
        // řádky tak spotřeboval stovky MB. Velká tabulka dostane mřížku a zarovnání jen
        // v hlavičce; čísla zarovná doprava Excel sám.
        $bodyTo = ($lastRow - $headRow + 1) * $cols > self::STYLED_CELLS_MAX ? $headRow : $lastRow;
        $sheet->getStyle("A{$headRow}:{$last}{$bodyTo}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("{$numFirst}{$headRow}:{$last}{$bodyTo}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        for ($i = 1; $i <= $cols; $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
    }

    /**
     * @return array{bytes:string, filename:string, mime:string}
     */
    private function out(Spreadsheet $ss, string $filename): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'repexp_') . '.xlsx';
        (new XlsxWriter($ss))->save($tmp);
        XlsxFloatCells::normalize($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $ss->disconnectWorksheets();
        return ['bytes' => $bytes, 'filename' => $filename, 'mime' => self::MIME];
    }

    private function scopeLabel(string $scope): string
    {
        return match ($scope) {
            'small' => 've zkráceném rozsahu (malá účetní jednotka)',
            'micro' => 've zkráceném rozsahu (mikro účetní jednotka)',
            default => 'v plném rozsahu',
        };
    }

    private function yesNo(bool $v): string
    {
        return $v ? 'ANO' : 'NE';
    }

    private function czMoney(float $v): string
    {
        return number_format($v, 2, ',', ' ');
    }

    /** Zaokrouhlení na celé tisíce Kč per hodnota nezávisle (F4 R17). */
    private function toThousands(mixed $v): int
    {
        return (int) round(((float) $v) / 1000);
    }

    /** Kč s halíři / celé tisíce bez desetinných míst — dle režimu výkazu. */
    private function czAmount(float $v, bool $thousands): string
    {
        return $thousands ? number_format($v, 0, ',', ' ') : $this->czMoney($v);
    }

    private function czDate(string $v): string
    {
        if ($v === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($v))->format('d.m.Y');
        } catch (\Throwable) {
            return $v;
        }
    }
}
