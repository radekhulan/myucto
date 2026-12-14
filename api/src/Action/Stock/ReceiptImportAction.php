<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\Import\CatalogImportSourceStore;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportException;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportProfileStore;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportRights;
use MyInvoice\Service\Stock\ReceiptImport\ReceiptImportService;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Příjem dodávky ze souboru (REST pod /api/stock/receipt-import):
 *
 *   POST   /sources                 — nahrání CSV/XLSX (jen webová relace)
 *   GET    /sources/{id}/sample     — hlavička, ukázka řádků, návrh mapování, výchozí profil dodavatele
 *   GET    /profiles, POST /profiles, PUT/DELETE /profiles/{id} — profily mapování
 *   POST   /preview                 — náhled bez zápisu (soubor + mapování, nebo řádky JSON)
 *   POST   /confirm                 — potvrzení náhledu tokenem: karty + koncept příjemky
 *
 * Vše vyžaduje `stock.documents.write`; zakládání karet `stock.items.write`, zakládání
 * výrobců a hodnot parametrů `eshop.write` (rozhoduje RequestAuthorization).
 */
final class ReceiptImportAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(
        private readonly Connection $db,
        private readonly CatalogImportSourceStore $sources,
        private readonly ReceiptImportService $imports,
        private readonly ReceiptImportProfileStore $profiles,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function upload(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response);
        }
        return $this->run($request, $response, function (int $supplierId) use ($request): array {
            $file = $request->getUploadedFiles()['file'] ?? null;
            if (!$file instanceof UploadedFileInterface) {
                throw new ReceiptImportException('file_required', 'Vyberte soubor CSV nebo XLSX.');
            }
            return $this->sources->upload($supplierId, $file, $this->userId($request));
        }, 201);
    }

    public function sample(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $supplierId) use ($request, $args): array {
            $query = $request->getQueryParams();
            $reader = array_intersect_key($query, array_flip(['encoding', 'delimiter', 'sheet']));
            if (isset($reader['sheet'])) {
                if (!is_string($reader['sheet']) || preg_match('/^\d{1,4}$/D', $reader['sheet']) !== 1) {
                    throw new ReceiptImportException('reader_invalid', 'Číslo listu je neplatné.');
                }
                $reader['sheet'] = (int) $reader['sheet'];
            }
            $vendorId = $query['vendor_id'] ?? null;
            $vendorId = is_string($vendorId) && preg_match('/^[1-9]\d{0,18}$/D', $vendorId) === 1 ? (int) $vendorId : null;
            return $this->imports->sample($supplierId, (int) $args['id'], $reader, $vendorId);
        });
    }

    public function listProfiles(Request $request, Response $response): Response
    {
        return $this->run($request, $response, fn (int $supplierId): array => ['items' => $this->profiles->list($supplierId)]);
    }

    public function createProfile(Request $request, Response $response): Response
    {
        return $this->run($request, $response, fn (int $supplierId): array => $this->saveProfile($supplierId, null, $request), 201);
    }

    public function updateProfile(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, fn (int $supplierId): array => $this->saveProfile($supplierId, (int) $args['id'], $request));
    }

    public function deleteProfile(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $supplierId) use ($args): array {
            $this->profiles->delete($supplierId, (int) $args['id']);
            return ['deleted' => true];
        });
    }

    public function preview(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $supplierId) use ($request): array {
            $body = $request->getParsedBody();
            if (!is_array($body)) {
                throw new ReceiptImportException('request_invalid', 'Tělo požadavku musí být objekt JSON.');
            }
            return $this->imports->preview($supplierId, $body, $this->rights($request), $this->userId($request));
        });
    }

    public function confirm(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $supplierId) use ($request): array {
            $body = $request->getParsedBody();
            $token = is_array($body) ? ($body['token'] ?? null) : null;
            if (!is_string($token)) {
                throw new ReceiptImportException('preview_not_found', 'Chybí token náhledu.', 422);
            }
            $result = $this->imports->confirm($supplierId, $token, $this->rights($request), $this->userId($request));
            if (!$result['already_applied'] && $result['document'] !== null) {
                $this->log($request, $supplierId, (int) $result['document']['id'], [
                    'lines' => $result['line_count'],
                    'created_items' => array_column($result['created_items'], 'id'),
                    'created_manufacturers' => array_column($result['created_manufacturers'], 'id'),
                    'created_masters' => array_column($result['created_masters'], 'id'),
                    'appended' => $result['appended'],
                ]);
            }
            return $result;
        }, 200);
    }

    /** @return array<string,mixed> */
    private function saveProfile(int $supplierId, ?int $id, Request $request): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !is_string($body['name'] ?? null) || !is_array($body['config'] ?? null)
            || (isset($body['vendor_id']) && !is_int($body['vendor_id']))
            || (isset($body['version']) && !is_int($body['version']))
            || (isset($body['is_vendor_default']) && !is_bool($body['is_vendor_default']))) {
            throw new ReceiptImportException('profile_invalid', 'Profil musí mít název a konfiguraci.');
        }
        return $this->profiles->save(
            $supplierId,
            $id,
            $body['version'] ?? null,
            $body['name'],
            $body['vendor_id'] ?? null,
            (bool) ($body['is_vendor_default'] ?? false),
            $body['config'],
        );
    }

    private function rights(Request $request): ReceiptImportRights
    {
        return new ReceiptImportRights(
            RequestAuthorization::canWriteCardsByReceiptImport($request),
            RequestAuthorization::canWriteCodebooksByReceiptImport($request),
        );
    }

    /** @param array<string,mixed> $payload */
    private function log(Request $request, int $supplierId, int $documentId, array $payload): void
    {
        $this->logger->log(
            'stock.receipt_import_confirmed',
            $this->userId($request),
            'stock_document',
            $documentId,
            $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );
    }

    private function run(Request $request, Response $response, callable $handler, int $status = 200): Response
    {
        if (!$this->requirePermission($request, $response, 'stock.documents.write', AccessLevel::WRITE, $error)) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $error)) {
            return $error;
        }
        try {
            return Json::ok($response, $handler($supplierId), $status);
        } catch (ReceiptImportException $e) {
            return Json::error($response, 'stock.receipt_import.' . $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        } catch (StockException $e) {
            return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, ['items' => $e->details]);
        } catch (EshopException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\PDOException $e) {
            // Souběh dvou požadavků (stejný kód karty nebo název profilu, zámek, deadlock) není
            // chyba aplikace. Transakce je v tu chvíli vrácená, uživatel akci jen zopakuje.
            if (!self::concurrencyFailure($e)) {
                throw $e;
            }
            return Json::error($response, 'stock.receipt_import.concurrent_request', 'Stejná data právě upravuje jiný požadavek. Zkuste akci za chvíli znovu.', 409);
        }
    }

    /** Souběh: duplicitní klíč (1062), vypršení zámku (1205), deadlock (1213), odvolaný snapshot (1020). */
    private static function concurrencyFailure(\Throwable $failure): bool
    {
        if (TransactionFailure::lockConflict($failure)) {
            return true;
        }
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && (int) ($cause->errorInfo[1] ?? 0) === 1062) {
                return true;
            }
        }
        return false;
    }
}
