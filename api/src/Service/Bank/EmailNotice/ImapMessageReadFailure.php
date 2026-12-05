<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

final readonly class ImapMessageReadFailure
{
    public function __construct(public int $uid, public string $reason) {}
}
