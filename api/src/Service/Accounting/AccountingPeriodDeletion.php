<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use PDO;

/**
 * Smazání omylem vzniklého účetního období — jediné místo, které o tom rozhoduje.
 *
 * Typický případ: doklad s datem dávno před začátkem účetnictví se zaúčtoval dřív, než
 * automat začal taková období odmítat ({@see AccountingPeriodRepository::assertCanAutomaticallyOpenForPosting}).
 * Vzniklo otevřené období (např. 2016), které už nikdo neuzavře, a uzávěrka prvního
 * skutečného roku pak končí na „předchozí období není uzavřené".
 *
 * Smazat jde jen období, které nic nenese a jehož odebrání nerozbije souvislou řadu:
 *   - stav `open` a nikdy neschválené (schválení je podle § 17 odst. 7 ZoÚ konečné),
 *   - žádný zápis v deníku (ani koncept, ani stornovaný) a žádný řádek, který na období
 *     odkazuje ({@see DEPENDENT_COLUMNS}: kroky uzávěrky, inventarizace, kategorie ÚJ,
 *     daňová posouzení…); kaskádové cizí klíče se tak nikdy neuplatní,
 *   - neobsahuje den začátku účetnictví (to je první skutečné období knih),
 *   - leží celé před začátkem účetnictví, nebo je prvním či posledním obdobím firmy.
 *     Období uprostřed řady by po smazání nechalo mezeru, přes kterou nenavazují
 *     počáteční stavy ani chronologie uzávěrek.
 */
final class AccountingPeriodDeletion
{
    /**
     * Všechny sloupce, které odkazují na `accounting_periods.id`. Seznam hlídá test
     * proti `information_schema` (AccountingPeriodDeletionTest), takže nová tabulka
     * s odkazem na období bez doplnění sem neprojde.
     *
     * @var array<string, list<string>>
     */
    public const DEPENDENT_COLUMNS = [
        'journal_entries'                          => ['period_id'],
        'accounting_balance_inventory'             => ['period_id'],
        'accounting_closing_steps'                 => ['period_id'],
        'accounting_framework_conversions'         => ['source_period_id', 'target_period_id'],
        'accounting_receivable_provisions'         => ['period_id'],
        'accounting_securities_debt_fx_carries'    => ['period_id'],
        'entity_category_history'                  => ['period_id'],
        'fx_settlement_decisions'                  => ['period_id'],
        'nonprofit_source_classification_batches'  => ['period_id'],
        'nonprofit_funding_revisions'              => ['period_id'],
        'nonprofit_funding_work_sources'           => ['period_id'],
        'nonprofit_legal_profiles'                 => ['period_id'],
        'nonprofit_membership_charge_operations'   => ['accounting_period_id'],
        'nonprofit_tax_assessments'                => ['period_id'],
        'nonprofit_tax_calculation_manifests'      => ['period_id'],
        'nonprofit_tax_drafts'                     => ['period_id'],
        'nonprofit_tax_fund_decreases'             => ['period_id'],
        'nonprofit_tax_period_records'             => ['period_id'],
        'nonprofit_tax_saving_events'              => ['period_id'],
        'nonprofit_tax_saving_sources'             => ['period_id'],
        'nonprofit_tax_snapshot_manifests'         => ['period_id'],
        'nonprofit_tax_source_evidence_manifests'  => ['period_id'],
        'property_opening_batches'                 => ['period_id'],
        'property_opening_heads'                   => ['period_id'],
        'property_service_settlement_applications' => ['period_id'],
        'stock_acquisition_reviews'                => ['affected_period_id', 'followup_period_id'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
    ) {}

    /**
     * Která období firmy jde smazat — pro seznam období (akce se ukazuje jen u nich).
     * Jeden dotaz na existenci navázaných řádků pro všechny kandidáty dohromady.
     *
     * @param list<array<string,mixed>> $periods řádky z {@see AccountingPeriodRepository::listForTenant}
     * @return array<int,bool> id období → smí se smazat
     */
    public function deletableMap(int $supplierId, array $periods): array
    {
        $start = $this->periods->knownAccountingStart($supplierId);
        $result = [];
        $candidates = [];
        foreach ($periods as $period) {
            $id = (int) $period['id'];
            $result[$id] = false;
            if (self::stateBlocker($period) === null && self::positionBlocker($period, $periods, $start) === null) {
                $candidates[] = $id;
            }
        }
        $blocked = $this->dependentTables($supplierId, $candidates);
        foreach ($candidates as $id) {
            $result[$id] = !isset($blocked[$id]);
        }
        return $result;
    }

    /**
     * Smaže období pod zámkem všech období firmy (stejné pořadí zámků jako účtování,
     * {@see AccountingPeriodRepository::fiscalCalendarSnapshot}). Volat uvnitř transakce;
     * auditní záznam zapisuje volající v téže transakci.
     *
     * @return array<string,mixed> smazané období (stav před smazáním)
     * @throws AccountingPeriodDeletionException
     */
    public function delete(int $supplierId, int $periodId, int $rowVersion): array
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Smazání účetního období vyžaduje transakci.');
        }
        $snapshot = $this->periods->fiscalCalendarSnapshot($supplierId, true);
        $period = $this->periods->findForUpdate($periodId, $supplierId);
        if ($period === null) {
            throw new AccountingPeriodDeletionException('not_found', 'Účetní období nenalezeno.', 404);
        }
        if ((int) $period['row_version'] !== $rowVersion) {
            throw new AccountingPeriodDeletionException('version_conflict',
                'Období mezitím změnil jiný uživatel — načtěte aktuální stav.', 409);
        }
        $all = $snapshot['periods'];
        $start = $this->periods->knownAccountingStart($supplierId);
        $blocker = self::stateBlocker($period) ?? self::positionBlocker($period, $all, $start);
        if ($blocker !== null) {
            throw new AccountingPeriodDeletionException($blocker[0], $blocker[1], 422);
        }

        $entries = $pdo->prepare('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND period_id = ?');
        $entries->execute([$supplierId, $periodId]);
        $entryCount = (int) $entries->fetchColumn();
        if ($entryCount > 0) {
            throw new AccountingPeriodDeletionException('period_has_entries',
                'Období ' . FiscalPeriodKey::label((int) $period['fiscal_year']) . ' obsahuje ' . $entryCount . ' zápisů v deníku. Smazat jde jen prázdné období: '
                . 'zaúčtování dokladů nejprve zrušte (Účetní deník → zápis → Smazat) a doklady s chybným datem opravte a zaúčtujte znovu.',
                409, ['entries_count' => $entryCount]);
        }
        $tables = $this->dependentTables($supplierId, [$periodId])[$periodId] ?? [];
        if (array_intersect(['stock_accounting_methods', 'stock_accounting_tax_settings'], $tables) === []
            && StockAccountingMethodSettings::hasPeriodStart($pdo, $supplierId, (string) $period['starts_on'])) {
            $tables[] = 'stock_accounting_methods';
        }
        if ($tables !== []) {
            throw new AccountingPeriodDeletionException('period_has_dependent_rows',
                'Na období ' . FiscalPeriodKey::label((int) $period['fiscal_year']) . ' navazují další záznamy (' . implode(', ', $tables) . '), proto ho nelze smazat.',
                409, ['tables' => $tables]);
        }

        $activation = $pdo->prepare('SELECT accounting_activation_status FROM supplier WHERE id = ?');
        $activation->execute([$supplierId]);
        if ((string) $activation->fetchColumn() === 'running') {
            throw new AccountingPeriodDeletionException('activation_running',
                'Právě běží doúčtování dokladů při aktivaci účetnictví. Období smažte, až doběhne.', 409);
        }

        // Odebrání posledního období tvaru hospodářského roku by firmě změnilo kalendář
        // (další roky by automat zakládal jinak) — stejná pojistka jako u změny začátku.
        // Smazání přechodného období změnu účetního roku jen bere zpět.
        $remaining = array_values(array_filter($all, static fn (array $p): bool => (int) $p['id'] !== $periodId));
        $transitional = FiscalCalendar::returnToCalendarYear($all) ?? FiscalCalendar::changeToFiscalYear($all);
        if ($remaining !== [] && ($transitional === null || $transitional['fiscal_year'] !== (int) $period['fiscal_year'])
            && $this->periods->fiscalCalendarFor($supplierId, $remaining, true)->startMonth() !== $snapshot['calendar']->startMonth()) {
            throw new AccountingPeriodDeletionException('fiscal_calendar_changed',
                'Smazání by firmě změnilo začátek účetního roku. Nejprve v Nastavení firmy vyplňte, kterým měsícem účetní rok začíná.', 422);
        }

        try {
            $delete = $pdo->prepare(
                "DELETE FROM accounting_periods
                  WHERE id = ? AND supplier_id = ? AND row_version = ?
                    AND status = 'open' AND approved_at IS NULL"
            );
            $delete->execute([$periodId, $supplierId, $rowVersion]);
        } catch (\PDOException $e) {
            // 1451 = na řádek odkazuje cizí klíč. Seznam DEPENDENT_COLUMNS ho měl odhalit;
            // když ne, je to pořád odmítnutí, ne chyba serveru.
            if ((int) ($e->errorInfo[1] ?? 0) === 1451) {
                throw new AccountingPeriodDeletionException('period_has_dependent_rows',
                    'Na období ' . FiscalPeriodKey::label((int) $period['fiscal_year']) . ' navazují další záznamy, proto ho nelze smazat.', 409);
            }
            throw $e;
        }
        if ($delete->rowCount() !== 1) {
            throw new AccountingPeriodDeletionException('version_conflict',
                'Období mezitím změnil jiný uživatel — načtěte aktuální stav.', 409);
        }
        return $period;
    }

    /**
     * @param array<string,mixed> $period
     * @return array{string,string}|null
     */
    private static function stateBlocker(array $period): ?array
    {
        if ((string) $period['status'] !== 'open' || ($period['approved_at'] ?? null) !== null) {
            return ['period_not_open', 'Smazat jde jen otevřené období, které nikdy nebylo uzavřené ani schválené.'];
        }
        return null;
    }

    /**
     * Poloha období v řadě: nesmí obsahovat začátek účetnictví a jeho odebrání nesmí
     * vytvořit mezeru ve skutečných knihách (období od začátku účetnictví dál).
     *
     * @param array<string,mixed> $period
     * @param list<array<string,mixed>> $all všechna období firmy
     * @return array{string,string}|null
     */
    private static function positionBlocker(array $period, array $all, ?string $accountingStart): ?array
    {
        $startsOn = (string) $period['starts_on'];
        $endsOn = (string) $period['ends_on'];
        if ($accountingStart !== null && $startsOn <= $accountingStart && $accountingStart <= $endsOn) {
            return ['period_is_accounting_start',
                'Období obsahuje den začátku účetnictví (' . $accountingStart . '), je to první skutečné období knih.'];
        }
        if ($accountingStart !== null && $endsOn < $accountingStart) {
            return null;
        }
        $hasBefore = false;
        $hasAfter = false;
        foreach ($all as $other) {
            if ((int) $other['id'] === (int) $period['id']) {
                continue;
            }
            $hasBefore = $hasBefore || (string) $other['ends_on'] < $startsOn;
            $hasAfter = $hasAfter || (string) $other['starts_on'] > $endsOn;
        }
        if ($hasBefore && $hasAfter) {
            return ['period_inside_series',
                'Období leží uprostřed řady účetních období. Po smazání by vznikla mezera, přes kterou nenavazují počáteční stavy.'];
        }
        return null;
    }

    /**
     * Existence navázaných řádků jedním dotazem (EXISTS se zastaví na prvním řádku,
     * takže ani období s milionem zápisů deníku nic nestojí).
     *
     * @param list<int> $periodIds
     * @return array<int, list<string>> id období → tabulky s odkazem
     */
    public function dependentTables(int $supplierId, array $periodIds): array
    {
        if ($periodIds === []) {
            return [];
        }
        $parts = [];
        $params = [];
        foreach ($periodIds as $periodId) {
            foreach (self::DEPENDENT_COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    $parts[] = "SELECT ? AS period_id, '{$table}' AS tbl FROM DUAL
                                 WHERE EXISTS (SELECT 1 FROM `{$table}` WHERE supplier_id = ? AND `{$column}` = ?)";
                    array_push($params, $periodId, $supplierId, $periodId);
                }
            }
        }
        $marks = implode(',', array_fill(0, count($periodIds), '?'));
        $parts[] = "SELECT p.id AS period_id, 'stock_accounting_methods' AS tbl FROM accounting_periods p
            JOIN stock_accounting_methods m ON m.supplier_id = p.supplier_id AND m.starts_on = p.starts_on
            WHERE p.supplier_id = ? AND p.id IN ($marks)";
        array_push($params, $supplierId, ...$periodIds);
        $parts[] = "SELECT p.id AS period_id, 'stock_accounting_tax_settings' AS tbl FROM accounting_periods p
            JOIN stock_accounting_tax_settings t ON t.supplier_id=p.supplier_id AND t.starts_on=p.starts_on
            WHERE p.supplier_id=? AND p.id IN ($marks)";
        array_push($params, $supplierId, ...$periodIds);
        $stmt = $this->db->pdo()->prepare(implode(' UNION ALL ', $parts));
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['period_id'];
            $out[$id] ??= [];
            if (!in_array((string) $row['tbl'], $out[$id], true)) {
                $out[$id][] = (string) $row['tbl'];
            }
        }
        return $out;
    }
}
