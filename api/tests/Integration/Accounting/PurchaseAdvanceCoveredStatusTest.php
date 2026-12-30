<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\AdvanceSettlementSync;
use MyInvoice\Service\Accounting\InvoiceSettlementService;
use MyInvoice\Service\Accounting\OffsetService;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Service\Invoice\PaidWithoutPaymentRepair;
use MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus;
use MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\PurchaseInvoice\TakenOverAdvanceRepair;
use MyInvoice\Service\PurchaseInvoice\TakenOverPurchaseAdvance;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Stav dvojice záloha → konečná přijatá faktura po změně úhrady zálohy.
 *
 * Průběh z praxe (syntetická data): záloha ručně „uhrazená" 23. 6., skutečná platba
 * bankou 24. 6. spárovaná nejdřív na konečnou fakturu, pak odpárovaná a spárovaná na
 * zálohu. Konečná faktura krytá zálohou CELÁ (k úhradě 0) zůstala `received` se
 * splatností a záloha si nechala ruční datum úhrady místo data platby.
 */
#[Group('integration')]
final class PurchaseAdvanceCoveredStatusTest extends BankPostingTestCase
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

    /** Odpárování z konečné faktury a spárování na zálohu → faktura uhrazená k datu platby. */
    public function testRematchFromFinalToAdvanceMarksFinalPaidAtPaymentDate(): void
    {
        $vendor  = $this->client('Dodavatel přepárování zálohy');
        $advance = $this->purchaseInvoice('ZPF-STAV-1', $vendor, 1210.00, 'advance');
        $this->markPaid($advance, self::YEAR . '-06-23');
        $final = $this->finalPurchase('PF-STAV-1', $vendor, $advance);

        // Stav z doby před strážcem AdvanceFinalMatchGuard: platba zálohy spárovaná na fakturu.
        $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24', 'match_status' => 'manual']);
        $this->paymentMatch($tx, $final, 1210.00);
        $this->markPaid($final, self::YEAR . '-06-24');

        $this->unmatch($tx);
        $this->match($tx, $advance);

        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($advance), 'Datum úhrady zálohy = datum platby, ne ruční 23. 6.');
        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($final), 'Faktura krytá zaplacenou zálohou je uhrazená k datu platby.');
    }

    /** Odpárování platby ze zálohy → konečná faktura se vrací mezi neuhrazené. */
    public function testUnmatchFromAdvanceReturnsFinalToReceived(): void
    {
        $vendor  = $this->client('Dodavatel odpárování zálohy');
        $advance = $this->purchaseInvoice('ZPF-STAV-2', $vendor, 1210.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-2', $vendor, $advance);
        $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);

        $this->match($tx, $advance);
        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($final), 'Spárovaná záloha kryje fakturu.');

        $this->unmatch($tx);
        self::assertNotSame('paid', $this->state($advance)[0], 'Záloha bez platby není uhrazená.');
        self::assertSame(['received', null], $this->state($final), 'Bez úhrady zálohy je faktura zase k úhradě.');
    }

    /** Záloha ručně „uhrazená" 23. 6. + platba 24. 6. → datum úhrady 24. 6. */
    public function testManuallyPaidAdvanceTakesDateOfMatchedPayment(): void
    {
        $vendor  = $this->client('Dodavatel ruční úhrada');
        $advance = $this->purchaseInvoice('ZPF-STAV-3', $vendor, 1210.00, 'advance');
        $this->markPaid($advance, self::YEAR . '-06-23');
        $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);

        $this->match($tx, $advance);

        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($advance));
    }

    /** Běžná ručně uhrazená faktura: spárování ani odpárování nemění stav ani ruční datum. */
    public function testRegularManuallyPaidInvoiceKeepsManualDateThroughMatchAndUnmatch(): void
    {
        $vendor  = $this->client('Dodavatel běžná faktura');
        $invoice = $this->purchaseInvoice('PF-STAV-7', $vendor, 1210.00);
        $this->markPaid($invoice, self::YEAR . '-06-23');
        $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);

        $this->match($tx, $invoice);
        self::assertSame(['paid', self::YEAR . '-06-23'], $this->state($invoice), 'Ruční datum úhrady zůstává.');

        $this->unmatch($tx);
        self::assertSame(['paid', self::YEAR . '-06-23'], $this->state($invoice), 'Odpárování ruční úhradu nevrací.');
    }

    /** Pokladní úhrada zálohy a její storno (zrcadlo bankovní větve). */
    public function testCashPaymentOfAdvanceAndReversalDriveFinalStatus(): void
    {
        $register = $this->container->get(CashRegisterService::class)->create(
            $this->supplierId,
            ['name' => 'Pokladna stav zálohy', 'account_code' => '211', 'is_default' => false],
        );
        $vendor  = $this->client('Dodavatel záloha hotově stav');
        $advance = $this->purchaseInvoice('ZPF-STAV-4', $vendor, 1210.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-4', $vendor, $advance);

        $cash = $this->container->get(CashDocumentService::class);
        $doc = $cash->create($this->supplierId, [
            'register_id' => $register, 'issue_date' => self::YEAR . '-06-24', 'description' => 'Úhrada zálohy',
            'purpose' => 'purchase_payment', 'doc_type' => 'out', 'total_amount' => 1210.00,
            'purchase_invoice_id' => $advance, 'post' => true,
        ], $this->userId);
        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($final));

        $cash->reverse($this->supplierId, (int) $doc['id'], ['reason' => 'Chybná úhrada'], $this->userId);
        self::assertSame(['received', null], $this->state($final));
    }

    /** Záloha krytá zápočtem dobropisu: datum úhrady = datum zápočtu, i na konečné faktuře. */
    public function testAdvanceCoveredByCreditNoteOffsetTakesOffsetDate(): void
    {
        $vendor  = $this->client('Dodavatel zápočet dobropisu');
        $advance = $this->purchaseInvoice('ZPF-STAV-8', $vendor, 1210.00, 'advance');
        $this->markPaid($advance, self::YEAR . '-06-23');
        $final  = $this->finalPurchase('PF-STAV-8', $vendor, $advance);
        $credit = $this->purchaseInvoice('DPF-STAV-8', $vendor, -1210.00, 'credit_note');
        $this->db->pdo()->prepare("INSERT INTO credit_note_offsets
            (supplier_id, doc_type, invoice_id, credit_note_id, amount, offset_on, created_by)
            VALUES (?, 'purchase_invoice', ?, ?, 1210.00, ?, ?)")
            ->execute([$this->supplierId, $advance, $credit, self::YEAR . '-06-25', $this->userId]);

        $status = $this->container->get(AdvanceCoveredPaidStatus::class);
        self::assertSame(self::YEAR . '-06-25', $status->lastPaymentDate($this->supplierId, $advance));
        $status->afterPaymentsChanged($this->supplierId, [$advance]);

        self::assertSame(['paid', self::YEAR . '-06-25'], $this->state($advance));
        self::assertSame(['paid', self::YEAR . '-06-25'], $this->state($final));
    }

    /** Faktura s doplatkem nad zálohu se zálohou samotnou neuzavírá. */
    public function testFinalWithRemainderIsNotClosedByAdvance(): void
    {
        $vendor  = $this->client('Dodavatel doplatek');
        $advance = $this->purchaseInvoice('ZPF-STAV-5', $vendor, 1000.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-5', $vendor, $advance, 1000.00);
        $tx = $this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-24']);

        $this->match($tx, $advance);

        self::assertSame(['received', null], $this->state($final), 'Zbývá doplatit 210 Kč.');
    }

    /**
     * Issue #313: faktura propojená se zálohou dřív, než se záloha spárovala s platbou,
     * odečítala nulovou zálohu a chtěla doplatit i ji. Spárování zálohy ji doplní.
     */
    public function testAdvancePaidAfterLinkingIsDeductedFromFinal(): void
    {
        $vendor  = $this->client('Dodavatel záloha po propojení');
        $advance = $this->purchaseInvoice('ZPF-STAV-9', $vendor, 1210.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-9', $vendor, $advance, 0.00);
        self::assertSame(1210.0, $this->amountToPay($final), 'Neuhrazená záloha se při propojení neodečte.');

        $this->match($this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']), $advance);

        self::assertSame(0.0, $this->amountToPay($final), 'Spárovaná záloha se odečte.');
        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($final), 'Faktura krytá zálohou je uhrazená.');
    }

    public function testPartlyCoveredFinalKeepsRemainderAfterAdvanceIsPaid(): void
    {
        $vendor  = $this->client('Dodavatel záloha s doplatkem po propojení');
        $advance = $this->purchaseInvoice('ZPF-STAV-10', $vendor, 1000.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-10', $vendor, $advance, 0.00);

        $this->match($this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-24']), $advance);

        self::assertSame(210.0, $this->amountToPay($final), 'Zbývá doplatit jen rozdíl nad zálohu.');
        self::assertSame(['received', null], $this->state($final));
    }

    public function testRemainingAmountChangesWhenLinkedPartlyPaidAdvanceIsPaidInFull(): void
    {
        $vendor = $this->client('Dodavatel zálohy ve dvou platbách');
        $advance = $this->purchaseInvoice('ZPF-PARTIAL', $vendor, 1210.00, 'advance');
        $final = $this->finalPurchase('PF-PARTIAL', $vendor, null, 0.0);
        $statement = $this->statement();
        $this->match($this->transaction($statement, -400.00, ['posted_at' => self::YEAR . '-06-24']), $advance);
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $repo->linkAdvance($final, $advance, $this->supplierId);
        self::assertSame(810.0, $this->amountToPay($final));

        $this->match($this->transaction($statement, -810.00, ['posted_at' => self::YEAR . '-06-25']), $advance);

        self::assertSame(0.0, $this->amountToPay($final));
        self::assertSame(['paid', self::YEAR . '-06-25'], $this->state($final));
        $draw = new PurchaseAdvanceDraw($this->db);
        self::assertSame(0.0, $draw->balance($this->supplierId, $repo->find($advance, $this->supplierId))['remaining']);
    }

    public static function restoredInvoiceStatuses(): iterable
    {
        yield 'běžná přijatá faktura' => ['received'];
        yield 'koncept v řízeném schvalování' => ['draft'];
    }

    #[DataProvider('restoredInvoiceStatuses')]
    public function testRestoredInvoiceReceivesOnlyUnspentPartOfLinkedAdvance(string $restoredStatus): void
    {
        $vendor = $this->client('Dodavatel zálohy použité po stornu');
        $advance = $this->purchaseInvoice('ZPF-RESTORE', $vendor, 1210.00, 'advance');
        $first = $this->finalPurchase('PF-RESTORE-A', $vendor, $advance);
        $second = $this->finalPurchase('PF-RESTORE-B', $vendor, null, 0.0);
        if ($restoredStatus === 'draft') {
            $this->db->pdo()->prepare('INSERT INTO purchase_approval_workflow_settings
                (supplier_id, revision, configuration) VALUES (?, 1, ?)
                ON DUPLICATE KEY UPDATE configuration = VALUES(configuration)')
                ->execute([$this->supplierId, '{"managed":true}']);
            self::assertTrue($this->container->get(PurchaseInvoiceRepository::class)->setStatus($first, 'draft', $this->supplierId));
        }
        $this->markPaid($advance, self::YEAR . '-06-24');
        $action = $this->container->get(TransitionPurchaseInvoiceStatusAction::class);
        $cancelled = $this->callAction($action, '__invoke', 'POST', 'admin', ['target' => 'cancelled'], ['id' => (string) $first]);
        self::assertSame(200, $cancelled['status'], json_encode($cancelled['body'], JSON_UNESCAPED_UNICODE));
        (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $second, $advance, $this->userId);
        self::assertSame(0.0, $this->amountToPay($second));

        $restored = $this->callAction($action, '__invoke', 'POST', 'admin', ['target' => 'received'], ['id' => (string) $first]);
        self::assertSame(200, $restored['status'], json_encode($restored['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame([$restoredStatus, null], $this->state($first));
        self::assertSame(1210.0, $this->amountToPay($first));
        self::assertSame(0.0, $this->amountToPay($second));
    }

    public function testTopUpUpdatesLinkedDraftWithoutChangingItsStatus(): void
    {
        $vendor = $this->client('Dodavatel zálohy k rozpracované faktuře');
        $advance = $this->purchaseInvoice('ZPF-DRAFT', $vendor, 1210.0, 'advance');
        $final = $this->finalPurchase('PF-DRAFT', $vendor, null, 0.0);
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        self::assertTrue($repo->setStatus($final, 'draft', $this->supplierId));
        $statement = $this->statement();
        $this->match($this->transaction($statement, -400.0, ['posted_at' => self::YEAR . '-06-24']), $advance);
        $repo->linkAdvance($final, $advance, $this->supplierId);
        self::assertSame(810.0, $this->amountToPay($final));

        $this->match($this->transaction($statement, -810.0, ['posted_at' => self::YEAR . '-06-25']), $advance);

        self::assertSame(0.0, $this->amountToPay($final));
        self::assertSame(['draft', null], $this->state($final));
    }

    public static function headerAdvanceSourceProvider(): iterable
    {
        yield 'Money, doložený odpočet' => ['money_s3', true, 1000.0, 1000.0];
        yield 'Pohoda, doložený odpočet' => ['pohoda', true, 1000.0, 1000.0];
        yield 'Money, částečný odpočet ve dvou zápisech' => ['money_s3', true, 400.0, 400.0, true];
        yield 'Pouze vazba, převod zálohu neodečetl' => ['money_s3', true, 0.0, 0.0];
        yield 'Zaúčtováno nativně, účet 314 bez převodu' => ['pohoda', false, 1000.0, 0.0];
        yield 'Cizí měna s doloženým částečným odpočtem' => ['money_s3', true, 995.0, 995.0, false, 'proof'];
        yield 'Cizí měna bez částek v měně zálohy' => ['money_s3', true, 995.0, 0.0, false, 'none'];
        yield 'Původní převzaté zaúčtování bylo stornováno' => ['pohoda', true, 1000.0, 0.0, false, '', true];
    }

    #[DataProvider('headerAdvanceSourceProvider')]
    public function testSourceDrawOnAdvanceAlreadyLinkedByImport(
        string $program,
        bool $imported,
        float $deducted,
        float $drawn,
        bool $split = false,
        string $foreign = '',
        bool $reversed = false,
    ): void {
        $vendor = $this->client('Dodavatel převzaté zálohy');
        $advance = $this->purchaseInvoice('ZPF-IMPORT-LINK', $vendor, 1000.00, 'advance');
        $final = $this->finalPurchase('PF-IMPORT-LINK', $vendor, $advance, 0.0);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'booked' WHERE id = ? AND supplier_id = ?")
            ->execute([$final, $this->supplierId]);
        if ($foreign !== '') {
            $this->db->pdo()->prepare("UPDATE purchase_invoices SET
                    currency_id = (SELECT id FROM currencies WHERE supplier_id = ? AND code = 'EUR' LIMIT 1), exchange_rate = 25
                  WHERE supplier_id = ? AND id IN (?, ?)")
                ->execute([$this->supplierId, $this->supplierId, $advance, $final]);
        }
        $accounts = $this->accounts->codeToIdMap($this->supplierId);
        $rate = $foreign === '' ? 1.0 : 25.0;
        $lines = [
            ['account_id' => $accounts['518']['id'], 'side' => 'debit', 'amount' => (1210.0 + ($split ? 0.0 : $deducted)) * $rate],
            ['account_id' => $accounts['321']['id'], 'side' => 'credit', 'amount' => 1210.0 * $rate],
        ];
        if (!$split && $deducted > 0) {
            $lines[] = ['account_id' => $accounts['314']['id'], 'side' => 'credit', 'amount' => $deducted * $rate];
        }
        if ($foreign === 'proof') {
            $lines = array_map(static fn (array $line): array =>
                $line + ['currency_code' => 'EUR', 'amount_foreign' => $line['amount'] / $rate, 'fx_rate' => $rate], $lines);
        }
        $header = [
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-20',
            'document_no' => 'PF-IMPORT-LINK', 'description' => 'Předpis přijaté faktury',
            'posted_at' => self::YEAR . '-06-20 12:00:00', 'posted_by' => $this->userId,
        ];
        $entry = $this->journal->insert($header + ['source_type' => 'purchase_invoice', 'source_id' => $final], $lines);
        $entryIds = [$entry];
        if ($split) {
            $entryIds[] = $this->journal->insert($header + ['source_type' => 'manual', 'source_id' => null], [
                ['account_id' => $accounts['518']['id'], 'side' => 'debit', 'amount' => $deducted],
                ['account_id' => $accounts['314']['id'], 'side' => 'credit', 'amount' => $deducted],
            ]);
            (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $final, $entryIds);
        }
        if ($imported) {
            $table = $program === 'money_s3' ? 'money_s3_import_map' : 'pohoda_import_map';
            $column = $program === 'money_s3' ? 'money_key' : 'pohoda_key';
            $insert = $this->db->pdo()->prepare("INSERT INTO {$table} (supplier_id, kind, {$column}, target_id) VALUES (?, 'journal_entry', ?, ?)");
            foreach ($entryIds as $entryId) {
                $insert->execute([$this->supplierId, 'fixture-entry-' . $entryId, $entryId]);
            }
        }
        if ($reversed) {
            $this->posting->reverse($this->supplierId, $entry, ['entry_date' => self::YEAR . '-06-20', 'user_id' => $this->userId]);
        }

        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $balance = (new PurchaseAdvanceDraw($this->db))->balance($this->supplierId, $repo->find($advance, $this->supplierId));
        self::assertSame($drawn, $balance['drawn']);
        self::assertSame(1000.0 - $drawn, $balance['remaining']);
        if ($drawn > 0.0) {
            (new LinkedAdvanceAmount($this->db))->fillFinalsOfAdvance($this->supplierId, $advance);
            self::assertSame(1210.0, $this->amountToPay($final), 'Opakovaný přepočet nesmí odečíst zálohu ještě z doplatku.');
        }
        if ($drawn === 1000.0) {
            $this->expectException(\MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException::class);
            (new PurchaseAdvanceLinks($this->db))->append(
                $this->supplierId, $this->finalPurchase('PF-IMPORT-NEW', $vendor, null, 0.0), $advance, $this->userId,
            );
        }
    }

    #[DataProvider('manualAdvanceValues')]
    public function testEditingLinkedAdvanceAmountDisablesAutomaticRewrite(float $manual): void
    {
        $vendor = $this->client('Dodavatel zálohy s ručně určenou částkou');
        $advance = $this->purchaseInvoice('ZPF-MANUAL-AMOUNT', $vendor, 1210.0, 'advance');
        $final = $this->finalPurchase('PF-MANUAL-AMOUNT', $vendor, null, 0.0);
        $statement = $this->statement();
        $this->match($this->transaction($statement, -400.0, ['posted_at' => self::YEAR . '-06-24']), $advance);
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $repo->linkAdvance($final, $advance, $this->supplierId);
        $payload = $repo->find($final, $this->supplierId);
        $payload['advance_paid_amount'] = $manual;
        self::assertTrue($repo->updateDraft($final, $payload, $this->supplierId));

        $this->match($this->transaction($statement, -810.0, ['posted_at' => self::YEAR . '-06-25']), $advance);

        self::assertSame(1210.0 - $manual, $this->amountToPay($final));
    }

    public static function manualAdvanceValues(): iterable
    {
        yield 'ruční záloha' => [300.0];
        yield 'ručně vynulovaná záloha' => [0.0];
    }

    /** Ručně zadaná záloha na konečné faktuře se spárováním zálohy nepřepisuje. */
    public function testManualAdvanceAmountOnFinalIsKept(): void
    {
        $vendor  = $this->client('Dodavatel ruční záloha na faktuře');
        $advance = $this->purchaseInvoice('ZPF-STAV-11', $vendor, 1210.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-11', $vendor, $advance, 500.00);

        $this->match($this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']), $advance);

        self::assertSame(710.0, $this->amountToPay($final));
    }

    /**
     * Issue #313, existující data: záloha spárovaná dřív, než dopočet při změně úhrady
     * existoval (tady přímý zápis párování bez háčku). Backfill při aktualizaci uhrazenou
     * zálohu doplní, dry-run nic nezapíše a druhý běh nemá co dělat.
     */
    public function testLinkedAdvanceBackfillFillsExistingFinals(): void
    {
        $vendor  = $this->client('Dodavatel backfill zálohy po propojení');
        $advance = $this->purchaseInvoice('ZPF-STAV-12', $vendor, 1000.00, 'advance');
        $final   = $this->finalPurchase('PF-STAV-12', $vendor, $advance, 0.00);
        $tx = $this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-24', 'match_status' => 'manual']);
        $this->paymentMatch($tx, $advance, 1000.00);
        $this->markPaid($advance, self::YEAR . '-06-24');

        $backfill = new \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount($this->db);
        $dry = array_values(array_filter($backfill->backfill($this->supplierId, false), static fn (array $r): bool => $r['final_id'] === $final));
        self::assertSame([['supplier_id' => $this->supplierId, 'final_id' => $final, 'advance_id' => $advance, 'amount' => 1000.0]], $dry);
        self::assertSame(1210.0, $this->amountToPay($final), 'Dry-run nic nezapíše.');

        $backfill->backfill($this->supplierId, true);
        self::assertSame(210.0, $this->amountToPay($final), 'Odečte se uhrazená záloha, zbývá doplatek.');
        self::assertSame([], array_values(array_filter($backfill->backfill($this->supplierId, false), static fn (array $r): bool => $r['final_id'] === $final)));
    }

    /** @return iterable<string,array{0:string}> */
    public static function advanceAccounts(): iterable
    {
        foreach (['314', '051', '052', '053', '151', '152', '153'] as $account) {
            yield $account => [$account];
        }
    }

    /** Zdroj odečte zálohu na kterémkoli účtu poskytnutých záloh, i na majetek a zásoby. */
    #[DataProvider('advanceAccounts')]
    public function testSourceDeductionIsReadFromEveryAdvanceAccount(string $account): void
    {
        [$advance, $final] = $this->takenOverPair('U' . $account);
        $this->entry($final, [['518', 'debit', 2210.0], ['321', 'credit', 1210.0], [$account, 'credit', 1000.0]]);
        $this->match($this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']), $advance);
        self::assertSame([1210.0, 1000.0], [$this->amountToPay($final), $this->balance($advance)['drawn']]);
    }

    /**
     * Zápis převzaté faktury za 1 210 a co po úhradě zálohy zbývá doplatit a kolik zálohy je čerpáno.
     *
     * @return iterable<string,array{0:list<array{0:string,1:string,2:float}>, 1:float, 2:float}>
     */
    public static function sourceInvoices(): iterable
    {
        yield 'samotný doplatek' => [[['518', 'debit', 2210.0], ['321', 'credit', 1210.0], ['314', 'credit', 1000.0]], 1210.0, 1000.0];
        yield 'samotný doplatek na časovém rozlišení' => [[['381', 'debit', 2210.0], ['321', 'credit', 1210.0], ['314', 'credit', 1000.0]], 1210.0, 1000.0];
        yield 'plná cena' => [[['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', 1000.0], ['314', 'credit', 1000.0]], 210.0, 1000.0];
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    #[DataProvider('sourceInvoices')]
    public function testPaymentOfAdvanceOfTakenOverInvoice(array $lines, float $toPay, float $drawn): void
    {
        foreach (['banka', 'pokladna'] as $channel) {
            [$advance, $final] = $this->takenOverPair('P' . $channel, 1000.0);
            $this->entry($final, $lines);
            if ($channel === 'banka') {
                $tx = $this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-24']);
                $this->match($tx, $advance);
            } else {
                $cash = $this->payInCash($advance, 1000.0);
            }
            self::assertSame(['paid', $toPay, 'received', $drawn], [$this->state($advance)[0], $this->amountToPay($final), $this->state($final)[0], $this->balance($advance)['drawn']], $channel);
            $channel === 'banka' ? $this->unmatch($tx) : $this->container->get(CashDocumentService::class)->reverse($this->supplierId, $cash, ['reason' => 'Chybná úhrada'], $this->userId);
            self::assertSame(1210.0, $this->amountToPay($final), 'Zrušená úhrada: ' . $channel);
        }
    }

    /** Fakturu krytou celou zálohou vrátí zrušení úhrady mezi neuhrazené z banky i pokladny. */
    public function testCancelledAdvancePaymentReopensFullyCoveredTakenOverInvoice(): void
    {
        foreach (['banka', 'pokladna'] as $channel) {
            [$advance, $final] = $this->takenOverPair('K' . $channel);
            $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', 1210.0], ['314', 'credit', 1210.0]]);
            if ($channel === 'banka') {
                $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);
                $this->match($tx, $advance);
            } else {
                $cash = $this->payInCash($advance, 1210.0);
            }
            self::assertSame([['paid', self::YEAR . '-06-24'], 0.0], [$this->state($final), $this->amountToPay($final)], $channel);
            $channel === 'banka' ? $this->unmatch($tx) : $this->container->get(CashDocumentService::class)->reverse($this->supplierId, $cash, ['reason' => 'Chybná úhrada'], $this->userId);
            self::assertSame([['booked', null], 1210.0], [$this->state($final), $this->amountToPay($final)], $channel);
        }
    }

    /** Záloha uhrazená už ve zdroji: odpočet z plné ceny je čerpání, i když hlavička faktury zálohu nenese. */
    public function testFullPriceSourceDeductionCountsAsDrawn(): void
    {
        [$advance, $final] = $this->takenOverPair('ZD');
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 410.0], ['314', 'credit', 800.0]]);
        $this->markPaid($advance, self::YEAR . '-06-24');
        self::assertSame([800.0, 410.0], [$this->balance($advance)['drawn'], $this->balance($advance)['remaining']]);
    }

    /** Odpočet ze zápisu omezil částku propojení; po stornu zápisu ji odpojení přesto vrátí celou. */
    public function testUnlinkAfterReversalClearsAmountLimitedBySource(): void
    {
        [$advance, $final] = $this->takenOverPair('OD');
        $entry = $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 410.0], ['314', 'credit', 800.0]]);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $repo->linkAdvance($final, $advance, $this->supplierId);
        self::assertSame(410.0, $this->amountToPay($final));
        $this->posting->reverse($this->supplierId, $entry, ['entry_date' => self::YEAR . '-06-20', 'user_id' => $this->userId]);
        $repo->unlinkAdvance($final, $this->supplierId);
        self::assertSame(1210.0, $this->amountToPay($final));
    }

    /** Zálohu s nedoloženým čerpáním další faktura sama neodečte a detail na ni upozorní i u faktury s druhým odpočtem. */
    public function testUnverifiedAdvanceIsNotDrawnAgain(): void
    {
        $partial = [['518', 'debit', 60125.0], ['321', 'credit', 30250.0], ['314', 'credit', 29875.0]];
        $full = [['518', 'debit', 30250.0], ['321', 'credit', 375.0], ['314', 'credit', 29875.0]];
        foreach (['po odpočtu' => [$partial, 0.0], 'po odpočtu, odečtená podruhé' => [$partial, 1210.0], 'plná cena' => [$full, 0.0]] as $case => [$lines, $header]) {
            [$advance, $final] = $this->takenOverPair('NZ' . md5($case), 1210.0, $header);
            $this->inEur($advance, $final);
            $this->entry($final, $lines);
            $this->markPaid($advance, self::YEAR . '-06-24');
            $this->db->pdo()->prepare("UPDATE purchase_invoices SET advance_paid_amount_source = 'linked' WHERE id = ?")->execute([$final]);
            self::assertTrue($this->balance($advance)['source_draw_unverified'], $case);

            $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$advance}")->fetchColumn();
            $next = $this->finalPurchase('PF-DALSI-' . md5($case), $vendor, null, 0.0);
            $this->inEur($next);
            try {
                (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $next, $advance, $this->userId);
                self::fail($case . ': záloha se nabídla k dalšímu čerpání.');
            } catch (PurchaseAdvanceLinkException $e) {
                self::assertSame('advance_draw_unverified', $e->errorCode, $case);
            }
            self::assertSame([1210.0, []], [$this->amountToPay($next), $this->container->get(PurchaseInvoiceRepository::class)->advanceCandidates($next, $this->supplierId)], $case);
            self::assertFalse($this->balance($advance)['shareable'], $case);
        }
    }

    /** Zbytek zálohy, který nejde propojit, odečte zápočet proti jejímu účtu: sníží částku k úhradě i závazek. */
    public function testRestOfUnverifiedAdvanceIsSettledAgainstItsAccount(): void
    {
        $vendor = $this->client('Dodavatel zápočet zálohy');
        foreach (['CZK' => 1.0, 'EUR' => 25.0] as $currency => $rate) {
            $final = $this->finalPurchase('PF-ZAP-' . $currency, $vendor, null, 0.0);
            if ($currency === 'EUR') $this->inEur($final);
            $entry = $this->entry($final, [['518', 'debit', 1210.0 * $rate], ['321', 'credit', 1210.0 * $rate]]);
            if ($currency === 'EUR') {
                $this->db->pdo()->prepare("UPDATE journal_entry_lines SET currency_code = 'EUR', fx_rate = 25, amount_foreign = amount / 25 WHERE entry_id = ?")->execute([$entry]);
            }
            $settlement = $this->container->get(InvoiceSettlementService::class)->create($this->supplierId, 'purchase_invoice', $final, [
                'settled_on' => self::YEAR . '-06-25', 'amount' => 15.0, 'account_id' => $this->accounts->codeToIdMap($this->supplierId)['314']['id'],
            ], $this->userId);
            $lines = $this->db->pdo()->query("SELECT a.account_code, l.side, l.amount FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
                WHERE l.entry_id = {$settlement['journal_entry_id']} ORDER BY l.side = 'credit'")->fetchAll(\PDO::FETCH_NUM);
            self::assertSame([['321', 'debit'], ['314', 'credit']], array_map(static fn (array $l): array => [$l[0], $l[1]], $lines), $currency);
            self::assertSame([15.0 * $rate, 15.0 * $rate], array_map(static fn (array $l): float => (float) $l[2], $lines), $currency);
            self::assertSame(1195.0, (float) $this->container->get(PurchaseInvoiceRepository::class)->find($final, $this->supplierId)['remaining_amount'], $currency);
        }
    }

    /** Fakturu převzatou jako uhrazenou nezmění ruční propojení ani pozdější úhrada zálohy a její zrušení. */
    public function testLinkingKeepsInvoiceSettledInSource(): void
    {
        foreach ([1210.0, 0.0] as $outside) {
            foreach (['uhrazená záloha', 'banka', 'pokladna'] as $channel) {
                $case = $channel . ' ' . $outside;
                [$advance, $final] = $this->takenOverPair('LU' . md5($case), 1000.0);
                $this->db->pdo()->prepare("UPDATE purchase_invoices SET advance_purchase_invoice_id = NULL, status = 'paid', paid_at = ?, settled_outside_amount = ? WHERE id = ?")
                    ->execute([self::YEAR . '-05-02', $outside, $final]);
                $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]]);
                $expected = [1210.0, ['paid', self::YEAR . '-05-02']];
                $now = fn (): array => [$this->amountToPay($final), $this->state($final)];
                if ($channel === 'uhrazená záloha') $this->markPaid($advance, self::YEAR . '-06-24');
                $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
                self::assertSame($expected, $now(), $case);
                if ($channel === 'banka') {
                    $tx = $this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-24']);
                    $this->match($tx, $advance);
                    self::assertSame($expected, $now(), $case . ', úhrada');
                    $this->unmatch($tx);
                } elseif ($channel === 'pokladna') {
                    $cash = $this->payInCash($advance, 1000.0);
                    self::assertSame($expected, $now(), $case . ', úhrada');
                    $this->container->get(CashDocumentService::class)->reverse($this->supplierId, $cash, ['reason' => 'Chybná úhrada'], $this->userId);
                } else {
                    $this->container->get(AdvanceSettlementSync::class)->syncAdvance($this->supplierId, 'purchase', $advance, $this->userId);
                }
                self::assertSame($expected, $now(), $case . ', po přepočtu');
            }
        }
    }

    /** Fakturu ke kontrole srovná až částka ověřená uživatelem: upozornění zmizí a převzatý zápis zůstane. */
    public function testVerifiedAmountResolvesReviewWithoutTouchingEntry(): void
    {
        $full = [['518', 'debit', 30250.0], ['321', 'credit', 375.0], ['314', 'credit', 29875.0]];
        [$advance, $net] = $this->damaged('PE', lines: [['518', 'debit', 60125.0], ['321', 'credit', 30250.0], ['314', 'credit', 29875.0]]);
        $this->inEur($advance, $net);
        [$advance, $gross] = $this->damaged('PG', 0.0, lines: $full, paid: false);
        $this->inEur($advance, $gross);
        [, $split] = $this->damaged('PU', lines: [['518', 'debit', 2210.0], ['321', 'credit', 1000.0], ['325', 'credit', 210.0], ['314', 'credit', 1000.0]]);
        [, $old] = $this->damaged('PO', source: null);
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        $flagged = fn (int $id): bool => $this->container->get(PurchaseInvoiceRepository::class)->find($id, $this->supplierId)['source_deduction_unverified'];
        $entries = fn (): int => (int) $this->db->pdo()->query("SELECT COUNT(*) FROM journal_entries WHERE supplier_id = {$this->supplierId}")->fetchColumn();
        $before = $entries();
        $listed = array_column($repair->run($this->supplierId, true), 'target', 'final_id');
        self::assertSame([$net => 0.0, $gross => null, $split => null, $old => 0.0], $listed, 'Návrh jen tam, kde závazek dokládá zápis.');
        foreach ([[$net, 0.0, 0.0, 1210.0], [$gross, 1195.0, 1210.0, 15.0], [$split, 0.0, 0.0, 1210.0], [$old, 0.0, 0.0, 1210.0]] as [$id, $verified, $unchanged, $toPay]) {
            $repair->run($this->supplierId, false, $id, $verified);
            self::assertSame([$unchanged, true], [$this->amountToPay($id), $flagged($id)], 'Bez --apply se nic nemění.');
            $repair->run($this->supplierId, true, $id, $verified);
            self::assertSame([$toPay, false, 'manual', null], [$this->amountToPay($id), $flagged($id), $this->headerOf($id)['advance_paid_amount_source'], $this->state($id)[1]]);
        }
        self::assertSame([[], $before], [$repair->run($this->supplierId, true), $entries()]);
        $this->expectException(\InvalidArgumentException::class);
        $repair->run($this->supplierId, true, $net, 1210.01);
    }

    /** Zápis odečítá dvě zálohy a vazba je jen na jednu: hlavička se součtem odpovídá závazku, není co ověřovat. */
    public function testHeaderMatchingWholeSourceDeductionNeedsNoReview(): void
    {
        [$advance, $final] = $this->takenOverPair('DV', 400.0, 700.0);
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 510.0], ['314', 'credit', 700.0]]);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        self::assertSame([510.0, false, []], [$this->amountToPay($final),
            $this->container->get(PurchaseInvoiceRepository::class)->find($final, $this->supplierId)['source_deduction_unverified'], $repair->run($this->supplierId, false)]);
        self::assertTrue($this->balance($advance)['source_draw_unverified'], 'Kolik připadá na tuhle zálohu, zápis nedokládá.');
    }

    /** Fakturu doplacenou vlastní úhradou vrátí zrušená úhrada zálohy mezi neuhrazené, nekrytý odpočet nezmizí. */
    public function testCancelledAdvancePaymentReopensInvoicePaidWithRest(): void
    {
        foreach (['banka', 'pokladna'] as $channel) {
            [$advance, $final] = $this->takenOverPair('D' . $channel, 1000.0);
            $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]]);
            if ($channel === 'banka') {
                $tx = $this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-24']);
                $this->match($tx, $advance);
            } else {
                $cash = $this->payInCash($advance, 1000.0);
            }
            $this->match($this->transaction($this->statement(), -210.00, ['posted_at' => self::YEAR . '-06-25']), $final);
            self::assertSame(['paid', 210.0], [$this->state($final)[0], $this->amountToPay($final)], $channel);
            $channel === 'banka' ? $this->unmatch($tx) : $this->container->get(CashDocumentService::class)->reverse($this->supplierId, $cash, ['reason' => 'Chybná úhrada'], $this->userId);
            self::assertSame([['booked', null], 1210.0], [$this->state($final), $this->amountToPay($final)], $channel);
            $this->match($this->transaction($this->statement(), -1000.00, ['posted_at' => self::YEAR . '-06-26']), $advance);
            self::assertSame([['paid', self::YEAR . '-06-25'], 210.0], [$this->state($final), $this->amountToPay($final)], $channel . ', znovu uhrazená záloha');
        }
    }

    /** Faktura uhrazená už ve zdroji: nedoložený odpočet její částku k úhradě nemění, ke kontrole je jen zbytek zálohy. */
    public function testInvoiceSettledInSourceNeedsNoReview(): void
    {
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        // Převod úhradu ze zdroje zapíše mimo evidenci, jen stavem, nebo naváže převzatou platbu.
        foreach ([[1210.0, false], [0.0, false], [0.0, true]] as [$outside, $matched]) {
            [$advance, $final] = $this->takenOverPair('UZ' . $outside . (int) $matched);
            if ($matched) {
                $this->entry($final, [['518', 'debit', 2210.0], ['321', 'credit', 1000.0], ['325', 'credit', 210.0], ['314', 'credit', 1000.0]]);
                $this->paymentMatch($this->transaction($this->statement(), -1210.0, ['posted_at' => self::YEAR . '-05-02', 'match_status' => 'manual']), $final, 1210.0);
            } else {
                $this->inEur($advance, $final);
                $this->entry($final, [['518', 'debit', 30250.0], ['321', 'credit', 375.0], ['314', 'credit', 29875.0]]);
            }
            $this->markPaid($advance, self::YEAR . '-06-24');
            $this->markPaid($final, self::YEAR . '-05-02');
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET settled_outside_amount = ? WHERE id = ?')->execute([$outside, $final]);
            self::assertSame([false, [], []], [$this->container->get(PurchaseInvoiceRepository::class)->find($final, $this->supplierId)['source_deduction_unverified'],
                $repair->run($this->supplierId, false), $repair->run($this->supplierId, true, $final, 1195.0)], 'mimo evidenci ' . $outside);
            self::assertTrue($this->balance($advance)['source_draw_unverified']);
            self::assertSame([1210.0, 'paid'], [$this->amountToPay($final), $this->state($final)[0]]);
        }
    }

    /** Zbytek zaplacený a faktura ručně označená za uhrazenou dřív, než se záloha spárovala nebo ověřila. */
    public function testInvoiceMarkedPaidWithRestStillDeductsAdvance(): void
    {
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        [$advance, $final] = $this->takenOverPair('RU', 1000.0);
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]]);
        $this->paymentMatch($this->transaction($this->statement(), -210.0, ['posted_at' => self::YEAR . '-06-20', 'match_status' => 'manual']), $final, 210.0);
        $marked = $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin', ['target' => 'paid', 'paid_date' => self::YEAR . '-06-20'], ['id' => (string) $final]);
        self::assertSame(200, $marked['status'], json_encode($marked['body'], JSON_UNESCAPED_UNICODE));
        $before = $this->state($final);
        self::assertSame('paid', $before[0]);
        $tx = $this->transaction($this->statement(), -1000.0, ['posted_at' => self::YEAR . '-06-24']);
        $this->match($tx, $advance);
        self::assertSame([210.0, $before], [$this->amountToPay($final), $this->state($final)], 'doložený odpočet');
        $this->unmatch($tx);
        self::assertSame([1210.0, $before], [$this->amountToPay($final), $this->state($final)], 'zrušená úhrada zálohy');

        // Stejně dopadne faktura převzatá jako uhrazená jen stavem, i při opakovaném párování.
        [$advance, $final] = $this->takenOverPair('RZ', 1000.0);
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]]);
        $this->paymentMatch($this->transaction($this->statement(), -210.0, ['posted_at' => self::YEAR . '-06-20', 'match_status' => 'manual']), $final, 210.0);
        $this->markPaid($final, self::YEAR . '-05-31');
        $before = $this->state($final);
        foreach ([1, 2] as $round) {
            $tx = $this->transaction($this->statement(), -1000.0, ['posted_at' => self::YEAR . '-06-24']);
            $this->match($tx, $advance);
            self::assertSame([210.0, $before], [$this->amountToPay($final), $this->state($final)], 'ze zdroje, kolo ' . $round);
            $this->unmatch($tx);
            self::assertSame([1210.0, $before], [$this->amountToPay($final), $this->state($final)], 'ze zdroje zrušená, kolo ' . $round);
        }

        // Uživatel fakturu označil dřív, než spároval zálohu i doplatek.
        [$advance, $final] = $this->takenOverPair('RP', 1000.0);
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]]);
        self::assertSame(200, $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin', ['target' => 'paid', 'paid_date' => self::YEAR . '-06-20'], ['id' => (string) $final])['status']);
        $before = $this->state($final);
        $tx = $this->transaction($this->statement(), -1000.0, ['posted_at' => self::YEAR . '-06-24']);
        $this->match($tx, $advance);
        self::assertSame([210.0, $before], [$this->amountToPay($final), $this->state($final)], 'označená před spárováním');
        $this->unmatch($tx);
        self::assertSame([1210.0, $before], [$this->amountToPay($final), $this->state($final)], 'označená, zrušená úhrada zálohy');

        // Totéž, když záloha kryje celou fakturu.
        [$advance, $final] = $this->takenOverPair('RC');
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', 1210.0], ['314', 'credit', 1210.0]]);
        self::assertSame(200, $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin', ['target' => 'paid', 'paid_date' => self::YEAR . '-06-20'], ['id' => (string) $final])['status']);
        $before = $this->state($final);
        $tx = $this->transaction($this->statement(), -1210.0, ['posted_at' => self::YEAR . '-06-24']);
        $this->match($tx, $advance);
        self::assertSame([0.0, $before], [$this->amountToPay($final), $this->state($final)], 'krytá celá');
        $this->unmatch($tx);
        self::assertSame([1210.0, $before], [$this->amountToPay($final), $this->state($final)], 'krytá celá, zrušená úhrada zálohy');

        // Zrušené párování vrátilo fakturu mezi neuhrazené: dřívější označení ji už uhrazenou nedrží, ať se úhrady pak spárují v jakémkoli pořadí.
        foreach (['celá' => [1210.0, false], 'zčásti' => [1000.0, false], 'zčásti, záloha první' => [1000.0, true]] as $case => [$deducted, $advanceFirst]) {
            [$advance, $final] = $this->takenOverPair('RX' . $deducted . (int) $advanceFirst, $deducted);
            $rest = 1210.0 - $deducted;
            $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', $deducted], ['314', 'credit', $deducted]]);
            self::assertSame(200, $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin', ['target' => 'paid', 'paid_date' => self::YEAR . '-06-20'], ['id' => (string) $final])['status']);
            $own = $this->transaction($this->statement(), -($rest ?: 1210.0), ['posted_at' => self::YEAR . '-06-20']);
            $this->match($own, $final);
            $this->unmatch($own);
            self::assertSame(['booked', null], $this->state($final), $case . ', zrušené párování');
            $tx = $this->transaction($this->statement(), -$deducted, ['posted_at' => self::YEAR . '-06-24']);
            foreach ($advanceFirst ? [[$tx, $advance], [$own, $final]] : [[$own, $final], [$tx, $advance]] as [$payment, $document]) {
                if ($document === $advance || $rest > 0.0) {
                    $this->match($payment, $document);
                }
            }
            self::assertSame([$rest, 'paid'], [$this->amountToPay($final), $this->state($final)[0]], $case);
            $this->unmatch($tx);
            self::assertSame([1210.0, ['booked', null]], [$this->amountToPay($final), $this->state($final)], $case . ', zrušená úhrada zálohy');
        }

        // Totéž po zrušení zápočtu, ať proti účtu, dohodou, nebo s dobropisem.
        $settlements = $this->container->get(InvoiceSettlementService::class);
        $agreements = $this->container->get(OffsetService::class);
        $creditNotes = $this->container->get(CreditNoteOffsetService::class);
        $on = self::YEAR . '-06-20';
        $meta = ['posted_by' => $this->userId, 'entry_date' => $on];
        $offsets = [
            'proti účtu' => function (int $final) use ($settlements, $on, $meta): \Closure {
                $id = (int) $settlements->create($this->supplierId, 'purchase_invoice', $final, ['settled_on' => $on, 'amount' => 100.0,
                    'account_id' => $this->accounts->codeToIdMap($this->supplierId)['379']['id']], $this->userId)['id'];
                return static fn (int $supplierId) => $settlements->cancel($supplierId, $id, $meta);
            },
            'dohodou' => function (int $final) use ($agreements, $on, $meta): \Closure {
                $partner = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$final}")->fetchColumn();
                $id = (int) $agreements->create($this->supplierId, $partner, $on, [
                    ['doc_type' => 'invoice', 'doc_id' => $this->saleInvoice('77' . $final, $partner, 100.0), 'amount' => 100.0],
                    ['doc_type' => 'purchase_invoice', 'doc_id' => $final, 'amount' => 100.0],
                ], null, $this->userId)['agreement']['id'];
                $agreements->confirm($this->supplierId, $id, $meta);
                return static fn (int $supplierId) => $agreements->cancel($supplierId, $id, $meta);
            },
            's dobropisem' => function (int $final) use ($creditNotes, $on): \Closure {
                $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$final}")->fetchColumn();
                $creditNote = $this->purchaseInvoice('DOB-ZAP-' . $final, $vendor, -100.0, 'credit_note');
                self::assertNotNull($creditNotes->applyForPurchase($this->supplierId, $creditNote, $this->userId, $final, $on)['offset_id']);
                return static fn (int $supplierId) => $creditNotes->revertForDocument($supplierId, 'purchase_invoice', $creditNote);
            },
        ];
        foreach ($offsets as $kind => $offset) {
            foreach (['celá' => 1210.0, 'zčásti' => 1000.0] as $case => $deducted) {
                $case = $kind . ', ' . $case;
                [$advance, $final] = $this->takenOverPair('RZ-' . $case, $deducted);
                $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', $deducted], ['314', 'credit', $deducted]]);
                $cancel = $offset($final);
                self::assertSame(200, $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin', ['target' => 'paid', 'paid_date' => $on], ['id' => (string) $final])['status'], $case);
                $cancel($this->supplierId);
                $open = $this->state($final);
                self::assertContains($open[0], ['received', 'booked'], $case);
                if ($deducted < 1210.0) {
                    $this->match($this->transaction($this->statement(), $deducted - 1210.0, ['posted_at' => self::YEAR . '-06-22']), $final);
                }
                $tx = $this->transaction($this->statement(), -$deducted, ['posted_at' => self::YEAR . '-06-24']);
                $this->match($tx, $advance);
                self::assertSame([1210.0 - $deducted, 'paid'], [$this->amountToPay($final), $this->state($final)[0]], $case);
                $this->unmatch($tx);
                self::assertSame([1210.0, 'booked'], [$this->amountToPay($final), $this->state($final)[0]], $case . ', zrušená úhrada zálohy');
            }
        }

        // Převzatý je jen zápis, faktura vznikla v MyÚčtu: označení uživatele platí stejně.
        [$advance, $final] = $this->takenOverPair('RE');
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', 1210.0], ['314', 'credit', 1210.0]]);
        $this->db->pdo()->exec("DELETE FROM money_s3_import_map WHERE supplier_id = {$this->supplierId} AND kind = 'purchase_invoice' AND target_id = {$final}");
        self::assertSame(200, $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin', ['target' => 'paid', 'paid_date' => $on], ['id' => (string) $final])['status']);
        $before = $this->state($final);
        $tx = $this->transaction($this->statement(), -1210.0, ['posted_at' => self::YEAR . '-06-24']);
        $this->match($tx, $advance);
        self::assertSame($before, $this->state($final), 'převzatý jen zápis');
        $this->unmatch($tx);
        self::assertSame($before, $this->state($final), 'převzatý jen zápis, zrušená úhrada zálohy');

        [, $final] = $this->damaged('RN', 0.0, lines: [['518', 'debit', 2210.0], ['321', 'credit', 5.0], ['325', 'credit', 5.0], ['314', 'credit', 2200.0]], paid: false);
        $this->paymentMatch($this->transaction($this->statement(), -10.0, ['posted_at' => self::YEAR . '-06-28', 'match_status' => 'manual']), $final, 10.0);
        $this->markPaid($final, self::YEAR . '-06-28');
        $unverified = fn (): bool => $this->container->get(PurchaseInvoiceRepository::class)->find($final, $this->supplierId)['source_deduction_unverified'];
        self::assertTrue($unverified());
        self::assertCount(1, $repair->run($this->supplierId, true, $final, 1200.0));
        self::assertSame([10.0, 'paid', false], [$this->amountToPay($final), $this->state($final)[0], $unverified()], 'ověřený odpočet');
    }

    /** Zdroj uhradil mimo evidenci jen část doplatku: odpočet zálohy v ní zahrnutý není. */
    public function testPartialPaymentInSourceStillDeductsAdvance(): void
    {
        $outside = fn (int $id) => $this->db->pdo()->exec("UPDATE purchase_invoices SET settled_outside_amount = 100 WHERE id = {$id}");
        [$advance, $final] = $this->takenOverPair('CM', 1000.0);
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]]);
        $outside($final);
        $this->match($this->transaction($this->statement(), -1000.0, ['posted_at' => self::YEAR . '-06-24']), $advance);
        self::assertSame(210.0, $this->amountToPay($final), 'doložený odpočet');

        [, $final] = $this->damaged('CN', 0.0, lines: [['518', 'debit', 2210.0], ['321', 'credit', 105.0], ['325', 'credit', 105.0], ['314', 'credit', 2000.0]], paid: false);
        $outside($final);
        $unverified = fn (int $id): bool => $this->container->get(PurchaseInvoiceRepository::class)->find($id, $this->supplierId)['source_deduction_unverified'];
        self::assertTrue($unverified($final));
        self::assertCount(1, $this->container->get(TakenOverAdvanceRepair::class)->run($this->supplierId, true, $final, 1000.0));
        self::assertSame([210.0, false], [$this->amountToPay($final), $unverified($final)], 'ověřený odpočet');

        // Úhrada mimo evidenci už odpočet zahrnuje, zbývá tolik co v zápisu.
        [, $final] = $this->damaged('CP', 0.0, lines: [['518', 'debit', 2210.0], ['321', 'credit', 210.0], ['314', 'credit', 2000.0]], paid: false);
        self::assertTrue($unverified($final));
        $this->db->pdo()->exec("UPDATE purchase_invoices SET settled_outside_amount = 1000 WHERE id = {$final}");
        self::assertFalse($unverified($final));

        // Nedokládá-li zápis ani závazek, nejde poznat, co úhrada mimo evidenci zahrnuje: rozhodne zadaná částka, i nulová.
        [, $final] = $this->damaged('CT', 0.0, lines: [['518', 'debit', 2210.0], ['321', 'credit', 105.0], ['325', 'credit', 105.0], ['314', 'credit', 2000.0]], paid: false);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET settled_outside_amount = 1000 WHERE id = {$final}");
        self::assertTrue($unverified($final));
        self::assertCount(1, $this->container->get(TakenOverAdvanceRepair::class)->run($this->supplierId, true, $final, 0.0));
        self::assertSame([1210.0, false], [$this->amountToPay($final), $unverified($final)], 'ověřená nula');

        // Zápis, který faktuře patří jen přes skupinu zaúčtování, jde ověřit stejně jako přímý.
        [, $final] = $this->damaged('CS', 0.0, lines: null, paid: false);
        $entry = $this->entry(null, [['518', 'debit', 2210.0], ['321', 'credit', 105.0], ['325', 'credit', 105.0], ['314', 'credit', 2000.0]]);
        $this->db->pdo()->prepare("INSERT INTO journal_document_postings (supplier_id, entry_id, doc_type, doc_id) VALUES (?, ?, 'purchase_invoice', ?)")->execute([$this->supplierId, $entry, $final]);
        self::assertTrue($unverified($final));
        self::assertCount(1, $this->container->get(TakenOverAdvanceRepair::class)->run($this->supplierId, true, $final, 1000.0));
        self::assertSame([210.0, false], [$this->amountToPay($final), $unverified($final)], 'zápis ve skupině');

        // Platba mimo evidenci stejně vysoká jako odpočet je na větší faktuře pořád jen platba.
        [$advance, $final] = $this->takenOverPair('CR');
        $this->db->pdo()->exec("UPDATE purchase_invoices SET total_without_vat = 3000, total_vat = 0, total_with_vat = 3000 WHERE id = {$final}");
        $this->entry($final, [['518', 'debit', 3000.0], ['321', 'credit', 1790.0], ['314', 'credit', 1210.0]]);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET settled_outside_amount = 1210 WHERE id = {$final}");
        $this->match($this->transaction($this->statement(), -1210.0, ['posted_at' => self::YEAR . '-06-24']), $advance);
        self::assertSame(1790.0, $this->amountToPay($final), 'platba ve výši odpočtu');

        // Celý doplatek mimo evidenci odpočet nezahrnuje, i když je vyšší: záloha fakturu doplatí ke svému datu.
        [$advance, $final] = $this->takenOverPair('CQ', 400.0);
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 810.0], ['314', 'credit', 400.0]]);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET settled_outside_amount = 810 WHERE id = {$final}");
        $this->match($this->transaction($this->statement(), -400.0, ['posted_at' => self::YEAR . '-06-24']), $advance);
        self::assertSame([810.0, ['paid', self::YEAR . '-06-24']], [$this->amountToPay($final), $this->state($final)], 'doplatek mimo evidenci');
    }

    /** Podklady výslovně zadané částky se mezi výběrem a zápisem změnily: původ, celková částka i zápis. */
    public function testVerifiedRepairSkipsInvoiceChangedAfterSelection(): void
    {
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        foreach (["advance_paid_amount_source = 'manual'", 'total_with_vat = 1300'] as $i => $change) {
            [, $final] = $this->damaged('VZ' . $i);
            $candidate = $repair->run($this->supplierId, false, $final, 0.0)[0];
            $this->db->pdo()->exec("UPDATE purchase_invoices SET {$change} WHERE id = {$final}");
            $before = $this->headerOf($final);
            self::assertFalse($repair->repair($candidate), $change);
            self::assertSame($before, $this->headerOf($final));
        }
    }

    /** Zbytek faktury už zaplatil uživatel: po ověřené částce je uhrazená k datu té platby. */
    public function testVerifiedAmountClosesInvoiceWithPaidRest(): void
    {
        [$advance, $final] = $this->damaged('PZ', 0.0, lines: [['518', 'debit', 2210.0], ['321', 'credit', 5.0], ['325', 'credit', 5.0], ['314', 'credit', 2200.0]], paid: false);
        $this->paymentMatch($this->transaction($this->statement(), -10.0, ['posted_at' => self::YEAR . '-06-28', 'match_status' => 'manual']), $final, 10.0);
        $this->container->get(TakenOverAdvanceRepair::class)->run($this->supplierId, true, $final, 1200.0);
        self::assertSame([10.0, ['paid', self::YEAR . '-06-28']], [$this->amountToPay($final), $this->state($final)]);
    }

    /** Stornovaná faktura propojená s ještě neuhrazenou zálohou: po obnovení odečte zálohu uhrazenou mezitím. */
    public function testRestoredInvoiceDeductsAdvancePaidWhileCancelled(): void
    {
        $vendor = $this->client('Dodavatel obnova');
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $advance = $this->purchaseInvoice('ZPF-OBNOVA', $vendor, 1210.0, 'advance');
        $final = $this->finalPurchase('PF-OBNOVA', $vendor, null, 0.0);
        $repo->linkAdvance($final, $advance, $this->supplierId);
        self::assertSame(1210.0, $this->amountToPay($final));
        $repo->setStatus($final, 'cancelled', $this->supplierId);
        $this->match($this->transaction($this->statement(), -1210.0, ['posted_at' => self::YEAR . '-06-24']), $advance);
        $repo->setStatus($final, 'received', $this->supplierId);
        self::assertSame(0.0, $this->amountToPay($final));

        // Obnovená částka je dál automatická: zrušená i částečná úhrada zálohy ji přepočítá.
        $this->unmatch((int) $this->db->pdo()->query("SELECT bank_transaction_id FROM payment_matches WHERE purchase_invoice_id = {$advance}")->fetchColumn());
        self::assertSame(1210.0, $this->amountToPay($final), 'zrušená úhrada zálohy');
        $this->match($this->transaction($this->statement(), -500.0, ['posted_at' => self::YEAR . '-06-25']), $advance);
        self::assertSame(710.0, $this->amountToPay($final), 'zčásti uhrazená záloha');
        $repo->unlinkAdvance($final, $this->supplierId);
        self::assertSame(1210.0, $this->amountToPay($final), 'odpojená záloha');
    }

    /** Odpočet v zápisu s daní mimo účet záloh: kolik má zbývat k úhradě, říká závazek. */
    public function testPayableSuggestsVerifiedAmount(): void
    {
        [$advance, $final] = $this->damaged('NZV', 400.0, lines: [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 826.45], ['343', 'credit', 173.55]], paid: false);
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        self::assertSame([[1000.0, true]], array_map(static fn (array $r): array => [$r['target'], $r['review']], $repair->run($this->supplierId, true)));
        self::assertTrue($this->balance($advance)['source_draw_unverified']);
        // Ověřená částka kryje celou fakturu: stav i jeho změna v historii.
        $repair->run($this->supplierId, true, $final, 1210.0);
        $audit = json_decode((string) $this->db->pdo()->query("SELECT payload FROM activity_log WHERE entity_type = 'purchase_invoice' AND entity_id = {$final} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
        self::assertSame(['paid', 'received', 'paid'], [$this->state($final)[0], $audit['from'], $audit['to']]);
    }

    /** Odpočty čtené najednou se shodují s čtením po jedné faktuře. */
    public function testDeductionsInBatchMatchSingleReads(): void
    {
        $pairs = [];
        foreach ([self::NET, [['518', 'debit', 1210.0], ['321', 'credit', 210.0], ['314', 'credit', 1000.0]], [['518', 'debit', 1210.0], ['321', 'credit', 1210.0]], null] as $i => $lines) {
            [$advance, $final] = $this->takenOverPair('DAV' . $i);
            if ($lines !== null) $this->entry($final, $lines);
            $pairs[$final] = $advance;
        }
        // Cizí měna bez částek, záloha s DDKP a odpočet zčásti pro jinou zálohu.
        foreach (['EUR', 'DDKP', 'JINA'] as $kind) {
            [$advance, $final] = $this->takenOverPair('DAV' . $kind);
            $this->entry($final, $kind === 'EUR' ? [['518', 'debit', 60125.0], ['321', 'credit', 30250.0], ['314', 'credit', 29875.0]] : self::NET);
            if ($kind === 'EUR') $this->inEur($advance, $final);
            if ($kind === 'DDKP') $this->taxDocumentOf($advance);
            if ($kind === 'JINA') {
                $this->db->pdo()->prepare("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, 400, 'import')")
                    ->execute([$this->supplierId, $final, $this->secondAdvance($advance, 1000.0)]);
            }
            $pairs[$final] = $advance;
        }
        $reader = new TakenOverPurchaseAdvance($this->db);
        $selects = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
        $count = function (array $pairs) use ($reader, $selects): int {
            $before = $selects();
            $reader->deductions($this->supplierId, $pairs);
            return $selects() - $before;
        };
        self::assertSame($count(array_slice($pairs, 0, 1, true)), $count($pairs), 'Počet dotazů neroste s počtem faktur.');
        $batch = $reader->deductions($this->supplierId, $pairs);
        self::assertSame([true, false, null, true, true, true], array_map(static fn (?array $d): ?bool => $d['net'] ?? null, array_values($batch)), 'Faktura bez zápisu ve výsledku chybí.');
        foreach ($pairs as $final => $advance) {
            self::assertSame($reader->deduction($this->supplierId, $advance, $final), $batch[$final] ?? null);
        }
    }

    /** Faktura, která zálohu čerpala už dřív, o odečtenou částku kvůli nedoloženému odpočtu jiné faktury nepřijde. */
    public function testUnverifiedAdvanceKeepsExistingDrawOfOtherInvoice(): void
    {
        [$advance, $final] = $this->takenOverPair('ND');
        $this->inEur($advance, $final);
        $this->entry($final, [['518', 'debit', 60125.0], ['321', 'credit', 30250.0], ['314', 'credit', 29875.0]]);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$advance}")->fetchColumn();
        $native = $this->finalPurchase('PF-NATIVNI', $vendor, null);
        $this->inEur($native);
        $this->db->pdo()->prepare("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, amount_foreign, source) VALUES (?, ?, ?, 30250, 1210, 'document')")
            ->execute([$this->supplierId, $native, $advance]);
        $this->container->get(AdvanceCoveredPaidStatus::class)->afterPaymentsChanged($this->supplierId, [$advance]);
        self::assertSame(0.0, $this->amountToPay($native));
    }

    /** Zálohu s DDKP další faktura odečte řádkem s DPH, který zadá uživatel: propojit jde, výběr upozorní. */
    public function testUnverifiedAdvanceWithTaxDocumentStaysLinkable(): void
    {
        [$advance, $final] = $this->takenOverPair('DD');
        $this->entry($final, [['518', 'debit', 2210.0], ['321', 'credit', 1210.0], ['314', 'credit', 1000.0]]);
        $this->taxDocumentOf($advance);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$advance}")->fetchColumn();
        $next = $this->finalPurchase('PF-DDKP', $vendor, null, 0.0);
        $offered = $this->container->get(PurchaseInvoiceRepository::class)->advanceCandidates($next, $this->supplierId);
        self::assertSame([[$advance, true]], array_map(static fn (array $c): array => [$c['id'], $c['source_draw_unverified']], $offered));
        (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $next, $advance, $this->userId);
        self::assertSame(1210.0, $this->amountToPay($next), 'Hlavička zálohu s DDKP neodečítá.');
    }

    /** Fakturu v plné ceně převzatou jako uhrazenou úhrada zálohy ani její zrušení nemění. */
    public function testAdvancePaymentKeepsInvoicePaidInSource(): void
    {
        foreach (['stavem' => ['paid', 0.0], 'mimo evidenci' => ['paid', 1210.0], 'zčásti mimo evidenci' => ['received', 1000.0]] as $case => [$status, $outside]) {
            [$advance, $final] = $this->takenOverPair('UZ' . md5($case));
            $deducted = $outside ?: 1210.0;
            $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0], ['321', 'debit', $deducted], ['314', 'credit', $deducted]]);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET status = ?, paid_at = ?, settled_outside_amount = ? WHERE id = ?')
                ->execute([$status, $status === 'paid' ? self::YEAR . '-05-02' : null, $outside, $final]);
            $before = [$this->state($final), $this->amountToPay($final)];
            $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']);
            $this->match($tx, $advance);
            self::assertSame($before, [$this->state($final), $this->amountToPay($final)], $case);
            $this->unmatch($tx);
            self::assertSame($before, [$this->state($final), $this->amountToPay($final)], $case . ', zrušená úhrada');
        }
    }

    /** Ručně zadaná uhrazená záloha odpojením nezmizí, ani když se rovná výpočtu propojení. */
    public function testUnlinkKeepsManualAmountEqualToLinkedOne(): void
    {
        $vendor = $this->client('Dodavatel ruční částka');
        $advance = $this->purchaseInvoice('ZPF-RUCNI', $vendor, 1000.0, 'advance');
        $this->markPaid($advance, self::YEAR . '-06-24');
        $final = $this->finalPurchase('PF-RUCNI', $vendor, $advance, 1000.0);
        foreach (['manual' => 210.0, 'linked' => 1210.0] as $source => $toPay) {
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ?, advance_paid_amount_source = ? WHERE id = ?')->execute([$advance, $source, $final]);
            $this->container->get(PurchaseInvoiceRepository::class)->unlinkAdvance($final, $this->supplierId);
            self::assertSame($toPay, $this->amountToPay($final), $source);
        }
    }

    /** Fakturu v plné ceně, které hlavička odečetla víc než zdroj, oprava srovná na odpočet ze zápisu. */
    public function testRepairLimitsFullPriceInvoiceToSourceDeduction(): void
    {
        [, $final] = $this->damaged('PN', lines: [['518', 'debit', 1210.0], ['321', 'credit', 410.0], ['314', 'credit', 800.0]]);
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        self::assertSame([[800.0, true, false]], array_map(static fn (array $r): array => [$r['target'], $r['reopened'], $r['review']], $repair->run($this->supplierId, true)));
        self::assertSame([410.0, ['booked', null]], [$this->amountToPay($final), $this->state($final)]);
        self::assertSame([], $repair->run($this->supplierId, true));

        [, $rounded] = $this->damaged('PH', lines: [['518', 'debit', 1210.0], ['321', 'credit', 0.5], ['314', 'credit', 1209.5]]);
        $repair->run($this->supplierId, true);
        self::assertSame([0.5, 'paid'], [$this->amountToPay($rounded), $this->state($rounded)[0]], 'Haléřový zbytek fakturu mezi neuhrazené nevrací.');
    }

    /** Uhrazení převzaté ze zdroje má jiné datum než úhrada zálohy: oprava vrátí částku, stav ne. */
    public function testRepairKeepsPaidStatusTakenFromSource(): void
    {
        [, $final] = $this->damaged('ST');
        $this->markPaid($final, self::YEAR . '-05-02');
        $this->container->get(TakenOverAdvanceRepair::class)->run($this->supplierId, true);
        self::assertSame([1210.0, ['paid', self::YEAR . '-05-02']], [$this->amountToPay($final), $this->state($final)]);
    }

    /** Faktura v plné ceně, zdroj z uhrazené zálohy 1 210 odečetl jen 800: k úhradě zbývá závazek z deníku. */
    public function testFullPriceInvoiceDeductsOnlySourceAmount(): void
    {
        [$advance, $final] = $this->takenOverPair('PC');
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 410.0], ['314', 'credit', 800.0]]);
        $this->match($this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']), $advance);
        self::assertSame([410.0, 410.0], [$this->amountToPay($final), $this->balance($advance)['remaining']]);
    }

    /** Převzatý zápis žádný odpočet nenese: úhrada zálohy ho nesrovná, a hlavička proto zálohu neodečte. */
    public function testPaymentDoesNotChangeTakenOverInvoiceWithoutSourceDeduction(): void
    {
        [$advance, $final] = $this->takenOverPair('BEZ');
        $this->entry($final, [['518', 'debit', 1210.0], ['321', 'credit', 1210.0]]);
        $this->match($this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24']), $advance);
        self::assertSame([1210.0, false], [$this->amountToPay($final), $this->balance($advance)['source_draw_unverified']]);
    }

    /** Vazbu převod neuložil, doplní ji uživatel: záloha odečtená zdrojem se do hlavičky nezapíše. */
    #[DataProvider('sourceInvoices')]
    public function testLinkingPaidAdvanceToTakenOverInvoice(array $lines, float $toPay, float $drawn): void
    {
        [$advance, $final] = $this->takenOverPair('L', 1000.0);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = NULL WHERE id = ?')->execute([$final]);
        $this->entry($final, $lines);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
        self::assertSame([$toPay, $drawn], [$this->amountToPay($final), $this->balance($advance)['drawn']]);
    }

    /** Částka je po odpočtu, ale kolik z téhle zálohy čerpá, zápis nedokládá: neodečte se podruhé a zbytek je ke kontrole. */
    public function testUndocumentedSourceDeductionIsLeftForReview(): void
    {
        foreach (['EUR bez částek v měně' => 0, 'víc záloh v zápisu' => 1, 'záloha s DDKP' => 2, 'dva zálohové účty' => 3,
            'dva účty závazku' => 4, 'závazek jiný než faktura' => 5, 'EUR jiným kurzem' => 6] as $case => $kind) {
            [$advance, $final] = $this->takenOverPair('N' . $kind, 1210.0);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = NULL WHERE id = ?')->execute([$final]);
            if ($kind === 0 || $kind === 6) {
                $this->inEur($advance, $final);
                $payable = $kind === 0 ? 30250.0 : 31000.0;
                $this->entry($final, [['518', 'debit', $payable + 29875.0], ['321', 'credit', $payable], ['314', 'credit', 29875.0]]);
            } elseif ($kind >= 4) {
                $this->entry($final, [['518', 'debit', 2210.0], ...($kind === 4 ? [['321', 'credit', 1000.0], ['325', 'credit', 210.0]] : [['321', 'credit', 1100.0], ['343', 'credit', 110.0]]),
                    ['314', 'credit', 1000.0]]);
            } else {
                $deducted = $kind === 1 ? 3000.0 : 1000.0;
                $this->entry($final, [['518', 'debit', 1210.0 + $deducted], ['321', 'credit', 1210.0],
                    ...($kind === 3 ? [['314', 'credit', 600.0], ['151', 'credit', 400.0]] : [['314', 'credit', $deducted]])]);
            }
            if ($kind === 2) $this->taxDocumentOf($advance);
            $this->markPaid($advance, self::YEAR . '-06-24');
            $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
            self::assertSame(1210.0, $this->amountToPay($final), $case);
            $balance = $this->balance($advance);
            self::assertSame([0.0, true], [$balance['drawn'], $balance['source_draw_unverified'] ?? null], $case);
            // U závazku ve výši faktury je částka k úhradě doložená, ke kontrole zůstává jen záloha.
            self::assertSame($kind >= 4, $this->container->get(PurchaseInvoiceRepository::class)->find($final, $this->supplierId)['source_deduction_unverified'], $case);
        }
    }

    /** Záloha 1 210 EUR, zdroj odečetl 1 195 EUR: 15 EUR zbývá, i když je odchylka v mezích kurzu. */
    public function testPartialForeignSourceDeductionKeepsRest(): void
    {
        [$advance, $final] = $this->takenOverPair('E1195');
        $this->inEur($advance, $final);
        $entry = $this->entry($final, [['518', 'debit', 60125.0], ['321', 'credit', 30250.0], ['314', 'credit', 29875.0]]);
        $this->db->pdo()->prepare("UPDATE journal_entry_lines SET currency_code = 'EUR', fx_rate = 25, amount_foreign = amount / 25 WHERE entry_id = ?")->execute([$entry]);
        $this->markPaid($advance, self::YEAR . '-06-24');
        $this->container->get(AdvanceSettlementSync::class)->syncAdvance($this->supplierId, 'purchase', $advance, $this->userId);
        $balance = $this->balance($advance);
        self::assertSame([1210.0, 1195.0, 15.0, false], [$this->amountToPay($final), $balance['drawn'], $balance['remaining'], $balance['source_draw_unverified'] ?? null]);
    }

    private const NET = [['518', 'debit', 2210.0], ['321', 'credit', 1210.0], ['314', 'credit', 1000.0]];

    /**
     * Převzatá faktura za 1 210 se zálohou v hlavičce; záloha je uhrazená.
     *
     * @param list<array{0:string,1:string,2:float,3?:int}>|null $lines null = bez převzatého zápisu
     * @return array{0:int, 1:int}
     */
    private function damaged(string $no, float $header = 1210.0, ?string $source = 'linked', ?array $lines = self::NET, bool $paid = true): array
    {
        [$advance, $final] = $this->takenOverPair($no, 1210.0, $header);
        $this->markPaid($advance, self::YEAR . '-06-24');
        if ($lines !== null) $this->entry($final, $lines);
        if ($paid) $this->markPaid($final, self::YEAR . '-06-24');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_paid_amount_source = ? WHERE id = ?')->execute([$source, $final]);
        return [$advance, $final];
    }

    /** @return array<string,mixed> */
    private function headerOf(int $id): array
    {
        return $this->db->pdo()->query("SELECT advance_purchase_invoice_id, advance_paid_amount, advance_paid_amount_source, status, paid_at FROM purchase_invoices WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
    }

    /** Oprava už poškozených faktur jen tam, kde původ částky i výši odpočtu dokládají data. */
    public function testRepairOfTakenOverInvoicesDeductedTwice(): void
    {
        $pay = fn (int $final, float $amount) => $this->paymentMatch($this->transaction($this->statement(), -$amount,
            ['posted_at' => self::YEAR . '-06-24', 'match_status' => 'manual']), $final, $amount);
        [$advance, $broken] = $this->damaged('R1');
        [, $old] = $this->damaged('R2');
        // Uživatel označení vzal zpět, uhrazenou ji pak udělal až druhý odpočet.
        foreach (['paid', 'received'] as $to) {
            $this->container->get(ActivityLogger::class)->log('purchase_invoice.transitioned', $this->userId, 'purchase_invoice', $old, ['to' => $to], null, null, $this->supplierId);
        }
        [, $open] = $this->damaged('R3', 400.0, paid: false);
        [, $underpaid] = $this->damaged('R4', 400.0);
        $pay($underpaid, 810.0);
        // Vlastní úhrada přišla jindy než úhrada zálohy.
        $this->markPaid($underpaid, self::YEAR . '-06-30');
        [, $settled] = $this->damaged('R5');
        $pay($settled, 1210.0);
        [, $closed] = $this->damaged('R6');
        $this->closeInLedger($closed, 1210.0);
        [, $marked] = $this->damaged('R7');
        $this->container->get(ActivityLogger::class)->log('purchase_invoice.transitioned', $this->userId, 'purchase_invoice', $marked, ['from' => 'booked', 'to' => 'paid'], null, null, $this->supplierId);
        [, $material] = $this->damaged('R8', lines: [['518', 'debit', 2210.0], ['321', 'credit', 1210.0], ['151', 'credit', 1000.0]]);
        // Zálohu sdílí jiná faktura: vazba doplnila jen zbytek po ní.
        [$sharedAdvance, $shared] = $this->damaged('R9', 810.0, 'linked', [['518', 'debit', 1710.0], ['321', 'credit', 1210.0], ['314', 'credit', 500.0]], false);
        $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$sharedAdvance}")->fetchColumn();
        $this->db->pdo()->prepare("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, 400, 'import')")
            ->execute([$this->supplierId, $this->finalPurchase('PF-SDILENA', $vendor, null, 0.0), $sharedAdvance]);
        $fixed = [$broken, $old, $open, $underpaid, $settled, $closed, $marked, $material, $shared];

        [, $manual] = $this->damaged('K1', source: 'manual');
        [, $unknown] = $this->damaged('K2', 400.0, null);
        [, $more] = $this->damaged('K3', lines: [['518', 'debit', 4210.0], ['321', 'credit', 1210.0], ['314', 'credit', 3000.0]]);
        // Starší částka bez původu může být ruční, i když se rovná uhrazené záloze.
        [, $sameAmount] = $this->damaged('K4', source: null);
        $review = [$unknown, $more, $sameAmount];

        [, $gross] = $this->damaged('N1', 400.0, lines: [['518', 'debit', 1210.0], ['321', 'credit', 810.0], ['314', 'credit', 400.0]]);
        [, $noDeduction] = $this->damaged('N2', 400.0, lines: [['518', 'debit', 1210.0], ['321', 'credit', 1210.0]]);
        [, $noEntry] = $this->damaged('N3', 400.0, lines: null);
        $untouched = array_combine([...$review, $manual, $gross, $noDeduction, $noEntry], array_map($this->headerOf(...), [...$review, $manual, $gross, $noDeduction, $noEntry]));

        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        $pending = $repair->pending();
        $dry = array_column($repair->run($this->supplierId, false), null, 'final_id');
        self::assertSame([...$fixed, ...$review], array_keys($dry));
        self::assertSame($review, array_keys(array_filter($dry, static fn (array $r): bool => $r['review'])));
        self::assertSame([$broken, $old, $underpaid, $material], array_keys(array_filter($dry, static fn (array $r): bool => $r['reopened'])));
        self::assertSame(0.0, $this->amountToPay($broken), 'Dry-run nic nezapíše.');

        $flagged = fn (int $id): bool => $this->container->get(PurchaseInvoiceRepository::class)->find($id, $this->supplierId)['source_deduction_unverified'];
        self::assertSame([true, true, true, false, false], array_map($flagged, [$broken, $unknown, $more, $manual, $gross]), 'Odečtenou zálohu nad odpočet ze zdroje ukáže i detail.');

        $repair->run($this->supplierId, true);
        self::assertFalse($flagged($broken));
        foreach ($fixed as $id) {
            self::assertSame(1210.0, $this->amountToPay($id));
            self::assertNotNull($this->headerOf($id)['advance_purchase_invoice_id'], 'Vazba na zálohu zůstává.');
        }
        self::assertSame([['booked', null], ['booked', null]], [$this->state($broken), $this->state($underpaid)]);
        self::assertSame(['paid', 'paid', 'paid'], array_map(fn (int $id): string => $this->state($id)[0], [$settled, $closed, $marked]));
        self::assertSame([1000.0, 210.0], [$this->balance($advance)['drawn'], $this->balance($advance)['remaining']]);
        foreach ($untouched as $id => $before) {
            self::assertSame($before, $this->headerOf($id), 'Bez důkazu se nic nemění.');
        }
        self::assertSame($pending - count($fixed), $repair->pending());

        $count = fn (): int => (int) $this->db->pdo()->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
        $before = $count();
        self::assertSame($review, array_column($repair->run($this->supplierId, true), 'final_id'), 'Opakované spuštění nic nemění.');
        self::assertSame([$before, 1210.0], [$count(), $this->amountToPay($broken)]);
        $payload = json_decode((string) $this->db->pdo()->query("SELECT payload FROM activity_log WHERE entity_type = 'purchase_invoice' AND entity_id = {$broken} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
        self::assertSame([TakenOverAdvanceRepair::AUDIT_SOURCE, 'paid', 'booked'], [$payload['source'] ?? null, $payload['from'] ?? null, $payload['to'] ?? null]);
    }

    /** @return iterable<string,array{0:string}> */
    public static function changesDuringRepair(): iterable
    {
        yield 'jiná záloha se stejnou částkou' => ['relink'];
        yield 'zrušená vazba' => ['unlink'];
        yield 'ruční částka' => ['manual'];
        yield 'jiná částka' => ['amount'];
        yield 'storno faktury' => ['cancelled'];
        yield 'nová úhrada faktury' => ['payment'];
        yield 'částečná úhrada faktury' => ['partial'];
        yield 'jiný stav faktury' => ['state'];
        yield 'stornovaný zápis' => ['reversed'];
    }

    /** Uživatel mezi výběrem a zápisem fakturu změnil: oprava ji přeskočí a nezapíše nic. */
    #[DataProvider('changesDuringRepair')]
    public function testRepairSkipsInvoiceChangedAfterSelection(string $change): void
    {
        [$advance, $final] = $this->damaged('Z');
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        $candidate = $repair->run($this->supplierId, false)[0];
        self::assertSame([$final, $advance, true], [$candidate['final_id'], $candidate['advance_id'], $candidate['reopened']]);
        $set = fn (string $sql) => $this->db->pdo()->exec("UPDATE purchase_invoices SET {$sql} WHERE id = {$final}");
        match ($change) {
            'relink' => (function () use ($advance, $set): void {
                $other = $this->secondAdvance($advance, 1210.0);
                $this->markPaid($other, self::YEAR . '-06-24');
                $set("advance_purchase_invoice_id = {$other}");
            })(),
            'unlink' => $set('advance_purchase_invoice_id = NULL'),
            'manual' => $set("advance_paid_amount_source = 'manual'"),
            'amount' => $set('advance_paid_amount = 1000'),
            'cancelled' => $set("status = 'cancelled'"),
            'state' => $set("status = 'booked', paid_at = NULL"),
            'partial' => $this->paymentMatch($this->transaction($this->statement(), -100.0, ['posted_at' => self::YEAR . '-06-24', 'match_status' => 'manual']), $final, 100.0),
            'payment' => $this->paymentMatch($this->transaction($this->statement(), -1210.0, ['posted_at' => self::YEAR . '-06-24', 'match_status' => 'manual']), $final, 1210.0),
            'reversed' => $this->posting->reverse($this->supplierId, (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = {$final}")->fetchColumn(),
                ['entry_date' => self::YEAR . '-06-20', 'user_id' => $this->userId]),
        };
        $before = $this->headerOf($final);
        self::assertFalse($repair->repair($candidate));
        self::assertSame($before, $this->headerOf($final));
    }

    /** Odpočet ze zápisu už celý čerpá jiná záloha: faktura tuhle zálohu odečítá právem, vazba ani částka se nemění. */
    public function testExhaustedSourceDeductionKeepsLinkAndAmount(): void
    {
        [$advance, $final] = $this->damaged('VYC');
        $this->db->pdo()->prepare("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, 1000, 'import')")
            ->execute([$this->supplierId, $final, $this->secondAdvance($advance, 1000.0)]);
        $before = $this->headerOf($final);
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        foreach ([1, 2] as $run) {
            self::assertNotContains($final, array_column($repair->run($this->supplierId, true), 'final_id'), 'Běh ' . $run);
            (new LinkedAdvanceAmount($this->db))->fillFinalsOfAdvance($this->supplierId, $advance);
            self::assertSame($before, $this->headerOf($final));
        }
    }

    /** Selže-li zápis do historie, vrátí se i hlavička a stav úhrady. */
    public function testRepairRollsBackWhenAuditFails(): void
    {
        [, $final] = $this->damaged('TX');
        $before = $this->headerOf($final);
        $repair = $this->container->get(TakenOverAdvanceRepair::class);
        $candidate = $repair->run($this->supplierId, false)[0];
        $failing = new TakenOverAdvanceRepair($this->db, $this->container->get(PaidWithoutPaymentRepair::class), new class ($this->db) extends ActivityLogger {
            public function log(mixed ...$args): void
            {
                throw new \RuntimeException('Historie nedostupná.');
            }
        });
        try {
            $failing->repair($candidate);
            self::fail('Oprava měla selhat.');
        } catch (\RuntimeException $e) {
            self::assertSame('Historie nedostupná.', $e->getMessage());
        }
        self::assertSame($before, $this->headerOf($final));
    }

    /** Srovnání existujících dat: dry-run nic nemění, --apply srovná, druhý běh nemá co dělat. */
    public function testBackfillIsDryRunByDefaultAndIdempotent(): void
    {
        $vendor  = $this->client('Dodavatel backfill');
        $advance = $this->purchaseInvoice('ZPF-STAV-6', $vendor, 1210.00, 'advance');
        $this->markPaid($advance, self::YEAR . '-06-23');
        $final = $this->finalPurchase('PF-STAV-6', $vendor, $advance);
        $tx = $this->transaction($this->statement(), -1210.00, ['posted_at' => self::YEAR . '-06-24', 'match_status' => 'manual']);
        $this->paymentMatch($tx, $advance, 1210.00);

        $status = $this->container->get(AdvanceCoveredPaidStatus::class);
        $dry = $this->rowsFor($status->backfill($this->supplierId, false), [$advance, $final]);
        self::assertSame(['advance_paid_at', 'final_paid'], array_column($dry, 'kind'));
        self::assertSame(self::YEAR . '-06-24', $dry[1]['to_paid_at'], 'Dry-run ukáže datum, které by faktura dostala.');
        self::assertSame(['paid', self::YEAR . '-06-23'], $this->state($advance), 'Dry-run nic nezapíše.');
        self::assertSame(['received', null], $this->state($final));

        $status->backfill($this->supplierId, true);
        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($advance));
        self::assertSame(['paid', self::YEAR . '-06-24'], $this->state($final));
        self::assertSame([], $this->rowsFor($status->backfill($this->supplierId, true), [$advance, $final]), 'Druhý běh nemá co měnit.');
    }

    // ── fixtury ──────────────────────────────────────────────────────────────

    private function takenOver(string $kind, int $id, string $program = 'money_s3'): void
    {
        $key = ['money_s3' => 'money_key', 'pohoda' => 'pohoda_key'][$program];
        $this->db->pdo()->prepare("INSERT INTO {$program}_import_map (supplier_id, kind, {$key}, target_id) VALUES (?, ?, ?, ?)")
            ->execute([$this->supplierId, $kind, 'synth|zaloha-' . $id, $id]);
    }

    /** @return array{0:int, 1:int} převzatá záloha a faktura za 1 210 spárované převodem */
    private function takenOverPair(string $no, float $advanceTotal = 1210.0, float $advancePaid = 0.0, string $program = 'money_s3'): array
    {
        $vendor = $this->client('Dodavatel převod ' . $no);
        $advance = $this->purchaseInvoice('ZPF-PREV-' . $no, $vendor, $advanceTotal, 'advance');
        $final = $this->finalPurchase('PF-PREV-' . $no, $vendor, $advance, $advancePaid);
        $this->takenOver('purchase_invoice', $advance, $program);
        $this->takenOver('purchase_invoice', $final, $program);
        return [$advance, $final];
    }

    /**
     * Převzatý zápis; bez faktury jde o další řádek jejího zaúčtování.
     *
     * @param list<array{0:string, 1:string, 2:float, 3?:int}> $lines účet, strana, částka, červené storno
     */
    private function entry(?int $final, array $lines): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $id = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-20',
            'document_no' => 'PREVOD-' . ($final ?? 'R'), 'description' => 'Převzatý zápis',
            'source_type' => $final === null ? 'manual' : 'purchase_invoice', 'source_id' => $final,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2],
            'is_red_storno' => $l[3] ?? 0], $lines));
        $this->takenOver('journal_entry', $id);
        return $id;
    }

    private function inEur(int ...$ids): void
    {
        $this->db->pdo()->exec("UPDATE purchase_invoices SET currency_id = (SELECT id FROM currencies WHERE code = 'EUR' LIMIT 1), exchange_rate = 25 WHERE id IN (" . implode(',', $ids) . ')');
    }

    /** DDKP zálohy s daní 210 Kč. */
    private function taxDocumentOf(int $advance): int
    {
        $id = $this->secondAdvance($advance, 1210.0);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET document_kind = 'tax_document', total_vat = 210, parent_purchase_invoice_id = ? WHERE id = ?")->execute([$advance, $id]);
        return $id;
    }

    private function secondAdvance(int $advance, float $total): int
    {
        $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$advance}")->fetchColumn();
        return $this->purchaseInvoice('ZPF-DALSI-' . $advance, $vendor, $total, 'advance');
    }

    private ?int $register = null;

    private function payInCash(int $advance, float $amount): int
    {
        $register = $this->register ??= $this->container->get(CashRegisterService::class)->create($this->supplierId,
            ['name' => 'Pokladna ' . $advance, 'account_code' => '211', 'is_default' => false]);
        return (int) $this->container->get(CashDocumentService::class)->create($this->supplierId, [
            'register_id' => $register, 'issue_date' => self::YEAR . '-06-24', 'description' => 'Úhrada zálohy',
            'purpose' => 'purchase_payment', 'doc_type' => 'out', 'total_amount' => $amount,
            'purchase_invoice_id' => $advance, 'post' => true,
        ], $this->userId)['id'];
    }

    /** Závazek faktury vyrovnaný převzatým zápisem se stejným párovacím symbolem. */
    private function closeInLedger(int $final, float $amount, string $account = '321'): void
    {
        $payment = $this->entry(null, [[$account, 'debit', $amount], ['221', 'credit', $amount]]);
        $this->db->pdo()->prepare(
            "INSERT INTO journal_line_pairing (supplier_id, entry_id, line_no, pairing_symbol)
             SELECT l.supplier_id, l.entry_id, l.line_no, ? FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id
               JOIN chart_of_accounts c ON c.id = l.account_id
              WHERE l.supplier_id = ? AND LEFT(c.account_code, 3) = '{$account}'
                AND (e.id = ? OR (e.source_type = 'purchase_invoice' AND e.source_id = ?))"
        )->execute(['PAR-' . $final, $this->supplierId, $payment, $final]);
    }

    /** @return array<string,mixed> */
    private function balance(int $advance): array
    {
        return $this->container->get(PurchaseInvoiceRepository::class)->find($advance, $this->supplierId)['advance_balance']
            ?? (new PurchaseAdvanceDraw($this->db))->balance($this->supplierId, $this->container->get(PurchaseInvoiceRepository::class)->find($advance, $this->supplierId));
    }

    private function finalPurchase(string $number, int $vendorId, ?int $advanceId, float $advancePaid = 1210.00): int
    {
        $issue = self::YEAR . '-06-20';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, advance_purchase_invoice_id,
                 advance_paid_amount, vat_deduction, issue_date, tax_date, due_date, received_at, currency_id, reverse_charge,
                 is_fixed_asset, total_without_vat, total_vat, total_with_vat, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, "{}", "invoice", ?, ?, "full", ?, ?, ?, ?, ?, 0, 0, 1000.00, 210.00, 1210.00, "received", "40", ?)'
        )->execute([$this->supplierId, $vendorId, $number, $advanceId, $advancePaid, $issue, $issue, $issue, $issue,
            $this->currencyId, $this->userId]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Služba', 1, 'ks', 1000.00, ?, 21.00, 1000.00, 210.00, 1210.00, 0)"
        )->execute([$id, $this->vatRateId]);
        return $id;
    }

    private function amountToPay(int $id): float
    {
        return (float) $this->db->pdo()->query("SELECT amount_to_pay FROM purchase_invoices WHERE id = {$id}")->fetchColumn();
    }

    private function markPaid(int $id, string $date): void
    {
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")->execute([$date, $id]);
    }

    /** @return array{0:string, 1:?string} */
    private function state(int $id): array
    {
        $row = $this->db->pdo()->query("SELECT status, paid_at FROM purchase_invoices WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        return [(string) $row['status'], $row['paid_at'] !== null ? (string) $row['paid_at'] : null];
    }

    private function match(int $txId, int $purchaseInvoiceId): void
    {
        $res = $this->callAction($this->container->get(BankStatementAction::class), 'manualMatch', 'POST', 'admin',
            ['purchase_invoice_id' => $purchaseInvoiceId], ['id' => (string) $txId]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function unmatch(int $txId): void
    {
        $res = $this->callAction($this->container->get(BankStatementAction::class), 'unmatch', 'POST', 'admin',
            [], ['id' => (string) $txId]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    private function rowsFor(array $rows, array $ids): array
    {
        return array_values(array_filter($rows, static fn (array $r): bool => in_array((int) $r['id'], $ids, true)));
    }
}
