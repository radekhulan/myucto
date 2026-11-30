<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

final class CloudInboxItem
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $revision,
        public readonly ?string $etag,
        public readonly int $size,
        public readonly string $createdAt,
        public readonly ?string $parentId,
        public readonly ?string $checksum = null,
    ) {}

    public function revisionKey(): string
    {
        return hash('sha256', $this->revision);
    }

    public function contains(string $bytes): bool
    {
        return strlen($bytes) === $this->size
            && ($this->checksum === null || hash_equals($this->checksum, hash('sha256', $bytes)));
    }
}
