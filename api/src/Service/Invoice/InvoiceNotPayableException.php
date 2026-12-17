<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

/**
 * Platba míří na vydaný doklad, který platby nepřijímá ({@see InvoicePaymentService::notPayableReason()}):
 * jiný druh než faktura a zálohová faktura (opravný doklad, daňový doklad k přijaté platbě,
 * platební kalendář …). Ruční párování banky ji překládá na HTTP 422 s cestou, co má
 * uživatel udělat; dřív propadla obecným `catch` jako chyba serveru 500.
 */
final class InvoiceNotPayableException extends \RuntimeException
{
    public const CODE = 'invoice_not_payable';
}
