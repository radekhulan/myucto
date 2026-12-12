<?php

declare(strict_types=1);

namespace MyInvoice\Service\Renumber;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Kopie čísla dokladu v textu řádků bankovního zápisu („Úhrada FP …", „Úhrada FV …",
 * „Vratka …"). Hromadná úhrada v jednoduché formě zápisu je ukládá do
 * `journal_entry_lines.line_text` ({@see \MyInvoice\Service\Accounting\Bank\BankPostingService::paymentTexts()}),
 * takže po změně čísla dokladu je musí přepsat každý, kdo číslo mění (přečíslování
 * přijatých dokladů v obou režimech, změna typu vystaveného dokladu).
 *
 * Text nese jen číslo vydané a přijaté faktury ({@see \MyInvoice\Service\Accounting\DocumentEntryNumber::SOURCE_TYPES}).
 * Čísla pokladních, interních dokladů a ostatních položek se do textu řádků úhrad
 * nepíšou, jejich přečíslování proto tuhle kopii nemá.
 *
 * Přepisují se jen řádky zápisů pohybů spárovaných s dokladem (a jejich storna) a číslo
 * jen jako celé slovo. Jeden zápis hradí víc dokladů, přepis proto jde přes dočasnou
 * značku: prohození dvou čísel (A→B, B→A) by se jinak přepsalo navzájem.
 */
final class PaymentLineTexts
{
    /** Typy dokladů, jejichž číslo nese text řádku úhrady. */
    private const DOC_TYPES = ['invoice', 'purchase_invoice'];

    public function __construct(private readonly Connection $db) {}

    /**
     * Přepíše čísla dokladů jednoho typu v textech řádků jejich úhrad.
     *
     * @param list<array{id:int, old:string, new:string}> $moves
     */
    public function rewrite(int $supplierId, string $docType, array $moves): void
    {
        if (!in_array($docType, self::DOC_TYPES, true)) {
            throw new \InvalidArgumentException("Typ dokladu {$docType} text řádku úhrady nemá.");
        }
        $moves = array_values(array_filter($moves, static fn (array $m): bool => $m['old'] !== '' && $m['old'] !== $m['new']));
        if ($moves === []) {
            return;
        }
        $entries = [];
        foreach ($moves as $m) {
            $entries[$m['id']] = $this->paymentEntries($supplierId, $docType, $m['id']);
        }
        foreach ($moves as $m) {
            $this->replaceWord($supplierId, $entries[$m['id']], $m['old'], self::marker($m['id']));
        }
        foreach ($moves as $m) {
            $this->replaceWord($supplierId, $entries[$m['id']], self::marker($m['id']), $m['new']);
        }
    }

    private static function marker(int $id): string
    {
        return '~RN' . $id . '~';
    }

    /** @param list<int> $entryIds */
    private function replaceWord(int $supplierId, array $entryIds, string $old, string $new): void
    {
        if ($entryIds === []) {
            return;
        }
        $pattern = '(?<![0-9A-Za-z])' . preg_quote($old, '/') . '(?![0-9A-Za-z])';
        $in = implode(',', array_fill(0, count($entryIds), '?'));
        $this->db->pdo()->prepare(
            "UPDATE journal_entry_lines
                SET line_text = REGEXP_REPLACE(line_text, ?, ?)
              WHERE supplier_id = ? AND entry_id IN ({$in}) AND line_text REGEXP ?"
        )->execute([$pattern, $new, $supplierId, ...$entryIds, $pattern]);
    }

    /**
     * Zápisy pohybů spárovaných s dokladem a jejich storna (storno nese `source_id` NULL,
     * k originálu ho váže `reversed_by`).
     *
     * @return list<int>
     */
    private function paymentEntries(int $supplierId, string $docType, int $docId): array
    {
        $sql = $docType === 'invoice'
            ? 'SELECT bank_transaction_id FROM invoice_payments
                WHERE supplier_id = ? AND invoice_id = ? AND bank_transaction_id IS NOT NULL
               UNION
               SELECT bank_transaction_id FROM payment_matches
                WHERE supplier_id = ? AND invoice_id = ? AND bank_transaction_id IS NOT NULL'
            : 'SELECT bank_transaction_id FROM payment_matches
                WHERE supplier_id = ? AND purchase_invoice_id = ? AND bank_transaction_id IS NOT NULL';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($docType === 'invoice' ? [$supplierId, $docId, $supplierId, $docId] : [$supplierId, $docId]);
        $txIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($txIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($txIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, reversed_by FROM journal_entries
              WHERE supplier_id = ? AND source_type = 'bank' AND source_id IN ({$in})"
        );
        $stmt->execute([$supplierId, ...$txIds]);
        $ids = [];
        while (($e = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $ids[(int) $e['id']] = true;
            if ($e['reversed_by'] !== null) {
                $ids[(int) $e['reversed_by']] = true;
            }
        }
        return array_keys($ids);
    }
}
