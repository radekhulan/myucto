<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Match;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Přepočet uložených návrhů párování proti AKTUÁLNÍMU stavu dokladů při čtení.
 *
 * Návrh (`bank_match_suggestions.candidates_json`) vzniká při importu výpisu. Kandidáta
 * pak může uhradit jiný pohyb nebo ruční úhrada a uložený návrh by dál tvrdil, že
 * „částka odpovídá zbývající částce faktury", i když už nezbývá nic. Uživatel pak mezi
 * třemi stejně vypadajícími fakturami nepoznal tu jedinou neuhrazenou.
 *
 * Proto se při každém čtení (dávkově, dvěma dotazy pro všechny návrhy) uhrazené,
 * stornované nebo jinak nedostupné kandidáty vyřadí, signál `amount_remaining` zůstane
 * jen při shodě s aktuálním zůstatkem a skóre se přepočítá. Zbude-li po vyřazení jediný
 * kandidát z více, je označený jako doporučený. Návrh, kterému vyřazení nenechalo žádného
 * kandidáta, se nevrací.
 *
 * Kandidáti nesou `index` = pořadí v uloženém návrhu; potvrzení (accept) pracuje
 * s ním, takže vyřazení jiných kandidátů nezmění, který doklad se spáruje.
 * Uložený řádek se při čtení nemění — accept a strážci úhrady kontrolují stav znovu.
 */
final class MatchSuggestionRevalidator
{
    public function __construct(
        private readonly Connection $db,
        private readonly MatchScorer $scorer,
    ) {}

    /**
     * @param list<array<string,mixed>> $suggestions  ve tvaru listForStatements(), navíc
     *        `_tx_amount` a `_tx_currency` (odstraní se)
     * @return list<array<string,mixed>>
     */
    public function revalidate(int $supplierId, array $suggestions): array
    {
        $invoiceIds = [];
        $purchaseIds = [];
        foreach ($suggestions as $suggestion) {
            foreach ((array) $suggestion['candidates'] as $candidate) {
                foreach (self::invoiceIds((array) $candidate) as $id) $invoiceIds[$id] = true;
                $purchaseId = (int) ($candidate['purchase_invoice_id'] ?? 0);
                if ($purchaseId > 0) $purchaseIds[$purchaseId] = true;
            }
        }
        $invoices = $this->issuedRemaining($supplierId, array_keys($invoiceIds));
        $purchases = $this->purchaseRemaining($supplierId, array_keys($purchaseIds));

        $result = [];
        foreach ($suggestions as $suggestion) {
            $txAmount = abs((float) ($suggestion['_tx_amount'] ?? 0.0));
            $txCurrency = strtoupper((string) ($suggestion['_tx_currency'] ?? ''));
            unset($suggestion['_tx_amount'], $suggestion['_tx_currency']);
            $original = (array) $suggestion['candidates'];
            $kept = [];
            foreach ($original as $index => $candidate) {
                if (!is_array($candidate)) continue;
                $candidate = $this->current($candidate, $invoices, $purchases, $txAmount, $txCurrency);
                if ($candidate === null) continue;
                $candidate['index'] = (int) $index;
                $kept[] = $candidate;
            }
            if ($original === []) {
                $result[] = $suggestion;
                continue;
            }
            if ($kept === []) continue;
            usort($kept, static fn (array $a, array $b): int =>
                [(float) $b['score'], $a['index']] <=> [(float) $a['score'], $b['index']]);
            if (count($kept) === 1 && count($original) > 1) {
                $kept[0]['recommended'] = true;
            }
            $suggestion['candidates'] = $kept;
            $suggestion['top_score'] = (float) $kept[0]['score'];
            $suggestion['margin'] = count($kept) > 1 ? round((float) $kept[0]['score'] - (float) $kept[1]['score'], 3) : null;
            $result[] = $suggestion;
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $candidate
     * @param array<int,float> $invoices  ID → aktuální zůstatek otevřeného dokladu
     * @param array<int,float> $purchases
     * @return array<string,mixed>|null  null = kandidát už není k nabídnutí
     */
    private function current(array $candidate, array $invoices, array $purchases, float $txAmount, string $txCurrency): ?array
    {
        $type = (string) ($candidate['type'] ?? '');
        if ($type === 'split') {
            $ids = self::invoiceIds($candidate);
            if ($ids === []) return null;
            foreach ($ids as $id) {
                if (!isset($invoices[$id])) return null;
            }
            $candidate['display']['paid'] = false;
            return $candidate;
        }
        $remaining = $type === 'purchase_invoice'
            ? ($purchases[(int) ($candidate['purchase_invoice_id'] ?? 0)] ?? null)
            : ($invoices[(int) ($candidate['invoice_id'] ?? 0)] ?? null);
        if ($remaining === null) return null;

        $candidate['display']['amount'] = $remaining;
        $candidate['display']['paid'] = false;
        $signals = (array) ($candidate['signals'] ?? []);
        // Cizoměnový kandidát se porovnával přepočtem kurzem; ten se tu neopakuje a signál zůstává.
        $sameCurrency = $txCurrency === '' || strtoupper((string) ($candidate['display']['currency'] ?? '')) === $txCurrency;
        // Platba části k úhradě nyní u faktury s pozastávkou: shoda platí, dokud pozastávka
        // na dokladu zbývá (zůstatek je pořád vyšší než zaplacená část).
        $amountNow = $candidate['display']['amount_now'] ?? null;
        $retentionNow = in_array('retention_now', (array) ($candidate['flags'] ?? []), true) && is_numeric($amountNow)
            && abs($txAmount - (float) $amountNow) <= FxPaymentSettlement::AMOUNT_TOLERANCE
            && $remaining > (float) $amountNow + FxPaymentSettlement::AMOUNT_TOLERANCE;
        if ($sameCurrency && isset($signals['amount_remaining']) && !$retentionNow
            && abs($txAmount - $remaining) > FxPaymentSettlement::AMOUNT_TOLERANCE) {
            unset($signals['amount_remaining']);
            $candidate['signals'] = $signals;
            $candidate['score'] = $this->scorer->score($signals);
            $candidate['deterministic_core'] = $this->scorer->hasDeterministicCore($signals, (array) ($candidate['flags'] ?? []));
        }
        return $candidate;
    }

    /** @param array<string,mixed> $candidate @return list<int> */
    private static function invoiceIds(array $candidate): array
    {
        $ids = (string) ($candidate['type'] ?? '') === 'split'
            ? (array) ($candidate['invoice_ids'] ?? [])
            : [(int) ($candidate['invoice_id'] ?? 0)];
        return array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
    }

    /**
     * Otevřené vydané doklady se zbývající částkou — stejná množina jako pool kandidátů
     * {@see MatchCandidateProvider} (stav vystavená/odeslaná/upomínaná, zůstatek > 0).
     *
     * @param list<int> $ids
     * @return array<int,float>
     */
    private function issuedRemaining(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT i.id, ROUND(i.amount_to_pay - i.paid_total, 2) AS remaining
                   FROM invoices i
                  WHERE i.supplier_id = ? AND i.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                    AND i.status IN ('issued','sent','reminded')"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                if ((float) $row['remaining'] > 0.0) $out[(int) $row['id']] = (float) $row['remaining'];
            }
        }
        return $out;
    }

    /**
     * Otevřené přijaté doklady se zbývající částkou; jako pool kandidátů i záloha
     * uhrazená jen evidenčně (stav paid bez jakékoli úhrady).
     *
     * @param list<int> $ids
     * @return array<int,float>
     */
    private function purchaseRemaining(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT x.id, x.status, x.document_kind, x.amount_to_pay, x.settled FROM (
                    SELECT p.id, p.status, p.document_kind, p.amount_to_pay, (" . PurchaseSettledExpr::settled('p') . ") AS settled
                      FROM purchase_invoices p
                     WHERE p.supplier_id = ? AND p.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                       AND p.status IN ('received','booked','paid')
                 ) x"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $settled = (float) $row['settled'];
                if ((string) $row['status'] === 'paid'
                    && !((string) $row['document_kind'] === 'advance' && abs($settled) < 0.005)) {
                    continue;
                }
                $remaining = round((float) $row['amount_to_pay'] - $settled, 2);
                if ($remaining > 0.0) $out[(int) $row['id']] = $remaining;
            }
        }
        return $out;
    }
}
