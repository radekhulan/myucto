<?php
declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use PDO;

final class ProcurementSettings
{
    private const FLAGS = ['enabled','contracts_enabled','short_approval','budget_enabled','forecast_enabled','ai_enabled','alerts_enabled'];

    public function __construct(private readonly Connection $db, private readonly PurchaseApprovalWorkflowSettingsRepository $flow) {}

    public function get(int $supplierId, bool $lock = false): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM procurement_settings WHERE supplier_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $out = self::values($row);
        $flow = $lock ? $this->flow->get($supplierId, true) : $this->flow->options($supplierId);
        $out['managed'] = (bool) $flow['managed'];
        $out['exclude_self'] = (bool) $flow['exclude_self'];
        $out['enabled'] = $out['enabled'] && $out['managed'];
        $out['revision'] = (int) ($row['revision'] ?? 0);
        return $out;
    }

    private static function values(array $input): array
    {
        $out = [];
        foreach (self::FLAGS as $flag) {
            $value = $input[$flag] ?? false;
            if (!in_array($value, [false,true,0,1,'0','1'], true)) throw new ProcurementException('invalid_flag', 'Neplatná hodnota přepínače.');
            $out[$flag] = (bool) $value;
        }
        foreach (['qty_tolerance','price_tolerance'] as $name) {
            $value = $input[$name] ?? 0;
            if (!is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
                throw new ProcurementException('invalid_tolerance', 'Tolerance musí být mezi 0 a 100 %.');
            }
            $out[$name] = round((float) $value, 2);
        }
        return $out;
    }

    public function save(int $sid, int $actor, array $input): array
    {
        $current = $this->get($sid, true);
        if ((int) ($input['revision'] ?? -1) !== $current['revision']) {
            throw new ProcurementException('stale_settings', 'Nastavení se mezitím změnilo. Obnovte stránku.', 409);
        }
        $out = self::values($input + $current);
        if ($out['enabled'] && !$current['managed']) {
            throw new ProcurementException('flow_required', 'Nejdříve aktivujte řízený oběh dokladů.', 409);
        }
        if ($current['enabled'] && (!$out['enabled'] || ($current['contracts_enabled'] && !$out['contracts_enabled']))) {
            $onlyContracts = $out['enabled'] ? " AND kind='contract'" : '';
            $active = $this->db->pdo()->prepare("SELECT 1 FROM procurement_documents WHERE supplier_id=? AND status IN ('draft','pending','approved','rejected') $onlyContracts LIMIT 1 FOR UPDATE");
            $active->execute([$sid]);
            if ($active->fetchColumn()) throw new ProcurementException('active_purchases','Nejdříve v řízeném nákupu dokončete nebo stornujte otevřené doklady.',409);
        }
        $fields = implode(', ', array_map(static fn ($k) => "$k = ?", array_keys($out)));
        $data = array_map(static fn ($v) => is_bool($v) ? (int) $v : $v, array_values($out));
        $sql = $current['revision'] === 0
            ? "INSERT INTO procurement_settings SET $fields, supplier_id = ?, revision = 1"
            : "UPDATE procurement_settings SET $fields, revision = revision + 1 WHERE supplier_id = ?";
        $this->db->pdo()->prepare($sql)->execute([...$data, $sid]);
        $this->db->pdo()->prepare("INSERT INTO procurement_changes (supplier_id, revision, actor_id, action, snapshot) VALUES (?, ?, ?, 'settings', ?)")
            ->execute([$sid, $current['revision'] + 1, $actor, json_encode($out, JSON_THROW_ON_ERROR)]);
        return $this->get($sid, true);
    }
}
