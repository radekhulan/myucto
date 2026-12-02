<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemLoanPlanService;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\Obligations\OtherItemForecastService;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class OtherItemLoanPlanServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private OtherItemLoanPlanService $plans;
    private OtherItemService $items;
    private DocumentStorage $storage;
    private int $supplierId;
    private int $otherSupplierId;
    private int $sourceId;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        $this->plans = $container->get(OtherItemLoanPlanService::class);
        $this->items = $container->get(OtherItemService::class);
        $this->storage = $container->get(DocumentStorage::class);
        $this->pdo->beginTransaction();
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->otherSupplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->sourceId = $this->document($this->supplierId, 'company');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testPreviewAndReplayPreserveDatesSourceAndUnknownAmountsWithoutPosting(): void
    {
        $input = ['source_document_id' => $this->sourceId, 'rows' => [
            $this->row('2098-02-02', 'principal', 100),
            $this->row('2098-02-27', 'interest', 5.23, 'estimate'),
            $this->row('2098-02-27', 'fee', 0),
            $this->row('2098-03-02', 'principal', null, 'unknown'),
        ]];
        $preview = $this->plans->import($this->supplierId, $input, null);
        self::assertSame([true, 1, 4, 0, 1, 1, []], array_values(array_intersect_key($preview,
            array_fill_keys(['preview', 'created_plans', 'inserted_rows', 'duplicate_rows', 'unknown_rows', 'estimate_rows', 'conflicts'], true))));
        self::assertNull($preview['plans'][0]['id']);
        self::assertSame(0, $this->countForTenant('other_items'));
        self::assertSame(0, $this->countForTenant('other_item_loan_plan_rows'));

        $input['preview'] = false;
        $written = $this->plans->import($this->supplierId, $input, null);
        $id = $written['plans'][0]['id'];
        self::assertIsInt($id);
        self::assertSame('MODEL-12/ABC', $written['plans'][0]['loan_reference']);
        $item = $this->items->get($this->supplierId, $id);
        self::assertSame(['EUR', 'draft', '100.00', null, null, null, '2098-02-02'],
            [$item['currency'], $item['status'], $item['amount'], $item['amount_czk'], $item['exchange_rate'],
                $item['journal_entry_id'], $item['due_on']]);
        self::assertSame(0, $this->countForTenant('journal_entries'));
        $this->expectOtherItemError('loan_plan_only', fn () => $this->items->post($this->supplierId, $id, null));

        $rows = $this->plans->get($this->supplierId, $id)['rows'];
        self::assertSame(['2098-02-02', '2098-02-27', '2098-02-27', '2098-03-02'], array_column($rows, 'due_on'));
        self::assertSame(['documented', 'estimate', 'documented', 'unknown'], array_column($rows, 'quality'));
        self::assertSame([100.0, 5.23, 0.0, null], array_column($rows, 'amount'));
        self::assertSame(array_fill(0, 4, $this->sourceId), array_column($rows, 'source_document_id'));
        $forecast = (new OtherItemForecastService($this->db))->dueBetween($this->supplierId, '2098-02-01', '2098-03-31', 'EUR');
        self::assertSame(['2098-02-02', '2098-02-27'], array_column($forecast, 'due_on'));
        self::assertSame([100.0, 5.23], array_column($forecast, 'remaining'));

        $replay = $this->plans->import($this->supplierId, $input, null);
        self::assertSame(0, $replay['created_plans']);
        self::assertSame(0, $replay['inserted_rows']);
        self::assertSame(4, $replay['duplicate_rows']);
        self::assertSame($id, $replay['plans'][0]['id']);

        $additional = $this->row('2098-04-02', 'principal', 22.33);
        $append = $this->plans->import($this->supplierId, [...$input, 'rows' => [$additional, ...$input['rows']]], null);
        self::assertSame([$id, 'MODEL-12/ABC', 122.33, 5], array_values($append['plans'][0]));
        self::assertSame(1, $append['inserted_rows']);
        self::assertSame(1, $this->countForTenant('other_items'));
        self::assertSame(5, $this->countForTenant('other_item_loan_plan_rows'));
        self::assertSame(0, $this->countForTenant('journal_entries'));
    }

    public function testConflictingReplayAndForeignSourcesAreRefused(): void
    {
        $input = ['source_document_id' => $this->sourceId, 'preview' => false, 'rows' => [$this->row('2098-02-02', 'principal', 100)]];
        $written = $this->plans->import($this->supplierId, $input, null);
        $id = $written['plans'][0]['id'];

        $conflict = [...$input, 'rows' => [
            $this->row('2098-02-02', 'principal', 200),
            [...$this->row('2098-02-02', 'principal', 25), 'loan_reference' => 'Z-NEW'],
        ]];
        $preview = $this->plans->import($this->supplierId, [...$conflict, 'preview' => true], null);
        self::assertSame([[
            'loan_reference' => 'MODEL-12/ABC', 'due_on' => '2098-02-02',
            'component' => 'principal', 'reason' => 'different_row',
        ]], $preview['conflicts']);
        $this->expectOtherItemError('loan_plan_import_conflict',
            fn () => $this->plans->import($this->supplierId, $conflict, null));
        self::assertSame(1, $this->countForTenant('other_items'));
        self::assertSame(1, $this->countForTenant('other_item_loan_plan_rows'));

        foreach ([$this->document($this->otherSupplierId, 'company'), $this->document($this->supplierId, 'user')] as $sourceId) {
            $this->expectOtherItemError('loan_plan_source_not_found',
                fn () => $this->plans->import($this->supplierId, [...$input, 'source_document_id' => $sourceId], null));
        }
        $this->expectOtherItemError('not_found', fn () => $this->plans->get($this->otherSupplierId, $id));
        $this->expectOtherItemError('loan_plan_row_invalid',
            fn () => $this->plans->import($this->supplierId,
                [...$input, 'rows' => [$this->row('2098-02-26', 'interest', 0, 'unknown')]], null));
        self::assertSame(1, $this->countForTenant('other_item_loan_plan_rows'));
    }

    public function testImportsTheBoundCompanyCsvWithoutSendingRows(): void
    {
        $csv = "\xef\xbb\xbfÚvěr;Splatnost;Měna;Jistina;Úrok_ODHAD;Poplatek;Celkem;Stav\r\n"
            . "MODEL-X;2098-02-02;EUR;100,00;0,00;0,00;100,00;\"Scénář; ověřit\"\r\n"
            . "MODEL-X;2098-02-03;EUR;0,00;4,75;;4,75;Scénář\r\n"
            . "MODEL-X;2098-02-04;EUR;0,00;5,00;1,00;6,00;Scénář\r\n";
        $stmt = $this->pdo->prepare('SELECT sha256 FROM documents WHERE id = ?');
        $stmt->execute([$this->sourceId]);
        $path = $this->storage->pathFor($this->supplierId, $stmt->fetchColumn(), 'synteticky.csv');
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0770, true);
        try {
            self::assertSame(strlen($csv), file_put_contents($path, $csv));
            $input = ['source_document_id' => $this->sourceId];
            $preview = $this->plans->import($this->supplierId, $input, null);
            self::assertSame([true, 5, 1, 2], [$preview['preview'], $preview['inserted_rows'],
                $preview['unknown_rows'], $preview['estimate_rows']]);
            self::assertSame(0, $this->countForTenant('other_items'));
            $saved = $this->plans->import($this->supplierId, $input + ['preview' => false], null);
            $stored = $this->plans->get($this->supplierId, $saved['plans'][0]['id']);
            self::assertSame([100.0, 4.75, null, 5.0, 1.0], array_column($stored['rows'], 'amount'));
            self::assertSame(0, $this->countForTenant('journal_entries'));

            file_put_contents($path, str_replace('6,00;Scénář', '7,00;Scénář', $csv));
            $this->expectOtherItemError('loan_plan_csv_row', fn () => $this->plans->import($this->supplierId, $input, null));
        } finally {
            if (is_file($path)) unlink($path);
            @rmdir(dirname($path));
            @rmdir(dirname(dirname($path)));
        }
    }

    private function row(string $date, string $component, int|float|null $amount, string $quality = 'documented'): array
    {
        return ['loan_reference' => ' model-12/abc ', 'due_on' => $date, 'component' => $component,
            'amount' => $amount, 'quality' => $quality];
    }

    private function document(int $supplierId, string $scope): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO documents
            (supplier_id, title, filename, original_name, mime_type, size_bytes, sha256, scope)
            VALUES (?, 'Syntetický rozpis', 'synteticky.csv', 'synteticky.csv', 'text/csv', 1, ?, ?)");
        $stmt->execute([$supplierId, hash('sha256', random_bytes(20)), $scope]);
        return (int) $this->pdo->lastInsertId();
    }

    private function countForTenant(string $table): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?");
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    private function expectOtherItemError(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Očekávaná chyba: ' . $code);
        } catch (OtherItemException $error) {
            self::assertSame($code, $error->errorCode);
        }
    }
}
