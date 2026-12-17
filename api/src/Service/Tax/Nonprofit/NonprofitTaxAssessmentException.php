<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Chyba daňového posouzení. `field` je pole řádku nebo tečková cesta pole v rozhodnutí řádku (např. `facts.receipt.regime`,
 * `activity_kind_id`), které chybu způsobilo, `sourceId` řádek podkladu, jehož rozhodnutí pravidla odmítla; editor podle nich
 * ukáže chybu u pole a plocha označí řádek. Obojí je volitelné (chyba bez řádku patří k celému posouzení).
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
        public readonly array $context = [],
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Spustí zpracování řádku podkladu a chybě řádku bez řádku doplní řádek (`sourceId`), viz {@see forSource()}.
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
            if (!is_string($sourceId) || $sourceId === '') throw $error;
            throw $error->forSource($sourceId);
        }
    }

    /**
     * Neúplné posouzení nebo chyba pole zjištěná při zpracování zdrojového řádku jako chyba toho řádku. Řádek, který už
     * chyba nese, i jiné kódy bez pole zůstávají beze změny.
     */
    public function forSource(string $sourceId): self
    {
        if ($this->sourceId !== null || ($this->field === null && $this->errorCode !== 'nonprofit_tax_facts_incomplete')) return $this;
        return new self($this->errorCode, $this->getMessage(), $this->httpStatus, $this->field, $sourceId, $this, $this->context);
    }

    /**
     * Doplňující pole chybové odpovědi (`source_id`, `field` a kontext chyby, např. `joint` u nonprofit_tax_joint_changed,
     * {@see J6JointChangeDetails}); u chyby bez řádku, pole a kontextu prázdné.
     * @return array<string,mixed>
     */
    public function details(): array
    {
        return array_filter(['source_id' => $this->sourceId, 'field' => $this->field], static fn (?string $value): bool => $value !== null) + $this->context;
    }
}
