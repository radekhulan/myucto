<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use MyInvoice\Service\OAuth\OAuthException;
use MyInvoice\Service\OAuth\OAuthSession;
use MyInvoice\Service\OAuth\OAuthTokenClient;

final class CloudInboxMicrosoftPicker
{
    private const DOMAIN = 'purchase_cloud_inbox';
    private const PROVIDER = 'onedrive';
    private const STAGE = 'microsoft_picker';
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    private readonly ClientInterface $http;

    public function __construct(
        private readonly Config $config,
        private readonly OAuthClientFlow $oauth,
        private readonly CloudInboxSettingsStore $store,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client();
    }

    public function clientId(): ?string
    {
        $id = $this->config->get('purchase_invoice.cloud_inbox.microsoft.client_id');
        return is_string($id) && preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $id) ? strtolower($id) : null;
    }

    public function start(int $supplier, int $user, bool $archive): array
    {
        $clientId = $this->clientId() ?? throw new CloudInboxRemoteException('microsoft_not_available');
        return $this->locked($supplier, function () use ($supplier, $user, $archive, $clientId): array {
            $this->oauth->assertReady();
            $client = new OAuthTokenClient($this->http);
            $device = $client->requestDeviceCode(CloudInboxAuthorization::personalConfig($clientId, $archive), null);
            if (!in_array($device->verificationUri, ['https://www.microsoft.com/link', 'https://www.microsoft.com/devicelogin',
                'https://microsoft.com/devicelogin'], true) || !preg_match('/^[a-zA-Z0-9-]{4,32}$/D', $device->userCode)) {
                throw new CloudInboxRemoteException('invalid_device_login_url');
            }

            $state = $this->oauth->authorize(false);
            $this->oauth->store($state, $supplier, $user, self::DOMAIN, self::PROVIDER, $supplier, OAuthClientFlow::FLOW_DEVICE_CODE,
                ['client_id' => $clientId, 'archive' => $archive, 'device_code' => $device->deviceCode,
                    'revision' => $this->store->find($supplier, self::PROVIDER)['revision'] ?? null,
                    'interval' => $device->interval, 'next_poll' => time() + $device->interval], $device->expiresIn, self::STAGE);

            return ['session' => $state->stateHash(), 'user_code' => $device->userCode, 'verification_url' => $device->verificationUri];
        });
    }

    public function poll(int $supplier, int $user, string $hash): array
    {
        return $this->locked($supplier, function () use ($supplier, $user, $hash): array {
            $session = $this->session($supplier, $user, $hash);
            $data = $session->secret;
            if (isset($data['drive_id'])) return ['pending' => false];
            if (isset($data['access_token'])) return $this->discoverDrive($session, $data);
            if (time() < $data['next_poll']) return ['pending' => true];

            try {
                $client = new OAuthTokenClient($this->http);
                $tokens = $client->pollDeviceCode(
                    CloudInboxAuthorization::personalConfig($data['client_id'], $data['archive']), $data['device_code'], null,
                );
            } catch (OAuthException $error) {
                if (!in_array($error->errorCode, [OAuthException::AUTHORIZATION_PENDING, OAuthException::SLOW_DOWN], true)) {
                    $this->oauth->finish($session, false, $error->errorCode);
                    throw $error;
                }
                if ($error->errorCode === OAuthException::SLOW_DOWN) $data['interval'] += 5;
                $data['next_poll'] = time() + $data['interval'];
                $this->oauth->update($session, $data);

                return ['pending' => true];
            }

            if ($tokens->refreshToken === null) {
                $this->oauth->finish($session, false, 'onedrive_login_incomplete');
                throw new CloudInboxRemoteException('onedrive_login_incomplete');
            }
            unset($data['device_code'], $data['next_poll'], $data['interval']);
            $data['access_token'] = $tokens->accessToken;
            $data['refresh_token'] = $tokens->refreshToken;
            $this->oauth->update($session, $data);

            return $this->discoverDrive($session, $data);
        });
    }

    private function discoverDrive(OAuthSession $session, #[\SensitiveParameter] array $data): array
    {
        $drive = $this->graph('/me/drive', $data['access_token'], ['$select' => 'id,driveType']);
        $driveId = $drive['id'] ?? null;
        if (!is_string($driveId) || !CloudInboxSource::isId($driveId) || ($drive['driveType'] ?? null) !== 'personal') {
            throw new CloudInboxRemoteException('invalid_personal_drive');
        }
        $data['drive_id'] = $driveId;
        $this->oauth->update($session, $data);

        return ['pending' => false];
    }

    public function folders(int $supplier, int $user, string $hash, ?string $parent, ?string $cursor): array
    {
        $data = $this->session($supplier, $user, $hash)->secret;
        if (!isset($data['drive_id'])) throw new CloudInboxRemoteException('onedrive_authorization_required');
        if ($parent !== null && !CloudInboxSource::isId($parent)) throw new \InvalidArgumentException();
        if ($cursor !== null && (strlen($cursor) > 4096 || preg_match('/[\x00-\x20\x7f]/', $cursor))) {
            throw new \InvalidArgumentException();
        }

        $path = '/drives/' . rawurlencode($data['drive_id'])
            . ($parent === null ? '/root' : '/items/' . rawurlencode($parent)) . '/children';
        $query = ['$select' => 'id,name,folder,remoteItem,deleted', '$top' => 100];
        if ($cursor !== null) $query['$skiptoken'] = $cursor;
        $result = $this->graph($path, $data['access_token'], $query);
        if (!is_array($result['value'] ?? null)) throw new CloudInboxRemoteException('invalid_listing');
        $folders = [];
        foreach ($result['value'] as $item) {
            if (is_array($item) && isset($item['folder']) && !isset($item['remoteItem']) && !isset($item['deleted'])
                && is_string($item['id'] ?? null) && CloudInboxSource::isId($item['id']) && is_string($item['name'] ?? null)) {
                $folders[] = ['id' => $item['id'], 'name' => $item['name']];
            }
        }

        return ['folders' => $folders, 'next' => self::cursor($result['@odata.nextLink'] ?? null, $path)];
    }

    public function save(int $supplier, int $user, string $hash, string $folder, string $archive, ?string $since): void
    {
        $this->locked($supplier, function () use ($supplier, $user, $hash, $folder, $archive, $since): void {
            $session = $this->session($supplier, $user, $hash);
            $data = $session->secret;
            if (!isset($data['drive_id'])) throw new CloudInboxRemoteException('onedrive_authorization_required');
            if ($data['archive'] !== ($archive !== '') || !CloudInboxSource::isId($folder)
                || ($archive !== '' && !CloudInboxSource::isId($archive))
                || ($since !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since))) {
                throw new \InvalidArgumentException();
            }

            $row = $this->store->find($supplier, self::PROVIDER);
            if (($row['revision'] ?? null) !== $data['revision']) throw new CloudInboxRemoteException('settings_changed');
            $config = ['provider' => self::PROVIDER, 'folder' => $folder, 'archive' => $archive, 'drive_id' => $data['drive_id'],
                'library_url' => '', 'tenant_id' => '', 'client_id' => $data['client_id'], 'import_since' => $since,
                'microsoft_managed' => true];
            $source = CloudInboxSource::fromConfig(['supplier_id' => $supplier] + $config);
            $client = new CloudInboxClient($this->http, $source, $data['access_token']);
            $resolved = $config + $client->verifyFolders();
            $client->itemPages()->current();
            $revision = bin2hex(random_bytes(16));
            $encrypted = $this->store->encrypt($supplier, $revision, ['refresh_token' => $data['refresh_token']]);
            $this->store->replace($supplier, $revision, $config, $encrypted, $data['revision'], resolved: $resolved);
            $this->oauth->finish($session, true);
        });
    }

    private function session(int $supplier, int $user, string $hash): OAuthSession
    {
        $session = $this->oauth->open($hash, $supplier, $user, self::DOMAIN, self::PROVIDER, $supplier);
        if ($session === null || $session->expired || $session->stage !== self::STAGE
            || ($session->secret['client_id'] ?? null) !== $this->clientId()) {
            throw new CloudInboxRemoteException('onedrive_login_expired');
        }

        return $session;
    }

    private function locked(int $supplier, callable $callback): mixed
    {
        return $this->oauth->withConnectionLock(self::DOMAIN, $supplier . ':' . self::PROVIDER, $callback, timeout: 0);
    }

    private function graph(string $path, #[\SensitiveParameter] string $accessToken, array $query): array
    {
        try {
            $response = $this->http->request('GET', self::GRAPH . $path, [
                'headers' => ['Authorization' => 'Bearer ' . $accessToken], 'query' => $query,
                'allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 5, 'timeout' => 15, 'stream' => true,
            ]);
        } catch (GuzzleException) {
            throw new CloudInboxRemoteException('network_error');
        }
        $body = $response->getBody();
        try {
            $status = $response->getStatusCode();
            if ($status !== 200) throw new CloudInboxRemoteException('remote_http_' . $status, $status);
            $json = '';
            while (!$body->eof() && strlen($json) <= 1024 * 1024) {
                $chunk = $body->read(8192);
                if ($chunk === '') break;
                $json .= $chunk;
            }
            $result = strlen($json) <= 1024 * 1024 ? json_decode($json, true) : null;
            if (!is_array($result)) throw new CloudInboxRemoteException('invalid_response');
            return $result;
        } finally {
            $body->close();
        }
    }

    private static function cursor(mixed $next, string $path): ?string
    {
        if ($next === null) return null;
        $parts = is_string($next) ? parse_url($next) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'graph.microsoft.com'
            || rawurldecode($parts['path'] ?? '') !== rawurldecode('/v1.0' . $path)
            || isset($parts['user']) || isset($parts['port']) || isset($parts['fragment'])) {
            throw new CloudInboxRemoteException('invalid_pagination');
        }
        parse_str($parts['query'] ?? '', $query);
        $cursor = $query['$skiptoken'] ?? null;
        if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 4096) throw new CloudInboxRemoteException('invalid_pagination');

        return $cursor;
    }
}
