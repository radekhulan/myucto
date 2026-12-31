<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

/**
 * Účet nebo symboly instituce se od přípravy závazku změnily a uživatel
 * platbu na nové údaje výslovně nepotvrdil.
 */
final class PayrollPaymentTargetChangedException extends \DomainException
{
    /**
     * @param non-empty-list<array{
     *   recipient_name:string,
     *   amount_minor:int,
     *   account_changed:bool,
     *   previous_account:?string,
     *   account:string,
     *   symbols:list<array{kind:string,previous:?string,current:?string}>
     * }> $changes
     */
    public function __construct(
        public readonly array $changes,
        public readonly string $confirmation,
    ) {
        parent::__construct(sprintf(
            'Od přípravy závazků se změnily platební údaje: %s.'
            . ' Zkontrolujte je a platbu na nové údaje potvrďte.',
            implode(', ', array_values(array_unique(array_column($changes, 'recipient_name')))),
        ));
    }
}
