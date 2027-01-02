<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Action\Nonprofit\FundingDocumentListAction;
use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\InternalDocumentRepository;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JournalDocumentShares;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentListService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Soupiska dokladů z průběžného čerpání (#356), scénáře B1–B9, B12 a B13. Potvrzený zdroj (B10)
 * testuje FundingNativeTest, soupisku z Deníku JournalDocumentListTest.
 */
#[Group('integration')]
final class FundingDocumentListTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const REMOVED = 'Řádek deníku byl po přiřazení odstraněn (přeúčtování nebo odúčtování)';

    private \DI\Container $c;
    private PDO $pdo;
    private FundingWorkService $work;
    private FundingDocumentListService $list;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $provider;
    private int $currency;
    private int $seed;
    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->c = Bootstrap::buildContainer();
        $this->pdo = $this->c->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $this->pdo->beginTransaction();
        $this->seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $this->work = $this->c->get(FundingWorkService::class);
        $this->list = $this->c->get(FundingDocumentListService::class);
        $this->company();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** B1: náklad rozdělený mezi dva zdroje je v každé soupisce jednou, vlastní částkou a s celým dokladem. */
    public function testCostSplitBetweenTwoSourcesGivesEachItsOwnAmount(): void
    {
        $invoice = $this->purchase('PF-1', 12000);
        [, [$cost]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 12000], ['321', 'credit', 12000]]);
        $a = $this->source('Synthetic grant A');
        $b = $this->source('Synthetic grant B');
        $this->allocate($a, [$cost => 700000]);
        $this->allocate($b, [$cost => 500000]);

        foreach ([[$a, 7000.0], [$b, 5000.0]] as [$source, $amount]) {
            $data = $this->build($source);
            self::assertSame([['PF-1', 'DOD-PF-1', 12000.0, $amount, 0.0, []]], array_map(
                static fn(array $d): array => [$d['our_no'], $d['counterparty_no'], $d['document_total'], $d['amount'], $d['review_amount'], $d['checks']], $data['documents']));
        }
    }

    /** B2: řádky jedné faktury jsou jeden doklad. */
    public function testLinesOfOneInvoiceAreOneDocument(): void
    {
        $invoice = $this->purchase('PF-2', 1500);
        [$entry, [$first, $second]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 1000], ['501', 'debit', 500], ['321', 'credit', 1500]]);
        $source = $this->source();
        $this->allocate($source, [$first => 100000, $second => 20000]);

        $documents = $this->build($source)['documents'];
        self::assertCount(1, $documents);
        self::assertSame([1200.0, '501, 518', [$entry]], [$documents[0]['amount'], $documents[0]['accounts'], $documents[0]['entry_ids']]);
    }

    /** B3 a B8: storno zůstane vidět s důvodem, sčítá se zvlášť a součty sedí se souhrnem zdroje. */
    public function testReversedCostIsShownAndSummedSeparately(): void
    {
        $kept = $this->purchase('PF-3', 800);
        $reversed = $this->purchase('PF-4', 300);
        [, [$keptLine]] = $this->post(['purchase_invoice', $kept], [['518', 'debit', 800], ['321', 'credit', 800]]);
        [$entry, [$line]] = $this->post(['purchase_invoice', $reversed], [['518', 'debit', 300], ['321', 'credit', 300]]);
        $source = $this->source();
        $this->allocate($source, [$keptLine => 80000, $line => 30000]);
        $this->c->get(PostingService::class)->reverse($this->supplier, $entry, ['entry_date' => '2026-06-30', 'user_id' => $this->actor, 'posted_by' => $this->actor]);

        $data = $this->build($source);
        $rows = array_column($data['documents'], null, 'our_no');
        self::assertSame([800.0, 0.0, []], [$rows['PF-3']['amount'], $rows['PF-3']['review_amount'], $rows['PF-3']['checks']]);
        self::assertSame([0.0, 300.0, ['Zápis je stornovaný']], [$rows['PF-4']['amount'], $rows['PF-4']['review_amount'], $rows['PF-4']['checks']]);
        self::assertSame(['amount' => 800.0, 'review' => 300.0, 'count' => 2, 'to_check' => 1], $data['totals']);
    }

    /** B4: po smazání řádku zůstane doklad v soupisce s číslem faktury, i když zápis zmizel nebo ho nahradil jiný. */
    public function testRemovedLineKeepsItsDocument(): void
    {
        $invoice = $this->purchase('PF-5', 400);
        $lines = [['518', 'debit', 400], ['321', 'credit', 400]];
        [$entry, [$line]] = $this->post(['purchase_invoice', $invoice], $lines);
        $source = $this->source();
        $this->allocate($source, [$line => 40000]);

        $check = function (array $entryIds, string $label) use ($source, $invoice): void {
            $documents = $this->build($source)['documents'];
            self::assertCount(1, $documents, $label);
            $d = $documents[0];
            self::assertSame(['purchase_invoice', $invoice, 'PF-5', 'Synthetic vendor', 400.0, 0.0, 400.0, [self::REMOVED], $entryIds, '518'],
                [$d['doc_kind'], $d['doc_id'], $d['our_no'], $d['partner_name'], $d['document_total'], $d['amount'], $d['review_amount'], $d['checks'], $d['entry_ids'], $d['accounts']], $label);
        };
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
        $this->lines($entry, $lines);
        $check([$entry], 'Přeúčtovaný týž zápis.');

        $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$entry]);
        $check([], 'Odúčtovaný doklad.');

        [$new, [$newLine]] = $this->post(['purchase_invoice', $invoice], $lines);
        $check([], 'Nový zápis téhož dokladu, vazba ještě není navázaná.');

        $allocation = $this->work->detail($this->supplier, $this->period, $source)['allocations'][0];
        $this->work->relinkAllocation($this->supplier, $this->period, $allocation['id'], $newLine, 40000, $allocation['row_version'], $this->actor);
        $documents = $this->build($source)['documents'];
        self::assertSame([[400.0, 0.0, [], [$new]]], array_map(static fn(array $d): array => [$d['amount'], $d['review_amount'], $d['checks'], $d['entry_ids']], $documents));
    }

    /** Ruční zápis bez dokladu po smazání nesmí zmizet ani se spojit s jiným smazaným zápisem. */
    public function testRemovedManualEntriesStaySeparate(): void
    {
        $links = [];
        foreach ([10000, 20000] as $cents) {
            [$entry, [$line]] = $this->post(['manual', null], [['518', 'debit', $cents / 100], ['221', 'credit', $cents / 100]]);
            $links[$line] = $cents;
            $entries[] = $entry;
            $numbers[] = $this->pdo->query('SELECT document_no FROM journal_entries WHERE id = ' . $entry)->fetchColumn();
        }
        $source = $this->source();
        $this->allocate($source, $links);
        $this->pdo->exec('DELETE FROM journal_entries WHERE id IN (' . implode(',', $entries) . ')');
        $documents = $this->build($source)['documents'];
        self::assertSame([100.0, 200.0], array_column($documents, 'review_amount'));
        self::assertSame($numbers, array_column($documents, 'entry_labels'), 'Číslo smazaného zápisu zůstává.');
        self::assertSame([self::REMOVED, 'Doklad smazaného zápisu evidence zdroje nenese'], $documents[0]['checks']);
    }

    /** B4: interní doklad a faktura účtovaná skupinou ztrácejí vazbu se zápisem, soupiska je pozná z historie přiřazení. */
    public function testRemovedEntryOfInternalAndGroupedDocumentKeepsTheDocument(): void
    {
        [$internal, [$first]] = $this->post(['manual', null], [['518', 'debit', 250], ['221', 'credit', 250]]);
        $document = $this->internal($internal, 'ID-2', 250);
        $invoice = $this->purchase('PF-20', 300);
        [$grouped, [$second]] = $this->post(['purchase_invoice', null], [['518', 'debit', 300], ['321', 'credit', 300]]);
        $this->c->get(DocumentPostingGroup::class)->attach($this->supplier, 'purchase_invoice', $invoice, [$grouped]);
        $source = $this->source();
        $this->allocate($source, [$first => 25000, $second => 30000]);
        $before = array_map(static fn(array $d): array => [$d['doc_kind'], $d['doc_id'], $d['our_no'], $d['document_total'], $d['partner_name']], $this->build($source)['documents']);
        self::assertEqualsCanonicalizing([['internal_document', $document, 'ID-2', 250.0, 'Synthetic partner'], ['purchase_invoice', $invoice, 'PF-20', 300.0, 'Synthetic vendor']], $before);

        $this->c->get(InternalDocumentRepository::class)->setUnposted($this->supplier, $document, $this->actor);
        $this->pdo->exec("DELETE FROM journal_entries WHERE id IN ($internal, $grouped)");
        $after = $this->build($source)['documents'];
        self::assertEqualsCanonicalizing($before, array_map(static fn(array $d): array => [$d['doc_kind'], $d['doc_id'], $d['our_no'], $d['document_total'], $d['partner_name']], $after));
        self::assertSame([[self::REMOVED], [self::REMOVED]], array_column($after, 'checks'));
        self::assertEqualsCanonicalizing([250.0, 300.0], array_column($after, 'review_amount'));
    }

    /** Starší vazba bez dokladu v historii a novější s dokladem: smazaný zápis je dál jeden doklad. */
    public function testOneSnapshotWithDocumentIsEnoughForTheWholeEntry(): void
    {
        foreach ([[0, 1], [1, 0]] as [$old, $new]) {
            [$entry, $lines] = $this->post(['manual', null], [['518', 'debit', 250], ['501', 'debit', 150], ['221', 'credit', 400]]);
            $document = $this->internal($entry, "ID-3$old", 400);
            $source = $this->source();
            $this->allocate($source, [$lines[0] => 25000, $lines[1] => 15000]);
            $rows = $this->pdo->query("SELECT allocation_id, after_json FROM nonprofit_funding_work_history WHERE source_id = $source AND action = 'allocation_created' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            $after = json_decode($rows[$old]['after_json'], true);
            unset($after['document']);
            $this->pdo->prepare("INSERT INTO nonprofit_funding_work_history (supplier_id, source_id, allocation_id, action, after_json, created_by) VALUES (?, ?, ?, 'allocation_relinked', ?, ?)")
                ->execute([$this->supplier, $source, $rows[$old]['allocation_id'], json_encode($after), $this->actor]);
            $this->c->get(InternalDocumentRepository::class)->setUnposted($this->supplier, $document, $this->actor);
            $this->pdo->exec("DELETE FROM journal_entries WHERE id = $entry");
            self::assertSame([['internal_document', $document, "ID-3$old", 'Synthetic partner', 400.0, 400.0]], array_map(
                static fn(array $d): array => [$d['doc_kind'], $d['doc_id'], $d['our_no'], $d['partner_name'], $d['document_total'], $d['review_amount']], $this->build($source)['documents']), "Bez dokladu je vazba $old.");
        }
    }

    /** Uložený doklad má přednost i před vlastním zdrojem zápisu: smazaný zápočet sám fakturu nedohledá. */
    public function testStoredDocumentWinsOverTheSourceOfARemovedSettlement(): void
    {
        $invoice = $this->purchase('PF-25', 400);
        [$entry, $lines] = $this->post(['settlement', 987654321], [['518', 'debit', 250], ['501', 'debit', 150], ['321', 'credit', 400]]);
        $source = $this->source();
        $this->allocate($source, [$lines[0] => 25000, $lines[1] => 15000]);
        $rows = $this->pdo->query("SELECT allocation_id, after_json FROM nonprofit_funding_work_history WHERE source_id = $source AND action = 'allocation_created' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $store = $this->pdo->prepare("INSERT INTO nonprofit_funding_work_history (supplier_id, source_id, allocation_id, action, after_json, created_by) VALUES (?, ?, ?, 'allocation_relinked', ?, ?)");
        foreach ([null, ['type' => 'purchase_invoice', 'id' => $invoice, 'document_symbol' => 'PF-25']] as $i => $document) {
            $store->execute([$this->supplier, $source, $rows[$i]['allocation_id'], json_encode(['document' => $document] + json_decode($rows[$i]['after_json'], true)), $this->actor]);
        }
        $this->pdo->exec("DELETE FROM journal_entries WHERE id = $entry");
        self::assertSame([['purchase_invoice', $invoice, 'PF-25', 400.0, 400.0]], array_map(
            static fn(array $d): array => [$d['doc_kind'], $d['doc_id'], $d['our_no'], $d['document_total'], $d['review_amount']], $this->build($source)['documents']));
    }

    /** Soupiska čte jen historii svého zdroje: starší vazba doklad nezná a řekne to, novější v jiném zdroji ho má. */
    public function testEachSourceUsesItsOwnHistory(): void
    {
        [$entry, $lines] = $this->post(['manual', null], [['518', 'debit', 250], ['501', 'debit', 150], ['221', 'credit', 400]]);
        $document = $this->internal($entry, 'ID-5', 400);
        [$old, $new] = [$this->source('Synthetic old'), $this->source('Synthetic new')];
        $this->allocate($old, [$lines[0] => 25000]);
        $this->allocate($new, [$lines[1] => 15000]);
        $row = $this->pdo->query("SELECT allocation_id, after_json FROM nonprofit_funding_work_history WHERE source_id = $old AND action = 'allocation_created'")->fetch(PDO::FETCH_ASSOC);
        $after = json_decode($row['after_json'], true);
        unset($after['document']);
        $this->pdo->prepare("INSERT INTO nonprofit_funding_work_history (supplier_id, source_id, allocation_id, action, after_json, created_by) VALUES (?, ?, ?, 'allocation_relinked', ?, ?)")
            ->execute([$this->supplier, $old, $row['allocation_id'], json_encode($after), $this->actor]);
        $this->c->get(InternalDocumentRepository::class)->setUnposted($this->supplier, $document, $this->actor);
        $this->pdo->exec("DELETE FROM journal_entries WHERE id = $entry");
        $d = $this->build($old)['documents'][0];
        self::assertSame(['entry', $after['document_no'], null, 250.0], [$d['doc_kind'], $d['our_no'], $d['document_total'], $d['review_amount']]);
        self::assertContains('Doklad smazaného zápisu evidence zdroje nenese', $d['checks']);
        $d = $this->build($new)['documents'][0];
        self::assertSame(['internal_document', 'ID-5', 400.0, 150.0], [$d['doc_kind'], $d['our_no'], $d['document_total'], $d['review_amount']]);
    }

    /** Typ, ID a číslo dokladu smazaného zápisu se nesmí poskládat z různých dílů. */
    public function testSharesOfOneEntryKeepOneOrigin(): void
    {
        $share = static fn(int $entry, ?string $type, ?int $id, ?string $number): array => ['entry_id' => $entry, 'account_id' => null, 'source_type' => $type, 'source_id' => $id, 'date' => null, 'amount_cents' => 1, 'review' => false, 'reason' => null, 'document_no' => $number];
        $rows = json_decode(JournalDocumentShares::of([$share(1, 'manual', null, 'Z-1'), $share(1, 'purchase_invoice', 50, 'PF-50'), $share(1, 'settlement', 70, 'Z-9'), $share(2, 'manual', null, 'Z-2')])->json(), true);
        self::assertSame([['purchase_invoice', 50, 'PF-50'], ['purchase_invoice', 50, 'PF-50'], ['purchase_invoice', 50, 'PF-50'], ['manual', null, 'Z-2']],
            array_map(static fn(array $r): array => [$r['type'], $r['source'] ?? null, $r['number']], $rows));
    }

    /** Navázat znovu ukládá doklad stejně jako přiřazení: poslední záznam ho nese i po odúčtování. */
    public function testRelinkStoresTheDocument(): void
    {
        $lines = [['518', 'debit', 250], ['221', 'credit', 250]];
        [$entry, [$line]] = $this->post(['manual', null], $lines);
        $document = $this->internal($entry, 'ID-4', 250);
        $source = $this->source();
        $this->allocate($source, [$line => 25000]);
        $this->pdo->exec("DELETE FROM journal_entry_lines WHERE entry_id = $entry");
        [$newLine] = $this->lines($entry, $lines);
        $allocation = $this->work->detail($this->supplier, $this->period, $source)['allocations'][0];
        $this->work->relinkAllocation($this->supplier, $this->period, $allocation['id'], $newLine, 25000, $allocation['row_version'], $this->actor);
        $after = json_decode((string) $this->pdo->query("SELECT after_json FROM nonprofit_funding_work_history WHERE source_id = $source AND action = 'allocation_relinked'")->fetchColumn(), true);
        self::assertSame(['line_id', 'entry_id', 'account_code', 'line_amount_cents', 'date', 'document_no', 'document', 'amount_cents'], array_keys($after));
        self::assertSame(['type' => 'internal_document', 'id' => $document, 'document_symbol' => 'ID-4'], $after['document']);

        $this->c->get(InternalDocumentRepository::class)->setUnposted($this->supplier, $document, $this->actor);
        $this->pdo->exec("DELETE FROM journal_entries WHERE id = $entry");
        self::assertSame([['internal_document', $document, 'ID-4', 'Synthetic partner', 250.0]], array_map(
            static fn(array $d): array => [$d['doc_kind'], $d['doc_id'], $d['our_no'], $d['partner_name'], $d['document_total']], $this->build($source)['documents']));
    }

    /** Doklad mezitím smazaný nebo ID jiné firmy: soupiska ukáže uložené číslo a nic nedohledá. */
    public function testSnapshotNeverReachesADeletedOrForeignDocument(): void
    {
        $invoice = $this->purchase('PF-22', 300);
        [$entry, [$line]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 300], ['321', 'credit', 300]]);
        $source = $this->source();
        $this->allocate($source, [$line => 30000]);
        $history = $this->pdo->query("SELECT allocation_id, after_json FROM nonprofit_funding_work_history WHERE action = 'allocation_created' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $after = json_decode($history['after_json'], true);
        self::assertSame(['type' => 'purchase_invoice', 'id' => $invoice, 'document_symbol' => 'PF-22'], $after['document']);
        self::assertSame(['line_id', 'entry_id', 'account_code', 'line_amount_cents', 'date', 'document_no', 'document', 'amount_cents', 'note'], array_keys($after), 'Dosavadní klíče zůstávají.');
        $this->pdo->exec("DELETE FROM journal_entries WHERE id = $entry");
        $this->pdo->exec("DELETE FROM purchase_invoices WHERE id = $invoice");
        $check = function (string $number, string $label) use ($source): void {
            $documents = $this->build($source)['documents'];
            self::assertSame([[$number, null, null, 300.0]], array_map(static fn(array $d): array => [$d['our_no'], $d['partner_name'], $d['document_total'], $d['review_amount']], $documents), $label);
        };
        $check('PF-22', 'Smazaný doklad.');

        [$owner, $period, $provider, $accounts] = [$this->supplier, $this->period, $this->provider, $this->accounts];
        $this->company();
        $foreign = $this->purchase('PF-FOREIGN', 999);
        $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, statement_date) VALUES (?, 'synthetic.gpc', ?, '1000000005', '2026-06-01')")->execute([$this->supplier, bin2hex(random_bytes(32))]);
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, counterparty_name) VALUES (?, '2026-06-01', 999, 'Foreign partner')")->execute([(int) $this->pdo->lastInsertId()]);
        $transaction = (int) $this->pdo->lastInsertId();
        [$this->supplier, $this->period, $this->provider, $this->accounts] = [$owner, $period, $provider, $accounts];
        // Historie je neměnná, platí poslední navázání.
        $store = $this->pdo->prepare("INSERT INTO nonprofit_funding_work_history (supplier_id, source_id, allocation_id, action, after_json, created_by) VALUES (?, ?, ?, 'allocation_relinked', ?, ?)");
        foreach (['purchase_invoice' => $foreign, 'bank' => $transaction] as $type => $id) {
            $store->execute([$this->supplier, $source, $history['allocation_id'], json_encode(['document' => ['type' => $type, 'id' => $id, 'document_symbol' => 'PF-22']] + $after), $this->actor]);
            $check('PF-22', 'Doklad jiné firmy: ' . $type);
        }
        // Záznam vzniklý dřív doklad nenese: zbývá číslo zápisu.
        unset($after['document']);
        $store->execute([$this->supplier, $source, $history['allocation_id'], json_encode($after), $this->actor]);
        $check($after['document_no'], 'Starší záznam historie.');
    }

    /** Náklad rozdělený společnou alokací patří původním fakturám, každé svou částkou z plánu alokace. */
    public function testJointAllocationShowsTheOriginalInvoices(): void
    {
        $db = $this->c->get(Connection::class);
        $catalog = $this->c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')->execute([$catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Synthetic activity']);
        $axes = ['activity_kind' => (int) $this->pdo->lastInsertId(), 'tax_regime' => $catalog['tax_regime']['values']['subject']];
        $lines = [];
        foreach (['PF-23' => 600, 'PF-24' => 400] as $number => $amount) {
            [, [$lines[]]] = $this->post(['purchase_invoice', $this->purchase($number, $amount)], [['518', 'debit', $amount], ['321', 'credit', $amount]]);
        }
        $key = (new JointAllocationKeyRepository($db))->create($this->supplier, 'SYN', 'Synthetic key', ['valid_from' => '2026-01-01', 'valid_to' => '2028-01-01', 'basis' => 'fixed', 'explanation' => 'Synthetic key', 'cells' => [
            ['activity' => $catalog['activity']['values']['main'], 'weight' => '3'] + $axes, ['activity' => $catalog['activity']['values']['economic'], 'weight' => '2'] + $axes]])['id'];
        $preview = (new JointAllocationPreviewService($db))->preview($this->supplier, $key, '2026-06-30', $lines);
        $batch = (new JointAllocationService($db, new JointAllocationJournalAdapter($this->c->get(JournalEntryRepository::class))))->apply($this->supplier, ['key_version_id' => $key, 'target_date' => '2026-06-30',
            'source_line_ids' => $lines, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'synthetic-joint', 'reason' => 'Synthetic allocation']);
        $q = $this->pdo->prepare("SELECT l.id, l.amount FROM journal_entry_lines l JOIN joint_allocation_batches b ON b.journal_entry_id = l.entry_id WHERE b.supplier_id = ? AND b.id = ? AND l.side = 'debit'");
        $q->execute([$this->supplier, $batch['id']]);
        $targets = array_map(static fn(string $amount): int => (int) round((float) $amount * 100), $q->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertSame(100000, array_sum($targets));
        $source = $this->source();
        $this->allocate($source, $targets);
        $data = $this->build($source);
        self::assertSame([['PF-23', 'DOD-PF-23', 'Synthetic vendor', 600.0, 600.0, []], ['PF-24', 'DOD-PF-24', 'Synthetic vendor', 400.0, 400.0, []]],
            array_map(static fn(array $d): array => [$d['our_no'], $d['counterparty_no'], $d['partner_name'], $d['amount'], $d['document_total'], $d['checks']], $data['documents']));
        self::assertSame(1000.0, $data['totals']['amount']);
        self::assertSame($data['documents'][0]['entry_ids'], $data['documents'][1]['entry_ids'], 'Zápis alokace patří oběma dokladům.');

        // Zrušená alokace: čerpání zůstává u faktury a řekne, že zrušení mezi vazbami není.
        (new JointAllocationService($db, new JointAllocationJournalAdapter($this->c->get(JournalEntryRepository::class))))->cancel($this->supplier,
            ['batch_id' => $batch['id'], 'target_date' => '2026-07-31', 'idempotency_key' => 'synthetic-cancel', 'reason' => 'Synthetic cancellation']);
        $data = $this->build($source);
        self::assertSame(['PF-23', 'PF-24'], array_column($data['documents'], 'our_no'));
        self::assertSame(1000.0, array_sum(array_map(static fn(array $d): float => $d['amount'] + $d['review_amount'], $data['documents'])));
        foreach ($data['documents'] as $document) self::assertContains('Doklad má storno nebo opravu, která není mezi vazbami zdroje', $document['checks']);
    }

    /** Vazba v pořádku a vazba ke kontrole téhož dokladu: jeden řádek, dvě částky. */
    public function testOneDocumentCanCarryBothAmounts(): void
    {
        $invoice = $this->purchase('PF-6', 900);
        [, [$first, $second]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 600], ['501', 'debit', 300], ['321', 'credit', 900]]);
        $source = $this->source();
        $this->allocate($source, [$first => 60000, $second => 30000]);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE id = ?')->execute([$second]);

        $documents = $this->build($source)['documents'];
        self::assertSame([[600.0, 300.0, [self::REMOVED]]], array_map(static fn(array $d): array => [$d['amount'], $d['review_amount'], $d['checks']], $documents));
    }

    /** B5: ruční zápis interního dokladu nese jeho číslo, partnera a částku. */
    public function testInternalDocumentIsIdentified(): void
    {
        [$entry, [$line]] = $this->post(['manual', null], [['518', 'debit', 250], ['221', 'credit', 250]]);
        $this->pdo->prepare("INSERT INTO internal_documents (supplier_id, title, document_date, entry_date, amount, status, origin, document_no, partner_name, journal_entry_id, posted_at)
            VALUES (?, 'Synthetic internal', '2026-06-01', '2026-06-01', 250, 'posted', 'draft', 'ID-1', 'Synthetic partner', ?, NOW())")->execute([$this->supplier, $entry]);
        $source = $this->source();
        $this->allocate($source, [$line => 25000]);
        $d = $this->build($source)['documents'][0];
        self::assertSame(['Interní doklad', 'ID-1', 'Synthetic partner', 250.0, 250.0], [$d['kind_label'], $d['our_no'], $d['partner_name'], $d['document_total'], $d['amount']]);
    }

    /** B9: nový dobropis, změněná částka a přečerpaný řádek mají důvod a jsou jen v součtu ke kontrole. */
    public function testChangedLinksCarryTheirReason(): void
    {
        $invoice = $this->purchase('PF-7', 1000);
        [, [$credited]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 1000], ['321', 'credit', 1000]]);
        [, [$changed]] = $this->post(['purchase_invoice', $this->purchase('PF-8', 500)], [['518', 'debit', 500], ['321', 'credit', 500]]);
        [, [$over]] = $this->post(['purchase_invoice', $this->purchase('PF-9', 600)], [['518', 'debit', 600], ['321', 'credit', 600]]);
        $source = $this->source();
        $this->allocate($source, [$credited => 100000, $changed => 50000, $over => 60000]);
        $note = $this->purchase('DB-1', -200, $invoice);
        $this->post(['purchase_invoice', $note], [['321', 'debit', 200], ['518', 'credit', 200]]);
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount = 450 WHERE id = ?')->execute([$changed]);
        $this->pdo->prepare('UPDATE nonprofit_funding_work_allocations SET amount_cents = 60001 WHERE linked_line_id = ?')->execute([$over]);

        $rows = array_column($this->build($source)['documents'], null, 'our_no');
        self::assertSame(['PF-7', 'PF-8', 'PF-9'], array_keys($rows));
        self::assertSame(['K faktuře byl zaúčtován dobropis'], $rows['PF-7']['checks']);
        self::assertSame(['Řádek deníku se změnil (částka, účet, datum nebo zápis)'], $rows['PF-8']['checks']);
        self::assertSame(['Zdroje dohromady nesou víc, než je částka řádku'], $rows['PF-9']['checks']);
        self::assertSame([0.0, 0.0, 0.0], array_column($rows, 'amount'));
    }

    /** Oprava dvojice mimo vazby zdroje: vazba je pro evidenci v pořádku, doklad ale nese upozornění. */
    public function testCorrectionOutsideTheLinksIsFlagged(): void
    {
        $invoice = $this->purchase('PF-10', 100);
        $lines = [['518', 'debit', 100], ['321', 'credit', 100]];
        [$entry, [$line]] = $this->post(['purchase_invoice', $invoice], $lines);
        $source = $this->source();
        $this->allocate($source, [$line => 10000]);
        [$storno] = $this->post(['purchase_invoice', null], [['321', 'debit', 100], ['518', 'credit', 100]]);
        [$again] = $this->post(['purchase_invoice', null], $lines);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$storno, $entry]);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$again, $storno]);
        $shares = JournalDocumentShares::of([['entry_id' => $entry, 'account_id' => $this->accounts['518'], 'source_type' => null, 'source_id' => null,
            'date' => '2026-06-01', 'amount_cents' => 10000, 'review' => false, 'reason' => null]]);
        $data = $this->c->get(JournalDocumentListService::class)->buildFromShares($this->supplier, $shares, [], []);
        self::assertSame([['Doklad má storno nebo opravu, která není mezi vazbami zdroje']], array_column($data['documents'], 'checks'));
        self::assertSame(['Zápis je stornovaný'], $this->build($source)['documents'][0]['checks'], 'Stornovaná vazba důvod neopakuje.');
    }

    /** Oprava jedné dvojice zápisu: vazba je v pořádku a zůstává v K doložení, doklad na opravu upozorní. */
    public function testPairCorrectionOutsideTheLinksIsFlagged(): void
    {
        $invoice = $this->purchase('PF-18', 100);
        [$entry, [$line]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 100], ['321', 'credit', 100]]);
        $source = $this->source();
        $this->allocate($source, [$line => 10000]);
        [$correction] = $this->post(['purchase_invoice', null], [['321', 'debit', 100], ['518', 'credit', 100]]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 1, ?, 1)')->execute([$this->supplier, $entry, $correction]);
        self::assertSame([[100.0, 0.0, ['Doklad má storno nebo opravu, která není mezi vazbami zdroje']]],
            array_map(static fn(array $d): array => [$d['amount'], $d['review_amount'], $d['checks']], $this->build($source)['documents']));
    }

    /** Doklad v cizí měně: celkem zůstává v měně dokladu, díl v Kč, částky se neporovnávají. */
    public function testForeignCurrencyDocumentKeepsItsCurrency(): void
    {
        $invoice = $this->purchase('PF-19', 100);
        $eur = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'EUR' ORDER BY id LIMIT 1")->fetchColumn();
        $this->pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = 25 WHERE id = ?')->execute([$eur, $invoice]);
        [, [$line]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 2500], ['321', 'credit', 2500]]);
        $source = $this->source();
        $this->allocate($source, [$line => 100000]);
        $d = $this->build($source)['documents'][0];
        self::assertSame([100.0, 'EUR', 1000.0], [$d['document_total'], $d['document_currency'], $d['amount']]);
        self::assertSame(['Doklad v cizí měně, celkem v EUR'], $d['checks']);
    }

    /** B12: DPH z přenesené povinnosti jen u celého nákladu zápisu, u dílu zdroje ji nelze určit. */
    public function testReverseChargeVatNeedsTheWholeCost(): void
    {
        $invoice = $this->purchase('PF-11', 1000);
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge = 1 WHERE id = ?')->execute([$invoice]);
        [, [$net, $vat]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 1000], ['518', 'debit', 210], ['343', 'credit', 210], ['321', 'credit', 1000]]);
        $whole = $this->source('Synthetic whole');
        $this->allocate($whole, [$net => 100000, $vat => 21000]);
        $d = $this->build($whole)['documents'][0];
        self::assertSame([1210.0, 210.0, false], [$d['amount'], $d['self_assessed_vat'], $d['vat_to_check']]);

        $allocation = $this->work->detail($this->supplier, $this->period, $whole)['allocations'][0];
        $this->work->updateAllocation($this->supplier, $this->period, $allocation['id'], 70000, null, $allocation['row_version'], $this->actor);
        $d = $this->build($whole)['documents'][0];
        self::assertSame([910.0, null, true], [$d['amount'], $d['self_assessed_vat'], $d['vat_to_check']]);

        // Vazba ke kontrole není v K doložení, daň z ní proto určit nejde, i když je přiřazený celý náklad.
        $partial = $this->source('Synthetic partial');
        $second = $this->purchase('PF-11B', 1000);
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge = 1 WHERE id = ?')->execute([$second]);
        [, [$net, $vat]] = $this->post(['purchase_invoice', $second], [['518', 'debit', 1000], ['518', 'debit', 210], ['343', 'credit', 210], ['321', 'credit', 1000]]);
        $this->allocate($partial, [$net => 100000, $vat => 21000]);
        $this->pdo->prepare('UPDATE nonprofit_funding_work_allocations SET line_amount_cents = 20000 WHERE linked_line_id = ?')->execute([$vat]);
        $d = $this->build($partial)['documents'][0];
        self::assertSame([1000.0, 210.0, null, true], [$d['amount'], $d['review_amount'], $d['self_assessed_vat'], $d['vat_to_check']]);
    }

    /** B6: zdroj cizí firmy ani jiného období se nevydá a cizí zápis v dílu neprozradí doklad. */
    public function testForeignSourceAndEntryStayOutside(): void
    {
        $invoice = $this->purchase('PF-12', 100);
        [$entry, [$line]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', 100], ['321', 'credit', 100]]);
        $source = $this->source();
        $this->allocate($source, [$line => 10000]);
        // Jiné období téže firmy.
        $next = $this->c->get(AccountingPeriodRepository::class)->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        try {
            $this->list->work($this->supplier, $next, $source);
            self::fail('Zdroj jiného období nesmí jít vydat.');
        } catch (FundingWorkException $e) {
            self::assertSame(['funding_work_not_found', 404], [$e->errorCode, $e->httpStatus]);
        }
        [$owner, $period, $account] = [$this->supplier, $this->period, $this->accounts['518']];
        $this->company();
        foreach ([$period, $this->period] as $target) {
            try {
                $this->list->work($this->supplier, $target, $source);
                self::fail('Cizí zdroj nesmí jít vydat.');
            } catch (FundingWorkException $e) {
                self::assertSame(404, $e->httpStatus);
            }
        }
        self::assertSame(404, $this->call($source)->getStatusCode());
        $share = ['entry_id' => $entry, 'account_id' => $account, 'source_type' => 'purchase_invoice', 'source_id' => $invoice, 'date' => '2026-06-01', 'amount_cents' => 10000, 'review' => false, 'reason' => null];
        $rows = $this->c->get(JournalEntryRepository::class)->documentSelectionFromShares($this->supplier, JournalDocumentShares::of([$share]), 10);
        self::assertSame([[null, null, null, null, []]], array_map(static fn(array $r): array => [$r['our_no'], $r['partner_name'], $r['document_total'], $r['accounts'], $r['entry_ids']], $rows));
        $this->supplier = $owner;
    }

    /** B7: prázdný a zrušený zdroj vydá sešit s hlavičkou a větou, ne chybu. */
    public function testEmptyAndCancelledSourceGiveAnEmptyWorkbook(): void
    {
        $source = $this->source();
        $sheet = $this->sheet($this->call($source));
        self::assertSame('Zdroj nemá přiřazený žádný doklad.', $sheet->getCell('A11')->getValue());
        self::assertSame('Počet dokladů: 0 · k ověření: 0', $sheet->getCell('A13')->getValue());
        $this->work->cancel($this->supplier, $this->period, $source, 1, 'Synthetic reason', $this->actor);
        self::assertStringContainsString('Stav: zdroj je zrušený', (string) $this->sheet($this->call($source))->getCell('A7')->getValue());
    }

    /** B8 a B13: sešit, hlavička zdroje, práva a auditní stopa. */
    public function testEndpointReturnsWorkbookWithSourceHeader(): void
    {
        [, [$ok]] = $this->post(['purchase_invoice', $this->purchase('PF-13', 700)], [['518', 'debit', 700], ['321', 'credit', 700]]);
        [$entry, [$gone]] = $this->post(['purchase_invoice', $this->purchase('PF-14', 50)], [['518', 'debit', 50], ['321', 'credit', 50]]);
        $source = $this->source('Synthetic city grant');
        $this->allocate($source, [$ok => 60000, $gone => 5000]);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$entry]);

        $response = $this->call($source);
        self::assertSame('attachment; filename="soupiska-dokladu-zdroj-' . $source . '.xlsx"', $response->getHeaderLine('Content-Disposition'));
        $sheet = $this->sheet($response);
        self::assertSame('Soupiska dokladů zdroje', $sheet->getCell('A1')->getValue());
        self::assertSame('Zdroj: Synthetic city grant (provozní dotace)', $sheet->getCell('A3')->getValue());
        self::assertSame('Poskytovatel: Synthetic provider · Smlouva nebo rozhodnutí: SYN-1', $sheet->getCell('A4')->getValue());
        self::assertSame('Účetní období: 01.01.2026 – 31.12.2026 · Způsobilé náklady: 01.02.2026 – 30.11.2026', $sheet->getCell('A5')->getValue());
        self::assertSame('Rozpočet: 20 000,00 Kč · Čerpání: 650,00 Kč · Zbývá: 19 350,00 Kč', $sheet->getCell('A6')->getValue());
        self::assertStringStartsWith('Druh podkladu: Pracovní evidence průběžného čerpání, nejde o potvrzené posouzení · Stav: některé vazby vyžadují kontrolu · Vytvořeno: ', (string) $sheet->getCell('A7')->getValue());
        self::assertStringEndsWith(' · Vytvořil: Synthetic accountant', (string) $sheet->getCell('A7')->getValue());
        self::assertSame(['K doložení (Kč)', 'Ke kontrole (Kč)', null], [$sheet->getCell('O10')->getValue(), $sheet->getCell('P10')->getValue(), $sheet->getCell('Q10')->getValue()]);
        self::assertSame(['PF-13', 600.0, 0.0], [$sheet->getCell('C11')->getValue(), (float) $sheet->getCell('O11')->getValue(), (float) $sheet->getCell('P11')->getValue()]);
        self::assertSame(['PF-14', 0.0, 50.0, self::REMOVED], [$sheet->getCell('C12')->getValue(), (float) $sheet->getCell('O12')->getValue(), (float) $sheet->getCell('P12')->getValue(), $sheet->getCell('K12')->getValue()]);
        self::assertSame([600.0, 50.0], [(float) $sheet->getCell('O14')->getValue(), (float) $sheet->getCell('P14')->getValue()]);
        $audit = $this->pdo->prepare("SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'report.accounting_export' ORDER BY id DESC LIMIT 1");
        $audit->execute([$this->supplier]);
        self::assertSame(['report' => 'nonprofit_funding_document_list', 'basis' => 'work', 'format' => 'xlsx'], json_decode((string) $audit->fetchColumn(), true));

        self::assertSame(403, $this->call($source, [])->getStatusCode());
        $map = new RoutePermissionMap();
        $journal = $map->match('GET', '/api/accounting/reports/journal/document-list');
        foreach (['/api/accounting/periods/1/funding-work/sources/1/document-list', '/api/accounting/nonprofit-funding/document-list'] as $path) {
            $rule = $map->match('GET', $path);
            self::assertSame([$journal?->key, AccessLevel::READ], [$rule?->key, $rule?->minimum], $path);
        }
    }

    /** Podklady balíčku se zapisují za základní sloupce, ne přes sloupec Ke kontrole (navazující balíček zdroje). */
    public function testPackageColumnsFollowTheReviewColumn(): void
    {
        [, [$line]] = $this->post(['purchase_invoice', $this->purchase('PF-15', 100)], [['518', 'debit', 100], ['321', 'credit', 100]]);
        $source = $this->source();
        $this->allocate($source, [$line => 10000]);
        $data = $this->build($source) + ['package' => ['rows' => [['folder' => 'PF-15/', 'status' => 'Synthetic status', 'payment' => 'Synthetic payment', 'evidence' => 'Synthetic evidence']]]];
        $sheet = $this->load($this->c->get(ReportXlsxExporter::class)->journalDocumentList($data)['bytes']);
        self::assertSame(['Ke kontrole (Kč)', 'Podklady v balíčku', 'Stav podkladu', 'Úhrada', 'Doložení úhrady'], $sheet->rangeToArray('P10:T10')[0]);
        self::assertSame(['PF-15/', 'Synthetic status', 'Synthetic payment', 'Synthetic evidence'], $sheet->rangeToArray('Q11:T11')[0]);
    }

    public function testTooManyDocumentsAreRejected(): void
    {
        $shares = [];
        foreach (['PF-16', 'PF-17'] as $number) {
            [$entry] = $this->post(['purchase_invoice', $this->purchase($number, 100)], [['518', 'debit', 100], ['321', 'credit', 100]]);
            $shares[] = ['entry_id' => $entry, 'account_id' => $this->accounts['518'], 'source_type' => null, 'source_id' => null, 'date' => '2026-06-01', 'amount_cents' => 10000, 'review' => false, 'reason' => null];
        }
        $service = $this->c->get(JournalDocumentListService::class);
        self::assertCount(2, $service->buildFromShares($this->supplier, JournalDocumentShares::of($shares), [], [], null, 2)['documents']);
        try {
            $service->buildFromShares($this->supplier, JournalDocumentShares::of($shares), [], [], null, 1);
            self::fail('Soupiska nad limit se nesmí zkrátit potichu.');
        } catch (ReportException $e) {
            self::assertSame(['too_many_rows', 422], [$e->errorCode, $e->httpStatus]);
            self::assertSame('The document list could not be created.', ErrorCatalog::lookup('Soupisku se nepodařilo vytvořit.', 'en'));
            self::assertSame('The source has too many documents for one list. Limit: 1', ErrorCatalog::lookup($e->getMessage(), 'en'));
        }
    }

    /** Nad limit vazeb se soupiska odmítne; výběr proto musí vrátit o jednu vazbu víc, než je limit. */
    public function testTooManyLinksAreRejected(): void
    {
        [, [$first, $second]] = $this->post(['purchase_invoice', $this->purchase('PF-21', 100)], [['518', 'debit', 60], ['501', 'debit', 40], ['321', 'credit', 100]]);
        $source = $this->source();
        $this->allocate($source, [$first => 6000, $second => 4000]);
        self::assertCount(2, $this->work->costLinks($this->supplier, $this->period, $source, 1)['links']);
        $build = new \ReflectionMethod(FundingDocumentListService::class, 'build');
        try {
            $build->invoke($this->list, $this->supplier, array_fill(0, FundingDocumentListService::MAX_LINKS + 1, []), [], null);
            self::fail('Soupiska nad limit vazeb se nesmí sestavit.');
        } catch (ReportException $e) {
            self::assertSame(['too_many_rows', 422, 'The source has too many assigned costs for one list. Limit: 20000'],
                [$e->errorCode, $e->httpStatus, ErrorCatalog::lookup($e->getMessage(), 'en')]);
        }
    }
    /** #403: přehled, detail i soupiska zdroje s vazbami na řádky dávají nad týmiž daty stejný výsledek jako před zavedením nákladů z dimenzí. */
    public function testSourceLinkedToLinesHasOneResultEverywhere(): void
    {
        [, [$kept]] = $this->post(['purchase_invoice', $this->purchase('PF-A', 800)], [['518', 'debit', 800], ['321', 'credit', 800]]);
        [$entry, [$reversed]] = $this->post(['purchase_invoice', $this->purchase('PF-B', 300)], [['501', 'debit', 300], ['321', 'credit', 300]]);
        [, [$credited]] = $this->post(['purchase_invoice', $invoice = $this->purchase('PF-C', 1000)], [['518', 'debit', 1000], ['321', 'credit', 1000]]);
        $a = $this->source('Synthetic A');
        $b = $this->source('Synthetic B');
        $this->allocate($a, [$kept => 50000, $reversed => 30000, $credited => 60000]);
        $this->allocate($b, [$kept => 30000]);
        $this->c->get(PostingService::class)->reverse($this->supplier, $entry, ['entry_date' => '2026-06-30', 'user_id' => $this->actor, 'posted_by' => $this->actor]);
        $this->post(['purchase_invoice', $this->purchase('PF-D', 200, $invoice)], [['321', 'debit', 200], ['518', 'credit', 200]]);

        $expected = [
            $a => ['budget_cents' => 2000000, 'received_cents' => 0, 'allocated_cents' => 140000, 'documented_cents' => 50000, 'remaining_cents' => 1860000,
                'review_count' => 2, 'review_cents' => 90000, 'income_count' => 0, 'allocation_count' => 3],
            $b => ['budget_cents' => 2000000, 'received_cents' => 0, 'allocated_cents' => 30000, 'documented_cents' => 30000, 'remaining_cents' => 1970000,
                'review_count' => 0, 'review_cents' => 0, 'income_count' => 0, 'allocation_count' => 1],
        ];
        self::assertSame($expected, array_column($this->work->overview($this->supplier, $this->period)['sources'], 'totals', 'id'));
        foreach ($expected as $source => $totals) self::assertSame($totals, $this->work->detail($this->supplier, $this->period, $source)['totals']);
        self::assertSame([[$kept, 50000, 'ok', null], [$reversed, 30000, 'reversed', 'reversed'], [$credited, 60000, 'changed', 'credit_note']], array_map(
            static fn(array $r): array => [$r['line_id'], $r['amount_cents'], $r['state'], $r['review_reason']], $this->work->detail($this->supplier, $this->period, $a)['allocations']));
        self::assertSame([[$kept, 50000, null], [$reversed, 30000, 'reversed'], [$credited, 60000, 'credit_note']], array_map(
            static fn(array $r): array => [$r['line_id'], $r['amount_cents'], $r['reason']], $this->work->costLinks($this->supplier, $this->period, $a, 10)['links']));
        $list = $this->build($a);
        self::assertEqualsCanonicalizing([['PF-A', 500.0, 0.0], ['PF-B', 0.0, 300.0], ['PF-C', 0.0, 600.0]], array_map(
            static fn(array $d): array => [$d['our_no'], $d['amount'], $d['review_amount']], $list['documents']));
        self::assertSame([20000.0, 1400.0, 18600.0], [$list['funding']['budget'], $list['funding']['drawdown'], $list['funding']['remaining']]);
        self::assertSame([300.0], array_column($this->build($b)['documents'], 'amount'));
    }


    // ------------------------------------------------------------------ pomocníci

    /** Soupiska zdroje; vždy ověří, že součty sedí se souhrnem zdroje v aplikaci (B8). */
    private function build(int $source): array
    {
        $data = $this->list->work($this->supplier, $this->period, $source);
        $totals = $this->work->detail($this->supplier, $this->period, $source)['totals'];
        self::assertSame([$totals['documented_cents'], $totals['review_cents'], $totals['allocated_cents']],
            [(int) round($data['totals']['amount'] * 100), (int) round($data['totals']['review'] * 100), (int) round($data['funding']['drawdown'] * 100)]);
        return $data;
    }

    private function company(): void
    {
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $this->seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        $this->period = $this->c->get(AccountingPeriodRepository::class)->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")->execute([$this->supplier]);
        $this->c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2026-01-01');
        foreach (['221' => 'asset', '321' => 'liability', '343' => 'liability', '501' => 'expense', '518' => 'expense'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $this->provider = $this->client('Synthetic provider');
    }

    private function client(string $name): int
    {
        $this->pdo->prepare("INSERT INTO clients(supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor) VALUES (?, ?, 'Test', 'Test', '10000', 203, 'party@example.test', 'cs', ?, 0, 1)")
            ->execute([$this->supplier, $name, $this->currency]);
        return (int) $this->pdo->lastInsertId();
    }

    private function internal(int $entry, string $number, float $amount): int
    {
        $this->pdo->prepare("INSERT INTO internal_documents (supplier_id, title, document_date, entry_date, amount, status, origin, document_no, partner_name, journal_entry_id, posted_at)
            VALUES (?, 'Synthetic internal', '2026-06-01', '2026-06-01', ?, 'posted', 'draft', ?, 'Synthetic partner', ?, NOW())")->execute([$this->supplier, $amount, $number, $entry]);
        return (int) $this->pdo->lastInsertId();
    }

    private function purchase(string $number, float $total, ?int $parent = null): int
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind, parent_purchase_invoice_id, issue_date, tax_date, due_date, received_at,
                currency_id, vendor_snapshot, status, created_by, total_without_vat, total_vat, total_with_vat)
            VALUES (?, ?, ?, ?, ?, ?, '2026-06-01', '2026-06-01', '2026-06-15', '2026-06-01', ?, '{}', 'received', ?, ?, 0, ?)")
            ->execute([$this->supplier, $this->client('Synthetic vendor'), $number, 'DOD-' . $number, $parent === null ? 'invoice' : 'credit_note', $parent, $this->currency, $this->actor, $total, $total]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array{0:string,1:?int} $document
     * @param list<array{0:string,1:string,2:float|int}> $lines
     * @return array{0:int,1:list<int>} zápis a jeho řádky
     */
    private function post(array $document, array $lines): array
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id, period_id, entry_date, document_no, source_type, source_id) VALUES (?, ?, '2026-06-01', ?, ?, ?)")
            ->execute([$this->supplier, $this->period, 'SYN-' . bin2hex(random_bytes(3)), ...$document]);
        $entry = (int) $this->pdo->lastInsertId();
        $ids = $this->lines($entry, $lines);
        $this->pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);
        return [$entry, $ids];
    }

    /** @return list<int> */
    private function lines(int $entry, array $lines): array
    {
        $ids = [];
        foreach ($lines as $no => [$code, $side, $amount]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount) VALUES (?, ?, ?, ?, ?, ?)')->execute([$this->supplier, $entry, $no, $this->accounts[$code], $side, $amount]);
            $ids[] = (int) $this->pdo->lastInsertId();
        }
        return $ids;
    }

    private function source(string $title = 'Synthetic grant'): int
    {
        return $this->work->create($this->supplier, $this->period, ['provider_id' => $this->provider, 'kind' => 'operating_grant', 'title' => $title, 'contract_ref' => 'SYN-1', 'budget_cents' => 2000000,
            'valid_from' => '2026-02-01', 'valid_to' => '2026-11-30', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null], $this->actor)['source']['id'];
    }

    /** @param array<int,int> $items řádek deníku => haléře */
    private function allocate(int $source, array $items): void
    {
        $this->work->allocate($this->supplier, $this->period, $source, array_map(static fn(int $line, int $cents): array => ['line_id' => $line, 'amount_cents' => $cents], array_keys($items), $items), $this->actor);
    }

    /** @param array<string,int> $permissions */
    private function call(int $source, array $permissions = ['accounting' => 1]): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting/periods/' . $this->period . '/funding-work/sources/' . $source . '/document-list')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'staff', 'name' => 'Synthetic accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', new EffectiveRole(91, 'Synthetic role', 'staff', true, $permissions));
        return $this->c->get(FundingDocumentListAction::class)->work($request, (new ResponseFactory())->createResponse(), ['id' => (string) $this->period, 'sid' => (string) $source]);
    }

    private function sheet(\Psr\Http\Message\ResponseInterface $response): Worksheet
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->load((string) $response->getBody());
    }

    private function load(string $bytes): Worksheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zdroj_') . '.xlsx';
        file_put_contents($tmp, $bytes);
        try {
            return IOFactory::load($tmp)->getSheet(0);
        } finally {
            @unlink($tmp);
        }
    }
}
