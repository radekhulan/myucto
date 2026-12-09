<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Service\Invoice\AutoIssueAndSendService;
use MyInvoice\Service\Invoice\CreditNoteLimit;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Dobropisy k jedné faktuře nesmí dohromady přesáhnout její částku ({@see \MyInvoice\Service\Invoice\CreditNoteLimit}).
 *
 * Případ z praxe: k faktuře na 954 Kč prošly během pár minut tři dobropisy po 820 Kč.
 * Řádky se skladovou kartou hlídají i množství: karta musí být na faktuře a dobropisy ji nesmí vrátit
 * víc, než faktura prodala (vratka z dobropisu by naskladnila neprodané zboží).
 * Souběh dvou vystavení hlídá {@see CreditNoteLimitConcurrencyTest}.
 */
#[Group('integration')]
final class CreditNoteLimitTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private Connection $db;
    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private int $clientId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId  = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if (in_array(0, [$source, $this->userId, $this->currencyId, $this->vatRateId], true)) {
            $this->markTestSkipped('Chybí základní data.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET stock_enabled = 0, accounting_mode = 'tax_evidence' WHERE id = ?")
            ->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);

        $columns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'currencies'
                AND COLUMN_NAME NOT IN ('id', 'supplier_id') AND EXTRA NOT LIKE '%auto_increment%'
                AND (GENERATION_EXPRESSION IS NULL OR GENERATION_EXPRESSION = '')"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $list = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
        $pdo->prepare("INSERT INTO currencies (supplier_id, {$list}) SELECT ?, {$list} FROM currencies WHERE id = ?")
            ->execute([$this->supplierId, $this->currencyId]);
        $this->currencyId = (int) $pdo->lastInsertId();

        $this->clientId = $this->container->get(ClientRepository::class)->create([
            'company_name' => 'Odběratel s.r.o.', 'street' => 'Test 1', 'city' => 'Praha', 'zip' => '11000',
            'country_iso2' => 'CZ', 'currency_default_id' => $this->currencyId,
        ], $this->supplierId);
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

    public function testPartialCreditNotesUpToInvoiceAmountAreIssued(): void
    {
        $invoice = $this->issuedInvoice(954.00);
        $first = $this->draft(-500.00, $invoice);
        $rest = $this->draft(-454.00, $invoice);

        self::assertSame(200, $this->issue($first)['status']);
        self::assertSame(200, $this->issue($rest)['status']);
        // V daňové evidenci se dobropis s fakturou rovnou započte (#140).
        self::assertSame('paid', $this->docStatus($rest));
    }

    /** Podvojné účetnictví: volba firmy zapne zápočet při vystavení, bez ní zůstává dobropis nezapočtený. */
    public function testIssuingCreditNoteInDoubleEntryOffsetsOnlyWithCompanyOption(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $invoice = $this->issuedInvoice(954.00);
        $off = $this->draft(-200.00, $invoice);
        self::assertSame(200, $this->issue($off)['status']);
        self::assertSame('issued', $this->docStatus($off), 'volba vypnutá: bez zápočtu');
        self::assertSame(0.0, $this->paymentsTotal($invoice));

        $this->db->pdo()->prepare('UPDATE supplier SET credit_note_auto_offset = 1 WHERE id = ?')->execute([$this->supplierId]);
        $on = $this->draft(-300.00, $invoice);
        self::assertSame(200, $this->issue($on)['status']);
        self::assertSame('paid', $this->docStatus($on), 'volba zapnutá: zápočet při vystavení');
        self::assertSame(300.0, $this->paymentsTotal($invoice));
    }

    /** Zapnutá volba nesmí shodit vystavení, když zápočet nejde (dobropis větší než zbytek faktury). */
    public function testIssuingCreditNoteInDoubleEntryWithOptionStillIssuesWhenOffsetIsNotPossible(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry', credit_note_auto_offset = 1 WHERE id = ?")
            ->execute([$this->supplierId]);
        $invoice = $this->issuedInvoice(954.00);
        $this->db->pdo()->prepare('UPDATE invoices SET paid_total = 800 WHERE id = ?')->execute([$invoice]);
        $cn = $this->draft(-300.00, $invoice);

        self::assertSame(200, $this->issue($cn)['status']);
        self::assertSame('issued', $this->docStatus($cn));
    }

    /**
     * Konečná faktura po zúčtování zálohy (odpočtový řádek DDKP) má částku jen doplatek, tady
     * nulu. Dobropis na vrácené plnění smí jít do výše celého plnění, víc ne.
     */
    public function testFinalInvoiceAfterAdvanceDeductionLimitsBySupply(): void
    {
        $invoice = $this->issuedInvoice(1000.00);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Odpočet zálohy: daňový doklad DD1", 1, -826.45, ?, 21.00, -826.45, -173.55, -1000.00, 2)'
        )->execute([$invoice, $this->vatRateId]);
        $pdo->prepare('UPDATE invoices SET total_without_vat = 0, total_vat = 0, total_with_vat = 0 WHERE id = ?')
            ->execute([$invoice]);

        $full = $this->draft(-1000.00, $invoice);
        self::assertSame(200, $this->issue($full)['status']);

        $over = $this->issue($this->draft(-10.00, $invoice));
        self::assertSame(409, $over['status']);
        self::assertSame('credit_note_exceeds_invoice', $over['code']);
        self::assertStringContainsString('včetně odečtených záloh', (string) $over['message']);
    }

    public function testCreditNoteOverRemainderIsRefusedWithEarlierNumbers(): void
    {
        $invoice = $this->issuedInvoice(954.00);
        $first = $this->draft(-820.00, $invoice);
        $second = $this->draft(-820.00, $invoice);
        self::assertSame(200, $this->issue($first)['status']);

        $result = $this->issue($second);

        self::assertSame(409, $result['status']);
        self::assertSame('credit_note_exceeds_invoice', $result['code']);
        $message = (string) $result['message'];
        self::assertStringContainsString('Dobropis na 820,00 Kč by překročil částku faktury FV' . $invoice . ' (954,00 Kč).', $message);
        self::assertStringContainsString('Dříve vystavené dobropisy ' . $this->varsymbol($first) . ' už dobropisují 820,00 Kč.', $message);
        self::assertStringContainsString('Dobropisovat lze ještě nejvýš 134,00 Kč.', $message);
        self::assertStringNotContainsString('zaokrouhlení', $message);
        self::assertSame('draft', $this->docStatus($second));
        self::assertNull($this->varsymbol($second), 'Odmítnutí nesmí spálit číslo z řady.');
    }

    public function testCancelledCreditNoteDoesNotCount(): void
    {
        $invoice = $this->issuedInvoice(954.00);
        $first = $this->draft(-820.00, $invoice);
        self::assertSame(200, $this->issue($first)['status']);
        $cancel = $this->request($this->container->get(CancelInvoiceAction::class), 'POST', $first, ['mode' => 'internal']);
        self::assertSame(200, $cancel['status'], (string) $cancel['message']);

        self::assertSame(200, $this->issue($this->draft(-820.00, $invoice))['status']);
    }

    /**
     * Hotovostní zaokrouhlení není součástí plnění: faktura 955,20 Kč zaokrouhlená na 955 Kč
     * a dva dobropisy po 477,60 Kč zaokrouhlené na 478 Kč vracejí přesně to, co se prodalo.
     */
    public function testCashRoundingIsNotCounted(): void
    {
        $invoice = $this->issuedInvoice(955.00, rounding: -0.20);
        $first = $this->draft(-478.00, $invoice, rounding: -0.40);
        $second = $this->draft(-478.00, $invoice, rounding: -0.40);
        $third = $this->draft(-1.00, $invoice);

        self::assertSame(200, $this->issue($first)['status']);
        self::assertSame(200, $this->issue($second)['status']);
        $over = $this->issue($third);
        self::assertSame('credit_note_exceeds_invoice', $over['code']);
        self::assertStringContainsString('Částky jsou bez zaokrouhlení na celé koruny.', (string) $over['message']);
    }

    public function testStandaloneCreditNoteIsNotLimited(): void
    {
        self::assertSame(200, $this->issue($this->draft(-5000.00, null))['status']);
    }

    public function testApprovedCreditNoteOverInvoiceIsNotIssued(): void
    {
        $invoice = $this->issuedInvoice(954.00);
        self::assertSame(200, $this->issue($this->draft(-820.00, $invoice))['status']);
        $second = $this->draft(-820.00, $invoice);

        try {
            $this->container->get(AutoIssueAndSendService::class)->run($second, $this->userId, '127.0.0.1', 'phpunit');
            self::fail('Schválení nesmí vystavit dobropis nad částku faktury.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Dobropisovat lze ještě nejvýš 134,00 Kč.', $e->getMessage());
        }
        self::assertSame('draft', $this->docStatus($second));
    }

    public function testForceEditCannotRaiseIssuedCreditNoteOverInvoice(): void
    {
        $invoice = $this->issuedInvoice(954.00);
        $creditNote = $this->draft(-500.00, $invoice);
        self::assertSame(200, $this->issue($creditNote)['status']);
        $item = static fn (float $price): array => [
            'description' => 'Vrácené zboží', 'quantity' => -1, 'unit' => 'ks',
            'unit_price_without_vat' => $price,
        ];

        // 826,45 + 21 % = 1 000,00 Kč, víc než faktura
        $over = $this->forceEdit($creditNote, [$item(826.45) + ['vat_rate_id' => $this->vatRateId]]);
        self::assertSame(409, $over['status']);
        self::assertSame('credit_note_exceeds_invoice', $over['code']);
        self::assertStringContainsString('Dobropis na 1 000,00 Kč', (string) $over['message']);

        // 785,12 + 21 % = 950,00 Kč, do částky faktury
        $within = $this->forceEdit($creditNote, [$item(785.12) + ['vat_rate_id' => $this->vatRateId]]);
        self::assertSame(200, $within['status'], (string) $within['message']);
    }

    // ── karty a množství ────────────────────────────────────────────────────

    public function testCardNotOnInvoiceIsRefused(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $keyring = $this->card('KLI', 'Klíčenka');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 1);
        $creditNote = $this->draft(-121.00, $invoice);
        $this->setCard($creditNote, $keyring, -1);

        $result = $this->issue($creditNote);

        self::assertSame(409, $result['status']);
        self::assertSame('credit_note_item_not_on_invoice', $result['code']);
        self::assertStringContainsString('položku „Klíčenka“ (KLI), která není na faktuře FV' . $invoice, (string) $result['message']);
        self::assertSame('draft', $this->docStatus($creditNote));
        self::assertNull($this->varsymbol($creditNote));
    }

    public function testMoreThanSoldIsRefusedWithNumbers(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 1);
        $creditNote = $this->draft(-363.00, $invoice);
        $this->setCard($creditNote, $mug, -3);

        $result = $this->issue($creditNote);

        self::assertSame(409, $result['status']);
        self::assertSame('credit_note_quantity_exceeds_invoice', $result['code']);
        $message = (string) $result['message'];
        self::assertStringContainsString('Dobropis vrací 3 ks položky „Hrnek“ (HRN), ale na faktuře FV' . $invoice . ' je 1 ks.', $message);
        self::assertStringContainsString('Vrátit lze ještě nejvýš 1 ks.', $message);
    }

    public function testPartialReturnsUpToSoldQuantityPassAndThirdIsRefused(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 3);
        $first = $this->draft(-121.00, $invoice);
        $this->setCard($first, $mug, -2);
        $second = $this->draft(-121.00, $invoice);
        $this->setCard($second, $mug, -1);
        $third = $this->draft(-121.00, $invoice);
        $this->setCard($third, $mug, -1);

        self::assertSame(200, $this->issue($first)['status']);
        self::assertSame(200, $this->issue($second)['status']);
        $result = $this->issue($third);

        self::assertSame('credit_note_quantity_exceeds_invoice', $result['code']);
        $message = (string) $result['message'];
        self::assertStringContainsString('je 3 ks a dřívější dobropisy ' . $this->varsymbol($first) . ', ' . $this->varsymbol($second) . ' už vrátily 3 ks.', $message);
        self::assertStringContainsString('Vrátit lze ještě nejvýš 0 ks.', $message);
    }

    public function testCancelledCreditNoteReturnsQuantityBack(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 1);
        $first = $this->draft(-121.00, $invoice);
        $this->setCard($first, $mug, -1);
        self::assertSame(200, $this->issue($first)['status']);
        $second = $this->draft(-121.00, $invoice);
        $this->setCard($second, $mug, -1);
        self::assertSame('credit_note_quantity_exceeds_invoice', $this->issue($second)['code']);

        $cancel = $this->request($this->container->get(CancelInvoiceAction::class), 'POST', $first, ['mode' => 'internal']);
        self::assertSame(200, $cancel['status'], (string) $cancel['message']);

        self::assertSame(200, $this->issue($second)['status']);
    }

    /** Sleva a další řádky bez karty se řídí jen částkou, i vedle řádku s kartou. */
    public function testLineWithoutCardPassesBesideCardLine(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 1);
        $creditNote = $this->draft(-121.00, $invoice);
        $this->setCard($creditNote, $mug, -1);
        $this->db->pdo()->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Sleva", -5, 1, ?, 21.00, 0, 0, 0, 2)'
        )->execute([$creditNote, $this->vatRateId]);

        self::assertSame(200, $this->issue($creditNote)['status']);
    }

    public function testCreditNoteWithoutCardOnInvoiceWithCardPasses(): void
    {
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $this->card('HRN', 'Hrnek'), 1);

        self::assertSame(200, $this->issue($this->draft(-500.00, $invoice))['status']);
    }

    public function testForceEditCannotRaiseReturnedQuantity(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 2);
        $creditNote = $this->draft(-121.00, $invoice);
        $this->setCard($creditNote, $mug, -1);
        self::assertSame(200, $this->issue($creditNote)['status']);
        $item = static fn (float $qty): array => [
            'description' => 'Hrnek', 'quantity' => $qty, 'unit' => 'ks', 'unit_price_without_vat' => 10.00,
        ];
        $line = fn (float $qty): array => [$item($qty) + ['stock_item_id' => $mug, 'vat_rate_id' => $this->vatRateId]];

        $over = $this->forceEdit($creditNote, $line(-3));
        self::assertSame(409, $over['status']);
        self::assertSame('credit_note_quantity_exceeds_invoice', $over['code']);

        self::assertSame(200, $this->forceEdit($creditNote, $line(-2))['status']);
        // Stejné množství se uloží i po tom, co dobropisy dopředu přesáhly: zvýšení se hlídá, ne stav.
        self::assertSame(200, $this->forceEdit($creditNote, $line(-1))['status']);
    }

    /** Převzatý dobropis (import) se nekontroluje, do součtu množství se ale počítá. */
    public function testImportedCreditNoteCountsTowardQuantity(): void
    {
        $mug = $this->card('HRN', 'Hrnek');
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $mug, 3);
        $imported = $this->draft(-121.00, $invoice);
        $this->setCard($imported, $mug, -3);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = 'IMP1' WHERE id = ?")->execute([$imported]);
        $next = $this->draft(-121.00, $invoice);
        $this->setCard($next, $mug, -1);

        $result = $this->issue($next);

        self::assertSame('credit_note_quantity_exceeds_invoice', $result['code']);
        self::assertStringContainsString('dobropisy IMP1 už vrátily 3 ks', (string) $result['message']);
    }

    /** Dobropis v balení se porovnává v základní jednotce karty: 1 KT = 8 ks. */
    public function testPackagingIsConvertedToBaseUnit(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1 WHERE id = ?')->execute([$this->supplierId]);
        $box = $this->card('KRT', 'Krabice hrnků');
        $this->db->pdo()->prepare(
            "INSERT INTO stock_item_units (supplier_id, stock_item_id, unit_code, numerator, denominator, is_sales_unit) VALUES (?, ?, 'KT', 8, 1, 1)"
        )->execute([$this->supplierId, $box]);
        $invoice = $this->issuedInvoice(954.00);
        $this->setCard($invoice, $box, 2, 'KT'); // 16 ks
        $limit = $this->container->get(CreditNoteLimit::class);

        $fits = $this->draft(-121.00, $invoice);
        $this->setCard($fits, $box, -16, 'ks');
        self::assertNull($limit->rejection($this->supplierId, $fits));

        $over = $this->draft(-121.00, $invoice);
        $this->setCard($over, $box, -17, 'ks');
        $rejected = $limit->rejection($this->supplierId, $over);
        self::assertSame('credit_note_quantity_exceeds_invoice', $rejected['code'] ?? null);
        self::assertStringContainsString('je 16 ks.', (string) $rejected['message']);

        $packs = $this->draft(-121.00, $invoice);
        $this->setCard($packs, $box, -2, 'KT');
        self::assertNull($limit->rejection($this->supplierId, $packs));
        $this->setCard($packs, $box, -3, 'KT');
        self::assertSame('credit_note_quantity_exceeds_invoice', $limit->rejection($this->supplierId, $packs)['code'] ?? null);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function card(string $sku, string $name): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO stock_items (supplier_id, sku, name, unit) VALUES (?, ?, ?, "ks")')
            ->execute([$this->supplierId, $sku, $name]);

        return (int) $pdo->lastInsertId();
    }

    /** Přiřadí kartu a množství prvnímu řádku dokladu (částky řádku se nemění). */
    private function setCard(int $invoiceId, int $cardId, float $quantity, string $unit = 'ks'): void
    {
        $this->db->pdo()->prepare('UPDATE invoice_items SET stock_item_id = ?, quantity = ?, unit = ? WHERE invoice_id = ? AND order_index = 1')
            ->execute([$cardId, $quantity, $unit, $invoiceId]);
    }

    private function issuedInvoice(float $total, float $rounding = 0.0): int
    {
        $id = $this->draft($total, null, $rounding, 'invoice');
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['FV' . $id, $id]);

        return $id;
    }

    private function draft(float $total, ?int $parentId, float $rounding = 0.0, string $type = 'credit_note'): int
    {
        $unrounded = round($total - $rounding, 2);
        $base = round($unrounded / 1.21, 2);
        $tax = round($unrounded - $base, 2);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, client_id, invoice_type, parent_invoice_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, client_snapshot, supplier_snapshot, payment_method, rounding_mode,
                 total_without_vat, total_vat, total_with_vat, rounding, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, "2099-01-05", "2099-01-05", "2099-01-05", ?, 0, "{}", "{}", ?, ?,
                     ?, ?, ?, ?, "draft", "1", ?)'
        )->execute([
            $this->supplierId, $this->clientId, $type, $parentId, $this->currencyId,
            $rounding != 0.0 ? 'cash' : 'bank_transfer', $rounding != 0.0 ? 'whole_czk' : 'none',
            $base, $tax, $total, $rounding, $this->userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Zboží", ?, ?, ?, 21.00, ?, ?, ?, 1)'
        )->execute([$id, $total < 0 ? -1 : 1, abs($base), $this->vatRateId, $base, $tax, $unrounded]);

        return $id;
    }

    /** @return array{status:int, code:?string, message:?string} */
    private function issue(int $id): array
    {
        return $this->request($this->container->get(IssueInvoiceAction::class), 'POST', $id, []);
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array{status:int, code:?string, message:?string}
     */
    private function forceEdit(int $id, array $items): array
    {
        return $this->request($this->container->get(UpdateInvoiceAction::class), 'PUT', $id, ['items' => $items], ['force' => '1']);
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $query
     * @return array{status:int, code:?string, message:?string}
     */
    private function request(callable $action, string $method, int $id, array $body, array $query = []): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/invoices/' . $id)
            ->withQueryParams($query)
            ->withParsedBody($body)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $res = $action($req, new Psr7Response(), ['id' => (string) $id]);
        $res->getBody()->rewind();
        $json = (array) json_decode((string) $res->getBody(), true);

        return [
            'status'  => $res->getStatusCode(),
            'code'    => $json['error']['code'] ?? null,
            'message' => $json['error']['message'] ?? null,
        ];
    }

    private function paymentsTotal(int $invoiceId): float
    {
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_id = ?');
        $stmt->execute([$invoiceId]);

        return (float) $stmt->fetchColumn();
    }

    private function docStatus(int $id): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT status FROM invoices WHERE id = ?');
        $stmt->execute([$id]);

        return (string) $stmt->fetchColumn();
    }

    private function varsymbol(int $id): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT varsymbol FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }
}
