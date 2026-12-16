<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceReceiver;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Cizoměnový doklad zaplacený kartou z korunového účtu: v bance je přepočtená částka
 * s přirážkou karetního schématu, ne částka z dokladu. Přijetí dokladu proto musí
 * k přepárování vybrat i pohyby kolem přepočtené částky — jinak se předplatné v EUR
 * nebo USD nespáruje nikdy a hledal by se v korunovém výpisu pohyb na 8,10 Kč.
 *
 * Izolace: rok 2099, vlastní doklad + výpis, úklid v tearDown.
 */
#[Group('integration')]
final class PurchaseBankRematchForeignCurrencyTest extends TestCase
{
    private const FILE_MARKER = '__purchase_rematch_fx2099__';
    private const DOC_NUMBER = 'FX-2099-EUR';
    private const CARD = '6832';
    /** 8,10 EUR kurzem 24,44 = 197,96 Kč; karetní tolerance 6 % = 11,88 Kč. */
    private const INVOICE_EUR = 8.10;
    private const RATE = 24.44;
    private const PAYMENT_CZK = 206.03;   // +4,08 % — nad nekaretní 4 %, pod karetními 6 %
    private const TOO_FAR_CZK = 215.00;   // +8,6 % — mimo okno, párovat se nesmí

    private Connection $db;
    private PurchaseInvoiceReceiver $receiver;
    private int $supplierId = 0;
    private int $vendorId = 0;
    private int $czkCurrencyId = 0;
    private int $eurCurrencyId = 0;
    private int $userId = 0;
    private string $account = '';
    private ?string $bankCode = null;
    private int $statementId = 0;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->receiver = $c->get(PurchaseInvoiceReceiver::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $cur = $pdo->query(
            "SELECT id, supplier_id, account_number, bank_code FROM currencies
              WHERE code = 'CZK' AND account_number IS NOT NULL AND account_number <> ''
              ORDER BY id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$cur) {
            $this->markTestSkipped('Chybí CZK currency s account_number.');
        }
        $this->czkCurrencyId = (int) $cur['id'];
        $this->supplierId = (int) $cur['supplier_id'];
        $this->account = (string) $cur['account_number'];
        $this->bankCode = $cur['bank_code'] !== null ? (string) $cur['bank_code'] : null;

        $eur = $pdo->prepare("SELECT id FROM currencies WHERE supplier_id = ? AND code = 'EUR' ORDER BY id LIMIT 1");
        $eur->execute([$this->supplierId]);
        $this->eurCurrencyId = (int) ($eur->fetchColumn() ?: 0);
        if ($this->eurCurrencyId === 0) {
            $this->markTestSkipped('Firma nemá EUR currency — cizoměnový doklad nelze založit.');
        }

        $this->vendorId = (int) ($pdo->query("SELECT id FROM clients WHERE supplier_id = {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->vendorId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí client/user pro supplier.');
        }

        $this->cleanup();
        $this->seedStatement();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->cleanup();
        }
    }

    /**
     * Doklad nese koncovku karty, takže o shodě rozhoduje karetní větev s kurzovým
     * přepočtem. Bez výběru podle přepočtené částky by se k ní pohyb nikdy nedostal:
     * doklad nemá variabilní symbol, podle kterého by šel dohledat jinak.
     */
    public function testReceivingForeignCurrencyDocumentMatchesCzkCardPayment(): void
    {
        $paymentId = $this->seedTransaction(-self::PAYMENT_CZK, self::CARD);
        $piId = $this->seedDraftPurchase(self::INVOICE_EUR, self::CARD);

        self::assertTrue($this->receiver->receiveDraft($this->supplierId, $piId, $this->userId));

        self::assertSame('auto_exact', $this->scalar("SELECT match_status FROM bank_transactions WHERE id = {$paymentId}"));
        self::assertSame('paid', $this->scalar("SELECT status FROM purchase_invoices WHERE id = {$piId}"));
        // Do párování se zapisuje částka z banky, ne z dokladu — v měně účtu.
        self::assertSame(
            number_format(self::PAYMENT_CZK, 2, '.', ''),
            (string) $this->scalar("SELECT amount FROM payment_matches WHERE bank_transaction_id = {$paymentId} AND purchase_invoice_id = {$piId}")
        );
    }

    /** Okno má hranici: pohyb, který je od přepočtu dál než karetní tolerance, se nespáruje. */
    public function testPaymentTooFarFromConvertedAmountStaysUnmatched(): void
    {
        $paymentId = $this->seedTransaction(-self::TOO_FAR_CZK, self::CARD);
        $piId = $this->seedDraftPurchase(self::INVOICE_EUR, self::CARD);

        self::assertTrue($this->receiver->receiveDraft($this->supplierId, $piId, $this->userId));

        self::assertSame('unmatched', $this->scalar("SELECT match_status FROM bank_transactions WHERE id = {$paymentId}"));
        self::assertSame('received', $this->scalar("SELECT status FROM purchase_invoices WHERE id = {$piId}"));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function scalar(string $sql): mixed
    {
        return $this->db->pdo()->query($sql)->fetchColumn();
    }

    private function cleanup(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "DELETE pm FROM payment_matches pm
               JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id
              WHERE pi.supplier_id = ? AND pi.vendor_invoice_number = ?"
        )->execute([$this->supplierId, self::DOC_NUMBER]);
        $pdo->prepare('DELETE FROM bank_statements WHERE file_name LIKE ?')->execute(['%' . self::FILE_MARKER . '%']);
        $pdo->prepare('DELETE FROM purchase_invoices WHERE supplier_id = ? AND vendor_invoice_number = ?')
            ->execute([$this->supplierId, self::DOC_NUMBER]);
        $this->statementId = 0;
    }

    /** Doklad v EUR s kurzem a koncovkou karty, bez variabilního symbolu. */
    private function seedDraftPurchase(float $amountEur, string $card): int
    {
        $d = '2099-06-08';
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate,
                 payment_method, card_last4, vendor_snapshot,
                 total_without_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, 'invoice', ?, ?, ?, ?, ?, ?, 'card', ?, '{}', ?, ?, 'draft', ?)"
        )->execute([
            $this->supplierId, $this->vendorId, self::DOC_NUMBER,
            $d, $d, $d, $d, $this->eurCurrencyId, self::RATE, $card,
            $amountEur, $amountEur, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function seedStatement(): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO bank_statements
                (file_name, file_hash, account_number, bank_code, currency, statement_date)
             VALUES (?, ?, ?, ?, 'CZK', ?)"
        )->execute([
            self::FILE_MARKER . '.gpc',
            hash('sha256', self::FILE_MARKER . self::DOC_NUMBER),
            $this->account, $this->bankCode, '2099-06-10',
        ]);
        $this->statementId = (int) $this->db->pdo()->lastInsertId();
    }

    /** Karetní pohyb v CZK bez variabilního symbolu — tak chodí platba kartou na internetu. */
    private function seedTransaction(float $amount, string $card): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, card_last4, description)
             VALUES (?, '2099-06-10', ?, 'CZK', ?, 'Platba kartou | Platba na internetu')"
        )->execute([$this->statementId, $amount, $card]);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
