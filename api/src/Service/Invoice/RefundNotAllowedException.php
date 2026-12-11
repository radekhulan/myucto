<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

/**
 * Čerpání záloh by fakturu převedlo do přeplatku k vrácení ({@see RefundDocument}), firma ale
 * nemá zapnuté vyúčtování s částkou k vyplacení (`supplier.allow_refund_invoices`). Odmítne se
 * při čerpání (409 `refund_not_allowed`), stejně jako editor odmítne zápornou fakturu.
 */
final class RefundNotAllowedException extends \DomainException
{
    public const ERROR_CODE = 'refund_not_allowed';

    public static function forOverpayment(float $overpayment): self
    {
        return new self(sprintf(
            'Vyúčtování by skončilo přeplatkem %.2f k vrácení odběrateli, firma ale nemá zapnuté '
                . '„Povolit vyúčtování s částkou k vyplacení" (Nastavení, záložka Fakturace). Zapněte volbu, '
                . 'nebo odečtěte zálohy nejvýš do výše plnění faktury.',
            $overpayment,
        ));
    }
}
