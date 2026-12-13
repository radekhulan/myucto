<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/**
 * Dávky hodnot pro dotazy `IN (...)` výpočtu a pracovní plochy J6: jeden připravený dotaz nese nejvýše {@see SIZE}
 * zástupných znaků, ať je seznam id jakkoli dlouhý (zúčtování posouzení, hledané řádky deníku, řádky chunku).
 */
final class J6InBatch
{
    public const int SIZE = 1000;

    /**
     * @template T
     * @param list<T> $values
     * @return list<list<T>>
     */
    public static function chunks(array $values, int $size = self::SIZE): array
    {
        if ($size < 1 || $size > self::SIZE) throw new \InvalidArgumentException('J6 IN batch is invalid.');
        return array_chunk(array_values($values), $size);
    }

    /** Zástupné znaky jedné dávky. @param list<mixed> $values */
    public static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
