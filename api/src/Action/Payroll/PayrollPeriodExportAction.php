<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\Export\PayrollPeriodExportQueueService;
use MyInvoice\Service\Payroll\Export\PayrollPeriodExportService;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollPeriodExportAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollPeriodExportService $exports,
        private readonly PayrollPeriodExportQueueService $queue,
        private readonly PayrollModuleAccess $access,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
    ) {}

    /** @param array<string,string> $args */
    public function createMonthly(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        return $this->create($request, $response, function (
            int $supplierId,
            int $userId,
        ) use ($args): array {
            return $this->queue->enqueueMonthly(
                $supplierId,
                (string) ($args['period'] ?? ''),
                $userId,
            );
        });
    }

    /** @param array<string,string> $args */
    public function createAnnual(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        return $this->create($request, $response, function (
            int $supplierId,
            int $userId,
        ) use ($args): array {
            return $this->queue->enqueueAnnual(
                $supplierId,
                (int) ($args['year'] ?? 0),
                $userId,
            );
        });
    }

    /** @param array<string,string> $args */
    public function grant(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!$this->authorize(
            $request,
            $response,
            AccessLevel::READ,
            $error,
        )) {
            return $this->errorResponse($error);
        }
        $exportId = $this->positiveInteger($args['exportId'] ?? null);
        $userId = $this->userId($request);
        $body = $request->getParsedBody();
        $ttlSeconds = is_array($body)
            && !array_is_list($body)
            && array_key_exists('ttl_seconds', $body)
                ? $body['ttl_seconds']
                : 300;
        if ($exportId === null || $userId === null || !is_int($ttlSeconds)) {
            return Json::error(
                $response,
                'not_found',
                'Export mezd nebyl nalezen.',
                404,
            );
        }
        $supplierId = $this->currentSupplierId($request);
        try {
            $grant = $this->exports->issueDownloadGrant(
                $supplierId,
                $exportId,
                $userId,
                $ttlSeconds,
                /** @param array{grant_id:int,export_id:int,ttl_seconds:int} $issued */
                function (array $issued) use (
                    $request,
                    $supplierId,
                    $userId,
                ): void {
                    $this->activity->log(
                        'payroll.period_export_download_grant_issued',
                        $userId,
                        'payroll_period_export',
                        $this->requiredInteger($issued, 'export_id'),
                        [
                            'grant_id' => $issued['grant_id'],
                            'ttl_seconds' => $issued['ttl_seconds'],
                        ],
                        $this->ipMatcher->clientIpFromRequest(
                            $this->serverParams($request),
                        ),
                        $request->getHeaderLine('User-Agent'),
                        $supplierId,
                    );
                },
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        } catch (\DomainException) {
            return Json::error(
                $response,
                'not_found',
                'Export mezd nebyl nalezen.',
                404,
            );
        }

        return Json::ok($response, $grant, 201)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    /** @param array<string,string> $args */
    public function status(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!$this->authorize($request, $response, AccessLevel::READ, $error)) {
            return $this->errorResponse($error);
        }
        $jobId = $this->positiveInteger($args['jobId'] ?? null);
        if ($jobId === null) {
            return Json::error($response, 'not_found', 'Job exportu mezd nebyl nalezen.', 404);
        }
        $supplierId = $this->currentSupplierId($request);
        $job = $this->queue->detail($supplierId, $jobId);
        if ($job === null) {
            return Json::error($response, 'not_found', 'Job exportu mezd nebyl nalezen.', 404);
        }

        return Json::ok($response, $this->jobPayload($supplierId, $job))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    /**
     * POST /exports/jobs/{jobId}/run — ruční doběhnutí uvízlého jobu.
     *
     * Idempotentní: hotový job se jen vrátí (spawn by neměl co dělat) a druhý
     * souběžný worker skončí na zámku souboru. Cizí job se tváří jako
     * neexistující, aby se přes endpoint nedalo zjistit, co má jiná firma ve
     * frontě.
     *
     * @param array<string,string> $args
     */
    public function run(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!$this->authorize($request, $response, AccessLevel::WRITE, $error)) {
            return $this->errorResponse($error);
        }
        $jobId = $this->positiveInteger($args['jobId'] ?? null);
        if ($jobId === null) {
            return Json::error($response, 'not_found', 'Job exportu mezd nebyl nalezen.', 404);
        }
        $supplierId = $this->currentSupplierId($request);
        $job = $this->queue->detail($supplierId, $jobId);
        if ($job === null) {
            return Json::error($response, 'not_found', 'Job exportu mezd nebyl nalezen.', 404);
        }
        $failure = (string) $job['status'] !== 'completed' ? $this->spawnWorker($supplierId, $jobId) : null;

        return Json::ok($response, $this->jobPayload($supplierId, $job) + self::workerStartError($failure))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    /** @param array<string,string> $args */
    public function grantJob(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!$this->authorize($request, $response, AccessLevel::READ, $error)) {
            return $this->errorResponse($error);
        }
        $jobId = $this->positiveInteger($args['jobId'] ?? null);
        if ($jobId === null) {
            return Json::error($response, 'not_found', 'Job exportu mezd nebyl nalezen.', 404);
        }
        $supplierId = $this->currentSupplierId($request);
        $job = $this->queue->detail($supplierId, $jobId);
        if ($job === null) {
            return Json::error($response, 'not_found', 'Job exportu mezd nebyl nalezen.', 404);
        }
        if ((string) $job['status'] !== 'completed' || !is_int($job['export_id'])) {
            return Json::error(
                $response,
                'payroll_export_not_ready',
                'Export mezd ještě není dokončen.',
                409,
                ['job' => $this->jobPayload($supplierId, $job)],
            );
        }

        return $this->grant($request, $response, ['exportId' => (string) $job['export_id']]);
    }

    /** @param array<string,string> $args */
    public function download(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!$this->authorize(
            $request,
            $response,
            AccessLevel::READ,
            $error,
        )) {
            return $this->errorResponse($error);
        }
        $body = $request->getParsedBody();
        $token = is_array($body) && !array_is_list($body)
            ? ($body['token'] ?? null)
            : null;
        $userId = $this->userId($request);
        if (!is_string($token) || $userId === null) {
            return Json::error(
                $response,
                'validation_failed',
                'Stažení vyžaduje platný jednorázový odkaz.',
                422,
            );
        }
        $supplierId = $this->currentSupplierId($request);
        try {
            $file = $this->exports->consumeDownload(
                $supplierId,
                $userId,
                $token,
                /** @param array{export_id:int,file_sha256:string,size_bytes:int} $downloaded */
                function (array $downloaded) use (
                    $request,
                    $supplierId,
                    $userId,
                ): void {
                    $this->activity->log(
                        'payroll.period_export_downloaded',
                        $userId,
                        'payroll_period_export',
                        $this->requiredInteger($downloaded, 'export_id'),
                        [
                            'file_sha256' => $downloaded['file_sha256'],
                            'size_bytes' => $downloaded['size_bytes'],
                        ],
                        $this->ipMatcher->clientIpFromRequest(
                            $this->serverParams($request),
                        ),
                        $request->getHeaderLine('User-Agent'),
                        $supplierId,
                    );
                },
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        } catch (\DomainException) {
            return Json::error(
                $response,
                'download_grant_invalid',
                'Odkaz ke stažení není platný nebo již vypršel.',
                409,
            );
        }
        if ($response->getBody()->write($file['bytes'])
            !== $file['size_bytes']
        ) {
            return Json::error(
                $response,
                'download_failed',
                'Export mezd nelze stáhnout.',
                500,
            );
        }

        return $response
            ->withHeader('Content-Type', $file['mime_type'])
            ->withHeader(
                'Content-Disposition',
                'attachment; filename="'
                    . $file['suggested_filename']
                    . '"',
            )
            ->withHeader('Content-Length', (string) $file['size_bytes'])
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'none'; sandbox",
            );
    }

    /**
     * @param callable(int,int):array<string,mixed> $factory
     */
    private function create(
        Request $request,
        Response $response,
        callable $factory,
    ): Response {
        if (!$this->authorize(
            $request,
            $response,
            AccessLevel::WRITE,
            $error,
        )) {
            return $this->errorResponse($error);
        }
        $supplierId = $this->currentSupplierId($request);
        $userId = $this->userId($request);
        if ($userId === null) {
            return Json::sessionRequired($response, 'Chybí přihlášený uživatel.');
        }
        try {
            $job = $factory($supplierId, $userId);
        } catch (\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        } catch (\DomainException $exception) {
            return Json::error(
                $response,
                'payroll_export_not_ready',
                $exception->getMessage(),
                409,
            );
        } catch (\Throwable) {
            return Json::error(
                $response,
                'payroll_export_failed',
                'Export mezd se nepodařilo bezpečně sestavit.',
                409,
            );
        }
        // Archiv se skládá HNED, ne až příštím cron tickem — uživatel u toho
        // stojí a čeká. Cron zůstává schválně jako pojistka: když se spawn
        // nepovede (chybí PHP CLI, zamčený worker), job doběhne cronem. Není to
        // tedy duplicitní spuštění omylem, ale dvě cesty k jedné frontě, kterou
        // stejně serializuje zámek souboru ve workeru.
        $failure = $this->spawnWorker($supplierId, (int) $job['id']);
        $this->activity->log(
            'payroll.period_export_queued',
            $userId,
            'payroll_period_export_job',
            (int) $job['id'],
            [
                'scope' => $job['export_scope'],
                'period_start' => $job['period_start'],
                'period_end' => $job['period_end'],
            ],
            $this->ipMatcher->clientIpFromRequest(
                $this->serverParams($request),
            ),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, $this->jobPayload($supplierId, $job) + self::workerStartError($failure), 202)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    /**
     * Odpálí worker na pozadí (vzor ClosingPackageAction::spawnWorker).
     * Neúspěšný spawn není chyba požadavku: job zůstává ve frontě a doběhne
     * ho cron. Důvod se ale nezamlčí, vrací se v `worker_start_error`.
     */
    private function spawnWorker(int $supplierId, int $jobId): ?\MyInvoice\Service\BackgroundSpawnFailure
    {
        $rootDir = \MyInvoice\Bootstrap::rootDir();
        return \MyInvoice\Service\BackgroundProcess::start(
            $rootDir . '/api/bin/payroll-period-export-worker.php',
            ['--supplier-id=' . $supplierId, '--job-id=' . $jobId],
            \MyInvoice\Infrastructure\Config\RuntimePaths::log(
                'payroll-period-export-worker.log',
            ),
            $rootDir,
        );
    }

    /** @return array{worker_start_error?: array{code:string, message:string}} */
    private static function workerStartError(?\MyInvoice\Service\BackgroundSpawnFailure $failure): array
    {
        return $failure === null ? [] : ['worker_start_error' => $failure->toArray()];
    }

    /** @param array<string,mixed> $job
     *  @return array<string,mixed>
     */
    private function jobPayload(int $supplierId, array $job): array
    {
        return [
            'id' => (int) $job['id'],
            'scope' => (string) $job['export_scope'],
            'period_start' => (string) $job['period_start'],
            'period_end' => (string) $job['period_end'],
            'status' => (string) $job['status'],
            'attempt_count' => (int) $job['attempt_count'],
            'available_at' => (string) $job['available_at'],
            'export_id' => $job['export_id'],
            'last_error_code' => $job['last_error_code'],
            'last_error_message' => $job['last_error_message'],
            'created_at' => (string) $job['created_at'],
            'started_at' => $job['started_at'],
            'completed_at' => $job['completed_at'],
            'progress' => $this->queue->progress($supplierId, (int) $job['id']),
        ];
    }

    private function authorize(
        Request $request,
        Response $response,
        AccessLevel $level,
        ?Response &$error,
    ): bool {
        if (!RequestAuthorization::actsAsSession($request)) {
            $error = Json::sessionRequired($response);

            return false;
        }
        return $this->requirePermission(
            $request,
            $response,
            'payroll.documents',
            $level,
            $error,
        ) && $this->requirePayrollEnabled(
            $request,
            $response,
            $this->access,
            $error,
        );
    }

    private function errorResponse(?Response $error): Response
    {
        return $error ?? throw new \LogicException(
            'Chybí odpověď pro zamítnuté oprávnění.',
        );
    }

    private function positiveInteger(mixed $value): ?int
    {
        $result = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        return is_int($result) ? $result : null;
    }

    /** @param array<string,mixed> $row */
    private function requiredInteger(array $row, string $field): int
    {
        $value = $row[$field] ?? null;
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException(
                "Pole {$field} exportu mezd není celé číslo.",
            );
        }
        $result = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($result)) {
            throw new \UnexpectedValueException(
                "Pole {$field} exportu mezd není celé číslo.",
            );
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function serverParams(Request $request): array
    {
        $result = [];
        foreach ($request->getServerParams() as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
