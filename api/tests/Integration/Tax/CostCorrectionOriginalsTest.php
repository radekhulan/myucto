<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\PostingService;
use PHPUnit\Framework\TestCase;

/** Původní náklad k opravě podle storna zápisu, storna dvojice a přijatého dobropisu. */
final class CostCorrectionOriginalsTest extends TestCase
{
    private Connection $db;
    private PostingService $posting;
    private int $supplierId;
    /** @var array<int,int> */
    private array $periodIds = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('Test vyžaduje lokální testovací databázi.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->posting = $container->get(PostingService::class);
        $pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $pdo->beginTransaction();
        $this->supplierId = $this->supplier($container);
        foreach ([2091, 2092] as $year) {
            $this->periodIds[$year] = $container->get(AccountingPeriodRepository::class)->create($this->supplierId, $year, "$year-01-01", "$year-12-31");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
    }

    /** Storno v dalším roce ukáže přesný řádek, i když má zápis víc nákladů na stejném účtu. */
    public function testReversalPointsToExactLineOfEarlierYear(): void
    {
        $entry = $this->entry(2091, 'manual', null, [['518', 'debit', 100], ['518', 'debit', 250], ['501', 'debit', 100], ['321', 'credit', 450]]);
        $reversal = $this->posting->reverse($this->supplierId, $entry, ['entry_date' => '2092-06-01']);
        $corrections = $this->costLines($reversal);
        $found = $this->find(array_keys($corrections));
        self::assertCount(3, $found);
        $originals = $this->costLines($entry);
        foreach ($corrections as $id => [$account, $cents]) {
            self::assertSame(CostCorrections::REVERSAL, $found[$id]['basis']);
            self::assertCount(1, $found[$id]['lines']);
            $line = $found[$id]['lines'][0];
            self::assertSame([$account, -$cents], $originals[$line['line_id']]);
            self::assertSame([$entry, $this->periodIds[2091], '2091-06-01', $account, -$cents],
                [$line['entry_id'], $line['period_id'], $line['entry_date'], $line['account_code'], $line['amount_cents']]);
        }
    }

    /** Dvě stejné částky na stejném účtu nejde rozlišit: vrátí se obě. */
    public function testEqualLinesStayAmbiguous(): void
    {
        $entry = $this->entry(2091, 'manual', null, [['518', 'debit', 100], ['518', 'debit', 100], ['321', 'credit', 200]]);
        $reversal = $this->posting->reverse($this->supplierId, $entry, ['entry_date' => '2092-06-01']);
        foreach ($this->find(array_keys($this->costLines($reversal))) as $found) {
            self::assertSame(array_keys($this->costLines($entry)), array_column($found['lines'], 'line_id'));
        }
    }

    /** U storna dvojice je původem jen řádek stornované dvojice, ne stejná částka v jiné. */
    public function testPairReversalPointsToItsPair(): void
    {
        $entry = $this->entry(2091, 'manual', null, [['518', 'debit', 100, 1], ['321', 'credit', 100, 1], ['518', 'debit', 100, 2], ['321', 'credit', 100, 2]]);
        $correction = $this->entry(2092, 'manual', null, [['321', 'debit', 100, 1], ['518', 'credit', 100, 1]]);
        $this->db->pdo()->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 2, ?, 1)')
            ->execute([$this->supplierId, $entry, $correction]);
        $id = array_key_first($this->costLines($correction));
        self::assertSame([array_keys($this->costLines($entry))[1]], array_column($this->find([$id])[$id]['lines'], 'line_id'));
    }

    /** Dobropis určuje doklad: vrátí se všechny jeho nákladové řádky, rozvahové ne. */
    public function testCreditNotePointsToCostLinesOfParentDocument(): void
    {
        $invoice = $this->purchase('invoice');
        $entry = $this->entry(2091, 'purchase_invoice', $invoice, [['518', 'debit', 100], ['501', 'debit', 300], ['321', 'credit', 400]]);
        $note = $this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 50], ['518', 'credit', 50]]);
        $id = array_key_first($this->costLines($note));
        $found = $this->find([$id])[$id];
        self::assertSame(CostCorrections::CREDIT_NOTE, $found['basis']);
        self::assertSame(array_keys($this->costLines($entry)), array_column($found['lines'], 'line_id'));
        self::assertSame([$this->periodIds[2091]], array_values(array_unique(array_column($found['lines'], 'period_id'))));
    }

    /** Stornované a ve stejném roce obnovené zaúčtování faktury platí dál; obnovené až v dalším roce původ neprokazuje. */
    public function testRestoredInvoiceIsOriginalOnlyWithinItsYear(): void
    {
        foreach ([2091 => true, 2092 => false] as $restored => $known) {
            $invoice = $this->purchase('invoice');
            $cost = [['518', 'debit', 100], ['321', 'credit', 100]];
            $entry = $this->entry(2091, 'purchase_invoice', $invoice, $cost);
            $reversal = $this->entry(2091, 'manual', null, [['321', 'debit', 100], ['518', 'credit', 100]]);
            $this->link($entry, $reversal);
            $this->link($reversal, $this->entry($restored, 'manual', null, $cost));
            $note = array_key_first($this->costLines($this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 30], ['518', 'credit', 30]])));
            self::assertSame($known ? array_keys($this->costLines($entry)) : [], array_column($this->find([$note])[$note]['lines'] ?? [], 'line_id'), "Obnoveno v roce $restored");
        }
    }

    /** Dobropis k znovu zaúčtované faktuře se počítá k novému zaúčtování, storno původního zápisu nezvyšuje. */
    public function testCreditNoteBelongsToRepostedInvoice(): void
    {
        $invoice = $this->purchase('invoice');
        $cost = [['518', 'debit', 100], ['321', 'credit', 100]];
        $entry = $this->entry(2091, 'purchase_invoice', $invoice, $cost);
        $reversal = $this->entry(2092, 'manual', null, [['321', 'debit', 100], ['518', 'credit', 100]]);
        $this->link($entry, $reversal);
        $again = $this->entry(2092, 'purchase_invoice', $invoice, $cost);
        $note = $this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 30], ['518', 'credit', 30]]);
        [$reversed, $credited] = [array_key_first($this->costLines($reversal)), array_key_first($this->costLines($note))];
        $found = $this->find([$reversed, $credited]);
        self::assertSame([[$entry], 10000, 10000], [array_column($found[$reversed]['lines'], 'entry_id'), $found[$reversed]['total_cents'], $found[$reversed]['corrected_cents']]);
        self::assertSame([[$again], 10000, 3000], [array_column($found[$credited]['lines'], 'entry_id'), $found[$credited]['total_cents'], $found[$credited]['corrected_cents']]);
    }

    /** Zápis dobropisu odpojený od dokladu při opravě v uzavřeném období k faktuře patří dál. */
    public function testDetachedCreditNoteKeepsItsInvoice(): void
    {
        $invoice = $this->purchase('invoice');
        $entry = $this->entry(2091, 'purchase_invoice', $invoice, [['518', 'debit', 100], ['321', 'credit', 100]]);
        $note = $this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 30], ['518', 'credit', 30]]);
        $this->db->pdo()->prepare('UPDATE journal_entries SET source_id = NULL WHERE id = ?')->execute([$note]);
        $id = array_key_first($this->costLines($note));
        self::assertSame(array_keys($this->costLines($entry)), array_column($this->find([$id])[$id]['lines'] ?? [], 'line_id'));
    }

    /** Dobropis platí, dokud ho do konce období nic nezrušilo; zrušení až v dalším roce nevadí, obnovení zrušeného ano. */
    public function testCreditNoteStandsUntilCancelled(): void
    {
        $this->periodIds[2093] = (new AccountingPeriodRepository($this->db))->create($this->supplierId, 2093, '2093-01-01', '2093-12-31');
        $invoice = $this->purchase('invoice');
        $this->entry(2091, 'purchase_invoice', $invoice, [['518', 'debit', 100], ['321', 'credit', 100]]);
        $lines = [];
        foreach ([2092, 2093, null] as $cancelled) {
            $note = $this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 20], ['518', 'credit', 20]]);
            if ($cancelled !== null) $this->link($note, $this->entry($cancelled, 'manual', null, [['518', 'debit', 20], ['321', 'credit', 20]]));
            $lines[] = array_key_first($this->costLines($note));
        }
        $note = $this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 20], ['518', 'credit', 20]]);
        $this->link($note, $cancel = $this->entry(2092, 'manual', null, [['518', 'debit', 20], ['321', 'credit', 20]]));
        $this->link($cancel, $this->entry(2092, 'manual', null, [['321', 'debit', 20], ['518', 'credit', 20]]));
        $lines[] = array_key_first($this->costLines($note));
        $found = $this->find($lines);
        self::assertSame([false, true, true, false], array_map(static fn (int $line): bool => $found[$line]['standing'], $lines));
        self::assertSame(4000, $found[$lines[1]]['corrected_cents']);
    }

    private function link(int $entry, int $reversal): void
    {
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$reversal, $entry]);
    }

    /** Bez vazby, u cizí firmy a u dokladu, který dobropisem není, se nic nevrací. */
    public function testNothingIsGuessed(): void
    {
        $invoice = $this->purchase('invoice');
        $this->entry(2091, 'purchase_invoice', $invoice, [['518', 'debit', 100], ['321', 'credit', 100]]);
        $manual = array_key_first($this->costLines($this->entry(2092, 'manual', null, [['321', 'debit', 100], ['518', 'credit', 100]])));
        $settled = array_key_first($this->costLines($this->entry(2092, 'purchase_invoice', $this->purchase('tax_document', $invoice), [['321', 'debit', 10], ['518', 'credit', 10]])));
        $loose = array_key_first($this->costLines($this->entry(2092, 'purchase_invoice', $this->purchase('credit_note'), [['321', 'debit', 20], ['518', 'credit', 20]])));
        $note = array_key_first($this->costLines($this->entry(2092, 'purchase_invoice', $this->purchase('credit_note', $invoice), [['321', 'debit', 30], ['518', 'credit', 30]])));
        self::assertSame([$note], array_keys($this->find([$manual, $settled, $loose, $note])));
        self::assertSame([], $this->find([$note], $this->supplierId + 1));
        self::assertSame([], $this->find([]));
    }

    /** #403: skupiny pro Granty nesou doklad, původní zápis, opravy obou období, strop a jen použitelné řádky. */
    public function testCostGroupsDescribeWholeDocumentWithCorrections(): void
    {
        $invoice = $this->purchase('invoice');
        $old = $this->entry(2092, 'purchase_invoice', $invoice, [['518', 'debit', 100], ['321', 'credit', 100]]);
        $reversal = $this->posting->reverse($this->supplierId, $old, ['entry_date' => '2092-07-01']);
        $new = $this->entry(2092, 'purchase_invoice', $invoice, [['518', 'debit', 90], ['321', 'credit', 90]]);
        $noteId = $this->purchase('credit_note', $invoice);
        $note = $this->entry(2092, 'purchase_invoice', $noteId, [['321', 'debit', 20], ['518', 'credit', 20]]);
        $manual = $this->entry(2091, 'manual', null, [['501', 'debit', 50], ['321', 'credit', 50]]);
        $late = $this->posting->reverse($this->supplierId, $manual, ['entry_date' => '2092-02-01']);
        $loose = $this->entry(2092, 'manual', null, [['321', 'debit', 7], ['518', 'credit', 7]]);

        $ids = array_map(fn (int $entry): int => (int) array_key_first($this->costLines($entry)), [$new, $late, $loose]);
        $groups = iterator_to_array(CostCorrections::forLines($this->db, $this->supplierId, $ids, ['id' => $this->periodIds[2092], 'ends_on' => '2092-12-31'], false)->costGroups());
        $short = static fn (array $group): array => array_map(static fn (array $l): array => [$l['entry_id'], $l['cents'], $l['corrects'], $l['note'], $l['root_date'], $l['usable']], $group['lines']);
        self::assertEqualsCanonicalizing(["purchase:$invoice", "entry:$manual", "entry:$loose"], array_keys($groups));

        $purchase = $groups["purchase:$invoice"];
        self::assertSame([['type' => 'purchase_invoice', 'id' => $invoice], true, 7000], [$purchase['owner'], $purchase['linked'], $purchase['cap_cents']]);
        self::assertEqualsCanonicalizing([[$old, 10000, null, null, '2092-06-01', false], [$reversal, -10000, $old, null, '2092-06-01', false],
            [$new, 9000, null, null, '2092-06-01', true], [$note, -2000, null, $noteId, '2092-06-01', false]], $short($purchase));
        self::assertSame([null, $manual, true, 0], [$groups["entry:$manual"]['owner'], $groups["entry:$manual"]['root'], $groups["entry:$manual"]['linked'], $groups["entry:$manual"]['cap_cents']]);
        self::assertSame([[$manual, 5000, null, null, '2091-06-01', false], [$late, -5000, $manual, null, '2091-06-01', false]], $short($groups["entry:$manual"]));
        self::assertSame([false, 0, -700], [$groups["entry:$loose"]['linked'], $groups["entry:$loose"]['cap_cents'], $groups["entry:$loose"]['lines'][0]['cents']]);
    }

    private function find(array $ids, ?int $supplier = null): array
    {
        $corrections = CostCorrections::forLines($this->db, $supplier ?? $this->supplierId, $ids, ['id' => $this->periodIds[2092], 'ends_on' => '2092-12-31'], false);
        $out = [];
        foreach ($ids as $id) {
            $original = $corrections->original($id);
            if ($original !== null) $out[$id] = $original;
        }

        return $out;
    }

    /** @return array<int, array{string,int}> řádek => [účet, haléře na straně MD] */
    private function costLines(int $entry): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT l.id, a.account_code, IF(l.side='debit',l.signed_amount,-l.signed_amount) * 100 AS cents
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code LIKE '5%' ORDER BY l.id");
        $stmt->execute([$this->supplierId, $entry]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) $out[(int) $row['id']] = [(string) $row['account_code'], (int) $row['cents']];

        return $out;
    }

    /** @param list<array{0:string,1:string,2:int,3?:int}> $lines účet, strana, koruny, dvojice */
    private function entry(int $year, string $type, ?int $source, array $lines): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO journal_entries (supplier_id, period_id, entry_date, source_type, source_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->supplierId, $this->periodIds[$year], "$year-06-01", $type, $source]);
        $entry = (int) $pdo->lastInsertId();
        foreach ($lines as $no => $line) {
            $pdo->prepare('INSERT INTO journal_entry_lines (supplier_id, entry_id, line_no, account_id, side, amount, pair_no)
                SELECT ?, ?, ?, id, ?, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code LIKE ? ORDER BY account_code LIMIT 1')
                ->execute([$this->supplierId, $entry, $no + 1, $line[1], $line[2], $line[3] ?? null, $this->supplierId, $line[0] . '%']);
        }
        $pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);

        return $entry;
    }

    private function purchase(string $kind, ?int $parent = null): int
    {
        static $number = 0;
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
            SELECT id, 'Testovací dodavatel', 'Testovací 2', 'Vzorov', '10000', country_id, 'vendor-origin@example.com', default_currency_id FROM supplier WHERE id = ?")
            ->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, document_kind, parent_purchase_invoice_id, issue_date, tax_date, due_date, received_at, currency_id, vendor_snapshot, status, created_by)
            SELECT id, ?, ?, ?, ?, '2091-06-01', '2091-06-01', '2091-06-15', '2091-06-01', default_currency_id, '{}', 'received', (SELECT id FROM users ORDER BY id LIMIT 1) FROM supplier WHERE id = ?")
            ->execute([(int) $pdo->lastInsertId(), 'TEST-OPRAVA-' . ++$number, $kind, $parent, $this->supplierId]);

        return (int) $pdo->lastInsertId();
    }

    private function supplier(\Psr\Container\ContainerInterface $container): int
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, email, taxpayer_type, country_id, default_currency_id, default_vat_rate_id)
            SELECT 'Test původu opravy', 'Testovací 1', 'Vzorov', '10000', 'correction-origin@example.com', 'po',
                (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1)");
        $id = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($id);

        return $id;
    }
}
