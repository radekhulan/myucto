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

    public function __construct(private readonly Config $config, private readonly ?CloudInboxSettingsStore $store = null) {}

    public function localRegistration(int $supplier): ?array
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

        $identity = $this->identity($entry);
        return $identity === null ? null : $identity + ['url' => $url, 'token' => $entry['token']];
    }

    public function local(int $supplier): ?array
    {
        $registration = $this->localRegistration($supplier);
        if ($registration === null) return null;
        $entry = $this->config->get(self::CONFIG . 'companies.' . $supplier);
        if ($this->allowsLocalFolders($supplier, $registration)) {
            $entry = $this->savedLocalFolders($supplier, $registration);
        }
        if ($entry === null) return null;
        try {
            return $this->source($entry, $registration) + $registration;
        } catch (CloudInboxRemoteException | \InvalidArgumentException) {
            return null;
        }
    }

    public function canConfigureLocalFolders(int $supplier): bool
    {
        $registration = $this->localRegistration($supplier);
        return $registration !== null && $this->allowsLocalFolders($supplier, $registration);
    }

    private function allowsLocalFolders(int $supplier, array $registration): bool
    {
        if ($this->store === null || !$this->isLocalBroker($registration['url'])) return false;
        $entry = $this->centralEntry($registration['token']);

        return ($entry['local_supplier_id'] ?? null) === $supplier && ($entry['folder'] ?? '') === ''
            && $this->identity($entry) === array_intersect_key($registration, ['client_id' => true, 'tenant_id' => true]);
    }

    private function savedLocalFolders(int $supplier, array $identity): ?array
    {
        $row = $this->store?->find($supplier, 'sharepoint');
        $config = $row['config'] ?? [];
        return ($config['microsoft_managed_local'] ?? false) === true && isset($row['resolved'], $row['verified_at'])
            && ($config['client_id'] ?? null) === $identity['client_id'] && ($config['tenant_id'] ?? null) === $identity['tenant_id']
            ? $row['resolved'] : null;
    }

    public function localFolderSource(int $supplier, array $folders): CloudInboxSource
    {
        $registration = $this->localRegistration($supplier);
        if ($registration === null || !$this->allowsLocalFolders($supplier, $registration)) {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }

        return $this->centralSource($this->source($folders, $registration));
    }

    public function centralRegistration(#[\SensitiveParameter] string $token): ?array
    {
        $entry = $this->centralEntry($token);
        return $entry === null ? null : $this->identity($entry);
    }

    private function centralEntry(#[\SensitiveParameter] string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        $entry = $this->config->get(self::CONFIG . 'broker_connections.' . hash('sha256', $token));

        return is_array($entry) ? $entry : null;
    }

    public function central(#[\SensitiveParameter] string $token): ?CloudInboxSource
    {
        $entry = $this->centralEntry($token);
        $identity = $entry === null ? null : $this->identity($entry);
        if ($entry === null || $identity === null) return null;
        $supplier = $entry['local_supplier_id'] ?? null;
        if (is_int($supplier) && ($entry['folder'] ?? '') === '') {
            $registration = $this->localRegistration($supplier);
            if ($registration === null || !hash_equals($registration['token'], $token) || !$this->allowsLocalFolders($supplier, $registration)) return null;
            $entry = $this->savedLocalFolders($supplier, $identity);
            if ($entry === null) return null;
        }
        try {
            $source = $this->source($entry, $identity);
        } catch (CloudInboxRemoteException | \InvalidArgumentException) {
            return null;
        }
        return $this->centralSource($source);
    }

    private function centralSource(array $source): CloudInboxSource
    {
        $credentials = ['certificate_file' => (string) $this->config->get(self::CONFIG . 'certificate_file', ''),
            'credential_file' => (string) $this->config->get(self::CONFIG . 'private_key_file', '')];
        if ($credentials['certificate_file'] === '' || $credentials['credential_file'] === '') {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }

        return CloudInboxSource::fromConfig(['supplier_id' => 1] + $credentials + $source);
    }

    public function isLocalBroker(string $url): bool
    {
        $localUrl = rtrim((string) $this->config->get('app.url', ''), '/') . self::BROKER_PATH;

        return strcasecmp($url, $localUrl) === 0;
    }

    public function consentUrl(string $tenant, string $clientId, bool $returnToInbox = false): string
    {
        $origin = rtrim((string) $this->config->get('app.url', ''), '/');
        $parts = parse_url($origin);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])
            || isset($parts['path']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }
        $state = $tenant . '.' . (time() + 900) . '.' . bin2hex(random_bytes(16));
        $state .= '.' . $this->consentSignature($state, $returnToInbox);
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

        $query = ['client_id' => $clientId, 'scope' => 'https://graph.microsoft.com/.default',
            'redirect_uri' => $redirect, 'state' => $state];

        return 'https://login.microsoftonline.com/' . $tenant . '/v2.0/adminconsent?'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function validConsentReturn(array $query, bool $returnToInbox = false): bool
    {
        $state = $query['state'] ?? null;
        $tenant = $query['tenant'] ?? null;
        $consent = $query['admin_consent'] ?? null;
        return is_string($state) && preg_match('/^([a-f0-9-]{36}\.([0-9]{10})\.[a-f0-9]{32})\.([a-f0-9]{64})$/D', $state, $parts)
            && (int) $parts[2] >= time() && hash_equals($this->consentSignature($parts[1], $returnToInbox), $parts[3])
            && is_string($consent) && strtolower($consent) === 'true'
            && is_string($tenant) && substr($state, 0, 36) === strtolower($tenant) && !isset($query['error']);
    }

    private function consentSignature(string $state, bool $returnToInbox): string
    {
        return hash_hmac('sha256', $returnToInbox ? $state . '.inbox' : $state, $this->consentKey());
    }

    private function consentKey(): string
    {
        $secret = base64_decode((string) $this->config->get('app.secret_encryption_key', ''), true);
        if (!is_string($secret) || strlen($secret) !== 32) throw new CloudInboxRemoteException('microsoft_not_available');

        return hash_hmac('sha256', 'purchase-cloud-microsoft-admin-consent', $secret, true);
    }

    private function identity(array $entry): ?array
    {
        $clientId = strtolower((string) $this->config->get(self::CONFIG . 'client_id', ''));
        $tenant = strtolower((string) ($entry['tenant_id'] ?? ''));
        $guid = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D';

        return preg_match($guid, $clientId) && preg_match($guid, $tenant)
            ? ['client_id' => $clientId, 'tenant_id' => $tenant] : null;
    }

    private function source(array $entry, array $identity): array
    {
        $source = [
            'provider' => 'sharepoint',
            'drive_id' => (string) ($entry['drive_id'] ?? ''), 'folder' => (string) ($entry['folder'] ?? ''),
            'archive' => (string) ($entry['archive'] ?? ''), 'library_url' => '', 'microsoft_managed' => true,
        ] + array_intersect_key($identity, ['client_id' => true, 'tenant_id' => true]);
        if (!CloudInboxSource::isId($source['folder']) || ($source['archive'] !== '' && !CloudInboxSource::isId($source['archive']))) {
            throw new CloudInboxRemoteException('microsoft_not_available');
        }
        CloudInboxSource::fromConfig(['supplier_id' => 1] + $source);

        return $source;
    }
}
