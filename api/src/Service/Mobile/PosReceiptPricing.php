<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

final readonly class PosReceiptPricing
{
    public function __construct(
        public int $levelId,
        public array $items,
        public \DateTimeImmutable $paidAt,
    ) {}

    public function apply(array $receipt): array
    {
        $receipt['price_level_id'] = $this->levelId;
        foreach ($receipt['items'] as $index => &$item) {
            $item['list_unit_price'] = $this->items[$index]['list_unit_price'];
        }
        unset($item);
        return $receipt;
    }
}
