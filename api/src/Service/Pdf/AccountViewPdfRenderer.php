<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

use MyInvoice\Service\Accounting\Reports\StatementAccountColumns;
use MyInvoice\Service\Accounting\Reports\StatementAccountSides;

/**
 * Renderer PDF rozvahy nebo výsledovky po účtech: strany vedle sebe na šířku (`layout` side),
 * nebo pod sebou na výšku (`layout` stack).
 *
 * Data = výstup FinancialStatementService::accountView() se sloupci (`columns`) doplněný
 * o `part` (balance|profit_loss) a `unit` (czk|thousands). Řádky `columns.*.lines`
 * z {@see StatementAccountColumns} jen rozloží na strany ({@see StatementAccountSides}),
 * čísla jsou stejná jako na obrazovce a v XLSX. Volitelný klíč `estimate` (odhad do konce roku,
 * {@see \MyInvoice\Service\Accounting\Reports\YearEndTaxEstimateService::estimate()}) přidá pod tabulku
 * blok označený „Odhad, nezaúčtováno"; přidává ho jen export otevřeného období.
 */
final class AccountViewPdfRenderer extends ReportPdfRendererBase
{
    public const LAYOUT_SIDE = 'side';
    public const LAYOUT_STACK = 'stack';

    /** Šířka sazby v mm: A4 bez okrajů 2 × 8 mm. */
    private const WIDTH_LANDSCAPE = 281.0;
    private const WIDTH_PORTRAIT = 194.0;

    /** Mezera mezi stranami vedle sebe v mm. */
    private const GAP = 6.0;

    public function render(array $data): string
    {
        if (\MyInvoice\Service\Accounting\Reports\Statement504Presentation::accepts($data)) {
            return (new Statement504PdfRenderer())->render($data);
        }
        $title = self::title($data);
        $body = $this->html($data);
        $mpdf = $this->mpdf(['margin_bottom' => 15] + (self::isStacked($data) ? ['format' => 'A4', 'orientation' => 'P'] : ['format' => 'A4-L', 'orientation' => 'L']));
        $mpdf->SetTitle($title . ' ' . (string) ($data['period']['fiscal_year'] ?? ''));
        $this->withPageNumbers($mpdf, $title);
        ChunkedHtmlWriter::write($mpdf, $body, sizingRow: self::sizingRow($data));
        return $mpdf->Output('', 'S');
    }

    /** HTML šablona PDF (bez mPDF), sdílené s testy obsahu. */
    public function html(array $data): string
    {
        \MyInvoice\Service\Accounting\Reports\StatementExportPolicy::assertSupported($data);
        if (!isset($data['columns'])) {
            throw new \LogicException('Export po účtech potřebuje sloupcový pohled.');
        }
        $part = $data['columns'][self::isProfitLoss($data) ? 'profit_loss' : 'balance'];
        return $this->renderTemplate('account_view.twig', [
            'title'   => self::title($data),
            'stacked' => self::isStacked($data),
            'sides'   => StatementAccountSides::split($part),
            'widths'  => self::columnWidths($data, $part),
            'sizing_row' => self::sizingRow($data),
        ] + $data);
    }

    /**
     * Šířky sloupců v procentech šířky sazby. Částkám patří místo podle nejdelší z nich,
     * všechno ostatní zbude názvu účtu, který se láme na celé znění.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $part
     * @return array{account:float, name:float, ps:float, month:float, ytd:float, ks:float, gap:float}
     */
    private static function columnWidths(array $data, array $part): array
    {
        $thousands = ($data['unit'] ?? 'czk') === 'thousands';
        $widest = StatementAccountSides::widestAmounts($part, static fn (float $v): string => $thousands
            ? number_format(round($v / 1000), 0, ',', ' ')
            : number_format($v, 2, ',', ' '));
        $codeLength = 3;
        foreach ($part['lines'] as $line) {
            foreach (['left', 'right'] as $side) {
                $codeLength = max($codeLength, strlen((string) ($line[$side]['account_code'] ?? '')));
            }
        }

        $stacked = self::isStacked($data);
        $page = $stacked ? self::WIDTH_PORTRAIT : self::WIDTH_LANDSCAPE;
        $gap = $stacked ? 0.0 : self::GAP;
        $side = $stacked ? $page : ($page - $gap) / 2;

        // Odhad pro součtový řádek (tučné Montserrat 7,5 pt): číslice 1,75 mm, mezera a interpunkce 0,9 mm, odsazení buňky 2,6 mm.
        $mm = ['account' => max(11.0, $codeLength * 1.4 + 4.0)];
        foreach ($widest as $key => $text) {
            $digits = strlen((string) preg_replace('/\D/', '', $text));
            $mm[$key] = max($stacked ? 20.0 : 14.5, $digits * 1.75 + (strlen($text) - $digits) * 0.9 + 2.6);
        }
        $mm['name'] = max(28.0, $side - array_sum($mm));
        $scale = $side / array_sum($mm);

        $out = ['gap' => round($gap / $page * 100, 3)];
        foreach ($mm as $key => $width) {
            $out[$key] = round($width * $scale / $page * 100, 3);
        }
        return $out;
    }

    /**
     * Neviditelný řádek s šířkami sloupců. Dlouhý výkaz se do mPDF zapisuje po kusech a další kus
     * nemá hlavičku, ze které by šířky převzal; bez něj by se sloupce rozjely proti hlavičce.
     *
     * @param array<string,mixed> $data
     */
    private static function sizingRow(array $data): string
    {
        $widths = self::columnWidths($data, $data['columns'][self::isProfitLoss($data) ? 'profit_loss' : 'balance']);
        $side = '';
        foreach (['account', 'name', 'ps', 'month', 'ytd', 'ks'] as $key) {
            $side .= '<td class="size" style="width:' . $widths[$key] . '%"></td>';
        }
        return '<tr>' . (self::isStacked($data) ? $side : $side . '<td class="size" style="width:' . $widths['gap'] . '%"></td>' . $side) . '</tr>';
    }

    /** @param array<string,mixed> $data */
    private static function isStacked(array $data): bool
    {
        return ($data['layout'] ?? self::LAYOUT_SIDE) === self::LAYOUT_STACK;
    }

    /** @param array<string,mixed> $data */
    private static function isProfitLoss(array $data): bool
    {
        return ($data['part'] ?? 'balance') === 'profit_loss';
    }

    private static function title(array $data): string
    {
        return self::isProfitLoss($data) ? 'Výsledovka po účtech' : 'Rozvaha po účtech';
    }
}
