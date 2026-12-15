<?php

declare(strict_types=1);

namespace MyInvoice\Service\Client;

/**
 * Sloučení karet partnerů nejde provést. `errorCode` je strojový kód pro API a UI,
 * zpráva je srozumitelná pro uživatele, `conflicts` nese překážky z náhledu.
 */
final class ClientMergeException extends \RuntimeException
{
    /**
     * @param list<array{code:string, message:string, table?:string, count?:int, params?:array<string,mixed>}> $conflicts
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
        public readonly array $conflicts = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
