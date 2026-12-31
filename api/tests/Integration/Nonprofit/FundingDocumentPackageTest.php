<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Action\Accounting\JournalDocumentPackageAction;
use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\ImportJobRepository;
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
use MyInvoice\Service\Accounting\DocumentJournalPurge;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentListService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentPackageSource;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\SyntheticPdf;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Smalot\PdfParser\Parser;

/**
 * Balíček podkladů ze zdroje v Grantech (#356, práce E). Obsah soupisky zdroje testuje
 * FundingDocumentListTest, balení souborů z Deníku JournalDocumentPackageTest; tady je jen to,
 * co balíčku přidává zdroj. Potvrzený zdroj má plný tok ve FundingNativeTest.
 */
#[Group('integration')]
final class FundingDocumentPackageTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const ALL = ['accounting' => 1, 'documents' => 1, 'purchase_invoices' => 1, 'invoices' => 1];
    private const REVIEW = 'Náklady zdroje ke kontrole (do částky K doložení se nepočítají, důvod uvádí sloupec „K ověření“)';
    private const TO_CHECK = 'Doklady k ověření ve sloupci „K ověření“ soupisky';
    private const ORIGIN_GONE = 'Společná alokace: původní zápis dokladu už v Deníku není';
    private const UNRESOLVED = 'Společná alokace: původní doklad nejde z uloženého plánu určit, dohledejte ho ručně';
    private const NO_ENTRY = 'Některý účetní zápis dokladu už v Deníku není (jeho přílohy přiložit nejde)';

    private \DI\Container $c;
    private PDO $pdo;
    private FundingWorkService $work;
    private JournalDocumentPackageService $service;
    private ImportJobRepository $jobs;
    private JournalDocumentPackageAction $action;
    private int $supplier;
    private int $period;
    private int $seed;
    private int $currency;
    private int $actor;
    private int $role;
    private int $provider;
    /** @var array<string,int> */
    private array $accounts = [];
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->c = Bootstrap::buildContainer();
        $this->pdo = $this->c->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $this->pdo->beginTransaction();
        $this->seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $this->work = $this->c->get(FundingWorkService::class);
        $this->service = $this->c->get(JournalDocumentPackageService::class);
        $this->jobs = $this->c->get(ImportJobRepository::class);
        $this->action = new JournalDocumentPackageAction($this->jobs, $this->service, $this->c->get(Connection::class),
            $this->c->get(ActivityLogger::class), $this->c->get(IpMatcher::class), $this->c->get(FundingDocumentPackageSource::class),
            static function (int $jobId): void {});
        $this->company();
        // Vlastní uživatel s rolí: worker ověřuje jeho skutečná práva v databázi, ne práva z požadavku.
        $this->pdo->exec("INSERT INTO roles (name, role_type) VALUES ('Synthetic package " . uniqid() . "', 'staff')");
        $this->role = (int) $this->pdo->lastInsertId();
        foreach (self::ALL as $key => $level) {
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, ?, ?)')->execute([$this->role, $key, $level]);
        }
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role, role_id) VALUES (?, 'x', 'Synthetic accountant', 'accountant', ?)")
            ->execute(['package-' . uniqid() . '@example.invalid', $this->role]);
        $this->actor = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->actor, $this->supplier]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) @unlink($file);
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** E1: faktura rozdělená mezi dva zdroje, každý balíček má svou částku a celý originál. */
    public function testTwoSourcesOfOneInvoiceGetTheirAmountAndTheWholeOriginal(): void
    {
        [$invoice, , $cost] = $this->cost('PF-1', 12000);
        $this->pdf($invoice, '%PDF-1.4 synthetic original');
        $a = $this->source('Synthetic grant A');
        $b = $this->source('Synthetic grant B');
        $this->allocate($a, [$cost => 700000]);
        $this->allocate($b, [$cost => 500000]);

        foreach ([[$a, 7000.0, 'a'], [$b, 5000.0, 'b']] as [$source, $amount, $slug]) {
            $started = $this->start($source);
            self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
            self::assertSame(1, $this->json($started)['documents']);
            [$job, $sheet, $checks, $entries] = $this->finish((int) $this->json($started)['job_id']);
            self::assertStringStartsWith('podklady-synthetic-grant-' . $slug . '-', (string) $job['result_name']);
            self::assertSame('Soupiska dokladů zdroje', $sheet->getCell('A1')->getValue());
            self::assertSame(['PF-1', 12000.0, $amount], [$sheet->getCell('C11')->getValue(), (float) $sheet->getCell('M11')->getValue(), (float) $sheet->getCell('O11')->getValue()]);
            $originals = array_filter($entries, static fn (string $content, string $name): bool => str_starts_with($name, '0001-PF-1/'), ARRAY_FILTER_USE_BOTH);
            self::assertSame(['%PDF-1.4 synthetic original'], array_values($originals));
            self::assertSame([0, 0], [$checks[self::REVIEW], $checks[self::NO_ENTRY]]);
            self::assertSame([], array_filter(array_keys($checks), static fn (string $k): bool => str_contains($k, 'filtru')), 'Zdroj nemá filtr Deníku.');
        }
        $audit = $this->pdo->prepare("SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'report.accounting_export' ORDER BY id DESC LIMIT 1");
        $audit->execute([$this->supplier]);
        self::assertSame(['report' => 'nonprofit_funding_document_package', 'basis' => 'work', 'period_id' => $this->period, 'source_id' => $b, 'format' => 'zip', 'documents' => 1],
            json_decode((string) $audit->fetchColumn(), true));
    }

    /** Zdroj z dimenzí (#403): originál dobropisu z dalšího roku je v balíčku, jakmile ho vypořádání promítne do částky. */
    public function testLaterCorrectionOfADimensionSourceIsAttached(): void
    {
        $later = $this->c->get(AccountingPeriodRepository::class)->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        $this->pdo->prepare("INSERT INTO dimension_types(supplier_id, code, name) VALUES (?, 'syn_akce', 'Synthetic action')")->execute([$this->supplier]);
        $type = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, 'A', 'Synthetic A')")->execute([$type, $this->supplier]);
        $value = (int) $this->pdo->lastInsertId();
        $tag = $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id, line_id, dimension_type_id, dimension_value_id, assignment_origin) VALUES (?, ?, ?, ?, 'explicit')");
        [$invoice, , $cost] = $this->cost('PF-1', 1000);
        $tag->execute([$this->supplier, $cost, $type, $value]);
        [$note, $noteEntry, $noteLine] = $this->cost('DB-1', 400);
        $tag->execute([$this->supplier, $noteLine, $type, $value]);
        $this->pdo->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note', parent_purchase_invoice_id = ? WHERE id = ?")->execute([$invoice, $note]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET side = IF(side = 'debit', 'credit', 'debit') WHERE entry_id = ?")->execute([$noteEntry]);
        $this->pdo->prepare("UPDATE journal_entries SET entry_date = '2027-02-01', period_id = ? WHERE id = ?")->execute([$later, $noteEntry]);
        $this->pdf($invoice, '%PDF-1.4 synthetic original');
        $this->pdf($note, '%PDF-1.4 synthetic correction');
        $source = $this->work->create($this->supplier, $this->period, ['provider_id' => $this->provider, 'kind' => 'operating_grant', 'title' => 'Synthetic grant', 'contract_ref' => 'SYN-1', 'budget_cents' => 2000000,
            'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null, 'conditions' => ['action' => [['type_id' => $type, 'value_id' => $value]], 'funded' => []]], $this->actor)['source']['id'];
        $originals = function () use ($source): array {
            [, $sheet, , $entries] = $this->finish((int) $this->json($this->start($source))['job_id']);
            $amounts = [];
            foreach ([11, 12] as $row) if (in_array($sheet->getCell('C' . $row)->getValue(), ['PF-1', 'DB-1'], true)) $amounts[$sheet->getCell('C' . $row)->getValue()] = (float) $sheet->getCell('O' . $row)->getValue();
            return [$amounts, array_values(array_filter($entries, static fn(string $content): bool => str_starts_with($content, '%PDF')))];
        };
        self::assertSame([['PF-1' => 1000.0], ['%PDF-1.4 synthetic original']], $originals());
        $group = $this->work->detail($this->supplier, $this->period, $source)['groups'][0];
        $this->work->saveSettlement($this->supplier, $this->period, $source, ['document_key' => $group['document_key'], 'account_id' => $group['account_id'], 'amount_cents' => 60000, 'later_cents' => $group['later_cents'], 'reason' => 'Synthetic', 'expected_version' => null], $this->actor);
        self::assertSame([['PF-1' => 600.0, 'DB-1' => 0.0], ['%PDF-1.4 synthetic original', '%PDF-1.4 synthetic correction']], $originals());
    }

    /** E8 a E11: dvě úhrady faktury rozdělené mezi zdroje nezdvojí její podíl; volby fungují jako v Deníku, bez práv jen částky. */
    public function testPaymentsAndAccountingDocumentOfASplitInvoice(): void
    {
        $this->pdo->prepare("INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, 'bank', 1)")->execute([$this->role]);
        [$invoice, , $cost] = $this->cost('PF-17', 12000);
        $this->pdf($invoice, '%PDF-1.4 whole invoice');
        foreach ([4000, 8000] as $amount) $this->bankPayment($invoice, $amount);
        $a = $this->source('Synthetic grant A');
        $b = $this->source('Synthetic grant B');
        $this->allocate($a, [$cost => 700000]);
        $this->allocate($b, [$cost => 500000]);
        $body = ['include_payments' => true, 'include_accounting_document' => true];
        $full = self::ALL + ['bank' => 1];

        foreach ([[$a, 7000.0], [$b, 5000.0]] as [$source, $amount]) {
            [, $sheet, , $entries] = $this->finish((int) $this->json($this->start($source, $this->request('POST', $full)->withParsedBody($body)))['job_id']);
            self::assertSame(['PF-17', $amount, null], [$sheet->getCell('C11')->getValue(), (float) $sheet->getCell('O11')->getValue(), $sheet->getCell('C12')->getValue()]);
            self::assertSame(['%PDF-1.4 proof 4000', '%PDF-1.4 proof 8000'],
                [$entries['0001-PF-17/uhrady/proof-4000.pdf'] ?? null, $entries['0001-PF-17/uhrady/proof-8000.pdf'] ?? null]);
            self::assertContains('%PDF-1.4 whole invoice', $entries);
            self::assertStringStartsWith('%PDF', $entries['0001-PF-17/ucetni-doklad.pdf'] ?? '');
        }

        [, $sheet, , $entries] = $this->finish((int) $this->json($this->start($a, $this->request('POST', ['accounting' => 1])->withParsedBody($body)))['job_id']);
        self::assertSame(7000.0, (float) $sheet->getCell('O11')->getValue());
        self::assertSame(['soupiska.xlsx'], array_keys($entries));
        self::assertStringNotContainsString('proof-', json_encode($sheet->toArray()));
    }

    /** Sloučené PDF z Grantů má na titulní straně zdroj a u dokladu jeho podíl. */
    public function testMergedPdfOfTheSource(): void
    {
        [$invoice, , $cost] = $this->cost('PF-18', 12000);
        $this->pdf($invoice, SyntheticPdf::build(['WHOLE INVOICE']));
        $source = $this->source('Synthetic grant A');
        $this->allocate($source, [$cost => 700000]);
        [, , , $entries] = $this->finish((int) $this->json($this->start($source, $this->request('POST')->withParsedBody(['merged_pdf' => true])))['job_id']);
        $pages = array_map(static fn ($page): string => (string) preg_replace('/\s+/u', ' ', $page->getText()), (new Parser())->parseContent($entries['podklady.pdf'])->getPages());
        self::assertCount(3, $pages);
        self::assertStringContainsString('Synthetic grant A', $pages[0]);
        self::assertStringContainsString('1. 1. 2026', $pages[0]);
        self::assertStringContainsString('7 000,00 Kč', $pages[1]);
        self::assertStringContainsString('WHOLE INVOICE', $pages[2]);
    }

    /** E3 a E4: úloha nese jen zdroj; změny po spuštění jsou v balíčku i v kontrolním seznamu. */
    public function testWorkerReadsTheCurrentLinksAndListsThoseToReview(): void
    {
        [, , $kept] = $this->cost('PF-2', 800);
        [$removedInvoice, $removedEntry, $removed] = $this->cost('PF-3', 300);
        [, $reversedEntry, $reversed] = $this->cost('PF-4', 200);
        [, , $added] = $this->cost('PF-5', 100);
        [$manualEntry, [$manual]] = $this->post(['manual', null], [['518', 'debit', 50], ['221', 'credit', 50]]);
        $this->pdf($removedInvoice, '%PDF-1.4 removed entry');
        $source = $this->source();
        $this->allocate($source, [$kept => 80000, $removed => 30000, $reversed => 20000, $manual => 5000]);
        $id = (int) $this->json($this->start($source))['job_id'];
        $params = $this->jobs->find($id, $this->supplier)['params'];
        self::assertSame(['basis' => 'work', 'period_id' => $this->period, 'source_id' => $source, 'title' => 'Synthetic grant', 'period_from' => '2026-01-01', 'period_to' => '2026-12-31'], $params['funding']);
        self::assertStringNotContainsString('PF-', json_encode($params), 'Úloha neukládá výsledný seznam.');

        $this->allocate($source, [$added => 10000]);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id IN (?, ?)')->execute([$removedEntry, $manualEntry]);
        $this->c->get(PostingService::class)->reverse($this->supplier, $reversedEntry, ['entry_date' => '2026-06-30', 'user_id' => $this->actor, 'posted_by' => $this->actor]);

        [, $sheet, $checks, $entries] = $this->finish($id);
        $rows = [];
        for ($r = 11; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $rows[(string) $sheet->getCell('C' . $r)->getValue()] = [(float) $sheet->getCell('O' . $r)->getValue(), (float) $sheet->getCell('P' . $r)->getValue()];
        }
        self::assertCount(5, $rows, 'Vazba bez zápisu ani dokladu nesmí zmizet.');
        self::assertSame([[800.0, 0.0], [0.0, 300.0], [0.0, 200.0], [100.0, 0.0]], [$rows['PF-2'], $rows['PF-3'], $rows['PF-4'], $rows['PF-5']]);
        self::assertStringContainsString('Stav: některé vazby vyžadují kontrolu · Vytvořeno: ' . date('d.m.Y'), (string) $sheet->getCell('A7')->getValue());
        self::assertSame([3, 2], [$checks[self::REVIEW], $checks[self::NO_ENTRY]]);
        self::assertContains('%PDF-1.4 removed entry', $entries, 'Doklad zůstal, jen jeho zápis už v Deníku není.');
    }

    /** E5: zdroj zrušený nebo vyprázdněný mezi spuštěním a během skončí hláškou a bez souboru. */
    #[DataProvider('vanished')]
    public function testVanishedSourceFailsWithAReason(string $how, string $message): void
    {
        [, , $cost] = $this->cost('PF-6', 100);
        $source = $this->source();
        $this->allocate($source, [$cost => 10000]);
        $id = (int) $this->json($this->start($source))['job_id'];
        $detail = $this->work->detail($this->supplier, $this->period, $source);
        $this->work->removeAllocation($this->supplier, $this->period, $detail['allocations'][0]['id'], 1, 'Synthetic reason', $this->actor);
        if ($how === 'cancelled') $this->work->cancel($this->supplier, $this->period, $source, $this->work->detail($this->supplier, $this->period, $source)['source']['row_version'], 'Synthetic reason', $this->actor);
        if ($how === 'missing') $this->pdo->prepare("UPDATE import_jobs SET params = JSON_SET(params, '$.funding.source_id', 999999999) WHERE id = ?")->execute([$id]);
        $this->assertFailed($id, $message);
    }

    /** @return array<string,array{string,string}> */
    public static function vanished(): array
    {
        return [
            'zrušený' => ['cancelled', 'Zdroj je zrušený, podklady k vyúčtování k němu nejde připravit.'],
            'prázdný' => ['empty', 'Zdroj nemá přiřazený žádný doklad.'],
            'neexistuje' => ['missing', 'Zdroj nebyl nalezen.'],
        ];
    }

    /** E6: worker znovu ověří uživatele, firmu, rámec 504 i uložené přístupy. */
    #[DataProvider('lostRights')]
    public function testLostRightsStopTheWorker(string $sql, string $id, string $message = 'Od spuštění balíčku se změnila vaše oprávnění k podkladům. Připravte balíček znovu.'): void
    {
        [, , $cost] = $this->cost('PF-7', 100);
        $source = $this->source();
        $this->allocate($source, [$cost => 10000]);
        $job = (int) $this->json($this->start($source))['job_id'];
        $this->pdo->prepare($sql)->execute([$this->{$id}]);
        $this->assertFailed($job, $message);
    }

    /** E6: přístup ke Grantům dává i právní forma bez rámce 504; po její změně platí stejná hláška. */
    public function testLosingTheNonprofitLegalFormStopsTheWorker(): void
    {
        [, , $cost] = $this->cost('PF-16', 100);
        $source = $this->source();
        $this->allocate($source, [$cost => 10000]);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?")->execute([$this->supplier]);
        $this->pdo->prepare("UPDATE supplier SET legal_form = '706' WHERE id = ?")->execute([$this->supplier]);
        self::assertTrue($this->c->get(FundingDocumentPackageSource::class)->availableFor($this->supplier));
        $job = (int) $this->json($this->start($source))['job_id'];
        $this->pdo->prepare("UPDATE supplier SET legal_form = '112' WHERE id = ?")->execute([$this->supplier]);
        $this->assertFailed($job, self::lostRights()['mimo 504'][2]);
    }

    /** @return array<string,array{0:string,1:string,2?:string}> */
    public static function lostRights(): array
    {
        return [
            'neaktivní uživatel' => ['UPDATE users SET is_active = 0 WHERE id = ?', 'actor'],
            'bez firmy'          => ['DELETE FROM user_suppliers WHERE user_id = ?', 'actor'],
            'bez účetnictví'     => ["DELETE FROM role_permissions WHERE permission_key = 'accounting' AND role_id = ?", 'role'],
            'bez dokumentů'      => ["DELETE FROM role_permissions WHERE permission_key = 'documents' AND role_id = ?", 'role'],
            'mimo 504'           => ["UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?", 'supplier',
                'Firma už nemá přístup ke Grantům, podklady zdroje proto nejde připravit. Agenda je jen pro nevýdělečné organizace a firmy účtující podle vyhlášky 504/2002 Sb.'],
        ];
    }

    /** E7: token nevidí úlohu ze zdroje na žádné společné cestě a jeho odpověď zůstává beze změny. */
    #[DataProvider('tokens')]
    public function testTokenNeverSeesASourcePackage(array $apiToken): void
    {
        [, , $cost] = $this->cost('PF-8', 100);
        $source = $this->source('Synthetic secret source');
        $this->allocate($source, [$cost => 10000]);
        $id = (int) $this->json($this->start($source))['job_id'];
        [$job] = $this->finish($id);
        $journal = $this->jobs->create($this->supplier, JournalDocumentPackageService::SOURCE, ['query' => ['date_from' => '2026-01-01']], $this->actor);
        $this->pdo->prepare("UPDATE import_jobs SET status = 'failed', finished_at = NOW() WHERE id = ?")->execute([$journal]);

        $token = fn (string $method): ServerRequestInterface => $this->request($method)->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, $apiToken);
        foreach (['status' => 'GET', 'download' => 'GET', 'cancel' => 'POST', 'delete' => 'DELETE'] as $call => $method) {
            $response = $this->action->{$call}($token($method), (new ResponseFactory())->createResponse(), ['id' => (string) $id]);
            self::assertSame(404, $response->getStatusCode(), $call);
            self::assertStringNotContainsString('secret', (string) $response->getBody(), $call);
        }
        self::assertNotNull($this->service->resultFile((string) $job['result_path']), 'Token skrytý balíček nesmaže.');
        $visible = $this->json($this->action->list($token('GET'), (new ResponseFactory())->createResponse()));
        self::assertSame([$journal], array_column($visible, 'id'));
        self::assertArrayNotHasKey('funding', $visible[0]);
        self::assertSame(403, $this->start($source, $token('POST'))->getStatusCode());

        // E9: přihlášený uživatel vidí obě úlohy; starší bez údaje je z Deníku.
        $own = array_column($this->json($this->action->list($this->request('GET'), (new ResponseFactory())->createResponse())), 'funding', 'id');
        self::assertSame(['basis' => 'work', 'title' => 'Synthetic secret source', 'period_from' => '2026-01-01', 'period_to' => '2026-12-31'], $own[$id]);
        self::assertNull($own[$journal]);

        // Plný limit i běžící úloha: hláška neprozradí zdroj a nic se nesmaže.
        $this->pdo->prepare("UPDATE import_jobs SET status = 'queued', finished_at = NULL WHERE id = ?")->execute([$id]);
        $blocked = $this->action->start($token('POST')->withParsedBody(['line_account_from' => '5', 'line_account_to' => '5']), (new ResponseFactory())->createResponse());
        self::assertSame([409, 'already_running'], [$blocked->getStatusCode(), $this->json($blocked)['error']['code']]);
        self::assertStringNotContainsString('existing_job_id', (string) $blocked->getBody());
        self::assertStringNotContainsString('#' . $id, (string) $blocked->getBody());
        self::assertStringNotContainsString('secret', (string) $blocked->getBody());
        $this->pdo->prepare("UPDATE import_jobs SET status = 'completed', finished_at = NOW() WHERE id = ?")->execute([$id]);
        for ($i = 2; $i < JournalDocumentPackageService::MAX_KEPT; $i++) {
            $extra = $this->jobs->create($this->supplier, JournalDocumentPackageService::SOURCE, [], $this->actor);
            $this->pdo->prepare("UPDATE import_jobs SET status = 'failed', finished_at = NOW() WHERE id = ?")->execute([$extra]);
        }
        $full = $this->action->start($token('POST')->withParsedBody(['line_account_from' => '5', 'line_account_to' => '5']), (new ResponseFactory())->createResponse());
        self::assertSame([409, 'too_many_packages'], [$full->getStatusCode(), $this->json($full)['error']['code']]);
        self::assertStringNotContainsString('secret', (string) $full->getBody());
        self::assertStringContainsString('jen v aplikaci', (string) $this->json($full)['error']['message']);
        $limit = $this->start($source);
        self::assertSame(409, $limit->getStatusCode(), 'Limit je společný pro Deník i zdroje.');
        $this->pdo->prepare("UPDATE import_jobs SET status = 'queued', finished_at = NULL WHERE id = ?")->execute([$id]);
        $running = $this->start($source);
        self::assertSame($id, $this->json($running)['error']['existing_job_id'] ?? $this->json($running)['existing_job_id'] ?? null, (string) $running->getBody());
        foreach ([$limit, $running] as $response) {
            $message = (string) $this->json($response)['error']['message'];
            self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), 'Odmítnutí ze zdroje má anglický překlad.');
        }
        self::assertNotNull($this->jobs->find($id, $this->supplier));
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function tokens(): array
    {
        return ['běžný' => [['scope' => 'read_write']], 's plným zápisem' => [['scope' => 'read_write', 'system_write' => true]]];
    }

    /** E6 a E7: stažení po odebrání práva nebo po odchodu z rámce 504; cizí firma a cizí zdroj. */
    public function testDownloadAndStartGuards(): void
    {
        [, , $cost] = $this->cost('PF-9', 100);
        $source = $this->source();
        $this->allocate($source, [$cost => 10000]);
        self::assertSame(403, $this->start($source, $this->request('POST', []))->getStatusCode());
        self::assertSame(404, $this->start(999999999)->getStatusCode());
        $id = (int) $this->json($this->start($source))['job_id'];
        $this->finish($id);
        $download = fn (?array $rights = null): ResponseInterface => $this->action->download($this->request('GET', $rights ?? self::ALL), (new ResponseFactory())->createResponse(), ['id' => (string) $id]);
        self::assertSame(200, $download()->getStatusCode());
        self::assertSame([403, 'access_changed'], [$download(['accounting' => 1])->getStatusCode(), $this->json($download(['accounting' => 1]))['error']['code']]);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?")->execute([$this->supplier]);
        self::assertSame([403, 'framework_changed'], [$download()->getStatusCode(), $this->json($download())['error']['code']]);
        $message = (string) $this->json($download())['error']['message'];
        self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'));

        $own = $this->supplier;
        $this->company();
        self::assertSame(404, $this->start($source)->getStatusCode(), 'Zdroj jiné firmy než ' . $own);
        self::assertSame(404, $download()->getStatusCode());
    }

    /** E8: bez práva ke skenům jsou v balíčku stejné částky, soubor ani jeho název ne. */
    public function testMissingFileRightsKeepTheAmounts(): void
    {
        [$invoice, , $cost] = $this->cost('PF-10', 100);
        $this->pdf($invoice, '%PDF-1.4 hidden');
        $source = $this->source();
        $this->allocate($source, [$cost => 6000]);
        $id = (int) $this->json($this->start($source, $this->request('POST', ['accounting' => 1])))['job_id'];
        [, $sheet, , $entries] = $this->finish($id);
        self::assertSame(['PF-10', 60.0], [$sheet->getCell('C11')->getValue(), (float) $sheet->getCell('O11')->getValue()]);
        self::assertSame(['soupiska.xlsx'], array_keys($entries));
        self::assertStringNotContainsString('synthetic-scan', json_encode($sheet->toArray()));
    }

    /** E10: prázdný zdroj a limity se ohlásí hned a radí podle zdroje, ne podle filtru. */
    public function testEmptySourceAndLimitsSpeakAboutTheSource(): void
    {
        $source = $this->source();
        $empty = $this->start($source);
        self::assertSame([422, 'empty_selection'], [$empty->getStatusCode(), $this->json($empty)['error']['code']]);
        [$invoice, , $first] = $this->cost('PF-11', 100);
        [, , $second] = $this->cost('PF-12', 100);
        $this->pdf($invoice, str_repeat('x', 2048));
        $this->allocate($source, [$first => 10000, $second => 10000]);
        $funding = ['basis' => 'work', 'period_id' => $this->period, 'source_id' => $source];
        $access = JournalDocumentPackageService::accessFromRequest($this->request('POST'), false);
        foreach ([['too_many_rows', 1, 1 << 20, false], ['too_large', 10, 1024, false], ['too_large', 10, 1024, true]] as [$code, $documents, $bytes, $payments]) {
            try {
                $this->service->prepare($this->supplier, $this->actor, [], $access, null, $documents, $bytes, withPayments: $payments, funding: $funding);
                self::fail($code);
            } catch (ReportException $e) {
                self::assertSame($code, $e->errorCode);
                self::assertStringNotContainsString('filtr', $e->getMessage());
                self::assertStringContainsStringIgnoringCase('soupisku', $e->getMessage());
                if ($code === 'too_many_rows') {
                    foreach ([JournalDocumentListService::MAX_DOCUMENTS, FundingDocumentListService::MAX_LINKS] as $limit) {
                        self::assertStringContainsString(number_format($limit, 0, ',', ' '), $e->getMessage());
                        self::assertStringContainsString(number_format($limit), ErrorCatalog::lookup($e->getMessage(), 'en'));
                    }
                }
                self::assertSame($payments, str_contains($e->getMessage(), 'volitelných'), 'Vynechat jde jen zvolené doklady.');
                self::assertMatchesRegularExpression('/^The .* (Package document limit|Limit in MB): \d+$/', ErrorCatalog::lookup($e->getMessage(), 'en'));
            }
        }
        $missing = $this->action->startFundingConfirmed($this->request('POST'), (new ResponseFactory())->createResponse());
        self::assertSame(422, $missing->getStatusCode());
    }

    /** E4: doklad s jedním smazaným a jedním platným zápisem je v kontrole chybějících zápisů. */
    public function testDocumentWithOneOfTwoEntriesDeletedIsListed(): void
    {
        [$invoice, $placeholder] = $this->cost('PF-13', 140);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$placeholder]);
        [$entry, [$first]] = $this->post(['purchase_invoice', null], [['518', 'debit', 100], ['321', 'credit', 100]]);
        [$other, [$second]] = $this->post(['purchase_invoice', null], [['518', 'debit', 40], ['321', 'credit', 40]]);
        $this->c->get(DocumentPostingGroup::class)->attach($this->supplier, 'purchase_invoice', $invoice, [$entry, $other]);
        $source = $this->source();
        $this->allocate($source, [$first => 10000, $second => 4000]);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$entry]);
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame(['PF-13', null], [$sheet->getCell('C11')->getValue(), $sheet->getCell('C12')->getValue()]);
        self::assertSame([1, 1], [$checks[self::REVIEW], $checks[self::NO_ENTRY]]);
    }

    /** E4: přeúčtování ponechá zápis a vymění jen řádky; doklad je ke kontrole, zápis ale v Deníku je. */
    public function testRepostedEntryWithNewLinesIsNotReportedAsMissing(): void
    {
        [, $entry, $line] = $this->cost('PF-15', 120);
        $source = $this->source();
        $this->allocate($source, [$line => 12000]);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
        foreach ([['518', 'debit'], ['321', 'credit']] as $no => [$code, $side]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount) VALUES (?, ?, ?, ?, ?, 120)')
                ->execute([$this->supplier, $entry, $no, $this->accounts[$code], $side]);
        }
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame(['PF-15', null], [$sheet->getCell('C11')->getValue(), $sheet->getCell('C12')->getValue()]);
        self::assertSame([1, 1, 0], [$checks[self::REVIEW], $checks[self::TO_CHECK], $checks[self::NO_ENTRY]]);
    }

    /** E4: smazaný zápis hlásí i díl v pořádku (potvrzený zdroj), když má doklad vedle něj platný zápis. */
    public function testDeletedEntryOfAShareInOrderIsReportedNextToAValidOne(): void
    {
        [$invoice, $deleted] = $this->cost('PF-16', 100);
        [$kept] = $this->post(['purchase_invoice', null], [['518', 'debit', 40], ['321', 'credit', 40]]);
        $this->c->get(DocumentPostingGroup::class)->attach($this->supplier, 'purchase_invoice', $invoice, [$deleted, $kept]);
        $share = fn (int $entry, int $cents): array => ['entry_id' => $entry, 'account_id' => $this->accounts['518'], 'source_type' => 'purchase_invoice', 'source_id' => $invoice,
            'date' => '2026-06-01', 'amount_cents' => $cents, 'review' => false, 'reason' => null];
        $read = fn (): array => array_map(static fn (array $r): array => [$r['our_no'], $r['amount'], $r['entry_ids'], $r['entry_missing'], $r['entry_gone']],
            $this->c->get(JournalEntryRepository::class)->documentSelectionFromShares($this->supplier, JournalDocumentShares::of([$share($deleted, 10000), $share($kept, 4000)]), 10));
        self::assertSame([['PF-16', 140.0, [$deleted, $kept], false, false]], $read());
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$deleted]);
        self::assertSame([['PF-16', 140.0, [$kept], true, true]], $read());
    }

    /** E4: po zrušení společné alokace jde původní zápis faktury smazat; kontrolní seznam to řekne stejně jako sloupec „K ověření“, a jen u ní. */
    public function testDeletedSourceEntryOfACancelledAllocationIsListed(): void
    {
        [, , $kept] = $this->cost('PF-17', 600);
        [$invoice, $entry, $line] = $this->cost('PF-19', 400);
        $source = $this->jointSource([$kept, $line]);
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame(['PF-17', 'PF-19', null], array_map(static fn (int $r): mixed => $sheet->getCell('C' . $r)->getValue(), [11, 12, 13]));
        self::assertSame([0, 0], [substr_count(self::text($sheet), self::ORIGIN_GONE), $checks[self::NO_ENTRY]]);

        // Mazání se stejnými pojistkami, jaké má Deník.
        $purged = $this->c->get(DocumentJournalPurge::class)->purge($this->supplier, 'purchase_invoice', [$invoice], ['user_id' => $this->actor], 'Synthetic deletion');
        self::assertSame([[$entry], null], [$purged['deleted'], $purged['blocked']]);
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame(['PF-17', 'PF-19', null], array_map(static fn (int $r): mixed => $sheet->getCell('C' . $r)->getValue(), [11, 12, 13]));
        self::assertSame([1, 1], [substr_count(self::text($sheet), self::ORIGIN_GONE), $checks[self::NO_ENTRY]]);
        self::assertSame(['2 PF-19'], self::listed($sheet, self::NO_ENTRY));
    }

    /** E4: smazaný ruční zápis na doklad neodkazoval, takže doklad určit nejde; příčinu ale soupiska i kontrolní seznam řeknou. */
    public function testDeletedManualSourceOfACancelledAllocationIsListed(): void
    {
        [$entry, [$line]] = $this->post(['manual', null], [['518', 'debit', 300], ['221', 'credit', 300]]);
        $source = $this->jointSource([$line]);
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame([0, 0, 0], [substr_count(self::text($sheet), self::ORIGIN_GONE), substr_count(self::text($sheet), self::UNRESOLVED), $checks[self::NO_ENTRY]]);

        $this->c->get(DocumentJournalPurge::class)->purgeEntry($this->supplier, $entry, 'manual', null, ['user_id' => $this->actor], 'Synthetic deletion', false, static fn (): array => [null, null]);
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame([1, 1, 1], [substr_count(self::text($sheet), self::ORIGIN_GONE), substr_count(self::text($sheet), self::UNRESOLVED), $checks[self::NO_ENTRY]]);
    }

    /** E4: řádek alokace, který neodpovídá plánu, doklad určit nedovolí, původní zápis ale v Deníku je. */
    public function testAllocationLineDifferentFromThePlanIsNotReportedAsMissingEntry(): void
    {
        [, , $line] = $this->cost('PF-20', 600);
        $source = $this->jointSource([$line], fn (int $entry) => $this->pdo->prepare("UPDATE journal_entry_lines SET amount = 590 WHERE entry_id = ? AND side = 'debit'")->execute([$entry]), false);
        [, $sheet, $checks] = $this->finish((int) $this->json($this->start($source))['job_id']);
        self::assertSame([0, 1, 0], [substr_count(self::text($sheet), self::ORIGIN_GONE), substr_count(self::text($sheet), self::UNRESOLVED), $checks[self::NO_ENTRY]]);
    }

    /** E4: u potvrzeného zdroje nemá vazba důvod ke kontrole, chybějící zápis hlásí jen příznak dokladu. */
    public function testMissingEntryFlagAloneIsListed(): void
    {
        $item = ['index' => 1, 'our_no' => 'PF-14', 'status' => '', 'partly_denied' => false, 'file_missing' => false, 'statement' => false];
        foreach ([[true, 1], [false, 0]] as [$missing, $count]) {
            $list = ['funding' => ['separate_review' => false], 'documents' => [['reasons' => [], 'entry_ids' => [1], 'entry_gone' => $missing, 'checks' => []]]];
            self::assertSame($count, array_column(JournalDocumentPackageService::checklist($list, [$item], []), 1, 0)[self::NO_ENTRY]);
        }
    }

    /** E6: práva se ve workeru posuzují jako v relaci, kterou úloha vznikla; jinak by viditelnost mezd úlohu vždy shodila. */
    #[DataProvider('sessionVisibility')]
    public function testSessionVisibilitySurvivesInTheWorker(bool $superadmin): void
    {
        [, , $cost] = $this->cost('PF-15', 100);
        $source = $this->source();
        $this->allocate($source, [$cost => 10000]);
        if ($superadmin) {
            $this->pdo->prepare("UPDATE users SET role = 'admin', role_id = (SELECT id FROM roles WHERE system_key = 'superadmin') WHERE id = ?")->execute([$this->actor]);
            $this->pdo->prepare('DELETE FROM user_suppliers WHERE user_id = ?')->execute([$this->actor]);
        } else {
            $this->pdo->prepare("INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, 'payroll.documents', 1)")->execute([$this->role]);
        }
        $id = (int) $this->json($this->start($source, $this->request('POST', self::ALL + ['payroll.documents' => 1])))['job_id'];
        $viewer = $this->jobs->find($id, $this->supplier)['params']['access']['viewer'];
        self::assertContains(true, $viewer, 'Přístup se mzdovou viditelností, jinak test nic nedrží.');
        if ($superadmin) $this->pdo->prepare("UPDATE import_jobs SET params = JSON_SET(params, '$.access.viewer.viewer_is_admin', TRUE) WHERE id = ?")->execute([$id]);
        $this->finish($id);
    }

    /** @return array<string,array{bool}> */
    public static function sessionVisibility(): array
    {
        return ['mzdové dokumenty' => [false], 'superadmin' => [true]];
    }

    /** E12: obecné hlášky přípravy dostane uživatel u úlohy ze zdroje anglicky; Deník zůstává beze změny. */
    public function testSourceJobErrorsAreTranslated(): void
    {
        $messages = [JournalDocumentPackageService::STALE_MESSAGE, 'Některý soubor podkladů se během přípravy smazal nebo změnil. Připravte balíček znovu.',
            'Balíček se nepodařilo sestavit. Zkuste to znovu, případně kontaktujte správce.'];
        $expected = [];
        foreach ($messages as $message) {
            foreach ([['basis' => 'work', 'title' => 'Synthetic grant'], null] as $funding) {
                $id = $this->jobs->create($this->supplier, JournalDocumentPackageService::SOURCE, ['funding' => $funding], $this->actor);
                $this->pdo->prepare("UPDATE import_jobs SET status = 'failed', finished_at = NOW(), last_error = ? WHERE id = ?")->execute([$message, $id]);
                $expected[$id] = $funding === null ? $message : ErrorCatalog::lookup($message, 'en');
                if ($funding !== null) self::assertNotSame($message, $expected[$id]);
            }
        }
        $locale = Locale::current();
        try {
            Locale::set('en');
            $list = $this->json($this->action->list($this->request('GET'), (new ResponseFactory())->createResponse()));
        } finally {
            Locale::set($locale);
        }
        self::assertEquals($expected, array_column($list, 'last_error', 'id'));
    }

    /** E13: spuštění patří ke čtení účetnictví, i když leží pod cestou zapisované evidence. */
    public function testStartRoutesNeedOnlyReadAccess(): void
    {
        $map = new RoutePermissionMap();
        foreach (['/api/accounting/periods/1/funding-work/sources/1/document-package/start', '/api/accounting/nonprofit-funding/document-package/start'] as $path) {
            $rule = $map->match('POST', $path);
            self::assertSame(['accounting', AccessLevel::READ], [$rule?->key, $rule?->minimum], $path);
        }
        self::assertSame(AccessLevel::WRITE, $map->match('POST', '/api/accounting/periods/1/funding-work/sources/1/cancel')?->minimum);
    }

    // ------------------------------------------------------------------ pomocníci

    private function start(int $source, ?ServerRequestInterface $request = null): ResponseInterface
    {
        return $this->action->startFundingWork($request ?? $this->request('POST'), (new ResponseFactory())->createResponse(), ['id' => (string) $this->period, 'sid' => (string) $source]);
    }

    /** @param array<string,int> $rights */
    private function request(string $method, array $rights = self::ALL): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, '/')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'staff', 'name' => 'Synthetic accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', new EffectiveRole(91, 'Synthetic role', 'staff', true, $rights));
    }

    /** @return array<mixed> */
    private function json(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true);
    }

    private function assertFailed(int $id, string $message): void
    {
        $this->service->run($id);
        $job = $this->jobs->find($id, $this->supplier);
        self::assertSame(['failed', $message, null], [$job['status'], $job['last_error'], $job['result_path']]);
        self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), 'Hláška úlohy má anglický překlad.');
    }

    /** @return array{0:array<string,mixed>,1:Worksheet,2:array<string,int>,3:array<string,string>} úloha, soupiska, kontrolní seznam, obsah ZIPu */
    private function finish(int $id): array
    {
        $this->service->run($id);
        $job = $this->jobs->find($id, $this->supplier);
        self::assertSame('completed', $job['status'], (string) ($job['last_error'] ?? ''));
        $path = (string) $this->service->resultFile((string) $job['result_path']);
        $this->files[] = $path;
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        $zip->close();
        $tmp = tempnam(sys_get_temp_dir(), 'zdroj_') . '.xlsx';
        file_put_contents($tmp, $entries['soupiska.xlsx']);
        $book = IOFactory::load($tmp);
        @unlink($tmp);
        $list = $book->getSheetByName('Kontrolní seznam') ?? self::fail('Chybí kontrolní seznam.');
        $checks = [];
        for ($r = 5; $list->getCell('A' . $r)->getValue() !== null; $r++) $checks[(string) $list->getCell('A' . $r)->getValue()] = (int) $list->getCell('B' . $r)->getValue();
        return [$job, $book->getSheet(0), $checks, $entries];
    }

    private function company(): void
    {
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $this->seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        $this->period = $this->c->get(AccountingPeriodRepository::class)->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")->execute([$this->supplier]);
        $this->c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2026-01-01');
        foreach (['221' => 'asset', '321' => 'liability', '518' => 'expense'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("INSERT INTO clients(supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor) VALUES (?, 'Synthetic provider', 'Test', 'Test', '10000', 203, 'party@example.test', 'cs', ?, 0, 1)")
            ->execute([$this->supplier, $this->currency]);
        $this->provider = (int) $this->pdo->lastInsertId();
    }

    /** @return array{0:int,1:int,2:int} faktura, zápis a jeho nákladový řádek */
    private function cost(string $number, float $total): array
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind, issue_date, tax_date, due_date, received_at,
                currency_id, vendor_snapshot, status, created_by, total_without_vat, total_vat, total_with_vat)
            VALUES (?, ?, ?, ?, 'invoice', '2026-06-01', '2026-06-01', '2026-06-15', '2026-06-01', ?, '{}', 'received', ?, ?, 0, ?)")
            ->execute([$this->supplier, $this->provider, $number, 'DOD-' . $number, $this->currency, $this->actor, $total, $total]);
        $invoice = (int) $this->pdo->lastInsertId();
        [$entry, [$line]] = $this->post(['purchase_invoice', $invoice], [['518', 'debit', $total], ['321', 'credit', $total]]);
        return [$invoice, $entry, $line];
    }

    /**
     * @param array{0:string,1:?int} $document
     * @param list<array{0:string,1:string,2:float|int}> $lines
     * @return array{0:int,1:list<int>}
     */
    private function post(array $document, array $lines): array
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id, period_id, entry_date, document_no, source_type, source_id) VALUES (?, ?, '2026-06-01', ?, ?, ?)")
            ->execute([$this->supplier, $this->period, 'SYN-' . bin2hex(random_bytes(3)), ...$document]);
        $entry = (int) $this->pdo->lastInsertId();
        $ids = [];
        foreach ($lines as $no => [$code, $side, $amount]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount) VALUES (?, ?, ?, ?, ?, ?)')->execute([$this->supplier, $entry, $no, $this->accounts[$code], $side, $amount]);
            $ids[] = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);
        return [$entry, $ids];
    }

    private function source(string $title = 'Synthetic grant'): int
    {
        return $this->work->create($this->supplier, $this->period, ['provider_id' => $this->provider, 'kind' => 'operating_grant', 'title' => $title, 'contract_ref' => 'SYN-1', 'budget_cents' => 2000000,
            'valid_from' => '2026-02-01', 'valid_to' => '2026-11-30', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null], $this->actor)['source']['id'];
    }

    /** @param array<int,int> $items řádek deníku => haléře */
    private function allocate(int $source, array $items): void
    {
        $this->work->allocate($this->supplier, $this->period, $source, array_map(static fn (int $line, int $cents): array => ['line_id' => $line, 'amount_cents' => $cents], array_keys($items), $items), $this->actor);
    }

    /**
     * Zdroj, který čerpá všechny cíle společné alokace daných řádků; alokace je potom zrušená ve stejném období.
     *
     * @param list<int> $lines
     * @param (callable(int):mixed)|null $change úprava zápisu alokace před navázáním
     */
    private function jointSource(array $lines, ?callable $change = null, bool $cancel = true): int
    {
        $db = $this->c->get(Connection::class);
        $catalog = $this->c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')->execute([$catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Synthetic activity']);
        $key = (int) (new JointAllocationKeyRepository($db))->create($this->supplier, 'SYN', 'Synthetic key', ['valid_from' => '2026-01-01', 'valid_to' => '2028-01-01', 'basis' => 'fixed', 'explanation' => 'Synthetic key',
            'cells' => [['activity' => $catalog['activity']['values']['main'], 'activity_kind' => (int) $this->pdo->lastInsertId(), 'tax_regime' => $catalog['tax_regime']['values']['subject'], 'weight' => '1']]])['id'];
        $preview = (new JointAllocationPreviewService($db))->preview($this->supplier, $key, '2026-06-30', $lines);
        $allocations = new JointAllocationService($db, new JointAllocationJournalAdapter($this->c->get(JournalEntryRepository::class)));
        $batch = $allocations->apply($this->supplier, ['key_version_id' => $key, 'target_date' => '2026-06-30', 'source_line_ids' => $lines,
            'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'synthetic-joint', 'reason' => 'Synthetic allocation']);
        if ($change !== null) $change((int) $batch['journal_entry_id']);
        $targets = $this->pdo->prepare("SELECT id, ROUND(amount * 100) FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? AND side = 'debit' ORDER BY line_no");
        $targets->execute([$this->supplier, $batch['journal_entry_id']]);
        $source = $this->source();
        $this->allocate($source, array_map(intval(...), $targets->fetchAll(PDO::FETCH_KEY_PAIR)));
        if ($cancel) {
            $allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-31', 'idempotency_key' => 'synthetic-cancel', 'reason' => 'Synthetic cancellation']);
        }
        return $source;
    }

    private static function text(Worksheet $sheet): string
    {
        return json_encode($sheet->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return list<string> doklady uvedené v kontrolním seznamu u dané kontroly */
    private static function listed(Worksheet $sheet, string $check): array
    {
        foreach ($sheet->getParentOrThrow()->getSheetByName('Kontrolní seznam')?->toArray() ?? [] as $row) {
            if ($row[0] === $check) return explode(', ', (string) $row[2]);
        }
        self::fail('Kontrolní seznam kontrolu nemá: ' . $check);
    }

    /** Bankovní úhrada faktury s potvrzením v Dokumentech. */
    private function bankPayment(int $invoice, int $amount): void
    {
        $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, statement_date, transaction_count, matched_count)
            VALUES (?, ?, ?, '1000000005/0100', '2026-06-10', 0, 0)")->execute([$this->supplier, 'zdroj-' . uniqid() . '.gpc', sha1(uniqid('', true))]);
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, description) VALUES (?, '2026-06-10', ?, 'CZK', 'Synthetic payment')")
            ->execute([(int) $this->pdo->lastInsertId(), -$amount]);
        $transaction = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, ?)')->execute([$this->supplier, $transaction, $invoice, $amount]);
        [$name, $bytes] = ["proof-$amount.pdf", "%PDF-1.4 proof $amount"];
        $sha = hash('sha256', $bytes);
        $filename = substr($sha, 0, 8) . '-' . $name;
        $path = $this->c->get(DocumentStorage::class)->pathFor($this->supplier, $sha, $filename);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $bytes);
        $this->files[] = $path;
        $document = $this->c->get(DocumentRepository::class)->insert(['supplier_id' => $this->supplier, 'folder_id' => null, 'title' => $name, 'description' => null,
            'original_name' => $name, 'filename' => $filename, 'sha256' => $sha, 'mime_type' => 'application/octet-stream', 'size_bytes' => strlen($bytes), 'doc_type' => 'other', 'uploaded_by' => $this->actor]);
        $this->pdo->prepare("INSERT INTO document_links (document_id, entity_type, entity_id, supplier_id) VALUES (?, 'bank_transaction', ?, ?)")->execute([$document, $transaction, $this->supplier]);
    }

    private function pdf(int $invoice, string $bytes): void
    {
        $rel = 'supplier-' . $this->supplier . '/zdroj-' . $invoice . '-' . bin2hex(random_bytes(4)) . '.pdf';
        $abs = $this->c->get(PurchaseInvoicePdfArchiver::class)->archiveRoot() . '/' . $rel;
        @mkdir(dirname($abs), 0775, true);
        file_put_contents($abs, $bytes);
        $this->files[] = $abs;
        $this->pdo->prepare('UPDATE purchase_invoices SET pdf_path = ?, pdf_original_name = ?, pdf_size_bytes = ?, pdf_hash = ? WHERE id = ?')
            ->execute([$rel, 'synthetic-scan.pdf', strlen($bytes), hash('sha256', $bytes), $invoice]);
    }
}
