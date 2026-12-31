<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\JournalDocumentPackageAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Service\Bank\BankTransactionReleaseService;
use MyInvoice\Service\Invoice\IssuedInvoiceOriginalPdfStore;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeException;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeService;
use MyInvoice\Service\Accounting\Cash\CashReceiptConversionService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentListService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackagePdf;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPaymentFiles;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPaymentsService;
use MyInvoice\Service\Accounting\Reports\JournalSourceLabel;
use MyInvoice\Service\Accounting\Reports\JournalListFilterParser;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Document\JournalAttachmentStorage;
use MyInvoice\Service\Export\Instance\InstanceExportSupplementalFiles;
use MyInvoice\Service\Export\RetainedExportCleaner;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Tests\Support\InsertsPayrollPaymentMatch;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\SyntheticPdf;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Smalot\PdfParser\Parser;

/**
 * Balíček podkladů k vyúčtování z filtru Deníku (#356 krok 2): ZIP nese přesně řádky
 * soupisky, originály dokladů beze změny podle přístupů uživatele, kontrolní seznam
 * a volitelně účetní doklad PDF. Úlohu vidí jen tvůrce ve své firmě. Syntetická data
 * v transakci (tearDown rollbackne), soubory v úložišti test sám uklidí.
 */
#[Group('integration')]
final class JournalDocumentPackageTest extends TestCase
{
    use IsolatedSupplierTrait;
    use InsertsPayrollPaymentMatch;

    private const YEAR = 2099;
    private const DATE = '2099-04-15';
    private const QUERY = ['line_account_from' => '5', 'line_account_to' => '5'];
    private const ALL = ['accounting' => 1, 'documents' => 1, 'purchase_invoices' => 1, 'invoices' => 1, 'cash' => 1, 'other_items' => 1];
    private const BANK = self::ALL + ['bank' => 1];

    private Connection $db;
    private JournalDocumentPackageService $service;
    private JournalDocumentListService $list;
    private ReportXlsxExporter $xlsx;
    private ImportJobRepository $jobs;
    private DocumentRepository $documents;
    private PostingService $posting;
    private DimensionService $dimensions;
    private ChartOfAccountsSeeder $seeder;
    private AccountingPeriodRepository $periods;
    private PurchaseInvoicePdfArchiver $archive;
    private DocumentStorage $documentStorage;
    private JournalAttachmentStorage $journalStorage;
    private JournalDocumentPackageAction $action;

    private int $supplierId = 0;
    private int $sourceSupplierId = 0;
    private int $userId = 0;
    private int $otherUserId = 0;
    private int $type = 0;
    private int $valueA = 0;
    private int $valueB = 0;
    private bool $inTx = false;
    /** @var list<int> */
    private array $spawned = [];
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip není dostupné.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->service = $container->get(JournalDocumentPackageService::class);
            $this->list = $container->get(JournalDocumentListService::class);
            $this->xlsx = $container->get(ReportXlsxExporter::class);
            $this->jobs = $container->get(ImportJobRepository::class);
            $this->documents = $container->get(DocumentRepository::class);
            $this->posting = $container->get(PostingService::class);
            $this->dimensions = $container->get(DimensionService::class);
            $this->seeder = $container->get(ChartOfAccountsSeeder::class);
            $this->periods = $container->get(AccountingPeriodRepository::class);
            $this->archive = $container->get(PurchaseInvoicePdfArchiver::class);
            $this->documentStorage = $container->get(DocumentStorage::class);
            $this->journalStorage = $container->get(JournalAttachmentStorage::class);
            $this->action = new JournalDocumentPackageAction(
                $this->jobs, $this->service, $this->db,
                $container->get(ActivityLogger::class), $container->get(IpMatcher::class),
                $container->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentPackageSource::class),
                function (int $jobId): void { $this->spawned[] = $jobId; },
            );
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $users = $pdo->query('SELECT id FROM users ORDER BY id LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN);
        $this->userId = (int) ($users[0] ?? 0);
        if ($this->sourceSupplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user) v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $this->otherUserId = (int) ($users[1] ?? 0) ?: $this->user('druhy');

        $this->supplierId = $this->company();
        $this->type = $this->dimensions->ensureDefaultTypes($this->supplierId, ['stredisko'])['cost_center'];
        $this->valueA = $this->value($this->supplierId, 'DOT-A');
        $this->valueB = $this->value($this->supplierId, 'DOT-B');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testPackageHoldsTheDocumentListRowsWithTheirOriginals(): void
    {
        // Rozdělená faktura: jen díl dimenze A, originál PDF + tentýž soubor v Dokumentech + další příloha.
        $split = $this->purchase('PF-1', 'DOD-1', 1000.00);
        $this->postPurchase($split, [
            ['518', 'debit', 600.00, ['dimensions' => [$this->type => $this->valueA]]],
            ['518', 'debit', 400.00, ['dimensions' => [$this->type => $this->valueB]]],
            ['321', 'credit', 1000.00, ['dimensions' => [$this->type => $this->valueA]]],
        ]);
        $pdf = $this->purchasePdf($split, '%PDF-1.4 faktura PF-1', 'Faktura PF-1.pdf');
        $this->dmsDocument('Faktura PF-1.pdf', '%PDF-1.4 faktura PF-1', 'purchase_invoice', $split);
        $this->dmsDocument('dodaci-list.pdf', '%PDF-1.4 dodaci list', 'purchase_invoice', $split);
        // Úhrada se stejnou dimenzí je na 321, v nákladovém rozsahu se neobjeví.
        $this->manual([['321', 'debit', 1000.00, ['dimensions' => [$this->type => $this->valueA]]], ['221', 'credit', 1000.00]]);
        // Úplné storno: doklad s nulou soupiska vynechá, balíček taky.
        $reversed = $this->purchase('PF-STORNO', 'DOD-S', 50.00);
        $entry = $this->postPurchase($reversed, [['518', 'debit', 50.00, ['dimensions' => [$this->type => $this->valueA]]], ['321', 'credit', 50.00]]);
        $this->purchasePdf($reversed, '%PDF-1.4 storno', 'storno.pdf');
        $this->posting->reverse($this->supplierId, $entry, ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        // Doklad jen v jiné hodnotě dimenze do balíčku nepatří.
        $other = $this->purchase('PF-B', 'DOD-B', 70.00);
        $this->postPurchase($other, [['518', 'debit', 70.00, ['dimensions' => [$this->type => $this->valueB]]], ['321', 'credit', 70.00]]);
        $this->purchasePdf($other, '%PDF-1.4 jina dimenze', 'jina.pdf');
        // Interní doklad s přílohou v Dokumentech.
        $internal = $this->internalDocument('ID-1', 200.00);
        $this->dmsDocument('vypocet.xlsx', 'synteticky vypocet', 'internal_document', $internal['id']);
        // Zápis bez dokladu s přílohou zápisu.
        $bare = $this->manual([['518', 'debit', 30.00, ['dimensions' => [$this->type => $this->valueA]]], ['211', 'credit', 30.00]]);
        $this->journalAttachment($bare, 'paragon.jpg', 'synteticky paragon');

        $query = self::QUERY + ['dimension_value_id' => (string) $this->valueA, 'date_from' => self::YEAR . '-01-01', 'date_to' => self::YEAR . '-12-31'];
        [$zip, $entries] = $this->runPackage($query, $this->access(self::ALL));

        $standalone = $this->list->build($this->supplierId, ['date_from' => self::YEAR . '-01-01', 'date_to' => self::YEAR . '-12-31',
            'dimension' => $this->dimensions->filters($this->supplierId, [$this->valueA], true)], '5', '5');
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        self::assertSame(['Pořadí', 'Druh dokladu', 'Naše číslo', 'Číslo protistrany', 'Datum', 'Protistrana', 'IČO', 'Popis', 'Účty', 'Zápisy deníku', 'K ověření', 'Měna',
            'Celkem dokladu', 'DPH reverse charge (Kč)', 'K doložení (Kč)', 'Podklady v balíčku', 'Stav podkladu', 'Úhrada', 'Doložení úhrady', null], $sheet->rangeToArray('A8:T8')[0],
            'Sloupce soupisky v balíčku a jejich pořadí.');
        $numbers = [];
        for ($r = 9; $sheet->getCell('A' . $r)->getValue() !== null && is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $numbers[] = (string) $sheet->getCell('C' . $r)->getValue();
        }
        self::assertSame(array_map(static fn (array $d): string => (string) $d['our_no'], $standalone['documents']), $numbers,
            'Balíček nese přesně řádky soupisky se stejným filtrem.');
        self::assertNotContains('PF-STORNO', $numbers);
        self::assertNotContains('PF-B', $numbers, 'Filtr dimenze platí i pro balíček.');
        self::assertCount(3, $numbers);
        $splitRow = 9 + (int) array_search('PF-1', $numbers, true);
        self::assertEqualsWithDelta(600.00, (float) $sheet->getCell('O' . $splitRow)->getValue(), 0.001,
            'Rozdělený doklad nese jen díl vybrané dimenze (K doložení).');
        self::assertEqualsWithDelta(1000.00, (float) $sheet->getCell('M' . $splitRow)->getValue(), 0.001);

        $folders = $this->foldersByNumber($sheet);
        self::assertSame(['0001-PF-1/', '0002-ID-1/', '0003/'], [$folders['PF-1'], $folders['ID-1'], $folders[$numbers[2]]],
            'Složka = pořadí řádku soupisky a naše číslo, zápis bez čísla jen pořadí.');
        self::assertContains('0001-PF-1/Faktura_PF-1.pdf', $entries);
        self::assertSame('%PDF-1.4 faktura PF-1', $zip->getFromName('0001-PF-1/Faktura_PF-1.pdf'), 'Originál beze změny.');
        self::assertContains('0001-PF-1/dodaci-list.pdf', $entries);
        self::assertSame(2, count(array_filter($entries, static fn (string $e): bool => str_starts_with($e, '0001-'))),
            'Tentýž soubor v Dokumentech a v PDF faktury je v balíčku jednou.');
        self::assertContains('0002-ID-1/vypocet.xlsx', $entries);
        self::assertTrue(in_array($folders[$numbers[2]] . 'paragon.jpg', $entries, true), 'Příloha zápisu bez dokladu.');
        self::assertFalse(array_filter($entries, static fn (string $e): bool => str_contains($e, 'ucetni-doklad')) !== [],
            'Účetní doklad PDF je ve výchozím stavu vypnutý.');
        self::assertSame('0001-PF-1/', $sheet->getCell('P9')->getHyperlink()->getUrl());
        self::assertStringStartsWith('Originál přiložen', (string) $sheet->getCell('Q9')->getValue());
        self::assertFileExists($pdf, 'Originál v úložišti zůstává.');
        $zip->close();
    }

    public function testFilesWithoutAccessStayOutButTheRowRemains(): void
    {
        $doc = $this->purchase('PF-2', 'DOD-2', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $this->purchasePdf($doc, '%PDF-1.4 tajne', 'tajna-faktura.pdf');
        $internal = $this->internalDocument('ID-2', 80.00);
        $this->dmsDocument('tajna-priloha.pdf', '%PDF-1.4 priloha', 'internal_document', $internal['id']);

        $access = $this->access(['accounting' => 1]);
        self::assertFalse($access['documents']);
        [$zip, $entries] = $this->runPackage(self::QUERY, $access);

        self::assertSame(['soupiska.xlsx'], $entries, 'Bez práva na faktury a dokumenty žádný originál.');
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        self::assertSame('PF-2', $sheet->getCell('C9')->getValue());
        self::assertSame('Originál nepřístupný (chybí oprávnění)', $sheet->getCell('Q9')->getValue());
        self::assertSame('Originál nepřístupný (chybí oprávnění)', $sheet->getCell('Q10')->getValue());
        self::assertNull($sheet->getCell('P9')->getValue());
        $raw = (string) $zip->getFromName('soupiska.xlsx');
        $zip->close();
        $checklist = $this->checklist($raw);
        self::assertSame(2, $checklist['Originál nepřístupný (chybí oprávnění k dokumentům, fakturám, ostatním položkám, bance nebo pokladně)'][0]);
        foreach ([$raw, json_encode($checklist)] as $text) {
            self::assertStringNotContainsString('tajna', (string) $text, 'Název nepřístupného souboru se neprozradí.');
        }
    }

    public function testAnotherUsersPrivateDocumentIsNotPartOfThePackage(): void
    {
        $internal = $this->internalDocument('ID-3', 50.00);
        $this->dmsDocument('soukrome.pdf', '%PDF-1.4 soukrome', 'internal_document', $internal['id'], ['scope' => 'user', 'owner_user_id' => $this->otherUserId]);

        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(self::ALL));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame('Bez originálu v evidenci', $sheet->getCell('Q9')->getValue());

        // Správce vidí soukromé dokumenty kolegů i v Dokumentech, a proto je má i v balíčku.
        $admin = $this->request('GET', '/', $this->userId, $this->supplierId, self::ALL)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', new EffectiveRole(9, 'Syntetický správce', 'superadmin', true, self::ALL, 'superadmin'));
        [$zip, $entries] = $this->runPackage(self::QUERY, JournalDocumentPackageService::accessFromRequest($admin, false));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertCount(1, array_filter($entries, static fn (string $e): bool => str_ends_with($e, '/soukrome.pdf')));
        self::assertSame('Originál přiložen — soukrome.pdf', $sheet->getCell('Q9')->getValue());
    }

    public function testAccountingDocumentIsAnOptionalPart(): void
    {
        $doc = $this->purchase('PF-4', 'DOD-4', 120.00);
        $this->postPurchase($doc, [['518', 'debit', 120.00], ['321', 'credit', 120.00]]);
        $this->manual([['518', 'debit', 10.00], ['211', 'credit', 10.00]]);

        $tempDir = $this->service->storageBaseDir() . '/sup-' . $this->supplierId;
        $tempBefore = glob($tempDir . '/jdp_*') ?: [];
        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(self::ALL, true));
        self::assertSame($tempBefore, glob($tempDir . '/jdp_*') ?: [], 'Dočasné soubory účetních dokladů se po uložení ZIPu smažou.');
        self::assertContains('0001-PF-4/ucetni-doklad.pdf', $entries);
        self::assertStringStartsWith('%PDF', (string) $zip->getFromName('0001-PF-4/ucetni-doklad.pdf'));
        $checklist = $this->checklist((string) $zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertSame([1, '2'], $checklist['Druh dokladu bez účetního dokladu PDF (účetní doklad má jen přijatá faktura, pokladní a interní doklad a ostatní položka)'],
            'Zápis bez dokladu účetní doklad PDF nemá.');

        $withoutRight = $this->access(['accounting' => 1, 'documents' => 1], true);
        self::assertSame(['internal_document'], $withoutRight['accounting_document']);
        [$zip, $entries] = $this->runPackage(self::QUERY, $withoutRight);
        $checklist = $this->checklist((string) $zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertNotContains('0001-PF-4/ucetni-doklad.pdf', $entries, 'Bez práva na přijaté faktury ani jejich účetní doklad.');
        self::assertSame(1, $checklist['Účetní doklad PDF nepřiložen (chybí oprávnění k agendě dokladu)'][0]);
    }

    public function testBankPaymentAndNativeInvoiceAreListedInTheChecklist(): void
    {
        $bank = $this->bankTransaction(-25.00);
        $this->posting->postDocument($this->supplierId, 'bank', $bank, self::lines([['568', 'debit', 25.00], ['221', 'credit', 25.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $invoice = $this->invoice('VF-1');
        $this->posting->postDocument($this->supplierId, 'invoice', $invoice, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);

        // Faktura převzatá z jiného systému bez PDF v aplikaci vystavená nebyla.
        $imported = $this->invoice('VF-2');
        $this->db->pdo()->prepare("UPDATE invoices SET import_batch_id = 'davka-test' WHERE id = ?")->execute([$imported]);
        $this->posting->postDocument($this->supplierId, 'invoice', $imported, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        // Faktura z iDokladu a faktura převedená z POHODY (mapa převodu, bez import_batch_id).
        $fromIdoklad = $this->invoice('VF-3');
        $this->db->pdo()->prepare('UPDATE invoices SET idoklad_id = 987654 WHERE id = ?')->execute([$fromIdoklad]);
        $fromPohoda = $this->invoice('VF-4');
        $this->db->pdo()->prepare("INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, 'invoice', ?, ?)")
            ->execute([$this->supplierId, 'syn-' . $fromPohoda, $fromPohoda]);
        foreach ([$fromIdoklad, $fromPohoda] as $taken) {
            $this->posting->postDocument($this->supplierId, 'invoice', $taken, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
                ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        // Faktura smazaná po zaúčtování (zápisy zůstaly její skupině) v evidenci není: aplikace ji nevystavuje.
        $deleted = $this->invoice('VF-5');
        $this->posting->postDocument($this->supplierId, 'invoice', $deleted, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->db->pdo()->prepare('DELETE FROM invoices WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $deleted]);

        [$zip] = $this->runPackage(['line_account_from' => '5', 'line_account_to' => '6'], $this->access(self::ALL));
        $checklist = $this->checklist((string) $zip->getFromName('soupiska.xlsx'));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertSame(1, $checklist['Bankovní pohyby: výpis z banky se nepřikládá (obsahuje i jiné pohyby), doložte potvrzením o platbě'][0]);
        self::assertSame(1, $checklist['Vystavené faktury bez přiloženého originálu (doklad je vystavený v aplikaci)'][0]);
        $statuses = [];
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $statuses[(string) $sheet->getCell('C' . $r)->getValue()] = (string) $sheet->getCell('Q' . $r)->getValue();
        }
        foreach (['VF-2', 'VF-3', 'VF-4', 'VF-5'] as $taken) {
            self::assertStringStartsWith('Bez originálu v evidenci', $statuses[$taken] ?? '', $taken . ': převzatá faktura bez PDF nemá stav „vystavená v aplikaci“.');
        }
        self::assertStringContainsString('VF-2', $checklist['Doklady bez originálu v evidenci'][1] ?? '');
    }

    public function testLimitsAndEmptySelectionAreRejectedBeforeTheJobStarts(): void
    {
        foreach (['PF-5', 'PF-6'] as $number) {
            $doc = $this->purchase($number, 'D-' . $number, 10.00);
            $this->postPurchase($doc, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
            $this->purchasePdf($doc, str_repeat('x', 1000), $number . '.pdf');
        }
        $access = $this->access(self::ALL);
        self::assertCount(2, $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $access, null, 2, 2000)['items']);
        foreach ([[1, 1_000_000, 'too_many_rows'], [2, 1999, 'too_large']] as [$maxDocs, $maxBytes, $code]) {
            try {
                $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $access, null, $maxDocs, $maxBytes);
                self::fail('Nad limit se balíček nesestaví: ' . $code);
            } catch (ReportException $e) {
                self::assertSame($code, $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
        }

        $empty = $this->start(['line_account_from' => '7', 'line_account_to' => '7']);
        self::assertSame(422, $empty->getStatusCode());
        self::assertSame('empty_selection', $this->json($empty)['error']['code'] ?? null);
        // Souběžný start téhož uživatele (druhé spojení drží zámek): neplatný výběr dostane svou chybu, ne 409.
        $other = Connection::withoutSharedTestConnection(
            fn () => new Connection(\MyInvoice\Infrastructure\Config\Config::load(Bootstrap::rootDir())));
        try {
            $lock = $other->pdo()->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute([\MyInvoice\Infrastructure\Database\NamedLockName::for($this->db, 'journal_document_package', (string) $this->userId)]);
            self::assertSame(1, (int) $lock->fetchColumn());
            $concurrent = $this->start(['line_account_from' => '7', 'line_account_to' => '7']);
            self::assertSame('empty_selection', $this->json($concurrent)['error']['code'] ?? null);
            // Platný výběr na zámek čeká (jméno zámku nese databázi instance) a po čekání odmítne.
            $doc = $this->purchase('PF-L1', 'DOD-L1', 10.00);
            $this->postPurchase($doc, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
            $waiting = $this->start(self::QUERY);
            self::assertSame(409, $waiting->getStatusCode());
            self::assertSame('already_running', $this->json($waiting)['error']['code'] ?? null);
            self::assertStringContainsString('jiné firmě', $this->json($waiting)['error']['message'] ?? '',
                'Zámek může držet start v jiné firmě: hláška nesmí slibovat úlohu v seznamu této firmy.');
            $this->assertTranslated($this->json($waiting)['error']['message'] ?? '');
        } finally {
            $other->close();
        }
        $invalid = $this->start(['line_account_from' => '5']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame('validation_failed', $this->json($invalid)['error']['code'] ?? null);
        self::assertSame([], $this->spawned, 'Neplatný výběr úlohu nezaloží.');
    }

    public function testStartStoresTheSelectionAndAccessAndAllowsOneRunningJobPerUser(): void
    {
        $doc = $this->purchase('PF-7', 'DOD-7', 70.00);
        $this->postPurchase($doc, [['518', 'debit', 70.00], ['321', 'credit', 70.00]]);

        $resp = $this->start(self::QUERY + ['date_from' => self::YEAR . '-01-01', 'unknown' => 'x', 'include_accounting_document' => true]);
        self::assertSame(201, $resp->getStatusCode());
        $jobId = (int) $this->json($resp)['job_id'];
        self::assertSame([$jobId], $this->spawned);
        $job = $this->jobs->find($jobId, $this->supplierId);
        self::assertSame(JournalDocumentPackageService::SOURCE, $job['source']);
        $stored = $job['params']['query'];
        ksort($stored);
        self::assertSame(['date_from' => self::YEAR . '-01-01', 'line_account_from' => '5', 'line_account_to' => '5'], $stored,
            'Uloží se jen parametry výběru.');
        self::assertContains('purchase_invoice', $job['params']['access']['accounting_document']);
        self::assertTrue($job['params']['access']['documents']);

        $again = $this->start(self::QUERY);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('already_running', $this->json($again)['error']['code'] ?? null);
        self::assertSame("Balíček podkladů už se připravuje (úloha #$jobId).", $this->json($again)['error']['message'] ?? null);
        self::assertSame(201, $this->start(self::QUERY, $this->otherUserId)->getStatusCode(), 'Jiný uživatel smí spustit vlastní balíček.');
    }

    public function testOneRunningPackagePerUserAcrossCompanies(): void
    {
        $doc = $this->purchase('PF-F1', 'DOD-F1', 10.00);
        $this->postPurchase($doc, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
        self::assertSame(201, $this->start(self::QUERY)->getStatusCode());
        $firstJob = $this->spawned[0];
        $firstSupplier = $this->supplierId;

        // Druhá firma téhož uživatele: balíček se skládá na pozadí jen jeden, ať uživatel přepne kamkoli.
        $this->supplierId = $this->company();
        $doc = $this->purchase('PF-F2', 'DOD-F2', 20.00);
        $this->postPurchase($doc, [['518', 'debit', 20.00], ['321', 'credit', 20.00]]);
        $blocked = $this->start(self::QUERY);
        self::assertSame(409, $blocked->getStatusCode());
        $error = $this->json($blocked)['error'] ?? [];
        self::assertSame('already_running_other_company', $error['code'] ?? null);
        $this->assertTranslated($error['message'] ?? '');
        self::assertArrayNotHasKey('existing_job_id', $error, 'Úloha z jiné firmy se v této firmě neotevře.');
        self::assertSame([$firstJob], $this->spawned);
        self::assertStringContainsString('až doběhne', $error['message'] ?? '');
        self::assertStringNotContainsString('zrušte', $error['message'] ?? '', 'Do jiné firmy už uživatel nemusí mít přístup.');
        self::assertSame(201, $this->start(self::QUERY, $this->otherUserId)->getStatusCode(), 'Jiný uživatel smí spustit vlastní balíček.');

        // Balíček v jiné firmě už uživatel zrušil a worker dokončuje: hláška neradí zrušit znovu.
        $this->db->pdo()->prepare('UPDATE import_jobs SET cancel_requested = 1 WHERE id = ?')->execute([$firstJob]);
        $cancelling = $this->json($this->start(self::QUERY))['error'] ?? [];
        self::assertSame('already_running_other_company', $cancelling['code'] ?? null);
        $this->assertTranslated($cancelling['message'] ?? '');
        self::assertStringContainsString('ruší', $cancelling['message'] ?? '');

        // Úlohy z doby limitu na firmu (běží v obou firmách): přednost má úloha aktuální firmy s odkazem
        // na ni, i když je starší než úloha v jiné firmě.
        $ownHere = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, ['query' => []], $this->userId);
        $newerElsewhere = $this->jobs->create($firstSupplier, JournalDocumentPackageService::SOURCE, ['query' => []], $this->userId);
        self::assertGreaterThan($ownHere, $newerElsewhere);
        $here = $this->json($this->start(self::QUERY))['error'] ?? [];
        self::assertSame('already_running', $here['code'] ?? null);
        self::assertSame($ownHere, $here['existing_job_id'] ?? null);
        $this->db->pdo()->prepare('DELETE FROM import_jobs WHERE id IN (?, ?)')->execute([$ownHere, $newerElsewhere]);

        // Úloha bez známky života v jiné firmě (spadlý worker, reaper ji tam ještě neukončil) neblokuje.
        $this->db->pdo()->prepare('UPDATE import_jobs SET updated_at = NOW() - INTERVAL ? MINUTE WHERE id = ?')
            ->execute([ImportJobRepository::STALE_MINUTES + 1, $firstJob]);
        self::assertSame(201, $this->start(self::QUERY)->getStatusCode());
    }

    public function testRunningPackageLookupAcrossCompaniesUsesTheCreatorIndex(): void
    {
        // Historie uživatele: stovky dokončených úloh balíčku i jiných zdrojů (v transakci testu, bez ANALYZE).
        $pdo = $this->db->pdo();
        $insert = $pdo->prepare("INSERT INTO import_jobs (supplier_id, source, status, created_by) VALUES (?, ?, 'completed', ?)");
        for ($i = 0; $i < 600; $i++) {
            $insert->execute([$this->supplierId, $i % 2 === 0 ? JournalDocumentPackageService::SOURCE : 'bulk_action', $this->userId]);
        }
        $plan = $pdo->prepare('EXPLAIN ' . ImportJobRepository::ACTIVE_FOR_CREATOR_ANY_COMPANY_SQL);
        $plan->execute([$this->userId, JournalDocumentPackageService::SOURCE, ImportJobRepository::STALE_MINUTES, $this->supplierId]);
        $row = (array) $plan->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('idx_import_jobs_creator_source', $row['key'] ?? null, 'Hledání bez supplier_id jde po indexu autora a zdroje.');
        self::assertLessThan(100, (int) ($row['rows'] ?? PHP_INT_MAX), 'Dokončené úlohy se neprocházejí.');
    }

    public function testOnlyTheCreatorInTheSameCompanySeesAndDownloadsTheJob(): void
    {
        $doc = $this->purchase('PF-8', 'DOD-8', 80.00);
        $this->postPurchase($doc, [['518', 'debit', 80.00], ['321', 'credit', 80.00]]);
        $jobId = (int) $this->json($this->start(self::QUERY))['job_id'];
        $this->service->run($jobId);
        $job = $this->jobs->find($jobId, $this->supplierId);
        self::assertSame('completed', $job['status']);
        $this->files[] = (string) $this->service->resultFile((string) $job['result_path']);

        // Název na disku nese náhodnou část (sdílené úložiště více databází), stažení původní název.
        self::assertMatchesRegularExpression('~^sup-' . $this->supplierId . '/' . $jobId . '-[0-9a-f]{8}-podklady~', (string) $job['result_path']);
        $own = $this->call('GET', $jobId, 'download');
        self::assertSame(200, $own->getStatusCode());
        self::assertSame('application/zip', $own->getHeaderLine('Content-Type'));
        self::assertSame([$jobId], array_column($this->json($this->call('GET', null, 'list')), 'id'));
        self::assertNotNull($this->json($this->call('GET', $jobId))['expires_at']);

        foreach (['status' => ['GET', null], 'download' => ['GET', 'download'], 'cancel' => ['POST', 'cancel'], 'delete' => ['DELETE', null]] as $name => [$method, $suffix]) {
            self::assertSame(404, $this->call($method, $jobId, $suffix, $this->otherUserId)->getStatusCode(), 'Jiný uživatel: ' . $name);
            [$otherCompany] = [$this->company()];
            self::assertSame(404, $this->call($method, $jobId, $suffix, null, $otherCompany)->getStatusCode(), 'Jiná firma: ' . $name);
        }
        self::assertSame([], $this->json($this->call('GET', null, 'list', $this->otherUserId)));

        // Právo k dokumentům odebrané po vytvoření: soubory z balíčku se už nevydají.
        $reduced = $this->call('GET', $jobId, 'download', null, null, ['accounting' => 1, 'purchase_invoices' => 1, 'invoices' => 1]);
        self::assertSame(403, $reduced->getStatusCode());
        self::assertSame('access_changed', $this->json($reduced)['error']['code'] ?? null);
        // Stav úlohy ohlásí tentýž důvod předem, aby UI neotevíralo chybovou odpověď v nové kartě.
        self::assertNull($this->json($this->call('GET', $jobId))['download_error']);
        self::assertSame('access_changed', $this->json($this->call('GET', $jobId, null, null, null,
            ['accounting' => 1, 'purchase_invoices' => 1, 'invoices' => 1]))['download_error']);
        $file = (string) $this->service->resultFile((string) $job['result_path']);
        rename($file, $file . '.bak');
        self::assertSame('file_unavailable', $this->json($this->call('GET', $jobId))['download_error']);
        self::assertSame(410, $this->call('GET', $jobId, 'download')->getStatusCode());
        rename($file . '.bak', $file);

        self::assertSame(200, $this->call('DELETE', $jobId)->getStatusCode());
        self::assertNull($this->jobs->find($jobId, $this->supplierId));
        self::assertNull($this->service->resultFile((string) $job['result_path']), 'Smazání úlohy smaže i ZIP.');
    }

    public function testGenericImportApiDoesNotExposePackages(): void
    {
        $doc = $this->purchase('PF-11', 'DOD-11', 110.00);
        $this->postPurchase($doc, [['518', 'debit', 110.00], ['321', 'credit', 110.00]]);
        $jobId = (int) $this->json($this->start(self::QUERY))['job_id'];
        $this->service->run($jobId);
        $job = $this->jobs->find($jobId, $this->supplierId);
        $file = (string) $this->service->resultFile((string) $job['result_path']);
        $this->files[] = $file;

        // Kolega s právem k importům nepřečte, nezruší ani nesmaže cizí balíček přes obecné API importů.
        $container = Bootstrap::buildContainer();
        $rights = self::ALL + ['utilities.import' => 2, 'reports.export' => 2];
        $args = ['id' => (string) $jobId];
        $actions = [
            'status' => [$container->get(\MyInvoice\Action\Admin\Import\ImportJobStatusAction::class), 'GET'],
            'cancel' => [$container->get(\MyInvoice\Action\Admin\Import\CancelImportJobAction::class), 'POST'],
            'delete' => [$container->get(\MyInvoice\Action\Admin\Import\DeleteImportJobAction::class), 'DELETE'],
        ];
        foreach ($actions as $name => [$action, $method]) {
            $resp = $action($this->request($method, '/', $this->otherUserId, $this->supplierId, $rights), new Psr7Response(), $args);
            self::assertSame(404, $resp->getStatusCode(), 'Obecné API importů: ' . $name);
        }
        // Totéž přes úlohy měsíčního exportu a uzávěrkového balíčku (tabulka import_jobs je společná).
        foreach ([\MyInvoice\Action\Report\MonthlyExportAction::class, \MyInvoice\Action\Report\ClosingPackageAction::class] as $class) {
            $report = $container->get($class);
            foreach (['jobStatus' => 'GET', 'download' => 'GET', 'cancel' => 'POST', 'delete' => 'DELETE'] as $name => $method) {
                $resp = $report->{$name}($this->request($method, '/', $this->otherUserId, $this->supplierId, $rights), new Psr7Response(), $args);
                self::assertSame(404, $resp->getStatusCode(), $class . '::' . $name);
            }
        }
        // Routy exportů pracují jen se svým zdrojem: uzávěrkový balíček přes měsíční export nejde,
        // vlastní měsíční export jde dál zrušit i smazat.
        $monthly = $container->get(\MyInvoice\Action\Report\MonthlyExportAction::class);
        $closing = $this->jobs->create($this->supplierId, 'closing_package', [], $this->userId);
        foreach (['jobStatus' => 'GET', 'cancel' => 'POST', 'delete' => 'DELETE'] as $name => $method) {
            $resp = $monthly->{$name}($this->request($method, '/', $this->userId, $this->supplierId, $rights), new Psr7Response(), ['id' => (string) $closing]);
            self::assertSame(404, $resp->getStatusCode(), 'Uzávěrkový balíček přes měsíční export: ' . $name);
        }
        self::assertNotNull($this->jobs->find($closing, $this->supplierId));
        $this->jobs->delete($closing, $this->supplierId);
        $own = $this->jobs->create($this->supplierId, 'monthly_export', [], $this->userId);
        self::assertSame(200, $monthly->cancel($this->request('POST', '/', $this->userId, $this->supplierId, $rights), new Psr7Response(), ['id' => (string) $own])->getStatusCode());
        self::assertSame('cancelled', $this->jobs->find($own, $this->supplierId)['status'] ?? null);
        self::assertSame(200, $monthly->delete($this->request('DELETE', '/', $this->userId, $this->supplierId, $rights), new Psr7Response(), ['id' => (string) $own])->getStatusCode());
        self::assertNull($this->jobs->find($own, $this->supplierId));

        $closingAction = $container->get(\MyInvoice\Action\Report\ClosingPackageAction::class);
        $ownClosing = $this->jobs->create($this->supplierId, 'closing_package', [], $this->userId);
        self::assertSame(200, $closingAction->cancel($this->request('POST', '/', $this->userId, $this->supplierId, $rights), new Psr7Response(), ['id' => (string) $ownClosing])->getStatusCode());
        self::assertSame('cancelled', $this->jobs->find($ownClosing, $this->supplierId)['status'] ?? null);
        self::assertSame(200, $closingAction->delete($this->request('DELETE', '/', $this->userId, $this->supplierId, $rights), new Psr7Response(), ['id' => (string) $ownClosing])->getStatusCode());
        self::assertNull($this->jobs->find($ownClosing, $this->supplierId));

        // Úlohy dokumentů (hromadné ZIP importy a exporty) balíček podkladů nevydají ani správci.
        $documentJobs = $container->get(\MyInvoice\Action\Document\DocumentJobsAction::class);
        $admin = $this->request('GET', '/', $this->otherUserId, $this->supplierId, $rights)
            ->withAttribute('auth.effective_role', new EffectiveRole(9, 'Syntetický správce', 'superadmin', true, $rights, 'superadmin'));
        // I kdyby výsledek balíčku ležel v úložišti dokumentů, routa úloh dokumentů ho nevydá.
        $docsBase = \MyInvoice\Infrastructure\Config\RuntimePaths::storage('documents');
        @mkdir($docsBase . '/sup-' . $this->supplierId, 0775, true);
        $decoy = 'sup-' . $this->supplierId . '/balicek-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($docsBase . '/' . $decoy, 'zip');
        $this->files[] = $docsBase . '/' . $decoy;
        $foreign = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, ['query' => self::QUERY], $this->userId);
        $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'completed', result_path = ? WHERE id = ?")->execute([$decoy, $foreign]);
        foreach (['status', 'download'] as $name) {
            self::assertSame(404, $documentJobs->{$name}($admin, new Psr7Response(), ['id' => (string) $foreign])->getStatusCode(), 'Úlohy dokumentů: ' . $name);
        }

        $kept = $this->jobs->find($jobId, $this->supplierId);
        self::assertSame('completed', $kept['status'] ?? null);
        self::assertFileExists($file);
        self::assertTrue(ImportJobRepository::hasOwnRoute(['source' => JournalDocumentPackageService::SOURCE]));
    }

    public function testCancelledJobLeavesNoFile(): void
    {
        $doc = $this->purchase('PF-9', 'DOD-9', 90.00);
        $this->postPurchase($doc, [['518', 'debit', 90.00], ['321', 'credit', 90.00]]);
        $jobId = (int) $this->json($this->start(self::QUERY))['job_id'];
        self::assertSame(200, $this->call('POST', $jobId, 'cancel')->getStatusCode());
        self::assertSame('cancelled', $this->jobs->find($jobId, $this->supplierId)['status'], 'Čekající úloha se zruší hned.');

        // Běžící úlohu nejde smazat (worker by soubor dopsal bez úlohy): nejdřív zrušit.
        $busy = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
        $this->jobs->markRunning($busy);
        $delete = $this->call('DELETE', $busy);
        self::assertSame(409, $delete->getStatusCode());
        self::assertSame('still_running', $this->json($delete)['error']['code'] ?? null);
        self::assertSame('running', $this->jobs->find($busy, $this->supplierId)['status'] ?? null);
        $this->jobs->markCancelled($busy);

        // Běžící úloha: worker zrušení zachytí při skládání a soubor nezůstane.
        $running = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
        $this->db->pdo()->prepare('UPDATE import_jobs SET cancel_requested = 1 WHERE id = ?')->execute([$running]);
        $this->service->run($running);
        $job = $this->jobs->find($running, $this->supplierId);
        self::assertSame('cancelled', $job['status']);
        self::assertSame(0, $job['processed'], 'Zrušení se zachytí hned na začátku skládání, ne až na konci.');
        self::assertEmpty($job['result_path']);
        self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $running . '-*') ?: []);

        // Úlohu během skládání ukončil reaper: protokol aktivit nezapíše zrušení, ale skutečný konec.
        $reaped = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
        $this->service->run($reaped, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($reaped): void {
            if ($at === 'packed') {
                $this->jobs->markFailed($reaped, JournalDocumentPackageService::STALE_MESSAGE);
            }
        });
        $logged = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE action = 'report.document_package_finished' AND entity_type = 'import_job' AND entity_id = ? ORDER BY id DESC LIMIT 1");
        $logged->execute([$reaped]);
        self::assertSame('failed', json_decode((string) $logged->fetchColumn(), true)['status'] ?? null);
        self::assertSame('failed', $this->jobs->find($reaped, $this->supplierId)['status'] ?? null);
    }

    public function testRoutesUseAccountingReadLikeTheDocumentList(): void
    {
        $map = new RoutePermissionMap();
        $list = $map->match('GET', '/api/accounting/reports/journal/document-list');
        foreach ([
            ['POST', '/api/accounting/reports/journal/document-package/start'],
            ['GET', '/api/accounting/reports/journal/document-package/jobs'],
            ['GET', '/api/accounting/reports/journal/document-package/jobs/12/download'],
            ['POST', '/api/accounting/reports/journal/document-package/jobs/12/cancel'],
            ['DELETE', '/api/accounting/reports/journal/document-package/jobs/12'],
        ] as [$method, $path]) {
            $route = $map->match($method, $path);
            self::assertNotNull($route, $path);
            self::assertSame($list?->key, $route->key, $method . ' ' . $path);
            self::assertSame(AccessLevel::READ, $route->minimum, $method . ' ' . $path);
            // Licenční brána: stejně jako soupiska patří balíček do účetnictví (komerční funkce).
            self::assertTrue(CommercialFeatureAccess::restrictsApiPath($path), $path);
        }
        self::assertTrue(CommercialFeatureAccess::restrictsApiPath('/api/accounting/reports/journal/document-list'));
    }

    public function testApiTokenMayOnlyReadPackages(): void
    {
        $passed = new class implements \Psr\Http\Server\RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return new Psr7Response(200);
            }
        };
        $base = '/api/accounting/reports/journal/document-package';
        foreach ([
            ['POST', $base . '/start', 'read_write', 403],
            ['POST', $base . '/jobs/12/cancel', 'read_write', 403],
            ['DELETE', $base . '/jobs/12', 'read_write', 403],
            ['GET', $base . '/jobs', 'read', 200],
            ['GET', $base . '/jobs/12/download', 'read', 200],
        ] as [$method, $path, $scope, $status]) {
            $request = (new ServerRequestFactory())->createServerRequest($method, $path)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
                ->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')
                ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => $scope]);
            $response = (new \MyInvoice\Middleware\ApiScopeMiddleware(new \Slim\Psr7\Factory\ResponseFactory()))->process($request, $passed);
            self::assertSame($status, $response->getStatusCode(), $method . ' ' . $path);
            if ($status === 403) {
                self::assertSame('token_write_forbidden', $this->json($response)['error']['code'] ?? null, $method . ' ' . $path);
            }
        }
    }

    public function testTokenCannotDownloadAPackageBuiltWithWiderDocumentVisibility(): void
    {
        $doc = $this->purchase('PF-70', 'DOD-70', 70.00);
        $this->postPurchase($doc, [['518', 'debit', 70.00], ['321', 'credit', 70.00]]);
        $jobId = (int) $this->json($this->start(self::QUERY))['job_id'];
        $this->service->run($jobId);
        $this->files[] = (string) $this->service->resultFile((string) $this->jobs->find($jobId, $this->supplierId)['result_path']);
        // Balíček připravil správce (viditelnost správce v Dokumentech).
        $params = $this->jobs->find($jobId, $this->supplierId)['params'];
        $params['access']['viewer']['viewer_is_admin'] = true;
        $this->db->pdo()->prepare('UPDATE import_jobs SET params = ? WHERE id = ?')->execute([json_encode($params), $jobId]);

        $bearer = $this->request('GET', '/', $this->userId, $this->supplierId, self::ALL)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read']);
        $response = $this->action->download($bearer, new Psr7Response(), ['id' => (string) $jobId]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('token_viewer_limited', $this->json($response)['error']['code'] ?? null, 'Token: oprávnění se nezměnila, jen je token nemá.');
        // Token s plným zápisem má viditelnost uživatele jako relace, takže se oprávnění opravdu změnila.
        $system = $bearer->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write', 'system_write' => true]);
        self::assertSame('access_changed', $this->json($this->action->download($system, new Psr7Response(), ['id' => (string) $jobId]))['error']['code'] ?? null);
        // Přihlášený uživatel bez viditelnosti správce: oprávnění se opravdu liší.
        $session = $this->request('GET', '/', $this->userId, $this->supplierId, self::ALL)->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $response = $this->action->download($session, new Psr7Response(), ['id' => (string) $jobId]);
        self::assertSame('access_changed', $this->json($response)['error']['code'] ?? null);
    }

    public function testFinishedPackageIsNotPartOfTheInstanceExport(): void
    {
        $doc = $this->purchase('PF-10', 'DOD-10', 10.00);
        $this->postPurchase($doc, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
        $jobId = (int) $this->json($this->start(self::QUERY))['job_id'];
        $this->service->run($jobId);
        $path = (string) $this->service->resultFile((string) $this->jobs->find($jobId, $this->supplierId)['result_path']);
        $this->files[] = $path;
        self::assertFileExists($path);
        $files = (new InstanceExportSupplementalFiles($this->db->pdo()))->forSupplier($this->supplierId);
        self::assertSame([], array_filter($files, static fn (array $f): bool => $f['source'] === $path));
    }

    public function testCleanupRemovesFinishedPackagesAfterRetentionLikeMonthlyExports(): void
    {
        // Jako cron s konfigurací, ale měsíční exporty v dočasném data_dir: úklid jde přes celou
        // testovací DB (klon vývojové), se skutečným data_dir by smazal i soubory vývojové instalace.
        $tmpDataDir = sys_get_temp_dir() . '/myucto-retained-' . bin2hex(random_bytes(4));
        $cleaner = new RetainedExportCleaner($this->db, new \MyInvoice\Infrastructure\Config\Config([], $tmpDataDir));
        $sources = $cleaner->sources();
        $made = [];
        foreach ([
            JournalDocumentPackageService::SOURCE => [8, 'completed'],
            JournalDocumentPackageService::SOURCE . ':warnings' => [8, 'completed_with_warnings'],
            'monthly_export' => [8, 'completed'],
            'monthly_export:warnings' => [8, 'completed_with_warnings'],
            'monthly_export:failed' => [8, 'failed'],
            'monthly_export:cancelled' => [8, 'cancelled'],
            'monthly_export:fresh' => [2, 'completed'],
            JournalDocumentPackageService::SOURCE . ':fresh' => [2, 'completed'],
            JournalDocumentPackageService::SOURCE . ':stuck' => [8, 'running'],
        ] as $key => [$age, $status]) {
            $source = explode(':', $key)[0];
            $rel = 'sup-' . $this->supplierId . '/uklid-' . bin2hex(random_bytes(4)) . '.zip';
            $abs = $sources[$source]['base'] . '/' . $rel;
            @mkdir(dirname($abs), 0775, true);
            file_put_contents($abs, 'zip');
            $this->files[] = $abs;
            $id = $this->jobs->create($this->supplierId, $source, [], $this->userId);
            $this->db->pdo()->prepare($status === 'running'
                ? 'UPDATE import_jobs SET status = ?, result_path = ?, created_at = NOW() - INTERVAL ? DAY, updated_at = created_at WHERE id = ?'
                : 'UPDATE import_jobs SET status = ?, result_path = ?, finished_at = NOW() - INTERVAL ? DAY WHERE id = ?')
                ->execute([$status, $rel, $age, $id]);
            $made[$key] = [$id, $abs];
        }
        // Soubor živé úlohy se staré mtime (např. zkopírovaný) není sirotek: úklid se řídí úlohou.
        touch($made[JournalDocumentPackageService::SOURCE . ':fresh'][1], time() - 8 * 86400);
        // Soubory bez úlohy (pád workeru, smazaná úloha, dočasný soubor libzip): starý se uklidí, čerstvý zůstane.
        $orphans = [];
        foreach (['old' => 8, 'fresh' => 2] as $key => $age) {
            $abs = $sources[JournalDocumentPackageService::SOURCE]['base'] . '/sup-' . $this->supplierId . '/999999-sirotek-' . $key . '.zip.AbC123';
            file_put_contents($abs, 'zip');
            touch($abs, time() - $age * 86400);
            $this->files[] = $abs;
            $orphans[$key] = $abs;
        }

        $dead = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, ['query' => self::QUERY], $this->userId);
        $this->jobs->markRunning($dead);
        $this->db->pdo()->prepare('UPDATE import_jobs SET updated_at = NOW() - INTERVAL 20 MINUTE WHERE id = ?')->execute([$dead]);

        $report = $cleaner->purge();

        self::assertGreaterThanOrEqual(1, $report['document_package_jobs']);
        self::assertGreaterThanOrEqual(1, $report['monthly_export_jobs']);
        // Úloha s mrtvým workerem, ke které se autor už nevrátil (reaper běží jen v dialogu), neuvízne navždy.
        foreach ([JournalDocumentPackageService::SOURCE, JournalDocumentPackageService::SOURCE . ':warnings', 'monthly_export',
            'monthly_export:failed', 'monthly_export:cancelled',
            JournalDocumentPackageService::SOURCE . ':stuck'] as $key) {
            self::assertNull($this->jobs->find($made[$key][0], $this->supplierId), $key);
            self::assertFileDoesNotExist($made[$key][1], $key);
        }
        // Měsíční export „hotovo s upozorněními“ úklid nechává jako dřív (beze změny chování).
        $kept = $made['monthly_export:warnings'];
        self::assertNotNull($this->jobs->find($kept[0], $this->supplierId), 'Měsíční export s upozorněními zůstává jako dřív.');
        self::assertFileExists($kept[1]);
        self::assertNotNull($this->jobs->find($made['monthly_export:fresh'][0], $this->supplierId), 'Měsíční export mladší než 7 dní zůstává.');
        self::assertFileExists($made['monthly_export:fresh'][1]);
        $fresh = $made[JournalDocumentPackageService::SOURCE . ':fresh'];
        self::assertNotNull($this->jobs->find($fresh[0], $this->supplierId), 'Balíček mladší než 7 dní zůstává.');
        self::assertFileExists($fresh[1]);
        self::assertFileDoesNotExist($orphans['old'], 'Starý soubor bez úlohy se uklidí.');
        // Čerstvě uvízlou úlohu (worker přestal odpovídat) ukončí úklid hned, ne až za 7 dní.
        self::assertGreaterThanOrEqual(1, $report['document_package_stale']);
        $reaped = $this->jobs->find($dead, $this->supplierId);
        self::assertSame('failed', $reaped['status'] ?? null);
        self::assertSame(JournalDocumentPackageService::STALE_MESSAGE, $reaped['last_error'] ?? null);
        self::assertFileExists($orphans['fresh'], 'Čerstvý soubor bez úlohy (právě se ukládá) zůstane.');
        self::assertSame(JournalDocumentPackageService::RETENTION_DAYS, RetainedExportCleaner::RETENTION_DAYS);
    }

    public function testPackageReplaysEveryFilterTheJournalSends(): void
    {
        $root = dirname(__DIR__, 4);
        preg_match_all('/\$q\[\'([a-z_]+)\'\]/',(string) file_get_contents($root . '/api/src/Service/Accounting/Reports/JournalListFilterParser.php'), $m);
        $parsed = array_values(array_unique($m[1]));
        sort($parsed);
        $keys = JournalListFilterParser::QUERY_KEYS;
        sort($keys);
        self::assertSame($parsed, $keys, 'QUERY_KEYS parseru = parametry, které parser čte.');
        self::assertSame(JournalListFilterParser::QUERY_KEYS, JournalDocumentPackageService::QUERY_KEYS);

        $ts = (string) file_get_contents($root . '/web/src/api/listQueries.ts');
        $start = strpos($ts, 'export function journalListFilterParams(');
        self::assertNotFalse($start);
        $body = substr($ts, $start, strpos($ts, "\n}\n", $start) - $start);
        preg_match_all('/params\.([a-z_]+) =/', $body, $f);
        self::assertNotEmpty($f[1]);
        self::assertSame([], array_values(array_diff(array_unique($f[1]), JournalListFilterParser::QUERY_KEYS)),
            'Každý filtr, který Deník posílá, balíček uloží a přehraje.');
    }

    public function testIssuedInvoiceAttachmentsAndLegacyOriginalsWithoutHash(): void
    {
        $invoice = $this->invoice('VF-50');
        $this->posting->postDocument($this->supplierId, 'invoice', $invoice, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $bytes = 'synteticky vykaz prace';
        $sha = hash('sha256', $bytes);
        $filename = substr($sha, 0, 8) . '-vykaz.xlsx';
        $dir = \MyInvoice\Repository\InvoiceAttachmentRepository::dirFor($this->supplierId, $invoice);
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/' . $filename, $bytes);
        $this->files[] = $dir . '/' . $filename;
        $this->db->pdo()->prepare('INSERT INTO invoice_attachments (invoice_id, filename, original_name, mime_type, sha256, size_bytes, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$invoice, $filename, 'vykaz.xlsx', 'application/octet-stream', $sha, strlen($bytes), $this->userId]);
        // Starší přijatá faktura bez otisku PDF a tentýž soubor v Dokumentech.
        $legacy = $this->purchase('PF-51', 'DOD-51', 51.00);
        $this->postPurchase($legacy, [['518', 'debit', 51.00], ['321', 'credit', 51.00]]);
        $this->purchasePdf($legacy, '%PDF-1.4 stara faktura 51', 'faktura-51.pdf');
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET pdf_hash = NULL WHERE id = ?')->execute([$legacy]);
        $this->dmsDocument('sken-51.pdf', '%PDF-1.4 stara faktura 51', 'purchase_invoice', $legacy);

        // Vydaná faktura s dokumentem, jehož soubor na disku chybí, a s přílohou: příloha originál nezastoupí.
        $lost = $this->invoice('VF-52');
        $this->posting->postDocument($this->supplierId, 'invoice', $lost, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $lostDoc = $this->dmsDocument('sken-52.pdf', '%PDF-1.4 sken 52', 'invoice', $lost);
        $row = $this->db->pdo()->query('SELECT sha256, filename FROM documents WHERE id = ' . $lostDoc)->fetch(\PDO::FETCH_ASSOC);
        unlink($this->documentStorage->pathFor($this->supplierId, (string) $row['sha256'], (string) $row['filename']));
        $att = 'synteticka priloha 52';
        $attDir = \MyInvoice\Repository\InvoiceAttachmentRepository::dirFor($this->supplierId, $lost);
        @mkdir($attDir, 0775, true);
        file_put_contents($attDir . '/priloha-52.pdf', $att);
        $this->files[] = $attDir . '/priloha-52.pdf';
        $this->db->pdo()->prepare('INSERT INTO invoice_attachments (invoice_id, filename, original_name, mime_type, sha256, size_bytes, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$lost, 'priloha-52.pdf', 'priloha-52.pdf', 'application/pdf', hash('sha256', $att), strlen($att), $this->userId]);
        // Faktura vystavená v aplikaci, jejíž výkaz z disku zmizel: chybí podklad, ne originál.
        $gone = $this->invoice('VF-53');
        $this->posting->postDocument($this->supplierId, 'invoice', $gone, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->db->pdo()->prepare('INSERT INTO invoice_attachments (invoice_id, filename, original_name, mime_type, sha256, size_bytes, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$gone, 'zmizely-53.xlsx', 'zmizely-53.xlsx', 'application/octet-stream', hash('sha256', 'x'), 1, $this->userId]);

        $query = ['line_account_from' => '5', 'line_account_to' => '6'];
        [$zip, $entries] = $this->runPackage($query, $this->access(self::ALL));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $checklist = $this->checklist((string) $zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertStringContainsString('VF-50', $checklist['Vystavené faktury bez přiloženého originálu (doklad je vystavený v aplikaci)'][1] ?? '');
        $in = static fn (array $entries, string $no): array => array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, '-' . $no . '/')));
        self::assertCount(1, $in($entries, 'VF-50'));
        self::assertStringEndsWith('/vykaz.xlsx', $in($entries, 'VF-50')[0], 'Příloha vydané faktury je ve složce řádku.');
        self::assertCount(1, $in($entries, 'PF-51'), 'Originál bez otisku a stejný soubor v Dokumentech jsou ve složce jen jednou.');
        $statuses = [];
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $statuses[(string) $sheet->getCell('C' . $r)->getValue()] = (string) $sheet->getCell('Q' . $r)->getValue();
        }
        self::assertSame('Vystavená v aplikaci, originál nepřiložen — vykaz.xlsx', $statuses['VF-50'] ?? '',
            'Příloha faktury vystavené v aplikaci není její originál.');
        self::assertStringStartsWith('Soubor originálu chybí v úložišti', $statuses['VF-52'] ?? '',
            'Chybějící dokument faktury nezakryje její příloha.');
        self::assertStringStartsWith('Vystavená v aplikaci', $statuses['VF-53'] ?? '');
        $missingFiles = $checklist['Soubor podkladu chybí v úložišti (evidence ho uvádí, na disku není)'][1] ?? '';
        self::assertStringContainsString('VF-53', $missingFiles);
        self::assertStringContainsString('VF-52', $missingFiles);

        // Bez práva k vydaným fakturám příloha nejde a řádek je nepřístupný.
        [$zip, $entries] = $this->runPackage($query, $this->access(['accounting' => 1, 'documents' => 1, 'purchase_invoices' => 1]));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertSame([], $in($entries, 'VF-50'));
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            if ($sheet->getCell('C' . $r)->getValue() === 'VF-50') {
                self::assertSame('Vystavená v aplikaci, originál nepřiložen — část podkladů nepřístupná (chybí oprávnění)',
                    (string) $sheet->getCell('Q' . $r)->getValue());
            }
        }
    }

    public function testPackagesAreCappedAndDeadWorkersAreClosedOnListing(): void
    {
        $doc = $this->purchase('PF-60', 'DOD-60', 60.00);
        $this->postPurchase($doc, [['518', 'debit', 60.00], ['321', 'credit', 60.00]]);
        $ids = [];
        for ($i = 0; $i < JournalDocumentPackageService::MAX_KEPT; $i++) {
            $ids[] = $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, [], $this->userId);
            $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'failed', finished_at = NOW() WHERE id = ?")->execute([$id]);
        }
        $refused = $this->start(self::QUERY);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('too_many_packages', $this->json($refused)['error']['code'] ?? null);
        self::assertCount(JournalDocumentPackageService::MAX_KEPT, $this->json($this->call('GET', null, 'list')), 'Seznam ukáže všechny uchovávané balíčky.');

        // Spadlý worker: úloha visí jako running; načtení seznamu ji ukončí s hláškou balíčku.
        $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'running', finished_at = NULL, updated_at = NOW() - INTERVAL 20 MINUTE WHERE id = ?")->execute([$ids[0]]);
        $list = $this->json($this->call('GET', null, 'list'));
        $dead = array_values(array_filter($list, static fn (array $j): bool => $j['id'] === $ids[0]))[0] ?? [];
        self::assertSame('failed', $dead['status'] ?? null);
        self::assertSame(JournalDocumentPackageService::STALE_MESSAGE, $dead['last_error'] ?? null);

        self::assertSame(200, $this->call('DELETE', $ids[1])->getStatusCode());
        self::assertSame(201, $this->start(self::QUERY)->getStatusCode(), 'Po smazání staršího jde připravit další.');
    }

    public function testChecklistCellFitsTheExcelLimit(): void
    {
        $parts = array_map(static fn (int $i): string => sprintf('%04d %s', $i, str_repeat('X', 40)), range(1, 1000));
        $cell = JournalDocumentPackageService::cellList($parts);
        self::assertLessThanOrEqual(32767, mb_strlen($cell));
        self::assertMatchesRegularExpression('/ … a další \d+$/u', $cell);
        preg_match('/ … a další (\d+)$/u', $cell, $m);
        self::assertSame(1000, substr_count($cell, 'XXXX, ') + 1 + (int) $m[1], 'Zkrácený výčet uvede přesný počet zbylých dokladů.');
        self::assertSame('a, b', JournalDocumentPackageService::cellList(['a', 'b']));
    }

    /** Rozdělený doklad: k doložení jen díl dimenze, úhrady vždy v plné výši; bez práva na sken se částky nemění. */
    public function testPaymentsAreInThePackageSheetAndChecklist(): void
    {
        $split = $this->purchase('PF-U1', 'DOD-U1', 12000.00);
        $this->postPurchase($split, [
            ['518', 'debit', 7000.00, ['dimensions' => [$this->type => $this->valueA]]],
            ['518', 'debit', 5000.00, ['dimensions' => [$this->type => $this->valueB]]],
            ['321', 'credit', 12000.00],
        ]);
        $this->purchasePdf($split, '%PDF-1.4 sken', 'sken-u1.pdf');
        $pdo = $this->db->pdo();
        foreach ([4000, 8000] as $amount) {
            $tx = $this->bankTransaction(-$amount);
            $pdo->prepare("UPDATE bank_statements SET supplier_id = ?, statement_number = '3' WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)")->execute([$this->supplierId, $tx]);
            $pdo->prepare("UPDATE bank_transactions SET counterparty_name = '=Příjemce', posted_at = ? WHERE id = ?")->execute(['2099-05-0' . ($amount / 4000), $tx]);
            $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, ?)')->execute([$this->supplierId, $tx, $split, $amount]);
        }
        $open = $this->purchase('PF-U2', 'DOD-U2', 70.00);
        $this->postPurchase($open, [['518', 'debit', 70.00, ['dimensions' => [$this->type => $this->valueA]]], ['321', 'credit', 70.00]]);

        $rights = ['bank' => 1] + self::ALL;
        foreach ([[$this->valueA, 7000.0, $rights], [$this->valueB, 5000.0, $rights], [$this->valueA, 7000.0, ['documents' => 0] + $rights]] as [$value, $amount, $granted]) {
            [$zip] = $this->runPackage(self::QUERY + ['dimension_value_id' => (string) $value], $this->access($granted));
            $bytes = $zip->getFromName('soupiska.xlsx');
            self::assertNotFalse($zip->locateName('sken-u1.pdf', \ZipArchive::FL_NODIR));
            $zip->close();
            $sheet = $this->sheet($bytes);
            self::assertSame(['Úhrada', 'Doložení úhrady', null], [$sheet->getCell('R8')->getValue(), $sheet->getCell('S8')->getValue(), $sheet->getCell('T8')->getValue()]);
            self::assertSame(['PF-U1', $amount, 'Uhrazeno', 'Souhrn z evidované úhrady'], [$sheet->getCell('C9')->getValue(), (float) $sheet->getCell('O9')->getValue(),
                $sheet->getCell('R9')->getValue(), $sheet->getCell('S9')->getValue()]);
            $payments = $sheet->getParent()->getSheetByName('Úhrady');
            self::assertNotNull($payments);
            self::assertSame('Naše číslo', $payments->getCell('B5')->getValue());
            self::assertSame([[1, 'PF-U1', 'Banka', 4000.0, 'CZK', 4000.0, '=Příjemce', 'výpis 3'], [1, 'PF-U1', 'Banka', 8000.0, 'CZK', 8000.0, '=Příjemce', 'výpis 3']],
                array_map(static fn (int $r): array => [(int) $payments->getCell('A' . $r)->getValue(), $payments->getCell('B' . $r)->getValue(), $payments->getCell('C' . $r)->getValue(),
                    (float) $payments->getCell('E' . $r)->getValue(), $payments->getCell('G' . $r)->getValue(), (float) $payments->getCell('H' . $r)->getValue(),
                    $payments->getCell('L' . $r)->getValue(), $payments->getCell('P' . $r)->getValue()], [6, 7]));
            self::assertNull($payments->getCell('A8')->getValue());
            self::assertSame([45.0, 45.0], [$payments->getColumnDimension('O')->getWidth(), $payments->getColumnDimension('Q')->getWidth()]);
            $missing = array_values(array_filter($this->checklist($bytes), static fn (string $k): bool => str_starts_with($k, 'Úhrada bez podkladu'), ARRAY_FILTER_USE_KEY));
            self::assertSame([$value === $this->valueA ? [1, '2 PF-U2'] : [0, '']], $missing);
        }

        // Díl dimenze zůstává i bez práva na sken.
        [$zip] = $this->runPackage(self::QUERY + ['dimension_value_id' => (string) $this->valueA], $this->access(['purchase_invoices' => 0, 'documents' => 0] + $rights));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        $due = array_map(static fn (int $r): float => (float) $sheet->getCell('O' . $r)->getCalculatedValue(), range(9, $sheet->getHighestRow()));
        self::assertSame([7000.0, 70.0, 7070.0], array_values(array_filter($due)));

        // Sken přijaté faktury patří k právu na přijaté faktury: bez něj tu není ani jeho název a odkaz.
        [$zip] = $this->runPackage(self::QUERY, $this->access(['purchase_invoices' => 0, 'documents' => 0] + $rights));
        $bytes = $zip->getFromName('soupiska.xlsx');
        self::assertSame(1, $zip->numFiles);
        $zip->close();
        $sheet = $this->sheet($bytes);
        self::assertStringNotContainsString('sken-u1', json_encode(array_map(static fn ($ws): array => $ws->toArray(), $sheet->getParent()->getAllSheets()), JSON_THROW_ON_ERROR));
        $due = array_map(static fn (int $r): float => (float) $sheet->getCell('O' . $r)->getCalculatedValue(), range(9, $sheet->getHighestRow()));
        self::assertSame([12000.0, 70.0, 12070.0], array_values(array_filter($due)), 'K doložení a celkem se bez práva nemění.');
        self::assertSame(['bez oprávnění', 'bez oprávnění'], [$sheet->getCell('R9')->getValue(), $sheet->getCell('S9')->getValue()]);
        self::assertSame('K dokladům soupisky není žádná zobrazitelná úhrada.', $sheet->getParent()->getSheetByName('Úhrady')->getCell('A6')->getValue());
        self::assertSame([[0, ''], [2, '1 PF-U1, 2 PF-U2']], array_values(array_filter($this->checklist($bytes), static fn (string $k): bool => str_starts_with($k, 'Úhrada '), ARRAY_FILTER_USE_KEY)));
    }

    /** Úhrady se čtou až při sestavení: párování zrušené po zadání úlohy v balíčku není. */
    public function testPaymentUnmatchedAfterTheJobWasCreatedIsNotListed(): void
    {
        $doc = $this->purchase('PF-U4', 'DOD-U4', 40.00);
        $this->postPurchase($doc, [['518', 'debit', 40.00], ['321', 'credit', 40.00]]);
        $pdo = $this->db->pdo();
        $tx = $this->bankTransaction(-40);
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, 40)')->execute([$this->supplierId, $tx, $doc]);
        $jobId = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(['bank' => 1] + self::ALL), 'prepared_by' => 'Syntetická účetní'], $this->userId);
        $pdo->prepare('DELETE FROM payment_matches WHERE bank_transaction_id = ?')->execute([$tx]);
        $this->service->run($jobId);
        $path = (string) $this->service->resultFile((string) $this->jobs->find($jobId, $this->supplierId)['result_path']);
        $this->files[] = $path;

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $sheet = $this->sheet((string) $zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertSame(['Neuhrazeno', 'Chybí podklad'], [$sheet->getCell('R9')->getValue(), $sheet->getCell('S9')->getValue()]);
        self::assertSame('K dokladům soupisky není žádná zobrazitelná úhrada.', $sheet->getParent()->getSheetByName('Úhrady')->getCell('A6')->getValue());
    }

    /** Údaje úhrad jsou v balíčku podle práv k přijatým fakturám, bance a pokladně, jejich odebrání po vytvoření zneplatní stažení. */
    public function testLosingPaymentRightBlocksTheDownload(): void
    {
        $doc = $this->purchase('PF-U3', 'DOD-U3', 30.00);
        $this->postPurchase($doc, [['518', 'debit', 30.00], ['321', 'credit', 30.00]]);
        $rights = ['bank' => 1] + self::ALL;
        $jobId = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access($rights), 'prepared_by' => 'Syntetická účetní'], $this->userId);
        $this->service->run($jobId);
        $this->files[] = (string) $this->service->resultFile((string) $this->jobs->find($jobId, $this->supplierId)['result_path']);

        self::assertSame(200, $this->call('GET', $jobId, 'download', null, null, $rights)->getStatusCode());
        foreach (['bank', 'cash', 'purchase_invoices', 'other_items'] as $lost) {
            $denied = $this->call('GET', $jobId, 'download', null, null, [$lost => 0] + $rights);
            self::assertSame(403, $denied->getStatusCode(), $lost);
            self::assertSame('access_changed', $this->json($denied)['error']['code'] ?? null, $lost);
        }
    }

    public function testStandaloneDocumentListKeepsItsColumns(): void
    {
        $doc = $this->purchase('PF-11', 'DOD-11', 11.00);
        $this->postPurchase($doc, [['518', 'debit', 11.00], ['321', 'credit', 11.00]]);
        $out = $this->xlsx->journalDocumentList($this->list->build($this->supplierId, [], '5', '5'));
        $tmp = tempnam(sys_get_temp_dir(), 'balicek_') . '.xlsx';
        file_put_contents($tmp, $out['bytes']);
        try {
            $book = IOFactory::load($tmp);
        } finally {
            @unlink($tmp);
        }
        self::assertSame(['Soupiska dokladů'], $book->getSheetNames(), 'Samostatná soupiska nemá kontrolní seznam.');
        self::assertSame('O', $book->getActiveSheet()->getHighestColumn(), 'Samostatná soupiska nemá sloupce balíčku.');
    }

    // ── pomocné ────────────────────────────────────────────────────────────

    /**
     * @param array<string,string> $query
     * @param array<string,mixed> $access
     * @return array{0:\ZipArchive, 1:list<string>}
     */
    public function testMissingArchiveFileDoesNotHideTheSameDocumentFromDocuments(): void
    {
        // Originál v archivu se ztratil, tentýž obsah je v Dokumentech: složka nesmí zůstat prázdná.
        $doc = $this->purchase('PF-20', 'DOD-20', 20.00);
        $this->postPurchase($doc, [['518', 'debit', 20.00], ['321', 'credit', 20.00]]);
        $archived = $this->purchasePdf($doc, '%PDF-1.4 faktura PF-20', 'Faktura PF-20.pdf');
        $this->dmsDocument('Faktura PF-20.pdf', '%PDF-1.4 faktura PF-20', 'purchase_invoice', $doc);
        unlink($archived);

        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(self::ALL));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        self::assertContains('0001-PF-20/Faktura_PF-20.pdf', $entries);
        self::assertSame('Originál přiložen — Faktura_PF-20.pdf', $sheet->getCell('Q9')->getValue());
    }

    public function testMissingOriginalIsNotReportedAsAttachedBecauseOfTheAccountingDocument(): void
    {
        $doc = $this->purchase('PF-21', 'DOD-21', 21.00);
        $this->postPurchase($doc, [['518', 'debit', 21.00], ['321', 'credit', 21.00]]);
        unlink($this->purchasePdf($doc, '%PDF-1.4 ztracena', 'ztracena.pdf'));
        $internal = $this->internalDocument('ID-21', 5.00);
        $this->dmsDocument('tajna.pdf', '%PDF-1.4 tajna', 'internal_document', $internal['id']);
        // Druhý doklad: chybí soubor originálu a zároveň oprávnění k Dokumentům.
        $both = $this->purchase('PF-22', 'DOD-22', 22.00);
        $this->postPurchase($both, [['518', 'debit', 22.00], ['321', 'credit', 22.00]]);
        unlink($this->purchasePdf($both, '%PDF-1.4 ztracena 2', 'ztracena2.pdf'));
        $this->dmsDocument('sken.pdf', '%PDF-1.4 sken', 'purchase_invoice', $both);

        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(['accounting' => 1, 'purchase_invoices' => 1], true));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $checklist = $this->checklist((string) $zip->getFromName('soupiska.xlsx'));
        $zip->close();
        $rows = [];
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $rows[(string) $sheet->getCell('C' . $r)->getValue()] = (string) $sheet->getCell('Q' . $r)->getValue();
        }
        self::assertContains('0001-PF-21/ucetni-doklad.pdf', $entries);
        self::assertStringStartsWith('Soubor originálu chybí v úložišti', $rows['PF-21'], 'Účetní doklad není originál.');
        self::assertStringStartsWith('Soubor originálu chybí v úložišti', $rows['PF-22']);
        self::assertStringContainsString('PF-22', $checklist['Část podkladů nepřístupná (chybí oprávnění)'][1] ?? '',
            'Chybějící oprávnění k Dokumentům se u chybějícího souboru neztratí.');

        // Soubor z Dokumentů zmizí až po přípravě soupisky: složka nese jen účetní doklad.
        $scan = $this->purchase('PF-27', 'DOD-27', 27.00);
        $this->postPurchase($scan, [['518', 'debit', 27.00], ['321', 'credit', 27.00]]);
        $scanId = $this->dmsDocument('sken-27.pdf', '%PDF-1.4 sken 27', 'purchase_invoice', $scan);
        $row = $this->db->pdo()->query('SELECT sha256, filename FROM documents WHERE id = ' . $scanId)->fetch(\PDO::FETCH_ASSOC);
        unlink($this->documentStorage->pathFor($this->supplierId, (string) $row['sha256'], (string) $row['filename']));
        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(self::ALL, true));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $zip->close();
        $rows = [];
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $rows[(string) $sheet->getCell('C' . $r)->getValue()] = (string) $sheet->getCell('Q' . $r)->getValue();
        }
        $scanEntries = array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, '-PF-27/')));
        self::assertCount(1, $scanEntries, implode(', ', $scanEntries));
        self::assertStringEndsWith('-PF-27/ucetni-doklad.pdf', $scanEntries[0]);
        self::assertStringStartsWith('Soubor originálu chybí v úložišti', $rows['PF-27'] ?? '',
            'Soubor z Dokumentů chybějící při skládání ZIPu není „Originál přiložen“.');
    }

    public function testDocumentBringsAllItsActiveFilesIntoTheRowFolder(): void
    {
        $doc = $this->purchase('PF-40', 'DOD-40', 40.00);
        $this->postPurchase($doc, [['518', 'debit', 40.00], ['321', 'credit', 40.00]]);
        $documentId = $this->dmsDocument('sken-40.pdf', '%PDF-1.4 sken 40', 'purchase_invoice', $doc);
        // Hlavní soubor (stejný obsah jako dokument), příloha, odpojený podpis a smazaná příloha.
        $this->documentFile($documentId, 'primary', 'sken-40.pdf', '%PDF-1.4 sken 40');
        $this->documentFile($documentId, 'attachment', 'dodaci-list-40.pdf', '%PDF-1.4 dodaci list 40');
        $this->documentFile($documentId, 'attachment', 'sken-40.pdf.p7s', 'podpis 40');
        $this->documentFile($documentId, 'attachment', 'smazana-40.pdf', '%PDF-1.4 smazana 40', true);

        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(self::ALL));
        $sheet = $this->sheet($zip->getFromName('soupiska.xlsx'));
        $folder = '';
        foreach ($entries as $entry) {
            if (str_contains($entry, '-PF-40/')) {
                $folder = dirname($entry);
            }
        }
        $inFolder = array_values(array_filter($entries, static fn (string $e): bool => dirname($e) === $folder));
        sort($inFolder);
        self::assertSame([$folder . '/dodaci-list-40.pdf', $folder . '/sken-40.pdf', $folder . '/sken-40.pdf.p7s'], $inFolder,
            'Ve složce řádku jsou všechny aktivní soubory dokumentu, hlavní soubor jen jednou, smazaný ne.');
        self::assertSame('podpis 40', $zip->getFromName($folder . '/sken-40.pdf.p7s'), 'Podpis jde beze změny.');
        $zip->close();
        $status = '';
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            if ($sheet->getCell('C' . $r)->getValue() === 'PF-40') {
                $status = (string) $sheet->getCell('Q' . $r)->getValue();
            }
        }
        self::assertStringStartsWith('Originál přiložen', $status);

        // Bez práva k Dokumentům se nepřiloží ani soubory dokumentu.
        [$zip, $entries] = $this->runPackage(self::QUERY, $this->access(['accounting' => 1, 'purchase_invoices' => 1]));
        $zip->close();
        self::assertSame([], array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, '-PF-40/'))));
    }

    public function testFilesOfOtherKindsAndSignaturesLandInTheirRowFolder(): void
    {
        // Vydaná faktura s převzatým originálem (imported_pdf_path) a právem na vydané faktury.
        $invoice = $this->invoice('VF-30');
        $this->posting->postDocument($this->supplierId, 'invoice', $invoice, self::lines([['311', 'debit', 300.00], ['602', 'credit', 300.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $issuedRoot = Bootstrap::buildContainer()->get(IssuedInvoiceOriginalPdfStore::class)->archiveRoot();
        $rel = 'supplier-' . $this->supplierId . '/balicek-' . bin2hex(random_bytes(4)) . '.pdf';
        @mkdir(dirname($issuedRoot . '/' . $rel), 0775, true);
        file_put_contents($issuedRoot . '/' . $rel, '%PDF-1.4 vydana');
        $this->files[] = $issuedRoot . '/' . $rel;
        $this->db->pdo()->prepare('UPDATE invoices SET imported_pdf_path = ?, imported_pdf_original_name = ?, imported_pdf_size_bytes = 15, imported_pdf_hash = ? WHERE id = ?')
            ->execute([$rel, 'prevzata.pdf', hash('sha256', '%PDF-1.4 vydana'), $invoice]);
        // Bankovní pohyb s potvrzením v Dokumentech (doc_kind bank → entity_type bank_transaction).
        $bank = $this->bankTransaction(-25.00);
        $this->posting->postDocument($this->supplierId, 'bank', $bank, self::lines([['568', 'debit', 25.00], ['221', 'credit', 25.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->dmsDocument('potvrzeni.pdf', '%PDF-1.4 potvrzeni', 'bank_transaction', $bank);
        // Interní doklad: dva soubory stejného jména, dlouhý název, rezervovaný název Windows,
        // dokument navázaný na zápis a odpojený podpis bez vlastní vazby.
        $internal = $this->internalDocument('ID-30', 30.00);
        $this->dmsDocument('priloha.pdf', '%PDF-1.4 prvni', 'internal_document', $internal['id']);
        $second = $this->dmsDocument('priloha.pdf', '%PDF-1.4 druha', 'internal_document', $internal['id']);
        $this->dmsDocument(str_repeat('a', 120) . '.pdf', '%PDF-1.4 dlouhy', 'internal_document', $internal['id']);
        $this->dmsDocument('CON.pdf', '%PDF-1.4 con', 'internal_document', $internal['id']);
        $this->dmsDocument('k-zapisu.pdf', '%PDF-1.4 k zapisu', 'journal_entry', $internal['entry']);
        $signature = $this->dmsDocument('priloha.pdf.p7s', 'synteticky podpis', 'internal_document', $internal['id'], ['signature_for_id' => $second]);
        $this->db->pdo()->prepare('DELETE FROM document_links WHERE document_id = ?')->execute([$signature]);
        // Soukromý dokument kolegy ani jeho podpis se nepřibalí. (Vazbu dokumentu na entitu jiné
        // firmy odmítne už trigger document_links, proto ji test nesimuluje.)
        $private = $this->dmsDocument('cizi.pdf', '%PDF-1.4 cizi', 'internal_document', $internal['id'], ['scope' => 'user', 'owner_user_id' => $this->otherUserId]);
        $foreignSig = $this->dmsDocument('cizi.pdf.p7s', 'cizi podpis', 'internal_document', $internal['id'], ['signature_for_id' => $private]);
        $this->db->pdo()->prepare('DELETE FROM document_links WHERE document_id = ?')->execute([$foreignSig]);

        [$zip, $entries] = $this->runPackage(['line_account_from' => '5', 'line_account_to' => '6'], $this->access(self::BANK));
        $zip->close();
        $byFolder = [];
        foreach ($entries as $entry) {
            if (str_contains($entry, '/')) {
                [$folder, $name] = explode('/', $entry, 2);
                $byFolder[preg_replace('/^\d{4}-?/', '', $folder)][] = $name;
            }
        }
        self::assertContains('prevzata.pdf', $byFolder['VF-30'] ?? []);
        $bankFolder = array_values(array_filter(array_keys($byFolder), static fn (string $f): bool => in_array('potvrzeni.pdf', $byFolder[$f], true)));
        self::assertCount(1, $bankFolder, 'Potvrzení k bankovnímu pohybu je ve složce pohybu.');
        $files = $byFolder['ID-30'] ?? [];
        self::assertContains('priloha.pdf', $files);
        self::assertContains('priloha-2.pdf', $files, 'Stejné jméno dostane pořadí.');
        self::assertContains('priloha.pdf.p7s', $files, 'Odpojený podpis jde se svým dokumentem.');
        self::assertContains('k-zapisu.pdf', $files, 'Dokument navázaný na zápis dokladu.');
        self::assertContains('_CON.pdf', $files);
        $long = array_values(array_filter($files, static fn (string $f): bool => str_starts_with($f, 'aaaa')));
        self::assertSame([str_repeat('a', 76) . '.pdf'], $long, 'Název se zkrátí na 80 znaků s příponou.');
        foreach (['cizi.pdf', 'cizi.pdf.p7s'] as $foreign) {
            self::assertNotContains($foreign, $files, $foreign);
        }
    }

    public function testPayrollEvidenceFollowsThePayrollRightOfTheAuthor(): void
    {
        $internal = $this->internalDocument('ID-40', 40.00);
        $protocol = $this->dmsDocument('protokol-cssz.pdf', '%PDF-1.4 syntetický protokol', 'journal_entry', $internal['entry']);
        $this->db->pdo()->prepare(
            'INSERT INTO submission_inbox_messages (supplier_id, environment, channel, external_message_id, subject, classification, document_id, raw_sha256)
             VALUES (?, "test", "isds", ?, "Syntetický protokol", "cssz_protocol", ?, ?)'
        )->execute([$this->supplierId, 'synthetic-zp-' . bin2hex(random_bytes(6)), $protocol, hash('sha256', '%PDF-1.4 syntetický protokol')]);
        $query = ['line_account_from' => '5', 'line_account_to' => '6'];
        $folderFiles = static function (array $entries): array {
            return array_values(array_filter($entries, static fn (string $e): bool => (bool) preg_match('~^\d{4}-?ID-40/~', $e)));
        };

        // Bez práva k mzdovým podáním (a bez přihlášení v aplikaci) protokol v balíčku není.
        [$zip, $entries] = $this->runPackage($query, $this->access(self::ALL));
        $zip->close();
        self::assertSame([], array_filter($folderFiles($entries), static fn (string $e): bool => str_ends_with($e, 'protokol-cssz.pdf')));

        // Účetní s právem k mzdovým podáním ho v aplikaci vidí, a proto ho dostane i do balíčku.
        $payroll = self::ALL + ['payroll.submissions' => 1];
        $session = $this->request('GET', '/', $this->userId, $this->supplierId, $payroll)->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $access = JournalDocumentPackageService::accessFromRequest($session, false);
        [$zip, $entries] = $this->runPackage($query, $access);
        $zip->close();
        self::assertNotSame([], array_filter($folderFiles($entries), static fn (string $e): bool => str_ends_with($e, 'protokol-cssz.pdf')));

        // Po odebrání mzdového práva se už hotový balíček nevydá.
        $jobId = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => $query, 'access' => $access], $this->userId);
        $this->service->run($jobId);
        $this->files[] = (string) $this->service->resultFile((string) $this->jobs->find($jobId, $this->supplierId)['result_path']);
        $args = ['id' => (string) $jobId];
        $withRight = $this->action->download($session, new Psr7Response(), $args);
        self::assertSame(200, $withRight->getStatusCode());
        $without = $this->request('GET', '/', $this->userId, $this->supplierId, self::ALL)->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $denied = $this->action->download($without, new Psr7Response(), $args);
        self::assertSame(403, $denied->getStatusCode());
        self::assertSame('access_changed', $this->json($denied)['error']['code'] ?? null);
    }

    public function testViewerFlagsMatterOnlyWhenDocumentsWereIncluded(): void
    {
        $payroll = ['viewer_is_admin' => false, 'viewer_can_view_payroll_documents' => true];
        $lost = ['viewer_is_admin' => false, 'viewer_can_view_payroll_documents' => false];
        $base = ['purchase_invoices' => true, 'other_items' => true, 'invoices' => true, 'accounting_document' => []];
        // Balíček z doby bez uloženého práva k ostatním položkám ho vyžaduje také.
        $old = array_diff_key($base, ['other_items' => true]);
        self::assertTrue(JournalDocumentPackageService::accessStillGranted($old, $base));
        self::assertFalse(JournalDocumentPackageService::accessStillGranted($old, ['other_items' => false] + $base));
        // Bez práva k Dokumentům šly do balíčku jen originály faktur: ztráta mzdové viditelnosti stažení nebrání.
        self::assertTrue(JournalDocumentPackageService::accessStillGranted(
            $base + ['documents' => false, 'viewer' => $payroll], $base + ['documents' => false, 'viewer' => $lost]));
        // S Dokumenty mohla být v balíčku i mzdová evidence: stažení se odmítne.
        self::assertFalse(JournalDocumentPackageService::accessStillGranted(
            $base + ['documents' => true, 'viewer' => $payroll], $base + ['documents' => true, 'viewer' => $lost]));
    }

    public function testCancelledRunDiscardsTheArchiveInsteadOfWritingIt(): void
    {
        // Velký nestlačitelný originál: uložení ZIPu trvá měřitelně, zahození ne.
        $doc = $this->purchase('PF-90', 'DOD-90', 90.00);
        $this->postPurchase($doc, [['518', 'debit', 90.00], ['321', 'credit', 90.00]]);
        $this->purchasePdf($doc, '%PDF-1.4 ' . random_bytes(40 * 1024 * 1024), 'velka-90.pdf');
        $timed = function (bool $cancel): float {
            $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
                ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
            $start = 0.0;
            $end = 0.0;
            $this->service->run($id, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($id, $cancel, &$start, &$end): void {
                if ($at === 'packed') {
                    $start = microtime(true);
                    if ($cancel) {
                        $this->db->pdo()->prepare('UPDATE import_jobs SET cancel_requested = 1 WHERE id = ?')->execute([$id]);
                    }
                }
                if ($at === 'saved') {
                    $end = microtime(true);
                }
            });
            $job = $this->jobs->find($id, $this->supplierId);
            self::assertSame($cancel ? 'cancelled' : 'completed', $job['status']);
            if (!$cancel) {
                $this->files[] = (string) $this->service->resultFile((string) $job['result_path']);
                return $end - $start;
            }
            return microtime(true) - $start;
        };
        $saved = $timed(false);
        $discarded = $timed(true);
        self::assertGreaterThan(0.05, $saved, 'Uložení 40 MB trvá měřitelně.');
        self::assertLessThan($saved / 4, $discarded, 'Zrušený balíček se nekomprimuje ani nezapisuje.');
    }

    public function testDiscardedArchiveIsNeverWritten(): void
    {
        $dir = $this->service->storageBaseDir() . '/sup-' . $this->supplierId;
        @mkdir($dir, 0775, true);
        $path = $dir . '/zahozeny-' . bin2hex(random_bytes(4)) . '.zip';
        $this->files[] = $path;
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('a.txt', str_repeat('syntetická data ', 1000));
        // Zrušení i chyba zahodí archiv bez komprimace a zápisu přidaných souborů.
        JournalDocumentPackageService::discard($zip);
        self::assertFileDoesNotExist($path);
    }

    public function testDocumentLookupReturnsOnlyFileColumns(): void
    {
        $internal = $this->internalDocument('ID-31', 31.00);
        $id = $this->dmsDocument('ocr.pdf', '%PDF-1.4 ocr', 'internal_document', $internal['id']);
        $this->db->pdo()->prepare("UPDATE documents SET content_text = 'dlouhý syntetický OCR text' WHERE id = ?")->execute([$id]);
        $rows = $this->documents->listByEntities($this->supplierId, 'internal_document', [$internal['id']], DocumentViewerContext::companyOnly());
        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('content_text', $rows[0]);
        self::assertSame($internal['id'], $rows[0]['entity_id']);
    }

    public function testSelectionValuesMustBeSingleAndTheLimitSpeaksAboutThePackage(): void
    {
        // Dlouhý text hledání se do params úlohy neukládá celý.
        self::assertSame(255, mb_strlen(JournalDocumentPackageService::queryFrom(['q' => str_repeat('ř', 5000)])['q']));
        $response = $this->start(self::QUERY + ['dimension_value_id' => [$this->valueA]]);
        self::assertSame(422, $response->getStatusCode(), 'Pole by tiše zrušilo filtr dimenze.');
        self::assertSame('validation_failed', $this->json($response)['error']['code'] ?? null);
        // JSON false se uloží jako '0' (jako query string), jinak by tiše rozšířil výběr.
        self::assertSame(['posted' => '0', 'dimension_descendants' => '0', 'line_account_from' => '5'],
            JournalDocumentPackageService::queryFrom(['posted' => false, 'dimension_descendants' => false, 'line_account_from' => '5', 'q' => '']));

        foreach (['PF-23', 'PF-24'] as $number) {
            $doc = $this->purchase($number, 'D-' . $number, 10.00);
            $this->postPurchase($doc, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
        }
        try {
            $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $this->access(self::ALL), null, 1);
            self::fail('Nad limit dokladů.');
        } catch (ReportException $e) {
            self::assertSame('too_many_rows', $e->errorCode);
            self::assertStringContainsString('Balíček podkladů', $e->getMessage());
            self::assertStringNotContainsString('soupisku', $e->getMessage());
        }
    }

    public function testOwnJobsAreListedAndGuardedRegardlessOfColleaguesJobs(): void
    {
        $doc = $this->purchase('PF-25', 'DOD-25', 25.00);
        $this->postPurchase($doc, [['518', 'debit', 25.00], ['321', 'credit', 25.00]]);
        $own = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, ['query' => self::QUERY], $this->userId);
        for ($i = 0; $i < 31; $i++) {
            $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, ['query' => self::QUERY], $this->otherUserId);
        }
        $ids = array_column($this->json($this->call('GET', null, 'list')), 'id');
        self::assertContains($own, $ids, 'Úlohy kolegů nevytlačí vlastní úlohu ze seznamu.');
        $second = $this->start(self::QUERY);
        self::assertSame(409, $second->getStatusCode(), 'Vlastní rozpracovaná úloha blokuje další i za 30 úlohami kolegů.');
        self::assertSame($own, $this->json($second)['error']['existing_job_id'] ?? null);
    }

    public function testHeartbeatKeepsALongSaveAliveEvenWithoutChangedData(): void
    {
        $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, [], $this->userId);
        $this->jobs->markRunning($id);
        $this->jobs->updateProgress($id, ['current_step' => 'Ukládám balíček…']);
        $old = "UPDATE import_jobs SET updated_at = NOW() - INTERVAL 20 MINUTE WHERE id = ?";
        $this->db->pdo()->prepare($old)->execute([$id]);
        // Stejná hodnota řádek nezmění, takže ON UPDATE updated_at neposune.
        $this->jobs->updateProgress($id, ['current_step' => 'Ukládám balíček…']);
        $stale = (int) $this->db->pdo()->query("SELECT updated_at < NOW() - INTERVAL 15 MINUTE FROM import_jobs WHERE id = {$id}")->fetchColumn();
        self::assertSame(1, $stale, 'Předpoklad testu: zápis stejné hodnoty tep nenese.');
        $this->jobs->touch($id);
        self::assertSame(0, $this->jobs->reapStale($this->supplierId, JournalDocumentPackageService::SOURCE));
        self::assertSame('running', $this->jobs->find($id, $this->supplierId)['status']);
    }

    public function testWorkerBeatsWhileSavingAndExplainsAVanishedSourceFile(): void
    {
        $doc = $this->purchase('PF-80', 'DOD-80', 80.00);
        $this->postPurchase($doc, [['518', 'debit', 80.00], ['321', 'credit', 80.00]]);
        $pdf = $this->purchasePdf($doc, '%PDF-1.4 faktura 80', 'faktura-80.pdf');

        // Tep během ukládání ZIPu posune updated_at, i když se data úlohy nemění.
        $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL, true)], $this->userId);
        $fresh = null;
        $temp = 0;
        $this->service->run($id, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($id, &$fresh, &$temp): void {
            if ($at === 'packed') {
                // Dočasný účetní doklad leží v úložišti balíčků (po pádu ho uklidí úklid sirotků).
                $temp = count(glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/jdp_*') ?: []);
                $this->db->pdo()->prepare('UPDATE import_jobs SET updated_at = NOW() - INTERVAL 20 MINUTE WHERE id = ?')->execute([$id]);
            }
            if ($at === 'saved') {
                $fresh = (int) $this->db->pdo()->query("SELECT updated_at > NOW() - INTERVAL 1 MINUTE FROM import_jobs WHERE id = {$id}")->fetchColumn();
            }
        }, 0);
        self::assertSame(1, $fresh, 'Worker během close() posílá tep.');
        self::assertSame(1, $temp);
        $this->files[] = (string) $this->service->resultFile((string) $this->jobs->find($id, $this->supplierId)['result_path']);

        // Uložení selže, i když zdroje zůstaly (úložiště nedostupné): obecná chyba s technickou
        // příčinou v protokolu, ne zavádějící „soubor se smazal“.
        $dir = $this->service->storageBaseDir() . '/sup-' . $this->supplierId;
        $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
        try {
            $this->service->run($id, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($dir): void {
                if ($at === 'packed') {
                    rename($dir, $dir . '.pryc');
                }
            });
        } finally {
            if (is_dir($dir . '.pryc')) {
                rename($dir . '.pryc', $dir);
            }
        }
        $job = $this->jobs->find($id, $this->supplierId);
        self::assertSame('failed', $job['status']);
        self::assertStringStartsWith('Balíček se nepodařilo sestavit.', (string) $job['last_error']);
        self::assertStringContainsString('ZIP se nepodařilo uložit:', (string) $job['log_text']);

        // Zdrojový soubor zmizí mezi zabalením a uložením: srozumitelná chyba, žádný soubor.
        $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
        $this->service->run($id, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($pdf): void {
            if ($at === 'packed') {
                unlink($pdf);
            }
        });
        $job = $this->jobs->find($id, $this->supplierId);
        self::assertSame('failed', $job['status']);
        self::assertSame('Některý soubor podkladů se během přípravy smazal nebo změnil. Připravte balíček znovu.', $job['last_error']);
        self::assertStringContainsString('ZIP se nepodařilo uložit:', (string) $job['log_text'], 'Technická příčina zůstane v protokolu.');
        self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $id . '-*') ?: []);
    }

    public function testWorkerKeepsNoFileWhenTheJobDisappearsAndHidesTechnicalErrors(): void
    {
        $doc = $this->purchase('PF-26', 'DOD-26', 26.00);
        $this->postPurchase($doc, [['518', 'debit', 26.00], ['321', 'credit', 26.00]]);
        $this->purchasePdf($doc, str_repeat('p', 5000), 'velka.pdf');

        // Úlohu během skládání nebo ukládání někdo smazal, zrušil, nebo ji reaper ukončil jako
        // neaktivní: worker soubor nenechá a zrušenou ani neúspěšnou úlohu nepřepíše na hotovou.
        foreach ([
            ['packed', 'DELETE FROM import_jobs WHERE id = ?', null],
            ['saved', 'DELETE FROM import_jobs WHERE id = ?', null],
            ['packed', 'UPDATE import_jobs SET cancel_requested = 1 WHERE id = ?', 'cancelled'],
            ['saved', "UPDATE import_jobs SET status = 'failed' WHERE id = ?", 'failed'],
        ] as [$step, $sql, $expected]) {
            $id = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
                ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
            $steps = [];
            $this->service->run($id, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($step, $sql, $id, &$steps): void {
                $steps[] = $at;
                if ($at === $step) {
                    $this->db->pdo()->prepare($sql)->execute([$id]);
                }
            });
            if ($step === 'packed') {
                self::assertSame(['packed'], $steps, 'Po zrušení se ZIP už neukládá (komprese velkého balíčku). ' . $sql);
            }
            self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $id . '-*') ?: [], $step . ' ' . $sql);
            self::assertSame($expected, $this->jobs->find($id, $this->supplierId)['status'] ?? null, $step . ' ' . $sql);
        }

        // Limit velikosti platí i s vygenerovanými účetními doklady; hláška je srozumitelná.
        $big = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL, true)], $this->userId);
        $this->service->run($big, 5100);
        $job = $this->jobs->find($big, $this->supplierId);
        self::assertSame('failed', $job['status']);
        self::assertStringContainsString('i s účetními doklady', (string) $job['last_error']);
        self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $big . '-*') ?: []);

        // Technická chyba (DB, disk) se uživateli neukáže v syrové podobě, detail jde do protokolu.
        $broken = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access(self::ALL)], $this->userId);
        $this->service->run($broken, JournalDocumentPackageService::MAX_BYTES, static function (string $at): void {
            throw new \RuntimeException('SQLSTATE[HY000]: synteticka chyba /tajna/cesta');
        });
        $job = $this->jobs->find($broken, $this->supplierId);
        self::assertSame('failed', $job['status']);
        self::assertStringNotContainsString('SQLSTATE', (string) $job['last_error']);
        self::assertStringNotContainsString('/tajna/cesta', (string) $job['last_error']);
        self::assertStringContainsString('SQLSTATE', (string) $job['log_text'], 'Detail zůstane v protokolu úlohy.');
        self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $broken . '-*') ?: []);
    }

    /** Faktura rozdělená mezi střediska: doklad je v balíčku jednou, k doložení díl filtru a soubory obou úhrad (#356 práce A). */
    public function testPaymentFilesAreAddedToEachDocument(): void
    {
        $doc = $this->purchase('PF-D1', 'DOD-D1', 12000.00);
        $this->postPurchase($doc, [
            ['518', 'debit', 7000.00, ['dimensions' => [$this->type => $this->valueA]]],
            ['518', 'debit', 5000.00, ['dimensions' => [$this->type => $this->valueB]]],
            ['321', 'credit', 12000.00],
        ]);
        $this->dmsDocument('potvrzeni-4000.pdf', '%PDF-1.4 potvrzeni 4000', 'bank_transaction', $this->bankPayment([$doc => 4000.00]));
        $second = $this->bankPayment([$doc => 8000.00]);
        $this->dmsDocument('potvrzeni-8000.pdf', '%PDF-1.4 potvrzeni 8000', 'bank_transaction', $second);
        // Tentýž soubor u zápisu téže platby je v balíčku jednou.
        $this->journalAttachment($this->paymentEntry('bank', $second, 8000.00), 'sken-z-deniku.pdf', '%PDF-1.4 potvrzeni 8000');
        $query = self::QUERY + ['dimension_value_id' => (string) $this->valueA];

        [$entries, $sheet, $payments] = $this->packed($query, self::BANK);
        self::assertSame(['0001-PF-D1/uhrady/potvrzeni-4000.pdf', '0001-PF-D1/uhrady/potvrzeni-8000.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame(['PF-D1', 7000.0, '0001-PF-D1/', 'Bez originálu v evidenci', 'Uhrazeno', 'Přiložený doklad'],
            [$sheet->getCell('C9')->getValue(), (float) $sheet->getCell('O9')->getValue(), $sheet->getCell('P9')->getValue(),
                $sheet->getCell('Q9')->getValue(), $sheet->getCell('R9')->getValue(), $sheet->getCell('S9')->getValue()], 'Doklad o úhradě není originál dokladu.');
        self::assertNull($sheet->getCell('C10')->getValue());
        self::assertSame(['Doklad o úhradě', 'potvrzeni-4000.pdf', 'potvrzeni-8000.pdf'],
            array_map(static fn (string $c): ?string => $payments->getCell($c)->getValue(), ['R5', 'R6', 'R7']));
        self::assertSame('0001-PF-D1/uhrady/', $payments->getCell('R6')->getHyperlink()->getUrl());
        self::assertStringContainsString('podsložce uhrady', (string) $payments->getCell('A2')->getValue());

        // Bez práva k Dokumentům: částka stejná, žádný soubor, název ani odkaz.
        [$entries, $sheet, $payments, $checklist, $text] = $this->packed($query, ['documents' => 0, 'bank' => 0] + self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame(7000.0, (float) $sheet->getCell('O9')->getValue());
        self::assertSame('Souhrn z evidované úhrady; doklad o úhradě nepřístupný', $sheet->getCell('S9')->getValue());
        self::assertStringNotContainsString('potvrzeni', $text);
        self::assertStringNotContainsString('sken-z-deniku', $text);
        self::assertNull($payments->getCell('R6')->getValue());
        self::assertSame([], $payments->getHyperlinkCollection());
        self::assertSame([1, '1 PF-D1'], $checklist['Doklad o úhradě nepřístupný (chybí oprávnění k dokumentům, bance nebo pokladně)']);

        // Příloha zápisu bankovní platby právo k Dokumentům nepotřebuje, k bance ano.
        [$entries, , $payments] = $this->packed($query, ['documents' => 0] + self::BANK);
        self::assertSame(['0001-PF-D1/uhrady/sken-z-deniku.pdf', 'soupiska.xlsx'], $entries);
        self::assertStringContainsString('nepřístupný', (string) $payments->getCell('Q6')->getValue());
        self::assertStringNotContainsString('nepřístupný', (string) $payments->getCell('Q7')->getValue(), 'Tentýž soubor má přístupný jako přílohu zápisu.');
        [$entries, $sheet] = $this->packed($query, ['bank' => 0] + self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries, 'Potvrzení nese účet a zprávu, které list bez práva k bance skrývá.');
        self::assertStringEndsWith('nepřístupný', (string) $sheet->getCell('S9')->getValue());
    }

    /** Bez volby je balíček stejný jako dřív, i když doklady o úhradě v evidenci jsou. */
    public function testPackageWithoutTheOptionHasNoPaymentFiles(): void
    {
        $doc = $this->purchase('PF-D2', 'DOD-D2', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $this->dmsDocument('potvrzeni.pdf', '%PDF-1.4 potvrzeni', 'bank_transaction', $this->bankPayment([$doc => 100.00]));

        [$entries, $sheet, $payments, $checklist, $text] = $this->packed(self::QUERY, self::BANK, false);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame([null, 'Souhrn z evidované úhrady', null], [$sheet->getCell('P9')->getValue(), $sheet->getCell('S9')->getValue(), $sheet->getCell('T8')->getValue()]);
        self::assertSame(['Poznámka', null], [$payments->getCell('Q5')->getValue(), $payments->getCell('R5')->getValue()]);
        self::assertStringEndsWith('Balíček doklady o úhradě (potvrzení o platbě, výpis z banky) nepřikládá.', (string) $payments->getCell('A2')->getValue());
        self::assertSame([], array_filter(array_keys($checklist), static fn (string $k): bool => str_contains(mb_strtolower($k), 'o úhradě')));
        self::assertStringNotContainsString('potvrzeni.pdf', $text);
    }

    /** „Přiložený doklad“ jen s dokladem ke každé úhradě; soubor chybějící na disku je „Chybí podklad“. */
    public function testEvidenceNeedsAFileForEveryPayment(): void
    {
        foreach (['PF-E1' => 100.00, 'PF-E2' => 100.00, 'PF-E3' => 100.00, 'PF-E4' => 100.00, 'PF-E5' => 50.00] as $number => $total) {
            $ids[$number] = $this->purchase($number, 'DOD-' . $number, $total);
            $this->postPurchase($ids[$number], [['518', 'debit', $total], ['321', 'credit', $total]]);
        }
        // E1 a E2: jeden pohyb hradí obě faktury, E2 má navíc úhradu bez souboru.
        $shared = $this->bankPayment([$ids['PF-E1'] => 100.00, $ids['PF-E2'] => 60.00]);
        $this->dmsDocument('spolecne.pdf', '%PDF-1.4 spolecne', 'bank_transaction', $shared);
        $this->bankPayment([$ids['PF-E2'] => 40.00]);
        // E3: soubor zmizel z disku. E4: uhrazená jen zčásti, i když úhrada soubor má.
        $lost = $this->bankPayment([$ids['PF-E3'] => 100.00]);
        $this->dmsDocument('ztracene.pdf', '%PDF-1.4 ztracene', 'bank_transaction', $lost);
        unlink((string) end($this->files));
        $this->dmsDocument('cast.pdf', '%PDF-1.4 cast', 'bank_transaction', $this->bankPayment([$ids['PF-E4'] => 40.00]));
        // E5: soukromý dokument kolegy se neprozradí ani jako nepřístupný.
        $this->dmsDocument('soukrome.pdf', '%PDF-1.4 soukrome', 'bank_transaction', $this->bankPayment([$ids['PF-E5'] => 50.00]),
            ['scope' => 'user', 'owner_user_id' => $this->otherUserId]);

        [$entries, $sheet, $payments, $checklist, $text] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-E1/uhrady/spolecne.pdf', '0004-PF-E4/uhrady/cast.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame(['Přiložený doklad', 'Souhrn z evidované úhrady; doklad přiložen jen k části úhrad', 'Chybí podklad', 'Chybí podklad', 'Souhrn z evidované úhrady'],
            array_map(static fn (int $r): ?string => $sheet->getCell('S' . $r)->getValue(), range(9, 13)));
        self::assertSame([1, '4 PF-E4'], $checklist['Úhrada bez podkladu (doklad neuhrazený nebo úhrada v evidenci chybí či není úplná, viz sloupec „Úhrada“ soupisky)']);
        self::assertSame([1, '3 PF-E3'], $checklist['Soubor dokladu o úhradě chybí v úložišti (evidence ho uvádí, na disku není)']);
        self::assertSame(0, $checklist['Doklad o úhradě nepřístupný (chybí oprávnění k dokumentům, bance nebo pokladně)'][0]);
        self::assertStringNotContainsString('soukrome', $text);
        self::assertStringNotContainsString('ztracene', $text);
        self::assertStringContainsString('soubor dokladu o úhradě chybí v úložišti', (string) $payments->getCell('Q9')->getValue());
        foreach ([6, 7, 8, 10, 11] as $r) {
            self::assertDoesNotMatchRegularExpression('/chybí|nepřístupný|výpisu/u', (string) $payments->getCell('Q' . $r)->getValue());
        }
    }

    /** Originál faktury ani výpis z banky úhradu nedokládá, i když je připojený k platbě. */
    public function testInvoiceOriginalAndStatementAreNotPaymentProofs(): void
    {
        $doc = $this->purchase('PF-O1', 'DOD-O1', 300.00);
        $this->postPurchase($doc, [['518', 'debit', 300.00], ['321', 'credit', 300.00]]);
        $this->purchasePdf($doc, '%PDF-1.4 faktura', 'faktura.pdf');
        $this->dmsDocument('faktura-u-pohybu.pdf', '%PDF-1.4 faktura', 'bank_transaction', $this->bankPayment([$doc => 100.00]));
        $tx = $this->bankPayment([$doc => 100.00]);
        $this->dmsDocument('vypis.pdf', '%PDF-1.4 vypis', 'bank_transaction', $tx);
        $this->db->pdo()->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')
            ->execute([hash('sha256', '%PDF-1.4 vypis'), $tx]);
        // Výpis nahraný rovnou jako PDF.
        $tx = $this->bankPayment([$doc => 100.00]);
        $this->dmsDocument('vypis2.pdf', '%PDF-1.4 vypis 2', 'bank_transaction', $tx);
        $this->db->pdo()->prepare('UPDATE bank_statements SET file_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')
            ->execute([hash('sha256', '%PDF-1.4 vypis 2'), $tx]);

        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-O1/faktura.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame('Souhrn z evidované úhrady', $sheet->getCell('S9')->getValue());
        self::assertSame(['nezaúčtováno; soubor u úhrady je originál přijaté faktury, úhradu nedokládá', 'nezaúčtováno; PDF výpisu z banky ani vyúčtování GoPay se nepřikládá', 'nezaúčtováno; PDF výpisu z banky ani vyúčtování GoPay se nepřikládá'],
            array_map(static fn (int $r): ?string => $payments->getCell('Q' . $r)->getValue(), [6, 7, 8]));

        // Kdo k Dokumentům nesmí, nedostane upozornění na soubor, který by se stejně nepřiložil.
        [, $sheet, $payments] = $this->packed(self::QUERY, ['documents' => 0] + self::BANK);
        self::assertSame('Souhrn z evidované úhrady', $sheet->getCell('S9')->getValue());
        self::assertSame(array_fill(0, 3, 'nezaúčtováno'), array_map(static fn (int $r): ?string => $payments->getCell('Q' . $r)->getValue(), [6, 7, 8]));

        // Starší originál bez uloženého otisku.
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET pdf_hash = NULL WHERE id = ?')->execute([$doc]);
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-O1/faktura.pdf', 'soupiska.xlsx'], $entries);

        // Originál jen v Dokumentech u faktury.
        $scan = $this->purchase('PF-O2', 'DOD-O2', 10.00);
        $this->postPurchase($scan, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
        $this->dmsDocument('sken.pdf', '%PDF-1.4 sken', 'purchase_invoice', $scan);
        $this->dmsDocument('sken-u-pohybu.pdf', '%PDF-1.4 sken', 'bank_transaction', $this->bankPayment([$scan => 10.00]));
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-O1/faktura.pdf', '0002-PF-O2/sken.pdf', 'soupiska.xlsx'], $entries);
    }

    /** Hotovost: nahraný soubor úhradu dokládá jako u banky, PDF pokladního dokladu z aplikace je jen souhrn. */
    public function testCashPaymentFiles(): void
    {
        foreach (['PF-H1', 'PF-H2', 'PF-H3'] as $number) {
            $ids[$number] = $this->purchase($number, 'DOD-' . $number, 100.00);
            $this->postPurchase($ids[$number], [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        }
        $uploaded = $this->cashPayment($ids['PF-H1'], 100.00);
        $this->dmsDocument('uctenka.pdf', '%PDF-1.4 uctenka', 'cash_document', $uploaded);
        $this->cashPayment($ids['PF-H2'], 100.00);
        // K dokladu z účtenky připojuje aplikace originál faktury sama: místo něj PDF z aplikace.
        $this->purchasePdf($ids['PF-H3'], '%PDF-1.4 original', 'original.pdf');
        $this->dmsDocument('original.pdf', '%PDF-1.4 original', 'cash_document', $this->cashPayment($ids['PF-H3'], 100.00));

        [$entries, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, true, $zip);
        self::assertSame(['0001-PF-H1/uhrady/uctenka.pdf', '0002-PF-H2/uhrady/pokladni-doklad.pdf', '0003-PF-H3/original.pdf',
            '0003-PF-H3/uhrady/pokladni-doklad.pdf', 'soupiska.xlsx'], $entries);
        self::assertStringStartsWith('%PDF', $zip['0002-PF-H2/uhrady/pokladni-doklad.pdf']);
        self::assertSame(['Přiložený doklad', 'Souhrn z evidované úhrady', 'Souhrn z evidované úhrady'], array_map(static fn (int $r): ?string => $sheet->getCell('S' . $r)->getValue(), [9, 10, 11]));
        self::assertSame(0, $checklist['PDF pokladního dokladu se nepodařilo vytvořit'][0]);

        // Bez práva k pokladně ani soubor, ani PDF.
        [$entries, $sheet] = $this->packed(self::QUERY, ['cash' => 0] + self::BANK);
        self::assertSame(['0003-PF-H3/original.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame(array_fill(0, 3, 'Souhrn z evidované úhrady; doklad o úhradě nepřístupný'),
            array_map(static fn (int $r): ?string => $sheet->getCell('S' . $r)->getValue(), [9, 10, 11]), 'Nepřístupný je i pokladní doklad bez souboru.');

        // Příloha zápisu hotovostní platby je doklad jako u banky a vyžaduje právo k pokladně.
        $cash = (int) $this->db->pdo()->query('SELECT id FROM cash_documents WHERE purchase_invoice_id = ' . $ids['PF-H2'])->fetchColumn();
        $this->journalAttachment($this->paymentEntry('cash', $cash, 100.00), 'k-zapisu.pdf', '%PDF-1.4 k zapisu');
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertContains('0002-PF-H2/uhrady/k-zapisu.pdf', $entries);
        self::assertNotContains('0002-PF-H2/uhrady/pokladni-doklad.pdf', $entries);
        self::assertSame('Přiložený doklad', $sheet->getCell('S10')->getValue());
        [$entries, , , , $text] = $this->packed(self::QUERY, ['cash' => 0] + self::BANK);
        self::assertSame(['0003-PF-H3/original.pdf', 'soupiska.xlsx'], $entries);
        self::assertStringNotContainsString('k-zapisu', $text);
    }

    /** Doklad stornovaný během přípravy nedostane PDF a úloha skončí s upozorněním; vygenerovaná PDF hlídá limit. */
    public function testPaymentFilesPrintFailureAndLimit(): void
    {
        $doc = $this->purchase('PF-P1', 'DOD-P1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $cash = $this->cashPayment($doc, 100.00);
        $limited = $this->paymentFilesJob(self::BANK);
        $this->service->run($limited, 1000);
        self::assertSame('failed', $this->jobs->find($limited, $this->supplierId)['status']);
        self::assertStringContainsString('i s účetními a pokladními doklady', (string) $this->jobs->find($limited, $this->supplierId)['last_error']);

        $payments = $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $this->access(self::BANK), null, forWorker: true, withPayments: true)['payments'];
        $this->db->pdo()->prepare("UPDATE cash_documents SET status = 'reversed' WHERE id = ?")->execute([$cash]);
        $zip = new \ZipArchive();
        $path = tempnam(sys_get_temp_dir(), 'balicek_');
        $this->files[] = $path;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $prints = $temp = [];
        $args = [$zip, $this->supplierId, '0001-PF-P1', $payments['sources'][0], sys_get_temp_dir(), &$prints, &$temp];
        $packed = (new \ReflectionMethod($this->service, 'packPaymentFiles'))->invokeArgs($this->service, $args)['cash:' . $cash];
        self::assertSame(0, $zip->numFiles);
        self::assertSame([true, false, []], [$packed['print_failed'], $packed['proof'], $packed['names']]);
    }

    /** Pokladní doklad převzatý kterýmkoli převodem PDF z aplikace nedostane, originál má v původním programu. */
    public function testTakenOverCashDocumentHasNoPrintedPdf(): void
    {
        $pdo = $this->db->pdo();
        $cash = [];
        foreach (array_keys(TakenOverRecord::MAPS) as $i => $map) {
            $doc = $this->purchase('PF-T' . $i, 'DOD-T' . $i, 10.00);
            $this->postPurchase($doc, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
            $cash[$map] = $this->cashPayment($doc, 10.00);
        }
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertCount(count($cash) + 1, $entries, 'Bez záznamu v mapě jsou doklady z aplikace.');

        $mode = $pdo->query('SELECT @@sql_mode')->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = '', foreign_key_checks = 0");
        try {
            foreach ($cash as $map => $id) {
                $pdo->prepare("INSERT INTO `{$map}` (supplier_id, kind, target_id) VALUES (?, ?, ?)")
                    ->execute([$this->supplierId, TakenOverRecord::MAPS[$map][TakenOverRecord::CASH_DOCUMENT], $id]);
            }
        } finally {
            $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote((string) $mode) . ', foreign_key_checks = 1');
        }
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame('Souhrn z evidované úhrady', $sheet->getCell('S9')->getValue());
    }

    /** Faktura hrazená zálohou má ve složce i doklad o úhradě zálohy. */
    public function testAdvancePaymentFilesBelongToTheFinalInvoice(): void
    {
        $pdo = $this->db->pdo();
        $advance = $this->purchase('PZ-1', 'ZAL-1', 100.00);
        $pdo->prepare("UPDATE purchase_invoices SET document_kind = 'advance' WHERE id = ?")->execute([$advance]);
        $this->dmsDocument('uhrada-zalohy.pdf', '%PDF-1.4 zaloha', 'bank_transaction', $this->bankPayment([$advance => 100.00]));
        $doc = $this->purchase('PF-Z1', 'DOD-Z1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['314', 'credit', 100.00]]);
        $pdo->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ?, advance_paid_amount = 100 WHERE id = ?')->execute([$advance, $doc]);

        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        self::assertContains('0001-PF-Z1/uhrady/uhrada-zalohy.pdf', $entries);
        self::assertSame(['Uhrazeno zálohou', 'Přiložený doklad'], [$sheet->getCell('R9')->getValue(), $sheet->getCell('S9')->getValue()]);
        self::assertSame('uhrada-zalohy.pdf', $payments->getCell('R6')->getValue());
    }

    /** Pohyb se po zrušení zaúčtování od zápisu odpojí: příloha zápisu úhradu nedokládá, dokument u pohybu ano. */
    public function testAttachmentOfAReversedPaymentEntryIsNotUsed(): void
    {
        $doc = $this->purchase('PF-R1', 'DOD-R1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $tx = $this->bankPayment([$doc => 100.00]);
        $entry = $this->paymentEntry('bank', $tx, 100.00);
        $this->journalAttachment($entry, 'priloha-zapisu.pdf', '%PDF-1.4 priloha zapisu');
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-R1/uhrady/priloha-zapisu.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame('Přiložený doklad', $sheet->getCell('S9')->getValue());

        // Totéž dělá zrušení zaúčtování pohybu (BankPostingService): storno a odpojení.
        $this->posting->reverse($this->supplierId, $entry, ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        self::assertTrue(Bootstrap::buildContainer()->get(JournalEntryRepository::class)->detachSource($entry, $this->supplierId));
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame('Souhrn z evidované úhrady', $sheet->getCell('S9')->getValue());

        // Ruční storno v Deníku zápis od pohybu neodpojí, výsledek je stejný.
        $entry = $this->paymentEntry('bank', $tx, 100.00);
        $this->journalAttachment($entry, 'rucni-storno.pdf', '%PDF-1.4 rucni storno');
        $this->dmsDocument('dokument-zapisu.pdf', '%PDF-1.4 dokument zapisu', 'journal_entry', $entry);
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-R1/uhrady/dokument-zapisu.pdf', '0001-PF-R1/uhrady/rucni-storno.pdf', 'soupiska.xlsx'], $entries);
        $this->posting->reverseManual($this->supplierId, $entry, ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        self::assertSame($tx, (int) $this->db->pdo()->query("SELECT source_id FROM journal_entries WHERE id = {$entry}")->fetchColumn());
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame('Souhrn z evidované úhrady', $sheet->getCell('S9')->getValue());

        $this->dmsDocument('u-pohybu.pdf', '%PDF-1.4 u pohybu', 'bank_transaction', $tx);
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-R1/uhrady/u-pohybu.pdf', 'soupiska.xlsx'], $entries);
    }

    /** Volba se uloží, velikost dokladů o úhradě se počítá už při spuštění a ztráta práva zablokuje stažení. */
    public function testPaymentFilesOptionLimitAccessAndCancel(): void
    {
        $doc = $this->purchase('PF-L1', 'DOD-L1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $tx = $this->bankPayment([$doc => 100.00]);
        $this->dmsDocument('velke.pdf', str_repeat('x', 3000), 'bank_transaction', $tx);
        $this->journalAttachment($this->paymentEntry('bank', $tx, 100.00), 'totez.pdf', str_repeat('x', 3000));
        $access = $this->access(self::BANK);
        $prepare = fn (bool $with, int $limit): array => $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $access, null, maxBytes: $limit, withPayments: $with);
        self::assertSame(0, $prepare(false, 10)['bytes']);
        self::assertSame(3000, $prepare(true, 3000)['bytes'], 'Stejný soubor u pohybu a zápisu se počítá jednou, jako v balíčku.');
        try {
            $prepare(true, 2999);
            self::fail('Doklady o úhradě se počítají do limitu už při spuštění.');
        } catch (ReportException $e) {
            self::assertSame('too_large', $e->errorCode);
        }

        // Stejný soubor je i příloha zápisu, velikost se proto mění u obou.
        $resize = function (int $bytes): void {
            foreach (['documents', 'journal_entry_attachments'] as $table) {
                $this->db->pdo()->prepare("UPDATE {$table} SET size_bytes = ? WHERE supplier_id = ?")->execute([$bytes, $this->supplierId]);
            }
        };
        $resize(JournalDocumentPackageService::MAX_BYTES + 1);
        $rejected = $this->start(self::QUERY + ['include_payments' => true], rights: self::BANK);
        self::assertSame([422, 'too_large'], [$rejected->getStatusCode(), $this->json($rejected)['error']['code'] ?? null]);
        $resize(3000);

        self::assertFalse($this->jobs->find((int) $this->json($this->start(self::QUERY))['job_id'], $this->supplierId)['params']['include_payments']);
        $this->db->pdo()->exec('UPDATE import_jobs SET status = \'cancelled\' WHERE supplier_id = ' . $this->supplierId);
        $jobId = (int) $this->json($this->start(self::QUERY + ['include_payments' => true]))['job_id'];
        self::assertTrue($this->jobs->find($jobId, $this->supplierId)['params']['include_payments']);
        self::assertTrue($this->json($this->call('GET', $jobId))['include_payments']);

        $jobId = $this->paymentFilesJob(self::BANK);
        $this->service->run($jobId);
        $path = $this->service->resultFile((string) $this->jobs->find($jobId, $this->supplierId)['result_path']);
        self::assertNotNull($path);
        $this->files[] = $path;
        self::assertSame(200, $this->call('GET', $jobId, 'download', rights: self::BANK)->getStatusCode());
        foreach (['documents', 'bank', 'cash', 'purchase_invoices'] as $lost) {
            self::assertSame(403, $this->call('GET', $jobId, 'download', rights: [$lost => 0] + self::BANK)->getStatusCode(), $lost);
        }

        // Zrušení při skládání ani ztráta úlohy nenechá soubor.
        $cancelled = $this->paymentFilesJob(self::BANK);
        $this->service->run($cancelled, JournalDocumentPackageService::MAX_BYTES, fn (string $at) => $at === 'packed'
            ? $this->db->pdo()->prepare('UPDATE import_jobs SET cancel_requested = 1 WHERE id = ?')->execute([$cancelled]) : null);
        self::assertSame('cancelled', $this->jobs->find($cancelled, $this->supplierId)['status']);
        self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $cancelled . '-*') ?: []);
    }

    /** Soubor cizí firmy se nepřiloží, ani když na stejný pohyb ukazuje její vazba nebo zápis. */
    public function testPaymentFilesOfAnotherCompanyAreNotUsed(): void
    {
        $doc = $this->purchase('PF-C1', 'DOD-C1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $tx = $this->bankPayment([$doc => 100.00]);
        $own = $this->supplierId;
        $this->supplierId = $this->company();
        $this->dmsDocument('cizi.pdf', '%PDF-1.4 cizi', 'bank_transaction', $tx);
        $this->journalAttachment($this->paymentEntry('bank', $tx, 100.00), 'cizi-priloha.pdf', '%PDF-1.4 cizi priloha');
        $this->supplierId = $own;

        [$entries, $sheet, , , $text] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame('Souhrn z evidované úhrady', $sheet->getCell('S9')->getValue());
        self::assertStringNotContainsString('cizi', $text);

        // Pohyb z výpisu cizí firmy: list neukáže jeho údaje, a proto ani vlastní soubory k němu připojené.
        $this->dmsDocument('vlastni.pdf', '%PDF-1.4 vlastni', 'bank_transaction', $tx);
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-C1/uhrady/vlastni.pdf', 'soupiska.xlsx'], $entries);
        $this->db->pdo()->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')
            ->execute([$this->sourceSupplierId, $tx]);
        [$entries, , , , $text] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertStringNotContainsString('vlastni.pdf', $text);
    }

    /** Zápočet, ruční vyrovnání a vypořádání karty: soubor u zápisu; dokument přinese všechny své soubory. */
    public function testPaymentFilesOfOffsetSettlementAndCardEntries(): void
    {
        $pdo = $this->db->pdo();
        $doc = $this->purchase('PF-V1', 'DOD-V1', 300.00);
        $this->postPurchase($doc, [['518', 'debit', 300.00], ['321', 'credit', 300.00]]);
        $vendor = (int) $pdo->query("SELECT vendor_id FROM purchase_invoices WHERE id = {$doc}")->fetchColumn();
        $pdo->prepare("INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no, status) VALUES (?, ?, ?, 'ZD-V1', 'confirmed')")->execute([$this->supplierId, $vendor, self::DATE]);
        $agreement = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO offset_agreement_items (supplier_id, agreement_id, doc_type, doc_id, amount) VALUES (?, ?, 'purchase_invoice', ?, 100)")->execute([$this->supplierId, $agreement, $doc]);
        $account = (int) $pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, amount, settled_on, status) VALUES (?, 'purchase_invoice', ?, ?, 100, ?, 'confirmed')")
            ->execute([$this->supplierId, $doc, $account, self::DATE]);
        $settlement = (int) $pdo->lastInsertId();
        $this->journalAttachment($this->paymentEntry('offset', $agreement, 100.00), 'dohoda.pdf', '%PDF-1.4 dohoda');
        $this->journalAttachment($this->paymentEntry('settlement', $settlement, 100.00), 'vyrovnani.pdf', '%PDF-1.4 vyrovnani');
        $card = $this->paymentEntry('card_settlement', $this->bankPayment([$doc => 100.00]), 100.00);
        $this->documentFile($this->dmsDocument('karta.pdf', '%PDF-1.4 karta', 'journal_entry', $card), 'attachment', 'karta.p7s', 'podpis');

        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-V1/uhrady/dohoda.pdf', '0001-PF-V1/uhrady/karta.p7s', '0001-PF-V1/uhrady/karta.pdf', '0001-PF-V1/uhrady/vyrovnani.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame('Přiložený doklad', $sheet->getCell('S9')->getValue());
    }

    /** Ostatní položka: soubory pohybu, pokladního dokladu a zápočtu (zápis i jeho interní doklad) ve složce položky. */
    public function testPaymentFilesOfOtherItems(): void
    {
        $id = $this->otherItem('OZ-1', 600.00);
        $tx = $this->itemPayment([$id => 100.00]);
        $this->dmsDocument('potvrzeni.pdf', '%PDF-1.4 potvrzeni', 'bank_transaction', $tx);
        $cash = $this->itemCash($id, 200.00);
        $this->dmsDocument('stvrzenka.pdf', '%PDF-1.4 stvrzenka', 'cash_document', $cash);
        $internal = $this->internalDocument('ID-OZ', 300.00);
        $entry = $this->itemOffset($id, 300.00, $internal['id']);
        $this->dmsDocument('dohoda.pdf', '%PDF-1.4 dohoda', 'internal_document', $internal['id']);
        $this->journalAttachment($entry, 'zapocet.pdf', '%PDF-1.4 zapocet');

        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        $folder = $this->foldersByNumber($sheet)['OZ-1'];
        self::assertSame(['dohoda.pdf', 'potvrzeni.pdf', 'stvrzenka.pdf', 'zapocet.pdf'], $this->inPayments($entries, $folder));
        self::assertSame(['Uhrazeno', 'Přiložený doklad'], $this->paymentCells($sheet, 'OZ-1'));
        self::assertSame(['Banka', 'Pokladna', 'Zápočet'], [$payments->getCell('C6')->getValue(), $payments->getCell('C7')->getValue(), $payments->getCell('C8')->getValue()]);

        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK, false);
        self::assertSame([], array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, '/uhrady/'))));
        self::assertSame(['Uhrazeno', 'Souhrn z evidované úhrady'], $this->paymentCells($sheet, 'OZ-1'));

        // Práva po zdrojích; bez práva k položkám ani částka, ani název.
        [$entries, $sheet, , , $text] = $this->packed(self::QUERY, ['bank' => 0] + self::BANK);
        self::assertSame(['dohoda.pdf', 'stvrzenka.pdf', 'zapocet.pdf'], $this->inPayments($entries, $folder));
        self::assertStringNotContainsString('potvrzeni.pdf', $text);
        self::assertStringContainsString('doklad přiložen jen k části úhrad; doklad o úhradě nepřístupný', $this->paymentCells($sheet, 'OZ-1')[1]);
        [$entries, , , , $text] = $this->packed(self::QUERY, ['cash' => 0] + self::BANK);
        self::assertSame(['dohoda.pdf', 'potvrzeni.pdf', 'zapocet.pdf'], $this->inPayments($entries, $folder));
        self::assertStringNotContainsString('stvrzenka.pdf', $text);
        [$entries, $sheet, , $checklist, $text] = $this->packed(self::QUERY, ['other_items' => 0] + self::BANK);
        self::assertSame([], $this->inPayments($entries, $folder));
        self::assertSame(['bez oprávnění', 'bez oprávnění'], $this->paymentCells($sheet, 'OZ-1'));
        self::assertSame(1, $checklist['Úhrada nehodnocena (chybí oprávnění k přijatým fakturám nebo ostatním pohledávkám a závazkům)'][0]);
        self::assertStringNotContainsString('potvrzeni.pdf', $text);

        [$entries, , , , $text] = $this->packed(self::QUERY, ['documents' => 0] + self::BANK);
        self::assertSame(['pokladni-doklad.pdf', 'zapocet.pdf'], $this->inPayments($entries, $folder), 'Příloha zápisu ani PDF pokladního dokladu z aplikace právo k Dokumentům nepotřebují.');
        self::assertDoesNotMatchRegularExpression('/potvrzeni\.pdf|stvrzenka\.pdf|dohoda\.pdf/', $text);
    }

    /** Pohyb hradící dvě položky dá soubor každé; podklad položky, výpis ani soubor stornované úhrady nic nedokládá. */
    public function testPaymentFilesOfSharedAndReversedOtherItemPayments(): void
    {
        [$first, $second] = [$this->otherItem('OZ-A', 100.00), $this->otherItem('OZ-B', 200.00)];
        $tx = $this->itemPayment([$first => 100.00, $second => 200.00]);
        $this->dmsDocument('spolecne.pdf', '%PDF-1.4 spolecne', 'bank_transaction', $tx);
        $contract = $this->otherItem('OZ-C', 50.00);
        $contractTx = $this->itemPayment([$contract => 50.00]);
        $this->dmsDocument('smlouva.pdf', '%PDF-1.4 smlouva', 'other_item', $contract);
        $this->dmsDocument('smlouva-u-platby.pdf', '%PDF-1.4 smlouva', 'bank_transaction', $contractTx);
        $this->dmsDocument('vypis-oz.pdf', '%PDF-1.4 vypis oz', 'bank_transaction', $contractTx);
        $this->db->pdo()->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([hash('sha256', '%PDF-1.4 vypis oz'), $contractTx]);
        $reversed = $this->otherItem('OZ-D', 70.00);
        $reversedTx = $this->itemPayment([$reversed => 70.00]);
        $this->dmsDocument('stornovana.pdf', '%PDF-1.4 stornovana', 'bank_transaction', $reversedTx);
        $this->db->pdo()->prepare('UPDATE other_item_allocations SET reversed_on = ? WHERE bank_transaction_id = ?')->execute([self::DATE, $reversedTx]);
        $printed = $this->otherItem('OZ-E', 30.00);
        $this->itemCash($printed, 30.00);

        [$entries, $sheet, , $checklist, $text] = $this->packed(self::QUERY, self::BANK);
        $folders = $this->foldersByNumber($sheet);
        self::assertSame(['spolecne.pdf'], $this->inPayments($entries, $folders['OZ-A']));
        self::assertSame([], $this->inPayments($entries, $folders['OZ-B']), 'Společné potvrzení je u prvního řádku.');
        self::assertSame(['Uhrazeno', 'Přiložený doklad'], $this->paymentCells($sheet, 'OZ-B'));
        self::assertSame([], $this->inPayments($entries, $folders['OZ-C']));
        self::assertSame(['Uhrazeno', 'Souhrn z evidované úhrady'], $this->paymentCells($sheet, 'OZ-C'));
        self::assertStringContainsString('soubor u úhrady je podklad samotné položky', $text);
        self::assertStringNotContainsString('stornovana.pdf', $text);
        self::assertSame(['Neuhrazeno', 'Chybí podklad'], $this->paymentCells($sheet, 'OZ-D'));
        self::assertStringContainsString('OZ-D', $checklist['Úhrada bez podkladu (doklad neuhrazený nebo úhrada v evidenci chybí či není úplná, viz sloupec „Úhrada“ soupisky)'][1]);
        self::assertSame(['pokladni-doklad.pdf'], $this->inPayments($entries, $folders['OZ-E']));
        self::assertSame(['Uhrazeno', 'Souhrn z evidované úhrady'], $this->paymentCells($sheet, 'OZ-E'));
    }

    /** Jeden zápis může patřit k úhradám více řádků soupisky: soubory jsou u prvního, dokládají oba. */
    public function testEntryOffsettingTwoOtherItemsGivesItsFilesToBoth(): void
    {
        $internal = $this->internalDocument('ID-2OZ', 300.00);
        foreach (['OZ-Z1' => 100.00, 'OZ-Z2' => 200.00] as $number => $amount) {
            $this->itemOffset($this->otherItem($number, $amount), $amount, $internal['id']);
        }
        $this->dmsDocument('dohoda-dve.pdf', '%PDF-1.4 dohoda dve', 'internal_document', $internal['id']);
        $this->journalAttachment($internal['entry'], 'zapocet-dve.pdf', '%PDF-1.4 zapocet dve');
        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        $folder = $this->foldersByNumber($sheet)['OZ-Z1'];
        self::assertSame(['dohoda-dve.pdf', 'zapocet-dve.pdf'], $this->inPayments($entries, $folder));
        self::assertSame($folder . 'uhrady/', $this->foldersByNumber($sheet)['OZ-Z2']);
        self::assertSame("{$folder}uhrady/dohoda-dve.pdf, {$folder}uhrady/zapocet-dve.pdf", array_column(array_slice($payments->toArray(), 5), 17, 1)['OZ-Z2']);
        foreach (['OZ-Z1', 'OZ-Z2'] as $number) {
            self::assertSame(['Uhrazeno', 'Přiložený doklad'], $this->paymentCells($sheet, $number));
        }
    }

    /**
     * Podklad položky nedokládá jen její vlastní úhradu, stejně s ní i bez ní v balíčku. Jiný soubor téže platby
     * úhradu dál dokládá a u přijaté faktury vazba souboru na cizí položku nic nemění.
     */
    public function testItemOwnDocumentIsExcludedOnlyFromItsOwnPayment(): void
    {
        $internal = $this->internalDocument('ID-SP', 300.00);
        [$first, $second] = [$this->otherItem('OZ-S1', 100.00), $this->otherItem('OZ-S2', 200.00)];
        $this->itemOffset($first, 100.00, $internal['id']);
        $this->itemOffset($second, 200.00, $internal['id']);
        $agreement = $this->dmsDocument('dohoda-sp.pdf', '%PDF-1.4 dohoda sp', 'internal_document', $internal['id']);
        $doc = $this->purchase('PF-S', 'DOD-S', 50.00);
        $this->postPurchase($doc, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
        $confirmation = $this->dmsDocument('potvrzeni-sp.pdf', '%PDF-1.4 potvrzeni sp', 'bank_transaction', $this->bankPayment([$doc => 50.00]));
        foreach ([$agreement, $confirmation] as $document) {
            $this->db->pdo()->prepare("INSERT INTO document_links (document_id, entity_type, entity_id, supplier_id) VALUES (?, 'other_item', ?, ?)")->execute([$document, $first, $this->supplierId]);
        }

        [$entries, $sheet, , , $text] = $this->packed(self::QUERY, self::BANK);
        $folders = $this->foldersByNumber($sheet);
        self::assertSame([], $this->inPayments($entries, $folders['OZ-S1']));
        self::assertSame('Souhrn z evidované úhrady', $this->paymentCells($sheet, 'OZ-S1')[1]);
        self::assertSame(['dohoda-sp.pdf'], $this->inPayments($entries, $folders['OZ-S2']));
        self::assertSame('Přiložený doklad', $this->paymentCells($sheet, 'OZ-S2')[1]);
        self::assertSame(['potvrzeni-sp.pdf'], $this->inPayments($entries, $folders['PF-S']));
        self::assertSame(1, substr_count($text, 'soubor u úhrady je podklad samotné položky'));
        self::assertStringNotContainsString('originál přijaté faktury, úhradu', $text);

        $this->journalAttachment($internal['entry'], 'vypis-zapoctu.pdf', '%PDF-1.4 vypis zapoctu');
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['vypis-zapoctu.pdf'], $this->inPayments($entries, $folders['OZ-S1']));
        self::assertSame('Přiložený doklad', $this->paymentCells($sheet, 'OZ-S1')[1]);
    }

    /** Originál přijaté faktury u platby položky: poznámka jmenuje skutečný důvod. Bez práva k položkám se neukáže ani jejich dokument. */
    public function testNoteNamesInvoiceOriginalAndItemDocumentsNeedTheItemRight(): void
    {
        $item = $this->otherItem('OZ-N', 100.00);
        $tx = $this->itemPayment([$item => 100.00]);
        $this->purchase('PF-NO', 'DOD-NO', 70.00);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET pdf_hash = ? WHERE supplier_id = ? AND varsymbol = ?')->execute([hash('sha256', '%PDF-1.4 faktura no'), $this->supplierId, 'PF-NO']);
        $this->dmsDocument('faktura-no.pdf', '%PDF-1.4 faktura no', 'bank_transaction', $tx);
        $this->dmsDocument('smlouva-n.pdf', '%PDF-1.4 smlouva n', 'other_item', $item);
        [$entries, , , , $text] = $this->packed(self::QUERY, self::BANK);
        self::assertStringContainsString('soubor u úhrady je originál přijaté faktury, úhradu nedokládá', $text);
        self::assertStringNotContainsString('podklad samotné položky', $text);
        self::assertCount(1, array_filter($entries, static fn (string $e): bool => str_ends_with($e, '/smlouva-n.pdf')));

        foreach ([true, false] as $withPayments) {
            [$entries, , , $checklist, $text] = $this->packed(self::QUERY, ['other_items' => 0] + self::BANK, $withPayments);
            self::assertSame(['soupiska.xlsx'], $entries);
            self::assertStringNotContainsString('smlouva-n', $text);
            self::assertSame(1, $checklist['Originál nepřístupný (chybí oprávnění k dokumentům, fakturám, ostatním položkám, bance nebo pokladně)'][0]);
        }
        // Tentýž dokument i u zápisu položky: přístupný je přes něj, nic nechybí.
        $entry = (int) $this->db->pdo()->query("SELECT journal_entry_id FROM other_items WHERE id = {$item}")->fetchColumn();
        $this->dmsDocument('smlouva-zapis.pdf', '%PDF-1.4 smlouva n', 'journal_entry', $entry);
        [$entries, , , $checklist] = $this->packed(self::QUERY, ['other_items' => 0] + self::BANK);
        self::assertCount(1, array_filter($entries, static fn (string $e): bool => str_ends_with($e, '/smlouva-zapis.pdf')));
        self::assertSame(0, $checklist['Část podkladů nepřístupná (chybí oprávnění)'][0]);
    }

    /** Zápočet převzatým zápisem pohybu: jeho soubory jen s právem k bance. */
    public function testPaymentFilesOfOtherItemSettledByBankEntry(): void
    {
        $id = $this->otherItem('OZ-P', 100.00);
        $tx = $this->bankTransaction(-100.00);
        $this->db->pdo()->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        $entry = $this->paymentEntry('bank', $tx, 100.00);
        $this->allocateEntry($id, $entry, 100.00);
        $this->journalAttachment($entry, 'prevzaty-zapis.pdf', '%PDF-1.4 prevzaty zapis');
        $this->dmsDocument('prevzaty-pohyb.pdf', '%PDF-1.4 prevzaty pohyb', 'bank_transaction', $tx);
        $partial = 'Soubor k platbě, která není spárovaná celá (potvrzení může nést i jiné platby a údaje jiných osob, před předáním balíčku ho zkontrolujte)';
        [$entries, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(0, $checklist[$partial][0]);
        $this->db->pdo()->prepare('UPDATE bank_transactions SET amount = -300 WHERE id = ?')->execute([$tx]);
        self::assertSame(1, $this->packed(self::QUERY, self::BANK)[3][$partial][0], 'Soubor pohybu za 300 je u položky za 100.');
        self::assertSame(['prevzaty-pohyb.pdf', 'prevzaty-zapis.pdf'], $this->inPayments($entries, $this->foldersByNumber($sheet)['OZ-P']));
        [, , , , $text] = $this->packed(self::QUERY, ['bank' => 0] + self::BANK);
        self::assertStringNotContainsString('prevzaty-', $text);
    }

    /** Originál faktury se pozná i s jiným uloženým otiskem, s podpisem a dalšími soubory; podpis výpisu není doklad. */
    public function testPaymentFilesSkipTheOriginalWithItsSignatureAndSource(): void
    {
        $pdo = $this->db->pdo();
        // Fotka z příchozí schránky: pdf_hash je otisk fotky, PDF leží pod otiskem svého obsahu.
        $doc = $this->purchase('PF-S1', 'DOD-S1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $pdf = '%PDF-1.4 z fotky ' . $this->supplierId;
        $rel = PurchaseInvoicePdfArchiver::shardedRelPath($this->supplierId, hash('sha256', $pdf));
        $abs = $this->archive->archiveRoot() . '/' . $rel;
        @mkdir(dirname($abs), 0775, true);
        file_put_contents($abs, $pdf);
        $this->files[] = $abs;
        $pdo->prepare("UPDATE purchase_invoices SET pdf_path = ?, pdf_original_name = 'fotka.pdf', pdf_size_bytes = ?, pdf_hash = ?, source_hash = ? WHERE id = ?")
            ->execute([$rel, strlen($pdf), hash('sha256', 'fotka'), hash('sha256', '<isdoc/>'), $doc]);
        $cash = $this->cashPayment($doc, 40.00);
        Bootstrap::buildContainer()->get(CashReceiptConversionService::class)->attachOriginal($this->supplierId, $doc, $cash, $this->userId);
        $attached = (int) $pdo->query("SELECT document_id FROM document_links WHERE entity_type = 'cash_document' AND entity_id = {$cash}")->fetchColumn();
        self::assertGreaterThan(0, $attached);
        $file = $pdo->query("SELECT sha256, filename FROM documents WHERE id = {$attached}")->fetch(\PDO::FETCH_ASSOC);
        $this->files[] = $this->documentStorage->pathFor($this->supplierId, $file['sha256'], $file['filename']);
        $this->documentFile($attached, 'attachment', 'original.xml', '<dalsi/>');
        $signature = $this->dmsDocument('original.p7s', 'podpis originalu', 'purchase_invoice', $doc);
        $pdo->prepare('UPDATE documents SET signature_for_id = ? WHERE id = ?')->execute([$attached, $signature]);
        $this->dmsDocument('zdroj.isdoc', '<isdoc/>', 'bank_transaction', $this->bankPayment([$doc => 30.00]));
        $tx = $this->bankPayment([$doc => 30.00]);
        $statement = $this->dmsDocument('vypis.pdf', '%PDF-1.4 podepsany vypis', 'bank_transaction', $tx);
        $this->documentFile($statement, 'attachment', 'vypis.p7s', 'podpis vypisu');
        $pdo->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')
            ->execute([hash('sha256', '%PDF-1.4 podepsany vypis'), $tx]);

        // Totéž u staršího originálu bez uloženého otisku a s cestou, která ho nenese.
        $old = $this->purchase('PF-S3', 'DOD-S3', 50.00);
        $this->postPurchase($old, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
        $oldPdf = '%PDF-1.4 starsi original s3';
        $oldRel = 'supplier-' . $this->supplierId . '/starsi-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($this->archive->archiveRoot() . '/' . $oldRel, $oldPdf);
        $this->files[] = $this->archive->archiveRoot() . '/' . $oldRel;
        $pdo->prepare("UPDATE purchase_invoices SET pdf_path = ?, pdf_original_name = 'starsi.pdf', pdf_hash = NULL WHERE id = ?")->execute([$oldRel, $old]);
        $oldSigned = $this->dmsDocument('kopie-s3.pdf', $oldPdf, 'internal_document', $this->internalDocument('ID-S3', 10.00)['id']);
        $oldSignature = $this->dmsDocument('s3.p7s', 'podpis s3', 'bank_transaction', $this->bankPayment([$old => 50.00]));
        $pdo->prepare('UPDATE documents SET signature_for_id = ? WHERE id = ?')->execute([$oldSigned, $oldSignature]);
        // Kopie originálu a výpisu v příloze zápisu platby, bez vazby na dokument.
        $entry = $this->paymentEntry('bank', $tx, 30.00);
        $this->journalAttachment($entry, 'kopie-originalu.pdf', $pdf);
        $this->journalAttachment($entry, 'kopie-vypisu.pdf', '%PDF-1.4 podepsany vypis');
        // K platbě je připojený jen podpis, podepsaný originál je pouze u faktury.
        $scan = $this->purchase('PF-S2', 'DOD-S2', 50.00);
        $this->postPurchase($scan, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
        $signed = $this->dmsDocument('sken-s2.pdf', '%PDF-1.4 sken s2', 'purchase_invoice', $scan);
        $only = $this->dmsDocument('sken-s2.p7s', 'podpis s2', 'bank_transaction', $this->bankPayment([$scan => 50.00]));
        $pdo->prepare('UPDATE documents SET signature_for_id = ? WHERE id = ?')->execute([$signed, $only]);

        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-S1/uhrady/pokladni-doklad.pdf'], array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, '/uhrady/'))));
        $proofs = [];
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $proofs[(string) $sheet->getCell('C' . $r)->getValue()] = $sheet->getCell('S' . $r)->getValue();
        }
        ksort($proofs);
        self::assertSame(['ID-S3' => null] + array_fill_keys(['PF-S1', 'PF-S2', 'PF-S3'], 'Souhrn z evidované úhrady'), $proofs);
    }

    /** Zápočet z převodu dokládá zápis, na který odkazuje; je-li to zápis pohybu, i soubory pohybu. */
    public function testPaymentFilesOfImportedSettlement(): void
    {
        $pdo = $this->db->pdo();
        $account = (int) $pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '379' LIMIT 1")->fetchColumn();
        $settle = fn (int $doc, float $amount, int $entry) => $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, amount, settled_on, status, journal_entry_id)
            VALUES (?, 'purchase_invoice', ?, ?, ?, ?, 'confirmed', ?)")->execute([$this->supplierId, $doc, $account, $amount, self::DATE, $entry]);
        $internal = $this->purchase('PF-W1', 'DOD-W1', 100.00);
        $this->postPurchase($internal, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $manual = $this->manual([['321', 'debit', 100.00], ['379', 'credit', 100.00]]);
        $settle($internal, 100.00, $manual);
        $this->journalAttachment($manual, 'interni-doklad.pdf', '%PDF-1.4 interni');
        $fee = $this->purchase('PF-W2', 'DOD-W2', 100.00);
        $this->postPurchase($fee, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $tx = $this->bankPayment([$fee => 95.00]);
        $settle($fee, 5.00, $this->paymentEntry('bank', $tx, 100.00));
        $this->dmsDocument('potvrzeni.pdf', '%PDF-1.4 potvrzeni', 'bank_transaction', $tx);

        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-W1/uhrady/interni-doklad.pdf', '0002-PF-W2/uhrady/potvrzeni.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame(['Přiložený doklad', 'Přiložený doklad'], [$sheet->getCell('S9')->getValue(), $sheet->getCell('S10')->getValue()]);
        self::assertSame(['interni-doklad.pdf', 'potvrzeni.pdf', 'potvrzeni.pdf'], array_map(static fn (int $r): ?string => $payments->getCell('R' . $r)->getValue(), [6, 7, 8]));

        [$entries, , , , $text] = $this->packed(self::QUERY, ['bank' => 0] + self::BANK);
        self::assertSame(['0001-PF-W1/uhrady/interni-doklad.pdf', 'soupiska.xlsx'], $entries, 'Zápočet ze zápisu pohybu vyžaduje právo k bance.');
        self::assertStringNotContainsString('potvrzeni.pdf', $text);
        // Zápočet nad zápisem mezd: právo k bance, jeho source_id ale není pohyb, i když číslo souhlasí.
        $wage = $this->purchase('PF-W3', 'DOD-W3', 10.00);
        $this->postPurchase($wage, [['518', 'debit', 10.00], ['321', 'credit', 10.00]]);
        $payroll = $this->paymentEntry('payroll_payment', $tx, 10.00);
        $settle($wage, 10.00, $payroll);
        $this->journalAttachment($payroll, 'mzdy.pdf', '%PDF-1.4 mzdy');
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0003-PF-W3/uhrady/mzdy.pdf'], array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, 'PF-W3'))));
        [$entries] = $this->packed(self::QUERY, ['bank' => 0] + self::BANK);
        self::assertSame(['0001-PF-W1/uhrady/interni-doklad.pdf', 'soupiska.xlsx'], $entries);
        $this->db->pdo()->prepare('DELETE FROM invoice_settlements WHERE doc_id = ?')->execute([$wage]);
        // Zápis pohybu z výpisu cizí firmy soubory nedá ani přes zápočet.
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->sourceSupplierId, $tx]);
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-W1/uhrady/interni-doklad.pdf', 'soupiska.xlsx'], $entries);
        // Stornovaný zápis zápočet nedokládá.
        $this->posting->reverseManual($this->supplierId, $manual, ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        [$entries] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
    }

    /** Řádek, který je sám platbou: práva k bance a pokladně a žádný výpis, s volbou dokladů o úhradě i bez ní. */
    public function testPaymentRowsRequireTheirRightAndSkipTheStatement(): void
    {
        $doc = $this->purchase('PF-M1', 'DOD-M1', 200.00);
        $this->postPurchase($doc, [['518', 'debit', 200.00], ['321', 'credit', 200.00]]);
        $post = fn (string $source, int $id, string $account): int => $this->posting->postDocument($this->supplierId, $source, $id,
            self::lines([['321', 'debit', 90.00], ['568', 'debit', 10.00], [$account, 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $statement = '%PDF-1.4 vypis m';
        $tx = $this->bankPayment([$doc => 100.00]);
        $entry = $post('bank', $tx, '221');
        $this->db->pdo()->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([hash('sha256', $statement), $tx]);
        $this->dmsDocument('tajne-pohyb.pdf', '%PDF-1.4 pohyb', 'bank_transaction', $tx);
        $this->journalAttachment($entry, 'tajne-zapis.pdf', '%PDF-1.4 zapis');
        $linked = $this->dmsDocument('vypis-m.pdf', $statement, 'bank_transaction', $tx);
        $this->documentFile($linked, 'attachment', 'vypis-m.xml', 'dalsi soubor vypisu');
        $signature = $this->dmsDocument('vypis-m.p7s', 'podpis vypisu m', 'bank_transaction', $tx);
        $this->db->pdo()->prepare('UPDATE documents SET signature_for_id = ? WHERE id = ?')->execute([$linked, $signature]);
        $card = $post('card_settlement', $this->bankTransaction(-100.00), '379');
        $this->journalAttachment($card, 'tajne-karta.pdf', '%PDF-1.4 karta');
        $this->journalAttachment($card, 'vypis-m-karta.pdf', $statement);
        $writeOff = $post('card_writeoff', $this->bankTransaction(-100.00), '379');
        $this->journalAttachment($writeOff, 'tajne-uzavreni.pdf', '%PDF-1.4 uzavreni');
        $this->journalAttachment($writeOff, 'vypis-m-uzavreni.pdf', $statement);
        // Platba kartou, u které je jen výpis: důvod chybějícího podkladu vidí i uživatel bez práva k bance.
        $this->journalAttachment($post('card_settlement', $this->bankTransaction(-100.00), '379'), 'vypis-m-jediny.pdf', $statement);
        // Zdroj výplaty mezd a GoPay není pohyb výpisu, i když má stejné číslo: jeho dokumenty k řádku nepatří.
        foreach (['payroll_payment' => 'mzdy', 'gopay' => 'gopay'] as $source => $name) {
            $wallet = $post($source, $tx, '379');
            $this->journalAttachment($wallet, "tajne-{$name}.pdf", '%PDF-1.4 ' . $name);
            $this->journalAttachment($wallet, "vypis-m-{$name}.pdf", $statement);
        }
        // Starší výpis bez určené firmy.
        $old = $this->bankTransaction(-1.00);
        $this->db->pdo()->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE supplier_id IS NULL AND id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([hash('sha256', '%PDF-1.4 stary vypis'), $old]);
        $this->journalAttachment($writeOff, 'vypis-m-stary.pdf', '%PDF-1.4 stary vypis');
        $this->db->pdo()->prepare('UPDATE bank_statements SET file_hash = ? WHERE supplier_id IS NULL AND id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([hash('sha256', '%PDF-1.4 stary nahrany vypis'), $old]);
        $this->journalAttachment($writeOff, 'vypis-m-stary-nahrany.pdf', '%PDF-1.4 stary nahrany vypis');
        // Zápis platby, který ztratil vazbu na pohyb (převod, zrušené zaúčtování).
        $detached = $post('bank', $this->bankTransaction(-100.00), '379');
        $this->journalAttachment($detached, 'tajne-odpojeny.pdf', '%PDF-1.4 odpojeny');
        $this->journalAttachment($detached, 'vypis-m-odpojeny.pdf', $statement);
        $detachedCash = $post('cash', $this->cashPayment($this->purchase('PF-M3', 'DOD-M3', 1.00), 1.00), '211');
        $this->journalAttachment($detachedCash, 'tajne-pokladna-odpojena.pdf', '%PDF-1.4 odpojena pokladna');
        $this->db->pdo()->prepare('UPDATE journal_entries SET source_id = NULL WHERE id IN (?, ?)')->execute([$detached, $detachedCash]);
        // K pohybu je připojený jen podpis výpisu, výpis sám leží v Dokumentech bez vazby.
        $second = $this->purchase('PF-M2', 'DOD-M2', 100.00);
        $this->postPurchase($second, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $signedTx = $this->bankPayment([$second => 100.00]);
        $post('bank', $signedTx, '221');
        $other = '%PDF-1.4 druhy vypis';
        $this->db->pdo()->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([hash('sha256', $other), $signedTx]);
        $unlinked = $this->dmsDocument('vypis-m2.pdf', $other, 'bank_transaction', $signedTx);
        $this->db->pdo()->prepare('DELETE FROM document_links WHERE document_id = ?')->execute([$unlinked]);
        $alone = $this->dmsDocument('vypis-m2.p7s', 'podpis druheho vypisu', 'bank_transaction', $signedTx);
        $this->db->pdo()->prepare('UPDATE documents SET signature_for_id = ? WHERE id = ?')->execute([$unlinked, $alone]);
        $cash = $this->cashPayment($doc, 100.00);
        $post('cash', $cash, '211');
        $this->dmsDocument('tajne-pokladna.pdf', '%PDF-1.4 pokladna', 'cash_document', $cash);
        // Výpis jako jediný podklad interního dokladu zůstává jeho originálem.
        $internal = $this->internalDocument('ID-M1', 80.00);
        $this->dmsDocument('poplatky.pdf', $statement, 'internal_document', $internal['id']);

        $own = static fn (array $entries): array => array_values(array_filter($entries, static fn (string $e): bool => !str_contains($e, '/uhrady/')));
        $byName = static fn (array $entries): array => array_count_values(array_map(basename(...), $own($entries)));
        [$without, , , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        [$with, , , , $text] = $this->packed(self::QUERY, self::BANK);
        self::assertStringNotContainsString('vypis-m', $text);
        self::assertSame($without, $own($with), 'Volba soubory jen přidává.');
        self::assertGreaterThan(count($without), count($with));
        $expected = ['tajne-pohyb.pdf' => 1, 'tajne-zapis.pdf' => 1, 'tajne-karta.pdf' => 1, 'tajne-uzavreni.pdf' => 1, 'tajne-odpojeny.pdf' => 1, 'tajne-mzdy.pdf' => 1, 'tajne-gopay.pdf' => 1, 'tajne-pokladna.pdf' => 1, 'tajne-pokladna-odpojena.pdf' => 1, 'poplatky.pdf' => 1, 'soupiska.xlsx' => 1];
        self::assertEqualsCanonicalizing($expected, $byName($without));
        self::assertEqualsCanonicalizing(array_keys($expected), array_keys($byName($without)));
        self::assertSame(7, $checklist['Bankovní pohyby: výpis z banky se nepřikládá (obsahuje i jiné pohyby), doložte potvrzením o platbě'][0], 'Pohyby, karty, mzdy i zápis bez pohybu; GoPay má vlastní řádek.');

        foreach ([false, true] as $withPayments) {
            [$entries, , , $checklist, $text] = $this->packed(self::QUERY, ['bank' => 0] + self::BANK, $withPayments);
            self::assertEqualsCanonicalizing(['tajne-pokladna.pdf', 'tajne-pokladna-odpojena.pdf', 'poplatky.pdf', 'soupiska.xlsx'], array_keys($byName($entries)));
            self::assertSame(7, $checklist['Bankovní pohyby: výpis z banky se nepřikládá (obsahuje i jiné pohyby), doložte potvrzením o platbě'][0]);
            self::assertSame(6, $checklist['Originál nepřístupný (chybí oprávnění k dokumentům, fakturám, ostatním položkám, bance nebo pokladně)'][0]);
            foreach (['tajne-pohyb', 'tajne-zapis', 'tajne-karta', 'tajne-uzavreni', 'tajne-odpojeny', 'tajne-mzdy', 'tajne-gopay', 'vypis-m'] as $name) {
                self::assertStringNotContainsString($name, $text);
            }
            [$entries, , , $checklist, $text] = $this->packed(self::QUERY, ['cash' => 0] + self::BANK, $withPayments);
            self::assertEqualsCanonicalizing(['tajne-pohyb.pdf', 'tajne-zapis.pdf', 'tajne-karta.pdf', 'tajne-uzavreni.pdf', 'tajne-odpojeny.pdf', 'tajne-mzdy.pdf', 'tajne-gopay.pdf', 'poplatky.pdf', 'soupiska.xlsx'], array_keys($byName($entries)));
            self::assertSame(2, $checklist['Originál nepřístupný (chybí oprávnění k dokumentům, fakturám, ostatním položkám, bance nebo pokladně)'][0]);
            self::assertStringNotContainsString('tajne-pokladna', $text);
        }
    }

    /** Dokument připojený k pohybu se přiloží i k řádku karty, mezd a výplaty GoPay, jen s právem k bance. */
    public function testMovementDocumentsOfCardPayrollAndGoPayRows(): void
    {
        $post = fn (string $source, int $id): int => $this->posting->postDocument($this->supplierId, $source, $id,
            self::lines([['568', 'debit', 10.00], ['379', 'credit', 10.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $movement = function (string $name, float $amount = -10.00): int {
            $tx = $this->bankTransaction($amount);
            $this->db->pdo()->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
            $this->dmsDocument("{$name}.pdf", '%PDF-1.4 ' . $name, 'bank_transaction', $tx);
            return $tx;
        };
        foreach (['card_settlement' => 'k-vyporadani', 'card_writeoff' => 'k-uzavreni'] as $source => $name) {
            $post($source, $movement($name));
        }
        $pdo = $this->db->pdo();
        $payroll = $movement('k-mzdy', 100.00);
        $pdo->exec('SET foreign_key_checks = 0');
        $post('payroll_payment', $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $payroll, 910000000, self::DATE));
        $pdo->exec('SET foreign_key_checks = 1');
        $clearing = $this->goPayClearing($movement('k-vyplata'), '%PDF-1.4 vyuctovani');
        $post('gopay', $this->goPayMovement($clearing, 'payout'));
        $post('gopay', $this->goPayMovement($clearing, 'clearing_fee'));
        // Výplata spárovaná jen s avízem, zaúčtování převodu čeká na výpis.
        $waiting = $this->goPayClearing($notice = $movement('k-avizu'), '%PDF-1.4 vyuctovani 2');
        $this->db->pdo()->prepare('UPDATE gopay_clearings SET bank_transaction_id = NULL, payout_match_transaction_id = ? WHERE id = ?')->execute([$notice, $waiting]);
        $post('gopay', $this->goPayMovement($waiting, 'payout'));

        $names = static fn (array $entries): array => array_values(array_diff(array_map(basename(...), $entries), ['soupiska.xlsx']));
        foreach ([false, true] as $withPayments) {
            [$entries, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, $withPayments);
            self::assertEqualsCanonicalizing(['k-vyporadani.pdf', 'k-uzavreni.pdf', 'k-mzdy.pdf', 'k-vyplata.pdf', 'k-avizu.pdf'], $names($entries), 'Potvrzení o výplatě se k poplatku nepřikládá.');
            self::assertSame(1, $checklist['Doklady bez originálu v evidenci'][0], 'Jen poplatek GoPay.');
            self::assertSame(3, $checklist['Pohyby GoPay: vyúčtování se nepřikládá (obsahuje i jiné pohyby), doložte jiným dokladem k platbě nebo poplatku'][0]);
            self::assertSame('Doklad je sám platbou', $sheet->getCell('R9')->getValue());
        }
        [$entries, , , $checklist, $text] = $this->packed(self::QUERY, ['bank' => 0] + self::BANK);
        self::assertSame([], $names($entries));
        self::assertStringNotContainsString('k-mzdy', $text);
        self::assertSame(5, $checklist['Originál nepřístupný (chybí oprávnění k dokumentům, fakturám, ostatním položkám, bance nebo pokladně)'][0]);
    }

    /** Položka založená ze zůstatku zápisu nemá vlastní zápis: úhradu, soubory i podklady nese řádek toho zápisu. */
    public function testItemCreatedFromEntryBalanceShowsItsPaymentsOnTheEntryRow(): void
    {
        $lines = [['518', 'debit', 100.00], ['379', 'credit', 100.00]];
        $entry = $this->manual($lines);
        $this->manual($lines);
        $partial = $this->manual([['518', 'debit', 300.00], ['379', 'credit', 300.00]]);
        [$whole, $part] = [$this->originItem('OP-1', 100.00, $entry), $this->originItem('OP-2', 40.00, $partial)];
        $tx = $this->itemPayment([$whole => 100.00]);
        $this->dmsDocument('potvrzeni-op.pdf', '%PDF-1.4 potvrzeni op', 'bank_transaction', $tx);
        $this->dmsDocument('smlouva-op.pdf', '%PDF-1.4 smlouva op', 'other_item', $whole);
        $this->dmsDocument('smlouva-cast.pdf', '%PDF-1.4 smlouva cast', 'other_item', $part);

        $cells = static fn (\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array => array_map(static fn (int $r): array =>
            [(string) $sheet->getCell('R' . $r)->getValue(), (string) $sheet->getCell('S' . $r)->getValue()], [9, 10, 11]);
        $unpaid = ['Neuhrazeno (položka OP-2 na 40,00 CZK, ne celý zápis)', 'Chybí podklad'];
        [$entries, $sheet, $payments, $checklist] = $this->packed(self::QUERY, self::BANK);
        self::assertSame([['Uhrazeno (položka OP-1)', 'Přiložený doklad'], ['', ''], $unpaid], $cells($sheet));
        $folder = rtrim((string) $sheet->getCell('P9')->getValue(), '/');
        $partFolder = rtrim((string) $sheet->getCell('P11')->getValue(), '/');
        self::assertSame([$folder . '/smlouva-op.pdf', $folder . '/uhrady/potvrzeni-op.pdf', $partFolder . '/smlouva-cast.pdf', 'soupiska.xlsx'], $entries);
        // Podklad položky dokládá jen zápis, který položka kryje celý.
        self::assertSame('Originál přiložen — smlouva-op.pdf', $sheet->getCell('Q9')->getValue());
        self::assertSame('Bez originálu v evidenci — smlouva-cast.pdf; přiložený podklad patří ostatní položce, ne celému zápisu', $sheet->getCell('Q11')->getValue());
        self::assertSame(2, $checklist['Doklady bez originálu v evidenci'][0]);
        self::assertStringContainsString('položka OP-1', json_encode($payments->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        [$entries, $sheet, , $checklist, $text] = $this->packed(self::QUERY, ['other_items' => 0] + self::BANK);
        self::assertSame([['bez oprávnění', 'bez oprávnění'], ['', ''], ['bez oprávnění', 'bez oprávnění']], $cells($sheet));
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertDoesNotMatchRegularExpression('/OP-1|smlouva|potvrzeni-op/', $text);
        self::assertSame(['Originál nepřístupný (chybí oprávnění)', 'Bez originálu v evidenci'], [$sheet->getCell('Q9')->getValue(), $sheet->getCell('Q10')->getValue()]);
        self::assertSame(2, $checklist['Úhrada nehodnocena (chybí oprávnění k přijatým fakturám nebo ostatním pohledávkám a závazkům)'][0]);

        // Stejný soubor připojený i k zápisu je podklad zápisu.
        $this->journalAttachment($partial, 'priloha.pdf', '%PDF-1.4 smlouva cast');
        self::assertSame('Originál přiložen — smlouva-cast.pdf', $this->packed(self::QUERY, self::BANK)[1]->getCell('Q11')->getValue());

        // Storno položky zruší předpis: zápis je zase bez položky.
        $this->db->pdo()->prepare("UPDATE other_items SET status = 'cancelled' WHERE id = ?")->execute([$part]);
        $this->db->pdo()->prepare("UPDATE journal_settlement_allocations SET released_on = ? WHERE doc_type = 'other_item' AND doc_id = ? AND kind = 'origin'")->execute([self::DATE, $part]);
        self::assertSame(['', ''], $cells($this->packed(self::QUERY, self::BANK)[1])[2]);
    }

    /** Celý zápis se pozná z čisté částky po červeném stornu; počet dotazů neroste se zápisy ani položkami. */
    public function testOriginItemsCompareNetEntryAmountInConstantQueries(): void
    {
        $red = $this->manual([['518', 'debit', 100.00], ['379', 'credit', 100.00], ['518', 'debit', 40.00, ['is_red_storno' => true]], ['379', 'credit', 40.00, ['is_red_storno' => true]]]);
        $this->originItem('OP-R', 60.00, $red);
        self::assertSame('Neuhrazeno (položka OP-R)', $this->packed(self::QUERY, self::BANK)[1]->getCell('R9')->getValue());

        $documents = [];
        for ($i = 1; $i <= 8; $i++) {
            $entry = $this->manual([['518', 'debit', 100.00], ['379', 'credit', 100.00]]);
            $this->originItem("OP-{$i}a", 60.00, $entry);
            $this->originItem("OP-{$i}b", 40.00, $entry);
            $documents[] = ['doc_kind' => 'entry', 'doc_id' => $entry, 'entry_ids' => [$entry]];
        }
        $service = Bootstrap::buildContainer()->get(JournalDocumentPaymentsService::class);
        $selects = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
        $count = function (array $documents) use ($service, $selects): int {
            $before = $selects();
            $rows = $service->withOriginItems($this->supplierId, $documents);
            $queries = $selects() - $before;
            foreach ($rows as $row) {
                self::assertSame([false, false], array_values($row['origin_items']));
            }
            return $queries;
        };
        self::assertSame(3, $count([$documents[0]]));
        self::assertSame(3, $count($documents));
        // Jeden zápis ve dvou řádcích soupisky: položky mají oba.
        self::assertSame(3, $count([$documents[0], $documents[0]]));
    }

    /** Platba kartou má v soupisce řádek pohybu i vypořádání: soubor je jednou a za hromadnou výplatu se nevydává. */
    public function testSharedCardMovementIsNotReportedAsBulkPayroll(): void
    {
        $tx = $this->bankTransaction(-100.00);
        $this->db->pdo()->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        foreach (['bank', 'card_settlement'] as $source) {
            $this->posting->postDocument($this->supplierId, $source, $tx, self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        $this->dmsDocument('karta.pdf', '%PDF-1.4 karta', 'bank_transaction', $tx);
        [$packed, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        self::assertCount(2, $packed);
        $folder = rtrim((string) $sheet->getCell('P9')->getValue(), '/');
        self::assertSame('Originál přiložen — karta.pdf; soubor společný pro víc řádků soupisky (2)', $sheet->getCell('Q9')->getValue());
        self::assertSame('Doloženo společným souborem — soubor společný pro víc řádků soupisky (2) je ve složce ' . $folder, $sheet->getCell('Q10')->getValue());
        self::assertSame(0, $checklist['Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)'][0]);
    }

    /** Vrácená výplata má vlastní pohyb: potvrzení jediné výplaty ani jejího vrácení společné není. */
    public function testReturnedPayrollPaymentIsNotShared(): void
    {
        $pdo = $this->db->pdo();
        [$tx, $back] = [$this->bankTransaction(100.00), $this->bankTransaction(-100.00)];
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id IN (SELECT statement_id FROM bank_transactions WHERE id IN (?, ?))')->execute([$this->supplierId, $tx, $back]);
        $pdo->exec('SET foreign_key_checks = 0');
        $match = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, 940000000, self::DATE);
        $pdo->exec('SET foreign_key_checks = 1');
        $returned = $this->reversePayrollPaymentMatch($pdo, $match, $back);
        foreach ([$match, $returned] as $id) {
            $this->posting->postDocument($this->supplierId, 'payroll_payment', $id, self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        $this->dmsDocument('vyplata.pdf', '%PDF-1.4 vyplata', 'bank_transaction', $tx);
        $this->dmsDocument('vraceni.pdf', '%PDF-1.4 vraceni', 'bank_transaction', $back);
        $sheet = $this->packed(self::QUERY, self::BANK, false)[1];
        self::assertSame(['Originál přiložen — vyplata.pdf', 'Originál přiložen — vraceni.pdf'], [$sheet->getCell('Q9')->getValue(), $sheet->getCell('Q10')->getValue()]);
    }

    /** Vrátí-li banka víc výplat jedním pohybem, je potvrzení společné stejně jako u výplaty, i když je v balíčku jen jedno vrácení. */
    public function testBulkPayrollReturnIsReportedAsShared(): void
    {
        $pdo = $this->db->pdo();
        $back = $this->bankTransaction(-300.00);
        $entries = [];
        for ($i = 0; $i < 3; $i++) {
            $tx = $this->bankTransaction(100.00);
            $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id IN (SELECT statement_id FROM bank_transactions WHERE id IN (?, ?))')->execute([$this->supplierId, $tx, $back]);
            $pdo->exec('SET foreign_key_checks = 0');
            $match = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, 950000000 + $i, self::DATE);
            $pdo->exec('SET foreign_key_checks = 1');
            $entries[] = $this->posting->postDocument($this->supplierId, 'payroll_payment', $this->reversePayrollPaymentMatch($pdo, $match, $back),
                self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        $this->dmsDocument('vraceni.pdf', '%PDF-1.4 vraceni', 'bank_transaction', $back);
        $shared = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        [$packed, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        self::assertCount(2, $packed);
        self::assertSame('Originál přiložen — vraceni.pdf; potvrzení společné pro víc výplat a odvodů (3)', $sheet->getCell('Q9')->getValue());
        self::assertSame(3, $checklist[$shared][0]);

        $pdo->prepare('UPDATE journal_entries SET entry_date = ? WHERE id IN (?, ?)')->execute(['2099-07-01', $entries[0], $entries[2]]);
        [, $sheet, , $checklist] = $this->packed(['date_from' => '2099-01-01', 'date_to' => '2099-06-30'] + self::QUERY, self::BANK, false);
        self::assertStringEndsWith('výplat a odvodů (3)', (string) $sheet->getCell('Q9')->getValue());
        self::assertSame(1, $checklist[$shared][0]);
    }

    /** Podklad položky, která kryje jen část zápisu, nezakryje ztracenou přílohu zápisu a po ztrátě se za přiložený nevydává. */
    public function testPartialItemDocumentDoesNotHideLostFiles(): void
    {
        $partial = $this->manual([['518', 'debit', 300.00], ['379', 'credit', 300.00]]);
        $document = $this->dmsDocument('smlouva-cast.pdf', '%PDF-1.4 smlouva cast', 'other_item', $this->originItem('OP-2', 40.00, $partial));
        $status = fn (): string => (string) $this->packed(self::QUERY, self::BANK, false)[1]->getCell('Q9')->getValue();
        $this->journalAttachment($partial, 'ztracena.pdf', '%PDF-1.4 ztracena');
        unlink((string) end($this->files));
        self::assertSame('Soubor originálu chybí v úložišti — smlouva-cast.pdf; přiložený podklad patří ostatní položce, ne celému zápisu', $status());

        $this->db->pdo()->prepare('DELETE FROM journal_entry_attachments WHERE entry_id = ?')->execute([$partial]);
        $this->db->pdo()->prepare("UPDATE documents SET filename = 'neexistuje.pdf', sha256 = ? WHERE id = ?")->execute([hash('sha256', 'neexistuje'), $document]);
        self::assertSame('Bez originálu v evidenci — část souborů chybí v úložišti', $status());
    }

    /** Přiložený soubor platby, která hradí víc faktur nebo položek, je v kontrolním seznamu; čí jsou ostatní, seznam neříká. */
    /** Potvrzení hromadné platby je v balíčku jednou, do limitu velikosti se počítá jednou a ostatní faktury na něj odkazují. */
    public function testBulkInvoicePaymentConfirmationIsPackedOnce(): void
    {
        $amounts = [];
        foreach (['PF-H1', 'PF-H2', 'PF-H3'] as $number) {
            $invoice = $this->purchase($number, 'D-' . $number, 50.00);
            $this->postPurchase($invoice, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
            $amounts[$invoice] = 50.00;
        }
        $bytes = '%PDF-1.4 ' . str_repeat('hromadna platba ', 100);
        $this->dmsDocument('hromadna.pdf', $bytes, 'bank_transaction', $this->bankPayment($amounts));

        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        $stored = '0001-PF-H1/uhrady/hromadna.pdf';
        self::assertSame([$stored, 'soupiska.xlsx'], $entries);
        self::assertSame(['hromadna.pdf', $stored, $stored], array_map(static fn (int $r): ?string => $payments->getCell('R' . $r)->getValue(), [6, 7, 8]));
        foreach ([6, 7, 8] as $row) {
            self::assertSame('0001-PF-H1/uhrady/', $payments->getCell('R' . $row)->getHyperlink()->getUrl());
        }
        self::assertSame(['0001-PF-H1/', '0001-PF-H1/uhrady/', '0001-PF-H1/uhrady/'], array_map(static fn (int $r): ?string => $sheet->getCell('P' . $r)->getValue(), [9, 10, 11]));
        self::assertSame(array_fill(0, 3, 'Přiložený doklad'), array_map(static fn (int $r): ?string => $sheet->getCell('S' . $r)->getValue(), [9, 10, 11]));
        $prepared = $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $this->access(self::BANK), null, withPayments: true);
        self::assertSame(strlen($bytes), $prepared['bytes']);
    }

    public function testSharedPaymentFileOfDocumentsIsInTheChecklist(): void
    {
        $group = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        [$f1, $f2, $f3, $f4] = array_map(fn (int $i): int => $this->purchase('PF-S' . $i, 'DOD-S' . $i, 50.00), [1, 2, 3, 4]);
        [$o1, $o2, $o3, $o4] = array_map(fn (int $i): int => $this->otherItem('OZ-S' . $i, 50.00), [1, 2, 3, 4]);
        // 1 a 2 společná platba se souborem, 3 vlastní platba se souborem, 4 společná platba bez souboru.
        [$fRest, $oRest] = [$this->purchase('PF-S5', 'DOD-S5', 50.00), $this->otherItem('OZ-S5', 50.00)];
        foreach ([$f1, $f2, $f3, $f4, $fRest] as $invoice) {
            $this->postPurchase($invoice, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
        }
        $this->dmsDocument('faktury.pdf', '%PDF-1.4 faktury', 'bank_transaction', $this->bankPayment([$f1 => 50.00, $f2 => 50.00]));
        $this->dmsDocument('faktura.pdf', '%PDF-1.4 faktura', 'bank_transaction', $this->bankPayment([$f3 => 50.00]));
        $this->bankPayment([$f4 => 50.00, $fRest => 50.00]);
        $this->dmsDocument('polozky.pdf', '%PDF-1.4 polozky', 'bank_transaction', $this->itemPayment([$o1 => 50.00, $o2 => 50.00]));
        $this->dmsDocument('polozka.pdf', '%PDF-1.4 polozka', 'bank_transaction', $this->itemPayment([$o3 => 50.00]));
        $this->itemPayment([$o4 => 50.00, $oRest => 50.00]);

        [$entries, , , $checklist] = $this->packed(self::QUERY, self::BANK);
        self::assertCount(4 + 1, $entries, 'Čtyři různé soubory, každý jednou, a soupiska.');
        self::assertSame(4, $checklist[$group][0]);
        preg_match_all('/(?:PF|OZ)-S\d/', $checklist[$group][1], $listed);
        sort($listed[0]);
        self::assertSame(['OZ-S1', 'OZ-S2', 'PF-S1', 'PF-S2'], $listed[0]);

        self::assertSame(0, $this->packed(self::QUERY, self::BANK, false)[3][$group][0], 'Bez volby se soubor nepřikládá.');
        foreach (['bank', 'documents'] as $right) {
            self::assertSame(0, $this->packed(self::QUERY, [$right => 0] + self::BANK)[3][$group][0], $right);
        }
    }

    /** Totéž u pokladního dokladu a zápočtu zápisem; druhý doklad může být mimo výběr a balíček o něm mlčí. */
    public function testSharedCashDocumentAndOffsetOfItemsAreInTheChecklist(): void
    {
        $group = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        $pdo = $this->db->pdo();
        $items = [];
        foreach (['OZ-K1', 'OZ-K2', 'OZ-K3', 'OZ-Z1', 'OZ-Z2', 'OZ-Z3', 'OZ-B1', 'OZ-B2'] as $number) {
            $items[$number] = $this->otherItem($number, 50.00);
        }
        $cash = $this->itemCash($items['OZ-K1'], 100.00);
        $pdo->prepare('UPDATE other_item_allocations SET amount = 50 WHERE cash_document_id = ?')->execute([$cash]);
        $pdo->prepare('INSERT INTO other_item_allocations (supplier_id, other_item_id, cash_document_id, amount, payment_on) VALUES (?, ?, ?, 50, ?)')->execute([$this->supplierId, $items['OZ-K2'], $cash, self::DATE]);
        $this->dmsDocument('listina.pdf', '%PDF-1.4 listina', 'cash_document', $cash);
        $this->dmsDocument('vlastni-doklad.pdf', '%PDF-1.4 vlastni doklad', 'cash_document', $this->itemCash($items['OZ-K3'], 50.00));
        $manual = fn (float $amount): int => $this->manual([['379', 'debit', $amount], ['221', 'credit', $amount]]);
        [$both, $single] = [$manual(100.00), $manual(50.00)];
        $this->allocateEntry($items['OZ-Z1'], $both, 50.00);
        $this->allocateEntry($items['OZ-Z2'], $both, 50.00);
        $this->allocateEntry($items['OZ-Z3'], $single, 50.00);
        $this->journalAttachment($both, 'zapocet.pdf', '%PDF-1.4 zapocet obou');
        $this->journalAttachment($single, 'zapocet-jeden.pdf', '%PDF-1.4 zapocet jeden');
        $document = $this->dmsDocument('banka.pdf', '%PDF-1.4 banka', 'bank_transaction', $this->itemPayment([$items['OZ-B1'] => 50.00, $items['OZ-B2'] => 50.00]));

        $listed = static function (array $checklist) use ($group): array {
            preg_match_all('/OZ-[A-Z]\d/', $checklist[$group][1], $m);
            sort($m[0]);
            return $m[0];
        };
        self::assertSame(['OZ-B1', 'OZ-B2', 'OZ-K1', 'OZ-K2', 'OZ-Z1', 'OZ-Z2'], $listed($this->packed(self::QUERY, self::BANK)[3]));
        self::assertSame(['OZ-B1', 'OZ-B2', 'OZ-Z1', 'OZ-Z2'], $listed($this->packed(self::QUERY, ['cash' => 0] + self::BANK)[3]), 'Bez práva k pokladně.');

        // Druhé doklady mimo výběr: upozornění zůstane, jejich čísla v balíčku nejsou.
        $pdo->prepare('UPDATE journal_entries SET entry_date = ? WHERE supplier_id = ? AND document_no IN (?, ?, ?)')->execute(['2099-07-01', $this->supplierId, 'OZ-K2', 'OZ-Z2', 'OZ-B2']);
        $query = ['date_from' => '2099-01-01', 'date_to' => '2099-06-30'] + self::QUERY;
        [, , , $checklist, $text] = $this->packed($query, self::BANK);
        self::assertSame(['OZ-B1', 'OZ-K1', 'OZ-Z1'], $listed($checklist));
        self::assertDoesNotMatchRegularExpression('/OZ-[KZB]2/', $text);

        // Soubor je v evidenci, ale na disku chybí: do balíčku se nedostal, upozornění není.
        $pdo->prepare("UPDATE documents SET filename = 'neexistuje.pdf', sha256 = ? WHERE id = ?")->execute([hash('sha256', 'neexistuje'), $document]);
        [, , , $checklist] = $this->packed($query, self::BANK);
        self::assertSame(['OZ-K1', 'OZ-Z1'], $listed($checklist));
        self::assertSame(1, $checklist['Soubor dokladu o úhradě chybí v úložišti (evidence ho uvádí, na disku není)'][0]);
    }

    /** Řádek, který je sám společnou platbou, je v kontrolním seznamu i bez volby dokladů o úhradě, když má přiložený soubor. */
    public function testRowsThatAreSharedPaymentsAreInTheChecklist(): void
    {
        $group = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        $invoices = array_map(fn (int $i): int => $this->purchase('PF-R' . $i, 'DOD-R' . $i, 50.00), range(1, 11));
        $items = array_map(fn (int $i): int => $this->otherItem('OZ-R' . $i, 50.00), [1, 2, 3, 4, 5]);
        $cash = $this->itemCash($items[3], 100.00);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE other_item_allocations SET amount = 50 WHERE cash_document_id = ?')->execute([$cash]);
        $pdo->prepare('INSERT INTO other_item_allocations (supplier_id, other_item_id, cash_document_id, amount, payment_on) VALUES (?, ?, ?, 50, ?)')->execute([$this->supplierId, $items[4], $cash, self::DATE]);
        $rows = [
            'faktury'  => ['bank', $this->bankPayment([$invoices[0] => 50.00, $invoices[1] => 50.00])],
            'polozky'  => ['bank', $this->itemPayment([$items[0] => 50.00, $items[1] => 50.00])],
            'pokladna' => ['cash', $cash],
            'jedna'    => ['bank', $this->bankPayment([$invoices[2] => 50.00])],
            'bez'      => ['bank', $this->bankPayment([$invoices[3] => 50.00, $invoices[4] => 50.00])],
            // Vypořádání karty: soubor u zápisu i u pohybu.
            'karta'    => ['card_settlement', $this->bankPayment([$invoices[5] => 50.00, $invoices[6] => 50.00])],
            'pohyb'    => ['card_settlement', $this->bankPayment([$invoices[7] => 50.00, $invoices[8] => 50.00])],
            'ztracena' => ['bank', $this->bankPayment([$invoices[9] => 50.00, $invoices[10] => 50.00])],
        ];
        foreach ($rows as $name => [$source, $id]) {
            $entry = $this->posting->postDocument($this->supplierId, $source, $id, self::lines([['321', 'debit', 100.00], [$source === 'cash' ? '211' : '221', 'credit', 100.00]]),
                ['entry_date' => self::DATE, 'document_no' => 'PL-' . $name, 'posted_by' => $this->userId]);
            if (in_array($name, ['polozky', 'karta'], true)) {
                // Příloha zápisu pohybu je soubor celé platby stejně jako dokument u pohybu.
                $this->journalAttachment($entry, $name . '.pdf', '%PDF-1.4 ' . $name);
            } elseif ($name !== 'bez') {
                $this->dmsDocument($name . '.pdf', '%PDF-1.4 ' . $name, $source === 'cash' ? 'cash_document' : 'bank_transaction', $id);
            }
            if ($name === 'ztracena') {
                self::assertTrue(unlink($this->files[array_key_last($this->files)]));
            }
        }
        // Jen řádky plateb: faktury a položky na bankovní ani pokladní účet nesahají.
        $query = ['line_account_from' => '2', 'line_account_to' => '2'];
        foreach ([false, true] as $withPayments) {
            [$entries, $sheet, , $checklist] = $this->packed($query, self::BANK, $withPayments);
            self::assertCount(7, $entries, 'Šest souborů a soupiska.');
            $expected = [];
            foreach ($entries as $entry) {
                if (preg_match('#^(\d+)[^/]*/(faktury|polozky|pokladna|karta|pohyb)\.pdf$#', $entry, $m)) {
                    $expected[] = (int) $m[1];
                }
            }
            self::assertCount(5, $expected);
            self::assertSame(5, $checklist[$group][0]);
            preg_match_all('/(?:^|, )(\d+) /', $checklist[$group][1], $listed);
            self::assertEqualsCanonicalizing($expected, array_map(intval(...), $listed[1]));
            self::assertStringNotContainsString('společn', json_encode($sheet->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'Stav řádků se nemění.');
        }
        self::assertSame(1, $this->packed($query, ['bank' => 0] + self::BANK, false)[3][$group][0]);
        self::assertSame(4, $this->packed($query, ['cash' => 0] + self::BANK, false)[3][$group][0]);
        // Zbude-li u platby jediný doklad na část její částky, přejde řádek mezi platby nespárované celé.
        $pdo->prepare('UPDATE other_item_allocations SET reversed_on = ? WHERE other_item_id = ?')->execute([self::DATE, $items[4]]);
        $pdo->prepare('DELETE FROM payment_matches WHERE purchase_invoice_id = ?')->execute([$invoices[8]]);
        $after = $this->packed($query, self::BANK, false)[3];
        self::assertSame(3, $after[$group][0]);
        self::assertSame(2, $after['Soubor k platbě, která není spárovaná celá (potvrzení může nést i jiné platby a údaje jiných osob, před předáním balíčku ho zkontrolujte)'][0]);
    }

    /** Platba s menším součtem úhrad, než je její částka, může nést i jiné platby; jen ve stejné měně a jen s nějakou úhradou. */
    public function testPartiallyMatchedPaymentRule(): void
    {
        $pdo = $this->db->pdo();
        $exec = static function (string $sql, array $params) use ($pdo): void {
            $pdo->prepare($sql)->execute($params);
        };
        $payroll = function (float $amount, int $matches, int $run) use ($pdo): int {
            $tx = $this->bankTransaction($amount);
            $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
            $pdo->exec('SET foreign_key_checks = 0');
            for ($i = 0; $i < $matches; $i++) {
                $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, $run + $i, self::DATE);
            }
            $pdo->exec('SET foreign_key_checks = 1');
            return $tx;
        };
        $invoice = fn (string $number): int => $this->purchase($number, 'D-' . $number, 100.00);
        $item = fn (string $number): int => $this->otherItem($number, 100.00);
        $resize = static fn (int $tx, float $amount, string $currency = 'CZK') => $exec('UPDATE bank_transactions SET amount = ?, currency = ? WHERE id = ?', [$amount, $currency, $tx]);
        $bank = [];
        $bank['mzda 100 z 300'] = $payroll(300.00, 1, 981000000);
        $bank['mzdy 200 z 300'] = $payroll(300.00, 2, 982000000);
        $bank['mzda celá'] = $payroll(100.00, 1, 983000000);
        $bank['mzda 60 + 40'] = $this->bankTransaction(100.00);
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $bank['mzda 60 + 40']]);
        $pdo->exec('SET foreign_key_checks = 0');
        $this->insertSplitPayrollPaymentMatches($pdo, $this->supplierId, $bank['mzda 60 + 40'], 983000001, self::DATE, [6000, 4000]);
        $pdo->exec('SET foreign_key_checks = 1');

        $bank['faktura celá'] = $this->bankPayment([$invoice('PF-N1') => 100.00]);
        $bank['faktura 100 ze 100,01'] = $this->bankPayment([$invoice('PF-N2') => 100.00]);
        $resize($bank['faktura 100 ze 100,01'], -100.01);
        // Úhrady nad částku pohybu žádný neznámý zbytek nemají.
        $bank['faktura 100 z 90'] = $this->bankPayment([$invoice('PF-N6') => 100.00]);
        $resize($bank['faktura 100 z 90'], -90.00);
        // Dvě částečné úhrady téže faktury dají dohromady celý pohyb.
        $twice = $invoice('PF-N3');
        $bank['faktura 60 + 40'] = $this->bankPayment([$twice => 60.00]);
        $exec('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, 40)', [$this->supplierId, $bank['faktura 60 + 40'], $twice]);
        $resize($bank['faktura 60 + 40'], -100.00);
        $bank['dvě faktury celé'] = $this->bankPayment([$invoice('PF-N4') => 60.00, $invoice('PF-N5') => 40.00]);

        $bank['jistina 60 s úrokem 40'] = $this->itemPayment([($loan = $item('OZ-N1')) => 60.00]);
        $exec('UPDATE other_item_allocations SET interest_amount = 30, fee_amount = 10 WHERE other_item_id = ?', [$loan]);
        $resize($bank['jistina 60 s úrokem 40'], -100.00);
        $reversed = [$item('OZ-N2'), $item('OZ-N3'), $item('OZ-N4')];
        $bank['jedna ze dvou stornovaná'] = $this->itemPayment([$reversed[0] => 100.00, $reversed[1] => 100.00]);
        $bank['jediná stornovaná'] = $this->itemPayment([$reversed[2] => 100.00]);
        foreach ([0, 2] as $i) {
            $exec('UPDATE other_item_allocations SET reversed_on = ? WHERE other_item_id = ?', [self::DATE, $reversed[$i]]);
        }
        foreach (['položka EUR z pohybu CZK' => ['OZ-N5', 'CZK'], 'položka 4 z 10 EUR' => ['OZ-N6', 'EUR']] as $name => [$number, $currency]) {
            $bank[$name] = $this->itemPayment([($euro = $item($number)) => 4.00]);
            $exec("UPDATE other_items SET currency = 'EUR' WHERE id = ?", [$euro]);
            $resize($bank[$name], $currency === 'EUR' ? -10.00 : -100.00, $currency);
        }

        // Část úhrad v jiné měně: zbytek platby nejde určit.
        $bank['položky EUR a CZK'] = $this->itemPayment([($euro = $item('OZ-N9')) => 4.00, $item('OZ-N10') => 50.00]);
        $exec("UPDATE other_items SET currency = 'EUR' WHERE id = ?", [$euro]);
        $resize($bank['položky EUR a CZK'], -200.00);

        $pdo->exec('SET foreign_key_checks = 0');
        foreach (['vydaná 40 ze 100' => [40.00, 'CZK'], 'vydaná v EUR' => [4.00, 'EUR'], 'vydaná bez částky' => null] as $name => $paid) {
            $bank[$name] = $this->bankTransaction(100.00);
            $id = 984000000 + count($bank);
            $exec('UPDATE bank_transactions SET matched_invoice_id = ? WHERE id = ?', [$id, $bank[$name]]);
            if ($paid !== null) {
                $exec("INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source, bank_transaction_id) VALUES (?, ?, ?, ?, ?, 'bank', ?)",
                    [$this->supplierId, $id, self::DATE, ...$paid, $bank[$name]]);
            }
        }
        // Převod z jiného programu ukládá tutéž úhradu do obou tabulek, částka se počítá jednou.
        $exec('INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, amount) SELECT supplier_id, bank_transaction_id, invoice_id, 60 FROM invoice_payments WHERE bank_transaction_id = ?', [$bank['vydaná 40 ze 100']]);
        // Vratka vydaného dobropisu: částka je v měně dokladu, pohyb v korunách.
        $euroId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'EUR' LIMIT 1")->fetchColumn();
        self::assertGreaterThan(0, $euroId);
        $crownId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn();
        foreach (['dobropis 100 EUR z 2500 CZK' => $euroId, 'dobropis 100 z 2500 CZK' => $crownId] as $name => $currency) {
            $bank[$name] = $this->bankTransaction(-2500.00);
            // ID přidělí databáze: pevné vysoké by po rollbacku dál posouvalo číslování faktur ostatním testům.
            $exec("INSERT INTO invoices (supplier_id, client_id, varsymbol, invoice_type, issue_date, due_date, currency_id) VALUES (?, 1, ?, 'credit_note', ?, ?, ?)",
                [$this->supplierId, '99988' . $currency, self::DATE, self::DATE, $currency]);
            $id = (int) $pdo->lastInsertId();
            $exec('INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, amount) VALUES (?, ?, ?, 100)', [$this->supplierId, $bank[$name], $id]);
        }
        // Vrácená výplata na příchozím pohybu.
        $bank['vrácená mzda 100 z 300'] = $this->bankTransaction(-300.00);
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $bank['vrácená mzda 100 z 300']]);
        $this->reversePayrollPaymentMatch($pdo, (int) $pdo->query("SELECT id FROM payroll_payment_matches WHERE bank_transaction_id = {$bank['mzda celá']}")->fetchColumn(), $bank['vrácená mzda 100 z 300']);
        $pdo->exec('SET foreign_key_checks = 1');
        $bank['bez úhrady'] = $this->bankTransaction(-100.00);
        // Pohyb bez vlastní měny ji má z výpisu.
        $bank['položka 4 z 10, měna z výpisu'] = $this->itemPayment([($euro = $item('OZ-N13')) => 4.00]);
        $exec("UPDATE other_items SET currency = 'EUR' WHERE id = ?", [$euro]);
        $exec("UPDATE bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id SET bt.currency = NULL, bs.currency = 'EUR', bt.amount = -10 WHERE bt.id = ?", [$bank['položka 4 z 10, měna z výpisu']]);

        $cash = ['pokladna 40 ze 100' => $this->itemCash($item('OZ-N7'), 40.00), 'pokladna celá' => $this->itemCash($item('OZ-N8'), 100.00)];
        $exec('UPDATE cash_documents SET total_amount = 100 WHERE id = ?', [$cash['pokladna 40 ze 100']]);
        // Valutová pokladna: rozhoduje částka v měně dokladu, ne její korunový přepočet.
        foreach (['pokladna 4 ze 4 EUR' => ['OZ-N11', 4.00], 'pokladna 4 z 10 EUR' => ['OZ-N12', 10.00]] as $name => [$number, $foreign]) {
            $cash[$name] = $this->itemCash($euro = $item($number), 4.00);
            $exec("UPDATE other_items SET currency = 'EUR' WHERE id = ?", [$euro]);
            $exec("UPDATE cash_documents SET currency_code = 'EUR', amount_foreign = ?, total_amount = 100 WHERE id = ?", [$foreign, $cash[$name]]);
        }
        $cash['faktura celá z pokladny'] = $this->cashPayment($invoice('PF-N7'), 100.00);
        $cash['faktura 100 ze 150'] = $this->cashPayment($invoice('PF-N8'), 150.00);
        $cash['faktura část z pokladny'] = $this->cashPayment($invoice('PF-N9'), 40.00);
        // Hotovost se zaokrouhluje na koruny.
        $cash['faktura zaokrouhlená'] = $this->cashPayment($rounded = $invoice('PF-N10'), 100.00);
        $exec('UPDATE purchase_invoices SET total_with_vat = 99.60 WHERE id = ?', [$rounded]);
        $cash['faktura v EUR z korunové pokladny'] = $this->cashPayment($euro = $invoice('PF-N11'), 2500.00);
        $exec('UPDATE purchase_invoices SET currency_id = ? WHERE id = ?', [$euroId, $euro]);
        // Výplata z pokladny stornovaná týmž dokladem nemá žádnou platnou úhradu.
        $cash['mzda stornovaná'] = $this->cashPayment(null, 100.00);
        $exec("UPDATE cash_documents SET doc_type = 'in' WHERE id = ?", [$cash['mzda stornovaná']]);
        $pdo->exec('SET foreign_key_checks = 0');
        $match = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, null, 987000000, self::DATE, $cash['mzda stornovaná']);
        $exec("UPDATE cash_documents SET status = 'reversed' WHERE id = ?", [$cash['mzda stornovaná']]);
        $exec("INSERT INTO payroll_payment_matches (supplier_id, liability_id, cash_document_id, event_kind, source_match_id, amount_minor, idempotency_key_hash)
               SELECT supplier_id, liability_id, cash_document_id, 'reversed', id, -amount_minor, ? FROM payroll_payment_matches WHERE id = ?", [random_bytes(32), $match]);
        $pdo->exec('SET foreign_key_checks = 1');

        $files = Bootstrap::buildContainer()->get(JournalDocumentPaymentFiles::class);
        $found = static function (array $ids, array $payments): array {
            $out = [];
            foreach ($ids as $name => $id) {
                if (isset($payments[$id])) {
                    $out[$name] = [$payments[$id]['count'], $payments[$id]['partial']];
                }
            }
            return $out;
        };
        self::assertSame([
            'mzda 100 z 300' => [1, true], 'mzdy 200 z 300' => [2, true], 'faktura 100 ze 100,01' => [1, true], 'dvě faktury celé' => [2, false],
            'jedna ze dvou stornovaná' => [1, true], 'položka 4 z 10 EUR' => [1, true], 'položky EUR a CZK' => [2, false], 'vydaná 40 ze 100' => [1, true],
            'dobropis 100 z 2500 CZK' => [1, true], 'vrácená mzda 100 z 300' => [1, true], 'položka 4 z 10, měna z výpisu' => [1, true],
        ], $found($bank, $files->sharedPayments($this->supplierId, 'bank', array_values($bank))));
        self::assertSame(['pokladna 40 ze 100' => [1, true], 'pokladna 4 z 10 EUR' => [1, true], 'faktura 100 ze 150' => [1, true]], $found($cash, $files->sharedPayments($this->supplierId, 'cash', array_values($cash))));

        // Převzatý zápis platby: částku má jeho pohyb nebo pokladní doklad, ruční zápočet žádnou.
        $entries = [];
        foreach (['zápis pohybu 100 ze 300' => [-300.00, 'CZK'], 'zápis pohybu celý' => [-100.00, 'CZK'], 'zápis pohybu v EUR' => [-300.00, 'EUR']] as $name => [$amount, $currency]) {
            $tx = $this->bankTransaction($amount);
            $resize($tx, $amount, $currency);
            $entries[$name] = $this->paymentEntry('bank', $tx, 100.00);
        }
        $entries['zápis pokladny 100 ze 300'] = $this->paymentEntry('cash', $this->cashPayment(null, 300.00), 100.00);
        $entries['ruční zápočet'] = $this->posting->postDocument($this->supplierId, 'manual', null, self::lines([['321', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        foreach (array_values($entries) as $i => $entry) {
            $this->allocateEntry($item('OZ-J' . $i), $entry, 100.00);
        }
        self::assertSame(['zápis pohybu 100 ze 300' => [1, true], 'zápis pokladny 100 ze 300' => [1, true]],
            $found($entries, $files->sharedPayments($this->supplierId, 'journal', array_values($entries))));
    }

    /** Potvrzení neúplně spárované platby hlásí jen kontrolní seznam: soubory, stavy ani list Úhrady se nemění. */
    public function testPartiallyMatchedPaymentIsOnlyInTheChecklist(): void
    {
        $shared = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        $partial = 'Soubor k platbě, která není spárovaná celá (potvrzení může nést i jiné platby a údaje jiných osob, před předáním balíčku ho zkontrolujte)';
        $pdo = $this->db->pdo();
        $wages = [];
        foreach ([0, 1, 2, 3] as $i) {
            $wages[$i] = $this->bankTransaction(300.00);
            $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $wages[$i]]);
            $pdo->exec('SET foreign_key_checks = 0');
            $match = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $wages[$i], 985000000 + 10 * $i, self::DATE);
            $second = $i === 2 ? $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $wages[$i], 985000021, self::DATE) : null;
            $pdo->exec('SET foreign_key_checks = 1');
            foreach (array_filter([$match, $second]) as $id) {
                $entry = $this->posting->postDocument($this->supplierId, 'payroll_payment', $id, self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
            }
            // Druhá má jen vlastní přílohu, ostatní potvrzení u pohybu; čtvrtá tentýž dokument i u svého zápisu.
            if ($i === 1) {
                $this->journalAttachment($entry, 'paska.pdf', '%PDF-1.4 paska');
                continue;
            }
            $document = $this->dmsDocument("vyplata-{$i}.pdf", '%PDF-1.4 vyplata ' . $i, 'bank_transaction', $wages[$i]);
            if ($i === 3) {
                $pdo->prepare("INSERT INTO document_links (document_id, entity_type, entity_id, supplier_id) VALUES (?, 'journal_entry', ?, ?)")->execute([$document, $entry, $this->supplierId]);
            }
        }
        $invoice = $this->purchase('PF-C1', 'DOD-C1', 100.00);
        $this->postPurchase($invoice, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $tx = $this->bankPayment([$invoice => 100.00]);
        $this->dmsDocument('faktura-platba.pdf', '%PDF-1.4 platba', 'bank_transaction', $tx);
        $confirmation = $this->files[array_key_last($this->files)];

        $snapshot = function (bool $withPayments) use ($shared, $partial): array {
            [$entries, $sheet, $payments, $checklist] = $this->packed(self::QUERY, self::BANK, $withPayments);
            return [[$checklist[$shared][0], $checklist[$partial][0]], [$entries, array_slice($sheet->toArray(), 8), array_column(array_slice($payments->toArray(), 5), 14), array_column(array_slice($payments->toArray(), 5), 16)]];
        };
        $whole = [$snapshot(false), $snapshot(true)];
        self::assertSame([[2, 2], [2, 2]], array_column($whole, 0), 'Dvě výplaty z jednoho pohybu jsou společné, první a čtvrtá jsou spárované jen zčásti.');
        self::assertSame(['Syntetická úhrada'], array_values(array_filter($whole[1][1][2])));

        $pdo->prepare('UPDATE bank_transactions SET amount = -300 WHERE id = ?')->execute([$tx]);
        $after = [$snapshot(false), $snapshot(true)];
        self::assertSame([[2, 2], [2, 3]], array_column($after, 0), 'S volbou přibude faktura, ke které se potvrzení přiložilo.');
        self::assertSame(array_column($whole, 1), array_column($after, 1), 'Soubory, stavy, zprávy ani poznámky se nemění.');

        // Ztracené potvrzení v balíčku není, upozorňovat na jeho obsah není proč.
        self::assertTrue(unlink($confirmation));
        self::assertSame([2, 2], $snapshot(true)[0]);
    }

    /** Dvě části jedné výplaty z neúplně spárovaného pohybu: soubor je v balíčku dál jednou, jako soubor dvou řádků. */
    public function testTwoPartsOfOnePayrollPaymentShareTheFile(): void
    {
        $pdo = $this->db->pdo();
        $tx = $this->bankTransaction(300.00);
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        $pdo->exec('SET foreign_key_checks = 0');
        $matches = $this->insertSplitPayrollPaymentMatches($pdo, $this->supplierId, $tx, 986000000, self::DATE, [6000, 4000]);
        $pdo->exec('SET foreign_key_checks = 1');
        foreach ($matches as $match) {
            $this->posting->postDocument($this->supplierId, 'payroll_payment', $match, self::lines([['568', 'debit', 50.00], ['379', 'credit', 50.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        $this->dmsDocument('vyplata.pdf', '%PDF-1.4 vyplata', 'bank_transaction', $tx);
        [$entries, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        self::assertCount(2, $entries);
        self::assertSame('Originál přiložen — vyplata.pdf; soubor společný pro víc řádků soupisky (2)', $sheet->getCell('Q9')->getValue());
        self::assertStringStartsWith('Doloženo společným souborem', $sheet->getCell('Q10')->getValue());
        self::assertSame(2, $checklist['Soubor k platbě, která není spárovaná celá (potvrzení může nést i jiné platby a údaje jiných osob, před předáním balíčku ho zkontrolujte)'][0]);
    }

    /** Kopie potvrzení připojená k zápisu druhé výplaty je její vlastní příloha: zůstává u ní vedle společného souboru. */
    public function testOwnCopyOfTheSharedConfirmationStaysWithItsRow(): void
    {
        $pdo = $this->db->pdo();
        $tx = $this->bankTransaction(200.00);
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        $this->dmsDocument('hromadne.pdf', '%PDF-1.4 hromadne', 'bank_transaction', $tx);
        foreach ([0, 1] as $i) {
            $pdo->exec('SET foreign_key_checks = 0');
            $match = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, 980000000 + $i, self::DATE);
            $pdo->exec('SET foreign_key_checks = 1');
            $entry = $this->posting->postDocument($this->supplierId, 'payroll_payment', $match, self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        $this->journalAttachment($entry, 'kopie.pdf', '%PDF-1.4 hromadne');
        [$entries, , , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        self::assertSame(['hromadne.pdf', 'kopie.pdf', 'soupiska.xlsx'], array_map(basename(...), $entries));
        self::assertSame(2, $checklist['Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)'][0]);
    }

    /** Mzdy z pokladny: doklad se dvěma závazky je společný, s jedním ne; stornovaná druhá úhrada položky platbu nesdílí. */
    public function testSharedCashPayrollAndReversedItemPayment(): void
    {
        $group = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        $pdo = $this->db->pdo();
        foreach (['dve' => 2, 'jedna' => 1] as $name => $payouts) {
            $cash = $this->cashPayment(null, 200.00);
            $pdo->prepare("UPDATE cash_documents SET doc_type = 'in' WHERE id = ?")->execute([$cash]);
            $pdo->exec('SET foreign_key_checks = 0');
            for ($i = 0; $i < $payouts; $i++) {
                $this->insertPayrollPaymentMatch($pdo, $this->supplierId, null, 960000000 + 10 * $payouts + $i, self::DATE, $cash);
            }
            $pdo->exec('SET foreign_key_checks = 1');
            $this->posting->postDocument($this->supplierId, 'cash', $cash, self::lines([['568', 'debit', 200.00], ['211', 'credit', 200.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
            $this->dmsDocument($name . '.pdf', '%PDF-1.4 ' . $name, 'cash_document', $cash);
        }
        foreach ([false, true] as $withPayments) {
            self::assertSame(1, $this->packed(self::QUERY, self::BANK, $withPayments)[3][$group][0]);
        }
        self::assertSame(0, $this->packed(self::QUERY, ['cash' => 0] + self::BANK)[3][$group][0]);

        [$live, $reversed] = [$this->otherItem('OZ-V1', 50.00), $this->otherItem('OZ-V2', 50.00)];
        $this->dmsDocument('po-stornu.pdf', '%PDF-1.4 po stornu', 'bank_transaction', $this->itemPayment([$live => 50.00, $reversed => 50.00]));
        self::assertSame(3, $this->packed(self::QUERY, self::BANK)[3][$group][0]);
        $pdo->prepare('UPDATE other_item_allocations SET reversed_on = ? WHERE other_item_id = ?')->execute([self::DATE, $reversed]);
        self::assertSame(1, $this->packed(self::QUERY, self::BANK)[3][$group][0]);
    }

    /** Položky ze zůstatku zápisu hrazené jedním pohybem: upozornění je u řádku zápisu. */
    public function testSharedPaymentOfOriginItemsIsReportedOnTheEntryRow(): void
    {
        $entry = $this->manual([['518', 'debit', 100.00], ['379', 'credit', 100.00]]);
        $this->dmsDocument('obe.pdf', '%PDF-1.4 obe', 'bank_transaction',
            $this->itemPayment([$this->originItem('OP-a', 60.00, $entry) => 60.00, $this->originItem('OP-b', 40.00, $entry) => 40.00]));
        self::assertSame(1, $this->packed(self::QUERY, self::BANK)[3]['Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)'][0]);
    }

    /** Podklad položky vypovídá jen o ní: ani víc položek, které zápis kryjí dohromady, ho za doložený nevydává. */
    public function testItemsCoveringTheEntryTogetherDoNotProveIt(): void
    {
        $entry = $this->manual([['518', 'debit', 100.00], ['379', 'credit', 100.00]]);
        foreach (['a' => 60.00, 'b' => 40.00] as $name => $amount) {
            $this->dmsDocument("smlouva-{$name}.pdf", '%PDF-1.4 smlouva ' . $name, 'other_item', $this->originItem('OP-' . $name, $amount, $entry));
        }
        [$packed, $sheet] = $this->packed(self::QUERY, self::BANK, false);
        self::assertCount(3, $packed);
        self::assertStringStartsWith('Bez originálu v evidenci — ', (string) $sheet->getCell('Q9')->getValue());
    }

    /** Víc položek z jednoho zápisu: rozhoduje nejhorší stav, částky se nesčítají a list Úhrady má všechny úhrady. */
    public function testEntryWithMoreItemsShowsTheWorstState(): void
    {
        self::assertSame(['Neuhrazeno', 'Uhrazeno částečně', 'Přeplaceno', 'Uhrazeno', 'Stornováno'], JournalDocumentPaymentsService::ITEM_STATES);
        $internal = $this->internalDocument('ID-OP', 600.00);
        $items = [];
        foreach (['OP-A' => 100.00, 'OP-B' => 200.00, 'OP-C' => 300.00] as $number => $amount) {
            $items[$number] = $this->originItem($number, $amount, $internal['entry']);
        }
        // Jeden pohyb hradí dvě položky; smlouva první z nich je připojená i k pohybu.
        $tx = $this->itemPayment([$items['OP-A'] => 100.00, $items['OP-B'] => 200.00]);
        $this->dmsDocument('smlouva-a.pdf', '%PDF-1.4 smlouva a', 'other_item', $items['OP-A']);
        $this->dmsDocument('smlouva-a-platba.pdf', '%PDF-1.4 smlouva a', 'bank_transaction', $tx);
        $state = function (): array {
            [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
            return [$this->paymentCells($sheet, 'ID-OP'), $entries, $payments];
        };
        $text = static fn (string $state, string $number): string => 'Ostatní položky ze zápisu: 3, nejhorší stav: ' . $state . ' (položka ' . $number . '); platí pro položky, ne pro celý zápis';
        [$cells, $entries, $payments] = $state();
        self::assertSame([$text('Neuhrazeno', 'OP-C'), 'Chybí podklad'], $cells);
        self::assertSame([100.0, 200.0], [(float) $payments->getCell('E6')->getValue(), (float) $payments->getCell('E7')->getValue()]);
        self::assertCount(1, array_filter($entries, static fn (string $e): bool => str_contains($e, '/uhrady/')), 'U druhé položky soubor úhradu dokládá.');
        self::assertStringContainsString('soubor u úhrady je podklad samotné položky, úhradu nedokládá', json_encode($payments->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $cash = $this->itemCash($items['OP-C'], 100.00);
        self::assertSame([$text('Uhrazeno částečně', 'OP-C'), 'Chybí podklad'], $state()[0]);
        $this->db->pdo()->prepare('UPDATE other_item_allocations SET amount = 300 WHERE cash_document_id = ?')->execute([$cash]);
        [$cells, $entries] = $state();
        self::assertSame($text('Uhrazeno', 'OP-A'), $cells[0]);
        self::assertStringStartsWith('Souhrn z evidované úhrady', $cells[1]);
        self::assertCount(1, array_filter($entries, static fn (string $e): bool => str_ends_with($e, '/uhrady/pokladni-doklad.pdf')));

        // Týž pokladní doklad hradí i druhou položku zápisu: jeho PDF je ve složce jednou, u obou úhrad.
        $this->db->pdo()->prepare('INSERT INTO other_item_allocations (supplier_id, other_item_id, cash_document_id, amount, payment_on) VALUES (?, ?, ?, 1, ?)')->execute([$this->supplierId, $items['OP-B'], $cash, self::DATE]);
        [, $entries, $payments] = $state();
        self::assertCount(1, array_filter($entries, static fn (string $e): bool => str_contains($e, '/uhrady/pokladni-doklad')));
        self::assertSame(2, substr_count(json_encode($payments->toArray(), JSON_THROW_ON_ERROR), 'pokladni-doklad.pdf'));
    }

    /** Zápis, který je sám platbou (půjčka přijatá podle výpisu), úhradu ani podklady položky z něj založené nenese. */
    public function testItemCreatedFromPaymentEntryStaysOutOfItsRow(): void
    {
        $entry = $this->posting->postDocument($this->supplierId, 'bank', null, self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->dmsDocument('smlouva-pujcka.pdf', '%PDF-1.4 smlouva pujcka', 'other_item', $this->originItem('OP-P', 100.00, $entry));
        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['soupiska.xlsx'], $entries);
        self::assertSame('Bez originálu v evidenci', $sheet->getCell('Q9')->getValue());
    }

    /** Dva pohyby jednoho výpisu, každý s jednou výplatou: potvrzení společné není. */
    public function testPayrollPaymentsOfOneStatementAreNotShared(): void
    {
        $pdo = $this->db->pdo();
        [$first, $second] = [$this->bankTransaction(100.00), $this->bankTransaction(100.00)];
        $statement = (int) $pdo->query("SELECT statement_id FROM bank_transactions WHERE id = {$first}")->fetchColumn();
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = ?')->execute([$this->supplierId, $statement]);
        $pdo->prepare('UPDATE bank_transactions SET statement_id = ? WHERE id = ?')->execute([$statement, $second]);
        foreach ([$first, $second] as $i => $tx) {
            $pdo->exec('SET foreign_key_checks = 0');
            $match = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, 970000000 + $i, self::DATE);
            $pdo->exec('SET foreign_key_checks = 1');
            $this->posting->postDocument($this->supplierId, 'payroll_payment', $match, self::lines([['568', 'debit', 100.00], ['379', 'credit', 100.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
            $this->dmsDocument("vyplata-{$i}.pdf", '%PDF-1.4 vyplata ' . $i, 'bank_transaction', $tx);
        }
        [, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        self::assertSame(['Originál přiložen — vyplata-0.pdf', 'Originál přiložen — vyplata-1.pdf'], [$sheet->getCell('Q9')->getValue(), $sheet->getCell('Q10')->getValue()]);
        self::assertSame(0, $checklist['Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)'][0]);
    }

    /**
     * Hromadná výplata mezd: potvrzení společného pohybu je v ZIPu jednou, u prvního řádku balíčku, ostatní na něj
     * odkážou. Velikost při spuštění i při sestavení ho počítá jednou.
     */
    public function testBulkPayrollConfirmationIsPackedOnce(): void
    {
        $tx = $this->bankTransaction(300.00);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        $matches = [];
        $pdo->exec('SET foreign_key_checks = 0');
        for ($i = 0; $i < 3; $i++) {
            $matches[] = $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, 920000000 + $i, self::DATE);
        }
        $pdo->exec('SET foreign_key_checks = 1');
        $entries = array_map(fn (int $match): int => $this->posting->postDocument($this->supplierId, 'payroll_payment', $match,
            self::lines([['568', 'debit', 10.00], ['379', 'credit', 10.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]), $matches);
        $this->dmsDocument('hromadne.pdf', str_repeat('x', 3000), 'bank_transaction', $tx);

        $limit = 5000;
        $access = $this->access(self::BANK);
        self::assertSame(3000, $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $access, null, maxBytes: $limit)['bytes']);
        $jobId = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE, ['query' => self::QUERY, 'access' => $access, 'prepared_by' => 'Syntetická účetní'], $this->userId);
        $this->service->run($jobId, $limit);
        $job = $this->jobs->find($jobId, $this->supplierId);
        self::assertSame('completed', $job['status'], (string) ($job['last_error'] ?? ''));
        $this->files[] = (string) $this->service->resultFile((string) $job['result_path']);

        $shared = 'Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)';
        [$packed, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        $folder = rtrim((string) $sheet->getCell('P9')->getValue(), '/');
        self::assertSame([$folder . '/hromadne.pdf', 'soupiska.xlsx'], $packed);
        $statuses = array_map(static fn (int $r): string => (string) $sheet->getCell('Q' . $r)->getValue(), [9, 10, 11]);
        self::assertSame('Originál přiložen — hromadne.pdf; potvrzení společné pro víc výplat a odvodů (3)', $statuses[0]);
        foreach ([1, 2] as $n) {
            self::assertSame('Doloženo společným souborem — potvrzení společné pro víc výplat a odvodů (3) je ve složce ' . $folder, $statuses[$n]);
            self::assertSame($folder . '/', $sheet->getCell('P' . (9 + $n))->getValue());
        }
        self::assertSame([0, 3], [$checklist['Doklady bez originálu v evidenci'][0], $checklist[$shared][0]]);

        // Balíček jen s druhou výplatou: soubor má ona, počet výplat pohybu zůstává.
        $pdo->prepare('UPDATE journal_entries SET entry_date = ? WHERE id IN (?, ?)')->execute(['2099-07-01', $entries[0], $entries[2]]);
        [$packed, $sheet] = $this->packed(['date_from' => '2099-01-01', 'date_to' => '2099-06-30'] + self::QUERY, self::BANK, false);
        self::assertCount(2, $packed);
        self::assertStringEndsWith('potvrzení společné pro víc výplat a odvodů (3)', (string) $sheet->getCell('Q9')->getValue());
        $pdo->prepare('UPDATE journal_entries SET entry_date = ? WHERE id IN (?, ?)')->execute([self::DATE, $entries[0], $entries[2]]);

        // S menším právem nejde získat soubor, jeho název ani to, že je společný.
        foreach (['bank', 'documents'] as $right) {
            [$packed, $sheet, , $checklist, $text] = $this->packed(self::QUERY, [$right => 0] + self::BANK);
            self::assertSame(['soupiska.xlsx'], $packed, $right);
            self::assertSame('Originál nepřístupný (chybí oprávnění)', $sheet->getCell('Q10')->getValue(), $right);
            self::assertDoesNotMatchRegularExpression('/hromadne|společné pro víc výplat a odvodů \(\d/', $text, $right);
            self::assertSame(0, $checklist[$shared][0], $right);
        }
    }

    /** Soubor společného pohybu chybí v úložišti: ostatní řádky ho za doložený nevydávají. */
    public function testMissingSharedConfirmationIsNotReportedAsProof(): void
    {
        $tx = $this->bankTransaction(200.00);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        $pdo->exec('SET foreign_key_checks = 0');
        foreach ([930000000, 930000001] as $run) {
            $this->posting->postDocument($this->supplierId, 'payroll_payment', $this->insertPayrollPaymentMatch($pdo, $this->supplierId, $tx, $run, self::DATE),
                self::lines([['568', 'debit', 10.00], ['379', 'credit', 10.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        }
        $pdo->exec('SET foreign_key_checks = 1');
        $document = $this->dmsDocument('ztracene.pdf', '%PDF-1.4 ztracene', 'bank_transaction', $tx);
        $pdo->prepare("UPDATE documents SET filename = 'neexistuje.pdf', sha256 = ? WHERE id = ?")->execute([hash('sha256', 'neexistuje'), $document]);
        [$packed, $sheet] = $this->packed(self::QUERY, self::BANK, false);
        self::assertSame(['soupiska.xlsx'], $packed);
        foreach (['Q9', 'Q10'] as $cell) {
            self::assertSame('Soubor originálu chybí v úložišti', $sheet->getCell($cell)->getValue());
        }

        // Druhý řádek má vlastní přílohu: na společný soubor, který v balíčku není, neodkazuje.
        $second = (int) $pdo->query("SELECT MAX(id) FROM journal_entries WHERE supplier_id = {$this->supplierId}")->fetchColumn();
        $this->journalAttachment($second, 'vlastni.pdf', '%PDF-1.4 vlastni');
        [, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        self::assertSame('Originál přiložen — vlastni.pdf; část souborů chybí v úložišti', $sheet->getCell('Q10')->getValue());
        self::assertSame(0, $checklist['Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)'][0]);

        // Opačně: společný soubor v balíčku je a ztratily se přílohy druhého řádku.
        $this->dmsDocument('potvrzeni.pdf', '%PDF-1.4 potvrzeni', 'bank_transaction', $tx);
        $pdo->prepare('DELETE FROM document_links WHERE document_id = ?')->execute([$document]);
        $this->journalAttachment($second, 'ztracena.pdf', '%PDF-1.4 ztracena priloha');
        unlink((string) end($this->files));
        [, $sheet, , $checklist] = $this->packed(self::QUERY, self::BANK, false);
        $folder = rtrim((string) $sheet->getCell('P9')->getValue(), '/');
        $tail = 'potvrzení společné pro víc výplat a odvodů (2) je ve složce ' . $folder . '; část souborů chybí v úložišti';
        self::assertSame('Originál přiložen — vlastni.pdf; ' . $tail, $sheet->getCell('Q10')->getValue());
        self::assertSame(1, $checklist['Soubor podkladu chybí v úložišti (evidence ho uvádí, na disku není)'][0]);
        $pdo->prepare("DELETE FROM journal_entry_attachments WHERE entry_id = ? AND original_name = 'vlastni.pdf'")->execute([$second]);
        self::assertSame('Doloženo společným souborem — ' . $tail, $this->packed(self::QUERY, self::BANK, false)[1]->getCell('Q10')->getValue());
    }

    /** Vyúčtování GoPay nese víc pohybů jako výpis: nepřiloží se ze zápisu, Dokumentů, od pohybu ani k úhradě položky. */
    public function testGoPayClearingPdfIsNotAddedToPayments(): void
    {
        $pdf = '%PDF-1.4 vyuctovani gopay';
        $tx = $this->bankTransaction(-10.00);
        $clearing = $this->goPayClearing($tx, $pdf);
        $fee = $this->posting->postDocument($this->supplierId, 'gopay', $this->goPayMovement($clearing, 'clearing_fee'),
            self::lines([['568', 'debit', 10.00], ['379', 'credit', 10.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->journalAttachment($fee, 'vyuctovani-priloha.pdf', $pdf);
        $this->dmsDocument('vyuctovani-dokument.pdf', $pdf, 'journal_entry', $fee);
        $this->journalAttachment($fee, 'vyuctovani.xml', 'xml' . $tx);
        $this->journalAttachment($fee, 'faktura-poplatek.pdf', '%PDF-1.4 poplatek');
        $this->posting->postDocument($this->supplierId, 'gopay', $this->goPayMovement($clearing, 'payout'),
            self::lines([['568', 'debit', 10.00], ['379', 'credit', 10.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->dmsDocument('vyuctovani-pohyb.pdf', $pdf, 'bank_transaction', $tx);
        $this->dmsDocument('vyuctovani-uhrada.pdf', $pdf, 'bank_transaction', $this->itemPayment([$this->otherItem('OZ-GP', 10.00) => 10.00]));
        [$entries, , , $checklist, $text] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['faktura-poplatek.pdf'], array_values(array_map(basename(...), array_diff($entries, ['soupiska.xlsx']))));
        self::assertStringNotContainsString('vyuctovani', $text);
        self::assertSame(0, $checklist['Bankovní pohyby: výpis z banky se nepřikládá (obsahuje i jiné pohyby), doložte potvrzením o platbě'][0], 'Řádek GoPay má vlastní důvod.');
        self::assertSame(2, $checklist['Pohyby GoPay: vyúčtování se nepřikládá (obsahuje i jiné pohyby), doložte jiným dokladem k platbě nebo poplatku'][0]);
    }

    /** Výpis jen v Dokumentech u zápisu platby kartou: bez práva k Dokumentům zůstane důvod, název ne. */
    public function testStatementReasonStaysWithoutTheDocumentsRight(): void
    {
        $tx = $this->bankTransaction(-10.00);
        $this->db->pdo()->prepare('UPDATE bank_statements SET pdf_hash = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')
            ->execute([hash('sha256', '%PDF-1.4 vypis karty'), $tx]);
        $entry = $this->posting->postDocument($this->supplierId, 'card_settlement', $tx, self::lines([['568', 'debit', 10.00], ['379', 'credit', 10.00]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
        $this->dmsDocument('tajny-vypis.pdf', '%PDF-1.4 vypis karty', 'journal_entry', $entry);
        foreach ([0, 1] as $documents) {
            [$entries, , , $checklist, $text] = $this->packed(self::QUERY, ['documents' => $documents] + self::BANK, false);
            self::assertSame(['soupiska.xlsx'], $entries);
            self::assertSame(1, $checklist['Bankovní pohyby: výpis z banky se nepřikládá (obsahuje i jiné pohyby), doložte potvrzením o platbě'][0]);
            self::assertStringNotContainsString('tajny-vypis', $text);
        }
    }

    public function testUnreadableFileHashMatchesNothing(): void
    {
        $attachment = ['sha256' => 'a', 'document' => null];
        self::assertFalse(JournalDocumentPaymentFiles::sameAs($attachment, [], ['' => true]), 'Nečitelný originál nevyřadí jiné přílohy.');
        self::assertFalse(JournalDocumentPaymentFiles::sameAs(['sha256' => '', 'document' => 7], [7 => ''], ['' => true]));
        self::assertTrue(JournalDocumentPaymentFiles::sameAs($attachment, [], ['a' => true]));
        self::assertTrue(JournalDocumentPaymentFiles::sameAs(['sha256' => 'b', 'document' => 7], [7 => 'a'], ['a' => true]), 'Podpis originálu.');
    }

    /** Počet dotazů neroste s počtem řádků, které jsou samy platbou. */
    public function testPaymentRowsQueryCountIsConstant(): void
    {
        $add = function (): void {
            $tx = $this->bankTransaction(-10.00);
            $entry = $this->posting->postDocument($this->supplierId, 'bank', $tx, self::lines([['568', 'debit', 10.00], ['221', 'credit', 10.00]]),
                ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
            $this->journalAttachment($entry, "p{$tx}.pdf", '%PDF-1.4 ' . $tx);
            $this->dmsDocument("d{$tx}.pdf", '%PDF-1.4 d' . $tx, 'bank_transaction', $tx);
        };
        $count = function (int $rows): int {
            $selects = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
            $before = $selects();
            $prepared = $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $this->access(self::BANK), null);
            $queries = $selects() - $before;
            self::assertCount($rows, $prepared['items']);
            self::assertCount(2, $prepared['items'][$rows - 1]['files']);
            return $queries;
        };
        $add();
        $count(1);
        $one = $count(1);
        self::assertGreaterThan(3, $one);
        self::assertLessThanOrEqual(40, $one);
        for ($i = 0; $i < 11; $i++) {
            $add();
        }
        self::assertSame($one, $count(12));
    }

    /** Totéž s volbou dokladů o úhradě: faktura, položka z banky, pokladny i zápočtu, řádek pohybu a pokladního dokladu. */
    public function testPackageWithPaymentFilesQueryCountIsConstant(): void
    {
        $n = 0;
        $add = function () use (&$n): void {
            $n++;
            $invoice = $this->purchase('PF-C' . $n, 'DOD-C' . $n, 50.00);
            $this->postPurchase($invoice, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
            $item = $this->otherItem('OZ-C' . $n, 60.00);
            $cash = $this->itemCash($item, 20.00);
            $this->allocateEntry($item, $this->manual([['379', 'debit', 20.00], ['221', 'credit', 20.00]]), 20.00);
            foreach ([['bank', $this->bankPayment([$invoice => 50.00])], ['bank', $this->itemPayment([$item => 20.00])], ['cash', $cash]] as [$source, $id]) {
                $this->posting->postDocument($this->supplierId, $source, $id, self::lines([['568', 'debit', 10.00], ['221', 'credit', 10.00]]), ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
                $this->dmsDocument("c{$source}{$id}.pdf", "%PDF-1.4 {$source}{$id}", $source === 'cash' ? 'cash_document' : 'bank_transaction', $id);
            }
        };
        $count = function (int $rows): int {
            $selects = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
            $before = $selects();
            $prepared = $this->service->prepare($this->supplierId, $this->userId, self::QUERY, $this->access(self::BANK), null, withPayments: true);
            $queries = $selects() - $before;
            self::assertCount($rows, $prepared['items']);
            return $queries;
        };
        $add();
        $count(5);
        $one = $count(5);
        self::assertLessThanOrEqual(90, $one);
        for ($i = 0; $i < 7; $i++) {
            $add();
        }
        self::assertSame($one, $count(40));
    }

    /** Nový druh zápisu se musí zařadit: bankovní platba, pokladna, nebo není platba. */
    public function testEveryJournalSourceIsClassifiedForPaymentFiles(): void
    {
        self::assertEqualsCanonicalizing(JournalSourceLabel::known(), array_keys(JournalDocumentPaymentFiles::SOURCE_RIGHTS));
        foreach (BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES as $type) {
            self::assertSame('bank', JournalDocumentPaymentFiles::rightForSource($type), $type);
        }
    }

    /** DDKP i konečná faktura mají soubory úhrad zálohy; ze dvou záloh s jedním souborem je doklad jen k části. */
    public function testAdvancePaymentFilesOfTaxDocumentAndTwoAdvances(): void
    {
        $pdo = $this->db->pdo();
        $advances = [];
        foreach ([1, 2] as $i) {
            $advances[$i] = $this->purchase('PZ-D' . $i, 'ZAL-D' . $i, 100.00);
            $pdo->prepare("UPDATE purchase_invoices SET document_kind = 'advance' WHERE id = ?")->execute([$advances[$i]]);
            $tx[$i] = $this->bankPayment([$advances[$i] => 100.00]);
        }
        $this->dmsDocument('zaloha-1.pdf', '%PDF-1.4 zaloha 1', 'bank_transaction', $tx[1]);
        $tax = $this->purchase('PF-DDKP', 'DDKP-1', 100.00);
        $pdo->prepare("UPDATE purchase_invoices SET document_kind = 'tax_document', parent_purchase_invoice_id = ? WHERE id = ?")->execute([$advances[1], $tax]);
        $this->postPurchase($tax, [['518', 'debit', 100.00], ['314', 'credit', 100.00]]);
        $final = $this->purchase('PF-2Z', 'DOD-2Z', 200.00);
        $this->postPurchase($final, [['518', 'debit', 200.00], ['314', 'credit', 200.00]]);
        $pdo->prepare('UPDATE purchase_invoices SET advance_paid_amount = 200 WHERE id = ?')->execute([$final]);
        foreach ($advances as $advance) {
            $pdo->prepare("INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, amount_foreign, source) VALUES (?, ?, ?, 100, 100, 'document')")
                ->execute([$this->supplierId, $final, $advance]);
        }

        [$entries, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-DDKP/uhrady/zaloha-1.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame(['Přiložený doklad', 'Souhrn z evidované úhrady; doklad přiložen jen k části úhrad'], [$sheet->getCell('S9')->getValue(), $sheet->getCell('S10')->getValue()]);
        $this->dmsDocument('zaloha-2.pdf', '%PDF-1.4 zaloha 2', 'bank_transaction', $tx[2]);
        [, $sheet] = $this->packed(self::QUERY, self::BANK);
        self::assertSame('Přiložený doklad', $sheet->getCell('S10')->getValue());
    }

    /** Zápočet dobropisu soubor nemá; dokument připojený i k faktuře bez PDF je její originál; název podsložky je obsazený. */
    public function testPaymentFilesOfCreditNoteSharedOriginalAndReservedName(): void
    {
        $doc = $this->purchase('PF-N1', 'DOD-N1', 100.00);
        $this->postPurchase($doc, [['518', 'debit', 100.00], ['321', 'credit', 100.00]]);
        $note = $this->purchase('DB-N1', 'DOB-N1', -20.00);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note' WHERE id = ?")->execute([$note]);
        $this->db->pdo()->prepare("INSERT INTO credit_note_offsets (supplier_id, doc_type, invoice_id, credit_note_id, amount, offset_on) VALUES (?, 'purchase_invoice', ?, ?, 20, ?)")
            ->execute([$this->supplierId, $doc, $note, self::DATE]);
        $this->dmsDocument('potvrzeni.pdf', '%PDF-1.4 potvrzeni', 'bank_transaction', $this->bankPayment([$doc => 80.00]));
        $this->dmsDocument('uhrady', 'bez pripony', 'purchase_invoice', $doc);
        $other = $this->purchase('PF-N2', 'DOD-N2', 50.00);
        $this->postPurchase($other, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
        $third = $this->purchase('PF-N3', 'DOD-N3', 50.00);
        $this->postPurchase($third, [['518', 'debit', 50.00], ['321', 'credit', 50.00]]);
        $shared = $this->dmsDocument('spolecny.pdf', '%PDF-1.4 spolecny', 'bank_transaction', $this->bankPayment([$other => 50.00, $third => 50.00]));
        $this->db->pdo()->prepare("INSERT INTO document_links (document_id, entity_type, entity_id, supplier_id) VALUES (?, 'purchase_invoice', ?, ?)")->execute([$shared, $other, $this->supplierId]);

        [$entries, $sheet, $payments] = $this->packed(self::QUERY, self::BANK);
        self::assertSame(['0001-PF-N1/uhrady-2', '0001-PF-N1/uhrady/potvrzeni.pdf', '0002-PF-N2/spolecny.pdf', 'soupiska.xlsx'], $entries);
        self::assertSame(['Souhrn z evidované úhrady; doklad přiložen jen k části úhrad', 'Souhrn z evidované úhrady', 'Souhrn z evidované úhrady'],
            array_map(static fn (int $r): ?string => $sheet->getCell('S' . $r)->getValue(), [9, 10, 11]));
        self::assertStringContainsString('originál přijaté faktury', (string) $payments->getCell('Q9')->getValue());
    }

    /** Počet dotazů na soubory úhrad neroste s počtem dokladů. */
    public function testPaymentFilesQueryCountIsConstant(): void
    {
        $rows = [];
        for ($i = 1; $i <= 12; $i++) {
            $doc = $this->purchase('PF-Q' . $i, 'DOD-Q' . $i, 20.00);
            $tx = $this->bankPayment([$doc => 10.00]);
            $this->dmsDocument("q{$i}.pdf", '%PDF-1.4 q' . $i, 'bank_transaction', $tx);
            $this->journalAttachment($this->paymentEntry('bank', $tx, 10.00), "p{$i}.pdf", '%PDF-1.4 p' . $i);
            $rows[] = [['document_kind' => 'purchase_invoice', 'document_id' => $doc, 'source' => ['channel' => 'bank', 'id' => $tx]],
                ['document_kind' => 'purchase_invoice', 'document_id' => $doc, 'source' => ['channel' => 'cash', 'id' => $this->cashPayment($doc, 10.00)]]];
        }
        $service = Bootstrap::buildContainer()->get(JournalDocumentPaymentFiles::class);
        $access = $this->access(self::BANK);
        $selects = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
        $count = function (array $rows) use ($service, $access, $selects): int {
            $before = $selects();
            $files = $service->forRows($this->supplierId, $this->userId, array_merge(...$rows), $access, true);
            $queries = $selects() - $before;
            self::assertCount(2 * count($rows), $files);
            self::assertSame(2 * count($rows), array_sum(array_map(static fn (array $f): int => count($f['files']), $files)));
            return $queries;
        };
        $one = $count([$rows[0]]);
        self::assertGreaterThan(3, $one);
        self::assertSame($one, $count($rows));
    }

    /** Totéž u ostatních položek; podklady položek a pohyby výplat i z druhé dávky. */
    public function testOtherItemPaymentFilesAreReadInBatches(): void
    {
        $rows = [];
        for ($i = 1; $i <= 12; $i++) {
            $item = $this->otherItem('OZ-Q' . $i, 20.00);
            $tx = $this->itemPayment([$item => 10.00]);
            $this->dmsDocument("oq{$i}.pdf", '%PDF-1.4 oq' . $i, 'bank_transaction', $tx);
            $this->dmsDocument("os{$i}.pdf", '%PDF-1.4 os' . $i, 'other_item', $item);
            $this->dmsDocument("ou{$i}.pdf", '%PDF-1.4 os' . $i, 'bank_transaction', $tx);
            $rows[] = ['document_kind' => 'other_item', 'document_id' => $item, 'source' => ['channel' => 'bank', 'id' => $tx]];
        }
        $service = Bootstrap::buildContainer()->get(JournalDocumentPaymentFiles::class);
        $selects = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
        $count = function (array $rows) use ($service, $selects): int {
            $before = $selects();
            $files = $service->forRows($this->supplierId, $this->userId, $rows, $this->access(self::BANK), true);
            $queries = $selects() - $before;
            foreach ($rows as $row) {
                $file = $files[JournalDocumentPaymentFiles::rowKey($row)];
                self::assertCount($row['document_id'] < 900000000 ? 1 : 0, $file['files']);
                self::assertSame($row['document_id'] < 900000000, $file['own']);
            }
            return $queries;
        };
        $one = $count([$rows[0]]);
        self::assertGreaterThan(3, $one);
        self::assertSame($one, $count($rows));
        $missing = array_map(static fn (int $i): array => ['document_kind' => 'other_item', 'document_id' => 900000000 + $i, 'source' => ['channel' => 'cash', 'id' => 900000000 + $i]], range(1, 500));
        $count([...$missing, $rows[0]]);

        $payout = $this->goPayMovement($this->goPayClearing($tx = $this->bankTransaction(-10.00), '%PDF-1.4 davka'), 'payout');
        self::assertSame([$payout => $tx], $service->movements($this->supplierId, ['gopay' => [...range(900000001, 900000500), $payout]])['gopay']);
    }

    /**
     * Balíček s doklady o úhradě.
     *
     * @param array<string,int> $rights
     * @param array<string,string>|null $contents obsah souborů PDF v balíčku
     * @return array{0:list<string>, 1:\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet, 2:\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet, 3:array<string,array{0:int,1:string}>, 4:string}
     *         soubory (seřazené), soupiska, list Úhrady, kontrolní seznam a text celého sešitu
     */
    private function packed(array $query, array $rights, bool $withPayments = true, ?array &$contents = null): array
    {
        [$zip, $entries] = $this->runPackage($query, $this->access($rights), $withPayments);
        $contents = [];
        foreach ($entries as $entry) {
            $contents[$entry] = (string) $zip->getFromName($entry);
        }
        $zip->close();
        sort($entries);
        $sheet = $this->sheet($contents['soupiska.xlsx']);
        $book = $sheet->getParent();
        $text = json_encode([$entries, array_map(static fn ($ws): array => [$ws->toArray(),
            array_map(static fn ($link): string => $link->getUrl(), $ws->getHyperlinkCollection())], $book->getAllSheets())], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return [$entries, $sheet, $book->getSheetByName('Úhrady') ?? self::fail('Chybí list Úhrady.'), $this->checklist($contents['soupiska.xlsx']), $text];
    }

    /** Sloučené PDF: titulní strana, u každého dokladu účetní doklad, originál a úhrada; společný soubor jen jednou. */
    public function testMergedPdfFollowsTheFilesOfThePackage(): void
    {
        [$first, $second] = $this->twoPaidPurchases();
        $this->dmsDocument('tabulka.xlsx', 'synteticka tabulka', 'purchase_invoice', $first);

        [$job, $contents] = $this->mergedPackage(self::BANK, ['access' => $this->access(self::BANK, true)]);
        self::assertSame('completed', $job['status'], (string) $job['last_error']);
        self::assertSame(['0001-PF-M1/puvodni-1.pdf', '0002-PF-M2/puvodni-2.pdf'], array_values(preg_grep('/puvodni/', array_keys($contents))));
        self::assertSame(SyntheticPdf::build(['ORIGINAL JEDNA', 'ORIGINAL JEDNA B']), $contents['0001-PF-M1/puvodni-1.pdf'], 'Originál zůstává beze změny.');
        self::assertSame(['0001-PF-M1/uhrady/spolecne.pdf'], array_values(preg_grep('/spolecne/', array_keys($contents))), 'Společné potvrzení je v ZIPu jednou.');

        $pages = $this->pages($contents['podklady.pdf']);
        $text = implode(' ', $pages);
        $at = function (string $needle) use ($pages): int {
            foreach ($pages as $n => $page) {
                if (str_contains($page, $needle)) {
                    return $n;
                }
            }
            self::fail('V PDF chybí: ' . $needle);
        };
        self::assertStringContainsString('Podklady k vyúčtování', $pages[0]);
        self::assertStringContainsString('Syntetická účetní', $pages[0]);
        self::assertStringContainsString('Doklady bez originálu v evidenci', $pages[0]);
        self::assertLessThan($at('ORIGINAL JEDNA B'), $at('ORIGINAL JEDNA'));
        self::assertLessThan($at('SPOLECNE POTVRZENI'), $at('ORIGINAL JEDNA B'));
        self::assertLessThan($at('ORIGINAL DVA'), $at('SPOLECNE POTVRZENI'));
        self::assertSame([1, 3], [$at('Protistrana'), $at('ORIGINAL JEDNA')], 'Mezi oddělovací stranou a originálem je účetní doklad.');
        self::assertSame(1, substr_count($text, 'SPOLECNE POTVRZENI'));
        self::assertStringContainsString('0001-PF-M1/uhrady/spolecne.pdf – soubor společný pro víc dokladů, je jen tam', str_replace('/ ', '/', $text));
        self::assertStringContainsString('tabulka.xlsx', $text);
        $checks = $this->checklist($contents['soupiska.xlsx']);
        self::assertSame([1, '0001-PF-M1/tabulka.xlsx'], $checks['Soubory, které nejsou ve sloučeném PDF (jsou jen ve složkách balíčku, důvod uvádí PDF)']);
        self::assertSame(count($contents) - 1, (int) $job['created_count'], 'Počet souborů bez soupisky.');

        // Bez volby je balíček stejný jako dřív.
        [, $plain] = $this->mergedPackage(self::BANK, ['merged_pdf' => false, 'access' => $this->access(self::BANK, true)]);
        self::assertSame(array_values(array_diff(array_keys($contents), ['podklady.pdf'])), array_keys($plain));
        self::assertArrayNotHasKey('Soubory, které nejsou ve sloučeném PDF (jsou jen ve složkách balíčku, důvod uvádí PDF)', $this->checklist($plain['soupiska.xlsx']));
    }

    /** Co v ZIPu kvůli právům není, není ani v PDF, včetně názvu. */
    public function testMergedPdfRespectsRights(): void
    {
        [$first] = $this->twoPaidPurchases();
        $this->dmsDocument('tajna-priloha.pdf', SyntheticPdf::build(['TAJNA PRILOHA']), 'purchase_invoice', $first);
        [, $contents] = $this->mergedPackage(['documents' => 0, 'bank' => 0] + self::BANK);
        $text = implode(' ', $this->pages($contents['podklady.pdf']));
        self::assertStringContainsString('ORIGINAL JEDNA', $text);
        self::assertDoesNotMatchRegularExpression('/TAJNA|tajna|SPOLECNE|spolecne/', $text . implode(' ', array_keys($contents)));

        [, $contents] = $this->mergedPackage(['accounting' => 1]);
        self::assertSame(['podklady.pdf', 'soupiska.xlsx'], array_keys($contents));
        $text = implode(' ', $this->pages($contents['podklady.pdf']));
        self::assertDoesNotMatchRegularExpression('/ORIGINAL|puvodni|TAJNA|tajna|SPOLECNE|spolecne/', $text);
        self::assertStringContainsString('chybí oprávnění', $text);
    }

    /** PDF, které se nevejde do limitu nebo se nepovede, balíček neshodí a důvod je v úloze i v kontrolním seznamu. */
    public function testPackageSurvivesWithoutMergedPdf(): void
    {
        [$first] = $this->twoPaidPurchases();
        // Samotné PDF by se do limitu vešlo, vedle originálů už ne.
        $this->dmsDocument('tabulka.xlsx', random_bytes(500_000), 'purchase_invoice', $first);
        [, $contents] = $this->mergedPackage(self::BANK, ['merged_pdf' => false]);
        $bytes = array_sum(array_map(strlen(...), array_diff_key($contents, ['soupiska.xlsx' => true])));

        [$job, $contents, $jobId] = $this->mergedPackage(self::BANK, [], $bytes + 100);
        $reason = 'Sloučené PDF se nevytvořilo: balíček by s ním překročil povolenou velikost.';
        self::assertSame(['completed_with_warnings', 0, ['merged_pdf_error' => $reason]], [$job['status'], (int) $job['failed_count'], $job['report']]);
        self::assertArrayNotHasKey('podklady.pdf', $contents);
        self::assertArrayHasKey('0002-PF-M2/puvodni-2.pdf', $contents);
        self::assertArrayHasKey($reason . ' Soubory dokladů v balíčku jsou.', $this->checklist($contents['soupiska.xlsx']));
        self::assertSame([true, false, $reason], array_map(fn (string $k): mixed => $this->json($this->call('GET', $jobId, rights: self::BANK))[$k], ['merged_pdf', 'merging_pdf', 'merged_pdf_error']));
        self::assertSame([], $this->temporaryFiles());
        foreach ([$reason, 'Sloučené PDF se nepodařilo vytvořit.', 'Sloučené PDF se nevytvořilo: na serveru není dost místa na disku.',
            'Sloučené PDF se nevytvořilo: server nemá pro úlohu dost volné paměti.'] as $message) {
            $this->assertTranslated($message);
        }

        // Málo místa: hotové PDF ustoupí ještě před uložením ZIPu, který to místo potřebuje.
        $calls = 0;
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $container->set(JournalDocumentPackagePdf::class, new JournalDocumentPackagePdf($container->get(DocumentMergeService::class), static function () use (&$calls): float { return ++$calls === 1 ? 1e12 : 600_000.0; }));
        $jobId = $this->mergedJob(self::BANK);
        $left = null;
        $container->get(JournalDocumentPackageService::class)->run($jobId, onStep: function (string $at) use (&$left): void {
            $left = $at === 'merged' ? $this->temporaryFiles() : $left;
        });
        $job = $this->jobs->find($jobId, $this->supplierId);
        $this->files[] = (string) $this->service->resultFile((string) $job['result_path']);
        self::assertSame(['completed_with_warnings', ['merged_pdf_error' => 'Sloučené PDF se nevytvořilo: na serveru není dost místa na disku.'], []], [$job['status'], $job['report'], $left]);

        self::assertSame(2, $calls);

        // Jiná chyba až po složení dílů.
        $calls = 0;
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $container->set(JournalDocumentPackagePdf::class, new JournalDocumentPackagePdf($container->get(DocumentMergeService::class), static function () use (&$calls): float { return ++$calls === 1 ? 1e12 : throw new \Error('synteticka chyba'); }));
        $jobId = $this->mergedJob(self::BANK);
        $container->get(JournalDocumentPackageService::class)->run($jobId);
        $job = $this->jobs->find($jobId, $this->supplierId);
        $this->files[] = (string) $this->service->resultFile((string) $job['result_path']);
        self::assertSame(['completed_with_warnings', ['merged_pdf_error' => 'Sloučené PDF se nepodařilo vytvořit.'], []], [$job['status'], $job['report'], $this->temporaryFiles()]);
    }

    /** Společný soubor, který vložit nejde: žádný doklad netvrdí, že v PDF je. Otisk v evidenci o obsahu nerozhoduje. */
    public function testRepeatedFileInMergedPdfTellsTheTruth(): void
    {
        [$first, $second] = $this->twoPaidPurchases();
        $this->dmsDocument('spolecna.xlsx', 'synteticka tabulka', 'bank_transaction', $this->bankPayment([$first => 1.00, $second => 1.00]));
        // Originál převedený z přílohy má v evidenci otisk přílohy, tady shodný s prvním dokladem.
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET pdf_hash = (SELECT h FROM (SELECT pdf_hash h FROM purchase_invoices WHERE id = ?) x) WHERE id = ?')->execute([$first, $second]);
        [, $contents] = $this->mergedPackage(self::BANK);
        $text = str_replace('/ ', '/', implode(' ', $this->pages($contents['podklady.pdf'])));
        self::assertStringContainsString('ORIGINAL DVA', $text);
        self::assertStringNotContainsString('stejný soubor jako 0001-PF-M1/uhrady/spolecna.xlsx', $text);
        self::assertSame(2, substr_count($text, '0001-PF-M1/uhrady/spolecna.xlsx – nevloženo'), 'U prvního i u druhého dokladu.');
        self::assertSame([1, '0001-PF-M1/uhrady/spolecna.xlsx'],
            $this->checklist($contents['soupiska.xlsx'])['Soubory, které nejsou ve sloučeném PDF (jsou jen ve složkách balíčku, důvod uvádí PDF)']);
    }

    /** Zrušení zabere i uprostřed skládání, úloha se do té doby hlásí a po zrušení nezůstane žádný soubor. */
    public function testMergedPdfCanBeCancelledAndKeepsTheJobAlive(): void
    {
        $this->twoPaidPurchases();
        $pdo = $this->db->pdo();
        foreach (['packed' => ['packed'], 'merging' => ['packed', 'merging'], 'merged' => ['packed', 'merging', 'merged']] as $moment => $reached) {
            $jobId = $this->mergedJob(self::BANK);
            $steps = [];
            $this->service->run($jobId, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($pdo, $jobId, $moment, &$steps): void {
                $steps[] = $at;
                if ($at === $moment) {
                    $pdo->prepare('UPDATE import_jobs SET cancel_requested = 1 WHERE id = ?')->execute([$jobId]);
                }
            }, 0);
            self::assertSame('cancelled', $this->jobs->find($jobId, $this->supplierId)['status'], $moment);
            self::assertSame($reached, $steps, 'Zrušení přeruší už samotné skládání.');
            self::assertSame([], glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/' . $jobId . '-*') ?: []);
            self::assertSame([], $this->temporaryFiles());
        }

        // Zrušení, které přijde až uprostřed skládání.
        $calls = 0;
        $list = ['documents' => [['kind_label' => 'Faktura', 'amount' => 1.0]], 'package' => ['rows' => [[]], 'checklist' => []]];
        $items = [['index' => 1, 'folder' => '0001-X', 'our_no' => 'X', 'status' => '', 'shared_in' => []]];
        $source = tempnam(sys_get_temp_dir(), 'vstup');
        file_put_contents($source, SyntheticPdf::build(['A', 'B', 'C']));
        $this->files[] = $source;
        $directory = $this->service->storageBaseDir() . '/sup-' . $this->supplierId;
        try {
            Bootstrap::buildContainer()->get(JournalDocumentPackagePdf::class)->build($list, $items,
                [[['path' => $source, 'entry' => '0001-X/a.pdf']]], $directory, 0, 1 << 30, static function () use (&$calls): bool { return ++$calls < 4; });
            self::fail('Skládání se mělo zrušit.');
        } catch (DocumentMergeException $e) {
            self::assertSame('cancelled', $e->reason);
        }
        self::assertSame([], $this->temporaryFiles());

        // Tep při skládání: jinak by čištění po delší době prohlásilo úlohu za mrtvou.
        $jobId = $this->mergedJob(self::BANK);
        $beats = [];
        $this->service->run($jobId, JournalDocumentPackageService::MAX_BYTES, function (string $at) use ($pdo, $jobId, &$beats): void {
            if ($at === 'merging') {
                $pdo->exec("SET timestamp = UNIX_TIMESTAMP('2099-01-01 10:00:00')");
            } elseif ($at === 'merged') {
                $beats = $pdo->query('SELECT current_step, updated_at FROM import_jobs WHERE id = ' . $jobId)->fetch(\PDO::FETCH_ASSOC);
                $pdo->exec('SET timestamp = DEFAULT');
            }
        }, 0);
        self::assertSame([JournalDocumentPackageService::STEP_MERGED_PDF, '2099-01-01 10:00:00'], array_values($beats));
        $job = $this->jobs->find($jobId, $this->supplierId);
        $this->files[] = (string) $this->service->resultFile((string) $job['result_path']);
        self::assertSame('completed', $job['status']);
    }

    /** Volba je vypnutá, projde z požadavku do úlohy a přehled ukáže, že se PDF skládá. */
    public function testMergedPdfOptionOfTheJob(): void
    {
        $this->twoPaidPurchases();
        $jobId = (int) $this->json($this->start(self::QUERY))['job_id'];
        self::assertSame([false, false, null], array_map(fn (string $k): mixed => $this->json($this->call('GET', $jobId))[$k], ['merged_pdf', 'merging_pdf', 'merged_pdf_error']));
        $this->db->pdo()->exec("UPDATE import_jobs SET status = 'cancelled' WHERE supplier_id = " . $this->supplierId);
        $jobId = (int) $this->json($this->start(self::QUERY + ['merged_pdf' => true]))['job_id'];
        self::assertTrue($this->jobs->find($jobId, $this->supplierId)['params']['merged_pdf']);
        $this->db->pdo()->prepare("UPDATE import_jobs SET status = 'running', current_step = ? WHERE id = ?")->execute([JournalDocumentPackageService::STEP_MERGED_PDF, $jobId]);
        self::assertSame([true, true], array_map(fn (string $k): mixed => $this->json($this->call('GET', $jobId))[$k], ['merged_pdf', 'merging_pdf']));
    }

    /** @return array{0:int,1:int} dvě faktury s originálem uhrazené jedním pohybem se společným potvrzením */
    private function twoPaidPurchases(): array
    {
        $ids = [];
        foreach ([1 => ['ORIGINAL JEDNA', 'ORIGINAL JEDNA B'], 2 => ['ORIGINAL DVA']] as $n => $texts) {
            $ids[] = $id = $this->purchase('PF-M' . $n, 'DOD-M' . $n, 1000.00 * $n);
            $this->postPurchase($id, [['518', 'debit', 1000.00 * $n], ['321', 'credit', 1000.00 * $n]]);
            $this->purchasePdf($id, SyntheticPdf::build($texts), 'puvodni-' . $n . '.pdf');
        }
        $this->dmsDocument('spolecne.pdf', SyntheticPdf::build(['SPOLECNE POTVRZENI']), 'bank_transaction', $this->bankPayment([$ids[0] => 1000.00, $ids[1] => 2000.00]));
        return $ids;
    }

    /**
     * @param array<string,int> $rights
     * @param array<string,mixed> $params
     */
    private function mergedJob(array $rights, array $params = []): int
    {
        return $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            $params + ['query' => self::QUERY, 'access' => $this->access($rights), 'prepared_by' => 'Syntetická účetní', 'include_payments' => true, 'merged_pdf' => true], $this->userId);
    }

    /**
     * @param array<string,int> $rights
     * @param array<string,mixed> $params
     * @return array{0:array<string,mixed>, 1:array<string,string>, 2:int} úloha, obsah ZIPu seřazený podle názvu, id
     */
    private function mergedPackage(array $rights, array $params = [], int $maxBytes = JournalDocumentPackageService::MAX_BYTES): array
    {
        $jobId = $this->mergedJob($rights, $params);
        $this->service->run($jobId, $maxBytes);
        $job = $this->jobs->find($jobId, $this->supplierId);
        $path = $this->service->resultFile((string) $job['result_path']);
        self::assertNotNull($path, (string) $job['last_error']);
        $this->files[] = $path;
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $contents[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        ksort($contents);
        return [$job, $contents, $jobId];
    }

    /** @return list<string> text po stranách */
    private function pages(string $pdf): array
    {
        return array_map(static fn ($page): string => (string) preg_replace('/\s+/u', ' ', $page->getText()), (new Parser())->parseContent($pdf)->getPages());
    }

    /** @return list<string> */
    private function temporaryFiles(): array
    {
        return glob($this->service->storageBaseDir() . '/sup-' . $this->supplierId . '/jdp_*') ?: [];
    }

    /** @param array<string,int> $rights */
    private function paymentFilesJob(array $rights): int
    {
        return $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => self::QUERY, 'access' => $this->access($rights), 'include_payments' => true], $this->userId);
    }

    /** @param array<int,float> $documents doklad → částka hrazená jedním pohybem */
    private function bankPayment(array $documents): int
    {
        $tx = $this->bankTransaction(-array_sum($documents));
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        foreach ($documents as $id => $amount) {
            $pdo->prepare('INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount) VALUES (?, ?, ?, ?)')->execute([$this->supplierId, $tx, $id, $amount]);
        }
        return $tx;
    }

    private function otherItem(string $number, float $amount): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO other_items (supplier_id, side, title, document_no, issued_on, due_on, accounting_on, amount, amount_czk, status) VALUES (?, 'payable', 'Syntetická položka', ?, ?, ?, ?, ?, ?, 'posted')")
            ->execute([$this->supplierId, $number, self::DATE, self::DATE, self::DATE, $amount, $amount]);
        $id = (int) $pdo->lastInsertId();
        $entry = $this->posting->postDocument($this->supplierId, 'other_item', $id, self::lines([['548', 'debit', $amount], ['379', 'credit', $amount]]),
            ['entry_date' => self::DATE, 'document_no' => $number, 'posted_by' => $this->userId]);
        $pdo->prepare('UPDATE other_items SET journal_entry_id = ? WHERE id = ?')->execute([$entry, $id]);
        return $id;
    }

    private function goPayClearing(int $tx, string $pdf): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO gopay_clearings (supplier_id, clearing_id, account_name, currency, variable_symbol, performed_on, cleared_from, cleared_to, amount_gross, amount_transfer, amount_sent,
                file_name, file_hash, file_content, pdf_name, pdf_hash, pdf_content, bank_transaction_id) VALUES (?, ?, 'Syntetický', 'CZK', '1', ?, ?, ?, 100, 90, 90, 'v.xml', ?, '<x/>', 'v.pdf', ?, ?, ?)")
            ->execute([$this->supplierId, 'C' . $tx, self::DATE, self::DATE, self::DATE, hash('sha256', 'xml' . $tx), hash('sha256', $pdf), $pdf, $tx]);
        return (int) $pdo->lastInsertId();
    }

    private function goPayMovement(int $clearing, string $type): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO gopay_movements (supplier_id, clearing_id, movement_type, amount, performed_on) VALUES (?, ?, ?, -10, ?)")->execute([$this->supplierId, $clearing, $type, self::DATE]);
        return (int) $pdo->lastInsertId();
    }

    /** Položka založená ze zůstatku zápisu: potvrzená, bez vlastního zápisu, předpisem je řádek 379 zápisu. */
    private function originItem(string $number, float $amount, int $entry): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO other_items (supplier_id, side, title, document_no, issued_on, due_on, accounting_on, amount, amount_czk, status) VALUES (?, 'payable', 'Syntetická položka', ?, ?, ?, ?, ?, ?, 'confirmed')")
            ->execute([$this->supplierId, $number, self::DATE, self::DATE, self::DATE, $amount, $amount]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, kind, doc_type, doc_id, amount)
                       SELECT ?, ?, 2, id, 'credit', 'origin', 'other_item', ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '379'")
            ->execute([$this->supplierId, $entry, $id, $amount, $this->supplierId]);
        return $id;
    }

    /** @param array<int,float> $items položka → jistina hrazená jedním pohybem */
    private function itemPayment(array $items): int
    {
        $tx = $this->bankTransaction(-array_sum($items));
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = (SELECT statement_id FROM bank_transactions WHERE id = ?)')->execute([$this->supplierId, $tx]);
        foreach ($items as $id => $amount) {
            $pdo->prepare('INSERT INTO other_item_allocations (supplier_id, other_item_id, bank_transaction_id, amount, payment_on) VALUES (?, ?, ?, ?, ?)')->execute([$this->supplierId, $id, $tx, $amount, self::DATE]);
        }
        return $tx;
    }

    private function itemCash(int $id, float $amount): int
    {
        $cash = $this->cashPayment(null, $amount);
        $this->db->pdo()->prepare('INSERT INTO other_item_allocations (supplier_id, other_item_id, cash_document_id, amount, payment_on) VALUES (?, ?, ?, ?, ?)')->execute([$this->supplierId, $id, $cash, $amount, self::DATE]);
        return $cash;
    }

    private function itemOffset(int $id, float $amount, int $internalId): int
    {
        $entry = (int) $this->db->pdo()->query("SELECT journal_entry_id FROM internal_documents WHERE id = {$internalId}")->fetchColumn();
        $this->allocateEntry($id, $entry, $amount);
        return $entry;
    }

    private function allocateEntry(int $id, int $entry, float $amount): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, kind, doc_type, doc_id, amount)
                       SELECT ?, ?, 1, id, 'debit', 'settlement', 'other_item', ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '379'")
            ->execute([$this->supplierId, $entry, $id, $amount, $this->supplierId]);
        $pdo->prepare('INSERT INTO other_item_allocations (supplier_id, other_item_id, journal_allocation_id, amount, payment_on) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->supplierId, $id, (int) $pdo->lastInsertId(), $amount, self::DATE]);
    }

    /** @param list<string> $entries @return list<string> soubory v podsložce úhrad dané složky dokladu */
    private function inPayments(array $entries, string $folder): array
    {
        $prefix = rtrim($folder, '/') . '/uhrady/';
        return array_values(array_map(static fn (string $e): string => substr($e, strlen($prefix)), array_filter($entries, static fn (string $e): bool => str_starts_with($e, $prefix))));
    }

    /** @return array{0:string, 1:string} Úhrada a Doložení úhrady řádku s daným číslem */
    private function paymentCells(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $number): array
    {
        foreach ($sheet->toArray() as $row) {
            if (in_array($number, $row, true)) {
                return [(string) $row[17], (string) $row[18]];
            }
        }
        self::fail('Chybí řádek ' . $number);
    }

    private function cashPayment(?int $purchaseId, float $amount): int
    {
        $pdo = $this->db->pdo();
        $register = (int) $pdo->query("SELECT id FROM cash_registers WHERE supplier_id = {$this->supplierId} LIMIT 1")->fetchColumn();
        if ($register === 0) {
            $pdo->prepare("INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default, is_active) VALUES (?, 'Pokladna S', 'CZK', '211', 0, 1)")
                ->execute([$this->supplierId]);
            $register = (int) $pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, tax_date, description, doc_number, total_amount,
                currency_code, partner_name, purchase_invoice_id, status, created_by) VALUES (?, ?, 'out', IF(? IS NULL, 'other', 'purchase_payment'), ?, ?, 'Syntetická úhrada', ?, ?, 'CZK', 'Syntetický dodavatel', ?, 'posted', ?)")
            ->execute([$this->supplierId, $register, $purchaseId, self::DATE, self::DATE, 'VPD-' . ($purchaseId ?? uniqid('O')), $amount, $purchaseId, $this->userId]);
        return (int) $pdo->lastInsertId();
    }

    private function paymentEntry(string $source, int $sourceId, float $amount): int
    {
        return $this->posting->postDocument($this->supplierId, $source, $sourceId, self::lines([['321', 'debit', $amount], ['221', 'credit', $amount]]),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
    }

    private function runPackage(array $query, array $access, bool $withPayments = false): array
    {
        $jobId = $this->jobs->create($this->supplierId, JournalDocumentPackageService::SOURCE,
            ['query' => $query, 'access' => $access, 'prepared_by' => 'Syntetická účetní', 'include_payments' => $withPayments], $this->userId);
        $this->service->run($jobId);
        $job = $this->jobs->find($jobId, $this->supplierId);
        self::assertSame('completed', $job['status'], (string) ($job['last_error'] ?? ''));
        $path = $this->service->resultFile((string) $job['result_path']);
        self::assertNotNull($path);
        $this->files[] = $path;
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = (string) $zip->getNameIndex($i);
        }
        return [$zip, $entries];
    }

    /**
     * Přístupy jako z požadavku role s danými právy.
     *
     * @param array<string,int> $rights
     * @return array<string,mixed>
     */
    private function access(array $rights, bool $accountingDocument = false): array
    {
        return JournalDocumentPackageService::accessFromRequest($this->request('GET', '/', $this->userId, $this->supplierId, $rights), $accountingDocument);
    }

    /** @param array<string,mixed> $body */
    private function start(array $body, ?int $userId = null, array $rights = self::ALL): \Psr\Http\Message\ResponseInterface
    {
        $req = $this->request('POST', '/api/accounting/reports/journal/document-package/start', $userId ?? $this->userId, $this->supplierId, $rights)
            ->withParsedBody($body);
        return $this->action->start($req, new Psr7Response());
    }

    private function assertTranslated(string $message): void
    {
        self::assertNotSame($message, \MyInvoice\I18n\ErrorCatalog::lookup($message, 'en'), 'Hláška má anglický překlad.');
    }

    /** @param array<string,int>|null $rights */
    private function call(string $method, ?int $jobId, ?string $suffix = null, ?int $userId = null, ?int $supplierId = null, ?array $rights = null): \Psr\Http\Message\ResponseInterface
    {
        $req = $this->request($method, '/', $userId ?? $this->userId, $supplierId ?? $this->supplierId, $rights ?? self::ALL);
        $args = $jobId !== null ? ['id' => (string) $jobId] : [];
        $resp = match (true) {
            $suffix === 'list'                       => $this->action->list($req, new Psr7Response()),
            $suffix === 'download'                   => $this->action->download($req, new Psr7Response(), $args),
            $suffix === 'cancel'                     => $this->action->cancel($req, new Psr7Response(), $args),
            $method === 'DELETE'                     => $this->action->delete($req, new Psr7Response(), $args),
            default                                  => $this->action->status($req, new Psr7Response(), $args),
        };
        $resp->getBody()->rewind();
        return $resp;
    }

    /** @param array<string,int> $rights */
    private function request(string $method, string $path, int $userId, int $supplierId, array $rights): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $userId, 'role' => 'accountant', 'name' => 'Syntetická účetní'])
            ->withAttribute('auth.effective_role', new EffectiveRole(9, 'Syntetická role', 'staff', true, $rights));
    }

    /** @return array<string,mixed> */
    private function json(\Psr\Http\Message\ResponseInterface $resp): array
    {
        $resp->getBody()->rewind();
        return (array) json_decode((string) $resp->getBody(), true);
    }

    private function company(): int
    {
        $id = $this->createIsolatedSupplier($this->db->pdo(), $this->sourceSupplierId);
        $this->seeder->seedForSupplier($id);
        $this->periods->create($id, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry', supplier_group_id = NULL WHERE id = ?")->execute([$id]);
        $this->dimensions->setEnabled($id, true);
        return $id;
    }

    private function user(string $suffix): int
    {
        $this->db->pdo()->prepare("INSERT INTO users (email, password_hash, name, role) VALUES (?, 'x', 'Syntetický uživatel', 'accountant')")
            ->execute(['balicek-' . $suffix . '-' . uniqid() . '@example.invalid']);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function value(int $supplierId, string $code): int
    {
        return (int) $this->dimensions->createValue($supplierId, $this->type, ['code' => $code, 'name' => 'Hodnota ' . $code])['id'];
    }

    private function purchase(string $number, string $vendorNumber, float $total): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
            SELECT ?, 'Syntetický dodavatel', 'Testovací 1', 'Praha', '10000', country_id, 'balicek@example.invalid', default_currency_id FROM supplier WHERE id = ?")
            ->execute([$this->supplierId, $this->supplierId]);
        $vendorId = (int) $pdo->lastInsertId();
        $currencyId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO purchase_invoices (supplier_id, vendor_id, varsymbol, vendor_invoice_number, issue_date, tax_date, due_date, received_at,
                currency_id, vendor_snapshot, status, created_by, total_without_vat, total_vat, total_with_vat)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '{}', 'received', ?, ?, 0, ?)")
            ->execute([$this->supplierId, $vendorId, $number, $vendorNumber, self::DATE, self::DATE, self::DATE, self::DATE, $currencyId, $this->userId, $total, $total]);
        return (int) $pdo->lastInsertId();
    }

    private function invoice(string $number): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
            SELECT ?, 'Syntetický odběratel', 'Testovací 2', 'Praha', '10000', country_id, 'odberatel@example.invalid', default_currency_id FROM supplier WHERE id = ?")
            ->execute([$this->supplierId, $this->supplierId]);
        $clientId = (int) $pdo->lastInsertId();
        $currencyId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO invoices (supplier_id, invoice_type, client_id, varsymbol, issue_date, tax_date, due_date, currency_id, status, total_with_vat, created_by)
                       VALUES (?, 'invoice', ?, ?, ?, ?, ?, ?, 'issued', 300, ?)")
            ->execute([$this->supplierId, $clientId, $number, self::DATE, self::DATE, self::DATE, $currencyId, $this->userId]);
        return (int) $pdo->lastInsertId();
    }

    /** @param list<array{0:string,1:string,2:float,3?:array<string,mixed>}> $lines */
    private function postPurchase(int $purchaseId, array $lines): int
    {
        return $this->posting->postDocument($this->supplierId, 'purchase_invoice', $purchaseId, self::lines($lines),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
    }

    /** @param list<array{0:string,1:string,2:float,3?:array<string,mixed>}> $lines */
    private function manual(array $lines): int
    {
        return $this->posting->postDocument($this->supplierId, 'manual', null, self::lines($lines),
            ['entry_date' => self::DATE, 'posted_by' => $this->userId]);
    }

    /**
     * @param list<array{0:string,1:string,2:float,3?:array<string,mixed>}> $lines
     * @return list<array<string,mixed>>
     */
    private static function lines(array $lines): array
    {
        return array_map(static fn (array $l): array => ['account_code' => $l[0], 'side' => $l[1], 'amount' => $l[2]] + ($l[3] ?? []), $lines);
    }

    /** @return array{id:int, entry:int} */
    private function internalDocument(string $number, float $amount): array
    {
        $entry = $this->manual([['518', 'debit', $amount, ['dimensions' => [$this->type => $this->valueA]]], ['211', 'credit', $amount]]);
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO internal_documents (supplier_id, title, document_date, entry_date, amount, status, origin, document_no, partner_name, journal_entry_id, posted_at)
                       VALUES (?, 'Syntetický interní doklad', ?, ?, ?, 'posted', 'draft', ?, 'Syntetický partner', ?, NOW())")
            ->execute([$this->supplierId, self::DATE, self::DATE, $amount, $number, $entry]);
        return ['id' => (int) $pdo->lastInsertId(), 'entry' => $entry];
    }

    private function bankTransaction(float $amount): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO bank_statements (file_name, file_hash, account_number, statement_date, transaction_count, matched_count)
                       VALUES (?, ?, '1000000005/0100', ?, 0, 0)")
            ->execute(['balicek-' . uniqid() . '.gpc', sha1(uniqid('', true)), self::DATE]);
        $pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, description) VALUES (?, ?, ?, 'CZK', 'Syntetická úhrada')")
            ->execute([(int) $pdo->lastInsertId(), self::DATE, $amount]);
        return (int) $pdo->lastInsertId();
    }

    /** Originál přijaté faktury v archivu (`pdf_path`). */
    private function purchasePdf(int $purchaseId, string $bytes, string $name): string
    {
        $rel = 'supplier-' . $this->supplierId . '/balicek-' . $purchaseId . '-' . bin2hex(random_bytes(4)) . '.pdf';
        $abs = $this->archive->archiveRoot() . '/' . $rel;
        @mkdir(dirname($abs), 0775, true);
        file_put_contents($abs, $bytes);
        $this->files[] = $abs;
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET pdf_path = ?, pdf_original_name = ?, pdf_size_bytes = ?, pdf_hash = ? WHERE id = ?')
            ->execute([$rel, $name, strlen($bytes), hash('sha256', $bytes), $purchaseId]);
        return $abs;
    }

    /**
     * Dokument v sekci Dokumenty připojený k entitě; soubor leží pod hashem obsahu jako po nahrání.
     *
     * @param array<string,mixed> $extra
     */
    private function dmsDocument(string $name, string $bytes, string $entityType, int $entityId, array $extra = []): int
    {
        $sha = hash('sha256', $bytes);
        $filename = substr($sha, 0, 8) . '-' . $name;
        $path = $this->documentStorage->pathFor($this->supplierId, $sha, $filename);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $bytes);
        $this->files[] = $path;
        $id = $this->documents->insert([
            'supplier_id' => $this->supplierId, 'folder_id' => null, 'title' => $name, 'description' => null,
            'original_name' => $name, 'filename' => $filename, 'sha256' => $sha, 'mime_type' => 'application/octet-stream',
            'size_bytes' => strlen($bytes), 'doc_type' => 'other', 'uploaded_by' => $this->userId,
        ] + $extra);
        $this->db->pdo()->prepare('INSERT INTO document_links (document_id, entity_type, entity_id, supplier_id) VALUES (?, ?, ?, ?)')
            ->execute([$id, $entityType, $entityId, $this->supplierId]);
        return $id;
    }

    private function documentFile(int $documentId, string $role, string $name, string $bytes, bool $deleted = false): void
    {
        $sha = hash('sha256', $bytes);
        $filename = substr($sha, 0, 8) . '-' . $name;
        $path = $this->documentStorage->pathFor($this->supplierId, $sha, $filename);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $bytes);
        $this->files[] = $path;
        $this->db->pdo()->prepare('INSERT INTO document_files (document_id, supplier_id, role, sha256, filename, original_name, size_bytes, deleted_at)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$documentId, $this->supplierId, $role, $sha, $filename, $name, strlen($bytes), $deleted ? date('Y-m-d H:i:s') : null]);
    }

    private function journalAttachment(int $entryId, string $name, string $bytes): void
    {
        $sha = hash('sha256', $bytes);
        $filename = substr($sha, 0, 8) . '-' . $name;
        $path = $this->journalStorage->pathFor($this->supplierId, $sha, $filename);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $bytes);
        $this->files[] = $path;
        $this->db->pdo()->prepare('INSERT INTO journal_entry_attachments (entry_id, supplier_id, sha256, filename, original_name, size_bytes, uploaded_by)
                                   VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$entryId, $this->supplierId, $sha, $filename, $name, strlen($bytes), $this->userId]);
    }

    private function sheet(string|false $bytes): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
    {
        self::assertIsString($bytes);
        $tmp = tempnam(sys_get_temp_dir(), 'balicek_') . '.xlsx';
        file_put_contents($tmp, $bytes);
        try {
            return IOFactory::load($tmp)->getSheetByName('Soupiska dokladů') ?? self::fail('Chybí list soupisky.');
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string, array{0:int, 1:string}> kontrola → [počet, doklady] */
    private function checklist(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'balicek_') . '.xlsx';
        file_put_contents($tmp, $bytes);
        try {
            $sheet = IOFactory::load($tmp)->getSheetByName('Kontrolní seznam') ?? self::fail('Chybí kontrolní seznam.');
        } finally {
            @unlink($tmp);
        }
        $out = [];
        for ($r = 5; $sheet->getCell('A' . $r)->getValue() !== null; $r++) {
            $out[(string) $sheet->getCell('A' . $r)->getValue()] = [(int) $sheet->getCell('B' . $r)->getValue(), (string) $sheet->getCell('C' . $r)->getValue()];
        }
        return $out;
    }

    /** @return array<string, ?string> naše číslo → složka */
    private function foldersByNumber(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $out = [];
        for ($r = 9; is_numeric($sheet->getCell('A' . $r)->getValue()); $r++) {
            $out[(string) $sheet->getCell('C' . $r)->getValue()] = $sheet->getCell('P' . $r)->getValue();
        }
        return $out;
    }
}
