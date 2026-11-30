<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use MyInvoice\Service\OAuth\OAuthException;

final class CloudInboxSettingsService
{
    private const DOMAIN = 'purchase_cloud_inbox';
    private const PERSONAL = 'onedrive';
    private const SHAREPOINT_VERIFY_ATTEMPTS = 3;
    private readonly Client $http;
    private readonly CloudInboxAuthorization $authorization;

    public function __construct(
        private readonly CloudInboxSettingsStore $store,
        private readonly OAuthClientFlow $oauth,
        private readonly CloudInboxJournal $journal,
        ?Client $http = null,
        private readonly ?CloudInboxMicrosoftBusiness $microsoft = null,
    ) {
        $this->http = $http ?? new Client();
        $this->authorization = new CloudInboxAuthorization($this->http, $journal);
    }

    public function get(int $supplierId, ?string $provider = null): array
    {
        return self::state($this->store->find($supplierId, $provider));
    }

    public function getAll(int $supplierId): array
    {
        $states = array_fill_keys(CloudInboxSource::PROVIDERS, self::state(null));
        foreach ($this->store->forSupplier($supplierId) as $row) {
            $states[$row['provider']] = self::state($row);
        }

        return $states;
    }

    private static function state(?array $row): array
    {
        return [
            'config' => $row['config'] ?? null,
            'revision' => $row['revision'] ?? null,
            'credentials_saved' => isset($row['credential_enc']),
            'verified_at' => $row['verified_at'] ?? null,
            'folder_name' => $row['resolved']['folder_name'] ?? null,
            'archive_name' => $row['resolved']['archive_name'] ?? null,
            'enabled' => (bool) ($row['enabled'] ?? false),
            'paused' => (bool) ($row['paused'] ?? false),
            'distribute_to_suppliers' => !empty($row['distribute_user_id']),
        ];
    }

    public function save(int $supplierId, #[\SensitiveParameter] array $input): array
    {
        $config = $this->config($supplierId, $input);
        $provider = $config['provider'];
        return $this->locked($supplierId, $provider, function () use ($supplierId, $provider, $config, $input): array {
            $row = $this->store->find($supplierId, $provider);
            if (($input['revision'] ?? null) !== ($row['revision'] ?? null)) {
                throw new CloudInboxRemoteException('settings_changed');
            }
            $credentials = $this->newCredentials($provider, $input);
            if ($credentials === null && $config === ($row['config'] ?? null)) return self::state($row);

            if ($credentials === null && $provider !== self::PERSONAL && $row !== null
                && $config['client_id'] === $row['config']['client_id']
                && $config['tenant_id'] === $row['config']['tenant_id']) {
                $credentials = $this->store->credentials($row);
            }
            if ($credentials) $this->oauth->assertReady();
            $revision = bin2hex(random_bytes(16));
            $encrypted = $credentials ? $this->store->encrypt($supplierId, $revision, $credentials) : null;
            $this->store->replace($supplierId, $revision, $config, $encrypted, $row['revision'] ?? null);

            return $this->get($supplierId, $provider);
        });
    }

    public function managedBusiness(int $supplier, bool $instanceAdmin = false): ?array
    {
        if ($this->microsoft?->localRegistration($supplier) === null) return null;
        $connection = $this->microsoft?->local($supplier);
        return [
            'folders_configured' => $connection !== null,
            'archive_available' => ($connection['archive'] ?? '') !== '',
            'local_folder_setup' => $instanceAdmin && $this->microsoft->canConfigureLocalFolders($supplier),
        ];
    }

    public function managedBusinessConsent(int $supplier, bool $fromInbox = false): array
    {
        $connection = $this->microsoft?->localRegistration($supplier) ?? throw new CloudInboxRemoteException('microsoft_not_available');
        $returnToInbox = $fromInbox && $this->microsoft->isLocalBroker($connection['url']);
        try {
            $response = $this->http->post($connection['url'], [
                'headers' => [CloudInboxMicrosoftBusiness::TOKEN_HEADER => $connection['token']],
                'json' => ['method' => 'CONSENT', 'return_to_inbox' => $returnToInbox],
                'http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 5, 'timeout' => 15, 'stream' => true,
            ]);
        } catch (GuzzleException) {
            throw new CloudInboxRemoteException('network_error');
        }
        $body = $response->getBody();
        try {
            $status = $response->getStatusCode();
            if ($status !== 200) throw new CloudInboxRemoteException('remote_http_' . $status, $status);
            $payload = Utils::copyToString($body, 16385);
            $url = strlen($payload) <= 16384 ? (json_decode($payload, true)['url'] ?? null) : null;
        } finally {
            $body->close();
        }
        $prefix = 'https://login.microsoftonline.com/' . $connection['tenant_id'] . '/v2.0/adminconsent?';
        if (!is_string($url) || !str_starts_with($url, $prefix) || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new CloudInboxRemoteException('invalid_response');
        }

        return ['url' => $url];
    }

    public function saveManagedBusiness(int $supplier, ?string $previousRevision, bool $archive, ?string $since, ?array $folders = null): array
    {
        return $this->locked($supplier, 'sharepoint', function () use ($supplier, $previousRevision, $archive, $since, $folders): array {
            if ($since !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since)) throw new \InvalidArgumentException();
            $row = $this->store->find($supplier, 'sharepoint');
            if (($row['revision'] ?? null) !== $previousRevision) throw new CloudInboxRemoteException('settings_changed');

            if ($folders !== null) {
                $source = $this->microsoft?->localFolderSource($supplier, $folders) ?? throw new CloudInboxRemoteException('microsoft_not_available');
                $config = ['provider' => 'sharepoint', 'client_id' => $source->clientId, 'tenant_id' => $source->tenant,
                    'drive_id' => $source->driveId, 'folder' => $source->folderId, 'archive' => $source->archiveId ?? '',
                    'library_url' => '', 'microsoft_managed' => true, 'microsoft_managed_local' => true];
                $client = new CloudInboxClient($this->http, $source, $this->authorization->accessToken($source));
            } else {
                $connection = $this->microsoft?->local($supplier) ?? throw new CloudInboxRemoteException('microsoft_not_available');
                if ($archive && $connection['archive'] === '') throw new CloudInboxRemoteException('microsoft_not_available');
                $config = array_diff_key($connection, ['url' => true, 'token' => true]);
                $config['archive'] = $archive ? $connection['archive'] : '';
                if ($this->microsoft->canConfigureLocalFolders($supplier)) $config['microsoft_managed_local'] = true;
                $source = CloudInboxSource::fromConfig(['supplier_id' => $supplier] + $config);
                $client = new CloudInboxClient($this->http, $source, $connection['token'], $connection['url']);
            }
            $config['import_since'] = $since;
            $resolved = $config + $client->verifyFolders();
            $client->itemPages()->current();
            if ($config === ($row['config'] ?? null) && $row['resolved'] !== null) {
                $this->store->verified($supplier, $row['revision'], $resolved, $row['credential_enc']);
            } else {
                $this->store->replace($supplier, bin2hex(random_bytes(16)), $config, null, $previousRevision, resolved: $resolved);
            }

            return $this->get($supplier, 'sharepoint');
        });
    }

    public function setEnabled(int $supplierId, string $revision, bool $enabled): array
    {
        return $this->lockedCurrent($supplierId, $revision, function (array $row) use ($supplierId, $revision, $enabled): array {
            if ($enabled && $row['resolved'] === null) throw new CloudInboxRemoteException('verification_required');
            $this->store->enable($supplierId, $revision, $enabled);

            return $this->get($supplierId, $row['provider']);
        });
    }

    /**
     * Rozdělování dokladů do firem podle odběratele ({@see CloudInboxDistribution}).
     * Pamatuje se uživatel, který ho zapnul: cílem jsou firmy, kam smí on.
     */
    public function setDistribution(int $supplierId, string $revision, bool $enabled, int $userId): array
    {
        return $this->lockedCurrent($supplierId, $revision, function (array $row) use ($supplierId, $revision, $enabled, $userId): array {
            $this->store->distribute($supplierId, $revision, $enabled ? $userId : null);

            return $this->get($supplierId, $row['provider']);
        });
    }

    public function delete(int $supplierId, string $revision): array
    {
        return $this->lockedCurrent($supplierId, $revision, function () use ($supplierId, $revision): array {
            if (!$this->store->delete($supplierId, $revision, self::DOMAIN)) {
                throw new CloudInboxRemoteException('settings_changed');
            }

            return self::state(null);
        });
    }

    public function verify(int $supplierId, string $revision): array
    {
        return $this->lockedCurrent($supplierId, $revision, function (array $row) use ($supplierId, $revision): array {
            if ($row['provider'] === self::PERSONAL && $row['resolved'] === null) {
                throw new CloudInboxRemoteException('onedrive_authorization_required');
            }
            $source = self::source($row);
            $resolved = $this->verifyStoredSource($row, $source);
            $row = $this->current($supplierId, $revision);
            $this->store->verified($supplierId, $revision, $resolved, $row['credential_enc']);

            return $this->get($supplierId, $row['provider']);
        });
    }

    public function startPersonal(int $supplierId, int $userId, string $revision): array
    {
        return $this->locked($supplierId, self::PERSONAL, function () use ($supplierId, $userId, $revision): array {
            $row = $this->current($supplierId, $revision);
            if ($row['provider'] !== self::PERSONAL) throw new CloudInboxRemoteException('settings_changed');
            $this->oauth->assertReady();
            $device = $this->authorization->startPersonalLogin(self::source($row));
            if (!in_array($device->verificationUri, ['https://www.microsoft.com/link', 'https://www.microsoft.com/devicelogin',
                'https://microsoft.com/devicelogin'], true) || !preg_match('/^[a-zA-Z0-9-]{4,32}$/D', $device->userCode)) {
                throw new CloudInboxRemoteException('invalid_device_login_url');
            }

            $state = $this->oauth->authorize(false);
            $this->oauth->store($state, $supplierId, $userId, self::DOMAIN, self::PERSONAL, $supplierId, OAuthClientFlow::FLOW_DEVICE_CODE,
                ['device_code' => $device->deviceCode, 'revision' => $revision, 'interval' => $device->interval,
                    'next_poll' => time() + $device->interval], $device->expiresIn);

            return ['session' => $state->stateHash(), 'user_code' => $device->userCode, 'verification_url' => $device->verificationUri];
        });
    }

    public function pollPersonal(int $supplierId, int $userId, string $revision, string $hash): array
    {
        return $this->locked($supplierId, self::PERSONAL, function () use ($supplierId, $userId, $revision, $hash): array {
            $row = $this->current($supplierId, $revision);
            if ($row['provider'] !== self::PERSONAL) throw new CloudInboxRemoteException('settings_changed');
            $session = $this->oauth->open($hash, $supplierId, $userId, self::DOMAIN, self::PERSONAL, $supplierId);
            if ($session === null || $session->expired || $session->stage !== OAuthClientFlow::STAGE_OAUTH
                || ($session->secret['revision'] ?? null) !== $revision) {
                throw new CloudInboxRemoteException('onedrive_login_expired');
            }
            $data = $session->secret;
            if (time() < $data['next_poll']) return ['pending' => true];

            try {
                $source = self::source($row);
                $tokens = $this->authorization->pollPersonalLogin($source, $data['device_code']);
                if ($tokens->refreshToken === null) throw new CloudInboxRemoteException('onedrive_login_incomplete');
                $resolved = $this->verifyWithToken($row['config'], $source, $tokens->accessToken);
                $encrypted = $this->store->encrypt($supplierId, $revision, ['refresh_token' => $tokens->refreshToken]);
                $this->store->verified($supplierId, $revision, $resolved, $encrypted);
                $this->oauth->finish($session, true);
            } catch (OAuthException $error) {
                if (!in_array($error->errorCode, [OAuthException::AUTHORIZATION_PENDING, OAuthException::SLOW_DOWN], true)) {
                    $this->oauth->finish($session, false, $error->errorCode);
                    throw $error;
                }
                if ($error->errorCode === OAuthException::SLOW_DOWN) $data['interval'] += 5;
                $data['next_poll'] = time() + $data['interval'];
                $this->oauth->update($session, $data);

                return ['pending' => true];
            } catch (CloudInboxRemoteException $error) {
                $this->oauth->finish($session, false, $error->errorCode);
                throw $error;
            }

            return ['pending' => false, 'settings' => $this->get($supplierId, self::PERSONAL)];
        });
    }

    public function run(int $supplierId, CloudInboxWorker $worker, ?string $provider = null): array
    {
        $provider ??= $this->store->find($supplierId)['provider'] ?? null;
        if ($provider === null) return ['skipped' => 'source_disabled'];

        return $this->locked($supplierId, $provider, function () use ($supplierId, $provider, $worker): array {
            if (!$this->store->allowsCompany($supplierId)) return ['skipped' => 'wrong_accounting_mode'];
            $row = $this->store->find($supplierId, $provider);
            if ($row === null || !$row['enabled'] || $row['resolved'] === null) return ['skipped' => 'source_disabled'];
            $source = self::source($row);
            if (!$this->journal->lock($source)) return ['skipped' => 'source_busy'];
            try {
                $client = $this->client($row, $source);

                return $worker->run($source, $client, isset($row['distribute_user_id']) ? (int) $row['distribute_user_id'] : null);
            } finally {
                $this->journal->unlock($source);
            }
        });
    }

    private function current(int $supplierId, string $revision): array
    {
        $row = $this->store->findByRevision($supplierId, $revision);
        if ($row === null) throw new CloudInboxRemoteException('settings_changed');

        return $row;
    }

    private function lockedCurrent(int $supplierId, string $revision, callable $callback): mixed
    {
        $provider = $this->current($supplierId, $revision)['provider'];
        return $this->locked($supplierId, $provider, fn () => $callback($this->current($supplierId, $revision)));
    }

    private function locked(int $supplierId, string $provider, callable $callback): mixed
    {
        return $this->oauth->withConnectionLock(self::DOMAIN, "{$supplierId}:{$provider}", $callback, timeout: 0);
    }

    private static function source(array $row): CloudInboxSource
    {
        return CloudInboxSource::fromConfig(['supplier_id' => (int) $row['supplier_id']] + ($row['resolved'] ?? $row['config']));
    }

    private function token(#[\SensitiveParameter] array $row, CloudInboxSource $source): string
    {
        return $this->authorization->accessToken($source, $this->store->credentials($row),
            fn (string $token) => $this->store->rotate($source->supplierId, $row['revision'], $token));
    }

    private function verifyStoredSource(#[\SensitiveParameter] array $row, CloudInboxSource $source): array
    {
        if ($source->provider === 'sharepoint' && $source->workLibrary === null && ($row['config']['microsoft_managed'] ?? false) === true) {
            $client = $this->client($row, $source);
            $names = $client->verifyFolders();
            $client->itemPages()->current();

            return self::resolvedConfig($row['config'], $source, $names);
        }
        for ($attempt = 1; ; ++$attempt) {
            $token = $this->token($row, $source);
            try {
                return $this->verifyWithToken($row['config'], $source, $token);
            } catch (CloudInboxRemoteException $error) {
                if ($source->provider !== 'sharepoint' || $error->errorCode !== 'remote_http_401'
                    || $attempt >= self::SHAREPOINT_VERIFY_ATTEMPTS) {
                    throw $error;
                }
            }
        }
    }

    private function client(#[\SensitiveParameter] array $row, CloudInboxSource $source): CloudInboxClient
    {
        if ($source->provider !== 'sharepoint' || $source->workLibrary !== null || ($row['config']['microsoft_managed'] ?? false) !== true) {
            return new CloudInboxClient($this->http, $source, $this->token($row, $source));
        }
        $connection = $this->microsoft?->local($source->supplierId) ?? throw new CloudInboxRemoteException('microsoft_not_available');
        if ($connection['tenant_id'] !== $source->tenant || $connection['client_id'] !== $source->clientId
            || $connection['drive_id'] !== $source->driveId || $connection['folder'] !== $source->folderId
            || ($source->archiveId !== null && $connection['archive'] !== $source->archiveId)) {
            throw new CloudInboxRemoteException('settings_changed');
        }

        return new CloudInboxClient($this->http, $source, $connection['token'], $connection['url']);
    }

    private function verifyWithToken(array $config, CloudInboxSource $source, #[\SensitiveParameter] string $token): array
    {
        $resolved = (new CloudInboxClient($this->http, $source, $token))->resolveFolderIds();
        $client = new CloudInboxClient($this->http, $resolved, $token);
        $names = $client->verifyFolders();
        $client->itemPages()->current();

        return self::resolvedConfig($config, $resolved, $names);
    }

    private static function resolvedConfig(array $config, CloudInboxSource $source, array $names): array
    {
        return array_replace($config, $names, ['drive_id' => $source->driveId, 'folder' => $source->folderId, 'archive' => $source->archiveId ?? '']);
    }

    private function config(int $supplierId, #[\SensitiveParameter] array $input): array
    {
        $provider = self::text($input, 'provider', 12);
        $config = [
            'provider' => $provider,
            'folder' => self::text($input, 'folder', 4096),
            'archive' => self::text($input, 'archive', 4096),
            'drive_id' => $provider === 'google' ? '' : self::text($input, 'drive_id', 255),
            'library_url' => $provider === 'sharepoint' ? self::text($input, 'library_url', 2048) : '',
            'tenant_id' => $provider === 'sharepoint' ? strtolower(self::text($input, 'tenant_id', 36)) : '',
            'client_id' => $provider === 'google' ? '' : strtolower(self::text($input, 'client_id', 36)),
            'import_since' => self::text($input, 'import_since', 10) ?: null,
        ];
        $config = CloudInboxSource::normalizeSharePointLinks($config);
        if ($provider !== 'google' && !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $config['client_id'])) {
            throw new CloudInboxRemoteException('invalid_application_id');
        }
        if ($config['library_url'] !== '' && !preg_match('~^https://[a-z0-9.-]+\.sharepoint\.com/[^?#\\x00-\\x20]+$~iD', $config['library_url'])) {
            throw new CloudInboxRemoteException('invalid_library_url');
        }
        $source = CloudInboxSource::fromConfig(['supplier_id' => $supplierId] + $config);
        $config['folder'] = self::publicLocation($provider, $config['library_url'], $source->folderId);
        $config['archive'] = $source->archiveId === null ? '' : self::publicLocation($provider, $config['library_url'], $source->archiveId);

        return $config;
    }

    private static function publicLocation(string $provider, string $library, string $folderId): string
    {
        if (!str_starts_with($folderId, '/')) return $folderId;
        if ($provider === self::PERSONAL) return 'https://onedrive.live.com/my?id=' . rawurlencode($folderId);

        return rtrim($library, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', substr($folderId, 1))));
    }

    private function newCredentials(string $provider, #[\SensitiveParameter] array $input): ?array
    {
        if ($provider === self::PERSONAL) return null;
        if ($provider === 'google') {
            $json = self::text($input, 'credential', 65000);
            if ($json === '') return null;
            $values = json_decode($json, true);
            $fields = match ($values['type'] ?? null) {
                'service_account' => ['client_email', 'private_key'],
                'authorized_user' => ['client_id', 'client_secret', 'refresh_token'],
                default => throw new CloudInboxRemoteException('invalid_google_credentials'),
            };
            foreach ($fields as $field) {
                if (!is_string($values[$field] ?? null) || trim($values[$field]) === '') {
                    throw new CloudInboxRemoteException('invalid_google_credentials');
                }
            }
            if ($values['type'] === 'service_account' && !@openssl_pkey_get_private($values['private_key'])) {
                throw new CloudInboxRemoteException('invalid_google_credentials');
            }
            $credential = array_intersect_key($values, array_fill_keys([...$fields, 'type'], true));

            return ['credential' => json_encode($credential, JSON_THROW_ON_ERROR)];
        }

        $certificate = self::text($input, 'certificate', 32000);
        $privateKey = self::text($input, 'private_key', 32000);
        if ($certificate === '' && $privateKey === '') return null;
        $key = @openssl_pkey_get_private($privateKey);
        $cert = @openssl_x509_read($certificate);
        if ($key === false || $cert === false || !openssl_x509_check_private_key($cert, $key)) {
            throw new CloudInboxRemoteException('invalid_sharepoint_certificate');
        }

        return ['certificate' => $certificate, 'private_key' => $privateKey];
    }

    private static function text(#[\SensitiveParameter] array $input, string $field, int $limit): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || strlen($value) > $limit) throw new CloudInboxRemoteException('invalid_source_configuration');

        return trim($value);
    }
}
