<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxClient;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxItem;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxJournal;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSource;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxWorker;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionTransferService;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionUploadService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Doklady ze sdíleného disku a jiné firmy: ruční přesun i rozdělení podle odběratele
 * při stažení. Doklad odejde jen do firmy, kam smí uživatel, který rozdělování zapnul,
 * zapisovat příchozí doklady, a soubor v cloudu se archivuje i z cílové firmy.
 */
#[Group('integration')]
final class CloudDistributionAcrossSuppliersTest extends TestCase
{
    private ContainerInterface $container;
    private PDO $pdo;
    private int $userId;
    private int $drive;
    private int $other;
    private string $otherIc;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php missing');
        }
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->pdo->beginTransaction();

        $role = $this->role(['documents.inbox']);
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
                             VALUES (?, 'disabled-test-password', 'Synthetic cloud user', ?, 'cs', 1)")
            ->execute(['cloud-' . bin2hex(random_bytes(6)) . '@example.invalid', $role]);
        $this->userId = (int) $this->pdo->lastInsertId();
        $this->drive = $this->supplier('Synthetic Cloud Holding', '97' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT));
        $this->otherIc = '96' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->other = $this->supplier('Synthetic Cloud Client', $this->otherIc);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->files as $path) {
            if (is_file($path)) @unlink($path);
        }
    }

    public function testMovedCloudDocumentIsArchivedAfterTargetProcessesIt(): void
    {
        $created = $this->container->get(PurchaseInvoiceSubmissionUploadService::class)
            ->submitBytes($this->pdf('Cloud presun ' . bin2hex(random_bytes(4))), 'cloud.pdf', $this->drive, null, 'cloud');
        $this->track($created['submission']);
        self::assertNull(PurchaseInvoiceSubmissionTransferService::blockReason($created['submission']), 'Doklad z cloudu jde přesunout.');
        $source = $this->source();
        $journal = $this->container->get(CloudInboxJournal::class);
        $journal->record($source, new CloudInboxItem('cloud-move', 'cloud.pdf', 'rev-1', null, 10, '', 'input'), (int) $created['submission']['id'], null);

        $moved = $this->container->get(PurchaseInvoiceSubmissionTransferService::class)
            ->move((int) $created['submission']['id'], $this->drive, $this->other, $this->userId, null, 'phpunit');
        $target = $this->submissionIn($this->other);
        self::assertNotNull($target);
        $this->track($target);
        self::assertSame((int) $moved['submission']['id'], (int) $target['id']);
        self::assertSame([], $journal->readyToArchive($source), 'Nezpracovaný doklad se nearchivuje.');

        $submissions = $this->container->get(PurchaseInvoiceSubmissionRepository::class);
        self::assertTrue($submissions->claimForManual((int) $target['id'], $this->other));
        self::assertTrue($submissions->complete((int) $target['id'], $this->other, $this->purchaseDraft($this->other), $this->userId, 'manual'));

        $ready = $journal->readyToArchive($source);
        self::assertSame(['cloud-move'], array_column($ready, 'item_id'), 'Soubor se archivuje i z firmy, kam doklad odešel.');
        self::assertSame($this->other, (int) $ready[0]['document_supplier_id']);
    }

    public function testDistributionSendsDocumentToBuyerCompany(): void
    {
        $this->assign($this->drive);
        $this->assign($this->other);

        $result = $this->runWorker($this->pdf('FAKTURA c. 2026201 Odberatel ICO: ' . $this->otherIc), $this->userId);

        self::assertSame(1, $result['received']);
        self::assertSame(1, $result['distributed']);
        $target = $this->submissionIn($this->other);
        self::assertNotNull($target, 'Doklad skončí ve firmě odběratele.');
        $this->track($target);
        self::assertSame('cloud', (string) $target['submitted_via']);
        self::assertNull($this->submissionIn($this->drive));
        $log = $this->pdo->prepare('SELECT target_supplier_id FROM purchase_invoice_cloud_items WHERE supplier_id = ?');
        $log->execute([$this->drive]);
        self::assertSame($this->other, (int) $log->fetchColumn());
    }

    public function testWithoutDistributionDocumentStaysInDriveCompany(): void
    {
        $this->assign($this->drive);
        $this->assign($this->other);

        $result = $this->runWorker($this->pdf('FAKTURA c. 2026202 Odberatel ICO: ' . $this->otherIc), null);

        self::assertSame(0, $result['distributed']);
        $kept = $this->submissionIn($this->drive);
        self::assertNotNull($kept);
        $this->track($kept);
        self::assertNull($this->submissionIn($this->other));
    }

    public function testCompanyWithoutInboxPermissionIsNeverATarget(): void
    {
        $this->assign($this->drive);
        $this->assign($this->other, $this->role(['bank', 'bank.import']));

        $result = $this->runWorker($this->pdf('FAKTURA c. 2026203 Odberatel ICO: ' . $this->otherIc), $this->userId);

        self::assertSame(0, $result['distributed']);
        $kept = $this->submissionIn($this->drive);
        self::assertNotNull($kept, 'Bez práva na příchozí doklady do firmy nesmí nic odejít.');
        $this->track($kept);
        self::assertNull($this->submissionIn($this->other));
    }

    /** @return array<string,mixed> */
    private function runWorker(string $bytes, ?int $distributeUserId): array
    {
        $source = $this->source();
        $file = ['id' => 'remote-' . bin2hex(random_bytes(4)), 'name' => 'faktura.pdf', 'size' => strlen($bytes),
            'headRevisionId' => 'first', 'sha256Checksum' => hash('sha256', $bytes), 'parents' => ['input']];
        $input = ['id' => 'input', 'driveId' => 'shared', 'mimeType' => 'application/vnd.google-apps.folder',
            'capabilities' => ['canListChildren' => true, 'canMoveChildrenWithinDrive' => true]];
        $meta = static fn (array $data): Response => new Response(200, ['ETag' => '"original"'], json_encode($data, JSON_THROW_ON_ERROR));
        $mock = new MockHandler([$meta($input), $meta(['files' => [$file]]), new Response(200, [], $bytes), $meta($file), $meta(['files' => []])]);
        $client = new CloudInboxClient(new Client(['handler' => HandlerStack::create($mock)]), $source, 'synthetic-token');

        return $this->container->get(CloudInboxWorker::class)->run($source, $client, $distributeUserId);
    }

    private function source(): CloudInboxSource
    {
        return CloudInboxSource::fromConfig([
            'supplier_id' => $this->drive, 'provider' => 'google',
            'folder' => 'https://drive.google.com/drive/folders/input', 'archive' => 'archive',
        ]);
    }

    private function purchaseDraft(int $supplierId): int
    {
        $currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn();
        $country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $this->pdo->prepare('INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id,
                main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Synthetic vendor", "Test 1", "Praha", "11000", ?, "vendor@example.invalid", "cs", ?, 0, 1)')
            ->execute([$supplierId, $country, $currency]);
        return $this->container->get(PurchaseInvoiceRepository::class)->createDraft([
            'vendor_id' => (int) $this->pdo->lastInsertId(), 'vendor_invoice_number' => 'CLOUD-MOVE-' . bin2hex(random_bytes(3)),
            'document_kind' => 'invoice', 'issue_date' => '2099-06-10', 'tax_date' => '2099-06-10', 'due_date' => '2099-06-24',
            'currency_id' => $currency,
        ], $this->userId, $supplierId);
    }

    /** @param array<string,mixed> $submission */
    private function track(array $submission): void
    {
        $this->files[] = $this->container->get(DocumentStorage::class)->pathFor(
            (int) $submission['supplier_id'], (string) $submission['document_sha256'], (string) $submission['document_filename'],
        );
    }

    /** @return array<string,mixed>|null */
    private function submissionIn(int $supplierId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT s.*, d.filename AS document_filename FROM purchase_invoice_submissions s
            JOIN documents d ON d.id = s.document_id AND d.supplier_id = s.supplier_id
            WHERE s.supplier_id = ? AND d.deleted_at IS NULL ORDER BY s.id DESC LIMIT 1");
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function supplier(string $name, string $ic): int
    {
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source, 'Test database must have a synthetic supplier baseline.');
        $this->pdo->prepare("INSERT INTO supplier
                (company_name, ic, dic, street, city, zip, country_id, is_vat_payer, email,
                 default_currency_id, default_vat_rate_id, accounting_enabled, accounting_mode)
            SELECT ?, ?, ?, 'Synthetic street', 'Synthetic city', '00000', country_id, 0, 'synthetic@example.invalid',
                   default_currency_id, default_vat_rate_id, 1, 'double_entry' FROM supplier WHERE id = ?")
            ->execute([$name . ' ' . bin2hex(random_bytes(3)), $ic, 'CZ' . $ic, $source]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<string> $keys */
    private function role(array $keys): int
    {
        $this->pdo->prepare("INSERT INTO roles (name, role_type, is_active) VALUES ('Synthetic cloud role', 'staff', 1)")->execute();
        $id = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, ?, ?)');
        foreach ($keys as $key) {
            $insert->execute([$id, $key, AccessLevel::WRITE->value]);
        }
        return $id;
    }

    private function assign(int $supplierId, ?int $roleId = null): void
    {
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id, role_id) VALUES (?, ?, ?)')
            ->execute([$this->userId, $supplierId, $roleId]);
    }

    private function pdf(string $text): string
    {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        $stream = 'BT /F1 12 Tf 40 750 Td (' . $escaped . ') Tj ET';
        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] "
                . "/Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n",
            "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
            "5 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $object) {
            $offsets[] = strlen($pdf);
            $pdf .= $object;
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF\n";
    }
}
