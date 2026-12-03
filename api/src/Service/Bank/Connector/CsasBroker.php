<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

use GuzzleHttp\ClientInterface;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Auth\SecretEncryption;

/**
 * Česká spořitelna přes aplikaci MyÚčta pro spravované instance (`app.managed`).
 *
 * Klíče aplikace drží licenční server (myucto.cz). `client_secret` instance nemá
 * nikdy: výměnu kódu i obnovu tokenu pošle přes {@see tokenUrl()} a server ho doplní.
 * `api_key`, `client_id` a návratovou adresu si stáhne ({@see credentials()}) a účty
 * i platby pak volá přímo z vlastní domény. Uloží si je šifrovaně a obnovuje po
 * {@see FRESH_TTL}; při výpadku serveru vystačí uložená kopie až {@see STALE_TTL}.
 *
 * Server údaje vydá jen instanci, kterou vede v registru spravovaných instancí.
 * Self-hosted instalace dostane odmítnutí i s `app.managed`, proto zde žádná další
 * pojistka není. Klíče z `bank_connectors.csas.platform` mají přednost (instalace,
 * kterým je dodáváme do cfg), `bank_connectors.csas.broker = false` zprostředkování vypne.
 */
final class CsasBroker
{
    private const FRESH_TTL = 43200;
    private const STALE_TTL = 30 * 86400;
    private const CACHE_CONTEXT = 'bank-csas-broker:credentials';

    /** @var array<string,array{api_key:string,client_id:string,redirect_uri:string}> */
    private array $memo = [];

    /**
     * @param \Closure():(array{license_key:string,instance_id:string}|null) $identity
     */
    public function __construct(private readonly Config $config, private readonly ClientInterface $http,
        private readonly SecretEncryption $secrets, private readonly \Closure $identity, private readonly ?string $cacheFile = null) {}

    public function enabled(): bool
    {
        if (!filter_var($this->config->get('app.managed', false), FILTER_VALIDATE_BOOL)) return false;
        if ($this->config->get('bank_connectors.csas.broker', true) === false) return false;
        $platform = $this->config->get('bank_connectors.csas.platform', null);
        return $platform === null || $platform === [];
    }

    public function tokenUrl(): string
    {
        return $this->serverUrl() . '/api/csas/token';
    }

    /**
     * Identita instance pro licenční server; přidává se ke každému požadavku na něj.
     *
     * @return array{license_key:string,instance_id:string}
     */
    public function identity(): array
    {
        $identity = ($this->identity)();
        if (!is_array($identity)) throw new BankConnectorException(BankConnectorException::REMOTE_UNAVAILABLE,
            'Instalace nemá licenci, přes kterou by šla Česká spořitelna připojit.');
        return $identity;
    }

    /**
     * @return array{api_key:string,client_id:string,redirect_uri:string}
     */
    public function credentials(string $environment): array
    {
        if (isset($this->memo[$environment])) return $this->memo[$environment];
        $cached = $this->readCache($environment);
        if ($cached !== null && $cached['fetched_at'] > time() - self::FRESH_TTL) {
            return $this->memo[$environment] = $cached['credentials'];
        }
        try {
            $fresh = $this->fetch($environment);
        } catch (BankConnectorException $e) {
            if ($cached !== null && $cached['fetched_at'] > time() - self::STALE_TTL) return $this->memo[$environment] = $cached['credentials'];
            throw $e;
        }
        $this->writeCache($environment, $fresh);
        return $this->memo[$environment] = $fresh;
    }

    /** @return array{api_key:string,client_id:string,redirect_uri:string} */
    private function fetch(string $environment): array
    {
        try {
            $response = $this->http->request('POST', $this->serverUrl() . '/api/csas/credentials', [
                'json' => $this->identity() + ['environment' => $environment],
                'headers' => ['Accept' => 'application/json'], 'allow_redirects' => false, 'http_errors' => false,
                'connect_timeout' => 5, 'timeout' => 10, 'verify' => $this->verifyTls(),
            ]);
        } catch (\Throwable) {
            throw new BankConnectorException(BankConnectorException::REMOTE_UNAVAILABLE, 'Licenční server MyÚčta není dostupný.');
        }
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data) || ($data['ok'] ?? false) !== true
            || ($data['environment'] ?? null) !== $environment) {
            throw new BankConnectorException(BankConnectorException::REMOTE_HTTP_ERROR,
                'Licenční server MyÚčta připojení České spořitelny neposkytl.', false, $response->getStatusCode());
        }
        $credentials = self::validCredentials($data);
        if ($credentials === null) throw new BankConnectorException(BankConnectorException::INVALID_RESPONSE,
            'Neplatná odpověď licenčního serveru MyÚčta.');
        return $credentials;
    }

    /** @return array{api_key:string,client_id:string,redirect_uri:string}|null */
    private static function validCredentials(mixed $data): ?array
    {
        if (!is_array($data)) return null;
        $out = [];
        foreach (['api_key', 'client_id', 'redirect_uri'] as $key) {
            $value = $data[$key] ?? null;
            if (!is_string($value) || $value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
            $out[$key] = $value;
        }
        $parts = parse_url($out['redirect_uri']);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) return null;
        return $out;
    }

    /** @return array{fetched_at:int,credentials:array{api_key:string,client_id:string,redirect_uri:string}}|null */
    private function readCache(string $environment): ?array
    {
        $file = $this->file();
        if (!is_file($file)) return null;
        try {
            $data = json_decode($this->secrets->decryptFor((string) file_get_contents($file), self::CACHE_CONTEXT), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        $entry = is_array($data) ? ($data[$environment] ?? null) : null;
        $credentials = self::validCredentials($entry['credentials'] ?? null);
        if ($credentials === null || !is_int($entry['fetched_at'] ?? null)) return null;
        return ['fetched_at' => $entry['fetched_at'], 'credentials' => $credentials];
    }

    /** @param array{api_key:string,client_id:string,redirect_uri:string} $credentials */
    private function writeCache(string $environment, array $credentials): void
    {
        $file = $this->file();
        try {
            $data = [];
            if (is_file($file)) {
                $data = json_decode($this->secrets->decryptFor((string) file_get_contents($file), self::CACHE_CONTEXT), true, 8) ?: [];
            }
            $data[$environment] = ['fetched_at' => time(), 'credentials' => $credentials];
            $dir = dirname($file);
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $this->secrets->encryptFor(json_encode($data, JSON_THROW_ON_ERROR), self::CACHE_CONTEXT)) === false
                || !@rename($tmp, $file)) {
                @unlink($tmp);
            }
        } catch (\Throwable) {
            // Uložená kopie je jen pojistka pro výpadek serveru; bez ní se údaje stáhnou znovu.
        }
    }

    /** Ověření certifikátu licenčního serveru; vypnout jde jen pro vývojovou doménu (`license.verify_tls`). */
    public function verifyTls(): bool
    {
        return (bool) $this->config->get('license.verify_tls', true);
    }

    private function file(): string
    {
        return $this->cacheFile ?? RuntimePaths::storage('bank/csas-broker.enc');
    }

    private function serverUrl(): string
    {
        return rtrim((string) $this->config->get('license.server_url', 'https://myucto.cz'), '/');
    }
}
