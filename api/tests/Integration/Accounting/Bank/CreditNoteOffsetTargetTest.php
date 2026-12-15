<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\CreatePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Service\Accounting\InvoiceSettlementService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\Accounting\SettlementException;
use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Support\Sql\PayablePredicate;
use MyInvoice\Support\Sql\ReceivablePredicate;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Zápočet dobropisu proti JINÉ faktuře téhož partnera podle dohody o zápočtu (podvojné
 * účetnictví). Přijatý dobropis opravuje zaplacenou fakturu A; dohoda ho k datu účinnosti
 * započte proti otevřené faktuře B téhož dodavatele. Nic se neúčtuje (obojí visí na 321
 * téhož dodavatele), ale B i dobropis musí být k datu dohody vyrovnané v saldokontu
 * i v kontrole uzávěrky (K3) a vazba dobropisu na A zůstává.
 */
#[Group('integration')]
final class CreditNoteOffsetTargetTest extends BankPostingTestCase
{
    private const AGREEMENT_ON = self::YEAR . '-11-25';

    private CreditNoteOffsetService $offsets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offsets = $this->container->get(CreditNoteOffsetService::class);
    }

    public function testPurchaseCreditNoteOffsetAgainstOtherInvoiceOfSameVendor(): void
    {
        $f = $this->purchaseCase('CNT-P1');
        $entries = $this->entryCount();

        $state = $this->offsets->forDocument($this->supplierId, 'purchase_invoice', $f['cn']);
        self::assertFalse($state['can_offset']);
        self::assertSame('parent_not_open', $state['reason']);
        self::assertTrue($state['can_choose_target']);
        self::assertSame([$f['b']], array_column($state['targets'], 'id'));
        self::assertEqualsWithDelta(2520.00, (float) $state['amount'], 0.001);
        self::assertContains($f['a'], array_column($this->closing()->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id'),
            'bez zápočtu visí dobropis ve skupině zaplacené opravované faktury');

        $result = $this->offsets->applyForPurchase($this->supplierId, $f['cn'], $this->userId, $f['b'], self::AGREEMENT_ON);

        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        $row = $this->row('SELECT invoice_id, amount, offset_on FROM credit_note_offsets WHERE id = ?', [$result['offset_id']]);
        self::assertSame($f['b'], (int) $row['invoice_id']);
        self::assertEqualsWithDelta(2520.00, (float) $row['amount'], 0.001);
        self::assertSame(self::AGREEMENT_ON, (string) $row['offset_on']);
        self::assertSame($f['a'], (int) $this->scalar('SELECT parent_purchase_invoice_id FROM purchase_invoices WHERE id = ?', [$f['cn']]),
            'vazba dobropisu na opravovanou fakturu zůstává');
        foreach ([$f['cn'], $f['b']] as $id) {
            $doc = $this->row('SELECT status, DATE(paid_at) AS paid_on FROM purchase_invoices WHERE id = ?', [$id]);
            self::assertSame('paid', (string) $doc['status']);
            self::assertSame(self::AGREEMENT_ON, (string) $doc['paid_on']);
        }
        self::assertSame($entries, $this->entryCount(), 'zápočet dobropisu se neúčtuje');

        $k3 = array_column($this->closing()->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id');
        self::assertNotContains($f['a'], $k3);
        self::assertNotContains($f['b'], $k3);
        self::assertSame([], $this->openItems('321', self::YEAR . '-12-31', $f['vendor']), 'k rozvahovému dni je dodavatel vyrovnaný');
        self::assertEqualsCanonicalizing([$f['cn'], $f['b']], array_column($this->openItems('321', self::YEAR . '-11-24', $f['vendor']), 'doc_id'),
            'před dnem dohody jsou dobropis i faktura B otevřené');
    }

    public function testIssuedCreditNoteOffsetAgainstOtherInvoiceIsSymmetricAndRevertable(): void
    {
        $f = $this->issuedCase('2099771');

        $state = $this->offsets->forDocument($this->supplierId, 'invoice', $f['cn']);
        self::assertSame('parent_not_open', $state['reason']);
        self::assertSame([$f['b']], array_column($state['targets'], 'id'));

        $result = $this->offsets->applyForInvoice($this->supplierId, $f['cn'], $this->userId, $f['b'], self::AGREEMENT_ON);

        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        self::assertSame('paid', $this->invoiceStatus($f['b']));
        self::assertSame('paid', $this->invoiceStatus($f['cn']));
        self::assertSame($f['a'], (int) $this->scalar('SELECT parent_invoice_id FROM invoices WHERE id = ?', [$f['cn']]));
        self::assertSame(self::AGREEMENT_ON, (string) $this->scalar(
            "SELECT paid_on FROM invoice_payments WHERE invoice_id = ? AND source = 'credit_note'", [$f['b']],
        ));
        $k3 = array_column($this->closing()->paidInvoicesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id');
        self::assertNotContains($f['a'], $k3);
        self::assertNotContains($f['b'], $k3);
        self::assertSame([], $this->openItems('311', self::YEAR . '-12-31', $f['client']));

        self::assertSame(1, $this->offsets->revertForDocument($this->supplierId, 'invoice', $f['cn']));

        self::assertSame('issued', $this->invoiceStatus($f['b']));
        self::assertSame('issued', $this->invoiceStatus($f['cn']));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = ? AND source = 'credit_note'", [$f['b']]));
        self::assertContains($f['a'], array_column($this->closing()->paidInvoicesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id'),
            'po zrušení zápočtu visí dobropis zase u opravované faktury');
    }

    public function testPurchaseRevertReopensTargetAndCreditNote(): void
    {
        $f = $this->purchaseCase('CNT-P2');
        $this->offsets->applyForPurchase($this->supplierId, $f['cn'], $this->userId, $f['b'], self::AGREEMENT_ON);

        self::assertSame(1, $this->offsets->revertForDocument($this->supplierId, 'purchase_invoice', $f['b']));

        self::assertSame('booked', (string) $this->scalar('SELECT status FROM purchase_invoices WHERE id = ?', [$f['b']]));
        self::assertSame('booked', (string) $this->scalar('SELECT status FROM purchase_invoices WHERE id = ?', [$f['cn']]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM credit_note_offsets WHERE doc_type = 'purchase_invoice' AND credit_note_id = ?", [$f['cn']]));
    }

    public function testTargetOfOtherVendorIsRefused(): void
    {
        $f = $this->purchaseCase('CNT-P3');
        $foreign = $this->bookedPurchase('CNT-P3-X', $this->client('Cizí dodavatel CNT'), 2520.00);

        $this->assertPurchaseRefused($f['cn'], $foreign, self::AGREEMENT_ON, 'target_partner_mismatch');
        self::assertNotContains($foreign, array_column($this->offsets->forDocument($this->supplierId, 'purchase_invoice', $f['cn'])['targets'], 'id'));
    }

    public function testTargetInOtherCurrencyIsRefused(): void
    {
        $f = $this->purchaseCase('CNT-P4');
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id = ?')->execute([$eur, $f['b']]);

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::AGREEMENT_ON, 'currency_mismatch');
    }

    public function testTargetWithInsufficientRemainingIsRefused(): void
    {
        $f = $this->purchaseCase('CNT-P5', targetTotal: 2000.00);

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::AGREEMENT_ON, 'target_remaining_too_low');
        self::assertSame([], $this->offsets->forDocument($this->supplierId, 'purchase_invoice', $f['cn'])['targets']);
    }

    public function testOffsetDateInClosedPeriodIsRefused(): void
    {
        $f = $this->purchaseCase('CNT-P6');
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ? AND supplier_id = ?")
            ->execute([$this->periodId, $this->supplierId]);

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::AGREEMENT_ON, 'period_closed');
    }

    public function testOffsetDateBeforeDocumentsAndInvalidDateAreRefused(): void
    {
        $f = $this->purchaseCase('CNT-P7');

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::YEAR . '-01-15', 'offset_before_documents');
        $this->assertPurchaseRefused($f['cn'], $f['b'], self::YEAR . '-02-31', 'invalid_offset_on');
    }

    public function testTaxEvidenceRefusesOtherTargetWithClearReason(): void
    {
        $f = $this->purchaseCase('CNT-P8');
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplierId]);

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::AGREEMENT_ON, 'custom_offset_tax_evidence');
        $state = $this->offsets->forDocument($this->supplierId, 'purchase_invoice', $f['cn']);
        self::assertFalse($state['can_choose_target']);
    }

    public function testDifferentSaldoAnalyticsAreRefused(): void
    {
        $this->analyticAccount($this->supplierId, '321001', 'Dodavatelé tuzemsko');
        $this->analyticAccount($this->supplierId, '321002', 'Dodavatelé zahraničí');
        $f = $this->purchaseCase('CNT-P9', creditNotePayable: '321001', targetPayable: '321002');

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::AGREEMENT_ON, 'saldo_account_mismatch');
    }

    /** Dobropis zaúčtovaný přímo na syntetiku 321 a faktura na analytice 321001 se zápočtem nevyrovnají. */
    public function testSyntheticAgainstAnalyticSaldoIsRefused(): void
    {
        $this->analyticAccount($this->supplierId, '321001', 'Dodavatelé tuzemsko');
        $this->analyticAccount($this->supplierId, '321002', 'Dodavatelé zahraničí');
        $f = $this->purchaseCase('CNT-P11', creditNotePayable: '321', targetPayable: '321001');

        $this->assertPurchaseRefused($f['cn'], $f['b'], self::AGREEMENT_ON, 'saldo_account_mismatch');
    }

    public function testIssuedTargetOfOtherClientIsRefused(): void
    {
        $f = $this->issuedCase('2099772');
        $foreign = $this->saleInvoice('2099772-X', $this->client('Cizí odběratel CNT'), 2520.00);

        $result = $this->offsets->applyForInvoice($this->supplierId, $f['cn'], $this->userId, $foreign, self::AGREEMENT_ON);

        self::assertNull($result['offset_id']);
        self::assertSame('target_partner_mismatch', $result['reason']);
        self::assertSame('issued', $this->invoiceStatus($foreign));
    }

    public function testRevertInClosedPeriodIsBlocked(): void
    {
        $f = $this->purchaseCase('CNT-P10');
        $this->offsets->applyForPurchase($this->supplierId, $f['cn'], $this->userId, $f['b'], self::AGREEMENT_ON);
        self::assertFalse($this->offsets->revertBlockedByPeriod($this->supplierId, 'purchase_invoice', $f['cn']));

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ? AND supplier_id = ?")
            ->execute([$this->periodId, $this->supplierId]);

        self::assertTrue($this->offsets->revertBlockedByPeriod($this->supplierId, 'purchase_invoice', $f['b']));
    }

    /** „Zrušit úhradu" dobropisu vyrovnaného zápočtem nesmí zápočet zrušit v uzavřeném období. */
    public function testPurchaseUnpayInClosedPeriodKeepsOffset(): void
    {
        $f = $this->purchaseCase('CNT-P11');
        $this->offsets->applyForPurchase($this->supplierId, $f['cn'], $this->userId, $f['b'], self::AGREEMENT_ON);
        $this->closePeriod();

        $res = $this->invokeAction(TransitionPurchaseInvoiceStatusAction::class, ['id' => (string) $f['cn']], ['target' => 'received']);

        self::assertSame(409, $res['status']);
        self::assertSame('credit_note_offset_period_closed', $res['body']['error']['code'] ?? $res['body']['code'] ?? null);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM credit_note_offsets WHERE doc_type = 'purchase_invoice' AND credit_note_id = ?", [$f['cn']]));
        self::assertSame('paid', (string) $this->scalar('SELECT status FROM purchase_invoices WHERE id = ?', [$f['cn']]));
    }

    /** Storno faktury s vynuceným přebitím uzavřeného období nesmí zrušit zápočet z uzavřeného období. */
    public function testIssuedCancelInClosedPeriodKeepsOffset(): void
    {
        $f = $this->issuedCase('2099772', postTarget: false);
        $result = $this->offsets->applyForInvoice($this->supplierId, $f['cn'], $this->userId, $f['b'], self::AGREEMENT_ON);
        self::assertNotNull($result['offset_id'], (string) $result['reason']);
        $this->closePeriod();

        $res = $this->invokeAction(CancelInvoiceAction::class, ['id' => (string) $f['b']], ['mode' => 'internal', 'reason' => 'test'], ['force' => '1']);

        self::assertSame(409, $res['status']);
        self::assertSame('credit_note_offset_period_closed', $res['body']['error']['code'] ?? $res['body']['code'] ?? null);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM credit_note_offsets WHERE doc_type = 'invoice' AND credit_note_id = ?", [$f['cn']]));
        self::assertSame('paid', $this->invoiceStatus($f['b']));
    }

    /** Zápočet proti účtu by u dobropisu účtoval opačně (321 MD podruhé místo vyrovnání). */
    public function testSettlementAgainstAccountRefusesCreditNote(): void
    {
        $vendor = $this->client('Dodavatel kladný dobropis');
        $positive = $this->purchaseInvoice('CNT-POS', $vendor, 2520.00, 'credit_note');
        $account = $this->accounts->findByCode($this->supplierId, '365');
        self::assertNotNull($account);

        try {
            $this->container->get(InvoiceSettlementService::class)->create($this->supplierId, 'purchase_invoice', $positive, [
                'settled_on' => self::AGREEMENT_ON, 'amount' => 2520.00, 'account_id' => (int) $account['id'],
            ], $this->userId);
            self::fail('Zápočet proti účtu u dobropisu musí selhat.');
        } catch (SettlementException $e) {
            self::assertSame('credit_note_not_supported', $e->errorCode);
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM invoice_settlements WHERE doc_type = 'purchase_invoice' AND doc_id = ?", [$positive]));
    }

    /** Kladně zadaný dobropis není závazek ani pohledávka k úhradě (druh dokladu, ne znaménko). */
    public function testPositiveCreditNoteIsNotPayableNorReceivable(): void
    {
        $vendor = $this->client('Dodavatel kladný dobropis 2');
        $positive = $this->purchaseInvoice('CNT-POS2', $vendor, 2520.00, 'credit_note');
        $invoice = $this->purchaseInvoice('CNT-POS2-F', $vendor, 1000.00);
        $sql = 'SELECT pi.id FROM purchase_invoices pi WHERE pi.supplier_id = ? AND pi.id IN (?, ?) AND '
            . PayablePredicate::outstandingBalanceCondition('pi');
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$this->supplierId, $positive, $invoice]);
        self::assertSame([$invoice], array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));

        $client = $this->client('Odběratel kladný dobropis');
        $positiveIssued = $this->saleInvoice('2099773', $client, 2520.00, 'credit_note');
        $this->db->pdo()->prepare("UPDATE invoices SET due_date = ? WHERE id = ?")->execute([self::YEAR . '-01-01', $positiveIssued]);
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.id FROM invoices i WHERE i.supplier_id = ? AND i.id = ? AND '
            . ReceivablePredicate::overdueOpen('i', '<', "'" . self::YEAR . "-12-31'")
        );
        $stmt->execute([$this->supplierId, $positiveIssued]);
        self::assertFalse($stmt->fetchColumn());
    }

    public function testParentLinkMustBelongToSameVendor(): void
    {
        $vendor = $this->client('Dodavatel vazby');
        $other = $this->client('Jiný dodavatel vazby');
        $invoice = $this->purchaseInvoice('CNT-LINK', $vendor, 1000.00);

        self::assertSame($invoice, CreatePurchaseInvoiceAction::sanitizeParentLink($this->db, $invoice, 'credit_note', $this->supplierId, 0, $vendor));
        self::assertNull(CreatePurchaseInvoiceAction::sanitizeParentLink($this->db, $invoice, 'credit_note', $this->supplierId, 0, $other));
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /**
     * Dodavatel, zaplacená faktura A 10 000 (předpis i banka), dobropis −2 520 k A a otevřená
     * faktura B. Vše zaúčtované na 321.
     *
     * @return array{vendor:int, a:int, cn:int, b:int}
     */
    private function purchaseCase(string $prefix, float $targetTotal = 2520.00, string $creditNotePayable = '321', string $targetPayable = '321'): array
    {
        $vendor = $this->client('Dodavatel ' . $prefix);
        $a = $this->bookedPurchase($prefix . '-A', $vendor, 10000.00);
        $tx = $this->transaction($this->statement(), -10000.00);
        $this->paymentMatch($tx, $a, 10000.00);
        $this->postLines('bank', $tx, '321', '221', 10000.00, self::YEAR . '-06-15');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")
            ->execute([self::YEAR . '-06-15', $a]);

        $cn = $this->purchaseInvoice($prefix . '-D', $vendor, -2520.00, 'credit_note');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET parent_purchase_invoice_id = ?, status = 'booked', booked_at = NOW(), issue_date = ? WHERE id = ?")
            ->execute([$a, self::YEAR . '-07-01', $cn]);
        $this->postLines('purchase_invoice', $cn, $creditNotePayable, '518', 2520.00, self::YEAR . '-07-01');

        $b = $this->bookedPurchase($prefix . '-B', $vendor, $targetTotal, $targetPayable);
        return ['vendor' => $vendor, 'a' => $a, 'cn' => $cn, 'b' => $b];
    }

    private function bookedPurchase(string $number, int $vendor, float $total, string $payable = '321'): int
    {
        $id = $this->purchaseInvoice($number, $vendor, $total);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'booked', booked_at = NOW() WHERE id = ?")->execute([$id]);
        $this->postLines('purchase_invoice', $id, '518', $payable, $total, self::YEAR . '-06-10');
        return $id;
    }

    /**
     * Zaplacená faktura A, dobropis k A a otevřená faktura B téhož odběratele.
     *
     * @return array{client:int, a:int, cn:int, b:int}
     */
    private function issuedCase(string $varsymbol, bool $postTarget = true): array
    {
        $client = $this->client('Odběratel ' . $varsymbol);
        $a = $this->saleInvoice($varsymbol . '1', $client, 10000.00);
        $this->postLines('invoice', $a, '311', '602', 10000.00, self::YEAR . '-06-10');
        $tx = $this->transaction($this->statement(), 10000.00);
        $this->invoicePayment($a, $tx, 10000.00);
        $this->postLines('bank', $tx, '221', '311', 10000.00, self::YEAR . '-06-15');
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'paid', paid_total = 10000, paid_at = ? WHERE id = ?")
            ->execute([self::YEAR . '-06-15', $a]);

        $cn = $this->saleInvoice($varsymbol . '2', $client, -2520.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ?, issue_date = ? WHERE id = ?')
            ->execute([$a, self::YEAR . '-07-01', $cn]);
        $this->postLines('invoice', $cn, '602', '311', 2520.00, self::YEAR . '-07-01');

        $b = $this->saleInvoice($varsymbol . '3', $client, 2520.00);
        if ($postTarget) {
            $this->postLines('invoice', $b, '311', '602', 2520.00, self::YEAR . '-06-10');
        }
        return ['client' => $client, 'a' => $a, 'cn' => $cn, 'b' => $b];
    }

    private function assertPurchaseRefused(int $creditNoteId, int $targetId, string $offsetOn, string $reason): void
    {
        $result = $this->offsets->applyForPurchase($this->supplierId, $creditNoteId, $this->userId, $targetId, $offsetOn);
        self::assertNull($result['offset_id']);
        self::assertSame($reason, $result['reason']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM credit_note_offsets WHERE doc_type = 'purchase_invoice' AND credit_note_id = ?", [$creditNoteId]));
        self::assertNotSame('paid', (string) $this->scalar('SELECT status FROM purchase_invoices WHERE id = ?', [$creditNoteId]));
    }

    /** Zápis s prefixem účtu (221 → analytika bankovního účtu). */
    private function postLines(string $sourceType, int $sourceId, string $debit, string $credit, float $amount, string $date): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $resolve = static function (string $code) use ($map): int {
            if (isset($map[$code])) {
                return (int) $map[$code]['id'];
            }
            foreach ($map as $k => $v) {
                if (str_starts_with((string) $k, $code)) {
                    return (int) $v['id'];
                }
            }
            throw new \RuntimeException('Účet ' . $code . ' v osnově chybí.');
        };
        return $this->journal->insert([
            'supplier_id' => $this->supplierId,
            'period_id'   => $this->periodId,
            'entry_date'  => $date,
            'document_no' => 'CNT-' . $sourceType . '-' . $sourceId,
            'description' => 'Test zápočtu dobropisu',
            'source_type' => $sourceType,
            'source_id'   => $sourceId,
            'posted_at'   => date('Y-m-d H:i:s'),
            'posted_by'   => $this->userId,
        ], [
            ['account_id' => $resolve($debit), 'side' => 'debit', 'amount' => $amount],
            ['account_id' => $resolve($credit), 'side' => 'credit', 'amount' => $amount],
        ]);
    }

    /** @return list<array<string,mixed>> otevřené položky partnera na saldokontním účtu */
    private function openItems(string $code, string $asOf, int $partnerId): array
    {
        $report = $this->container->get(SaldoService::class)->build($this->supplierId, $this->periodId, $asOf, $code);
        $items = [];
        foreach ($report['accounts'] as $acc) {
            foreach ($acc['partners'] as $p) {
                if ((int) $p['partner_id'] === $partnerId) {
                    array_push($items, ...$p['items']);
                }
            }
        }
        return $items;
    }

    private function closePeriod(): void
    {
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ? AND supplier_id = ?")
            ->execute([$this->periodId, $this->supplierId]);
    }

    /**
     * @param class-string $class
     * @param array<string,string> $args
     * @param array<string,mixed> $body
     * @param array<string,string> $query
     * @return array{status:int, body:array<mixed>}
     */
    private function invokeAction(string $class, array $args, array $body, array $query = []): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/test')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody($body)
            ->withQueryParams($query);
        $resp = ($this->container->get($class))($req, new Psr7Response(), $args);
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    private function closing(): ClosingRepository
    {
        return $this->container->get(ClosingRepository::class);
    }

    private function entryCount(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ?', [$this->supplierId]);
    }

    private function invoiceStatus(int $id): string
    {
        return (string) $this->scalar('SELECT status FROM invoices WHERE id = ?', [$id]);
    }

    /** @param list<int|string> $params @return array<string,mixed> */
    private function row(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /** @param list<int|string> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
}
