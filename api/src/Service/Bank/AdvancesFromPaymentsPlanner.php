<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Invoice\AdvancePairingClients;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

/**
 * Náhled hromadného vystavení záloh z příchozích bankovních plateb.
 *
 * Firmy, kterým odběratelé platí zálohy převodem s variabilním symbolem = číslo zákazníka
 * (dodavatelé energií), nemají ke každé platbě zálohovou fakturu: zákazník platí podle
 * smlouvy, ne podle dokladu. Platba proto zůstane nespárovaná a účetní k ní zpětně vystavuje
 * zálohovou fakturu, páruje ji a vystavuje daňový doklad k přijaté platbě. Náhled ke každé
 * příchozí platbě výpisu řekne, co se vystaví, nebo proč se platba přeskočí:
 *
 *   - odběratel podle čísla zákazníka ({@see AdvancePairingClients}, stejné pravidlo jako
 *     u importu konečné faktury, aby na vzniklé zálohy dosáhlo odečtení záloh podle VS),
 *     neznámé nebo nejednoznačné číslo se nezpracuje,
 *   - platba musí být volná ({@see BankPaymentCandidateScope}): spárovaná, ignorovaná nebo
 *     jinak přidělená platba se přeskočí, takže opakované spuštění nic nezdvojí,
 *   - záloha pro tuto platbu už existuje (stejný odběratel, číslo zákazníka a částka,
 *     vystavená ke dni platby, nebo dosud neuhrazená) → přeskočit a spárovat ručně,
 *   - jen CZK, uzavřené účetní období ani zamčené datum zaúčtování, a u plátce DPH
 *     nepodané období DPH ke dni platby (daňový doklad k platbě má DUZP = den platby).
 *
 * Text a sazba položky zálohy se berou z poslední zálohové faktury odběratele, bez ní
 * z posledního daňového dokladu k platbě, jinak výchozí sazba ke dni platby s cenou s DPH.
 *
 * Všechny dotazy jsou dávkové přes celý výpis (žádné N+1) a omezené na firmu.
 */
final class AdvancesFromPaymentsPlanner
{
    /** Nejvíc příchozích plateb v jednom náhledu. */
    public const MAX_ROWS = 2000;

    /** Text položky, když odběratel žádnou zálohu ani daňový doklad k platbě nemá. */
    public const DEFAULT_DESCRIPTION = ['cs' => 'Záloha', 'en' => 'Advance payment'];

    private const TOLERANCE = 0.01;

    /** Popisy, které generuje daňový doklad k platbě; do položky zálohy se nehodí. */
    private const GENERATED_TAX_DOCUMENT_PREFIXES = ['Přijatá platba ', 'Payment received '];

    public function __construct(
        private readonly Connection $db,
        private readonly VatStatusService $vatStatus,
        private readonly FiledVatPeriodLookup $filedPeriods,
        private readonly DocumentLockService $locks,
        private readonly BankStatementOwnershipResolver $ownership,
    ) {}

    /**
     * Náhled pro výpis, volitelně jen pro vybrané pohyby (provedení dávky).
     *
     * @param list<int>|null $transactionIds
     * @return array{rows: list<array<string,mixed>>, summary: array<string,int|float>}
     * @throws \DomainException výpis nepatří firmě
     */
    public function plan(int $supplierId, int $statementId, ?array $transactionIds = null): array
    {
        if (!$this->ownership->statementOwned($statementId, $supplierId)) {
            throw new \DomainException('Výpis nenalezen.', 404);
        }
        $pdo = $this->db->pdo();
        $transactions = $this->transactions($pdo, $supplierId, $statementId, $transactionIds);
        $incoming = array_values(array_filter($transactions, static fn (array $t): bool => (float) $t['amount'] > 0));
        $outgoing = count($transactions) - count($incoming);

        $symbols = [];
        foreach ($incoming as $tx) {
            $vs = trim((string) ($tx['variable_symbol'] ?? ''));
            if ($vs !== '') {
                $symbols[$vs] = true;
            }
        }
        $clientsBySymbol = AdvancePairingClients::lookup($pdo, $supplierId, array_map('strval', array_keys($symbols)));
        $clientIds = [];
        foreach ($clientsBySymbol as $cards) {
            if (count($cards) === 1) {
                $clientIds[$cards[0]['id']] = true;
            }
        }
        $clientIds = array_keys($clientIds);
        $templates = $this->templates($pdo, $supplierId, $clientIds);
        $existing = $this->existingProformas($pdo, $supplierId, $incoming, $clientsBySymbol);
        $vatRates = $this->vatRates($pdo);
        $defaultClientRates = $this->clientDefaultRates($pdo, $supplierId, $clientIds);

        $rows = [];
        $payerAt = [];
        $filedAt = [];
        foreach ($incoming as $tx) {
            $date = (string) $tx['posted_at'];
            $vs = trim((string) ($tx['variable_symbol'] ?? ''));
            $row = [
                'transaction_id'    => (int) $tx['id'],
                'posted_at'         => $date,
                'amount'            => round((float) $tx['amount'], 2),
                'currency'          => (string) $tx['currency'],
                'variable_symbol'   => $vs !== '' ? $vs : null,
                'counterparty_name' => $tx['counterparty_name'] !== null ? (string) $tx['counterparty_name'] : null,
                'client_id'         => null,
                'client_name'       => null,
                'candidates'        => [],
                'existing_proforma' => null,
                'item'              => null,
                'tax_document'      => false,
                'ready'             => false,
                'reason'            => null,
                'detail'            => null,
            ];
            if ((int) $tx['free'] !== 1) {
                $rows[] = self::skip($row, match ((string) $tx['match_status']) {
                    'ignored' => 'ignored',
                    'unmatched' => 'not_free',
                    default => 'already_matched',
                });
                continue;
            }
            if ($row['currency'] !== 'CZK') {
                $rows[] = self::skip($row, 'currency');
                continue;
            }
            if ($vs === '' || VariableSymbolNormalizer::matchKey($vs) === '') {
                $rows[] = self::skip($row, 'no_variable_symbol');
                continue;
            }
            $cards = $clientsBySymbol[$vs] ?? [];
            if ($cards === []) {
                $rows[] = self::skip($row, 'unknown_customer');
                continue;
            }
            if (count($cards) > 1) {
                $row['candidates'] = array_map(static fn (array $c): array => ['client_id' => $c['id'], 'client_name' => $c['name']], $cards);
                $rows[] = self::skip($row, 'ambiguous_customer');
                continue;
            }
            $clientId = $cards[0]['id'];
            $row['client_id'] = $clientId;
            $row['client_name'] = $cards[0]['name'];

            $found = self::findExisting($existing[$clientId] ?? [], VariableSymbolNormalizer::matchKey($vs), $date, $row['amount']);
            if ($found !== null) {
                $row['existing_proforma'] = $found;
                $rows[] = self::skip($row, 'proforma_exists');
                continue;
            }

            $lock = $this->locks->forDate($supplierId, $date);
            if ($lock->inClosedPeriod) {
                $rows[] = self::skip($row, 'period_closed');
                continue;
            }
            if ($lock->dateLocked) {
                $rows[] = self::skip($row, 'date_locked');
                continue;
            }

            $payer = $payerAt[$date] ??= $this->vatStatus->isVatPayerAt($supplierId, $date);
            if ($payer) {
                $month = substr($date, 0, 7);
                $filed = array_key_exists($month, $filedAt)
                    ? $filedAt[$month]
                    : ($filedAt[$month] = $this->filedPeriods->describe($supplierId, $date, includeOss: false));
                if ($filed !== null) {
                    $row['detail'] = $filed;
                    $rows[] = self::skip($row, 'vat_period_filed');
                    continue;
                }
            }

            $item = self::item($templates[$clientId] ?? null, $vatRates, $defaultClientRates[$clientId] ?? null, $date, $payer);
            if ($item === null) {
                $rows[] = self::skip($row, 'no_vat_rate');
                continue;
            }
            $row['item'] = $item;
            $row['tax_document'] = $payer;
            $row['ready'] = true;
            $rows[] = $row;
        }

        return ['rows' => $rows, 'summary' => self::summary($rows, $outgoing)];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{incoming:int, ready:int, skipped:int, outgoing:int, ready_amount:float, tax_documents:int}
     */
    public static function summary(array $rows, int $outgoing = 0): array
    {
        $ready = array_values(array_filter($rows, static fn (array $r): bool => (bool) $r['ready']));
        return [
            'incoming'      => count($rows),
            'ready'         => count($ready),
            'skipped'       => count($rows) - count($ready),
            'outgoing'      => $outgoing,
            'ready_amount'  => round(array_sum(array_map(static fn (array $r): float => (float) $r['amount'], $ready)), 2),
            'tax_documents' => count(array_filter($ready, static fn (array $r): bool => (bool) $r['tax_document'])),
        ];
    }

    /**
     * Pohyby výpisu s příznakem, zda jsou volné k párování.
     *
     * @param list<int>|null $ids
     * @return list<array<string,mixed>>
     */
    private function transactions(PDO $pdo, int $supplierId, int $statementId, ?array $ids): array
    {
        $filter = '';
        $params = [];
        if ($ids !== null) {
            if ($ids === []) {
                return [];
            }
            $filter = ' AND bt.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = $ids;
        }
        $stmt = $pdo->prepare(
            "SELECT bt.id, bt.posted_at, bt.amount, bt.variable_symbol, bt.counterparty_name, bt.match_status,
                    UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK')) AS currency,
                    " . BankPaymentCandidateScope::sql($supplierId) . " AS free
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE " . StatementTransactionScope::sql($statementId) . $filter . '
              ORDER BY bt.posted_at, bt.id
              LIMIT ' . (self::MAX_ROWS * 2)
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Vzor položky zálohy pro každého odběratele: první položka s částkou z poslední zálohové
     * faktury, bez ní z posledního daňového dokladu k platbě.
     *
     * @param list<int> $clientIds
     * @return array<int, array{description:string, vat_rate_id:?int, prices_include_vat:bool, unit:string, language:string}>
     */
    private function templates(PDO $pdo, int $supplierId, array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($clientIds, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare(
                "WITH latest AS (
                    SELECT i.id, i.client_id, i.prices_include_vat, i.language,
                           ROW_NUMBER() OVER (PARTITION BY i.client_id
                                              ORDER BY i.invoice_type = 'proforma' DESC, i.issue_date DESC, i.id DESC) AS rn
                      FROM invoices i
                     WHERE i.client_id IN ($marks) AND i.supplier_id = ?
                       AND i.invoice_type IN ('proforma', 'tax_document') AND i.status NOT IN ('draft', 'cancelled')
                 ), first_item AS (
                    SELECT it.invoice_id, it.description, it.vat_rate_id, it.unit,
                           ROW_NUMBER() OVER (PARTITION BY it.invoice_id ORDER BY it.order_index, it.id) AS rn
                      FROM invoice_items it
                      JOIN latest l ON l.id = it.invoice_id AND l.rn = 1
                     WHERE it.item_kind <> ? AND it.total_with_vat <> 0
                 )
                 SELECT l.client_id, l.prices_include_vat, l.language, fi.description, fi.vat_rate_id, fi.unit
                   FROM latest l
                   LEFT JOIN first_item fi ON fi.invoice_id = l.id AND fi.rn = 1
                  WHERE l.rn = 1"
            );
            $stmt->execute([...$chunk, $supplierId, InvoiceItemKind::TEXT]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $description = trim((string) ($row['description'] ?? ''));
                foreach (self::GENERATED_TAX_DOCUMENT_PREFIXES as $prefix) {
                    if (str_starts_with($description, $prefix)) {
                        $description = '';
                    }
                }
                $out[(int) $row['client_id']] = [
                    'description'        => $description,
                    'vat_rate_id'        => $row['vat_rate_id'] !== null ? (int) $row['vat_rate_id'] : null,
                    'prices_include_vat' => (int) $row['prices_include_vat'] === 1,
                    'unit'               => (string) ($row['unit'] ?? ''),
                    'language'           => (string) ($row['language'] ?? 'cs'),
                ];
            }
        }
        return $out;
    }

    /**
     * Zálohy, které už k platbě můžou patřit: stejný klíč čísla zákazníka, vystavené v rozsahu
     * dnů plateb, nebo dosud neuhrazené (koncept i vystavená).
     *
     * @param list<array<string,mixed>> $incoming
     * @param array<string, list<array{id:int}>> $clientsBySymbol
     * @return array<int, list<array{id:int, varsymbol:?string, key:string, issue_date:string, total:float, unpaid:bool}>>
     */
    private function existingProformas(PDO $pdo, int $supplierId, array $incoming, array $clientsBySymbol): array
    {
        $keys = [];
        $dates = [];
        foreach ($incoming as $tx) {
            $vs = trim((string) ($tx['variable_symbol'] ?? ''));
            if (count($clientsBySymbol[$vs] ?? []) === 1) {
                $keys[VariableSymbolNormalizer::matchKey($vs)] = true;
                $dates[] = (string) $tx['posted_at'];
            }
        }
        if ($keys === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_map('strval', array_keys($keys)), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare(
                "SELECT id, client_id, varsymbol, payment_variable_symbol_match_key AS match_key, issue_date, total_with_vat, status
                   FROM invoices
                  WHERE supplier_id = ? AND payment_variable_symbol_match_key IN ($marks) AND invoice_type = 'proforma'
                    AND status <> 'cancelled'
                    AND (status IN ('draft', 'issued', 'sent', 'reminded') OR (issue_date >= ? AND issue_date <= ?))"
            );
            $stmt->execute([$supplierId, ...$chunk, min($dates), max($dates)]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[(int) $row['client_id']][] = [
                    'id'         => (int) $row['id'],
                    'varsymbol'  => $row['varsymbol'] !== null ? (string) $row['varsymbol'] : null,
                    'key'        => (string) $row['match_key'],
                    'issue_date' => (string) $row['issue_date'],
                    'total'      => round((float) $row['total_with_vat'], 2),
                    'unpaid'     => in_array((string) $row['status'], ['draft', 'issued', 'sent', 'reminded'], true),
                ];
            }
        }
        return $out;
    }

    /**
     * @param list<array{id:int, varsymbol:?string, key:string, issue_date:string, total:float, unpaid:bool}> $proformas
     * @return ?array{id:int, varsymbol:?string}
     */
    private static function findExisting(array $proformas, string $key, string $date, float $amount): ?array
    {
        foreach ($proformas as $p) {
            if ($p['key'] === $key && abs($p['total'] - $amount) <= self::TOLERANCE
                && ($p['issue_date'] === $date || $p['unpaid'])) {
                return ['id' => $p['id'], 'varsymbol' => $p['varsymbol']];
            }
        }
        return null;
    }

    /** @return array<int, array{rate:float, country:string, reverse_charge:bool, from:?string, to:?string, is_default:bool}> */
    private function vatRates(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SELECT id, rate_percent, country, is_reverse_charge, is_default, valid_from, valid_to FROM vat_rates')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = [
                'rate'           => (float) $r['rate_percent'],
                'country'        => (string) $r['country'],
                'reverse_charge' => (int) $r['is_reverse_charge'] === 1,
                'from'           => $r['valid_from'] !== null ? (string) $r['valid_from'] : null,
                'to'             => $r['valid_to'] !== null ? (string) $r['valid_to'] : null,
                'is_default'     => (int) $r['is_default'] === 1,
            ];
        }
        return $out;
    }

    /**
     * @param list<int> $clientIds
     * @return array<int, int> výchozí sazba z karty odběratele
     */
    private function clientDefaultRates(PDO $pdo, int $supplierId, array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($clientIds, 500) as $chunk) {
            $stmt = $pdo->prepare(
                'SELECT id, vat_rate_default_id FROM clients
                  WHERE supplier_id = ? AND vat_rate_default_id IS NOT NULL AND id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[(int) $row['id']] = (int) $row['vat_rate_default_id'];
            }
        }
        return $out;
    }

    /**
     * Položka zálohy: text a sazba ze vzoru, sazba musí platit ke dni platby a nesmí být
     * přenesená povinnost. Neplátce DPH ke dni platby fakturuje bez daně (sazba 0 %).
     *
     * @param ?array{description:string, vat_rate_id:?int, prices_include_vat:bool, unit:string, language:string} $template
     * @param array<int, array{rate:float, country:string, reverse_charge:bool, from:?string, to:?string, is_default:bool}> $rates
     * @return ?array{description:string, vat_rate_id:int, vat_rate:float, prices_include_vat:bool, unit:string, source:string}
     */
    private static function item(?array $template, array $rates, ?int $clientRateId, string $date, bool $payer): ?array
    {
        $valid = static fn (int $id): bool => isset($rates[$id])
            && !$rates[$id]['reverse_charge']
            && $rates[$id]['country'] === 'CZ'
            && ($rates[$id]['from'] === null || $rates[$id]['from'] <= $date)
            && ($rates[$id]['to'] === null || $rates[$id]['to'] >= $date);

        $rateId = null;
        if ($payer) {
            foreach ([$template['vat_rate_id'] ?? null, $clientRateId] as $candidate) {
                if ($candidate !== null && $valid($candidate) && $rates[$candidate]['rate'] > 0) {
                    $rateId = $candidate;
                    break;
                }
            }
            if ($rateId === null) {
                // Výchozí sazba číselníku platná ke dni platby, jinak nejvyšší platná (základní).
                $best = null;
                foreach ($rates as $id => $r) {
                    if (!$valid($id) || $r['rate'] <= 0) {
                        continue;
                    }
                    if ($best === null || ($r['is_default'] && !$rates[$best]['is_default'])
                        || ($r['is_default'] === $rates[$best]['is_default'] && $r['rate'] > $rates[$best]['rate'])) {
                        $best = $id;
                    }
                }
                $rateId = $best;
            }
        } else {
            foreach ($rates as $id => $r) {
                if ($valid($id) && $r['rate'] == 0.0) {
                    $rateId = $id;
                    break;
                }
            }
        }
        if ($rateId === null) {
            return null;
        }

        $language = ($template['language'] ?? 'cs') === 'en' ? 'en' : 'cs';
        $description = trim((string) ($template['description'] ?? ''));
        return [
            'description'        => $description !== '' ? $description : self::DEFAULT_DESCRIPTION[$language],
            'vat_rate_id'        => $rateId,
            'vat_rate'           => $rates[$rateId]['rate'],
            // Záloha je částka platby s DPH; netto vzor by ji přepočetl a součet by nesedl.
            'prices_include_vat' => true,
            'unit'               => (string) ($template['unit'] ?? ''),
            'source'             => $template === null ? 'default' : ($description !== '' ? 'template' : 'template_rate'),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function skip(array $row, string $reason): array
    {
        return ['ready' => false, 'reason' => $reason] + $row;
    }
}
