<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Migration\MoneyS3\DimensionImporter;
use MyInvoice\Service\Migration\MoneyS3\ImportContext;
use MyInvoice\Service\Migration\MoneyS3\ImportOptions;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Převod středisek a zakázek z Money S3 na databázi, jejíž výchozí kolace není
 * utf8mb4_unicode_ci. Tabulky ji mají určenou migracemi, dočasná tabulka importu by si ale
 * bez výslovné kolace vzala výchozí hodnotu databáze a porovnání střediska skončilo chybou 1267.
 *
 * Kolace se mění na vlastní kopii databáze, sdílená testovací databáze zůstává beze změny.
 */
#[Group('integration')]
final class MoneyS3DimensionCollationTest extends MoneyS3ImportTestCase
{
    /** @return iterable<string,array{string}> */
    public static function databaseCollations(): iterable
    {
        yield 'výchozí na MariaDB 11.8' => ['utf8mb4_uca1400_ai_ci'];
        yield 'česká' => ['utf8mb4_czech_ci'];
        yield 'shodná s tabulkami' => ['utf8mb4_unicode_ci'];
    }

    #[DataProvider('databaseCollations')]
    #[Group('fulltext-transactions')]
    public function testCentresAndJobsAreImportedOnDatabaseWithOtherDefaultCollation(string $collation): void
    {
        $this->useDatabaseCollation($collation);
        $supplierId = $this->supplier();

        [$protocol, $log] = $this->importWithLog($supplierId);

        // Protokol nese jen obecnou hlášku, skutečná příčina (1267) je v logu serveru.
        self::assertSame('', $log);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $first = array_column($protocol->toArray()['steps'], null, 'key')['dimensions'];
        self::assertGreaterThan(0, $first['counts']['lines']);
        self::assertGreaterThan(0, $first['counts']['documents']);
        $lines = $this->db->pdo()->prepare(
            "SELECT je.document_no, jel.cost_center, GROUP_CONCAT(v.code ORDER BY v.code SEPARATOR ',') AS dims
               FROM journal_entry_lines jel
               JOIN journal_entries je ON je.id = jel.entry_id
               JOIN chart_of_accounts a ON a.id = jel.account_id
               JOIN journal_entry_line_dimensions jd ON jd.line_id = jel.id
               JOIN dimension_values v ON v.id = jd.dimension_value_id
              WHERE je.supplier_id = ? AND ((je.document_no = 'FP24001' AND a.account_code LIKE '518%')
                 OR (je.document_no = 'PV24001' AND a.account_code LIKE '501%'))
              GROUP BY jel.id ORDER BY je.document_no"
        );
        $lines->execute([$supplierId]);
        self::assertSame([
            ['document_no' => 'FP24001', 'cost_center' => 'REZIE', 'dims' => 'REZIE,ZAK01'],
            ['document_no' => 'PV24001', 'cost_center' => 'REZIE', 'dims' => '1AB 2345,REZIE'],
        ], $lines->fetchAll(PDO::FETCH_ASSOC));

        $header = $this->db->pdo()->prepare(
            "SELECT GROUP_CONCAT(v.code ORDER BY v.code SEPARATOR ',')
               FROM purchase_invoices pi
               JOIN document_dimensions d ON d.supplier_id = pi.supplier_id AND d.doc_type = 'purchase_invoice'
                AND d.doc_id = pi.id AND d.item_no = 0
               JOIN dimension_values v ON v.id = d.dimension_value_id
              WHERE pi.supplier_id = ? AND pi.vendor_invoice_number = 'DF-2024-017'"
        );
        $header->execute([$supplierId]);
        self::assertSame('REZIE,ZAK01', $header->fetchColumn(), 'Doklad přebírá dimenze ze svých řádků.');

        $before = $this->dimensionSnapshot($supplierId);
        [$second, $secondLog] = $this->importWithLog($supplierId);
        self::assertSame('', $secondLog);
        self::assertFalse($second->hasErrors(), $this->explain($second));
        $again = array_column($second->toArray()['steps'], null, 'key')['dimensions'];
        self::assertSame(4, $again['counts']['values_existing'], 'Opakovaný převod krokem dimenzí skutečně prošel.');
        self::assertSame(0, $again['counts']['lines']);
        self::assertSame(0, $again['counts']['documents']);
        self::assertSame($before, $this->dimensionSnapshot($supplierId), 'Opakovaný převod dimenze nemění.');
        self::assertFalse($this->temporaryTableExists());
    }

    /** @return iterable<string,array{string,int,string}> */
    public static function failures(): iterable
    {
        yield 'běžná chyba' => ["SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synteticka chyba'", 1644, ImportOptions::MODE_IMPORT];
        yield 'běžná chyba ve zkoušce nanečisto' => ["SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synteticka chyba'", 1644, ImportOptions::MODE_DRY_RUN];
        yield 'chyba s kódem odvolané transakce' => ["SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'synteticky deadlock'", 1213, ImportOptions::MODE_IMPORT];
        foreach ([ImportOptions::MODE_DRY_RUN, ImportOptions::MODE_IMPORT] as $mode) {
            yield 'souběh při čtení ' . $mode => ["SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1020, MESSAGE_TEXT = 'synteticky soubeh'", 1020, $mode];
        }
    }

    /** Chyba uprostřed kroku nenechá dočasnou tabulku ve spojení a volající dostane původní příčinu. */
    #[DataProvider('failures')]
    #[Group('fulltext-transactions')]
    public function testFailedStepLeavesNoTemporaryTableAndKeepsOriginalError(string $signal, int $errno, string $mode): void
    {
        $this->useDatabaseCollation('utf8mb4_unicode_ci');
        $supplierId = $this->supplier();
        $pdo = $this->db->pdo();
        $pdo->exec("CREATE TRIGGER test_money_s3_dimension_failure BEFORE INSERT ON journal_entry_line_dimensions FOR EACH ROW {$signal}");
        try {
            [$protocol, $log] = $this->importWithLog($supplierId, $mode);
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS test_money_s3_dimension_failure');
        }

        $step = array_column($protocol->toArray()['steps'], null, 'key')['dimensions'];
        $code = $errno === 1644 ? 'unexpected' : 'transaction_conflict';
        self::assertContains($code, array_column($step['messages'], 'code'), $this->explain($protocol));
        if ($code === 'transaction_conflict') {
            $message = array_column($step['messages'], 'text', 'code')[$code];
            self::assertStringContainsString($mode === ImportOptions::MODE_DRY_RUN ? 'zkoušku nanečisto' : 'stejné zálohy', $message);
            self::assertStringNotContainsString('synteticky', $message);
        }
        self::assertStringContainsString(' ' . $errno . ' ', $log);
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, $this->rowCount('dimension_values', $supplierId), 'Hodnoty založené před chybou se vrátily s krokem.');
        self::assertFalse($this->temporaryTableExists(), 'Dočasná tabulka po chybě zůstala ve spojení.');
    }

    /** Úklid selže taky (spojení je pryč): volající musí dostat chybu z transakce, ne z úklidu. */
    #[Group('fulltext-transactions')]
    public function testFailedCleanupDoesNotReplaceOriginalError(): void
    {
        $importer = $this->container(DimensionImporter::class);
        $context = (new \ReflectionClass(ImportContext::class))->newInstanceWithoutConstructor();
        $pdo = $this->db->pdo();
        $this->ownSchema();
        $caught = null;
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            try {
                $pdo->exec('KILL ' . (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
            } catch (PDOException) {
            }
            $importer->run($context);
        } catch (PDOException $e) {
            $caught = $e;
        } finally {
            restore_error_handler();
            $this->db->close();
        }

        self::assertNotNull($caught);
        self::assertContains(DimensionPeriodGuard::class . '::transaction', array_map(
            static fn (array $frame): string => ($frame['class'] ?? '') . '::' . $frame['function'],
            $caught->getTrace(),
        ), (string) $caught);
    }

    /** @return array{ImportProtocol,string} protokol a co převod zapsal do logu serveru */
    private function importWithLog(int $supplierId, string $mode = ImportOptions::MODE_IMPORT): array
    {
        $log = $this->tmp . '/error-' . bin2hex(random_bytes(3)) . '.log';
        $previous = ini_set('error_log', $log);
        try {
            $protocol = $this->import($supplierId, $mode);
        } finally {
            ini_set('error_log', (string) $previous);
        }
        return [$protocol, is_file($log) ? (string) file_get_contents($log) : ''];
    }

    /** Kolaci, trigger i ukončené spojení smí test použít jen na vlastní kopii databáze. */
    private function ownSchema(): string
    {
        $schema = (string) $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn();
        self::assertStringStartsWith('myucto_money_preview_', $schema);
        return $schema;
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function dimensionSnapshot(int $supplierId): array
    {
        $out = [];
        foreach ([
            'lines' => 'SELECT id, cost_center FROM journal_entry_lines WHERE supplier_id = ? ORDER BY id',
            'dimensions' => 'SELECT * FROM journal_entry_line_dimensions WHERE supplier_id = ? ORDER BY line_id, dimension_type_id',
            'documents' => 'SELECT * FROM document_dimensions WHERE supplier_id = ? ORDER BY doc_type, doc_id, item_no, dimension_type_id',
        ] as $key => $sql) {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute([$supplierId]);
            $out[$key] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return $out;
    }

    private function useDatabaseCollation(string $collation): void
    {
        $pdo = $this->db->pdo();
        $schema = $this->ownSchema();
        $pdo->exec("ALTER DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE {$collation}");
        self::assertSame($collation, $pdo->query(
            'SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
        )->fetchColumn());
    }

    private function temporaryTableExists(): bool
    {
        try {
            $this->db->pdo()->query('SELECT 1 FROM tmp_money_s3_dimensions LIMIT 1')->fetchAll();
            return true;
        } catch (PDOException $e) {
            self::assertSame(1146, (int) ($e->errorInfo[1] ?? 0), $e->getMessage());
            return false;
        }
    }
}
