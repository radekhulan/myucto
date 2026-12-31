<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Bank\Match\GatewayPayout;
use PDO;

/**
 * Platba přišla dřív, než v aplikaci vznikla vydaná faktura: vystavila se až po importu
 * výpisu, nebo se faktury převzaly z jiného systému dávkou. Import výpisu ji tehdy neměl
 * s čím spárovat a další import už známý pohyb přeskočí. Obdoba {@see PurchaseBankRematch}
 * pro vydané faktury; o spárování rozhodují pravidla párování, tady se jen vybírají pohyby.
 *
 * Kromě shodného symbolu a částky se vyberou i výplaty z platebních terminálů a bran
 * v okolí faktur, protože ty se skládají z více faktur a jejich částka na dokladu není.
 */
final class IssuedBankRematch
{
    /** Nejvýš tolik pohybů se přepáruje po vystavení jedné faktury (uživatel na ně čeká). */
    private const LIMIT_SINGLE = 50;
    /** Totéž po dávkovém převzetí faktur. */
    private const LIMIT_BATCH = 500;
    /** Jak daleko před datem vystavení může platba ležet. */
    private const DAYS_BEFORE_ISSUE = 90;
    /** Výplaty terminálu za měsíc, který souhrnná faktura uzavírá, a nejbližší dny po prodeji. */
    private const PAYOUT_DAYS_BEFORE = 31;
    private const PAYOUT_DAYS_AFTER = 7;

    public function __construct(
        private readonly Connection $db,
        private readonly TransactionRematcher $rematcher,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Chyba párování nesmí shodit vystavení ani import, faktura už platí.
     *
     * @param list<int> $invoiceIds
     * @return array{considered:int, newly_matched:int}
     */
    public function afterIssued(int $supplierId, array $invoiceIds, ?int $userId): array
    {
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn (int $id): bool => $id > 0)));
        if ($supplierId <= 0 || $invoiceIds === []) {
            return ['considered' => 0, 'newly_matched' => 0];
        }
        $pdo = $this->db->pdo();
        try {
            return TransactionFailure::retrying($pdo, fn (): array => $this->run($supplierId, $invoiceIds, $userId));
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            try {
                $this->activity->log('invoice.bank_rematch_failed', $userId, 'invoice', $invoiceIds[0],
                    ['message' => $e->getMessage(), 'invoices' => count($invoiceIds)], supplierId: $supplierId);
            } catch (\Throwable $auditFailure) {
                if (TransactionFailure::rollbackIfAborted($pdo, $auditFailure)) {
                    throw $auditFailure;
                }
            }
            return ['considered' => 0, 'newly_matched' => 0];
        }
    }

    /**
     * @param list<int> $invoiceIds
     * @return array{considered:int, newly_matched:int}
     */
    private function run(int $supplierId, array $invoiceIds, ?int $userId): array
    {
        [$keys, $amounts, $from, $to] = $this->documents($supplierId, $invoiceIds);
        if ($from === null || $to === null) {
            return ['considered' => 0, 'newly_matched' => 0];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.id, bt.statement_id, bt.posted_at, bt.amount, bt.variable_symbol, bt.counterparty_name, bt.description
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE " . BankStatementOwnershipResolver::sql('bs') . "
                AND bt.amount > 0
                AND bt.match_status IN ('unmatched', 'auto_partial')
                AND " . BankNoticeLifecycle::activeSql('bt') . "
                AND bt.posted_at >= DATE_SUB(?, INTERVAL " . self::DAYS_BEFORE_ISSUE . " DAY)
              ORDER BY bt.posted_at, bt.id"
        );
        $stmt->execute([...BankStatementOwnershipResolver::params($supplierId), $from]);
        $payoutFrom = date('Y-m-d', (int) strtotime($from . ' -' . self::PAYOUT_DAYS_BEFORE . ' days'));
        $payoutTo = date('Y-m-d', (int) strtotime($to . ' +' . self::PAYOUT_DAYS_AFTER . ' days'));
        $limit = count($invoiceIds) === 1 ? self::LIMIT_SINGLE : self::LIMIT_BATCH;
        $transactions = $statements = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $key = VariableSymbolNormalizer::matchKey((string) ($row['variable_symbol'] ?? ''));
            $posted = substr((string) $row['posted_at'], 0, 10);
            if (($key !== '' && isset($keys[$key]))
                || isset($amounts[number_format((float) $row['amount'], 2, '.', '')])
                || ($posted >= $payoutFrom && $posted <= $payoutTo
                    && GatewayPayout::detect($row['counterparty_name'], $row['description'], (float) $row['amount']) !== null)) {
                $transactions[] = (int) $row['id'];
                $statements[] = (int) $row['statement_id'];
                if (count($transactions) >= $limit) break;
            }
        }
        $stmt->closeCursor();
        if ($transactions === []) {
            return ['considered' => 0, 'newly_matched' => 0];
        }
        $result = $this->rematcher->rematch($transactions, $userId);
        $this->rematcher->recountStatements($statements);
        if ($result['newly_matched'] > 0 || $result['newly_partial'] > 0) {
            $this->activity->log('invoice.bank_rematched', $userId, 'invoice', $invoiceIds[0], [
                'invoices'      => count($invoiceIds),
                'considered'    => count($transactions),
                'newly_matched' => $result['newly_matched'],
                'newly_partial' => $result['newly_partial'],
            ], supplierId: $supplierId);
        }
        return ['considered' => count($transactions), 'newly_matched' => $result['newly_matched']];
    }

    /**
     * @param list<int> $invoiceIds
     * @return array{0:array<string,true>, 1:array<string,true>, 2:?string, 3:?string}
     */
    private function documents(int $supplierId, array $invoiceIds): array
    {
        $keys = $amounts = [];
        $from = $to = null;
        foreach (array_chunk($invoiceIds, 1000) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT varsymbol, payment_variable_symbol, issue_date, ROUND(amount_to_pay - paid_total, 2) AS remaining
                   FROM invoices
                  WHERE supplier_id = ? AND invoice_type IN ('invoice', 'proforma')
                    AND status IN ('issued', 'sent', 'reminded') AND amount_to_pay > paid_total
                    AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                foreach (['varsymbol', 'payment_variable_symbol'] as $column) {
                    $key = VariableSymbolNormalizer::matchKey((string) ($row[$column] ?? ''));
                    if ($key !== '') $keys[$key] = true;
                }
                $amounts[number_format((float) $row['remaining'], 2, '.', '')] = true;
                $issued = substr((string) $row['issue_date'], 0, 10);
                $from = $from === null || $issued < $from ? $issued : $from;
                $to = $to === null || $issued > $to ? $issued : $to;
            }
        }
        return [$keys, $amounts, $from, $to];
    }
}
