<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ai\Assistant;

use MyInvoice\Service\Ai\Assistant\AssistantReportEvidence;
use PHPUnit\Framework\TestCase;

final class AssistantReportEvidenceTest extends TestCase
{
    private const PERIOD = ['id' => 17, 'starts_on' => '2025-11-01', 'ends_on' => '2026-10-31'];

    public function testVatUsesNestedTaxSummaryAndKeepsSignedDecimalsAndExactPeriod(): void
    {
        $report = [
            'summary' => [
                'period' => '2026-04', 'period_type' => 'quarterly', 'quarter' => 2, 'variant' => 'radne',
                'total_vat_output' => '1000000000000000.07', 'total_vat_input' => '1000000000000000.18', 'tax_due' => '-0.11',
                'lines' => ['40k' => ['base' => 5, 'vat' => 0.21, 'count' => 1], 33 => ['base' => 5, 'vat' => 1, 'count' => 0]],
            ],
            'post_filing_changes' => ['has_filing' => true, 'snapshot_available' => true],
            'entity' => ['secret' => 'syntetická-neveřejná-hodnota'],
        ];
        $evidence = AssistantReportEvidence::extract('vat', $report, ['year' => 2026, 'month' => 4, 'period' => 'quarterly']);
        self::assertFalse($evidence['partial']);
        self::assertSame('1000000000000000.07 CZK', $evidence['facts'][0]['value']);
        self::assertSame('-0.11 CZK', $evidence['facts'][2]['value']);
        self::assertTrue($evidence['summary']['archived_submission_exists']);
        self::assertSame('current_preview', $evidence['summary']['basis']);
        self::assertSame('/reports/dph-book?year=2026&month=4&period=quarterly&remember=0&dph_line=40k', $evidence['summary']['lines']['40k']['url']);
        self::assertStringStartsWith('/reports/dph?', $evidence['summary']['lines'][33]['url']);
        self::assertStringNotContainsString('syntetická-neveřejná-hodnota', json_encode($evidence, JSON_UNESCAPED_UNICODE));
        self::assertSame([], AssistantReportEvidence::extract('vat', $report, ['year' => 2026, 'month' => 4, 'period' => 'monthly'])['facts']);
    }

    public function testKhQuarterDrilldownUsesKnownSectionAndOnlyVerifiedExamples(): void
    {
        $args = ['year' => 2026, 'month' => 5, 'period' => 'quarterly'];
        $preview = AssistantReportEvidence::extract('vat_control', ['summary' => [
            'period' => '2026-Q2', 'a4_count' => 21, 'a5_count_aggregated' => 3, 'b1_count' => 0,
        ]], $args);
        $link = $preview['summary']['drilldowns'][0];
        self::assertSame('vat_ledger', $link['tool']);
        self::assertSame($args + ['kh_section' => 'A.4'], $link['arguments']);
        self::assertSame('/reports/dph-book?year=2026&month=5&period=quarterly&remember=0&kh_section=A.4', $link['url']);
        $details = AssistantReportEvidence::extract('vat_ledger', [
            'period' => ['year' => 2026, 'month' => 5, 'period_type' => 'quarterly'],
            'section' => 'A.4', 'source' => 'current',
            'sections' => ['A.4' => [
                'totals' => ['count' => 2, 'base_total' => '160.00', 'vat_total' => '33.60'],
                'rows' => [[
                    'invoice_id' => 121, 'section' => 'A.4', 'source' => 'sale', 'doc_number' => 'FV-SYNT-1', 'counterparty_dic' => 'syntetické-dič',
                    'base_total' => 100, 'vat_total' => 21,
                ]],
            ]],
        ], $link['arguments']);
        self::assertSame('33.60 CZK', $details['facts'][2]['value']);
        self::assertSame(2, $details['summary']['matched']);
        self::assertSame(1, $details['summary']['shown']);
        self::assertSame('/invoices/121', $details['summary']['examples'][0]['url']);
        self::assertArrayNotHasKey('counterparty_dic', $details['summary']['examples'][0]);
    }

    public function testMonthlyCheckCountsAndCarriesExactFiscalRangeForFinding(): void
    {
        $args = ['period_id' => 17, 'date_from' => '2026-01-03', 'date_to' => '2026-01-29'];
        $evidence = AssistantReportEvidence::extract('monthly_check', [
            'period' => self::PERIOD, 'range_from' => '2026-01-03', 'range_to' => '2026-01-29',
            'checks' => [
                ['key' => 'unposted_invoices', 'ok' => false, 'severity' => 'error', 'value' => ['unsafe_raw' => 'data']],
                ['key' => 'card_clearing_open', 'ok' => true, 'severity' => 'warning'],
            ],
        ], $args);
        self::assertSame('1 / 2', $evidence['facts'][0]['value']);
        $finding = $evidence['summary']['drilldowns'][0];
        self::assertSame('accounting_period_check_findings', $finding['tool']);
        self::assertSame($args + ['check' => 'unposted_invoices'], $finding['arguments']);
        self::assertSame('/accounting/monthly-check?period_id=17&date_from=2026-01-03&date_to=2026-01-29&check=unposted_invoices', $finding['url']);
        self::assertStringNotContainsString('unsafe_raw', json_encode($evidence));
        $check = AssistantReportEvidence::extract($finding['tool'], ['key' => 'unposted_invoices', 'ok' => false, 'value' => ['count' => 30]], $finding['arguments']);
        self::assertSame('30', $check['facts'][0]['value']);
    }

    public function testClosingDoesNotExposeSavedNotesAndSignalsStaleSnapshot(): void
    {
        $result = AssistantReportEvidence::extract('closing', [
            'period' => self::PERIOD + ['status' => 'reviewed'],
            'steps' => [['step_key' => 'stock', 'status' => 'done', 'note' => 'sekret']],
            'precheck_stale' => true, 'close_blockers' => ['closing_taken_over_residual'],
        ], ['period_id' => 17]);
        self::assertSame('/accounting/periods/17/closing', $result['facts'][0]['url']);
        self::assertSame('done', $result['summary']['steps']['stock']);
        self::assertSame(['closing_taken_over_residual'], $result['summary']['blockers']);
        self::assertNotEmpty($result['warnings']);
        self::assertStringNotContainsString('sekret', json_encode($result));
    }

    public function testLedgerUsesApplicationTotalsOnlyWithVerifiedFilters(): void
    {
        $args = ['period_id' => 17, 'account_from' => '324', 'account_to' => '324', 'analytics' => true, 'after_closing' => true];
        $totals = ['opening_md' => 4, 'opening_d' => 0, 'turnover_md' => '438000.12', 'turnover_d' => 0, 'closing_md' => 0, 'closing_d' => 0];
        $report = [
            'period' => self::PERIOD, 'from' => '2025-11-01', 'to' => '2026-10-31', 'totals' => $totals,
            'account_from' => '324', 'account_to' => '324', 'analytics' => true,
            'accounts' => array_fill(0, 20, ['account_code' => '324.100', 'account_id' => 64, 'turnover_md' => '0.01']),
        ];
        $evidence = AssistantReportEvidence::extract('general_ledger', $report, $args);
        self::assertSame('438000.12 CZK', $evidence['facts'][2]['value']);
        self::assertSame(20, $evidence['summary']['matched']);
        self::assertSame(12, $evidence['summary']['shown']);
        self::assertTrue($evidence['summary']['totals_complete']);
        self::assertStringEndsWith('&analytics=1&after_closing=1&account_from=324&account_to=324&account_id=64', $evidence['summary']['examples'][0]['url']);
        self::assertSame([], AssistantReportEvidence::extract('general_ledger', $report, ['period_id' => 18] + $args)['facts']);
        self::assertSame([], AssistantReportEvidence::extract('general_ledger', ['truncated' => true] + $report, $args)['facts']);
        self::assertSame([], AssistantReportEvidence::extract('general_ledger', $report, ['account_to' => '/other'] + $args)['facts']);

        $trial = AssistantReportEvidence::extract('trial_balance', [
            'period' => self::PERIOD, 'from' => '2025-11-01', 'to' => '2026-10-31', 'rows' => [],
            'totals' => ['ps_md' => 0, 'ps_d' => 0, 'turnover_md' => 2, 'turnover_d' => 2, 'ks_md' => 0, 'ks_d' => 0],
        ], ['period_id' => 17]);
        self::assertSame('2.00 CZK', $trial['facts'][2]['value']);
        self::assertStringStartsWith('/accounting/trial-balance?period_id=17', $trial['facts'][2]['url']);
    }

    public function testReadOnlyIncomeTaxDistinguishesStoredReturnAndWorkingPreview(): void
    {
        $preview = [
            'year' => 2025, 'type' => 'po', 'status' => 'final',
            'result' => ['tax' => '15.07', 'advances_paid' => '100.00', 'balance_due' => '-84.93'],
            'podklady' => ['family' => 'syntetická-osoba'],
        ];
        $final = AssistantReportEvidence::extract('income_tax', $preview, ['year' => 2025]);
        self::assertSame('15.07 CZK', $final['facts'][0]['value']);
        self::assertSame('-84.93 CZK', $final['facts'][2]['value']);
        self::assertSame('/reports/income-tax?year=2025&type=po', $final['facts'][2]['url']);
        self::assertStringNotContainsString('syntetická-osoba', json_encode($final, JSON_UNESCAPED_UNICODE));
        $working = AssistantReportEvidence::extract('income_tax', ['status' => 'draft'] + $preview, ['year' => 2025]);
        self::assertNotEmpty($working['warnings']);
        self::assertSame([], AssistantReportEvidence::extract('income_tax', $preview, ['year' => 2026])['facts']);
    }
}
