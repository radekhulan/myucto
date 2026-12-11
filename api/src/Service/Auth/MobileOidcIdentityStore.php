<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\Oidc\ExternalIdentity;
use MyInvoice\Service\OAuth\Pkce;

/**
 * Ověřená identita Googlu nebo Applu, ke které v MyÚčtu není účet.
 *
 *  - `identity`: kód identity z webového toku. Do aplikace jde přes vlastní URL
 *    schéma, proto ho vymění jen ten, kdo zná PKCE verifier k `code_challenge`
 *    z návratové cesty. Platí 180 s a jen jednou.
 *  - `retry`: údaj pro opakované ověření účtu z nativního toku (odpověď jde přes
 *    HTTPS přímo aplikaci). Platí 24 hodin od přihlášení u poskytovatele, každé
 *    použití ho nahradí novým se stejnou platností, takže se přihlášení neprodlužuje.
 *
 * V databázi je jen SHA-256 kódů a údajů, které dostal klient.
 */
final class MobileOidcIdentityStore
{
    public const IDENTITY_TTL = 180;
    public const RETRY_TTL = 86400;
    public const RETRY_ATTEMPTS_PER_HOUR = 30;
    private const APP_ID = '/^[A-Za-z0-9.\-]{1,200}$/D';

    public function __construct(private readonly Connection $db) {}

    /** Kód identity pro webový tok, nebo null mimo Google a Apple či bez platného `code_challenge`. */
    public function issueIdentityCode(ExternalIdentity $identity, ?string $codeChallenge): ?string
    {
        if ($codeChallenge === null || preg_match('/^[A-Za-z0-9_-]{43}$/D', $codeChallenge) !== 1
            || !in_array($identity->provider, MobileOidcAccess::PROVIDERS, true)) {
            return null;
        }
        return $this->insert('identity', $identity, $codeChallenge, '', self::IDENTITY_TTL);
    }

    /**
     * Vymění kód identity za údaje z ní. Jen se správným verifierem, před vypršením
     * a jednou; jinak null bez rozlišení důvodu.
     *
     * @return array{provider:string,email:?string,name:?string}|null
     */
    public function takeIdentity(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $code) !== 1 || !Pkce::isValidVerifier($verifier)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            "DELETE FROM mobile_oidc_unlinked_identities
              WHERE secret_hash = ? AND kind = 'identity' AND code_challenge = ? AND expires_at > UTC_TIMESTAMP(6)
              RETURNING provider, email, display_name"
        );
        $stmt->execute([hash('sha256', $code), Pkce::challenge($verifier)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return ['provider' => (string) $row['provider'], 'email' => $row['email'], 'name' => $row['display_name']];
    }

    public function issueRetryToken(ExternalIdentity $identity, string $appId): string
    {
        return $this->insert('retry', $identity, null, self::appId($appId), self::RETRY_TTL);
    }

    /** ID platného údaje pro opakované ověření (pro strop pokusů), jinak null. */
    public function retryId(#[\SensitiveParameter] string $token): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM mobile_oidc_unlinked_identities
              WHERE secret_hash = ? AND kind = 'retry' AND expires_at > UTC_TIMESTAMP(6)"
        );
        $stmt->execute([hash('sha256', $token)]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int) $id : null;
    }

    /**
     * Spotřebuje údaj pro opakované ověření a nahradí ho novým se stejnou platností.
     * Souběžné požadavky se stejným údajem projde jen jeden. Cizí aplikace, prošlý
     * nebo neznámý údaj vrátí null.
     *
     * @return array{id:int,token:string,identity:ExternalIdentity}|null
     */
    public function claimRetry(#[\SensitiveParameter] string $token, string $appId): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        $pdo = $this->db->pdo();
        $next = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare(
            "UPDATE mobile_oidc_unlinked_identities SET secret_hash = ?
              WHERE secret_hash = ? AND kind = 'retry' AND app_id = ? AND expires_at > UTC_TIMESTAMP(6)"
        );
        $stmt->execute([hash('sha256', $next), hash('sha256', $token), self::appId($appId)]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT id, provider, issuer, subject, email, display_name
            FROM mobile_oidc_unlinked_identities WHERE secret_hash = ?');
        $stmt->execute([hash('sha256', $next)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'token' => $next,
            'identity' => new ExternalIdentity(
                provider: (string) $row['provider'],
                issuer: (string) $row['issuer'],
                tenantId: null,
                subject: (string) $row['subject'],
                email: $row['email'],
                name: $row['display_name'],
            ),
        ];
    }

    public function forget(int $id): void
    {
        $this->db->pdo()->prepare('DELETE FROM mobile_oidc_unlinked_identities WHERE id = ?')->execute([$id]);
    }

    public static function isPrivateEmail(string $provider, ?string $email): bool
    {
        return $provider === 'apple' && $email !== null
            && str_ends_with(mb_strtolower($email), '@privaterelay.appleid.com');
    }

    private function insert(string $kind, ExternalIdentity $identity, ?string $challenge, string $appId, int $ttl): string
    {
        $pdo = $this->db->pdo();
        $pdo->exec('DELETE FROM mobile_oidc_unlinked_identities WHERE expires_at <= UTC_TIMESTAMP(6) LIMIT 100');
        $secret = bin2hex(random_bytes(32));
        $pdo->prepare(
            'INSERT INTO mobile_oidc_unlinked_identities
                (secret_hash, kind, code_challenge, app_id, provider, issuer, subject, email, display_name, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL ' . $ttl . ' SECOND)'
        )->execute([
            hash('sha256', $secret), $kind, $challenge, $appId, $identity->provider, $identity->issuer, $identity->subject,
            self::text($identity->email), self::text($identity->name),
        ]);
        return $secret;
    }

    private static function appId(string $appId): string
    {
        $appId = trim($appId);
        return preg_match(self::APP_ID, $appId) === 1 ? $appId : '';
    }

    private static function text(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : '';
        return $value !== '' ? mb_substr($value, 0, 190) : null;
    }
}
