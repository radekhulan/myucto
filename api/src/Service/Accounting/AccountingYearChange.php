<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Tax\Return\PaidTaxAdvances;

/**
 * Zákonné úkony, které mění hranice otevřeného účetního období uprostřed řady:
 *   - změna účetního roku (§ 3 odst. 2 ZoÚ): období před změnou skončí dřív nebo později než po dvanácti měsících
 *     a naváže na něj účetní rok s jiným začátkem,
 *   - vstup do likvidace (§ 17 odst. 2 písm. d) ZoÚ): období skončí dnem před vstupem a zbytek roku je další období.
 *
 * Zápisy po novém konci přejdou do navazujícího období beze změny obsahu, spolu s nimi předpisy záloh na daň.
 * Druhé období začínající v témže roce dostane označení s pořadím ({@see FiscalPeriodKey}). {@see undo()} úkon vrátí.
 */
final class AccountingYearChange
{
    public const YEAR = 'year_change';
    public const LIQUIDATION = 'liquidation';

    /** Zápisy uzávěrky nesou v source_id číslo období, k jinému období je převést nejde. */
    private const CLOSING_SOURCES = ['closing', 'opening', 'fx_revaluation', 'provision', 'income_tax', 'deferred_tax', 'profit_distribution',
        'small_asset_accrual', 'prepaid_expense_accrual', 'deferred_revenue_accrual', 'partner_share', 'stock_adjustment', 'depreciation'];

    /** Záznamy, které úkonu nebrání: zápisy a rozhodnutí o kurzu se přesouvají podle dne, ostatní na hranicích nezávisí. */
    private const KEPT_TABLES = ['journal_entries', 'fx_settlement_decisions', 'stock_accounting_methods', 'stock_accounting_tax_settings'];

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly AccountingPeriodDeletion $deletion,
        private readonly PaidTaxAdvances $advances,
    ) {}

    /**
     * Co s obdobími jde udělat a jakou mají úlohu, pro seznam období.
     *
     * @param list<array<string,mixed>> $periods
     * @return array<int, array{role:?string, can_change_year:bool, can_liquidate:bool, can_undo:bool}>
     */
    public function options(int $supplierId, array $periods): array
    {
        $calendar = $this->periods->fiscalCalendar($supplierId);
        $lastStart = $periods === [] ? '' : max(array_column($periods, 'starts_on'));
        $byKey = array_column($periods, null, 'fiscal_year');
        $company = !$this->isNaturalPerson($supplierId);
        $out = [];
        foreach ($periods as $period) {
            $key = (int) $period['fiscal_year'];
            $role = match (true) {
                $calendar->isPeriodChange($key) => 'before_year_change',
                $calendar->isBeforeSplit($key) => 'before_liquidation',
                $calendar->isAfterSplit($key) => 'liquidation',
                default => null,
            };
            $open = $period['status'] === 'open' && ($period['approved_at'] ?? null) === null;
            $next = in_array($role, ['before_year_change', 'before_liquidation'], true) ? ($byKey[$calendar->next($key)] ?? null) : null;
            $out[(int) $period['id']] = [
                'role' => $role,
                'can_change_year' => $company && $open && $role === null && (string) $period['starts_on'] === $lastStart,
                'can_liquidate' => $company && $open && $role === null,
                'can_undo' => $open && $next !== null && $next['status'] === 'open' && ($next['approved_at'] ?? null) === null,
            ];
        }
        return $out;
    }

    /**
     * Provede úkon uvnitř transakce volajícího, ten zapisuje i auditní záznam.
     *
     * @param self::YEAR|self::LIQUIDATION $kind
     * @param string $date poslední den období před změnou, u likvidace den vstupu
     * @return array{period:array<string,mixed>, next:?array<string,mixed>, moved_entries:int}
     */
    public function change(int $supplierId, int $periodId, int $rowVersion, string $kind, string $date): array
    {
        [$snapshot, $period] = $this->lock($supplierId, $periodId, $rowVersion);
        $calendar = $snapshot['calendar'];
        $key = (int) $period['fiscal_year'];
        $starts = (string) $period['starts_on'];
        if ($this->isNaturalPerson($supplierId)) {
            throw $kind === self::LIQUIDATION
                ? new AccountingYearChangeException('liquidation_not_for_fo', 'Do likvidace vstupuje jen právnická osoba. Ukončení činnosti fyzické osoby se řeší v přiznání k dani z příjmů fyzických osob.', 422)
                : new AccountingYearChangeException('fiscal_year_not_for_fo',
                    'Hospodářský rok může mít jen právnická osoba. Zdaňovacím obdobím fyzické osoby je vždy kalendářní rok (§ 16b ZDP).', 422);
        }
        if ($calendar->isReturnOnly($key) || $calendar->isPeriodChange($key) || $calendar->isAfterSplit($key)) {
            throw new AccountingYearChangeException('period_already_changed',
                'Hranice tohoto období už jednou změnila změna účetního roku nebo vstup do likvidace. Nejprve ji vraťte zpět.', 422);
        }
        if ($kind === self::LIQUIDATION) {
            return $this->liquidate($supplierId, $period, $snapshot['periods'], $rowVersion, $date);
        }

        foreach ($snapshot['periods'] as $other) {
            if ((string) $other['starts_on'] > $starts) {
                throw new AccountingYearChangeException('later_periods_exist',
                    'Účetní rok jde změnit jen u posledního období. Navazující období ' . FiscalPeriodKey::label((int) $other['fiscal_year'])
                    . ' nejprve smažte v seznamu účetních období, nebo změnu proveďte u něj.');
            }
        }
        if (substr($starts, 5) !== sprintf('%02d-01', $calendar->startMonthOf($key))) {
            throw new AccountingYearChangeException('year_change_first_period',
                'Tohle období nezačíná začátkem účetního roku. U prvního období nové firmy změňte jeho začátek a konec v úpravě období, změna účetního roku je možná až od dalšího.', 422);
        }
        $end = new \DateTimeImmutable($date);
        $nextStart = $end->modify('+1 day');
        if ($date <= $starts || $end->format('d') !== $end->format('t')) {
            throw new AccountingYearChangeException('year_change_end_invalid', 'Období před změnou musí skončit posledním dnem měsíce po svém začátku.', 422);
        }
        if ($end >= (new \DateTimeImmutable($starts))->modify('+24 months')) {
            throw new AccountingYearChangeException('year_change_end_invalid', 'Období před změnou účetního roku může trvat nejvýš 23 měsíců.', 422);
        }
        if ((int) $nextStart->format('n') === $calendar->startMonthOf($key)) {
            throw new AccountingYearChangeException('year_change_same_start', 'Navazující účetní rok by začínal stejným měsícem jako dosud, účetní rok by se nezměnil.', 422);
        }
        $next = [
            'fiscal_year' => FiscalCalendar::freeKey((int) $nextStart->format('Y'), self::keys($snapshot['periods'])),
            'starts_on' => $nextStart->format('Y-m-d'),
            'ends_on' => $nextStart->modify('+1 year -1 day')->format('Y-m-d'),
        ];
        $proposed = [...array_map(static fn (array $p): array => (int) $p['id'] === $periodId ? array_replace($p, ['ends_on' => $date, 'before_year_change' => 1]) : $p, $snapshot['periods']), $next];
        if ($this->periods->fiscalCalendarFor($supplierId, $proposed, true)->startMonth() !== (int) $nextStart->format('n')) {
            throw new AccountingYearChangeException('year_change_end_invalid', 'Z těchto hranic nejde poznat nový účetní rok. Zkontrolujte předchozí účetní období.', 422);
        }

        $this->periods->markYearChange($supplierId, $periodId, true);
        return $this->rebound($supplierId, $period, $rowVersion, $date, $next);
    }

    /**
     * @param array<string,mixed> $period
     * @param list<array<string,mixed>> $periods
     * @return array{period:array<string,mixed>, next:?array<string,mixed>, moved_entries:int}
     */
    private function liquidate(int $supplierId, array $period, array $periods, int $rowVersion, string $date): array
    {
        $starts = (string) $period['starts_on'];
        $ends = (string) $period['ends_on'];
        if ($date < $starts || $date > $ends) {
            throw new AccountingYearChangeException('liquidation_date_outside', 'Den vstupu do likvidace musí ležet v tomto účetním období.', 422);
        }
        if (FiscalCalendar::isLongerThanYear($starts, $ends)) {
            throw new AccountingYearChangeException('liquidation_long_period',
                'Období delší než dvanáct měsíců rozdělit vstupem do likvidace nejde. Uzavření ke dni předcházejícímu vstupu sestavte s podporou MyÚčta.', 422);
        }
        // Vstup prvním dnem období nic nerozdělí, celé období už je v likvidaci.
        $result = $date === $starts
            ? ['period' => (array) $this->periods->findById($supplierId, (int) $period['id']), 'next' => null, 'moved_entries' => 0]
            : $this->rebound($supplierId, $period, $rowVersion, self::dayBefore($date), [
                'fiscal_year' => FiscalCalendar::freeKey(FiscalPeriodKey::year((int) $period['fiscal_year']), self::keys($periods)),
                'starts_on' => $date,
                'ends_on' => $ends,
            ]);
        if ($result['next'] !== null) {
            // Účetní rok pokračuje, pevný kurz a účetní metody platí i pro jeho zbytek.
            $this->db->pdo()->prepare(
                'INSERT IGNORE INTO accounting_fixed_exchange_rates (supplier_id, currency_code, fiscal_year, month, rate, source)
                 SELECT supplier_id, currency_code, ?, month, rate, source FROM accounting_fixed_exchange_rates
                  WHERE supplier_id = ? AND fiscal_year = ? AND month = 0'
            )->execute([$result['next']['fiscal_year'], $supplierId, (int) $period['fiscal_year']]);
        }
        $this->db->pdo()->prepare("UPDATE supplier SET tax_entity_status = 'liquidation', tax_entity_status_date = ? WHERE id = ?")
            ->execute([$date, $supplierId]);

        return $result;
    }

    /**
     * Vrátí změnu účetního roku nebo vstup do likvidace: období před změnou dostane zpět pravidelný konec a zápisy
     * navazujícího období se do něj vrátí. Zápisy po pravidelném konci převezme účetní rok, který po něm následuje.
     *
     * @return array{period:array<string,mixed>, next:?array<string,mixed>, moved_entries:int}
     */
    public function undo(int $supplierId, int $periodId, int $rowVersion): array
    {
        [$snapshot, $period] = $this->lock($supplierId, $periodId, $rowVersion);
        $calendar = $snapshot['calendar'];
        $key = (int) $period['fiscal_year'];
        $split = $calendar->isBeforeSplit($key);
        $next = null;
        foreach ($snapshot['periods'] as $other) {
            if ((int) $other['fiscal_year'] === $calendar->next($key)) {
                $next = $this->periods->findForUpdate((int) $other['id'], $supplierId);
            }
        }
        if ($next === null || (!$split && !$calendar->isPeriodChange($key))) {
            throw new AccountingYearChangeException('nothing_to_undo', 'U tohoto období není co vracet, jeho hranice změna účetního roku ani vstup do likvidace nezměnily.', 422);
        }
        if ($next['status'] !== 'open' || ($next['approved_at'] ?? null) !== null) {
            throw new AccountingYearChangeException('period_not_open', 'Navazující období už není otevřené, změnu vrátit nejde.', 409, self::blockedBy($next));
        }
        $this->assertMovable($supplierId, $next);
        $this->assertMovable($supplierId, $period);
        $pdo = $this->db->pdo();
        $nextId = (int) $next['id'];
        $regularEnd = $split ? (string) $next['ends_on'] : (new \DateTimeImmutable((string) $period['starts_on']))->modify('+1 year -1 day')->format('Y-m-d');
        if (!$split) {
            foreach ($snapshot['periods'] as $other) {
                if ((string) $other['starts_on'] > (string) $next['starts_on']) {
                    throw new AccountingYearChangeException('later_periods_exist',
                        'Změnu účetního roku jde vrátit, jen dokud po navazujícím období není další. Období ' . FiscalPeriodKey::label((int) $other['fiscal_year']) . ' nejprve smažte.');
                }
            }
        }
        $this->assertNoClosingEntries($supplierId, $nextId, '0000-01-01');
        if (!$split) {
            $this->periods->markYearChange($supplierId, $periodId, false);
        }
        // Zápisy se před smazáním navazujícího období vrátí; mzdový zápis smí jen do otevřeného období, které jeho den obsahuje.
        $this->updateEnd($supplierId, $period, $rowVersion, max($regularEnd, (string) $period['ends_on']));
        $after = null;
        $decided = $pdo->prepare('SELECT 1 FROM fx_settlement_decisions WHERE supplier_id = ? AND period_id = ? AND effective_from > ? LIMIT 1');
        $decided->execute([$supplierId, $nextId, $regularEnd]);
        if ($regularEnd < (string) $period['ends_on'] || $decided->fetchColumn() !== false
            || $this->periods->journalEntriesAfter($supplierId, $nextId, $regularEnd)['count'] > 0) {
            $start = self::dayAfter($regularEnd);
            $after = ['starts_on' => $start, 'ends_on' => (new \DateTimeImmutable($start))->modify('+1 year -1 day')->format('Y-m-d')];
        }
        if ($after !== null && $this->periods->journalEntriesAfter($supplierId, $nextId, $after['ends_on'])['count'] > 0) {
            throw new AccountingYearChangeException('entries_after_undo',
                'V navazujícím období jsou zápisy po ' . (new \DateTimeImmutable($after['ends_on']))->format('j. n. Y')
                . ', po vrácení změny by nepatřily do žádného období. Nejprve je přesuňte nebo smažte.');
        }
        $moved = $this->moveEntries($supplierId, $nextId, $periodId, '0000-01-01', $regularEnd);
        $this->moveAdvances($supplierId, (int) $next['fiscal_year'], $key, '0000-01-01');
        if ($after !== null) {
            // Navazující období převezme zbývající zápisy pod označením pravidelného roku.
            $other = self::keys(array_filter($snapshot['periods'], static fn (array $p): bool => (int) $p['id'] !== $nextId));
            $after['fiscal_year'] = FiscalCalendar::freeKey((int) substr($after['starts_on'], 0, 4), $other);
            $pdo->prepare('UPDATE accounting_periods SET fiscal_year = ?, starts_on = ?, ends_on = ?, row_version = row_version + 1 WHERE id = ? AND supplier_id = ?')
                ->execute([$after['fiscal_year'], $after['starts_on'], $after['ends_on'], $nextId, $supplierId]);
            $moved += $this->moveEntries($supplierId, $periodId, $nextId, $after['starts_on'], '9999-12-31');
            if ($regularEnd < (string) $period['ends_on']) {
                $this->updateEnd($supplierId, $period, $rowVersion + 1, $regularEnd);
            }
            $this->moveAdvances($supplierId, $key, $after['fiscal_year'], $this->advances->filingDeadline($supplierId, 'po', $key));
        } else {
            $pdo->prepare('DELETE FROM accounting_fixed_exchange_rates WHERE supplier_id = ? AND fiscal_year = ?')->execute([$supplierId, (int) $next['fiscal_year']]);
            $pdo->prepare('DELETE FROM accounting_periods WHERE id = ? AND supplier_id = ?')->execute([$nextId, $supplierId]);
        }
        if ($after === null || $after['fiscal_year'] !== (int) $next['fiscal_year']) {
            $this->releaseKey($supplierId, (int) $next['fiscal_year'], $key);
        }
        if ($split) {
            $pdo->prepare("UPDATE supplier SET tax_entity_status = 'normal', tax_entity_status_date = NULL WHERE id = ? AND tax_entity_status = 'liquidation'")
                ->execute([$supplierId]);
        }

        return [
            'period' => (array) $this->periods->findById($supplierId, $periodId),
            'next' => $after === null ? null : $this->periods->findById($supplierId, $nextId),
            'moved_entries' => $moved,
        ];
    }

    /** @return array{0:array{calendar:FiscalCalendar, periods:list<array<string,mixed>>}, 1:array<string,mixed>} */
    private function lock(int $supplierId, int $periodId, int $rowVersion): array
    {
        // Zámek všech období firmy ve stejném pořadí jako účtování, souběžně nevznikne zápis do přesouvaných dnů.
        $snapshot = $this->periods->fiscalCalendarSnapshot($supplierId, true);
        $period = $this->periods->findForUpdate($periodId, $supplierId);
        if ($period === null) {
            throw new AccountingYearChangeException('not_found', 'Účetní období nenalezeno.', 404);
        }
        if ((int) $period['row_version'] !== $rowVersion) {
            throw new AccountingYearChangeException('version_conflict', 'Období mezitím změnil jiný uživatel — načtěte aktuální stav.');
        }
        if ($period['status'] !== 'open' || ($period['approved_at'] ?? null) !== null) {
            throw new AccountingYearChangeException('period_not_open', 'Hranice jdou změnit jen u otevřeného období.', 422);
        }
        $activation = $this->db->pdo()->prepare('SELECT accounting_activation_status FROM supplier WHERE id = ?');
        $activation->execute([$supplierId]);
        if ((string) $activation->fetchColumn() === 'running') {
            throw new AccountingYearChangeException('activation_running', 'Právě běží doúčtování dokladů při aktivaci účetnictví. Hranice období změňte, až doběhne.');
        }
        return [$snapshot, $period];
    }

    /**
     * Posune konec období, založí navazující a převede do něj, co patří po nový konec.
     *
     * @param array<string,mixed> $period
     * @param array{fiscal_year:int, starts_on:string, ends_on:string} $next
     * @return array{period:array<string,mixed>, next:array<string,mixed>, moved_entries:int}
     */
    private function rebound(int $supplierId, array $period, int $rowVersion, string $endsOn, array $next): array
    {
        $periodId = (int) $period['id'];
        $this->assertMovable($supplierId, $period);
        $this->assertNoClosingEntries($supplierId, $periodId, $endsOn);
        $stock = $this->db->pdo()->prepare(
            'SELECT 1 FROM stock_accounting_methods WHERE supplier_id = ? AND starts_on > ? AND starts_on <= ? AND starts_on <> ?
              UNION ALL SELECT 1 FROM stock_accounting_tax_settings WHERE supplier_id = ? AND starts_on > ? AND starts_on <= ? AND starts_on <> ? LIMIT 1'
        );
        $range = [$supplierId, (string) $period['starts_on'], max($endsOn, $next['ends_on']), $next['starts_on']];
        $stock->execute([...$range, ...$range]);
        if ($stock->fetchColumn() !== false) {
            throw new AccountingYearChangeException('period_stock_method_start_locked',
                'Uvnitř nových období je nastavená změna způsobu účtování zásob, platit smí jen od začátku období. Nejprve ji zrušte v nastavení skladu.');
        }
        $this->updateEnd($supplierId, $period, $rowVersion, $endsOn);
        $nextId = $this->periods->create($supplierId, $next['fiscal_year'], $next['starts_on'], $next['ends_on']);
        $moved = $this->moveEntries($supplierId, $periodId, $nextId, $next['starts_on'], '9999-12-31');
        // Před změnou roku se zálohy z předchozího přiznání platí až do lhůty pro přiznání za toto období (§ 38a odst. 1 ZDP).
        $this->moveAdvances($supplierId, (int) $period['fiscal_year'], $next['fiscal_year'],
            $this->advances->advancesUntil($supplierId, 'po', (int) $period['fiscal_year']) ?? $endsOn);

        return [
            'period' => (array) $this->periods->findById($supplierId, $periodId),
            'next' => (array) $this->periods->findById($supplierId, $nextId),
            'moved_entries' => $moved,
        ];
    }

    /** @param array<string,mixed> $period */
    private function updateEnd(int $supplierId, array $period, int $rowVersion, string $endsOn): void
    {
        if (!$this->periods->updateBoundsCas((int) $period['id'], $supplierId, (int) $period['fiscal_year'], (string) $period['starts_on'], $endsOn, $rowVersion)) {
            throw new AccountingYearChangeException('version_conflict', 'Období mezitím změnil jiný uživatel — načtěte aktuální stav.');
        }
        if ($endsOn !== (string) $period['ends_on']) {
            // Ručně zadaná lhůta v konceptu přiznání platila pro původní konec období.
            $this->db->pdo()->prepare("UPDATE income_tax_returns SET inputs = JSON_REMOVE(inputs, '$.filing_deadline'), row_version = row_version + 1
                WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'po' AND JSON_EXISTS(inputs, '$.filing_deadline')")
                ->execute([$supplierId, (int) $period['fiscal_year']]);
        }
    }

    /**
     * Na období nesmí být vázané nic, co se počítá za celé období.
     *
     * @param array<string,mixed> $period
     */
    private function assertMovable(int $supplierId, array $period): void
    {
        $key = (int) $period['fiscal_year'];
        $found = $this->periods->dataLockingBounds($supplierId, $key);
        if ($found !== []) {
            throw new AccountingYearChangeException('period_label_data_exists',
                'Hranice období ' . FiscalPeriodKey::label($key) . ' nejde změnit, už k němu existují data za celé období: ' . implode(', ', $found)
                . '. Nejprve je zrušte.', 409, ['data' => $found, ...self::blockedBy($period)]);
        }
        $tables = array_values(array_diff($this->deletion->dependentTables($supplierId, [(int) $period['id']])[(int) $period['id']] ?? [], self::KEPT_TABLES));
        if ($tables !== []) {
            throw new AccountingYearChangeException('period_has_dependent_rows',
                'Na období ' . FiscalPeriodKey::label($key) . ' navazují záznamy za celé období (' . implode(', ', $tables)
                . '), proto jeho hranice nejde změnit. Nejprve zrušte rozpracované kroky uzávěrky.', 409, ['tables' => $tables, ...self::blockedBy($period)]);
        }
    }

    /**
     * Období, které úkonu brání. Nemusí to být to, u kterého ho uživatel spustil.
     *
     * @param array<string,mixed> $period
     * @return array{period_id:int, fiscal_year:int}
     */
    private static function blockedBy(array $period): array
    {
        return ['period_id' => (int) $period['id'], 'fiscal_year' => (int) $period['fiscal_year']];
    }

    private function assertNoClosingEntries(int $supplierId, int $periodId, string $after): void
    {
        $marks = implode(',', array_fill(0, count(self::CLOSING_SOURCES), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) AS cnt, MIN(entry_date) AS first_date FROM journal_entries
              WHERE supplier_id = ? AND period_id = ? AND entry_date > ? AND source_type IN ($marks)"
        );
        $stmt->execute([$supplierId, $periodId, $after, ...self::CLOSING_SOURCES]);
        $row = (array) $stmt->fetch(\PDO::FETCH_ASSOC);
        if ((int) $row['cnt'] > 0) {
            throw new AccountingYearChangeException('closing_entries_exist',
                'Přesouvaná část období obsahuje ' . $row['cnt'] . ' zápisů uzávěrky nebo odpisů (nejstarší ' . $row['first_date']
                . '). Nejprve je zrušte v uzávěrce období, pak hranice změňte.', 409,
                ['entries_count' => (int) $row['cnt'], 'first_entry_date' => $row['first_date'], ...self::blockedBy((array) $this->periods->findById($supplierId, $periodId))]);
        }
    }

    private function moveEntries(int $supplierId, int $from, int $to, string $firstDay, string $lastDay): int
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE journal_entries SET period_id = ? WHERE supplier_id = ? AND period_id = ? AND entry_date BETWEEN ? AND ?'
        );
        $stmt->execute([$to, $supplierId, $from, $firstDay, $lastDay]);
        // Rozhodnutí o vypořádání kurzu platí ode dne, období drží jen kvůli uzávěrce.
        $this->db->pdo()->prepare('UPDATE fx_settlement_decisions SET period_id = ? WHERE supplier_id = ? AND period_id = ? AND effective_from BETWEEN ? AND ?')
            ->execute([$to, $supplierId, $from, $firstDay, $lastDay]);
        return $stmt->rowCount();
    }

    private function isNaturalPerson(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT taxpayer_type FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() === 'fo';
    }

    /** Předpisy záloh na daň splatné po daném dni převezme navazující období; úhrady a jejich spárování zůstávají. */
    private function moveAdvances(int $supplierId, int $from, int $to, string $after): void
    {
        $pdo = $this->db->pdo();
        $used = $pdo->prepare("SELECT COALESCE(MAX(seq_no), 0) FROM tax_advance_schedules WHERE supplier_id = ? AND taxpayer_type = 'po' AND advance_kind = 'tax' AND period_year = ?");
        $used->execute([$supplierId, $to]);
        $seq = (int) $used->fetchColumn();
        $rows = $pdo->prepare(
            "SELECT id FROM tax_advance_schedules WHERE supplier_id = ? AND taxpayer_type = 'po' AND advance_kind = 'tax' AND period_year = ? AND due_date > ? ORDER BY due_date, id FOR UPDATE"
        );
        $rows->execute([$supplierId, $from, $after]);
        $move = $pdo->prepare('UPDATE tax_advance_schedules SET period_year = ?, seq_no = ? WHERE id = ? AND supplier_id = ?');
        foreach ($rows->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $move->execute([$to, ++$seq, (int) $id, $supplierId]);
        }
    }

    /**
     * Označení zaniklého období může dostat jiné období (změna účetního roku vrácená a pak vstup do likvidace),
     * nesmí proto zdědit cizí rozpracovaná přiznání. Úpravy základu daně patří spojenému období.
     */
    private function releaseKey(int $supplierId, int $from, int $to): void
    {
        $pdo = $this->db->pdo();
        foreach (['tax_related_party_adjustments', 'tax_unpaid_liability_addbacks'] as $table) {
            $pdo->prepare("UPDATE {$table} SET fiscal_year = ? WHERE supplier_id = ? AND fiscal_year = ?")->execute([$to, $supplierId, $from]);
        }
        $drafts = "supplier_id = ? AND year = ? AND taxpayer_type = 'po' AND status = 'draft'";
        $pdo->prepare("DELETE FROM income_tax_returns WHERE {$drafts} AND last_submission_id IS NULL AND final_snapshot_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM income_tax_return_snapshots s WHERE s.tax_return_id = income_tax_returns.id)")->execute([$supplierId, $from]);
        // Přiznání, které už bylo uzamčené, drží archivní otisky. Zůstane bez rozepsaných údajů.
        $pdo->prepare("UPDATE income_tax_returns SET inputs = '{}', computed = NULL, statement_pdf = NULL, row_version = row_version + 1 WHERE {$drafts}")
            ->execute([$supplierId, $from]);
    }

    /**
     * @param iterable<array<string,mixed>> $periods
     * @return list<int>
     */
    private static function keys(iterable $periods): array
    {
        $keys = [];
        foreach ($periods as $period) {
            $keys[] = (int) $period['fiscal_year'];
        }
        return $keys;
    }

    private static function dayBefore(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }

    private static function dayAfter(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }
}
