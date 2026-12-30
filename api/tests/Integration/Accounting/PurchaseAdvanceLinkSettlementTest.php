<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Action\PurchaseInvoice\LinkAdvancePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\UnlinkAdvancePurchaseInvoiceAction;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Card\CardClearingRegime;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\InvoiceSettlementService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Zálohy a vratky přijatých dokladů: propojení po zaúčtování, stav úhrady, saldokonto (issues #672, #673, #674, #676). */
#[Group('integration')]
final class PurchaseAdvanceLinkSettlementTest extends BankPostingTestCase
{
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vatRateId = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
    }

    // ── #672 vratka v jiné měně ──────────────────────────────────────────────

    /** @return iterable<string,array{0:string,1:float,2:string,3:float}> měna dokladu, částka, měna pohybu, částka pohybu */
    public static function refundCurrencies(): iterable
    {
        yield 'eurová faktura, koruny' => ['EUR', 1210.0, 'CZK', 30250.0];
        yield 'eurová faktura, koruny v toleranci kurzu' => ['EUR', 1210.0, 'CZK', 30300.0];
        yield 'korunová faktura, eura' => ['CZK', 30250.0, 'EUR', 1210.0];
        yield 'eurová faktura, eura' => ['EUR', 1210.0, 'EUR', 1210.0];
        yield 'dolarová faktura, eura' => ['USD', 1300.0, 'EUR', 1210.0];
    }

    #[DataProvider('refundCurrencies')]
    public function testRefundInOtherCurrencyReopensInvoice(string $currency, float $total, string $paidIn, float $amount): void
    {
        $invoice = $this->purchaseInvoice('PF-VRATKA', $this->client('Dodavatel vratka'), $total);
        $this->inCurrency($invoice, $currency);
        $this->paymentMatch($this->transaction($this->statement(), -$amount, ['currency' => $paidIn, 'match_status' => 'manual']), $invoice, $amount);
        self::assertSame($total, $this->settled($invoice), 'po platbě');
        $this->paymentMatch($this->transaction($this->statement(), $amount, ['currency' => $paidIn, 'match_status' => 'manual']), $invoice, $amount);
        self::assertSame(0.0, $this->settled($invoice), 'po vratce');
    }

    #[DataProvider('refundCurrencies')]
    public function testCreditNoteRefundStaysSettled(string $currency, float $total, string $paidIn, float $amount): void
    {
        $note = $this->purchaseInvoice('DOB-VRATKA', $this->client('Dodavatel dobropis'), -$total, 'credit_note');
        $this->inCurrency($note, $currency);
        $this->paymentMatch($this->transaction($this->statement(), $amount, ['currency' => $paidIn, 'match_status' => 'manual']), $note, $amount);
        self::assertSame(-$total, $this->settled($note), 'Vrácený dobropis je uhrazený, nepřibývá mu zbytek.');
    }

    /** Uhrazená korunová faktura s eurovou platbou i částečnou vratkou: obě strany se počítají zaúčtovaným kurzem. */
    public function testPaidInvoiceWithPartialForeignRefundUsesBookedAmounts(): void
    {
        $invoice = $this->purchaseInvoice('PF-CAST', $this->client('Dodavatel částečná vratka'), 1404.66);
        $out = $this->foreignMatch($invoice, -67.04, 67.04);
        $this->postPredpis('bank', $out, '321', '221', 1700.13);
        $back = $this->foreignMatch($invoice, 11.64, 11.64);
        $this->postPredpis('bank', $back, '221', '321', 295.19);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'paid' WHERE id = {$invoice}");
        self::assertSame(1404.94, $this->settled($invoice));
    }

    /** Dobropis odečtený z eurové platby jiné faktury je vyrovnaný svým nominálem, i když peníze odešly. */
    public function testCreditNoteNettedInForeignPaymentStaysSettled(): void
    {
        $vendor = $this->client('Dodavatel společná platba');
        $invoice = $this->purchaseInvoice('PF-NET', $vendor, 105893.44);
        $note = $this->purchaseInvoice('DOB-NET', $vendor, -25430.14, 'credit_note');
        $tx = $this->foreignMatch($invoice, -3276.86, 4312.50);
        $this->paymentMatch($tx, $note, 1035.64);
        $this->postPredpis('bank', $tx, '321', '221', 80463.30);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'paid' WHERE id IN ({$invoice}, {$note})");
        self::assertSame([105893.44, -25430.14], [$this->settled($invoice), $this->settled($note)]);
    }

    // ── #673 propojení po zaúčtování ─────────────────────────────────────────

    public function testLinkingPaidAdvanceToPostedInvoiceSettlesLedgerAndStatus(): void
    {
        [$advance, $final] = $this->paidAdvanceAndPostedFinal('L1', 1210.0);
        $body = $this->link($final, $advance);
        self::assertSame([1210.0, 1210.0], $this->settlementPair($final), '321 MD / 314 D doplněné propojením.');
        self::assertSame([0.0, 'paid', self::YEAR . '-06-15'], [$this->toPay($final), ...$this->state($final)]);
        self::assertSame('paid', $body['status'], 'Odpověď nese stav po propojení.');
        self::assertArrayNotHasKey('_warnings', $body);
    }

    public function testLinkingPartialAdvanceLeavesRestOpen(): void
    {
        [$advance, $final] = $this->paidAdvanceAndPostedFinal('L2', 500.0);
        $this->link($final, $advance);
        self::assertSame([500.0, 500.0], $this->settlementPair($final));
        self::assertSame([710.0, 'booked', null], [$this->toPay($final), ...$this->state($final)]);
    }

    public function testLinkingBeforePostingSettlesOnce(): void
    {
        $vendor = $this->client('Dodavatel L3');
        $advance = $this->paidAdvance('L3', $vendor, 1210.0);
        $final = $this->finalPurchase('PF-L3', $vendor);
        $this->link($final, $advance);
        self::assertSame(['paid', self::YEAR . '-06-15'], $this->state($final));
        $this->post($final);
        self::assertSame([1210.0, 1210.0], $this->settlementPair($final), 'Zúčtování přidá zaúčtování faktury, právě jednou.');
    }

    /** Zálohu zaplacenou až v dalším období nelze zúčtovat k datu faktury: vazba vznikne, ale uživatel se o rozdílu dozví hned. */
    public function testLinkingAdvancePaidInLaterPeriodWarns(): void
    {
        [$advance, $final] = $this->paidAdvanceAndPostedFinal('L4', 1210.0);
        $next = self::YEAR + 1;
        $period = $this->periods->create($this->supplierId, $next, $next . '-01-01', $next . '-12-31');
        $this->db->pdo()->exec("UPDATE journal_entries e JOIN payment_matches pm ON pm.bank_transaction_id = e.source_id AND pm.purchase_invoice_id = {$advance}
            SET e.period_id = {$period}, e.entry_date = '{$next}-01-15' WHERE e.supplier_id = {$this->supplierId} AND e.source_type = 'bank'");
        $body = $this->link($final, $advance);
        self::assertSame([0.0, 0.0], $this->settlementPair($final));
        self::assertContains('advance_settlement_stale', $body['_warnings'] ?? []);
    }

    /** Účtenku zúčtování nezná, vazba by zálohu nechala na 314 napořád. */
    public function testReceiptCannotSettleAdvance(): void
    {
        $vendor = $this->client('Dodavatel L5');
        $advance = $this->paidAdvance('L5', $vendor, 1210.0);
        $receipt = $this->finalPurchase('UCT-L5', $vendor);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET document_kind = 'receipt' WHERE id = {$receipt}");
        $res = $this->callAction($this->container->get(LinkAdvancePurchaseInvoiceAction::class), '__invoke', 'POST', 'admin', ['advance_id' => $advance], ['id' => (string) $receipt]);
        self::assertSame(409, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertNull($this->db->pdo()->query("SELECT advance_purchase_invoice_id FROM purchase_invoices WHERE id = {$receipt}")->fetchColumn());

        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        self::assertSame([], $repo->advanceCandidates($receipt, $this->supplierId));
        self::assertSame([], $repo->settlementCandidates($advance, $this->supplierId));
        self::assertFalse($repo->find($receipt, $this->supplierId)['has_advance_candidates']);

        $repo->updateDocumentKind($receipt, $this->supplierId, 'invoice');
        self::assertSame([$receipt], array_column($repo->settlementCandidates($advance, $this->supplierId), 'id'));
        $this->link($receipt, $advance);
        self::assertStringContainsString('zrušte propojení', (string) $repo->updateDocumentKind($receipt, $this->supplierId, 'receipt'));
    }

    public function testUnlinkingAdvanceReopensCoveredInvoice(): void
    {
        $vendor = $this->client('Dodavatel L6');
        $advance = $this->paidAdvance('L6', $vendor, 1210.0);
        $final = $this->finalPurchase('PF-L6', $vendor);
        $this->link($final, $advance);
        self::assertSame('paid', $this->state($final)[0]);
        $this->unlink($final);
        self::assertSame([1210.0, 'received', null], [$this->toPay($final), ...$this->state($final)]);
    }

    public function testUnlinkingAdvanceKeepsInvoiceMarkedPaidByUser(): void
    {
        $vendor = $this->client('Dodavatel L7');
        $advance = $this->paidAdvance('L7', $vendor, 1210.0);
        $final = $this->finalPurchase('PF-L7', $vendor);
        $this->link($final, $advance);
        $this->container->get(ActivityLogger::class)->log(AdvanceCoveredPaidStatus::PAID_DECISION_ACTION, $this->userId, 'purchase_invoice', $final, ['to' => 'paid'], null, null, $this->supplierId);
        $this->unlink($final);
        self::assertSame('paid', $this->state($final)[0]);
    }

    // ── #674 stav faktury s vlastní úhradou ──────────────────────────────────

    public function testUnmatchedAdvanceReopensInvoiceWithOwnPartialPayment(): void
    {
        $vendor = $this->client('Dodavatel S1');
        $advance = $this->purchaseInvoice('ZPF-S1', $vendor, 1000.0, 'advance');
        $final = $this->finalPurchase('PF-S1', $vendor);
        $this->link($final, $advance);
        $tx = $this->transaction($this->statement(), -1000.0, ['posted_at' => self::YEAR . '-06-16']);
        $this->bank('manualMatch', $tx, ['purchase_invoice_id' => $advance]);
        self::assertSame(210.0, $this->toPay($final));
        $own = $this->transaction($this->statement(), -210.0, ['posted_at' => self::YEAR . '-06-22']);
        $this->bank('manualMatch', $own, ['purchase_invoice_id' => $final]);
        self::assertSame(['paid', self::YEAR . '-06-22'], $this->state($final));

        $this->bank('unmatch', $tx);
        self::assertSame([1210.0, 'received', null], [$this->toPay($final), ...$this->state($final)], 'Vlastních 210 Kč už fakturu nekryje.');
        $this->bank('manualMatch', $tx, ['purchase_invoice_id' => $advance]);
        self::assertSame([210.0, 'paid'], [$this->toPay($final), $this->state($final)[0]]);
    }

    public function testLinkingAdvanceClosesInvoiceWithOwnPayment(): void
    {
        [$advance, $final] = $this->paidAdvanceAndPostedFinal('S2', 1000.0);
        $own = $this->transaction($this->statement(), -210.0, ['posted_at' => self::YEAR . '-06-22']);
        $this->bank('manualMatch', $own, ['purchase_invoice_id' => $final, 'amount' => 210.0]);
        self::assertNotSame('paid', $this->state($final)[0]);
        $this->link($final, $advance);
        self::assertSame([210.0, 'paid'], [$this->toPay($final), $this->state($final)[0]]);
    }

    // ── #676 saldokonto zálohy na 321 ────────────────────────────────────────

    /** @return iterable<string,array{0:string}> */
    public static function advancePaymentChannels(): iterable
    {
        yield 'banka' => ['bank'];
        yield 'pokladna' => ['cash'];
        yield 'zápočet proti účtu' => ['settlement'];
        yield 'karta přes mezičlen' => ['card'];
    }

    #[DataProvider('advancePaymentChannels')]
    public function testAdvanceBookedOnPayableClosesFinal(string $channel): void
    {
        $this->advancesOnPayable();
        $vendor = $this->client('Dodavatel saldo ' . $channel);
        $advance = $this->purchaseInvoice('ZPF-' . $channel, $vendor, 1210.0, 'advance');
        $this->pay($channel, $advance, 1210.0);
        $final = $this->finalPurchase('PF-' . $channel, $vendor);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET advance_purchase_invoice_id = {$advance}, advance_paid_amount = 1210 WHERE id = {$final}");
        $this->post($final);

        $account = $this->container->get(SaldoService::class)->build($this->supplierId, $this->periodId, self::YEAR . '-12-31', '321')['accounts'][0];
        foreach ($account['partners'] as $partner) {
            foreach ($partner['items'] as $item) {
                self::assertNotContains((int) $item['doc_id'], [$advance, $final], 'Zálohou krytá faktura nemá v saldu závazek.');
            }
        }
        $before = $this->container->get(SaldoService::class)->build($this->supplierId, $this->periodId, self::YEAR . '-06-10', '321')['accounts'][0] ?? null;
        self::assertSame(round((float) ($before['difference'] ?? 0.0), 2), round((float) $account['difference'], 2), 'Saldo souhlasí s hlavní knihou.');

        // Uzávěrkové kontroly čtou tytéž úhrady.
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'paid', paid_at = '" . self::YEAR . "-06-15' WHERE id IN ({$advance}, {$final})");
        $closing = $this->container->get(ClosingRepository::class);
        self::assertNotContains($final, array_column($closing->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id'));
        self::assertNotContains($advance, array_column($closing->paidAdvancesWithoutBookedPayment($this->supplierId, self::YEAR . '-12-31'), 'id'));
    }

    /** Vratka zálohy snižuje, co konečné faktuře na 321 kryje. */
    public function testRefundedAdvanceOnPayableLeavesFinalOpen(): void
    {
        $this->advancesOnPayable();
        $vendor = $this->client('Dodavatel saldo vratka');
        $advance = $this->purchaseInvoice('ZPF-VR', $vendor, 1210.0, 'advance');
        $this->payFromBank($advance, 1210.0);
        $refund = $this->transaction($this->statement(), 210.0, ['match_status' => 'manual', 'posted_at' => self::YEAR . '-06-18']);
        $this->paymentMatch($refund, $advance, 210.0);
        $this->postPredpis('bank', $refund, '221', '321', 210.0);
        $final = $this->finalPurchase('PF-VR', $vendor);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET advance_purchase_invoice_id = {$advance}, advance_paid_amount = 1000 WHERE id = {$final}");
        $this->post($final);
        self::assertSame(210.0, $this->openOn('321', $final));
    }

    /** Vydaná strana: proforma uhrazená zápočtem rovnou na 311 kryje konečnou fakturu stejně jako platba z banky. */
    public function testProformaSettledOnReceivableClosesFinal(): void
    {
        $client = $this->client('Odběratel saldo zápočet');
        $proforma = $this->saleInvoice('9900676', $client, 1210.0, 'proforma');
        $pdo = $this->db->pdo();
        $on = self::YEAR . '-06-15';
        $pdo->exec("INSERT INTO invoice_payments (supplier_id, invoice_id, amount, paid_on, currency, source) VALUES ({$this->supplierId}, {$proforma}, 1210, '{$on}', 'CZK', 'settlement')");
        $payment = (int) $pdo->lastInsertId();
        $account = $this->accounts->codeToIdMap($this->supplierId)['379']['id'];
        $pdo->exec("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, settled_on, amount, account_id, status, invoice_payment_id)
            VALUES ({$this->supplierId}, 'invoice', {$proforma}, '{$on}', 1210, {$account}, 'confirmed', {$payment})");
        $this->postPredpis('settlement', (int) $pdo->lastInsertId(), '379', '311', 1210.0);
        $final = $this->saleInvoice('9900677', $client, 1210.0);
        $pdo->exec("UPDATE invoices SET parent_invoice_id = {$proforma}, advance_paid_amount = 1210 WHERE id = {$final}");
        $this->postPredpis('invoice', $final, '311', '602', 1210.0);
        self::assertSame(0.0, $this->openOn('311', $final));
    }

    /** Běžná faktura zaplacená kartou přes mezičlen není v uzávěrce otevřená. */
    public function testCardPaidInvoiceIsClosedInClosingCheck(): void
    {
        $final = $this->finalPurchase('PF-KARTA', $this->client('Dodavatel karta'));
        $this->post($final);
        $this->payByCard($final, 1210.0);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'paid', paid_at = '" . self::YEAR . "-06-22' WHERE id = {$final}");
        self::assertNotContains($final, array_column($this->container->get(ClosingRepository::class)->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id'));
    }

    // ── fixtury ──────────────────────────────────────────────────────────────

    private function openOn(string $synthetic, int $docId): float
    {
        $open = 0.0;
        foreach ($this->container->get(SaldoService::class)->build($this->supplierId, $this->periodId, self::YEAR . '-12-31', $synthetic)['accounts'] as $account) {
            foreach ($account['partners'] as $partner) {
                foreach ($partner['items'] as $item) {
                    if ((int) $item['doc_id'] === $docId) {
                        $open += (float) $item['remaining_czk'];
                    }
                }
            }
        }
        return round($open, 2);
    }

    private function unlink(int $final): void
    {
        $res = $this->callAction($this->container->get(UnlinkAdvancePurchaseInvoiceAction::class), '__invoke', 'DELETE', 'admin', [], ['id' => (string) $final]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function payByCard(int $purchase, float $amount): void
    {
        $this->db->pdo()->exec("INSERT INTO card_clearing_settings (supplier_id, enabled, effective_from, clearing_synthetic) VALUES ({$this->supplierId}, 1, '" . self::YEAR . "-01-01', '378')
            ON DUPLICATE KEY UPDATE enabled = 1, effective_from = VALUES(effective_from), clearing_synthetic = '378'");
        $this->container->get(CardClearingRegime::class)->forget($this->supplierId);
        $this->db->pdo()->exec("INSERT INTO payment_cards (supplier_id, label, last4) VALUES ({$this->supplierId}, 'Karta saldo', '4321')");
        $tx = $this->transaction($this->statement(), -$amount, ['match_status' => 'manual', 'posted_at' => self::YEAR . '-06-15', 'description' => 'PK: 000000******4321']);
        $this->db->pdo()->exec("UPDATE bank_transactions SET card_last4 = '4321' WHERE id = {$tx}");
        $this->paymentMatch($tx, $purchase, $amount);
        $res = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $res['action'], $res['reason'] ?? '');
        self::assertNotNull($this->journal->findBySource($this->supplierId, 'card_settlement', $tx), 'Kartu vypořádává samostatný zápis 321/378.');
    }

    private function pay(string $channel, int $advance, float $amount): void
    {
        $on = self::YEAR . '-06-15';
        match ($channel) {
            'bank' => $this->payFromBank($advance, $amount),
            'cash' => $this->container->get(CashDocumentService::class)->create($this->supplierId, [
                'register_id' => $this->container->get(CashRegisterService::class)->create($this->supplierId, ['name' => 'Pokladna saldo', 'account_code' => '211', 'is_default' => false]),
                'issue_date' => $on, 'description' => 'Úhrada zálohy', 'purpose' => 'purchase_payment', 'doc_type' => 'out',
                'total_amount' => $amount, 'purchase_invoice_id' => $advance, 'post' => true,
            ], $this->userId),
            'settlement' => $this->container->get(InvoiceSettlementService::class)->create($this->supplierId, 'purchase_invoice', $advance,
                ['settled_on' => $on, 'amount' => $amount, 'account_id' => $this->accounts->codeToIdMap($this->supplierId)['379']['id']], $this->userId),
            'card' => $this->payByCard($advance, $amount),
        };
    }

    private function payFromBank(int $advance, float $amount): int
    {
        $tx = $this->transaction($this->statement(), -$amount, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $advance, $amount);
        $res = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $res['action'], $res['reason'] ?? '');
        return $tx;
    }

    private function paidAdvance(string $no, int $vendor, float $amount): int
    {
        $advance = $this->purchaseInvoice('ZPF-' . $no, $vendor, $amount, 'advance');
        $this->payFromBank($advance, $amount);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'paid', paid_at = '" . self::YEAR . "-06-15' WHERE id = {$advance}");
        return $advance;
    }

    /** @return array{0:int,1:int} */
    private function paidAdvanceAndPostedFinal(string $no, float $amount): array
    {
        $vendor = $this->client('Dodavatel ' . $no);
        $advance = $this->paidAdvance($no, $vendor, $amount);
        $final = $this->finalPurchase('PF-' . $no, $vendor);
        $this->post($final);
        return [$advance, $final];
    }

    private function advancesOnPayable(): void
    {
        $stmt = $this->db->pdo()->prepare("INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
            VALUES (?, ?, 'Záloha na 321', '321', ?, 0, 1) ON DUPLICATE KEY UPDATE debit_account_code = VALUES(debit_account_code), credit_account_code = VALUES(credit_account_code)");
        $stmt->execute([$this->supplierId, 'advance.paid.payment', '221']);
        $stmt->execute([$this->supplierId, 'advance.paid.settlement', '321']);
    }

    private function finalPurchase(string $number, int $vendor): int
    {
        $id = $this->purchaseInvoice($number, $vendor, 1210.0);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET total_without_vat = 1000, total_vat = 210, vat_classification_code = '40' WHERE id = {$id}");
        $this->db->pdo()->prepare("INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
            vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, 'Služba', 1, 'ks', 1000, ?, 21, 1000, 210, 1210, 0)")->execute([$id, $this->vatRateId]);
        return $id;
    }

    private function post(int $final): void
    {
        $this->posting->postDocument($this->supplierId, 'purchase_invoice', $final, $this->posting->buildFromPurchaseInvoice($this->supplierId, $final),
            ['entry_date' => self::YEAR . '-06-20', 'posted_by' => $this->userId]);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'booked' WHERE id = {$final} AND status = 'received'");
    }

    /** @return array<string,mixed> */
    private function link(int $final, int $advance): array
    {
        $res = $this->callAction($this->container->get(LinkAdvancePurchaseInvoiceAction::class), '__invoke', 'POST', 'admin', ['advance_id' => $advance], ['id' => (string) $final]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
        return $res['body'];
    }

    /** @param array<string,mixed> $body */
    private function bank(string $method, int $tx, array $body = []): void
    {
        $res = $this->callAction($this->container->get(BankStatementAction::class), $method, 'POST', 'admin', $body, ['id' => (string) $tx]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function foreignMatch(int $invoice, float $amount, float $matched): int
    {
        $tx = $this->transaction($this->statement(), $amount, ['currency' => 'EUR', 'match_status' => 'manual']);
        $this->paymentMatch($tx, $invoice, $matched);
        return $tx;
    }

    private function inCurrency(int $id, string $code): void
    {
        $currency = (int) $this->db->pdo()->query("SELECT id FROM currencies WHERE supplier_id = {$this->supplierId} AND code = '{$code}' ORDER BY id LIMIT 1")->fetchColumn()
            ?: $this->currencyRow($this->supplierId, $code);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET currency_id = {$currency}, exchange_rate = " . ($code === 'CZK' ? 1 : 25) . " WHERE id = {$id}");
    }

    private function settled(int $id): float
    {
        return round((float) $this->db->pdo()->query('SELECT ' . PurchaseSettledExpr::settled('pi') . " FROM purchase_invoices pi WHERE pi.id = {$id}")->fetchColumn(), 2);
    }

    /** @return array{0:float,1:float} 321 MD a 314 D v živém zápisu faktury */
    private function settlementPair(int $final): array
    {
        $entry = (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = {$final} AND supplier_id = {$this->supplierId} AND reversed_by IS NULL")->fetchColumn();
        $lines = $this->linesByAccountCode($entry);
        return [$lines['321']['debit'] ?? 0.0, $lines['314']['credit'] ?? 0.0];
    }

    private function toPay(int $id): float
    {
        return (float) $this->db->pdo()->query("SELECT amount_to_pay FROM purchase_invoices WHERE id = {$id}")->fetchColumn();
    }

    /** @return array{0:string,1:?string} */
    private function state(int $id): array
    {
        $row = $this->db->pdo()->query("SELECT status, paid_at FROM purchase_invoices WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        return [(string) $row['status'], $row['paid_at'] !== null ? substr((string) $row['paid_at'], 0, 10) : null];
    }
}
