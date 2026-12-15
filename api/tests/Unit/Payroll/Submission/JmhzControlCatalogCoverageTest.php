<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlPassability;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlEvaluator;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Generovaná pojistka pokrytí katalogu kontrol ČSSZ (převod xlsx v
 * `resources/payroll/jmhz/dictionary-*` /control-manifest.json).
 *
 * 1. Každá kontrola katalogu má právě jedno vědomé rozhodnutí: vykonávací
 *    implementaci, lokální neověřitelnost s důvodem, nebo výjimku „mimo
 *    profil" s důvodem a seznamem atributů, které ji vrací do hry.
 * 2. Výjimka „mimo profil" smí stát jen na atributech, které serializér
 *    neumí vypsat. Kontroly 278 a 292 byly vedené jako mimo profil, přestože
 *    serializér slevu na manžela s dětmi vypisoval; únorové hlášení s takovou
 *    slevou pak skončilo mezerou v pokrytí. Pojistka to pozná z cesty XSD
 *    v datovém slovníku: když serializér obsahuje všechny elementy cesty
 *    atributu, výjimka neplatí.
 */
final class JmhzControlCatalogCoverageTest extends TestCase
{
    private const DICTIONARY = [
        '2026' => 'dictionary-1.4.1.6',
        '2027' => 'dictionary-1.5.0.3',
    ];

    private const SERIALIZERS = [
        '2026' => 'JmhzScenario1XmlSerializer.php',
        '2027' => 'Xml2027/JmhzScenario1Xml2027Serializer.php',
    ];

    /** @return iterable<string, array{JmhzSpecVersion}> */
    public static function versions(): iterable
    {
        yield '2026' => [JmhzSpecVersion::V2026];
        yield '2027' => [JmhzSpecVersion::V2027];
    }

    #[DataProvider('versions')]
    public function testEveryCatalogControlHasAnExplicitDisposition(JmhzSpecVersion $version): void
    {
        $catalog = JmhzControlSourceCatalog::loadFor($version);
        $evaluator = $this->evaluator($version);
        $implemented = array_flip($evaluator->implementedControlIds());
        $notEvaluable = $evaluator->notEvaluableControlIds();
        $outOfProfile = $evaluator->outOfProfileControls();

        $missing = [];
        foreach ($catalog->definitions() as $id => $definition) {
            $dispositions = (int) isset($implemented[$id])
                + (int) isset($notEvaluable[$id])
                + (int) (isset($outOfProfile[$id]) && !isset($implemented[$id]));
            if ($dispositions === 0) {
                $missing[] = $id . ($definition->remotePassability === JmhzControlPassability::Blocking
                    ? ' (nepropustná)'
                    : '');
            }
        }
        self::assertSame(
            [],
            $missing,
            "Kontroly katalogu {$version->value} bez implementace i bez odůvodněné výjimky.",
        );

        foreach ($notEvaluable as $id => $reason) {
            self::assertGreaterThan(30, mb_strlen($reason), "Kontrola {$id}: důvod neověřitelnosti chybí.");
        }
        foreach ($outOfProfile as $id => $rule) {
            self::assertNotSame('', $rule['reason'], "Kontrola {$id}: důvod výjimky chybí.");
            self::assertNotSame(
                [],
                array_merge($rule['absent'], $rule['not_type']),
                "Kontrola {$id}: výjimka mimo profil musí říct, kdy přestává platit.",
            );
        }
    }

    #[DataProvider('versions')]
    public function testOutOfProfileControlsRestOnAttributesTheSerializerCannotEmit(JmhzSpecVersion $version): void
    {
        $evaluator = $this->evaluator($version);
        $implemented = array_flip($evaluator->implementedControlIds());
        $paths = $this->xsdPaths($version);
        $source = (string) file_get_contents(
            dirname(__DIR__, 4) . '/src/Service/Payroll/Submission/Jmhz/'
                . self::SERIALIZERS[$version->value],
        );

        $emittable = [];
        foreach ($evaluator->outOfProfileControls() as $id => $rule) {
            if (isset($implemented[$id])) {
                continue;
            }
            foreach ($rule['absent'] as $attributeId) {
                $path = $paths[$attributeId] ?? null;
                self::assertNotNull($path, "Atribut {$attributeId} nemá ve slovníku cestu XSD.");
                $segments = explode('.', $path);
                $present = array_filter(
                    $segments,
                    static fn (string $segment): bool => preg_match(
                        '/[\'"](?:\w+:)?' . preg_quote($segment, '/') . '[\'"]/',
                        $source,
                    ) === 1,
                );
                if (count($present) === count($segments)) {
                    $emittable[] = "{$id}: {$attributeId} ({$path})";
                }
            }
        }

        self::assertSame(
            [],
            $emittable,
            'Výjimka „mimo profil" stojí na atributu, který serializér vypisuje;'
                . ' kontrola potřebuje implementaci.',
        );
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

    /** @return array<string, string> */
    private function xsdPaths(JmhzSpecVersion $version): array
    {
        $file = dirname(__DIR__, 4) . '/resources/payroll/jmhz/'
            . self::DICTIONARY[$version->value] . '/manifest.json';
        $manifest = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $paths = [];
        foreach ($manifest['payload']['dictionary_attributes'] as $row) {
            $mapping = $row['xsd_mapping'] ?? null;
            if (is_string($mapping) && preg_match('/^([\w.]+)/', $mapping, $match) === 1) {
                $paths[(string) $row['attribute_id']] = $match[1];
            }
        }

        return $paths;
    }
}
