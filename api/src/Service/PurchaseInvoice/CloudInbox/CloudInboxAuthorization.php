<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use Firebase\JWT\JWT;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use MyInvoice\Service\OAuth\OAuthDeviceAuthorization;
use MyInvoice\Service\OAuth\OAuthProviderConfig;
use MyInvoice\Service\OAuth\OAuthTokenClient;
use MyInvoice\Service\OAuth\OAuthTokenSet;

final class CloudInboxAuthorization
{
    private const GOOGLE_TOKEN = 'https://oauth2.googleapis.com/token';
    private const MICROSOFT_LOGIN = 'https://login.microsoftonline.com/';

    private readonly OAuthTokenClient $oauth;

    public function __construct(private readonly ClientInterface $http, private readonly CloudInboxJournal $journal)
    {
        $this->oauth = new OAuthTokenClient($http);
    }

    public function accessToken(
        CloudInboxSource $source,
        #[\SensitiveParameter] ?array $credentials = null,
        ?\Closure $rotate = null,
    ): string
    {
        if ($source->provider === 'google') return $this->google($source, $credentials);
        if ($source->provider === 'sharepoint' && $source->workLibrary === null) return $this->sharepoint($source, $credentials);

        $refresh = $credentials === null ? $this->journal->refreshToken($source) : ($credentials['refresh_token'] ?? null);
        if ($refresh === null) throw new CloudInboxRemoteException('onedrive_authorization_required');
        $config = $source->workLibrary === null ? self::personalConfig($source->clientId, $source->archiveId !== null)
            : self::workConfig($source->clientId, $source->archiveId !== null, $source->workLibrary);
        $tokens = $this->oauth->refresh($config, $refresh, scope: $config->scope);
        if ($tokens->refreshToken !== null && !hash_equals($refresh, $tokens->refreshToken)) {
            if ($credentials === null) {
                $this->journal->storeRefreshToken($source, $tokens->refreshToken);
            } elseif ($rotate !== null) {
                $rotate($tokens->refreshToken);
            } else {
                throw new CloudInboxRemoteException('credential_rotation_failed');
            }
        }

        return $tokens->accessToken;
    }

    public function startPersonalLogin(CloudInboxSource $source): OAuthDeviceAuthorization
    {
        return $this->oauth->requestDeviceCode(self::personalConfig($source->clientId, $source->archiveId !== null), null);
    }

    public function pollPersonalLogin(CloudInboxSource $source, #[\SensitiveParameter] string $code): OAuthTokenSet
    {
        return $this->oauth->pollDeviceCode(self::personalConfig($source->clientId, $source->archiveId !== null), $code, null);
    }

    public static function personalConfig(string $clientId, bool $write): OAuthProviderConfig
    {
        return self::deviceConfig($clientId, 'consumers', $write ? 'Files.ReadWrite' : 'Files.Read');
    }

    public static function workConfig(string $clientId, bool $write, bool $library, bool $discover = false): OAuthProviderConfig
    {
        $scope = ($write ? 'Files.ReadWrite' : 'Files.Read') . ($library ? '.All' : '');

        return self::deviceConfig($clientId, 'organizations', $scope . ($discover ? ' Sites.Read.All' : ''));
    }

    private static function deviceConfig(string $clientId, string $account, string $scope): OAuthProviderConfig
    {
        $base = self::MICROSOFT_LOGIN . $account . '/oauth2/v2.0/';

        return new OAuthProviderConfig($clientId, $base . 'token',
            deviceAuthorizationUrl: $base . 'devicecode', scope: 'offline_access ' . $scope);
    }

    private function google(CloudInboxSource $source, #[\SensitiveParameter] ?array $credentials): string
    {
        $credential = json_decode($credentials === null ? self::readSecret($source->credentialFile) : ($credentials['credential'] ?? ''), true);
        if (!is_array($credential)) throw new CloudInboxRemoteException('invalid_google_credentials');
        if (($credential['type'] ?? null) === 'authorized_user') {
            $clientId = $credential['client_id'] ?? null;
            $secret = $credential['client_secret'] ?? null;
            $refresh = $credential['refresh_token'] ?? null;
            if (!is_string($clientId) || !is_string($secret) || !is_string($refresh)) {
                throw new CloudInboxRemoteException('invalid_google_credentials');
            }
            $config = new OAuthProviderConfig($clientId, self::GOOGLE_TOKEN, clientSecret: $secret);

            return $this->oauth->refresh($config, $refresh)->accessToken;
        }

        $key = $credential['private_key'] ?? null;
        $email = $credential['client_email'] ?? null;
        if (!is_string($key) || !is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new CloudInboxRemoteException('invalid_google_credentials');
        }
        $now = time();
        $scope = 'https://www.googleapis.com/auth/drive' . ($source->archiveId === null ? '.readonly' : '');
        $assertion = JWT::encode([
            'iss' => $email, 'scope' => $scope, 'aud' => self::GOOGLE_TOKEN, 'iat' => $now, 'exp' => $now + 300,
        ], $key, 'RS256');

        return $this->requestToken(self::GOOGLE_TOKEN, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion]);
    }

    private function sharepoint(CloudInboxSource $source, #[\SensitiveParameter] ?array $credentials): string
    {
        if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $source->clientId)) {
            throw new CloudInboxRemoteException('invalid_sharepoint_client');
        }
        $aud = self::MICROSOFT_LOGIN . $source->tenant . '/oauth2/v2.0/token';
        $cert = $credentials === null ? self::readSecret($source->certificateFile) : ($credentials['certificate'] ?? '');
        $fingerprint = @openssl_x509_fingerprint($cert, 'sha256', true);
        $key = @openssl_pkey_get_private($credentials === null ? self::readSecret($source->credentialFile) : ($credentials['private_key'] ?? ''));
        if (!is_string($fingerprint) || $key === false || !@openssl_x509_check_private_key($cert, $key)) {
            throw new CloudInboxRemoteException('invalid_sharepoint_certificate');
        }

        $now = time();
        $header = ['typ' => 'JWT', 'alg' => 'PS256', 'x5t#S256' => self::base64Url($fingerprint)];
        $claims = ['aud' => $aud, 'iss' => $source->clientId, 'sub' => $source->clientId, 'iat' => $now,
            'nbf' => $now - 5, 'exp' => $now + 300, 'jti' => bin2hex(random_bytes(16))];
        $input = self::base64Url(json_encode($header, JSON_THROW_ON_ERROR)) . '.'
            . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        if (!@openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256, OPENSSL_PKCS1_PSS_PADDING)) {
            throw new CloudInboxRemoteException('sharepoint_signing_failed');
        }

        return $this->requestToken($aud, ['grant_type' => 'client_credentials', 'client_id' => $source->clientId,
            'scope' => 'https://graph.microsoft.com/.default', 'client_assertion' => $input . '.' . self::base64Url($signature),
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer']);
    }

    private function requestToken(string $url, #[\SensitiveParameter] array $form): string
    {
        try {
            $response = $this->http->request('POST', $url, [
                'form_params' => $form, 'http_errors' => false, 'allow_redirects' => false,
                'connect_timeout' => 5, 'timeout' => 15, 'stream' => true,
            ]);
            $body = $response->getBody();
            try {
                $bytes = '';
                while (!$body->eof() && strlen($bytes) <= 65536) {
                    $chunk = $body->read(65537 - strlen($bytes));
                    if ($chunk === '') break;
                    $bytes .= $chunk;
                }
            } finally {
                $body->close();
            }
        } catch (GuzzleException) {
            throw new CloudInboxRemoteException('auth_network_error');
        }

        if ($response->getStatusCode() !== 200) {
            throw new CloudInboxRemoteException('auth_http_' . $response->getStatusCode(), $response->getStatusCode());
        }
        $data = strlen($bytes) <= 65536 ? json_decode($bytes, true) : null;
        $token = $data['access_token'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new CloudInboxRemoteException('invalid_access_token');
        }

        return $token;
    }

    private static function readSecret(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[\\\\/]~D', $path);
        $contents = $isAbsolute && is_file($path) ? @file_get_contents($path, false, null, 0, 65537) : false;
        if ($contents === false || $contents === '' || strlen($contents) > 65536) {
            throw new CloudInboxRemoteException('invalid_credential_file');
        }

        return $contents;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
