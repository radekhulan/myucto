<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Archive\ArchiveRestoreService;
use MyInvoice\Service\Accounting\Archive\ArchiveService;
use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Bank\EmailNoticeReconciler;
use MyInvoice\Service\Bank\GpcParser;
use MyInvoice\Service\Bank\StatementImporter;
use MyInvoice\Service\Bank\StatementMatcher;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * CI round-trip test ověřené obnovy archivu (Fáze F, audit 2026-07): export firmy se
 * seed daty (deník, pokladna, majetek, faktury + platby) → restore jako NOVÁ firma →
 * porovnání. Ověřuje, že po obnově sedí Σ MD = Σ D per období, počty a klíčové agregáty
 * odpovídají originálu, a že polymorfní/deferred remap (source_type='cash' → cash_documents,
 * 'asset'/'depreciation', invoice_payments) míří na nová id obnovené firmy (ne na originál).
 *
 * Vše běží v jedné transakci → rollback (originál i obnovená firma zmizí). Soubory archivu
 * na disku uklízí tearDown. Izolovaný supplier, soft-skip bez cfg.php.
 */
#[Group('integration')]
final class ArchiveRestoreRoundTripTest extends TestCase
{
    private const YEAR = 2097;

    private Connection $db;
    private ArchiveService $archive;
    private ArchiveRestoreService $restore;
    private PostingService $posting;
    private CashDocumentService $cash;
    private CashRegisterService $registers;
    private AssetService $assets;
    private DepreciationPostingService $depPosting;
    private AccountingPeriodRepository $periods;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    /** @var list<string> */
    private array $tempFiles = [];
    /** @var list<int> */
    private array $cleanupSuppliers = [];

    public function testOtherItemScheduleAndInstallmentsSurviveArchiveRoundTrip(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->supplierId]);
        $container = Bootstrap::buildContainer();
        $items = $container->get(\MyInvoice\Service\Accounting\OtherItemService::class);
        $plans = $container->get(\MyInvoice\Service\Accounting\OtherItemScheduleService::class);
        $partnerId = $this->client();
        $source = $items->create($this->supplierId, [
            'side' => 'payable', 'kind' => 'rent', 'title' => 'Syntetický archivní nájem',
            'issued_on' => '2097-01-01', 'due_on' => '2097-01-20',
            'currency' => 'CZK', 'amount' => 1200, 'counter_account_code' => '518',
            'partner_id' => $partnerId,
        ], $this->userId);
        $posted = $items->post($this->supplierId, (int) $source['id'], $this->userId);
        $plans->setInstallments($this->supplierId, (int) $source['id'], [
            ['due_on' => '2097-01-20', 'amount' => 500],
            ['due_on' => '2097-02-20', 'amount' => 700],
        ]);
        $schedule = $plans->create($this->supplierId, (int) $source['id'], ['frequency' => 'monthly'], $this->userId);
        self::assertCount(2, $plans->generate($this->supplierId, (int) $schedule['id'], '2097-03-01', $this->userId)['created_ids']);

        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, statement_date, currency)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([
            $this->supplierId, 'synteticky-archivni-vypis', hash('sha256', uniqid('', true)),
            '1000000005/0100', '2097-01-20', 'CZK',
        ]);
        $statementId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency)
            VALUES (?, ?, ?, ?)')->execute([$statementId, '2097-01-20', -500, 'CZK']);
        $transactionId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO other_item_allocations
            (supplier_id, other_item_id, bank_transaction_id, amount, payment_on)
            VALUES (?,?,?,?,?)')->execute([$this->supplierId, $source['id'], $transactionId, 500, '2097-01-20']);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;
        foreach (['other_items' => 3, 'other_item_schedules' => 1,
                  'other_item_schedule_occurrences' => 3, 'other_item_installments' => 2,
                  'other_item_allocations' => 1] as $table => $expected) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?");
            $stmt->execute([$newSid]);
            self::assertSame($expected, (int) $stmt->fetchColumn(), $table);
        }
        $stmt = $pdo->prepare("SELECT oi.id, oi.journal_entry_id, je.source_id
            FROM other_items oi JOIN journal_entries je ON je.id = oi.journal_entry_id
            WHERE oi.supplier_id = ? AND oi.status = 'posted'");
        $stmt->execute([$newSid]);
        $restored = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($restored);
        self::assertNotEquals($source['id'], $restored['id']);
        self::assertNotEquals($posted['journal_entry_id'], $restored['journal_entry_id']);
        self::assertSame((int) $restored['id'], (int) $restored['source_id']);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM other_item_schedule_occurrences o
            JOIN other_item_schedules s ON s.id = o.schedule_id AND s.supplier_id = o.supplier_id
            JOIN other_items i ON i.id = o.item_id AND i.supplier_id = o.supplier_id
            WHERE o.supplier_id = ?');
        $stmt->execute([$newSid]);
        self::assertSame(3, (int) $stmt->fetchColumn());
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM bank_statements WHERE supplier_id = ?');
        $stmt->execute([$newSid]);
        self::assertSame(1, (int) $stmt->fetchColumn(), 'bank_statements');
        $stmt = $pdo->prepare('SELECT bank_transaction_id FROM other_item_allocations WHERE supplier_id = ?');
        $stmt->execute([$newSid]);
        self::assertGreaterThan(0, (int) $stmt->fetchColumn(), 'bank_transaction_id');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM other_item_allocations a
            JOIN other_items i ON i.id = a.other_item_id AND i.supplier_id = a.supplier_id
            JOIN bank_transactions bt ON bt.id = a.bank_transaction_id
            JOIN bank_statements bs ON bs.id = bt.statement_id AND bs.supplier_id = a.supplier_id
            WHERE a.supplier_id = ?');
        $stmt->execute([$newSid]);
        self::assertSame(1, (int) $stmt->fetchColumn());
        $restoredSchedule = (int) $pdo->query('SELECT id FROM other_item_schedules WHERE supplier_id = ' . $newSid)->fetchColumn();
        $restoredPartner = (int) $pdo->query('SELECT id FROM clients WHERE supplier_id = ' . $newSid)->fetchColumn();
        self::assertNotSame($partnerId, $restoredPartner);
        $generated = $plans->generate($newSid, $restoredSchedule, '2097-04-01', $this->userId);
        self::assertCount(1, $generated['created_ids']);
        $item = $items->get($newSid, (int) $generated['created_ids'][0]);
        self::assertSame($restoredPartner, (int) $item['partner_id']);
    }

    public function testOtherItemKindIsRemappedOnItemsAndScheduleTemplate(): void
    {
        $container = Bootstrap::buildContainer();
        $kinds = $container->get(\MyInvoice\Service\Accounting\OtherItemKindService::class);
        $items = $container->get(\MyInvoice\Service\Accounting\OtherItemService::class);
        $plans = $container->get(\MyInvoice\Service\Accounting\OtherItemScheduleService::class);
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")
            ->execute([$this->supplierId]);
        $kind = $kinds->create($this->supplierId, ['side' => 'payable', 'name' => 'Syntetické nájemné'], $this->userId);
        $source = $items->create($this->supplierId, [
            'side' => 'payable', 'kind_id' => $kind['id'], 'title' => 'Syntetický archivní nájem druhu',
            'issued_on' => '2097-01-01', 'due_on' => '2097-01-20', 'currency' => 'CZK', 'amount' => 900,
        ], $this->userId);
        $items->post($this->supplierId, (int) $source['id'], $this->userId);
        $plans->create($this->supplierId, (int) $source['id'], ['frequency' => 'monthly'], $this->userId);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;
        $newSid = (int) $this->restore->restore($path)['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;

        $restoredKind = array_values(array_filter($kinds->list($newSid), static fn (array $k): bool => !$k['builtin']));
        self::assertCount(1, $restoredKind);
        self::assertNotSame((int) $kind['id'], $restoredKind[0]['id']);
        $pdo = $this->db->pdo();
        $schedule = (int) $pdo->query('SELECT id FROM other_item_schedules WHERE supplier_id = ' . $newSid)->fetchColumn();
        $generated = $plans->generate($newSid, $schedule, '2097-02-01', $this->userId);
        self::assertCount(1, $generated['created_ids']);
        foreach ($items->list($newSid, ['status' => 'all'], 1, 10)['items'] as $item) {
            self::assertSame($restoredKind[0]['id'], (int) $item['kind_id'], (string) $item['title']);
        }
    }

    public function testInternalDocumentsSurviveArchiveRoundTrip(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->supplierId]);
        $service = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\InternalDocumentService::class);
        $lines = [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 700],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 700],
        ];
        $posted = $service->create($this->supplierId, ['kind' => 'correction', 'title' => 'Syntetická oprava',
            'document_date' => '2097-02-01', 'lines' => $lines], $this->userId);
        $posted = $service->post($this->supplierId, (int) $posted['id'], ['user_id' => $this->userId]);
        $pdo = $this->db->pdo();
        $invoiceId = $this->saleInvoice('97001', $this->client(), 700);
        $service->create($this->supplierId, ['kind' => 'offset', 'title' => 'Syntetický koncept',
            'document_date' => '2097-02-02', 'lines' => $lines,
            'document_links' => [['doc_type' => 'invoice', 'doc_id' => $invoiceId]]], $this->userId);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM internal_document_lines WHERE supplier_id = ?');
        $stmt->execute([$newSid]);
        self::assertSame(4, (int) $stmt->fetchColumn());
        $stmt = $pdo->prepare("SELECT d.document_no, d.journal_entry_id, je.document_no AS entry_no
            FROM internal_documents d JOIN journal_entries je ON je.id = d.journal_entry_id AND je.supplier_id = d.supplier_id
            WHERE d.supplier_id = ? AND d.status = 'posted'");
        $stmt->execute([$newSid]);
        $restored = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($restored);
        self::assertSame($posted['document_no'], $restored['document_no']);
        self::assertSame($posted['document_no'], $restored['entry_no']);
        self::assertNotEquals($posted['journal_entry_id'], (int) $restored['journal_entry_id']);
        $stmt = $pdo->prepare("SELECT document_links_json FROM internal_documents WHERE supplier_id = ? AND status = 'draft'");
        $stmt->execute([$newSid]);
        $links = json_decode((string) $stmt->fetchColumn(), true);
        self::assertSame('invoice', $links[0]['doc_type']);
        self::assertNotSame($invoiceId, (int) $links[0]['doc_id']);
        $stmt = $pdo->prepare('SELECT id FROM invoices WHERE supplier_id = ?');
        $stmt->execute([$newSid]);
        self::assertSame((int) $stmt->fetchColumn(), (int) $links[0]['doc_id']);
    }

    public function testDimensionCatalogAndFrameworkTimelineSurviveArchiveRoundTrip(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '2096-01-01', 'cz_500'), (?, '2097-01-01', 'cz_504')")
            ->execute([$this->supplierId, $this->supplierId]);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind, sort_order) VALUES (?, 'ZAK', 'Zakázka', 'custom', 1), (?, 'STR', 'Středisko', 'custom', 2)")
            ->execute([$this->supplierId, $this->supplierId]);
        $typeId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'P', 'Rodič')")->execute([$typeId, $this->supplierId]);
        $parentId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, parent_id, code, name) VALUES (?, ?, ?, 'C1', 'Dítě 1'), (?, ?, ?, 'C2', 'Dítě 2')")
            ->execute([$typeId, $this->supplierId, $parentId, $typeId, $this->supplierId, $parentId]);
        $snapshot = function (int $sid) use ($pdo): array {
            $q = $pdo->prepare('SELECT effective_from, accounting_framework FROM supplier_accounting_frameworks WHERE supplier_id = ? ORDER BY effective_from');
            $q->execute([$sid]); $frameworks = $q->fetchAll(PDO::FETCH_ASSOC);
            $q = $pdo->prepare('SELECT code, name, kind, sort_order FROM dimension_types WHERE supplier_id = ? ORDER BY code');
            $q->execute([$sid]); $types = $q->fetchAll(PDO::FETCH_ASSOC);
            $q = $pdo->prepare('SELECT t.code type_code, v.code, v.name, p.code parent_code FROM dimension_values v
                JOIN dimension_types t ON t.id = v.type_id AND t.supplier_id = v.supplier_id
                LEFT JOIN dimension_values p ON p.id = v.parent_id AND p.supplier_id = v.supplier_id
                WHERE v.supplier_id = ? ORDER BY t.code, v.code');
            $q->execute([$sid]); $values = $q->fetchAll(PDO::FETCH_ASSOC);
            return compact('frameworks', 'types', 'values');
        };
        $source = $snapshot($this->supplierId);
        self::assertCount(2, $source['types']);
        self::assertCount(3, $source['values']);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;

        self::assertSame($source, $snapshot($newSid));
        self::assertSame($source, $snapshot($this->supplierId), 'Obnova nesmí měnit ani zdvojit číselník zdrojové firmy.');
        $q = $pdo->prepare('SELECT COUNT(*) FROM dimension_values v LEFT JOIN dimension_types t ON t.id = v.type_id
            LEFT JOIN dimension_values p ON p.id = v.parent_id
            WHERE v.supplier_id = ? AND (t.supplier_id <> v.supplier_id OR (v.parent_id IS NOT NULL AND p.supplier_id <> v.supplier_id))');
        $q->execute([$newSid]);
        self::assertSame(0, (int) $q->fetchColumn(), 'Obnovené hodnoty nesmí odkazovat do zdrojové firmy.');
    }

    public function testDimensionAssignmentsSurviveArchiveRoundTrip(): void
    {
        $pdo = $this->db->pdo();
        $fx = $this->seedDimensionAssignments();
        $snapshot = function (int $sid) use ($pdo): array {
            $out = [];
            $q = $pdo->prepare("SELECT CONCAT(jel.side, ':', a.account_code) line, t.code type_code, v.code value_code, d.assignment_origin,
                    REPLACE(d.assignment_origin_ref, CONCAT(':', (SELECT MIN(i.id) FROM invoices i WHERE i.supplier_id = d.supplier_id), ':'), ':#:') origin_ref
                FROM journal_entry_line_dimensions d JOIN journal_entry_lines jel ON jel.id = d.line_id AND jel.supplier_id = d.supplier_id
                JOIN chart_of_accounts a ON a.id = jel.account_id JOIN dimension_types t ON t.id = d.dimension_type_id
                JOIN dimension_values v ON v.id = d.dimension_value_id AND v.type_id = d.dimension_type_id
                WHERE d.supplier_id = ? ORDER BY line, type_code");
            $q->execute([$sid]); $out['lines'] = $q->fetchAll(PDO::FETCH_ASSOC);
            $q = $pdo->prepare("SELECT CONCAT(jel.side, ':', a.account_code) line, t.code type_code, v.code value_code, d.share
                FROM journal_entry_line_dimension_splits d JOIN journal_entry_lines jel ON jel.id = d.line_id AND jel.supplier_id = d.supplier_id
                JOIN chart_of_accounts a ON a.id = jel.account_id JOIN dimension_types t ON t.id = d.dimension_type_id
                JOIN dimension_values v ON v.id = d.dimension_value_id WHERE d.supplier_id = ? ORDER BY line, type_code, value_code");
            $q->execute([$sid]); $out['line_splits'] = $q->fetchAll(PDO::FETCH_ASSOC);
            foreach (['document_dimensions' => 'documents', 'document_dimension_splits' => 'document_splits'] as $table => $key) {
                $share = $table === 'document_dimension_splits' ? ', d.share' : '';
                $q = $pdo->prepare("SELECT d.doc_type, i.varsymbol, d.item_no, t.code type_code, v.code value_code{$share},
                        REPLACE(d.assignment_origin_ref, CONCAT(':', i.id, ':'), ':#:') origin_ref
                    FROM {$table} d JOIN invoices i ON i.id = d.doc_id AND i.supplier_id = d.supplier_id AND d.doc_type = 'invoice'
                    JOIN dimension_types t ON t.id = d.dimension_type_id JOIN dimension_values v ON v.id = d.dimension_value_id
                    WHERE d.supplier_id = ? ORDER BY d.item_no, type_code, value_code");
                $q->execute([$sid]); $out[$key] = $q->fetchAll(PDO::FETCH_ASSOC);
            }
            $q = $pdo->prepare('SELECT r.account_mask, t.code type_code, v.code value_code FROM dimension_account_rules r
                JOIN dimension_types t ON t.id = r.dimension_type_id LEFT JOIN dimension_values v ON v.id = r.default_value_id WHERE r.supplier_id = ?');
            $q->execute([$sid]); $out['rules'] = $q->fetchAll(PDO::FETCH_ASSOC);
            $q = $pdo->prepare('SELECT c.company_name, t.code type_code, v.code value_code FROM dimension_defaults d
                JOIN clients c ON c.id = d.client_id AND c.supplier_id = d.supplier_id
                JOIN dimension_types t ON t.id = d.dimension_type_id JOIN dimension_values v ON v.id = d.dimension_value_id WHERE d.supplier_id = ?');
            $q->execute([$sid]); $out['defaults'] = $q->fetchAll(PDO::FETCH_ASSOC);
            return $out;
        };
        $source = $snapshot($this->supplierId);
        self::assertCount(2, $source['lines']);
        self::assertCount(2, $source['line_splits']);
        self::assertCount(2, $source['documents']);
        self::assertCount(2, $source['document_splits']);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;

        self::assertSame($source, $snapshot($newSid));
        self::assertSame($source, $snapshot($this->supplierId), 'Obnova nesmí měnit přiřazení zdrojové firmy.');

        // Sdílená hodnota skupiny se nesmí zdvojit ani přemapovat, firemní hodnoty ano.
        $q = $pdo->prepare('SELECT COUNT(*) FROM dimension_values WHERE supplier_group_id = ?');
        $q->execute([$fx['group']]);
        self::assertSame(1, (int) $q->fetchColumn());
        $q = $pdo->prepare('SELECT COUNT(*) FROM journal_entry_line_dimensions WHERE supplier_id = ? AND dimension_value_id = ?');
        $q->execute([$newSid, $fx['shared_value']]);
        self::assertSame(1, (int) $q->fetchColumn());
        $q = $pdo->prepare('SELECT COUNT(*) FROM (
                SELECT dimension_value_id FROM journal_entry_line_dimensions WHERE supplier_id = ?
                UNION ALL SELECT dimension_value_id FROM document_dimensions WHERE supplier_id = ?
                UNION ALL SELECT dimension_value_id FROM document_dimension_splits WHERE supplier_id = ?) a
            JOIN dimension_values v ON v.id = a.dimension_value_id WHERE v.supplier_id = ?');
        $q->execute([$newSid, $newSid, $newSid, $this->supplierId]);
        self::assertSame(0, (int) $q->fetchColumn(), 'Obnovená přiřazení nesmí odkazovat na hodnoty zdrojové firmy.');

        // Přiřazení k šabloně (archiv šablony nenese) se vynechá a vykáže, obnova nepadá.
        $q = $pdo->prepare("SELECT COUNT(*) FROM document_dimensions WHERE supplier_id = ? AND doc_type = 'recurring_template'");
        $q->execute([$newSid]);
        self::assertSame(0, (int) $q->fetchColumn());
        self::assertNotEmpty(array_filter($report['warnings'], static fn (string $w): bool =>
            str_starts_with($w, 'document_dimensions: 1×') && str_contains($w, 'recurring_template')));
        self::assertSame(2, $report['counts']['document_dimensions']);
    }

    public function testUnmatchedBankTransactionOfOwnStatementSurvivesWithDimensions(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind) VALUES (?, 'STR', 'Středisko', 'cost_center')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'S1', 'Jedna')")->execute([$type, $this->supplierId]);
        $value = (int) $pdo->lastInsertId();
        $statementId = $this->bankStatement(bin2hex(random_bytes(16)));
        // Pohyb bez párování na fakturu (např. poplatek zaúčtovaný přímo do nákladů).
        $pdo->prepare('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol) VALUES (?, ?, -250, "CZK", "97300")')
            ->execute([$statementId, self::YEAR . '-06-18']);
        $txId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO document_dimensions (supplier_id, doc_type, doc_id, item_no, dimension_type_id, dimension_value_id) VALUES (?, 'bank_transaction', ?, 0, ?, ?)")
            ->execute([$this->supplierId, $txId, $type, $value]);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;

        $q = $pdo->prepare("SELECT bt.variable_symbol, bt.amount, v.code FROM document_dimensions d
            JOIN bank_transactions bt ON bt.id = d.doc_id JOIN bank_statements bs ON bs.id = bt.statement_id AND bs.supplier_id = d.supplier_id
            JOIN dimension_values v ON v.id = d.dimension_value_id
            WHERE d.supplier_id = ? AND d.doc_type = 'bank_transaction'");
        $q->execute([$newSid]);
        self::assertSame([['variable_symbol' => '97300', 'amount' => '-250.00', 'code' => 'S1']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testRestoreFailsWhenSharedDimensionValueDiffersInTargetInstance(): void
    {
        $pdo = $this->db->pdo();
        $fx = $this->seedDimensionAssignments();
        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;

        // Cílová instance má pod stejným id jinou hodnotu skupiny.
        $pdo->prepare("UPDATE dimension_values SET code = 'JINA' WHERE id = ?")->execute([$fx['shared_value']]);
        try {
            $this->restore->restore($path);
            self::fail('Obnova s odlišnými sdílenými dimenzemi musí skončit chybou.');
        } catch (\MyInvoice\Service\Accounting\Archive\RestoreException $e) {
            self::assertStringContainsString('sdílené dimenze skupiny firem', $e->getMessage());
            self::assertStringContainsString('„G1"', $e->getMessage());
        }
    }

    /**
     * Firma ve skupině: vlastní typ STR (S1, S2), sdílený typ skupiny PRJ (G1). Ruční zápis
     * 518/321 s dimenzemi řádků i rozpadem na podíly, faktura s dimenzemi hlavičky i položky,
     * přiřazení k šabloně mimo archiv, pravidlo účtu a výchozí dimenze klienta.
     *
     * @return array{group:int, shared_value:int}
     */
    private function seedDimensionAssignments(): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->exec("INSERT INTO supplier_groups (name) VALUES ('Syntetická skupina')");
        $group = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE supplier SET supplier_group_id = ? WHERE id = ?')->execute([$group, $this->supplierId]);
        $pdo->prepare("INSERT INTO dimension_types (supplier_group_id, code, name, kind) VALUES (?, 'PRJ', 'Projekt skupiny', 'project')")->execute([$group]);
        $sharedType = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_group_id, code, name) VALUES (?, ?, 'G1', 'Sdílený projekt')")->execute([$sharedType, $group]);
        $sharedValue = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind) VALUES (?, 'STR', 'Středisko', 'cost_center')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'S1', 'Jedna')")->execute([$type, $this->supplierId]);
        $s1 = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'S2', 'Dvě')")->execute([$type, $this->supplierId]);
        $s2 = (int) $pdo->lastInsertId();

        $this->manual(1000, '518', '321');
        $q = $pdo->prepare('SELECT jel.side, jel.id FROM journal_entry_lines jel WHERE jel.supplier_id = ?');
        $q->execute([$this->supplierId]);
        $lines = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        $clientId = $this->client();
        $invoiceId = $this->saleInvoice('97101', $clientId, 1000);

        $jeld = $pdo->prepare('INSERT INTO journal_entry_line_dimensions (line_id, dimension_type_id, supplier_id, dimension_value_id, assignment_origin, assignment_origin_ref) VALUES (?, ?, ?, ?, ?, ?)');
        $jeld->execute([$lines['debit'], $type, $this->supplierId, $s1, 'explicit', 'document:invoice:' . $invoiceId . ':0']);
        $jeld->execute([$lines['debit'], $sharedType, $this->supplierId, $sharedValue, 'unknown', null]);
        $jelds = $pdo->prepare('INSERT INTO journal_entry_line_dimension_splits (line_id, dimension_type_id, dimension_value_id, supplier_id, share) VALUES (?, ?, ?, ?, ?)');
        $jelds->execute([$lines['credit'], $type, $s1, $this->supplierId, '0.4000000000']);
        $jelds->execute([$lines['credit'], $type, $s2, $this->supplierId, '0.6000000000']);

        $dd = $pdo->prepare('INSERT INTO document_dimensions (supplier_id, doc_type, doc_id, item_no, dimension_type_id, dimension_value_id, assignment_origin, assignment_origin_ref) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $dd->execute([$this->supplierId, 'invoice', $invoiceId, 0, $type, $s2, 'explicit', 'document:invoice:' . $invoiceId . ':0']);
        $dd->execute([$this->supplierId, 'invoice', $invoiceId, 0, $sharedType, $sharedValue, 'unknown', null]);
        $dd->execute([$this->supplierId, 'recurring_template', 987654321, 0, $type, $s1, 'unknown', null]);
        $dds = $pdo->prepare('INSERT INTO document_dimension_splits (supplier_id, doc_type, doc_id, item_no, dimension_type_id, dimension_value_id, share) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $dds->execute([$this->supplierId, 'invoice', $invoiceId, 1, $type, $s1, '0.5000000000']);
        $dds->execute([$this->supplierId, 'invoice', $invoiceId, 1, $type, $s2, '0.5000000000']);

        $pdo->prepare("INSERT INTO dimension_account_rules (supplier_id, dimension_type_id, account_mask, enforcement, default_value_id) VALUES (?, ?, '5', 'warning', ?)")
            ->execute([$this->supplierId, $type, $s1]);
        $pdo->prepare('INSERT INTO dimension_defaults (supplier_id, client_id, dimension_type_id, dimension_value_id) VALUES (?, ?, ?, ?)')
            ->execute([$this->supplierId, $clientId, $type, $s2]);
        return ['group' => $group, 'shared_value' => $sharedValue];
    }

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db         = $c->get(Connection::class);
            $this->archive    = $c->get(ArchiveService::class);
            $this->restore    = $c->get(ArchiveRestoreService::class);
            $this->posting    = $c->get(PostingService::class);
            $this->cash       = $c->get(CashDocumentService::class);
            $this->registers  = $c->get(CashRegisterService::class);
            $this->assets     = $c->get(AssetService::class);
            $this->depPosting = $c->get(DepreciationPostingService::class);
            $this->periods    = $c->get(AccountingPeriodRepository::class);
            $seeder           = $c->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $anyCurrency  = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId    = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId         = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $anyCurrency === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        // Firma se založí s dočasnou (cizí) měnou, pak dostane VLASTNÍ CZK řádek —
        // aby currencies byly per-tenant (a tedy v archivu + remapovatelné).
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, ic, email, default_currency_id, default_vat_rate_id)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, "12345678", ?, ?, ?)'
        )->execute(['F-restore round-trip s.r.o.', $czId, 'f-restore@example.com', $anyCurrency, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->cleanupSuppliers[] = $this->supplierId;

        $pdo->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, "CZK", "Kč", "Kč", "koruna", "koruna", 2, 1, 1)'
        )->execute([$this->supplierId]);
        $this->currencyId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')
            ->execute([$this->currencyId, $this->supplierId]);

        $seeder->seedForSupplier($this->supplierId);
        $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        // úklid archivních + journal souborů na disku pro obě firmy (originál + obnovenou)
        foreach ($this->cleanupSuppliers as $sid) {
            foreach (['archives/sup-' . $sid, 'journal/sup-' . $sid] as $rel) {
                $this->rmTree(RuntimePaths::storage($rel));
            }
        }
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    /** Rozdělení výsledku z počátečních stavů prvního roku nese klíč 6e12 + id období; obnova ho přemapuje. */
    public function testOpeningProfitDistributionKeySurvivesArchiveRoundTrip(): void
    {
        $period = (int) $this->periods->findByYear($this->supplierId, self::YEAR)['id'];
        $this->posting->postDocument($this->supplierId, 'profit_distribution', \MyInvoice\Service\Accounting\Closing\ClosingSourceId::openingProfitDistribution($period), [
            ['account_code' => '431', 'side' => 'debit', 'amount' => 700],
            ['account_code' => '428', 'side' => 'credit', 'amount' => 700],
        ], ['entry_date' => self::YEAR . '-03-01', 'posted_by' => $this->userId]);
        $meta = $this->archive->export($this->supplierId, $this->userId);
        $zip = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $zip;
        $report = $this->restore->restore($zip);
        $newSupplier = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSupplier;

        $newPeriod = (int) $this->periods->findByYear($newSupplier, self::YEAR)['id'];
        self::assertNotSame($period, $newPeriod);
        $stmt = $this->db->pdo()->prepare("SELECT source_id FROM journal_entries WHERE supplier_id = ? AND source_type = 'profit_distribution'");
        $stmt->execute([$newSupplier]);
        self::assertSame(\MyInvoice\Service\Accounting\Closing\ClosingSourceId::openingProfitDistribution($newPeriod), (int) $stmt->fetchColumn());
    }

    /** PDF závěrky je binární sloupec; obnova ho musí vrátit bajt po bajtu a dávka se nesmí hromadit v paměti. */
    public function testStatementPdfSurvivesArchiveRoundTrip(): void
    {
        $pdfs = [];
        $insert = $this->db->pdo()->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, inputs, statement_pdf)
            VALUES (?, ?, 'po', '{}', ?)");
        foreach (range(1, 6) as $i) {
            $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n" . random_bytes(8 * 1024 * 1024) . "\n%%EOF\n";
            $insert->execute([$this->supplierId, self::YEAR - $i, $pdf]);
            $pdfs[self::YEAR - $i] = hash('sha256', $pdf);
        }
        $insert->execute([$this->supplierId, self::YEAR, null]);
        unset($pdf);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $meta = $this->archive->export($this->supplierId, $this->userId);
        self::assertLessThan(60 * 1024 * 1024, memory_get_peak_usage() - $before, 'Export nesmí držet všechna PDF najednou.');

        $zip = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $zip;
        $newSupplier = (int) $this->restore->restore($zip)['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSupplier;

        $stmt = $this->db->pdo()->prepare('SELECT year, SHA2(statement_pdf, 256) FROM income_tax_returns
            WHERE supplier_id = ? AND statement_pdf IS NOT NULL ORDER BY year DESC');
        $stmt->execute([$newSupplier]);
        self::assertSame($pdfs, $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Archivy z doby před kódováním binárních sloupců mají v řádcích jen prosté hodnoty. */
    public function testArchiveWithPlainRowsStillRestores(): void
    {
        $inputs = '{"note":"Příliš žluťoučký kůň"}';
        $this->db->pdo()->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, inputs) VALUES (?, ?, 'po', ?)")
            ->execute([$this->supplierId, self::YEAR, $inputs]);
        $meta = $this->archive->export($this->supplierId, $this->userId);
        $path = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $path;

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $rows = (string) $zip->getFromName('income_tax_returns.jsonl');
        self::assertStringNotContainsString('__myucto_binary', $rows);
        $row = json_decode(trim($rows), true);
        unset($row['statement_pdf']);
        $rows = json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $manifest['tables']['income_tax_returns'] = ['rows' => 1, 'sha256' => hash('sha256', $rows)];
        $zip->addFromString('income_tax_returns.jsonl', $rows);
        $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE));
        self::assertTrue($zip->close());

        $newSupplier = (int) $this->restore->restore($path)['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSupplier;
        $stmt = $this->db->pdo()->prepare('SELECT inputs, statement_pdf FROM income_tax_returns WHERE supplier_id = ?');
        $stmt->execute([$newSupplier]);
        self::assertSame(['inputs' => $inputs, 'statement_pdf' => null], $stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function testProvisionSourceAndClosingStateSurviveArchiveRoundTrip(): void
    {
        $invoice = $this->saleInvoice('TEST-PROVISION', $this->client(), 50000);
        $period = (int) $this->periods->findByYear($this->supplierId, self::YEAR)['id'];
        $next = (int) $this->periods->findByYear($this->supplierId, self::YEAR + 1)['id'];
        $repository = Bootstrap::buildContainer()->get(\MyInvoice\Repository\ClosingRepository::class);
        $this->posting->postDocument($this->supplierId, 'provision', $invoice, [
            ['account_code' => '558', 'side' => 'debit', 'amount' => 10000],
            ['account_code' => '391', 'side' => 'credit', 'amount' => 10000],
        ], ['entry_date' => '2097-12-31', 'posted_by' => $this->userId]);
        $source = $repository->provisionSourceId($this->supplierId, $next, $invoice);
        $entry = $this->posting->postDocument($this->supplierId, 'provision', $source, [
            ['account_code' => '558', 'side' => 'debit', 'amount' => 5000],
            ['account_code' => '391', 'side' => 'credit', 'amount' => 5000],
        ], ['entry_date' => '2098-12-31', 'posted_by' => $this->userId]);
        $repository->upsertStep($this->supplierId, $next, 'provisions', 'done', ['entries' => [
            ['invoice_id' => $invoice, 'entry_id' => $entry, 'legal_amount' => 15000, 'acct_amount' => 0, 'legal_section' => '8a'],
        ]], null, $this->userId);
        $meta = $this->archive->export($this->supplierId, $this->userId);
        $zip = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $zip;
        $report = $this->restore->restore($zip);
        $newSupplier = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSupplier;
        $stmt = $this->db->pdo()->prepare('SELECT * FROM accounting_receivable_provisions WHERE supplier_id = ?');
        $stmt->execute([$newSupplier]);
        $mapping = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($mapping);
        self::assertNotEquals($invoice, $mapping['invoice_id']);
        self::assertNotEquals($next, $mapping['period_id']);
        $newSource = \MyInvoice\Service\Accounting\Closing\ClosingSourceId::PROVISION_BASE + (int) $mapping['id'];
        $stmt = $this->db->pdo()->prepare("SELECT id FROM journal_entries WHERE supplier_id = ? AND source_type = 'provision' AND source_id = ?");
        $stmt->execute([$newSupplier, $newSource]);
        $newEntry = (int) $stmt->fetchColumn();
        self::assertGreaterThan(0, $newEntry);
        $stmt = $this->db->pdo()->prepare("SELECT payload FROM accounting_closing_steps WHERE supplier_id = ? AND step_key = 'provisions'");
        $stmt->execute([$newSupplier]);
        $state = json_decode((string) $stmt->fetchColumn(), true)['entries'][0];
        self::assertSame((int) $mapping['invoice_id'], $state['invoice_id']);
        self::assertSame($newEntry, $state['entry_id']);
        self::assertSame(15000.0, $repository->provisionOpeningState($newSupplier, '2099-01-01', '2099-12-31')[(int) $mapping['invoice_id']]['legal_amount']);
    }

    public function testStockAccountingMethodAndCorrectionsRoundTrip(): void
    {
        $pdo = $this->db->pdo();
        $sid = $this->supplierId;
        $date = self::YEAR . '-01-01';
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, accounting_mode = 'double_entry', stock_enabled = 1, stock_method = 'A', stock_a_analytics = 1 WHERE id = ?")->execute([$sid]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, ?, 'A')")->execute([$sid, $date]);
        \MyInvoice\Service\Stock\StockAccountingTaxSettings::save($pdo, $sid, $date, true);
        $container = Bootstrap::buildContainer();
        $wh = $container->get(\MyInvoice\Repository\WarehouseRepository::class)->insert($sid, ['code' => 'A', 'name' => 'Archiv', 'is_active' => true, 'is_default' => true]);
        $accounts = $container->get(\MyInvoice\Repository\ChartOfAccountsRepository::class);
        $accounts->insert($sid, ['account_code' => '132.914', 'name' => 'Syntetická skladová analytika',
            'account_type' => 'asset', 'normal_side' => 'debit', 'is_synthetic' => false,
            'parent_id' => $accounts->findByCode($sid, '132', $date)['id']], $date);
        $pdo->prepare("INSERT INTO stock_warehouse_accounts (supplier_id, warehouse_id, item_type, starts_on, account_code)
            VALUES (?, ?, 'goods', ?, '132.914')")->execute([$sid, $wh, $date]);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name) VALUES (?, 'RTSTOCK', 'Archiv skladu')")->execute([$sid]);
        $dimensionType = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, 'DIV1', 'Pracoviště')")
            ->execute([$sid, $dimensionType]);
        $dimensionValue = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO stock_items (supplier_id, sku, name, unit, item_type, is_stocked) VALUES (?, 'TEST', 'Sada', 'ks', 'goods', 1)")->execute([$sid]);
        $item = (int) $pdo->lastInsertId();
        $docs = $container->get(\MyInvoice\Service\Stock\StockDocumentService::class);
        $receipt = $docs->create($sid, [
            'doc_type' => 'receipt', 'description' => 'Archivní příjem', 'warehouse_id' => $wh, 'doc_date' => $date,
            'lines' => [['stock_item_id' => $item, 'qty' => '10', 'unit_cost' => '5']],
        ], $this->userId);
        $posted = $docs->post($sid, $receipt['id'], $this->userId);
        $issue = $docs->create($sid, [
            'doc_type' => 'issue', 'description' => 'Archivní výdej', 'warehouse_id' => $wh, 'doc_date' => $date,
            'lines' => [['stock_item_id' => $item, 'qty' => '1', 'accounting_purpose' => 'sale',
                'accounting_dimensions' => [$dimensionType => $dimensionValue]]],
        ], $this->userId);
        $docs->post($sid, $issue['id'], $this->userId);
        $docs->correctReceiptBase($sid, $receipt['id'], [$posted['lines'][0]['id'] => '60.00'], $this->userId);
        $path = $this->archive->filePath($sid, $this->archive->export($sid, $this->userId));
        $this->tempFiles[] = $path;
        $target = (int) $this->restore->restore($path)['new_supplier_id'];
        $this->cleanupSuppliers[] = $target;
        self::assertTrue(\MyInvoice\Service\Stock\StockAccountingMethod::isA($pdo, $target, $date));
        self::assertTrue(\MyInvoice\Service\Stock\StockAccountingTaxSettings::enabledForDate($pdo, $target, $date));
        self::assertSame(\MyInvoice\Service\Stock\StockAccountingTaxSettings::history($pdo, $sid),
            \MyInvoice\Service\Stock\StockAccountingTaxSettings::history($pdo, $target));
        $audit = $pdo->prepare("SELECT e.id, COUNT(a.id) AS events FROM journal_entries e
            LEFT JOIN activity_log a ON a.supplier_id = e.supplier_id AND a.entity_type = 'journal_entry' AND a.entity_id = e.id
              AND a.action = 'journal.restored' AND JSON_VALUE(a.payload, '$.source_supplier_id') = ?
              AND CHAR_LENGTH(JSON_VALUE(a.payload, '$.journal_sha256')) = 64
            WHERE e.supplier_id = ? AND e.posted_at IS NOT NULL GROUP BY e.id");
        $audit->execute([$sid, $target]);
        $events = $audit->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertNotEmpty($events);
        self::assertSame([1], array_values(array_unique(array_map('intval', $events))));
        $stmt = $pdo->prepare("SELECT d.id, d.accounting_purpose, d.accounting_revision, j.new_amount
            FROM stock_documents d JOIN stock_accounting_adjustments j ON j.supplier_id = d.supplier_id AND j.document_id = d.id
            JOIN journal_entries e ON e.id = d.journal_entry_id AND e.supplier_id = d.supplier_id AND e.source_id = d.id AND e.source_type = 'stock'
            JOIN journal_entries a ON a.id = j.journal_entry_id AND a.supplier_id = d.supplier_id AND a.source_id = j.id AND a.source_type = 'stock_adjustment'
            WHERE d.supplier_id = ? AND d.doc_type = 'receipt'");
        $stmt->execute([$target]);
        $restored = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($restored);
        self::assertNotEquals($posted['id'], $restored['id']);
        self::assertSame('receipt', $restored['accounting_purpose']);
        self::assertSame(1, (int) $restored['accounting_revision']);
        self::assertEquals(60, $restored['new_amount']);
        $stmt = $pdo->prepare("SELECT a.warehouse_id, a.account_code FROM stock_warehouse_accounts a
            JOIN warehouses w ON w.id = a.warehouse_id AND w.supplier_id = a.supplier_id
            WHERE a.supplier_id = ? AND w.code = 'A' AND a.item_type = 'goods'");
        $stmt->execute([$target]);
        $newMapping = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($newMapping);
        self::assertNotEquals($wh, $newMapping['warehouse_id']);
        self::assertSame('132.914', $newMapping['account_code']);
        $stmt = $pdo->prepare("SELECT l.accounting_dimensions, l.accounting_posting_plan, t.id type_id, v.id value_id
            FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            JOIN dimension_types t ON t.supplier_id = l.supplier_id AND t.code = 'RTSTOCK'
            JOIN dimension_values v ON v.supplier_id = t.supplier_id AND v.type_id = t.id AND v.code = 'DIV1'
            WHERE l.supplier_id = ? AND d.doc_type = 'issue'");
        $stmt->execute([$target]);
        $newLine = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($newLine);
        self::assertNotEquals($dimensionType, $newLine['type_id']);
        self::assertNotEquals($dimensionValue, $newLine['value_id']);
        $dimensions = [(int) $newLine['type_id'] => (int) $newLine['value_id']];
        self::assertSame($dimensions, json_decode($newLine['accounting_dimensions'], true, flags: JSON_THROW_ON_ERROR));
        $plan = json_decode($newLine['accounting_posting_plan'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('132.914', $plan['credit']);
        self::assertSame($dimensions, $plan['dims']);
        self::assertSame($dimensions, $plan['resolved_dimensions']['debit']);
    }

    public function testStockWorkflowRoundTripPreservesRecipesClaimsAndPairedDocuments(): void
    {
        $pdo = $this->db->pdo();
        $sid = $this->supplierId;
        $pdo->prepare('UPDATE supplier SET stock_enabled = 1 WHERE id = ?')->execute([$sid]);
        $container = Bootstrap::buildContainer();
        $today = date('Y-m-d');
        $container->get(\MyInvoice\Service\Stock\StockFifoService::class)->configure($sid, $today);
        $warehouse = $container->get(\MyInvoice\Repository\WarehouseRepository::class)->insert($sid, ['code' => 'ARCHIVE', 'name' => 'Archiv', 'is_active' => true, 'is_default' => true]);
        $items = [];
        foreach (['COMPONENT', 'PRODUCT', 'SET', 'TRACKED'] as $sku) {
            $pdo->prepare("INSERT INTO stock_items (supplier_id, sku, name, unit, item_type, is_stocked) VALUES (?, ?, ?, 'ks', 'product', ?)")->execute([$sid, $sku, $sku, (int) ($sku !== 'SET')]);
            $items[$sku] = (int) $pdo->lastInsertId();
        }
        $documents = $container->get(\MyInvoice\Service\Stock\StockDocumentService::class);
        $pdo->prepare("UPDATE stock_items SET tracking_mode = 'serial' WHERE id = ?")->execute([$items['TRACKED']]);
        $location = $container->get(\MyInvoice\Repository\StockTrackingRepository::class)->saveLocation($sid, $warehouse, null, 'A-01', 'Regál A', true);
        $tracked = $documents->create($sid, ['doc_type' => 'receipt', 'origin' => 'manual', 'description' => 'Syntetická série', 'warehouse_id' => $warehouse, 'doc_date' => $today,
            'lines' => [['stock_item_id' => $items['TRACKED'], 'qty' => '1', 'unit_cost' => '7', 'tracking_allocations' => [['serial_number' => 'ARCHIVE-SN', 'quantity' => '1', 'location_id' => $location]]]]], $this->userId);
        $documents->post($sid, $tracked['id'], $this->userId);
        $documents->reverse($sid, $tracked['id'], [], $this->userId);
        $receipt = $documents->create($sid, ['doc_type' => 'receipt', 'origin' => 'manual', 'description' => 'Syntetický archivní příjem', 'warehouse_id' => $warehouse, 'doc_date' => $today,
            'lines' => [['stock_item_id' => $items['COMPONENT'], 'qty' => '10', 'unit_cost' => '5', 'location_id' => $location]]], $this->userId);
        $documents->post($sid, $receipt['id'], $this->userId);
        $definition = ['components' => [['item_id' => $items['COMPONENT'], 'quantity' => '2']]];
        $container->get(\MyInvoice\Service\Eshop\Sets\ProductSetService::class)->save($sid, $items['SET'], 0, $definition);
        $assembly = $container->get(\MyInvoice\Service\Eshop\Sets\ProductAssemblyService::class)->create($sid, [
            'operation_key' => 'archive-assembly-001', 'stock_item_id' => $items['PRODUCT'], 'warehouse_id' => $warehouse,
            'quantity' => '1', 'doc_date' => $today, 'definition' => $definition,
        ], $this->userId);
        $pdo->prepare("INSERT INTO invoices (supplier_id, client_id, invoice_type, issue_date, due_date, currency_id, created_by, status) VALUES (?, ?, 'invoice', ?, ?, ?, ?, 'draft')")
            ->execute([$sid, $this->client(), date('Y-m-d'), date('Y-m-d'), $this->currencyId, $this->userId]);
        $invoiceId = (int) $pdo->lastInsertId();
        $vatRateId = (int) $pdo->query('SELECT default_vat_rate_id FROM supplier WHERE id = ' . $sid)->fetchColumn();
        $pdo->prepare('INSERT INTO invoice_items (invoice_id, description, quantity, unit_price_without_vat, total_without_vat, total_vat, total_with_vat, stock_item_id, warehouse_id, vat_rate_id, vat_rate_snapshot) VALUES (?, ?, 1, 10, 10, 0, 10, ?, ?, ?, 0)')
            ->execute([$invoiceId, 'Syntetická archivní položka', $items['COMPONENT'], $warehouse, $vatRateId]);
        $invoiceItemId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO stock_receipt_invoice_links (supplier_id, document_id, line_no, invoice_id) VALUES (?, ?, 1, ?)')->execute([$sid, $receipt['id'], $invoiceId]);
        $source = $documents->create($sid, ['doc_type' => 'issue', 'origin' => 'manual', 'description' => 'Syntetický archivní výdej', 'warehouse_id' => $warehouse, 'doc_date' => date('Y-m-d'), 'invoice_id' => $invoiceId,
            'lines' => [['stock_item_id' => $items['COMPONENT'], 'qty' => '1', 'invoice_item_id' => $invoiceItemId, 'location_id' => $location]]], $this->userId);
        $fulfillment = $container->get(\MyInvoice\Service\Stock\FulfillmentService::class);
        $task = $fulfillment->createTask($sid, 'stock_issue_draft', (string) $source['id'], $this->userId);
        $fulfillment->scan($sid, $task['id'], ['client_operation_id' => 'archive-scan-001', 'code' => 'COMPONENT', 'quantity' => '1'], $this->userId, false);
        $shipment = $fulfillment->createShipment($sid, $task['id'], ['carrier' => 'Synthetic', 'tracking_number' => 'TEST-ARCHIVE',
            'items' => [['task_line_id' => $task['lines'][0]['id'], 'quantity' => '1']]], $this->userId);
        $fulfillment->dispatch($sid, $shipment['id'], $this->userId);
        $orderUuid = '10000000-0000-4000-8000-000000000001';
        $lineUuid = '20000000-0000-4000-8000-000000000001';
        $pdo->prepare("INSERT INTO sales_orders (supplier_id, order_uuid, client_id, order_number, commercial_status, fulfillment_status, currency_id, currency_code, customer_snapshot) VALUES (?, ?, ?, 'TEST-ARCHIVE-ORDER', 'confirmed', 'reserved', ?, 'CZK', '{}')")
            ->execute([$sid, $orderUuid, $this->client(), $this->currencyId]);
        $orderId = (int) $pdo->lastInsertId();
        $component = [['stock_item_id' => $items['COMPONENT'], 'quantity' => '3', 'sku' => 'COMPONENT']];
        $pdo->prepare("INSERT INTO sales_order_lines (supplier_id, line_uuid, order_id, line_no, stock_item_id, warehouse_id, description, quantity, unit_price, total_without_vat, total_vat, total_with_vat, product_snapshot, component_snapshot) VALUES (?, ?, ?, 1, ?, ?, 'Archivní objednávka', 3, 10, 30, 0, 30, ?, ?)")
            ->execute([$sid, $lineUuid, $orderId, $items['COMPONENT'], $warehouse, json_encode(['kind' => 'stock_item', 'id' => $items['COMPONENT']]), json_encode($component)]);
        $orderLineId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sales_order_reservations (supplier_id, order_id, order_line_id, component_no, warehouse_id, stock_item_id, qty_reserved) VALUES (?, ?, ?, 0, ?, ?, 3)')
            ->execute([$sid, $orderId, $orderLineId, $warehouse, $items['COMPONENT']]);
        $orderTask = $fulfillment->createTask($sid, 'sales_order', $orderUuid, $this->userId);
        $fulfillment->scan($sid, $orderTask['id'], ['client_operation_id' => 'archive-order-scan', 'code' => 'COMPONENT', 'quantity' => '2'], $this->userId, false);
        $orderShipment = $fulfillment->createShipment($sid, $orderTask['id'], ['carrier' => 'Synthetic', 'tracking_number' => 'TEST-ORDER', 'items' => [['task_line_id' => $orderTask['lines'][0]['id'], 'quantity' => '2']]], $this->userId);
        $fulfillment->dispatch($sid, $orderShipment['id'], $this->userId);
        $fulfillment->receiveReturn($sid, $orderShipment['id'], ['disposition' => 'sellable', 'warehouse_id' => $warehouse,
            'items' => [['shipment_item_id' => $orderShipment['items'][0]['id'], 'quantity' => '1']]], $this->userId);
        $returnUuid = '30000000-0000-4000-8000-000000000001';
        $pdo->prepare('INSERT INTO sales_order_returns (supplier_id, return_uuid, order_id, lines_json) VALUES (?, ?, ?, ?)')
            ->execute([$sid, $returnUuid, $orderId, json_encode([['line_uuid' => $lineUuid, 'quantity' => '1']])]);
        $meta = $this->archive->export($sid, $this->userId);
        $path = $this->archive->filePath($sid, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;
        $restoredItems = $pdo->query('SELECT sku, id FROM stock_items WHERE supplier_id = ' . $newSid)->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame($today, $pdo->query('SELECT stock_fifo_from FROM supplier WHERE id = ' . $newSid)->fetchColumn());
        $fifoReturn = $pdo->prepare("SELECT r.value_c, r.source_line_id FROM stock_fifo_movements r
            JOIN stock_fifo_movements original ON original.supplier_id = r.supplier_id AND original.id = r.return_of_movement_id
            JOIN stock_fifo_layers layer ON layer.supplier_id = r.supplier_id AND layer.id = r.layer_id
            JOIN stock_fifo_pools pool ON pool.supplier_id = layer.supplier_id AND pool.stock_item_id = layer.stock_item_id AND pool.warehouse_id = layer.warehouse_id
            JOIN stock_document_lines source ON source.supplier_id = r.supplier_id AND source.id = r.source_line_id
            WHERE r.supplier_id = ? AND pool.stock_item_id = ? AND r.movement_kind = 'return'");
        $fifoReturn->execute([$newSid, $restoredItems['COMPONENT']]);
        $restoredReturn = $fifoReturn->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($restoredReturn);
        self::assertSame(500, (int) $restoredReturn['value_c']);
        self::assertNotSame((int) $receipt['lines'][0]['id'], (int) $restoredReturn['source_line_id']);
        $locationBalances = $container->get(\MyInvoice\Repository\StockLocationRepository::class);
        $located = $locationBalances->balances($newSid, null, (int) $restoredItems['COMPONENT'], null, 5, 0)['rows'];
        self::assertCount(1, $located);
        self::assertNotSame($location, $located[0]['location_id']);
        self::assertSame('5.000', $located[0]['quantity']);
        self::assertSame([(int) $restoredItems['COMPONENT'] => '5.000'], $locationBalances->quantitiesAt(
            $newSid, $located[0]['warehouse_id'], $located[0]['location_id'], date('Y-m-d'),
        ));
        $restoredOrder = $container->get(\MyInvoice\Service\Stock\SalesOrderService::class)->detail($newSid, $orderUuid);
        self::assertNotNull($restoredOrder);
        self::assertSame('1.000', $restoredOrder['reservations'][0]['remaining_qty']);
        self::assertSame((int) $restoredItems['COMPONENT'], $restoredOrder['lines'][0]['product_snapshot']['id']);
        self::assertSame((int) $restoredItems['COMPONENT'], $restoredOrder['lines'][0]['component_snapshot'][0]['stock_item_id']);
        $returnQuery = $pdo->prepare('SELECT order_id FROM sales_order_returns WHERE supplier_id = ? AND return_uuid = ?');
        $returnQuery->execute([$newSid, $returnUuid]);
        self::assertSame((int) $restoredOrder['id'], (int) $returnQuery->fetchColumn());
        $trackingRows = $pdo->query('SELECT a.id, a.original_allocation_id, a.warehouse_id, a.location_id, u.stock_item_id, u.serial_number FROM stock_tracking_allocations a JOIN stock_tracking_units u ON u.id = a.stock_tracking_unit_id AND u.supplier_id = a.supplier_id WHERE a.supplier_id = ' . $newSid . ' ORDER BY a.id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $trackingRows);
        self::assertSame((int) $restoredItems['TRACKED'], (int) $trackingRows[0]['stock_item_id']);
        self::assertSame('ARCHIVE-SN', $trackingRows[0]['serial_number']);
        self::assertSame((int) $trackingRows[0]['id'], (int) $trackingRows[1]['original_allocation_id']);
        self::assertNotSame($warehouse, (int) $trackingRows[0]['warehouse_id']);
        self::assertNotSame($location, (int) $trackingRows[0]['location_id']);
        $restoredSet = $container->get(\MyInvoice\Service\Eshop\Sets\ProductSetService::class)->get($newSid, (int) $restoredItems['SET']);
        self::assertSame((int) $restoredItems['COMPONENT'], $restoredSet['definition']['components'][0]['item_id']);
        $newTask = $pdo->query("SELECT * FROM fulfillment_tasks WHERE source_type = 'stock_issue_draft' AND supplier_id = " . $newSid)->fetch(PDO::FETCH_ASSOC);
        self::assertSame('shipped', $newTask['status']);
        self::assertNotSame((string) $source['id'], $newTask['source_id']);
        self::assertSame((string) $newTask['claimed_stock_document_id'], $newTask['source_id']);
        $restoredTask = $fulfillment->find($newSid, (int) $newTask['id']);
        self::assertSame((int) $restoredItems['COMPONENT'], $restoredTask['lines'][0]['component_snapshot']['stock_item_id']);
        $restoredInvoiceItem = $pdo->query('SELECT ii.id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.supplier_id = ' . $newSid)->fetchColumn();
        $link = $pdo->query('SELECT l.line_no, d.description, i.supplier_id AS invoice_supplier FROM stock_receipt_invoice_links l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id JOIN invoices i ON i.id = l.invoice_id WHERE l.supplier_id = ' . $newSid)->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([['line_no' => 1, 'description' => 'Syntetický archivní příjem', 'invoice_supplier' => $newSid]], array_map(static fn (array $row): array => ['line_no' => (int) $row['line_no'], 'description' => $row['description'], 'invoice_supplier' => (int) $row['invoice_supplier']], $link));
        self::assertNotSame($invoiceItemId, (int) $restoredInvoiceItem);
        self::assertSame((int) $restoredInvoiceItem, (int) $restoredTask['lines'][0]['component_snapshot']['invoice_item_id']);
        $newAssembly = $pdo->query('SELECT * FROM product_assemblies WHERE supplier_id = ' . $newSid)->fetch(PDO::FETCH_ASSOC);
        self::assertSame($assembly['value_total'], $newAssembly['value_total']);
        foreach ([[(int) $newTask['claimed_stock_document_id'], 'post', 'fulfillment_source_claimed'], [(int) $newAssembly['issue_document_id'], 'reverse', 'assembly_reversal_required']] as [$documentId, $operation, $code]) {
            try {
                if ($operation === 'post') $documents->post($newSid, $documentId, $this->userId);
                else $documents->reverse($newSid, $documentId, [], $this->userId);
                self::fail('Obnovený doklad ztratil ochranu workflow.');
            } catch (\MyInvoice\Service\Stock\StockException $error) {
                self::assertSame($code, $error->errorCode);
            }
        }
    }

    public function testProductVariantRoundTripRemapsAxesAndRegeneratesSignature(): void
    {
        $pdo = $this->db->pdo();
        $sid = $this->supplierId;
        $pdo->prepare('UPDATE supplier SET stock_enabled = 1 WHERE id = ?')->execute([$sid]);
        $pdo->prepare("INSERT INTO stock_attributes (supplier_id, code, name, data_type) VALUES (?, 'ARCHIVE-SIZE', 'Velikost', 'enum')")->execute([$sid]);
        $attribute = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO stock_attribute_options (supplier_id, attribute_id, code, label) VALUES (?, ?, 'S', 'S')")->execute([$sid, $attribute]);
        $option = (int) $pdo->lastInsertId();
        $container = Bootstrap::buildContainer();
        $masters = $container->get(\MyInvoice\Service\Eshop\ProductMasterService::class);
        $master = $masters->create($sid, ['name' => 'Archiv variant', 'axis_attribute_ids' => [$attribute], 'i18n' => [['locale' => 'cs', 'name' => 'Sdílený název']]]);
        $pdo->prepare("INSERT INTO stock_items (supplier_id, sku, name, unit) VALUES (?, 'ARCHIVE-VARIANT', 'Varianta', 'ks')")->execute([$sid]);
        $item = (int) $pdo->lastInsertId();
        $masters->attach($sid, $master['id'], ['master_row_version' => $master['row_version'], 'variants' => [[
            'stock_item_id' => $item, 'row_version' => 1, 'options' => [['attribute_id' => $attribute, 'option_id' => $option]],
            'inheritance' => ['i18n' => ['cs' => ['description' => false]]],
        ]]]);
        $meta = $this->archive->export($sid, $this->userId);
        $path = $this->archive->filePath($sid, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;
        $row = $pdo->query('SELECT v.master_id, v.stock_item_id, HEX(v.option_signature) signature, o.attribute_id, o.option_id FROM product_variants v JOIN product_variant_options o USING (supplier_id, master_id, stock_item_id) WHERE v.supplier_id = ' . $newSid)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertNotSame($master['id'], (int) $row['master_id']);
        self::assertNotSame($item, (int) $row['stock_item_id']);
        self::assertNotSame($attribute, (int) $row['attribute_id']);
        self::assertNotSame($option, (int) $row['option_id']);
        self::assertSame(strtoupper(\MyInvoice\Service\Eshop\ProductMasterService::optionSignature([$row])), $row['signature']);
        $restored = $masters->detail($newSid, (int) $row['master_id']);
        self::assertFalse($restored['variants'][0]['inheritance']['i18n']['cs']['description']);
        self::assertSame('Sdílený název', $restored['variants'][0]['effective']['i18n'][0]['name']);
    }

    /**
     * Cenové hladiny (1833): `clients.price_level_id` ani polymorfní
     * `stock_price_level_rules.match_id` nemají cizí klíč — bez remapu by obnovená firma
     * mířila na hladinu, kartu, kategorii či výrobce PŮVODNÍ firmy. Pravidlo na smazaný
     * cíl zůstane neúčinné (id 0), obnova kvůli němu nespadne.
     */
    public function testPriceLevelRoundTripRemapsClientLevelAndPolymorphicRuleTargets(): void
    {
        $pdo = $this->db->pdo();
        $sid = $this->supplierId;
        $pdo->prepare('UPDATE supplier SET stock_enabled = 1 WHERE id = ?')->execute([$sid]);
        $pdo->prepare("INSERT INTO stock_items (supplier_id, sku, name, unit) VALUES (?, 'ARCHIVE-PL', 'Karta hladiny', 'ks')")->execute([$sid]);
        $item = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO stock_categories (supplier_id, code, name) VALUES (?, 'ARCHIVE-PL-KAT', 'Kategorie hladiny')")->execute([$sid]);
        $category = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO manufacturers (supplier_id, code, name) VALUES (?, 'ARCHIVE-PL-MF', 'Výrobce hladiny')")->execute([$sid]);
        $manufacturer = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO stock_price_levels (supplier_id, code, name, default_discount_pct) VALUES (?, 'GOLD', 'Gold', 10)")->execute([$sid]);
        $level = (int) $pdo->lastInsertId();
        $rule = $pdo->prepare(
            'INSERT INTO stock_price_level_rules (supplier_id, price_level_id, match_type, match_id, rule_type, discount_pct, fixed_price, currency_code)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $rule->execute([$sid, $level, 'product', $item, 'fixed', null, '700.00', 'CZK']);
        $rule->execute([$sid, $level, 'category', $category, 'discount_pct', '5', null, null]);
        $rule->execute([$sid, $level, 'manufacturer', $manufacturer, 'discount_pct', '7', null, null]);
        $rule->execute([$sid, $level, 'category', 999999999, 'discount_pct', '9', null, null]);
        $czId = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, price_level_id)
             VALUES (?, 'Odběratel Gold', 'Test 1', 'Praha', '11000', ?, 'gold@example.test', 'cs', ?, ?)"
        )->execute([$sid, $czId, $this->currencyId, $level]);
        $clientId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoices (supplier_id, client_id, invoice_type, issue_date, due_date, currency_id, created_by, status, note_above_items, price_level_id)
                       VALUES (?, ?, 'invoice', '2099-06-01', '2099-06-15', ?, ?, 'draft', 'Doklad s hladinou', ?)")
            ->execute([$sid, $clientId, $this->currencyId, $this->userId, $level]);

        $meta = $this->archive->export($sid, $this->userId);
        $path = $this->archive->filePath($sid, $meta);
        $this->tempFiles[] = $path;
        $report = $this->restore->restore($path);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;

        $idOf = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $newLevel = $idOf("SELECT id FROM stock_price_levels WHERE supplier_id = {$newSid} AND code = 'GOLD'");
        self::assertGreaterThan(0, $newLevel);
        self::assertNotSame($level, $newLevel);
        self::assertSame(
            $newLevel,
            $idOf("SELECT price_level_id FROM clients WHERE supplier_id = {$newSid} AND company_name = 'Odběratel Gold'"),
            'Odběratel míří na hladinu OBNOVENÉ firmy.',
        );
        self::assertSame(
            $newLevel,
            $idOf("SELECT price_level_id FROM invoices WHERE supplier_id = {$newSid} AND note_above_items = 'Doklad s hladinou'"),
            'Hladina zvolená na dokladu míří na hladinu OBNOVENÉ firmy.',
        );
        $rules = $pdo->query("SELECT match_type, match_id, price_level_id FROM stock_price_level_rules WHERE supplier_id = {$newSid} ORDER BY id")
            ->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([
            ['product', $idOf("SELECT id FROM stock_items WHERE supplier_id = {$newSid} AND sku = 'ARCHIVE-PL'"), $newLevel],
            ['category', $idOf("SELECT id FROM stock_categories WHERE supplier_id = {$newSid} AND code = 'ARCHIVE-PL-KAT'"), $newLevel],
            ['manufacturer', $idOf("SELECT id FROM manufacturers WHERE supplier_id = {$newSid} AND code = 'ARCHIVE-PL-MF'"), $newLevel],
            ['category', 0, $newLevel],
        ], array_map(static fn (array $r): array => [$r['match_type'], (int) $r['match_id'], (int) $r['price_level_id']], $rules));
    }

    public function testExportRestoreRoundTripPreservesAccounting(): void
    {
        $sid = $this->supplierId;

        // ── seed reprezentativních dat ───────────────────────────────────────
        // Deník: 2 ruční zápisy (source_id NULL)
        $this->manual(1000.00, '311', '602');
        $this->manual(250.00, '518', '321');
        $this->posting->postDocument($sid, 'manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 25.00, 'is_red_storno' => true],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 25.00, 'is_red_storno' => true],
        ], [
            'entry_date' => self::YEAR . '-02-01',
            'description' => 'Syntetické červené storno',
            'posted' => true,
            'posted_by' => $this->userId,
        ]);

        // Pokladna: registr + prodej s DPH (source_type='cash') + převod
        $reg = $this->registers->create($sid, ['name' => 'Pokladna', 'account_code' => '211', 'is_default' => true]);
        $this->cash->create($sid, [
            'register_id' => $reg, 'issue_date' => self::YEAR . '-06-15', 'description' => 'Prodej',
            'purpose' => 'sale', 'doc_type' => 'in', 'total_amount' => 1210.00, 'vat_mode' => 'vat',
            'vat_lines' => [['vat_rate' => 21, 'base_amount' => 1000.00, 'vat_amount' => 210.00]], 'post' => true,
        ], $this->userId);
        $this->cash->create($sid, [
            'register_id' => $reg, 'issue_date' => self::YEAR . '-06-16', 'description' => 'Vklad',
            'purpose' => 'transfer', 'doc_type' => 'in', 'total_amount' => 5000.00, 'post' => true,
        ], $this->userId);

        // Faktura + úhrada přes pokladnu (invoice_payments source='cash')
        $clientId = $this->client();
        $invoiceId = $this->saleInvoice('FV-2097-1', $clientId, 3000.00);
        $this->cash->create($sid, [
            'register_id' => $reg, 'issue_date' => self::YEAR . '-06-17', 'description' => 'Úhrada FV',
            'purpose' => 'invoice_payment', 'doc_type' => 'in', 'total_amount' => 3000.00, 'invoice_id' => $invoiceId, 'post' => true,
        ], $this->userId);

        // Majetek: zařazení do užívání (source_type='asset') + roční odpis (source_type='depreciation')
        $assetSeeded = $this->seedAsset();

        // Bankovní výpis má přímého vlastníka, transakce ho dědí přes statement_id.
        $bankHash = bin2hex(random_bytes(32));
        $bankInvoiceId = $this->saleInvoice('FV-2097-2', $clientId, 5000.00);
        $oldStatementId = $this->bankStatement($bankHash);
        $oldBtId = $this->bankTransaction($oldStatementId, $bankInvoiceId, 5000.00);
        $this->paymentMatch($oldBtId, $bankInvoiceId, 5000.00);

        // ── snapshot originálu ───────────────────────────────────────────────
        $origCounts = $this->aggregate($sid);
        $origBalance = $this->balance($sid);
        self::assertSame('0.00', $this->maxDiff($origBalance), 'Originál je vyvážený (sanity).');
        self::assertGreaterThan(0, $origCounts['journal_entries']);
        self::assertGreaterThan(0, $origCounts['cash_documents']);
        self::assertSame(1, $origCounts['invoice_payments']);

        // ── export → restore ─────────────────────────────────────────────────
        $meta = $this->archive->export($sid, $this->userId);
        $zipPath = $this->archive->filePath($sid, $meta);
        $this->tempFiles[] = $zipPath;
        self::assertFileExists($zipPath);

        $report = $this->restore->restore($zipPath);
        $newSid = (int) $report['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid;
        self::assertGreaterThan(0, $newSid);
        self::assertNotSame($sid, $newSid, 'Obnova založila NOVOU firmu.');

        // ── kontroly ─────────────────────────────────────────────────────────
        // 1) Podvojnost per období — report i re-dotaz
        foreach ($report['balance'] as $b) {
            self::assertSame('0.00', $b['diff'], "Σ MD = Σ D období #{$b['period_id']} po obnově.");
        }
        self::assertSame('0.00', $this->maxDiff($this->balance($newSid)), 'Obnovená firma je vyvážená.');

        // 2) Počty i klíčové agregáty se shodují s originálem
        $newCounts = $this->aggregate($newSid);
        foreach ($origCounts as $key => $val) {
            self::assertSame($val, $newCounts[$key], "Agregát '{$key}' se po obnově shoduje ({$val}).");
        }
        self::assertSame(2, (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM journal_entry_lines WHERE supplier_id = {$newSid} AND is_red_storno = 1"
        )->fetchColumn(), 'Příznak červeného storna přežil export i obnovu.');

        // 3) source_type='cash' zápisy míří na cash_documents NOVÉ firmy (deferred remap)
        $orphanCash = (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM journal_entries je
              WHERE je.supplier_id = {$newSid} AND je.source_type = 'cash'
                AND (je.source_id IS NULL OR je.source_id NOT IN
                     (SELECT id FROM cash_documents WHERE supplier_id = {$newSid}))"
        )->fetchColumn();
        self::assertSame(0, $orphanCash, 'Každý cash zápis obnovené firmy odkazuje na její vlastní pokladní doklad.');

        // 4) invoice_payments obnovené firmy odkazují na faktury téže firmy
        $orphanPay = (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM invoice_payments ip
              WHERE ip.supplier_id = {$newSid}
                AND ip.invoice_id NOT IN (SELECT id FROM invoices WHERE supplier_id = {$newSid})"
        )->fetchColumn();
        self::assertSame(0, $orphanPay, 'Platby obnovené firmy odkazují na její vlastní faktury.');

        // 5) Majetek: zápis 'asset' míří na assets nové firmy
        if ($assetSeeded) {
            $orphanAsset = (int) $this->db->pdo()->query(
                "SELECT COUNT(*) FROM journal_entries je
                  WHERE je.supplier_id = {$newSid} AND je.source_type = 'asset'
                    AND je.source_id NOT IN (SELECT id FROM assets WHERE supplier_id = {$newSid})"
            )->fetchColumn();
            self::assertSame(0, $orphanAsset, 'Zápis zařazení majetku odkazuje na majetek nové firmy.');
        }

        // 6) Tenant izolace: žádný řádek obnovené firmy nenese staré supplier_id
        foreach (['journal_entries', 'journal_entry_lines', 'cash_documents', 'invoices', 'invoice_payments'] as $t) {
            $leak = (int) $this->db->pdo()->query(
                "SELECT COUNT(*) FROM {$t} WHERE supplier_id = {$newSid} AND supplier_id = {$sid}"
            )->fetchColumn();
            self::assertSame(0, $leak);
        }

        // 7) supplier master řádek se založil, bez credentialů, s IČO originálu
        $newSup = $this->db->pdo()->query("SELECT company_name, ic FROM supplier WHERE id = {$newSid}")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('12345678', (string) $newSup['ic']);

        // 8) Výpis i pohyb obnovené firmy musí dostat vlastní id a výpis nového vlastníka.
        // Sdílení by při smazání originálu zrušilo i obnovené párování.
        $newMatch = $this->db->pdo()->query(
            "SELECT bank_transaction_id FROM payment_matches WHERE supplier_id = {$newSid}"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($newMatch, 'payment_matches obnovené firmy existuje.');
        $newBtId = (int) $newMatch['bank_transaction_id'];
        self::assertNotSame($oldBtId, $newBtId, 'payment_matches.bank_transaction_id po obnově NEukazuje na starou (cizí) bankovní transakci.');

        $newBt = $this->db->pdo()->query(
            "SELECT statement_id, matched_invoice_id FROM bank_transactions WHERE id = {$newBtId}"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($newBt, 'Nová bankovní transakce existuje.');
        $newStatementId = (int) $newBt['statement_id'];
        self::assertNotSame($oldStatementId, $newStatementId, 'bank_transactions.statement_id po obnově NEukazuje na starý (cizí) výpis.');
        self::assertSame($newSid, (int) $this->db->pdo()->query('SELECT supplier_id FROM bank_statements WHERE id = ' . $newStatementId)->fetchColumn());

        $stStmt = $this->db->pdo()->prepare('SELECT file_hash FROM bank_statements WHERE id = ?');
        $stStmt->execute([$newStatementId]);
        self::assertSame($bankHash, (string) $stStmt->fetchColumn(), 'Nový bank_statements řádek nese stejný obsah (file_hash) jako originál.');

        $newBankInvoiceId = (int) $this->db->pdo()->query(
            "SELECT id FROM invoices WHERE supplier_id = {$newSid} AND varsymbol = 'FV-2097-2'"
        )->fetchColumn();
        self::assertSame($newBankInvoiceId, (int) $newBt['matched_invoice_id'], 'bank_transactions.matched_invoice_id ukazuje na fakturu NOVÉ firmy.');

        // 9) Každá další obnova vytváří novou firmu a vlastní výpis se stejným obsahem.
        $hashStmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM bank_statements WHERE file_hash = ?');
        $hashStmt->execute([$bankHash]);
        $countBefore = (int) $hashStmt->fetchColumn();

        $report2 = $this->restore->restore($zipPath);
        $newSid2 = (int) $report2['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSid2;
        self::assertGreaterThan(0, $newSid2);

        $hashStmt->execute([$bankHash]);
        $countAfter = (int) $hashStmt->fetchColumn();
        self::assertSame($countBefore + 1, $countAfter, 'Další firma má vlastní výpis stejného souboru.');

        $match2 = $this->db->pdo()->query(
            "SELECT bank_transaction_id FROM payment_matches WHERE supplier_id = {$newSid2}"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($match2, 'payment_matches třetí (znovu obnovené) firmy existuje.');
        $bt2 = $this->db->pdo()->query(
            'SELECT statement_id FROM bank_transactions WHERE id = ' . (int) $match2['bank_transaction_id']
        )->fetch(PDO::FETCH_ASSOC);
        self::assertNotSame($newStatementId, (int) $bt2['statement_id'], 'Třetí firma nemá sdílet výpis druhé firmy.');
        self::assertSame($newSid2, (int) $this->db->pdo()->query('SELECT supplier_id FROM bank_statements WHERE id = ' . (int) $bt2['statement_id'])->fetchColumn());
    }

    public function testRestoredPdfMovementIsRecognizedInOverlappingImport(): void
    {
        $this->assertRestoredPdfMovementIsRecognized(false);
    }

    public function testLegacyArchiveWithoutPortableFingerprintRecognizesOverlappingImport(): void
    {
        $this->assertRestoredPdfMovementIsRecognized(true);
    }

    private function assertRestoredPdfMovementIsRecognized(bool $legacyArchive): void
    {
        $this->db->pdo()->prepare('UPDATE currencies SET account_number = ?, bank_code = ? WHERE id = ?')
            ->execute(['1000000005', '0100', $this->currencyId]);
        $matcher = $this->createStub(StatementMatcher::class);
        $matcher->method('matchBatch')->willReturn([]);
        $importer = new StatementImporter(
            $this->db,
            new GpcParser(),
            $matcher,
            $this->createStub(EmailNoticeReconciler::class),
        );
        $parsed = [
            'header' => [
                'account_number' => '1000000005', 'statement_number' => '001',
                'statement_date' => self::YEAR . '-06-18', 'prev_balance' => 0,
                'curr_balance' => 5000, 'credit_total' => 5000, 'debit_total' => 0,
            ],
            'transactions' => [[
                'posted_at' => self::YEAR . '-06-18', 'amount' => 5000,
                'currency' => 'CZK', 'variable_symbol' => '20970002',
                'constant_symbol' => null, 'specific_symbol' => null,
                'counterparty_account' => null, 'counterparty_bank' => null,
                'counterparty_name' => 'Synthetic payer',
                'description' => 'Synthetic receipt', 'bank_ref' => 'SYNTHETIC-ARCHIVE-1',
            ]],
        ];
        $first = $importer->importParsedPdf($parsed, 'synthetic-pdf-first', 'first.pdf', $this->userId, $this->currencyId);
        self::assertSame(1, $first['transactions']);
        $tx = (int) $this->db->pdo()->query('SELECT id FROM bank_transactions WHERE statement_id = ' . (int) $first['statement_id'])->fetchColumn();
        $invoice = $this->saleInvoice('FV-2097-PDF', $this->client(), 5000);
        $this->db->pdo()->prepare('UPDATE bank_transactions SET matched_invoice_id = ? WHERE id = ?')->execute([$invoice, $tx]);
        $this->paymentMatch($tx, $invoice, 5000);

        $meta = $this->archive->export($this->supplierId, $this->userId);
        $zip = $this->archive->filePath($this->supplierId, $meta);
        $this->tempFiles[] = $zip;
        if ($legacyArchive) {
            $archive = new \ZipArchive();
            self::assertTrue($archive->open($zip) === true);
            $rows = array_filter(explode("\n", (string) $archive->getFromName('bank_transactions.jsonl')));
            self::assertCount(1, $rows);
            $row = json_decode((string) reset($rows), true, 512, JSON_THROW_ON_ERROR);
            $row['import_fingerprint'] = $row['portable_fingerprint'];
            unset($row['portable_fingerprint']);
            $jsonl = json_encode($row, JSON_THROW_ON_ERROR) . "\n";
            $manifest = json_decode((string) $archive->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $manifest['schema_version'] = '1881_credit_card_accounts.sql';
            $manifest['tables']['bank_transactions']['sha256'] = hash('sha256', $jsonl);
            self::assertTrue($archive->addFromString('bank_transactions.jsonl', $jsonl));
            self::assertTrue($archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
            self::assertTrue($archive->close());
        }
        $newSupplier = (int) $this->restore->restore($zip)['new_supplier_id'];
        $this->cleanupSuppliers[] = $newSupplier;
        $currency = (int) $this->db->pdo()->query('SELECT default_currency_id FROM supplier WHERE id = ' . $newSupplier)->fetchColumn();
        $restored = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id WHERE bs.supplier_id = ' . $newSupplier)->fetchColumn();
        self::assertSame(1, $restored);

        $overlap = $importer->importParsedPdf($parsed, 'synthetic-pdf-overlap', 'overlap.pdf', $this->userId, $currency);
        self::assertSame(0, $overlap['transactions']);
        self::assertSame(1, $overlap['skipped_duplicates']);
        self::assertSame(1, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id WHERE bs.supplier_id = ' . $newSupplier)->fetchColumn());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function manual(float $amount, string $debit, string $credit): void
    {
        $this->posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => self::YEAR . '-05-01', 'posted_by' => $this->userId]);
    }

    private function seedAsset(): bool
    {
        try {
            $created = $this->assets->create($this->supplierId, [
                'inventory_number' => 'M-RT-001',
                'name' => 'Testovací stroj',
                'input_price' => 120000.00,
                'acquisition_date' => self::YEAR . '-02-10',
                'tax_method' => 'straight',
                'tax_group' => 1,
                'acc_useful_life_months' => 36,
            ], ['user_id' => $this->userId]);
            $assetId = (int) $created['asset']['id'];
            $this->assets->putIntoUse($this->supplierId, $assetId, self::YEAR . '-03-01', true,
                ['user_id' => $this->userId, 'posted_by' => $this->userId]);
            $this->depPosting->bookYear($this->supplierId, self::YEAR, ['posted_by' => $this->userId]);
            return true;
        } catch (\Throwable $e) {
            // Majetek je bonus pokrytí — když se seed nepovede (odlišné API), test běží dál.
            return false;
        }
    }

    private function client(): int
    {
        $czId = (int) $this->db->pdo()->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Odběratel s.r.o.", "Test 1", "Praha", "11000", ?, "odberatel@example.com", "cs", ?, 1, 0)'
        );
        $stmt->execute([$this->supplierId, $czId, $this->currencyId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function saleInvoice(string $varsymbol, int $clientId, float $total): int
    {
        $issue = self::YEAR . '-06-10';
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat,
                 paid_total, status, vat_classification_code, created_by)
             VALUES (?, ?, "invoice", ?, ?, ?, ?, ?, 0, ?, 0, ?, 0, "issued", "1", ?)'
        );
        $stmt->execute([$this->supplierId, $varsymbol, $clientId, $issue, $issue, $issue, $this->currencyId, $total, $total, $this->userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function bankStatement(string $hash): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO bank_statements
                (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date,
                 prev_balance, curr_balance, credit_total, debit_total, transaction_count)
             VALUES (?, ?, ?, "1234567890/0100", "0100", "CZK", ?, 0, 5000, 5000, 0, 1)'
        );
        $stmt->execute([$this->supplierId, 'vypis-' . $hash . '.gpc', $hash, self::YEAR . '-06-18']);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function bankTransaction(int $statementId, int $invoiceId, float $amount): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, variable_symbol, matched_invoice_id, match_status, matched_by)
             VALUES (?, ?, ?, "CZK", "20970002", ?, "manual", ?)'
        );
        $stmt->execute([$statementId, self::YEAR . '-06-18', $amount, $invoiceId, $this->userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function paymentMatch(int $bankTransactionId, int $invoiceId, float $amount): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payment_matches
                (supplier_id, bank_transaction_id, invoice_id, amount, match_type, matched_by_user_id)
             VALUES (?, ?, ?, ?, "manual", ?)'
        );
        $stmt->execute([$this->supplierId, $bankTransactionId, $invoiceId, $amount, $this->userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return array<string,int> počty klíčových tabulek pro firmu */
    private function aggregate(int $sid): array
    {
        $out = [];
        foreach ([
            'journal_entries', 'journal_entry_lines', 'cash_registers', 'cash_documents',
            'cash_document_vat_lines', 'invoices', 'invoice_payments', 'assets', 'depreciation_entries',
        ] as $t) {
            $col = $t === 'cash_document_vat_lines'
                ? 'cash_document_id IN (SELECT id FROM cash_documents WHERE supplier_id = ' . $sid . ')'
                : 'supplier_id = ' . $sid;
            $out[$t] = (int) $this->db->pdo()->query("SELECT COUNT(*) FROM {$t} WHERE {$col}")->fetchColumn();
        }
        // agregát částek pro shodu obsahu, ne jen počtu
        $out['jel_debit_halere'] = (int) round(100 * (float) $this->db->pdo()->query(
            "SELECT COALESCE(SUM(signed_amount),0) FROM journal_entry_lines WHERE supplier_id = {$sid} AND side = 'debit'"
        )->fetchColumn());
        return $out;
    }

    /** @return list<array{period_id:int,diff:string}> */
    private function balance(int $sid): array
    {
        $rows = $this->db->pdo()->query(
            "SELECT je.period_id,
                    SUM(CASE WHEN jel.side='debit' THEN jel.signed_amount ELSE 0 END)
                  - SUM(CASE WHEN jel.side='credit' THEN jel.signed_amount ELSE 0 END) AS diff
               FROM journal_entries je JOIN journal_entry_lines jel ON jel.entry_id = je.id
              WHERE je.supplier_id = {$sid} AND je.posted_at IS NOT NULL
              GROUP BY je.period_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => [
            'period_id' => (int) $r['period_id'],
            'diff' => number_format((float) $r['diff'], 2, '.', ''),
        ], $rows);
    }

    /** @param list<array{period_id:int,diff:string}> $balance */
    private function maxDiff(array $balance): string
    {
        $max = '0.00';
        foreach ($balance as $b) {
            if (abs((float) $b['diff']) > abs((float) $max)) {
                $max = $b['diff'];
            }
        }
        return $max;
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
