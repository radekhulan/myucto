<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\OtherItemRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPaymentsService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Tests\Support\InsertsPayrollPaymentMatch;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Úhrady v balíčku podkladů (#356): stav a doložení úhrady přijatého dokladu a řádky listu
 * „Úhrady" ze stejného výčtu jako účetní doklad PDF. Syntetická data v transakci.
 */
#[Group('integration')]
final class JournalDocumentPaymentsTest extends TestCase
{
    use IsolatedSupplierTrait;
    use InsertsPayrollPaymentMatch;

    private const DATE = '2099-04-15';
    private const PAID_ON = '2099-04-20';
    private const ALL = ['purchase_invoices' => true, 'other_items' => true, 'bank' => true, 'cash' => true];
    private const SUMMARY = JournalDocumentPaymentsService::EVIDENCE_SUMMARY;
    private const MISSING = JournalDocumentPaymentsService::EVIDENCE_MISSING;
    private const DENIED = JournalDocumentPaymentsService::DENIED;

    private Connection $db;
    private ContainerInterface $container;
    private JournalDocumentPaymentsService $service;
    private AccountingDocumentService $accountingDocuments;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $vendor = 0;
    private int $czk = 0;
    private int $eur = 0;
    private int $seq = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = $this->container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->service = $container->get(JournalDocumentPaymentsService::class);
            $this->accountingDocuments = $container->get(AccountingDocumentService::class);
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $source = $this->scalar('SELECT id FROM supplier ORDER BY id LIMIT 1');
        $this->userId = $this->scalar('SELECT id FROM users ORDER BY id LIMIT 1');
        $this->czk = $this->scalar("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1");
        $this->eur = $this->scalar("SELECT id FROM currencies WHERE code = 'EUR' ORDER BY id LIMIT 1");
        if ($source === 0 || $this->userId === 0 || $this->czk === 0 || $this->eur === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user/měny) v DB.');
        }
        $this->db->pdo()->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($this->db->pdo(), $source);
        $seeder->seedForSupplier($this->supplierId);
        $this->vendor = $this->client('Dodavatel Syntetický s.r.o.');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    // ── rozsah úhrady ──────────────────────────────────────────────────────

    public function testBankPaymentInFullPartsAndExcess(): void
    {
        $full = $this->purchase(1000);
        $this->pay($full, -1000);
        $part = $this->purchase(1000);
        $this->pay($part, -300);
        $this->pay($part, -200);
        $over = $this->purchase(1000);
        $this->pay($over, -1200);
        $returned = $this->purchase(1000);
        $this->pay($returned, -1200);
        $this->pay($returned, 200);
        $open = $this->purchase(1000);
        $tiny = $this->purchase(0.80);

        $this->assertState('Uhrazeno', self::SUMMARY, $full);
        $this->assertState('Uhrazeno částečně (500,00 z 1 000,00 CZK)', self::MISSING, $part);
        $this->assertState('Přeplaceno', self::SUMMARY, $over);
        $this->assertState('Uhrazeno', self::SUMMARY, $returned);
        $this->assertState('Neuhrazeno', self::MISSING, $open);
        $this->assertState('Neuhrazeno', self::MISSING, $tiny);
        self::assertSame([1200.0, -200.0], array_column($this->rows($returned), 'amount'));
        self::assertCount(2, $this->rows($part));
        self::assertSame([], $this->rows($open));
    }

    public function testPaidStatusWithoutOrWithIncompletePayment(): void
    {
        $marked = $this->purchase(1000, ['status' => 'paid']);
        $tiny = $this->purchase(0.80, ['status' => 'paid']);
        $short = $this->purchase(1000, ['status' => 'paid']);
        $this->pay($short, -900);
        $haler = $this->purchase(1000, ['status' => 'paid']);
        $this->pay($haler, -999);
        $over = $this->purchase(1000, ['status' => 'paid']);
        $this->pay($over, -998.99);

        $this->assertState('Označeno jako uhrazené bez úhrady', self::MISSING, $marked);
        self::assertSame([['Označeno jako uhrazené bez úhrady', 1000.0]], $this->pairs($marked));
        $this->assertState('Označeno jako uhrazené bez úhrady', self::MISSING, $tiny);
        $this->assertState('Uhrazeno s rozdílem', self::MISSING, $short);
        $this->assertState('Uhrazeno', self::SUMMARY, $haler, 'Zbytek přesně 1 Kč je v toleranci.');
        $this->assertState('Uhrazeno s rozdílem', self::MISSING, $over, 'Zbytek 1,01 Kč už v toleranci není.');
    }

    public function testRoundingBelongsToTheOpenRemainder(): void
    {
        $id = $this->purchase(12467.80, ['rounding' => 0.20]);
        $this->pay($id, -5000);

        $this->assertState('Uhrazeno částečně (5 000,00 z 12 468,00 CZK)', self::MISSING, $id);
    }

    public function testCancelledInvoiceKeepsItsPaymentRows(): void
    {
        $id = $this->purchase(1000, ['status' => 'cancelled']);
        $this->pay($id, -400);

        $this->assertState('Stornováno', '', $id);
        self::assertSame([400.0], array_column($this->rows($id), 'amount'));
    }

    public function testCardReceiptBeforeAndAfterStatementMatch(): void
    {
        $id = $this->purchase(250, ['kind' => 'receipt', 'status' => 'paid']);
        $this->assertState('Označeno jako uhrazené bez úhrady', self::MISSING, $id);

        $this->pay($id, -250, ['card_last4' => '1234', 'counterparty_name' => 'OBCHOD SYNTETICKY']);
        $this->assertState('Uhrazeno', self::SUMMARY, $id);
        self::assertSame('karta •1234', $this->rows($id)[0]['payer']);
        self::assertSame('OBCHOD SYNTETICKY', $this->rows($id)[0]['payee']);
    }

    public function testCreditNoteStates(): void
    {
        $open = $this->purchase(-1000, ['kind' => 'credit_note']);
        $refunded = $this->purchase(-1000, ['kind' => 'credit_note']);
        $this->pay($refunded, 1000, ['counterparty_name' => 'Dodavatel vrací']);
        $part = $this->purchase(-1000, ['kind' => 'credit_note']);
        $this->pay($part, 600);
        $partPaid = $this->purchase(-1000, ['kind' => 'credit_note', 'status' => 'paid']);
        $this->pay($partPaid, 600);
        $extra = $this->purchase(-1000, ['kind' => 'credit_note', 'status' => 'paid']);
        $this->pay($extra, 1200);
        $marked = $this->purchase(-1000, ['kind' => 'credit_note', 'status' => 'paid']);
        $negativeInvoice = $this->purchase(-500);

        $this->assertState('Nevráceno', self::MISSING, $open);
        $this->assertState('Vráceno', self::SUMMARY, $refunded);
        $this->assertState('Vráceno částečně (600,00 z 1 000,00 CZK)', self::MISSING, $part);
        $this->assertState('Vráceno s rozdílem', self::MISSING, $partPaid);
        $this->assertState('Vráceno navíc', self::SUMMARY, $extra);
        $this->assertState('Označeno jako uhrazené bez úhrady', self::MISSING, $marked);
        $this->assertState('Nevráceno', self::MISSING, $negativeInvoice);
        $row = $this->rows($refunded)[0];
        self::assertSame([-1000.0, -1000.0, -1000.0], [$row['amount'], $row['movement_amount'], $row['movement_part']]);
        self::assertSame(['Dodavatel vrací', '1000000005/0100'], [$row['payer'], $row['payee']]);
    }

    public function testCreditNoteOffsetAgainstInvoice(): void
    {
        $invoice = $this->purchase(1000, ['number' => 'PF-Z']);
        $cn = $this->purchase(-300, ['kind' => 'credit_note', 'status' => 'paid', 'number' => 'DB-Z']);
        $this->offsetCreditNote($invoice, $cn, 300);

        $this->assertState('Započteno na fakturu PF-Z', self::SUMMARY, $cn);
        $this->assertState('Uhrazeno částečně (300,00 z 1 000,00 CZK)', self::MISSING, $invoice);
        self::assertSame([['Započteno na fakturu', -300.0]], $this->pairs($cn));
        self::assertSame([['Zápočet dobropisu', 300.0]], $this->pairs($invoice));
        self::assertSame('DB-Z', $this->rows($invoice)[0]['reference']);

        // Započtený i vrácený: oba řádky, žádný „Nevysvětlený rozdíl".
        $this->pay($cn, 300);
        $this->assertState('Vráceno navíc', self::SUMMARY, $cn);
        self::assertSame([['Banka', -300.0], ['Započteno na fakturu', -300.0]], $this->pairs($cn));

        $partial = $this->purchase(-500, ['kind' => 'credit_note']);
        $this->offsetCreditNote($this->purchase(1000), $partial, 200);
        $this->assertState('Vráceno částečně (200,00 z 500,00 CZK)', self::MISSING, $partial);

        $this->pay($partial, 300);
        $this->assertState('Vráceno', self::SUMMARY, $partial, 'Zčásti započteno, zbytek vrácen.');
        $partialPaid = $this->purchase(-500, ['kind' => 'credit_note', 'status' => 'paid']);
        $this->offsetCreditNote($this->purchase(1000), $partialPaid, 200);
        $this->assertState('Vráceno s rozdílem', self::MISSING, $partialPaid);

        $foreign = $this->purchase(-100, ['kind' => 'credit_note', 'currency' => $this->eur, 'rate' => 25]);
        $this->offsetCreditNote($this->purchase(5000, ['number' => 'PF-CZK']), $foreign, 2500);
        $this->assertState('Započteno na fakturu PF-CZK', self::SUMMARY, $foreign);
        $this->pay($foreign, 40, ['currency' => 'EUR']);
        $this->assertState('Započteno na fakturu PF-CZK', self::SUMMARY, $foreign, 'Koruny zápočtu se neodečítají od eur.');
        self::assertSame([['Banka', -40.0], ['Započteno na fakturu', -2500.0]], $this->pairs($foreign));
        self::assertSame([-2500.0, 'CZK'], [$this->rows($foreign)[1]['amount'], $this->rows($foreign)[1]['currency']]);

        $foreignPart = $this->purchase(-100, ['kind' => 'credit_note', 'currency' => $this->eur, 'rate' => 25]);
        $this->offsetCreditNote($this->purchase(5000, ['number' => 'PF-CAST']), $foreignPart, 1000);
        $this->assertState('Započteno na fakturu PF-CAST', self::MISSING, $foreignPart, 'Zápočet 1 000 Kč nedokládá celý dobropis 100 EUR.');
        $this->pay($foreignPart, 60, ['currency' => 'EUR']);
        $this->assertState('Započteno na fakturu PF-CAST', self::SUMMARY, $foreignPart, 'Zbytek je vrácený.');
        $toForeign = $this->purchase(-2500, ['kind' => 'credit_note']);
        $this->offsetCreditNote($this->purchase(200, ['number' => 'PF-EUR', 'currency' => $this->eur, 'rate' => 25]), $toForeign, 100);
        $this->assertState('Započteno na fakturu PF-EUR', self::SUMMARY, $toForeign);
    }

    public function testOffsetAgreementAndSettlementAgainstAccount(): void
    {
        $agreed = $this->purchase(1000, ['status' => 'paid']);
        $this->agreement($agreed, 1000, 'confirmed', 'ZD-1');
        $cancelled = $this->purchase(1000);
        $this->agreement($cancelled, 1000, 'cancelled', 'ZD-2');
        $settled = $this->purchase(1000);
        $this->settle($settled, 1000);

        $this->assertState('Uhrazeno', self::SUMMARY, $agreed);
        $row = $this->rows($agreed)[0];
        self::assertSame(['Zápočtová dohoda', 'ZD-1', 'Naše firma', 'Dodavatel Syntetický s.r.o.', null],
            [$row['channel'], $row['reference'], $row['payer'], $row['payee'], $row['movement_amount']]);
        $this->assertState('Neuhrazeno', self::MISSING, $cancelled);
        self::assertSame([], $this->rows($cancelled));
        $this->assertState('Uhrazeno', self::SUMMARY, $settled);
        self::assertSame([['Zápočet proti účtu', 1000.0]], $this->pairs($settled));
    }

    public function testCoverageOutsideTheEvidenceNamesItsOrigin(): void
    {
        $taken = $this->purchase(1000, ['outside' => 1000, 'status' => 'paid']);
        $imported = $this->purchase(1000, ['outside' => 600]);
        $this->exec('UPDATE purchase_invoices SET idoklad_id = ? WHERE id = ?', [900001, $imported]);

        $this->assertState('Uhrazeno', self::SUMMARY, $taken);
        self::assertSame(['uhrazeno před převzetím do MyÚčta'], $this->rows($taken)[0]['notes']);
        self::assertNull($this->rows($taken)[0]['date']);
        $this->assertState('Uhrazeno částečně (600,00 z 1 000,00 CZK)', self::MISSING, $imported);
        self::assertSame(['uhrazeno ve zdrojovém systému'], $this->rows($imported)[0]['notes']);

        $this->pay($imported, -400);
        $this->assertState('Uhrazeno', self::SUMMARY, $imported);
        self::assertSame([['Banka', 400.0], ['Mimo evidenci', 600.0]], $this->pairs($imported));
    }

    public function testNothingToPayHasNoEvidence(): void
    {
        $this->assertState('Bez částky k úhradě', '', $this->purchase(0));
        $this->assertState('Bez částky k úhradě', '', $this->purchase(0, ['status' => 'paid']));
        $zeroNote = $this->purchase(0, ['kind' => 'credit_note']);
        $this->pay($zeroNote, 100);
        $this->assertState('Vráceno navíc', self::SUMMARY, $zeroNote);
    }

    // ── zálohy ─────────────────────────────────────────────────────────────

    public function testAdvanceLinkedByHeader(): void
    {
        $advance = $this->advance(1000, paid: 1000, number: 'ZF-1');
        $final = $this->purchase(1000, ['advance' => $advance, 'advance_paid' => 1000]);
        $partial = $this->purchase(1500, ['advance' => $this->advance(500, paid: 500), 'advance_paid' => 500]);

        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $final);
        $row = $this->rows($final)[0];
        self::assertSame([null, 1000.0, 'úhrada zálohy ZF-1 (celá)'], [$row['amount'], $row['advance_amount'], $row['notes'][0]]);
        $this->assertState('Uhrazeno částečně (500,00 z 1 500,00 CZK)', self::MISSING, $partial);
        $this->pay($partial, -1000);
        $this->assertState('Uhrazeno', self::SUMMARY, $partial);
        self::assertSame([1000.0, null], array_column($this->rows($partial), 'amount'));
    }

    public function testUnpaidAdvanceIsNotCoverage(): void
    {
        $unpaid = $this->purchase(1000, ['advance' => $this->advance(1000), 'advance_paid' => 1000]);
        $marked = $this->purchase(1000, ['advance' => $this->advance(1000, status: 'paid'), 'advance_paid' => 1000]);
        $part = $this->purchase(1000, ['advance' => $this->advance(1000, paid: 400), 'advance_paid' => 1000]);
        $manual = $this->purchase(1000, ['advance_paid' => 1000]);
        $manualPart = $this->purchase(1000, ['advance_paid' => 300]);
        $this->pay($manualPart, -700);

        $partlyLinked = $this->purchase(1000, ['advance_paid' => 1000]);
        $this->draw($partlyLinked, $this->advance(600, paid: 600), 600);

        $zero = '; na faktuře uhrazeno 0,00 z 0,00 CZK';
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu' . $zero, self::MISSING, $partlyLinked, 'Vazbou je doloženo jen 600 z 1 000.');
        $this->assertState('Záloha neuhrazena' . $zero, self::MISSING, $unpaid);
        $this->assertState('Úhrada zálohy není v MyÚčtu evidovaná' . $zero, self::MISSING, $marked);
        $this->assertState('Záloha uhrazena zčásti' . $zero, self::MISSING, $part);
        $this->assertState('Záloha bez vazby na zálohovou fakturu' . $zero, self::MISSING, $manual, 'Ručně zadaná záloha bez vazby.');
        // Zálohovou fakturu zná jen čerpání z převodu: rozhodnou její úhrady. Vyrovnání v saldokontu je jen účetní.
        $imported = $this->purchase(1000, ['advance_paid' => 1000]);
        $this->importedDraw($imported, $this->advance(1000, paid: 1000), 1000);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $imported);
        $this->exec("UPDATE purchase_advance_deductions SET source = 'saldo' WHERE final_invoice_id = ?", [$imported]);
        $this->assertState('Záloha bez vazby na zálohovou fakturu' . $zero, self::MISSING, $imported, 'Vyrovnání v saldokontu není vazba.');

        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 700,00 z 700,00 CZK', self::MISSING, $manualPart);
    }

    /**
     * Každý převod zapisuje odpočet jinak (Pohoda záporným řádkem, Money jen doplatkem), dvojici
     * ale uloží hlavičkou nebo čerpáním `import`. Rozhodují úhrady té zálohové faktury.
     */
    public function testTakenOverAdvanceIsJudgedByItsPayments(): void
    {
        foreach (['hlavička', 'čerpání', 'hlavička po přenosu firmy', 'čerpání po přenosu firmy'] as $shape) {
            $header = str_starts_with($shape, 'hlavička');
            $make = function (float $rest, int $advance, string $status = 'received') use ($shape, $header): int {
                $final = $this->purchase($rest, ['status' => $status] + ($header ? ['advance' => $advance] : []));
                $this->exec('UPDATE purchase_invoices SET total_vat = 210, total_without_vat = 1000 WHERE id = ?', [$advance]);
                if (!str_contains($shape, 'přenosu')) {
                    $this->takenOver($final);
                } elseif ($header) {
                    $this->ledger($final, 1000); // bez mapy převodu ho prozradí odpočet na 314
                }
                if (!$header) {
                    $this->importedDraw($final, $advance, 1000);
                }
                return $final;
            };
            $paid = fn (): int => $this->advance(1210, paid: 1210, number: 'ZF-P' . ++$this->seq);

            $whole = $make(0, $paid());
            $this->assertState('Uhrazeno zálohou', self::SUMMARY, $whole, $shape);
            self::assertSame([[null, 1210.0]], array_map(static fn (array $r): array => [$r['amount'], $r['advance_amount']], $this->rows($whole)), $shape);
            $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $make(0, $this->advance(1210)), $shape);
            $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $make(0, $this->advance(1210, paid: 1208)), $shape);

            $rest = $make(500, $this->advance(1210, status: 'paid'));
            $this->pay($rest, -500);
            $this->assertState('Úhrada zálohy není v MyÚčtu evidovaná; na faktuře uhrazeno 500,00 z 500,00 CZK', self::MISSING, $rest, $shape);
            $restPaid = $make(500, $paid());
            $this->assertState('Záloha uhrazena; na faktuře uhrazeno 0,00 z 500,00 CZK', self::MISSING, $restPaid, $shape);
            $this->pay($restPaid, -500);
            $this->assertState('Uhrazeno', self::SUMMARY, $restPaid, $shape);
        }
    }

    /** Odpočet na 314, ke kterému převod zálohovou fakturu nenašel (typicky z roku před převodem). */
    public function testTakenOverDeductionWithoutKnownAdvance(): void
    {
        $none = $this->purchase(0);
        $this->takenOver($none);
        $this->ledger($none, 1000);
        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $none);

        $part = $this->purchase(0);
        $this->takenOver($part);
        $this->ledger($part, 1000);
        $this->importedDraw($part, $this->advance(600, paid: 600), 600);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $part);
        // Zbytek přiřadí uživatel v saldokontu.
        $this->settleAdvance($part, $this->advance(400, paid: 400), 400);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $part);

        // I záloha přiřazená v saldokontu musí být zaplacená.
        $unpaid = $this->purchase(0);
        $this->takenOver($unpaid);
        $this->ledger($unpaid, 400);
        $this->settleAdvance($unpaid, $this->advance(400), 400);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $unpaid);

        // Po obnově firmy v jiné instalaci mapa převodu chybí, původ dokládá čerpání z převodu.
        $moved = $this->purchase(0);
        $this->ledger($moved, 1000);
        $this->importedDraw($moved, $this->advance(600, paid: 600), 600);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $moved);
        $movedHeader = $this->purchase(0, ['advance' => $this->advance(600, paid: 600)]);
        $this->ledger($movedHeader, 1000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $movedHeader);

        // Záloha bez DPH v hlavičce, přiřazená jen zčásti, i bez zápisu na 314 (cizí měna).
        $header = $this->purchase(1000, ['advance_paid' => 1000]);
        $this->takenOver($header);
        $this->importedDraw($header, $this->advance(600, paid: 600), 600);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $header);
    }

    /** Co faktura na 314 odečítá, musí mít známou a zaplacenou zálohu, ať ji zaúčtoval převod, nebo uživatel. */
    public function testLedgerDeductionNeedsKnownPaidAdvance(): void
    {
        // Navázaná na neuhrazenou zálohu, kterou neodečítá, a zaplacená celá.
        $linked = $this->purchase(1000, ['advance' => $this->advance(500)]);
        $this->pay($linked, -1000);
        $this->assertState('Uhrazeno', self::SUMMARY, $linked);
        $this->ledger($linked, 300);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 1 000,00 z 1 000,00 CZK', self::MISSING, $linked);

        $unknown = $this->purchase(1000);
        $this->pay($unknown, -1000);
        $entry = $this->ledger($unknown, 300);
        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 1 000,00 z 1 000,00 CZK', self::MISSING, $unknown);
        // Přiřazení v saldokontu ji doplní.
        $this->settleAdvance($unknown, $this->advance(300, paid: 300), 300);
        $this->assertState('Uhrazeno', self::SUMMARY, $unknown);
        self::assertCount(2, $this->rows($unknown));

        // Po stornu zápisu faktura nic neodečítá a přiřazení ze saldokonta neplatí.
        $this->exec('UPDATE journal_entries SET reversed_by = ? WHERE id = ?', [$this->ledger($this->purchase(1), 1), $entry]);
        $this->assertState('Uhrazeno', self::SUMMARY, $unknown);
        self::assertCount(1, $this->rows($unknown));

        // Druhá záloha přiřazená v saldokontu vedle zálohy z hlavičky.
        $both = $this->purchase(0, ['advance' => $this->advance(600, paid: 600)]);
        $this->ledger($both, 1000);
        $this->settleAdvance($both, $this->advance(400), 400);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $both);
    }

    public function testLedgerDeductionOfForeignCurrencyInvoice(): void
    {
        $eur = ['currency' => $this->eur, 'rate' => 25];
        $advance = function (float $paid) use ($eur): int {
            $id = $this->purchase(100, ['kind' => 'advance'] + $eur);
            if ($paid > 0) {
                $this->pay($id, -$paid, ['currency' => 'EUR']);
            }
            return $id;
        };
        $final = function (array $o = []) use ($eur): int {
            $id = $this->purchase(100, $o + $eur);
            $this->pay($id, -100, ['currency' => 'EUR']);
            return $id;
        };

        $unknown = $final();
        $this->ledger($unknown, 2500);
        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 100,00 z 100,00 EUR', self::MISSING, $unknown);

        $part = $final();
        $this->ledger($part, 5000);
        $this->importedDraw($part, $advance(100), 2450);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 100,00 z 100,00 EUR', self::MISSING, $part);

        // Zápis na 314 nese kurz zálohy, malý kurzový rozdíl není neznámá záloha.
        $rate = $final();
        $this->ledger($rate, 2500);
        $this->importedDraw($rate, $advance(100), 2450);
        $this->assertState('Uhrazeno', self::SUMMARY, $rate);
        $visible = $this->purchase(100, ['advance_paid' => 100] + $eur);
        $this->importedDraw($visible, $advance(100), 2450);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $visible);
        $this->ledger($visible, 5000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 EUR', self::MISSING, $visible);

        foreach ([[100.0, 'Uhrazeno', self::SUMMARY], [0.0, 'Záloha neuhrazena; na faktuře uhrazeno 100,00 z 100,00 EUR', self::MISSING]] as [$paid, $state, $evidence]) {
            $header = $final(['advance' => $advance($paid)]);
            $this->ledger($header, 2500);
            $this->assertState($state, $evidence, $header);
        }
        $known = $this->purchase(100, ['advance' => $advance(100), 'advance_paid' => 100] + $eur);
        $this->ledger($known, 5000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 EUR', self::MISSING, $known);
        $more = $final(['advance' => $advance(100)]);
        $this->ledger($more, 5000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 100,00 z 100,00 EUR', self::MISSING, $more);
    }

    /** Převod účtuje zálohu na majetek na 05x; bez mapy převodu ji prozradí zápis nebo nulová faktura s vazbou. */
    public function testAdvanceOutsideAccount314(): void
    {
        foreach (['051', '052', '053', '151', '152', '153'] as $account) {
            $asset = $this->purchase(500);
            $this->pay($asset, -500);
            $this->ledger($asset, 1000, $account);
            $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 500,00 z 500,00 CZK', self::MISSING, $asset, $account);
        }

        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $this->purchase(0, ['advance' => $this->advance(1210)]));
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $this->purchase(0, ['advance' => $this->advance(1210, paid: 1210)]));
    }

    /** Zápis odečítá víc, než ví doklad: odpočtový řádek ani částka v hlavičce zbytek nezakryjí. */
    public function testLedgerDeductsMoreThanTheDocumentKnows(): void
    {
        $line = $this->purchase(0);
        $this->deductionLine($line, $this->advance(300, paid: 300), -300);
        $this->ledger($line, 1000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $line);

        $header = $this->purchase(600, ['advance' => $this->advance(600, paid: 600), 'advance_paid' => 600]);
        $this->ledger($header, 1000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $header);

        // Zápis do výše úhrad navázané zálohy je doložený, i když faktura uvádí méně: stejně
        // vypadá záloha doplacená až po navázání a z částek se to odlišit nedá.
        $partial = $this->purchase(3000, ['advance' => $this->advance(5000, paid: 5000), 'advance_paid' => 400]);
        $this->ledger($partial, 1400);
        $this->pay($partial, -2600);
        $this->assertState('Uhrazeno', self::SUMMARY, $partial);

        // V korunách se kurz neuplatní, proto se pozná i malá neznámá část.
        $small = $this->purchase(3000, ['advance' => $this->advance(1000, paid: 1000), 'advance_paid' => 1000]);
        $this->ledger($small, 1200);
        $this->pay($small, -2000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 2 000,00 z 2 000,00 CZK', self::MISSING, $small);

        // Hlavička vyšší než zaplacená zálohová faktura: přebytek je záloha bez vazby.
        $over = $this->purchase(1400, ['advance' => $this->advance(1000, paid: 1000), 'advance_paid' => 1400]);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $over);
        $this->ledger($over, 1400);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $over);

        // Neznámá záloha bez DPH v hlavičce vedle známé z převodu, obě ve stejném zápisu.
        $mixed = $this->purchase(400, ['advance_paid' => 400]);
        $this->ledger($mixed, 1400);
        $this->importedDraw($mixed, $this->advance(1000, paid: 1000), 1000);
        $this->assertState('Část zálohy bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $mixed);
    }

    /** Vazba hlavičkou čerpá zálohu nejvýš do částky faktury, u záporné faktury nic. */
    public function testSharedAdvanceIsDrawnUpToTheInvoiceTotal(): void
    {
        $advance = $this->advance(1000, paid: 1000);
        $header = $this->purchase(600, ['advance' => $advance, 'advance_paid' => 1000]);
        $other = $this->purchase(400, ['advance_paid' => 400]);
        $this->draw($other, $advance, 400);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $other);
        $this->assertState('Přeplaceno', self::SUMMARY, $header);

        $short = $this->advance(1000, paid: 500);
        $this->purchase(-500, ['advance' => $short, 'advance_paid' => 300]);
        $this->draw($this->purchase(400, ['advance_paid' => 400]), $short, 400);
        $second = $this->purchase(400, ['advance_paid' => 400]);
        $this->draw($second, $short, 400);
        $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $second);
    }

    public function testCreditNoteLinkedToNegativeAdvance(): void
    {
        $advance = $this->advance(-1000);
        $this->pay($advance, 1000);
        $note = $this->purchase(-1000, ['kind' => 'credit_note', 'advance' => $advance, 'advance_paid' => -1000]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $note);
        $open = $this->purchase(-1000, ['kind' => 'credit_note', 'advance' => $this->advance(-1000), 'advance_paid' => -1000]);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $open);
    }

    public function testChartWithoutAdvanceAccount(): void
    {
        $id = $this->purchase(1000);
        $this->pay($id, -1000);
        $this->exec("DELETE FROM chart_of_accounts WHERE supplier_id = ? AND account_code REGEXP '^(314|051|052|053|151|152|153)'", [$this->supplierId]);
        $this->assertState('Uhrazeno', self::SUMMARY, $id);
    }

    public function testTakenOverInvoiceWithKnownDrawnAmount(): void
    {
        // Čerpaná částka je v hlavičce: stačí, že ji úhrady zálohy kryjí.
        $visible = $this->purchase(800, ['advance' => $this->advance(1000, paid: 800), 'advance_paid' => 800]);
        $this->takenOver($visible);
        $this->ledger($visible, 800);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $visible);

        // Odpočtový řádek má vazbu na zálohu, i když ji čerpání po dvojicích nevidí.
        $line = $this->purchase(0);
        $this->takenOver($line);
        $this->ledger($line, 300);
        $this->deductionLine($line, $this->advance(300, paid: 300), -300);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $line);
    }

    /**
     * Převzatá eurová faktura už po odpočtu 1 195 z 1 210 EUR: odpočet kryje záloha uhrazená aspoň do 1 195 EUR
     * a zbytek 15 EUR je volný, stejně jako v detailu zálohy.
     */
    public function testForeignDeductionIsReadFromTakenOverEntry(): void
    {
        $eur = ['currency' => $this->eur, 'rate' => 25];
        foreach ([[1210, 15.0, true], [1195, 0.0, true], [1180, 0.0, false]] as [$paid, $remaining, $covered]) {
            $advance = $this->purchase(1210, ['kind' => 'advance', 'status' => $paid === 1210 ? 'paid' : 'received'] + $eur);
            $this->pay($advance, -$paid, ['currency' => 'EUR']);
            $final = $this->purchase(1210, ['advance' => $advance] + $eur);
            $this->takenOver($final);
            $this->takenOverEntry($final, 1210, 1195, 25);

            $this->assertState(($covered ? 'Záloha uhrazena' : 'Záloha uhrazena zčásti') . '; na faktuře uhrazeno 0,00 z 1 210,00 EUR', self::MISSING, $final, "uhrazeno {$paid}");
            $row = $this->db->pdo()->query("SELECT id, status, total_with_vat, paid_amount_invoice_ccy, document_kind FROM purchase_invoices WHERE id = {$advance}")->fetch(\PDO::FETCH_ASSOC);
            $balance = (new \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw($this->db))->balance($this->supplierId, $row);
            self::assertSame([1195.0, $remaining], [$balance['drawn'], $balance['remaining']], "uhrazeno {$paid}");
        }
    }

    /** Doložený odpočet převzaté faktury: balíček říká totéž co částka k úhradě a otevřený závazek v saldokontu. */
    public function testDocumentedDeductionMatchesAmountToPayAndLedger(): void
    {
        foreach (['CZK' => 1, 'EUR' => 25] as $code => $rate) {
            foreach (['doplatek' => [500, 0], 'plná cena' => [1695, 1195]] as $shape => [$total, $header]) {
                $case = $code . ' ' . $shape;
                $o = ['currency' => $code === 'EUR' ? $this->eur : $this->czk, 'rate' => $rate];
                $advance = $this->purchase(1210, ['kind' => 'advance', 'status' => 'paid'] + $o);
                $this->pay($advance, -1210, ['currency' => $code]);
                $final = $this->purchase($total, ['advance' => $advance, 'advance_paid' => $header] + $o);
                $this->takenOver($final);
                $this->takenOverEntry($final, 500, 1195, $rate);

                $this->assertState($header === 0 ? "Záloha uhrazena; na faktuře uhrazeno 0,00 z 500,00 {$code}" : "Uhrazeno částečně (1 195,00 z 1 695,00 {$code})", self::MISSING, $final, $case);
                $repo = $this->container->get(PurchaseInvoiceRepository::class);
                $detail = $repo->find($final, $this->supplierId);
                self::assertSame([500.0, false], [(float) $detail['amount_to_pay'], $detail['source_deduction_unverified']], $case);
                self::assertSame(500.0 * $rate, $this->openPayable($final), $case);
                self::assertSame(15.0, (new PurchaseAdvanceDraw($this->db))->balance($this->supplierId, $repo->find($advance, $this->supplierId))['remaining'], $case);

                $this->pay($final, -500, ['currency' => $code]);
                $this->assertState('Uhrazeno', self::SUMMARY, $final, $case . ', doplaceno');
            }
        }
    }

    /** Navázaná záloha zaplacená jen zčásti: chybí její úhrada, ne vazba. */
    public function testPartlyPaidDocumentedDeductionNamesTheMissingPayment(): void
    {
        foreach (['doplatek' => [500, 0, '500,00'], 'plná cena' => [1710, 800, '910,00']] as $shape => [$total, $header, $open]) {
            $advance = $this->advance(1210, paid: 800);
            $final = $this->purchase($total, ['advance' => $advance, 'advance_paid' => $header]);
            $this->takenOver($final);
            $this->takenOverEntry($final, 500, 1210, 1);
            $this->assertState("Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z {$open} CZK", self::MISSING, $final, $shape);
            // Zápis odečetl celou zálohu hned, faktura v plné ceně ji odečítá až uhrazenou.
            self::assertSame(500.0, $this->openPayable($final), $shape);
        }
    }

    /** Fakturu, u které detail žádá kontrolu částky k úhradě, balíček nesmí vydávat za doloženou. */
    public function testUnverifiedDeductionIsNotEvidence(): void
    {
        foreach ([
            'EUR bez částek v měně, odečteno podruhé' => ['EUR', 1210, 1210, 1210, false, null, true],
            'daňový doklad, odečteno podruhé' => ['CZK', 500, 500, 500, true, null, true],
            'daňový doklad, plná cena' => ['CZK', 1710, 500, 0, true, null, true],
            // Detail bere ruční částku jako rozhodnutí uživatele, závazek v deníku ale zůstává otevřený.
            'ruční částka proti zápisu' => ['CZK', 500, 500, 500, false, 'manual', false],
            'ruční částka nižší než odpočet' => ['CZK', 1710, 500, 1000, false, 'manual', false],
            'ruční celá záloha místo 1 195 EUR' => ['EUR', 1695, 500, 1210, false, 'manual', false],
        ] as $case => [$code, $total, $payable, $header, $taxed, $origin, $warned]) {
            $rate = $code === 'EUR' ? 25 : 1;
            $o = ['currency' => $code === 'EUR' ? $this->eur : $this->czk, 'rate' => $rate];
            $advance = $this->purchase(1210, ['kind' => 'advance', 'status' => 'paid'] + $o);
            $this->pay($advance, -1210, ['currency' => $code]);
            if ($taxed) $this->purchase(1210, ['kind' => 'tax_document', 'parent' => $advance]);
            $final = $this->purchase($total, ['advance' => $advance, 'advance_paid' => $header] + $o);
            $this->exec('UPDATE purchase_invoices SET advance_paid_amount_source = ? WHERE id = ?', [$origin, $final]);
            $this->takenOver($final);
            $this->takenOverEntry($final, $payable, $total === 1710 ? 1210 : 1195, $rate, inCurrency: false);

            $open = number_format($total - $header, 2, ',', ' ');
            $this->assertState("Odpočet zálohy zápis nedokládá; na faktuře uhrazeno 0,00 z {$open} {$code}", self::MISSING, $final, $case);
            self::assertSame($warned, $this->container->get(PurchaseInvoiceRepository::class)->find($final, $this->supplierId)['source_deduction_unverified'], $case);
            self::assertSame((float) $payable * $rate, $this->openPayable($final), $case);
        }
        // Ruční částka, kterou zápis jen nedokládá, zůstává ověřená uživatelem.
        $o = ['currency' => $this->eur, 'rate' => 25];
        $advance = $this->purchase(1210, ['kind' => 'advance', 'status' => 'paid'] + $o);
        $this->pay($advance, -1210, ['currency' => 'EUR']);
        $final = $this->purchase(1710, ['advance' => $advance, 'advance_paid' => 1210] + $o);
        $this->exec("UPDATE purchase_invoices SET advance_paid_amount_source = 'manual' WHERE id = ?", [$final]);
        $this->takenOver($final);
        $this->takenOverEntry($final, 500, 1210, 25, inCurrency: false);
        $this->assertState('Uhrazeno částečně (1 210,00 z 1 710,00 EUR)', self::MISSING, $final);
    }

    /** Vazba z převodu, kterou zápis faktury neodečítá, fakturu jen doprovází: neuhrazená záloha její úhradu nezpochybní. */
    public function testLinkWithoutSourceDeductionDoesNotAffectPayment(): void
    {
        $final = $this->purchase(1210, ['advance' => $this->advance(1210), 'status' => 'paid']);
        $this->pay($final, -1210);
        $this->takenOver($final);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 1 210,00 z 1 210,00 CZK', self::MISSING, $final, 'bez zápisu zálohu odečíst mohl');
        $this->takenOverEntry($final, 1210, 0, 1);
        $this->assertState('Uhrazeno', self::SUMMARY, $final);

        // Totéž u převzatého dokladu, který zaúčtovalo až MyÚčto. Úhrada zálohy k němu nepatří ani na listu.
        $final = $this->purchase(1210, ['advance' => $this->advance(1210, paid: 1210), 'status' => 'paid']);
        $this->pay($final, -1210);
        $this->takenOver($final);
        $this->ledger($final, 1210, '321');
        $this->assertState('Uhrazeno', self::SUMMARY, $final);
        self::assertSame([null], array_column($this->service->build($this->supplierId, [$this->doc($final)], self::ALL, 'Naše firma')['rows'], 'advance_amount'));

        // Odečítá-li ji hlavička, zůstává v deníku otevřený závazek, který na faktuře není vidět.
        foreach ([[400, 810], [1210, 0]] as [$header, $paid]) {
            $final = $this->purchase(1210, ['advance' => $this->advance(1210, paid: 1210), 'advance_paid' => $header]);
            if ($paid > 0) $this->pay($final, -$paid);
            $this->takenOver($final);
            $this->takenOverEntry($final, 1210, 0, 1);
            $this->assertState('Odpočet zálohy zápis nedokládá; na faktuře uhrazeno ' . $paid . ',00 z ' . $paid . ',00 CZK', self::MISSING, $final);
        }
    }

    /** Záloha zaplacená jen do výše odpočtu ho kryje, ať je čerpání zapsané jakkoli. */
    public function testAdvancePaidUpToTheDeductionCoversIt(): void
    {
        $state = fn (int $final): array => array_values($this->service->build($this->supplierId, [$this->doc($final)], self::ALL, 'Naše firma')['columns'][0]);
        $covered = ['Uhrazeno zálohou', self::SUMMARY];
        $short = ['Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING];
        foreach (['převod', 'saldokonto', 'hlavička bez částky'] as $shape) {
            $make = function (float $paid, float $rest = 0.0) use ($shape): array {
                $advance = $this->advance(1000, paid: $paid);
                $final = $this->purchase($rest, $shape === 'hlavička bez částky' ? ['advance' => $advance] : []);
                $this->ledger($final, 800);
                match ($shape) {
                    'převod' => $this->importedDraw($final, $advance, 800),
                    'saldokonto' => $this->settleAdvance($final, $advance, 800),
                    default => null,
                };
                return [$final, $advance];
            };
            [$final, $advance] = $make(800);
            self::assertSame($covered, $state($final), $shape);
            self::assertSame($short, $state($make(700)[0]), $shape . ', úhrady odpočet nekryjí');
            self::assertSame(['Záloha uhrazena; na faktuře uhrazeno 0,00 z 500,00 CZK', self::MISSING], $state($make(800, 500)[0]), $shape . ', doplatek');

            // Doklad s DPH bez DDKP: na 314 může být jen základ.
            $this->exec('UPDATE purchase_invoices SET total_vat = 10 WHERE id = ?', [$advance]);
            self::assertSame($short, $state($final), $shape . ', DPH bez DDKP');
            $this->exec("UPDATE purchase_invoices SET vat_deduction = 'none' WHERE id = ?", [$advance]);
            self::assertSame($covered, $state($final), $shape . ', bez nároku na odpočet');

            // DDKP daň dokládá: s ní musí úhrady stačit na celou odečtenou částku.
            $taxDocument = $this->purchase(900, ['kind' => 'tax_document', 'parent' => $advance]);
            $this->exec('UPDATE purchase_invoices SET total_vat = 100 WHERE id = ?', [$taxDocument]);
            self::assertSame($short, $state($final), $shape . ', daň z DDKP nad úhradami');
            $this->pay($advance, -100);
            self::assertSame($covered, $state($final), $shape . ', daň z DDKP uhrazená');

            // Tutéž zálohu čerpá i jiná faktura, stornovaná ne.
            $other = $this->purchase(0);
            $this->importedDraw($other, $advance, 50);
            self::assertSame($short, $state($final), $shape . ', čerpá i jiná faktura');
            $this->exec("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?", [$other]);
            self::assertSame($covered, $state($final), $shape . ', jiná faktura stornovaná');
        }

        // Dvě zálohy bez DPH: hlavička nese součet, čerpání jde po zálohách.
        $two = $this->purchase(1300, ['advance_paid' => 1300]);
        $this->takenOver($two);
        $this->ledger($two, 1300);
        $this->importedDraw($two, $this->advance(1000, paid: 800), 800);
        $this->importedDraw($two, $this->advance(500, paid: 500), 500);
        self::assertSame($covered, $state($two));

        // Čerpání eurové zálohy jen v korunách: odečtená část v eurech není známá, s ní rozhodnou úhrady.
        $foreign = $this->purchase(1000, ['kind' => 'advance', 'currency' => $this->eur, 'rate' => 25]);
        $this->pay($foreign, -800, ['currency' => 'EUR']);
        $final = $this->purchase(0, ['currency' => $this->eur, 'rate' => 25]);
        $this->ledger($final, 20000);
        $this->importedDraw($final, $foreign, 20000);
        self::assertSame('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 EUR', $state($final)[0]);
        $this->exec('UPDATE purchase_advance_deductions SET amount_foreign = 800 WHERE final_invoice_id = ?', [$final]);
        self::assertSame($covered, $state($final));
    }

    /** Kde na účtu záloh nemůže chybět daň, stačí i u dokladu s DPH úhrada do výše odpočtu. */
    public function testTaxIsMissingOnlyWhereTheCompanyClaimsIt(): void
    {
        $state = fn (int $final): string => $this->service->build($this->supplierId, [$this->doc($final)], self::ALL, 'Naše firma')['columns'][0]['payment'];
        $short = 'Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK';
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, '2000-01-01', true);
        $advance = $this->advance(1000, paid: 800);
        $final = $this->purchase(0);
        $this->ledger($final, 800);
        $this->importedDraw($final, $advance, 800);
        self::assertSame('Uhrazeno zálohou', $state($final));

        // Daň jen na řádku konečné faktury; přenesená povinnost má sazbu, ale daň žádnou.
        $rate = $this->scalar('SELECT id FROM vat_rates ORDER BY id LIMIT 1');
        $this->exec("INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, 'Položka', 1, 'ks', 0, ?, 21, 0, 0, 0, 0)", [$final, $rate]);
        self::assertSame('Uhrazeno zálohou', $state($final), 'přenesená povinnost');
        $this->exec('UPDATE purchase_invoice_items SET total_vat = 21 WHERE purchase_invoice_id = ?', [$final]);
        self::assertSame($short, $state($final), 'plátce bez DDKP');

        // DDKP jen k první splátce: základ odpočtu nepokrývá.
        $taxDocument = $this->purchase(605, ['kind' => 'tax_document', 'parent' => $advance]);
        $this->exec('UPDATE purchase_invoices SET total_vat = 105 WHERE id = ?', [$taxDocument]);
        $this->pay($advance, -170);
        self::assertSame($short, $state($final), 'neúplný DDKP');

        // Neplátci daň zůstává v částce a DDKP se mu neúčtuje.
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, '2000-01-01', false);
        $this->exec('UPDATE purchase_invoices SET total_with_vat = 700, total_vat = 121.49 WHERE id = ?', [$taxDocument]);
        self::assertSame('Uhrazeno zálohou', $state($final), 'neplátce s DDKP');
        $this->exec('DELETE FROM purchase_invoices WHERE id = ?', [$taxDocument]);
        self::assertSame('Uhrazeno zálohou', $state($final), 'neplátce');
    }

    /** Sdílená záloha má u všech svých faktur stejný verdikt, ať je v balíčku kterákoli. */
    public function testSharedAdvanceHasOneVerdict(): void
    {
        $verdict = fn (int $final): string => explode(';', $this->service->build($this->supplierId, [$this->doc($final)], self::ALL, 'Naše firma')['columns'][0]['payment'])[0];
        // První fakturu váže převod hlavičkou bez částky, druhou řádkem čerpání.
        foreach ([[700.0, 'Záloha uhrazena zčásti'], [800.0, 'Uhrazeno zálohou']] as [$paid, $expected]) {
            $advance = $this->advance(1000, paid: $paid);
            $first = $this->purchase(0, ['advance' => $advance]);
            $second = $this->purchase(0);
            foreach ([$first, $second] as $final) {
                $this->takenOver($final);
                $this->ledger($final, 400);
            }
            $this->importedDraw($second, $advance, 400);
            self::assertSame([$expected, $expected], [$verdict($first), $verdict($second)]);
        }
        // Faktura bez zápisu (převzatá, nebo bez částky): kolik odečetla, evidence neříká.
        foreach ([[500, true], [0, false]] as [$total, $takenOver]) {
            $unknown = $this->advance(1000, paid: 900);
            $blank = $this->purchase($total, ['advance' => $unknown]);
            if ($takenOver) {
                $this->takenOver($blank);
            }
            $known = $this->purchase(0);
            $this->ledger($known, 400);
            $this->importedDraw($known, $unknown, 400);
            self::assertSame(['Záloha uhrazena zčásti', 'Záloha uhrazena zčásti'], [$verdict($blank), $verdict($known)]);
        }
        // Převzatá faktura odečítá i zálohu, kterou evidence nezná; totéž u součtu vyššího než celá záloha.
        foreach ([[600, 1000, 300, 'Část zálohy bez vazby na zálohovou fakturu', 'Uhrazeno zálohou'], [1000, 600, 1000, 'Záloha uhrazena zčásti', 'Záloha uhrazena zčásti']]
            as [$total, $deducted, $drawn, $expectedFirst, $expectedSecond]) {
            $advance = $this->advance($total, paid: $total);
            $first = $this->purchase(0, ['advance' => $advance]);
            $this->takenOver($first);
            $this->ledger($first, $deducted);
            $second = $this->purchase($drawn, ['advance_paid' => $drawn]);
            $this->draw($second, $advance, $drawn);
            self::assertSame([$expectedFirst, $expectedSecond], [$verdict($first), $verdict($second)]);
        }
        // Hlavička první faktury vyšší než úhrady zálohy.
        $advance = $this->advance(1000, paid: 900);
        $first = $this->purchase(800, ['advance' => $advance, 'advance_paid' => 1000]);
        $second = $this->purchase(0);
        $this->ledger($second, 100);
        $this->importedDraw($second, $advance, 100);
        self::assertSame(['Záloha uhrazena zčásti', 'Záloha uhrazena zčásti'], [$verdict($first), $verdict($second)]);

        // První navázaná v aplikaci, druhá přes Vyrovnat; platba na druhou chybí.
        $advance = $this->advance(1000, paid: 600);
        $first = $this->purchase(600, ['advance' => $advance, 'advance_paid' => 600]);
        $second = $this->purchase(0);
        $entry = $this->ledger($second, 400);
        $this->settleAdvance($second, $advance, 400);
        self::assertSame(['Záloha uhrazena zčásti', 'Záloha uhrazena zčásti'], [$verdict($first), $verdict($second)]);
        // Po stornu zápisu druhá faktura nečerpá.
        $this->exec('UPDATE journal_entries SET reversed_by = ? WHERE id = ?', [$this->ledger($this->purchase(1), 1), $entry]);
        self::assertSame('Uhrazeno zálohou', $verdict($first));
    }

    /** Daň z DDKP, kterou nese odpočtový řádek jedné faktury, se k čerpání druhé nepřičítá znovu. */
    public function testSharedAdvanceCountsTaxOnce(): void
    {
        $verdict = fn (int $final): string => explode(';', $this->service->build($this->supplierId, [$this->doc($final)], self::ALL, 'Naše firma')['columns'][0]['payment'])[0];
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, '2000-01-01', true);
        // Odpočet s daní 605 a na 314 základ 500 (605 s daní), popřípadě 200 (242 s daní).
        foreach ([[500.0, 1210.0, 'Uhrazeno zálohou'], [200.0, 850.0, 'Uhrazeno zálohou'], [200.0, 840.0, 'Záloha uhrazena zčásti']] as [$base, $paid, $expected]) {
            foreach (['import', 'saldo'] as $source) {
                foreach ([true, false] as $byLine) {
                    $advance = $this->advance(1210, paid: $paid);
                    $taxDocument = $this->purchase(1210, ['kind' => 'tax_document', 'parent' => $advance]);
                    $this->exec('UPDATE purchase_invoices SET total_vat = 210 WHERE id = ?', [$taxDocument]);
                    $posted = $this->purchase(0);
                    $this->ledger($posted, $base);
                    $source === 'import' ? $this->importedDraw($posted, $advance, $base) : $this->settleAdvance($posted, $advance, $base);
                    $linked = $byLine ? $this->purchase(0) : $this->purchase(605, ['advance' => $advance, 'advance_paid' => 605]);
                    if ($byLine) {
                        $this->draw($linked, $advance, 500);
                        $this->deductionLine($linked, $advance, -605);
                        $this->exec('UPDATE purchase_invoice_items SET total_vat = -105 WHERE purchase_invoice_id = ?', [$linked]);
                    }
                    self::assertSame([$expected, $expected], [$verdict($posted), $verdict($linked)], "{$source}, základ {$base}, uhrazeno {$paid}, řádkem " . (int) $byLine);
                }
            }
        }
    }

    /** Faktura mimo balíček, která čerpá ještě jinou zálohu, výsledek nemění, ať je v balíčku, nebo ne. */
    public function testVerdictDoesNotDependOnThePackage(): void
    {
        foreach ([['CZK', $this->czk, 1.0, 1.0], ['EUR', $this->eur, 25.0, 26.0]] as [$code, $currency, $rate, $paidRate]) {
            $make = fn (float $total, array $o = []): int => $this->purchase($total, $o + ['currency' => $currency, 'rate' => $rate]);
            $shared = $make(1000, ['kind' => 'advance']);
            $this->pay($shared, -600, ['currency' => $code]);
            $other = $make(600, ['kind' => 'advance']);
            $this->pay($other, -600, ['currency' => $code]);
            $first = $make(500, ['advance' => $shared, 'advance_paid' => 500]);
            // Jiná záloha kryje celou fakturu, na sdílenou zbyla nula.
            $outside = $make(600, ['advance' => $other, 'advance_paid' => 600]);
            $this->draw($outside, $shared, 0);
            $this->ledger($outside, 600 * $paidRate);
            foreach ([[$first], [$first, $outside]] as $package) {
                self::assertSame('Uhrazeno zálohou', $this->service->build($this->supplierId, array_map($this->doc(...), $package), self::ALL, 'Naše firma')['columns'][0]['payment'], $code . ' ' . count($package));
            }
        }
        // Nedoplacená sdílená záloha se týká jen faktury, která ji čerpá.
        $shared = $this->advance(1000, paid: 100);
        $first = $this->purchase(500, ['advance' => $shared, 'advance_paid' => 500]);
        $outside = $this->purchase(600, ['advance' => $this->advance(600, paid: 600), 'advance_paid' => 600]);
        $this->draw($outside, $shared, 0);
        $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $first);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $outside);
        $this->exec('UPDATE purchase_invoices SET total_without_vat = 900, total_with_vat = 900 WHERE id = ?', [$outside]);
        $this->assertState('Uhrazeno částečně (600,00 z 900,00 CZK)', self::MISSING, $outside);
        $this->pay($outside, -300);
        $this->assertState('Uhrazeno', self::SUMMARY, $outside, 'Doplatek je zaplacený.');
        // Odpočet, který nejde rozdělit mezi dvě zálohy bez částky.
        $shared = $this->advance(1000, paid: 600);
        $first = $this->purchase(500, ['advance' => $shared, 'advance_paid' => 500]);
        $outside = $this->purchase(300, ['advance' => $this->advance(300, paid: 300)]);
        $this->draw($outside, $shared, 0);
        $this->ledger($outside, 50);
        self::assertStringStartsWith('Záloha uhrazena zčásti', $this->service->build($this->supplierId, [$this->doc($first)], self::ALL, 'Naše firma')['columns'][0]['payment']);
    }

    /** Od čerpání sdílené zálohy se odečte přesně to, co opravné doklady v zápisu vrátily. */
    public function testReturnedDeductionReducesTheDraw(): void
    {
        $covered = 'Uhrazeno zálohou';
        $short = 'Záloha uhrazena zčásti';
        $draw = function (int $advance, float $amount, array $o = []): int {
            $final = $this->purchase(0, $o);
            $this->ledger($final, $amount);
            $this->importedDraw($final, $advance, $amount);
            return $final;
        };
        $return = function (float $amount, array $o, float $total = 0.0): int {
            $note = $this->purchase($total, ['kind' => 'credit_note'] + $o);
            $this->flip($this->ledger($note, $amount));
            return $note;
        };
        $verdicts = fn (int ...$finals): array => array_map(fn (int $final): string => explode(';', $this->service->build($this->supplierId, [$this->doc($final)], self::ALL, 'Naše firma')['columns'][0]['payment'])[0], $finals);

        // Vrácená část uvolní zálohu další faktuře právě o tolik; stejně zčásti zaplacenou zálohu do výše úhrad.
        foreach ([[1000, 1000, 400, 400, $covered], [1000, 1000, 400, 500, $short], [800, 800, 800, 800, $covered], [700, 800, 800, 700, $short]] as [$paid, $first, $returned, $second, $expected]) {
            $advance = $this->advance(1000, paid: $paid);
            $a = $draw($advance, $first);
            $return($returned, ['parent' => $a]);
            self::assertSame([$expected, $expected], $verdicts($a, $draw($advance, $second)), "{$paid}, {$first}, {$returned}, {$second}");
        }

        // Dobropis nese vlastní řádek čerpání: směr určuje jeho zápis, vrácení se nepočítá dvakrát.
        foreach ([[1000, $covered], [1500, $short]] as [$second, $expected]) {
            $advance = $this->advance(1000, paid: 1000);
            $a = $draw($advance, 1000);
            $note = $return(1000, ['parent' => $a]);
            $this->importedDraw($note, $advance, 1000);
            $others = array_map(fn (int $part): int => $draw($advance, $part), $second === 1000 ? [1000] : [1000, 500]);
            self::assertSame(array_fill(0, 1 + count($others), $expected), $verdicts($a, ...$others));
        }
        $advance = $this->advance(1000, paid: 1000);
        $a = $draw($advance, 600);
        $drawing = $this->purchase(0, ['kind' => 'credit_note']);
        $this->ledger($drawing, 500);
        $this->importedDraw($drawing, $advance, 500);
        self::assertSame([$short], $verdicts($a), 'Dobropis, který zálohu opravdu čerpá.');

        // Část vedená jako čerpání faktura × dobropis už v čerpání zálohy chybí.
        $advance = $this->advance(1000, paid: 1000);
        $a = $this->purchase(0);
        $this->ledger($a, 1000);
        $this->importedDraw($a, $advance, 600);
        $this->importedDraw($a, $return(400, ['parent' => $a]), 400);
        self::assertSame([$short, $short], $verdicts($a, $draw($advance, 500)));
        // Dobropis bez částky k vrácení sám nic nezaplatil.
        $unknown = 'Část zálohy bez vazby na zálohovou fakturu';
        $noAdvance = 'Záloha bez vazby na zálohovou fakturu';
        self::assertSame([$noAdvance], $verdicts($draw($return(400, []), 400)));
        $a = $this->purchase(0);
        $this->ledger($a, 400);
        $this->importedDraw($a, $return(400, ['parent' => $a]), 400);
        self::assertSame([$noAdvance], $verdicts($a));
        // Vlastní opravný doklad započtený na fakturu úhradu dokládá, započtený jen zčásti ne.
        foreach (['credit_note', 'invoice'] as $kind) {
            foreach ([[500, 'Uhrazeno'], [300, $noAdvance]] as [$offset, $expected]) {
                $a = $this->purchase(500);
                $this->ledger($a, 400);
                if ($offset < 500) {
                    $this->pay($a, -200);
                }
                $note = $this->purchase(-500, ['kind' => $kind]);
                $this->flip($this->ledger($note, 400));
                $this->importedDraw($a, $note, 400);
                $this->exec("INSERT INTO credit_note_offsets (supplier_id, doc_type, credit_note_id, invoice_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, ?, ?)",
                    [$this->supplierId, $note, $a, $offset, self::DATE]);
                self::assertSame([$expected], $verdicts($a), "{$kind}, {$offset}");
            }
        }
        foreach ([0, 1000] as $paid) {
            foreach ([0, -400] as $total) {
                $advance = $this->advance(1000, paid: $paid);
                $a = $draw($advance, 1000);
                $note = $return(400, ['parent' => $a], $total);
                if ($total !== 0) {
                    $this->pay($note, 400);
                }
                $b = $this->purchase(0);
                $this->ledger($b, 1000);
                $this->importedDraw($b, $note, 400);
                $this->importedDraw($b, $this->advance(600, paid: 600), 600);
                $expected = $paid === 0 ? 'Záloha neuhrazena' : $covered;
                self::assertSame([$expected, $expected], $verdicts($a, $b), "{$paid}, {$total}");
            }
        }
        // Čerpání přes dobropis se sčítá s přímým a přečerpaná záloha se pozná u obou faktur.
        foreach ([[1400, 400, 400, $covered], [1300, 400, 400, $short], [1000, 0, 400, $covered], [1000, 0, 500, $short]] as [$paid, $direct, $through, $expected]) {
            $advance = $this->advance(1400, paid: $paid);
            $a = $draw($advance, 1000);
            $note = $return(400, ['parent' => $a]);
            $b = $this->purchase(0);
            $this->ledger($b, $direct + $through);
            $this->importedDraw($b, $note, $through);
            if ($direct > 0) {
                $this->importedDraw($b, $advance, $direct);
            }
            self::assertSame([$expected, $expected], $verdicts($a, $b), "{$paid}, {$direct}, {$through}");
            self::assertSame([(float) $paid], array_column($this->rows($b), 'advance_amount'));
        }
        // Zdroj vráceného odpočtu není jediná záloha, dobropis je zrušený, nebo hlavička nese další částku: úhrada zůstává neznámá.
        $two = $draw($this->advance(1000, paid: 1000), 1000);
        $this->importedDraw($two, $this->advance(500, paid: 500), 500);
        self::assertSame([$noAdvance], $verdicts($draw($return(400, ['parent' => $two]), 400)));
        self::assertSame([$noAdvance], $verdicts($draw($return(400, ['parent' => $this->purchase(0)]), 400)));
        $cancelled = $return(400, ['parent' => $draw($this->advance(1000, paid: 1000), 1000)]);
        $this->exec("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?", [$cancelled]);
        self::assertSame([$noAdvance], $verdicts($draw($cancelled, 400)));
        $advance = $this->advance(1000, paid: 1000);
        $note = $return(400, ['parent' => $draw($advance, 1000)]);
        $b = $this->purchase(0, ['advance' => $advance, 'advance_paid' => 100, 'total' => 100]);
        $this->ledger($b, 500);
        $this->importedDraw($b, $note, 400);
        self::assertSame([$unknown], $verdicts($b));
        // Opravená faktura odečetla i zálohu, kterou evidence nezná: známé záloze se cizí část nepřipíše.
        $advance = $this->advance(1000, paid: 1000);
        $c = $draw($advance, 400);
        $a = $this->purchase(0);
        $this->ledger($a, 1000);
        $this->importedDraw($a, $advance, 600);
        $b = $draw($return(1000, ['parent' => $a]), 1000);
        self::assertSame([$covered, $unknown, $noAdvance], $verdicts($c, $a, $b));
        // Totéž při vrácení jen části, při vrácení nad odpočet a u faktury bez živého zápisu se dvěma zálohami.
        $partly = $this->purchase(0);
        $this->ledger($partly, 1000);
        $this->importedDraw($partly, $this->advance(600, paid: 600), 600);
        $unposted = $this->purchase(0);
        $this->importedDraw($unposted, $this->advance(1000, paid: 1000), 1000);
        $this->importedDraw($unposted, $this->advance(500, paid: 500), 500);
        foreach ([[$partly, 400], [$draw($this->advance(1000, paid: 1000), 600), 1000], [$unposted, 400]] as $case => [$origin, $amount]) {
            self::assertSame([$noAdvance], $verdicts($draw($return($amount, ['parent' => $origin]), $amount)), (string) $case);
        }
        // Opravená faktura vede na zálohu hlavičkou bez částky: celý její odpočet je z ní, vejde-li se do ní.
        foreach ([[1000, 1000, $covered], [900, 1000, $short], [1000, 1400, $noAdvance]] as [$paid, $deducted, $expected]) {
            $a = $this->purchase(0, ['advance' => $this->advance(1000, paid: $paid)]);
            $this->takenOver($a);
            $this->ledger($a, $deducted);
            self::assertSame([$expected], $verdicts($draw($return(400, ['parent' => $a]), 400)), "{$paid}, {$deducted}");
        }
        // Celé vrácení odpočtu dvou záloh rozdělit jde, ať je čerpání zapsané řádkem nebo na dokladu s daní.
        foreach ([[1000, $covered], [900, $short]] as [$paid, $expected]) {
            foreach ([1.0, 1.21] as $vat) {
                $a = $this->purchase(0);
                $this->ledger($a, 2000);
                foreach ([$paid, 1000] as $part) {
                    $advance = $this->advance(1000 * $vat, paid: $part * $vat);
                    if ($vat === 1.0) {
                        $this->importedDraw($a, $advance, 1000);
                        continue;
                    }
                    $this->exec('UPDATE purchase_invoices SET total_vat = 210 WHERE id = ?', [$this->purchase(1210, ['kind' => 'tax_document', 'parent' => $advance])]);
                    $this->deductionLine($a, $advance, -1210);
                    $this->exec('UPDATE purchase_invoice_items SET total_vat = -210 WHERE purchase_invoice_id = ?', [$a]);
                }
                $note = $return(2000, ['parent' => $a]);
                self::assertSame([$expected, $expected], $verdicts($a, $draw($note, 2000)), "{$paid}, {$vat}");
            }
        }
        // Záloha prošla dvěma opravami: všechny tři faktury mají stejný výsledek, i když ji poslední přečerpá.
        foreach ([[1000, $covered], [1200, $short]] as [$last, $expected]) {
            $advance = $this->advance(1000, paid: 1000);
            $a = $draw($advance, 1000);
            $b = $draw($return(1000, ['parent' => $a]), 1000);
            $c = $draw($return(1000, ['parent' => $b]), 1000);
            if ($last > 1000) {
                $this->importedDraw($d = $this->purchase(0), $advance, $last - 1000);
                $this->ledger($d, $last - 1000);
            }
            self::assertSame([$expected, $expected, $expected], $verdicts($a, $b, $c));
        }
        // Opravené faktury odkazující na sebe navzájem výpočet nezacyklí.
        [$a, $b] = [$this->purchase(0), $this->purchase(0)];
        foreach ([[$a, $b], [$b, $a]] as [$drawing, $parent]) {
            $this->ledger($drawing, 400);
            $this->importedDraw($drawing, $return(400, ['parent' => $parent]), 400);
        }
        self::assertSame([$noAdvance, $noAdvance], $verdicts($a, $b));
        // Vazba na dokladu s částkou a čerpání přes dobropis téže zálohy: částka z dokladu se neztratí.
        $advance = $this->advance(1000, paid: 1000);
        $a = $draw($advance, 1000);
        $b = $this->purchase(0, ['advance' => $advance, 'advance_paid' => 500]);
        $this->exec('UPDATE purchase_invoices SET total_with_vat = 500 WHERE id = ?', [$b]);
        $this->ledger($b, 900);
        $this->importedDraw($b, $return(400, ['parent' => $a]), 400);
        self::assertSame([$short, $short], $verdicts($a, $b));
        // Vlastní dobropis mezi vazbami zálohu nepřidává: vrácení patří té jediné, i když není zaplacená celá.
        $advance = $this->advance(1000, paid: 600);
        $a = $this->purchase(0);
        $this->ledger($a, 1000);
        $this->importedDraw($a, $advance, 600);
        $note = $return(1000, ['parent' => $a]);
        $this->importedDraw($a, $note, 400);
        self::assertSame([$covered, $covered], $verdicts($a, $draw($note, 600)));
        // Totéž při vrácení jen části: fakturám zbývá právě to, co dobropis ze zálohy vrátil.
        foreach ([[300, $covered], [400, $short]] as [$next, $expected]) {
            $advance = $this->advance(1000, paid: 600);
            $a = $this->purchase(0);
            $this->ledger($a, 1000);
            $this->importedDraw($a, $advance, 600);
            $this->importedDraw($a, $return(700, ['parent' => $a]), 400);
            self::assertSame([$expected, $expected], $verdicts($a, $draw($advance, $next)), (string) $next);
        }
        // Dobropis neznámé faktury mezi vazbami: komu vlastní dobropis odpočet vrátil, evidence neví.
        $advance = $this->advance(1000, paid: 600);
        $a = $this->purchase(0);
        $this->ledger($a, 1000);
        $this->importedDraw($a, $advance, 600);
        $this->importedDraw($a, $return(400, []), 400);
        $return(300, ['parent' => $a]);
        self::assertSame([$short], $verdicts($a));
        // Hlavička vede na tutéž zálohu bez částky: odečtenou částku nese čerpání přes dobropis.
        foreach ([[1000, $covered], [900, $short]] as [$paid, $expected]) {
            $advance = $this->advance(1000, paid: $paid);
            $a = $draw($advance, 1000);
            $b = $this->purchase(0, ['advance' => $advance]);
            $this->ledger($b, 400);
            $this->importedDraw($b, $return(400, ['parent' => $a]), 400);
            self::assertSame([$expected, $expected], $verdicts($a, $b));
        }
        // Vlastní dobropis se na zálohu nepřevádí: záloha 600 kryje jen to, co po něm z odpočtu 1 000 zbylo.
        $a = $this->purchase(0);
        $this->ledger($a, 1000);
        $this->importedDraw($a, $this->advance(600, paid: 600), 600);
        $this->importedDraw($a, $return(400, ['parent' => $a]), 400);
        self::assertSame([$covered], $verdicts($a));
        // Vlastní dobropis opravené faktury mezi zálohy nepatří.
        $advance = $this->advance(1000, paid: 1000);
        $a = $draw($advance, 600);
        $this->exec("UPDATE journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id SET l.amount = 1000 WHERE e.source_type = 'purchase_invoice' AND e.source_id = ?", [$a]);
        $note = $return(600, ['parent' => $a]);
        $this->importedDraw($a, $note, 400);
        self::assertSame([$covered, $covered], $verdicts($a, $draw($note, 200)));

        // Vrácení, které nejde rozdělit mezi dvě zálohy: rozhoduje, zda jsou zaplacené celé.
        foreach ([[1000, $covered], [900, $short]] as [$paid, $expected]) {
            $a = $this->purchase(0);
            $this->ledger($a, 1200);
            $this->importedDraw($a, $this->advance(1000, paid: $paid), 800);
            $this->importedDraw($a, $this->advance(400, paid: 400), 400);
            $return(300, ['parent' => $a]);
            self::assertSame([$expected], $verdicts($a));
        }

        // Čerpání v hlavičce faktury.
        $advance = $this->advance(1000, paid: 1000);
        $a = $this->purchase(1000, ['advance' => $advance, 'advance_paid' => 1000]);
        $this->ledger($a, 1000);
        $b = $draw($advance, 1000);
        self::assertSame([$short, $short], $verdicts($a, $b));
        $return(1000, ['parent' => $a]);
        self::assertSame([$covered, $covered], $verdicts($a, $b));

        // Záloha s DDKP: zápis vrací jen základ, proto rozhoduje, zda je zaplacená celá.
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, '2000-01-01', true);
        foreach ([[1210, $covered], [1100, $short]] as [$paid, $expected]) {
            $advance = $this->advance(1210, paid: $paid);
            $taxDocument = $this->purchase(1210, ['kind' => 'tax_document', 'parent' => $advance]);
            $this->exec('UPDATE purchase_invoices SET total_vat = 210 WHERE id = ?', [$taxDocument]);
            [$a, $b] = [$this->purchase(0), $this->purchase(0)];
            foreach ([$a, $b] as $final) {
                $this->deductionLine($final, $advance, -1210);
                $this->ledger($final, 1000);
            }
            self::assertSame([$short, $short], $verdicts($a, $b));
            $return(1000, ['parent' => $a]);
            self::assertSame([$expected, $expected], $verdicts($a, $b));
        }

        // Dvojí odpočet je jistý i tam, kde součet s daní známý není: bez DDKP, s DDKP i po vrácení malé části.
        foreach ([[false, 'řádek', 0], [true, 'řádek', 0], [true, 'řádek', 100], [true, 'odpočtový řádek', 100]] as [$withTaxDocument, $shape, $returned]) {
            $advance = $this->advance(1210, paid: 1210);
            $this->exec('UPDATE purchase_invoices SET total_vat = 210 WHERE id = ?', [$advance]);
            if ($withTaxDocument) {
                $this->exec('UPDATE purchase_invoices SET total_vat = 210 WHERE id = ?', [$this->purchase(1210, ['kind' => 'tax_document', 'parent' => $advance])]);
            }
            [$a, $b] = [$this->purchase(0), $this->purchase(0)];
            foreach ([$a, $b] as $final) {
                $this->ledger($final, 1000);
                $shape === 'řádek' ? $this->importedDraw($final, $advance, 1000) : $this->deductionLine($final, $advance, -1210);
            }
            if ($returned > 0) {
                $return($returned, ['parent' => $a]);
            }
            self::assertSame([$short, $short], $verdicts($a, $b), "{$shape}, DDKP " . (int) $withTaxDocument . ", vráceno {$returned}");
        }
        // Zápis vrací základ 500, na dokladu je to 605 s daní. Vrácený odpočtový řádek neubírá daň dalšímu čerpání.
        foreach ([[1210, 1210, 500, 605, $covered], [1210, 1210, 500, 800, $short], [1150, 605, 500, 0, $short], [1210, 605, 500, 0, $covered]] as [$paid, $line, $returned, $second, $expected]) {
            $advance = $this->advance(1210, paid: $paid);
            $this->exec('UPDATE purchase_invoices SET total_vat = 210 WHERE id = ?', [$this->purchase(1210, ['kind' => 'tax_document', 'parent' => $advance])]);
            $a = $this->purchase(0);
            $this->deductionLine($a, $advance, -$line);
            $this->exec('UPDATE purchase_invoice_items SET total_vat = ? WHERE purchase_invoice_id = ?', [-$line * 21 / 121, $a]);
            $this->ledger($a, $line / 1.21);
            $return($returned, ['parent' => $a]);
            if ($second > 0) {
                $b = $this->purchase(0);
                $this->deductionLine($b, $advance, -$second);
                $this->ledger($b, $second / 1.21);
            } else {
                $b = $draw($advance, 1000);
            }
            self::assertSame([$expected, $expected], $verdicts($a, $b), "{$paid}, {$line}, {$second}");
        }
        $this->setVatPayerAt($this->db->pdo(), $this->supplierId, '2000-01-01', false);

        // Dodavatel po opravě vrátil i peníze: odpočet kryla platba, zbylé čerpání kryje rozdíl.
        foreach ([[300, 500, $covered], [800, 1000, $covered], [300, 600, $short]] as [$returned, $refund, $expected]) {
            $advance = $this->advance(1000, paid: 1000);
            $a = $draw($advance, 800);
            $return($returned, ['parent' => $a]);
            $this->pay($advance, $refund);
            self::assertSame([$expected], $verdicts($a), "vráceno {$returned}, peníze {$refund}");
        }

        // Dobropis čeká na vratku peněz: fakturu dokládá její záloha, ať je vrácení zapsané jakkoli.
        foreach ([true, false] as $asPair) {
            $a = $this->purchase(600);
            $this->pay($a, -600);
            $this->ledger($a, 1000);
            $note = $return(400, ['parent' => $a], -600);
            $this->importedDraw($a, $this->advance(1000, paid: 1000), $asPair ? 600 : 1000);
            if ($asPair) {
                $this->importedDraw($a, $note, 400);
            }
            self::assertSame(['Uhrazeno'], $verdicts($a), 'řádek faktura × dobropis ' . (int) $asPair);
        }
        // Totéž se záporným dokladem: vlastní je ten započtený na fakturu.
        foreach ([[true, 'Uhrazeno'], [false, $unknown]] as [$isOwn, $expected]) {
            $a = $this->purchase(600);
            $this->pay($a, $isOwn ? -500 : -600);
            $this->ledger($a, 1000);
            $this->importedDraw($a, $this->advance(1000, paid: 1000), 600);
            $negative = $this->purchase(-600);
            $this->importedDraw($a, $negative, 400);
            if ($isOwn) {
                $this->exec("INSERT INTO credit_note_offsets (supplier_id, doc_type, credit_note_id, invoice_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, 100, ?)",
                    [$this->supplierId, $negative, $a, self::DATE]);
            }
            self::assertSame([$expected], $verdicts($a));
        }

        // Faktura bez živého zápisu: dobropis vrátil jen část.
        $advance = $this->advance(1000, paid: 1000);
        $a = $this->purchase(0);
        $this->importedDraw($a, $advance, 1000);
        $return(400, ['parent' => $a]);
        self::assertSame([$short], $verdicts($draw($advance, 500)));

        // Faktura odečítá i neznámou zálohu: komu vrácení patří, evidence neříká.
        foreach ([[1000, $covered], [900, $short]] as [$paid, $expected]) {
            $advance = $this->advance(1000, paid: $paid);
            $a = $this->purchase(0);
            $this->ledger($a, 1000);
            $this->importedDraw($a, $advance, 600);
            $return(400, ['parent' => $a]);
            self::assertSame([$expected], $verdicts($draw($advance, 500)), (string) $paid);
        }

        // Cizí měna: dobropis má jiný kurz než faktura.
        $eur = ['currency' => $this->eur, 'rate' => 25];
        $advance = $this->purchase(120, ['kind' => 'advance'] + $eur);
        $this->pay($advance, -100, ['currency' => 'EUR']);
        $a = $draw($advance, 2550, $eur);
        $b = $draw($advance, 2500, $eur);
        $this->exec('UPDATE purchase_advance_deductions SET amount_foreign = 100 WHERE advance_invoice_id = ?', [$advance]);
        self::assertSame([$short, $short], $verdicts($a, $b));
        $return(2500, ['parent' => $a] + $eur);
        self::assertSame([$covered, $covered], $verdicts($a, $b));
    }

    /** Zaokrouhlený doklad zaplacený celý je uhrazený. Jeho platba je zároveň vlastním řádkem soupisky. */
    public function testRoundedInvoiceAndItsPaymentInOnePackage(): void
    {
        $id = $this->purchase(12467.80, ['rounding' => 0.20]);
        $tx = $this->pay($id, -12468);
        $built = $this->service->build($this->supplierId, [['doc_kind' => 'bank', 'doc_id' => $tx, 'our_no' => ''], $this->doc($id)], self::ALL, 'Naše firma');
        self::assertSame(['Doklad je sám platbou', 'Uhrazeno'], array_column($built['columns'], 'payment'));
        self::assertSame([2], array_values(array_unique(array_column($built['rows'], 'index'))));
    }

    /** Dvě převzaté zálohy, jedna v hlavičkové částce (bez DPH), druhá jen čerpáním: rozhodují úhrady obou. */
    public function testTakenOverMixedAdvances(): void
    {
        foreach ([[1210.0, 'Uhrazeno zálohou', self::SUMMARY], [0.0, 'Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING]] as [$paid, $state, $evidence]) {
            $final = $this->purchase(400, ['advance_paid' => 400]);
            $this->takenOver($final);
            $this->ledger($final, 1400);
            $this->importedDraw($final, $this->advance(400, paid: 400), 400);
            $this->importedDraw($final, $this->advance(1210, paid: $paid), 1000);
            $this->assertState($state, $evidence, $final);
        }
        $rest = $this->purchase(900, ['advance_paid' => 400]);
        $this->takenOver($rest);
        $this->importedDraw($rest, $this->advance(400, paid: 400), 400);
        $this->assertState('Uhrazeno částečně (400,00 z 900,00 CZK)', self::MISSING, $rest);

        // Dobropis, který čerpání vrací, není zaplacená záloha, dokud se nevyrovná.
        $returned = $this->purchase(0);
        $note = $this->purchase(-1000, ['kind' => 'credit_note', 'parent' => $returned, 'number' => 'DB-1']);
        $this->importedDraw($returned, $note, 1000);
        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $returned);
        $this->pay($note, 1000);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $returned);
        self::assertSame([[-1000.0, 'úhrada opravného dokladu DB-1 (celá)']], array_map(static fn (array $r): array => [$r['advance_amount'], $r['notes'][0]], $this->rows($returned)));

        // Zaplacenou zálohu odečetly dvě faktury. Doložená je, až když odpočet první vrátí v zápisu opravný doklad.
        foreach (['vazba', 'zápočet'] as $link) {
            foreach (['řádek', 'hlavička'] as $shape) {
                $advance = $this->advance(1000, paid: 1000);
                $first = $this->purchase(0, $shape === 'hlavička' ? ['advance' => $advance] : []);
                $second = $this->purchase(0);
                foreach ([$first, $second] as $final) {
                    $this->takenOver($final);
                    $this->ledger($final, 1000);
                    if ($final === $second || $shape === 'řádek') {
                        $this->importedDraw($final, $advance, 1000);
                    }
                }
                // Zápočet se počítá do úhrad první faktury, její text proto hodnotí jen varianta s vazbou.
                $judged = $link === 'vazba' ? [$first, $second] : [$second];
                $note = $this->purchase(-1000, ['kind' => 'credit_note'] + ($link === 'vazba' ? ['parent' => $first] : []));
                if ($link === 'zápočet') {
                    $this->exec("INSERT INTO credit_note_offsets (supplier_id, doc_type, credit_note_id, invoice_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, 1000, ?)",
                        [$this->supplierId, $note, $first, self::DATE]);
                }
                foreach ($judged as $final) {
                    $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $final, "{$link}, {$shape}, dobropis bez zápisu");
                }
                $entry = $this->ledger($note, 600);
                $this->flip($entry);
                $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $second, 'Vrácená jen část.');
                $this->exec('UPDATE journal_entry_lines SET amount = 1000 WHERE entry_id = ?', [$entry]);
                foreach ($judged as $final) {
                    $this->assertState('Uhrazeno zálohou', self::SUMMARY, $final, "{$link}, {$shape}, dobropis se zápisem");
                }
            }
        }
        // Nezaplacenou zálohu vrácený odpočet nedoloží.
        $unpaid = $this->purchase(0);
        $this->ledger($unpaid, 1000);
        $this->importedDraw($unpaid, $this->advance(1000), 1000);
        $entry = $this->ledger($this->purchase(-1000, ['kind' => 'credit_note', 'parent' => $unpaid]), 1000);
        $this->flip($entry);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $unpaid);

        // Dvě faktury navázané v aplikaci na tutéž celou zálohu.
        $advance = $this->advance(1000, paid: 1000);
        $first = $this->purchase(1000, ['advance' => $advance, 'advance_paid' => 1000]);
        $second = $this->purchase(1000, ['advance_paid' => 1000]);
        $this->draw($second, $advance, 1000);
        foreach ([$first, $second] as $final) {
            $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $final);
        }
        $this->importedDraw($unreturned = $this->purchase(-500, ['kind' => 'credit_note']), $this->advance(1000, paid: 1000), 1000);
        $this->assertState('Nevráceno', self::MISSING, $unreturned);
    }

    /** Samostatný DDKP (nákup kartou) vyúčtovaný fakturou: že není zaplacený, evidence neříká. */
    public function testStandaloneTaxDocumentWithoutPaymentIsNotCalledUnpaid(): void
    {
        $final = $this->purchase(0);
        $this->deductionLine($final, $this->purchase(300, ['kind' => 'tax_document']), -300);
        $this->assertState('Úhrada zálohy není v MyÚčtu evidovaná; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $final);
    }

    public function testCreditNoteWithNegativeAdvanceWithoutLink(): void
    {
        $whole = $this->purchase(-1000, ['kind' => 'credit_note', 'advance_paid' => -1000]);
        $part = $this->purchase(-1000, ['kind' => 'credit_note', 'advance_paid' => -400]);
        $this->pay($part, 600);

        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $whole);
        $this->assertState('Záloha bez vazby na zálohovou fakturu; na faktuře uhrazeno 600,00 z 600,00 CZK', self::MISSING, $part);
    }

    public function testSeveralAdvancesAndOverpayment(): void
    {
        $a = $this->advance(600, paid: 600);
        $b = $this->advance(400, paid: 400);
        $covered = $this->purchase(1000, ['advance_paid' => 1000]);
        $this->draw($covered, $a, 600);
        $this->draw($covered, $b, 400);
        $over = $this->purchase(800, ['advance_paid' => 1000]);
        $this->draw($over, $this->advance(1000, paid: 1000), 1000);
        $oneOpen = $this->purchase(1000, ['advance_paid' => 1000]);
        $this->draw($oneOpen, $this->advance(600, paid: 600), 600);
        $this->draw($oneOpen, $this->advance(400), 400);

        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $covered);
        self::assertSame([600.0, 400.0], array_column($this->rows($covered), 'advance_amount'));
        $this->assertState('Přeplaceno', self::SUMMARY, $over);
        $header = $this->purchase(800, ['advance' => $this->advance(1000, paid: 1000), 'advance_paid' => 1000]);
        $this->assertState('Přeplaceno', self::SUMMARY, $header, 'Záloha hlavičky vyšší než faktura.');
        // Odešlo jen 800: faktura je krytá, ale hlavička tvrdí 1 000 a přeplatek neexistuje.
        $claimed = $this->purchase(800, ['advance' => $this->advance(1000, paid: 800), 'advance_paid' => 1000]);
        $this->assertState('Záloha uhrazena zčásti', self::MISSING, $claimed);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $oneOpen);
        // Starší řádky čerpání nemají částku v měně zálohy, jen koruny.
        $this->exec('UPDATE purchase_advance_deductions SET amount_foreign = NULL WHERE final_invoice_id = ?', [$covered]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $covered);
        $eur = ['currency' => $this->eur, 'rate' => 25];
        $advanceEur = $this->purchase(100, ['kind' => 'advance'] + $eur);
        $this->pay($advanceEur, -100, ['currency' => 'EUR']);
        $coveredEur = $this->purchase(100, ['advance_paid' => 100] + $eur);
        $this->draw($coveredEur, $advanceEur, 2500);
        $this->exec('UPDATE purchase_advance_deductions SET amount_foreign = NULL WHERE final_invoice_id = ?', [$coveredEur]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $coveredEur);
        $halfEur = $this->purchase(100, ['kind' => 'advance'] + $eur);
        $this->pay($halfEur, -50, ['currency' => 'EUR']);
        $drawsHalf = $this->purchase(50, ['advance_paid' => 50] + $eur);
        $this->draw($drawsHalf, $halfEur, 1250);
        $this->exec('UPDATE purchase_advance_deductions SET amount_foreign = NULL WHERE final_invoice_id = ?', [$drawsHalf]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $drawsHalf);
        // Doklad `paid` s přeplatkem ze záloh a bez vlastní úhrady je „bez úhrady" stejně jako v PDF.
        $this->exec("UPDATE purchase_invoices SET status = 'paid' WHERE id = ?", [$over]);
        $this->assertState('Označeno jako uhrazené bez úhrady', self::MISSING, $over);
    }

    public function testSharedAdvanceCountsInvoicesOutsideThePackage(): void
    {
        $advance = $this->advance(1000, paid: 600);
        $first = $this->purchase(600, ['advance' => $advance, 'advance_paid' => 600]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $first);

        $second = $this->purchase(400, ['advance_paid' => 400]);
        $this->draw($second, $advance, 400);
        $this->assertState('Záloha uhrazena zčásti; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $first);

        $this->exec("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?", [$second]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $first, 'Storno zálohu nečerpá.');
    }

    public function testDeductionLinesOfAdvanceWithTaxDocument(): void
    {
        $paid = $this->advance(1210, paid: 1210);
        $final = $this->purchase(0);
        $this->deductionLine($final, $paid, -1210);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $final);

        $partly = $this->purchase(1000);
        $this->deductionLine($partly, $this->advance(500, paid: 500), -500);
        $this->assertState('Uhrazeno částečně (500,00 z 1 500,00 CZK)', self::MISSING, $partly);

        // Odpočty neuhrazených záloh přeplatek nedělají.
        $unpaid = $this->purchase(-200);
        $this->deductionLine($unpaid, $this->advance(1000), -1000);
        $this->assertState('Záloha neuhrazena', self::MISSING, $unpaid);
        $unpaidPart = $this->purchase(600);
        $this->deductionLine($unpaidPart, $this->advance(400), -400);
        $this->assertState('Záloha neuhrazena; na faktuře uhrazeno 0,00 z 600,00 CZK', self::MISSING, $unpaidPart);
    }

    public function testRoundingRemainderAfterAdvance(): void
    {
        $id = $this->purchase(1000.40, ['rounding' => -0.40, 'advance' => $this->advance(1000, paid: 1000), 'advance_paid' => 1000, 'status' => 'paid']);

        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $id);
        self::assertSame([null], array_column($this->rows($id), 'amount'), 'Haléřový zbytek nemá řádek „bez úhrady".');
    }

    public function testPaidInvoicePartlyCoveredByAdvanceMatchesPdf(): void
    {
        $id = $this->purchase(1000, ['advance' => $this->advance(400, paid: 400), 'advance_paid' => 400, 'status' => 'paid']);

        $this->assertState('Označeno jako uhrazené bez úhrady', self::MISSING, $id);
        self::assertSame(['Označeno jako uhrazené bez úhrady', 600.0], $this->pairs($id)[0]);
    }

    public function testTaxDocumentFollowsItsAdvance(): void
    {
        $doc = fn (int $advance, float $total, array $o = []): int => $this->purchase($total, ['kind' => 'tax_document', 'parent' => $advance] + $o);
        $paid = $this->advance(1000, paid: 1000);
        $first = $doc($paid, 400);
        $second = $doc($paid, 600);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $first);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $second);
        self::assertSame([[null, 1000.0]], array_map(static fn (array $r): array => [$r['amount'], $r['advance_amount']], $this->rows($first)),
            'Žádný syntetický řádek „Uhrazeno zálohou", jen úhrada zálohové faktury.');

        $part = $this->advance(1000, paid: 500);
        $doc($part, 400);
        $this->assertState('Záloha uhrazena zčásti', self::MISSING, $doc($part, 600));
        $this->assertState('Záloha neuhrazena', self::MISSING, $doc($this->advance(1000), 1000));
        $this->assertState('Záloha neuhrazena', self::MISSING, $doc($this->advance(1000), 1000, ['status' => 'paid']), 'Rozhoduje zálohová faktura, ne stav DDKP.');
        $marked = $this->advance(1000, status: 'paid');
        $this->assertState('Úhrada zálohy není v MyÚčtu evidovaná', self::MISSING, $doc($marked, 1000));
        $own = $doc($marked, 1000);
        $this->pay($own, -1000);
        $this->assertState('Uhrazeno', self::SUMMARY, $own, 'Vlastní úhrada má přednost před zálohovou fakturou.');
        $final = $this->purchase(1000, ['advance' => $marked, 'advance_paid' => 1000]);
        $this->assertState('Úhrada zálohy není v MyÚčtu evidovaná; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING, $final,
            'Konečná faktura vyúčtovává zálohovou fakturu; úhrada u DDKP ji nenahrazuje.');

        $alone = $this->purchase(300, ['kind' => 'tax_document']);
        $this->assertState('Úhrada není v evidenci', self::MISSING, $alone);
        self::assertSame([], $this->rows($alone));
        $this->pay($alone, -300, ['card_last4' => '9876']);
        $this->assertState('Uhrazeno', self::SUMMARY, $alone);
    }

    // ── cizí měna a pokladna ───────────────────────────────────────────────

    public function testForeignCurrencyIsNotRecalculated(): void
    {
        $fromCzk = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25]);
        $this->pay($fromCzk, -2510);
        $part = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25]);
        $this->pay($part, -40, ['currency' => 'EUR']);
        $cents = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25, 'status' => 'paid']);
        $this->pay($cents, -99.97, ['currency' => 'EUR']);
        $short = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25, 'status' => 'paid']);
        $this->pay($short, -99.95, ['currency' => 'EUR']);

        $this->assertState('Uhrazeno', self::SUMMARY, $fromCzk);
        $row = $this->rows($fromCzk)[0];
        self::assertSame([100.0, 'EUR', 2510.0, 2510.0, 'CZK'],
            [$row['amount'], $row['currency'], $row['movement_amount'], $row['movement_part'], $row['movement_currency']]);
        // Karta v korunách s původní částkou v eurech.
        $card = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25]);
        $tx = $this->pay($card, -2900, ['card_last4' => '9876']);
        $this->exec("UPDATE bank_transactions SET original_amount = -100, original_currency = 'EUR' WHERE id = ?", [$tx]);
        $this->assertState('Uhrazeno', self::SUMMARY, $card);
        $row = $this->rows($card)[0];
        self::assertSame([100.0, 'EUR', 2900.0, 'CZK'], [$row['amount'], $row['currency'], $row['movement_amount'], $row['movement_currency']]);
        // Doklad v dolarech placený z eurového účtu.
        $this->exec("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en) VALUES (?, 'USD', 'USD', 'USD', 'Dolar', 'Dollar')", [$this->supplierId]);
        $usd = $this->purchase(100, ['currency' => $this->lastId(), 'rate' => 23]);
        $tx = $this->pay($usd, -92, ['currency' => 'EUR']);
        $this->exec("UPDATE bank_transactions SET original_amount = -100, original_currency = 'USD' WHERE id = ?", [$tx]);
        $this->assertState('Uhrazeno', self::SUMMARY, $usd);
        $row = $this->rows($usd)[0];
        self::assertSame([100.0, 'USD', 92.0, 'EUR'], [$row['amount'], $row['currency'], $row['movement_amount'], $row['movement_currency']]);
        $this->assertState('Uhrazeno částečně (40,00 z 100,00 EUR)', self::MISSING, $part);
        $this->assertState('Uhrazeno', self::SUMMARY, $cents, '0,03 EUR je 0,75 Kč.');
        $this->assertState('Uhrazeno s rozdílem', self::MISSING, $short, '0,05 EUR je 1,25 Kč.');
    }

    public function testCashDocumentsCarryTheirCurrencyAndDirection(): void
    {
        $id = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25]);
        $this->cash($id, 'out', 3000, 120, 'EUR', 'Příjemce hotovosti');
        $this->cash($id, 'in', 500, 20, 'EUR', 'Vrací hotovost');

        $this->assertState('Uhrazeno', self::SUMMARY, $id);
        [$out, $in] = $this->rows($id);
        self::assertSame([120.0, 120.0, 'EUR', 'Pokladna S', 'Příjemce hotovosti'],
            [$out['amount'], $out['movement_part'], $out['movement_currency'], $out['payer'], $out['payee']]);
        self::assertSame([-20.0, -20.0, 'Vrací hotovost', 'Pokladna S'], [$in['amount'], $in['movement_part'], $in['payer'], $in['payee']]);

        // Záloha v eurech zaplacená z valutové pokladny.
        $advance = $this->purchase(100, ['kind' => 'advance', 'currency' => $this->eur, 'rate' => 25, 'number' => 'ZF-EUR']);
        $this->cash($advance, 'out', 2500, 100, 'EUR', 'Příjemce zálohy');
        $final = $this->purchase(100, ['currency' => $this->eur, 'rate' => 25, 'advance' => $advance, 'advance_paid' => 100]);
        $this->assertState('Uhrazeno zálohou', self::SUMMARY, $final);
        self::assertSame([[null, 100.0, 'EUR', 100.0, 'Příjemce zálohy']], array_map(static fn (array $r): array =>
            [$r['amount'], $r['advance_amount'], $r['movement_currency'], $r['movement_part'], $r['payee']], $this->rows($final)));
    }

    // ── údaje pohybu ───────────────────────────────────────────────────────

    public function testMovementDetailsComeFromTheMovementOnly(): void
    {
        $id = $this->purchase(700);
        $tx = $this->pay($id, -1000, ['counterparty_name' => 'Někdo jiný', 'counterparty_account' => '1000000005', 'counterparty_bank' => '0100',
            'variable_symbol' => '20990001', 'description' => 'Platba faktury', 'match' => 700]);
        $nameless = $this->purchase(50);
        $this->pay($nameless, -50);

        $row = $this->rows($id)[0];
        self::assertSame([
            'index' => 1, 'our_no' => 'DOC', 'document_kind' => 'purchase_invoice', 'document_id' => $id, 'amount' => 700.0, 'advance_amount' => null, 'currency' => 'CZK',
            'movement_amount' => 1000.0, 'movement_part' => 700.0, 'movement_currency' => 'CZK', 'payer' => '1000000005/0100',
            'payee' => 'Někdo jiný', 'account' => '1000000005/0100', 'variable_symbol' => '20990001', 'message' => 'Platba faktury',
            'channel' => 'Banka', 'date' => self::PAID_ON, 'reference' => 'výpis 7', 'notes' => ['nezaúčtováno'],
            'source' => ['channel' => 'bank', 'id' => $tx], 'partial' => true,
        ], $row);
        self::assertNull($this->rows($nameless)[0]['payee'], 'Dodavatel se do příjemce nedoplňuje.');

        $this->bankEntry($tx, posted: false);
        self::assertSame(['nezaúčtováno'], $this->rows($id)[0]['notes'], 'Koncept zápisu není zaúčtování.');
        $this->exec("UPDATE journal_entries SET posted_at = NOW() WHERE supplier_id = ? AND source_type = 'bank' AND source_id = ?", [$this->supplierId, $tx]);
        self::assertSame([], $this->rows($id)[0]['notes']);
        $this->exec("UPDATE journal_entries SET reversed_by = id WHERE supplier_id = ? AND source_type = 'bank' AND source_id = ?", [$this->supplierId, $tx]);
        self::assertSame(['nezaúčtováno'], $this->rows($id)[0]['notes']);
    }

    /** Zpráva pohybu, který hradí i jiný doklad, může nést jeho číslo. */
    public function testMessageOfSharedMovementIsLeftOut(): void
    {
        $note = 'zpráva vynechána, pohyb hradí víc dokladů';
        $check = function (string $what, bool $shared, int $id) use ($note): void {
            $row = $this->rows($id)[0];
            self::assertSame($shared ? null : 'FA 1 a FA 2', $row['message'], $what);
            self::assertSame($shared, in_array($note, $row['notes'], true), $what);
        };
        $make = function (): array {
            $id = $this->purchase(100);
            return [$id, $this->pay($id, -200, ['description' => 'FA 1 a FA 2', 'match' => 100])];
        };

        [$id, $tx] = $make();
        $check('jediný doklad', false, $id);
        $other = $this->purchase(100, ['number' => 'PF-JINA']);
        $this->match($tx, $other, 100);
        $check('dvě přijaté faktury', true, $id);
        self::assertStringNotContainsString('PF-JINA', json_encode($this->rows($id), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        [$id, $tx] = $make();
        $this->exec('SET foreign_key_checks = 0');
        $this->exec("INSERT INTO invoice_payments (supplier_id, invoice_id, bank_transaction_id, amount, currency, paid_on) VALUES (?, 999999999, ?, 100, 'CZK', ?)",
            [$this->supplierId, $tx, self::PAID_ON]);
        $check('platba vydané faktury', true, $id);

        [$id, $tx] = $make();
        $this->exec('UPDATE bank_transactions SET matched_invoice_id = 999999999 WHERE id = ?', [$tx]);
        $check('starší párování vydané faktury', true, $id);

        [$id, $tx] = $make();
        $this->exec('INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, amount) VALUES (?, ?, 999999999, 100)', [$this->supplierId, $tx]);
        $check('párování vydané faktury', true, $id);

        $this->exec('SET foreign_key_checks = 1');
    }

    /** Dotaz na sdílený pohyb nehledá souběh faktury s ostatní položkou ani se mzdou: databáze ho nedovolí. */
    public function testDatabaseKeepsOtherItemsAndPayrollOffTheMovement(): void
    {
        $tx = $this->pay($this->purchase(-100, ['kind' => 'credit_note']), 100);
        $this->exec("INSERT INTO other_items (supplier_id, side, title, issued_on, due_on, amount) VALUES (?, 'receivable', 'Syntetická', ?, ?, 100)",
            [$this->supplierId, self::DATE, self::DATE]);
        $item = $this->lastId();
        $refused = function (callable $write): string {
            try {
                $write();
            } catch (\PDOException $e) {
                return $e->getMessage();
            }
            return 'zapsáno';
        };

        self::assertStringContainsString('already owned', $refused(fn () => $this->exec(
            'INSERT INTO other_item_allocations (supplier_id, other_item_id, bank_transaction_id, amount, payment_on) VALUES (?, ?, ?, 100, ?)',
            [$this->supplierId, $item, $tx, self::PAID_ON],
        )));
        $this->exec('SET foreign_key_checks = 0');
        self::assertStringContainsString('already owned', $refused(fn () => $this->payrollMatch($tx)));

        // Opačné pořadí: pohyb už patří ostatní položce nebo mzdě a páruje se faktura.
        $invoice = $this->purchase(100);
        foreach (['ostatní položka', 'mzda'] as $first) {
            $owned = $this->pay($this->purchase(100), 100);
            $this->exec('DELETE FROM payment_matches WHERE bank_transaction_id = ?', [$owned]);
            if ($first === 'mzda') {
                $this->payrollMatch($owned);
            } else {
                $this->exec('INSERT INTO other_item_allocations (supplier_id, other_item_id, bank_transaction_id, amount, payment_on) VALUES (?, ?, ?, 100, ?)',
                    [$this->supplierId, $item, $owned, self::PAID_ON]);
            }
            self::assertStringContainsString('already owned', $refused(fn () => $this->match($owned, $invoice, 100)), $first);
        }
        $this->exec('SET foreign_key_checks = 1');
    }

    public function testMovementFromAnotherCompanyStatementIsUnavailable(): void
    {
        $id = $this->purchase(1000);
        $tx = $this->pay($id, -1000, ['counterparty_name' => 'Cizí jméno', 'variable_symbol' => '777']);
        $pdf = fn (): array => $this->accountingDocuments->build($this->supplierId, 'purchase_invoice', $id)['payments']['rows'];
        $printed = $pdf();
        self::assertSame([['date' => self::PAID_ON, 'channel' => 'Banka', 'reference' => 'výpis 7', 'amount' => 1000.0]], $printed);
        $other = $this->createIsolatedSupplier($this->db->pdo(), $this->supplierId);
        foreach ([$other, null] as $owner) {
            $this->exec('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)', [$owner, $tx]);
            self::assertSame($printed, $pdf(), 'PDF účetního dokladu se nemění.');
            $this->assertState('Uhrazeno', self::SUMMARY, $id);
            $row = $this->rows($id)[0];
            self::assertSame(['pohyb nedostupný'], $row['notes']);
            self::assertSame(1000.0, $row['amount']);
            foreach (['date', 'reference', 'movement_amount', 'movement_part', 'movement_currency', 'payer', 'payee', 'account', 'variable_symbol', 'message'] as $key) {
                self::assertNull($row[$key], $key);
            }
        }
    }

    // ── práva, rozsah a shoda s PDF ────────────────────────────────────────

    public function testRightsDecideFieldByField(): void
    {
        $id = $this->purchase(1000);
        $this->pay($id, -600, ['counterparty_name' => 'Protistrana', 'description' => 'Zpráva', 'variable_symbol' => '1']);
        $this->cash($id, 'out', 400, null, 'CZK', 'Příjemce hotovosti');
        $movement = ['movement_amount', 'movement_part', 'movement_currency', 'payer', 'payee'];
        $bankOnly = ['account', 'variable_symbol', 'message'];

        [$bank, $cash] = $this->rows($id, ['bank' => false] + self::ALL);
        foreach ([...$movement, ...$bankOnly] as $key) {
            self::assertSame(self::DENIED, $bank[$key], $key);
        }
        self::assertSame([600.0, 'výpis 7', self::PAID_ON, 'Banka', ['nezaúčtováno']], [$bank['amount'], $bank['reference'], $bank['date'], $bank['channel'], $bank['notes']]);
        self::assertSame('Příjemce hotovosti', $cash['payee']);

        [$bank, $cash] = $this->rows($id, ['cash' => false] + self::ALL);
        self::assertSame('Protistrana', $bank['payee']);
        foreach ($movement as $key) {
            self::assertSame(self::DENIED, $cash[$key], $key);
        }
        self::assertSame(400.0, $cash['amount']);
        self::assertNotNull($cash['reference']);

        // Úloha spuštěná před zavedením práv k bance a pokladně tyto klíče nemá.
        [$bank, $cash] = $this->rows($id, ['purchase_invoices' => true]);
        self::assertSame([self::DENIED, self::DENIED, self::DENIED], [$bank['payee'], $bank['message'], $cash['payee']]);

        $before = $this->selects();
        $none = $this->service->build($this->supplierId, [$this->doc($id)], ['purchase_invoices' => false] + self::ALL, 'Naše firma');
        self::assertSame($before, $this->selects(), 'Bez práva se úhrady ani nečtou.');
        self::assertSame(['columns' => [['payment' => self::DENIED, 'evidence' => self::DENIED]], 'rows' => []], $none);
        self::assertSame($none, $this->service->build($this->supplierId, [$this->doc($id)], [], 'Naše firma'));
    }

    public function testRowsOutsideTheScope(): void
    {
        $gone = $this->purchase(1000);
        $this->exec('DELETE FROM purchase_invoices WHERE id = ?', [$gone]);
        $foreign = $this->purchase(1000);
        $this->exec('UPDATE purchase_invoices SET supplier_id = ? WHERE id = ?', [$this->createIsolatedSupplier($this->db->pdo(), $this->supplierId), $foreign]);
        $docs = array_map(fn (string $kind): array => ['doc_kind' => $kind, 'doc_id' => 1, 'our_no' => ''], ['bank', 'cash', 'invoice', 'other_item', 'entry']);
        $built = $this->service->build($this->supplierId, [...$docs, $this->doc($gone), $this->doc($foreign)], self::ALL, 'Naše firma');

        self::assertSame(['Doklad je sám platbou', 'Doklad je sám platbou', '', 'Doklad už není v evidenci', '', 'Doklad už není v evidenci', 'Doklad už není v evidenci'],
            array_column($built['columns'], 'payment'));
        self::assertSame([''], array_values(array_unique(array_column($built['columns'], 'evidence'))));
        self::assertSame([], $built['rows']);
    }

    /** Řádek, který je sám platbou: i karta, mzdy, GoPay a zápis banky nebo pokladny bez vazby na pohyb. */
    public function testRowsThatAreThemselvesPayments(): void
    {
        $entry = fn (string $source): array => ['doc_kind' => 'entry', 'doc_id' => $this->entry($source, null, 'Z-' . $source), 'our_no' => ''];
        $docs = [...array_map(static fn (string $kind): array => ['doc_kind' => $kind, 'doc_id' => 1, 'our_no' => ''], ['card_settlement', 'card_writeoff', 'payroll_payment', 'gopay', 'payroll', 'internal_document']),
            $entry('bank'), $entry('cash'), $entry('manual')];
        $self = 'Doklad je sám platbou';
        self::assertSame([$self, $self, $self, $self, '', '', $self, $self, ''],
            array_column($this->service->build($this->supplierId, $docs, self::ALL, 'Naše firma')['columns'], 'payment'));
    }

    /** Všechny kanály se stejným datem: řádky PDF, listu i součet settled() jsou totožné a pořadí je pevné. */
    public function testPdfAndPackageShareRowsOfEveryChannel(): void
    {
        $id = $this->purchase(1000, ['outside' => 50]);
        $this->settle($id, 25);
        $this->offsetCreditNote($id, $this->purchase(-200, ['kind' => 'credit_note', 'number' => 'DB-1']), 200);
        $this->agreement($id, 300, 'confirmed', 'ZD-9');
        $this->cash($id, 'out', 100, null, 'CZK', 'Hotovost');
        $this->pay($id, -150);
        $this->pay($id, -75);
        $account = (string) $this->db->pdo()->query("SELECT CONCAT(account_code, ' ', name) FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379'")->fetchColumn();
        $expected = [
            ['date' => self::PAID_ON, 'channel' => 'Banka', 'reference' => 'výpis 7', 'amount' => 150.0],
            ['date' => self::PAID_ON, 'channel' => 'Banka', 'reference' => 'výpis 7', 'amount' => 75.0],
            ['date' => self::PAID_ON, 'channel' => 'Pokladna', 'reference' => 'VPD-S1', 'amount' => 100.0],
            ['date' => self::PAID_ON, 'channel' => 'Zápočtová dohoda', 'reference' => 'ZD-9', 'amount' => 300.0],
            ['date' => self::PAID_ON, 'channel' => 'Zápočet proti účtu', 'reference' => $account, 'amount' => 25.0],
            ['date' => self::PAID_ON, 'channel' => 'Zápočet dobropisu', 'reference' => 'DB-1', 'amount' => 200.0],
            ['date' => null, 'channel' => 'Mimo evidenci', 'reference' => null, 'amount' => 50.0],
        ];

        self::assertSame($expected, $this->accountingDocuments->build($this->supplierId, 'purchase_invoice', $id)['payments']['rows']);
        self::assertSame($expected, array_map(
            static fn (array $r): array => ['date' => $r['date'], 'channel' => $r['channel'], 'reference' => $r['reference'], 'amount' => $r['amount']],
            $this->rows($id),
        ));
        self::assertSame(900.0, round((float) $this->db->pdo()->query('SELECT ' . PurchaseSettledExpr::settled('pi') . " FROM purchase_invoices pi WHERE pi.id = {$id}")->fetchColumn(), 2));
    }

    public function testQueryCountDoesNotGrowWithDocuments(): void
    {
        $make = function (): array {
            $id = $this->purchase(1000, ['advance' => $this->advance(300, paid: 300), 'advance_paid' => 300]);
            $this->pay($id, -100);
            $this->cash($id, 'out', 100, null, 'CZK', 'Hotovost');
            $this->agreement($id, 100, 'confirmed', 'ZD-N' . $id);
            // Odpočet na 314 se dvěma zálohami.
            $entry = $this->ledger($id, 500);
            // Závazek se porovnává se saldokontem jen u zápisu, který ho nese.
            $this->exec("INSERT INTO journal_entry_lines (supplier_id, entry_id, line_no, account_id, side, amount) SELECT ?, ?, 3, id, 'credit', 700 FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '321'",
                [$this->supplierId, $entry, $this->supplierId]);
            $shared = $this->advance(200);
            $this->importedDraw($id, $shared, 200);
            // Tutéž zálohu čerpá faktura mimo balíček, která má ještě jinou.
            $outside = $this->purchase(100, ['advance' => $this->advance(100, paid: 100), 'advance_paid' => 100]);
            $this->importedDraw($outside, $shared, 50);
            $this->ledger($outside, 150);
            // A převzatá eurová faktura, jejíž odpočet nese převzatý zápis.
            $eur = ['currency' => $this->eur, 'rate' => 25];
            $source = $this->purchase(500, ['advance' => $this->purchase(1210, ['kind' => 'advance'] + $eur)] + $eur);
            $this->takenOver($source);
            $this->takenOverEntry($source, 500, 1195, 25);
            $this->importedDraw($source, $shared, 10);
            $note = $this->purchase(-50, ['kind' => 'credit_note', 'parent' => $outside]);
            $this->flip($this->ledger($note, 50));
            // Vrácenou zálohu čerpá další faktura přes dobropis a po její opravě ještě jedna.
            foreach ([1, 2] as $round) {
                $next = $this->purchase(0);
                $this->ledger($next, 50);
                $this->importedDraw($next, $note, 50);
                $note = $this->purchase(0, ['kind' => 'credit_note', 'parent' => $next]);
                $this->flip($this->ledger($note, 50));
            }
            // Závazek nad částkou k úhradě: rozhodují zápisy úhrad zálohy ze všech kanálů.
            $mixed = $this->advance(400, paid: 100);
            $this->cash($mixed, 'out', 100, null, 'CZK', 'Hotovost');
            $this->settle($mixed, 100);
            $this->agreement($mixed, 100, 'confirmed', 'ZD-Z' . $mixed);
            $above = $this->purchase(1000, ['advance' => $mixed, 'advance_paid' => 400]);
            $this->pay($above, -600);
            $entry = $this->ledger($above, 100);
            $this->exec("INSERT INTO journal_entry_lines (supplier_id, entry_id, line_no, account_id, side, amount) SELECT ?, ?, 3, id, 'credit', 900 FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '321'",
                [$this->supplierId, $entry, $this->supplierId]);
            return [$this->doc($id), $this->doc($above)];
        };
        $docs = array_map(static fn (): array => $make(), range(1, 30));
        $count = function (array $pairs): int {
            $docs = array_merge(...$pairs);
            $before = $this->selects();
            $built = $this->service->build($this->supplierId, $docs, self::ALL, 'Naše firma');
            $queries = $this->selects() - $before;
            self::assertCount(9 * count($pairs), $built['rows']);
            self::assertStringStartsWith('Odpočet zálohy zápis nedokládá', $built['columns'][1]['payment']);
            return $queries;
        };

        $one = $count([$docs[0]]);
        self::assertGreaterThan(5, $one);
        self::assertSame($one, $count($docs));
    }

    // ── ostatní pohledávky a závazky ───────────────────────────────────────

    /** Rozsah úhrady rozhoduje stejné pravidlo jako výpis agendy, i s úrokem a poplatkem splátek. */
    public function testOtherItemStateFollowsTheAgenda(): void
    {
        $cases = [];
        $add = function (string $payment, string $evidence, int $id, bool $open = false) use (&$cases): void {
            $cases[$id] = [$payment, $evidence, $open];
        };
        $add('Neuhrazeno', self::MISSING, $this->item(1000), true);
        $partly = $this->item(1000);
        $this->allocate($partly, 400);
        $add('Uhrazeno částečně (400,00 z 1 000,00 CZK)', self::MISSING, $partly, true);
        $whole = $this->item(1000);
        $this->allocate($whole, 400);
        $this->allocate($whole, 600);
        $add('Uhrazeno', self::SUMMARY, $whole);
        $outside = $this->item(1000, ['outside' => 1000]);
        $add('Uhrazeno', self::SUMMARY, $outside);
        $partlyOutside = $this->item(1000, ['outside' => 300]);
        $add('Uhrazeno částečně (300,00 z 1 000,00 CZK)', self::MISSING, $partlyOutside, true);
        // Haléřová tolerance přijatých faktur v agendě ostatních položek není.
        $almost = $this->item(1000);
        $this->allocate($almost, 999.50);
        $add('Uhrazeno částečně (999,50 z 1 000,00 CZK)', self::MISSING, $almost, true);
        $reversed = $this->item(1000);
        $this->allocate($reversed, 1000, ['reversed' => true]);
        $add('Neuhrazeno', self::MISSING, $reversed, true);
        foreach (['reversed', 'cancelled'] as $status) {
            $cancelled = $this->item(1000, ['status' => $status]);
            $this->allocate($cancelled, 1000);
            $cases[$cancelled] = ['Stornováno', '', null];
        }
        $over = $this->item(1000);
        $this->allocate($over, 1200);
        $add('Přeplaceno', self::SUMMARY, $over);

        // Splátky rozdělené na jistinu, úrok a poplatek; poslední položka splátky dělené nemá.
        $split = $this->item(1000);
        $this->installment($split, 1000, 80, 20);
        $this->allocate($split, 1000, ['interest' => 80, 'fee' => 20]);
        $add('Uhrazeno', self::SUMMARY, $split);
        $principalOnly = $this->item(1000);
        $this->installment($principalOnly, 1000, 80, 20);
        $this->allocate($principalOnly, 1000, ['interest' => 30]);
        $add('Uhrazeno částečně (jistina uhrazená celá, nezaplacený úrok nebo poplatek 70,00 CZK)', self::MISSING, $principalOnly, true);
        $both = $this->item(1000);
        $this->installment($both, 1000, 80, 20);
        $this->allocate($both, 0, ['interest' => 80]);
        $add('Uhrazeno částečně (jistina 0,00 z 1 000,00 CZK, nezaplacený úrok nebo poplatek 20,00 CZK)', self::MISSING, $both, true);
        $plain = $this->item(1000);
        $this->installment($plain, 1000, null, null);
        $this->allocate($plain, 1000);
        $add('Uhrazeno', self::SUMMARY, $plain);

        $list = $this->container->get(OtherItemRepository::class)->list($this->supplierId, ['status' => 'open'], 1, 100);
        $listed = array_map('intval', array_column($list['items'], 'id'));
        foreach ($cases as $id => [$payment, $evidence, $open]) {
            self::assertSame([['payment' => $payment, 'evidence' => $evidence]], $this->itemBuild([$id])['columns']);
            if ($open !== null) {
                self::assertSame($open, in_array($id, $listed, true), 'Výpis agendy: ' . $payment);
            }
        }
    }

    /** Všechny kanály: PDF a list mají tytéž řádky, stornovaná úhrada v žádném není. */
    public function testOtherItemPdfAndPackageShareRows(): void
    {
        $id = $this->item(1000, ['outside' => 50]);
        $tx = $this->allocate($id, 300, ['interest' => 12.5, 'fee' => 2.5]);
        $this->allocate($id, 200, ['cash' => true]);
        $this->allocate($id, 100, ['journal' => 'ID-77']);
        $this->allocate($id, 90, ['reversed' => true]);
        $pdf = $this->accountingDocuments->build($this->supplierId, 'other_item', $id)['payments'];
        self::assertSame([
            ['date' => self::PAID_ON, 'channel' => 'Banka', 'reference' => 'výpis 7 + úrok a poplatky 15,00', 'amount' => 300.0],
            ['date' => self::PAID_ON, 'channel' => 'Pokladna', 'reference' => 'VPD-S1', 'amount' => 200.0],
            ['date' => self::PAID_ON, 'channel' => 'Zápočet', 'reference' => 'ID-77', 'amount' => 100.0],
            ['date' => null, 'channel' => 'Mimo evidenci', 'reference' => null, 'amount' => 50.0],
        ], $pdf['rows']);
        self::assertSame(650.0, $pdf['paid']);

        $rows = $this->itemBuild([$id])['rows'];
        self::assertSame([[self::PAID_ON, 'Banka', 'výpis 7', 300.0], [self::PAID_ON, 'Pokladna', 'VPD-S1', 200.0], [self::PAID_ON, 'Zápočet', 'ID-77', 100.0], [null, 'Mimo evidenci', null, 50.0]],
            array_map(static fn (array $r): array => [$r['date'], $r['channel'], $r['reference'], $r['amount']], $rows));
        self::assertSame(['navíc úrok a poplatky 15,00 CZK', 'nezaúčtováno'], $rows[0]['notes']);
        self::assertSame([315.0, 315.0, 200.0, 200.0], [$rows[0]['movement_amount'], $rows[0]['movement_part'], $rows[1]['movement_amount'], $rows[1]['movement_part']]);
        self::assertSame(['bank', 'cash', 'journal'], array_column(array_filter(array_column($rows, 'source')), 'channel'));

        // Zaúčtovaná je platba až se zaúčtovaným zápisem, rozepsaný zápis nestačí.
        $entry = $this->entry('bank', $tx, 'B-1');
        self::assertSame(['navíc úrok a poplatky 15,00 CZK'], $this->itemBuild([$id])['rows'][0]['notes']);
        $this->exec('UPDATE journal_entries SET posted_at = NULL WHERE id = ?', [$entry]);
        self::assertSame(['navíc úrok a poplatky 15,00 CZK', 'nezaúčtováno'], $this->itemBuild([$id])['rows'][0]['notes']);
    }

    /** Pohledávka: platí protistrana, přijatá úhrada je kladná. Závazek naopak. */
    public function testReceivableTurnsPayerAndPayee(): void
    {
        foreach (['receivable' => ['Protistrana', '1000000005/0100'], 'payable' => ['1000000005/0100', 'Protistrana']] as $side => $parties) {
            $id = $this->item(500, ['side' => $side]);
            $this->allocate($id, 500);
            $row = $this->itemBuild([$id])['rows'][0];
            self::assertSame([...$parties, 500.0, 500.0], [$row['payer'], $row['payee'], $row['movement_amount'], $row['movement_part']], $side);
            $cash = $this->item(300, ['side' => $side]);
            $this->allocate($cash, 300, ['cash' => true]);
            $row = $this->itemBuild([$cash])['rows'][0];
            self::assertSame([$side === 'receivable' ? 'Protistrana' : 'Pokladna S', $side === 'receivable' ? 'Pokladna S' : 'Protistrana', 300.0],
                [$row['payer'], $row['payee'], $row['movement_part']], $side);
        }
    }

    /** Pohyb hradící dvě položky: díl každé, zpráva vynechaná. Stornovaná úhrada druhou položkou není. */
    public function testMovementPayingTwoOtherItems(): void
    {
        [$first, $second, $third] = [$this->item(300), $this->item(200), $this->item(200)];
        $tx = $this->allocate($first, 300, ['total' => 500]);
        $this->allocate($third, 200, ['tx' => $tx, 'reversed' => true]);
        self::assertSame('Zpráva pohybu', $this->itemBuild([$first])['rows'][0]['message']);
        $this->allocate($second, 200, ['tx' => $tx]);
        $rows = $this->itemBuild([$first, $second])['rows'];
        self::assertSame([[500.0, 300.0, null], [500.0, 200.0, null]], array_map(static fn (array $r): array => [$r['movement_amount'], $r['movement_part'], $r['message']], $rows));
        self::assertContains('zpráva vynechána, pohyb hradí víc dokladů', $rows[0]['notes']);
    }

    /** Cizí měna: částky v měně položky, díl pohybu jen tam, kde ho evidence nese. Účetní hodnota jistiny dílem není. */
    public function testForeignCurrencyOtherItem(): void
    {
        $euro = $this->item(100, ['currency' => 'EUR']);
        $this->allocate($euro, 100, ['currency' => 'EUR', 'czk' => 2400]);
        $row = $this->itemBuild([$euro])['rows'][0];
        self::assertSame([100.0, 'EUR', 100.0, 100.0, 'EUR'], [$row['amount'], $row['currency'], $row['movement_amount'], $row['movement_part'], $row['movement_currency']]);

        $one = $this->item(100, ['currency' => 'EUR']);
        $tx = $this->allocate($one, 100, ['currency' => 'CZK', 'total' => 5000, 'czk' => 2400]);
        $row = $this->itemBuild([$one])['rows'][0];
        self::assertSame([100.0, 'EUR', 5000.0, 5000.0, 'CZK'], [$row['amount'], $row['currency'], $row['movement_amount'], $row['movement_part'], $row['movement_currency']]);

        $two = $this->item(100, ['currency' => 'EUR']);
        $this->allocate($two, 100, ['tx' => $tx, 'czk' => 2450]);
        foreach ($this->itemBuild([$one, $two])['rows'] as $row) {
            self::assertSame([5000.0, null], [$row['movement_amount'], $row['movement_part']]);
            self::assertContains('díl v měně pohybu evidence nenese, pohyb hradí víc dokladů', $row['notes']);
        }
    }

    public function testRightsOfOtherItemPayments(): void
    {
        $id = $this->item(1000);
        $this->allocate($id, 500);
        $this->allocate($id, 500, ['cash' => true]);
        $denied = $this->itemBuild([$id], ['other_items' => false] + self::ALL);
        self::assertSame([['payment' => self::DENIED, 'evidence' => self::DENIED]], $denied['columns']);
        self::assertSame([], $denied['rows']);
        [$bank, $cash] = $this->itemBuild([$id], ['bank' => false, 'purchase_invoices' => false] + self::ALL)['rows'];
        self::assertSame([500.0, self::DENIED, self::DENIED, self::DENIED], [$bank['amount'], $bank['payer'], $bank['message'], $bank['movement_part']]);
        self::assertSame('Protistrana', $cash['payee']);
        [$bank, $cash] = $this->itemBuild([$id], ['cash' => false] + self::ALL)['rows'];
        self::assertSame(['Protistrana', self::DENIED], [$bank['payee'], $cash['payee']]);
    }

    /** Cizí a smazaná položka v evidenci není; pohyb z výpisu jiné firmy nemá údaje. */
    public function testOtherItemOfAnotherCompany(): void
    {
        $other = $this->createIsolatedSupplier($this->db->pdo(), $this->supplierId);
        $foreign = $this->item(1000);
        $this->exec('UPDATE other_items SET supplier_id = ? WHERE id = ?', [$other, $foreign]);
        $deleted = $this->item(1000);
        $this->exec('UPDATE other_items SET deleted_at = NOW() WHERE id = ?', [$deleted]);
        $built = $this->itemBuild([$foreign, $deleted]);
        self::assertSame(['Doklad už není v evidenci', 'Doklad už není v evidenci'], array_column($built['columns'], 'payment'));
        self::assertSame([], $built['rows']);

        $id = $this->item(1000);
        $tx = $this->allocate($id, 1000);
        $this->exec('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)', [$other, $tx]);
        $row = $this->itemBuild([$id])['rows'][0];
        self::assertSame([null, null, [JournalDocumentPaymentsService::MOVEMENT_UNAVAILABLE], null, null], [$row['date'], $row['reference'], $row['notes'], $row['payee'], $row['source']]);
    }

    public function testOtherItemQueryCountIsConstant(): void
    {
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $ids[] = $id = $this->item(1000);
            $this->installment($id, 1000, 10, 0);
            $this->allocate($id, 100);
            $this->allocate($id, 100, ['cash' => true]);
            $this->allocate($id, 100, ['journal' => 'ID-N' . $i]);
        }
        $count = function (array $ids): int {
            $before = $this->selects();
            self::assertCount(3 * count($ids), $this->itemBuild($ids)['rows']);
            return $this->selects() - $before;
        };
        $one = $count([$ids[0]]);
        self::assertGreaterThan(2, $one);
        self::assertSame($one, $count($ids));
    }

    /** Totéž u položek: stav, řádky i zdroje zápisů z druhé dávky. */
    public function testOtherItemsBeyondOneBatchAreEvaluated(): void
    {
        $id = $this->item(100);
        $this->allocate($id, 100);
        $docs = array_map(static fn (int $i): array => ['doc_kind' => 'other_item', 'doc_id' => 900000000 + $i, 'our_no' => ''], range(1, 500));
        $built = $this->service->build($this->supplierId, [...$docs, ['doc_kind' => 'other_item', 'doc_id' => $id, 'our_no' => 'X']], self::ALL, 'Naše firma');
        self::assertSame(['payment' => 'Uhrazeno', 'evidence' => self::SUMMARY], $built['columns'][500]);
        self::assertSame([[501, 100.0]], array_map(static fn (array $r): array => [$r['index'], $r['amount']], $built['rows']));

        $missing = array_map(static fn (int $i): array => ['doc_kind' => 'entry', 'doc_id' => 900000000 + $i, 'our_no' => ''], range(1, 500));
        $entry = ['doc_kind' => 'entry', 'doc_id' => $this->entry('bank', null, 'Z-DAVKA'), 'our_no' => ''];
        self::assertSame('Doklad je sám platbou', $this->service->build($this->supplierId, [...$missing, $entry], self::ALL, 'Naše firma')['columns'][500]['payment']);
    }

    /** Doklady za hranicí jedné dávky dotazů mají stejný stav i řádky. */
    public function testDocumentsBeyondOneBatchAreEvaluated(): void
    {
        $id = $this->purchase(1000, ['advance' => $this->advance(300, paid: 300), 'advance_paid' => 300]);
        $this->pay($id, -700);
        $docs = array_map(static fn (int $i): array => ['doc_kind' => 'purchase_invoice', 'doc_id' => 900000000 + $i, 'our_no' => ''], range(1, 500));
        $built = $this->service->build($this->supplierId, [...$docs, $this->doc($id)], self::ALL, 'Naše firma');

        self::assertSame(['payment' => 'Uhrazeno', 'evidence' => self::SUMMARY], $built['columns'][500]);
        self::assertSame([[501, 700.0, null], [501, null, 300.0]],
            array_map(static fn (array $r): array => [$r['index'], $r['amount'], $r['advance_amount']], $built['rows']));
    }

    /** Mimo cizí transakci se vše čte z jednoho snímku jen ke čtení a ten po sobě nic nenechá. */
    public function testReadsFromOneSnapshot(): void
    {
        $pdo = $this->db->pdo();
        $begins = static fn (): int => (int) $pdo->query("SHOW SESSION STATUS LIKE 'Com_begin'")->fetch(\PDO::FETCH_NUM)[1];
        $before = $begins();
        $this->service->build($this->supplierId, [], self::ALL, 'Naše firma');
        self::assertSame($before, $begins(), 'Cizí transakce se nepřeruší.');
        self::assertTrue($pdo->inTransaction());

        $pdo->rollBack();
        $this->service->build($this->supplierId, [], self::ALL, 'Naše firma');
        self::assertSame($before + 1, $begins());
        self::assertFalse($pdo->inTransaction());
    }

    // ── pomocné ────────────────────────────────────────────────────────────

    /** @param list<int> $ids @param array<string,bool> $access */
    private function itemBuild(array $ids, array $access = self::ALL): array
    {
        return $this->service->build($this->supplierId, array_map(static fn (int $id): array => ['doc_kind' => 'other_item', 'doc_id' => $id, 'our_no' => 'OZ'], $ids), $access, 'Naše firma');
    }

    private function item(float $amount, array $o = []): int
    {
        $this->exec('INSERT INTO other_items (supplier_id, side, title, issued_on, due_on, amount, currency, exchange_rate, status, settled_outside_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->supplierId, $o['side'] ?? 'payable', 'Syntetická', self::DATE, self::DATE, $amount, $o['currency'] ?? 'CZK', ($o['currency'] ?? 'CZK') === 'CZK' ? null : 25,
                $o['status'] ?? 'posted', $o['outside'] ?? 0]);
        return $this->lastId();
    }

    private function installment(int $item, float $principal, ?float $interest, ?float $fee): void
    {
        $this->exec('INSERT INTO other_item_installments (supplier_id, other_item_id, position, due_on, amount, principal_amount, interest_amount, fee_amount) VALUES (?, ?, 1, ?, ?, ?, ?, ?)',
            [$this->supplierId, $item, self::DATE, $principal + (float) $interest + (float) $fee, $interest === null ? null : $principal, $interest, $fee]);
    }

    /** Úhrada položky jistinou $amount; vrací ID pohybu (u pokladny a zápočtu 0). */
    private function allocate(int $item, float $amount, array $o = []): int
    {
        [$tx, $cash, $journal, $entry] = [$o['tx'] ?? null, null, null, null];
        $receivable = $this->scalar("SELECT side = 'receivable' FROM other_items WHERE id = {$item}") === 1;
        $total = $o['total'] ?? $amount + ($o['interest'] ?? 0) + ($o['fee'] ?? 0);
        if (isset($o['journal'])) {
            $entry = $this->entry('manual', null, $o['journal']);
            $this->exec("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, kind, doc_type, doc_id, amount)
                         SELECT ?, ?, 1, id, 'debit', 'settlement', 'other_item', ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '379'",
                [$this->supplierId, $entry, $item, $amount, $this->supplierId]);
            $journal = $this->lastId();
            $entry = null;
        } elseif ($o['cash'] ?? false) {
            $this->cash(null, $receivable ? 'in' : 'out', $total, null, 'CZK', 'Protistrana');
            $cash = $this->lastId();
        } elseif ($tx === null) {
            $tx = $this->pay($this->purchase(1), $receivable ? $total : -$total, ['currency' => $o['currency'] ?? 'CZK', 'counterparty_name' => 'Protistrana', 'description' => 'Zpráva pohybu']);
            $this->exec('DELETE FROM payment_matches WHERE bank_transaction_id = ?', [$tx]);
        }
        if (isset($o['czk'])) {
            $entry = $this->scalar("SELECT id FROM journal_entries WHERE source_type = 'bank' AND source_id = {$tx} AND supplier_id = {$this->supplierId}") ?: $this->entry('bank', $tx, 'B-' . $tx);
        }
        $this->exec('INSERT INTO other_item_allocations (supplier_id, other_item_id, bank_transaction_id, cash_document_id, journal_allocation_id, amount, interest_amount, fee_amount, payment_on, reversed_on, fx_entry_id, principal_czk)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$this->supplierId, $item, $tx, $cash, $journal, $amount, $o['interest'] ?? 0, $o['fee'] ?? 0, self::PAID_ON,
            ($o['reversed'] ?? false) ? self::PAID_ON : null, $entry, $o['czk'] ?? null]);
        return (int) $tx;
    }

    private function entry(string $source, ?int $sourceId, string $number): int
    {
        $period = $this->scalar("SELECT id FROM accounting_periods WHERE supplier_id = {$this->supplierId} AND fiscal_year = 2099");
        if ($period === 0) {
            $this->exec("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2099, '2099-01-01', '2099-12-31', 'open')", [$this->supplierId]);
            $period = $this->lastId();
        }
        $this->exec('INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, source_type, source_id, posted_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$this->supplierId, $period, self::PAID_ON, $number, $source, $sourceId, self::PAID_ON]);
        return $this->lastId();
    }

    private function assertState(string $payment, string $evidence, int $id, string $message = ''): void
    {
        self::assertSame([['payment' => $payment, 'evidence' => $evidence]],
            $this->service->build($this->supplierId, [$this->doc($id)], self::ALL, 'Naše firma')['columns'], $message);
    }

    /**
     * @param array<string,bool> $access
     * @return list<array<string,mixed>>
     */
    private function rows(int $id, array $access = self::ALL): array
    {
        return $this->service->build($this->supplierId, [$this->doc($id)], $access, 'Naše firma')['rows'];
    }

    /** @return list<array{0:string, 1:?float}> */
    private function pairs(int $id): array
    {
        return array_map(static fn (array $r): array => [$r['channel'], $r['amount']], $this->rows($id));
    }

    /** @return array{doc_kind:string, doc_id:int, our_no:string} */
    private function doc(int $id): array
    {
        return ['doc_kind' => 'purchase_invoice', 'doc_id' => $id, 'our_no' => 'DOC'];
    }

    /** @param array<string,mixed> $o */
    private function purchase(float $total, array $o = []): int
    {
        $number = $o['number'] ?? 'PF-S' . ++$this->seq;
        $this->exec("INSERT INTO purchase_invoices (supplier_id, vendor_id, varsymbol, vendor_invoice_number, vendor_snapshot, document_kind, issue_date, tax_date,
                due_date, received_at, currency_id, exchange_rate, status, created_by, total_without_vat, total_vat, total_with_vat, rounding,
                advance_paid_amount, advance_purchase_invoice_id, parent_purchase_invoice_id, settled_outside_amount)
            VALUES (?, ?, ?, ?, '{}', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)", [
            $this->supplierId, $this->vendor, $number, 'DOD-' . $number, $o['kind'] ?? 'invoice', self::DATE, self::DATE, self::DATE, self::DATE,
            $o['currency'] ?? $this->czk, $o['rate'] ?? 1, $o['status'] ?? 'received', $this->userId, $total, $total, $o['rounding'] ?? 0,
            $o['advance_paid'] ?? 0, $o['advance'] ?? null, $o['parent'] ?? null, $o['outside'] ?? 0,
        ]);
        return $this->lastId();
    }

    private function advance(float $total, float $paid = 0.0, string $status = 'received', string $number = ''): int
    {
        $id = $this->purchase($total, ['kind' => 'advance', 'status' => $status] + ($number !== '' ? ['number' => $number] : []));
        if ($paid !== 0.0) {
            $this->pay($id, -$paid);
        }
        return $id;
    }

    private function draw(int $final, int $advance, float $amount): void
    {
        $this->exec("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, amount_foreign, source) VALUES (?, ?, ?, ?, ?, 'document')",
            [$this->supplierId, $final, $advance, $amount, $amount]);
    }

    private function takenOver(int $id): void
    {
        $this->exec("INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, 'purchase_invoice', ?, ?)", [$this->supplierId, 'synth|' . $id, $id]);
    }

    /** Přiřazení zálohy v saldokontu (Vyrovnat). */
    private function settleAdvance(int $final, int $advance, float $amount): void
    {
        $this->exec("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, ?, 'saldo')",
            [$this->supplierId, $final, $advance, $amount]);
    }

    private function importedDraw(int $final, int $advance, float $amount): void
    {
        $this->exec("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, ?, 'import')",
            [$this->supplierId, $final, $advance, $amount]);
    }

    /** Zápis faktury, který na účtu poskytnutých záloh 314 odečítá `$credit`. */
    private function ledger(int $final, float $credit, string $account = '314'): int
    {
        $period = $this->scalar("SELECT id FROM accounting_periods WHERE supplier_id = {$this->supplierId} AND fiscal_year = 2099");
        if ($period === 0) {
            $this->exec("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2099, '2099-01-01', '2099-12-31', 'open')", [$this->supplierId]);
            $period = $this->lastId();
        }
        $this->exec("INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, source_type, source_id, posted_at) VALUES (?, ?, ?, ?, 'purchase_invoice', ?, ?)",
            [$this->supplierId, $period, self::DATE, 'P-' . $final, $final, self::DATE]);
        $entry = $this->lastId();
        foreach ([[1, '518', 'debit'], [2, $account, 'credit']] as [$no, $code, $side]) {
            $this->exec('INSERT INTO journal_entry_lines (supplier_id, entry_id, line_no, account_id, side, amount) SELECT ?, ?, ?, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?',
                [$this->supplierId, $entry, $no, $side, $credit, $this->supplierId, $code]);
        }
        return $entry;
    }

    /** Převzatý zápis faktury se závazkem a odpočtem zálohy v její měně. */
    private function takenOverEntry(int $final, float $payable, float $deducted, float $rate, bool $inCurrency = true): int
    {
        $entry = $this->ledger($final, max($deducted, 1.0) * $rate);
        if ($deducted === 0.0) {
            $this->exec('DELETE FROM journal_entry_lines WHERE entry_id = ?', [$entry]);
        }
        foreach ([[3, '518', 'debit'], [4, '321', 'credit']] as [$no, $code, $side]) {
            $this->exec('INSERT INTO journal_entry_lines (supplier_id, entry_id, line_no, account_id, side, amount) SELECT ?, ?, ?, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?',
                [$this->supplierId, $entry, $no, $side, $payable * $rate, $this->supplierId, $code]);
        }
        if ($rate !== 1.0 && $inCurrency) {
            $this->exec("UPDATE journal_entry_lines SET currency_code = 'EUR', fx_rate = ?, amount_foreign = amount / ? WHERE entry_id = ?", [$rate, $rate, $entry]);
        }
        $this->exec("INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, 'journal_entry', ?, ?)", [$this->supplierId, 'zapis|' . $entry, $entry]);
        return $entry;
    }

    /** Otevřený závazek faktury v saldokontu, v Kč. */
    private function openPayable(int $final): float
    {
        $period = $this->scalar("SELECT id FROM accounting_periods WHERE supplier_id = {$this->supplierId} AND fiscal_year = 2099");
        $open = 0.0;
        foreach ($this->container->get(SaldoService::class)->build($this->supplierId, $period, '2099-12-31', '321')['accounts'] as $account) {
            foreach (array_merge(...array_column($account['partners'], 'items')) as $item) {
                $open += (int) $item['doc_id'] === $final ? (float) $item['remaining_czk'] : 0.0;
            }
        }
        return round($open, 2);
    }

    /** Obrátí zápis: na účet záloh částku vrací. */
    private function flip(int $entry): int
    {
        $this->exec("UPDATE journal_entry_lines SET side = IF(side = 'debit', 'credit', 'debit') WHERE entry_id = ?", [$entry]);
        return $entry;
    }

    private function deductionLine(int $final, int $advance, float $gross): void
    {
        $this->exec("INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                total_without_vat, total_vat, total_with_vat, order_index, advance_purchase_invoice_id) VALUES (?, 'Odpočet zálohy', 1, 'ks', ?, ?, 0, ?, 0, ?, 0, ?)",
            [$final, $gross, $this->scalar('SELECT id FROM vat_rates ORDER BY id LIMIT 1'), $gross, $gross, $advance]);
    }

    /**
     * Pohyb výpisu firmy spárovaný s dokladem.
     *
     * @param array<string,mixed> $o
     */
    private function pay(int $purchaseId, float $amount, array $o = []): int
    {
        $this->exec("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_number, statement_date, transaction_count, matched_count)
                     VALUES (?, 'uhrady.gpc', ?, '1000000005', '0100', ?, '7', ?, 0, 0)", [$this->supplierId, sha1(uniqid('', true)), $o['currency'] ?? 'CZK', self::PAID_ON]);
        $this->exec('INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, counterparty_name, counterparty_account, counterparty_bank, variable_symbol, description, card_last4)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$this->lastId(), self::PAID_ON, $amount, $o['currency'] ?? 'CZK', $o['counterparty_name'] ?? null,
            $o['counterparty_account'] ?? null, $o['counterparty_bank'] ?? null, $o['variable_symbol'] ?? null, $o['description'] ?? null, $o['card_last4'] ?? null]);
        $tx = $this->lastId();
        $this->match($tx, $purchaseId, $o['match'] ?? abs($amount));
        return $tx;
    }

    private function match(int $tx, int $purchaseId, float $amount): void
    {
        $this->exec('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, ?)', [$this->supplierId, $tx, $purchaseId, $amount]);
    }

    private function bankEntry(int $tx, bool $posted): void
    {
        $this->exec("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2099, '2099-01-01', '2099-12-31', 'open')", [$this->supplierId]);
        $this->exec("INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, source_type, source_id, posted_at) VALUES (?, ?, ?, 'B-1', 'bank', ?, ?)",
            [$this->supplierId, $this->lastId(), self::PAID_ON, $tx, $posted ? self::PAID_ON : null]);
    }

    private function cash(?int $purchaseId, string $type, float $total, ?float $foreign, string $currency, string $partner): void
    {
        $register = $this->scalar("SELECT id FROM cash_registers WHERE supplier_id = {$this->supplierId} LIMIT 1");
        if ($register === 0) {
            $this->exec("INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default, is_active) VALUES (?, 'Pokladna S', ?, '211', 0, 1)", [$this->supplierId, $currency]);
            $register = $this->lastId();
        }
        $this->exec("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, tax_date, description, doc_number, total_amount, amount_foreign,
                currency_code, partner_name, purchase_invoice_id, status, created_by) VALUES (?, ?, ?, IF(? IS NULL, 'other', 'purchase_payment'), ?, ?, 'Syntetický', ?, ?, ?, ?, ?, ?, 'posted', ?)",
            [$this->supplierId, $register, $type, $purchaseId, self::PAID_ON, self::PAID_ON, 'VPD-S' . ($this->scalar("SELECT COUNT(*) FROM cash_documents WHERE supplier_id = {$this->supplierId}") + 1),
                $total, $foreign, $currency, $partner, $purchaseId, $this->userId]);
    }

    private function agreement(int $purchaseId, float $amount, string $status, string $number): void
    {
        $this->exec('INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no, status) VALUES (?, ?, ?, ?, ?)',
            [$this->supplierId, $this->vendor, self::PAID_ON, $number, $status]);
        $this->exec("INSERT INTO offset_agreement_items (supplier_id, agreement_id, doc_type, doc_id, amount) VALUES (?, ?, 'purchase_invoice', ?, ?)",
            [$this->supplierId, $this->lastId(), $purchaseId, $amount]);
    }

    private function settle(int $purchaseId, float $amount): void
    {
        $account = $this->scalar("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379' LIMIT 1");
        $this->exec("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, amount, settled_on, status) VALUES (?, 'purchase_invoice', ?, ?, ?, ?, 'confirmed')",
            [$this->supplierId, $purchaseId, $account, $amount, self::PAID_ON]);
    }

    private function offsetCreditNote(int $invoiceId, int $creditNoteId, float $amount): void
    {
        $this->exec("INSERT INTO credit_note_offsets (supplier_id, doc_type, invoice_id, credit_note_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, ?, ?)",
            [$this->supplierId, $invoiceId, $creditNoteId, $amount, self::PAID_ON]);
    }

    /** Příchozí mzdový závazek (vratka) spárovaný s pohybem; cizí klíče jsou v tu chvíli vypnuté. */
    private function payrollMatch(int $tx): void
    {
        $this->insertPayrollPaymentMatch($this->db->pdo(), $this->supplierId, $tx, 900000000 + ++$this->seq, self::PAID_ON);
    }

    private function client(string $name): int
    {
        $this->exec("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id, is_customer, is_vendor)
            SELECT ?, ?, 'Testovací 1', 'Praha', '10000', country_id, 'uhrady@example.invalid', default_currency_id, 0, 1 FROM supplier WHERE id = ?",
            [$this->supplierId, $name, $this->supplierId]);
        return $this->lastId();
    }

    /** @param list<mixed> $params */
    private function exec(string $sql, array $params = []): void
    {
        $this->db->pdo()->prepare($sql)->execute($params);
    }

    private function scalar(string $sql): int
    {
        return (int) ($this->db->pdo()->query($sql)->fetchColumn() ?: 0);
    }

    private function selects(): int
    {
        return (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
    }

    private function lastId(): int
    {
        return (int) $this->db->pdo()->lastInsertId();
    }
}
