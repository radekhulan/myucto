<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/** Sloučené PDF se neskládá celé. Zpráva je srozumitelná pro uživatele; technický detail nese předchozí výjimka. */
final class DocumentMergeException extends \RuntimeException
{
    public const CANCELLED = 'cancelled';
    public const NOT_ENOUGH_MEMORY = 'not_enough_memory';
    public const TOO_LARGE = 'too_large';
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function cancelled(): self
    {
        return new self(self::CANCELLED, 'Skládání sloučeného PDF bylo zrušeno.');
    }
}
