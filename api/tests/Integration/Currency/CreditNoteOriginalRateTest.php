<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Currency;

use DateTimeImmutable;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Service\Currency\CnbRateDeviationChecker;
use MyInvoice\Service\Currency\ExchangeRateApplier;
use MyInvoice\Service\Currency\FixedExchangeRateService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Dobropis k dokladu v cizí měně se přepočítává kurzem opravovaného dokladu, ne kurzem
 * ČNB ke dni dobropisu (§ 42 odst. 7 písm. a) bod 1 a písm. b) bod 2 ZDPH).
 *
 * Dřív dostal dobropis bez ručně zadaného kurzu denní kurz ČNB ke svému DUZP: faktura
 * s kurzem 24,40 měla dobropis s kurzem 24,52, takže se korunový základ i DPH opravy
 * lišily od původního plnění.
 *
 * Stubovaný {@see CnbExchangeRateClient} vrací pro každý den jiný kurz, aby šlo poznat,
 * ke kterému dni se kurz hledal. Reálná DB v transakci s rollbackem v tearDown.
 */
#[Group('integration')]
final class CreditNoteOriginalRateTest extends TestCase
{
    /** Kurz ČNB podle dne, na který se applier ptá. */
    private const CNB = [
        '2099-01-15' => 24.40,
        '2099-01-20' => 24.30,
        '2099-03-10' => 24.52,
    ];

    private Connection $db;
    private InvoiceRepository $invoices;
    private AccountingSupplierSettingsRepository $settings;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $eurId = 0;
    private int $usdId = 0;
    private int $clientId = 0;
    private bool $inTx = false;

    /** @var list<string> dny, na které se applier ptal ČNB */
    private array $cnbAsked = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->invoices = $container->get(InvoiceRepository::class);
            $this->settings = $container->get(AccountingSupplierSettingsRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $base = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($base === 0 || $this->userId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             SELECT ?, "Testovací", "Praha", "11000", country_id, ?, default_currency_id, default_vat_rate_id
               FROM supplier WHERE id = ?'
        )->execute(['Kurz dobropisu test s.r.o.', 'dobropis-kurz@example.com', $base]);
        $this->supplierId = (int) $pdo->lastInsertId();

        $cur = $pdo->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $cur->execute([$this->supplierId, 'EUR', 'EUR test', '€', 'Euro', 'Euro']);
        $this->eurId = (int) $pdo->lastInsertId();
        $cur->execute([$this->supplierId, 'USD', 'USD test', '$', 'Americký dolar', 'US dollar']);
        $this->usdId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
             VALUES (?, "Dobropis klient", "Ulice 1", "Praha", "11000", ?, ?, ?)'
        )->execute([$this->supplierId, $czId, 'dobropis-klient@example.com', $this->eurId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testCreditNoteTakesRateOfOriginalInvoice(): void
    {
        $original = $this->document('invoice', '2099-01-15', 24.40);
        $credit = $this->document('credit_note', '2099-03-10', null, $original);

        $meta = $this->applier()->applyToInvoice($credit);

        self::assertSame(24.40, $this->storedRate($credit), 'Dobropis musí převzít kurz opravované faktury, ne ČNB ke dni dobropisu');
        self::assertSame('2099-01-15', $this->storedRateDate($credit));
        self::assertSame('original', $meta['source'] ?? null);
        self::assertSame([], $this->cnbAsked, 'Pro dobropis s kurzem původního dokladu se ČNB nehledá');
    }

    public function testCreditNoteForAdvanceTakesRateOfPayment(): void
    {
        // Daňový doklad k přijaté platbě má DUZP ke dni přijetí úplaty (§ 42 odst. 7 písm. b) bod 2).
        $advance = $this->document('tax_document', '2099-01-20', 24.30);
        $credit = $this->document('credit_note', '2099-03-10', null, $advance);

        $this->applier()->applyToInvoice($credit);

        self::assertSame(24.30, $this->storedRate($credit));
    }

    public function testUnlinkedCreditNoteKeepsRateOfItsOwnDate(): void
    {
        $credit = $this->document('credit_note', '2099-03-10', null);

        $this->applier()->applyToInvoice($credit);

        self::assertSame(24.52, $this->storedRate($credit));
        self::assertSame(['2099-03-10'], $this->cnbAsked);
    }

    public function testCreditNoteInOtherCurrencyThanOriginalKeepsRateOfItsOwnDate(): void
    {
        $original = $this->document('invoice', '2099-01-15', 24.40, currencyId: $this->usdId);
        $credit = $this->document('credit_note', '2099-03-10', null, $original);

        $this->applier()->applyToInvoice($credit);

        self::assertSame(24.52, $this->storedRate($credit));
    }

    public function testOriginalWithoutRateFallsBackToCnbOfOriginalDate(): void
    {
        // Ani bez uloženého kurzu na opravovaném dokladu se nesmí vzít kurz ke dni dobropisu:
        // § 42 odst. 7 váže kurz ke dni vzniku povinnosti přiznat daň u původního plnění.
        $original = $this->document('invoice', '2099-01-15', null);
        $credit = $this->document('credit_note', '2099-03-10', null, $original);

        $meta = $this->applier()->applyToInvoice($credit);

        self::assertSame(24.40, $this->storedRate($credit));
        self::assertSame(['2099-01-15'], $this->cnbAsked);
        self::assertNotSame('original', $meta['source'] ?? null);
        self::assertSame('2099-01-15', $this->applier()->rateReferenceDate($credit));
    }

    public function testEnsureRateWithoutPersistReturnsOriginalRate(): void
    {
        $original = $this->document('invoice', '2099-01-15', 24.40);
        $credit = $this->document('credit_note', '2099-03-10', null, $original);

        $resolved = $this->applier()->ensureRate($credit, persist: false);

        self::assertSame(24.40, $resolved['rate'] ?? null);
        self::assertNull($this->storedRate($credit), 'persist: false nic neukládá');
    }

    public function testRateReferenceDateOfLinkedCreditNoteIsOriginalDate(): void
    {
        $original = $this->document('invoice', '2099-01-15', 24.40);
        $linked = $this->document('credit_note', '2099-03-10', 24.40, $original);
        $unlinked = $this->document('credit_note', '2099-03-10', 24.52);

        self::assertSame('2099-01-15', $this->applier()->rateReferenceDate($linked));
        self::assertSame('2099-03-10', $this->applier()->rateReferenceDate($unlinked));
    }

    public function testDeviationAuditComparesCreditNoteWithRateOfOriginalDate(): void
    {
        $original = $this->document('invoice', '2099-01-15', 24.40);
        $credit = $this->document('credit_note', '2099-03-10', 24.40, $original);

        $checker = new CnbRateDeviationChecker($this->db, $this->cnbStub(), $this->settings);
        $result = $checker->findDeviations($this->supplierId, '2099-03-01', '2099-03-31', 0.1);

        self::assertNotContains($credit, array_column($result['items'], 'doc_id'),
            'Kurz převzatý z opravované faktury není odchylka od ČNB');
    }

    private function applier(): ExchangeRateApplier
    {
        $fixed = $this->createStub(FixedExchangeRateService::class);
        $fixed->method('resolve')->willReturn(null);
        $fixed->method('modeFor')->willReturn('daily');

        return new ExchangeRateApplier($this->db, $this->invoices, $this->cnbStub(), $fixed);
    }

    private function cnbStub(): CnbExchangeRateClient
    {
        $cnb = $this->createStub(CnbExchangeRateClient::class);
        $cnb->method('getRate')->willReturnCallback(
            function (string $code, DateTimeImmutable $date): ?array {
                $day = $date->format('Y-m-d');
                $this->cnbAsked[] = $day;
                $rate = self::CNB[$day] ?? null;
                return $rate === null ? null : [
                    'rate' => $rate, 'rate_date' => $day, 'fallback_used' => false, 'source' => 'fresh',
                ];
            }
        );
        return $cnb;
    }

    private function document(string $type, string $taxDate, ?float $rate, ?int $parentId = null, ?int $currencyId = null): int
    {
        $sign = $type === 'credit_note' ? -1 : 1;
        $this->db->pdo()->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat,
                 exchange_rate, exchange_rate_date, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, "issued", ?)'
        )->execute([
            $this->supplierId, (string) random_int(1000000000, 1999999999), $type, $parentId, $this->clientId,
            $taxDate, $taxDate, $taxDate, $currencyId ?? $this->eurId,
            $sign * 1000, $sign * 210, $sign * 1210,
            $rate, $rate === null ? null : $taxDate, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function storedRate(int $id): ?float
    {
        $stmt = $this->db->pdo()->prepare('SELECT exchange_rate FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        $rate = $stmt->fetchColumn();
        return $rate === null || $rate === false ? null : (float) $rate;
    }

    private function storedRateDate(int $id): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT exchange_rate_date FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        $date = $stmt->fetchColumn();
        return $date === null || $date === false ? null : substr((string) $date, 0, 10);
    }
}
