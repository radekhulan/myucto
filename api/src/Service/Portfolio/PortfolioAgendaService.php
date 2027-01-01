<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use DateTimeImmutable;
use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\Oss\OssLedgerService;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Report\CzechWorkingDays;
use MyInvoice\Service\Report\TaxReportLink;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PortfolioAgendaService
{
    public function __construct(
        private readonly Connection $db,
        private readonly CrossSupplierAuthorization $authorization,
        private readonly PortfolioAgendaEvidence $evidence,
        private readonly CrmAggregationService $crm,
        private readonly JmhzDeadlinePolicy $jmhzDeadline,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param list<string>|null $codes jen tyto agendy (null = celý katalog)
     * @param bool $assumeDeadlines dopočítat zákonný termín i agendě, kterou zatím jen navrhuje evidence
     */
    public function overview(Request $request, int $year, ?int $month, DateTimeImmutable $today, ?array $codes = null, bool $assumeDeadlines = false): array
    {
        $catalog = PortfolioAgendaCatalog::definitions();
        if ($codes !== null) {
            $catalog = array_intersect_key($catalog, array_flip($codes));
        }
        $allowed = [];
        foreach ($this->authorization->candidateSupplierIds($request) as $id) {
            $scoped = $this->authorization->scopedRequest($request, $id);
            if ($scoped !== null && !RequestAuthorization::isClientType($scoped)
                && RequestAuthorization::allows($scoped, 'dashboard.portfolio', AccessLevel::READ)) {
                $allowed[$id] = $scoped;
            }
        }
        $ids = array_keys($allowed);
        $date = sprintf('%04d-%02d-01', $year, $month ?? 1);
        if ($ids === []) {
            return ['companies' => [], 'catalog' => [], 'month' => $month, 'year' => $year, 'today' => $today->format('Y-m-d')];
        }
        $bound = implode(',', array_fill(0, count($ids), '?'));
        $rules = $this->groupRules($this->rows(
            "SELECT * FROM portfolio_agenda_rules WHERE supplier_id IN ($bound) AND effective_from <= ? ORDER BY effective_from",
            [...$ids, sprintf('%04d-12-31', $year)],
        ));
        $states = $this->groupStates($this->rows(
            "SELECT * FROM portfolio_agenda_periods WHERE supplier_id IN ($bound) AND period_start >= ? AND period_start < ?",
            [...$ids, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)],
        ));

        $watchFrom = array_column($this->rows("SELECT id, portfolio_watch_from FROM supplier WHERE id IN ($bound)", $ids), 'portfolio_watch_from', 'id');

        $companies = [];
        $visibleCatalog = [];
        $scopes = [];
        foreach ($this->authorization->describe($ids) as $company) {
            $id = $company['id'];
            $scoped = $allowed[$id];
            $editable = RequestAuthorization::allows($scoped, 'dashboard.portfolio.agendas', AccessLevel::WRITE);
            $agendas = [];
            foreach ($catalog as $code => $definition) {
                if (!RequestAuthorization::allows($scoped, $definition['permission'], AccessLevel::READ)) {
                    continue;
                }
                $visibleCatalog[$code] = ['code' => $code, 'cadences' => $definition['cadences']];
                $scopes[$code][] = $id;
                $agendas[$code] = [];
            }
            unset($company['dic']);
            $companies[] = $company + ['can_edit' => $editable, 'watch_from' => $watchFrom[$id] ?? null, 'agendas' => $agendas];
        }

        $profiles = $this->evidence->profiles($ids, $year);
        $facts = $this->evidence->load($scopes, $year);
        foreach ($companies as &$company) {
            $id = $company['id'];
            foreach ($company['agendas'] as $code => &$agenda) {
                $versions = $rules[$id][$code] ?? [];
                $agendaStates = $states[$id][$code] ?? [];
                $defaults = PortfolioAgendaDefaults::forAgenda($profiles[$id] ?? [], $facts, $id, $code, $year, $agendaStates);
                $periods = $this->periods($versions, $defaults, $year, $month);
                $rule = $this->ruleAt($versions, $date) ?? ($periods[0]['rule'] ?? null);
                $completed = 0;
                foreach ($periods as &$period) {
                    $state = $agendaStates[$period['start']][$period['cadence']] ?? [];
                    $source = $this->source($facts, $id, $code, $period);
                    $period = $this->present($catalog[$code], $code, $id, $period, $state, $source, $today, $facts['corporate_tax'][$id] ?? null, $facts['bank_until'][$id] ?? null, $assumeDeadlines, $company['watch_from']);
                    $completed += (int) $period['completed'];
                }
                unset($period);
                unset($rule['end']);
                $agenda = ['periods' => $periods, 'rule' => $rule, 'total' => count($periods), 'completed' => $completed];
            }
            unset($agenda);
        }
        unset($company);

        usort($companies, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return [
            'companies' => $companies,
            'catalog' => array_values(array_replace(array_intersect_key($catalog, $visibleCatalog), $visibleCatalog)),
            'month' => $month,
            'year' => $year,
            'today' => $today->format('Y-m-d'),
        ];
    }

    public function completions(Request $request, int $year, DateTimeImmutable $today): array
    {
        $items = [];
        foreach ($this->overview($request, $year, null, $today)['companies'] as $company) {
            foreach ($company['agendas'] as $code => $agenda) {
                foreach ($agenda['periods'] as $period) {
                    if ($period['completed']) {
                        $items[] = [
                            'key' => implode(':', [$company['id'], $code, $period['start'], $period['cadence']]),
                            'supplier_id' => $company['id'], 'agenda_code' => $code,
                            'period_start' => $period['start'], 'period_end' => $period['end'],
                            'source_status' => $period['source_status'], 'manual_status' => $period['manual_status'],
                        ];
                    }
                }
            }
        }
        return $items;
    }

    public function saveRule(Request $request, int $supplierId, string $code, array $input): ?array
    {
        $catalog = $this->writableAgenda($request, $supplierId, $code);
        if ($catalog === null) {
            return null;
        }
        $cadence = $this->cadence($catalog, $input);
        $date = $this->periodStart($input['effective_from'] ?? null, $cadence);
        $reminder = $this->boundInteger($input['reminder_days'] ?? 7, 0, 60);
        $defaultDeadline = ($input['default_deadline_days'] ?? null) === null
            ? null : $this->boundInteger($input['default_deadline_days'], 1, 365);
        $enabled = $input['enabled'] ?? null;
        if (!is_bool($enabled)) {
            throw new \InvalidArgumentException('agenda_rule_invalid');
        }
        $version = $this->boundInteger($input['row_version'] ?? null, 0, PHP_INT_MAX);
        return $this->mutate($supplierId, function () use ($request, $supplierId, $code, $date, $cadence, $reminder, $defaultDeadline, $enabled, $version): array {
            $where = [$supplierId, $code, $date];
            $current = $this->rows('SELECT * FROM portfolio_agenda_rules WHERE supplier_id = ? AND agenda_code = ? AND effective_from = ?', $where)[0] ?? null;
            $this->assertVersion($current, $version);
            $scheduled = $this->rows('SELECT MIN(effective_from) AS next_date FROM portfolio_agenda_rules WHERE supplier_id = ? AND agenda_code = ? AND effective_from > ?', $where)[0]['next_date'] ?? null;
            if (!$enabled || $cadence !== ($current['cadence'] ?? null)) {
                $affected = $this->rows(
                    'SELECT period_start FROM portfolio_agenda_periods WHERE supplier_id = ? AND agenda_code = ? AND period_start >= ?'
                        . ($scheduled === null ? '' : ' AND period_start < ?')
                        . ($enabled ? ' AND cadence <> ?' : '')
                        . ' AND (manual_status IS NOT NULL OR deadline_override IS NOT NULL OR note IS NOT NULL) LIMIT 1',
                    [...$where, ...($scheduled === null ? [] : [$scheduled]), ...($enabled ? [$cadence] : [])],
                );
                if ($affected !== []) {
                    throw new \DomainException('agenda_rule_has_periods');
                }
            }
            $previous = $this->rows('SELECT enabled, cadence FROM portfolio_agenda_rules WHERE supplier_id = ? AND agenda_code = ? AND effective_from < ? ORDER BY effective_from DESC LIMIT 1', $where)[0] ?? null;
            if (($previous && $previous['enabled'] && !$this->isAligned($date, $previous['cadence']))
                || ($enabled && $scheduled !== null && !$this->isAligned($scheduled, $cadence))) {
                throw new \InvalidArgumentException('agenda_period_invalid');
            }
            if ($current === null && $previous === null && !str_ends_with($date, '-01-01')) {
                foreach ($this->defaultRulesFor($supplierId, $code, (int) substr($date, 0, 4)) as $start => $default) {
                    if ($start < $date && $date <= $default['end']) {
                        throw new \InvalidArgumentException('agenda_period_invalid');
                    }
                }
            }
            $this->execute(
                'INSERT INTO portfolio_agenda_rules (supplier_id, agenda_code, effective_from, enabled, cadence, reminder_days, default_deadline_days)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), cadence = VALUES(cadence), reminder_days = VALUES(reminder_days),
                 default_deadline_days = VALUES(default_deadline_days), row_version = row_version + 1',
                [...$where, $enabled ? 1 : 0, $cadence, $reminder, $defaultDeadline],
            );
            $this->log($request, $supplierId, 'portfolio_agenda.rule_saved', ['agenda_code' => $code, 'effective_from' => $date, 'enabled' => $enabled, 'cadence' => $cadence]);
            return ['row_version' => $version + 1];
        });
    }

    public function savePeriod(Request $request, int $supplierId, string $code, array $input): ?array
    {
        $catalog = $this->writableAgenda($request, $supplierId, $code);
        if ($catalog === null) {
            return null;
        }
        $cadence = $this->cadence($catalog, $input);
        $date = $this->periodStart($input['period_start'] ?? null, $cadence);
        $version = $this->boundInteger($input['row_version'] ?? null, 0, PHP_INT_MAX);
        $status = $input['manual_status'] ?? null;
        if ($status !== null && !in_array($status, PortfolioAgendaCatalog::MANUAL_STATUSES, true)) {
            throw new \InvalidArgumentException('agenda_status_invalid');
        }
        $deadline = $this->optionalText($input['deadline_override'] ?? null, 10);
        $reason = $this->optionalText($input['deadline_reason'] ?? null, 255);
        $note = $this->optionalText($input['note'] ?? null, 1000);
        if ($deadline !== null && (!IsoDate::isValid($deadline) || $reason === null)) {
            throw new \InvalidArgumentException('agenda_deadline_invalid');
        }
        return $this->mutate($supplierId, function () use ($request, $supplierId, $code, $date, $cadence, $status, $deadline, $reason, $note, $version): array {
            $where = [$supplierId, $code, $date, $cadence];
            $end = PortfolioAgendaDefaults::end($date, $cadence);
            $rules = $this->rows('SELECT * FROM portfolio_agenda_rules WHERE supplier_id = ? AND agenda_code = ? AND effective_from <= ? ORDER BY effective_from',
                [$supplierId, $code, $end]);
            $currentRule = $this->ruleAt($rules, $date);
            if ($currentRule === null && $this->ruleAt($rules, $end) === null) {
                $currentRule = $this->defaultRulesFor($supplierId, $code, (int) substr($date, 0, 4))[$date] ?? null;
            }
            if (!$currentRule || !$currentRule['enabled'] || $currentRule['cadence'] !== $cadence) {
                throw new \DomainException('agenda_rule_conflict');
            }
            $current = $this->rows('SELECT * FROM portfolio_agenda_periods WHERE supplier_id = ? AND agenda_code = ? AND period_start = ? AND cadence = ?', $where)[0] ?? null;
            $this->assertVersion($current, $version);
            $this->execute(
                'INSERT INTO portfolio_agenda_periods (supplier_id, agenda_code, period_start, cadence, manual_status, deadline_override, deadline_reason, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE manual_status = VALUES(manual_status), deadline_override = VALUES(deadline_override),
                 deadline_reason = VALUES(deadline_reason), note = VALUES(note), row_version = row_version + 1',
                [...$where, $status, $deadline, $deadline === null ? null : $reason, $note],
            );
            $this->log($request, $supplierId, 'portfolio_agenda.period_saved', [
                'agenda_code' => $code, 'period_start' => $date, 'cadence' => $cadence,
                'manual_status' => $status, 'previous_status' => $current['manual_status'] ?? null, 'deadline_override' => $deadline,
            ]);
            return ['row_version' => $version + 1];
        });
    }

    /**
     * Nastavit automaticky: z návrhů přehledu ({@see PortfolioAgendaDefaults}) uloží pravidla
     * agendám, které ještě žádné uložené pravidlo nemají. Uložená pravidla ani stavy období
     * nemění, opakované spuštění nic nového nevytvoří. Ukládá se po firmách: každá firma má
     * vlastní transakci se zámkem firmy jako {@see self::saveRule()}, agenda, kterou ověření
     * pravidla odmítne, se vrátí na savepoint a ostatní agendy firmy se uloží.
     */
    public function autoSetup(Request $request, int $year, bool $dryRun): ?array
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return null;
        }
        $plan = $this->autoSetupPlan($request, $year);
        $proposals = [];
        foreach ($plan as $company) {
            foreach ($company['agendas'] as $code => $versions) {
                foreach ($versions as $version) {
                    $proposals[] = ['company_id' => $company['id'], 'company_name' => $company['name'], 'agenda' => $code] + $version;
                }
            }
        }
        if ($dryRun) {
            return ['year' => $year, 'dry_run' => true, 'proposals' => $proposals, 'companies' => count($plan), 'rules' => count($proposals), 'skipped' => []];
        }
        $saved = [];
        $skipped = [];
        foreach ($plan as $company) {
            [$created, $refused] = $this->applyAutoSetup($request, $company, $year);
            $saved = [...$saved, ...$created];
            $skipped = [...$skipped, ...$refused];
        }
        return [
            'year' => $year, 'dry_run' => false, 'proposals' => $saved,
            'companies' => count(array_unique(array_column($saved, 'company_id'))), 'rules' => count($saved), 'skipped' => $skipped,
        ];
    }

    /**
     * Od kterého termínu se u firem hlídají podání a platby. Jen firmy, kde uživatel smí agendy
     * nastavovat; ostatní se vynechají.
     *
     * @param list<int>|null $companyIds null = všechny firmy uživatele
     * @return array{companies:int}|null
     */
    public function saveWatchFrom(Request $request, ?string $date, ?array $companyIds): ?array
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return null;
        }
        if ($date !== null && (!IsoDate::isValid($date) || $date < '2000-01-01' || $date >= '2200-01-01')) {
            throw new \InvalidArgumentException('agenda_period_invalid');
        }
        $saved = 0;
        foreach ($this->authorization->candidateSupplierIds($request) as $id) {
            if ($companyIds !== null && !in_array($id, $companyIds, true)) {
                continue;
            }
            $scoped = $this->authorization->scopedRequest($request, $id);
            if ($scoped === null || RequestAuthorization::isClientType($scoped)
                || !RequestAuthorization::allows($scoped, 'dashboard.portfolio', AccessLevel::READ)
                || !RequestAuthorization::allows($scoped, 'dashboard.portfolio.agendas', AccessLevel::WRITE)) {
                continue;
            }
            $this->mutate($id, function () use ($request, $id, $date): array {
                $this->execute('UPDATE supplier SET portfolio_watch_from = ? WHERE id = ?', [$date, $id]);
                $this->log($request, $id, 'portfolio_agenda.watch_from_saved', ['watch_from' => $date]);
                return [];
            });
            $saved++;
        }
        return ['companies' => $saved];
    }

    /** @return list<array{id:int,name:string,agendas:array<string,list<array>>}> */
    private function autoSetupPlan(Request $request, int $year): array
    {
        $catalog = PortfolioAgendaCatalog::definitions();
        $writable = [];
        foreach ($this->authorization->candidateSupplierIds($request) as $id) {
            $scoped = $this->authorization->scopedRequest($request, $id);
            if ($scoped === null || RequestAuthorization::isClientType($scoped)
                || !RequestAuthorization::allows($scoped, 'dashboard.portfolio', AccessLevel::READ)
                || !RequestAuthorization::allows($scoped, 'dashboard.portfolio.agendas', AccessLevel::WRITE)) {
                continue;
            }
            foreach ($catalog as $code => $definition) {
                if (RequestAuthorization::allows($scoped, $definition['permission'], AccessLevel::READ)) {
                    $writable[$id][] = $code;
                }
            }
        }
        $ids = array_keys($writable);
        if ($ids === []) {
            return [];
        }
        $bound = implode(',', array_fill(0, count($ids), '?'));
        $configured = [];
        foreach ($this->rows("SELECT DISTINCT supplier_id, agenda_code FROM portfolio_agenda_rules WHERE supplier_id IN ($bound)", $ids) as $row) {
            $configured[$row['supplier_id']][$row['agenda_code']] = true;
        }
        $scopes = [];
        foreach ($writable as $id => $codes) {
            foreach ($codes as $code) {
                if (!isset($configured[$id][$code])) {
                    $scopes[$code][] = $id;
                }
            }
        }
        if ($scopes === []) {
            return [];
        }
        $states = $this->groupStates($this->rows(
            "SELECT * FROM portfolio_agenda_periods WHERE supplier_id IN ($bound) AND period_start >= ? AND period_start < ?",
            [...$ids, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)],
        ));
        $profiles = $this->evidence->profiles($ids, $year);
        $facts = $this->evidence->load($scopes, $year);
        $plan = [];
        foreach ($this->authorization->describe($ids) as $company) {
            $id = $company['id'];
            $agendas = [];
            foreach ($catalog as $code => $definition) {
                if (!in_array($id, $scopes[$code] ?? [], true)) {
                    continue;
                }
                $suggestions = PortfolioAgendaDefaults::forAgenda($profiles[$id] ?? [], $facts, $id, $code, $year, $states[$id][$code] ?? []);
                $versions = PortfolioAgendaDefaults::ruleVersions($suggestions, $code, $year);
                if ($versions !== []) {
                    $agendas[$code] = $versions;
                }
            }
            if ($agendas !== []) {
                $plan[] = ['id' => $id, 'name' => $company['name'], 'agendas' => $agendas];
            }
        }
        usort($plan, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $plan;
    }

    /** @return array{0:list<array>,1:list<array>} Uložené verze a odmítnuté agendy firmy. */
    private function applyAutoSetup(Request $request, array $company, int $year): array
    {
        $supplierId = $company['id'];
        return $this->mutate($supplierId, function () use ($request, $company, $supplierId, $year): array {
            $configured = array_column($this->rows('SELECT DISTINCT agenda_code FROM portfolio_agenda_rules WHERE supplier_id = ?', [$supplierId]), 'agenda_code');
            $pdo = $this->db->pdo();
            $saved = [];
            $skipped = [];
            foreach ($company['agendas'] as $code => $versions) {
                if (in_array($code, $configured, true)) {
                    continue;
                }
                $pdo->exec('SAVEPOINT portfolio_agenda_auto');
                try {
                    foreach ($versions as $version) {
                        $result = $this->saveRule($request, $supplierId, $code, [
                            'effective_from' => $version['effective_from'], 'enabled' => $version['enabled'], 'cadence' => $version['cadence'],
                            'reminder_days' => 7, 'default_deadline_days' => null, 'row_version' => 0,
                        ]);
                        if ($result === null) {
                            throw new \DomainException('not_found');
                        }
                    }
                    $pdo->exec('RELEASE SAVEPOINT portfolio_agenda_auto');
                } catch (\InvalidArgumentException | \DomainException $error) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT portfolio_agenda_auto');
                    $skipped[] = ['company_id' => $supplierId, 'company_name' => $company['name'], 'agenda' => $code, 'error' => $error->getMessage()];
                    continue;
                }
                foreach ($versions as $version) {
                    $saved[] = ['company_id' => $supplierId, 'company_name' => $company['name'], 'agenda' => $code] + $version;
                }
            }
            if ($saved !== []) {
                $this->log($request, $supplierId, 'portfolio_agenda.auto_setup', [
                    'year' => $year, 'agendas' => array_values(array_unique(array_column($saved, 'agenda'))), 'rules' => count($saved),
                ]);
            }
            return [$saved, $skipped];
        });
    }

    private function defaultRulesFor(int $supplierId, string $code, int $year): array
    {
        $profiles = $this->evidence->profiles([$supplierId], $year);
        $facts = $this->evidence->load([$code => [$supplierId]], $year);
        $states = $this->groupStates($this->rows(
            'SELECT * FROM portfolio_agenda_periods WHERE supplier_id = ? AND agenda_code = ? AND period_start >= ? AND period_start < ?',
            [$supplierId, $code, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)],
        ));
        return PortfolioAgendaDefaults::forAgenda($profiles[$supplierId] ?? [], $facts, $supplierId, $code, $year, $states[$supplierId][$code] ?? []);
    }

    private function periods(array $rules, array $defaults, int $year, ?int $selectedMonth): array
    {
        $out = [];
        for ($month = 1; $month <= 12; ++$month) {
            $start = sprintf('%04d-%02d-01', $year, $month);
            $rule = $this->ruleAt($rules, $start);
            if ($rule === null && isset($defaults[$start]) && $this->ruleAt($rules, $defaults[$start]['end']) === null) {
                $rule = $defaults[$start];
            }
            if ($rule === null || !$rule['enabled'] || !$this->isAligned($start, $rule['cadence'])) {
                continue;
            }
            $months = PortfolioAgendaCatalog::months($rule['cadence']);
            if ($selectedMonth !== null && ($selectedMonth < $month || $selectedMonth >= $month + $months)) {
                continue;
            }
            $end = PortfolioAgendaDefaults::end($start, $rule['cadence']);
            $out[] = ['start' => $start, 'end' => $end, 'cadence' => $rule['cadence'], 'rule' => $rule];
        }
        return $out;
    }

    private function present(array $definition, string $code, int $supplierId, array $period, array $state, array $source, DateTimeImmutable $today, ?array $corporate, ?string $bankUntil, bool $assumeDeadlines = false, ?string $watchFrom = null): array
    {
        $manual = $state['manual_status'] ?? null;
        $verified = $source['status'] ?? null;
        $completed = in_array($verified, PortfolioAgendaCatalog::COMPLETED_SOURCES, true)
            || in_array($manual, ['submitted', 'done'], true);
        $defaultReason = $period['rule']['default_reason'] ?? null;
        $computed = $source['due_on'] ?? ($defaultReason === null || $assumeDeadlines ? $this->deadline($code, $supplierId, $period, $corporate['ends_on'] ?? null) : null);
        $due = $state['deadline_override'] ?? $computed;
        $days = $due === null ? null : (int) $today->diff(new DateTimeImmutable($due))->format('%r%a');
        // Termín před začátkem hlídání: podání i platba proběhly mimo aplikaci, nic se k nim nehlásí.
        $watched = $watchFrom === null || $due === null || $due >= $watchFrom;
        $payment = $this->payment($source['payment'] ?? null, $manual, $bankUntil, $today);
        if ($payment !== null && $watchFrom !== null && $payment['due_on'] !== null && $payment['due_on'] < $watchFrom
            && in_array($payment['status'], ['unpaid', 'unverified', 'ordered', 'to_pay'], true)) {
            $payment = null;
        }
        $attention = match (true) {
            $completed, $days === null, !$watched => null,
            $days < 0 => 'overdue',
            $days <= $period['rule']['reminder_days'] => 'upcoming',
            default => null,
        };
        unset($period['rule']);
        $agendaLink = $this->agendaLink($definition, $code, $period, $corporate['year'] ?? null);
        return $period + [
            'source_status' => $verified, 'source_at' => $source['at'] ?? null, 'source_count' => $source['count'] ?? null,
            'default_reason' => $defaultReason,
            'source_link' => $source['link'] ?? $agendaLink,
            'agenda_link' => $agendaLink,
            'payment' => $payment, 'watched' => $watched,
            'manual_status' => $manual, 'completed' => $completed, 'attention' => $attention,
            'computed_deadline' => $computed, 'deadline' => $due, 'days_until_deadline' => $days,
            'deadline_override' => $state['deadline_override'] ?? null, 'deadline_reason' => $state['deadline_reason'] ?? null,
            'note' => $state['note'] ?? null, 'row_version' => (int) ($state['row_version'] ?? 0),
        ];
    }

    /**
     * Stav úhrady daně. Po splatnosti je daň nezaplacená, jen když banka sahá až za den
     * splatnosti; jinak nejde úhradu ověřit, dokud se nenahraje výpis.
     */
    private function payment(?array $payment, ?string $manual, ?string $bankUntil, DateTimeImmutable $today): ?array
    {
        if ($payment === null) {
            return null;
        }
        $due = $payment['due_on'];
        $status = match (true) {
            $payment['refund'] => 'refund',
            $payment['paid'] => 'paid',
            $manual === 'done' => 'confirmed',
            $due === null || $today->format('Y-m-d') <= $due => $payment['ordered_at'] !== null ? 'ordered' : 'to_pay',
            $bankUntil !== null && $bankUntil > $due => 'unpaid',
            $payment['ordered_at'] !== null => 'ordered',
            default => 'unverified',
        };
        $link = match (true) {
            $status === 'unverified' => '/bank',
            $payment['filed'] && in_array($status, ['unpaid', 'to_pay', 'ordered'], true) => '/purchase-invoices/payment-orders',
            default => $payment['link'],
        };
        return [
            'status' => $status, 'amount' => round((float) $payment['amount'], 2), 'paid_amount' => round((float) $payment['paid_amount'], 2),
            'due_on' => $due, 'paid_at' => $payment['paid_at'], 'ordered_at' => $payment['ordered_at'], 'link' => $link,
        ];
    }

    /**
     * Stránka agendy ve firmě se zvoleným obdobím. Roční přiznání nese rok agendy: přiznání se podává
     * pod označením období, tedy i u hospodářského roku pod rokem jeho začátku. Bez roku by se
     * otevřel naposledy zvolený nebo výchozí rok.
     */
    private function agendaLink(array $definition, string $code, array $period, ?int $corporateYear): ?string
    {
        $month = (int) substr($period['start'], 5, 2);
        if (in_array($code, ['vat', 'control_report', 'summary_report', 'oss'], true)) {
            $quarterly = $period['cadence'] === 'quarterly';
            return TaxReportLink::forPeriod($definition['link'], [
                'year' => (int) substr($period['start'], 0, 4),
                'month' => $quarterly ? null : $month,
                'quarter' => $quarterly ? intdiv($month - 1, 3) + 1 : null,
            ]);
        }
        if (in_array($code, ['payroll', 'jmhz'], true)) {
            return $definition['link'] . '?period=' . substr($period['start'], 0, 7);
        }
        if ($code === 'accounting') {
            return $definition['link'] . '?date_from=' . $period['start'] . '&date_to=' . $period['end'];
        }
        if (!in_array($code, ['corporate_tax', 'personal_tax', 'social_insurance', 'health_insurance'], true)) {
            return $definition['link'] ?? null;
        }
        $year = $code === 'corporate_tax' && $corporateYear !== null ? $corporateYear : (int) substr($period['start'], 0, 4);
        return TaxReportLink::forPeriod($definition['link'], ['year' => $year, 'month' => null, 'quarter' => null]);
    }

    private function source(array $facts, int $supplierId, string $code, array $period): array
    {
        $month = (int) substr($period['start'], 5, 2);
        $bucket = match ($period['cadence']) {
            'monthly' => $month,
            'quarterly' => intdiv($month - 1, 3) + 1,
            'yearly' => 1,
        };
        $archived = $facts['filings'][$supplierId][$code][$period['cadence'] . ':' . $bucket] ?? null;
        $payment = $code === 'vat' ? $facts['vat_payments'][$supplierId][$period['start'] . ':' . $period['cadence']] ?? null : null;
        $archived ??= $facts['prepared'][$supplierId][$code][$period['cadence'] . ':' . $bucket] ?? null;
        if ($archived !== null) {
            return $archived + ['payment' => $payment];
        }
        if ($code === 'closing') {
            return $facts['closing'][$supplierId] ?? [];
        }
        if ($code === 'accounting') {
            $count = 0;
            $finish = $month + PortfolioAgendaCatalog::months($period['cadence']);
            for ($n = $month; $n < $finish; ++$n) {
                $count += $facts['accounting'][$supplierId][$n] ?? 0;
            }
            return $count > 0 ? ['status' => 'bookings_exist', 'count' => $count] : [];
        }
        if ($code === 'tax_advances') {
            $total = $paid = 0;
            $amount = $paidAmount = 0.0;
            $paidOn = null;
            $nextDue = null;
            $periodYear = null;
            foreach ($facts[$code][$supplierId] ?? [] as $date => $row) {
                if ($date < $period['start'] || $date > $period['end']) {
                    continue;
                }
                $total += (int) $row['total'];
                $paid += (int) $row['completed'];
                $amount += (float) $row['amount'];
                $paidAmount += (float) $row['paid_amount'];
                $paidOn = max($paidOn, $row['paid_on']);
                if ((int) $row['completed'] < (int) $row['total']) {
                    if ($nextDue === null) {
                        $nextDue = $date;
                        $periodYear = (int) $row['period_year'];
                    }
                }
                $periodYear ??= (int) $row['period_year'];
            }
            if ($total === 0) {
                return [];
            }
            $link = TaxReportLink::forPeriod('/reports/income-tax', ['year' => $periodYear, 'month' => null, 'quarter' => null]) . '&tab=zalohy';
            return ['status' => $paid === $total ? 'paid' : 'in_progress', 'due_on' => $nextDue, 'link' => $link, 'payment' => [
                'amount' => $amount, 'refund' => false, 'paid' => $paid === $total, 'paid_amount' => $paidAmount, 'paid_at' => $paidOn,
                'due_on' => $nextDue, 'ordered_at' => null, 'filed' => true, 'link' => $link,
            ]];
        }
        if (in_array($code, ['payroll', 'jmhz'], true) && isset($facts[$code][$supplierId][$period['start']])) {
            $value = $facts[$code][$supplierId][$period['start']];
            $state = (int) $value['total'] !== (int) $value['completed'] ? 'in_progress' : ($code === 'payroll' ? 'posted' : 'accepted');
            return ['status' => $state, 'due_on' => $value['due_on'] ?? null];
        }
        return [];
    }

    private function deadline(string $code, int $supplierId, array $period, ?string $corporateTaxEnd): ?string
    {
        $end = new DateTimeImmutable($period['end']);
        if (in_array($code, ['vat', 'control_report', 'summary_report'], true)) {
            $next = $end->modify('first day of next month');
            return CzechWorkingDays::deadline((int) $next->format('Y'), (int) $next->format('n'));
        }
        if ($code === 'oss') {
            return OssLedgerService::deadline((int) $end->format('Y'), intdiv((int) $end->format('n') - 1, 3) + 1);
        }
        if (in_array($code, ['corporate_tax', 'personal_tax'], true)) {
            $endsOn = $code === 'corporate_tax' && $corporateTaxEnd !== null ? $corporateTaxEnd : $end->format('Y') . '-12-31';
            return $this->crm->dppoDeadlineForPeriod($supplierId, '', $endsOn);
        }
        $days = $period['rule']['default_deadline_days'];
        $configured = $days !== null ? $end->modify('+' . $days . ' days')->format('Y-m-d') : null;
        if ($code === 'jmhz') {
            try {
                return $this->jmhzDeadline->forPeriod($period['start'])->dueOn;
            } catch (\InvalidArgumentException | PayrollRulesetException) {
                return $configured;
            }
        }
        return $configured;
    }

    private function writableAgenda(Request $request, int $supplierId, string $code): ?array
    {
        $definition = PortfolioAgendaCatalog::get($code);
        if ($definition === null || !RequestAuthorization::actsAsSession($request)) {
            return null;
        }
        $scoped = $this->authorization->scopedRequest($request, $supplierId);
        if ($scoped === null || RequestAuthorization::isClientType($scoped)
            || !RequestAuthorization::allows($scoped, 'dashboard.portfolio.agendas', AccessLevel::WRITE)
            || !RequestAuthorization::allows($scoped, 'dashboard.portfolio', AccessLevel::READ)
            || !RequestAuthorization::allows($scoped, $definition['permission'], AccessLevel::READ)) {
            return null;
        }
        return $definition;
    }

    private function groupRules(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[$row['supplier_id']][$row['agenda_code']][] = $row;
        }
        return $result;
    }

    private function groupStates(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[$row['supplier_id']][$row['agenda_code']][$row['period_start']][$row['cadence']] = $row;
        }
        return $result;
    }

    private function ruleAt(array $rules, string $date): ?array
    {
        $result = null;
        foreach ($rules as $rule) {
            if ($rule['effective_from'] > $date) {
                break;
            }
            $result = [
                'effective_from' => $rule['effective_from'], 'enabled' => (bool) $rule['enabled'], 'cadence' => $rule['cadence'],
                'reminder_days' => (int) $rule['reminder_days'], 'row_version' => (int) $rule['row_version'],
                'default_deadline_days' => $rule['default_deadline_days'] === null ? null : (int) $rule['default_deadline_days'],
            ];
        }
        return $result;
    }

    private function periodStart(mixed $value, string $cadence): string
    {
        if (!is_string($value) || !IsoDate::isValid($value) || $value < '2000-01-01' || $value >= '2200-01-01' || !$this->isAligned($value, $cadence)) {
            throw new \InvalidArgumentException('agenda_period_invalid');
        }
        return $value;
    }

    private function isAligned(string $date, string $cadence): bool
    {
        return PortfolioAgendaDefaults::aligned($date, $cadence);
    }

    private function cadence(array $catalog, array $input): string
    {
        $cadence = $input['cadence'] ?? null;
        if (!in_array($cadence, $catalog['cadences'], true)) {
            throw new \InvalidArgumentException('agenda_cadence_invalid');
        }
        return $cadence;
    }

    private function optionalText(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException('agenda_text_invalid');
        }
        return trim($value) ?: null;
    }

    private function boundInteger(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException('agenda_rule_invalid');
        }
        return $value;
    }

    private function assertVersion(?array $current, int $version): void
    {
        if ((int) ($current['row_version'] ?? 0) !== $version) {
            throw new \DomainException('agenda_row_conflict');
        }
    }

    private function mutate(int $supplierId, callable $operation): array
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $operation): array {
            $own = !$pdo->inTransaction();
            if ($own) {
                $pdo->beginTransaction();
            }
            try {
                $this->execute('SELECT id FROM supplier WHERE id = ? FOR UPDATE', [$supplierId]);
                $result = $operation();
                if ($own) {
                    $pdo->commit();
                }
                return $result;
            } catch (\Throwable $error) {
                if ($own && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $error;
            }
        });
    }

    private function log(Request $request, int $supplierId, string $action, array $payload): void
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $this->activity->log($action, (int) ($user['id'] ?? 0) ?: null, 'supplier', $supplierId, $payload, supplierId: $supplierId);
    }

    private function execute(string $sql, array $params): \PDOStatement
    {
        $statement = $this->db->pdo()->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function rows(string $sql, array $params): array
    {
        return $this->execute($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }
}
