<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Chyba daňového posouzení. `field` je tečková cesta pole v rozhodnutí řádku (např. `facts.receipt.regime`), které chybu
 * způsobilo, `sourceId` řádek podkladu, jehož rozhodnutí pravidla odmítla; editor podle nich ukáže chybu u pole.
 * Obojí je volitelné (chyba bez pole patří k celému posouzení).
 */
final class NonprofitTaxAssessmentException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly ?string $field = null,
        public readonly ?string $sourceId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Spustí zařazení řádku podkladu a chybě pole bez řádku doplní řádek (`sourceId`).
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function atSource(mixed $sourceId, callable $work): mixed
    {
        try {
            return $work();
        } catch (NonprofitTaxAssessmentException $error) {
            if ($error->field === null || $error->sourceId !== null || !is_string($sourceId) || $sourceId === '') throw $error;
            throw new self($error->errorCode, $error->getMessage(), $error->httpStatus, $error->field, $sourceId, $error);
        }
    }

    /** Cesta pole a řádek pro tělo chybové odpovědi; prázdné pole u chyby bez pole. @return array<string,string> */
    public function fieldDetails(): array
    {
        if ($this->field === null) return [];
        return ['field' => $this->field] + ($this->sourceId === null ? [] : ['source_id' => $this->sourceId]);
    }
}
