<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentFileRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Bank\BankTransactionReleaseService;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;
use PDO;

/**
 * Doklady o úhradě pro balíček podkladů (#356): soubory připojené ke zdrojům úhrad z listu „Úhrady“
 * ({@see JournalDocumentPaymentsService}), tedy k bankovnímu pohybu, pokladnímu dokladu a k zápisu platby.
 *
 * Úhradu nedokládá a do balíčku se jako doklad o úhradě nedává:
 *  - originál přijaté faktury (stejný otisk), i když ho aplikace nebo uživatel připojí k platbě,
 *  - podklad hrazené ostatní položky, který je připojený i k její platbě,
 *  - PDF výpisu z banky a vyúčtování GoPay, protože obsahují i jiné pohyby.
 *
 * Údaje pohybu skrývá list bez práva `bank` a údaje pokladního dokladu bez práva `cash`; soubory je nesou
 * také, proto platí totéž právo i pro ně. Dokumenty navíc potřebují právo k Dokumentům a svou viditelnost.
 * Čte se po dávkách, počet dotazů neroste s počtem dokladů.
 */
final class JournalDocumentPaymentFiles
{
    private const CHUNK = 500;

    /** Kanál úhrady → právo k jeho údajům. Zápočty jsou součástí účetnictví, zvláštní právo nemají. */
    private const RIGHTS = ['bank' => 'bank', 'cash' => 'cash'];

    /**
     * Druh zápisu (`source_type`) → právo k jeho souborům, je-li zápis sám platbou. Zařazený je každý druh
     * z {@see JournalSourceLabel}, nový druh bez zařazení shodí test.
     *
     * Výplata mezd se tímto druhem účtuje jen z bankovního pohybu, mzdy z pokladny účtuje pokladní doklad.
     * GoPay je peněžní účet a jeho agenda se čte s právem `bank`. Platba předpisu SVJ platbou není: vypořádává
     * pohyb nebo pokladní doklad, který má vlastní zápis `bank` nebo `cash`. Zápočty peněžní pohyb nemají.
     */
    public const SOURCE_RIGHTS = [
        'bank' => 'bank', 'card_settlement' => 'bank', 'card_writeoff' => 'bank', 'payroll_payment' => 'bank', 'gopay' => 'bank',
        'cash' => 'cash',
        'manual' => null, 'invoice' => null, 'purchase_invoice' => null, 'asset' => null, 'asset_disposal' => null,
        'depreciation' => null, 'closing' => null, 'opening' => null, 'fx_revaluation' => null, 'stock' => null,
        'stock_return_match' => null, 'stock_acquisition' => null, 'stock_tax' => null, 'stock_tax_vat' => null,
        'stock_adjustment' => null, 'provision' => null, 'income_tax' => null, 'profit_distribution' => null,
        'offset' => null, 'settlement' => null, 'small_asset_accrual' => null, 'prepaid_expense_accrual' => null,
        'deferred_revenue_accrual' => null, 'accrual_release' => null, 'accrual_termination' => null,
        'deferred_tax' => null, 'partner_share' => null, 'payroll' => null, 'payroll_travel' => null,
        'payroll_accident_insurance' => null, 'vat_clearing' => null, 'other_item' => null, 'unit_charge' => null,
        'unit_payment' => null, 'unit_payment_revision' => null, 'property_service_settlement' => null,
        'property_service_lifecycle' => null, 'property_funding' => null, 'nonprofit_capital' => null,
        'nonprofit_membership' => null,
    ];

    /** Kanál úhrady → druh entity, ke které se v sekci Dokumenty připojují soubory. */
    private const ENTITY_TYPES = ['bank' => 'bank_transaction', 'cash' => 'cash_document'];

    /** Kanál úhrady → druhy zápisu, jejichž `source_id` je zdroj úhrady. */
    private const ENTRY_SOURCES = [
        'bank'       => BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES,
        'cash'       => ['cash'],
        'offset'     => ['offset'],
        'settlement' => ['settlement'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly DocumentRepository $documents,
        private readonly DocumentFileRepository $documentFiles,
        private readonly PurchaseInvoicePdfArchiver $purchaseArchive,
    ) {}

    /**
     * @param list<array<string,mixed>> $rows řádky listu Úhrady (`source`, `document_kind`, `document_id`)
     * @param array<string,mixed> $access přístupy ({@see JournalDocumentPackageService::accessFromRequest()})
     * @param bool $readFiles dopočítat otisk starších originálů bez uloženého otisku (jen úloha na pozadí)
     * @return array<string, array{channel:string, id:int, files:list<array<string,mixed>>, denied:bool, original:bool, statement:bool, print:bool}>
     *         klíč řádku ({@see rowKey()}) → soubory; `denied` = doklad existuje, uživatel k němu nemá přístup,
     *         `original` = vynechaný originál přijaté faktury, `own` = vynechaný podklad hrazené položky, `statement` = vynechané PDF výpisu, `print` = místo souboru se přiloží pokladní doklad z aplikace
     */
    public function forRows(int $supplierId, ?int $userId, array $rows, array $access, bool $readFiles): array
    {
        $out = [];
        $ids = [];
        $items = [];
        foreach ($rows as $row) {
            $source = $row['source'] ?? null;
            if ($source !== null) {
                $ids[$source['channel']][$source['id']] = $source['id'];
                $key = self::rowKey($row);
                $out[$key] = $source + ['files' => [], 'denied' => false, 'original' => false, 'own' => false, 'statement' => false, 'print' => false];
                if ($row['document_kind'] === 'other_item') {
                    $items[$key] = (int) $row['document_id'];
                }
            }
        }
        if ($out === []) {
            return [];
        }
        $documentsAllowed = (bool) ($access['documents'] ?? false);
        $viewer = $documentsAllowed
            ? DocumentViewerContext::fromJobParams((array) ($access['viewer'] ?? []), $userId)
            : DocumentViewerContext::companyOnly();
        [$entries, $owners] = $this->owners($supplierId, $ids);
        $linked = [];
        foreach (self::ENTITY_TYPES + ['internal_document' => 'internal_document'] as $channel => $entityType) {
            foreach (array_chunk(array_keys($owners[$channel] ?? []), self::CHUNK) as $chunk) {
                foreach ($this->documents->listByEntities($supplierId, $entityType, $chunk, $viewer) as $row) {
                    $linked[] = [$owners[$channel][$row['entity_id']], $row];
                }
            }
        }
        foreach (array_chunk(array_keys($entries), self::CHUNK) as $chunk) {
            foreach ($this->documents->listByEntities($supplierId, 'journal_entry', $chunk, $viewer) as $row) {
                $linked[] = [$entries[$row['entity_id']], $row];
            }
        }
        $attachments = $this->journalAttachments($supplierId, array_keys($entries));

        $moreFiles = $documentsAllowed
            ? $this->documentFiles->listActiveByDocuments($supplierId, array_map(static fn (array $l): int => $l[1]['id'], $linked)) : [];
        $files = array_fill_keys(array_map(self::key(...), $out), []);
        foreach ($linked as [$keys, $row]) {
            foreach ($keys as $key => $right) {
                array_push($files[$key], ...self::candidates([$row], $moreFiles, [], $right, $access));
            }
        }
        foreach ($attachments as $entryId => $rowsOfEntry) {
            foreach ($entries[$entryId] as $key => $right) {
                array_push($files[$key], ...self::candidates([], [], $rowsOfEntry, $right, $access));
            }
        }
        $invoiceIds = array_column(array_filter($rows, static fn (array $r): bool => $r['document_kind'] === 'purchase_invoice'), 'document_id');
        $selected = $this->select($supplierId, array_map(static fn (array $s): array => $files[self::key($s)], $out), $invoiceIds, $readFiles, $items);
        $nativeCash = $this->nativeCash($supplierId, array_values($ids['cash'] ?? []));
        foreach ($out as $key => $source) {
            $out[$key] = $selected[$key] + $source;
            if ($source['channel'] === 'cash' && $out[$key]['files'] === [] && isset($nativeCash[$source['id']])) {
                $out[$key][($access[self::RIGHTS['cash']] ?? false) ? 'print' : 'denied'] = true;
            }
        }
        return $out;
    }

    /**
     * Soubory platby s příznakem, zda je uživatel smí dostat: dokumenty (hlavní soubor, další soubory,
     * odpojené podpisy) s právem k Dokumentům a k platbě, přílohy zápisu s právem k platbě. O tom, které
     * z nich k platbě patří, rozhoduje {@see select()}.
     *
     * @param list<array<string,mixed>> $documents řádky {@see DocumentRepository::listByEntities()}
     * @param array<int, list<array<string,mixed>>> $documentFiles další soubory dokumentů
     * @param list<array<string,mixed>> $attachments přílohy zápisu ({@see journalAttachments()})
     * @param ?string $right právo k platbě ({@see rightForSource()})
     * @param array<string,mixed> $access
     * @return list<array<string,mixed>>
     */
    public static function candidates(array $documents, array $documentFiles, array $attachments, ?string $right, array $access): array
    {
        $denied = $right !== null && !($access[$right] ?? false);
        $out = [];
        foreach ($documents as $row) {
            foreach ([$row, ...($documentFiles[$row['id']] ?? [])] as $n => $file) {
                $out[] = ['kind' => 'document', 'name' => $file['original_name'] ?? $row['original_name'], 'size' => (int) $file['size_bytes'],
                    'sha256' => $file['sha256'], 'filename' => $file['filename'], 'denied' => $denied || !($access['documents'] ?? false),
                    // Odpojený podpis patří k podepsanému dokumentu.
                    'document' => $row['signature_for_id'] ?? $row['id'], 'main' => $n === 0 && $row['signature_for_id'] === null];
            }
        }
        foreach ($attachments as $file) {
            $out[] = ['kind' => 'journal_attachment', 'name' => $file['original_name'], 'size' => $file['size_bytes'], 'sha256' => $file['sha256'],
                'filename' => $file['filename'], 'denied' => $denied, 'document' => null, 'main' => true];
        }
        return $out;
    }

    /**
     * Které soubory platby do balíčku patří. Jediné místo rozhodnutí, pro soubory úhrad i pro řádek soupisky,
     * který je sám platbou. Nepatří tam PDF výpisu (obsahuje i jiné pohyby) a u úhrady originál faktury;
     * podpis a další soubory takového dokumentu se posuzují jako on sám. Na vynechaný soubor se neupozorňuje
     * jako na nepřístupný. Soubor od zápisu společné alokace (`allocation`) podkladem řádku není: bez práva
     * se nevydá, ale nepřístupný je jen společný podklad (`allocation_denied`), ne originál řádku.
     *
     * @param array<array-key, list<array<string,mixed>>> $filesBySource zdroj → soubory z {@see candidates()}
     * @param ?list<int> $invoiceIds faktury, jejichž úhrady se dokládají; null = řádek je sám platbou, originál faktury se nevyřazuje
     * @param bool $readFiles dopočítat otisk starších originálů bez uloženého otisku
     * @param array<string,int> $items klíč → ostatní položka, jejíž úhradu soubory dokládají
     * @return array<array-key, array{files:list<array<string,mixed>>, denied:bool, allocation_denied:bool, original:bool, own:bool, statement:bool}>
     */
    public function select(int $supplierId, array $filesBySource, ?array $invoiceIds, bool $readFiles, array $items = []): array
    {
        $files = array_merge(...array_values($filesBySource));
        // Otisk hlavního souboru dokumentu; podepsaný dokument mezi soubory být nemusí, stačí jeho podpis.
        $documents = array_column(array_filter($files, static fn (array $f): bool => $f['main'] && $f['document'] !== null), 'sha256', 'document');
        $signed = $this->documentHashes($supplierId, array_values(array_diff(array_filter(array_column($files, 'document')), array_keys($documents))));
        $documents += array_column($signed, 'sha256', 'id');
        $hashes = array_values(array_filter(array_unique([...array_column($files, 'sha256'), ...$documents]), static fn (string $h): bool => $h !== ''));
        $statements = $this->statements($supplierId, $hashes);
        $originals = [];
        $itemOriginals = $this->itemOriginals($supplierId, array_values($items), $hashes);
        if ($invoiceIds !== null) {
            $sizes = array_fill_keys([...array_column($files, 'size'), ...array_column($signed, 'size_bytes')], true);
            $originals = $this->purchaseOriginals($supplierId, $hashes)
                + ($readFiles && $hashes !== [] ? $this->originalsWithoutHash($supplierId, $invoiceIds, $sizes) : []);
        }
        $is = static fn (array $file, array $set): bool => self::sameAs($file, $documents, $set);

        $out = [];
        foreach ($filesBySource as $key => $sourceFiles) {
            $accessible = array_filter($sourceFiles, static fn (array $f): bool => !$f['denied']);
            // Podklad položky patří jen k ní: tentýž soubor u společné platby může dokládat úhradu jiného dokladu.
            $own = $itemOriginals[$items[$key] ?? 0] ?? [];
            $belongs = static fn (array $f): bool => $f['sha256'] !== '' && !$is($f, $originals) && !$is($f, $own) && !$is($f, $statements);
            $selected = array_values(array_filter($accessible, $belongs));
            $readable = array_column($selected, 'sha256', 'sha256');
            $denied = array_filter($sourceFiles, static fn (array $f): bool => $f['denied'] && $belongs($f) && !isset($readable[$f['sha256']]));
            $out[$key] = [
                'files'     => $selected,
                'denied'    => array_any($denied, static fn (array $f): bool => !($f['allocation'] ?? false)),
                'allocation_denied' => array_any($denied, static fn (array $f): bool => $f['allocation'] ?? false),
                'original'  => array_any($accessible, static fn (array $f): bool => $is($f, $originals)),
                'own'       => array_any($accessible, static fn (array $f): bool => $is($f, $own)),
                // U řádku, který je sám platbou, vysvětluje vynechaný výpis chybějící podklad i tomu, kdo k němu nemá právo.
                'statement' => array_any($invoiceIds === null ? $sourceFiles : $accessible, static fn (array $f): bool => $is($f, $statements)),
            ];
        }
        return $out;
    }

    /**
     * Je soubor, nebo dokument, ke kterému patří, mezi otisky? Prázdný otisk (nečitelný soubor) se neshoduje s ničím.
     *
     * @param array{sha256:string, document:?int} $file
     * @param array<int,string> $documents dokument → otisk hlavního souboru
     * @param array<string,true> $hashes
     */
    public static function sameAs(array $file, array $documents, array $hashes): bool
    {
        $main = $file['document'] !== null ? $documents[$file['document']] ?? '' : '';
        return ($file['sha256'] !== '' && isset($hashes[$file['sha256']])) || ($main !== '' && isset($hashes[$main]));
    }

    /**
     * Právo k souborům řádku soupisky, který je sám platbou; jiný druh dokladu nebo zápisu null.
     */
    public static function rightForSource(string $sourceType): ?string
    {
        return self::SOURCE_RIGHTS[$sourceType] ?? null;
    }

    /**
     * Druhy zápisů deníku (řádky soupisky bez vlastního dokladu).
     *
     * @param list<int> $entryIds
     * @return array<int,string> zápis → `source_type`
     */
    public function entrySources(int $supplierId, array $entryIds): array
    {
        $out = [];
        foreach (array_chunk($entryIds, self::CHUNK) as $chunk) {
            foreach ($this->rows('SELECT id, source_type FROM journal_entries WHERE supplier_id = ? AND id IN (' . self::marks($chunk) . ')', [$supplierId, ...$chunk]) as $row) {
                $out[(int) $row['id']] = (string) $row['source_type'];
            }
        }
        return $out;
    }

    /**
     * Bankovní pohyb řádku soupisky, jehož zápis nemá druh `bank`: vypořádání a uzavření platby kartou
     * (`source_id` je přímo pohyb), výplata mezd (přes spárování) a výplata GoPay (přes vyúčtování, i když
     * výplata zatím čeká na zaúčtování a má jen spárované avízo). Ostatní
     * pohyby GoPay (platba, vratka, poplatek) vlastní bankovní pohyb nemají: výplata je souhrn celého
     * vyúčtování a potvrzení o ní je nedokládá.
     *
     * @param array<string, list<int>> $idsByKind druh dokladu → ID
     * @return array<string, array<int,int>> druh → ID dokladu → pohyb
     */
    public function movements(int $supplierId, array $idsByKind): array
    {
        $out = [];
        foreach (array_diff(BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES, ['bank']) as $kind) {
            $out[$kind] = array_combine($idsByKind[$kind] ?? [], $idsByKind[$kind] ?? []);
        }
        foreach ([
            'payroll_payment' => 'SELECT m.id, m.bank_transaction_id AS tx FROM payroll_payment_matches m WHERE m.supplier_id = ? AND m.bank_transaction_id IS NOT NULL AND m.id IN ',
            'gopay'           => "SELECT m.id, COALESCE(c.bank_transaction_id, c.payout_match_transaction_id) AS tx FROM gopay_movements m
                                    JOIN gopay_clearings c ON c.id = m.clearing_id AND c.supplier_id = m.supplier_id
                                     AND (c.bank_transaction_id IS NOT NULL OR c.payout_match_transaction_id IS NOT NULL)
                                   WHERE m.supplier_id = ? AND m.movement_type = 'payout' AND m.id IN ",
        ] as $kind => $sql) {
            foreach (array_chunk($idsByKind[$kind] ?? [], self::CHUNK) as $chunk) {
                foreach ($this->rows($sql . '(' . self::marks($chunk) . ')', [$supplierId, ...$chunk]) as $row) {
                    $out[$kind][(int) $row['id']] = (int) $row['tx'];
                }
            }
        }
        return $out;
    }

    /**
     * Platby společné pro víc dokladů, i mimo výběr balíčku: jediné místo tohoto pravidla. Soubor takové platby může
     * nést údaje jiných osob a její zpráva číslo cizího dokladu. Bankovní pohyb i pokladní doklad hradí buď faktury,
     * nebo ostatní položky, nebo mzdové závazky; souběh vylučují spouště databáze (`trg_other_item_allocation_insert`,
     * `trg_payroll_match_global_evidence_insert` a jejich protějšky u `payment_matches`). U mezd se počítají i vrácení:
     * mají vlastní pohyb opačného směru, a vrátí-li banka víc výplat najednou, nese údaje všech.
     *
     * Platba s jediným dokladem může být společná taky: `partial` říká, že součet uložených úhrad je menší než její
     * částka, a potvrzení tedy může nést i platby, které evidence nezná. Porovnává se jen ve stejné měně, bez přepočtu;
     * úhrada v jiné měně nebo bez uložené částky (`matched_invoice_id`) o zbytku nevypovídá. Platba bez jediné úhrady
     * se nehodnotí. Pokladní doklad k faktuře vlastní rozpis úhrady nemá: nad její částku k úhradě o zbytku evidence
     * neví, rozdíl pod korunu je zaokrouhlení hotovosti. Zápočet částku platby nemá, převzatý zápis platby má částku svého pohybu nebo pokladního dokladu
     * a jeho vypořádání je v korunách. Na listu Úhrady `partial` nic nemění, tam rozhoduje `count`.
     *
     * @param 'bank'|'cash'|'journal' $channel pohyb, pokladní doklad, zápis zápočtu
     * @param list<int> $ids
     * @return array<int, array{count:int, payroll:bool, partial:bool}> platba → počet dokladů nebo mzdových závazků;
     *         jen platby s víc doklady nebo nespárované celé
     */
    public function sharedPayments(int $supplierId, string $channel, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $in = self::marks($chunk);
            // Úhrada: platba, doklad, částka a její měna (NULL = měna platby). Tutéž úhradu faktury může nést víc tabulek.
            // Vratka vydaného dokladu je v `payment_matches` v měně dokladu, z importu v měně pohybu: hodnotí se jen, když jsou stejné.
            [$sql, $params] = match ($channel) {
                'bank' => ["SELECT pm.bank_transaction_id AS source_id, 'purchase_invoice' AS kind, pm.purchase_invoice_id AS doc_id, SUM(pm.amount) AS amount, NULL AS currency
                              FROM payment_matches pm WHERE pm.bank_transaction_id IN ({$in}) AND pm.purchase_invoice_id IS NOT NULL
                             GROUP BY pm.bank_transaction_id, pm.purchase_invoice_id
                            UNION ALL
                            SELECT pm.bank_transaction_id, 'invoice', pm.invoice_id, SUM(pm.amount), MAX(cur.code)
                              FROM payment_matches pm LEFT JOIN invoices i ON i.id = pm.invoice_id LEFT JOIN currencies cur ON cur.id = i.currency_id
                             WHERE pm.bank_transaction_id IN ({$in}) AND pm.invoice_id IS NOT NULL
                             GROUP BY pm.bank_transaction_id, pm.invoice_id
                            UNION ALL
                            SELECT ip.bank_transaction_id, 'invoice', ip.invoice_id, ip.amount, ip.currency
                              FROM invoice_payments ip WHERE ip.bank_transaction_id IN ({$in})
                            UNION ALL
                            SELECT mt.id, 'invoice', mt.matched_invoice_id, NULL, NULL
                              FROM bank_transactions mt WHERE mt.id IN ({$in}) AND mt.matched_invoice_id IS NOT NULL
                            UNION ALL
                            SELECT oa.bank_transaction_id, 'other_item', oa.other_item_id, oa.amount + oa.interest_amount + oa.fee_amount, oi.currency
                              FROM other_item_allocations oa JOIN other_items oi ON oi.id = oa.other_item_id
                             WHERE oa.bank_transaction_id IN ({$in}) AND oa.reversed_on IS NULL
                            UNION ALL
                            SELECT bt.id, 'payroll', m.liability_id, ABS(SUM(m.amount_minor)) / 100, NULL
                              FROM bank_transactions bt
                              JOIN payroll_payment_matches m ON m.supplier_id = ? AND m.bank_statement_id = bt.statement_id AND m.bank_transaction_id = bt.id
                             WHERE bt.id IN ({$in})
                             GROUP BY bt.id, m.liability_id", [...array_merge(...array_fill(0, 5, $chunk)), $supplierId, ...$chunk]],
                'cash' => ["SELECT oa.cash_document_id AS source_id, 'other_item' AS kind, oa.other_item_id AS doc_id,
                                   oa.amount + oa.interest_amount + oa.fee_amount AS amount, oi.currency
                              FROM other_item_allocations oa JOIN other_items oi ON oi.id = oa.other_item_id
                             WHERE oa.cash_document_id IN ({$in}) AND oa.reversed_on IS NULL
                            UNION ALL
                            SELECT m.cash_document_id, 'payroll', m.liability_id, ABS(SUM(m.amount_minor)) / 100, NULL
                              FROM payroll_payment_matches m WHERE m.supplier_id = ? AND m.cash_document_id IN ({$in})
                             GROUP BY m.cash_document_id, m.liability_id
                            UNION ALL
                            SELECT STRAIGHT_JOIN c.id, 'purchase_invoice', c.purchase_invoice_id,
                                   IF(COALESCE(c.amount_foreign, c.total_amount) - ABS(pi.amount_to_pay) < 1, COALESCE(c.amount_foreign, c.total_amount), ABS(pi.amount_to_pay)), pc.code
                              FROM cash_documents c
                              JOIN purchase_invoices pi ON pi.id = c.purchase_invoice_id AND pi.supplier_id = c.supplier_id
                              JOIN currencies pc ON pc.id = pi.currency_id
                             WHERE c.supplier_id = ? AND c.id IN ({$in}) AND c.status = 'posted'
                            UNION ALL
                            SELECT STRAIGHT_JOIN c.id, 'invoice', c.invoice_id,
                                   IF(COALESCE(c.amount_foreign, c.total_amount) - ABS(COALESCE(ip.amount, i.amount_to_pay)) < 1, COALESCE(c.amount_foreign, c.total_amount), ABS(COALESCE(ip.amount, i.amount_to_pay))),
                                   COALESCE(ip.currency, ic.code)
                              FROM cash_documents c
                              JOIN invoices i ON i.id = c.invoice_id AND i.supplier_id = c.supplier_id
                              JOIN currencies ic ON ic.id = i.currency_id
                              LEFT JOIN invoice_payments ip ON ip.id = c.invoice_payment_id AND ip.invoice_id = c.invoice_id
                             WHERE c.supplier_id = ? AND c.id IN ({$in}) AND c.status = 'posted'", [...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk]],
                'journal' => ["SELECT ja.entry_id AS source_id, ja.doc_type AS kind, ja.doc_id, SUM(ja.amount) AS amount, 'CZK' AS currency
                              FROM journal_settlement_allocations ja FORCE INDEX (uq_jsa_line_doc)
                             WHERE ja.supplier_id = ? AND ja.entry_id IN ({$in}) AND ja.kind = 'settlement' AND ja.released_on IS NULL
                             GROUP BY ja.entry_id, ja.doc_type, ja.doc_id", [$supplierId, ...$chunk]],
            };
            [$paymentSql, $paymentIds] = match ($channel) {
                'bank' => ["SELECT bt.id, ABS(bt.amount) AS amount, UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), 'CZK')) AS currency
                              FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id WHERE bt.id IN ({$in})", $chunk],
                'cash' => ["SELECT cd.id, ABS(COALESCE(cd.amount_foreign, cd.total_amount)) AS amount, UPPER(COALESCE(NULLIF(cd.currency_code, ''), 'CZK')) AS currency
                              FROM cash_documents cd WHERE cd.id IN ({$in})", $chunk],
                'journal' => ["SELECT je.id, ABS(COALESCE(bt.amount, cd.amount_foreign, cd.total_amount)) AS amount,
                                      UPPER(COALESCE(NULLIF(bt.currency, ''), NULLIF(bs.currency, ''), NULLIF(cd.currency_code, ''), 'CZK')) AS currency
                              FROM journal_entries je
                              LEFT JOIN bank_transactions bt ON je.source_type IN ('" . implode("', '", BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES) . "') AND bt.id = je.source_id
                              LEFT JOIN bank_statements bs ON bs.id = bt.statement_id
                              LEFT JOIN cash_documents cd ON je.source_type = 'cash' AND cd.id = je.source_id
                             WHERE je.supplier_id = ? AND je.id IN ({$in})", [$supplierId, ...$chunk]],
            };
            foreach ($this->rows("SELECT u.source_id, COUNT(*) AS documents, MAX(u.kind = 'payroll') AS payroll,
                                         COALESCE(COUNT(u.amount) = COUNT(*) AND SUM(u.amount) > 0 AND SUM(u.amount) < MAX(u.payment_amount), 0) AS is_partial
                                    FROM (SELECT d.source_id, d.kind, d.doc_id, MAX(p.amount) AS payment_amount,
                                                 MAX(IF(d.currency IS NULL OR d.currency = p.currency, d.amount, NULL)) AS amount
                                            FROM ({$sql}) d LEFT JOIN ({$paymentSql}) p ON p.id = d.source_id
                                           GROUP BY d.source_id, d.kind, d.doc_id) u
                                   GROUP BY u.source_id HAVING documents > 1 OR is_partial = 1", [...$params, ...$paymentIds]) as $row) {
                $out[(int) $row['source_id']] = ['count' => (int) $row['documents'], 'payroll' => (bool) $row['payroll'], 'partial' => (bool) $row['is_partial']];
            }
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string,mixed>> id, sha256, size_bytes
     */
    private function documentHashes(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($out, ...$this->rows('SELECT id, sha256, size_bytes FROM documents WHERE supplier_id = ? AND id IN (' . self::marks($chunk) . ')', [$supplierId, ...$chunk]));
        }
        return $out;
    }

    /**
     * Klíč souborů řádku listu Úhrady. U ostatní položky nese i ji: jeden pohyb nebo zápis může hradit
     * víc položek a podkladem je u každé jiný dokument.
     *
     * @param array<string,mixed> $row
     */
    public static function rowKey(array $row): string
    {
        return self::key($row['source']) . ($row['document_kind'] === 'other_item' ? '#' . $row['document_id'] : '');
    }

    /** @param array{channel:string, id:int} $source */
    public static function key(array $source): string
    {
        return $source['channel'] . ':' . $source['id'];
    }

    /**
     * Přílohy zápisů deníku.
     *
     * @param list<int> $entryIds
     * @return array<int, list<array{sha256:string, filename:string, original_name:string, size_bytes:int}>>
     */
    public function journalAttachments(int $supplierId, array $entryIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($entryIds)), self::CHUNK) as $chunk) {
            foreach ($this->rows('SELECT entry_id, sha256, filename, original_name, size_bytes FROM journal_entry_attachments
                  WHERE supplier_id = ? AND entry_id IN (' . self::marks($chunk) . ') ORDER BY entry_id, uploaded_at, id', [$supplierId, ...$chunk]) as $row) {
                $out[(int) $row['entry_id']][] = [
                    'sha256'        => (string) $row['sha256'],
                    'filename'      => (string) $row['filename'],
                    'original_name' => (string) ($row['original_name'] ?: $row['filename']),
                    'size_bytes'    => (int) ($row['size_bytes'] ?? 0),
                ];
            }
        }
        return $out;
    }

    /**
     * Kde hledat soubory zdrojů úhrad: platné zápisy a pohyby či pokladní doklady. Příloha stornovaného
     * zápisu úhradu nedokládá, ať ho storno od pohybu odpojilo (zrušení zaúčtování, `source_id` = NULL),
     * nebo ne (ruční storno v Deníku).
     *
     * Zápočet z převodu z jiného programu má místo vlastního zápisu vazbu na zápis (`journal_entry_id`):
     * na interní doklad, nebo na zápis bankovního pohybu, který fakturu doplatil o poplatek či kurzový
     * rozdíl. Pak ho dokládají i soubory toho pohybu a platí pro ně právo k němu.
     *
     * Zápočet ostatní položky (`journal`) je zápis deníku sám: ruční, interního dokladu, nebo převzatý
     * zápis pohybu či pokladního dokladu. Platí pro něj totéž a navíc dokumenty jeho interního dokladu.
     *
     * @param array<string, array<int,int>> $ids kanál → zdroje
     * @return array{0:array<int,array<string,?string>>, 1:array<string,array<int,array<string,?string>>>}
     *         zápis → klíč zdroje → právo k jeho souborům; kanál → ID pohybu nebo dokladu → totéž
     */
    private function owners(int $supplierId, array $ids): array
    {
        $entries = [];
        $owners = [];
        foreach (self::ENTRY_SOURCES as $channel => $types) {
            foreach ($ids[$channel] ?? [] as $id) {
                $owners[$channel][$id][$channel . ':' . $id] = self::RIGHTS[$channel] ?? null;
            }
            foreach (array_chunk(array_values($ids[$channel] ?? []), self::CHUNK) as $chunk) {
                foreach ($this->rows('SELECT id, source_id FROM journal_entries WHERE supplier_id = ? AND source_type IN (' . self::marks($types) . ')
                       AND source_id IN (' . self::marks($chunk) . ') AND reversed_by IS NULL', [$supplierId, ...$types, ...$chunk]) as $row) {
                    $entries[(int) $row['id']][$channel . ':' . $row['source_id']] = self::RIGHTS[$channel] ?? null;
                }
            }
        }
        foreach ([
            'settlement' => ['s.id, NULL AS internal_id', 'invoice_settlements s
                                    JOIN journal_entries e ON e.id = s.journal_entry_id AND e.supplier_id = s.supplier_id AND e.reversed_by IS NULL'],
            'journal'    => ['s.id, idoc.id AS internal_id', 'journal_entries s
                                    JOIN journal_entries e ON e.id = s.id AND e.supplier_id = s.supplier_id AND e.reversed_by IS NULL
                               LEFT JOIN internal_documents idoc ON idoc.supplier_id = s.supplier_id AND idoc.journal_entry_id = s.id'],
        ] as $kind => [$columns, $from]) foreach (array_chunk(array_values($ids[$kind] ?? []), self::CHUNK) as $chunk) {
            foreach ($this->rows("SELECT {$columns}, e.id AS entry_id, e.source_type, e.source_id, bs.id AS statement_id
                                    FROM {$from}
                               LEFT JOIN bank_transactions bt ON e.source_type IN ('" . implode("', '", BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES) . "') AND bt.id = e.source_id
                               LEFT JOIN bank_statements bs ON bs.id = bt.statement_id AND bs.supplier_id = s.supplier_id
                                   WHERE s.supplier_id = ? AND s.id IN (" . self::marks($chunk) . ')', [$supplierId, ...$chunk]) as $row) {
                $channel = array_find_key(self::ENTRY_SOURCES, static fn (array $types): bool => in_array($row['source_type'], $types, true));
                $right = self::rightForSource((string) $row['source_type']);
                // Pohyb z výpisu cizí firmy list neukáže, jeho soubory proto také ne.
                if ($channel === 'bank' && $row['source_id'] !== null && $row['statement_id'] === null) {
                    continue;
                }
                $key = $kind . ':' . $row['id'];
                $entries[(int) $row['entry_id']][$key] = $right;
                if ($row['internal_id'] !== null) {
                    $owners['internal_document'][(int) $row['internal_id']][$key] = $right;
                }
                // Jen druhy, jejichž source_id je přímo pohyb nebo pokladní doklad (ne spárování mzdy či pohyb GoPay).
                if (isset(self::ENTITY_TYPES[$channel ?? '']) && $row['source_id'] !== null) {
                    $owners[$channel][(int) $row['source_id']][$key] = $right;
                }
            }
        }
        return [$entries, $owners];
    }

    /**
     * Které z otisků jsou originálem některé přijaté faktury firmy: v archivu faktur, její strojový zdroj
     * (ISDOC), nebo (faktura bez archivovaného PDF) dokument u faktury. Faktura nemusí být v balíčku, pohyb
     * může hradit i jinou. U fotky a ISDOCX z příchozí schránky je `pdf_hash` otisk zdroje, ne uloženého
     * PDF; to se pozná podle cesty, která nese začátek otisku obsahu.
     *
     * @param list<string> $hashes
     * @return array<string,true>
     */
    private function purchaseOriginals(int $supplierId, array $hashes): array
    {
        $out = [];
        foreach (array_chunk($hashes, self::CHUNK) as $chunk) {
            $in = self::marks($chunk);
            $paths = [];
            foreach ($chunk as $hash) {
                $paths[PurchaseInvoicePdfArchiver::shardedRelPath($supplierId, $hash)] = $hash;
            }
            foreach ($this->rows("SELECT ap.pdf_path FROM purchase_invoices ap WHERE ap.supplier_id = ? AND ap.pdf_path IN ({$in})",
                [$supplierId, ...array_keys($paths)]) as $row) {
                if (isset($paths[(string) $row['pdf_path']])) {
                    $out[$paths[(string) $row['pdf_path']]] = true;
                }
            }
            foreach ($this->rows("SELECT pi.pdf_hash AS hash FROM purchase_invoices pi WHERE pi.supplier_id = ? AND pi.pdf_hash IN ({$in})
                                  UNION
                                  SELECT si.source_hash FROM purchase_invoices si WHERE si.supplier_id = ? AND si.source_hash IN ({$in})
                                  UNION
                                  SELECT d.sha256 FROM documents d
                                    JOIN document_links l ON l.supplier_id = d.supplier_id AND l.document_id = d.id AND l.entity_type = 'purchase_invoice'
                                    JOIN purchase_invoices dpi ON dpi.supplier_id = l.supplier_id AND dpi.id = l.entity_id AND COALESCE(dpi.pdf_path, '') = ''
                                   WHERE d.supplier_id = ? AND d.sha256 IN ({$in}) AND d.deleted_at IS NULL",
                [$supplierId, ...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk]) as $row) {
                $out[strtolower((string) $row['hash'])] = true;
            }
        }
        return $out;
    }

    /**
     * Které z otisků jsou podkladem ostatní položky (dokument připojený k ní). Je v balíčku jako její
     * originál; že je připojený i k její platbě, z něj doklad o úhradě nedělá.
     *
     * @param list<int> $itemIds
     * @param list<string> $hashes
     * @return array<int, array<string,true>> položka → otisky
     */
    private function itemOriginals(int $supplierId, array $itemIds, array $hashes): array
    {
        $out = [];
        $wanted = array_fill_keys($hashes, true);
        foreach ($hashes !== [] ? array_chunk(array_values(array_unique($itemIds)), self::CHUNK) : [] as $chunk) {
            foreach ($this->rows("SELECT l.entity_id, d.sha256 FROM document_links l
                                    JOIN documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id AND d.deleted_at IS NULL
                                   WHERE l.supplier_id = ? AND l.entity_type = 'other_item' AND l.entity_id IN (" . self::marks($chunk) . ')', [$supplierId, ...$chunk]) as $row) {
                if (isset($wanted[(string) $row['sha256']])) {
                    $out[(int) $row['entity_id']][(string) $row['sha256']] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Otisky originálů hrazených faktur, které ho uložený nemají. Čte se jen soubor, jehož velikost má
     * i některý z dokladů o úhradě.
     *
     * @param list<int> $invoiceIds
     * @param array<int,true> $sizes
     * @return array<string,true>
     */
    private function originalsWithoutHash(int $supplierId, array $invoiceIds, array $sizes): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($invoiceIds)), self::CHUNK) as $chunk) {
            foreach ($this->rows('SELECT pi.pdf_path FROM purchase_invoices pi WHERE pi.supplier_id = ? AND pi.id IN (' . self::marks($chunk) . ")
                       AND COALESCE(pi.pdf_path, '') <> '' AND COALESCE(pi.pdf_hash, '') = ''", [$supplierId, ...$chunk]) as $row) {
                $path = $this->purchaseArchive->resolveAbsolutePath((string) $row['pdf_path']);
                if ($path !== null && isset($sizes[(int) @filesize($path)])) {
                    $hash = @hash_file('sha256', $path);
                    if ($hash !== false) {
                        $out[$hash] = true;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Které z otisků jsou soubor výpisu z banky (PDF přiložené k výpisu, nebo výpis nahraný jako PDF),
     * nebo vyúčtování GoPay (PDF i nahrané XML): to také nese pohyby jiných dokladů. Otisk PDF vyúčtování index nemá,
     * prochází se jen vyúčtování firmy (jedno na výplatu, tedy nejvýš stovky ročně).
     * Počítá se i starší výpis bez určené firmy: soubor se jen vynechá, údaje výpisu se neukazují.
     *
     * @param list<string> $hashes
     * @return array<string,true>
     */
    private function statements(int $supplierId, array $hashes): array
    {
        $out = [];
        foreach (array_chunk($hashes, self::CHUNK) as $chunk) {
            $in = self::marks($chunk);
            foreach ($this->rows("SELECT bs.file_hash AS hash FROM bank_statements bs WHERE bs.supplier_id = ? AND bs.file_hash IN ({$in})
                                  UNION
                                  SELECT os.file_hash FROM bank_statements os WHERE os.supplier_id IS NULL AND os.file_hash IN ({$in})
                                  UNION
                                  SELECT ps.pdf_hash FROM bank_statements ps WHERE (ps.supplier_id = ? OR ps.supplier_id IS NULL) AND ps.pdf_hash IN ({$in})
                                  UNION
                                  SELECT gc.pdf_hash FROM gopay_clearings gc WHERE gc.supplier_id = ? AND gc.pdf_hash IN ({$in})
                                  UNION
                                  SELECT gx.file_hash FROM gopay_clearings gx WHERE gx.supplier_id = ? AND gx.file_hash IN ({$in})",
                [$supplierId, ...$chunk, ...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk, $supplierId, ...$chunk]) as $row) {
                $out[strtolower((string) $row['hash'])] = true;
            }
        }
        return $out;
    }

    /**
     * Pokladní doklady vystavené v aplikaci. Doklad převzatý z jiného programu má originál tam,
     * PDF z aplikace by se za něj vydávalo.
     *
     * @param list<int> $ids
     * @return array<int,true>
     */
    private function nativeCash(int $supplierId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->rows("SELECT cd.id FROM cash_documents cd WHERE cd.supplier_id = ? AND cd.id IN (" . self::marks($chunk) . ")
                       AND cd.status = 'posted' AND NOT " . TakenOverRecord::existsSql(TakenOverRecord::CASH_DOCUMENT, 'cd.supplier_id', 'cd.id'),
                [$supplierId, ...$chunk]) as $row) {
                $out[(int) $row['id']] = true;
            }
        }
        return $out;
    }

    /** @param list<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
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
