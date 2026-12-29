<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Document;

/**
 * Dokladu chybí údaj zaměstnavatele, který uživatel doplní v Nastavení firmy.
 * Fronty dokumentů z názvu třídy skládají `last_error_code`, podle kterého
 * obrazovka nabídne přímý odkaz na nastavení.
 */
final class PayrollDocumentEmployerDataMissingException extends \DomainException {}
