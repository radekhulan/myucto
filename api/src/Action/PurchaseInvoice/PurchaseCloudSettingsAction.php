<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\OAuth\OAuthException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxRemoteException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseCloudSettingsAction
{
    public function __construct(private readonly CloudInboxSettingsService $settings) {}

    public function get(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, fn (int $supplier) => ($request->getQueryParams()['all'] ?? null) === '1'
            ? $this->settings->getAll($supplier) : $this->settings->get($supplier));
    }

    public function save(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, fn (int $supplier, array $body) => $this->settings->save($supplier, $body));
    }

    public function delete(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, fn (int $supplier, array $body) =>
            $this->settings->delete($supplier, self::revision($body)));
    }

    public function verify(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, fn (int $supplier, array $body) =>
            $this->settings->verify($supplier, self::revision($body)));
    }

    public function setEnabled(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, function (int $supplier, array $body): array {
            if (!is_bool($body['enabled'] ?? null)) throw new \InvalidArgumentException();

            return $this->settings->setEnabled($supplier, self::revision($body), $body['enabled']);
        });
    }

    public function startPersonal(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, fn (int $supplier, array $body, int $user) =>
            $this->settings->startPersonal($supplier, $user, self::revision($body)));
    }

    public function pollPersonal(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, function (int $supplier, array $body, int $user): array {
            $session = $body['session'] ?? null;
            if (!is_string($session) || !preg_match('/^[a-f0-9]{64}$/D', $session)) throw new \InvalidArgumentException();

            return $this->settings->pollPersonal($supplier, $user, self::revision($body), $session);
        });
    }

    private static function revision(array $body): string
    {
        $revision = $body['revision'] ?? null;
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{32}$/D', $revision)) throw new \InvalidArgumentException();

        return $revision;
    }

    private function respond(Request $request, Response $response, callable $operation): Response
    {
        $supplier = SupplierGuard::currentId($request);
        $user = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER)['id'] ?? 0);
        if ($supplier < 1 || $user < 1 || !RequestAuthorization::isSessionAuth($request)
            || !RequestAuthorization::isCompanyAdmin($request)
            || !RequestAuthorization::allows($request, 'settings.company.write', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'documents.inbox', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'K nastavení sdíleného disku nemáte přístup.', 403);
        }

        try {
            $body = $request->getParsedBody();

            return Json::ok($response, $operation($supplier, is_array($body) ? $body : [], $user));
        } catch (CloudInboxRemoteException | OAuthException $error) {
            $status = in_array($error->errorCode, ['settings_changed', OAuthException::CONNECTION_BUSY], true) ? 409 : 422;

            return Json::error($response, $error->errorCode, 'Nastavení nebo připojení ke sdílenému disku se nepodařilo ověřit.', $status);
        } catch (\InvalidArgumentException | \DateException) {
            return Json::error($response, 'invalid_source_configuration', 'Zkontrolujte nastavení sdíleného disku.', 422);
        }
    }
}
