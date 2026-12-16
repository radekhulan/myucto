<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/purchase-invoices/advance-deduction-lines?advance_id=&final_id=&amount=&invoice_total=
 *
 * Řádky odpočtu poskytnuté zálohy podle jejích daňových dokladů k platbě (DDKP): záporné
 * řádky se základem a daní po sazbách. Editor konečné faktury je vloží jako odpočtové
 * řádky zálohy ({@see PurchaseAdvanceDeduction}). Funguje i pro doklad, který ještě není
 * uložený, proto se ptá na zálohu; `final_id` = uložená konečná faktura, jejíž vlastní
 * odpočty se do čerpání ostatních nepočítají.
 *
 * Zálohu s DDKP může odečítat víc konečných faktur postupně: odpověď nese `total` (DDKP
 * s DPH), `drawn` (odečítají ostatní faktury) a `remaining`. Bez `amount` jsou řádky
 * za celý zbytek, s `amount` (s DPH) za tuto část ({@see PurchaseAdvanceDeduction::drawdown()}).
 * Částka nad zbytek je validační chyba 422, stejně jako částečný odpočet nad částku faktury
 * s DPH před odpočtem (`invoice_total` z editoru, jinak z uložené faktury `final_id`), pokud
 * odpočet zálohu nevyčerpá.
 *
 * Záloha bez živého DDKP vrací prázdný seznam, kromě zálohy z počátečních stavů: ta dostane
 * jeden navržený řádek s DPH dopočtenou z částky zálohy (`opening_balance`,
 * {@see PurchaseAdvanceDeduction::openingAdvanceLine()}).
 */
final class AdvanceDeductionLinesAction
{
    public function __construct(private readonly PurchaseAdvanceDeduction $deduction) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $advanceId = (int) ($query['advance_id'] ?? 0);
        if ($advanceId <= 0) {
            return Json::error($response, 'invalid_advance', 'Chybí advance_id.', 400);
        }
        $finalId = max(0, (int) ($query['final_id'] ?? 0));
        $amount = null;
        if (isset($query['amount']) && $query['amount'] !== '') {
            $amount = filter_var($query['amount'], FILTER_VALIDATE_FLOAT);
            if ($amount === false || !is_finite($amount)) {
                return Json::error($response, 'invalid_amount', 'Odečítaná částka zálohy musí být číslo.', 400);
            }
            $amount = round($amount, 2);
        }
        $invoiceTotal = null;
        if (isset($query['invoice_total']) && $query['invoice_total'] !== '') {
            $invoiceTotal = filter_var($query['invoice_total'], FILTER_VALIDATE_FLOAT);
            if ($invoiceTotal === false || !is_finite($invoiceTotal)) {
                return Json::error($response, 'invalid_amount', 'Částka faktury musí být číslo.', 400);
            }
            $invoiceTotal = round($invoiceTotal, 2);
        }
        $supplierId = SupplierGuard::currentId($request);

        try {
            $draw = $this->deduction->drawdown($supplierId, $advanceId, $finalId, $amount, $invoiceTotal);
        } catch (PurchaseAdvanceLinkException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->status);
        }
        $lines = $draw['lines'];
        return Json::ok($response, [
            'advance_id'      => $advanceId,
            'opening_balance' => $lines !== [] && ($lines[0]['opening_balance'] ?? false) === true,
            'tax_document'    => $draw['tax_document'],
            'total'           => $draw['total'],
            'drawn'           => $draw['drawn'],
            'remaining'       => $draw['remaining'],
            'amount'          => $draw['amount'],
            'lines'           => $lines,
        ]);
    }
}
