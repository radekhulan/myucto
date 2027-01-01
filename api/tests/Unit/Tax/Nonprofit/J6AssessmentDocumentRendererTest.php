<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDocumentRenderer;
use PHPUnit\Framework\TestCase;

final class J6AssessmentDocumentRendererTest extends TestCase
{
    public function testPdfAndXlsxContainOnlyFixedSummaryAndExactBridge(): void
    {
        $renderer = new J6AssessmentDocumentRenderer();
        $payload = $this->payload();
        $tables = $renderer->tables($payload);
        self::assertSame(['Posouzení', 'Přechod výsledku'], array_keys($tables));
        self::assertCount(15, $tables['Posouzení'][1]);
        self::assertContains(['Původ postavení', 'Bez připnuté revize právního profilu DPPO'], $tables['Posouzení'][1]);
        $payload['legal_profile'] = ['id' => 5, 'revision_no' => 2, 'record_hash' => str_repeat('d', 64)];
        self::assertContains(['Původ postavení', 'Právní profil DPPO, revize 2 (otisk ' . str_repeat('d', 64) . ')'],
            $renderer->tables($payload)['Posouzení'][1]);
        self::assertSame(['Výsledek klasifikačního posouzení', '400.00'], $tables['Přechod výsledku'][1][3]);
        self::assertStringStartsWith('%PDF-', $renderer->render($payload));
        self::assertStringStartsWith('PK', $renderer->xlsx($payload));
    }

    /** Opravy, u kterých program nečerpání na původní náklad neověří, dokument vypíše se stejnou částkou jako posouzení. */
    public function testCorrectionsWithoutDrawdownAreListed(): void
    {
        $payload = $this->payload();
        $row = ['source_id' => 'line:8', 'label' => 'SYN-8 · Dobropis', 'account_code' => '518', 'date' => '2026-06-01', 'amount_cents' => -3000, 'deductible_cents' => -800, 'evidence' => 'Syntetické doložení'];
        $payload['unfunded_corrections'] = [$row + ['corrections_only' => true], ['label' => ''] + $row + ['corrections_only' => false]];
        $renderer = new J6AssessmentDocumentRenderer();
        $rows = $renderer->tables($payload)['Opravy bez čerpání'][1];
        self::assertSame(['SYN-8 · Dobropis', 'Syntetické doložení', '518', '2026-06-01', '-30.00', '-8.00', 'Jen z oprav'], array_slice($rows[0], 0, 7));
        self::assertSame(['Bez čísla dokladu', 'S nákladem bez čerpání'], [$rows[1][0], $rows[1][6]]);
        self::assertStringContainsString('Řádků: 2. Na původní náklad se podle doložení v tomto období nečerpá. Program to u oprav bez vazby na původní doklad neověří.',
            array_column($renderer->tables($payload)['Posouzení'][1], 1, 0)['Opravy bez čerpání']);
        self::assertStringStartsWith('%PDF-', $renderer->render($payload));
        self::assertStringStartsWith('PK', $renderer->xlsx($payload));
    }

    /** Mnoho oprav s dlouhým doložením nesmí shodit PDF na limitu délky HTML. */
    public function testManyCorrectionsFitIntoPdf(): void
    {
        $payload = $this->payload();
        $payload['unfunded_corrections'] = array_fill(0, 2500, ['label' => 'SYN-8 · Syntetický dodavatel · Dobropis', 'account_code' => '518', 'date' => '2026-06-01',
            'amount_cents' => -3000, 'deductible_cents' => -800, 'corrections_only' => true, 'evidence' => str_repeat('Syntetické doložení ', 100)]);
        self::assertStringStartsWith('%PDF-', (new J6AssessmentDocumentRenderer())->render($payload));
    }

    public function testDocumentedAssessmentNamesTheAdoptedIdentity(): void
    {
        $payload = $this->payload();
        $payload['profile'] = ['kind' => 'documented', 'evidence' => 'Synthetic statutes', 'entity_kind' => 'svj'];
        self::assertContains(['Postavení poplatníka', 'Uživatelem doložené postavení pro dané období (Společenství vlastníků jednotek)'],
            (new J6AssessmentDocumentRenderer())->tables($payload)['Posouzení'][1]);
    }

    public function testBridgeMustReconcileExactly(): void
    {
        $payload = $this->payload();
        $payload['bridge']['assessed_result_cents']++;
        $this->expectException(\UnexpectedValueException::class);
        (new J6AssessmentDocumentRenderer())->tables($payload);
    }

    private function payload(): array
    {
        return ['schema' => 'myucto-nonprofit-tax-summary.v2',
            'scope' => 'classification_bridge_before_general_adjustments',
            'assessment' => ['id' => 9, 'supplier_id' => 3, 'period_id' => 4, 'revision_no' => 2,
                'status' => 'confirmed', 'reason' => 'Syntetické potvrzení', 'ruleset' => 'nonprofit-j6-rules-2026.1',
                'created_by' => 7, 'created_at' => '2026-10-19 09:00:00.000000',
                'source_input_hash' => str_repeat('a', 64), 'snapshot_input_hash' => str_repeat('b', 64),
                'receipt_hash' => str_repeat('c', 64)],
            'period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'],
            'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'],
            'bridge' => ['accounting_result_cents' => 100000, 'excluded_revenue_cents' => 60000,
                'cost_addbacks_cents' => 0, 'assessed_result_cents' => 40000],
            'current_confirmed' => true, 'full_evidence_format' => 'application/x-ndjson'];
    }
}
