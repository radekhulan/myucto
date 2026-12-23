<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Infrastructure\Database;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\LoggingPdo;
use MyInvoice\Infrastructure\Database\SchemaCache;
use MyInvoice\Infrastructure\Database\SchemaMetadata;
use MyInvoice\Infrastructure\Database\SchemaMetadataProvider;
use MyInvoice\Service\System\Schema\SchemaSnapshot;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class SchemaMetadataProviderDatabaseTest extends TestCase
{
    public function testClosingNonsharedConnectionImmediatelyReleasesPdo(): void
    {
        $connection = Connection::withoutSharedTestConnection(
            static fn () => new Connection(Config::load(Bootstrap::rootDir())),
        );
        $pdo = $connection->pdo();
        $reference = \WeakReference::create($pdo);
        unset($pdo);
        $connection->close();
        self::assertNull($reference->get());
    }

    public function testDroppingCurrentDatabaseInvalidatesItsPersistentCache(): void
    {
        $data = Config::load(Bootstrap::rootDir())->all();
        $dsn = 'mysql:host=' . $data['db']['host'] . ';port=' . (int) ($data['db']['port'] ?? 3306);
        $user = (string) $data['db']['user'];
        $password = (string) ($data['db']['pass'] ?? '');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $server = new PDO($dsn, $user, $password, $options);
        $name = 'schema_drop_' . bin2hex(random_bytes(6)) . '_test';
        $directory = sys_get_temp_dir() . '/schema-drop-cache-' . bin2hex(random_bytes(6));
        $pathFor = static fn (string $database): ?string => SchemaCache::pathFor($directory, $database);
        $pdo = null;
        try {
            $server->exec("CREATE DATABASE `{$name}`");
            $server->exec("CREATE TABLE `{$name}`.original (id INT PRIMARY KEY)");
            $pdo = new LoggingPdo($dsn . ';dbname=' . $name, $user, $password, $options, new \Psr\Log\NullLogger(), $pathFor);
            $cache = new SchemaCache($pathFor($name), $name);
            $cache->put('table:original', true);
            $cache->putSnapshot(SchemaMetadataProvider::load($pdo), $cache->generation());
            $cache->flush();
            self::assertNotNull((new SchemaCache($pathFor($name), $name))->snapshot());
            $pdo->exec("DROP DATABASE `{$name}`");
            self::assertSame('', $pdo->databaseName());
            $server->exec("CREATE DATABASE `{$name}`");
            $server->exec("CREATE TABLE `{$name}`.replacement (new_id INT PRIMARY KEY)");
            $reader = new SchemaCache($pathFor($name), $name);
            self::assertNull($reader->get('table:original'));
            self::assertNull($reader->snapshot());
            $recreated = new PDO($dsn . ';dbname=' . $name, $user, $password, $options);
            self::assertSame(['replacement' => 'BASE TABLE'], SchemaMetadataProvider::load($recreated)['tables']);
        } finally {
            $pdo = null;
            $server->exec("DROP DATABASE IF EXISTS `{$name}`");
            foreach (glob($directory . '/storage/cache/*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($directory . '/storage/cache');
            @rmdir($directory . '/storage');
            @rmdir($directory);
            SchemaMetadataProvider::invalidate();
        }
    }

    public function testDatabasesDdlAndDatabaseRecreationAreIsolated(): void
    {
        $config = Config::load(Bootstrap::rootDir());
        $data = $config->all();
        $server = new PDO(
            'mysql:host=' . $data['db']['host'] . ';port=' . (int) ($data['db']['port'] ?? 3306),
            (string) $data['db']['user'],
            (string) ($data['db']['pass'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $prefix = 'schema_metadata_' . bin2hex(random_bytes(6));
        $names = [$prefix . '_a_test', $prefix . '_b_test'];
        $connections = [];
        try {
            foreach ($names as $index => $name) {
                $server->exec("CREATE DATABASE `{$name}`");
                $server->exec("CREATE TABLE `{$name}`.example (id INT PRIMARY KEY, value_{$index} INT)");
                $dbConfig = $data;
                $dbConfig['db']['name'] = $name;
                $connections[] = Connection::withoutSharedTestConnection(static fn () => new Connection(new Config($dbConfig)));
            }
            [$first, $second] = $connections;
            self::assertArrayHasKey('value_0', $first->schemaSnapshot()['columns']['example']);
            self::assertArrayNotHasKey('value_1', $first->schemaSnapshot()['columns']['example']);
            self::assertArrayHasKey('value_1', $second->schemaSnapshot()['columns']['example']);
            self::assertFalse($first->hasColumn('example', 'added'));
            $first->pdo()->prepare('ALTER TABLE example ADD COLUMN added INT')->execute();
            self::assertTrue($first->hasColumn('example', 'added'));
            self::assertArrayHasKey('added', $first->schemaSnapshot()['columns']['example']);
            $first->pdo()->exec("USE `{$names[1]}`");
            self::assertArrayHasKey('value_1', $first->schemaSnapshot()['columns']['example']);
            self::assertFalse($first->hasColumn('example', 'added'));
            $first->pdo()->exec("USE `{$names[0]}`");
            self::assertTrue($first->hasColumn('example', 'added'));
            $server->exec("DROP DATABASE `{$names[0]}`");
            $server->exec("CREATE DATABASE `{$names[0]}`");
            $server->exec("CREATE TABLE `{$names[0]}`.replacement (new_id INT PRIMARY KEY)");
            SchemaMetadataProvider::invalidate();
            self::assertSame(['replacement' => 'BASE TABLE'], $first->schemaSnapshot()['tables']);
            self::assertFalse($first->hasTable('example'));
            self::assertTrue($first->hasTable('replacement'));
        } finally {
            foreach ($connections as $connection) {
                $connection->close();
            }
            foreach ($names as $name) {
                $server->exec("DROP DATABASE IF EXISTS `{$name}`");
            }
            SchemaMetadataProvider::invalidate();
        }
    }

    public function testTemporaryTableIsNotPartOfLoadedSchema(): void
    {
        $this->inScratchDatabase(static function (Connection $db): void {
            $pdo = $db->pdo();
            $clean = $db->schemaSnapshot(true);
            $captured = SchemaSnapshot::capture($pdo);
            $pdo->exec('CREATE TEMPORARY TABLE only_temporary (id INT PRIMARY KEY, note INT, KEY (note))');
            $pdo->exec('CREATE TEMPORARY SEQUENCE temporary_sequence');

            self::assertEquals($clean, SchemaMetadataProvider::load($pdo));
            self::assertEquals($clean, $db->schemaSnapshot(true));
            self::assertEquals($captured, SchemaSnapshot::capture($pdo), 'Otisk struktury pro Diagnostiku.');
            self::assertSame(['child' => 'BASE TABLE', 'history' => 'SYSTEM VERSIONED', 'parent' => 'BASE TABLE',
                'parent_view' => 'VIEW', 'permanent_sequence' => 'SEQUENCE'],
                self::sortedByKey($clean['tables']));
            self::assertSame(['id'], array_keys($clean['columns']['parent_view']));
        });
    }

    /** Zastíněná skutečná tabulka zůstává ve struktuře se svým typem, sloupci i cizími klíči. */
    public function testTemporaryTableDoesNotReplaceRealTableOfTheSameName(): void
    {
        $this->inScratchDatabase(static function (Connection $db): void {
            $pdo = $db->pdo();
            $clean = $db->schemaSnapshot(true);
            $captured = SchemaSnapshot::capture($pdo);
            $pdo->exec('CREATE TEMPORARY TABLE parent (other INT, note INT) ENGINE=MEMORY DEFAULT CHARSET=ascii');
            $pdo->exec('CREATE TEMPORARY TABLE child (other INT)');
            $pdo->exec('CREATE TEMPORARY TABLE history (other INT)');

            self::assertEquals($clean, SchemaMetadataProvider::load($pdo));
            self::assertEquals($captured, SchemaSnapshot::capture($pdo));
            $metadata = new SchemaMetadata($db);
            self::assertSame(['child', 'history', 'parent'], $metadata->tablesWithColumn('supplier_id'));
        });
    }

    public function testTemporaryTableDoesNotReachSharedCache(): void
    {
        $this->inScratchDatabase(static function (Connection $db): void {
            $pdo = $db->pdo();
            $pdo->exec('CREATE TEMPORARY TABLE only_temporary (id INT PRIMARY KEY)');
            $pdo->exec('CREATE TEMPORARY TABLE parent (other INT)');
            $directory = sys_get_temp_dir() . '/schema-temporary-cache-' . bin2hex(random_bytes(6));
            $path = (string) SchemaCache::pathFor($directory, 'scratch');
            try {
                $writer = new SchemaCache($path, 'scratch');
                $writer->putSnapshot(SchemaMetadataProvider::load($pdo), $writer->generation());
                $writer->flush();
                $stored = (new SchemaCache($path, 'scratch'))->snapshot();
                self::assertNotNull($stored);
                self::assertTrue(SchemaMetadataProvider::validSnapshot($stored));
                self::assertSame('BASE TABLE', $stored['tables']['parent'] ?? null);
                self::assertSame(['id', 'supplier_id'], array_keys($stored['columns']['parent']));
                self::assertArrayNotHasKey('only_temporary', $stored['tables']);
                self::assertArrayNotHasKey('only_temporary', $stored['columns']);
            } finally {
                foreach (glob($directory . '/storage/cache/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($directory . '/storage/cache');
                @rmdir($directory . '/storage');
                @rmdir($directory);
            }
        });
    }

    /** @param callable(Connection): void $body */
    private function inScratchDatabase(callable $body): void
    {
        $data = Config::load(Bootstrap::rootDir())->all();
        $server = new PDO(
            'mysql:host=' . $data['db']['host'] . ';port=' . (int) ($data['db']['port'] ?? 3306),
            (string) $data['db']['user'],
            (string) ($data['db']['pass'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $name = 'schema_temporary_' . bin2hex(random_bytes(6)) . '_test';
        $connection = null;
        try {
            $server->exec("CREATE DATABASE `{$name}`");
            $server->exec("CREATE TABLE `{$name}`.parent (id INT PRIMARY KEY, supplier_id INT)");
            $server->exec("CREATE TABLE `{$name}`.child (id INT PRIMARY KEY, supplier_id INT, parent_id INT,
                CONSTRAINT child_parent FOREIGN KEY (parent_id) REFERENCES parent (id))");
            $server->exec("CREATE TABLE `{$name}`.history (id INT PRIMARY KEY, supplier_id INT) WITH SYSTEM VERSIONING");
            $server->exec("CREATE SEQUENCE `{$name}`.permanent_sequence");
            $server->exec("CREATE VIEW `{$name}`.parent_view AS SELECT id FROM `{$name}`.parent");
            $data['db']['name'] = $name;
            $connection = Connection::withoutSharedTestConnection(static fn () => new Connection(new Config($data)));
            $body($connection);
        } finally {
            $connection?->close();
            $server->exec("DROP DATABASE IF EXISTS `{$name}`");
            SchemaMetadataProvider::invalidate();
        }
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function sortedByKey(array $values): array
    {
        ksort($values);
        return $values;
    }
}
