<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Document;

use MyInvoice\Service\Document\DocumentClone;
use PHPUnit\Framework\TestCase;

final class DocumentCloneTest extends TestCase
{
    public function testPurchaseTextAndStandardRowsCopyOnlyEditableData(): void
    {
        $draft = DocumentClone::purchase([
            'id' => 12, 'prices_include_vat' => true, 'pdf_path' => 'original.pdf',
            'items' => [
                ['id' => 1, 'item_kind' => 'text', 'description' => 'Poznámka', 'quantity' => 10, 'vat_rate_id' => 2],
                ['id' => 2, 'description' => 'Služba', 'quantity' => 2, 'unit_price_without_vat' => 121.0, 'purchase_order_line_id' => 11],
                ['id' => 3, 'description' => 'Odpočet zálohy', 'advance_purchase_invoice_id' => 21],
            ],
        ], '2026-12-18');
        self::assertTrue($draft['prices_include_vat']);
        self::assertArrayNotHasKey('id', $draft);
        self::assertArrayNotHasKey('pdf_path', $draft);
        self::assertSame([
            ['item_kind' => 'text', 'description' => 'Poznámka'],
            ['item_kind' => 'standard', 'description' => 'Služba', 'quantity' => 2, 'unit_price_without_vat' => 121.0],
        ], $draft['items']);
    }

    public function testForeignCashCopyReturnsVatInDocumentCurrencyWithoutReusingRate(): void
    {
        $draft = DocumentClone::cash([
            'register_id' => 12, 'doc_type' => 'in', 'purpose' => 'sale',
            'description' => 'Syntetická tržba', 'total_amount' => 302.50,
            'partner_name' => null, 'partner_ic' => null, 'partner_dic' => null,
            'invoice_id' => null, 'purchase_invoice_id' => null,
            'amount_foreign' => 12.10, 'fx_rate' => 25.0, 'vat_mode' => 'vat',
            'vat_lines' => [['vat_rate' => 21.0, 'base_amount' => 250.0, 'vat_amount' => 52.50, 'id' => 12]],
            'rule_key' => null, 'counter_account_code' => null, 'fik' => 'synthetic-eet-reference',
        ], '2026-12-18');
        self::assertNull($draft['fx_rate']);
        self::assertArrayNotHasKey('fik', $draft);
        self::assertSame([['vat_rate' => 21.0, 'base_amount' => 10.0, 'vat_amount' => 2.1]], $draft['vat_lines']);
    }
}
