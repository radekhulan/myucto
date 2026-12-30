<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Document;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Dokumenty připojené k víc dokladům ({@see DocumentRepository::listByEntities()}, balíček podkladů #356):
 * které podpisy se vrátí a že se kvůli nim nečtou všechny dokumenty firmy. Syntetická data v transakci.
 */
#[Group('integration')]
final class DocumentLookupByEntitiesTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const ENTITY = 900000001;

    private Connection $db;
    private DocumentRepository $documents;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->documents = $container->get(DocumentRepository::class);
        $pdo = $this->db->pdo();
        $source = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        self::assertGreaterThan(0, $source * $this->userId, 'Chybí základní data (supplier/user) v DB.');
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testSignaturesFollowTheSignedDocument(): void
    {
        $signed = $this->document('smlouva.pdf', linked: true);
        $this->document('bez-vazby.p7s', ['signature_for_id' => $signed]);
        $this->document('i-primo.p7s', ['signature_for_id' => $signed], true);
        $this->remove($this->document('smazany.p7s', ['signature_for_id' => $signed]));
        $private = ['scope' => 'user', 'owner_user_id' => $this->userId];
        $this->document('soukromy.p7s', ['signature_for_id' => $signed] + $private);
        // Podpis dokumentu, který uživatel nevidí, a podpis smazaného dokumentu se nevrátí.
        $hidden = $this->document('soukroma.pdf', $private, true);
        $this->document('k-soukrome.p7s', ['signature_for_id' => $hidden]);
        $deleted = $this->document('smazana.pdf', linked: true);
        $this->document('ke-smazane.p7s', ['signature_for_id' => $deleted]);
        $this->remove($deleted);
        // Nepřipojený dokument s podpisem.
        $this->document('cizi.p7s', ['signature_for_id' => $this->document('nepripojena.pdf')]);

        $names = fn (DocumentViewerContext $viewer): array => array_column($this->documents->listByEntities($this->supplierId, 'purchase_invoice', [self::ENTITY], $viewer), 'original_name');
        self::assertSame(['smlouva.pdf', 'bez-vazby.p7s', 'i-primo.p7s'], $names(DocumentViewerContext::companyOnly()));
        self::assertSame(['smlouva.pdf', 'bez-vazby.p7s', 'i-primo.p7s', 'soukromy.p7s', 'soukroma.pdf', 'k-soukrome.p7s'],
            $names(DocumentViewerContext::fromJobParams([], $this->userId)));
    }

    /** Téměř žádný dokument není podpis; dotaz proto nesmí jít průchodem všech dokumentů firmy. */
    public function testLookupDoesNotScanAllDocuments(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->document('d' . $i);
        }
        $this->document('sken.p7s', ['signature_for_id' => $this->document('sken.pdf', linked: true)]);
        $pdo = $this->db->pdo();
        $reads = static fn (): int => (int) array_sum(array_column($pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_next', 'Handler_read_rnd_next')")
            ->fetchAll(\PDO::FETCH_NUM), 1));
        $lookup = fn (): array => $this->documents->listByEntities($this->supplierId, 'purchase_invoice', [self::ENTITY], DocumentViewerContext::companyOnly());
        $lookup();
        $before = $reads();
        $idle = $reads() - $before;
        $before = $reads();
        $rows = $lookup();
        $used = $reads() - $before - $idle;
        self::assertSame(['sken.pdf', 'sken.p7s'], array_column($rows, 'original_name'));
        self::assertLessThan(60, $used);
    }

    /** @param array<string,mixed> $extra */
    private function document(string $name, array $extra = [], bool $linked = false): int
    {
        $id = $this->documents->insert($extra + ['supplier_id' => $this->supplierId, 'folder_id' => null, 'title' => $name, 'description' => null, 'original_name' => $name,
            'filename' => $name, 'sha256' => hash('sha256', $name), 'mime_type' => 'application/octet-stream', 'size_bytes' => 1, 'doc_type' => 'other', 'uploaded_by' => $this->userId]);
        if ($linked) {
            $this->db->pdo()->prepare("INSERT INTO document_links (document_id, entity_type, entity_id, supplier_id) VALUES (?, 'purchase_invoice', ?, ?)")
                ->execute([$id, self::ENTITY, $this->supplierId]);
        }
        return $id;
    }

    private function remove(int $id): void
    {
        $this->db->pdo()->prepare('UPDATE documents SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
    }
}
