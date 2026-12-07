<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\JournalLineAmount;
use PDO;

/**
 * Zůstatek cizoměnového dokladu doložený z účetního deníku (rozhodnutí `ledger` v tabulce
 * fx_settlement_decisions). Evidence úhrad ho neurčí, typicky když převod z jiného systému
 * ponechal hlavičku dokladu v Kč a měnu nese jen účetní zápis a bankovní úhrada.
 *
 * Zůstatek je součet saldokontních řádků jednoho účtu a měny ze zápisu dokladu a ze zápisů
 * úhrad, které patří jen tomuto dokladu. Doloženo je to jen tehdy, když deník jinou cestu
 * vypořádání nezná: každý řádek nese tutéž měnu i částku v měně, doklad má na účtu jediný
 * řádek a není vypořádán zápočtem, dobropisem, zálohou ani ručním zápisem. Doklad, který je
 * podle hlavičky k datu uhrazený, ale v deníku zůstává otevřený, se nedoloží: vypořádání
 * proběhlo mimo deník a přecenit ho jako otevřenou položku by bylo chybou. Jinak vrací
 * konkrétní důvod a přecenění zůstane zastavené.
 *
 * Sdílí tvar důkazu s {@see FxClosedPositionRepository} (výhradní vazba úhrady, aktivní
 * zápisy k datu); na rozdíl od něj nevyžaduje nulový zůstatek v Kč, ten je realizovaný
 * kurzový rozdíl, který přecenění zaúčtuje.
 */
final class FxLedgerPositionProof
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string,mixed> $item položka openFxItems
     * @param array<string,mixed> $evidence rozpracovaná evidence z {@see FxSettlementEvidenceRepository}
     * @return array{complete:bool, finding:?string, remaining_foreign:string, booked_czk:string, original_foreign:string, original_czk:string, settled_foreign:string, settled_czk:string, sources:list<array{type:string,id:int,foreign:string,czk:string}>}
     */
    public function prove(int $supplierId, array $item, string $asOf, array $evidence, bool $currentRead): array
    {
        $type = (string) $item['doc_type'];
        $id = (int) $item['doc_id'];
        $accountId = (int) $item['account_id'];
        $currency = strtoupper((string) $item['currency_code']);
        $orientation = $type === 'invoice' ? 1 : -1;
        $fail = static fn (string $finding): array => [
            'complete' => false, 'finding' => $finding, 'remaining_foreign' => '0.00', 'booked_czk' => '0.00',
            'original_foreign' => '0.00', 'original_czk' => '0.00', 'settled_foreign' => '0.00', 'settled_czk' => '0.00', 'sources' => [],
        ];

        if (($evidence['manual_members'] ?? []) !== [] || ($evidence['manual_lifecycle'] ?? []) !== []
            || ($evidence['revaluation_members'] ?? []) !== [] || ($evidence['advance_evidence']['active'] ?? false)
            || ($evidence['advance_evidence']['members'] ?? []) !== []) {
            return $fail('ledger_settlement_unsupported');
        }
        if ($this->hasOtherSettlement($supplierId, $type, $id, $currentRead)) return $fail('ledger_settlement_unsupported');

        $entries = $this->rows('SELECT e.id,e.entry_date,e.posted_at,r.entry_date AS reversed_on FROM journal_entries e LEFT JOIN journal_entries r ON r.id=e.reversed_by AND r.supplier_id=e.supplier_id WHERE e.supplier_id=? AND e.source_type=? AND e.source_id=? ORDER BY e.id', [$supplierId, $type, $id], $currentRead);
        $own = $this->accountLines($supplierId, $entries, $asOf, $accountId, $currentRead);
        if (count($own) !== 1 || (int) $own[0]['id'] !== (int) $item['source_line_id']) return $fail('ledger_source_split');
        if (!self::carriesCurrency($own[0], $currency)) return $fail('ledger_line_currency_missing');

        $originalForeign = $orientation * self::signed($own[0], 'signed_amount_foreign');
        $originalCzk = $orientation * self::signed($own[0], 'signed_amount');
        $settledForeign = 0;
        $settledCzk = 0;
        $sources = [];
        $closed = new FxClosedPositionRepository($this->db);
        foreach ($evidence['members'] ?? [] as $member) {
            if (!($member['included_as_of'] ?? false)) continue;
            $bank = (int) ($member['bank_transaction_id'] ?? 0);
            $cash = (int) ($member['cash_document_id'] ?? 0);
            if (($bank > 0) === ($cash > 0)) return $fail('ledger_settlement_unsupported');
            $sourceType = $bank > 0 ? 'bank' : 'cash';
            $sourceId = $bank ?: $cash;
            $key = $sourceType . ':' . $sourceId;
            if (isset($sources[$key])) continue;
            if (!$closed->belongsOnlyTo($supplierId, $sourceType, $sourceId, $type, $id, $currentRead)) return $fail('ledger_payment_shared');
            $source = $evidence['posted_sources'][$key] ?? null;
            if ($source === null || $source['effective_date'] === null || $source['effective_date'] > $asOf) return $fail('ledger_payment_unposted');
            $lines = $this->accountLines($supplierId, $source['entries'], $asOf, $accountId, $currentRead);
            if ($lines === []) return $fail('ledger_payment_other_account');
            $foreign = 0;
            $czk = 0;
            foreach ($lines as $line) {
                if (!self::carriesCurrency($line, $currency)) return $fail('ledger_payment_currency_missing');
                $foreign += $orientation * self::signed($line, 'signed_amount_foreign');
                $czk += $orientation * self::signed($line, 'signed_amount');
            }
            $settledForeign -= $foreign;
            $settledCzk -= $czk;
            $sources[$key] = ['type' => $sourceType, 'id' => $sourceId, 'foreign' => self::money($foreign), 'czk' => self::money($czk)];
        }

        $remaining = $originalForeign - $settledForeign;
        $paidAt = $evidence['document_paid_at'] ?? null;
        if ($remaining !== 0 && $paidAt !== null && substr((string) $paidAt, 0, 10) <= $asOf) return $fail('ledger_paid_document_open');

        return [
            'complete' => true,
            'finding' => null,
            'remaining_foreign' => self::money($remaining),
            'booked_czk' => self::money($originalCzk - $settledCzk),
            'original_foreign' => self::money($originalForeign),
            'original_czk' => self::money($originalCzk),
            'settled_foreign' => self::money($settledForeign),
            'settled_czk' => self::money($settledCzk),
            'sources' => array_values($sources),
        ];
    }

    /**
     * Vypořádání mimo bankovní a pokladní úhrady: zápočet, vyúčtování, dobropis (oběma směry
     * vazby) a zálohové vazby. Deník je u nich rozložen na víc dokladů, jeden doklad zůstatek
     * nedoloží.
     */
    private function hasOtherSettlement(int $supplierId, string $type, int $id, bool $currentRead): bool
    {
        [$table, $parent] = $type === 'invoice' ? ['invoices', 'parent_invoice_id'] : ['purchase_invoices', 'parent_purchase_invoice_id'];
        $checks = [
            ["SELECT 1 FROM credit_note_offsets WHERE supplier_id=? AND doc_type=? AND (invoice_id=? OR credit_note_id=?) LIMIT 1", [$supplierId, $type, $id, $id]],
            ["SELECT 1 FROM invoice_settlements WHERE supplier_id=? AND doc_type=? AND doc_id=? LIMIT 1", [$supplierId, $type, $id]],
            ["SELECT 1 FROM offset_agreement_items WHERE supplier_id=? AND doc_type=? AND doc_id=? LIMIT 1", [$supplierId, $type, $id]],
            ["SELECT 1 FROM {$table} d WHERE d.supplier_id=? AND d.id=? AND d.{$parent} IS NOT NULL LIMIT 1", [$supplierId, $id]],
            ["SELECT 1 FROM {$table} d WHERE d.supplier_id=? AND d.{$parent}=? AND d.status <> 'draft' LIMIT 1", [$supplierId, $id]],
        ];
        if ($type === 'purchase_invoice') {
            $checks[] = ["SELECT 1 FROM purchase_invoices d WHERE d.supplier_id=? AND (d.id=? AND d.advance_purchase_invoice_id IS NOT NULL OR d.advance_purchase_invoice_id=?) LIMIT 1", [$supplierId, $id, $id]];
        }
        foreach ($checks as [$sql, $params]) {
            if ($this->rows($sql, $params, $currentRead) !== []) return true;
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function accountLines(int $supplierId, array $entries, string $asOf, int $accountId, bool $currentRead): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            if ($entry['posted_at'] === null || $entry['entry_date'] > $asOf || ($entry['reversed_on'] !== null && $entry['reversed_on'] <= $asOf)) continue;
            $ids[] = (int) $entry['id'];
        }
        if ($ids === []) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        return $this->rows("SELECT id,entry_id,side,signed_amount,signed_amount_foreign,currency_code FROM journal_entry_lines WHERE supplier_id=? AND entry_id IN ({$marks}) AND account_id=? ORDER BY entry_id,line_no,id", [$supplierId, ...$ids, $accountId], $currentRead);
    }

    private static function carriesCurrency(array $line, string $currency): bool
    {
        return strtoupper((string) $line['currency_code']) === $currency && $line['signed_amount_foreign'] !== null;
    }

    private static function signed(array $line, string $column): int
    {
        return ($line['side'] === 'debit' ? 1 : -1) * JournalLineAmount::cents($line[$column]);
    }

    private static function money(int $cents): string
    {
        return bcdiv((string) $cents, '100', 2);
    }

    private function rows(string $sql, array $params, bool $currentRead): array
    {
        $stmt = $this->db->pdo()->prepare($sql . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
