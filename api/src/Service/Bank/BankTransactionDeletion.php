<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use PDO;

/**
 * Smazání jednoho pohybu načteného z bankovního API (typicky duplicita, kterou banka
 * po změně systému poslala znovu s jiným ID nebo datem).
 *
 * Smazat jde jen pohyb, který nic nedrží: není spárovaný ani zaúčtovaný a nevisí na něm
 * úhrada, mzdy, ostatní položka, převod ani GoPay. Pohyb z výpisu GPC, PDF nebo avíza je
 * součástí dokladu banky a maže se jen celý výpis. Volá se uvnitř transakce volajícího.
 */
final class BankTransactionDeletion
{
    /** Tabulky, jejichž řádek drží pohyb ve vazbě na jiný záznam. */
    private const DEPENDENCIES = [
        'invoice_payments' => ['bank_transaction_id'],
        'payment_matches' => ['bank_transaction_id'],
        'payment_event_allocations' => ['bank_transaction_id'],
        'other_item_allocations' => ['bank_transaction_id'],
        'payroll_payment_matches' => ['bank_transaction_id'],
        'unit_payment_sources' => ['bank_transaction_id'],
        'unit_payment_workflows' => ['bank_transaction_id'],
        'tax_advance_schedules' => ['matched_transaction_id'],
        'gopay_clearings' => ['bank_transaction_id', 'payout_match_transaction_id'],
        'bank_transfer_matches' => ['in_transaction_id', 'out_transaction_id'],
    ];

    public function __construct(private readonly PDO $pdo) {}

    /**
     * @return array{statement_id:int, posted_at:string, amount:string, bank_ref:?string, month_ids:list<int>}
     * @throws \DomainException s českou hláškou a HTTP kódem jako code
     */
    public function delete(int $supplierId, int $txId): array
    {
        if (!$this->pdo->inTransaction()) {
            throw new \LogicException('Smazání pohybu musí běžet v transakci.');
        }
        $stmt = $this->pdo->prepare(
            'SELECT bt.id, bt.statement_id, bt.posted_at, bt.amount, bt.bank_ref, bt.match_status, bs.source
               FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ? AND bs.supplier_id = ? FOR UPDATE'
        );
        $stmt->execute([$txId, $supplierId]);
        $tx = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($tx === false) {
            throw new \DomainException('Pohyb nenalezen.', 404);
        }
        if ((string) $tx['source'] !== 'bank_api') {
            throw new \DomainException('Smazat jde jen pohyb načtený z bankovního API. Pohyb z výpisu GPC, PDF nebo z avíza je součástí dokladu banky, smazat jde jen celý výpis.', 409);
        }
        if (!in_array((string) $tx['match_status'], ['unmatched', 'ignored'], true)) {
            throw new \DomainException('Pohyb je spárovaný s dokladem. Nejdřív zrušte spárování.', 409);
        }
        $posted = $this->pdo->prepare("SELECT 1 FROM journal_entries WHERE supplier_id = ? AND source_type = 'bank' AND source_id = ? AND reversed_by IS NULL LIMIT 1");
        $posted->execute([$supplierId, $txId]);
        if ($posted->fetchColumn() !== false) {
            throw new \DomainException('Pohyb je zaúčtovaný. Nejdřív zrušte zaúčtování.', 409);
        }
        foreach ($this->existingDependencies() as $table => $columns) {
            $where = implode(' OR ', array_map(static fn (string $column): string => "`{$column}` = ?", $columns));
            $check = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE {$where} LIMIT 1");
            $check->execute(array_fill(0, count($columns), $txId));
            if ($check->fetchColumn() !== false) {
                throw new \DomainException('Pohyb má vazbu na jiný záznam (úhradu, mzdy, ostatní položku, převod nebo GoPay). Nejdřív tuto vazbu zrušte.', 409);
            }
        }

        $statementId = (int) $tx['statement_id'];
        $monthly = new BankApiMonthlyStatements($this->pdo);
        $monthIds = $monthly->monthIds($statementId, $supplierId);
        $own = $this->pdo->prepare('SELECT 1 FROM bank_api_months WHERE statement_id = ? AND supplier_id = ?');
        $own->execute([$statementId, $supplierId]);
        if ($own->fetchColumn() !== false) {
            $monthIds[] = $statementId;
        }

        $this->pdo->prepare('DELETE FROM bank_transaction_imports WHERE bank_transaction_id = ?')->execute([$txId]);
        $this->pdo->prepare('DELETE FROM bank_transactions WHERE id = ?')->execute([$txId]);
        $this->pdo->prepare("UPDATE bank_statements
                SET matched_count = (SELECT COUNT(*) FROM bank_transactions WHERE statement_id = ? AND match_status IN ('auto_exact', 'auto_partial', 'manual'))
              WHERE id = ?")->execute([$statementId, $statementId]);
        if ($monthIds !== []) {
            $monthly->refreshMonths($monthIds, $supplierId);
        }

        return [
            'statement_id' => $statementId,
            'posted_at' => (string) $tx['posted_at'],
            'amount' => (string) $tx['amount'],
            'bank_ref' => $tx['bank_ref'] !== null ? (string) $tx['bank_ref'] : null,
            'month_ids' => array_values(array_unique($monthIds)),
        ];
    }

    /** @return array<string,list<string>> jen tabulky a sloupce, které ve schématu existují */
    private function existingDependencies(): array
    {
        $rows = $this->pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode("','", array_keys(self::DEPENDENCIES)) . "')"
        )->fetchAll(PDO::FETCH_ASSOC);
        $present = [];
        foreach ($rows as $row) {
            $present[(string) $row['TABLE_NAME']][(string) $row['COLUMN_NAME']] = true;
        }
        $result = [];
        foreach (self::DEPENDENCIES as $table => $columns) {
            $columns = array_values(array_filter($columns, static fn (string $column): bool => isset($present[$table][$column])));
            if ($columns !== []) {
                $result[$table] = $columns;
            }
        }
        return $result;
    }
}
