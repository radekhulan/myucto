<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Návrh předběžného daňového zařazení řádku podle činnosti a účtu rámce 504 (#694) pro hromadné doplnění členění.
 *
 * Předběžné zařazení je pracovní údaj deníku: daňový výpočet ho nečte, konečný režim určí až rozhodnutí v posouzení.
 * Navrhuje se proto jen tam, kde ho určuje povaha účtu:
 *   - hospodářská činnost je předmětem daně,
 *   - přijaté dary (682) a členské příspěvky (684) hlavní činnosti bývají osvobozené (§ 19 odst. 1 písm. a), § 19b ZDP),
 *   - provozní dotace (691) předmětem daně není (§ 18a odst. 1 písm. b) ZDP),
 *   - úroky (644) předmětem daně jsou.
 * U ostatních výnosů a nákladů hlavní činnosti rozhoduje až roční test činnosti, návrh proto nemají a zvolí je účetní.
 */
final class NonprofitTaxRegimeSuggestion
{
    private const MAIN = ['682' => 'exempt', '684' => 'exempt', '691' => 'out_of_scope', '644' => 'subject'];

    /** @return 'subject'|'exempt'|'out_of_scope'|null null = bez návrhu */
    public static function forLine(?string $activity, string $accountCode): ?string
    {
        if ($activity === 'economic') return 'subject';
        if ($activity !== 'main') return null;
        return self::MAIN[substr($accountCode, 0, 3)] ?? null;
    }
}
