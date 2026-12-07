<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use DateTimeImmutable;
use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Kurz ČNB k rozvahovému dni (§ 24 odst. 6 písm. b) ZoÚ): jediné místo, které
 * rozhoduje, zda kurz použitý pro přecenění opravdu platí k rozvahovému dni.
 *
 * ČNB vyhlašuje kurz v pracovní den a ten platí i pro následující víkend a svátky.
 * Kurz z předchozího dne je tedy správný jen tehdy, když mezi jeho datem a
 * rozvahovým dnem neleží žádný pracovní den (rozvahový den v sobotu → kurz z pátku).
 * Jinak jde o poslední známý kurz z mezipaměti: ČNB kurz k rozvahovému dni ještě
 * nevyhlásila (uzávěrka před 31. 12.) nebo se ho nepodařilo stáhnout.
 * Přecenění takovým kurzem je účetní chyba, proto ho spuštění kroku odmítne,
 * dokud účetní kurz nenačte, nebo použití výslovně nepotvrdí s odůvodněním.
 *
 * Sdílí ho obě cesty kroku Kurzové rozdíly: vyhláška 500 ({@see FxRevaluationService})
 * i vyhláška 504 ({@see Fx504Service}).
 */
final class BalanceDayFxRate
{
    public const ERROR_CODE = 'fx_rate_not_for_balance_day';
    public const REASON_MIN_LENGTH = 10;
    public const REASON_MAX_LENGTH = 500;

    /** Den vyhlášení kurzu, který platí k rozvahovému dni: poslední pracovní den nejpozději k němu. */
    public static function expectedRateDate(string $asOf): string
    {
        $day = new DateTimeImmutable($asOf);
        for ($i = 0; $i < 31 && !CzechWorkingDays::isWorkingDay($day); $i++) {
            $day = $day->modify('-1 day');
        }
        return $day->format('Y-m-d');
    }

    public static function isStale(string $rateDate, string $asOf): bool
    {
        return $rateDate < self::expectedRateDate($asOf);
    }

    /**
     * Doplní ke kurzům náhledu den, ke kterému má kurz být, a příznak `stale`.
     *
     * @param list<array<string,mixed>> $rateInfo
     * @return list<array<string,mixed>>
     */
    public static function annotate(array $rateInfo, string $asOf): array
    {
        $expected = self::expectedRateDate($asOf);
        return array_map(static fn (array $info): array => $info + [
            'expected_rate_date' => $expected,
            'stale' => (string) ($info['rate_date'] ?? '') < $expected,
        ], $rateInfo);
    }

    /**
     * @param list<array<string,mixed>> $rateInfo
     * @return list<array{currency:string, rate_date:string, expected_rate_date:string}>
     */
    public static function staleRates(array $rateInfo, string $asOf): array
    {
        $expected = self::expectedRateDate($asOf);
        $out = [];
        foreach ($rateInfo as $info) {
            $rateDate = (string) ($info['rate_date'] ?? '');
            if ($rateDate < $expected) {
                $out[] = ['currency' => (string) $info['currency'], 'rate_date' => $rateDate, 'expected_rate_date' => $expected];
            }
        }
        return $out;
    }

    /**
     * Brána spuštění kroku. Bez zastaralého kurzu vrací null. Se zastaralým kurzem
     * vyžaduje odůvodnění účetní; vrací záznam potvrzení pro payload kroku a audit.
     *
     * @param list<array<string,mixed>> $rateInfo kurzy skutečně použité pro zápis
     * @return array{reason:string, as_of:string, rates:list<array{currency:string, rate_date:string, expected_rate_date:string}>}|null
     */
    public static function confirmation(array $rateInfo, string $asOf, mixed $reason): ?array
    {
        $stale = self::staleRates($rateInfo, $asOf);
        if ($stale === []) {
            return null;
        }
        $text = is_string($reason) ? trim($reason) : '';
        if (mb_strlen($text) < self::REASON_MIN_LENGTH) {
            $list = implode(', ', array_map(
                static fn (array $r): string => $r['currency'] . ' z ' . self::czDate($r['rate_date']),
                $stale,
            ));
            throw new ClosingException(
                self::ERROR_CODE,
                'Kurz ČNB k rozvahovému dni ' . self::czDate($asOf) . ' zatím není k dispozici (použitý kurz: ' . $list . '). '
                    . 'Načtěte kurz ČNB k ' . self::czDate($stale[0]['expected_rate_date'])
                    . ' po jeho vyhlášení, nebo použití posledního známého kurzu výslovně potvrďte s odůvodněním.',
                422,
                ['as_of' => $asOf, 'rates' => $stale, 'reason_min_length' => self::REASON_MIN_LENGTH],
            );
        }
        if (mb_strlen($text) > self::REASON_MAX_LENGTH) {
            throw new ClosingException('validation_failed', 'Odůvodnění může mít nejvýše ' . self::REASON_MAX_LENGTH . ' znaků.', 422);
        }
        return ['reason' => $text, 'as_of' => $asOf, 'rates' => $stale];
    }

    private static function czDate(string $date): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $d === false ? $date : $d->format('j. n. Y');
    }
}
