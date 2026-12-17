<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\PurchaseInvoice\AdvanceDeductionLinesAction;
use MyInvoice\Action\PurchaseInvoice\LinkAdvancePurchaseInvoiceAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Odpočet poskytnutých záloh, které čerpaly i převzaté konečné faktury (převod z účetního
 * programu, řádky `purchase_advance_deductions` se zdrojem `import` a `saldo`), zálohy
 * uhrazené před začátkem účetnictví v MyÚčtu, nabídka záloh a vyúčtování s přeplatkem.
 *
 * Syntetický případ vychází z vyúčtování plynu po odběrných místech: převzaté faktury
 * z předchozího programu čerpaly každou měsíční zálohu jen zčásti (čerpání nese základ,
 * o který faktura snížila zálohu na 314), zbytek odečte nová faktura v MyÚčtu.
 */
#[Group('integration')]
final class PurchaseAdvanceTakenOverDrawTest extends BankPostingTestCase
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

    /**
     * Záloha s DDKP (1 000 + 210), kterou převzatá faktura čerpala základem 400: zbývá 726
     * s DPH. Nabídne se, připojí se řádkem čerpání a nová faktura odečte jen zbytek, takže
     * 314 zálohy skončí na nule a daň DDKP se vrátí jen v podílu 126.
     */
    public function testDdkpAdvanceDrawnByImportOffersOnlyTheRemainder(): void
    {
        $vendor = $this->client('Dodavatel plynu IMP');
        [$advance, $payEntry, $ddkpEntry] = $this->paidAdvanceWithDdkp('ZAL-IMP', $vendor);
        $taken = $this->purchase('PF-IMP-0', $vendor, 'invoice', null, '2099-02-10', [[500.00, 105.00]]);
        $this->ledgerDraw($taken, $advance, 400.00, 'import');

        $draws = new PurchaseAdvanceDraw($this->db);
        self::assertSame(48400, self::cents($draws->drawnByOthers($this->supplierId, $advance, 0)),
            'Čerpání převodu (základ 400) se počítá s DPH podle DDKP.');
        $balance = $this->container->get(PurchaseInvoiceRepository::class)->find($advance, $this->supplierId)['advance_balance'];
        self::assertSame(72600, self::cents($balance['remaining']));
        self::assertTrue($balance['shareable'], 'Záloha čerpaná převodem jde čerpat dál.');

        $final = $this->purchase('PF-IMP-1', $vendor, 'invoice', null, '2099-03-15', [[1000.00, 210.00]]);
        $offered = $this->candidate($final, $advance);
        self::assertNotNull($offered, 'Převedená a částečně čerpaná záloha se nabízí.');
        self::assertSame(72600, self::cents($offered['remaining']));
        self::assertSame('tax_document', $offered['deduction_mode']);
        self::assertSame('DDKP-ZAL-IMP', $offered['tax_document_numbers']);

        $linked = $this->link($final, $advance);
        self::assertSame(200, $linked['status'], json_encode($linked['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertNull($this->piRow($final)['advance_purchase_invoice_id'], 'Zálohu čerpanou převodem nese řádek čerpání, ne hlavička.');
        self::assertSame([$advance], (new PurchaseAdvanceLinks($this->db))->advanceIds($this->supplierId, $final));

        $drawdown = (new PurchaseAdvanceDeduction($this->db))->drawdown($this->supplierId, $advance, $final);
        self::assertSame(72600, self::cents($drawdown['remaining']));
        self::assertSame(48400, self::cents($drawdown['drawn']));
        self::assertSame([-60000, -12600], [self::cents($drawdown['lines'][0]['base']), self::cents($drawdown['lines'][0]['vat'])]);
        $this->deduct($final, $advance, $drawdown['lines']);

        $entry = $this->postFinal($final, '2099-03-15');
        $lines = $this->linesByAccountCode($entry);
        self::assertSame(60000, self::cents($lines['314']['credit']), '314 D = zbytek zálohy po čerpání převodu.');
        self::assertSame(12600, self::cents($lines['343.100']['credit']), '343 D = vrácení jen podílu daně DDKP.');
        $this->assertBalanced($entry);
        $import = $this->importEntry($taken, 400.00);
        self::assertSame(0, self::cents($this->accountSums([$payEntry, $ddkpEntry, $import, $entry])['314'] ?? 0),
            '314 zálohy po převzatém i novém čerpání na nule.');

        $more = $this->purchase('PF-IMP-2', $vendor, 'invoice', null, '2099-04-15', [[100.00, 21.00]]);
        self::assertNull($this->candidate($more, $advance), 'Vyčerpaná záloha se nenabízí.');
    }

    /** Záloha bez DDKP, kterou saldokonto čerpalo 300 z 800: zbývá 500 a nová faktura čerpá jen do své výše. */
    public function testAdvanceWithoutDdkpCountsSaldoDraws(): void
    {
        $vendor = $this->client('Dodavatel SALDO');
        $advance = $this->purchase('ZAL-SAL', $vendor, 'advance', null, '2099-01-05', [[800.00, 0.00]]);
        $payEntry = $this->payAdvance($advance, 800.00, '2099-01-05');
        $taken = $this->purchase('PF-SAL-0', $vendor, 'invoice', null, '2099-02-10', [[300.00, 0.00]]);
        $this->ledgerDraw($taken, $advance, 300.00, 'saldo');

        $final = $this->purchase('PF-SAL-1', $vendor, 'invoice', null, '2099-03-15', [[400.00, 84.00]]);
        $offered = $this->candidate($final, $advance);
        self::assertNotNull($offered);
        self::assertSame(50000, self::cents($offered['remaining']));
        self::assertSame('header', $offered['deduction_mode']);
        self::assertSame(200, $this->link($final, $advance)['status']);
        self::assertSame(48400, self::cents($this->piRow($final)['advance_paid_amount']), 'Faktura čerpá zbytek zálohy do své výše.');
        self::assertSame(1600, self::cents((new PurchaseAdvanceDraw($this->db))->balance(
            $this->supplierId, $this->container->get(PurchaseInvoiceRepository::class)->find($advance, $this->supplierId),
        )['remaining']));

        $entry = $this->postFinal($final, '2099-03-15');
        $lines = $this->linesByAccountCode($entry);
        self::assertSame(48400, self::cents($lines['314']['credit']));
        $this->assertBalanced($entry);
        self::assertSame(1600, self::cents($this->accountSums([$payEntry, $this->importEntry($taken, 300.00), $entry])['314'] ?? 0));
    }

    /**
     * Záloha uhrazená před začátkem účetnictví v MyÚčtu bez DDKP v systému (DDKP i odpočet
     * DPH proběhly v předchozím programu): odečte se řádkem s DPH, po částech i vedle
     * čerpání převodu. Bez řádku se faktura nezaúčtuje, protože by daň zálohy uplatnila podruhé.
     */
    public function testAdvancePaidBeforeAccountingStartIsDeductedWithVat(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_starts_on = '2099-01-01' WHERE id = ?")->execute([$this->supplierId]);
        $vendor = $this->client('Dodavatel PRED-STARTEM');
        $advance = $this->takenOverAdvance('ZAL-2098', $vendor, [[1000.00, 210.00]]);
        $taken = $this->purchase('PF-PS-0', $vendor, 'invoice', null, '2099-01-20', [[500.00, 105.00]]);
        $this->ledgerDraw($taken, $advance, 400.00, 'import');

        $deduction = new PurchaseAdvanceDeduction($this->db);
        self::assertTrue($deduction->isOpeningAdvance($this->supplierId, $advance));
        self::assertSame('before_accounting_start', $deduction->openingAdvanceReason($this->supplierId, $advance));
        self::assertTrue($deduction->requiresDeductionLine($this->supplierId, $advance));

        $nonPayerVendor = $this->client('Neplátce PRED-STARTEM');
        $pdo->prepare('UPDATE clients SET is_vat_payer = 0 WHERE id = ?')->execute([$nonPayerVendor]);
        $fromNonPayer = $this->takenOverAdvance('ZAL-2098-N', $nonPayerVendor, [[1000.00, 0.00]]);
        self::assertFalse($deduction->isOpeningAdvance($this->supplierId, $fromNonPayer), 'Od neplátce DDKP nevznikl.');
        $paidHere = $this->takenOverAdvance('ZAL-2098-B', $vendor, [[1000.00, 210.00]]);
        $this->payAdvance($paidHere, 1210.00, '2099-01-05');
        self::assertFalse($deduction->isOpeningAdvance($this->supplierId, $paidHere), 'Záloha uhrazená v MyÚčtu má mít DDKP v MyÚčtu.');

        // Převzatá konečná faktura s vazbou hlavičkou: odpočet proběhl v předchozím programu
        // (řádky bez vazby na zálohu), kontrola dvojího odpočtu ji nehlásí.
        $takenAdvance = $this->takenOverAdvance('ZAL-2098-T', $vendor, [[500.00, 105.00]]);
        $takenFinal = $this->purchase('PF-PS-T', $vendor, 'invoice', null, '2099-01-25', [[600.00, 126.00], [-500.00, -105.00]]);
        $pdo->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ?, status = ? WHERE id = ?')->execute([$takenAdvance, 'booked', $takenFinal]);
        self::assertTrue($deduction->finalMissingDeduction($this->supplierId, $takenFinal), 'Bez mapy převodu by šlo o dvojí odpočet.');
        $pdo->prepare("INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, 'purchase_invoice', ?, ?)")
            ->execute([$this->supplierId, 'received|PF-PS-T|2099-01-25', $takenFinal]);
        self::assertFalse($deduction->finalMissingDeduction($this->supplierId, $takenFinal), 'Převzatou fakturu kontrola nehlásí.');

        $final = $this->purchase('PF-PS-1', $vendor, 'invoice', null, '2099-03-15', [[2000.00, 420.00]]);
        $offered = $this->candidate($final, $advance);
        self::assertNotNull($offered);
        self::assertSame('opening', $offered['deduction_mode']);
        self::assertSame('before_accounting_start', $offered['opening_reason']);
        self::assertSame(72600, self::cents($offered['remaining']));
        self::assertSame(200, $this->link($final, $advance)['status']);
        self::assertTrue($deduction->finalMissingDeduction($this->supplierId, $final), 'Bez odpočtu s DPH hrozí dvojí odpočet daně.');
        $this->assertPostingRejected($final, 'počátečních stavech');

        $response = $this->deductionLines(['advance_id' => $advance, 'final_id' => $final]);
        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['opening_balance']);
        self::assertSame('before_accounting_start', $response['body']['opening_reason']);
        self::assertSame(121000, self::cents($response['body']['total']));
        self::assertSame(48400, self::cents($response['body']['drawn']));
        self::assertSame(72600, self::cents($response['body']['remaining']));
        $lines = $response['body']['lines'];
        self::assertSame([-60000, -12600], [self::cents($lines[0]['base']), self::cents($lines[0]['vat'])]);
        self::assertTrue($lines[0]['opening_balance']);
        $this->deduct($final, $advance, $lines);
        self::assertFalse($deduction->finalMissingDeduction($this->supplierId, $final));

        $entry = $this->postFinal($final, '2099-03-15');
        $byAcc = $this->linesByAccountCode($entry);
        self::assertSame(12600, self::cents($byAcc['343.100']['credit']), 'Daň zálohy uplatněná v předchozím programu se vrací.');
        self::assertSame(60000, self::cents($byAcc['314']['credit']), '314 D = zbytek základu zálohy po čerpání převodu.');
        $this->assertBalanced($entry);
        self::assertSame(29400, self::cents($this->ledgerVat($final, '2099-03-01', '2099-03-31')),
            'Evidence DPH: daň plnění 420 minus vrácená daň zálohy 126.');
    }

    /**
     * Nabídka k odečtení: samostatný DDKP (nákup kartou) ano, opravný záporný DDKP ne a DDKP,
     * ke kterému má dodavatel zálohovou fakturu na stejnou částku bez DDKP, taky ne (patří k ní).
     */
    public function testCandidatesSkipNegativeAndAdvanceOwnedTaxDocuments(): void
    {
        $vendor = $this->client('Dodavatel NABIDKA');
        $card = $this->purchase('DDKP-KARTA', $vendor, 'tax_document', null, '2099-02-01', [[818.19, 171.82]]);
        $negative = $this->purchase('DDKP-OPRAVA', $vendor, 'tax_document', null, '2099-02-02', [[-100.00, -21.00]]);
        $advance = $this->purchase('ZAL-NAB', $vendor, 'advance', null, '2099-02-03', [[605.00, 0.00]]);
        $orphan = $this->purchase('DDKP-ZAL-NAB', $vendor, 'tax_document', null, '2099-02-05', [[500.00, 105.00]]);
        $final = $this->purchase('PF-NAB', $vendor, 'invoice', null, '2099-03-15', [[1000.00, 210.00]]);

        $ids = array_column($this->container->get(PurchaseInvoiceRepository::class)->advanceCandidates($final, $this->supplierId), null, 'id');
        self::assertArrayHasKey($card, $ids, 'Nákup kartou: samostatný DDKP je jediná záloha.');
        self::assertSame('tax_document', $ids[$card]['document_kind']);
        self::assertSame('tax_document', $ids[$card]['deduction_mode']);
        self::assertArrayNotHasKey($negative, $ids, 'Opravný (záporný) DDKP se k odečtení nenabízí.');
        self::assertArrayHasKey($advance, $ids);
        self::assertSame('header', $ids[$advance]['deduction_mode']);
        self::assertArrayNotHasKey($orphan, $ids, 'DDKP zálohové faktury se odečítá přes ni, ne zvlášť.');
    }

    /**
     * Vyúčtování s přeplatkem: faktura 605 odečítá části dvou záloh s DDKP (484 + 484). Bez
     * výslovné volby se druhý odpočet nad částku faktury odmítne, s ní projde: k úhradě
     * −363 (pohledávka za dodavatelem na 321), zápis vyrovnaný, DPH snížená o vrácenou daň
     * záloh. Vrácený přeplatek se spáruje s fakturou a 321 skončí na nule.
     */
    public function testOverpaymentSettlementAllowsPartialDrawsAboveTheInvoice(): void
    {
        $vendor = $this->client('Dodavatel PREPLATEK');
        [$a1, $p1, $d1] = $this->paidAdvanceWithDdkp('ZAL-PP1', $vendor);
        [$a2, $p2, $d2] = $this->paidAdvanceWithDdkp('ZAL-PP2', $vendor);
        $final = $this->purchase('PF-PP', $vendor, 'invoice', null, '2099-12-15', [[500.00, 105.00]]);
        self::assertSame(200, $this->link($final, $a1)['status']);
        $appended = $this->link($final, $a2, true);
        self::assertSame(200, $appended['status'], json_encode($appended['body'], JSON_UNESCAPED_UNICODE) ?: '');

        $deduction = new PurchaseAdvanceDeduction($this->db);
        $this->deduct($final, $a1, $deduction->drawdown($this->supplierId, $a1, $final, 484.00)['lines']);
        try {
            $deduction->drawdown($this->supplierId, $a2, $final, 484.00);
            self::fail('Bez volby vyúčtování s přeplatkem odpočet nad částku faktury neprojde.');
        } catch (PurchaseAdvanceLinkException $e) {
            self::assertSame('advance_exceeds_invoice', $e->errorCode);
            self::assertStringContainsString('vyúčtování s přeplatkem', $e->getMessage());
        }
        self::assertSame(200, $this->deductionLines(['advance_id' => $a2, 'final_id' => $final, 'amount' => '484', 'overpayment' => '1'])['status'],
            'Editor s volbou přeplatku dostane řádky.');

        $this->container->get(PurchaseInvoiceRepository::class)->setAdvanceOverpayment($final, $this->supplierId, true);
        $this->deduct($final, $a2, $deduction->drawdown($this->supplierId, $a2, $final, 484.00)['lines']);
        $row = $this->piRow($final);
        self::assertSame(-36300, self::cents($row['total_with_vat']));
        self::assertSame(-36300, self::cents($row['amount_to_pay']), 'K úhradě záporná částka = přeplatek, který dodavatel vrací.');

        $entry = $this->postFinal($final, '2099-12-15');
        $byAcc = $this->linesByAccountCode($entry);
        self::assertSame([40000, 40000], $this->pairCredits($entry, '314'), '314 D = základ odpočtu každé zálohy.');
        self::assertSame(16800, self::cents($byAcc['343.100']['credit']), '343 D = vrácená daň obou DDKP v podílu odpočtu.');
        $this->assertBalanced($entry);
        self::assertSame(36300, self::cents($this->accountSums([$entry])['321'] ?? 0), '321 MD 363 = pohledávka za dodavatelem.');
        self::assertSame(-6300, self::cents($this->ledgerVat($final, '2099-12-01', '2099-12-31')), 'Evidence DPH: 105 − 168.');
        $kh = new \SimpleXMLElement($this->container->get(KontrolniHlaseniBuilder::class)->build($this->supplierId, self::YEAR, 12)['xml']);
        self::assertSame('-300.00', (string) $kh->DPHKH1->VetaB3['zakl_dane1'], 'KH B.3: základ plnění po odpočtu záloh.');
        self::assertSame('-63.00', (string) $kh->DPHKH1->VetaB3['dan1']);

        // Vrácený přeplatek: příchozí platba od dodavatele spárovaná s fakturou.
        $tx = $this->transaction($this->statement(), 363.00, ['match_status' => 'manual', 'posted_at' => '2099-12-20']);
        $this->paymentMatch($tx, $final, 363.00);
        $res = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $res['action'], 'Vrácený přeplatek se zaúčtuje: ' . ($res['reason'] ?? ''));
        $refund = (int) $this->db->pdo()->query(
            "SELECT id FROM journal_entries WHERE supplier_id={$this->supplierId} AND source_type='bank' AND source_id={$tx} AND reversed_by IS NULL"
        )->fetchColumn();
        self::assertSame(0, self::cents($this->accountSums([$entry, $refund])['321'] ?? 0), 'Vrácený přeplatek vyrovná 321 faktury.');
        // Peněžní deník (daňová evidence): vratka přeplatku je záporný výdaj ve složení faktury
        // (základ 300 z 363, zbytek DPH), stejně jako vratka přijatého dobropisu.
        self::assertSame(30000, self::cents($this->container->get(\MyInvoice\Service\TaxEvidence\TaxExpenseAllocationCalculator::class)
            ->forPurchaseInvoice($this->supplierId, $final, 363.00, true, self::YEAR, 80000.0)));
        self::assertSame(0, self::cents($this->accountSums([$p1, $d1, $p2, $d2, $entry])['314'] ?? 0) - self::cents(2 * 600.00),
            'Na 314 obou záloh zůstal jen nečerpaný základ (2 × 600).');
    }

    // ── fixtury ──────────────────────────────────────────────────────────────

    /**
     * Záloha 1 210 zaplacená v lednu, DDKP 1 000 + 210 v lednu, obojí zaúčtované.
     *
     * @return array{0:int, 1:int, 2:int} záloha, zápis úhrady, zápis DDKP
     */
    private function paidAdvanceWithDdkp(string $number, int $vendor): array
    {
        $advance = $this->purchase($number, $vendor, 'advance', null, '2099-01-05', [[1210.00, 0.00]]);
        $payEntry = $this->payAdvance($advance, 1210.00, '2099-01-05');
        $ddkp = $this->purchase('DDKP-' . $number, $vendor, 'tax_document', $advance, '2099-01-10', [[1000.00, 210.00]]);
        $ddkpEntry = $this->posting->postDocument(
            $this->supplierId, 'purchase_invoice', $ddkp,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $ddkp),
            ['entry_date' => '2099-01-10'],
        );
        return [$advance, $payEntry, $ddkpEntry];
    }

    /**
     * Zálohový list převzatý z předchozího programu: uhrazený v listopadu 2098 (před
     * začátkem účetnictví), v MyÚčtu bez úhrady a bez DDKP.
     *
     * @param list<array{0:float, 1:float}> $items
     */
    private function takenOverAdvance(string $number, int $vendor, array $items): int
    {
        $advance = $this->purchase($number, $vendor, 'advance', null, '2098-11-05', $items);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = '2098-11-05' WHERE id = ?")->execute([$advance]);
        return $advance;
    }

    /** Čerpání zálohy převzatou konečnou fakturou (převod nebo saldokonto): korunová částka na 314. */
    private function ledgerDraw(int $finalId, int $advanceId, float $amount, string $source): void
    {
        $this->db->pdo()->prepare(
            "UPDATE purchase_invoices SET status = 'booked' WHERE id = ?"
        )->execute([$finalId]);
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source, created_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, $finalId, $advanceId, $amount, $source, $this->userId]);
    }

    /** Zápis převzaté faktury, kterým čerpala zálohu: 321 MD / 314 D. */
    private function importEntry(int $finalId, float $amount): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        return $this->journal->insert([
            'supplier_id' => $this->supplierId,
            'period_id'   => $this->periodId,
            'entry_date'  => self::YEAR . '-02-10',
            'document_no' => 'PREVOD-' . $finalId,
            'description' => 'Čerpání zálohy převzatou fakturou',
            'source_type' => 'manual',
            'source_id'   => null,
            'posted_at'   => date('Y-m-d H:i:s'),
            'posted_by'   => $this->userId,
        ], [
            ['account_id' => $map['321']['id'], 'side' => 'debit', 'amount' => $amount],
            ['account_id' => $map['314']['id'], 'side' => 'credit', 'amount' => $amount],
        ]);
    }

    /** @return array<string,mixed>|null kandidát `$advance` pro konečnou fakturu `$final` */
    private function candidate(int $final, int $advance): ?array
    {
        foreach ($this->container->get(PurchaseInvoiceRepository::class)->advanceCandidates($final, $this->supplierId) as $c) {
            if ($c['id'] === $advance) {
                return $c;
            }
        }
        return null;
    }

    /** @param list<array<string,mixed>> $lines */
    private function deduct(int $finalId, int $advance, array $lines): void
    {
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            $this->db->pdo()->prepare(
                "INSERT INTO purchase_invoice_items
                    (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                     vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, advance_purchase_invoice_id)
                 VALUES (?, 'Odpočet zálohy', 1, 'ks', ?, ?, 21.00, ?, ?, ?, 9, ?)"
            )->execute([$finalId, $line['base'], $this->vatRateId, $line['base'], $line['vat'], round((float) $line['base'] + (float) $line['vat'], 2), $advance]);
        }
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices f
                SET f.total_without_vat = (SELECT SUM(total_without_vat) FROM purchase_invoice_items WHERE purchase_invoice_id = f.id),
                    f.total_vat = (SELECT SUM(total_vat) FROM purchase_invoice_items WHERE purchase_invoice_id = f.id),
                    f.total_with_vat = (SELECT SUM(total_with_vat) FROM purchase_invoice_items WHERE purchase_invoice_id = f.id)
              WHERE f.id = ?'
        )->execute([$finalId]);
        (new PurchaseAdvanceDeduction($this->db))->clearHeaderAdvanceWhenDeducted($this->supplierId, $finalId);
        (new PurchaseAdvanceLinks($this->db))->sync($this->supplierId, $finalId);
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
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, parent_purchase_invoice_id,
                 vat_deduction, issue_date, tax_date, due_date, received_at, currency_id, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, "{}", ?, ?, "full", ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, "received", ?, ?)'
        )->execute([$this->supplierId, $vendorId, $number, $kind, $parentId, $date, $date, $date, $date,
            $this->currencyId, round($base, 2), round($vat, 2), round($base + $vat, 2), $kind === 'advance' ? null : '40', $this->userId]);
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
            $this->supplierId, 'purchase_invoice', $finalId,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $finalId),
            ['entry_date' => $date],
        );
    }

    private function assertPostingRejected(int $finalId, string $message): void
    {
        try {
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $finalId);
            self::fail('Faktura bez odpočtu zálohy s uplatněnou daní se nesmí zaúčtovat.');
        } catch (PostingException $e) {
            self::assertSame('advance_settlement_ambiguous', $e->errorCode);
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function link(int $finalId, int $advanceId, bool $append = false): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/purchase-invoices/' . $finalId . '/link-advance')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['advance_id' => $advanceId] + ($append ? ['append' => true] : []));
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
        $body = (array) json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => (array) ($body['data'] ?? $body)];
    }

    /** @return array<string,mixed> */
    private function piRow(int $id): array
    {
        return $this->db->pdo()->query('SELECT * FROM purchase_invoices WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
    }

    /** Σ daně faktury v evidenci DPH za období (Kč). */
    private function ledgerVat(int $finalId, string $from, string $to): float
    {
        $sum = 0.0;
        foreach ($this->container->get(VatLedgerService::class)->rows($this->supplierId, $from, $to) as $row) {
            if ($row['source'] === 'purchase' && $row['invoice_id'] === $finalId) {
                $sum += (float) $row['vat_czk'];
            }
        }
        return round($sum, 2);
    }

    /** @return list<int> kreditní řádky účtu v zápisu (haléře) */
    private function pairCredits(int $entryId, string $account): array
    {
        $out = [];
        foreach ($this->journal->find($entryId, $this->supplierId)['lines'] as $l) {
            if ($this->accountCode((int) $l['account_id']) === $account && $l['side'] === 'credit') {
                $out[] = self::cents($l['amount']);
            }
        }
        sort($out);
        return $out;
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
                    continue;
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
