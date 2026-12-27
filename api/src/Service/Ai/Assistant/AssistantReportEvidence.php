<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Accounting\AccountCodeRange;
use MyInvoice\Service\Accounting\AccountCodeRangeException;

final class AssistantReportEvidence
{
    private const MAX_EXAMPLES = 12;
    private const KH = [
        'A.1' => 'a1_count',
        'A.2' => 'a2_count',
        'A.4' => 'a4_count',
        'A.5' => 'a5_count_aggregated',
        'B.1' => 'b1_count',
        'B.2' => 'b2_count',
        'B.3' => 'b3_count_aggregated',
    ];
    private const VAT_DOCUMENT_LINE = '/^(?:[1-8]|1[0-3]|2[0-6]|30|31|4[0-4]k?|47|50|51b?)$/D';

    /** @return array{facts:list<array<string,string>>,warnings:list<string>,summary:array<string,mixed>,partial:bool} */
    public static function extract(string $kind, array $report, array $args): array
    {
        $evidence = match ($kind) {
            'vat', 'vat_control' => self::vat($kind, $report, $args),
            'monthly_check', 'closing' => self::checks($kind, $report, $args),
            'vat_ledger' => self::khEvidence($report, $args),
            'accounting_period_check_findings' => self::checkFindings($report, $args),
            'general_ledger', 'trial_balance' => self::ledger($kind, $report, $args),
            'income_tax' => self::incomeTax($report, $args),
            default => null,
        };
        if ($evidence === null) {
            return [
                'facts' => [],
                'warnings' => ['Odpověď sestavy neobsahuje ověřitelný výběr nebo souhrn požadovaných údajů.'],
                'summary' => ['available' => false],
                'partial' => true,
            ];
        }
        $partial = ($report['complete'] ?? true) === false
            || ($report['truncated'] ?? false) === true
            || (self::integer($report['meta']['pages'] ?? null) ?? 1) > 1;
        if ($partial) {
            $evidence['facts'] = [];
            $evidence['warnings'][] = 'Zdroj vrátil neúplný rozsah, proto z jeho položek neuvádím částky ani součty.';
            $evidence['summary'] = ['available' => false];
        }
        $evidence['partial'] = $partial;
        return $evidence;
    }

    private static function vat(string $kind, array $report, array $args): ?array
    {
        $raw = $report['summary'] ?? null;
        $year = self::integer($args['year'] ?? null);
        $month = self::integer($args['month'] ?? null);
        if (!is_array($raw) || $year < 2020 || $year > 2050 || $month < 1 || $month > 12
            || !is_string($raw['period'] ?? null) || array_diff_key($args, array_flip(['year', 'month', 'period'])) !== []) {
            return null;
        }

        $kh = $kind === 'vat_control';
        $quarter = intdiv($month - 1, 3) + 1;
        $actualType = $kh
            ? ($raw['period'] === sprintf('%04d-Q%d', $year, $quarter) ? 'quarterly' : 'monthly')
            : ($raw['period_type'] ?? null);
        $expectedPeriod = $kh && $actualType === 'quarterly' ? sprintf('%04d-Q%d', $year, $quarter) : sprintf('%04d-%02d', $year, $month);
        if (!in_array($actualType, ['monthly', 'quarterly'], true) || $raw['period'] !== $expectedPeriod
            || (isset($args['period']) && $args['period'] !== $actualType)
            || (!$kh && $actualType === 'quarterly' && self::integer($raw['quarter'] ?? null) !== $quarter)
            || ($raw['variant'] ?? 'radne') !== 'radne' || !empty($raw['is_vyzva_odpoved'])) {
            return null;
        }

        $period = ['year' => $year, 'month' => $month, 'period' => $actualType, 'remember' => 0];
        $selection = $actualType === 'quarterly' ? "$year / Q$quarter" : sprintf('%04d-%02d', $year, $month);
        $source = ($kh ? 'Náhled kontrolního hlášení' : 'Náhled přiznání k DPH') . ' · ' . $selection;
        $url = self::url($kh ? '/reports/kh' : '/reports/dph', $period);
        $facts = [];
        $warnings = [];
        $summary = ['available' => true, 'selection' => $period, 'basis' => 'current_preview'];
        $filed = $report['post_filing_changes'] ?? [];
        if (($filed['has_filing'] ?? false) === true) {
            $summary['archived_submission_exists'] = true;
            $summary['snapshot_available'] = ($filed['snapshot_available'] ?? false) === true;
            $warnings[] = 'Existuje evidované podání. Částky zde pocházejí z aktuálního náhledu; podaný stav najdete v archivu.';
        }
        if (!empty($report['warnings']) || !empty($report['cross_check'])) {
            $warnings[] = 'Výkaz obsahuje upozornění nebo výsledky křížové kontroly. Podrobnosti jsou v sestavě.';
        }

        if ($kh) {
            foreach (self::KH as $section => $key) {
                $count = self::integer($raw[$key] ?? null);
                if ($count === null || $count < 0) continue;
                $link = self::url('/reports/dph-book', $period + ['kh_section' => $section]);
                $summary['sections'][$section] = ['count' => $count, 'url' => $link];
                if ($count > 0) {
                    $summary['drilldowns'][] = self::drilldown('vat_ledger', [
                        'year' => $year, 'month' => $month, 'period' => $actualType, 'kh_section' => $section,
                    ], $link);
                }
                $label = 'Oddíl ' . $section . ' · ' . (str_ends_with($key, '_aggregated') ? 'počet dokladů v souhrnu' : 'počet položek');
                $facts[] = self::fact($label, (string) $count, $source, $link);
            }
            return $facts === [] ? null : compact('facts', 'warnings', 'summary');
        }

        $totals = self::amounts($raw, ['total_vat_output', 'total_vat_input', 'tax_due']);
        if (count($totals) !== 3 || !is_array($raw['lines'] ?? null)) {
            return null;
        }
        $summary['totals'] = $totals;
        foreach (['total_vat_output' => 'DPH na výstupu', 'total_vat_input' => 'Odpočet DPH',
            'tax_due' => 'Výsledná daň (záporná částka je nadměrný odpočet)'] as $key => $label) {
            $facts[] = self::fact($label, $totals[$key] . ' CZK', $source, $url);
        }
        foreach ($raw['lines'] as $code => $row) {
            $code = (string) $code;
            if (!is_array($row) || preg_match('/^[1-9][0-9][kb]?$|^[1-9]$/D', $code) !== 1) continue;
            $line = self::amounts($row, ['base', 'vat']);
            $count = self::integer($row['count'] ?? null);
            if ($count !== null && $count >= 0) $line['count'] = $count;
            $lineUrl = preg_match(self::VAT_DOCUMENT_LINE, $code) === 1
                ? self::url('/reports/dph-book', $period + ['dph_line' => $code]) : $url;
            $summary['lines'][$code] = $line + ['url' => $lineUrl];
            if (isset($line['vat'], $line['base']) && ($line['vat'] !== '0.00' || $line['base'] !== '0.00')) {
                $facts[] = self::fact('DPH na řádku ' . $code, $line['vat'] . ' CZK', $source, $lineUrl);
                $facts[] = self::fact('Základ na řádku ' . $code, $line['base'] . ' CZK', $source, $lineUrl);
            }
        }
        return compact('facts', 'warnings', 'summary');
    }

    private static function khEvidence(array $report, array $args): ?array
    {
        $year = self::integer($args['year'] ?? null);
        $month = self::integer($args['month'] ?? null);
        $period = $report['period'] ?? null;
        $periodType = $args['period'] ?? 'monthly';
        $section = $args['kh_section'] ?? null;
        if ($year < 2020 || $year > 2050 || $month < 1 || $month > 12 || !is_string($section) || !isset(self::KH[$section])
            || ($report['section'] ?? null) !== $section || ($report['source'] ?? null) !== 'current'
            || !is_array($period) || self::integer($period['year'] ?? null) !== $year
            || self::integer($period['month'] ?? null) !== $month || ($period['period_type'] ?? null) !== $periodType
            || !in_array($periodType, ['monthly', 'quarterly'], true)
            || array_diff_key($args, array_flip(['year', 'month', 'period', 'kh_section'])) !== []
            || !empty($report['dimension'])) return null;

        $block = $report['sections'][$section] ?? null;
        if (!is_array($block) || !is_array($block['totals'] ?? null) || !is_array($block['rows'] ?? null)) return null;
        $selection = ['year' => $year, 'month' => $month, 'period' => $periodType, 'kh_section' => $section, 'remember' => 0];
        $url = self::url('/reports/dph-book', $selection);
        $source = 'Kniha DPH · oddíl KH ' . $section;
        $total = self::integer($block['totals']['count'] ?? null);
        $amounts = self::amounts($block['totals'], ['base_total', 'vat_total']);
        if ($total === null || $total < count($block['rows']) || count($amounts) !== 2) return null;
        $facts = [self::fact('Počet položek oddílu KH', (string) $total, $source, $url)];
        foreach (['base_total' => 'Základ oddílu KH', 'vat_total' => 'DPH oddílu KH'] as $key => $label) {
            $facts[] = self::fact($label, $amounts[$key] . ' CZK', $source, $url);
        }
        $rows = [];
        foreach (array_slice($block['rows'], 0, self::MAX_EXAMPLES) as $row) {
            if (!is_array($row) || ($row['section'] ?? null) !== $section) continue;
            $id = self::integer($row['invoice_id'] ?? null);
            $number = $row['doc_number'] ?? null;
            if ($id === null || $id <= 0 || !is_string($number)) continue;
            $route = match ($row['source'] ?? null) {
                'sale' => '/invoices/',
                'purchase' => '/purchase-invoices/',
                default => null,
            };
            $entry = ['document' => mb_substr($number, 0, 60), 'section' => $section] + self::amounts($row, ['base_total', 'vat_total']);
            if ($route !== null) $entry['url'] = $route . $id;
            $rows[] = $entry;
        }
        $summary = ['available' => true, 'selection' => $selection, 'matched' => $total, 'shown' => count($rows),
            'totals' => $amounts, 'examples' => $rows, 'url' => $url];
        $warnings = [];
        return compact('facts', 'warnings', 'summary');
    }

    private static function checkFindings(array $report, array $args): ?array
    {
        $id = self::integer($args['period_id'] ?? null);
        $key = $args['check'] ?? null;
        $from = $args['date_from'] ?? null;
        $to = $args['date_to'] ?? null;
        if ($id < 1 || !self::code($key) || ($report['key'] ?? null) !== $key || !is_bool($report['ok'] ?? null)
            || (($from !== null || $to !== null) && !self::range($from, $to))
            || array_diff_key($args, array_flip(['period_id', 'check', 'date_from', 'date_to'])) !== []) return null;
        $selection = ['period_id' => $id, 'check' => $key];
        $url = "/accounting/periods/$id/closing";
        if ($from !== null && $to !== null) {
            $selection += ['date_from' => $from, 'date_to' => $to];
            $url = self::url('/accounting/monthly-check', $selection);
        }
        $value = $report['value'] ?? null;
        $count = is_array($value) ? self::integer($value['count'] ?? null) : null;
        $facts = [];
        $warnings = [];
        $summary = ['available' => true, 'selection' => $selection, 'ok' => $report['ok'], 'url' => $url];
        if ($count !== null && $count >= 0) {
            $summary['matched'] = $count;
            $facts[] = self::fact('Počet aktuálních nálezů', (string) $count, 'Účetní kontrola · ' . $key, $url);
        }
        return compact('facts', 'warnings', 'summary');
    }

    private static function checks(string $kind, array $report, array $args): ?array
    {
        $monthly = $kind === 'monthly_check';
        $period = self::period($report, $args);
        $allowed = $monthly ? ['period_id', 'date_from', 'date_to'] : ['period_id'];
        if ($period === null || array_diff_key($args, array_flip($allowed)) !== []) {
            return null;
        }
        [$id, $start, $end] = $period;
        $facts = [];
        $warnings = [];
        if (!$monthly) {
            $status = $report['period']['status'] ?? null;
            if (!in_array($status, ['open', 'closing', 'closed', 'reviewed', 'approved'], true) || !is_array($report['steps'] ?? null)) {
                return null;
            }
            $source = "Účetní uzávěrka · $start až $end";
            $url = "/accounting/periods/$id/closing";
            $facts[] = self::fact('Stav období', ['open' => 'Otevřené', 'closing' => 'Probíhá uzávěrka', 'closed' => 'Uzavřené', 'reviewed' => 'Zkontrolované', 'approved' => 'Schválené'][$status], $source, $url);
            $summary = ['available' => true, 'period_id' => $id, 'status' => $status, 'url' => $url];
            foreach (['can_start', 'can_close', 'can_open_next', 'precheck_stale', 'stock_step_required', 'depreciation_step_required'] as $key) {
                if (is_bool($report[$key] ?? null)) $summary[$key] = $report[$key];
            }
            foreach (array_slice($report['steps'], 0, 40) as $step) {
                if (self::code($step['step_key'] ?? null) && in_array($step['status'] ?? null, ['pending', 'done', 'skipped'], true)) {
                    $summary['steps'][$step['step_key']] = $step['status'];
                }
            }
            foreach (array_slice((array) ($report['close_blockers'] ?? []), 0, 30) as $reason) {
                if (self::code($reason)) $summary['blockers'][] = $reason;
            }
            if (($summary['precheck_stale'] ?? false) === true) {
                $warnings[] = 'Uložená vstupní kontrola uzávěrky je zastaralá. Na aktuální nálezy spusťte kontrolu znovu.';
            }
            if (isset($report['income_tax_stale'])) $warnings[] = 'Uzávěrka vyžaduje znovu ověřit daň z příjmů.';
            return compact('facts', 'warnings', 'summary');
        }

        $from = $report['range_from'] ?? null;
        $to = $report['range_to'] ?? null;
        if (!self::range($from, $to, $start, $end)
            || $from !== ($args['date_from'] ?? $start) || $to !== ($args['date_to'] ?? $end)
            || !is_array($report['checks'] ?? null) || $report['checks'] === []) {
            return null;
        }
        $source = "Měsíční kontrola · $from až $to";
        $selection = ['period_id' => $id, 'date_from' => $from, 'date_to' => $to];
        $url = self::url('/accounting/monthly-check', $selection);
        $checks = $findings = [];
        foreach ($report['checks'] as $check) {
            if (!is_array($check) || !self::code($check['key'] ?? null) || !is_bool($check['ok'] ?? null)) {
                return null;
            }
            $key = $check['key'];
            $checks[$key] = [
                'ok' => $check['ok'],
                'severity' => in_array($check['severity'] ?? null, ['error', 'warning', 'info'], true) ? $check['severity'] : null,
            ];
            if (!$check['ok']) {
                $link = self::url('/accounting/monthly-check', $selection + ['check' => $key]);
                $findings[] = self::drilldown('accounting_period_check_findings', $selection + ['check' => $key], $link);
            }
        }
        $facts[] = self::fact('Kontroly s nálezem', count($findings) . ' / ' . count($checks), $source, $url);
        $summary = ['available' => true, 'selection' => $selection, 'checks' => $checks, 'drilldowns' => array_slice($findings, 0, self::MAX_EXAMPLES)];
        return compact('facts', 'warnings', 'summary');
    }

    private static function ledger(string $kind, array $report, array $args): ?array
    {
        $period = self::period($report, $args);
        if ($period === null) return null;
        [$id, $start, $end] = $period;
        $from = $report['from'] ?? null;
        $to = $report['to'] ?? null;
        $general = $kind === 'general_ledger';
        $allowed = ['period_id', 'analytics', 'after_closing', 'from', 'to'];
        if ($general) array_push($allowed, 'account_from', 'account_to', 'vendor', 'client', 'item');
        if (!self::range($from, $to, $start, $end) || array_diff_key($args, array_flip($allowed)) !== []
            || $from !== ($args['from'] ?? $start) || $to !== ($args['to'] ?? $end)
            || !empty($report['dimension']) || !is_array($report['totals'] ?? null)) {
            return null;
        }
        $analytics = $args['analytics'] ?? false;
        $afterClosing = $args['after_closing'] ?? false;
        if (!is_bool($analytics) || !is_bool($afterClosing) || ($general && ($report['analytics'] ?? false) !== $analytics)) {
            return null;
        }
        $selection = ['period_id' => $id, 'from' => $from, 'to' => $to, 'analytics' => (int) $analytics, 'after_closing' => (int) $afterClosing];
        if ($general) {
            $accountFrom = $args['account_from'] ?? '';
            $accountTo = $args['account_to'] ?? '';
            if (!is_string($accountFrom) || !is_string($accountTo)) return null;
            try {
                $range = AccountCodeRange::parse($accountFrom, $accountTo);
            } catch (AccountCodeRangeException) {
                return null;
            }
            if (($report['account_from'] ?? '') !== $range->from || ($report['account_to'] ?? '') !== $range->to) return null;
            $selection += array_filter(['account_from' => $range->from, 'account_to' => $range->to], static fn (string $v): bool => $v !== '');
            foreach (['vendor', 'client', 'item'] as $field) {
                $filter = $args[$field] ?? null;
                if ($filter !== null && (!is_string($filter) || mb_strlen($filter) > 200)) return null;
                if (($report[$field] ?? '') !== trim($filter ?? '')) return null;
                if ($filter !== null && trim($filter) !== '') $selection[$field] = trim($filter);
            }
        }
        $route = $general ? '/accounting/general-ledger' : '/accounting/trial-balance';
        $url = self::url($route, $selection);
        $source = ($general ? 'Hlavní kniha' : 'Obratová předvaha') . " · $from až $to";
        $money = $general
            ? ['opening_md', 'opening_d', 'turnover_md', 'turnover_d', 'closing_md', 'closing_d']
            : ['ps_md', 'ps_d', 'turnover_md', 'turnover_d', 'ks_md', 'ks_d'];
        $totals = self::amounts($report['totals'], $money);
        if (count($totals) !== count($money)) return null;
        $labels = ['Počáteční stav MD', 'Počáteční stav Dal', 'Obrat MD', 'Obrat Dal', 'Konečný stav MD', 'Konečný stav Dal'];
        $facts = [];
        foreach ($money as $i => $key) $facts[] = self::fact($labels[$i], $totals[$key] . ' CZK', $source, $url);
        $rows = $report[$general ? 'accounts' : 'rows'] ?? [];
        if (!is_array($rows)) return null;
        $examples = [];
        foreach (array_slice($rows, 0, self::MAX_EXAMPLES) as $row) {
            if (!is_array($row) || !is_string($row['account_code'] ?? null)
                || preg_match('/^[0-9A-Za-z._\/-]{1,10}$/D', $row['account_code']) !== 1) continue;
            $data = ['account_code' => $row['account_code']] + self::amounts($row, $money);
            $accountId = self::integer($row['account_id'] ?? null);
            if ($accountId > 0) $data['url'] = self::url('/accounting/general-ledger', $selection + ['account_id' => $accountId]);
            $examples[] = $data;
        }
        $summary = ['available' => true, 'selection' => $selection, 'totals' => $totals, 'matched' => count($rows),
            'shown' => count($examples), 'totals_complete' => true, 'examples' => $examples, 'url' => $url];
        $warnings = [];
        return compact('facts', 'warnings', 'summary');
    }

    private static function incomeTax(array $report, array $args): ?array
    {
        $year = self::integer($args['year'] ?? null);
        if ($year === null || self::integer($report['year'] ?? null) !== $year
            || array_diff_key($args, array_flip(['year', 'type'])) !== []) return null;
        $result = $report['result'] ?? null;
        $status = $report['status'] ?? null;
        $type = $report['type'] ?? null;
        $facts = [];
        $warnings = [];
        if (is_array($result) && in_array($status, ['none', 'draft', 'final'], true)
            && in_array($type, ['po', 'fo'], true) && (!isset($args['type']) || $args['type'] === $type)) {
            $url = self::url('/reports/income-tax', ['year' => $year, 'type' => $type]);
            $source = ($type === 'po' ? 'DPPO' : 'DPFO') . " · $year · " . ($status === 'final' ? 'uložený výpočet' : 'pracovní náhled');
            $amounts = self::amounts([
                'tax' => $result['tax'] ?? null,
                'advances_paid' => $result[$type === 'po' ? 'advances_paid' : 'advances'] ?? null,
                'balance_due' => $result['balance_due'] ?? null,
            ], ['tax', 'advances_paid', 'balance_due']);
            foreach (['tax' => 'Celková daň', 'advances_paid' => $type === 'po' ? 'Uhrazené zálohy' : 'Zálohy a sražená daň',
                'balance_due' => 'Zůstatek daně'] as $key => $label) {
                if (isset($amounts[$key])) $facts[] = self::fact($label, $amounts[$key] . ' CZK', $source, $url);
            }
            $summary = ['available' => true, 'year' => $year, 'type' => $type, 'status' => $status, 'amounts' => $amounts, 'url' => $url];
            if ($status !== 'final') $warnings[] = 'Částky vycházejí z pracovního náhledu přiznání.';
            if (($result['projection']['is_projection'] ?? false) === true) {
                $warnings[] = 'Pracovní náhled má také samostatnou projekci závěrkových operací; uvedené částky ji nezahrnují.';
            }
            if (!empty($report['advances_mismatch'])) $warnings[] = 'Uložené zálohy přiznání se liší od evidence úhrad.';
            return $facts === [] ? null : compact('facts', 'warnings', 'summary');
        }

        $mode = $report['mode'] ?? null;
        if (isset($args['type']) || !in_array($mode, ['retrospective', 'forecast'], true)) return null;
        $source = "Daňový optimalizátor · $year";
        $url = self::url('/tax', ['year' => $year]);
        $amounts = self::amounts($report, ['income', 'ytd_income']);
        $amounts += self::amounts((array) ($report['predict'] ?? []), ['projected']);
        foreach (['income' => 'Příjmy za období', 'ytd_income' => 'Dosavadní příjmy', 'projected' => 'Projekce příjmů'] as $key => $label) {
            if (isset($amounts[$key])) $facts[] = self::fact($label, $amounts[$key] . ' CZK', $source, $url);
        }
        $summary = ['available' => true, 'year' => $year, 'mode' => $mode, 'amounts' => $amounts, 'url' => $url];
        $warnings[] = 'Daňový optimalizátor uvádí údaje pro odhad. Podané přiznání vyžaduje údaje z archivu.';
        return $facts === [] ? null : compact('facts', 'warnings', 'summary');
    }

    private static function period(array $report, array $args): ?array
    {
        $id = self::integer($args['period_id'] ?? null);
        $period = $report['period'] ?? null;
        if ($id === null || $id <= 0 || !is_array($period) || self::integer($period['id'] ?? null) !== $id
            || !self::range($period['starts_on'] ?? null, $period['ends_on'] ?? null)) return null;
        return [$id, $period['starts_on'], $period['ends_on']];
    }

    private static function range(mixed $from, mixed $to, ?string $start = null, ?string $end = null): bool
    {
        return is_string($from) && is_string($to) && IsoDate::isValid($from) && IsoDate::isValid($to) && $from <= $to
            && ($start === null || $from >= $start) && ($end === null || $to <= $end);
    }

    private static function integer(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && preg_match('/^[0-9]{1,16}$/D', $value) === 1 ? (int) $value : null);
    }

    private static function code(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z0-9_]{1,80}$/D', $value) === 1;
    }

    private static function amounts(array $row, array $keys): array
    {
        $numbers = [];
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;
            if (is_float($value)) $value = sprintf('%.2F', $value);
            if (is_int($value)) $value = (string) $value;
            if (!is_string($value) || preg_match('/^(-?[0-9]{1,20})(?:\.([0-9]{1,8}))?$/D', $value, $match) !== 1) continue;
            $numbers[$key] = $match[1] . '.' . str_pad($match[2] ?? '', 2, '0');
        }
        return $numbers;
    }

    private static function fact(string $label, string $value, string $source, string $url): array
    {
        return compact('label', 'value', 'source', 'url');
    }

    private static function drilldown(string $tool, array $arguments, string $url): array
    {
        return compact('tool', 'arguments', 'url');
    }

    private static function url(string $route, array $query): string
    {
        return $route . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
