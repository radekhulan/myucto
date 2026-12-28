<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use DateTimeImmutable;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\FixedExchangeRateRepository;

/**
 * Pevný kurz per firma (§24 odst. 7 ZoÚ — Fáze F).
 *
 * Účetní jednotka si vnitřním předpisem může zvolit PEVNÝ kurz použitý po celé
 * účetní období (měsíc / rok) místo denního kurzu ČNB k DUZP. Tato služba je
 * JEDINÝ bod, kde se pevný kurz rozhoduje; volá ji {@see ExchangeRateApplier}
 * při uložení dokladu a výsledek se zapíše do `invoices.exchange_rate`. Odtud
 * ho čtou PostingService i VatLedgerService — jeden zdroj pravdy, ne dva výpočty.
 *
 * `resolve()` vrací NULL když:
 *   - firma je v režimu 'daily' (default — beze změny, volající použije ČNB), nebo
 *   - pevný kurz pro dané období/měnu není nastavený (volající bezpečně spadne
 *     zpět na denní ČNB kurz, ať se doklad neuloží bez kurzu).
 *
 * Roční kurz platí po celé účetní období (§ 24 odst. 7 ZoÚ), hledá se tedy pod označením období, do kterého datum
 * patří. Firma s hospodářským rokem, která měla roční kurzy uložené podle kalendářních let, zvolí období, od kterého
 * to platí ({@see AccountingSupplierSettingsRepository::getFxAnnualPeriodFrom()}); do té doby se nic nemění.
 * Měsíční kurz jde vždy podle kalendářního měsíce.
 */
final class FixedExchangeRateService
{
    public function __construct(
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly FixedExchangeRateRepository $rates,
        private readonly AccountingPeriodRepository $periods,
    ) {}

    /**
     * Pevný kurz pro firmu/měnu/datum, nebo NULL (režim daily / kurz nenastaven).
     *
     * @return array{rate: float, rate_date: string, mode: string, source: string}|null
     */
    public function resolve(int $supplierId, string $currencyCode, DateTimeImmutable $date): ?array
    {
        $code = strtoupper(trim($currencyCode));
        if ($code === '' || $code === 'CZK') {
            return null;
        }
        $mode = $this->settings->getFxRateMode($supplierId);
        if ($mode !== 'fixed_monthly' && $mode !== 'fixed_annual') {
            return null; // daily → denní ČNB (beze změny chování)
        }

        $day = $date->format('Y-m-d');
        $year = (int) $date->format('Y');
        $month = $mode === 'fixed_monthly' ? (int) $date->format('n') : 0;
        // rate_date = první den období, ke kterému se pevný kurz stanoví.
        $rateDate = sprintf('%04d-%02d-01', $year, max(1, $month));
        if ($mode === 'fixed_annual' && $this->annualByPeriod($supplierId, $day)) {
            $calendar = $this->periods->fiscalCalendar($supplierId);
            $year = $calendar->fiscalYearOfDate($day);
            $rateDate = $calendar->periodStart($year);
        }

        $found = $this->rates->find($supplierId, $code, $year, $month);
        if ($found === null || $found['rate'] <= 0) {
            return null; // pevný kurz pro období není → fallback na ČNB (volající)
        }

        return [
            'rate'      => $found['rate'],
            'rate_date' => $rateDate,
            'mode'      => $mode,
            'source'    => 'fixed',
        ];
    }

    /** Řídí se roční kurz pro daný den účetním obdobím, nebo ještě kalendářním rokem? */
    public function annualByPeriod(int $supplierId, string $date): bool
    {
        $from = $this->settings->getFxAnnualPeriodFrom($supplierId);

        return $from === null || $date >= $from;
    }

    /**
     * Aktuální kurzový režim firmy — pro {@see ExchangeRateApplier}, aby dokázal
     * odlišit „firma je v denním režimu" od „firma je v pevném režimu, ale pro
     * tohle období/měnu pevný kurz chybí" (adversariální review 2026-07, STŘEDNÍ
     * nález: druhý případ se dřív tiše přepočítal ČNB kurzem beze stopy, že šlo
     * o výjimku z vlastní účetní směrnice).
     */
    public function modeFor(int $supplierId): string
    {
        return $this->settings->getFxRateMode($supplierId);
    }
}
