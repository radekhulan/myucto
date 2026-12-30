<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\BackgroundProcess;
use MyInvoice\Service\BackgroundSpawnFailure;
use MyInvoice\Service\IpMatcher;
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
        /** Spuštění workeru; test ho nahradí, aby nespouštěl proces nad nepotvrzenou transakcí. */
        private readonly ?\Closure $spawn = null,
    ) {}

    public function start(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $userId = $this->userId($request);
        if ($userId === null) {
            return Json::error($response, 'forbidden', 'Balíček podkladů může spustit jen přihlášený uživatel.', 403);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $query = JournalDocumentPackageService::queryFrom($body);
        } catch (ReportException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $access = JournalDocumentPackageService::accessFromRequest($request, filter_var($body['include_accounting_document'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $includePayments = filter_var($body['include_payments'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $preparedBy = trim((string) ($user['name'] ?? '')) ?: null;

        $this->reap($supplierId);
        $existing = $this->jobs->activeForCreatorAnyCompany(JournalDocumentPackageService::SOURCE, $userId, $supplierId);
        if ($existing !== null) {
            return $this->alreadyRunning($response, $existing, $supplierId);
        }
        if ($this->tooMany($supplierId, $userId)) {
            return $this->tooManyResponse($response);
        }
        // Výběr, limity a prázdný výsledek se ohlásí hned (mimo zámek, aby souběžný požadavek
        // s neplatným výběrem dostal svou chybu, ne „už se připravuje“). Úloha je pak ověří
        // znovu nad aktuálními daty.
        try {
            $plan = $this->packages->prepare($supplierId, $userId, $query, $access, $preparedBy, withPayments: $includePayments);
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
                return $this->alreadyRunning($response, $existing, $supplierId);
            }
            if ($this->tooMany($supplierId, $userId)) {
                return $this->tooManyResponse($response);
            }
            $params = ['query' => $query, 'access' => $access, 'prepared_by' => $preparedBy, 'include_payments' => $includePayments];
            $jobId = $this->jobs->create($supplierId, JournalDocumentPackageService::SOURCE, $params, $userId);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
        if (($failure = $this->spawnWorker($jobId)) !== null) {
            return $failure->respond($response);
        }

        $this->logger->log('report.accounting_export', $userId, 'import_job', $jobId,
            ['report' => 'journal_document_package', 'format' => 'zip', 'documents' => count($plan['items'])],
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

    private function tooManyResponse(Response $response): Response
    {
        return Json::error($response, 'too_many_packages', sprintf(
            'Uchovávat můžete nejvýš %d balíčků. Smažte starší balíček, který už nepotřebujete.', JournalDocumentPackageService::MAX_KEPT), 409);
    }

    /** @param array<string,mixed> $existing */
    private function alreadyRunning(Response $response, array $existing, int $supplierId): Response
    {
        if ($existing['supplier_id'] !== $supplierId) {
            // Úloha z jiné firmy: odkaz na ni by v této firmě vedl na 404.
            return Json::error($response, 'already_running_other_company', $existing['cancel_requested']
                ? 'Balíček podkladů v jiné firmě se právě ruší. Zkuste to za chvíli znovu.'
                // Bez rady „zrušte ho tam“: do té firmy už uživatel nemusí mít přístup. Úloha tam dál
                // běží a zatěžuje server, proto blokuje, dokud nedoběhne nebo ji reaper neukončí.
                : 'Balíček podkladů se už připravuje v jiné firmě. Zkuste to znovu, až doběhne.', 409);
        }
        return Json::error($response, 'already_running', "Balíček podkladů už se připravuje (úloha #{$existing['id']}).", 409,
            ['existing_job_id' => $existing['id']]);
    }

    public function list(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $userId = $this->userId($request);
        $this->reap($supplierId);
        $own = $userId === null ? [] : $this->jobs->listForCreator($supplierId, JournalDocumentPackageService::SOURCE, $userId, JournalDocumentPackageService::MAX_KEPT);
        return Json::ok($response, array_map(fn (array $job): array => $this->view($job, $request), $own));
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
        if ($job === null || $job['source'] !== JournalDocumentPackageService::SOURCE || $job['created_by'] !== $userId) {
            return null;
        }
        return $job;
    }

    /**
     * Proč teď balíček nejde stáhnout (jedno místo pro stažení i pro stav úlohy, aby UI
     * hlásilo důvod v aplikaci místo otevření chybové odpovědi v nové kartě).
     *
     * @return array{code:string, message:string, status:int}|null
     */
    private function downloadProblem(array $job, Request $request): ?array
    {
        if (!in_array($job['status'], ['completed', 'completed_with_warnings'], true) || empty($job['result_path'])) {
            return ['code' => 'not_ready', 'message' => 'Balíček ještě není připravený ke stažení.', 'status' => 409];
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
    private function view(array $job, Request $request): array
    {
        $query = (array) (($job['params'] ?? [])['query'] ?? []);
        $finished = $job['finished_at'] ?? null;
        return [
            'id'               => $job['id'],
            'status'           => $job['status'],
            'total_items'      => $job['total_items'] ?? null,
            'processed'        => $job['processed'],
            'created_count'    => $job['created_count'],
            'failed_count'     => $job['failed_count'],
            'current_step'     => $job['current_step'] ?? null,
            'last_error'       => $job['last_error'] ?? null,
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
            'line_account_from' => $query['line_account_from'] ?? null,
            'line_account_to'   => $query['line_account_to'] ?? null,
            // Další filtry Deníku kromě období a rozsahu účtů (dimenze, účet, hledání…), aby se
            // balíčky se stejným obdobím daly v seznamu rozlišit.
            'other_filters'     => array_values(array_diff(array_keys($query),
                ['date_from', 'date_to', 'line_account_from', 'line_account_to'])),
            'download_error'    => in_array($job['status'], ['completed', 'completed_with_warnings'], true)
                ? ($this->downloadProblem($job, $request)['code'] ?? null) : null,
        ];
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
