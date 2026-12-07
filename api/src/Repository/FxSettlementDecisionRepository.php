<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Výslovná rozhodnutí účetní o cizoměnovém dokladu bez doloženého zůstatku
 * (migrace 2397_fx_settlement_decisions). Rozhodnutí platí od začátku období, ve kterém
 * vzniklo; čtení k dřívějšímu dni ho nevidí, takže se nezmění doložený rozpis uzavřených let.
 */
final class FxSettlementDecisionRepository
{
    public const LEDGER = 'ledger';
    public const EXCLUDE = 'exclude';
    public const DECISIONS = [self::LEDGER, self::EXCLUDE];

    /**
     * Z přecenění smí účetní vyřadit jen doklad, který cizoměnovou položkou není (hlavička v Kč)
     * nebo je k datu uhrazený. Neuhrazený doklad v cizí měně má skutečný zůstatek, který se
     * přecenit musí; ten jde jen opravit nebo doložit z deníku.
     */
    public static function excludable(?string $documentCurrency, mixed $paidAt, string $asOf): bool
    {
        return strtoupper((string) $documentCurrency) === 'CZK'
            || ($paidAt !== null && $paidAt !== '' && substr((string) $paidAt, 0, 10) <= $asOf);
    }

    public function __construct(private readonly Connection $db) {}

    /** @return array<string,mixed>|null */
    public function effectiveFor(int $supplierId, array $item, string $asOf, bool $currentRead = false): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, period_id, effective_from, decision, reason FROM fx_settlement_decisions
              WHERE supplier_id = ? AND doc_type = ? AND doc_id = ? AND account_id = ? AND currency_code = ? AND effective_from <= ?'
            . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, (string) $item['doc_type'], (int) $item['doc_id'], (int) $item['account_id'], strtoupper((string) $item['currency_code']), $asOf]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function forPeriod(int $supplierId, int $periodId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT d.id, d.doc_type, d.doc_id, d.account_id, a.account_code, d.currency_code, d.decision, d.reason, d.proof, d.created_at, d.created_by, u.name AS created_by_name
               FROM fx_settlement_decisions d
               JOIN chart_of_accounts a ON a.id = d.account_id AND a.supplier_id = d.supplier_id
               LEFT JOIN users u ON u.id = d.created_by
              WHERE d.supplier_id = ? AND d.period_id = ?
              ORDER BY d.id'
        );
        $stmt->execute([$supplierId, $periodId]);
        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['doc_id'] = (int) $row['doc_id'];
            $row['account_id'] = (int) $row['account_id'];
            $row['proof'] = json_decode((string) $row['proof'], true);
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $id, bool $forUpdate = false): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM fx_settlement_decisions WHERE supplier_id = ? AND id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @param array{doc_type:string, doc_id:int, account_id:int, currency_code:string} $item
     * @param array<string,mixed> $proof
     */
    public function insert(int $supplierId, int $periodId, string $effectiveFrom, array $item, string $decision, string $reason, array $proof, ?int $userId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO fx_settlement_decisions (supplier_id, period_id, effective_from, doc_type, doc_id, account_id, currency_code, decision, reason, proof, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId, $periodId, $effectiveFrom, $item['doc_type'], (int) $item['doc_id'], (int) $item['account_id'],
            strtoupper((string) $item['currency_code']), $decision, $reason,
            json_encode($proof, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function delete(int $supplierId, int $id): void
    {
        $this->db->pdo()->prepare('DELETE FROM fx_settlement_decisions WHERE supplier_id = ? AND id = ?')->execute([$supplierId, $id]);
    }
}
