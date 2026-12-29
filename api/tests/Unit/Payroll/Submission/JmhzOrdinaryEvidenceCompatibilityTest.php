<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzOrdinaryEvidenceCompatibility;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenarioRequirementSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecPackageCatalog;
use PHPUnit\Framework\TestCase;

final class JmhzOrdinaryEvidenceCompatibilityTest extends TestCase
{
    private const PREVIOUS = [
        '1.4.2.8' => [
            'package_key' => 'jmhz-xsd-1.4.3.4_dictionary-1.4.1.6_controls-source-1.4.2.8_manifest-v1',
            'spec_manifest_sha256' => '429e3de56e37442f35fdf8a79aab4bdff49a99beb8b3ac06afa8306312c1d205',
            'scenario_catalog_key' => 'jmhz-scenario-requirements-1.4.0.2-source-v1',
            'scenario_manifest_sha256' => 'bb43e8621c713729d534c026379c87e761711c53c42ce7e97377b68b0868b4e0',
            'control_catalog_key' => 'jmhz-controls-1.4.2.8-source-v4',
            'control_manifest_sha256' => '83ec6a985cf1c6d6e2429657d4ba6d12b09bfb849a32b504fff882383fb03800',
        ],
        '1.4.2.9' => [
            'package_key' => 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.9_manifest-v1',
            'spec_manifest_sha256' => '3d8b45317198db8d21d1eda6aed304ad70bdf8448bc4a118d7092c7bd5a05fe3',
            'scenario_catalog_key' => 'jmhz-scenario-requirements-1.4.0.2-source-v1',
            'scenario_manifest_sha256' => '31d8b0f859ab0ac197e08d08b0b7d9c4814b8bba62a5ef3c287e7122978aa0e1',
            'control_catalog_key' => 'jmhz-controls-1.4.2.9-source-v4',
            'control_manifest_sha256' => '65ccaa12d3ac0485f5b901f91b8a7a4398486aadafc3b33fe6a79bd30a76c2e7',
        ],
        '1.4.2.10' => [
            'package_key' => 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.10_manifest-v1',
            'spec_manifest_sha256' => 'de478274906eac47d5d51c3a5837a8278ade1fa0dba3fc5dcde6c86d5d05113d',
            'scenario_catalog_key' => 'jmhz-scenario-requirements-1.4.0.2-source-v1',
            'scenario_manifest_sha256' => 'e73c6e96bafe3b2c36ebfc96f299d64e83df2b1deeb0910df42ca7299c452aa7',
            'control_catalog_key' => 'jmhz-controls-1.4.2.10-source-v4',
            'control_manifest_sha256' => '565bfb145efd1e7c0893e81c26b3d865c486929dc44cef72620340b663b4e493',
        ],
        '1.4.2.11' => [
            'package_key' => 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.11_manifest-v1',
            'spec_manifest_sha256' => '39bb516b4fff204c44f0b8a6b9e0ec40601ef73af79460bdf937777e046c00d8',
            'scenario_catalog_key' => 'jmhz-scenario-requirements-1.4.0.2-source-v1',
            'scenario_manifest_sha256' => 'fb631105f714f9d4ba757259d58a83e04096f07df5371511a8872afb3b75ed85',
            'control_catalog_key' => 'jmhz-controls-1.4.2.11-source-v4',
            'control_manifest_sha256' => '05e26c2722a72c989282ed72939faa3cedc02789239b0a798f4ecd33b4dca195',
        ],
        '1.4.2.12' => [
            'package_key' => 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.12_manifest-v1',
            'spec_manifest_sha256' => '2d73a43d98d8d6954fbaa54e718eaddc8578dba9a698911895c0f9886e8e4350',
            'scenario_catalog_key' => 'jmhz-scenario-requirements-1.4.0.2-source-v1',
            'scenario_manifest_sha256' => '72d5344dc5a7dd979bf3ae80a22c9a5a4961632e0ff15cae331adc8f452308ad',
            'control_catalog_key' => 'jmhz-controls-1.4.2.12-source-v4',
            'control_manifest_sha256' => '6c3344178915ce1f19ce2b8c8ac9da549d5b494834038a1580084107372466d3',
        ],
    ];

    public static function previousSpecifications(): iterable
    {
        foreach (self::PREVIOUS as $version => $previous) {
            yield $version => [$previous];
        }
    }

    public function testCurrentSpecificationRemainsAccepted(): void
    {
        self::assertTrue(JmhzOrdinaryEvidenceCompatibility::acceptsSpecification(self::current()));
    }

    public function testAuditedPreviousSpecificationsRemainApplicableWithoutMutation(): void
    {
        foreach (self::PREVIOUS as $version => $previous) {
            $spec = $previous + ['attribute_requirement_row_sha256' => ['10546' => str_repeat('a', 64)]];
            $before = $spec;
            self::assertTrue(JmhzOrdinaryEvidenceCompatibility::acceptsSpecification($spec), $version);
            self::assertSame($before, $spec);
        }
    }

    public function testEveryIdentifierMustMatchAnEntireKnownSpecification(): void
    {
        foreach ([...array_values(self::PREVIOUS), self::current()] as $valid) {
            foreach (array_keys($valid) as $field) {
                $modified = $valid;
                $modified[$field] .= '-changed';
                self::assertFalse(JmhzOrdinaryEvidenceCompatibility::acceptsSpecification($modified), $field);
                unset($modified[$field]);
                self::assertFalse(JmhzOrdinaryEvidenceCompatibility::acceptsSpecification($modified), $field);
                $modified[$field] = null;
                self::assertFalse(JmhzOrdinaryEvidenceCompatibility::acceptsSpecification($modified), $field);
            }
        }
    }

    public function testMixedManifestGenerationsAreRejected(): void
    {
        foreach (self::PREVIOUS as $previous) {
            foreach (self::current() as $field => $value) {
                if ($value === $previous[$field]) {
                    continue;
                }
                $mixed = $previous;
                $mixed[$field] = $value;
                self::assertFalse(JmhzOrdinaryEvidenceCompatibility::acceptsSpecification($mixed), $field);
            }
        }
    }

    private static function current(): array
    {
        return [
            'package_key' => JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY,
            'spec_manifest_sha256' => JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
            'scenario_catalog_key' => JmhzScenarioRequirementSourceCatalog::CATALOG_KEY,
            'scenario_manifest_sha256' => JmhzScenarioRequirementSourceCatalog::MANIFEST_SHA256,
            'control_catalog_key' => JmhzControlSourceCatalog::CATALOG_KEY,
            'control_manifest_sha256' => JmhzControlSourceCatalog::MANIFEST_SHA256,
        ];
    }
}
