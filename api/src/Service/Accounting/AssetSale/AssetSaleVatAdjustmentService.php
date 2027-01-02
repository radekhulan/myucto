<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\AssetSale;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AssetRepository;
use MyInvoice\Service\Accounting\Assets\AssetException;
use MyInvoice\Service\Report\VatDeductionAdjustmentService;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

/**
 * Jednorázová úprava odpočtu DPH při prodeji dlouhodobého majetku (§ 78d ZDPH), včetně
 * významné opravy nemovité věci (§ 78da). Jde na ř. 60 přiznání za období prodeje.
 *
 *     úprava = daň na vstupu × (nárok při prodeji − původní nárok) / lhůta × zbývající roky
 *
 * Nárok při prodeji je 100 % u zdanitelného plnění a 0 % u osvobozeného bez nároku na odpočet.
 * Do zbývajících let se počítá i rok prodeje. § 78d odst. 1 odkazuje na § 78a, platí tedy i jeho
 * odst. 3: rozdíl do 10 procentních bodů se neupravuje.
 *
 * Návrh vychází z karty, pořizovacího dokladu a prodejní faktury. Do přiznání vstoupí jen to,
 * co uživatel uloží: původní nárok ani daň na vstupu z převzaté karty odvodit nejde.
 */
final class AssetSaleVatAdjustmentService
{
    public const KINDS = ['asset', 'improvement', 'repair'];

    public function __construct(
        private readonly Connection $db,
        private readonly AssetRepository $assets,
    ) {}

    public static function remainingYears(string $acquiredOn, int $periodYears, string $soldOn): int
    {
        $elapsed = (int) substr($soldOn, 0, 4) - (int) substr($acquiredOn, 0, 4);

        return $elapsed < 0 ? 0 : max(0, $periodYears - $elapsed);
    }

    public static function amount(float $inputVat, int $originalRatio, int $supplyRatio, string $acquiredOn, int $periodYears, string $soldOn): float
    {
        $diff = $supplyRatio - $originalRatio;
        if (abs($diff) <= VatDeductionAdjustmentService::RATIO_TOLERANCE_POINTS) {
            return 0.0;
        }

        return round($inputVat * $diff / 100 / $periodYears * self::remainingYears($acquiredOn, $periodYears, $soldOn), 2);
    }

    /**
     * Stav úpravy pro kartu majetku.
     *
     * `state`: not_applicable (karta není prodaná nebo firma nebyla plátcem), saved, needs_input
     * (chybí údaj), proposed (vychází nenulová úprava), not_needed.
     *
     * @return array{state:string, sale_date:?string, supply_ratio_pct:?int, total:float, items:list<array<string,mixed>>}
     */
    public function forAsset(int $supplierId, int $assetId): array
    {
        $asset = $this->assets->find($supplierId, $assetId)
            ?? throw new AssetException('not_found', 'Majetek nenalezen.', 404);
        $soldOn = (string) ($asset['disposal_date'] ?? '');
        if ($asset['status'] !== 'disposed' || $asset['disposal_type'] !== 'sold' || $soldOn === ''
            || !VatStatusService::flagsAt($this->db->pdo(), $supplierId, $soldOn)['is_vat_payer']) {
            return ['state' => 'not_applicable', 'sale_date' => null, 'supply_ratio_pct' => null, 'total' => 0.0, 'items' => []];
        }

        $saved = $this->saved($supplierId, $assetId);
        $supplyRatio = $saved !== [] ? (int) $saved[0]['supply_ratio_pct'] : $this->supplyRatio($supplierId, $asset);
        $items = $saved !== [] ? $saved : $this->proposal($supplierId, $asset);
        $missing = false;
        foreach ($items as &$item) {
            $item['remaining_years'] = self::remainingYears($item['acquired_on'], $item['period_years'], $soldOn);
            $known = $supplyRatio !== null && $item['input_vat'] !== null && $item['original_ratio_pct'] !== null;
            $item['amount'] = $known
                ? self::amount($item['input_vat'], $item['original_ratio_pct'], $supplyRatio, $item['acquired_on'], $item['period_years'], $soldOn)
                : null;
            $missing = $missing || (!$known && $item['remaining_years'] > 0);
            unset($item['supply_ratio_pct']);
        }
        unset($item);
        $total = round(array_sum(array_column($items, 'amount')), 2);

        return [
            'state' => match (true) {
                $saved !== [] => 'saved',
                $missing => 'needs_input',
                $total !== 0.0 => 'proposed',
                default => 'not_needed',
            },
            'sale_date' => $soldOn,
            'supply_ratio_pct' => $supplyRatio,
            'total' => $total,
            'items' => $items,
        ];
    }

    /**
     * Uloží úpravu prodané karty (nahradí předchozí). Částky počítá server.
     *
     * @param list<mixed> $input
     */
    public function save(int $supplierId, int $assetId, mixed $supplyRatio, array $input, ?int $userId): array
    {
        if ($supplyRatio !== 0 && $supplyRatio !== 100) {
            throw new AssetException('validation_failed', 'Zvolte, zda byl prodej zdanitelný, nebo osvobozený bez nároku na odpočet.');
        }
        if ($input === [] || count($input) > 100) {
            throw new AssetException('validation_failed', 'Zadejte aspoň jeden řádek úpravy.');
        }
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $asset = $this->assets->findForUpdate($supplierId, $assetId)
                ?? throw new AssetException('not_found', 'Majetek nenalezen.', 404);
            $soldOn = (string) ($asset['disposal_date'] ?? '');
            if ($asset['status'] !== 'disposed' || $asset['disposal_type'] !== 'sold' || $soldOn === '') {
                throw new AssetException('invalid_status', 'Úprava odpočtu se zadává u prodaného majetku.');
            }
            if (!VatStatusService::flagsAt($pdo, $supplierId, $soldOn)['is_vat_payer']) {
                throw new AssetException('not_vat_payer', 'Ke dni prodeje firma nebyla plátcem DPH, úprava se neprovádí.');
            }
            $rows = array_map(fn (mixed $row): array => $this->validated($row, $soldOn), array_values($input));
            $this->delete($supplierId, $assetId);
            $insert = $pdo->prepare(
                'INSERT INTO asset_sale_vat_adjustments
                    (supplier_id, asset_id, kind, label, acquired_on, period_years, input_vat, original_ratio_pct, supply_ratio_pct, amount, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($rows as $r) {
                $insert->execute([
                    $supplierId, $assetId, $r['kind'], $r['label'], $r['acquired_on'], $r['period_years'], $r['input_vat'],
                    $r['original_ratio_pct'], $supplyRatio,
                    self::amount($r['input_vat'], $r['original_ratio_pct'], $supplyRatio, $r['acquired_on'], $r['period_years'], $soldOn),
                    $userId,
                ]);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->forAsset($supplierId, $assetId);
    }

    public function delete(int $supplierId, int $assetId): void
    {
        $this->db->pdo()->prepare('DELETE FROM asset_sale_vat_adjustments WHERE supplier_id = ? AND asset_id = ?')
            ->execute([$supplierId, $assetId]);
    }

    /** Uložené úpravy za prodeje v období, podklad ř. 60. */
    public function totalForReturn(int $supplierId, string $from, string $to): float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(v.amount), 0)
               FROM asset_sale_vat_adjustments v
               JOIN assets a ON a.id = v.asset_id AND a.supplier_id = v.supplier_id
              WHERE v.supplier_id = ? AND a.status = 'disposed' AND a.disposal_type = 'sold'
                AND a.disposal_date BETWEEN ? AND ?"
        );
        $stmt->execute([$supplierId, $from, $to]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Prodeje období, u kterých úprava vychází nebo ji bez doplnění nejde vyloučit. U zdanitelného
     * prodeje může vyjít jen kladná úprava, která je právem plátce, proto se neznámé údaje hlásí
     * jen u prodeje osvobozeného nebo neurčeného.
     *
     * @return list<string>
     */
    public function warningsForReturn(int $supplierId, string $from, string $to): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.inventory_number, a.name FROM assets a
              WHERE a.supplier_id = ? AND a.status = 'disposed' AND a.disposal_type = 'sold'
                AND a.disposal_date BETWEEN ? AND ?
                AND NOT EXISTS (SELECT 1 FROM asset_sale_vat_adjustments v WHERE v.supplier_id = a.supplier_id AND v.asset_id = a.id)
              ORDER BY a.disposal_date, a.id"
        );
        $stmt->execute([$supplierId, $from, $to]);
        $warnings = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = $this->forAsset($supplierId, (int) $row['id']);
            $asset = "Prodaný majetek {$row['inventory_number']} ({$row['name']})";
            if ($status['state'] === 'proposed') {
                $warnings[] = $asset . ': podle § 78d ZDPH ' . ($status['total'] < 0 ? 'je nutné snížit' : 'můžete zvýšit') . ' odpočet o '
                    . number_format(abs($status['total']), 2, ',', ' ') . ' Kč na ř. 60. Návrh potvrďte na kartě majetku.';
            } elseif ($status['state'] === 'needs_input' && $status['supply_ratio_pct'] !== 100) {
                $warnings[] = $asset . ': ověřte úpravu odpočtu podle § 78d ZDPH a doplňte ji na kartě majetku, v ř. 60 zatím není.';
            }
        }

        return $warnings;
    }

    /** @return list<array<string,mixed>> */
    private function saved(int $supplierId, int $assetId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT kind, label, acquired_on, period_years, input_vat, original_ratio_pct, supply_ratio_pct
               FROM asset_sale_vat_adjustments WHERE supplier_id = ? AND asset_id = ? ORDER BY id'
        );
        $stmt->execute([$supplierId, $assetId]);

        return array_map(static fn (array $r): array => [
            'kind' => (string) $r['kind'],
            'label' => (string) $r['label'],
            'acquired_on' => (string) $r['acquired_on'],
            'period_years' => (int) $r['period_years'],
            'input_vat' => (float) $r['input_vat'],
            'original_ratio_pct' => (int) $r['original_ratio_pct'],
            'supply_ratio_pct' => (int) $r['supply_ratio_pct'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Daň na vstupu a původní nárok majetku a jeho technických zhodnocení: z evidence § 78a, když
     * v ní karta je, jinak z pořizovacích dokladů.
     *
     * @param array<string,mixed> $asset
     * @return list<array<string,mixed>>
     */
    public function proposal(int $supplierId, array $asset): array
    {
        $registered = $this->registered($supplierId, (int) $asset['id']);
        if ($registered !== []) {
            return $registered;
        }
        $years = self::periodYears($asset);
        [$vat, $ratio] = $this->inputVat(
            $supplierId,
            (int) ($asset['purchase_invoice_id'] ?? 0),
            (int) ($asset['purchase_invoice_item_id'] ?? 0),
            (float) $asset['input_price'],
        );
        $items = [[
            'kind' => 'asset', 'label' => (string) $asset['name'], 'acquired_on' => (string) $asset['acquisition_date'],
            'period_years' => $years, 'input_vat' => $vat, 'original_ratio_pct' => $ratio,
        ]];
        foreach ($this->assets->improvements((int) $asset['id']) as $improvement) {
            [$vat, $ratio] = $this->inputVat($supplierId, (int) ($improvement['purchase_invoice_id'] ?? 0), 0, (float) $improvement['amount']);
            $items[] = [
                'kind' => 'improvement', 'label' => (string) ($improvement['description'] ?: 'Technické zhodnocení'),
                'acquired_on' => (string) $improvement['completed_on'], 'period_years' => $years, 'input_vat' => $vat, 'original_ratio_pct' => $ratio,
            ];
        }

        return $items;
    }

    /** @return list<array<string,mixed>> */
    private function registered(int $supplierId, int $assetId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT label, acquired_on, period_years, original_vat, original_ratio_pct
               FROM vat_deduction_adjustments WHERE supplier_id = ? AND asset_id = ? ORDER BY acquired_on, id'
        );
        $stmt->execute([$supplierId, $assetId]);

        return array_map(static fn (array $r): array => [
            'kind' => 'asset', 'label' => (string) $r['label'], 'acquired_on' => (string) $r['acquired_on'],
            'period_years' => (int) $r['period_years'], 'input_vat' => (float) $r['original_vat'], 'original_ratio_pct' => (int) $r['original_ratio_pct'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Stavby a pozemky (účty 021, 031 a odpisové skupiny 4 až 6) mají lhůtu deset let, ostatní pět.
     *
     * @param array<string,mixed> $asset
     */
    private static function periodYears(array $asset): int
    {
        return preg_match('/^(021|031)/', (string) $asset['asset_account_code']) === 1 || (int) ($asset['tax_group'] ?? 0) >= 4 ? 10 : 5;
    }

    /**
     * Daň na vstupu a původní nárok z pořizovacího dokladu. Null = z dokladu určit nejde: chybí
     * vazba, doklad nese i jiná plnění, daň přiznal příjemce nebo šlo o krácený nárok (§ 76).
     *
     * @return array{0:?float, 1:?int}
     */
    private function inputVat(int $supplierId, int $invoiceId, int $itemId, float $price): array
    {
        if ($invoiceId === 0) {
            return [null, null];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.reverse_charge, p.vat_deduction, p.vat_deduction_percent, COALESCE(c.code, 'CZK') AS currency, p.exchange_rate,
                    SUM(i.total_without_vat) AS base, SUM(i.total_vat) AS vat, SUM(i.import_tax_vat_czk) AS vat_czk
               FROM purchase_invoices p
               JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
          LEFT JOIN currencies c ON c.id = p.currency_id
              WHERE p.id = ? AND p.supplier_id = ? AND (? = 0 OR i.id = ?)
              GROUP BY p.id"
        );
        $stmt->execute([$invoiceId, $supplierId, $itemId, $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return [null, null];
        }
        $ratio = match ((string) ($row['vat_deduction'] ?? 'full')) {
            'full' => 100,
            'none' => 0,
            'proportional' => $row['vat_deduction_percent'] !== null ? (int) ceil((float) $row['vat_deduction_percent']) : null,
            default => null,
        };
        $rate = $row['currency'] === 'CZK' ? 1.0 : (float) $row['exchange_rate'];
        $vat = $row['vat_czk'] !== null ? (float) $row['vat_czk'] : (float) $row['vat'] * $rate;
        $base = (float) $row['base'] * $rate;
        // Cena karty bez nároku na odpočet daň obsahuje, proto se porovnává i základ s daní.
        $matches = abs($base - $price) < 1.0 || abs($base + $vat - $price) < 1.0;
        if ((int) $row['reverse_charge'] === 1 || $rate <= 0.0 || ($itemId === 0 && !$matches)) {
            return [null, $ratio];
        }

        return [round($vat, 2), $ratio];
    }

    /**
     * Nárok podle prodejní faktury: 100 zdanitelné (i přenesená povinnost a osvobozené s nárokem),
     * 0 osvobozené bez nároku, null = faktura nebo klasifikace chybí.
     *
     * @param array<string,mixed> $asset
     */
    private function supplyRatio(int $supplierId, array $asset): ?int
    {
        if (empty($asset['sale_invoice_id'])) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.vat_rate_snapshot, i.vat_classification_code,
                    (SELECT k.dphdp3_line FROM vat_classifications k
                      WHERE k.code = i.vat_classification_code AND (k.supplier_id = v.supplier_id OR k.supplier_id IS NULL)
                      ORDER BY k.supplier_id IS NULL LIMIT 1) AS line
               FROM invoice_items i JOIN invoices v ON v.id = i.invoice_id
              WHERE v.id = ? AND v.supplier_id = ? AND i.asset_id = ? LIMIT 1'
        );
        $stmt->execute([(int) $asset['sale_invoice_id'], $supplierId, (int) $asset['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return match (true) {
            $row === false => null,
            (float) $row['vat_rate_snapshot'] > 0.0 => 100,
            (string) $row['line'] === '50' => 0,
            $row['line'] !== null && (string) $row['line'] !== '' => 100,
            default => null,
        };
    }

    /** @return array{kind:string, label:string, acquired_on:string, period_years:int, input_vat:float, original_ratio_pct:int} */
    private function validated(mixed $row, string $soldOn): array
    {
        $row = is_array($row) ? $row : [];
        $date = (string) ($row['acquired_on'] ?? '');
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date > $soldOn) {
            throw new AssetException('validation_failed', 'Datum pořízení nebo dokončení musí být platné a nejpozději v den prodeje.');
        }
        $kind = $row['kind'] ?? null;
        $years = $row['period_years'] ?? null;
        $vat = $row['input_vat'] ?? null;
        $ratio = $row['original_ratio_pct'] ?? null;
        $label = mb_substr(trim((string) ($row['label'] ?? '')), 0, 190);
        if (!in_array($kind, self::KINDS, true) || $label === '') {
            throw new AssetException('validation_failed', 'Řádek úpravy potřebuje druh a název.');
        }
        if (!in_array($years, VatDeductionAdjustmentService::PERIOD_YEARS, true) || ($kind === 'repair' && $years !== 10)) {
            throw new AssetException('validation_failed', 'Lhůta je 5 let, u staveb, pozemků a významných oprav 10 let (§ 78 odst. 3 a § 78da ZDPH).');
        }
        if (!is_int($vat) && !is_float($vat) || $vat < 0 || $vat > 99_999_999_999) {
            throw new AssetException('validation_failed', 'Daň na vstupu musí být nezáporné číslo.');
        }
        if (!is_int($ratio) || $ratio < 0 || $ratio > 100) {
            throw new AssetException('validation_failed', 'Původní nárok na odpočet musí být celé procento 0 až 100.');
        }

        return ['kind' => $kind, 'label' => $label, 'acquired_on' => $date, 'period_years' => $years, 'input_vat' => round((float) $vat, 2), 'original_ratio_pct' => $ratio];
    }
}
