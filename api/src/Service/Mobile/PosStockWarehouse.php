<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

final readonly class PosStockWarehouse
{
    public function __construct(public ?int $id, public bool $invalidContext = false) {}
}
