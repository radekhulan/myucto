<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Hromadné doplnění členění podkladů daňového posouzení (J6): náhled, výslovné potvrzení,
 * doložený původ s odkazem na rozhodnutí, filtr, pravidla dimenzí a zámky období.
 * Syntetický spolek, rok 2025.
 */
final class NonprofitSourceClassificationHttpTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $actor;
    private int $period;
    private array $catalog;
    private int $kind;
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po',dimensions_enabled=1 WHERE id=?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2025-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'KULTURA', 'Syntetický druh kultura']);
        $this->kind = (int) $this->pdo->lastInsertId();
        foreach (['221' => 'asset', '518' => 'expense', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testBulkDecisionClearsFindingsWithDocumentedOriginAndKeepsDocumentedValues(): void
    {
        $revenue = $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        $revenue2 = $this->entry('2025-03-01', '602', 'credit', 'invoice', []);
        // Činnost bez doloženého původu (převzatá historie): stejná hodnota dostane jen původ.
        $expense = $this->entry('2025-04-01', '518', 'debit', 'manual', ['activity' => ['main', 'unknown']]);
        // Plně doložený řádek s jiným zařazením rozhodnutí nepřebije.
        $documented = $this->entry('2025-05-01', '518', 'debit', 'manual',
            ['activity' => ['main', 'explicit'], 'activity_kind' => [null, 'explicit'], 'tax_regime' => ['exempt', 'explicit']]);
        self::assertSame(3, $this->findingLines(), 'Výchozí stav: tři řádky se zjištěním.');

        $body = $this->body();
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        self::assertSame(3, $preview['line_count']);
        self::assertSame(['set' => 2, 'replace' => 0, 'document' => 1, 'from_rule' => 0, 'derived' => 0, 'kept' => 0], $preview['by_axis']['activity']);
        self::assertSame(3, $preview['by_axis']['activity_kind']['set']);
        self::assertSame(3, $preview['by_axis']['tax_regime']['set']);
        self::assertNull($preview['blocked']);
        self::assertSame(3, $this->findingLines(), 'Náhled nic nezapíše.');

        [$status, $error] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Syntetické rozhodnutí']);
        self::assertSame(422, $status, 'Bez výslovného potvrzení se nic neprovede.');
        self::assertSame('nonprofit_source_classification_confirm', $error['error']['code']);
        [$status, $error] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => '  ', 'confirm' => true]);
        self::assertSame(422, $status, 'Rozhodnutí potřebuje odůvodnění.');
        [$status, $error] = $this->http('POST', '/source-classification', $body + ['plan_hash' => str_repeat('0', 64), 'reason' => 'x', 'confirm' => true]);
        self::assertSame(409, $status, 'Plán jiný než v náhledu se neprovede.');
        self::assertSame('nonprofit_source_classification_changed', $error['error']['code']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM nonprofit_source_classification_batches WHERE supplier_id=?', [$this->supplier]));

        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Syntetické rozhodnutí', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame(3, $result['changed_lines']);
        self::assertSame(1, $result['documented_assignments']);
        self::assertSame(0, $result['skipped_lines']);
        self::assertSame(0, $this->findingLines(), 'Po rozhodnutí podklady nemají zjištění.');

        $reference = 'j6_bulk:' . $result['batch_id'];
        foreach ([$revenue, $revenue2, $expense] as $entry) {
            foreach ($this->assignments($entry) as $axis => $assignment) {
                self::assertSame(['explicit', $reference], [$assignment['assignment_origin'], $assignment['assignment_origin_ref']], $axis);
            }
            self::assertCount(3, $this->assignments($entry));
        }
        self::assertSame($this->catalog['activity']['values']['main'], (int) $this->assignments($expense)['activity']['dimension_value_id']);
        $kept = $this->assignments($documented);
        self::assertSame($this->catalog['tax_regime']['values']['exempt'], (int) $kept['tax_regime']['dimension_value_id']);
        self::assertNull($kept['tax_regime']['assignment_origin_ref'], 'Doložené rozhodnutí zůstalo beze změny.');

        $batch = $this->pdo->query('SELECT * FROM nonprofit_source_classification_batches WHERE id=' . (int) $result['batch_id'])->fetch(PDO::FETCH_ASSOC);
        self::assertSame('Syntetické rozhodnutí', $batch['reason']);
        self::assertSame($this->actor, (int) $batch['created_by']);
        self::assertSame(3, json_decode((string) $batch['result'], true)['changed_lines']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM activity_log WHERE supplier_id=? AND action='nonprofit_tax.source_classification'", [$this->supplier]));
        [$status, $history] = $this->http('GET', '/source-classification', [], ['accounting' => 1]);
        self::assertSame(200, $status);
        self::assertSame([$result['batch_id']], array_column($history['items'], 'id'));
    }

    public function testFilterSelectsAccountSourceAndDateAndRulesWinOverChosenValue(): void
    {
        $invoice = $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        $late = $this->entry('2025-11-01', '602', 'credit', 'invoice', []);
        $manual = $this->entry('2025-02-01', '602', 'credit', 'manual', []);
        $expense = $this->entry('2025-02-01', '518', 'debit', 'invoice', []);
        $this->pdo->prepare("INSERT INTO dimension_account_rules(supplier_id,dimension_type_id,account_mask,enforcement,default_value_id,default_from_card,is_active)
            VALUES(?,?,'602','none',?,0,1)")->execute([$this->supplier, $this->catalog['tax_regime']['id'], $this->catalog['tax_regime']['values']['out_of_scope']]);
        $rule = (int) $this->pdo->lastInsertId();

        $body = $this->body(['accounts' => ['602'], 'source_types' => ['invoice'], 'date_to' => '2025-06-30']) + ['apply_rules' => true];
        [, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(1, $preview['line_count'], json_encode($preview));
        self::assertSame(1, $preview['by_axis']['tax_regime']['from_rule']);
        self::assertTrue($preview['rules_available']);
        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Jen faktury 602', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));

        $assigned = $this->assignments($invoice);
        self::assertSame($this->catalog['tax_regime']['values']['out_of_scope'], (int) $assigned['tax_regime']['dimension_value_id'], 'Pravidlo účtu má přednost.');
        self::assertSame(['rule_default', 'j6_bulk:' . $result['batch_id'] . ':rule:' . $rule],
            [$assigned['tax_regime']['assignment_origin'], $assigned['tax_regime']['assignment_origin_ref']]);
        self::assertSame('explicit', $assigned['activity_kind']['assignment_origin']);
        foreach ([$late, $manual, $expense] as $entry) self::assertSame([], $this->assignments($entry), 'Řádky mimo filtr se nemění.');

        [$status, $error] = $this->http('POST', '/source-classification/preview', $this->body(['date_from' => '2024-12-01']));
        self::assertSame(422, $status, 'Rozsah mimo období.');
        [$status, $error] = $this->http('POST', '/source-classification/preview', ['filter' => [], 'values' => []]);
        self::assertSame(422, $status, 'Bez hodnot a pravidel není co rozhodnout.');
        [$status, $error] = $this->http('POST', '/source-classification/preview', ['values' => ['tax_regime' => $this->catalog['activity']['values']['main']]]);
        self::assertSame('nonprofit_source_classification_value', $error['error']['code'], 'Hodnota jiné osy.');
    }

    /**
     * Interní doklad se účtuje jako ruční zápis (`source_type = manual`), druh dokladu proto určuje vazba
     * na `internal_documents`, a to i u stornovacího zápisu dokladu.
     */
    public function testInternalDocumentFilterSelectsEntriesOfInternalDocuments(): void
    {
        $posting = $this->entry('2025-02-01', '518', 'debit', 'manual', []);
        $reversed = $this->entry('2025-03-01', '518', 'debit', 'manual', []);
        $reversal = $this->entry('2025-03-02', '518', 'credit', 'manual', []);
        $this->internalDocument('ID-2025-0001', $posting);
        $this->internalDocument('ID-2025-0002', $reversed, $reversal);
        $manual = $this->entry('2025-04-01', '518', 'debit', 'manual', []);
        $invoice = $this->entry('2025-05-01', '518', 'debit', 'purchase_invoice', []);
        $bank = $this->entry('2025-06-01', '518', 'debit', 'bank', []);

        $counts = [];
        foreach ([['internal_document'], ['manual'], ['internal_document', 'manual'], ['internal_document', 'purchase_invoice'], ['purchase_invoice'], []] as $sources) {
            [$status, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => $sources]));
            self::assertSame(200, $status, json_encode($preview));
            $counts[implode('+', $sources)] = $preview['line_count'];
        }
        self::assertSame(['internal_document' => 3, 'manual' => 4, 'internal_document+manual' => 4, 'internal_document+purchase_invoice' => 4,
            'purchase_invoice' => 1, '' => 6], $counts, 'Ruční zápisy zahrnují interní doklady, každý řádek se počítá jednou.');

        $body = $this->body(['source_types' => ['internal_document']]);
        [, $preview] = $this->http('POST', '/source-classification/preview', $body);
        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Jen interní doklady', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame(3, $result['changed_lines'], json_encode($result));
        foreach ([$posting, $reversed, $reversal] as $entry) self::assertCount(3, $this->assignments($entry));
        foreach ([$manual, $invoice, $bank] as $entry) self::assertSame([], $this->assignments($entry), 'Zápisy bez interního dokladu se nemění.');
    }

    /** Oprava dvojice interního dokladu nese jen zdroj „ruční“; doklad patří zápisu na začátku řetězu oprav. */
    public function testInternalDocumentFilterFollowsCorrectionsToTheirDocument(): void
    {
        $posting = $this->entry('2025-02-01', '518', 'debit', 'manual', []);
        $this->internalDocument('ID-2025-0003', $posting);
        $pair = $this->entry('2025-02-02', '518', 'credit', 'manual', []);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no) VALUES(?,?,1,?,1)')
            ->execute([$this->supplier, $posting, $pair]);
        $pairReversal = $this->entry('2025-02-03', '518', 'debit', 'manual', []);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$pairReversal, $pair]);
        $other = $this->entry('2025-02-04', '518', 'debit', 'manual', []);
        $otherReversal = $this->entry('2025-02-05', '518', 'credit', 'manual', []);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$otherReversal, $other]);

        $body = $this->body(['source_types' => ['internal_document']]);
        [, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(3, $preview['line_count'], json_encode($preview));
        self::assertEqualsCanonicalizing([$posting, $pair, $pairReversal], array_column($preview['sample'], 'entry_id'));
    }

    public function testPartnerFilterFindsInternalDocumentsOfThePartner(): void
    {
        $partner = $this->partner('Syntetický partner A');
        $other = $this->partner('Syntetický partner B');
        $posting = $this->entry('2025-02-01', '518', 'debit', 'manual', []);
        $this->internalDocument('ID-2025-0004', $posting);
        $this->pdo->prepare('UPDATE internal_documents SET partner_id=? WHERE supplier_id=? AND journal_entry_id=?')->execute([$partner, $this->supplier, $posting]);
        $this->entry('2025-02-02', '518', 'debit', 'manual', []);
        foreach ([[['internal_document'], $partner, 1], [['manual'], $partner, 1], [[], $partner, 1], [['bank'], $partner, 0], [['internal_document'], $other, 0]] as [$sources, $id, $expected]) {
            [$status, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => $sources, 'partner_id' => $id]));
            self::assertSame(200, $status, json_encode($preview));
            self::assertSame($expected, $preview['line_count'], json_encode([$sources, $id]));
        }
    }

    /** Partner dokladu se zdrojem v deníku (faktura) se hledá podle `source_id`, bez vlivu interních dokladů. */
    public function testPartnerFilterKeepsFindingPurchaseInvoicesOfThePartner(): void
    {
        $partner = $this->partner('Syntetický partner A');
        $invoices = [$this->purchaseInvoice($partner, 'SYN-1'), $this->purchaseInvoice($this->partner('Syntetický partner B'), 'SYN-2')];
        $entries = [];
        foreach ($invoices as $invoice) {
            $entries[] = $entry = $this->entry('2025-02-01', '518', 'debit', 'purchase_invoice', []);
            $this->pdo->prepare('UPDATE journal_entries SET source_id=? WHERE id=?')->execute([$invoice, $entry]);
        }
        $this->entry('2025-02-02', '518', 'debit', 'bank', []);
        foreach ([[[], 1], [['purchase_invoice'], 1], [['bank'], 0], [['manual'], 0]] as [$sources, $expected]) {
            [$status, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => $sources, 'partner_id' => $partner]));
            self::assertSame(200, $status, json_encode($preview));
            self::assertSame($expected, $preview['line_count'], json_encode($sources));
            if ($expected === 1) self::assertSame([$entries[0]], array_column($preview['sample'], 'entry_id'));
        }
    }

    /**
     * Storno i opravný zápis nesou druh původního zápisu, ale ne odkaz na doklad. Originál je v loňském období,
     * v posuzovaném roce je jen jeho oprava.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('partnerDocuments')]
    public function testPartnerFilterFollowsCorrectionsToTheirDocument(string $source): void
    {
        $partner = $this->partner('Syntetický partner A');
        $other = $this->partner('Syntetický partner B');
        $previous = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2024, '2024-01-01', '2024-12-31');
        $document = $source === 'internal_document';
        $kind = $source;
        if ($document) $source = 'manual';
        $expected = [];
        foreach ([$partner, $other] as $owner) {
            $original = function () use ($source, $document, $owner, $previous): int {
                $entry = $this->entry('2024-11-01', '518', 'debit', $source, []);
                $this->pdo->prepare('UPDATE journal_entries SET period_id=?,source_id=? WHERE id=?')
                    ->execute([$previous, $document ? null : $this->document($source, $owner), $entry]);
                if ($document) {
                    $this->internalDocument('ID-' . $entry, $entry);
                    $this->pdo->prepare('UPDATE internal_documents SET partner_id=? WHERE supplier_id=? AND journal_entry_id=?')->execute([$owner, $this->supplier, $entry]);
                }
                return $entry;
            };
            $reversal = $this->entry('2025-01-10', '518', 'credit', $source, []);
            $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$reversal, $original()]);
            $changed = $this->entry('2025-01-11', '518', 'credit', $source, []);
            $this->pdo->prepare('UPDATE journal_entry_lines SET amount=40 WHERE entry_id=?')->execute([$changed]);
            $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$changed, $original()]);
            $pair = $this->entry('2025-01-12', '518', 'credit', $source, []);
            $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no) VALUES(?,?,1,?,1)')
                ->execute([$this->supplier, $original(), $pair]);
            $retainedPair = $this->entry('2025-01-12', '518', 'credit', $source, []);
            $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no) VALUES(?,?,1,?,1)')
                ->execute([$this->supplier, $original(), $retainedPair]);
            $pairReversal = $this->entry('2025-01-13', '518', 'debit', $source, []);
            $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$pairReversal, $pair]);
            $expected[$owner] = [$reversal, $changed, $retainedPair];
        }
        $this->entry('2025-01-14', '518', 'debit', $source, []);
        foreach ([[], [$kind]] as $sources) {
            foreach ($expected as $owner => $entries) {
                [$status, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => $sources, 'partner_id' => $owner]));
                self::assertSame(200, $status, json_encode($preview));
                self::assertEqualsCanonicalizing($entries, array_column($preview['sample'], 'entry_id'), json_encode($sources));
            }
        }
        [, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => ['internal_document'], 'partner_id' => $partner]));
        self::assertSame($document ? 3 : 0, $preview['line_count'], 'Oprava jiného dokladu není interní doklad.');
    }

    /** @return iterable<string, array{string}> */
    public static function partnerDocuments(): iterable
    {
        yield 'vydaná faktura' => ['invoice'];
        yield 'přijatá faktura' => ['purchase_invoice'];
        yield 'ostatní položka' => ['other_item'];
        yield 'interní doklad' => ['internal_document'];
    }

    /**
     * Převod dá odkaz na fakturu jen prvnímu zápisu, další jí patří jen skupinou zaúčtování.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['manual'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['purchase_invoice'])]
    public function testPartnerFilterFindsAllEntriesOfImportedInvoice(string $source): void
    {
        $partner = $this->partner('Syntetický partner A');
        $invoice = $this->purchaseInvoice($partner, 'SYN-1');
        $first = $this->entry('2025-02-01', '518', 'debit', 'purchase_invoice', []);
        $this->pdo->prepare('UPDATE journal_entries SET source_id=? WHERE id=?')->execute([$invoice, $first]);
        $second = $this->entry('2025-02-01', '518', 'debit', $source, []);
        foreach ([$first, $second] as $entry) {
            $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id) VALUES(?,'purchase_invoice',?,?)")
                ->execute([$this->supplier, $invoice, $entry]);
        }
        $this->assertPartnerEntries([$first, $second], $partner, ['purchase_invoice']);
        $reversal = $this->entry('2025-03-01', '518', 'credit', $source, []);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$reversal, $second]);
        $foreign = $this->entry('2025-03-02', '518', 'debit', $source, []);
        $this->assertPartnerEntries([$first], $partner);
        $this->assertPartnerEntries([$first], $partner, ['purchase_invoice']);
        $this->assertPartnerEntries([$first, ...($source === 'manual' ? [] : [$foreign])], null, ['purchase_invoice']);
        $this->assertPartnerEntries([$first, $foreign], null, ['purchase_invoice', 'manual']);
        $this->assertPartnerEntries([], $this->partner('Syntetický partner B'));
    }

    /** Oprava dokladu v uzavřeném období původní zápis stornuje a odpojí od dokladu. */
    public function testPartnerFilterFindsReversalOfDetachedEntry(): void
    {
        $partner = $this->partner('Syntetický partner A');
        $original = $this->entry('2025-02-01', '518', 'debit', 'purchase_invoice', []);
        $this->pdo->prepare('UPDATE journal_entries SET source_id=? WHERE id=?')->execute([$this->purchaseInvoice($partner, 'SYN-1'), $original]);
        $reversal = $this->entry('2025-03-01', '518', 'credit', 'purchase_invoice', []);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$reversal, $original]);
        self::assertTrue($this->container->get(\MyInvoice\Repository\JournalEntryRepository::class)->detachSource($original, $this->supplier));
        self::assertNull($this->scalar('SELECT source_id FROM journal_entries WHERE id=?', [$original]));
        $this->assertPartnerEntries([], $partner);
        $previous = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2024, '2024-01-01', '2024-12-31');
        $this->pdo->prepare("UPDATE journal_entries SET period_id=?,entry_date='2024-12-31' WHERE id=?")->execute([$previous, $original]);
        $this->assertPartnerEntries([$reversal], $partner);
    }

    /**
     * Ostatní položka převzatá ze zůstatku nemá vlastní zápis, předpis leží v řádku existujícího zápisu. Zápis jí
     * patří, jen když předpisy tvoří celou aspoň jednu jeho stranu; partner se určí, když jsou všechny téhož partnera.
     */
    public function testPartnerFilterFindsEntryWithOriginOfOtherItem(): void
    {
        $partner = $this->partner('Syntetický partner A');
        $other = $this->partner('Syntetický partner B');
        $origin = function (int $entry, int $owner, int $amount = 100, ?string $released = null, int $line = 2): void {
            $this->pdo->prepare("INSERT INTO journal_settlement_allocations(supplier_id,entry_id,line_no,account_id,side,doc_type,doc_id,amount,kind,released_on)
                SELECT supplier_id,entry_id,line_no,account_id,side,'other_item',?,?,'origin',? FROM journal_entry_lines WHERE entry_id=? AND line_no=?")
                ->execute([$this->document('other_item', $owner), $amount, $released, $entry, $line]);
        };
        $entry = fn (string $side = 'debit'): int => $this->entry('2025-02-01', '518', $side, 'manual', []);
        $single = $entry();
        $origin($single, $partner, 40);
        $origin($single, $partner, 60);
        $reversed = $entry();
        $origin($reversed, $partner);
        $reversal = $entry('credit');
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$reversal, $reversed]);
        // Interní doklad bez partnera partnera položky nezakryje, období mzdové rekapitulace není odkaz na doklad.
        $internal = $entry();
        $origin($internal, $partner);
        $this->internalDocument('ID-1', $internal);
        $payroll = $entry();
        $origin($payroll, $partner);
        $this->pdo->prepare('UPDATE journal_entries SET source_id=202502 WHERE id=?')->execute([$payroll]);
        // Odkaz na pohyb banky doklad nenese, předpisy na obou stranách patří témuž partnerovi.
        $bank = $this->entry('2025-02-01', '518', 'debit', 'bank', []);
        $this->pdo->prepare('UPDATE journal_entries SET source_id=999999 WHERE id=?')->execute([$bank]);
        $origin($bank, $partner);
        $both = $entry();
        $origin($both, $partner);
        $origin($both, $partner, 40, null, 1);
        // Řádek červeného storna stranu zmenšuje.
        $red = $entry();
        $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount,is_red_storno) VALUES(?,?,3,?,'debit',40,1),(?,?,4,?,'credit',40,1)")
            ->execute([$this->supplier, $red, $this->accounts['221'], $this->supplier, $red, $this->accounts['221']]);
        $origin($red, $partner, 60);
        $mixed = $entry();
        $origin($mixed, $partner);
        $origin($mixed, $other, 40, null, 1);
        $unknown = $entry();
        $origin($unknown, $partner, 40);
        $origin($unknown, $partner, 60);
        $this->pdo->prepare('UPDATE other_items SET partner_id=NULL WHERE supplier_id=? AND id=(SELECT MAX(doc_id) FROM journal_settlement_allocations WHERE entry_id=?)')
            ->execute([$this->supplier, $unknown]);
        // Zrušený předpis, předpisy více partnerů a předpis jen z části zápisu o zápisu nerozhodují.
        $origin($entry(), $partner, 100, '2025-02-05');
        $shared = $entry();
        $origin($shared, $partner, 40);
        $origin($shared, $other, 60);
        $origin($entry(), $partner, 40);
        $collective = $entry();
        $origin($collective, $partner);
        $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,3,?,'debit',70),(?,?,4,?,'credit',70)")
            ->execute([$this->supplier, $collective, $this->accounts['518'], $this->supplier, $collective, $this->accounts['602']]);
        $this->assertPartnerEntries([$single, $internal, $payroll, $bank, $both, $red], $partner);
        $this->assertPartnerEntries([$single, $payroll, $bank, $both, $red], $partner, ['other_item']);
        $this->assertPartnerEntries([$internal], $partner, ['internal_document']);
        // Druh na partnerovi nezávisí, položky více partnerů jsou pořád ostatní položky.
        $this->assertPartnerEntries([$single, $payroll, $bank, $both, $red, $mixed, $shared, $unknown], null, ['other_item']);
        $this->assertPartnerEntries([], $other);
    }

    /** @param list<int> $entries @param list<string> $sources */
    private function assertPartnerEntries(array $entries, ?int $partner, array $sources = []): void
    {
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['partner_id' => $partner, 'source_types' => $sources]));
        self::assertSame(200, $status, json_encode($preview));
        self::assertEqualsCanonicalizing($entries, array_column($preview['sample'], 'entry_id'));
    }

    public function testUnknownDocumentKindIsRefusedInsteadOfFindingNothing(): void
    {
        $definition = (string) $this->scalar("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_entries' AND COLUMN_NAME='source_type'", []);
        preg_match_all("/'([^']+)'/", $definition, $kinds);
        self::assertContains('manual', $kinds[1]);
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => [...$kinds[1], 'internal_document']]));
        self::assertSame(200, $status, json_encode($preview));
        foreach ([['neexistuje'], 'invoice', [['invoice']]] as $invalid) {
            [$status, $error] = $this->http('POST', '/source-classification/preview', $this->body(['source_types' => $invalid]));
            self::assertSame(400, $status, json_encode($error));
            self::assertSame('invalid_input', $error['error']['code']);
        }
    }

    /** Vlastníci zápisů stránky se dohledávají celým klíčem indexu; čtení neroste s počtem zápisů firmy. */
    public function testOwnersOfPageDoNotReadAllEntriesOfTheCompany(): void
    {
        $entries = $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at)
            SELECT ?,?,'2025-02-01','manual','Syntetický zápis',NOW() FROM seq_1_to_5000");
        $documents = $this->pdo->prepare("INSERT INTO internal_documents(supplier_id,document_no,document_date,entry_date,title,status,journal_entry_id)
            SELECT supplier_id,CONCAT('ID-',id),entry_date,entry_date,'Syntetický interní doklad','posted',id FROM journal_entries e
             WHERE supplier_id=? AND id%4=0 AND NOT EXISTS (SELECT 1 FROM internal_documents d WHERE d.supplier_id=e.supplier_id AND d.journal_entry_id=e.id)");
        // Zápis id%4=1 opravuje dvojici předchozího dokladu, id%4=2 stornuje tento opravný zápis, id%4=3 doklad nemá.
        $pairs = $this->pdo->prepare('INSERT IGNORE INTO journal_pair_reversals(supplier_id,entry_id,pair_no,reversal_entry_id,reversal_pair_no)
            SELECT o.supplier_id,o.id,1,r.id,1 FROM journal_entries o JOIN journal_entries r ON r.supplier_id=o.supplier_id AND r.id=o.id+1 WHERE o.supplier_id=? AND o.id%4=0');
        $reversals = $this->pdo->prepare('UPDATE journal_entries r JOIN journal_entries s ON s.supplier_id=r.supplier_id AND s.id=r.id+1
            SET r.reversed_by=s.id WHERE r.supplier_id=? AND r.id%4=1 AND r.reversed_by IS NULL');
        $partners = $this->pdo->prepare('UPDATE internal_documents SET partner_id=' . $this->partner('Syntetický partner B') . ' WHERE supplier_id=? AND journal_entry_id%8=0');
        // Z ostatních zápisů má každý pátý skupinu zaúčtování, odpojený odkaz s historií a předpis ostatní položky.
        $item = $this->document('other_item', $this->partner('Syntetický partner A'));
        $others = array_map($this->pdo->prepare(...), [
            "INSERT IGNORE INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id) SELECT supplier_id,'invoice',id,id FROM journal_entries WHERE supplier_id=? AND id%20=3",
            "UPDATE journal_entries SET source_type='invoice',source_id=id WHERE supplier_id=? AND id%20=7 AND source_type='manual'",
            "UPDATE journal_entries SET source_id=NULL WHERE supplier_id=? AND id%20=7",
            "INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount)
                SELECT e.supplier_id,e.id,n.seq,IF(n.seq=1,{$this->accounts['518']},{$this->accounts['221']}),IF(n.seq=1,'debit','credit'),100 FROM journal_entries e JOIN seq_1_to_2 n
                 WHERE e.supplier_id=? AND e.id%20=11 AND NOT EXISTS (SELECT 1 FROM journal_entry_lines l WHERE l.entry_id=e.id)",
            "INSERT IGNORE INTO journal_settlement_allocations(supplier_id,entry_id,line_no,account_id,side,doc_type,doc_id,amount,kind)
                SELECT supplier_id,id,2,{$this->accounts['221']},'credit','other_item',{$item},100,'origin' FROM journal_entries WHERE supplier_id=? AND id%20=11",
        ]);
        $page = $this->pdo->prepare('SELECT id, source_type, source_id FROM journal_entries WHERE supplier_id=? ORDER BY id DESC LIMIT 100, 500');
        $reads = fn (): int => (int) array_sum(array_column($this->pdo->query("SHOW SESSION STATUS LIKE 'Handler_read_%'")->fetchAll(PDO::FETCH_NUM), 1));
        $documentsRepository = new \MyInvoice\Repository\JournalEntryDocuments($this->db);
        $used = [];
        foreach ([5000, 10000] as $size) {
            $entries->execute([$this->supplier, $this->period]);
            foreach ([$documents, $partners, $pairs, $reversals, ...$others] as $statement) $statement->execute([$this->supplier]);
            $page->execute([$this->supplier]);
            $sources = $page->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            // Interní doklad, oprava dvojice a její storno, skupina zaúčtování, odpojený zápis a ostatní položka;
            // s partnerem jen polovina interních dokladů.
            foreach ([450, 264] as $withPartner => $expected) {
                $before = $reads();
                $owners = $documentsRepository->owners($this->supplier, $sources, (bool) $withPartner);
                $used[$withPartner][$size] = $reads() - $before;
                self::assertEqualsWithDelta($expected, count($owners), $withPartner * 6);
            }
        }
        foreach ($used as $counts) {
            self::assertLessThan(1.2 * $counts[5000], $counts[10000], 'Práce databáze odpovídá stránce, ne deníku firmy: ' . json_encode($used));
        }
        $foreign = (int) $this->scalar('SELECT MIN(id) FROM supplier WHERE id<>?', [$this->supplier]);
        foreach ([false, true] as $withPartner) self::assertSame([], $documentsRepository->owners($foreign, $sources, $withPartner), 'Zápisy jiné firmy.');
    }

    public function testClosedPeriodIsRefusedWithReasonAndNothingChanges(): void
    {
        $entry = $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        [, $preview] = $this->http('POST', '/source-classification/preview', $this->body());
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        [$status, $closed] = $this->http('POST', '/source-classification/preview', $this->body());
        self::assertSame(200, $status);
        self::assertSame('period_not_open', $closed['blocked']['code'], 'Náhled řekne, proč rozhodnutí nepůjde provést.');
        [$status, $error] = $this->http('POST', '/source-classification', $this->body() + ['plan_hash' => $preview['plan_hash'], 'reason' => 'x', 'confirm' => true]);
        self::assertSame(409, $status);
        self::assertSame('period_not_open', $error['error']['code']);
        self::assertSame([], $this->assignments($entry));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM nonprofit_source_classification_batches WHERE supplier_id=?', [$this->supplier]));
    }

    public function testSessionOnlyAndNeedsAccountingWrite(): void
    {
        $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        [$status, $body] = $this->http('POST', '/source-classification/preview', $this->body(), auth: 'bearer');
        self::assertSame(403, $status);
        self::assertSame('nonprofit_tax_session_only', $body['error']['code']);
        [$status] = $this->http('POST', '/source-classification/preview', $this->body(), ['accounting' => 1]);
        self::assertSame(403, $status, 'Čtení účetnictví nestačí.');
        $middleware = new \ReflectionClassConstant(\MyInvoice\Middleware\ApiScopeMiddleware::class, 'BEARER_SESSION_ONLY');
        self::assertNotEmpty(array_filter($middleware->getValue(), fn (string $pattern): bool =>
            preg_match($pattern, '/api/accounting/periods/' . $this->period . '/nonprofit-tax/source-classification') === 1));
        foreach (['/source-classification', '/source-classification/preview'] as $path) {
            $policy = (new \MyInvoice\Security\RoutePermissionMap())->match('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-tax' . $path);
            self::assertSame(['accounting', \MyInvoice\Security\AccessLevel::WRITE], [$policy?->key, $policy?->minimum], $path);
        }
    }

    public function testDeriveModeFillsActivityFromCostCenterImplications(): void
    {
        $dimensions = $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionService::class);
        $center = $dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $hc = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'HC', 'name' => 'Hlavní'], $this->actor)['id'];
        $vc = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'VC', 'name' => 'Vedlejší'], $this->actor)['id'];
        $none = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'XX', 'name' => 'Bez implikace'], $this->actor)['id'];
        [$status, $error] = $this->http('POST', '/source-classification/preview', ['filter' => [], 'values' => [], 'mode' => 'derive']);
        self::assertSame(422, $status, 'Bez implikací není z čeho odvodit.');
        self::assertSame('nonprofit_source_classification_no_implications', $error['error']['code']);

        $implications = $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionImplicationService::class);
        $main = $this->catalog['activity']['values']['main'];
        $economic = $this->catalog['activity']['values']['economic'];
        $implications->set($this->supplier, $hc, $main, $this->actor);
        $implications->set($this->supplier, $vc, $economic, $this->actor);

        $single = $this->entry('2025-02-01', '518', 'debit', 'manual', []);
        $this->lineDimension($single, $center, $vc);
        $split = $this->entry('2025-03-01', '518', 'debit', 'manual', []);
        foreach ([$hc, $vc] as $value) {
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimension_splits(supplier_id,line_id,dimension_type_id,dimension_value_id,share) VALUES(?,?,?,?,0.5)')
                ->execute([$this->supplier, $this->line($split), $center, $value]);
        }
        $without = $this->entry('2025-04-01', '518', 'debit', 'manual', []);
        $this->lineDimension($without, $center, $none);

        $body = ['filter' => [], 'values' => [], 'mode' => 'derive'];
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        self::assertSame(['set' => 2, 'replace' => 0, 'document' => 0, 'from_rule' => 0, 'derived' => 2, 'kept' => 1], $preview['by_axis']['activity']);
        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Odvození ze střediska', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame(2, $result['changed_lines']);

        $assigned = $this->assignments($single)['activity'];
        self::assertSame([$economic, 'derived', 'j6_bulk:' . $result['batch_id'] . ':implication:' . $vc],
            [(int) $assigned['dimension_value_id'], $assigned['assignment_origin'], $assigned['assignment_origin_ref']]);
        $stmt = $this->pdo->prepare('SELECT dimension_value_id, share, assignment_origin FROM journal_entry_line_dimension_splits WHERE line_id=? AND dimension_type_id=? ORDER BY dimension_value_id');
        $stmt->execute([$this->line($split), $this->catalog['activity']['id']]);
        self::assertSame([[$main, 0.5, 'derived'], [$economic, 0.5, 'derived']],
            array_map(static fn (array $r): array => [(int) $r['dimension_value_id'], round((float) $r['share'], 6), $r['assignment_origin']], $stmt->fetchAll(PDO::FETCH_ASSOC)));
        self::assertSame([], array_intersect_key($this->assignments($without), ['activity' => true]), 'Středisko bez implikace zůstane k rozhodnutí.');
    }

    public function testOnePreviewFillsKindFromCostCenterAndSuggestsRegimeByAccount(): void
    {
        $dimensions = $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionService::class);
        $center = $dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $camp = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'TABOR', 'name' => 'Tábor'], $this->actor)['id'];
        $club = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'KLUB', 'name' => 'Klub'], $this->actor)['id'];
        $kindType = $this->catalog['activity_kind']['id'];
        $campKind = (int) $dimensions->createValue($this->supplier, $kindType, ['code' => 'TABOR', 'name' => 'Tábor'], $this->actor)['id'];
        foreach (['682' => 'revenue', '691' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $main = ['activity' => ['main', 'explicit']];
        $gift = $this->entry('2025-02-01', '682', 'credit', 'bank', $main);
        $this->lineDimension($gift, $center, $camp);
        $grant = $this->entry('2025-02-02', '691', 'credit', 'bank', $main);
        $fee = $this->entry('2025-02-03', '602', 'credit', 'invoice', $main);
        $rent = $this->entry('2025-02-04', '602', 'credit', 'invoice', ['activity' => ['economic', 'explicit']]);
        // Převzatá hospodářská činnost bez původu: doloží se a hlavní ji nepřepíše.
        $history = $this->entry('2025-02-05', '602', 'credit', 'manual', ['activity' => ['economic', 'unknown']]);
        $split = $this->entry('2025-03-01', '518', 'debit', 'manual', $main);
        foreach ([[$camp, 0.4], [$club, 0.6]] as [$value, $share]) {
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimension_splits(supplier_id,line_id,dimension_type_id,dimension_value_id,share) VALUES(?,?,?,?,?)')
                ->execute([$this->supplier, $this->line($split), $center, $value, $share]);
        }
        $regimes = $this->catalog['tax_regime']['values'];
        $body = ['filter' => [], 'mode' => 'values', 'kind_from' => [$camp => $campKind, $club => $this->kind], 'suggest_regime' => true, 'keep_existing' => true,
            'values' => ['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind, 'tax_regime' => $regimes['out_of_scope']]];

        // Cizí nebo systémová hodnota druh činnosti neurčí.
        foreach ([[$this->kind => $campKind], [$camp => $regimes['subject']], [999999999 => $campKind]] as $wrong) {
            self::assertSame(422, $this->http('POST', '/source-classification/preview', ['kind_from' => $wrong] + $body)[0]);
        }
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        self::assertSame(['set' => 5, 'replace' => 0, 'document' => 0, 'from_rule' => 0, 'derived' => 1, 'kept' => 1], $preview['by_axis']['activity_kind']);
        self::assertSame(['set' => 6, 'replace' => 0, 'document' => 0, 'from_rule' => 0, 'derived' => 4, 'kept' => 0], $preview['by_axis']['tax_regime']);
        self::assertSame(['set' => 0, 'replace' => 0, 'document' => 1, 'from_rule' => 0, 'derived' => 0, 'kept' => 0], $preview['by_axis']['activity']);
        $confirm = ['plan_hash' => $preview['plan_hash'], 'reason' => 'Členění podle středisek', 'confirm' => true];
        self::assertSame(409, $this->http('POST', '/source-classification', ['suggest_regime' => false] + $confirm + $body)[0], 'Jiná volba než v náhledu se neprovede.');
        [$status, $result] = $this->http('POST', '/source-classification', $confirm + $body);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame([6, 0], [$result['changed_lines'], $result['skipped_lines']]);
        self::assertSame(1, $this->findingLines(), 'Zbyde jen řádek rozdělený mezi dva druhy, ten patří do společné alokace.');

        foreach ([[$gift, $campKind, 'exempt'], [$grant, $this->kind, 'out_of_scope'], [$fee, $this->kind, 'out_of_scope'], [$rent, $this->kind, 'subject'], [$history, $this->kind, 'subject']] as [$entry, $kind, $regime]) {
            $assigned = $this->assignments($entry);
            self::assertSame([$kind, $regimes[$regime]], [(int) $assigned['activity_kind']['dimension_value_id'], (int) $assigned['tax_regime']['dimension_value_id']]);
            self::assertSame(['explicit', 'j6_bulk:' . $result['batch_id']], [$assigned['activity_kind']['assignment_origin'], $assigned['activity_kind']['assignment_origin_ref']]);
        }
        self::assertArrayNotHasKey('activity_kind', $this->assignments($split));
        self::assertSame([$this->catalog['activity']['values']['economic'], 'explicit'],
            [(int) $this->assignments($history)['activity']['dimension_value_id'], $this->assignments($history)['activity']['assignment_origin']]);
        $stored = json_decode((string) $this->scalar('SELECT assignments FROM nonprofit_source_classification_batches WHERE id=?', [$result['batch_id']]), true);
        self::assertSame([$camp => $campKind, $club => $this->kind], $stored['kind_from']);
        self::assertTrue($stored['suggest_regime']);
    }

    /** @return array<string,mixed> */
    private function body(array $filter = []): array
    {
        return ['filter' => $filter, 'values' => ['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
            'tax_regime' => $this->catalog['tax_regime']['values']['subject']]];
    }

    private function findingLines(): int
    {
        return $this->container->get(J6SourceFindingService::class)->summary($this->supplier, $this->period)['line_count'];
    }

    /**
     * Zaúčtovaný zápis: výsledkový řádek + 221. $axes = osa => [sémantický klíč nebo null pro druh činnosti, původ].
     *
     * @param array<string,array{0:?string,1:string}> $axes
     */
    private function entry(string $date, string $account, string $side, string $source, array $axes): int
    {
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,?,?,?,NOW())')
            ->execute([$this->supplier, $this->period, $date, $source, 'Syntetický zápis']);
        $entry = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,1,?,?,100),(?,?,2,?,?,100)')
            ->execute([$this->supplier, $entry, $this->accounts[$account], $side, $this->supplier, $entry, $this->accounts['221'], $side === 'debit' ? 'credit' : 'debit']);
        $line = (int) $this->scalar('SELECT id FROM journal_entry_lines WHERE entry_id=? AND line_no=1', [$entry]);
        foreach ($axes as $axis => [$semantic, $origin]) {
            $value = $semantic === null ? $this->kind : $this->catalog[$axis]['values'][$semantic];
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,?)')
                ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value, $origin]);
        }
        return $entry;
    }

    private function partner(string $name): int
    {
        $columns = $this->pdo->query('SELECT currency_default_id, country_id FROM clients LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $columns += ['currency_default_id' => (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn(),
            'country_id' => (int) $this->pdo->query('SELECT id FROM countries ORDER BY id LIMIT 1')->fetchColumn()];
        $this->pdo->prepare('INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,currency_default_id) VALUES(?,?,?,?,?,?,?)')
            ->execute([$this->supplier, $name, 'Syntetická 1', 'Město', '10000', $columns['country_id'], $columns['currency_default_id']]);
        return (int) $this->pdo->lastInsertId();
    }

    private function document(string $source, int $partner): int
    {
        if ($source === 'purchase_invoice') return $this->purchaseInvoice($partner, 'SYN-' . bin2hex(random_bytes(4)));
        if ($source === 'invoice') {
            $this->pdo->prepare("INSERT INTO invoices(supplier_id,client_id,invoice_type,issue_date,due_date,currency_id)
                SELECT supplier_id,id,'invoice','2024-11-01','2024-11-15',currency_default_id FROM clients WHERE id=?")->execute([$partner]);
        } else {
            $this->pdo->prepare("INSERT INTO other_items(supplier_id,partner_id,side,title,issued_on,due_on,amount)
                SELECT supplier_id,id,'payable','Syntetický závazek','2024-11-01','2024-11-15',100 FROM clients WHERE id=?")->execute([$partner]);
        }
        return (int) $this->pdo->lastInsertId();
    }

    private function purchaseInvoice(int $vendor, string $number): int
    {
        $currency = (int) $this->scalar('SELECT currency_default_id FROM clients WHERE id=?', [$vendor]);
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,varsymbol,document_kind,issue_date,tax_date,due_date,received_at,currency_id,vendor_snapshot,created_by,status)
            VALUES(?,?,?,?,'invoice','2025-02-01','2025-02-01','2025-02-15','2025-02-01',?,'{}',?,'booked')")->execute([$this->supplier, $vendor, $number, $number, $currency, $this->actor]);
        return (int) $this->pdo->lastInsertId();
    }

    private function internalDocument(string $number, int $entry, ?int $reversal = null): void
    {
        $this->pdo->prepare('INSERT INTO internal_documents(supplier_id,document_no,document_date,entry_date,title,status,journal_entry_id,reversal_entry_id)
            SELECT supplier_id,?,entry_date,entry_date,?,?,id,? FROM journal_entries WHERE supplier_id=? AND id=?')
            ->execute([$number, 'Syntetický interní doklad', $reversal === null ? 'posted' : 'reversed', $reversal, $this->supplier, $entry]);
    }

    /** @return array<string,array<string,mixed>> osa => přiřazení výsledkového řádku zápisu */
    private function assignments(int $entry): array
    {
        $stmt = $this->pdo->prepare('SELECT t.system_key, d.dimension_value_id, d.assignment_origin, d.assignment_origin_ref FROM journal_entry_lines l
            JOIN journal_entry_line_dimensions d ON d.line_id=l.id JOIN dimension_types t ON t.id=d.dimension_type_id
            WHERE l.entry_id=? AND l.line_no=1 AND t.system_key IS NOT NULL');
        $stmt->execute([$entry]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'system_key');
    }

    private function line(int $entry): int
    {
        return (int) $this->scalar('SELECT id FROM journal_entry_lines WHERE entry_id=? AND line_no=1', [$entry]);
    }

    private function lineDimension(int $entry, int $typeId, int $valueId): void
    {
        $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id) VALUES(?,?,?,?)')
            ->execute([$this->supplier, $this->line($entry), $typeId, $valueId]);
    }

    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function http(string $method, string $path, array $body = [], array $permissions = ['accounting' => 2], string $auth = 'session'): array
    {
        $app = \Slim\Factory\AppFactory::create(new \Slim\Psr7\Factory\ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($app);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest($method, '/api/accounting/periods/' . $this->period . '/nonprofit-tax' . $path)
            ->withParsedBody($body)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(125, 'Synthetic classification', 'staff', true, $permissions))
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier);
        $response = $app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
