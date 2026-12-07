<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Repository\FxSettlementDecisionRepository;
use MyInvoice\Service\Accounting\JournalLineAmount;

/**
 * Cizoměnové doklady, jejichž zůstatek evidence úhrad nedoloží a které proto zastaví krok
 * Kurzové rozdíly. Třídí nálezy evidence ({@see \MyInvoice\Repository\FxSettlementEvidenceRepository})
 * do skupin s jednou nápravou, nese čísla, ze kterých nález plyne, a nabízené cesty:
 *
 *  - currency_mismatch  měna hlavičky dokladu se liší od měny účetního zápisu (převod z jiného
 *                       systému, doklad v EUR převzatý v Kč) → zůstatek z deníku (ledger), nebo
 *                       vyřazení z přecenění (exclude)
 *  - overpaid           úhrady převyšují částku dokladu → opravit párování; skutečný přeplatek
 *                       lze doložit z deníku, uhrazený doklad vyřadit z přecenění
 *  - amount_conflict    úhrady nesedí s částkou dokladu jinak (záporný poměr, chybí nominál)
 *  - payment_conflict   bankovní párování a evidence úhrady se liší, úhrada v jiné měně
 *  - payment_reversed   úhrada zůstala přiřazená, ale její zápis je stornovaný
 *  - advance            zálohy bez doložené vazby
 *  - manual             ruční vypořádání bez jednoznačného přiřazení
 *  - decision_unproven  rozhodnutí účetní existuje, ale deník ho k datu nedoloží
 *  - missing            doklad nebo jeho zápis chybí
 */
final class FxUnprovenDocuments
{
    public const CATEGORIES = ['currency_mismatch', 'overpaid', 'amount_conflict', 'payment_conflict', 'payment_reversed', 'advance', 'manual', 'decision_unproven', 'missing', 'other'];

    public static function findingText(string $finding): string
    {
        return match ($finding) {
            'document_missing', 'document_ledger_missing' => 'Doklad nebo jeho účetní zápis není dostupný.',
            'payment_posting_reversed' => 'Platba je stále přiřazena k dokladu, ale její účetní zápis byl stornován.',
            'document_currency_conflict', 'payment_currency_conflict', 'legacy_payment_currency_unproven',
            'advance_document_currency_conflict', 'advance_receipt_currency_unproven' => 'Měny dokladu, úhrad a účetních zápisů nesouhlasí.',
            'payment_representation_conflict', 'advance_receipt_representation_conflict' => 'Bankovní párování a evidence úhrady uvádějí rozdílné částky.',
            'advance_receipt_pool_conflict' => 'Jedna platba je přiřazena ve vyšší částce, než skutečně obsahuje.',
            'advance_lineage_missing', 'advance_parent_unproven', 'advance_receipt_bank_missing' => 'Záloha nemá doloženou vazbu na platbu a vyúčtování.',
            'advance_final_membership_unproven', 'advance_receipt_entry_ambiguous', 'advance_receipt_account_unproven',
            'advance_receipt_allocation_rounding_unproven', 'advance_receipt_bank_allocation_unproven',
            'advance_original_allocation_unproven' => 'Rozdělení platby nebo zálohy mezi doklady není jednoznačně doloženo.',
            'advance_refund_exceeds_receipts', 'advance_settlement_exceeds_receipts', 'advance_settlement_pair_unproven' => 'Zúčtování zálohy neodpovídá aktuálně zaúčtovaným platbám a vratkám.',
            'advance_tax_currency_unproven', 'advance_tax_valuation_unproven', 'advance_partial_tax_settlement_unproven' => 'Zúčtování daně ze zálohy nelze přesně přiřadit k částce v cizí měně.',
            'advance_rate_missing', 'advance_settlement_valuation_unproven' => 'Čerpání zálohy nelze přesně rozdělit podle doložených kurzů.',
            'manual_allocation_unproven', 'manual_currency_conflict', 'manual_original_allocation_unproven',
            'manual_settlement_amount_conflict' => 'Ruční vypořádání nemá jednoznačné přiřazení k dokladu, jeho částce a měně.',
            'ledger_settlement_unsupported' => 'Zůstatek z deníku nejde doložit: doklad je vypořádán i jinak než úhradou (zápočet, dobropis, záloha nebo ruční zápis).',
            'ledger_source_split' => 'Zůstatek z deníku nejde doložit: doklad má na saldokontním účtu více řádků.',
            'ledger_line_currency_missing', 'ledger_payment_currency_missing' => 'Zůstatek z deníku nejde doložit: řádek dokladu nebo úhrady na saldokontním účtu nenese měnu a částku v měně.',
            'ledger_payment_shared' => 'Zůstatek z deníku nejde doložit: úhrada je rozdělena i na jiné doklady.',
            'ledger_payment_unposted' => 'Zůstatek z deníku nejde doložit: úhrada není zaúčtovaná.',
            'ledger_payment_other_account' => 'Zůstatek z deníku nejde doložit: úhrada je zaúčtovaná na jiném účtu než doklad.',
            'ledger_paid_document_open' => 'Zůstatek z deníku nejde doložit: doklad je uhrazený, ale v deníku zůstává otevřený.',
            'exclude_decision_open_document' => 'Doklad nejde vyřadit z přecenění: je vystaven v cizí měně a k rozvahovému dni není uhrazený.',
            default => 'Částky úhrad a zúčtovaných záloh nesouhlasí s doloženým zůstatkem dokladu.',
        };
    }

    /** @param list<string> $findings */
    public static function category(array $findings, array $evidence): string
    {
        $has = static fn (string ...$codes): bool => array_intersect($codes, $findings) !== [];
        if (isset($evidence['ledger_proof']) || array_filter($findings, static fn (string $f): bool => str_starts_with($f, 'ledger_') || str_starts_with($f, 'exclude_decision_')) !== []) return 'decision_unproven';
        if ($has('document_missing', 'document_ledger_missing')) return 'missing';
        if ($has('document_currency_conflict')) return 'currency_mismatch';
        if ($has('payment_posting_reversed')) return 'payment_reversed';
        if ($has('settlement_amount_conflict', 'manual_settlement_amount_conflict', 'settlement_nominal_missing')) {
            $nominal = $evidence['nominal_document'] ?? null;
            $settled = $evidence['settled_document'] ?? null;
            if ($nominal !== null && $settled !== null && bccomp((string) $nominal, '0', 2) > 0 && bccomp((string) $settled, (string) $nominal, 2) > 0) return 'overpaid';
            return 'amount_conflict';
        }
        if ($has('payment_representation_conflict', 'payment_currency_conflict', 'legacy_payment_currency_unproven')) return 'payment_conflict';
        if (array_filter($findings, static fn (string $f): bool => str_starts_with($f, 'advance_')) !== []) return 'advance';
        if (array_filter($findings, static fn (string $f): bool => str_starts_with($f, 'manual_')) !== []) return 'manual';
        return 'other';
    }

    /**
     * Řádek seznamu pro průvodce uzávěrkou.
     *
     * @param array<string,mixed> $item položka openFxItems
     * @param array<string,mixed> $evidence
     * @param array<string,mixed>|null $ledger {@see \MyInvoice\Repository\FxSettlementEvidenceRepository::ledgerProof()}
     * @param array<string,mixed>|null $decision existující rozhodnutí účetní
     * @return array<string,mixed>
     */
    public static function row(array $item, array $evidence, ?array $ledger, ?array $decision, ?float $rateCnb, string $asOf): array
    {
        $findings = array_values(array_map('strval', $evidence['findings'] ?? []));
        $category = self::category($findings, $evidence);
        $documentCurrency = isset($evidence['document_currency']) ? (string) $evidence['document_currency'] : ($ledger['document_currency'] ?? null);
        $nominal = isset($evidence['nominal_document']) ? (string) $evidence['nominal_document'] : null;
        $settled = isset($evidence['settled_document']) ? (string) $evidence['settled_document'] : null;
        $payments = [];
        foreach ($evidence['members'] ?? [] as $member) {
            $payments[] = [
                'representation' => (string) $member['representation'],
                'bank_transaction_id' => ($member['bank_transaction_id'] ?? null) !== null ? (int) $member['bank_transaction_id'] : null,
                'bank_statement_id' => ($member['bank_statement_id'] ?? null) !== null ? (int) $member['bank_statement_id'] : null,
                'cash_document_id' => ($member['cash_document_id'] ?? null) !== null ? (int) $member['cash_document_id'] : null,
                'date' => $member['effective_date'] ?? null,
                // Párování nese částku v měně dokladu, měna je měna bankovního pohybu.
                'amount' => $member['amount'] ?? null,
                'currency' => $member['representation'] === 'invoice_payment' ? ($member['currency'] ?? $documentCurrency) : $documentCurrency,
                'bank_amount' => isset($member['bank_amount']) ? JournalLineAmount::decimal(abs((float) $member['bank_amount'])) : null,
                'bank_currency' => $member['representation'] === 'payment_match' ? ($member['currency'] ?? null) : null,
                'document_amount' => $member['document_amount'] ?? null,
                'included' => (bool) ($member['included_as_of'] ?? false),
            ];
        }
        $ledgerRow = null;
        if ($ledger !== null && ($ledger['complete'] ?? false)) {
            $effect = null;
            if ($rateCnb !== null) {
                $new = JournalLineAmount::cents(bcmul((string) $ledger['remaining_foreign'], (string) $rateCnb, 16));
                $diff = $new - JournalLineAmount::cents((string) $ledger['booked_czk']);
                $effect = bcdiv((string) ($item['doc_type'] === 'invoice' ? $diff : -$diff), '100', 2);
            }
            $ledgerRow = [
                'complete' => true,
                'original_foreign' => $ledger['original_foreign'],
                'original_czk' => $ledger['original_czk'],
                'settled_foreign' => $ledger['settled_foreign'],
                'settled_czk' => $ledger['settled_czk'],
                'remaining_foreign' => $ledger['remaining_foreign'],
                'booked_czk' => $ledger['booked_czk'],
                'rate_cnb' => $rateCnb,
                'effect' => $effect,
            ];
        } elseif ($ledger !== null) {
            $ledgerRow = ['complete' => false, 'finding' => $ledger['finding'] ?? null, 'reason' => self::findingText((string) ($ledger['finding'] ?? ''))];
        }
        $remedies = ['open_document'];
        if ($payments !== [] && in_array($category, ['overpaid', 'amount_conflict', 'payment_conflict', 'payment_reversed'], true)) $remedies[] = 'fix_payments';
        if ($decision !== null) {
            $remedies[] = 'revoke_decision';
        } else {
            if ($ledgerRow !== null && $ledgerRow['complete']) $remedies[] = FxSettlementDecisionRepository::LEDGER;
            if (FxSettlementDecisionRepository::excludable($documentCurrency, $item['paid_at'] ?? null, $asOf)) $remedies[] = FxSettlementDecisionRepository::EXCLUDE;
        }
        $difference = $nominal !== null && $settled !== null ? bcsub($settled, $nominal, 2) : null;

        return [
            'doc_type' => (string) $item['doc_type'],
            'doc_id' => (int) $item['doc_id'],
            'doc_no' => (string) ($item['varsymbol'] ?? ''),
            'doc_date' => $item['doc_date'] ?? null,
            'partner_name' => $item['partner_name'] ?? null,
            'account_id' => (int) $item['account_id'],
            'account_code' => (string) $item['account_code'],
            'currency_code' => strtoupper((string) $item['currency_code']),
            'line_foreign' => JournalLineAmount::decimal($item['amount_foreign']),
            'document_currency' => $documentCurrency,
            'document_total' => isset($item['total_with_vat']) ? JournalLineAmount::decimal($item['total_with_vat']) : null,
            'category' => $category,
            'findings' => $findings,
            'reason' => self::findingText($findings[0] ?? ''),
            'nominal' => $nominal,
            'settled' => $settled,
            'difference' => $difference,
            'payments' => $payments,
            'ledger' => $ledgerRow,
            'decision' => $decision === null ? null : ['id' => (int) $decision['id'], 'decision' => (string) $decision['decision'], 'reason' => $decision['reason'] ?? null],
            'remedies' => $remedies,
        ];
    }
}
