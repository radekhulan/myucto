<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

/** Štítek se stejným názvem (bez ohledu na velikost písmen) už ve firmě existuje. */
final class DuplicateEntityTag extends \RuntimeException
{
    public function __construct(public readonly string $tagName)
    {
        parent::__construct("Štítek „{$tagName}“ už existuje.");
    }
}
