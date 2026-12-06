<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\AccountingDocument;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\DocumentEntryNumber;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;

/**
 * Zápisy deníku, které zaúčtovaly doklad, i s řádky, účty a dimenzemi řádků.
 *
 * Jedno místo pro sekci „Zaúčtování" na detailu dokladu ({@see \MyInvoice\Action\Accounting\JournalForDocumentAction})
 * a pro tisk účetního dokladu. Vrací VŠECHNY zápisy dokladu (původní i storno) od
 * nejstaršího, protože doklad může mít protizápis a účetní musí vidět obojí.
 *
 * Každý zápis nese `relation`: `own` (zápis dokladu), `advance_payment` / `advance_final`
 * (sekce Zaúčtování u zálohy bez vlastního zápisu; tisk přidá úhradu i převzaté záloze,
 * {@see purchaseAdvanceEntries}) nebo `other_item` (faktura krytá ostatní pohledávkou).
 * Řádky nesou `account_code`, `account_name` a `dimensions` (typ => hodnota, id).
 */
final class DocumentJournalEntries
{
    public function __construct(
        private readonly JournalEntryRepository $journal,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly Connection $db,
        private readonly DimensionAssignmentRepository $dimensions,
    ) {}

    /**
     * Zápisy dokladu podle `journal_entries.source_type` / `source_id`
     * (`invoice`, `purchase_invoice`, `other_item`, `cash`).
     *
     * @return list<array<string,mixed>>
     */
    public function forSource(int $supplierId, string $sourceType, int $docId): array
    {
        $entries = array_map(
            static fn (array $e): array => $e + ['relation' => 'own'],
            $this->journal->listBySourceWithLines($supplierId, $sourceType, $docId),
        );
        // Zálohu bez vlastního zápisu mají jen faktury; jiný typ by se jinak
        // hledal mezi proformami podle svého id.
        if ($entries === [] && in_array($sourceType, ['invoice', 'purchase_invoice'], true)) {
            $entries = $this->advanceEntries($supplierId, $sourceType, $docId);
        }
        if ($sourceType === 'invoice') {
            array_push($entries, ...$this->otherItemEntries($supplierId, $docId));
        }
        return $this->withAccountsAndDimensions($supplierId, $entries);
    }

    /**
     * Zápisy úhrad a konečných faktur přijaté zálohy pro tisk. Sekce Zaúčtování je přidá jen
     * záloze bez vlastního zápisu ({@see forSource}); převzatá záloha, jejíž první zápis skupiny
     * nese zdroj zálohy (JournalEntryLinker::attach), má úhradu z banky nebo pokladny také.
     *
     * @return list<array<string,mixed>>
     */
    public function purchaseAdvanceEntries(int $supplierId, int $docId): array
    {
        return $this->withAccountsAndDimensions($supplierId, $this->advanceEntries($supplierId, 'purchase_invoice', $docId));
    }

    /**
     * Další zápisy převzatého dokladu ze skupiny zaúčtování (`journal_document_postings`):
     * převod přeznačí zdroj jen prvnímu zápisu (JournalEntryLinker::attach), ostatní zůstanou
     * bez `source_id`. Stejná větev jako DocumentPostingGroup::entriesSql (soupiska, automatika);
     * zápisy se zdrojem dokladu vrací už {@see forSource}.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @return list<array<string,mixed>>
     */
    public function groupOwned(int $supplierId, string $docType, int $docId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT dpo.entry_id FROM journal_document_postings dpo
               JOIN journal_entries e ON e.supplier_id = dpo.supplier_id AND e.id = dpo.entry_id
              WHERE dpo.supplier_id = ? AND dpo.doc_type = ? AND dpo.doc_id = ? AND e.source_id IS NULL
              ORDER BY e.entry_date, e.id'
        );
        $stmt->execute([$supplierId, $docType, $docId]);
        return $this->forEntryIds($supplierId, array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []));
    }

    /**
     * Zápisy podle id, v daném pořadí. Interní doklad účtuje ruční zápis bez zdroje
     * (`source_type = 'manual'`), ke kterému vede jen `internal_documents.journal_entry_id`
     * a `reversal_entry_id`. Cizí nebo neexistující id se vynechá.
     *
     * @param list<int|null> $entryIds
     * @return list<array<string,mixed>>
     */
    public function forEntryIds(int $supplierId, array $entryIds): array
    {
        return $this->withAccountsAndDimensions($supplierId, array_map(
            static fn (array $e): array => $e + ['relation' => 'own'],
            $this->journal->findMany(array_map('intval', array_filter($entryIds)), $supplierId),
        ));
    }

    /**
     * Ostatní položka převzatá ze zůstatku (OtherItemService::createFromJournalLine) vlastní
     * zápis nemá: její předpis leží v řádku původního zápisu (`journal_settlement_allocations`
     * kind `origin`). Platí, dokud předpis není zrušený (`released_on`), stejně jako
     * {@see \MyInvoice\Service\Accounting\JournalLinkService} a OtherItemService::hasJournalOrigin.
     * Vztah `other_item_origin`.
     *
     * @return list<array<string,mixed>>
     */
    public function otherItemOrigin(int $supplierId, int $otherItemId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.entry_id, a.line_no, a.account_id, a.side, a.amount FROM journal_settlement_allocations a
              WHERE a.supplier_id = ? AND a.doc_type = 'other_item' AND a.doc_id = ? AND a.kind = 'origin'
                AND a.released_on IS NULL
              ORDER BY a.entry_id DESC, a.line_no"
        );
        $stmt->execute([$supplierId, $otherItemId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        // createFromJournalLine zakládá předpis v jediném zápisu; kdyby jich bylo víc (ruční zásah),
        // vezme se nejnovější a části z jiných zápisů se ohlásí jako nesouhlasící (origin_mismatch).
        $entryId = (int) $rows[0]['entry_id'];
        $entry = $this->journal->find($entryId, $supplierId);
        if ($entry === null) {
            return [];
        }
        // Zápis původu bývá zůstatkový zápis s mnoha řádky: patří sem jen řádky předpisu
        // a z nich jen částka připadající na položku. Řádek musí sedět i účtem a stranou
        // (migrace 2192: nesouhlasí-li, rozpad se nepočítá).
        $amounts = [];
        $otherEntries = false;
        foreach ($rows as $r) {
            if ((int) $r['entry_id'] === $entryId) {
                $key = (int) $r['line_no'] . '|' . (int) $r['account_id'] . '|' . $r['side'];
                $amounts[$key] = ($amounts[$key] ?? 0.0) + (float) $r['amount'];
            } else {
                $otherEntries = true;
            }
        }
        $lines = [];
        $matched = [];
        foreach ($entry['lines'] as $line) {
            $key = (int) $line['line_no'] . '|' . (int) $line['account_id'] . '|' . $line['side'];
            if (isset($amounts[$key])) {
                $matched[$key] = true;
                $line['amount'] = round($amounts[$key], 2);
                $line['is_red_storno'] = false;
                $lines[] = $line;
            }
        }
        if ($lines === []) {
            return [];
        }
        $entry['lines'] = $lines;
        // Část rozpadu, která s řádkem nesedí, se netiskne; strana na to upozorní poznámkou.
        $entry['origin_mismatch'] = $otherEntries || count($matched) < count($amounts);
        return $this->withAccountsAndDimensions($supplierId, [$entry + ['relation' => 'other_item_origin', 'partial' => true]]);
    }

    /**
     * Platné zaúčtování dokladu pro tisk: z jeho zápisů projde celý řetěz oprav a vrátí jen
     * řádky, které po opravách platí. Sekce Zaúčtování na detailu ukazuje dál vše ({@see forSource}).
     *
     * - Storno (`reversed_by`) zruší celý zápis, storno storna ho zase obnoví; stornovací
     *   zápisy se netisknou.
     * - Oprava dvojice (`journal_pair_reversals`, JournalPairCorrectionService) zruší dvojici
     *   originálu, dokud opravný zápis platí. Z opravného zápisu se tiskne jen nová dvojice
     *   (přeúčtování), ne její stornovací zrcadlo; opravný zápis nese `corrects_document_no`.
     * - Kořen řetězu stejně jako JournalEntryRepository::documentSelection (soupiska).
     *
     * @param list<array<string,mixed>> $entries zápisy dokladu (forSource, forEntryIds, …)
     * @return list<array<string,mixed>>
     */
    public function validOnly(int $supplierId, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $byId = [];
        foreach ($entries as $e) {
            $byId[(int) $e['id']] = $e;
        }
        // Opravy dvojic a storna vedou jen dopředu (originál → opravný zápis / storno), řetěz
        // je krátký; nové zápisy se dočtou po vrstvách (stejně jako listBySourceWithLines).
        $pairReversals = []; // entry_id => pair_no => reversal_entry_id
        $mirrorPairs = [];   // reversal_entry_id => pair_no stornovacího zrcadla => true
        $correctedEntry = []; // reversal_entry_id => entry_id originálu
        // Výřez zápisu původu (ostatní položka ze zůstatku) nese jen řádky položky; jeho opravy
        // a storna by se tiskly celé i s cizími řádky, proto se řetěz za ním nesleduje.
        $frontier = array_keys(array_filter($byId, static fn (array $e): bool => empty($e['partial'])));
        for ($depth = 0; $frontier !== [] && $depth < 20; $depth++) {
            $place = implode(',', array_fill(0, count($frontier), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT entry_id, pair_no, reversal_entry_id, reversal_pair_no FROM journal_pair_reversals
                  WHERE supplier_id = ? AND entry_id IN ({$place})"
            );
            $stmt->execute([$supplierId, ...$frontier]);
            $next = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $reversal = (int) $r['reversal_entry_id'];
                $pairReversals[(int) $r['entry_id']][(int) $r['pair_no']] = $reversal;
                $mirrorPairs[$reversal][(int) $r['reversal_pair_no']] = true;
                $correctedEntry[$reversal] = (int) $r['entry_id'];
                $next[$reversal] = (int) $r['entry_id'];
            }
            foreach ($frontier as $id) {
                if (($byId[$id]['reversed_by'] ?? null) !== null) {
                    $next[(int) $byId[$id]['reversed_by']] = $id;
                }
            }
            $loaded = array_map(
                static fn (array $e): array => $e + ['relation' => $byId[$next[(int) $e['id']]]['relation'] ?? 'own'],
                $this->journal->findMany(array_keys(array_diff_key($next, $byId)), $supplierId),
            );
            foreach ($this->withAccountsAndDimensions($supplierId, $loaded) as $entry) {
                $byId[(int) $entry['id']] = $entry;
            }
            $frontier = array_map(static fn (array $e): int => (int) $e['id'], $loaded);
        }

        $stornoIds = [];
        foreach ($byId as $e) {
            if (($e['reversed_by'] ?? null) !== null) {
                $stornoIds[(int) $e['reversed_by']] = true;
            }
        }
        $active = [];
        $isActive = function (int $id) use (&$isActive, &$active, $byId): bool {
            if (!isset($active[$id])) {
                $active[$id] = true; // pojistka proti cyklu
                $by = $byId[$id]['reversed_by'] ?? null;
                // Storno mimo načtené zápisy (cizí firma, smazané) se bere jako platné.
                $active[$id] = $by === null || (isset($byId[(int) $by]) && !$isActive((int) $by));
            }
            return $active[$id];
        };

        $out = [];
        ksort($byId);
        foreach ($byId as $id => $entry) {
            // Koncept zápisu (posted_at NULL) platné zaúčtování není, stejně jako v soupisce.
            if (isset($stornoIds[$id]) || !$isActive($id) || $entry['posted_at'] === null) {
                continue;
            }
            $lines = array_values(array_filter($entry['lines'], static function (array $line) use ($id, $pairReversals, $mirrorPairs, $isActive): bool {
                $pair = isset($line['pair_no']) ? (int) $line['pair_no'] : null;
                if ($pair === null) {
                    return true;
                }
                if (isset($mirrorPairs[$id][$pair])) {
                    return false;
                }
                $reversal = $pairReversals[$id][$pair] ?? null;
                return $reversal === null || !$isActive($reversal);
            }));
            if ($lines === []) {
                continue;
            }
            $entry['lines'] = $lines;
            if (isset($correctedEntry[$id])) {
                $entry['corrects_document_no'] = (string) ($byId[$correctedEntry[$id]]['document_no'] ?? '');
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    private function withAccountsAndDimensions(int $supplierId, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $accMap = $this->accounts->idToAccountMap($supplierId);
        $lineIds = [];
        foreach ($entries as $entry) {
            foreach ($entry['lines'] as $line) {
                $lineIds[] = (int) $line['id'];
            }
        }
        $lineDims = $this->dimensions->lineDimensions($supplierId, $lineIds);
        foreach ($entries as $i => $entry) {
            $entries[$i]['lines'] = array_map(static function (array $line) use ($accMap, $lineDims): array {
                $acc = $accMap[(int) $line['account_id']] ?? null;
                $line['account_code'] = $acc['code'] ?? null;
                $line['account_name'] = $acc['name'] ?? null;
                $line['dimensions'] = $lineDims[(int) $line['id']] ?? [];
                return $line;
            }, $entry['lines']);
        }
        return $entries;
    }

    /**
     * Faktura krytá ostatní pohledávkou (migrace 2246) vlastní zápis nemá, účtuje ji živý
     * zápis pohledávky. Sekce ho ukáže jen ke čtení, opravuje se v detailu pohledávky.
     *
     * @return list<array<string,mixed>>
     */
    private function otherItemEntries(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT oi.id, oi.document_no FROM invoices i
               JOIN other_items oi ON oi.supplier_id = i.supplier_id AND oi.id = i.other_item_id
              WHERE i.id = ? AND i.supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $item = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($item === false) {
            return [];
        }
        $out = [];
        foreach ($this->journal->listBySourceWithLines($supplierId, 'other_item', (int) $item['id']) as $entry) {
            if ($entry['reversed_by'] !== null || $entry['posted_at'] === null || $entry['source_id'] === null) {
                continue;
            }
            $entry['relation'] = 'other_item';
            $entry['other_item_id'] = (int) $item['id'];
            $entry['other_item_document_no'] = $item['document_no'];
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * Záloha (zálohová PF, proforma) vlastní zápis nemá — zaúčtuje se její úhrada
     * (314/221, 221/324) a zúčtování v konečné faktuře. Prázdná sekce Zaúčtování
     * vypadala jako chyba „nic se nezaúčtovalo", proto se ukážou živé zápisy úhrad
     * (banka, pokladna) a konečné faktury, označené vztahem k záloze.
     *
     * @return list<array<string,mixed>>
     */
    private function advanceEntries(int $supplierId, string $sourceType, int $docId): array
    {
        $pdo = $this->db->pdo();
        if ($sourceType === 'purchase_invoice') {
            $kind = $pdo->prepare('SELECT document_kind FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
            $kind->execute([$docId, $supplierId]);
            if ($kind->fetchColumn() !== 'advance') {
                return [];
            }
            $sources = [
                'bank' => 'SELECT DISTINCT bank_transaction_id FROM payment_matches
                            WHERE supplier_id = ? AND purchase_invoice_id = ? AND bank_transaction_id IS NOT NULL',
                'cash' => 'SELECT id FROM cash_documents WHERE supplier_id = ? AND purchase_invoice_id = ?',
                // Konečná faktura zálohy, i ta, která vyúčtovává víc záloh (PurchaseAdvanceLinks).
                'purchase_invoice' => 'SELECT pi.id FROM (' . PurchaseAdvanceLinks::linksSql((string) $supplierId) . ") l
                            JOIN purchase_invoices pi ON pi.id = l.final_id
                            WHERE pi.supplier_id = ? AND l.advance_id = ? AND pi.status <> 'cancelled'",
            ];
        } else {
            $kind = $pdo->prepare('SELECT invoice_type FROM invoices WHERE id = ? AND supplier_id = ?');
            $kind->execute([$docId, $supplierId]);
            if ($kind->fetchColumn() !== 'proforma') {
                return [];
            }
            $sources = [
                'bank' => 'SELECT DISTINCT bank_transaction_id FROM invoice_payments
                            WHERE supplier_id = ? AND invoice_id = ? AND bank_transaction_id IS NOT NULL',
                'cash' => 'SELECT id FROM cash_documents WHERE supplier_id = ? AND invoice_id = ?',
                'invoice' => "SELECT id FROM invoices
                            WHERE supplier_id = ? AND parent_invoice_id = ? AND invoice_type = 'invoice' AND status <> 'cancelled'",
            ];
        }

        $out = [];
        foreach ($sources as $type => $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$supplierId, $docId]);
            foreach (array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []) as $id) {
                foreach ($this->journal->listBySourceWithLines($supplierId, $type, $id) as $entry) {
                    if ($entry['reversed_by'] !== null || $entry['posted_at'] === null || $entry['source_id'] === null) {
                        continue; // jen živé zaúčtování, historii ukazuje doklad, kterému patří
                    }
                    $entry['relation'] = in_array($type, ['bank', 'cash'], true) ? 'advance_payment' : 'advance_final';
                    $out[] = $entry;
                }
            }
        }
        return $out;
    }

    /**
     * Doplní zápisům úhrady zálohy (`advance_payment` z banky) další doklady, které hradí
     * tatáž bankovní platba (vydané a přijaté faktury). Ostatní položka s platbou spárovanou
     * na fakturu sdílet nejde, alokaci odmítne trigger „Bank evidence is already owned“.
     *
     * Řádek zápisu úhrady nenese vazbu na doklad (jen pořadí a volitelný text), takže
     * řádky jedné zálohy z hromadné platby spolehlivě vybrat nejde. Tisk proto ukáže
     * celý zápis a vyjmenuje ostatní doklady, aby součty nikoho nemátly. Jen pro tisk:
     * sekce Zaúčtování ({@see forSource}) pole nevrací.
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    public function withSharedPayments(int $supplierId, array $entries, string $docType, int $docId): array
    {
        $txIds = [];
        foreach ($entries as $e) {
            if (($e['relation'] ?? null) === 'advance_payment' && $e['source_type'] === 'bank' && $e['source_id'] !== null) {
                $txIds[(int) $e['source_id']] = (int) $e['source_id'];
            }
        }
        if ($txIds === []) {
            return $entries;
        }
        $txIds = array_values($txIds);
        $in = implode(',', array_fill(0, count($txIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT m.tx, m.doc_type, m.doc_id,
                    " . DocumentEntryNumber::sql('m.doc_type', 'm.doc_id', 'm.supplier_id') . " AS no
               FROM (SELECT pm.bank_transaction_id AS tx, pm.supplier_id,
                            IF(pm.invoice_id IS NOT NULL, 'invoice', 'purchase_invoice') AS doc_type,
                            COALESCE(pm.invoice_id, pm.purchase_invoice_id) AS doc_id
                       FROM payment_matches pm
                      WHERE pm.supplier_id = ? AND pm.bank_transaction_id IN ({$in})
                     UNION
                     SELECT ip.bank_transaction_id, ip.supplier_id, 'invoice', ip.invoice_id
                       FROM invoice_payments ip
                      WHERE ip.supplier_id = ? AND ip.bank_transaction_id IN ({$in})) m
              WHERE m.doc_id IS NOT NULL AND NOT (m.doc_type = ? AND m.doc_id = ?)
           ORDER BY m.tx, NULLIF(no, '') IS NULL, no, m.doc_id"
        );
        $stmt->execute([$supplierId, ...$txIds, $supplierId, ...$txIds, $docType, $docId]);
        $shared = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $shared[(int) $r['tx']][] = $r['no'] !== null && $r['no'] !== ''
                ? (string) $r['no']
                : 'doklad bez čísla';
        }
        foreach ($entries as &$e) {
            if (($e['relation'] ?? null) === 'advance_payment' && $e['source_type'] === 'bank' && isset($shared[(int) $e['source_id']])) {
                $e['shared_with'] = $shared[(int) $e['source_id']];
            }
        }
        unset($e);
        return $entries;
    }
}
