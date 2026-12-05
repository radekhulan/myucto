<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

use GuzzleHttp\ClientInterface;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Auth\SecretEncryption;

/**
 * Bankovní napojení přes aplikaci MyÚčta: klíče aplikace u banky drží licenční server
 * (myucto.cz) a firma je nezadává.
 *
 * - Česká spořitelna: `client_secret` instance nemá nikdy. Výměnu kódu i obnovu tokenu
 *   pošle přes {@see tokenUrl()}, `api_key`, `client_id` a návratovou adresu si stáhne.
 * - KB+: certifikát poskytovatele (PFX) a klíč Client Registration instance nemá nikdy.
 *   Software statement vytvoří server ({@see softwareStatementUrl()}), klíče OAuth a ADAA
 *   (případně BATCHDA) si instance stáhne. Registraci, souhlas, tokeny i pohyby pak
 *   instance řeší s bankou přímo.
 *
 * Stažené údaje se ukládají šifrovaně a obnovují po {@see FRESH_TTL}; při výpadku serveru
 * vystačí uložená kopie až {@see STALE_TTL}.
 *
 * Server obslouží jen instanci, kterou vede jako spravovanou: z registru hostovaných instancí,
 * nebo velkou instalaci zapsanou u licence na serveru. Ostatním odmítne i se zapnutým
 * zprostředkováním. Zapnutí ({@see enabled()}): `bank_connectors.<banka>.broker`, jinak
 * `bank_connectors.broker`, jinak `app.managed`. Bez výslovného zapnutí u banky mají
 * přednost klíče provozovatele z cfg (`bank_connectors.csas.platform`).
 */
final class BankBroker
{
    public const CSAS = 'csas';
    public const KB_PLUS = 'kb_plus';

    private const FRESH_TTL = 43200;
    private const STALE_TTL = 30 * 86400;
    private const PATHS = [self::CSAS => 'csas', self::KB_PLUS => 'kb-plus'];

    /** Údaje, které server pro banku vydá; null = nepovinný. */
    private const FIELDS = [
        self::CSAS => ['api_key' => true, 'client_id' => true, 'redirect_uri' => true],
        self::KB_PLUS => ['oauth_api_key' => true, 'adaa_api_key' => true, 'batchda_api_key' => false],
    ];

    /** @var array<string,array<string,string>> */
    private array $memo = [];

    /**
     * @param \Closure():(array{license_key:string,instance_id:string}|null) $identity
     */
    public function __construct(private readonly Config $config, private readonly ClientInterface $http,
        private readonly SecretEncryption $secrets, private readonly \Closure $identity, private readonly ?string $cacheDir = null) {}

    public function enabled(string $provider): bool
    {
        if (!isset(self::PATHS[$provider])) return false;
        $explicit = $this->config->get('bank_connectors.' . $provider . '.broker', null);
        if (is_bool($explicit)) return $explicit;
        $platform = $provider === self::CSAS ? $this->config->get('bank_connectors.csas.platform', null) : null;
        if ($platform !== null && $platform !== []) return false;
        $global = $this->config->get('bank_connectors.broker', null);
        if (is_bool($global)) return $global;
        return filter_var($this->config->get('app.managed', false), FILTER_VALIDATE_BOOL);
    }

    public function tokenUrl(): string
    {
        return $this->serverUrl() . '/api/csas/token';
    }

    public function softwareStatementUrl(): string
    {
        return $this->serverUrl() . '/api/kb-plus/software-statement';
    }

    /**
     * Pošle metadata aplikace licenčnímu serveru, který software statement u KB vytvoří svým
     * certifikátem. Odpověď KB vrací beze změny, zpracuje ji {@see KbPlusRegistrationClient}.
     *
     * @param array<string,mixed> $metadata
     * @param mixed $sink cíl těla odpovědi (Guzzle `sink`)
     */
    public function postSoftwareStatement(#[\SensitiveParameter] array $metadata, mixed $sink): \Psr\Http\Message\ResponseInterface
    {
        return $this->http->request('POST', $this->softwareStatementUrl(), [
            'headers' => ['Accept' => 'text/plain', 'Content-Type' => 'application/json'],
            'body' => json_encode(['metadata' => $metadata] + $this->identity(),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 32),
            'allow_redirects' => false, 'connect_timeout' => 5.0, 'timeout' => 25.0, 'verify' => $this->verifyTls(),
            'http_errors' => false, 'stream' => true, 'sink' => $sink, 'debug' => false,
        ]);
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
            'Instalace nemá licenci, přes kterou by šla banka připojit aplikací MyÚčta.');
        return $identity;
    }

    /** Ověření certifikátu licenčního serveru; vypnout jde jen pro vývojovou doménu (`license.verify_tls`). */
    public function verifyTls(): bool
    {
        return (bool) $this->config->get('license.verify_tls', true);
    }

    /** @return array<string,string> */
    public function credentials(string $provider, string $environment = 'production'): array
    {
        if (!isset(self::PATHS[$provider])) throw new \InvalidArgumentException('Neznámá banka zprostředkování.');
        $memoKey = $provider . ':' . $environment;
        if (isset($this->memo[$memoKey])) return $this->memo[$memoKey];
        $cached = $this->readCache($provider, $environment);
        if ($cached !== null && $cached['fetched_at'] > time() - self::FRESH_TTL) {
            return $this->memo[$memoKey] = $cached['credentials'];
        }
        try {
            $fresh = $this->fetch($provider, $environment);
        } catch (BankConnectorException $e) {
            if ($cached !== null && $cached['fetched_at'] > time() - self::STALE_TTL) return $this->memo[$memoKey] = $cached['credentials'];
            throw $e;
        }
        $this->writeCache($provider, $environment, $fresh);
        return $this->memo[$memoKey] = $fresh;
    }

    /** @return array<string,string> */
    private function fetch(string $provider, string $environment): array
    {
        try {
            $response = $this->http->request('POST', $this->serverUrl() . '/api/' . self::PATHS[$provider] . '/credentials', [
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
                'Licenční server MyÚčta připojení banky neposkytl.', false, $response->getStatusCode());
        }
        $credentials = self::validCredentials($provider, $data);
        if ($credentials === null) throw new BankConnectorException(BankConnectorException::INVALID_RESPONSE,
            'Neplatná odpověď licenčního serveru MyÚčta.');
        return $credentials;
    }

    /** @return array<string,string>|null */
    private static function validCredentials(string $provider, mixed $data): ?array
    {
        if (!is_array($data)) return null;
        $out = [];
        foreach (self::FIELDS[$provider] as $key => $required) {
            $value = $data[$key] ?? '';
            if (!is_string($value) || strlen($value) > 16384 || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
            if ($required && $value === '') return null;
            $out[$key] = $value;
        }
        if (isset($out['redirect_uri'])) {
            $parts = parse_url($out['redirect_uri']);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user'])
                || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) return null;
        }
        return $out;
    }

    /** @return array{fetched_at:int,credentials:array<string,string>}|null */
    private function readCache(string $provider, string $environment): ?array
    {
        $file = $this->file($provider);
        if (!is_file($file)) return null;
        try {
            $data = json_decode($this->secrets->decryptFor((string) file_get_contents($file), self::context($provider)), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        $entry = is_array($data) ? ($data[$environment] ?? null) : null;
        $credentials = self::validCredentials($provider, $entry['credentials'] ?? null);
        if ($credentials === null || !is_int($entry['fetched_at'] ?? null)) return null;
        return ['fetched_at' => $entry['fetched_at'], 'credentials' => $credentials];
    }

    /** @param array<string,string> $credentials */
    private function writeCache(string $provider, string $environment, array $credentials): void
    {
        $file = $this->file($provider);
        try {
            $data = [];
            if (is_file($file)) {
                $data = json_decode($this->secrets->decryptFor((string) file_get_contents($file), self::context($provider)), true, 8) ?: [];
            }
            $data[$environment] = ['fetched_at' => time(), 'credentials' => $credentials];
            $dir = dirname($file);
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $this->secrets->encryptFor(json_encode($data, JSON_THROW_ON_ERROR), self::context($provider))) === false
                || !@rename($tmp, $file)) {
                @unlink($tmp);
            }
        } catch (\Throwable) {
            // Uložená kopie je jen pojistka pro výpadek serveru; bez ní se údaje stáhnou znovu.
        }
    }

    private static function context(string $provider): string
    {
        return 'bank-broker:' . $provider . ':credentials';
    }

    private function file(string $provider): string
    {
        return ($this->cacheDir ?? RuntimePaths::storage('bank')) . '/broker-' . $provider . '.enc';
    }

    private function serverUrl(): string
    {
        return rtrim((string) $this->config->get('license.server_url', 'https://myucto.cz'), '/');
    }
}
