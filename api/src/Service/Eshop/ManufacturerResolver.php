<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eshop;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\Slugifier;
use PDO;

/**
 * Dohledání výrobce z importovaných dat podle kódu nebo názvu, volitelně se založením chybějícího.
 * Sdílí ho Import zboží i příjem dodávky ze souboru, aby obě cesty párovaly výrobce stejně.
 * Název se porovnává bez ohledu na velikost písmen a okrajové mezery (collation tabulky).
 */
final class ManufacturerResolver
{
    private const CODE_MAX = 50;
    private const NAME_MAX = 150;

    public function __construct(private readonly Connection $db) {}

    /**
     * Najde výrobce podle názvů jedním dotazem.
     *
     * @param list<string> $names
     * @return array<string,int> klíč = normalizovaný název ({@see self::key()}), hodnota = id výrobce
     */
    public function findByNames(int $supplierId, array $names): array
    {
        return array_map(static fn (array $match): int => $match['id'], $this->matchNames($supplierId, $names));
    }

    /**
     * Jako {@see self::findByNames()}, navíc s příznakem archivace. Aktivní výrobce má přednost;
     * archivovaný se vrátí, jen když je jedinou shodou jména.
     *
     * @param list<string> $names
     * @return array<string,array{id:int, archived:bool}>
     */
    public function matchNames(int $supplierId, array $names): array
    {
        $keys = [];
        foreach ($names as $name) {
            $key = self::key($name);
            if ($key !== '') {
                $keys[$key] = mb_substr(trim($name), 0, self::NAME_MAX);
            }
        }
        if ($keys === []) {
            return [];
        }
        $values = array_values($keys);
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, name, archived FROM manufacturers
              WHERE supplier_id = ? AND name IN (' . implode(',', array_fill(0, count($values), '?')) . ')
              ORDER BY archived ASC, id ASC'
        );
        $stmt->execute([$supplierId, ...$values]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $found = [];
        foreach ($rows as $row) {
            $key = self::key((string) $row['name']);
            if (isset($keys[$key]) && !isset($found[$key])) {
                $found[$key] = ['id' => (int) $row['id'], 'archived' => (bool) $row['archived']];
            }
        }
        // Collation tabulky shodí i diakritiku („Moda" = „Móda"). Takový řádek se přiřadí
        // názvu, který se přesně nenašel, jinak by se založil druhý výrobce téhož jména.
        $loose = [];
        foreach (array_keys($keys) as $key) {
            if (!isset($found[$key])) {
                $loose[self::looseKey($key)][] = $key;
            }
        }
        foreach ($rows as $row) {
            foreach ($loose[self::looseKey((string) $row['name'])] ?? [] as $key) {
                $found[$key] ??= ['id' => (int) $row['id'], 'archived' => (bool) $row['archived']];
            }
        }
        return $found;
    }

    /**
     * Najde výrobce podle kódů jedním dotazem.
     *
     * @param list<string> $codes
     * @return array<string,int> klíč = kód tak, jak je uložený, hodnota = id výrobce
     */
    public function findByCodes(int $supplierId, array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', $codes), static fn (string $c): bool => $c !== '')));
        if ($codes === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, code FROM manufacturers
              WHERE supplier_id = ? AND code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$codes]);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $found[(string) $row['code']] = (int) $row['id'];
        }
        return $found;
    }

    /**
     * Vrátí id výrobců pro názvy; chybějící založí, je-li `$create`. Volat uvnitř transakce
     * volajícího, pokud se má založení vrátit spolu s ostatním zápisem.
     *
     * @param list<string> $names
     * @return array<string,int> klíč = normalizovaný název, chybějící bez `$create` ve výsledku nejsou
     */
    public function resolveNames(int $supplierId, array $names, bool $create): array
    {
        $found = $this->findByNames($supplierId, $names);
        if (!$create) {
            return $found;
        }
        foreach ($names as $name) {
            $key = self::key($name);
            if ($key === '' || isset($found[$key])) {
                continue;
            }
            $found[$key] = $this->insert($supplierId, mb_substr(trim($name), 0, self::NAME_MAX));
        }
        return $found;
    }

    /** Normalizovaný klíč názvu pro porovnání (malá písmena, sloučené mezery). */
    public static function key(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)), 'UTF-8');
    }

    private static function looseKey(string $name): string
    {
        return mb_strtolower(Slugifier::transliterate(self::key($name)), 'UTF-8');
    }

    private function insert(int $supplierId, string $name): int
    {
        $base = Slugifier::slug($name, '-', 'upper', self::CODE_MAX, 'VYROBCE');
        $stmt = $this->db->pdo()->prepare(
            'SELECT code FROM manufacturers WHERE supplier_id = ? AND code LIKE ?'
        );
        $stmt->execute([$supplierId, mb_substr($base, 0, self::CODE_MAX - 4) . '%']);
        $taken = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        $code = $base;
        for ($i = 2; isset($taken[$code]); $i++) {
            $suffix = '-' . $i;
            $code = mb_substr($base, 0, self::CODE_MAX - strlen($suffix)) . $suffix;
        }
        $this->db->pdo()->prepare(
            'INSERT INTO manufacturers (supplier_id, code, name) VALUES (?, ?, ?)'
        )->execute([$supplierId, $code, $name]);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
