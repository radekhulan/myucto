<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eet;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Pos\PosDeviceProfile;
use PDO;

/**
 * Logická zařízení (pokladny) EET. Kód zařízení je `id_pokl` datové zprávy
 * a nese vlastní číselnou řadu účtenek (`sequence_year`, `next_sequence`).
 *
 * Zařízení se nemaže, jen deaktivuje — záznamy na něj odkazují a čítač řady
 * se nesmí ztratit. Kód nejde změnit, jakmile zařízení vydalo první číslo.
 */
final class EetDeviceRepository
{
    private const COLUMNS = 'd.id, d.unit_id, d.code, d.name, d.cash_register_id, d.delegation, d.delegating_eic, d.active, d.sequence_year, d.next_sequence,
        d.created_at, d.updated_at, d.pos_profile, d.stock_warehouse_id, w.name AS stock_warehouse_name,
        (w.is_active = 1 AND w.is_sellable = 1) AS stock_warehouse_available, u.unit_number, u.name AS unit_name, u.valid_from AS unit_valid_from, u.valid_to AS unit_valid_to';

    public function __construct(private readonly Connection $db) {}

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM eet_devices d
               JOIN eet_units u ON u.supplier_id = d.supplier_id AND u.id = d.unit_id
               LEFT JOIN warehouses w ON w.supplier_id = d.supplier_id AND w.id = d.stock_warehouse_id
              WHERE d.supplier_id = ? AND d.id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? self::present($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public function listFor(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM eet_devices d
               JOIN eet_units u ON u.supplier_id = d.supplier_id AND u.id = d.unit_id
               LEFT JOIN warehouses w ON w.supplier_id = d.supplier_id AND w.id = d.stock_warehouse_id
              WHERE d.supplier_id = ?
              ORDER BY d.active DESC, d.code, d.id'
        );
        $stmt->execute([$supplierId]);
        return array_map(self::present(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Poslední tržba zadaných zařízení firmy: pořadové číslo a čas téže tržby.
     * Alokace čísla a vložení tržby jsou v jedné transakci, takže běžná cesta vyhledá
     * poslední přidělené číslo po unikátním indexu (device_id, sequence_number).
     * Pokud odpovídající řádek chybí, seřadí se jen záznamy dotčeného zařízení podle
     * roku a číselné části. Číslo má nejméně šest číslic a může být i delší.
     *
     * @param list<int> $deviceIds
     * @return array<int, array{sequence_number:string, sale_at:string}> podle id zařízení; bez tržby chybí
     */
    public function lastSales(int $supplierId, array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $devices = implode(', ', array_fill(0, count($deviceIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT d.id AS device_id, r.sequence_number, r.sale_at, r.sale_at_offset
               FROM eet_devices d
               LEFT JOIN eet_records r ON r.device_id = d.id AND r.supplier_id = d.supplier_id
                AND d.next_sequence > 1 AND r.status <> 'external'
                AND r.sequence_number = CONVERT(CONCAT(d.sequence_year, '/',
                    CASE WHEN d.next_sequence <= 1000000 THEN LPAD(CAST(d.next_sequence AS SIGNED) - 1, 6, '0')
                         ELSE CAST(d.next_sequence AS SIGNED) - 1 END) USING ascii) COLLATE ascii_bin
              WHERE d.supplier_id = ? AND d.id IN ({$devices})"
        );
        $stmt->execute([$supplierId, ...$deviceIds]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $missing = [];
        foreach ($rows as $row) {
            if ($row['sequence_number'] === null) {
                $missing[] = (int) $row['device_id'];
            }
        }
        if ($missing !== []) {
            $branch = "(SELECT device_id, sequence_number, sale_at, sale_at_offset FROM eet_records
                          WHERE supplier_id = ? AND device_id = ? AND sequence_number IS NOT NULL AND status <> 'external'
                          ORDER BY CAST(SUBSTRING_INDEX(sequence_number, '/', 1) AS UNSIGNED) DESC,
                                   CAST(SUBSTRING_INDEX(sequence_number, '/', -1) AS UNSIGNED) DESC LIMIT 1)";
            $params = [];
            foreach ($missing as $deviceId) {
                array_push($params, $supplierId, $deviceId);
            }
            $stmt = $this->db->pdo()->prepare(implode(' UNION ALL ', array_fill(0, count($missing), $branch)));
            $stmt->execute($params);
            array_push($rows, ...$stmt->fetchAll(\PDO::FETCH_ASSOC));
        }
        $out = [];
        foreach ($rows as $row) {
            if ($row['sequence_number'] === null) {
                continue;
            }
            $out[(int) $row['device_id']] = [
                'sequence_number' => (string) $row['sequence_number'],
                'sale_at' => (new \DateTimeImmutable((string) $row['sale_at'] . (string) $row['sale_at_offset']))->format(DATE_ATOM),
            ];
        }
        return $out;
    }

    /** Počet aktivních zařízení na jednotce účinné k danému dni. */
    public function countActiveOn(int $supplierId, string $date): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM eet_devices d
               JOIN eet_units u ON u.supplier_id = d.supplier_id AND u.id = d.unit_id
              WHERE d.supplier_id = ? AND d.active = 1 AND d.pos_profile <> ? AND u.unit_number IS NOT NULL
                AND u.valid_from <= ? AND (u.valid_to IS NULL OR u.valid_to >= ?)'
        );
        $stmt->execute([$supplierId, PosDeviceProfile::Kitchen->value, $date, $date]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(int $supplierId, array $input): array
    {
        $data = $this->validate($supplierId, $input, null);
        $this->assertUniqueCode($supplierId, $data['code'], null);
        $this->db->pdo()->prepare(
            'INSERT INTO eet_devices (supplier_id, unit_id, code, name, cash_register_id, stock_warehouse_id,
                                      delegation, delegating_eic, active, pos_profile, pos_profile_changed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(?, UTC_TIMESTAMP(6), NULL))'
        )->execute([
            $supplierId, $data['unit_id'], $data['code'], $data['name'], $data['cash_register_id'], $data['stock_warehouse_id'],
            $data['delegation']->mode, $data['delegation']->delegatingEic, $data['active'] ? 1 : 0, $data['pos_profile']->value,
            $data['pos_profile'] === PosDeviceProfile::Standard ? 0 : 1,
        ]);
        return $this->find($supplierId, (int) $this->db->pdo()->lastInsertId())
            ?? throw new \RuntimeException('Uložené zařízení se nepodařilo načíst.');
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function update(int $supplierId, int $id, array $input): array
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $id, $input): array {
            $ownsTransaction = !$pdo->inTransaction();
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }
            try {
                $settings = $pdo->prepare('SELECT default_device_id FROM eet_settings WHERE supplier_id = ? FOR UPDATE');
                $settings->execute([$supplierId]);
                $isDefault = (int) $settings->fetchColumn() === $id;
                $locked = $this->findStateForUpdate($supplierId, $id);
                $current = $locked !== null ? $this->find($supplierId, $id) : null;
                if ($current === null) {
                    throw EetException::notFound('Zařízení EET nebylo nalezeno.');
                }
                $data = $this->validate($supplierId, $input, $current);
                $profileChanged = $data['pos_profile']->value !== $locked['pos_profile'];
                if ($profileChanged && $data['pos_profile'] === PosDeviceProfile::Kitchen) {
                    $this->assertCanBecomeKitchen($supplierId, $id, $isDefault, $current['cash_register_id']);
                }
                if ($data['code'] !== $current['code'] && ($current['next_sequence'] > 1 || $current['sequence_year'] !== null)) {
                    throw new EetException(EetException::CONFLICT, 'Kód zařízení nelze změnit, zařízení už vydalo účtenky. Založte nové zařízení.', 409, ['field' => 'code']);
                }
                $this->assertUniqueCode($supplierId, $data['code'], $id);
                $pdo->prepare(
                    'UPDATE eet_devices SET unit_id = ?, code = ?, name = ?, cash_register_id = ?, stock_warehouse_id = ?,
                                            delegation = ?, delegating_eic = ?, active = ?, pos_profile = ?,
                                            pos_profile_changed_at = IF(?, UTC_TIMESTAMP(6), pos_profile_changed_at)
                      WHERE supplier_id = ? AND id = ?'
                )->execute([
                    $data['unit_id'], $data['code'], $data['name'], $data['cash_register_id'], $data['stock_warehouse_id'],
                    $data['delegation']->mode, $data['delegation']->delegatingEic, $data['active'] ? 1 : 0, $data['pos_profile']->value,
                    (int) $profileChanged, $supplierId, $id,
                ]);
                if (!$data['active']) {
                    $this->clearDefault($supplierId, $id);
                }
                $saved = $this->find($supplierId, $id) ?? throw EetException::notFound('Zařízení EET nebylo nalezeno.');
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return $saved;
            } catch (\Throwable $exception) {
                if ($ownsTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        });
    }

    /** @return array{active:mixed, delegation:string, pos_profile:string}|null */
    public function findStateForUpdate(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT active, delegation, pos_profile FROM eet_devices WHERE supplier_id = ? AND id = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function assertCanBecomeKitchen(int $supplierId, int $id, bool $isDefault, ?int $cashRegisterId): void
    {
        if ($isDefault) {
            throw new EetException(EetException::CONFLICT,
                'Výchozí zařízení EET přijímá tržby. Nejdřív nastavte jiné výchozí zařízení.', 409, ['field' => 'pos_profile']);
        }

        $pdo = $this->db->pdo();
        $shift = $pdo->prepare(
            'SELECT id FROM pos_shifts
              WHERE supplier_id = ? AND (active_device_id = ? OR (device_id IS NULL AND active_register_id = ?))
              LIMIT 1 FOR UPDATE'
        );
        $shift->execute([$supplierId, $id, $cashRegisterId]);
        if ($shift->fetchColumn() !== false) {
            throw new EetException(EetException::CONFLICT,
                'Na zařízení je otevřená pokladní směna. Před změnou režimu ji uzavřete.', 409, ['field' => 'pos_profile']);
        }

        $terminal = $pdo->prepare(
            'SELECT id FROM pos_terminal_attempts WHERE supplier_id = ? AND active_device_id = ? LIMIT 1 FOR UPDATE'
        );
        $terminal->execute([$supplierId, $id]);
        if ($terminal->fetchColumn() !== false) {
            throw new EetException(EetException::CONFLICT,
                'Na zařízení čeká rozpracovaná platba na terminálu. Dokončete ji před změnou režimu.', 409, ['field' => 'pos_profile']);
        }

        $reversal = $pdo->prepare(
            "SELECT r.attempt_id FROM pos_terminal_reversals r
             JOIN pos_terminal_attempts a ON a.supplier_id = r.supplier_id AND a.id = r.attempt_id
             LEFT JOIN invoices i ON i.supplier_id = r.supplier_id AND i.id = r.credit_note_id
             WHERE r.supplier_id = ? AND a.device_id = ?
               AND (r.status = 'pending' OR (r.status = 'confirmed' AND (i.id IS NULL OR i.status <> 'paid')))
             LIMIT 1 FOR UPDATE"
        );
        $reversal->execute([$supplierId, $id]);
        if ($reversal->fetchColumn() !== false) {
            throw new EetException(EetException::CONFLICT,
                'Na zařízení čeká nedokončené storno na terminálu. Dokončete ho před změnou režimu.', 409, ['field' => 'pos_profile']);
        }
    }

    /** @return array<string,mixed> */
    public function deactivate(int $supplierId, int $id): array
    {
        if ($this->find($supplierId, $id) === null) {
            throw EetException::notFound('Zařízení EET nebylo nalezeno.');
        }
        $this->db->pdo()->prepare('UPDATE eet_devices SET active = 0 WHERE supplier_id = ? AND id = ?')
            ->execute([$supplierId, $id]);
        $this->clearDefault($supplierId, $id);
        return $this->find($supplierId, $id) ?? throw EetException::notFound('Zařízení EET nebylo nalezeno.');
    }

    private function clearDefault(int $supplierId, int $id): void
    {
        $this->db->pdo()->prepare('UPDATE eet_settings SET default_device_id = NULL WHERE supplier_id = ? AND default_device_id = ?')
            ->execute([$supplierId, $id]);
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $current
     * @return array{unit_id:int,code:string,name:string,cash_register_id:?int,stock_warehouse_id:?int,delegation:EetDelegation,active:bool,pos_profile:PosDeviceProfile}
     */
    private function validate(int $supplierId, array $input, ?array $current): array
    {
        $pick = static fn (string $key): mixed => array_key_exists($key, $input) ? $input[$key] : ($current[$key] ?? null);

        $unitId = self::positiveInt($pick('unit_id'));
        if ($unitId === null) {
            throw EetException::validation('Vyberte evidenční jednotku zařízení.', ['field' => 'unit_id']);
        }
        $unit = $this->db->pdo()->prepare('SELECT unit_number FROM eet_units WHERE supplier_id = ? AND id = ?');
        $unit->execute([$supplierId, $unitId]);
        $unitNumber = $unit->fetch(\PDO::FETCH_NUM);
        if ($unitNumber === false) {
            throw EetException::validation('Vybraná jednotka EET ve firmě neexistuje.', ['field' => 'unit_id']);
        }
        if ($unitNumber[0] === null) {
            throw EetException::validation(
                'Vybraná jednotka ještě nemá číslo z DIS+. Oznamte ji v DIS+ a číslo doplňte u jednotky.',
                ['field' => 'unit_id'],
            );
        }

        $code = $pick('code');
        $code = is_string($code) ? trim($code) : '';
        if (!EetIdentifiers::isDeviceCode($code)) {
            throw EetException::validation(
                'Kód zařízení (id_pokl) má 1–20 znaků z písmen bez diakritiky, číslic, mezery a znaků . , : ; / # - _',
                ['field' => 'code'],
            );
        }
        $name = $pick('name');
        $name = is_scalar($name) ? trim((string) $name) : '';
        if ($name === '' || mb_strlen($name) > 120) {
            throw EetException::validation('Název zařízení je povinný a může mít nejvýš 120 znaků.', ['field' => 'name']);
        }

        $rawRegister = $pick('cash_register_id');
        $cashRegisterId = null;
        if ($rawRegister !== null && $rawRegister !== '' && $rawRegister !== 0) {
            $cashRegisterId = self::positiveInt($rawRegister);
            $register = $this->db->pdo()->prepare('SELECT id FROM cash_registers WHERE supplier_id = ? AND id = ?');
            $register->execute([$supplierId, $cashRegisterId ?? 0]);
            if ($cashRegisterId === null || $register->fetchColumn() === false) {
                throw EetException::validation('Vybraná pokladna ve firmě neexistuje.', ['field' => 'cash_register_id']);
            }
        }

        $rawWarehouse = $pick('stock_warehouse_id');
        $stockWarehouseId = self::positiveInt($rawWarehouse);
        if (array_key_exists('stock_warehouse_id', $input) && $rawWarehouse !== null) {
            $warehouse = $this->db->pdo()->prepare(
                'SELECT w.id FROM warehouses w JOIN supplier s ON s.id = w.supplier_id AND s.stock_enabled = 1
                  WHERE w.supplier_id = ? AND w.id = ? AND w.is_active = 1 AND w.is_sellable = 1',
            );
            $warehouse->execute([$supplierId, $stockWarehouseId ?? 0]);
            if ($stockWarehouseId === null || $warehouse->fetchColumn() === false) {
                throw EetException::validation('Vyberte aktivní prodejní sklad této firmy.', ['field' => 'stock_warehouse_id']);
            }
        }

        $profile = array_key_exists('pos_profile', $input) ? $input['pos_profile'] : ($current['pos_profile'] ?? PosDeviceProfile::Standard->value);
        $profile = is_string($profile) ? PosDeviceProfile::tryFrom($profile) : null;
        if ($profile === null) {
            throw EetException::validation('Vyberte platný režim prodejní pokladny.', ['field' => 'pos_profile']);
        }

        $active = $pick('active');
        $active = $active === null ? true : filter_var($active, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($active === null) {
            throw EetException::validation('Příznak aktivního zařízení musí být true/false.', ['field' => 'active']);
        }

        $delegation = $this->delegation($supplierId, $pick);
        // Zařízení v pověření dostává tržby jen výslovnou volbou: pokladna ho nevybere
        // automaticky a nesmí být výchozím zařízením firmy.
        if ($delegation->isDelegated()) {
            if ($cashRegisterId !== null) {
                throw EetException::validation(
                    'Zařízení s evidencí v pověření nelze přiřadit pokladně: tržby z jejích dokladů by se tiše evidovaly v pověření.',
                    ['field' => 'cash_register_id'],
                );
            }
            if ($current !== null && $this->isDefault($supplierId, (int) $current['id'])) {
                throw EetException::validation(
                    'Výchozí zařízení firmy nemůže evidovat v pověření. Nejdřív nastavte jiné výchozí zařízení.',
                    ['field' => 'delegation'],
                );
            }
        }

        return [
            'unit_id' => $unitId,
            'code' => $code,
            'name' => $name,
            'cash_register_id' => $cashRegisterId,
            'stock_warehouse_id' => $stockWarehouseId,
            'delegation' => $delegation,
            'active' => $active,
            'pos_profile' => $profile,
        ];
    }

    private function isDefault(int $supplierId, int $deviceId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM eet_settings WHERE supplier_id = ? AND default_device_id = ?');
        $stmt->execute([$supplierId, $deviceId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Kódy zařízení, u kterých je dané EIČ pověřujícím poplatníkem.
     *
     * @return list<string>
     */
    public function codesDelegatedBy(int $supplierId, string $eic): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT code FROM eet_devices WHERE supplier_id = ? AND delegation <> 'none' AND delegating_eic = ? ORDER BY code"
        );
        $stmt->execute([$supplierId, $eic]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Pověření zařízení (situace 4 a 5 metodiky). Při druhu `none` se EIČ pověřujícího
     * zahodí, aby přepnutí zpět na vlastní evidenci nenechalo v zařízení starou hodnotu.
     *
     * @param \Closure(string):mixed $pick
     */
    private function delegation(int $supplierId, \Closure $pick): EetDelegation
    {
        $mode = $pick('delegation') ?? EetDelegation::NONE;
        if (!is_string($mode) || !in_array($mode, EetDelegation::MODES, true)) {
            throw EetException::validation('Druh pověření musí být none, single nebo multiple.', ['field' => 'delegation']);
        }
        $rawEic = $mode === EetDelegation::NONE ? null : $pick('delegating_eic');
        $eic = is_string($rawEic) && trim($rawEic) !== '' ? EetIdentifiers::normalizeEic($rawEic) : null;
        if ($rawEic !== null && !is_string($rawEic)) {
            throw EetException::validation('EIČ pověřujícího poplatníka musí být text.', ['field' => 'delegating_eic']);
        }
        $delegation = new EetDelegation($mode, $eic);
        $stmt = $this->db->pdo()->prepare('SELECT eic FROM eet_settings WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        $taxpayer = $stmt->fetchColumn();
        $violation = $delegation->violation(is_string($taxpayer) ? $taxpayer : null);
        if ($violation !== null) {
            throw EetException::validation($violation['message'], ['field' => $violation['field']]);
        }
        return $delegation;
    }

    private function assertUniqueCode(int $supplierId, string $code, ?int $exceptId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM eet_devices WHERE supplier_id = ? AND code = ?');
        $stmt->execute([$supplierId, $code]);
        $id = $stmt->fetchColumn();
        if ($id !== false && (int) $id !== $exceptId) {
            throw new EetException(EetException::CONFLICT, 'Zařízení s tímto kódem už ve firmě existuje.', 409, ['field' => 'code']);
        }
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'unit_id' => (int) $row['unit_id'],
            'unit_number' => (int) $row['unit_number'],
            'unit_name' => (string) $row['unit_name'],
            'unit_valid_from' => (string) $row['unit_valid_from'],
            'unit_valid_to' => $row['unit_valid_to'] === null ? null : (string) $row['unit_valid_to'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'pos_profile' => (string) $row['pos_profile'],
            'cash_register_id' => $row['cash_register_id'] === null ? null : (int) $row['cash_register_id'],
            'stock_warehouse_id' => $row['stock_warehouse_id'] === null ? null : (int) $row['stock_warehouse_id'],
            'stock_warehouse_name' => $row['stock_warehouse_name'],
            'stock_warehouse_available' => $row['stock_warehouse_id'] === null || (bool) $row['stock_warehouse_available'],
            'delegation' => (string) $row['delegation'],
            'delegating_eic' => $row['delegating_eic'] === null ? null : (string) $row['delegating_eic'],
            'active' => (int) $row['active'] === 1,
            'sequence_year' => $row['sequence_year'] === null ? null : (int) $row['sequence_year'],
            'next_sequence' => (int) $row['next_sequence'],
            'created_at' => EetTime::iso($row['created_at']),
            'updated_at' => EetTime::iso($row['updated_at']),
        ];
    }
}
