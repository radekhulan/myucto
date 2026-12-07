<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Service\Accounting\AccountingPeriodStatus;

/**
 * Den výkazu za účetní období, když ho volající nezadá. Jediné pravidlo pro rozvahu,
 * obě VZZ, pohled po účtech, výkazy 504, kritéria kategorie ÚJ i saldokonto:
 *
 *   - uzavřené období (uzávěrka proběhla) → konec období. Uzavřené knihy mají jen
 *     roční výkaz a zápisy s datem po dnešku (úroky, dohady, uzávěrka k 31. 12.)
 *     do něj patří, i když se uzávěrka udělala před koncem roku;
 *   - otevřené období → dnešek, nejvýš konec období (průběžný výkaz). Zaúčtované
 *     zápisy s pozdějším datem výkaz nezahrnuje, ohlásí je ale v kontrole
 *     `later_entries` ({@see FinancialStatementService}). Výkazy 504 den navíc
 *     posouvají nejméně na začátek období ({@see StatementFrameworkResolver}).
 *
 * Dřív každá cesta počítala `min(ends_on, dnes)` sama, takže výkaz uzavřeného roku
 * otevřený před 31. 12. tiše vynechal zápisy ke konci roku, zatímco předvaha
 * a hlavní kniha je měly.
 */
final class StatementDate
{
    /** @param array<string,mixed> $period řádek accounting_periods (starts_on, ends_on, status) */
    public static function defaultFor(array $period, ?string $today = null): string
    {
        $endsOn = (string) $period['ends_on'];
        if (AccountingPeriodStatus::isClosed((string) ($period['status'] ?? ''))) {
            return $endsOn;
        }

        return min($endsOn, $today ?? date('Y-m-d'));
    }
}
