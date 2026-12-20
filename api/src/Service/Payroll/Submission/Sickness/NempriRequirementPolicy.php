<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Sickness;

/**
 * Musí NEMPRI nést údaje rozhodného období, nebo je ČSSZ bere z JMHZ?
 *
 * ## Doslovné znění, ze kterého se rozhoduje
 *
 * **Čl. XXV bod 1 zákona č. 360/2025 Sb.** (přechodné ustanovení k zákonu
 * č. 187/2006 Sb.) — „Údaje potřebné pro výpočet dávky nemocenského pojištění,
 * které byl zaměstnavatel povinen předávat příslušné územní správě sociálního
 * zabezpečení na předepsaném tiskopisu podle zákona č. 187/2006 Sb., ve znění
 * účinném před 1. dubnem 2026, a které od 1. dubna 2026 je zaměstnavatel
 * povinen sdělovat České správě sociálního zabezpečení prostřednictvím
 * jednotného měsíčního hlášení podle zákona o jednotném měsíčním hlášení
 * zaměstnavatele, je zaměstnavatel povinen předávat na tomto tiskopisu
 * příslušné územní správě sociálního zabezpečení ještě po dobu 12 kalendářních
 * měsíců od 1. dubna 2026, a dále vždy, jestliže rozhodné období alespoň
 * částečně spadá do období před 1. dubnem 2026."
 *
 * **§ 97 odst. 4 věta druhá zákona č. 187/2006 Sb.** (od 1. 4. 2026) —
 * „Údaji potřebnými pro výpočet dávek se rozumí vyměřovací základy pro
 * pojistné na nemocenské a důchodové pojištění podle § 18 odst. 2 a vyloučené
 * dny podle § 18 odst. 7."
 *
 * ## Co pravidlo NEruší
 *
 * Přechodné ustanovení se týká jen měsíců rozhodného období (příjmy
 * a vyloučené dny), které nese JMHZ. Oznámení o žádosti o dávku samo dál
 * trvá: § 97 odst. 1 a 2 ukládá předat sdělení zaměstnance, podklady pro nárok
 * a údaje o způsobu výplaty, které JMHZ nenese. ČSSZ k tomu uvádí, že od
 * 1. 4. 2027 vznikne NEMPRI27 (s omezeným rozsahem údajů) a NEMPRI25 zůstane
 * zachována. Povinnost a lhůta NEMPRI ({@see SicknessDeadlinePolicy}) se proto
 * podle této politiky neruší, mění se jen to, zda zákon rozhodné období
 * na tiskopisu vyžaduje.
 *
 * ## Jak se čte „12 kalendářních měsíců od 1. dubna 2026"
 *
 * Rozhoduje den vzniku sociální události (rozhodný den, § 19 odst. 11):
 * událost do 31. 3. 2027 období na tiskopisu nese vždy. Je to i bezpečnější
 * čtení — podání pozdě po 31. 3. 2027 k události z doby přechodu nese údaje,
 * které ČSSZ z JMHZ ještě nemusí mít celé. Po 31. 3. 2027 rozhoduje jen to,
 * zda rozhodné období začíná před 1. 4. 2026 (typicky období podle § 18
 * odst. 6 posunuté do dřívějšího kalendářního roku).
 *
 * Pravděpodobnou výši příjmu (§ 18 odst. 5, § 19 odst. 7 a 8) JMHZ nenese,
 * proto ji tiskopis nese vždy.
 */
final class NempriRequirementPolicy
{
    /** První měsíc, za který vyměřovací základy nese JMHZ. */
    public const JMHZ_FIRST_DAY = '2026-04-01';

    /** Poslední den vzniku události s rozhodným obdobím na tiskopisu vždy. */
    public const TRANSITION_LAST_DAY = '2027-03-31';

    public const LEGAL_REFERENCE = 'Čl. XXV bod 1 zákona č. 360/2025 Sb. a § 97 odst. 4 zákona č. 187/2006 Sb.';

    public const CODE_TRANSITION_EVENT = 'nempri_decisive_income_transition_event';
    public const CODE_BEFORE_JMHZ = 'nempri_decisive_income_before_jmhz';
    public const CODE_PROBABLE_INCOME = 'nempri_decisive_income_probable';
    public const CODE_FROM_JMHZ = 'nempri_decisive_income_from_jmhz';

    /** § 18 odst. 6 a § 19 odst. 7: kratší období nese pravděpodobný příjem. */
    private const MINIMUM_DAYS = 30;

    /**
     * @param string  $decisiveDate        rozhodný den (den vzniku sociální
     *                                     události, v ochranné lhůtě den po
     *                                     skončení zaměstnání, u druhého
     *                                     oznámení den převedení)
     * @param ?string $decisivePeriodFrom  první den skutečně použitého
     *                                     rozhodného období; `null` = období
     *                                     se neurčuje (§ 18 odst. 5)
     * @param ?string $decisivePeriodTo    jeho poslední den
     * @return array{required:bool,code:string,message:string,legal_reference:string,decisive_period_from:?string}
     */
    public static function assess(
        string $decisiveDate,
        ?string $decisivePeriodFrom,
        ?string $decisivePeriodTo = null,
    ): array {
        if ($decisivePeriodFrom === null
            || ($decisivePeriodTo !== null && (
                $decisivePeriodFrom > $decisivePeriodTo
                || self::inclusiveDays($decisivePeriodFrom, $decisivePeriodTo) < self::MINIMUM_DAYS
            ))
        ) {
            return self::result(
                true,
                self::CODE_PROBABLE_INCOME,
                'Rozhodné období nevzniklo nebo je kratší než 30 dnů, oznámení proto nese pravděpodobnou '
                . 'výši příjmu. Tu jednotné měsíční hlášení nenese, uvádí se vždy.',
                $decisivePeriodFrom,
            );
        }
        if ($decisiveDate <= self::TRANSITION_LAST_DAY) {
            return self::result(
                true,
                self::CODE_TRANSITION_EVENT,
                'Sociální událost vznikla do 31. 3. 2027, oznámení NEMPRI proto podle přechodného '
                . 'ustanovení nese i měsíce rozhodného období.',
                $decisivePeriodFrom,
            );
        }
        if ($decisivePeriodFrom < self::JMHZ_FIRST_DAY) {
            return self::result(
                true,
                self::CODE_BEFORE_JMHZ,
                'Rozhodné období začíná před 1. 4. 2026, kdy ještě nebylo jednotné měsíční hlášení. '
                . 'Oznámení NEMPRI proto nese i měsíce rozhodného období.',
                $decisivePeriodFrom,
            );
        }

        return self::result(
            false,
            self::CODE_FROM_JMHZ,
            'Celé rozhodné období pokrývá jednotné měsíční hlášení, příjmy a vyloučené dny si ČSSZ '
            . 'bere z JMHZ. Oznámení NEMPRI se dál podává (sdělení zaměstnance, způsob výplaty), '
            . 'rozhodné období v něm zákon nevyžaduje.',
            $decisivePeriodFrom,
        );
    }

    /**
     * Totéž pro případ dávky bez vyřešeného rozhodného období: hranice podle
     * § 18 odst. 3 a 4 ({@see NempriDecisivePeriodResolver::bounds()}).
     * Posune-li ho podání podle § 18 odst. 6 do dřívějšího roku, rozhodne
     * {@see self::assess()} nad skutečným obdobím.
     *
     * @param array<string,mixed> $row     případ (`incapacity_from`)
     * @param array<string,mixed> $context vztah (`start_date`, `actual_start_date`, `end_date`)
     * @return array{required:bool,code:string,message:string,legal_reference:string,decisive_period_from:?string}
     */
    public static function forCase(array $row, array $context): array
    {
        $end = $context['end_date'] ?? null;
        $decisiveDate = NempriDecisivePeriodResolver::decisiveDate(
            (string) $row['incapacity_from'],
            is_string($end) && $end !== '' ? $end : null,
        );
        $employmentStart = SicknessPayloadFactory::employmentFrom($context);
        if ($employmentStart === '') {
            return self::assess($decisiveDate, null);
        }
        [$from, $to] = NempriDecisivePeriodResolver::bounds($decisiveDate, $employmentStart);

        return self::assess($decisiveDate, $from, $to);
    }

    /**
     * @return array{required:bool,code:string,message:string,legal_reference:string,decisive_period_from:?string}
     */
    private static function result(bool $required, string $code, string $message, ?string $from): array
    {
        return [
            'required' => $required,
            'code' => $code,
            'message' => $message,
            'legal_reference' => self::LEGAL_REFERENCE,
            'decisive_period_from' => $from,
        ];
    }

    private static function inclusiveDays(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))
            ->diff(new \DateTimeImmutable($to))->days + 1;
    }
}
