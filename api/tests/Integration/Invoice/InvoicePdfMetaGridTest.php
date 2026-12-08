<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Bootstrap;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Blok údajů dokladu v hlavičce PDF faktury: dvousloupcový, bez prázdných půlek řádků
 * (MetaGridLayout). Přebytek delšího sloupce jde na konec kratšího.
 */
#[Group('integration')]
final class InvoicePdfMetaGridTest extends TestCase
{
    private InvoicePdfRenderer $renderer;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $this->renderer = Bootstrap::buildContainer()->get(InvoicePdfRenderer::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
    }

    public function testPaymentAndOrderShareOneRowWithoutEmptyHalves(): void
    {
        $html = $this->render(['supplier_order_number' => 'OBJ-77'] + $this->invoice());
        $rows = $this->metaRows($html);

        self::assertSame(
            [['Vystaveno', 'Var. symbol'], ['DUZP', 'KS'], ['Splatnost', 'Měna'], ['Úhrada', 'Objednávka']],
            array_map(static fn (array $r): array => array_column($r, 0), $rows),
        );
        self::assertStringContainsString('OBJ-77', $html);
    }

    public function testOptionalFieldsAreRebalanced(): void
    {
        $rows = $this->metaRows($this->render([
            'supplier_order_number' => 'OBJ-77',
            'project_number' => 'ZAK-1',
            'project_name' => 'Projekt X',
        ] + $this->invoice()));

        $labels = array_map(static fn (array $r): array => array_column($r, 0), $rows);
        self::assertSame(
            [['Vystaveno', 'Var. symbol'], ['DUZP', 'KS'], ['Splatnost', 'Měna'], ['Úhrada', 'Zakázka'], ['Vaše číslo', 'Objednávka']],
            $labels,
        );
        foreach ($rows as $row) {
            self::assertCount(2, $row, 'Žádný řádek nemá prázdnou půlku.');
        }
    }

    public function testMissingKsAndOrderLeavesNoHoleExceptLastCell(): void
    {
        $rows = $this->metaRows($this->render(['tax_date' => null] + $this->invoice(['is_vat_payer' => false])));
        $labels = array_map(static fn (array $r): array => array_column($r, 0), $rows);
        self::assertSame([['Vystaveno', 'Var. symbol'], ['Splatnost', 'Měna'], ['Úhrada']], $labels);
    }

    /** @return list<list<array{0:string,1:string}>> řádky tabulky meta-grid jako dvojice (popisek, hodnota) */
    private function metaRows(string $html): array
    {
        self::assertSame(1, preg_match('~<table class="meta-grid[^"]*">(.*?)</table>~su', $html, $t));
        preg_match_all('~<tr>(.*?)</tr>~su', $t[1], $trs);
        $rows = [];
        foreach ($trs[1] as $tr) {
            if (str_contains($tr, 'colspan')) {
                continue;
            }
            preg_match_all('~<td class="meta-label">(.*?)</td>\s*<td class="meta-value[^"]*">(.*?)</td>~su', $tr, $m, PREG_SET_ORDER);
            $rows[] = array_map(static fn (array $c): array => [trim($c[1]), trim($c[2])], $m);
        }
        return $rows;
    }

    private function render(array $invoice): string
    {
        return $this->renderer->renderHtml($invoice, includeCss: false);
    }

    /**
     * Syntetický nezaplacený doklad, snapshot dodavatele a banky je vyplněný, render
     * tedy nesahá na živou firmu ani účet.
     *
     * @param array<string,mixed> $supplier
     * @return array<string,mixed>
     */
    private function invoice(array $supplier = []): array
    {
        return [
            'id'                  => 0,
            'invoice_type'        => 'invoice',
            'status'              => 'issued',
            'language'            => 'cs',
            'currency'            => 'CZK',
            'currency_id'         => 0,
            'client_id'           => 0,
            'supplier_id'         => 0,
            'varsymbol'           => '2026000123',
            'issue_date'          => '2026-10-01',
            'tax_date'            => '2026-10-01',
            'due_date'            => '2026-10-15',
            'paid_at'             => null,
            'amount_to_pay'       => 121.0,
            'paid_total'          => 0.0,
            'parent_invoice_id'   => null,
            'payment_method'      => 'bank_transfer',
            'prices_include_vat'  => false,
            'reverse_charge'      => false,
            'branding_profile_id' => null,
            'advance_paid_amount' => 0.0,
            'czk_recap'           => null,
            'supplier_snapshot'   => json_encode($supplier + [
                'company_name' => 'Testovací dodavatel',
                'street'       => 'Zkušební 1',
                'city'         => 'Praha',
                'zip'          => '11000',
                'is_vat_payer' => true,
            ], JSON_UNESCAPED_UNICODE),
            'client_snapshot'     => json_encode([
                'company_name' => 'Testovací odběratel',
                'street'       => 'Zkušební 2',
                'city'         => 'Brno',
                'zip'          => '60200',
                'country_iso2' => 'CZ',
            ], JSON_UNESCAPED_UNICODE),
            'bank_snapshot'       => json_encode([
                'account_number' => '1000000005',
                'bank_code'      => '0100',
                'bank_name'      => 'Testovací banka',
                'iban'           => 'CZ6501000000001000000005',
                'bic'            => 'KOMBCZPP',
            ], JSON_UNESCAPED_UNICODE),
            'items'               => [[
                'description'            => 'Testovací plnění',
                'quantity'               => 1.0,
                'unit'                   => 'ks',
                'unit_price_without_vat' => 100.0,
                'vat_rate_snapshot'      => 21.0,
                'total_without_vat'      => 100.0,
                'total_vat'              => 21.0,
                'total_with_vat'         => 121.0,
                'item_kind'              => 'standard',
                'oss_applicable'         => false,
                'oss_consumer_country'   => null,
            ]],
            'totals'              => ['without_vat' => 100.0, 'vat' => 21.0, 'with_vat' => 121.0],
            'vat_breakdown'       => [],
        ];
    }
}
