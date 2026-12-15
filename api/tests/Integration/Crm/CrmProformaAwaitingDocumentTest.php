<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\Invoice\ProformaPaymentDocuments;
use MyInvoice\Service\Invoice\TakenOverPayment;
use MyInvoice\Service\Migration\MoneyS3\IssuedPaymentRecorder;
use MyInvoice\Service\Migration\Pohoda\PohodaPriorYearPayments;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Uhrazená záloha bez dokladu v denním přehledu úkolů (issue #39, migrace 1566).
 *
 * Ruční režim `proforma_payment_document = 'manual'` nezakládá po úhradě zálohy nic.
 * Funkčně díru nedělá — obě ruční akce existují — ale dělá díru v POZORNOSTI: bez
 * konceptu v seznamu dokladů není nic, co by připomnělo, že § 28 ZDPH dává na
 * vystavení daňového dokladu k přijaté platbě 15 dnů. Položka v úkolech je tedy
 * podmínka, za které ten režim vůbec smí existovat; kdyby zmizela, stane se z volby
 * tichá past a na uplynulou lhůtu se přijde až od finančního úřadu.
 *
 * Metoda: transakce + rollback, delta proti baseline (cizí data v okně nevadí).
 */
#[Group('integration')]
final class CrmProformaAwaitingDocumentTest extends TestCase
{
    private const ITEM_TYPE = 'proforma_awaiting_document';

    private Connection $db;
    private CrmAggregationService $crm;
    private \PDO $pdo;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $czkId = 0;
    private int $czId = 0;
    private int $clientId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db  = $c->get(Connection::class);
            $this->crm = $c->get(CrmAggregationService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $this->pdo = $this->db->pdo();

        $this->supplierId = (int) ($this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId       = (int) ($this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $this->czkId      = (int) ($this->pdo->query(
            "SELECT id FROM currencies WHERE supplier_id = {$this->supplierId} AND is_active = 1
              ORDER BY (code = 'CZK') DESC, is_default DESC, id LIMIT 1"
        )->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0 || $this->czId === 0 || $this->czkId === 0) {
            $this->markTestSkipped('Chybí supplier/user/country/měna.');
        }
        try {
            $this->pdo->query('SELECT proforma_payment_document FROM supplier LIMIT 1');
        } catch (\PDOException) {
            $this->markTestSkipped('Migrace 1565/1566 zatím neproběhly.');
        }

        $this->pdo->beginTransaction();
        $this->inTx = true;
        $this->pdo->prepare('DELETE FROM crm_action_item_dismissals WHERE supplier_id = ?')
            ->execute([$this->supplierId]);
        $this->clientId = $this->client();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->db->close();
        }
    }

    /** BEZ POLOŽKY PADÁ: uhrazená záloha by v ručním režimu zmizela beze stopy. */
    public function testManualModeSurfacesPaidProformaWithoutDocument(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);
        self::assertNull($this->item(), 'Baseline musí být čistá, jinak test neměří nic.');

        $this->paidProforma(12);

        $item = $this->item();
        self::assertNotNull($item, 'Uhrazená záloha bez dokladu musí být v úkolech.');
        self::assertSame(1, $item['count']);
        self::assertStringContainsString('15', (string) $item['hint'], 'Nápověda má připomenout lhůtu.');
    }

    /** V automatických režimech koncept vzniká sám a je vidět — položka by duplikovala. */
    public function testAutomaticModesDoNotSurfaceTheItem(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_FINAL_ON_FULL_PAYMENT);
        $this->paidProforma(12);

        self::assertNull($this->item());
    }

    public function testHistoricalDismissalHidesOnlyExistingProformas(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);
        $this->paidProforma(20);
        self::assertSame(1, $this->item()['count'] ?? null);

        $this->crm->dismissActionItem($this->supplierId, $this->userId, self::ITEM_TYPE, 'historical');
        self::assertNull($this->item());

        $this->paidProforma(2);
        self::assertSame(1, $this->item()['count'] ?? null);
        self::assertSame('low', $this->item()['severity'] ?? null);

        $this->crm->restoreActionItem($this->supplierId, $this->userId, self::ITEM_TYPE);
        self::assertSame(2, $this->item()['count'] ?? null);
    }

    /** Vystavený doklad k záloze úkol uzavírá. */
    public function testIssuedDocumentClearsTheItem(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);
        $proformaId = $this->paidProforma(3);
        self::assertNotNull($this->item());

        $this->pdo->prepare(
            "INSERT INTO invoices
                (invoice_type, parent_invoice_id, client_id, supplier_id, issue_date, tax_date, due_date,
                 currency_id, status, total_without_vat, total_with_vat, paid_total, created_by)
             VALUES ('tax_document', ?, ?, ?, CURDATE(), CURDATE(), CURDATE(), ?, 'issued', 100, 121, 0, ?)"
        )->execute([$proformaId, $this->clientId, $this->supplierId, $this->czkId, $this->userId]);

        self::assertNull($this->item(), 'Po vystavení dokladu už není co připomínat.');
    }

    /** Naléhavost roste se stářím platby, ne s počtem — jedna zapomenutá je horší než pět čerstvých. */
    public function testSeverityFollowsAgeOfOldestPayment(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);

        $this->paidProforma(2);
        self::assertSame('low', $this->item()['severity'] ?? null);

        $this->paidProforma(20);
        self::assertSame('high', $this->item()['severity'] ?? null, 'Po zákonné lhůtě musí úkol zčervenat.');
    }

    /**
     * Neplátce / identifikovaná osoba k datu platby daňový doklad k přijaté platbě nevystavuje
     * (§ 28 platí pro plátce), záloha s přenesenou daňovou povinností také ne. Lhůta 15 dnů
     * jim neběží, úkol by jen strašil.
     */
    public function testNonPayerAndReverseChargeProformaDoNotSurfaceTheItem(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);
        $rc = $this->paidProforma(5);
        $this->pdo->prepare('UPDATE invoices SET reverse_charge = 1 WHERE id = ?')->execute([$rc]);
        self::assertNull($this->item(), 'záloha s přenesením daňový doklad nečeká');

        $this->pdo->prepare(
            'INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
             VALUES (?, ?, 0, 1)
             ON DUPLICATE KEY UPDATE is_vat_payer = 0, is_identified = 1'
        )->execute([$this->supplierId, (new \DateTimeImmutable('today'))->modify('-10 days')->format('Y-m-d')]);
        $this->paidProforma(3);
        self::assertNull($this->item(), 'identifikovaná osoba daňový doklad k platbě nevystavuje');

        $this->paidProforma(12);
        self::assertSame(1, $this->item()['count'] ?? null, 'platba z doby plátcovství doklad čeká dál');
    }

    /** Úhrada minulého roku převzatá z POHODY: daň přiznala POHODA, doklad k ní MyÚčto nevystavuje. */
    public function testPriorYearPohodaPaymentDoesNotSurfaceTheItem(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);
        $this->paidProforma(30, PohodaPriorYearPayments::SOURCE, PohodaPriorYearPayments::NOTE);

        self::assertNull($this->item());
    }

    /**
     * Platba zálohy převzatá z Money S3 v zamčeném období: daň přiznala Money, doklad k ní
     * MyÚčto nevystavuje. Táž platba po zámku (otevřené období, bez DDKP z Money) doklad čeká.
     */
    public function testMoneyS3PaymentInLockedPeriodDoesNotSurfaceTheItem(): void
    {
        $this->setMode(ProformaPaymentDocuments::MODE_MANUAL);
        $map = $this->pdo->prepare("INSERT INTO money_s3_import_map (supplier_id, kind, money_key, target_id) VALUES (?, 'invoice', ?, ?)");
        $bank = $this->paidProforma(30, 'bank', IssuedPaymentRecorder::NOTE_PREFIX . 'úhrada BP25001');
        $settled = $this->paidProforma(25, 'settlement', TakenOverPayment::MONEY_S3_WITHOUT_DOCUMENT_NOTE . ' (ID25001)');
        $map->execute([$this->supplierId, '2025|ZV1', $bank]);
        $map->execute([$this->supplierId, '2025|ZV2', $settled]);
        self::assertNotNull($this->item(), 'Platba z Money bez DDKP v otevřeném období doklad čeká.');

        $this->pdo->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
                              ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)')
            ->execute([$this->supplierId, (new \DateTimeImmutable('today'))->modify('-20 days')->format('Y-m-d')]);
        self::assertNull($this->item());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|null */
    private function item(): ?array
    {
        $result = $this->crm->actionItems($this->supplierId, $this->userId);
        foreach ((array) ($result['items'] ?? $result) as $item) {
            if (is_array($item) && ($item['type'] ?? null) === self::ITEM_TYPE) {
                return $item;
            }
        }

        return null;
    }

    private function setMode(string $mode): void
    {
        $this->pdo->prepare('UPDATE supplier SET proforma_payment_document = ? WHERE id = ?')
            ->execute([$mode, $this->supplierId]);
    }

    /** Zálohová faktura s přijatou platbou starou `$daysAgo` dnů. */
    private function paidProforma(int $daysAgo, string $source = 'manual', ?string $note = null): int
    {
        $paidOn = (new \DateTimeImmutable('today'))->modify("-{$daysAgo} days")->format('Y-m-d');
        $this->pdo->prepare(
            "INSERT INTO invoices
                (invoice_type, varsymbol, client_id, supplier_id, issue_date, tax_date, due_date,
                 currency_id, status, total_without_vat, total_with_vat, paid_total, created_by)
             VALUES ('proforma', ?, ?, ?, ?, ?, ?, ?, 'issued', 70000, 84700, 84700, ?)"
        )->execute([
            '9' . random_int(1000000, 9999999),
            $this->clientId, $this->supplierId, $paidOn, $paidOn, $paidOn, $this->czkId, $this->userId,
        ]);
        $id = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO invoice_payments
                (supplier_id, invoice_id, amount, currency, paid_on, source, note, created_by)
             VALUES (?, ?, 84700, "CZK", ?, ?, ?, ?)'
        )->execute([$this->supplierId, $id, $paidOn, $source, $note, $this->userId]);

        return $id;
    }

    private function client(): int
    {
        $this->pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "__proforma_awaiting_test__", "Testovaci 1", "Praha", "11000", ?,
                     "awaiting@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $this->czId, $this->czkId]);

        return (int) $this->pdo->lastInsertId();
    }
}
