<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Archive;

use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Anonymization\MembershipCloneScrubber;
use MyInvoice\Service\Document\JournalAttachmentStorage;
use MyInvoice\Service\Export\Instance\InstanceExportBinaryCodec;
use PDO;
use Psr\Log\LoggerInterface;
use ZipArchive;

/**
 * ArchiveRestoreService — ověřená obnova per-firma archivu (Fáze F, audit 2026-07,
 * návrh „Ověřená obnova archivu firmy").
 *
 * BEZPEČNOSTNÍ MODEL — „obnov jako NOVÁ firma":
 * Obnova NIKDY nepřepisuje existující firmu. Vždy zakládá NOVÝ řádek `supplier` a
 * všechna AUTO_INCREMENT id z archivu remapuje na nová (per tabulka mapa old→new,
 * FK sloupce se překládají při insertu). Tím je vyloučená kolize s daty existujících
 * firem — nejhorší možný dopad chyby remapu je vadný vnitřní odkaz UVNITŘ obnovené
 * kopie, nikdy cross-tenant poškození jiné firmy.
 *
 * Proč remap do STEJNÉ DB a ne staging schéma: prostředí drží jednu DB/schéma
 * (Connection má jediný DSN); staging schéma by znamenalo replikovat celou sadu
 * migrací zvlášť. Remap na nový supplier_id je proti kolizi bezpečnější i jednodušší
 * a je to přesně scénář „selektivní obnova jedné firmy do běžící instance" (spor/forenzní).
 *
 * Ochranné vrstvy:
 *   1) Validace PŘED importem: sha256 per tabulka i binárka, počty řádků z manifestu,
 *      schema_version — {@see validate()} (stejné kontroly jako CLI --dry-run).
 *   2) Celý import běží v JEDNÉ transakci se zapnutými FK checks — jakákoli
 *      porušená FK/kolize → rollback celého importu (žádná částečná/tichá koruze).
 *   3) FK graf se čte z information_schema (ne ručně) — remapuje se KAŽDÝ FK sloupec
 *      mířící na tenant tabulku (jinak by stará id tiše ukázala na cizí firmu).
 *   4) PO importu: kontrola Σ MD = Σ D per období (podvojnost) + rozdílový report.
 *
 * Polymorfní journal_entries.source_id (bez DB FK) se remapuje dle source_type
 * (dokladové typy přes příslušné mapy, závěrkové sloty přes mapu období — viz
 * {@see resolveSourceId()}); uq_je_supplier_source zajistí, že chybný remap spadne
 * hlučně (duplicita) místo tiché duplikace.
 */
final class ArchiveRestoreService
{
    /**
     * Pořadí obnovy (rodiče před dětmi). Cykly (supplier↔currencies,
     * manufacturers↔stock_media↔stock_items, self-ref reversed_by/parent_id) a
     * dopředné reference (cash_documents.journal_entry_id) řeší druhý průchod
     * ({@see $deferred}). Tabulky mimo tento seznam v archivu → chyba (neznámá tabulka).
     */
    private const RESTORE_ORDER = [
        'supplier',
        'supplier_accounting_frameworks',
        'accounting_periods',
        'chart_of_accounts',
        'currencies',
        'clients',
        'posting_rules',
        'bank_rule_templates',
        'cost_centers',
        'dimension_types',
        'dimension_values',
        'dimension_account_rules',
        'dimension_account_map',
        'dimension_value_implications',
        'nonprofit_membership_rates',
        'accounting_supplier_settings',
        'accounting_document_series',
        'invoices',
        'invoice_items',
        'purchase_invoices',
        'purchase_invoice_items',
        'assets',
        'asset_improvements',
        'depreciation_entries',
        'bank_statements',
        'bank_transactions',
        'client_bank_accounts',
        'accounting_receivable_provisions',
        'journal_entries',
        'journal_entry_lines',
        'accounting_closing_steps',
        'payment_matches',
        'cash_registers',
        'cash_documents',
        'cash_document_vat_lines',
        'other_item_kinds',
        'other_items',
        'other_item_schedules',
        'other_item_schedule_occurrences',
        'other_item_installments',
        'other_item_allocations',
        'internal_documents',
        'internal_document_lines',
        'invoice_payments',
        'income_tax_returns',
        'tax_losses',
        'tax_loss_applications',
        'tax_advance_schedules',
        // Sklad (jen pokud v archivu je):
        'warehouses',
        'warehouse_locations',
        'stock_items',
        'stock_sales_retired_skus',
        'stock_item_units',
        'stock_packaging_units',
        'stock_tracking_units',
        'manufacturers',
        'product_masters',
        'product_master_i18n',
        'stock_media',
        'stock_categories',
        'stock_category_i18n',
        'stock_item_categories',
        'stock_tags',
        'stock_item_tags',
        'stock_attributes',
        'stock_attribute_options',
        'stock_attribute_i18n',
        'product_master_axes',
        'product_variants',
        'product_variant_options',
        'product_variant_i18n_inheritance',
        'stock_item_attribute_values',
        'stock_item_relations',
        'stock_fee_types',
        'stock_item_fees',
        'stock_item_prices',
        'stock_item_customer_prices',
        'stock_price_levels',
        'stock_price_level_rules',
        'stock_item_vendors',
        'stock_item_i18n',
        'stock_levels',
        'stock_accounting_methods',
        'stock_accounting_tax_settings',
        'stock_warehouse_accounts',
        'stock_documents',
        'stock_accounting_adjustments',
        'stock_document_lines',
        'stock_purchase_matches',
        'stock_cutoff_evidence',
        'stock_return_matches',
        'stock_dated_cost_adjustments',
        'stock_dated_cost_parts',
        'stock_dated_cost_breakdown',
        'stock_price_credits',
        'stock_direct_consumption_rules',
        'stock_tax_norms',
        'stock_tax_assessments',
        'stock_tax_norm_allocations',
        'stock_tax_norm_reclassifications',
        'stock_tax_gift_reviews',
        'stock_tax_vat_reviews',
        'stock_tax_vat_sources',
        'stock_tax_allowance_events',
        'stock_acquisition_invoice_rows',
        'stock_acquisition_cases',
        'stock_acquisition_events',
        'stock_tax_recoveries',
        'stock_acquisition_reviews',
        'stock_fifo_book_allocations',
        'stock_opening_reviews',
        'stock_delivery_cases',
        'stock_fifo_pools',
        'stock_fifo_layers',
        'stock_fifo_movements',
        'stock_location_levels',
        'stock_location_movements',
        'external_entity_map',
        'stock_tracking_allocations',
        'stock_cycle_counts',
        'stock_cycle_count_lines',
        'stock_cycle_count_documents',
        'stock_landed_costs',
        'stock_takes',
        'stock_take_lines',
        'product_sets',
        'product_set_revisions',
        'product_assemblies',
        'sales_orders',
        'sales_order_lines',
        'sales_order_reservations',
        'sales_order_operation_keys',
        'sales_order_invoice_links',
        'stock_receipt_invoice_links',
        'sales_order_returns',
        'fulfillment_tasks',
        'fulfillment_task_lines',
        'fulfillment_scan_operations',
        'fulfillment_shipments',
        'fulfillment_shipment_items',
        'fulfillment_returns',
        'fulfillment_return_items',
        'sales_order_fulfillment_links',
        // Dimenze až po všech dokladech, kartách a řádcích deníku, na které odkazují.
        'dimension_defaults',
        'journal_entry_line_dimensions',
        'journal_entry_line_dimension_splits',
        'document_dimensions',
        'document_dimension_splits',
        'journal_entry_attachments',
        'exchange_rates',
    ];

    /**
     * Polymorfní / bez-FK id sloupce, které se přesto musí remapovat na cílovou
     * tabulku (jinak by zůstalo staré id ukazující jinam v obnovené firmě).
     * journal_entries.source_id je řešen zvlášť (dle source_type).
     *
     * @var array<string, array<string,string>>
     */
    private const NONFK_REFS = [
        'sales_order_fulfillment_links' => ['shipment_id' => 'fulfillment_shipments'],
        'product_set_revisions' => ['stock_item_id' => 'stock_items'],
        'product_assemblies' => ['issue_document_id' => 'stock_documents', 'receipt_document_id' => 'stock_documents'],
        'stock_documents' => [
            'stock_take_id' => 'stock_takes',
            'reversal_document_id' => 'stock_documents',
            'fifo_assembly_issue_document_id' => 'stock_documents',
        ],
        'stock_document_lines' => ['fifo_return_issue_line_id' => 'stock_document_lines'],
        'stock_takes' => [
            'receipt_document_id' => 'stock_documents',
            'issue_document_id' => 'stock_documents',
        ],
        // Daňové soft-refs (bez DB FK) na income_tax_returns — nutno remapovat, jinak
        // by staré id ukázalo na přiznání jiné firmy (income_tax_returns je tenant tabulka).
        'tax_losses' => ['source_return_id' => 'income_tax_returns'],
        'tax_loss_applications' => ['applied_return_id' => 'income_tax_returns'],
        'tax_advance_schedules' => ['source_return_id' => 'income_tax_returns'],
        // Cenová hladina odběratele (1833) — bez FK; bez hladiny v archivu → NULL (Default).
        'clients' => ['price_level_id' => 'stock_price_levels'],
        // Cenová hladina zvolená na dokladu (1880) — totéž, bez remapu by faktura mířila na hladinu jiné firmy.
        'invoices' => ['price_level_id' => 'stock_price_levels'],
        // Řádek recyklačního příspěvku (2408): typ poplatku a řádek zboží téhož dokladu, bez FK.
        'invoice_items' => ['fee_type_id' => 'stock_fee_types', 'parent_item_id' => 'invoice_items'],
        'stock_price_credits' => ['credit_id' => 'purchase_invoices', 'credit_item_id' => 'purchase_invoice_items',
            'credit_entry_id' => 'journal_entries', 'purchase_id' => 'purchase_invoices', 'receipt_line_id' => 'stock_document_lines',
            'adjustment_id' => 'stock_dated_cost_adjustments', 'reversal_id' => 'stock_dated_cost_adjustments'],
        'stock_tax_vat_reviews' => ['journal_entry_id' => 'journal_entries'],
        'stock_purchase_matches' => ['vendor_id' => 'clients'],
        'stock_return_matches' => ['vendor_id' => 'clients', 'purchase_invoice_id' => 'purchase_invoices', 'stock_document_id' => 'stock_documents', 'stock_document_line_id' => 'stock_document_lines'],
        'stock_dated_cost_adjustments' => ['price_credit_invoice_id' => 'purchase_invoices', 'reverse_adjustment_id' => 'stock_dated_cost_adjustments'],
        'stock_dated_cost_parts' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items', 'source_line_id' => 'stock_document_lines',
            'basis_line_id' => 'stock_document_lines', 'basis_warehouse_id' => 'warehouses'],
        'stock_dated_cost_breakdown' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items', 'source_line_id' => 'stock_document_lines',
            'target_line_id' => 'stock_document_lines', 'target_document_id' => 'stock_documents',
            'basis_line_id' => 'stock_document_lines', 'basis_warehouse_id' => 'warehouses'],
        'stock_fifo_layers' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items', 'source_line_id' => 'stock_document_lines'],
        'stock_delivery_cases' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items', 'stock_document_line_id' => 'stock_document_lines'],
        'stock_fifo_pools' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items'],
        'stock_fifo_movements' => ['source_line_id' => 'stock_document_lines'],
        'stock_fifo_book_allocations' => ['source_line_id' => 'stock_document_lines'],
        'stock_direct_consumption_rules' => ['stock_item_id' => 'stock_items'],
        'stock_tax_norms' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items'],
        'stock_tax_assessments' => ['stock_document_id' => 'stock_documents', 'norm_id' => 'stock_tax_norms', 'compensation_entry_id' => 'journal_entries', 'vat_journal_entry_id' => 'journal_entries'],
        'stock_tax_norm_allocations' => ['assessment_id' => 'stock_tax_assessments', 'norm_id' => 'stock_tax_norms', 'stock_item_id' => 'stock_items'],
        'stock_tax_norm_reclassifications' => ['assessment_id' => 'stock_tax_assessments', 'journal_entry_id' => 'journal_entries'],
        'stock_tax_gift_reviews' => ['assessment_id' => 'stock_tax_assessments'],
        'stock_tax_recoveries' => ['journal_entry_id' => 'journal_entries'],
        'stock_tax_vat_sources' => ['stock_item_id' => 'stock_items', 'purchase_invoice_id' => 'purchase_invoices', 'purchase_invoice_item_id' => 'purchase_invoice_items'],
        'stock_tax_allowance_events' => ['warehouse_id' => 'warehouses', 'stock_item_id' => 'stock_items', 'creation_id' => 'stock_tax_allowance_events',
            'journal_entry_id' => 'journal_entries', 'stock_document_id' => 'stock_documents'],
    ];

    /** Tabulky bez sloupce `id` (PK = supplier_id / kompozit) — bez id-mapy. */
    private const NO_ID_TABLES = [
        'stock_dated_cost_parts',
        'sales_order_operation_keys',
        'sales_order_invoice_links',
        'stock_receipt_invoice_links',
        'sales_order_fulfillment_links',
        'accounting_supplier_settings',
        'stock_levels',
        'stock_fifo_pools',
        'stock_fifo_book_allocations',
        'product_sets',
        'stock_cycle_count_documents',
        'stock_item_categories',
        'stock_item_tags',
        'product_master_axes',
        'product_variants',
        'product_variant_options',
        'product_variant_i18n_inheritance',
        'exchange_rates',
        'internal_document_lines',
        'journal_entry_line_dimensions',
        'journal_entry_line_dimension_splits',
        'document_dimensions',
        'document_dimension_splits',
    ];

    /**
     * Přiřazení dimenzí — importují se dávkově ({@see importDimensionAssignments()}),
     * cíl přiřazení se překládá přes mapy obnovených řádků deníku a dokladů.
     */
    private const DIMENSION_ASSIGNMENT_TABLES = [
        'journal_entry_line_dimensions',
        'journal_entry_line_dimension_splits',
        'document_dimensions',
        'document_dimension_splits',
    ];

    /** Vlastník výchozí dimenze (právě jeden sloupec je vyplněný, chk_dimdef_owner). */
    private const DIMENSION_DEFAULT_OWNERS = [
        'client_id' => 'clients',
        'project_id' => 'projects',
        'product_id' => 'stock_items',
        'product_category_id' => 'stock_categories',
        'supplier_bank_account_id' => 'supplier_bank_accounts',
    ];

    /** @var array<string, array<string,string>> table → col → referenced_table (z info_schema) */
    private array $fkGraph = [];

    /** @var array<string, array<string,bool>> table → col → is_nullable */
    private array $nullable = [];

    /** @var array<string,bool> table → má supplier_id (per-tenant)? */
    private array $isTenant = [];

    /**
     * @var array<string, array<string,bool>> table → col → je GENERATED?
     *
     * Generovaný sloupec se do INSERTu nesmí dostat. Mimo striktní režim ho server
     * jen ignoruje s warningem, ve striktním (výchozí stav čerstvé MySQL/MariaDB)
     * shodí celý import chybou 1906 — a s ním i obnovu archivu.
     */
    private array $generated = [];

    /** @var array<string, array<int|string,int>> table → (old id → new id) */
    private array $maps = [];

    /** @var list<array{table:string,newId:int,col:string,ref:string,old:int,special?:string,type?:string}> */
    private array $deferred = [];

    /**
     * Sdílené typy a hodnoty dimenzí skupiny firem ověřené v cílové instanci
     * (dimension_types|dimension_values → id → true). Ponechávají si původní id.
     *
     * @var array<string, array<int,bool>>
     */
    private array $sharedDimensions = [];

    public function __construct(
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Obnoví archiv jako NOVOU firmu. Vrací report (nové supplier_id, počty, bilance,
     * varování). Při jakékoli chybě je transakce vrácena a nevznikne žádná firma.
     *
     * @return array<string,mixed>
     * @throws RestoreException
     */
    public function restore(string $zipPath): array
    {
        if (!is_file($zipPath)) {
            throw new RestoreException('file_not_found', 'Soubor archivu neexistuje: ' . $zipPath);
        }
        $tmpDir = sys_get_temp_dir() . '/myucto-restore-' . bin2hex(random_bytes(8));
        if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RestoreException('tmp_failed', 'Nelze vytvořit temp adresář.');
        }

        try {
            $manifest = $this->extractAndValidate($zipPath, $tmpDir);
            return $this->import($manifest, $tmpDir);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    /**
     * Rozbalí + zvaliduje archiv (sha256 tabulek i binárek, počty řádků, formát,
     * schema_version). Vrací manifest. Sdílená brána pro CLI i round-trip test.
     *
     * @return array<string,mixed>
     * @throws RestoreException
     */
    public function extractAndValidate(string $zipPath, string $tmpDir): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RestoreException('zip_open', 'ZIP nelze otevřít.');
        }
        if (!$zip->extractTo($tmpDir)) {
            $zip->close();
            throw new RestoreException('zip_extract', 'ZIP nelze rozbalit.');
        }
        $zip->close();

        $manifestPath = $tmpDir . '/manifest.json';
        if (!is_file($manifestPath)) {
            throw new RestoreException('manifest_missing', 'manifest.json v archivu chybí.');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest)) {
            throw new RestoreException('manifest_parse', 'manifest.json není parsovatelný JSON.');
        }
        if (($manifest['format'] ?? null) !== 'myucto-archive') {
            throw new RestoreException('manifest_format', 'Neočekávaný formát archivu.');
        }
        $version = (int) ($manifest['version'] ?? 0);
        if ($version < 1 || $version > 2) {
            throw new RestoreException('manifest_version', 'Nepodporovaná verze archivu: ' . $version);
        }

        $errors = $this->validate($manifest, $tmpDir);
        if ($errors !== []) {
            throw new RestoreException('validation', "Validace archivu selhala:\n  - " . implode("\n  - ", $errors));
        }
        return $manifest;
    }

    /**
     * Validace obsahu archivu vůči manifestu (sha256 tabulek i binárek, počty řádků,
     * schema_version ≤ lokální migrace). Vrací seznam chyb (prázdný = OK).
     *
     * @param array<string,mixed> $manifest
     * @return list<string>
     */
    public function validate(array $manifest, string $tmpDir): array
    {
        $errors = [];

        // schema_version ≤ nejvyšší lokální migrace
        $schemaVersion = (string) ($manifest['schema_version'] ?? '');
        $migrationsDir = \MyInvoice\Bootstrap::rootDir() . '/db/migrations';
        $local = array_map('basename', glob($migrationsDir . '/*.sql') ?: []);
        sort($local, SORT_STRING);
        $localMax = $local === [] ? '' : (string) end($local);
        if ($schemaVersion === '' || $schemaVersion === 'unknown') {
            $errors[] = 'manifest: schema_version chybí';
        } elseif ($localMax === '' || strcmp($schemaVersion, $localMax) > 0) {
            $errors[] = "schema_version archivu ({$schemaVersion}) je novější než lokální migrace ({$localMax})";
        }

        // tabulky: sha256 + počty řádků
        $tables = $manifest['tables'] ?? [];
        if (!is_array($tables) || $tables === []) {
            $errors[] = 'manifest: sekce tables chybí nebo je prázdná';
            $tables = [];
        }
        foreach ($tables as $table => $info) {
            $path = $tmpDir . '/' . $table . '.jsonl';
            $expectedRows = (int) ($info['rows'] ?? -1);
            $expectedSha = (string) ($info['sha256'] ?? '');
            if (!is_file($path)) {
                if ($expectedRows > 0) {
                    $errors[] = "{$table}: soubor {$table}.jsonl chybí";
                }
                continue;
            }
            if (hash_file('sha256', $path) !== $expectedSha) {
                $errors[] = "{$table}: sha256 nesouhlasí";
            }
            $rows = 0;
            $fh = fopen($path, 'rb');
            if ($fh !== false) {
                while (($line = fgets($fh)) !== false) {
                    if (trim($line) !== '') {
                        $rows++;
                    }
                }
                fclose($fh);
            }
            if ($rows !== $expectedRows) {
                $errors[] = "{$table}: počet řádků nesouhlasí (manifest {$expectedRows}, soubor {$rows})";
            }
        }

        // binárky příloh deníku: sha256
        foreach (($manifest['files'] ?? []) as $zipName => $info) {
            if (($info['missing'] ?? false) === true) {
                continue;
            }
            $path = $tmpDir . '/' . $zipName;
            if (!is_file($path)) {
                $errors[] = "{$zipName}: binárka v archivu chybí";
                continue;
            }
            if (hash_file('sha256', $path) !== (string) ($info['sha256'] ?? '')) {
                $errors[] = "{$zipName}: sha256 binárky nesouhlasí";
            }
        }

        return $errors;
    }

    /**
     * Vlastní import (transakce, remap). Předpokládá validovaný $tmpDir.
     *
     * @param array<string,mixed> $manifest
     * @return array<string,mixed>
     * @throws RestoreException
     */
    private function import(array $manifest, string $tmpDir): array
    {
        $tables = (array) ($manifest['tables'] ?? []);
        $this->assertKnownTables(array_keys($tables));
        $this->loadSchema(array_keys($tables));

        $oldSupplierId = (int) (($manifest['supplier']['id'] ?? 0));
        if ($oldSupplierId <= 0 || !isset($tables['supplier'])) {
            throw new RestoreException('no_supplier', 'Archiv neobsahuje řádek supplier — obnovu jako novou firmu nelze provést. '
                . '(Archiv verze 1 supplier neexportoval; obnova vyžaduje archiv verze ≥ 2.)');
        }

        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }

        $this->maps = [];
        $this->deferred = [];
        $this->sharedDimensions = [];
        $warnings = [];
        $counts = [];
        $newSupplierId = 0;

        $processedTables = [];
        try {
            foreach (self::RESTORE_ORDER as $table) {
                if (!isset($tables[$table])) {
                    continue;
                }
                // supplier.default_currency_id a currencies.supplier_id tvoří povinný
                // cyklus. Při obnově do prázdné DB nemá supplier kam ukázat, dokud
                // nevzniknou jeho měny; povolíme proto FK jen pro vložení tohoto
                // jednoho řádku a v druhém průchodu ho vždy přepíšeme remapovanou
                // měnou. Chybějící měna pak skončí chybou při UPDATE, ne tichým
                // cizím odkazem.
                $supplierCurrencyCycle = $table === 'supplier';
                if ($supplierCurrencyCycle) {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                }
                try {
                    $counts[$table] = $this->importTable(
                        $table,
                        $tmpDir . '/' . $table . '.jsonl',
                        $newSupplierId,
                        $processedTables,
                        $warnings,
                    );
                } finally {
                    if ($supplierCurrencyCycle) {
                        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                    }
                }
                $processedTables[] = $table;
                if ($table === 'supplier') {
                    $newSupplierId = $this->maps['supplier'][$oldSupplierId]
                        ?? throw new RestoreException('supplier_map', 'Nový supplier_id se nepodařilo zjistit.');
                    $this->verifySharedDimensions((array) ($manifest['shared_dimensions'] ?? []), $newSupplierId);
                }
            }

            $this->runDeferred($warnings);
            if (isset($tables['nonprofit_membership_rates'])) {
                // JSON není FK: původní ID hodnot by jinak dál mířila do zdrojové firmy.
                MembershipCloneScrubber::remapRateClassifications($this->db, $newSupplierId, $this->maps['dimension_values'] ?? []);
            }
            if (isset($tables['product_variants'])) {
                $variants = $pdo->prepare('SELECT master_id, stock_item_id FROM product_variants WHERE supplier_id = ?');
                $variants->execute([$newSupplierId]);
                $options = $pdo->prepare('SELECT attribute_id, option_id FROM product_variant_options WHERE supplier_id = ? AND master_id = ? AND stock_item_id = ? ORDER BY display_order, attribute_id');
                $signature = $pdo->prepare('UPDATE product_variants SET option_signature = UNHEX(?) WHERE supplier_id = ? AND master_id = ? AND stock_item_id = ?');
                foreach ($variants->fetchAll(\PDO::FETCH_ASSOC) as $variant) {
                    $keys = [$newSupplierId, $variant['master_id'], $variant['stock_item_id']];
                    $options->execute($keys);
                    $signature->execute([\MyInvoice\Service\Eshop\ProductMasterService::optionSignature($options->fetchAll(\PDO::FETCH_ASSOC)), ...$keys]);
                }
            }
            $this->copyAttachmentBinaries($manifest, $tmpDir, $oldSupplierId, $newSupplierId, $warnings);

            $balance = $this->checkBalance($newSupplierId);
            $imbalanced = array_filter($balance, static fn (array $b): bool => $b['diff'] !== '0.00');
            if ($imbalanced !== []) {
                // Podvojnost porušena → obnova je vadná, radši rollback než uložit rozbitá data.
                $detail = implode(', ', array_map(
                    static fn (array $b): string => 'období ' . $b['period_id'] . ': MD ' . $b['debit'] . ' ≠ D ' . $b['credit'],
                    $imbalanced,
                ));
                throw new RestoreException('unbalanced', 'Kontrola Σ MD = Σ D po obnově selhala (' . $detail . ').');
            }

            if (!empty($this->maps['journal_entries'])) {
                $this->activity->logEntities('journal.restored', null, 'journal_entry', array_values($this->maps['journal_entries']), [
                    'source_supplier_id' => $oldSupplierId,
                    'journal_sha256' => $tables['journal_entries']['sha256'],
                ], $newSupplierId);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Binárky příloh deníku se kopírují na disk PŘED commitem (DB transakce na
            // soubory nedosáhne) — při rollbacku (např. porušená podvojnost) by jinak
            // zůstaly orphan soubory pod supplier_id, který nikdy nevznikl. Uklidit.
            if ($newSupplierId > 0) {
                $this->removeDir(JournalAttachmentStorage::baseDir($newSupplierId));
            }
            if ($e instanceof RestoreException) {
                throw $e;
            }
            throw new RestoreException('import_failed', 'Import selhal (transakce vrácena): ' . $e->getMessage(), $e);
        }

        $this->logger->info('Archiv firmy obnoven jako nová firma', [
            'old_supplier_id' => $oldSupplierId,
            'new_supplier_id' => $newSupplierId,
            'tables' => count($counts),
        ]);

        return [
            'new_supplier_id' => $newSupplierId,
            'old_supplier_id' => $oldSupplierId,
            'counts' => $counts,
            'balance' => array_values($balance),
            'warnings' => $warnings,
        ];
    }

    /**
     * Import jedné tabulky (řádek po řádku kvůli mapě old→new id). Vrací počet vložených řádků.
     *
     * @param list<string> $processed názvy tabulek s hotovou mapou
     * @param list<string> $warnings (by-ref)
     */
    private function importTable(string $table, string $path, int $target, array $processed, array &$warnings): int
    {
        if (!is_file($path)) {
            return 0;
        }
        if (in_array($table, self::DIMENSION_ASSIGNMENT_TABLES, true)) {
            return $this->importDimensionAssignments($table, $path, $target, $warnings);
        }
        $processedSet = array_fill_keys($processed, true);
        $hasId = !in_array($table, self::NO_ID_TABLES, true);
        $skippedDefaults = 0;
        $isExchange = $table === 'exchange_rates';
        $isBankStatement = $table === 'bank_statements';
        $pdo = $this->db->pdo();

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RestoreException('read_failed', "Nelze číst {$table}.jsonl");
        }
        $inserted = 0;
        try {
            while (($line = fgets($fh)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    throw new RestoreException('json_row', "{$table}: neparsovatelný řádek");
                }
                $row = InstanceExportBinaryCodec::decodeRow($row);
                $oldId = $hasId ? ($row['id'] ?? null) : null;

                if ($isExchange) {
                    $this->insertExchangeRate($row);
                    $inserted++;
                    continue;
                }

                if ($isBankStatement) {
                    $newId = $this->importBankStatement($row, $target, $processedSet, $warnings);
                    $inserted++;
                    if ($oldId !== null) {
                        $this->maps[$table][(int) $oldId] = $newId;
                    }
                    continue;
                }

                if ($table === 'dimension_defaults' && !$this->dimensionDefaultOwnerRestored($row)) {
                    // Vlastník (projekt, bankovní účet, karta bez skladu) v archivu není a jiný
                    // vlastník být nesmí (chk_dimdef_owner) — výchozí hodnotu nelze k ničemu připojit.
                    $skippedDefaults++;
                    continue;
                }
                [$cols, $vals, $rowDefers] = $this->buildInsert($table, $row, $target, $processedSet, $warnings);
                $placeholders = implode(', ', array_fill(0, count($cols), '?'));
                $sql = 'INSERT INTO `' . $table . '` (`' . implode('`, `', $cols) . '`) VALUES (' . $placeholders . ')';
                $pdo->prepare($sql)->execute($vals);
                $inserted++;

                $newId = $hasId ? (int) $pdo->lastInsertId() : 0;
                if ($hasId && $oldId !== null) {
                    $this->maps[$table][(int) $oldId] = $newId;
                }
                foreach ($rowDefers as $d) {
                    if (!$hasId) {
                        // Kompozitní/no-id tabulky nesmí mít odložený FK (v naší sadě nemají).
                        throw new RestoreException('defer_no_id', "{$table}.{$d['col']}: odložený FK na tabulce bez id není podporován.");
                    }
                    $d['table'] = $table;
                    $d['newId'] = $newId;
                    $this->deferred[] = $d;
                }
            }
        } finally {
            fclose($fh);
        }
        if ($skippedDefaults > 0) {
            $warnings[] = "dimension_defaults: {$skippedDefaults}× výchozí dimenze vynechána (vlastník — projekt, bankovní účet nebo karta — v archivu není)";
        }
        return $inserted;
    }

    /** @param array<string,mixed> $row */
    private function dimensionDefaultOwnerRestored(array $row): bool
    {
        foreach (self::DIMENSION_DEFAULT_OWNERS as $column => $ownerTable) {
            if (($row[$column] ?? null) !== null) {
                return isset($this->maps[$ownerTable][(int) $row[$column]]);
            }
        }
        return false;
    }

    /**
     * Dávkový import přiřazení dimenzí (řádky deníku, doklady a jejich rozpady na podíly).
     * Cíl přiřazení se překládá přes mapy obnovených řádků deníku a dokladů podle `doc_type`,
     * typ a hodnota dimenze přes mapy číselníku, sdílené hodnoty skupiny si nechají id.
     * Přiřazení k cíli, který archiv nenese (šablony, doklad mimo archiv), se nevkládá —
     * vynechané se vykážou souhrnně ve varováních, obnova kvůli nim nepadá.
     *
     * @param list<string> $warnings (by-ref)
     */
    private function importDimensionAssignments(string $table, string $path, int $target, array &$warnings): int
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RestoreException('read_failed', "Nelze číst {$table}.jsonl");
        }
        $pdo = $this->db->pdo();
        $isLine = str_starts_with($table, 'journal_entry_line_');
        $inserted = 0;
        $skipped = [];
        $columns = null;
        $batch = [];
        $flush = function () use (&$batch, &$columns, &$inserted, $table, $pdo): void {
            if ($batch === [] || $columns === null) {
                return;
            }
            $row = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
            $pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES '
                . implode(', ', array_fill(0, count($batch), $row)))
                ->execute(array_merge(...$batch));
            $inserted += count($batch);
            $batch = [];
        };
        try {
            while (($line = fgets($fh)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    throw new RestoreException('json_row', "{$table}: neparsovatelný řádek");
                }
                $row = InstanceExportBinaryCodec::decodeRow($row);
                $reason = null;
                if ($isLine) {
                    $newLine = $this->maps['journal_entry_lines'][(int) ($row['line_id'] ?? 0)] ?? null;
                    if ($newLine === null) {
                        $reason = 'řádek deníku v archivu není';
                    } else {
                        $row['line_id'] = $newLine;
                    }
                } else {
                    $docType = (string) ($row['doc_type'] ?? '');
                    $docTable = DimensionAssignmentRepository::DOC_TYPE_TABLES[$docType] ?? null;
                    $newDoc = $docTable === null ? null : ($this->maps[$docTable][(int) ($row['doc_id'] ?? 0)] ?? null);
                    if ($newDoc !== null) {
                        $row['doc_id'] = $newDoc;
                    } elseif ($docTable !== null && in_array($docTable, self::RESTORE_ORDER, true)) {
                        $reason = "doklad typu {$docType} v archivu není";
                    } else {
                        $reason = "archiv doklady typu {$docType} nepřenáší";
                    }
                }
                if ($reason === null) {
                    $typeId = $this->dimensionRef('dimension_types', $row['dimension_type_id'] ?? null);
                    $valueId = $this->dimensionRef('dimension_values', $row['dimension_value_id'] ?? null);
                    if ($typeId === null || $valueId === null) {
                        $reason = 'typ nebo hodnota dimenze v archivu není';
                    } else {
                        $row['dimension_type_id'] = $typeId;
                        $row['dimension_value_id'] = $valueId;
                    }
                }
                if ($reason !== null) {
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                    continue;
                }
                $row['supplier_id'] = $target;
                if (array_key_exists('assignment_origin_ref', $row)) {
                    $row['assignment_origin_ref'] = $this->remapAssignmentOriginRef($row['assignment_origin_ref']);
                }
                foreach (array_keys($row) as $col) {
                    if (isset($this->generated[$table][$col])) {
                        unset($row[$col]);
                    }
                }
                $keys = array_keys($row);
                if ($columns !== $keys) {
                    $flush();
                    $columns = $keys;
                }
                $batch[] = array_map([$this, 'scalar'], array_values($row));
                if (count($batch) >= 500) {
                    $flush();
                }
            }
            $flush();
        } finally {
            fclose($fh);
        }
        foreach ($skipped as $reason => $count) {
            $warnings[] = "{$table}: {$count}× přiřazení dimenze vynecháno ({$reason})";
        }
        return $inserted;
    }

    /** Nové id typu/hodnoty dimenze: přemapované z archivu, nebo ověřené sdílené id skupiny. */
    private function remapStockDimensions(array $dimensions): array
    {
        $mapped = [];
        foreach ($dimensions as $typeId => $valueId) {
            $targetType = $this->dimensionRef('dimension_types', $typeId);
            $targetValue = $this->dimensionRef('dimension_values', $valueId);
            if ($targetType !== null && $targetValue !== null) {
                $mapped[$targetType] = $targetValue;
            }
        }
        return $mapped;
    }

    private function dimensionRef(string $table, mixed $old): ?int
    {
        if ($old === null) {
            return null;
        }
        $old = (int) $old;
        return $this->maps[$table][$old] ?? (isset($this->sharedDimensions[$table][$old]) ? $old : null);
    }

    /**
     * Původ přiřazení `document:{doc_type}:{doc_id}:{item_no}` ukazuje na doklad, ze
     * kterého se dimenze převzala — id se přeloží na obnovený doklad. Ostatní původy
     * (pravidlo, zápočet, modul) jsou popis provenience a zůstávají beze změny.
     */
    private function remapAssignmentOriginRef(mixed $ref): mixed
    {
        if (!is_string($ref) || preg_match('/^document:([a-z_]+):(\d+):(\d+)$/', $ref, $m) !== 1) {
            return $ref;
        }
        $docTable = DimensionAssignmentRepository::DOC_TYPE_TABLES[$m[1]] ?? null;
        $newDoc = $docTable === null ? null : ($this->maps[$docTable][(int) $m[2]] ?? null);
        return $newDoc === null ? $ref : 'document:' . $m[1] . ':' . $newDoc . ':' . $m[3];
    }

    /**
     * Ověří sdílené (skupinové) typy a hodnoty dimenzí, na které archiv odkazuje: v cílové
     * instanci musí existovat se stejným id, kódem a skupinou a obnovená firma musí do té
     * skupiny patřit. Jinak by přiřazení tiše ukázala na jinou hodnotu nebo cizí skupinu,
     * proto obnova skončí chybou (transakce se vrátí) s výpisem rozdílů.
     *
     * @param array<string,mixed> $shared sekce `shared_dimensions` manifestu
     */
    private function verifySharedDimensions(array $shared, int $newSupplierId): void
    {
        $this->sharedDimensions = [];
        $expected = [
            'dimension_types' => is_array($shared['types'] ?? null) ? $shared['types'] : [],
            'dimension_values' => is_array($shared['values'] ?? null) ? $shared['values'] : [],
        ];
        if ($expected['dimension_types'] === [] && $expected['dimension_values'] === []) {
            return;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT supplier_group_id FROM supplier WHERE id = ?');
        $stmt->execute([$newSupplierId]);
        $group = $stmt->fetchColumn();
        $group = $group === false || $group === null ? null : (int) $group;

        $problems = [];
        foreach ($expected as $table => $rows) {
            $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rows)));
            $actual = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $cols = $table === 'dimension_values' ? 'id, type_id, code, supplier_id, supplier_group_id' : 'id, code, supplier_id, supplier_group_id';
                $q = $pdo->prepare("SELECT {$cols} FROM {$table} WHERE id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ')');
                $q->execute($chunk);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $actual[(int) $r['id']] = $r;
                }
            }
            foreach ($rows as $r) {
                $id = (int) ($r['id'] ?? 0);
                $label = ($table === 'dimension_types' ? 'typ' : 'hodnota') . " #{$id} „" . ($r['code'] ?? '') . '"';
                $have = $actual[$id] ?? null;
                $expectedGroup = isset($r['supplier_group_id']) ? (int) $r['supplier_group_id'] : null;
                if ($have === null) {
                    $problems[] = "{$label} v této instanci neexistuje";
                } elseif ($have['supplier_id'] !== null || (string) $have['code'] !== (string) ($r['code'] ?? '')
                    || ($have['supplier_group_id'] === null ? null : (int) $have['supplier_group_id']) !== $expectedGroup
                    || ($table === 'dimension_values' && (int) $have['type_id'] !== (int) ($r['type_id'] ?? 0))) {
                    $problems[] = "{$label} má v této instanci jiný kód, typ nebo vlastníka („" . $have['code'] . '")';
                } elseif ($expectedGroup === null || $expectedGroup !== $group) {
                    $problems[] = "{$label} patří skupině firem #" . ($expectedGroup ?? '-') . ', obnovená firma je ve skupině #' . ($group ?? '-');
                } else {
                    $this->sharedDimensions[$table][$id] = true;
                }
            }
        }
        if ($problems !== []) {
            $count = count($problems);
            throw new RestoreException('shared_dimensions', "Archiv odkazuje na sdílené dimenze skupiny firem, které v této instanci nesouhlasí ({$count}):\n  - "
                . implode("\n  - ", array_slice($problems, 0, 20)) . ($count > 20 ? "\n  - …" : '')
                . "\nObnovu proveďte do instance se stejnou skupinou firem a jejími dimenzemi (obnova nic nezměnila).");
        }
    }

    /**
     * Sestaví (sloupce, hodnoty, odložené FK) pro INSERT jednoho řádku s remapem.
     *
     * @param array<string,mixed> $row
     * @param array<string,bool> $processedSet
     * @param list<string> $warnings
     * @return array{0:list<string>,1:list<mixed>,2:list<array{col:string,ref:string,old:int,special?:string,type?:string}>}
     */
    private function buildInsert(string $table, array $row, int $target, array $processedSet, array &$warnings): array
    {
        $row = $this->remapStockSnapshots($table, $row);
        if ($table === 'bank_transactions' && ($row['import_fingerprint'] ?? null) !== null) {
            $row['portable_fingerprint'] ??= $row['import_fingerprint'];
        }
        $cols = [];
        $vals = [];
        $defers = [];
        $fks = $this->fkGraph[$table] ?? [];
        if (in_array($table, ['product_variant_options', 'product_variant_i18n_inheritance'], true)) {
            $fks['master_id'] = 'product_masters';
            $fks['stock_item_id'] = 'stock_items';
        }
        $nonFk = self::NONFK_REFS[$table] ?? [];

        foreach ($row as $col => $val) {
            if (isset($nonFk[$col]) && (string) $val === '0' && in_array($col, ['basis_line_id', 'basis_warehouse_id'], true)) {
                unset($nonFk[$col]);
            }
            if ($table === 'stock_document_lines' && $val !== null && in_array($col, ['accounting_dimensions', 'accounting_posting_plan'], true)) {
                $data = json_decode((string) $val, true, 512, JSON_THROW_ON_ERROR);
                if ($col === 'accounting_dimensions') {
                    $data = $this->remapStockDimensions($data);
                } else {
                    $data['dims'] = $this->remapStockDimensions($data['dims'] ?? []);
                    foreach ($data['resolved_dimensions'] ?? [] as $side => $dims) {
                        $data['resolved_dimensions'][$side] = $this->remapStockDimensions($dims);
                    }
                }
                $cols[] = $col;
                $vals[] = json_encode($data, JSON_THROW_ON_ERROR);
                continue;
            }
            if ($table === 'other_item_schedules' && $col === 'template_json') {
                $template = json_decode((string) $val, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($template)) {
                    throw new RestoreException('snapshot_reference', 'Neplatná šablona opakovaného dokladu v archivu.');
                }
                if (array_key_exists('partner_id', $template) && $template['partner_id'] !== null) {
                    $oldPartnerId = (int) $template['partner_id'];
                    $template['partner_id'] = $this->maps['clients'][$oldPartnerId]
                        ?? throw new RestoreException('snapshot_reference', 'Chybí mapování protistrany opakovaného dokladu.');
                }
                if (array_key_exists('kind_id', $template) && $template['kind_id'] !== null) {
                    $template['kind_id'] = $this->maps['other_item_kinds'][(int) $template['kind_id']]
                        ?? throw new RestoreException('snapshot_reference', 'Chybí mapování druhu opakovaného dokladu.');
                }
                $cols[] = $col;
                $vals[] = json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                continue;
            }
            // Vazby konceptu interního dokladu na doklady firmy: id se přemapují na obnovené
            // doklady, vazba na doklad mimo archiv (bez mapy) se zahodí, ať nemíří do cizí firmy.
            if ($table === 'internal_documents' && $col === 'document_links_json') {
                $links = $val !== null ? json_decode((string) $val, true, 512, JSON_THROW_ON_ERROR) : [];
                $restored = [];
                foreach (is_array($links) ? $links : [] as $link) {
                    $reference = ['invoice' => 'invoices', 'purchase_invoice' => 'purchase_invoices',
                        'bank' => 'bank_transactions', 'cash' => 'cash_documents'][(string) ($link['doc_type'] ?? '')] ?? null;
                    $newId = $reference !== null ? ($this->maps[$reference][(int) ($link['doc_id'] ?? 0)] ?? null) : null;
                    if ($newId === null) {
                        $warnings[] = 'Vazba konceptu interního dokladu na doklad mimo archiv byla vynechána.';
                        continue;
                    }
                    $restored[] = ['doc_type' => $link['doc_type'], 'doc_id' => $newId] + (isset($link['note']) ? ['note' => $link['note']] : []);
                }
                $cols[] = $col;
                $vals[] = $restored === [] ? null : json_encode($restored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                continue;
            }
            if ($table === 'accounting_closing_steps' && ($row['step_key'] ?? null) === 'provisions' && $col === 'payload' && $val !== null) {
                $payload = json_decode((string) $val, true, 512, JSON_THROW_ON_ERROR);
                foreach ($payload['entries'] ?? [] as $index => $entry) {
                    foreach (['invoice_id' => 'invoices', 'entry_id' => 'journal_entries'] as $key => $reference) {
                        if (!empty($entry[$key])) {
                            $payload['entries'][$index][$key] = $this->maps[$reference][(int) $entry[$key]]
                                ?? throw new RestoreException('snapshot_reference', 'Chybí mapování opravné položky.');
                        }
                    }
                }
                $cols[] = $col;
                $vals[] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                continue;
            }
            if ($table === 'product_variants' && $col === 'option_signature') {
                continue;
            }
            if ($table === 'external_entity_map' && $col === 'internal_id'
                && ($row['entity_type'] ?? null) === 'stock_opening_line') {
                $cols[] = $col;
                $vals[] = $this->remapRef($table, $col, 'stock_document_lines', $val, $processedSet, $defers, $warnings);
                continue;
            }
            if ($col === 'id') {
                continue; // AUTO_INCREMENT přidělí nové
            }
            // Starší archivy mohly ještě nést instanční AI salt. Není to data
            // firmy ani přenositelný credential; v nové instalaci jej vygeneruje
            // vlastní konfigurace. Při obnově ho proto vždy ignorujeme.
            if ($table === 'supplier' && $col === 'ai_pseudo_salt') {
                continue;
            }
            if (isset($this->generated[$table][$col])) {
                continue; // dopočítá si ho server; explicitní hodnota = chyba 1906
            }
            if ($col === 'supplier_id') {
                $cols[] = $col;
                $vals[] = $target;
                continue;
            }
            if ($table === 'bank_transactions' && $col === 'import_fingerprint' && $val !== null) {
                $cols[] = $col;
                $vals[] = hash('sha256', 'supplier:' . $target . ':' . $row['portable_fingerprint']);
                continue;
            }

            // Povinný cyklus supplier.default_currency_id ↔ currencies.supplier_id.
            // Vloží se dočasně původní ID při vypnuté FK kontrole pro JEDEN řádek;
            // po importu currencies druhý průchod vyžaduje platnou remapovanou hodnotu.
            if ($table === 'supplier' && $col === 'default_currency_id' && $val !== null) {
                $defers[] = ['col' => $col, 'ref' => 'currencies', 'old' => (int) $val];
                $cols[] = $col;
                $vals[] = (int) $val;
                continue;
            }

            // journal_entries.source_id — polymorfní, bez FK, dle source_type
            if ($table === 'journal_entries' && $col === 'source_id') {
                $resolved = $this->resolveSourceId((string) ($row['source_type'] ?? ''), $val, $processedSet, $defers);
                $cols[] = $col;
                $vals[] = $resolved;
                continue;
            }

            // stock_price_level_rules.match_id (1833) — polymorfní bez FK dle match_type.
            // Pravidlo na smazanou kartu/kategorii/výrobce nic neurčuje už v originále;
            // v obnovené firmě dostane id 0 (nikdy neshodné), nikdy staré id jiné firmy.
            if ($table === 'stock_price_level_rules' && $col === 'match_id') {
                $matchTable = match ((string) ($row['match_type'] ?? '')) {
                    'category'     => 'stock_categories',
                    'manufacturer' => 'manufacturers',
                    default        => 'stock_items',
                };
                $mapped = $this->maps[$matchTable][(int) $val] ?? null;
                if ($mapped === null) {
                    $warnings[] = "stock_price_level_rules.match_id: cíl #{$val} ({$matchTable}) v archivu není → 0";
                }
                $cols[] = $col;
                $vals[] = $mapped ?? 0;
                continue;
            }

            $refTable = $fks[$col] ?? $nonFk[$col] ?? null;
            if ($refTable !== null) {
                $cols[] = $col;
                $vals[] = $this->remapRef($table, $col, $refTable, $val, $processedSet, $defers, $warnings);
                continue;
            }

            // ostatní sloupce (globální FK jako vat_rate_id/country_id, data) beze změny
            $cols[] = $col;
            $vals[] = $this->scalar($val);
        }

        return [$cols, $vals, $defers];
    }

    private function remapStockSnapshots(string $table, array $row): array
    {
        $columns = match ($table) {
            'stock_document_lines' => ['tracking_input_json'],
            'stock_tax_assessments' => ['document_snapshot'],
            'product_sets', 'product_set_revisions' => ['definition_json'],
            'product_assemblies' => ['definition_json', 'components_json'],
            'sales_order_lines' => ['product_snapshot', 'component_snapshot'],
            'sales_order_operation_keys' => ['result_json'],
            'fulfillment_tasks' => ['source_snapshot'],
            'fulfillment_task_lines', 'fulfillment_return_items' => ['component_snapshot'],
            'fulfillment_scan_operations' => ['payload_json', 'result_json'],
            'fulfillment_shipment_items' => ['tracking_snapshot'],
            default => [],
        };
        $remapId = function (string $reference, mixed $value): mixed {
            if ($value === null || (string) $value === '0') return $value;
            $mapped = $this->maps[$reference][(int) $value]
                ?? throw new RestoreException('snapshot_reference', 'Chybí mapování ' . $reference . ' #' . $value . ' v historickém skladovém obsahu.');
            return is_string($value) ? (string) $mapped : $mapped;
        };
        $references = [
            'stock_item_id' => 'stock_items', 'item_id' => 'stock_items',
            'warehouse_id' => 'warehouses', 'warehouse_to_id' => 'warehouses',
            'order_id' => 'sales_orders', 'invoice_id' => 'invoices',
            'invoice_item_id' => 'invoice_items', 'stock_document_id' => 'stock_documents', 'stock_document_line_id' => 'stock_document_lines',
            'issue_document_line_id' => 'stock_document_lines',
            'task_id' => 'fulfillment_tasks', 'task_line_id' => 'fulfillment_task_lines',
            'stock_tracking_unit_id' => 'stock_tracking_units',
            'location_id' => 'warehouse_locations', 'location_to_id' => 'warehouse_locations',
        ];
        $walk = function (array $value) use (&$walk, $remapId, $references): array {
            foreach ($value as $key => $entry) {
                if ($key === 'id' && ($value['kind'] ?? null) === 'stock_item') {
                    $value[$key] = $remapId('stock_items', $entry);
                } elseif (in_array($key, ['definition_snapshot', 'selections'], true) && is_array($entry)) {
                    $value[$key] = [];
                    foreach ($entry as $itemId => $definition) $value[$key][$remapId('stock_items', $itemId)] = is_array($definition) ? $walk($definition) : $definition;
                } elseif ($key === 'component_cards' && is_array($entry)) {
                    $value[$key] = array_map(static function (array $card) use ($remapId): array {
                        $card['id'] = $remapId('stock_items', $card['id']);
                        return $card;
                    }, $entry);
                } elseif (isset($references[$key]) && !is_array($entry)) {
                    $value[$key] = $remapId($references[$key], $entry);
                } elseif ($key === 'source_id' && ($value['source_type'] ?? null) === 'stock_issue_draft') {
                    $value[$key] = $remapId('stock_documents', $entry);
                } elseif ($key === 'source_line_id' && ($value['source_type'] ?? null) === 'stock_issue_draft') {
                    $value[$key] = $remapId('stock_document_lines', $entry);
                } elseif ($key === 'components' && is_array($entry) && $entry !== [] && !is_array(reset($entry))) {
                    $value[$key] = [];
                    foreach ($entry as $itemId => $quantity) $value[$key][$remapId('stock_items', $itemId)] = $quantity;
                } elseif (is_array($entry)) {
                    $value[$key] = $walk($entry);
                }
            }
            return $value;
        };
        foreach ($columns as $column) {
            if (!isset($row[$column])) continue;
            $value = json_decode((string) $row[$column], true, 512, JSON_THROW_ON_ERROR);
            $row[$column] = json_encode($walk($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if ($table === 'fulfillment_tasks' && $row['source_type'] === 'stock_issue_draft') {
            $row['source_id'] = $remapId('stock_documents', $row['source_id']);
        }
        if ($table === 'fulfillment_task_lines') {
            $snapshot = json_decode($row['component_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            if (($snapshot['source_type'] ?? null) === 'stock_issue_draft') $row['source_line_id'] = $snapshot['source_line_id'];
        }
        if ($table === 'fulfillment_scan_operations') $row['payload_hash'] = hash('sha256', $row['payload_json']);
        if ($table === 'stock_cycle_counts') {
            $row['preparation_job_id'] = null;
            if (in_array($row['status'], ['queued', 'running'], true)) $row['status'] = 'failed';
            foreach (['cutoff_document_line_id' => 'stock_document_lines', 'cutoff_allocation_id' => 'stock_tracking_allocations'] as $column => $reference) {
                $eligible = array_filter($this->maps[$reference] ?? [], static fn (int $oldId): bool => $oldId <= (int) $row[$column], ARRAY_FILTER_USE_KEY);
                $row[$column] = $eligible === [] ? 0 : max($eligible);
            }
        }
        return $row;
    }

    /**
     * Remapuje jednu FK/ref hodnotu. Vrací hodnotu k insertu (může odložit do $defers).
     *
     * @param array<string,bool> $processedSet
     * @param list<array<string,mixed>> $defers (by-ref)
     * @param list<string> $warnings (by-ref)
     */
    private function remapRef(
        string $table,
        string $col,
        string $refTable,
        mixed $val,
        array $processedSet,
        array &$defers,
        array &$warnings,
    ): mixed {
        if ($val === null) {
            return null;
        }
        $old = (int) $val;

        $nullable = $this->nullable[$table][$col] ?? true;

        if ($refTable === 'supplier') {
            return $this->maps['supplier'] === [] ? null : ($this->maps['supplier'][$old] ?? null);
        }
        // KRITICKÉ (adversariální review, audit 2026-07): kritérium "remapovat, nebo
        // ponechat staré id?" NESMÍ být jen isTenant (má sloupec supplier_id) — tabulky
        // jako bank_transactions/bank_statements jsou per-firmu jen TRANZITIVNĚ (přes
        // JOIN na payment_matches/faktury; export je tak i filtruje), fyzicky supplier_id
        // nemají, ale JSOU v RESTORE_ORDER (importují se, mají mapu old→new). Kdyby se
        // nechalo staré id, FK by tiše mířilo na řádek PŮVODNÍ firmy v běžící instanci
        // (cross-tenant propojení; u ON DELETE CASCADE i cross-tenant destrukce dat).
        // Skutečně globální tabulka (users, countries, vat_rates, units…) je jen ta, která
        // NENÍ tenant (dle supplier_id) A ZÁROVEŇ se vůbec neimportuje (není v RESTORE_ORDER).
        $isGlobal = !($this->isTenant[$refTable] ?? false) && !in_array($refTable, self::RESTORE_ORDER, true);
        if ($isGlobal) {
            // id platí instančně (u users tím zůstává zachovaná auditní stopa
            // created_by/posted_by); cross-instance obnova vyžaduje tytéž globální
            // řádky, jinak FK spadne (rollback).
            return $old;
        }
        // Sdílená hodnota/typ dimenze skupiny firem — ověřená v cíli, id platí instančně.
        if (isset($this->sharedDimensions[$refTable][$old]) && !isset($this->maps[$refTable][$old])) {
            return $old;
        }
        // Tenant tabulka (přímo nebo tranzitivně) — MUSÍ se remapovat přes mapu.
        if (isset($processedSet[$refTable])) {
            if (isset($this->maps[$refTable][$old])) {
                return $this->maps[$refTable][$old];
            }
            // rodič v archivu není (odfiltrován) → nullni nebo chyba
            if ($nullable) {
                $warnings[] = "{$table}.{$col}: odkaz #{$old} do {$refTable} bez rodiče v archivu → NULL";
                return null;
            }
            throw new RestoreException('dangling_fk', "{$table}.{$col}: povinný odkaz #{$old} do {$refTable} chybí v archivu.");
        }
        if (in_array($refTable, self::RESTORE_ORDER, true)) {
            // dopředná/cyklická reference → odlož na druhý průchod
            $defers[] = ['col' => $col, 'ref' => $refTable, 'old' => $old];
            return $nullable ? null : $this->anyId($refTable);
        }
        // per-tenant tabulka, která NENÍ v archivu (tax_submissions, offset_agreements…)
        if ($nullable) {
            $warnings[] = "{$table}.{$col}: odkaz na neexportovanou tabulku {$refTable} → NULL";
            return null;
        }
        throw new RestoreException('unmapped_ref', "{$table}.{$col}: povinný odkaz na neexportovanou {$refTable}.");
    }

    /**
     * Každá obnova zakládá novou firmu, a proto i její vlastní bankovní výpis.
     * Stejný hash v jiné firmě nesmí způsobit sdílení hlavičky ani transakcí.
     *
     * @param array<string,mixed> $row
     * @param array<string,bool> $processedSet
     * @param list<string> $warnings (by-ref)
     */
    private function importBankStatement(array $row, int $target, array $processedSet, array &$warnings): int
    {
        [$cols, $vals, $rowDefers] = $this->buildInsert('bank_statements', $row, $target, $processedSet, $warnings);
        if ($rowDefers !== []) {
            // bank_statements nemá tenant/RESTORE_ORDER FK kromě globálního imported_by
            // (users) — odložený FK by znamenal nečekanou schema změnu, zastav bezpečně.
            throw new RestoreException('unexpected_defer', 'bank_statements: neočekávaný odložený FK sloupec.');
        }
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $sql = 'INSERT INTO `bank_statements` (`' . implode('`, `', $cols) . '`) VALUES (' . $placeholders . ')';
        $this->db->pdo()->prepare($sql)->execute($vals);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Remap polymorfního journal_entries.source_id dle source_type.
     * Dokladové typy → příslušná mapa; závěrkové sloty → mapa období (dekódování slotů);
     * 'cash' se odkládá (cash_documents se importuje až po deníku).
     *
     * @param array<string,bool> $processedSet
     * @param list<array<string,mixed>> $defers (by-ref)
     */
    private function resolveSourceId(string $sourceType, mixed $val, array $processedSet, array &$defers): mixed
    {
        if ($val === null) {
            return null;
        }
        $old = (int) $val;

        if ($sourceType === 'provision' && $old >= ClosingSourceId::PROVISION_BASE) {
            $mapped = $this->maps['accounting_receivable_provisions'][$old - ClosingSourceId::PROVISION_BASE] ?? null;
            return $mapped === null ? null : ClosingSourceId::PROVISION_BASE + $mapped;
        }

        $docMap = [
            'stock' => 'stock_documents',
            'stock_adjustment' => 'stock_accounting_adjustments',
            'stock_tax' => 'stock_tax_allowance_events',
            'stock_acquisition' => 'stock_acquisition_events',
            'stock_return_match' => 'stock_return_matches',
            'stock_tax_vat' => 'stock_tax_assessments',
            'invoice' => 'invoices',
            'purchase_invoice' => 'purchase_invoices',
            'other_item' => 'other_items',
            'provision' => 'invoices',        // opravná položka k pohledávce → invoice id
            'bank' => 'bank_transactions',
            'asset' => 'assets',
            'asset_disposal' => 'assets',
            'depreciation' => 'depreciation_entries',
        ];
        if (isset($docMap[$sourceType])) {
            $ref = $docMap[$sourceType];
            if (isset($processedSet[$ref])) {
                return $this->maps[$ref][$old] ?? null;
            }
            $defers[] = ['col' => 'source_id', 'ref' => $ref, 'old' => $old, 'special' => 'source_id'];
            return null;
        }
        if ($sourceType === 'cash') {
            // cash_documents se importuje až po deníku → odlož
            $defers[] = ['col' => 'source_id', 'ref' => 'cash_documents', 'old' => $old, 'special' => 'source_id'];
            return null;
        }
        // závěrkové rodiny — source_id kóduje period_id (příp. slot)
        if ($sourceType === 'profit_distribution' && $old >= ClosingSourceId::OPENING_PROFIT_DISTRIBUTION_BASE) {
            $period = $this->maps['accounting_periods'][$old - ClosingSourceId::OPENING_PROFIT_DISTRIBUTION_BASE] ?? null;
            return $period === null ? null : ClosingSourceId::openingProfitDistribution((int) $period);
        }
        if (in_array($sourceType, ['opening', 'income_tax', 'partner_share', 'profit_distribution'], true)) {
            return $this->maps['accounting_periods'][$old] ?? null; // plain period id
        }
        if ($sourceType === 'fx_revaluation') {
            return $this->remapPeriodSlot($old, 0);
        }
        if ($sourceType === 'closing') {
            if ($old >= ClosingSourceId::STOCK_SLOT_BASE) {
                return $this->remapPeriodSlot($old - ClosingSourceId::STOCK_SLOT_BASE, ClosingSourceId::STOCK_SLOT_BASE);
            }
            return $this->maps['accounting_periods'][$old] ?? null; // plain period id
        }
        // manual / offset (offset_agreements neexportováno) / neznámé → bez zdroje
        return null;
    }

    /** Dekóduje slot source_id (period*10+slot), remapuje period a znovu zakóduje (+base). */
    private function remapPeriodSlot(int $encoded, int $base): mixed
    {
        $oldPeriod = intdiv($encoded, 10);
        $slot = $encoded % 10;
        $newPeriod = $this->maps['accounting_periods'][$oldPeriod] ?? null;
        if ($newPeriod === null) {
            return null;
        }
        return $base + $newPeriod * 10 + $slot;
    }

    /** exchange_rates jsou globální — INSERT IGNORE bez remapu (dedup na přir. klíči). */
    private function insertExchangeRate(array $row): void
    {
        unset($row['id']);
        if ($row === []) {
            return;
        }
        $cols = array_keys($row);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $sql = 'INSERT IGNORE INTO `exchange_rates` (`' . implode('`, `', $cols) . '`) VALUES (' . $placeholders . ')';
        $this->db->pdo()->prepare($sql)->execute(array_map([$this, 'scalar'], array_values($row)));
    }

    /** Druhý průchod — dořeší odložené (dopředné/cyklické/self-ref) FK a source_id. */
    private function runDeferred(array &$warnings): void
    {
        $pdo = $this->db->pdo();
        foreach ($this->deferred as $d) {
            $ref = (string) $d['ref'];
            $old = (int) $d['old'];
            $new = $this->maps[$ref][$old] ?? null;

            if ($new === null && ($d['special'] ?? '') === 'source_id') {
                $warnings[] = "journal_entries#{$d['newId']}.source_id: zdroj #{$old} ({$ref}) neobnoven → NULL";
            } elseif ($new === null) {
                $warnings[] = "{$d['table']}#{$d['newId']}.{$d['col']}: odkaz #{$old} do {$ref} neobnoven → NULL";
            }

            $sql = 'UPDATE `' . $d['table'] . '` SET `' . $d['col'] . '` = ? WHERE id = ?';
            $pdo->prepare($sql)->execute([$new, (int) $d['newId']]);
        }
    }

    /**
     * Zkopíruje binárky příloh deníku z archivu do úložiště NOVÉ firmy
     * (content-addressed layout storage/journal/sup-{new}/{sha0:2}/{filename}).
     *
     * @param array<string,mixed> $manifest
     * @param list<string> $warnings (by-ref)
     */
    private function copyAttachmentBinaries(array $manifest, string $tmpDir, int $oldSupplierId, int $newSupplierId, array &$warnings): void
    {
        $base = JournalAttachmentStorage::baseDir($newSupplierId);
        foreach (($manifest['files'] ?? []) as $zipName => $info) {
            if (($info['missing'] ?? false) === true) {
                $warnings[] = "{$zipName}: binárka chyběla už při exportu — neobnovena";
                continue;
            }
            $src = $tmpDir . '/' . $zipName;
            if (!is_file($src)) {
                $warnings[] = "{$zipName}: binárka v archivu chybí — neobnovena";
                continue;
            }
            $sha = (string) ($info['sha256'] ?? '');
            $filename = basename((string) $zipName);
            $dir = $base . '/' . substr($sha, 0, 2);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RestoreException('attach_dir', "Nelze vytvořit adresář příloh: {$dir}");
            }
            $dst = $dir . '/' . $filename;
            if (!is_file($dst) && !@copy($src, $dst)) {
                throw new RestoreException('attach_copy', "Nelze zkopírovat přílohu deníku: {$zipName}");
            }
        }
    }

    /**
     * Kontrola podvojnosti Σ MD = Σ D per účetní období (jen zaúčtované zápisy).
     *
     * @return array<int, array{period_id:int, debit:string, credit:string, diff:string}>
     */
    private function checkBalance(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT je.period_id,
                    SUM(CASE WHEN jel.side = 'debit'  THEN jel.signed_amount ELSE 0 END) AS md,
                    SUM(CASE WHEN jel.side = 'credit' THEN jel.signed_amount ELSE 0 END) AS d
               FROM journal_entries je
               JOIN journal_entry_lines jel ON jel.entry_id = je.id
              WHERE je.supplier_id = ? AND je.posted_at IS NOT NULL
              GROUP BY je.period_id"
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $md = (float) $r['md'];
            $d = (float) $r['d'];
            $out[(int) $r['period_id']] = [
                'period_id' => (int) $r['period_id'],
                'debit' => number_format($md, 2, '.', ''),
                'credit' => number_format($d, 2, '.', ''),
                'diff' => number_format($md - $d, 2, '.', ''),
            ];
        }
        return $out;
    }

    // ── schema introspekce ──────────────────────────────────────────────────

    /** Načte FK graf, nullability a per-tenant příznak pro dané tabulky (+ jejich ref cíle). */
    private function loadSchema(array $tables): void
    {
        $snapshot = $this->db->schemaSnapshot(true);
        $this->fkGraph = [];
        $this->nullable = [];
        $this->generated = [];
        $references = [];
        foreach ($snapshot['foreignKeyRows'] as $r) {
            $references[(string) $r['TABLE_NAME']][(string) $r['COLUMN_NAME']] = [(string) $r['REFERENCED_TABLE_NAME'], (string) $r['REFERENCED_COLUMN_NAME']];
        }
        foreach ($references as $table => $columns) {
            if (!in_array($table, $tables, true)) continue;
            foreach ($columns as $column => [$referenceTable, $referenceColumn]) {
                if ($column === 'supplier_id') {
                    $this->fkGraph[$table][$column] = 'supplier';
                    continue;
                }
                $visited = [];
                while ($referenceColumn !== 'id' && isset($references[$referenceTable][$referenceColumn])) {
                    $key = $referenceTable . '.' . $referenceColumn;
                    if (isset($visited[$key])) throw new RestoreException('reference_cycle', 'Cyklická reference kompozitního klíče ' . $key);
                    $visited[$key] = true;
                    [$referenceTable, $referenceColumn] = $references[$referenceTable][$referenceColumn];
                }
                $this->fkGraph[$table][$column] = $referenceTable;
            }
        }
        $tenantCols = [];
        foreach ($snapshot['columns'] as $t => $columns) {
            foreach ($columns as $c => $r) {
                $this->nullable[$t][$c] = ((string) $r['IS_NULLABLE']) === 'YES';
                if (str_contains((string) $r['EXTRA'], 'GENERATED')) {
                    $this->generated[$t][$c] = true;
                }
                if ($c === 'supplier_id') {
                    $tenantCols[$t] = true;
                }
            }
        }
        $this->isTenant = $tenantCols;
    }

    /** @param list<string> $tables */
    private function assertKnownTables(array $tables): void
    {
        $known = array_fill_keys(self::RESTORE_ORDER, true);
        foreach ($tables as $t) {
            if (!isset($known[$t])) {
                throw new RestoreException('unknown_table', "Archiv obsahuje neznámou tabulku '{$t}' — obnova zastavena (bezpečnost).");
            }
        }
    }

    private function anyId(string $table): mixed
    {
        try {
            $v = $this->db->pdo()->query('SELECT id FROM `' . $table . '` LIMIT 1')->fetchColumn();
            return $v === false ? null : (int) $v;
        } catch (\Throwable) {
            return null;
        }
    }

    private function scalar(mixed $val): mixed
    {
        if (is_bool($val)) {
            return $val ? 1 : 0;
        }
        if (is_array($val)) {
            return json_encode($val, JSON_UNESCAPED_UNICODE);
        }
        return $val;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
