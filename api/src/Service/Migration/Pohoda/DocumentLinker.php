<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\PohodaImportRepository;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Shared\JournalEntryLinker;
use MyInvoice\Service\Migration\Shared\ReconciliationTolerance;
use MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceLink;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Provázání převedených dokladů s převedeným deníkem a úhrad s doklady.
 *
 * Zaúčtování se nepřepočítává: zápis z Pohody dostane `source_id` = id dokladu a vazbu
 * v `journal_entry_document_links` (u banky id pohybu). Páruje se podle čísla dokladu,
 * které nese doklad i řádek deníku (`act:number`).
 *
 * Úhrady nese Pohoda přímo u dokladu (`liquidations`): číslo bankovního nebo pokladního
 * dokladu, datum a částku. Párování je proto přesné - žádné odhadování podle částky.
 */
final class DocumentLinker
{
    public const STEP_LINK = 'link';
    public const STEP_PAYMENTS = 'payments';

    /** Poznámka platby `settlement`, která dorovnává uhrazenou částku podle POHODY ({@see settleIssuedRemainders()}). */
    public const REMAINDER_NOTE = 'Převzato z POHODY, dorovnání úhrady';

    /** Pohyb a zápis se stejným číslem dokladu dál od sebe než půl roku jsou různé doklady. */
    private const SAME_BANK_NUMBER_SECONDS = 183 * 86400;

    private readonly JournalEntryLinker $entries;

    public function __construct(
        private readonly Connection $db,
        private readonly PohodaImportRepository $map,
        private readonly OtherItemService $otherItems,
        private readonly PohodaPriorYearPayments $priorYear,
        private readonly DocumentLockService $locks,
        private readonly FiledVatPeriodLookup $filed,
    ) {
        $this->entries = new JournalEntryLinker($db, 'Pohody');
    }

    public function link(PohodaContext $ctx): void
    {
        $p = $ctx->protocol;
        $index = $this->journalIndex($ctx->supplierId, inScope: fn (string $date): bool => !$ctx->skipsDate($date));
        $linkedEntryIds = [];
        $unbooked = [
            'invoice' => $this->unbookedIds('invoices', $ctx->supplierId),
            'purchase_invoice' => $this->unbookedIds('purchase_invoices', $ctx->supplierId),
        ];
        // Pohyby se stejným číslem dokladu (platební brána: úhrada, poplatek a odvod netto)
        // mají v deníku Pohody jediný zápis a vlastnit ho může jen jeden z nich. Dostane ho
        // pohyb, kterým Pohoda hradí doklad - jinak by úhrada faktury zůstala mezi
        // nezaúčtovanými pohyby, ačkoli její zápis v deníku je.
        $paying = PohodaBankJournal::paying($ctx);
        // Pohyb bez vlastního řádku v deníku POHODY mezi pohyby téhož čísla (celý výpis pod
        // jedním číslem, předkontace „Nevím") zápis čísla nedostane ({@see bankEntries()}).
        $bankRows = PohodaBankJournal::byMovement($ctx);
        $this->releaseUnbooked($ctx, array_filter($bankRows, static fn (array $rows): bool => $rows === []), $index[PohodaJournal::BANK] ?? []);
        $this->warnOppositeDirection($ctx, $bankRows);
        $bankDocs = [];
        foreach ($ctx->bankTransactions as $number => $txs) {
            usort($txs, static fn (array $a, array $b): int => isset($paying[$b['id']]) <=> isset($paying[$a['id']]));
            foreach ($txs as $tx) {
                $bankDocs[$number . '#' . $tx['date'] . '#' . $tx['id']] = $tx['id'];
            }
        }
        $year = $ctx->year();
        $yearStart = $ctx->calendar->periodStart($year);
        $orphans = [];
        $orphanCandidates = [];
        $openingAdvances = [];
        $renumbered = [
            PohodaJournal::COMMITMENT => ['table' => 'purchase_invoices'],
            PohodaJournal::RECEIVABLE => ['table' => 'invoices'],
        ];
        foreach ([
            [PohodaJournal::RECEIVED, 'purchase_invoice', 'purchase_invoice', $ctx->purchaseInvoices, null],
            [PohodaJournal::COMMITMENT, 'manual', 'purchase_invoice', $ctx->commitments, 'purchase_invoice'],
            [PohodaJournal::ISSUED, 'invoice', 'invoice', $ctx->issuedInvoices, null],
            [PohodaJournal::RECEIVABLE, 'manual', 'invoice', $ctx->receivables, 'invoice'],
            [PohodaJournal::INTERNAL, 'manual', 'invoice', $ctx->internalSales, 'invoice'],
            [PohodaJournal::INTERNAL, 'manual', 'purchase_invoice', $ctx->internalPurchases, 'purchase_invoice'],
            [PohodaJournal::CASH, 'cash', 'cash', $ctx->cashDocuments, null],
            [PohodaJournal::BANK, 'bank', 'bank', $bankDocs, null],
        ] as [$source, $sourceType, $docType, $docs, $retype]) {
            foreach ($docs as $docKey => $docId) {
                [$number, $date] = array_pad(explode('#', (string) $docKey, 3), 2, null);
                // Číselné řady POHODY (pokladna, banka, faktury bez roku v řadě) se v každé
                // agendě opakují: zápisy čísla z jiné agendy patří jinému dokladu. Pohyb banky
                // bere jen zápisy své agendy stejně jako {@see bankBooking()}, ostatní doklady
                // zápisy jiné agendy jen tehdy, když jejich agenda žádný nemá (doklad minulého
                // období převzatý do agendy, zaúčtovaný minulou agendou).
                $all = $index[$source][$number] ?? [];
                if ($all === [] && isset($renumbered[$source])) {
                    // Ostatní pohledávka či závazek přečíslovaný po zaúčtování: zápis nese původní číslo.
                    $renumbered[$source]['dates'] ??= $this->documentDates($ctx->supplierId, $renumbered[$source]['table'], array_values($docs));
                    $all = $this->freeEntries($ctx->supplierId, PohodaJournal::renumberedEntries($index[$source] ?? [], (string) $number,
                        $renumbered[$source]['dates'][(int) $docId] ?? [], $docs));
                    if ($all !== []) {
                        $p->count(self::STEP_LINK, 'renumbered_entry');
                    }
                }
                $entries = self::agendaEntries($all, $year, $yearStart, $docType === 'bank', $ctx->previousYear());
                if (count($entries) < count($all)) {
                    $this->dropForeignLinks($ctx->supplierId, $retype ?? $sourceType, $docType, (int) $docId,
                        array_values(array_diff(array_column($all, 'id'), array_column($entries, 'id'))));
                }
                if ($docType === 'bank') {
                    $entries = self::bankEntries($ctx, $entries, (string) $number, $date, (int) $docId, $bankRows);
                }
                $entryIds = array_column($entries, 'id');
                if ($entryIds === []) {
                    if (isset($ctx->previousPeriod[$docType . '|' . $docId])) {
                        $p->count(self::STEP_LINK, 'previous_period');
                        if ($docType === 'purchase_invoice' && $this->isAdvance((int) $docId)) {
                            $openingAdvances[(int) $docId] = true;
                        } elseif (isset($ctx->previousPeriodUnbooked[$docType . '|' . $docId])) {
                            // Zálohový list minulého roku bez zaúčtování: počáteční stav 311 ho
                            // nenese (zaplacená záloha je v PS 324), saldokonto 311 by ho jinak
                            // ukázalo jako neuhrazenou pohledávku. Vazba z dřívějšího převodu se ruší.
                            $this->unlinkOpening($ctx, $docType, (int) $docId);
                            $p->count(self::STEP_LINK, 'previous_period_unbooked');
                        } else {
                            $this->linkOpening($ctx, $docType, (int) $docId);
                        }
                    } elseif ($docType === 'cash' && isset($ctx->openingCash[(int) $docId])) {
                        // Pokladní doklad počátečního stavu: zápis nemá, naváže se na otevírací zápis níže.
                    } elseif (isset($unbooked[$docType][$docId])) {
                        $p->count(self::STEP_LINK, 'unbooked');
                    } elseif ($docType === 'bank') {
                        // Pohyb s předkontací „Nevím" - řeší ho krok úhrad ({@see UnbookedBankPayments}).
                        $p->count(self::STEP_LINK, 'unbooked_bank');
                    } else {
                        $orphanCandidates[] = ['type' => $docType, 'document_no' => $number, 'id' => $docId];
                    }
                    continue;
                }
                $new = $this->entries->attach($ctx->supplierId, $ctx->userOrNull(), $retype ?? $sourceType, $sourceType, $docType, $docId, $entryIds);
                foreach ($entryIds as $entryId) {
                    $linkedEntryIds[$entryId] = true;
                }
                $p->count(self::STEP_LINK, $new ? 'linked' : 'existing');
            }
        }
        $this->linkOpeningAdvances($ctx, array_keys($openingAdvances));
        foreach (array_keys($ctx->openingCash) as $cashId) {
            if ($this->linkOpening($ctx, 'cash', (int) $cashId)) {
                $p->count(self::STEP_LINK, 'opening_cash');
            }
        }
        // Doklad s nulovou částkou bez zápisu (v POHODĚ opravený „omyl", prázdný doklad) není
        // co zaúčtovat: protokol ho vypíše zvlášť, mezi doklady k doúčtování nepatří.
        $zero = $this->zeroTotalDocuments($ctx->supplierId, $orphanCandidates);
        $zeroDocuments = [];
        $zeroCount = 0;
        foreach ($orphanCandidates as $candidate) {
            if (isset($zero[$candidate['type'] . '|' . $candidate['id']])) {
                if (count($zeroDocuments) < ImportProtocol::LIST_LIMIT) {
                    $zeroDocuments[] = $candidate;
                }
                $zeroCount++;
                $p->count(self::STEP_LINK, 'zero_without_entry');
                continue;
            }
            if (count($orphans) < ImportProtocol::LIST_LIMIT) {
                $orphans[] = $candidate;
            }
            $p->count(self::STEP_LINK, 'orphans');
        }
        if ($zeroDocuments !== []) {
            $shown = array_slice(array_column($zeroDocuments, 'document_no'), 0, 20);
            $p->info(self::STEP_LINK, 'zero_documents_without_entry', sprintf(
                'Vynechané nulové doklady: %d dokladů s nulovou částkou nemá v deníku Pohody zápis (typicky opravený omyl nebo prázdný doklad). '
                . 'Převedené jsou, zaúčtovat u nich nic není: %s%s.',
                $zeroCount, implode(', ', $shown), $zeroCount > count($shown) ? ', …' : '',
            ), ['documents' => array_slice($zeroDocuments, 0, 50)]);
        }
        $p->set('orphans', $orphans);
        if ($orphans !== []) {
            $p->warn(self::STEP_LINK, 'orphan_documents', count($orphans) . ' dokladů nemá v deníku Pohody zápis se stejným číslem. '
                . 'Nejsou zaúčtované; zaúčtujte je ručně nebo v Účetnictví → Doúčtovat doklady.', ['documents' => array_slice($orphans, 0, 50)]);
        }
        $this->linkAdvances($ctx);
        $this->linkTaxDocumentsToAdvances($ctx);
        $this->entries->refreshDescriptions($ctx->supplierId, $p, self::STEP_LINK, entryIds: array_keys($linkedEntryIds));
        $p->finish(self::STEP_LINK);
    }

    /**
     * Čerpání zálohy konečnou fakturou: POHODA odečítá zálohu položkou konečné faktury
     * s odkazem na zálohový doklad (`invoiceAdvancePaymentItem/sourceDocument`). Bez vazby
     * v MyÚčtu (`advance_purchase_invoice_id`, u vydaných `parent_invoice_id`) saldokonto
     * 314/324 nepozná, že je záloha vyúčtovaná, a drží ji otevřenou v plné výši.
     *
     * Faktura, která odečítá právě jednu dosud nevázanou zálohu, dostane vazbu na
     * dokladu. Ostatní čerpání přijatých záloh (vyúčtování více záloh jednou fakturou,
     * záloha čerpaná postupně víc fakturami) jde do `purchase_advance_deductions`
     * s částkou čerpanou ze zálohového účtu (u plátce základ, DPH čerpá DDKP).
     * U vydaných faktur takové čerpání zůstává v protokolu k ruční kontrole.
     * Existující vazbu převod nepřepisuje a opakovaný převod nic nezdvojí.
     */
    private function linkAdvances(PohodaContext $ctx): void
    {
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        foreach ([
            [PohodaImportRepository::KIND_PURCHASE_INVOICE, ['received', 'commitment'], ['received_advance', 'received_proforma'], 'purchase_invoices', 'advance_purchase_invoice_id'],
            [PohodaImportRepository::KIND_INVOICE, ['issued', 'receivable'], ['issued_advance', 'issued_proforma'], 'invoices', 'parent_invoice_id'],
        ] as [$kind, $finalAgendas, $advanceAgendas, $table, $column]) {
            $byNumber = [];
            $finals = $this->map->all($ctx->supplierId, $kind);
            foreach ($finals as $key => $id) {
                [$agenda, $number, $date] = array_pad(explode('|', (string) $key, 3), 3, '');
                if (in_array($agenda, $advanceAgendas, true) && !$ctx->skipsDate($date)) {
                    $byNumber[$number][] = (int) $id;
                }
            }
            if ($byNumber === []) {
                continue;
            }
            $purchase = $table === 'purchase_invoices';
            $taken = $pdo->prepare("SELECT 1 FROM {$table} WHERE supplier_id = ? AND {$column} = ? LIMIT 1");
            $set = $pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE id = ? AND supplier_id = ? AND {$column} IS NULL");
            $current = $pdo->prepare("SELECT {$column} FROM {$table} WHERE id = ? AND supplier_id = ?");
            $deduct = $pdo->prepare(
                'INSERT IGNORE INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, created_by) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($finalAgendas as $agenda) {
                foreach ($ctx->export->records($agenda, 'invoice') as $record) {
                    $header = PohodaXml::get($record, 'invoiceHeader');
                    $number = PohodaXml::text($header, 'number/numberRequested');
                    $accounting = PohodaXml::date($header, 'dateAccounting');
                    $issue = PohodaXml::date($header, 'date') ?? $accounting;
                    if ($ctx->skipsDate($accounting ?? $issue)) {
                        continue;
                    }
                    $finalId = $finals[$agenda . '|' . $number . '|' . $issue] ?? null;
                    $finalIds = $finalId === null ? [] : [(int) $finalId];
                    $advances = [];
                    foreach (PohodaXml::all($record, 'invoiceDetail/invoiceAdvancePaymentItem') as $item) {
                        $ref = PohodaXml::text($item, 'sourceDocument/number');
                        if ($ref === '' || count($byNumber[$ref] ?? []) !== 1) {
                            continue;
                        }
                        $vat = PohodaXml::num($item, 'homeCurrency/priceVAT');
                        $amount = abs(abs($vat) >= 0.005 ? PohodaXml::num($item, 'homeCurrency/price') : PohodaXml::num($item, 'homeCurrency/priceSum'));
                        $advances[$ref] = ['id' => $byNumber[$ref][0], 'amount' => round(($advances[$ref]['amount'] ?? 0.0) + $amount, 2)];
                    }
                    if ($advances === [] || count($finalIds) !== 1) {
                        continue;
                    }
                    $finalId = $finalIds[0];
                    $current->execute([$finalId, $ctx->supplierId]);
                    $linked = $current->fetchColumn();
                    if (count($advances) === 1) {
                        $advance = reset($advances);
                        if ($linked !== false && $linked !== null && (int) $linked === $advance['id']) {
                            continue;
                        }
                        $taken->execute([$ctx->supplierId, $advance['id']]);
                        if (($linked === null || $linked === false) && $taken->fetchColumn() === false) {
                            $set->execute([$advance['id'], $finalId, $ctx->supplierId]);
                            if ($set->rowCount() > 0) {
                                $p->count(self::STEP_LINK, 'advance_linked');
                            }
                            continue;
                        }
                    }
                    if (!$purchase) {
                        $p->count(self::STEP_LINK, 'advance_multiple');
                        // Deník se symboly: čerpání doplní {@see inferIssuedAdvanceDeductions()} podle symbolu zálohy.
                        $hasPairing ??= $this->db->pdo()->query('SELECT 1 FROM journal_line_pairing WHERE supplier_id = ' . (int) $ctx->supplierId . ' LIMIT 1')->fetchColumn() !== false;
                        if ($hasPairing) {
                            continue;
                        }
                        $p->warn(self::STEP_LINK, 'advance_multiple', "Doklad {$number} čerpá zálohy " . implode(', ', array_keys($advances)) . ', které MyÚčto u vydané faktury neumí navázat; čerpání zkontrolujte ručně.', ['document_no' => $number]);
                        continue;
                    }
                    foreach ($advances as $advance) {
                        if ((int) $linked === $advance['id'] || $advance['amount'] < 0.01) {
                            continue;
                        }
                        $deduct->execute([$ctx->supplierId, $finalId, $advance['id'], number_format($advance['amount'], 2, '.', ''), $ctx->userOrNull()]);
                        if ($deduct->rowCount() > 0) {
                            $p->count(self::STEP_LINK, 'advance_deductions');
                        }
                    }
                }
            }
        }
    }

    /**
     * Daňový doklad k přijaté platbě (DDKP, v POHODĚ interní doklad) s vazbou na zálohový
     * doklad: dostane rodiče (`parent_purchase_invoice_id`, u vydaných `parent_invoice_id`).
     * DDKP čerpá DPH zálohy ze zálohového účtu; bez vazby ho saldokonto bere jako
     * samostatný a záloha zůstává otevřená o daň.
     *
     * Rozhoduje úhrada zálohy, ke které POHODA DDKP vystavila (`Uhrady.RefDD`,
     * {@see linkTaxDocumentByPayment()}). Text DDKP s číslem zálohy je jen záložní cesta pro
     * DDKP, ke kterému žádná úhrada nevede; POHODA ho u přečíslovaných záloh a splátek nechává
     * zastaralý. Přijatý DDKP, který nenaváže ani text, dostane zálohu podle dalších klíčů
     * ({@see linkPurchaseTaxDocumentsByKeys()}). Vydané DDKP je nemají: vydaný DDKP váže
     * k záloze i platbu (`invoice_payments.tax_document_invoice_id`), odhad podle částky
     * a data by ji navázal bez úhrady z POHODY.
     */
    private function linkTaxDocumentsToAdvances(PohodaContext $ctx): void
    {
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        $this->locks->reset();
        $hasRefDD = $ctx->export->hasTaxDocumentPaymentRefs();
        $byText = 0;
        $byKeys = 0;
        $seen = 0;
        $unlinked = 0;
        // Úhrady s DDKP ze všech řádků `Uhrady`, i odfiltrovaných rokem a k zálohám mimo export:
        // takový DDKP se podle textu nenaváže nikdy, ani na jinou zálohu se stejným číslem.
        $refTargets = $ctx->export->taxDocumentPaymentRefs();
        $byRefDD = [];
        $paymentSources = [];
        foreach ($ctx->liquidations as $l) {
            if (($l['tax_document_ref'] ?? '') !== '') {
                $byRefDD[$l['tax_document_ref']][] = $l;
            }
            if ($l['doc'] === 'invoice' && ($l['source_id'] ?? '') !== '') {
                $source = $l['agenda'] . '|' . $l['source_id'];
                $paymentSources[$l['id']][$source] = ($paymentSources[$l['id']][$source] ?? 0) + 1;
            }
        }
        foreach ([
            [PohodaImportRepository::KIND_PURCHASE_INVOICE, 'purchase_invoice', 'receivedAdvanceInvoice', ['received_advance', 'received_proforma'], 'purchase_invoices', 'parent_purchase_invoice_id', 'document_kind', 'vendor_id', 'advance'],
            [PohodaImportRepository::KIND_INVOICE, 'invoice', 'issuedAdvanceInvoice', ['issued_advance', 'issued_proforma'], 'invoices', 'parent_invoice_id', 'invoice_type', 'client_id', 'proforma'],
        ] as [$kind, $docType, $linkAgenda, $advanceAgendas, $table, $column, $kindColumn, $partner, $advanceKind]) {
            $advances = [];
            $advanceNumbers = [];
            $taxDocuments = $this->map->all($ctx->supplierId, $kind);
            foreach ($taxDocuments as $key => $id) {
                [$agenda, $number, $date] = array_pad(explode('|', (string) $key, 3), 3, '');
                if (in_array($agenda, $advanceAgendas, true)) {
                    $advanceNumbers[(int) $id] = $number;
                    if (!$ctx->skipsDate($date)) {
                        $advances[$number][] = (int) $id;
                    }
                }
            }
            if ($taxDocuments === [] || ($advances === [] && $refTargets === [])) {
                continue;
            }
            $claimed = [];
            foreach ($refTargets as $targets) {
                foreach ($targets as $target) {
                    if ($target['doc'] === $docType) {
                        $claimed += array_fill_keys($advances[$target['number']] ?? [], true);
                    }
                }
            }
            foreach ($byRefDD as $payments) {
                foreach ($payments as $l) {
                    if ($l['doc'] === $docType) {
                        $claimed[(int) $l['id']] = true;
                    }
                }
            }
            $c = ['doc' => $docType, 'table' => $table, 'column' => $column, 'kind' => $kindColumn, 'partner' => $partner, 'advance_kind' => $advanceKind];
            $set = $pdo->prepare(
                "UPDATE {$table} t JOIN {$table} a ON a.supplier_id = t.supplier_id AND a.id = ?
                    SET t.{$column} = a.id
                  WHERE t.id = ? AND t.supplier_id = ? AND t.{$column} IS NULL AND t.{$kindColumn} = 'tax_document'
                    AND t.status <> 'cancelled' AND a.status <> 'cancelled'"
            );
            $same = $pdo->prepare(
                "SELECT 1 FROM {$table} t JOIN {$table} a ON a.supplier_id = t.supplier_id AND a.id = ?
                  WHERE t.id = ? AND t.supplier_id = ? AND t.{$partner} = a.{$partner} AND ABS(t.total_with_vat - a.total_with_vat) < 0.01"
            );
            $seenIds = [];
            $byPayment = [];
            foreach ($ctx->export->records('internal', 'intDoc') as $record) {
                $header = PohodaXml::get($record, 'intDocHeader');
                $number = PohodaXml::text($header, 'number/numberRequested');
                $accounting = PohodaXml::date($header, 'dateAccounting');
                $issue = PohodaXml::date($header, 'date') ?? $accounting;
                $taxDocumentId = $taxDocuments['internal|' . $number . '|' . $issue] ?? null;
                if ($taxDocumentId === null || $ctx->skipsDate($accounting ?? $issue)) {
                    continue;
                }
                $seen++;
                $seenIds[] = (int) $taxDocumentId;
                $pohodaId = PohodaXml::text($header, 'id');
                if (isset($refTargets[$pohodaId])) {
                    $byPayment[(int) $taxDocumentId] = true;
                    $this->linkTaxDocumentByPayment($ctx, $c, (int) $taxDocumentId, $number, $refTargets[$pohodaId], $byRefDD[$pohodaId] ?? [], $advanceNumbers, $paymentSources);
                    continue;
                }
                $refs = [];
                foreach (PohodaXml::all($record, 'linkedDocuments/link') as $link) {
                    $ref = PohodaXml::text($link, 'sourceDocument/number');
                    if (PohodaXml::text($link, 'sourceAgenda') === $linkAgenda && count($advances[$ref] ?? []) === 1) {
                        $refs[$ref] = $advances[$ref][0];
                    }
                }
                // DDKP bez úhrady s RefDD (ruční, k záloze jiného roku, starší export): číslo zálohy
                // z textu, který POHODA generuje ({@see self::advanceNumberFromText()}), jen u téhož
                // partnera a téže částky. Text lze přepsat, proto má RefDD přednost: záloha, ke které
                // už DDKP váže úhrada, další DDKP podle textu nedostane.
                $textRef = $refs === [] ? self::advanceNumberFromText(PohodaXml::text($header, 'text')) : null;
                if ($textRef !== null && count($advances[$textRef] ?? []) === 1 && !isset($claimed[$advances[$textRef][0]])) {
                    $candidate = $advances[$textRef][0];
                    $same->execute([$candidate, $taxDocumentId, $ctx->supplierId]);
                    if ($same->fetchColumn() !== false) {
                        $refs[$textRef] = $candidate;
                    }
                }
                if (count($refs) !== 1) {
                    continue;
                }
                $set->execute([reset($refs), $taxDocumentId, $ctx->supplierId]);
                if ($set->rowCount() > 0) {
                    $p->count(self::STEP_LINK, 'tax_document_advance_linked');
                    if ($textRef !== null) {
                        $byText++;
                    }
                }
            }
            if ($docType === 'purchase_invoice') {
                $byKeys += $this->linkPurchaseTaxDocumentsByKeys($ctx, array_values(array_diff($seenIds, array_keys($byPayment))));
            }
            if (!$hasRefDD && $seenIds !== []) {
                foreach (array_chunk($seenIds, 1000) as $chunk) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ? AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND {$column} IS NULL");
                    $stmt->execute([$ctx->supplierId, ...$chunk]);
                    $unlinked += (int) $stmt->fetchColumn();
                }
            }
        }
        if (!$hasRefDD && $seen > 0 && $ctx->export->hasMdbAccounting()) {
            $p->warn(self::STEP_LINK, 'tax_document_refs_missing', 'Export POHODY je z dřívější verze exportního skriptu a nenese vazbu daňových dokladů k platbě (DDKP) na úhradu zálohy. '
                . "Z {$seen} DDKP se v tomto převodu podle textu navázalo {$byText}, podle úhrady nebo čísla dokladu dodavatele {$byKeys}, bez vazby na zálohu zůstává {$unlinked}. "
                . 'Pro přesné párování (i u záloh placených po částech) vyexportujte data aktuálním skriptem z průvodce převodu a převod spusťte znovu.',
                ['count' => $seen, 'by_text' => $byText, 'by_keys' => $byKeys, 'unlinked' => $unlinked]);
        }
    }

    /**
     * Přijaté DDKP bez vazby z úhrady (`RefDD`), z odkazu v dokladu ani z ověřeného textu:
     * záloha podle {@see PurchaseTaxDocumentAdvanceMatcher} (číslo zálohy v textu s částkou
     * úhrady, stejné číslo dokladu dodavatele, dodavatel + částka + datum úhrady zálohy
     * z POHODY). Nejednoznačné a záporné DDKP zůstanou bez vazby v protokolu. Stejné pravidlo
     * doplňuje vazby už převedeným firmám ({@see PohodaPurchaseTaxDocumentLinkRepair}).
     *
     * @param list<int> $taxDocumentIds DDKP z tohoto převodu
     * @return int počet nových vazeb
     */
    private function linkPurchaseTaxDocumentsByKeys(PohodaContext $ctx, array $taxDocumentIds): int
    {
        $p = $ctx->protocol;
        $links = new PurchaseTaxDocumentAdvanceLink($this->db);
        $docs = array_values(array_filter($links->taxDocuments($ctx->supplierId, $taxDocumentIds),
            static fn (array $d): bool => $d['status'] !== 'draft'));
        if ($docs === []) {
            return 0;
        }
        // Úhrady záloh z POHODY: převod je do databáze zapíše až v kroku úhrad.
        $payments = [];
        foreach ($ctx->liquidations as $l) {
            if ($l['doc'] === 'purchase_invoice' && ($l['date'] ?? null) !== null && abs((float) $l['amount']) >= 0.005) {
                $payments[(int) $l['id']][] = ['date' => (string) $l['date'], 'amount' => abs(round((float) $l['amount'], 2))];
            }
        }
        $advances = $links->advances($ctx->supplierId, array_column($docs, 'vendor_id'), $payments);
        $match = (new PurchaseTaxDocumentAdvanceMatcher())->match($docs, $advances);
        $docNumbers = array_column($docs, 'number', 'id');
        $advanceNumbers = array_column($advances, 'number', 'id');
        $linked = 0;
        foreach ($match['links'] as $l) {
            $number = (string) ($docNumbers[$l['tax_document_id']] ?? '');
            $advance = (string) ($advanceNumbers[$l['advance_id']] ?? '');
            $context = ['document_no' => $number, 'advance_no' => $advance, 'key' => $l['key']];
            try {
                $links->link($ctx->supplierId, $l['tax_document_id'], $l['advance_id']);
            } catch (PurchaseAdvanceLinkException $e) {
                $p->warn(self::STEP_LINK, 'tax_document_advance_rejected', "DDKP {$number} k záloze {$advance} převod nenavázal: {$e->getMessage()}", $context);
                continue;
            }
            $linked++;
            $p->count(self::STEP_LINK, 'tax_document_advance_linked');
            $p->count(self::STEP_LINK, 'tax_document_advance_by_' . $l['key']);
            $p->info(self::STEP_LINK, 'tax_document_advance_by_key', "DDKP {$number} převod navázal na zálohu {$advance} podle klíče: "
                . PurchaseTaxDocumentAdvanceMatcher::describe($l['key']) . '.', $context);
        }
        foreach ($match['ambiguous'] as $a) {
            $number = (string) ($docNumbers[$a['tax_document_id']] ?? '');
            $candidates = array_map(static fn (int $id): string => (string) ($advanceNumbers[$id] ?? $id), $a['advance_ids']);
            $p->warn(self::STEP_LINK, 'tax_document_advance_ambiguous', "DDKP {$number} nelze navázat na zálohu jednoznačně ({$a['reason']}: " . implode(', ', $candidates)
                . '). DDKP zůstal bez vazby; zálohu vyberte v detailu DDKP.', ['document_no' => $number, 'advances' => $candidates, 'key' => $a['key']]);
        }
        foreach ($match['negative'] as $n) {
            $number = (string) ($docNumbers[$n['tax_document_id']] ?? '');
            $hints = array_map(static fn (int $id): string => (string) ($advanceNumbers[$id] ?? $id), $n['hint_advance_ids']);
            $p->warn(self::STEP_LINK, 'tax_document_negative_unlinked', "Záporný (opravný) DDKP {$number} převod na zálohu nenavázal: kromě stejného čísla dokladu dodavatele "
                . 'není jeho záloha jistá' . ($hints !== [] ? ' (text odkazuje na ' . implode(', ', $hints) . ')' : '') . '. Zkontrolujte ho a případně navažte v detailu DDKP.',
                ['document_no' => $number, 'advances' => $hints]);
        }
        return $linked;
    }

    /**
     * DDKP, ke kterému vede úhrada zálohy v POHODĚ (`Uhrady.RefDD`): rodičem je záloha té
     * úhrady, u vydané zálohy si DDKP zapamatuje i úhradu pro vazbu platby
     * ({@see linkIssuedPaymentTaxDocument()}). Co převod jednoznačně navázat nemůže (záloha
     * mimo převod, víc záloh či plateb, jiný partner, storno), ohlásí a nechá být.
     *
     * Vazbu na jinou zálohu (starší převod podle zastaralého textu) přepíše jen tehdy, když
     * DDKP i obě zálohy vytvořil převod a DDKP neleží v podaném ani uzavřeném období.
     *
     * @param array{doc:string,table:string,column:string,kind:string,partner:string,advance_kind:string} $c
     * @param list<array{doc:string,advance:string,number:string}> $targets zálohy úhrad s tímto DDKP podle POHODY
     * @param list<array<string,mixed>> $payments úhrady převedených záloh s tímto DDKP
     * @param array<int,string> $advanceNumbers zálohy z převodu: id => číslo
     * @param array<int,array<string,int>> $paymentSources id vydané zálohy => agenda|id dokladu úhrady => počet úhrad
     */
    private function linkTaxDocumentByPayment(PohodaContext $ctx, array $c, int $taxDocumentId, string $number, array $targets, array $payments, array $advanceNumbers, array $paymentSources): void
    {
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        $targetNumbers = array_values(array_unique(array_column($targets, 'number')));
        if (count(array_unique(array_column($targets, 'advance'))) > 1 || count(array_unique(array_column($payments, 'id'))) > 1) {
            $p->warn(self::STEP_LINK, 'tax_document_multiple_advances', "DDKP {$number} patří podle úhrad v POHODĚ k více zálohám (" . implode(', ', $targetNumbers) . '). '
                . 'MyÚčto váže DDKP jen k jedné záloze, vazbu na zálohu ani na platby převod nevytvořil; doplňte ji ručně.',
                ['document_no' => $number, 'advances' => $targetNumbers]);
            return;
        }
        $payments = array_values(array_filter($payments, static fn (array $l): bool => $l['doc'] === $c['doc']));
        if ($targets[0]['doc'] !== $c['doc'] || $payments === []) {
            $p->warn(self::STEP_LINK, 'tax_document_advance_missing', "DDKP {$number} patří podle úhrady v POHODĚ k záloze {$targetNumbers[0]}, která v převodu není "
                . '(chybí v exportu, je z jiného roku nebo jiného druhu). DDKP zůstal bez vazby na zálohu.',
                ['document_no' => $number, 'advance_no' => $targetNumbers[0]]);
            return;
        }
        $advanceId = (int) $payments[0]['id'];
        $advanceNumber = (string) $payments[0]['number'];
        ['table' => $table, 'column' => $column, 'kind' => $kind, 'partner' => $partner] = $c;
        $state = $pdo->prepare(
            "SELECT t.{$column} AS parent, cp.varsymbol AS parent_number, t.status AS td_status, a.status AS advance_status,
                    t.{$kind} AS td_kind, a.{$kind} AS advance_kind, t.{$partner} = a.{$partner} AS same_partner,
                    t.issue_date, t.tax_date
               FROM {$table} t
               JOIN {$table} a ON a.supplier_id = t.supplier_id AND a.id = ?
               LEFT JOIN {$table} cp ON cp.supplier_id = t.supplier_id AND cp.id = t.{$column}
              WHERE t.supplier_id = ? AND t.id = ?"
        );
        $state->execute([$advanceId, $ctx->supplierId, $taxDocumentId]);
        $row = $state->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        if ($row['td_kind'] !== 'tax_document' || $row['advance_kind'] !== $c['advance_kind'] || (int) $row['same_partner'] !== 1) {
            $p->warn(self::STEP_LINK, 'tax_document_advance_mismatch', "DDKP {$number} patří podle úhrady v POHODĚ k záloze {$advanceNumber}, doklady se ale v MyÚčtu liší partnerem nebo druhem dokladu. "
                . 'DDKP zůstal bez vazby na zálohu.', ['document_no' => $number, 'advance_no' => $advanceNumber]);
            return;
        }
        if ($row['td_status'] === 'cancelled' || $row['advance_status'] === 'cancelled') {
            $p->warn(self::STEP_LINK, 'tax_document_advance_cancelled', "DDKP {$number} nebo jeho záloha {$advanceNumber} je stornovaná, vazbu DDKP na zálohu převod nevytvořil.",
                ['document_no' => $number, 'advance_no' => $advanceNumber]);
            return;
        }
        $parent = $row['parent'] === null ? null : (int) $row['parent'];
        if ($parent === null) {
            $set = $pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE id = ? AND supplier_id = ? AND {$column} IS NULL");
            $set->execute([$advanceId, $taxDocumentId, $ctx->supplierId]);
            if ($set->rowCount() > 0) {
                $p->count(self::STEP_LINK, 'tax_document_advance_linked');
            }
        } elseif ($parent !== $advanceId) {
            $current = $advanceNumbers[$parent] ?? (string) ($row['parent_number'] ?? '');
            $reason = !isset($advanceNumbers[$parent], $advanceNumbers[$advanceId]) ? 'současnou vazbu nevytvořil převod' : $this->periodLockReason($ctx->supplierId, $c['doc'], $row);
            if ($reason !== null) {
                $p->warn(self::STEP_LINK, 'tax_document_advance_conflict', "DDKP {$number} je navázaný na zálohu {$current}, podle úhrady v POHODĚ ale patří k záloze {$advanceNumber}. "
                    . "Vazbu převod nezměnil ({$reason}); zkontrolujte ji ručně.", ['document_no' => $number, 'advance_no' => $advanceNumber, 'linked_advance_no' => $current]);
                return;
            }
            $move = $pdo->prepare("UPDATE {$table} SET {$column} = ? WHERE id = ? AND supplier_id = ? AND {$column} = ?");
            $move->execute([$advanceId, $taxDocumentId, $ctx->supplierId, $parent]);
            if ($move->rowCount() === 0) {
                return;
            }
            if ($c['doc'] === 'invoice') {
                $pdo->prepare('UPDATE invoice_payments SET tax_document_invoice_id = NULL WHERE supplier_id = ? AND tax_document_invoice_id = ? AND invoice_id = ?')
                    ->execute([$ctx->supplierId, $taxDocumentId, $parent]);
            }
            $p->count(self::STEP_LINK, 'tax_document_advance_relinked');
            $p->info(self::STEP_LINK, 'tax_document_advance_relinked', "DDKP {$number} převod přenesl ze zálohy {$current} na zálohu {$advanceNumber} podle úhrady v POHODĚ.",
                ['document_no' => $number, 'advance_no' => $advanceNumber, 'previous_advance_no' => $current]);
        }
        if ($c['doc'] !== 'invoice') {
            return;
        }
        if (count($payments) > 1) {
            $sources = array_values(array_unique(array_map(static fn (array $l): string => (string) $l['source'], $payments)));
            $p->warn(self::STEP_PAYMENTS, 'tax_document_multiple_payments', "DDKP {$number} patří k více úhradám zálohy {$advanceNumber} (" . implode(', ', $sources) . '). '
                . 'K DDKP se váže jen jedna platba, převod proto platby k DDKP nenavázal; doplňte vazbu ručně.',
                ['document_no' => $number, 'advance_no' => $advanceNumber, 'sources' => $sources]);
            return;
        }
        $payment = $payments[0];
        $date = $payment['date'] ?? null;
        if ($ctx->skipsDate($date) || ($date !== null && $date < $ctx->periodStart())) {
            return;
        }
        $source = $payment['agenda'] . '|' . ($payment['source_id'] ?? '');
        if (($payment['source_id'] ?? '') === '' || ($paymentSources[$advanceId][$source] ?? 0) !== 1) {
            $p->warn(self::STEP_PAYMENTS, 'tax_document_payment_uncertain', "Platbu zálohy {$advanceNumber} úhradou {$payment['source']} nelze podle dokladu POHODY určit jednoznačně, "
                . "k DDKP {$number} ji převod nenavázal.", ['document_no' => $number, 'advance_no' => $advanceNumber]);
            return;
        }
        $ctx->taxDocumentsByLiquidation[$advanceId][$payment['liq']] = $taxDocumentId;
        $ctx->taxDocumentPaymentPending[$taxDocumentId] = ['tax_document' => $number, 'advance' => $advanceNumber, 'source' => (string) $payment['source']];
    }

    /**
     * Proč převod nesmí měnit vazbu DDKP: podané přiznání nebo KH za jeho období, uzavřené
     * účetní období nebo zámek k datu; `null` = smí.
     *
     * @param array<string,mixed> $doc issue_date, tax_date
     */
    private function periodLockReason(int $supplierId, string $docType, array $doc): ?string
    {
        $date = $docType === 'invoice' ? DocumentLockService::invoiceRefDate($doc) : DocumentLockService::purchaseRefDate($doc);
        if ($date === null) {
            return null;
        }
        $filed = $this->filed->describe($supplierId, $date, false);
        if ($filed !== null) {
            return 'podané ' . $filed;
        }
        $lock = $this->locks->forDate($supplierId, $date);
        if ($lock->inClosedPeriod || $lock->inClosingPeriod) {
            return 'uzavřené účetní období';
        }
        return $lock->dateLocked ? 'období zamčené k ' . $date : null;
    }

    /**
     * Číslo zálohy z textu DDKP. POHODA ho do textu interního dokladu píše sama, podle verze
     * jako „Daňový doklad k uhrazené zálohové faktuře č. 26ZF0001" nebo „Daňový doklad
     * k přijaté platbě (zálohová faktura č. 260800020)". Číslo končí mezerou, závorkou nebo
     * interpunkcí; závorka dřív zůstala součástí čísla a vydané DDKP se tak nenavázaly vůbec.
     */
    public static function advanceNumberFromText(string $text): ?string
    {
        if (preg_match('/zálohov\w*\s+faktu\w*\s+č\.?\s*([^\s()]+)/u', $text, $m) !== 1) {
            return null;
        }
        $number = rtrim($m[1], '.,;:');

        return $number === '' ? null : $number;
    }

    public function matchPayments(PohodaContext $ctx): void
    {
        $p = $ctx->protocol;
        $fxLinks = $ctx->invoiceFxLinks ??= new PohodaInvoiceFxLinker($this->db);
        $provenRevaluations = [];
        foreach ($ctx->invoiceRevaluations as $type => $documents) {
            foreach ($documents as $id => $revaluations) {
                $entries = $fxLinks->entries($ctx->supplierId, $ctx->year(), $revaluations, $ctx->previousYear());
                if ($entries === null) {
                    $p->warn(self::STEP_PAYMENTS, 'invoice_fx_revaluation_unresolved',
                        "Přecenění dokladu {$type} #{$id}: původní zápis se nepodařilo ověřit.");
                    continue;
                }
                $provenRevaluations[$type][$id] = $entries;
            }
        }
        $fxLinks->link($ctx->supplierId, $provenRevaluations, $ctx->userOrNull());
        $pdo = $this->db->pdo();
        $existing = $this->map->all($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT);
        $insertMatch = $pdo->prepare(
            'INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, purchase_invoice_id, amount, match_type, matched_by_user_id)
             VALUES (?, ?, ?, ?, ?, "manual", ?)'
        );
        $markTx = $pdo->prepare(
            "UPDATE bank_transactions t JOIN bank_statements s ON s.id = t.statement_id
                SET t.match_status = 'manual', t.matched_at = NOW(), t.matched_by = ?, t.matched_invoice_id = COALESCE(?, t.matched_invoice_id)
              WHERE t.id = ? AND s.supplier_id = ?"
        );
        $sameMatch = $pdo->prepare(
            'SELECT id FROM payment_matches WHERE supplier_id = ? AND bank_transaction_id = ? AND invoice_id <=> ? AND purchase_invoice_id <=> ? LIMIT 1'
        );
        $txMatches = $pdo->prepare('SELECT id FROM payment_matches WHERE supplier_id = ? AND bank_transaction_id = ?');
        // Párování, která založil převod (tento i dřívější běh) - ostatní přidal uživatel.
        $fromPohoda = array_fill_keys(array_map('intval', array_values($existing)), true);
        $start = $ctx->periodStart();
        $cashLink = $pdo->prepare('SELECT invoice_id, purchase_invoice_id FROM cash_documents WHERE id = ? AND supplier_id = ?');
        $cashMulti = [];
        $prior = [];

        $internal = [];
        foreach ($ctx->liquidations as $l) {
            if ($ctx->skipsDate($l['date'])) {
                $p->count(self::STEP_PAYMENTS, 'later_year_skipped');
                continue;
            }
            $mapKey = $l['doc'] . '|' . $l['id'] . '|' . $l['liq'];
            $isIssued = $l['doc'] === 'invoice';
            if ($l['agenda'] === 'internalDocuments' && in_array($l['doc'], ['invoice', 'purchase_invoice'], true)
                && ($l['date'] === null || $l['date'] >= $start)) {
                // Zápočet interním dokladem: vyřeší se po dokladech celého interního dokladu níže.
                $internal[(string) $l['source']][] = $l;
                continue;
            }
            if (isset($existing[$mapKey])) {
                // Dřívější běh úhradu spároval, ale evidovanou platbu vydané faktury nezaložil.
                if ($isIssued && $l['agenda'] === 'bank') {
                    $txOf = $pdo->prepare('SELECT bank_transaction_id FROM payment_matches WHERE id = ? AND supplier_id = ? AND invoice_id = ?');
                    $txOf->execute([(int) $existing[$mapKey], $ctx->supplierId, $l['id']]);
                    $txId = $txOf->fetchColumn();
                    if ($txId !== false) {
                        $this->recordIssuedPayment($ctx, $l, 'bank', (int) $txId, null);
                    }
                } elseif ($isIssued && $l['agenda'] === 'voucher') {
                    $this->recordIssuedPayment($ctx, $l, 'cash', null, (int) $existing[$mapKey]);
                }
                $p->count(self::STEP_PAYMENTS, 'existing');
                continue;
            }
            if ($l['date'] !== null && $l['date'] < $start) {
                // Úhrada v minulém roce - pohyb je v agendě minulého roku, ne v tomto exportu.
                // Vydaný doklad ji dostane jako evidovanou platbu ({@see PohodaPriorYearPayments}),
                // přijatý v settled_outside_amount ({@see restorePurchaseSettlements()}).
                if ($isIssued) {
                    $prior[(int) $l['id']] = round(($prior[(int) $l['id']] ?? 0.0) + abs((float) $l['amount']), 2);
                }
                $p->count(self::STEP_PAYMENTS, 'previous_period');
                continue;
            }
            if ($l['doc'] === 'other_item') {
                $this->allocateOtherItem($ctx, $l, $mapKey);
                continue;
            }
            if ($l['doc'] === 'tax_advance') {
                $this->matchTaxAdvance($ctx, $l, $mapKey);
                continue;
            }
            if ($l['agenda'] === 'bank') {
                $txId = $this->bankTransactionFor($ctx, $l);
                if ($txId === null) {
                    continue;
                }
                // Úhradu mohl mezi převody spárovat uživatel v MyÚčtu (Přepárovat u výpisu).
                // Stejná dvojice pohyb + doklad se nevkládá podruhé a k ručnímu párování se nepřidává.
                $sameMatch->execute([$ctx->supplierId, $txId, $isIssued ? $l['id'] : null, $isIssued ? null : $l['id']]);
                $already = $sameMatch->fetchColumn();
                if ($already !== false) {
                    $this->map->put($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT, $mapKey, (int) $already, $ctx->runId);
                    if ($isIssued) {
                        $this->recordIssuedPayment($ctx, $l, 'bank', $txId, null);
                    }
                    $p->count(self::STEP_PAYMENTS, 'already_matched');
                    continue;
                }
                $txMatches->execute([$ctx->supplierId, $txId]);
                $byUser = array_diff_key(array_fill_keys(array_map('intval', $txMatches->fetchAll(PDO::FETCH_COLUMN)), true), $fromPohoda);
                if ($byUser !== []) {
                    $p->count(self::STEP_PAYMENTS, 'transaction_consumed');
                    $p->warn(self::STEP_PAYMENTS, 'transaction_consumed', "Úhrada {$l['source']} dokladu {$l['number']}: pohyb je v MyÚčtu už spárovaný ručně s jiným dokladem, úhrada nepřevzata.", ['document_no' => $l['number']]);
                    continue;
                }
                $insertMatch->execute([
                    $ctx->supplierId, $txId, $isIssued ? $l['id'] : null, $isIssued ? null : $l['id'],
                    number_format(abs($l['amount']), 2, '.', ''), $ctx->userOrNull(),
                ]);
                $matchId = (int) $pdo->lastInsertId();
                $fromPohoda[$matchId] = true;
                $markTx->execute([$ctx->userOrNull(), $isIssued ? $l['id'] : null, $txId, $ctx->supplierId]);
                $this->map->put($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT, $mapKey, $matchId, $ctx->runId);
                if ($isIssued) {
                    $this->recordIssuedPayment($ctx, $l, 'bank', $txId, null);
                }
                $p->count(self::STEP_PAYMENTS, 'bank');
                continue;
            }
            if ($l['agenda'] === 'voucher') {
                $cashId = $ctx->cashDocuments[$l['source']] ?? null;
                if ($cashId === null) {
                    $p->count(self::STEP_PAYMENTS, 'not_found');
                    $p->warn(self::STEP_PAYMENTS, 'payment_not_found', "Úhrada {$l['source']} dokladu {$l['number']} v převedené pokladně není.", ['document_no' => $l['number']]);
                    continue;
                }
                // Pokladní doklad nese vazbu jen na jeden doklad. Hradí-li víc faktur, zůstane
                // vazba na první a ostatní se nepřepíšou; faktury jsou uhrazené podle Pohody.
                $cashLink->execute([$cashId, $ctx->supplierId]);
                $linked = $cashLink->fetch(\PDO::FETCH_ASSOC) ?: [];
                $current = $isIssued ? ($linked['invoice_id'] ?? null) : ($linked['purchase_invoice_id'] ?? null);
                if (($linked['invoice_id'] ?? null) !== null || ($linked['purchase_invoice_id'] ?? null) !== null) {
                    if ($current === null || (int) $current !== (int) $l['id']) {
                        $cashMulti[$l['source']] = true;
                        $p->count(self::STEP_PAYMENTS, 'cash_multi_invoice');
                    }
                    $this->map->put($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT, $mapKey, $cashId, $ctx->runId);
                    if ($isIssued) {
                        $this->recordIssuedPayment($ctx, $l, 'cash', null, (int) $cashId);
                    }
                    $p->count(self::STEP_PAYMENTS, 'cash');
                    continue;
                }
                $pdo->prepare(
                    'UPDATE cash_documents SET ' . ($isIssued ? 'invoice_id' : 'purchase_invoice_id') . ' = ?, purpose = ? WHERE id = ? AND supplier_id = ?'
                )->execute([$l['id'], $isIssued ? 'invoice_payment' : 'purchase_payment', $cashId, $ctx->supplierId]);
                $this->map->put($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT, $mapKey, $cashId, $ctx->runId);
                if ($isIssued) {
                    $this->recordIssuedPayment($ctx, $l, 'cash', null, (int) $cashId);
                }
                $p->count(self::STEP_PAYMENTS, 'cash');
                continue;
            }
            // Zápočet interním dokladem, odpočet zálohy apod. - úhrada bez pohybu peněz.
            $p->count(self::STEP_PAYMENTS, $l['agenda'] !== '' ? 'other_' . $l['agenda'] : 'without_document');
        }
        $recorded = $this->priorYear->record($ctx->supplierId, $ctx->userOrNull(), $start, $prior, true);
        if ($recorded['inserted'] > 0) {
            $p->count(self::STEP_PAYMENTS, 'previous_period_paid', $recorded['inserted']);
        }
        if ($ctx->taxDocumentPaymentPending !== []) {
            $pending = array_values(array_map(static fn (array $d): string => "{$d['tax_document']} (záloha {$d['advance']}, úhrada {$d['source']})", $ctx->taxDocumentPaymentPending));
            $p->warn(self::STEP_PAYMENTS, 'tax_document_payment_missing', count($pending) . ' DDKP zůstalo bez vazby na platbu zálohy, převod platbu k úhradě v POHODĚ nezaložil ani nenašel: '
                . implode(', ', array_slice($pending, 0, 20)) . '. Vazbu doplňte ručně.', ['documents' => array_slice($pending, 0, 50)]);
            $ctx->taxDocumentPaymentPending = [];
        }
        $this->settleByInternalDocuments($ctx, $internal);
        $this->restoreOtherItemSettlements($ctx);
        $this->inferAdvanceSettlements($ctx);
        $this->inferIssuedAdvanceDeductions($ctx);
        $this->restorePurchaseSettlements($ctx);
        $this->recordBankFxSettlements($ctx);
        $this->settleIssuedRemainders($ctx);
        $this->markBookedWithoutDocument($ctx);
        $advances = (new LinkedAdvanceAmount($this->db))->fillTakenOver($ctx->supplierId);
        if ($advances > 0) {
            $p->count(self::STEP_PAYMENTS, 'advance_amount_filled', $advances);
        }
        if ($cashMulti !== []) {
            $p->info(self::STEP_PAYMENTS, 'cash_multi_invoice', count($cashMulti) . ' pokladních dokladů hradí víc faktur; pokladní doklad ukazuje vazbu jen na první, faktury jsou uhrazené podle Pohody.',
                ['documents' => array_slice(array_keys($cashMulti), 0, 50)]);
        }
        $p->finish(self::STEP_PAYMENTS);
    }

    /**
     * Úhrady ostatních pohledávek a závazků a záloh na daň z příjmů v agendě daňové evidence
     * ({@see PohodaTaxEvidenceImporter}): přiřazení pohybu stejně jako v {@see matchPayments()},
     * jen bez vazeb na deník, který daňová evidence nemá. Ostatní položka bez vlastního
     * zápisu se platbou neúčtuje, předpis zálohy dostane jen vazbu na pohyb.
     */
    public function matchOtherItemPayments(PohodaContext $ctx): void
    {
        $existing = $this->map->all($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT);
        $start = $ctx->periodStart();
        foreach ($ctx->liquidations as $l) {
            if ($l['doc'] !== 'other_item' && $l['doc'] !== 'tax_advance') {
                continue;
            }
            $mapKey = $l['doc'] . '|' . $l['id'] . '|' . $l['liq'];
            if (isset($existing[$mapKey])) {
                $ctx->protocol->count(self::STEP_PAYMENTS, 'existing');
                continue;
            }
            if ($ctx->skipsDate($l['date']) || ($l['date'] !== null && $l['date'] < $start)) {
                continue;
            }
            if ($l['doc'] === 'other_item') {
                $this->allocateOtherItem($ctx, $l, $mapKey);
            } else {
                $this->matchTaxAdvance($ctx, $l, $mapKey);
            }
        }
        $this->restoreOtherItemSettlements($ctx);
    }

    /**
     * Pohyb, kterým POHODA doklad uhradila. Úhrada nese id bankovního dokladu POHODY - to je
     * jednoznačné i tam, kde se čísla dokladů opakují (číselná řada banky se každý rok
     * začíná znovu).
     *
     * @param array<string,mixed> $l
     */
    public function bankTransactionFor(PohodaContext $ctx, array $l): ?int
    {
        $p = $ctx->protocol;
        $byId = ($l['source_id'] ?? '') !== '' ? ($ctx->bankByPohodaId[$l['source_id']] ?? null) : null;
        $candidates = $byId !== null ? [['id' => $byId, 'date' => $l['date']]] : ($ctx->bankTransactions[$l['source']] ?? []);
        if (count($candidates) > 1) {
            $sameDay = array_values(array_filter($candidates, static fn (array $c): bool => $c['date'] === $l['date']));
            $candidates = count($sameDay) === 1 ? $sameDay : $candidates;
        }
        if (count($candidates) !== 1) {
            $p->count(self::STEP_PAYMENTS, $candidates === [] ? 'not_found' : 'ambiguous');
            if ($candidates === []) {
                $p->warn(self::STEP_PAYMENTS, 'payment_not_found', "Úhrada {$l['source']} dokladu {$l['number']} v převedené bance není.", ['document_no' => $l['number']]);
            }
            return null;
        }
        return (int) $candidates[0]['id'];
    }

    /**
     * Evidovaná platba vydané faktury (`invoice_payments`) k úhradě z banky či pokladny.
     * Z ní čte uhrazenou část faktury saldokonto, kontrola úplnosti i uvolnění pohybu;
     * samotné párování (`payment_matches`, vazba pokladního dokladu) ji nenahradí.
     *
     * Uhrazenou částku a stav faktury vede převod podle POHODY, platba je jen nedoplňuje:
     * součet plateb nepřesáhne `paid_total`. Částka úhrady je v POHODĚ v korunách
     * (`Uhrady.KcU`), faktura v cizí měně ji dostane přepočtenou kurzem dokladu.
     * Opakovaný převod platbu nezdvojí (banka: pohyb + faktura, pokladna: doklad + faktura).
     *
     * @param array<string,mixed> $l
     */
    private function recordIssuedPayment(PohodaContext $ctx, array $l, string $kind, ?int $txId, ?int $cashId): void
    {
        $pdo = $this->db->pdo();
        $invoice = $pdo->prepare(
            "SELECT i.id, i.status, i.paid_total, i.amount_to_pay, i.import_amount_to_pay_czk, i.exchange_rate, cur.code AS currency,
                    (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip WHERE ip.invoice_id = i.id) AS recorded
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ? AND i.supplier_id = ?"
        );
        $invoice->execute([$l['id'], $ctx->supplierId]);
        $row = $invoice->fetch(PDO::FETCH_ASSOC);
        if ($row === false || in_array((string) $row['status'], ['draft', 'cancelled'], true)) {
            return;
        }
        $note = 'Převzato z POHODY, úhrada ' . $l['source'];
        if ($kind === 'bank') {
            $dup = $pdo->prepare('SELECT id FROM invoice_payments WHERE bank_transaction_id = ? AND invoice_id = ?');
            $dup->execute([$txId, $l['id']]);
        } else {
            $dup = $pdo->prepare("SELECT id FROM invoice_payments WHERE invoice_id = ? AND source = 'cash' AND note = ?");
            $dup->execute([$l['id'], $note]);
        }
        $existingId = $dup->fetchColumn();
        if ($existingId !== false) {
            $this->linkIssuedPaymentTaxDocument($ctx, $l, (int) $existingId, $kind, $txId, $cashId);
            return;
        }
        $rate = IssuedCzkAmounts::settlementRate($row);
        $amount = abs((float) $l['amount']);
        if ((string) $row['currency'] !== 'CZK' && $rate > 0) {
            $amount = $amount / $rate;
        }
        $amount = round(min($amount, (float) $row['paid_total'] - (float) $row['recorded']), 2);
        if ($amount < 0.01) {
            return;
        }
        $date = $l['date'] ?? null;
        if ($date === null) {
            $date = $kind === 'bank'
                ? $pdo->query('SELECT DATE(posted_at) FROM bank_transactions WHERE id = ' . (int) $txId)->fetchColumn()
                : $pdo->query('SELECT issue_date FROM cash_documents WHERE id = ' . (int) $cashId)->fetchColumn();
            if (!is_string($date)) {
                return;
            }
        }
        if ($ctx->skipsDate($date)) {
            return;
        }
        $pdo->prepare(
            'INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, note, source, bank_transaction_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $ctx->supplierId, $l['id'], $date, number_format($amount, 2, '.', ''), (string) $row['currency'],
            $note, $kind, $kind === 'bank' ? $txId : null, $ctx->userOrNull(),
        ]);
        $paymentId = (int) $pdo->lastInsertId();
        if ($kind === 'cash') {
            $pdo->prepare('UPDATE cash_documents SET invoice_payment_id = ? WHERE id = ? AND supplier_id = ? AND invoice_id = ? AND invoice_payment_id IS NULL')
                ->execute([$paymentId, $cashId, $ctx->supplierId, $l['id']]);
        }
        $this->linkIssuedPaymentTaxDocument($ctx, $l, $paymentId, $kind, $txId, $cashId);
        $ctx->protocol->count(self::STEP_PAYMENTS, 'issued_payments_recorded');
    }

    /**
     * Platba vydané zálohy zdaněná DDKP (`invoice_payments.tax_document_invoice_id`), podle
     * úhrady, ke které POHODA DDKP vystavila ({@see linkTaxDocumentByPayment()}). Platba musí
     * být ta, kterou převod pro tutéž úhradu založil nebo našel přes id dokladu POHODY
     * (`Uhrady.RelIDU`): pohyb nalezený jen podle čísla nebo platba podle poznámky může patřit
     * jiné úhradě. DDKP v konceptu ani stornovaný platbu nedaní. Kolizi s unikátní vazbou DDKP
     * převod ohlásí a pokračuje.
     *
     * @param array<string,mixed> $l
     */
    private function linkIssuedPaymentTaxDocument(PohodaContext $ctx, array $l, int $paymentId, string $kind, ?int $txId, ?int $cashId): void
    {
        $taxDocumentId = $ctx->taxDocumentsByLiquidation[$l['id']][$l['liq']] ?? null;
        if ($taxDocumentId === null || !isset($ctx->taxDocumentPaymentPending[$taxDocumentId])) {
            return;
        }
        $p = $ctx->protocol;
        $info = $ctx->taxDocumentPaymentPending[$taxDocumentId];
        unset($ctx->taxDocumentPaymentPending[$taxDocumentId]);
        $context = ['document_no' => $info['tax_document'], 'advance_no' => $info['advance']];
        $sourceId = (string) ($l['source_id'] ?? '');
        $sourceDoc = $kind === 'bank' ? ($ctx->bankByPohodaId[$sourceId] ?? null) : ($ctx->cashByPohodaId[$sourceId] ?? null);
        $sourceDoc = $sourceDoc === null ? null : (int) $sourceDoc;
        if ($sourceId === '' || $sourceDoc === null || $sourceDoc !== ($kind === 'bank' ? $txId : $cashId)) {
            $p->warn(self::STEP_PAYMENTS, 'tax_document_payment_uncertain', "Platba zálohy {$info['advance']} úhradou {$info['source']}: převod ji nenašel podle id dokladu POHODY, "
                . "jen podle čísla, k DDKP {$info['tax_document']} ji proto nenavázal.", $context);
            return;
        }
        $own = $kind === 'bank'
            ? 'p.bank_transaction_id = ?'
            : 'EXISTS (SELECT 1 FROM cash_documents cd WHERE cd.id = ? AND cd.supplier_id = p.supplier_id AND cd.invoice_payment_id = p.id)';
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "UPDATE invoice_payments p
               JOIN invoices td ON td.id = ? AND td.supplier_id = p.supplier_id AND td.parent_invoice_id = p.invoice_id
               JOIN invoices a ON a.id = p.invoice_id AND a.supplier_id = p.supplier_id AND a.client_id = td.client_id
                SET p.tax_document_invoice_id = td.id
              WHERE p.supplier_id = ? AND p.id = ? AND p.source = ? AND {$own} AND p.tax_document_invoice_id IS NULL
                AND a.invoice_type = 'proforma' AND td.invoice_type = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')"
        );
        try {
            $stmt->execute([$taxDocumentId, $ctx->supplierId, $paymentId, $kind, $sourceDoc]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $p->warn(self::STEP_PAYMENTS, 'tax_document_payment_taken', "DDKP {$info['tax_document']} je už navázaný na jinou platbu, platbu zálohy {$info['advance']} úhradou {$info['source']} "
                . 'k němu převod nenavázal; zkontrolujte vazbu ručně.', $context);
            return;
        }
        if ($stmt->rowCount() > 0) {
            $p->count(self::STEP_PAYMENTS, 'tax_document_payment_linked');
            return;
        }
        $state = $pdo->prepare(
            'SELECT p.tax_document_invoice_id, td.status, td.parent_invoice_id = p.invoice_id AS same_advance
               FROM invoice_payments p JOIN invoices td ON td.id = ? AND td.supplier_id = p.supplier_id
              WHERE p.supplier_id = ? AND p.id = ?'
        );
        $state->execute([$taxDocumentId, $ctx->supplierId, $paymentId]);
        $row = $state->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['tax_document_invoice_id'] === $taxDocumentId) {
            return;
        }
        $reason = match (true) {
            in_array($row['status'], ['draft', 'cancelled'], true) => 'DDKP je koncept nebo stornovaný',
            $row['tax_document_invoice_id'] !== null => 'platba je navázaná na jiný DDKP',
            (int) $row['same_advance'] !== 1 => 'DDKP není navázaný na tuto zálohu',
            default => 'platba neodpovídá úhradě v POHODĚ',
        };
        $p->warn(self::STEP_PAYMENTS, 'tax_document_payment_not_linked', "Platbu zálohy {$info['advance']} úhradou {$info['source']} převod k DDKP {$info['tax_document']} nenavázal: {$reason}.", $context);
    }

    /**
     * Úhrady interním dokladem (zápočet `ZAP…`): peníze netečou, POHODA doklady vyrovná
     * zápisem přes 395 nebo přímo mezi saldokontními účty. Zápis převzal deník, chybí jen
     * vazba, podle které saldokonto a kontrola úhrad (K3) poznají, co zápis vyrovnává:
     *
     *  - faktura a její dobropis v jednom interním dokladu: dobropis dostane vazbu na
     *    opravovanou fakturu a zápočet dobropisu (`credit_note_offsets`) jako po zápočtu
     *    v MyÚčtu, u vydané faktury i evidovanou platbu se zdrojem `credit_note`;
     *  - ostatní doklady (křížový zápočet vydané a přijaté faktury, odpis): zápis
     *    interního dokladu se na doklad naváže jako ruční vyrovnání
     *    ({@see \MyInvoice\Support\Sql\LinkedManualSettlementSql}). Vazba platí jen pro
     *    jediný doklad téhož typu v zápisu. Víc vydaných faktur se rozepíše na řádky zápisu
     *    ({@see allocateInternalSettlement()}), víc přijatých faktur dostane vazbu bez částky,
     *    zůstatek nese `settled_outside_amount`.
     *
     * Stav a uhrazenou částku dokladů vede převod podle POHODY, tady se nic nepřepisuje.
     * Opakovaný převod nic nezdvojí.
     *
     * @param array<string,list<array<string,mixed>>> $internal číslo interního dokladu => úhrady
     */
    private function settleByInternalDocuments(PohodaContext $ctx, array $internal): void
    {
        if ($internal === []) {
            return;
        }
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        $index = $this->journalIndex($ctx->supplierId);
        $kindOf = [
            'invoice' => $pdo->prepare('SELECT invoice_type AS kind, parent_invoice_id AS parent, varsymbol AS number FROM invoices WHERE id = ? AND supplier_id = ?'),
            'purchase_invoice' => $pdo->prepare('SELECT document_kind AS kind, parent_purchase_invoice_id AS parent, varsymbol AS number FROM purchase_invoices WHERE id = ? AND supplier_id = ?'),
        ];
        $link = $pdo->prepare('INSERT IGNORE INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, note, created_by) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($internal as $number => $liquidations) {
            $entries = $index[PohodaJournal::INTERNAL][$number] ?? [];
            if (count($entries) > 1) {
                $date = $liquidations[0]['date'];
                $entries = array_values(array_filter($entries, static fn (array $e): bool => $e['date'] === $date));
            }
            if (count($entries) !== 1) {
                $p->count(self::STEP_PAYMENTS, 'internal_settlement_unresolved');
                $p->warn(self::STEP_PAYMENTS, 'internal_settlement_unresolved', "Zápočet interním dokladem {$number}: zápis v deníku nejde jednoznačně určit, doklady zůstávají k ruční kontrole.", ['document_no' => $number]);
                continue;
            }
            $entryId = (int) $entries[0]['id'];
            $docs = [];
            foreach ($liquidations as $l) {
                $kindOf[$l['doc']]->execute([$l['id'], $ctx->supplierId]);
                $row = $kindOf[$l['doc']]->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    continue;
                }
                $docs[] = ['type' => $l['doc'], 'id' => (int) $l['id'], 'kind' => (string) $row['kind'], 'parent' => $row['parent'],
                    'number' => (string) $row['number'], 'amount' => round(abs((float) $l['amount']), 2), 'date' => $l['date'] ?? $entries[0]['date'], 'liq' => $l];
            }
            $handled = [];
            foreach (['invoice', 'purchase_invoice'] as $type) {
                $invoices = array_values(array_filter($docs, static fn (array $d): bool => $d['type'] === $type && $d['kind'] === 'invoice'));
                $notes = array_values(array_filter($docs, static fn (array $d): bool => $d['type'] === $type && $d['kind'] === 'credit_note'));
                if (count($invoices) !== 1 || $notes === []) {
                    continue;
                }
                foreach ($notes as $note) {
                    if ($this->offsetCreditNote($ctx, $type, $invoices[0], $note)) {
                        $p->count(self::STEP_PAYMENTS, 'internal_credit_note_offset');
                    }
                    $handled[$type . '|' . $note['id']] = true;
                }
                $handled[$type . '|' . $invoices[0]['id']] = true;
            }
            $rest = array_values(array_filter($docs, static fn (array $d): bool => !isset($handled[$d['type'] . '|' . $d['id']])));
            foreach (['invoice', 'purchase_invoice'] as $type) {
                $ofType = array_values(array_filter($rest, static fn (array $d): bool => $d['type'] === $type));
                if ($ofType === []) {
                    continue;
                }
                if (count($ofType) > 1) {
                    if ($type === 'invoice' && $this->allocateInternalSettlement($ctx, $entryId, $ofType)) {
                        $p->count(self::STEP_PAYMENTS, 'internal_settlement_allocated');
                        continue;
                    }
                    // Přijatý doklad drží zůstatek v settled_outside_amount, rozpad by ho uzavřel
                    // podruhé. Vazba na zápis navázaný na víc dokladů se do vyrovnání nepočítá,
                    // jen ukáže, kterým interním dokladem byl doklad uhrazen.
                    if ($type === 'purchase_invoice') {
                        foreach ($ofType as $doc) {
                            $link->execute([$ctx->supplierId, $entryId, $type, $doc['id'], "Úhrada interním dokladem {$number} (převzato z Pohody)", $ctx->userOrNull()]);
                        }
                        $p->count(self::STEP_PAYMENTS, 'internal_settlement_linked_multi');
                        continue;
                    }
                    $p->count(self::STEP_PAYMENTS, 'internal_settlement_unresolved');
                    $p->warn(self::STEP_PAYMENTS, 'internal_settlement_unresolved', "Zápočet interním dokladem {$number} vyrovnává víc dokladů téhož druhu; vazbu na deník doplňte ručně.", ['document_no' => $number]);
                    continue;
                }
                $link->execute([$ctx->supplierId, $entryId, $type, $ofType[0]['id'], "Úhrada interním dokladem {$number} (převzato z Pohody)", $ctx->userOrNull()]);
                if ($link->rowCount() > 0) {
                    $p->count(self::STEP_PAYMENTS, 'internal_settlement_linked');
                }
            }
        }
    }

    /**
     * Zápočet víc vydaných faktur jedním interním dokladem: částky z likvidací POHODY se
     * rozepíšou na kreditní řádky zápisu na 311 (`journal_settlement_allocations`), saldokonto
     * je pak počítá jako každý rozpad zápisu. Řádek se shodnou částkou má přednost, zbytek
     * se plní popořadě. Když řádky na 311 nestačí, nezapíše se nic a doklad zůstane k ruční kontrole.
     *
     * @param list<array<string,mixed>> $docs
     */
    private function allocateInternalSettlement(PohodaContext $ctx, int $entryId, array $docs): bool
    {
        $pdo = $this->db->pdo();
        $query = $pdo->prepare(
            "SELECT l.line_no, l.account_id, l.amount
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.entry_id = ? AND l.side = 'credit' AND l.is_red_storno = 0 AND a.account_code LIKE '311%'
              ORDER BY l.id"
        );
        $query->execute([$ctx->supplierId, $entryId]);
        $lines = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lines[] = ['line_no' => (int) $row['line_no'], 'account_id' => (int) $row['account_id'], 'free' => (int) round((float) $row['amount'] * 100)];
        }
        $needs = [];
        foreach ($docs as $doc) {
            $needs[$doc['id']] = ($needs[$doc['id']] ?? 0) + (int) round($doc['amount'] * 100);
        }
        if (array_sum($needs) > array_sum(array_column($lines, 'free'))) {
            return false;
        }

        $parts = [];
        foreach ($needs as $docId => $need) {
            foreach ($lines as $i => $line) {
                if ($line['free'] === $need) {
                    $parts[] = [$i, $docId, $need];
                    $lines[$i]['free'] = 0;
                    $needs[$docId] = 0;
                    break;
                }
            }
        }
        foreach ($needs as $docId => $need) {
            foreach ($lines as $i => $line) {
                if ($need === 0) {
                    break;
                }
                $take = min($need, $line['free']);
                if ($take > 0) {
                    $parts[] = [$i, $docId, $take];
                    $lines[$i]['free'] -= $take;
                    $need -= $take;
                }
            }
        }
        $insert = $pdo->prepare(
            "INSERT IGNORE INTO journal_settlement_allocations
                (supplier_id, entry_id, line_no, account_id, side, kind, doc_type, doc_id, amount, created_by)
             VALUES (?, ?, ?, ?, 'credit', 'settlement', 'invoice', ?, ?, ?)"
        );
        foreach ($parts as [$i, $docId, $cents]) {
            $insert->execute([$ctx->supplierId, $entryId, $lines[$i]['line_no'], $lines[$i]['account_id'], $docId, number_format($cents / 100, 2, '.', ''), $ctx->userOrNull()]);
        }
        return true;
    }

    /**
     * Čerpání a vrácení přijatých záloh, které POHODA nevede vazbou, jen zaúčtováním na
     * zálohový účet (314):
     *
     *  - vrácení zálohy: příchozí platba se symbolem zálohy (číslo dodavatele nebo
     *    variabilní symbol), zaúčtovaná na zálohový účet a nespárovaná, se spáruje se
     *    zálohou, je-li taková záloha právě jedna a vrácená částka ji nepřesahuje;
     *  - odpočet obyčejnou položkou (např. „Odečet zálohy" u měsíční faktury nájmu):
     *    kredit zálohového účtu v zápisu konečné faktury bez vazby na zálohu čerpá
     *    zálohy téhož dodavatele od nejstarší, nejvýš do jejich zůstatku
     *    (`purchase_advance_deductions`).
     *
     * Zůstatek zálohy = zaplaceno na zálohový účet (u zálohy počátečních stavů částka
     * bez DPH, které čerpal DDKP minulého roku) − DPH čerpané DDKP − dosavadní čerpání
     * a vrácení. Opakovaný převod nic nezdvojí.
     */
    private function inferAdvanceSettlements(PohodaContext $ctx): void
    {
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        $s = $ctx->supplierId;
        $advanceAccount = "(ca.account_code LIKE '314%' OR COALESCE(pa.account_code, '') LIKE '314%')";
        $rows = $pdo->query(
            "SELECT a.id, a.vendor_id, a.vendor_invoice_number, a.varsymbol, a.payment_variable_symbol, a.issue_date, a.total_with_vat, a.total_vat,
                    (SELECT COALESCE(SUM(pm.amount), 0) FROM payment_matches pm
                      WHERE pm.supplier_id = a.supplier_id AND pm.purchase_invoice_id = a.id
                        AND EXISTS (SELECT 1 FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id = e.id
                                      JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                                     WHERE e.supplier_id = a.supplier_id AND e.source_type = 'bank' AND e.source_id = pm.bank_transaction_id
                                       AND e.reversed_by IS NULL AND l.side = 'debit' AND {$advanceAccount})) AS paid,
                    (SELECT COALESCE(SUM(pm.amount), 0) FROM payment_matches pm JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id AND bt.amount > 0
                      WHERE pm.supplier_id = a.supplier_id AND pm.purchase_invoice_id = a.id) AS refunded,
                    EXISTS (SELECT 1 FROM journal_entry_document_links ol JOIN journal_entries oe ON oe.id = ol.entry_id
                             WHERE ol.supplier_id = a.supplier_id AND ol.doc_type = 'purchase_invoice' AND ol.doc_id = a.id
                               AND oe.source_type = 'opening' AND oe.reversed_by IS NULL) AS opening,
                    (SELECT COALESCE(SUM(CASE WHEN ch.document_kind = 'tax_document'
                                              THEN (CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END)
                                              WHEN l.side = 'credit' THEN l.signed_amount ELSE 0 END), 0)
                       FROM purchase_invoices ch JOIN journal_entries e ON e.supplier_id = ch.supplier_id AND e.source_type = 'purchase_invoice' AND e.source_id = ch.id
                       JOIN journal_entry_lines l ON l.entry_id = e.id JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                      WHERE ch.supplier_id = a.supplier_id AND e.reversed_by IS NULL AND {$advanceAccount}
                        AND (ch.advance_purchase_invoice_id = a.id
                             OR (ch.document_kind = 'tax_document' AND ch.parent_purchase_invoice_id = a.id AND ch.advance_purchase_invoice_id IS NULL))) AS linked_settled,
                    (SELECT COALESCE(SUM(pad.amount), 0) FROM purchase_advance_deductions pad WHERE pad.advance_invoice_id = a.id) AS deducted
               FROM purchase_invoices a
              WHERE a.supplier_id = {$s} AND a.document_kind = 'advance' AND a.status NOT IN ('draft', 'cancelled')
              ORDER BY a.issue_date, a.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return;
        }
        $advances = [];
        $bySymbol = [];
        foreach ($rows as $r) {
            $paid = (int) $r['opening'] === 1 && (float) $r['paid'] < 0.005
                ? (float) $r['total_with_vat'] - (float) $r['total_vat']
                : (float) $r['paid'];
            $advances[(int) $r['id']] = [
                'vendor' => (int) $r['vendor_id'],
                'left' => round($paid - (float) $r['refunded'] - (float) $r['linked_settled'] - (float) $r['deducted'], 2),
            ];
            foreach ([(string) $r['vendor_invoice_number'], (string) $r['varsymbol'], (string) $r['payment_variable_symbol']] as $symbol) {
                $digits = preg_replace('/\D+/', '', $symbol) ?? '';
                if ($digits !== '') {
                    $bySymbol[$digits][(int) $r['id']] = true;
                }
            }
        }

        // Vrácení zálohy.
        $refunds = $pdo->query(
            "SELECT bt.id, bt.amount, bt.variable_symbol, DATE(bt.posted_at) AS posted
               FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bs.supplier_id = {$s} AND bt.amount > 0
                AND NOT EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.bank_transaction_id = bt.id)
                AND EXISTS (SELECT 1 FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id = e.id
                              JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                             WHERE e.supplier_id = {$s} AND e.source_type = 'bank' AND e.source_id = bt.id AND e.reversed_by IS NULL
                               AND l.side = 'credit' AND {$advanceAccount} AND " . TakenOverRecord::journalEntrySql('e') . ')'
        )->fetchAll(PDO::FETCH_ASSOC);
        $match = $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, purchase_invoice_id, amount, match_type, matched_by_user_id) VALUES (?, ?, NULL, ?, ?, "manual", ?)');
        foreach ($refunds as $t) {
            if ($ctx->skipsDate($t['posted'])) {
                continue;
            }
            $candidates = array_keys($bySymbol[preg_replace('/\D+/', '', (string) $t['variable_symbol']) ?? ''] ?? []);
            if (count($candidates) !== 1 || $advances[$candidates[0]]['left'] + 0.005 < (float) $t['amount']) {
                continue;
            }
            $match->execute([$s, (int) $t['id'], $candidates[0], number_format((float) $t['amount'], 2, '.', ''), $ctx->userOrNull()]);
            $advances[$candidates[0]]['left'] = round($advances[$candidates[0]]['left'] - (float) $t['amount'], 2);
            $p->count(self::STEP_PAYMENTS, 'advance_refund_matched');
        }

        // Čerpání, které POHODA páruje symbolem zálohy na řádku konečné faktury.
        $exact = $pdo->query(
            "SELECT f.id, p.pairing_symbol, MAX(e.entry_date) AS entry_date, SUM(l.signed_amount) AS amount
               FROM purchase_invoices f
               JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.source_type = 'purchase_invoice' AND e.source_id = f.id AND e.reversed_by IS NULL
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.side = 'credit'
               JOIN journal_line_pairing p ON p.supplier_id = l.supplier_id AND p.entry_id = l.entry_id AND p.line_no = l.line_no
               JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE f.supplier_id = {$s} AND f.document_kind = 'invoice' AND f.advance_purchase_invoice_id IS NULL
                AND f.status NOT IN ('draft', 'cancelled') AND {$advanceAccount}
                AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions pad WHERE pad.final_invoice_id = f.id)
              GROUP BY f.id, p.pairing_symbol"
        )->fetchAll(PDO::FETCH_ASSOC);
        $deductExact = $pdo->prepare('INSERT IGNORE INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, created_by) VALUES (?, ?, ?, ?, ?)');
        foreach ($exact as $f) {
            if ($ctx->skipsDate($f['entry_date'])) {
                continue;
            }
            // Víc záloh se stejným symbolem (smlouva na energie) se čerpá od nejstarší.
            $amount = round((float) $f['amount'], 2);
            foreach (array_keys($bySymbol[preg_replace('/\D+/', '', (string) $f['pairing_symbol']) ?? ''] ?? []) as $advanceId) {
                if ($amount < 0.01 || $advances[$advanceId]['left'] < 0.01) {
                    continue;
                }
                $take = round(min($amount, $advances[$advanceId]['left']), 2);
                $deductExact->execute([$s, (int) $f['id'], $advanceId, number_format($take, 2, '.', ''), $ctx->userOrNull()]);
                $advances[$advanceId]['left'] = round($advances[$advanceId]['left'] - $take, 2);
                $amount = round($amount - $take, 2);
                $p->count(self::STEP_PAYMENTS, 'advance_deduction_by_symbol');
            }
        }

        // Odpočet zálohy obyčejnou položkou konečné faktury.
        $finals = $pdo->query(
            "SELECT f.id, f.vendor_id, MIN(e.entry_date) AS entry_date,
                    SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE 0 END) AS credit
               FROM purchase_invoices f
               JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.source_type = 'purchase_invoice' AND e.source_id = f.id AND e.reversed_by IS NULL
               JOIN journal_entry_lines l ON l.entry_id = e.id
               JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE f.supplier_id = {$s} AND f.document_kind = 'invoice' AND f.advance_purchase_invoice_id IS NULL
                AND f.status NOT IN ('draft', 'cancelled') AND {$advanceAccount}
                AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions pad WHERE pad.final_invoice_id = f.id)
              GROUP BY f.id, f.vendor_id
             HAVING credit > 0.005
              ORDER BY entry_date, f.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $deduct = $pdo->prepare('INSERT IGNORE INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, created_by) VALUES (?, ?, ?, ?, ?)');
        foreach ($finals as $f) {
            if ($ctx->skipsDate($f['entry_date'])) {
                continue;
            }
            $credit = round((float) $f['credit'], 2);
            foreach ($advances as $advanceId => &$advance) {
                if ($credit < 0.01) {
                    break;
                }
                if ($advance['vendor'] !== (int) $f['vendor_id'] || $advance['left'] < 0.01) {
                    continue;
                }
                $take = round(min($credit, $advance['left']), 2);
                $deduct->execute([$s, (int) $f['id'], $advanceId, number_format($take, 2, '.', ''), $ctx->userOrNull()]);
                $advance['left'] = round($advance['left'] - $take, 2);
                $credit = round($credit - $take, 2);
                $p->count(self::STEP_PAYMENTS, 'advance_deduction_inferred');
            }
            unset($advance);
        }
    }

    /**
     * Čerpání přijatých záloh (324) konečnou fakturou bez vazby na zálohu: POHODA ho vede jen
     * řádkem zápisu faktury na zálohový účet. Faktura čerpá zálohy podle párovacího symbolu,
     * čísla zálohy v textu položek, a jen bez odkazu podle data, vždy jen zálohy vystavené
     * do DUZP ({@see PohodaIssuedAdvanceDeductions}). Výsledek je `invoice_advance_deductions`
     * se zdrojem `import`. Opakovaný převod nic nezdvojí: faktura s čerpáním se znovu nepáruje.
     */
    private function inferIssuedAdvanceDeductions(PohodaContext $ctx): void
    {
        $s = $ctx->supplierId;
        $plan = (new PohodaIssuedAdvanceDeductions($this->db))
            ->plan($s, null, null, static fn (array $f): bool => $ctx->skipsDate($f['entry_date']));
        if ($plan['deductions'] === []) {
            return;
        }
        $deduct = $this->db->pdo()->prepare("INSERT IGNORE INTO invoice_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source, created_by) VALUES (?, ?, ?, ?, 'import', ?)");
        $keys = [
            PohodaIssuedAdvanceDeductions::METHOD_SYMBOL => 'advance_deduction_by_symbol',
            PohodaIssuedAdvanceDeductions::METHOD_TEXT   => 'advance_deduction_by_text',
            PohodaIssuedAdvanceDeductions::METHOD_DATE   => 'advance_deduction_inferred',
        ];
        foreach ($plan['deductions'] as $finalId => $advances) {
            foreach ($advances as $advanceId => $amount) {
                $deduct->execute([$s, $finalId, $advanceId, number_format($amount, 2, '.', ''), $ctx->userOrNull()]);
                $ctx->protocol->count(self::STEP_PAYMENTS, $keys[$plan['methods'][$finalId][$advanceId]]);
            }
        }
        if ($plan['unmatched'] !== []) {
            $ctx->protocol->setCount(self::STEP_PAYMENTS, 'advance_deduction_unmatched', count($plan['unmatched']));
        }
    }

    /**
     * Vydaná faktura uhrazená podle POHODY, u které evidované platby nedávají uhrazenou částku:
     * úhrada v cizí měně přepočtená kurzem dokladu, zaokrouhlení v zápisu úhrady, nebo úhrada
     * bez dokladu banky či pokladny (tržby z pokladny účtované souhrnně). Zbytek
     * dostane evidovanou platbu se zdrojem `settlement` k datu úhrady, jinak by saldokonto drželo
     * doklad otevřený, i když ho hlavní kniha má uzavřený, a první změna plateb by uhrazenou
     * část smazala. Platí pro faktury i zálohové listy, i částečně uhrazené, u dokladu bez data
     * úhrady k DUZP
     * ({@see PohodaIssuedRemainders}). Doklad s ručním vyrovnáním v deníku
     * (vazba nebo rozpad zápisu) ten zbytek už nese. Úhrady z doby před začátkem agendy
     * už nese platba {@see PohodaPriorYearPayments}, zbytek je jen to, co nepokryla.
     * Opakovaný převod nic nezdvojí.
     */
    private function settleIssuedRemainders(PohodaContext $ctx): void
    {
        $pdo = $this->db->pdo();
        $s = $ctx->supplierId;
        $types = "'" . implode("','", PohodaIssuedRemainders::PAYABLE_TYPES) . "'";
        $rows = $pdo->query(
            "SELECT i.id, cur.code AS currency, " . PohodaIssuedRemainders::paidOnSql('i') . " AS paid_on,
                    ROUND(i.paid_total - COALESCE((SELECT SUM(ip.amount) FROM invoice_payments ip WHERE ip.invoice_id = i.id), 0), 2) AS rest
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = {$s} AND i.status NOT IN ('draft', 'cancelled') AND i.invoice_type IN ({$types})
                AND EXISTS (SELECT 1 FROM pohoda_import_map m WHERE m.supplier_id = i.supplier_id AND m.kind = 'invoice' AND m.target_id = i.id)
                AND NOT " . PohodaIssuedRemainders::journalSettledSql('i') . "
             HAVING rest >= 0.01"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            if ($ctx->skipsDate($r['paid_on'])) {
                continue;
            }
            PohodaIssuedRemainders::record($pdo, $s, (int) $r['id'], (string) $r['paid_on'], (float) $r['rest'], (string) $r['currency'], $ctx->userOrNull());
            $ctx->protocol->count(self::STEP_PAYMENTS, 'issued_payment_remainder');
        }
    }

    /**
     * Kurzový rozdíl nebo poplatek, který POHODA zaúčtovala přímo v zápisu úhrady
     * (např. 321 MD / 663 D vedle 321 MD / 221 D): dorovnává doklad na saldokontním účtu,
     * ale spárovaná částka pohybu ho nenese. Zapíše se jako zápočet proti protiúčtu
     * (`invoice_settlements`, vazba na zápis úhrady), u vydané faktury i s evidovanou
     * platbou se zdrojem `settlement` - stejně jako zápočet v MyÚčtu. Jen u pohybu, který
     * hradí jediný doklad uhrazený podle POHODY; opakovaný převod nic nezdvojí.
     */
    private function recordBankFxSettlements(PohodaContext $ctx): void
    {
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        $s = $ctx->supplierId;
        $rows = $pdo->query(
            "SELECT pm.bank_transaction_id AS tx, MIN(pm.invoice_id) AS invoice_id, MIN(pm.purchase_invoice_id) AS purchase_id,
                    ABS(MIN(bt.amount)) AS tx_amount, MIN(e.id) AS entry_id, MIN(e.entry_date) AS entry_date
               FROM payment_matches pm
               JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
               JOIN journal_entries e ON e.supplier_id = pm.supplier_id AND e.source_type = 'bank' AND e.source_id = pm.bank_transaction_id
                                     AND e.reversed_by IS NULL AND e.posted_at IS NOT NULL
              WHERE pm.supplier_id = {$s} AND " . TakenOverRecord::journalEntrySql('e') . "
              GROUP BY pm.bank_transaction_id
             HAVING COUNT(DISTINCT COALESCE(pm.invoice_id, 0), COALESCE(pm.purchase_invoice_id, 0)) = 1"
        )->fetchAll(PDO::FETCH_ASSOC);
        $lines = $pdo->prepare(
            "SELECT l.id, l.side, l.signed_amount, ca.account_code, COALESCE(pa.account_code, ca.account_code) AS synthetic, l.account_id
               FROM journal_entry_lines l JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE l.entry_id = ? ORDER BY l.id"
        );
        $exists = $pdo->prepare('SELECT 1 FROM invoice_settlements WHERE supplier_id = ? AND doc_type = ? AND doc_id = ? AND journal_entry_id = ?');
        $insert = $pdo->prepare(
            "INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, settled_on, amount, account_id, note, status, journal_entry_id, invoice_payment_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'confirmed', ?, ?, ?)"
        );
        foreach ($rows as $r) {
            if ($ctx->skipsDate($r['entry_date'])) {
                continue;
            }
            $issued = $r['invoice_id'] !== null;
            $docType = $issued ? 'invoice' : 'purchase_invoice';
            $docId = (int) ($issued ? $r['invoice_id'] : $r['purchase_id']);
            $table = $issued ? 'invoices' : 'purchase_invoices';
            $status = $pdo->query("SELECT status FROM {$table} WHERE id = {$docId} AND supplier_id = {$s}")->fetchColumn();
            if ($status !== 'paid') {
                continue;
            }
            $lines->execute([(int) $r['entry_id']]);
            $entryLines = $lines->fetchAll(PDO::FETCH_ASSOC);
            // Saldokontní strana dokladu: přijatý doklad snižuje debet 321/325, vydaný kredit 311/315.
            $settleSide = $issued ? 'credit' : 'debit';
            $prefixes = $issued ? ['311', '315'] : ['321', '325'];
            $onAccount = array_values(array_filter($entryLines, static fn (array $l): bool =>
                $l['side'] === $settleSide && in_array(substr((string) $l['synthetic'], 0, 3), $prefixes, true)));
            $surplus = round(array_sum(array_map(static fn (array $l): float => (float) $l['signed_amount'], $onAccount)) - (float) $r['tx_amount'], 2);
            if ($surplus < 0.01) {
                continue;
            }
            // Protiúčet rozdílu: řádek opačné strany se stejnou částkou mimo finanční a saldokontní účty.
            $counter = null;
            foreach ($entryLines as $l) {
                $code = substr((string) $l['synthetic'], 0, 3);
                if ($l['side'] !== $settleSide && abs((float) $l['signed_amount'] - $surplus) < 0.01
                    && !in_array($code, ['211', '213', '221', '261'], true) && !in_array($code, $prefixes, true)) {
                    $counter = (int) $l['account_id'];
                    break;
                }
            }
            if ($counter === null) {
                continue;
            }
            $exists->execute([$s, $docType, $docId, (int) $r['entry_id']]);
            if ($exists->fetchColumn() !== false) {
                continue;
            }
            $paymentId = null;
            if ($issued) {
                $inv = $pdo->query("SELECT cur.code, i.paid_total, (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip WHERE ip.invoice_id = i.id) AS recorded
                                      FROM invoices i JOIN currencies cur ON cur.id = i.currency_id WHERE i.id = {$docId}")->fetch(PDO::FETCH_ASSOC);
                $pay = round(min($surplus, (float) $inv['paid_total'] - (float) $inv['recorded']), 2);
                if ($pay < 0.01) {
                    continue;
                }
                $pdo->prepare("INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, note, source, created_by)
                               VALUES (?, ?, ?, ?, ?, 'Kurzový rozdíl v úhradě (převzato z Pohody)', 'settlement', ?)")
                    ->execute([$s, $docId, $r['entry_date'], number_format($pay, 2, '.', ''), (string) $inv['code'], $ctx->userOrNull()]);
                $paymentId = (int) $pdo->lastInsertId();
            }
            $insert->execute([$s, $docType, $docId, $r['entry_date'], number_format($surplus, 2, '.', ''), $counter,
                'Kurzový rozdíl nebo poplatek v úhradě (převzato z Pohody)', (int) $r['entry_id'], $paymentId, $ctx->userOrNull()]);
            $p->count(self::STEP_PAYMENTS, 'bank_fx_settlement');
        }
    }

    /**
     * Zápočet dobropisu proti opravované faktuře, kterou POHODA vyrovnala interním dokladem.
     * Stejné zápisy jako {@see \MyInvoice\Service\Invoice\CreditNoteOffsetService}, bez
     * jeho podmínek na zbývající částku: obě strany jsou podle POHODY už uhrazené.
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $note
     */
    private function offsetCreditNote(PohodaContext $ctx, string $type, array $invoice, array $note): bool
    {
        $pdo = $this->db->pdo();
        $exists = $pdo->prepare('SELECT 1 FROM credit_note_offsets WHERE doc_type = ? AND credit_note_id = ?');
        $exists->execute([$type, $note['id']]);
        if ($exists->fetchColumn() !== false) {
            return false;
        }
        $table = $type === 'invoice' ? 'invoices' : 'purchase_invoices';
        $parent = $type === 'invoice' ? 'parent_invoice_id' : 'parent_purchase_invoice_id';
        $pdo->prepare("UPDATE {$table} SET {$parent} = ? WHERE id = ? AND supplier_id = ? AND {$parent} IS NULL")
            ->execute([$invoice['id'], $note['id'], $ctx->supplierId]);
        $amount = $note['amount'];
        if ($amount < 0.01) {
            return false;
        }
        $paymentId = null;
        if ($type === 'invoice') {
            $row = $pdo->prepare(
                "SELECT cur.code AS currency, i.paid_total,
                        (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip WHERE ip.invoice_id = i.id) AS recorded
                   FROM invoices i JOIN currencies cur ON cur.id = i.currency_id WHERE i.id = ? AND i.supplier_id = ?"
            );
            $row->execute([$invoice['id'], $ctx->supplierId]);
            $inv = $row->fetch(PDO::FETCH_ASSOC);
            $pay = $inv === false ? 0.0 : round(min($amount, (float) $inv['paid_total'] - (float) $inv['recorded']), 2);
            if ($inv !== false && $pay >= 0.01) {
                $pdo->prepare(
                    "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, note, source, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, 'credit_note', ?)"
                )->execute([$ctx->supplierId, $invoice['id'], $note['date'], number_format($pay, 2, '.', ''), (string) $inv['currency'],
                    'Zápočet dobropisu ' . $note['number'] . ' (převzato z Pohody)', $ctx->userOrNull()]);
                $paymentId = (int) $pdo->lastInsertId();
            }
        }
        $pdo->prepare(
            'INSERT INTO credit_note_offsets (supplier_id, doc_type, invoice_id, credit_note_id, amount, offset_on, invoice_payment_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$ctx->supplierId, $type, $invoice['id'], $note['id'], number_format($amount, 2, '.', ''), $note['date'], $paymentId, $ctx->userOrNull()]);
        return true;
    }

    /**
     * Úhrada ostatní pohledávky či závazku: alokace bankovního pohybu nebo pokladního
     * dokladu přes {@see OtherItemService::allocate()}, který ověří volnou částku, směr
     * a zaúčtování platby na saldokontní účet položky. Zápis platby převzala banka či
     * pokladna z deníku POHODY, nic se neúčtuje.
     *
     * @param array<string,mixed> $l
     */
    private function allocateOtherItem(PohodaContext $ctx, array $l, string $mapKey): void
    {
        $p = $ctx->protocol;
        $amount = round(abs((float) $l['amount']), 2);
        if ($l['agenda'] === 'bank') {
            $txId = $this->bankTransactionFor($ctx, $l);
            if ($txId === null) {
                return;
            }
            $input = ['bank_transaction_id' => $txId, 'amount' => $amount];
        } elseif ($l['agenda'] === 'voucher') {
            $cashId = $ctx->cashDocuments[$l['source']] ?? null;
            if ($cashId === null) {
                $p->count(self::STEP_PAYMENTS, 'not_found');
                $p->warn(self::STEP_PAYMENTS, 'payment_not_found', "Úhrada {$l['source']} dokladu {$l['number']} v převedené pokladně není.", ['document_no' => $l['number']]);
                return;
            }
            $input = ['cash_document_id' => (int) $cashId, 'amount' => $amount];
        } else {
            // Zápočet interním dokladem apod. - úhrada bez pohybu peněz, alokace jen z banky či pokladny.
            $p->count(self::STEP_PAYMENTS, 'other_item_' . ($l['agenda'] !== '' ? $l['agenda'] : 'without_document'));
            return;
        }
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT pohoda_other_item_payment');
        try {
            if (isset($input['cash_document_id'])) {
                // Pokladna převzala doklad jako obecný příjem či výdej; vazbu na položku dostává až tady.
                $pdo->prepare("UPDATE cash_documents SET purpose = 'other'
                    WHERE id = ? AND supplier_id = ? AND purpose IN ('sale', 'purchase') AND invoice_id IS NULL AND purchase_invoice_id IS NULL
                      AND NOT EXISTS (SELECT 1 FROM cash_document_vat_lines v WHERE v.cash_document_id = cash_documents.id AND v.vat_amount <> 0)")
                    ->execute([$input['cash_document_id'], $ctx->supplierId]);
            }
            $this->otherItems->allocate($ctx->supplierId, (int) $l['id'], $input, $ctx->userOrNull());
            $pdo->exec('RELEASE SAVEPOINT pohoda_other_item_payment');
        } catch (OtherItemException $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT pohoda_other_item_payment');
            $pdo->exec('RELEASE SAVEPOINT pohoda_other_item_payment');
            $p->count(self::STEP_PAYMENTS, 'other_item_not_allocated');
            $p->warn(self::STEP_PAYMENTS, 'other_item_payment', "Úhradu {$l['source']} dokladu {$l['number']} nešlo přiřadit: {$e->getMessage()}", ['document_no' => $l['number']]);
            return;
        }
        $column = isset($input['bank_transaction_id']) ? 'bank_transaction_id' : 'cash_document_id';
        $allocation = $pdo->prepare("SELECT id FROM other_item_allocations WHERE supplier_id = ? AND other_item_id = ? AND {$column} = ?");
        $allocation->execute([$ctx->supplierId, (int) $l['id'], $input[$column]]);
        $this->map->put($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT, $mapKey, (int) $allocation->fetchColumn(), $ctx->runId);
        $p->count(self::STEP_PAYMENTS, 'other_item_' . ($column === 'bank_transaction_id' ? 'bank' : 'cash'));
    }

    /**
     * Co POHODA vede jako uhrazené a co nepokryla párovaná úhrada z banky či pokladny (zápočet,
     * interní doklad, platba v minulém roce), nese `settled_outside_amount`. Nastavuje se
     * absolutně, opakovaný převod ho nenásobí; víc alokací než zdroj položku neotevře.
     */
    private function restoreOtherItemSettlements(PohodaContext $ctx): void
    {
        $update = $this->db->pdo()->prepare('UPDATE other_items oi
            SET oi.settled_outside_amount = GREATEST(0, LEAST(oi.amount, ?) - COALESCE((SELECT SUM(a.amount)
                FROM other_item_allocations a WHERE a.supplier_id = oi.supplier_id AND a.other_item_id = oi.id
                    AND a.reversed_on IS NULL), 0))
            WHERE oi.supplier_id = ? AND oi.id = ?');
        foreach ($ctx->otherItemPaid as $id => $paid) {
            $update->execute([number_format($paid, 2, '.', ''), $ctx->supplierId, $id]);
            if ($update->rowCount() > 0) {
                $ctx->protocol->count(self::STEP_PAYMENTS, 'other_item_settled_outside');
            }
        }
    }

    /**
     * Úhrada přijaté faktury, kterou POHODA eviduje a převod ji nemá kam navázat (minulý rok,
     * nenavázaný zápočet), jde do `settled_outside_amount`. Nastavuje se absolutně. Rozhodují
     * úhrady POHODY, zůstatek dokladu je jen strop: POHODA ho u cizí měny přepočítává jiným
     * kurzem, takže sám o úhradě nevypovídá.
     *
     * Úhrady POHODY jsou v Kč a částku v měně dokladu nenesou. Doklad v cizí měně proto
     * doplní jen tehdy, když ho POHODA vede jako uhrazený (nulový zůstatek v Kč, stav `paid`):
     * zbytek do částky k úhradě v měně dokladu, který nepokryly spárované úhrady, vyrovnala
     * POHODA mimo převedené pohyby (kurzový rozdíl, zápočet, úhrada v minulém roce). Bez toho
     * by uhrazený doklad zůstal bez krytí a párování banky i oprava stavu úhrad by ho brala
     * jako neuhrazený. Částečně uhrazený doklad v cizí měně se nedoplňuje.
     */
    private function restorePurchaseSettlements(PohodaContext $ctx): void
    {
        $paid = [];
        foreach ($ctx->liquidations as $l) {
            if ($l['doc'] === 'purchase_invoice' && !$ctx->skipsDate($l['date'])) {
                $paid[(int) $l['id']] = ($paid[(int) $l['id']] ?? 0.0) + abs((float) $l['amount']);
            }
        }
        $pdo = $this->db->pdo();
        $settled = PurchaseSettledExpr::settled('pi');
        $update = $pdo->prepare('UPDATE purchase_invoices SET settled_outside_amount = ? WHERE id = ? AND supplier_id = ?');
        foreach (array_chunk(array_keys($paid), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $pdo->prepare("SELECT pi.id, pi.amount_to_pay, pi.status, c.code AS currency, pi.settled_outside_amount AS outside,
                       ({$settled}) - pi.settled_outside_amount AS settled
                  FROM purchase_invoices pi JOIN currencies c ON c.id = pi.currency_id AND c.supplier_id = pi.supplier_id
                 WHERE pi.supplier_id = ? AND pi.id IN ({$in}) AND pi.amount_to_pay > 0");
            $rows->execute([$ctx->supplierId, ...$chunk]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['id'];
                $toPay = (float) $row['amount_to_pay'];
                if ((string) $row['currency'] !== 'CZK' && (string) $row['status'] !== 'paid') {
                    continue;
                }
                $sourcePaid = (string) $row['currency'] !== 'CZK'
                    ? $toPay
                    : min($paid[$id], $toPay - max(0.0, $ctx->remaining['purchase_invoice|' . $id] ?? 0.0));
                $outside = round(max(0.0, $sourcePaid - (float) $row['settled']), 2);
                if (abs($outside - (float) $row['outside']) >= 0.005) {
                    $update->execute([number_format($outside, 2, '.', ''), $id, $ctx->supplierId]);
                    $ctx->protocol->count(self::STEP_PAYMENTS, 'purchase_settled_outside');
                }
            }
        }
    }

    /**
     * Úhrada zálohy na daň z příjmů převzaté jako předpis daňového modulu: vazba předpisu na
     * bankovní pohyb (jako po spárování v MyÚčtu). Uhrazenou částku a stav nese předpis už
     * z POHODY; zápis platby převzala banka z deníku, nic se neúčtuje.
     *
     * @param array<string,mixed> $l
     */
    private function matchTaxAdvance(PohodaContext $ctx, array $l, string $mapKey): void
    {
        $p = $ctx->protocol;
        if ($l['agenda'] !== 'bank') {
            $p->count(self::STEP_PAYMENTS, 'tax_advance_' . ($l['agenda'] !== '' ? $l['agenda'] : 'without_document'));
            return;
        }
        $txId = $this->bankTransactionFor($ctx, $l);
        if ($txId === null) {
            return;
        }
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT pohoda_tax_advance_payment');
        try {
            $stmt = $pdo->prepare(
                "UPDATE tax_advance_schedules s
                   JOIN bank_transactions t ON t.id = ?
                    SET s.matched_transaction_id = t.id, s.paid_source = 'bank', s.match_confidence = 'exact',
                        s.paid_on = DATE(t.posted_at)
                  WHERE s.id = ? AND s.supplier_id = ? AND s.status = 'paid' AND s.matched_transaction_id IS NULL"
            );
            $stmt->execute([$txId, (int) $l['id'], $ctx->supplierId]);
            $pdo->exec('RELEASE SAVEPOINT pohoda_tax_advance_payment');
        } catch (\PDOException $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ((string) $e->getCode() !== '23000' && (string) $e->getCode() !== '45000') {
                throw $e;
            }
            $pdo->exec('ROLLBACK TO SAVEPOINT pohoda_tax_advance_payment');
            $pdo->exec('RELEASE SAVEPOINT pohoda_tax_advance_payment');
            $p->count(self::STEP_PAYMENTS, 'tax_advance_not_matched');
            $p->warn(self::STEP_PAYMENTS, 'tax_advance_payment', "Úhradu {$l['source']} zálohy {$l['number']} nešlo navázat, pohyb už je spárovaný jinde.", ['document_no' => $l['number']]);
            return;
        }
        $this->map->put($ctx->supplierId, PohodaImportRepository::KIND_PAYMENT, $mapKey, (int) $l['id'], $ctx->runId);
        $p->count(self::STEP_PAYMENTS, $stmt->rowCount() === 1 ? 'tax_advance_bank' : 'tax_advance_kept');
    }

    /**
     * Doklad zastoupený v počátečních stavech (neuhrazený doklad minulého roku, pokladní
     * doklad počátečního stavu) dostane vazbu na otevírací zápis období. Zápis vlastní mít
     * nesmí a Doúčtování dokladů ho podle té vazby vynechá ({@see OpeningBalanceDocuments}).
     */
    private function isAdvance(int $purchaseInvoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT document_kind = 'advance' FROM purchase_invoices WHERE id = ?");
        $stmt->execute([$purchaseInvoiceId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Poskytnuté zálohy minulých let do počátečního stavu 314. POHODA nese zálohu v agendě
     * dál, dokud ji nečerpá vazbou z konečné faktury; zálohu vyúčtovanou fakturou bez vazby
     * (předplatné, pravidelné platby) tak převádí rok co rok, ačkoli na 314 už není. Zálohy
     * se proto navážou na otevírací zápis jen tehdy, když se celé vejdou do počátečního
     * zůstatku 314 (předpis zálohy bez DDKP je základ). Jinak zůstanou vyrovnané a zůstatek
     * 314 v saldokontu ukáže rozdíl bez dokladů; vazba z dřívějšího převodu se zruší.
     *
     * @param list<int> $advanceIds
     */
    private function linkOpeningAdvances(PohodaContext $ctx, array $advanceIds): void
    {
        if ($advanceIds === [] || $ctx->period === null) {
            return;
        }
        $pdo = $this->db->pdo();
        $s = $ctx->supplierId;
        $periodId = (int) $ctx->period['id'];
        $balance = (float) $pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE e.supplier_id = {$s} AND e.period_id = {$periodId} AND e.source_type = 'opening' AND e.reversed_by IS NULL
                AND (ca.account_code LIKE '314%' OR COALESCE(pa.account_code, '') LIKE '314%')"
        )->fetchColumn();
        $ids = implode(',', array_map('intval', $advanceIds));
        $total = (float) $pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN EXISTS (SELECT 1 FROM purchase_invoices t WHERE t.parent_purchase_invoice_id = a.id)
                                      THEN a.total_with_vat ELSE a.total_with_vat - a.total_vat END), 0)
               FROM purchase_invoices a WHERE a.supplier_id = {$s} AND a.id IN ({$ids})"
        )->fetchColumn();
        if ($total <= $balance + 0.005) {
            foreach ($advanceIds as $id) {
                $this->linkOpening($ctx, 'purchase_invoice', $id);
            }
            return;
        }
        $unlinked = $pdo->exec(
            "DELETE dl FROM journal_entry_document_links dl JOIN journal_entries e ON e.id = dl.entry_id
              WHERE dl.supplier_id = {$s} AND e.source_type = 'opening' AND e.period_id = {$periodId}
                AND dl.doc_type = 'purchase_invoice' AND dl.doc_id IN ({$ids})"
        );
        $ctx->protocol->info(self::STEP_LINK, 'opening_advances_settled', sprintf(
            '%d poskytnutých záloh z minulých let (%s Kč) se do počátečního stavu 314 (%s Kč) nevejde; POHODA je nese bez vazby na konečnou fakturu. V saldokontu se berou jako vyúčtované.',
            count($advanceIds), number_format($total, 2, ',', ' '), number_format($balance, 2, ',', ' '),
        ), ['unlinked' => (int) $unlinked]);
    }

    private function unlinkOpening(PohodaContext $ctx, string $docType, int $docId): void
    {
        if ($ctx->period === null) {
            return;
        }
        $this->db->pdo()->prepare(
            "DELETE dl FROM journal_entry_document_links dl JOIN journal_entries e ON e.id = dl.entry_id
              WHERE dl.supplier_id = ? AND e.source_type = 'opening' AND e.period_id = ? AND dl.doc_type = ? AND dl.doc_id = ?"
        )->execute([$ctx->supplierId, (int) $ctx->period['id'], $docType, $docId]);
    }

    /**
     * Data dokladů, se kterými může zápis v deníku nést původní číslo: vystavení, DUZP
     * a zaúčtování (u přijatých `booked_at`). Deník POHODY vede datum zaúčtování.
     *
     * @param 'purchase_invoices'|'invoices' $table
     * @param list<int> $ids
     * @return array<int,list<?string>> id dokladu => data
     */
    private function documentDates(int $supplierId, string $table, array $ids): array
    {
        $out = [];
        $booked = $table === 'purchase_invoices' ? 'DATE(booked_at)' : 'NULL';
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT id, issue_date, tax_date, {$booked} AS booked FROM {$table}
                WHERE supplier_id = ? AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['id']] = [$r['issue_date'], $r['tax_date'], $r['booked']];
            }
        }
        return $out;
    }

    /**
     * Jen zápisy, které nikdo nevlastní: ruční bez zdroje a bez ostatní položky.
     *
     * @param list<array{date:string,id:int}> $entries
     * @return list<array{date:string,id:int}>
     */
    private function freeEntries(int $supplierId, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM journal_entries e WHERE e.id = ? AND e.supplier_id = ?
            AND e.source_type = 'manual' AND e.source_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM other_items oi WHERE oi.supplier_id = e.supplier_id AND oi.journal_entry_id = e.id)");
        return array_values(array_filter($entries, static function (array $e) use ($stmt, $supplierId): bool {
            $stmt->execute([(int) $e['id'], $supplierId]);
            return $stmt->fetchColumn() !== false;
        }));
    }

    private function linkOpening(PohodaContext $ctx, string $docType, int $docId): bool
    {
        return $this->entries->linkOpening($ctx->supplierId, $ctx->userOrNull(), $ctx->period !== null ? (int) $ctx->period['id'] : null, $docType, $docId);
    }

    /**
     * Pohyby, které Pohoda zaúčtovala bez dokladu (poplatky, převody mezi vlastními účty,
     * mzdy, odvody, ostatní závazky mimo DPH), jsou vyřízené - v MyÚčtu pro ně faktura
     * není a výpis by jinak trvale svítil jako nedopárovaný. Označí se jako ignorované
     * s poznámkou; uživatel to může u pohybu vrátit. Spárované úhrady se nemění.
     *
     * Pohyb BEZ zápisu v deníku Pohody (předkontace „Nevím", zaúčtuje se později) vyřízený
     * není - typicky je to nezlikvidovaná úhrada faktury. Zůstane nespárovaný, aby ho
     * párování plateb (Přepárovat u výpisu) mohlo přiřadit k faktuře. Takový pohyb, který
     * dřívější převod omylem označil jako vyřízený, se tady vrátí mezi nespárované.
     */
    private function markBookedWithoutDocument(PohodaContext $ctx): void
    {
        $ids = $this->bankBooking($ctx);
        $pdo = $this->db->pdo();
        $marked = $this->entries->markBankBookedWithoutDocument(
            $ctx->supplierId, $ctx->userOrNull(), $ids['booked'], 'pohoda_booked', 'Zaúčtováno v Pohodě bez dokladu (převod z POHODY).',
        );
        $released = 0;
        foreach (array_chunk(array_values(array_unique($ids['unbooked'])), 500) as $chunk) {
            $stmt = $pdo->prepare(
                "UPDATE bank_transactions t JOIN bank_statements s ON s.id = t.statement_id
                    SET t.match_status = 'unmatched', t.match_reason = NULL, t.matched_at = NULL, t.matched_by = NULL, t.ignore_note = NULL
                  WHERE s.supplier_id = ? AND t.match_status = 'ignored' AND t.match_reason = 'pohoda_booked'
                    AND NOT EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.bank_transaction_id = t.id)
                    AND t.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute(array_merge([$ctx->supplierId], $chunk));
            $released += $stmt->rowCount();
        }
        if ($marked > 0) {
            $ctx->protocol->count(self::STEP_PAYMENTS, 'booked_without_document', $marked);
        }
        if ($released > 0) {
            $ctx->protocol->count(self::STEP_PAYMENTS, 'unbooked_released', $released);
        }
        if ($ids['unbooked'] !== []) {
            $ctx->protocol->info(self::STEP_PAYMENTS, 'unbooked_bank', count($ids['unbooked']) . ' bankovních pohybů nemá v deníku Pohody zápis '
                . '(předkontace „Nevím“). Jednoznačné úhrady faktur mezi nimi převod spároval a zaúčtoval; ostatní zůstávají k párování '
                . '(návrhy a Přepárovat u výpisu) a k zaúčtování (Účetnictví → Doúčtovat doklady).');
        }
    }

    /**
     * Převedené pohyby podle toho, zda je POHODA zaúčtovala (pohyb má v deníku zápis podle
     * {@see bankEntries()}, stejně jako při navázání v {@see link()}), nebo mají předkontaci
     * „Nevím" a zápis nemají. Řídí se tím vyřízení pohybů bez dokladu i odvozené úhrady
     * ({@see UnbookedBankPayments}).
     *
     * @return array{booked:list<int>,unbooked:list<int>}
     */
    public function bankBooking(PohodaContext $ctx): array
    {
        // Jen deník téže agendy: číselná řada banky se v POHODĚ opakuje po letech a pohyb
        // zaúčtovaný v jiné agendě by jinak vypadal jako zaúčtovaný i tady.
        $index = $this->journalIndex($ctx->supplierId, $ctx->year(), $ctx->calendar)[PohodaJournal::BANK] ?? [];
        $rows = PohodaBankJournal::byMovement($ctx);
        $ids = ['booked' => [], 'unbooked' => []];
        foreach ($ctx->bankTransactions as $number => $txs) {
            foreach ($txs as $tx) {
                $entries = self::bankEntries($ctx, $index[(string) $number] ?? [], (string) $number, (string) $tx['date'], (int) $tx['id'], $rows);
                $ids[$entries !== [] ? 'booked' : 'unbooked'][] = (int) $tx['id'];
            }
        }
        return ['booked' => array_values(array_unique($ids['booked'])), 'unbooked' => array_values(array_unique($ids['unbooked']))];
    }

    /**
     * Zápisy deníku banky, které patří pohybu - jediné místo toho rozhodnutí pro navázání
     * ({@see link()}) i vyřízení pohybů ({@see bankBooking()}). Z `$entries` (zápisy čísla
     * v agendě pohybu):
     *  - pohyb, který podle řádků deníku POHODY vlastní řádek nemá ({@see PohodaBankJournal}),
     *    nedostane žádný (výpis pod jedním číslem, stejné číslo v datovém souboru o rok později);
     *  - z víc zápisů čísla zápis dne pohybu, pokud je;
     *  - má-li číslo víc pohybů, jen zápisy do půl roku od pohybu: číselná řada banky se každý
     *    rok začíná znovu a agenda vede i pohyby po konci roku, nezaúčtovaný pohyb nesmí
     *    převzít zápis stejného čísla o rok dřív.
     *
     * @param list<array{year:int,date:string,id:int}> $entries
     * @param array<int,list<array<string,mixed>>> $rows {@see PohodaBankJournal::byMovement()}
     * @return list<array{year:int,date:string,id:int}>
     */
    private static function bankEntries(PohodaContext $ctx, array $entries, string $number, ?string $date, int $txId, array $rows): array
    {
        if (($rows[$txId] ?? null) === []) {
            return [];
        }
        if (count($entries) > 1 && $date !== null) {
            $sameDay = array_values(array_filter($entries, static fn (array $e): bool => $e['date'] === $date));
            $entries = $sameDay !== [] ? $sameDay : $entries;
        }
        if ($date !== null && count($ctx->bankTransactions[$number] ?? []) > 1) {
            $entries = array_values(array_filter($entries, static fn (array $e): bool =>
                abs(strtotime((string) $e['date']) - strtotime($date)) <= self::SAME_BANK_NUMBER_SECONDS));
        }
        return $entries;
    }

    /**
     * Opakovaný převod uvolní pohyby, které dřívější převod navázal na zápis čísla, ačkoli
     * v deníku POHODY vlastní řádek nemají ({@see PohodaBankJournal::byMovement()}):
     * smaže vazby převodu na zápisy čísla a zápis, jehož zdrojem pohyb byl, vrátí bez zdroje,
     * aby ho v {@see link()} dostal zaúčtovaný pohyb. Ruční vazby a odvozené zápisy úhrad
     * se nemění.
     *
     * @param array<int,mixed> $txIds bank_transactions.id => cokoli
     * @param array<string,list<array{year:int,date:string,id:int}>> $bankIndex zápisy banky po číslech
     */
    private function releaseUnbooked(PohodaContext $ctx, array $txIds, array $bankIndex): void
    {
        if ($txIds === []) {
            return;
        }
        $pdo = $this->db->pdo();
        foreach ($ctx->bankTransactions as $number => $txs) {
            $entryIds = array_map('intval', array_column($bankIndex[(string) $number] ?? [], 'id'));
            $released = array_values(array_filter(array_map(static fn (array $tx): int => (int) $tx['id'], $txs), static fn (int $id): bool => isset($txIds[$id])));
            if ($entryIds === [] || $released === []) {
                continue;
            }
            $entries = implode(',', $entryIds);
            $docs = implode(',', $released);
            $pdo->prepare(
                "DELETE FROM journal_entry_document_links
                  WHERE supplier_id = ? AND doc_type = 'bank' AND note = ? AND doc_id IN ({$docs}) AND entry_id IN ({$entries})"
            )->execute([$ctx->supplierId, $this->entries->linkNote()]);
            $pdo->prepare(
                "UPDATE journal_entries SET source_id = NULL
                  WHERE supplier_id = ? AND source_type = 'bank' AND source_id IN ({$docs}) AND id IN ({$entries})"
            )->execute([$ctx->supplierId]);
        }
    }

    /**
     * Pohyb, jehož řádky v deníku POHODY hýbou účtem 221 opačně, než jde peníz (výdaj
     * zaúčtovaný předkontací pro příjem nebo naopak). Převod zápis převezme beze změny,
     * zůstatek 221 pak nesedí na výpis o dvojnásobek pohybu; protokol ho proto vypíše.
     *
     * @param array<int,list<array<string,mixed>>> $rows {@see PohodaBankJournal::byMovement()}
     */
    private function warnOppositeDirection(PohodaContext $ctx, array $rows): void
    {
        $found = [];
        foreach ($ctx->bankTransactions as $number => $txs) {
            foreach ($txs as $tx) {
                $own = $rows[(int) $tx['id']] ?? [];
                $net = round(array_sum(array_column($own, 'net')), 2);
                $amount = (float) ($tx['amount'] ?? 0.0);
                if ($own === [] || ReconciliationTolerance::isZeroCent($net) || ReconciliationTolerance::isZeroCent($amount) || ($net > 0) === ($amount > 0)) {
                    continue;
                }
                $found[] = ['document_no' => (string) $number, 'date' => (string) $tx['date'], 'amount' => $amount, 'journal' => $net, 'id' => (int) $tx['id']];
            }
        }
        if ($found === []) {
            return;
        }
        $money = static fn (float $v): string => number_format($v, 2, ',', ' ');
        $list = implode(', ', array_map(static fn (array $f): string => sprintf('%s ze dne %s (pohyb %s Kč, na 221 %s Kč)',
            $f['document_no'], (new \DateTimeImmutable($f['date']))->format('j. n. Y'), $money($f['amount']), $money($f['journal'])), array_slice($found, 0, 30)));
        $ctx->protocol->warn(self::STEP_LINK, 'bank_opposite_direction', sprintf(
            '%d bankovních pohybů je v deníku POHODY zaúčtovaných na účet 221 opačným směrem, než jde platba (předkontace pro opačný směr pohybu): %s%s. '
            . 'Převod zápisy převzal beze změny, zůstatek účtu 221 se proto od výpisu liší o dvojnásobek pohybu. Zaúčtování opravte interním dokladem.',
            count($found), $list, count($found) > 30 ? ' a další' : '',
        ), ['documents' => array_slice($found, 0, 50)]);
    }

    /**
     * Zápisy deníku převedené z Pohody: zdroj → číslo dokladu → zápisy v pořadí data.
     * Staví se z mapy převodu, takže funguje i pro zápisy z dřívějšího běhu.
     *
     * @return array<string,array<string,list<array{year:int,date:string,id:int}>>>
     */
    private function journalIndex(int $supplierId, ?int $year = null, ?FiscalCalendar $calendar = null, ?callable $inScope = null): array
    {
        $index = [];
        $calendar ??= FiscalCalendar::calendar();
        $yearStart = $year !== null ? $calendar->periodStart($year) : '';
        $previousYear = $year !== null ? $calendar->before($year) : 0;
        foreach ($this->map->all($supplierId, PohodaImportRepository::KIND_JOURNAL_ENTRY) as $key => $entryId) {
            $parts = explode('|', (string) $key);
            if (count($parts) < 4 || $parts[2] === '') {
                continue; // otevírací zápis "rok|PS"
            }
            [$agenda, $source, $number, $date] = $parts;
            if (($year !== null && !self::inAgendaYear((int) $agenda, $date, $year, $yearStart, $previousYear)) || ($inScope !== null && !$inScope($date))) {
                continue;
            }
            $index[$source][$number][$date . '|' . str_pad((string) $entryId, 12, '0', STR_PAD_LEFT)] = ['year' => (int) $agenda, 'date' => $date, 'id' => $entryId];
        }
        foreach ($index as &$docs) {
            foreach ($docs as &$entries) {
                ksort($entries);
                $entries = array_values($entries);
            }
        }
        return $index;
    }

    /**
     * Zápis převedený z agendy roku `$entryYear` patří do agendy roku `$year`. Deník agendy
     * vede i doklady po konci jejího roku, takže zápis roku `$year` mohla přinést už agenda
     * minulého roku. `$previousYear` je označení předchozího období, má-li rok firmy víc období.
     */
    public static function inAgendaYear(int $entryYear, string $date, int $year, string $yearStart, ?int $previousYear = null): bool
    {
        return $entryYear === $year || ($entryYear === ($previousYear ?? $year - 1) && $date >= $yearStart);
    }

    /**
     * Zápisy čísla dokladu, které patří dokladu převáděné agendy roku `$year`. Má-li číslo
     * zápisy v této agendě, platí jen ty: stejné číslo v jiné agendě je jiný doklad (POHODA
     * čísluje pokladnu, banku i řady bez roku v každé agendě znovu). Bez zápisu v agendě
     * zůstávají zápisy ostatních agend - doklad minulého období převzatý do agendy zaúčtovala
     * minulá agenda. `$strict` je vynechá i tehdy (pohyb banky patří jen do své agendy).
     *
     * @param list<array{year:int,date:string,id:int}> $entries
     * @return list<array{year:int,date:string,id:int}>
     */
    public static function agendaEntries(array $entries, int $year, string $yearStart, bool $strict = false, ?int $previousYear = null): array
    {
        $own = array_values(array_filter($entries, static fn (array $e): bool => self::inAgendaYear($e['year'], $e['date'], $year, $yearStart, $previousYear)));
        return $own !== [] || $strict ? $own : $entries;
    }

    /**
     * Opakovaný převod uklidí vazby, které dřívější převod dal dokladu na zápis stejného čísla
     * z jiné agendy ({@see agendaEntries()}), a pokladní doklad přestane ukazovat na takový
     * zápis. Jen vazby převodu na zápis, který vlastní jiný doklad - vlastní zápis dokladu
     * ani ruční vazby uživatele se nemění. Zdroj (`source_id`) pak doklad dostane v {@see link()}.
     *
     * @param list<int> $foreignIds zápisy čísla dokladu z jiných agend
     */
    private function dropForeignLinks(int $supplierId, string $ownerType, string $docType, int $docId, array $foreignIds): void
    {
        $in = implode(',', array_fill(0, count($foreignIds), '?'));
        $owned = "e.supplier_id = ? AND e.id IN ({$in}) AND e.source_id IS NOT NULL AND NOT (e.source_type = ? AND e.source_id = ?)";
        $params = [$supplierId, ...$foreignIds, $ownerType, $docId];
        $this->db->pdo()->prepare(
            "DELETE l FROM journal_entry_document_links l JOIN journal_entries e ON e.id = l.entry_id
              WHERE l.supplier_id = ? AND l.doc_type = ? AND l.doc_id = ? AND l.note = ? AND {$owned}"
        )->execute([$supplierId, $docType, $docId, $this->entries->linkNote(), ...$params]);
        if ($docType === 'cash') {
            $this->db->pdo()->prepare(
                "UPDATE cash_documents d JOIN journal_entries e ON e.id = d.journal_entry_id
                    SET d.journal_entry_id = NULL
                  WHERE d.id = ? AND d.supplier_id = ? AND {$owned}"
            )->execute([$docId, $supplierId, ...$params]);
        }
    }

    /**
     * Doklady, u kterých zápis v deníku nečekáme: koncept k ruční kontrole, proforma
     * a přijatá záloha (Pohoda je neúčtuje).
     *
     * @return array<int,true>
     */
    /**
     * Doklady s nulovou celkovou částkou (bez DPH i s DPH, u pokladny částka dokladu).
     *
     * @param list<array{type:string,document_no:string,id:int|string}> $documents
     * @return array<string,true> typ|id
     */
    private function zeroTotalDocuments(int $supplierId, array $documents): array
    {
        $byType = [];
        foreach ($documents as $d) {
            $byType[$d['type']][] = (int) $d['id'];
        }
        $out = [];
        foreach ($byType as $type => $ids) {
            $sql = match ($type) {
                'invoice' => 'SELECT id FROM invoices WHERE supplier_id = ? AND total_with_vat = 0 AND total_without_vat = 0 AND id IN ',
                'purchase_invoice' => 'SELECT id FROM purchase_invoices WHERE supplier_id = ? AND total_with_vat = 0 AND total_without_vat = 0 AND id IN ',
                'cash' => 'SELECT id FROM cash_documents WHERE supplier_id = ? AND total_amount = 0 AND id IN ',
                default => null,
            };
            if ($sql === null) {
                continue;
            }
            foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
                $stmt = $this->db->pdo()->prepare($sql . '(' . implode(',', array_fill(0, count($chunk), '?')) . ')');
                $stmt->execute([$supplierId, ...$chunk]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $out[$type . '|' . (int) $id] = true;
                }
            }
        }
        return $out;
    }

    private function unbookedIds(string $table, int $supplierId): array
    {
        $advance = $table === 'invoices' ? "invoice_type = 'proforma'" : "document_kind = 'advance'";
        $stmt = $this->db->pdo()->prepare("SELECT id FROM {$table} WHERE supplier_id = ? AND (status = 'draft' OR {$advance})");
        $stmt->execute([$supplierId]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
