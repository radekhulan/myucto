<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\PostingException;

/**
 * Chyba práce s dimenzemi se strojovým kódem a HTTP statusem (vzor ReportException).
 * `$context` je strojová příloha chyby jako u {@see PostingException} (např. `violations`).
 */
final class DimensionException extends \RuntimeException
{
    /** @param array<string,mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** Odmítnutí z jiné vrstvy jako chyba dimenzí: kód, status, příloha i příčina zůstávají, hlášku jde doplnit. */
    public static function from(PostingException|JointAllocationException|self $e, ?string $message = null): self
    {
        return new self($e->errorCode, $message ?? $e->getMessage(), $e->httpStatus,
            $e instanceof JointAllocationException ? $e->details : $e->context, $e);
    }
}
