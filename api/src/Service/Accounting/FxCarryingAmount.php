<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\Sql\LinkedManualSettlementSql;
use PDO;

final class FxCarryingAmount
{
    public function __construct(private readonly Connection $db) {}

    public function revaluations(int $supplierId, string $type, int $id, string $date): array
    {
        $side = $type === 'invoice' ? 'credit' : 'debit';
        $sql = LinkedManualSettlementSql::revaluationsSql($type, $side, "dl.doc_id = {$id} AND LEFT(ca.account_code, 3) NOT IN ('563', '663')");
        $stmt = $this->db->pdo()->prepare($sql);
        $date = substr($date, 0, 10);
        $stmt->execute([$supplierId, $date, $date]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function settlement(array $revaluations, string $account, float $due, float $previous, float $portion, float $czk): float
    {
        $sign = $due < 0.0 ? -1 : 1;
        $due = abs($due);
        foreach ($revaluations as $fx) {
            $basis = (float) $fx['basis'];
            if ($fx['account_code'] !== $account || $basis <= 0.0 || $basis > $due + 0.005) {
                throw new PostingException('fx_revaluation_unproven',
                    'Převzaté přecenění dokladu nemá ověřený účet nebo zůstatek v cizí měně. Úhradu zaúčtujte ručně.');
            }
            $delta = $sign * (float) $fx['delta'];
            $czk += $this->outstanding($delta, $basis, $due, $previous)
                - $this->outstanding($delta, $basis, $due, $previous + $portion);
        }
        if ($revaluations !== [] && $czk < 0.005) {
            throw new PostingException('fx_revaluation_unproven', 'Převzaté přecenění dává nekladnou účetní hodnotu úhrady.');
        }
        return round($czk, 2);
    }

    public function outstanding(float $delta, float $basis, float $due, float $settled): float
    {
        if ($due - $settled < 0.005) {
            return 0.0;
        }
        return $basis > 0.0 ? round($delta * min(1.0, ($due - $settled) / $basis), 2) : $delta;
    }
}
