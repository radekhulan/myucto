<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use DateTimeImmutable;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Co která firma nepodala a co nezaplatila: nejdůležitější období každé zákonné agendy pro úvodní
 * přehled účetní kanceláře. Období, termíny, doložená podání i úhrady počítá
 * {@see PortfolioAgendaService}, tady se z nich jen vybírá.
 *
 * Kancelář, která přešla z jiného programu, má starší podání mimo evidenci. Firma má proto datum,
 * od kterého se termíny hlídají (`supplier.portfolio_watch_from`). Bez něj se období po termínu
 * hlásí až od prvního podání doloženého v aplikaci, jinak je agenda jen nehlídaná.
 */
final class PortfolioObligationsService
{
    public const CODES = ['vat', 'control_report', 'summary_report', 'oss', 'jmhz', 'tax_advances', 'corporate_tax', 'personal_tax'];

    /** Termín do tolika dní se hlásí jako blízký. */
    public const SOON_DAYS = 10;

    /** Termín do tolika dní má přednost před naposledy podaným obdobím. */
    private const NEXT_DAYS = 35;

    /** XML vzniklo, ale podání nikdo nedoložil ani neoznačil. */
    private const PREPARED_SOURCES = ['generated'];

    public function __construct(
        private readonly PortfolioAgendaService $agendas,
        private readonly PortfolioSetupService $setup,
    ) {}

    /** @return array{today:string, soon_days:int, codes:list<string>, companies:list<array<string,mixed>>} */
    public function overview(Request $request, DateTimeImmutable $today): array
    {
        $year = (int) $today->format('Y');
        $companies = [];
        $periods = [];
        foreach ([$year - 1, $year] as $wanted) {
            foreach ($this->agendas->overview($request, $wanted, null, $today, self::CODES, true)['companies'] as $company) {
                $companies[$company['id']] = ['id' => $company['id'], 'name' => $company['name'], 'ic' => $company['ic'] ?? null, 'can_edit' => $company['can_edit'], 'watch_from' => $company['watch_from']];
                foreach ($company['agendas'] as $code => $agenda) {
                    $periods[$company['id']][$code] = [...$periods[$company['id']][$code] ?? [], ...$agenda['periods']];
                }
            }
        }
        $used = [];
        $setup = $this->setup->issues(
            self::companiesWith($periods, 'vat'),
            self::companiesWith($periods, 'jmhz'),
            $today,
        );
        foreach ($companies as $id => &$company) {
            $company['agendas'] = [];
            foreach (self::CODES as $code) {
                $summary = self::summarize($periods[$id][$code] ?? [], $company['watch_from'] !== null);
                if ($summary !== null) {
                    $company['agendas'][$code] = $summary;
                    $used[$code] = true;
                }
            }
            $company['agendas'] = (object) $company['agendas'];
            $company['setup'] = $setup[$id] ?? [];
        }
        unset($company);

        return [
            'today' => $today->format('Y-m-d'),
            'soon_days' => self::SOON_DAYS,
            'codes' => array_values(array_filter(self::CODES, static fn (string $code): bool => isset($used[$code]))),
            'companies' => array_values($companies),
        ];
    }

    /**
     * Firmy, u kterých uživatel agendu vidí, i když v ní firma žádné období nemá.
     *
     * @param array<int, array<string, mixed>> $periods
     * @return list<int>
     */
    private static function companiesWith(array $periods, string $code): array
    {
        return array_keys(array_filter($periods, static fn (array $agendas): bool => isset($agendas[$code])));
    }

    /**
     * @param list<array<string,mixed>> $periods období jedné agendy vzestupně
     * @param bool $watching firma má nastavené datum, od kterého se termíny hlídají
     * @return array{state:string, period:array<string,mixed>, overdue:int, unpaid:?array<string,mixed>}|null
     */
    public static function summarize(array $periods, bool $watching): ?array
    {
        $periods = array_values(array_filter($periods, static fn (array $p): bool => $p['deadline'] !== null || $p['completed'] || $p['payment'] !== null));
        if ($periods === []) {
            return null;
        }
        usort($periods, static fn (array $a, array $b): int => [$a['start'], $a['cadence']] <=> [$b['start'], $b['cadence']]);

        $known = $watching;
        $untracked = null;
        $overdue = [];
        $next = null;
        $done = null;
        foreach ($periods as $period) {
            if ($period['completed']) {
                $known = true;
                $done = $period;
            } elseif (($period['days_until_deadline'] ?? 0) < 0) {
                if ($known && $period['watched']) {
                    $overdue[] = $period;
                } elseif (!$known) {
                    $untracked = $period;
                }
            } elseif ($period['deadline'] !== null) {
                $next ??= $period;
            }
        }

        $main = $overdue[0] ?? null;
        if ($main !== null) {
            // Nejstarší skutečně chybějící podání má přednost před připraveným a nepotvrzeným.
            foreach ($overdue as $period) {
                if (self::overdueState($period) === 'missing') {
                    $main = $period;
                    break;
                }
            }
            $state = self::overdueState($main);
        } elseif ($next !== null && ($next['days_until_deadline'] <= self::NEXT_DAYS || ($done === null && $untracked === null))) {
            $main = $next;
            $state = $next['days_until_deadline'] <= self::SOON_DAYS ? 'soon' : 'planned';
        } elseif ($done !== null) {
            $main = $done;
            $state = 'done';
        } elseif ($untracked !== null) {
            $main = $untracked;
            $state = 'untracked';
        } else {
            return null;
        }

        return ['state' => $state, 'period' => $main, 'overdue' => count($overdue), 'unpaid' => $known ? self::unpaid($periods) : null];
    }

    private static function overdueState(array $period): string
    {
        return in_array($period['source_status'], self::PREPARED_SOURCES, true) || $period['manual_status'] === 'ready' ? 'unconfirmed' : 'missing';
    }

    /**
     * Daň po splatnosti, kterou nepokrývá banka. Neověřená úhrada (chybí výpis) se hlásí zvlášť,
     * o nezaplacení nic neříká.
     */
    private static function unpaid(array $periods): ?array
    {
        $amount = 0.0;
        $count = 0;
        $first = null;
        foreach (['unpaid', 'unverified'] as $status) {
            foreach ($periods as $period) {
                if (($period['payment']['status'] ?? null) === $status) {
                    $amount += max(0.0, $period['payment']['amount'] - $period['payment']['paid_amount']);
                    $count++;
                    $first ??= $period;
                }
            }
            if ($first !== null) {
                return ['status' => $status, 'count' => $count, 'amount' => round($amount, 2), 'due_on' => $first['payment']['due_on'], 'link' => $first['payment']['link']];
            }
        }
        return null;
    }
}
