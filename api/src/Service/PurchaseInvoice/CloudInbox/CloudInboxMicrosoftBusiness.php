<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use MyInvoice\Infrastructure\Config\Config;

final class CloudInboxMicrosoftBusiness
{
    public const BROKER_PATH = '/api/public/purchase-cloud/microsoft';
    public const CALLBACK_PATH = self::BROKER_PATH . '/consent';
    public const TOKEN_HEADER = 'X-MyUcto-Microsoft-Connection';
    private const RELAY_PATH = '/oauth/microsoft/callback';
    private const CONFIG = 'purchase_invoice.cloud_inbox.microsoft.';

    public function __construct(private readonly Config $config) {}

    public function local(int $supplier): ?array
    {
        $entry = $this->config->get(self::CONFIG . 'companies.' . $supplier);
        if (!is_array($entry)) return null;
        $url = $this->config->get(self::CONFIG . 'broker_url');
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])
            || ($parts['path'] ?? '') !== self::BROKER_PATH || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['user']) || isset($parts['pass'])
            || !is_string($entry['token'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $entry['token'])) {
            return null;
        }

        try {
            $source = $this->source($entry);
        } catch (CloudInboxRemoteException | \InvalidArgumentException) {
            return null;
        }

        return $source + [
            'url' => $url,
            'token' => $entry['token'],
            'folder_name' => (string) ($entry['folder_name'] ?? ''),
            'archive_name' => (string) ($entry['archive_name'] ?? ''),
        ];
    }

    public function central(#[\SensitiveParameter] string $token): ?CloudInboxSource
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        $entry = $this->config->get(self::CONFIG . 'broker_connections.' . hash('sha256', $token));
        if (!is_array($entry)) return null;
        $credentials = ['certificate_file' => (string) $this->config->get(self::CONFIG . 'certificate_file', ''),
            'credential_file' => (string) $this->config->get(self::CONFIG . 'private_key_file', '')];
        if ($credentials['certificate_file'] === '' || $credentials['credential_file'] === '') {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }

        return CloudInboxSource::fromConfig(['supplier_id' => 1] + $credentials + $this->source($entry));
    }

    public function consentUrl(CloudInboxSource $source): string
    {
        $origin = rtrim((string) $this->config->get('app.url', ''), '/');
        $parts = parse_url($origin);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])
            || isset($parts['path']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }
        $state = $source->tenant . '.' . (time() + 900) . '.' . bin2hex(random_bytes(16));
        $state .= '.' . hash_hmac('sha256', $state, $this->consentKey());
        $redirect = $this->config->get(self::CONFIG . 'consent_redirect_uri', '');
        if ($redirect === '') {
            $redirect = $origin . self::CALLBACK_PATH;
        } else {
            $relay = is_string($redirect) ? parse_url($redirect) : false;
            $host = strtolower($parts['host']);
            if (!is_array($relay) || ($relay['scheme'] ?? '') !== 'https' || !isset($relay['host'])
                || ($relay['path'] ?? '') !== self::RELAY_PATH || isset($relay['user']) || isset($relay['pass'])
                || isset($relay['query']) || isset($relay['fragment']) || ($parts['port'] ?? 443) !== 443
                || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                throw new CloudInboxRemoteException('microsoft_not_available');
            }
            $state .= '.' . $host;
        }

        $query = ['client_id' => $source->clientId, 'scope' => 'https://graph.microsoft.com/.default',
            'redirect_uri' => $redirect, 'state' => $state];

        return 'https://login.microsoftonline.com/' . $source->tenant . '/v2.0/adminconsent?'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function validConsentReturn(array $query): bool
    {
        $state = $query['state'] ?? null;
        $tenant = $query['tenant'] ?? null;
        $consent = $query['admin_consent'] ?? null;
        return is_string($state) && preg_match('/^([a-f0-9-]{36}\.([0-9]{10})\.[a-f0-9]{32})\.([a-f0-9]{64})$/D', $state, $parts)
            && (int) $parts[2] >= time() && hash_equals(hash_hmac('sha256', $parts[1], $this->consentKey()), $parts[3])
            && is_string($consent) && strtolower($consent) === 'true'
            && is_string($tenant) && substr($state, 0, 36) === strtolower($tenant) && !isset($query['error']);
    }

    private function consentKey(): string
    {
        $secret = base64_decode((string) $this->config->get('app.secret_encryption_key', ''), true);
        if (!is_string($secret) || strlen($secret) !== 32) throw new CloudInboxRemoteException('microsoft_not_available');

        return hash_hmac('sha256', 'purchase-cloud-microsoft-admin-consent', $secret, true);
    }

    private function source(array $entry): array
    {
        $clientId = strtolower((string) $this->config->get(self::CONFIG . 'client_id', ''));
        $source = [
            'provider' => 'sharepoint', 'client_id' => $clientId, 'tenant_id' => strtolower((string) ($entry['tenant_id'] ?? '')),
            'drive_id' => (string) ($entry['drive_id'] ?? ''), 'folder' => (string) ($entry['folder'] ?? ''),
            'archive' => (string) ($entry['archive'] ?? ''), 'library_url' => '', 'microsoft_managed' => true,
        ];
        if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $clientId)
            || !CloudInboxSource::isId($source['folder']) || ($source['archive'] !== '' && !CloudInboxSource::isId($source['archive']))) {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }
        CloudInboxSource::fromConfig(['supplier_id' => 1] + $source);

        return $source;
    }
}
