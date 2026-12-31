<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentFileRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Repository\InvoiceAttachmentRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Document\DocumentViewerResolver;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use MyInvoice\Service\Document\JournalAttachmentStorage;
use MyInvoice\Service\Export\ExportFilename;
use MyInvoice\Service\Export\RetainedExportCleaner;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;
use MyInvoice\Service\Invoice\IssuedInvoiceOriginalPdfStore;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentPackageSource;
use MyInvoice\Service\Pdf\AccountingDocumentPdfRenderer;
use MyInvoice\Service\Pdf\CashDocumentPdfRenderer;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeException;
use MyInvoice\Support\Slugifier;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Request;
use ZipArchive;

/**
 * Balíček podkladů k vyúčtování z filtru Deníku (#356): ZIP se soupiskou dokladů,
 * originály dokladů beze změny a kontrolním seznamem. Doklady vybírá
 * {@see JournalDocumentListService} se stejnými parametry jako soupiska XLSX, takže
 * balíček obsahuje přesně řádky soupisky. Skládá se na pozadí (`import_jobs.source`
 * = {@see self::SOURCE}). Místo filtru může úloha nést zdroj financování (parametr `funding`);
 * jeho soupisku dodá {@see FundingDocumentPackageSource}, balení je pro oba vstupy stejné.
 *
 * Soubory se berou jen tam, kam má uživatel přístup v okamžiku spuštění: originál přijaté
 * faktury s právem na přijaté faktury, originál vydané faktury s právem na vydané faktury,
 * dokumenty ze sekce Dokumenty s právem na dokumenty a v jeho viditelnosti, přílohy zápisů
 * deníku s právem na účetnictví (bez něj se úloha nespustí). Doklad, k jehož originálu
 * přístup nemá, v soupisce zůstane se stavem „nepřístupný“, bez názvu souboru. Přístupy
 * se ukládají do parametrů úlohy a stažení je ověřuje znovu.
 *
 * Úhrady přijatých dokladů uvádí soupiska jen jako údaje z evidence
 * ({@see JournalDocumentPaymentsService}). Doklady o úhradě přidá volba při spuštění do podsložky
 * `uhrady/` ({@see JournalDocumentPaymentFiles}); stav originálu dokladu nemění.
 *
 * Soubory jdou do balíčku beze změny, i podepsané nebo šifrované PDF. Volba sloučeného PDF k nim
 * přidá `podklady.pdf` s kopiemi pro tisk ({@see JournalDocumentPackagePdf}); když se nepodaří
 * vytvořit, balíček vznikne bez něj a důvod uvede kontrolní seznam i přehled úlohy.
 */
final class JournalDocumentPackageService
{
    public const SOURCE = 'journal_document_package';

    /** Podsložka úložiště (RuntimePaths::storage), sdílená s úklidem cronem. */
    public const STORAGE_DIR = 'document-packages';

    /** Strop dokladů v jednom balíčku (soupiska XLSX snese víc, ZIP nese i soubory). */
    public const MAX_DOCUMENTS = 1000;

    /** Strop součtu velikostí souborů v balíčku (podle evidence, před komprimací). */
    public const MAX_BYTES = 500 * 1024 * 1024;

    /** Hotový balíček zůstává ke stažení tolik dní, pak ho uklidí cron. */
    public const RETENTION_DAYS = RetainedExportCleaner::RETENTION_DAYS;

    /** Query parametry seznamu Deníku a soupisky, které úloha převezme. */
    public const QUERY_KEYS = JournalListFilterParser::QUERY_KEYS;

    public const STATUS_ATTACHED = 'attached';
    public const STATUS_MISSING = 'missing';
    public const STATUS_DENIED = 'denied';
    public const STATUS_ISSUED_IN_APP = 'issued_in_app';
    /** Soubor společného bankovního pohybu je jen u prvního jeho řádku v balíčku. */
    public const STATUS_SHARED = 'shared';
    public const STATUS_FILE_MISSING = 'file_missing';

    public const STATUS_LABELS = [
        self::STATUS_ATTACHED      => 'Originál přiložen',
        self::STATUS_MISSING       => 'Bez originálu v evidenci',
        self::STATUS_DENIED        => 'Originál nepřístupný (chybí oprávnění)',
        self::STATUS_ISSUED_IN_APP => 'Vystavená v aplikaci, originál nepřiložen',
        self::STATUS_FILE_MISSING  => 'Soubor originálu chybí v úložišti',
        self::STATUS_SHARED        => 'Doloženo společným souborem',
    ];

    /** Druh dokladu soupisky → `document_links.entity_type` jeho originálů v sekci Dokumenty. */
    private const ENTITY_TYPES = [
        'purchase_invoice'  => 'purchase_invoice',
        'invoice'           => 'invoice',
        'cash'              => 'cash_document',
        'other_item'        => 'other_item',
        'internal_document' => 'internal_document',
        'bank'              => 'bank_transaction',
    ];

    /** Druh dokladu soupisky → typ účetního dokladu PDF ({@see AccountingDocumentService::TYPES}). */
    private const ACCOUNTING_DOCUMENT_TYPES = [
        'purchase_invoice'  => 'purchase_invoice',
        'internal_document' => 'internal_document',
        'cash'              => 'cash_document',
        'other_item'        => 'other_item',
    ];

    private const CANCEL_CHECK_EVERY = 20;
    /** Jak často úloha při ukládání ZIPu hlásí, že žije (reaper ji jinak po 15 min ukončí). */
    private const HEARTBEAT_SECONDS = 30;

    /** Nejvyšší počet uchovávaných balíčků uživatele ve firmě; seznam je ukazuje všechny. */
    public const MAX_KEPT = 10;

    /** Nejdelší uložená hodnota filtru v params úlohy. */
    private const QUERY_VALUE_MAX = 255;

    public const STALE_MESSAGE = 'Příprava balíčku se přerušila (proces neodpovídá). Spusťte ji znovu.';

    /** Délka částí cesty v ZIPu: celá cesta se vejde do limitu cest Windows i po rozbalení do hlubší složky. */
    private const FOLDER_NAME_MAX = 40;
    private const FILE_NAME_MAX = 80;
    /** Podsložka dokladů o úhradě; o její délku mají soubory v ní kratší název. */
    private const PAYMENTS_FOLDER = 'uhrady/';
    /** Krok úlohy, podle kterého přehled ukazuje, že se skládá sloučené PDF. */
    public const STEP_MERGED_PDF = 'Skládám sloučené PDF…';
    /** Jak často se při skládání PDF ověřuje, jestli úlohu někdo nezrušil (s). */
    private const ALIVE_CHECK_SECONDS = 1;

    public function __construct(
        private readonly Connection $db,
        private readonly ImportJobRepository $jobs,
        private readonly JournalListFilterParser $filterParser,
        private readonly JournalDocumentListService $documentList,
        private readonly DocumentRepository $documents,
        private readonly DocumentFileRepository $documentFiles,
        private readonly DocumentStorage $documentStorage,
        private readonly JournalAttachmentStorage $journalStorage,
        private readonly PurchaseInvoicePdfArchiver $purchaseArchive,
        private readonly IssuedInvoiceOriginalPdfStore $issuedArchive,
        private readonly AccountingDocumentService $accountingDocuments,
        private readonly AccountingDocumentPdfRenderer $accountingDocumentPdf,
        private readonly JournalDocumentPaymentsService $payments,
        private readonly JournalDocumentPaymentFiles $paymentFiles,
        private readonly CashDocumentService $cashDocuments,
        private readonly CashDocumentPdfRenderer $cashDocumentPdf,
        private readonly ReportXlsxExporter $xlsx,
        private readonly ActivityLogger $logger,
        private readonly FundingDocumentPackageSource $fundingSource,
        private readonly JournalDocumentPackagePdf $mergedPdf,
    ) {}

    /**
     * Parametry výběru z query (jen známé klíče a jednoduché hodnoty), jak je úloha uloží.
     *
     * Pole nebo objekt v poli filtru je chyba vstupu, ne tichý vynechaný filtr: jinak by
     * balíček vzal širší výběr, než jaký je na obrazovce.
     *
     * @param array<string,mixed> $q
     * @return array<string,string>
     * @throws ReportException validation_failed
     */
    public static function queryFrom(array $q): array
    {
        $out = [];
        foreach (self::QUERY_KEYS as $key) {
            if (!isset($q[$key])) {
                continue;
            }
            if (!is_scalar($q[$key])) {
                throw new ReportException('validation_failed', "Parametr {$key} musí být jedna hodnota.", 422);
            }
            // JSON true/false převede na '1'/'0' jako query string; (string) false je prázdný řetězec.
            $value = is_bool($q[$key]) ? ($q[$key] ? '1' : '0') : (string) $q[$key];
            if ($key === 'advanced_filter' && strlen($value) > DocumentListQuery::MAX_FILTER_LENGTH) {
                throw new ReportException('validation_failed', 'Pokročilý filtr je příliš dlouhý.', 422);
            }
            if ($value !== '') {
                $out[$key] = $key === 'advanced_filter' ? $value : mb_substr($value, 0, self::QUERY_VALUE_MAX);
            }
        }
        return $out;
    }

    /**
     * Přístupy uživatele k souborům podkladů a k údajům úhrad (`bank` pohyb, `cash` pokladní doklad)
     * v okamžiku spuštění.
     *
     * @return array{documents:bool, purchase_invoices:bool, other_items:bool, invoices:bool, bank:bool, cash:bool, accounting_document:list<string>, viewer:array<string,bool>}
     */
    public static function accessFromRequest(Request $request, bool $withAccountingDocument): array
    {
        $types = [];
        if ($withAccountingDocument) {
            foreach (AccountingDocumentService::TYPES as $type) {
                if (RequestAuthorization::canPrintAccountingDocument($request, $type)) {
                    $types[] = $type;
                }
            }
        }
        return [
            'documents'           => RequestAuthorization::allows($request, 'documents', AccessLevel::READ),
            'purchase_invoices'   => RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ),
            'other_items'         => RequestAuthorization::allows($request, 'other_items', AccessLevel::READ),
            'invoices'            => RequestAuthorization::allows($request, 'invoices', AccessLevel::READ),
            'bank'                => RequestAuthorization::allows($request, 'bank', AccessLevel::READ),
            'cash'                => RequestAuthorization::allows($request, 'cash', AccessLevel::READ),
            'accounting_document' => $types,
            'viewer'              => DocumentViewerResolver::fromRequest($request)->toJobParams(),
        ];
    }

    /**
     * Platí přístupy uložené v úloze i teď? Balíček nesmí po odebrání práva vydat soubory,
     * ke kterým by uživatel už přístup neměl. Balíček z doby, kdy se právo k ostatním položkám neukládalo,
     * mohl jejich dokumenty obsahovat, a proto ho vyžaduje také.
     *
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $current
     */
    public static function accessStillGranted(array $stored, array $current): bool
    {
        foreach (['documents', 'purchase_invoices', 'other_items', 'invoices', 'bank', 'cash'] as $key) {
            if (($stored[$key] ?? $key === 'other_items') && !($current[$key] ?? false)) {
                return false;
            }
        }
        if (array_diff((array) ($stored['accounting_document'] ?? []), (array) ($current['accounting_document'] ?? [])) !== []) {
            return false;
        }
        // Viditelnost dokumentů (správce, mzdová evidence) se uplatnila jen s právem k Dokumentům.
        $viewer = ($stored['documents'] ?? false) ? (array) ($stored['viewer'] ?? []) : [];
        foreach ($viewer as $key => $granted) {
            if ($granted && !(($current['viewer'] ?? [])[$key] ?? false)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Soupiska a plán souborů balíčku (jen z evidence). Volá ho spuštění, aby limity ohlásilo
     * hned, a úloha, která skládá ZIP z aktuálních dat; jen úloha ($forWorker) čte soubory
     * (otisk starších originálů kvůli duplicitám), požadavek na spuštění je nečte.
     *
     * @param array<string,mixed> $query parametry výběru ({@see queryFrom()})
     * @param array<string,mixed> $access přístupy ({@see accessFromRequest()})
     * @param ?int $userId uživatel, pro kterého se balíček skládá (viditelnost jeho soukromých dokumentů)
     * @param bool $withPayments přiložit doklady o úhradě
     * @param array<string,mixed>|null $funding zdroj financování místo filtru Deníku ({@see FundingDocumentPackageSource})
     * @return array{list:array<string,mixed>, items:list<array<string,mixed>>, bytes:int, payments:?array<string,mixed>}
     *         `payments` úhrady soupisky a soubory k nim ({@see payments()}), null = spuštění bez dokladů o úhradě
     * @throws ReportException neplatný výběr, prázdný výběr, nad limit dokladů nebo velikosti
     */
    public function prepare(
        int $supplierId,
        ?int $userId,
        array $query,
        array $access,
        ?string $preparedBy,
        int $maxDocuments = self::MAX_DOCUMENTS,
        int $maxBytes = self::MAX_BYTES,
        bool $forWorker = false,
        bool $withPayments = false,
        ?array $funding = null,
    ): array
    {
        $list = $funding !== null
            ? $this->fundingSource->documentList($supplierId, $funding, $preparedBy, $maxDocuments)
            : $this->journalList($supplierId, $query, $preparedBy, $maxDocuments);
        $list['documents'] = $this->payments->withOriginItems($supplierId, $list['documents']);
        $items = $this->collect($supplierId, $userId, $list['documents'], $access, $forWorker);
        $bytes = 0;
        foreach ($items as $item) {
            foreach ($item['files'] as $file) {
                $bytes += (int) $file['size'];
            }
        }
        // Úhrady i soubory k nim se čtou jednou, aby doložení vycházelo ze stejných řádků jako přiložené soubory.
        $payments = $forWorker || $withPayments
            ? $this->payments($supplierId, $userId, $list, $access, $withPayments, $forWorker) : null;
        // Potvrzení společné pro víc dokladů je v balíčku jednou ({@see packPaymentFiles()}).
        $sizes = [];
        foreach ($payments['sources'] ?? [] as $sources) {
            foreach ($sources as $source) {
                foreach ($source['files'] as $file) {
                    $sizes[$file['sha256']] = (int) $file['size'];
                }
            }
        }
        $bytes += array_sum($sizes);
        if ($bytes > $maxBytes) {
            if ($funding !== null) {
                throw FundingDocumentPackageSource::tooLarge(self::megabytes($maxBytes), $withPayments || ($access['accounting_document'] ?? []) !== []);
            }
            throw new ReportException(
                'too_large',
                'Soubory vybraných dokladů mají ' . self::megabytes($bytes) . ' MB, balíček smí mít nejvýš '
                    . self::megabytes($maxBytes) . ' MB. Zúžte filtr (období, dimenzi), nebo balíček rozdělte.',
                422,
            );
        }
        return ['list' => $list, 'items' => $items, 'bytes' => $bytes, 'payments' => $payments];
    }

    /**
     * Soupiska z filtru Deníku.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     * @throws ReportException
     */
    private function journalList(int $supplierId, array $query, ?string $preparedBy, int $maxDocuments): array
    {
        $selection = $this->filterParser->documentList($query, $supplierId);
        try {
            $list = $this->documentList->build(
                $supplierId,
                $selection['filters'],
                $selection['line_account_from'],
                $selection['line_account_to'],
                $selection['dimension_descendants'],
                $preparedBy,
                $maxDocuments,
            );
        } catch (ReportException $e) {
            // Limit soupisky hlásí počet „pro jednu soupisku“ (5 000); balíček má vlastní, nižší strop.
            if ($e->errorCode !== 'too_many_rows') {
                throw $e;
            }
            throw new ReportException('too_many_rows', sprintf(
                'Balíček podkladů smí obsahovat nejvýš %d dokladů. Zúžte filtr (období, dimenzi), nebo balíček rozdělte.',
                $maxDocuments), 422);
        }
        if ($list['documents'] === []) {
            throw new ReportException('empty_selection', 'Filtru neodpovídá žádný doklad s částkou k doložení.', 422);
        }
        return $list;
    }

    /**
     * Úhrady dokladů soupisky a u volby dokladů o úhradě i jejich soubory.
     *
     * @param array<string,mixed> $list
     * @param array<string,mixed> $access
     * @return array{columns:list<array<string,mixed>>, rows:list<array<string,mixed>>, sources:array<int,array<string,array<string,mixed>>>}
     *         `sources` = index řádku soupisky (od 0) → zdroje jeho úhrad
     */
    private function payments(int $supplierId, ?int $userId, array $list, array $access, bool $withFiles, bool $readFiles): array
    {
        $payments = $this->payments->build($supplierId, $list['documents'], $access, (string) ($list['entity']['name'] ?? ''));
        $sources = [];
        if ($withFiles) {
            $files = $this->paymentFiles->forRows($supplierId, $userId, $payments['rows'], $access, $readFiles);
            foreach ($payments['rows'] as $row) {
                if ($row['source'] !== null) {
                    $key = JournalDocumentPaymentFiles::rowKey($row);
                    $sources[$row['index'] - 1][$key] = $files[$key];
                }
            }
        }
        return $payments + ['sources' => $sources];
    }

    /**
     * Soubory a stav podkladu ke každému řádku soupisky. Všechna data jedním dotazem
     * na druh zdroje (žádný dotaz na doklad).
     *
     * @param list<array<string,mixed>> $documents řádky soupisky
     * @param array<string,mixed> $access
     * @return list<array<string,mixed>>
     */
    private function collect(int $supplierId, ?int $userId, array $documents, array $access, bool $readFiles = false): array
    {
        $idsByKind = [];
        $entryIds = [];
        $itemIds = [];
        // Doklad ze společné alokace: podklady nese i jeho původní zápis, který ve výběru být nemusí.
        $documents = array_map(static fn (array $doc): array => ['entry_ids' => array_values(array_unique(
            [...$doc['entry_ids'], ...($doc['origin_entry_ids'] ?? [])]))] + $doc, $documents);
        foreach ($documents as $doc) {
            $idsByKind[(string) $doc['doc_kind']][] = (int) $doc['doc_id'];
            array_push($entryIds, ...$doc['entry_ids']);
            // Dokumenty položky založené ze zůstatku zápisu patří k řádku toho zápisu.
            array_push($itemIds, ...array_keys($doc['origin_items'] ?? []));
        }
        $itemIds = array_values(array_unique([...$itemIds, ...($idsByKind['other_item'] ?? [])]));
        $entryIds = array_values(array_unique($entryIds));

        $purchase = $this->purchaseOriginals($supplierId, $idsByKind['purchase_invoice'] ?? []);
        $issued = $this->issuedOriginals($supplierId, $idsByKind['invoice'] ?? []);
        $viewer = ($access['documents'] ?? false)
            ? DocumentViewerContext::fromJobParams((array) ($access['viewer'] ?? []), $userId)
            : DocumentViewerContext::companyOnly();
        $dms = [];
        // Po dávkách jako ostatní dotazy balíčku (zápisů s řetězci oprav může být několik tisíc).
        foreach ([...self::ENTITY_TYPES, 'entry' => 'journal_entry'] as $kind => $entityType) {
            foreach (array_chunk(match ($kind) {
                'entry'      => $entryIds,
                'other_item' => $itemIds,
                default      => $idsByKind[$kind] ?? [],
            }, 500) as $chunk) {
                foreach ($this->documents->listByEntities($supplierId, $entityType, $chunk, $viewer) as $row) {
                    $dms[$kind][$row['entity_id']][] = $row;
                }
            }
        }
        // Doklad o platbě se připojuje k pohybu; řádek karty, mezd nebo výplaty GoPay na něj vede přes svůj zdroj.
        $movements = $this->paymentFiles->movements($supplierId, $idsByKind);
        $movementIds = array_values(array_unique(array_merge(...array_map(array_values(...), array_values($movements)))));
        foreach (array_chunk($movementIds, 500) as $chunk) {
            foreach ($this->documents->listByEntities($supplierId, 'bank_transaction', $chunk, $viewer) as $row) {
                $dms['movement'][$row['entity_id']][] = $row;
            }
        }
        // Dokument připojený k položce vydá i sekce Dokumenty jen s právem k položkám. Balíček řekne jen to, že je
        // podklad nepřístupný, stejně jako u ostatních druhů dokladů; název neuvede.
        $hiddenItems = [];
        if (!($access['other_items'] ?? false)) {
            $hiddenItems = $dms['other_item'] ?? [];
            unset($dms['other_item']);
        }
        $documentIds = [];
        foreach ($dms as $byEntity) {
            foreach ($byEntity as $rows) {
                foreach ($rows as $row) {
                    $documentIds[] = (int) $row['id'];
                }
            }
        }
        $documentFiles = ($access['documents'] ?? false) ? $this->documentFiles->listActiveByDocuments($supplierId, $documentIds) : [];
        $attachments = $this->paymentFiles->journalAttachments($supplierId, $entryIds);
        $invoiceAttachments = $this->invoiceAttachments($supplierId, $idsByKind['invoice'] ?? []);
        // Řádek, který je sám platbou. Zápis platby bez vazby na pohyb (převod, zrušené zaúčtování) je v soupisce
        // samostatný zápis; pozná se podle svého druhu.
        $entrySources = $this->paymentFiles->entrySources($supplierId, $idsByKind['entry'] ?? []);
        $payments = [];
        $paidBy = [];
        $goPay = [];
        foreach ($documents as $i => $doc) {
            $source = (string) ($doc['doc_kind'] === 'entry' ? $entrySources[(int) $doc['doc_id']] ?? '' : $doc['doc_kind']);
            $goPay[$i] = $source === 'gopay';
            $right = JournalDocumentPaymentFiles::rightForSource($source);
            if ($right !== null) {
                $isBank = $doc['doc_kind'] === 'bank';
                $tx = $isBank ? (int) $doc['doc_id'] : $movements[$doc['doc_kind']][(int) $doc['doc_id']] ?? 0;
                $paidBy[$i] = $doc['doc_kind'] === 'cash' ? ['cash', (int) $doc['doc_id']] : ['bank', $tx];
                $ofMovement = array_map(static fn (array $f): array => $f + ['movement' => $tx], JournalDocumentPaymentFiles::candidates(
                    $dms[$isBank ? 'bank' : 'movement'][$tx] ?? [], $documentFiles, [], $right, $access));
                [$own, $allocation] = self::splitAllocation($doc);
                $ofRow = JournalDocumentPaymentFiles::candidates(self::linkedDocuments($isBank ? ['doc_kind' => ''] + $own : $own, $dms), $documentFiles, [], $right, $access);
                $ofEntries = static fn (array $part): array => array_merge(...array_map(static fn (int $entryId): array => $attachments[$entryId] ?? [], $part['entry_ids']));
                $payments[$i] = [...($isBank ? [...$ofMovement, ...$ofRow] : [...$ofRow, ...$ofMovement]),
                    ...JournalDocumentPaymentFiles::candidates([], [], $ofEntries($own), $right, $access),
                    ...array_map(static fn (array $f): array => $f + ['allocation' => true], JournalDocumentPaymentFiles::candidates(
                        self::linkedDocuments($allocation, $dms), $documentFiles, $ofEntries($allocation), $right, $access))];
            }
        }
        $payments = $payments !== [] ? $this->paymentFiles->select($supplierId, $payments, null, $readFiles) : [];
        $shares = [];
        foreach (['bank', 'cash'] as $channel) {
            $shares[$channel] = $this->paymentFiles->sharedPayments($supplierId, $channel,
                array_values(array_filter(array_map(static fn (array $p): int => $p[0] === $channel ? $p[1] : 0, $paidBy))));
        }
        // Složky a stavy se řídí jen platbou za víc dokladů, neúplné spárování mění pouze kontrolní seznam.
        $shared = self::shareMovementFiles($payments, array_filter($shares['bank'], static fn (array $s): bool => $s['count'] > 1));

        $items = [];
        $sharedOwner = [];
        foreach ($documents as $i => $doc) {
            $kind = (string) $doc['doc_kind'];
            $id = (int) $doc['doc_id'];
            $files = [];
            $fileMissing = false;
            $seen = [];
            $ofEntry = [];
            // O souborech řádku, který je sám platbou, rozhoduje JournalDocumentPaymentFiles::select().
            $payment = $payments[$i] ?? null;

            $original = match ($kind) {
                'purchase_invoice' => $purchase[$id] ?? null,
                'invoice'          => ($issued[$id] ?? null) ?: null,
                default            => null,
            };
            $linked = $payment === null ? self::linkedDocuments($doc, $dms) : [];
            foreach ($payment['files'] ?? [] as $file) {
                if (!isset($seen[$file['sha256']])) {
                    $seen[$file['sha256']] = count($files);
                    $files[] = $file;
                } elseif (isset($file['movement'])) {
                    // Vlastní příloha řádku je zároveň potvrzením pohybu.
                    $files[$seen[$file['sha256']]]['movement'] = $file['movement'];
                }
            }
            $denied = $payment['denied'] ?? false;
            $allocationDenied = $payment['allocation_denied'] ?? false;
            [$own, $allocation] = self::splitAllocation($doc);
            if ($original !== null) {
                $allowed = (bool) ($access[$kind === 'invoice' ? 'invoices' : 'purchase_invoices'] ?? false);
                if (!$allowed) {
                    $denied = true;
                } else {
                    // Starší originál bez uloženého otisku: otisk se dopočítá jen tehdy, když je
                    // v Dokumentech soubor stejné velikosti (možná duplicita), ne u každého dokladu.
                    if ($readFiles && $original['sha256'] === '' && $original['path'] !== null && $original['size'] > 0) {
                        foreach ($linked as $row) {
                            if ((int) $row['size_bytes'] === $original['size']) {
                                $original['sha256'] = (string) (hash_file('sha256', $original['path']) ?: '');
                                break;
                            }
                        }
                    }
                    $files[] = ['kind' => 'original', 'path' => $original['path'], 'name' => $original['name'],
                        'size' => $original['size'], 'sha256' => $original['sha256'], 'entity_id' => $id];
                    // Originál, jehož soubor v archivu chybí, nesmí jako „duplicita“ vyřadit
                    // stejný obsah uložený v Dokumentech.
                    if ($original['sha256'] !== '' && $original['path'] !== null) {
                        $seen[$original['sha256']] = true;
                    }
                }
            }

            if ($linked !== [] && !($access['documents'] ?? false)) {
                // Nepřístupný dokument alokace neznamená, že má řádek nepřístupný originál.
                $denied = $denied || self::linkedDocuments($own, $dms) !== [];
                $allocationDenied = self::linkedDocuments($allocation, $dms) !== [];
            } else {
                foreach ($linked as $row) {
                    // Hlavní soubor dokumentu a jeho další soubory (přílohy, odpojený podpis).
                    $candidates = [['sha256' => $row['sha256'], 'filename' => $row['filename'],
                        'original_name' => $row['original_name'], 'size_bytes' => $row['size_bytes']]];
                    array_push($candidates, ...($documentFiles[(int) $row['id']] ?? []));
                    foreach ($candidates as $file) {
                        if ($file['sha256'] === '' || isset($seen[$file['sha256']])) {
                            continue;
                        }
                        $seen[$file['sha256']] = true;
                        $files[] = ['kind' => 'document', 'document_id' => $row['id'],
                            'name' => $file['original_name'] ?? $row['original_name'],
                            'size' => $file['size_bytes'], 'sha256' => $file['sha256'], 'filename' => $file['filename'], 'part' => $row['part'] ?? false];
                    }
                }
            }
            // Přílohy vydané faktury (např. výkaz práce) patří k faktuře: stejné právo jako originál.
            if ($kind === 'invoice' && ($invoiceAttachments[$id] ?? []) !== []) {
                if (!($access['invoices'] ?? false)) {
                    $denied = true;
                } else {
                    foreach ($invoiceAttachments[$id] as $row) {
                        if (isset($seen[$row['sha256']])) {
                            continue;
                        }
                        $seen[$row['sha256']] = true;
                        $files[] = ['kind' => 'invoice_attachment', 'entity_id' => $id, 'name' => $row['original_name'],
                            'size' => $row['size_bytes'], 'sha256' => $row['sha256'], 'filename' => $row['filename']];
                    }
                }
            }
            foreach ($payment === null ? $doc['entry_ids'] : [] as $entryId) {
                foreach ($attachments[$entryId] ?? [] as $row) {
                    $ofEntry[$row['sha256']] = true;
                    if (isset($seen[$row['sha256']])) {
                        continue;
                    }
                    $seen[$row['sha256']] = true;
                    $files[] = ['kind' => 'journal_attachment', 'name' => $row['original_name'], 'size' => $row['size_bytes'],
                        'sha256' => $row['sha256'], 'filename' => $row['filename']];
                }
            }
            // Dokument, který přišel i přes zápis položky, nepřístupný není.
            $hidden = array_merge([], ...array_map(static fn (int $item): array => $hiddenItems[$item] ?? [], $kind === 'other_item' ? [$id] : array_keys($doc['origin_items'] ?? [])));
            if (array_any($hidden, static fn (array $row): bool => !isset($seen[$row['sha256']]))) {
                $denied = true;
            }
            // Stejný soubor přiložený i k zápisu je podklad zápisu.
            $files = array_map(static fn (array $f): array => isset($ofEntry[$f['sha256']]) ? ['part' => false] + $f : $f, $files);
            // Soubor jen od zápisu společné alokace (výpočet klíče) patří všem jejím dokladům, originálem žádného není.
            // V balíčku je jednou u prvního z nich, ostatní na něj odkazují; jinak by se velikost násobila počtem dokladů.
            $allocationSha = [];
            $sharedIn = [];
            if (($doc['allocation_entry_ids'] ?? []) !== []) {
                $hashes = static fn (array $part): array => array_column([...array_merge(...array_map(static fn (int $entryId): array => $attachments[$entryId] ?? [], $part['entry_ids'])),
                    ...array_merge(...array_map(static fn (array $row): array => [$row, ...($documentFiles[(int) $row['id']] ?? [])], self::linkedDocuments($part, $dms)))], 'sha256', 'sha256');
                // Obsah originálu dokladu je originál, i když jeho soubor přišel jen od alokace.
                // Soubor bankovního pohybu patří řádku platby, i když je připojený také k zápisu alokace.
                $allocationSha = array_diff_key($hashes($allocation), [$original['sha256'] ?? '' => true], $hashes($own),
                    $hashes(['doc_kind' => 'movement', 'doc_id' => $movements[$kind][$id] ?? 0, 'entry_ids' => []]));
            }
            $present = array_values(array_filter($files, static fn (array $f): bool => !($f['kind'] === 'original' && $f['path'] === null)));
            $presentSha = array_fill_keys(array_column($present, 'sha256'), true);
            foreach ($files as $file) {
                // Chybějící soubor originálu nevadí, když stejný obsah přišel z Dokumentů.
                if ($file['kind'] === 'original' && $file['path'] === null
                    && ($file['sha256'] === '' || !isset($presentSha[$file['sha256']]))) {
                    $fileMissing = true;
                }
            }

            foreach ($present as $f => $file) {
                if ($file['kind'] === 'original' || !isset($allocationSha[$file['sha256']])) {
                    continue;
                }
                $owner = $sharedOwner[$file['sha256']] ??= $i + 1;
                if ($owner === $i + 1) {
                    $present[$f]['shared'] = true;
                } else {
                    $sharedIn[$file['sha256']] = $owner;
                    unset($present[$f]);
                }
            }
            $present = array_values($present);

            $accountingType = self::ACCOUNTING_DOCUMENT_TYPES[$kind] ?? null;
            // Příloha vydané faktury (výkaz práce) ani společný podklad alokace originálem dokladu není.
            $originals = array_filter($present, static fn (array $f): bool => $f['kind'] !== 'invoice_attachment' && !($f['shared'] ?? false));
            $partOnly = $originals !== [] && array_all($originals, static fn (array $f): bool => $f['part'] ?? false);
            $status = match (true) {
                $originals !== [] && !$partOnly                  => self::STATUS_ATTACHED,
                $fileMissing                                     => self::STATUS_FILE_MISSING,
                ($shared[$i]['holder'] ?? $i) !== $i             => self::STATUS_SHARED,
                // Originálem faktury vystavené v aplikaci je aplikace; nepřístupné přílohy uvede poznámka.
                // Smazaná faktura (zápisy zůstaly její skupině) v evidenci není, nevystavuje ji aplikace.
                $kind === 'invoice' && ($issued[$id] ?? null) === false => self::STATUS_ISSUED_IN_APP,
                $denied                                          => self::STATUS_DENIED,
                default                                          => self::STATUS_MISSING,
            };
            $items[] = [
                'index'      => $i + 1,
                'folder'     => self::folderName($i + 1, $doc),
                'doc_kind'   => $kind,
                'doc_id'     => $id,
                'our_no'     => (string) ($doc['our_no'] ?? ''),
                'files'      => $present,
                'status'     => $status,
                'partly_denied' => ($denied || $allocationDenied) && $status !== self::STATUS_DENIED,
                'file_missing'  => $fileMissing,
                'shared_in'     => $sharedIn,
                'statement'     => !$goPay[$i] && ($kind === 'bank' || ($payment['statement'] ?? false)),
                'gopay'         => $goPay[$i],
                'shared'        => $shared[$i] ?? null,
                // Zápis jedné výplaty patří jen jí; zápis pohybu, karty i pokladního dokladu je celá platba.
                'payment_itself' => $kind !== 'payroll_payment',
                'shared_payment' => isset($paidBy[$i]) ? $shares[$paidBy[$i][0]][$paidBy[$i][1]] ?? null : null,
                'accounting_document' => $accountingType !== null && in_array($accountingType, (array) ($access['accounting_document'] ?? []), true)
                    ? $accountingType : null,
                'accounting_document_unavailable' => $accountingType === null,
            ];
        }
        return $items;
    }

    /**
     * Řádek soupisky rozdělený na vlastní část a na zápisy společné alokace, jejichž soubory patří všem dokladům alokace.
     *
     * @param array<string,mixed> $doc
     * @return array{0:array<string,mixed>, 1:array<string,mixed>}
     */
    private static function splitAllocation(array $doc): array
    {
        $ids = $doc['allocation_entry_ids'] ?? [];
        // Samostatný zápis alokace je v řádku dokladem i alokací; svoje soubory má jen jako alokace.
        return [$ids === [] ? $doc : ['entry_ids' => array_values(array_diff($doc['entry_ids'], $ids))] + ($doc['doc_kind'] === 'entry' ? ['doc_kind' => ''] : []) + $doc,
            ['doc_kind' => '', 'doc_id' => 0, 'entry_ids' => $ids]];
    }

    /**
     * Dokumenty připojené k dokladu řádku a k jeho zápisům.
     *
     * @param array<string,mixed> $doc řádek soupisky
     * @param array<string, array<int, list<array<string,mixed>>>> $dms druh → ID dokladu nebo zápisu → dokumenty
     * @return list<array<string,mixed>>
     */
    private static function linkedDocuments(array $doc, array $dms): array
    {
        $linked = $dms[$doc['doc_kind']][(int) $doc['doc_id']] ?? [];
        foreach ($doc['entry_ids'] as $entryId) {
            array_push($linked, ...($dms['entry'][$entryId] ?? []));
        }
        // Podklad položky, která kryje jen část zápisu, zápis nedokládá; je poslední, aby stejný soubor
        // připojený i k zápisu samotnému zůstal podkladem zápisu.
        $origins = $doc['origin_items'] ?? [];
        arsort($origins);
        foreach ($origins as $itemId => $whole) {
            array_push($linked, ...array_map(static fn (array $row): array => $row + ['part' => !$whole], $dms['other_item'][$itemId] ?? []));
        }
        return $linked;
    }

    /**
     * Soubory společného bankovního pohybu jen jednou: jeden pohyb může mít v soupisce víc vlastních řádků
     * (hromadná výplata mezd má řádek za každý závazek) a potvrzení by se do ZIPu uložilo tolikrát, kolik jich je.
     * Soubor dostane první řádek pohybu v balíčku, ostatní na něj odkážou. Rozhoduje se až po právech, proto
     * se o společném souboru nedozví nikdo, kdo ho sám nesmí dostat.
     *
     * @param array<int,array<string,mixed>> $payments řádek → výsledek {@see JournalDocumentPaymentFiles::select()}, soubory ostatních řádků se odeberou
     * @param array<int, array{count:int, payroll:bool, partial:bool}> $shares pohyby společné pro víc dokladů ({@see JournalDocumentPaymentFiles::sharedPayments()})
     * @return array<int, array{holder:int, shas:list<string>, count:int, payroll:bool}> řádek → řádek se souborem a počet výplat pohybu, bez hromadné výplaty počet řádků
     */
    private static function shareMovementFiles(array &$payments, array $shares): array
    {
        $byMovement = [];
        foreach ($payments as $i => $payment) {
            foreach ($payment['files'] as $file) {
                if (isset($file['movement'])) {
                    $byMovement[$file['movement']][$i][] = (string) $file['sha256'];
                }
            }
        }
        $out = [];
        foreach ($byMovement as $tx => $rows) {
            // Platba kartou má víc řádků, ale je jedna; počet výplat zná jen evidence mezd.
            $payroll = $shares[$tx]['payroll'] ?? false;
            $count = $payroll ? $shares[$tx]['count'] : count($rows);
            $holder = array_key_first($rows);
            foreach ($count > 1 ? $rows : [] as $i => $shas) {
                $out[$i] = ['holder' => $holder, 'shas' => $shas, 'count' => $count, 'payroll' => $payroll];
                if ($i !== $holder) {
                    $payments[$i]['files'] = array_values(array_filter($payments[$i]['files'], static fn (array $f): bool => !isset($f['movement'])));
                }
            }
        }
        return $out;
    }

    /**
     * Uložené originály přijatých faktur (`pdf_path`).
     *
     * @param list<int> $ids
     * @return array<int, array{path:?string, name:string, size:int, sha256:string}>
     */
    private function purchaseOriginals(int $supplierId, array $ids): array
    {
        $out = [];
        foreach ($this->rowsByIds($supplierId, 'purchase_invoices', 'pdf_path, pdf_original_name, pdf_size_bytes, pdf_hash, vendor_invoice_number', $ids) as $row) {
            if ((string) ($row['pdf_path'] ?? '') === '') {
                continue;
            }
            $path = $this->purchaseArchive->resolveAbsolutePath((string) $row['pdf_path']);
            $out[(int) $row['id']] = [
                'path'   => $path,
                'name'   => (string) ($row['pdf_original_name'] ?: ('faktura-' . ($row['vendor_invoice_number'] ?: $row['id']) . '.pdf')),
                'size'   => (int) ($row['pdf_size_bytes'] ?: ($path !== null ? (int) @filesize($path) : 0)),
                'sha256' => (string) ($row['pdf_hash'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Uložené originály vydaných faktur (převzaté z jiného systému, `imported_pdf_path`);
     * převzatá faktura bez PDF má hodnotu null (originál chybí, nebyla vystavena v aplikaci),
     * faktura vystavená v aplikaci false. Smazaná faktura v mapě není.
     *
     * @param list<int> $ids
     * @return array<int, array{path:?string, name:string, size:int, sha256:string}|null|false>
     */
    private function issuedOriginals(int $supplierId, array $ids): array
    {
        $out = [];
        // Převzatá = import dávkou, iDoklad/Fakturoid nebo převod z účetního programu (TakenOverRecord).
        $takenOver = '(t.import_batch_id IS NOT NULL OR t.idoklad_id IS NOT NULL OR t.fakturoid_id IS NOT NULL OR '
            . TakenOverRecord::documentSql(TakenOverRecord::INVOICE, 't') . ') AS taken_over';
        foreach ($this->rowsByIds($supplierId, 'invoices', 't.imported_pdf_path, t.imported_pdf_original_name, t.imported_pdf_size_bytes, t.imported_pdf_hash, ' . $takenOver, $ids) as $row) {
            if ((string) ($row['imported_pdf_path'] ?? '') === '') {
                // Převzatá faktura bez PDF nebyla vystavena v aplikaci: originál chybí.
                $out[(int) $row['id']] = (int) $row['taken_over'] === 1 ? null : false;
                continue;
            }
            $path = $this->issuedArchive->resolveAbsolutePath((string) $row['imported_pdf_path']);
            $out[(int) $row['id']] = [
                'path'   => $path,
                'name'   => (string) ($row['imported_pdf_original_name'] ?: ('faktura-' . $row['id'] . '.pdf')),
                'size'   => (int) ($row['imported_pdf_size_bytes'] ?: ($path !== null ? (int) @filesize($path) : 0)),
                'sha256' => (string) ($row['imported_pdf_hash'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Přílohy vydaných faktur; tabulka nemá supplier_id, firma se ověří přes fakturu.
     *
     * @param list<int> $invoiceIds
     * @return array<int, list<array<string,mixed>>>
     */
    private function invoiceAttachments(int $supplierId, array $invoiceIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($invoiceIds)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT a.invoice_id, a.sha256, a.filename, a.original_name, a.size_bytes
                   FROM invoice_attachments a
                   JOIN invoices i ON i.id = a.invoice_id AND i.supplier_id = ?
                  WHERE a.invoice_id IN ({$in}) ORDER BY a.invoice_id, a.uploaded_at, a.id"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[(int) $row['invoice_id']][] = $row;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    private function rowsByIds(int $supplierId, string $table, string $columns, array $ids): array
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare("SELECT t.id, {$columns} FROM {$table} t WHERE t.supplier_id = ? AND t.id IN ({$in})");
            $stmt->execute([$supplierId, ...$chunk]);
            array_push($rows, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        return $rows;
    }

    /**
     * Worker: sestaví ZIP z aktuálních dat a uloží ho jako výsledek úlohy.
     *
     * @param ?\Closure(string):void $onStep volá se po zabalení dokladů ('packed'), před skládáním
     *        sloučeného PDF ('merging') a po něm ('merged') a po uložení ZIPu ('saved'); jen pro testy souběhu se zrušením nebo smazáním úlohy
     * @param int $heartbeatSeconds interval tepu během skládání PDF a ukládání ZIPu (test ho zkracuje na 0)
     */
    public function run(int $jobId, int $maxBytes = self::MAX_BYTES, ?\Closure $onStep = null, int $heartbeatSeconds = self::HEARTBEAT_SECONDS): void
    {
        $job = $this->jobs->findById($jobId);
        if ($job === null || $job['source'] !== self::SOURCE) return;
        if (!$this->jobs->markRunning($jobId)) return;

        $supplierId = (int) $job['supplier_id'];
        $userId = (int) $job['created_by'] ?: null;
        $params = (array) ($job['params'] ?? []);
        $withPayments = (bool) ($params['include_payments'] ?? false);
        $withMergedPdf = (bool) ($params['merged_pdf'] ?? false);
        // Starší úlohy údaj nemají, jsou z filtru Deníku.
        $funding = is_array($params['funding'] ?? null) ? $params['funding'] : null;
        $absPath = null;
        $zip = null;
        // Účetní doklady PDF jdou do ZIPu přes dočasné soubory: ZipArchive čte obsah až při
        // close(), takže addFromString by držel všechny vygenerované PDF v paměti workeru.
        // Leží v úložišti balíčků, aby je po pádu procesu uklidil RetainedExportCleaner.
        $tempFiles = [];
        try {
            $this->jobs->updateProgress($jobId, ['current_step' => 'Výběr dokladů…']);
            try {
                if ($funding !== null) {
                    $this->fundingSource->assertStillAllowed($supplierId, $userId, (array) ($params['access'] ?? []));
                }
                $plan = $this->prepare($supplierId, $userId, (array) ($params['query'] ?? []), (array) ($params['access'] ?? []),
                    isset($params['prepared_by']) ? (string) $params['prepared_by'] : null, self::MAX_DOCUMENTS, $maxBytes, true, $withPayments, $funding);
            } catch (ReportException $e) {
                $this->jobs->markFailed($jobId, $e->getMessage());
                $this->logFinished($jobId, $userId, $supplierId, 'failed', ['error' => $e->errorCode]);
                return;
            }
            $items = $plan['items'];
            $list = $plan['list'];
            $payments = $plan['payments'];
            /** @var array<int,string> $cashPrints pokladní doklad → jeho PDF (hradí-li víc dokladů, skládá se jednou) */
            $cashPrints = [];
            $paymentEntries = [];

            $relDir = 'sup-' . $supplierId;
            $absDir = $this->storageBaseDir() . DIRECTORY_SEPARATOR . $relDir;
            if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
                throw new \RuntimeException('Nelze vytvořit úložiště balíčků.');
            }
            $fileName = self::zipName($list);
            // Náhodná část: id úlohy je jedinečné jen v jedné databázi, úložiště může být sdílené.
            $stored = $jobId . '-' . bin2hex(random_bytes(4)) . '-' . $fileName;
            $relPath = $relDir . '/' . $stored;
            $absPath = $absDir . DIRECTORY_SEPARATOR . $stored;
            $zip = new ZipArchive();
            if ($zip->open($absPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Nelze vytvořit ZIP.');
            }
            $this->jobs->updateProgress($jobId, ['total_items' => count($items), 'current_step' => 'Balím podklady…']);

            // Životnost úlohy i během závěrečného zápisu ZIPu (komprese běží až v close()):
            // bez ní by úlohu delší než STALE_MINUTES ukončil reaper jako neaktivní.
            $lastBeat = time();
            $zip->registerProgressCallback(0.05, function () use ($jobId, &$lastBeat, $heartbeatSeconds): void {
                if (time() - $lastBeat >= $heartbeatSeconds) {
                    $lastBeat = time();
                    $this->jobs->touch($jobId);
                }
            });

            $added = 0;
            $sources = [];
            $bytes = 0;
            $failedDocuments = [];
            // Co se do ZIPu opravdu uložilo; jen z toho vzniká sloučené PDF.
            $packedFiles = [];
            foreach ($items as $n => $item) {
                if ($n % self::CANCEL_CHECK_EVERY === 0 && !$this->stillWanted($jobId)) {
                    $this->abandon($zip, $absPath, $jobId, $userId, $supplierId);
                    return;
                }
                // Soubor pojmenovaný jako podsložka by po rozbalení na Windows kolidoval.
                $used = $withPayments ? [rtrim(self::PAYMENTS_FOLDER, '/') => true] : [];
                $names = [];
                $partAdded = false;
                foreach ($item['files'] as $file) {
                    $source = $this->sourcePath($supplierId, $file);
                    if ($source === null) {
                        $items[$n]['file_missing'] = true;
                        if ($file['shared'] ?? false) {
                            $items[$n]['shared_missing'][$file['sha256']] = true;
                        }
                        continue;
                    }
                    $entry = $item['folder'] . '/' . self::uniqueName(self::fileName((string) $file['name']), $used);
                    if ($zip->addFile($source, $entry)) {
                        $sources[] = $source;
                        $added++;
                        $bytes += (int) (@filesize($source) ?: 0);
                        $names[] = basename($entry);
                        $packedFiles[$n][] = ['path' => $source, 'entry' => $entry];
                        $packedShas[$n][(string) $file['sha256']] = true;
                        if ($file['part'] ?? false) {
                            $partAdded = true;
                        } elseif ($file['kind'] !== 'invoice_attachment' && !($file['shared'] ?? false)) {
                            $items[$n]['original_added'] = true;
                            // Vlastní příloha výplaty nese jen ji, soubor pohybu celou platbu.
                            if ($item['payment_itself'] || isset($file['movement'])) {
                                $items[$n]['payment_file_added'] = true;
                            }
                        }
                    }
                }
                if ($item['accounting_document'] !== null) {
                    try {
                        $pdf = $this->accountingDocumentPdf->render(
                            $this->accountingDocuments->build($supplierId, $item['accounting_document'], (int) $item['doc_id']),
                        );
                        $entry = $item['folder'] . '/' . self::uniqueName('ucetni-doklad.pdf', $used);
                        $tmp = self::tempFile($absDir, $pdf, $tempFiles);
                        $zip->addFile($tmp, $entry);
                        // Ve sloučeném PDF je účetní doklad před originály.
                        $packedFiles[$n] = [['path' => $tmp, 'entry' => $entry], ...($packedFiles[$n] ?? [])];
                        $added++;
                        $bytes += strlen($pdf);
                        $names[] = basename($entry);
                    } catch (\Throwable $e) {
                        $failedDocuments[] = $item['index'];
                        $items[$n]['accounting_document_failed'] = true;
                    }
                }
                // „Originál přiložen“ jen tehdy, když ve složce opravdu je některý z originálů,
                // ne jen vygenerovaný účetní doklad.
                if ($item['status'] === self::STATUS_ATTACHED && !($items[$n]['original_added'] ?? false)) {
                    $items[$n]['status'] = self::STATUS_FILE_MISSING;
                }
                $items[$n]['part_only'] = $partAdded && !($items[$n]['original_added'] ?? false);
                $items[$n]['names'] = $names;
                // Společný soubor pohybu platí, jen když se u prvního řádku opravdu uložil; jinak o něm řádek mlčí.
                if ($item['shared'] !== null) {
                    $lost = array_diff($item['shared']['shas'], array_keys($packedShas[$item['shared']['holder']] ?? []));
                    $items[$n]['file_missing'] = $items[$n]['file_missing'] || $lost !== [];
                    if (count($lost) === count($item['shared']['shas'])) {
                        $items[$n]['shared'] = null;
                        if ($item['status'] === self::STATUS_SHARED) {
                            $items[$n]['status'] = self::STATUS_FILE_MISSING;
                        }
                    } elseif ($items[$n]['status'] === self::STATUS_FILE_MISSING) {
                        // Vlastní soubor řádku se ztratil, platbu dál dokládá společný.
                        $items[$n]['status'] = self::STATUS_SHARED;
                    }
                }
                $packedFiles[$n] ??= [];
                foreach ($this->packPaymentFiles($zip, $supplierId, $item['folder'], $payments['sources'][$n] ?? [], $absDir, $cashPrints, $tempFiles, $paymentEntries) as $key => $packed) {
                    array_push($packedFiles[$n], ...$packed['files']);
                    unset($packed['files']);
                    $payments['sources'][$n][$key] += $packed;
                    foreach ($packed['added'] as $source) {
                        $sources[] = $source;
                        $added++;
                        $bytes += (int) (@filesize($source) ?: 0);
                    }
                    if ($packed['print_failed'] && !in_array($item['index'], $failedDocuments, true)) {
                        $failedDocuments[] = $item['index'];
                    }
                }
                if ($bytes > $maxBytes) {
                    if ($funding !== null) {
                        throw FundingDocumentPackageSource::tooLarge(self::megabytes($maxBytes), true);
                    }
                    throw new ReportException('too_large', sprintf(
                        'Balíček přesáhl %d MB i s účetními ' . ($withPayments ? 'a pokladními ' : '') . 'doklady. Zúžte filtr a připravte víc menších balíčků.',
                        self::megabytes($maxBytes)), 422);
                }
                $this->jobs->updateProgress($jobId, ['processed' => $n + 1, 'created_count' => $added]);
            }

            $items = self::withMissingShared($items);

            if ($onStep !== null) {
                $onStep('packed');
            }
            if (!$this->stillWanted($jobId)) {
                $this->abandon($zip, $absPath, $jobId, $userId, $supplierId);
                return;
            }

            if ($withPayments) {
                $payments = self::withPaymentFiles($payments, $items);
            }
            foreach ($payments['columns'] as $n => $column) {
                // Uhrazený doklad, kterému jen chybí soubor v úložišti, má v kontrolním seznamu vlastní řádek.
                $items[$n]['payment_missing'] = $column['evidence'] === JournalDocumentPaymentsService::EVIDENCE_MISSING && !($column['files']['settled'] ?? false);
                $items[$n]['payment_denied'] = $column['evidence'] === JournalDocumentPaymentsService::DENIED;
                $items[$n]['payment_files'] = $column['files'] ?? [];
            }
            $list['package'] = [
                'rows'      => array_map(fn (array $item, array $column): array => [
                    'folder' => match (true) {
                        $item['names'] !== [] || (($item['payment_files']['packed'] ?? false) && $item['payment_files']['folder'] === null) => $item['folder'] . '/',
                        $item['status'] === self::STATUS_SHARED => $items[$item['shared']['holder']]['folder'] . '/',
                        ($item['payment_files']['folder'] ?? null) !== null => $item['payment_files']['folder'],
                        default => null,
                    },
                    'status' => $this->statusText($item, $items),
                ] + $column, $items, $payments['columns']),
                'payments'  => $payments['rows'],
                'payment_files' => $withPayments,
                'checklist' => self::checklist($list, $items, (array) ($params['access'] ?? []), $withPayments),
            ];
            $mergedPdfError = null;
            if ($withMergedPdf) {
                $this->jobs->updateProgress($jobId, ['current_step' => self::STEP_MERGED_PDF]);
                $lastCheck = microtime(true);
                $alive = function () use ($jobId, &$lastCheck, &$lastBeat, $heartbeatSeconds): bool {
                    if (microtime(true) - $lastCheck < min(self::ALIVE_CHECK_SECONDS, $heartbeatSeconds)) {
                        return true;
                    }
                    if (time() - $lastBeat >= $heartbeatSeconds) {
                        $lastBeat = time();
                        $this->jobs->touch($jobId);
                    }
                    $wanted = $this->stillWanted($jobId);
                    $lastCheck = microtime(true);
                    return $wanted;
                };
                if ($onStep !== null) {
                    $onStep('merging');
                }
                $merged = null;
                try {
                    $merged = $this->mergedPdf->build($list, $items, $packedFiles, $absDir, $bytes, $maxBytes, $alive);
                    array_push($tempFiles, ...array_column($merged['parts'], 'path'));
                    foreach ($merged['parts'] as $part) {
                        if (!$zip->addFile($part['path'], $part['name'])) {
                            throw new \RuntimeException('Sloučené PDF nejde přidat do ZIPu.');
                        }
                        // Obsah PDF už komprimovaný je.
                        $zip->setCompressionName($part['name'], ZipArchive::CM_STORE);
                    }
                    $added += count($merged['parts']);
                    array_push($list['package']['checklist'], ...$merged['checklist']);
                } catch (\Throwable $e) {
                    // Doplněk pro tisk: jakákoli jeho chyba nechá balíček bez PDF, ne bez dokladů.
                    if (!$e instanceof DocumentMergeException) {
                        $e = new DocumentMergeException(DocumentMergeException::FAILED, 'Sloučené PDF se nepodařilo vytvořit.', $e);
                    }
                    foreach ($merged['parts'] ?? [] as $part) {
                        $zip->deleteName($part['name']);
                        // Místo na disku potřebuje ZIP, který se teprve uloží.
                        @unlink($part['path']);
                    }
                    $tempFiles = array_values(array_diff($tempFiles, array_column($merged['parts'] ?? [], 'path')));
                    if ($e->reason === DocumentMergeException::CANCELLED) {
                        $this->abandon($zip, $absPath, $jobId, $userId, $supplierId);
                        return;
                    }
                    $mergedPdfError = $e->getMessage();
                    $list['package']['checklist'][] = [$mergedPdfError . ' Soubory dokladů v balíčku jsou.', 1, ''];
                    if ($e->getPrevious() !== null) {
                        $this->jobs->appendLog($jobId, 'Sloučené PDF: ' . $e->getPrevious()->getMessage());
                    }
                }
                if ($onStep !== null) {
                    $onStep('merged');
                }
                if (!$this->stillWanted($jobId)) {
                    $this->abandon($zip, $absPath, $jobId, $userId, $supplierId);
                    return;
                }
                $this->jobs->updateProgress($jobId, ['current_step' => 'Ukládám balíček…']);
            }
            $sheet = $this->xlsx->journalDocumentList($list);
            $zip->addFromString('soupiska.xlsx', $sheet['bytes']);
            if (!@$zip->close()) {
                // ZipArchive čte zdrojové soubory až teď: zmizel-li mezitím některý (kolega smazal
                // dokument), uživatel dostane srozumitelný důvod, ne obecnou chybu. Jinak jde o chybu
                // ukládání (místo na disku, práva), kterou s technickým detailem zapíše obecná větev.
                // Po neúspěšném close() je objekt neplatný a znovu se zavírat nesmí.
                $status = $zip->getStatusString();
                $zip = null;
                $vanished = array_filter([...$sources, ...$tempFiles], static fn (string $f): bool => !is_file($f));
                if ($vanished === []) {
                    throw new \RuntimeException('ZIP se nepodařilo uložit: ' . $status);
                }
                $this->jobs->appendLog($jobId, 'ZIP se nepodařilo uložit: ' . $status);
                throw new ReportException('source_changed',
                    'Některý soubor podkladů se během přípravy smazal nebo změnil. Připravte balíček znovu.', 409);
            }
            $zip = null;
            if ($onStep !== null) {
                $onStep('saved');
            }
            // Úlohu mohl během ukládání někdo zrušit nebo smazat: soubor pak nesmí zůstat.
            if (!$this->stillWanted($jobId)) {
                $this->abandon(null, $absPath, $jobId, $userId, $supplierId);
                return;
            }

            $size = (int) (@filesize($absPath) ?: 0);
            $this->jobs->setResult($jobId, $relPath, $fileName, $size, 'application/zip');
            $this->jobs->updateProgress($jobId, ['processed' => count($items), 'created_count' => $added,
                'failed_count' => count($failedDocuments), 'current_step' => 'Hotovo']);
            $this->jobs->appendLog($jobId, 'Balíček dokončen: ' . count($items) . ' dokladů, ' . $added . ' souborů.');
            if ($mergedPdfError !== null) {
                $this->jobs->setReport($jobId, ['merged_pdf_error' => $mergedPdfError]);
                $this->jobs->appendLog($jobId, $mergedPdfError);
            }
            if ($failedDocuments !== []) {
                $this->jobs->appendLog($jobId, ($withPayments ? 'Účetní nebo pokladní' : 'Účetní') . ' doklad PDF se nepodařilo vytvořit u řádků soupisky: ' . implode(', ', $failedDocuments) . '.');
            }
            if ($failedDocuments !== [] || $mergedPdfError !== null) {
                $this->jobs->markCompletedWithWarnings($jobId);
            } else {
                $this->jobs->markCompleted($jobId);
            }
            $this->logFinished($jobId, $userId, $supplierId, 'completed', ['documents' => count($items), 'files' => $added, 'size_bytes' => $size]
                + ($withMergedPdf ? ['merged_pdf' => $mergedPdfError === null] : []));
        } catch (\Throwable $e) {
            if ($zip instanceof ZipArchive) {
                self::discard($zip);
            }
            if ($absPath !== null && is_file($absPath)) {
                @unlink($absPath);
            }
            // Uživatel vidí jen srozumitelnou hlášku; technický detail (SQL, cesty) patří do protokolu úlohy.
            $message = $e instanceof ReportException
                ? $e->getMessage()
                : 'Balíček se nepodařilo sestavit. Zkuste to znovu, případně kontaktujte správce.';
            if (!$e instanceof ReportException) {
                $this->jobs->appendLog($jobId, 'Chyba: ' . get_class($e) . ': ' . $e->getMessage());
                error_log('[journal_document_package] job ' . $jobId . ': ' . $e->getMessage());
            }
            $this->jobs->markFailed($jobId, $message);
            $this->logFinished($jobId, $userId, $supplierId, 'failed',
                ['error' => $e instanceof ReportException ? $e->errorCode : get_class($e)]);
        } finally {
            foreach ($tempFiles as $tmp) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Zabalí doklady o úhradě jednoho řádku soupisky do jeho podsložky. Stejný obsah z víc zdrojů
     * (pohyb i jeho zápis) je v balíčku jednou a dokládá všechny řádky, které ho mají. Uložil-li ho už dřívější
     * řádek soupisky, nese řádek místo názvu celou cestu k němu.
     *
     * @param array<string,array<string,mixed>> $sources zdroje úhrad ({@see JournalDocumentPaymentFiles::forRows()})
     * @param array<int,string> $cashPrints
     * @param list<string> $tempFiles
     * @param array<string,string> $stored otisk → cesta souboru, který už v balíčku je
     * @return array<string, array{added:list<string>, files:list<array{path:string, entry:string}>, names:list<string>, proof:bool, missing:bool, print_failed:bool}>
     *         `files` = soubory přidané do ZIPu, u uložených dřív jejich cesta
     */
    private function packPaymentFiles(ZipArchive $zip, int $supplierId, string $folder, array $sources, string $absDir, array &$cashPrints, array &$tempFiles, array &$stored = []): array
    {
        $out = [];
        $used = [];
        $bySha = [];
        $prints = [];
        $add = static function (string $path, string $name) use ($zip, $folder, &$used): ?string {
            $entry = self::uniqueName(self::fileName($name, self::FILE_NAME_MAX - strlen(self::PAYMENTS_FOLDER)), $used);
            return $zip->addFile($path, $folder . '/' . self::PAYMENTS_FOLDER . $entry) ? $entry : null;
        };
        foreach ($sources as $key => $source) {
            $out[$key] = ['added' => [], 'files' => [], 'names' => [], 'proof' => false, 'missing' => false, 'print_failed' => false];
            foreach ($source['files'] as $file) {
                $sha = (string) $file['sha256'];
                if (!isset($bySha[$sha]) && isset($stored[$sha]) && ($path = $this->sourcePath($supplierId, $file)) !== null) {
                    $bySha[$sha] = $stored[$sha];
                    $out[$key]['files'][] = ['path' => $path, 'entry' => $stored[$sha]];
                }
                if (!isset($bySha[$sha]) && ($path = $this->sourcePath($supplierId, $file)) !== null && ($name = $add($path, (string) $file['name'])) !== null) {
                    $bySha[$sha] = $name;
                    $stored[$sha] = $folder . '/' . self::PAYMENTS_FOLDER . $name;
                    $out[$key]['added'][] = $path;
                    $out[$key]['files'][] = ['path' => $path, 'entry' => $folder . '/' . self::PAYMENTS_FOLDER . $name];
                }
            }
            if ($source['print']) {
                try {
                    $id = (int) $source['id'];
                    if (!isset($cashPrints[$id])) {
                        $data = $this->cashDocuments->pdfData($supplierId, $id);
                        // Stornovaný doklad by PDF vydalo také, úhradu ale už nedokládá.
                        if ($data['document']['status'] !== 'posted') {
                            throw new \RuntimeException('Pokladní doklad se během přípravy změnil.');
                        }
                        $cashPrints[$id] = self::tempFile($absDir, $this->cashDocumentPdf->render($data), $tempFiles);
                    }
                    // Jeden pokladní doklad může v témže řádku soupisky hradit víc položek.
                    if (($name = $prints[$id] ?? null) === null && ($name = $add($cashPrints[$id], 'pokladni-doklad.pdf')) !== null) {
                        $prints[$id] = $name;
                        $out[$key]['added'][] = $cashPrints[$id];
                        $out[$key]['files'][] = ['path' => $cashPrints[$id], 'entry' => $folder . '/' . self::PAYMENTS_FOLDER . $name];
                    }
                    if ($name !== null) {
                        $out[$key]['names'][] = $name;
                    }
                } catch (\Throwable $e) {
                    $out[$key]['print_failed'] = true;
                }
            }
        }
        // Až po zabalení všech: soubor chybějící v jednom úložišti může ležet v druhém.
        foreach ($sources as $key => $source) {
            foreach ($source['files'] as $file) {
                $name = $bySha[(string) $file['sha256']] ?? null;
                if ($name === null) {
                    $out[$key]['missing'] = true;
                    continue;
                }
                // Nahraný soubor úhradu dokládá u banky i pokladny stejně; PDF pokladního dokladu z aplikace ne.
                $out[$key]['proof'] = true;
                if (!in_array($name, $out[$key]['names'], true)) {
                    $out[$key]['names'][] = $name;
                }
            }
        }
        return $out;
    }

    /**
     * Doložení úhrady podle zabalených souborů. „Přiložený doklad“ jen tehdy, když ho má každý řádek úhrady.
     * Co chybí v samotné úhradě („Chybí podklad“, stornovaný doklad), soubory nemění.
     *
     * @param array<string,mixed> $payments ({@see payments()}, zdroje doplněné o výsledek {@see packPaymentFiles()})
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private static function withPaymentFiles(array $payments, array $items): array
    {
        $byItem = [];
        $shared = [];
        $partial = [];
        foreach ($payments['rows'] as $i => $row) {
            $n = $row['index'] - 1;
            $file = $row['source'] !== null ? $payments['sources'][$n][JournalDocumentPaymentFiles::rowKey($row)] : null;
            $byItem[$n][] = $file;
            $names = $file['names'] ?? [];
            // Přiložený soubor platby, která hradí víc dokladů, může nést údaje jiných osob.
            $shared[$n] = ($shared[$n] ?? false) || ($names !== [] && ($row['shared'] ?? false));
            $partial[$n] = ($partial[$n] ?? false) || ($names !== [] && ($row['partial'] ?? false));
            $payments['rows'][$i]['files'] = $names !== [] ? self::cellList($names) : null;
            $payments['rows'][$i]['files_folder'] = self::paymentsFolder($names) ?? $items[$n]['folder'] . '/' . self::PAYMENTS_FOLDER;
            if ($file === null) {
                continue;
            }
            foreach ([
                'soubor dokladu o úhradě chybí v úložišti'               => $file['missing'],
                'doklad o úhradě nepřístupný (chybí oprávnění)'          => $file['denied'],
                'soubor u úhrady je originál přijaté faktury, úhradu nedokládá' => $file['original'],
                'soubor u úhrady je podklad samotné položky, úhradu nedokládá' => $file['own'],
                'PDF výpisu z banky ani vyúčtování GoPay se nepřikládá'   => $file['statement'],
                'PDF pokladního dokladu se nepodařilo vytvořit'           => $file['print_failed'],
            ] as $note => $applies) {
                if ($applies) {
                    $payments['rows'][$i]['notes'][] = $note;
                }
            }
        }
        foreach ($byItem as $n => $files) {
            $any = static fn (string $key): bool => array_any($files, static fn (?array $f): bool => (bool) ($f[$key] ?? false));
            $names = array_merge(...array_map(static fn (?array $f): array => $f['names'] ?? [], $files));
            $payments['columns'][$n]['files'] = ['packed' => $names !== [], 'folder' => self::paymentsFolder($names),
                'missing' => $any('missing'), 'denied' => $any('denied'), 'print_failed' => $any('print_failed'), 'shared' => $shared[$n], 'partial' => $partial[$n],
                'settled' => $payments['columns'][$n]['evidence'] === JournalDocumentPaymentsService::EVIDENCE_SUMMARY];
            if (!$payments['columns'][$n]['files']['settled']) {
                continue;
            }
            $payments['columns'][$n]['evidence'] = match (true) {
                $any('missing') => JournalDocumentPaymentsService::EVIDENCE_MISSING,
                array_all($files, static fn (?array $f): bool => (bool) ($f['proof'] ?? false)) => JournalDocumentPaymentsService::EVIDENCE_ATTACHED,
                default => JournalDocumentPaymentsService::EVIDENCE_SUMMARY
                    . ($any('proof') ? '; doklad přiložen jen k části úhrad' : '')
                    . ($any('denied') ? '; doklad o úhradě nepřístupný' : ''),
            };
        }
        return $payments;
    }

    /**
     * Složka jiného řádku, když jsou všechny soubory úhrad uložené u něj; null = aspoň jeden je ve složce dokladu.
     *
     * @param list<string> $names názvy ve složce dokladu nebo celé cesty
     */
    private static function paymentsFolder(array $names): ?string
    {
        return $names !== [] && array_all($names, static fn (string $name): bool => str_contains($name, '/')) ? dirname($names[0]) . '/' : null;
    }

    /** @param list<string> $tempFiles */
    private static function tempFile(string $dir, string $bytes, array &$tempFiles): string
    {
        $tmp = tempnam($dir, 'jdp_');
        if ($tmp !== false) {
            $tempFiles[] = $tmp;
        }
        if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
            throw new \RuntimeException('Dočasný soubor vygenerovaného PDF nelze uložit.');
        }
        return $tmp;
    }

    /** Úloha pořád běží a nikdo ji nezrušil ani nesmazal (ani reaper jako neaktivní). */
    private function stillWanted(int $jobId): bool
    {
        $job = $this->jobs->findById($jobId);
        return $job !== null && $job['status'] === 'running' && !$job['cancel_requested'];
    }

    /**
     * Zavře rozpracovaný ZIP bez zápisu: libzip by při close() teprve teď zkomprimoval a zapsal
     * všechny přidané soubory (až stovky MB), které se hned potom mažou.
     */
    public static function discard(ZipArchive $zip): void
    {
        $zip->registerProgressCallback(1.0, static fn () => null);
        $zip->unchangeAll();
        @$zip->close();
    }

    /** Zahodí rozpracovaný ZIP; existující úlohu označí jako zrušenou. */
    private function abandon(?ZipArchive $zip, string $absPath, int $jobId, ?int $userId, int $supplierId): void
    {
        if ($zip !== null) {
            self::discard($zip);
        }
        if (is_file($absPath)) {
            @unlink($absPath);
        }
        $job = $this->jobs->findById($jobId);
        if ($job !== null && $job['status'] === 'running') {
            $this->jobs->markCancelled($jobId);
        }
        // Úlohu mohl ukončit i reaper (failed) nebo ji autor smazal: protokol zapíše skutečný konec.
        $status = $job === null ? 'deleted' : ($job['status'] === 'running' ? 'cancelled' : (string) $job['status']);
        $this->logFinished($jobId, $userId, $supplierId, $status, []);
    }

    /** Absolutní kořen úložiště balíčků. */
    public function storageBaseDir(): string
    {
        return self::storageBase();
    }

    /** Kořen úložiště balíčků; volá ho i úklid cronem (RetainedExportCleaner). */
    public static function storageBase(): string
    {
        return RuntimePaths::storage(self::STORAGE_DIR);
    }

    /**
     * Hotový ZIP úlohy, jen pokud leží pod kořenem úložiště (porovnání bez ohledu na
     * velikost písmen kvůli Windows).
     */
    public function resultFile(string $relative): ?string
    {
        if ($relative === '') {
            return null;
        }
        $base = realpath($this->storageBaseDir());
        $abs = realpath($this->storageBaseDir() . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative));
        if ($base === false || $abs === false || !is_file($abs)
            || !str_starts_with(strtolower($abs), strtolower($base) . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $abs;
    }

    /**
     * Zdrojový soubor na disku, jen pokud leží pod svým kořenem úložiště.
     *
     * @param array<string,mixed> $file
     */
    private function sourcePath(int $supplierId, array $file): ?string
    {
        return match ($file['kind']) {
            'original'           => is_string($file['path']) && is_file($file['path']) ? $file['path'] : null,
            'document'           => self::inside(
                $this->documentStorage->pathFor($supplierId, (string) $file['sha256'], (string) $file['filename']),
                DocumentStorage::baseDir($supplierId),
            ),
            'invoice_attachment' => self::inside(
                InvoiceAttachmentRepository::dirFor($supplierId, (int) $file['entity_id']) . '/' . (string) $file['filename'],
                InvoiceAttachmentRepository::dirFor($supplierId, (int) $file['entity_id']),
            ),
            'journal_attachment' => self::inside(
                $this->journalStorage->pathFor($supplierId, (string) $file['sha256'], (string) $file['filename']),
                JournalAttachmentStorage::baseDir($supplierId),
            ),
            default              => null,
        };
    }

    private static function inside(string $path, string $base): ?string
    {
        $real = realpath($path);
        $baseReal = realpath($base);
        if ($real === false || $baseReal === false || !is_file($real)) {
            return null;
        }
        $r = strtolower(str_replace('\\', '/', $real));
        $b = rtrim(strtolower(str_replace('\\', '/', $baseReal)), '/');
        return str_starts_with($r, $b . '/') ? $real : null;
    }

    /**
     * Chybí-li v úložišti společný podklad alokace, platí to i pro řádky, které na něj jen odkazují; odkaz na soubor, který v balíčku není, jim nezůstane.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private static function withMissingShared(array $items): array
    {
        $missing = array_replace(...array_column($items, 'shared_missing'), ...[[]]);
        foreach ($items as $n => $item) {
            if (array_intersect_key($item['shared_in'], $missing) !== []) {
                $items[$n]['file_missing'] = true;
                $items[$n]['shared_in'] = array_diff_key($item['shared_in'], $missing);
            }
        }
        return $items;
    }

    /**
     * @param array<string,mixed> $item
     * @param list<array<string,mixed>> $items
     */
    private function statusText(array $item, array $items): string
    {
        $text = self::STATUS_LABELS[$item['status']];
        $extra = [];
        if (($item['names'] ?? []) !== []) {
            $extra[] = self::cellList($item['names']);
        }
        if ($item['shared'] !== null && $item['status'] !== self::STATUS_FILE_MISSING) {
            $holder = $items[$item['shared']['holder']];
            $extra[] = ($item['shared']['payroll'] ? 'potvrzení společné pro víc výplat a odvodů (' : 'soubor společný pro víc řádků soupisky (') . $item['shared']['count'] . ')'
                . ($holder['index'] !== $item['index'] ? ' je ve složce ' . $holder['folder'] : '');
        }
        if ($item['part_only'] ?? false) {
            $extra[] = 'přiložený podklad patří ostatní položce, ne celému zápisu';
        }
        if ($item['partly_denied']) {
            $extra[] = 'část podkladů nepřístupná (chybí oprávnění)';
        }
        if ($item['file_missing'] && $item['status'] !== self::STATUS_FILE_MISSING) {
            $extra[] = 'část souborů chybí v úložišti';
        }
        if (($item['shared_in'] ?? []) !== []) {
            $extra[] = 'společný podklad alokace je u řádku ' . implode(', ', array_unique($item['shared_in']));
        }
        if ($item['accounting_document_failed'] ?? false) {
            $extra[] = 'účetní doklad PDF se nepodařilo vytvořit';
        }
        return $text . ($extra !== [] ? ' — ' . implode('; ', $extra) : '');
    }

    /**
     * Kontrolní seznam balíčku: co v něm chybí nebo co ověřit ručně.
     *
     * @param array<string,mixed> $list
     * @param list<array<string,mixed>> $items
     * @param array<string,mixed> $access
     * @param bool $withPayments balíček přikládá doklady o úhradě
     * @return list<array{0:string, 1:int, 2:string}> [kontrola, počet, doklady]
     */
    public static function checklist(array $list, array $items, array $access, bool $withPayments = false): array
    {
        $funding = $list['funding'] ?? null;
        $groups = [
            'missing'       => ['Doklady bez originálu v evidenci', []],
            'denied'        => ['Originál nepřístupný (chybí oprávnění k dokumentům, fakturám, ostatním položkám, bance nebo pokladně)', []],
            'partly_denied' => ['Část podkladů nepřístupná (chybí oprávnění)', []],
            // Originál i jiný podklad (příloha faktury nebo zápisu); který, uvádí stav řádku v soupisce.
            'file_missing'  => ['Soubor podkladu chybí v úložišti (evidence ho uvádí, na disku není)', []],
            'issued'        => ['Vystavené faktury bez přiloženého originálu (doklad je vystavený v aplikaci)', []],
            'bank'          => ['Bankovní pohyby: výpis z banky se nepřikládá (obsahuje i jiné pohyby), doložte potvrzením o platbě', []],
            'gopay'         => ['Pohyby GoPay: vyúčtování se nepřikládá (obsahuje i jiné pohyby), doložte jiným dokladem k platbě nebo poplatku', []],
            'shared'        => ['Soubor k platbě společné pro víc dokladů nebo výplat (před předáním balíčku ho zkontrolujte, může obsahovat údaje jiných osob)', []],
            'partial'       => ['Soubor k platbě, která není spárovaná celá (potvrzení může nést i jiné platby a údaje jiných osob, před předáním balíčku ho zkontrolujte)', []],
            'payment'       => ['Úhrada bez podkladu (doklad neuhrazený nebo úhrada v evidenci chybí či není úplná, viz sloupec „Úhrada“ soupisky)', []],
            'payment_denied' => ['Úhrada nehodnocena (chybí oprávnění k přijatým fakturám nebo ostatním pohledávkám a závazkům)', []],
            ...($withPayments ? [
                'pf_missing'      => ['Soubor dokladu o úhradě chybí v úložišti (evidence ho uvádí, na disku není)', []],
                'pf_denied'       => ['Doklad o úhradě nepřístupný (chybí oprávnění k dokumentům, bance nebo pokladně)', []],
                'pf_print_failed' => ['PDF pokladního dokladu se nepodařilo vytvořit', []],
            ] : []),
            'no_ad'         => ['Druh dokladu bez účetního dokladu PDF (účetní doklad má jen přijatá faktura, pokladní a interní doklad a ostatní položka)', []],
            'ad_denied'     => ['Účetní doklad PDF nepřiložen (chybí oprávnění k agendě dokladu)', []],
            'ad_failed'     => ['Účetní doklad PDF se nepodařilo vytvořit', []],
            ...($funding !== null ? [
                'review'   => [$funding['separate_review'] ? 'Náklady zdroje ke kontrole (do částky K doložení se nepočítají, důvod uvádí sloupec „K ověření“)'
                    : 'Použití, jejichž posouzení už není aktuální', []],
                'no_entry' => ['Některý účetní zápis dokladu už v Deníku není (jeho přílohy přiložit nejde)', []],
            ] : []),
            'to_check'      => ['Doklady k ověření ve sloupci „K ověření“ soupisky', []],
        ];
        $withAccountingDocument = (array) ($access['accounting_document'] ?? []) !== [];
        foreach ($items as $i => $item) {
            $label = sprintf('%d %s', $item['index'], $item['our_no']);
            $add = static function (string $key) use (&$groups, $label): void {
                $groups[$key][1][] = trim($label);
            };
            match ($item['status']) {
                self::STATUS_MISSING       => $add('missing'),
                self::STATUS_DENIED        => $add('denied'),
                self::STATUS_FILE_MISSING  => $add('file_missing'),
                self::STATUS_ISSUED_IN_APP => $add('issued'),
                default                    => null,
            };
            if ($item['partly_denied']) $add('partly_denied');
            if ($item['file_missing'] && $item['status'] !== self::STATUS_FILE_MISSING) $add('file_missing');
            if ($item['statement']) $add('bank');
            if ($item['gopay'] ?? false) $add('gopay');
            // Řádek, který je sám společnou platbou, nebo doklad, ke kterému se přiložil soubor takové platby.
            $paymentFile = ($item['payment_file_added'] ?? false) || ($item['shared'] ?? null) !== null;
            $payment = $paymentFile ? $item['shared_payment'] ?? null : null;
            $files = $withPayments ? $item['payment_files'] ?? [] : [];
            if (($payment['count'] ?? 0) > 1 || ($files['shared'] ?? false)) {
                $add('shared');
            } elseif (($payment['partial'] ?? false) || ($files['partial'] ?? false)) {
                $add('partial');
            }
            if ($item['payment_missing'] ?? false) $add('payment');
            if ($item['payment_denied'] ?? false) $add('payment_denied');
            if ($withPayments) {
                foreach (['missing', 'denied', 'print_failed'] as $problem) {
                    if ($item['payment_files'][$problem] ?? false) $add('pf_' . $problem);
                }
            }
            if ($withAccountingDocument) {
                if ($item['accounting_document_unavailable']) {
                    $add('no_ad');
                } elseif ($item['accounting_document'] === null) {
                    $add('ad_denied');
                }
                if ($item['accounting_document_failed'] ?? false) $add('ad_failed');
            }
            if ($funding !== null) {
                if ($list['documents'][$i]['reasons'] !== []) $add('review');
                // Doklad může mít vedle smazaného zápisu i jiný platný. Důvod vazby `removed` nestačí,
                // znamená jen chybějící řádek a zápis mohl po přeúčtování zůstat. U společné alokace je díl
                // na jejím zápisu, chybět ale může původní zápis dokladu, který nese přílohy.
                $document = $list['documents'][$i];
                if ($document['entry_gone'] || ($document['allocation_source_missing'] ?? false) || ($document['allocation_origin_gone'] ?? false)) $add('no_entry');
            }
            if (($list['documents'][$i]['checks'] ?? []) !== []) $add('to_check');
        }
        $out = [];
        foreach ($groups as [$text, $docs]) {
            $out[] = [$text, count($docs), self::cellList($docs)];
        }
        if ($funding !== null) {
            return $out;
        }
        $drafts = (int) ($list['filters']['drafts_excluded'] ?? 0);
        $out[] = ['Nezaúčtované koncepty s dimenzí filtru (v balíčku nejsou, zaúčtujte je nebo ověřte)', $drafts, ''];
        return $out;
    }

    /** Buňka Excelu pojme nejvýš 32 767 znaků; delší výčet se zkrátí s počtem zbylých položek. */
    public const CELL_MAX = 32767;

    /** @param list<string> $parts */
    public static function cellList(array $parts): string
    {
        $text = '';
        $count = count($parts);
        foreach (array_values($parts) as $i => $part) {
            $next = $text === '' ? $part : $text . ', ' . $part;
            $rest = $count - $i - 1;
            // Místo na „… a další N“ musí zůstat, dokud nějaké položky zbývají.
            if (mb_strlen($next) + ($rest > 0 ? mb_strlen(' … a další ' . $rest) : 0) > self::CELL_MAX) {
                return $text . ' … a další ' . ($count - $i);
            }
            $text = $next;
        }
        return $text;
    }

    /** @param array<string,mixed> $doc řádek soupisky */
    private static function folderName(int $index, array $doc): string
    {
        $number = Slugifier::slug((string) ($doc['our_no'] ?? ''), '-', 'keep', self::FOLDER_NAME_MAX);
        return sprintf('%04d', $index) . ($number !== '' ? '-' . $number : '');
    }

    /** Bezpečný název souboru v ZIPu s příponou, zkrácený pro cesty Windows. */
    private static function fileName(string $name, int $max = self::FILE_NAME_MAX): string
    {
        $name = ExportFilename::sanitize(basename(str_replace('\\', '/', $name)), 'soubor');
        $name = trim($name, '.') ?: 'soubor';
        // Rezervované názvy Windows (CON, NUL, COM1… i s příponou) by se v Průzkumníku nerozbalily.
        if (preg_match('/^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\.|$)/i', $name) === 1) {
            $name = '_' . $name;
        }
        if (strlen($name) <= $max) {
            return $name;
        }
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $ext = $ext !== '' && strlen($ext) <= 10 ? '.' . $ext : '';
        return substr($name, 0, $max - strlen($ext)) . $ext;
    }

    /** @param array<string,bool> $used */
    private static function uniqueName(string $name, array &$used): string
    {
        $candidate = $name;
        $n = 1;
        while (isset($used[strtolower($candidate)])) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $candidate = pathinfo($name, PATHINFO_FILENAME) . '-' . (++$n) . ($ext !== '' ? '.' . $ext : '');
        }
        $used[strtolower($candidate)] = true;
        return $candidate;
    }

    /** @param array<string,mixed> $list soupiska */
    private static function zipName(array $list): string
    {
        if (isset($list['funding'])) {
            return 'podklady-' . Slugifier::slug((string) $list['funding']['title'], '-', 'lower', self::FOLDER_NAME_MAX, 'zdroj') . '-' . date('Y-m-d') . '.zip';
        }
        $filters = $list['filters'];
        return 'podklady-' . ((string) ($filters['date_from'] ?? '') ?: 'vse') . '_' . ((string) ($filters['date_to'] ?? '') ?: 'vse') . '.zip';
    }

    private static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1024 / 1024, 0, ',', ' ');
    }

    /** @param array<string,mixed> $extra */
    private function logFinished(int $jobId, ?int $userId, int $supplierId, string $status, array $extra): void
    {
        $this->logger->log('report.document_package_finished', $userId, 'import_job', $jobId,
            ['status' => $status] + $extra, null, null, $supplierId);
    }
}
