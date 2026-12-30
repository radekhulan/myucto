<?php

declare(strict_types=1);

namespace MyInvoice\Service\DocumentList;

use PDO;

final class DocumentListInsights
{
    public static function read(PDO $pdo, DocumentListQuery $query, string $from, string $where, array $parameters, int $supplierId): array
    {
        $result = [];
        if ($query->summaryField !== null) {
            $result['filtered'] = self::summary($pdo, $query, $from, $where, $parameters);
            $result['selected'] = [];
            if ($query->selection !== []) {
                $marks = implode(',', array_fill(0, count($query->selection), '?'));
                $selectionWhere = $where . ' AND ' . $query->idColumn() . " IN ($marks)";
                $result['selected'] = self::summary($pdo, $query, $from, $selectionWhere, [...$parameters, ...$query->selection]);
            }
        }
        if ($query->facetField !== null) {
            [$sql, $bound] = $query->facetSql($supplierId, $from, $where, $parameters, 26);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($bound);
            $options = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $result['options'] = array_slice($options, 0, 25);
            $result['more_options'] = count($options) > 25;
        }
        return $result;
    }

    private static function summary(PDO $pdo, DocumentListQuery $query, string $from, string $where, array $parameters): array
    {
        $amount = $query->summaryExpression();
        $currency = $query->currencyExpression();
        $stmt = $pdo->prepare("SELECT $currency AS currency, COUNT(*) AS count, SUM($amount) AS sum,
                                      AVG($amount) AS avg, MIN($amount) AS min, MAX($amount) AS max
                                 FROM $from WHERE $where GROUP BY $currency ORDER BY $currency");
        $stmt->execute($parameters);
        return array_map(static function (array $row): array {
            $row['count'] = (int) $row['count'];
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
