<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Bulk;

/**
 * Operace, jejíž záznamy mohou měnit tentýž zápis (společná úhrada více dokladů). Vrací se od posledního
 * záznamu k prvnímu: snímek „před" pozdějšího záznamu už obsahuje změny těch dřívějších.
 */
interface BulkReverseRollback
{
}
