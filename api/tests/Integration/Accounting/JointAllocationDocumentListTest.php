<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JournalDocumentShares;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentListService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Soupiska dokladů u nákladu rozděleného společnou alokací (#356): řádek alokace patří dokladu svého
 * zdrojového řádku a součet „K doložení“ se tím nemění. Syntetická data v transakci.
 */
#[Group('integration')]
final class JointAllocationDocumentListTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const UNRESOLVED = 'Společná alokace: původní doklad nejde z uloženého plánu určit, dohledejte ho ručně';
    private const MISSING = 'Společná alokace: původní zápis dokladu už v Deníku není';
    private const OUTSIDE = 'Storno nebo oprava dokladu leží mimo filtr (jiné období, koncept nebo jiný filtr Deníku)';
    private const NO_DOCUMENT = 'Zápis bez dokladu v evidenci';

    private \Psr\Container\ContainerInterface $c;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $seed;
    private int $key;
    private int $main;
    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->c = Bootstrap::buildContainer();
        $this->db = $this->c->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $this->pdo->beginTransaction();
        $this->seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->company();
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** G2, G3: faktura i alokace ve výběru jsou jeden doklad s částkou jednou, filtr cíle dá díl podle plánu. */
    public function testInvoiceAndItsAllocationAreOneDocument(): void
    {
        [$first, $a] = $this->invoice('PF-1', 600);
        [$second, $b] = $this->invoice('PF-2', 400);
        $before = $this->build();
        ['journal_entry_id' => $allocation] = $this->allocate([$a, $b]);

        $after = $this->build();
        self::assertSame([['PF-1', 600.0, 600.0, []], ['PF-2', 400.0, 400.0, []]], self::rows($after));
        self::assertSame($before['totals'], $after['totals']);
        self::assertSame([[$first, $allocation], [$second, $allocation]], array_column($after['documents'], 'entry_ids'));

        $part = $this->build($this->mainOnly());
        self::assertSame([['PF-1', 360.0, 600.0, []], ['PF-2', 240.0, 400.0, []]], self::rows($part));
        self::assertSame(600.0, $part['totals']['amount'], 'Součet dílů činnosti je stejný jako součet řádků deníku.');
        self::assertSame([['Synthetic vendor', 'DOD-PF-1', '2026-06-01'], ['Synthetic vendor', 'DOD-PF-2', '2026-06-01']],
            array_map(static fn (array $d): array => [$d['partner_name'], $d['counterparty_no'], $d['date']], $part['documents']));
    }

    /** G4: zrušená alokace se s protizápisem vyruší; zrušení mimo výběr je důvod ke kontrole jen u dílu alokace. */
    public function testCancelledAllocation(): void
    {
        [, $a] = $this->invoice('PF-1', 600);
        [, $b] = $this->invoice('PF-2', 400);
        $before = $this->build();
        $batch = $this->allocate([$a, $b]);
        $this->cancel($batch['id']);

        $all = $this->build();
        self::assertSame([['PF-1', 600.0, 600.0, []], ['PF-2', 400.0, 400.0, []]], self::rows($all));
        self::assertSame($before['totals'], $all['totals']);
        self::assertSame([], $this->build($this->mainOnly())['documents']);

        $until = ['date_to' => '2026-06-30'];
        self::assertSame($before['totals'], $this->build($until)['totals'], 'Vyrušená alokace na zrušení mimo výběr nezávisí.');
        self::assertSame([['PF-1', 360.0, 600.0, [self::OUTSIDE]], ['PF-2', 240.0, 400.0, [self::OUTSIDE]]], self::rows($this->build($until + $this->mainOnly())));
        self::assertSame([[-360.0], [-240.0]], array_map(static fn (array $d): array => [$d['amount']],
            $this->build(['date_from' => '2026-07-01'] + $this->mainOnly())['documents']));
    }

    /** G5: zdrojový zápis po zrušení alokace zmizel nebo je stornovaný. */
    public function testChangedSourceAfterCancellationIsFlagged(): void
    {
        [$gone, $a] = $this->invoice('PF-1', 600);
        [$manual, $b] = $this->entry('manual', null, 400);
        [$reversed, $c] = $this->invoice('PF-3', 200);
        $this->cancel($this->allocate([$a, $b, $c])['id']);
        foreach ([$gone, $manual] as $entry) $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$entry]);
        $this->c->get(PostingService::class)->reverse($this->supplier, $reversed, ['entry_date' => '2026-08-31', 'user_id' => $this->actor, 'posted_by' => $this->actor]);

        $rows = array_column($this->build(['date_from' => '2026-06-30', 'date_to' => '2026-06-30'] + $this->mainOnly())['documents'], null, 'amount');
        self::assertCount(3, $rows);
        self::assertSame(['PF-1', [self::OUTSIDE, self::MISSING]], [$rows['360']['our_no'], self::sorted($rows['360']['checks'])]);
        self::assertSame(['entry', [self::UNRESOLVED, self::NO_DOCUMENT]], [$rows['240']['doc_kind'], self::sorted($rows['240']['checks'])]);
        self::assertSame(['PF-3', [self::OUTSIDE]], [$rows['120']['our_no'], $rows['120']['checks']]);
        self::assertSame([], $rows['360']['origin_entry_ids'], 'Smazaný zápis se balíčku nepředává.');
        self::assertSame([], $this->build($this->mainOnly())['documents'], 'Alokace a její zrušení se vyrovnají i bez zdrojového zápisu.');
    }

    /** Běžná oprava: zrušená alokace, nové zaúčtování a nová alokace. Vyrovnaná dvojice výhradu ani DPH k ověření nedá. */
    public function testReallocationAfterRepostingIsNotFlagged(): void
    {
        $lines = [['518', 'debit', 600], ['343', 'debit', 126], ['343', 'credit', 126], ['321', 'credit', 600]];
        [$old, $line, $id] = $this->invoice('PF-1', 600, $lines);
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge = 1 WHERE id = ?')->execute([$id]);
        $this->cancel($this->allocate([$line])['id']);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$old]);
        [$new, $line] = $this->entry('purchase_invoice', $id, 600, null, $lines);
        $this->allocate([$line]);

        $part = $this->build($this->mainOnly())['documents'];
        self::assertSame([['PF-1', 360.0, [$new], false, []]],
            array_map(static fn (array $d): array => [$d['our_no'], $d['amount'], $d['origin_entry_ids'], $d['vat_to_check'], $d['checks']], $part));
    }

    /** G6: řádek deníku, který plánu neodpovídá, se dokladu nepřipíše a součet se nezmění. */
    public function testLineDifferentFromThePlanStaysAnEntry(): void
    {
        $batch = $this->allocate([$this->invoice('PF-1', 600)[1], $this->invoice('PF-2', 400)[1]]);
        $line = (int) $this->pdo->query("SELECT MIN(id) FROM journal_entry_lines WHERE entry_id = {$batch['journal_entry_id']} AND side = 'debit'")->fetchColumn();
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount = 350 WHERE id = ?')->execute([$line]);

        $part = $this->build($this->mainOnly());
        self::assertSame(590.0, $part['totals']['amount']);
        self::assertEqualsCanonicalizing([['purchase_invoice', 240.0, []], ['entry', 350.0, [self::UNRESOLVED, self::NO_DOCUMENT]]],
            array_map(static fn (array $d): array => [$d['doc_kind'], $d['amount'], self::sorted($d['checks'])], $part['documents']));

        // Obrácené znaménko (červené storno) je také jiný řádek.
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount = 360, is_red_storno = 1 WHERE id = ?')->execute([$line]);
        self::assertEqualsCanonicalizing([['purchase_invoice', 240.0], ['entry', -360.0]],
            array_map(static fn (array $d): array => [$d['doc_kind'], $d['amount']], $this->build($this->mainOnly())['documents']));
    }

    /** G6: bez doloženého plánu zůstane účetní zápis s důvodem a součet se nezmění. */
    public function testUnverifiablePlanStaysAnEntry(): void
    {
        [, $a] = $this->invoice('PF-1', 600);
        [, $b] = $this->invoice('PF-2', 400);
        $batch = $this->allocate([$a, $b]);
        $lines = $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$batch['journal_entry_id']} AND side = 'debit' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $share = fn (?int $line): array => array_map(static fn (array $d): array => [$d['doc_kind'], $d['amount'], $d['checks']],
            $this->c->get(JournalDocumentListService::class)->buildFromShares($this->supplier, JournalDocumentShares::of([['entry_id' => $batch['journal_entry_id'], 'line_id' => $line,
                'account_id' => $this->accounts['518'], 'source_type' => null, 'source_id' => null, 'date' => '2026-06-30', 'amount_cents' => 10000, 'review' => false, 'reason' => null]]), [], [])['documents']);
        self::assertSame([['purchase_invoice', 100.0, []]], $share((int) $lines[0]));
        self::assertSame([['entry', 100.0, [self::UNRESOLVED, self::NO_DOCUMENT]]], $share(null), 'Díl bez řádku se žádné faktuře nepřipíše.');

        $this->pdo->prepare('UPDATE joint_allocation_batches SET preview_hash = ? WHERE id = ?')->execute([str_repeat('0', 64), $batch['id']]);
        self::assertSame([['PF-1', 600.0], ['PF-2', 400.0]], array_map(static fn (array $r): array => [$r[0], $r[1]], self::rows($this->build())));
        $part = $this->build($this->mainOnly());
        self::assertSame([['entry', 600.0, [self::UNRESOLVED, self::NO_DOCUMENT]]],
            array_map(static fn (array $d): array => [$d['doc_kind'], $d['amount'], $d['checks']], $part['documents']));
    }

    /** G7: zdroj bez faktury patří tam, kam by patřil bez alokace. */
    public function testSourcesOtherThanInvoices(): void
    {
        [$internalEntry, $a] = $this->entry('manual', null, 100);
        $this->pdo->prepare("INSERT INTO internal_documents (supplier_id, title, document_date, entry_date, amount, status, origin, document_no, partner_name, journal_entry_id, posted_at)
            VALUES (?, 'Synthetic internal', '2026-06-01', '2026-06-01', 100, 'posted', 'draft', 'ID-1', 'Synthetic partner', ?, NOW())")->execute([$this->supplier, $internalEntry]);
        [$plainEntry, $b] = $this->entry('manual', null, 200, 'RU-1');
        $before = $this->build();
        $this->allocate([$a, $b]);

        self::assertSame($before['totals'], $this->build()['totals']);
        self::assertSame([['internal_document', 'ID-1', 60.0, [$internalEntry], []], ['entry', 'RU-1', 120.0, [$plainEntry], [self::NO_DOCUMENT]]],
            array_map(static fn (array $d): array => [$d['doc_kind'], $d['our_no'], $d['amount'], $d['origin_entry_ids'], $d['checks']], $this->build($this->mainOnly())['documents']));
    }

    /** G7: náklad z bankovního pohybu zůstane u pohybu i s jeho částkou. */
    public function testBankSource(): void
    {
        $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, statement_date, transaction_count, matched_count) VALUES (?, ?, ?, '1000000005/0100', '2026-06-01', 0, 0)")
            ->execute([$this->supplier, 'syn-' . uniqid() . '.gpc', sha1(uniqid('', true))]);
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, description) VALUES (?, '2026-06-01', -300, 'CZK', 'Synthetic fee')")->execute([(int) $this->pdo->lastInsertId()]);
        $transaction = (int) $this->pdo->lastInsertId();
        [$entry, $line] = $this->entry('bank', $transaction, 300);
        $this->allocate([$line]);
        self::assertSame([['bank', $transaction, 180.0, 300.0, [$entry]]],
            array_map(static fn (array $d): array => [$d['doc_kind'], $d['doc_id'], $d['amount'], $d['document_total'], $d['origin_entry_ids']], $this->build($this->mainOnly())['documents']));
    }

    /** G8: vyrušená alokace DPH v přenesené povinnosti nemění, u dílu alokace ji určit nejde. */
    public function testReverseChargeVat(): void
    {
        [, $line, $id] = $this->invoice('PF-1', 1000, [['518', 'debit', 1210], ['343', 'credit', 210], ['321', 'credit', 1000]]);
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge = 1 WHERE id = ?')->execute([$id]);
        $before = $this->build()['documents'][0];
        $this->allocate([$line]);

        $after = $this->build()['documents'][0];
        self::assertSame([210.0, false], [$after['self_assessed_vat'], $after['vat_to_check']]);
        self::assertSame($before['checks'], $after['checks']);
        $part = $this->build($this->mainOnly())['documents'][0];
        self::assertSame([726.0, null, true], [$part['amount'], $part['self_assessed_vat'], $part['vat_to_check']]);

        // Plátce s plným odpočtem daň v nákladu nemá, díl alokace proto výhradu nedostane.
        $this->company();
        [, $line, $id] = $this->invoice('PF-2', 1000, [['518', 'debit', 1000], ['343', 'debit', 210], ['343', 'credit', 210], ['321', 'credit', 1000]]);
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge = 1 WHERE id = ?')->execute([$id]);
        $this->allocate([$line]);
        $part = $this->build($this->mainOnly())['documents'][0];
        self::assertSame([600.0, null, false, []], [$part['amount'], $part['self_assessed_vat'], $part['vat_to_check'], $part['checks']]);

        // Zdrojový zápis bez řádku 343 stav daně nedokládá.
        $this->company();
        [, $line, $id] = $this->invoice('PF-3', 1000);
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge = 1 WHERE id = ?')->execute([$id]);
        $this->allocate([$line]);
        self::assertTrue($this->build($this->mainOnly())['documents'][0]['vat_to_check']);
    }

    /** Červené storno a výnos drží znaménko, faktura v cizí měně částku plánu v Kč. */
    public function testSignsAndForeignCurrency(): void
    {
        [$red, $a] = $this->invoice('PF-1', -500, [['518', 'debit', 500], ['321', 'credit', 500]], true);
        [, $b, $eur] = $this->invoice('PF-2', 40, [['518', 'debit', 1000], ['321', 'credit', 1000]]);
        $this->pdo->prepare("UPDATE purchase_invoices SET currency_id = (SELECT MIN(id) FROM currencies WHERE code = 'EUR') WHERE id = ?")->execute([$eur]);
        [, $c] = $this->entry('manual', null, 300, 'VY-1', [['602', 'credit', 300], ['321', 'debit', 300]]);
        $before = $this->build();
        $this->allocate([$a, $b, $c]);
        self::assertSame($before['totals'], $this->build()['totals']);

        $rows = array_column($this->build($this->mainOnly())['documents'], null, 'our_no');
        self::assertSame([-300.0, [$red], ['Záporná částka (vratka nebo storno)']], [$rows['PF-1']['amount'], $rows['PF-1']['origin_entry_ids'], $rows['PF-1']['checks']]);
        self::assertSame([600.0, 40.0, 'EUR', ['Doklad v cizí měně, celkem v EUR']],
            [$rows['PF-2']['amount'], $rows['PF-2']['document_total'], $rows['PF-2']['document_currency'], $rows['PF-2']['checks']]);
        $revenue = $this->c->get(JournalDocumentListService::class)->build($this->supplier, $this->mainOnly(), '6', '6')['documents'];
        self::assertSame([['VY-1', 180.0]], array_map(static fn (array $d): array => [$d['our_no'], $d['amount']], $revenue));
    }

    /** Zdrojem je opravný zápis: doklad i podklady určuje začátek řetězu oprav. */
    public function testSourceFromACorrectionChain(): void
    {
        [$root] = $this->entry('manual', null, 200, 'RU-1');
        [$correction, $line] = $this->entry('manual', null, 200, 'RU-2');
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 1, ?, 1)')->execute([$this->supplier, $root, $correction]);
        $this->allocate([$line]);

        $document = $this->build(['date_from' => '2026-06-30'] + $this->mainOnly())['documents'][0];
        self::assertSame(['entry', $root, 'RU-1', 120.0, '2026-06-01'], [$document['doc_kind'], $document['doc_id'], $document['our_no'], $document['amount'], $document['date']]);
        $origins = $document['origin_entry_ids'];
        sort($origins);
        self::assertSame([$root, $correction], $origins);
        // Začátek řetězu leží mimo výběr; v celém deníku je řetěz úplný a důvod zmizí.
        $outside = 'Storno nebo oprava dokladu leží mimo filtr (jiné období, koncept nebo jiný filtr Deníku)';
        self::assertContains($outside, $document['checks']);
        self::assertNotContains($outside, array_merge(...array_column($this->build()['documents'], 'checks')));
    }

    /** G9: alokace a doklady jiné firmy do soupisky nevstoupí. */
    public function testOtherCompanyStaysOutside(): void
    {
        [, $a] = $this->invoice('CIZI-1', 600);
        $foreign = $this->allocate([$a])['journal_entry_id'];
        $line = (int) $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$foreign} AND side = 'debit' ORDER BY id LIMIT 1")->fetchColumn();
        $this->company();
        [, $b] = $this->invoice('PF-1', 100);
        $own = $this->allocate([$b])['journal_entry_id'];

        self::assertSame([['PF-1', 100.0, 100.0, []]], self::rows($this->build()));
        $rows = $this->c->get(JournalEntryRepository::class)->documentSelectionFromShares($this->supplier, JournalDocumentShares::of(array_map(
            static fn (int $entry): array => ['entry_id' => $entry, 'line_id' => $line, 'account_id' => null, 'source_type' => null, 'source_id' => null,
                'date' => '2026-06-30', 'amount_cents' => 100, 'review' => false, 'reason' => null], [$foreign, $own])), 10);
        self::assertSame(['entry', 'entry'], array_column($rows, 'doc_kind'));
        self::assertNotContains('CIZI-1', array_column($rows, 'our_no'));
    }

    /** G10: počet dotazů neroste s počtem alokací ani dokladů. */
    public function testQueryCountIsConstant(): void
    {
        $count = function (): int {
            $read = fn (): int => (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
            $start = $read();
            $this->build($this->mainOnly());
            return $read() - $start;
        };
        $this->allocate([$this->invoice('PF-0', 100)[1]]);
        $count();
        $one = $count();
        for ($i = 1; $i < 6; $i++) $this->allocate([$this->invoice("PF-{$i}", 100)[1], $this->invoice("PG-{$i}", 50)[1]]);
        self::assertSame($one, $count());
        self::assertCount(11, $this->build($this->mainOnly())['documents']);
    }

    /** G11: balíček vezme podklady původního zápisu i mimo výběr, bankovní jen s právem k bance. */
    public function testPackageTakesFilesOfTheOriginalEntry(): void
    {
        [$plain, $a] = $this->entry('manual', null, 200, 'RU-1');
        // Zápis banky bez vazby na pohyb: v soupisce samostatný zápis druhu banka.
        [$bank, $b] = $this->entry('bank', null, 100, 'BV-1');
        $this->allocate([$a, $b]);
        $this->attach($plain, 'rucni.pdf');
        $this->attach($bank, 'banka.pdf');
        $documents = $this->build(['date_from' => '2026-06-30'] + $this->mainOnly())['documents'];
        self::assertSame(['RU-1', 'BV-1'], array_column($documents, 'our_no'));
        $names = fn (bool $right): array => array_map(static fn (array $item): array => array_column($item['files'], 'name'), $this->collect($documents, $right));
        self::assertSame([['rucni.pdf'], ['banka.pdf']], $names(true));
        self::assertSame([['rucni.pdf'], []], $names(false));
    }

    /** Příloha zápisu alokace je v balíčku jednou, další doklady na ni odkazují a originál faktury nenahradí. */
    public function testAllocationAttachmentIsNotTheOriginal(): void
    {
        [$first, $a] = $this->invoice('PF-1', 600);
        [, $b] = $this->invoice('PF-2', 400);
        $this->attach($this->allocate([$a, $b])['journal_entry_id'], 'klic.pdf');
        $this->attach($first, 'faktura.pdf');

        $items = $this->collect($this->build()['documents'], true);
        self::assertSame(['faktura.pdf', 'klic.pdf'], self::names($items[0]));
        self::assertSame([[], [1]], [self::names($items[1]), array_values($items[1]['shared_in'])]);
        self::assertSame([JournalDocumentPackageService::STATUS_ATTACHED, JournalDocumentPackageService::STATUS_MISSING], array_column($items, 'status'));
        $text = (new \ReflectionMethod(JournalDocumentPackageService::class, 'statusText'))->invoke($this->c->get(JournalDocumentPackageService::class), $items[1]);
        self::assertStringContainsString('společný podklad alokace je u řádku 1', $text);

        // Jediný podklad je výpočet klíče: ani první doklad nemá originál.
        $this->pdo->prepare('DELETE FROM journal_entry_attachments WHERE entry_id = ?')->execute([$first]);
        self::assertSame([['klic.pdf'], JournalDocumentPackageService::STATUS_MISSING],
            (fn (array $item): array => [self::names($item), $item['status']])($this->collect($this->build()['documents'], true)[0]));

        // Ani u alokace s nedoloženým původem není její soubor originál.
        $this->pdo->prepare('UPDATE joint_allocation_batches SET preview_hash = ? WHERE supplier_id = ?')->execute([str_repeat('0', 64), $this->supplier]);
        $items = $this->collect($this->build($this->mainOnly())['documents'], true);
        self::assertSame([['entry', ['klic.pdf'], JournalDocumentPackageService::STATUS_MISSING]],
            array_map(static fn (array $item): array => [$item['doc_kind'], self::names($item), $item['status']], $items));
    }

    /** Chybí-li společný soubor v úložišti, řekne to i řádek, který na něj odkazuje; jiný společný soubor se ho netýká. */
    public function testMissingAllocationFileIsReportedByEveryRow(): void
    {
        [, $a] = $this->invoice('PF-1', 600);
        [, $b] = $this->invoice('PF-2', 400);
        // Soubory přílohy v testu na disku nejsou, balíček je najde jen v evidenci.
        $this->attach($this->allocate([$a, $b])['journal_entry_id'], 'klic.pdf');

        $service = $this->c->get(JournalDocumentPackageService::class);
        $jobs = $this->c->get(\MyInvoice\Repository\ImportJobRepository::class);
        $job = $jobs->create($this->supplier, JournalDocumentPackageService::SOURCE, ['query' => ['line_account_from' => '5', 'line_account_to' => '5'],
            'access' => ['documents' => true, 'purchase_invoices' => true, 'invoices' => true, 'cash' => true, 'bank' => true, 'viewer' => []]], $this->actor);
        $service->run($job);
        $row = $jobs->find($job, $this->supplier);
        self::assertSame('completed', $row['status'], (string) ($row['last_error'] ?? ''));
        $path = (string) $service->resultFile((string) $row['result_path']);
        $sheet = tempnam(sys_get_temp_dir(), 'alokace_') . '.xlsx';
        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path));
            file_put_contents($sheet, $zip->getFromName('soupiska.xlsx'));
            $zip->close();
            $checks = \PhpOffice\PhpSpreadsheet\IOFactory::load($sheet)->getSheetByName('Kontrolní seznam')->toArray();
        } finally {
            @unlink($sheet);
            @unlink($path);
        }
        $missing = array_filter($checks, static fn (array $check): bool => $check[0] === 'Soubor podkladu chybí v úložišti (evidence ho uvádí, na disku není)');
        self::assertSame([2], array_map('intval', array_column($missing, 1)));

        $mark = new \ReflectionMethod(JournalDocumentPackageService::class, 'withMissingShared');
        $items = [['shared_in' => [], 'file_missing' => true, 'shared_missing' => ['b' => true]], ['shared_in' => ['a' => 1], 'file_missing' => false], ['shared_in' => ['b' => 1], 'file_missing' => false]];
        self::assertSame([true, false, true], array_column($mark->invoke(null, $items), 'file_missing'));
    }

    /** Obsah originálu faktury je originál, i když jeho soubor zůstal jen u zápisu alokace. */
    public function testOriginalAttachedOnlyToTheAllocationStaysOriginal(): void
    {
        [, $line, $id] = $this->invoice('PF-1', 600);
        $this->pdo->prepare("UPDATE purchase_invoices SET pdf_path = 'chybi/faktura.pdf', pdf_hash = ? WHERE id = ?")->execute([hash('sha256', 'faktura.pdf'), $id]);
        $this->attach($this->allocate([$line])['journal_entry_id'], 'faktura.pdf');
        $item = $this->collect($this->build()['documents'], true)[0];
        self::assertSame([['faktura.pdf'], JournalDocumentPackageService::STATUS_ATTACHED, false], [self::names($item), $item['status'], $item['file_missing']]);
    }

    // ------------------------------------------------------------------ pomocníci

    private function attach(int $entry, string $name): void
    {
        $this->pdo->prepare('INSERT INTO journal_entry_attachments (supplier_id, entry_id, filename, original_name, size_bytes, sha256, uploaded_by) VALUES (?, ?, ?, ?, 10, ?, ?)')
            ->execute([$this->supplier, $entry, $name, $name, hash('sha256', $name), $this->actor]);
    }

    /** @param list<array<string,mixed>> $documents @return list<array<string,mixed>> položky balíčku */
    private function collect(array $documents, bool $bank): array
    {
        $service = $this->c->get(JournalDocumentPackageService::class);
        return (new \ReflectionMethod($service, 'collect'))->invoke($service, $this->supplier, $this->actor, $documents,
            ['documents' => true, 'purchase_invoices' => true, 'invoices' => true, 'cash' => true, 'bank' => $bank, 'viewer' => []]);
    }

    /** @param array<string,mixed> $item @return list<string> */
    private static function names(array $item): array
    {
        $names = array_column($item['files'], 'name');
        sort($names);
        return $names;
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    private function build(array $filters = []): array
    {
        return $this->c->get(JournalDocumentListService::class)->build($this->supplier, $filters, '5', '5');
    }

    /** @return array<string,mixed> filtr hlavní činnosti, tedy první buňky klíče (60 %) */
    private function mainOnly(): array
    {
        return ['dimension' => $this->c->get(DimensionService::class)->filters($this->supplier, [$this->main], true)];
    }

    /** @param array<string,mixed> $data @return list<array{0:?string,1:float,2:?float,3:list<string>}> */
    private static function rows(array $data): array
    {
        return array_map(static fn (array $d): array => [$d['our_no'], $d['amount'], $d['document_total'], $d['checks']], $data['documents']);
    }

    /** @param list<string> $checks @return list<string> */
    private static function sorted(array $checks): array
    {
        $order = array_flip([self::OUTSIDE, self::UNRESOLVED, self::MISSING, self::NO_DOCUMENT]);
        usort($checks, static fn (string $a, string $b): int => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));
        return $checks;
    }

    private function company(): void
    {
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $this->seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', supplier_group_id = NULL WHERE id = ?")->execute([$this->supplier]);
        $this->period = $this->c->get(AccountingPeriodRepository::class)->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")->execute([$this->supplier]);
        foreach (['321' => 'liability', '343' => 'liability', '518' => 'expense', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $catalog = $this->c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')->execute([$catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Synthetic activity']);
        $axes = ['activity_kind' => (int) $this->pdo->lastInsertId(), 'tax_regime' => $catalog['tax_regime']['values']['subject']];
        $this->main = (int) $catalog['activity']['values']['main'];
        $this->key = (int) (new JointAllocationKeyRepository($this->db))->create($this->supplier, 'SYN', 'Synthetic key', ['valid_from' => '2026-01-01', 'valid_to' => '2028-01-01', 'basis' => 'fixed', 'explanation' => 'Synthetic key', 'cells' => [
            ['activity' => $this->main, 'weight' => '3'] + $axes, ['activity' => $catalog['activity']['values']['economic'], 'weight' => '2'] + $axes]])['id'];
    }

    /**
     * @param list<array{0:string,1:string,2:float|int}>|null $lines
     * @return array{0:int,1:int,2:int} zápis, nákladový řádek a faktura
     */
    private function invoice(string $number, float $total, ?array $lines = null, bool $red = false): array
    {
        $currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $this->pdo->prepare("INSERT INTO clients(supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor) VALUES (?, 'Synthetic vendor', 'Test', 'Test', '10000', 203, 'party@example.test', 'cs', ?, 0, 1)")
            ->execute([$this->supplier, $currency]);
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind, issue_date, tax_date, due_date, received_at,
                currency_id, vendor_snapshot, status, created_by, total_without_vat, total_vat, total_with_vat)
            VALUES (?, ?, ?, ?, 'invoice', '2026-06-01', '2026-06-01', '2026-06-15', '2026-06-01', ?, '{}', 'received', ?, ?, 0, ?)")
            ->execute([$this->supplier, (int) $this->pdo->lastInsertId(), $number, 'DOD-' . $number, $currency, $this->actor, $total, $total]);
        $id = (int) $this->pdo->lastInsertId();
        return [...$this->entry('purchase_invoice', $id, $total, null, $lines, $red), $id];
    }

    /**
     * @param list<array{0:string,1:string,2:float|int}>|null $lines
     * @return array{0:int,1:int} zápis a jeho nákladový řádek
     */
    private function entry(string $type, ?int $source, float $amount, ?string $number = null, ?array $lines = null, bool $red = false): array
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id, period_id, entry_date, document_no, source_type, source_id) VALUES (?, ?, '2026-06-01', ?, ?, ?)")
            ->execute([$this->supplier, $this->period, $number, $type, $source]);
        $entry = (int) $this->pdo->lastInsertId();
        $cost = 0;
        foreach ($lines ?? [['518', 'debit', $amount], ['321', 'credit', $amount]] as $no => [$code, $side, $value]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount, is_red_storno) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$this->supplier, $entry, $no, $this->accounts[$code], $side, $value, (int) $red]);
            if ($no === 0) $cost = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);
        return [$entry, $cost];
    }

    /** @param list<int> $lines @return array<string,mixed> */
    private function allocate(array $lines): array
    {
        $preview = (new JointAllocationPreviewService($this->db))->preview($this->supplier, $this->key, '2026-06-30', $lines);
        return $this->allocations()->apply($this->supplier, ['key_version_id' => $this->key, 'target_date' => '2026-06-30', 'source_line_ids' => $lines,
            'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'syn-' . bin2hex(random_bytes(6)), 'reason' => 'Synthetic allocation']);
    }

    private function cancel(int $batch): void
    {
        $this->allocations()->cancel($this->supplier, ['batch_id' => $batch, 'target_date' => '2026-07-31', 'idempotency_key' => 'syn-' . bin2hex(random_bytes(6)), 'reason' => 'Synthetic cancellation']);
    }

    private function allocations(): JointAllocationService
    {
        return new JointAllocationService($this->db, new JointAllocationJournalAdapter($this->c->get(JournalEntryRepository::class)));
    }
}
