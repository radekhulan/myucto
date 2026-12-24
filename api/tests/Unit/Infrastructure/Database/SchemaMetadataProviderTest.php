<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Infrastructure\Database;

use MyInvoice\Infrastructure\Database\SchemaMetadataProvider;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SchemaMetadataProviderTest extends TestCase
{
    public function testBulkReadsPreserveOrderAndGroupConstraintsByTable(): void
    {
        $tables = array_map(static fn ($table) => ['TABLE_NAME' => $table, 'TABLE_TYPE' => 'BASE TABLE'], ['parent', 'single', 'composite']);
        $columns = [];
        foreach (['parent' => ['id'], 'single' => ['id', 'parent_id', 'alternate_id'], 'composite' => ['id', 'parent_id', 'second_id']] as $table => $names) {
            foreach ($names as $index => $name) {
                $columns[] = [
                    'TABLE_NAME' => $table, 'COLUMN_NAME' => $name, 'DATA_TYPE' => 'int', 'COLUMN_TYPE' => 'int(11)',
                    'IS_NULLABLE' => $name === 'id' ? 'NO' : 'YES', 'COLUMN_KEY' => $name === 'id' ? 'PRI' : '',
                    'EXTRA' => $name === 'id' ? 'auto_increment' : '', 'GENERATION_EXPRESSION' => null,
                    'ORDINAL_POSITION' => $index + 1, 'COLUMN_DEFAULT' => null,
                ];
            }
        }
        $rows = [
            ['TABLE_NAME' => 'single', 'CONSTRAINT_NAME' => 'alternate_symbol', 'COLUMN_NAME' => 'alternate_id', 'REFERENCED_TABLE_SCHEMA' => 'app', 'REFERENCED_TABLE_NAME' => 'parent', 'REFERENCED_COLUMN_NAME' => 'id', 'ORDINAL_POSITION' => 1],
            ['TABLE_NAME' => 'composite', 'CONSTRAINT_NAME' => 'same_symbol', 'COLUMN_NAME' => 'parent_id', 'REFERENCED_TABLE_SCHEMA' => 'app', 'REFERENCED_TABLE_NAME' => 'parent', 'REFERENCED_COLUMN_NAME' => 'id', 'ORDINAL_POSITION' => 1],
            ['TABLE_NAME' => 'single', 'CONSTRAINT_NAME' => 'same_symbol', 'COLUMN_NAME' => 'parent_id', 'REFERENCED_TABLE_SCHEMA' => 'app', 'REFERENCED_TABLE_NAME' => 'parent', 'REFERENCED_COLUMN_NAME' => 'id', 'ORDINAL_POSITION' => 1],
            ['TABLE_NAME' => 'composite', 'CONSTRAINT_NAME' => 'same_symbol', 'COLUMN_NAME' => 'second_id', 'REFERENCED_TABLE_SCHEMA' => 'app', 'REFERENCED_TABLE_NAME' => 'parent', 'REFERENCED_COLUMN_NAME' => 'id', 'ORDINAL_POSITION' => 2],
        ];
        $rules = [
            ['TABLE_NAME' => 'single', 'CONSTRAINT_NAME' => 'alternate_symbol', 'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'CASCADE'],
            ['TABLE_NAME' => 'single', 'CONSTRAINT_NAME' => 'same_symbol', 'UPDATE_RULE' => 'RESTRICT', 'DELETE_RULE' => 'RESTRICT'],
            ['TABLE_NAME' => 'composite', 'CONSTRAINT_NAME' => 'same_symbol', 'UPDATE_RULE' => 'CASCADE', 'DELETE_RULE' => 'SET NULL'],
        ];
        $pdo = $this->createMock(PDO::class);
        $sequence = [$tables, $columns, $rows, $rules];
        $pdo->expects(self::exactly(4))->method('query')->willReturnCallback(function (string $sql) use (&$sequence): PDOStatement {
            self::assertStringNotContainsString('JOIN', strtoupper($sql));
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('fetchAll')->willReturn(array_shift($sequence));
            return $statement;
        });
        $snapshot = SchemaMetadataProvider::load($pdo);
        self::assertTrue(SchemaMetadataProvider::validSnapshot($snapshot));
        self::assertSame($rows, $snapshot['foreignKeyRows']);
        self::assertSame(['DELETE_RULE' => 'SET NULL', 'UPDATE_RULE' => 'CASCADE'], $snapshot['referentialRules']["composite\0same_symbol"]);
        self::assertCount(3, $snapshot['referentialRules']);
        self::assertSame(['single' => [
            ['column' => 'parent_id', 'refTable' => 'parent', 'refColumn' => 'id', 'nullable' => true],
            ['column' => 'alternate_id', 'refTable' => 'parent', 'refColumn' => 'id', 'nullable' => true],
        ]], $snapshot['foreignKeys']);
        self::assertSame(['cols' => ['id'], 'autoInc' => 'id'], $snapshot['primaryKeys']['single']);
        self::assertSame(['id', 'parent_id', 'second_id'], array_keys($snapshot['columns']['composite']));
    }

    public function testFailedMetadataQueryDoesNotBecomeAnEmptySnapshot(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('query')->willReturn(false);
        $this->expectException(RuntimeException::class);
        SchemaMetadataProvider::load($pdo);
    }

    public function testEmptyDatabaseIsNotAValidExportSnapshot(): void
    {
        $pdo = $this->createMock(PDO::class);
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetchAll')->willReturn([]);
        $pdo->expects(self::exactly(4))->method('query')->willReturn($statement);
        $this->expectException(RuntimeException::class);
        SchemaMetadataProvider::load($pdo);
    }

    /** Výsledek nesmí záviset na pořadí řádků: dočasná tabulka vrácená až po skutečné by jinak přepsala její typ. */
    public function testTemporaryRowListedAfterRealTableDoesNotOverwriteItsType(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturnCallback(function (string $sql): PDOStatement {
            $rows = [];
            if (str_contains($sql, 'information_schema.TABLES')) {
                $rows[] = ['TABLE_NAME' => 'kept', 'TABLE_TYPE' => 'BASE TABLE'];
                if (!str_contains($sql, "TABLE_TYPE NOT LIKE 'TEMPORARY%'")) {
                    $rows[] = ['TABLE_NAME' => 'kept', 'TABLE_TYPE' => 'TEMPORARY'];
                }
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                $rows[] = self::idColumn('kept');
            }
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('fetchAll')->willReturn($rows);
            return $statement;
        });
        self::assertSame(['kept' => 'BASE TABLE'], SchemaMetadataProvider::load($pdo)['tables']);
    }

    /** @return array<string, mixed> */
    private static function idColumn(string $table): array
    {
        return ['TABLE_NAME' => $table, 'COLUMN_NAME' => 'id', 'DATA_TYPE' => 'int', 'COLUMN_TYPE' => 'int(11)', 'IS_NULLABLE' => 'NO',
            'COLUMN_KEY' => 'PRI', 'EXTRA' => '', 'GENERATION_EXPRESSION' => null, 'ORDINAL_POSITION' => 1, 'COLUMN_DEFAULT' => null];
    }

    /** Tabulka zrušená mezi dotazem na tabulky a dotazem na sloupce je skutečná změna struktury. */
    public function testTableWithoutColumnsStillMeansSchemaChangedDuringLoad(): void
    {
        foreach (['BASE TABLE', 'SYSTEM VERSIONED', 'VIEW'] as $type) {
            $sequence = [[['TABLE_NAME' => 'kept', 'TABLE_TYPE' => 'BASE TABLE'], ['TABLE_NAME' => 'dropped', 'TABLE_TYPE' => $type]], [self::idColumn('kept')], [], []];
            $pdo = $this->createStub(PDO::class);
            $pdo->method('query')->willReturnCallback(function () use (&$sequence): PDOStatement {
                $statement = $this->createStub(PDOStatement::class);
                $statement->method('fetchAll')->willReturn(array_shift($sequence));
                return $statement;
            });
            try {
                SchemaMetadataProvider::load($pdo);
                self::fail('Chybějící sloupce typu ' . $type . ' prošly bez chyby.');
            } catch (RuntimeException $e) {
                self::assertSame('Databázové schéma se během načítání změnilo.', $e->getMessage());
            }
        }
    }

    /** Tabulka založená (nebo serverem při DDL přeskočená) v dotazu na tabulky nesmí ze struktury tiše vypadnout. */
    public function testColumnsWithoutTableMeanSchemaChangedDuringLoad(): void
    {
        $sequence = [[['TABLE_NAME' => 'kept', 'TABLE_TYPE' => 'BASE TABLE']], [self::idColumn('kept'), self::idColumn('added')], [], []];
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturnCallback(function () use (&$sequence): PDOStatement {
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('fetchAll')->willReturn(array_shift($sequence));
            return $statement;
        });
        $this->expectExceptionObject(new RuntimeException('Databázové schéma se během načítání změnilo.'));
        SchemaMetadataProvider::load($pdo);
    }
}
