<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Invoice\AdvanceOverpaymentPolicy;
use MyInvoice\Service\Invoice\AdvancePartialDrawdown;
use MyInvoice\Service\Invoice\AdvanceVsDrawdown;

/**
 * Automatické čerpání zdaněných záloh při importu konečné faktury (vyúčtování energií apod.).
 *
 * Konečná faktura z cizího systému odečítá zálohy jako `<inv:invoiceAdvancePaymentItem>`:
 * každá úhrada zálohy je jeden řádek s částkou a dnem přijetí platby v poznámce. Zálohy
 * i jejich daňové doklady k platbě už v MyÚčtu jsou (zálohové faktury pod párovacím klíčem,
 * typicky číslem zákazníka). Import proto zkusí každý řádek ze souboru spárovat 1:1
 * s přijatou úhradou zálohy téhož odběratele:
 *
 *   - záloha nese párovací klíč (platební VS, jinak číslo; klíč VS bez vodicích nul), nebo
 *     její číslo uvádí řádek ze souboru (`sourceDocument`),
 *   - úhrada má stejnou částku s DPH (tolerance {@see self::AMOUNT_TOLERANCE}) a stejný den;
 *     jiný den do ±{@see self::DATE_WINDOW_DAYS} dnů jen tehdy, je-li taková úhrada jediná,
 *   - k úhradě je vystavený daňový doklad k přijaté platbě (DDKP) a úhrada je zaúčtovaná.
 *
 * Čerpá se VŽDY celý zbytek zálohy ({@see AdvancePartialDrawdown::applyFull()}): základ a daň
 * odpočtu se tak berou z DDKP (§ 37a ZDPH), ne z nezaokrouhlených čísel v souboru. Proto musí
 * řádky ze souboru přiřazené k jedné záloze dát dohromady právě její nevyčerpaný zbytek.
 *
 * Doklad se vyúčtuje jen celý, nebo vůbec: když nesedí jediný řádek, nečerpá se nic
 * a import nechá doklad konceptem s rozpisem, co nesedí. Částečné čerpání by vyrobilo
 * vystavenou fakturu s jinou částkou k úhradě, než jakou dostal zákazník.
 */
final class ImportedAdvancePairing
{
    /**
     * Doklad, jehož zálohy se spárovaly všechny, se vystaví stejně jako ostatní importované
     * doklady. `false` = i úplně spárovaný doklad zůstane konceptem k ruční kontrole
     * (čerpání záloh na něm zůstane připravené).
     */
    public const ISSUE_WHEN_FULLY_PAIRED = true;

    /** Tolerance částky úhrady proti řádku ze souboru (v měně dokladu). */
    public const AMOUNT_TOLERANCE = 0.01;

    /** Odchylka dne platby, kterou import připustí u jediné odpovídající úhrady. */
    public const DATE_WINDOW_DAYS = 3;

    /** Tolerance částky k úhradě po čerpání proti dokladu ze souboru (haléřové zaokrouhlení). */
    private const PAYABLE_TOLERANCE = 1.00;

    private const CENT = 0.005;

    /** Měna právě párovaného dokladu (do textů rozpisu). */
    private string $currency = 'CZK';

    public function __construct(
        private readonly Connection $db,
        private readonly AdvancePartialDrawdown $drawdown,
        private readonly AdvanceVsDrawdown $vsDrawdown,
    ) {}

    /**
     * Týká se doklad automatického čerpání? Běžná faktura, jejíž všechny odpočty záloh ze
     * souboru jsou zdaněné (nesou DPH). Odpočet nezdaněné proformy řeší
     * {@see ImportedIssuedDocumentPolicy::settleAdvanceDeduction()}, smíšený odpočet zůstává
     * k ruční kontrole.
     *
     * @param array<string,mixed> $inv
     */
    public static function applies(array $inv): bool
    {
        if ((string) ($inv['invoice_type'] ?? 'invoice') !== 'invoice') {
            return false;
        }
        $items = self::rows($inv);
        if ($items === []) {
            return false;
        }
        foreach ($items as $row) {
            if ($row['vat'] <= self::CENT) {
                return false;
            }
        }
        return true;
    }

    /**
     * Spáruje odpočty záloh ze souboru se zálohami odběratele a při úplné shodě je na konceptu
     * `$invoiceId` načerpá. Volá se po přepočtu konceptu, dokud jsou na něm jen řádky plnění.
     *
     * @param array<string,mixed> $inv
     * @return array{paired:bool, issue:bool, notes:list<string>, warnings:list<string>,
     *               proforma_ids:list<int>, drawn_gross:float}
     */
    public function pair(int $supplierId, int $invoiceId, array $inv, float $supplyGross): array
    {
        $rows = self::rows($inv);
        $key = trim((string) ($inv['pairing_key'] ?? ''));
        $vsKey = $key !== '' ? VariableSymbolNormalizer::matchKey($key) : '';
        $client = $this->invoiceRow($supplierId, $invoiceId);
        $result = ['paired' => false, 'issue' => false, 'notes' => [], 'warnings' => [], 'proforma_ids' => [], 'drawn_gross' => 0.0];
        if ($client === null) {
            return $result;
        }
        $clientId = (int) $client['client_id'];
        $this->currency = (string) ($client['currency'] ?? 'CZK');
        $missing = sprintf(
            'chybí zálohová faktura nebo daňový doklad k přijaté platbě%s',
            $key !== '' ? sprintf(' s VS %s', $key) : '',
        );

        $sourceNumbers = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => (string) ($r['source_document_number'] ?? ''),
            $rows,
        ), static fn (string $v): bool => $v !== '')));
        if ($vsKey === '' && $sourceNumbers === []) {
            // Bez klíče se nepáruje; doklad zůstane konceptem s obecnou hláškou o odpočtu
            // zdaněné zálohy ({@see ImportedIssuedDocumentPolicy::assess()}).
            $result['notes'][] = 'Soubor nenese párovací klíč záloh (číslo zákazníka v textu dokladu, párový symbol '
                . 'ani odkaz na zálohu), zálohy jsme proto automaticky neodečítali.';
            return $result;
        }

        $proformas = $this->proformas($supplierId, $clientId, (int) $client['currency_id'], $vsKey, $sourceNumbers);
        if ($proformas === []) {
            $others = $vsKey !== '' ? $this->vsDrawdown->otherClients($supplierId, $clientId, $vsKey) : [];
            $lines = array_map(fn (array $row): string => $this->rowLine($row, $missing), $rows);
            if ($others !== []) {
                $lines[] = sprintf(
                    'Zálohy s VS %s jsou v MyÚčtu na kartě jiného odběratele (%s), čerpat zálohu jiného odběratele nejde. '
                        . 'Sloučte karty odběratele, nebo fakturu převeďte na správnou kartu.',
                    $key,
                    implode(', ', array_map(static fn (array $o): string => sprintf('„%s" #%d', $o['client_name'], $o['client_id']), $others)),
                );
            }
            $result['warnings'][] = $this->summary(count($rows), $lines);
            return $result;
        }

        $candidates = [];
        foreach ($this->drawdown->candidates($supplierId, $invoiceId) as $c) {
            $candidates[(int) $c['id']] = $c;
        }
        $payments = $this->payments($supplierId, array_keys($proformas));

        // 1) Kandidátní úhrady každého řádku (částka + den), s důvodem, proč případně nejdou.
        $options = [];
        $reasons = [];
        foreach ($rows as $i => $row) {
            [$options[$i], $reasons[$i]] = $this->rowOptions($row, $payments, $proformas, $candidates, $missing);
        }

        // 2) Jednoznačné přiřazení 1:1.
        $assigned = self::assign($options);
        foreach ($rows as $i => $row) {
            if (!isset($assigned[$i]) && $reasons[$i] === null) {
                $reasons[$i] = 'odpovídá jí víc úhrad záloh se stejnou částkou a dnem, nejde rozhodnout, kterou odečíst';
            }
        }

        // 3) Řádky jedné zálohy musí dát dohromady celý její nevyčerpaný zbytek.
        $byProforma = [];
        foreach ($assigned as $i => $paymentId) {
            $pid = (int) $payments[$paymentId]['proforma_id'];
            $byProforma[$pid][] = $i;
        }
        foreach ($byProforma as $pid => $indexes) {
            $matched = round(array_sum(array_map(static fn (int $i): float => $rows[$i]['gross'], $indexes)), 2);
            $available = round((float) ($candidates[$pid]['available'] ?? 0.0), 2);
            if (abs($matched - $available) > self::AMOUNT_TOLERANCE * max(1, count($indexes))) {
                foreach ($indexes as $i) {
                    $reasons[$i] = sprintf(
                        'patří k záloze %s, ze které soubor odečítá celkem %s, ale k čerpání z ní zbývá %s '
                            . '(čerpá se vždy celý zbytek zálohy podle daňových dokladů k platbě)',
                        $proformas[$pid]['label'],
                        self::money($matched),
                        self::money($available),
                    );
                }
            }
        }

        $unmatched = [];
        foreach ($rows as $i => $row) {
            if ($reasons[$i] !== null) {
                $unmatched[] = $this->rowLine($row, $reasons[$i]);
            }
        }
        if ($unmatched !== []) {
            $result['warnings'][] = $this->summary(count($rows), $unmatched);
            return $result;
        }

        $proformaIds = array_keys($byProforma);
        sort($proformaIds);
        $drawn = $this->drawdown->availableGross($supplierId, $invoiceId, $proformaIds);
        $fileGross = round(array_sum(array_column($rows, 'gross')), 2);
        if (abs($drawn - $fileGross) > self::AMOUNT_TOLERANCE * count($rows)) {
            $result['warnings'][] = $this->summary(count($rows), [sprintf(
                'Spárované zálohy mají k čerpání %s, soubor odečítá %s.',
                self::money($drawn),
                self::money($fileGross),
            )]);
            return $result;
        }

        $expected = round($supplyGross - $drawn, 2);
        $payable = self::payable($inv);
        if ($payable !== null && abs($expected - $payable) > self::PAYABLE_TOLERANCE) {
            $result['warnings'][] = $this->summary(count($rows), [sprintf(
                'Po odečtení spárovaných záloh by k úhradě zbylo %s, doklad ze souboru uvádí %s.',
                self::money($expected),
                self::money($payable),
            )]);
            return $result;
        }
        if (AdvanceOverpaymentPolicy::exceedsSupply($supplyGross, $drawn, self::AMOUNT_TOLERANCE)
            && !$this->vsDrawdown->refundAllowed($supplierId)) {
            $result['warnings'][] = $this->summary(count($rows), [sprintf(
                'Zálohy převyšují plnění faktury o %s, doklad je vyúčtování s přeplatkem k vrácení. Firma vystavování '
                    . 'vyúčtování s přeplatkem nemá povolené (Nastavení firmy, přeplatek záloh k vrácení). Povolte ho, '
                    . 'nebo vyúčtujte přeplatek jinak.',
                self::money(round($drawn - $supplyGross, 2)),
            )]);
            return $result;
        }

        try {
            $this->drawdown->applyFull($supplierId, $invoiceId, $proformaIds);
        } catch (\DomainException|\InvalidArgumentException|\RuntimeException $e) {
            // Čerpání je jedna transakce; uvnitř cizí transakce (dávkový import v testu)
            // se ale nevrací samo, proto se po chybě koncept vyčistí odebráním čerpání.
            try {
                $this->drawdown->remove($supplierId, $invoiceId, null);
            } catch (\Throwable) {
            }
            $result['warnings'][] = $this->summary(count($rows), [
                'Zálohy se spárovaly, ale čerpání se nepodařilo: ' . $e->getMessage(),
            ]);
            return $result;
        }

        $result['paired'] = true;
        $result['issue'] = self::ISSUE_WHEN_FULLY_PAIRED;
        $result['proforma_ids'] = $proformaIds;
        $result['drawn_gross'] = $drawn;
        $labels = array_map(static fn (int $pid): string => $proformas[$pid]['label'], $proformaIds);
        $result['notes'][] = sprintf(
            'Odpočty záloh ze souboru (%d) jsme spárovali s úhradami záloh %s a odečetli je podle daňových dokladů '
                . 'k platbě, celkem %s%s.',
            count($rows),
            implode(', ', $labels),
            self::money($drawn),
            $key !== '' ? sprintf(' (párovací klíč „%s")', $key) : '',
        );
        if (!self::ISSUE_WHEN_FULLY_PAIRED) {
            $result['notes'][] = 'Doklad jsme podle nastavení importu ponechali jako koncept, zkontrolujte ho a vystavte.';
        }
        return $result;
    }

    /**
     * Odpočty záloh ze souboru.
     *
     * @param array<string,mixed> $inv
     * @return list<array{gross:float, vat:float, paid_on:?string, note:?string, source_document_number:?string}>
     */
    private static function rows(array $inv): array
    {
        $out = [];
        foreach ((array) ($inv['advance_items'] ?? []) as $row) {
            if (!is_array($row) || (float) ($row['gross'] ?? 0) <= self::CENT) {
                continue;
            }
            $out[] = [
                'gross' => round((float) $row['gross'], 2),
                'vat' => abs((float) ($row['vat'] ?? 0)),
                'paid_on' => isset($row['paid_on']) && is_string($row['paid_on']) && $row['paid_on'] !== '' ? $row['paid_on'] : null,
                'note' => isset($row['note']) ? (string) $row['note'] : null,
                'source_document_number' => isset($row['source_document_number']) && $row['source_document_number'] !== ''
                    ? (string) $row['source_document_number'] : null,
            ];
        }
        return $out;
    }

    /** @return ?array{client_id:int|string, currency_id:int|string, currency:?string} */
    private function invoiceRow(int $supplierId, int $invoiceId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.client_id, i.currency_id, c.code AS currency
               FROM invoices i LEFT JOIN currencies c ON c.id = i.currency_id
              WHERE i.id = ? AND i.supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Vystavené zálohy odběratele pod párovacím klíčem nebo s číslem uvedeným v souboru.
     *
     * @param list<string> $sourceNumbers
     * @return array<int, array{label:string}>
     */
    private function proformas(int $supplierId, int $clientId, int $currencyId, string $vsKey, array $sourceNumbers): array
    {
        $conds = [];
        $params = [$supplierId, $clientId, $currencyId];
        if ($vsKey !== '') {
            $conds[] = 'COALESCE(p.payment_variable_symbol_match_key, p.varsymbol_match_key) = ?';
            $params[] = $vsKey;
            // Záloha s jiným VS, na kterou ale přišla platba pod párovacím klíčem.
            $conds[] = "EXISTS (SELECT 1 FROM invoice_payments ip
                                 WHERE ip.supplier_id = p.supplier_id AND ip.invoice_id = p.id
                                   AND TRIM(LEADING '0' FROM REGEXP_REPLACE(COALESCE(ip.variable_symbol, ''), '[^0-9]', '')) = ?)";
            $params[] = $vsKey;
        }
        if ($sourceNumbers !== []) {
            $conds[] = 'p.varsymbol IN (' . implode(',', array_fill(0, count($sourceNumbers), '?')) . ')';
            array_push($params, ...$sourceNumbers);
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.id, p.varsymbol FROM invoices p
              WHERE p.supplier_id = ? AND p.client_id = ? AND p.currency_id = ?
                AND p.invoice_type = 'proforma' AND p.status NOT IN ('draft', 'cancelled')
                AND (" . implode(' OR ', $conds) . ')
              ORDER BY p.issue_date, p.id
              LIMIT 500'
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = ['label' => (string) ($row['varsymbol'] ?? '') !== '' ? (string) $row['varsymbol'] : '#' . $row['id']];
        }
        return $out;
    }

    /**
     * Úhrady záloh s vazbou na živý daňový doklad k platbě (přímou, nebo DDKP téže zálohy
     * ke dni úhrady na stejnou částku).
     *
     * @param list<int> $proformaIds
     * @return array<int, array{proforma_id:int, paid_on:string, amount:float, has_tax_document:bool}>
     */
    private function payments(int $supplierId, array $proformaIds): array
    {
        if ($proformaIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $proformaIds));
        $stmt = $this->db->pdo()->prepare(
            "SELECT ip.id, ip.invoice_id, ip.paid_on, ip.amount,
                    (EXISTS (SELECT 1 FROM invoices td
                              WHERE td.id = ip.tax_document_invoice_id AND td.supplier_id = ip.supplier_id
                                AND td.invoice_type = 'tax_document' AND td.status NOT IN ('draft', 'cancelled'))
                     OR EXISTS (SELECT 1 FROM invoices td
                                 WHERE td.supplier_id = ip.supplier_id AND td.parent_invoice_id = ip.invoice_id
                                   AND td.invoice_type = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')
                                   AND td.tax_date = ip.paid_on AND ABS(td.total_with_vat - ip.amount) <= 0.01)) AS has_td
               FROM invoice_payments ip
              WHERE ip.supplier_id = ? AND ip.invoice_id IN ({$in}) AND ip.amount > 0
              ORDER BY ip.paid_on, ip.id"
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = [
                'proforma_id' => (int) $row['invoice_id'],
                'paid_on' => (string) $row['paid_on'],
                'amount' => round((float) $row['amount'], 2),
                'has_tax_document' => (int) $row['has_td'] === 1,
            ];
        }
        return $out;
    }

    /**
     * Úhrady, na které řádek ze souboru může připadnout, a důvod, když žádná nevyhovuje.
     *
     * @param array{gross:float, paid_on:?string, source_document_number:?string} $row
     * @param array<int, array{proforma_id:int, paid_on:string, amount:float, has_tax_document:bool}> $payments
     * @param array<int, array{label:string}> $proformas
     * @param array<int, array<string,mixed>> $candidates
     * @return array{0:list<int>, 1:?string}
     */
    private function rowOptions(array $row, array $payments, array $proformas, array $candidates, string $missing): array
    {
        $byAmount = [];
        foreach ($payments as $id => $p) {
            if ($row['source_document_number'] !== null && $proformas[$p['proforma_id']]['label'] !== $row['source_document_number']) {
                continue;
            }
            if (abs($p['amount'] - $row['gross']) <= self::AMOUNT_TOLERANCE) {
                $byAmount[$id] = $p;
            }
        }
        if ($byAmount === []) {
            return [[], $row['source_document_number'] !== null
                ? sprintf('u zálohy %s není přijatá úhrada na tuto částku', $row['source_document_number'])
                : $missing];
        }

        if ($row['paid_on'] !== null) {
            $sameDay = array_filter($byAmount, static fn (array $p): bool => $p['paid_on'] === $row['paid_on']);
            if ($sameDay === []) {
                $near = array_filter($byAmount, static fn (array $p): bool => abs(self::days($p['paid_on'], (string) $row['paid_on'])) <= self::DATE_WINDOW_DAYS);
                if (count($near) !== 1) {
                    return [[], $near === []
                        ? $missing
                        : sprintf('úhrad zálohy na tuto částku je v okolí ±%d dnů víc a žádná není přesně z tohoto dne', self::DATE_WINDOW_DAYS)];
                }
                $sameDay = $near;
            }
            $byAmount = $sameDay;
        }

        $usable = [];
        $reason = null;
        foreach ($byAmount as $id => $p) {
            if (!$p['has_tax_document']) {
                $reason = sprintf('k úhradě zálohy %s chybí daňový doklad k přijaté platbě', $proformas[$p['proforma_id']]['label']);
                continue;
            }
            $candidate = $candidates[$p['proforma_id']] ?? null;
            if ($candidate === null || (float) $candidate['available'] <= self::AMOUNT_TOLERANCE) {
                $reason = sprintf('záloha %s je už vyčerpaná jinou fakturou', $proformas[$p['proforma_id']]['label']);
                continue;
            }
            if (empty($candidate['receipt_posted'])) {
                $reason = sprintf('úhrada zálohy %s není zaúčtovaná bankou ani pokladnou', $proformas[$p['proforma_id']]['label']);
                continue;
            }
            $usable[] = (int) $id;
        }
        return [$usable, $usable === [] ? $reason : null];
    }

    /**
     * Přiřazení řádků k úhradám 1:1: nejdřív řádky s jedinou možností, opakovaně; zbylé
     * řádky se stejnými možnostmi (týž den, táž částka u několika záloh) se rozdělí, jen
     * když je možností právě tolik co řádků.
     *
     * @param array<int, list<int>> $options
     * @return array<int,int> index řádku => id úhrady
     */
    private static function assign(array $options): array
    {
        $assigned = [];
        $taken = [];
        do {
            $progress = false;
            foreach ($options as $i => $opts) {
                if (isset($assigned[$i])) {
                    continue;
                }
                $free = array_values(array_filter($opts, static fn (int $id): bool => !isset($taken[$id])));
                if (count($free) === 1) {
                    $assigned[$i] = $free[0];
                    $taken[$free[0]] = true;
                    $progress = true;
                }
            }
        } while ($progress);

        $groups = [];
        foreach ($options as $i => $opts) {
            if (isset($assigned[$i]) || $opts === []) {
                continue;
            }
            $free = array_values(array_filter($opts, static fn (int $id): bool => !isset($taken[$id])));
            sort($free);
            if ($free !== []) {
                $groups[implode(',', $free)][] = $i;
            }
        }
        foreach ($groups as $ids => $indexes) {
            $free = array_map('intval', explode(',', (string) $ids));
            if (count($free) === count($indexes)) {
                foreach ($indexes as $n => $i) {
                    $assigned[$i] = $free[$n];
                }
            }
        }
        return $assigned;
    }

    /** @param list<string> $lines */
    private function summary(int $rowCount, array $lines): string
    {
        return sprintf(
            'Odpočty záloh ze souboru (%d) jsme se zálohami v MyÚčtu nespárovali všechny, doklad zůstal konceptem '
                . 'a zálohy se z něj zatím neodečetly. %s Chybějící doklady vystavte a pak na faktuře použijte '
                . '„Odečíst zálohu", případně hromadně v seznamu faktur „Odečíst zálohy podle VS".',
            $rowCount,
            implode(' ', $lines),
        );
    }

    /** Řádek rozpisu: „Platba z 15. 5. 2026 ve výši 1 000,00 Kč: důvod." */
    private function rowLine(array $row, string $reason): string
    {
        $amount = self::money((float) $row['gross']) . ' ' . ($this->currency === 'CZK' ? 'Kč' : $this->currency);
        $date = $row['paid_on'] !== null ? date('j. n. Y', (int) strtotime((string) $row['paid_on'])) : null;
        return sprintf(
            '%s ve výši %s: %s.',
            $date !== null ? 'Platba z ' . $date : 'Platba',
            $amount,
            $reason,
        );
    }

    /** @param array<string,mixed> $inv */
    private static function payable(array $inv): ?float
    {
        $value = $inv['monetary']['payable'] ?? null;
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }

    private static function days(string $a, string $b): int
    {
        return (int) round(((int) strtotime($a . ' 00:00:00 UTC') - (int) strtotime($b . ' 00:00:00 UTC')) / 86400);
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}
