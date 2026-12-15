<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Support\Sql\PurchaseSettledExpr;

/**
 * Ruční párování bankovního pohybu s dokladem, který už plně kryje jiná úhrada.
 *
 * Zaplacený doklad se párovat smí: ručně označené „zaplaceno" bez evidované platby pohyb
 * teprve doloží. Když ho ale kryje jiná bankovní platba, pokladna nebo zápočet, další pohyb
 * je druhá úhrada. Banka ji zaúčtuje znovu (321 nebo 311) a vznikne přeplatek. Takové
 * párování proto projde jen po výslovném potvrzení (`force_duplicate_payment`).
 */
final class DuplicatePaymentGuard
{
    public const CODE = 'document_already_paid';
    public const FORCE_FIELD = 'force_duplicate_payment';

    /**
     * Kanály úhrady vydané faktury, které platbu nesou. Ruční záznam, „označit zaplaceno"
     * a převzaté platby z jiného programu ne: ty bankovní pohyb teprve doloží.
     */
    private const ISSUED_SETTLING_SOURCES = "'bank','cash','settlement','credit_note','other_item'";

    public function __construct(private readonly Connection $db)
    {
    }

    public static function issuedSettledSql(string $alias, int $excludeTransactionId): string
    {
        return sprintf(
            'COALESCE((SELECT SUM(dpg.amount) FROM invoice_payments dpg
                        WHERE dpg.supplier_id = %1$s.supplier_id AND dpg.invoice_id = %1$s.id
                          AND dpg.source IN (%2$s)
                          AND (dpg.bank_transaction_id IS NULL OR dpg.bank_transaction_id <> %3$d)), 0)',
            $alias,
            self::ISSUED_SETTLING_SOURCES,
            $excludeTransactionId,
        );
    }

    public static function purchaseSettledSql(string $alias, int $excludeTransactionId): string
    {
        return PurchaseSettledExpr::settled($alias, excludeBankTransactionId: $excludeTransactionId);
    }

    public static function fullySettled(float $amountToPay, float $settled): bool
    {
        return $amountToPay > InvoicePaymentService::TOLERANCE
            && $settled >= $amountToPay - InvoicePaymentService::TOLERANCE;
    }

    /** @return array{message:string,settled:float,currency:string}|null */
    public function issuedViolation(int $supplierId, int $invoiceId, int $transactionId): ?array
    {
        $settled = self::issuedSettledSql('i', $transactionId);
        return $this->violation(
            "SELECT i.amount_to_pay, ($settled) AS settled, i.varsymbol AS ref, cur.code AS currency
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ? AND i.supplier_id = ?",
            $invoiceId,
            $supplierId,
            'Faktura',
        );
    }

    /** @return array{message:string,settled:float,currency:string}|null */
    public function purchaseViolation(int $supplierId, int $purchaseInvoiceId, int $transactionId): ?array
    {
        $settled = self::purchaseSettledSql('p', $transactionId);
        return $this->violation(
            "SELECT p.amount_to_pay, ($settled) AS settled,
                    COALESCE(NULLIF(p.vendor_invoice_number, ''), p.varsymbol) AS ref, cur.code AS currency
               FROM purchase_invoices p JOIN currencies cur ON cur.id = p.currency_id
              WHERE p.id = ? AND p.supplier_id = ?",
            $purchaseInvoiceId,
            $supplierId,
            'Přijatá faktura',
        );
    }

    /** @return array{message:string,settled:float,currency:string}|null */
    private function violation(string $sql, int $documentId, int $supplierId, string $label): ?array
    {
        $statement = $this->db->pdo()->prepare($sql);
        $statement->execute([$documentId, $supplierId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $settled = round((float) $row['settled'], 2);
        if (!self::fullySettled(round((float) $row['amount_to_pay'], 2), $settled)) return null;
        $ref = trim((string) ($row['ref'] ?? '')) !== '' ? ' ' . trim((string) $row['ref']) : '';
        $amount = number_format($settled, 2, ',', "\u{00A0}") . "\u{00A0}" . $row['currency'];
        return [
            'message' => "$label$ref je už uhrazená jinou platbou ($amount). Spárováním vznikne druhá úhrada a přeplatek.",
            'settled' => $settled,
            'currency' => (string) $row['currency'],
        ];
    }
}
