<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Invoice\AdvanceDrawdownAction;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Bank\CreditRefundAllocation;
use MyInvoice\Service\Invoice\AdvancePartialDrawdown;
use MyInvoice\Service\Invoice\AdvanceVsDrawdown;
use MyInvoice\Service\Invoice\IssuedInvoiceAdvanceDrawdown;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Invoice\RefundNotAllowedException;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Roční vyúčtování odečítající všechny měsíční zálohy (proformy s daňovým dokladem k platbě)
 * a končící přeplatkem: dvanáct záloh po 1 000 Kč (DDKP 826,45 + 173,55), plnění
 * 8 509,50 + DPH 21 % 1 787,00 = 10 296,50, výsledek −1 703,50 k vrácení odběrateli.
 *
 * Zaúčtování: výnos za celé plnění, 343 vyúčtování = DPH plnění − DPH DDKP, 324 všech záloh
 * na nule, 311 faktury v dal o přeplatek, dokud se nevrátí. Čerpání záloh jen zčásti nad
 * plnění faktury zůstává odmítnuté. K tomu návrh záloh podle variabilního symbolu
 * (odběratel, DUZP, karta jiného odběratele) a hromadné odečtení.
 */
#[Group('integration')]
final class AdvanceOverpaymentDrawdownTest extends BankPostingTestCase
{
    private const VS = '7700123';

    private int $rate21 = 0;
    private AdvancePartialDrawdown $drawdown;

    protected function setUp(): void
    {
        parent::setUp();
        $this->drawdown = $this->container->get(AdvancePartialDrawdown::class);
        $this->rate21 = (int) ($this->db->pdo()->query('SELECT id FROM vat_rates WHERE rate_percent = 21 AND valid_to IS NULL AND is_reverse_charge = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->rate21 === 0) {
            self::markTestSkipped('Chybí sazba DPH 21 %.');
        }
        $this->setRefundsAllowed(true);
    }

    public function testOverpaymentNeedsRefundInvoicesEnabled(): void
    {
        $this->setRefundsAllowed(false);
        $client = $this->client('Odběratel plynu I');
        $advances = $this->monthlyAdvances($client, 3, 'PF-NRA', '7700301');
        $invoice = $this->draft($client, 2000.00, 420.00, '7700301');
        $ids = array_column($advances, 'proforma');

        try {
            $this->drawdown->applyFull($this->supplierId, $invoice, $ids);
            self::fail('Bez povoleného vyúčtování k vyplacení se přeplatek odmítne.');
        } catch (RefundNotAllowedException $e) {
            self::assertStringContainsString('580.00', $e->getMessage());
            self::assertStringContainsString('Povolit vyúčtování s částkou k vyplacení', $e->getMessage());
        }
        $repo = $this->container->get(InvoiceRepository::class);
        self::assertEqualsWithDelta(2420.00, (float) $repo->find($invoice)['amount_to_pay'], 0.001, 'Odmítnutí přijde před prvním zápisem.');
        self::assertSame([], $repo->find($invoice)['advance_drawdown']['drawdowns'] ?? []);
        try {
            $this->drawdown->apply($this->supplierId, $invoice, $ids[0], 1000.00);
            $this->drawdown->apply($this->supplierId, $invoice, $ids[1], 1000.00);
            $this->drawdown->apply($this->supplierId, $invoice, $ids[2], 1000.00);
            self::fail('Ani postupně po zálohách přeplatek bez povolení nevznikne.');
        } catch (RefundNotAllowedException) {
        }
        self::assertEqualsWithDelta(420.00, (float) $repo->find($invoice)['amount_to_pay'], 0.001, 'Třetí záloha se neodečetla.');
        $this->drawdown->remove($this->supplierId, $invoice);

        // Do výše plnění čerpat jde dál.
        $this->drawdown->applyFull($this->supplierId, $invoice, [$ids[0], $ids[1]]);
        self::assertEqualsWithDelta(420.00, (float) $repo->find($invoice)['amount_to_pay'], 0.001);

        $vs = $this->container->get(AdvanceVsDrawdown::class);
        self::assertFalse($vs->suggestions($this->supplierId, $invoice)['refund_allowed']);
        $other = $this->draft($client, 1000.00, 210.00, '7700302');
        $this->monthlyAdvances($client, 2, 'PF-NRB', '7700302');
        $action = $this->container->get(AdvanceDrawdownAction::class);
        $preview = $this->callAction($action, 'bulkPreview', 'POST', 'admin', ['invoice_ids' => [$other]]);
        $row = $preview['body']['invoices'][0];
        self::assertFalse($row['ready']);
        self::assertSame('refund_not_allowed', $row['reason'], 'Náhled faktury s přeplatkem ukáže důvod předem.');
        self::assertEqualsWithDelta(790.00, $row['overpayment'], 0.001);
        $apply = $this->callAction($action, 'bulkApply', 'POST', 'admin', ['invoice_ids' => [$other]]);
        self::assertFalse($apply['body']['invoices'][0]['applied']);
        self::assertEqualsWithDelta(1210.00, (float) $repo->find($other)['amount_to_pay'], 0.001);

        $single = $this->callAction($action, 'applyFull', 'POST', 'admin', ['proforma_ids' => array_column(
            $this->monthlyAdvances($client, 2, 'PF-NRC', '7700303'), 'proforma')], ['id' => (string) $this->draft($client, 500.00, 105.00, '7700303')]);
        self::assertSame(409, $single['status'], json_encode($single['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('refund_not_allowed', $single['body']['error']['code'] ?? null);
    }

    public function testIssuedHeaderAdvanceIsKeptWhenItDoesNotMatchSelectedAdvances(): void
    {
        $client = $this->client('Odběratel plynu J');
        $advances = $this->monthlyAdvances($client, 2, 'PF-HDR', '7700401');
        [$a, $b] = array_column($advances, 'proforma');
        $invoice = $this->draft($client, 3000.00, 630.00, '7700401');
        $this->db->pdo()->prepare('UPDATE invoices SET parent_invoice_id = ?, advance_paid_amount = 600 WHERE id = ?')->execute([$a, $invoice]);
        // Vazba na zálohu s DDKP jen v hlavičce (např. převzatá data): zaúčtovat nejde, dokud ji
        // nenahradí odpočtové řádky.
        $this->issue($invoice, 'FV-PRE-HDR');

        $issued = $this->container->get(IssuedInvoiceAdvanceDrawdown::class);
        try {
            $issued->applyFull($this->supplierId, $invoice, [$a, $b], ['user_id' => $this->userId]);
            self::fail('Hlavičkový odpočet 600 neodpovídá zálohám 2 000: čerpání se odmítne.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('v hlavičce', $e->getMessage());
        }
        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(600.00, (float) $inv['advance_paid_amount'], 0.001, 'Hlavička zůstala beze změny.');
        self::assertSame($a, (int) $inv['parent_invoice_id']);

        $this->db->pdo()->prepare('UPDATE invoices SET advance_paid_amount = 1000 WHERE id = ?')->execute([$invoice]);
        $issued->applyFull($this->supplierId, $invoice, [$a], ['user_id' => $this->userId]);
        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(0.0, (float) $inv['advance_paid_amount'], 0.001, 'Odpovídající hlavičku nahradily odpočtové řádky.');
        self::assertEqualsWithDelta(2630.00, (float) $inv['amount_to_pay'], 0.001, 'Záloha se neodečetla dvakrát.');
    }

    public function testPaidInvoiceTurnedIntoOverpaymentByAdvancesAwaitsRefund(): void
    {
        $client = $this->client('Odběratel plynu K');
        $advances = $this->monthlyAdvances($client, 3, 'PF-PAID', '7700501');
        $invoice = $this->draft($client, 2000.00, 420.00, '7700501');
        $this->issue($invoice, 'FV-PRE-PAID');
        $this->postInvoiceEntry($invoice);
        // Odběratel fakturu zaplatil i skutečnou platbou.
        $tx = $this->transaction($this->statement(), 2420.00, ['match_status' => 'auto_exact', 'matched_invoice_id' => $invoice]);
        $this->invoicePayment($invoice, $tx, 2420.00);
        \MyInvoice\Service\Invoice\InvoicePaymentService::recomputeLocked($this->db->pdo(), $invoice);
        self::assertSame('paid', $this->container->get(InvoiceRepository::class)->find($invoice)['status']);

        $this->container->get(IssuedInvoiceAdvanceDrawdown::class)
            ->applyFull($this->supplierId, $invoice, array_column($advances, 'proforma'), ['user_id' => $this->userId]);
        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(-580.00, (float) $inv['amount_to_pay'], 0.001);
        self::assertEqualsWithDelta(2420.00, (float) $inv['paid_total'], 0.001, 'Skutečná platba zůstává evidovaná.');
        self::assertSame('issued', $inv['status'], 'Vrátit se má přeplatek záloh i platba (3 000): faktura není vyrovnaná.');
        self::assertNull($inv['paid_at']);
        self::assertTrue(RefundDocument::isOpenRefund($inv));

        // Opakovaný přepočet stavu ji jako zaplacenou neoznačí.
        \MyInvoice\Service\Invoice\InvoicePaymentService::recomputeLocked($this->db->pdo(), $invoice);
        self::assertSame('issued', $this->container->get(InvoiceRepository::class)->find($invoice)['status']);
    }

    public function testBulkUnexpectedErrorIsReportedPerInvoice(): void
    {
        $info = new \ReflectionMethod(AdvanceDrawdownAction::class, 'bulkErrorInfo');
        [$code, $message] = $info->invoke(null, new \PDOException('Deadlock found when trying to get lock'), 42);
        self::assertSame('internal_error', $code);
        self::assertStringNotContainsString('Deadlock', $message, 'Detail chyby databáze jde jen do logu.');
        [$code] = $info->invoke(null, new \Error('Call to undefined method'), 42);
        self::assertSame('internal_error', $code);
        [$code] = $info->invoke(null, RefundNotAllowedException::forOverpayment(10.0), 42);
        self::assertSame('refund_not_allowed', $code);
        [$code] = $info->invoke(null, new \DomainException('Záloha je vyčerpaná.'), 42);
        self::assertSame('drawdown_failed', $code);
    }

    public function testDraftFinalDrawsAllAdvancesAndEndsWithOverpaymentOnReceivable(): void
    {
        $client = $this->client('Odběratel plynu A');
        $advances = $this->monthlyAdvances($client, 12);
        $invoice = $this->draft($client, 8509.50, 1787.00);

        $res = $this->drawdown->applyFull($this->supplierId, $invoice, array_column($advances, 'proforma'));
        self::assertCount(12, $res);
        foreach ($res as $r) {
            self::assertEqualsWithDelta(0.0, $r['remaining'], 0.001, 'Každá záloha je vyčerpaná celá.');
        }

        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(-1407.90, (float) $inv['total_without_vat'], 0.001, 'Základ 8 509,50 − 12 × 826,45.');
        self::assertEqualsWithDelta(-295.60, (float) $inv['total_vat'], 0.001, 'DPH 1 787,00 − 12 × 173,55.');
        self::assertEqualsWithDelta(-1703.50, (float) $inv['amount_to_pay'], 0.001, 'Přeplatek k vrácení.');
        self::assertNull($inv['parent_invoice_id'], 'Faktura čerpající víc záloh nemá vazbu dokladu.');
        self::assertEqualsWithDelta(10296.50, $inv['advance_drawdown']['supply']['gross'], 0.001);
        self::assertCount(12, $inv['advance_drawdown']['drawdowns']);

        $this->issue($invoice, 'FV-PRE-1');
        $stored = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertTrue(RefundDocument::isRefundDocument($stored), 'Vyúčtování s přeplatkem je doklad k vyplacení.');
        self::assertFalse(InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue($stored), 'Přeplatek k vrácení se při vystavení neoznačí jako zaplacený.');
        self::assertEqualsWithDelta(1703.50, InvoicePdfRenderer::refundInvoiceAmount($stored), 0.001, 'PDF ukáže „K vrácení“ místo záporného K úhradě.');

        $entry = $this->postInvoiceEntry($invoice);
        $this->assertBalancedEntry($entry);
        $byAcc = $this->linesByAccountCode($entry);
        self::assertEqualsWithDelta(8509.50, $byAcc['602']['credit'] ?? 0.0, 0.001, 'Výnos za celé plnění bez DPH.');
        self::assertEqualsWithDelta(9917.40, $byAcc['324']['debit'] ?? 0.0, 0.001, 'Zúčtuje se celý základ všech záloh, bez stropu předpisem.');

        $sum = $this->accountSums([...array_column($advances, 'bank_entry'), ...array_column($advances, 'ddkp_entry'), $entry]);
        self::assertSame(0, self::cents($sum['324'] ?? 0), '324 všech záloh na nule (úhrady 12 000 − DPH DDKP − zúčtování základu).');
        self::assertSame(-170350, self::cents($sum['311'] ?? 0), '311 faktury v dal o přeplatek 1 703,50.');
        self::assertSame(-850950, self::cents($sum['602'] ?? 0), 'Výnos 8 509,50.');
        self::assertSame(-178700, self::cents($sum['343.200'] ?? 0), 'DPH celkem 1 787,00: DDKP 2 082,60 a vyúčtování −295,60.');
        $finalVat = $this->accountSums([$entry]);
        self::assertSame(29560, self::cents($finalVat['343.200'] ?? 0), '343 vyúčtování = 1 787,00 − 2 082,60 (MD 295,60).');

        // Vrácení přeplatku odchozí platbou: spáruje se s fakturou jako vratka dobropisu a srovná 311.
        $refundTx = $this->transaction($this->statement(), -1703.50, ['match_status' => 'manual', 'matched_invoice_id' => $invoice]);
        self::assertNotNull(CreditRefundAllocation::allocateIssued($this->db->pdo(), $this->supplierId, $refundTx, $invoice, 1703.50, 'manual', userId: $this->userId));
        $posted = $this->service->handleTransaction($refundTx, $this->userId);
        self::assertSame('posted', $posted['action'], 'Vratka přeplatku se zaúčtuje: ' . ($posted['reason'] ?? ''));
        $sum = $this->accountSums([...array_column($advances, 'bank_entry'), ...array_column($advances, 'ddkp_entry'), $entry, $this->bankEntry($refundTx)]);
        self::assertSame(0, self::cents($sum['311'] ?? 0), 'Po vrácení přeplatku je 311 faktury vyrovnaná.');
    }

    public function testIssuedFinalGetsAllAdvancesAndIsRepostedAsOverpayment(): void
    {
        $client = $this->client('Odběratel plynu B');
        $advances = $this->monthlyAdvances($client, 12);
        $invoice = $this->draft($client, 8509.50, 1787.00);
        $this->issue($invoice, 'FV-PRE-2');
        $this->postInvoiceEntry($invoice);

        $res = $this->container->get(IssuedInvoiceAdvanceDrawdown::class)
            ->applyFull($this->supplierId, $invoice, array_column($advances, 'proforma'), ['user_id' => $this->userId]);
        self::assertCount(12, $res['drawdowns']);
        self::assertNotNull($res['reposted_entry_id'], 'Zaúčtovaná faktura se přeúčtovala jednou.');

        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(-1703.50, (float) $inv['amount_to_pay'], 0.001);
        self::assertSame('issued', $inv['status'], 'Přeplatek čeká na vrácení, faktura není zaplacená.');

        $entry = (int) $res['reposted_entry_id'];
        $this->assertBalancedEntry($entry);
        $sum = $this->accountSums([...array_column($advances, 'bank_entry'), ...array_column($advances, 'ddkp_entry'), $entry]);
        self::assertSame(0, self::cents($sum['324'] ?? 0));
        self::assertSame(-170350, self::cents($sum['311'] ?? 0));
        self::assertSame(-850950, self::cents($sum['602'] ?? 0));
        self::assertSame(-178700, self::cents($sum['343.200'] ?? 0));
    }

    public function testPartialDrawsAboveSupplyStayRejected(): void
    {
        $client = $this->client('Odběratel plynu C');
        $advances = $this->monthlyAdvances($client, 3);
        $invoice = $this->draft($client, 1500.00, 315.00);
        [$a, $b, $c] = array_column($advances, 'proforma');

        $this->drawdown->applyFull($this->supplierId, $invoice, [$a, $b]);
        self::assertEqualsWithDelta(-185.00, (float) $this->container->get(InvoiceRepository::class)->find($invoice)['amount_to_pay'], 0.001,
            'Dvě celé zálohy 2 000 proti plnění 1 815: přeplatek je přípustný.');
        try {
            $this->drawdown->apply($this->supplierId, $invoice, $c, 400.00);
            self::fail('Třetí záloha jen zčásti nad plnění faktury má selhat.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('celou', $e->getMessage());
        }
        try {
            $this->drawdown->apply($this->supplierId, $invoice, $a, 500.00);
            $this->drawdown->apply($this->supplierId, $invoice, $a, 1000.00);
        } catch (\DomainException $e) {
            self::fail('Zmenšení a vrácení čerpání pod plnění i na celou zálohu má projít: ' . $e->getMessage());
        }

        // Ruční úprava odpočtu zálohy A pod její zbytek: přeplatek už nejde přiřadit, zaúčtování odmítne.
        $this->db->pdo()->prepare(
            'UPDATE invoice_items SET unit_price_without_vat = -700, total_without_vat = -700, total_vat = -147, total_with_vat = -847
              WHERE invoice_id = ? AND advance_invoice_id = ?'
        )->execute([$invoice, $a]);
        $this->db->pdo()->prepare('UPDATE invoices SET total_without_vat = -26.45, total_vat = -5.55, total_with_vat = -32.00 WHERE id = ?')
            ->execute([$invoice]);
        $this->issue($invoice, 'FV-PRE-3');
        try {
            $this->posting->buildFromInvoice($this->supplierId, $invoice);
            self::fail('Přeplatek se zálohou čerpanou jen zčásti má vyhodit advance_settlement_ambiguous.');
        } catch (PostingException $e) {
            self::assertSame('advance_settlement_ambiguous', $e->errorCode);
        }
    }

    public function testSingleAdvanceDrawnWholeAboveSupplyIsOverpaymentWithoutParent(): void
    {
        $client = $this->client('Odběratel plynu D');
        $advances = $this->monthlyAdvances($client, 1);
        $invoice = $this->draft($client, 500.00, 105.00);
        $this->drawdown->applyFull($this->supplierId, $invoice, [$advances[0]['proforma']]);

        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(-395.00, (float) $inv['amount_to_pay'], 0.001);
        self::assertNull($inv['parent_invoice_id'], 'Přeplatek k vrácení: vazbu na zálohu nese odpočtový řádek, ne hlavička.');
        $this->issue($invoice, 'FV-PRE-4');
        $entry = $this->postInvoiceEntry($invoice);
        $this->assertBalancedEntry($entry);
        $sum = $this->accountSums([$advances[0]['bank_entry'], $advances[0]['ddkp_entry'], $entry]);
        self::assertSame(0, self::cents($sum['324'] ?? 0));
        self::assertSame(-39500, self::cents($sum['311'] ?? 0));

        // Pod plnění se vazba dokladu vrátí.
        $other = $this->draft($client, 5000.00, 1050.00);
        [$pf] = $this->monthlyAdvances($client, 1, 'PF-PRE-D2');
        $this->drawdown->applyFull($this->supplierId, $other, [$pf['proforma']]);
        self::assertSame($pf['proforma'], (int) $this->container->get(InvoiceRepository::class)->find($other)['parent_invoice_id']);
    }

    public function testCandidatesArePreselectedByVariableSymbolAndOtherClientIsHinted(): void
    {
        $client = $this->client('Odběratel plynu E');
        $duplicate = $this->client('Odběratel plynu E (duplicitní karta)');
        $matching = $this->monthlyAdvances($client, 2);
        $otherVs = $this->monthlyAdvances($client, 1, 'PF-OVS', '7700999');
        $late = $this->monthlyAdvances($client, 1, 'PF-LATE', self::VS, self::YEAR . '-12-20');
        $this->monthlyAdvances($duplicate, 1, 'PF-DUP');
        $invoice = $this->draft($client, 3000.00, 630.00);

        $candidates = array_column($this->drawdown->candidates($this->supplierId, $invoice), null, 'id');
        foreach ($matching as $m) {
            self::assertTrue($candidates[$m['proforma']]['vs_match']);
            self::assertTrue($candidates[$m['proforma']]['suggested'], 'Shoda VS a vystavení do DUZP: předvybrat.');
        }
        self::assertFalse($candidates[$otherVs[0]['proforma']]['vs_match'], 'Jiný VS se nepředvybere.');
        self::assertTrue($candidates[$late[0]['proforma']]['vs_match']);
        self::assertFalse($candidates[$late[0]['proforma']]['suggested'], 'Záloha vystavená po DUZP faktury se nepředvybere.');
        $order = array_keys($candidates);
        self::assertNotSame($otherVs[0]['proforma'], $order[0], 'Shody VS jsou v seznamu první.');

        $suggestions = $this->container->get(AdvanceVsDrawdown::class)->suggestions($this->supplierId, $invoice);
        self::assertSame(self::VS, $suggestions['variable_symbol']);
        self::assertEqualsCanonicalizing(array_column($matching, 'proforma'), $suggestions['suggested_ids']);
        self::assertEqualsWithDelta(2000.00, $suggestions['suggested_gross'], 0.001);
        self::assertCount(1, $suggestions['other_clients'], 'Záloha se stejným VS na jiné kartě odběratele se ukáže jako upozornění.');
        self::assertSame($duplicate, $suggestions['other_clients'][0]['client_id']);
        self::assertStringContainsString('duplicitní karta', $suggestions['other_clients'][0]['client_name']);

        try {
            $dup = (int) $this->db->pdo()->query("SELECT id FROM invoices WHERE supplier_id = {$this->supplierId} AND varsymbol = 'PF-DUP-1'")->fetchColumn();
            $this->drawdown->applyFull($this->supplierId, $invoice, [$dup]);
            self::fail('Zálohu jiného odběratele čerpat nejde.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('stejnému odběrateli', $e->getMessage());
        }
    }

    public function testHeaderAdvanceIsReplacedOnlyWhenItMatchesSelectedAdvances(): void
    {
        $client = $this->client('Odběratel plynu F');
        $advances = $this->monthlyAdvances($client, 2);
        $invoice = $this->draft($client, 3000.00, 630.00);
        $this->db->pdo()->prepare('UPDATE invoices SET advance_paid_amount = 1500 WHERE id = ?')->execute([$invoice]);

        $suggestions = $this->container->get(AdvanceVsDrawdown::class)->suggestions($this->supplierId, $invoice);
        self::assertFalse($suggestions['header_advance_matches'], 'Zahrnuté zálohy v hlavičce 1 500 ≠ vybrané 2 000.');
        try {
            $this->drawdown->applyFull($this->supplierId, $invoice, array_column($advances, 'proforma'), false, true);
            self::fail('Nesouhlasící odečet v hlavičce se nenahradí.');
        } catch (\DomainException) {
        }

        $this->db->pdo()->prepare('UPDATE invoices SET advance_paid_amount = 2000 WHERE id = ?')->execute([$invoice]);
        self::assertTrue($this->container->get(AdvanceVsDrawdown::class)->suggestions($this->supplierId, $invoice)['header_advance_matches']);
        $this->drawdown->applyFull($this->supplierId, $invoice, array_column($advances, 'proforma'), false, true);
        $inv = $this->container->get(InvoiceRepository::class)->find($invoice);
        self::assertEqualsWithDelta(0.0, (float) $inv['advance_paid_amount'], 0.001, 'Odpočtové řádky nahradily odečet v hlavičce.');
        self::assertEqualsWithDelta(1630.00, (float) $inv['amount_to_pay'], 0.001, 'Zálohy se neodečetly dvakrát.');
    }

    public function testBulkPreviewAndApplyByVariableSymbol(): void
    {
        $clientA = $this->client('Odběratel plynu G');
        $clientB = $this->client('Odběratel plynu H');
        $this->monthlyAdvances($clientA, 3, 'PF-BA', '7700201');
        $this->monthlyAdvances($clientB, 2, 'PF-BB', '7700202');
        $finalA = $this->draft($clientA, 2000.00, 420.00, '7700201');
        $finalB = $this->draft($clientB, 3000.00, 630.00, '7700202');
        $noMatch = $this->draft($clientB, 1000.00, 210.00, '7700299');

        $action = $this->container->get(AdvanceDrawdownAction::class);
        $preview = $this->callAction($action, 'bulkPreview', 'POST', 'admin', ['invoice_ids' => [$finalA, $finalB, $noMatch]]);
        self::assertSame(200, $preview['status'], json_encode($preview['body'], JSON_UNESCAPED_UNICODE));
        $rows = array_column($preview['body']['invoices'], null, 'invoice_id');
        self::assertTrue($rows[$finalA]['ready']);
        self::assertCount(3, $rows[$finalA]['advances']);
        self::assertEqualsWithDelta(-580.00, $rows[$finalA]['amount_to_pay_after'], 0.001, 'Plnění 2 420 − zálohy 3 000.');
        self::assertEqualsWithDelta(580.00, $rows[$finalA]['overpayment'], 0.001);
        self::assertTrue($rows[$finalB]['ready']);
        self::assertEqualsWithDelta(1630.00, $rows[$finalB]['amount_to_pay_after'], 0.001);
        self::assertFalse($rows[$noMatch]['ready']);
        self::assertSame('no_match', $rows[$noMatch]['reason']);
        self::assertSame(2, $preview['body']['summary']['ready']);
        self::assertSame(0, $preview['body']['summary']['applied'], 'Náhled nic nemění.');
        self::assertEqualsWithDelta(2420.00, (float) $this->container->get(InvoiceRepository::class)->find($finalA)['amount_to_pay'], 0.001);

        $apply = $this->callAction($action, 'bulkApply', 'POST', 'admin', ['invoice_ids' => [$finalA, $finalB, $noMatch]]);
        self::assertSame(200, $apply['status']);
        $rows = array_column($apply['body']['invoices'], null, 'invoice_id');
        self::assertTrue($rows[$finalA]['applied']);
        self::assertTrue($rows[$finalB]['applied']);
        self::assertFalse($rows[$noMatch]['applied']);
        self::assertSame(2, $apply['body']['summary']['applied']);
        $repo = $this->container->get(InvoiceRepository::class);
        self::assertEqualsWithDelta(-580.00, (float) $repo->find($finalA)['amount_to_pay'], 0.001);
        self::assertEqualsWithDelta(1630.00, (float) $repo->find($finalB)['amount_to_pay'], 0.001);

        $again = $this->callAction($action, 'bulkPreview', 'POST', 'admin', ['invoice_ids' => [$finalA]]);
        self::assertSame('already_drawn', $again['body']['invoices'][0]['reason'], 'Podruhé se nic neodečte.');
    }

    // ── fixtury ──────────────────────────────────────────────────────────────

    private function setRefundsAllowed(bool $allowed): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = ? WHERE id = ?')->execute([(int) $allowed, $this->supplierId]);
    }

    /**
     * Měsíční zálohy po 1 000 Kč s platebním VS, zaplacené bankou, s DDKP 826,45 + 173,55.
     *
     * @return list<array{proforma:int, bank_entry:int, ddkp_entry:int}>
     */
    private function monthlyAdvances(int $client, int $count, string $prefix = 'PF-PRE', string $vs = self::VS, ?string $issueDate = null): array
    {
        static $seq = 0;
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $seq++;
            $proforma = $this->document('proforma', $prefix . '-' . $i, $client, 826.45, 173.55, null, 0, $issueDate);
            $this->db->pdo()->prepare('UPDATE invoices SET payment_variable_symbol = ? WHERE id = ?')->execute([$vs, $proforma]);
            $tx = $this->payProformaViaBank($proforma, 1000.00);
            $ddkp = $this->document('tax_document', 'DD-' . $prefix . '-' . $i . '-' . $seq, $client, 826.45, 173.55, $proforma, 1, $issueDate);
            $out[] = ['proforma' => $proforma, 'bank_entry' => $this->bankEntry($tx), 'ddkp_entry' => $this->postInvoiceEntry($ddkp)];
        }
        return $out;
    }

    private function draft(int $client, float $base, float $vat, string $vs = self::VS): int
    {
        $id = $this->document('invoice', '', $client, $base, $vat, null, 0, self::YEAR . '-12-15');
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'draft', varsymbol = NULL, payment_variable_symbol = ? WHERE id = ?")
            ->execute([$vs, $id]);
        return $id;
    }

    private function issue(int $invoiceId, string $vs): void
    {
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")->execute([$vs, $invoiceId]);
    }

    private function document(string $type, string $vs, int $clientId, float $base, float $vat, ?int $parentId = null, int $pricesIncludeVat = 0, ?string $date = null): int
    {
        $date ??= self::YEAR . '-06-15';
        $this->db->pdo()->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, prices_include_vat, total_without_vat, total_vat, total_with_vat,
                 paid_total, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, "issued", "1", ?)'
        )->execute([$this->supplierId, $vs, $type, $parentId, $clientId, $date, $date, $date,
            $this->currencyId, $pricesIncludeVat, $base, $vat, round($base + $vat, 2), $this->userId]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code)
             VALUES (?, 'Dodávka plynu', 1, 'ks', ?, ?, 21, ?, ?, ?, 0, '1')"
        )->execute([$id, $base, $this->rate21, $base, $vat, round($base + $vat, 2)]);
        return $id;
    }

    private function payProformaViaBank(int $proformaId, float $amount): int
    {
        $tx = $this->transaction($this->statement(), $amount, ['match_status' => 'auto_exact', 'matched_invoice_id' => $proformaId]);
        $this->invoicePayment($proformaId, $tx, $amount);
        $res = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $res['action'], 'Inkaso zálohy se má zaúčtovat: ' . ($res['reason'] ?? ''));
        $this->db->pdo()->prepare('UPDATE invoices SET paid_total = ? WHERE id = ?')->execute([$amount, $proformaId]);
        return $tx;
    }

    private function postInvoiceEntry(int $invoiceId): int
    {
        return $this->posting->postDocument(
            $this->supplierId,
            'invoice',
            $invoiceId,
            $this->posting->buildFromInvoice($this->supplierId, $invoiceId),
            ['entry_date' => self::YEAR . '-12-15'],
        );
    }

    private function bankEntry(int $txId): int
    {
        return (int) $this->db->pdo()->query(
            "SELECT id FROM journal_entries WHERE supplier_id={$this->supplierId}
              AND source_type='bank' AND source_id={$txId} AND reversed_by IS NULL LIMIT 1"
        )->fetchColumn();
    }

    /**
     * @param list<int> $entryIds
     * @return array<string,float>
     */
    private function accountSums(array $entryIds): array
    {
        $sum = [];
        foreach ($entryIds as $entryId) {
            foreach ($this->linesByAccountCode($entryId) as $code => $sides) {
                $sum[$code] = round(($sum[$code] ?? 0.0) + ($sides['debit'] ?? 0.0) - ($sides['credit'] ?? 0.0), 2);
            }
        }
        return $sum;
    }

    private function assertBalancedEntry(int $entryId): void
    {
        $entry = $this->journal->find($entryId, $this->supplierId);
        $debit = 0;
        $credit = 0;
        foreach ($entry['lines'] as $l) {
            $cents = (int) round((float) $l['amount'] * 100);
            if ($l['side'] === 'debit') {
                $debit += $cents;
            } else {
                $credit += $cents;
            }
        }
        self::assertSame($debit, $credit, 'Σ MD == Σ D (v haléřích).');
    }

    private static function cents(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100.0);
    }
}
