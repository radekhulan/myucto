<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

/**
 * Díly nákladů pro soupisku dokladů ({@see JournalEntryRepository::documentSelectionFromShares()}):
 * zápis deníku, účet a částka, kterou z něj výběr nese. Díl si nese i snímek zdroje zápisu, aby šel
 * přiřadit dokladu, i když zápis mezitím z deníku zmizel. Do SQL jde jako jediný parametr JSON,
 * počet dotazů tak na počtu dílů nezávisí.
 */
final readonly class JournalDocumentShares
{
    /** Odvozená tabulka dílů, parametr je {@see self::json()}. */
    public const TABLE = "JSON_TABLE(?, '$[*]' COLUMNS(
            entry_id BIGINT PATH '$.entry',
            line_id BIGINT PATH '$.line',
            account_id BIGINT PATH '$.account',
            source_type VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.type',
            source_id BIGINT PATH '$.source',
            entry_date DATE PATH '$.date',
            entry_label VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.label',
            document_no VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.number',
            cents BIGINT PATH '$.cents',
            review TINYINT PATH '$.review',
            reason VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.reason'))";

    /** @param list<array<string,int|string>> $rows */
    private function __construct(private array $rows) {}

    /**
     * `review` = díl se sčítá zvlášť (ke kontrole), `reason` = kód důvodu k ověření (může mít i díl,
     * který se sčítá mezi díly v pořádku), `entry_label` = číslo zápisu a `document_no` = číslo
     * dokladu ze snímku; použijí se, jen když zápis (doklad) už není. Seskupení zná jeden doklad na
     * zápis: liší-li se snímky dílů, platí celý (typ, id i číslo) první, který nese id dokladu. Zápis společné
     * alokace může spojovat víc faktur; smazat ho nejde, existující zápis snímek dílu nepoužívá a doklad
     * dílu určí jeho `line_id` (řádek deníku). Bez něj zůstane díl alokace účetním zápisem ke kontrole.
     *
     * @param iterable<array{entry_id:int, line_id?:?int, account_id:?int, source_type:?string, source_id:?int, date:?string, amount_cents:int, review:bool, reason:?string, entry_label?:?string, document_no?:?string}> $shares
     */
    public static function of(iterable $shares): self
    {
        $rows = $origins = [];
        foreach ($shares as $share) {
            // Prázdné hodnoty se vynechají: chybějící cesta je v JSON_TABLE NULL.
            $rows[] = array_filter([
                'entry' => $share['entry_id'], 'line' => $share['line_id'] ?? null, 'account' => $share['account_id'], 'type' => $share['source_type'], 'source' => $share['source_id'],
                'date' => $share['date'], 'cents' => $share['amount_cents'], 'review' => (int) $share['review'], 'reason' => $share['reason'],
                'label' => $share['entry_label'] ?? null, 'number' => $share['document_no'] ?? null,
            ], static fn(int|string|null $value): bool => $value !== null);
            $row = $rows[array_key_last($rows)];
            if (!isset($origins[$row['entry']]['source'])) {
                $origin = array_intersect_key($row, ['type' => 0, 'source' => 0, 'number' => 0]);
                if (isset($origin['source']) || !isset($origins[$row['entry']])) $origins[$row['entry']] = $origin;
            }
        }
        return new self(array_map(static fn(array $row): array => $origins[$row['entry']] + array_diff_key($row, ['type' => 0, 'source' => 0, 'number' => 0]), $rows));
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    public function json(): string
    {
        return json_encode($this->rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
