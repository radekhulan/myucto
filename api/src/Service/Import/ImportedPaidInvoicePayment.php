<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use PDO;

/**
 * Platba k vydanému dokladu, který zdrojový systém (Fakturoid, iDoklad) převádí jako
 * uhrazený. Stav `paid` bez řádku v `invoice_payments` porušuje invariant, který
 * zavedla migrace 0108: spárovaný pohyb z výpisu pak nejde zaúčtovat, protože
 * {@see \MyInvoice\Service\Accounting\Bank\LegacyBankPaymentReconciler} nemá platbu,
 * kterou by na pohyb navázal, a návrh skončí v `already_paid_verify`.
 *
 * Zapisuje totéž co backfill 0108 i opravná migrace 1941: jednu platbu `legacy` na
 * celou částku k úhradě ke dni úhrady. Doklad krytý zálohou (amount_to_pay <= 0)
 * platbu nedostane, neproběhla. Volá se až po přepočtu dokladu.
 */
final class ImportedPaidInvoicePayment
{
    /** Poznámka platby, kterou je převzatá částečná úhrada ze zdroje (bez bankovního pohybu). */
    private const PARTIAL_NOTE = 'Částečná úhrada převzatá z iDokladu';

    /** Částečná úhrada zdrojového dokladu; doklad zůstává vystavený se zbytkem k úhradě. */
    public static function recordPartial(PDO $pdo, int $invoiceId, float $amount, ?string $paidOn): void
    {
        $pdo->prepare(
            "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source, note)
             SELECT i.supplier_id, i.id, COALESCE(?, i.issue_date), LEAST(?, i.amount_to_pay),
                    COALESCE(cur.code, 'CZK'), 'legacy', ?
               FROM invoices i
               LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ? AND i.status = 'issued' AND i.amount_to_pay > 0
                AND NOT EXISTS (SELECT 1 FROM invoice_payments p WHERE p.invoice_id = i.id)"
        )->execute([$paidOn, round($amount, 2), self::PARTIAL_NOTE, $invoiceId]);
        self::refreshPaidTotal($pdo, $invoiceId);
    }

    public static function hasUnlinkedPartialOn(PDO $pdo, int $invoiceId, string $postedAt): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM invoice_payments
              WHERE invoice_id = ? AND source = 'legacy' AND note = ? AND bank_transaction_id IS NULL
                AND (DATE(?) <= DATE(created_at) OR DATE(?) <= paid_on)
              LIMIT 1"
        );
        $stmt->execute([$invoiceId, self::PARTIAL_NOTE, $postedAt, $postedAt]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Bankovní pohyb, který zdroj k dokladu přiřadil a který je už součástí převzaté
     * částečné úhrady (proběhl nejpozději v den importu nebo nejpozději v den poslední
     * úhrady podle zdroje): naváže se na ni, místo aby se
     * zapsal podruhé. Zaplacená částka dokladu se tím nemění.
     *
     * @return bool false = pohyb převzatou úhradou krytý není a patří zaevidovat jako nový
     */
    public static function linkBankMovement(PDO $pdo, int $invoiceId, int $bankTransactionId, float $amount, string $paidOn): bool
    {
        $stmt = $pdo->prepare(
            "SELECT id, amount FROM invoice_payments
              WHERE invoice_id = ? AND source = 'legacy' AND note = ? AND bank_transaction_id IS NULL
                AND amount + 0.005 >= ? AND (? <= DATE(created_at) OR ? <= paid_on)
              LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$invoiceId, self::PARTIAL_NOTE, $amount, $paidOn, $paidOn]);
        $imported = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($imported === false) return false;

        if ((float) $imported['amount'] - $amount < 0.005) {
            $pdo->prepare("UPDATE invoice_payments SET source = 'bank', bank_transaction_id = ?, paid_on = ? WHERE id = ?")
                ->execute([$bankTransactionId, $paidOn, $imported['id']]);
            return true;
        }
        $pdo->prepare('UPDATE invoice_payments SET amount = amount - ? WHERE id = ?')->execute([$amount, $imported['id']]);
        $pdo->prepare(
            "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source, bank_transaction_id)
             SELECT supplier_id, invoice_id, ?, ?, currency, 'bank', ? FROM invoice_payments WHERE id = ?"
        )->execute([$paidOn, $amount, $bankTransactionId, $imported['id']]);
        return true;
    }

    private static function refreshPaidTotal(PDO $pdo, int $invoiceId): void
    {
        $pdo->prepare(
            'UPDATE invoices i
                SET i.paid_total = (SELECT COALESCE(SUM(p.amount), 0)
                                      FROM invoice_payments p WHERE p.invoice_id = i.id)
              WHERE i.id = ?'
        )->execute([$invoiceId]);
    }

    public static function record(PDO $pdo, int $invoiceId): void
    {
        $pdo->prepare(
            "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source)
             SELECT i.supplier_id, i.id, COALESCE(i.paid_at, i.issue_date), i.amount_to_pay,
                    COALESCE(cur.code, 'CZK'), 'legacy'
               FROM invoices i
               LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ?
                AND i.status = 'paid'
                AND i.invoice_type IN ('invoice', 'proforma')
                AND i.amount_to_pay > 0
                AND NOT EXISTS (SELECT 1 FROM invoice_payments p WHERE p.invoice_id = i.id)"
        )->execute([$invoiceId]);

        self::refreshPaidTotal($pdo, $invoiceId);
    }
}
