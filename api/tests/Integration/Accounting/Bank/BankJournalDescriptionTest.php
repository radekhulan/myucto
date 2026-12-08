<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Accounting\JournalDescriptionBuilder;
use MyInvoice\Service\Accounting\JournalDescriptionRebuilder;

/**
 * Popis a sloupce Firma / VS bankovního zápisu spárovaného s dokladem.
 *
 * Výpis přes API banky posílá k platbě kartou jen koncovku karty a vnitřní účet vydavatele,
 * bez jména a bez zprávy. Automatické zaúčtování takové platby spárované s přijatou fakturou
 * pak zapsalo „Banka … — odchozí platba — <účet vydavatele>“ a seznam deníku po skrytí čísla
 * účtu ukázal jen „—“, Firma i VS prázdné. Doklad k pohybu přitom znám je.
 *
 * Data jsou syntetická (repo je veřejné).
 */
final class BankJournalDescriptionTest extends BankPostingTestCase
{
    public function testAutomaticCardPaymentMatchedToPurchaseInvoiceHasDescriptionFromDocument(): void
    {
        [$txId, $piId] = $this->apiCardPaymentMatchedToPurchase();

        $res = $this->service->handleTransaction($txId, $this->userId);

        self::assertSame('posted', $res['action'], (string) json_encode($res));
        $entry = $this->journal->find((int) $res['entry_id'], $this->supplierId);
        $description = (string) ($entry['description'] ?? '');
        self::assertStringContainsString('Úhrada PF VF-TEST-77 kartou •4321', $description);
        self::assertStringContainsString('Dodavatel Karta s.r.o.', $description);
        self::assertStringContainsString('Předplatné služby', $description, 'faktura bez vlastního popisu: text z první položky');
        self::assertStringNotContainsString('0000000019', $description, 'vnitřní účet vydavatele karty není protistrana');

        // Seznam deníku: po skrytí Firmy a VS do sloupců popis prázdný nezůstane.
        $row = $this->listRow((int) $res['entry_id']);
        self::assertSame('Dodavatel Karta s.r.o.', $row['partner_name']);
        self::assertSame('VF-TEST-77', $row['variable_symbol']);
        self::assertNotNull($row['description_parts']['text']);
        self::assertStringContainsString('Úhrada PF', (string) $row['description_parts']['text']);
        self::assertSame('VF-TEST-77', $row['linked_document_no']);
        self::assertGreaterThan(0, $piId);
    }

    /** Vydaná faktura uhrazená převodem (invoice_payments) dá Firmu a VS faktury. */
    public function testIncomingPaymentListsInvoicePartnerAndSymbol(): void
    {
        $client = $this->client('Odběratel Seznam s.r.o.');
        $inv = $this->saleInvoice('2099770001', $client, 1210.00);
        $this->postPredpis('invoice', $inv, '311', '602', 1210.00);
        $tx = $this->transaction($this->statement(), 1210.00, [
            'counterparty_name' => null, 'description' => null,
            'counterparty_account' => '19', 'counterparty_bank' => '0800',
        ]);
        $this->invoicePayment($inv, $tx, 1210.00);
        $this->db->pdo()->prepare("UPDATE bank_transactions SET match_status = 'manual' WHERE id = ?")->execute([$tx]);

        $res = $this->service->handleTransaction($tx, $this->userId);

        self::assertSame('posted', $res['action'], (string) json_encode($res));
        $entry = $this->journal->find((int) $res['entry_id'], $this->supplierId);
        self::assertStringContainsString('Úhrada FV 2099770001 — Odběratel Seznam s.r.o.', (string) $entry['description']);
        $row = $this->listRow((int) $res['entry_id']);
        self::assertSame('Odběratel Seznam s.r.o.', $row['partner_name']);
        self::assertSame('2099770001', $row['variable_symbol']);
    }

    /** GoPay pohyb protistranu nenese — Firma a VS se doplní z faktury. */
    public function testGoPayEntryListsInvoicePartner(): void
    {
        $client = $this->client('Zákazník GoPay s.r.o.');
        $inv = $this->saleInvoice('2099770002', $client, 500.00);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO gopay_movements (supplier_id, origin, movement_type, performed_on, amount, currency, order_id, invoice_id, status)
             VALUES (?, 'payment', 'credit', ?, 500.00, 'CZK', 'ORD-TEST-1', ?, 'posted')"
        )->execute([$this->supplierId, self::YEAR . '-06-15', $inv]);
        $movement = (int) $pdo->lastInsertId();
        $map = $this->accounts->codeToIdMap($this->supplierId);
        $entryId = $this->journal->insert([
            'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-15',
            'document_no' => 'GP-' . $movement,
            'description' => (new JournalDescriptionBuilder($this->db))->forGoPayMovement($this->supplierId, $inv, 'ORD-TEST-1'),
            'source_type' => 'gopay', 'source_id' => $movement,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], [
            ['account_id' => $map['221']['id'] ?? $map['211']['id'], 'side' => 'debit', 'amount' => 500.00],
            ['account_id' => $map['311']['id'], 'side' => 'credit', 'amount' => 500.00],
        ]);

        $row = $this->listRow($entryId);
        self::assertSame('Zákazník GoPay s.r.o.', $row['partner_name']);
        self::assertSame('2099770002', $row['variable_symbol']);
        self::assertSame('GoPay úhrada faktury 2099770002 (ORD-TEST-1) — Zákazník GoPay s.r.o.', $row['description']);
    }

    /** Seznam deníku: počet dotazů nezávisí na počtu řádků stránky (žádné N+1). */
    public function testJournalListQueryCountDoesNotDependOnRows(): void
    {
        for ($i = 0; $i < 3; $i++) {
            [$txId] = $this->apiCardPaymentMatchedToPurchase();
            $this->service->handleTransaction($txId, $this->userId);
        }
        $one = $this->countQueries(fn () => $this->journal->paginate($this->supplierId, ['source_type' => 'bank'], 1, 0));
        $page = $this->countQueries(fn () => $this->journal->paginate($this->supplierId, ['source_type' => 'bank'], 100, 0));

        self::assertGreaterThanOrEqual(3, count($this->journal->paginate($this->supplierId, ['source_type' => 'bank'], 100, 0)['items']));
        self::assertSame($one, $page);
    }

    /** Dogenerování popisů doplní bankovní zápis a ručně upravený popis nepřepíše. */
    public function testRebuildFillsBankEntryButKeepsManualEdit(): void
    {
        [$txId] = $this->apiCardPaymentMatchedToPurchase();
        $res = $this->service->handleTransaction($txId, $this->userId);
        $entryId = (int) $res['entry_id'];
        $pdo = $this->db->pdo();
        $old = 'Banka ' . self::ACCOUNT . '/' . self::BANK_CODE . ' — odchozí platba — 0000000019/2250';
        $pdo->prepare('UPDATE journal_entries SET description = ? WHERE id = ?')->execute([$old, $entryId]);

        $rebuilder = new JournalDescriptionRebuilder($this->db, new JournalDescriptionBuilder($this->db));
        $plan = $rebuilder->plan(['supplier_id' => $this->supplierId, 'source_type' => 'bank', 'entry_ids' => [$entryId]]);

        self::assertCount(1, $plan);
        self::assertStringContainsString('Úhrada PF', $plan[0]['after']);
        self::assertStringNotContainsString('odchozí platba', $plan[0]['after']);
        self::assertStringNotContainsString('0000000019', $plan[0]['after']);
        $rebuilder->apply($plan);
        self::assertSame([], $rebuilder->plan(['supplier_id' => $this->supplierId, 'source_type' => 'bank', 'entry_ids' => [$entryId]]),
            'opakované spuštění nic nemění');
    }

    /** @return array{0:int,1:int} pohyb kartou (tvar výpisu z API) spárovaný s přijatou fakturou */
    private function apiCardPaymentMatchedToPurchase(): array
    {
        $vendor = $this->client('Dodavatel Karta s.r.o.');
        $pi = $this->purchaseInvoice('VF-TEST-77', $vendor, 250.00);
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoice_items (purchase_invoice_id, order_index, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat)
             VALUES (?, 1, 'Předplatné služby', 1, 'ks', 250, (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 0, 250, 0, 250)"
        )->execute([$pi]);
        $this->postPredpis('purchase_invoice', $pi, '518', '321', 250.00);
        $tx = $this->transaction($this->statement(), -250.00, [
            'counterparty_name' => null, 'description' => null,
            'counterparty_account' => '0000000019', 'counterparty_bank' => self::BANK_CODE,
        ]);
        $this->db->pdo()->prepare("UPDATE bank_transactions SET card_last4 = '4321', match_status = 'manual' WHERE id = ?")->execute([$tx]);
        $this->paymentMatch($tx, $pi, 250.00);

        return [$tx, $pi];
    }

    /** @return array<string,mixed> */
    private function listRow(int $entryId): array
    {
        foreach ($this->journal->paginate($this->supplierId, ['entry_id' => $entryId], 10, 0)['items'] as $item) {
            if ((int) $item['id'] === $entryId) {
                return $item;
            }
        }
        self::fail('Zápis není v seznamu deníku.');
    }

    private function countQueries(callable $fn): int
    {
        $pdo = $this->db->pdo();
        $before = (int) $pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
        $fn();
        $after = (int) $pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];

        return $after - $before;
    }
}
