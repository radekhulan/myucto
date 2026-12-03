<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Firemní číselník štítků (`entity_tags`), jejich kategorie a vazby na záznamy.
 *
 * Kategorie odpovídá druhu záznamu ({@see TagTarget::category()}) a určuje, kde se štítek
 * nabízí. Přiřazení podle názvu (formuláře i API) chybějící štítek založí a existujícímu
 * doplní kategorii cílového záznamu, takže starší klienti API posílající jen názvy fungují dál.
 */
final class EntityTagRepository
{
    public const DEFAULT_COLOR = '#64748b';
    public const MAX_NAME_LENGTH = 64;

    public function __construct(private readonly Connection $db) {}

    public static function validNames(mixed $names): bool
    {
        return is_array($names) && array_is_list($names) && count($names) <= 64
            && array_all($names, static fn ($name) => is_string($name) && trim($name) !== '' && mb_strlen(trim($name)) <= self::MAX_NAME_LENGTH);
    }

    public static function validColor(mixed $color): bool
    {
        return is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) === 1;
    }

    /** @return list<string>|null Kategorie v kanonickém pořadí, null pro neplatný vstup. */
    public static function normalizeCategories(mixed $categories): ?array
    {
        if (!is_array($categories) || !array_is_list($categories)) return null;
        foreach ($categories as $category) {
            if (!is_string($category) || TagTarget::fromCategory($category) === null) return null;
        }
        return array_values(array_intersect(TagTarget::categories(), $categories));
    }

    /** Našeptávač štítků jedné kategorie. Prefix využívá index (supplier_id, name). */
    public function suggest(TagTarget $target, int $supplierId, string $prefix): array
    {
        $query = $this->db->pdo()->prepare(
            'SELECT t.id, t.name, t.color FROM entity_tags t
             JOIN entity_tag_categories c ON c.tag_id = t.id AND c.category = ?
             WHERE t.supplier_id = ? AND t.name LIKE ? ORDER BY t.name LIMIT 50'
        );
        $query->execute([$target->category(), $supplierId, addcslashes($prefix, '%_\\') . '%']);
        return array_map(self::castTag(...), $query->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Popisky pro obnovení uloženého filtru mimo první stránku našeptávače. */
    public function byIds(int $supplierId, array $ids): array
    {
        if (!$ids) return [];
        $slots = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, name, color FROM entity_tags WHERE supplier_id = ? AND id IN ($slots)");
        $stmt->execute([$supplierId, ...$ids]);
        return array_map(self::castTag(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Nahrazení celé sady se serializuje zámkem vlastníka v transakci volajícího. */
    public function replace(TagTarget $target, int $supplierId, int $entityId, array $names): void
    {
        if (!self::validNames($names)) {
            throw new \InvalidArgumentException('Neplatný seznam štítků.');
        }
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Uložení štítků vyžaduje transakci.');
        }
        $owner = $pdo->prepare($target->ownerLockSql());
        $owner->execute([$supplierId, $entityId]);
        if (!$owner->fetchColumn()) {
            throw new \InvalidArgumentException('Záznam pro přiřazení štítků nenalezen.');
        }
        $pdo->prepare("DELETE FROM {$target->value} WHERE entity_id = ?")->execute([$entityId]);
        if (!$names) return;

        $names = array_values(array_unique(array_map(trim(...), $names)));
        sort($names, SORT_STRING);
        $pairs = implode(', ', array_fill(0, count($names), '(?, ?)'));
        $params = [];
        foreach ($names as $name) {
            array_push($params, $supplierId, $name);
        }
        // Kolace číselníku sjednotí velikost písmen. Zachová se původní název i barva.
        $pdo->prepare("INSERT INTO entity_tags (supplier_id, name) VALUES $pairs ON DUPLICATE KEY UPDATE id = id")
            ->execute($params);
        $slots = implode(',', array_fill(0, count($names), '?'));
        // Přiřazení podle názvu zpřístupní štítek i v kategorii cílového záznamu.
        $pdo->prepare("INSERT INTO entity_tag_categories (tag_id, category)
                       SELECT id, ? FROM entity_tags WHERE supplier_id = ? AND name IN ($slots)
                       ON DUPLICATE KEY UPDATE tag_id = tag_id")
            ->execute([$target->category(), $supplierId, ...$names]);
        $pdo->prepare("INSERT INTO {$target->value} (entity_id, tag_id)
                       SELECT ?, id FROM entity_tags WHERE supplier_id = ? AND name IN ($slots)")
            ->execute([$entityId, $supplierId, ...$names]);
    }

    /**
     * {@see replace()} ve vlastní transakci, pokud volající žádnou neotevřel
     * (zápis klienta s navazujícími zápisy mimo transakci).
     */
    public function save(TagTarget $target, int $supplierId, int $entityId, array $names): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $this->replace($target, $supplierId, $entityId, $names);
            return;
        }
        \MyInvoice\Infrastructure\Database\TransactionFailure::retrying($pdo, fn () => \MyInvoice\Service\Accounting\Bulk\BulkTransaction::run(
            $pdo,
            fn () => $this->replace($target, $supplierId, $entityId, $names),
        ));
    }

    /**
     * Převezme štítky jiného záznamu. Kopie stejného druhu (kopie faktury) bere všechny,
     * jiný druh (šablona → faktura) jen štítky s kategorií cílového záznamu. Cílový
     * záznam je nový a bez štítků; volá se v transakci, která ho založila.
     */
    public function copy(TagTarget $source, int $sourceId, TagTarget $target, int $targetId, int $supplierId): void
    {
        $sql = "INSERT INTO {$target->value} (entity_id, tag_id)
                SELECT ?, m.tag_id FROM {$source->value} m
                JOIN entity_tags t ON t.id = m.tag_id
                WHERE t.supplier_id = ? AND m.entity_id = ?";
        $params = [$targetId, $supplierId, $sourceId];
        if ($source !== $target) {
            $sql .= ' AND EXISTS (SELECT 1 FROM entity_tag_categories c WHERE c.tag_id = m.tag_id AND c.category = ?)';
            $params[] = $target->category();
        }
        $this->db->pdo()->prepare($sql)->execute($params);
    }

    /** @return array<int, list<array{id:int,name:string,color:string}>> */
    public function forEntities(TagTarget $target, int $supplierId, array $ids): array
    {
        if (!$ids) return [];
        $slots = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT m.entity_id, t.id, t.name, t.color FROM {$target->value} m JOIN entity_tags t ON t.id = m.tag_id
             WHERE t.supplier_id = ? AND m.entity_id IN ($slots) ORDER BY t.name"
        );
        $stmt->execute([$supplierId, ...$ids]);
        $result = [];
        foreach ($stmt as $row) {
            $result[(int) $row['entity_id']][] = self::castTag($row);
        }
        return $result;
    }

    /**
     * Doplní `tags` do řádků seznamu jedním dotazem.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function attach(TagTarget $target, int $supplierId, array $rows, string $idKey = 'id'): array
    {
        $tags = $this->forEntities($target, $supplierId, array_map(static fn ($row) => (int) $row[$idKey], $rows));
        foreach ($rows as &$row) {
            $row['tags'] = $tags[(int) $row[$idKey]] ?? [];
        }
        unset($row);
        return $rows;
    }

    public static function validFilter(mixed $filter): bool
    {
        return is_string($filter) && ($filter === '' || $filter === 'none'
            || preg_match('/^[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,63}$/D', $filter) === 1);
    }

    /** Každá podmínka požaduje jeden štítek. Nadřazený dotaz omezuje záznamy na firmu. */
    public static function filter(TagTarget $target, string $entityIdSql, string $filter, array &$where, array &$params): void
    {
        if ($filter === '') return;
        $lookup = "SELECT 1 FROM {$target->value} m WHERE m.entity_id = $entityIdSql";
        if ($filter === 'none') {
            $where[] = "NOT EXISTS ($lookup)";
            return;
        }
        foreach (array_unique(explode(',', $filter)) as $id) {
            $where[] = "EXISTS ($lookup AND m.tag_id = ?)";
            $params[] = (int) $id;
        }
    }

    /**
     * Podmínka fulltextového hledání podle názvu štítku pro OR s ostatními poli.
     * Nekorelovaný poddotaz se materializuje jednou: projde štítky firmy (index
     * supplier_id, name) a jejich vazby (index tag_id, entity_id).
     */
    public static function searchCondition(TagTarget $target, string $entityIdSql, int $supplierId, string $likePattern, array &$params): string
    {
        array_push($params, $supplierId, $likePattern);
        return "$entityIdSql IN (SELECT m.entity_id FROM {$target->value} m
                  JOIN entity_tags t ON t.id = m.tag_id WHERE t.supplier_id = ? AND t.name LIKE ?)";
    }

    // ── Správa číselníku (Nastavení → Štítky, /api/settings/tags) ─────────────────

    /** @return list<array{id:int,name:string,color:string,categories:list<string>}> */
    public function listAll(int $supplierId, ?TagTarget $category = null, string $search = ''): array
    {
        $where = ['t.supplier_id = ?'];
        $params = [$supplierId];
        if ($category !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM entity_tag_categories f WHERE f.tag_id = t.id AND f.category = ?)';
            $params[] = $category->category();
        }
        if ($search !== '') {
            $where[] = 't.name LIKE ?';
            $params[] = '%' . addcslashes($search, '%_\\') . '%';
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT t.id, t.name, t.color, GROUP_CONCAT(c.category) AS categories
             FROM entity_tags t LEFT JOIN entity_tag_categories c ON c.tag_id = t.id
             WHERE ' . implode(' AND ', $where) . '
             GROUP BY t.id ORDER BY t.name'
        );
        $stmt->execute($params);
        return array_map(self::castManaged(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{id:int,name:string,color:string,categories:list<string>}|null */
    public function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT t.id, t.name, t.color, GROUP_CONCAT(c.category) AS categories
             FROM entity_tags t LEFT JOIN entity_tag_categories c ON c.tag_id = t.id
             WHERE t.supplier_id = ? AND t.id = ? GROUP BY t.id'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? self::castManaged($row) : null;
    }

    /** Počet záznamů se štítkem podle kategorie (index tag_id, entity_id). @return array<string,int> */
    public function usage(int $id): array
    {
        $parts = [];
        $params = [];
        foreach (TagTarget::cases() as $target) {
            $parts[] = "SELECT ? AS category, COUNT(*) AS n FROM {$target->value} WHERE tag_id = ?";
            array_push($params, $target->category(), $id);
        }
        $stmt = $this->db->pdo()->prepare(implode(' UNION ALL ', $parts));
        $stmt->execute($params);
        $usage = array_fill_keys(TagTarget::categories(), 0);
        foreach ($stmt as $row) {
            $usage[$row['category']] = (int) $row['n'];
        }
        return $usage;
    }

    /**
     * @param list<string> $categories normalizované {@see normalizeCategories()}
     * @throws DuplicateEntityTag
     */
    public function create(int $supplierId, string $name, string $color, array $categories): int
    {
        $pdo = $this->db->pdo();
        try {
            $pdo->prepare('INSERT INTO entity_tags (supplier_id, name, color) VALUES (?, ?, ?)')
                ->execute([$supplierId, trim($name), strtolower($color)]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) throw new DuplicateEntityTag(trim($name));
            throw $e;
        }
        $id = (int) $pdo->lastInsertId();
        $this->writeCategories($id, $categories);
        return $id;
    }

    /**
     * Částečná změna. Odebraná kategorie odebere štítek i ze záznamů toho druhu,
     * aby se kategorie a skutečná přiřazení nerozcházely. Volá se v transakci.
     *
     * @param list<string>|null $categories
     * @throws DuplicateEntityTag
     */
    public function update(int $supplierId, int $id, ?string $name, ?string $color, ?array $categories): void
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Změna štítku vyžaduje transakci.');
        }
        $lock = $pdo->prepare('SELECT id FROM entity_tags WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $lock->execute([$supplierId, $id]);
        if (!$lock->fetchColumn()) {
            throw new \InvalidArgumentException('Štítek nenalezen.');
        }
        $set = [];
        $params = [];
        if ($name !== null) { $set[] = 'name = ?'; $params[] = trim($name); }
        if ($color !== null) { $set[] = 'color = ?'; $params[] = strtolower($color); }
        if ($set) {
            try {
                $pdo->prepare('UPDATE entity_tags SET ' . implode(', ', $set) . ' WHERE id = ?')->execute([...$params, $id]);
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) throw new DuplicateEntityTag(trim((string) $name));
                throw $e;
            }
        }
        if ($categories === null) return;

        foreach (TagTarget::cases() as $target) {
            if (!in_array($target->category(), $categories, true)) {
                $pdo->prepare("DELETE FROM {$target->value} WHERE tag_id = ?")->execute([$id]);
            }
        }
        $pdo->prepare('DELETE FROM entity_tag_categories WHERE tag_id = ?')->execute([$id]);
        $this->writeCategories($id, $categories);
    }

    /** Vazby na záznamy i kategorie odstraní kaskáda FK. */
    public function delete(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM entity_tags WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $id]);
        return $stmt->rowCount() > 0;
    }

    /** @param list<string> $categories */
    private function writeCategories(int $id, array $categories): void
    {
        if (!$categories) return;
        $pairs = implode(', ', array_fill(0, count($categories), '(?, ?)'));
        $params = [];
        foreach ($categories as $category) {
            array_push($params, $id, $category);
        }
        $this->db->pdo()->prepare("INSERT INTO entity_tag_categories (tag_id, category) VALUES $pairs")->execute($params);
    }

    /** @return array{id:int,name:string,color:string} */
    private static function castTag(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'color' => (string) ($row['color'] ?? self::DEFAULT_COLOR)];
    }

    /** @return array{id:int,name:string,color:string,categories:list<string>} */
    private static function castManaged(array $row): array
    {
        $categories = $row['categories'] !== null ? explode(',', (string) $row['categories']) : [];
        return self::castTag($row) + ['categories' => array_values(array_intersect(TagTarget::categories(), $categories))];
    }
}
