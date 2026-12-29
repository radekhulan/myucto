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
 * Zálohovou fakturu s daňovým dokladem k platbě (DDKP) a zálohu z počátečních stavů čerpají
 * konečné faktury odpočtovými řádky: čerpání = jejich částka s DPH
 * ({@see PurchaseAdvanceDeduction::drawnByOthers()}, tam se počítají i koncepty, protože jejich
 * řádky už zálohu odečítají) a zbytek = DDKP (záloha) minus čerpání. Samostatný DDKP vyúčtuje
 * jediná faktura ({@see PurchaseAdvanceLinks::assertShareable()}).
 *
 * Do čerpání patří i řádky `purchase_advance_deductions` z převodu a ze saldokonta
 * ({@see ledgerDrawnByOthers()}): převzatou zálohu, kterou převzaté konečné faktury čerpaly
 * jen zčásti, nabídne MyÚčto další faktuře se zbytkem po nich.
 *
 * Korunová hodnota čerpání se bere z úhrad zálohy postupně ({@see czkPart()}), takže
 * všechna čerpání dají dohromady přesně koruny, které za zálohu odešly.
 */
final class PurchaseAdvanceDraw
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Čerpání zálohy ostatními konečnými fakturami (bez `$finalId`), v měně zálohy, ve stejné
     * míře jako zbytek v {@see balance()}: u zálohy odečítané odpočtovými řádky (DDKP, počáteční
     * stavy) s DPH, u ostatních uhrazenou částkou. Patří sem i čerpání z převodu a ze
     * saldokonta ({@see ledgerDrawnByOthers()}), jinak by převzatá záloha čerpaná převzatými
     * fakturami ukazovala celou částku jako zbytek a šla by odečíst podruhé.
     */
    public function drawnByOthers(int $supplierId, int $advanceId, int $finalId): float
    {
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $header = $this->db->pdo()->prepare(
            "SELECT f.id, LEAST(f.advance_paid_amount, f.total_with_vat) AS accounted
               FROM purchase_invoices f
              WHERE f.supplier_id = ? AND f.advance_purchase_invoice_id = ? AND f.id <> ?
                AND f.status NOT IN ('draft', 'cancelled')
                AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f')
        );
        $header->execute([$supplierId, $advanceId, $finalId]);
        $single = $header->fetch(\PDO::FETCH_ASSOC);
        $headerDrawn = max(0.0, (float) ($single['accounted'] ?? 0));
        if ($deduction->requiresDeductionLine($supplierId, $advanceId)) {
            // Záloha s DDKP nebo z počátečních stavů: odpočtové řádky ostatních faktur (s DPH)
            // včetně čerpání převodu a saldokonta přepočteného na částku s DPH. Řádek čerpání
            // document nese jen základ řádků v Kč, proto se nesčítá. Přičte se uhrazená záloha
            // v hlavičce faktur bez odpočtového řádku (neplátce ji smí odečíst v hlavičce),
            // ať se nic nečerpá dvakrát.
            return round($deduction->drawnGrossByOthers($supplierId, $advanceId, $finalId) + $headerDrawn, 2);
        }
        if ($single !== false) {
            $headerDrawn = max($headerDrawn, (new TakenOverPurchaseAdvance($this->db))->deductedAmount(
                $supplierId, $advanceId, (int) $single['id'],
            ));
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(COALESCE(pad.amount_foreign,
                         CASE WHEN UPPER(cur.code) = 'CZK' OR a.exchange_rate IS NULL OR a.exchange_rate <= 0 THEN pad.amount
                              ELSE ROUND(pad.amount / a.exchange_rate, 2) END)), 0)
               FROM purchase_advance_deductions pad
               JOIN purchase_invoices a ON a.id = pad.advance_invoice_id AND a.supplier_id = pad.supplier_id
               JOIN currencies cur ON cur.id = a.currency_id
               JOIN purchase_invoices pf ON pf.id = pad.final_invoice_id AND pf.supplier_id = pad.supplier_id
              WHERE pad.supplier_id = ? AND pad.advance_invoice_id = ? AND pad.final_invoice_id <> ?
                AND pad.source = '" . PurchaseAdvanceLinks::SOURCE . "'
                AND pf.status NOT IN ('draft', 'cancelled')"
        );
        $stmt->execute([$supplierId, $advanceId, $finalId]);
        $ledger = $this->ledgerDrawnByOthers($supplierId, $advanceId, $finalId);
        return round(max(0.0, $headerDrawn + (float) $stmt->fetchColumn() + $ledger['foreign']), 2);
    }

    /**
     * Čerpání zálohy konečnými fakturami (bez `$finalId`), které nevzniklo vazbou v MyÚčtu:
     * řádky `purchase_advance_deductions` ze zdroje `import` (převod z účetního programu)
     * a `saldo` (Vyrovnat v saldokontu). Řádek nese korunovou částku, o kterou faktura
     * snížila zálohu na 314 (u zálohy s uplatněnou daní základ), `foreign` je táž částka
     * v měně zálohy. Nepočítá se storno faktury, ani faktura, která tutéž zálohu čerpá
     * vazbou hlavičkou nebo odpočtovým řádkem (to se počítá jinde, nesmí se sečíst dvakrát).
     *
     * @return array{foreign:float, czk:float}
     */
    public function ledgerDrawnByOthers(int $supplierId, int $advanceId, int $finalId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(COALESCE(pad.amount_foreign,
                         CASE WHEN UPPER(cur.code) = 'CZK' OR a.exchange_rate IS NULL OR a.exchange_rate <= 0 THEN pad.amount
                              ELSE ROUND(pad.amount / a.exchange_rate, 2) END)), 0) AS foreign_amount,
                    COALESCE(SUM(pad.amount), 0) AS czk
               FROM purchase_advance_deductions pad
               JOIN purchase_invoices a ON a.id = pad.advance_invoice_id AND a.supplier_id = pad.supplier_id
               JOIN currencies cur ON cur.id = a.currency_id
               JOIN purchase_invoices pf ON pf.id = pad.final_invoice_id AND pf.supplier_id = pad.supplier_id
              WHERE pad.supplier_id = ? AND pad.advance_invoice_id = ? AND pad.final_invoice_id <> ?
                AND pad.source <> '" . PurchaseAdvanceLinks::SOURCE . "'
                AND pf.status <> 'cancelled'
                AND (pf.advance_purchase_invoice_id IS NULL OR pf.advance_purchase_invoice_id <> pad.advance_invoice_id)
                AND NOT " . PurchaseAdvanceDeduction::finalDeductsAdvanceSql('pf', 'pad.advance_invoice_id')
        );
        $stmt->execute([$supplierId, $advanceId, $finalId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return ['foreign' => round(max(0.0, (float) ($row['foreign_amount'] ?? 0)), 2), 'czk' => round(max(0.0, (float) ($row['czk'] ?? 0)), 2)];
    }

    /**
     * Záloha `$alias` (alias v dotazu) se smí nabídnout další konečné faktuře: ještě není
     * vyúčtovaná, nebo jde o zálohovou fakturu (s DDKP i bez, z počátečních stavů i převzatou
     * s čerpáním z převodu či saldokonta), ze které čerpají jednotlivé faktury po částech.
     * Jestli z ní něco zbývá, rozhodne {@see balance()}. Samostatný DDKP (nákup kartou)
     * vyúčtuje jediná faktura.
     */
    public static function drawableSql(string $alias): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias zálohy.');
        }
        return '(NOT ' . \MyInvoice\Support\Sql\AdvanceSettledSql::purchase($alias) . " OR {$alias}.document_kind = 'advance')";
    }

    /**
     * Stav čerpání zálohy v její měně: uhrazeno, čerpáno konečnými fakturami (bez `$finalId`)
     * a zbytek. Záloha s DDKP má zbytek z DDKP (s DPH), záloha z počátečních stavů z celé
     * zálohy (s DPH), obojí po odpočtech ostatních faktur a čerpání převodu a saldokonta.
     * `shareable` = zálohu smí čerpat další faktura (zálohová faktura, ne samostatný DDKP
     * už vyúčtovaný jinou fakturou ani záloha, u které to brání {@see blocksNextDraw()}). `source_draw_unverified` = zálohu odečetl zdroj převodu, ale
     * převzatý zápis nedokládá kolik ({@see TakenOverPurchaseAdvance::deduction()}); čerpání
     * v `drawn` pak chybí a zbytek je nutné zkontrolovat.
     *
     * @param array<string,mixed> $advance řádek zálohy (id, status, total_with_vat, paid_amount_invoice_ccy, document_kind)
     * @return array{paid:float, drawn:float, remaining:float, shareable:bool, source_draw_unverified:bool}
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
        $deductible = (new PurchaseAdvanceDeduction($this->db))->deductionTotal($supplierId, $advanceId);
        return [
            'paid'      => $paid,
            'drawn'     => $drawn,
            'remaining' => round(max(0.0, ($deductible > 0.0 ? $deductible : $paid) - $drawn), 2),
            'shareable' => $stmt->fetchColumn() !== false && !$this->blocksNextDraw($supplierId, $advanceId, $finalId),
            'source_draw_unverified' => $this->sourceDrawUnverified($supplierId, $advanceId, $finalId),
        ];
    }

    /**
     * Odečetla zálohu převzatá faktura (jiná než `$finalId`), jejíž zápis nedokládá kolik? Částku,
     * kterou u ní zadal uživatel, bereme jako ověřenou.
     */
    public function sourceDrawUnverified(int $supplierId, int $advanceId, int $finalId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT f.id FROM purchase_invoices f WHERE f.supplier_id = ? AND f.advance_purchase_invoice_id = ? AND f.id <> ?'
        );
        $stmt->execute([$supplierId, $advanceId, $finalId]);
        $final = $stmt->fetchColumn();
        return $final !== false && $this->ownDrawUnverified($supplierId, (int) $final);
    }

    /** Odečítá převzatá faktura `$finalId` svou zálohu z hlavičky, aniž její zápis dokládá kolik? */
    public function ownDrawUnverified(int $supplierId, int $finalId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT f.advance_purchase_invoice_id FROM purchase_invoices f
              WHERE f.supplier_id = ? AND f.id = ? AND f.advance_purchase_invoice_id IS NOT NULL
                AND NOT (f.advance_paid_amount > 0 AND f.advance_paid_amount_source <=> 'manual')"
        );
        $stmt->execute([$supplierId, $finalId]);
        $advanceId = $stmt->fetchColumn();
        if ($advanceId === false) {
            return false;
        }
        $deduction = (new TakenOverPurchaseAdvance($this->db))->deduction($supplierId, (int) $advanceId, $finalId);
        return $deduction !== null && $deduction['amount'] === null;
    }

    /**
     * Má uživatel u převzaté faktury ověřit částku k úhradě ({@see needsReview()})? Částka, kterou
     * u ní zadal nebo potvrdil, je jeho rozhodnutí, i když je nulová. Fakturu uhrazenou už ve zdroji
     * záloha nemění ({@see LinkedAdvanceAmount::settledInSourceSql()}).
     */
    public function ownDeductionNeedsReview(int $supplierId, int $finalId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT f.advance_purchase_invoice_id AS advance_id, f.advance_paid_amount AS amount, f.settled_outside_amount AS outside, f.total_with_vat AS total FROM purchase_invoices f
              WHERE f.supplier_id = ? AND f.id = ? AND f.advance_purchase_invoice_id IS NOT NULL
                AND NOT (f.advance_paid_amount_source <=> 'manual') AND NOT " . LinkedAdvanceAmount::settledInSourceSql('f')
        );
        $stmt->execute([$supplierId, $finalId]);
        $final = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($final === false) {
            return false;
        }
        $deduction = (new TakenOverPurchaseAdvance($this->db))->deduction($supplierId, (int) $final['advance_id'], $finalId);
        return $deduction !== null && self::needsReview($deduction, (float) $final['amount'], (float) $final['outside'], (float) $final['total']);
    }

    /**
     * Neodpovídá částka k úhradě převzaté faktury závazku v jejím zápisu? Hlavička odečítá víc zálohy,
     * než zápis dovoluje, nebo to zápis nedokládá. Odečítá-li míň, čeká doložený odpočet jen na úhradu
     * zálohy; nedoložený se sám nedoplní, proto ho musí zadat uživatel, ledaže ho už zahrnuje úhrada
     * převzatá mimo evidenci (`$outside`): dohromady by přesáhly celou fakturu.
     *
     * @param array{net:?bool, amount:?float, header:?float} $deduction {@see TakenOverPurchaseAdvance::deduction()}
     */
    public static function needsReview(array $deduction, float $header, float $outside, float $total): bool
    {
        $allowed = $deduction['header'];
        return $allowed === null || $header - $allowed >= 0.005
            || ($deduction['amount'] === null && $allowed - $header >= 0.005 && !($outside > 0.0 && $outside + $allowed - $total >= 0.005));
    }

    /**
     * Další faktuře by se z hlavičky odečetl zbytek, který po nedoloženém odpočtu nikdo nezná.
     * Zálohu odečítanou řádky (DDKP, počáteční stavy) propojit jde: částku řádku určuje uživatel
     * a bez vazby by se její DPH uplatnila podruhé.
     */
    public function blocksNextDraw(int $supplierId, int $advanceId, int $finalId): bool
    {
        return $this->sourceDrawUnverified($supplierId, $advanceId, $finalId)
            && !(new PurchaseAdvanceDeduction($this->db))->requiresDeductionLine($supplierId, $advanceId);
    }

    /**
     * Čerpá zálohu i jiná faktura než `$finalId`: vazbou (hlavičkou nebo řádkem document),
     * převodem nebo v saldokontu ({@see ledgerDrawnByOthers()})? Taková záloha se další
     * faktuře připojí řádkem čerpání, ne hlavičkou: vazba hlavičkou by v saldokontu 314
     * přiřadila záloze celou stranu čerpání faktury a s čerpáním po dvojicích se nesnese
     * ({@see \MyInvoice\Repository\AdvanceDeductionRepository::assertLinkAllowed()}).
     */
    public function isShared(int $supplierId, int $advanceId, int $finalId): bool
    {
        return array_diff((new PurchaseAdvanceLinks($this->db))->finalIds($supplierId, $advanceId), [$finalId]) !== []
            || $this->ledgerDrawnByOthers($supplierId, $advanceId, $finalId)['foreign'] > 0.005;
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
