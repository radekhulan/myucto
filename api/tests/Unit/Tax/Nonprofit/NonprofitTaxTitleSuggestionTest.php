<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionSchema;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxTitleSuggestion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Návrh právního titulu podle účtu (#402): mapování, rámec, větve pravidel a postavení konceptu. */
final class NonprofitTaxTitleSuggestionTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function accounts(): iterable
    {
        foreach (['682' => 'gift', '682100' => 'gift', '682.100' => 'gift', '691' => 'public_operating_grant', '691.200' => 'public_operating_grant',
            '684' => 'membership', '684300' => 'membership', '684.300' => 'membership'] as $code => $title) yield 'účet ' . $code => [(string) $code, $title];
        // 681 = příspěvky mezi organizačními složkami, 644 = úroky od bank i jiných dlužníků, 648 = zúčtování fondů.
        foreach (['602', '604', '641', '644', '644.100', '648', '649', '654', '681', '501', '911', '268.200', ''] as $code) yield 'účet ' . $code => [$code, null];
    }

    #[DataProvider('accounts')]
    public function testTitleFollowsTheAccountOnlyInFramework504(string $code, ?string $title): void
    {
        self::assertSame($title, NonprofitTaxTitleSuggestion::forAccount('cz_504', $code));
        self::assertNull(NonprofitTaxTitleSuggestion::forAccount('cz_500', $code));
    }

    public function testRowWithoutAccountHasNoSuggestion(): void
    {
        self::assertNull(NonprofitTaxTitleSuggestion::forAccount('cz_504', null));
    }

    public function testOnlyThePlainRevenueBranchGetsASuggestion(): void
    {
        $titles = NonprofitTaxRules::decisionTitles('svj', 'svj');
        self::assertSame('gift', NonprofitTaxTitleSuggestion::forBranch('revenue', '682', $titles));
        foreach (['fund_release', 'svj_owner', 'expense', 'expense:zero', 'receipt', 'fund_decrease', 'unknown', null] as $branch) {
            self::assertNull(NonprofitTaxTitleSuggestion::forBranch($branch, '682', $titles), (string) $branch);
        }
    }

    /** Navrhne se jen titul, který schéma daného postavení nabízí: pravidla i ruční metoda. */
    public function testSuggestionIsAlwaysOfferedByTheSchemaOfThePosture(): void
    {
        $postures = [];
        foreach (NonprofitTaxRules::PROFILES as $profile) $postures[] = [$profile, false, $profile];
        foreach ([...NonprofitTaxRules::PROFILES, 'documented'] as $asserted) $postures[] = ['documented', true, $asserted];
        foreach ($postures as [$profile, $manual, $asserted]) {
            $offered = NonprofitTaxDecisionSchema::forPosture($profile, $manual, $asserted)['revenue']['titles'];
            $titles = NonprofitTaxRules::decisionTitles($profile, $asserted);
            foreach (['682' => 'gift', '684' => 'membership', '691' => 'public_operating_grant'] as $code => $title) {
                self::assertSame(in_array($title, $offered, true) ? $title : null,
                    NonprofitTaxTitleSuggestion::forBranch('revenue', (string) $code, $titles), "{$profile}/{$asserted}: {$code}");
            }
        }
    }

    /** Postavení, které titul nemá, nebo koncept bez postavení (žádné tituly) návrh nedostane. */
    public function testTitleOutsideThePostureIsNotSuggested(): void
    {
        $titles = NonprofitTaxRules::decisionTitles('narrow_vpp', 'narrow_vpp');
        $titles['revenue'] = array_values(array_diff($titles['revenue'], ['gift']));
        self::assertNull(NonprofitTaxTitleSuggestion::forBranch('revenue', '682', $titles));
        self::assertSame('membership', NonprofitTaxTitleSuggestion::forBranch('revenue', '684', $titles));
        self::assertNull(NonprofitTaxTitleSuggestion::forBranch('revenue', '684', []));
    }
}
