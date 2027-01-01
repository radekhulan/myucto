<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use PDO;

/**
 * Doplní evidovanému pohybu popis a protistranu, které přinesl až další zdroj (pozdější
 * stažení z API, GPC nebo PDF výpis). Vyplněný údaj nepřepisuje, jen zkrácený popis
 * (GPC má na text 20 znaků) nahradí jeho delší podobou.
 */
final class StatementDetailFill
{
    public function __construct(private readonly PDO $pdo) {}

    /** @param array<string,mixed> $tx */
    public function fill(int $transactionId, array $tx): void
    {
        $query = $this->pdo->prepare('SELECT description, counterparty_name FROM bank_transactions WHERE id = ?');
        $query->execute([$transactionId]);
        $stored = $query->fetch(PDO::FETCH_ASSOC);
        if (!$stored) {
            return;
        }
        $name = trim((string) ($stored['counterparty_name'] ?? ''));
        $description = trim((string) ($stored['description'] ?? ''));
        $newName = trim((string) ($tx['counterparty_name'] ?? ''));
        $newDescription = trim((string) ($tx['description'] ?? ''));
        // GPC píše jediný text do názvu protistrany i do popisu. Popisem je jen tehdy,
        // když jméno protistrany neznáme odjinud.
        if ($newDescription === $newName) {
            $newDescription = $name === '' ? $newDescription : '';
            $newName = '';
        }
        $set = [];
        if ($newDescription !== '' && ($description === ''
            || mb_strlen($newDescription) > mb_strlen($description) && str_starts_with(mb_strtolower($newDescription), mb_strtolower($description)))) {
            $set['description'] = mb_substr($newDescription, 0, 255);
        }
        if ($newName !== '' && $name === '') {
            $set['counterparty_name'] = mb_substr($newName, 0, 190);
        }
        if ($set === []) {
            return;
        }
        $this->pdo->prepare('UPDATE bank_transactions SET ' . implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($set))) . ' WHERE id = ?')
            ->execute([...array_values($set), $transactionId]);
    }

    /**
     * PDF výpis: protějšek se pozná jen podle dne a částky, doplňuje se proto jen tam,
     * kde je na obou stranách jediný.
     *
     * @param list<array<string,mixed>> $transactions
     */
    public function fillByDateAndAmount(array $transactions, int $supplierId, string $accountNumber): void
    {
        $key = static fn (array $tx): string => $tx['posted_at'] . ':' . number_format((float) $tx['amount'], 2, '.', '');
        $incoming = [];
        foreach ($transactions as $tx) {
            $incoming[$key($tx)][] = $tx;
        }
        $dates = array_column($transactions, 'posted_at');
        $query = $this->pdo->prepare(
            "SELECT bt.id, bt.posted_at, bt.amount, bs.account_number
               FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bs.supplier_id = ? AND bs.source = 'bank_api' AND bt.posted_at BETWEEN ? AND ?"
        );
        $query->execute([$supplierId, min($dates), max($dates)]);
        $stored = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (AccountNumberNormalizer::equals($accountNumber, (string) $row['account_number'])) {
                $stored[$key($row)][] = (int) $row['id'];
            }
        }
        foreach ($incoming as $day => $rows) {
            if (count($rows) === 1 && count($stored[$day] ?? []) === 1) {
                $this->fill($stored[$day][0], $rows[0]);
            }
        }
    }
}
