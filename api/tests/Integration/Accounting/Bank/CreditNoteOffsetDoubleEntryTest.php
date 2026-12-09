<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceReceiver;
use PHPUnit\Framework\Attributes\Group;

/**
 * Zápočet dobropisu (issue #140) v podvojném účetnictví. Automaticky se vydaný dobropis
 * započítává jen po zapnutí `supplier.credit_note_auto_offset`, ruční zápočet nesmí přes párování banky
 * odúčtovat saldokonto 311 podruhé.
 */
#[Group('integration')]
final class CreditNoteOffsetDoubleEntryTest extends BankPostingTestCase
{
    private CreditNoteOffsetService $offsets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offsets = $this->container->get(CreditNoteOffsetService::class);
    }

    public function testIssuedCreditNoteIsNotOffsetAutomaticallyInDoubleEntry(): void
    {
        [$invoiceId, $creditNoteId] = $this->issuedPair('FV-2099-CNO-A', 10000.00, -2000.00);

        $result = $this->offsets->autoApplyForInvoice($this->supplierId, $creditNoteId, $this->userId);

        self::assertNull($result['offset_id']);
        self::assertSame(0, $this->offsetCount($creditNoteId));
        self::assertSame(0, $this->paymentCount($invoiceId), 'faktura v PÚ nedostane platbu ze zápočtu');
        self::assertSame('issued', $this->invoiceStatus($creditNoteId));
    }

    public function testIssuedCreditNoteIsOffsetAutomaticallyInDoubleEntryWhenOptionEnabled(): void
    {
        [$invoiceId, $creditNoteId] = $this->issuedPair('FV-2099-CNO-O1', 10000.00, -2000.00);
        $this->enableAutoOffset();

        $result = $this->offsets->autoApplyForInvoice($this->supplierId, $creditNoteId, $this->userId);

        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        self::assertSame(1, $this->offsetCount($creditNoteId));
        self::assertSame('paid', $this->invoiceStatus($creditNoteId));
        self::assertSame('issued', $this->invoiceStatus($invoiceId));
        self::assertEqualsWithDelta(8000.00, $this->remaining($invoiceId), 0.001);
        self::assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = ? AND source = 'credit_note' AND amount = 2000",
            [$invoiceId],
        ));
    }

    /** Zápočet nemá vlastní účetní zápis: automatický stejně jako ruční nesahá do deníku. */
    public function testAutomaticOffsetLeavesSameStateAsManualOffset(): void
    {
        $this->enableAutoOffset();
        [$autoInvoice, $autoCn] = $this->issuedPair('FV-2099-CNO-O2', 10000.00, -2000.00);
        [$manualInvoice, $manualCn] = $this->issuedPair('FV-2099-CNO-O3', 10000.00, -2000.00);
        $entries = (int) $this->scalar('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ?', [$this->supplierId]);

        $this->offsets->autoApplyForInvoice($this->supplierId, $autoCn, $this->userId);
        $this->offsets->applyForInvoice($this->supplierId, $manualCn, $this->userId);

        self::assertSame($entries, (int) $this->scalar('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame($this->invoiceStatus($manualCn), $this->invoiceStatus($autoCn));
        self::assertSame($this->invoiceStatus($manualInvoice), $this->invoiceStatus($autoInvoice));
        self::assertEqualsWithDelta($this->remaining($manualInvoice), $this->remaining($autoInvoice), 0.001);
        self::assertSame($this->paymentCount($manualInvoice), $this->paymentCount($autoInvoice));
    }

    public function testAutomaticOffsetIsSkippedForPaidInvoiceAndTooBigCreditNote(): void
    {
        $this->enableAutoOffset();
        [$paidInvoice, $paidCn] = $this->issuedPair('FV-2099-CNO-O4', 10000.00, -2000.00);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'paid', paid_total = 10000 WHERE id = ?")->execute([$paidInvoice]);
        [$smallInvoice, $bigCn] = $this->issuedPair('FV-2099-CNO-O5', 1000.00, -2000.00);

        $paid = $this->offsets->autoApplyForInvoice($this->supplierId, $paidCn, $this->userId);
        $big = $this->offsets->autoApplyForInvoice($this->supplierId, $bigCn, $this->userId);

        self::assertNull($paid['offset_id']);
        self::assertSame('parent_not_open', $paid['reason']);
        self::assertNull($big['offset_id']);
        self::assertSame('parent_remaining_too_low', $big['reason']);
        self::assertSame('issued', $this->invoiceStatus($paidCn));
        self::assertSame('issued', $this->invoiceStatus($bigCn));
        self::assertSame(0, $this->paymentCount($smallInvoice));
    }

    public function testAutomaticOffsetIsSkippedForForeignCurrencyWithDifferentRate(): void
    {
        $this->enableAutoOffset();
        [, $creditNoteId] = $this->foreignPair('2099881301', 25.000, 24.000);

        $result = $this->offsets->autoApplyForInvoice($this->supplierId, $creditNoteId, $this->userId);

        self::assertNull($result['offset_id']);
        self::assertSame('exchange_rate_mismatch', $result['reason']);
    }

    public function testOptionDoesNotAffectReceivedPurchaseCreditNote(): void
    {
        $this->enableAutoOffset();
        $vendor = $this->client('Dodavatel CNO2');
        $invoiceId = $this->purchaseInvoice('PF-2099-CNO-C', $vendor, 10000.00);
        $creditNoteId = $this->purchaseInvoice('PF-2099-CNO-D', $vendor, -2000.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')
            ->execute([$invoiceId, $creditNoteId]);

        $this->container->get(PurchaseInvoiceReceiver::class)->afterReceived($this->supplierId, $creditNoteId, $this->userId);

        self::assertSame('received', (string) $this->scalar('SELECT status FROM purchase_invoices WHERE id = ?', [$creditNoteId]));
    }

    public function testReceivedPurchaseCreditNoteIsNotOffsetAutomaticallyInDoubleEntry(): void
    {
        $vendor = $this->client('Dodavatel CNO');
        $invoiceId = $this->purchaseInvoice('PF-2099-CNO-A', $vendor, 10000.00);
        $creditNoteId = $this->purchaseInvoice('PF-2099-CNO-B', $vendor, -2000.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')
            ->execute([$invoiceId, $creditNoteId]);

        $this->container->get(PurchaseInvoiceReceiver::class)->afterReceived($this->supplierId, $creditNoteId, $this->userId);

        self::assertSame(0, (int) $this->scalar(
            "SELECT COUNT(*) FROM credit_note_offsets WHERE doc_type = 'purchase_invoice' AND credit_note_id = ?",
            [$creditNoteId],
        ));
        self::assertSame('received', (string) $this->scalar('SELECT status FROM purchase_invoices WHERE id = ?', [$creditNoteId]));
    }

    public function testManualOffsetStaysAvailableInDoubleEntry(): void
    {
        [$invoiceId, $creditNoteId] = $this->issuedPair('FV-2099-CNO-M', 10000.00, -2000.00);

        $result = $this->offsets->applyForInvoice($this->supplierId, $creditNoteId, $this->userId);

        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        self::assertEqualsWithDelta(8000.00, $this->remaining($invoiceId), 0.001);
    }

    /**
     * Dobropis na plnou výši nechá fakturu zaplacenou jedinou platbou se zdrojem
     * `credit_note`. Sloučená úhrada ji nesmí „rekonciliovat" s bankou: bankovní zápis
     * by 311 odúčtoval podruhé, saldo už snížil dobropis.
     */
    public function testSplitPaymentDoesNotReconcileCreditNoteOffset(): void
    {
        [$client, $invoiceId] = $this->fullyOffsetInvoice('FV-2099-CNO-S', 10000.00);
        $otherId = $this->saleInvoice('FV-2099-CNO-S2', $client, 2000.00);
        $this->postPredpis('invoice', $otherId, '311', '602', 2000.00);
        $tx = $this->transaction($this->statement(), 12000.00);

        $res = $this->callAction(
            $this->container->get(\MyInvoice\Action\Bank\BankStatementAction::class),
            'manualMatch',
            'POST',
            'admin',
            ['invoice_ids' => [$invoiceId, $otherId]],
            ['id' => (string) $tx],
        );

        self::assertSame(409, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('cannot_reconcile', $res['body']['error']['code'] ?? null);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM invoice_payments WHERE bank_transaction_id = ?', [$tx]));
        self::assertEqualsWithDelta(0.0, $this->bank311Credit($tx), 0.001, '311 se bankou neodúčtuje podruhé');
        self::assertEqualsWithDelta(2000.00, $this->receivable311([$invoiceId, $otherId]), 0.001,
            'saldo 311: faktura vyrovnaná dobropisem, druhá otevřená');
    }

    public function testSplitSuggestionsDoNotOfferCreditNoteOffsetForReconciliation(): void
    {
        [$client, $invoiceId] = $this->fullyOffsetInvoice('FV-2099-CNO-N', 10000.00);
        $otherId = $this->saleInvoice('FV-2099-CNO-N2', $client, 2000.00);
        $tx = $this->transaction($this->statement(), 12000.00);

        $res = $this->callAction(
            $this->container->get(\MyInvoice\Action\Bank\BankStatementAction::class),
            'splitSuggestions',
            'GET',
            'admin',
            [],
            ['id' => (string) $tx],
        );

        self::assertSame(200, $res['status']);
        foreach ($res['body']['suggestions'] ?? [] as $s) {
            $ids = array_map(static fn (array $i): int => (int) $i['id'], $s['invoices'] ?? []);
            self::assertNotContains($invoiceId, $ids, 'faktura vyrovnaná dobropisem se k rekonciliaci nenabízí');
        }
        self::assertNotSame(0, $otherId);
    }

    public function testReconcileToBankTransactionSkipsOffsetAndSettlementPayments(): void
    {
        [, $invoiceId] = $this->fullyOffsetInvoice('FV-2099-CNO-R', 5000.00);
        $tx = $this->transaction($this->statement(), 5000.00);

        $thrown = null;
        try {
            $this->container->get(\MyInvoice\Service\Invoice\InvoicePaymentService::class)
                ->reconcileToBankTransaction($invoiceId, $tx);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'Platba ze zápočtu dobropisu se na bankovní pohyb navázat nesmí.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM invoice_payments WHERE bank_transaction_id = ?', [$tx]));

        $client = $this->client('Odběratel zápočtu proti účtu');
        $settled = $this->saleInvoice('FV-2099-CNO-R2', $client, 3000.00, 'invoice', 'paid');
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source)
             VALUES (?, ?, ?, 3000, 'CZK', 'settlement')"
        )->execute([$this->supplierId, $settled, self::YEAR . '-06-12']);
        $tx2 = $this->transaction($this->statement(), 3000.00);
        $this->expectException(\RuntimeException::class);
        $this->container->get(\MyInvoice\Service\Invoice\InvoicePaymentService::class)
            ->reconcileToBankTransaction($settled, $tx2);
    }

    /**
     * Pojistka v zaúčtování: kdyby platba ze zápočtu dobropisu přesto visela na pohybu
     * (data z doby před opravou), bankovní zápis 221/311 nevznikne a pohyb jde ke kontrole.
     */
    public function testBankPostingRefusesPaymentSettledByCreditNote(): void
    {
        [, $invoiceId] = $this->fullyOffsetInvoice('FV-2099-CNO-P', 10000.00);
        $tx = $this->transaction($this->statement(), 10000.00, ['match_status' => 'manual', 'matched_invoice_id' => $invoiceId]);
        $this->db->pdo()->prepare(
            "UPDATE invoice_payments SET bank_transaction_id = ? WHERE invoice_id = ? AND source = 'credit_note'"
        )->execute([$tx, $invoiceId]);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertNotSame('posted', $res['action']);
        self::assertSame('overpaid_verify', $res['reason']);
        self::assertEqualsWithDelta(0.0, $this->bank311Credit($tx), 0.001);
    }

    /**
     * Zápočet dobropisu a potom „Označit uhrazeno": faktura má dvě nenavázané platby
     * (credit_note + mark_paid). Bankovní pohyb na zbytek se musí automaticky spárovat,
     * navázat na platbu mark_paid a zaúčtovat 221/311 jen zbytkem.
     */
    public function testMarkPaidAfterOffsetIsMatchedAndPostedAutomatically(): void
    {
        [$invoiceId] = $this->partiallyOffsetInvoice('2099881101', 10000.00, 2000.00);
        $markPaid = $this->payments()->recordPayment($invoiceId, 8000.00, self::YEAR . '-06-12', ['source' => 'mark_paid']);
        self::assertTrue($markPaid['became_paid']);

        $tx = $this->transaction($this->statement(), 8000.00, ['variable_symbol' => '2099881101']);
        $match = $this->container->get(\MyInvoice\Service\Bank\StatementMatcher::class)->match($tx);
        self::assertSame('auto_exact', $match['status'] ?? null, json_encode($match, JSON_UNESCAPED_UNICODE));

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res, JSON_UNESCAPED_UNICODE));
        self::assertEqualsWithDelta(8000.00, $this->bank311Credit($tx), 0.001);
        self::assertSame($tx, (int) $this->scalar('SELECT bank_transaction_id FROM invoice_payments WHERE id = ?', [$markPaid['payment_id']]));
        self::assertEqualsWithDelta(0.0, $this->receivable311([$invoiceId]), 0.001, 'saldo faktury i dobropisu je vyrovnané');
    }

    /** Totéž s ručně spárovaným pohybem: rekonciliace nesmí skončit v ruční frontě. */
    public function testMarkPaidAfterOffsetManualMatchIsPosted(): void
    {
        [$invoiceId] = $this->partiallyOffsetInvoice('2099881102', 10000.00, 2000.00);
        $this->payments()->recordPayment($invoiceId, 8000.00, self::YEAR . '-06-12', ['source' => 'mark_paid']);
        $tx = $this->transaction($this->statement(), 8000.00, ['match_status' => 'manual', 'matched_invoice_id' => $invoiceId]);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res, JSON_UNESCAPED_UNICODE));
        self::assertEqualsWithDelta(8000.00, $this->bank311Credit($tx), 0.001);
    }

    /**
     * Odběratel zaplatil původní částku dřív, než dostal dobropis. Ruční spárování
     * nesmí platbu oříznout na zbytek po zápočtu (allocation_mismatch): zápočet padá,
     * platba se zaeviduje celá a dobropis zůstává k vrácení.
     */
    public function testFullOriginalPaymentAfterOffsetReleasesOffsetOnManualMatch(): void
    {
        [$invoiceId, $creditNoteId] = $this->partiallyOffsetInvoice('2099881103', 10000.00, 2000.00);
        $tx = $this->transaction($this->statement(), 10000.00);

        $res = $this->callAction(
            $this->container->get(\MyInvoice\Action\Bank\BankStatementAction::class),
            'manualMatch',
            'POST',
            'admin',
            ['invoice_id' => $invoiceId],
            ['id' => (string) $tx],
        );

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('posted', $res['body']['posting']['action'] ?? null, json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertEqualsWithDelta(10000.00, $this->bank311Credit($tx), 0.001);
        self::assertSame('paid', $this->invoiceStatus($invoiceId));
        self::assertSame('issued', $this->invoiceStatus($creditNoteId), 'dobropis je zase k vrácení penězi');
        self::assertSame(0, $this->offsetCount($creditNoteId));
    }

    public function testFullOriginalPaymentAfterOffsetIsMatchedAutomatically(): void
    {
        [$invoiceId, $creditNoteId] = $this->partiallyOffsetInvoice('2099881104', 10000.00, 2000.00);
        $tx = $this->transaction($this->statement(), 10000.00, ['variable_symbol' => '2099881104']);

        $match = $this->container->get(\MyInvoice\Service\Bank\StatementMatcher::class)->match($tx);
        self::assertSame('auto_exact', $match['status'] ?? null, json_encode($match, JSON_UNESCAPED_UNICODE));
        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res, JSON_UNESCAPED_UNICODE));
        self::assertEqualsWithDelta(10000.00, $this->bank311Credit($tx), 0.001);
        self::assertSame('issued', $this->invoiceStatus($creditNoteId));
    }

    /**
     * Cizoměnový dobropis s jiným kurzem než faktura: po zápočtu a úhradě zbytku by na 311
     * zůstal kurzový zbytek (200 EUR × rozdíl kurzů) a kontrola zaplacených dokladů
     * s otevřeným saldem by ho hlásila. Zápočet se proto v PÚ nenabízí.
     */
    public function testForeignCurrencyOffsetWithDifferentRateIsRefusedAndClosingCheckStaysClean(): void
    {
        [$invoiceId, $creditNoteId] = $this->foreignPair('2099881201', 25.000, 24.000);

        $state = $this->offsets->forDocument($this->supplierId, 'invoice', $creditNoteId);
        $result = $this->offsets->applyForInvoice($this->supplierId, $creditNoteId, $this->userId);

        // Odběratel zaplatí rozdíl 800 EUR, 311 se odúčtuje kurzem předpisu faktury.
        $tx = $this->transaction($this->statement(), 800.00, ['currency' => 'EUR']);
        $this->payments()->recordPayment($invoiceId, 800.00, self::YEAR . '-06-15', ['source' => 'bank', 'bank_transaction_id' => $tx]);
        $this->postEntry('bank', $tx, '221', '311', 20000.00);

        $open = array_filter(
            $this->container->get(\MyInvoice\Repository\ClosingRepository::class)->paidInvoicesOpenSaldo($this->supplierId, self::YEAR . '-12-31'),
            static fn (array $r): bool => (int) $r['id'] === $invoiceId,
        );
        self::assertSame([], array_values($open), 'zaplacená faktura nesmí mít na 311 kurzový zbytek');
        self::assertFalse($state['can_offset']);
        self::assertSame('exchange_rate_mismatch', $state['reason']);
        self::assertNull($result['offset_id']);
    }

    public function testForeignCurrencyOffsetWithSameRateStaysAvailable(): void
    {
        [$invoiceId, $creditNoteId] = $this->foreignPair('2099881202', 25.000, 25.000);

        $result = $this->offsets->applyForInvoice($this->supplierId, $creditNoteId, $this->userId);

        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        self::assertEqualsWithDelta(800.00, $this->remaining($invoiceId), 0.001);
    }

    public function testForeignCurrencyPurchaseOffsetWithDifferentRateIsRefused(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $vendor = $this->client('Dodavatel EUR');
        $invoiceId = $this->purchaseInvoice('PF-2099-CNO-EUR', $vendor, 1000.00);
        $creditNoteId = $this->purchaseInvoice('PF-2099-CNO-EUR-D', $vendor, -200.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = ? WHERE id = ?')
            ->execute([$eur, 25.0, $invoiceId]);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = ?, parent_purchase_invoice_id = ? WHERE id = ?')
            ->execute([$eur, 24.0, $invoiceId, $creditNoteId]);

        $result = $this->offsets->applyForPurchase($this->supplierId, $creditNoteId, $this->userId);

        self::assertNull($result['offset_id']);
        self::assertSame('exchange_rate_mismatch', $result['reason']);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /**
     * EUR faktura 1000 a dobropis −200 s předpisy v kurzu svého dne.
     *
     * @return array{0:int, 1:int} [faktura, dobropis]
     */
    private function foreignPair(string $varsymbol, float $invoiceRate, float $creditNoteRate): array
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $client = $this->client('Odběratel ' . $varsymbol);
        $invoiceId = $this->saleInvoice($varsymbol, $client, 1000.00);
        $creditNoteId = $this->saleInvoice($varsymbol . '9', $client, -200.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE invoices SET currency_id = ?, exchange_rate = ? WHERE id = ?')
            ->execute([$eur, $invoiceRate, $invoiceId]);
        $this->db->pdo()->prepare('UPDATE invoices SET currency_id = ?, exchange_rate = ?, parent_invoice_id = ? WHERE id = ?')
            ->execute([$eur, $creditNoteRate, $invoiceId, $creditNoteId]);
        $this->postPredpis('invoice', $invoiceId, '311', '602', round(1000 * $invoiceRate, 2));
        $this->postPredpis('invoice', $creditNoteId, '602', '311', round(200 * $creditNoteRate, 2));
        return [$invoiceId, $creditNoteId];
    }

    private function postEntry(string $sourceType, int $sourceId, string $debit, string $credit, float $amount): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $debitCode = isset($map[$debit]) ? $debit : (string) array_key_first(array_filter(
            $map,
            static fn ($v, $k): bool => str_starts_with((string) $k, $debit),
            ARRAY_FILTER_USE_BOTH,
        ));
        return $this->journal->insert([
            'supplier_id' => $this->supplierId,
            'period_id'   => $this->periodId,
            'entry_date'  => self::YEAR . '-06-15',
            'document_no' => 'TEST-' . $sourceType . '-' . $sourceId,
            'description' => 'Úhrada',
            'source_type' => $sourceType,
            'source_id'   => $sourceId,
            'posted_at'   => date('Y-m-d H:i:s'),
            'posted_by'   => $this->userId,
        ], [
            ['account_id' => $map[$debitCode]['id'], 'side' => 'debit', 'amount' => $amount],
            ['account_id' => $map[$credit]['id'], 'side' => 'credit', 'amount' => $amount],
        ]);
    }

    /**
     * Faktura a dobropis s předpisy, ručně započtené. Zbývá uhradit = total − credit.
     *
     * @return array{0:int, 1:int} [faktura, dobropis]
     */
    private function partiallyOffsetInvoice(string $varsymbol, float $total, float $credit): array
    {
        $client = $this->client('Odběratel ' . $varsymbol);
        $invoiceId = $this->saleInvoice($varsymbol, $client, $total);
        $creditNoteId = $this->saleInvoice($varsymbol . '9', $client, -$credit, 'credit_note');
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ? WHERE id = ?')
            ->execute([$invoiceId, $creditNoteId]);
        $this->postPredpis('invoice', $invoiceId, '311', '602', $total);
        $this->postPredpis('invoice', $creditNoteId, '602', '311', $credit);

        $result = $this->offsets->applyForInvoice($this->supplierId, $creditNoteId, $this->userId);
        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        self::assertEqualsWithDelta($total - $credit, $this->remaining($invoiceId), 0.001);
        return [$invoiceId, $creditNoteId];
    }

    private function payments(): \MyInvoice\Service\Invoice\InvoicePaymentService
    {
        return $this->container->get(\MyInvoice\Service\Invoice\InvoicePaymentService::class);
    }

    /**
     * Faktura s předpisem 311/602 a dobropis na plnou výši s předpisem 602/311,
     * ručně započtené. Faktura je zaplacená jedinou platbou `credit_note`.
     *
     * @return array{0:int, 1:int} [klient, faktura]
     */
    private function fullyOffsetInvoice(string $varsymbol, float $total): array
    {
        $client = $this->client('Odběratel ' . $varsymbol);
        $invoiceId = $this->saleInvoice($varsymbol, $client, $total);
        $creditNoteId = $this->saleInvoice($varsymbol . '-D', $client, -$total, 'credit_note');
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ? WHERE id = ?')
            ->execute([$invoiceId, $creditNoteId]);
        $this->postPredpis('invoice', $invoiceId, '311', '602', $total);
        $this->postPredpis('invoice', $creditNoteId, '602', '311', $total);

        $result = $this->offsets->applyForInvoice($this->supplierId, $creditNoteId, $this->userId);
        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        self::assertSame('paid', $this->invoiceStatus($invoiceId));
        return [$client, $invoiceId];
    }

    private function bank311Credit(int $txId): float
    {
        return (float) $this->scalar(
            "SELECT COALESCE(SUM(l.amount), 0)
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.supplier_id = ? AND e.source_type = 'bank' AND e.source_id = ?
                AND e.reversed_by IS NULL AND l.side = 'credit' AND a.account_code LIKE '311%'",
            [$this->supplierId, $txId],
        );
    }

    /**
     * Zůstatek 311 ze všech zápisů daných faktur, jejich dobropisů a bankovních pohybů,
     * které je hradí.
     *
     * @param list<int> $invoiceIds
     */
    private function receivable311(array $invoiceIds): float
    {
        $place = implode(',', array_fill(0, count($invoiceIds), '?'));
        return (float) $this->scalar(
            "SELECT COALESCE(SUM(CASE l.side WHEN 'debit' THEN l.amount ELSE -l.amount END), 0)
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.supplier_id = ? AND e.reversed_by IS NULL AND a.account_code LIKE '311%'
                AND ((e.source_type = 'invoice' AND e.source_id IN (
                         SELECT id FROM invoices WHERE id IN ($place) OR parent_invoice_id IN ($place)))
                  OR (e.source_type = 'bank' AND e.source_id IN (
                         SELECT bank_transaction_id FROM invoice_payments WHERE invoice_id IN ($place))))",
            [$this->supplierId, ...$invoiceIds, ...$invoiceIds, ...$invoiceIds],
        );
    }

    /** @return array{0:int, 1:int} */
    private function issuedPair(string $varsymbol, float $invoiceTotal, float $creditNoteTotal): array
    {
        $client = $this->client('Odběratel ' . $varsymbol);
        $invoiceId = $this->saleInvoice($varsymbol, $client, $invoiceTotal);
        $creditNoteId = $this->saleInvoice($varsymbol . '-D', $client, $creditNoteTotal, 'credit_note');
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ? WHERE id = ?')
            ->execute([$invoiceId, $creditNoteId]);
        return [$invoiceId, $creditNoteId];
    }

    private function enableAutoOffset(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET credit_note_auto_offset = 1 WHERE id = ?')->execute([$this->supplierId]);
    }

    private function offsetCount(int $creditNoteId): int
    {
        return (int) $this->scalar(
            "SELECT COUNT(*) FROM credit_note_offsets WHERE doc_type = 'invoice' AND credit_note_id = ?",
            [$creditNoteId],
        );
    }

    private function paymentCount(int $invoiceId): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = ?', [$invoiceId]);
    }

    private function invoiceStatus(int $id): string
    {
        return (string) $this->scalar('SELECT status FROM invoices WHERE id = ?', [$id]);
    }

    private function remaining(int $id): float
    {
        return (float) $this->scalar('SELECT amount_to_pay - paid_total FROM invoices WHERE id = ?', [$id]);
    }

    /** @param list<int|string> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
}
