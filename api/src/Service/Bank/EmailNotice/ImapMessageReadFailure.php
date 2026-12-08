<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

/**
 * Zpráva, kterou klient schránky nenačetl. U příliš velké zprávy (`tooLarge`) nese
 * i UIDVALIDITY složky, velikost a údaje z hlavičky, aby si ji skener mohl zapamatovat
 * a další běhy ji přeskočily tiše. Tělo zprávy se nikdy nestahuje.
 */
final readonly class ImapMessageReadFailure
{
    public function __construct(
        public int $uid,
        public string $reason,
        public bool $tooLarge = false,
        public ?int $uidValidity = null,
        public ?int $size = null,
        public ?string $messageId = null,
        public ?\DateTimeImmutable $date = null,
        public ?string $sender = null,
        public ?string $subject = null,
    ) {}
}
