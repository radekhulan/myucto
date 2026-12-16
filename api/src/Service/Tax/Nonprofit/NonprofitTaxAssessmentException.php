<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

final class NonprofitTaxAssessmentException extends \RuntimeException
{
    /**
     * @param ?string $sourceId zdrojový řádek, kterého se chyba týká (chyba řádku)
     * @param ?string $field pole řádku nebo rozhodnutí, které chybu způsobilo
     */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422,
        public readonly ?string $sourceId = null, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    /** Doplňující pole chybové odpovědi (`source_id`, `field`); u chyby bez řádku prázdné. */
    public function details(): array
    {
        return array_filter(['source_id' => $this->sourceId, 'field' => $this->field], static fn (?string $value): bool => $value !== null);
    }
}
