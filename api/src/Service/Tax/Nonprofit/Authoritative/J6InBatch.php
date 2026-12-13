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

    /**
     * Všechny řádky dotazu s jedním seznamem hodnot (`{in}` v SQL) po dávkách: parametry `$before` předcházejí seznamu,
     * `$after` ho následují. Hodnoty se před rozdělením zbaví duplicit. Pořadí řádků platí jen uvnitř dávky a dotaz musí
     * dávat výsledek po jednotlivých hodnotách seznamu (seskupení podle hodnoty, ne přes celý seznam).
     *
     * @param list<mixed> $before
     * @param list<int|string> $values
     * @param list<mixed> $after
     * @return list<mixed>
     */
    public static function fetchAll(\PDO $pdo, string $sql, array $before, array $values, array $after = [], int $mode = \PDO::FETCH_ASSOC): array
    {
        $rows = [];
        foreach (self::chunks(array_values(array_unique($values))) as $batch) {
            $stmt = $pdo->prepare(str_replace('{in}', self::marks($batch), $sql));
            $stmt->execute([...$before, ...$batch, ...$after]);
            array_push($rows, ...$stmt->fetchAll($mode));
            $stmt->closeCursor();
        }
        return $rows;
    }
}
