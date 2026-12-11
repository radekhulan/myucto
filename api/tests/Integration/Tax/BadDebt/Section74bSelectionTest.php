<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\BadDebt;

use MyInvoice\Action\Report\Section74bAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Report\DphBookBuilder;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Tax\BadDebt\Section74bException;
use MyInvoice\Service\Tax\BadDebt\Section74bService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * § 74b: výběr dokladů k zaevidování a oprava provedená mimo MyÚčto.
 *
 * Náhled je kumulativní, takže za listopad nese i doklady, u kterých lhůta uplynula dřív
 * a korekce v evidenci chybí (u převzatých firem typicky už vykázaná v původním systému).
 * Chrání: období uplynutí lhůty na řádku, výchozí výběr (jen zvolené období a obnovy),
 * zaevidování jen vybraných dokladů, odmítnutí zastaralého výběru (422, ne 500), označení
 * „opraveno mimo MyÚčto" mimo DPHDP3/KH/Knihu DPH s běžnou pozdější obnovou, vrácení
 * označení a hranici firmy.
 *
 * Každý test má vlastní izolovanou firmu, vše v transakci s rollbackem.
 */
#[Group('integration')]
final class Section74bSelectionTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private Connection $db;
    private PDO $pdo;
    private Section74bService $service;
    private bool $inTx = false;

    private int $sourceSupplierId = 0;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $vendorId = 0;
    private int $currencyId = 0;
    private int $czId = 0;
    private int $rate21Id = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 5) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->service = $this->container->get(Section74bService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $this->pdo = $this->db->pdo();
        $this->sourceSupplierId = (int) ($this->pdo->query('SELECT id FROM supplier WHERE is_vat_payer = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->czId       = (int) ($this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $this->rate21Id   = (int) ($this->pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if (in_array(0, [$this->sourceSupplierId, $this->userId, $this->currencyId, $this->czId, $this->rate21Id], true)) {
            $this->markTestSkipped('Chybí základní data v DB (plátce DPH, uživatel, CZK, CZ, sazba 21 %).');
        }

        $this->pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $this->sourceSupplierId);
        $this->vendorId = $this->vendor($this->supplierId, 'Dodavatel výběr § 74b', 'CZ74747401');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->db->close();
        }
    }

    // ── náhled: období uplynutí lhůty a výchozí výběr ─────────────────────────

    public function testPreviewMarksLapsePeriodAndCatchUpRows(): void
    {
        $current = $this->invoice('PF-MAY', '2026-05-15');
        $older   = $this->invoice('PF-APR', '2026-04-10');

        $rows = $this->rows(2026, 11);

        self::assertSame('2026-11', $rows[$current]['lapse_period']);
        self::assertTrue($rows[$current]['lapsed_in_period']);
        self::assertFalse($rows[$current]['catch_up']);
        self::assertTrue($rows[$current]['selected_by_default']);
        self::assertNull($rows[$current]['external_mark']);

        self::assertSame('2026-10', $rows[$older]['lapse_period']);
        self::assertFalse($rows[$older]['lapsed_in_period']);
        self::assertTrue($rows[$older]['catch_up'], 'Neopravený doklad s dřívější lhůtou je dorovnání do dřívějšího období.');
        self::assertFalse($rows[$older]['selected_by_default']);
        self::assertSame('reduction', $rows[$older]['movement']);
    }

    public function testRestorationIsSelectedByDefaultEvenWithOlderLapse(): void
    {
        $id = $this->invoice('PF-PAID', '2026-03-10');
        $this->service->recordAging($this->supplierId, 2026, 9, $this->userId);
        $this->pay($id, 12100.0, '2026-11-05');

        $row = $this->rows(2026, 11)[$id];
        self::assertSame('restoration', $row['movement']);
        self::assertSame('2026-09', $row['lapse_period']);
        self::assertFalse($row['lapsed_in_period']);
        self::assertFalse($row['catch_up']);
        self::assertTrue($row['selected_by_default'], 'Obnova patří vždy do běžného období.');
    }

    public function testLapsePeriodUsesThreeMonthsForSuppliesFrom2027(): void
    {
        $id = $this->invoice('PF-2027', '2027-01-20', taxDate: '2027-01-05');
        $legacy = $this->invoice('PF-2026-12', '2027-01-20', taxDate: '2026-12-20');

        $april = $this->rows(2027, 4);
        self::assertSame('2027-04', $april[$id]['lapse_period']);
        self::assertTrue($april[$id]['lapsed_in_period']);
        self::assertArrayNotHasKey($legacy, $april, 'Plnění z roku 2026 má dál šestiměsíční lhůtu.');

        $may = $this->rows(2027, 5);
        self::assertSame('2027-04', $may[$id]['lapse_period']);
        self::assertTrue($may[$id]['catch_up']);

        self::assertSame('2027-07', $this->rows(2027, 7)[$legacy]['lapse_period']);
    }

    // ── zaevidování: jen vybrané doklady, výchozí výběr bez pole ──────────────

    public function testRecordWritesOnlySelectedInvoices(): void
    {
        $current = $this->invoice('PF-MAY', '2026-05-15');
        $older   = $this->invoice('PF-APR', '2026-04-10');

        $result = $this->service->recordAging($this->supplierId, 2026, 11, $this->userId, [$older]);

        self::assertSame(1, $result['recorded']);
        self::assertSame(2100.0, $result['recorded_totals']['reduction']);
        self::assertSame([$older => 2100.0], $this->ledger());
        $after = $this->indexRows($result['rows']);
        self::assertSame('reduction', $after[$current]['movement'], 'Nevybraný doklad zůstává v náhledu k zaevidování.');
        self::assertNull($after[$older]['movement']);
    }

    public function testRecordWithoutSelectionRecordsOnlyCurrentPeriodAndRestorations(): void
    {
        $current = $this->invoice('PF-MAY', '2026-05-15');
        $older   = $this->invoice('PF-APR', '2026-04-10');
        $paid    = $this->invoice('PF-PAID', '2026-03-10');
        $this->service->recordAging($this->supplierId, 2026, 9, $this->userId);
        $this->pay($paid, 12100.0, '2026-11-05');

        $result = $this->service->recordAging($this->supplierId, 2026, 11, $this->userId);

        self::assertSame(2, $result['recorded']);
        self::assertSame([$current => 2100.0, $paid => 0.0], $this->ledger());
        self::assertArrayNotHasKey($older, $this->ledger(), 'Dorovnání do dřívějšího období se bez výběru neeviduje.');
        self::assertTrue($this->indexRows($result['rows'])[$older]['catch_up']);
    }

    public function testRecordRejectsIdsOutsideCurrentPreview(): void
    {
        $current = $this->invoice('PF-MAY', '2026-05-15');
        $notAged = $this->invoice('PF-JUN', '2026-06-15');

        try {
            $this->service->recordAging($this->supplierId, 2026, 11, $this->userId, [$current, $notAged]);
            self::fail('Doklad mimo náhled musí výběr odmítnout.');
        } catch (Section74bException $e) {
            self::assertSame('s74b_selection_stale', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
            self::assertSame([$notAged], $e->details['invalid_ids']);
        }
        self::assertSame([], $this->ledger(), 'Odmítnutý výběr nezapíše ani platné doklady.');
    }

    public function testRecordActionReturns422ForInvalidSelection(): void
    {
        $current = $this->invoice('PF-MAY', '2026-05-15');
        $action = $this->container->get(Section74bAction::class);

        $stale = $this->call($action, 'record', ['year' => 2026, 'month' => 11, 'purchase_invoice_ids' => [$current, 999999999]]);
        self::assertSame(422, $stale['status']);
        self::assertSame('s74b_selection_stale', $stale['body']['error']['code']);
        self::assertSame([999999999], $stale['body']['error']['invalid_ids']);

        foreach ([[], 'abc', ['x'], [0], [-3], ['a' => $current]] as $bad) {
            $res = $this->call($action, 'record', ['year' => 2026, 'month' => 11, 'purchase_invoice_ids' => $bad]);
            self::assertSame(422, $res['status'], 'Neplatný seznam id: ' . json_encode($bad));
        }
        self::assertSame([], $this->ledger());

        $ok = $this->call($action, 'record', ['year' => 2026, 'month' => 11, 'purchase_invoice_ids' => [(string) $current]]);
        self::assertSame(200, $ok['status']);
        self::assertSame(1, $ok['body']['recorded']);
    }

    // ── opraveno mimo MyÚčto ──────────────────────────────────────────────────

    public function testExternalMarkSuppressesOfferButStaysOutOfReturns(): void
    {
        $older = $this->invoice('PF-APR', '2026-04-10');

        $result = $this->service->markExternal($this->supplierId, 2026, 11, [$older], 'Opraveno v původním systému', $this->userId);

        self::assertSame(1, $result['marked']);
        $row = $this->indexRows($result['rows'])[$older];
        self::assertNull($row['movement'], 'Označený doklad se už k evidenci nenabízí.');
        self::assertSame(2100.0, $row['net_corrected']);
        self::assertSame('2026-10', $row['external_mark']['period'], 'Označení patří do období uplynutí lhůty.');
        self::assertSame('Opraveno v původním systému', $row['external_mark']['note']);

        foreach ([[2026, 10], [2026, 11]] as [$y, $m]) {
            $lines = $this->service->periodCorrectionLines($this->supplierId, $y, $m);
            self::assertSame([], $lines['invoices'], "Označení mimo MyÚčto nesmí do přiznání ani KH za {$m}/{$y}.");
            self::assertSame(0.0, $lines['opr_dluz']);
        }
        self::assertSame([], $this->s74bBookRows(2026, 10), 'Označení mimo MyÚčto nesmí do Knihy DPH.');

        $log = $this->pdo->prepare("SELECT supplier_id, entity_type, entity_id FROM activity_log WHERE action = 'tax.s74b_external_marked' AND entity_id = ?");
        $log->execute([$older]);
        self::assertSame(
            ['supplier_id' => $this->supplierId, 'entity_type' => 'purchase_invoice', 'entity_id' => $older],
            array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $log->fetch(PDO::FETCH_ASSOC) ?: []),
        );
    }

    public function testPaymentAfterExternalMarkYieldsReportedRestoration(): void
    {
        $older = $this->invoice('PF-APR', '2026-04-10');
        $this->service->markExternal($this->supplierId, 2026, 11, [$older], null, $this->userId);
        $this->pay($older, 12100.0, '2026-12-03');

        $row = $this->rows(2026, 12)[$older];
        self::assertSame('restoration', $row['movement']);
        self::assertSame(-2100.0, $row['delta']);
        self::assertTrue($row['selected_by_default']);

        $this->service->recordAging($this->supplierId, 2026, 12, $this->userId);
        $lines = $this->service->periodCorrectionLines($this->supplierId, 2026, 12);
        self::assertCount(1, $lines['invoices']);
        self::assertSame('restoration', $lines['invoices'][0]['movement']);
        self::assertSame(2100.0, $lines['invoices'][0]['vat21'], 'Obnova po opravě mimo MyÚčto se vykazuje běžně (ř. 40 kladně).');
        self::assertSame(-2100.0, $lines['opr_dluz']);
        $book = $this->s74bBookRows(2026, 12);
        self::assertCount(1, $book);
        self::assertSame(2100.0, round((float) $book[0]['vat'], 2));
    }

    public function testExternalMarkLeavesDphdp3AndKhUntouched(): void
    {
        $older = $this->invoice('PF-APR', '2026-04-10');
        $dphdp3 = $this->container->get(DphPriznaniBuilder::class);
        $kh = $this->container->get(KontrolniHlaseniBuilder::class);
        $dphBefore = $this->dphAttrs($dphdp3->build($this->supplierId, 2026, 10, 'monthly'));
        $khBefore = $kh->build($this->supplierId, 2026, 10)['xml'];

        $this->service->markExternal($this->supplierId, 2026, 11, [$older], null, $this->userId);

        self::assertSame($dphBefore, $this->dphAttrs($dphdp3->build($this->supplierId, 2026, 10, 'monthly')));
        self::assertSame(self::withoutVolatile($khBefore), self::withoutVolatile($kh->build($this->supplierId, 2026, 10)['xml']));

        // Pozitivní kontrola: běžné zaevidování téhož dokladu by přiznání za říjen změnilo.
        $this->undoLatest($older);
        $this->service->recordAging($this->supplierId, 2026, 10, $this->userId);
        self::assertNotSame($dphBefore, $this->dphAttrs($dphdp3->build($this->supplierId, 2026, 10, 'monthly')));
    }

    public function testExternalMarkRejectsRestorationRows(): void
    {
        $paid = $this->invoice('PF-PAID', '2026-03-10');
        $this->service->recordAging($this->supplierId, 2026, 9, $this->userId);
        $this->pay($paid, 12100.0, '2026-11-05');

        try {
            $this->service->markExternal($this->supplierId, 2026, 11, [$paid], null, $this->userId);
            self::fail('Obnovu nelze označit jako opravenou mimo MyÚčto.');
        } catch (Section74bException $e) {
            self::assertSame('s74b_external_restoration', $e->errorCode);
            self::assertSame([$paid], $e->details['invalid_ids']);
        }
    }

    public function testUndoExternalMarkReturnsDocumentToOffer(): void
    {
        $older = $this->invoice('PF-APR', '2026-04-10');
        $this->service->markExternal($this->supplierId, 2026, 11, [$older], null, $this->userId);
        $markId = (int) $this->rows(2026, 11)[$older]['external_mark']['id'];

        $action = $this->container->get(Section74bAction::class);
        $res = $this->call($action, 'undoExternal', [], ['id' => (string) $markId], 'DELETE');
        self::assertSame(200, $res['status']);
        self::assertSame($markId, $res['body']['deleted']);

        $row = $this->rows(2026, 11)[$older];
        self::assertSame('reduction', $row['movement']);
        self::assertTrue($row['catch_up']);
        self::assertSame([], $this->ledger());
        $log = $this->pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE action = 'tax.s74b_external_unmarked' AND entity_id = ? AND supplier_id = ?");
        $log->execute([$older, $this->supplierId]);
        self::assertSame(1, (int) $log->fetchColumn());
    }

    public function testUndoExternalMarkBlockedByLaterMovementAndForRecordedCorrection(): void
    {
        $older = $this->invoice('PF-APR', '2026-04-10');
        $this->service->markExternal($this->supplierId, 2026, 11, [$older], null, $this->userId);
        $markId = (int) $this->rows(2026, 11)[$older]['external_mark']['id'];
        $this->pay($older, 12100.0, '2026-12-03');
        $this->service->recordAging($this->supplierId, 2026, 12, $this->userId);

        $action = $this->container->get(Section74bAction::class);
        $later = $this->call($action, 'undoExternal', [], ['id' => (string) $markId], 'DELETE');
        self::assertSame(409, $later['status']);
        self::assertSame('s74b_external_has_later_movement', $later['body']['error']['code']);

        $recorded = (int) $this->pdo->query('SELECT MAX(id) FROM vat_s74b_corrections WHERE supplier_id = ' . $this->supplierId)->fetchColumn();
        $notExternal = $this->call($action, 'undoExternal', [], ['id' => (string) $recorded], 'DELETE');
        self::assertSame(422, $notExternal['status']);
        self::assertSame('s74b_not_external', $notExternal['body']['error']['code']);
        self::assertCount(2, $this->ledgerRows());
    }

    // ── hranice firmy ─────────────────────────────────────────────────────────

    public function testForeignTenantCannotRecordMarkOrUndo(): void
    {
        $own = $this->invoice('PF-OWN', '2026-04-10');
        $otherSupplier = $this->createIsolatedSupplier($this->pdo, $this->sourceSupplierId);
        $otherVendor = $this->vendor($otherSupplier, 'Cizí dodavatel', 'CZ74747402');
        $foreign = $this->invoice('PF-FOREIGN', '2026-04-10', supplierId: $otherSupplier, vendorId: $otherVendor);
        $this->service->markExternal($otherSupplier, 2026, 11, [$foreign], null, $this->userId);
        $foreignMark = (int) $this->pdo->query('SELECT id FROM vat_s74b_corrections WHERE supplier_id = ' . $otherSupplier)->fetchColumn();

        self::assertArrayNotHasKey($foreign, $this->rows(2026, 11), 'Náhled nese jen doklady vlastní firmy.');

        $action = $this->container->get(Section74bAction::class);
        foreach (['record', 'markExternal'] as $method) {
            $res = $this->call($action, $method, ['year' => 2026, 'month' => 11, 'purchase_invoice_ids' => [$foreign]]);
            self::assertSame(422, $res['status'], "{$method} s cizím dokladem");
            self::assertSame([$foreign], $res['body']['error']['invalid_ids']);
        }
        $undo = $this->call($action, 'undoExternal', [], ['id' => (string) $foreignMark], 'DELETE');
        self::assertSame(404, $undo['status']);

        self::assertSame([], $this->ledger(), 'Do vlastní evidence se nic nezapsalo.');
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM vat_s74b_corrections WHERE supplier_id = ?');
        $count->execute([$otherSupplier]);
        self::assertSame(1, (int) $count->fetchColumn(), 'Cizí označení zůstalo netknuté.');

        // Pozitivní kontrola: vlastní doklad týmž voláním projde.
        $ok = $this->call($action, 'markExternal', ['year' => 2026, 'month' => 11, 'purchase_invoice_ids' => [$own], 'note' => 'POHODA']);
        self::assertSame(200, $ok['status']);
        self::assertSame(1, $ok['body']['marked']);
    }

    // ── pomocné ───────────────────────────────────────────────────────────────

    private function vendor(int $supplierId, string $name, string $dic): int
    {
        $this->pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, ?, "v@example.com", "cs", ?, 0, 1)'
        )->execute([$supplierId, $name, $this->czId, $dic, $this->currencyId]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Neuhrazená přijatá faktura 10 000 + 2 100 DPH (21 %). */
    private function invoice(string $number, string $dueDate, ?string $taxDate = null, ?int $supplierId = null, ?int $vendorId = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, reverse_charge, vendor_snapshot,
                 total_without_vat, total_vat, total_with_vat, advance_paid_amount,
                 status, vat_classification_code, vat_deduction, vat_deduction_percent, created_by)
             VALUES (?, ?, ?, "invoice", ?, ?, ?, ?, ?, 0, "{}", 10000, 2100, 12100, 0, "received", "40", "full", 100, ?)'
        )->execute([
            $supplierId ?? $this->supplierId, $vendorId ?? $this->vendorId, $number,
            $taxDate ?? $dueDate, $taxDate ?? $dueDate, $dueDate, $taxDate ?? $dueDate,
            $this->currencyId, $this->userId,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat,
                 order_index, vat_classification_code)
             VALUES (?, "Plnění 21 %", 1, "ks", 10000, ?, 21, 10000, 2100, 12100, 0, "40")'
        )->execute([$id, $this->rate21Id]);
        return $id;
    }

    private function pay(int $invoiceId, float $amount, string $paidAt): void
    {
        $this->pdo->prepare('UPDATE purchase_invoices SET advance_paid_amount = ?, paid_at = ? WHERE id = ?')
            ->execute([$amount, $paidAt, $invoiceId]);
    }

    private function undoLatest(int $invoiceId): void
    {
        $id = (int) $this->rows(2026, 11)[$invoiceId]['external_mark']['id'];
        $this->service->undoExternal($this->supplierId, $id, $this->userId);
    }

    /** @return array<int,array<string,mixed>> */
    private function rows(int $year, int $month): array
    {
        return $this->indexRows($this->service->previewAging($this->supplierId, $year, $month)['rows']);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function indexRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['purchase_invoice_id']] = $r;
        }
        return $out;
    }

    /** @return array<int,float> čistá korekce v evidenci per doklad firmy */
    private function ledger(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT purchase_invoice_id, SUM(CASE WHEN movement = 'reduction' THEN vat_amount ELSE -vat_amount END)
               FROM vat_s74b_corrections WHERE supplier_id = ? GROUP BY purchase_invoice_id ORDER BY purchase_invoice_id"
        );
        $stmt->execute([$this->supplierId]);
        return array_map(static fn ($v) => round((float) $v, 2), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return list<array<string,mixed>> */
    private function ledgerRows(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM vat_s74b_corrections WHERE supplier_id = ? ORDER BY id');
        $stmt->execute([$this->supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> řádky Knihy DPH z evidence § 74b */
    private function s74bBookRows(int $year, int $month): array
    {
        $book = $this->container->get(DphBookBuilder::class)->build($this->supplierId, $year, $month, 'monthly');
        return self::bookRows($book);
    }

    /**
     * @param array<mixed> $node
     * @return list<array<string,mixed>>
     */
    private static function bookRows(array $node): array
    {
        $out = [];
        if (isset($node['description']) && is_string($node['description'])
            && str_starts_with($node['description'], 'Oprava odpočtu §74b')) {
            $out[] = $node;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                array_push($out, ...self::bookRows($child));
            }
        }
        return $out;
    }

    /** @return array<string,string> atributy Veta3/Veta4 přiznání */
    private function dphAttrs(array $result): array
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML((string) $result['xml']));
        $out = [];
        foreach (['Veta3', 'Veta4'] as $tag) {
            $el = $dom->getElementsByTagName($tag)->item(0);
            if ($el instanceof \DOMElement) {
                foreach ($el->attributes as $attr) {
                    $out[$tag . '.' . $attr->name] = $attr->value;
                }
            }
        }
        return $out;
    }

    private static function withoutVolatile(string $xml): string
    {
        return (string) preg_replace('/\s(d_poddp|c_jed_vyzvy)="[^"]*"/', '', $xml);
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $args
     * @return array{status:int, body:array<string,mixed>}
     */
    private function call(Section74bAction $action, string $method, array $body, array $args = [], string $httpMethod = 'POST'): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($httpMethod, '/api/reports/s74b')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withParsedBody($body);
        $response = $args === []
            ? $action->{$method}($request, new Psr7Response())
            : $action->{$method}($request, new Psr7Response(), $args);
        $response->getBody()->rewind();
        return [
            'status' => $response->getStatusCode(),
            'body'   => (array) json_decode((string) $response->getBody(), true),
        ];
    }
}
