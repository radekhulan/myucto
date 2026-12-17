<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

/**
 * Renderer PDF prodejní objednávky (vzor {@see PurchaseOrderPdfRenderer}).
 *
 * Data sestavuje {@see \MyInvoice\Action\Stock\SalesOrderAction::pdf()}.
 * Objednávka NENÍ daňový doklad: řádky a součty se tisknou tak, jak jsou
 * uložené na objednávce, nic se nepřepočítává. A4 portrait.
 */
final class SalesOrderPdfRenderer extends ReportPdfRendererBase
{
    private const STATE_LABELS = [
        'draft'     => 'Koncept',
        'confirmed' => 'Potvrzená',
        'cancelled' => 'Zrušená',
        'completed' => 'Dokončená',
    ];

    public function render(array $data): string
    {
        $order = $data['order'] ?? [];
        $data['state_label'] = self::STATE_LABELS[(string) ($order['commercial_status'] ?? '')] ?? '';
        $data['has_discount'] = false;
        foreach ($order['lines'] ?? [] as $line) {
            if ((float) ($line['discount_percent'] ?? 0) !== 0.0) $data['has_discount'] = true;
        }

        $body = $this->renderTemplate('sales_order.twig', $data);
        $mpdf = $this->mpdf([
            'format'        => 'A4',
            'orientation'   => 'P',
            'margin_left'   => 14,
            'margin_right'  => 14,
            'margin_top'    => 14,
            'margin_bottom' => 14,
        ]);
        $mpdf->SetTitle('Objednávka ' . (string) ($order['order_number'] ?? ''));
        $mpdf->WriteHTML($body);

        return $mpdf->Output('', 'S');
    }
}
