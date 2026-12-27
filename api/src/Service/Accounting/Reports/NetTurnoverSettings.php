<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;

final class NetTurnoverSettings
{
    public function __construct(
        private readonly NetTurnoverSuggestionService $suggestions,
        private readonly ChartOfAccountsRepository $chart,
        private readonly NetTurnoverReadService $turnover,
        private readonly AccountingFrameworkService $framework,
    ) {}

    public function accounts(int $supplierId, ?string $date): array
    {
        $options = [];
        foreach ($this->chart->listForTenant($supplierId, true, $date) as $account) {
            if ($account['account_type'] === 'revenue') {
                $options[] = ['code' => (string) $account['account_code'], 'name' => $account['name']];
            }
        }
        return $options;
    }

    public function validate(int $supplierId, mixed $raw, array $current, bool $preview = false, mixed $periodId = null): array
    {
        if (!is_array($raw)) {
            throw new ReportException('validation_failed', 'net_turnover_extra_rows musí být objekt se seznamy řádků.');
        }
        $clean = [];
        foreach (NetTurnoverPolicy::EXTRA_ROWS as $type => $allowed) {
            $list = $raw[$type] ?? [];
            if (!is_array($list)) {
                throw new ReportException('validation_failed', "net_turnover_extra_rows.{$type} musí být seznam řádků.");
            }
            foreach ($list as $code) {
                if (!is_string($code) || !in_array($code, $allowed, true)) {
                    throw new ReportException('validation_failed', "Řádek {$type} „" . (is_scalar($code) ? (string) $code : '?') . '" do čistého obratu přičíst nelze.');
                }
            }
            $clean[$type] = array_values(array_unique($list));
        }
        $codes = array_key_exists('accounts', $raw) ? $raw['accounts'] : ($current['accounts'] ?? []);
        if (!is_array($codes) || !array_is_list($codes) || count(array_filter($codes, 'is_string')) !== count($codes)) {
            throw new ReportException('validation_failed', 'Neplatný seznam účtů čistého obratu.');
        }
        if ($codes !== []) $clean['accounts'] = array_values(array_unique($codes));
        if (!$preview && $current === $clean) return ['selection' => $clean];
        $period = $this->suggestions->referencePeriod($supplierId, $preview ? $periodId : null);
        $date = $period['ends_on'] ?? null;
        if ($codes && array_diff($codes, array_column($this->accounts($supplierId, $date), 'code'))) {
            throw new ReportException('validation_failed', 'Do čistého obratu lze přidat jen výnosové účty z účtového rozvrhu firmy.');
        }
        $amount = null;
        if ($period !== null && NetTurnoverPolicy::isBusinessModel($period['starts_on'])
            && $this->framework->forDate($supplierId, $date) === AccountingFrameworkService::CZ_500) {
            $amount = $this->turnover->forPeriod($supplierId, $period, $clean);
        }
        return ['selection' => $clean, 'amount' => $amount, 'fiscal_year' => $period['fiscal_year'] ?? null];
    }
}
