<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hrubý úrok a sražená daň se dokládají za řádek podkladu: čistý úrok v jedné částce, nebo hrubý úrok a daň na
 * samostatných řádcích (#402). Syntetické částky: hrubý úrok 100 Kč, srážka 19 Kč.
 */
final class NonprofitInterestWithholdingRowsTest extends TestCase
{
    /** Způsob účtování => řádky [částka, hrubý úrok, sražená daň] v haléřích. */
    private const array BOOKINGS = [
        'čistý úrok v jedné částce' => [[8100, 10000, 1900]],
        'daň na zvláštním řádku' => [[10000, 10000, 0], [-1900, 0, 1900]],
        'daň mimo podklad (591)' => [[10000, 10000, 0]],
        'storno úroku i daně' => [[10000, 10000, 0], [-1900, 0, 1900], [-10000, -10000, 0], [1900, 0, -1900]],
        'srážka zaokrouhlená na nulu' => [[4, 4, 0]],
    ];

    public static function bookings(): iterable
    {
        foreach (['narrow_vpp', 'svj'] as $profile) foreach (self::BOOKINGS as $name => $rows) yield $profile . ': ' . $name => [$profile, $rows];
    }

    /** Konečná srážka se ze základu vyloučí celá bez ohledu na způsob účtování: ř. 120 = ř. 10. */
    #[DataProvider('bookings')]
    public function testEveryBookingLeavesTheTaxBaseUntouched(string $profile, array $rows): void
    {
        $out = $this->calculate($profile, $rows);
        $total = array_sum(array_column($rows, 0));
        self::assertSame([$total, $total, 0], [$out['accounting_result_cents'], $out['excluded_revenue_cents'], $out['assessed_result_cents']]);
        $lines = (new NonprofitDppoClassificationBridge())->build($out)['line_cents'];
        self::assertSame([$total, $total], [$lines[10], $lines[120]]);
    }

    public static function contradictions(): iterable
    {
        yield 'čistý úrok nesedí' => [8100, 10000, 1800, 'facts.gross_interest_cents'];
        yield 'daň zapsaná jako záporný hrubý úrok a kladná daň' => [-1900, -1900, 1900, 'facts.gross_interest_cents'];
        yield 'daň vyšší než hrubý úrok' => [-900, 1000, 1900, 'facts.withholding_cents'];
        yield 'záporná daň u kladného úroku' => [11900, 10000, -1900, 'facts.withholding_cents'];
        yield 'kladná daň u záporného úroku' => [-11900, -10000, 1900, 'facts.withholding_cents'];
        yield 'nulový úrok i daň u nenulového řádku' => [-1900, 0, 0, 'facts.gross_interest_cents'];
        yield 'chybí sražená daň' => [10000, 10000, null, 'facts.gross_interest_cents'];
        yield 'chybí hrubý úrok' => [-1900, null, 1900, 'facts.gross_interest_cents'];
    }

    #[DataProvider('contradictions')]
    public function testContradictoryAmountsStayRefusedAtTheirField(int $amount, ?int $gross, ?int $withheld, string $field): void
    {
        foreach (['revenue', 'manual', 'release'] as $path) {
            try {
                $this->classify($path, $amount, $gross, $withheld);
                self::fail($path . ': rozporné částky musí být odmítnuté.');
            } catch (NonprofitTaxAssessmentException $e) {
                self::assertSame(['nonprofit_tax_facts_incomplete', $field], [$e->errorCode, $e->field], $path . ': ' . $e->getMessage());
            }
        }
    }

    /** Ruční metoda a ruční zúčtování fondu s konečnou srážkou mají stejné pravidlo jako bankovní úrok. */
    public function testManualMethodAndFundReleaseAcceptSeparateRows(): void
    {
        foreach (['revenue', 'manual', 'release'] as $path) {
            foreach ([[8100, 10000, 1900], [10000, 10000, 0], [-1900, 0, 1900], [1900, 0, -1900]] as [$amount, $gross, $withheld]) {
                self::assertSame(['subject', 'final_withholding', 0], [($row = $this->classify($path, $amount, $gross, $withheld))['classification']['regime'],
                    $row['classification']['method'], $row['deductible_cents']], $path . ' ' . $amount);
            }
        }
    }

    /**
     * Uvolněné pravidlo nemění výsledek rozhodnutí, která prošla dřív: otisk je spočtený kódem před změnou, verze pravidel
     * zůstává. Potvrzené revize i koncepty proto platí dál.
     */
    public function testEarlierDecisionsKeepTheirResultAndRulesVersion(): void
    {
        self::assertSame('cz-nonprofit-assessment-2024-2026-v2', NonprofitTaxRules::VERSION);
        $out = ['narrow_vpp' => $this->calculate('narrow_vpp', [[8100, 10000, 1900], [10000, 10000, 0], [-1900, -1900, 0]]),
            'svj' => $this->calculate('svj', [[8100, 10000, 1900], [-8100, -10000, -1900]])];
        self::assertSame('6c2888dd144a9ade00a70391c418eafb6b5c9e8d595afb4aa2ac2e7613f55dfc', hash('sha256', json_encode($out, JSON_THROW_ON_ERROR)));
    }

    private function classify(string $path, int $amount, ?int $gross, ?int $withheld): array
    {
        $facts = array_filter(['gross_interest_cents' => $gross, 'withholding_cents' => $withheld], static fn (?int $value): bool => $value !== null);
        $source = ['id' => 'line:1', 'line_id' => 1, 'kind' => 'revenue', 'amount_cents' => $amount];
        if ($path === 'revenue') {
            return J6AuthoritativeCalculator::classifyDecision($source, ['title' => 'bank_interest', 'evidence' => 'Syntetický výpis',
                'facts' => ['domestic_bank_account' => true, 'foundation_endowment' => false] + $facts], 'narrow_vpp', false, 'narrow_vpp');
        }
        $decision = ['title' => 'other_taxable', 'evidence' => 'Syntetický výpis', 'legal_basis' => 'Syntetický právní základ',
            'final_regime' => 'subject', 'final_method' => 'final_withholding', 'facts' => $facts];
        if ($path === 'release') {
            $source['fund_release'] = ['mode' => 'manual'];
            $decision['facts']['receipt'] = ['line_id' => 7];
        }
        return J6AuthoritativeCalculator::classifyDecision($source, $decision, 'documented', true, 'narrow_vpp');
    }

    private function calculate(string $profile, array $rows): array
    {
        $sources = $decisions = [];
        foreach ($rows as $index => [$amount, $gross, $withheld]) {
            $id = 'interest-' . $index;
            $sources[] = ['id' => $id, 'kind' => 'revenue', 'amount_cents' => $amount, 'activity' => 'main', 'activity_kind_id' => 1, 'tax_regime' => 'subject'];
            $decisions[$id] = ['title' => 'bank_interest', 'evidence' => 'Syntetický výpis', 'facts' => ['domestic_bank_account' => true,
                'gross_interest_cents' => $gross, 'withholding_cents' => $withheld] + ($profile === 'narrow_vpp' ? ['foundation_endowment' => false] : [])];
        }
        return J6CalculatorFactory::legacy()->calculate(['period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], 'sources' => $sources],
            ['profile' => ['kind' => $profile, 'evidence' => 'Syntetické stanovy'], 'activities' => [1 => ['evidence' => 'Syntetická činnost']],
                'decisions' => $decisions, 'funding' => []]);
    }
}
