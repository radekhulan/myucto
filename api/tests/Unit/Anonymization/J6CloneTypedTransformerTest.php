<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Anonymization;

use MyInvoice\Service\Anonymization\Nonprofit\J6CloneLegacyInputTransformer;
use MyInvoice\Service\Anonymization\Nonprofit\J6CloneTypedTransformer;
use MyInvoice\Service\Anonymization\Pseudonymizer;
use MyInvoice\Service\Anonymization\TextScrubber;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotHeaderV2;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotPageV2;
use MyInvoice\Service\Tax\Nonprofit\SourceFacts\MembershipJ6SourceFacts;
use PHPUnit\Framework\TestCase;

final class J6CloneTypedTransformerTest extends TestCase
{
    public function testHistoricSourcePageKeepsAxisCodeByteExactAndScrubsOnlyName(): void
    {
        $external = ['version' => 3, 'payload' => ['email' => 'external-owner@example.test'],
            'hash' => hash('sha256', 'external-owner@example.test')];
        $row = $this->sourceRow($external);
        $page = $this->transformer()->sourcePage(new SnapshotPageV2([$row], [], null, null, null, 1));
        $rebased = $page->rows[0];

        self::assertSame(50010, $rebased['amount_cents']);
        self::assertSame('2026-10-19', $rebased['date']);
        self::assertSame(77, $rebased['origin']['line_id']);
        self::assertSame($external, $rebased['provenance']['external_receipt']);
        foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
            self::assertSame($row['axes'][$axis]['code'], $rebased['axes'][$axis]['code']);
            self::assertSame($row['axes'][$axis]['semantic_key'], $rebased['axes'][$axis]['semantic_key']);
            self::assertNotSame($row['axes'][$axis]['name'], $rebased['axes'][$axis]['name']);
            self::assertStringNotContainsString('@example.test', $rebased['axes'][$axis]['name']);
        }
    }

    public function testFundReleaseAndFundReceiptRowsCloneUnchanged(): void
    {
        $release = $this->sourceRow(['version' => 1]);
        $release['fund_release'] = ['mode' => 'capital', 'capital_source_id' => 5, 'event_id' => 9, 'operation' => 'release',
            'receipt_line_id' => 40, 'cost_line_id' => 41, 'capital_endowment' => true];
        $manual = $this->sourceRow(['version' => 1]);
        $manual['id'] = 'line:78';
        $manual['fund_release'] = ['mode' => 'manual', 'fund_line_id' => 42, 'prior_period_reversal' => true];
        $receipt = ['id' => 'line:40', 'line_id' => 40, 'entry_id' => 30, 'line_no' => 2, 'account_id' => 61,
            'account_code' => '911', 'date' => '2025-03-01', 'kind' => 'receipt', 'amount_cents' => 100000,
            'activity' => null, 'activity_kind_id' => null, 'tax_regime' => null, 'mandatory_non_deductible' => false,
            'neutral' => false, 'axes' => [], 'provenance' => [], 'origin' => ['type' => 'manual', 'id' => null, 'line_id' => 40],
            'source_type' => 'manual', 'source_id' => null, 'allocation' => null, 'module_facts' => []];
        $reversal = ['id' => 'line:43', 'line_id' => 43, 'prior_period_reversal' => true] + $receipt;
        $reversal['amount_cents'] = -100000;
        $decrease = ['id' => 'line:46', 'line_id' => 46, 'kind' => 'fund_decrease', 'amount_cents' => 20000] + $receipt;
        $findings = [['line_id' => 44, 'code' => 'fund_entry_ambiguous'], ['line_id' => 45, 'code' => 'fund_release_requires_paged']];
        $page = $this->transformer()->sourcePage(new SnapshotPageV2([$release, $manual, $receipt, $reversal, $decrease], $findings, null, null, null, 5));

        self::assertSame($release['fund_release'], $page->rows[0]['fund_release']);
        self::assertSame($manual['fund_release'], $page->rows[1]['fund_release']);
        self::assertSame($receipt, $page->rows[2]);
        self::assertSame($reversal, $page->rows[3]);
        self::assertSame($decrease, $page->rows[4]);
        self::assertSame($findings, $page->findings);
    }

    /** Verze pravidel čtečky v hlavičce snímku klon nemění, jinak by klonované posouzení zastaralo. */
    public function testHeaderKeepsSourceRulesVersion(): void
    {
        $header = new SnapshotHeaderV2(['schema' => SnapshotHeaderV2::SCHEMA, 'scope' => 'current-period-source', 'supplier_id' => 7,
            'period_id' => 11, 'period' => ['id' => 11, 'fiscal_year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'],
            'frameworks' => ['cz_504'], 'ruleset' => 'cz-nonprofit-assessment-2024-2026-v2', 'funding_history_mode' => 'paged_assessment_graph_v1',
            'source_fact_schemas' => [], 'source_rules' => 'fund-gifts.v1']);
        self::assertSame('fund-gifts.v1', $this->transformer()->header($header)->data['source_rules']);
    }

    public function testFundGiftDecisionsKeepTypedFactsAndScrubTreatmentEvidence(): void
    {
        $receipt = ['source_id' => 'line:40', 'payload' => ['title' => 'gift', 'evidence' => 'private@example.test',
            'facts' => ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'separate_taxable_income',
                'income_attribution_evidence' => 'private@example.test']], 'record_hash' => hash('sha256', 'old')];
        $release = ['source_id' => 'line:77', 'payload' => ['title' => 'gift', 'evidence' => 'private@example.test',
            'facts' => ['claim_exemption' => false, 'receipt' => ['line_id' => 40, 'regime' => 'out_of_scope', 'treatment_evidence' => 'donor-owner@example.test']]],
            'record_hash' => hash('sha256', 'old')];

        $receiptClone = $this->transformer()->decisionRecord('source', $receipt);
        self::assertSame(['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'separate_taxable_income'],
            array_diff_key($receiptClone['payload']['facts'], ['income_attribution_evidence' => true]));
        $releaseClone = $this->transformer()->decisionRecord('source', $release);
        self::assertSame([40, 'out_of_scope'], [$releaseClone['payload']['facts']['receipt']['line_id'], $releaseClone['payload']['facts']['receipt']['regime']]);
        self::assertStringNotContainsString('@example.test', $releaseClone['payload']['facts']['receipt']['treatment_evidence']);
    }

    public function testLegacySourcePageKeepsAxisCodeAndScrubsName(): void
    {
        $legacy = new J6CloneLegacyInputTransformer($this->transformer());
        $source = $this->legacySource();
        $page = $legacy->transformPage('source', [$source]);

        self::assertSame(50010, $page[0]['amount_cents']);
        self::assertSame('HC-01 code-owner@example.test', $page[0]['axes']['activity']['code']);
        self::assertStringNotContainsString('@example.test', $page[0]['axes']['activity']['name']);
        self::assertFalse($legacy->permitsIdentityChange('source', ['axes', 'activity', 'name'],
            $source['axes']['activity']['name'], $page[0]['axes']['activity']['name']));
    }

    public function testLegacyPageTransformerIsBoundedAndAuthorizesOnlyFreshDerivedHash(): void
    {
        $legacy = new J6CloneLegacyInputTransformer($this->transformer());
        $result = ['id' => 'line:77', 'amount_cents' => 50010, 'evidence' => 'private-result@example.test',
            'result_row_hash' => hash('sha256', 'old-result')];
        $rebased = $legacy->transformPage('result', [$result]);

        self::assertSame(50010, $rebased[0]['amount_cents']);
        self::assertStringNotContainsString('@example.test', $rebased[0]['evidence']);
        self::assertNotSame($result['result_row_hash'], $rebased[0]['result_row_hash']);
        self::assertTrue($legacy->permitsIdentityChange('result', ['result_row_hash'],
            $result['result_row_hash'], $rebased[0]['result_row_hash']));
        self::assertFalse($legacy->permitsIdentityChange('result', ['result_row_hash'],
            $result['result_row_hash'], $rebased[0]['result_row_hash']));
        self::assertFalse($legacy->permitsIdentityChange('result', ['amount_cents'], 50010, 50011));

        $this->expectException(\InvalidArgumentException::class);
        $legacy->transformPage('result', array_fill(0, 501, $result));
    }

    public function testLegacyMembershipFactsWithoutExactHashMapFailClosed(): void
    {
        $legacy = new J6CloneLegacyInputTransformer($this->transformer());
        $source = $this->legacySource();
        $source['module_facts'] = [MembershipJ6SourceFacts::SCHEMA => ['operation_id' => 1]];

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('exact scrub hash map');
        $legacy->transformPage('source', [$source]);
    }

    public function testUnknownTypedStringFieldFailsClosed(): void
    {
        $record = ['source_id' => 'line:77', 'payload' => ['title' => 'rent', 'untyped_text' => 'private@example.test'],
            'record_hash' => hash('sha256', 'old')];

        $this->expectException(\UnexpectedValueException::class);
        $this->transformer()->decisionRecord('source', $record);
    }

    private function transformer(): J6CloneTypedTransformer
    {
        return new J6CloneTypedTransformer(new TextScrubber(new Pseudonymizer(hash('sha256', 'j6-clone-test', true))));
    }

    private function legacySource(): array
    {
        return ['id' => 'line:77', 'line_id' => 77, 'kind' => 'revenue', 'amount_cents' => 50010,
            'activity' => 'main', 'activity_kind_id' => 2, 'tax_regime' => 'subject',
            'mandatory_non_deductible' => false, 'module_facts' => [],
            'axes' => ['activity' => ['type_id' => 1, 'value_id' => 2, 'code' => 'HC-01 code-owner@example.test',
                'name' => 'private-axis@example.test']]];
    }

    private function sourceRow(array $external): array
    {
        $axis = static fn (int $type, int $value, string $semantic, string $code, string $name): array => [
            'type_id' => $type, 'value_id' => $value, 'semantic_key' => $semantic, 'code' => $code,
            'name' => $name, 'assignment_origin' => 'direct', 'assignment_origin_ref' => 'line:77'];
        return ['id' => 'line:77', 'line_id' => 77, 'entry_id' => 70, 'line_no' => 1, 'account_id' => 60,
            'account_code' => '602100', 'date' => '2026-10-19', 'kind' => 'revenue', 'amount_cents' => 50010,
            'activity' => 'main', 'activity_kind_id' => 2, 'tax_regime' => 'subject',
            'mandatory_non_deductible' => false, 'neutral' => false,
            'axes' => ['activity' => $axis(1, 1, 'main', 'HC-01 axis-owner@example.test', 'private-axis@example.test'),
                'activity_kind' => $axis(2, 2, 'membership', 'CLEN kind-owner@example.test', 'private-kind@example.test'),
                'tax_regime' => $axis(3, 3, 'subject', 'subject regime-owner@example.test', 'private-regime@example.test')],
            'provenance' => ['external_receipt' => $external],
            'origin' => ['type' => 'membership', 'id' => 51, 'line_id' => 77],
            'source_type' => 'membership', 'source_id' => 51, 'allocation' => null, 'module_facts' => []];
    }
}
