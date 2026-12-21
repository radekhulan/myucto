<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Epo;

use MyInvoice\Service\Epo\EpoSchemaCatalog;
use PHPUnit\Framework\TestCase;

final class EpoSchemaCatalogTest extends TestCase
{
    public function testOfficialSchemasArePinnedSelfContainedAndLoadable(): void
    {
        $catalog = EpoSchemaCatalog::entries();
        $available = 0;
        foreach ($catalog as $code => $entry) {
            if (!$entry['file']) {
                self::assertContains($code, ['DPFPR6', 'DPPPR9', 'DSLPR2', 'DNEPR5']);
                continue;
            }
            $available++;
            $source = EpoSchemaCatalog::schema($code);
            self::assertDoesNotMatchRegularExpression('/<!DOCTYPE|<(?:\w+:)?(?:import|include|redefine)\b/i', $source);
            self::assertStringContainsString('name="' . $code . '"', $source);
            $result = EpoSchemaCatalog::check("<Pisemnost><$code neplatny_atribut=\"1\"/></Pisemnost>");
            self::assertSame('failed', $result['status'], $code);
            self::assertNotEmpty($result['errors'], $code);
            self::assertSame($entry['version'], $result['version']);
        }
        self::assertGreaterThanOrEqual(76, $available);
    }

    public function testMalformedAndUnrecognizedFilesDoNotPass(): void
    {
        foreach (['', '<Pisemnost>', '<DPPD10/>', '<Pisemnost><DPHKH1/><DPHKH1/></Pisemnost>',
            '<!DOCTYPE Pisemnost SYSTEM "file:///nonexistent"><Pisemnost><DPHKH1/></Pisemnost>'] as $xml) {
            self::assertSame('invalid_xml', EpoSchemaCatalog::check($xml)['status']);
        }
        self::assertSame('unsupported', EpoSchemaCatalog::check('<Pisemnost><UNKNOWN/></Pisemnost>')['status']);
    }
}
