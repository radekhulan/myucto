<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

/**
 * PDF strany „Účetní doklad" (souhrn dokladu s předkontací a dimenzemi, bez podpisů).
 *
 * Data = výstup {@see \MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService::build()}.
 * A4 na výšku.
 */
final class AccountingDocumentPdfRenderer extends ReportPdfRendererBase
{
    public function render(array $data): string
    {
        $mpdf = $this->mpdf([
            'format'        => 'A4',
            'orientation'   => 'P',
            'margin_left'   => 14,
            'margin_right'  => 14,
            'margin_top'    => 14,
            'margin_bottom' => 18,
            'margin_footer' => 8,
        ]);
        $title = trim('Účetní doklad ' . (string) ($data['our_number'] ?? ''));
        $mpdf->SetTitle($title);
        // Patička na spodním okraji každé strany: původce a okamžik tisku jako u ostatních sestav.
        $mpdf->defaultfooterfontsize = 7;
        $mpdf->defaultfooterfontstyle = '';
        $this->withPageNumbers($mpdf, $title);
        $mpdf->WriteHTML($this->html($data));
        return $mpdf->Output('', 'S');
    }

    /** @param array<string,mixed> $data */
    public function html(array $data): string
    {
        return $this->renderTemplate('accounting_document.twig', $data);
    }
}
