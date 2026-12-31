<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankMessageNormalizer;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use PDO;

/**
 * Je bankovní pohyb zúčtovací případ, tedy úhrada něčeho, co se účtuje přes saldokonto
 * (faktura dodavatele/odběratele, odvod FÚ/ČSSZ/ZP, výplata zaměstnanci)?
 *
 * Takový pohyb se nemá posílat LLM: správná odpověď je zúčtovací účet (311/321/325/33x/34x),
 * který model navrhnout nesmí. Na snímku produkce skončilo 319 z 378 zaúčtovaných pohybů
 * s výsledkem `low_confidence`/`invalid_accounts` právě na těchto účtech — model nejistotu
 * hlásil oprávněně, jen se ho nikdo neměl ptát. Místo kontace patří do fronty párování
 * s dokladem, vytvoření dokladu z pohybu nebo vyžádání dokladu.
 *
 * Pořadí signálů:
 *  1. platba kartou (mimo výběr a poplatek): patří k ní účtenka;
 *  2. historie zaúčtování téže protistrany — rozhoduje, převažuje-li zúčtovací účet,
 *     a naopak vyřadí partnera, se kterým se účtuje rovnou do nákladů (nájem bez faktur);
 *  3. účet u ČNB (0710) — finanční úřad, ČSSZ, zdravotní pojišťovny;
 *  4. účet známého dodavatele nebo odběratele z adresáře (`client_bank_accounts`).
 */
final class BankSettlementCaseDetector
{
    private const HISTORY_DAYS = 400;
    private const HISTORY_LIMIT = 10;
    /** Zúčtovací účty bez peněžních (221/211 je druhá strana každého bankovního zápisu). */
    private const SETTLEMENT_REGEXP = '^(311|321|314|324|325|33|34)';

    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string,mixed> $tx řádek `bank_transactions`
     * @return string|null důvod (`card`, `history`, `institution`, `known_partner`), nebo null
     */
    public function reason(int $supplierId, array $tx): ?string
    {
        if ($this->isCardPurchase($tx)) {
            return 'card';
        }
        $account = trim((string) ($tx['counterparty_account'] ?? ''));
        if ($account === '') {
            return null;
        }
        $bank = AccountNumberNormalizer::canonicalBankCode(
            isset($tx['counterparty_bank']) ? (string) $tx['counterparty_bank'] : null,
            $account,
        );
        $history = $this->history($supplierId, (int) ($tx['id'] ?? 0), $account, $bank, (string) ($tx['posted_at'] ?? ''));
        if ($history['total'] > 0) {
            return $history['settlement'] * 2 >= $history['total'] ? 'history' : null;
        }
        if ($bank === '0710') {
            return 'institution';
        }
        return $this->knownPartner($supplierId, $account, $bank) ? 'known_partner' : null;
    }

    /**
     * Platba kartou je nákup, ke kterému patří účtenka, kontace plyne z ní. Výběr hotovosti
     * a poplatek doklad nemají.
     *
     * @param array<string,mixed> $tx
     */
    private function isCardPurchase(array $tx): bool
    {
        if ((float) ($tx['amount'] ?? 0) >= 0 || trim((string) ($tx['card_last4'] ?? '')) === '') {
            return false;
        }
        $text = BankMessageNormalizer::normalize(($tx['description'] ?? '') . ' ' . ($tx['counterparty_name'] ?? ''));
        return preg_match('/\\b(vyber|vybery|bankomat|bankomatu|atm|cash|poplat\\w*|fee|cashback)\\b/', $text) !== 1;
    }

    /** @return array{total:int,settlement:int} */
    private function history(int $supplierId, int $txId, string $account, ?string $bank, string $postedAt): array
    {
        $since = $postedAt !== '' ? substr($postedAt, 0, 10) : date('Y-m-d');
        $tail = ltrim((string) preg_replace('/\D/', '', $account), '0');
        if ($tail === '') {
            return ['total' => 0, 'settlement' => 0];
        }
        // Tvar čísla účtu se mezi zdroji liší (GPC s vodicími nulami, `předčíslí-číslo`),
        // proto hrubé zúžení koncovkou a přesné porovnání až v PHP; výběr drží firma a období.
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.counterparty_account, bt.counterparty_bank,
                    EXISTS (
                        SELECT 1 FROM journal_entry_lines jel
                          JOIN chart_of_accounts coa ON coa.id = jel.account_id
                         WHERE jel.entry_id = je.id AND coa.account_code REGEXP ?
                    ) is_settlement
               FROM journal_entries je
               JOIN bank_transactions bt ON bt.id = je.source_id
              WHERE je.supplier_id = ? AND je.source_type = 'bank' AND je.reversed_by IS NULL
                AND je.entry_date >= DATE_SUB(?, INTERVAL " . self::HISTORY_DAYS . " DAY)
                AND bt.id <> ? AND bt.counterparty_account LIKE ?
              ORDER BY je.entry_date DESC, je.id DESC
              LIMIT 50"
        );
        $stmt->execute([self::SETTLEMENT_REGEXP, $supplierId, $since, $txId, '%' . substr($tail, -6)]);
        $total = 0;
        $settlement = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!AccountNumberNormalizer::equals($account, (string) $row['counterparty_account'])) {
                continue;
            }
            $rowBank = AccountNumberNormalizer::canonicalBankCode(
                $row['counterparty_bank'] !== null ? (string) $row['counterparty_bank'] : null,
                (string) $row['counterparty_account'],
            );
            if ($bank !== null && $rowBank !== null && $bank !== $rowBank) {
                continue;
            }
            $total++;
            $settlement += (int) $row['is_settlement'];
            if ($total >= self::HISTORY_LIMIT) {
                break;
            }
        }
        return ['total' => $total, 'settlement' => $settlement];
    }

    private function knownPartner(int $supplierId, string $account, ?string $bank): bool
    {
        $keys = array_values(array_unique(array_filter([
            ltrim((string) preg_replace('/\D/', '', $account), '0'),
            ltrim((string) preg_replace('/\D/', '', AccountNumberNormalizer::czechNational($account) ?? ''), '0'),
        ], static fn (string $k): bool => $k !== '')));
        if ($keys === []) {
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT cba.bank_key FROM client_bank_accounts cba
               JOIN clients c ON c.id = cba.client_id AND c.supplier_id = cba.supplier_id
              WHERE cba.supplier_id = ? AND cba.account_key IN ({$placeholders}) AND cba.is_active = 1
              LIMIT 5"
        );
        $stmt->execute([$supplierId, ...$keys]);
        $bankKey = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', (string) $bank));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rowBank) {
            if ($bankKey === '' || (string) $rowBank === '' || (string) $rowBank === $bankKey) {
                return true;
            }
        }
        return false;
    }
}
