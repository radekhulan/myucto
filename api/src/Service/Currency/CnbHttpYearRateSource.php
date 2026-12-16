<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

/**
 * Roční kurzovní lístek ČNB.
 *
 * Výstup má formát ročního souboru z webu ČNB: hlavička `Datum|1 AUD|...|100 JPY|...`,
 * řádky `02.01.2024|15,278|...` ({@see CnbRateHistory::parseYear()}).
 *
 * Primární zdroj je API ČNB (`api.cnb.cz`, `exrates/daily-year`), záložní roční soubor
 * z www.cnb.cz. V prosinci 2026 byl www.cnb.cz z adres hostingu SaaS nedostupný
 * (spojení vypršelo), zatímco api.cnb.cz odpovídal. Výpadek zdroje řeší {@see CnbHttp}.
 */
final class CnbHttpYearRateSource implements CnbYearRateSource
{
    public const URL = 'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/'
        . 'kurzy-devizoveho-trhu/rok.txt?rok=';

    private const TIMEOUT_SEC = 15;

    public function __construct(private readonly CnbHttp $http) {}

    public function fetchYear(int $year): ?string
    {
        $api = $this->http->get(CnbOutage::API, CnbHttp::API_BASE . 'daily-year?year=' . $year . '&lang=EN', self::TIMEOUT_SEC, CnbHttp::isJsonObject(...));
        if ($api !== null && $api['status'] === 200) {
            $text = self::apiYearToText($api['body']);
            if ($text !== null) {
                return $text;
            }
        }
        $web = $this->http->get(CnbOutage::WEB, self::URL . $year, self::TIMEOUT_SEC);
        if ($web === null || $web['status'] !== 200 || trim($web['body']) === '') {
            return null;
        }
        return $web['body'];
    }

    /**
     * JSON `exrates/daily-year` převede na formát ročního souboru. Měna, která část roku
     * chybí, má v těch dnech prázdnou buňku. Null, když odpověď nemá žádný kurz.
     */
    public static function apiYearToText(string $json): ?string
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['rates'] ?? null)) {
            return null;
        }
        $amounts = $days = [];
        foreach ($data['rates'] as $r) {
            if (!is_array($r)) {
                continue;
            }
            $code = strtoupper(trim((string) ($r['currencyCode'] ?? '')));
            $amount = (int) ($r['amount'] ?? 0);
            $rate = (float) ($r['rate'] ?? 0);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($r['validFor'] ?? ''));
            if (preg_match('/^[A-Z]{3}$/D', $code) !== 1 || $amount <= 0 || $rate <= 0 || $date === false) {
                continue;
            }
            // Množství se u měny může během roku změnit: kurz se přepočte na první známé množství.
            $amounts[$code] ??= $amount;
            $days[$date->format('Y-m-d')][$code] = $rate / $amount * $amounts[$code];
        }
        if ($days === []) {
            return null;
        }
        ksort($days);
        $codes = array_keys($amounts);
        sort($codes);
        $lines = ['Datum|' . implode('|', array_map(static fn (string $c): string => $amounts[$c] . ' ' . $c, $codes))];
        foreach ($days as $date => $rates) {
            $cells = [substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' . substr($date, 0, 4)];
            foreach ($codes as $c) {
                $cells[] = isset($rates[$c]) ? str_replace('.', ',', rtrim(rtrim(sprintf('%.6F', $rates[$c]), '0'), '.')) : '';
            }
            $lines[] = implode('|', $cells);
        }
        return implode("\n", $lines) . "\n";
    }
}
