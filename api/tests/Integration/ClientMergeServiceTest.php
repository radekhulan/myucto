<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Service\Client\ClientMergeException;
use MyInvoice\Service\Client\ClientMergeService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Sloučení duplicitních karet partnerů ({@see ClientMergeService}) proti reálné DB:
 * vystavená a přijatá faktura, zápočet, bankovní účty (sjednocení i přesun včetně
 * párovací mapy banky), doplnění prázdných údajů, archivace zdroje, audit a odmítnutí
 * karty cizí firmy, duplicitního dokladu a rozdílného IČO.
 *
 * Syntetická data v transakci, která se v tearDown vrací.
 */
#[Group('integration')]
final class ClientMergeServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private ClientRepository $clients;
    private ClientMergeService $merge;
    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private int $baseSupplier = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 3) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->clients = $c->get(ClientRepository::class);
            $this->merge = $c->get(ClientMergeService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->baseSupplier = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->baseSupplier === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier, users).');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        [$this->supplierId, $this->currencyId] = $this->newSupplier();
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

    public function testPurchaseFlowProtectsRoutingAndMovesContractsWithoutDroppingCollisions(): void
    {
        $pdo = $this->db->pdo();
        $source = $this->client('Servis');
        $target = $this->client('Servis');
        $pdo->prepare('INSERT INTO purchase_approval_workflow_settings (supplier_id, enabled, revision, configuration) VALUES (?, 1, 1, ?)')
            ->execute([$this->supplierId, json_encode(['managed' => true, 'rules' => [['vendor_id' => $source]]])]);
        $plan = $this->merge->preview($this->supplierId, $source, $target);
        self::assertContains('approval_vendor', array_column($plan['conflicts'], 'code'));
        $pdo->prepare('UPDATE purchase_approval_workflow_settings SET configuration = ? WHERE supplier_id = ?')
            ->execute([json_encode(['managed' => true, 'rules' => [['vendor_id' => $target]]]), $this->supplierId]);
        $insert = $pdo->prepare("INSERT INTO purchase_recurring_contracts
            (supplier_id, vendor_id, currency_id, document_kind, name, period_unit, valid_from)
            VALUES (?, ?, ?, 'invoice', 'Nájem', 'month', '2026-01-01')");
        foreach ([$source, $target] as $vendor) {
            $insert->execute([$this->supplierId, $vendor, $this->currencyId]);
        }
        $plan = $this->merge->preview($this->supplierId, $source, $target);
        self::assertContains('duplicate_contract', array_column($plan['conflicts'], 'code'));
        $pdo->prepare("UPDATE purchase_recurring_contracts SET contract_reference = 'B' WHERE supplier_id = ? AND vendor_id = ?")
            ->execute([$this->supplierId, $target]);
        $this->merge->merge($this->supplierId, $source, $target, $this->userId);
        $check = $pdo->prepare('SELECT COUNT(*) FROM purchase_recurring_contracts WHERE supplier_id = ? AND vendor_id = ?');
        $check->execute([$this->supplierId, $target]);
        self::assertSame(2, (int) $check->fetchColumn());
    }

    public function testMergeMovesInvoicePurchaseInvoiceBankAccountAndOffset(): void
    {
        $pdo = $this->db->pdo();
        $source = $this->client('Dodavatel s.r.o.', ['ic' => '1234567', 'phone' => '+420 777 000 111', 'main_email' => 'ucetni@example.com']);
        $target = $this->client('Dodavatel, s.r.o.', ['ic' => '01234567', 'dic' => 'CZ01234567']);

        $invoice = $this->invoice($source, '{"company_name":"Dodavatel s.r.o."}');
        $purchase = $this->purchaseInvoice($source, 'FV-1001');
        $pdo->prepare("INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no) VALUES (?, ?, '2026-05-10', 'SYN-ZAP-1')")
            ->execute([$this->supplierId, $source]);
        $offset = (int) $pdo->lastInsertId();

        // Stejný účet na obou kartách (sjednotí se, párovací mapa přejde na účet cíle) a účet jen u zdroje (přesune se).
        $sharedSource = $this->bankAccount($source, '1000000005', '0100', manual: true);
        $sharedTarget = $this->bankAccount($target, '1000000005', '0100', registry: true);
        $onlySource = $this->bankAccount($source, '19-2000145399', '0800');
        $pdo->prepare("INSERT INTO bank_counterparty_map (supplier_id, client_bank_account_id, counterparty_account, counterparty_bank, side, client_id)
            VALUES (?, ?, '1000000005', '0100', 'outgoing', ?)")->execute([$this->supplierId, $sharedSource, $source]);
        $map = (int) $pdo->lastInsertId();

        $preview = $this->merge->preview($this->supplierId, $source, $target);
        self::assertTrue($preview['can_merge'], json_encode($preview['conflicts'], JSON_UNESCAPED_UNICODE) ?: '');
        $refs = self::refs($preview['references']);
        self::assertSame(1, $refs['invoices']['rows']);
        self::assertSame(1, $refs['purchase_invoices']['rows']);
        self::assertSame(1, $refs['offset_agreements']['rows']);
        self::assertSame(1, $refs['client_bank_accounts']['rows']);
        self::assertSame(1, $refs['client_bank_accounts']['merged']);
        self::assertSame('+420 777 000 111', $preview['fill']['phone']);
        self::assertArrayNotHasKey('ic', $preview['fill'], 'IČO cíle se nepřepisuje.');
        // Náhled nic nemění.
        self::assertSame($source, $this->col('SELECT client_id FROM invoices WHERE id = ?', $invoice));

        $result = $this->merge->merge($this->supplierId, $source, $target, $this->userId);

        self::assertSame($target, $this->col('SELECT client_id FROM invoices WHERE id = ?', $invoice));
        self::assertSame('{"company_name":"Dodavatel s.r.o."}', $this->str('SELECT client_snapshot FROM invoices WHERE id = ?', $invoice), 'Snapshot dokladu zůstává.');
        self::assertSame($target, $this->col('SELECT vendor_id FROM purchase_invoices WHERE id = ?', $purchase));
        self::assertSame($target, $this->col('SELECT partner_id FROM offset_agreements WHERE id = ?', $offset));

        self::assertSame(0, $this->col('SELECT COUNT(*) FROM client_bank_accounts WHERE client_id = ?', $source));
        self::assertSame(2, $this->col('SELECT COUNT(*) FROM client_bank_accounts WHERE client_id = ?', $target));
        self::assertSame(0, $this->col('SELECT COUNT(*) FROM client_bank_accounts WHERE id = ?', $sharedSource));
        self::assertSame($target, $this->col('SELECT client_id FROM client_bank_accounts WHERE id = ?', $onlySource));
        self::assertSame(1, $this->col('SELECT source_manual FROM client_bank_accounts WHERE id = ?', $sharedTarget), 'Zdroj údaje účtu se sečte.');
        self::assertSame($sharedTarget, $this->col('SELECT client_bank_account_id FROM bank_counterparty_map WHERE id = ?', $map));
        self::assertSame($target, $this->col('SELECT client_id FROM bank_counterparty_map WHERE id = ?', $map));

        $sourceRow = $this->row('SELECT archived_at, merged_into_client_id FROM clients WHERE id = ?', $source);
        self::assertNotNull($sourceRow['archived_at']);
        self::assertSame($target, (int) $sourceRow['merged_into_client_id']);
        $targetRow = $this->row('SELECT ic, phone, main_email FROM clients WHERE id = ?', $target);
        self::assertSame('01234567', $targetRow['ic']);
        self::assertSame('+420 777 000 111', $targetRow['phone']);
        self::assertSame('ucetni@example.com', $targetRow['main_email']);

        $audit = $this->row("SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'client.merged' AND entity_id = ? ORDER BY id DESC LIMIT 1", $this->supplierId, $target);
        $payload = json_decode((string) $audit['payload'], true);
        self::assertSame($source, $payload['source_id']);
        self::assertSame(1, $payload['moved']['invoices.client_id']);
        self::assertSame(1, $payload['moved']['purchase_invoices.vendor_id']);
        self::assertSame(1, $payload['moved']['offset_agreements.partner_id']);
        self::assertSame(1, $this->col("SELECT COUNT(*) FROM activity_log WHERE supplier_id = ? AND action = 'client.merged_into' AND entity_id = ?", $this->supplierId, $source));
        self::assertSame($target, $result['target']['id']);

        // Sloučená karta už v přehledu duplicit (ani s archivovanými) není.
        self::assertSame([], $this->clients->findDuplicateGroups($this->supplierId, true));
    }

    public function testCardOfAnotherCompanyIsRefusedAndNothingChanges(): void
    {
        $own = $this->client('Partner A', ['ic' => '27082440']);
        $ownInvoice = $this->invoice($own, '{}');
        [$foreignSupplier, $foreignCurrency] = $this->newSupplier();
        $foreign = $this->clients->create(['company_name' => 'Partner A', 'ic' => '27082440', 'street' => 'X', 'city' => 'Y', 'zip' => '11000',
            'currency_default_id' => $foreignCurrency], $foreignSupplier);

        foreach ([[$own, $foreign], [$foreign, $own]] as [$sourceId, $targetId]) {
            try {
                $this->merge->preview($this->supplierId, $sourceId, $targetId);
                self::fail('Náhled s kartou cizí firmy musí selhat.');
            } catch (ClientMergeException $e) {
                self::assertSame('not_found', $e->errorCode);
                self::assertSame(404, $e->status);
            }
            try {
                $this->merge->merge($this->supplierId, $sourceId, $targetId, $this->userId);
                self::fail('Sloučení s kartou cizí firmy musí selhat.');
            } catch (ClientMergeException $e) {
                self::assertSame('not_found', $e->errorCode);
            }
        }
        // Ani firma vlastnící obě karty v kontextu cizí firmy nic nesloučí.
        try {
            $this->merge->merge($foreignSupplier, $own, $foreign, $this->userId);
            self::fail('Karta jiné firmy musí být odmítnuta.');
        } catch (ClientMergeException $e) {
            self::assertSame('not_found', $e->errorCode);
        }

        self::assertSame($own, $this->col('SELECT client_id FROM invoices WHERE id = ?', $ownInvoice));
        self::assertSame(0, $this->col('SELECT COUNT(*) FROM clients WHERE id IN (?, ?) AND (archived_at IS NOT NULL OR merged_into_client_id IS NOT NULL)', $own, $foreign));
    }

    public function testDuplicatePurchaseDocumentOnBothCardsRefusesMerge(): void
    {
        $source = $this->client('Dodavatel B', ['dic' => 'CZ 87654321']);
        $target = $this->client('Dodavatel B s.r.o.', ['dic' => 'CZ87654321']);
        $kept = $this->purchaseInvoice($source, 'FV-77');
        $this->purchaseInvoice($target, 'FV-77');

        $preview = $this->merge->preview($this->supplierId, $source, $target);
        self::assertFalse($preview['can_merge']);
        self::assertContains('duplicate_document', array_column($preview['conflicts'], 'code'));

        try {
            $this->merge->merge($this->supplierId, $source, $target, $this->userId);
            self::fail('Duplicitní doklad musí sloučení zastavit.');
        } catch (ClientMergeException $e) {
            self::assertSame('merge_conflict', $e->errorCode);
            self::assertContains('duplicate_document', array_column($e->conflicts, 'code'));
        }
        self::assertSame($source, $this->col('SELECT vendor_id FROM purchase_invoices WHERE id = ?', $kept));
        self::assertNull($this->row('SELECT merged_into_client_id FROM clients WHERE id = ?', $source)['merged_into_client_id']);
    }

    public function testDifferentIcAndWalkInAndSelfMergeAreRefused(): void
    {
        $a = $this->client('Firma A', ['ic' => '11111111']);
        $b = $this->client('Firma A', ['ic' => '22222222']);
        $preview = $this->merge->preview($this->supplierId, $a, $b);
        self::assertFalse($preview['can_merge']);
        self::assertContains('identity_mismatch', array_column($preview['conflicts'], 'code'));

        try {
            $this->merge->preview($this->supplierId, $a, $a);
            self::fail('Kartu nelze sloučit samu se sebou.');
        } catch (ClientMergeException $e) {
            self::assertSame('same_client', $e->errorCode);
        }

        $walkIn = $this->client('Koncový zákazník');
        $this->db->pdo()->prepare('UPDATE clients SET is_walk_in = 1 WHERE id = ?')->execute([$walkIn]);
        self::assertContains('walk_in', array_column($this->merge->preview($this->supplierId, $walkIn, $a)['conflicts'], 'code'));
    }

    public function testEmailContactsOfTargetWinAndTheRestMoves(): void
    {
        $pdo = $this->db->pdo();
        $source = $this->client('Odběratel C', ['ic' => '45274649']);
        $target = $this->client('Odběratel C a.s.', ['ic' => '45274649']);
        $pdo->prepare('INSERT INTO client_email_contacts (client_id, email, usages) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)')
            ->execute([$source, 'faktury@example.com', '[]', $source, 'sklad@example.com', '[]', $target, 'FAKTURY@example.com', '[]']);

        $preview = $this->merge->preview($this->supplierId, $source, $target);
        $refs = self::refs($preview['references']);
        self::assertSame(1, $refs['client_email_contacts']['rows']);
        self::assertSame(1, $refs['client_email_contacts']['merged']);

        $this->merge->merge($this->supplierId, $source, $target, $this->userId);
        $emails = $pdo->prepare('SELECT LOWER(email) FROM client_email_contacts WHERE client_id = ? ORDER BY 1');
        $emails->execute([$target]);
        self::assertSame(['faktury@example.com', 'sklad@example.com'], $emails->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(0, $this->col('SELECT COUNT(*) FROM client_email_contacts WHERE client_id = ?', $source));
    }

    public function testSettingWithUniqueKeyKeepsTargetRowAndMovesTheRest(): void
    {
        $pdo = $this->db->pdo();
        $source = $this->client('Obchod E', ['ic' => '25596641']);
        $target = $this->client('Obchod E s.r.o.', ['ic' => '25596641']);
        $insert = $pdo->prepare('INSERT INTO bank_card_merchant_map (supplier_id, merchant_key, client_id, manual_count) VALUES (?, ?, ?, ?)');
        $insert->execute([$this->supplierId, 'obchod-e', $source, 1]);
        $clash = (int) $pdo->lastInsertId();
        $insert->execute([$this->supplierId, 'obchod-e-online', $source, 1]);
        $moved = (int) $pdo->lastInsertId();
        $insert->execute([$this->supplierId, 'obchod-e', $target, 5]);
        $kept = (int) $pdo->lastInsertId();

        $refs = self::refs($this->merge->preview($this->supplierId, $source, $target)['references']);
        self::assertSame(1, $refs['bank_card_merchant_map']['rows']);
        self::assertSame(1, $refs['bank_card_merchant_map']['discarded']);

        $this->merge->merge($this->supplierId, $source, $target, $this->userId);
        self::assertSame(0, $this->col('SELECT COUNT(*) FROM bank_card_merchant_map WHERE id = ?', $clash));
        self::assertSame($target, $this->col('SELECT client_id FROM bank_card_merchant_map WHERE id = ?', $moved));
        self::assertSame(5, $this->col('SELECT manual_count FROM bank_card_merchant_map WHERE id = ?', $kept));
    }

    public function testArchivedDuplicateIsListedOnlyWithArchivedSwitchAndCanBeMerged(): void
    {
        $active = $this->client('Firma D', ['ic' => '1234567']);
        $archived = $this->client('Firma D s.r.o.', ['ic' => '01234567']);
        $this->clients->archive($archived);

        self::assertSame([], $this->clients->findDuplicateGroups($this->supplierId));
        $groups = $this->clients->findDuplicateGroups($this->supplierId, true);
        self::assertCount(1, $groups);
        $flags = array_column($groups[0]['clients'], 'archived', 'id');
        self::assertTrue($flags[$archived]);
        self::assertFalse($flags[$active]);

        self::assertTrue($this->merge->preview($this->supplierId, $archived, $active)['can_merge']);
        self::assertContains('target_archived', array_column($this->merge->preview($this->supplierId, $active, $archived)['conflicts'], 'code'));
        $this->merge->merge($this->supplierId, $archived, $active, $this->userId);
        self::assertSame($active, $this->col('SELECT merged_into_client_id FROM clients WHERE id = ?', $archived));
    }

    /** @return array{0:int, 1:int} */
    private function newSupplier(): array
    {
        $pdo = $this->db->pdo();
        $supplierId = $this->createIsolatedSupplier($pdo, $this->baseSupplier);
        $pdo->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, "CZK", "CZK", "Kč", "CZK", "CZK", 2, 1, 1)'
        )->execute([$supplierId]);

        return [$supplierId, (int) $pdo->lastInsertId()];
    }

    /** @param array<string,string> $extra */
    private function client(string $name, array $extra = []): int
    {
        return $this->clients->create(['company_name' => $name, 'street' => 'Ulice 1', 'city' => 'Praha', 'zip' => '11000',
            'currency_default_id' => $this->currencyId, 'is_vendor' => true] + $extra, $this->supplierId);
    }

    private function invoice(int $clientId, string $snapshot): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO invoices (supplier_id, invoice_type, client_id, varsymbol, issue_date, tax_date, due_date,
                currency_id, status, total_with_vat, created_by, client_snapshot)
            VALUES (?, "invoice", ?, ?, "2026-05-10", "2026-05-10", "2026-05-24", ?, "draft", 0, ?, ?)')
            ->execute([$this->supplierId, $clientId, (string) random_int(10000000, 99999999), $this->currencyId, $this->userId, $snapshot]);

        return (int) $pdo->lastInsertId();
    }

    private function purchaseInvoice(int $vendorId, string $number): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, issue_date, tax_date, due_date,
                received_at, currency_id, vendor_snapshot, status, created_by)
            VALUES (?, ?, ?, "2026-05-10", "2026-05-10", "2026-05-24", "2026-05-10", ?, "{}", "draft", ?)')
            ->execute([$this->supplierId, $vendorId, $number, $this->currencyId, $this->userId]);

        return (int) $pdo->lastInsertId();
    }

    private function bankAccount(int $clientId, string $account, string $bank, bool $manual = false, bool $registry = false): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO client_bank_accounts (supplier_id, client_id, account_number, bank_code, account_key, bank_key, source_manual, source_vat_registry)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->supplierId, $clientId, $account, $bank, str_replace('-', '', $account), $bank, (int) $manual, (int) $registry]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * @param list<array<string,mixed>> $references
     * @return array<string, array<string,mixed>>
     */
    private static function refs(array $references): array
    {
        return array_column($references, null, 'table');
    }

    private function col(string $sql, int ...$params): int
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    private function str(string $sql, int ...$params): string
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return (string) $stmt->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function row(string $sql, int ...$params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }
}
