<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Action\Accounting\Bank\BankTransactionPostingAction;
use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Action\Bank\BankTransactionOriginalAmountAction;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Úhrada cizoměnové přijaté zálohy z účtu v jiné měně (issue #530).
 *
 * Záloha nemá předpis, úhrada proto kurzový rozdíl nevytváří: na účet zálohy 314 jde
 * skutečně zaplacená korunová částka a řádek nese cizoměnovou stopu uhrazené části zálohy.
 * Rozdíl proti kurzu konečné faktury vznikne až při čerpání zálohy.
 */
#[Group('integration')]
final class PurchaseAdvanceCrossCurrencyPaymentTest extends BankPostingTestCase
{
    private int $eurId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $id = (int) ($this->db->pdo()->query("SELECT id FROM currencies WHERE code='EUR' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->eurId = $id !== 0 ? $id : $this->currencyRow($this->supplierId, 'EUR');
    }

    public function testOriginalCzkAmountUnblocksMatchedEurAdvanceAndFinalClearsItsCzkAmount(): void
    {
        $vendor = $this->client('Dodavatel CZK zálohy hrazené v EUR');
        $this->analyticAccount($this->supplierId, '314.610', 'Zálohy dodavatele');
        $this->db->pdo()->prepare('UPDATE clients SET advance_paid_account_code = ? WHERE id = ?')
            ->execute(['314.610', $vendor]);
        $advance = $this->purchaseInvoice('ZF-CZK-EUR', $vendor, 38720.00, 'advance');
        $tx = $this->eurTransfer(-1588.07);
        $res = $this->callAction($this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $advance], ['id' => (string) $tx]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        $suggestion = $this->suggestionRepo->pendingForTx($this->supplierId, $tx);
        self::assertSame('cross_currency', $suggestion['note'] ?? null);
        self::assertSame('blocked', $suggestion['status'] ?? null);

        $res = $this->callAction($this->container->get(BankTransactionOriginalAmountAction::class), '__invoke', 'PUT', 'admin',
            ['amount' => '38 720,00', 'currency' => 'CZK'], ['id' => (string) $tx]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        self::assertSame('posted', $res['body']['data']['posting']['action'] ?? $res['body']['posting']['action'] ?? null, json_encode($res['body']));
        $entry = $this->liveEntry($tx);
        self::assertNotNull($entry);
        $lines = $this->linesByAccountCode($entry);
        self::assertSame(38720.00, $lines['314.610']['debit']);
        self::assertSame(38788.61, $lines['221.003']['credit']);
        self::assertSame(68.61, $lines['563']['debit']);
        self::assertArrayNotHasKey('663', $lines);
        self::assertSame('superseded', $this->suggestionRow((int) $suggestion['id'])['status']);
        $rawLines = $this->journal->find($entry, $this->supplierId)['lines'];
        self::assertCount(3, $rawLines);
        $bank = array_find($rawLines, static fn (array $line): bool => $line['side'] === 'credit');
        self::assertSame('EUR', $bank['currency_code']);
        self::assertSame(1588.07, (float) $bank['amount_foreign']);
        self::assertSame(24.425, (float) $bank['fx_rate']);
        self::assertNull($this->line314($entry)['currency_code']);
        self::assertSame(38720.00, $this->settledInDocumentCurrency($advance));
        self::assertSame($entry, $this->service->handleTransaction($tx, $this->userId)['entry_id']);

        $final = $this->purchaseInvoice('PF-CZK-EUR', $vendor, 38720.00);
        $finalDate = self::YEAR . '-11-20';
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ?, advance_paid_amount = ?,
            issue_date = ?, tax_date = ?, received_at = ? WHERE id = ?')
            ->execute([$advance, 38720.00, $finalDate, $finalDate, $finalDate, $final]);
        $this->db->pdo()->prepare("INSERT INTO purchase_invoice_items
            (purchase_invoice_id, description, quantity, unit, unit_price_without_vat,
             vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
            VALUES (?, 'Položka', 1, 'ks', 38720, (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 0, 38720, 0, 38720, 0)")
            ->execute([$final]);
        $finalLines = $this->posting->buildFromPurchaseInvoice($this->supplierId, $final);
        $finalEntry = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $final, $finalLines,
            ['entry_date' => $finalDate, 'posted' => true]);
        $finalLines = $this->linesByAccountCode($finalEntry);
        self::assertSame(38720.00, $finalLines['314.610']['credit'] ?? null, json_encode($finalLines));
        self::assertArrayNotHasKey('563', $finalLines);
        self::assertArrayNotHasKey('663', $finalLines);

        $res = $this->callAction($this->container->get(BankStatementAction::class), 'unmatch', 'POST', 'admin', [], ['id' => (string) $tx]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        self::assertNull($this->liveEntry($tx));
        self::assertSame(0.0, $this->settledInDocumentCurrency($advance));
        $reversedBy = $this->journal->find($entry, $this->supplierId)['reversed_by'];
        self::assertGreaterThan(0, (int) $reversedBy);
    }

    public function testUserCanPostPreviewOfPreviouslyBlockedEurPaymentOnCzkAdvance(): void
    {
        $advance = $this->purchaseInvoice('ZF-CZK-EUR-MANUAL', $this->client('Dodavatel manuální CZK zálohy'), 38720.00, 'advance');
        $tx = $this->eurTransfer(-1588.07, 'manual');
        $this->paymentMatch($tx, $advance, 1588.07);
        $blocked = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('cross_currency', $blocked['reason']);
        $this->setOriginalAmount($tx, 38720.00, 'CZK');

        $preview = $this->service->previewTransaction($this->supplierId, $tx);
        self::assertNull($preview['reason'], json_encode($preview));
        self::assertSame(['314', '221.003', '563'], array_column($preview['lines'], 'account_code'));
        self::assertNull($this->liveEntry($tx));

        $action = $this->container->get(BankTransactionPostingAction::class);
        $this->setOriginalAmount($tx, 38700.00, 'CZK');
        $stale = $this->callAction($action, 'post', 'POST', 'admin',
            ['from_match' => true, 'match_fingerprint' => $preview['match_fingerprint']], ['id' => (string) $tx]);
        self::assertSame(409, $stale['status'], json_encode($stale['body']));
        self::assertSame('match_preview_changed', $stale['body']['error']['code']);
        self::assertNull($this->liveEntry($tx));

        $this->setOriginalAmount($tx, 38720.00, 'CZK');
        $res = $this->callAction($action, 'post', 'POST', 'admin',
            ['from_match' => true, 'match_fingerprint' => $preview['match_fingerprint']], ['id' => (string) $tx]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        $entryId = $this->liveEntry($tx);
        self::assertNotNull($entryId);
        self::assertSame('superseded', $this->suggestionRow((int) $blocked['suggestion_id'])['status']);
        self::assertSame(38720.00, $this->linesByAccountCode($entryId)['314']['debit']);
        self::assertSame(38720.00, $this->settledInDocumentCurrency($advance));
    }

    public function testPartialEurPaymentCreditsExchangeGainAndLeavesCzkAdvanceOpen(): void
    {
        $advance = $this->purchaseInvoice('ZF-CZK-EUR-PART', $this->client('Dodavatel CZK zálohy hrazené po částech'), 10000.00, 'advance');
        $tx = $this->eurTransfer(-200.00);
        $this->setOriginalAmount($tx, 5000.00, 'CZK');
        $res = $this->callAction($this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $advance], ['id' => (string) $tx]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        $entryId = $this->liveEntry($tx);
        self::assertNotNull($entryId);
        $lines = $this->linesByAccountCode($entryId);
        self::assertSame(5000.00, $lines['314']['debit']);
        self::assertSame(4885.00, $lines['221.003']['credit']);
        self::assertSame(115.00, $lines['663']['credit']);
        self::assertSame(5000.00, $this->settledInDocumentCurrency($advance));
        $status = $this->db->pdo()->prepare('SELECT status, paid_at FROM purchase_invoices WHERE supplier_id = ? AND id = ?');
        $status->execute([$this->supplierId, $advance]);
        $status = $status->fetch();
        self::assertSame('received', $status['status']);
        self::assertNull($status['paid_at']);
    }

    #[TestWith([38720.00, 'USD'])]
    #[TestWith([40000.00, 'CZK'])]
    #[TestWith([5000.00, 'CZK'])]
    public function testMismatchedOriginalAmountLeavesEurPaymentBlocked(float $amount, string $currency): void
    {
        $advance = $this->purchaseInvoice('ZF-CZK-EUR-BAD', $this->client('Dodavatel CZK zálohy'), 38720.00, 'advance');
        $tx = $this->eurTransfer(-1588.07, 'manual');
        $this->paymentMatch($tx, $advance, 1588.07);
        $this->setOriginalAmount($tx, $amount, $currency);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('cross_currency', $res['reason']);
        self::assertSame('blocked', $this->suggestionRow((int) $res['suggestion_id'])['status']);
        self::assertNull($this->liveEntry($tx));
        $preview = $this->service->previewTransaction($this->supplierId, $tx);
        self::assertSame('cross_currency', $preview['reason']);
    }

    public function testDocumentCurrencyPortionOfEurPaymentClearsCzkInvoiceAtNominalValue(): void
    {
        $purchase = $this->purchaseInvoice('PF-CZK-EUR-PART', $this->client('Dodavatel CZK faktury'), 50000.00);
        $this->postPredpis('purchase_invoice', $purchase, '518', '321', 50000.00);
        $tx = $this->eurTransfer(-1588.07, 'manual');
        $this->paymentMatch($tx, $purchase, 1588.07);
        $this->setOriginalAmount($tx, 38720.00, 'CZK');

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $lines = $this->linesByAccountCode((int) $res['entry_id']);
        self::assertSame(38720.00, $lines['321']['debit']);
        self::assertSame(38788.61, $lines['221.003']['credit']);
        self::assertSame(68.61, $lines['563']['debit']);
        self::assertSame(38720.00, $this->settledInDocumentCurrency($purchase));
    }

    public function testPreviouslyBlockedEurPaymentOfCzkInvoiceCanBeConfirmedExactlyOnce(): void
    {
        $purchase = $this->purchaseInvoice('PF-CZK-EUR-BLOCKED', $this->client('Dodavatel CZK faktury 569,99'), 569.99);
        $this->postPredpis('purchase_invoice', $purchase, '518', '321', 569.99);
        $tx = $this->eurTransfer(-23.42, 'manual', 24.345);
        $this->paymentMatch($tx, $purchase, 23.42);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid' WHERE id = ?")->execute([$purchase]);
        $closing = $this->container->get(ClosingRepository::class);
        $saldo = fn () => array_find($closing->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-11-30'),
            static fn (array $row): bool => $row['id'] === $purchase);
        self::assertSame(['marked_paid_unposted'], $saldo()['issues'] ?? null);
        $blocked = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('cross_currency', $blocked['reason']);
        self::assertSame('blocked', $this->suggestionRow((int) $blocked['suggestion_id'])['status']);
        $this->setOriginalAmount($tx, 569.99, 'CZK');

        $action = $this->container->get(BankTransactionPostingAction::class);
        $args = ['id' => (string) $tx];
        $previewResponse = $this->callAction($action, 'preview', 'GET', 'admin', [], $args);
        self::assertSame(200, $previewResponse['status'], json_encode($previewResponse['body']));
        $preview = $previewResponse['body']['data'] ?? $previewResponse['body'];
        self::assertTrue($preview['matched']);
        self::assertNull($preview['reason']);
        self::assertSame(['321', '221.003', '563'], array_column($preview['lines'], 'account_code'));
        self::assertSame([569.99, 570.16, 0.17], array_column($preview['lines'], 'amount'));
        self::assertSame('EUR', $preview['lines'][1]['currency_code']);
        self::assertSame(23.42, $preview['lines'][1]['amount_foreign']);
        self::assertSame(24.345, $preview['lines'][1]['fx_rate']);

        $confirm = ['from_match' => true, 'match_fingerprint' => $preview['match_fingerprint']];
        $confirmed = $this->callAction($action, 'post', 'POST', 'admin', $confirm, $args);
        self::assertSame(200, $confirmed['status'], json_encode($confirmed['body']));
        $entryId = $this->liveEntry($tx);
        self::assertNotNull($entryId);
        $booked = $this->linesByAccountCode($entryId);
        self::assertSame(569.99, $booked['321']['debit']);
        self::assertSame(570.16, $booked['221.003']['credit']);
        self::assertSame(0.17, $booked['563']['debit']);
        self::assertSame(569.99, $this->settledInDocumentCurrency($purchase));
        self::assertNull($saldo());
        foreach ([[], ['currency' => 'CZK', 'amount' => 510.00]] as $body) {
            $changed = $this->callAction($this->container->get(BankTransactionOriginalAmountAction::class), '__invoke', 'PUT', 'admin', $body, $args);
            self::assertSame(409, $changed['status'], json_encode($changed['body']));
            self::assertSame(569.99, $this->settledInDocumentCurrency($purchase));
        }
        self::assertSame('superseded', $this->suggestionRow((int) $blocked['suggestion_id'])['status']);

        $repeated = $this->callAction($action, 'post', 'POST', 'admin', $confirm, $args);
        self::assertSame(409, $repeated['status']);
        self::assertSame('already_posted', $repeated['body']['error']['code']);
        self::assertSame($entryId, $this->service->handleTransaction($tx, $this->userId)['entry_id']);
        self::assertSame($booked, $this->linesByAccountCode($entryId));
        self::assertSame(1, $this->entryCountForTx($tx));
    }

    /** Kroky z issue: záloha 300 EUR kurzem 25, korunová platba 7 350 Kč spárovaná přes API. */
    public function testCzkPaymentOfEurAdvanceMatchedViaApiPostsActualCzkTo314(): void
    {
        $advance = $this->eurAdvance('ZF-EUR-530', 300.00, 25.00);
        $tx = $this->transaction($this->statement(), -7350.00, ['currency' => 'CZK']);

        $res = $this->callAction(
            $this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $advance], ['id' => (string) $tx],
        );
        self::assertSame(200, $res['status'], json_encode($res['body']));

        $entry = $this->liveEntry($tx);
        self::assertNotNull($entry, 'Párování korunové platby se zálohou v EUR musí vytvořit zápis.');
        $lines = $this->linesByAccountCode($entry);
        self::assertEqualsWithDelta(7350.00, $lines['314']['debit'], 0.001, '314 MD = skutečně zaplacené koruny.');
        self::assertEqualsWithDelta(7350.00, $lines['221']['credit'], 0.001);
        self::assertArrayNotHasKey('563', $lines, 'Úhrada zálohy kurzový rozdíl nevytváří.');
        self::assertArrayNotHasKey('663', $lines);

        $trace = $this->line314($entry);
        self::assertSame('EUR', $trace['currency_code']);
        self::assertEqualsWithDelta(300.00, (float) $trace['amount_foreign'], 0.001, 'Platba v toleranci uhradila celou zálohu.');
        self::assertEqualsWithDelta(24.50, (float) $trace['fx_rate'], 0.000001);
    }

    public function testPartialCzkPaymentCarriesProportionalEurTrace(): void
    {
        $advance = $this->eurAdvance('ZF-EUR-530-P', 300.00, 25.00);
        $tx = $this->transaction($this->statement(), -2500.00, ['match_status' => 'manual', 'currency' => 'CZK']);
        $this->paymentMatch($tx, $advance, 2500.00);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $trace = $this->line314((int) $res['entry_id']);
        self::assertEqualsWithDelta(2500.00, (float) $trace['amount'], 0.001);
        self::assertEqualsWithDelta(100.00, (float) $trace['amount_foreign'], 0.001, 'Částečná platba = koruny / kurz zálohy, stejně jako úhrada dokladu.');
    }

    public function testUsdPaymentOfEurAdvancePostsBankValueTo314(): void
    {
        $advance = $this->eurAdvance('ZF-EUR-530-U', 100.00, 25.00);
        $this->db->pdo()->prepare(
            'INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, "USD", 22.00)
             ON DUPLICATE KEY UPDATE rate = VALUES(rate)'
        )->execute([self::YEAR . '-06-15']);
        $tx = $this->transaction($this->statement(), -110.00, ['match_status' => 'manual', 'currency' => 'USD']);
        $this->paymentMatch($tx, $advance, 110.00);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $lines = $this->linesByAccountCode((int) $res['entry_id']);
        self::assertEqualsWithDelta(2420.00, $lines['314']['debit'], 0.001, '110 USD × 22.');
        self::assertEqualsWithDelta(2420.00, $lines['221']['credit'], 0.001);
        self::assertSame('EUR', $this->line314((int) $res['entry_id'])['currency_code']);
    }

    /** Rozdělení jedné korunové platby na eurovou fakturu a eurovou zálohu. */
    public function testCzkPaymentSplitAcrossEurInvoiceAndEurAdvancePostsBoth(): void
    {
        $vendor = $this->client('Dodavatel EUR rozdělení');
        $invoice = $this->eurDocument('PF-EUR-530-S', 100.00, 25.00, 'invoice', $vendor);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 2500.00);
        $this->db->pdo()->prepare(
            "UPDATE journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id
                JOIN chart_of_accounts a ON a.id = l.account_id
                SET l.currency_code = 'EUR', l.fx_rate = 25, l.amount_foreign = 100
              WHERE e.source_type = 'purchase_invoice' AND e.source_id = ? AND a.account_code = '321'"
        )->execute([$invoice]);
        $advance = $this->eurDocument('ZF-EUR-530-S', 200.00, 25.00, 'advance', $vendor);
        $tx = $this->transaction($this->statement(), -7400.00, ['match_status' => 'manual', 'currency' => 'CZK']);
        $this->paymentMatch($tx, $invoice, 2450.00);
        $this->paymentMatch($tx, $advance, 4950.00);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], json_encode($res));
        $lines = $this->linesByAccountCode((int) $res['entry_id']);
        self::assertEqualsWithDelta(4950.00, $lines['314']['debit'], 0.001, 'Záloha dostane svou korunovou alokaci.');
        self::assertEqualsWithDelta(2500.00, $lines['321']['debit'], 0.001, 'Faktura se odúčtuje kurzem předpisu.');
        self::assertEqualsWithDelta(7400.00, $lines['221']['credit'], 0.001);
        self::assertEqualsWithDelta(50.00, $lines['663']['credit'] ?? 0.0, 0.001, 'Kurzový zisk jen z faktury.');
        self::assertEqualsWithDelta(200.00, (float) $this->line314((int) $res['entry_id'])['amount_foreign'], 0.001, 'Alokace v kurzové toleranci uhradila celou zálohu.');
    }

    private function eurAdvance(string $number, float $total, float $rate): int
    {
        return $this->eurDocument($number, $total, $rate, 'advance', $this->client('Dodavatel EUR ' . $number));
    }

    private function eurTransfer(float $amount, string $matchStatus = 'unmatched', float $rate = 24.425): int
    {
        $date = self::YEAR . '-11-13';
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, 'EUR', ?)
                       ON DUPLICATE KEY UPDATE rate = VALUES(rate)")->execute([$date, $rate]);
        $statement = $this->statement();
        $pdo->prepare("UPDATE bank_statements SET currency = 'EUR', statement_date = ? WHERE id = ?")->execute([$date, $statement]);
        $pdo->prepare("UPDATE supplier_bank_accounts SET analytic_suffix = NULL WHERE supplier_id = ? AND analytic_suffix = '003'")
            ->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO supplier_bank_accounts
                (supplier_id, label, account_number, bank_code, bank_code_norm, currency,
                 account_canonical, kind, analytic_suffix, source, is_active)
             VALUES (?, 'Test EUR', ?, ?, ?, 'EUR', ?, 'current', '003', 'manual', 1)
             ON DUPLICATE KEY UPDATE analytic_suffix = VALUES(analytic_suffix), is_active = 1")
            ->execute([$this->supplierId, self::ACCOUNT, self::BANK_CODE, self::BANK_CODE, self::ACCOUNT]);
        return $this->transaction($statement, $amount, ['currency' => 'EUR', 'posted_at' => $date, 'match_status' => $matchStatus]);
    }

    private function setOriginalAmount(int $tx, float $amount, string $currency): void
    {
        $this->db->pdo()->prepare('UPDATE bank_transactions SET original_amount = ?, original_currency = ? WHERE id = ?')
            ->execute([-$amount, $currency, $tx]);
    }

    private function settledInDocumentCurrency(int $purchase): float
    {
        $settled = PurchaseSettledExpr::settled('pi');
        $stmt = $this->db->pdo()->prepare("SELECT {$settled} FROM purchase_invoices pi WHERE pi.supplier_id = ? AND pi.id = ?");
        $stmt->execute([$this->supplierId, $purchase]);
        return (float) $stmt->fetchColumn();
    }

    private function eurDocument(string $number, float $total, float $rate, string $kind, int $vendor): int
    {
        $issue = self::YEAR . '-06-10';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, ?, ?, "full", ?, ?, ?, ?, ?, ?, 0, 0, ?, 0, ?, "booked", ?)'
        )->execute([
            $this->supplierId, $vendor, $number, '{"company_name":"Dodavatel EUR"}', $kind, $issue, $issue, $issue, $issue,
            $this->eurId, $rate, $total, $total, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function liveEntry(int $txId): ?int
    {
        $id = $this->db->pdo()->query(
            "SELECT id FROM journal_entries WHERE supplier_id = {$this->supplierId}
              AND source_type = 'bank' AND source_id = {$txId} AND reversed_by IS NULL LIMIT 1"
        )->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** @return array<string,mixed> */
    private function line314(int $entryId): array
    {
        foreach ($this->journal->find($entryId, $this->supplierId)['lines'] as $line) {
            if (str_starts_with($this->accountCode((int) $line['account_id']), '314')) {
                return $line;
            }
        }
        self::fail('Zápis nemá řádek 314.');
    }
}
