<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AdvanceDeductionRepository;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Uhrazená záloha, kterou konečná přijatá faktura odečítá (`advance_paid_amount`,
 * z něj generovaný `amount_to_pay`).
 *
 * Částka se bere z evidovaných úhrad zálohy (zaúčtované bankovní párování a pokladna),
 * u zálohy uhrazené ve stavu „uhrazeno" bez evidované úhrady z celé částky zálohy.
 * Nejvýš do výše konečné faktury.
 *
 * Doplňuje se při propojení faktury se zálohou a znovu, když se záloha uhradí až
 * po propojení ({@see fillFinalsOfAdvance()}). Jinak by konečná faktura dál chtěla
 * doplatit i zálohu, přestože je účetně vyrovnaná (issue #313). Nenulová částka se
 * přepočítá znovu jen tehdy, když ji vypočítala vazba. Ruční korekce a starší
 * nenulové částky bez doloženého původu zůstávají.
 *
 * Konečná faktura, která zálohu odečítá odpočtovým řádkem ({@see PurchaseAdvanceDeduction}),
 * má zálohu odečtenou už v celkové částce. Hlavička ji pak neodečítá (0), jinak by
 * `amount_to_pay` zálohu odečetl podruhé.
 *
 * Faktura s víc zálohami ({@see PurchaseAdvanceLinks}) nese v hlavičce součet uhrazených
 * záloh bez DDKP; ten skládá {@see PurchaseAdvanceLinks::sync()} z {@see forFinal()}
 * po zálohách. Backfill níž ({@see candidates()}) prochází jen vazbu hlavičkou.
 */
final class LinkedAdvanceAmount
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Částka zálohy pro konečnou fakturu (`$finalId` = konečná faktura, je-li už uložená).
     *
     * @param array<string,mixed> $advance řádek zálohy (id, status, total_with_vat, paid_amount_invoice_ccy)
     */
    public function forFinal(int $supplierId, array $advance, float $finalTotal, ?int $finalId = null): float
    {
        if ($finalId !== null && ($this->finalDeductsAdvance($finalId, (int) $advance['id'])
            || (new TakenOverPurchaseAdvance($this->db))->deductedAmount($supplierId, (int) $advance['id'], $finalId) > 0.0)) {
            return 0.0;
        }
        // Zálohu sdílenou víc fakturami čerpá tahle jen ze zbytku po ostatních.
        $base = $this->paidBase($supplierId, $advance)
            - (new PurchaseAdvanceDraw($this->db))->drawnByOthers($supplierId, (int) $advance['id'], $finalId ?? 0);
        return max(0.0, min($base, $finalTotal));
    }

    /**
     * Uhrazená záloha v její měně, ze které konečné faktury čerpají: evidované úhrady,
     * u zálohy uhrazené ve stavu „uhrazeno" bez evidované úhrady celá částka zálohy.
     *
     * @param array<string,mixed> $advance řádek zálohy (id, status, total_with_vat, paid_amount_invoice_ccy)
     */
    public function paidBase(int $supplierId, array $advance): float
    {
        $paid = $this->paidAdvanceAmount((int) $advance['id'], $supplierId);
        $paidInInvoiceCurrency = (float) ($advance['paid_amount_invoice_ccy'] ?? 0);
        return $paidInInvoiceCurrency > 0.0
            ? $paidInInvoiceCurrency
            : ($paid > 0.0
                ? $paid
                : (($advance['status'] ?? '') === 'paid' ? (float) $advance['total_with_vat'] : 0.0));
    }

    public function setHeaderLink(int $supplierId, int $finalId, int $advanceId, float $amount): void
    {
        $automatic = self::automaticSql('purchase_invoices');
        $this->db->pdo()->prepare(
            "UPDATE purchase_invoices
                SET advance_purchase_invoice_id = ?, advance_link_suggested_id = NULL,
                    advance_paid_amount_source = IF({$automatic}, 'linked', advance_paid_amount_source),
                    advance_paid_amount = IF({$automatic}, ?, advance_paid_amount)
              WHERE id = ? AND supplier_id = ?"
        )->execute([$advanceId, round($amount, 2), $finalId, $supplierId]);
    }

    /**
     * Obnovením se znovu uplatní jen čerpání, které mezitím nepoužil jiný doklad.
     * Volající mění stav s přepočtem v jedné transakci.
     */
    public function onRestored(int $supplierId, int $finalId): void
    {
        $links = new PurchaseAdvanceLinks($this->db);
        $advanceIds = $links->advanceIds($supplierId, $finalId);
        if ($advanceIds === [] || (new TakenOverRecord($this->db))->isDocument($supplierId, 'purchase_invoice', $finalId)) {
            return;
        }
        (new AdvanceDeductionRepository($this->db))->lockDocuments($supplierId, 'purchase_invoice', $advanceIds);
        if ($links->isMulti($supplierId, $finalId)) {
            $links->sync($supplierId, $finalId);
            return;
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT f.total_with_vat AS final_total, f.advance_paid_amount, f.advance_paid_amount_source,
                    a.id, a.status, a.total_with_vat, a.paid_amount_invoice_ccy
               FROM purchase_invoices f
               JOIN purchase_invoices a ON a.id = f.advance_purchase_invoice_id AND a.supplier_id = f.supplier_id
              WHERE f.supplier_id = ? AND f.id = ? AND f.document_kind = 'invoice'
              FOR UPDATE"
        );
        $stmt->execute([$supplierId, $finalId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $this->finalDeductsAdvance($finalId, (int) $row['id'])) {
            return;
        }
        $remaining = $row['status'] === 'cancelled'
            ? 0.0 : $this->forFinal($supplierId, $row, (float) $row['final_total'], $finalId);
        $amount = $row['advance_paid_amount_source'] === 'linked'
            ? $remaining : min((float) $row['advance_paid_amount'], $remaining);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_paid_amount = ? WHERE id = ? AND supplier_id = ?')
            ->execute([round($amount, 2), $finalId, $supplierId]);
    }

    /**
     * Doplní nebo přepočítá automaticky určenou částku konečných faktur zálohy.
     * Vrací ID upravených faktur.
     *
     * @return list<int>
     */
    public function fillFinalsOfAdvance(int $supplierId, int $advanceId, ?int $syncedFinalId = null): array
    {
        $pdo = $this->db->pdo();
        $advanceStmt = $pdo->prepare(
            "SELECT id, status, total_with_vat, paid_amount_invoice_ccy FROM purchase_invoices
              WHERE id = ? AND supplier_id = ? AND document_kind IN ('advance', 'tax_document') AND status <> 'cancelled'"
        );
        $advanceStmt->execute([$advanceId, $supplierId]);
        $advance = $advanceStmt->fetch(PDO::FETCH_ASSOC);
        if ($advance === false) {
            return [];
        }
        $posted = DocumentPostingGroup::postedEntryExistsSql('purchase_invoice', 'f.id', 'f.supplier_id', 'laj');
        $ledgerCondition = $syncedFinalId === null ? "NOT {$posted}" : 'f.id = ?';
        $finals = $pdo->prepare(
            "SELECT f.id, f.total_with_vat, f.advance_paid_amount FROM purchase_invoices f
              WHERE f.supplier_id = ? AND f.advance_purchase_invoice_id = ? AND f.document_kind = 'invoice'
                AND f.status IN ('draft', 'received', 'booked', 'paid') AND " . self::automaticSql('f') . "
                AND {$ledgerCondition}
                AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f') . '
              ORDER BY f.id'
        );
        $params = $syncedFinalId === null ? [$supplierId, $advanceId] : [$supplierId, $advanceId, $syncedFinalId];
        $finals->execute($params);
        $update = $pdo->prepare(
            "UPDATE purchase_invoices
                SET advance_paid_amount = ?, advance_paid_amount_source = 'linked'
              WHERE id = ? AND supplier_id = ? AND advance_purchase_invoice_id = ?
                AND status IN ('draft', 'received', 'booked', 'paid') AND " . self::automaticSql('purchase_invoices')
        );
        // Faktura s víc zálohami má uhrazené zálohy v hlavičce jako součet, ten přepočítá
        // vlastník vazby celý (nejen z nuly).
        $filled = $syncedFinalId === null ? (new PurchaseAdvanceLinks($this->db))->syncFinalsOfAdvance($supplierId, $advanceId) : [];
        foreach ($finals->fetchAll(PDO::FETCH_ASSOC) ?: [] as $final) {
            $amount = round($this->forFinal($supplierId, $advance, (float) $final['total_with_vat'], (int) $final['id']), 2);
            if ($amount === (float) $final['advance_paid_amount']) {
                continue;
            }
            $update->execute([$amount, (int) $final['id'], $supplierId, $advanceId]);
            if ($update->rowCount() > 0) {
                $filled[] = (int) $final['id'];
            }
        }
        return $filled;
    }

    private static function automaticSql(string $alias): string
    {
        return "({$alias}.advance_paid_amount_source = 'linked'
                  OR ({$alias}.advance_paid_amount_source IS NULL AND {$alias}.advance_paid_amount = 0))";
    }

    /**
     * Konečné faktury s nulovou uhrazenou zálohou, ačkoli jejich záloha už uhrazená je
     * (záloha spárovaná dřív, než dopočet při změně úhrady existoval). Převzaté doklady
     * se nemění. Pro auto-backfill v migrate.php.
     */
    public function pending(): int
    {
        return count($this->candidates(null));
    }

    /**
     * Doplní uhrazenou zálohu existujícím propojením. Dry-run nic nezapíše. Stav „uhrazeno"
     * konečných faktur pak srovná {@see AdvanceCoveredPaidStatus::syncFinalsOfAdvance()}.
     *
     * @return list<array{supplier_id:int, final_id:int, advance_id:int, amount:float}>
     */
    public function backfill(?int $supplierId, bool $apply): array
    {
        $rows = [];
        $status = new AdvanceCoveredPaidStatus($this->db);
        foreach ($this->candidates($supplierId) as $candidate) {
            $rows[] = $candidate;
            if (!$apply) continue;
            $this->fillFinalsOfAdvance($candidate['supplier_id'], $candidate['advance_id']);
            $status->syncFinalsOfAdvance($candidate['supplier_id'], $candidate['advance_id'], allowRevert: false);
        }
        return $rows;
    }

    /** @return list<array{supplier_id:int, final_id:int, advance_id:int, amount:float}> */
    private function candidates(?int $supplierId): array
    {
        $taken = new \MyInvoice\Service\Accounting\TakenOverRecord($this->db);
        $stmt = $this->db->pdo()->prepare(
            "SELECT f.supplier_id, f.id AS final_id, f.total_with_vat,
                    a.id, a.status, a.total_with_vat AS advance_total, a.paid_amount_invoice_ccy
               FROM purchase_invoices f
               JOIN purchase_invoices a ON a.id = f.advance_purchase_invoice_id AND a.supplier_id = f.supplier_id
              WHERE f.document_kind = 'invoice' AND f.status IN ('received', 'booked', 'paid')
                AND f.advance_paid_amount = 0 AND " . self::automaticSql('f') . "
                AND a.document_kind IN ('advance', 'tax_document') AND a.status <> 'cancelled'
                AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f')
            . ($supplierId !== null ? ' AND f.supplier_id = ?' : '')
            . ' ORDER BY f.supplier_id, f.id'
        );
        $stmt->execute($supplierId !== null ? [$supplierId] : []);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $sid = (int) $r['supplier_id'];
            if ($taken->isDocument($sid, 'purchase_invoice', (int) $r['final_id'])) continue;
            $amount = round($this->forFinal($sid, [
                'id' => (int) $r['id'], 'status' => $r['status'], 'total_with_vat' => $r['advance_total'],
                'paid_amount_invoice_ccy' => $r['paid_amount_invoice_ccy'],
            ], (float) $r['total_with_vat']), 2);
            if ($amount <= 0.0) continue;
            $out[] = ['supplier_id' => $sid, 'final_id' => (int) $r['final_id'], 'advance_id' => (int) $r['id'], 'amount' => $amount];
        }
        return $out;
    }

    private function finalDeductsAdvance(int $finalId, int $advanceId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoice_items pii
              WHERE pii.purchase_invoice_id = ? AND pii.advance_purchase_invoice_id = ? AND '
                . PurchaseAdvanceDeduction::deductionLineSql('pii') . ' LIMIT 1'
        );
        $stmt->execute([$finalId, $advanceId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Zaúčtované úhrady zálohy z banky a pokladny v měně zálohy. Bankovní úhrada z účtu
     * v jiné měně (korunová platba eurové zálohy) se převádí stejným pravidlem jako úhrada
     * dokladu ({@see PurchaseSettledExpr::bankAmountSql()}), tedy tak, jak ji nese
     * cizoměnová stopa řádku zálohy v bankovním zápisu. Vratka od dodavatele úhradu snižuje.
     */
    public function paidAdvanceAmount(int $advanceId, int $supplierId): float
    {
        $amount = PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'bs', 'pi', 'cur');
        $bank = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$amount}), 0)
               FROM payment_matches pm
               JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
               JOIN bank_statements bs ON bs.id = bt.statement_id
               JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pm.supplier_id = ? AND pm.purchase_invoice_id = ?
                AND EXISTS (SELECT 1 FROM journal_entries je
                             WHERE je.supplier_id = pm.supplier_id AND je.source_type = 'bank'
                               AND je.source_id = pm.bank_transaction_id AND je.reversed_by IS NULL)"
        );
        $bank->execute([$supplierId, $advanceId]);

        $cashAmount = PurchaseSettledExpr::cashAmountSql('cd', 'pi', 'cur');
        $cash = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$cashAmount}), 0)
               FROM cash_documents cd
               JOIN purchase_invoices pi ON pi.id = cd.purchase_invoice_id
               JOIN currencies cur ON cur.id = pi.currency_id
               JOIN journal_entries je
                 ON je.supplier_id = cd.supplier_id AND je.source_type = 'cash'
                AND je.source_id = cd.id AND je.reversed_by IS NULL
              WHERE cd.supplier_id = ? AND cd.purchase_invoice_id = ?"
        );
        $cash->execute([$supplierId, $advanceId]);

        return round((float) $bank->fetchColumn() + (float) $cash->fetchColumn(), 2);
    }
}
