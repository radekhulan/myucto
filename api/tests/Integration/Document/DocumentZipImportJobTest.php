<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Document;

use DI\Container;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Document\DocumentIngestService;
use MyInvoice\Service\Document\DocumentJobService;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Document\ZipImporter;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Import ZIPu s rozbalením (job `document_zip_import`): soubor větší než limit jednoho
 * dokumentu dřív shodil celý job („Soubor v ZIPu je příliš velký") a nahraný obsah se
 * ztratil. Teď se přeskočí s důvodem v protokolu, ostatní soubory projdou, ZIP zůstane
 * v Dokumentech jako celek a job skončí `completed_with_warnings`.
 */
#[Group('integration')]
final class DocumentZipImportJobTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private Container $container;
    private int $supplierId = 0;
    private int $userId = 0;
    private string $zipPath = '';

    protected function setUp(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ext-zip není dostupné.');
        }
        $container = Bootstrap::buildContainer();
        self::assertInstanceOf(Container::class, $container);
        $this->container = $container;
        $this->db = $container->get(Connection::class);
        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT MIN(id) FROM supplier')?->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT MIN(id) FROM users')?->fetchColumn() ?: 0);
        if ($source === 0 || $this->userId === 0) {
            self::markTestSkipped('Chybí výchozí firma nebo uživatel.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        if ($this->zipPath !== '' && is_file($this->zipPath)) {
            @unlink($this->zipPath);
        }
        if ($this->supplierId > 0) {
            $dir = DocumentStorage::baseDir($this->supplierId);
            if (is_dir($dir)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
                }
                @rmdir($dir);
            }
        }
    }

    public function testOversizedEntryIsSkippedWithReasonAndZipIsKept(): void
    {
        // Záloha se dobře komprimuje (jako skutečná .bak): ZIP je pod limitem, soubor v něm nad ním.
        $jobId = $this->job(['zaloha/StwPh_12345678_2026.bak' => str_repeat('ZALOHA', 700), 'faktura.txt' => 'Faktura 1', 'sub/poznamka.txt' => 'Poznámka']);

        $this->service(2048)->run($jobId);

        $job = $this->jobs()->find($jobId, $this->supplierId);
        self::assertNotNull($job);
        self::assertSame('completed_with_warnings', $job['status'], (string) ($job['last_error'] ?? ''));
        self::assertSame(3, (int) $job['created_count'], 'Dva soubory ze ZIPu a ZIP jako celek.');
        self::assertSame(1, (int) $job['skipped_count']);
        self::assertStringContainsString('Přeskočeno: zaloha/StwPh_12345678_2026.bak', (string) $job['log_text']);
        self::assertStringContainsString('větší než limit jednoho dokumentu', (string) $job['log_text']);
        self::assertStringContainsString('zůstává v uloženém ZIPu zaloha-firmy.zip', (string) $job['log_text']);
        self::assertSame([['name' => 'zaloha/StwPh_12345678_2026.bak', 'reason' => 'file_too_large', 'size' => 4200]], $job['report']['skipped'] ?? null);
        self::assertSame('zaloha-firmy.zip', $job['report']['archive_name'] ?? null);

        $stmt = $this->db->pdo()->prepare('SELECT original_name FROM documents WHERE supplier_id = ? ORDER BY original_name');
        $stmt->execute([$this->supplierId]);
        self::assertSame(['faktura.txt', 'poznamka.txt', 'zaloha-firmy.zip'], $stmt->fetchAll(\PDO::FETCH_COLUMN));
        self::assertFileDoesNotExist($this->zipPath, 'Nahraný ZIP se z fronty jobů přesunul do úložiště.');
    }

    /** ZIP, který je sám nad limitem, uložit nejde: job to řekne a dál nepadá. */
    public function testArchiveOverLimitIsReportedNotFatal(): void
    {
        $jobId = $this->job(['velky.bin' => random_bytes(4096), 'faktura.txt' => 'Faktura 1']);

        $this->service(2048)->run($jobId);

        $job = $this->jobs()->find($jobId, $this->supplierId);
        self::assertSame('completed_with_warnings', $job['status'] ?? null, (string) ($job['last_error'] ?? ''));
        self::assertSame(1, (int) $job['created_count']);
        self::assertSame(['velky.bin', 'zaloha-firmy.zip'], array_column($job['report']['skipped'] ?? [], 'name'));
        self::assertNull($job['report']['archive_name'] ?? null);
        self::assertStringContainsString('ZIP zaloha-firmy.zip se nepodařilo uložit', (string) $job['log_text']);
    }

    public function testZipWithinLimitCompletesWithoutKeepingArchive(): void
    {
        $jobId = $this->job(['faktura.txt' => 'Faktura 1']);

        $this->service(2048)->run($jobId);

        $job = $this->jobs()->find($jobId, $this->supplierId);
        self::assertSame('completed', $job['status'] ?? null, (string) ($job['last_error'] ?? ''));
        self::assertSame(1, (int) $job['created_count']);
        self::assertNull($job['report'] ?? null);
    }

    /** Chunkovaný upload jednoho souboru nad limitem: job neskončí „Hotovo, 1 přeskočeno" bez důvodu. */
    public function testChunkedSingleOverLimitFailsWithReason(): void
    {
        $jobId = $this->stagedJob('single', ['zaloha.lzh' => random_bytes(4096)]);

        $this->service(2048)->run($jobId);

        $job = $this->jobs()->find($jobId, $this->supplierId);
        self::assertSame('failed', $job['status'] ?? null);
        self::assertSame(0, (int) $job['created_count']);
        self::assertSame(1, (int) $job['skipped_count']);
        self::assertStringContainsString('Soubor zaloha.lzh se nenahrál: Soubor je příliš velký', (string) $job['last_error']);
        self::assertStringContainsString('Přeskočeno: zaloha.lzh (0,0 MiB) je větší než limit jednoho dokumentu', (string) $job['log_text']);
        self::assertSame([['name' => 'zaloha.lzh', 'reason' => 'file_too_large', 'size' => 4096]], $job['report']['skipped'] ?? null);
        self::assertDirectoryDoesNotExist(DocumentStorage::baseDir($this->supplierId) . '/_jobs/up-' . $jobId);
    }

    public function testFolderUploadLogsEachSkippedFileAndWarns(): void
    {
        $jobId = $this->stagedJob('folder', ['faktura.txt' => 'Faktura 1', 'velky.bin' => random_bytes(4096), 'chybi.pdf' => null]);

        $this->service(2048)->run($jobId);

        $job = $this->jobs()->find($jobId, $this->supplierId);
        self::assertSame('completed_with_warnings', $job['status'] ?? null, (string) ($job['last_error'] ?? ''));
        self::assertSame(1, (int) $job['created_count']);
        self::assertSame(2, (int) $job['skipped_count']);
        self::assertStringContainsString('Přeskočeno: velky.bin', (string) $job['log_text']);
        self::assertStringContainsString('Přeskočeno: chybi.pdf (Nahraný soubor na serveru chybí', (string) $job['log_text']);
        self::assertSame(['velky.bin', 'chybi.pdf'], array_column($job['report']['skipped'] ?? [], 'name'));
        self::assertSame(['file_too_large', 'missing_upload'], array_column($job['report']['skipped'] ?? [], 'reason'));
    }

    /** @param array<string,?string> $files název => obsah (null = soubor ve stagingu chybí) */
    private function stagedJob(string $mode, array $files): int
    {
        $jobId = $this->jobs()->create($this->supplierId, 'document_folder_import', [
            'folder_id' => null,
            'chunked' => true,
            'mode' => $mode,
        ], $this->userId);
        $staging = DocumentStorage::baseDir($this->supplierId) . '/_jobs/up-' . $jobId;
        mkdir($staging, 0755, true);
        $manifest = '';
        $i = 0;
        foreach ($files as $name => $content) {
            $staged = $mode === 'single' ? 'blob' : 'p' . $i++;
            if ($content !== null) {
                file_put_contents($staging . '/' . $staged, $content);
            }
            $manifest .= json_encode(['f' => $staged, 'n' => $name, 'p' => ''], JSON_UNESCAPED_UNICODE) . "\n";
        }
        file_put_contents($staging . '/manifest.jsonl', $manifest);

        return $jobId;
    }

    /** @param array<string,string> $entries */
    private function job(array $entries): int
    {
        $dir = DocumentStorage::baseDir($this->supplierId) . '/_jobs';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->zipPath = $dir . '/import-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $this->jobs()->create($this->supplierId, 'document_zip_import', [
            'zip_path' => $this->zipPath,
            'folder_id' => null,
            'zip_name' => 'zaloha-firmy.zip',
        ], $this->userId);
    }

    /** Služba jobu s limitem jednoho dokumentu `$maxBytes`, jinak jako v aplikaci. */
    private function service(int $maxBytes): DocumentJobService
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'documents.max_file_bytes' ? $maxBytes : $default,
        );
        $storage = new DocumentStorage($config);
        $ingest = $this->container->make(DocumentIngestService::class, [
            'storage' => $storage,
            'zipImporter' => new ZipImporter($storage),
        ]);

        return $this->container->make(DocumentJobService::class, ['ingest' => $ingest, 'storage' => $storage]);
    }

    private function jobs(): ImportJobRepository
    {
        $jobs = $this->container->get(ImportJobRepository::class);
        self::assertInstanceOf(ImportJobRepository::class, $jobs);

        return $jobs;
    }
}
