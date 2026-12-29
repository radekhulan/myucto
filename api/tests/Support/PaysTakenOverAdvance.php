<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\AdvanceSettlementSync;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use Psr\Container\ContainerInterface;

/** Úhrada převzaté zálohy spárovaná až v MyÚčtu a stav, který po ní opakovaný převod nesmí změnit. */
trait PaysTakenOverAdvance
{
    private function payTakenOverAdvance(ContainerInterface $container, int $supplierId, int $userId, int $advanceId, float $amount, string $date): void
    {
        $pdo = $container->get(Connection::class)->pdo();
        $pdo->prepare(
            'INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, imported_by)
             VALUES (?, "rucni.gpc", ?, "1000000005", "0100", "CZK", ?, ?)'
        )->execute([$supplierId, hash('sha256', uniqid('zaloha', true)), $date, $userId]);
        $pdo->prepare(
            'INSERT INTO bank_transactions (statement_id, source, posted_at, amount, currency, match_status) VALUES (?, "statement", ?, ?, "CZK", "manual")'
        )->execute([(int) $pdo->lastInsertId(), $date, -$amount]);
        $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, ?)')
            ->execute([$supplierId, (int) $pdo->lastInsertId(), $advanceId, $amount]);
        $pdo->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")->execute([$date, $advanceId]);
        $container->get(AdvanceSettlementSync::class)->syncAdvance($supplierId, 'purchase', $advanceId, $userId);
    }

    /** @return array{to_pay:float, link:?int, status:string, header:list<mixed>, drawn:float, remaining:float, payments:int, deductions:int} */
    private function takenOverAdvanceState(ContainerInterface $container, int $supplierId, int $advanceId, int $finalId): array
    {
        $db = $container->get(Connection::class);
        $repo = $container->get(PurchaseInvoiceRepository::class);
        $final = $repo->find($finalId, $supplierId);
        $balance = (new PurchaseAdvanceDraw($db))->balance($supplierId, $repo->find($advanceId, $supplierId));
        $count = static fn (string $table): int => (int) $db->pdo()->query("SELECT COUNT(*) FROM {$table} WHERE supplier_id = {$supplierId}")->fetchColumn();
        return [
            'to_pay' => (float) $final['amount_to_pay'],
            'link' => $final['advance_purchase_invoice_id'] !== null ? (int) $final['advance_purchase_invoice_id'] : null,
            'status' => (string) $final['status'],
            'header' => $db->pdo()->query("SELECT paid_at, settled_outside_amount, advance_paid_amount, advance_paid_amount_source FROM purchase_invoices WHERE id = {$finalId}")->fetch(\PDO::FETCH_NUM),
            'drawn' => $balance['drawn'],
            'remaining' => $balance['remaining'],
            'payments' => $count('payment_matches'),
            'deductions' => $count('purchase_advance_deductions'),
        ];
    }
}
