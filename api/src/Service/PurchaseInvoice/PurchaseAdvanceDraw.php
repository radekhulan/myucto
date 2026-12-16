<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AdvancePaidAccount;
use MyInvoice\Service\Accounting\AdvanceSettlementEvidenceReader;
use MyInvoice\Service\Accounting\PostingException;

/**
 * Jediný zdroj pravdy o tom, kolik z poskytnuté zálohy už čerpají konečné faktury.
 *
 * Jednu zálohu může čerpat víc konečných faktur (předplacený kredit čerpaný měsíčními
 * fakturami). První faktura ji nese vazbou v hlavičce, další řádkem čerpání se zdrojem
 * `document` ({@see PurchaseAdvanceLinks}). Každá čerpá nejvýš zbytek zálohy po ostatních
 * fakturách, v měně zálohy:
 *   - vazba hlavičkou: uhrazená záloha, kterou faktura odečítá (`advance_paid_amount`),
 *     nejvýš do částky faktury, stejně jako ji zúčtuje
 *     {@see \MyInvoice\Service\Accounting\PostingService::appendAdvanceSettlementPurchase()},
 *   - řádek čerpání: `amount_foreign` (řádek bez ní u korunové zálohy `amount`, u cizoměnové
 *     přepočet kurzem zálohy).
 * Faktury storno a koncepty se nepočítají.
 *
 * Zálohovou fakturu s daňovým dokladem k platbě (DDKP) čerpají konečné faktury odpočtovými
 * řádky: čerpání = jejich částka s DPH ({@see PurchaseAdvanceDeduction::drawnByOthers()},
 * tam se počítají i koncepty, protože jejich řádky už zálohu odečítají) a zbytek = DDKP
 * minus čerpání. Zálohu z počátečních stavů a samostatný DDKP vyúčtuje jediná faktura
 * ({@see PurchaseAdvanceLinks::assertShareable()}).
 *
 * Korunová hodnota čerpání se bere z úhrad zálohy postupně ({@see czkPart()}), takže
 * všechna čerpání dají dohromady přesně koruny, které za zálohu odešly.
 */
final class PurchaseAdvanceDraw
{
    public function __construct(private readonly Connection $db) {}

    /** Čerpání zálohy ostatními konečnými fakturami (bez `$finalId`), v měně zálohy. */
    public function drawnByOthers(int $supplierId, int $advanceId, int $finalId): float
    {
        $deduction = new PurchaseAdvanceDeduction($this->db);
        if ($deduction->taxDocuments($supplierId, $advanceId) !== []) {
            // Záloha s DDKP: odpočtové řádky ostatních faktur (s DPH). Řádek čerpání nese jen
            // jejich základ v Kč, proto se nesčítá. Přičte se uhrazená záloha v hlavičce faktur
            // bez odpočtového řádku (neplátce ji smí odečíst v hlavičce), ať se nic nečerpá dvakrát.
            $header = $this->db->pdo()->prepare(
                "SELECT COALESCE(SUM(LEAST(f.advance_paid_amount, f.total_with_vat)), 0)
                   FROM purchase_invoices f
                  WHERE f.supplier_id = ? AND f.advance_purchase_invoice_id = ? AND f.id <> ?
                    AND f.status NOT IN ('draft', 'cancelled')
                    AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f')
            );
            $header->execute([$supplierId, $advanceId, $finalId]);
            return round($deduction->drawnGrossByOthers($supplierId, $advanceId, $finalId) + max(0.0, (float) $header->fetchColumn()), 2);
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT
                (SELECT COALESCE(SUM(LEAST(f.advance_paid_amount, f.total_with_vat)), 0)
                   FROM purchase_invoices f
                  WHERE f.supplier_id = ? AND f.advance_purchase_invoice_id = ? AND f.id <> ?
                    AND f.status NOT IN ('draft', 'cancelled')
                    AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f') . ")
              + (SELECT COALESCE(SUM(COALESCE(pad.amount_foreign,
                         CASE WHEN UPPER(cur.code) = 'CZK' OR a.exchange_rate IS NULL OR a.exchange_rate <= 0 THEN pad.amount
                              ELSE ROUND(pad.amount / a.exchange_rate, 2) END)), 0)
                   FROM purchase_advance_deductions pad
                   JOIN purchase_invoices a ON a.id = pad.advance_invoice_id AND a.supplier_id = pad.supplier_id
                   JOIN currencies cur ON cur.id = a.currency_id
                   JOIN purchase_invoices pf ON pf.id = pad.final_invoice_id AND pf.supplier_id = pad.supplier_id
                  WHERE pad.supplier_id = ? AND pad.advance_invoice_id = ? AND pad.final_invoice_id <> ?
                    AND pf.status NOT IN ('draft', 'cancelled'))"
        );
        $stmt->execute([$supplierId, $advanceId, $finalId, $supplierId, $advanceId, $finalId]);
        return round(max(0.0, (float) $stmt->fetchColumn()), 2);
    }

    /**
     * Záloha `$alias` (alias v dotazu) se smí nabídnout další konečné faktuře: ještě není
     * vyúčtovaná, nebo jde o zálohovou fakturu (i s DDKP), kterou čerpá jen vazba konečných
     * faktur (hlavička, řádky document), a není z počátečních stavů. Jestli z ní něco
     * zbývá, rozhodne {@see balance()}.
     */
    public static function drawableSql(string $alias): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias zálohy.');
        }
        return '(NOT ' . \MyInvoice\Support\Sql\AdvanceSettledSql::purchase($alias) . "
                 OR ({$alias}.document_kind = 'advance'
                     AND NOT " . PurchaseAdvanceDeduction::advanceFromOpeningSql($alias) . "
                     AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions drw_pad
                                      WHERE drw_pad.supplier_id = {$alias}.supplier_id
                                        AND drw_pad.advance_invoice_id = {$alias}.id
                                        AND drw_pad.source <> '" . PurchaseAdvanceLinks::SOURCE . "')))";
    }

    /**
     * Stav čerpání zálohy v její měně: uhrazeno, čerpáno konečnými fakturami (bez `$finalId`)
     * a zbytek. Záloha s DDKP má zbytek z DDKP (s DPH) po odpočtech ostatních faktur.
     * `shareable` = zálohu smí čerpat další faktura (ne z počátečních stavů, ne samostatný
     * DDKP a bez čerpání ze saldokonta či převodu).
     *
     * @param array<string,mixed> $advance řádek zálohy (id, status, total_with_vat, paid_amount_invoice_ccy, document_kind)
     * @return array{paid:float, drawn:float, remaining:float, shareable:bool}
     */
    public function balance(int $supplierId, array $advance, int $finalId = 0): array
    {
        $advanceId = (int) $advance['id'];
        $paid = round((new LinkedAdvanceAmount($this->db))->paidBase($supplierId, $advance), 2);
        $drawn = $this->drawnByOthers($supplierId, $advanceId, $finalId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoices a WHERE a.id = ? AND a.supplier_id = ? AND ' . self::drawableSql('a')
        );
        $stmt->execute([$advanceId, $supplierId]);
        $ddkp = (new PurchaseAdvanceDeduction($this->db))->taxDocumentGross($supplierId, $advanceId);
        return [
            'paid'      => $paid,
            'drawn'     => $drawn,
            'remaining' => round(max(0.0, ($ddkp > 0.0 ? $ddkp : $paid) - $drawn), 2),
            'shareable' => $stmt->fetchColumn() !== false,
        ];
    }

    /** Vyúčtovává zálohu (hlavičkou nebo řádkem document) i jiná faktura než `$finalId`? */
    public function isShared(int $supplierId, int $advanceId, int $finalId): bool
    {
        return array_diff((new PurchaseAdvanceLinks($this->db))->finalIds($supplierId, $advanceId), [$finalId]) !== [];
    }

    /**
     * Korunová hodnota čerpání `$draw` zálohy, o kterou konečná faktura sníží účet zálohy:
     * korunová záloha čerpanou částkou, cizoměnová podílem korun dohledaných bankovních
     * úhrad ({@see AdvanceSettlementEvidenceReader::tracedBankAdvance()}), bez nich kurzem zálohy.
     * Stejně ji zaúčtuje {@see \MyInvoice\Service\Accounting\PostingService}.
     *
     * @param array<string,mixed> $advance řádek zálohy (id, currency_code, exchange_rate)
     */
    public function czkValue(int $supplierId, array $advance, float $before, float $draw): float
    {
        $currency = strtoupper((string) ($advance['currency_code'] ?? 'CZK'));
        if ($currency === 'CZK' || $draw <= 0.0) {
            return round(max(0.0, $draw), 2);
        }
        $advanceId = (int) $advance['id'];
        $account = (new AdvancePaidAccount($this->db))->postedPaymentAccount($supplierId, $advanceId) ?? AdvancePaidAccount::DEFAULT_ACCOUNT;
        try {
            $traced = (new AdvanceSettlementEvidenceReader($this->db))->tracedBankAdvance($supplierId, 'purchase', $advanceId, $currency, $account);
        } catch (PostingException) {
            $traced = ['foreign' => 0.0, 'czk' => 0.0];
        }
        if ($traced['foreign'] > 0.0) {
            return self::czkPart($traced['foreign'], $traced['czk'], $before, $draw);
        }
        return round($draw * max(0.0, (float) ($advance['exchange_rate'] ?? 0)), 2);
    }

    /**
     * Korunová hodnota čerpání `$draw` (v měně zálohy) z úhrad zálohy `$receiptForeign`
     * zaplacených za `$receiptCzk`, když ostatní faktury už čerpají `$before`. Počítá se
     * rozdílem zaokrouhlených kumulativních částek, takže všechna čerpání dají dohromady
     * přesně korunovou hodnotu úhrad.
     */
    public static function czkPart(float $receiptForeign, float $receiptCzk, float $before, float $draw): float
    {
        if ($receiptForeign <= 0.0) {
            return 0.0;
        }
        $before = max(0.0, min($before, $receiptForeign));
        $after = max($before, min($before + $draw, $receiptForeign));
        return round(round($after / $receiptForeign * $receiptCzk, 2) - round($before / $receiptForeign * $receiptCzk, 2), 2);
    }
}
