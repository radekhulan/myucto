<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Service\Import\PurchaseInvoiceInboxScanner;
use MyInvoice\Tests\Integration\Stock\StockTestCase;

final class PurchaseInboxAiRetryTest extends StockTestCase
{
    private const PDF = "%PDF-1.4\n% Syntetický dodací list bez cen\n%%EOF\n";

    private string $inbox = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->inbox = sys_get_temp_dir() . '/myucto-inbox-retry-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->inbox, 0700));
        $this->writePdf('dodaci-list.pdf', self::PDF);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->inbox !== '' && is_dir($this->inbox)) {
                foreach (glob($this->inbox . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($this->inbox);
            }
        }
    }

    public function testInvalidExtractionIsCountedAndDoesNotRetryAnUnchangedPdf(): void
    {
        $supplier = $this->configuredSupplier();
        $otherSupplier = $this->configuredSupplier();
        $extractor = $this->createMock(AiPdfExtractor::class);
        $extractor->expects(self::exactly(3))->method('extractAndCreate')->willReturn([
            'ok' => false, 'source' => 'ai_invalid', 'error' => 'Chybí jednotková cena.',
        ]);
        $scanner = $this->scanner($extractor);

        $first = $scanner->scan($supplier, $this->userId);
        self::assertSame(1, $first['failed']);
        self::assertSame('failed', $first['details'][0]['status']);
        self::assertStringContainsString('Chybí jednotková cena.', $first['details'][0]['reason']);

        rename($this->inbox . '/dodaci-list.pdf', $this->inbox . '/prejmenovano.pdf');
        $unchanged = $this->scanner($extractor)->scan($supplier, $this->userId);
        self::assertSame(1, $unchanged['skipped']);
        self::assertStringContainsString('nezměněné PDF', $unchanged['details'][0]['reason']);
        self::assertSame(1, $scanner->scan($otherSupplier, $this->userId)['failed']);

        $this->writePdf('prejmenovano.pdf', self::PDF . "% doplněná data\n");
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['failed']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['wrong_tenant'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['vendor_is_tenant'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['changed_duplicate'])]
    public function testConflictDoesNotScheduleAnotherAttempt(string $source): void
    {
        $supplier = $this->configuredSupplier();
        $extractor = $this->createMock(AiPdfExtractor::class);
        $extractor->expects(self::once())->method('extractAndCreate')->willReturn(['ok' => false, 'source' => $source]);
        $scanner = $this->scanner($extractor);
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['failed']);
        self::assertSame([1, null], $this->savedAttempt($supplier));
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['skipped']);
    }

    public function testTemporaryFailureBacksOffAndSuccessClearsTheAttempts(): void
    {
        $supplier = $this->configuredSupplier();
        $extractor = $this->createMock(AiPdfExtractor::class);
        $failure = ['ok' => false, 'source' => 'ai_failed', 'error' => 'Poskytovatel dočasně nedostupný.'];
        $extractor->expects(self::exactly(3))->method('extractAndCreate')->willReturn(
            $failure,
            $failure,
            ['ok' => true, 'source' => 'ai', 'purchase_invoice_id' => 999],
        );
        $scanner = $this->scanner($extractor);

        self::assertSame(1, $scanner->scan($supplier, $this->userId)['failed']);
        self::assertSame([1, 30], $this->savedAttempt($supplier));
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['skipped']);

        $this->makeRetryDue($supplier);
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['failed']);
        self::assertSame([2, 120], $this->savedAttempt($supplier));
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['skipped']);

        $this->makeRetryDue($supplier);
        self::assertSame(1, $scanner->scan($supplier, $this->userId)['created']);
        self::assertNull($this->savedAttempt($supplier));
    }

    public function testDryRunAndConcurrentScanDoNotStartAnAiAttempt(): void
    {
        $supplier = $this->configuredSupplier();
        $extractor = $this->createMock(AiPdfExtractor::class);
        $extractor->expects(self::never())->method('extractAndCreate');
        $scanner = $this->scanner($extractor);

        self::assertSame(1, $scanner->scan($supplier, $this->userId, dryRun: true)['skipped']);
        self::assertNull($this->savedAttempt($supplier));

        $other = Connection::withoutSharedTestConnection(fn () => new Connection($this->container->get(Config::class)));
        $lockName = NamedLockName::for($other, 'purchase_inbox_ai', $supplier . ':' . hash('sha256', self::PDF));
        $lock = $other->pdo()->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        self::assertSame(1, (int) $lock->fetchColumn());
        try {
            self::assertSame(1, $scanner->scan($supplier, $this->userId)['skipped']);
            self::assertNull($this->savedAttempt($supplier));
        } finally {
            $other->pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            $other->close();
        }
    }

    /**
     * Fotka v podatelně jde do AI jako převedené PDF, ale identitou dokladu i pokusů zůstává soubor z inboxu:
     * kontrola změny souboru během skenu porovnává původní bajty fotky (převedené PDF má jiný otisk).
     */
    public function testPhotoGoesToAiAsPdfWithIdentityOfTheInboxFile(): void
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
            self::markTestSkipped('GD není dostupné, fotku nelze vyrobit ani převést.');
        }
        unlink($this->inbox . '/dodaci-list.pdf');
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $this->writePdf('uctenka.jpg', $jpeg);
        $sha = hash('sha256', $jpeg);
        $supplier = $this->configuredSupplier();
        $extractor = $this->createMock(AiPdfExtractor::class);
        $extractor->expects(self::once())->method('extractAndCreate')->with(
            $supplier, $this->userId, self::stringStartsWith('%PDF'), null, 'uctenka.pdf',
            self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), $sha,
        )->willReturn(['ok' => false, 'source' => 'ai_failed', 'error' => 'Poskytovatel dočasně nedostupný.']);

        $result = $this->scanner($extractor)->scan($supplier, $this->userId);

        self::assertSame(1, $result['failed'], json_encode($result['details'], JSON_UNESCAPED_UNICODE));
        $query = $this->db->pdo()->prepare('SELECT attempts FROM purchase_invoice_inbox_ai_attempts WHERE supplier_id = ? AND sha256 = ?');
        $query->execute([$supplier, $sha]);
        self::assertSame(1, (int) $query->fetchColumn(), 'odklad opakování se vede podle otisku fotky z inboxu');
    }

    private function configuredSupplier(): int
    {
        $supplier = $this->createSupplier(stockEnabled: false);
        $this->db->pdo()->prepare('UPDATE supplier SET anthropic_api_key_enc = ? WHERE id = ?')
            ->execute(['synthetic-mock', $supplier]);
        return $supplier;
    }

    private function scanner(AiPdfExtractor $extractor): PurchaseInvoiceInboxScanner
    {
        $config = $this->container->get(Config::class);
        $defaults = $config->all();
        unset($defaults['purchase_invoice']['allowed_exts']);
        return $this->container->make(PurchaseInvoiceInboxScanner::class, [
            'config' => new Config(array_replace_recursive($defaults, [
                'purchase_invoice' => ['inbox_dir' => $this->inbox, 'move_processed_to' => ''],
            ]), $config->dataDir()),
            'aiExtractor' => $extractor,
        ]);
    }

    private function writePdf(string $name, string $bytes): void
    {
        self::assertSame(strlen($bytes), file_put_contents($this->inbox . '/' . $name, $bytes));
    }

    /** @return array{int, ?int}|null */
    private function savedAttempt(int $supplier): ?array
    {
        $query = $this->db->pdo()->prepare(
            'SELECT attempts, TIMESTAMPDIFF(MINUTE, last_attempt_at, retry_after) AS delay_minutes
               FROM purchase_invoice_inbox_ai_attempts WHERE supplier_id = ? AND sha256 = ?'
        );
        $query->execute([$supplier, hash('sha256', self::PDF)]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : [(int) $row['attempts'], $row['delay_minutes'] === null ? null : (int) $row['delay_minutes']];
    }

    private function makeRetryDue(int $supplier): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_inbox_ai_attempts SET retry_after = UTC_TIMESTAMP() - INTERVAL 1 SECOND
              WHERE supplier_id = ? AND sha256 = ?'
        )->execute([$supplier, hash('sha256', self::PDF)]);
    }
}
