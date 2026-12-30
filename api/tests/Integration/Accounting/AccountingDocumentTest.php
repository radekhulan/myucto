<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Action\Accounting\AccountingDocumentPdfAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentNotFound;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\DimensionSplitAllocation;
use MyInvoice\Service\Accounting\InternalDocumentService;
use MyInvoice\Service\Accounting\EntryForm\EntryForm;
use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Service\Pdf\AccountingDocumentPdfRenderer;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Service\Accounting\PostingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Strana „Účetní doklad" (GET /api/accounting/journal/for-document/{source}/{id}/accounting-document.pdf).
 *
 * Hlídá, že strana nese údaje dokladu a jeho předkontaci tak, jak je v deníku: řádky
 * zápisu s účty, textem a dimenzemi (jménem typu i hodnoty), storno jako dvojici
 * zápisů, úhrady ze stejných součtů jako detail dokladu, a že cizí doklad nevrátí.
 * Syntetická data, vše v jedné transakci, tearDown rollbackne. Soft-skip bez cfg.php.
 */
#[Group('integration')]
final class AccountingDocumentTest extends TestCase
{
    private const YEAR = 2099;

    private Connection $db;
    private AccountingDocumentService $service;
    private AccountingDocumentPdfAction $action;
    private PostingService $posting;
    private EntryFormService $entryForms;
    private DocumentPostingGroup $groups;
    private DimensionAssignmentRepository $dimensions;
    private CreditNoteOffsetService $creditNotes;
    private AccountingDocumentPdfRenderer $renderer;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private int $czId = 0;
    private int $centreValueId = 0;
    private int $centreTypeId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db         = $container->get(Connection::class);
            $this->service    = $container->get(AccountingDocumentService::class);
            $this->action     = $container->get(AccountingDocumentPdfAction::class);
            $this->posting    = $container->get(PostingService::class);
            $this->entryForms = $container->get(EntryFormService::class);
            $this->groups     = $container->get(DocumentPostingGroup::class);
            $this->dimensions = $container->get(DimensionAssignmentRepository::class);
            $this->creditNotes = $container->get(CreditNoteOffsetService::class);
            $this->renderer = $container->get(AccountingDocumentPdfRenderer::class);
            $periods          = $container->get(AccountingPeriodRepository::class);
            $seeder           = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId       = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->currencyId === 0 || $this->userId === 0 || $this->czId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/currency/user/country) v DB.');
        }
        if ((string) $pdo->query("SELECT accounting_mode FROM supplier WHERE id = {$this->supplierId}")->fetchColumn() !== 'double_entry') {
            $this->markTestSkipped('Firma není v podvojném účetnictví — deník neexistuje.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $seeder->seedForSupplier($this->supplierId);
        $periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');

        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind, sort_order) VALUES (?, 'UDSTR', 'Středisko UD', 'custom', 90)")
            ->execute([$this->supplierId]);
        $this->centreTypeId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'K1', 'Klub syntetický')")
            ->execute([$this->centreTypeId, $this->supplierId]);
        $this->centreValueId = (int) $pdo->lastInsertId();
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

    public function testPurchaseInvoiceCarriesNumbersPartnerPostingWithDimensionsAndPayments(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', '12345679');
        $id = $this->purchaseInvoice($vendor, 'PF-UD-1', 'DOD-77', 1000.00, 210.00, settledOutside: 500.00);
        $this->post('purchase_invoice', $id, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 1000.0, 'line_text' => 'Materiál na tábor'],
            ['account_code' => '343', 'side' => 'debit', 'amount' => 210.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1210.0],
        ], dimensionOnLine: 0, documentNo: 'PF-UD-1');

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);

        self::assertSame('Přijatá faktura', $data['title']);
        self::assertSame('PF-UD-1', $data['our_number']);
        self::assertSame('DOD-77', $data['counterparty_number']);
        self::assertSame('Dodavatel Syntetický s.r.o.', $data['partner']['name']);
        self::assertSame('12345679', $data['partner']['ic']);
        self::assertSame(
            [['label' => 'Vystaveno', 'date' => self::YEAR . '-06-15'], ['label' => 'DUZP', 'date' => self::YEAR . '-06-15'], ['label' => 'Splatnost', 'date' => self::YEAR . '-06-29']],
            $data['dates'],
        );
        self::assertSame([['Základ', 1000.0], ['DPH', 210.0], ['Celkem', 1210.0]],
            array_map(static fn (array $a): array => [$a['label'], $a['amount']], $data['amounts']));
        self::assertSame('Materiál na tábor', $data['description']);

        self::assertCount(1, $data['entries']);
        $entry = $data['entries'][0];
        self::assertNull($entry['label']);
        self::assertSame([['MD', '501', 1000.0], ['MD', '343', 210.0], ['D', '321', 1210.0]],
            array_map(static fn (array $l): array => [$l['side'], $l['account_code'], $l['amount']], $entry['lines']));
        self::assertSame('Materiál na tábor', $entry['lines'][0]['text']);
        self::assertSame([['type' => 'Středisko UD', 'value' => 'K1 Klub syntetický']], $entry['lines'][0]['dimensions'],
            'Dimenze řádku jménem typu i hodnoty, ne id.');
        self::assertSame([], $entry['lines'][1]['dimensions']);
        self::assertSame(1210.0, $entry['debit']);
        self::assertSame(1210.0, $entry['credit']);

        // Dimenze mají vlastní řádek pod položkou (přes Účet a Text) a krátká dvojice se nezalomí.
        $html = $this->renderer->html($data);
        self::assertMatchesRegularExpression(
            '~<td class="has-dims">Materiál na tábor</td>.*?</tr>\s*<tr>\s*<td class="dims-cell"></td>\s*<td colspan="2" class="dims-cell">'
            . '<span class="dk">Středisko&nbsp;UD:</span>&nbsp;<span class="dv">K1&nbsp;Klub&nbsp;syntetický</span>~su',
            $html,
        );
        self::assertStringContainsString('<th>Text</th>', $html);

        // Hodnota s kódem stejným jako název (projekt BHCO2026) se vypíše jednou.
        $this->db->pdo()->prepare("UPDATE dimension_values SET code = 'BHCO2026', name = 'BHCO2026' WHERE id = ?")->execute([$this->centreValueId]);
        $again = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame([['type' => 'Středisko UD', 'value' => 'BHCO2026']], $again['entries'][0]['lines'][0]['dimensions']);
        self::assertStringContainsString('Součet MD / D', $html);
        self::assertStringContainsString('Materiál na tábor', $html);
        self::assertStringContainsString('DOD-77', $html);
        self::assertStringNotContainsString('není zaúčtován', $html);

        // Úhrada mimo evidenci je jeden z kanálů PurchaseSettledExpr: rozpis i součet souhlasí s detailem.
        self::assertSame([['Mimo evidenci', 500.0]],
            array_map(static fn (array $p): array => [$p['channel'], $p['amount']], $data['payments']['rows']));
        self::assertSame(500.0, $data['payments']['paid']);
        self::assertSame(710.0, $data['payments']['remaining']);
    }

    public function testUnpostedPurchaseInvoiceHasNoEntries(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-2', 'DOD-78', 100.00, 0.00);

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);

        self::assertSame([], $data['entries']);
        self::assertSame([['Celkem', 100.0]], array_map(static fn (array $a): array => [$a['label'], $a['amount']], $data['amounts']),
            'Doklad bez DPH neukazuje nulový základ a DPH.');
        self::assertSame([], $data['payments']['rows']);
        self::assertSame(100.0, $data['payments']['remaining']);
    }

    public function testReversedInternalDocumentPrintsNoEntry(): void
    {
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: 0, documentNo: 'ID-UD-1');
        $reversalId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 300.0, 'is_red_storno' => true],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 300.0, 'is_red_storno' => true],
        ], dimensionOnLine: null, documentNo: 'ID-UD-1-S');
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$reversalId, $entryId]);
        $partner = $this->client('Partner Syntetický z.s.', '87654321');
        $this->db->pdo()->prepare(
            "INSERT INTO internal_documents
                (supplier_id, document_no, title, kind, document_date, entry_date, partner_id, partner_name, amount,
                 status, journal_entry_id, reversal_entry_id, reversal_reason, created_by)
             VALUES (?, 'ID-UD-1', 'Přeúčtování nákladu', 'reclassification', ?, ?, ?, 'Partner Syntetický z.s.', 300,
                 'reversed', ?, ?, 'Chybný účet', ?)"
        )->execute([$this->supplierId, self::YEAR . '-03-01', self::YEAR . '-03-02', $partner, $entryId, $reversalId, $this->userId]);
        $id = (int) $this->db->pdo()->lastInsertId();

        $data = $this->service->build($this->supplierId, 'internal_document', $id);

        self::assertSame('Interní doklad', $data['title']);
        self::assertSame('Přeúčtování', $data['subtitle']);
        self::assertSame('ID-UD-1', $data['our_number']);
        self::assertSame('87654321', $data['partner']['ic']);
        self::assertSame('Stornováno: Chybný účet', $data['state']);
        self::assertNull($data['payments']);
        self::assertSame([], $data['entries'], 'Stornovaný zápis ani jeho storno se na účetní doklad netisknou.');
        self::assertStringContainsString('Doklad je stornovaný a v deníku nemá platný zápis.', $this->renderer->html($data));
    }

    public function testCashDocumentShowsRegisterAndOwnEntry(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default, is_active)
                       VALUES (?, 'Pokladna UD', 'CZK', '211', 0, 1)")->execute([$this->supplierId]);
        $register = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, tax_date,
                           description, doc_number, partner_name, total_amount, status, created_by)
                       VALUES (?, ?, 'out', 'purchase', ?, ?, 'Nákup drobného materiálu', 'VPD-UD-1', 'Prodejna Syntetická', 250.00, 'posted', ?)")
            ->execute([$this->supplierId, $register, self::YEAR . '-04-10', self::YEAR . '-04-10', $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $this->post('cash', $id, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 250.0],
            ['account_code' => '211', 'side' => 'credit', 'amount' => 250.0],
        ], dimensionOnLine: 0, documentNo: 'VPD-UD-1');

        $data = $this->service->build($this->supplierId, 'cash_document', $id);

        self::assertSame('Výdajový pokladní doklad', $data['title']);
        self::assertSame('Pokladna Pokladna UD (211)', $data['subtitle']);
        self::assertSame('VPD-UD-1', $data['our_number']);
        self::assertSame('Prodejna Syntetická', $data['partner']['name']);
        self::assertSame('Nákup drobného materiálu', $data['description']);
        self::assertCount(1, $data['entries']);
        self::assertSame([['type' => 'Středisko UD', 'value' => 'K1 Klub syntetický']], $data['entries'][0]['lines'][0]['dimensions']);
    }

    public function testOtherItemShowsKindPostingAndRemaining(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO other_items
               (supplier_id, side, title, issued_on, accounting_on, due_on, currency, amount, amount_czk,
                account_code, counter_account_code, status, document_no, variable_symbol, partner_name, posted_at)
             VALUES (?, 'payable', 'Nájem klubovny', ?, ?, ?, 'CZK', 800, 800, '379', '518', 'posted', 'OZ-UD-1', '2099001', 'Pronajímatel Syntetický', ?)"
        )->execute([$this->supplierId, self::YEAR . '-05-01', self::YEAR . '-05-01', self::YEAR . '-05-31', self::YEAR . '-05-01 10:00:00']);
        $id = (int) $pdo->lastInsertId();
        $this->post('other_item', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 800.0],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 800.0],
        ], dimensionOnLine: 0, documentNo: 'OZ-UD-1');

        $data = $this->service->build($this->supplierId, 'other_item', $id);

        self::assertSame('Ostatní závazek', $data['title']);
        self::assertSame('OZ-UD-1', $data['our_number']);
        self::assertSame('2099001', $data['variable_symbol']);
        self::assertSame('Pronajímatel Syntetický', $data['partner']['name']);
        self::assertSame(['Vystaveno', 'Datum účetního případu', 'Splatnost'], array_column($data['dates'], 'label'));
        self::assertCount(1, $data['entries']);
        self::assertSame(0.0, $data['payments']['paid']);
        self::assertSame(800.0, $data['payments']['remaining']);
    }

    public function testDocumentOfAnotherSupplierIsNotFound(): void
    {
        $other = (int) $this->db->pdo()->query("SELECT id FROM supplier WHERE id <> {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn();
        if ($other === 0) {
            self::markTestSkipped('V DB je jen jedna firma.');
        }
        $ids = $this->oneOfEach();
        foreach ($ids as $type => $id) {
            // Kontrola: ve vlastní firmě doklad existuje, jinak by test nic nehlídal.
            self::assertSame($type, $this->service->build($this->supplierId, $type, $id)['type']);
            try {
                $this->service->build($other, $type, $id);
                self::fail($type . ': doklad jiné firmy se nesmí načíst.');
            } catch (AccountingDocumentNotFound) {
                self::addToAssertionCount(1);
            }
        }
        $url = ['purchase_invoice' => 'purchase-invoices', 'internal_document' => 'internal-documents',
            'cash_document' => 'cash-documents', 'other_item' => 'other-items'];
        // Druhá firma v podvojném účetnictví (jen v transakci testu), ať akce dojde až k hledání dokladu.
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$other]);
        foreach ($ids as $type => $id) {
            self::assertSame(404, $this->callAction($url[$type], $id, supplierId: $other)->getStatusCode(), $type);
        }
    }

    public function testTaxEvidenceSupplierIsRejected(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-TE', 'DOD-80', 100.00, 0.00);
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplierId]);

        $resp = $this->callAction('purchase-invoices', $id);

        self::assertSame(403, $resp->getStatusCode());
        self::assertSame('wrong_accounting_mode', json_decode((string) $resp->getBody(), true)['error']['code'] ?? null);
    }

    /** Strana nese hlavičku i úhrady dokladu, proto vedle účetnictví chce i čtení modulu dokladu. */
    public function testRequiresReadOfDocumentModule(): void
    {
        $ids = $this->oneOfEach();
        $role = static fn (array $perms): EffectiveRole => new EffectiveRole(1, 'Syntetická role', 'staff', true, $perms);
        $all = ['accounting' => 1, 'purchase_invoices' => 1, 'cash' => 1, 'other_items' => 1];

        self::assertSame(200, $this->callAction('cash-documents', $ids['cash_document'], role: $role($all))->getStatusCode());
        $withoutCash = $all;
        unset($withoutCash['cash']);
        self::assertSame(403, $this->callAction('cash-documents', $ids['cash_document'], role: $role($withoutCash))->getStatusCode());
        self::assertSame(200, $this->callAction('internal-documents', $ids['internal_document'], role: $role($withoutCash))->getStatusCode());
        $withoutOther = $all;
        unset($withoutOther['other_items']);
        self::assertSame(403, $this->callAction('other-items', $ids['other_item'], role: $role($withoutOther))->getStatusCode());
        $withoutPurchase = $all;
        unset($withoutPurchase['purchase_invoices']);
        self::assertSame(403, $this->callAction('purchase-invoices', $ids['purchase_invoice'], role: $role($withoutPurchase))->getStatusCode());
        self::assertSame(403, $this->callAction('purchase-invoices', $ids['purchase_invoice'],
            role: $role(['purchase_invoices' => 1]))->getStatusCode(), 'Bez účetnictví ani přijatou fakturu.');
    }

    /**
     * Řádky úhrad jsou ve stejné měně a se stejným znaménkem jako součet „Uhrazeno"
     * (PurchaseSettledExpr): korunová pokladna u faktury v EUR se přepočte kurzem dokladu,
     * příjmový pokladní doklad u dobropisu je záporně a každý kanál má vlastní řádek.
     */
    public function testPaymentRowsMatchSettledSumInDocumentCurrency(): void
    {
        $pdo = $this->db->pdo();
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $eur = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'EUR' AND supplier_id = {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn()
            ?: $pdo->query("SELECT id FROM currencies WHERE code = 'EUR' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        if ($eur === 0) {
            self::markTestSkipped('Chybí měna EUR.');
        }
        $register = $this->register();

        // 1) Faktura 100 EUR (kurz 25) uhrazená z korunové pokladny 2 500 Kč.
        $fx = $this->purchaseInvoice($vendor, 'PF-UD-FX', 'DOD-FX', 100.00, 0.00, currencyId: $eur, rate: 25.0);
        $this->cashDoc($register, 'out', 2500.00, 'VPD-UD-FX', purchaseInvoiceId: $fx);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $fx);
        self::assertSame([['Pokladna', 'VPD-UD-FX', 100.0]], $this->paymentTriples($data));
        self::assertSame(100.0, $data['payments']['paid']);
        self::assertSame($this->settled($fx), 100.0);
        self::assertSame('EUR', $data['payments']['currency']);
        self::assertSame([['Celkem', 100.0, null], ['Kurz', 25.0, null], ['Celkem v CZK', 2500.0, 'CZK']],
            array_map(static fn (array $a): array => [$a['label'], $a['amount'], $a['currency'] ?? null], $data['amounts']));

        // 2) Dobropis −500 vrácený příjmovým pokladním dokladem.
        $cn = $this->purchaseInvoice($vendor, 'PF-UD-DB', 'DOD-DB', -500.00, 0.00, kind: 'credit_note');
        $this->cashDoc($register, 'in', 500.00, 'PPD-UD-DB', purchaseInvoiceId: $cn);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $cn);
        self::assertSame([['Pokladna', 'PPD-UD-DB', -500.0]], $this->paymentTriples($data));
        self::assertSame(-500.0, $data['payments']['paid']);

        // 3) Faktura 1 000: banka (spárovaná, nezaúčtovaná), zápočtová dohoda, zápočet dobropisu a mimo evidenci.
        $mixed = $this->purchaseInvoice($vendor, 'PF-UD-MIX', 'DOD-MIX', 1000.00, 0.00, settledOutside: 50.00);
        $pdo->prepare("INSERT INTO bank_statements (supplier_id, account_number, statement_number, statement_date, file_name, file_hash) VALUES (?, '1000000005/0100', '12', ?, 'syn.gpc', ?)")
            ->execute([$this->supplierId, self::YEAR . '-06-20', bin2hex(random_bytes(16))]);
        $statement = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO bank_transactions (statement_id, amount, posted_at) VALUES (?, -400, ?)')->execute([$statement, self::YEAR . '-06-20']);
        $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, 400)')
            ->execute([$this->supplierId, (int) $pdo->lastInsertId(), $mixed]);
        $pdo->prepare("INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no, status) VALUES (?, ?, ?, 'ZD-UD-1', 'confirmed')")
            ->execute([$this->supplierId, $vendor, self::YEAR . '-06-21']);
        $pdo->prepare("INSERT INTO offset_agreement_items (supplier_id, agreement_id, doc_type, doc_id, amount) VALUES (?, ?, 'purchase_invoice', ?, 300)")
            ->execute([$this->supplierId, (int) $pdo->lastInsertId(), $mixed]);
        $pdo->prepare("INSERT INTO credit_note_offsets (supplier_id, doc_type, invoice_id, credit_note_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, 200, ?)")
            ->execute([$this->supplierId, $mixed, $cn, self::YEAR . '-06-22']);
        $account = (int) $pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, amount, settled_on, status) VALUES (?, 'purchase_invoice', ?, ?, 25, ?, 'confirmed')")
            ->execute([$this->supplierId, $mixed, $account, self::YEAR . '-06-24']);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $mixed);
        self::assertSame([
            ['Banka', 'výpis 12', 400.0],
            ['Zápočtová dohoda', 'ZD-UD-1', 300.0],
            ['Zápočet dobropisu', 'PF-UD-DB', 200.0],
            ['Zápočet proti účtu', '379 ' . $pdo->query("SELECT name FROM chart_of_accounts WHERE id = {$account}")->fetchColumn(), 25.0],
            ['Mimo evidenci', null, 50.0],
        ], $this->paymentTriples($data), 'Každý kanál settled() má vlastní řádek, žádný „Nevysvětlený rozdíl".');
        self::assertSame(975.0, $data['payments']['paid']);
        self::assertSame(25.0, $data['payments']['remaining']);
        self::assertSame($this->settled($mixed), round(array_sum(array_column($data['payments']['rows'], 'amount')), 2));

        // 4) Faktura 100 EUR (kurz 25) uhrazená korunovým pohybem 2 500 Kč (bankAmountSql přepočte na nominál).
        $fxBank = $this->purchaseInvoice($vendor, 'PF-UD-FXB', 'DOD-FXB', 100.00, 0.00, currencyId: $eur, rate: 25.0);
        $pdo->prepare('INSERT INTO bank_transactions (statement_id, amount, posted_at) VALUES (?, -2500, ?)')->execute([$statement, self::YEAR . '-06-23']);
        $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, 2500)')
            ->execute([$this->supplierId, (int) $pdo->lastInsertId(), $fxBank]);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $fxBank);
        self::assertSame([['Banka', 'výpis 12', 100.0]], $this->paymentTriples($data));
        self::assertSame($this->settled($fxBank), 100.0);
        self::assertSame(100.0, $data['payments']['paid']);
    }

    private function settled(int $id): float
    {
        return round((float) $this->db->pdo()->query('SELECT ' . PurchaseSettledExpr::settled('pi') . " FROM purchase_invoices pi WHERE pi.id = {$id}")->fetchColumn(), 2);
    }

    /** Oprava jiné dvojice zůstatkového zápisu se na doklad převzaté položky netiskne (cizí řádky). */
    public function testOriginEntryPairCorrectionOfOtherLinesIsNotPrinted(): void
    {
        $pdo = $this->db->pdo();
        $this->entryForms->schedule($this->supplierId, self::YEAR . '-01-01', EntryForm::Single, $this->userId);
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 5000.0],
            ['account_code' => '325', 'side' => 'credit', 'amount' => 5000.0],
            ['account_code' => '501', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '325', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: null, documentNo: 'PS-UD-PR');
        $pdo->prepare(
            "INSERT INTO other_items
               (supplier_id, side, title, issued_on, accounting_on, due_on, currency, amount, amount_czk,
                account_code, counter_account_code, status, document_no, posted_at)
             VALUES (?, 'payable', 'Převzatý závazek', ?, ?, ?, 'CZK', 1200, 1200, '325', '518', 'posted', 'OZ-UD-PR', ?)"
        )->execute([$this->supplierId, self::YEAR . '-01-01', self::YEAR . '-01-01', self::YEAR . '-01-31', self::YEAR . '-01-01 10:00:00']);
        $itemId = (int) $pdo->lastInsertId();
        $line = $pdo->query("SELECT line_no, account_id FROM journal_entry_lines WHERE entry_id = {$entryId} AND side = 'credit' AND amount = 5000")->fetch(\PDO::FETCH_ASSOC);
        $pdo->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, doc_type, doc_id, amount, kind)
                       VALUES (?, ?, ?, ?, 'credit', 'other_item', ?, 1200, 'origin')")
            ->execute([$this->supplierId, $entryId, (int) $line['line_no'], (int) $line['account_id'], $itemId]);
        $otherPair = (int) $pdo->query("SELECT pair_no FROM journal_entry_lines WHERE entry_id = {$entryId} AND amount = 300 LIMIT 1")->fetchColumn();
        $this->posting->reversePairs($this->supplierId, $entryId, [$otherPair], ['entry_date' => self::YEAR . '-06-20', 'user_id' => $this->userId],
            ['debit_account_code' => '549', 'credit_account_code' => '325']);

        $entries = $this->service->build($this->supplierId, 'other_item', $itemId)['entries'];

        self::assertSame(['PS-UD-PR'], array_column($entries, 'document_no'), 'Opravný zápis cizí dvojice se netiskne.');
        self::assertSame([['D', '325', 1200.0]],
            array_map(static fn (array $l): array => [$l['side'], $l['account_code'], $l['amount']], $entries[0]['lines']));
    }

    public function testOtherItemTakenOverFromBalancePrintsOnlyItsOriginLine(): void
    {
        $pdo = $this->db->pdo();
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 5000.0],
            ['account_code' => '325', 'side' => 'credit', 'amount' => 5000.0, 'line_text' => 'Zůstatek závazků'],
        ], dimensionOnLine: null, documentNo: 'PS-UD-1');
        $pdo->prepare(
            "INSERT INTO other_items
               (supplier_id, side, title, issued_on, accounting_on, due_on, currency, amount, amount_czk,
                account_code, counter_account_code, status, document_no, posted_at)
             VALUES (?, 'payable', 'Převzatý závazek', ?, ?, ?, 'CZK', 1200, 1200, '325', '518', 'posted', 'OZ-UD-PS', ?)"
        )->execute([$this->supplierId, self::YEAR . '-01-01', self::YEAR . '-01-01', self::YEAR . '-01-31', self::YEAR . '-01-01 10:00:00']);
        $itemId = (int) $pdo->lastInsertId();
        $line = $pdo->query("SELECT id, line_no, account_id FROM journal_entry_lines WHERE entry_id = {$entryId} AND side = 'credit'")->fetch(\PDO::FETCH_ASSOC);
        $pdo->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, doc_type, doc_id, amount, kind)
                       VALUES (?, ?, ?, ?, 'credit', 'other_item', ?, 1200, 'origin')")
            ->execute([$this->supplierId, $entryId, (int) $line['line_no'], (int) $line['account_id'], $itemId]);
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'K2', 'Oddíl')")
            ->execute([$this->centreTypeId, $this->supplierId]);
        $otherCentreId = (int) $pdo->lastInsertId();
        $this->dimensions->replaceLineSplits($this->supplierId, (int) $line['id'], [
            $this->centreTypeId => [$this->centreValueId => 0.65, $otherCentreId => 0.35],
        ]);

        $entries = $this->service->build($this->supplierId, 'other_item', $itemId)['entries'];

        self::assertCount(1, $entries);
        self::assertSame('PS-UD-1', $entries[0]['document_no']);
        self::assertSame('Předpis v zápisu původu (převzato ze zůstatku)', $entries[0]['label']);
        self::assertTrue($entries[0]['partial']);
        self::assertSame([['D', '325', 1200.0]],
            array_map(static fn (array $l): array => [$l['side'], $l['account_code'], $l['amount']], $entries[0]['lines']),
            'Jen řádek předpisu a jen částka položky, ne celý zůstatkový zápis.');
        self::assertSame([
            ['type' => 'Středisko UD', 'parts' => [
                ['label' => 'K1 Klub syntetický', 'share' => '65', 'amount' => 780.0],
                ['label' => 'K2 Oddíl', 'share' => '35', 'amount' => 420.0],
            ]],
        ], $entries[0]['lines'][0]['dimensions']);

        // Druhá část předpisu na jiném řádku, která s ním nesedí účtem: vytiskne se jen sedící část a poznámka.
        $debitLine = (int) $pdo->query("SELECT line_no FROM journal_entry_lines WHERE entry_id = {$entryId} AND side = 'debit'")->fetchColumn();
        $pdo->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, doc_type, doc_id, amount, kind)
                       VALUES (?, ?, ?, ?, 'debit', 'other_item', ?, 100, 'origin')")
            ->execute([$this->supplierId, $entryId, $debitLine, (int) $line['account_id'], $itemId]);
        $partial = $this->service->build($this->supplierId, 'other_item', $itemId);
        self::assertCount(1, $partial['entries'][0]['lines']);
        self::assertTrue($partial['origin_mismatch']);
        self::assertStringContainsString('Část předpisu převzatého ze zůstatku', $this->renderer->html($partial));
        $pdo->prepare('DELETE FROM journal_settlement_allocations WHERE doc_id = ? AND kind = ? AND line_no = ?')->execute([$itemId, 'origin', $debitLine]);
        self::assertFalse($this->service->build($this->supplierId, 'other_item', $itemId)['origin_mismatch']);

        // Rozpad s jiným účtem, než má řádek, se nepočítá (migrace 2192).
        $other = (int) $pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379' LIMIT 1")->fetchColumn();
        $pdo->prepare('UPDATE journal_settlement_allocations SET account_id = ? WHERE doc_id = ? AND kind = ?')->execute([$other, $itemId, 'origin']);
        $mismatch = $this->service->build($this->supplierId, 'other_item', $itemId);
        self::assertSame([], $mismatch['entries']);
        self::assertTrue($mismatch['origin_mismatch']);
        self::assertStringContainsString('nesouhlasí s řádkem zápisu původu', $this->renderer->html($mismatch));
        $pdo->prepare('UPDATE journal_settlement_allocations SET account_id = ? WHERE doc_id = ? AND kind = ?')->execute([(int) $line['account_id'], $itemId, 'origin']);

        // Zrušený předpis (released_on) už zaúčtováním položky není.
        $pdo->prepare('UPDATE journal_settlement_allocations SET released_on = ? WHERE doc_id = ? AND kind = ?')
            ->execute([self::YEAR . '-02-01', $itemId, 'origin']);
        $released = $this->service->build($this->supplierId, 'other_item', $itemId);
        self::assertSame([], $released['entries']);
        self::assertFalse($released['origin_mismatch']);

        // Stornovaná položka bez platného zápisu: poznámka o stornu, ne „nezaúčtováno".
        $pdo->prepare("UPDATE other_items SET status = 'reversed' WHERE id = ?")->execute([$itemId]);
        $html = $this->renderer->html($this->service->build($this->supplierId, 'other_item', $itemId));
        self::assertStringContainsString('Doklad je stornovaný a v deníku nemá platný zápis.', $html);
        self::assertStringNotContainsString('není zaúčtován', $html);
    }

    /**
     * Kód shodný s názvem se nevypisuje dvakrát. Systémová hodnota, jejíž název je popiskem jiné
     * hodnoty téhož typu, proto dostane kód, i když ta druhá hodnota na dokladu není (popisek je
     * na všech dokladech stejný). Stejný název v jiném typu kód nepřidá.
     */
    public function testSystemValueNamedLikeOtherValueOfTypeCarriesCode(): void
    {
        $pdo = $this->db->pdo();
        $type = $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind, sort_order) VALUES (?, ?, ?, 'custom', ?)");
        $type->execute([$this->supplierId, 'UDJED', 'Jednotka UD', 20]);
        $unitType = (int) $pdo->lastInsertId();
        $type->execute([$this->supplierId, 'UDDUM', 'Dům UD', 30]);
        $houseType = (int) $pdo->lastInsertId();
        $value = $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name, semantic_key) VALUES (?, ?, ?, ?, ?)");
        $value->execute([$unitType, $this->supplierId, 'X1', 'X1', null]);
        $value->execute([$unitType, $this->supplierId, 'Y1', 'Y1', null]);
        $value->execute([$unitType, $this->supplierId, 'unit:991', 'X1', 'unit:991']);
        $unit = (int) $pdo->lastInsertId();
        $value->execute([$houseType, $this->supplierId, 'house:992', 'Y1', 'house:992']);
        $house = (int) $pdo->lastInsertId();
        // Shoda s popiskem „kód název“ jiné hodnoty (kód A, název B → „A B“).
        $value->execute([$houseType, $this->supplierId, 'A', 'B', null]);
        $value->execute([$houseType, $this->supplierId, 'house:993', 'A B', 'house:993']);
        $houseAb = (int) $pdo->lastInsertId();
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 10.0],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 10.0],
        ], dimensionOnLine: null, documentNo: 'ID-UD-JED');
        $lineId = (int) $pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$entryId} ORDER BY line_no, id LIMIT 1")->fetchColumn();
        $this->dimensions->replaceLineDimensions($this->supplierId, $lineId, [$unitType => $unit, $houseType => $house]);
        $secondLineId = (int) $pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$entryId} ORDER BY line_no DESC, id DESC LIMIT 1")->fetchColumn();
        $this->dimensions->replaceLineDimensions($this->supplierId, $secondLineId, [$houseType => $houseAb]);
        $pdo->prepare("INSERT INTO internal_documents (supplier_id, document_no, title, kind, document_date, entry_date, amount, status, journal_entry_id, created_by)
                       VALUES (?, 'ID-UD-JED', 'Jednotky', 'other', ?, ?, 10, 'posted', ?, ?)")
            ->execute([$this->supplierId, self::YEAR . '-03-02', self::YEAR . '-03-02', $entryId, $this->userId]);

        $documentId = (int) $pdo->lastInsertId();
        $lines = $this->service->build($this->supplierId, 'internal_document', $documentId)['entries'][0]['lines'];

        self::assertSame([['type' => 'Jednotka UD', 'value' => 'X1 (unit:991)'], ['type' => 'Dům UD', 'value' => 'Y1']], $lines[0]['dimensions']);
        self::assertSame([['type' => 'Dům UD', 'value' => 'A B (house:993)']], $lines[1]['dimensions']);

        // Vyřazená hodnota popisek nemění: tištěný doklad má být stejný i po vyřazení číselníku.
        $pdo->prepare("UPDATE dimension_values SET is_active = 0 WHERE type_id = ? AND code = 'X1'")->execute([$unitType]);
        $lines = $this->service->build($this->supplierId, 'internal_document', $documentId)['entries'][0]['lines'];
        self::assertSame('X1 (unit:991)', $lines[0]['dimensions'][0]['value']);
    }

    /**
     * Středisko rozdělené mezi víc hodnot: na řádku nemá jedinou hodnotu, tiskne se rozpad
     * s procentem a dílem částky. Zbytek po zaokrouhlení dostane stejná hodnota jako v sestavách.
     */
    public function testSplitDimensionPrintsValuesWithShareAndAmount(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind, sort_order) VALUES (?, 'UDZAK2', 'Zakázka UD', 'custom', 10)")
            ->execute([$this->supplierId]);
        $jobType = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'Z1', 'Tábor')")->execute([$jobType, $this->supplierId]);
        $jobValue = (int) $pdo->lastInsertId();
        $centre = $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)");
        $centre->execute([$this->centreTypeId, $this->supplierId, 'K2', 'Oddíl']);
        $k2 = (int) $pdo->lastInsertId();
        $centre->execute([$this->centreTypeId, $this->supplierId, 'K3', 'Kroužek']);
        $k3 = (int) $pdo->lastInsertId();
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 100.0],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 100.0],
        ], dimensionOnLine: null, documentNo: 'ID-UD-ROZ');
        $lineId = (int) $pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$entryId} ORDER BY line_no, id LIMIT 1")->fetchColumn();
        $this->dimensions->replaceLineDimensions($this->supplierId, $lineId, [$jobType => $jobValue]);
        $third = 1 / 3;
        $this->dimensions->replaceLineSplits($this->supplierId, $lineId, [$this->centreTypeId => [$k3 => $third, $this->centreValueId => $third, $k2 => $third]]);
        $pdo->prepare("INSERT INTO internal_documents (supplier_id, document_no, title, kind, document_date, entry_date, amount, status, journal_entry_id, created_by)
                       VALUES (?, 'ID-UD-ROZ', 'Rozpad', 'other', ?, ?, 100, 'posted', ?, ?)")
            ->execute([$this->supplierId, self::YEAR . '-03-03', self::YEAR . '-03-03', $entryId, $this->userId]);

        $data = $this->service->build($this->supplierId, 'internal_document', (int) $pdo->lastInsertId());

        self::assertSame([
            ['type' => 'Zakázka UD', 'value' => 'Z1 Tábor'],
            ['type' => 'Středisko UD', 'parts' => [
                ['label' => 'K1 Klub syntetický', 'share' => '33,33', 'amount' => 33.34],
                ['label' => 'K2 Oddíl', 'share' => '33,33', 'amount' => 33.33],
                ['label' => 'K3 Kroužek', 'share' => '33,33', 'amount' => 33.33],
            ]],
        ], $data['entries'][0]['lines'][0]['dimensions'], 'Rozpad podle pořadí typů, zbytek na hodnotu s nejnižším id (jako DimensionSplitAllocation).');
        self::assertSame([], $data['entries'][0]['lines'][1]['dimensions']);
        self::assertStringContainsString(
            '<span class="dk">Středisko&nbsp;UD:</span>&nbsp;<span class="dv">K1&nbsp;Klub&nbsp;syntetický&nbsp;33,33&nbsp;%&nbsp;(33,34)</span>, '
            . '<span class="dv">K2&nbsp;Oddíl&nbsp;33,33&nbsp;%&nbsp;(33,33)</span>, <span class="dv">K3&nbsp;Kroužek&nbsp;33,33&nbsp;%&nbsp;(33,33)</span>',
            $this->renderer->html($data),
        );

        // Díly sedí na sestavy po dimenzi: stejná čísla jako DimensionSplitAllocation v SQL.
        [$sql, $params] = DimensionSplitAllocation::partsSql($this->centreTypeId, null, $this->supplierId);
        $stmt = $pdo->prepare("SELECT p.value_id, p.amount FROM ({$sql}) p WHERE p.line_id = ? ORDER BY p.value_id");
        $stmt->execute([...$params, $lineId]);
        $report = array_map('floatval', array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'amount', 'value_id'));
        self::assertSame([$this->centreValueId => 33.34, $k2 => 33.33, $k3 => 33.33], $report);
    }

    /**
     * Díly rozpadu sedí haléř na haléř na sestavy i tam, kde by výpočet v plovoucí čárce
     * zaokrouhlil půl haléře jinam (1 695,30 × 0,65 / 0,35), i se dvěma typy s rozpadem na jednom
     * řádku (zbytek se dělí po typu). Větší podíl je první, i když má vyšší id hodnoty; červené
     * storno má díly zrcadlové. Rozpad přebíjí jedinou hodnotu téhož typu a procento je poměr
     * k součtu podílů typu (podíly z importu nemusí dávat 1).
     */
    public function testSplitPartsMatchReportsForUnequalSharesAndRedStorno(): void
    {
        $pdo = $this->db->pdo();
        $value = $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)");
        $value->execute([$this->centreTypeId, $this->supplierId, 'K2', 'Oddíl']);
        $k2 = (int) $pdo->lastInsertId();
        $value->execute([$this->centreTypeId, $this->supplierId, 'K3', 'Kroužek']);
        $k3 = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind, sort_order) VALUES (?, 'UDZAK3', 'Zakázka UD', 'custom', 10)")
            ->execute([$this->supplierId]);
        $jobType = (int) $pdo->lastInsertId();
        $value->execute([$jobType, $this->supplierId, 'Z1', 'Tábor']);
        $z1 = (int) $pdo->lastInsertId();
        $value->execute([$jobType, $this->supplierId, 'Z2', 'Výprava']);
        $z2 = (int) $pdo->lastInsertId();
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1695.30],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 1695.30],
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1695.30, 'is_red_storno' => true],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 1695.30, 'is_red_storno' => true],
        ], dimensionOnLine: null, documentNo: 'ID-UD-ROZ2');
        $lineIds = array_map('intval', $pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$entryId} ORDER BY line_no, id")->fetchAll(\PDO::FETCH_COLUMN));
        $this->dimensions->replaceLineSplits($this->supplierId, $lineIds[0], [
            $this->centreTypeId => [$k2 => 0.35, $k3 => 0.65],
            $jobType => [$z1 => 0.6, $z2 => 0.4],
        ]);
        // Jediná hodnota střediska vedle rozpadu téhož typu (rozpad ji přebíjí).
        $this->dimensions->replaceLineSplits($this->supplierId, $lineIds[1], [$this->centreTypeId => [$k2 => 0.5, $k3 => 0.5]]);
        $this->dimensions->replaceLineDimensions($this->supplierId, $lineIds[1], [$this->centreTypeId => $k2]);
        $this->dimensions->replaceLineSplits($this->supplierId, $lineIds[2], [$this->centreTypeId => [$k2 => 0.35, $k3 => 0.65]]);
        // Podíly 0,5 / 0,3 (nesčítají se do 1, tak je může zanechat import).
        $this->dimensions->replaceLineSplits($this->supplierId, $lineIds[3], [$this->centreTypeId => [$k2 => 0.5, $k3 => 0.5]]);
        $pdo->prepare("UPDATE journal_entry_line_dimension_splits SET share = 0.3 WHERE line_id = ? AND dimension_value_id = ?")->execute([$lineIds[3], $k3]);
        $pdo->prepare("INSERT INTO internal_documents (supplier_id, document_no, title, kind, document_date, entry_date, amount, status, journal_entry_id, created_by)
                       VALUES (?, 'ID-UD-ROZ2', 'Rozpad 2', 'other', ?, ?, 0, 'posted', ?, ?)")
            ->execute([$this->supplierId, self::YEAR . '-03-04', self::YEAR . '-03-04', $entryId, $this->userId]);

        $lines = $this->service->build($this->supplierId, 'internal_document', (int) $pdo->lastInsertId())['entries'][0]['lines'];

        self::assertSame([
            ['type' => 'Zakázka UD', 'parts' => [
                ['label' => 'Z1 Tábor', 'share' => '60', 'amount' => 1017.18],
                ['label' => 'Z2 Výprava', 'share' => '40', 'amount' => 678.12],
            ]],
            ['type' => 'Středisko UD', 'parts' => [
                ['label' => 'K3 Kroužek', 'share' => '65', 'amount' => 1101.94],
                ['label' => 'K2 Oddíl', 'share' => '35', 'amount' => 593.36],
            ]],
        ], $lines[0]['dimensions']);
        self::assertSame('K2 Oddíl', $lines[1]['dimensions'][0]['parts'][0]['label'], 'Rozpad přebíjí jedinou hodnotu.');
        self::assertCount(2, $lines[1]['dimensions'][0]['parts']);
        self::assertSame([
            ['label' => 'K3 Kroužek', 'share' => '65', 'amount' => -1101.94],
            ['label' => 'K2 Oddíl', 'share' => '35', 'amount' => -593.36],
        ], $lines[2]['dimensions'][0]['parts']);
        self::assertSame([
            ['label' => 'K2 Oddíl', 'share' => '62,5', 'amount' => -1059.56],
            ['label' => 'K3 Kroužek', 'share' => '37,5', 'amount' => -635.74],
        ], $lines[3]['dimensions'][0]['parts']);

        // Stejné haléře jako sestavy po dimenzi, pro každý typ zvlášť.
        $report = function (int $typeId, int $lineId) use ($pdo): array {
            [$sql, $params] = DimensionSplitAllocation::partsSql($typeId, null, $this->supplierId);
            $stmt = $pdo->prepare("SELECT p.value_id, p.amount FROM ({$sql}) p WHERE p.line_id = ? ORDER BY p.value_id");
            $stmt->execute([...$params, $lineId]);
            return array_map('floatval', array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'amount', 'value_id'));
        };
        self::assertSame([$k2 => 593.36, $k3 => 1101.94], $report($this->centreTypeId, $lineIds[0]));
        self::assertSame([$z1 => 1017.18, $z2 => 678.12], $report($jobType, $lineIds[0]));
        self::assertSame([$k2 => 1059.56, $k3 => 635.74], $report($this->centreTypeId, $lineIds[3]));
    }

    public function testDimensionsFollowTypeSortOrder(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind, sort_order) VALUES (?, 'UDZAK', 'Zakázka UD', 'custom', 10)")
            ->execute([$this->supplierId]);
        $jobType = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, 'Z1', 'Zakázka syntetická')")
            ->execute([$jobType, $this->supplierId]);
        $jobValue = (int) $pdo->lastInsertId();
        $entryId = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 10.0],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 10.0],
        ], dimensionOnLine: null, documentNo: 'ID-UD-DIM');
        $lineId = (int) $pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$entryId} ORDER BY line_no, id LIMIT 1")->fetchColumn();
        $this->dimensions->replaceLineDimensions($this->supplierId, $lineId, [$this->centreTypeId => $this->centreValueId, $jobType => $jobValue]);
        $pdo->prepare("INSERT INTO internal_documents (supplier_id, document_no, title, kind, document_date, entry_date, amount, status, journal_entry_id, created_by)
                       VALUES (?, 'ID-UD-DIM', 'Dimenze', 'other', ?, ?, 10, 'posted', ?, ?)")
            ->execute([$this->supplierId, self::YEAR . '-03-01', self::YEAR . '-03-01', $entryId, $this->userId]);

        $documentId = (int) $pdo->lastInsertId();
        $data = $this->service->build($this->supplierId, 'internal_document', $documentId);

        self::assertSame([['type' => 'Zakázka UD', 'value' => 'Z1 Zakázka syntetická'], ['type' => 'Středisko UD', 'value' => 'K1 Klub syntetický']], $data['entries'][0]['lines'][0]['dimensions'],
            'Pořadí podle sort_order typu, ne podle id typu.');
        self::assertStringContainsString(
            '<span class="dv">Z1&nbsp;Zakázka&nbsp;syntetická</span>&emsp; <span class="dk">Středisko&nbsp;UD:</span>',
            $this->renderer->html($data), 'Dvojice oddělené mezerou, typ a hodnota bez zalomení.');

        // Hodnota z dat uživatele se escapuje; dlouhá (nad 40 znaků) se smí zalomit.
        $pdo->prepare("UPDATE dimension_values SET name = ? WHERE id = ?")->execute(['A&B <x>', $jobValue]);
        $html = $this->renderer->html($this->service->build($this->supplierId, 'internal_document', $documentId));
        self::assertStringContainsString('<span class="dv">Z1&nbsp;A&amp;B&nbsp;&lt;x&gt;</span>', $html);
        $pdo->prepare("UPDATE dimension_values SET name = ? WHERE id = ?")->execute([str_repeat('Dlouhý název zakázky ', 3), $jobValue]);
        $html = $this->renderer->html($this->service->build($this->supplierId, 'internal_document', $documentId));
        self::assertStringContainsString('<span class="dv">Z1 Dlouhý název zakázky Dlouhý', $html);
    }

    public function testForeignCurrencyCashAmountCarriesItsCurrency(): void
    {
        $id = $this->cashDoc($this->register(), 'out', 100.00, 'VPD-UD-EUR');
        $this->db->pdo()->prepare("UPDATE cash_documents SET currency_code = 'EUR', amount_foreign = 4, fx_rate = 25 WHERE id = ?")->execute([$id]);

        $amounts = $this->service->build($this->supplierId, 'cash_document', $id)['amounts'];

        self::assertSame('EUR', $amounts[0]['currency'] ?? null);
        self::assertSame(4.0, $amounts[0]['amount']);
    }

    /** Dobropis po zápočtu proti faktuře (CreditNoteOffsetService) má řádek zápočtu, ne „uhrazeno bez úhrady". */
    public function testCreditNoteOffsetAgainstInvoiceShowsOnBothDocuments(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $invoice = $this->purchaseInvoice($vendor, 'PF-UD-INV', 'DOD-INV', 1000.00, 0.00);
        $credit = $this->purchaseInvoice($vendor, 'PF-UD-CN', 'DOD-CN', -300.00, 0.00, kind: 'credit_note');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ? WHERE id = ?')->execute([$invoice, $credit]);
        $res = $this->creditNotes->applyForPurchase($this->supplierId, $credit, $this->userId);
        self::assertNull($res['reason'], 'Zápočet dobropisu musí projít.');

        $cn = $this->service->build($this->supplierId, 'purchase_invoice', $credit);
        self::assertSame([['Započteno na fakturu', 'PF-UD-INV', -300.0]], $this->paymentTriples($cn));
        self::assertSame(-300.0, $cn['payments']['paid']);
        self::assertSame(0.0, $cn['payments']['remaining']);

        $inv = $this->service->build($this->supplierId, 'purchase_invoice', $invoice);
        self::assertSame([['Zápočet dobropisu', 'PF-UD-CN', 300.0]], $this->paymentTriples($inv));
        self::assertSame(300.0, $inv['payments']['paid']);

        // Dobropis mimo stav `paid`: paidAmount() zápočet nepočítá, rozpis ho tedy neukáže
        // a nevznikne ani dorovnávací řádek.
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'received' WHERE id = ?")->execute([$credit]);
        $cn = $this->service->build($this->supplierId, 'purchase_invoice', $credit);
        self::assertSame([], $this->paymentTriples($cn));
        self::assertSame(0.0, $cn['payments']['paid']);
    }

    /** Zvláštní případy paidAmount(): faktura ručně uhrazená bez úhrady a DDKP. */
    public function testPaidWithoutRecordedPaymentIsLabelled(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $manual = $this->purchaseInvoice($vendor, 'PF-UD-PAID', 'DOD-PAID', 100.00, 0.00);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid' WHERE id = ?")->execute([$manual]);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $manual);
        self::assertSame([['Označeno jako uhrazené bez úhrady', null, 100.0]], $this->paymentTriples($data));
        self::assertSame(100.0, $data['payments']['paid']);

        $ddkp = $this->purchaseInvoice($vendor, 'PF-UD-DDKP', 'DOD-DDKP', 100.00, 21.00, kind: 'tax_document');
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $ddkp);
        self::assertSame([['Uhrazeno zálohou', null, 121.0]], $this->paymentTriples($data));
        self::assertSame(121.0, $data['payments']['paid']);
    }

    public function testCancelledPurchaseInvoicePrintsOnlyValidEntry(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-ST', 'DOD-ST', 200.00, 0.00);
        $entryId = $this->post('purchase_invoice', $id, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 200.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 200.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-ST');
        $reversalId = $this->post('purchase_invoice', null, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 200.0, 'is_red_storno' => true],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 200.0, 'is_red_storno' => true],
        ], dimensionOnLine: null, documentNo: 'PF-UD-ST-S');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$reversalId, $entryId]);
        $pdo->prepare("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?")->execute([$id]);

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);

        self::assertSame('Stornováno', $data['state']);
        self::assertSame([], $data['entries'], 'Stornovaný zápis ani jeho storno se na účetní doklad netisknou.');
        self::assertStringContainsString('Doklad je stornovaný a v deníku nemá platný zápis.', $this->renderer->html($data));

        // Přeúčtování stornem: původní zápis stornuje PostingService a doklad
        // dostane nový platný zápis; tiskne se jen ten.
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-RP', 'DOD-RP', 200.00, 0.00);
        $original = $this->post('purchase_invoice', $id, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 200.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 200.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-RP-1');
        $this->posting->reverse($this->supplierId, $original, ['entry_date' => self::YEAR . '-06-20']);
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 200.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 200.0],
        ], dimensionOnLine: 0, documentNo: 'PF-UD-ST-2');
        $count = $this->db->pdo()->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND source_type = 'purchase_invoice' AND source_id = ?");
        $count->execute([$this->supplierId, $id]);
        // Storno nese source_id NULL (vazba jen přes reversed_by), ke zdroji patří původní a nový zápis.
        self::assertSame(2, (int) $count->fetchColumn(), 'Předpoklad: doklad má stornovaný původní zápis a nový zápis.');

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);

        self::assertSame(['PF-UD-ST-2'], array_column($data['entries'], 'document_no'));
        self::assertNull($data['entries'][0]['label']);
        self::assertSame(['518', '321'], array_column($data['entries'][0]['lines'], 'account_code'));
        self::assertSame([['type' => 'Středisko UD', 'value' => 'K1 Klub syntetický']], $data['entries'][0]['lines'][0]['dimensions']);
        $html = $this->renderer->html($data);
        self::assertStringNotContainsString('PF-UD-RP-1', $html);
    }

    /** Oprava dvojice (JournalPairCorrectionService) se na účetním dokladu projeví výsledným stavem. */
    public function testPairCorrectionPrintsResultingPairs(): void
    {
        $this->entryForms->schedule($this->supplierId, self::YEAR . '-01-01', EntryForm::Single, $this->userId);
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $meta = ['entry_date' => self::YEAR . '-06-20', 'user_id' => $this->userId];

        $id = $this->purchaseInvoice($vendor, 'PF-UD-PC', 'DOD-PC', 600.00, 0.00);
        $entry = $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 600.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 600.0],
        ], dimensionOnLine: 0, documentNo: 'PF-UD-PC');
        $correction = $this->posting->reversePairs($this->supplierId, $entry, [1], $meta,
            ['debit_account_code' => '501', 'credit_account_code' => '321']);
        $correctionNo = (string) $this->db->pdo()->query("SELECT document_no FROM journal_entries WHERE id = {$correction}")->fetchColumn();

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame([$correctionNo], array_column($data['entries'], 'document_no'),
            'Původní dvojice 518/321 je přeúčtovaná, platí jen nová dvojice opravného zápisu.');
        self::assertSame(['501', '321'], array_column($data['entries'][0]['lines'], 'account_code'),
            'Stornovací zrcadlo dvojice se netiskne, jen nová dvojice.');
        self::assertSame('Přeúčtování dvojice zápisu PF-UD-PC', $data['entries'][0]['label']);
        self::assertSame([600.0, 600.0], [$data['entries'][0]['debit'], $data['entries'][0]['credit']]);

        // Storno opravného zápisu vrátí platnost původní dvojice.
        $this->posting->reverse($this->supplierId, $correction, ['entry_date' => self::YEAR . '-06-25']);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame(['PF-UD-PC'], array_column($data['entries'], 'document_no'));
        self::assertSame(['518', '321'], array_column($data['entries'][0]['lines'], 'account_code'));
        self::assertSame([['type' => 'Středisko UD', 'value' => 'K1 Klub syntetický']], $data['entries'][0]['lines'][0]['dimensions']);

        // Storno dvojice bez náhrady: platné zaúčtování nezbylo.
        $id2 = $this->purchaseInvoice($vendor, 'PF-UD-PS', 'DOD-PS2', 300.00, 0.00);
        $entry2 = $this->post('purchase_invoice', $id2, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-PS');
        $this->posting->reversePairs($this->supplierId, $entry2, [1], $meta);
        self::assertSame([], $this->service->build($this->supplierId, 'purchase_invoice', $id2)['entries']);
    }

    /** Oprava opravy a plné storno zápisu s opravenou dvojicí: platí vždy jen poslední stav. */
    public function testChainedPairCorrectionsAndFullStornoAfterPairCorrection(): void
    {
        $this->entryForms->schedule($this->supplierId, self::YEAR . '-01-01', EntryForm::Single, $this->userId);
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $meta = ['entry_date' => self::YEAR . '-06-20', 'user_id' => $this->userId];
        $pairOf = function (int $entryId, string $account): int {
            $stmt = $this->db->pdo()->prepare("SELECT l.pair_no FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
                WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code = ? AND l.is_red_storno = 0");
            $stmt->execute([$this->supplierId, $entryId, $account]);
            return (int) $stmt->fetchColumn();
        };

        // Oprava opravy: 518 → 501 → 549; tiskne se jen 549.
        $id = $this->purchaseInvoice($vendor, 'PF-UD-CC', 'DOD-CC', 600.00, 0.00);
        $entry = $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 600.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 600.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-CC');
        $first = $this->posting->reversePairs($this->supplierId, $entry, [1], $meta,
            ['debit_account_code' => '501', 'credit_account_code' => '321']);
        $this->posting->reversePairs($this->supplierId, $first, [$pairOf($first, '501')], $meta,
            ['debit_account_code' => '549', 'credit_account_code' => '321']);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame([['549', '321']], array_map(static fn (array $e): array => array_column($e['lines'], 'account_code'), $data['entries']));

        // Plné storno zápisu, jehož jedna dvojice je přeúčtovaná: PostingService stornuje zbylé dvojice
        // i novou dvojici opravy (další opravný zápis), platné zaúčtování nezbude.
        $id2 = $this->purchaseInvoice($vendor, 'PF-UD-FS', 'DOD-FS', 900.00, 0.00);
        $entry2 = $this->post('purchase_invoice', $id2, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 600.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 600.0],
            ['account_code' => '512', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-FS');
        $this->posting->reversePairs($this->supplierId, $entry2, [$pairOf($entry2, '518')], $meta,
            ['debit_account_code' => '501', 'credit_account_code' => '321']);
        $this->posting->reverse($this->supplierId, $entry2, ['entry_date' => self::YEAR . '-06-25']);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id2);
        self::assertSame([], $data['entries']);
    }

    /** Převzatý doklad zaúčtovaný víc zápisy (skupina zaúčtování) vytiskne všechny, koncept zápisu žádný. */
    public function testGroupOwnedEntriesPrintedAndDraftEntryNot(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $id = $this->purchaseInvoice($vendor, 'PF-UD-GR', 'DOD-GR', 500.00, 0.00);
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-GR-1');
        $second = $this->post('manual', null, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 200.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 200.0],
        ], dimensionOnLine: 0, documentNo: 'PF-UD-GR-2');
        $this->groups->attach($this->supplierId, 'purchase_invoice', $id, [$second]);

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame(['PF-UD-GR-1', 'PF-UD-GR-2'], array_column($data['entries'], 'document_no'));
        self::assertSame([['type' => 'Středisko UD', 'value' => 'K1 Klub syntetický']], $data['entries'][1]['lines'][0]['dimensions']);

        $draftDoc = $this->purchaseInvoice($vendor, 'PF-UD-KO', 'DOD-KO', 100.00, 0.00);
        $this->posting->postDocument($this->supplierId, 'purchase_invoice', $draftDoc, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 100.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 100.0],
        ], ['entry_date' => self::YEAR . '-06-15', 'document_no' => 'PF-UD-KO', 'posted' => false]);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $draftDoc);
        self::assertSame([], $data['entries'], 'Koncept zápisu není platné zaúčtování.');
        $html = $this->renderer->html($data);
        self::assertStringContainsString('Doklad není zaúčtován v deníku.', $html);
        self::assertDoesNotMatchRegularExpression('/podpis|přílohy k faktuře/iu', $html, 'Strana je jen souhrn bez podpisů a příloh.');
    }

    /** Počet dotazů tisku nesmí růst s počtem zápisů ve skupině (žádné načítání po zápisech). */
    public function testGroupEntriesLoadedWithoutQueryPerEntry(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $selects = function (int $groupSize, string $suffix, bool $chain = false) use ($vendor): int {
            $id = $this->purchaseInvoice($vendor, 'PF-UD-N' . $suffix, 'DOD-N' . $suffix, 100.00 * $groupSize, 0.00);
            $members = [];
            for ($i = 0; $i < $groupSize; $i++) {
                $members[] = $this->post('manual', null, [
                    ['account_code' => '518', 'side' => 'debit', 'amount' => 100.0],
                    ['account_code' => '321', 'side' => 'credit', 'amount' => 100.0],
                ], dimensionOnLine: null, documentNo: 'PF-UD-N' . $suffix . '-' . $i);
                if ($chain) {
                    // Storno a storno storna: validOnly načítá řetěz po vrstvách.
                    $storno = $this->posting->reverse($this->supplierId, end($members), ['entry_date' => self::YEAR . '-06-20']);
                    $this->posting->reverse($this->supplierId, $storno, ['entry_date' => self::YEAR . '-06-21']);
                }
            }
            $this->groups->attach($this->supplierId, 'purchase_invoice', $id, $members);
            $count = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
            $before = $count();
            $entries = $this->service->build($this->supplierId, 'purchase_invoice', $id)['entries'];
            $after = $count();
            self::assertCount($groupSize, $entries);
            return $after - $before - 1;
        };
        $selects(1, 'W'); // první tisk plní cache (účtová osnova, nastavení), neměří se
        // Načítání po zápisech by přidalo aspoň 2 dotazy na zápis (+8); ±1 dělají sdílené cache.
        self::assertLessThanOrEqual($selects(2, 'A') + 2, $selects(6, 'B'));
        self::assertLessThanOrEqual($selects(2, 'C', true) + 2, $selects(6, 'D', true), 'Řetěz storen se načítá dávkou.');
    }

    /** Storno storna zápis obnoví: tiskne se původní zápis, ne „není zaúčtován“. */
    public function testStornoOfStornoRestoresEntry(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-SS', 'DOD-SS', 200.00, 0.00);
        $entry = $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 200.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 200.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-SS');
        $storno = $this->posting->reverse($this->supplierId, $entry, ['entry_date' => self::YEAR . '-06-20']);
        self::assertSame([], $this->service->build($this->supplierId, 'purchase_invoice', $id)['entries']);

        $this->posting->reverse($this->supplierId, $storno, ['entry_date' => self::YEAR . '-06-21']);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame(['PF-UD-SS'], array_column($data['entries'], 'document_no'));
        self::assertNull($data['entries'][0]['label']);
    }

    /** Doklad zastoupený v počátečních stavech (vazba na otevírací zápis) uvede ten zápis místo „nezaúčtováno". */
    public function testOpeningBalanceDocumentPointsToOpeningEntry(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-PS', 'DOD-PS', 300.00, 0.00);
        $opening = $this->post('opening', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: null, documentNo: 'PS-UD-OTV');
        $pdo->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, note) VALUES (?, ?, 'purchase_invoice', ?, ?)")
            ->execute([$this->supplierId, $opening, $id, OpeningBalanceDocuments::NOTE]);

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);

        self::assertSame([], $data['entries']);
        self::assertSame(['id' => $opening, 'document_no' => 'PS-UD-OTV', 'entry_date' => self::YEAR . '-06-15'], $data['opening_entry']);
        self::assertStringContainsString('otevírací zápis PS-UD-OTV', $this->renderer->html($data));
        $pdo->prepare("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = ?")->execute([$id]);
        $html = $this->renderer->html($this->service->build($this->supplierId, 'purchase_invoice', $id));
        self::assertStringContainsString('otevírací zápis PS-UD-OTV', $html);
        self::assertStringNotContainsString('nemá platný zápis', $html);
        $pdo->prepare("UPDATE purchase_invoices SET status = 'booked' WHERE id = ?")->execute([$id]);

        // Vlastní zápis stornovaný: platné zaúčtování nemá, platí vazba na otevírací zápis.
        $own = $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 300.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 300.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-PS-VL');
        $this->posting->reverse($this->supplierId, $own, ['entry_date' => self::YEAR . '-06-20']);
        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        self::assertSame([], $data['entries']);
        self::assertSame('PS-UD-OTV', $data['opening_entry']['document_no'] ?? null);

        // Stornovaný otevírací zápis už doklad nezastupuje (stejně jako OpeningBalanceDocuments::inOpeningSql).
        $pdo->prepare('UPDATE journal_entries SET reversed_by = id WHERE id = ?')->execute([$opening]);
        self::assertNull($this->service->build($this->supplierId, 'purchase_invoice', $id)['opening_entry']);
    }

    /**
     * Invariant rozpisu: součet řádků bez „Započteno na fakturu" = PurchaseSettledExpr::settled()
     * i s doklady, které se do úhrady nepočítají (stornovaný a rozpracovaný VPD, koncept dohody,
     * nepotvrzený zápočet proti účtu). Rozpis je nesmí ukázat ani dorovnat zbytkovým řádkem.
     */
    public function testPaymentRowsIgnoreNotCountedDocumentsAndEqualSettled(): void
    {
        $pdo = $this->db->pdo();
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $id = $this->purchaseInvoice($vendor, 'PF-UD-INVAR', 'DOD-INVAR', 1000.00, 0.00);
        $register = $this->register();
        $this->cashDoc($register, 'out', 100.00, 'VPD-UD-OK', purchaseInvoiceId: $id);
        foreach (['reversed' => 'VPD-UD-ST', 'draft' => null] as $status => $number) {
            $doc = $this->cashDoc($register, 'out', 200.00, $number ?? 'VPD-UD-KONC', purchaseInvoiceId: $id);
            $pdo->prepare('UPDATE cash_documents SET status = ?, doc_number = ? WHERE id = ?')->execute([$status, $number, $doc]);
        }
        $pdo->prepare("INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no, status) VALUES (?, ?, ?, 'ZD-UD-KONC', 'draft')")
            ->execute([$this->supplierId, $vendor, self::YEAR . '-06-21']);
        $pdo->prepare("INSERT INTO offset_agreement_items (supplier_id, agreement_id, doc_type, doc_id, amount) VALUES (?, ?, 'purchase_invoice', ?, 300)")
            ->execute([$this->supplierId, (int) $pdo->lastInsertId(), $id]);
        $account = (int) $pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379' LIMIT 1")->fetchColumn();
        $settlementStatus = (string) $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_settlements' AND COLUMN_NAME = 'status'")->fetchColumn();
        $notConfirmed = preg_match_all("/'([a-z_]+)'/", $settlementStatus, $mm) ? array_values(array_diff($mm[1], ['confirmed'])) : [];
        self::assertNotSame([], $notConfirmed, 'invoice_settlements.status má i jiný stav než confirmed.');
        $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, amount, settled_on, status) VALUES (?, 'purchase_invoice', ?, ?, 400, ?, ?)")
            ->execute([$this->supplierId, $id, $account, self::YEAR . '-06-22', $notConfirmed[0]]);

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);

        self::assertSame([['Pokladna', 'VPD-UD-OK', 100.0]], $this->paymentTriples($data));
        $settled = (float) $pdo->query('SELECT ' . PurchaseSettledExpr::settled('pi') . " FROM purchase_invoices pi WHERE pi.id = {$id}")->fetchColumn();
        self::assertSame(round($settled, 2), round(array_sum(array_column($data['payments']['rows'], 'amount')), 2));
    }

    public function testOpeningBalanceCashDocumentPointsToOpeningEntry(): void
    {
        $id = $this->cashDoc($this->register(), 'out', 50.00, 'VPD-UD-PS');
        $opening = $this->post('opening', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 50.0],
            ['account_code' => '211', 'side' => 'credit', 'amount' => 50.0],
        ], dimensionOnLine: null, documentNo: 'PS-UD-POK');
        $this->db->pdo()->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, note) VALUES (?, ?, 'cash', ?, ?)")
            ->execute([$this->supplierId, $opening, $id, OpeningBalanceDocuments::NOTE]);

        self::assertSame($opening, $this->service->build($this->supplierId, 'cash_document', $id)['opening_entry']['id'] ?? null);
    }

    /** openingEntry() a isInOpening() musí o týchž vazbách rozhodnout stejně. */
    public function testOpeningEntryAgreesWithIsInOpening(): void
    {
        $pdo = $this->db->pdo();
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $opening = $this->post('opening', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 10.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 10.0],
        ], dimensionOnLine: null, documentNo: 'PS-UD-SH');
        $reversed = $this->post('opening', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 10.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 10.0],
        ], dimensionOnLine: null, documentNo: 'PS-UD-SH-ST');
        $pdo->prepare('UPDATE journal_entries SET reversed_by = id WHERE id = ?')->execute([$reversed]);
        $manual = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 10.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 10.0],
        ], dimensionOnLine: null, documentNo: 'ID-UD-SH');
        $link = $pdo->prepare("INSERT INTO journal_entry_document_links (supplier_id, entry_id, doc_type, doc_id, note) VALUES (?, ?, 'purchase_invoice', ?, ?)");
        $cases = ['živý otevírací' => $opening, 'stornovaný otevírací' => $reversed, 'ruční zápis' => $manual, 'bez vazby' => null];
        $n = 0;
        foreach ($cases as $label => $entry) {
            $n++;
            $doc = $this->purchaseInvoice($vendor, 'PF-UD-SH-' . $n, 'DOD-SH-' . $n, 10.00, 0.00);
            if ($entry !== null) {
                $link->execute([$this->supplierId, $entry, $doc, OpeningBalanceDocuments::NOTE]);
            }
            self::assertSame(
                OpeningBalanceDocuments::isInOpening($pdo, $this->supplierId, 'purchase_invoice', $doc),
                OpeningBalanceDocuments::openingEntry($pdo, $this->supplierId, 'purchase_invoice', $doc) !== null,
                $label,
            );
            self::assertSame($label === 'živý otevírací', OpeningBalanceDocuments::isInOpening($pdo, $this->supplierId, 'purchase_invoice', $doc), $label);
        }
    }

    /**
     * Rozpis úhrad (settlementRowsFor) musí znát každý kanál součtu settled(): nový kanál jen v settled()
     * by na straně skončil jako „Nevysvětlený rozdíl". Porovnává tabulky v SQL obou míst.
     */
    public function testSettlementRowsCoverEveryTableOfSettled(): void
    {
        preg_match_all('/\b(?:FROM|JOIN)\s+([a-z_]+)/i', PurchaseSettledExpr::settled('pi'), $m);
        $settledTables = array_values(array_unique(array_diff($m[1], ['bank_transactions', 'bank_statements', 'currencies', 'offset_agreements', 'journal_entries', 'journal_entry_lines'])));
        $method = new \ReflectionMethod(\MyInvoice\Repository\PurchaseInvoiceRepository::class, 'settlementRowsFor');
        $source = implode('', array_slice(file((string) $method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        self::assertNotSame([], $settledTables);
        foreach ($settledTables as $table) {
            self::assertMatchesRegularExpression('/\b(?:FROM|JOIN)\s+' . $table . '\b/', $source, "settlementRowsFor() nezná kanál {$table} ze settled().");
        }
        self::assertStringContainsString('settled_outside_amount', $source);
    }

    public function testInternalKindLabelsCoverAllKinds(): void
    {
        self::assertSame(InternalDocumentService::KINDS, array_keys(AccountingDocumentService::INTERNAL_KINDS),
            'Nový druh interního dokladu potřebuje popisek na tištěné straně.');
    }

    public function testActionReturnsPdfAndRejectsUnknownSource(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD/3', 'DOD-79', 100.00, 21.00);

        $ok = $this->callAction('purchase-invoices', $id);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('application/pdf', $ok->getHeaderLine('Content-Type'));
        self::assertStringContainsString('filename="ucetni-doklad-PF-UD-3.pdf"', $ok->getHeaderLine('Content-Disposition'));
        self::assertStringStartsWith('%PDF', (string) $ok->getBody());

        self::assertSame(404, $this->callAction('purchase-invoices', $id + 1000000)->getStatusCode());

        self::assertSame(422, $this->callAction('invoices', $id)->getStatusCode());
    }

    /**
     * Řádek s obdobím přes rozvahový den: základ se rozdělí poměrem dnů po obdobích a stav
     * odkladu i rozpuštění se čte ze zápisů uzávěrky (odklad = období dokladu, rozpuštění =
     * báze + předchozí období).
     */
    public function testAccrualSplitsBasisByPeriodAndReadsClosingEntries(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-CR', 'DOD-CR', 365.00, 0.00);
        $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-CR');

        $acc = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals'];
        self::assertStringContainsString('účet 381', $acc['title']);
        self::assertNull($acc['note']);
        $row = $acc['rows'][0];
        self::assertSame(365.0, $row['basis']);
        // 1. 10.–31. 12. = 92 dnů z 365 (oba kraje), zbytek v dalším roce.
        self::assertSame([92.0, 273.0], array_column($row['tranches'], 'amount'));
        self::assertSame([true, false], array_column($row['tranches'], 'origin'));
        self::assertStringContainsString('zbytek 273,00 Kč odloží na 381 uzávěrka', (string) $row['tranches'][0]['state']);
        self::assertSame('rozpustí otevření období', $row['tranches'][1]['state']);

        $period = (int) $this->db->pdo()->query("SELECT id FROM accounting_periods WHERE supplier_id = {$this->supplierId} AND starts_on = '" . self::YEAR . "-01-01'")->fetchColumn();
        $this->posting->postDocument($this->supplierId, 'prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), [
            ['account_code' => '381', 'side' => 'debit', 'amount' => 273.0],
            ['account_code' => '518', 'side' => 'credit', 'amount' => 273.0],
        ], ['entry_date' => self::YEAR . '-12-31', 'document_no' => 'UZ-UD-CR', 'posted' => true]);
        $this->posting->postDocument($this->supplierId, 'prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrualRelease($period), [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 273.0],
            ['account_code' => '381', 'side' => 'credit', 'amount' => 273.0],
        ], ['entry_date' => self::YEAR . '-12-31', 'document_no' => 'OT-UD-CR', 'posted' => true]);

        $data = $this->service->build($this->supplierId, 'purchase_invoice', $id);
        $row = $data['accruals']['rows'][0];
        self::assertSame('zbytek 273,00 Kč odložen na 381 zápisem UZ-UD-CR z 31.12.' . self::YEAR, $row['tranches'][0]['state']);
        self::assertSame('rozpuštěno zápisem OT-UD-CR z 31.12.' . self::YEAR, $row['tranches'][1]['state']);

        $html = $this->renderer->html($data);
        self::assertStringContainsString('Časové rozlišení (CZK)', $html);
        self::assertStringContainsString('rozpuštěno zápisem OT-UD-CR', $html);
    }

    /** Nezaložené období se u firmy s hospodářským rokem bere podle jejího nastavení (7/2098 - 6/2099), ne jako kalendářní rok. */
    public function testAccrualOutsideFoundedPeriodsFollowsFiscalYearOfCompany(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-HR', 'DOD-HR', 365.00, 0.00);
        $this->accrualOnItem($id, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->db->pdo()->prepare('DELETE FROM accounting_periods WHERE supplier_id = ?')->execute([$this->supplierId]);
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 7 WHERE id = ?')->execute([$this->supplierId]);

        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertSame([181.0, 184.0], array_column($row['tranches'], 'amount'));
    }

    /** Doklad bez období rozlišení blok nemá; doklad zaúčtovaný přímo na 381 stav uzávěrky nedostane. */
    public function testAccrualAbsentWithoutPeriodAndOwnDeferralHasNoClosingState(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $plain = $this->purchaseInvoice($vendor, 'PF-UD-NA', 'DOD-NA', 100.00, 0.00);
        self::assertNull($this->service->build($this->supplierId, 'purchase_invoice', $plain)['accruals']);

        $own = $this->purchaseInvoice($vendor, 'PF-UD-OWN', 'DOD-OWN', 365.00, 0.00);
        $this->accrualOnItem($own, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $own, [
            ['account_code' => '381', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-OWN');

        $acc = $this->service->build($this->supplierId, 'purchase_invoice', $own)['accruals'];
        self::assertStringContainsString('přímo na účet časového rozlišení', (string) $acc['note']);
        self::assertSame([null, null], array_column($acc['rows'][0]['tranches'], 'state'));
    }

    /** Řádek spravovaný agendou ukáže položku agendy a její plán místo stavu uzávěrky; koncept ne. */
    public function testAccrualManagedByAgendaShowsItemSchedule(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-AG', 'DOD-AG', 365.00, 0.00);
        $itemId = $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-AG');
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO accrual_items (supplier_id, item_no, title, kind, accrual_account_code, source_type, source_id, source_item_id,
                managed_by, basis_amount, period_from, period_to, method, status)
             VALUES (?, 'CR-UD-1', 'Předplatné syntetické', 'prepaid_expense', '381', 'purchase_invoice', ?, ?, 'agenda', 365, ?, ?, 'yearly', 'draft')"
        )->execute([$this->supplierId, $id, $itemId, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30']);
        $agendaId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO accrual_schedule (supplier_id, accrual_item_id, kind, due_on, amount_planned, status) VALUES (?, ?, 'release', ?, 273, 'planned')")
            ->execute([$this->supplierId, $agendaId, (self::YEAR + 1) . '-12-31']);

        self::assertNull($this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0]['agenda'], 'Koncept položky doklad nespravuje.');

        $pdo->exec("UPDATE accrual_items SET status = 'active' WHERE id = {$agendaId}");
        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertSame('CR-UD-1', $row['agenda']['item_no']);
        self::assertSame([['date' => (self::YEAR + 1) . '-12-31', 'amount' => 273.0, 'state' => 'plán']], $row['agenda']['schedule']);
        self::assertSame([null, null], array_column($row['tranches'], 'state'));
    }

    /**
     * Ostatní pohledávka s obdobím se rozlišuje po zdrojovém zápisu deníku jako výnos příštích
     * období (384); bez zápisu na výsledkovém účtu uzávěrka nic neodkládá a strana nic neslibuje.
     */
    public function testAccrualOnOtherReceivableFollowsJournalSources(): void
    {
        $id = $this->otherItemWithAccrual('receivable', 'OP-UD-CR', '378', '602');
        $acc = $this->service->build($this->supplierId, 'other_item', $id)['accruals'];
        self::assertStringContainsString('nemá v deníku zápis', (string) $acc['note']);
        self::assertSame([null, null], array_column($acc['rows'][0]['tranches'], 'state'));

        $this->posting->postDocument($this->supplierId, 'other_item', $id, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => 1200.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1000.0],
            ['account_code' => '648', 'side' => 'credit', 'amount' => 200.0],
        ], ['entry_date' => self::YEAR . '-12-01', 'document_no' => 'OP-UD-CR', 'posted' => true]);

        $acc = $this->service->build($this->supplierId, 'other_item', $id)['accruals'];
        self::assertStringContainsString('výnosy příštích období, účet 384', $acc['title']);
        self::assertNull($acc['note']);
        $row = $acc['rows'][0];
        self::assertSame(['602', '648'], $row['accounts']);
        self::assertSame(1200.0, $row['basis']);
        self::assertSame([0.0, 1200.0], array_column($row['tranches'], 'amount'));
        self::assertStringContainsString('odloží na 384 uzávěrka', (string) $row['tranches'][0]['state']);
    }

    /** Ostatní závazek zaúčtovaný přímo na 381 uzávěrka neodkládá, ani když v období odklad je. */
    public function testOtherPayablePostedToDeferralAccountGetsNoClosingState(): void
    {
        $id = $this->otherItemWithAccrual('payable', 'OZ-UD-381', '325', '381');
        $this->posting->postDocument($this->supplierId, 'other_item', $id, [
            ['account_code' => '381', 'side' => 'debit', 'amount' => 1200.0],
            ['account_code' => '325', 'side' => 'credit', 'amount' => 1200.0],
        ], ['entry_date' => self::YEAR . '-12-01', 'document_no' => 'OZ-UD-381', 'posted' => true]);
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($this->periodId()), 'UZ-UD-OZ');

        $row = $this->service->build($this->supplierId, 'other_item', $id)['accruals']['rows'][0];
        self::assertStringContainsString('přímo na účet časového rozlišení', (string) $row['note']);
        self::assertSame([null, null], array_column($row['tranches'], 'state'));
    }

    /**
     * Ocenění řádku: bez zaúčtovaného odkladu náklad včetně neuplatněné DPH; po odkladu starší
     * uzávěrky bez uloženého ocenění jen základ (z něj se i rozpouští); s uloženým oceněním to uložené.
     */
    public function testAccrualBasisFollowsWhatClosingDeferred(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-ND', 'DOD-ND', 1000.00, 210.00);
        $pdo = $this->db->pdo();
        $pdo->exec("UPDATE purchase_invoices SET vat_deduction = 'none' WHERE id = {$id}");
        $itemId = $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1210.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1210.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-ND');
        self::assertSame(1210.0, $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0]['basis']);

        $period = $this->periodId();
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), 'UZ-UD-ND');
        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertSame(1000.0, $row['basis']);
        self::assertStringContainsString('odložen na 381 zápisem UZ-UD-ND', (string) $row['tranches'][0]['state']);

        $pdo->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $period, json_encode(['prepaid_expense_accrual' => ['item_costs' => [(string) $itemId => 1210.0]]])]);
        self::assertSame(1210.0, $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0]['basis']);
    }

    /**
     * Stornovaný doklad ukáže odklad, který v deníku je, a nic neslibuje; doklad mimo založená
     * období také ne.
     */
    public function testCancelledOrUnperiodisedDocumentShowsOnlyFacts(): void
    {
        $vendor = $this->client('Dodavatel Syntetický s.r.o.', null);
        $id = $this->purchaseInvoice($vendor, 'PF-UD-ST', 'DOD-ST', 365.00, 0.00);
        $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-ST');
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($this->periodId()), 'UZ-UD-ST');
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = {$id}");

        $acc = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals'];
        self::assertStringContainsString('stornovaný', (string) $acc['note']);
        self::assertSame([null, null], array_column($acc['rows'][0]['tranches'], 'state'), 'Starší krok bez ocenění storno nevybíral; nejde poznat, zda byl doklad v odkladu.');

        $itemId = (int) $this->db->pdo()->query("SELECT id FROM purchase_invoice_items WHERE purchase_invoice_id = {$id} ORDER BY id LIMIT 1")->fetchColumn();
        $this->db->pdo()->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $this->periodId(), json_encode(['prepaid_expense_accrual' => ['item_costs' => [(string) $itemId => 365.0]]])]);
        $acc = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals'];
        self::assertStringContainsString('odložen na 381 zápisem UZ-UD-ST', (string) $acc['rows'][0]['tranches'][0]['state']);
        self::assertNull($acc['rows'][0]['tranches'][1]['state']);

        $early = $this->purchaseInvoice($vendor, 'PF-UD-EA', 'DOD-EA', 365.00, 0.00);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET issue_date = '" . (self::YEAR - 1) . "-11-01', tax_date = '" . (self::YEAR - 1) . "-11-01' WHERE id = {$early}");
        $this->accrualOnItem($early, (self::YEAR - 1) . '-11-01', self::YEAR . '-10-31');
        $tranches = $this->service->build($this->supplierId, 'purchase_invoice', $early)['accruals']['rows'][0]['tranches'];
        self::assertSame([null, null], array_column($tranches, 'state'), 'Mimo založené období se uzávěrka neslibuje.');
    }

    /** Řádek převzatý agendou po odkladu uzávěrky ukáže zápis odkladu i plán agendy s druhem řádku. */
    public function testAgendaTakeoverKeepsClosingDeferralFact(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-HO', 'DOD-HO', 365.00, 0.00);
        $itemId = $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-HO');
        $period = $this->periodId();
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), 'UZ-UD-HO');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $period, json_encode(['prepaid_expense_accrual' => ['item_costs' => [(string) $itemId => 365.0]]])]);
        $pdo->prepare(
            "INSERT INTO accrual_items (supplier_id, item_no, title, kind, accrual_account_code, source_type, source_id, source_item_id,
                managed_by, basis_amount, period_from, period_to, method, status)
             VALUES (?, 'CR-UD-HO', 'Převzato', 'prepaid_expense', '381', 'purchase_invoice', ?, ?, 'agenda', 365, ?, ?, 'yearly', 'active')"
        )->execute([$this->supplierId, $id, $itemId, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30']);
        $agendaId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO accrual_schedule (supplier_id, accrual_item_id, kind, due_on, amount_planned, status) VALUES (?, ?, 'termination', ?, 273, 'planned')")
            ->execute([$this->supplierId, $agendaId, (self::YEAR + 1) . '-03-31']);

        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertStringContainsString('odložen na 381 zápisem UZ-UD-HO', (string) $row['tranches'][0]['state']);
        self::assertNull($row['tranches'][1]['state'], 'Rozpuštění převzala agenda, otevření období ho nedělá.');
        self::assertSame('ukončení, plán', $row['agenda']['schedule'][0]['state']);

        // Otevření N+1 rozpustilo jiné doklady; řádek agendy z rozpuštění vyřadilo.
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrualRelease($period), 'OT-UD-HO');
        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertNull($row['tranches'][1]['state'], 'Zápis rozpuštění jiných dokladů není rozpuštění řádku agendy.');

        // Ručně zadaný den, od kterého rozpouští agenda, rozpuštění nedokládá.
        $pdo->exec("UPDATE accrual_items SET opening_as_of = '" . (self::YEAR + 2) . "-01-01' WHERE id = {$agendaId}");
        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertNull($row['tranches'][1]['state'], 'opening_as_of zadává i uživatel.');

        // Zrušená agenda řádek dřív spravovala; co otevření vyřadilo, už poznat nejde.
        $pdo->exec("UPDATE accrual_items SET status = 'cancelled' WHERE id = {$agendaId}");
        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertNull($row['agenda']);
        self::assertStringContainsString('odložen na 381 zápisem UZ-UD-HO', (string) $row['tranches'][0]['state'], 'Odklad dokládá uložené ocenění kroku.');
        self::assertNull($row['tranches'][1]['state'], 'Po zrušené agendě se rozpuštění neuvádí ani neslibuje.');
    }

    /** Potvrzená (nezaúčtovaná) ostatní položka není storno: uzávěrka bere její zdroje z deníku. */
    public function testConfirmedOtherItemIsNotCancelled(): void
    {
        $id = $this->otherItemWithAccrual('receivable', 'OP-UD-CF', '378', '602');
        $this->posting->postDocument($this->supplierId, 'other_item', $id, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => 1200.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1200.0],
        ], ['entry_date' => self::YEAR . '-12-01', 'document_no' => 'OP-UD-CF', 'posted' => true]);
        $this->db->pdo()->exec("UPDATE other_items SET status = 'confirmed' WHERE id = {$id}");

        $acc = $this->service->build($this->supplierId, 'other_item', $id)['accruals'];
        self::assertNull($acc['note']);
        self::assertStringContainsString('odloží na 384 uzávěrka', (string) $acc['rows'][0]['tranches'][0]['state']);
    }

    /** Po kroku odkladu (zápis je) ani v uzavřeném období se nic neslibuje; řádek mimo krok nemá stav. */
    public function testNoPromiseAfterDeferralStepOrInClosedPeriod(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-PS', 'DOD-PS', 365.00, 0.00);
        $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-PS');
        $period = $this->periodId();
        $pdo = $this->db->pdo();

        $pdo->exec("UPDATE accounting_periods SET status = 'closed' WHERE id = {$period}");
        $tranches = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0]['tranches'];
        self::assertSame([null, null], array_column($tranches, 'state'), 'Uzavřené období už nikdo neodloží.');
        $pdo->exec("UPDATE accounting_periods SET status = 'open' WHERE id = {$period}");

        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), 'UZ-UD-PS');
        $pdo->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $period, json_encode(['prepaid_expense_accrual' => ['item_costs' => ['999999999' => 1.0]]])]);
        $tranches = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0]['tranches'];
        self::assertSame([null, null], array_column($tranches, 'state'), 'Krok odkladu řádek neodložil, otevření ho nerozpustí.');
    }

    /** Ostatní položka: v odkladu je jen zdroj ze záznamu kroku, ne každý zdroj období se zápisem odkladu. */
    public function testOtherItemDeferralFollowsStepRecord(): void
    {
        $id = $this->otherItemWithAccrual('receivable', 'OP-UD-SN', '378', '602');
        $this->posting->postDocument($this->supplierId, 'other_item', $id, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => 1200.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1200.0],
        ], ['entry_date' => self::YEAR . '-12-01', 'document_no' => 'OP-UD-SN', 'posted' => true]);
        $entryId = (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE supplier_id = {$this->supplierId} AND source_type = 'other_item' AND source_id = {$id}")->fetchColumn();
        $period = $this->periodId();
        $this->closingEntry('deferred_revenue_accrual', ClosingSourceId::deferredRevenueAccrual($period), 'UZ-UD-SN');
        $pdo = $this->db->pdo();
        $other = ['item_id' => 999999999, 'doc_id' => 999999999, 'from' => (self::YEAR + 1) . '-01-01', 'to' => (self::YEAR + 1) . '-12-31',
            'basis' => 1.0, 'accounts' => ['602' => 1.0], 'source' => 'other_item', 'journal_entry_id' => 999999999, 'entries' => []];
        $pdo->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $period, json_encode(['deferred_revenue_accrual' => ['items' => [$other]]])]);

        $state = $this->service->build($this->supplierId, 'other_item', $id)['accruals']['rows'][0]['tranches'][0]['state'];
        self::assertNull($state, 'Zdroj zaúčtovaný po kroku odkladu v něm není.');

        $mine = ['doc_id' => $id, 'item_id' => $id, 'journal_entry_id' => $entryId, 'to' => (self::YEAR + 1) . '-06-30'] + $other;
        $mine2 = ['basis' => 2.0, 'accounts' => ['648' => 1.0]] + $mine;
        $pdo->prepare("UPDATE accounting_closing_steps SET payload = ? WHERE period_id = ? AND step_key = 'deferrals'")
            ->execute([json_encode(['deferred_revenue_accrual' => ['items' => [$other, $mine, $mine2]]]), $period]);
        $row = $this->service->build($this->supplierId, 'other_item', $id)['accruals']['rows'][0];
        self::assertStringContainsString('odložen na 384 zápisem UZ-UD-SN', (string) $row['tranches'][0]['state']);
        self::assertSame(3.0, $row['basis'], 'Základ odkladu je součet záznamu kroku, ne dnešní obrat zdroje.');
        self::assertSame(['602', '648'], $row['accounts']);
        self::assertSame((self::YEAR + 1) . '-06-30', $row['to'], 'Období je ze záznamu kroku.');
    }

    /** Řádek faktury v záznamu kroku má základ, ze kterého ho uzávěrka odložila a rozpouští. */
    public function testPurchaseInvoiceBasisFromStepRecord(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-SR', 'DOD-SR', 365.00, 0.00);
        $itemId = $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-SR');
        $period = $this->periodId();
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), 'UZ-UD-SR');
        $item = ['item_id' => $itemId, 'doc_id' => $id, 'from' => self::YEAR . '-10-01', 'to' => (self::YEAR + 1) . '-09-30', 'basis' => 730.0, 'accounts' => ['548' => 1.0]];
        $this->db->pdo()->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $period, json_encode(['prepaid_expense_accrual' => ['items' => [$item]]])]);
        // Období řádku se po odkladu změnilo; uzávěrka rozpouští ze záznamu (#384).
        $this->db->pdo()->exec("UPDATE purchase_invoice_items SET accrual_to = '" . (self::YEAR + 1) . "-12-31' WHERE id = {$itemId}");

        $row = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals']['rows'][0];
        self::assertSame(730.0, $row['basis']);
        self::assertSame((self::YEAR + 1) . '-09-30', $row['to']);
        self::assertSame(['548'], $row['accounts'], 'Účty odkladu jsou ze záznamu kroku.');
        self::assertSame([184.0, 546.0], array_column($row['tranches'], 'amount'));
        self::assertStringContainsString('odložen na 381 zápisem UZ-UD-SR', (string) $row['tranches'][0]['state']);
    }

    /** Doklad vrácený do konceptu po odkladu s oceněním: odklad zůstane, rozpuštění starší krok koncept nedělá. */
    public function testDraftAfterStoredCostDeferralHasNoRelease(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-DC', 'DOD-DC', 365.00, 0.00);
        $itemId = $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->post('purchase_invoice', $id, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 365.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 365.0],
        ], dimensionOnLine: null, documentNo: 'PF-UD-DC');
        $period = $this->periodId();
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), 'UZ-UD-DC');
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrualRelease($period), 'OT-UD-DC');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status, payload) VALUES (?, ?, 'deferrals', 'done', ?)")
            ->execute([$this->supplierId, $period, json_encode(['prepaid_expense_accrual' => ['item_costs' => [(string) $itemId => 365.0]]])]);
        $pdo->exec("UPDATE purchase_invoices SET status = 'draft' WHERE id = {$id}");

        $acc = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals'];
        self::assertSame('Doklad je teď koncept. Stav ukazuje jen zápisy uzávěrky, které v deníku jsou.', $acc['note']);
        $tranches = $acc['rows'][0]['tranches'];
        self::assertStringContainsString('odložen na 381 zápisem UZ-UD-DC', (string) $tranches[0]['state']);
        self::assertNull($tranches[1]['state']);
    }

    /** Koncept po odkladu starší uzávěrky: zápisy uzávěrky se ho netýkají. */
    public function testDraftAfterLegacyClosingHasNoClosingFacts(): void
    {
        $id = $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-DR', 'DOD-DR', 365.00, 0.00);
        $this->accrualOnItem($id, self::YEAR . '-10-01', (self::YEAR + 1) . '-09-30');
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'draft' WHERE id = {$id}");
        $period = $this->periodId();
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrual($period), 'UZ-UD-DR');
        $this->closingEntry('prepaid_expense_accrual', ClosingSourceId::prepaidExpenseAccrualRelease($period), 'OT-UD-DR');

        $acc = $this->service->build($this->supplierId, 'purchase_invoice', $id)['accruals'];
        self::assertStringContainsString('není zaúčtovaný', (string) $acc['note']);
        self::assertSame([null, null], array_column($acc['rows'][0]['tranches'], 'state'));
    }

    /** Stornovanou ostatní položku starší krok rozpouští po zdrojích v deníku; rozpuštění se uvede. */
    public function testReversedOtherItemKeepsLegacyRelease(): void
    {
        $id = $this->otherItemWithAccrual('receivable', 'OP-UD-RV', '378', '602');
        $this->posting->postDocument($this->supplierId, 'other_item', $id, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => 1200.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1200.0],
        ], ['entry_date' => self::YEAR . '-12-01', 'document_no' => 'OP-UD-RV', 'posted' => true]);
        $period = $this->periodId();
        $this->closingEntry('deferred_revenue_accrual', ClosingSourceId::deferredRevenueAccrual($period), 'UZ-UD-RV');
        $this->closingEntry('deferred_revenue_accrual', ClosingSourceId::deferredRevenueAccrualRelease($period), 'OT-UD-RV');
        $this->db->pdo()->exec("UPDATE other_items SET status = 'reversed' WHERE id = {$id}");

        $acc = $this->service->build($this->supplierId, 'other_item', $id)['accruals'];
        self::assertStringContainsString('stornovaná', (string) $acc['note']);
        self::assertSame('rozpuštěno zápisem OT-UD-RV z 31.12.' . self::YEAR, $acc['rows'][0]['tranches'][1]['state']);
    }

    /** Zdroj na dvou výsledkových účtech: tranše po účtech zaokrouhlené jako v uzávěrce, ne ze součtu. */
    public function testOtherItemTranchesRoundPerAccount(): void
    {
        $id = $this->otherItemWithAccrual('receivable', 'OP-UD-PA', '378', '602');
        $this->posting->postDocument($this->supplierId, 'other_item', $id, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => 2.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1.0],
            ['account_code' => '648', 'side' => 'credit', 'amount' => 1.0],
        ], ['entry_date' => self::YEAR . '-12-01', 'document_no' => 'OP-UD-PA', 'posted' => true]);
        $this->db->pdo()->prepare('UPDATE other_items SET accrual_from = ?, accrual_to = ? WHERE id = ?')
            ->execute([self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30', $id]);

        $row = $this->service->build($this->supplierId, 'other_item', $id)['accruals']['rows'][0];
        self::assertSame(2.0, $row['basis']);
        // 184/365 dnů: po účtech 0,50 + 0,50; ze součtu 2,00 by vyšlo 1,01.
        self::assertSame([1.0, 1.0], array_column($row['tranches'], 'amount'));
        self::assertStringContainsString('zbytek 1,00 Kč odloží na 384', (string) $row['tranches'][0]['state']);
    }

    /** Položka v cizí měně bez částky v Kč nemá v bloku (CZK) rozpad v měně dokladu. */
    public function testForeignOtherItemWithoutCzkHasNoBreakdown(): void
    {
        $id = $this->otherItemWithAccrual('payable', 'OZ-UD-EUR', '325', '518');
        $this->db->pdo()->exec("UPDATE other_items SET currency = 'EUR', amount = 50, amount_czk = NULL WHERE id = {$id}");
        $data = $this->service->build($this->supplierId, 'other_item', $id);
        self::assertSame([['Částka', 50.0]], array_map(static fn (array $a): array => [$a['label'], $a['amount']], $data['amounts']),
            'Bez kurzu a částky v Kč se netiskne „Kurz 0“ ani „Částka v CZK 0,00“.');
        $row = $data['accruals']['rows'][0];
        self::assertNull($row['basis']);
        self::assertSame('Položka nemá částku v Kč, rozpad nelze spočítat.', $row['error']);
        self::assertSame([], $row['tranches']);
    }

    private function periodId(): int
    {
        return (int) $this->db->pdo()->query("SELECT id FROM accounting_periods WHERE supplier_id = {$this->supplierId} AND starts_on = '" . self::YEAR . "-01-01'")->fetchColumn();
    }

    /** Zaúčtovaný zápis uzávěrky s daným klíčem (obsah řádků stav neovlivňuje). */
    private function closingEntry(string $sourceType, int $sourceId, string $documentNo): void
    {
        $this->posting->postDocument($this->supplierId, $sourceType, $sourceId, [
            ['account_code' => '381', 'side' => 'debit', 'amount' => 1.0],
            ['account_code' => '518', 'side' => 'credit', 'amount' => 1.0],
        ], ['entry_date' => self::YEAR . '-12-31', 'document_no' => $documentNo, 'posted' => true]);
    }

    private function otherItemWithAccrual(string $side, string $documentNo, string $account, string $counter): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO other_items (supplier_id, side, title, issued_on, accounting_on, due_on, accrual_from, accrual_to, currency, amount, amount_czk,
                account_code, counter_account_code, status, document_no, posted_at)
             VALUES (?, ?, 'Nájem syntetický', ?, ?, ?, ?, ?, 'CZK', 1200, 1200, ?, ?, 'posted', ?, ?)"
        )->execute([$this->supplierId, $side, self::YEAR . '-12-01', self::YEAR . '-12-01', self::YEAR . '-12-31',
            (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31', $account, $counter, $documentNo, self::YEAR . '-12-01 10:00:00']);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Období rozlišení na prvním řádku faktury; vrací id řádku. */
    private function accrualOnItem(int $purchaseInvoiceId, string $from, string $to): int
    {
        $pdo = $this->db->pdo();
        $itemId = (int) $pdo->query("SELECT id FROM purchase_invoice_items WHERE purchase_invoice_id = {$purchaseInvoiceId} ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare('UPDATE purchase_invoice_items SET accrual_from = ?, accrual_to = ? WHERE id = ?')->execute([$from, $to, $itemId]);
        return $itemId;
    }

    private function callAction(string $source, int $id, ?int $supplierId = null, ?EffectiveRole $role = null): \Psr\Http\Message\ResponseInterface
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/accounting/journal/for-document/' . $source . '/' . $id . '/accounting-document.pdf')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId ?? $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
        if ($role !== null) {
            $req = $req->withAttribute('auth.effective_role', $role);
        }
        $resp = ($this->action)($req, new Psr7Response(), ['source' => $source, 'id' => (string) $id]);
        $resp->getBody()->rewind();
        return $resp;
    }

    /**
     * Zaúčtuje zápis a volitelně dá jednomu řádku dimenzi Středisko UD.
     *
     * @param list<array<string,mixed>> $lines
     */
    private function post(string $sourceType, ?int $sourceId, array $lines, ?int $dimensionOnLine, string $documentNo): int
    {
        $entryId = $this->posting->postDocument($this->supplierId, $sourceType, $sourceId, $lines, [
            'entry_date' => self::YEAR . '-06-15', 'document_no' => $documentNo, 'posted' => true,
        ]);
        if ($dimensionOnLine !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? ORDER BY line_no, id');
            $stmt->execute([$this->supplierId, $entryId]);
            $lineId = (int) $stmt->fetchAll(\PDO::FETCH_COLUMN)[$dimensionOnLine];
            $this->dimensions->replaceLineDimensions($this->supplierId, $lineId, [$this->centreTypeId => $this->centreValueId]);
        }
        return $entryId;
    }

    private function client(string $name, ?string $ic): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, ic, dic, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, ?, NULL, "test@example.com", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $name, $this->czId, $ic, $this->currencyId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function purchaseInvoice(int $vendor, string $varsymbol, string $vendorNumber, float $base, float $vat, float $settledOutside = 0.0,
        ?int $currencyId = null, float $rate = 1.0, string $kind = 'invoice'): int
    {
        $issue = self::YEAR . '-06-15';
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, varsymbol, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, settled_outside_amount, status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, "{}", ?, "full", ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, "booked", "40", ?)'
        )->execute([$this->supplierId, $vendor, $varsymbol, $vendorNumber, $kind, $issue, $issue, self::YEAR . '-06-29', $issue,
            $currencyId ?? $this->currencyId, $rate, $base, $vat, $base + $vat, $settledOutside, $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $rate = (int) $pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Materiál na tábor", 1, "ks", ?, ?, 21, ?, ?, ?, 0)'
        )->execute([$id, $base, $rate, $base, $vat, $base + $vat]);
        return $id;
    }

    /** @return array<string,int> typ => id, po jednom dokladu každého typu */
    private function oneOfEach(): array
    {
        $pdo = $this->db->pdo();
        $ids = ['purchase_invoice' => $this->purchaseInvoice($this->client('Dodavatel Syntetický s.r.o.', null), 'PF-UD-E', 'DOD-E', 100.00, 0.00)];
        $entry = $this->post('manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 10.0],
            ['account_code' => '379', 'side' => 'credit', 'amount' => 10.0],
        ], dimensionOnLine: null, documentNo: 'ID-UD-E');
        $pdo->prepare("INSERT INTO internal_documents (supplier_id, document_no, title, kind, document_date, entry_date, amount, status, journal_entry_id, created_by)
                       VALUES (?, 'ID-UD-E', 'Syntetický', 'other', ?, ?, 10, 'posted', ?, ?)")
            ->execute([$this->supplierId, self::YEAR . '-03-01', self::YEAR . '-03-01', $entry, $this->userId]);
        $ids['internal_document'] = (int) $pdo->lastInsertId();
        $ids['cash_document'] = $this->cashDoc($this->register(), 'out', 10.00, 'VPD-UD-E');
        $pdo->prepare(
            "INSERT INTO other_items (supplier_id, side, title, issued_on, accounting_on, due_on, currency, amount, amount_czk,
                account_code, counter_account_code, status, document_no, posted_at)
             VALUES (?, 'payable', 'Syntetický', ?, ?, ?, 'CZK', 10, 10, '379', '518', 'posted', 'OZ-UD-E', ?)"
        )->execute([$this->supplierId, self::YEAR . '-05-01', self::YEAR . '-05-01', self::YEAR . '-05-31', self::YEAR . '-05-01 10:00:00']);
        $ids['other_item'] = (int) $pdo->lastInsertId();
        return $ids;
    }

    private function register(): int
    {
        $this->db->pdo()->prepare("INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default, is_active)
                                   VALUES (?, 'Pokladna UD', 'CZK', '211', 0, 1)")->execute([$this->supplierId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function cashDoc(int $register, string $type, float $amount, string $number, ?int $purchaseInvoiceId = null): int
    {
        $this->db->pdo()->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, tax_date,
                               description, doc_number, total_amount, purchase_invoice_id, status, created_by)
                           VALUES (?, ?, ?, ?, ?, ?, 'Syntetický', ?, ?, ?, 'posted', ?)")
            ->execute([$this->supplierId, $register, $type, $purchaseInvoiceId !== null ? 'purchase_payment' : 'purchase',
                self::YEAR . '-06-18', self::YEAR . '-06-18', $number, $amount, $purchaseInvoiceId, $this->userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     * @return list<array{string, ?string, float}>
     */
    private function paymentTriples(array $data): array
    {
        return array_map(static fn (array $p): array => [$p['channel'], $p['reference'], $p['amount']], $data['payments']['rows']);
    }
}
