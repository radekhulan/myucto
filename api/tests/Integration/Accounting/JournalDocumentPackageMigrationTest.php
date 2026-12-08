<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Migrace 2403 přidá index import_jobs (created_by, source, status) pro hledání rozpracovaného
 * balíčku podkladů napříč firmami a odebere index fk_ij_user (created_by), který nový index
 * u cizího klíče nahrazuje. Na instalaci obnovené z dumpu je fk_ij_user vytvořený výslovně
 * a MariaDB by ho sama nezahodila; Diagnostika by pak hlásila index navíc.
 *
 * DDL se nedá vrátit transakcí: test končí ve stavu, který migrace vytváří (shodném s otiskem).
 * Soft-skip bez cfg.php.
 */
#[Group('integration')]
final class JournalDocumentPackageMigrationTest extends TestCase
{
    private const MIGRATION = '2403_import_jobs_journal_document_package.sql';

    private Connection $db;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $this->db = Bootstrap::buildContainer()->get(Connection::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            // I po selhání vrátit schéma do stavu po migraci: jinak by další testy dostaly jiný plán dotazů.
            $this->runMigration();
            $this->db->close();
        }
    }

    public function testReplacesTheExplicitForeignKeyIndexOfAnInstallationRestoredFromDump(): void
    {
        $pdo = $this->db->pdo();
        // Stav instalace obnovené z dumpu před migrací: index cizího klíče výslovně, nový index chybí.
        $pdo->exec('ALTER TABLE import_jobs ADD INDEX IF NOT EXISTS fk_ij_user (created_by)');
        $pdo->exec('ALTER TABLE import_jobs DROP INDEX IF EXISTS idx_import_jobs_creator_source');
        self::assertContains('fk_ij_user', $this->indexes());

        $this->runMigration();
        $after = $this->indexes();
        self::assertContains('idx_import_jobs_creator_source', $after);
        self::assertNotContains('fk_ij_user', $after, 'Index navíc by Diagnostika hlásila jako odchylku od otisku.');

        $this->runMigration();
        self::assertSame($after, $this->indexes(), 'Opakovaný běh migrace nic nezmění.');
    }

    /** @return list<string> */
    private function indexes(): array
    {
        $names = $this->db->pdo()->query('SHOW INDEX FROM import_jobs')->fetchAll(PDO::FETCH_COLUMN, 2);
        $names = array_values(array_unique(array_map('strval', $names)));
        sort($names);
        return $names;
    }

    private function runMigration(): void
    {
        $path = dirname(__DIR__, 4) . '/db/migrations/' . self::MIGRATION;
        self::assertFileExists($path);
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($path)) ?? '';
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->pdo()->exec($statement);
        }
    }
}
