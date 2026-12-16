<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlContext;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlFinding;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlOutcome;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1XmlValidator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Tests\Support\JmhzControlValidatorFactory;
use MyInvoice\Tests\Support\JmhzRejects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JmhzEmployeeInsuranceTotalsTest extends TestCase
{
    #[DataProvider('totals')]
    #[JmhzRejects([168, 170, 270])]
    #[JmhzRejects([168, 170, 270], JmhzSpecVersion::V2027)]
    public function testRoundingToleranceCannotReduceTheStatutoryMinimum(
        JmhzSpecVersion $version,
        int $controlId,
        int $base,
        int $amount,
        JmhzControlOutcome $outcome,
    ): void {
        $pvpoj = JmhzXmlSample::defaultPvpoj();
        if ($controlId === 168) {
            $pvpoj = str_replace(
                ['>1000</pvpoj:zakladZamestnavateleA>', '>71</pvpoj:pojistneZamestnance>'],
                [">{$base}</pvpoj:zakladZamestnavateleA>", ">{$amount}</pvpoj:pojistneZamestnance>"],
                $pvpoj,
            );
        } else {
            $tag = $controlId === 170 ? 'slevyZamestnancu' : 'slevyZamestnancuOvoZel';
            $count = $base === 0 ? 0 : 1;
            $pvpoj = str_replace(
                '<pvpoj:pojistneUhrada>',
                "<pvpoj:{$tag}><pvpoj:pocetZamestnancu>{$count}</pvpoj:pocetZamestnancu>"
                    . "<pvpoj:uhrnVymerovacichZakladu>{$base}</pvpoj:uhrnVymerovacichZakladu>"
                    . "<pvpoj:pojistneSleva>{$amount}</pvpoj:pojistneSleva></pvpoj:{$tag}><pvpoj:pojistneUhrada>",
                $pvpoj,
            );
        }
        $xml = $version === JmhzSpecVersion::V2027
            ? JmhzXmlSample2027::document(
                JmhzXmlSample2027::form(JmhzXmlSample2027::bezPriznaku()),
                pvpoj: "<pvpoj:PVPOJ>{$pvpoj}</pvpoj:PVPOJ>",
            )
            : str_replace('<typPodani>R</typPodani>', '<typPodani>O</typPodani>', JmhzXmlSample::document(
                JmhzXmlSample::form('1000000001', '2000000000000000000001'),
                formCount: 1,
                pvpoj: $pvpoj,
            ));

        (new JmhzScenario1XmlValidator())->validateImportedReport($xml);
        $report = JmhzControlValidatorFactory::create(CzechPayrollRulesets::provider(), version: $version)
            ->validate($xml, new JmhzControlContext('2027-05-10', schemaValidated: true));

        $findings = array_values(array_filter(
            $report->findings,
            static fn (JmhzControlFinding $finding): bool => $finding->controlId === $controlId,
        ));
        self::assertCount(1, $findings);
        self::assertSame($outcome, $findings[0]->outcome);
    }

    public static function totals(): iterable
    {
        foreach (JmhzSpecVersion::cases() as $version) {
            foreach ([168 => [71, 14343], 170 => [65, 13131], 270 => [71, 14343]] as $controlId => [$exact, $relativeLimit]) {
                $case = "{$version->value} / {$controlId}";
                yield "{$case} - o korunu málo" => [$version, $controlId, 1000, $exact - 1, JmhzControlOutcome::Failed];
                yield "{$case} - nula z kladného základu" => [$version, $controlId, 1000, 0, JmhzControlOutcome::Failed];
                yield "{$case} - nuly" => [$version, $controlId, 0, 0, JmhzControlOutcome::Passed];
                yield "{$case} - částka bez základu" => [$version, $controlId, 0, 1, JmhzControlOutcome::Failed];
                yield "{$case} - přesná zákonná sazba" => [$version, $controlId, 1000, $exact, JmhzControlOutcome::Passed];
                yield "{$case} - výpočet před zaokrouhlením" => [$version, $controlId, 1001, $exact, JmhzControlOutcome::Failed];
                yield "{$case} - řádné zaokrouhlení" => [$version, $controlId, 1001, $exact + 1, JmhzControlOutcome::Passed];
                yield "{$case} - do 100 Kč" => [$version, $controlId, 1000, $exact + 100, JmhzControlOutcome::Passed];
                yield "{$case} - nad 100 Kč a 1 %" => [$version, $controlId, 1000, $exact + 101, JmhzControlOutcome::Failed];
                yield "{$case} - nad 100 Kč a do 1 %" => [$version, $controlId, 200000, $relativeLimit, JmhzControlOutcome::Passed];
                yield "{$case} - hranice nad 1 %" => [$version, $controlId, 200000, $relativeLimit + 1, JmhzControlOutcome::Failed];
            }
        }
    }
}
