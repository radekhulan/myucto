<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use MyInvoice\Service\Accounting\DocumentEntryNumber;
use MyInvoice\Service\Pdf\AccountingDocumentPdfRenderer;
use MyInvoice\Action\Accounting\JournalForDocumentAction;
use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\DocumentAutoPoster;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Co účetní vidí na zálohové faktuře a na konečné faktuře, která ji vyúčtovává. Prázdná
 * sekce Zaúčtování u zálohy a „uhrazeno, ale nezaúčtováno" u konečné faktury vedly
 * k dojmu, že se nic nezaúčtovalo, a k přesunu platby zálohy na konečnou fakturu.
 */
#[Group('integration')]
final class PurchaseAdvanceDetailTest extends BankPostingTestCase
{
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vatRateId = (int) ($this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->vatRateId === 0) {
            self::markTestSkipped('Chybí vat_rates v DB.');
        }
    }

    public function testAdvancePostingSectionShowsPaymentAndFinalSettlement(): void
    {
        [$advance, $final] = $this->pair('DET-1');
        $unpaid = array_column($this->postingItems($advance), 'relation');
        self::assertSame(['advance_final'], $unpaid,
            'Nezaplacená záloha nemá úhradový zápis (FE ukáže „zaúčtuje se při úhradě"), jen konečnou fakturu.');

        $tx = $this->payAdvance($advance);
        $items = $this->postingItems($advance);
        $relations = array_map(static fn (array $e): string => $e['source_type'] . ':' . $e['relation'], $items);
        sort($relations);
        self::assertSame(['bank:advance_payment', 'purchase_invoice:advance_final'], $relations);
        foreach ($items as $e) {
            if ($e['source_type'] === 'bank') {
                self::assertSame($tx, (int) $e['source_id']);
                $codes = array_column($e['lines'], 'account_code');
                self::assertContains('314', $codes, 'Úhrada zálohy na 314.');
            }
        }

        $own = $this->postingItems($final);
        self::assertCount(1, $own);
        self::assertSame('own', $own[0]['relation']);
    }

    /**
     * Účetní doklad zálohy tiskne jen úhradu zálohy. Zápis konečné faktury nese náklad jiného
     * dokladu (u dotace by vypadal jako dvojí doložení), proto jen poznámka s jeho číslem.
     */
    public function testAccountingDocumentOfAdvancePrintsOnlyPaymentAndNotesFinalInvoice(): void
    {
        [$advance, $final] = $this->pair('UD-ADV');
        $service = $this->container->get(AccountingDocumentService::class);
        $finalNo = (string) $this->db->pdo()->query(
            "SELECT document_no FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = {$final} AND reversed_by IS NULL"
        )->fetchColumn();
        self::assertNotSame('', $finalNo, 'Předpoklad: konečná faktura je zaúčtovaná.');

        $unpaid = $service->build($this->supplierId, 'purchase_invoice', $advance);
        self::assertSame([], $unpaid['entries'], 'Nezaplacená záloha nemá úhradu; náklad konečné faktury se netiskne.');
        self::assertSame([$finalNo], $unpaid['advance_finals']);
        $html = $this->container->get(AccountingDocumentPdfRenderer::class)->html($unpaid);
        self::assertStringContainsString('Náklad zaúčtovala konečná faktura (zápis ' . $finalNo . ')', $html);
        self::assertStringNotContainsString('Doklad není zaúčtován v deníku.', $html);

        $this->payAdvance($advance);
        $paid = $service->build($this->supplierId, 'purchase_invoice', $advance);
        self::assertSame(['Úhrada zálohy'], array_column($paid['entries'], 'label'));
        self::assertContains('314', array_column($paid['entries'][0]['lines'], 'account_code'));
        self::assertSame([$finalNo], $paid['advance_finals']);
    }

    /**
     * Jedna platba za dvě zálohy: řádek zápisu nenese vazbu na zálohu, tisk proto ukáže
     * celý zápis a vyjmenuje druhou zálohu, aby součet celé platby nikoho nemátl.
     */
    public function testAccountingDocumentOfAdvancePaidTogetherWithOtherNamesOtherDocument(): void
    {
        [$first] = $this->pair('UD-SH1');
        [$second] = $this->pair('UD-SH2');
        [$third] = $this->pair('UD-SH4');
        // Třetí záloha bez našeho čísla i čísla dodavatele: v poznámce nesmí být interní id.
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET varsymbol = NULL, vendor_invoice_number = '' WHERE id = ?")->execute([$third]);
        $tx = $this->transaction($this->statement(), -3630.00, ['match_status' => 'manual', 'posted_at' => self::YEAR . '-06-24']);
        $this->paymentMatch($tx, $first, 1210.00);
        $this->paymentMatch($tx, $second, 1210.00);
        $this->paymentMatch($tx, $third, 1210.00);
        self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);
        $no = fn (int $id): string => (string) $this->container->get(DocumentEntryNumber::class)
            ->forDocument($this->supplierId, 'purchase_invoice', $id);

        $doc = $this->container->get(AccountingDocumentService::class)->build($this->supplierId, 'purchase_invoice', $first);
        self::assertCount(1, $doc['entries']);
        self::assertSame('ZPF-UD-SH2', $no($second), 'Předpoklad: číslo zálohy je číslo dodavatele.');
        self::assertSame(['ZPF-UD-SH2', 'doklad bez čísla'], $doc['entries'][0]['shared_with']);
        self::assertSame(3630.0, $doc['entries'][0]['credit'], 'Zápis je uvedený celý.');
        $html = $this->container->get(AccountingDocumentPdfRenderer::class)->html($doc);
        self::assertStringContainsString('Platba hradí i další doklady (ZPF-UD-SH2, doklad bez čísla)', $html);
        // Interní id zálohy nesmí být v poznámce o sdílené platbě. Kontrolujeme jen ji: jinde v dokladu
        // je např. „výpis #N“ s id bankovního výpisu, které se v čerstvé DB může shodovat s id zálohy.
        self::assertSame(1, preg_match('~<div class="note-box">Platba hradí i další doklady.*?</div>~su', $html, $note));
        self::assertStringNotContainsString('#' . $third, $note[0]);
        foreach ($this->postingItems($first) as $item) {
            self::assertArrayNotHasKey('shared_with', $item, 'Sekce Zaúčtování (API) pole nevrací, je jen pro tisk.');
        }

        // Ostatní položku na platbu spárovanou se zálohami přiřadit nejde, proto ji poznámka nehledá.
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO other_items (supplier_id, side, kind, title, issued_on, due_on, amount, document_no)
             VALUES (?, 'payable', 'other', 'Syntetický závazek', ?, ?, 100, 'OP-UD-SH')"
        )->execute([$this->supplierId, self::YEAR . '-06-01', self::YEAR . '-06-30']);
        try {
            $pdo->prepare(
                'INSERT INTO other_item_allocations (supplier_id, other_item_id, bank_transaction_id, amount, payment_on)
                 VALUES (?, ?, ?, 100, ?)'
            )->execute([$this->supplierId, (int) $pdo->lastInsertId(), $tx, self::YEAR . '-06-24']);
            self::fail('Platba spárovaná na zálohy nesmí nést i alokaci ostatní položky.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('Bank evidence is already owned', $e->getMessage());
        }

        [$single] = $this->pair('UD-SH3');
        $this->payAdvance($single);
        $alone = $this->container->get(AccountingDocumentService::class)->build($this->supplierId, 'purchase_invoice', $single);
        self::assertSame([], $alone['entries'][0]['shared_with']);
        self::assertStringNotContainsString('Platba hradí i další doklady',
            $this->container->get(AccountingDocumentPdfRenderer::class)->html($alone));
    }

    /**
     * Převzatá záloha jako po převodu (JournalEntryLinker): první zápis nese zdroj zálohy,
     * další je ve skupině. Tiskne se vlastní zaúčtování i nativní úhrada z banky, odkaz na
     * konečnou fakturu ne. Po stornu vlastních zápisů zůstane úhrada a poznámka se vrátí.
     */
    public function testImportedAdvanceKeepsPaymentAndNotesFinalOnlyWithoutValidOwnEntries(): void
    {
        [$advance, $final] = $this->pair('UD-GRP');
        $posting = $this->container->get(PostingService::class);
        $date = ['entry_date' => self::YEAR . '-06-21', 'posted' => true];
        $first = $posting->postDocument($this->supplierId, 'purchase_invoice', $advance, [
            ['account_code' => '314', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000.0],
        ], $date + ['document_no' => 'ZPF-UD-GRP-1']);
        $second = $posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '314', 'side' => 'debit', 'amount' => 210.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 210.0],
        ], $date + ['document_no' => 'ZPF-UD-GRP-2']);
        $this->container->get(DocumentPostingGroup::class)->attach($this->supplierId, 'purchase_invoice', $advance, [$first, $second]);
        $this->payAdvance($advance);
        $service = $this->container->get(AccountingDocumentService::class);

        $doc = $service->build($this->supplierId, 'purchase_invoice', $advance);
        self::assertSame([null, null, 'Úhrada zálohy'], array_column($doc['entries'], 'label'));
        self::assertSame(['ZPF-UD-GRP-1', 'ZPF-UD-GRP-2'], array_slice(array_column($doc['entries'], 'document_no'), 0, 2));
        self::assertSame([], $doc['advance_finals']);

        // Částečné storno: druhý zápis platí, záloha má dál vlastní zaúčtování.
        $posting->reverse($this->supplierId, $first, ['entry_date' => self::YEAR . '-06-22']);
        $doc = $service->build($this->supplierId, 'purchase_invoice', $advance);
        self::assertSame(['ZPF-UD-GRP-2', null], [$doc['entries'][0]['document_no'], $doc['entries'][0]['label']]);
        self::assertSame('Úhrada zálohy', $doc['entries'][1]['label']);
        self::assertSame([], $doc['advance_finals']);

        $posting->reverse($this->supplierId, $second, ['entry_date' => self::YEAR . '-06-22']);
        $doc = $service->build($this->supplierId, 'purchase_invoice', $advance);
        self::assertSame(['Úhrada zálohy'], array_column($doc['entries'], 'label'));
        $finalNo = (string) $this->db->pdo()->query(
            "SELECT document_no FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = {$final} AND reversed_by IS NULL"
        )->fetchColumn();
        self::assertSame([$finalNo], $doc['advance_finals']);
    }

    /** Převzatá záloha, jejíž vlastní zápis je jen koncept, se tiskne jako záloha bez zápisu. */
    public function testImportedAdvanceWithDraftEntryOnlyNotesFinalInvoice(): void
    {
        [$advance, $final] = $this->pair('UD-GRD');
        $this->container->get(PostingService::class)->postDocument($this->supplierId, 'purchase_invoice', $advance, [
            ['account_code' => '314', 'side' => 'debit', 'amount' => 1210.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1210.0],
        ], ['entry_date' => self::YEAR . '-06-21', 'document_no' => 'ZPF-UD-GRD-1', 'posted' => false]);
        $this->payAdvance($advance);

        $doc = $this->container->get(AccountingDocumentService::class)->build($this->supplierId, 'purchase_invoice', $advance);
        self::assertSame(['Úhrada zálohy'], array_column($doc['entries'], 'label'));
        $finalNo = (string) $this->db->pdo()->query(
            "SELECT document_no FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = {$final} AND reversed_by IS NULL"
        )->fetchColumn();
        self::assertSame([$finalNo], $doc['advance_finals']);
    }

    public function testFinalInvoiceFlagsUnpaidAdvanceAndNotFalseMarkPaidUnposted(): void
    {
        [$advance, $final] = $this->pair('DET-2');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")
            ->execute([self::YEAR . '-06-20', $final]);
        $repo = $this->container->get(PurchaseInvoiceRepository::class);

        $row = $repo->find($final, $this->supplierId);
        self::assertTrue($row['linked_advance_unpaid'], 'Záloha bez úhrady → zúčtování chybí, upozornit.');

        $this->payAdvance($advance);
        $row = $repo->find($final, $this->supplierId);
        self::assertFalse($row['linked_advance_unpaid']);
        self::assertFalse($row['mark_paid_unposted'],
            'Faktura krytá zaplacenou zálohou není „uhrazeno, ale nezaúčtováno" — 321 vyrovnalo zúčtování 321/314.');
    }

    public function testPaymentOfUnpaidAdvanceCannotBeMatchedToFinalInvoice(): void
    {
        [$advance, $final] = $this->pair('DET-3');
        $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);

        $res = $this->callAction(
            $this->container->get(BankStatementAction::class),
            'manualMatch',
            'POST',
            'admin',
            ['purchase_invoice_id' => $final],
            ['id' => (string) $tx],
        );
        self::assertSame(409, $res['status'], json_encode($res['body']));
        self::assertSame('advance_payment_belongs_to_advance', $res['body']['error']['code'] ?? null);
        self::assertSame($advance, $res['body']['error']['advance_id'] ?? null);
        self::assertSame(0, (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM payment_matches WHERE bank_transaction_id = {$tx}"
        )->fetchColumn(), 'Nic se nespárovalo.');
    }

    /**
     * Konečná faktura nad zálohu (doplatek): platba zbytku faktury se párovat smí, platba
     * ve výši neuhrazené zálohy ne — a vědomé obejití (force) projde.
     */
    public function testTopUpOfFinalIsAllowedAdvanceAmountIsBlockedForceOverrides(): void
    {
        [$advance, $final] = $this->pair('DET-4', 2479.34, 520.66); // faktura 3 000, záloha 1 210
        $action = $this->container->get(BankStatementAction::class);
        $match = fn (int $tx, array $extra = []): array => $this->callAction(
            $action, 'manualMatch', 'POST', 'admin', ['purchase_invoice_id' => $final] + $extra, ['id' => (string) $tx],
        );

        $advanceTx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);
        $blocked = $match($advanceTx);
        self::assertSame(409, $blocked['status']);
        self::assertSame($advance, $blocked['body']['error']['advance_id'] ?? null);

        $forced = $match($advanceTx, ['force_advance_final' => true]);
        self::assertLessThan(300, $forced['status'], json_encode($forced['body']));
    }

    public function testPartialTopUpPaymentPassesGuard(): void
    {
        [, $final] = $this->pair('DET-5', 2479.34, 520.66); // faktura 3 000, záloha 1 210 → doplatek 1 790
        $tx = $this->transaction($this->statement(), -1790.00, ['posted_at' => self::YEAR . '-06-24']);
        $res = $this->callAction(
            $this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $final], ['id' => (string) $tx],
        );
        self::assertLessThan(300, $res['status'], 'Doplatek konečné faktury nad zálohu se párovat smí: ' . json_encode($res['body']));
    }

    /** Záloha uhrazená zápočtem (mimo banku a pokladnu) je uhrazená — strážce nesmí blokovat. */
    public function testAdvancePaidBySettlementDoesNotBlock(): void
    {
        [$advance, $final] = $this->pair('DET-6', 2479.34, 520.66);
        $account = (int) $this->db->pdo()->query(
            "SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '365' LIMIT 1"
        )->fetchColumn();
        self::assertGreaterThan(0, $account);
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, settled_on, amount, account_id, status)
             VALUES (?, 'purchase_invoice', ?, ?, 1210.00, ?, 'confirmed')"
        )->execute([$this->supplierId, $advance, self::YEAR . '-06-21', $account]);

        $guard = new \MyInvoice\Service\Bank\AdvanceFinalMatchGuard($this->db);
        self::assertNull($guard->purchaseViolation($this->supplierId, $final, 1210.00));
    }

    /** Vydaná strana: platba neuhrazené proformy nepatří na vyúčtovací fakturu. */
    public function testIssuedProformaPaymentCannotBeMatchedToFinalInvoice(): void
    {
        $client = $this->client('Odběratel strážce');
        $proforma = $this->saleInvoice('PRO-GRD-1', $client, 1210.00, 'proforma');
        $final = $this->saleInvoice('FV-GRD-1', $client, 3000.00);
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ?, advance_paid_amount = 1210.00 WHERE id = ?')
            ->execute([$proforma, $final]);
        $tx = $this->transaction($this->statement(), 1210.00, ['posted_at' => self::YEAR . '-06-24']);

        $res = $this->callAction(
            $this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['invoice_id' => $final], ['id' => (string) $tx],
        );
        self::assertSame(409, $res['status'], json_encode($res['body']));
        self::assertSame($proforma, $res['body']['error']['advance_id'] ?? null);
        self::assertSame('invoice', $res['body']['error']['advance_type'] ?? null);
    }

    /**
     * Automat: platba pod VS konečné faktury ve výši zálohy „uhrazené evidenčně" se na
     * fakturu nespáruje, ale nevisí bez návrhu — návrh nabídne zálohu (bez auto-aplikace).
     */
    public function testMatcherSuggestsEvidenceOnlyPaidAdvanceForPaymentUnderFinalVs(): void
    {
        [$advance, $final] = $this->pair('DET-7');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")
            ->execute([self::YEAR . '-06-21', $advance]);
        $vs = (string) random_int(800000000, 899999999);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET vendor_invoice_number = ?, varsymbol = ? WHERE id = ?')
            ->execute([$vs, $vs, $final]);
        $tx = $this->transaction($this->statement(), -1210.00, ['variable_symbol' => $vs, 'posted_at' => self::YEAR . '-06-24']);

        $result = $this->container->get(\MyInvoice\Service\Bank\StatementMatcher::class)->matchBatch([$tx])[$tx] ?? [];

        self::assertSame('unmatched', $result['status'] ?? null, json_encode($result));
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM payment_matches WHERE bank_transaction_id = {$tx}")->fetchColumn(),
            'Na konečnou fakturu se nic nespárovalo.');
        $candidates = $this->db->pdo()->query(
            "SELECT candidates_json FROM bank_match_suggestions WHERE bank_transaction_id = {$tx} AND status = 'pending'"
        )->fetchColumn();
        self::assertIsString($candidates, 'Pohyb má návrh párování.');
        $top = json_decode($candidates, true)[0] ?? [];
        self::assertSame($advance, $top['purchase_invoice_id'] ?? null, 'Návrh míří na zálohu.');
    }

    /** Vydaná strana automatu: platba neuhrazené proformy pod VS vyúčtovací faktury jde na proformu. */
    public function testMatcherRedirectsIssuedProformaPaymentFromFinalToProforma(): void
    {
        $client = $this->client('Odběratel automat');
        $vs = (string) random_int(700000000, 799999999);
        $proforma = $this->saleInvoice('Z' . $vs, $client, 1210.00, 'proforma');
        $final = $this->saleInvoice($vs, $client, 3000.00);
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ?, advance_paid_amount = 1210.00 WHERE id = ?')
            ->execute([$proforma, $final]);
        $tx = $this->transaction($this->statement(), 1210.00, ['variable_symbol' => $vs, 'posted_at' => self::YEAR . '-06-24']);

        $this->container->get(\MyInvoice\Service\Bank\StatementMatcher::class)->matchBatch([$tx]);

        self::assertSame(0, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = {$final}")->fetchColumn(),
            'Platba zálohy nesmí skončit na vyúčtovací faktuře.');
        self::assertSame(1, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = {$proforma} AND bank_transaction_id = {$tx}")->fetchColumn(),
            'Platba je na proformě.');
    }

    /** @return array{0:int,1:int} záloha, konečná faktura (zaúčtovaná) */
    private function pair(string $suffix, float $base = 1000.00, float $vat = 210.00): array
    {
        $vendor = $this->client('Dodavatel ' . $suffix);
        $advance = $this->purchaseInvoice('ZPF-' . $suffix, $vendor, 1210.00, 'advance');
        $issue = self::YEAR . '-06-20';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, advance_purchase_invoice_id,
                 advance_paid_amount, vat_deduction, issue_date, tax_date, due_date, received_at, currency_id, reverse_charge,
                 is_fixed_asset, total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, "{}", "invoice", ?, 1210.00, "full", ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, "received", "40", ?)'
        )->execute([$this->supplierId, $vendor, 'PF-' . $suffix, $advance, $issue, $issue, $issue, $issue, $this->currencyId,
            $base, $vat, $base + $vat, $this->userId]);
        $final = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Služba', 1, 'ks', ?, ?, 21.00, ?, ?, ?, 0)"
        )->execute([$final, $base, $this->vatRateId, $base, $vat, $base + $vat]);
        $this->container->get(DocumentAutoPoster::class)->post(
            $this->supplierId, 'purchase_invoice', $final, ['user_id' => $this->userId], $this->userId,
        );
        return [$advance, $final];
    }

    private function payAdvance(int $advance): int
    {
        $tx = $this->transaction($this->statement(), -1210.00, ['match_status' => 'manual', 'posted_at' => self::YEAR . '-06-24']);
        $this->paymentMatch($tx, $advance, 1210.00);
        self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);
        return $tx;
    }

    /** @return list<array<string,mixed>> */
    private function postingItems(int $purchaseInvoiceId): array
    {
        $res = $this->callAction(
            $this->container->get(JournalForDocumentAction::class),
            '__invoke',
            'GET',
            'admin',
            [],
            ['source' => 'purchase-invoices', 'id' => (string) $purchaseInvoiceId],
        );
        self::assertSame(200, $res['status'], json_encode($res['body']));
        return $res['body']['items'] ?? [];
    }
}
