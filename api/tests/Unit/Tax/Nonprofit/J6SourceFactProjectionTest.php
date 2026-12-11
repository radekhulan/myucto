<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection;
use PHPUnit\Framework\TestCase;

final class J6SourceFactProjectionTest extends TestCase
{
    public function testDescriptiveAndIdentityFieldsDoNotChangeTheFactHash(): void
    {
        $row = self::row();
        $renamed = $row;
        $renamed['axes']['activity_kind']['name'] = 'Přejmenovaný druh';
        $renamed['axes']['activity_kind']['code'] = 'NOVY';
        $renamed['provenance']['axes']['activity_kind']['name'] = 'Přejmenovaný druh';
        $renamed['entry_id'] = 999;
        $renamed['line_no'] = 7;
        self::assertSame(J6SourceFactProjection::hash($row), J6SourceFactProjection::hash($renamed));
    }

    public function testFactualChangesChangeTheFactHash(): void
    {
        $base = J6SourceFactProjection::hash(self::row());
        foreach ([
            ['amount_cents', 12000], ['account_code', '603'], ['date', '2026-05-02'], ['mandatory_non_deductible', true],
            ['origin', ['type' => 'invoice', 'id' => 5, 'line_id' => 40]],
        ] as [$field, $value]) {
            $row = self::row();
            $row[$field] = $value;
            self::assertNotSame($base, J6SourceFactProjection::hash($row), $field);
        }
        $row = self::row();
        $row['axes']['activity_kind']['value_id'] = 77;
        self::assertNotSame($base, J6SourceFactProjection::hash($row), 'dimension value');
        $row = self::row();
        $row['provenance']['splits'] = [['line_id' => 10, 'dimension_type_id' => 3, 'dimension_value_id' => 4, 'share' => '0.5000000000']];
        self::assertNotSame($base, J6SourceFactProjection::hash($row), 'split');
    }

    public function testReferenceToItselfIsNormalizedButReferenceToAnotherLineIsFactual(): void
    {
        $projection = J6SourceFactProjection::of(self::row());
        self::assertSame('self', $projection['origin']['line_id']);
        $row = self::row();
        $row['origin']['line_id'] = 11;
        self::assertSame(11, J6SourceFactProjection::of($row)['origin']['line_id']);
    }

    private static function row(): array
    {
        $axis = ['type_id' => 3, 'value_id' => 5, 'semantic_key' => null, 'code' => 'SPORT', 'name' => 'Sport',
            'assignment_origin' => 'explicit', 'assignment_origin_ref' => null];
        return ['id' => 'line:10', 'line_id' => 10, 'entry_id' => 4, 'line_no' => 1, 'account_id' => 2, 'account_code' => '602',
            'date' => '2026-05-01', 'kind' => 'revenue', 'amount_cents' => 10000, 'activity' => 'main', 'activity_kind_id' => 5,
            'tax_regime' => 'subject', 'mandatory_non_deductible' => false, 'neutral' => false, 'axes' => ['activity_kind' => $axis],
            'provenance' => ['axes' => ['activity_kind' => $axis]], 'origin' => ['type' => 'manual', 'id' => null, 'line_id' => 10],
            'source_type' => 'manual', 'source_id' => null, 'allocation' => null, 'module_facts' => []];
    }
}
