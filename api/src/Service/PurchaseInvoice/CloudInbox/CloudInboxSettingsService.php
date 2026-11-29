<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use GuzzleHttp\Client;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use MyInvoice\Service\OAuth\OAuthException;

final class CloudInboxSettingsService
{
    private const DOMAIN = 'purchase_cloud_inbox';
    private const PERSONAL = 'onedrive';
    private readonly Client $http;
    private readonly CloudInboxAuthorization $authorization;

    public function __construct(
        private readonly CloudInboxSettingsStore $store,
        private readonly OAuthClientFlow $oauth,
        private readonly CloudInboxJournal $journal,
        ?Client $http = null,
    ) {
        $this->http = $http ?? new Client();
        $this->authorization = new CloudInboxAuthorization($this->http, $journal);
    }

    public function get(int $supplierId): array
    {
        $row = $this->store->find($supplierId);

        return [
            'config' => $row['config'] ?? null,
            'revision' => $row['revision'] ?? null,
            'credentials_saved' => isset($row['credential_enc']),
            'verified_at' => $row['verified_at'] ?? null,
            'enabled' => (bool) ($row['enabled'] ?? false),
            'paused' => (bool) ($row['paused'] ?? false),
        ];
    }

    public function save(int $supplierId, #[\SensitiveParameter] array $input): array
    {
        return $this->locked($supplierId, function () use ($supplierId, $input): array {
            $row = $this->store->find($supplierId);
            if (($input['revision'] ?? null) !== ($row['revision'] ?? null)) {
                throw new CloudInboxRemoteException('settings_changed');
            }
            $config = $this->config($supplierId, $input);
            $credentials = $this->newCredentials($config['provider'], $input);
            if ($credentials === null && $config === ($row['config'] ?? null)) return $this->get($supplierId);

            if ($credentials === null && $config['provider'] !== self::PERSONAL && $row !== null
                && $config['provider'] === $row['config']['provider']
                && $config['client_id'] === $row['config']['client_id']
                && $config['tenant_id'] === $row['config']['tenant_id']) {
                $credentials = $this->store->credentials($row);
            }
            if ($credentials) $this->oauth->assertReady();
            $revision = bin2hex(random_bytes(16));
            $encrypted = $credentials ? $this->store->encrypt($supplierId, $revision, $credentials) : null;
            $this->store->replace($supplierId, $revision, $config, $encrypted);

            return $this->get($supplierId);
        });
    }

    public function setEnabled(int $supplierId, string $revision, bool $enabled): array
    {
        return $this->locked($supplierId, function () use ($supplierId, $revision, $enabled): array {
            $row = $this->current($supplierId, $revision);
            if ($enabled && $row['resolved'] === null) throw new CloudInboxRemoteException('verification_required');
            $this->store->enable($supplierId, $enabled);

            return $this->get($supplierId);
        });
    }

    public function delete(int $supplierId, string $revision): array
    {
        return $this->locked($supplierId, function () use ($supplierId, $revision): array {
            if (!$this->store->delete($supplierId, $revision, self::DOMAIN, self::PERSONAL)) {
                throw new CloudInboxRemoteException('settings_changed');
            }

            return $this->get($supplierId);
        });
    }

    public function verify(int $supplierId, string $revision): array
    {
        return $this->locked($supplierId, function () use ($supplierId, $revision): array {
            $row = $this->current($supplierId, $revision);
            if ($row['config']['provider'] === self::PERSONAL && $row['resolved'] === null) {
                throw new CloudInboxRemoteException('onedrive_authorization_required');
            }
            $source = self::source($row);
            $token = $this->token($row, $source);
            $resolved = $this->verifyWithToken($source, $token);
            $row = $this->current($supplierId, $revision);
            $this->store->verified($supplierId, self::resolvedConfig($row['config'], $resolved), $row['credential_enc']);

            return $this->get($supplierId);
        });
    }

    public function startPersonal(int $supplierId, int $userId, string $revision): array
    {
        return $this->locked($supplierId, function () use ($supplierId, $userId, $revision): array {
            $row = $this->current($supplierId, $revision);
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
        return $this->locked($supplierId, function () use ($supplierId, $userId, $revision, $hash): array {
            $row = $this->current($supplierId, $revision);
            $session = $this->oauth->open($hash, $supplierId, $userId, self::DOMAIN, self::PERSONAL, $supplierId);
            if ($session === null || $session->expired || ($session->secret['revision'] ?? null) !== $revision) {
                throw new CloudInboxRemoteException('onedrive_login_expired');
            }
            $data = $session->secret;
            if (time() < $data['next_poll']) return ['pending' => true];

            try {
                $source = self::source($row);
                $tokens = $this->authorization->pollPersonalLogin($source, $data['device_code']);
                if ($tokens->refreshToken === null) throw new CloudInboxRemoteException('onedrive_login_incomplete');
                $resolved = $this->verifyWithToken($source, $tokens->accessToken);
                $encrypted = $this->store->encrypt($supplierId, $revision, ['refresh_token' => $tokens->refreshToken]);
                $this->store->verified($supplierId, self::resolvedConfig($row['config'], $resolved), $encrypted);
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

            return ['pending' => false, 'settings' => $this->get($supplierId)];
        });
    }

    public function run(int $supplierId, CloudInboxWorker $worker): array
    {
        return $this->locked($supplierId, function () use ($supplierId, $worker): array {
            $row = $this->store->find($supplierId);
            if ($row === null || !$row['enabled'] || $row['resolved'] === null) return ['skipped' => 'source_disabled'];
            $source = self::source($row);
            if (!$this->journal->lock($source)) return ['skipped' => 'source_busy'];
            try {
                $client = new CloudInboxClient($this->http, $source, $this->token($row, $source));

                return $worker->run($source, $client);
            } finally {
                $this->journal->unlock($source);
            }
        }, 0);
    }

    private function current(int $supplierId, string $revision): array
    {
        $row = $this->store->find($supplierId);
        if ($row === null || $row['revision'] !== $revision) throw new CloudInboxRemoteException('settings_changed');

        return $row;
    }

    private function locked(int $supplierId, callable $callback, int $timeout = 0): mixed
    {
        return $this->oauth->withConnectionLock(self::DOMAIN, $supplierId, $callback, timeout: $timeout);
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

    private function verifyWithToken(CloudInboxSource $source, #[\SensitiveParameter] string $token): CloudInboxSource
    {
        $resolved = (new CloudInboxClient($this->http, $source, $token))->resolveFolderIds();
        $client = new CloudInboxClient($this->http, $resolved, $token);
        $client->verifyFolders();
        $client->itemPages()->current();

        return $resolved;
    }

    private static function resolvedConfig(array $config, CloudInboxSource $source): array
    {
        return array_replace($config, ['drive_id' => $source->driveId, 'folder' => $source->folderId, 'archive' => $source->archiveId ?? '']);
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
        if ($provider !== 'google' && !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $config['client_id'])) {
            throw new CloudInboxRemoteException('invalid_application_id');
        }
        if ($config['library_url'] !== '' && !preg_match('~^https://[a-z0-9.-]+\.sharepoint\.com/[^?#\\x00-\\x20]+$~iD', $config['library_url'])) {
            throw new CloudInboxRemoteException('invalid_library_url');
        }
        $source = CloudInboxSource::fromConfig(['supplier_id' => $supplierId] + $config);
        $config['folder'] = self::publicLocation($config['library_url'], $source->folderId);
        $config['archive'] = $source->archiveId === null ? '' : self::publicLocation($config['library_url'], $source->archiveId);

        return $config;
    }

    private static function publicLocation(string $library, string $folderId): string
    {
        if (!str_starts_with($folderId, '/')) return $folderId;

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
