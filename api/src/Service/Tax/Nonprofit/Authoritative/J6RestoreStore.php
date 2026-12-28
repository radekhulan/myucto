<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use PDO;

/**
 * Plán obnovy konceptu J6 v dočasných tabulkách session (#451). Řádky podkladů starého a aktuálního
 * snímku i třídy záznamů konceptu se párují SQL dotazy, takže paměť PHP neroste s objemem období.
 * Stejně jako J6WorkingStore: jen TEMPORARY tabulky (bez implicitního commitu), vlastní prefix, úklid.
 */
final class J6RestoreStore
{
    private const array TABLES = ['old_rows', 'new_rows', 'decisions', 'activities', 'pools', 'links', 'proposals', 'blocking'];

    private string $prefix;
    private ?PDO $pdo;

    public function __construct(PDO $pdo)
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new \LogicException('J6 restore store requires the MariaDB connection.');
        $this->pdo = $pdo;
        $this->prefix = 'j6r_' . bin2hex(random_bytes(8)) . '_';
        try {
            J6TemporaryTables::drop($pdo, []);
            $this->schema();
        } catch (\Throwable $failure) {
            $this->close();
            throw $failure;
        }
    }

    /** Nahradí zástupné názvy `{tabulka}` jmény dočasných tabulek této instance. */
    public function sql(string $template): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', function (array $m): string {
            if (!in_array($m[1], self::TABLES, true)) throw new \InvalidArgumentException('J6 restore table is invalid.');
            return '`' . $this->prefix . $m[1] . '`';
        }, $template);
    }

    public function prepare(string $template): \PDOStatement
    {
        return $this->connection()->prepare($this->sql($template));
    }

    public function run(string $template, array $params = []): int
    {
        $stmt = $this->prepare($template);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function rows(string $template, array $params = []): array
    {
        $stmt = $this->prepare($template);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    public function scalar(string $template, array $params = []): mixed
    {
        $stmt = $this->prepare($template);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $value;
    }

    /**
     * Víceřádkový INSERT po dávkách (nejvýše 500 řádků v jednom příkazu).
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    public function insert(string $table, array $columns, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '(' . implode(',', array_fill(0, count($columns), '?')) . ')'));
            $this->prepare('INSERT INTO {' . $table . '}(' . implode(',', $columns) . ') VALUES ' . $marks)
                ->execute(array_merge(...$chunk));
        }
    }

    public function connection(): PDO
    {
        if ($this->pdo === null) throw new \LogicException('J6 restore store is closed.');
        return $this->pdo;
    }

    public function close(): void
    {
        $pdo = $this->pdo;
        $this->pdo = null;
        if ($pdo === null) return;
        try {
            J6TemporaryTables::drop($pdo, array_map(fn (string $name): string => $this->prefix . $name, self::TABLES));
        } catch (\Throwable) {
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function schema(): void
    {
        $id = 'VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
        $key = 'VARCHAR(330) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
        $class = 'VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
        $hash = 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin';
        $json = 'LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        foreach ([
            "CREATE TEMPORARY TABLE {old_rows} (source_id $id PRIMARY KEY, fact_hash $hash NOT NULL, row_json $json NOT NULL) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {new_rows} (source_id $id PRIMARY KEY, fact_hash $hash NOT NULL,
                activity_kind_id VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NULL, row_json $json NOT NULL, KEY(activity_kind_id)) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {decisions} (source_id $id PRIMARY KEY, class $class, carry_payload $json NULL,
                carry_hash $hash NULL, detail_json $json NOT NULL, KEY(class, source_id)) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {activities} (activity_kind_id $id PRIMARY KEY, class $class, KEY(class, activity_kind_id)) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {pools} (pool_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, anchor $id,
                class $class, PRIMARY KEY(pool_kind, anchor), KEY(class, pool_kind, anchor)) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {links} (source_id $id, cost_id $id, class $class, PRIMARY KEY(source_id, cost_id),
                KEY(class, source_id, cost_id)) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {proposals} (record_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, record_key $key,
                candidate_key VARCHAR(330) CHARACTER SET ascii COLLATE ascii_bin NULL, reason $class, payload_json $json NOT NULL,
                detail_json $json NOT NULL, PRIMARY KEY(record_kind, record_key)) ENGINE=InnoDB",
            "CREATE TEMPORARY TABLE {blocking} (source_id $id PRIMARY KEY, code $class, detail_json $json NOT NULL) ENGINE=InnoDB",
        ] as $statement) {
            $this->connection()->exec($this->sql($statement));
        }
    }
}
