<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Archive;

use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Dimension\SharedDimensionReferences;
use MyInvoice\Service\Backup\BackupZipPermissions;
use MyInvoice\Service\Document\JournalAttachmentStorage;
use MyInvoice\Service\Export\Instance\InstanceExportBinaryCodec;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * ArchiveService — per-firma archivace účetních dat (Epic F4, §3.5/R15).
 *
 * Export = ZIP `myucto-archiv-sup{N}-{Ymd-His}.zip` v RuntimePaths::storage
 * ('archives/sup-{N}'): manifest.json (schema_version, app verze, supplier,
 * tabulka → {rows, sha256}) + per tabulka {table}.jsonl (JSON Lines, streamovaně
 * po dávkách 1000 řádků). Tenant izolace: každá tabulka se filtruje na supplier_id
 * (přímo, JOINem přes rodiče, nebo XOR FK u payment_matches). PDF/objektové binárky
 * NEJSOU součástí (kryje cron-backup-pdf) — BLOB sloupce bank_statements se vynechávají.
 *
 * Skutečnou obnovu (import jako NOVÁ firma s remapem id) řeší
 * {@see ArchiveRestoreService} + api/bin/archive-restore.php.
 */
final class ArchiveService
{
    /**
     * Verze formátu manifestu. v2 (audit 2026-07, Fáze F): přidán řádek `supplier`
     * (bez citlivých credential sloupců), pokladna, sklad, přílohy deníku (+binárky
     * v sekci `files`), platby a daň z příjmů; oproti v1 (jen deník/doklady/banka).
     */
    private const MANIFEST_VERSION = 2;

    /** Tabulky s přímým supplier_id (pořadí = pořadí exportu, respektuje FK). */
    private const DIRECT_TABLES = [
        'accounting_periods',
        // Zachovat celou časovou osu rámce, ne jen aktuální hodnotu pro sazby.
        'supplier_accounting_frameworks',
        'chart_of_accounts',
        'posting_rules',
        'bank_rule_templates',
        'cost_centers',
        // Sazby obsahují ID dimenzí v JSON; archiv musí obsahovat i jejich rodiče.
        'dimension_types',
        'dimension_values',
        'nonprofit_membership_rates',
        'accounting_supplier_settings',
        'accounting_closing_steps',
        'accounting_receivable_provisions',
        'accounting_document_series',
        'journal_entries',
        'journal_entry_lines',
        'clients',
        'client_bank_accounts',
        'currencies',
        'invoices',
        'purchase_invoices',
        'assets',
        'asset_improvements',
        'depreciation_entries',
        'payment_matches',
        // Audit 2026-07 (Fáze F) — rozšíření archivu na kompletní účetní stopu firmy:
        'cash_registers',            // pokladna (1019)
        'cash_documents',
        'invoice_payments',          // částečné úhrady faktur (0108)
        'income_tax_returns',        // daň z příjmů (1030)
        'tax_losses',                // daňová ztráta (1042)
        'tax_loss_applications',
        'tax_advance_schedules',     // zálohy na daň (1044)
        'journal_entry_attachments', // §33a přílohy zápisů (metadata; binárky viz files)
        'other_item_kinds',          // vlastní druhy ostatních položek (2228)
        'other_items',
        'other_item_schedules',
        'other_item_schedule_occurrences',
        'other_item_installments',
        'other_item_allocations',
        'internal_documents',
        'internal_document_lines',
        // Nastavení účtotvorných dimenzí (1876, 1952) a výchozí dimenze karet (1861).
        'dimension_account_rules',
        'dimension_account_map',
        'dimension_defaults',
        // Činnost odvozená z hodnoty jiné dimenze (2458).
        'dimension_value_implications',
    ];

    /**
     * Přiřazení dimenzí řádkům deníku a dokladům (1860). Tabulky nemají `id`, export
     * jde keysetem po primárním klíči. Dokladové tabulky se navíc dělí podle `doc_type`:
     * ENUM se řadí podle pořadí členů, ale s řetězcem se porovnává abecedně, takže
     * v keysetu být nesmí.
     */
    private const DIMENSION_ASSIGNMENT_TABLES = [
        'journal_entry_line_dimensions'       => [null, ['line_id', 'dimension_type_id']],
        'journal_entry_line_dimension_splits' => [null, ['line_id', 'dimension_type_id', 'dimension_value_id']],
        'document_dimensions'                 => ['doc_type', ['doc_id', 'item_no', 'dimension_type_id']],
        'document_dimension_splits'           => ['doc_type', ['doc_id', 'item_no', 'dimension_type_id', 'dimension_value_id']],
    ];

    /**
     * Skladové tabulky (SKLAD 1022/1028) — všechny nesou denormalizovaný supplier_id,
     * takže se filtrují přímo. Exportují se JEN u firem se `supplier.stock_enabled`.
     * Hodnota = 'id' (keyset PK) nebo řadicí klíč složeného PK (LIMIT/OFFSET).
     * Pořadí respektuje FK závislosti pro pozdější obnovu.
     */
    private const STOCK_TABLES = [
        'warehouses'                  => 'id',
        'warehouse_locations'         => 'id',
        'stock_items'                 => 'id',
        'stock_sales_retired_skus'    => 'id',
        'stock_item_units'            => 'id',
        'stock_packaging_units'       => 'id',
        'stock_tracking_units'        => 'id',
        'manufacturers'               => 'id',
        'product_masters'              => 'id',
        'product_master_i18n'          => 'id',
        'stock_media'                 => 'id',
        'stock_categories'            => 'id',
        'stock_category_i18n'         => 'id',
        'stock_item_categories'       => 'stock_item_id, category_id',
        'stock_tags'                  => 'id',
        'stock_item_tags'             => 'stock_item_id, tag_id',
        'stock_attributes'            => 'id',
        'stock_attribute_options'     => 'id',
        'stock_attribute_i18n'        => 'id',
        'product_master_axes'          => 'master_id, attribute_id',
        'product_variants'             => 'master_id, stock_item_id',
        'product_variant_options'      => 'master_id, stock_item_id, attribute_id',
        'product_variant_i18n_inheritance' => 'master_id, stock_item_id, locale',
        'stock_item_attribute_values' => 'id',
        'stock_item_relations'         => 'id',
        'stock_fee_types'             => 'id',
        'stock_item_fees'             => 'id',
        'stock_item_prices'           => 'id',
        'stock_item_customer_prices'  => 'id',
        'stock_price_levels'          => 'id',
        'stock_price_level_rules'     => 'id',
        'stock_item_vendors'          => 'id',
        'stock_item_i18n'             => 'id',
        'stock_levels'                => 'warehouse_id, stock_item_id',
        'stock_accounting_methods'    => 'id',
        'stock_accounting_tax_settings' => 'starts_on',
        'stock_warehouse_accounts'    => 'id',
        'stock_documents'             => 'id',
        'stock_accounting_adjustments' => 'id',
        'stock_document_lines'        => 'id',
        'stock_purchase_matches'      => 'id',
        'stock_cutoff_evidence'       => 'id',
        'stock_return_matches'        => 'id',
        'stock_dated_cost_adjustments' => 'id',
        'stock_dated_cost_parts'      => 'adjustment_id, source_line_id, stock_item_id, warehouse_id, basis_line_id, basis_warehouse_id',
        'stock_dated_cost_breakdown'  => 'id',
        'stock_price_credits'         => 'id',
        'stock_direct_consumption_rules' => 'id',
        'stock_tax_norms'              => 'id',
        'stock_tax_assessments'        => 'id',
        'stock_tax_norm_allocations'   => 'id',
        'stock_tax_norm_reclassifications' => 'id',
        'stock_tax_gift_reviews'       => 'id',
        'stock_tax_vat_reviews'        => 'id',
        'stock_tax_vat_sources'        => 'id',
        'stock_tax_allowance_events'   => 'id',
        'stock_acquisition_invoice_rows' => 'id',
        'stock_acquisition_cases'        => 'id',
        'stock_acquisition_events'       => 'id',
        'stock_tax_recoveries'         => 'id',
        'stock_acquisition_reviews'      => 'id',
        'stock_fifo_book_allocations' => 'stock_document_line_id, allocation_no',
        'stock_opening_reviews'       => 'id',
        'stock_delivery_cases'        => 'id',
        'stock_fifo_pools'            => 'warehouse_id, stock_item_id',
        'stock_fifo_layers'           => 'id',
        'stock_fifo_movements'        => 'id',
        'stock_location_levels'       => 'id',
        'stock_location_movements'    => 'id',
        'external_entity_map'         => 'id',
        'stock_tracking_allocations'  => 'id',
        'stock_cycle_counts'          => 'id',
        'stock_cycle_count_lines'     => 'id',
        'stock_cycle_count_documents' => 'cycle_count_id',
        'stock_landed_costs'          => 'id',
        'stock_takes'                 => 'id',
        'stock_take_lines'            => 'id',
        'product_sets'                => 'stock_item_id',
        'product_set_revisions'       => 'id',
        'product_assemblies'          => 'id',
        'sales_orders'               => 'id',
        'sales_order_lines'           => 'id',
        'sales_order_reservations'    => 'id',
        'sales_order_operation_keys'  => 'operation, idempotency_key',
        'sales_order_invoice_links'   => 'order_id',
        'stock_receipt_invoice_links' => 'document_id, line_no, invoice_id',
        'sales_order_fulfillment_links' => 'order_id, shipment_id',
        'sales_order_returns'         => 'id',
        'fulfillment_tasks'           => 'id',
        'fulfillment_task_lines'      => 'id',
        'fulfillment_scan_operations' => 'id',
        'fulfillment_shipments'       => 'id',
        'fulfillment_shipment_items'  => 'id',
        'fulfillment_returns'         => 'id',
        'fulfillment_return_items'    => 'id',
    ];

    /** BLOB sloupce mimo export (binárky kryje celoinstanční backup, R15). */
    private const EXCLUDED_COLUMNS = [
        'bank_statements' => ['file_content', 'pdf_content'],
        'product_variants' => ['option_signature'],
    ];

    /** Tabulky s velkými řádky (PDF závěrky) se čtou po menších dávkách. */
    private const BATCH_ROWS = ['income_tax_returns' => 1];

    /**
     * Citlivé sloupce tabulky `supplier`, které se do přenositelného archivu NEexportují
     * (šifrované API/OAuth/TSA/cert credentials). Všechny jsou nullable → obnovený řádek
     * je dostane NULL a účetní je po obnově zadá znovu (bezpečnější default). Matchuje se
     * case-insensitive jako substring/suffix nad názvem sloupce.
     */
    private const SUPPLIER_SECRET_PATTERNS = [
        '_enc', 'password', 'secret', 'access_token', 'refresh_token',
        'api_key', 'client_id', 'private_key', 'ai_pseudo_salt',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Export archivu firmy. Vrací řádek metadat z accounting_archives.
     *
     * @return array<string,mixed>
     */
    public function export(int $supplierId, ?int $userId): array
    {
        $pdo = $this->db->pdo();
        $supplier = $this->fetchSupplier($supplierId);
        if ($supplier === null) {
            throw new ClosingException('not_found', 'Firma #' . $supplierId . ' neexistuje.', 404);
        }

        $targetDir = RuntimePaths::storage('archives/sup-' . $supplierId);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new \RuntimeException('Nelze vytvořit adresář archivu: ' . $targetDir);
        }
        $tmpDir = $targetDir . '/tmp-' . bin2hex(random_bytes(8));
        if (!mkdir($tmpDir, 0775, true)) {
            throw new \RuntimeException('Nelze vytvořit pracovní adresář: ' . $tmpDir);
        }

        $zipPath = null;
        try {
            // Konzistentní snapshot všech SELECTů (REPEATABLE READ v jedné transakci).
            $ownTx = !$pdo->inTransaction();
            if ($ownTx) {
                $pdo->beginTransaction();
            }
            try {
                $tables = [];
                foreach ($this->tableSpecs($supplierId) as $table => $spec) {
                    $tables[$table] = $this->exportTable($table, $spec, $tmpDir . '/' . $table . '.jsonl');
                }
                $sharedDimensions = $this->collectSharedDimensions($supplierId);
                // §33a průkaznost: k přílohám deníku patří i samotné binárky (ne jen
                // metadata). Sbíráme distinct (sha256, filename) ještě ve snapshotu.
                $attachmentFiles = $this->collectJournalAttachments($supplierId);
                if ($ownTx) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            // Binárky příloh deníku → sekce files (zip cesta, sha256, velikost).
            $files = [];
            foreach ($attachmentFiles as $att) {
                $diskPath = JournalAttachmentStorage::baseDir($supplierId)
                    . '/' . substr($att['sha256'], 0, 2) . '/' . $att['filename'];
                $zipName = 'files/journal/' . $att['filename'];
                if (!is_file($diskPath)) {
                    $files[$zipName] = ['sha256' => $att['sha256'], 'size_bytes' => 0, 'missing' => true];
                    $this->logger->warning('Příloha deníku chybí na disku — vynechána z archivu', [
                        'supplier_id' => $supplierId,
                        'sha256' => $att['sha256'],
                    ]);
                    continue;
                }
                $files[$zipName] = [
                    'sha256' => (string) hash_file('sha256', $diskPath),
                    'size_bytes' => (int) filesize($diskPath),
                    'disk_path' => $diskPath,
                ];
            }

            $exportedAt = date('Y-m-d H:i:s');
            $manifest = [
                'format' => 'myucto-archive',
                'version' => self::MANIFEST_VERSION,
                'schema_version' => $this->schemaVersion(),
                'app_version' => $this->appVersion(),
                'supplier' => [
                    'id' => (int) $supplier['id'],
                    'name' => (string) $supplier['company_name'],
                    'ico' => $supplier['ic'],
                ],
                'exported_at' => $exportedAt,
                'exported_by' => $userId,
                'note_pdf' => 'PDF binárky faktur nejsou součástí archivu — kryje je celoinstanční zálohování (cron-backup-pdf). Přílohy účetního deníku (§33a) jsou v sekci files.',
                'tables' => $tables,
                // Hodnoty dimenzí skupiny firem (supplier_id IS NULL), na které přiřazení
                // odkazují. Neexportují se jako řádky, obnova je jen ověří v cílové instanci.
                'shared_dimensions' => $sharedDimensions,
                'files' => array_map(
                    static fn (array $f): array => array_diff_key($f, ['disk_path' => true]),
                    $files,
                ),
            ];
            file_put_contents(
                $tmpDir . '/manifest.json',
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            );

            $filename = sprintf('myucto-archiv-sup%d-%s.zip', $supplierId, date('Ymd-His'));
            $zipPath = $targetDir . '/' . $filename;
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Nelze vytvořit ZIP: ' . $zipPath);
            }
            foreach (array_merge(['manifest.json'], array_map(static fn ($t) => $t . '.jsonl', array_keys($tables))) as $name) {
                $zip->addFile($tmpDir . '/' . $name, $name);
                $zip->setCompressionName($name, \ZipArchive::CM_DEFLATE);
                if (!BackupZipPermissions::neutralize($zip, $name)) {
                    throw new \RuntimeException('Nelze sjednotit práva položky archivu: ' . $name);
                }
            }
            foreach ($files as $zipName => $meta) {
                if (($meta['missing'] ?? false) === true || !isset($meta['disk_path'])) {
                    continue;
                }
                $zip->addFile($meta['disk_path'], $zipName);
                $zip->setCompressionName($zipName, \ZipArchive::CM_DEFLATE);
                if (!BackupZipPermissions::neutralize($zip, $zipName)) {
                    throw new \RuntimeException('Nelze sjednotit práva položky archivu: ' . $zipName);
                }
            }
            if (!$zip->close()) {
                throw new \RuntimeException('ZIP se nepodařilo zapsat: ' . $zipPath);
            }

            $sha256 = hash_file('sha256', $zipPath);
            $size = (int) filesize($zipPath);
            $pdo->prepare(
                'INSERT INTO accounting_archives (supplier_id, filename, size_bytes, sha256, scope, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $supplierId,
                $filename,
                $size,
                $sha256,
                json_encode($tables, JSON_UNESCAPED_UNICODE),
                $userId,
            ]);
            $id = (int) $pdo->lastInsertId();

            $this->logger->info('Archiv firmy exportován', [
                'supplier_id' => $supplierId,
                'archive_id' => $id,
                'filename' => $filename,
                'size_bytes' => $size,
            ]);

            $row = $this->find($supplierId, $id);
            if ($row === null) {
                throw new \RuntimeException('Metadata archivu se nepodařilo načíst.');
            }
            return $row;
        } catch (\Throwable $e) {
            if ($zipPath !== null && is_file($zipPath)) {
                @unlink($zipPath);
            }
            throw $e;
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function list(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, filename, size_bytes, sha256, scope, created_by, created_at
               FROM accounting_archives
              WHERE supplier_id = ?
              ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([$supplierId]);
        return array_map(fn (array $r): array => $this->cast($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, filename, size_bytes, sha256, scope, created_by, created_at
               FROM accounting_archives
              WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->cast($row);
    }

    /** Absolutní cesta k ZIP souboru archivu (pro streaming download v akci). */
    public function filePath(int $supplierId, array $archive): string
    {
        return RuntimePaths::storage('archives/sup-' . $supplierId) . '/' . basename((string) $archive['filename']);
    }

    /**
     * Smaže soubor + řádek metadat. Vrací smazaný řádek (audit) nebo null.
     *
     * Retenční brána (§ 31 ZoÚ) tu ZÁMĚRNĚ NENÍ. Archiv je EXPORT účetních dat, ne jejich
     * jediný nosič — zdrojové záznamy zůstávají v databázi a obnova archivu zakládá novou
     * firmu, nikoli nahrazuje původní. Blokovat mazání ZIPu by tedy nechránilo žádný účetní
     * záznam, jen by bránilo úklidu duplikátů. Povinnost uchovávat se vymáhá tam, kde
     * záznam skutečně zaniká — {@see \MyInvoice\Action\Invoice\DeleteInvoiceAction}.
     *
     * @return array<string,mixed>|null
     */
    public function delete(int $supplierId, int $id): ?array
    {
        $archive = $this->find($supplierId, $id);
        if ($archive === null) {
            return null;
        }
        $path = $this->filePath($supplierId, $archive);
        if (is_file($path)) {
            @unlink($path);
        }
        $this->db->pdo()
            ->prepare('DELETE FROM accounting_archives WHERE id = ? AND supplier_id = ?')
            ->execute([$id, $supplierId]);
        return $archive;
    }

    // ── interní ───────────────────────────────────────────────────────────────

    /**
     * Definice filtrů per tabulka: WHERE + params + řadicí/keyset klíč.
     * Tabulky bez supplier_id se filtrují JOINem přes rodiče (tenant izolace!);
     * bank_transactions/bank_statements přes payment_matches / matched_invoice_id;
     * exchange_rates (globální) na měny firmy a rozsah dat období.
     *
     * @return array<string, array{where:string, params:list<mixed>, pk:?string, order:string}>
     */
    private function tableSpecs(int $supplierId): array
    {
        $specs = [];
        // Vlastní master řádek firmy (bez credential sloupců, viz columnList) — nutný,
        // aby šla firma obnovit jako NOVÁ (ArchiveRestoreService). Filtr `id = supplier`.
        $specs['supplier'] = [
            'where' => 'id = ?',
            'params' => [$supplierId],
            'pk' => 'id',
            'order' => 'id',
        ];
        foreach (self::DIRECT_TABLES as $table) {
            $specs[$table] = [
                'where' => 'supplier_id = ?',
                'params' => [$supplierId],
                'pk' => in_array($table, ['accounting_supplier_settings', 'internal_document_lines'], true) ? null : 'id',
                'order' => match ($table) {
                    'accounting_supplier_settings' => 'supplier_id',
                    'internal_document_lines' => 'internal_document_id, position',
                    default => 'id',
                },
            ];
        }
        // Vyrovnání ostatní položky zápočtem (migrace 2351) nese rozpad řádku deníku
        // (`journal_settlement_allocations`), který archiv nepřenáší (stejně jako rozpady
        // na faktury); bez něj by obnovený řádek neměl cíl.
        $specs['other_item_allocations']['where'] = 'supplier_id = ? AND journal_allocation_id IS NULL';
        foreach (self::DIMENSION_ASSIGNMENT_TABLES as $table => [$partition, $keyset]) {
            $specs[$table] = [
                'where' => 'supplier_id = ?',
                'params' => [$supplierId],
                'pk' => null,
                'partition' => $partition,
                'keyset' => $keyset,
                'order' => implode(', ', $keyset),
            ];
        }
        // Pokladní DPH řádky nemají supplier_id — filtr přes rodičovský cash_documents.
        $specs['cash_document_vat_lines'] = [
            'where' => 'cash_document_id IN (SELECT id FROM cash_documents WHERE supplier_id = ?)',
            'params' => [$supplierId],
            'pk' => 'id',
            'order' => 'id',
        ];
        // Sklad (SKLAD 1022/1028) — jen u firem s opt-in modulem.
        if ($this->stockEnabled($supplierId)) {
            foreach (self::STOCK_TABLES as $table => $keyCols) {
                $hasId = $keyCols === 'id';
                $specs[$table] = [
                    'where' => $table === 'external_entity_map'
                        ? "supplier_id = ? AND connection_id IS NULL AND entity_type = 'stock_opening_line'"
                        : 'supplier_id = ?',
                    'params' => [$supplierId],
                    'pk' => $hasId ? 'id' : null,
                    'order' => $keyCols,
                ];
            }
        }
        $specs['invoice_items'] = [
            'where' => 'invoice_id IN (SELECT id FROM invoices WHERE supplier_id = ?)',
            'params' => [$supplierId],
            'pk' => 'id',
            'order' => 'id',
        ];
        $specs['purchase_invoice_items'] = [
            'where' => 'purchase_invoice_id IN (SELECT id FROM purchase_invoices WHERE supplier_id = ?)',
            'params' => [$supplierId],
            'pk' => 'id',
            'order' => 'id',
        ];
        // Pohyby výpisů firmy se exportují všechny, i nespárované (poplatky, pohyby zaúčtované
        // přímo, přiřazené dimenze) — jinak by obnovené zápisy deníku ztratily zdrojový pohyb.
        // Ostatní větve kryjí starší výpisy bez supplier_id (vlastnictví přes párování).
        $txWhere = '(statement_id IN (SELECT id FROM bank_statements WHERE supplier_id = ?)'
            . ' OR id IN (SELECT bank_transaction_id FROM payment_matches WHERE supplier_id = ?)'
            . ' OR id IN (SELECT bank_transaction_id FROM other_item_allocations'
            . ' WHERE supplier_id = ? AND bank_transaction_id IS NOT NULL)'
            . ' OR matched_invoice_id IN (SELECT id FROM invoices WHERE supplier_id = ?)'
            . ' OR id IN (SELECT last_bank_transaction_id FROM client_bank_accounts'
            . ' WHERE supplier_id = ? AND last_bank_transaction_id IS NOT NULL))';
        $specs['bank_transactions'] = [
            'where' => $txWhere,
            'params' => [$supplierId, $supplierId, $supplierId, $supplierId, $supplierId],
            'pk' => 'id',
            'order' => 'id',
        ];
        $specs['bank_statements'] = [
            'where' => 'id IN (SELECT statement_id FROM bank_transactions WHERE statement_id IS NOT NULL AND ' . $txWhere . ')',
            'params' => [$supplierId, $supplierId, $supplierId, $supplierId, $supplierId],
            'pk' => 'id',
            'order' => 'id',
        ];

        [$minDate, $maxDate] = $this->periodRange($supplierId);
        if ($minDate !== null && $maxDate !== null) {
            $specs['exchange_rates'] = [
                'where' => 'currency_code IN (SELECT code FROM currencies WHERE supplier_id = ?) AND rate_date BETWEEN ? AND ?',
                'params' => [$supplierId, $minDate, $maxDate],
                'pk' => null,
                'order' => 'rate_date, currency_code',
            ];
        } else {
            $specs['exchange_rates'] = [
                'where' => '1 = 0',
                'params' => [],
                'pk' => null,
                'order' => 'rate_date, currency_code',
            ];
        }
        return $specs;
    }

    /**
     * Streamovaný export tabulky do JSONL (dávky po 1000: keyset přes PK, jinak
     * LIMIT/OFFSET). Vrací {rows, sha256} pro manifest.
     *
     * @param array{where:string, params:list<mixed>, pk:?string, order:string, keyset?:list<string>, partition?:?string} $spec
     * @return array{rows:int, sha256:string}
     */
    private function exportTable(string $table, array $spec, string $filePath): array
    {
        $pdo = $this->db->pdo();
        $columns = $this->columnList($table);
        $fh = fopen($filePath, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('Nelze zapsat ' . $filePath);
        }
        $hash = hash_init('sha256');
        $rows = 0;
        $limit = self::BATCH_ROWS[$table] ?? 1000;
        try {
            $partitions = [null];
            if (($spec['partition'] ?? null) !== null) {
                $stmt = $pdo->prepare('SELECT DISTINCT `' . $spec['partition'] . '` FROM ' . $table . ' WHERE ' . $spec['where']);
                $stmt->execute($spec['params']);
                $partitions = $stmt->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($partitions as $partition) {
                $where = $spec['where'];
                $baseParams = $spec['params'];
                if ($partition !== null) {
                    $where .= ' AND `' . $spec['partition'] . '` = ?';
                    $baseParams[] = $partition;
                }
                $lastId = null;
                $lastKey = null;
                $offset = 0;
                $keyset = $spec['keyset'] ?? null;
                while (true) {
                    if ($keyset !== null) {
                        [$after, $afterParams] = $lastKey === null ? ['', []] : self::keysetAfter($keyset, $lastKey);
                        $sql = 'SELECT ' . $columns . ' FROM ' . $table . ' WHERE ' . $where
                            . ($after !== '' ? ' AND ' . $after : '')
                            . ' ORDER BY ' . $spec['order'] . ' LIMIT ' . $limit;
                        $params = array_merge($baseParams, $afterParams);
                    } elseif ($spec['pk'] !== null) {
                        $sql = 'SELECT ' . $columns . ' FROM ' . $table . ' WHERE ' . $where
                            . ($lastId !== null ? ' AND ' . $spec['pk'] . ' > ?' : '')
                            . ' ORDER BY ' . $spec['pk'] . ' LIMIT ' . $limit;
                        $params = $lastId !== null ? array_merge($baseParams, [$lastId]) : $baseParams;
                    } else {
                        $sql = 'SELECT ' . $columns . ' FROM ' . $table . ' WHERE ' . $where
                            . ' ORDER BY ' . $spec['order'] . ' LIMIT ' . $limit . ' OFFSET ' . $offset;
                        $params = $baseParams;
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if ($batch === []) {
                        break;
                    }
                    foreach ($batch as $row) {
                        $line = json_encode(InstanceExportBinaryCodec::encodeRow($row), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
                        if ($line === false) {
                            throw new \RuntimeException('JSON encode selhal pro ' . $table . ' (řádek ' . ($rows + 1) . ').');
                        }
                        $line .= "\n";
                        fwrite($fh, $line);
                        hash_update($hash, $line);
                        $rows++;
                    }
                    if ($keyset !== null) {
                        $lastKey = $batch[count($batch) - 1];
                    } elseif ($spec['pk'] !== null) {
                        $lastId = $batch[count($batch) - 1][$spec['pk']];
                    } else {
                        $offset += count($batch);
                    }
                    if (count($batch) < $limit) {
                        break;
                    }
                }
            }
        } finally {
            fclose($fh);
        }
        return ['rows' => $rows, 'sha256' => hash_final($hash)];
    }

    /**
     * Podmínka „za posledním řádkem dávky" pro složený klíč, rozepsaná do OR větví
     * (a > ? OR (a = ? AND b > ?) …), aby šla po indexu jako rozsah.
     *
     * @param list<string> $keyset
     * @param array<string,mixed> $last
     * @return array{0:string, 1:list<mixed>}
     */
    private static function keysetAfter(array $keyset, array $last): array
    {
        $column = array_pop($keyset);
        $sql = '`' . $column . '` > ?';
        $params = [$last[$column]];
        while ($keyset !== []) {
            $column = array_pop($keyset);
            $sql = '`' . $column . '` > ? OR (`' . $column . '` = ? AND (' . $sql . '))';
            $params = [$last[$column], $last[$column], ...$params];
        }
        return ['(' . $sql . ')', $params];
    }

    /**
     * Sdílené (skupinové, supplier_id IS NULL) typy a hodnoty dimenzí, na které odkazují
     * data firmy. Obnova je nepřenáší ani neduplikuje: ověří, že v cílové instanci existují
     * se stejným id, kódem a skupinou, jinak obnovu zastaví.
     *
     * @return array{types: list<array<string,mixed>>, values: list<array<string,mixed>>}
     */
    private function collectSharedDimensions(int $supplierId): array
    {
        $pdo = $this->db->pdo();
        $refs = SharedDimensionReferences::collect($pdo, $supplierId);
        $values = [];
        foreach (array_chunk($refs['value_ids'], 500) as $chunk) {
            $stmt = $pdo->prepare('SELECT id, type_id, code, supplier_group_id FROM dimension_values WHERE id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY id');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $values[] = ['id' => (int) $row['id'], 'type_id' => (int) $row['type_id'], 'code' => (string) $row['code'],
                    'supplier_group_id' => $row['supplier_group_id'] === null ? null : (int) $row['supplier_group_id']];
            }
        }
        $typeIds = array_fill_keys($refs['type_ids'], true);
        $types = [];
        if ($typeIds !== []) {
            $ids = array_keys($typeIds);
            sort($ids);
            $stmt = $pdo->prepare('SELECT id, code, supplier_id, supplier_group_id FROM dimension_types WHERE id IN ('
                . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY id');
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['supplier_id'] !== null) {
                    continue; // typ firmy se exportuje jako řádek a obnova ho přemapuje
                }
                $types[] = ['id' => (int) $row['id'], 'code' => (string) $row['code'],
                    'supplier_group_id' => $row['supplier_group_id'] === null ? null : (int) $row['supplier_group_id']];
            }
        }
        return ['types' => $types, 'values' => $values];
    }

    /** Explicitní seznam sloupců (bez vyloučených BLOBů / credentials), jinak `*`. */
    private function columnList(string $table): string
    {
        $excluded = self::EXCLUDED_COLUMNS[$table] ?? [];
        $filterSecrets = $table === 'supplier';
        if ($excluded === [] && !$filterSecrets) {
            return '*';
        }
        $cols = [];
        foreach (array_keys($this->db->schemaSnapshot()['columns'][$table] ?? []) as $col) {
            if (in_array($col, $excluded, true)) {
                continue;
            }
            if ($filterSecrets && $this->isSupplierSecret((string) $col)) {
                continue;
            }
            $cols[] = '`' . $col . '`';
        }
        return implode(', ', $cols);
    }

    /** Je název sloupce supplier tabulky citlivý (credential) → vynechat z archivu. */
    private function isSupplierSecret(string $column): bool
    {
        $lower = strtolower($column);
        foreach (self::SUPPLIER_SECRET_PATTERNS as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** Má firma zapnutý skladový modul (opt-in, SKLAD 1023)? */
    private function stockEnabled(int $supplierId): bool
    {
        try {
            $stmt = $this->db->pdo()->prepare('SELECT stock_enabled OR stock_fifo_from IS NOT NULL OR stock_fifo_accounting_from IS NOT NULL FROM supplier WHERE id = ?');
            $stmt->execute([$supplierId]);
            return (bool) $stmt->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Distinct (sha256, filename) příloh deníku firmy — content-addressed, takže
     * jeden fyzický soubor (sdílený víc zápisy dedupem) exportujeme jen jednou.
     *
     * @return list<array{sha256:string, filename:string}>
     */
    private function collectJournalAttachments(int $supplierId): array
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT DISTINCT sha256, filename FROM journal_entry_attachments WHERE supplier_id = ?'
            );
            $stmt->execute([$supplierId]);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = ['sha256' => (string) $row['sha256'], 'filename' => (string) $row['filename']];
        }
        return $out;
    }

    /** @return array{0:?string,1:?string} */
    private function periodRange(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT MIN(starts_on), MAX(ends_on) FROM accounting_periods WHERE supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        if ($row === false || $row[0] === null) {
            return [null, null];
        }
        return [(string) $row[0], (string) $row[1]];
    }

    /** Nejvyšší aplikovaná migrace (schema_version manifestu). */
    private function schemaVersion(): string
    {
        try {
            $version = $this->db->pdo()->query('SELECT MAX(filename) FROM migrations')->fetchColumn();
            return $version === false || $version === null ? 'unknown' : (string) $version;
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /** Verze aplikace z VERSION souboru v rootu instalace (je-li). */
    private function appVersion(): ?string
    {
        foreach ([\MyInvoice\Bootstrap::rootDir() . '/VERSION', dirname(\MyInvoice\Bootstrap::rootDir()) . '/VERSION'] as $path) {
            if (is_file($path)) {
                $content = trim((string) file_get_contents($path));
                return $content === '' ? null : $content;
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function fetchSupplier(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, company_name, ic FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function cast(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['supplier_id'] = (int) $r['supplier_id'];
        $r['size_bytes'] = (int) $r['size_bytes'];
        $r['created_by'] = $r['created_by'] === null ? null : (int) $r['created_by'];
        if (is_string($r['scope'] ?? null)) {
            $decoded = json_decode($r['scope'], true);
            $r['scope'] = is_array($decoded) ? $decoded : null;
        }
        return $r;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            @unlink($dir . '/' . $item);
        }
        @rmdir($dir);
    }
}
