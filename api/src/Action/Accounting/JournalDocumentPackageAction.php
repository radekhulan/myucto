<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\BackgroundProcess;
use MyInvoice\Service\BackgroundSpawnFailure;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentPackageSource;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

/**
 * Balíček podkladů k vyúčtování z filtru Deníku (#356) — ZIP se soupiskou, originály
 * a kontrolním seznamem, skládaný na pozadí ({@see JournalDocumentPackageService}).
 *
 *   POST   /api/accounting/reports/journal/document-package/start            → spustí úlohu (parametry jako soupiska)
 *   GET    /api/accounting/reports/journal/document-package/jobs             → vlastní balíčky v aktuální firmě
 *   GET    /api/accounting/reports/journal/document-package/jobs/{id}        → stav úlohy (polling)
 *   GET    /api/accounting/reports/journal/document-package/jobs/{id}/download → stáhne hotový ZIP
 *   POST   /api/accounting/reports/journal/document-package/jobs/{id}/cancel → zruší úlohu
 *   DELETE /api/accounting/reports/journal/document-package/jobs/{id}        → smaže úlohu i ZIP
 *
 * Balíček ze zdroje financování v Grantech spouští vlastní interní cesty (hlídají rámec 504), dál je to
 * stejná úloha na společných cestách. Tyto úlohy vidí jen přihlášená relace, API token nikdy, ani s plným
 * zápisem: společné cesty patří do veřejného API a název zdroje ani jeho podklady do něj nepatří.
 *
 *   POST   /api/accounting/periods/{id}/funding-work/sources/{sid}/document-package/start → průběžný zdroj
 *   POST   /api/accounting/nonprofit-funding/document-package/start                      → potvrzený zdroj (`source_key`)
 *
 * Právo: čtení účetnictví jako soupiska. Úlohu vidí, stahuje a ruší jen její tvůrce ve
 * firmě, kde vznikla; jiná firma ani jiný uživatel ji nenajdou (404). Stažení ověří, že
 * uživatel má pořád přístupy, se kterými balíček vznikl.
 */
final class JournalDocumentPackageAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly ImportJobRepository $jobs,
        private readonly JournalDocumentPackageService $packages,
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly FundingDocumentPackageSource $fundingSource,
        /** Spuštění workeru; test ho nahradí, aby nespouštěl proces nad nepotvrzenou transakcí. */
        private readonly ?\Closure $spawn = null,
    ) {}

    public function start(Request $request, Response $response): Response
    {
        return $this->launch($request, $response, null);
    }

    public function startFundingWork(Request $request, Response $response, array $args): Response
    {
        return $this->startFunding($request, $response, ['basis' => FundingDocumentPackageSource::WORK,
            'period_id' => (int) $args['id'], 'source_id' => (int) $args['sid']]);
    }

    public function startFundingConfirmed(Request $request, Response $response): Response
    {
        $key = ((array) ($request->getParsedBody() ?? []))['source_key'] ?? null;
        if (!is_string($key) || $key === '') {
            return Json::error($response, 'validation_failed', 'Chybí identifikátor zdroje.', 422);
        }
        return $this->startFunding($request, $response, ['basis' => FundingDocumentPackageSource::CONFIRMED, 'source_key' => $key]);
    }

    /** @param array<string,int|string> $funding */
    private function startFunding(Request $request, Response $response, array $funding): Response
    {
        if (!$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)) return $error;
        if (!RequestAuthorization::isSessionAuth($request)) {
            return Json::error($response, 'forbidden', 'Balíček podkladů může spustit jen přihlášený uživatel.', 403);
        }
        return $this->launch($request, $response, $funding);
    }

    /** @param array<string,int|string>|null $funding zdroj financování, null = filtr Deníku z těla požadavku */
    private function launch(Request $request, Response $response, ?array $funding): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $userId = $this->userId($request);
        if ($userId === null) {
            return Json::error($response, 'forbidden', 'Balíček podkladů může spustit jen přihlášený uživatel.', 403);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $query = $funding === null ? JournalDocumentPackageService::queryFrom($body) : [];
        } catch (ReportException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $access = JournalDocumentPackageService::accessFromRequest($request, filter_var($body['include_accounting_document'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $includePayments = filter_var($body['include_payments'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $mergedPdf = filter_var($body['merged_pdf'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $preparedBy = trim((string) ($user['name'] ?? '')) ?: null;

        $this->reap($supplierId);
        $existing = $this->jobs->activeForCreatorAnyCompany(JournalDocumentPackageService::SOURCE, $userId, $supplierId);
        if ($existing !== null) {
            return $this->alreadyRunning($request, $response, $existing, $supplierId, $funding !== null);
        }
        if ($this->tooMany($supplierId, $userId)) {
            return $this->tooManyResponse($request, $response, $supplierId, $userId);
        }
        // Výběr, limity a prázdný výsledek se ohlásí hned (mimo zámek, aby souběžný požadavek
        // s neplatným výběrem dostal svou chybu, ne „už se připravuje“). Úloha je pak ověří
        // znovu nad aktuálními daty.
        try {
            $plan = $this->packages->prepare($supplierId, $userId, $query, $access, $preparedBy, withPayments: $includePayments, funding: $funding);
        } catch (ReportException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        // Kontrola „už běží“ a založení úlohy pod zámkem uživatele: dvojklik, druhý panel ani
        // přepnutí do jiné firmy nezaloží dvě souběžné úlohy (každá skládá až MAX_DOCUMENTS PDF
        // a MAX_BYTES ZIPu, souběh napříč firmami by vyčerpal CPU serveru).
        $pdo = $this->db->pdo();
        // Zámky MariaDB jsou serverové: jméno nese i databázi instance (sdílený server).
        $lock = NamedLockName::for($this->db, 'journal_document_package', (string) $userId);
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lockStmt->execute([$lock]);
        if ((int) $lockStmt->fetchColumn() !== 1) {
            // Zámek drží souběžný start téhož uživatele, v této nebo jiné firmě; kterou, nevíme.
            return Json::error($response, 'already_running',
                'Balíček podkladů už se připravuje v této nebo jiné firmě. Zkuste to za chvíli znovu.', 409);
        }
        try {
            $existing = $this->jobs->activeForCreatorAnyCompany(JournalDocumentPackageService::SOURCE, $userId, $supplierId);
            if ($existing !== null) {
                return $this->alreadyRunning($request, $response, $existing, $supplierId, $funding !== null);
            }
            if ($this->tooMany($supplierId, $userId)) {
                return $this->tooManyResponse($request, $response, $supplierId, $userId);
            }
            $params = ['query' => $query, 'access' => $access, 'prepared_by' => $preparedBy, 'include_payments' => $includePayments,
                'merged_pdf' => $mergedPdf];
            if ($funding !== null) {
                // Název a období jen popisují úlohu v seznamu; doklady si úloha načte znovu podle zdroje.
                $params['funding'] = $funding + array_intersect_key($plan['list']['funding'], ['title' => 0, 'period_from' => 0, 'period_to' => 0]);
            }
            $jobId = $this->jobs->create($supplierId, JournalDocumentPackageService::SOURCE, $params, $userId);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
        if (($failure = $this->spawnWorker($jobId)) !== null) {
            return $failure->respond($response);
        }

        $this->logger->log('report.accounting_export', $userId, 'import_job', $jobId,
            ['report' => $funding === null ? 'journal_document_package' : 'nonprofit_funding_document_package']
                + ($funding ?? []) + ['format' => 'zip', 'documents' => count($plan['items'])],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $supplierId);

        return Json::ok($response, ['job_id' => $jobId, 'status' => 'queued', 'documents' => count($plan['items'])], 201);
    }

    /** Neaktivní úlohu (spadlý worker) ukončí i při načtení seznamu a stavu, ne až při dalším startu. */
    private function reap(int $supplierId): void
    {
        $this->jobs->reapStale($supplierId, JournalDocumentPackageService::SOURCE, ImportJobRepository::STALE_MINUTES,
            JournalDocumentPackageService::STALE_MESSAGE);
    }

    private function tooMany(int $supplierId, int $userId): bool
    {
        return $this->jobs->countForCreator($supplierId, JournalDocumentPackageService::SOURCE, $userId) >= JournalDocumentPackageService::MAX_KEPT;
    }

    private function tooManyResponse(Request $request, Response $response, int $supplierId, int $userId): Response
    {
        $kept = $this->jobs->listForCreator($supplierId, JournalDocumentPackageService::SOURCE, $userId, JournalDocumentPackageService::MAX_KEPT);
        if (array_filter($kept, static fn (array $job): bool => !self::visible($job, $request)) !== []) {
            return Json::error($response, 'too_many_packages', sprintf(
                'Uchovávat můžete nejvýš %d balíčků a část z nich je vidět jen v aplikaci. Starší balíček smažte tam.', JournalDocumentPackageService::MAX_KEPT), 409);
        }
        return Json::error($response, 'too_many_packages', sprintf(
            'Uchovávat můžete nejvýš %d balíčků. Smažte starší balíček, který už nepotřebujete.', JournalDocumentPackageService::MAX_KEPT), 409);
    }

    /** @param array<string,mixed> $existing */
    private function alreadyRunning(Request $request, Response $response, array $existing, int $supplierId, bool $fromFunding): Response
    {
        if ($existing['supplier_id'] !== $supplierId) {
            // Úloha z jiné firmy: odkaz na ni by v této firmě vedl na 404.
            return Json::error($response, 'already_running_other_company', $existing['cancel_requested']
                ? 'Balíček podkladů v jiné firmě se právě ruší. Zkuste to za chvíli znovu.'
                // Bez rady „zrušte ho tam“: do té firmy už uživatel nemusí mít přístup. Úloha tam dál
                // běží a zatěžuje server, proto blokuje, dokud nedoběhne nebo ji reaper neukončí.
                : 'Balíček podkladů se už připravuje v jiné firmě. Zkuste to znovu, až doběhne.', 409);
        }
        if (!self::visible($existing, $request)) {
            // Číslo úlohy, kterou token nevidí, by vedlo na 404.
            return Json::error($response, 'already_running', 'Balíček podkladů se už připravuje v aplikaci. Zkuste to znovu, až doběhne.', 409);
        }
        return Json::error($response, 'already_running', $fromFunding ? 'Balíček podkladů už se připravuje. Jeho průběh ukazuje seznam balíčků.'
            : "Balíček podkladů už se připravuje (úloha #{$existing['id']}).", 409,
            ['existing_job_id' => $existing['id']]);
    }

    public function list(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $userId = $this->userId($request);
        $this->reap($supplierId);
        $own = $userId === null ? [] : $this->jobs->listForCreator($supplierId, JournalDocumentPackageService::SOURCE, $userId, JournalDocumentPackageService::MAX_KEPT);
        $own = array_values(array_filter($own, static fn (array $job): bool => self::visible($job, $request)));
        // Rámec firmy je pro celý seznam stejný, ověří se jednou.
        $available = array_filter($own, static fn (array $job): bool => self::funding($job) !== null) === [] ? null : $this->fundingSource->availableFor($supplierId);
        return Json::ok($response, array_map(fn (array $job): array => $this->view($job, $request, $available), $own));
    }

    public function status(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $this->reap($supplierId);
        $job = $this->ownJob($request, $supplierId, $args);
        return $job === null
            ? Json::error($response, 'not_found', 'Balíček podkladů nenalezen.', 404)
            : Json::ok($response, $this->view($job, $request));
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $job = $this->ownJob($request, $supplierId, $args);
        if ($job === null) {
            return Json::error($response, 'not_found', 'Balíček podkladů nenalezen.', 404);
        }
        $problem = $this->downloadProblem($job, $request);
        if ($problem !== null) {
            return Json::error($response, $problem['code'], $problem['message'], $problem['status']);
        }
        $abs = (string) $this->packages->resultFile((string) $job['result_path']);
        $fp = fopen($abs, 'rb');
        if ($fp === false) {
            return Json::error($response, 'file_unavailable', 'Soubor balíčku už není k dispozici.', 410);
        }
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($job['result_name'] ?: 'podklady.zip')) ?: 'podklady.zip';

        $this->logger->log('report.document_package_downloaded', $this->userId($request), 'import_job', (int) $job['id'], [],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $supplierId);

        return $response
            ->withBody(new Stream($fp))
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Content-Length', (string) filesize($abs))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $job = $this->ownJob($request, $supplierId, $args);
        if ($job === null) {
            return Json::error($response, 'not_found', 'Balíček podkladů nenalezen.', 404);
        }
        return Json::ok($response, ['ok' => $this->jobs->requestCancel((int) $job['id'], $supplierId), 'cancel_requested' => true]);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $job = $this->ownJob($request, $supplierId, $args);
        if ($job === null) {
            return Json::error($response, 'not_found', 'Balíček podkladů nenalezen.', 404);
        }
        if (in_array($job['status'], ['queued', 'running'], true)) {
            return Json::error($response, 'still_running', 'Balíček se ještě připravuje. Nejdřív ho zrušte.', 409);
        }
        $abs = $this->packages->resultFile((string) ($job['result_path'] ?? ''));
        // Úloha zmizí jen se souborem: jinak by ZIP s doklady zůstal na disku bez úklidu
        // (Windows nesmaže soubor, který se právě stahuje).
        if ($abs !== null && !@unlink($abs) && is_file($abs)) {
            return Json::error($response, 'file_locked', 'Soubor balíčku se teď nedá smazat, nejspíš se právě stahuje. Zkuste to za chvíli.', 409);
        }
        $this->jobs->delete((int) $job['id'], $supplierId);
        return Json::ok($response, ['ok' => true, 'deleted' => true]);
    }

    /** @return array<string,mixed>|null úloha balíčku tohoto uživatele v aktuální firmě */
    private function ownJob(Request $request, int $supplierId, array $args): ?array
    {
        $id = (int) ($args['id'] ?? 0);
        $userId = $this->userId($request);
        if ($id <= 0 || $userId === null) {
            return null;
        }
        $job = $this->jobs->find($id, $supplierId);
        if ($job === null || $job['source'] !== JournalDocumentPackageService::SOURCE || $job['created_by'] !== $userId || !self::visible($job, $request)) {
            return null;
        }
        return $job;
    }

    /**
     * Zdroj financování, ze kterého úloha vznikla; null = filtr Deníku (i starší úlohy bez údaje).
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>|null
     */
    private static function funding(array $job): ?array
    {
        $funding = ($job['params'] ?? [])['funding'] ?? null;
        return is_array($funding) ? $funding : null;
    }

    /** Balíček ze zdroje vidí jen přihlášená relace, stejně jako celou evidenci Grantů. */
    private static function visible(array $job, Request $request): bool
    {
        return self::funding($job) === null || RequestAuthorization::isSessionAuth($request);
    }

    /**
     * Proč teď balíček nejde stáhnout (jedno místo pro stažení i pro stav úlohy, aby UI
     * hlásilo důvod v aplikaci místo otevření chybové odpovědi v nové kartě).
     *
     * @return array{code:string, message:string, status:int}|null
     */
    private function downloadProblem(array $job, Request $request, ?bool $fundingAvailable = null): ?array
    {
        if (!in_array($job['status'], ['completed', 'completed_with_warnings'], true) || empty($job['result_path'])) {
            return ['code' => 'not_ready', 'message' => 'Balíček ještě není připravený ke stažení.', 'status' => 409];
        }
        if (self::funding($job) !== null && !($fundingAvailable ?? $this->fundingSource->availableFor((int) $job['supplier_id']))) {
            return ['code' => 'framework_changed', 'status' => 403,
                'message' => 'Agenda je jen pro nevýdělečné organizace a firmy účtující podle vyhlášky 504/2002 Sb.'];
        }
        $stored = (array) (($job['params'] ?? [])['access'] ?? []);
        $current = JournalDocumentPackageService::accessFromRequest($request, ($stored['accounting_document'] ?? []) !== []);
        if (!JournalDocumentPackageService::accessStillGranted($stored, $current)) {
            // API token nikdy nenese viditelnost správce ani mzdové evidence: balíček připravený
            // s ní by tokenu ukázal dokumenty, které sám číst nesmí. Oprávnění se nezměnila.
            if (!RequestAuthorization::actsAsSession($request)
                && JournalDocumentPackageService::accessStillGranted(['viewer' => []] + $stored, $current)) {
                return ['code' => 'token_viewer_limited', 'status' => 403,
                    'message' => 'Balíček je připravený s viditelností dokumentů (správce nebo mzdová evidence), kterou API token nemá. Stáhněte ho v aplikaci.'];
            }
            return ['code' => 'access_changed', 'status' => 403,
                'message' => 'Od vytvoření balíčku se změnila vaše oprávnění k podkladům. Vytvořte balíček znovu.'];
        }
        if ($this->packages->resultFile((string) $job['result_path']) === null) {
            return ['code' => 'file_unavailable', 'message' => 'Soubor balíčku už není k dispozici.', 'status' => 410];
        }
        return null;
    }

    /**
     * Stav úlohy pro klienta: bez cesty k souboru a bez uložených přístupů.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private function view(array $job, Request $request, ?bool $fundingAvailable = null): array
    {
        $query = (array) (($job['params'] ?? [])['query'] ?? []);
        $finished = $job['finished_at'] ?? null;
        $funding = self::funding($job);
        $view = [
            'id'               => $job['id'],
            'status'           => $job['status'],
            'total_items'      => $job['total_items'] ?? null,
            'processed'        => $job['processed'],
            'created_count'    => $job['created_count'],
            'failed_count'     => $job['failed_count'],
            'current_step'     => $job['current_step'] ?? null,
            // Hlášky zdroje mají překlad; hlášky balíčku z Deníku zůstávají, jak je úloha uložila.
            'last_error'       => $funding !== null && isset($job['last_error'])
                ? ErrorCatalog::lookup((string) $job['last_error'], Locale::current()) : ($job['last_error'] ?? null),
            'cancel_requested' => $job['cancel_requested'],
            'result_name'      => $job['result_name'] ?? null,
            'result_size'      => $job['result_size'] ?? null,
            'created_at'       => $job['created_at'],
            'finished_at'      => $finished,
            'expires_at'       => $finished !== null && !empty($job['result_path'])
                ? (new \DateTimeImmutable((string) $finished))->modify('+' . JournalDocumentPackageService::RETENTION_DAYS . ' days')->format('Y-m-d H:i:s')
                : null,
            'date_from'        => $query['date_from'] ?? null,
            'date_to'          => $query['date_to'] ?? null,
            'include_accounting_document' => ((($job['params'] ?? [])['access'] ?? [])['accounting_document'] ?? []) !== [],
            'include_payments'  => (bool) (($job['params'] ?? [])['include_payments'] ?? false),
            'merged_pdf'        => (bool) (($job['params'] ?? [])['merged_pdf'] ?? false),
            'merging_pdf'       => $job['status'] === 'running' && ($job['current_step'] ?? null) === JournalDocumentPackageService::STEP_MERGED_PDF,
            'merged_pdf_error'  => is_string($job['report']['merged_pdf_error'] ?? null)
                ? ErrorCatalog::lookup($job['report']['merged_pdf_error'], Locale::current()) : null,
            'line_account_from' => $query['line_account_from'] ?? null,
            'line_account_to'   => $query['line_account_to'] ?? null,
            // Další filtry Deníku kromě období a rozsahu účtů (dimenze, účet, hledání…), aby se
            // balíčky se stejným obdobím daly v seznamu rozlišit.
            'other_filters'     => array_values(array_diff(array_keys($query),
                ['date_from', 'date_to', 'line_account_from', 'line_account_to'])),
            'download_error'    => in_array($job['status'], ['completed', 'completed_with_warnings'], true)
                ? ($this->downloadProblem($job, $request, $fundingAvailable)['code'] ?? null) : null,
        ];
        // Token balíčky ze zdroje nevidí, údaj proto v jeho odpovědi (veřejné API) není vůbec.
        if (RequestAuthorization::isSessionAuth($request)) {
            $view['funding'] = $funding === null ? null
                : array_intersect_key($funding, ['basis' => 0, 'title' => 0, 'period_from' => 0, 'period_to' => 0]);
        }
        return $view;
    }

    private function spawnWorker(int $jobId): ?BackgroundSpawnFailure
    {
        if ($this->spawn !== null) {
            ($this->spawn)($jobId);
            return null;
        }
        return BackgroundProcess::startImportWorker($this->jobs, $jobId);
    }
}
