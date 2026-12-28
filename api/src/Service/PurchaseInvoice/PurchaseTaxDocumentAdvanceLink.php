<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Migration\Pohoda\DocumentLinker;
use PDO;

/**
 * Vazba samostatného přijatého DDKP na přijatou zálohu (`parent_purchase_invoice_id`)
 * mimo editor dokladu: z detailu DDKP, z opravného nástroje převodu POHODY a z převodu.
 *
 * Co vazba mění (a proč ji smí i zaúčtovaný DDKP v podaném či uzavřeném období, stejně
 * jako vydaný DDKP v {@see \MyInvoice\Service\Invoice\TaxDocumentAdvanceLink}):
 *  - zápis DDKP ne: 343/314 účtuje {@see \MyInvoice\Service\Accounting\PostingService} bez
 *    ohledu na rodiče; evidence DPH a KH berou řádky a číslo DDKP, rodiče jen u dobropisu;
 *  - mění se saldokonto zálohy (314 vyúčtované DPH z DDKP), nabídka DDKP v odpočtu záloh
 *    (navázaný DDKP se samostatně nenabízí) a zaúčtování konečných faktur zálohy, které se
 *    teprve zaúčtují: odpočet zálohy s DDKP ({@see PurchaseAdvanceDeduction}). Konečnou
 *    fakturu zálohy, která odpočet nenese, vrací {@see impacts()}.
 * Odlišnosti od vydané strany: přijatý DDKP nemá vazbu na platbu (`invoice_payments`),
 * takže převzatý doklad vazbu dostat smí, a smí ji i záporný (opravný) DDKP dodavatele,
 * pokud navázané DDKP zálohy nepůjdou pod nulu.
 */
final class PurchaseTaxDocumentAdvanceLink
{
    private const EPS = 0.01;

    public function __construct(private readonly Connection $db) {}

    /**
     * Samostatné DDKP ve tvaru vstupu {@see PurchaseTaxDocumentAdvanceMatcher::match()}.
     *
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    public function taxDocuments(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT id, vendor_id, currency_id, total_with_vat, COALESCE(tax_date, issue_date) AS tax_date,
                        vendor_invoice_number, note_above_items, varsymbol, issue_date, status
                   FROM purchase_invoices
                  WHERE supplier_id = ? AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                    AND document_kind = 'tax_document' AND parent_purchase_invoice_id IS NULL
                    AND status <> 'cancelled' AND vendor_id IS NOT NULL
                  ORDER BY id"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'vendor_id' => (int) $r['vendor_id'],
                    'currency_id' => (int) $r['currency_id'],
                    'total' => round((float) $r['total_with_vat'], 2),
                    'tax_date' => $r['tax_date'] !== null ? (string) $r['tax_date'] : null,
                    'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
                    'text_advance' => DocumentLinker::advanceNumberFromText((string) ($r['note_above_items'] ?? '')),
                    'number' => (string) ($r['varsymbol'] ?? ''),
                    'issue_date' => (string) $r['issue_date'],
                    'status' => (string) $r['status'],
                ];
            }
        }
        return $out;
    }

    /**
     * Nestornované zálohy dodavatelů s částkou už navázaných DDKP a úhradami (banka,
     * pokladna, zápočet). `$payments` nahradí úhrady z databáze u záloh, které nese (převod
     * je zná z POHODY dřív, než je zapíše; opakovaný převod je tak nezdvojí).
     *
     * @param list<int> $vendorIds
     * @param array<int,list<array{date:string,amount:float}>>|null $payments id zálohy => úhrady
     * @return list<array<string,mixed>>
     */
    public function advances(int $supplierId, array $vendorIds, ?array $payments = null): array
    {
        $vendorIds = array_values(array_unique(array_map('intval', $vendorIds)));
        if ($vendorIds === []) {
            return [];
        }
        $pdo = $this->db->pdo();
        $rows = [];
        foreach (array_chunk($vendorIds, 500) as $chunk) {
            $stmt = $pdo->prepare(
                "SELECT id, vendor_id, currency_id, varsymbol, vendor_invoice_number, total_with_vat, issue_date, status
                   FROM purchase_invoices
                  WHERE supplier_id = ? AND vendor_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                    AND document_kind = 'advance' AND status <> 'cancelled'
                  ORDER BY id"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            array_push($rows, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $covered = $this->covered($supplierId, $ids);
        $payments = array_replace($this->payments($supplierId, $ids), $payments ?? []);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'vendor_id' => (int) $r['vendor_id'],
            'currency_id' => (int) $r['currency_id'],
            'number' => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
            'total' => round((float) $r['total_with_vat'], 2),
            'issue_date' => (string) $r['issue_date'],
            'status' => (string) $r['status'],
            'covered' => $covered[(int) $r['id']] ?? 0.0,
            'payments' => $payments[(int) $r['id']] ?? [],
        ], $rows);
    }

    /**
     * Zálohy téhož dodavatele a měny pro výběr v detailu DDKP. `suggested` = návrh podle
     * {@see PurchaseTaxDocumentAdvanceMatcher} (klíč v `key`), `fits` = DDKP se do zbytku
     * zálohy vejde.
     *
     * @return list<array<string,mixed>>
     */
    public function candidates(int $supplierId, int $taxDocumentId): array
    {
        $td = $this->taxDocuments($supplierId, [$taxDocumentId])[0] ?? null;
        if ($td === null) {
            return [];
        }
        $advances = array_values(array_filter($this->advances($supplierId, [$td['vendor_id']]),
            static fn (array $a): bool => $a['currency_id'] === $td['currency_id']));
        $match = (new PurchaseTaxDocumentAdvanceMatcher())->match([$td], $advances);
        $suggested = $match['links'][0] ?? null;
        $out = [];
        foreach ($advances as $a) {
            $remaining = round($a['total'] - $a['covered'], 2);
            $out[] = [
                'id' => $a['id'],
                'varsymbol' => $a['number'],
                'vendor_invoice_number' => $a['vendor_invoice_number'],
                'issue_date' => $a['issue_date'],
                'status' => $a['status'],
                'total_with_vat' => $a['total'],
                'covered' => $a['covered'],
                'remaining' => $remaining,
                'fits' => self::fits($a['total'], $a['covered'], $td['total']),
                'suggested' => $suggested !== null && $suggested['advance_id'] === $a['id'],
                'key' => $suggested !== null && $suggested['advance_id'] === $a['id'] ? $suggested['key'] : null,
            ];
        }
        usort($out, static fn (array $x, array $y): int => [$y['suggested'], $y['fits'], $y['issue_date']] <=> [$x['suggested'], $x['fits'], $x['issue_date']]);
        return $out;
    }

    /**
     * Naváže DDKP na zálohu. Ověří druh, dodavatele, měnu, storno a že DDKP zálohu nepřečerpá
     * (u záporného DDKP nesníží navázané pod nulu). Volající drží transakci, nebo ji založí tady.
     *
     * @throws PurchaseAdvanceLinkException
     */
    public function link(int $supplierId, int $taxDocumentId, int $advanceId): void
    {
        $this->inTransaction(function () use ($supplierId, $taxDocumentId, $advanceId): void {
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare(
                'SELECT id, document_kind, status, vendor_id, currency_id, total_with_vat, parent_purchase_invoice_id
                   FROM purchase_invoices WHERE supplier_id = ? AND id IN (?, ?) FOR UPDATE'
            );
            $stmt->execute([$supplierId, $taxDocumentId, $advanceId]);
            $rows = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
            $td = $rows[$taxDocumentId] ?? null;
            $advance = $rows[$advanceId] ?? null;
            if ($td === null || $td['document_kind'] !== 'tax_document') {
                throw new PurchaseAdvanceLinkException('not_tax_document', 'Na zálohu lze navázat jen daňový doklad k platbě (DDKP).', 422);
            }
            if ($td['status'] === 'cancelled') {
                throw new PurchaseAdvanceLinkException('cancelled', 'Stornovaný daňový doklad k platbě nelze navázat na zálohu.', 409);
            }
            if ($td['status'] === 'draft') {
                throw new PurchaseAdvanceLinkException('draft', 'Koncept daňového dokladu k platbě navažte na zálohu v úpravě dokladu.', 409);
            }
            if ($td['parent_purchase_invoice_id'] !== null) {
                throw new PurchaseAdvanceLinkException('tax_document_linked', 'Daňový doklad k platbě je už navázaný na zálohu. Nejdřív zrušte současnou vazbu.', 409);
            }
            if ($advance === null || $advance['document_kind'] !== 'advance') {
                throw new PurchaseAdvanceLinkException('invalid_advance', 'Vybraný doklad není přijatá záloha.', 422);
            }
            if ($advance['status'] === 'cancelled') {
                throw new PurchaseAdvanceLinkException('cancelled', 'Stornovanou zálohu nelze navázat.', 409);
            }
            if ((int) $advance['vendor_id'] !== (int) $td['vendor_id'] || (int) $advance['currency_id'] !== (int) $td['currency_id']) {
                throw new PurchaseAdvanceLinkException('advance_mismatch', 'Záloha je od jiného dodavatele nebo v jiné měně než daňový doklad k platbě.', 422);
            }
            // DDKP, který konečná faktura vyúčtovává jako samostatnou zálohu, by vazbou
            // změnil zúčtování té faktury (samostatný DDKP zúčtovává 321/314 sám).
            $used = $pdo->prepare('SELECT 1 FROM (' . PurchaseAdvanceLinks::finalIdsSql('?', '?') . ') f LIMIT 1');
            $used->execute([$supplierId, $taxDocumentId, $supplierId, $taxDocumentId]);
            if ($used->fetchColumn() !== false) {
                throw new PurchaseAdvanceLinkException('tax_document_settles_final',
                    'Daňový doklad k platbě vyúčtovává konečná faktura jako samostatnou zálohu. Nejdřív zrušte vyúčtování na konečné faktuře.', 409);
            }
            $covered = $this->covered($supplierId, [$advanceId])[$advanceId] ?? 0.0;
            if (!self::fits((float) $advance['total_with_vat'], $covered, (float) $td['total_with_vat'])) {
                throw new PurchaseAdvanceLinkException('tax_document_exceeds_advance', sprintf(
                    'Daňové doklady k platbě zálohy by dohromady (%s) překročily částku zálohy (%s).',
                    number_format($covered + (float) $td['total_with_vat'], 2, ',', ' '),
                    number_format((float) $advance['total_with_vat'], 2, ',', ' ')
                ), 422);
            }
            $set = $pdo->prepare(
                "UPDATE purchase_invoices SET parent_purchase_invoice_id = ?
                  WHERE id = ? AND supplier_id = ? AND document_kind = 'tax_document' AND parent_purchase_invoice_id IS NULL"
            );
            $set->execute([$advanceId, $taxDocumentId, $supplierId]);
            if ($set->rowCount() === 0) {
                throw new PurchaseAdvanceLinkException('tax_document_linked', 'Daňový doklad k platbě mezitím navázal někdo jiný. Obnovte stránku.', 409);
            }
        });
    }

    /**
     * Zruší vazbu DDKP na zálohu; vrátí id zálohy. Odmítne ji, dokud zálohu vyúčtovává
     * konečná faktura: její odpočet zálohy počítá s daní z DDKP. Stejně jako u vydaných
     * ({@see \MyInvoice\Service\Invoice\TaxDocumentAdvanceLink::unlink()}).
     *
     * @throws PurchaseAdvanceLinkException
     */
    public function unlink(int $supplierId, int $taxDocumentId): int
    {
        return $this->inTransaction(function () use ($supplierId, $taxDocumentId): int {
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare(
                'SELECT document_kind, parent_purchase_invoice_id FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE'
            );
            $stmt->execute([$supplierId, $taxDocumentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false || $row['document_kind'] !== 'tax_document' || $row['parent_purchase_invoice_id'] === null) {
                throw new PurchaseAdvanceLinkException('not_linked', 'Daňový doklad k platbě není navázaný na zálohu.', 409);
            }
            $advanceId = (int) $row['parent_purchase_invoice_id'];
            $drawn = $pdo->prepare('SELECT 1 FROM (' . PurchaseAdvanceLinks::finalIdsSql('?', '?') . ') f LIMIT 1');
            $drawn->execute([$supplierId, $advanceId, $supplierId, $advanceId]);
            if ($drawn->fetchColumn() !== false) {
                throw new PurchaseAdvanceLinkException('advance_drawn',
                    'Vazbu nelze zrušit, zálohu už vyúčtovává konečná faktura. Nejdřív zrušte její vyúčtování.', 409);
            }
            $pdo->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = NULL WHERE id = ? AND supplier_id = ? AND parent_purchase_invoice_id = ?')
                ->execute([$taxDocumentId, $supplierId, $advanceId]);
            return $advanceId;
        });
    }

    /**
     * Konečné faktury zálohy po vazbě: zaúčtované a ty, které zálohu odečítají bez odpočtu
     * DPH z DDKP (dvojí odpočet DPH, {@see PurchaseAdvanceDeduction::finalMissingDeduction()}).
     * Volá se po zápisu vazby (v transakci nanečisto i ostře).
     *
     * @return list<array{id:int,number:string,status:string,booked:bool,missing_deduction:bool}>
     */
    public function impacts(int $supplierId, int $advanceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT p.id, COALESCE(p.varsymbol, p.vendor_invoice_number) AS number, p.status, p.booked_at
               FROM (' . PurchaseAdvanceLinks::finalIdsSql('?', '?') . ') f
               JOIN purchase_invoices p ON p.id = f.id AND p.supplier_id = ?
              ORDER BY p.id'
        );
        $stmt->execute([$supplierId, $advanceId, $supplierId, $advanceId, $supplierId]);
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'id' => (int) $r['id'],
                'number' => (string) ($r['number'] ?? ''),
                'status' => (string) $r['status'],
                'booked' => $r['booked_at'] !== null,
                'missing_deduction' => $deduction->finalMissingDeduction($supplierId, (int) $r['id']),
            ];
        }
        return $out;
    }

    /** Vejde se DDKP do zálohy: navázané DDKP dohromady mezi nulou a částkou zálohy. */
    public static function fits(float $advanceTotal, float $covered, float $taxDocumentTotal): bool
    {
        $sum = round($covered + $taxDocumentTotal, 2);
        return $sum <= round($advanceTotal, 2) + self::EPS && $sum >= -self::EPS;
    }

    /**
     * @param list<int> $advanceIds
     * @return array<int,float> id zálohy => součet navázaných nestornovaných DDKP
     */
    private function covered(int $supplierId, array $advanceIds): array
    {
        $out = [];
        foreach (array_chunk($advanceIds, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT parent_purchase_invoice_id, SUM(total_with_vat)
                   FROM purchase_invoices
                  WHERE parent_purchase_invoice_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                    AND supplier_id = ? AND document_kind = 'tax_document' AND status <> 'cancelled'
                  GROUP BY parent_purchase_invoice_id"
            );
            $stmt->execute([...$chunk, $supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $sum]) {
                $out[(int) $id] = round((float) $sum, 2);
            }
        }
        return $out;
    }

    /**
     * Úhrady záloh z databáze: spárované bankovní pohyby, pokladní doklady, potvrzené zápočty
     * a částka uhrazená mimo MyÚčto (`settled_outside_amount`, bez data: klíč podle data úhrady
     * ji nepoužije, číslo zálohy v textu DDKP ano). Vratka od dodavatele úhradou není.
     *
     * @param list<int> $advanceIds
     * @return array<int,list<array{date:string,amount:float}>>
     */
    private function payments(int $supplierId, array $advanceIds): array
    {
        $out = [];
        foreach (array_chunk($advanceIds, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT pm.purchase_invoice_id AS id, DATE(bt.posted_at) AS paid_on, pm.amount
                   FROM payment_matches pm JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                  WHERE pm.supplier_id = ? AND pm.purchase_invoice_id IN ({$in}) AND bt.amount <= 0
                 UNION ALL
                 SELECT cd.purchase_invoice_id, cd.issue_date, cd.total_amount
                   FROM cash_documents cd
                  WHERE cd.supplier_id = ? AND cd.purchase_invoice_id IN ({$in}) AND cd.status = 'posted' AND cd.doc_type = 'out'
                 UNION ALL
                 SELECT s.doc_id, s.settled_on, s.amount
                   FROM invoice_settlements s
                  WHERE s.supplier_id = ? AND s.doc_type = 'purchase_invoice' AND s.doc_id IN ({$in}) AND s.status = 'confirmed'
                 UNION ALL
                 SELECT a.id, NULL, a.settled_outside_amount
                   FROM purchase_invoices a
                  WHERE a.supplier_id = ? AND a.id IN ({$in}) AND a.settled_outside_amount > 0
                 ORDER BY id, paid_on"
            );
            $stmt->execute([$supplierId, ...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['id']][] = ['date' => (string) ($r['paid_on'] ?? ''), 'amount' => abs(round((float) $r['amount'], 2))];
            }
        }
        return $out;
    }

    /**
     * @template T
     * @param \Closure():T $fn
     * @return T
     */
    private function inTransaction(\Closure $fn): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
