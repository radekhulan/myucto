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
        public readonly ?string $sourceId = null, public readonly ?string $field = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Neúplné posouzení zjištěné při zpracování zdrojového řádku jako chyba toho řádku. Řádek, který už chyba
     * nese, i jiné kódy než `nonprofit_tax_facts_incomplete` zůstávají beze změny.
     */
    public function forSource(string $sourceId): self
    {
        if ($this->sourceId !== null || $this->errorCode !== 'nonprofit_tax_facts_incomplete') return $this;
        return new self($this->errorCode, $this->getMessage(), $this->httpStatus, $sourceId, $this->field, $this);
    }

    /** Doplňující pole chybové odpovědi (`source_id`, `field`); u chyby bez řádku prázdné. */
    public function details(): array
    {
        return array_filter(['source_id' => $this->sourceId, 'field' => $this->field], static fn (?string $value): bool => $value !== null);
    }
}
