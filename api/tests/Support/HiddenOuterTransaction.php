<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;
use PDOStatement;

/**
 * Skryje před aplikací transakci, do které test balí svá data.
 *
 * Integrační test obvykle běží celý v transakci, kterou na konci vrátí. Kód,
 * který transakci vyžaduje a sám ji neotevře, v něm proto projde, ale v
 * provozu spadne. Pod touto obálkou `inTransaction()` hlásí jen transakce
 * otevřené aplikací a ty se promítají do savepointů.
 */
final class HiddenOuterTransaction extends PDO
{
    private int $depth = 0;

    private function __construct(private readonly PDO $inner) {}

    public static function install(Connection $db): void
    {
        $inner = $db->pdo();
        if (!$inner->inTransaction()) {
            throw new \LogicException('Není co skrývat, test žádnou transakci neotevřel.');
        }
        if (!$inner instanceof self) {
            (new \ReflectionProperty(Connection::class, 'pdo'))->setValue($db, new self($inner));
        }
    }

    public static function uninstall(Connection $db): void
    {
        $pdo = $db->pdo();
        if ($pdo instanceof self) {
            (new \ReflectionProperty(Connection::class, 'pdo'))->setValue($db, $pdo->inner);
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function beginTransaction(): bool
    {
        if ($this->depth > 0) {
            throw new \PDOException('There is already an active transaction');
        }
        $this->inner->exec('SAVEPOINT hidden_outer');
        ++$this->depth;

        return true;
    }

    public function commit(): bool
    {
        $this->assertActive();
        $this->inner->exec('RELEASE SAVEPOINT hidden_outer');
        --$this->depth;

        return true;
    }

    public function rollBack(): bool
    {
        $this->assertActive();
        $this->inner->exec('ROLLBACK TO SAVEPOINT hidden_outer');
        $this->inner->exec('RELEASE SAVEPOINT hidden_outer');
        --$this->depth;

        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->inner->prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $fetchMode === null
            ? $this->inner->query($query)
            : $this->inner->query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        // Izolaci nejde měnit uvnitř transakce, kterou drží test; bez ní by příkaz platil pro další.
        if ($this->depth === 0 && stripos(ltrim($statement), 'SET TRANSACTION') === 0) {
            return 0;
        }
        return $this->inner->exec($statement);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->inner->lastInsertId($name);
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return $this->inner->quote($string, $type);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->inner->getAttribute($attribute);
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return $this->inner->setAttribute($attribute, $value);
    }

    public function errorCode(): ?string
    {
        return $this->inner->errorCode();
    }

    public function errorInfo(): array
    {
        return $this->inner->errorInfo();
    }

    private function assertActive(): void
    {
        if ($this->depth === 0) {
            throw new \PDOException('There is no active transaction');
        }
    }
}
