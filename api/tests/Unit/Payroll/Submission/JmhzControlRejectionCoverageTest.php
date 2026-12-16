<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzAttributeProjection;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlContext;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlOutcome;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlPassability;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlEvaluator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlValidator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Tests\Support\JmhzRejects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Generovaná pojistka negativních testů: každá implementovaná nepropustná
 * kontrola katalogu ČSSZ má aspoň jeden test „musí neprojít", označený
 * atributem {@see JmhzRejects} s číslem kontroly.
 *
 * Kladný průchod vzorkem nic nedokazuje: kontrola, která podmínku vůbec
 * nečte, projde také. Kontrola 162 (DIS 20162) prošla lokálně jen proto,
 * že žádný test nezkoušel podání, které by ji porušilo.
 *
 * Kontroly bez negativního testu jsou ve vědomém seznamu dluhu s počtem.
 * Seznam smí jen klesat: kontrola, která test dostala, se z něj musí
 * odebrat, a nová implementace bez testu pojistku shodí.
 */
final class JmhzControlRejectionCoverageTest extends TestCase
{
    /**
     * TODO: negativní test zatím chybí. Počet je zafixovaný v
     * {@see self::testDebtListOnlyShrinks()}.
     *
     * @var array<string, array<int, string>>
     */
    private const WITHOUT_REJECTION_TEST = [
        '2026' => [],
        '2027' => [],
    ];

    /**
     * Implementované kontroly, které lokálně z principu nikdy neselžou:
     * výsledek vrací jen jiný zdroj pravdy. Nejde o dluh, ale tvrzení se
     * ověřuje v {@see self::testControlsDecidedElsewhereNeverFailLocally()}.
     *
     * @var array<int, string>
     */
    private const DECIDED_ELSEWHERE = [
        61 => 'Validace proti XSD; evaluátor jen přebírá výsledek volajícího (passed/unverifiable).',
        62 => 'Validace proti XSD; evaluátor jen přebírá výsledek volajícího (passed/unverifiable).',
        336 => 'Ověření proti registru pracovněprávních vztahů ČSSZ; lokálně vždy not_evaluable.',
        337 => 'Ověření proti registru pracovněprávních vztahů ČSSZ; lokálně vždy not_evaluable.',
        339 => 'Ověření proti registru pracovněprávních vztahů ČSSZ; lokálně vždy not_evaluable.',
    ];

    /** @return iterable<string, array{JmhzSpecVersion}> */
    public static function versions(): iterable
    {
        yield '2026' => [JmhzSpecVersion::V2026];
        yield '2027' => [JmhzSpecVersion::V2027];
    }

    #[DataProvider('versions')]
    public function testEveryImplementedBlockingControlHasARejectionTest(JmhzSpecVersion $version): void
    {
        $required = $this->requiredControls($version);
        $covered = $this->coveredControls($version);
        $debt = self::WITHOUT_REJECTION_TEST[$version->value];

        $missing = array_values(array_diff(
            array_keys($required),
            array_keys($covered),
            array_keys($debt),
            array_keys(self::DECIDED_ELSEWHERE),
        ));
        self::assertSame(
            [],
            $missing,
            "Implementované nepropustné kontroly {$version->value} bez testu „musí neprojít"
                . ' (#[JmhzRejects]); doplňte test, ne výjimku.',
        );

        $settled = array_values(array_intersect(array_keys($debt), array_keys($covered)));
        self::assertSame([], $settled, "Kontroly {$version->value} už test mají; odeberte je ze seznamu dluhu.");

        $stale = array_values(array_diff(array_keys($debt), array_keys($required)));
        self::assertSame([], $stale, "Seznam dluhu {$version->value} vede kontroly, které nejsou implementované nepropustné.");
    }

    #[DataProvider('versions')]
    public function testMarkersNameImplementedControls(JmhzSpecVersion $version): void
    {
        $implemented = array_flip($this->evaluator($version)->implementedControlIds());
        $unknown = [];
        foreach ($this->markers() as [$test, $marker]) {
            if ($marker->version !== $version) {
                continue;
            }
            foreach ($marker->controlIds as $controlId) {
                if (!isset($implemented[$controlId])) {
                    $unknown[] = "{$test}: {$controlId}";
                }
            }
        }

        self::assertSame([], $unknown, "Označení #[JmhzRejects] {$version->value} míří na neimplementovanou kontrolu.");
    }

    #[DataProvider('versions')]
    public function testControlsDecidedElsewhereNeverFailLocally(JmhzSpecVersion $version): void
    {
        $required = $this->requiredControls($version);
        foreach (array_keys(self::DECIDED_ELSEWHERE) as $controlId) {
            self::assertArrayHasKey($controlId, $required, "Výjimka {$controlId} už není implementovaná nepropustná.");
        }

        if ($version === JmhzSpecVersion::V2026) {
            $documents = [JmhzXmlSample::minimal()];
            $evaluatedOn = '2026-08-14';
        } else {
            $documents = [JmhzXmlSample2027::document(JmhzXmlSample2027::form(JmhzXmlSample2027::bezPriznaku()))];
            foreach (['1', '2', '3', '6'] as $type) {
                $period = in_array($type, ['2', '3', '6'], true)
                    ? JmhzXmlSample2027::deferredPeriod(3, 2027, '1++', 31)
                    : JmhzXmlSample2027::deferredPeriod(null, null);
                $documents[] = JmhzXmlSample2027::document(
                    JmhzXmlSample2027::form(JmhzXmlSample2027::odlozenyPrijem($type, $period)),
                );
            }
            $evaluatedOn = '2027-05-10';
        }
        $validator = JmhzScenario1ControlValidator::create(CzechPayrollRulesets::provider(), null, $version);
        $seen = [];
        foreach ($documents as $xml) {
            foreach ([true, false] as $schemaValidated) {
                $report = $validator->validate($xml, new JmhzControlContext($evaluatedOn, schemaValidated: $schemaValidated));
                foreach ($report->findings as $finding) {
                    if (isset(self::DECIDED_ELSEWHERE[$finding->controlId])) {
                        self::assertNotSame(JmhzControlOutcome::Failed, $finding->outcome, "Kontrola {$finding->controlId}.");
                        $seen[$finding->controlId][$finding->outcome->value] = true;
                    }
                }
            }
        }
        foreach ([61, 62] as $controlId) {
            self::assertArrayHasKey('unverifiable', $seen[$controlId] ?? [], "Kontrola {$controlId}.");
        }
        if ($version === JmhzSpecVersion::V2027) {
            foreach ([336, 337, 339] as $controlId) {
                self::assertArrayHasKey('not_evaluable', $seen[$controlId] ?? [], "Kontrola {$controlId}.");
            }
        }
    }

    public function testDebtListOnlyShrinks(): void
    {
        self::assertSame(
            ['2026' => 0, '2027' => 0],
            array_map(count(...), self::WITHOUT_REJECTION_TEST),
            'Počet kontrol bez negativního testu se smí jen snižovat.',
        );
        foreach (self::WITHOUT_REJECTION_TEST as $year => $controls) {
            foreach ($controls as $controlId => $reason) {
                self::assertStringStartsWith('TODO', $reason, "{$year}/{$controlId}");
            }
        }
    }

    /**
     * Implementované kontroly, jejichž selhání ČSSZ podání odmítne.
     *
     * @return array<int, true>
     */
    private function requiredControls(JmhzSpecVersion $version): array
    {
        $implemented = array_flip($this->evaluator($version)->implementedControlIds());
        $required = [];
        foreach (JmhzControlSourceCatalog::loadFor($version)->definitions() as $id => $definition) {
            if (isset($implemented[$id]) && $definition->remotePassability === JmhzControlPassability::Blocking) {
                $required[$id] = true;
            }
        }

        return $required;
    }

    /**
     * Kontroly s testem „musí neprojít" pro daný ročník. Test ročníku 2026
     * kryje i ročník 2027, pokud ten kontrolu vyhodnocuje stejnou
     * implementací.
     *
     * @return array<int, true>
     */
    private function coveredControls(JmhzSpecVersion $version): array
    {
        $own2027 = $version === JmhzSpecVersion::V2027 ? $this->ownImplementationsIn2027() : [];
        $covered = [];
        foreach ($this->markers() as [, $marker]) {
            foreach ($marker->controlIds as $controlId) {
                if ($marker->version === $version
                    || ($marker->version === JmhzSpecVersion::V2026 && !isset($own2027[$controlId]))
                ) {
                    $covered[$controlId] = true;
                }
            }
        }

        return $covered;
    }

    /**
     * Kontroly, které ročník 2027 vyhodnocuje vlastní implementací. Pozná se
     * to z odpovědi `evaluate2027()`: sdílená kontrola vrací `null`.
     *
     * @return array<int, true>
     */
    private function ownImplementationsIn2027(): array
    {
        $evaluator = $this->evaluator(JmhzSpecVersion::V2027);
        $method = new \ReflectionMethod($evaluator, 'evaluate2027');
        $projection = JmhzAttributeProjection::fromXml(
            JmhzXmlSample2027::document(JmhzXmlSample2027::bezPriznaku()),
            null,
            JmhzSpecVersion::V2027,
        );
        $own = [];
        foreach ($evaluator->implementedControlIds() as $controlId) {
            try {
                if ($method->invoke($evaluator, $controlId, $projection, new JmhzControlContext('2027-05-10')) !== null) {
                    $own[$controlId] = true;
                }
            } catch (\Throwable) {
                $own[$controlId] = true;
            }
        }
        self::assertNotSame([], $own);

        return $own;
    }

    /** @return list<array{string, JmhzRejects}> */
    private function markers(): array
    {
        static $markers = null;
        if ($markers !== null) {
            return $markers;
        }
        $markers = [];
        $root = dirname(__DIR__, 3);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/Unit', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, '#[JmhzRejects(')
                || preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1
                || preg_match('/^(?:final\s+|abstract\s+)*class\s+(\w+)/m', $source, $class) !== 1
            ) {
                continue;
            }
            $reflection = new \ReflectionClass($namespace[1] . '\\' . $class[1]);
            foreach ($reflection->getMethods() as $method) {
                foreach ($method->getAttributes(JmhzRejects::class) as $attribute) {
                    $markers[] = [$reflection->getShortName() . '::' . $method->getName(), $attribute->newInstance()];
                }
            }
        }
        self::assertNotSame([], $markers);

        return $markers;
    }

    private function evaluator(JmhzSpecVersion $version): JmhzScenario1ControlEvaluator
    {
        return new JmhzScenario1ControlEvaluator(
            JmhzControlSourceCatalog::loadFor($version)->parameters(),
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
            null,
            null,
            $version,
        );
    }
}
