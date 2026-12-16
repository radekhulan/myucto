<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\PurchaseInvoice\AdvanceDeductionLinesAction;
use MyInvoice\Action\PurchaseInvoice\LinkAdvancePurchaseInvoiceAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Postupné odečítání jedné poskytnuté zálohy s daňovým dokladem k platbě (DDKP) víc
 * konečnými fakturami ({@see PurchaseAdvanceDeduction::drawdown()}).
 *
 * Syntetický případ: záloha 990,01 zaplacená v září, DDKP 818,19 + 171,82 (21 %). Měsíční
 * konečné faktury odečtou postupně 250,00 (říjen), 500,00 (listopad) a zbytek 240,01
 * (prosinec). Odpočty dají dohromady přesně DDKP, každá faktura zaúčtuje 321 MD / 314 D
 * jen svůj základ a 314 po celém cyklu skončí na nule.
 */
#[Group('integration')]
final class PurchaseDdkpPartialDrawdownTest extends BankPostingTestCase
{
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->db->pdo();
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->vatRateId === 0) {
            self::markTestSkipped('Chybí sazba 21 % v DB.');
        }
        $pdo->prepare("UPDATE supplier SET is_vat_payer = 1, is_identified = 0, dic = 'CZ12345678' WHERE id = ?")
            ->execute([$this->supplierId]);
    }

    public function testDrawdownsAreProportionalAndTheLastTakesTheExactRemainder(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-ALO');
        $deduction = new PurchaseAdvanceDeduction($this->db);

        $f1 = $this->final('PF-ALO-1', $advance, '2099-10-15', [400.00, 84.00]);
        $d1 = $deduction->drawdown($this->supplierId, $advance, $f1, 250.00);
        self::assertSame(99001, self::cents($d1['total']));
        self::assertSame(0, self::cents($d1['drawn']));
        self::assertSame(99001, self::cents($d1['remaining']));
        self::assertCount(1, $d1['lines']);
        self::assertSame(-20661, self::cents($d1['lines'][0]['base']));
        self::assertSame(-4339, self::cents($d1['lines'][0]['vat']));
        self::assertSame(-25000, self::cents($d1['lines'][0]['gross']));
        $this->deduct($f1, $advance, $d1['lines']);

        $f2 = $this->final('PF-ALO-2', $advance, '2099-11-15', [600.00, 126.00]);
        $d2 = $deduction->drawdown($this->supplierId, $advance, $f2, 500.00);
        self::assertSame(25000, self::cents($d2['drawn']), 'Koncept i přijatá faktura odečítají svou část.');
        self::assertSame(74001, self::cents($d2['remaining']));
        self::assertSame(-41322, self::cents($d2['lines'][0]['base']));
        self::assertSame(-8678, self::cents($d2['lines'][0]['vat']));
        $this->deduct($f2, $advance, $d2['lines']);

        $f3 = $this->final('PF-ALO-3', $advance, '2099-12-15', [300.00, 63.00]);
        try {
            $deduction->drawdown($this->supplierId, $advance, $f3, 240.03);
            self::fail('Víc než zbytek zálohy odečíst nejde.');
        } catch (PurchaseAdvanceLinkException $e) {
            self::assertSame('advance_overdrawn', $e->errorCode);
            self::assertSame(422, $e->status);
            self::assertStringContainsString('240,01', $e->getMessage());
        }
        $d3 = $deduction->drawdown($this->supplierId, $advance, $f3);
        self::assertSame(24001, self::cents($d3['amount']), 'Bez částky celý zbytek.');
        self::assertSame(-19836, self::cents($d3['lines'][0]['base']), 'Poslední čerpání bere přesný zbytek základu.');
        self::assertSame(-4165, self::cents($d3['lines'][0]['vat']), 'Poslední čerpání bere přesný zbytek daně.');
        $this->deduct($f3, $advance, $d3['lines']);

        $sum = $this->db->pdo()->query(
            "SELECT -SUM(total_without_vat) AS base, -SUM(total_vat) AS vat FROM purchase_invoice_items
              WHERE advance_purchase_invoice_id = {$advance} AND total_with_vat < 0"
        )->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(81819, self::cents($sum['base']), 'Odpočty všech faktur = základ DDKP.');
        self::assertSame(17182, self::cents($sum['vat']), 'Odpočty všech faktur = daň DDKP.');

        $done = $deduction->drawdown($this->supplierId, $advance, 0);
        self::assertSame(0, self::cents($done['remaining']));
        self::assertSame([], $done['lines']);
    }

    public function testEachFinalPostsItsShareAndTheAdvanceEndsAtZero(): void
    {
        [$advance, $txEntry, $ddkpEntry] = $this->paidAdvanceWithDdkp('ZPF-POS');
        [$f1, $f2, $f3] = $this->threeDrawdowns($advance, 'PF-POS');

        $e1 = $this->postFinal($f1, '2099-10-15');
        $l1 = $this->linesByAccountCode($e1);
        self::assertSame(40000, self::cents($l1[$this->expenseAccount($l1)]['debit']), 'Náklad = plnění bez odpočtu zálohy.');
        self::assertSame(8400, self::cents($l1['343.100']['debit']), '343 MD = DPH plnění.');
        self::assertSame(4339, self::cents($l1['343.100']['credit']), '343 D = vrácení jen podílu daně DDKP.');
        self::assertSame(44061, self::cents($l1['321']['credit']));
        self::assertSame(20661, self::cents($l1['321']['debit']), '321 MD = zúčtování jen základu odpočtu.');
        self::assertSame(20661, self::cents($l1['314']['credit']));
        $this->assertBalanced($e1);
        self::assertNotNull($this->saldoItem($advance), 'Částečně čerpaná záloha zůstává v saldokontu otevřená.');

        $e2 = $this->postFinal($f2, '2099-11-15');
        $l2 = $this->linesByAccountCode($e2);
        self::assertSame(41322, self::cents($l2['314']['credit']));
        self::assertSame(8678, self::cents($l2['343.100']['credit']));
        $this->assertBalanced($e2);

        $e3 = $this->postFinal($f3, '2099-12-15');
        $l3 = $this->linesByAccountCode($e3);
        self::assertSame(19836, self::cents($l3['314']['credit']), 'Poslední faktura zúčtuje přesný zbytek zálohy.');
        self::assertSame(4165, self::cents($l3['343.100']['credit']));
        $this->assertBalanced($e3);

        $sum = $this->accountSums([$txEntry, $ddkpEntry, $e1, $e2, $e3]);
        self::assertSame(0, self::cents($sum['314'] ?? 0), 'Poskytnutá záloha 314 po všech čerpáních na nule.');
        $paid = round(484.00 - 250.00 + 726.00 - 500.00 + 363.00 - 240.01, 2);
        self::assertSame(self::cents($paid), -self::cents($sum['321'] ?? 0), '321 = jen doplatky faktur.');
        self::assertNull($this->saldoItem($advance), 'Saldokonto 314 zálohu po všech čerpáních uzavře.');
    }

    /** @return array<string,mixed>|null položka zálohy v saldokontu 314 */
    private function saldoItem(int $advance): ?array
    {
        $report = $this->container->get(\MyInvoice\Service\Accounting\Reports\SaldoService::class)
            ->build($this->supplierId, $this->periodId, self::YEAR . '-12-31', '314');
        foreach ($report['accounts'] as $block) {
            foreach ($block['partners'] as $partner) {
                foreach ($partner['items'] as $item) {
                    if ($item['doc_type'] === 'purchase_invoice' && $item['doc_id'] === $advance) {
                        return $item;
                    }
                }
            }
        }
        return null;
    }

    public function testVatReportsCarryOnlyTheShareOfEachFinal(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-VAT');
        $finals = $this->threeDrawdowns($advance, 'PF-VAT');

        // Říjen: plnění 400 + 84 a odpočet 206,61 + 43,39.
        $kh = new \SimpleXMLElement($this->container->get(KontrolniHlaseniBuilder::class)->build($this->supplierId, self::YEAR, 10)['xml']);
        self::assertSame('193.39', (string) $kh->DPHKH1->VetaB3['zakl_dane1'], 'KH B.3 říjen: základ po podílu odpočtu.');
        self::assertSame('40.61', (string) $kh->DPHKH1->VetaB3['dan1'], 'KH B.3 říjen: daň po podílu odpočtu.');
        $dp = (new \SimpleXMLElement($this->container->get(DphPriznaniBuilder::class)->build($this->supplierId, self::YEAR, 10, 'monthly')['xml']))->DPHDP3;
        self::assertSame('193', (string) $dp->Veta4['pln23']);
        self::assertSame('41', (string) $dp->Veta4['odp_tuz23_nar']);

        // Prosinec: plnění 300 + 63 a zbytek odpočtu 198,36 + 41,65.
        $kh = new \SimpleXMLElement($this->container->get(KontrolniHlaseniBuilder::class)->build($this->supplierId, self::YEAR, 12)['xml']);
        self::assertSame('101.64', (string) $kh->DPHKH1->VetaB3['zakl_dane1']);
        self::assertSame('21.35', (string) $kh->DPHKH1->VetaB3['dan1']);

        $ledger = $this->container->get(\MyInvoice\Service\Report\VatLedgerService::class);
        $byFinal = [];
        foreach ($ledger->rows($this->supplierId, self::YEAR . '-10-01', self::YEAR . '-12-31') as $row) {
            if ($row['source'] === 'purchase' && in_array($row['invoice_id'], $finals, true)) {
                $byFinal[$row['invoice_id']] = round(($byFinal[$row['invoice_id']] ?? 0.0) + (float) $row['vat_czk'], 2);
            }
        }
        self::assertSame([4061, 3922, 2135], array_map(self::cents(...), array_values(array_replace(array_flip($finals), $byFinal))),
            'Evidence DPH: každá faktura daň plnění minus svůj podíl daně DDKP.');
        self::assertSame(self::cents(84.00 + 126.00 + 63.00 - 171.82), self::cents(array_sum($byFinal)), 'Daň DDKP se neuplatní dvakrát.');
    }

    public function testAdvanceStaysOfferedWhileSomethingRemainsAndShowsItsBalance(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-OFR');
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $deduction = new PurchaseAdvanceDeduction($this->db);

        $f1 = $this->final('PF-OFR-1', $advance, '2099-10-15', [400.00, 84.00]);
        $this->deduct($f1, $advance, $deduction->drawdown($this->supplierId, $advance, $f1, 250.00)['lines']);

        $balance = $repo->find($advance, $this->supplierId)['advance_balance'];
        self::assertSame(99001, self::cents($balance['paid']));
        self::assertSame(25000, self::cents($balance['drawn']));
        self::assertSame(74001, self::cents($balance['remaining']), 'Zbytek zálohy je vidět na záloze.');
        self::assertTrue($balance['shareable']);

        $f2 = $this->purchase('PF-OFR-2', $this->vendorOf($advance), 'invoice', null, '2099-11-15', [[600.00, 126.00]]);
        $offered = array_values(array_filter($repo->advanceCandidates($f2, $this->supplierId), static fn (array $c): bool => $c['id'] === $advance));
        self::assertCount(1, $offered, 'Částečně odečtená záloha s DDKP se nabízí další faktuře.');
        self::assertSame(74001, self::cents($offered[0]['remaining']));
        $linked = $this->link($f2, $advance);
        self::assertSame(200, $linked['status'], json_encode($linked['body']));
        $this->deduct($f2, $advance, $deduction->drawdown($this->supplierId, $advance, $f2)['lines']);

        $balance = $repo->find($advance, $this->supplierId)['advance_balance'];
        self::assertSame(0, self::cents($balance['remaining']));
        $f3 = $this->purchase('PF-OFR-3', $this->vendorOf($advance), 'invoice', null, '2099-12-15', [[100.00, 21.00]]);
        self::assertSame([], array_filter($repo->advanceCandidates($f3, $this->supplierId), static fn (array $c): bool => $c['id'] === $advance),
            'Vyčerpaná záloha se nenabízí.');
        $refused = $this->link($f3, $advance);
        self::assertSame(409, $refused['status']);
        self::assertSame('advance_settled', $refused['body']['error']['code'] ?? null);
    }

    public function testCancelledAndDeletedFinalsFreeTheirDraw(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-FRE');
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $f1 = $this->final('PF-FRE-1', $advance, '2099-10-15', [400.00, 84.00]);
        $this->deduct($f1, $advance, $deduction->drawdown($this->supplierId, $advance, $f1, 250.00)['lines']);
        $f2 = $this->final('PF-FRE-2', $advance, '2099-11-15', [600.00, 126.00]);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'draft' WHERE id = ?")->execute([$f2]);
        $this->deduct($f2, $advance, $deduction->drawdown($this->supplierId, $advance, $f2, 500.00)['lines']);
        self::assertSame(24001, self::cents($deduction->drawdown($this->supplierId, $advance)['remaining']), 'Koncept odečítá svou část.');

        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?")->execute([$f1]);
        self::assertSame(49001, self::cents($deduction->drawdown($this->supplierId, $advance)['remaining']), 'Storno vrací čerpání.');

        $this->container->get(PurchaseInvoiceRepository::class)->delete($f2, $this->supplierId);
        self::assertSame(99001, self::cents($deduction->drawdown($this->supplierId, $advance)['remaining']), 'Smazaný koncept vrací čerpání.');

        // Uvolněný zbytek odečte jiná faktura; storno první pak nejde vrátit, odpočty by převýšily DDKP.
        $f3 = $this->final('PF-FRE-3', $advance, '2099-12-15', [900.00, 189.00]);
        $this->deduct($f3, $advance, $deduction->drawdown($this->supplierId, $advance, $f3)['lines']);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/purchase-invoices/' . $f1 . '/transition')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['target' => 'received']);
        $response = $this->container->get(\MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction::class)(
            $request, new Psr7Response(), ['id' => (string) $f1],
        );
        $response->getBody()->rewind();
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('advance_overdeducted', json_decode((string) $response->getBody(), true)['error']['code'] ?? null);
        self::assertSame('cancelled', $this->db->pdo()->query("SELECT status FROM purchase_invoices WHERE id = {$f1}")->fetchColumn());
    }

    public function testDeductionOverTheRemainderIsRefusedOnSaveAndByTheApi(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-OVR');
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $f1 = $this->final('PF-OVR-1', $advance, '2099-10-15', [600.00, 126.00]);
        $this->deduct($f1, $advance, $deduction->drawdown($this->supplierId, $advance, $f1, 700.00)['lines']);

        $f2 = $this->final('PF-OVR-2', $advance, '2099-11-15', [600.00, 126.00]);
        $this->insertDeduction($f2, $advance, -330.58, -69.42);
        try {
            (new PurchaseAdvanceLinks($this->db))->sync($this->supplierId, $f2);
            self::fail('Odpočet nad zbytek DDKP se nesmí uložit.');
        } catch (PurchaseAdvanceLinkException $e) {
            self::assertSame('advance_overdeducted', $e->errorCode);
            self::assertSame(422, $e->status);
            self::assertStringContainsString('290,01', $e->getMessage(), 'Hláška říká, kolik zbývá.');
        }

        $response = $this->deductionLines(['advance_id' => $advance, 'final_id' => $f2, 'amount' => '400']);
        self::assertSame(422, $response['status']);
        self::assertSame('advance_overdrawn', $response['body']['error']['code'] ?? null);
        $response = $this->deductionLines(['advance_id' => $advance, 'final_id' => $f2, 'amount' => 'abc']);
        self::assertSame(400, $response['status']);
        $response = $this->deductionLines(['advance_id' => $advance, 'final_id' => $f2, 'amount' => '100']);
        self::assertSame(200, $response['status']);
        self::assertSame(29001, self::cents($response['body']['remaining'] ?? null), 'Vlastní odpočty faktury se do zbytku nepočítají.');
        self::assertSame(-10000, self::cents($response['body']['lines'][0]['gross'] ?? null));
    }

    public function testPostingRejectsDrawdownsOverTheTaxDocument(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-PST');
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $f1 = $this->final('PF-PST-1', $advance, '2099-10-15', [600.00, 126.00]);
        $this->deduct($f1, $advance, $deduction->drawdown($this->supplierId, $advance, $f1, 700.00)['lines']);
        $f2 = $this->final('PF-PST-2', $advance, '2099-11-15', [600.00, 126.00]);
        $this->insertDeduction($f2, $advance, -330.58, -69.42);

        try {
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $f2);
            self::fail('Odpočty všech faktur nad DDKP se nesmí zaúčtovat.');
        } catch (PostingException $e) {
            self::assertSame('advance_settlement_ambiguous', $e->errorCode);
            self::assertStringContainsString('330.58', $e->getMessage());
            self::assertStringContainsString('909.09', $e->getMessage(), 'Součet základů všech faktur (578,51 + 330,58).');
            self::assertStringContainsString('818.19', $e->getMessage());
        }
    }

    /**
     * Částečný odpočet nad částku faktury se odmítne (editor, uložení i zaúčtování), například
     * ručně přepsaný odpočet 600,00 na faktuře za 484,00 se zbytkem zálohy 990,01. Odpočet,
     * který zálohu vyčerpá, smí fakturu převýšit (vyúčtování s přeplatkem).
     */
    public function testPartialDeductionAboveInvoiceTotalIsRefusedUnlessItExhaustsTheAdvance(): void
    {
        [$advance] = $this->paidAdvanceWithDdkp('ZPF-INV');
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $f1 = $this->final('PF-INV-1', $advance, '2099-10-15', [400.00, 84.00]);

        $response = $this->deductionLines(['advance_id' => $advance, 'final_id' => $f1, 'amount' => '600']);
        self::assertSame(422, $response['status'], json_encode($response['body']));
        self::assertSame('advance_exceeds_invoice', $response['body']['error']['code'] ?? null);
        self::assertStringContainsString('484,00', (string) ($response['body']['error']['message'] ?? ''));
        $response = $this->deductionLines(['advance_id' => $advance, 'amount' => '600', 'invoice_total' => '484']);
        self::assertSame(422, $response['status'], 'Neuložená faktura: částka z editoru.');
        self::assertSame(200, $this->deductionLines(['advance_id' => $advance, 'final_id' => $f1, 'amount' => '484'])['status']);
        $whole = $this->deductionLines(['advance_id' => $advance, 'final_id' => $f1, 'amount' => '990.01']);
        self::assertSame(200, $whole['status'], 'Odpočet celého zbytku (přeplatek) projde.');

        $this->insertDeduction($f1, $advance, -495.87, -104.13);
        $deduction->clearHeaderAdvanceWhenDeducted($this->supplierId, $f1);
        try {
            (new PurchaseAdvanceLinks($this->db))->sync($this->supplierId, $f1);
            self::fail('Částečný odpočet nad částku faktury se nesmí uložit.');
        } catch (PurchaseAdvanceLinkException $e) {
            self::assertSame('advance_exceeds_invoice', $e->errorCode);
            self::assertSame(422, $e->status);
        }
        try {
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $f1);
            self::fail('Částečný odpočet nad částku faktury se nesmí zaúčtovat.');
        } catch (PostingException $e) {
            self::assertSame('advance_settlement_ambiguous', $e->errorCode);
            self::assertStringContainsString('převyšuje částku faktury', $e->getMessage());
        }

        // Vyúčtování celé zálohy s přeplatkem zůstává: faktura za 484,00 odečte 990,01.
        $f2 = $this->final('PF-INV-2', $advance, '2099-10-20', [400.00, 84.00]);
        $this->db->pdo()->prepare('DELETE FROM purchase_invoice_items WHERE purchase_invoice_id = ? AND advance_purchase_invoice_id IS NOT NULL')->execute([$f1]);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?")->execute([$f1]);
        $this->deduct($f2, $advance, $deduction->drawdown($this->supplierId, $advance, $f2)['lines']);
        $l2 = $this->linesByAccountCode($this->postFinal($f2, '2099-10-20'));
        self::assertSame(81819, self::cents($l2['314']['credit']), 'Celá záloha zúčtovaná, přeplatek zůstane na 321.');
    }

    /**
     * Daň DDKP na samostatné analytice dodavatele (314.611) převede každá faktura jen ve svém
     * podílu, obě analytiky skončí po všech čerpáních na nule.
     */
    public function testVatOnVendorAnalyticIsTransferredProportionally(): void
    {
        $this->analytic('314.610', 'Zálohy dodavatel');
        $this->analytic('314.611', 'Zálohy dodavatel, DPH');
        $vendor = $this->client('Dodavatel ZPF-ANL');
        $this->container->get(ClientRepository::class)->setAdvancePaidAccounts($vendor, $this->supplierId, [
            'advance_paid_account_code' => '314.610',
            'advance_paid_vat_account_code' => '314.611',
        ]);
        [$advance, $txEntry, $ddkpEntry] = $this->paidAdvanceWithDdkp('ZPF-ANL', $vendor);
        [$f1, $f2, $f3] = $this->threeDrawdowns($advance, 'PF-ANL');

        $entries = [];
        $transfers = [];
        foreach ([[$f1, '2099-10-15'], [$f2, '2099-11-15'], [$f3, '2099-12-15']] as [$final, $date]) {
            $entries[] = $entry = $this->postFinal($final, $date);
            $transfers[] = self::cents($this->linesByAccountCode($entry)['314.611']['debit'] ?? 0);
        }
        self::assertSame([4339, 8678, 4165], $transfers, 'Převod daně DDKP po podílech faktur.');
        $sum = $this->accountSums([$txEntry, $ddkpEntry, ...$entries]);
        self::assertSame(0, self::cents($sum['314.610'] ?? 0));
        self::assertSame(0, self::cents($sum['314.611'] ?? 0));
    }

    /** Samostatný DDKP (nákup kartou) dál vyúčtuje jediná konečná faktura. */
    public function testStandaloneTaxDocumentIsNotShared(): void
    {
        $vendor = $this->client('Dodavatel ZPF-SAM');
        $ddkp = $this->purchase('DDKP-SAM', $vendor, 'tax_document', null, '2099-09-10', [[818.19, 171.82]]);
        $f1 = $this->purchase('PF-SAM-1', $vendor, 'invoice', null, '2099-10-15', [[400.00, 84.00]]);
        self::assertSame(200, $this->link($f1, $ddkp)['status']);
        $f2 = $this->purchase('PF-SAM-2', $vendor, 'invoice', null, '2099-11-15', [[400.00, 84.00]]);
        $refused = $this->link($f2, $ddkp);
        self::assertSame(409, $refused['status']);
        self::assertSame('advance_settled', $refused['body']['error']['code'] ?? null);
    }

    // ── fixtury ──────────────────────────────────────────────────────────────

    /** @return array{0:int, 1:int, 2:int} tři konečné faktury s odpočty 250,00, 500,00 a zbytkem 240,01 */
    private function threeDrawdowns(int $advance, string $prefix): array
    {
        $deduction = new PurchaseAdvanceDeduction($this->db);
        $f1 = $this->final($prefix . '-1', $advance, '2099-10-15', [400.00, 84.00]);
        $this->deduct($f1, $advance, $deduction->drawdown($this->supplierId, $advance, $f1, 250.00)['lines']);
        $f2 = $this->final($prefix . '-2', $advance, '2099-11-15', [600.00, 126.00]);
        $this->deduct($f2, $advance, $deduction->drawdown($this->supplierId, $advance, $f2, 500.00)['lines']);
        $f3 = $this->final($prefix . '-3', $advance, '2099-12-15', [300.00, 63.00]);
        $this->deduct($f3, $advance, $deduction->drawdown($this->supplierId, $advance, $f3)['lines']);
        return [$f1, $f2, $f3];
    }

    /**
     * Záloha 990,01 zaplacená v září, DDKP 818,19 + 171,82 v září, obojí zaúčtované.
     *
     * @return array{0:int, 1:int, 2:int} záloha, zápis úhrady, zápis DDKP
     */
    private function paidAdvanceWithDdkp(string $number, ?int $vendor = null): array
    {
        $vendor ??= $this->client('Dodavatel ' . $number);
        $advance = $this->purchase($number, $vendor, 'advance', null, '2099-09-05', [[990.01, 0.00]]);
        $txEntry = $this->payAdvance($advance, 990.01, '2099-09-05');
        $ddkp = $this->purchase('DDKP-' . $number, $vendor, 'tax_document', $advance, '2099-09-10', [[818.19, 171.82]]);
        $ddkpEntry = $this->posting->postDocument(
            $this->supplierId,
            'purchase_invoice',
            $ddkp,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $ddkp),
            ['entry_date' => '2099-09-10'],
        );
        return [$advance, $txEntry, $ddkpEntry];
    }

    /**
     * Konečná faktura s plněním navázaná na zálohu jako v aplikaci: první hlavičkou, další
     * (zálohu už vyúčtovává jiná faktura) řádkem čerpání přes akci propojení.
     *
     * @param array{0:float, 1:float} $supply
     */
    private function final(string $number, int $advance, string $date, array $supply): int
    {
        $id = $this->purchase($number, $this->vendorOf($advance), 'invoice', null, $date, [$supply]);
        $linked = $this->link($id, $advance);
        self::assertSame(200, $linked['status'], json_encode($linked['body']));
        return $id;
    }

    /**
     * Vloží odpočtové řádky z {@see PurchaseAdvanceDeduction::drawdown()} a uloží je jako
     * SetPurchaseInvoiceItemsAction (přepočet hlavičky, vynulování zálohy v hlavičce, sync).
     *
     * @param list<array<string,mixed>> $lines
     */
    private function deduct(int $finalId, int $advance, array $lines): void
    {
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            $this->insertDeduction($finalId, $advance, (float) $line['base'], (float) $line['vat']);
        }
        (new PurchaseAdvanceDeduction($this->db))->clearHeaderAdvanceWhenDeducted($this->supplierId, $finalId);
        (new PurchaseAdvanceLinks($this->db))->sync($this->supplierId, $finalId);
    }

    private function insertDeduction(int $finalId, int $advance, float $base, float $vat): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, advance_purchase_invoice_id)
             VALUES (?, 'Odpočet zálohy', 1, 'ks', ?, ?, 21.00, ?, ?, ?, 9, ?)"
        )->execute([$finalId, $base, $this->vatRateId, $base, $vat, round($base + $vat, 2), $advance]);
        $pdo->prepare(
            'UPDATE purchase_invoices f
                SET f.total_without_vat = (SELECT SUM(total_without_vat) FROM purchase_invoice_items WHERE purchase_invoice_id = f.id),
                    f.total_vat = (SELECT SUM(total_vat) FROM purchase_invoice_items WHERE purchase_invoice_id = f.id),
                    f.total_with_vat = (SELECT SUM(total_with_vat) FROM purchase_invoice_items WHERE purchase_invoice_id = f.id)
              WHERE f.id = ?'
        )->execute([$finalId]);
    }

    private function vendorOf(int $documentId): int
    {
        return (int) $this->db->pdo()->query('SELECT vendor_id FROM purchase_invoices WHERE id = ' . $documentId)->fetchColumn();
    }

    /** @param list<array{0:float, 1:float}> $items základ, daň */
    private function purchase(string $number, int $vendorId, string $kind, ?int $parentId, string $date, array $items): int
    {
        $base = 0.0;
        $vat = 0.0;
        foreach ($items as $it) {
            $base += $it[0];
            $vat += $it[1];
        }
        $base = round($base, 2);
        $vat = round($vat, 2);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, parent_purchase_invoice_id,
                 vat_deduction, issue_date, tax_date, due_date, received_at, currency_id, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, "{}", ?, ?, "full", ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, "received", ?, ?)'
        )->execute([$this->supplierId, $vendorId, $number, $kind, $parentId, $date, $date, $date, $date,
            $this->currencyId, $base, $vat, round($base + $vat, 2), $kind === 'advance' ? null : '40', $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Položka', 1, 'ks', ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($items as $i => $it) {
            $insert->execute([$id, $it[0], $this->vatRateId, abs($it[1]) > 0.0 ? 21.00 : 0.00, $it[0], $it[1], round($it[0] + $it[1], 2), $i]);
        }
        return $id;
    }

    private function payAdvance(int $advanceId, float $amount, string $date): int
    {
        $tx = $this->transaction($this->statement(), -$amount, ['match_status' => 'manual', 'posted_at' => $date]);
        $this->paymentMatch($tx, $advanceId, $amount);
        $res = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $res['action'], 'Úhrada zálohy se má zaúčtovat: ' . ($res['reason'] ?? ''));
        return (int) $this->db->pdo()->query(
            "SELECT id FROM journal_entries WHERE supplier_id={$this->supplierId} AND source_type='bank' AND source_id={$tx} AND reversed_by IS NULL LIMIT 1"
        )->fetchColumn();
    }

    private function postFinal(int $finalId, string $date): int
    {
        return $this->posting->postDocument(
            $this->supplierId,
            'purchase_invoice',
            $finalId,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $finalId),
            ['entry_date' => $date],
        );
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function link(int $finalId, int $advanceId): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/purchase-invoices/' . $finalId . '/link-advance')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['advance_id' => $advanceId]);
        $response = $this->container->get(LinkAdvancePurchaseInvoiceAction::class)($request, new Psr7Response(), ['id' => (string) $finalId]);
        $response->getBody()->rewind();
        return ['status' => $response->getStatusCode(), 'body' => (array) json_decode((string) $response->getBody(), true)];
    }

    /**
     * @param array<string,int|string> $query
     * @return array{status:int, body:array<string,mixed>}
     */
    private function deductionLines(array $query): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/purchase-invoices/advance-deduction-lines')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withQueryParams($query);
        $response = $this->container->get(AdvanceDeductionLinesAction::class)($request, new Psr7Response());
        $response->getBody()->rewind();
        return ['status' => $response->getStatusCode(), 'body' => (array) json_decode((string) $response->getBody(), true)];
    }

    private function analytic(string $code, string $name): void
    {
        if ($this->accounts->findByCode($this->supplierId, $code) !== null) {
            return;
        }
        $parent = $this->accounts->findByCode($this->supplierId, '314');
        self::assertNotNull($parent, 'Osnova firmy musí mít účet 314.');
        $this->accounts->insert($this->supplierId, [
            'account_code' => $code, 'name' => $name, 'account_type' => 'asset', 'normal_side' => 'debit',
            'parent_id' => (int) $parent['id'], 'is_synthetic' => false, 'is_active' => true,
        ]);
    }

    /** @param array<string,array{debit:float,credit:float}> $byAcc */
    private function expenseAccount(array $byAcc): string
    {
        $codes = array_values(array_filter(
            array_map('strval', array_keys($byAcc)),
            static fn (string $c): bool => str_starts_with($c, '5'),
        ));
        self::assertCount(1, $codes, 'Náklad má být na jednom účtu: ' . implode(', ', $codes));
        return $codes[0];
    }

    /**
     * @param list<int> $entryIds
     * @return array<string,float> Σ (MD − D) po účtech
     */
    private function accountSums(array $entryIds): array
    {
        $sum = [];
        foreach ($entryIds as $entryId) {
            $lines = $this->linesByAccountCode($entryId);
            $bankAnalytic = array_filter(array_keys($lines), static fn ($c): bool => (string) $c !== '221' && str_starts_with((string) $c, '221')) !== [];
            foreach ($lines as $code => $sides) {
                if ((string) $code === '221' && $bankAnalytic) {
                    continue; // alias analytiky banky, sčítala by se dvakrát
                }
                $sum[(string) $code] = round(($sum[(string) $code] ?? 0.0) + $sides['debit'] - $sides['credit'], 2);
            }
        }
        return $sum;
    }

    private function assertBalanced(int $entryId): void
    {
        $debit = 0;
        $credit = 0;
        foreach ($this->journal->find($entryId, $this->supplierId)['lines'] as $l) {
            $cents = self::cents($l['amount']);
            $l['side'] === 'debit' ? $debit += $cents : $credit += $cents;
        }
        self::assertSame($debit, $credit, 'Σ MD == Σ D (v haléřích).');
    }

    private static function cents(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100.0);
    }
}
