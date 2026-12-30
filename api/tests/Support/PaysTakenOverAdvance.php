<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\AdvanceSettlementSync;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPaymentsService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use Psr\Container\ContainerInterface;

/** Úhrada převzaté zálohy spárovaná až v MyÚčtu a stav, který po ní opakovaný převod nesmí změnit. */
trait PaysTakenOverAdvance
{
    private function payTakenOverAdvance(ContainerInterface $container, int $supplierId, int $userId, int $advanceId, float $amount, string $date, string $currency = 'CZK'): void
    {
        $pdo = $container->get(Connection::class)->pdo();
        $pdo->prepare(
            'INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, imported_by)
             VALUES (?, "rucni.gpc", ?, "1000000005", "0100", ?, ?, ?)'
        )->execute([$supplierId, hash('sha256', uniqid('zaloha', true)), $currency, $date, $userId]);
        $pdo->prepare(
            'INSERT INTO bank_transactions (statement_id, source, posted_at, amount, currency, match_status) VALUES (?, "statement", ?, ?, ?, "manual")'
        )->execute([(int) $pdo->lastInsertId(), $date, -$amount, $currency]);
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

    /**
     * Balíček podkladů převzaté faktury a její otevřený závazek v saldokontu.
     *
     * @return array{payment:string, evidence:string, rows:list<array{0:?float, 1:?float, 2:string}>, saldo:float, full:list<array<string,mixed>>}
     */
    private function takenOverPackage(ContainerInterface $container, int $supplierId, int $finalId, int $year): array
    {
        $built = $container->get(JournalDocumentPaymentsService::class)->build($supplierId,
            [['doc_kind' => 'purchase_invoice', 'doc_id' => $finalId, 'our_no' => '']], ['purchase_invoices' => true, 'bank' => true, 'cash' => true], 'Firma');
        $period = $container->get(AccountingPeriodRepository::class)->findByYear($supplierId, $year);
        $saldo = 0.0;
        foreach ($container->get(SaldoService::class)->build($supplierId, (int) $period['id'], $year . '-12-31', '321')['accounts'] as $account) {
            foreach ($account['partners'] as $partner) {
                foreach ($partner['items'] as $item) {
                    $saldo += (int) $item['doc_id'] === $finalId ? (float) $item['remaining_czk'] : 0.0;
                }
            }
        }
        return $built['columns'][0] + [
            'rows' => array_map(static fn (array $r): array => [$r['amount'], $r['advance_amount'], $r['currency']], $built['rows']),
            'saldo' => round($saldo, 2),
            'full' => $built['rows'],
        ];
    }
}
