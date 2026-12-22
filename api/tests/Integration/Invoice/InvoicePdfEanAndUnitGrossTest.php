<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Invoice\FinalFromProformaCreator;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Sloupce EAN a „Cena/j s DPH" v tabulce položek PDF faktury (migrace 2480, issues #376, #446).
 *
 * 1. Řádek se skladovou kartou nese EAN jako snímek (`invoice_items.stock_item_ean`): EAN
 *    prodejního balení v jednotce řádku, jinak EAN karty. Drží se, dokud se karta ani
 *    jednotka nezmění. Dobropis, kopie a konečná faktura ze zálohy ho přebírají. Řádek
 *    bez snímku dostane v PDF dnešní EAN karty, ručně zadaná položka zůstane prázdná.
 * 2. Volby `invoice_pdf_show_ean` a `invoice_pdf_show_unit_price_with_vat` jsou výchozí
 *    vypnuté a bez nich je tabulka položek beze změny. Šířky sloupců dávají vždy 100 %.
 */
#[Group('integration')]
final class InvoicePdfEanAndUnitGrossTest extends StockTestCase
{
    /** Hlavička tabulky položek plátce bez voleb: stejné šířky jako před migrací 2480. */
    private const DEFAULT_PAYER_HEADER = '~<tr>\s*<th style="width:26.5%">Popis</th>\s*<th class="num nowrap" style="width:10.5%">Mn\.</th>\s*'
        . '<th class="nowrap" style="width:7%">Jed\.</th>\s*<th class="num nowrap" style="width:15%">Cena/j</th>\s*'
        . '<th class="center nowrap vat" style="width:8%">DPH</th>\s*<th class="num nowrap" style="width:16%">Bez DPH</th>\s*'
        . '<th class="num nowrap" style="width:17%">S DPH</th>\s*</tr>~u';

    // ── výchozí stav ───────────────────────────────────────────────────────

    public function testOptionsAreOffByDefaultAndPdfTableIsUnchanged(): void
    {
        $sid = $this->createSupplier();
        $card = $this->item($sid, 'KOD-001');
        $this->setCardEan($card, '8590000000017');
        $id = $this->createInvoice($sid, [
            $this->line('Řetěz', $card),
            ['description' => 'Montáž na místě', 'item_kind' => 'text'],
        ], discountPercent: 10);

        $html = $this->pdfHtml($id);
        self::assertMatchesRegularExpression(self::DEFAULT_PAYER_HEADER, $html);
        self::assertStringNotContainsString('item-ean', $html);
        self::assertStringNotContainsString('items-dense', $html);
        self::assertStringNotContainsString('8590000000017', $html);
        self::assertStringNotContainsString('Cena/j s DPH', $html);
        self::assertStringContainsString('<td colspan="7">Montáž na místě</td>', $html);

        $settings = $this->container->get(SettingsAction::class);
        $request = $this->request('PUT', $sid, null);
        $before = $this->read($settings->getSupplier($request, new Response()));
        self::assertFalse($before['invoice_pdf_show_ean']);
        self::assertFalse($before['invoice_pdf_show_unit_price_with_vat']);
        self::assertFalse($before['invoice_item_description_suggest']);

        $res = $settings->updateSupplier($request->withParsedBody([
            'invoice_pdf_show_ean' => true,
            'invoice_pdf_show_unit_price_with_vat' => true,
            'invoice_item_description_suggest' => true,
        ]), new Response());
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $after = $this->read($settings->getSupplier($request, new Response()));
        self::assertTrue($after['invoice_pdf_show_ean']);
        self::assertTrue($after['invoice_pdf_show_unit_price_with_vat']);
        self::assertTrue($after['invoice_item_description_suggest']);
    }

    // ── snímek EAN ─────────────────────────────────────────────────────────

    public function testEanSnapshotFollowsLineUnitAndSurvivesCardChange(): void
    {
        $sid = $this->createSupplier();
        $card = $this->item($sid, 'KOD-001');
        $this->setCardEan($card, '8590000000017');
        $this->salesUnit($sid, $card, 'bal', '8590000000024');
        $id = $this->createInvoice($sid, [
            $this->line('Kus', $card),
            $this->line('Balení', $card, 'bal'),
            $this->line('Ruční položka'),
        ]);
        self::assertSame(['8590000000017', '8590000000024', null], $this->eans($id));

        // Pozdější změna EAN na kartě uložený doklad nezmění, ani po uložení z editoru.
        $this->setCardEan($card, '8590000000031');
        $res = $this->updateInvoice($sid, $id, ['items' => $this->storedItems($id)]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['8590000000017', '8590000000024', null], $this->eans($id));

        // Změna jednotky řádku vezme EAN nové jednotky.
        $items = $this->storedItems($id);
        $items[1]['unit'] = 'ks';
        $res = $this->updateInvoice($sid, $id, ['items' => $items]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['8590000000017', '8590000000031', null], $this->eans($id));

        $this->enableOptions($sid, ean: true);
        $html = $this->pdfHtml($id);
        self::assertStringContainsString('<table class="items items-dense">', $html);
        self::assertMatchesRegularExpression('~<tr>\s*<th class="nowrap" style="width:14%">EAN</th>\s*<th style="width:20%">Popis</th>~u', $html);
        self::assertMatchesRegularExpression('~<td class="item-ean">8590000000017</td>\s*<td>Kus</td>~u', $html);
        self::assertMatchesRegularExpression('~<td class="item-ean"></td>\s*<td>Ruční položka</td>~u', $html);
        self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05);

        // S kódem sdílí EAN jeden sloupec, EAN je pod kódem; řádek bez EAN má jen kód.
        $this->enableOptions($sid, code: true, ean: true);
        $html = $this->pdfHtml($id);
        self::assertMatchesRegularExpression('~<tr>\s*<th class="nowrap" style="width:14%">Kód / EAN</th>\s*<th style="width:20%">Popis</th>~u', $html);
        self::assertMatchesRegularExpression('~<td class="item-code">KOD-001<br><span[^>]*>8590000000017</span></td>\s*<td>Kus</td>~u', $html);
        self::assertMatchesRegularExpression('~<td class="item-code"></td>\s*<td>Ruční položka</td>~u', $html);
        self::assertStringNotContainsString('<td class="item-ean">', $html);
        self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05);

        // Řádek bez snímku (uložený před migrací): PDF vezme dnešní EAN karty.
        $this->enableOptions($sid, ean: true);
        $this->db->pdo()->prepare('UPDATE invoice_items SET stock_item_ean = NULL WHERE invoice_id = ?')->execute([$id]);
        self::assertMatchesRegularExpression('~<td class="item-ean">8590000000031</td>\s*<td>Kus</td>~u', $this->pdfHtml($id));
    }

    public function testCreditNoteCloneAndFinalInvoiceCarryEanOfOriginalDocument(): void
    {
        $sid = $this->createSupplier(autoIssue: false);
        $card = $this->item($sid, 'HELMA-01');
        $this->setCardEan($card, '8590000000017');
        $invoiceId = $this->createInvoice($sid, [$this->line('Helma', $card)]);
        $this->markIssued($invoiceId);
        $this->setCardEan($card, '8590000000024');

        $res = $this->container->get(CancelInvoiceAction::class)(
            $this->request('POST', $sid, ['mode' => 'credit_note', 'reason' => 'Vrácení']),
            new Response(),
            ['id' => (string) $invoiceId],
        );
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['8590000000017'], $this->eans((int) $this->body($res)['credit_note_id']), 'Dobropis');

        $cloneId = $this->container->get(BulkReissueAction::class)->cloneOne($invoiceId, '2099-06-20', false, $this->userId);
        self::assertSame(['8590000000017'], $this->eans($cloneId), 'Kopie faktury');

        $proformaId = $this->createInvoice($sid, [$this->line('Helma', $card)], 'proforma');
        $this->markIssued($proformaId);
        $this->setCardEan($card, '8590000000031');
        $finalId = $this->container->get(FinalFromProformaCreator::class)->create($proformaId, $this->userId);
        self::assertSame(['8590000000024'], $this->eans($finalId), 'Konečná faktura ze zálohy');
    }

    // ── cena za jednotku s DPH ─────────────────────────────────────────────

    public function testUnitPriceWithVatColumnFollowsPriceModeAndSkipsDiscountRow(): void
    {
        $sid = $this->createSupplier();
        $id = $this->createInvoice($sid, [
            $this->line('Práce'),
            ['description' => 'Poznámka', 'item_kind' => 'text'],
        ], discountPercent: 10);

        $this->enableOptions($sid, unitGross: true);
        $html = $this->pdfHtml($id);
        self::assertMatchesRegularExpression('~>Cena/j</th>\s*<th class="num" style="width:[\d.]+%">Cena/j s DPH</th>\s*<th class="center nowrap vat"~u', $html);
        self::assertMatchesRegularExpression('~<td class="num nowrap">100,00</td>\s*<td class="num nowrap">121,00</td>~u', $html);
        self::assertStringContainsString('<td colspan="8">Poznámka</td>', $html);
        self::assertMatchesRegularExpression('~<tr class="discount-row">\s*<td>[^<]*</td>\s*<td></td><td></td><td></td><td></td>\s*<td class="center~u', $html, 'Slevový řádek má buňku prázdnou.');
        self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05);

        // Ceny s DPH: sloupec tiskne zadanou cenu řádku.
        $grossId = $this->createInvoice($sid, [
            ['description' => 'Brutto', 'quantity' => 3, 'unit' => 'ks', 'unit_price_without_vat' => 99.99, 'vat_rate_id' => $this->vatRateId],
        ], pricesIncludeVat: true);
        self::assertMatchesRegularExpression('~<td class="num nowrap">82,64</td>\s*<td class="num nowrap">99,99</td>~u', $this->pdfHtml($grossId));

        // Přenesená daňová povinnost: DPH se na dokladu neúčtuje, cena s DPH = cena bez DPH.
        $this->db->pdo()->prepare('UPDATE invoices SET reverse_charge = 1 WHERE id = ?')->execute([$id]);
        self::assertMatchesRegularExpression('~<td class="num nowrap">100,00</td>\s*<td class="num nowrap">100,00</td>~u', $this->pdfHtml($id));
    }

    public function testUnitPriceWithVatDoesNotChangeNonPayerTable(): void
    {
        $sid = $this->createSupplier();
        $this->db->pdo()->prepare('UPDATE supplier SET is_vat_payer = 0 WHERE id = ?')->execute([$sid]);
        $id = $this->createInvoice($sid, [$this->line('Práce')]);
        $without = $this->pdfHtml($id);

        $this->enableOptions($sid, unitGross: true);
        self::assertSame($without, $this->pdfHtml($id));
    }

    // ── rozvržení ──────────────────────────────────────────────────────────

    public function testAllColumnsTogetherKeepWidthsAndLongDescription(): void
    {
        $sid = $this->createSupplier();
        $card = $this->item($sid, 'KOD-PRILIS-DLOUHY-001');
        $this->setCardEan($card, '8590000000017');
        $this->db->pdo()->prepare('UPDATE supplier SET invoice_pdf_show_line_discount = 1 WHERE id = ?')->execute([$sid]);
        $long = 'Těsnění hlavy válce horizontálního válce, originální díl, nutná výměna při každém rozebrání motoru';
        $id = $this->createInvoice($sid, [
            $this->line($long, $card) + ['list_unit_price' => 125],
            ['description' => 'Montáž', 'item_kind' => 'text'],
        ]);

        foreach ([false, true] as $compact) {
            foreach ([false, true] as $hideGross) {
                $this->enableOptions($sid, code: true, ean: true, unitGross: true, compact: $compact, hideGross: $hideGross);
                $html = $this->pdfHtml($id);
                $label = ($compact ? 'kompaktní' : 'běžné') . ($hideGross ? ', bez S DPH' : '');
                self::assertStringContainsString('items-ld', $html, $label);
                self::assertStringContainsString('<td>' . $long . '</td>', $html, $label);
                self::assertMatchesRegularExpression('~<td class="item-code">KOD-PRILIS-DLOUHY-001<br><span[^>]*>8590000000017</span></td>~u', $html, $label);
                self::assertMatchesRegularExpression('~>Cena/j po slevě</th>\s*<th class="num" style="width:[\d.]+%">Cena/j s DPH</th>~u', $html, $label);
                self::assertStringContainsString('<td colspan="' . ($hideGross ? 10 : 11) . '">Montáž</td>', $html, $label);
                self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05, $label);
                self::assertSame(self::headerColumnCount($html), self::firstRowCellCount($html), $label);
            }
        }

        // Skutečný render mPDF se všemi sloupci doběhne a vytiskne EAN i cenu s DPH.
        $this->enableOptions($sid, code: true, ean: true, unitGross: true);
        $pdf = sys_get_temp_dir() . '/myucto-ean-' . bin2hex(random_bytes(4)) . '.pdf';
        try {
            $this->container->get(InvoicePdfRenderer::class)->renderUnsignedInvoiceOnly($id, $pdf);
            self::assertFileExists($pdf);
            self::assertStringStartsWith('%PDF', (string) file_get_contents($pdf, false, null, 0, 4));
        } finally {
            @unlink($pdf);
        }
    }

    public function testEnglishPdfLabelsNewColumns(): void
    {
        $sid = $this->createSupplier();
        $id = $this->createInvoice($sid, [$this->line('Chain', $this->item($sid, 'KOD-001'))], language: 'en');
        $this->enableOptions($sid, ean: true, unitGross: true);

        $html = $this->pdfHtml($id);
        self::assertStringContainsString('>EAN</th>', $html);
        $this->enableOptions($sid, code: true, ean: true);
        self::assertStringContainsString('>Code / EAN</th>', $this->pdfHtml($id));
        self::assertStringContainsString('>Unit price incl. VAT</th>', $html);
    }

    // ── pomocné ─────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function line(string $description, ?int $stockItemId = null, string $unit = 'ks'): array
    {
        return [
            'description' => $description,
            'quantity' => 1,
            'unit' => $unit,
            'unit_price_without_vat' => 100,
            'vat_rate_id' => $this->vatRateId,
            'stock_item_id' => $stockItemId,
        ];
    }

    /** @param list<array<string,mixed>> $items */
    private function createInvoice(
        int $supplierId,
        array $items,
        string $type = 'invoice',
        string $language = 'cs',
        float $discountPercent = 0,
        bool $pricesIncludeVat = false,
    ): int {
        $body = [
            'client_id' => $this->client($supplierId),
            'invoice_type' => $type,
            'issue_date' => '2099-06-10',
            'tax_date' => '2099-06-10',
            'due_date' => '2099-06-24',
            'currency_id' => $this->currencyIdFor($supplierId),
            'language' => $language,
            'discount_percent' => $discountPercent,
            'prices_include_vat' => $pricesIncludeVat,
            'items' => $items,
        ];
        $res = $this->container->get(CreateInvoiceAction::class)($this->request('POST', $supplierId, $body), new Response());
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return (int) $this->body($res)['id'];
    }

    /** @param array<string,mixed> $body */
    private function updateInvoice(int $supplierId, int $invoiceId, array $body): ResponseInterface
    {
        return $this->container->get(UpdateInvoiceAction::class)(
            $this->request('PUT', $supplierId, $body),
            new Response(),
            ['id' => (string) $invoiceId],
        );
    }

    private function repo(): InvoiceRepository
    {
        return $this->container->get(InvoiceRepository::class);
    }

    /** @return list<array<string,mixed>> */
    private function storedItems(int $invoiceId): array
    {
        return array_values(array_filter(
            (array) ($this->repo()->find($invoiceId)['items'] ?? []),
            static fn (array $item): bool => ($item['item_kind'] ?? 'standard') !== 'discount',
        ));
    }

    /** @return list<string|null> */
    private function eans(int $invoiceId): array
    {
        return array_map(static fn (array $item): ?string => $item['stock_item_ean'] ?? null, $this->storedItems($invoiceId));
    }

    private function setCardEan(int $stockItemId, string $ean): void
    {
        $this->db->pdo()->prepare('UPDATE stock_items SET ean = ? WHERE id = ?')->execute([$ean, $stockItemId]);
    }

    private function salesUnit(int $supplierId, int $stockItemId, string $unit, string $ean): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO stock_item_units (supplier_id, stock_item_id, unit_code, numerator, denominator, ean, is_sales_unit)
             VALUES (?, ?, ?, 10, 1, ?, 1)'
        )->execute([$supplierId, $stockItemId, $unit, $ean]);
    }

    private function markIssued(int $invoiceId): void
    {
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['FV' . random_int(10000000, 99999999), $invoiceId]);
    }

    private function enableOptions(
        int $supplierId,
        bool $code = false,
        bool $ean = false,
        bool $unitGross = false,
        bool $hideGross = false,
        bool $compact = false,
    ): void {
        $this->db->pdo()->prepare(
            'UPDATE supplier SET invoice_pdf_show_item_code = ?, invoice_pdf_show_ean = ?, invoice_pdf_show_unit_price_with_vat = ?,
                    invoice_pdf_hide_item_with_vat = ?, invoice_pdf_compact_items = ? WHERE id = ?'
        )->execute([(int) $code, (int) $ean, (int) $unitGross, (int) $hideGross, (int) $compact, $supplierId]);
    }

    private function pdfHtml(int $invoiceId): string
    {
        return $this->container->get(InvoicePdfRenderer::class)->renderHtml(
            $this->repo()->find($invoiceId),
            includeCss: false,
            includeWorkReport: false,
        );
    }

    private static function itemsTable(string $html): string
    {
        self::assertSame(1, preg_match('~<table class="items[^"]*">(.*?)</table>~s', $html, $m));
        return $m[1];
    }

    /** Součet šířek sloupců v hlavičce tabulky položek (v procentech). */
    private static function headerWidthSum(string $html): float
    {
        self::assertSame(1, preg_match('~<thead>(.*?)</thead>~s', self::itemsTable($html), $m));
        preg_match_all('~<th[^>]*style="width:([\d.]+)%"~', $m[1], $w);
        return array_sum(array_map('floatval', $w[1]));
    }

    private static function headerColumnCount(string $html): int
    {
        self::assertSame(1, preg_match('~<thead>(.*?)</thead>~s', self::itemsTable($html), $m));
        return preg_match_all('~<th[ >]~', $m[1]);
    }

    private static function firstRowCellCount(string $html): int
    {
        self::assertSame(1, preg_match('~<tbody>\s*<tr>(.*?)</tr>~s', self::itemsTable($html), $m));
        return preg_match_all('~<td[ >]~', $m[1]);
    }

    /** @param array<string,mixed>|null $body */
    private function request(string $method, int $supplierId, ?array $body): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/test')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        return $body !== null ? $request->withParsedBody($body) : $request;
    }

    /** @return array<string,mixed> */
    private function body(ResponseInterface $res): array
    {
        $res->getBody()->rewind();
        return (array) json_decode((string) $res->getBody(), true);
    }

    /** @return array<string,mixed> */
    private function read(ResponseInterface $res): array
    {
        $data = $this->body($res);
        return (array) ($data['data'] ?? $data);
    }
}
