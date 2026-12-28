<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Cash;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\Reports\UnsettledAdvancesService;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceLink;
use MyInvoice\Service\Tax\BadDebt\Section74bService;
use MyInvoice\Service\Tax\Return\UnpaidLiabilityService;
use MyInvoice\Support\Sql\CashSettledAmountSql;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Hotovostní vratka od dodavatele snižuje úhradu přijatého dokladu ode dne vratky (#655).
 * Doklady vznikají pokladní agendou, čtou se skutečnými službami § 74b, § 23 a sestavou záloh.
 */
#[Group('integration')]
final class CashVendorRefundTest extends BankPostingTestCase
{
    private CashDocumentService $cash;
    private int $register = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->pdo()->prepare('DELETE FROM supplier_vat_status_history WHERE supplier_id = ?')->execute([$this->supplierId]);
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, '1900-01-01', true);
        $this->cash = $this->container->get(CashDocumentService::class);
        $this->register = $this->container->get(CashRegisterService::class)->create(
            $this->supplierId, ['name' => 'Pokladna vratek', 'account_code' => '211', 'is_default' => false],
        );
    }

    /** Faktura 1 210 Kč (DPH 210), úhrada z pokladny, vratka 605 Kč: oprava odpočtu 105 Kč. */
    public function testRefundReopensHalfOfDeductionCorrection(): void
    {
        $invoice = $this->taxedPurchase('SYN-655-A');
        $this->document($invoice, 'out', 1210.0, '06-12');
        $this->document($invoice, 'in', 605.0, '06-15');

        $row = $this->s74b($invoice, 9);
        self::assertNotNull($row, 'Zčásti neuhrazený závazek po lhůtě patří do § 74b.');
        self::assertSame([0.5, 105.0, 'reduction'], [$row['unpaid_ratio'], $row['delta'], $row['movement']]);
    }

    /** Vratka i úhrada se v § 74b počítají ke konci období, dřívější měsíc nezmění. */
    public function testMovementsCountInTheirPeriod(): void
    {
        $refunded = $this->taxedPurchase('SYN-655-B');
        $this->document($refunded, 'out', 1210.0, '06-12');
        $this->document($refunded, 'in', 605.0, '10-05');
        self::assertNull($this->s74b($refunded, 9), 'V září byla faktura uhrazená celá.');
        self::assertSame(105.0, $this->s74b($refunded, 10)['delta'] ?? null);

        $paidLate = $this->taxedPurchase('SYN-655-C');
        $this->document($paidLate, 'out', 1210.0, '10-05');
        self::assertSame(210.0, $this->s74b($paidLate, 9)['delta'] ?? null, 'V září uhrazená nebyla.');
        self::assertNull($this->s74b($paidLate, 10));
    }

    /**
     * Bankovní vratka spárovaná v aplikaci nechá doklad ve stavu `paid`. Úhrada v prosinci,
     * vratka v lednu: prosinec beze změny, leden 605 Kč neuhrazeno a oprava DPH 105 Kč.
     */
    public function testBankRefundReopensPaidInvoiceFromItsPeriod(): void
    {
        $december = self::YEAR - 1;
        $invoice = $this->taxedPurchase('SYN-655-BANK');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET issue_date = ?, tax_date = ?, due_date = ? WHERE id = ?')
            ->execute(["{$december}-06-01", "{$december}-06-01", "{$december}-06-15", $invoice]);
        $unpaid = $this->s74b($invoice, 12, $december);
        self::assertSame(210.0, $unpaid['delta'] ?? null, 'Lhůta už uplynula, bez úhrady se opravuje celý odpočet.');

        $this->bankMatch($invoice, -1210.0, "{$december}-12-10");
        self::assertNull($this->s74b($invoice, 12, $december));
        self::assertNull($this->s74b($invoice, 1));

        $this->bankMatch($invoice, 605.0, self::YEAR . '-01-15');
        self::assertSame(['paid', "{$december}-12-10"], $this->statusOf($invoice), 'Bankovní vratka stav dokladu nemění.');
        self::assertNull($this->s74b($invoice, 12, $december), 'Prosincový náhled vratka nezmění.');
        $january = $this->s74b($invoice, 1);
        self::assertSame([0.5, 105.0, 'reduction'], [$january['unpaid_ratio'] ?? null, $january['delta'] ?? null, $january['movement'] ?? null]);

        $this->bankMatch($invoice, -605.0, self::YEAR . '-02-10');
        self::assertNull($this->s74b($invoice, 2), 'Po novém doplacení není co opravovat.');
        self::assertSame(105.0, $this->s74b($invoice, 1)['delta'] ?? null);
    }

    /** Ruční úhrada bez platebních řádků kryje celý doklad, otevře ji až pozdější vratka. */
    public function testManualPaidStatusHoldsUntilRefund(): void
    {
        $refundOn = self::YEAR . '-06-20';
        foreach ([
            'bez data' => [null, 605.0], 'před vratkou' => [self::YEAR . '-06-12', 605.0],
            'v den vratky' => [$refundOn, 605.0], 'po vratce' => [self::YEAR . '-06-25', 0.0],
        ] as $case => [$paidAt, $expected]) {
            $invoice = $this->taxedPurchase('SYN-655-' . $case);
            $this->markPaid($invoice, $paidAt);
            self::assertNull($this->s74b($invoice, 9), $case);
            self::assertSame(0.0, $this->unpaidLiability($invoice), $case);

            $this->bankRow($invoice, 605.0, $refundOn);
            self::assertSame($expected === 0.0 ? null : 105.0, $this->s74b($invoice, 9)['delta'] ?? null, $case);
            self::assertSame($expected, $this->unpaidLiability($invoice), $case);
        }

        $partly = $this->taxedPurchase('SYN-655-ZCASTI');
        $this->bankRow($partly, -400.0, self::YEAR . '-06-10');
        $this->markPaid($partly, self::YEAR . '-06-12');
        self::assertNull($this->s74b($partly, 9), 'Zbytek uhrazený mimo evidenci kryje stav.');
        $this->bankRow($partly, 1.0, $refundOn);
        self::assertNull($this->s74b($partly, 9), 'Vrácená koruna je haléřové dorovnání.');
    }

    /** Vrácený přeplatek doklad neotevře, u převzatého dokladu bez data úhrady ani s ním. */
    public function testReturnedOverpaymentKeepsInvoicePaid(): void
    {
        foreach ([null, self::YEAR . '-06-12'] as $i => $paidAt) {
            $invoice = $this->taxedPurchase('SYN-655-PREPL-' . $i);
            $this->bankRow($invoice, -1815.0, self::YEAR . '-06-12');
            $this->markPaid($invoice, $paidAt);
            $this->bankRow($invoice, 605.0, self::YEAR . '-06-20');
            self::assertNull($this->s74b($invoice, 9));
            self::assertSame(0.0, $this->unpaidLiability($invoice));
        }
    }

    /** Přijatý dobropis uhrazený příchozí platbou zůstává vyrovnaný a do § 74b nepatří. */
    public function testCreditNotePaidByBankReceiptStaysSettled(): void
    {
        $creditNote = $this->purchaseInvoice('SYN-655-CNB', $this->client('Dodavatel dobropisu z banky'), -1210.0, 'credit_note');
        $this->bankMatch($creditNote, 1210.0, self::YEAR . '-06-12');

        self::assertSame('paid', $this->statusOf($creditNote)[0]);
        self::assertSame(0.0, (float) $this->db->pdo()->query(
            'SELECT ' . PurchaseSettledExpr::remaining('pi') . " FROM purchase_invoices pi WHERE pi.id = {$creditNote}"
        )->fetchColumn());
        self::assertNull($this->s74b($creditNote, 12));
    }

    /** Zaevidované období se změnou úhrad nepřepočítá a dřívější měsíc korekci nenabídne podruhé. */
    public function testRecordedPeriodIsNotRecalculated(): void
    {
        $service = $this->container->get(Section74bService::class);
        $invoice = $this->taxedPurchase('SYN-655-D');
        $this->document($invoice, 'out', 1210.0, '06-12');
        $this->document($invoice, 'in', 605.0, '10-05');
        $service->recordAging($this->supplierId, self::YEAR, 10, $this->userId, [$invoice]);
        $ledger = fn (): array => $this->db->pdo()->query(
            "SELECT * FROM vat_s74b_corrections WHERE purchase_invoice_id = {$invoice} ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $recorded = $ledger();
        self::assertCount(1, $recorded);

        $this->document($invoice, 'in', 605.0, '11-05');
        self::assertSame(105.0, $this->s74b($invoice, 11)['delta'] ?? null, 'Další vratka patří do listopadu.');
        $october = $this->s74b($invoice, 10);
        self::assertSame([105.0, 0.0], [$october['net_corrected'] ?? null, $october['delta'] ?? null]);

        $service->recordAging($this->supplierId, self::YEAR, 11, $this->userId, [$invoice]);
        $october = $this->s74b($invoice, 10);
        self::assertSame([self::YEAR . '-11', 0.0, null, false], [
            $october['later_movement_period'], $october['delta'], $october['movement'], $october['selected_by_default'],
        ]);
        self::assertSame($recorded[0], $ledger()[0], 'Řádek za říjen zůstává beze změny.');
    }

    /** § 23 odst. 3 písm. a) ZDP: po vratce je dluhem vrácená část, ode dne vratky. */
    public function testRefundIsUnpaidLiability(): void
    {
        $service = $this->container->get(UnpaidLiabilityService::class);
        $invoice = $this->taxedPurchase('SYN-655-E');
        $this->document($invoice, 'out', 1210.0, '06-12');
        $this->document($invoice, 'in', 605.0, '06-15');

        $rows = array_column($service->preview($this->supplierId, self::YEAR + 3, (self::YEAR + 3) . '-12-31')['rows'], null, 'purchase_invoice_id');
        self::assertSame(605.0, $rows[$invoice]['delta'] ?? null);
    }

    /** Přijatý dobropis hradí příjem do pokladny; vratka v sestavě záloh snižuje uhrazenou část. */
    public function testCreditNoteReceiptAndAdvanceRefund(): void
    {
        $creditNote = $this->purchaseInvoice('SYN-655-CN', $this->client('Dodavatel dobropisu'), -1210.0, 'credit_note');
        // Pokladní agenda příjem k dobropisu nenabízí, vzniká převodem.
        $this->db->pdo()->prepare(
            "INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, description, total_amount, purchase_invoice_id, status, created_by)
             VALUES (?, ?, 'in', 'purchase_payment', ?, 'Vrácení dobropisu', 1210, ?, 'posted', ?)"
        )->execute([$this->supplierId, $this->register, self::YEAR . '-06-12', $creditNote, $this->userId]);
        self::assertSame(0.0, (float) $this->db->pdo()->query(
            'SELECT ' . PurchaseSettledExpr::remaining('pi') . " FROM purchase_invoices pi WHERE pi.id = {$creditNote}"
        )->fetchColumn(), 'Dobropis je příjmem vyrovnaný.');

        $vendor = $this->client('Dodavatel zálohy');
        $advance = $this->purchaseInvoice('SYN-655-ZAL', $vendor, 1210.0, 'advance');
        $this->document($advance, 'out', 1210.0, '06-12');
        $this->document($advance, 'in', 210.0, '06-15');
        $report = fn (string $asOf): array => $this->container->get(UnsettledAdvancesService::class)
            ->build($this->supplierId, ['side' => 'received', 'as_of' => $asOf, 'partner_id' => $vendor])['items'][0];
        self::assertEqualsWithDelta(1210.0, $report(self::YEAR . '-06-14')['remaining'], 0.001, 'Před vratkou.');
        self::assertEqualsWithDelta(1000.0, $report(self::YEAR . '-06-30')['remaining'], 0.001, 'Po vratce.');

        $payments = new \ReflectionMethod(PurchaseTaxDocumentAdvanceLink::class, 'payments');
        $link = $this->container->get(PurchaseTaxDocumentAdvanceLink::class);
        self::assertSame([1210.0], array_column($payments->invoke($link, $this->supplierId, [$advance])[$advance], 'amount'),
            'Vratka není platbou, ke které patří daňový doklad.');
    }

    /** Vydaný doklad: výdej vyplácí zápornou fakturu celou, příjem hradí běžnou. */
    public function testRefundToCustomerSettlesIssuedDocument(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = 1 WHERE id = ?')->execute([$this->supplierId]);
        $client = $this->client('Odběratel s vratkou');
        $remaining = function (int $invoice): float {
            $amount = CashSettledAmountSql::sale('cd', 'i', 'cur');
            return (float) $this->db->pdo()->query(
                "SELECT i.amount_to_pay - (SELECT SUM({$amount}) FROM cash_documents cd WHERE cd.invoice_id = i.id AND cd.status = 'posted')
                   FROM invoices i JOIN currencies cur ON cur.id = i.currency_id WHERE i.id = {$invoice}"
            )->fetchColumn();
        };
        foreach ([['990655001', -1210.0, 'out'], ['990655002', 1210.0, 'in']] as [$number, $total, $type]) {
            $invoice = $this->saleInvoice($number, $client, $total);
            $this->cash->create($this->supplierId, [
                'register_id' => $this->register, 'issue_date' => self::YEAR . '-06-12', 'description' => 'Doklad odběratele',
                'purpose' => 'invoice_payment', 'doc_type' => $type, 'total_amount' => 1210.0, 'invoice_id' => $invoice, 'post' => true,
            ], $this->userId);
            self::assertSame(0.0, $remaining($invoice), $type);
            self::assertSame('paid', $this->db->pdo()->query("SELECT status FROM invoices WHERE id = {$invoice}")->fetchColumn());
        }
    }

    private function taxedPurchase(string $number): int
    {
        $id = $this->purchaseInvoice($number, $this->client('Dodavatel ' . $number), 1210.0);
        $this->db->pdo()->prepare(
            "UPDATE purchase_invoices SET total_without_vat = 1000, total_vat = 210, vat_classification_code = '40' WHERE id = ?"
        )->execute([$id]);
        return $id;
    }

    private function document(int $purchaseInvoice, string $type, float $amount, string $monthDay): void
    {
        $this->cash->create($this->supplierId, [
            'register_id' => $this->register, 'issue_date' => self::YEAR . '-' . $monthDay, 'description' => $type === 'in' ? 'Vratka' : 'Úhrada',
            'purpose' => 'purchase_payment', 'doc_type' => $type, 'total_amount' => $amount,
            'purchase_invoice_id' => $purchaseInvoice, 'post' => true,
        ], $this->userId);
    }

    private function bankMatch(int $purchaseInvoice, float $amount, string $date): void
    {
        $tx = $this->transaction($this->statement(), $amount, ['posted_at' => $date]);
        $result = $this->callAction($this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $purchaseInvoice], ['id' => (string) $tx]);
        self::assertSame(200, $result['status'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function bankRow(int $purchaseInvoice, float $amount, string $date): void
    {
        $this->paymentMatch($this->transaction($this->statement(), $amount, ['posted_at' => $date]), $purchaseInvoice, abs($amount));
    }

    private function markPaid(int $purchaseInvoice, ?string $date): void
    {
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")->execute([$date, $purchaseInvoice]);
    }

    /** @return array{0:string,1:?string} */
    private function statusOf(int $purchaseInvoice): array
    {
        return $this->db->pdo()->query("SELECT status, DATE(paid_at) FROM purchase_invoices WHERE id = {$purchaseInvoice}")->fetch(\PDO::FETCH_NUM);
    }

    private function unpaidLiability(int $invoice): float
    {
        $year = self::YEAR + 3;
        $rows = $this->container->get(UnpaidLiabilityService::class)->preview($this->supplierId, $year, "{$year}-12-31")['rows'];
        return array_column($rows, 'delta', 'purchase_invoice_id')[$invoice] ?? 0.0;
    }

    /** @return array<string,mixed>|null */
    private function s74b(int $invoice, int $month, int $year = self::YEAR): ?array
    {
        $rows = $this->container->get(Section74bService::class)->previewAging($this->supplierId, $year, $month)['rows'];
        return array_column($rows, null, 'purchase_invoice_id')[$invoice] ?? null;
    }
}
