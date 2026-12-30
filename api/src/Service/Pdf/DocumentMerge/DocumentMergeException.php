<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/** Sloučené PDF se neskládá celé. Zpráva je srozumitelná pro uživatele; technický detail nese předchozí výjimka. */
final class DocumentMergeException extends \RuntimeException
{
    public const CANCELLED = 'cancelled';
    public const NOT_ENOUGH_MEMORY = 'not_enough_memory';
    public const TOO_LARGE = 'too_large';
    public const NO_DISK_SPACE = 'no_disk_space';
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Chyba, která nesouvisí s obsahem jednoho souboru (plný disk); nesmí se vydávat za poškozený doklad. */
    public static function failed(string $detail): self
    {
        return new self(self::FAILED, 'Sloučené PDF se nepodařilo vytvořit.', new \RuntimeException($detail));
    }

    public static function noDiskSpace(): self
    {
        return new self(self::NO_DISK_SPACE, 'Sloučené PDF se nevytvořilo: na serveru není dost místa na disku.');
    }

    public static function cancelled(): self
    {
        return new self(self::CANCELLED, 'Skládání sloučeného PDF bylo zrušeno.');
    }
}
