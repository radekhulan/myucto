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
        $titles = NonprofitTaxTitleSuggestion::titles('svj', 'svj');
        self::assertSame('gift', NonprofitTaxTitleSuggestion::forBranch('revenue', '682', $titles));
        foreach (['fund_release', 'svj_owner', 'expense', 'expense:zero', 'receipt', 'fund_decrease', 'unknown', null] as $branch) {
            self::assertNull(NonprofitTaxTitleSuggestion::forBranch($branch, '682', $titles), (string) $branch);
        }
    }

    /**
     * Navrhne se jen titul, který schéma postavení nabízí (pravidla i ruční metoda). SVJ nemá členský příspěvek: příspěvek
     * vlastníka na správu domu není předmětem daně a titul by ho zdanil. Ruční koncept bez doloženého druhu organizace také ne.
     */
    public function testSuggestionFollowsThePosture(): void
    {
        $postures = [];
        foreach (NonprofitTaxRules::PROFILES as $profile) $postures[] = [$profile, false, $profile];
        foreach ([...NonprofitTaxRules::PROFILES, 'documented'] as $asserted) $postures[] = ['documented', true, $asserted];
        foreach ($postures as [$profile, $manual, $asserted]) {
            $offered = NonprofitTaxDecisionSchema::forPosture($profile, $manual, $asserted)['revenue']['titles'];
            $titles = NonprofitTaxTitleSuggestion::titles($profile, $asserted);
            self::assertSame([], array_diff($titles, $offered));
            foreach (['682' => 'gift', '684' => in_array($asserted, ['svj', 'documented'], true) ? null : 'membership', '691' => 'public_operating_grant'] as $code => $title) {
                self::assertSame($title, NonprofitTaxTitleSuggestion::forBranch('revenue', (string) $code, $titles), "{$profile}/{$asserted}: {$code}");
            }
        }
    }

    /** Titul mimo nabídku postavení ani koncept bez postavení (žádné tituly) návrh nedostane. */
    public function testTitleOutsideThePostureIsNotSuggested(): void
    {
        self::assertNull(NonprofitTaxTitleSuggestion::forBranch('revenue', '682', ['membership']));
        self::assertSame('membership', NonprofitTaxTitleSuggestion::forBranch('revenue', '684', ['membership']));
        self::assertNull(NonprofitTaxTitleSuggestion::forBranch('revenue', '684', []));
    }
}
