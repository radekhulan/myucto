<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\{ChartOfAccountsSeeder, PostingService};
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use PHPUnit\Framework\TestCase;

/**
 * Doklad bez doloženého zůstatku v cizí měně nesmí uzávěrku zablokovat bez cesty ven:
 * průvodce dostane úplný seznam s čísly a nápravou a účetní může výslovně rozhodnout
 * (zůstatek z deníku, nebo vyřazení z přecenění). Synteticky napodobuje převod z jiného
 * systému: hlavička faktury v Kč, účetní zápis i bankovní úhrada v EUR.
 */
final class FxSettlementDecisionTest extends TestCase
{
    private Connection $db;
    private int $sid;
    private int $pid;
    private int $user;
    private int $czk;
    private int $eur;
    private int $statement = 0;

    protected function setUp(): void
    {
        $c = Bootstrap::buildContainer();
        $this->db = $c->get(Connection::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT 'Synthetic FX decisions','Test1','Test','10000','fx-decisions@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry' FROM supplier ORDER BY id LIMIT 1");
        $this->sid = (int) $pdo->lastInsertId();
        $c->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->sid);
        $this->pid = $c->get(AccountingPeriodRepository::class)->create($this->sid, 2098, '2098-01-01', '2098-12-31');
        $this->user = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->exec("INSERT INTO exchange_rates(rate_date,currency_code,rate) VALUES ('2098-06-15','EUR',24),('2098-07-01','EUR',25),('2098-12-31','EUR',26) ON DUPLICATE KEY UPDATE rate=VALUES(rate)");
        foreach (['CZK', 'EUR'] as $code) {
            $pdo->prepare("INSERT INTO currencies(supplier_id,code,label,symbol,name_cs,name_en,decimals,is_active,is_default) VALUES (?,?,?,?,?,?,2,1,?)")
                ->execute([$this->sid, $code, $code, $code, $code, $code, $code === 'CZK' ? 1 : 0]);
            $this->{strtolower($code)} = (int) $pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
    }

    public function testMigratedCzkHeaderInvoiceListsLedgerRemedyWithNumbers(): void
    {
        $id = $this->migratedInvoice();
        $e = $this->previewFailure();
        self::assertSame('fx_settlement_unproven', $e->errorCode);
        $row = $this->row($e, 'invoice', $id);
        self::assertSame('currency_mismatch', $row['category']);
        self::assertSame('CZK', $row['document_currency']);
        self::assertSame('EUR', $row['currency_code']);
        self::assertSame('1000.00', $row['line_foreign']);
        self::assertTrue($row['ledger']['complete']);
        self::assertSame('0.00', $row['ledger']['remaining_foreign'], 'Úhrada v EUR doklad v měně vyrovnala.');
        self::assertSame('-1000.00', $row['ledger']['booked_czk'], 'Kč zůstatek je nezaúčtovaný realizovaný kurzový rozdíl.');
        self::assertSame('1000.00', $row['ledger']['effect']);
        self::assertContains('ledger', $row['remedies']);
        self::assertContains('exclude', $row['remedies']);
    }

    public function testLedgerDecisionBooksRealizedResidualAndIsAudited(): void
    {
        $id = $this->migratedInvoice();
        $row = $this->row($this->previewFailure(), 'invoice', $id);
        $result = $this->closing()->decideFxSettlement($this->sid, $this->pid, 'ledger', 'Doklad je v EUR, převzat v Kč; deník i banka nesou EUR.', [$this->key($row)], ['user_id' => $this->user]);
        self::assertSame(1, $result['created']);

        $preview = $this->closing()->fxPreview($this->sid, $this->pid);
        self::assertCount(1, $preview['saldo']['detail']);
        $detail = $preview['saldo']['detail'][0];
        self::assertSame('ledger', $detail['settlement_decision']);
        self::assertSame(0.0, $detail['remaining_foreign']);
        self::assertSame(-1000.0, $detail['booked_czk']);
        self::assertSame(1000.0, $preview['totals']['gain'], 'Nezaúčtovaný realizovaný rozdíl se zaúčtuje i při nulovém zůstatku v měně.');
        self::assertSame([], $preview['warnings'], 'Uhrazená hlavička a nulový zůstatek z deníku nejsou v rozporu.');

        $audit = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id=? AND action='accounting.fx_settlement_decided'");
        $audit->execute([$this->sid]);
        $payload = json_decode((string) $audit->fetchColumn(), true);
        self::assertSame('ledger', $payload['decision']);
        self::assertSame('-1000.00', $payload['documents'][0]['booked_czk']);

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status='closing' WHERE id=?")->execute([$this->pid]);
        $version = (int) $this->db->pdo()->query('SELECT row_version FROM accounting_periods WHERE id=' . $this->pid)->fetchColumn();
        $run = $this->closing()->runFxRevaluation($this->sid, $this->pid, [], $version, ['user_id' => $this->user]);
        $lines = $this->db->pdo()->prepare('SELECT a.account_code, l.side, l.amount FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id=? ORDER BY a.account_code');
        $lines->execute([$run['entry_ids']['saldo']]);
        $booked = array_map(static fn (array $r): string => $r['account_code'] . ' ' . $r['side'] . ' ' . $r['amount'], $lines->fetchAll(\PDO::FETCH_ASSOC));
        self::assertSame(['311 debit 1000.00', '663 credit 1000.00'], $booked);

        try {
            $this->closing()->revokeFxSettlementDecision($this->sid, $this->pid, $result['ids'][0], ['user_id' => $this->user]);
            self::fail('Rozhodnutí použité zaúčtovaným přeceněním nejde vzít zpět.');
        } catch (ClosingException $e) {
            self::assertSame('fx_step_done', $e->errorCode);
        }
    }

    public function testExcludeDecisionRemovesCzkHeaderDocumentFromRevaluation(): void
    {
        $id = $this->migratedInvoice(paid: false);
        $row = $this->row($this->previewFailure(), 'invoice', $id);
        self::assertSame('1000.00', $row['ledger']['remaining_foreign'], 'Neuhrazený doklad má zůstatek v měně z deníku.');
        $this->closing()->decideFxSettlement($this->sid, $this->pid, 'exclude', 'Doklad je korunový, EUR na řádku je chyba převodu.', [$this->key($row)], ['user_id' => $this->user]);
        $preview = $this->closing()->fxPreview($this->sid, $this->pid);
        self::assertSame([], $preview['saldo']['detail']);
        self::assertSame(0.0, $preview['totals']['gain'] + $preview['totals']['loss']);
    }

    public function testOverpaidForeignDocumentShowsNumbersAndCannotBeExcluded(): void
    {
        $id = $this->purchaseInvoice(1000);
        $first = $this->bankPayment('purchase_invoice', $id, 600, 600, '2098-07-01');
        $second = $this->bankPayment('purchase_invoice', $id, 500, 500, '2098-07-01');
        $row = $this->row($this->previewFailure(), 'purchase_invoice', $id);
        self::assertSame('overpaid', $row['category']);
        self::assertSame(['1000.00', '1100.00', '100.00'], [$row['nominal'], $row['settled'], $row['difference']]);
        self::assertEqualsCanonicalizing([$first, $second], array_column($row['payments'], 'bank_transaction_id'));
        self::assertContains('fix_payments', $row['remedies']);
        self::assertNotContains('exclude', $row['remedies'], 'Neuhrazený doklad v cizí měně se z přecenění vyřadit nesmí.');
        self::assertSame('-100.00', $row['ledger']['remaining_foreign'], 'Přeplatek je pohledávka v měně.');

        try {
            $this->closing()->decideFxSettlement($this->sid, $this->pid, 'exclude', 'Pokus', [$this->key($row)], ['user_id' => $this->user]);
            self::fail('Vyřazení otevřeného cizoměnového dokladu musí server odmítnout.');
        } catch (ClosingException $e) {
            self::assertSame('fx_decision_unproven', $e->errorCode);
            self::assertSame('exclude_decision_open_document', $e->details['documents'][0]['finding']);
        }
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM fx_settlement_decisions WHERE supplier_id=' . $this->sid)->fetchColumn());
    }

    public function testLedgerDecisionLapsesWhenPaymentIsSharedLater(): void
    {
        $id = $this->migratedInvoice();
        $row = $this->row($this->previewFailure(), 'invoice', $id);
        $this->closing()->decideFxSettlement($this->sid, $this->pid, 'ledger', 'Zůstatek z deníku', [$this->key($row)], ['user_id' => $this->user]);
        $other = $this->migratedInvoice(paid: false, symbol: '2098000202');
        $this->db->pdo()->prepare("INSERT INTO payment_matches(supplier_id,bank_transaction_id,invoice_id,amount,match_type) SELECT supplier_id,bank_transaction_id,?,1,'manual' FROM payment_matches WHERE supplier_id=? AND invoice_id=?")
            ->execute([$other, $this->sid, $id]);
        $decided = $this->row($this->previewFailure(), 'invoice', $id);
        self::assertSame('decision_unproven', $decided['category']);
        self::assertContains('ledger_payment_shared', $decided['findings']);
        self::assertSame('ledger', $decided['decision']['decision']);
        self::assertContains('revoke_decision', $decided['remedies']);
    }

    public function testDecisionRequiresReason(): void
    {
        $id = $this->migratedInvoice();
        $row = $this->row($this->previewFailure(), 'invoice', $id);
        $this->expectException(ClosingException::class);
        $this->expectExceptionMessage('odůvodnění');
        $this->closing()->decideFxSettlement($this->sid, $this->pid, 'ledger', '  ', [$this->key($row)], ['user_id' => $this->user]);
    }

    private function closing(): ClosingService
    {
        return Bootstrap::buildContainer()->get(ClosingService::class);
    }

    private function previewFailure(): ClosingException
    {
        try {
            $this->closing()->fxPreview($this->sid, $this->pid);
        } catch (ClosingException $e) {
            return $e;
        }
        self::fail('Náhled měl doklad zastavit.');
    }

    /** @return array<string,mixed> */
    private function row(ClosingException $e, string $type, int $id): array
    {
        foreach ($e->details['documents'] ?? [] as $row) {
            if ($row['doc_type'] === $type && $row['doc_id'] === $id) return $row;
        }
        self::fail('Doklad chybí v seznamu nálezů: ' . json_encode($e->details));
    }

    /** @return array{doc_type:string,doc_id:int,account_id:int,currency_code:string} */
    private function key(array $row): array
    {
        return ['doc_type' => $row['doc_type'], 'doc_id' => $row['doc_id'], 'account_id' => $row['account_id'], 'currency_code' => $row['currency_code']];
    }

    /** Faktura převzatá v Kč (24 000 Kč), deník nese 1 000 EUR; úhrada 1 000 EUR kurzem 25 bez kurzového rozdílu. */
    private function migratedInvoice(bool $paid = true, string $symbol = '2098000201'): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,currency_default_id) SELECT id,'Synthetic FX client','Test','Test','10000',country_id,'fx-client@example.com',? FROM supplier WHERE id=?")->execute([$this->czk, $this->sid]);
        $client = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoices(supplier_id,varsymbol,invoice_type,client_id,issue_date,tax_date,due_date,currency_id,total_without_vat,total_vat,total_with_vat,status,paid_at,vat_classification_code,created_by)
            VALUES (?,?,'invoice',?,'2098-06-15','2098-06-15','2098-06-30',?,24000,0,24000,?,?,'1',?)")
            ->execute([$this->sid, $symbol, $client, $this->czk, $paid ? 'paid' : 'issued', $paid ? '2098-07-01' : null, $this->user]);
        $id = (int) $pdo->lastInsertId();
        $this->posting()->postDocument($this->sid, 'invoice', $id, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => '24000.00', 'currency_code' => 'EUR', 'fx_rate' => 24, 'amount_foreign' => '1000.00'],
            ['account_code' => '604', 'side' => 'credit', 'amount' => '24000.00'],
        ], ['entry_date' => '2098-06-15', 'posted' => true]);
        if ($paid) {
            $tx = $this->bankPayment('invoice', $id, 1000, 25000, '2098-07-01', 25);
            $pdo->prepare("INSERT INTO invoice_payments(supplier_id,invoice_id,paid_on,amount,currency,source,bank_transaction_id,created_by) VALUES (?,?,'2098-07-01',25000,'CZK','bank',?,?)")
                ->execute([$this->sid, $id, $tx, $this->user]);
        }
        return $id;
    }

    private function purchaseInvoice(int $amount): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,currency_default_id) SELECT id,'Synthetic FX vendor','Test','Test','10000',country_id,'fx-vendor@example.com',? FROM supplier WHERE id=?")->execute([$this->eur, $this->sid]);
        $vendor = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO purchase_invoices(supplier_id,varsymbol,vendor_id,vendor_invoice_number,document_kind,issue_date,tax_date,due_date,received_at,currency_id,exchange_rate,vendor_snapshot,total_without_vat,total_with_vat,status,created_by) VALUES (?,'2098000301',?,'SYN-FX-DEC-1','invoice','2098-06-15','2098-06-15','2098-06-30','2098-06-15',?,24,'{}',?,?,'received',?)")
            ->execute([$this->sid, $vendor, $this->eur, $amount, $amount, $this->user]);
        $id = (int) $pdo->lastInsertId();
        $czk = number_format($amount * 24, 2, '.', '');
        $this->posting()->postDocument($this->sid, 'purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => $czk],
            ['account_code' => '321', 'side' => 'credit', 'amount' => $czk, 'currency_code' => 'EUR', 'fx_rate' => 24, 'amount_foreign' => number_format($amount, 2, '.', '')],
        ], ['entry_date' => '2098-06-15', 'posted' => true]);
        return $id;
    }

    /** Bankovní pohyb v EUR spárovaný na doklad a zaúčtovaný na saldokonto v EUR. */
    private function bankPayment(string $type, int $id, int $foreign, int $matched, string $date, float $rate = 24): int
    {
        $pdo = $this->db->pdo();
        if ($this->statement === 0) {
            $pdo->prepare("INSERT INTO bank_statements(supplier_id,file_name,file_hash,account_number,bank_code,currency,statement_date,imported_by) VALUES (?,'synthetic-fx-decisions.csv',?,'1000000005','0100','EUR',?,?)")
                ->execute([$this->sid, hash('sha256', 'synthetic-fx-decisions-' . $this->sid), $date, $this->user]);
            $this->statement = (int) $pdo->lastInsertId();
        }
        $receivable = $type === 'invoice';
        $pdo->prepare("INSERT INTO bank_transactions(statement_id,source,posted_at,amount,currency,description,match_status) VALUES (?,'statement',?,?,'EUR','Synthetic payment','manual')")
            ->execute([$this->statement, $date, $receivable ? $foreign : -$foreign]);
        $tx = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO payment_matches(supplier_id,bank_transaction_id,' . ($receivable ? 'invoice_id' : 'purchase_invoice_id') . ",amount,match_type) VALUES (?,?,?,?,'manual')")
            ->execute([$this->sid, $tx, $id, $matched]);
        $czk = number_format($foreign * $rate, 2, '.', '');
        $amountForeign = number_format($foreign, 2, '.', '');
        $this->posting()->postDocument($this->sid, 'bank', $tx, [
            ['account_code' => '221', 'side' => $receivable ? 'debit' : 'credit', 'amount' => $czk, 'currency_code' => 'EUR', 'fx_rate' => $rate, 'amount_foreign' => $amountForeign],
            ['account_code' => $receivable ? '311' : '321', 'side' => $receivable ? 'credit' : 'debit', 'amount' => $czk, 'currency_code' => 'EUR', 'fx_rate' => $rate, 'amount_foreign' => $amountForeign],
        ], ['entry_date' => $date, 'posted' => true]);
        return $tx;
    }

    private function posting(): PostingService
    {
        return Bootstrap::buildContainer()->get(PostingService::class);
    }
}
