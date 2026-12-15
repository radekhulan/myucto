<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Invariants;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Client\ClientMergeService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Sloučení karet partnerů ({@see ClientMergeService}) přepíná vazby podle ručně psaného
 * seznamu {@see ClientMergeService::REFERENCES}. Nový modul s vazbou na klienta by bez
 * rozhodnutí v seznamu nechal doklady viset na archivované kartě, proto tenhle test
 * porovnává seznam se skutečným schématem testovací databáze:
 *
 *  - každý cizí klíč na `clients.id` a každý celočíselný sloupec bez cizího klíče se
 *    jménem vazby na klienta (`client_id`, `*_client_id`, `vendor_id`, `partner_id`…)
 *    má rozhodnutí (přepnout, zablokovat, ponechat, vlastní obsluha, nebo „není vazba"),
 *  - deklarované sloupce existují a příznak `tenant` odpovídá sloupci `supplier_id`,
 *  - každý unikátní klíč se sloupcem vazby je u přepínané vazby deklarovaný i s tím,
 *    co se při shodě stane (jinak by přepnutí skončilo chybou duplicitního klíče).
 */
#[Group('invariants')]
final class ClientMergeReferenceCoverageTest extends TestCase
{
    private const NAME_PATTERN = '/^(client_id|.+_client_id|vendor_id|partner_id|customer_id|debtor_id|provider_id|creditor_id|payer_id)$/';

    private Connection $db;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 3) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — schema test vyžaduje DB.');
        }
        try {
            $this->db = Bootstrap::buildContainer()->get(Connection::class);
            $this->db->pdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
    }

    public function testEveryColumnReferencingClientHasMergeDecision(): void
    {
        $references = $this->clientReferences();
        self::assertGreaterThan(30, count($references), 'Schéma bez vazeb na klienta: test by tiše prošel.');

        $missing = self::undecided($references, ClientMergeService::REFERENCES, ClientMergeService::NOT_CLIENT_REFERENCES);
        self::assertSame([], $missing,
            "Sloupec odkazuje na kartu partnera, ale sloučení karet o něm nerozhodlo:\n  " . implode("\n  ", $missing)
            . "\nDoplňte ho do ClientMergeService::REFERENCES (MOVE / BLOCK / KEEP / CUSTOM), nebo do NOT_CLIENT_REFERENCES s důvodem.");
    }

    public function testCoverageCheckReportsUnknownColumn(): void
    {
        $references = ['invoices.client_id', 'brand_new_module.customer_id'];
        self::assertSame(['brand_new_module.customer_id'], self::undecided($references, ClientMergeService::REFERENCES, []));
    }

    public function testDeclaredReferencesMatchSchema(): void
    {
        $columns = $this->columns();
        $stale = [];
        foreach (ClientMergeService::REFERENCES as $key => $definition) {
            [$table, $column] = explode('.', $key, 2);
            if (!isset($columns[$table][$column])) {
                $stale[] = $key . ' (sloupec ve schématu není)';
                continue;
            }
            $tenant = $definition['tenant'] ?? true;
            if ($tenant !== isset($columns[$table]['supplier_id'])) {
                $stale[] = $key . ' (příznak tenant neodpovídá sloupci supplier_id)';
            }
            foreach ($definition['unique'] ?? [] as $keyColumns) {
                foreach ($keyColumns as $keyColumn) {
                    if (!isset($columns[$table][$keyColumn])) {
                        $stale[] = "{$key} (sloupec unikátního klíče {$keyColumn} ve schématu není)";
                    }
                }
            }
            if (isset($definition['unique']) !== isset($definition['conflict'])) {
                $stale[] = $key . ' (unikátní klíč bez rozhodnutí o konfliktu nebo naopak)';
            }
        }
        foreach (array_keys(ClientMergeService::NOT_CLIENT_REFERENCES) as $key) {
            [$table, $column] = explode('.', $key, 2);
            if (!isset($columns[$table][$column])) {
                $stale[] = $key . ' (NOT_CLIENT_REFERENCES: sloupec ve schématu není)';
            }
        }
        foreach (ClientMergeService::POLYMORPHIC as $table => [$column]) {
            if (!isset($columns[$table][$column], $columns[$table]['supplier_id'])) {
                $stale[] = "{$table}.{$column} (POLYMORPHIC: sloupec nebo supplier_id ve schématu není)";
            }
        }
        foreach (ClientMergeService::TEMPLATE_JSON as $table) {
            if (!isset($columns[$table]['template_json'], $columns[$table]['supplier_id'])) {
                $stale[] = "{$table}.template_json (TEMPLATE_JSON: sloupec ve schématu není)";
            }
        }
        self::assertSame([], $stale, "ClientMergeService neodpovídá schématu:\n  " . implode("\n  ", $stale));
    }

    public function testUniqueKeysOfMovedReferencesAreDeclared(): void
    {
        $unique = $this->uniqueKeys();
        $problems = [];
        foreach (ClientMergeService::REFERENCES as $key => $definition) {
            if ($definition['mode'] !== ClientMergeService::MOVE) {
                continue;
            }
            [$table, $column] = explode('.', $key, 2);
            $declared = array_map(static function (array $cols): string {
                sort($cols);
                return implode(',', $cols);
            }, $definition['unique'] ?? []);
            $actual = [];
            foreach ($unique[$table] ?? [] as $index => $cols) {
                if (!in_array($column, $cols, true)) {
                    continue;
                }
                $rest = array_values(array_diff($cols, [$column, 'supplier_id']));
                sort($rest);
                $actual[] = implode(',', $rest);
                if (!in_array(implode(',', $rest), $declared, true)) {
                    $problems[] = "{$key}: unikátní klíč {$index} (" . implode(', ', $cols) . ') není v REFERENCES[unique]';
                }
            }
            foreach (array_diff($declared, $actual) as $stale) {
                $problems[] = "{$key}: deklarovaný unikátní klíč ({$stale}) ve schématu není";
            }
        }
        self::assertSame([], $problems, "Unikátní klíče vazeb na klienta:\n  " . implode("\n  ", $problems));
    }

    /**
     * @param list<string> $references
     * @param array<string, mixed> $decided
     * @param array<string, string> $notReferences
     * @return list<string>
     */
    private static function undecided(array $references, array $decided, array $notReferences): array
    {
        return array_values(array_filter($references,
            static fn (string $key): bool => !isset($decided[$key]) && !isset($notReferences[$key])));
    }

    /**
     * Cizí klíče na `clients.id` a celočíselné sloupce bez cizího klíče se jménem vazby na klienta.
     *
     * @return list<string>
     */
    private function clientReferences(): array
    {
        $pdo = $this->db->pdo();
        $fk = [];
        foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
                FROM information_schema.KEY_COLUMN_USAGE
               WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $r['TABLE_NAME'] . '.' . $r['COLUMN_NAME'];
            $toClient = $r['REFERENCED_TABLE_NAME'] === 'clients' && $r['REFERENCED_COLUMN_NAME'] === 'id';
            $fk[$key] = ($fk[$key] ?? false) || $toClient;
        }
        $out = array_keys(array_filter($fk));
        $baseTables = array_fill_keys($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN, 0), true);
        foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint')")->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
            $key = $table . '.' . $column;
            if (isset($baseTables[$table]) && !isset($fk[$key]) && preg_match(self::NAME_PATTERN, (string) $column) === 1) {
                $out[] = $key;
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /** @return array<string, array<string, true>> */
    private function columns(): array
    {
        $out = [];
        foreach ($this->db->pdo()->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()')
            ->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
            $out[$table][$column] = true;
        }

        return $out;
    }

    /** @return array<string, array<string, list<string>>> */
    private function uniqueKeys(): array
    {
        $out = [];
        foreach ($this->db->pdo()->query('SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX')
            ->fetchAll(PDO::FETCH_NUM) as [$table, $index, $column]) {
            $out[$table][$index][] = (string) $column;
        }

        return $out;
    }
}
