<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxConstantsRepository;
use PDO;

/**
 * Úprava odpočtu daně u dlouhodobého majetku — § 78 až § 78e ZDPH (ř. 60 přiznání).
 *
 * Systém tuhle povinnost do teď neměl vůbec: atribut `uprav_odp` měl v celém repozitáři
 * nula výskytů. U nemovitosti nebo majetku pořízeného s kráceným nárokem (§ 76) je
 * přitom úprava POVINNÁ po celou 5/10letou lhůtu — a nikdo na ni neupozornil ani ji
 * nespočítal.
 *
 * ── Co služba počítá ────────────────────────────────────────────────────────
 * Pro každý evidovaný majetek ve lhůtě porovná POMĚR, v jakém se odpočet uplatnil při
 * pořízení, s poměrem v daném roce. Podle § 78a odst. 3 se úprava provede jen tehdy,
 * když se poměry liší o VÍC NEŽ 10 procentních bodů — do deseti bodů se neupravuje.
 *
 *     úprava = původní daň × (aktuální poměr − původní poměr) / 100 / délka lhůty
 *
 * Částka může být kladná i záporná (XSD anotace `uprav_odp`): poměr použití se posune
 * oběma směry a úprava ho následuje.
 *
 * ── Odkud se bere „aktuální poměr" ──────────────────────────────────────────
 * U majetku pořízeného s KRÁCENÝM nárokem (§ 76) je to vypořádací koeficient roku —
 * ten systém umí spočítat z dat ({@see DphPriznaniBuilder::computeAnnualCoefficient}).
 * U majetku s POMĚRNÝM odpočtem (§ 75) koeficient neplatí; poměr určuje skutečné
 * použití, které z dokladů odvodit nelze, a proto se bere ručně zadaná hodnota roku.
 * Chybí-li, majetek se do úpravy nezapočítá a vrátí se jako `needs_input` — tiše
 * dosadit původní poměr by znamenalo tvrdit, že se použití nezměnilo, což nevíme.
 *
 * ── Co záměrně NEŘEŠÍ ───────────────────────────────────────────────────────
 * Jednorázové úpravy. Prodej ve lhůtě (§ 78d) a významnou opravu prodané nemovitosti
 * (§ 78da) počítá {@see \MyInvoice\Service\Accounting\AssetSale\AssetSaleVatAdjustmentService}.
 * Nedoložené zničení, ztráta a odcizení (§ 78e) se nepočítají.
 *
 * Read-only vůči účetnictví: nic neúčtuje, jen počítá a eviduje.
 */
final class VatDeductionAdjustmentService
{
    /**
     * Fallback default, kdyby daný rok neměl v TaxConstants klíč (nemělo by nastat).
     * Primárně se čte {@see TaxConstantsRepository::forYear()} pro rok úpravy.
     */
    public const RATIO_TOLERANCE_POINTS = 10;

    /** § 78 odst. 3 ZDPH — přípustné lhůty pro úpravu odpočtu (roky), fallback. */
    public const PERIOD_YEARS = [5, 10];

    public function __construct(
        private readonly Connection $db,
        private readonly TaxConstantsRepository $taxConstants,
    ) {}

    /**
     * Majetek ve lhůtě úpravy pro daný rok i s vypočtenou úpravou.
     *
     * @param ?int $annualCoefficientPct vypořádací koeficient § 76 pro rok; `null` = neznámý
     *
     * @return list<array{
     *   id:int, label:string, acquired_on:string, period_years:int,
     *   original_vat:float, original_ratio_pct:int, ratio_source:string, asset_id:?int, manual:bool, current_ratio_pct:?int,
     *   amount:float, applies:bool, needs_input:bool, reason:string
     * }>
     */
    public function previewYear(int $supplierId, int $year, ?int $annualCoefficientPct = null): array
    {
        $tolerance = (int) ($this->taxConstants->forYear($year)['vat_adjustment_tolerance_points'] ?? self::RATIO_TOLERANCE_POINTS);
        $out = [];
        foreach ($this->itemsInPeriod($supplierId, $year) as $row) {
            $originalRatio = (int) $row['original_ratio_pct'];
            $manualRatio = $row['current_ratio_pct'] !== null ? (int) $row['current_ratio_pct'] : null;

            // Ruční hodnota roku má přednost — u § 75 je jediným zdrojem pravdy
            // a u § 76 umožňuje účetní koeficient přebít doloženým skutečným použitím.
            $currentRatio = $manualRatio ?? ($row['ratio_source'] === 'coefficient' ? $annualCoefficientPct : null);

            if ($currentRatio === null) {
                $out[] = $this->row($row, null, 0.0, false, true, 'Chybí poměr použití pro tento rok.');
                continue;
            }

            $diff = $currentRatio - $originalRatio;
            if (abs($diff) <= $tolerance) {
                $out[] = $this->row($row, $currentRatio, 0.0, false, false, sprintf(
                    'Rozdíl %+d p. b. nepřesahuje %d — § 78a odst. 3 úpravu nevyžaduje.',
                    $diff,
                    $tolerance,
                ));
                continue;
            }

            $periodYears = max(1, (int) $row['period_years']);
            $amount = round((float) $row['original_vat'] * $diff / 100 / $periodYears, 2);

            $out[] = $this->row($row, $currentRatio, $amount, true, false, sprintf(
                'Rozdíl %+d p. b.; 1/%d z %s Kč.',
                $diff,
                $periodYears,
                number_format((float) $row['original_vat'], 2, ',', ' '),
            ));
        }

        return $out;
    }

    /**
     * Součet úprav za rok pro ř. 60 přiznání. Zaokrouhleno na celé Kč (XSD
     * `fractionDigits=0`), sečteno až po zaokrouhlení jednotlivých položek —
     * shodně s tím, jak se v rozpisu ukáže účetní.
     */
    public function totalForReturn(int $supplierId, int $year, ?int $annualCoefficientPct = null): float
    {
        $total = 0.0;
        foreach ($this->previewYear($supplierId, $year, $annualCoefficientPct) as $item) {
            if ($item['applies']) {
                $total += $item['amount'];
            }
        }

        return round($total);
    }

    /**
     * Upozornění k ř. 60: majetek v evidenci bez nároku za rok a karty s kráceným nebo poměrným
     * odpočtem, které v evidenci nejsou. Úprava se bez těchto údajů do přiznání nedostane.
     *
     * @return list<string>
     */
    public function warningsForReturn(int $supplierId, int $year, ?int $annualCoefficientPct = null): array
    {
        $where = ' Otevřete Daně → Opravy DPH, záložku § 78.';
        $warnings = [];
        foreach ($this->previewYear($supplierId, $year, $annualCoefficientPct) as $item) {
            if ($item['needs_input']) {
                $warnings[] = "Úprava odpočtu § 78a: u majetku „{$item['label']}“ není zadané použití za rok {$year}, ř. 60 ho nezahrnuje." . $where;
            }
        }
        $candidates = array_column($this->candidates($supplierId, $year), 'name');
        if ($candidates !== []) {
            $warnings[] = 'Úprava odpočtu § 78a: majetek s kráceným nebo poměrným odpočtem není v evidenci ('
                . implode(', ', array_slice($candidates, 0, 5)) . (count($candidates) > 5 ? ' a další' : '') . ').' . $where;
        }

        return $warnings;
    }

    /**
     * Karty majetku ve lhůtě úpravy pořízené s kráceným nebo poměrným odpočtem, které evidence nemá.
     *
     * @return list<array{id:int, name:string, inventory_number:string, acquired_on:string}>
     */
    public function candidates(int $supplierId, int $year): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id, a.name, a.inventory_number, a.acquisition_date
               FROM assets a
               JOIN purchase_invoices p ON p.id = a.purchase_invoice_id AND p.supplier_id = a.supplier_id
              WHERE a.supplier_id = ? AND a.status <> 'draft' AND p.vat_deduction IN ('reduced', 'proportional')
                AND (a.disposal_date IS NULL OR YEAR(a.disposal_date) > ?)
                AND YEAR(a.acquisition_date) < ?
                AND YEAR(a.acquisition_date) + IF(a.asset_account_code LIKE '021%' OR a.asset_account_code LIKE '031%'
                                                  OR COALESCE(a.tax_group, 0) >= 4, 10, 5) > ?
                AND NOT EXISTS (SELECT 1 FROM vat_deduction_adjustments v WHERE v.supplier_id = a.supplier_id AND v.asset_id = a.id)
              ORDER BY a.acquisition_date, a.id"
        );
        $stmt->execute([$supplierId, $year, $year, $year]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'inventory_number' => (string) $r['inventory_number'],
            'acquired_on' => (string) $r['acquisition_date'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Zaeviduje majetek do lhůty úpravy. Vrací id záznamu.
     *
     * @param array{purchase_invoice_id?:?int, asset_id?:?int, note?:?string} $links
     * @param 'coefficient'|'usage' $ratioSource odkud se bere nárok v dalších letech
     */
    public function register(
        int $supplierId,
        string $label,
        string $acquiredOn,
        int $periodYears,
        float $originalVat,
        int $originalRatioPct,
        array $links = [],
        string $ratioSource = 'coefficient',
    ): int {
        $allowedPeriodYears = array_map('intval', (array) (
            $this->taxConstants->forYear((int) substr($acquiredOn, 0, 4))['vat_adjustment_period_years'] ?? self::PERIOD_YEARS
        ));
        if (!in_array($periodYears, $allowedPeriodYears, true)) {
            throw new \InvalidArgumentException('Lhůta úpravy je podle § 78 odst. 3 pět nebo deset let.');
        }
        if ($originalRatioPct < 0 || $originalRatioPct > 100) {
            throw new \InvalidArgumentException('Poměr uplatnění odpočtu musí být 0–100 %.');
        }
        if (!in_array($ratioSource, ['coefficient', 'usage'], true)) {
            throw new \InvalidArgumentException('Zvolte, zda se nárok řídí koeficientem, nebo skutečným použitím.');
        }
        if ($originalVat <= 0.0 || $originalVat > 99_999_999_999.0) {
            throw new \InvalidArgumentException('Zadejte kladnou daň na vstupu.');
        }

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO vat_deduction_adjustments
                (supplier_id, purchase_invoice_id, asset_id, label, acquired_on,
                 period_years, original_vat, original_ratio_pct, ratio_source, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId,
            $links['purchase_invoice_id'] ?? null,
            $links['asset_id'] ?? null,
            $label,
            $acquiredOn,
            $periodYears,
            round($originalVat, 2),
            $originalRatioPct,
            $ratioSource,
            $links['note'] ?? null,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Smaže majetek z evidence i s poměry za jednotlivé roky. */
    public function delete(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM vat_deduction_adjustments WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$id, $supplierId]);

        return $stmt->rowCount() > 0;
    }

    /** Ruční poměr použití pro rok (§ 75, nebo doložené skutečné použití u § 76); null ho zruší. */
    public function setYearRatio(int $supplierId, int $adjustmentId, int $year, ?int $ratioPct): void
    {
        $owned = $this->db->pdo()->prepare('SELECT YEAR(acquired_on) AS acquired, period_years FROM vat_deduction_adjustments WHERE id = ? AND supplier_id = ?');
        $owned->execute([$adjustmentId, $supplierId]);
        $item = $owned->fetch(PDO::FETCH_ASSOC);
        if ($item === false) {
            throw new \OutOfBoundsException('Majetek v evidenci není.');
        }
        if ($year <= (int) $item['acquired'] || $year >= (int) $item['acquired'] + (int) $item['period_years']) {
            throw new \InvalidArgumentException('Rok je mimo lhůtu pro úpravu odpočtu.');
        }
        if ($ratioPct === null) {
            $this->db->pdo()->prepare('DELETE FROM vat_deduction_adjustment_years WHERE adjustment_id = ? AND supplier_id = ? AND year = ?')
                ->execute([$adjustmentId, $supplierId, $year]);

            return;
        }
        if ($ratioPct < 0 || $ratioPct > 100) {
            throw new \InvalidArgumentException('Poměr použití musí být 0–100 %.');
        }

        $this->db->pdo()->prepare(
            'INSERT INTO vat_deduction_adjustment_years
                (adjustment_id, supplier_id, year, current_ratio_pct, amount)
             VALUES (?, ?, ?, ?, 0)
             ON DUPLICATE KEY UPDATE current_ratio_pct = VALUES(current_ratio_pct)'
        )->execute([$adjustmentId, $supplierId, $year, $ratioPct]);
    }

    /**
     * Majetek, jehož lhůta úpravy pokrývá daný rok.
     *
     * Lhůta běží od roku pořízení včetně: u pětileté lhůty a pořízení v roce 2024 jde
     * o roky 2024–2028. Rok pořízení sám úpravě nepodléhá (odpočet se v něm uplatnil),
     * ale v evidenci zůstává, aby šlo rozpis zobrazit celý.
     *
     * @return list<array<string,mixed>>
     */
    private function itemsInPeriod(int $supplierId, int $year): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.id, a.label, a.acquired_on, a.period_years, a.original_vat,
                    a.original_ratio_pct, a.ratio_source, a.asset_id, y.current_ratio_pct
               FROM vat_deduction_adjustments a
          LEFT JOIN vat_deduction_adjustment_years y
                 ON y.adjustment_id = a.id AND y.year = ?
              WHERE a.supplier_id = ?
                AND YEAR(a.acquired_on) < ?
                AND YEAR(a.acquired_on) + a.period_years > ?
                AND NOT EXISTS (SELECT 1 FROM assets c WHERE c.id = a.asset_id AND c.supplier_id = a.supplier_id
                                  AND c.status = \'disposed\' AND YEAR(c.disposal_date) <= ?)
           ORDER BY a.acquired_on, a.id'
        );
        $stmt->execute([$year, $supplierId, $year, $year, $year]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function row(array $row, ?int $currentRatio, float $amount, bool $applies, bool $needsInput, string $reason): array
    {
        return [
            'id'                 => (int) $row['id'],
            'label'              => (string) $row['label'],
            'acquired_on'        => (string) $row['acquired_on'],
            'period_years'       => (int) $row['period_years'],
            'original_vat'       => round((float) $row['original_vat'], 2),
            'original_ratio_pct' => (int) $row['original_ratio_pct'],
            'ratio_source'       => (string) $row['ratio_source'],
            'asset_id'           => $row['asset_id'] !== null ? (int) $row['asset_id'] : null,
            'manual'             => $row['current_ratio_pct'] !== null,
            'current_ratio_pct'  => $currentRatio,
            'amount'             => $amount,
            'applies'            => $applies,
            'needs_input'        => $needsInput,
            'reason'             => $reason,
        ];
    }
}
