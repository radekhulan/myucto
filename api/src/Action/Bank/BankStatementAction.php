<?php

declare(strict_types=1);

namespace MyInvoice\Action\Bank;

use MyInvoice\Service\DocumentList\DocumentListInsights;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\Deletion\BankStatementDeletionGuard;
use MyInvoice\Repository\Deletion\ForeignKeyDeletionGuard;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Bank\GpcParser;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Bank\PurchasePaymentKinds;
use MyInvoice\Service\Bank\CreditRefundAllocation;
use MyInvoice\Service\Bank\PurchasePaymentMatchReader;
use MyInvoice\Service\Bank\StatementReconciliationConfirmation;
use MyInvoice\Service\Bank\StatementReconciliationException;
use MyInvoice\Service\Bank\StatementImporter;
use MyInvoice\Service\Bank\StatementProcessingState;
use MyInvoice\Service\Bank\StatementTransactionScope;
use MyInvoice\Service\Bank\StatementAccountLabel;
use MyInvoice\Service\Bank\BankNoticeLifecycle;
use MyInvoice\Service\Bank\BankPaymentCandidateScope;
use MyInvoice\Service\Bank\BankTransactionPostingScope;
use MyInvoice\Service\Bank\NonInvoiceBankTransactionScope;
use MyInvoice\Service\Bank\BankTransactionReleaseException;
use MyInvoice\Service\Bank\BankTransactionReleaseService;
use MyInvoice\Service\Invoice\InvoiceAlreadySettledException;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Invoice\RefundDocument;
use MyInvoice\Service\Bank\StatementMatcher;
use MyInvoice\Service\Bank\Match\MatchSuggestionException;
use MyInvoice\Service\Bank\Match\MatchSuggestionService;
use MyInvoice\Service\Bank\Match\SubsetSumSolver;
use MyInvoice\Service\Bank\OtherItemPaymentMatchReader;
use MyInvoice\Service\Bank\StatementScanner;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\System\ManagedModeGuard;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use MyInvoice\Support\Pagination;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Bank statement endpoints (M5b).
 *
 *   POST   /api/bank-statements/upload         multipart file=...
 *   POST   /api/bank-statements/upload-pdf     multipart file=... (banky bez GPC — Creditas)
 *   GET    /api/bank-statements                list
 *   GET    /api/bank-statements/{id}           detail (+ transactions)
 *   POST   /api/bank-transactions/{id}/match   { invoice_id }  manual match
 *   POST   /api/bank-transactions/{id}/ignore  mark as ignored
 *   POST   /api/bank-transactions/{id}/unmatch reset back to unmatched
 */
final class BankStatementAction
{
    /**
     * Atribut požadavku (ne pole těla, klient ho podvrhnout nemůže): režim dokladu po úhradě
     * zálohy pro ruční spárování 1:1, který přebije volbu firmy. Nastavuje ho jen serverový
     * kód, který doklad výslovně slibuje ({@see AdvancesFromPaymentsAction}).
     */
    public const PROFORMA_DOCUMENT_MODE = 'bank.match.proforma_document_mode';

    /**
     * Atribut požadavku: ruční spárování 1:1 nepošle děkovný e-mail za úhradu. Jen pro
     * serverový kód, který páruje historické platby hromadně ({@see AdvancesFromPaymentsAction});
     * ruční párování z UI posílá poděkování dál podle nastavení firmy.
     */
    public const SUPPRESS_PAYMENT_THANKS = 'bank.match.suppress_payment_thanks';

    /** Absolutní tolerance shody částky ve stejné měně (měna faktury). */
    private const CANDIDATE_AMOUNT_TOLERANCE = FxPaymentSettlement::AMOUNT_TOLERANCE;
    /** Okno ±N dní kolem data transakce (issue_date nebo due_date faktury). */
    private const CANDIDATE_DAY_WINDOW = 14;
    /** Fallback okno, když v CANDIDATE_DAY_WINDOW nic nesedí — širší rozsah + povolí
     *  i shodu bez převodu měny (viz searchMatchCandidates $allowRawAmountFallback). */
    private const CANDIDATE_FALLBACK_DAY_WINDOW = 90;

    /** Sloučená úhrada (split): výchozí okno ±N dní pro hledání kombinací (uživatel může rozšířit). */
    private const SPLIT_DAY_WINDOW = 7;
    /** Sloučená úhrada: horní mez KLADNÉHO okna, které smí uživatel zvolit. `window=0`
     *  znamená BEZ datového omezení — viz splitSuggestions(). */
    private const SPLIT_DAY_WINDOW_MAX = 60;
    /** Sloučená úhrada: max počet faktur v jedné kombinaci (omezení subset-sum). */
    private const SPLIT_MAX_INVOICES = 6;
    private const PAYOUT_MAX_INVOICES = 100;
    /** Sloučená úhrada: max velikost poolu faktur na klienta (omezení kombinatoriky). */
    private const SPLIT_POOL_PER_CLIENT = 14;
    /** Sloučená úhrada: max počet vrácených návrhů kombinací. */
    private const SPLIT_MAX_SUGGESTIONS = 8;

    /**
     * Podíl pohybů z importovaného PDF, které musí mít protějšek v už existujícím
     * výpisu, aby se PDF považovalo za jeho oficiální podobu a jen se přiložilo.
     * Nižší hodnota než 1.0 dává rezervu na pohyb, který GPC odfiltroval jako
     * duplicitní vůči překrývajícímu se výpisu; pod prahem se založí nový výpis.
     */
    private const PDF_ATTACH_MIN_COVERAGE = 0.8;

    /** Kolik PDF se nejvýš přečte při jednom zobrazení, viz {@see healPdfBalances()}. */
    private const PDF_BALANCE_HEAL_LIMIT = 5;

    public function __construct(
        private readonly Connection $db,
        private readonly StatementImporter $importer,
        private readonly StatementMatcher $matcher,
        private readonly StatementScanner $scanner,
        private readonly Config $config,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly InvoiceRepository $invoices,
        private readonly GpcParser $parser,
        private readonly \MyInvoice\Repository\PurchaseInvoiceRepository $purchaseRepo,
        private readonly \MyInvoice\Service\Invoice\PurchaseInvoiceCalculator $purCalc,
        private readonly \MyInvoice\Service\Mail\PaymentThanksMailer $paymentThanks,
        private readonly \MyInvoice\Service\Invoice\InvoicePaymentService $payments,
        // Vyžádání chybějících dokladů (Fáze F) — jedním klikem z nespárované transakce.
        private readonly \MyInvoice\Repository\DocumentRequestRepository $documentRequests,
        private readonly \MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry $pdfParsers,
        private readonly \MyInvoice\Repository\ClientBankAccountRepository $clientBankAccounts,
        // Automatizace (mini-epic): fakturační tenant / tax_evidence = no-op
        // přes gate uvnitř služby.
        private readonly \MyInvoice\Service\Accounting\Bank\BankPostingService $bankPosting,
        private readonly MatchSuggestionService $matchV2,
        // SEC-01: jediný zdroj pravdy o vlastnictví výpisu/transakce.
        private readonly \MyInvoice\Repository\BankStatementOwnershipResolver $ownership,
        // Cross-source dedup GPC ← e-mailové avízo — při importu ho volá
        // StatementImporter, tady ho potřebuje rematch pro už naimportované výpisy.
        private readonly \MyInvoice\Service\Bank\EmailNoticeReconciler $reconciler,
        // Registr cizích vazeb, které smazání výpisu blokují (mzdový modul váže
        // `payroll_payment_matches` na výpis i transakci přes RESTRICT).
        private readonly BankStatementDeletionGuard $deletionGuard,
        // H-02: skenování adresáře na serveru je ve spravované instalaci zamčené.
        private readonly ManagedModeGuard $managed,
        // Uvolnění pohybu (zrušení párování i smazání výpisu) — jediné místo.
        private readonly BankTransactionReleaseService $release,
        // Výpis kreditní karty z „Nahrát PDF" jde importem kreditních karet (úvěr 231.x).
        private readonly \MyInvoice\Service\Bank\CreditCard\CreditCardStatementImportService $creditCards,
        // Výpis k účtu jiné firmy, kam smí uživatel importovat banku, se naimportuje tam.
        private readonly \MyInvoice\Security\CrossSupplierAuthorization $crossSupplier,
        private readonly ClientBankAccess $clientAccess,
        private readonly \MyInvoice\Service\Bank\TransactionRematcher $rematcher,
        private readonly \MyInvoice\Service\Accounting\Dimension\DimensionService $dimensions,
        private readonly ?SubsetSumSolver $subsetSolver = null,
    ) {}

    /**
     * Atomický blok, který respektuje otevřenou transakci volajícího (savepoint).
     * Vrací true, když transakci založil sám.
     */
    private static function beginAtomic(\PDO $pdo, string $savepoint): bool
    {
        if ($pdo->inTransaction()) {
            $pdo->exec('SAVEPOINT ' . $savepoint);
            return false;
        }
        $pdo->beginTransaction();
        return true;
    }

    private static function commitAtomic(\PDO $pdo, bool $own, string $savepoint): void
    {
        if ($own) {
            $pdo->commit();
        } else {
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
    }

    private static function rollbackAtomic(
        \PDO $pdo,
        bool $own,
        string $savepoint,
        ?\Throwable $cause = null,
    ): void
    {
        if ($cause !== null && TransactionFailure::rollbackIfAborted($pdo, $cause)) {
            return;
        }
        if (!$pdo->inTransaction()) {
            return;
        }
        if ($own) {
            $pdo->rollBack();
            return;
        }
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
        $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
    }

    public function scan(Request $request, Response $response): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin.', 403);
        }
        // Zámek MUSÍ být tady, ne jen ve `scan_configured` pro UI: kdo endpoint
        // zavolá přímo, čte souborový systém mimo svou instanci.
        if (($locked = $this->managed->deny($response, ManagedModeGuard::CAPABILITY_FILESYSTEM_SCAN)) !== null) {
            return $locked;
        }
        $root = trim((string) $this->config->get('bank_import.scan_root', ''));
        if (!$this->scanConfigured()) {
            return Json::error($response, 'config_missing', 'cfg.bank_import.scan_root není nastaveno nebo adresář neexistuje.', 400);
        }
        $summary = $this->scanner->scan($root);
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.scanned', $user['id'] ?? null, null, null, $summary, $ip, $request->getHeaderLine('User-Agent'));
        return Json::ok($response, $summary);
    }

    /**
     * Je adresářové skenování bankovních výpisů nakonfigurované? (cfg.bank_import.scan_root
     * nastaveno na existující adresář). UI podle toho zobrazuje tlačítko „Skenovat adresář".
     */
    private function scanConfigured(): bool
    {
        // Ve spravované instalaci je adresářové skenování zamčené, takže se
        // tlačítko nesmí nabízet ani tehdy, když je cesta v cfg vyplněná.
        if ($this->managed->isLocked(ManagedModeGuard::CAPABILITY_FILESYSTEM_SCAN)) {
            return false;
        }
        $root = trim((string) $this->config->get('bank_import.scan_root', ''));
        return $root !== '' && is_dir($root);
    }

    public function upload(Request $request, Response $response): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
        }
        if (!ClientBankAccess::canImportStatement($request)) {
            return Json::error($response, 'forbidden', 'Import výpisu vyžaduje i oprávnění měnit úhrady vydaných a přijatých faktur.', 403);
        }

        try {
            $body = $request->getParsedBody();
            $rawConfirmations = is_array($body) ? ($body['reconciliation_confirmations'] ?? null) : null;
            if ($rawConfirmations !== null && !is_string($rawConfirmations)) {
                throw new \InvalidArgumentException('Neplatná potvrzení shod výpisu.');
            }
            $reconciliationConfirmations = StatementReconciliationConfirmation::parse(
                $rawConfirmations === null ? null : json_decode($rawConfirmations, true, 512, JSON_THROW_ON_ERROR)
            );
        } catch (\JsonException|\InvalidArgumentException) {
            return Json::error($response, 'validation_failed', 'Neplatná potvrzení shod výpisu.', 422);
        }

        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return Json::error($response, 'no_file', 'Soubor chybí.', 400);
        }

        // Limit velikosti — GPC výpisy bývají max stovky kB. 5 MiB je více než dost a chrání před DoS.
        // Pozn.: getSize() může být null (neznámá délka) → fallback na stream, a po
        // načtení ještě backstop přes strlen, aby null-size upload neprošel.
        $maxSize = 5 * 1024 * 1024;
        $declaredSize = $file->getSize() ?? $file->getStream()->getSize();
        if ($declaredSize !== null && $declaredSize > $maxSize) {
            return Json::error($response, 'file_too_large', 'Soubor je příliš velký (max 5 MiB).', 413);
        }

        // Whitelist přípon dle cfg.bank_import.allowed_exts
        $name = (string) $file->getClientFilename();
        $allowedExts = (array) $this->config->get('bank_import.allowed_exts', ['gpc', 'txt']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
            return Json::error($response, 'invalid_extension', 'Nepovolená přípona souboru. Povolené: ' . implode(', ', $allowedExts), 400);
        }

        $content = (string) $file->getStream()->getContents();
        if (strlen($content) > $maxSize) {
            return Json::error($response, 'file_too_large', 'Soubor je příliš velký (max 5 MiB).', 413);
        }
        if (strlen($content) < 50) {
            return Json::error($response, 'empty_file', 'Soubor je prázdný.', 400);
        }

        // MIME check — GPC/ABO je plain text, odmítneme cokoliv binárního.
        // PHP 8.5+ deprecates finfo_close() (resource je auto-freed), proto ho neuvádíme.
        if (function_exists('finfo_buffer')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = (string) finfo_buffer($finfo, $content);
                if ($mime !== '' && !str_starts_with($mime, 'text/') && $mime !== 'application/octet-stream') {
                    return Json::error($response, 'invalid_mime', 'Soubor není textový (detekováno: ' . $mime . ').', 400);
                }
            }
        }

        // MS-P2-1: parse hlavičku, ověř že account_number patří currencies aktuálního supplieru
        try {
            $parsed = $this->importer->withRegisteredAccountFormat($this->parser->parse($content));
        } catch (\Throwable $e) {
            return Json::error($response, 'parse_failed', 'Nelze parsovat: ' . $e->getMessage(), 400);
        }
        $resolved = $this->resolveTargetCurrency($request, (string) ($parsed['header']['account_number'] ?? ''));
        if ($resolved['error'] !== null) {
            return $resolved['error']($response);
        }

        try {
            $r = $this->importer->import(
                $content,
                $name,
                (int) ($user['id'] ?? 0),
                $resolved['currency_id'],
                $reconciliationConfirmations,
                $parsed,
                $this->ignoreDecision($request),
            );
        } catch (\MyInvoice\Service\Bank\IgnoreNoticeConfirmationRequired $e) {
            return Json::error($response, 'ignored_notices_confirmation', $e->getMessage(), 409, $e->preview);
        } catch (StatementReconciliationException $e) {
            return Json::error(
                $response,
                StatementReconciliationException::ERROR_CODE,
                $e->getMessage(),
                409,
                ['reconciliation_candidates' => $e->candidates],
            );
        } catch (\Throwable $e) {
            return Json::error($response, 'parse_failed', 'Nelze parsovat: ' . $e->getMessage(), 400);
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.statement_imported', $user['id'] ?? null, 'bank_statement', $r['statement_id'], $r + ['reconciliation_confirmation_count' => count($reconciliationConfirmations)], $ip, $request->getHeaderLine('User-Agent'), $resolved['supplier_id']);

        return Json::ok($response, $this->withTargetSupplier($request, $r, $resolved['supplier_id']));
    }

    /**
     * POST /api/bank-statements/upload-pdf  (multipart file=...)
     *
     * „Upload PDF" — pro banky bez GPC/ABO exportu (Creditas jako první). Text
     * extrahuje a rozparsuje {@see \MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry}
     * (bank-specifický parser dle rozpoznaného layoutu, se self-checkem proti hlavičkovým
     * součtům), persist stejnou cestou jako GPC import (dedupe, currency/account
     * resolution, matching — {@see \MyInvoice\Service\Bank\StatementImporter::importParsedPdf()}).
     */
    public function importPdf(Request $request, Response $response): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
        }
        if (!ClientBankAccess::canImportStatement($request)) {
            return Json::error($response, 'forbidden', 'Import výpisu vyžaduje i oprávnění měnit úhrady vydaných a přijatých faktur.', 403);
        }

        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return Json::error($response, 'no_file', 'Soubor chybí.', 400);
        }

        $maxSize = 5 * 1024 * 1024;
        $declaredSize = $file->getSize() ?? $file->getStream()->getSize();
        if ($declaredSize !== null && $declaredSize > $maxSize) {
            return Json::error($response, 'file_too_large', 'Soubor je příliš velký (max 5 MiB).', 413);
        }

        $name = (string) $file->getClientFilename();
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') {
            return Json::error($response, 'invalid_extension', 'Nepovolená přípona souboru. Povolené: pdf', 400);
        }

        $pdfBytes = (string) $file->getStream()->getContents();
        if (strlen($pdfBytes) > $maxSize) {
            return Json::error($response, 'file_too_large', 'Soubor je příliš velký (max 5 MiB).', 413);
        }
        if (!str_starts_with($pdfBytes, '%PDF')) {
            return Json::error($response, 'invalid_pdf', 'Soubor není platné PDF.', 400);
        }

        try {
            $parsed = $this->pdfParsers->parse($pdfBytes);
        } catch (\Throwable $e) {
            return Json::error($response, 'parse_failed', 'Nelze parsovat: ' . $e->getMessage(), 400);
        }

        // Kreditní karta není bankovní účet: úvěrový účet se zaeviduje firmě a účtuje se
        // na 231.x. Měnový účet (currency_id) se tu nevolí, kreditka v `currencies` není.
        if (\MyInvoice\Service\Bank\CreditCard\CreditCardStatementImportService::isCreditCardStatement($parsed)) {
            if (RequestAuthorization::isClientType($request)) {
                return Json::error($response, 'forbidden', 'Import kreditních karet vyžaduje účetní.', 403);
            }
            $current = SupplierGuard::currentId($request);
            $owner = $this->creditCards->ownerAmong($parsed, $current, array_values(array_filter(
                $this->crossSupplier->suppliersAllowing($request, ['bank.import']),
                static fn (int $id): bool => $id !== $current,
            )));
            try {
                $r = $this->creditCards->importParsed($owner, $parsed, $pdfBytes, $name, (int) ($user['id'] ?? 0));
            } catch (\MyInvoice\Service\Accounting\PostingException $e) {
                return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
            }
            $this->logger->log('bank.statement_pdf_imported', $user['id'] ?? null, 'bank_statement', $r['statement_id'], $r + ['parser' => $parsed['parser'] ?? null], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $owner);
            return Json::ok($response, $this->withTargetSupplier($request, $r, $owner));
        }

        $accountNumber = (string) ($parsed['header']['account_number'] ?? '');
        $resolved = $this->resolveTargetCurrency($request, $accountNumber);
        if ($resolved['error'] !== null) {
            return $resolved['error']($response);
        }

        // Firma, které účet výpisu patří — aktivní, nebo jiná, kam smí uživatel importovat.
        $sid = $resolved['supplier_id'];
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $pdfHash = hash('sha256', $pdfBytes);

        // Totéž PDF už u nějakého výpisu visí (naimportované i ručně přiložené) →
        // idempotentně vrať původní výpis místo druhé kopie.
        $existingPdfId = $this->statementWithPdfHash($pdfHash, $sid);
        if ($existingPdfId !== null) {
            $this->recordPdfBalances($existingPdfId, $parsed);
            return Json::ok($response, $this->withTargetSupplier($request, [
                'statement_id' => $existingPdfId,
                'transactions' => 0,
                'matched'      => 0,
                'duplicate'    => true,
            ], $sid));
        }

        // Týž výpis už je v systému z GPC/ABO — PDF je jen jeho oficiální podoba,
        // ne druhý výpis. Přiložíme ho k němu (transakce už tam jsou; zakládat je
        // znovu by navíc rozešlo párování mezi dva doklady téhož období).
        $dateWarnings = [];
        try {
            [$parsed, $dateWarnings] = $this->importer->alignPdfBookingDates($parsed, $resolved['currency_id'], $sid, (int) ($user['id'] ?? 0) ?: null);
            $target = $this->findStatementForPdfAttachment($sid, $parsed, $resolved['currency_id'], $accountNumber);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'statement_overlap', $e->getMessage(), 409);
        }
        if ($target !== null) {
            $this->attachParsedPdf($target, $parsed, $pdfBytes, $name, $pdfHash);

            $this->logger->log('bank.statement_pdf_attached', $user['id'] ?? null, 'bank_statement', $target, [
                'pdf_name' => $name,
                'size'     => strlen($pdfBytes),
                'parser'   => $parsed['parser'] ?? null,
            ], $ip, $request->getHeaderLine('User-Agent'), $sid);

            return Json::ok($response, $this->withTargetSupplier($request, [
                'statement_id'         => $target,
                'transactions'         => 0,
                'matched'              => 0,
                'duplicate'            => false,
                'attached_to_existing' => true,
                'pdf_name'             => $name,
                'warnings'             => $dateWarnings,
            ], $sid));
        }

        try {
            $r = $this->importer->importParsedPdf($parsed, $pdfBytes, $name, (int) ($user['id'] ?? 0), $resolved['currency_id'], $sid, $this->ignoreDecision($request));
        } catch (\MyInvoice\Service\Bank\IgnoreNoticeConfirmationRequired $e) {
            return Json::error($response, 'ignored_notices_confirmation', $e->getMessage(), 409, $e->preview);
        } catch (\Throwable $e) {
            return Json::error($response, 'parse_failed', 'Nelze parsovat: ' . $e->getMessage(), 400);
        }

        $r['warnings'] = [...$dateWarnings, ...($r['warnings'] ?? [])];
        $this->logger->log('bank.statement_pdf_imported', $user['id'] ?? null, 'bank_statement', $r['statement_id'], $r + ['parser' => $parsed['parser'] ?? null], $ip, $request->getHeaderLine('User-Agent'), $sid);

        return Json::ok($response, $this->withTargetSupplier($request, $r, $sid));
    }

    /** @param array{header:array<string,mixed>,transactions:list<array<string,mixed>>} $parsed */
    private function attachParsedPdf(int $target, array $parsed, string $pdfBytes, string $name, string $pdfHash): void
    {
        $this->db->pdo()->prepare(
            'UPDATE bank_statements
                SET pdf_content = ?, pdf_name = ?, pdf_hash = ?, pdf_size_bytes = ?, pdf_uploaded_at = NOW()
              WHERE id = ?'
        )->execute([$pdfBytes, $name, $pdfHash, strlen($pdfBytes), $target]);
        $this->recordPdfBalances($target, $parsed);
    }

    /**
     * Měsíc složený z bankovního feedu zůstatky nemá. PDF je údaj banky a parser je přečetl,
     * takže zapsané doloží vypočtený zůstatek a jsou kotvou dalšího měsíce. Bez nich výpočet
     * přiložené PDF odmítl jako neověřené (`balance_pdf_unverified`).
     *
     * @param array{header:array<string,mixed>,transactions:list<array<string,mixed>>} $parsed
     */
    private function recordPdfBalances(int $statementId, array $parsed): void
    {
        $previous = $parsed['header']['prev_balance'] ?? null;
        $current = $parsed['header']['curr_balance'] ?? null;
        if (!is_numeric($previous) || !is_numeric($current)) {
            return;
        }
        $this->db->pdo()->prepare(
            "UPDATE bank_statements SET prev_balance = ?, curr_balance = ?
              WHERE id = ? AND source = 'bank_api' AND file_content IS NULL AND curr_balance IS NULL"
        )->execute([$previous, $current, $statementId]);
    }

    /**
     * Dohledá zůstatky u měsíců, kde PDF visí, ale zůstatky z něj zapsané nejsou: PDF přiložené
     * ručně, nebo importem před touhle opravou. Bez toho by takový měsíc zůstal „Zůstatek nelze
     * bezpečně vypočítat" a opakovaný import by ho nespravil, dokud ho někdo nepošle znovu.
     *
     * Nečitelné PDF se zkouší znovu při každém zobrazení, proto strop na jeden požadavek.
     * Vlastní obsah PDF se ověří stejně jako při přiložení: účet a pokrytí pohybů.
     *
     * @param list<int> $statementIds
     */
    private function healPdfBalances(array $statementIds): void
    {
        if ($statementIds === []) {
            return;
        }
        $rows = $this->db->pdo()->query(
            "SELECT id, account_number, pdf_content FROM bank_statements
              WHERE id IN (" . implode(',', array_map('intval', $statementIds)) . ")
                AND source = 'bank_api' AND file_content IS NULL AND curr_balance IS NULL
                AND OCTET_LENGTH(pdf_content) > 0
              ORDER BY statement_date DESC LIMIT " . self::PDF_BALANCE_HEAL_LIMIT
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            try {
                $parsed = $this->pdfParsers->parse((string) $row['pdf_content']);
            } catch (\Throwable) {
                continue;
            }
            if (AccountNumberNormalizer::equals((string) ($parsed['header']['account_number'] ?? ''), (string) $row['account_number'])
                && $this->pdfCoversStatement((int) $row['id'], $parsed['transactions'])) {
                $this->recordPdfBalances((int) $row['id'], $parsed);
            }
        }
    }

    /**
     * ID výpisu, u kterého už tohle PDF visí (`pdf_hash` z importu i z ručního
     * přiložení, `file_hash` u výpisu vzniklého importem PDF). NULL = nikde.
     */
    private function statementWithPdfHash(string $pdfHash, int $sid): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT bs.id FROM bank_statements bs WHERE bs.pdf_hash = ? OR bs.file_hash = ? ORDER BY (' . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql() . ') DESC, bs.id'
        );
        $stmt->execute([$pdfHash, $pdfHash]);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            if ($this->ownership->statementOwned((int) $id, $sid)) {
                return (int) $id;
            }
        }
        return null;
    }

    /**
     * Existující výpis TÉHOŽ období, ke kterému PDF patří jako oficiální podoba —
     * typicky GPC/ABO stažené z banky, ke kterému uživatel dodatečně přetáhne PDF.
     * Bez tohohle by import PDF založil druhý výpis se stejnými pohyby (transakce
     * by se sice odfiltrovaly fingerprintem, ale zůstal by prázdný duplikát).
     *
     * Kandidát musí sedět na VŠECH úrovních — jinak radši založíme nový výpis:
     *   - vlastnictví (SEC-01), zdroj gpc/pdf (virtuální avízo-výpisy PDF nemají),
     *   - dosud bez přiloženého PDF (existující nikdy nepřepisujeme),
     *   - shoda čísla účtu a měny,
     *   - datum výpisu v okně ±10 dní (GPC i PDF datují koncem období), dolní mez
     *     nejvýš první pohyb PDF (měsíční výpis z feedu datuje posledním pohybem),
     *   - shoda čísla výpisu, pokud ho nesou obě strany (GPC „007" × PDF „7"),
     *   - a hlavně POKRYTÍ POHYBŮ: ≥ 80 % transakcí z PDF musí mít v kandidátovi
     *     protějšek na datum + částku. To je vlastní důkaz, že jde o tentýž výpis;
     *     hlavičková shoda sama by u banky s přeskakující numerací nestačila.
     * Nejednoznačnost (2+ kandidáti) = žádné přiložení.
     *
     * @param array{header:array,transactions:list<array>} $parsed
     */
    private function findStatementForPdfAttachment(int $sid, array $parsed, ?int $currencyId, string $accountNumber): ?int
    {
        $statementDate = (string) ($parsed['header']['statement_date'] ?? '');
        if ($accountNumber === '' || $statementDate === '') {
            return null;
        }

        $currencyCode = null;
        if ($currencyId !== null) {
            $cur = $this->db->pdo()->prepare('SELECT code FROM currencies WHERE id = ?');
            $cur->execute([$currencyId]);
            $currencyCode = ($cur->fetchColumn() ?: null);
        }

        // Okno se počítá od začátku období PDF, ne jen kolem jeho data: měsíční výpis
        // složený z bankovního feedu nese datum POSLEDNÍHO pohybu, takže u účtu, kde
        // se v druhé půlce měsíce nic nehnulo, leží o víc než deset dní před koncem
        // období PDF, a PDF by se místo přiložení naimportovalo jako druhý výpis.
        $periodStart = $statementDate;
        foreach ($parsed['transactions'] as $tx) {
            $posted = (string) ($tx['posted_at'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $posted) === 1 && $posted < $periodStart) {
                $periodStart = $posted;
            }
        }
        $candidates = $this->db->pdo()->prepare(
            "SELECT id, account_number, currency, statement_number, source
               FROM bank_statements bs
              WHERE source IN " . \MyInvoice\Service\Bank\BankStatementSource::sqlList() . "
                AND " . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql() . "
                AND (pdf_content IS NULL OR OCTET_LENGTH(pdf_content) = 0)
                AND statement_date BETWEEN LEAST(?, DATE_SUB(?, INTERVAL 10 DAY)) AND DATE_ADD(?, INTERVAL 10 DAY)
              ORDER BY id"
        );
        $candidates->execute([$periodStart, $statementDate, $statementDate]);

        $pdfNumber = ltrim(trim((string) ($parsed['header']['statement_number'] ?? '')), '0');
        $matches = [];
        $sources = [];
        foreach ($candidates->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!AccountNumberNormalizer::equals($accountNumber, (string) ($row['account_number'] ?? ''))) {
                continue;
            }
            $rowCurrency = trim((string) ($row['currency'] ?? ''));
            if ($currencyCode !== null && $rowCurrency !== '' && strtoupper($rowCurrency) !== strtoupper((string) $currencyCode)) {
                continue;
            }
            $rowNumber = ltrim(trim((string) ($row['statement_number'] ?? '')), '0');
            if ($pdfNumber !== '' && $rowNumber !== '' && $pdfNumber !== $rowNumber) {
                continue;
            }
            if (!$this->ownership->statementOwned((int) $row['id'], $sid)) {
                continue;
            }
            if (!$this->pdfCoversStatement((int) $row['id'], $parsed['transactions'])) {
                continue;
            }
            $matches[] = (int) $row['id'];
            $sources[(int) $row['id']] = $row['source'];
        }

        if (count($matches) > 1) {
            $sets = [];
            foreach ($matches as $candidateId) {
                $ids = $this->db->pdo()->query('SELECT bt.id FROM bank_transactions bt WHERE '
                    . StatementTransactionScope::sql($candidateId) . ' ORDER BY bt.id')->fetchAll(\PDO::FETCH_COLUMN);
                $sets[$candidateId] = array_map('intval', $ids);
            }
            $union = array_unique(array_merge(...array_values($sets)));
            $complete = array_values(array_filter($matches, static fn (int $candidateId): bool =>
                $union !== [] && array_diff($union, $sets[$candidateId]) === []));
            if ($complete !== []) {
                usort($complete, static fn (int $a, int $b): int =>
                    (($sources[$a] === 'bank_api') <=> ($sources[$b] === 'bank_api')) ?: ($b <=> $a));
                return $complete[0];
            }
            throw new \InvalidArgumentException('PDF odpovídá více výpisům. Přiložte jej ručně ke správnému výpisu; nové pohyby nebyly založeny.');
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Mají pohyby z PDF protějšek ve výpisu #$statementId? Porovnává se multimnožina
     * (datum, částka) — popisy se mezi GPC a PDF liší formátem, a bankovní reference
     * GPC vůbec nenese, takže na fingerprint se tady spolehnout nedá.
     *
     * @param list<array{posted_at?:?string,amount?:mixed}> $transactions
     */
    private function pdfCoversStatement(int $statementId, array $transactions): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.posted_at, bt.amount FROM bank_transactions bt WHERE ' . StatementTransactionScope::sql($statementId)
        );
        $stmt->execute();

        $pool = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $key = (string) $row['posted_at'] . '|' . number_format((float) $row['amount'], 2, '.', '');
            $pool[$key] = ($pool[$key] ?? 0) + 1;
        }

        // Výpis bez pohybů (banka pošle i prázdný měsíc) — pak musí být prázdné obojí.
        if ($transactions === []) {
            return $pool === [];
        }

        $covered = 0;
        foreach ($transactions as $tx) {
            $key = (string) ($tx['posted_at'] ?? '') . '|' . number_format((float) ($tx['amount'] ?? 0), 2, '.', '');
            if (($pool[$key] ?? 0) > 0) {
                $pool[$key]--;
                $covered++;
            }
        }

        return $covered / count($transactions) >= self::PDF_ATTACH_MIN_COVERAGE;
    }

    private function ignoreDecision(Request $request): array
    {
        $raw = ((array) $request->getParsedBody())['ignore_decision'] ?? null;
        if ($raw === null) return [];
        if (!is_string($raw)) throw new \InvalidArgumentException('Neplatné potvrzení ignorování.');
        $decision = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decision)) throw new \InvalidArgumentException('Neplatné potvrzení ignorování.');
        if (($decision['skip'] ?? false) === true) return ['skip' => true];
        if (!is_string($decision['fingerprint'] ?? null) || !is_array($decision['selected'] ?? null)) {
            throw new \InvalidArgumentException('Neplatné potvrzení ignorování.');
        }
        return $decision;
    }

    /**
     * MS-P2-1 + #167: ověří, že account_number patří currencies aktuálního supplieru,
     * a vybere cílový měnový účet. U víceměnového účtu se SDÍLENÝM číslem (Raiffeisenbank:
     * CZK/EUR/USD = jedno číslo) nelze měnu z výpisu odvodit → vyžádej `account_id`.
     * Sdíleno mezi GPC (`upload`) a PDF (`importPdf`) uploadem.
     *
     * Patří-li účet jiné firmě, do které smí uživatel importovat banku, výpis se
     * směruje tam (`supplier_id` ve výsledku). Rozhoduje jen jednoznačná shoda:
     * stejné číslo účtu ve dvou dalších firmách nesměruje nikam.
     *
     * @return array{currency_id: ?int, supplier_id: int, error: null|(callable(Response): Response)}
     */
    private function resolveTargetCurrency(Request $request, string $accountNumber): array
    {
        $sid = SupplierGuard::currentId($request);
        if ($accountNumber === '' && RequestAuthorization::isClientType($request)) {
            return ['currency_id' => null, 'supplier_id' => $sid, 'error' => fn (Response $response) => Json::error($response, 'wrong_supplier_account', 'Výpis musí obsahovat registrovaný bankovní účet firmy.', 409)];
        }
        if ($accountNumber === '') {
            return ['currency_id' => null, 'supplier_id' => $sid, 'error' => null];
        }

        $matches = $this->accountMatches([$sid], $accountNumber);
        if ($matches === [] && !RequestAuthorization::isClientType($request)) {
            $others = array_values(array_filter(
                $this->crossSupplier->suppliersAllowing($request, ['bank.import']),
                static fn (int $id): bool => $id !== $sid,
            ));
            $elsewhere = $others !== [] ? $this->accountMatches($others, $accountNumber) : [];
            $owners = array_values(array_unique(array_map(static fn (array $m): int => (int) $m['supplier_id'], $elsewhere)));
            if (count($owners) === 1) {
                $sid = $owners[0];
                $matches = $elsewhere;
            }
        }
        if ($matches === []) {
            return ['currency_id' => null, 'supplier_id' => $sid, 'error' => fn (Response $response) => Json::error(
                $response,
                'wrong_supplier_account',
                "Bankovní účet $accountNumber není registrovaný u aktuálního supplier (Settings → měny → bankovní spojení).",
                409
            )];
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $rawAccountId = $body['account_id'] ?? null;
        if ($rawAccountId !== null && $rawAccountId !== '') {
            // Zvolený účet musí být mezi shodami (tím je vynucený scope na supplieru
            // i shoda čísla účtu — nelze podstrčit cizí účet/měnu).
            $accId = (int) $rawAccountId;
            $chosen = null;
            foreach ($matches as $m) {
                if ((int) $m['id'] === $accId) { $chosen = $m; break; }
            }
            if ($chosen === null) {
                return ['currency_id' => null, 'supplier_id' => $sid, 'error' => fn (Response $response) => Json::error(
                    $response,
                    'invalid_account',
                    'Zvolený měnový účet neodpovídá číslu účtu ve výpisu nebo nepatří aktuálnímu dodavateli.',
                    422
                )];
            }
            return ['currency_id' => $accId, 'supplier_id' => $sid, 'error' => null];
        }

        // GPC/ABO neobsahuje kód banky vlastního účtu. Více shod stejného čísla je
        // proto nejednoznačných nejen napříč měnami, ale i mezi různými bankami.
        if (count($matches) > 1) {
            $candidates = array_map(fn ($m) => [
                'account_id'     => (int) $m['id'],
                'code'           => (string) $m['code'],
                'bank_code'      => isset($m['bank_code']) && (string) $m['bank_code'] !== '' ? (string) $m['bank_code'] : null,
                'account_number' => (string) ($m['account_number'] ?? ''),
                'label'          => $this->accountCandidateLabel($m),
            ], $matches);
            return ['currency_id' => null, 'supplier_id' => $sid, 'error' => fn (Response $response) => Json::error(
                $response,
                'ambiguous_account_currency',
                'Tomuto číslu účtu odpovídá více bankovních účtů — zvolte cílový účet.',
                409,
                ['candidates' => array_values($candidates)]
            )];
        }
        // Jednoznačný účet: použij konkrétní supplier-scoped řádek (autoritativní
        // měna i kód banky, tenant-safe — na rozdíl od tenant-less lookupu v importeru).
        return ['currency_id' => (int) $matches[0]['id'], 'supplier_id' => $sid, 'error' => null];
    }

    /**
     * Měnové účty daných firem, kterým odpovídá číslo účtu (nebo IBAN) z výpisu.
     *
     * @param list<int> $supplierIds
     * @return list<array<string,mixed>>
     */
    private function accountMatches(array $supplierIds, string $accountNumber): array
    {
        if ($supplierIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($supplierIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, supplier_id, code, label, account_number, bank_code, iban FROM currencies WHERE supplier_id IN ($in)"
        );
        $stmt->execute($supplierIds);
        $matches = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $iban = isset($row['iban']) && is_string($row['iban']) ? $row['iban'] : null;
            if (\MyInvoice\Service\Bank\AccountNumberNormalizer::matchesAny($accountNumber, $row['account_number'] ?? null, $iban)) {
                $matches[] = $row;
            }
        }
        return $matches;
    }

    /**
     * Výpis odešel do jiné firmy než aktivní: odpověď to řekne, ať UI ukáže kam.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function withTargetSupplier(Request $request, array $result, int $targetSupplierId): array
    {
        if ($targetSupplierId === SupplierGuard::currentId($request)) {
            return $result;
        }
        $firm = $this->crossSupplier->describe([$targetSupplierId])[0] ?? null;
        return $result + ['target_supplier_id' => $targetSupplierId, 'target_supplier_name' => $firm['name'] ?? null];
    }

    /** @param array<string,mixed> $account */
    private function accountCandidateLabel(array $account): string
    {
        $code = (string) $account['code'];
        $bankCode = trim((string) ($account['bank_code'] ?? ''));
        $number = trim((string) ($account['account_number'] ?? ''));
        $name = trim((string) ($account['label'] ?? ''));
        $displayNumber = $number !== '' ? $number . ($bankCode !== '' ? '/' . $bankCode : '') : '';

        $parts = [$name !== '' ? $name : $code];
        if ($name !== '' && stripos($name, $code) === false) $parts[] = $code;
        if ($displayNumber !== '') $parts[] = $displayNumber;
        return implode(' — ', $parts);
    }

    public function list(Request $request, Response $response): Response
    {
        // Multi-supplier scope: filter podle (account_number, bank_code) z currencies aktuálního supplier.
        // GPC zero-paduje účet (`0000001000000005`), currencies bez padding (`1000000005`) — porovnáváme
        // normalizované hodnoty (REGEXP_REPLACE non-digits + TRIM leading zeros).
        $sid = SupplierGuard::currentId($request);
        $limit = 50;
        $qp = $request->getQueryParams();
        $page = max(1, (int) ($qp['page'] ?? 1));
        $offset = ($page - 1) * $limit; // int (page castnuto) → bezpečně inline do LIMIT/OFFSET

        // Volitelné filtry hlavičky výpisu + transakcí. statement_date je u avíz-výpisů
        // 1. den měsíce, takže YEAR()/MONTH() funguje i pro ně.
        $filter  = (array) ($qp['filter'] ?? []);
        $year    = isset($filter['year'])  && $filter['year']  !== '' ? (int) $filter['year']  : null;
        $month   = isset($filter['month']) && $filter['month'] !== '' ? (int) $filter['month'] : null;
        $account = isset($filter['account']) ? trim((string) $filter['account']) : '';
        $bankCode = isset($filter['bank_code']) ? trim((string) $filter['bank_code']) : '';
        $counterpartyAccount = isset($filter['counterparty_account'])
            ? trim((string) $filter['counterparty_account']) : '';
        $counterpartyNeedle = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $counterpartyAccount));
        if ($counterpartyAccount !== '' && $counterpartyNeedle === '') {
            return Json::error($response, 'invalid_counterparty_account', 'Číslo protiúčtu neobsahuje hledatelné znaky.', 422);
        }
        $clientIdRaw = $filter['client_id'] ?? $filter['vendor_id'] ?? null;
        $clientId = $clientIdRaw !== null && (int) $clientIdRaw > 0 ? (int) $clientIdRaw : null;
        $postingStatus = isset($filter['posting_status']) ? (string) $filter['posting_status'] : '';
        if (!in_array($postingStatus, ['', 'unposted'], true)) {
            return Json::error($response, 'invalid_posting_status', 'Neplatný filtr zaúčtování.', 422);
        }
        $amountRaw = isset($filter['amount']) ? trim((string) $filter['amount']) : '';
        if ($amountRaw !== '' && !is_numeric(str_replace(',', '.', $amountRaw))) {
            return Json::error($response, 'invalid_amount', 'Částka musí být číslo.', 422);
        }
        $amount = $amountRaw !== '' ? round(abs((float) str_replace(',', '.', $amountRaw)), 2) : null;

        // Společný scope filtr — SEC-01: autoritativní bs.supplier_id, legacy NULL
        // jen při jednoznačném vlastníkovi účtu (viz BankStatementOwnershipResolver).
        $scopeSql = \MyInvoice\Repository\BankStatementOwnershipResolver::sql();
        $scopeParams = \MyInvoice\Repository\BankStatementOwnershipResolver::params($sid);

        // Filtr WHERE fragment + parametry (sdílený mezi COUNT a výběrem řádků). Účet
        // porovnáváme normalizovaně (stejně jako scope), ať padding/lomítko nevadí.
        $filterSql = ' AND ' . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql();
        $filterParams = [];
        if ($year !== null)  { $filterSql .= ' AND YEAR(bs.statement_date) = ?';  $filterParams[] = $year; }
        if ($month !== null) { $filterSql .= ' AND MONTH(bs.statement_date) = ?'; $filterParams[] = $month; }
        if ($account !== '') {
            $filterSql .= " AND TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bs.account_number, ''), '[^0-9]', ''))
                              = TRIM(LEADING '0' FROM REGEXP_REPLACE(?, '[^0-9]', ''))";
            $filterParams[] = $account;
            if ($bankCode !== '') {
                $allowMissingBankCode = $this->allowMissingBankCode($sid, $account) ? 1 : 0;
                $filterSql .= " AND (bs.bank_code = ?
                                  OR ((bs.bank_code IS NULL OR bs.bank_code = '') AND ? = 1))";
                $filterParams[] = $bankCode;
                $filterParams[] = $allowMissingBankCode;
            }
        }
        $transactionSql = '';
        $transactionParams = [];
        if ($counterpartyAccount !== '' || $clientId !== null || $amount !== null || $postingStatus !== '') {
            $transactionConditions = [];
            if ($counterpartyAccount !== '') {
                $transactionConditions[] = "UPPER(REGEXP_REPLACE(CONCAT(IFNULL(bt.counterparty_account, ''), IFNULL(bt.counterparty_bank, '')), '[^A-Z0-9]', ''))
                    LIKE CONCAT('%', ?, '%')";
                $transactionParams[] = $counterpartyNeedle;
            }
            if ($clientId !== null) {
                $transactionConditions[] = "(
                    EXISTS (
                        SELECT 1 FROM client_bank_accounts cba
                         WHERE cba.supplier_id = ? AND cba.client_id = ? AND cba.is_active = 1
                           AND (
                               (cba.iban IS NOT NULL AND cba.iban <> ''
                                AND UPPER(REGEXP_REPLACE(IFNULL(bt.counterparty_account, ''), '[^A-Z0-9]', ''))
                                    = UPPER(REGEXP_REPLACE(cba.iban, '[^A-Z0-9]', '')))
                               OR TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bt.counterparty_account, ''), '[^0-9]', '')) = cba.account_key
                           )
                           AND (cba.bank_key = '' OR bt.counterparty_bank IS NULL
                                OR cba.bank_key = UPPER(REGEXP_REPLACE(bt.counterparty_bank, '[^A-Z0-9]', '')))
                    )
                    OR EXISTS (
                        SELECT 1 FROM payment_matches pm
                        JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id
                         WHERE pm.bank_transaction_id = bt.id AND pm.supplier_id = ?
                           AND pi.supplier_id = ? AND pi.vendor_id = ?
                    )
                    OR EXISTS (
                        SELECT 1 FROM invoices i
                         WHERE i.id = bt.matched_invoice_id
                           AND i.supplier_id = ? AND i.client_id = ?
                    )
                    OR EXISTS (
                        SELECT 1 FROM invoice_payments ip
                        JOIN invoices i ON i.id = ip.invoice_id
                         WHERE ip.bank_transaction_id = bt.id
                           AND ip.supplier_id = ? AND i.supplier_id = ? AND i.client_id = ?
                    )
                )";
                array_push(
                    $transactionParams,
                    $sid, $clientId,
                    $sid, $sid, $clientId,
                    $sid, $clientId,
                    $sid, $sid, $clientId,
                );
            }
            if ($amount !== null) {
                $transactionConditions[] = 'ABS(bt.amount) = ?';
                $transactionParams[] = $amount;
            }
            if ($postingStatus === 'unposted') {
                $transactionConditions[] = "bt.source = 'statement' AND bt.match_status <> 'ignored'
                    AND NOT " . BankTransactionPostingScope::existsSql($sid, 'bt.id');
            }
            // existsSql() vloží podmínku do obou větví (přímé pohyby a importované),
            // proto se parametry opakují dvakrát za sebou.
            $transactionSql = ' AND ' . StatementTransactionScope::existsSql('bs.id', 'bt', implode(' AND ', $transactionConditions));
            $transactionParams = array_merge($transactionParams, $transactionParams);
        }
        $filterSql .= $transactionSql;
        $filterParams = array_merge($filterParams, $transactionParams);

        $countStmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM bank_statements bs WHERE $scopeSql$filterSql");
        $countStmt->execute(array_merge($scopeParams, $filterParams));
        $total = (int) $countStmt->fetchColumn();

        // account_label: vlastní pojmenování účtu podle čísla, banky a měny výpisu.
        $stmt = $this->db->pdo()->prepare(
            "SELECT bs.id, bs.source, bs.file_name, bs.account_number,
                    -- Uložený kód výpisu je autoritativní. Starší NULL doplň jen při
                    -- jednoznačném kódu pro dané číslo; LIMIT 1 by u dvou bank lhal.
                    COALESCE(
                      bs.bank_code,
                      (SELECT CASE
                                WHEN COUNT(DISTINCT NULLIF(cur.bank_code, '')) = 1
                                THEN MAX(NULLIF(cur.bank_code, ''))
                                ELSE NULL
                              END
                         FROM currencies cur
                        WHERE cur.supplier_id = ?
                          AND TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(cur.account_number, ''), '[^0-9]', ''))
                            = TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bs.account_number, ''),  '[^0-9]', ''))
                      )
                    ) AS bank_code,
                    bs.currency, bs.statement_date, bs.statement_number,
                    bs.prev_balance, bs.curr_balance, bs.imported_at,
                    " . StatementTransactionScope::countSql('bs.id', 'cbt') . " AS transaction_count,
                    " . StatementTransactionScope::countSql('bs.id', 'mbt', "mbt.match_status IN ('auto_exact', 'auto_partial', 'manual')") . " AS matched_count,
                    " . StatementTransactionScope::countSql('bs.id', 'nbt', "nbt.match_status = 'unmatched' AND "
                        . BankNoticeLifecycle::activeSql('nbt') . " AND "
                        . \MyInvoice\Service\Bank\NonInvoiceBankTransactionScope::sql($sid, 'nbt.id')) . " AS non_invoice_count,
                    (bs.file_content IS NOT NULL) AS has_file,
                    (bs.pdf_content IS NOT NULL) AS has_pdf, bs.pdf_name,
                    " . StatementTransactionScope::countSql('bs.id', 'ibt', "ibt.match_status = 'ignored' AND " . BankNoticeLifecycle::activeSql('ibt')) . " AS ignored_count,
                    " . StatementTransactionScope::countSql('bs.id', 'sbt', 'NOT ' . BankNoticeLifecycle::activeSql('sbt')) . " AS superseded_count,
                    " . StatementTransactionScope::countSql('bs.id', 'ubt', "ubt.source = 'statement'
                        AND ubt.match_status <> 'ignored' AND NOT " . BankTransactionPostingScope::existsSql($sid, 'ubt.id')) . " AS unposted_count,
                    " . StatementTransactionScope::countSql('bs.id', 'pbt', StatementProcessingState::failedSql('pbt')) . " AS unprocessed_count,
                    " . StatementAccountLabel::sql('bs') . " AS account_label
               FROM bank_statements bs
              WHERE $scopeSql$filterSql
              ORDER BY bs.statement_date DESC, bs.id DESC
              LIMIT $limit OFFSET $offset"
        );
        // Pořadí: 2× $sid ze SELECT subselectů (bank_code, account_label),
        // pak parametry scope predikátu ve WHERE a nakonec filtry.
        $stmt->execute(array_merge([$sid, $sid], $scopeParams, $filterParams));
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->healPdfBalances(array_map('intval', array_column(
            array_filter($rows, static fn (array $row): bool => $row['source'] === 'bank_api' && !empty($row['has_pdf'])),
            'id',
        )));
        $balanceSummaries = (new \MyInvoice\Service\Bank\StatementBalanceService($this->db))->summaries(
            $sid,
            // Stav se počítá výpisům, jejichž GPC se skládá ze zůstatků (API, převod z jiného programu).
            array_map('intval', array_column(array_filter($rows, static fn (array $row): bool => in_array($row['source'], ['bank_api', 'import'], true)), 'id')),
        );
        // Měsíční výpis API se doplňuje z banky a smazat nejde (duplicitu maže
        // jeho zdrojový výpis v detailu); seznam podle příznaku nenabídne koš.
        $monthIds = [];
        if ($rows !== []) {
            $monthIds = array_flip(array_map('intval', $this->db->pdo()->query(
                'SELECT statement_id FROM bank_api_months WHERE statement_id IN ('
                . implode(',', array_map('intval', array_column($rows, 'id'))) . ')'
            )->fetchAll(\PDO::FETCH_COLUMN)));
        }
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['api_month'] = isset($monthIds[$r['id']]);
            $r['transaction_count'] = (int) $r['transaction_count'];
            $r['matched_count'] = (int) $r['matched_count'];
            $r['non_invoice_count'] = (int) $r['non_invoice_count'];
            $r['ignored_count'] = (int) $r['ignored_count'];
            $r['superseded_count'] = (int) $r['superseded_count'];
            $r['unposted_count'] = (int) $r['unposted_count'];
            $r['unprocessed_count'] = (int) $r['unprocessed_count'];
            $r['processing_failed'] = $r['unprocessed_count'] > 0;
            $r['prev_balance'] = $r['prev_balance'] === null ? null : (float) $r['prev_balance'];
            $r['curr_balance'] = $r['curr_balance'] === null ? null : (float) $r['curr_balance'];
            $r['has_file'] = (bool) $r['has_file'];
            $r['has_pdf'] = (bool) $r['has_pdf'];
            $r['balance_calculation'] = $balanceSummaries[$r['id']] ?? null;
        }
        unset($r);

        // Volby pro filtry (počítané přes CELÝ scope, ne přes aktuální filtr — ať
        // dropdowny nemizí podle zvoleného roku/účtu). Roky z statement_date,
        // účty distinct + jejich label.
        $yearsStmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT YEAR(bs.statement_date) AS y
               FROM bank_statements bs WHERE $scopeSql AND bs.statement_date IS NOT NULL
              ORDER BY y DESC"
        );
        $yearsStmt->execute($scopeParams);
        $years = array_values(array_filter(array_map(
            static fn ($y) => (int) $y,
            $yearsStmt->fetchAll(\PDO::FETCH_COLUMN)
        )));

        // Účty pro filtr bereme z CURRENCIES (konfigurované bankovní účty dodavatele),
        // ne ze surových account_number ve výpisech — tím máme:
        //   • každý účet právě 1× (tentýž účet chodí z avíza i z GPC v jiném formátu),
        //   • autoritativní kód banky (na statementu může chybět, typicky u avíz),
        //   • stejné pořadí jako v adminu (Nastavení → bankovní účty: code, výchozí, label).
        // EXISTS jen omezí na účty, které reálně mají nějaký výpis (jinak by filtr nedával smysl).
        $accStmt = $this->db->pdo()->prepare(
            "SELECT cur.account_number, cur.bank_code, cur.label
               FROM currencies cur
              WHERE cur.supplier_id = ?
                AND cur.account_number IS NOT NULL AND cur.account_number <> ''
                AND EXISTS (
                    SELECT 1 FROM bank_statements bs
                     WHERE TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bs.account_number, ''), '[^0-9]', ''))
                         = TRIM(LEADING '0' FROM REGEXP_REPLACE(cur.account_number, '[^0-9]', ''))
                       AND $scopeSql
                )
              ORDER BY cur.code, cur.is_default DESC, cur.label"
        );
        // Účet nabídneme do filtru jen tehdy, když k němu supplier reálně VIDÍ výpis —
        // jinak by dropdown prozrazoval existenci cizích výpisů se stejným číslem.
        $accStmt->execute(array_merge([$sid], $scopeParams));
        $accounts = array_map(static fn ($a) => [
            'account_number' => (string) $a['account_number'],
            'bank_code'      => $a['bank_code'] !== null ? (string) $a['bank_code'] : null,
            'label'          => $a['label'] !== null ? (string) $a['label'] : null,
        ], $accStmt->fetchAll(\PDO::FETCH_ASSOC));

        // Souhrn přes celý scope bez filtrů: výpis s nezpracovanými pohyby nesmí zmizet
        // jen proto, že ho skryl zvolený rok nebo stránka.
        $failedStmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM bank_statements bs
              WHERE $scopeSql AND " . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql() . "
                AND " . StatementTransactionScope::existsSql('bs.id', 'bt', StatementProcessingState::failedSql())
        );
        $failedStmt->execute($scopeParams);

        return Json::ok($response, [
            'items' => $rows,
            'total' => $total,
            'processing_failed_statements' => (int) $failedStmt->fetchColumn(),
            'page' => $page,
            'limit' => $limit,
            'years' => $years,
            'accounts' => $accounts,
            // Adresářové skenování je nastavené? UI podle toho zobrazí tlačítko „Skenovat adresář".
            'scan_configured' => $this->scanConfigured(),
        ]);
    }

    /**
     * Smí se výpis bez uloženého `bank_code` (starší import) přiřadit k tomuto
     * číslu účtu? Jen když je číslo mezi účty dodavatele jednoznačné — jinak by
     * se při stejném čísle u dvou bank (Fio /2010 vs RB /5500) započetl do obou
     * (#206). Volitelně zúženo na měnu (víceměnové sdílené číslo účtu — #167).
     *
     * Normalizace čísla je shodná s {@see AccountNumberNormalizer::normalize}
     * i s párovacími dotazy výše (strip non-digits + ltrim '0'), takže se
     * uniqueness počítá stejně, jako se pak výpisy párují.
     */
    private function allowMissingBankCode(int $supplierId, string $accountNumber, ?string $currencyCode = null): bool
    {
        $sql = "SELECT COUNT(*) FROM currencies cur
                 WHERE cur.supplier_id = ?
                   AND TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(cur.account_number, ''), '[^0-9]', ''))
                     = TRIM(LEADING '0' FROM REGEXP_REPLACE(?, '[^0-9]', ''))";
        $params = [$supplierId, $accountNumber];
        if ($currencyCode !== null && $currencyCode !== '') {
            $sql .= ' AND UPPER(cur.code) = ?';
            $params[] = strtoupper($currencyCode);
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * GET /api/bank-statements/account-balances
     *
     * Přehled zůstatků na bankovních účtech dodavatele:
     *   • aktuální stav (konečný zůstatek posledního GPC výpisu daného účtu),
     *   • měsíční vývoj (závěrečný zůstatek za každý měsíc, carry-forward),
     *   • celkový součet přepočtený na CZK kurzem ČNB ke konci každého měsíce.
     *
     * Zdroje zůstatku (per měsíc/aktuální stav vyhrává novější datum, při shodě GPC):
     *   • `source IN ('gpc', 'pdf')` — autoritativní konečný zůstatek z výpisu,
     *   • e-mailová avíza (`bank_transactions.balance`) — disponibilní zůstatek
     *     z těla avíza (Creditas/Fio/RB), typicky čerstvější než poslední výpis.
     *
     * Přepočet na CZK: kurz z cache `exchange_rates`, nejbližší rate_date ≤ konec měsíce
     * (fallback nejstarší známý). Měny bez jakéhokoli kurzu → `missing_rates`.
     */
    public function accountBalances(Request $request, Response $response): Response
    {
        $sid = SupplierGuard::currentId($request);
        if ($sid <= 0) {
            return Json::error($response, 'no_supplier', 'Není zvolen dodavatel.', 400);
        }
        $pdo = $this->db->pdo();
        // SEC-01: i agregace zůstatků musí číst jen vlastní výpisy — jinak by se
        // do součtu (a grafu) dostaly stavy cizí firmy se shodným číslem účtu.
        $scopeSql = \MyInvoice\Repository\BankStatementOwnershipResolver::sql();
        $scopeParams = \MyInvoice\Repository\BankStatementOwnershipResolver::params($sid);

        // Měnové účty dodavatele s vyplněným číslem účtu (v pořadí jako v adminu).
        $accStmt = $pdo->prepare(
            "SELECT id, code, label, account_number, bank_code, is_default
               FROM currencies
              WHERE supplier_id = ?
                AND account_number IS NOT NULL AND account_number <> ''
              ORDER BY is_default DESC, code, label"
        );
        $accStmt->execute([$sid]);
        $currencyAccounts = $accStmt->fetchAll(\PDO::FETCH_ASSOC);
        $apiStatements = $pdo->prepare("SELECT bs.id FROM bank_statements bs
            WHERE $scopeSql AND bs.source = 'bank_api' AND bs.curr_balance IS NULL
            AND " . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql());
        $apiStatements->execute($scopeParams);
        $balanceSummaries = (new \MyInvoice\Service\Bank\StatementBalanceService($this->db))->summaries(
            $sid, array_map('intval', $apiStatements->fetchAll(\PDO::FETCH_COLUMN)),
        );

        // Oficiální GPC/PDF výpisy pro konkrétní účet: normalizovaný match čísla účtu
        // (padding/lomítko), přesný kód banky a měna. Starý výpis bez bank_code lze
        // použít jen tehdy, když je číslo+měna mezi účty dodavatele jednoznačné;
        // jinak by se při stejném čísle u Fio /2010 a RB /5500 započetl 2× (#206).
        $stStmt = $pdo->prepare(
            "SELECT bs.id, DATE_FORMAT(bs.statement_date, '%Y-%m') AS ym,
                    bs.statement_date AS sdate,
                    bs.curr_balance   AS bal,
                    bs.source         AS src
               FROM bank_statements bs
              WHERE bs.source IN " . \MyInvoice\Service\Bank\BankStatementSource::sqlList() . "
                AND $scopeSql
                AND bs.statement_date IS NOT NULL
                AND (bs.curr_balance IS NOT NULL OR (bs.source = 'bank_api' AND " . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql() . "))
                AND TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bs.account_number, ''), '[^0-9]', ''))
                  = TRIM(LEADING '0' FROM REGEXP_REPLACE(?, '[^0-9]', ''))
                AND (bs.bank_code = ? OR ((bs.bank_code IS NULL OR bs.bank_code = '') AND ? = 1))
                AND (bs.currency IS NULL OR bs.currency = '' OR bs.currency = ?)
              ORDER BY bs.statement_date ASC, bs.id ASC"
        );

        // Zůstatky z e-mailových avíz pro konkrétní účet (bank_transactions.balance,
        // migrace 0125): měsíční email_notice statement má statement_date = 1. den
        // měsíce, proto se datum bere z transakce (posted_at), ne z výpisu.
        $emStmt = $pdo->prepare(
            "SELECT DATE_FORMAT(bt.posted_at, '%Y-%m') AS ym,
                    bt.posted_at AS sdate,
                    bt.balance   AS bal
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bs.source = 'email_notice'
                AND $scopeSql
                AND bt.balance IS NOT NULL
                AND TRIM(LEADING '0' FROM REGEXP_REPLACE(IFNULL(bs.account_number, ''), '[^0-9]', ''))
                  = TRIM(LEADING '0' FROM REGEXP_REPLACE(?, '[^0-9]', ''))
                AND (bs.bank_code = ? OR ((bs.bank_code IS NULL OR bs.bank_code = '') AND ? = 1))
                AND (bs.currency IS NULL OR bs.currency = '' OR bs.currency = ?)
              ORDER BY bt.posted_at ASC, bt.id ASC"
        );

        /** @var array<int,array<string,mixed>> $perAcc */
        $perAcc = [];
        $allMonths = [];   // set 'YYYY-MM' napříč účty (osa celkového grafu)
        $codesUsed = [];   // ne-CZK měny → potřebují kurz

        foreach ($currencyAccounts as $ca) {
            $code = strtoupper((string) $ca['code']);
            $allowMissingBankCode = $this->allowMissingBankCode($sid, (string) $ca['account_number'], $code) ? 1 : 0;
            // Scope predikát stojí v SQL před filtrem účtu → jeho parametry jdou první.
            $params = array_merge($scopeParams, [
                (string) $ca['account_number'],
                $ca['bank_code'], $allowMissingBankCode,
                $code,
            ]);
            $stStmt->execute($params);
            $rows = $stStmt->fetchAll(\PDO::FETCH_ASSOC);
            $emStmt->execute($params);
            $emailRows = $emStmt->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === [] && $emailRows === []) {
                continue; // účet bez oficiálních výpisů i avíz se zůstatkem se nezobrazuje
            }

            // Závěrečný zůstatek za měsíc = poslední záznam v měsíci (řazeno ASC →
            // přepíše se); avízo přebije výpis jen s ostře novějším datem (shoda → výpis).
            $closings = [];
            foreach ($rows as $r) {
                $reported = $r['bal'] !== null;
                $confirmed = false;
                if ($r['bal'] === null) {
                    $calculation = $balanceSummaries[(int) $r['id']];
                    if (!in_array($calculation['status'], ['calculated', 'confirmed'], true)) continue;
                    $r['bal'] = $calculation['confirmed_closing'] ?? $calculation['closing'];
                    if ($r['bal'] === null) continue;
                    $confirmed = $calculation['status'] === 'confirmed';
                }
                // Potvrzený měsíc z API nese zůstatek banky doplněný na konec dne. Stažený
                // výpis téhož dne může nést jen stav z rána (StatementBalanceService::withDayEndBalances).
                $previous = $closings[(string) $r['ym']] ?? null;
                if ($previous !== null && $previous['date'] === (string) $r['sdate']
                    && $r['src'] === 'bank_api'
                    && (in_array($previous['src'], ['gpc', 'pdf'], true)
                        || ($previous['reported'] && !$reported && !$confirmed)
                        || ($previous['confirmed'] && $reported))) continue;
                $closings[(string) $r['ym']] = [
                    'bal' => (float) $r['bal'],
                    'date' => (string) $r['sdate'],
                    'src' => (string) $r['src'],
                    'reported' => $reported,
                    'confirmed' => $confirmed,
                ];
            }
            foreach ($emailRows as $r) {
                $ym = (string) $r['ym'];
                $prev = $closings[$ym] ?? null;
                if ($prev === null || $prev['src'] === 'email_notice' || (string) $r['sdate'] > $prev['date']) {
                    $closings[$ym] = ['bal' => (float) $r['bal'], 'date' => (string) $r['sdate'], 'src' => 'email_notice'];
                }
            }
            if ($closings === []) continue;
            ksort($closings);
            $monthClosings = array_map(static fn (array $c): float => $c['bal'], $closings);
            $months = array_keys($closings);
            $last = $closings[$months[count($months) - 1]];

            $perAcc[] = [
                'ca'            => $ca,
                'code'          => $code,
                'monthClosings' => $monthClosings,
                'firstYm'       => $months[0],
                'lastYm'        => $months[count($months) - 1],
                'current'       => $last['bal'],
                'currentDate'   => $last['date'],
                'currentSource' => $last['src'],
                'count'         => count($rows),
            ];
            foreach ($months as $m) { $allMonths[$m] = true; }
            if ($code !== 'CZK') { $codesUsed[$code] = true; }
        }

        // Přednačti kurzy pro použité měny (vzestupně dle data) + eviduj chybějící.
        $rateSeries = [];
        $missing = [];
        if ($codesUsed !== []) {
            $in = implode(',', array_fill(0, count($codesUsed), '?'));
            $rStmt = $pdo->prepare(
                "SELECT currency_code, rate_date, rate FROM exchange_rates
                  WHERE currency_code IN ($in) ORDER BY currency_code, rate_date ASC"
            );
            $rStmt->execute(array_keys($codesUsed));
            foreach ($rStmt->fetchAll(\PDO::FETCH_ASSOC) as $rr) {
                $rateSeries[(string) $rr['currency_code']][] = [
                    'd' => (string) $rr['rate_date'],
                    'r' => (float) $rr['rate'],
                ];
            }
            foreach (array_keys($codesUsed) as $c) {
                if (!isset($rateSeries[$c])) { $missing[] = $c; }
            }
        }

        // CZK za 1 jednotku měny k datu (nejbližší kurz ≤ datum, fallback nejstarší známý).
        $rateFor = static function (string $code, string $dateYmd) use ($rateSeries): ?float {
            if ($code === 'CZK') return 1.0;
            $series = $rateSeries[$code] ?? null;
            if ($series === null) return null;
            $chosen = null;
            foreach ($series as $pt) {
                if ($pt['d'] <= $dateYmd) { $chosen = $pt['r']; } else { break; }
            }
            return $chosen ?? $series[0]['r'];
        };

        // Enumeruj měsíce 'YYYY-MM' od–do včetně.
        $enumMonths = static function (string $from, string $to): array {
            $out = [];
            $cur = $from;
            $guard = 0;
            while ($cur <= $to && $guard++ < 600) {
                $out[] = $cur;
                [$y, $m] = array_map('intval', explode('-', $cur));
                if (++$m > 12) { $m = 1; $y++; }
                $cur = sprintf('%04d-%02d', $y, $m);
            }
            return $out;
        };

        $capMonths = 36;      // grafy: max poslední 3 roky
        $todayYmd = (new \DateTimeImmutable('now'))->format('Y-m-d');

        // Sestav řádky účtů + jejich měsíční řady (nativní měna, carry-forward).
        $accounts = [];
        foreach ($perAcc as $pa) {
            $full = $enumMonths($pa['firstYm'], $pa['lastYm']);
            $carry = [];
            $lk = null;
            foreach ($full as $m) {
                if (isset($pa['monthClosings'][$m])) { $lk = $pa['monthClosings'][$m]; }
                $carry[$m] = $lk;
            }
            $range = count($full) > $capMonths ? array_slice($full, -$capMonths) : $full;
            $series = [];
            foreach ($range as $m) {
                $series[] = ['month' => $m, 'balance' => $carry[$m] !== null ? round($carry[$m], 2) : null];
            }

            $curRate = $rateFor($pa['code'], $todayYmd);
            $accounts[] = [
                'id'                  => (int) $pa['ca']['id'],
                'code'                => $pa['code'],
                'label'               => (string) ($pa['ca']['label'] ?? '') !== '' ? (string) $pa['ca']['label'] : $pa['code'],
                'account_number'      => (string) $pa['ca']['account_number'],
                'bank_code'           => $pa['ca']['bank_code'] !== null ? (string) $pa['ca']['bank_code'] : null,
                'is_default'          => (bool) $pa['ca']['is_default'],
                'current_balance'     => round($pa['current'], 2),
                'current_balance_czk' => $curRate !== null ? round($pa['current'] * $curRate, 2) : null,
                'statement_date'      => $pa['currentDate'],
                'current_source'      => $pa['currentSource'],
                'statement_count'     => (int) $pa['count'],
                'months'              => $series,
            ];
        }

        // Celkový graf v CZK — společná osa, carry-forward per účet, kurz ke konci měsíce.
        $totalMonths = [];
        $accountTotalMonths = [];
        if ($allMonths !== []) {
            $ms = array_keys($allMonths);
            sort($ms);
            $last = $ms[count($ms) - 1];
            // Osa začíná nejdřív $capMonths měsíců před koncem. Vyjmenování od nejstaršího
            // měsíce by pojistka $enumMonths při dlouhém rozpětí useknula na konci.
            $earliest = (new \DateTimeImmutable($last . '-01'))->modify('-' . ($capMonths - 1) . ' months')->format('Y-m');
            $axis = $enumMonths(max($ms[0], $earliest), $last);
            foreach ($axis as $m) {
                $monthEnd = date('Y-m-t', (int) strtotime($m . '-01'));
                $sum = 0.0;
                $have = false;
                foreach ($perAcc as $i => $pa) {
                    $bal = null;
                    foreach ($pa['monthClosings'] as $ym => $b) {
                        if ($ym <= $m) { $bal = $b; } else { break; }
                    }
                    $balanceCzk = null;
                    if ($bal !== null) {
                        $rate = $rateFor($pa['code'], $monthEnd);
                        if ($rate !== null) {
                            $balanceCzk = round($bal * $rate, 2);
                            $sum += $balanceCzk;
                            $have = true;
                        }
                    }
                    $accountTotalMonths[$i][] = ['month' => $m, 'balance_czk' => $balanceCzk];
                }
                $totalMonths[] = ['month' => $m, 'balance_czk' => $have ? round($sum, 2) : null];
            }
        }

        $totalSeries = [];
        foreach ($perAcc as $i => $pa) {
            $totalSeries[] = [
                'account_id'    => (int) $pa['ca']['id'],
                'label'         => (string) ($pa['ca']['label'] ?? '') !== '' ? (string) $pa['ca']['label'] : $pa['code'],
                'account_number'=> (string) $pa['ca']['account_number'],
                'bank_code'     => $pa['ca']['bank_code'] !== null ? (string) $pa['ca']['bank_code'] : null,
                'months'        => $accountTotalMonths[$i] ?? [],
            ];
        }

        $totalCurrent = 0.0;
        foreach ($accounts as $a) {
            if ($a['current_balance_czk'] !== null) { $totalCurrent += $a['current_balance_czk']; }
        }

        return Json::ok($response, [
            'base_currency' => 'CZK',
            'accounts'      => $accounts,
            'total_czk'     => [
                'current' => round($totalCurrent, 2),
                'months'  => $totalMonths,
                'series'  => $totalSeries,
            ],
            'missing_rates' => $missing,
        ]);
    }

    /**
     * DELETE /api/bank-statements/{id}
     *
     * Smaže výpis vč. transakcí (ON DELETE CASCADE). Každý spárovaný nebo zaúčtovaný
     * pohyb se předtím ve STEJNÉ transakci uvolní jako při „Zrušit spárování"
     * ({@see BankTransactionReleaseService}): bankovní zápis se stornuje, platba
     * faktury zruší a stav faktury přepočte z plateb. Bez toho zůstala platba bez
     * vazby a zápis v deníku jako sirotek a opětovný import téhož výpisu zaúčtoval
     * úhradu podruhé. Když storno nejde (uzavřené/zamčené období), smazání se zastaví.
     *
     * Blokující vazby (mzdové doklady o vyplacení, RESTRICT) i pohyby, které nejde
     * uvolnit, drží {@see BankStatementDeletionGuard} — kontrola předem i odchyt výjimek.
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        return $this->withCurrentBankSource($request, $response, (int) ($args['id'] ?? 0), true,
            fn (): Response => $this->deleteWithCurrentSource($request, $response, $args));
    }

    private function deleteWithCurrentSource(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        if ($sid <= 0 || $id <= 0) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        // RBAC — pouze admin. Účetní (accountant) může nahrávat a párovat,
        // ale destruktivní smazání výpisu vč. všech transakcí + party párování
        // nechte na adminovi (forensic integrity — uzávěrku DPH/KH je třeba
        // mít stabilní).
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'bank', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin smí mazat výpisy.', 403);
        }

        // Supplier scope check — stejný predikát jako detail()/download() (SEC-01).
        $pdo = $this->db->pdo();
        $owned = $pdo->prepare(
            'SELECT bs.file_name, bs.source, bs.matched_count FROM bank_statements bs
              WHERE bs.id = ? AND ' . \MyInvoice\Repository\BankStatementOwnershipResolver::sql('bs', true) . ' FOR UPDATE'
        );
        $owned->execute(array_merge([$id], \MyInvoice\Repository\BankStatementOwnershipResolver::params($sid)));
        $ownedRow = $owned->fetch(\PDO::FETCH_ASSOC);
        if ($ownedRow === false) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }
        $fileName = (string) $ownedRow['file_name'];

        $monthly = $pdo->prepare('SELECT 1 FROM bank_api_months WHERE statement_id = ?');
        $monthly->execute([$id]);
        if ($monthly->fetchColumn() !== false) {
            return Json::error($response, 'monthly_api_statement', 'Měsíční API výpis se průběžně doplňuje z banky a nelze jej samostatně smazat.', 409);
        }

        // Avízo-výpis (e-mailová bankovní avíza) smí jít smazat jen když na něm nezbývá
        // žádná spárovaná položka — typicky poté, co párování převzal oficiální GPC výpis
        // (EmailNoticeReconciler). Smazání výpisu se spárovanými transakcemi by jinak
        // osiřelo zaplacené faktury (invoice_payments.bank_transaction_id je ON DELETE
        // SET NULL → platba zůstane, ztratí ale vazbu; payment_matches CASCADE → vazba
        // přijaté faktury zmizí úplně). U GPC chování neměníme.
        // Počítáme ŽIVĚ (ne uložený matched_count) — odolné vůči stale hodnotě.
        if (in_array((string) $ownedRow['source'], ['email_notice', 'idoklad'], true)) {
            $matchedLive = (int) $pdo->query(
                "SELECT COUNT(*) FROM bank_transactions
                  WHERE statement_id = " . (int) $id . "
                    AND match_status IN ('auto_exact','auto_partial','manual')"
            )->fetchColumn();
            if ($matchedLive > 0) {
                return Json::error(
                    $response,
                    'has_matches',
                    'Avízo-výpis má spárované položky. Nejdřív je rozpáruj (nebo nech převzít oficiálním GPC výpisem).',
                    409
                );
            }
        }

        // Cizí vazby, které smazání blokují — kontrola PŘEDEM, aby uživatel dostal
        // větu, která jmenuje co a kolik brání, ne syrovou hlášku databáze.
        // Platí pro VŠECHNY zdroje výpisů: kontrola výš se týká jen avíz a jen
        // spárovaných faktur, kdežto tahle mzdové vazby (RESTRICT) pokrývá i GPC.
        // Zdrojový výpis měsíční evidence API se kontroluje až po odpojení od
        // měsíce (níž v transakci); jinak by ho blokovala právě vazba na měsíc.
        $monthly = new \MyInvoice\Service\Bank\BankApiMonthlyStatements($pdo);
        $isApiEvidence = $monthly->isEvidence($id);
        if (!$isApiEvidence) {
            $conflict = $this->deletionGuard->conflict($sid, $id);
            if ($conflict !== null) {
                return Json::error($response, $conflict->code, $conflict->message, 409, $conflict->toErrorExtra());
            }
        }

        $userId = isset($user['id']) ? (int) $user['id'] : null;
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $savepoint = 'bank_statement_delete';
        $own = self::beginAtomic($pdo, $savepoint);
        try {
            $months = [];
            if ($isApiEvidence) {
                $months = $monthly->detachEvidence($id, $sid);
                $conflict = $this->deletionGuard->conflict($sid, $id);
                if ($conflict !== null) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, $conflict->code, $conflict->message, 409, $conflict->toErrorExtra());
                }
            }
            $released = 0;
            foreach ($this->release->releasableTransactionIds($sid, $id, true) as $txId) {
                $this->release->release($sid, $txId, BankTransactionReleaseService::MODE_DELETE, $userId ?: null);
                $released++;
            }
            // Posun stavů převzatých výpisů podle tohoto výpisu banky s ním zmizí.
            $rebaseReverted = (new \MyInvoice\Service\Bank\ImportedStatementRebase($this->db))->revert($sid, $id);
            $pdo->prepare('DELETE FROM bank_statements WHERE id = ?')->execute([$id]);
            $monthly->refreshMonths($months, $sid);
            $this->logger->log('bank.statement_deleted', $userId ?: null, 'bank_statement', $id, [
                'file_name'             => $fileName,
                'released_transactions' => $released,
                'api_months'            => $months,
                'imported_rebase_reverted' => $rebaseReverted,
            ], $ip, $request->getHeaderLine('User-Agent'), $sid);
            self::commitAtomic($pdo, $own, $savepoint);
        } catch (BankTransactionReleaseException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, $e->errorCode, 'Výpis nelze smazat — ' . $e->getMessage(), $e->httpStatus);
        } catch (\PDOException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            // Druhá půlka pojistky: vazba vznikla mezi kontrolou a mazáním, nebo
            // ukazuje z tabulky, která v registru chybí. Ani tehdy nesmí uživatel
            // dostat 500 se syrovým textem o cizím klíči.
            if (!ForeignKeyDeletionGuard::isForeignKeyViolation($e)) {
                throw $e;
            }
            return Json::error($response, 'has_dependencies', BankStatementDeletionGuard::raceMessage(), 409);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            throw $e;
        }

        return Json::ok($response, ['deleted' => true, 'released_transactions' => $released]);
    }

    /**
     * GET /api/bank-statements/{id}/download
     *
     * Vrátí originální obsah GPC souboru (uložený v bank_statements.file_content
     * od migrace 0045). Pro statementy importované před touto migrací vrací 404.
     */
    public function download(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        if ($sid <= 0 || $id <= 0) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT bs.file_name, bs.file_content, bs.source
               FROM bank_statements bs
              WHERE bs.id = ? AND ' . \MyInvoice\Repository\BankStatementOwnershipResolver::sql()
        );
        $stmt->execute(array_merge([$id], \MyInvoice\Repository\BankStatementOwnershipResolver::params($sid)));
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }
        if ($row['file_content'] === null || $row['file_content'] === '') {
            return Json::error($response, 'file_unavailable',
                'Originální soubor není k dispozici (výpis byl importován před verzí 4.1.0).', 410);
        }

        $fileName = (string) ($row['file_name'] ?: ('vypis-' . $id . '.gpc'));
        // ASCII-only filename pro Content-Disposition (RFC 6266 fallback) +
        // odstranění CRLF / quotes (header injection guard).
        $safeName = preg_replace('/[\x00-\x1f"\\\\]/', '_', $fileName) ?? $fileName;

        $response->getBody()->write((string) $row['file_content']);
        return $response
            ->withHeader('Content-Type', ($row['source'] ?? '') === 'bank_api' ? 'application/json; charset=utf-8' : 'text/plain; charset=windows-1250')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"')
            ->withHeader('Content-Length', (string) strlen((string) $row['file_content']))
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Ověří, že výpis #$id patří aktuálnímu supplieru. Rozhodnutí je delegované
     * na {@see \MyInvoice\Repository\BankStatementOwnershipResolver} — stejný
     * predikát jako list/detail/download i všechny mutace (SEC-01).
     */
    private function statementOwned(int $id, int $sid): bool
    {
        return $this->ownership->statementOwned($id, $sid);
    }

    /**
     * POST /api/bank-statements/{id}/pdf  (multipart file=...)
     *
     * Přiloží k existujícímu výpisu PDF verzi (např. oficiální PDF výpis z banky).
     * Ukládá se jako MEDIUMBLOB do bank_statements.pdf_content (stejně jako GPC).
     * Admin nebo účetní (write role).
     */
    public function uploadPdf(Request $request, Response $response, array $args): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
        }

        $id = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        if (!$this->statementOwned($id, $sid)) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        // Avízo-výpis (virtuální, složený z e-mailových bankovních avíz) nemá originální
        // PDF — přikládání PDF u něj nedává smysl. UI tlačítko skrývá, server pro jistotu blokuje.
        $srcStmt = $this->db->pdo()->prepare('SELECT source FROM bank_statements WHERE id = ?');
        $srcStmt->execute([$id]);
        if (in_array((string) $srcStmt->fetchColumn(), ['email_notice', 'idoklad'], true)) {
            return Json::error($response, 'unsupported', 'K virtuálnímu výpisu nelze přikládat PDF.', 400);
        }

        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file || $file->getError() !== UPLOAD_ERR_OK) {
            return Json::error($response, 'no_file', 'Soubor chybí.', 400);
        }

        // PDF výpisy bývají do pár MB; 10 MiB je bezpečný strop (MEDIUMBLOB zvládá 16 MiB).
        // getSize() může být null → fallback na stream + backstop přes strlen níže.
        $maxSize = 10 * 1024 * 1024;
        $declaredSize = $file->getSize() ?? $file->getStream()->getSize();
        if ($declaredSize !== null && $declaredSize > $maxSize) {
            return Json::error($response, 'file_too_large', 'Soubor je příliš velký (max 10 MiB).', 413);
        }

        $name = (string) $file->getClientFilename();
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') {
            return Json::error($response, 'invalid_extension', 'Povolené je jen PDF.', 400);
        }

        $content = (string) $file->getStream()->getContents();
        if (strlen($content) > $maxSize) {
            return Json::error($response, 'file_too_large', 'Soubor je příliš velký (max 10 MiB).', 413);
        }
        // Magic bytes — PDF musí začínat "%PDF-" (případně s BOM/whitespace na začátku).
        if (!str_starts_with(ltrim($content, "\x00\x09\x0a\x0d\x20\xef\xbb\xbf"), '%PDF-')) {
            return Json::error($response, 'invalid_pdf', 'Soubor není platné PDF.', 400);
        }
        if (function_exists('finfo_buffer')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = (string) finfo_buffer($finfo, $content);
                if ($mime !== '' && $mime !== 'application/pdf') {
                    return Json::error($response, 'invalid_mime', 'Soubor není PDF (detekováno: ' . $mime . ').', 400);
                }
            }
        }

        $hash = hash('sha256', $content);
        $this->db->pdo()->prepare(
            'UPDATE bank_statements
                SET pdf_content = ?, pdf_name = ?, pdf_hash = ?, pdf_size_bytes = ?, pdf_uploaded_at = NOW(), '
                . \MyInvoice\Service\Bank\BankApiMonthlyStatements::DROP_PDF_BALANCES . '
              WHERE id = ?'
        )->execute([$content, $name, $hash, strlen($content), $id]);
        $this->healPdfBalances([$id]);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.pdf_uploaded', $user['id'] ?? null, 'bank_statement', $id, [
            'pdf_name' => $name,
            'size'     => strlen($content),
        ], $ip, $request->getHeaderLine('User-Agent'));

        return Json::ok($response, ['uploaded' => true, 'pdf_name' => $name]);
    }

    /**
     * GET /api/bank-statements/{id}/pdf
     *
     * Stáhne přiložené PDF (bank_statements.pdf_content). 404 pokud výpis nepatří
     * supplieru nebo PDF není nahrané.
     */
    public function downloadPdf(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        if (!$this->statementOwned($id, $sid)) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        $stmt = $this->db->pdo()->prepare('SELECT pdf_name, pdf_content, account_number FROM bank_statements WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['pdf_content'] === null || $row['pdf_content'] === '') {
            return Json::error($response, 'pdf_unavailable', 'K tomuto výpisu není nahrané PDF.', 404);
        }

        $fileName = (string) ($row['pdf_name'] ?: ('vypis-' . $id . '.pdf'));
        // Číslo účtu na začátek názvu, pokud tam ještě není — ať se stažené PDF
        // z různých účtů nepletou (např. „2026-02.pdf" → „1000000005-2026-02.pdf").
        // „Už obsahuje" testujeme i podle čistých číslic (formát s lomítkem/pomlčkou).
        // Trim vedoucí nuly (zero-padded účet „000123-456" → „123-456").
        $account = ltrim(trim((string) ($row['account_number'] ?? '')), '0');
        if ($account !== '') {
            $acctDigits = preg_replace('/\D/', '', $account) ?? '';
            $nameDigits = preg_replace('/\D/', '', $fileName) ?? '';
            $alreadyHas = str_contains($fileName, $account)
                || ($acctDigits !== '' && str_contains($nameDigits, $acctDigits));
            $acctSafe = preg_replace('/[^A-Za-z0-9_-]/', '', $account) ?? '';
            if (!$alreadyHas && $acctSafe !== '') {
                $fileName = $acctSafe . '-' . $fileName;
            }
        }
        $safeName = preg_replace('/[\x00-\x1f"\\\\]/', '_', $fileName) ?? $fileName;

        $response->getBody()->write((string) $row['pdf_content']);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"')
            ->withHeader('Content-Length', (string) strlen((string) $row['pdf_content']))
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * DELETE /api/bank-statements/{id}/pdf
     *
     * Smaže přiložené PDF (GPC i transakce zůstávají). Admin nebo účetní.
     */
    public function deletePdf(Request $request, Response $response, array $args): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
        }

        $id = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        if (!$this->statementOwned($id, $sid)) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        $this->db->pdo()->prepare(
            'UPDATE bank_statements
                SET pdf_content = NULL, pdf_name = NULL, pdf_hash = NULL, pdf_size_bytes = NULL, pdf_uploaded_at = NULL, '
                . \MyInvoice\Service\Bank\BankApiMonthlyStatements::DROP_PDF_BALANCES . '
              WHERE id = ?'
        )->execute([$id]);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.pdf_deleted', $user['id'] ?? null, 'bank_statement', $id, [], $ip, $request->getHeaderLine('User-Agent'));

        return Json::ok($response, ['deleted' => true]);
    }

    /** Povolené hodnoty `match_status` pro filtr transakcí v detailu výpisu (viz FE STATUS_OPTIONS). */
    private const TX_STATUS_FILTER_VALUES = ['unmatched', 'auto_exact', 'auto_partial', 'manual', 'ignored'];
    private const TX_POSTING_FILTER_VALUES = ['unposted', 'posted'];

    public function detail(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        $qp = $request->getQueryParams();
        $p = Pagination::fromQuery($qp, 50);
        $statusFilter = isset($qp['status']) ? (string) $qp['status'] : '';
        if (!in_array($statusFilter, self::TX_STATUS_FILTER_VALUES, true)) {
            $statusFilter = '';
        }
        $postingFilter = isset($qp['posting_status']) ? (string) $qp['posting_status'] : '';
        if (!in_array($postingFilter, self::TX_POSTING_FILTER_VALUES, true)) {
            $postingFilter = '';
        }
        // Normalize porovnání account_number — viz `list()` komentář.
        // POZOR: explicit columns (ne `bs.*`) — file_content je MEDIUMBLOB se surovými
        // CP1250 bajty GPC souboru a Json::ok() na něj padá s "Malformed UTF-8" když
        // se to dostane do json_encode. Místo toho exposujeme jen `has_file` flag,
        // bajty se stahují přes /download endpoint.
        $stmt = $this->db->pdo()->prepare(
            "SELECT bs.id, bs.source, bs.file_name, bs.file_hash, bs.account_number, bs.bank_code,
                    bs.currency, bs.statement_number, bs.statement_date,
                    bs.prev_balance, bs.curr_balance, bs.credit_total, bs.debit_total,
                    bs.transaction_count, bs.matched_count,
                    bs.imported_at, bs.imported_by,
                    (bs.file_content IS NOT NULL) AS has_file,
                    (bs.pdf_content IS NOT NULL) AS has_pdf, bs.pdf_name,
                    " . StatementAccountLabel::sql('bs') . " AS account_label
               FROM bank_statements bs
              WHERE bs.id = ?
                AND " . \MyInvoice\Repository\BankStatementOwnershipResolver::sql()
        );
        $stmt->execute(array_merge(
            [$sid, $id],
            \MyInvoice\Repository\BankStatementOwnershipResolver::params($sid),
        ));
        $s = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$s) return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);

        // Filtr dle stavu spárování (server-side — viz FE statusFilter) + stránkování.
        // total (transactions_meta.total) je COUNT přes STEJNÝ filtr, bez LIMIT.
        $txWhere = StatementTransactionScope::sql($id);
        $txParams = [];
        if ($statusFilter !== '') {
            $txWhere .= ' AND bt.match_status = ?';
            $txParams[] = $statusFilter;
            if ($statusFilter === 'unmatched') {
                $txWhere .= ' AND ' . BankNoticeLifecycle::activeSql('bt')
                    . ' AND NOT ' . NonInvoiceBankTransactionScope::sql($sid, 'bt.id');
            }
        }
        if ($postingFilter !== '') {
            $exists = BankTransactionPostingScope::existsSql($sid, 'bt.id');
            if ($postingFilter === 'posted') {
                $txWhere .= ' AND ' . $exists;
            } else {
                $txWhere .= " AND bt.source = 'statement' AND bt.match_status <> 'ignored' AND NOT " . $exists;
            }
        }

        [$searchSql, $searchParams] = \MyInvoice\Service\Bank\BankTransactionSearch::sql($qp['q'] ?? null);
        if ($searchSql !== '') {
            $txWhere .= ' AND ' . $searchSql;
            array_push($txParams, ...$searchParams);
        }
        try {
            $documentQuery = DocumentListQuery::fromRequest($request, DocumentListQuery::BANK, $this->dimensions);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        if ($documentQuery !== null) {
            [$filterSql, $filterParams] = $documentQuery->predicate($sid);
            if ($filterSql !== '') {
                $txWhere .= ' AND ' . $filterSql;
                array_push($txParams, ...$filterParams);
            }
        }

        $sort = \MyInvoice\Service\Bank\BankTransactionSort::fromQuery(
            $qp,
            ['posted_at', 'amount', 'variable_symbol', 'counterparty', 'invoice', 'status', 'posting'],
        );
        $orderBy = \MyInvoice\Service\Bank\BankTransactionSort::orderBySql($sort['key'], $sort['dir'], $sid);

        $txCountStmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id WHERE $txWhere");
        $txCountStmt->execute($txParams);
        $txTotal = (int) $txCountStmt->fetchColumn();
        $insights = $documentQuery === null ? [] : DocumentListInsights::read($this->db->pdo(), $documentQuery,
            'bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id', $txWhere, $txParams, $sid);

        // LIMIT/OFFSET inlinujeme jako validované inty (vzor StockItemRepository::list) —
        // native prepared statements neumí LIMIT/OFFSET s parametrem typu string.
        $txStmt = $this->db->pdo()->prepare(
            'SELECT bt.*, (NOT ' . BankNoticeLifecycle::activeSql('bt') . ') AS notice_superseded,
                    i.id AS matched_invoice_id, i.varsymbol AS matched_varsymbol, i.amount_to_pay AS matched_invoice_amount,
                    i.client_id, c.company_name AS matched_client_name,
                    p.id AS matched_purchase_invoice_id,
                    COALESCE(NULLIF(p.vendor_invoice_number, \'\'), p.varsymbol) AS matched_purchase_ref,
                    vc.company_name AS matched_vendor_name
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
          LEFT JOIN invoices i ON i.id = bt.matched_invoice_id AND i.supplier_id = ' . $sid . '
          LEFT JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
          LEFT JOIN (SELECT bank_transaction_id, MIN(id) AS min_id
                       FROM payment_matches GROUP BY bank_transaction_id) pmx
                 ON pmx.bank_transaction_id = bt.id
          LEFT JOIN payment_matches pm ON pm.id = pmx.min_id
          LEFT JOIN purchase_invoices p ON p.id = pm.purchase_invoice_id AND p.supplier_id = ' . $sid . '
          LEFT JOIN clients vc ON vc.id = p.vendor_id AND vc.supplier_id = p.supplier_id
              WHERE ' . $txWhere . '
           ORDER BY ' . $orderBy . '
              LIMIT ' . $p['per_page'] . ' OFFSET ' . $p['offset']
        );
        $txStmt->execute($txParams);
        $transactions = $txStmt->fetchAll(\PDO::FETCH_ASSOC);

        // Sloučená úhrada (split): jedna transakce může mít platby na VÍCE vystavených
        // faktur (migrace 0119). Doplň seznam spárovaných faktur z invoice_payments —
        // u běžného 1:1 párování je v něm jeden prvek, u splitu víc. Zdroj pravdy pro
        // zobrazení, kdo všechno byl touto platbou uhrazen.
        $matchedByTx = [];
        $matchedPurchasesByTx = [];
        $matchedOtherItemsByTx = [];
        $txIds = array_map(static fn ($t) => (int) $t['id'], $transactions);
        if ($txIds !== []) {
            $ph = implode(',', array_fill(0, count($txIds), '?'));
            $mp = $this->db->pdo()->prepare(
                "SELECT p.bank_transaction_id AS tx_id, p.invoice_id, p.amount,
                        i.varsymbol, i.invoice_type, c.company_name AS client_name
                   FROM invoice_payments p
                   JOIN invoices i ON i.id = p.invoice_id
              LEFT JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
                  WHERE i.supplier_id = $sid AND p.bank_transaction_id IN ($ph)
               ORDER BY p.id"
            );
            $mp->execute($txIds);
            foreach ($mp->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $matchedByTx[(int) $r['tx_id']][] = [
                    'invoice_id'   => (int) $r['invoice_id'],
                    'varsymbol'    => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
                    'invoice_type' => (string) $r['invoice_type'],
                    'amount'       => (float) $r['amount'],
                    'client_name'  => $r['client_name'] !== null ? (string) $r['client_name'] : null,
                ];
            }

            $matchedPurchasesByTx = PurchasePaymentMatchReader::byTransactions($this->db->pdo(), $sid, $txIds);
            $matchedOtherItemsByTx = OtherItemPaymentMatchReader::byTransactions($this->db->pdo(), $sid, $txIds);
            $matchedMembershipByTx = OtherItemPaymentMatchReader::membershipByTransactions($this->db->pdo(), $sid, $txIds);
        }

        // Automatizace: stav zaúčtování per transakce (jen double_entry, §3.7 #6).
        $postingByTx = $this->loadPostingInfo($sid, $txIds);
        // Platba kartou → karta firmy a její držitel (podle koncovky a data pohybu).
        $cardByTx = (new \MyInvoice\Repository\PaymentCardRepository($this->db))->resolveForTransactions($sid, $transactions);
        // Dimenze pohybu (Firma → Dimenze) jako štítky přímo v řádku; dřív byly
        // vidět jen po rozbalení dokladů pohybu v nabídce „…".
        $dimensionsByTx = (new \MyInvoice\Repository\DimensionAssignmentRepository($this->db))
            ->headerDimensionsIfEnabled($sid, 'bank_transaction', $txIds);
        $ruleDimensionTypes = $dimensionsByTx !== null
            ? (new \MyInvoice\Service\Accounting\Dimension\BankRuleDimensions($this->db))->typesFor($sid, $txIds)
            : [];

        foreach ($transactions as &$t) {
            $t['card'] = $cardByTx[(int) $t['id']] ?? null;
            $t['id'] = (int) $t['id'];
            $t['amount'] = (float) $t['amount'];
            $t['notice_superseded'] = (bool) $t['notice_superseded'];
            $t['balance'] = isset($t['balance']) ? (float) $t['balance'] : null;
            $t['matched_invoice_id'] = $t['matched_invoice_id'] !== null ? (int) $t['matched_invoice_id'] : null;
            $t['matched_purchase_invoice_id'] = $t['matched_purchase_invoice_id'] !== null ? (int) $t['matched_purchase_invoice_id'] : null;
            $t['matched_purchase_ref'] = isset($t['matched_purchase_ref']) && $t['matched_purchase_ref'] !== null ? (string) $t['matched_purchase_ref'] : null;
            $t['matched_vendor_name'] = isset($t['matched_vendor_name']) && $t['matched_vendor_name'] !== null ? (string) $t['matched_vendor_name'] : null;
            $t['matched_invoices'] = $matchedByTx[$t['id']] ?? [];
            $t['matched_purchase_invoices'] = $matchedPurchasesByTx[$t['id']] ?? [];
            $t['matched_other_items'] = $matchedOtherItemsByTx[$t['id']] ?? [];
            $t['matched_membership_claims'] = array_map(static function (array $claim): array {
                unset($claim['pairing_id'], $claim['entry_id']);
                return $claim;
            }, $matchedMembershipByTx[$t['id']] ?? []);
            $t['posting'] = $postingByTx[$t['id']] ?? null;
            // Stav zpracování po importu nese výpis (`processing_failed`), ne pohyb.
            unset($t['processing_pending_at'], $t['processing_error']);
            if ($dimensionsByTx !== null) {
                $t['dimensions'] = (object) ($dimensionsByTx[$t['id']] ?? []);
                $t['rule_dimension_types'] = $ruleDimensionTypes[$t['id']] ?? [];
            }
        }
        unset($t);
        $s['id'] = (int) $s['id'];
        $s['has_file'] = (bool) ($s['has_file'] ?? false);
        $s['has_pdf'] = (bool) ($s['has_pdf'] ?? false);
        $monthlyEvidence = new \MyInvoice\Service\Bank\BankApiMonthlyStatements($this->db->pdo());
        $s['evidence_pdfs'] = $monthlyEvidence->evidencePdfs($id, $sid);
        $s['evidence_statements'] = $monthlyEvidence->evidenceStatements($id, $sid);
        $s['api_evidence'] = $monthlyEvidence->isEvidence($id);
        $s['transactions'] = $this->clientAccess->redactTransactions($request, $transactions);
        $summary = $this->db->pdo()->query(
            "SELECT COUNT(*) AS total, SUM(bt.match_status IN ('auto_exact', 'auto_partial', 'manual')) AS matched,
                    SUM(NOT " . BankNoticeLifecycle::activeSql('bt') . ") AS superseded
             FROM bank_transactions bt WHERE " . StatementTransactionScope::sql($id)
        )->fetch(\PDO::FETCH_ASSOC);
        $s['transaction_count'] = (int) $summary['total'];
        $s['matched_count'] = (int) $summary['matched'];
        $s['superseded_count'] = (int) $summary['superseded'];
        // Stránkování transakcí — FE dělá „Načíst další" (viz `transactions_meta.pages`).
        // `transaction_count` v hlavičce zůstává CELKOVÝ počet transakcí výpisu (bez filtru).
        $s['transactions_meta'] = Pagination::meta($txTotal, $p['page'], $p['per_page']);
        if ($insights !== []) {
            $s['insights'] = $insights;
        }
        // Souhrny počítané přes VŠECHNY transakce výpisu (ne jen aktuálně načtenou stránku),
        // ať zůstanou správně i po zapnutí stránkování (dřív FE počítal z plného pole).
        $s['pending_posting_count'] = $this->statementPendingPostingCount($sid, $id);
        $processing = StatementProcessingState::forStatement($this->db->pdo(), $id);
        $s['unprocessed_count'] = $processing['unprocessed_count'];
        $s['processing_failed'] = $processing['unprocessed_count'] > 0;
        $s['processing_error'] = $processing['processing_error'];
        $s['notice_summary'] = (string) ($s['source'] ?? '') === 'email_notice'
            ? $this->statementNoticeSummary($id)
            : null;
        $s['balance_calculation'] = null;
        if (\MyInvoice\Service\Bank\BankStatementSource::isStatement((string) $s['source'])) {
            $this->healPdfBalances([$id]);
            $s['balance_calculation'] = (new \MyInvoice\Service\Bank\StatementBalanceService($this->db))->summary($sid, $id);
        }
        return Json::ok($response, $s);
    }

    /**
     * Souhrn pro měsíční avízo-výpis (source='email_notice'): disponibilní zůstatek
     * z NEJNOVĚJŠÍHO avíza, které ho neslo, + součty příjmů/výdajů PŘES VŠECHNY
     * transakce výpisu (nezávisle na stránkování/filtru v detailu).
     *
     * @return array{balance: float|null, balance_at: string|null, credit: float, debit: float}
     */
    private function statementNoticeSummary(int $statementId): array
    {
        $pdo = $this->db->pdo();

        $sums = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN amount >= 0 THEN amount ELSE 0 END), 0) AS credit,
                    COALESCE(SUM(CASE WHEN amount <  0 THEN -amount ELSE 0 END), 0) AS debit
               FROM bank_transactions WHERE statement_id = ?"
        );
        $sums->execute([$statementId]);
        $sumRow = $sums->fetch(\PDO::FETCH_ASSOC) ?: ['credit' => 0, 'debit' => 0];

        $last = $pdo->prepare(
            "SELECT balance, posted_at FROM bank_transactions
              WHERE statement_id = ? AND balance IS NOT NULL
           ORDER BY posted_at DESC, id DESC LIMIT 1"
        );
        $last->execute([$statementId]);
        $lastRow = $last->fetch(\PDO::FETCH_ASSOC);

        return [
            'balance'    => $lastRow !== false ? (float) $lastRow['balance'] : null,
            'balance_at' => $lastRow !== false ? (string) $lastRow['posted_at'] : null,
            'credit'     => (float) $sumRow['credit'],
            'debit'      => (float) $sumRow['debit'],
        ];
    }

    /**
     * Počet skutečných transakcí VÝPISU (ne jen načtené stránky) bez aktivního
     * účetního zápisu. Zahrnuje i pohyby, pro které nevznikl návrh kontace;
     * ignorované položky a provizorní e-mailová avíza se neúčtují.
     * `0` u fakturačního tenanta (jednoduchá evidence) — bez double_entry posting nedává smysl.
     */
    private function statementPendingPostingCount(int $supplierId, int $statementId): int
    {
        $pdo = $this->db->pdo();
        $mode = $pdo->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $mode->execute([$supplierId]);
        if ((string) $mode->fetchColumn() !== 'double_entry') {
            return 0;
        }

        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
               FROM bank_transactions bt
              WHERE " . StatementTransactionScope::sql($statementId) . "
                AND bt.source = 'statement'
                AND bt.match_status <> 'ignored'
                AND NOT " . BankTransactionPostingScope::existsSql($supplierId, 'bt.id')
        );
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * POST /api/bank-transactions/{id}/create-purchase-invoice
     *
     * Založí KONCEPT přijaté faktury (doklad o úhradě) z ODCHOZÍ bankovní transakce.
     * Spáruje dodavatele dle názvu protistrany, jinak ho založí (minimální). Předvyplní
     * fakturu (částka, datum, VS, měna, popis) a vrátí ID k otevření v editoru. Žádné
     * automatické párování ani placení — jen draft k revizi + nahrání PDF.
     */
    public function createPurchaseInvoice(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'purchase_invoices.create', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
        }
        return $this->withCurrentBankSource($request, $response, (int) ($args['id'] ?? 0), false,
            fn (): Response => $this->createPurchaseInvoiceWithCurrentSource($request, $response, $args));
    }

    private function createPurchaseInvoiceWithCurrentSource(Request $request, Response $response, array $args): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $txId = (int) ($args['id'] ?? 0);
        if (!$this->txBelongsToCurrentSupplier($request, $txId)) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }
        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) ($user['id'] ?? 0);
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare(
            'SELECT bt.amount, bt.posted_at, bt.variable_symbol, bt.counterparty_name,
                    bt.counterparty_account, bt.description, bs.account_number
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ? FOR UPDATE'
        );
        $stmt->execute([$txId]);
        $tx = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$tx) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }
        if ((float) $tx['amount'] >= 0) {
            return Json::error($response, 'not_outgoing',
                'Přijatou fakturu lze založit jen z odchozí (záporné) platby.', 400);
        }

        $gross = round(abs((float) $tx['amount']), 2);
        $postedAt = (string) ($tx['posted_at'] ?? date('Y-m-d'));
        $name = trim((string) ($tx['counterparty_name'] ?? ''));
        [$currencyId, $currencyCode] = $this->resolveStatementCurrency($supplierId, (string) ($tx['account_number'] ?? ''));

        // Dodavatele NEzakládáme — musí existovat a uživatel ho vybral ve VendorPickeru
        // (vč. tlačítka „nový dodavatel"). Backend jen ověří, že patří tenantovi.
        $vendorId = (int) (((array) ($request->getParsedBody() ?? []))['vendor_id'] ?? 0);
        if ($vendorId <= 0) {
            return Json::error($response, 'vendor_required', 'Vyber dodavatele.', 400);
        }
        $vchk = $pdo->prepare('SELECT supplier_id FROM clients WHERE id = ?');
        $vchk->execute([$vendorId]);
        if ((int) $vchk->fetchColumn() !== $supplierId) {
            return Json::error($response, 'vendor_not_found', 'Dodavatel neexistuje.', 400);
        }
        $pdo->prepare('UPDATE clients SET is_vendor = 1 WHERE id = ? AND is_vendor = 0')->execute([$vendorId]);

        // VS patří do pole varsymbol; vendor_invoice_number (povinné + součást unikátního
        // klíče uq_pi_vendor_invoice) nesmíme plnit VS — kolidovalo by. Dáme unikátní
        // placeholder BANK-{txId}, skutečné číslo dokladu doplní uživatel po nahrání PDF.
        $varsymbol = mb_substr(trim((string) ($tx['variable_symbol'] ?? '')), 0, 20) ?: null;
        $vendorInvoiceNumber = 'BANK-' . $txId;
        $descr = trim((string) ($tx['description'] ?? '')) ?: ($name ?: 'Platba z bankovního výpisu');

        // Už existuje koncept z této transakce? (opakované kliknutí) → přátelská hláška místo 500.
        $dupe = $pdo->prepare(
            'SELECT id FROM purchase_invoices
              WHERE supplier_id = ? AND vendor_id = ? AND vendor_invoice_number = ? LIMIT 1'
        );
        $dupe->execute([$supplierId, $vendorId, $vendorInvoiceNumber]);
        if ($existingId = (int) $dupe->fetchColumn()) {
            return Json::error($response, 'already_exists',
                'Z této transakce už koncept přijaté faktury existuje (#' . $existingId . ').', 409);
        }

        $piId = $this->purchaseRepo->createDraft([
            'vendor_id'             => $vendorId,
            'vendor_invoice_number' => $vendorInvoiceNumber,
            'varsymbol'             => $varsymbol,
            'document_kind'         => 'invoice',
            'issue_date'            => $postedAt,
            'tax_date'              => $postedAt,
            'due_date'              => $postedAt,
            'received_at'           => $postedAt,
            // C6 (§ 73/1/a): received_at je odvozené z bankovní transakce, ne vědomé zadání
            // data držení dokladu účetní → 'import' (období odpočtu dle DUZP/vystavení).
            'received_at_source'    => 'import',
            'currency_id'           => $currencyId,
            'note_above_items'      => 'Předvyplněno z bankovního výpisu (tx #' . $txId . '). Zkontroluj DPH + nahraj PDF.',
        ], $userId, $supplierId);

        // Jedna položka v hrubé částce, sazba 0 % → total = uhrazená částka (po nahrání
        // PDF uživatel upraví rozpad DPH / položky).
        $zeroRateId = (int) ($pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->purchaseRepo->replaceItems($piId, [[
            'description'            => mb_substr($descr, 0, 255),
            'quantity'               => 1,
            'unit'                   => 'ks',
            'unit_price_without_vat' => $gross,
            'vat_rate_id'            => $zeroRateId ?: null,
            'order_index'            => 0,
        ]]);
        $this->purCalc->recompute($piId);

        // Spáruj platbu na nově vzniklou přijatou fakturu (manuální, user-initiated klikem).
        // Draft fakturu neoznačujeme jako paid — to udělá uživatel po finalizaci; jen vazba.
        $own = self::beginAtomic($pdo, 'bank_purchase_match');
        try {
            $pdo->prepare(
                "INSERT INTO payment_matches
                    (supplier_id, bank_transaction_id, purchase_invoice_id, amount, match_type, matched_by_user_id)
                 VALUES (?, ?, ?, ?, 'manual', ?)"
            )->execute([$supplierId, $txId, $piId, $gross, $userId ?: null]);
            $pdo->prepare(
                "UPDATE bank_transactions SET match_status = 'manual', matched_at = NOW(), matched_by = ? WHERE id = ?"
            )->execute([$userId ?: null, $txId]);
            self::commitAtomic($pdo, $own, 'bank_purchase_match');
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, 'bank_purchase_match', $e);
            throw $e;
        }
        $this->clientBankAccounts->captureForPurchaseInvoiceTransaction($piId, $txId);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.purchase_draft_created', $userId, 'purchase_invoice', $piId, [
            'bank_transaction_id' => $txId, 'vendor_id' => $vendorId,
        ], $ip, $request->getHeaderLine('User-Agent'));

        return Json::ok($response, [
            'purchase_invoice_id' => $piId,
            'vendor_id'           => $vendorId,
            'currency'            => $currencyCode,
        ], 201);
    }

    /**
     * POST /api/bank-transactions/{id}/document-request
     *
     * Založí document_requests jedním klikem z nespárované transakce (Fáze F, audit
     * 2026-07) — popis se předvyplní z částky/data transakce, účetní ho může upravit.
     */
    public function createDocumentRequest(Request $request, Response $response, array $args): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!RequestAuthorization::allows($request, 'documents.requests', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
        }
        $txId = (int) ($args['id'] ?? 0);
        if (!$this->txBelongsToCurrentSupplier($request, $txId)) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }
        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) ($user['id'] ?? 0);

        $stmt = $this->db->pdo()->prepare('SELECT amount, posted_at, currency FROM bank_transactions WHERE id = ?');
        $stmt->execute([$txId]);
        $tx = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$tx) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $amount = round(abs((float) $tx['amount']), 2);
        $postedAt = (string) ($tx['posted_at'] ?? date('Y-m-d'));
        $defaultDescription = sprintf(
            'Chybí doklad k platbě %s %s z %s',
            number_format($amount, 2, ',', ' '),
            (string) ($tx['currency'] ?? 'CZK'),
            (new \DateTimeImmutable($postedAt))->format('j. n. Y'),
        );
        $description = trim((string) ($body['description'] ?? '')) ?: $defaultDescription;
        $deadline = trim((string) ($body['deadline'] ?? '')) ?: null;

        $id = $this->documentRequests->create($supplierId, [
            'description'         => mb_substr($description, 0, 500),
            'amount'               => $amount,
            'context_date'         => $postedAt,
            'deadline'             => $deadline,
            'bank_transaction_id'  => $txId,
        ], $userId ?: null);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('document_request.created', $userId ?: null, 'document_request', $id, [
            'bank_transaction_id' => $txId,
        ], $ip, $request->getHeaderLine('User-Agent'), $supplierId);

        return Json::ok($response, $this->documentRequests->find($id, $supplierId), 201);
    }

    /**
     * Měna dle účtu výpisu (normalizovaný match na currencies.account_number), fallback CZK.
     *
     * @return array{0:int, 1:string} [currency_id, code]
     */
    private function resolveStatementCurrency(int $supplierId, string $accountNumber): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, code, account_number FROM currencies WHERE supplier_id = ? AND is_active = 1
              ORDER BY is_default DESC, id ASC'
        );
        $stmt->execute([$supplierId]);
        $all = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($all as $c) {
            if (!empty($c['account_number'])
                && \MyInvoice\Service\Bank\AccountNumberNormalizer::equals((string) $c['account_number'], $accountNumber)) {
                return [(int) $c['id'], (string) $c['code']];
            }
        }
        foreach ($all as $c) {
            if ($c['code'] === 'CZK') return [(int) $c['id'], 'CZK'];
        }
        return $all ? [(int) $all[0]['id'], (string) $all[0]['code']] : [0, 'CZK'];
    }

    private function withCurrentBankSource(Request $request, Response $response, int $id, bool $statement, callable $work): Response
    {
        if ($statement && !RequestAuthorization::allows($request, 'bank', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pouze admin smí mazat výpisy.', 403);
        }
        $pdo = $this->db->pdo();
        $savepoint = $statement ? 'bank_statement_owner' : 'bank_transaction_owner';
        $own = self::beginAtomic($pdo, $savepoint);
        try {
            $supplierId = SupplierGuard::currentId($request);
            $source = $statement ? $this->bankPosting->lockStatement($supplierId, $id)
                : $this->bankPosting->lockTransaction($supplierId, $id);
            if ($source === null) {
                self::rollbackAtomic($pdo, $own, $savepoint);
                return Json::error($response, 'not_found', $statement ? 'Výpis nenalezen.' : 'Transakce nenalezena.', 404);
            }
            $result = $work();
            if ($result->getStatusCode() >= 400) self::rollbackAtomic($pdo, $own, $savepoint);
            else self::commitAtomic($pdo, $own, $savepoint);
            return $result;
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            if ($e instanceof \MyInvoice\Service\Accounting\PostingException) return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
            throw $e;
        }
    }

    private function lockOwnedTransaction(Request $request, int $txId): array
    {
        $tx = $this->bankPosting->lockTransaction(SupplierGuard::currentId($request), $txId);
        if ($tx === null) throw new \DomainException('Transakce nenalezena.', 404);
        return $tx;
    }

    private function assertUnallocated(array $tx): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT
            EXISTS (SELECT 1 FROM invoice_payments WHERE bank_transaction_id = ?) OR
            EXISTS (SELECT 1 FROM payment_matches WHERE bank_transaction_id = ?) OR
            EXISTS (SELECT 1 FROM payroll_payment_matches WHERE bank_transaction_id = ?) OR
            EXISTS (SELECT 1 FROM other_item_allocations WHERE bank_transaction_id = ?) OR
            EXISTS (SELECT 1 FROM tax_advance_schedules WHERE matched_transaction_id = ?) OR
            EXISTS (SELECT 1 FROM bank_transfer_matches WHERE in_transaction_id = ? OR out_transaction_id = ?) OR
            EXISTS (SELECT 1 FROM gopay_clearings WHERE bank_transaction_id = ? OR payout_match_transaction_id = ?)');
        $stmt->execute(array_fill(0, 9, $tx['id']));
        if ($tx['matched_invoice_id'] !== null || (bool) $stmt->fetchColumn()) {
            throw new \DomainException('Pohyb má navázanou úhradu. Nejprve zrušte párování.', 409);
        }
    }

    /**
     * Ověří, že bank_transaction patří aktuálnímu supplier-i (vlastnictví se dědí
     * z hlavičky výpisu). Vrací true / false; nevyhazuje výjimku, caller pak vrátí 404.
     *
     * Sjednocený check pro všechny mutující ops na bank_transactions (match/ignore/unmatch).
     * Bez tohoto guardu by accountant z S1 mohl měnit transakce S2 (CWE-639 BOLA, security
     * report @andrejtomci #1). Rozhodnutí dělá
     * {@see \MyInvoice\Repository\BankStatementOwnershipResolver} (SEC-01).
     */
    private function txBelongsToCurrentSupplier(Request $request, int $txId, bool $currentRead = false): bool
    {
        return $this->ownership->transactionOwned($txId, SupplierGuard::currentId($request), $currentRead);
    }

    public function matchSuggestions(Request $request, Response $response, array $args): Response
    {
        $statementId = (int) ($args['id'] ?? 0);
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0 || !$this->statementOwned($statementId, $supplierId)) {
            return Json::error($response, 'not_found', 'Výpis nebyl nalezen.', 404);
        }

        try {
            $suggestions = $this->matchV2->listForStatement($statementId, $supplierId);
            return Json::ok($response, ['suggestions' => self::visibleSuggestions($request, $suggestions)]);
        } catch (\Throwable) {
            return Json::error($response, 'match_suggestions_failed', 'Návrhy párování se nepodařilo načíst.', 500);
        }
    }

    /** Nejvyšší počet výpisů v jednom dávkovém dotazu na návrhy párování. */
    public const MATCH_SUGGESTIONS_BATCH_LIMIT = 200;

    /**
     * GET /api/bank-match-suggestions?statement_ids=1,2,3
     *
     * Čekající návrhy párování pro více výpisů jedním požadavkem (stránka „Všechny
     * pohyby" zobrazuje pohyby napříč výpisy a dřív se ptala po jednom výpisu).
     * Stejný tvar dat, oprávnění i filtr klientské role jako návrhy jednoho výpisu;
     * cizí a neexistující výpisy se tiše vynechají.
     */
    public function matchSuggestionsBatch(Request $request, Response $response): Response
    {
        $raw = $request->getQueryParams()['statement_ids'] ?? '';
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^[1-9][0-9]{0,18}$/D', $part) !== 1) {
                return Json::error($response, 'validation_failed', 'Parametr statement_ids musí být seznam ID výpisů oddělených čárkou.', 422);
            }
            $ids[(int) $part] = true;
        }
        if ($ids === []) {
            return Json::error($response, 'validation_failed', 'Zadejte alespoň jeden výpis v parametru statement_ids.', 422);
        }
        if (count($ids) > self::MATCH_SUGGESTIONS_BATCH_LIMIT) {
            return Json::error($response, 'validation_failed',
                'Najednou lze načíst návrhy nejvýš pro ' . self::MATCH_SUGGESTIONS_BATCH_LIMIT . ' výpisů.', 422);
        }
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0) {
            return Json::ok($response, ['suggestions' => []]);
        }

        try {
            $owned = $this->ownership->ownedStatementIdsAmong($supplierId, array_keys($ids));
            $suggestions = $owned === [] ? [] : $this->matchV2->listForStatements($owned, $supplierId);
            return Json::ok($response, ['suggestions' => self::visibleSuggestions($request, $suggestions)]);
        } catch (\Throwable) {
            return Json::error($response, 'match_suggestions_failed', 'Návrhy párování se nepodařilo načíst.', 500);
        }
    }

    /**
     * Klientská role vidí jen návrhy, jejichž všechny kandidáty smí číst.
     *
     * @param list<array<string,mixed>> $suggestions
     * @return list<array<string,mixed>>
     */
    private static function visibleSuggestions(Request $request, array $suggestions): array
    {
        if (!RequestAuthorization::isClientType($request)) {
            return $suggestions;
        }
        return array_values(array_filter($suggestions, static fn (array $suggestion): bool =>
            $suggestion['candidates'] !== [] && array_all($suggestion['candidates'], static fn (array $candidate): bool =>
                ClientBankAccess::canRead($request, (string) ($candidate['type'] ?? '')))));
    }

    public function acceptMatchSuggestion(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění párovat bankovní transakce.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $candidateIndex = (int) ($body['candidate_index'] ?? 0);

        if (RequestAuthorization::isRestrictedBearer($request)) {
            $owner = $this->db->pdo()->prepare('SELECT bank_transaction_id FROM bank_match_suggestions WHERE id = ? AND supplier_id = ?');
            $owner->execute([(int) ($args['id'] ?? 0), $supplierId]);
            $suggestedTxId = (int) $owner->fetchColumn();
            $guard = $suggestedTxId > 0 ? $this->tokenJournalChangeError($request, $response, $suggestedTxId, false) : null;
            if ($guard !== null) {
                return $guard;
            }
        }

        try {
            $result = $this->matchV2->accept((int) ($args['id'] ?? 0), $supplierId, $userId, $candidateIndex,
                RequestAuthorization::isClientType($request) ? fn (array $candidate, array $transaction) => $this->clientAccess->assertAvailableCandidate($request, $candidate, $transaction) : null);
            $transactionId = (int) ($result['bank_transaction_id'] ?? 0);
            $posting = $transactionId > 0 ? $this->postAfterMatch($request, $transactionId, $userId) : null;
            $result['posting'] = RequestAuthorization::isClientType($request) ? null : $posting;
            return Json::ok($response, $result);
        } catch (\DomainException $e) {
            return Json::error($response, 'forbidden_document', $e->getMessage(), self::domainHttpStatus($e));
        } catch (MatchSuggestionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($this->db->pdo(), $e)) {
                throw $e;
            }
            return Json::error($response, 'match_accept_failed', 'Potvrzení návrhu párování selhalo.', 500);
        }
    }

    public function rejectMatchSuggestion(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění párovat bankovní transakce.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $reason = isset($body['reason']) ? (string) $body['reason'] : null;

        try {
            $this->matchV2->reject((int) ($args['id'] ?? 0), $supplierId, $userId, $reason,
                RequestAuthorization::isClientType($request) ? fn (array $candidate) => $this->clientAccess->assertCandidate($request, $candidate) : null);
            return Json::ok($response, ['rejected' => true]);
        } catch (\DomainException $e) {
            return Json::error($response, 'forbidden_document', $e->getMessage(), self::domainHttpStatus($e));
        } catch (MatchSuggestionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable) {
            return Json::error($response, 'match_reject_failed', 'Zamítnutí návrhu párování selhalo.', 500);
        }
    }

    /**
     * Návrh faktur ke spárování dle částky + data (±14 dní), když transakce nemá
     * VS nebo VS nesedí. Prohledá vystavené i přijaté faktury — kvůli dobropisům
     * může příchozí platba patřit k přijaté faktuře a naopak, takže směr (znaménko)
     * nefiltrujeme. Zahrnuje i zaplacené faktury (duplicitní/druhá platba, doplatek).
     *
     * Měna: cizoměnová faktura placená z CZK účtu se porovnává přes kurz faktury
     * (CZK = částka × kurz) s relativní tolerancí (bankovní spread + drift). Vrací
     * seznam k výběru vč. přepočtené částky; ruční zadání VS zůstává druhou možností.
     *
     * Když v ±14 dnech nic nesedí, automaticky zkusí širší okno (±90 dní) a navíc
     * povolí i shodu na syrovou částku bez FX převodu (klient zaplatil "stejné číslo"
     * z cizoměnového účtu, aniž by šlo o skutečný kurzový přepočet — časté u
     * zahraničních plateb, kde odesílatel jen přepíše částku bez ohledu na měnu).
     * Takové kandidáty FE označí příznakem `currency_mismatch`.
     *
     * GET /api/bank-transactions/{id}/match-candidates → { candidates: [...], fallback: bool }
     */
    public function matchCandidates(Request $request, Response $response, array $args): Response
    {
        $txId = (int) ($args['id'] ?? 0);
        if (!$this->txBelongsToCurrentSupplier($request, $txId)) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }

        $sid = SupplierGuard::currentId($request);
        $pdo = $this->db->pdo();

        // Efektivní měna transakce = měna transakce, jinak měna výpisu (= měna účtu), jinak CZK.
        $stmt = $pdo->prepare(
            "SELECT bt.amount, bt.posted_at, bt.card_last4,
                    UPPER(COALESCE(NULLIF(bt.currency,''), NULLIF(bs.currency,''), 'CZK')) AS ccy
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ?"
        );
        $stmt->execute([$txId]);
        $tx = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $txAmount = abs((float) ($tx['amount'] ?? 0));
        $posted   = (string) ($tx['posted_at'] ?? date('Y-m-d'));
        $txCcy    = (string) ($tx['ccy'] ?? 'CZK');
        if ($txAmount <= 0.0) {
            return Json::ok($response, ['candidates' => [], 'fallback' => false]);
        }

        $query = $request->getQueryParams();
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 100) : '';
        if ($search !== '') {
            $types = [];
            if (RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)) $types[] = 'invoice';
            if (RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)) $types[] = 'purchase_invoice';
            $candidates = (new \MyInvoice\Service\Bank\BankMatchSearch($this->db))->searchDocuments(
                $sid, (float) $tx['amount'], $txCcy, $search, $types, batchOnly: ($query['batch'] ?? '') === '1', transactionId: $txId,
            );
            return Json::ok($response, ['candidates' => $candidates, 'fallback' => false]);
        }

        $candidates = $this->searchMatchCandidates($sid, $txId, $posted, $txAmount, $txCcy, self::CANDIDATE_DAY_WINDOW, false, ($tx['card_last4'] ?? null) !== null);
        if (RequestAuthorization::isClientType($request)) {
            $candidates = array_values(array_filter($candidates, static fn (array $candidate): bool => ClientBankAccess::canRead($request, (string) $candidate['type'])));
        }
        $fallback = false;
        if ($candidates === []) {
            $fallback = true;
            $candidates = $this->searchMatchCandidates($sid, $txId, $posted, $txAmount, $txCcy, self::CANDIDATE_FALLBACK_DAY_WINDOW, true, ($tx['card_last4'] ?? null) !== null);
        }

        if (RequestAuthorization::isClientType($request)) {
            $candidates = array_values(array_filter($candidates, static fn (array $candidate): bool => ClientBankAccess::canRead($request, (string) $candidate['type'])));
        }
        return Json::ok($response, ['candidates' => $candidates, 'fallback' => $fallback]);
    }

    /**
     * @return list<array{type:string,id:int,ref:?string,amount:float,currency:string,
     *   converted_amount:?float,converted_currency:?string,issue_date:string,due_date:string,
     *   party:?string,paid:bool,currency_mismatch:bool}>
     */
    private function searchMatchCandidates(int $sid, int $txId, string $posted, float $txAmount, string $txCcy, int $win, bool $allowRawAmountFallback, bool $card = false): array
    {
        $pdo = $this->db->pdo();

        // Otevřené i zaplacené doklady v okně ±N dní (vydané + přijaté). 'paid' zahrnujeme,
        // ručně označenou úhradu bankovní pohyb teprve doloží. Doklad, který už plně kryje
        // jiná platba (banka, pokladna, zápočet), mezi návrhy nepatří: další pohyb by byl
        // druhá úhrada. Najde ho jen vyhledávání a párování pak vyžaduje potvrzení
        // ({@see \MyInvoice\Service\Bank\DuplicatePaymentGuard}).
        // Částku NEfiltrujeme v SQL — kvůli cizí měně se porovnává přes kurz až v PHP.
        $issuedSettled = \MyInvoice\Service\Bank\DuplicatePaymentGuard::issuedSettledSql('i', $txId);
        $purchaseSettled = \MyInvoice\Service\Bank\DuplicatePaymentGuard::purchaseSettledSql('p', $txId);
        $issued = "SELECT 'invoice' AS mtype, i.id, i.varsymbol AS ref, i.amount_to_pay AS amount,
                          i.exchange_rate, i.import_amount_to_pay_czk, i.issue_date, i.due_date, cur.code AS currency,
                          c.company_name AS party, i.status AS status, ($issuedSettled) AS settled_other
                     FROM invoices i
                     JOIN currencies cur ON cur.id = i.currency_id
                     LEFT JOIN clients c ON c.id = i.client_id
                    WHERE i.supplier_id = ?
                      AND i.status IN ('issued','sent','reminded','paid')
                      AND i.invoice_type IN ('invoice','proforma','credit_note')
                      AND " . \MyInvoice\Service\Invoice\InvoiceOtherItemPayments::notLinkedSql('i') . "
                      AND (ABS(DATEDIFF(i.due_date, ?)) <= ? OR ABS(DATEDIFF(i.issue_date, ?)) <= ?)";

        $purchase = "SELECT 'purchase_invoice' AS mtype, p.id,
                            COALESCE(NULLIF(p.vendor_invoice_number,''), p.varsymbol) AS ref, p.amount_to_pay AS amount,
                            p.exchange_rate, NULL AS import_amount_to_pay_czk, p.issue_date, p.due_date, cur.code AS currency,
                            c.company_name AS party, p.status AS status, ($purchaseSettled) AS settled_other
                       FROM purchase_invoices p
                       JOIN currencies cur ON cur.id = p.currency_id
                       LEFT JOIN clients c ON c.id = p.vendor_id
                      WHERE p.supplier_id = ?
                        AND p.status IN ('received','booked','paid')
                        AND (ABS(DATEDIFF(p.due_date, ?)) <= ? OR ABS(DATEDIFF(p.issue_date, ?)) <= ?)";

        $sql = "SELECT * FROM ($issued UNION ALL $purchase) cand ORDER BY cand.due_date DESC LIMIT 300";
        $branch = [$sid, $posted, $win, $posted, $win];
        $q = $pdo->prepare($sql);
        $q->execute(array_merge($branch, $branch));

        $absTol = self::CANDIDATE_AMOUNT_TOLERANCE;
        $local  = FxPaymentSettlement::LOCAL_CURRENCY;
        $postedTs = strtotime($posted) ?: time();

        $candidates = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $invAmt = (float) $r['amount'];
            if (\MyInvoice\Service\Bank\DuplicatePaymentGuard::fullySettled(round($invAmt, 2), round((float) $r['settled_other'], 2))) {
                continue;
            }
            // Dobropisy (vydané i přijaté) nesou ZÁPORNOU amount_to_pay (total_with_vat < 0),
            // jejich úhrada/refundace ale dorazí na účet s opačným znaménkem: přijatý dobropis
            // = dodavatel vrací → kladný pohyb. Porovnáváme proto magnitudy (|faktura| × |tx|),
            // jinak by se záporný kandidát na kladný pohyb nikdy netrefil do tolerance.
            $invMag = abs($invAmt);
            $invCcy = strtoupper((string) $r['currency']);
            $rate   = (float) ($r['exchange_rate'] ?: 0);
            if ($rate <= 0) {
                $rate = 1.0; // CZK faktura / chybějící kurz
            }

            $converted = null; // částka přepočtená do měny transakce (jen u cross-currency)
            $currencyMismatch = false;
            if ($invCcy === $txCcy) {
                $expected = $invMag;
                $tol = $absTol;
            } elseif ($txCcy === $local) {
                // Cizoměnová faktura placená v CZK → přepočet kurzem faktury (CZK = částka × kurz).
                $expected = abs((float) ($r['import_amount_to_pay_czk'] ?? FxPaymentSettlement::expectedLocalAmount($invMag, $rate)));
                $tol = FxPaymentSettlement::matchTolerance($expected, $absTol, $card);
                $converted = $expected;
            } elseif ($allowRawAmountFallback) {
                // Fallback (nic nesedí přesně): porovnej syrovou magnitudu BEZ FX převodu —
                // typicky zahraniční klient převede "stejné číslo" z cizoměnového účtu, aniž
                // by šlo o reálný kurzový přepočet. Hodnoty pak ekonomicky nesedí, ale číselně
                // ano — proto je uživatel musí potvrdit ručně, nikdy se to neděje automaticky.
                $expected = $invMag;
                $tol = $absTol;
                $currencyMismatch = true;
            } else {
                // Cizoměnový účet × jiná měna faktury — bez kurzu transakce nepřevedeme. Skip.
                continue;
            }

            $diff = abs($expected - $txAmount);
            if ($diff > $tol) {
                continue;
            }

            $dueTs = strtotime((string) $r['due_date']) ?: $postedTs;
            $candidates[] = [
                'type'               => $r['mtype'],
                'id'                 => (int) $r['id'],
                'ref'                => ($r['ref'] ?? '') !== '' ? (string) $r['ref'] : null,
                'amount'             => $invAmt,
                'currency'           => $invCcy,
                'converted_amount'   => $converted !== null ? round($converted, 2) : null,
                'converted_currency' => $converted !== null ? $txCcy : null,
                'issue_date'         => $r['issue_date'],
                'due_date'           => $r['due_date'],
                'party'              => $r['party'] !== null ? (string) $r['party'] : null,
                'paid'               => ($r['status'] ?? '') === 'paid',
                'currency_mismatch'  => $currencyMismatch,
                '_rel'               => $expected > 0 ? $diff / $expected : 0.0,
                '_dayDist'           => (int) round(abs($dueTs - $postedTs) / 86400),
            ];
        }

        // Nejlepší relativní shoda první; při shodě nejbližší datum splatnosti (fallback =
        // "nejlepší shoda" myšleno i časově, ne jen nejnovější); cap 25.
        usort($candidates, static fn (array $a, array $b): int =>
            ($a['_rel'] <=> $b['_rel']) ?: ($a['_dayDist'] <=> $b['_dayDist']));
        $candidates = array_slice($candidates, 0, 25);
        foreach ($candidates as &$c) {
            unset($c['_rel'], $c['_dayDist']);
        }
        unset($c);

        return $candidates;
    }

    /**
     * Návrhy sloučené úhrady: jedna PŘÍCHOZÍ platba pokrývá VÍCE vystavených faktur
     * (klient zaplatil 2+ faktur jednou platbou, součet sedí, VS nesedí).
     *
     * GET /api/bank-transactions/{id}/split-suggestions?invoice_id=&window=&max=
     *   → { suggestions: [{ client_id, client_name, total, currency, count, invoices: [...] }], window, max }
     *
     * Tvrdé omezení: kombinace jen v rámci JEDNOHO klienta (client_id). Default okno
     * ±7 dní kolem data platby (rozšiřitelné). Klient s názvem podobným protistraně se
     * řadí první. Volitelná „kotva" invoice_id = uživatel už jednu fakturu vybral a
     * částka nesedí → dohledáme další faktury TÉHOŽ klienta, aby součet seděl.
     *
     * **Datové okno se u kotvy neuplatní vůbec** a bez kotvy ho lze vypnout `window=0`.
     * Sloučená úhrada STARÝCH pohledávek je legitimní případ — vymožená platba (exekuce,
     * evropský platební rozkaz) přijde klidně rok po splatnosti a pokrývá faktury
     * rozeseté přes několik měsíců, takže žádné rozumné okno je nepokryje (issue #31).
     * U kotvy je pool stejně zúžený na jednoho klienta, takže datum nic nechrání.
     * Kombinatoriku drží SPLIT_POOL_PER_CLIENT (pool na klienta) a SPLIT_MAX_INVOICES
     * (délka kombinace), objem dat `LIMIT 600` — ne datový filtr.
     */
    public function splitSuggestions(Request $request, Response $response, array $args): Response
    {
        $txId = (int) ($args['id'] ?? 0);
        if (!$this->txBelongsToCurrentSupplier($request, $txId)) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }

        $sid = SupplierGuard::currentId($request);
        $pdo = $this->db->pdo();

        $q = $request->getQueryParams();
        // `window = 0` → bez datového omezení; kladná hodnota se ořízne na povolený rozsah.
        $window = (int) ($q['window'] ?? self::SPLIT_DAY_WINDOW);
        $window = $window <= 0 ? 0 : max(1, min(self::SPLIT_DAY_WINDOW_MAX, $window));
        $maxInv = (int) ($q['max'] ?? self::SPLIT_MAX_INVOICES);
        $maxInv = max(2, min(self::SPLIT_MAX_INVOICES, $maxInv));
        $anchorId = (int) ($q['invoice_id'] ?? 0);
        $purchaseAnchorId = (int) ($q['purchase_invoice_id'] ?? 0);

        $stmt = $pdo->prepare(
            "SELECT bt.amount, bt.posted_at, bt.counterparty_name, bt.match_status,
                    UPPER(COALESCE(NULLIF(bt.currency,''), NULLIF(bs.currency,''), 'CZK')) AS ccy
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ?"
        );
        $stmt->execute([$txId]);
        $tx = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $txAmount = round((float) ($tx['amount'] ?? 0), 2);
        $isClient = RequestAuthorization::isClientType($request);
        // Příchozí platba může být i vratka dodavatele za více přijatých dobropisů:
        // návrhy z přijatých dokladů (refund) se nabízí vedle vystavených faktur.
        $refundSuggestions = fn (int $anchor): array => $txAmount > 0.0
            && (!$isClient || ClientBankAccess::canRead($request, 'purchase_invoice'))
            ? $this->purchaseSplitSuggestions(
                $sid,
                $txAmount,
                (string) ($tx['posted_at'] ?? date('Y-m-d')),
                (string) ($tx['ccy'] ?? 'CZK'),
                (string) ($tx['counterparty_name'] ?? ''),
                $window,
                $maxInv,
                $anchor,
                in_array((string) ($tx['match_status'] ?? ''), ['auto_partial', 'auto_exact'], true) ? $txId : 0,
                refund: true,
            )
            : [];
        if ($txAmount > 0.0 && $purchaseAnchorId > 0) {
            return Json::ok($response, ['suggestions' => $refundSuggestions($purchaseAnchorId), 'window' => $window, 'max' => $maxInv]);
        }
        if ($isClient && !ClientBankAccess::canRead($request, $txAmount < 0 ? 'purchase_invoice' : 'invoice')) {
            return Json::ok($response, ['suggestions' => $anchorId > 0 ? [] : $refundSuggestions(0), 'window' => $window, 'max' => $maxInv]);
        }
        if ($txAmount < 0.0) {
            return Json::ok($response, [
                'suggestions' => $this->purchaseSplitSuggestions(
                    $sid,
                    abs($txAmount),
                    $posted = (string) ($tx['posted_at'] ?? date('Y-m-d')),
                    $txCcy = (string) ($tx['ccy'] ?? 'CZK'),
                    (string) ($tx['counterparty_name'] ?? ''),
                    $window,
                    $maxInv,
                    $purchaseAnchorId,
                    in_array((string) ($tx['match_status'] ?? ''), ['auto_partial', 'auto_exact'], true) ? $txId : 0,
                ),
                'window' => $window,
                'max' => $maxInv,
            ]);
        }
        if ($txAmount === 0.0) {
            return Json::ok($response, ['suggestions' => [], 'window' => $window, 'max' => $maxInv]);
        }
        $posted = (string) ($tx['posted_at'] ?? date('Y-m-d'));
        $txCcy  = (string) ($tx['ccy'] ?? 'CZK');
        $cpName = (string) ($tx['counterparty_name'] ?? '');

        // Kotva: omez na klienta vybrané faktury (musí patřit tenantovi a být otevřená).
        // Bereme i datum splatnosti — pool kotvícího klienta se řadí podle blízkosti K NÍ,
        // ne k datu platby: u vymožené staré pohledávky jsou sourozenci kotvy roky od
        // platby, ale týdny od sebe, a řazení podle platby by je vytlačilo za strop poolu.
        $anchorClientId = 0;
        $anchorRefDate = null;
        if ($anchorId > 0) {
            $a = $pdo->prepare(
                "SELECT client_id, COALESCE(due_date, issue_date) AS ref_date FROM invoices
                  WHERE id = ? AND supplier_id = ?
                    AND status IN ('issued','sent','reminded','paid')
                    AND invoice_type IN ('invoice','proforma')"
            );
            $a->execute([$anchorId, $sid]);
            $anchorRow = $a->fetch(\PDO::FETCH_ASSOC) ?: [];
            $anchorClientId = (int) ($anchorRow['client_id'] ?? 0);
            $anchorRefDate = ($anchorRow['ref_date'] ?? null) !== null ? (string) $anchorRow['ref_date'] : null;
            if ($anchorClientId <= 0) {
                return Json::ok($response, ['suggestions' => [], 'window' => $window, 'max' => $maxInv]);
            }
        }
        // Kotva zužuje pool na jednoho klienta → datové okno by už jen zahazovalo správné
        // kombinace. Bez kotvy rozhoduje uživatel (window=0).
        $useWindow = $window > 0 && $anchorClientId === 0;

        // Pool: vystavené faktury v okně ±window dní. Zahrnuje i ZAPLACENÉ — u nich jde
        // o rekonciliaci (navázat existující platbu na transakci), proto k nim tahám
        // sumu+počet dosud nenavázaných plateb, které lze na pohyb navázat (zápočet ani
        // pokladna ne, viz InvoicePaymentService::bankReconcilableSql). Částku
        // NEfiltrujeme v SQL (efektivní příspěvek se počítá v PHP — kvůli cizí měně + paid).
        $reconcilableSql = InvoicePaymentService::bankReconcilableSql('ip');
        $sql = "SELECT i.id, i.client_id, i.varsymbol AS ref, i.amount_to_pay, i.paid_total, i.status,
                       i.exchange_rate, i.import_amount_to_pay_czk, i.issue_date, i.due_date, cur.code AS currency,
                       c.company_name AS party,
                       (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip
                         WHERE ip.invoice_id = i.id AND {$reconcilableSql}) AS reconcilable,
                       (SELECT COUNT(*) FROM invoice_payments ip
                         WHERE ip.invoice_id = i.id AND {$reconcilableSql}) AS reconcilable_count
                  FROM invoices i
                  JOIN currencies cur ON cur.id = i.currency_id
             LEFT JOIN clients c ON c.id = i.client_id
                 WHERE i.supplier_id = ?
                   AND i.client_id IS NOT NULL
                   AND i.status IN ('issued','sent','reminded','paid')
                   AND i.invoice_type IN ('invoice','proforma')
                   AND " . \MyInvoice\Service\Invoice\InvoiceOtherItemPayments::notLinkedSql('i');
        $params = [$sid];
        if ($useWindow) {
            $sql .= " AND (ABS(DATEDIFF(i.due_date, ?)) <= ? OR ABS(DATEDIFF(i.issue_date, ?)) <= ?)";
            array_push($params, $posted, $window, $posted, $window);
        }
        if ($anchorClientId > 0) {
            $sql .= " AND i.client_id = ?";
            $params[] = $anchorClientId;
        }
        // Bez kotvy řadíme podle blízkosti k platbě, s kotvou podle blízkosti k jejímu
        // datu splatnosti (viz komentář u načtení kotvy výš).
        $orderRef = $anchorRefDate ?? $posted;
        $sql .= " ORDER BY ABS(DATEDIFF(COALESCE(i.due_date, i.issue_date), ?)) ASC, i.id DESC LIMIT 600";
        $params[] = $orderRef;
        $ps = $pdo->prepare($sql);
        $ps->execute($params);

        // Seskup do klientů + přepočti zbytek do měny transakce.
        $byClient = [];      // client_id => list of item
        $anchorItem = null;
        foreach ($ps->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $remaining = round((float) $r['amount_to_pay'] - (float) $r['paid_total'], 2);
            $isPaid    = (string) $r['status'] === 'paid' || $remaining <= self::CANDIDATE_AMOUNT_TOLERANCE;
            if ($isPaid) {
                // Zaplacená faktura → rekonciliace: efektivní příspěvek = dosud nenavázaná
                // platba. Nabízíme jen když existuje PRÁVĚ JEDNA (jinak nejednoznačné /
                // už spárované s jinou transakcí — viz reconcileToBankTransaction).
                if ((int) ($r['reconcilable_count'] ?? 0) !== 1) {
                    continue;
                }
                $effective = round((float) ($r['reconcilable'] ?? 0), 2);
            } else {
                $effective = $remaining;
            }
            if ($effective <= 0) {
                continue;
            }
            $invCcy = strtoupper((string) $r['currency']);
            $rate   = IssuedCzkAmounts::settlementRate($r);
            $conv   = $this->remainingInTxCurrency($effective, $invCcy, $rate, $txCcy);
            if ($conv === null) {
                continue; // cizoměnový účet × jiná měna faktury bez kurzu → nepřevedeme
            }
            $cid = (int) $r['client_id'];
            $item = [
                'id'              => (int) $r['id'],
                'ref'             => ($r['ref'] ?? '') !== '' ? (string) $r['ref'] : null,
                'amount'          => $effective,
                'currency'        => $invCcy,
                'converted'       => round($conv, 2),
                'is_fx'           => $invCcy !== $txCcy,
                'is_paid'         => $isPaid,
                'issue_date'      => $r['issue_date'],
                'due_date'        => $r['due_date'],
                'party'           => $r['party'] !== null ? (string) $r['party'] : null,
            ];
            $byClient[$cid][] = $item;
            if ($anchorId > 0 && $item['id'] === $anchorId) {
                $anchorItem = $item;
            }
        }
        if ($anchorId > 0 && $anchorItem === null) {
            return Json::ok($response, ['suggestions' => [], 'window' => $window, 'max' => $maxInv]);
        }

        $suggestions = [];
        foreach ($byClient as $cid => $items) {
            // Pool na klienta omezíme (pořadí už dle blízkosti data); kotvu vždy ponecháme.
            if (count($items) > self::SPLIT_POOL_PER_CLIENT) {
                if ($anchorItem !== null) {
                    $items = array_values(array_filter($items, static fn ($x) => $x['id'] !== $anchorId));
                    $items = array_slice($items, 0, self::SPLIT_POOL_PER_CLIENT - 1);
                    $items[] = $anchorItem;
                } else {
                    $items = array_slice($items, 0, self::SPLIT_POOL_PER_CLIENT);
                }
            }
            $hasFx = false;
            foreach ($items as $it) {
                if ($it['is_fx']) { $hasFx = true; break; }
            }
            $tol = $hasFx
                ? FxPaymentSettlement::matchTolerance($txAmount, self::CANDIDATE_AMOUNT_TOLERANCE)
                : self::CANDIDATE_AMOUNT_TOLERANCE;

            if ($anchorItem !== null) {
                // Kotva fixní: dohledej kombinace ZBYTKU (1..max-1) na (cíl − kotva).
                $rest = array_values(array_filter($items, static fn ($x) => $x['id'] !== $anchorId));
                $combos = $this->findSubsetsSummingTo($rest, $txAmount - $anchorItem['converted'], $tol, 1, $maxInv - 1);
                foreach ($combos as $combo) {
                    array_unshift($combo, $anchorItem);
                    $suggestions[] = $this->buildSuggestion($cid, $combo, $txCcy, $cpName, $items[0]['party'] ?? null, $txAmount, $posted);
                }
            } else {
                $combos = $this->findSubsetsSummingTo($items, $txAmount, $tol, 2, $maxInv);
                foreach ($combos as $combo) {
                    $suggestions[] = $this->buildSuggestion($cid, $combo, $txCcy, $cpName, $items[0]['party'] ?? null, $txAmount, $posted);
                }
            }
        }

        // Řazení: shoda jména protistrany (desc), méně faktur, faktury blíž datu platby
        // (víc kombinací se stejným součtem vzniká, když mají faktury shodné částky —
        // preferuj tu „nejbližší", ne náhodnou s daleko splatnou fakturou), menší odchylka.
        usort($suggestions, static function (array $a, array $b): int {
            return ($b['_name_sim'] <=> $a['_name_sim'])
                ?: ($a['count'] <=> $b['count'])
                ?: ($a['_date_dist'] <=> $b['_date_dist'])
                ?: ($a['_diff'] <=> $b['_diff']);
        });
        $suggestions = array_slice($suggestions, 0, self::SPLIT_MAX_SUGGESTIONS);
        foreach ($suggestions as &$s) {
            unset($s['_name_sim'], $s['_diff'], $s['_date_dist']);
        }
        unset($s);
        if ($anchorId === 0) {
            array_push($suggestions, ...$refundSuggestions(0));
        }

        return Json::ok($response, ['suggestions' => $suggestions, 'window' => $window, 'max' => $maxInv]);
    }

    /** @return list<array<string,mixed>> */
    private function purchaseSplitSuggestions(
        int $supplierId,
        float $txAmount,
        string $posted,
        string $txCcy,
        string $counterpartyName,
        int $window,
        int $maxInv,
        int $anchorId,
        int $excludeTxId,
        bool $refund = false,
    ): array {
        $pdo = $this->db->pdo();
        $txCcy = strtoupper($txCcy);
        // Režim vratky: příchozí platba, kterou dodavatel vrací peníze za více přijatých
        // dobropisů (nebo konečných faktur s přeplatkem záloh) najednou. Zbytek se počítá
        // stejně jako u jednotlivého párování vratky (CreditRefundAllocation) a jen
        // v korunách: cizoměnovou vratku zaúčtování banky neumí (fx_not_supported).
        if ($refund && $txCcy !== FxPaymentSettlement::LOCAL_CURRENCY) {
            return [];
        }
        $kindSql = static fn (string $alias): string => $refund
            ? \MyInvoice\Service\PurchaseInvoice\PurchaseRefundDocument::refundDocumentSql($alias)
            : PurchasePaymentKinds::bankPayableSql($alias);
        $anchorRefDate = null;
        if ($anchorId > 0) {
            $anchor = $pdo->prepare(
                "SELECT COALESCE(due_date, issue_date) AS ref_date
                   FROM purchase_invoices
                  WHERE id = ? AND supplier_id = ?
                    AND status IN ('received','booked','paid')
                    AND " . $kindSql('purchase_invoices')
            );
            $anchor->execute([$anchorId, $supplierId]);
            $anchorRefDate = $anchor->fetchColumn();
            if ($anchorRefDate === false) {
                return [];
            }
        }

        $settled = $refund
            ? CreditRefundAllocation::purchaseRemainingSql('p', $excludeTxId)
            : PurchaseSettledExpr::settled('p', excludeBankTransactionId: $excludeTxId);
        $sql = "SELECT p.id, p.vendor_id,
                       COALESCE(NULLIF(p.vendor_invoice_number,''), p.varsymbol) AS ref,
                       p.amount_to_pay, p.status, p.document_kind, p.exchange_rate,
                       p.issue_date, p.due_date, cur.code AS currency,
                       c.company_name AS vendor_name,
                       ($settled) AS settled,
                       (SELECT COUNT(*) FROM payment_matches pm
                         WHERE pm.supplier_id = p.supplier_id AND pm.purchase_invoice_id = p.id
                           AND ($excludeTxId = 0 OR pm.bank_transaction_id <> $excludeTxId)) AS payment_count,
                       (SELECT COUNT(*) FROM cash_documents cd
                         WHERE cd.supplier_id = p.supplier_id AND cd.purchase_invoice_id = p.id
                           AND cd.status = 'posted') AS cash_count,
                       (SELECT COUNT(*) FROM payment_matches pm
                         JOIN bank_transactions pbt ON pbt.id = pm.bank_transaction_id
                         JOIN bank_statements pbs ON pbs.id = pbt.statement_id
                        WHERE pm.supplier_id = p.supplier_id AND pm.purchase_invoice_id = p.id
                          AND ($excludeTxId = 0 OR pm.bank_transaction_id <> $excludeTxId)
                          AND UPPER(COALESCE(NULLIF(pbt.currency,''), NULLIF(pbs.currency,''), 'CZK')) <> UPPER(cur.code)) AS cross_bank_count,
                       (SELECT COUNT(*) FROM offset_agreement_items oi
                         JOIN offset_agreements oa ON oa.id = oi.agreement_id AND oa.status = 'confirmed'
                        WHERE oi.supplier_id = p.supplier_id AND oi.doc_type = 'purchase_invoice' AND oi.doc_id = p.id)
                       + (SELECT COUNT(*) FROM invoice_settlements s
                           WHERE s.supplier_id = p.supplier_id AND s.doc_type = 'purchase_invoice'
                             AND s.doc_id = p.id AND s.status = 'confirmed') AS offset_count
                  FROM purchase_invoices p
                  JOIN currencies cur ON cur.id = p.currency_id
             LEFT JOIN clients c ON c.id = p.vendor_id
                 WHERE p.supplier_id = ?
                   AND p.status IN ('received','booked','paid')
                   AND " . $kindSql('p');
        $params = [$supplierId];
        if ($refund) {
            $sql .= ' AND cur.code = ?';
            $params[] = $txCcy;
        }
        if ($window > 0 && $anchorId === 0) {
            $sql .= ' AND (ABS(DATEDIFF(p.due_date, ?)) <= ? OR ABS(DATEDIFF(p.issue_date, ?)) <= ?)';
            array_push($params, $posted, $window, $posted, $window);
        }
        $sql .= ' ORDER BY ABS(DATEDIFF(COALESCE(p.due_date, p.issue_date), ?)) ASC, p.id DESC LIMIT 600';
        $params[] = $anchorRefDate !== null ? (string) $anchorRefDate : $posted;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        $anchorItem = null;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $invoiceCurrency = strtoupper((string) $row['currency']);
            $paymentCount = (int) $row['payment_count'];
            $cashCount = (int) $row['cash_count'];
            $offsetCount = (int) $row['offset_count'];
            $settledAmount = round((float) $row['settled'], 2);
            $isPaid = (string) $row['status'] === 'paid';

            if ($refund) {
                // Vratku vyrovnanou hotově nebo zápočtem nenabízíme (zbytek vratky je
                // počítá jen z bankovních alokací, návrh by doklad uhradil podruhé).
                if ($invoiceCurrency !== $txCcy || $cashCount > 0 || $offsetCount > 0) {
                    continue;
                }
                $effective = $settledAmount;
            } elseif ($invoiceCurrency !== $txCcy) {
                if ($txCcy !== FxPaymentSettlement::LOCAL_CURRENCY
                    || (float) $row['exchange_rate'] <= 0
                    || !PurchasePaymentKinds::allowsCrossCurrency((string) $row['document_kind'])
                    || $paymentCount > 0
                    || $offsetCount > 0
                    || $cashCount > 0
                ) {
                    continue;
                }
                $effective = round((float) $row['amount_to_pay'], 2);
            } else {
                if ($cashCount > 0) {
                    continue;
                }
                if ((int) $row['cross_bank_count'] > 0
                    || ($invoiceCurrency !== FxPaymentSettlement::LOCAL_CURRENCY && $offsetCount > 0)
                ) {
                    continue;
                }
                if ($isPaid) {
                    if ($paymentCount > 0 || $offsetCount > 0) {
                        continue;
                    }
                    $effective = round((float) $row['amount_to_pay'], 2);
                } else {
                    $effective = round((float) $row['amount_to_pay'] - $settledAmount, 2);
                }
            }
            if ($effective <= 0) {
                continue;
            }
            $converted = $this->remainingInTxCurrency(
                $effective,
                $invoiceCurrency,
                (float) ($row['exchange_rate'] ?: 0),
                $txCcy,
            );
            if ($converted === null) {
                continue;
            }
            $item = [
                'id' => (int) $row['id'],
                'ref' => ($row['ref'] ?? '') !== '' ? (string) $row['ref'] : null,
                'amount' => $effective,
                'currency' => $invoiceCurrency,
                'converted' => round($converted, 2),
                'is_fx' => $invoiceCurrency !== $txCcy,
                'is_paid' => $isPaid,
                'issue_date' => $row['issue_date'],
                'due_date' => $row['due_date'],
                'party' => $row['vendor_name'] !== null ? (string) $row['vendor_name'] : null,
            ];
            $items[] = $item;
            if ($anchorId > 0 && $item['id'] === $anchorId) {
                $anchorItem = $item;
            }
        }
        if ($anchorId > 0 && $anchorItem === null) {
            return [];
        }
        $groups = $anchorItem !== null
            ? [array_values(array_filter($items, static fn (array $item): bool => $item['is_fx'] === $anchorItem['is_fx']))]
            : [
                array_values(array_filter($items, static fn (array $item): bool => !$item['is_fx'])),
                array_values(array_filter($items, static fn (array $item): bool => $item['is_fx'])),
            ];
        $combos = [];
        foreach ($groups as $group) {
            if (count($group) > self::SPLIT_POOL_PER_CLIENT) {
                if ($anchorItem !== null) {
                    $group = array_values(array_filter($group, static fn (array $item): bool => $item['id'] !== $anchorId));
                    $group = array_slice($group, 0, self::SPLIT_POOL_PER_CLIENT - 1);
                    $group[] = $anchorItem;
                } else {
                    $group = array_slice($group, 0, self::SPLIT_POOL_PER_CLIENT);
                }
            }
            if (count($group) < 2) {
                continue;
            }
            $hasFx = (bool) $group[0]['is_fx'];
            $tolerance = $hasFx
                ? FxPaymentSettlement::matchTolerance($txAmount, self::CANDIDATE_AMOUNT_TOLERANCE) * 1.05
                : self::CANDIDATE_AMOUNT_TOLERANCE;
            if ($anchorItem !== null) {
                $rest = array_values(array_filter($group, static fn (array $item): bool => $item['id'] !== $anchorId));
                $found = $this->findSubsetsSummingTo(
                    $rest,
                    $txAmount - (float) $anchorItem['converted'],
                    $tolerance,
                    1,
                    $maxInv - 1,
                );
                foreach ($found as &$combo) {
                    array_unshift($combo, $anchorItem);
                }
                unset($combo);
                array_push($combos, ...$found);
            } else {
                array_push($combos, ...$this->findSubsetsSummingTo($group, $txAmount, $tolerance, 2, $maxInv));
            }
        }

        $suggestions = [];
        foreach ($combos as $combo) {
            $comboTotal = array_sum(array_map(static fn (array $item): float => (float) $item['converted'], $combo));
            $comboHasFx = count(array_filter($combo, static fn (array $item): bool => $item['is_fx'])) > 0;
            $comboTolerance = $comboHasFx
                ? FxPaymentSettlement::matchTolerance($comboTotal, self::CANDIDATE_AMOUNT_TOLERANCE)
                : self::CANDIDATE_AMOUNT_TOLERANCE;
            if (abs(round($comboTotal, 2) - $txAmount) > $comboTolerance) {
                continue;
            }
            $suggestion = $this->buildSuggestion(0, $combo, $txCcy, $counterpartyName, null, $txAmount, $posted);
            $suggestion['document_type'] = 'purchase_invoice';
            $suggestion['refund'] = $refund;
            $suggestion['client_id'] = null;
            foreach ($suggestion['invoices'] as $index => &$invoice) {
                $invoice['vendor_name'] = $combo[$index]['party'];
            }
            unset($invoice);
            $suggestions[] = $suggestion;
        }
        usort($suggestions, static fn (array $a, array $b): int =>
            ($a['count'] <=> $b['count']) ?: ($a['_date_dist'] <=> $b['_date_dist']) ?: ($a['_diff'] <=> $b['_diff']));
        $suggestions = array_slice($suggestions, 0, self::SPLIT_MAX_SUGGESTIONS);
        foreach ($suggestions as &$suggestion) {
            unset($suggestion['_name_sim'], $suggestion['_diff'], $suggestion['_date_dist']);
        }
        unset($suggestion);
        return $suggestions;
    }

    /**
     * Sestaví návrh kombinace pro odpověď (+ pomocná pole pro řazení).
     * @param list<array<string,mixed>> $combo
     */
    private function buildSuggestion(int $clientId, array $combo, string $txCcy, string $cpName, ?string $party, float $target, string $posted): array
    {
        $total = 0.0;
        $invoices = [];
        $dateDist = 0.0;
        $postedTs = strtotime($posted) ?: 0;
        foreach ($combo as $it) {
            $total += (float) $it['converted'];
            $ref = $it['due_date'] ?? $it['issue_date'] ?? null;
            if ($ref !== null && $postedTs > 0) {
                $refTs = strtotime((string) $ref);
                if ($refTs !== false) {
                    $dateDist += abs($refTs - $postedTs) / 86400;
                }
            }
            $invoices[] = [
                'id'         => $it['id'],
                'ref'        => $it['ref'],
                'amount'     => $it['amount'],
                'currency'   => $it['currency'],
                'converted'  => $it['is_fx'] ? $it['converted'] : null,
                'is_paid'    => (bool) ($it['is_paid'] ?? false),
                'issue_date' => $it['issue_date'],
                'due_date'   => $it['due_date'],
            ];
        }
        return [
            'document_type' => 'invoice',
            'client_id'   => $clientId,
            'client_name' => $party,
            'currency'    => $txCcy,
            'total'       => round($total, 2),
            'count'       => count($invoices),
            'invoices'    => $invoices,
            '_name_sim'   => $this->nameSimilarity($cpName, (string) $party),
            '_diff'       => abs(round($total, 2) - $target),
            '_date_dist'  => round($dateDist, 2),
        ];
    }

    /**
     * Zbytek faktury přepočtený do měny transakce (mirror txAmountInInvoiceCurrency,
     * opačný směr): stejná měna → přímo; CZK transakce × cizoměnová faktura → ×kurz;
     * cizoměnový účet × jiná měna faktury bez kurzu → null (nepřevedeme).
     */
    private function remainingInTxCurrency(float $remaining, string $invCcy, float $rate, string $txCcy): ?float
    {
        $invCcy = strtoupper($invCcy);
        $txCcy  = strtoupper($txCcy);
        if ($invCcy === $txCcy) {
            return $remaining;
        }
        // Cizoměnová faktura placená v CZK → přepočet kurzem faktury. Bez platného kurzu
        // NEpřevádíme (žádný tichý fallback 1:1 — to by vyrobilo nesmyslnou částku platby).
        if ($txCcy === 'CZK' && $rate > 0) {
            return FxPaymentSettlement::expectedLocalAmount($remaining, $rate);
        }
        return null;
    }

    /**
     * Najde kombinace položek, jejichž součet `converted` ≈ target (±tol), o velikosti
     * minSize..maxSize. DFS s prořezáváním (položky setříděné sestupně). Vrací list
     * kombinací (každá = list položek). Omezeno na rozumný počet řešení.
     *
     * @param list<array<string,mixed>> $items
     * @return list<list<array<string,mixed>>>
     */
    private function findSubsetsSummingTo(array $items, float $target, float $tol, int $minSize, int $maxSize): array
    {
        if ($this->subsetSolver !== null) {
            return $this->subsetSolver->findSubsets($items, $target, $tol, $minSize, $maxSize);
        }
        if ($target <= -$tol || $maxSize < $minSize || $minSize < 1) {
            return [];
        }
        // Sestupně dle converted → dřívější prořezání při překročení cíle.
        usort($items, static fn ($a, $b) => $b['converted'] <=> $a['converted']);
        $n = count($items);
        $results = [];
        $limit = 30; // strop řešení (anti-exploze u stejných částek)

        $dfs = function (int $start, array $picked, float $sum) use (&$dfs, &$results, $items, $n, $target, $tol, $minSize, $maxSize, $limit): void {
            if (count($results) >= $limit) {
                return;
            }
            if ($sum > $target + $tol) {
                return; // všechny converted > 0 → další přidání jen zvýší součet
            }
            if (count($picked) >= $minSize && abs($sum - $target) <= $tol) {
                $results[] = $picked;
                // pokračujeme dál — můžou být jiné kombinace, ale tuhle nerozšiřujeme
                return;
            }
            if (count($picked) >= $maxSize) {
                return;
            }
            for ($i = $start; $i < $n; $i++) {
                $next = $picked;
                $next[] = $items[$i];
                $dfs($i + 1, $next, $sum + (float) $items[$i]['converted']);
                if (count($results) >= $limit) {
                    return;
                }
            }
        };
        $dfs(0, [], 0.0);
        return $results;
    }

    /**
     * Podobnost dvou názvů firem (0..1) — Jaccard překryv normalizovaných tokenů.
     * Mirror StatementMatcher::nameSimilarity (sdílený význam pro fuzzy shodu protistrany).
     */
    private function nameSimilarity(string $a, string $b): float
    {
        $ta = $this->nameTokens($a);
        $tb = $this->nameTokens($b);
        if (!$ta || !$tb) {
            return 0.0;
        }
        $inter = array_intersect($ta, $tb);
        $union = array_unique(array_merge($ta, $tb));
        return count($union) > 0 ? count($inter) / count($union) : 0.0;
    }

    /**
     * Normalizace názvu na tokeny (mirror StatementMatcher::nameTokens).
     * @return list<string>
     */
    private function nameTokens(string $name): array
    {
        $s = mb_strtoupper($name, 'UTF-8');
        $s = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        $s = preg_replace('/[^A-Z0-9]+/', ' ', $s) ?? '';
        $stop = ['SRO', 'AS', 'INC', 'LTD', 'LLC', 'GMBH', 'VOS', 'SPOL', 'THE', 'AND',
                 'CZ', 'CZE', 'SK', 'SVK', 'DE', 'DEU', 'NL', 'NLD', 'USA', 'GBR', 'AT', 'AUT',
                 'PRAHA', 'PRAGUE', 'BRNO', 'PLZEN', 'OSTRAVA'];
        $tokens = [];
        foreach (preg_split('/\s+/', trim($s)) as $tok) {
            if (strlen($tok) < 3 || in_array($tok, $stop, true)) {
                continue;
            }
            $tokens[] = $tok;
        }
        return array_values(array_unique($tokens));
    }

    public function manualMatch(Request $request, Response $response, array $args): Response
    {
        return $this->withCurrentBankSource($request, $response, (int) ($args['id'] ?? 0), false,
            fn (): Response => $this->manualMatchWithCurrentSource($request, $response, $args));
    }

    private function manualMatchWithCurrentSource(Request $request, Response $response, array $args): Response
    {
        $txId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        if (array_key_exists('payout_allocations', $body)) {
            return $this->manualMatchPayout($request, $response, $txId, $body);
        }
        $guard = $this->tokenJournalChangeError($request, $response, $txId, false);
        if ($guard !== null) return $guard;
        if (!RequestAuthorization::isClientType($request)) return $this->performManualMatch($request, $response, $args);
        if (!RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Chybí oprávnění pro párování banky.', 403);
        }
        $pdo = $this->db->pdo();
        $own = self::beginAtomic($pdo, 'client_bank_match');
        try {
            $tx = $this->lockOwnedTransaction($request, (int) ($args['id'] ?? 0));
            if ($tx['match_status'] === 'ignored') throw new \DomainException('Nejdříve zrušte ruční ignorování pohybu.', 409);
            if ($tx['match_status'] !== 'unmatched') $this->clientAccess->assertTransactionDocuments($request, $tx);
            else {
                $this->assertUnallocated($tx);
                $this->clientAccess->assertAvailable($request, (int) $tx['id']);
            }
            $result = $this->performManualMatch($request, $response, $args);
            if ($result->getStatusCode() < 400) {
                $payload = json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR);
                if (array_key_exists('posting', $payload)) $payload['posting'] = null;
                $stream = (new \Slim\Psr7\Factory\StreamFactory())->createStream(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                $result = $result->withBody($stream);
            }
            if ($result->getStatusCode() >= 400) self::rollbackAtomic($pdo, $own, 'client_bank_match');
            else self::commitAtomic($pdo, $own, 'client_bank_match');
            return $result;
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, 'client_bank_match', $e);
            if ($e instanceof \DomainException) return Json::error($response, 'payment_unavailable', $e->getMessage(), self::domainHttpStatus($e));
            throw $e;
        }
    }

    private function manualMatchPayout(Request $request, Response $response, int $txId, array $body): Response
    {
        if (RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'bank', AccessLevel::READ)
            || !RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)
            || !RequestAuthorization::allows($request, 'invoices.mark_paid', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Chybí oprávnění pro párování banky nebo změnu úhrady faktury.', 403);
        }
        $allocations = $body['payout_allocations'];
        if (!is_array($allocations) || !array_is_list($allocations) || count($allocations) < 2
            || count($allocations) > self::PAYOUT_MAX_INVOICES || count($body) !== 1) {
            return Json::error($response, 'invalid_payout_allocations',
                'Pro rozpad souhrnné platby zadejte pouze payout_allocations se 2 až 100 doklady.', 422);
        }
        $amounts = [];
        foreach ($allocations as $allocation) {
            $id = is_array($allocation) ? ($allocation['invoice_id'] ?? null) : null;
            $cents = is_array($allocation) ? ($allocation['amount_cents'] ?? null) : null;
            if (!is_array($allocation) || count($allocation) !== 2 || !is_int($id) || $id <= 0
                || !is_int($cents) || $cents <= 0 || $cents > 999_999_999_999 || isset($amounts[$id])) {
                return Json::error($response, 'invalid_payout_allocations',
                    'Každý doklad uveďte právě jednou a zadejte kladnou částku v celých haléřích.', 422);
            }
            $amounts[$id] = $cents;
        }
        return $this->manualMatchSplit($request, $response, $txId, array_keys($amounts), $amounts);
    }

    /**
     * Částečná úhrada by nechala zbytek v toleranci úhrady, takže by
     * {@see InvoicePaymentService::recomputeLocked()} doklad uzavřel jako uhrazený.
     */
    private static function payoutLeavesSettledRest(int $remainingCents, int $amountCents): bool
    {
        $rest = $remainingCents - $amountCents;
        return $rest > 0 && $rest <= (int) round(InvoicePaymentService::TOLERANCE * 100);
    }

    /** @param array<int,int> $amounts */
    private function payoutMatchReplay(
        Response $response, int $supplierId, int $txId, string $postedAt, array $amounts,
    ): Response {
        $query = $this->db->pdo()->prepare(
            'SELECT invoice_id, amount, currency, source FROM invoice_payments
              WHERE bank_transaction_id = ? AND supplier_id = ? FOR UPDATE',
        );
        $query->execute([$txId, $supplierId]);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        $stored = [];
        foreach ($rows as $row) {
            if ($row['currency'] === 'CZK' && $row['source'] === 'bank') {
                $stored[(int) $row['invoice_id']] = (int) round((float) $row['amount'] * 100);
            }
        }
        if ($stored != $amounts || count($stored) !== count($rows)) {
            return Json::error($response, 'tx_already_paired', 'Pohyb už má jiný rozpad úhrady. Nejprve zrušte párování.', 409);
        }
        $status = $this->bankPosting->transactionPostingInfo($supplierId, [$txId])[$txId]['status'] ?? null;
        return Json::ok($response, [
            'matched' => true, 'split' => true, 'paid_at' => $postedAt, 'invoice_ids' => array_keys($amounts),
            'posting' => $status === null ? null : ['action' => $status], 'replayed' => true,
        ]);
    }

    private function performManualMatch(Request $request, Response $response, array $args): Response
    {
        $txId = (int) ($args['id'] ?? 0);
        if (!$this->txBelongsToCurrentSupplier($request, $txId, true)) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $invoiceId = (int) ($body['invoice_id'] ?? 0);
        $purchaseInvoiceId = (int) ($body['purchase_invoice_id'] ?? 0);
        $varsymbol = trim((string) ($body['varsymbol'] ?? ''));

        if (isset($body['purchase_invoice_ids']) && is_array($body['purchase_invoice_ids'])) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', $body['purchase_invoice_ids']),
                static fn (int $value): bool => $value > 0,
            )));
            if (count($ids) >= 2) {
                return $this->manualMatchPurchaseSplit($request, $response, $txId, $ids);
            }
            if (count($ids) === 1) {
                $purchaseInvoiceId = $ids[0];
            }
        }

        // Sloučená úhrada (split): jedna příchozí platba → více vystavených faktur.
        if (isset($body['invoice_ids']) && is_array($body['invoice_ids'])) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', $body['invoice_ids']),
                static fn (int $v): bool => $v > 0,
            )));
            if (count($ids) >= 2) {
                return $this->manualMatchSplit($request, $response, $txId, $ids);
            }
            if (count($ids) === 1) {
                $invoiceId = $ids[0]; // degraduj na běžné 1:1 párování
            }
        }

        // Purchase invoice match (přijatá faktura — outgoing payment)
        if ($purchaseInvoiceId > 0) {
            return $this->manualMatchPurchase($request, $response, $txId, $purchaseInvoiceId);
        }

        // Pokud uživatel poslal varsymbol místo invoice_id, najdi fakturu v supplier scope.
        // Fallback: zkus i přijaté faktury (purchase_invoices) — pro outgoing transakce.
        if ($invoiceId <= 0 && $varsymbol !== '') {
            $sid = SupplierGuard::currentId($request);
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM invoices WHERE supplier_id = ? AND varsymbol = ?'
                . (RequestAuthorization::isClientType($request) && !ClientBankAccess::canRead($request, 'invoice') ? ' AND 1=0' : '') . ' LIMIT 1'
            );
            $stmt->execute([$sid, $varsymbol]);
            $invoiceId = (int) $stmt->fetchColumn();
            if ($invoiceId <= 0 && (!RequestAuthorization::isClientType($request) || ClientBankAccess::canRead($request, 'invoice'))) {
                // Samostatný platební VS vydané faktury (#249) — není unikátní, proto jen
                // mezi nezaplacenými doklady a jen když je shoda jediná.
                $paymentVs = VariableSymbolNormalizer::forPayment($varsymbol);
                if ($paymentVs !== '') {
                    $stmt = $this->db->pdo()->prepare(
                        "SELECT id FROM invoices
                          WHERE supplier_id = ? AND payment_variable_symbol REGEXP '[1-9]'
                            AND CAST(payment_variable_symbol AS UNSIGNED) = CAST(? AS UNSIGNED)
                            AND status IN ('issued', 'sent', 'reminded')
                          LIMIT 2"
                    );
                    $stmt->execute([$sid, $paymentVs]);
                    $byPaymentVs = $stmt->fetchAll(\PDO::FETCH_COLUMN);
                    if (count($byPaymentVs) > 1) {
                        return Json::error($response, 'ambiguous_payment_vs',
                            "Platební VS '$varsymbol' má víc nezaplacených faktur — vyberte fakturu ze seznamu.", 409);
                    }
                    $invoiceId = (int) ($byPaymentVs[0] ?? 0);
                }
            }
            if ($invoiceId <= 0) {
                if (RequestAuthorization::isClientType($request) && !ClientBankAccess::canRead($request, 'purchase_invoice')) {
                    return Json::error($response, 'invoice_not_found', 'Doklad nebyl nalezen.', 404);
                }
                // Fallback: purchase_invoice match (přijatá faktura, my platíme dodavateli)
                $stmt = $this->db->pdo()->prepare(
                    // OR na vendor_invoice_number — viz StatementMatcher::matchPurchase
                    // (uživatel při manuálním matchi taky zadá VS dodavatele, ne naše PF-...).
                    'SELECT id FROM purchase_invoices
                       WHERE supplier_id = ?
                         AND (varsymbol = ? OR vendor_invoice_number = ?)
                       LIMIT 1'
                );
                $stmt->execute([$sid, $varsymbol, $varsymbol]);
                $pid = (int) $stmt->fetchColumn();
                if ($pid > 0) {
                    return $this->manualMatchPurchase($request, $response, $txId, $pid);
                }
                return Json::error($response, 'invoice_not_found',
                    "Faktura ani přijatá faktura s VS '$varsymbol' nenalezena.", 404);
            }
        }

        if ($invoiceId <= 0) {
            return Json::error($response, 'validation_failed', 'Chybí invoice_id nebo varsymbol.', 400);
        }

        // Faktura musí patřit aktuálnímu supplier (anti cross-supplier match)
        $invoice = $this->invoices->find($invoiceId, includeImportedCzk: true);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'invoice_not_found', 'Faktura nenalezena.', 404);
        }
        $this->clientAccess->assertDocuments($request, 'invoice', [$invoiceId]);
        $refundDocument = RefundDocument::isRefundDocument($invoice);
        // Druh dokladu, který platby nepřijímá (opravný doklad, DDKP, kalendář …), se odmítne
        // dřív, než párování cokoli zapíše: 422 s cestou v UI, ne chyba serveru.
        $notPayable = $refundDocument ? null : InvoicePaymentService::notPayableReason($invoice);
        if ($notPayable !== null) {
            return Json::error($response, \MyInvoice\Service\Invoice\InvoiceNotPayableException::CODE, $notPayable, 422);
        }
        if (
            in_array($invoice['status'], ['issued', 'sent', 'reminded'], true)
            && !$refundDocument
            && !InvoiceAmountPolicy::canBeMarkedPaid($invoice)
        ) {
            return Json::error($response, 'invalid_amount', InvoiceAmountPolicy::NON_POSITIVE_MARK_PAID_MESSAGE, 409);
        }

        $pdo = $this->db->pdo();
        $supplierId = SupplierGuard::currentId($request);

        // Načti transakci pro posted_at (datum úhrady ze skutečnosti, ne dnes), částku
        // a měnu (pro záznam platby v měně faktury) + statement_id.
        $tx = $pdo->prepare(
            'SELECT bt.posted_at, bt.statement_id, bt.amount, bt.variable_symbol, bt.bank_ref,
                    COALESCE(NULLIF(bt.currency, ""), bs.currency) AS tx_currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ? FOR UPDATE'
        );
        $tx->execute([$txId]);
        $txRow = $tx->fetch(\PDO::FETCH_ASSOC) ?: [];
        $postedAt = (string) ($txRow['posted_at'] ?? date('Y-m-d'));
        $statementId = (int) ($txRow['statement_id'] ?? 0);

        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        // Zrcadlo přijaté strany: platba proformy patří na proformu, ne na vyúčtovací fakturu
        // ({@see \MyInvoice\Service\Bank\AdvanceFinalMatchGuard}); obejití po potvrzení v UI.
        if (empty($body['force_advance_final']) && (float) ($txRow['amount'] ?? 0) > 0
            && ($violation = (new \MyInvoice\Service\Bank\AdvanceFinalMatchGuard($this->db))
                ->issuedViolation($supplierId, $invoiceId, (float) $txRow['amount'])) !== null) {
            return Json::error($response, \MyInvoice\Service\Bank\AdvanceFinalMatchGuard::CODE, $violation['message'], 409, [
                'advance_id' => $violation['advance_id'], 'advance_type' => $violation['advance_type'],
            ]);
        }

        // Nezaplacenou fakturu, kterou platby už kryjí, odmítne bez možnosti potvrzení
        // recordPayment (InvoiceAlreadySettledException). Druhou úhradu jde vědomě
        // spárovat jen na fakturu ve stavu zaplaceno, pohyb se na ni jen naváže.
        if (!$refundDocument && $invoice['status'] === 'paid' && empty($body[\MyInvoice\Service\Bank\DuplicatePaymentGuard::FORCE_FIELD])
            && ($duplicate = (new \MyInvoice\Service\Bank\DuplicatePaymentGuard($this->db))
                ->issuedViolation($supplierId, $invoiceId, $txId)) !== null) {
            return Json::error($response, \MyInvoice\Service\Bank\DuplicatePaymentGuard::CODE, $duplicate['message'], 409);
        }

        // Guard: transakce už založila platbu na JINÉ faktuře — tiché přepárování by
        // nechalo platbu (a paid stav) na původní faktuře a novou by jen flagnulo.
        // Uživatel musí nejdřív zrušit stávající spárování (smaže i platbu).
        $existingPayment = $pdo->prepare(
            'SELECT invoice_id FROM invoice_payments WHERE bank_transaction_id = ?'
        );
        $existingPayment->execute([$txId]);
        $existingPaymentInvoiceId = $existingPayment->fetchColumn();
        if ($existingPaymentInvoiceId !== false && (int) $existingPaymentInvoiceId !== $invoiceId) {
            return Json::error(
                $response,
                'tx_already_paired',
                'Transakce už eviduje platbu na jiné faktuře. Nejdřív zruš stávající spárování.',
                409,
            );
        }
        if ($refundDocument) {
            if ((float) ($txRow['amount'] ?? 0) >= 0) {
                return Json::error(
                    $response,
                    'refund_requires_outgoing',
                    'Doklad k vyplacení lze spárovat jen s odchozí platbou.',
                    409,
                );
            }
            $otherMatch = $pdo->prepare(
                'SELECT 1 FROM payment_matches
                  WHERE bank_transaction_id = ? AND (invoice_id IS NULL OR invoice_id <> ?) LIMIT 1'
            );
            $otherMatch->execute([$txId, $invoiceId]);
            if ($otherMatch->fetchColumn() !== false) {
                return Json::error(
                    $response,
                    'tx_already_paired',
                    'Transakce je už spárovaná s jiným dokladem. Nejdřív zruš stávající spárování.',
                    409,
                );
            }
        }

        $savepoint = 'bank_tx_manual_match';
        $own = self::beginAtomic($pdo, $savepoint);
        try {
            $pdo->prepare(
                "UPDATE bank_transactions
                    SET matched_invoice_id = ?, match_status = 'manual', matched_at = NOW(), matched_by = ?
                  WHERE id = ?"
            )->execute([$invoiceId, $userId ?: null, $txId]);

            // Pokud faktura ještě není paid/cancelled, zaeviduj platbu (#89) — částka
            // transakce v měně faktury. Plné pokrytí → service překlopí na 'paid';
            // podplatba → faktura zůstává pohledávkou (částečná úhrada).
            $finalDraftId = null;
            $taxDocId = null;
            $markedPaid = false;
            $partialPayment = false;
            if ($refundDocument) {
                $partialPayment = !$this->recordRefundMatch($pdo, $invoice, $txRow, $txId, $supplierId, $userId, $postedAt);
            } elseif (in_array($invoice['status'], ['issued', 'sent', 'reminded'], true)) {
                $remaining = round((float) ($invoice['amount_to_pay'] ?? 0) - (float) ($invoice['paid_total'] ?? 0), 2);
                $txAmount = (float) ($txRow['amount'] ?? 0);
                $txCurrency = isset($txRow['tx_currency']) && $txRow['tx_currency'] !== null
                    ? (string) $txRow['tx_currency']
                    : null;
                $rate = IssuedCzkAmounts::settlementRate($invoice);
                $invAmount = $this->txAmountInInvoiceCurrency(
                    $txAmount,
                    (string) ($invoice['currency'] ?? 'CZK'),
                    $rate,
                    $txCurrency,
                    $remaining,
                    FxPaymentSettlement::isFullCzkSettlement(
                        $txAmount,
                        $remaining,
                        (string) ($invoice['currency'] ?? 'CZK'),
                        $rate,
                        $txCurrency,
                    ),
                );

                // Idempotence: transakce už mohla platbu založit (legacy auto_partial flag
                // z dob před evidencí plateb ji nemá, nově ano) — nevkládat duplicitně.
                $existing = $pdo->prepare('SELECT id FROM invoice_payments WHERE bank_transaction_id = ?');
                $existing->execute([$txId]);
                if ($existing->fetchColumn() === false && $invAmount > 0 && $txAmount > 0) {
                    $recorded = $this->payments->recordPayment($invoiceId, $invAmount, $postedAt, [
                        'source'              => 'bank',
                        'bank_transaction_id' => $txId,
                        'variable_symbol'     => isset($txRow['variable_symbol']) ? (string) $txRow['variable_symbol'] : null,
                        'bank_reference'      => isset($txRow['bank_ref']) ? (string) $txRow['bank_ref'] : null,
                        'created_by'          => $userId,
                        'proforma_document_mode' => $request->getAttribute(self::PROFORMA_DOCUMENT_MODE),
                    ]);
                    $markedPaid = $recorded['became_paid'];
                    $partialPayment = !$recorded['became_paid'];

                    $finalDraftId = $recorded['final_draft_id'] ?? $finalDraftId;
                    $taxDocId = $recorded['tax_document_id'] ?? $taxDocId;
                }
            }

            // Recompute matched_count na výpisu (pro UI badge "12/14")
            if ($statementId > 0) {
                $pdo->prepare(
                    "UPDATE bank_statements
                        SET matched_count = (
                            SELECT COUNT(*) FROM bank_transactions
                             WHERE statement_id = ?
                               AND match_status IN ('auto_exact', 'auto_partial', 'manual')
                        )
                      WHERE id = ?"
                )->execute([$statementId, $statementId]);
            }
            self::commitAtomic($pdo, $own, $savepoint);
        } catch (InvoiceAlreadySettledException $e) {
            // Faktura už je plně uhrazená (třeba platbou, která po smazání výpisu ztratila
            // vazbu na pohyb) — druhá platba by ji přeplatila a zápis odúčtoval 311 podruhé.
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, InvoiceAlreadySettledException::CODE, $e->getMessage(), 409);
        } catch (\MyInvoice\Service\Invoice\InvoiceNotPayableException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, \MyInvoice\Service\Invoice\InvoiceNotPayableException::CODE, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            if (TransactionFailure::aborted($e)) throw $e;
            return Json::internalError($response, 'match_failed', 'Manuální párování selhalo: ' . $e->getMessage(), 500);
        }

        $this->recordManualMatchV2($txId, SupplierGuard::currentId($request), $userId);

        // Automatizace: zaúčtování po spárování (M5 — „spárováno" × „spárováno a zaúčtováno").
        $posting = $this->postAfterMatch($request, $txId, $userId);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.tx_manual_match', $userId ?: null, 'bank_transaction', $txId, [
            'invoice_id'      => $invoiceId,
            'paid_at'         => $postedAt,
            'final_draft_id'  => $finalDraftId,
            'partial_payment' => $partialPayment,
            'tax_document_id' => $taxDocId,
        ], $ip, $request->getHeaderLine('User-Agent'), $supplierId);
        if ($finalDraftId !== null) {
            $this->logger->log('proforma.final_issued', $userId ?: null, 'invoice', $invoiceId, [
                'final_invoice_id' => $finalDraftId,
                'trigger'          => 'bank_match_manual',
            ], $ip, $request->getHeaderLine('User-Agent'));
        }
        // Děkovný e-mail za úhradu (issue #57) — jen při autom. označení po párování
        // a jen pokud má dodavatel zapnuté auto-odesílání. Mimo transakci, best-effort
        // (service chyby odchytí — selhání e-mailu nesmí rozbít spárování).
        $thanks = null;
        if ($markedPaid && $request->getAttribute(self::SUPPRESS_PAYMENT_THANKS) !== true) {
            $thanks = $this->paymentThanks->sendForInvoice(
                $invoiceId,
                'bank_match',
                $userId ?: null,
                $ip,
                $request->getHeaderLine('User-Agent'),
                requireUnsent: true,
            );
        }

        $result = ['matched' => true, 'paid_at' => $postedAt, 'posting' => $posting];
        if ($finalDraftId !== null) {
            $result['final_draft_id'] = $finalDraftId;
        }
        if ($partialPayment) {
            $result['partial_payment'] = true;
        }
        if ($taxDocId !== null) {
            $result['tax_document_id'] = $taxDocId;
        }
        if ($thanks !== null && ($thanks['status'] ?? '') === 'sent') {
            $result['payment_thanks_sent'] = true;
        }
        return Json::ok($response, $result);
    }

    /**
     * Odchozí platba k dokladu k vyplacení (dobropis, faktura se zápornou částkou).
     * Vratka se neeviduje v invoice_payments, ale alokací v payment_matches, ze které
     * bankovní zápis účtuje 311/221, a stavem dokladu. Stejný výsledek jako
     * {@see StatementMatcher::matchIssuedCreditRefund()}; alokace nese částku v měně dokladu.
     * Volat uvnitř transakce.
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $txRow
     * @return bool true = doklad je vyplacený celý
     */
    private function recordRefundMatch(
        \PDO $pdo,
        array $invoice,
        array $txRow,
        int $txId,
        int $supplierId,
        int $userId,
        string $postedAt,
    ): bool {
        $invoiceId = (int) $invoice['id'];
        $txAmount = abs((float) ($txRow['amount'] ?? 0));
        $txCurrency = isset($txRow['tx_currency']) && $txRow['tx_currency'] !== null
            ? (string) $txRow['tx_currency']
            : null;
        $invoiceCurrency = (string) ($invoice['currency'] ?? 'CZK');
        $rate = IssuedCzkAmounts::settlementRate($invoice);
        $remaining = CreditRefundAllocation::issuedRemaining($pdo, $supplierId, $invoiceId, $txId, true);
        $amount = $remaining !== null ? round($this->txAmountInInvoiceCurrency(
            $txAmount,
            $invoiceCurrency,
            $rate,
            $txCurrency,
            $remaining,
            FxPaymentSettlement::isFullCzkSettlement($txAmount, $remaining, $invoiceCurrency, $rate, $txCurrency),
        ), 2) : 0.0;
        $allocation = CreditRefundAllocation::allocateIssued(
            $pdo,
            $supplierId,
            $txId,
            $invoiceId,
            $amount,
            'manual',
            userId: $userId ?: null,
        );
        if ($allocation === null) {
            throw new InvoiceAlreadySettledException($invoiceId, $remaining ?? 0.0);
        }

        $covered = $allocation['covered'];
        if ($covered && in_array((string) $invoice['status'], RefundDocument::OPEN_STATUSES, true)) {
            $this->payments->markCreditNoteRefunded($invoiceId, $supplierId, $postedAt);
        }
        return $covered;
    }

    /**
     * Zaúčtování po spárování (M5). API token bez plného zápisu jen páruje: deník je pro něj
     * jednosměrný ({@see \MyInvoice\Middleware\ApiScopeMiddleware}), takže pohyb zůstane
     * spárovaný a nezaúčtovaný ({@see \MyInvoice\Service\Accounting\Bank\BankPostingService::deferMatchedPosting()}).
     *
     * @return array{action:string, reason?:string}|null
     */
    private function postAfterMatch(Request $request, int $txId, int $userId): ?array
    {
        if (RequestAuthorization::isRestrictedBearer($request)) {
            return $this->bankPosting->deferMatchedPosting(SupplierGuard::currentId($request), $txId);
        }
        return $this->postingSummary($this->bankPosting->handleTransaction($txId, $userId ?: null));
    }

    /**
     * Párování ani jeho zrušení tokenem bez plného zápisu nesmí sáhnout do deníku. U pohybu
     * s živým zápisem (i nezaúčtovaným konceptem) by přepárování zápis přepsalo a zrušení
     * párování ho stornovalo, zrušení úhrady zálohy navíc dorovnává její zúčtování. Takovou
     * změnu udělá uživatel v aplikaci.
     */
    private function tokenJournalChangeError(Request $request, Response $response, int $txId, bool $unmatch): ?Response
    {
        if (!RequestAuthorization::isRestrictedBearer($request)) {
            return null;
        }
        $supplierId = SupplierGuard::currentId($request);
        $types = BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES;
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM journal_entries
              WHERE supplier_id = ? AND source_type IN (' . implode(',', array_fill(0, count($types), '?')) . ') AND source_id = ?
                AND reversed_by IS NULL
              LIMIT 1'
        );
        $stmt->execute([$supplierId, ...$types, $txId]);
        $journal = $stmt->fetchColumn() !== false;
        $advances = $unmatch && !$journal
            && array_merge(...array_values($this->bankPosting->advancesOfTransaction($supplierId, $txId))) !== [];
        if (!$journal && !$advances) {
            return null;
        }
        return Json::error($response, 'token_write_forbidden', $journal
            ? 'Pohyb má zápis v účetním deníku. Párování zaúčtovaného pohybu přes API token měnit nelze, '
                . 'zrušení párování nebo přepárování proveďte ve webovém rozhraní.'
            : 'Pohyb hradí zálohu a zrušení párování by změnilo její zúčtování v deníku. '
                . 'Proveďte ho ve webovém rozhraní.', 403);
    }

    /**
     * Normalizuje výsledek BankPostingService::handleTransaction pro odpověď (M5).
     *
     * @param array{action:string, reason?:string, warnings?:list<string>}|null $r
     * @return array{action:string, reason?:string, warnings?:list<string>}|null
     */
    private function postingSummary(?array $r): ?array
    {
        if ($r === null) {
            return null;
        }
        $out = ['action' => (string) ($r['action'] ?? 'skipped')];
        if (isset($r['reason'])) {
            $out['reason'] = (string) $r['reason'];
        }
        if (!empty($r['warnings'])) {
            $out['warnings'] = array_values($r['warnings']);
        }
        return $out;
    }

    /**
     * Stav zaúčtování transakcí pro detail výpisu (§3.7 #6). Logika žije v
     * {@see \MyInvoice\Service\Accounting\Bank\BankPostingService::transactionPostingInfo()} —
     * sdílená se záložkou „Všechny pohyby" (BankPostingSuggestionAction), ať se posted/suggested/
     * transfer nepočítá na dvou místech jinak.
     *
     * @param list<int> $txIds
     * @return array<int,array<string,mixed>>
     */
    private function loadPostingInfo(int $supplierId, array $txIds): array
    {
        return $this->bankPosting->transactionPostingInfo($supplierId, $txIds);
    }

    /**
     * Částka transakce v měně faktury (mirror StatementMatcher::txAmountInInvoiceCurrency):
     * stejná/neznámá měna → přímo; úplná FX úhrada → celý zbytek faktury;
     * částečná CZK platba cizoměnové faktury → děleno kurzem faktury. Jiná
     * nepřevoditelná kombinace použije $fallback, protože manuální match potvrzuje vazbu.
     */
    private function txAmountInInvoiceCurrency(
        float $txAmount,
        string $invCcy,
        float $rate,
        ?string $txCurrency,
        float $fallback,
        bool $settleRemaining = false,
    ): float
    {
        return FxPaymentSettlement::amountInInvoiceCurrency(
            $txAmount,
            $invCcy,
            $rate,
            $txCurrency,
            $fallback,
            $settleRemaining,
        );
    }

    /**
     * Sloučená úhrada: jedna PŘÍCHOZÍ platba pokryje VÍCE vystavených faktur naráz
     * (klient zaplatil 2+ faktur jednou platbou, součet sedí, VS nesedí).
     *
     * Pravidla (potvrzeno se zadavatelem):
     *   - jen příchozí platba (amount > 0); přijaté faktury split neřeší (mají vlastní cestu);
     *   - s invoice_ids musí všechny faktury patřit stejnému klientovi;
     *   - každá faktura se uhradí svým plným zbytkem. Běžné párování má toleranci jako
     *     návrhy. Výslovný rozpad v CZK (payout_allocations) nese částku každého dokladu:
     *     smí být nižší než zbytek (částečná úhrada), nikdy vyšší, a součet musí přesně
     *     odpovídat pohybu.
     *
     * Každá faktura dostane řádek v invoice_payments se stejným bank_transaction_id
     * (migrace 0119 uvolnila UNIQUE na (bank_transaction_id, invoice_id)). Zaplacená
     * proforma → DRAFT finální faktury. bank_transactions.matched_invoice_id ukazuje na
     * první fakturu (kvůli kompatibilitě UI/odpárování); úplný seznam drží invoice_payments.
     *
     * @param list<int> $invoiceIds
     * @param array<int,int>|null $payoutAmounts
     */
    private function manualMatchSplit(Request $request, Response $response, int $txId, array $invoiceIds, ?array $payoutAmounts = null): Response
    {
        $this->clientAccess->assertDocuments($request, 'invoice', $invoiceIds);
        $sid = SupplierGuard::currentId($request);
        $pdo = $this->db->pdo();
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);

        // Transakce — jen příchozí (sloučená úhrada nám).
        $tx = $pdo->prepare(
            'SELECT bt.posted_at, bt.statement_id, bt.amount, bt.variable_symbol, bt.bank_ref, bt.source, bt.match_status,
                    UPPER(COALESCE(NULLIF(bt.currency, ""), NULLIF(bs.currency, ""), "CZK")) AS tx_currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ? FOR UPDATE'
        );
        $tx->execute([$txId]);
        $txRow = $tx->fetch(\PDO::FETCH_ASSOC) ?: [];
        $txAmount = round((float) ($txRow['amount'] ?? 0), 2);
        if ($txAmount <= 0.0) {
            return Json::error($response, 'not_incoming',
                'Sloučenou úhradu lze spárovat jen u příchozí (kladné) platby.', 400);
        }
        $postedAt = (string) ($txRow['posted_at'] ?? date('Y-m-d'));
        $statementId = (int) ($txRow['statement_id'] ?? 0);
        $txCcy = (string) ($txRow['tx_currency'] ?? 'CZK');
        $payoutReplay = $payoutAmounts !== null && $txRow['match_status'] === 'manual';
        if ($payoutAmounts !== null) {
            if ($txRow['source'] !== 'statement' || $txCcy !== 'CZK') {
                return Json::error($response, 'invalid_payout_source', 'Souhrnná úhrada vyžaduje příchozí pohyb v CZK z bankovního výpisu.', 422);
            }
            if (array_sum($payoutAmounts) !== (int) round($txAmount * 100)) {
                return Json::error($response, 'sum_mismatch', 'Součet rozpadu musí přesně odpovídat bankovnímu pohybu.', 409);
            }
            if (!$payoutReplay) {
                $guard = $this->tokenJournalChangeError($request, $response, $txId, false);
                if ($guard !== null) return $guard;
                $available = $pdo->prepare('SELECT 1 FROM bank_transactions bt WHERE bt.id = ? AND '
                    . BankPaymentCandidateScope::sql($sid) . ' AND ' . BankTransactionPostingScope::noMigrationReviewSql('bt')
                    . ' AND NOT ' . BankTransactionPostingScope::existsSql($sid, 'bt.id'));
                $available->execute([$txId]);
                if ($available->fetchColumn() === false) {
                    return Json::error($response, 'payment_unavailable', 'Bankovní pohyb již není volný pro souhrnnou úhradu.', 409);
                }
            }
        }

        // Načti vybrané faktury (supplier scope). Pořadí dle vstupu.
        $place = implode(',', array_fill(0, count($invoiceIds), '?'));
        $reconcilableSql = InvoicePaymentService::bankReconcilableSql('ip');
        $stmt = $pdo->prepare(
            "SELECT i.id, i.supplier_id, i.invoice_type, i.status, i.client_id,
                    i.amount_to_pay, i.paid_total, i.exchange_rate, i.import_amount_to_pay_czk, cur.code AS currency,
                    (SELECT COALESCE(SUM(ip.amount), 0) FROM invoice_payments ip
                      WHERE ip.invoice_id = i.id AND {$reconcilableSql}) AS reconcilable,
                    (SELECT COUNT(*) FROM invoice_payments ip
                      WHERE ip.invoice_id = i.id AND {$reconcilableSql}) AS reconcilable_count
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ? AND i.id IN ($place)" . ($payoutAmounts === null ? '' : ' FOR UPDATE')
        );
        $stmt->execute([$sid, ...$invoiceIds]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }

        $clientId = null;
        $sumConverted = 0.0;
        $hasFx = false;
        $toPay = [];      // id => částka k úhradě v měně faktury (jen NEzaplacené → recordPayment)
        $reconcile = [];  // id => true (ZAPLACENÁ faktura → jen navázat existující platbu)
        $convById = [];   // id => příspěvek faktury v měně platby (pro re-validaci pod zámkem)
        foreach ($invoiceIds as $iid) {
            $inv = $byId[$iid] ?? null;
            if ($inv === null || (int) $inv['supplier_id'] !== $sid) {
                return Json::error($response, 'invoice_not_found', "Faktura #$iid nenalezena.", 404);
            }
            if (!in_array((string) $inv['invoice_type'], ['invoice', 'proforma'], true)) {
                return Json::error($response, 'invalid_type',
                    "Doklad #$iid není faktura ani zálohová faktura.", 409);
            }
            if (!in_array((string) $inv['status'], ['issued', 'sent', 'reminded', 'paid'], true)) {
                return Json::error($response, 'invalid_status',
                    "Fakturu #$iid v jejím stavu nelze takto spárovat.", 409);
            }
            $cid = $inv['client_id'] !== null ? (int) $inv['client_id'] : 0;
            if ($cid <= 0) {
                return Json::error($response, 'no_client', "Faktura #$iid nemá klienta.", 409);
            }
            $remaining = round((float) $inv['amount_to_pay'] - (float) $inv['paid_total'], 2);
            if ($payoutAmounts !== null) {
                if (strtoupper((string) $inv['currency']) !== 'CZK') {
                    return Json::error($response, 'currency_mismatch', 'Všechny doklady souhrnné úhrady musí být v CZK.', 409, ['invoice_id' => $iid]);
                }
                if ($payoutReplay) continue;
                // Doklad lze uhradit i částečně (typicky poslední v rozpadu), přeplatit ne.
                if ($inv['status'] === 'paid' || $payoutAmounts[$iid] > (int) round($remaining * 100)) {
                    return Json::error($response, 'payout_amount_mismatch', 'Částka souhrnné úhrady nesmí převýšit zbývající částku dokladu.', 409, ['invoice_id' => $iid]);
                }
                if (self::payoutLeavesSettledRest((int) round($remaining * 100), $payoutAmounts[$iid])) {
                    return Json::error($response, 'payout_amount_mismatch',
                        'Částečná úhrada nesmí nechat zbytek do 0,05 Kč, doklad by se uzavřel jako uhrazený. Uhraďte celý zbytek dokladu.', 409, ['invoice_id' => $iid]);
                }
                $toPay[$iid] = $payoutAmounts[$iid] / 100;
                $sumConverted += $toPay[$iid];
                continue;
            }
            if ($clientId === null) {
                $clientId = $cid;
            } elseif ($cid !== $clientId) {
                return Json::error($response, 'client_mismatch',
                    'Sloučená úhrada musí být v rámci jednoho klienta.', 409);
            }
            $isPaid = (string) $inv['status'] === 'paid' || $remaining <= self::CANDIDATE_AMOUNT_TOLERANCE;
            if ($isPaid) {
                // Zaplacená faktura → rekonciliace (navázat existující platbu, žádné dvojí
                // zdanění/přeplacení). Vyžaduje právě jednu dosud nenavázanou platbu.
                if ((int) ($inv['reconcilable_count'] ?? 0) !== 1) {
                    return Json::error($response, 'cannot_reconcile',
                        "Fakturu #$iid nelze rekonciliovat (nemá právě jednu nenavázanou platbu).", 409);
                }
                $contrib = round((float) ($inv['reconcilable'] ?? 0), 2);
                if ($contrib <= 0) {
                    return Json::error($response, 'cannot_reconcile',
                        "Fakturu #$iid nelze rekonciliovat (nulová nenavázaná platba).", 409);
                }
                $reconcile[$iid] = true;
            } else {
                if ($remaining <= 0) {
                    return Json::error($response, 'nothing_to_pay', "Faktura #$iid nemá co uhradit.", 409);
                }
                $contrib = $remaining;
                $toPay[$iid] = $remaining;
            }
            $conv = $this->remainingInTxCurrency(
                $contrib, (string) $inv['currency'], IssuedCzkAmounts::settlementRate($inv), $txCcy
            );
            if ($conv === null) {
                return Json::error($response, 'currency_mismatch',
                    "Fakturu #$iid nelze převést do měny platby (chybí kurz).", 409);
            }
            $convById[$iid] = round($conv, 2);
            $sumConverted += $conv;
            if (strtoupper((string) $inv['currency']) !== $txCcy) {
                $hasFx = true;
            }
        }

        if ($payoutReplay) {
            return $this->payoutMatchReplay($response, $sid, $txId, $postedAt, $payoutAmounts);
        }

        // Guard: součet zbytků (v měně platby) musí ≈ částka platby.
        $tol = $hasFx
            ? FxPaymentSettlement::matchTolerance($txAmount, self::CANDIDATE_AMOUNT_TOLERANCE)
            : self::CANDIDATE_AMOUNT_TOLERANCE;
        if (abs(round($sumConverted, 2) - $txAmount) > $tol) {
            return Json::error($response, 'sum_mismatch',
                'Součet faktur (' . number_format(round($sumConverted, 2), 2, ',', ' ') . ' ' . $txCcy
                . ') neodpovídá částce platby (' . number_format($txAmount, 2, ',', ' ') . ' ' . $txCcy . ').',
                409);
        }

        // Guard: transakce už eviduje platbu na faktuře MIMO vybranou množinu → odpárovat napřed.
        $existing = $pdo->prepare('SELECT invoice_id FROM invoice_payments WHERE bank_transaction_id = ?');
        $existing->execute([$txId]);
        $alreadyPaidIds = array_map('intval', $existing->fetchAll(\PDO::FETCH_COLUMN) ?: []);
        foreach ($alreadyPaidIds as $paidIid) {
            if (!in_array($paidIid, $invoiceIds, true)) {
                return Json::error($response, 'tx_already_paired',
                    'Transakce už eviduje platbu na jiné faktuře. Nejdřív zruš stávající spárování.', 409);
            }
        }

        $finalDraftIds = [];
        $taxDocumentIds = [];
        $paidInvoiceIds = [];
        $savepoint = 'bank_tx_manual_split';
        $own = self::beginAtomic($pdo, $savepoint);
        try {
            // Anti-TOCTOU (race → přeplacení): zamkni faktury a přepočti zbytky POD ZÁMKEM.
            // Souběžná platba (jiná tx / dvojklik / cron rematch) by jinak mohla fakturu
            // přeplatit — guard součtu výše běžel na hodnotách načtených mimo transakci.
            // Po zámku znovu ověříme součet; pokud se stav mezitím změnil → rollback + 409.
            $lock = $pdo->prepare("SELECT id, amount_to_pay, paid_total FROM invoices WHERE id IN ($place) FOR UPDATE");
            $lock->execute($invoiceIds);
            $lockedRem = [];
            foreach ($lock->fetchAll(\PDO::FETCH_ASSOC) as $lr) {
                $lockedRem[(int) $lr['id']] = round((float) $lr['amount_to_pay'] - (float) $lr['paid_total'], 2);
            }
            $sumLocked = 0.0;
            $newCount = 0;
            foreach ($invoiceIds as $iid) {
                if (in_array($iid, $alreadyPaidIds, true)) {
                    continue; // platba už existuje (idempotence) — nezahrnuj do součtu
                }
                $newCount++;
                if (isset($reconcile[$iid])) {
                    // Zaplacená faktura: rekonciliace nemění paid_total, příspěvek je fixní
                    // (ověřený nad nenavázanou platbou před zámkem). Žádné riziko přeplacení.
                    $sumLocked += $convById[$iid];
                    continue;
                }
                $rem = $lockedRem[$iid] ?? 0.0;
                if ($rem <= 0) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'state_changed',
                        'Stav faktur se mezitím změnil (faktura už nemá co uhradit). Zkus párování znovu.', 409);
                }
                if ($payoutAmounts !== null) {
                    // Rozpad nese vlastní částku dokladu (může být částečná); pod zámkem jen
                    // ověř, že ji zbývající dluh pořád pokryje.
                    if ($payoutAmounts[$iid] > (int) round($rem * 100)
                        || self::payoutLeavesSettledRest((int) round($rem * 100), $payoutAmounts[$iid])) {
                        self::rollbackAtomic($pdo, $own, $savepoint);
                        return Json::error($response, 'state_changed',
                            'Stav faktur se mezitím změnil (částka převyšuje zbývající dluh). Zkus párování znovu.', 409);
                    }
                    $sumLocked += $toPay[$iid];
                    continue;
                }
                $conv = $this->remainingInTxCurrency(
                    $rem, (string) $byId[$iid]['currency'], IssuedCzkAmounts::settlementRate($byId[$iid]), $txCcy
                );
                if ($conv === null) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'currency_mismatch',
                        "Fakturu #$iid nelze převést do měny platby (chybí kurz).", 409);
                }
                $toPay[$iid] = $rem;
                $sumLocked += $conv;
            }
            if ($newCount > 0 && abs(round($sumLocked, 2) - $txAmount) > $tol) {
                self::rollbackAtomic($pdo, $own, $savepoint);
                return Json::error($response, 'state_changed',
                    'Stav faktur se mezitím změnil (součet už nesedí na částku platby). Zkus párování znovu.', 409);
            }

            $pdo->prepare(
                "UPDATE bank_transactions
                    SET matched_invoice_id = ?, match_status = 'manual', matched_at = NOW(), matched_by = ?
                  WHERE id = ?"
            )->execute([$invoiceIds[0], $userId ?: null, $txId]);

            foreach ($invoiceIds as $iid) {
                if (in_array($iid, $alreadyPaidIds, true)) {
                    continue; // idempotence — platba už existuje (opakované potvrzení)
                }
                if (isset($reconcile[$iid])) {
                    // Zaplacená faktura → navázat existující platbu na transakci (bez nové platby).
                    $this->payments->reconcileToBankTransaction($iid, $txId, [
                        'variable_symbol' => isset($txRow['variable_symbol']) ? (string) $txRow['variable_symbol'] : null,
                        'bank_reference'  => isset($txRow['bank_ref']) ? (string) $txRow['bank_ref'] : null,
                    ]);
                    continue;
                }
                $recorded = $this->payments->recordPayment($iid, $toPay[$iid], $postedAt, [
                    'source'              => 'bank',
                    'bank_transaction_id' => $txId,
                    'variable_symbol'     => isset($txRow['variable_symbol']) ? (string) $txRow['variable_symbol'] : null,
                    'bank_reference'      => isset($txRow['bank_ref']) ? (string) $txRow['bank_ref'] : null,
                    'created_by'          => $userId,
                ]);
                // recordPayment ořízne bankovní platbu na zbytek podle součtu plateb, kontrola
                // pod zámkem ale vychází z paid_total. Rozpad musí zapsat přesně zadanou částku.
                if ($payoutAmounts !== null && (int) round($recorded['amount'] * 100) !== $payoutAmounts[$iid]) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'state_changed',
                        'Stav faktur se mezitím změnil (částka převyšuje zbývající dluh). Zkus párování znovu.', 409, ['invoice_id' => $iid]);
                }
                if ($recorded['became_paid']) {
                    $paidInvoiceIds[] = $iid;
                }
                if ($recorded['final_draft_id'] !== null) {
                    $finalDraftIds[$iid] = $recorded['final_draft_id'];
                }
                if ($recorded['tax_document_id'] !== null) {
                    $taxDocumentIds[$iid] = $recorded['tax_document_id'];
                }
            }

            if ($statementId > 0) {
                $pdo->prepare(
                    "UPDATE bank_statements
                        SET matched_count = (
                            SELECT COUNT(*) FROM bank_transactions
                             WHERE statement_id = ?
                               AND match_status IN ('auto_exact', 'auto_partial', 'manual')
                        )
                      WHERE id = ?"
                )->execute([$statementId, $statementId]);
            }
            self::commitAtomic($pdo, $own, $savepoint);
        } catch (InvoiceAlreadySettledException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, InvoiceAlreadySettledException::CODE, $e->getMessage(), 409);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            if (TransactionFailure::aborted($e)) throw $e;
            return Json::internalError($response, 'match_failed', 'Sloučené párování selhalo: ' . $e->getMessage(), 500);
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.tx_manual_match_split', $userId ?: null, 'bank_transaction', $txId, [
            'invoice_ids'     => $invoiceIds,
            'client_id'       => $clientId,
            'paid_at'         => $postedAt,
            'final_draft_ids' => array_values($finalDraftIds),
            'tax_document_ids' => array_values($taxDocumentIds),
        ] + ($payoutAmounts === null ? [] : ['payout_amount_cents_by_invoice' => $payoutAmounts]), $ip, $request->getHeaderLine('User-Agent'), $sid);

        // Děkovné e-maily za úhradu — per faktura, best-effort (selhání nesmí rozbít spárování).
        foreach ($paidInvoiceIds as $iid) {
            $this->paymentThanks->sendForInvoice(
                $iid, 'bank_match', $userId ?: null, $ip, $request->getHeaderLine('User-Agent'), requireUnsent: true,
            );
        }

        $this->recordManualMatchV2($txId, SupplierGuard::currentId($request), $userId);

        // Automatizace: zaúčtování sloučené úhrady (split = 1 zápis s N řádky saldokonta).
        $posting = $this->postAfterMatch($request, $txId, $userId);

        $result = ['matched' => true, 'split' => true, 'paid_at' => $postedAt, 'invoice_ids' => $invoiceIds, 'posting' => $posting];
        if ($finalDraftIds !== []) {
            $result['final_draft_ids'] = array_values($finalDraftIds);
        }
        if ($taxDocumentIds !== []) {
            $result['tax_document_ids'] = array_values($taxDocumentIds);
        }
        return Json::ok($response, $result);
    }

    /**
     * @param list<int> $purchaseInvoiceIds
     */
    private function manualMatchPurchaseSplit(
        Request $request,
        Response $response,
        int $txId,
        array $purchaseInvoiceIds,
    ): Response {
        $this->clientAccess->assertDocuments($request, 'purchase_invoice', $purchaseInvoiceIds);
        if (count($purchaseInvoiceIds) > self::SPLIT_MAX_INVOICES) {
            return Json::error($response, 'too_many_invoices', 'Najednou lze spárovat nejvýše 6 přijatých faktur.', 422);
        }

        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        $pdo = $this->db->pdo();
        $savepoint = 'bank_tx_purchase_split';
        $own = self::beginAtomic($pdo, $savepoint);
        $postedAt = date('Y-m-d');
        $statementId = 0;
        $allocations = [];

        try {
            $txStmt = $pdo->prepare(
                "SELECT bt.amount, bt.posted_at, bt.statement_id, bt.match_status,
                        UPPER(COALESCE(NULLIF(bt.currency,''), NULLIF(bs.currency,''), 'CZK')) AS currency
                   FROM bank_transactions bt
                   JOIN bank_statements bs ON bs.id = bt.statement_id
                  WHERE bt.id = ? FOR UPDATE"
            );
            $txStmt->execute([$txId]);
            $tx = $txStmt->fetch(\PDO::FETCH_ASSOC);
            if (!$tx) {
                self::rollbackAtomic($pdo, $own, $savepoint);
                return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
            }
            $txAmount = round(abs((float) $tx['amount']), 2);
            if ($txAmount <= 0) {
                self::rollbackAtomic($pdo, $own, $savepoint);
                return Json::error($response, 'invalid_direction', 'Pohyb s nulovou částkou nelze spárovat.', 409);
            }
            // Příchozí platba = sloučená vratka dodavatele za více přijatých dobropisů
            // (PurchaseRefundDocument), odchozí = úhrada více přijatých faktur.
            $incoming = (float) $tx['amount'] > 0;
            $txCurrency = strtoupper((string) $tx['currency']);
            $postedAt = (string) $tx['posted_at'];
            $statementId = (int) $tx['statement_id'];

            $issued = $pdo->prepare('SELECT COUNT(*) FROM invoice_payments WHERE bank_transaction_id = ?');
            $issued->execute([$txId]);
            if ((int) $issued->fetchColumn() > 0) {
                self::rollbackAtomic($pdo, $own, $savepoint);
                return Json::error($response, 'tx_already_paired', 'Transakce už eviduje jinou platbu. Nejdřív zruš stávající spárování.', 409);
            }

            $existingStmt = $pdo->prepare(
                'SELECT purchase_invoice_id, match_type FROM payment_matches
                  WHERE supplier_id = ? AND bank_transaction_id = ? ORDER BY purchase_invoice_id'
            );
            $existingStmt->execute([$supplierId, $txId]);
            $existingRows = $existingStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $existingIds = array_values(array_unique(array_map(
                static fn (array $row): int => (int) $row['purchase_invoice_id'],
                $existingRows,
            )));
            $requestedIds = $purchaseInvoiceIds;
            sort($existingIds);
            sort($requestedIds);
            if ($existingIds !== []) {
                foreach ($existingIds as $existingId) {
                    if (!in_array($existingId, $requestedIds, true)) {
                        self::rollbackAtomic($pdo, $own, $savepoint);
                        return Json::error($response, 'tx_already_paired', 'Transakce už eviduje jiné přijaté faktury. Nejdřív zruš stávající spárování.', 409);
                    }
                }
                $allManual = count(array_filter(
                    $existingRows,
                    static fn (array $row): bool => (string) $row['match_type'] === 'manual',
                )) === count($existingRows);
                if ($existingIds === $requestedIds && $allManual && (string) $tx['match_status'] === 'manual') {
                    $paidStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM purchase_invoices
                          WHERE id IN (" . implode(',', array_fill(0, count($requestedIds), '?')) . ")
                            AND supplier_id = ? AND status = 'paid'"
                    );
                    $paidStmt->execute(array_merge($requestedIds, [$supplierId]));
                    if ((int) $paidStmt->fetchColumn() === count($requestedIds)) {
                        self::commitAtomic($pdo, $own, $savepoint);
                        $posting = $this->postAfterMatch($request, $txId, $userId);
                        return Json::ok($response, [
                            'matched' => true,
                            'split' => true,
                            'purchase_invoice_ids' => $purchaseInvoiceIds,
                            'paid_at' => $postedAt,
                            'posting' => $posting,
                        ]);
                    }
                }
                if ($allManual || count(array_filter(
                    $existingRows,
                    static fn (array $row): bool => (string) $row['match_type'] === 'manual',
                )) > 0) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'tx_already_paired', 'Ruční alokaci transakce nelze rozšířit bez předchozího zrušení párování.', 409);
                }
            }

            $placeholders = implode(',', array_fill(0, count($purchaseInvoiceIds), '?'));
            $settledExpr = PurchaseSettledExpr::settled('p', excludeBankTransactionId: $txId);
            $invoiceStmt = $pdo->prepare(
                "SELECT p.id, p.supplier_id, p.status, p.document_kind,
                        COALESCE(p.amount_to_pay, p.total_with_vat, 0) AS amount_to_pay,
                        p.exchange_rate, cur.code AS currency,
                        ({$settledExpr}) AS settled,
                        COALESCE((SELECT SUM(oi.amount) FROM offset_agreement_items oi
                                   JOIN offset_agreements oa ON oa.id = oi.agreement_id AND oa.status = 'confirmed'
                                  WHERE oi.supplier_id = p.supplier_id AND oi.doc_type = 'purchase_invoice' AND oi.doc_id = p.id), 0)
                        + COALESCE((SELECT SUM(s.amount) FROM invoice_settlements s
                                    WHERE s.supplier_id = p.supplier_id AND s.doc_type = 'purchase_invoice'
                                      AND s.doc_id = p.id AND s.status = 'confirmed'), 0)
                        + p.settled_outside_amount AS offset_paid,
                        (SELECT COUNT(*) FROM cash_documents cd
                          WHERE cd.supplier_id = p.supplier_id AND cd.purchase_invoice_id = p.id
                            AND cd.status = 'posted') AS cash_count,
                        (SELECT COUNT(*) FROM payment_matches pm
                          JOIN bank_transactions pbt ON pbt.id = pm.bank_transaction_id
                          JOIN bank_statements pbs ON pbs.id = pbt.statement_id
                         WHERE pm.supplier_id = p.supplier_id AND pm.purchase_invoice_id = p.id
                           AND pm.bank_transaction_id <> ?
                           AND UPPER(COALESCE(NULLIF(pbt.currency,''), NULLIF(pbs.currency,''), 'CZK')) <> UPPER(cur.code)) AS cross_bank_count
                   FROM purchase_invoices p
                   JOIN currencies cur ON cur.id = p.currency_id
                  WHERE p.id IN ($placeholders) AND p.supplier_id = ?
                  FOR UPDATE"
            );
            $invoiceStmt->execute(array_merge([$txId], $purchaseInvoiceIds, [$supplierId]));
            $rows = $invoiceStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $byId = [];
            foreach ($rows as $row) {
                $byId[(int) $row['id']] = $row;
            }

            foreach ($purchaseInvoiceIds as $purchaseInvoiceId) {
                $invoice = $byId[$purchaseInvoiceId] ?? null;
                if ($invoice === null || (int) $invoice['supplier_id'] !== $supplierId) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'purchase_not_found', "Přijatá faktura #$purchaseInvoiceId nenalezena.", 404);
                }
                if (!in_array((string) $invoice['status'], ['received', 'booked', 'paid'], true)) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'invalid_status', "Přijatou fakturu #$purchaseInvoiceId v jejím stavu nelze spárovat.", 409);
                }
                if (\MyInvoice\Service\PurchaseInvoice\PurchaseRefundDocument::isRefundDocument($invoice) !== $incoming) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return $incoming
                        ? Json::error($response, 'refund_split_mixed', "Příchozí platbu lze sloučeně spárovat jen s přijatými dobropisy (vratkami). Doklad #$purchaseInvoiceId vratkou není.", 409)
                        : Json::error($response, 'purchase_credit_refund_requires_incoming', "Přijatý dobropis #$purchaseInvoiceId lze spárovat jen s příchozí vratkou, ne s odchozí platbou.", 409);
                }
            }

            if ($incoming) {
                $refundMatch = $this->allocatePurchaseRefundSplit(
                    $pdo, $supplierId, $txId, $txAmount, $txCurrency, $postedAt, $purchaseInvoiceIds, $byId, $userId,
                );
                if ($refundMatch !== null) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, $refundMatch['code'], $refundMatch['message'], 409);
                }
            }

            $mode = null;
            $expectedById = [];
            $sumExpected = 0.0;
            foreach ($incoming ? [] : $purchaseInvoiceIds as $purchaseInvoiceId) {
                $invoice = $byId[$purchaseInvoiceId];
                if (!PurchasePaymentKinds::isBankPayable((string) $invoice['document_kind'])) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'invalid_type', "Doklad #$purchaseInvoiceId není faktura, zálohová faktura ani účtenka.", 409);
                }

                $invoiceCurrency = strtoupper((string) $invoice['currency']);
                $invoiceMode = $invoiceCurrency === $txCurrency ? 'same' : 'cross';
                if ($mode === null) {
                    $mode = $invoiceMode;
                } elseif ($mode !== $invoiceMode) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'currency_mismatch', 'V jedné platbě nelze míchat doklady v měně účtu a v jiné měně.', 409);
                }

                $settled = round((float) $invoice['settled'], 2);
                $offsetPaid = round((float) $invoice['offset_paid'], 2);
                $cashCount = (int) $invoice['cash_count'];
                if ($invoiceMode === 'cross') {
                    if ($txCurrency !== FxPaymentSettlement::LOCAL_CURRENCY
                        || (float) $invoice['exchange_rate'] <= 0
                        || !PurchasePaymentKinds::allowsCrossCurrency((string) $invoice['document_kind'])
                    ) {
                        self::rollbackAtomic($pdo, $own, $savepoint);
                        return Json::error($response, 'currency_mismatch', "Přijatou fakturu #$purchaseInvoiceId nelze převést do měny platby.", 409);
                    }
                    if ($settled != 0.0 || $cashCount > 0) {
                        self::rollbackAtomic($pdo, $own, $savepoint);
                        return Json::error($response, 'cross_currency_partial_unsupported', 'Částečně uhrazenou cizoměnovou fakturu nelze párovat s korunovou platbou.', 409);
                    }
                    $expected = FxPaymentSettlement::expectedLocalAmount(
                        (float) $invoice['amount_to_pay'],
                        (float) $invoice['exchange_rate'],
                    );
                } else {
                    if ($cashCount > 0) {
                        self::rollbackAtomic($pdo, $own, $savepoint);
                        return Json::error($response, 'cannot_reconcile', "Přijatá faktura #$purchaseInvoiceId už eviduje hotovostní úhradu.", 409);
                    }
                    if ((int) $invoice['cross_bank_count'] > 0
                        || ($invoiceCurrency !== FxPaymentSettlement::LOCAL_CURRENCY && $offsetPaid != 0.0)
                    ) {
                        self::rollbackAtomic($pdo, $own, $savepoint);
                        return Json::error($response, 'cross_currency_partial_unsupported', 'Měnu předchozí částečné úhrady nelze bezpečně doložit.', 409);
                    }
                    if ((string) $invoice['status'] === 'paid') {
                        if ($settled != 0.0) {
                            self::rollbackAtomic($pdo, $own, $savepoint);
                            return Json::error($response, 'cannot_reconcile', "Přijatá faktura #$purchaseInvoiceId už eviduje úhradu.", 409);
                        }
                        $expected = round((float) $invoice['amount_to_pay'], 2);
                    } else {
                        $expected = round((float) $invoice['amount_to_pay'] - $settled, 2);
                    }
                }
                if ($expected <= 0) {
                    self::rollbackAtomic($pdo, $own, $savepoint);
                    return Json::error($response, 'nothing_to_pay', "Přijatá faktura #$purchaseInvoiceId nemá co uhradit.", 409);
                }
                $expectedById[$purchaseInvoiceId] = round($expected, 2);
                $sumExpected += $expected;
            }

            $tolerance = $mode === 'cross'
                ? FxPaymentSettlement::matchTolerance($sumExpected, self::CANDIDATE_AMOUNT_TOLERANCE)
                : self::CANDIDATE_AMOUNT_TOLERANCE;
            if (!$incoming && abs(round($sumExpected, 2) - $txAmount) > $tolerance) {
                self::rollbackAtomic($pdo, $own, $savepoint);
                return Json::error($response, 'sum_mismatch', 'Součet přijatých faktur neodpovídá částce platby.', 409);
            }

            if ($mode === 'cross') {
                $remainingCents = (int) round($txAmount * 100);
                $expectedCentsTotal = (int) round($sumExpected * 100);
                foreach ($purchaseInvoiceIds as $index => $purchaseInvoiceId) {
                    if ($index === array_key_last($purchaseInvoiceIds)) {
                        $cents = $remainingCents;
                    } else {
                        $cents = (int) floor(
                            ((int) round($expectedById[$purchaseInvoiceId] * 100))
                            * ((int) round($txAmount * 100))
                            / $expectedCentsTotal
                        );
                        $remainingCents -= $cents;
                    }
                    $allocations[$purchaseInvoiceId] = $cents / 100;
                }
            } else {
                $allocations = $expectedById;
            }

            foreach ($incoming ? [] : $purchaseInvoiceIds as $purchaseInvoiceId) {
                \MyInvoice\Service\Bank\PurchasePaymentMatchWriter::record(
                    $pdo,
                    $supplierId,
                    $txId,
                    $purchaseInvoiceId,
                    $allocations[$purchaseInvoiceId],
                    'manual',
                    null,
                    $userId ?: null,
                    new \MyInvoice\Service\Bank\AdvanceFinalMatchGuard($this->db),
                );
                $pdo->prepare(
                    "UPDATE purchase_invoices SET status = 'paid', paid_at = COALESCE(paid_at, ?) WHERE id = ? AND supplier_id = ?"
                )->execute([$postedAt, $purchaseInvoiceId, $supplierId]);
            }

            $pdo->prepare(
                "UPDATE bank_transactions
                    SET matched_invoice_id = NULL, match_status = 'manual', matched_at = NOW(), matched_by = ?
                  WHERE id = ?"
            )->execute([$userId ?: null, $txId]);
            if ($statementId > 0) {
                $pdo->prepare(
                    "UPDATE bank_statements SET matched_count = (
                        SELECT COUNT(*) FROM bank_transactions
                         WHERE statement_id = ? AND match_status IN ('auto_exact', 'auto_partial', 'manual')
                    ) WHERE id = ?"
                )->execute([$statementId, $statementId]);
            }
            (new \MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus($this->db))
                ->afterPaymentsChanged($supplierId, $purchaseInvoiceIds);
            self::commitAtomic($pdo, $own, $savepoint);
        } catch (\MyInvoice\Service\Bank\AdvanceFinalMatchException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, \MyInvoice\Service\Bank\AdvanceFinalMatchGuard::CODE, $e->getMessage(), 409, [
                'advance_id' => $e->advanceId, 'advance_type' => $e->advanceType,
            ]);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            if (TransactionFailure::aborted($e)) throw $e;
            return Json::internalError($response, 'match_failed', 'Sloučené párování přijatých faktur selhalo: ' . $e->getMessage(), 500);
        }

        $this->recordManualMatchV2($txId, $supplierId, $userId);
        $posting = $this->postAfterMatch($request, $txId, $userId);
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.tx_manual_match_purchase_split', $userId ?: null, 'bank_transaction', $txId, [
            'purchase_invoice_ids' => $purchaseInvoiceIds,
            'paid_at' => $postedAt,
        ], $ip, $request->getHeaderLine('User-Agent'), $supplierId);

        return Json::ok($response, [
            'matched' => true,
            'split' => true,
            'purchase_invoice_ids' => $purchaseInvoiceIds,
            'paid_at' => $postedAt,
            'posting' => $posting,
        ]);
    }

    /**
     * Sloučená vratka: jedna příchozí platba vrací peníze za více přijatých dobropisů
     * (nebo konečných faktur s přeplatkem záloh). Každý doklad dostane celý svůj zbytek
     * vratky stejně jako při jednotlivém párování ({@see CreditRefundAllocation}), součet
     * musí sedět na částku platby. Jen koruny: cizoměnovou vratku zaúčtování banky neumí.
     * Volá se uvnitř transakce se zamčeným pohybem i doklady.
     *
     * @param list<int> $purchaseInvoiceIds
     * @param array<int,array<string,mixed>> $byId
     * @return array{code:string,message:string}|null chyba, nebo null po zápisu alokací
     */
    private function allocatePurchaseRefundSplit(
        \PDO $pdo,
        int $supplierId,
        int $txId,
        float $txAmount,
        string $txCurrency,
        string $postedAt,
        array $purchaseInvoiceIds,
        array $byId,
        int $userId,
    ): ?array {
        $remainingById = [];
        foreach ($purchaseInvoiceIds as $purchaseInvoiceId) {
            $currency = strtoupper((string) $byId[$purchaseInvoiceId]['currency']);
            if ($currency !== $txCurrency || $currency !== FxPaymentSettlement::LOCAL_CURRENCY) {
                return ['code' => 'currency_mismatch', 'message' => "Sloučenou vratku lze spárovat jen s korunovými dobropisy v měně platby (doklad #$purchaseInvoiceId)."];
            }
            $remaining = CreditRefundAllocation::purchaseRemaining($pdo, $supplierId, $purchaseInvoiceId, $txId, true);
            if ($remaining === null || $remaining <= InvoicePaymentService::TOLERANCE) {
                return ['code' => InvoiceAlreadySettledException::CODE, 'message' => "Přijatý dobropis #$purchaseInvoiceId už nemá co vracet."];
            }
            $remainingById[$purchaseInvoiceId] = $remaining;
        }
        if (abs(round(array_sum($remainingById), 2) - $txAmount) > self::CANDIDATE_AMOUNT_TOLERANCE) {
            return ['code' => 'sum_mismatch', 'message' => 'Součet přijatých dobropisů neodpovídá částce platby.'];
        }
        foreach ($remainingById as $purchaseInvoiceId => $remaining) {
            $allocation = CreditRefundAllocation::allocatePurchase(
                $pdo,
                $supplierId,
                $txId,
                $purchaseInvoiceId,
                $remaining,
                'manual',
                userId: $userId ?: null,
            );
            if ($allocation === null || !$allocation['covered']) {
                return ['code' => InvoiceAlreadySettledException::CODE, 'message' => "Zbytek přijatého dobropisu #$purchaseInvoiceId se mezitím změnil."];
            }
            // Ručně uhrazený dobropis jen navážeme, paid_at nepřepisujeme (jako jednotlivé párování).
            $pdo->prepare(
                "UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ? AND supplier_id = ? AND status <> 'paid'"
            )->execute([$postedAt, $purchaseInvoiceId, $supplierId]);
        }
        return null;
    }

    /**
     * Manual match transakce ↔ purchase_invoice (přijatá faktura, outgoing payment).
     * Používá payment_matches table (N:N model), na rozdíl od vystavených které mají
     * 1:1 přes bank_transactions.matched_invoice_id.
     */
    private function manualMatchPurchase(Request $request, Response $response, int $txId, int $purchaseInvoiceId): Response
    {
        $this->clientAccess->assertDocuments($request, 'purchase_invoice', [$purchaseInvoiceId]);
        $supplierId = SupplierGuard::currentId($request);
        $pdo = $this->db->pdo();

        // Validate purchase invoice belongs to tenant + is in payable status
        $stmt = $pdo->prepare(
            'SELECT id, supplier_id, status, document_kind,
                    COALESCE(amount_to_pay, total_with_vat, 0) AS amount_to_pay
               FROM purchase_invoices WHERE id = ?'
        );
        $stmt->execute([$purchaseInvoiceId]);
        $pi = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$pi || (int) $pi['supplier_id'] !== $supplierId) {
            return Json::error($response, 'purchase_not_found', 'Přijatá faktura nenalezena.', 404);
        }
        // 'paid' povolujeme — kandidáti nabízejí i zaplacené faktury (duplicitní/druhá
        // platba, doplatek); transakci jen navážeme, paid_at nepřepisujeme (viz níže).
        // Mirror StatementMatcher::matchPurchase i vystavené faktury (manualMatch).
        $alreadyPaid = ($pi['status'] === 'paid');
        if (!in_array($pi['status'], ['received', 'booked', 'paid'], true)) {
            return Json::error($response, 'invalid_status',
                "Přijatou fakturu ve stavu '{$pi['status']}' nelze spárovat.", 409);
        }
        // Load transaction for amount + posted_at
        $tx = $pdo->prepare(
            'SELECT bt.posted_at, bt.amount, bt.statement_id, bt.card_last4,
                    bt.original_amount, bt.original_currency,
                    COALESCE(NULLIF(bt.currency, ""), NULLIF(bs.currency, "")) AS currency
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id = ? FOR UPDATE'
        );
        $tx->execute([$txId]);
        $txRow = $tx->fetch(\PDO::FETCH_ASSOC) ?: [];
        $postedAt = (string) ($txRow['posted_at'] ?? date('Y-m-d'));
        $statementId = (int) ($txRow['statement_id'] ?? 0);
        $absAmount = abs((float) ($txRow['amount'] ?? 0));
        $txCurrency = isset($txRow['currency']) && $txRow['currency'] !== null ? strtoupper((string) $txRow['currency']) : null;
        // Vratka dodavatele: přijatý dobropis i konečná faktura s přeplatkem záloh
        // (záporná částka k úhradě, PurchaseRefundDocument).
        $creditRefund = \MyInvoice\Service\PurchaseInvoice\PurchaseRefundDocument::isRefundDocument($pi);
        // Příchozí platba k běžné přijaté faktuře nebo záloze je vrácená úhrada: zbytek zvyšuje,
        // doklad neuzavírá a druhou úhradou není.
        $returnedPayment = !$creditRefund && (float) ($txRow['amount'] ?? 0) > 0;
        if ($creditRefund && (float) ($txRow['amount'] ?? 0) <= 0) {
            return Json::error(
                $response,
                'purchase_credit_refund_requires_incoming',
                (string) $pi['document_kind'] === 'credit_note'
                    ? 'Přijatý dobropis lze spárovat jen s příchozí vratkou.'
                    : 'Faktura s přeplatkem záloh (záporná částka k úhradě) se páruje s příchozí platbou, kterou dodavatel přeplatek vrací.',
                409,
            );
        }

        // Platba zálohy patří na zálohu, ne na konečnou fakturu. Vědomé obejití
        // (`force_advance_final`) jde jen po potvrzení v UI.
        $force = !empty(((array) ($request->getParsedBody() ?? []))['force_advance_final']);
        $advanceGuard = $force ? null : new \MyInvoice\Service\Bank\AdvanceFinalMatchGuard($this->db);
        if ($advanceGuard !== null && ($violation = $advanceGuard->purchaseViolation($supplierId, $purchaseInvoiceId, $absAmount)) !== null) {
            return Json::error($response, \MyInvoice\Service\Bank\AdvanceFinalMatchGuard::CODE, $violation['message'], 409, [
                'advance_id' => $violation['advance_id'], 'advance_type' => $violation['advance_type'],
            ]);
        }

        if (!$creditRefund && !$returnedPayment && empty(((array) ($request->getParsedBody() ?? []))[\MyInvoice\Service\Bank\DuplicatePaymentGuard::FORCE_FIELD])
            && ($duplicate = (new \MyInvoice\Service\Bank\DuplicatePaymentGuard($this->db))
                ->purchaseViolation($supplierId, $purchaseInvoiceId, $txId)) !== null) {
            return Json::error($response, \MyInvoice\Service\Bank\DuplicatePaymentGuard::CODE, $duplicate['message'], 409);
        }

        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);

        $partial = null;
        $savepoint = 'bank_tx_purchase_match';
        $own = self::beginAtomic($pdo, $savepoint);
        try {
            if ($creditRefund) {
                $docStmt = $pdo->prepare(
                    'SELECT p.exchange_rate, cur.code AS currency
                       FROM purchase_invoices p
                       JOIN currencies cur ON cur.id = p.currency_id
                      WHERE p.id = ? AND p.supplier_id = ?
                      FOR UPDATE'
                );
            } else {
                // Zbytek dokladu BEZ tohoto pohybu (opakované párování ho nesmí počítat proti
                // sobě), v měně dokladu — SSOT PurchaseSettledExpr, zamčený s dokladem.
                $settled = PurchaseSettledExpr::settled('p', excludeBankTransactionId: $txId);
                $docStmt = $pdo->prepare(
                    "SELECT p.amount_to_pay - ({$settled}) AS remaining, p.exchange_rate, cur.code AS currency
                       FROM purchase_invoices p
                       JOIN currencies cur ON cur.id = p.currency_id
                      WHERE p.id = ? AND p.supplier_id = ?
                      FOR UPDATE"
                );
            }
            $docStmt->execute([$purchaseInvoiceId, $supplierId]);
            $doc = $docStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $docCurrency = strtoupper((string) ($doc['currency'] ?? 'CZK'));
            $docRate = (float) ($doc['exchange_rate'] ?? 0);
            $originalInDoc = null;
            if ($creditRefund) {
                $remaining = CreditRefundAllocation::purchaseRemaining(
                    $pdo,
                    $supplierId,
                    $purchaseInvoiceId,
                    $txId,
                    true,
                );
                if ($remaining === null || $remaining <= InvoicePaymentService::TOLERANCE) {
                    throw new InvoiceAlreadySettledException($purchaseInvoiceId, $remaining ?? 0.0);
                }
                $settleRemaining = FxPaymentSettlement::isFullCzkSettlement(
                    $absAmount,
                    $remaining,
                    $docCurrency,
                    $docRate,
                    $txCurrency,
                );
                $paidInDocCurrency = FxPaymentSettlement::amountInInvoiceCurrency(
                    $absAmount,
                    $docCurrency,
                    $docRate,
                    $txCurrency,
                    $remaining,
                    $settleRemaining,
                );
                $paymentMatchAmount = $absAmount;
                if ($paidInDocCurrency > $remaining + InvoicePaymentService::TOLERANCE) {
                    $paymentMatchAmount = round($absAmount * $remaining / $paidInDocCurrency, 2);
                }
                $allocation = CreditRefundAllocation::allocatePurchase(
                    $pdo,
                    $supplierId,
                    $txId,
                    $purchaseInvoiceId,
                    $paidInDocCurrency,
                    'manual',
                    userId: $userId ?: null,
                    paymentMatchAmount: $paymentMatchAmount,
                );
                if ($allocation === null) {
                    throw new InvoiceAlreadySettledException($purchaseInvoiceId, $remaining);
                }
                $settlesFully = $allocation['covered'];
                if (!$settlesFully) {
                    $partial = [
                        'remaining' => round($allocation['remaining'] - $allocation['amount'], 2),
                        'currency' => $docCurrency,
                    ];
                }
            } else {
                $remaining = round((float) ($doc['remaining'] ?? 0), 2);

                // Ruční spárování dřív doklad označilo jako uhrazený vždy, bez ohledu na částku.
                // Banka pak zaúčtovala jen skutečnou platbu a na 321 zůstal nedoplatek, který
                // doklad ani saldokonto neukázaly. Uzavírá se proto jen platba, která zbytek
                // pokryje v téže toleranci, se kterou ho pak dorovná banka
                // (FxPaymentSettlement::settlesRemaining — sdílí ji normalizace 548/648
                // i automatické párování). Menší platba nechá doklad částečně uhrazený a UI
                // nabídne rozdíl vyrovnat zápočtem proti účtu. Sloučená úhrada
                // (manualMatchPurchaseSplit) nesoulad odmítá celou, proto ji to netýká.
                // Banka uvádí původní částku v měně dokladu (karta za dolarovou službu
                // z korunového účtu): úhrada se posuzuje jí, ne přepočtem korun kurzem
                // dokladu (stejně jako PurchaseSettledExpr). Je přesná, takže doklad uzavře
                // jen platba, která zbytek pokryje na haléř; zaúčtování ji odúčtuje přesně.
                $originalInDoc = strtoupper((string) ($txRow['original_currency'] ?? '')) === $docCurrency
                    && abs((float) ($txRow['original_amount'] ?? 0)) >= 0.005
                    ? round(abs((float) $txRow['original_amount']), 2)
                    : null;
                $settlesFully = !$returnedPayment && ($originalInDoc !== null
                    ? $originalInDoc >= round($remaining - 0.005, 2)
                    : FxPaymentSettlement::settlesRemaining(
                        $absAmount,
                        $remaining,
                        $docCurrency,
                        $docRate,
                        $txCurrency,
                        ($txRow['card_last4'] ?? null) !== null,
                    ));
            }

            // Mark purchase paid — jen pokud ještě není (ručně zaplacenou jen navážeme,
            // status/paid_at nepřepisujeme — respektujeme stav nastavený uživatelem).
            // Výjimkou je záloha: AdvanceCoveredPaidStatus níž jí srovná datum podle plateb.
            if (!$alreadyPaid && $settlesFully) {
                $pdo->prepare(
                    "UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?"
                )->execute([$postedAt, $purchaseInvoiceId]);
            }
            if (!$creditRefund && !$settlesFully) {
                $paidInDocCurrency = $originalInDoc
                    ?? FxPaymentSettlement::amountInInvoiceCurrency($absAmount, $docCurrency, $docRate, $txCurrency, 0.0);
                $partial = [
                    'remaining' => round($remaining + ($returnedPayment ? 1 : -1) * $paidInDocCurrency, 2),
                    'currency'  => $docCurrency,
                ];
            }

            if (!$creditRefund) {
                // Pohyb z auto_partial už auto řádek pro tuto dvojici má — ruční párování ho převezme.
                \MyInvoice\Service\Bank\PurchasePaymentMatchWriter::record(
                    $pdo, $supplierId, $txId, $purchaseInvoiceId, $absAmount, 'manual', null, $userId ?: null, $advanceGuard,
                );
            }

            // Mark transakci jako manual (matched_invoice_id zůstane NULL — to je pro vystavené)
            $pdo->prepare(
                "UPDATE bank_transactions
                    SET match_status = 'manual', matched_at = NOW(), matched_by = ?
                  WHERE id = ?"
            )->execute([$userId ?: null, $txId]);

            // Recompute statement counter
            if ($statementId > 0) {
                $pdo->prepare(
                    "UPDATE bank_statements SET matched_count = (
                        SELECT COUNT(*) FROM bank_transactions
                         WHERE statement_id = ? AND match_status IN ('auto_exact', 'auto_partial', 'manual')
                    ) WHERE id = ?"
                )->execute([$statementId, $statementId]);
            }
            (new \MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus($this->db))
                ->afterPaymentsChanged($supplierId, [$purchaseInvoiceId]);
            self::commitAtomic($pdo, $own, $savepoint);
        } catch (InvoiceAlreadySettledException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, InvoiceAlreadySettledException::CODE, $e->getMessage(), 409);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            if (TransactionFailure::aborted($e)) throw $e;
            return Json::internalError($response, 'match_failed', 'Párování selhalo: ' . $e->getMessage(), 500);
        }
        $this->clientBankAccounts->captureForPurchaseInvoiceTransaction($purchaseInvoiceId, $txId);
        $this->recordManualMatchV2($txId, $supplierId, $userId);

        // Automatizace: zaúčtování úhrady přijaté faktury (321/221).
        $posting = $this->postAfterMatch($request, $txId, $userId);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.tx_manual_match_purchase', $userId ?: null, 'bank_transaction', $txId, [
            'purchase_invoice_id' => $purchaseInvoiceId,
            'paid_at'             => $postedAt,
            'amount'              => $absAmount,
            'partial_payment'     => $partial !== null,
        ], $ip, $request->getHeaderLine('User-Agent'), $supplierId);

        $result = [
            'matched'             => true,
            'paid_at'             => $postedAt,
            'purchase_invoice_id' => $purchaseInvoiceId,
            'posting'             => $posting,
        ];
        if ($partial !== null) {
            $result['partial_payment'] = true;
            $result['remaining'] = $partial['remaining'];
            $result['currency'] = $partial['currency'];
        }
        if ($returnedPayment) {
            $result['returned_payment'] = true;
        }
        return Json::ok($response, $result);
    }

    private function recordManualMatchV2(int $transactionId, int $supplierId, int $userId): void
    {
        try {
            $this->matchV2->recordManual($transactionId, $supplierId, $userId);
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($this->db->pdo(), $e)) throw $e;
        }
    }

    public function unmatch(Request $request, Response $response, array $args): Response
    {
        return $this->withCurrentBankSource($request, $response, (int) ($args['id'] ?? 0), false,
            fn (): Response => $this->unmatchWithCurrentSource($request, $response, $args));
    }

    private function unmatchWithCurrentSource(Request $request, Response $response, array $args): Response
    {
        $guard = $this->tokenJournalChangeError($request, $response, (int) ($args['id'] ?? 0), true);
        if ($guard !== null) return $guard;
        if (!RequestAuthorization::isClientType($request)) return $this->performUnmatch($request, $response, $args);
        if (!RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE)) return Json::error($response, 'forbidden', 'Chybí oprávnění pro párování banky.', 403);
        $pdo = $this->db->pdo();
        $own = self::beginAtomic($pdo, 'client_bank_unmatch');
        try {
            $tx = $this->lockOwnedTransaction($request, (int) ($args['id'] ?? 0));
            if (!in_array($tx['match_status'], ['manual', 'auto_exact', 'auto_partial'], true)) throw new \DomainException('Pohyb nemá párování, které lze zrušit.', 409);
            $this->clientAccess->assertTransactionDocuments($request, $tx);
            $result = $this->performUnmatch($request, $response, $args);
            if ($result->getStatusCode() >= 400) self::rollbackAtomic($pdo, $own, 'client_bank_unmatch');
            else self::commitAtomic($pdo, $own, 'client_bank_unmatch');
            return $result;
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, 'client_bank_unmatch', $e);
            if ($e instanceof \DomainException) return Json::error($response, 'payment_unavailable', $e->getMessage(), self::domainHttpStatus($e));
            throw $e;
        }
    }

    /** Má pohyb živý zaúčtovaný zápis v deníku (banka, vypořádání nebo odpis karty)? */
    private function hasPostedBankEntry(int $supplierId, int $txId): bool
    {
        $types = BankTransactionReleaseService::TRANSACTION_SOURCE_TYPES;
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM journal_entries
              WHERE supplier_id = ? AND source_type IN (' . implode(',', array_fill(0, count($types), '?')) . ') AND source_id = ?
                AND reversed_by IS NULL AND posted_at IS NOT NULL
              LIMIT 1'
        );
        $stmt->execute([$supplierId, ...$types, $txId]);
        return $stmt->fetchColumn() !== false;
    }

    private function performUnmatch(Request $request, Response $response, array $args): Response
    {
        $txId = (int) ($args['id'] ?? 0);
        if (!$this->txBelongsToCurrentSupplier($request, $txId, true)) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }

        $pdo = $this->db->pdo();
        $supplierId = SupplierGuard::currentId($request);

        $stmt = $pdo->prepare(
            'SELECT id, statement_id, matched_invoice_id, posted_at, match_status
               FROM bank_transactions WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$txId]);
        $tx = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$tx) {
            return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
        }

        $statementId = (int) $tx['statement_id'];
        $invoiceId = $tx['matched_invoice_id'] !== null ? (int) $tx['matched_invoice_id'] : 0;

        // Supplier scope check — fakturu (pokud byla spárována) ověř proti aktuálnímu supplier.
        // Pokud transakce nebyla spárovaná (jen 'ignored'), ověř scope přes statement → currencies.
        if ($invoiceId > 0) {
            $invoice = $this->invoices->find($invoiceId);
            if (!SupplierGuard::owns($request, $invoice)) {
                return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
            }
        } else {
            $sid = SupplierGuard::currentId($request);
            if (!$this->ownership->statementOwned($statementId, $sid)) {
                return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
            }
        }

        // Zrušení párování zaúčtovaného pohybu stornuje nebo odpojí zápis v deníku
        // stejně jako /unpost, proto u interní role vyžaduje stejná práva. Nezaúčtovaný
        // pohyb dál stačí bank WRITE. Klientská role v portálu páruje i ruší párování
        // vlastních pohybů (párování samo účtuje), hlídá ji clientAccess a uzavřené období.
        if (!RequestAuthorization::isClientType($request)
            && $this->hasPostedBankEntry($supplierId, $txId)
            && (!RequestAuthorization::allows($request, 'bank.unpost', AccessLevel::WRITE)
                || !RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE))) {
            return Json::error($response, 'forbidden',
                'Pohyb je zaúčtovaný. Zrušení párování stornuje zápis v deníku a vyžaduje oprávnění odúčtovat banku.', 403);
        }

        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);

        $savepoint = 'bank_tx_unmatch';
        $own = self::beginAtomic($pdo, $savepoint);
        try {
            try {
                $this->matchV2->recordUnmatch($txId, $supplierId, $userId);
            } catch (\Throwable $e) {
                if (TransactionFailure::rollbackIfAborted($pdo, $e)) throw $e;
            }
            // Storno/odpojení zápisu, zrušení platby, vazby na přijatou fakturu a přepočet
            // stavu dokladů — sdílené se smazáním výpisu. Zavřené období nebo daňový
            // doklad k platbě → 409, zrušení párování se nedokončí.
            $released = $this->release->release(
                $supplierId,
                $txId,
                BankTransactionReleaseService::MODE_UNMATCH,
                $userId ?: null,
            );
            self::commitAtomic($pdo, $own, $savepoint);
        } catch (BankTransactionReleaseException $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, $savepoint, $e);
            if (TransactionFailure::aborted($e)) throw $e;
            return Json::internalError($response, 'unmatch_failed', 'Zrušení spárování selhalo: ' . $e->getMessage(), 500);
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.tx_unmatch', $userId ?: null, 'bank_transaction', $txId, [
            'previous_invoice_id' => $invoiceId ?: null,
            'previous_status'     => $tx['match_status'] ?? null,
            'journal'             => $released['journal'],
        ], $ip, $request->getHeaderLine('User-Agent'), $supplierId);

        return Json::ok($response, ['unmatched' => true]);
    }

    public function ignore(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.ignore', AccessLevel::WRITE)) return Json::error($response, 'forbidden', 'Chybí oprávnění pro ignorování plateb.', 403);
        $body = (array) $request->getParsedBody();
        $note = $body['note'] ?? null;
        if ($note !== null && (!is_string($note) || mb_strlen($note) > 1000)) {
            return Json::error($response, 'validation_error', 'Poznámka musí být text o nejvýše 1000 znacích.', 422);
        }
        $txId = (int) ($args['id'] ?? 0);
        $pdo = $this->db->pdo();
        $own = self::beginAtomic($pdo, 'bank_tx_ignore');
        try {
            $tx = $this->lockOwnedTransaction($request, $txId);
            if (RequestAuthorization::isClientType($request) && $tx['match_status'] !== 'unmatched' && !($tx['match_status'] === 'ignored' && $tx['ignore_origin'] === 'manual')) {
                throw new \DomainException('Ignorovat lze pouze nespárovaný pohyb.', 409);
            }
            if (RequestAuthorization::isClientType($request)) $this->assertUnallocated($tx);
            if (RequestAuthorization::isClientType($request) && $tx['match_status'] === 'unmatched') {
                $this->clientAccess->assertAvailable($request, $txId);
            }
            $allocated = $pdo->prepare('SELECT 1 FROM other_item_allocations WHERE bank_transaction_id = ? AND reversed_on IS NULL LIMIT 1');
            $allocated->execute([$txId]);
            if ($allocated->fetchColumn() !== false) {
                throw new \DomainException('Pohyb je přiřazený ostatní položce. Nejprve zrušte přiřazení.', 409);
            }
            $note = array_key_exists('note', $body) ? ($note !== null ? trim($note) : null) : $tx['ignore_note'];
            $note = $note === '' ? null : $note;
            $this->bankPosting->onIgnore(SupplierGuard::currentId($request), $txId);
            $pdo->prepare("UPDATE bank_transactions SET match_status = 'ignored', ignore_origin = 'manual', ignore_note = ? WHERE id = ?")->execute([$note, $txId]);
            $pdo->prepare("UPDATE bank_statements SET matched_count = (SELECT COUNT(*) FROM bank_transactions WHERE statement_id = ? AND match_status IN ('auto_exact', 'auto_partial', 'manual')) WHERE id = ?")
                ->execute([(int) $tx['statement_id'], (int) $tx['statement_id']]);
            $this->logIgnoreChange($request, $txId, 'bank.tx_ignore', ['note' => $note, 'previous_status' => $tx['match_status'], 'previous_invoice_id' => $tx['matched_invoice_id']]);
            self::commitAtomic($pdo, $own, 'bank_tx_ignore');
            return Json::ok($response, ['ignored' => true, 'ignore_note' => $note]);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, 'bank_tx_ignore', $e);
            if ($e instanceof \MyInvoice\Service\Accounting\PostingException) return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
            if ($e instanceof \DomainException) return Json::error($response, 'payment_unavailable', $e->getMessage(), self::domainHttpStatus($e));
            throw $e;
        }
    }

    public function unignore(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.ignore', AccessLevel::WRITE)) return Json::error($response, 'forbidden', 'Chybí oprávnění pro ignorování plateb.', 403);
        $txId = (int) ($args['id'] ?? 0);
        $pdo = $this->db->pdo();
        $own = self::beginAtomic($pdo, 'bank_tx_unignore');
        try {
            $tx = $this->lockOwnedTransaction($request, $txId);
            if ($tx['match_status'] !== 'ignored' || $tx['ignore_origin'] !== 'manual') {
                throw new \DomainException('Zrušit lze pouze ruční ignorování pohybu.', 409);
            }
            $this->assertUnallocated($tx);
            $pdo->prepare("UPDATE bank_transactions SET match_status = 'unmatched', ignore_origin = NULL, ignore_note = NULL WHERE id = ?")->execute([$txId]);
            $this->logIgnoreChange($request, $txId, 'bank.tx_unignore', ['previous_note' => $tx['ignore_note'], 'previous_status' => $tx['match_status']]);
            self::commitAtomic($pdo, $own, 'bank_tx_unignore');
            return Json::ok($response, ['unmatched' => true]);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, 'bank_tx_unignore', $e);
            if ($e instanceof \MyInvoice\Service\Accounting\PostingException) return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
            if ($e instanceof \DomainException) return Json::error($response, 'payment_unavailable', $e->getMessage(), self::domainHttpStatus($e));
            throw $e;
        }
    }

    private static function domainHttpStatus(\DomainException $exception): int
    {
        $code = $exception->getCode();
        return is_int($code) && $code >= 400 && $code <= 599 ? $code : 409;
    }

    /**
     * Smaže jeden pohyb načtený z bankovního API (duplicitu po změně systému banky).
     * Pravidla drží {@see \MyInvoice\Service\Bank\BankTransactionDeletion}; tady je jen
     * oprávnění (import výpisu, ne klient) a záznam do auditu.
     */
    public function deleteTransaction(Request $request, Response $response, array $args): Response
    {
        if (RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Chybí oprávnění ke smazání pohybu.', 403);
        }
        $txId = (int) ($args['id'] ?? 0);
        $pdo = $this->db->pdo();
        $own = self::beginAtomic($pdo, 'bank_tx_delete');
        try {
            $deleted = (new \MyInvoice\Service\Bank\BankTransactionDeletion($pdo))->delete(SupplierGuard::currentId($request), $txId);
            $this->logIgnoreChange($request, $txId, 'bank.tx_deleted', $deleted);
            self::commitAtomic($pdo, $own, 'bank_tx_delete');
            return Json::ok($response, ['deleted' => true, 'statement_id' => $deleted['statement_id']]);
        } catch (\Throwable $e) {
            self::rollbackAtomic($pdo, $own, 'bank_tx_delete', $e);
            if ($e instanceof \DomainException) {
                return Json::error($response, $e->getCode() === 404 ? 'not_found' : 'transaction_not_deletable', $e->getMessage(), $e->getCode() === 404 ? 404 : 409);
            }
            throw $e;
        }
    }

    private function logIgnoreChange(Request $request, int $txId, string $event, array $context): void
    {
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        $this->logger->log($event, $userId ?: null, 'bank_transaction', $txId, $context,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), SupplierGuard::currentId($request));
    }

    /**
     * Přepároj všechny dosud nespárované transakce výpisu — užitečné poté, co
     * uživatel ex-post doplnil přijaté/vystavené faktury, které by se daly napárovat.
     *
     * Volá StatementMatcher::matchBatch() pro transakce ve stavu 'unmatched' nebo
     * 'auto_partial' a přesné shody, kterým chybí evidence platby u neuhrazené faktury.
     */
    public function rematch(Request $request, Response $response, array $args): Response
    {
        $statementId = (int) ($args['id'] ?? 0);
        $sid = SupplierGuard::currentId($request);
        if ($sid <= 0 || $statementId <= 0) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        $pdo = $this->db->pdo();
        if (!$this->ownership->statementOwned($statementId, $sid)) {
            return Json::error($response, 'not_found', 'Výpis nenalezen.', 404);
        }

        $txs = $pdo->prepare(
            "SELECT bt.id FROM bank_transactions bt
              WHERE " . StatementTransactionScope::sql($statementId) . "
                AND " . BankNoticeLifecycle::activeSql('bt') . "
                AND (bt.match_status IN ('unmatched', 'auto_partial')
                    OR (bt.match_status = 'auto_exact' AND EXISTS (
                        SELECT 1 FROM invoices i WHERE i.id = bt.matched_invoice_id
                          AND i.supplier_id = ? AND i.status IN ('issued', 'sent', 'reminded')
                          AND i.paid_total = 0
                          AND NOT EXISTS (SELECT 1 FROM invoice_payments ip WHERE ip.invoice_id = i.id)
                    )))"
        );
        $txs->execute([$sid]);
        $txIds = $txs->fetchAll(\PDO::FETCH_COLUMN);

        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        $r = $this->rematcher->rematch(array_map('intval', $txIds), $userId ?: null);
        $newlyMatched = $r['newly_matched'];
        $newlyPartial = $r['newly_partial'];
        $stillUnmatched = $r['still_unmatched'];
        $takenOver = $r['taken_over'];
        $superseded = $r['superseded'];
        // Zpracování přerušené při importu je tímhle dorovnané.
        StatementProcessingState::completeStatement($pdo, $statementId);

        $this->rematcher->recountStatements([$statementId]);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('bank.statement_rematch', $userId ?: null, 'bank_statement', $statementId, [
            'considered'       => count($txIds),
            'newly_matched'    => $newlyMatched,
            'newly_partial'    => $newlyPartial,
            'still_unmatched'  => $stillUnmatched,
            'taken_over'       => $takenOver,
            'superseded'       => $superseded,
        ], $ip, $request->getHeaderLine('User-Agent'));

        return Json::ok($response, [
            'considered'      => count($txIds),
            'newly_matched'   => $newlyMatched,
            'newly_partial'   => $newlyPartial,
            'still_unmatched' => $stillUnmatched,
            'taken_over'      => $takenOver,
            'superseded'      => $superseded,
        ]);
    }
}
