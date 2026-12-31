<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use MyInvoice\Action\Document\DocumentFileAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Service\Anonymization\Pseudonymizer;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Document\ThumbnailGenerator;
use MyInvoice\Service\Document\ThumbnailUpgrader;
use MyInvoice\Tests\Support\TransparentImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Náhled uložený s černým podkladem se jednou opraví při zobrazení. Neúspěch opravy nesmí
 * změnit odpověď a po smazání dokumentu nesmí na disku zůstat žádný jeho náhled.
 */
#[Group('integration')]
final class DocumentThumbnailUpgradeTest extends TestCase
{
    use TransparentImages;

    private const OLD_THUMB = 'puvodni nahled';

    private Connection $db;
    private DocumentFileAction $action;
    private DocumentRepository $documents;
    private DocumentStorage $storage;
    private ThumbnailUpgrader $upgrader;
    private int $supplierId = 0;
    private int $userId = 0;
    /** @var list<int> */
    private array $ids = [];
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 3) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        $c = Bootstrap::buildContainer();
        $this->db = $c->get(Connection::class);
        $this->action = $c->get(DocumentFileAction::class);
        $this->documents = $c->get(DocumentRepository::class);
        $this->storage = $c->get(DocumentStorage::class);
        $this->upgrader = $c->get(ThumbnailUpgrader::class);
        $this->supplierId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        if ($this->supplierId === 0 || $this->userId === 0) {
            self::markTestSkipped('Chybí supplier/user.');
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $this->db->pdo()->exec('SET SESSION TRANSACTION READ WRITE');
        foreach ($this->ids as $id) {
            $this->db->pdo()->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
        }
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }
        $this->db->close();
    }

    public function testBlackThumbnailIsRepairedOnceForAllDocumentsWithSameContent(): void
    {
        $doc = $this->document(self::png());
        $trashed = $this->document($doc['bytes']);
        $this->documents->softDelete($trashed['id'], $this->supplierId, $this->userId);

        $image = imagecreatefromstring($this->thumb($doc['id']));
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(0xF8F8F8, imagecolorat($image, 10, 10) & 0xF8F8F8, 'Průhledné místo je bílé.');
        self::assertSame([$doc['new'], 'generated'], $this->state($doc['id']));
        self::assertSame([$doc['new'], 'generated'], $this->state($trashed['id']));
        self::assertFileDoesNotExist($this->path($doc['old']));
        self::assertSame([], glob($this->path('.tmp-*')) ?: [], 'Po zápisu nezůstal dočasný soubor.');
        self::assertTrue(Pseudonymizer::isMachineName(str_repeat('abcdefab', 8) . '.jpg'), 'Anonymizace název náhledu nemění.');

        file_put_contents($this->path($doc['new']), 'beze zmeny');
        self::assertSame('beze zmeny', $this->thumb($doc['id']), 'Druhé zobrazení nic nevytváří.');
        self::assertSame('beze zmeny', $this->thumb($trashed['id']));
    }

    /** Druhý požadavek má řádek načtený ještě před opravou, kterou mezitím dokončil první. */
    public function testConcurrentViewGetsRepairedThumbnail(): void
    {
        $doc = $this->document(self::png());
        $row = $this->db->pdo()->query('SELECT * FROM documents WHERE id = ' . $doc['id'])->fetch(\PDO::FETCH_ASSOC);
        $this->thumb($doc['id']);

        self::assertSame($doc['new'], $this->upgrader->currentName($this->supplierId, $row));
        self::assertFileExists($this->path($doc['new']));
    }

    public function testNewUploadIsNotRepairedAgain(): void
    {
        $doc = $this->document(self::png());
        $result = (new ThumbnailGenerator())->generate($doc['source'], 'image', $doc['sha256'], $this->supplierId);
        self::assertSame(['status' => 'generated', 'path' => $doc['new']], $result);
        self::assertSame(self::OLD_THUMB, file_get_contents($this->path($doc['old'])), 'Starý náhled nahrání nepřepíše.');
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'chybí originál' => ['missing'];
        yield 'nečitelný obsah' => ['unreadable'];
        yield 'poškozený obrázek' => ['corrupted'];
        yield 'obrázek nad limit' => ['huge'];
        yield 'náhled nejde uložit' => ['blocked'];
    }

    #[DataProvider('failures')]
    public function testFailedRepairKeepsOldThumbnail(string $failure): void
    {
        $doc = $this->document(self::png());
        match ($failure) {
            'missing' => unlink($doc['source']),
            'blocked' => mkdir($this->path($doc['new'])),
            'unreadable' => file_put_contents($doc['source'], 'neni obrazek'),
            'corrupted' => file_put_contents($doc['source'], "\x89PNG\r\n\x1a\n" . str_repeat('x', 100)),
            default => file_put_contents($doc['source'], substr_replace($doc['bytes'],
                ($header = 'IHDR' . pack('NN', 15000, 15000) . substr($doc['bytes'], 24, 5)) . pack('N', crc32($header)), 12, 21)),
        };

        self::assertSame(self::OLD_THUMB, $this->thumb($doc['id']));
        self::assertSame([$doc['old'], 'generated'], $this->state($doc['id']));
        self::assertFalse(is_file($this->path($doc['new'])));
        self::assertSame([], glob($this->path('.tmp-*')) ?: []);
    }

    public function testMissingThumbnailIsNotCreated(): void
    {
        $doc = $this->document(self::png());
        unlink($this->path($doc['old']));

        self::assertNull($this->thumb($doc['id']));
        self::assertFileDoesNotExist($this->path($doc['new']));
        self::assertSame([$doc['old'], 'generated'], $this->state($doc['id']));
    }

    public function testJpegAndPdfThumbnailsAreLeftAlone(): void
    {
        $image = imagecreatetruecolor(60, 40);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean() . bin2hex(random_bytes(8));

        foreach ([[$jpeg, 'jpg', 'image'], [$jpeg, 'png', 'image'], [self::png(), 'pdf', 'pdf'], ["%PDF-1.4\n" . bin2hex(random_bytes(8)), 'pdf', 'pdf']] as [$bytes, $extension, $type]) {
            $doc = $this->document($bytes, $extension, $type);
            self::assertSame(self::OLD_THUMB, $this->thumb($doc['id']));
            self::assertSame([$doc['old'], 'generated'], $this->state($doc['id']));
            self::assertFileDoesNotExist($this->path($doc['new']));
        }
    }

    public function testInvisibleDocumentCreatesNothing(): void
    {
        $doc = $this->document(self::png(), owner: $this->userId);

        self::assertNull($this->thumb($doc['id'], userId: $this->userId + 999999), 'Osobní dokument jiného uživatele.');
        self::assertNull($this->thumb($doc['id'], supplierId: $this->supplierId + 999999), 'Dokument jiné firmy.');
        self::assertSame([$doc['old'], 'generated'], $this->state($doc['id']));
        self::assertFileDoesNotExist($this->path($doc['new']));

        self::assertNotSame(self::OLD_THUMB, $this->thumb($doc['id']), 'Vlastník náhled opraví.');
    }

    public function testOldFileUsedByAnotherContentStays(): void
    {
        $doc = $this->document(self::png());
        $other = $this->document(self::png());
        // Jiný obsah se stejným začátkem otisku sdílí název náhledu.
        $this->db->pdo()->prepare('UPDATE documents SET sha256 = ?, thumb_path = ? WHERE id = ?')
            ->execute([substr($doc['sha256'], 0, 8) . substr($other['sha256'], 8), $doc['old'], $other['id']]);

        $this->thumb($doc['id']);

        self::assertSame([$doc['new'], 'generated'], $this->state($doc['id']));
        self::assertSame([$doc['old'], 'generated'], $this->state($other['id']));
        self::assertFileExists($this->path($doc['old']));

        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $doc['id']);
        $this->storage->deleteIfOrphan($this->supplierId, $doc['sha256'], basename($doc['source']), $doc['new'], $this->documents, []);
        self::assertFileDoesNotExist($this->path($doc['new']));
        self::assertFileExists($this->path($doc['old']), 'Smazání dokumentu nesmí vzít náhled jinému obsahu.');
    }

    /** Dva obrázky se stejným začátkem otisku nesmí dostat náhled jeden druhého. */
    public function testRepairedThumbnailBelongsToItsOwnContent(): void
    {
        $doc = $this->document(self::png());
        $other = $this->document(self::transparentColorPng(300) . bin2hex(random_bytes(8)));
        $sha256 = substr($doc['sha256'], 0, 8) . substr($other['sha256'], 8);
        $source = $this->storage->pathFor($this->supplierId, $sha256, basename($other['source']));
        if (!is_dir(dirname($source))) {
            mkdir(dirname($source), 0755, true);
        }
        copy($other['source'], $source);
        array_push($this->paths, $source, $this->path($sha256 . '.jpg'));
        $this->db->pdo()->prepare('UPDATE documents SET sha256 = ?, thumb_path = ? WHERE id = ?')->execute([$sha256, $doc['old'], $other['id']]);

        $first = $this->thumb($doc['id']);
        $second = $this->thumb($other['id']);

        self::assertNotContains($second, [null, self::OLD_THUMB, $first]);
        self::assertFileDoesNotExist($this->path($doc['old']));
    }

    public function testOtherCompanyWithSameContentIsLeftAlone(): void
    {
        $doc = $this->document(self::png());
        $other = $this->document($doc['bytes']);
        $companyId = $this->db->pdo()->query('SELECT MIN(id) FROM supplier WHERE id <> ' . $this->supplierId)->fetchColumn();
        self::assertIsNumeric($companyId, 'Test potřebuje druhou firmu.');
        $this->db->pdo()->prepare('UPDATE documents SET supplier_id = ? WHERE id = ?')->execute([$companyId, $other['id']]);

        $this->thumb($doc['id']);

        self::assertSame([$doc['new'], 'generated'], $this->state($doc['id']));
        self::assertSame([$doc['old'], 'generated'], $this->state($other['id']));
        self::assertFalse($this->documents->hasContent($this->supplierId, str_repeat('0', 64)));
        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $doc['id']);
        self::assertFalse($this->documents->hasContent($this->supplierId, $doc['sha256']));
        self::assertFalse($this->documents->isThumbUsedByOtherContent($this->supplierId, substr($doc['sha256'], 0, 8) . str_repeat('0', 56), $doc['old']));
    }

    /** Souběžné nahrání téhož obsahu má řádek dřív než náhled, jeho soubor se nesmí smazat. */
    public function testThumbnailOfConcurrentUploadStays(): void
    {
        $doc = $this->document(self::png());
        $row = $this->db->pdo()->query('SELECT * FROM documents WHERE id = ' . $doc['id'])->fetch(\PDO::FETCH_ASSOC);
        $uploaded = $this->document($doc['bytes']);
        $this->documents->setThumb($uploaded['id'], null, 'none');
        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $doc['id']);

        self::assertSame($doc['new'], $this->upgrader->currentName($this->supplierId, $row));
        self::assertFileExists($this->path($doc['new']));
    }

    public function testFailedRepairIsLogged(): void
    {
        $doc = $this->document(self::png());
        file_put_contents($doc['source'], "\x89PNG\r\n\x1a\n" . str_repeat('x', 100));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Document thumbnail upgrade failed', self::callback(
            static fn (array $context): bool => (int) $context['document_id'] === $doc['id'],
        ));
        $row = $this->db->pdo()->query('SELECT * FROM documents WHERE id = ' . $doc['id'])->fetch(\PDO::FETCH_ASSOC);

        $upgrader = new ThumbnailUpgrader($this->documents, $this->storage, new ThumbnailGenerator(), $logger);
        self::assertSame($doc['old'], $upgrader->currentName($this->supplierId, $row));
    }

    public function testFailedDatabaseWriteDoesNotBreakResponse(): void
    {
        $doc = $this->document(self::png());
        $this->db->pdo()->exec('SET SESSION TRANSACTION READ ONLY');
        self::assertNotContains($this->thumb($doc['id']), [null, self::OLD_THUMB]);
        $this->db->pdo()->exec('SET SESSION TRANSACTION READ WRITE');
        self::assertSame([$doc['old'], 'generated'], $this->state($doc['id']));
        self::assertFileExists($this->path($doc['old']));

        file_put_contents($this->path($doc['new']), 'hotovy');
        self::assertSame('hotovy', $this->thumb($doc['id']), 'Hotový náhled se nevytváří znovu.');
        self::assertSame([$doc['new'], 'generated'], $this->state($doc['id']), 'Název zapíše příští zobrazení.');
        self::assertFileDoesNotExist($this->path($doc['old']));
    }

    public function testDocumentDeletedDuringRepairLeavesNoThumbnail(): void
    {
        $doc = $this->document(self::png());
        $row = $this->db->pdo()->query('SELECT * FROM documents WHERE id = ' . $doc['id'])->fetch(\PDO::FETCH_ASSOC);
        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $doc['id']);

        self::assertSame($doc['old'], $this->upgrader->currentName($this->supplierId, $row));
        self::assertFileDoesNotExist($this->path($doc['new']));
    }

    /** Tentýž obsah nahraný před opravou a po ní má náhledy pod oběma názvy. */
    #[DataProvider('deletions')]
    public function testDeletionRemovesBothThumbnails(bool $privacyPurge, ?string $recorded): void
    {
        $doc = $this->document(self::png());
        file_put_contents($this->path($doc['new']), 'novy');
        $thumb = $recorded === null ? null : $doc[$recorded];
        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $doc['id']);

        if ($privacyPurge) {
            $result = $this->storage->resolvePrivacyPurgeEntry($this->supplierId, $doc['sha256'], basename($doc['source']), $thumb, $this->documents);
            self::assertSame(['status' => 'deleted', 'error' => null], $result);
        } else {
            $this->storage->deleteIfOrphan($this->supplierId, $doc['sha256'], basename($doc['source']), $thumb, $this->documents, []);
        }

        foreach ([$doc['source'], $this->path($doc['old']), $this->path($doc['new'])] as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    /** @return iterable<string, array{bool, ?string}> */
    public static function deletions(): iterable
    {
        foreach (['koš a ukázková data' => false, 'mazání osobních údajů' => true] as $label => $privacyPurge) {
            yield $label . ', nový název' => [$privacyPurge, 'new'];
            yield $label . ', starý název' => [$privacyPurge, 'old'];
            yield $label . ', příloha bez názvu' => [$privacyPurge, null];
        }
    }

    /** Náhled obsahu, který firma ještě používá, ani soubor mimo složku náhledů se nesmaže. */
    public function testDeletionKeepsThumbnailInUseAndFilesOutsideFolder(): void
    {
        $doc = $this->document(self::png());
        $kept = $this->document($doc['bytes']);
        file_put_contents($this->path($doc['new']), 'novy');
        $outside = DocumentStorage::baseDir($this->supplierId) . '/mimo-' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($outside, 'mimo');
        $this->paths[] = $outside;
        $name = basename($doc['source']);
        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $doc['id']);

        foreach ([null, $doc['old'], $doc['new']] as $thumb) {
            $this->storage->deleteIfOrphan($this->supplierId, $doc['sha256'], $name, $thumb, $this->documents, []);
            $result = $this->storage->resolvePrivacyPurgeEntry($this->supplierId, $doc['sha256'], $name, $thumb, $this->documents);
            self::assertSame(['status' => 'retained_shared', 'error' => null], $result);
        }
        foreach ([$doc['source'], $this->path($doc['old']), $this->path($doc['new'])] as $path) {
            self::assertFileExists($path);
        }

        $this->db->pdo()->exec('DELETE FROM documents WHERE id = ' . $kept['id']);
        $this->storage->deleteIfOrphan($this->supplierId, $doc['sha256'], $name, '../' . basename($outside), $this->documents, []);
        self::assertFileExists($outside);
        self::assertFileDoesNotExist($this->path($doc['old']));
    }

    /** Průhledné PNG s jedinečným otiskem. */
    private static function png(): string
    {
        return self::transparentImage(300, 'png') . bin2hex(random_bytes(8));
    }

    /**
     * Dokument s náhledem uloženým pod starým názvem.
     *
     * @return array{id: int, bytes: string, sha256: string, source: string, old: string, new: string}
     */
    private function document(string $bytes, string $extension = 'png', string $type = 'image', ?int $owner = null): array
    {
        $stored = $this->storage->storeFromBytes($bytes, $this->supplierId, 'obrazek.' . $extension);
        self::assertSame($type, $stored['doc_type']);
        $id = $this->documents->insert([
            'supplier_id' => $this->supplierId, 'folder_id' => null, 'title' => 'Syntetický obrázek', 'description' => null,
            'original_name' => 'obrazek.' . $extension, 'filename' => $stored['filename'], 'sha256' => $stored['sha256'],
            'mime_type' => $stored['mime_type'], 'size_bytes' => $stored['size_bytes'], 'doc_type' => $stored['doc_type'],
            'uploaded_by' => $this->userId, 'scope' => $owner === null ? 'company' : 'user', 'owner_user_id' => $owner,
        ]);
        $this->ids[] = $id;
        $prefix = substr($stored['sha256'], 0, 8);
        [$old, $new] = [$prefix . '.jpg', $stored['sha256'] . '.jpg'];
        if (!is_dir(DocumentStorage::thumbsDir($this->supplierId))) {
            mkdir(DocumentStorage::thumbsDir($this->supplierId), 0755, true);
        }
        file_put_contents($this->path($old), self::OLD_THUMB);
        $this->documents->setThumb($id, $old, 'generated');
        array_push($this->paths, $stored['abs_path'], $this->path($old), $this->path($new));

        return ['id' => $id, 'bytes' => $bytes, 'sha256' => $stored['sha256'], 'source' => $stored['abs_path'], 'old' => $old, 'new' => $new];
    }

    private function path(string $name): string
    {
        return DocumentStorage::thumbsDir($this->supplierId) . '/' . $name;
    }

    /** @return array{?string, string} */
    private function state(int $id): array
    {
        return $this->db->pdo()->query('SELECT thumb_path, thumb_status FROM documents WHERE id = ' . $id)->fetch(\PDO::FETCH_NUM);
    }

    /** Tělo odpovědi, null = 404. */
    private function thumb(int $id, ?int $userId = null, ?int $supplierId = null): ?string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', "/api/documents/{$id}/thumb")
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $userId ?? $this->userId, 'role' => 'accountant'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId ?? $this->supplierId);
        $response = $this->action->thumb($request, new Response(), ['id' => (string) $id]);
        self::assertContains($response->getStatusCode(), [200, 404]);
        return $response->getStatusCode() === 200 ? (string) $response->getBody() : null;
    }
}
