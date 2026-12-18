<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\AccountDefinitionException;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceService;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceXlsx;
use MyInvoice\Service\Accounting\Activation\OpeningItemsXlsx;
use MyInvoice\Service\Accounting\Activation\OpeningXlsx;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class OpeningXlsxAction
{
    private const MAX_BYTES = 5_000_000;

    public function __construct(
        private readonly Connection $db,
        private readonly OpeningXlsx $xlsx,
        private readonly OpeningBalanceXlsx $balance,
        private readonly OpeningItemsXlsx $items,
        private readonly OpeningBalanceService $opening,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function balanceTemplate(Request $request, Response $response): Response
    {
        return $this->template($request, $response, 'balance');
    }

    public function issuedTemplate(Request $request, Response $response): Response
    {
        return $this->template($request, $response, 'issued');
    }

    public function purchaseTemplate(Request $request, Response $response): Response
    {
        return $this->template($request, $response, 'purchase');
    }

    public function balancePreview(Request $request, Response $response): Response
    {
        return $this->import($request, $response, 'balance');
    }

    public function createAnalytic(Request $request, Response $response): Response
    {
        if (!$this->allowed($request, 'balance') || !RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) $request->getParsedBody();
        $code = is_string($body['account_code'] ?? null) ? trim($body['account_code']) : '';
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if (!preg_match('/^\d{3}\.[0-9A-Za-z]{1,6}$/D', $code) || $name === '' || mb_strlen($name) > 190) {
            return Json::error($response, 'validation_failed', 'Zkontrolujte kód a název analytického účtu.', 422);
        }
        try {
            $startsOn = $this->balanceDate($supplierId);
            $parent = $this->accounts->findByCode($supplierId, substr($code, 0, 3), $startsOn);
            if ($parent === null || !$parent['is_synthetic'] || !$parent['is_active'] || $parent['account_type'] === 'closing') {
                return Json::error($response, 'validation_failed', 'Rodičovský účet nenalezen.', 422);
            }
            if ($this->accounts->codeExists($supplierId, $code)) {
                return Json::error($response, 'duplicate_account', 'Účet s tímto kódem už v osnově existuje.', 409);
            }
            $userId = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
            $id = $this->accounts->insert($supplierId, [
                'account_code' => $code, 'name' => $name, 'parent_id' => $parent['id'],
                'account_type' => $parent['account_type'], 'normal_side' => $parent['normal_side'],
                'is_synthetic' => false, 'is_active' => true,
            ], $startsOn, $userId);
            $this->logger->log(
                'accounting.account_created', $userId, 'chart_of_accounts', $id,
                ['account_code' => $code, 'parent_id' => $parent['id']],
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId,
            );
            return Json::ok($response, ['id' => $id], 201);
        } catch (PostingException|AccountDefinitionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            return Json::error($response, 'duplicate_account', 'Účet s tímto kódem už v osnově existuje.', 409);
        }
    }

    public function issuedImport(Request $request, Response $response): Response
    {
        return $this->import($request, $response, 'issued');
    }

    public function purchaseImport(Request $request, Response $response): Response
    {
        return $this->import($request, $response, 'purchase');
    }

    private function template(Request $request, Response $response, string $kind): Response
    {
        if (!$this->allowed($request, $kind)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'opening-xlsx-');
        if ($tmp === false) {
            throw new \RuntimeException('Dočasný soubor šablony nelze vytvořit.');
        }
        try {
            $this->xlsx->writeTemplate($kind, $tmp);
            $content = file_get_contents($tmp);
            if ($content === false) {
                throw new \RuntimeException('Šablonu se nepodařilo načíst.');
            }
            $response->getBody()->write($content);
            return $response
                ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->withHeader('Content-Disposition', 'attachment; filename="pocatecni-stavy-' . $kind . '.xlsx"');
        } finally {
            unlink($tmp);
        }
    }

    private function import(Request $request, Response $response, string $kind): Response
    {
        if (!$this->allowed($request, $kind)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK || $file->getSize() > self::MAX_BYTES
            || strtolower(pathinfo($file->getClientFilename() ?? '', PATHINFO_EXTENSION)) !== 'xlsx') {
            return Json::error($response, 'opening_xlsx_file', 'Nahrajte soubor XLSX do velikosti 5 MB.', 422);
        }
        try {
            $content = $file->getStream()->read(self::MAX_BYTES + 1);
            if (strlen($content) > self::MAX_BYTES) {
                return Json::error($response, 'opening_xlsx_file', 'Nahrajte soubor XLSX do velikosti 5 MB.', 422);
            }
            if ($kind === 'balance') {
                return Json::ok($response, $this->balance->preview($supplierId, $this->balanceDate($supplierId), $content));
            }
            $body = (array) $request->getParsedBody();
            $canCreate = RequestAuthorization::allows($request, 'clients.create', AccessLevel::WRITE);
            $canUpdate = RequestAuthorization::allows($request, 'clients', AccessLevel::WRITE);
            if (($body['mode'] ?? 'preview') === 'preview') {
                return Json::ok($response, $this->items->preview($supplierId, $kind, $content, $canCreate, $canUpdate));
            }
            if (($body['mode'] ?? null) !== 'apply' || !is_string($body['preview_hash'] ?? null)) {
                return Json::error($response, 'opening_xlsx_preview_changed', 'Spusťte kontrolu nanečisto a potvrďte její výsledek.', 422);
            }
            $userId = (int) (($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0));
            if ($userId <= 0) {
                return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
            }
            $report = $this->items->apply(
                $supplierId, $kind, $content, $body['preview_hash'], $userId, $canCreate, $canUpdate,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'),
            );
            return Json::ok($response, $report, 201);
        } catch (PostingException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
    }

    private function balanceDate(int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare("SELECT accounting_starts_on FROM supplier WHERE id = ?");
        $stmt->execute([$supplierId]);
        $date = $stmt->fetchColumn();
        if (!is_string($date)) {
            throw new PostingException('activation_wrong_state', 'Nejdřív zvolte datum zahájení.', 409);
        }
        $blocker = $this->opening->postBlocker($supplierId, $date);
        if ($blocker !== null) {
            throw new PostingException($blocker['code'], $blocker['message'], $blocker['status']);
        }
        return $date;
    }

    private function allowed(Request $request, string $kind): bool
    {
        if (SupplierGuard::currentId($request) <= 0 || !RequestAuthorization::actsAsSession($request)) {
            return false;
        }
        if ($kind === 'balance') {
            return RequestAuthorization::allows($request, 'accounting.periods.manage', AccessLevel::WRITE);
        }
        $issued = $kind === 'issued';
        return RequestAuthorization::canMarkOpeningBalanceDocument($request, $issued ? 'invoice' : 'purchase_invoice')
            && RequestAuthorization::allows($request, 'utilities.import', AccessLevel::WRITE)
            && RequestAuthorization::allows($request, $issued ? 'invoices.create' : 'purchase_invoices.create', AccessLevel::WRITE)
            && RequestAuthorization::allows($request, $issued ? 'invoices.issue' : 'purchase_invoices.transition', AccessLevel::WRITE)
            && (!$issued || RequestAuthorization::allows($request, 'invoices.mark_paid', AccessLevel::WRITE));
    }
}
