<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Abra;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AbraImportRepository;
use PDO;

/**
 * Jednorázová oprava dat z dřívějšího převodu při první synchronizaci po aktualizaci.
 * Synchronizace čte jen změněné záznamy, takže opravu mapování u záznamů beze změny
 * udělá až tato oprava nad úsporným čtením zdroje ({@see AbraSnapshotBuilder}):
 *
 *  - účet protistrany bankovního pohybu: dřívější převod do něj zapsal protiúčet
 *    kontace (`code:321000`), ne bankovní účet (`buc`, `smerKod`, IBAN),
 *  - platební údaje přijatých dokladů (účet dodavatele, VS, KS), dřív nepřevzaté,
 *  - kurzové rozdíly a přecenění interním dokladem jako kurzová vazba na doklad
 *    ({@see AbraDocumentRelationLinker::linkInternalSettlements()}).
 *
 * Ručně změněné údaje se nepřepisují. Verze se ukládá do stavu synchronizace.
 */
final class AbraLegacyRepair
{
    /**
     * 2: interní doklady s DPH (účtenky, oprava § 46), které převod dřív vynechával.
     * 3: zálohy minulých let v počátečním stavu účtu 314 ({@see AbraSnapshotBuilder}).
     */
    public const VERSION = 3;

    public function __construct(
        private readonly Connection $db,
        private readonly AbraImportRepository $imports,
    ) {}

    /**
     * @param array<string,list<array<string,mixed>>> $source
     * @param array<string,mixed> $report
     */
    public function apply(int $supplierId, ?int $userId, array $source, array &$report): void
    {
        $this->repairBankCounterparties($supplierId, $source['banka'] ?? [], $report);
        foreach (['faktura-prijata', 'zavazek'] as $evidence) {
            $this->repairPurchasePayments($supplierId, $evidence, $source[$evidence] ?? [], $report);
        }
        $this->repairFxLinks($supplierId, $userId, $source['vazba'] ?? [], $report);
        $this->repairTaxDocumentPaidDates($supplierId, $report);
    }

    /** Uhrazený ZDD bez data úhrady: datem přijetí úplaty je jeho DUZP ({@see AbraDocumentMapper}). */
    private function repairTaxDocumentPaidDates(int $supplierId, array &$report): void
    {
        $stmt = $this->db->pdo()->prepare("UPDATE purchase_invoices p
            JOIN abra_flexi_import_map m ON m.supplier_id = p.supplier_id AND m.target_id = p.id
                AND m.kind IN ('faktura-prijata', 'zavazek') AND m.target_type = 'purchase_invoice'
            SET p.paid_at = p.tax_date
            WHERE p.supplier_id = ? AND p.document_kind = 'tax_document' AND p.status = 'paid'
              AND p.paid_at IS NULL AND p.tax_date IS NOT NULL");
        $stmt->execute([$supplierId]);
        if ($stmt->rowCount() > 0) $report['counts']['tax_document_paid_dates_repaired'] = $stmt->rowCount();
    }

    /** @param list<array<string,mixed>> $rows @param array<string,mixed> $report */
    private function repairBankCounterparties(int $supplierId, array $rows, array &$report): void
    {
        $update = $this->db->pdo()->prepare("UPDATE bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
            SET bt.counterparty_account = ?, bt.counterparty_bank = ?
            WHERE bt.id = ? AND bs.supplier_id = ?
              AND (bt.counterparty_account IS NULL OR bt.counterparty_account LIKE 'code:%')");
        $count = 0;
        foreach ($rows as $row) {
            $key = AbraSource::sourceKey($row);
            $account = AbraPaymentMapper::counterpartyAccount($row);
            if ($key === '') continue;
            $mapped = $this->imports->lookup($supplierId, 'banka', $key);
            if ($mapped === null || ($mapped['target_type'] ?? '') !== 'bank_transaction') continue;
            $update->execute([$account !== '' ? $account : null, ($account !== '' ? AbraPaymentMapper::counterpartyBank($row) : '') ?: null,
                (int) $mapped['target_id'], $supplierId]);
            $count += $update->rowCount();
        }
        if ($count > 0) $report['counts']['bank_counterparties_repaired'] = $count;
    }

    /** @param list<array<string,mixed>> $rows @param array<string,mixed> $report */
    private function repairPurchasePayments(int $supplierId, string $evidence, array $rows, array &$report): void
    {
        $update = $this->db->pdo()->prepare('UPDATE purchase_invoices SET
                payment_account_number = COALESCE(payment_account_number, ?),
                payment_bank_code = COALESCE(payment_bank_code, ?),
                payment_iban = COALESCE(payment_iban, ?),
                payment_variable_symbol = COALESCE(payment_variable_symbol, ?),
                payment_constant_symbol = COALESCE(payment_constant_symbol, ?)
            WHERE supplier_id = ? AND id = ? AND payment_account_source IS NULL
              AND payment_account_number IS NULL AND payment_iban IS NULL');
        $count = 0;
        foreach ($rows as $row) {
            $key = AbraSource::sourceKey($row);
            if ($key === '') continue;
            $mapped = $this->imports->lookup($supplierId, $evidence, $key);
            if ($mapped === null || ($mapped['target_type'] ?? '') !== 'purchase_invoice') continue;
            $payment = AbraDocumentMapper::paymentDetails($row);
            if ($payment['payment_account'] === '' && $payment['payment_iban'] === '' && $payment['payment_variable_symbol'] === '') continue;
            $update->execute([$payment['payment_account'] ?: null, $payment['payment_bank_code'] ?: null,
                $payment['payment_iban'] ?: null, $payment['payment_variable_symbol'] ?: null,
                $payment['payment_constant_symbol'] ?: null, $supplierId, (int) $mapped['target_id']]);
            $count += $update->rowCount();
        }
        if ($count > 0) $report['counts']['purchase_payment_details_repaired'] = ($report['counts']['purchase_payment_details_repaired'] ?? 0) + $count;
    }

    /** @param list<array<string,mixed>> $rows @param array<string,mixed> $report */
    private function repairFxLinks(int $supplierId, ?int $userId, array $rows, array &$report): void
    {
        if ($rows === []) return;
        $links = AbraDocumentRelationLinker::links(['vazba' => $rows]);
        $codes = [];
        foreach ($rows as $row) {
            foreach (['a', 'b'] as $end) {
                $relation = AbraSource::relation($row[$end . '@ref'] ?? null);
                if ($relation === null || $relation['evidence'] !== 'interni-doklad') continue;
                $code = trim((string) preg_replace('/^code:/', '', (string) ($row[$end] ?? '')));
                if ($code !== '') $codes['interni-doklad|' . $relation['key']] = $code;
            }
        }
        $find = $this->db->pdo()->prepare("SELECT e.id FROM journal_entries e
            JOIN abra_flexi_import_map m ON m.supplier_id = e.supplier_id AND m.target_id = e.id
                AND m.kind = 'ucetni-denik' AND m.target_type = 'journal_entry'
            WHERE e.supplier_id = ? AND e.document_no = ? AND e.source_type = 'manual' AND e.reversed_by IS NULL
            ORDER BY e.id");
        $entries = [];
        foreach ($codes as $key => $code) {
            $find->execute([$supplierId, mb_substr($code, 0, 50)]);
            $ids = array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN));
            if ($ids !== []) $entries[$key] = $ids;
        }
        $before = (int) ($report['counts']['internal_settlements_linked'] ?? 0);
        (new AbraDocumentRelationLinker($this->db, $this->imports))
            ->linkInternalSettlements($supplierId, $userId, $links, [], $entries, $report);
        $linked = (int) ($report['counts']['internal_settlements_linked'] ?? 0) - $before;
        if ($linked > 0) {
            $report['counts']['fx_links_repaired'] = $linked;
            $report['counts']['internal_settlements_linked'] = $before;
        }
    }
}
