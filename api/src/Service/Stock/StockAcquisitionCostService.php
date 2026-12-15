<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Repository\StockDocumentRepository;
use MyInvoice\Repository\StockLandedCostRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Vat\VatStatusService;

final class StockAcquisitionCostService
{
    public function __construct(
        private readonly StockDocumentRepository $docs,
        private readonly StockLandedCostRepository $landedCosts,
        private readonly VatStatusService $vatStatus,
        private readonly StockReferenceGuard $references,
        private readonly PostingService $posting,
    ) {}

    /**
     * Kontext ocenění příjmu z přijaté faktury. Pořizovací cena položky = základ +
     * neodpočitatelná část daně k datu plnění, stejným pravidlem jako zápis dokladu
     * ({@see PostingService::purchaseItemCostsCzk()}): nárok none/proportional, řádkové
     * alokace i samovyměření identifikované osoby bez odpočtu. Položka bez id nebo faktura
     * mimo SSOT spadne na plátcovství k datu (plátce bez DPH, neplátce s DPH).
     *
     * @param array<string,mixed> $invoice řádek faktury (`id`) nebo řádek s `purchase_invoice_id`
     * @return array{field:string, rate:float, costs:array<int,float>}
     */
    public function context(int $supplierId, array $invoice): array
    {
        $date = (string) (($invoice['tax_date'] ?? null) ?: ($invoice['issue_date'] ?? ''));
        if ($date === '') {
            throw new StockException('invalid_document', 'Chybí rozhodné datum pro ocenění příjmu.');
        }
        $payer = $this->vatStatus->isVatPayerAt($supplierId, $date);
        $rate = $invoice['exchange_rate'] !== null ? (float) $invoice['exchange_rate'] : 1.0;
        $invoiceId = (int) ($invoice['purchase_invoice_id'] ?? $invoice['id'] ?? 0);
        $costs = [];
        if ($invoiceId > 0) {
            try {
                $costs = $this->posting->purchaseItemCostsCzk($supplierId, $invoiceId);
            } catch (PostingException) {
                $costs = [];
            }
        }
        return ['field' => $payer ? 'total_without_vat' : 'total_with_vat', 'rate' => $rate, 'costs' => $costs];
    }

    public function amount(array $context, array $item): float
    {
        $itemId = (int) ($item['id'] ?? 0);
        if ($itemId > 0 && isset($context['costs'][$itemId])) {
            // Základ v přesném kurzu, k němu neodpočitatelná daň ze SSOT (ta je v haléřích).
            $net = (float) $item['total_without_vat'] * $context['rate'];
            return $net + ((float) $context['costs'][$itemId] - round($net, 2));
        }
        return (float) $item[$context['field']] * $context['rate'];
    }

    public function unitCost(array $context, array $item): float
    {
        $qty = (float) $item['quantity'];
        return $qty > 0 ? $this->amount($context, $item) / $qty : 0.0;
    }

    /**
     * Nahradí uložené vedlejší náklady konceptu příjemky poslaným seznamem (úprava konceptu).
     * Do řádků je rozpustí volající ({@see StockDocumentService::updateDraft()}) spolu s ostatními.
     */
    public function replaceLandedCosts(int $supplierId, int $documentId, array $rawCosts): void
    {
        $this->landedCosts->deleteForDocument($supplierId, $documentId);
        $this->applyLandedCosts($supplierId, $documentId, '', $rawCosts, allocate: false);
    }

    public function applyLandedCosts(int $supplierId, int $documentId, string $docDate, array $rawCosts, bool $allocate = true): void
    {
        if ($rawCosts === []) {
            return;
        }

        $bad = $this->references->violations($supplierId, [
            'purchase_invoice_id'      => array_map(
                static fn (mixed $rc): mixed => is_array($rc) ? ($rc['purchase_invoice_id'] ?? null) : null,
                $rawCosts,
            ),
            'purchase_invoice_item_id' => array_map(
                static fn (mixed $rc): mixed => is_array($rc) ? ($rc['purchase_invoice_item_id'] ?? null) : null,
                $rawCosts,
            ),
        ]);
        if ($bad !== []) {
            throw new StockException(
                'invalid_reference',
                'Vedlejší náklad odkazuje na záznam mimo vaši firmu.',
                422,
                $bad,
            );
        }

        $costs = [];
        foreach ($rawCosts as $rc) {
            if (!is_array($rc)) {
                continue;
            }
            $amount = (float) ($rc['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            $allocation = ((string) ($rc['allocation'] ?? 'by_value')) === 'by_qty' ? 'by_qty' : 'by_value';
            $amountStr  = number_format($amount, 2, '.', '');
            $this->landedCosts->insert($supplierId, [
                'document_id'              => $documentId,
                'purchase_invoice_id'      => isset($rc['purchase_invoice_id']) && (int) $rc['purchase_invoice_id'] > 0 ? (int) $rc['purchase_invoice_id'] : null,
                'purchase_invoice_item_id' => isset($rc['purchase_invoice_item_id']) && (int) $rc['purchase_invoice_item_id'] > 0 ? (int) $rc['purchase_invoice_item_id'] : null,
                'description'              => trim((string) ($rc['description'] ?? '')) !== '' ? trim((string) $rc['description']) : 'Vedlejší náklad',
                'amount'                   => $amountStr,
                'allocation'               => $allocation,
            ]);
            $costs[] = ['amount' => StockValuation::valueToC($amountStr), 'allocation' => $allocation];
        }
        if ($costs === [] || !$allocate) {
            return;
        }

        $lines = $this->docs->lines($supplierId, $documentId);
        if ($lines === []) {
            return;
        }
        $allocLines = array_map(static fn (array $l): array => [
            'value' => StockValuation::valueToC((string) $l['value_total']),
            'qty'   => StockValuation::qtyToT((string) $l['qty']),
        ], $lines);
        $extraPerLine = LandedCostAllocator::allocate($allocLines, $costs);

        foreach ($lines as $i => $l) {
            $extraC    = $extraPerLine[$i] ?? 0;
            $newValueC = StockValuation::valueToC((string) $l['value_total']) + $extraC;
            $this->docs->updateLineValuation(
                $supplierId,
                (int) $l['id'],
                (string) $l['unit_cost'],
                StockValuation::cToDecimal($newValueC),
                StockValuation::cToDecimal($extraC),
                $docDate,
            );
        }
    }

}
