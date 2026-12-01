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
 * Kód položky na PDF faktury a skrytý sloupec „S DPH" (migrace 2371).
 *
 * 1. Řádek se skladovou kartou nese kód karty jako snímek (`invoice_items.stock_item_code`),
 *    dokud se karta řádku nezmění. `seller_item_code` (kód z importu) zůstává beze změny
 *    a v PDF má přednost. Dobropis, kopie a konečná faktura ze zálohy přebírají snímek
 *    z původního dokladu. Řádek bez snímku dostane v PDF dnešní kód karty.
 * 2. Volby `invoice_pdf_show_item_code` a `invoice_pdf_hide_item_with_vat` jsou výchozí
 *    vypnuté a bez nich je PDF beze změny. Kód přidá první sloupec, skrytý „S DPH"
 *    uvolní šířku popisu, s kompaktními řádky se dlouhý název zkrátí na dva řádky.
 */
#[Group('integration')]
final class InvoicePdfItemCodeTest extends StockTestCase
{
    // ── snímek kódu ─────────────────────────────────────────────────────────

    public function testCardCodeSnapshotStaysUntilCardChangesAndSellerCodeIsUntouched(): void
    {
        $sid = $this->createSupplier();
        $card = $this->item($sid, 'KOD-001');
        $id = $this->createInvoice($sid, [
            $this->line('Řetěz', $card),
            $this->line('Převzatý díl') + ['seller_item_code' => 'IMP-9'],
            $this->line('Práce'),
            // API klient pošle vlastní kód i kartu: kód prodávajícího se nepřepíše.
            $this->line('Díl s kódem', $card) + ['seller_item_code' => 'VLASTNI-1'],
        ]);
        self::assertSame(['KOD-001', null, null, 'KOD-001'], $this->snapshots($id));
        self::assertSame([null, 'IMP-9', null, 'VLASTNI-1'], $this->sellerCodes($id));

        // Přejmenovaná karta snímek nemění, ani v konceptu po uložení z editoru.
        $this->renameCard($card, 'KOD-002');
        $res = $this->updateInvoice($sid, $id, ['items' => $this->storedItems($id)]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['KOD-001', null, null, 'KOD-001'], $this->snapshots($id));
        self::assertSame([null, 'IMP-9', null, 'VLASTNI-1'], $this->sellerCodes($id));

        $this->markIssued($id);
        $this->repo()->replaceItems($id, $this->storedItems($id));
        self::assertSame(['KOD-001', null, null, 'KOD-001'], $this->snapshots($id));
        $this->enableOptions($sid, code: true);
        $html = $this->pdfHtml($id);
        self::assertStringContainsString('<td class="item-code">KOD-001</td>', $html);
        self::assertStringContainsString('<td class="item-code">IMP-9</td>', $html);
        self::assertStringContainsString('<td class="item-code">VLASTNI-1</td>', $html, 'Kód prodávajícího má přednost.');

        // Řádek bez snímku (uložený před migrací): PDF vezme dnešní kód karty, uložení ho doplní.
        $this->db->pdo()->prepare('UPDATE invoice_items SET stock_item_code = NULL WHERE invoice_id = ?')->execute([$id]);
        self::assertStringContainsString('<td class="item-code">KOD-002</td>', $this->pdfHtml($id));
        $this->repo()->replaceItems($id, $this->storedItems($id));
        self::assertSame(['KOD-002', null, null, 'KOD-002'], $this->snapshots($id));
    }

    public function testSwappedOrRemovedCardRefreshesSnapshotAndKeepsImportedCode(): void
    {
        $sid = $this->createSupplier();
        $cardA = $this->item($sid, 'KARTA-A');
        $cardB = $this->item($sid, 'KARTA-B');
        $id = $this->createInvoice($sid, [
            $this->line('Díl', $cardA),
            $this->line('Druhý díl', $cardA),
            $this->line('Převzatý díl') + ['seller_item_code' => 'IMP-9'],
        ]);

        // Koncept: výměna karty, odebrání karty, dodatečně přiřazená karta převzatému řádku.
        $items = $this->storedItems($id);
        $items[0]['stock_item_id'] = $cardB;
        $items[1]['stock_item_id'] = null;
        $items[2]['stock_item_id'] = $cardB;
        $res = $this->updateInvoice($sid, $id, ['items' => $items]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['KARTA-B', null, 'KARTA-B'], $this->snapshots($id));
        self::assertSame([null, null, 'IMP-9'], $this->sellerCodes($id), 'Kód z importu zůstává.');

        // Vystavený doklad (úprava s force).
        $this->markIssued($id);
        $items = $this->storedItems($id);
        $items[0]['stock_item_id'] = $cardA;
        $items[2]['stock_item_id'] = null;
        $this->repo()->replaceItems($id, $items);
        self::assertSame(['KARTA-A', null, null], $this->snapshots($id));
        self::assertSame([null, null, 'IMP-9'], $this->sellerCodes($id));
    }

    public function testCreditNoteCloneAndFinalInvoiceCarrySnapshotOfOriginalDocument(): void
    {
        $sid = $this->createSupplier(autoIssue: false);
        $card = $this->item($sid, 'HELMA-01');
        $invoiceId = $this->createInvoice($sid, [$this->line('Helma', $card)]);
        $this->markIssued($invoiceId);
        $this->renameCard($card, 'HELMA-02');

        $res = $this->container->get(CancelInvoiceAction::class)(
            $this->request('POST', $sid, ['mode' => 'credit_note', 'reason' => 'Vrácení']),
            new Response(),
            ['id' => (string) $invoiceId],
        );
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $creditId = (int) $this->body($res)['credit_note_id'];
        self::assertSame(['HELMA-01'], $this->snapshots($creditId), 'Dobropis');

        $cloneId = $this->container->get(BulkReissueAction::class)->cloneOne($invoiceId, '2099-06-20', false, $this->userId);
        self::assertSame(['HELMA-01'], $this->snapshots($cloneId), 'Kopie faktury');
        // Uložení kopie z editoru snímek původního dokladu drží.
        $res = $this->updateInvoice($sid, $cloneId, ['items' => $this->storedItems($cloneId)]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['HELMA-01'], $this->snapshots($cloneId), 'Kopie faktury po uložení');

        $proformaId = $this->createInvoice($sid, [$this->line('Helma', $card)], 'proforma');
        $this->markIssued($proformaId);
        $this->renameCard($card, 'HELMA-03');
        $finalId = $this->container->get(FinalFromProformaCreator::class)->create($proformaId, $this->userId);
        self::assertSame(['HELMA-02'], $this->snapshots($finalId), 'Konečná faktura ze zálohy');
    }

    // ── nastavení ───────────────────────────────────────────────────────────

    public function testOptionsAreOffByDefaultAndRoundTripThroughSettings(): void
    {
        $sid = $this->createSupplier();
        $settings = $this->container->get(SettingsAction::class);
        $request = $this->request('PUT', $sid, null);

        $before = $this->read($settings->getSupplier($request, new Response()));
        self::assertFalse($before['invoice_pdf_show_item_code']);
        self::assertFalse($before['invoice_pdf_hide_item_with_vat']);

        $res = $settings->updateSupplier($request->withParsedBody([
            'invoice_pdf_show_item_code' => true,
            'invoice_pdf_hide_item_with_vat' => true,
        ]), new Response());
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $after = $this->read($settings->getSupplier($request, new Response()));
        self::assertTrue($after['invoice_pdf_show_item_code']);
        self::assertTrue($after['invoice_pdf_hide_item_with_vat']);
    }

    // ── PDF ─────────────────────────────────────────────────────────────────

    public function testWithoutOptionsPdfHasNoCodeColumnAndKeepsGrossColumn(): void
    {
        $sid = $this->createSupplier();
        $id = $this->createInvoice($sid, [$this->line('Řetěz', $this->item($sid, 'KOD-001'))]);

        $html = $this->pdfHtml($id);
        self::assertStringNotContainsString('item-code', $html);
        self::assertStringNotContainsString('>Kód<', $html);
        self::assertStringContainsString('<th style="width:30%">Popis</th>', $html);
        self::assertStringContainsString('>S DPH</th>', $html);
    }

    public function testCodeColumnComesFirstAndHiddenGrossColumnWidensDescription(): void
    {
        $sid = $this->createSupplier();
        $id = $this->createInvoice($sid, [
            $this->line('Řetěz', $this->item($sid, 'KOD-001')),
            ['description' => 'Montáž na místě', 'item_kind' => 'text'],
            $this->line('Práce'),
        ]);

        $this->enableOptions($sid, code: true);
        $html = $this->pdfHtml($id);
        self::assertMatchesRegularExpression('~<tr>\s*<th class="nowrap" style="width:13%">Kód</th>\s*<th style="width:24%">Popis</th>~u', $html);
        self::assertMatchesRegularExpression('~<tr>\s*<td class="item-code">KOD-001</td>\s*<td>Řetěz</td>~u', $html);
        self::assertStringContainsString('<td class="item-code"></td>', $html, 'Řádek bez karty má prázdný kód.');
        self::assertStringContainsString('<td colspan="8">Montáž na místě</td>', $html);
        self::assertStringContainsString('>S DPH</th>', $html);
        self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05);

        $this->enableOptions($sid, code: true, hideGross: true);
        $html = $this->pdfHtml($id);
        self::assertStringNotContainsString('>S DPH</th>', $html);
        self::assertStringNotContainsString('<td class="num nowrap">121,00</td>', $html, 'Řádek netiskne cenu s DPH.');
        self::assertStringContainsString('<th style="width:34%">Popis</th>', $html);
        self::assertStringContainsString('<td colspan="7">Montáž na místě</td>', $html);
        self::assertMatchesRegularExpression('~Celkem.*?242,00~su', $html, 'Součet s DPH zůstává.');
        self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05);

        $this->enableOptions($sid, hideGross: true);
        $html = $this->pdfHtml($id);
        self::assertStringNotContainsString('>Kód<', $html);
        self::assertStringContainsString('<th style="width:47%">Popis</th>', $html);
    }

    public function testCompactRowsWithCodeClampLongDescriptionToTwoLines(): void
    {
        $sid = $this->createSupplier();
        $long = 'Těsnění hlavy válce horizontálního válce, originální díl, nutná výměna při každém rozebrání motoru';
        $id = $this->createInvoice($sid, [$this->line($long, $this->item($sid, 'KOD-001'))]);

        $this->enableOptions($sid, code: true, hideGross: true, compact: true);
        $html = $this->pdfHtml($id);
        self::assertStringContainsString('<table class="items items-compact">', $html);
        self::assertSame(1, preg_match('~<td>(Těsnění hlavy[^<]*…)</td>~u', $html, $m), 'Dlouhý název je zkrácený.');
        self::assertStringStartsWith(mb_substr($m[1], 0, -1), $long);
        self::assertEqualsWithDelta(100.0, self::headerWidthSum($html), 0.05);

        // S výrobním číslem (VIN) za názvem se název zkrátí na jeden řádek.
        $invoice = $this->repo()->find($id);
        $invoice['items'][0]['tracking_allocations'] = [['serial_number' => 'ZDM1BBBW0RB012345']];
        $withVin = $this->container->get(InvoicePdfRenderer::class)->renderHtml($invoice, includeCss: false, includeWorkReport: false);
        self::assertSame(1, preg_match('~<td>(Těsnění hlavy[^<]*…)<span~u', $withVin, $vin), 'Název před VIN je zkrácený.');
        self::assertStringStartsWith(mb_substr($vin[1], 0, -1), $m[1]);
        self::assertLessThan(mb_strlen($m[1]), mb_strlen($vin[1]));
        self::assertStringContainsString('ZDM1BBBW0RB012345', $withVin);

        // Bez kódu kompaktní řádky název nezkracují (chování #253 beze změny).
        $this->enableOptions($sid, compact: true);
        self::assertStringContainsString('<td>' . $long . '</td>', $this->pdfHtml($id));
    }

    public function testEnglishPdfLabelsCodeColumn(): void
    {
        $sid = $this->createSupplier();
        $id = $this->createInvoice($sid, [$this->line('Chain', $this->item($sid, 'KOD-001'))], language: 'en');
        $this->enableOptions($sid, code: true);

        self::assertStringContainsString('>Code</th>', $this->pdfHtml($id));
    }

    public function testHiddenGrossColumnDoesNotChangeNonPayerTable(): void
    {
        $sid = $this->createSupplier();
        $this->db->pdo()->prepare('UPDATE supplier SET is_vat_payer = 0 WHERE id = ?')->execute([$sid]);
        $id = $this->createInvoice($sid, [$this->line('Práce')]);
        $without = $this->pdfHtml($id);

        $this->enableOptions($sid, hideGross: true);
        self::assertSame($without, $this->pdfHtml($id));
    }

    // ── pomocné ─────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function line(string $description, ?int $stockItemId = null): array
    {
        return [
            'description' => $description,
            'quantity' => 1,
            'unit' => 'ks',
            'unit_price_without_vat' => 100,
            'vat_rate_id' => $this->vatRateId,
            'stock_item_id' => $stockItemId,
        ];
    }

    /** @param list<array<string,mixed>> $items */
    private function createInvoice(int $supplierId, array $items, string $type = 'invoice', string $language = 'cs'): int
    {
        $body = [
            'client_id' => $this->client($supplierId),
            'invoice_type' => $type,
            'issue_date' => '2099-06-10',
            'tax_date' => '2099-06-10',
            'due_date' => '2099-06-24',
            'currency_id' => $this->currencyIdFor($supplierId),
            'language' => $language,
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
        return array_values((array) ($this->repo()->find($invoiceId)['items'] ?? []));
    }

    /** @return list<string|null> */
    private function snapshots(int $invoiceId): array
    {
        return array_map(static fn (array $item): ?string => $item['stock_item_code'] ?? null, $this->storedItems($invoiceId));
    }

    /** @return list<string|null> */
    private function sellerCodes(int $invoiceId): array
    {
        return array_map(static fn (array $item): ?string => $item['seller_item_code'] ?? null, $this->storedItems($invoiceId));
    }

    private function renameCard(int $stockItemId, string $sku): void
    {
        $this->db->pdo()->prepare('UPDATE stock_items SET sku = ? WHERE id = ?')->execute([$sku, $stockItemId]);
    }

    private function markIssued(int $invoiceId): void
    {
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['FV' . random_int(10000000, 99999999), $invoiceId]);
    }

    private function enableOptions(int $supplierId, bool $code = false, bool $hideGross = false, bool $compact = false): void
    {
        $this->db->pdo()->prepare(
            'UPDATE supplier SET invoice_pdf_show_item_code = ?, invoice_pdf_hide_item_with_vat = ?, invoice_pdf_compact_items = ? WHERE id = ?'
        )->execute([(int) $code, (int) $hideGross, (int) $compact, $supplierId]);
    }

    private function pdfHtml(int $invoiceId): string
    {
        return $this->container->get(InvoicePdfRenderer::class)->renderHtml(
            $this->repo()->find($invoiceId),
            includeCss: false,
            includeWorkReport: false,
        );
    }

    /** Součet šířek sloupců v hlavičce tabulky položek (v procentech). */
    private static function headerWidthSum(string $html): float
    {
        self::assertSame(1, preg_match('~<table class="items[^"]*">\s*<thead>(.*?)</thead>~s', $html, $m));
        preg_match_all('~<th[^>]*style="width:([\d.]+)%"~', $m[1], $w);
        return array_sum(array_map('floatval', $w[1]));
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
