<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AdvanceDeductionRepository;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Invoice\PaidWithoutPaymentRepair;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Srovnání převzatých faktur, kterým úhrada zálohy spárovaná po převodu odečetla zálohu
 * podruhé: částka faktury už byla po odpočtu ({@see TakenOverPurchaseAdvance::deduction()}),
 * přesto dostala uhrazenou zálohu do hlavičky a doplatek zmizel z částky k úhradě.
 *
 * Sama se mění jen částka v hlavičce, kterou prokazatelně doplnila vazba (původ `linked`), a jen
 * když výši odpočtu dokládá živý převzatý zápis. Vazba na zálohu, deník ani DPH se nemění.
 * Starší částka bez původu a odpočet, který zápis nedokládá, se jen vypíšou ke kontrole: uživatel je
 * srovná částkou, kterou ověřil podle dokladů, a ta je od té doby jeho (`manual`). Ruční částka
 * se nemění ani nevypisuje.
 *
 * Faktura, která tím přestane být krytá úhradami, se vrátí mezi neuhrazené; má-li závazek
 * v deníku vyrovnaný nebo ji jako uhrazenou označil uživatel, zůstane uhrazená.
 */
final class TakenOverAdvanceRepair
{
    public const AUDIT_ACTION = 'purchase_invoice.advance_amount_repaired';
    public const AUDIT_SOURCE = 'repair-taken-over-advance';

    public function __construct(
        private readonly Connection $db,
        private readonly PaidWithoutPaymentRepair $paid,
        private readonly ActivityLogger $logger,
    ) {}

    /** Počet faktur, které jde srovnat. Pro auto-backfill v migrate.php. */
    public function pending(): int
    {
        return count(array_filter($this->candidates(null), static fn (array $c): bool => !$c['review']));
    }

    /**
     * Dry-run nic nezapíše. `reopened` = faktura se vrátila (vrátí) mezi neuhrazené,
     * `review` = nemění se, částku má ověřit uživatel. `target` = uhrazená záloha po nápravě,
     * u faktury ke kontrole návrh podle závazku v zápisu, null = ani ten zápis nedokládá.
     *
     * `$finalId` a `$verified` = jediná faktura a uhrazená záloha, kterou u ní uživatel ověřil podle dokladů.
     *
     * @return list<array{supplier_id:int, final_id:int, advance_id:int, amount:float, target:?float, status:string, paid_at:?string, settled:float, reopened:bool, review:bool, verified:?float, basis:array<string,mixed>}>
     */
    public function run(?int $supplierId, bool $apply, ?int $finalId = null, ?float $verified = null): array
    {
        $out = [];
        foreach ($this->candidates($supplierId, $finalId, $verified) as $candidate) {
            if (!$apply || $candidate['review'] || $this->repair($candidate)) {
                $out[] = $candidate;
            }
        }
        return $out;
    }

    /**
     * Srovná jednu fakturu vybranou v {@see run()}. Pod zámkem dokladů a zápisu znovu ověří
     * vše, o co se výběr opíral; změnil-li se mezitím kandidát v čemkoli, nezapíše nic.
     * Hlavička, stav úhrady i záznam v historii vzniknou najednou, nebo vůbec.
     *
     * @param array{supplier_id:int, final_id:int, advance_id:int, amount:float, target:?float, status:string, paid_at:?string, settled:float, reopened:bool, review:bool, verified:?float, basis:array<string,mixed>} $candidate
     */
    public function repair(array $candidate): bool
    {
        return TransactionFailure::retrying($this->db->pdo(), fn (): bool => $this->repairLocked($candidate));
    }

    /** @param array{supplier_id:int, final_id:int, advance_id:int, amount:float, target:?float, status:string, paid_at:?string, settled:float, reopened:bool, review:bool, verified:?float, basis:array<string,mixed>} $candidate */
    private function repairLocked(array $candidate): bool
    {
        $pdo = $this->db->pdo();
        $supplierId = $candidate['supplier_id'];
        $finalId = $candidate['final_id'];
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        else $pdo->exec('SAVEPOINT taken_over_advance_repair');
        try {
            // Zámky před prvním čtením: ostatní dotazy pak vidí stav, který už nikdo nezmění.
            (new AdvanceDeductionRepository($this->db))->lockDocuments($supplierId, 'purchase_invoice', [$finalId, $candidate['advance_id']]);
            (new DocumentPostingGroup($this->db))->active($supplierId, 'purchase_invoice', $finalId, true);
            $current = $this->candidates($supplierId, $finalId, $candidate['verified'])[0] ?? null;
            if ($current !== $candidate || $current['review'] || $current['target'] === null) {
                if ($ownTx) $pdo->rollBack();
                else $pdo->exec('RELEASE SAVEPOINT taken_over_advance_repair');
                return false;
            }
            $target = $this->unpaidAfterReset($supplierId, $finalId, $candidate['target'], true);
            $audit = ['source' => self::AUDIT_SOURCE, 'advance_id' => $candidate['advance_id'], 'advance_paid_amount' => $candidate['amount'],
                'advance_paid_amount_after' => $candidate['target'], 'verified_by_user' => $candidate['verified'] !== null,
                'note' => 'Uhrazená záloha srovnaná s odpočtem v převzatém zápisu faktury.'];
            if ($target !== null) {
                $audit += ['from' => 'paid', 'to' => $target, 'previous_paid_at' => $candidate['paid_at']];
            }
            $pdo->prepare(
                "UPDATE purchase_invoices SET advance_paid_amount = ?, advance_paid_amount_source = ?"
                    . ($target !== null ? ', status = ?, paid_at = NULL' : '') . ' WHERE id = ? AND supplier_id = ?'
            )->execute([$candidate['target'], $candidate['verified'] !== null ? 'manual' : 'linked', ...($target !== null ? [$target] : []), $finalId, $supplierId]);
            if ($candidate['target'] > $candidate['amount']) {
                $status = new AdvanceCoveredPaidStatus($this->db);
                if (($status->syncFinal($supplierId, $finalId)['to_status'] ?? null) === 'paid' || $status->syncOwnPayments($supplierId, $finalId, false)) {
                    $audit += ['from' => $candidate['status'], 'to' => 'paid'];
                }
            }
            $this->logger->log($target !== null ? PaidWithoutPaymentRepair::PURCHASE_AUDIT_ACTION : self::AUDIT_ACTION,
                null, 'purchase_invoice', $finalId, $audit, null, null, $supplierId);
            if ($ownTx) $pdo->commit();
            else $pdo->exec('RELEASE SAVEPOINT taken_over_advance_repair');
            return true;
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (!$ownTx && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT taken_over_advance_repair');
                $pdo->exec('RELEASE SAVEPOINT taken_over_advance_repair');
            }
            throw $e;
        }
    }

    /** @return list<array{supplier_id:int, final_id:int, advance_id:int, amount:float, target:?float, status:string, paid_at:?string, settled:float, reopened:bool, review:bool, verified:?float, basis:array<string,mixed>}> */
    private function candidates(?int $supplierId, ?int $finalId = null, ?float $verified = null): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT f.supplier_id, f.id, f.advance_purchase_invoice_id AS advance_id, f.advance_paid_amount AS amount, f.advance_paid_amount_source AS origin,
                    f.total_with_vat AS total, f.settled_outside_amount AS outside, f.status, f.paid_at, (" . PurchaseSettledExpr::settled('f') . ") AS settled
               FROM purchase_invoices f
              WHERE f.advance_purchase_invoice_id IS NOT NULL AND f.document_kind = 'invoice' AND f.status IN ('received', 'booked', 'paid')
                AND " . DocumentPostingGroup::postedEntryExistsSql('purchase_invoice', 'f.id', 'f.supplier_id', 'e', 'AND ' . TakenOverRecord::journalEntrySql('e'))
            // Ruční částku změní jen další výslovné ověření téže faktury.
            . ($verified === null ? " AND NOT (f.advance_paid_amount_source <=> 'manual')" : '')
            . ' AND NOT ' . LinkedAdvanceAmount::settledInSourceSql('f')
            . ($supplierId !== null ? ' AND f.supplier_id = ?' : '') . ($finalId !== null ? ' AND f.id = ?' : '')
            . ' ORDER BY f.supplier_id, f.id'
        );
        $stmt->execute(array_values(array_filter([$supplierId, $finalId], static fn (?int $id): bool => $id !== null)));
        $bySupplier = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bySupplier[(int) $r['supplier_id']][(int) $r['id']] = $r;
        }
        $source = new TakenOverPurchaseAdvance($this->db);
        $out = [];
        foreach ($bySupplier as $sid => $finals) {
            $deductions = $source->deductions($sid, array_map(intval(...), array_column($finals, 'advance_id', 'id')));
            foreach ($finals as $id => $r) {
                $deduction = $deductions[$id] ?? null;
                $amount = (float) $r['amount'];
                if ($deduction === null || ($r['origin'] !== 'manual' && !PurchaseAdvanceDraw::needsReview($deduction, $amount, (float) $r['outside'], (float) $r['total']))) {
                    continue;
                }
                if ($verified !== null && ($verified < 0.0 || $verified > (float) $r['total'])) {
                    throw new \InvalidArgumentException('Uhrazená záloha musí být od nuly do částky faktury.');
                }
                $review = $verified === null && ($deduction['amount'] === null || $r['origin'] !== 'linked');
                $target = $verified ?? $deduction['header'];
                $out[] = ['supplier_id' => $sid, 'final_id' => $id, 'advance_id' => (int) $r['advance_id'], 'amount' => $amount, 'target' => $target,
                    'status' => (string) $r['status'], 'paid_at' => $r['paid_at'], 'settled' => (float) $r['settled'],
                    'reopened' => !$review && $target !== null && $this->unpaidAfterReset($sid, $id, $target) !== null, 'review' => $review, 'verified' => $verified,
                    // Zbytek podkladů rozhodnutí, aby se pod zámkem poznala i jejich změna.
                    'basis' => ['origin' => $r['origin'], 'total' => (float) $r['total'], 'deduction' => $deduction]];
            }
        }
        return $out;
    }

    /**
     * Stav, do kterého se vrátí faktura `paid`, kterou po srovnání hlavičky na `$target` nekryjí
     * evidované úhrady ani deník. Null = stav zůstane.
     */
    private function unpaidAfterReset(int $supplierId, int $finalId, float $target, bool $currentRead = false): ?string
    {
        // Chyba označila uhrazenou jen fakturu, kterou druhý odpočet zálohy spolu s úhradami
        // kryje celou. Zbytek po nápravě = dnešní zbytek + záloha odečtená podruhé.
        $rest = '(' . PurchaseSettledExpr::unsettledAmount('f', $currentRead) . ')';
        // Bez vlastní úhrady dostala faktura datum úhrady zálohy; jiné datum je uhrazení převzaté ze zdroje.
        $settled = 'ABS(' . PurchaseSettledExpr::settled('f', currentRead: $currentRead) . ') >= 0.005';
        $rate = "(CASE WHEN c.code = 'CZK' THEN 1 ELSE COALESCE(NULLIF(f.exchange_rate, 0), 1) END)";
        $stmt = $this->db->pdo()->prepare(
            "SELECT IF(f.booked_at IS NOT NULL OR " . DocumentPostingGroup::postedEntryExistsSql('purchase_invoice', 'f.id', 'f.supplier_id', 'tpe') . ", 'booked', 'received')
               FROM purchase_invoices f
               JOIN currencies c ON c.id = f.currency_id
               JOIN purchase_invoices a ON a.id = f.advance_purchase_invoice_id AND a.supplier_id = f.supplier_id
              WHERE f.supplier_id = ? AND f.id = ? AND f.status = 'paid'
                AND ({$settled} OR DATE(f.paid_at) <=> DATE(a.paid_at))
                AND (NOT " . PaidWithoutPaymentRepair::manuallyPaidPurchaseSql('f') . " OR COALESCE(" . AdvanceCoveredPaidStatus::paidDecisionSql('f') . ", 'paid') <> 'paid')
                AND {$rest} * {$rate} <= " . FxPaymentSettlement::AMOUNT_TOLERANCE . "
                AND (f.advance_paid_amount - ? + {$rest}) * {$rate} > " . FxPaymentSettlement::AMOUNT_TOLERANCE
        );
        $stmt->execute([$supplierId, $finalId, $target]);
        $status = $stmt->fetchColumn();
        return $status === false || $this->paid->closedPurchases($supplierId, [$finalId]) !== [] ? null : (string) $status;
    }
}
