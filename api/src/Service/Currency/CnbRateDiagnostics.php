<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

/**
 * Kontrola `cnb_rates` pro Systém → Diagnostika: mezery v historii kurzů ČNB za aktuální
 * a předchozí rok u měn, které instance používá ({@see CnbRateGapFiller}).
 *
 * Jen čtení databáze, bez sítě. Chybějící kurzy jsou varování, ne chyba: doplní je noční
 * cron nebo `api/bin/backfill-cnb-rates.php`, a dokud chybí, sáhne přepočet na poslední
 * známý kurz. Instance bez cizích měn je v pořádku (varianta `no_currency`). Selhání
 * měření je `skip`, stejně jako u ostatních kontrol Diagnostiky.
 */
final class CnbRateDiagnostics
{
    public const CHECK = 'cnb_rates';
    private const MANUAL = '999_Reseni_problemu';

    public function __construct(private readonly CnbRateGapFiller $filler) {}

    /**
     * Připojí kontrolu k reportu Diagnostiky a přepočítá souhrn.
     *
     * @param array{summary:array<string,mixed>,checks:list<array<string,mixed>>} $report
     * @return array{summary:array<string,mixed>,checks:list<array<string,mixed>>}
     */
    public function appendTo(array $report): array
    {
        $check = $this->check();
        $report['checks'][] = $check;
        $status = (string) $check['status'];
        $report['summary'][$status] = (int) ($report['summary'][$status] ?? 0) + 1;
        $report['summary']['status'] = ($report['summary']['fail'] ?? 0) > 0
            ? 'fail'
            : (($report['summary']['warn'] ?? 0) > 0 ? 'warn' : 'ok');

        return $report;
    }

    /**
     * @param list<string>|null $currencies null = měny instance
     * @return array<string,mixed> kontrola ve tvaru reportu Diagnostiky
     */
    public function check(?\DateTimeImmutable $today = null, ?array $currencies = null): array
    {
        try {
            $coverage = $this->filler->coverage($today, $currencies);
        } catch (\Throwable) {
            return self::result('skip', '?', '0');
        }
        $period = CnbRateCoverage::czDate($coverage->from) . ' - ' . CnbRateCoverage::czDate($coverage->to);
        if ($coverage->isEmpty()) {
            return self::result('ok', '', '', '', ['currencies' => []], 'no_currency');
        }
        $info = implode(', ', $coverage->currencies);
        if ($coverage->complete()) {
            return self::result('ok', '', $period, $info, [
                'currencies' => $coverage->currencies,
                'from' => $coverage->from,
                'to' => $coverage->to,
                'missing_days' => 0,
            ]);
        }
        $days = CnbRateGapFiller::missingDayCount($coverage);
        return self::result('warn', $days . ': ' . $coverage->describeMissing(), $period, $info, [
            'currencies' => $coverage->currencies,
            'from' => $coverage->from,
            'to' => $coverage->to,
            'missing_days' => $days,
            'missing' => $coverage->missingRanges(),
            'command' => $coverage->backfillCommand(),
        ]);
    }

    /**
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private static function result(
        string $status,
        string $actual,
        string $expected,
        string $info = '',
        array $meta = [],
        string $variant = '',
    ): array {
        $check = [
            'id' => self::CHECK,
            'status' => $status,
            'actual' => $actual,
            'expected' => $expected,
            'info' => $info,
            'manual' => self::MANUAL,
            'meta' => $meta,
        ];
        if ($variant !== '') {
            $check['variant'] = $variant;
        }
        return $check;
    }
}
