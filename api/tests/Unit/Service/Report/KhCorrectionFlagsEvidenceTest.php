<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Report;

use MyInvoice\Service\Report\KhEvidenceService;
use MyInvoice\Service\Report\KhSubmittedXmlReader;
use PHPUnit\Framework\TestCase;

final class KhCorrectionFlagsEvidenceTest extends TestCase
{
    public function testReadsEveryModernAndLegacyCorrectionFlagWithoutCollapsingThem(): void
    {
        $rows = KhSubmittedXmlReader::read(self::xml(['A', 'F', 'L', 'N', 'P', 'S'], ['A', 'L', 'N', 'P', 'S']));
        self::assertSame(['A', 'F', 'L', 'N', 'P', 'S'], array_column($rows['A.4'], 'kh_bad_debt'));
        self::assertSame([true, true, true, false, true, true], array_column($rows['A.4'], 'is_correction'));
        self::assertSame(['A', 'L', 'N', 'P', 'S'], array_column($rows['B.2'], 'kh_bad_debt'));
    }

    public function testFlagsDistinguishSameDocumentEvenWithIdenticalAmounts(): void
    {
        $filed = self::xml(['A', 'P'], ['P']);
        $current = self::xml(['S', 'A'], ['L']);
        $changes = KhEvidenceService::changedDocuments($filed, $current);
        self::assertSame([
            ['A.4', 'only_submitted', 'P'],
            ['A.4', 'only_current', 'S'],
            ['B.2', 'only_submitted', 'P'],
            ['B.2', 'only_current', 'L'],
        ], array_map(static fn (array $row): array => [$row['section'], $row['status'], $row['kh_bad_debt']], $changes));
        self::assertSame(['base' => 1000.0, 'vat' => 210.0], $changes[0]['filed']);
        self::assertSame(['base' => 1000.0, 'vat' => 210.0], $changes[1]['current']);
        self::assertSame([], KhEvidenceService::changedDocuments($filed, self::xml(['P', 'A'], ['P'])));
    }

    private static function xml(array $a4Codes, array $b2Codes): string
    {
        $a4 = array_map(static fn (string $code): string =>
            '<VetaA4 dic_odb="11111118" c_evid_dd="OD-1" dppd="10.01.2027" zakl_dane1="1000" dan1="210" zdph_44="' . $code . '"/>', $a4Codes);
        $b2 = array_map(static fn (string $code): string =>
            '<VetaB2 dic_dod="22222220" c_evid_dd="OD-2" dppd="10.01.2027" zakl_dane1="1000" dan1="210" zdph_44="' . $code . '"/>', $b2Codes);
        return '<Pisemnost><DPHKH1>' . implode('', [...$a4, ...$b2]) . '</DPHKH1></Pisemnost>';
    }
}
