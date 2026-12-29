<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Document;

/**
 * Dokladu chybí připravená nebo spárovaná výplata čisté mzdy, kterou uživatel
 * doplní v Mzdových příkazech a úhradách. Fronty dokumentů z názvu třídy
 * skládají `last_error_code`, podle kterého obrazovka nabídne přímý odkaz.
 */
final class PayrollDocumentPaymentMissingException extends \DomainException {}
