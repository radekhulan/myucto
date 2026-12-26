<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;

/**
 * Návrh právního titulu nerozhodnutého výnosu podle účtu (#402): jediné mapování účtu na titul. Předvyplní výběr v editoru
 * řádku a skupiny; platí až po uložení účetním a výpočet, otisky ani uložené rozhodnutí o něm nevědí.
 *
 * Opora je obsah položek výnosů ve vyhlášce č. 504/2002 Sb., § 27: přijaté příspěvky (dary) a členské příspěvky (odst. 2),
 * provozní dotace (odst. 1). Navrhuje se jen titul, ne skutečnosti ani osvobození (§ 18a, § 19 odst. 1 písm. a) a § 19b ZDP):
 * na účtu darů může být i příspěvek z veřejného rozpočtu a členský příspěvek nemusí být osvobozený.
 *
 * Úroky (644) návrh záměrně nemají: výnosové úroky podle § 27 odst. 3 písm. c) jsou od bank i od jiných dlužníků, takže
 * titul bankovního úroku by u úroku ze zápůjčky sváděl k chybě.
 */
final class NonprofitTaxTitleSuggestion
{
    /** Titul podle účtu nebo jeho analytiky; null = bez návrhu. Mapování platí jen pro rámec 504. */
    public static function forAccount(string $framework, ?string $accountCode): ?string
    {
        if ($framework !== AccountingFrameworkService::CZ_504 || $accountCode === null) return null;
        $titles = ['682' => 'gift', '691' => 'public_operating_grant',
            (new AccountingRoleProfile($framework))->account('nonprofit.membership_revenue') => 'membership'];
        foreach ($titles as $account => $title) if (str_starts_with($accountCode, (string) $account)) return $title;
        return null;
    }

    /**
     * Výnosové tituly, které jde v postavení konceptu (J6DraftRestorePlanner::posture) navrhnout: ty, které připouštějí pravidla
     * ({@see NonprofitTaxRules::decisionTitles()}). SVJ nemá navržený členský příspěvek: § 19 odst. 1 písm. a) ZDP ho mezi
     * příjemci neuvádí a příspěvek vlastníka na správu domu na účtu 684 není předmětem daně (§ 18 odst. 2 písm. f)), titul
     * členského příspěvku by ho zdanil. Totéž platí pro ruční koncept bez doloženého druhu organizace (`documented`): SVJ být může.
     *
     * @return list<string>
     */
    public static function titles(string $profile, string $asserted): array
    {
        return array_values(array_diff(NonprofitTaxRules::decisionTitles($profile, $asserted)['revenue'], in_array($asserted, ['svj', 'documented'], true) ? ['membership'] : []));
    }

    /**
     * Návrh pro větev pravidel ({@see NonprofitTaxRules::decisionBranch()}), jen titul z `$titles` ({@see titles()}). Zúčtování
     * fondu, platba SVJ, přijetí, úbytek fondu a náklad návrh nemají. Podklad J6 vzniká jen pro období celé v rámci 504
     * (NonprofitTaxSnapshotBatchReader jiný odmítne).
     *
     * @param list<string> $titles
     */
    public static function forBranch(?string $branch, ?string $accountCode, array $titles): ?string
    {
        if ($branch !== 'revenue') return null;
        $title = self::forAccount(AccountingFrameworkService::CZ_504, $accountCode);
        return in_array($title, $titles, true) ? $title : null;
    }
}
