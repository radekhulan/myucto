<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use PDO;

/**
 * Odběratel podle čísla zákazníka (párovacího klíče záloh).
 *
 * Firmy, které fakturují zálohy na číslo zákazníka (dodavatelé energií, správci), nemají číslo
 * zákazníka na kartě odběratele. Nese ho až doklad: zálohová faktura jako platební VS (bez něj
 * její číslo) a konečná faktura převzatá z fakturačního systému jako párovací symbol záloh
 * (`advance_pairing_symbol`). Odběratel čísla zákazníka je proto ten, komu takové doklady patří.
 *
 * Jediné místo pravdy pro import konečné faktury ({@see \MyInvoice\Service\Import\ClientResolver})
 * i pro zálohy z bankovních plateb ({@see \MyInvoice\Service\Bank\AdvancesFromPaymentsPlanner}).
 * Zálohová větev porovnává klíč VS bez vodicích nul (shodně s `*_match_key` a s párováním
 * {@see \MyInvoice\Service\Import\ImportedAdvancePairing}), párovací symbol konečné faktury se
 * porovnává doslova, jak ho import uložil.
 *
 * Dotazy jdou po indexech `(supplier_id, payment_variable_symbol_match_key)`,
 * `(supplier_id, varsymbol_match_key)` a `(supplier_id, advance_pairing_symbol)`, pro celou dávku
 * symbolů najednou.
 */
final class AdvancePairingClients
{
    /** Nejvíc symbolů v jednom dotazu. */
    private const CHUNK = 500;

    /**
     * Karty odběratelů pro každý symbol (klíčem výsledku je symbol tak, jak přišel). Symbol bez
     * číslic ani bez odběratele ve výsledku není. Karty jsou seřazené: nearchivované napřed, pak
     * podle id.
     *
     * @param list<string> $symbols
     * @return array<string, list<array{id:int, name:string, company_name:string, zip:?string, city:?string}>>
     */
    public static function lookup(PDO $pdo, int $supplierId, array $symbols): array
    {
        $byKey = [];
        $byRaw = [];
        foreach ($symbols as $symbol) {
            $symbol = trim($symbol);
            $key = VariableSymbolNormalizer::matchKey($symbol);
            if ($key === '') {
                continue;
            }
            $byKey[$key][$symbol] = true;
            $byRaw[$symbol] = $key;
        }
        if ($byKey === []) {
            return [];
        }

        $cards = [];
        $clientsByKey = [];
        foreach (array_chunk(array_keys($byKey), self::CHUNK) as $keys) {
            $keys = array_map('strval', $keys);
            $keySet = array_flip($keys);
            $raws = array_map('strval', array_keys(array_filter($byRaw, static fn (string $key): bool => isset($keySet[$key]))));
            $keyMarks = implode(',', array_fill(0, count($keys), '?'));
            $rawMarks = implode(',', array_fill(0, count($raws), '?'));
            $stmt = $pdo->prepare(
                "SELECT k.symbol, k.branch, c.id, c.company_name, c.zip, c.city, c.archived_at,
                        COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS name
                   FROM (SELECT payment_variable_symbol_match_key AS symbol, 'key' AS branch, client_id FROM invoices
                          WHERE supplier_id = ? AND payment_variable_symbol_match_key IN ($keyMarks) AND invoice_type = 'proforma'
                            AND status NOT IN ('draft', 'cancelled')
                         UNION
                         SELECT varsymbol_match_key, 'key', client_id FROM invoices
                          WHERE supplier_id = ? AND varsymbol_match_key IN ($keyMarks) AND payment_variable_symbol_match_key IS NULL
                            AND invoice_type = 'proforma' AND status NOT IN ('draft', 'cancelled')
                         UNION
                         SELECT advance_pairing_symbol, 'raw', client_id FROM invoices
                          WHERE supplier_id = ? AND advance_pairing_symbol IN ($rawMarks) AND invoice_type = 'invoice'
                            AND status <> 'cancelled') k
                   JOIN clients c ON c.id = k.client_id AND c.supplier_id = ?
                  ORDER BY c.archived_at IS NULL DESC, c.id"
            );
            $stmt->execute([$supplierId, ...$keys, $supplierId, ...$keys, $supplierId, ...$raws, $supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['id'];
                $cards[$id] ??= [
                    'id'   => $id,
                    'name' => (string) $row['name'],
                    'company_name' => (string) ($row['company_name'] ?? ''),
                    'zip'  => $row['zip'] !== null ? (string) $row['zip'] : null,
                    'city' => $row['city'] !== null ? (string) $row['city'] : null,
                ];
                $key = $row['branch'] === 'raw' ? ($byRaw[(string) $row['symbol']] ?? null) : (string) $row['symbol'];
                if ($key === null) {
                    continue;
                }
                if ($row['branch'] === 'raw') {
                    // Párovací symbol platí jen pro symbol zapsaný stejně, ne pro celý klíč.
                    $clientsByKey["raw\0" . $row['symbol']][$id] = true;
                } else {
                    $clientsByKey["key\0" . $key][$id] = true;
                }
            }
        }

        $out = [];
        foreach ($byRaw as $symbol => $key) {
            $ids = ($clientsByKey["key\0" . $key] ?? []) + ($clientsByKey["raw\0" . $symbol] ?? []);
            if ($ids === []) {
                continue;
            }
            // Pořadí karet z dotazu (nearchivované napřed, pak id).
            $out[$symbol] = array_values(array_filter(
                $cards,
                static fn (array $card): bool => isset($ids[$card['id']]),
            ));
        }
        return $out;
    }
}
