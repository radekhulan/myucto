<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\InvoiceSettlementService;
use MyInvoice\Service\Accounting\OffsetService;
use MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService;
use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Service\PurchaseInvoice\CashIntakeService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Varování „uhrazeno ručně, úhrada NENÍ zaúčtovaná" na přijaté faktuře vyrovnané dohodou
 * o zápočtu nebo zápočtem dobropisu: závazek 321 je vyrovnaný, varování by posílalo účetní
 * hledat chybu, která není.
 */
#[Group('integration')]
final class PurchasePaidByOffsetWarningTest extends BankPostingTestCase
{
    public function testInvoicePaidByOffsetAgreementDoesNotWarnUntilAgreementIsCancelled(): void
    {
        $partner = $this->client('Protistrana zápočtu');
        $sale = $this->saleInvoice('2099770001', $partner, 1000.00);
        $purchase = $this->purchaseInvoice('PF-2099-ZAP-1', $partner, 1000.00);
        $this->postPredpis('invoice', $sale, '311', '602', 1000.00);
        $this->postPredpis('purchase_invoice', $purchase, '518', '321', 1000.00);
        $offsets = $this->container->get(OffsetService::class);
        $date = self::YEAR . '-06-20';
        $meta = ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId];
        $agreement = (int) $offsets->create($this->supplierId, $partner, $date, [
            ['doc_type' => 'invoice', 'doc_id' => $sale, 'amount' => 1000.00],
            ['doc_type' => 'purchase_invoice', 'doc_id' => $purchase, 'amount' => 1000.00],
        ], null, $this->userId)['agreement']['id'];
        $this->markPaid($purchase);
        self::assertTrue($this->warns($purchase), 'Rozpracovaná dohoda závazek nevyrovnává.');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'received', paid_at = NULL WHERE id = ?")->execute([$purchase]);

        $offsets->confirm($this->supplierId, $agreement, $meta);

        self::assertSame('paid', $this->documentStatus($purchase), 'Předpoklad: dohoda fakturu uhradila celou.');
        self::assertFalse($this->warns($purchase), 'Dohoda má vlastní zápis 321/311.');

        $offsets->cancel($this->supplierId, $agreement, $meta);
        $this->markPaid($purchase);
        self::assertTrue($this->warns($purchase), 'Zrušená dohoda závazek nevyrovnává, ruční „uhrazeno" se hlásí dál.');
    }

    public function testInvoiceAndCreditNoteOffsetAgainstEachOtherDoNotWarn(): void
    {
        $vendor = $this->client('Dodavatel dobropisu');
        $invoice = $this->purchaseInvoice('PF-2099-ZAP-2', $vendor, 1000.00);
        $creditNote = $this->purchaseInvoice('PF-2099-ZAP-2D', $vendor, -1000.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$invoice, $creditNote]);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 1000.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 1000.00);

        $result = $this->container->get(CreditNoteOffsetService::class)->applyForPurchase($this->supplierId, $creditNote, $this->userId);

        self::assertNull($result['reason'], 'Předpoklad: zápočet dobropisu prošel.');
        self::assertSame(['paid', 'paid'], [$this->documentStatus($invoice), $this->documentStatus($creditNote)]);
        self::assertFalse($this->warns($invoice), 'Faktura je na 321 vyrovnaná dobropisem.');
        self::assertFalse($this->warns($creditNote), 'Dobropis je na 321 vyrovnaný fakturou.');
    }

    /** Zrušený zápočet dobropisu závazek znovu otevře na obou dokladech. */
    public function testCancelledCreditNoteOffsetWarnsAgain(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('4', -1000.00);
        $offsets = $this->container->get(CreditNoteOffsetService::class);
        self::assertNull($offsets->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertFalse($this->warns($invoice));

        self::assertSame(1, $offsets->revertForDocument($this->supplierId, 'purchase_invoice', $creditNote));
        $this->markPaid($invoice);
        $this->markPaid($creditNote);

        self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)]);
        self::assertNotContains(
            $invoice,
            array_column($this->container->get(ClosingRepository::class)->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id'),
            'Vědomý rozdíl: K3 sčítá skupinu, detail chce evidovaný zápočet.',
        );
    }

    /** Částečný zápočet a ruční „uhrazeno": zbytek na 321 zůstává otevřený. */
    public function testPartialOffsetStillWarns(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('5', -200.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->markPaid($invoice);

        self::assertTrue($this->warns($invoice), 'Na 321 zbývá 800 Kč.');
        self::assertFalse($this->warns($creditNote), 'Dobropis je započtený celý.');
    }

    /** Hranice 1 Kč platí v korunách: zbytek 0,90 EUR už je otevřený závazek. */
    public function testRemainderOfForeignInvoiceIsMeasuredInCzk(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('6', -999.10);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->markPaid($invoice);
        self::assertFalse($this->warns($invoice), 'V korunách je 0,90 zaokrouhlení.');

        foreach ([['6a', -999.10, true], ['6b', -1000.00, false]] as [$suffix, $credit, $expected]) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, $credit, false, false);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id IN (?, ?)')
                ->execute([$this->currencyRow($this->supplierId, 'EUR'), $invoice, $creditNote]);
            $this->postPredpis('purchase_invoice', $invoice, '518', '321', 25000.00);
            $this->postPredpis('purchase_invoice', $creditNote, '321', '518', round(abs($credit) * 25, 2));
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $this->markPaid($invoice);
            self::assertSame($expected, $this->warns($invoice), 'Zbytek 0,90 EUR je 22,50 Kč, celý zápočet nevaruje.');
        }
    }

    /** Nezaúčtovaný dobropis na 321 nic nevyrovnal. */
    public function testOffsetAgainstUnpostedCreditNoteWarnsUntilItIsPosted(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('7', -1000.00, postCreditNote: false);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertTrue($this->warns($invoice));
        self::assertTrue($this->warns($creditNote), 'Ani sám nezaúčtovaný doklad není na 321 vyrovnaný.');

        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 1000.00);
        self::assertFalse($this->warns($invoice));
    }

    /** Totéž z pohledu dobropisu: nezaúčtovaná faktura na 321 nic nevyrovnala. */
    public function testCreditNoteOffsetAgainstUnpostedInvoiceWarnsUntilItIsPosted(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('9', -1000.00, postInvoice: false);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)]);

        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 1000.00);
        self::assertFalse($this->warns($creditNote));
    }

    /** Protějšek nesený otevíracím zápisem je na 321 stejně jako zaúčtovaný. */
    public function testCounterpartyInOpeningBalanceSettlesUntilOpeningIsReversed(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('10', -1000.00, postInvoice: false);
        $opening = $this->openingEntry($invoice, 1000.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertFalse($this->warns($creditNote));

        $posted = $this->db->pdo()->prepare('UPDATE journal_entries SET posted_at = ? WHERE id = ?');
        $posted->execute([null, $opening]);
        self::assertTrue($this->warns($creditNote), 'Nezaúčtovaný otevírací zápis nic nedokládá.');
        $posted->execute([date('Y-m-d H:i:s'), $opening]);

        $this->posting->reverse($this->supplierId, $opening, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        self::assertTrue($this->warns($creditNote));
    }

    /** Převzatá faktura uhrazená zčásti v předchozím systému: v počátečních stavech je jen započtený zbytek. */
    public function testPartlyPaidOpeningInvoiceSettledByAgreementDoesNotWarn(): void
    {
        [$purchase] = $this->confirmedAgreement('3', 600.00, function (int $id): void {
            $this->settledOutside($id, 400.00);
            $this->openingEntry($id, 600.00, 600.00);
        });

        self::assertSame('paid', $this->documentStatus($purchase), 'Předpoklad: dohoda pokryla zbytek.');
        self::assertFalse($this->warns($purchase));
    }

    public function testPartlyPaidOpeningInvoiceSettledByCreditNoteDoesNotWarn(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('11', -600.00, postInvoice: false);
        $this->settledOutside($invoice, 400.00);
        $this->openingEntry($invoice, 600.00, 600.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

        self::assertSame('paid', $this->documentStatus($invoice), 'Předpoklad: dobropis pokryl zbytek.');
        self::assertFalse($this->warns($invoice));
    }

    /** Převod bez uložené částky otevření: úhradu mimo evidenci nic nedokládá, závazek může být celý. */
    public function testOpeningInvoiceWithoutOpeningAmountStillWarns(): void
    {
        [$purchase] = $this->confirmedAgreement('4', 600.00, function (int $id): void {
            $this->settledOutside($id, 400.00);
            $this->openingEntry($id, 1000.00);
        });

        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertTrue($this->warns($purchase));
    }

    /** S vlastním předpisem je na 321 celá částka a úhrada mimo evidenci tam chybí, i když je doklad i v počátečních stavech. */
    public function testPartlySettledOutsideInvoiceWithOwnPostingStillWarns(): void
    {
        foreach (['5' => false, '6' => true] as $suffix => $opening) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, 600.00, function (int $id) use ($opening): void {
                $this->settledOutside($id, 400.00);
                $this->postPredpis('purchase_invoice', $id, '518', '321', 1000.00);
                if ($opening) {
                    $this->openingEntry($id, 600.00, 600.00);
                }
            });

            self::assertSame('paid', $this->documentStatus($purchase));
            self::assertTrue($this->warns($purchase), 'Na 321 zbývá 400 Kč.');
        }
    }

    /** Záloha odečtená jen v hlavičce závazek nesnižuje, záloha zúčtovaná 321/314 v zápisu faktury ano. */
    public function testDeductedAdvanceCountsOnlyWhenSettledInJournal(): void
    {
        foreach (['7' => false, '9' => true] as $suffix => $settled) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, 600.00, function (int $id) use ($settled): void {
                $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_paid_amount = 400 WHERE id = ?')->execute([$id]);
                $entry = $this->postPredpis('purchase_invoice', $id, '518', '321', 1000.00);
                if ($settled) {
                    $map = $this->accounts->codeToIdMap($this->supplierId);
                    $line = $this->db->pdo()->prepare('INSERT INTO journal_entry_lines (supplier_id, entry_id, account_id, side, amount, line_no) VALUES (?, ?, ?, ?, 400, ?)');
                    $line->execute([$this->supplierId, $entry, $map['321']['id'], 'debit', 3]);
                    $line->execute([$this->supplierId, $entry, $map['314']['id'], 'credit', 4]);
                }
            });

            self::assertSame('paid', $this->documentStatus($purchase), 'Předpoklad: dohoda pokryla doplatek.');
            self::assertSame(!$settled, $this->warns($purchase));
        }
    }

    /** Závazek mimo 321: dohoda ho vyrovná na účtu, kde vznikl. */
    public function testPayableOnOtherAccountIsSettledByAgreement(): void
    {
        [$purchase, $agreement] = $this->confirmedAgreement('0', 1000.00, function (int $id): void {
            $this->postPredpis('purchase_invoice', $id, '518', '325', 1000.00);
        });

        $debit = $this->db->pdo()->query("SELECT a.account_code FROM offset_agreements o
            JOIN journal_entry_lines l ON l.entry_id = o.journal_entry_id AND l.side = 'debit'
            JOIN chart_of_accounts a ON a.id = l.account_id WHERE o.id = {$agreement}")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['325'], $debit, 'Předpoklad: dohoda účtuje na skutečný závazek.');
        self::assertFalse($this->warns($purchase));
    }

    /** Faktura a dobropis na různých účtech závazku se zápočtem nevyrovnají, na stejném ano. */
    public function testCreditNoteOffsetSettlesOnlyOnTheSamePayableAccount(): void
    {
        foreach (['31' => ['321', true], '32' => ['325', false]] as $suffix => [$creditAccount, $expected]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -1000.00, false, false);
            $this->postPredpis('purchase_invoice', $invoice, '518', '325', 1000.00);
            $this->postPredpis('purchase_invoice', $creditNote, $creditAccount, '518', 1000.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

            self::assertSame([$expected, $expected], [$this->warns($invoice), $this->warns($creditNote)], "Dobropis na {$creditAccount}.");
        }
    }

    /** Dohoda potvrzená před zaúčtováním odúčtuje 321; vznikne-li závazek jinde, zůstane otevřený. */
    public function testAgreementConfirmedBeforePostingToOtherAccountWarns(): void
    {
        foreach (['33' => ['325', true], '34' => ['321', false]] as $suffix => [$account, $expected]) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, 1000.00, static function (int $id): void {});
            self::assertTrue($this->warns($purchase), 'Nezaúčtovaná faktura závazek v deníku nemá.');

            $this->postPredpis('purchase_invoice', $purchase, '518', $account, 1000.00);
            self::assertSame($expected, $this->warns($purchase), "Závazek na {$account}.");
        }
    }

    /** Dohoda za víc faktur: MD na 325 patří jiné faktuře, z jednoho zápisu to nejde rozlišit. */
    public function testAgreementForSeveralInvoicesMustCoverAllPayablesOnTheAccount(): void
    {
        foreach (['41' => ['325', [true, true]], '43' => ['321', [false, false]]] as $suffix => [$account, $expected]) {
            $partner = $this->client('Protistrana dohody ' . $suffix);
            $sale = $this->saleInvoice('20997700' . $suffix, $partner, 1500.00);
            $this->postPredpis('invoice', $sale, '311', '602', 1500.00);
            $first = $this->purchaseInvoice('PF-2099-DOH-' . $suffix . 'A', $partner, 1000.00);
            $second = $this->purchaseInvoice('PF-2099-DOH-' . $suffix . 'B', $partner, 500.00);
            $this->postPredpis('purchase_invoice', $second, '518', '325', 500.00);
            $offsets = $this->container->get(OffsetService::class);
            $date = self::YEAR . '-06-20';
            $agreement = (int) $offsets->create($this->supplierId, $partner, $date, [
                ['doc_type' => 'invoice', 'doc_id' => $sale, 'amount' => 1500.00],
                ['doc_type' => 'purchase_invoice', 'doc_id' => $first, 'amount' => 1000.00],
                ['doc_type' => 'purchase_invoice', 'doc_id' => $second, 'amount' => 500.00],
            ], null, $this->userId)['agreement']['id'];
            $offsets->confirm($this->supplierId, $agreement, ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
            self::assertFalse($this->warns($second), 'Druhá faktura je na 325 vyrovnaná.');

            $this->postPredpis('purchase_invoice', $first, '518', $account, 1000.00);

            self::assertSame($expected, [$this->warns($first), $this->warns($second)], "První faktura na {$account}.");
        }
    }

    /** Rozhoduje účet uložený ve vazbě (import XLSX dnes připouští jen 321, 325 je pojistka); stornované otevření nic nedokládá. */
    public function testOpeningInvoiceOnOtherPayableAccount(): void
    {
        $opening = 0;
        [$purchase] = $this->confirmedAgreement('44', 1000.00, function (int $id) use (&$opening): void {
            $opening = $this->openingEntry($id, 1000.00, 1000.00, '325');
        });
        self::assertFalse($this->warns($purchase));

        $this->posting->reverse($this->supplierId, $opening, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        self::assertTrue($this->warns($purchase));
    }

    public function testCreditNoteDoesNotSettleOpeningInvoiceOnOtherAccount(): void
    {
        foreach (['45' => ['325', true], '46' => ['321', false]] as $suffix => [$account, $expected]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -1000.00, postInvoice: false);
            $this->openingEntry($invoice, 1000.00, 1000.00, $account);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

            self::assertSame([$expected, $expected], [$this->warns($invoice), $this->warns($creditNote)], "Otevření na {$account}.");
        }
    }

    /** Převod bez uložené částky: celý započtený doklad je vyrovnaný, i v cizí měně. */
    public function testOpeningInvoiceWithoutOpeningAmountSettledWholeDoesNotWarn(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('47', -1000.00, false, false);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id IN (?, ?)')
            ->execute([$this->currencyRow($this->supplierId, 'EUR'), $invoice, $creditNote]);
        $this->openingEntry($invoice, 25000.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 25000.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

        self::assertFalse($this->warns($invoice));
    }

    /** Analytiky jedné syntetiky jsou jako v K3 týž účet, dobropis může být i červeným stornem. */
    public function testAnalyticAccountsAndRedStornoSettle(): void
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $analytic = [];
        foreach (['321901', '321902'] as $code) {
            $this->db->pdo()->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
                VALUES (?, ?, 'Závazky analytika', 'liability', 'credit', 0, ?, 1)")->execute([$this->supplierId, $code, $map['321']['id']]);
            $analytic[] = (int) $this->db->pdo()->lastInsertId();
        }
        [$invoice, $creditNote] = $this->creditNotePair('48', -1000.00);
        $move = $this->db->pdo()->prepare("UPDATE journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id SET l.account_id = ?
            WHERE e.supplier_id = ? AND e.source_type = 'purchase_invoice' AND e.source_id = ? AND l.account_id = ?");
        $move->execute([$analytic[0], $this->supplierId, $invoice, $map['321']['id']]);
        $move->execute([$analytic[1], $this->supplierId, $creditNote, $map['321']['id']]);
        $this->db->pdo()->prepare("UPDATE journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id
            SET l.side = IF(l.side = 'debit', 'credit', 'debit'), l.is_red_storno = 1
            WHERE e.supplier_id = ? AND e.source_type = 'purchase_invoice' AND e.source_id = ?")->execute([$this->supplierId, $creditNote]);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

        self::assertSame([false, false], [$this->warns($invoice), $this->warns($creditNote)]);
    }

    /** Dohoda připouští haléřový rozdíl stran: MD zápisu je pak o haléř nižší než závazek. */
    public function testAgreementWithHellerDifferenceDoesNotWarn(): void
    {
        $partner = $this->client('Protistrana dohody 51');
        $sale = $this->saleInvoice('2099770051', $partner, 1000.00);
        $purchase = $this->purchaseInvoice('PF-2099-DOH-51', $partner, 1000.01);
        $this->postPredpis('invoice', $sale, '311', '602', 1000.00);
        $this->postPredpis('purchase_invoice', $purchase, '518', '321', 1000.01);
        $offsets = $this->container->get(OffsetService::class);
        $date = self::YEAR . '-06-20';
        $agreement = (int) $offsets->create($this->supplierId, $partner, $date, [
            ['doc_type' => 'invoice', 'doc_id' => $sale, 'amount' => 1000.00],
            ['doc_type' => 'purchase_invoice', 'doc_id' => $purchase, 'amount' => 1000.01],
        ], null, $this->userId)['agreement']['id'];
        $offsets->confirm($this->supplierId, $agreement, ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId]);

        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertFalse($this->warns($purchase));
    }

    /** Zaúčtovaná faktura bez zápočtu varuje, i když na 321 nic nezbývá nebo je uhrazená mimo evidenci. */
    public function testPostedInvoiceWithoutOffsetStillWarns(): void
    {
        $vendor = $this->client('Dodavatel bez zápočtu');
        $settled = $this->purchaseInvoice('PF-2099-BEZ-1', $vendor, 1000.00);
        $entry = $this->postPredpis('purchase_invoice', $settled, '518', '321', 1000.00);
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $line = $this->db->pdo()->prepare('INSERT INTO journal_entry_lines (supplier_id, entry_id, account_id, side, amount, line_no) VALUES (?, ?, ?, ?, 1000, ?)');
        $line->execute([$this->supplierId, $entry, $map['321']['id'], 'debit', 3]);
        $line->execute([$this->supplierId, $entry, $map['314']['id'], 'credit', 4]);
        $outside = $this->purchaseInvoice('PF-2099-BEZ-2', $vendor, 1000.00);
        $this->postPredpis('purchase_invoice', $outside, '518', '321', 1000.00);
        $this->settledOutside($outside, 1000.00);
        $this->markPaid($settled);
        $this->markPaid($outside);

        self::assertSame([true, true], [$this->warns($settled), $this->warns($outside)]);
    }

    /** Dvojice přeúčtovaná opravným zápisem v uzavřeném období: původní zápis je živý, závazek ale nedokládá. */
    public function testRepostedPairOfAgreementOrInvoiceWarns(): void
    {
        foreach (['52' => 'offset', '53' => 'purchase_invoice'] as $suffix => $source) {
            [$purchase, $agreement] = $this->confirmedAgreement((string) $suffix);
            self::assertFalse($this->warns($purchase));
            $entry = (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE supplier_id = {$this->supplierId}
                AND source_type = '{$source}' AND source_id = " . ($source === 'offset' ? $agreement : $purchase))->fetchColumn();
            $correction = $this->repostPair($entry, $source === 'offset' ? ['325', '311'] : ['518', '325']);
            self::assertTrue($this->warns($purchase), "Přeúčtovaný zápis {$source}.");

            $this->posting->reverse($this->supplierId, $correction, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
            self::assertFalse($this->warns($purchase), 'Stornovaný opravný zápis nic nemění.');
        }
    }

    /** Otevírací zápis nese doklady celé firmy: jeho opravy ani chybějící řádek 321 (nulový zůstatek, zápis po účtech) nic nemění. */
    public function testLinesOfOpeningEntryDoNotDecide(): void
    {
        foreach (['56' => true, '57' => false] as $suffix => $closed) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -1000.00, postInvoice: false);
            $opening = $this->openingEntry($invoice, 1000.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $this->markPaid($invoice);
            self::assertSame([false, false], [$this->warns($invoice), $this->warns($creditNote)]);

            $this->repostPair($opening, ['518', '325'], $closed);
            self::assertSame([false, false], [$this->warns($invoice), $this->warns($creditNote)]);
        }
    }

    /** Doklad ve dvou otevřeních: platí novější podle data, stejně jako u úhrady, ne později založené. */
    public function testLatestOpeningByDateDecides(): void
    {
        [$purchase] = $this->confirmedAgreement('58', 1000.00, function (int $id): void {
            $this->openingEntry($id, 1000.00, 1000.00);
            $older = $this->openingEntry($id, 600.00, 600.00);
            $this->db->pdo()->prepare('UPDATE journal_entries SET entry_date = ? WHERE id = ?')->execute([(self::YEAR - 1) . '-01-01', $older]);
        });

        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertFalse($this->warns($purchase));
    }

    /** Přeúčtovaná jedna ze dvou dvojic nesmí závazek zmenšit na výši částečného zápočtu, ani protějšek doložit celý. */
    public function testRepostedPairDoesNotHideRemainder(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('54', -500.00, postInvoice: false);
        $entry = $this->postTwoPairs($invoice, 1000.00, 500.00);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_without_vat = 1500, total_with_vat = 1500 WHERE id = ?')->execute([$invoice]);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->markPaid($invoice);
        self::assertSame([true, false], [$this->warns($invoice), $this->warns($creditNote)]);

        $this->repostPair($entry, ['511', '321']);

        self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)], 'Na 321 zbývá 1000 Kč.');
    }

    /** Přeúčtovaný dobropis nedokládá zápočet ani faktuře, která je jím celá vyrovnaná. */
    public function testRepostedCreditNoteDoesNotSettleInvoice(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('59', -1000.00, postCreditNote: false);
        $entry = $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 1000.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->markPaid($invoice);
        self::assertFalse($this->warns($invoice));

        $correction = $this->repostPair($entry, ['325', '518']);
        self::assertTrue($this->warns($invoice));

        $this->posting->reverse($this->supplierId, $correction, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        self::assertFalse($this->warns($invoice));
    }

    /** Navázané přecenění převzatého dokladu (Pohoda, ABRA) nechá na 321 rozdíl, úhradu ale zápočet dokládá celou. */
    public function testRevaluationRemainderIsNotMissingPayment(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('60', -1000.00, false, false);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id IN (?, ?)')
            ->execute([$this->currencyRow($this->supplierId, 'EUR'), $invoice, $creditNote]);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 25000.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 25000.00);
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $revaluation = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-12',
            'document_no' => 'KR-60', 'description' => 'Přecenění', 'source_type' => 'manual', 'source_id' => null,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], [
            ['account_id' => $map['321']['id'], 'side' => 'debit', 'amount' => 500.00],
            ['account_id' => $map['663']['id'], 'side' => 'credit', 'amount' => 500.00],
        ]);
        $this->db->pdo()->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, fx_revaluation, fx_basis_foreign) VALUES (?, ?, 'purchase_invoice', ?, 1, 1000)")
            ->execute([$this->supplierId, $revaluation, $invoice]);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->markPaid($invoice);

        self::assertContains($invoice, array_map(intval(...), array_column(
            $this->container->get(ClosingRepository::class)->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id')),
            'Předpoklad: přecenění nechalo na 321 rozdíl, který hlásí uzávěrka.');
        self::assertFalse($this->warns($invoice));
    }

    /** Závazek rozdělený na dvě analytiky 325 je jeden závazek, ne víc možných účtů. */
    public function testPayableSplitIntoAnalyticsOfOneAccountIsSettledOnlyWhole(): void
    {
        foreach (['65' => [1000.00, false], '66' => [600.00, true]] as $suffix => [$credit, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -$credit, false, false);
            $this->postLines($invoice, [['518', 'debit', 1000.00], ['325901', 'credit', 600.00], ['325902', 'credit', 400.00]]);
            $this->postLines($creditNote, [['518', 'credit', $credit], ['325901', 'debit', 500.00], ['325902', 'debit', $credit - 500.00]]);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $this->markPaid($invoice);

            self::assertSame($warns, $this->warns($invoice), "Dobropis {$credit} z 1000.");
            if (!$warns) {
                self::assertFalse($this->warns($creditNote), 'Totéž z pohledu dobropisu.');
            }
        }
    }

    /** Dohoda se u závazku na víc analytikách 325 účtuje na 321, závazek na 325 zůstane otevřený. */
    public function testAgreementDoesNotSettlePayableSplitIntoAnalytics(): void
    {
        [$purchase, $agreement] = $this->confirmedAgreement('67', 1000.00, function (int $id): void {
            $this->postLines($id, [['518', 'debit', 1000.00], ['325901', 'credit', 600.00], ['325902', 'credit', 400.00]]);
        });
        $entry = (int) $this->db->pdo()->query("SELECT journal_entry_id FROM offset_agreements WHERE id = {$agreement}")->fetchColumn();
        self::assertSame(1000.0, $this->linesByAccountCode($entry)['321']['debit'], 'Předpoklad: dohoda účtuje na 321.');
        self::assertTrue($this->warns($purchase));
    }

    /** Část závazku na jiném závazkovém účtu nesmí vyrovnaný účet skrýt. */
    public function testPayablePartlyOnOtherAccountWarns(): void
    {
        $cases = [
            '68' => [600.00, [['518', 'debit', 1000.00], ['321', 'credit', 600.00], ['325', 'credit', 400.00]]],
            '69' => [400.00, [['518', 'debit', 600.00], ['321', 'debit', 400.00], ['325', 'credit', 1000.00]]],
            '70' => [600.00, [['518', 'debit', 1000.00], ['321', 'credit', 600.00], ['379', 'credit', 400.00]]],
        ];
        foreach ($cases as $suffix => [$amount, $lines]) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, $amount, fn (int $id) => $this->postLines($id, $lines));
            $this->markPaid($purchase);

            self::assertTrue($this->warns($purchase), "Případ {$suffix}.");
        }

        // Ani se zálohou: 400 z hlavičky, 400 zúčtovaných jen zčásti přes 314, odpočet s daňovým dokladem.
        $advances = [
            '77' => [600.00, 1000.00, 400.00, [['518', 'debit', 1000.00], ['321', 'credit', 1000.00], ['321', 'debit', 400.00], ['325', 'credit', 400.00]]],
            '78' => [810.00, 1210.00, 0.00, [['518', 'debit', 2210.00], ['321', 'credit', 1810.00], ['325', 'credit', 400.00], ['321', 'debit', 1000.00], ['314', 'credit', 1000.00]]],
            '79' => [200.00, 1000.00, 800.00, [['518', 'debit', 1000.00], ['321', 'credit', 1000.00], ['321', 'debit', 800.00], ['314', 'credit', 400.00], ['325', 'credit', 400.00]]],
        ];
        foreach ($advances as $suffix => [$amount, $total, $advance, $lines]) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, $amount, function (int $id) use ($total, $advance, $lines): void {
                $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_without_vat = ?, total_with_vat = ?, advance_paid_amount = ? WHERE id = ?')
                    ->execute([$total, $total, $advance, $id]);
                $this->postLines($id, $lines);
            });
            $this->markPaid($purchase);

            self::assertTrue($this->warns($purchase), "Případ {$suffix}: na 325 zbývá 400.");
        }

        [$invoice, $creditNote] = $this->creditNotePair('71', -600.00, false, false);
        $this->postLines($invoice, [['518', 'debit', 600.00], ['325902', 'debit', 400.00], ['325901', 'credit', 1000.00]]);
        $this->postLines($creditNote, [['325901', 'debit', 600.00], ['518', 'credit', 600.00]]);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->markPaid($invoice);
        self::assertTrue($this->warns($invoice), 'Na 325901 zbývá 400.');
    }

    /** Protějšek, který má na 321 jen část (zbytek na 325 nebo 378), vyrovnal jen ji, varují oba doklady dvojice. */
    public function testCounterpartyPartlyOnOtherAccountWarnsOnBothSides(): void
    {
        $whole = fn (string $debit, string $credit): array => [[$debit, 'debit', 1000.00], [$credit, 'credit', 1000.00]];
        $cases = [
            '72' => [$whole('518', '321'), [['321', 'debit', 600.00], ['325', 'debit', 400.00], ['518', 'credit', 1000.00]]],
            '73' => [[['518', 'debit', 1000.00], ['321', 'credit', 600.00], ['325', 'credit', 400.00]], $whole('321', '518')],
            '84' => [$whole('518', '321'), [['321', 'debit', 600.00], ['378', 'debit', 400.00], ['518', 'credit', 1000.00]]],
            '85' => [[['518', 'debit', 1000.00], ['321', 'credit', 600.00], ['378', 'credit', 400.00]], $whole('321', '518')],
        ];
        foreach ($cases as $suffix => [$invoiceLines, $creditNoteLines]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -1000.00, false, false);
            $this->postLines($invoice, $invoiceLines);
            $this->postLines($creditNote, $creditNoteLines);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

            self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)], "Případ {$suffix}.");
        }
    }

    /** Fakturu s částí mimo 321 započetly dva doklady: z deníku nejde poznat, který ji vyrovnal, varují všechny. */
    public function testInvoiceSharedByMoreOffsetsMustCoverThemAll(): void
    {
        foreach (['86' => [600.00, 'dobropisy'], '87' => [1000.00, 'dobropisy'], '88' => [600.00, 'dohoda'], '89' => [1000.00, 'dohoda']] as $suffix => [$onPayable, $kind]) {
            $post = fn (int $id) => $this->postLines($id, $onPayable < 1000.00
                ? [['518', 'debit', 1000.00], ['321', 'credit', $onPayable], ['378', 'credit', 1000.00 - $onPayable]]
                : [['518', 'debit', 1000.00], ['321', 'credit', 1000.00]]);
            if ($kind === 'dohoda') {
                [$invoice] = $this->confirmedAgreement((string) $suffix, 600.00, $post);
                $parts = [400.00];
            } else {
                $invoice = $this->purchaseInvoice('PF-2099-VIC-' . $suffix, $this->client('Dodavatel ' . $suffix), 1000.00);
                $post($invoice);
                $parts = [500.00, 500.00];
            }
            $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$invoice}")->fetchColumn();
            $documents = [$invoice];
            foreach ($parts as $i => $part) {
                $documents[] = $creditNote = $this->purchaseInvoice("PF-2099-VIC-{$suffix}-{$i}", $vendor, -$part, 'credit_note');
                $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$invoice, $creditNote]);
                $this->postPredpis('purchase_invoice', $creditNote, '321', '518', $part);
                self::assertNull($this->container->get(CreditNoteOffsetService::class)
                    ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            }

            foreach ($documents as $id) {
                self::assertSame('paid', $this->documentStatus($id), "Předpoklad, případ {$suffix}.");
                self::assertSame($onPayable < 1000.00, $this->warns($id), "Případ {$suffix}, doklad {$id}.");
            }
        }
    }

    /** Závazek protějšku nemůže krýt zápočet i peníze: faktura zaplacená celá znovu, dodavatelem vyplacený započtený dobropis. */
    public function testCounterpartyPaidAgainThroughBankWarns(): void
    {
        foreach (['93' => [300.00, -700.00, false], '94' => [300.00, -1000.00, true], '95' => [1000.00, 1000.00, true]] as $suffix => [$credit, $money, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -$credit);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            [$paid, $checked] = $money < 0.0 ? [$invoice, $creditNote] : [$creditNote, $invoice];
            self::assertFalse($this->warns($checked), "Případ {$suffix} před platbou.");

            $tx = $this->transaction($this->statement(), $money, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $paid, abs($money));
            self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);

            self::assertSame($warns, $this->warns($checked), "Případ {$suffix} po platbě.");
        }
    }

    /** Zbytek eurové faktury placený z korunového účtu: kurzový rozdíl není přeplatek, zaplacení celé faktury ano. */
    public function testForeignCounterpartyPaidFromCzkAccount(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach (['96' => [20.00, 2040.00, true, false, false], '97' => [3.00, 2425.00, true, false, false], '98' => [20.00, 2500.00, false, true, true], '99' => [20.00, 1930.00, true, false, false]] as $suffix => [$credit, $czk, $post, $warns, $unpostedWarns]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -$credit, false, false);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id IN (?, ?)')->execute([$eur, $invoice, $creditNote]);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_without_vat = 100, total_with_vat = 100 WHERE id = ?')->execute([$invoice]);
            $this->postPredpis('purchase_invoice', $invoice, '518', '321', 2500.00);
            $this->postPredpis('purchase_invoice', $creditNote, '321', '518', $credit * 25);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

            $tx = $this->transaction($this->statement(), -$czk, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $czk);
            // Rozdíl v kurzové toleranci platby se nehlásí ani před zaúčtováním, zaplacení celé faktury ano.
            self::assertSame($unpostedWarns, $this->warns($creditNote), "Případ {$suffix} před zaúčtováním platby.");
            if ($post) {
                $result = $this->service->handleTransaction($tx, $this->userId);
                self::assertSame('posted', $result['action'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');
                $entry = (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE source_type = 'bank' AND source_id = {$tx}")->fetchColumn();
                self::assertEqualsWithDelta((100.00 - $credit) * 25, $this->linesByAccountCode($entry)['321']['debit'], 0.001, 'Předpoklad: banka vyrovnala přesně zbytek.');
            }

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
            if ($post) {
                $this->service->unpost($this->supplierId, $tx, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
                self::assertSame($unpostedWarns, $this->warns($creditNote), "Případ {$suffix} po odúčtování platby.");
            }
        }
    }

    /** Banka vyrovná i převzaté přecenění faktury, tady nad kurzovou tolerancí. V jejím závazku není, protějšek proto dál nevaruje. */
    public function testRevaluedCounterpartyPaidFromCzkAccount(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        [$invoice, $creditNote] = $this->creditNotePair('S54', -20.00, false, false);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id IN (?, ?)')->execute([$eur, $invoice, $creditNote]);
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 100, total_with_vat = 100 WHERE id = ?')->execute([$invoice]);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 2500.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 500.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $revaluation = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-12',
            'document_no' => 'KR-S54', 'description' => 'Přecenění', 'source_type' => 'manual', 'source_id' => null,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], [
            ['account_id' => $map['563']['id'], 'side' => 'debit', 'amount' => 160.00],
            ['account_id' => $map['321']['id'], 'side' => 'credit', 'amount' => 160.00],
        ]);
        $pdo->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, fx_revaluation, fx_basis_foreign) VALUES (?, ?, 'purchase_invoice', ?, 1, 80)")
            ->execute([$this->supplierId, $revaluation, $invoice]);

        $tx = $this->transaction($this->statement(), -2060.00, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $invoice, 2060.00);
        $result = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $result['action'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');
        $entry = (int) $pdo->query("SELECT id FROM journal_entries WHERE source_type = 'bank' AND source_id = {$tx}")->fetchColumn();
        self::assertEqualsWithDelta(2160.00, $this->linesByAccountCode($entry)['321']['debit'], 0.001, 'Předpoklad: platba vyrovnala i přecenění.');

        self::assertFalse($this->warns($creditNote));
    }

    /**
     * Platba v jiné měně zaúčtovaná řádkem 321 bez měny dokladu (převod z Pohody a Money S3, ruční zápis): korunový řádek
     * s vyrovnaným přeceněním, kurzový zisk, který převod uložil i jako zápočet, a dolarová faktura placená z eurového účtu.
     */
    public function testCounterpartyPaidByBankEntryWithoutDocumentCurrency(): void
    {
        $currencies = ['EUR' => $this->currencyRow($this->supplierId, 'EUR'), 'USD' => $this->currencyRow($this->supplierId, 'USD')];
        $cases = [
            'S57' => ['EUR', 25, 20.00, 'CZK', 2060.00, 2080.00, null, false],
            'S58' => ['EUR', 25, 20.00, 'CZK', 1930.00, 2000.00, 70.00, false],
            'S59' => ['USD', 23, 30.00, 'EUR', 64.40, 1610.00, null, false],
            'S60' => ['USD', 23, 30.00, 'EUR', 92.00, 2300.00, null, true],
        ];
        foreach ($cases as $suffix => [$currency, $rate, $credit, $paidCurrency, $paid, $debit, $settlement, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, -$credit, false, false);
            $pdo = $this->db->pdo();
            $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = ? WHERE id IN (?, ?)')->execute([$currencies[$currency], $rate, $invoice, $creditNote]);
            $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 100, total_with_vat = 100 WHERE id = ?')->execute([$invoice]);
            $this->postPredpis('purchase_invoice', $invoice, '518', '321', 100.00 * $rate);
            $this->postPredpis('purchase_invoice', $creditNote, '321', '518', $credit * $rate);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

            $tx = $this->transaction($this->statement(), -$paid, ['match_status' => 'manual', 'currency' => $paidCurrency]);
            $this->paymentMatch($tx, $invoice, $paid);
            if ($paidCurrency !== 'CZK') {
                self::assertTrue($this->warns($creditNote), "Případ {$suffix}: platba z devizového účtu platí do zaúčtování za celý doklad.");
            }
            $entry = $this->postPredpis('bank', $tx, '321', '221', $debit);
            if ($settlement !== null) {
                $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, settled_on, amount, account_id, status, journal_entry_id) VALUES (?, 'purchase_invoice', ?, ?, ?, ?, 'confirmed', ?)")
                    ->execute([$this->supplierId, $invoice, self::YEAR . '-06-15', $settlement, $this->accounts->codeToIdMap($this->supplierId)['663']['id'], $entry]);
            }

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
            $this->posting->reverse($this->supplierId, $entry, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
            self::assertSame($paidCurrency !== 'CZK', $this->warns($creditNote), "Případ {$suffix} po odúčtování platby.");
        }
    }

    /** Přeplatek protějšku placeného v jiné měně varuje až nad kurzovou tolerancí: 4 % u převodu a pokladny, 6 % u karty. */
    public function testForeignPaymentOfCounterpartyAroundTolerance(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $register = $this->container->get(CashRegisterService::class)->create($this->supplierId, ['name' => 'Pokladna tolerance', 'account_code' => '211']);
        $cases = [
            'S61' => ['bank', 2083.00, false], 'S62' => ['bank', 2084.00, true],
            'S63' => ['card', 2127.00, false], 'S64' => ['card', 2128.00, true],
            'S65' => ['cash', 2083.00, false], 'S66' => ['cash', 2084.00, true],
        ];
        foreach ($cases as $suffix => [$channel, $paid, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            if ($channel === 'cash') {
                $this->db->pdo()->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, tax_date,
                                               description, doc_number, total_amount, currency_code, purchase_invoice_id, status, created_by)
                                           VALUES (?, ?, 'out', 'purchase_payment', ?, ?, 'Převzatá úhrada', ?, ?, 'CZK', ?, 'posted', ?)")
                    ->execute([$this->supplierId, $register, self::YEAR . '-06-18', self::YEAR . '-06-18', 'VPD-' . $suffix, $paid, $invoice, $this->userId]);
            } else {
                $tx = $this->transaction($this->statement(), -$paid, ['match_status' => 'manual']);
                $this->paymentMatch($tx, $invoice, $paid);
                if ($channel === 'card') {
                    $this->db->pdo()->prepare("UPDATE bank_transactions SET card_last4 = '1234' WHERE id = ?")->execute([$tx]);
                }
            }
            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Po malém dobropisu se platba podobá celé faktuře. Platí odeslané koruny, uvedená původní částka v měně dokladu přesně. */
    public function testPaymentAfterSmallCreditNoteIsNotTakenForWholeInvoice(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $cases = [
            'S71' => [5.00, 2422.50, false, null, false],
            'S72' => [3.00, 2600.00, false, null, true],
            'S73' => [8.00, 2400.00, true, null, false],
            'S74' => [3.00, 2480.00, true, 97.00, false],
            'S75' => [3.00, 2480.00, true, 100.00, true],
        ];
        foreach ($cases as $suffix => [$credit, $paid, $card, $original, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur, $credit);
            $tx = $this->transaction($this->statement(), -$paid, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $paid);
            $this->db->pdo()->prepare('UPDATE bank_transactions SET card_last4 = ?, original_amount = ?, original_currency = ? WHERE id = ?')
                ->execute([$card ? '1234' : null, $original, $original === null ? null : 'EUR', $tx]);
            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
            if ($suffix === 'S71') {
                $result = $this->service->handleTransaction($tx, $this->userId);
                self::assertSame('posted', $result['action'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');
                self::assertFalse($this->warns($creditNote), 'Po zaúčtování platby.');
            }
        }
    }

    /** Eurová platba jiným kurzem, rozdíl účtuje navázaný ruční zápis proti 663. Vyrovnání proti jinému účtu je úhrada navíc. */
    public function testLinkedExchangeDifferenceIsNotAnotherPayment(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach (['S76' => ['663', false], 'S77' => ['548', true]] as $suffix => [$account, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $tx = $this->transaction($this->statement(), -80.00, ['match_status' => 'manual', 'currency' => 'EUR']);
            $this->paymentMatch($tx, $invoice, 80.00);
            $this->postPredpis('bank', $tx, '321', '221', 1920.00);
            $this->linkedManualEntry([[$invoice, 'debit', 80.00]], $account);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Karta zaúčtovaná přes mezičlen 378 závazek faktury zatím nevyrovnala. Zaplacení celé faktury varuje před zaúčtováním i po něm. */
    public function testCounterpartyPaidByCardThroughClearingAccount(): void
    {
        [$invoice, $creditNote] = $this->eurOffsetPair('S67', $this->currencyRow($this->supplierId, 'EUR'));
        $tx = $this->transaction($this->statement(), -2500.00, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $invoice, 2500.00);
        $this->db->pdo()->prepare("UPDATE bank_transactions SET card_last4 = '1234' WHERE id = ?")->execute([$tx]);
        self::assertTrue($this->warns($creditNote));

        $this->postPredpis('bank', $tx, '378', '221', 2500.00);

        self::assertTrue($this->warns($creditNote));
    }

    /** Ruční zápis navázaný na protějšek mění jeho závazek. Kolik z něj na doklad připadá, se neodhaduje, varování zůstane. */
    public function testCounterpartySettledAlsoByLinkedManualEntry(): void
    {
        foreach (['S68' => 'credit_note', 'S69' => 'invoice'] as $suffix => $linked) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, $linked === 'invoice' ? -300.00 : -1000.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            [$settled, $side, $checked] = $linked === 'invoice' ? [$invoice, 'debit', $creditNote] : [$creditNote, 'credit', $invoice];
            self::assertFalse($this->warns($checked), "Případ {$suffix} před ručním zápisem.");

            $entry = $this->linkedManualEntry([[$settled, $side, 700.00]]);
            self::assertTrue($this->warns($checked), "Případ {$suffix} po ručním zápisu.");

            $this->posting->reverse($this->supplierId, $entry, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
            self::assertFalse($this->warns($checked), "Případ {$suffix} po stornu ručního zápisu.");
        }
    }

    /** Ruční zápis navázaný na samotnou fakturu závazek přesunul na 325 nebo zvýšil, zápočet proto na účtu nechal rozdíl. */
    public function testManualEntryLinkedToTheSettledInvoiceItselfWarns(): void
    {
        [$purchase] = $this->confirmedAgreement('S83');
        self::assertFalse($this->warns($purchase));
        $this->linkedManualEntry([[$purchase, 'debit', 1000.00]], '325');
        self::assertTrue($this->warns($purchase), 'Závazek leží na 325.');

        [$invoice, $creditNote] = $this->creditNotePair('S84', -1000.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertFalse($this->warns($invoice));
        $this->linkedManualEntry([[$invoice, 'credit', 200.00]], '518');
        self::assertTrue($this->warns($invoice), 'Na 321 zbývá 200 Kč.');
    }

    /** Platba v měně faktury kurzový rozdíl nenese, přeplatek nad 1 Kč proto varuje i v haléřích eura. */
    public function testOverpaymentInDocumentCurrencyHasNoTolerance(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach (['S86' => [80.00, false], 'S87' => [80.50, true]] as $suffix => [$paid, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $tx = $this->transaction($this->statement(), -$paid, ['match_status' => 'manual', 'currency' => 'EUR']);
            $this->paymentMatch($tx, $invoice, $paid);
            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Vyrovnání převzaté z ABRA je jen v navázaném zápisu, doklad o něm evidenci nemá. Počítá se protějšku i dokladu samému. */
    public function testTakenOverEntryIsAnotherSettlement(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('S78', -300.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $tx = $this->transaction($this->statement(), -700.00, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $invoice, 700.00);
        self::assertFalse($this->warns($creditNote));
        $this->takenOver($this->linkedManualEntry([[$invoice, 'debit', 400.00]], '395'));
        self::assertTrue($this->warns($creditNote), 'Část započtená před převodem je zaplacená znovu.');

        [$invoice, $creditNote] = $this->creditNotePair('S88', -1000.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertFalse($this->warns($invoice));
        $this->takenOver($this->linkedManualEntry([[$invoice, 'debit', 400.00]], '395'));
        self::assertTrue($this->warns($invoice), 'Na 321 zbývá 400 Kč na straně MD.');
    }

    /** Zápočet, který převod eviduje u dobropisu a zároveň navázaným zápisem, nejde od dvojí úhrady odlišit a varuje dál. */
    public function testOffsetRecordedTwiceByTakeoverKeepsWarning(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('S89', -300.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->takenOver($this->linkedManualEntry([[$invoice, 'debit', 1000.00]], '395'));
        $this->takenOver($this->linkedManualEntry([[$creditNote, 'credit', 300.00]], '395'));

        self::assertTrue($this->warns($creditNote));
    }

    /** Faktura zčásti uhrazená před převodem, bez uložené neuhrazené části: kolik je na 321, nejde určit, dobropis varuje. */
    public function testCounterpartyInOpeningWithoutStoredRestWarns(): void
    {
        foreach (['S90' => [null, true], 'S91' => [600.00, false]] as $suffix => [$stored, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, -300.00, postInvoice: false);
            $this->settledOutside($invoice, 400.00);
            $this->openingEntry($invoice, 600.00, $stored);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $tx = $this->transaction($this->statement(), -300.00, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, 300.00);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Totéž u faktury s vlastním zápisem a u faktury v počátečních stavech s odečtenou zálohou. */
    public function testCounterpartyWithUnknownRestOnAccountWarns(): void
    {
        foreach (['S97' => 'settled_outside_amount', 'S98' => 'advance_paid_amount'] as $suffix => $column) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, -400.00, postInvoice: $suffix === 'S97');
            if ($suffix === 'S98') {
                $this->openingEntry($invoice, 1000.00);
            }
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $tx = $this->transaction($this->statement(), -600.00, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, 600.00);
            self::assertFalse($this->warns($creditNote), "Případ {$suffix}: předpoklad, závazek 1000 je vyrovnaný přesně.");

            $this->db->pdo()->prepare("UPDATE purchase_invoices SET {$column} = 400 WHERE id = ?")->execute([$invoice]);
            self::assertTrue($this->warns($creditNote), "Případ {$suffix}: 400 Kč je uhrazených dvakrát.");
        }
    }

    /** Korunová pokladna u eurové faktury: uložená částka v měně dokladu platí přesně, bez kurzové tolerance. */
    public function testForeignCounterpartyPaidByCashWithDocumentAmount(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $register = $this->container->get(CashRegisterService::class)->create($this->supplierId, ['name' => 'Pokladna S99', 'account_code' => '211']);
        foreach (['S99' => [80.00, false], 'S100' => [81.00, true]] as $suffix => [$amount, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $this->db->pdo()->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, tax_date,
                                           description, doc_number, total_amount, settled_document_amount, currency_code, purchase_invoice_id, status, created_by)
                                       VALUES (?, ?, 'out', 'purchase_payment', ?, ?, 'Úhrada', ?, 2200, ?, 'CZK', ?, 'posted', ?)")
                ->execute([$this->supplierId, $register, self::YEAR . '-06-21', self::YEAR . '-06-21', 'VPD-' . $suffix, $amount, $invoice, $this->userId]);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Protějšek vyrovnaný bankou, zápočtem proti účtu, dohodou a dobropisem dohromady přesně, potom o 2 Kč víc. */
    public function testCounterpartySettledByFourChannels(): void
    {
        [$invoice] = $this->confirmedAgreement('S92', 100.00);
        $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$invoice}")->fetchColumn();
        $creditNote = $this->purchaseInvoice('PF-2099-DOH-S92D', $vendor, -300.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$invoice, $creditNote]);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 300.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $this->container->get(InvoiceSettlementService::class)->create($this->supplierId, 'purchase_invoice', $invoice, [
            'settled_on' => self::YEAR . '-06-21', 'amount' => 200.00,
            'account_id' => $this->accounts->codeToIdMap($this->supplierId)['378']['id'],
        ], $this->userId);
        foreach ([400 => false, 2 => true] as $paid => $warns) {
            $tx = $this->transaction($this->statement(), -(float) $paid, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, (float) $paid);
            self::assertSame($warns, $this->warns($creditNote), "Platba {$paid} Kč.");
        }
    }

    /** Zápočet eurové faktury proti účtu založený v aplikaci je úhrada, ne kurzový rozdíl z převodu. */
    public function testForeignCounterpartySettledAgainstAccount(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach (['S93' => '378', 'S111' => '663'] as $suffix => $account) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $this->container->get(InvoiceSettlementService::class)->create($this->supplierId, 'purchase_invoice', $invoice, [
                'settled_on' => self::YEAR . '-06-21', 'amount' => 80.00,
                'account_id' => $this->accounts->codeToIdMap($this->supplierId)[$account]['id'],
            ], $this->userId);
            self::assertFalse($this->warns($creditNote), "Případ {$suffix}.");

            $tx = $this->transaction($this->statement(), -10.00, ['match_status' => 'manual', 'currency' => 'EUR']);
            $this->paymentMatch($tx, $invoice, 10.00);
            self::assertTrue($this->warns($creditNote), "Případ {$suffix}: faktura je zaplacená o 10 EUR navíc.");
        }
    }

    /** Zápočet navázaný převodem na zápis banky je v Kč: na 563/663 kurzový rozdíl, jinde další vyrovnání bez přepočtu kurzem. */
    public function testConvertedSettlementOutsideExchangeAccountsCounts(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $cases = [
            'S104' => ['bank', '663', 2000.00, 500.00, false], 'S105' => ['bank', '395', 2000.00, 500.00, true],
            'S114' => ['bank', '648', 1990.00, 10.00, false], 'S115' => ['cash', '663', 2000.00, 500.00, false],
        ];
        foreach ($cases as $suffix => [$source, $account, $paid, $amount, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $tx = $this->transaction($this->statement(), -$paid, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $paid);
            $entry = $this->postPredpis($source, $tx, '321', '221', $paid);
            $this->db->pdo()->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, settled_on, amount, account_id, status, journal_entry_id) VALUES (?, 'purchase_invoice', ?, ?, ?, ?, 'confirmed', ?)")
                ->execute([$this->supplierId, $invoice, self::YEAR . '-06-15', $amount, $this->accounts->codeToIdMap($this->supplierId)[$account]['id'], $entry]);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Účty kurzových rozdílů podle vyhlášky 504 jsou 545/645: v převzatém zápočtu i v navázaném ručním zápisu. */
    public function testExchangeAccountsFollowAccountingFramework(): void
    {
        $pdo = $this->db->pdo();
        if (!isset($this->accounts->codeToIdMap($this->supplierId)['645'])) {
            $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
                VALUES (?, '645', 'Kurzové zisky', 'revenue', 'credit', 1, NULL, 1)")->execute([$this->supplierId]);
        }
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $notes = [];
        $cases = [
            'S108' => ['settlement', '645'], 'S109' => ['debit', '645'], 'S110' => ['debit', '663'],
            'S112' => ['credit', '563'], 'S113' => ['credit', '545'],
        ];
        foreach ($cases as $suffix => [$channel, $account]) {
            [$invoice, $notes[$suffix]] = $this->eurOffsetPair($suffix, $eur);
            $tx = $this->transaction($this->statement(), -80.00, ['match_status' => 'manual', 'currency' => 'EUR']);
            $this->paymentMatch($tx, $invoice, 80.00);
            $entry = $this->postPredpis('bank', $tx, '321', '221', 2000.00);
            if ($channel !== 'settlement') {
                $this->linkedManualEntry([[$invoice, $channel, 80.00]], $account);
                continue;
            }
            $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, settled_on, amount, account_id, status, journal_entry_id) VALUES (?, 'purchase_invoice', ?, ?, 80, ?, 'confirmed', ?)")
                ->execute([$this->supplierId, $invoice, self::YEAR . '-06-15', $this->accounts->codeToIdMap($this->supplierId)[$account]['id'], $entry]);
        }
        $warnings = fn (): array => array_keys(array_filter(array_map($this->warns(...), $notes)));
        self::assertSame(['S108', 'S109', 'S113'], $warnings(), 'Vyhláška 500.');

        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, ?, 'cz_504')")
            ->execute([$this->supplierId, self::YEAR . '-01-01']);
        self::assertSame(['S110', 'S112'], $warnings(), 'Vyhláška 504.');

        $pdo->prepare('UPDATE supplier_accounting_frameworks SET effective_from = ? WHERE supplier_id = ? AND effective_from = ?')
            ->execute([self::YEAR . '-12-31', $this->supplierId, self::YEAR . '-01-01']);
        self::assertSame(['S108', 'S109', 'S113'], $warnings(), 'Vyhláška se změnila až po zápisech, posuzují se podle té v den zápisu.');

        $pdo->exec("UPDATE journal_entries SET entry_date = '" . self::YEAR . "-12-31' WHERE supplier_id = {$this->supplierId} AND source_type IN ('manual', 'bank')");
        self::assertSame(['S110', 'S112'], $warnings(), 'Zápisy po změně vyhlášky, doklady před ní.');
    }

    /** Korunový doklad kurzový rozdíl nemá, ruční zápis proti 663 jeho závazek mění. */
    public function testExchangeAccountOnCzkInvoiceWarns(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('S116', -1000.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        self::assertFalse($this->warns($invoice));

        $this->linkedManualEntry([[$invoice, 'debit', 200.00]], '663');

        self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)]);
    }

    /** U platby v jiné měně nejde kurzový rozdíl od přeplatku odlišit, do tolerance nevaruje, ani když zbytek přišel v měně dokladu. */
    public function testExcessWithinToleranceOfForeignPartDoesNotWarn(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach (['S106' => [1030.00, false], 'S107' => [1050.00, true]] as $suffix => [$czk, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $tx = $this->transaction($this->statement(), -40.00, ['match_status' => 'manual', 'currency' => 'EUR']);
            $this->paymentMatch($tx, $invoice, 40.00);
            $tx = $this->transaction($this->statement(), -$czk, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $czk);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Korunová faktura placená z eurového účtu: do zaúčtování platí platba za celý doklad, potom odeslanými korunami. */
    public function testCzkCounterpartyPaidFromEuroAccount(): void
    {
        $this->currencyRow($this->supplierId, 'EUR');
        [$invoice, $creditNote] = $this->creditNotePair('S94', -300.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $tx = $this->transaction($this->statement(), -28.00, ['match_status' => 'manual', 'currency' => 'EUR']);
        $this->paymentMatch($tx, $invoice, 28.00);
        self::assertTrue($this->warns($creditNote));
        $entry = $this->postPredpis('bank', $tx, '321', '221', 700.00);
        self::assertFalse($this->warns($creditNote));
        $this->posting->reverse($this->supplierId, $entry, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        self::assertTrue($this->warns($creditNote));
    }

    /** Karetní tolerance 6 % platí jen pro část zaplacenou kartou, převod má dál 4 %. */
    public function testCardToleranceAppliesOnlyToCardPart(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach (['S95' => [1985.00, false], 'S96' => [1987.00, true]] as $suffix => [$transfer, $warns]) {
            [$invoice, $creditNote] = $this->eurOffsetPair($suffix, $eur);
            $card = $this->transaction($this->statement(), -100.00, ['match_status' => 'manual']);
            $this->db->pdo()->prepare("UPDATE bank_transactions SET card_last4 = '1234' WHERE id = ?")->execute([$card]);
            $this->paymentMatch($card, $invoice, 100.00);
            $tx = $this->transaction($this->statement(), -$transfer, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $transfer);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Ruční zápis společný dvěma fakturám: bez rozpisu, s rozpisem jen na druhou z nich a přesun mezi nimi na témže účtu. */
    public function testManualEntrySharedByTwoInvoices(): void
    {
        foreach (['S79' => false, 'S80' => true, 'S81' => null] as $suffix => $allocated) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, -300.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $other = $this->purchaseInvoice('PF-2099-SPOL-' . $suffix, $this->client('Druhá faktura ' . $suffix), 1000.00);
            $this->postPredpis('purchase_invoice', $other, '518', '321', 1000.00);
            self::assertFalse($this->warns($creditNote));
            $entry = $allocated === null
                ? $this->linkedManualEntry([[$invoice, 'debit', 400.00], [$other, 'credit', 400.00]], '321')
                : $this->linkedManualEntry([[$invoice, 'debit', 400.00], [$other, 'debit', 1000.00]], '365');
            if ($allocated === true) {
                $line = $this->db->pdo()->query("SELECT line_no, account_id FROM journal_entry_lines WHERE entry_id = {$entry} AND amount = 1000 AND side = 'debit'")->fetch(\PDO::FETCH_ASSOC);
                $this->db->pdo()->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, doc_type, doc_id, amount, kind) VALUES (?, ?, ?, ?, 'debit', 'purchase_invoice', ?, 1000, 'settlement')")
                    ->execute([$this->supplierId, $entry, $line['line_no'], $line['account_id'], $other]);
            }
            self::assertTrue($this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Záloha účtovaná přímo na 321: zápis faktury ji neodečetl, proto nedokládá, kolik zbývá. Zúčtovaná záloha nevadí. */
    public function testCounterpartyWithAdvanceOutsideItsPostingWarns(): void
    {
        foreach (['S101' => [false, 600.00, true], 'S102' => [true, 300.00, false], 'S103' => [true, 600.00, true]] as $suffix => [$settled, $paid, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, -300.00, postInvoice: false);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_paid_amount = 400 WHERE id = ?')->execute([$invoice]);
            $entry = $this->postPredpis('purchase_invoice', $invoice, '518', '321', 1000.00);
            if ($settled) {
                $map = $this->accounts->codeToIdMap($this->supplierId);
                $line = $this->db->pdo()->prepare('INSERT INTO journal_entry_lines (supplier_id, entry_id, account_id, side, amount, line_no) VALUES (?, ?, ?, ?, 400, ?)');
                $line->execute([$this->supplierId, $entry, $map['321']['id'], 'debit', 3]);
                $line->execute([$this->supplierId, $entry, $map['314']['id'], 'credit', 4]);
            }
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $tx = $this->transaction($this->statement(), -$paid, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $paid);

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Platba spárovaná s protějškem i zapsaná ručně je v evidenci dvakrát, dokud se jedna z evidencí nezruší. */
    public function testPaymentMatchedAndEnteredManuallyWarns(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('S82', -300.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $tx = $this->transaction($this->statement(), -700.00, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $invoice, 700.00);
        self::assertFalse($this->warns($creditNote), 'Spárovaná platba platí i před zaúčtováním.');

        $this->linkedManualEntry([[$invoice, 'debit', 700.00]], '221');

        self::assertTrue($this->warns($creditNote));
    }

    /** Zbytek protějšku uhrazený pokladnou nebo zápočtem proti účtu závazek kryje přesně, dobropis nevaruje. */
    public function testCounterpartyRestPaidByCashOrSettlement(): void
    {
        foreach (['S55', 'S56'] as $suffix) {
            [$invoice, $creditNote] = $this->creditNotePair($suffix, -300.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            if ($suffix === 'S55') {
                $register = $this->container->get(CashRegisterService::class)->create($this->supplierId, ['name' => 'Pokladna S55', 'account_code' => '211']);
                $intake = $this->container->get(CashIntakeService::class);
                $request = ['invoice_id' => $invoice, 'action' => 'settle', 'date' => self::YEAR . '-06-21', 'cash_register_id' => $register];
                $preview = $intake->preview($this->supplierId, $request, true);
                self::assertSame([null, 700.0], [$preview['blocked'], (float) $preview['amount']]);
                $intake->process($this->supplierId, $this->userId, $request + ['token' => $preview['token']], true);
            } else {
                $this->container->get(InvoiceSettlementService::class)->create($this->supplierId, 'purchase_invoice', $invoice, [
                    'settled_on' => self::YEAR . '-06-21', 'amount' => 700.00,
                    'account_id' => $this->accounts->codeToIdMap($this->supplierId)['378']['id'],
                ], $this->userId);
            }
            self::assertSame('paid', $this->documentStatus($invoice));

            self::assertFalse($this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Platba za víc dokladů kryje protějšek jen jeho dílem, i když je druhý doklad na jiném účtu. */
    public function testCounterpartyPaidTogetherWithOtherAccount(): void
    {
        foreach (['50' => [700.00, false], '51' => [1000.00, true]] as $suffix => [$paid, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair('S' . $suffix, -300.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $receipt = $this->purchaseInvoice('PF-2099-SPOLU-' . $suffix, $this->client('Účtenka ' . $suffix), 1000.00);
            $this->postPredpis('purchase_invoice', $receipt, '518', '325', 1000.00);

            $tx = $this->transaction($this->statement(), -(1000.00 + $paid), ['match_status' => 'manual']);
            $this->paymentMatch($tx, $invoice, $paid);
            $this->paymentMatch($tx, $receipt, 1000.00);
            $result = $this->service->handleTransaction($tx, $this->userId);
            self::assertSame('posted', $result['action'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');

            self::assertSame($warns, $this->warns($creditNote), "Případ {$suffix}.");
        }
    }

    /** Eurová platba dvou faktur s různým kurzem vyrovná každou jejím kurzem, poměr částek v Kč by nesouhlasil. */
    public function testForeignPaymentOfTwoInvoicesWithDifferentRates(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        [$invoice, $creditNote] = $this->creditNotePair('S52', -20.00, false, false);
        $other = $this->purchaseInvoice('PF-2099-SPOLU-52', $this->client('Druhá eurová faktura'), 100.00);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 24 WHERE id IN (?, ?)')->execute([$eur, $invoice, $creditNote]);
        $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id = ?')->execute([$eur, $other]);
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 100, total_with_vat = 100 WHERE id = ?')->execute([$invoice]);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 2400.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 480.00);
        $this->postPredpis('purchase_invoice', $other, '518', '321', 2500.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

        $tx = $this->transaction($this->statement(), -180.00, ['match_status' => 'manual', 'currency' => 'EUR']);
        $this->paymentMatch($tx, $other, 100.00);
        $this->paymentMatch($tx, $invoice, 80.00);
        $this->postPredpis('bank', $tx, '321', '221', 4420.00);

        self::assertFalse($this->warns($creditNote));
    }

    /** Vrácený přeplatek se od úhrad protějšku odečte, zaúčtovaný i nezaúčtovaný. */
    public function testReturnedOverpaymentOfCounterpartyDoesNotWarn(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('S53', -300.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $payment = $this->transaction($this->statement(), -1000.00, ['match_status' => 'manual']);
        $this->paymentMatch($payment, $invoice, 1000.00);
        self::assertSame('posted', $this->service->handleTransaction($payment, $this->userId)['action']);
        self::assertTrue($this->warns($creditNote), 'Faktura je zaplacená celá i s dobropisem.');

        $refund = $this->transaction($this->statement(), 300.00, ['match_status' => 'manual']);
        $this->paymentMatch($refund, $invoice, 300.00);
        self::assertFalse($this->warns($creditNote), 'Dodavatel přeplatek vrátil.');
        $this->postPredpis('bank', $refund, '221', '321', 300.00);
        self::assertFalse($this->warns($creditNote), 'Vratka je i v deníku.');
    }

    /** Převod z Money S3 započítává i doklady v různé měně, částka zápočtu je vždy v měně faktury. */
    public function testOffsetOfDocumentsInDifferentCurrencies(): void
    {
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        $cases = [
            '90' => [[40.00, 25.0], [-1000.00, null], 1000.00, 40.00, [false, false]],
            '91' => [[2000.00, null], [-80.00, 25.0], 2000.00, 1000.00, [true, true]],
        ];
        foreach ($cases as $suffix => [$invoiceMoney, $creditMoney, $czk, $amount, $expected]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -1000.00, false, false);
            foreach ([[$invoice, $invoiceMoney], [$creditNote, $creditMoney]] as [$id, [$total, $rate]]) {
                $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_without_vat = ?, total_with_vat = ?, exchange_rate = ?, currency_id = COALESCE(?, currency_id) WHERE id = ?')
                    ->execute([$total, $total, $rate, $rate === null ? null : $eur, $id]);
            }
            $this->postPredpis('purchase_invoice', $invoice, '518', '321', $czk);
            $this->postPredpis('purchase_invoice', $creditNote, '321', '518', $czk);
            $this->db->pdo()->prepare("INSERT INTO credit_note_offsets (supplier_id, doc_type, credit_note_id, invoice_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, ?, ?)")
                ->execute([$this->supplierId, $creditNote, $invoice, $amount, self::YEAR . '-06-20']);
            $this->markPaid($invoice);
            $this->markPaid($creditNote);

            self::assertSame($expected, [$this->warns($invoice), $this->warns($creditNote)], "Případ {$suffix}.");
        }
    }

    /** Vlastní předpis 381/325 má přednost před počátečním stavem na 321. */
    public function testOwnPayableElsewhereOverridesOpeningBalance(): void
    {
        [$purchase] = $this->confirmedAgreement('92', 600.00, function (int $id): void {
            $this->settledOutside($id, 400.00);
            $this->postPredpis('purchase_invoice', $id, '381', '325', 1000.00);
            $this->openingEntry($id, 600.00, 600.00);
        });

        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertTrue($this->warns($purchase), 'Na 325 zbývá 1000.');
    }

    /** Pohledávka, časové rozlišení, srážková daň ani záloha nejsou závazek vůči dodavateli a vyrovnanou 321 nezpochybní. */
    public function testOtherCreditedAccountsAreNotPayable(): void
    {
        foreach (['74' => '378', '75' => '381', '76' => '315', '80' => '342', '81' => '314', '82' => '052'] as $suffix => $account) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, 800.00, function (int $id) use ($account): void {
                $this->postLines($id, [['518', 'debit', 1000.00], [$account, 'credit', 200.00], ['321', 'credit', 800.00]]);
            });
            $this->markPaid($purchase);

            self::assertFalse($this->warns($purchase), "Dal na {$account}.");
        }
    }

    /** Analytiky 321 se sčítají jako v uzávěrkové kontrole K3, ani ona doklad nehlásí. */
    public function testOppositeAnalyticsOfDefaultAccountAreSummed(): void
    {
        [$purchase] = $this->confirmedAgreement('83', 600.00, function (int $id): void {
            $this->postLines($id, [['518', 'debit', 600.00], ['321902', 'debit', 400.00], ['321901', 'credit', 1000.00]]);
        });
        $this->markPaid($purchase);

        self::assertFalse($this->warns($purchase));
        self::assertNotContains($purchase, array_map(intval(...), array_column(
            $this->container->get(ClosingRepository::class)->paidPurchasesOpenSaldo($this->supplierId, self::YEAR . '-12-31'), 'id')));
    }

    /** Předpis s víc možnými závazky (381 a 325) se posuzuje na 321 jako při zaúčtování dohody. */
    public function testAmbiguousPayableIsJudgedOnDefaultAccount(): void
    {
        foreach (['61' => ['321', false], '62' => ['325', true]] as $suffix => [$account, $warns]) {
            [$invoice, $creditNote] = $this->creditNotePair((string) $suffix, -1000.00, false, false);
            $this->postPredpis('purchase_invoice', $invoice, '381', $account, 1000.00);
            $this->postPredpis('purchase_invoice', $creditNote, $account, '381', 1000.00);
            self::assertNull($this->container->get(CreditNoteOffsetService::class)
                ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
            $this->markPaid($invoice);

            self::assertSame($warns, $this->warns($invoice), "Závazek na {$account}.");
        }

        [$purchase, $agreement] = $this->confirmedAgreement('63', 1000.00, function (int $id): void {
            $this->postPredpis('purchase_invoice', $id, '381', '325', 1000.00);
        });
        $entry = (int) $this->db->pdo()->query("SELECT journal_entry_id FROM offset_agreements WHERE id = {$agreement}")->fetchColumn();
        self::assertSame(1000.0, $this->linesByAccountCode($entry)['321']['debit'], 'Dohoda se při nejednoznačném závazku účtuje na 321.');
        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertTrue($this->warns($purchase), 'Závazek na 325 zůstal otevřený.');
    }

    /** Zbytek po částečné dohodě uhradí hromadné zpracování hotovosti, storno pokladního dokladu závazek znovu otevře. */
    public function testRemainderPaidByCashIntakeDoesNotWarnUntilItIsReversed(): void
    {
        [$purchase] = $this->confirmedAgreement('64', 600.00);
        $register = $this->container->get(CashRegisterService::class)->create($this->supplierId, ['name' => 'Pokladna 64', 'account_code' => '211']);
        $intake = $this->container->get(CashIntakeService::class);
        $request = ['invoice_id' => $purchase, 'action' => 'settle', 'date' => self::YEAR . '-06-21', 'cash_register_id' => $register];
        $preview = $intake->preview($this->supplierId, $request, true);
        self::assertSame([null, 400.0], [$preview['blocked'], (float) $preview['amount']]);

        $result = $intake->process($this->supplierId, $this->userId, $request + ['token' => $preview['token']], true);

        self::assertSame('issued', $result['status']);
        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertFalse($this->warns($purchase));

        $this->container->get(CashDocumentService::class)->reverse($this->supplierId, (int) $result['cash_document_id'],
            ['reason' => 'Test', 'entry_date' => self::YEAR . '-06-22'], $this->userId);
        self::assertSame('booked', $this->documentStatus($purchase));
        $this->markPaid($purchase);
        self::assertTrue($this->warns($purchase), 'Stornovaná pokladní úhrada nic nedokládá a dohoda kryje jen část.');
    }

    /** Dvojice přeúčtovaná u jedné faktury dohody nesnižuje, co má MD dohody krýt za ostatní. */
    public function testRepostedInvoiceStillCountsAmongAgreementPayables(): void
    {
        $partner = $this->client('Protistrana dohody 55');
        $sale = $this->saleInvoice('2099770055', $partner, 2000.00);
        $this->postPredpis('invoice', $sale, '311', '602', 2000.00);
        $first = $this->purchaseInvoice('PF-2099-DOH-55A', $partner, 1000.00);
        $second = $this->purchaseInvoice('PF-2099-DOH-55B', $partner, 1000.00);
        $this->postPredpis('purchase_invoice', $second, '518', '325', 1000.00);
        $offsets = $this->container->get(OffsetService::class);
        $date = self::YEAR . '-06-20';
        $agreement = (int) $offsets->create($this->supplierId, $partner, $date, [
            ['doc_type' => 'invoice', 'doc_id' => $sale, 'amount' => 2000.00],
            ['doc_type' => 'purchase_invoice', 'doc_id' => $first, 'amount' => 1000.00],
            ['doc_type' => 'purchase_invoice', 'doc_id' => $second, 'amount' => 1000.00],
        ], null, $this->userId)['agreement']['id'];
        $offsets->confirm($this->supplierId, $agreement, ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $entry = $this->postPredpis('purchase_invoice', $first, '518', '325', 1000.00);
        $this->repostPair($entry, ['511', '325']);

        self::assertSame([true, true], [$this->warns($first), $this->warns($second)], 'MD 325 je 1000, závazky na něm 2000.');
    }

    /** Převzatý doklad účtovaný po řádcích: závazek je součet všech zápisů skupiny. */
    public function testPayablePostedInSeveralEntriesIsCountedWhole(): void
    {
        foreach (['21' => [600.00, true], '22' => [1000.00, false]] as $suffix => [$amount, $expected]) {
            [$purchase] = $this->confirmedAgreement((string) $suffix, $amount, function (int $id): void {
                $map = $this->accounts->codeToIdMap($this->supplierId);
                $entries = [];
                foreach ([600.00, 400.00] as $i => $part) {
                    $entries[] = $this->journal->insert([
                        'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-10',
                        'document_no' => "SKUPINA-{$id}-{$i}", 'description' => 'Řádek předpisu', 'source_type' => 'manual', 'source_id' => null,
                        'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
                    ], [
                        ['account_id' => $map['518']['id'], 'side' => 'debit', 'amount' => $part],
                        ['account_id' => $map['321']['id'], 'side' => 'credit', 'amount' => $part],
                    ]);
                }
                $this->container->get(DocumentPostingGroup::class)->attach($this->supplierId, 'purchase_invoice', $id, $entries);
            });
            $this->markPaid($purchase);

            self::assertSame($expected, $this->warns($purchase), "Dohoda na {$amount} z 1000.");
        }
    }

    /** Dohoda a dobropis se na jedné faktuře sčítají. */
    public function testAgreementAndCreditNoteTogetherSettleInvoice(): void
    {
        [$purchase] = $this->confirmedAgreement('23', 600.00);
        $this->markPaid($purchase);
        self::assertTrue($this->warns($purchase));
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'booked', paid_at = NULL WHERE id = ?")->execute([$purchase]);

        $vendor = (int) $this->db->pdo()->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$purchase}")->fetchColumn();
        $creditNote = $this->purchaseInvoice('PF-2099-DOH-23D', $vendor, -400.00, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$purchase, $creditNote]);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 400.00);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);

        self::assertSame('paid', $this->documentStatus($purchase));
        self::assertFalse($this->warns($purchase));
        self::assertFalse($this->warns($creditNote));
    }

    /** Převzatý zápočet dobropisu s jiným kurzem: kurzový rozdíl na 321 zůstává. */
    public function testCreditNoteWithDifferentRateLeavesPayableOpen(): void
    {
        [$invoice, $creditNote] = $this->creditNotePair('24', -1000.00, false, false);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        $eur = $this->currencyRow($this->supplierId, 'EUR');
        foreach ([[$invoice, 25], [$creditNote, 24]] as [$id, $rate]) {
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = ? WHERE id = ?')->execute([$eur, $rate, $id]);
        }
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 25000.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', 24000.00);

        self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)], 'Na 321 zbývá 1000 Kč.');
        $this->linkedManualEntry([[$invoice, 'debit', 1000.00]], '663');
        self::assertSame([true, true], [$this->warns($invoice), $this->warns($creditNote)], 'Zápočet závazek dál nekryje celý.');
    }

    /** Dohoda se zápisem stornovaným přímo v deníku závazek nevyrovnává. */
    public function testAgreementWithReversedEntryWarns(): void
    {
        [$purchase, $agreement] = $this->confirmedAgreement('8');
        self::assertFalse($this->warns($purchase));
        $entry = (int) $this->db->pdo()->query("SELECT journal_entry_id FROM offset_agreements WHERE id = {$agreement}")->fetchColumn();

        $this->posting->reverse($this->supplierId, $entry, ['user_id' => $this->userId, 'posted_by' => $this->userId]);

        self::assertTrue($this->warns($purchase));
    }

    /** Úhrada mimo evidenci nemá zápis v deníku, závazek zůstává otevřený. */
    public function testInvoiceSettledOutsideStillWarns(): void
    {
        $purchase = $this->purchaseInvoice('PF-2099-ZAP-3', $this->client('Dodavatel mimo evidenci'), 1000.00);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET settled_outside_amount = 1000 WHERE id = ?')->execute([$purchase]);
        $this->markPaid($purchase);

        self::assertTrue($this->warns($purchase));
    }

    /** @param list<array{0:string, 1:string, 2:float}> $lines účet, strana, částka; chybějící analytiky se založí */
    private function postLines(int $id, array $lines): void
    {
        foreach ($lines as [$code]) {
            if (strlen($code) > 3) {
                $this->analyticAccount($this->supplierId, $code, 'Analytika ' . $code);
            }
        }
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-10',
            'document_no' => 'RADKY-' . $id, 'description' => 'Předpis', 'source_type' => 'purchase_invoice', 'source_id' => $id,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2]], $lines));
    }

    /** @return array{0:int, 1:int} [faktura 1000, dobropis] */
    private function creditNotePair(string $suffix, float $credit, bool $postCreditNote = true, bool $postInvoice = true): array
    {
        $vendor = $this->client('Dodavatel zápočtu ' . $suffix);
        $invoice = $this->purchaseInvoice('PF-2099-ZAP-' . $suffix, $vendor, 1000.00);
        $creditNote = $this->purchaseInvoice('PF-2099-ZAP-' . $suffix . 'D', $vendor, $credit, 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$invoice, $creditNote]);
        if ($postInvoice) {
            $this->postPredpis('purchase_invoice', $invoice, '518', '321', 1000.00);
        }
        if ($postCreditNote) {
            $this->postPredpis('purchase_invoice', $creditNote, '321', '518', abs($credit));
        }
        return [$invoice, $creditNote];
    }

    /**
     * @param (\Closure(int): void)|null $post zaúčtování faktury, výchozí předpis 1000 Kč
     * @return array{0:int, 1:int} [přijatá faktura 1000, dohoda na $amount]
     */
    private function confirmedAgreement(string $suffix, float $amount = 1000.00, ?\Closure $post = null): array
    {
        $partner = $this->client('Protistrana dohody ' . $suffix);
        $sale = $this->saleInvoice('20997700' . str_pad($suffix, 2, '0', STR_PAD_LEFT), $partner, 1000.00);
        $purchase = $this->purchaseInvoice('PF-2099-DOH-' . $suffix, $partner, 1000.00);
        $this->postPredpis('invoice', $sale, '311', '602', 1000.00);
        $post === null ? $this->postPredpis('purchase_invoice', $purchase, '518', '321', 1000.00) : $post($purchase);
        $offsets = $this->container->get(OffsetService::class);
        $date = self::YEAR . '-06-20';
        $agreement = (int) $offsets->create($this->supplierId, $partner, $date, [
            ['doc_type' => 'invoice', 'doc_id' => $sale, 'amount' => $amount],
            ['doc_type' => 'purchase_invoice', 'doc_id' => $purchase, 'amount' => $amount],
        ], null, $this->userId)['agreement']['id'];
        $offsets->confirm($this->supplierId, $agreement, ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        return [$purchase, $agreement];
    }

    /** @return array{0:int, 1:int} [faktura 100 EUR kurzem 25, dobropis], zaúčtované a započtené, s dobropisem 20 EUR zbývá 2 000 Kč */
    private function eurOffsetPair(string $suffix, int $eur, float $credit = 20.00): array
    {
        [$invoice, $creditNote] = $this->creditNotePair($suffix, -$credit, false, false);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id IN (?, ?)')->execute([$eur, $invoice, $creditNote]);
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 100, total_with_vat = 100 WHERE id = ?')->execute([$invoice]);
        $this->postPredpis('purchase_invoice', $invoice, '518', '321', 2500.00);
        $this->postPredpis('purchase_invoice', $creditNote, '321', '518', $credit * 25);
        self::assertNull($this->container->get(CreditNoteOffsetService::class)
            ->applyForPurchase($this->supplierId, $creditNote, $this->userId)['reason']);
        return [$invoice, $creditNote];
    }

    /** Označí zápis jako převzatý z ABRA. */
    private function takenOver(int $entry): void
    {
        $this->db->pdo()->prepare("INSERT INTO abra_flexi_import_map (supplier_id, kind, abra_key, source_hash, target_type, target_id) VALUES (?, 'ucetni-denik', ?, ?, 'journal_entry', ?)")
            ->execute([$this->supplierId, 'ZAPIS-' . $entry, str_repeat('a', 64), $entry]);
    }

    /**
     * Zaúčtovaný ruční zápis 321 proti jinému účtu navázaný na všechny doklady řádků.
     *
     * @param list<array{0:int, 1:string, 2:float}> $payables doklad, strana 321, částka
     */
    private function linkedManualEntry(array $payables, string $counter = '548'): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $lines = [];
        foreach ($payables as [, $side, $amount]) {
            $lines[] = ['account_id' => $map['321']['id'], 'side' => $side, 'amount' => $amount];
            $lines[] = ['account_id' => $map[$counter]['id'], 'side' => $side === 'debit' ? 'credit' : 'debit', 'amount' => $amount];
        }
        $entry = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-25',
            'document_no' => 'ID-' . $payables[0][0] . '-' . $counter, 'description' => 'Ruční vyrovnání', 'source_type' => 'manual', 'source_id' => null,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], $lines);
        foreach (array_unique(array_column($payables, 0)) as $doc) {
            $this->db->pdo()->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id) VALUES (?, ?, 'purchase_invoice', ?)")
                ->execute([$this->supplierId, $entry, $doc]);
        }
        return $entry;
    }

    /** Předpis faktury ve dvou dvojicích 518/321. */
    private function postTwoPairs(int $invoice, float $first, float $second): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $lines = [];
        foreach ([$first, $second] as $amount) {
            $lines[] = ['account_id' => $map['518']['id'], 'side' => 'debit', 'amount' => $amount];
            $lines[] = ['account_id' => $map['321']['id'], 'side' => 'credit', 'amount' => $amount];
        }
        $entry = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-10',
            'document_no' => 'PREDPIS-2-' . $invoice, 'description' => 'Předpis', 'source_type' => 'purchase_invoice', 'source_id' => $invoice,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], $lines);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE entry_id = ? AND amount = ?')->execute([$entry, $first]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = 2 WHERE entry_id = ? AND amount = ?')->execute([$entry, $second]);
        return $entry;
    }

    /**
     * Přeúčtuje první dvojici přes službu deníku: v uzavřeném roce opravným zápisem v dalším roce, jinak na místě.
     *
     * @param array{0:string, 1:string} $accounts MD a D nové dvojice
     */
    private function repostPair(int $entry, array $accounts, bool $closed = true): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE entry_id = ? AND pair_no IS NULL')->execute([$entry]);
        $next = (string) (self::YEAR + 1);
        if ($closed && $this->periods->findForDate($this->supplierId, $next . '-01-05') === null) {
            $this->periods->create($this->supplierId, (int) $next, $next . '-01-01', $next . '-12-31');
        }
        $status = $pdo->prepare('UPDATE accounting_periods SET status = ? WHERE supplier_id = ? AND id = ?');
        $status->execute([$closed ? 'closed' : 'open', $this->supplierId, $this->periodId]);
        $result = $this->container->get(JournalPairCorrectionService::class)->repostPair(
            $this->supplierId,
            $entry,
            1,
            ['debit_account_code' => $accounts[0], 'credit_account_code' => $accounts[1]],
            ['entry_date' => $next . '-01-05', 'user_id' => $this->userId],
        );
        $status->execute(['open', $this->supplierId, $this->periodId]);
        self::assertSame($closed ? 'correction_entry' : 'in_place', $result['mode']);
        return (int) $result['entry_id'];
    }

    private function settledOutside(int $id, float $amount): void
    {
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET settled_outside_amount = ? WHERE id = ?')->execute([$amount, $id]);
    }

    /** Doklad zastoupený v počátečních stavech: zápis 701/321 s vazbou na doklad. */
    private function openingEntry(int $purchaseId, float $amount, ?float $openingAmount = null, string $account = '321'): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $entry = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-01-01',
            'document_no' => 'POC-' . $purchaseId, 'description' => 'Počáteční stav', 'source_type' => 'opening', 'source_id' => null,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], [
            ['account_id' => $map['701']['id'], 'side' => 'debit', 'amount' => $amount],
            ['account_id' => $map[$account]['id'], 'side' => 'credit', 'amount' => $amount],
        ]);
        // Účet i částku otevření ukládá jen import XLSX, převody ani jedno.
        $this->db->pdo()->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, opening_amount, opening_account_id) VALUES (?, ?, 'purchase_invoice', ?, ?, ?)")
            ->execute([$this->supplierId, $entry, $purchaseId, $openingAmount, $openingAmount === null ? null : $map[$account]['id']]);
        return $entry;
    }

    private function markPaid(int $id): void
    {
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")
            ->execute([self::YEAR . '-06-20', $id]);
    }

    private function documentStatus(int $id): string
    {
        return (string) $this->db->pdo()->query("SELECT status FROM purchase_invoices WHERE id = {$id}")->fetchColumn();
    }

    private function warns(int $id): bool
    {
        return (bool) $this->container->get(PurchaseInvoiceRepository::class)->find($id, $this->supplierId)['mark_paid_unposted'];
    }
}
