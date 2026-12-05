<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use PDO;

/**
 * Doplnění `bank_transactions.original_amount` / `original_currency` u pohybů, které
 * původní částku v cizí měně nesou jen v textu (karta ČS „USD 5.81 d.přep.", Fio
 * „částka 5.50 EUR"), importovaných dřív, než ji import začal ukládat.
 *
 * Proč PHP a ne UPDATE v migraci: formáty rozpoznává jediná třída
 * {@see OriginalAmountText}, kterou používá i import. SQL slouží jen jako předvýběr,
 * rozhoduje PHP (stejně jako {@see Card\CardLast4Backfill}).
 *
 * Idempotentní: bere jen `original_amount IS NULL` a zapisuje s touž podmínkou. Text,
 * který formát nesplní, zůstane prázdný a do počtu „k doplnění" se nepočítá, takže
 * auto-backfill v migrate.php se nespouští dokola.
 */
final class OriginalAmountBackfill
{
    private const BATCH = 500;

    public function __construct(private readonly PDO $pdo) {}

    /** Kolik pohybů by backfill doplnil. */
    public function pending(): int
    {
        $count = 0;
        $this->walk(static function () use (&$count): void {
            $count++;
        });
        return $count;
    }

    /**
     * @param callable(int, float, string): void|null $onRow
     * @return array{found:int, updated:int, ids:list<int>}
     */
    public function run(bool $apply, ?callable $onRow = null): array
    {
        $update = $this->pdo->prepare(
            'UPDATE bank_transactions SET original_amount = ?, original_currency = ? WHERE id = ? AND original_amount IS NULL'
        );
        $found = 0;
        $updated = 0;
        $ids = [];
        $this->walk(function (int $id, float $amount, string $currency) use ($apply, $update, $onRow, &$found, &$updated, &$ids): void {
            $found++;
            if ($onRow !== null) {
                $onRow($id, $amount, $currency);
            }
            if ($apply) {
                $update->execute([$amount, $currency, $id]);
                if ($update->rowCount() > 0) {
                    $updated++;
                    $ids[] = $id;
                }
            }
        });
        return ['found' => $found, 'updated' => $updated, 'ids' => $ids];
    }

    /** @param callable(int, float, string): void $visit */
    private function walk(callable $visit): void
    {
        $select = $this->pdo->prepare(
            "SELECT bt.id, bt.amount, bt.description,
                    COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK') AS currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.original_amount IS NULL
                AND bt.id > ?
                AND bt.description REGEXP ?
              ORDER BY bt.id
              LIMIT " . self::BATCH
        );
        $lastId = 0;
        do {
            $select->execute([$lastId, OriginalAmountText::SQL_PREFILTER]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $original = OriginalAmountText::fromDescription(
                    $row['description'] !== null ? (string) $row['description'] : null,
                    (string) $row['currency'],
                    (float) $row['amount'],
                );
                if ($original !== null) {
                    $visit($lastId, $original['original_amount'], $original['original_currency']);
                }
            }
        } while (count($rows) === self::BATCH);
    }
}
