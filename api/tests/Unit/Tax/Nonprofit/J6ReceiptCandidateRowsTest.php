<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReceiptCandidates;
use PHPUnit\Framework\TestCase;

/** Nabídka přijetí nevynechá kandidáta, kterého přijal strážce, ani když k němu chybí údaje řádku nebo zápisu. */
final class J6ReceiptCandidateRowsTest extends TestCase
{
    private const VERDICT = ['confirmed' => true, 'decided_in_draft' => false, 'needs_treatment_evidence' => false,
        'receipt_title' => 'gift', 'receipt_claim_exemption' => false, 'from_profit' => false, 'remaining_cents' => 5000];

    public function testCandidateWithoutLineOrEntryContextStaysWithNulls(): void
    {
        $details = [11 => ['entry_date' => '2026-02-01', 'account_id' => 7, 'account_code' => '911', 'account_name' => 'Fond',
            'signed_amount' => '-50.00', 'period_id' => 3, 'fiscal_year' => 2026]];
        $entries = ['line:11' => ['date' => '2026-02-01', 'entry_id' => 5, 'document_no' => 'SYN-1', 'description' => 'Syntetický dar', 'partner' => null]];
        $rows = J6ReceiptCandidates::rows([11 => self::VERDICT, 12 => self::VERDICT, 13 => self::VERDICT],
            $details + [13 => ['entry_date' => '2026-02-03', 'account_id' => 7, 'account_code' => '911', 'account_name' => 'Fond',
                'signed_amount' => '-20.00', 'period_id' => null, 'fiscal_year' => null]], $entries);
        self::assertSame(['line:11', 'line:12', 'line:13'], array_column($rows, 'id'));
        self::assertSame(['SYN-1', 5, -5000, 2026], [$rows[0]['document_no'], $rows[0]['entry_id'], $rows[0]['amount_cents'], $rows[0]['fiscal_year']]);
        foreach (['date', 'entry_id', 'document_no', 'description', 'partner', 'account_id', 'account_code', 'account_name', 'amount_cents', 'period_id', 'fiscal_year'] as $key) {
            self::assertNull($rows[1][$key], 'Řádek bez údajů: ' . $key);
        }
        self::assertSame(['2026-02-03', null, null, -2000], [$rows[2]['date'], $rows[2]['period_id'], $rows[2]['fiscal_year'], $rows[2]['amount_cents']],
            'Zápis bez období zůstane v nabídce.');
        foreach ($rows as $row) self::assertSame(self::VERDICT, array_intersect_key($row, self::VERDICT));
    }
}
