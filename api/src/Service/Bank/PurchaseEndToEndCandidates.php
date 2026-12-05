<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

final class PurchaseEndToEndCandidates
{
    /** @return list<array{id:int,status:string,paid_at:?string,settled_amount:string|float,has_bank_match:int}> */
    public static function find(PDO $pdo, int $supplierId, string $reference, string $currency, float $amount, bool $lock = false): array
    {
        $key = VariableSymbolNormalizer::matchKey($reference);
        $number = $key === '' ? 'pi.vendor_invoice_number_match_key IS NULL' : 'pi.vendor_invoice_number_match_key = ?';
        $params = [$supplierId, $currency, number_format($amount, 2, '.', '')];
        if ($key !== '') {
            $params[] = $key;
        }
        if (!ctype_digit($reference) || $key === '') {
            $number .= ' AND BINARY pi.vendor_invoice_number = BINARY ?';
            $params[] = $reference;
        }
        $settled = PurchaseSettledExpr::settled('pi', currentRead: $lock);
        $stmt = $pdo->prepare(
            "SELECT pi.id, pi.status, pi.paid_at, ({$settled}) AS settled_amount,
                    EXISTS(SELECT 1 FROM payment_matches pm
                            WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id) AS has_bank_match
               FROM purchase_invoices pi
               JOIN currencies cur ON cur.id = pi.currency_id AND cur.supplier_id = pi.supplier_id
              WHERE pi.supplier_id = ? AND cur.code = ?
                AND pi.amount_to_pay + COALESCE(pi.rounding, 0) = ?
                AND {$number} AND pi.document_kind = 'invoice'
                AND pi.status IN ('received', 'booked', 'paid')
              ORDER BY pi.id LIMIT 2" . ($lock ? ' FOR UPDATE' : ''),
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array{status:string,paid_at:?string,settled_amount:string|float,has_bank_match:int} $candidate */
    public static function canAllocate(array $candidate, string $paymentDate): bool
    {
        return abs((float) $candidate['settled_amount']) < 0.005
            && !(bool) $candidate['has_bank_match']
            && ($candidate['status'] !== 'paid' || $candidate['paid_at'] === $paymentDate);
    }
}
