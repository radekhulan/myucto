<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AdvanceDeductionRepository;
use MyInvoice\Repository\OtherItemRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use MyInvoice\Service\Accounting\Card\CardSettlementService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Import\ImportedPaidPurchase;
use MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\PurchaseInvoice\TakenOverPurchaseAdvance;
use MyInvoice\Service\Vat\VatStatusService;
use MyInvoice\Support\Sql\LinkedManualSettlementSql;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Úhrady přijatých dokladů a ostatních pohledávek a závazků v balíčku podkladů (#356): sloupce
 * „Úhrada" a „Doložení úhrady" soupisky a řádky listu „Úhrady".
 *
 * Částky i řádky mají jediný zdroj: součet {@see PurchaseSettledExpr::settled()} a výčet
 * {@see PurchaseInvoiceRepository::settlementRowsFor()}, stejné jako účetní doklad PDF. Údaje
 * pohybu, pokladního dokladu a dohody se k řádkům jen dočtou, nic se z nich nedopočítává.
 * Ostatní položky mají výčet {@see OtherItemRepository::paymentRowsFor()} a stav
 * {@see OtherItemRepository::paymentStatesFor()}: řádky jako PDF, rozsah úhrady jako jejich agenda.
 * Všechno se čte po dávkách, počet dotazů nezávisí na počtu dokladů v dávce.
 *
 * Od PDF se list záměrně liší: daňový doklad k platbě ukazuje úhrady zálohové faktury (PDF řádek
 * „Uhrazeno zálohou"), dobropis započtený i vrácený ukazuje oba řádky, haléřový zbytek po
 * zálohách nemá řádek „Označeno jako uhrazené bez úhrady" a u pohybu z výpisu jiné firmy
 * chybí jeho údaje.
 */
final class JournalDocumentPaymentsService
{
    public const EVIDENCE_ATTACHED = 'Přiložený doklad';
    public const EVIDENCE_SUMMARY = 'Souhrn z evidované úhrady';
    public const EVIDENCE_MISSING = 'Chybí podklad';
    public const DENIED = 'bez oprávnění';
    /** Stavy úhrady ostatní položky od nejhoršího; řádek s více položkami ukáže první z nich. */
    public const ITEM_STATES = ['Neuhrazeno', 'Uhrazeno částečně', 'Přeplaceno', 'Uhrazeno', 'Stornováno'];
    public const MOVEMENT_UNAVAILABLE = 'pohyb nedostupný';

    private const CHUNK = 500;
    /** Závazek k dodavateli (alias účtu `ca`). Daň, zúčtování se státem a dohadné položky jím nejsou. */
    private const PAYABLE_ACCOUNT = "(ca.account_type = 'liability' AND (ca.account_code LIKE '3%' OR ca.account_code LIKE '47%') AND ca.account_code NOT LIKE '34%' AND ca.account_code NOT LIKE '38%')";
    /** Kurz platby zálohy (i s přirážkou banky) se od kurzu faktury liší nejvýš o čtvrtinu. */
    private const PAYMENT_RATE_DEVIATION = 0.25;
    /** Menší součet úhrad se bere jako nula, stejně jako v PurchaseSettledExpr::paidAmount(). */
    private const ZERO = 0.005;

    /** Kolik oprav za sebou se od čerpání přes opravný doklad sleduje k původní záloze. */
    private const int CORRECTION_DEPTH = 5;

    /** Faktura, kterou opravný doklad `n` opravuje: vazba dobropisu, jinak nejstarší zápočet. */
    private const string CORRECTED_SQL = "COALESCE(IF(n.document_kind = 'credit_note', n.parent_purchase_invoice_id, NULL),
        (SELECT MIN(o.invoice_id) FROM credit_note_offsets o WHERE o.supplier_id = n.supplier_id AND o.doc_type = 'purchase_invoice' AND o.credit_note_id = n.id))";

    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseInvoiceRepository $purchaseInvoices,
        private readonly AdvanceDeductionRepository $advanceDeductions,
        private readonly OtherItemRepository $otherItems,
        private readonly JournalDocumentPaymentFiles $files,
    ) {}

    /**
     * @param list<array<string,mixed>> $documents řádky soupisky ({@see JournalDocumentListService::build()})
     * @param array<string,mixed> $access přístupy ({@see JournalDocumentPackageService::accessFromRequest()})
     * @param string $company název firmy balíčku (strana zápočtové dohody)
     * @return array{columns:list<array{payment:string, evidence:string}>, rows:list<array<string,mixed>>}
     *         sloupce ve stejném pořadí jako $documents; řádky listu v pořadí dokladů. Řádek nese i `source`
     *         (kanál a ID zdroje úhrady, null = zdroj není nebo je nedostupný) a `document_kind` s `document_id` hrazeného dokladu
     */
    public function build(int $supplierId, array $documents, array $access, string $company): array
    {
        // Součty a řádky úhrad čtou různé dotazy; ze společného snímku si neodporují, ani když se
        // mezitím spáruje platba. Sešit se skládá až po jeho ukončení.
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        }
        try {
            return $this->read($supplierId, $documents, $access, $company);
        } finally {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $documents
     * @param array<string,mixed> $access
     * @return array{columns:list<array{payment:string, evidence:string}>, rows:list<array<string,mixed>>}
     */
    private function read(int $supplierId, array $documents, array $access, string $company): array
    {
        $allowed = (bool) ($access['purchase_invoices'] ?? false);
        $ids = [];
        foreach ($documents as $doc) {
            if ($allowed && $doc['doc_kind'] === 'purchase_invoice') {
                $ids[] = (int) $doc['doc_id'];
            }
        }
        $ids = array_values(array_unique($ids));
        $states = $this->finals($supplierId, $ids);
        $sources = [];
        foreach ($states as $id => $s) {
            $sources[$id] = array_fill_keys(array_keys($s['pairs']), true);
            if ($s['parent_id'] !== null) {
                $sources[$id][$s['parent_id']] = true;
            }
        }
        $advanceIds = array_keys(array_replace([], ...array_values($sources)));
        $advances = $this->states($supplierId, $advanceIds);
        $settlements = $this->purchaseInvoices->settlementRowsFor([...$ids, ...$advanceIds], $supplierId);
        foreach ($advances as $id => $advance) {
            $refunds = array_filter($settlements[$id] ?? [], static fn (array $r): bool => $r['channel'] !== 'credit_note_applied' && $r['amount'] < 0.0);
            $advances[$id]['paid_out'] = $advance['s'] - array_sum(array_column($refunds, 'amount'));
        }
        $draws = $this->draws($supplierId, $advances);
        foreach ($this->payableAboveDocument($supplierId, $states, $advances, $settlements, $draws) as $id) {
            $states[$id]['unverified'] = true;
        }
        $taxDocuments = $this->taxDocumentTotals($supplierId, $advanceIds);
        $needs = $this->advanceNeeds($supplierId, $advances, $states, $draws, $taxDocuments);
        $itemsAllowed = (bool) ($access['other_items'] ?? false);
        $itemIds = $itemsAllowed ? array_values(array_unique(array_merge([], ...array_map(
            static fn (array $d): array => $d['doc_kind'] === 'other_item' ? [(int) $d['doc_id']] : array_keys($d['origin_items'] ?? []), $documents)))) : [];
        $items = $this->otherItems->paymentStatesFor($itemIds, $supplierId);
        $itemRows = $this->otherItems->paymentRowsFor($itemIds, $supplierId);
        $details = $this->details($supplierId, [...array_values($settlements), ...array_values($itemRows)], $access, $company);

        // Zápis platby bez vazby na pohyb (převod, zrušené zaúčtování) je v soupisce samostatný zápis.
        $entrySources = $this->files->entrySources($supplierId, array_values(array_map(static fn (array $d): int => (int) $d['doc_id'],
            array_filter($documents, static fn (array $d): bool => $d['doc_kind'] === 'entry'))));

        $columns = [];
        $rows = [];
        foreach ($documents as $i => $doc) {
            if (JournalDocumentPaymentFiles::rightForSource($doc['doc_kind'] === 'entry' ? $entrySources[(int) $doc['doc_id']] ?? '' : (string) $doc['doc_kind']) !== null) {
                $columns[] = ['payment' => 'Doklad je sám platbou', 'evidence' => ''];
                continue;
            }
            $head = ['index' => $i + 1, 'our_no' => (string) ($doc['our_no'] ?? ''), 'document_kind' => $doc['doc_kind']];
            if ($doc['doc_kind'] === 'other_item') {
                $id = (int) $doc['doc_id'];
                $item = $items[$id] ?? null;
                $columns[] = match (true) {
                    !$itemsAllowed => ['payment' => self::DENIED, 'evidence' => self::DENIED],
                    $item === null => ['payment' => 'Doklad už není v evidenci', 'evidence' => ''],
                    default        => array_diff_key(self::evaluateItem($item), ['state' => true]),
                };
                if ($item !== null) {
                    array_push($rows, ...$this->itemLines($head, $id, $item, $itemRows[$id] ?? [], $details));
                }
                continue;
            }
            if (($doc['origin_items'] ?? []) !== []) {
                $columns[] = $itemsAllowed ? self::evaluateOrigins($doc['origin_items'], $items) : ['payment' => self::DENIED, 'evidence' => self::DENIED];
                foreach (array_intersect_key($items, $doc['origin_items']) as $id => $item) {
                    foreach ($this->itemLines(['document_kind' => 'other_item'] + $head, $id, $item, $itemRows[$id] ?? [], $details) as $line) {
                        array_unshift($line['notes'], 'položka ' . $item['number']);
                        $rows[] = $line;
                    }
                }
                continue;
            }
            if ($doc['doc_kind'] !== 'purchase_invoice') {
                $columns[] = ['payment' => '', 'evidence' => ''];
                continue;
            }
            if (!$allowed) {
                $columns[] = ['payment' => self::DENIED, 'evidence' => self::DENIED];
                continue;
            }
            $id = (int) $doc['doc_id'];
            $state = $states[$id] ?? null;
            if ($state === null) {
                $columns[] = ['payment' => 'Doklad už není v evidenci', 'evidence' => ''];
                continue;
            }
            $linked = array_intersect_key($advances, $sources[$id]);
            [$payment, $evidence, $unpaid] = self::evaluate($state, $linked, $draws, $taxDocuments, $needs);
            $columns[] = ['payment' => $payment, 'evidence' => $evidence];

            $raw = $settlements[$id] ?? [];
            $applied = array_filter($raw, static fn (array $r): bool => $r['channel'] === 'credit_note_applied');
            $own = array_filter($raw, static fn (array $r): bool => $r['channel'] !== 'credit_note_applied');
            // Zápočet dobropisu na fakturu součet úhrad dobropisu nezvedá, proto jde až za řádky
            // srovnané se součtem; uvnitř by vyrobil falešný „Nevysvětlený rozdíl".
            $listed = [
                ...AccountingDocumentService::paymentRows(array_values(self::coded($own)), $unpaid ? $state['atp'] : $state['s'], false, $unpaid),
                ...AccountingDocumentService::paymentRows(array_values(self::coded($applied)), -$state['z'], false, true),
            ];
            foreach ($listed as $r) {
                $currency = ($r['code'] ?? null) === 'credit_note_applied' ? ($state['offset_currency'] ?? $state['currency']) : $state['currency'];
                $rows[] = $head + ['document_id' => $id, 'amount' => $r['amount'], 'advance_amount' => null, 'currency' => $currency]
                    + $this->line($r, $details, $state);
            }
            foreach ($linked as $advanceId => $advance) {
                foreach (AccountingDocumentService::paymentRows(
                    array_values(self::coded(array_filter($settlements[$advanceId] ?? [], static fn (array $r): bool => $r['channel'] !== 'credit_note_applied'))),
                    $advance['s'], false, false,
                ) as $r) {
                    $line = $this->line($r, $details, $advance);
                    array_unshift($line['notes'], (self::isCorrection($advance) ? 'úhrada opravného dokladu ' : 'úhrada zálohy ') . $advance['number'] . ' (celá)');
                    $rows[] = $head + ['document_id' => $advanceId, 'amount' => null, 'advance_amount' => $r['amount'], 'currency' => $advance['currency']] + $line;
                }
            }
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * Řádky listu Úhrady jedné ostatní položky.
     *
     * @param array<string,mixed> $head
     * @param array<string,mixed> $item
     * @param list<array<string,mixed>> $payments
     * @param array<string,mixed> $details
     * @return list<array<string,mixed>>
     */
    private function itemLines(array $head, int $id, array $item, array $payments, array $details): array
    {
        $out = [];
        foreach ($payments as $r) {
            $line = $this->line(['code' => $r['channel'], 'channel' => AccountingDocumentService::OTHER_ITEM_CHANNELS[$r['channel']]] + $r, $details,
                $item + ['import_coverage' => false]);
            if ($r['interest'] + $r['fee'] > 0.0) {
                array_unshift($line['notes'], 'navíc úrok a poplatky ' . self::money($r['interest'] + $r['fee'], $item['currency']));
            }
            $out[] = $head + ['document_id' => $id, 'amount' => $r['amount'], 'advance_amount' => null, 'currency' => $item['currency']] + $line;
        }
        return $out;
    }

    /**
     * Doplní řádkům soupisky, které nejsou dokladem s vlastní úhradou, ostatní položky založené ze zůstatku
     * jejich zápisů (`origin_items`: položka → odpovídá její předpis celému zápisu?). Jeden zápis může být
     * ve více řádcích a jeden řádek mít víc zápisů i položek.
     *
     * @param list<array<string,mixed>> $documents řádky soupisky
     * @return list<array<string,mixed>>
     */
    public function withOriginItems(int $supplierId, array $documents): array
    {
        $candidates = array_filter($documents, static fn (array $d): bool => !in_array($d['doc_kind'], ['purchase_invoice', 'other_item'], true));
        $origins = $this->otherItems->originItemsOf(array_merge([], ...array_values(array_column($candidates, 'entry_ids'))), $supplierId);
        // Řádek, který je sám platbou (třeba přijatá půjčka zapsaná z výpisu), úhradu nemá.
        $entrySources = $origins !== [] ? $this->files->entrySources($supplierId, array_map(static fn (array $d): int => (int) $d['doc_id'],
            array_values(array_filter($candidates, static fn (array $d): bool => $d['doc_kind'] === 'entry')))) : [];
        foreach ($origins !== [] ? $candidates : [] as $i => $doc) {
            if (JournalDocumentPaymentFiles::rightForSource($doc['doc_kind'] === 'entry' ? $entrySources[(int) $doc['doc_id']] ?? '' : (string) $doc['doc_kind']) !== null) {
                continue;
            }
            foreach ($documents[$i]['entry_ids'] as $entryId) {
                foreach ($origins[$entryId] ?? [] as $item => $whole) {
                    $documents[$i]['origin_items'][$item] = $whole && count($documents[$i]['entry_ids']) === 1;
                }
            }
        }
        return $documents;
    }

    /**
     * Sloupce řádku zápisu, ze kterého jsou ostatní položky: stav platí pro ně, ne pro zápis. U více položek
     * rozhoduje ta v nejhorším stavu ({@see ITEM_STATES}), částky se nesčítají.
     *
     * @param array<int,bool> $origins položka → odpovídá její předpis celému zápisu?
     * @param array<int,array<string,mixed>> $items stavy položek
     * @return array{payment:string, evidence:string}
     */
    private static function evaluateOrigins(array $origins, array $items): array
    {
        $found = array_intersect_key($items, $origins);
        if ($found === []) {
            return ['payment' => '', 'evidence' => ''];
        }
        $states = array_map(self::evaluateItem(...), $found);
        uasort($states, static fn (array $a, array $b): int => array_search($a['state'], self::ITEM_STATES, true) <=> array_search($b['state'], self::ITEM_STATES, true));
        $worst = array_key_first($states);
        $label = 'položka ' . $found[$worst]['number'];
        return ['payment' => match (true) {
            count($found) > 1 => 'Ostatní položky ze zápisu: ' . count($found) . ', nejhorší stav: ' . $states[$worst]['state'] . ' (' . $label . '); platí pro položky, ne pro celý zápis',
            $origins[$worst]  => $states[$worst]['payment'] . ' (' . $label . ')',
            default           => $states[$worst]['payment'] . ' (' . $label . ' na ' . self::money($found[$worst]['amount'], $found[$worst]['currency']) . ', ne celý zápis)',
        }, 'evidence' => $states[$worst]['evidence']];
    }

    /**
     * Rozsah úhrady ostatní položky. Uhrazená je tehdy, když ji za uhrazenou má agenda, tedy i s úrokem
     * a poplatkem splátek; účetní doklad PDF ukazuje jen jistinu, proto text zbytek pojmenuje.
     *
     * @param array<string,mixed> $item stav položky ({@see OtherItemRepository::paymentStatesFor()})
     * @return array{payment:string, evidence:string, state:string} `state` = hodnota z {@see ITEM_STATES}
     */
    private static function evaluateItem(array $item): array
    {
        if (in_array($item['status'], ['reversed', 'cancelled'], true)) {
            return ['payment' => 'Stornováno', 'evidence' => '', 'state' => 'Stornováno'];
        }
        if (!$item['open']) {
            $state = $item['remaining'] < 0.0 ? 'Přeplaceno' : 'Uhrazeno';
            return ['payment' => $state, 'evidence' => self::EVIDENCE_SUMMARY, 'state' => $state];
        }
        $charges = $item['charges_remaining'] > 0.0 ? 'nezaplacený úrok nebo poplatek ' . self::money($item['charges_remaining'], $item['currency']) : null;
        $unpaid = $item['paid'] <= 0.0 && $item['charges_paid'] <= 0.0;
        return ['payment' => match (true) {
            $unpaid                   => 'Neuhrazeno',
            $item['remaining'] <= 0.0 => 'Uhrazeno částečně (jistina uhrazená celá, ' . $charges . ')',
            $charges !== null         => 'Uhrazeno částečně (jistina ' . self::ratio($item['paid'], $item['amount'], $item['currency']) . ', ' . $charges . ')',
            default                   => 'Uhrazeno částečně (' . self::ratio($item['paid'], $item['amount'], $item['currency']) . ')',
        }, 'evidence' => self::EVIDENCE_MISSING, 'state' => $unpaid ? 'Neuhrazeno' : 'Uhrazeno částečně'];
    }

    /**
     * Rozsah úhrady, její doložení a příznak „uhrazeno bez úhrady" (řádek s celou částkou).
     * První shoda vyhrává. S = evidované úhrady, Z = zápočet dobropisu na fakturu, A = zálohy
     * (hlavička a odpočtové řádky), R = zbytek; `amount_to_pay` je už po zálohách, proto se A
     * od R neodečítá.
     *
     * @param array<string,mixed> $d stav dokladu ({@see states()})
     * @param array<int,array<string,mixed>> $advances stavy záloh, které doklad vyúčtovává, u DDKP jeho zálohová faktura
     * @param array<int,array<int,array{drawn:float, linked:float, vat:?float}>> $draws záloha → konečná faktura → čerpání
     * @param array<int,array{total:float, vat:float}> $taxDocuments záloha → součet živých DDKP
     * @param array<int,array{least:float, single:float, known:bool}> $needs záloha → čerpání všemi fakturami ({@see advanceNeeds()})
     * @return array{0:string, 1:string, 2:bool}
     */
    private static function evaluate(array $d, array $advances, array $draws, array $taxDocuments, array $needs): array
    {
        ['s' => $s, 'z' => $z, 'a' => $a, 'atp' => $atp, 'r' => $r] = $d;
        $none = static fn (float $v): bool => abs($v) < self::ZERO;
        $sign = round($atp + $a, 2) <=> 0.0 ?: ($d['kind'] === 'credit_note' ? -1 : 1);
        $refund = $sign < 0;
        $open = round($sign * $r * $d['rate'], 4);
        $settledExactly = abs($open) <= FxPaymentSettlement::AMOUNT_TOLERANCE;
        $paid = $d['status'] === 'paid';

        if ($d['status'] === 'cancelled') {
            return ['Stornováno', '', false];
        }
        if ($d['unverified']) {
            // Detail převzaté faktury ve stejném stavu žádá o kontrolu částky k úhradě, kromě ruční částky a zálohy, kterou zápis neodečítá vůbec.
            return ['Odpočet zálohy zápis nedokládá; na faktuře uhrazeno ' . self::ratio($sign * $s, $sign * $atp, $d['currency']), self::EVIDENCE_MISSING, false];
        }
        $parent = $d['parent_id'] !== null ? ($advances[$d['parent_id']] ?? null) : null;
        if ($d['kind'] === 'tax_document' && $parent !== null && $none($s)) {
            if ($none($parent['s'])) {
                return [self::unpaidAdvance($parent['status'] === 'paid'), self::EVIDENCE_MISSING, false];
            }
            return self::exceeds($taxDocuments[$d['parent_id']]['total'] ?? 0.0, $parent)
                ? ['Záloha uhrazena zčásti', self::EVIDENCE_MISSING, false]
                : ['Uhrazeno zálohou', self::EVIDENCE_SUMMARY, false];
        }
        // Zápočet v jiné měně se se zbytkem dobropisu porovnává v korunách, jinak by i jeho zlomek platil za celé vyrovnání.
        $foreignOffset = $d['offset_currency'] !== null && $d['offset_currency'] !== $d['currency'];
        if (!$none($z) && ($foreignOffset || ($none($s) && $settledExactly))) {
            return ['Započteno na fakturu ' . $d['offset_number'], $foreignOffset && !self::foreignOffsetCovers($d) ? self::EVIDENCE_MISSING : self::EVIDENCE_SUMMARY, false];
        }
        if ($paid && $none($s) && $none($z) && !$none($atp) && ($none($a) || !$settledExactly)) {
            return ['Označeno jako uhrazené bez úhrady', self::EVIDENCE_MISSING, true];
        }
        $drawnBy = static fn (int $id): float => $draws[$id][$d['id']]['linked'] ?? 0.0;
        $drawn = array_sum(array_map($drawnBy, array_keys($advances)));
        // Čerpání zapsané převodem nebo v saldokontu, jen v korunách.
        $posted = array_filter($d['pairs'], static fn (array $p): bool => $p['source'] !== 'link');
        $postedCzk = array_sum(array_column($posted, 'czk'));
        ['rest' => $rest, 'limit' => $limit] = self::ledgerRest($d, $advances, $draws);
        // Odečtená záloha, u které čerpaná částka na faktuře není (každý program odpočet zapisuje jinak).
        $taken = array_filter($advances, static fn (int $id): bool => isset($posted[$id]) || (isset($d['pairs'][$id]) && $none($drawnBy($id))
            && ($rest > $limit || self::deductsUnknown($d, $id))), ARRAY_FILTER_USE_KEY);
        $covered = !$none($a) || $taken !== [];
        $unknownOnLedger = $rest - array_sum(array_map(static fn (array $adv): float => ($adv['atp'] + $adv['a']) * $adv['rate'], array_diff_key($taken, $posted))) > $limit;
        if ($covered || $unknownOnLedger) {
            // Úhrady zálohy musí krýt vše, co z ní faktury odečítají, a to, co odešlo, i každý odpočet zvlášť.
            // Není-li součet známý celý, musí být záloha zaplacená celá. Rozhodují jen údaje zálohy, proto má
            // u všech svých faktur stejný výsledek. Zálohu, ze které na fakturu nic nezbylo, faktura nečerpá.
            $draining = array_filter($advances, static fn (int $id): bool => isset($taken[$id]) || !$none($drawnBy($id)), ARRAY_FILTER_USE_KEY);
            // Opravný doklad vedený převodem nebo saldokontem jako záloha sám nic nezaplatil. Vlastní jen říká, kolik
            // z odpočtu vrátil, a doložení nese skutečná záloha; bez ní celá vratka peněz nebo zápočet. Doklad jiné
            // faktury, který nevede k její záloze ({@see drawnThroughCorrections()}), je odpočet s neznámou úhradou.
            $corrections = array_filter($draining, self::isCorrection(...));
            $real = array_diff_key($draining, $corrections);
            $own = array_intersect_key($corrections, $d['corrections']);
            $short = array_filter($real, static fn (array $adv, int $id): bool => self::exceeds($needs[$id]['least'], $adv)
                || self::exceeds($needs[$id]['single'], ['s' => $adv['paid_out']] + $adv) || (!$needs[$id]['known'] && !self::settledWhole($adv)), ARRAY_FILTER_USE_BOTH);
            $unproven = count($own) !== count($corrections) || ($real === []
                && array_filter($own, static fn (array $adv): bool => !self::settledWhole($adv) || ($none($adv['s']) && $none($adv['z']))) !== []);
            // Odečtená záloha, ke které evidence zálohovou fakturu nezná: podle částky na faktuře
            // a podle jejího zaúčtování. Dobropis může mít zálohu zápornou, proto se částka
            // na faktuře měří ve směru zálohy.
            $unknown = round(($a <=> 0.0) * ($a - $drawn) * $d['rate'] - $postedCzk, 4);
            if ($short !== [] || $unproven || $unknownOnLedger || $unknown > ($none($postedCzk) ? FxPaymentSettlement::AMOUNT_TOLERANCE : self::deductionTolerance($d, $a * $d['rate']))) {
                $withoutPayment = array_filter($short, static fn (array $adv): bool => $none($adv['s']));
                $text = match (true) {
                    // Částka zálohy bez vazby na zálohovou fakturu (zadaná ručně nebo převzatá
                    // jen částkou): zda je zaplacená, evidence neříká, proto se netvrdí ani „neuhrazena".
                    $short === [] => $real === [] ? 'Záloha bez vazby na zálohovou fakturu' : 'Část zálohy bez vazby na zálohovou fakturu',
                    count($withoutPayment) !== count($short) => 'Záloha uhrazena zčásti',
                    default => self::unpaidAdvance(array_filter($short, static fn (array $adv): bool => $adv['status'] !== 'paid' && $adv['kind'] !== 'tax_document') === []),
                };
                // Odpočty vyšší než faktura: na faktuře není co hradit, poměr by byl k záporné částce.
                $onInvoice = $sign * $atp < -self::ZERO ? '' : '; na faktuře uhrazeno ' . self::ratio($sign * $s, $sign * $atp, $d['currency']);
                return [$text . $onInvoice, self::EVIDENCE_MISSING, false];
            }
        }
        if (!$settledExactly && $open < 0) {
            return [$refund ? 'Vráceno navíc' : 'Přeplaceno', self::EVIDENCE_SUMMARY, false];
        }
        if ($paid && !$settledExactly) {
            return [$refund ? 'Vráceno s rozdílem' : 'Uhrazeno s rozdílem', self::EVIDENCE_MISSING, false];
        }
        if ($settledExactly && $none($s) && !$covered && $none($atp)) {
            return ['Bez částky k úhradě', '', false];
        }
        if ($settledExactly && (!$none($s) || $covered || $none($atp))) {
            return [$none($s) && $covered ? 'Uhrazeno zálohou' : ($refund ? 'Vráceno' : 'Uhrazeno'), self::EVIDENCE_SUMMARY, false];
        }
        if ($taken !== [] && $none($a) && !$refund) {
            // Kolik z převzaté zálohy na fakturu připadá, evidence nenese, proto jen doplatek.
            return ['Záloha uhrazena; na faktuře uhrazeno ' . self::ratio($sign * $s, $sign * $atp, $d['currency']), self::EVIDENCE_MISSING, false];
        }
        if (!$none($s) || !$none($z) || !$none($a)) {
            $x = $s + $a - $z;
            return [($refund ? 'Vráceno' : 'Uhrazeno') . ' částečně (' . self::ratio($sign * $x, $sign * ($x + $r), $d['currency']) . ')', self::EVIDENCE_MISSING, false];
        }
        return [$d['kind'] === 'tax_document' ? 'Úhrada není v evidenci' : ($refund ? 'Nevráceno' : 'Neuhrazeno'), self::EVIDENCE_MISSING, false];
    }

    /** Uplatňuje firma daň dokladu? Neplátci zůstává v částce ({@see \MyInvoice\Service\Accounting\PostingService::effectivePurchaseVatDeduction()}). */
    private static function claimsVatSql(string $alias): string
    {
        return "({$alias}.vat_deduction <> 'none' AND " . VatStatusService::payerAtExpr("{$alias}.supplier_id", "COALESCE({$alias}.tax_date, {$alias}.issue_date)",
            "(SELECT vs.is_vat_payer FROM supplier vs WHERE vs.id = {$alias}.supplier_id)") . ' = 1)';
    }

    /**
     * Kryje zápočet v jiné měně (s kurzovou tolerancí) to, co z dobropisu nebylo vráceno? Bez kurzu jedné z měn se to neví.
     *
     * @param array<string,mixed> $d
     */
    private static function foreignOffsetCovers(array $d): bool
    {
        $local = static fn (string $currency, float $rate): float => $currency === FxPaymentSettlement::LOCAL_CURRENCY ? 1.0 : $rate;
        $rate = $local($d['currency'], $d['exchange_rate']);
        $offsetRate = $local($d['offset_currency'], $d['offset_rate']);
        if ($rate <= 0.0 || $offsetRate <= 0.0) {
            return false;
        }
        $rest = ($d['atp'] <=> 0.0) * ($d['atp'] - $d['s']) * $rate;
        $tolerance = max(FxPaymentSettlement::AMOUNT_TOLERANCE, abs($d['atp']) * $rate * FxPaymentSettlement::MATCH_TOLERANCE_PCT);
        return round($rest - abs($d['z']) * $offsetRate, 4) <= $tolerance;
    }

    private static function unpaidAdvance(bool $markedPaid): string
    {
        return $markedPaid ? 'Úhrada zálohy není v MyÚčtu evidovaná' : 'Záloha neuhrazena';
    }

    /** Je zálohová faktura vyrovnaná celá? @param array<string,mixed> $advance */
    private static function settledWhole(array $advance): bool
    {
        return round((round($advance['atp'] + $advance['a'], 2) <=> 0.0) * $advance['r'] * $advance['rate'], 4) <= FxPaymentSettlement::AMOUNT_TOLERANCE;
    }

    /**
     * Je částka v měně zálohy (ve svém směru, dobropis ji má zápornou) vyšší než její evidované úhrady (nad korunovou toleranci)?
     *
     * @param array<string,mixed> $advance
     */
    private static function exceeds(float $amount, array $advance): bool
    {
        return round(($amount <=> 0.0) * ($amount - $advance['s']) * $advance['rate'], 4) > FxPaymentSettlement::AMOUNT_TOLERANCE;
    }

    private static function ratio(float $part, float $whole, string $currency): string
    {
        return number_format($part, 2, ',', ' ') . ' z ' . self::money($whole, $currency);
    }

    private static function money(float $amount, string $currency): string
    {
        return number_format($amount, 2, ',', ' ') . ' ' . $currency;
    }

    /**
     * Kanál řádku zůstane i po překladu na popisek ({@see AccountingDocumentService::paymentRows()}).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function coded(array $rows): array
    {
        return array_map(static fn (array $r): array => $r + ['code' => $r['channel']], $rows);
    }

    /**
     * Údaje pro stav úhrady; součet úhrad se počítá jednou v odvozené tabulce (LIMIT brání jejímu
     * rozpuštění do vnějšího dotazu, kde by se výraz vyhodnotil u každého použití).
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function states(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT b.*, ' . PurchaseSettledExpr::roundedRemainder('b.', '(b.atp - b.s + b.z)') . " AS r
                      FROM (SELECT pi.id, pi.document_kind AS kind, pi.status, pi.amount_to_pay AS atp, pi.rounding, pi.exchange_rate,
                                   COALESCE(NULLIF(pi.varsymbol, ''), pi.vendor_invoice_number) AS number,
                                   UPPER(cur.code) AS currency, pi.parent_purchase_invoice_id AS parent_id,
                                   (" . PurchaseSettledExpr::settled('pi') . ") AS s,
                                   COALESCE(cz.amount, 0) AS z,
                                   COALESCE(NULLIF(inv.varsymbol, ''), inv.vendor_invoice_number) AS offset_number,
                                   UPPER(invc.code) AS offset_currency, inv.exchange_rate AS offset_rate,
                                   pi.advance_paid_amount - COALESCE((SELECT SUM(pii.total_with_vat) FROM purchase_invoice_items pii
                                       WHERE pii.purchase_invoice_id = pi.id AND " . PurchaseAdvanceDeduction::deductionLineSql('pii') . '), 0) AS a,
                                   ' . ImportedPaidPurchase::importCoverageSql('pi') . " AS import_coverage,
                                   pi.advance_purchase_invoice_id AS header_advance, pi.advance_paid_amount AS header_amount, pi.settled_outside_amount AS outside, pi.total_with_vat AS total,
                                   pi.advance_paid_amount_source <=> 'manual' AS header_manual,
                                   " . LinkedAdvanceAmount::settledInSourceSql('pi') . " AS settled_in_source,
                                   " . self::claimsVatSql('pi') . " AND (pi.total_vat <> 0 OR EXISTS (SELECT 1 FROM purchase_invoice_items vi
                                       WHERE vi.purchase_invoice_id = pi.id AND vi.total_vat <> 0)) AS has_vat,
                                   -- Vazba z převodu bez částky v hlavičce: zálohu mohl odečíst už zdroj. Zda to opravdu
                                   -- udělal, upřesní převzatý zápis ve finals(). Kde je částka známá, mapy převodů se nečtou.
                                   CASE WHEN pi.advance_purchase_invoice_id IS NULL OR pi.advance_paid_amount <> 0 THEN 0
                                        ELSE " . TakenOverRecord::documentSql(TakenOverRecord::PURCHASE_INVOICE, 'pi') . " END AS taken_over
                              FROM purchase_invoices pi
                         LEFT JOIN currencies cur ON cur.id = pi.currency_id
                         LEFT JOIN credit_note_offsets cz ON cz.doc_type = 'purchase_invoice' AND cz.credit_note_id = pi.id AND cz.supplier_id = pi.supplier_id
                         LEFT JOIN purchase_invoices inv ON inv.id = cz.invoice_id AND inv.supplier_id = cz.supplier_id
                         LEFT JOIN currencies invc ON invc.id = inv.currency_id
                             WHERE pi.id IN ({$in}) AND pi.supplier_id = ?
                             LIMIT " . self::CHUNK . ') b';
            foreach ($this->rows($sql, [...$chunk, $supplierId]) as $r) {
                $currency = (string) ($r['currency'] ?? FxPaymentSettlement::LOCAL_CURRENCY);
                $rate = (float) $r['exchange_rate'];
                $out[(int) $r['id']] = [
                    'id'              => (int) $r['id'],
                    'kind'            => (string) $r['kind'],
                    'status'          => (string) $r['status'],
                    'number'          => (string) $r['number'],
                    'currency'        => $currency,
                    // Tolerance je v korunách, stejně jako PurchaseSettledExpr::unsettledShortfallCondition().
                    'rate'            => $currency === FxPaymentSettlement::LOCAL_CURRENCY || $rate <= 0.0 ? 1.0 : $rate,
                    'exchange_rate'   => $rate,
                    'offset_rate'     => (float) $r['offset_rate'],
                    'parent_id'       => $r['kind'] === 'tax_document' && $r['parent_id'] !== null ? (int) $r['parent_id'] : null,
                    'atp'             => round((float) $r['atp'], 2),
                    's'               => round((float) $r['s'], 2),
                    'z'               => round((float) $r['z'], 2),
                    'a'               => round((float) $r['a'], 2),
                    'r'               => round((float) $r['r'], 2),
                    'offset_number'   => (string) $r['offset_number'],
                    'offset_currency' => $r['offset_currency'] !== null ? (string) $r['offset_currency'] : null,
                    'import_coverage' => (bool) $r['import_coverage'],
                    'header_advance'  => $r['header_advance'] !== null ? (int) $r['header_advance'] : null,
                    'taken_over'      => (bool) $r['taken_over'],
                    'header_amount'   => round((float) $r['header_amount'], 2),
                    'outside'         => (float) $r['outside'],
                    'total'           => (float) $r['total'],
                    'manual'          => (bool) $r['header_manual'],
                    'in_source'       => (bool) $r['settled_in_source'],
                    'vat'             => (bool) $r['has_vat'],
                    // Doplní se u konečných faktur, viz read().
                    'pairs'           => [],
                    'unverified'      => false,
                    'documented'      => false,
                    'deductible'      => 0.0,
                ];
            }
        }
        return $out;
    }

    /**
     * Zálohy, které konečné faktury vyúčtovávají: vazba hlavičkou nebo řádkem `document`,
     * odpočtové řádky (zdroj `link`) a účetní čerpání z převodu (`import`) nebo saldokonta (`saldo`).
     *
     * @param list<int> $finalIds
     * @return array<int,array<int,array{source:string, czk:float, foreign:?float}>> konečná faktura → záloha → vazba
     */
    private function advanceLinks(int $supplierId, array $finalIds): array
    {
        $out = [];
        foreach (array_chunk($finalIds, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql = "SELECT l.final_id, l.advance_id, 'link' AS source, 0 AS czk, NULL AS foreign_amount FROM (" . PurchaseAdvanceLinks::linksSql('?') . ") l WHERE l.final_id IN ({$in})
                    UNION
                    SELECT pii.purchase_invoice_id, pii.advance_purchase_invoice_id, 'link', 0, NULL FROM purchase_invoice_items pii
                     WHERE pii.purchase_invoice_id IN ({$in}) AND " . PurchaseAdvanceDeduction::deductionLineSql('pii') . "
                    UNION
                    SELECT ipad.final_invoice_id, ipad.advance_invoice_id, CAST(ipad.source AS CHAR(16)), ipad.amount, ipad.amount_foreign FROM purchase_advance_deductions ipad
                     WHERE ipad.supplier_id = ? AND ipad.final_invoice_id IN ({$in}) AND ipad.source <> '" . PurchaseAdvanceLinks::SOURCE . "'
                    ORDER BY final_id, advance_id, czk"; // vazba (0 Kč) má přednost před čerpáním téže dvojice
            foreach ($this->rows($sql, [$supplierId, $supplierId, ...$chunk, ...$chunk, $supplierId, ...$chunk]) as $r) {
                $out[(int) $r['final_id']][(int) $r['advance_id']] ??= ['source' => (string) $r['source'], 'czk' => round((float) $r['czk'], 2),
                    'foreign' => $r['foreign_amount'] !== null ? round((float) $r['foreign_amount'], 2) : null];
            }
        }
        return $out;
    }

    /**
     * Kolik Kč konečné faktury odečetly v zaúčtování na účtech poskytnutých záloh. Na dokladu
     * zapisuje odpočet každý převod jinak, v zápisu je vždy.
     *
     * @param array<int,array<string,mixed>> $states
     * @return array<int,float>
     */
    private function ledgerDeductions(int $supplierId, array $states): array
    {
        $out = [];
        foreach (array_chunk(array_filter($states, static fn (array $s): bool => in_array($s['kind'], ['invoice', 'receipt'], true)), self::CHUNK) as $chunk) {
            $out += $this->advanceDeductions->deductedOnAccounts($supplierId, 'purchase_invoice', array_column($chunk, 'id'), TakenOverPurchaseAdvance::ADVANCE_ACCOUNTS);
        }
        return $out;
    }

    /**
     * Zálohu, kterou jedné faktuře vrátil opravný doklad, může převod nebo saldokonto další faktuře přiřadit
     * přes ten doklad. Peníze nesou dál zálohy opravené faktury: čerpání se přepíše na ně, zná-li je evidence
     * ({@see correctionShares()}). Jinak vazba zůstane na dokladu.
     *
     * @param array<int,array<string,mixed>> $states
     * @return array<int,array<string,mixed>>
     */
    private function drawnThroughCorrections(int $supplierId, array $states, int $depth): array
    {
        $posted = array_map(static fn (array $s): array => array_filter($s['pairs'], static fn (array $p): bool => $p['source'] !== 'link'), $states);
        $corrected = $this->correctedInvoices($supplierId, array_keys(array_replace([], ...$posted)));
        $foreign = [];
        foreach ($posted as $final => $pairs) {
            // Vlastní opravný doklad na zálohu nevede, jen snižuje odpočet.
            $foreign[$final] = array_diff(array_intersect_key($corrected, $pairs), [$final]);
        }
        $foreign = array_filter($foreign);
        if ($foreign === [] || $depth >= self::CORRECTION_DEPTH) {
            return $states;
        }
        $origins = $this->finals($supplierId, array_keys(array_flip(array_replace([], ...$foreign))), $depth + 1);
        $advances = $this->states($supplierId, array_keys(array_replace([], ...array_column($origins, 'pairs'))));
        $draws = $this->draws($supplierId, $advances);
        foreach ($foreign as $final => $notes) {
            foreach ($notes as $note => $origin) {
                $pair = $posted[$final][$note];
                $shares = isset($origins[$origin]) ? self::correctionShares($origins[$origin], $advances, $draws, $pair['czk']) : [];
                foreach ($shares as $advance => $czk) {
                    // Zálohu, ze které faktura čerpá i částkou na dokladu, přepis nesmí přebít.
                    if ($advance === $final || abs($draws[$advance][$final]['linked'] ?? 0.0) >= self::ZERO) {
                        continue 2;
                    }
                }
                foreach ($shares as $advance => $czk) {
                    $states[$final]['pairs'][$advance] = ['source' => $pair['source'], 'czk' => round($czk + ($states[$final]['pairs'][$advance]['czk'] ?? 0.0), 2), 'foreign' => null];
                    unset($states[$final]['pairs'][$note]);
                }
            }
        }
        return $states;
    }

    /**
     * Ze kterých záloh pochází `$czk`, které opravný doklad faktury vrátil. Evidence to ví, jen když její zálohy
     * vysvětlují celý odpočet faktury a záloha je jediná, nebo se vrátil odpočet celý.
     *
     * @param array<string,mixed> $final opravená faktura
     * @param array<int,array<string,mixed>> $advances
     * @param array<int,array<int,array{drawn:float, linked:float, vat:?float}>> $draws
     * @return array<int,float> záloha → Kč, prázdné = neznámé
     */
    private static function correctionShares(array $final, array $advances, array $draws, float $czk): array
    {
        $pairs = array_diff_key($final['pairs'], $final['corrections']);
        $amounts = [];
        foreach ($pairs as $id => $pair) {
            if (!isset($advances[$id])) {
                return [];
            }
            $amounts[$id] = $pair['source'] === 'link' ? ($draws[$id][$final['id']]['linked'] ?? 0.0) * $advances[$id]['rate'] : $pair['czk'];
        }
        ['rest' => $rest, 'limit' => $limit] = self::ledgerRest($final, $advances, $draws);
        $only = count($pairs) === 1 ? array_key_first($pairs) : null;
        if ($only !== null && $amounts[$only] < self::ZERO) {
            // Vazba bez částky: celý odpočet je její, vejde-li se do zálohy.
            $rest -= $amounts[$only] = min($rest, ($advances[$only]['atp'] + $advances[$only]['a']) * $advances[$only]['rate']);
        }
        $whole = array_sum($amounts);
        $tolerance = self::deductionTolerance($final, $czk);
        if ($rest > $limit || $whole < self::ZERO || $czk > $whole + $tolerance) {
            return [];
        }
        if ($only !== null) {
            return [$only => $czk];
        }
        // Částky na dokladech jsou s daní, v zápisu bez ní.
        $deducted = $final['deductible'] > $tolerance ? min($whole, $final['deductible']) : $whole;
        return $czk >= $deducted - $tolerance ? array_map(static fn (float $amount): float => $amount / $whole * $czk, $amounts) : [];
    }

    /**
     * @param list<int> $ids
     * @return array<int,int> živé opravné doklady z $ids → opravená faktura
     */
    private function correctedInvoices(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT n.id, " . self::CORRECTED_SQL . " AS final_id FROM purchase_invoices n
                                   WHERE n.id IN ({$in}) AND n.supplier_id = ? AND n.status NOT IN ('draft', 'cancelled')", [...$chunk, $supplierId]) as $r) {
                if ($r['final_id'] !== null) {
                    $out[(int) $r['id']] = (int) $r['final_id'];
                }
            }
        }
        return $out;
    }

    /**
     * Opravné doklady faktur: vazba dobropisu, jinak nejstarší zápočet, stejně jako
     * {@see \MyInvoice\Service\Migration\MoneyS3\AdvanceDeductionMatcher}.
     *
     * @param list<int> $finalIds
     * @return array<int,int> opravný doklad → faktura
     */
    private function corrections(int $supplierId, array $finalIds): array
    {
        $finalOf = [];
        foreach (array_chunk($finalIds, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT n.id, " . self::CORRECTED_SQL . " AS final_id
                                    FROM (SELECT cn.id FROM purchase_invoices cn WHERE cn.parent_purchase_invoice_id IN ({$in}) AND cn.supplier_id = ? AND cn.document_kind = 'credit_note'
                                          UNION
                                          SELECT co.credit_note_id FROM credit_note_offsets co
                                           WHERE co.invoice_id IN ({$in}) AND co.doc_type = 'purchase_invoice' AND co.supplier_id = ?) c
                                    JOIN purchase_invoices n ON n.id = c.id AND n.supplier_id = ? AND n.status NOT IN ('draft', 'cancelled')",
                [...$chunk, $supplierId, ...$chunk, $supplierId, $supplierId]) as $r) {
                $finalOf[(int) $r['id']] = (int) $r['final_id'];
            }
        }
        return $finalOf;
    }

    /**
     * Kolik Kč z odpočtu faktur vrátily na účty záloh jejich opravné doklady, u dobropisu kolik vrací
     * sám. Dobropis s vlastní vazbou na zálohu a část vedená jako čerpání faktura × dobropis se do vrácení faktury nepočítají, čerpání zálohy je už nese.
     *
     * @param array<int,array<string,mixed>> $states
     * @param array<int,array<int,array{source:string, czk:float, foreign:?float}>> $links
     * @param array<int,int> $finalOf {@see corrections()}
     * @return array<int,float>
     */
    private function returnedDeductions(int $supplierId, array $states, array $links, array $finalOf): array
    {
        $own = array_keys(array_filter($states, static fn (array $s): bool => $s['kind'] === 'credit_note'));
        $out = $amounts = [];
        foreach (array_chunk(array_values(array_unique([...array_keys($finalOf), ...$own])), self::CHUNK) as $chunk) {
            $amounts += $this->advanceDeductions->deductedOnAccounts($supplierId, 'purchase_invoice', $chunk, TakenOverPurchaseAdvance::ADVANCE_ACCOUNTS, returned: true);
        }
        foreach (array_diff_key($finalOf, $this->advanceLinks($supplierId, array_keys($finalOf))) as $note => $final) {
            $out[$final] = ($out[$final] ?? 0.0) + max(0.0, ($amounts[$note] ?? 0.0) - ($links[$final][$note]['czk'] ?? 0.0));
        }
        return array_intersect_key($amounts, array_flip($own)) + $out;
    }

    /**
     * Čerpání záloh všemi živými konečnými fakturami, i těmi mimo balíček: odpočtové řádky s DPH,
     * bez nich uhrazená záloha hlavičky nejvýš do částky faktury, jinak řádek čerpání v měně zálohy (starší
     * řádek bez ní nese jen koruny, přepočet je stejný jako v PurchaseAdvanceDraw).
     *
     * {@see \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw::drawnByOthers()} počítá totéž
     * pro jednu zálohu bez jedné faktury a s čerpáním z převodu a saldokonta. To je odpočet na 314
     * (u zálohy s DDKP bez daně) a přidává ho {@see advanceNeeds()}. Proto vlastní dávkový dotaz.
     *
     * @param array<int,array<string,mixed>> $advances
     * @return array<int,array<int,array{drawn:float, linked:float, vat:?float}>> záloha → konečná faktura → částka v měně zálohy;
     *         `linked` bez stropu výší faktury (záloha vyšší než faktura je přeplatek, ne nedoložená část), `vat` = daň odpočtových řádků
     */
    private function draws(int $supplierId, array $advances): array
    {
        $out = [];
        foreach (array_chunk(array_keys($advances), self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql = "SELECT x.final_id, x.advance_id,
                           COALESCE((SELECT -SUM(pii.total_with_vat) FROM purchase_invoice_items pii
                                      WHERE pii.purchase_invoice_id = x.final_id AND pii.advance_purchase_invoice_id = x.advance_id
                                        AND " . PurchaseAdvanceDeduction::deductionLineSql('pii') . "),
                                    CASE WHEN f.advance_purchase_invoice_id = x.advance_id THEN GREATEST(LEAST(f.advance_paid_amount, f.total_with_vat), LEAST(f.advance_paid_amount, 0))
                                         ELSE COALESCE(pad.amount_foreign,
                                                       CASE WHEN UPPER(cur.code) = 'CZK' OR a.exchange_rate IS NULL OR a.exchange_rate <= 0 THEN pad.amount
                                                            ELSE ROUND(pad.amount / a.exchange_rate, 2) END, 0) END) AS drawn,
                           (SELECT -SUM(vpii.total_vat) FROM purchase_invoice_items vpii
                             WHERE vpii.purchase_invoice_id = x.final_id AND vpii.advance_purchase_invoice_id = x.advance_id
                               AND " . PurchaseAdvanceDeduction::deductionLineSql('vpii') . ") AS vat,
                           CASE WHEN f.advance_purchase_invoice_id = x.advance_id THEN f.advance_paid_amount END AS header_amount
                      FROM (SELECT l.final_id, l.advance_id FROM (" . PurchaseAdvanceLinks::linksSql('?') . ") l WHERE l.advance_id IN ({$in})
                            UNION
                            SELECT i.purchase_invoice_id, i.advance_purchase_invoice_id FROM purchase_invoice_items i
                             WHERE i.advance_purchase_invoice_id IN ({$in}) AND " . PurchaseAdvanceDeduction::deductionLineSql('i') . ") x
                      JOIN purchase_invoices f ON f.id = x.final_id AND f.supplier_id = ? AND f.status NOT IN ('draft', 'cancelled')
                      JOIN purchase_invoices a ON a.id = x.advance_id AND a.supplier_id = f.supplier_id
                      JOIN currencies cur ON cur.id = a.currency_id
                 LEFT JOIN purchase_advance_deductions pad ON pad.final_invoice_id = x.final_id AND pad.advance_invoice_id = x.advance_id
                       AND pad.supplier_id = f.supplier_id AND pad.source = '" . PurchaseAdvanceLinks::SOURCE . "'";
            foreach ($this->rows($sql, [$supplierId, $supplierId, ...$chunk, ...$chunk, $supplierId]) as $r) {
                $drawn = round((float) $r['drawn'], 2);
                $advance = $advances[(int) $r['advance_id']];
                // Hlavička vyšší než zálohová faktura i její úhrady obsahuje i zálohu bez vazby.
                $cap = max(0.0, $advance['atp'] + $advance['a'], $advance['s']);
                $out[(int) $r['advance_id']][(int) $r['final_id']] = ['drawn' => min($drawn, $cap), 'linked' => min(max($drawn, round((float) $r['header_amount'], 2)), $cap),
                    'vat' => $r['vat'] !== null ? round((float) $r['vat'], 2) : null];
            }
        }
        return $out;
    }

    /**
     * Stavy konečných faktur s odpočtem v zaúčtování (`deductible`), jeho vrácením ({@see returnedDeductions()}),
     * opravnými doklady (`corrections`) a vazbami na zálohy (`pairs`).
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function finals(int $supplierId, array $ids, int $depth = 0): array
    {
        $states = $this->states($supplierId, $ids);
        $links = $this->advanceLinks($supplierId, $ids);
        $ledger = $this->ledgerDeductions($supplierId, $states);
        $corrections = $this->corrections($supplierId, array_keys($states));
        $returned = $this->returnedDeductions($supplierId, $states, $links, $corrections);
        $headers = array_filter(array_column($states, 'header_advance', 'id'));
        $source = $headers === [] ? [] : (new TakenOverPurchaseAdvance($this->db))->deductions($supplierId, $headers);
        foreach ($states as $id => $s) {
            $deductible = $ledger[$id] ?? 0.0;
            $states[$id]['deductible'] = $deductible;
            $states[$id]['returned'] = $returned[$id] ?? 0.0;
            $states[$id]['corrections'] = array_fill_keys(array_keys($corrections, $id, true), true);
            // Vyrovnání v saldokontu platí, dokud faktura zálohu opravdu odečítá.
            $states[$id]['pairs'] = array_filter($links[$id] ?? [], static fn (array $p): bool => $p['source'] !== 'saldo'
                || $deductible > FxPaymentSettlement::AMOUNT_TOLERANCE);
            // Kolik ze zálohy odečetla převzatá faktura, nese její převzatý zápis. Stejný zdroj má
            // čerpání v detailu zálohy i částka k úhradě a upozornění v detailu faktury.
            if (!array_key_exists($id, $source)) {
                continue;
            }
            $deduction = $source[$id];
            if ($deduction === null) {
                continue;
            }
            $states[$id]['documented'] = true;
            // Ruční částku bere detail jako rozhodnutí uživatele. Doložením je, jen když s ní částka k úhradě
            // odpovídá závazku v zápisu: jinak by balíček tvrdil úhradu závazku, který v saldokontu zůstává.
            $states[$id]['unverified'] = match (true) {
                !$s['manual'] => !$s['in_source'] && PurchaseAdvanceDraw::needsReview($deduction, $s['header_amount'], $s['outside'], $s['total']),
                $deduction['header'] !== null => abs($s['header_amount'] - $deduction['header']) >= self::ZERO,
                default => $deduction['payable_czk'] === null
                    || round(abs($s['atp'] * $s['rate'] - $deduction['payable_czk']), 4) > FxPaymentSettlement::AMOUNT_TOLERANCE,
            };
            if (($states[$id]['pairs'][$s['header_advance']]['source'] ?? '') === 'link') {
                $states[$id]['pairs'][$s['header_advance']]['documented'] = $deduction['amount'];
            }
        }
        // Navázaná záloha, kterou platný zápis ani doklad neodečítá, fakturu jen doprovází: její úhrada k ní nepatří.
        foreach ($this->postedWithoutDeduction($supplierId, $states) as $id) {
            $states[$id]['pairs'] = array_filter($states[$id]['pairs'], static fn (array $p): bool => $p['source'] !== 'link');
        }
        return $this->drawnThroughCorrections($supplierId, $states, $depth);
    }

    /**
     * Faktury a účtenky s navázanou zálohou a platným zaúčtováním, kde zálohu neodečítá doklad ani zápis.
     *
     * @param array<int,array<string,mixed>> $states
     * @return list<int>
     */
    private function postedWithoutDeduction(int $supplierId, array $states): array
    {
        $ids = array_keys(array_filter($states, static fn (array $s): bool => in_array($s['kind'], ['invoice', 'receipt'], true)
            && in_array('link', array_column($s['pairs'], 'source'), true) && abs($s['a']) < self::ZERO
            && $s['deductible'] < self::ZERO && $s['returned'] < self::ZERO));
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows('SELECT DISTINCT de.doc_id AS id FROM (' . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de
                                    JOIN journal_entries e ON e.id = de.entry_id AND e.supplier_id = ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                                   WHERE de.doc_id IN ({$in})", [$supplierId, ...$chunk]) as $r) {
                $out[] = (int) $r['id'];
            }
        }
        return $out;
    }

    /**
     * Doklady, které odečítají zálohu, ale na závazku v deníku z nich zbývá víc než částka k úhradě: záloha navázaná
     * nebo doplacená až po zaúčtování, účtenka, u které aplikace zálohu nezúčtovává. Závazek = předpis bez odpočtu zálohy,
     * ručních zápisů přiřazených dokladu a záloh placených přímo na závazek, stejné složky jako v saldokontu
     * ({@see \MyInvoice\Repository\SaldoRepository::settlementComponentsBatch()} je skládá za celou firmu, tady stačí vybrané doklady).
     * Dvojici přeúčtovanou v uzavřeném období nevidí ani saldokonto, ani částka k úhradě, proto ji nepočítá ani balíček.
     * Platby se nepočítají, ty hodnotí evidence úhrad. Převzatou fakturu, u které odpočet nese převzatý zápis,
     * posoudil už {@see finals()}.
     *
     * @param array<int,array<string,mixed>> $states
     * @param array<int,array<string,mixed>> $advances
     * @param array<int,list<array<string,mixed>>> $settlements úhrady záloh
     * @param array<int,array<int,array{drawn:float, linked:float, vat:?float}>> $draws
     * @return list<int>
     */
    private function payableAboveDocument(int $supplierId, array $states, array $advances, array $settlements, array $draws): array
    {
        $states = array_filter($states, static fn (array $s): bool => !$s['documented'] && $s['a'] >= self::ZERO
            && in_array($s['kind'], ['invoice', 'receipt'], true) && in_array('link', array_column($s['pairs'], 'source'), true));
        $payable = $rateBooked = [];
        foreach (array_chunk(array_keys($states), self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT de.doc_id AS id, SUM(IF(" . self::PAYABLE_ACCOUNT . ", IF(l.side = 'credit', l.signed_amount, -l.signed_amount), 0)) AS czk,
                                         MAX(" . self::PAYABLE_ACCOUNT . ") AS payable, SUM(IF(l.line_text <=> ? AND ca.account_type IN ('revenue', 'expense'), IF(l.side = 'credit', l.signed_amount, -l.signed_amount), 0)) AS rate_booked
                                    FROM (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ') de
                                    JOIN journal_entries e ON e.id = de.entry_id AND e.supplier_id = ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                                    JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                                    JOIN chart_of_accounts ca ON ca.id = l.account_id
                                   WHERE de.doc_id IN (' . $in . ') GROUP BY de.doc_id HAVING payable = 1', [PostingService::ADVANCE_FX_LINE_TEXT, $supplierId, ...$chunk]) as $r) {
                $payable[(int) $r['id']] = (float) $r['czk'];
                $rateBooked[(int) $r['id']] = (float) $r['rate_booked'];
            }
            foreach ($this->rows('SELECT m.doc_id AS id, m.settled AS czk FROM (' . LinkedManualSettlementSql::settledSql('purchase_invoice', 'debit', self::PAYABLE_ACCOUNT, (string) $supplierId, "'9999-12-31'")
                                    . ") m WHERE m.doc_id IN ({$in})", $chunk) as $r) {
                if (isset($payable[(int) $r['id']])) {
                    $payable[(int) $r['id']] -= (float) $r['czk'];
                }
            }
        }
        foreach ($payable as $id => $czk) {
            $s = $states[$id];
            // Ruční záloha nad fakturu: zápis odečte nejvýš fakturu, přeplatek na závazku nevznikne.
            $expected = $s['atp'] < 0.0 && count($s['pairs']) === 1 ? 0.0 : $s['atp'] * $s['rate'];
            $payable[$id] = round($czk - $expected, 4);
        }
        $payable = array_filter($payable, static fn (float $czk): bool => $czk > FxPaymentSettlement::AMOUNT_TOLERANCE);
        if ($payable === []) {
            return [];
        }
        $paid = $this->advancePayments($supplierId, array_intersect_key($advances, array_replace([], ...array_values(array_column(array_intersect_key($states, $payable), 'pairs')))), $settlements);
        foreach ($payable as $id => $czk) {
            $deviation = 0.0;
            foreach (array_keys($states[$id]['pairs']) as $advance) {
                $draw = $draws[$advance][$id]['linked'] ?? 0.0;
                if ($draw < self::ZERO || !isset($paid[$advance])) {
                    continue;
                }
                $rate = $advances[$advance]['currency'] === $states[$id]['currency'] ? $states[$id]['rate'] : $advances[$advance]['rate'];
                $onPayable = min($draw, $paid[$advance]['on_payable']);
                $czk -= $onPayable * $rate;
                if ($states[$id]['currency'] !== FxPaymentSettlement::LOCAL_CURRENCY && $paid[$advance]['rate'] !== null) {
                    $deviation += ($draw - $onPayable) * ($rate - $paid[$advance]['rate']);
                }
            }
            // Zálohu v cizí měně může zápis odečíst v kurzu její platby, doklad ji odečítá kurzem faktury. Co z rozdílu
            // nese zápis vlastním řádkem, závazek nemění: ten snížil kurz faktury.
            $czk -= max(0.0, $deviation - $rateBooked[$id]);
            $payable[$id] = round($czk, 4);
        }
        return array_keys(array_filter($payable, static fn (float $czk): bool => $czk > FxPaymentSettlement::AMOUNT_TOLERANCE));
    }

    /**
     * Kolik ze zaúčtovaných úhrad záloh leží přímo na závazku (předkontace 321 místo 314), v měně zálohy,
     * a kurz, kterým deník ocenil ty ostatní: korunovou platbu skutečnou částkou, jinou podle částky v měně zálohy na
     * účtu zálohy. Bez ní platbu nebo vratku v měně zálohy kurzem zálohy (stejně ji odúčtuje zaúčtování faktury)
     * a platbu v jiné měně pohybem účtu zálohy.
     *
     * @param array<int,array<string,mixed>> $advances
     * @param array<int,list<array<string,mixed>>> $settlements
     * @return array<int,array{on_payable:float, rate:?float}>
     */
    private function advancePayments(int $supplierId, array $advances, array $settlements): array
    {
        $sources = $entries = [];
        foreach (array_keys($advances) as $advance) {
            foreach ($settlements[$advance] ?? [] as $r) {
                if (in_array($r['channel'], ['bank', 'cash', 'offset', 'settlement'], true) && $r['source_id'] !== null) {
                    $sources[$r['channel']][$r['source_id']] = true;
                }
            }
        }
        $advanceAccount = implode(' OR ', array_map(static fn (string $prefix): string => "ca.account_code LIKE '{$prefix}%'", TakenOverPurchaseAdvance::ADVANCE_ACCOUNTS));
        // Platbu kartou přes mezičlen vypořádá samostatný zápis téhož pohybu.
        foreach ($sources as $channel => $ids) {
            foreach (array_chunk(array_keys($ids), self::CHUNK) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                foreach ($this->rows("SELECT e.source_id AS id, SUM(IF({$advanceAccount}, IF(l.side = 'debit', l.signed_amount, -l.signed_amount), 0)) AS advance_czk,
                                             SUM(IF({$advanceAccount}, IF(l.side = 'debit', l.signed_amount_foreign, -l.signed_amount_foreign), 0)) AS advance_foreign,
                                             MAX(IF({$advanceAccount}, UPPER(l.currency_code), NULL)) AS currency, MAX(IF(l.side = 'debit' AND " . self::PAYABLE_ACCOUNT . ", 1, 0)) AS payable,
                                             " . ($channel === 'bank' ? "(SELECT UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK')) FROM bank_transactions bt
                                                LEFT JOIN bank_statements bs ON bs.id = bt.statement_id WHERE bt.id = e.source_id)" : 'NULL') . " AS movement_currency
                                        FROM journal_entries e
                                        JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                                        JOIN chart_of_accounts ca ON ca.id = l.account_id
                                       WHERE e.supplier_id = ? AND e.source_type IN (?, ?) AND e.source_id IN ({$in}) AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                                       GROUP BY e.source_id", [$supplierId, $channel, $channel === 'bank' ? CardSettlementService::SOURCE_SETTLEMENT : $channel, ...$chunk]) as $r) {
                    $entries[$channel][(int) $r['id']] = ['advance' => (float) $r['advance_czk'], 'foreign' => (float) $r['advance_foreign'], 'currency' => $r['currency'], 'payable' => (bool) $r['payable'], 'movement' => $r['movement_currency']];
                }
            }
        }
        $out = [];
        foreach ($advances as $id => $advance) {
            $onPayable = $amount = $czk = 0.0;
            foreach ($settlements[$id] ?? [] as $r) {
                $entry = $entries[$r['channel']][$r['source_id'] ?? 0] ?? null;
                if ($entry === null) {
                    continue;
                }
                if ($entry['payable'] && abs($entry['advance']) < self::ZERO) {
                    $onPayable += $r['amount'];
                    continue;
                }
                $booked = match (true) {
                    $entry['movement'] === FxPaymentSettlement::LOCAL_CURRENCY => ($r['amount'] <=> 0.0) * (float) $r['matched_amount'],
                    $entry['currency'] === $advance['currency'] && $entry['foreign'] >= self::ZERO => $r['amount'] * $entry['advance'] / $entry['foreign'],
                    $entry['movement'] === $advance['currency'] => $r['amount'] * $advance['rate'],
                    default => $entry['advance'],
                };
                // Platbu, kterou deník na účtu zálohy nevede (karta bez vypořádání), ocenit nejde.
                if (abs($booked) >= self::ZERO) {
                    $amount += $r['amount'];
                    $czk += $booked;
                }
            }
            $out[$id] = ['on_payable' => max(0.0, $onPayable), 'rate' => $amount >= self::ZERO && $czk >= self::ZERO ? $czk / $amount : null];
        }
        return $out;
    }

    /**
     * Kolik ze zálohy odečítají všechny její živé faktury dohromady, i ty mimo balíček, v měně zálohy
     * a s daní. Jeden součet pro všechny, aby sdílená záloha měla u každé faktury stejný verdikt.
     *
     * Čerpání řádkem a ze zápisu je odpočet na účtu záloh. U plátce tam chybí daň, kterou odúčtoval
     * DDKP: připadá na ně poměrem to, co z DDKP zbývá po odpočtových řádcích (stejně jako
     * PurchaseAdvanceDeduction dělí zbytek zálohy). `least` = kolik faktury odečetly nejméně, `single` = nejvyšší
     * jednotlivý odpočet. Součet není známý celý (`known`), když DDKP u dokladu s daní chybí nebo čerpaný základ
     * nepokrývá, řádek cizoměnové zálohy nese jen koruny, nebo odpočet či jeho vrácení nejde rozdělit mezi zálohy.
     *
     * @param array<int,array<string,mixed>> $advances
     * @param array<int,array<string,mixed>> $states konečné faktury balíčku ({@see finals()})
     * @param array<int,array<int,array{drawn:float, linked:float, vat:?float}>> $draws
     * @param array<int,array{total:float, vat:float}> $taxDocuments
     * @return array<int,array{least:float, single:float, known:bool}>
     */
    private function advanceNeeds(int $supplierId, array $advances, array $states, array $draws, array $taxDocuments): array
    {
        $finalIds = [...array_keys(array_replace([], ...$draws)), ...$this->postedDrawers($supplierId, array_keys($advances))];
        $new = $states + $this->finals($supplierId, array_values(array_diff(array_unique($finalIds), array_keys($states))));
        // Zálohu čerpá i faktura, které ji převod přiřadil přes opravný doklad jiné faktury, a tak dál po řetězu oprav.
        for ($states = $new; $new !== []; $states += $new) {
            $notes = array_keys(array_replace([], ...array_column($new, 'corrections')));
            $new = $this->finals($supplierId, array_values(array_diff($this->postedDrawers($supplierId, $notes), array_keys($states))));
        }
        $drawing = [];
        foreach ($states as $finalId => $state) {
            foreach (array_keys($state['pairs']) as $id) {
                $drawing[$id][$finalId] = true;
            }
        }
        // Faktura mimo balíček může čerpat i zálohy, které balíček nezná: bez nich nejde určit, co z jejího odpočtu zbývá.
        $others = array_diff(array_keys(array_replace([], ...array_column($states, 'pairs'))), array_keys($advances));
        $known = $this->states($supplierId, array_values($others));
        $draws += $this->draws($supplierId, $known);
        $known += $advances;
        $out = [];
        foreach ($advances as $id => $advance) {
            $out[$id] = self::advanceNeed($advance, array_intersect_key($states, $drawing[$id] ?? []), $known, $draws, $taxDocuments[$id] ?? null);
        }
        return $out;
    }

    /**
     * Faktury s čerpáním záloh z převodu nebo saldokonta.
     *
     * @param list<int> $advanceIds
     * @return list<int>
     */
    private function postedDrawers(int $supplierId, array $advanceIds): array
    {
        $out = [];
        foreach (array_chunk($advanceIds, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT DISTINCT dpad.final_invoice_id AS id FROM purchase_advance_deductions dpad
                                   WHERE dpad.advance_invoice_id IN ({$in}) AND dpad.supplier_id = ? AND dpad.source <> '" . PurchaseAdvanceLinks::SOURCE . "'",
                [...$chunk, $supplierId]) as $r) {
                $out[(int) $r['id']] = (int) $r['id'];
            }
        }
        return array_values($out);
    }

    /**
     * @param array<string,mixed> $advance
     * @param array<int,array<string,mixed>> $finals
     * @param array<int,array<string,mixed>> $advances všechny zálohy těch faktur
     * @param array<int,array<int,array{drawn:float, linked:float, vat:?float}>> $draws
     * @param array{total:float, vat:float}|null $taxDocuments
     * @return array{least:float, single:float, known:bool}
     */
    private static function advanceNeed(array $advance, array $finals, array $advances, array $draws, ?array $taxDocuments): array
    {
        $none = static fn (float $v): bool => abs($v) < self::ZERO;
        $id = $advance['id'];
        $local = $advance['currency'] === FxPaymentSettlement::LOCAL_CURRENCY;
        ['total' => $total, 'vat' => $taxVat] = $taxDocuments ?? ['total' => 0.0, 'vat' => 0.0];
        $taxed = $taxVat >= self::ZERO;
        $vat = $advance['vat'];
        $gross = $grossVat = $onLedger = $single = 0.0;
        $known = true;
        foreach ($finals as $finalId => $final) {
            $pair = $final['pairs'][$id] ?? null;
            if ($pair === null || in_array($final['status'], ['draft', 'cancelled'], true)) {
                continue;
            }
            $draw = $draws[$id][$finalId] ?? ['drawn' => 0.0, 'linked' => 0.0, 'vat' => null];
            $byDocument = $pair['source'] === 'link' && !$none($draw['linked']);
            $blank = $pair['source'] === 'link' && !$byDocument;
            // Převzatý zápis odečetl celou zálohu, i když je v hlavičce jen to, co je z ní zatím uhrazené.
            $documented = $pair['documented'] ?? null;
            $amount = $byDocument ? max($draw['drawn'], $documented ?? $draw['drawn']) : ($local ? $pair['czk'] : $pair['foreign']);
            ['rest' => $rest, 'limit' => $limit] = self::ledgerRest($final, $advances, $draws);
            if ($blank) {
                // Vazba bez částky: čerpání je zbytek odpočtu v zápisu, je-li taková záloha jediná.
                if ($rest <= $limit && !self::deductsUnknown($final, $id)) {
                    continue;
                }
                $blanks = array_filter($final['pairs'], static fn (array $p, int $other): bool => $p['source'] === 'link'
                    && $none($draws[$other][$finalId]['linked'] ?? 0.0), ARRAY_FILTER_USE_BOTH);
                // Zbytek vyšší než celá záloha patří zčásti jiné, kterou evidence nezná.
                $amount = $rest > $limit && $local && $final['currency'] === FxPaymentSettlement::LOCAL_CURRENCY && count($blanks) === 1
                    && $rest <= $advance['atp'] + $advance['a'] + FxPaymentSettlement::AMOUNT_TOLERANCE ? $rest : ($local ? null : $documented);
            }
            if ($amount === null || (!$byDocument && $none($amount))) {
                $known = false;
                continue;
            }
            // V zápisu se vrací základ, odpočet na dokladu je s daní. Kurz vrácení se od kurzu zálohy liší.
            $returned = $final['returned'] * ($byDocument && $taxed && $total > $taxVat ? $total / ($total - $taxVat) : 1.0)
                * ($local ? 1.0 : (1 + self::PAYMENT_RATE_DEVIATION) / $advance['rate']);
            if ($final['returned'] <= FxPaymentSettlement::AMOUNT_TOLERANCE) {
                $kept = $amount;
            } elseif ($final['kind'] === 'credit_note') {
                // Dobropis s vlastním řádkem čerpání, který na účet záloh částku vrací, čerpání snižuje.
                $kept = -abs($amount);
            } elseif ($final['deductible'] > FxPaymentSettlement::AMOUNT_TOLERANCE
                && $final['returned'] >= $final['deductible'] - self::deductionTolerance($final, $final['deductible'])) {
                $kept = 0.0;
            } else {
                $kept = max(0.0, $amount - $returned);
                $known = $known && $local && !($byDocument && $taxed) && count(array_diff_key($final['pairs'], $final['corrections'])) === 1 && ($blank || $rest <= $limit);
            }
            // Částka z hlavičky je bez stropu: záloha uhrazená jen do výše faktury ji celou nekryje.
            $single = max($single, $kept < 0.0 ? 0.0 : ($byDocument ? max($draw['linked'], $documented ?? $draw['linked']) : $amount));
            if ($byDocument) {
                $gross += $kept;
                $grossVat += !$taxed || $none($amount) ? 0.0 : ($draw['vat'] ?? $amount * $taxVat / $total) * $kept / $amount;
            } else {
                $onLedger += $kept;
                $vat = $vat || $final['vat'];
            }
        }
        if (!$none($onLedger) && ($taxed || $vat)) {
            $restGross = $total - $gross;
            $restBase = $restGross - $taxVat + $grossVat;
            if ($restBase < self::ZERO || $onLedger > $restBase + FxPaymentSettlement::AMOUNT_TOLERANCE) {
                $known = false;
            } else {
                $onLedger *= $restGross / $restBase;
            }
        }
        $least = round($gross + $onLedger, 2);
        return ['least' => $least, 'single' => round($single, 2), 'known' => $known];
    }

    /** Dobropis nebo záporný doklad vedený převodem či saldokontem jako záloha. @param array<string,mixed> $advance */
    private static function isCorrection(array $advance): bool
    {
        return $advance['kind'] === 'credit_note' || ($advance['kind'] !== 'advance' && $advance['atp'] + $advance['a'] < -self::ZERO);
    }

    /** Odečítá převzatá nebo vynulovaná faktura zálohu z hlavičky, aniž evidence zná částku? */
    private static function deductsUnknown(array $final, int $advanceId): bool
    {
        return $advanceId === $final['header_advance']
            && ($final['taken_over'] || (abs($final['a']) < self::ZERO && abs($final['atp']) < self::ZERO));
    }

    /**
     * Kolik Kč faktura odečítá v zaúčtování nad to, co znají její vazby (`rest`), a od kolika to není
     * jen rozdíl kurzu (`limit`). U navázané zálohy je známé vše do výše jejích úhrad: částka na faktuře
     * je z okamžiku navázání, zápis z okamžiku zaúčtování a z dnešních částek se rozdíl zpětně určit nedá.
     * U převzaté faktury i do výše odpočtu, který dokládá její zápis (`documented`).
     *
     * @param array<string,mixed> $final
     * @param array<int,array<string,mixed>> $advances
     * @param array<int,array<int,array{drawn:float, linked:float, vat:?float}>> $draws
     * @return array{rest:float, limit:float}
     */
    private static function ledgerRest(array $final, array $advances, array $draws): array
    {
        $linked = 0.0;
        foreach ($final['pairs'] as $id => $pair) {
            $draw = $draws[$id][$final['id']]['linked'] ?? 0.0;
            if ($pair['source'] === 'link' && isset($advances[$id]) && abs($draw) >= self::ZERO) {
                $linked += max(0.0, $draw, $advances[$id]['s'], $pair['documented'] ?? 0.0) * $advances[$id]['rate'];
            }
        }
        $tolerance = self::deductionTolerance($final, $final['deductible']);
        return [
            'rest'  => $final['deductible'] - array_sum(array_column($final['pairs'], 'czk')) - $linked,
            // V cizí měně účtuje aplikace zálohu v kurzu její platby, který doklad nezná.
            'limit' => $final['currency'] === FxPaymentSettlement::LOCAL_CURRENCY ? $tolerance : max($tolerance, self::PAYMENT_RATE_DEVIATION * $linked),
        ];
    }

    /** Čerpání v korunách nese kurz platby zálohy, proto u cizí měny tolerance jako u plateb. */
    private static function deductionTolerance(array $final, float $czk): float
    {
        return $final['currency'] === FxPaymentSettlement::LOCAL_CURRENCY ? FxPaymentSettlement::AMOUNT_TOLERANCE : FxPaymentSettlement::matchTolerance($czk, card: true);
    }

    /**
     * @param list<int> $advanceIds
     * @return array<int,array{total:float, vat:float}> záloha → součet živých DDKP s DPH a jejich uplatněná daň
     */
    private function taxDocumentTotals(int $supplierId, array $advanceIds): array
    {
        $out = [];
        foreach (array_chunk($advanceIds, self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT td.parent_purchase_invoice_id AS id, SUM(td.total_with_vat) AS total, SUM(CASE WHEN " . self::claimsVatSql('td') . " THEN td.total_vat ELSE 0 END) AS vat FROM purchase_invoices td
                                   WHERE td.parent_purchase_invoice_id IN ({$in}) AND td.supplier_id = ? AND td.document_kind = 'tax_document'
                                     AND td.status NOT IN ('draft', 'cancelled')
                                   GROUP BY td.parent_purchase_invoice_id", [...$chunk, $supplierId]) as $r) {
                $out[(int) $r['id']] = ['total' => round((float) $r['total'], 2), 'vat' => round((float) $r['vat'], 2)];
            }
        }
        return $out;
    }

    /**
     * Údaje zdrojů úhrad: pohyby z výpisů firmy (jiné chybí), pokladní doklady a strany dohod.
     *
     * @param list<list<array<string,mixed>>> $settlements řádky úhrad po dokladech
     * @param array<string,mixed> $access
     * @return array{company:string, bank_allowed:bool, cash_allowed:bool, bank:array<int,array<string,mixed>>,
     *               shared:array<int,true>, cash:array<int,array<string,mixed>>, offset:array<int,string>}
     */
    private function details(int $supplierId, array $settlements, array $access, string $company): array
    {
        $ids = ['bank' => [], 'cash' => [], 'offset' => []];
        foreach ($settlements as $rows) {
            foreach ($rows as $r) {
                if (isset($ids[$r['channel']]) && $r['source_id'] !== null) {
                    $ids[$r['channel']][$r['source_id']] = $r['source_id'];
                }
            }
        }
        $out = ['company' => $company, 'bank_allowed' => (bool) ($access['bank'] ?? false), 'cash_allowed' => (bool) ($access['cash'] ?? false),
            'bank' => [], 'shared' => [], 'cash' => [], 'offset' => []];
        foreach (array_chunk($ids['bank'], self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT bt.id, bt.amount, UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK')) AS currency,
                                         bt.counterparty_name, bt.counterparty_account, bt.counterparty_bank, bt.variable_symbol, bt.description,
                                         bt.card_last4, bs.account_number, bs.bank_code
                                    FROM bank_transactions bt
                                    JOIN bank_statements bs ON bs.id = bt.statement_id AND bs.supplier_id = ?
                                   WHERE bt.id IN ({$in})", [$supplierId, ...$chunk]) as $r) {
                $out['bank'][(int) $r['id']] = $r;
            }
            foreach ($this->rows(self::sharedMovementsSql($in), array_merge(...array_fill(0, 5, $chunk))) as $r) {
                $out['shared'][(int) $r['tx']] = true;
            }
        }
        foreach (array_chunk($ids['cash'], self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT cd.id, cd.doc_type, cd.partner_name, COALESCE(cd.amount_foreign, cd.total_amount) AS amount,
                                         UPPER(COALESCE(NULLIF(cd.currency_code, ''), 'CZK')) AS currency, cr.name AS register_name
                                    FROM cash_documents cd
                               LEFT JOIN cash_registers cr ON cr.id = cd.register_id AND cr.supplier_id = cd.supplier_id
                                   WHERE cd.id IN ({$in}) AND cd.supplier_id = ?", [...$chunk, $supplierId]) as $r) {
                $out['cash'][(int) $r['id']] = $r;
            }
        }
        foreach (array_chunk($ids['offset'], self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->rows("SELECT oa.id, c.company_name FROM offset_agreements oa
                                    JOIN clients c ON c.id = oa.partner_id AND c.supplier_id = oa.supplier_id
                                   WHERE oa.id IN ({$in}) AND oa.supplier_id = ?", [...$chunk, $supplierId]) as $r) {
                $out['offset'][(int) $r['id']] = (string) $r['company_name'];
            }
        }
        return $out;
    }

    /**
     * Pohyby, které hradí víc než jeden doklad, bez ohledu na výběr balíčku (zpráva takového
     * pohybu může nést číslo cizího dokladu). Pohyb hradí buď faktury, nebo ostatní položky (i několik),
     * nebo mzdové závazky; souběh vylučují to spouště databáze (`trg_other_item_allocation_insert`,
     * `trg_payroll_match_global_evidence_insert` a jejich protějšky u `payment_matches`).
     */
    private static function sharedMovementsSql(string $in): string
    {
        return "SELECT u.tx FROM (
                    SELECT pm.bank_transaction_id AS tx, 'purchase_invoice' AS kind, pm.purchase_invoice_id AS doc_id
                      FROM payment_matches pm WHERE pm.bank_transaction_id IN ({$in}) AND pm.purchase_invoice_id IS NOT NULL
                    UNION
                    SELECT pm.bank_transaction_id, 'invoice', pm.invoice_id
                      FROM payment_matches pm WHERE pm.bank_transaction_id IN ({$in}) AND pm.invoice_id IS NOT NULL
                    UNION
                    SELECT ip.bank_transaction_id, 'invoice', ip.invoice_id
                      FROM invoice_payments ip WHERE ip.bank_transaction_id IN ({$in})
                    UNION
                    SELECT mt.id, 'invoice', mt.matched_invoice_id
                      FROM bank_transactions mt WHERE mt.id IN ({$in}) AND mt.matched_invoice_id IS NOT NULL
                    UNION
                    SELECT oa.bank_transaction_id, 'other_item', oa.other_item_id
                      FROM other_item_allocations oa WHERE oa.bank_transaction_id IN ({$in}) AND oa.reversed_on IS NULL
                ) u GROUP BY u.tx HAVING COUNT(*) > 1";
    }

    /**
     * Zdrojové údaje jednoho řádku listu. Částky mají znaménko úhrady jako započtená částka:
     * odchozí platba kladně, vratka záporně, u pohledávky opačně. Co zdroj nenese, zůstane prázdné; nedoplňuje se
     * dodavatelem z dokladu.
     *
     * @param array<string,mixed> $r řádek z paymentRows()
     * @param array<string,mixed> $details
     * @param array<string,mixed> $document stav dokladu, kterému řádek patří
     * @return array<string,mixed>
     */
    private function line(array $r, array $details, array $document): array
    {
        $out = ['channel' => $r['channel'], 'date' => $r['date'], 'reference' => $r['reference'], 'movement_amount' => null,
            'movement_part' => null, 'movement_currency' => null, 'payer' => null, 'payee' => null, 'account' => null,
            'variable_symbol' => null, 'message' => null, 'notes' => [], 'source' => null];
        $id = $r['source_id'] ?? null;
        if ($id !== null && in_array($r['code'] ?? null, ['bank', 'cash', 'offset', 'settlement', 'journal'], true)) {
            $out['source'] = ['channel' => $r['code'], 'id' => $id];
        }
        // Úhrada pohledávky přichází, závazku a přijaté faktury odchází.
        $direction = ($document['side'] ?? null) === 'receivable' ? -1 : 1;
        // Řádek ostatní položky nese jistinu a zvlášť úrok s poplatkem, pohyb hradí všechno.
        $itemTotal = isset($r['interest']) ? round($r['amount'] + $r['interest'] + $r['fee'], 2) : null;
        switch ($r['code'] ?? null) {
            case 'bank':
                $tx = $details['bank'][$id] ?? null;
                if ($tx === null) {
                    return ['date' => null, 'reference' => null, 'notes' => [self::MOVEMENT_UNAVAILABLE], 'source' => null] + $out;
                }
                if (!$r['posted']) {
                    $out['notes'][] = 'nezaúčtováno';
                }
                if (!$details['bank_allowed']) {
                    return array_fill_keys(['movement_amount', 'movement_part', 'movement_currency', 'payer', 'payee', 'account',
                        'variable_symbol', 'message'], self::DENIED) + $out;
                }
                $incoming = (float) $tx['amount'] > 0;
                $ours = trim((string) $tx['card_last4']) !== '' ? 'karta •' . $tx['card_last4']
                    : self::account((string) $tx['account_number'], (string) $tx['bank_code']);
                $other = self::text($tx['counterparty_name']);
                $shared = isset($details['shared'][$id]);
                if ($shared) {
                    $out['notes'][] = 'zpráva vynechána, pohyb hradí víc dokladů';
                }
                $sign = $direction * ($incoming ? -1 : 1);
                $part = $itemTotal === null ? (float) $r['matched_amount'] : match (true) {
                    $document['currency'] === (string) $tx['currency'] => $itemTotal,
                    // Účetní hodnota jistiny (`principal_czk`) dílem pohybu není, liší se o kurzový rozdíl.
                    $shared => null,
                    default => abs((float) $tx['amount']),
                };
                if ($part === null) {
                    $out['notes'][] = 'díl v měně pohybu evidence nenese, pohyb hradí víc dokladů';
                }
                return [
                    'movement_amount'   => $direction * -(float) $tx['amount'],
                    'movement_part'     => $part !== null ? $sign * $part : null,
                    'movement_currency' => (string) $tx['currency'],
                    'payer'             => $incoming ? $other : $ours,
                    'payee'             => $incoming ? $ours : $other,
                    'account'           => self::account((string) $tx['counterparty_account'], (string) $tx['counterparty_bank']),
                    'variable_symbol'   => self::text($tx['variable_symbol']),
                    'message'           => $shared ? null : self::text($tx['description']),
                ] + $out;
            case 'cash':
                if (!$details['cash_allowed']) {
                    return array_fill_keys(['movement_amount', 'movement_part', 'movement_currency', 'payer', 'payee'], self::DENIED) + $out;
                }
                $cd = $details['cash'][$id] ?? null;
                if ($cd === null) {
                    return $out;
                }
                $incoming = $cd['doc_type'] === 'in';
                $register = self::text($cd['register_name']);
                $partner = self::text($cd['partner_name']);
                $sign = $direction * ($incoming ? -1 : 1);
                return [
                    'movement_amount'   => $sign * (float) $cd['amount'],
                    'movement_part'     => $sign * ($itemTotal ?? (float) $cd['amount']),
                    'movement_currency' => (string) $cd['currency'],
                    'payer'             => $incoming ? $partner : $register,
                    'payee'             => $incoming ? $register : $partner,
                ] + $out;
            case 'offset':
                $sides = [self::text($details['company']), self::text($details['offset'][$id] ?? null)];
                [$out['payer'], $out['payee']] = (float) $r['amount'] < 0 ? array_reverse($sides) : $sides;
                return $out;
            case 'outside':
                $out['notes'][] = $document['import_coverage'] ? 'uhrazeno ve zdrojovém systému' : 'uhrazeno před převzetím do MyÚčta';
                return $out;
            default:
                return $out;
        }
    }

    private static function account(string $number, string $bank): ?string
    {
        $number = trim($number);
        $bank = trim($bank);
        if ($number === '') {
            return null;
        }
        return $bank === '' || str_contains($number, '/') ? $number : $number . '/' . $bank;
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
