<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\RequestPath;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\OAuth\OAuthException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftPicker;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxRemoteException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsService;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsStore;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseCloudSettingsAction
{
    public const PORTAL_PATH = '/api/portal/purchase-invoice-submissions/cloud-settings';

    public function __construct(
        private readonly CloudInboxSettingsService $settings,
        private readonly CloudInboxMicrosoftPicker $picker,
        private readonly CloudInboxSettingsStore $store,
    ) {}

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

    /**
     * Rozdělování dokladů do firem podle odběratele. Jen v aplikaci účetní, ne v portálu:
     * cílem jsou firmy, do kterých smí uživatel, který ho zapnul.
     */
    public function setDistribution(Request $request, Response $response): Response
    {
        if (self::isPortal($request) || RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Rozdělování do firem nastavuje účetní.', 403);
        }
        return $this->respond($request, $response, function (int $supplier, array $body, int $user): array {
            if (!is_bool($body['enabled'] ?? null)) throw new \InvalidArgumentException();

            return $this->settings->setDistribution($supplier, self::revision($body), $body['enabled'], $user);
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

    public function microsoftOptions(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, fn (int $supplier) => [
            'personal' => $this->picker->clientId() !== null,
            'work' => $this->picker->clientId() !== null,
            'business' => $this->settings->managedBusiness($supplier, !self::isPortal($request) && RequestAuthorization::canManageInstance($request)),
        ]);
    }

    public function microsoft(Request $request, Response $response): Response
    {
        return $this->respond($request, $response, function (int $supplier, array $body, int $user) use ($request): array {
            $command = $body['command'] ?? null;
            if ($command === 'business_consent') return $this->settings->managedBusinessConsent($supplier, !self::isPortal($request));
            if ($command === 'business_save_local') {
                if (self::isPortal($request) || !RequestAuthorization::canManageInstance($request)) throw new CloudInboxRemoteException('forbidden');
                $folders = ['drive_id' => self::optionalText($body, 'drive_id') ?? '', 'folder' => self::optionalText($body, 'folder') ?? '',
                    'archive' => self::optionalText($body, 'archive_folder') ?? ''];
                foreach ($folders as $key => $id) {
                    if (($key !== 'archive' || $id !== '') && !\MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSource::isId($id)) {
                        throw new \InvalidArgumentException();
                    }
                }
                $revision = isset($body['revision']) ? self::revision($body) : null;
                return $this->settings->saveManagedBusiness($supplier, $revision, $folders['archive'] !== '', self::optionalText($body, 'since'), $folders);
            }
            if ($command === 'business_save' || $command === 'personal_start' || $command === 'work_start') {
                if (!is_bool($body['archive'] ?? null)) throw new \InvalidArgumentException();
                if ($command === 'personal_start') return $this->picker->start($supplier, $user, $body['archive']);
                if ($command === 'work_start') {
                    if (!is_bool($body['discover'] ?? false)) throw new \InvalidArgumentException();
                    return $this->picker->start($supplier, $user, $body['archive'], 'sharepoint', self::optionalText($body, 'library'), $body['discover'] ?? false);
                }
                $revision = isset($body['revision']) ? self::revision($body) : null;
                return $this->settings->saveManagedBusiness($supplier, $revision, $body['archive'], self::optionalText($body, 'since'));
            }
            $session = $body['session'] ?? null;
            if (!is_string($session) || !preg_match('/^[a-f0-9]{64}$/D', $session)) throw new \InvalidArgumentException();
            if ($command === 'work_locations') {
                return $this->picker->workLocations($supplier, $user, $session, self::optionalText($body, 'site'),
                    self::optionalText($body, 'search'), self::optionalText($body, 'cursor'));
            }
            if ($command === 'work_choose_library') {
                $this->picker->chooseWorkLibrary($supplier, $user, $session, self::optionalText($body, 'library') ?? '');
                return ['selected' => true];
            }
            $provider = in_array($command, ['work_poll', 'work_folders', 'work_save'], true) ? 'sharepoint' : 'onedrive';
            if ($command === 'personal_poll' || $command === 'work_poll') return $this->picker->poll($supplier, $user, $session, $provider);
            if ($command === 'personal_folders' || $command === 'work_folders') {
                return $this->picker->folders($supplier, $user, $session, self::optionalText($body, 'parent'), self::optionalText($body, 'cursor'), $provider);
            }
            if ($command !== 'personal_save' && $command !== 'work_save') throw new \InvalidArgumentException();
            $this->picker->save($supplier, $user, $session, self::optionalText($body, 'folder') ?? '',
                self::optionalText($body, 'archive') ?? '', self::optionalText($body, 'since'), $provider);

            return $this->settings->get($supplier, $provider);
        });
    }

    private static function optionalText(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;
        if ($value === null || $value === '') return null;
        if (!is_string($value) || strlen($value) > 4096) throw new \InvalidArgumentException();
        return $value;
    }

    private static function revision(array $body): string
    {
        $revision = $body['revision'] ?? null;
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{32}$/D', $revision)) throw new \InvalidArgumentException();

        return $revision;
    }

    private static function isPortal(Request $request): bool
    {
        return str_starts_with(RequestPath::normalize($request->getUri()->getPath()) . '/', self::PORTAL_PATH . '/');
    }

    private static function canManage(Request $request): bool
    {
        $portal = self::isPortal($request);
        if ($portal && !RequestAuthorization::allowsClientDocumentPortal($request, AccessLevel::WRITE)) return false;
        if (RequestAuthorization::isClientType($request)) {
            return $portal && RequestAuthorization::allows($request, 'documents.cloud_settings', AccessLevel::WRITE);
        }

        return RequestAuthorization::isCompanyAdmin($request)
            && RequestAuthorization::allows($request, 'settings.company.write', AccessLevel::WRITE)
            && RequestAuthorization::allows($request, 'documents.inbox', AccessLevel::READ);
    }

    private function respond(Request $request, Response $response, callable $operation): Response
    {
        $supplier = SupplierGuard::currentId($request);
        $user = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER)['id'] ?? 0);
        if ($supplier < 1 || $user < 1 || !RequestAuthorization::isSessionAuth($request) || !self::canManage($request)) {
            return Json::error($response, 'forbidden', 'K nastavení sdíleného disku nemáte přístup.', 403);
        }
        if (!$this->store->allowsCompany($supplier)) {
            return Json::error($response, 'wrong_accounting_mode', 'Sdílený disk vyžaduje zapnuté podvojné účetnictví firmy.', 403);
        }

        try {
            $body = $request->getParsedBody();

            return Json::ok($response, $operation($supplier, is_array($body) ? $body : [], $user));
        } catch (CloudInboxRemoteException | OAuthException $error) {
            $status = match ($error->errorCode) {
                'forbidden' => 403,
                'settings_changed', OAuthException::CONNECTION_BUSY => 409,
                default => 422,
            };

            return Json::error($response, $error->errorCode, 'Nastavení nebo připojení ke sdílenému disku se nepodařilo ověřit.', $status);
        } catch (\InvalidArgumentException | \DateException) {
            return Json::error($response, 'invalid_source_configuration', 'Zkontrolujte nastavení sdíleného disku.', 422);
        }
    }
}
