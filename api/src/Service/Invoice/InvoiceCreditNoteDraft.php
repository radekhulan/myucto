<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockTrackingRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\Product\ProductPostingDefaults;
use MyInvoice\Service\Oss\OssPeriod;
use MyInvoice\Service\SalesQuote\QuoteInvoiceOrigin;

final class InvoiceCreditNoteDraft
{
    public function __construct(
        private readonly Connection $db,
        private readonly InvoiceCalculator $calc,
        private readonly TaxConstantsRepository $taxConstants,
        private readonly StockTrackingRepository $stockTracking,
    ) {}

    public function create(array $invoice, int $userId, string $reason = '', ?string $today = null): int
    {
        $pdo = $this->db->pdo();
        $today ??= (string) $pdo->query('SELECT CURRENT_DATE')->fetchColumn();
        $supportsOss = $this->db->hasColumn('invoice_items', 'oss_applicable');
        // Vlastní guard, ne společný se zbytkem OSS sloupců: mezi migracemi 0137 a 1293
        // je řada verzí (shodně s InvoiceRepository::supportsOssManualReview()).
        $supportsManualReview = $supportsOss
            && $this->db->hasColumn('invoice_items', 'oss_needs_manual_review');
        $supportsTracking = $this->db->hasColumn('invoice_items', 'tracking_json');
        $supportsLineDiscount = $this->db->hasColumn('invoice_items', LineDiscount::LIST_COLUMN);
        // Dobropis vrací kusy, které výdejka původní faktury skutečně vydala (s aktuálním
        // textem šarže, i když se kód šarže po vydání opravil); bez výdejky zůstává kopie výběru.
        $issuedUnits = $supportsTracking
            ? $this->stockTracking->issuedUnitsByInvoiceItem((int) $invoice['supplier_id'], (int) $invoice['id'])
            : [];
        $sourcePeriod = OssPeriod::quarterCode((string) ($invoice['tax_date'] ?? $invoice['issue_date'] ?? ''));
        $creditPeriod = OssPeriod::quarterCode($today);
        $defaultOriginalPeriod = $sourcePeriod !== null && $creditPeriod !== null && $sourcePeriod < $creditPeriod
            ? $sourcePeriod
            : null;

        // Auto-klasifikace legacy položek bez kódu potřebuje kontext dokladu: základní sazbu
        // § 47 ZDPH pro ROK DOBROPISU (vystavuje se k datu dobropisu) a zemi
        // odběratele. Natvrdo 21 by po změně sazby přeřadilo plnění na špatný řádek přiznání
        // a chybějící země by zahraničnímu klientovi dosadila tuzemský kód.
        $standardRate = $this->taxConstants->vatRateStandard((int) substr($today, 0, 4));
        $clientCountryIso2 = null;
        if (!empty($invoice['client_id'])) {
            $countryStmt = $pdo->prepare(
                'SELECT co.iso2 FROM clients c
              LEFT JOIN countries co ON co.id = c.country_id
                  WHERE c.id = ?'
            );
            $countryStmt->execute([(int) $invoice['client_id']]);
            $iso = strtoupper(trim((string) ($countryStmt->fetchColumn() ?: '')));
            $clientCountryIso2 = $iso !== '' ? $iso : null;
        }

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO invoices
                   (invoice_type, parent_invoice_id, client_id, project_id, supplier_id, branding_profile_id,
                    issue_date, tax_date, due_date, currency_id, reverse_charge, prices_include_vat, language,
                     supplier_order_number, note_above_items, revenue_category_id, payment_method, rounding_mode, status, created_by)
                 VALUES ("credit_note", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "draft", ?)'
            );
            $stmt->execute([
                $invoice['id'],
                $invoice['client_id'],
                $invoice['project_id'],
                (int) $invoice['supplier_id'],
                $invoice['branding_profile_id'] ?? null,
                $today,
                $today,
                $today,
                (int) $invoice['currency_id'],
                $invoice['reverse_charge'] ? 1 : 0,
                // Dobropis musí dědit režim „ceny s DPH" — jinak by se zkopírované brutto
                // jednotkové ceny přepočítaly jako netto (nafouknuté totály dobropisu).
                !empty($invoice['prices_include_vat']) ? 1 : 0,
                $invoice['language'],
                $invoice['supplier_order_number'] ?? null,
                $reason !== '' ? "Dobropis k faktuře {$invoice['varsymbol']}: $reason" : "Dobropis k faktuře {$invoice['varsymbol']}",
                // Dobropis dědí kategorii tržby původní faktury (záporná tržba ve stejné kategorii).
                $invoice['revenue_category_id'] ?? null,
                $invoice['payment_method'] ?? 'bank_transfer',
                $invoice['rounding_mode'] ?? 'none',
                $userId,
            ]);
            $creditNoteId = (int) $pdo->lastInsertId();
            // Popis faktury (#522): dobropis v seznamu ukazuje, k čemu patří.
            InvoiceTexts::carryDescription($this->db, $creditNoteId, $invoice);

            // Drobný zákazník bez adresy (#310): dobropis k zjednodušenému dokladu vzniká
            // rovnou jako zjednodušený opravný daňový doklad (§ 45 odst. 2 ZDPH), jinou
            // opravu mu brána vystavení nepustí (InvoiceIssueTaxGate). Běžnému odběrateli
            // se příznak nedědí: je plátci znám, opravný doklad nese jeho označení.
            if (\MyInvoice\Service\Invoice\InvoiceIssueTaxGate::creditNoteInheritsSimplified($invoice)) {
                $pdo->prepare('UPDATE invoices SET is_simplified = 1 WHERE id = ?')->execute([$creditNoteId]);
            }
            if (!empty($invoice['is_consumer_sale'])) {
                $pdo->prepare('UPDATE invoices SET is_consumer_sale = 1 WHERE id = ?')->execute([$creditNoteId]);
            }

            // Zkopíruj položky se zápornými quantities — zachovává vat_classification_code
            // (dobropis má jít na stejné DPH řádky jako originální faktura, ale se zápornými hodnotami)
            // Sloupce se skládají místo ručně psaných variant SQL — guard na příznak
            // „k ručnímu posouzení" je samostatný, takže variant by jinak byly tři.
            $ossColumns = $supportsOss
                ? [
                    'oss_applicable', 'oss_consumer_country', 'oss_rate_type', 'oss_supply_type',
                    'oss_exchange_rate', 'oss_exchange_rate_date', 'oss_taxable_amount_return',
                    'oss_vat_amount_return', 'oss_original_period',
                ]
                : [];
            if ($supportsManualReview) {
                $ossColumns[] = 'oss_needs_manual_review';
            }
            // Dobropis vrací TYTÉŽ kusy (sériová čísla / šarže, 2016), vratka z nich vychází.
            if ($supportsTracking) {
                $ossColumns[] = 'tracking_json';
            }
            // Ceníková cena řádku (2035): dobropis vrací totéž plnění za tutéž cenu.
            if ($supportsLineDiscount) {
                $ossColumns[] = LineDiscount::LIST_COLUMN;
                $ossColumns[] = LineDiscount::PERCENT_COLUMN;
            }
            $itemStmt = $pdo->prepare(
                'INSERT INTO invoice_items
                   (invoice_id, description, quantity, duration_minutes, unit, unit_price_without_vat,
                    vat_rate_id, vat_rate_snapshot,
                    total_without_vat, total_vat, total_with_vat, order_index, item_kind, vat_classification_code,
                    stock_item_id, warehouse_id, revenue_account_code, stock_item_code, stock_item_ean'
                . ($ossColumns !== [] ? ', ' . implode(', ', $ossColumns) : '')
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?'
                . str_repeat(', ?', count($ossColumns))
                . ')'
            );
            $productAccounts = (new ProductPostingDefaults($this->db))->accountsFor(
                (int) $invoice['supplier_id'],
                array_map(static fn (array $it): int => (int) ($it['stock_item_id'] ?? 0), $invoice['items']),
            );
            $voucherCards = \MyInvoice\Service\Invoice\MultiPurposeVoucher::stockItemIds(
                $pdo,
                (int) $invoice['supplier_id'],
                array_map(static fn (array $it): int => (int) ($it['stock_item_id'] ?? 0), $invoice['items']),
            );
            // Opravuje původní plnění: firma mimo DPH k jeho datu dá řádku bez kódu „mimo".
            $tenantOutsideVat = \MyInvoice\Repository\InvoiceRepository::tenantSalesOutsideVat(
                $pdo,
                (int) $invoice['supplier_id'],
                (string) (($invoice['tax_date'] ?? null) ?: ($invoice['issue_date'] ?? '')),
                (bool) ($invoice['reverse_charge'] ?? false),
                $clientCountryIso2,
            );
            $newItemIds = [];
            foreach ($invoice['items'] as $item) {
                // Textový řádek jde na dobropis jako textový, bez částky a bez klasifikace.
                // Ostatní řádky (i slevový) jdou jako běžné, jako dřív. Vrácený víceúčelový
                // poukaz klasifikaci nenese stejně jako jeho prodej (MultiPurposeVoucher).
                $isText = \MyInvoice\Service\Invoice\InvoiceItemKind::isText($item);
                $code = $isText || isset($voucherCards[(int) ($item['stock_item_id'] ?? 0)]) ? null : $item['vat_classification_code']
                    ?? \MyInvoice\Repository\InvoiceRepository::defaultSaleClassificationCode(
                        (float) $item['vat_rate_snapshot'],
                        (bool) ($invoice['reverse_charge'] ?? false),
                        $clientCountryIso2,
                        (string) ($item['unit'] ?? '') ?: null,
                        $standardRate,
                    )
                    ?? \MyInvoice\Repository\InvoiceRepository::outsideScopeCodeIf($tenantOutsideVat);
                $params = [
                    $creditNoteId,
                    $item['description'],
                    -1 * (float) $item['quantity'],   // záporné množství
                    $item['duration_minutes'] !== null ? -1 * (int) $item['duration_minutes'] : null,
                    $item['unit'],
                    $item['unit_price_without_vat'],
                    $item['vat_rate_id'],
                    $item['vat_rate_snapshot'],
                    $item['order_index'],
                    $isText ? \MyInvoice\Service\Invoice\InvoiceItemKind::TEXT : \MyInvoice\Service\Invoice\InvoiceItemKind::STANDARD,
                    $code !== null ? (string) $code : null,
                    // Vazba na skladovou kartu z parent faktury (Epic SKLAD §5.3) —
                    // bez ní by vratka při vystavení dobropisu neuměla napárovat výdej.
                    $item['stock_item_id'] ?? null,
                    $item['warehouse_id'] ?? null,
                    // Dobropis vrací výnos z TÉHOŽ účtu, na který šla původní položka (F1):
                    // účet z produktu / kategorie se zapíše na položku dobropisu, aby pozdější
                    // změna karty nepřesměrovala vratku jinam než původní výnos.
                    ProductPostingDefaults::code($item['revenue_account_code'] ?? null)
                        ?? ($productAccounts[(int) ($item['stock_item_id'] ?? 0)]['revenue']['code'] ?? null),
                    // Snímek kódu karty a EAN jako na původním dokladu, ne dnešní údaje karty.
                    $item['stock_item_code'] ?? null,
                    $item['stock_item_ean'] ?? null,
                ];
                if ($supportsOss) {
                    $ossApplicable = !empty($item['oss_applicable']);
                    $originalPeriod = trim((string) ($item['oss_original_period'] ?? '')) ?: $defaultOriginalPeriod;
                    if ($originalPeriod !== null && $creditPeriod !== null && $originalPeriod >= $creditPeriod) {
                        $originalPeriod = $defaultOriginalPeriod;
                    }
                    array_push(
                        $params,
                        $ossApplicable ? 1 : 0,
                        $ossApplicable ? ($item['oss_consumer_country'] ?? null) : null,
                        $ossApplicable ? ($item['oss_rate_type'] ?? null) : null,
                        $ossApplicable ? ($item['oss_supply_type'] ?? null) : null,
                        $ossApplicable ? ($item['oss_exchange_rate'] ?? null) : null,
                        $ossApplicable ? ($item['oss_exchange_rate_date'] ?? null) : null,
                        $ossApplicable && ($item['oss_taxable_amount_return'] ?? null) !== null
                            ? -1 * (float) $item['oss_taxable_amount_return']
                            : null,
                        $ossApplicable && ($item['oss_vat_amount_return'] ?? null) !== null
                            ? -1 * (float) $item['oss_vat_amount_return']
                            : null,
                        $ossApplicable ? $originalPeriod : null,
                    );
                }
                if ($supportsManualReview) {
                    // Opravný doklad dědí nejistotu původního: dobropis jde do TÉHOŽ
                    // přiznání jako opravovaná faktura, takže je-li sporné místo plnění
                    // u ní, je sporné i u něj — a se záporným znaménkem je chyba stejně
                    // velká. Bez přenosu by příznak na opravném dokladu zhasl a v náhledu
                    // podání by zůstala označená jen kladná polovina opravy.
                    // Nese ho i tuzemský řádek smíšeného dokladu (proto bez vazby na
                    // `$ossApplicable`) — viz InvoiceRepository::ossItemParams().
                    $params[] = !empty($item['oss_needs_manual_review']) ? 1 : 0;
                }
                if ($supportsTracking) {
                    $stored = \MyInvoice\Service\Stock\InvoiceItemTracking::storedJson($item);
                    $issued = $issuedUnits[(int) ($item['id'] ?? 0)] ?? [];
                    $params[] = $stored !== null && $issued !== []
                        ? \MyInvoice\Service\Stock\InvoiceItemTracking::fromIssuedUnits($issued)
                        : $stored;
                }
                if ($supportsLineDiscount) {
                    array_push($params, ...LineDiscount::columns($item));
                }
                $itemStmt->execute($params);
                $newItemIds[(int) ($item['id'] ?? 0)] = (int) $pdo->lastInsertId();
            }
            // Dobropis vrací i recyklační příspěvek: řádky příspěvků nesou typ, snímek sazby
            // a vazbu na řádek zboží dobropisu (§ 73 z. 542/2020 Sb.).
            \MyInvoice\Service\Invoice\RecyclingFeeLines::carry($this->db, $invoice['items'], $newItemIds);
            if ($this->db->hasColumn('invoice_items', 'sales_quote_item_key')) {
                $quoteOrigins = QuoteInvoiceOrigin::rows($pdo, (int) $invoice['id']);
                QuoteInvoiceOrigin::writeKeys($pdo, $creditNoteId, array_column($quoteOrigins, 'sales_quote_item_key', 'order_index'));
            }
            // Dobropis nese dimenze původní faktury, jinak by vratka výnosu skončila mimo
            // středisko, ze kterého výnos odešel. Položky leží ve stejném pořadí.
            (new \MyInvoice\Repository\DimensionAssignmentRepository($this->db))
                ->copyDocument((int) $invoice['supplier_id'], 'invoice', (int) $invoice['id'], $creditNoteId);

            $this->calc->recompute($creditNoteId);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $creditNoteId;
    }
}
