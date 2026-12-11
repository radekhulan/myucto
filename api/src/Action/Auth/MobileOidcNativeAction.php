<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Action\Auth\Tokens\CreateTokenAction;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\RateLimitMiddleware;
use MyInvoice\Security\UserRoleProfile;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\ApiTokenStepUpPolicy;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\Auth\MobileOidcAccess;
use MyInvoice\Service\Auth\MobileOidcIdentityStore;
use MyInvoice\Service\Auth\MobileOidcNativeStore;
use MyInvoice\Service\Auth\Oidc\ExternalIdentity;
use MyInvoice\Service\Auth\Oidc\IdTokenVerifier;
use MyInvoice\Service\Auth\Oidc\OidcException;
use MyInvoice\Service\Auth\Oidc\OidcLoginService;
use MyInvoice\Service\Auth\Oidc\OidcProviderRegistry;
use MyInvoice\Service\Auth\ReauthException;
use MyInvoice\Service\Auth\SensitiveOperationReauth;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\License\LicenseSeatLimitExceeded;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Nativní přihlášení v mobilní aplikaci (Google přes Credential Manager na Androidu,
 * Sign in with Apple na iOS) bez systémového prohlížeče.
 *
 *  1. `nonce`  jednorázové nonce pro poskytovatele,
 *  2. `native` ověří id_token z aplikace, spáruje identitu jako webový tok a vrátí
 *              krátkodobou jednorázovou autorizaci s nabídkou firem,
 *  3. `token`  výběr firmy, dodatečné ověření (TOTP, heslo) a vydání API tokenu.
 *
 * Kontroly jsou stejné jako u webového toku ({@see MobileOidcAccess}), místo cookie
 * sezení drží rozpracované přihlášení autorizace v databázi.
 */
final class MobileOidcNativeAction
{
    private const AUDIT_PURPOSE = 'mobile_oidc.native';

    public function __construct(
        private readonly Connection $db,
        private readonly MobileOidcAccess $access,
        private readonly MobileOidcNativeStore $store,
        private readonly OidcProviderRegistry $providers,
        private readonly IdTokenVerifier $verifier,
        private readonly OidcLoginService $oidc,
        private readonly LoginPolicyService $loginPolicy,
        private readonly ApiTokenStepUpPolicy $verification,
        private readonly SensitiveOperationReauth $reauth,
        private readonly UserRoleProfile $roleProfile,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
        private readonly Config $config,
        private readonly RateLimitMiddleware $rateLimit,
        private readonly MobileOidcIdentityStore $unlinked,
    ) {}

    /** POST /api/public/mobile-auth/nonce */
    public function nonce(Request $request, Response $response): Response
    {
        $provider = $this->nativeProvider($request, (array) ($request->getParsedBody() ?? []));
        if ($provider === null) {
            return $this->unavailable($response);
        }
        if (!$this->loginPolicy->authMethodAllowed('oidc:' . $provider)) {
            return self::error($response, 'sign_in_method_not_allowed');
        }
        return Json::ok($response, [
            'nonce' => $this->store->issueNonce($provider),
            'expires_in' => MobileOidcNativeStore::NONCE_TTL,
        ], 201);
    }

    /** POST /api/public/mobile-auth/native */
    public function native(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $provider = $this->nativeProvider($request, $body);
        $settings = $provider !== null ? $this->providers->get($provider) : null;
        if ($provider === null || $settings === null) {
            return $this->unavailable($response);
        }
        if (!$this->loginPolicy->authMethodAllowed('oidc:' . $provider)) {
            return self::error($response, 'sign_in_method_not_allowed');
        }
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $userAgent = $request->getHeaderLine('User-Agent');

        $audiences = $this->access->nativeAudiences($provider);
        $appId = self::field($body, 'app_id');
        if ($provider === 'apple' && $appId !== '') {
            if (!in_array($appId, $audiences, true)) {
                return $this->rejected($response, $provider, 'id_token_invalid', $ip, $userAgent);
            }
            $audiences = [$appId];
        }
        $nonce = self::field($body, 'nonce');
        if (!$this->store->consumeNonce($nonce, $provider)) {
            return $this->rejected($response, $provider, 'nonce_invalid', $ip, $userAgent);
        }
        // Apple do tokenu zapisuje to, co mu aplikace předala: SHA-256 nonce v hex.
        $expected = $provider === 'apple' ? hash('sha256', $nonce) : $nonce;
        try {
            $identity = $this->verifier->verifyNative($settings, self::field($body, 'id_token'), $audiences, $expected,
                $this->access->nativeAuthorizedParties($provider));
        } catch (OidcException $e) {
            $code = match ($e->errorCode) {
                OidcException::FLOW_INVALID => 'nonce_invalid',
                OidcException::DOMAIN_NOT_ALLOWED => 'sign_in_method_not_allowed',
                default => 'id_token_invalid',
            };
            return $this->rejected($response, $provider, $code, $ip, $userAgent);
        }
        $identity = $this->withAppleName($identity, self::field($body, 'full_name'));

        try {
            [$user, $identityId] = $this->oidc->resolveNativeLogin($settings, $identity, $ip, $userAgent);
        } catch (OidcException $e) {
            if ($e->errorCode === OidcException::IDENTITY_MISMATCH) {
                return self::error($response, 'sign_in_method_not_allowed');
            }
            // Aplikace může účet znovu ověřit bez nového okna poskytovatele (native/retry).
            return self::error($response, 'account_not_found', [
                'retry_token' => $this->unlinked->issueRetryToken($identity, self::field($body, 'app_id')),
            ]);
        }
        return $this->authorization($request, $response, $provider, $user, $identityId, $ip, $userAgent);
    }

    /**
     * POST /api/public/mobile-auth/native/retry
     *
     * Opakované ověření identity, ke které při `native` nebyl účet. Identita se spáruje
     * znovu stejně jako u `native` (podle `sub`, případně ověřeného e-mailu). Údaj je
     * jednorázový: účet pořád chybí = `account_not_found` s novým údajem se stejnou
     * platností (24 hodin od přihlášení u poskytovatele, neprodlužuje se), jakýkoli
     * jiný výsledek ho spotřebuje. Token se vydá až přes `native/token` se stejným
     * dodatečným ověřením jako po `native`.
     */
    public function retry(Request $request, Response $response): Response
    {
        if (!$this->access->instanceEnabled($request)) {
            return $this->unavailable($response);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $userAgent = $request->getHeaderLine('User-Agent');
        $token = self::field($body, 'retry_token');

        $id = $this->unlinked->retryId($token);
        if ($id === null) {
            return $this->retryExpired($response, $ip, $userAgent);
        }
        $retryAfter = $this->rateLimit->consume('rl:mobile-retry:' . $id, MobileOidcIdentityStore::RETRY_ATTEMPTS_PER_HOUR, 3600);
        if ($retryAfter !== null) {
            return Json::error($response, 'rate_limited', 'Příliš mnoho pokusů. Zkuste to později.', 429)
                ->withHeader('Retry-After', (string) $retryAfter);
        }
        $claim = $this->unlinked->claimRetry($token, self::field($body, 'app_id'));
        if ($claim === null) {
            return $this->retryExpired($response, $ip, $userAgent);
        }
        $identity = $claim['identity'];
        $provider = $identity->provider;
        $settings = $this->providers->get($provider);
        if ($settings === null || !$this->access->nativeConfigured($request, $provider)) {
            $this->unlinked->forget($claim['id']);
            return $this->unavailable($response);
        }
        if (!$this->loginPolicy->authMethodAllowed('oidc:' . $provider)) {
            $this->unlinked->forget($claim['id']);
            return self::error($response, 'sign_in_method_not_allowed');
        }
        try {
            [$user, $identityId] = $this->oidc->resolveNativeLogin($settings, $identity, $ip, $userAgent, 'mobile_native_retry');
        } catch (OidcException $e) {
            if ($e->errorCode === OidcException::IDENTITY_MISMATCH) {
                $this->unlinked->forget($claim['id']);
                return self::error($response, 'sign_in_method_not_allowed');
            }
            return self::error($response, 'account_not_found', ['retry_token' => $claim['token']]);
        }
        $this->unlinked->forget($claim['id']);
        return $this->authorization($request, $response, $provider, $user, $identityId, $ip, $userAgent);
    }

    /**
     * Spárovaný účet: nabídka firem, dodatečné ověření a krátkodobá autorizace pro `native/token`.
     *
     * @param array<string,mixed> $user
     */
    private function authorization(Request $request, Response $response, string $provider, array $user, int $identityId, string $ip, string $userAgent): Response
    {
        $userId = (int) $user['id'];

        ['choices' => $choices, 'license_ended' => $licenseEnded] = $this->access->companies($this->asUser($request, $user), $userId);
        if ($choices === []) {
            return self::error($response, $licenseEnded ? 'myeet_license_expired' : 'mobile_company_unavailable');
        }
        $stmt = $this->db->pdo()->prepare('SELECT totp_enabled, totp_secret FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$userId]);
        $account = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($account === false) {
            return self::error($response, 'account_not_found');
        }
        ['methods' => $methods, 'refusal' => $refusal] = $this->access->nativeMethods($userId, $account);
        if ($refusal !== null) {
            return $this->refused($response, $userId, $provider, $refusal, $methods, $ip, $userAgent);
        }

        $companies = [];
        foreach ($choices as $id => $name) {
            $companies[] = ['id' => $id, 'name' => $name];
        }
        return Json::ok($response, [
            'authorization' => $this->store->startAuthorization($userId, $identityId, $provider),
            'expires_in' => MobileOidcNativeStore::AUTHORIZATION_TTL,
            'email' => (string) $user['email'],
            'companies' => $companies,
            'methods' => $methods,
        ])->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** POST /api/public/mobile-auth/native/token */
    public function token(Request $request, Response $response): Response
    {
        if (!$this->access->instanceEnabled($request)) {
            return $this->unavailable($response);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $device = trim(self::field($body, 'device_name'));
        if ($device === '' || mb_strlen($device) > 100) {
            return Json::error($response, 'invalid_request', 'Zadejte název zařízení (nejvýš 100 znaků).', 400);
        }
        $supplier = filter_var($body['supplier_id'] ?? null, FILTER_VALIDATE_INT);

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $grant = $this->store->lockAuthorization($pdo, self::field($body, 'authorization'));
            if ($grant === null) {
                return self::error($response, 'mobile_authorization_expired');
            }
            if ($grant['used_at'] !== null) {
                return self::error($response, 'mobile_authorization_used');
            }
            if ((int) $grant['expired'] === 1) {
                return self::error($response, 'mobile_authorization_expired');
            }
            $provider = (string) $grant['provider'];
            $required = $this->loginPolicy->requiredProvider();
            if (!$this->access->nativeConfigured($request, $provider)
                || !$this->loginPolicy->authMethodAllowed('oidc:' . $provider)
                || ($required !== null && $required !== $provider)) {
                return self::error($response, 'sign_in_method_not_allowed');
            }
            $stmt = $pdo->prepare(
                'SELECT u.id, u.email, u.totp_enabled, u.totp_secret, r.role_type
                   FROM users u
                   JOIN roles r ON r.id = u.role_id AND r.is_active = 1
                   JOIN user_external_identities i ON i.id = ? AND i.user_id = u.id AND i.provider = ?
                  WHERE u.id = ? AND u.is_active = 1
                  FOR UPDATE'
            );
            $stmt->execute([(int) $grant['external_identity_id'], $provider, (int) $grant['user_id']]);
            $account = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($account === false) {
                return self::error($response, 'mobile_authorization_expired');
            }
            $userId = (int) $account['id'];

            ['choices' => $choices, 'license_ended' => $licenseEnded] = $this->access->companies($this->asUser($request, $account), $userId);
            if ($choices === []) {
                return self::error($response, $licenseEnded ? 'myeet_license_expired' : 'mobile_company_unavailable');
            }
            if (!is_int($supplier) || !isset($choices[$supplier])) {
                return self::error($response, 'mobile_company_invalid');
            }

            ['methods' => $methods, 'refusal' => $refusal] = $this->access->nativeMethods($userId, $account);
            if ($refusal !== null) {
                return $this->refused($response, $userId, $provider, $refusal, $methods,
                    $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
            }
            $verified = null;
            if ($methods !== []) {
                $totp = self::field($body, 'totp_code');
                $password = self::field($body, 'password');
                // Stropy neúspěchů účtu sdílené s výměnou hesla za token: brzdí hádání
                // rozložené přes mnoho IP, na které limit na IP ani zámek nedosáhnou.
                $failureBuckets = PasswordTokenAction::failureBuckets($this->config, (string) $account['email']);
                $retryAfter = null;
                foreach ($failureBuckets as [$key, $limit, $window]) {
                    $retryAfter ??= $this->rateLimit->blockedFor($key, $limit, $window);
                }
                if ($retryAfter !== null) {
                    return Json::error($response, 'rate_limited', 'Příliš mnoho neúspěšných pokusů. Zkuste to později.', 429)
                        ->withHeader('Retry-After', (string) $retryAfter);
                }
                try {
                    if ($totp !== '' && in_array('totp', $methods, true)) {
                        $this->verification->verifyTotp($userId, (string) $account['totp_secret'], $totp);
                        $verified = 'totp';
                    } elseif ($password !== '' && in_array('password', $methods, true)) {
                        $this->reauth->verifyPasswordWithoutSession($request, $userId, ['password' => $password, 'totp_code' => $totp],
                            self::AUDIT_PURPOSE, 'mobile_oidc.reauth_failed');
                        $verified = 'password';
                    } else {
                        return self::error($response, 'step_up_required', ['methods' => $methods]);
                    }
                } catch (ReauthException $e) {
                    // Počítadla pokusů (BruteForceGuard i autorizace) musí přežít odpověď.
                    $this->store->recordFailure($pdo, (string) $grant['id_hash']);
                    if ($e->httpStatus !== 429 && $e->httpStatus < 500) {
                        foreach ($failureBuckets as [$key, $limit, $window]) {
                            $this->rateLimit->consume($key, $limit, $window);
                        }
                    }
                    $pdo->commit();
                    return $e->httpStatus === 429 || $e->httpStatus >= 500
                        ? Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus)
                        : self::error($response, 'step_up_proof_invalid', ['methods' => $methods]);
                }
            }

            $stmt = $pdo->prepare('SELECT COALESCE(m.role_id, u.role_id) FROM user_suppliers m
                JOIN users u ON u.id = m.user_id WHERE m.user_id = ? AND m.supplier_id = ?');
            $stmt->execute([$userId, $supplier]);
            $effectiveRole = $stmt->fetchColumn();
            if ($effectiveRole === false || !$this->access->grantRoleAllowed((int) $effectiveRole, (string) $account['role_type'])) {
                return self::error($response, 'mobile_company_invalid');
            }
            $retryAfter = $this->rateLimit->consume('rl:pat:user:' . $userId,
                max(1, (int) $this->config->get('rate_limits.token_create_per_hour', 10)), 3600);
            if ($retryAfter !== null) {
                return Json::error($response, 'rate_limited', 'Příliš mnoho nových tokenů. Zkuste to později.', 429)
                    ->withHeader('Retry-After', (string) $retryAfter);
            }
            $token = $this->access->issueToken($pdo, [
                'user_id' => $userId,
                'supplier_id' => $supplier,
                'provider' => $provider,
                'external_identity_id' => (int) $grant['external_identity_id'],
            ], $device);
            $this->store->markUsed($pdo, (string) $grant['id_hash'], $verified);
            $pdo->commit();
            return Json::ok($response, ['token' => $token], 201);
        } catch (LicenseSeatLimitExceeded) {
            return CreateTokenAction::seatLimitError($response);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** Poskytovatel z těla požadavku, je-li pro něj nativní přihlášení nastavené. */
    private function nativeProvider(Request $request, array $body): ?string
    {
        $provider = self::field($body, 'provider');
        return $this->access->nativeConfigured($request, $provider) ? $provider : null;
    }

    /**
     * Uživatel pro kontrolu firem a oprávnění ve stejném tvaru, jaký nese požadavek
     * ze sezení. Případný Bearer token se zahodí, aby nezúžil ani nerozšířil výběr.
     *
     * @param array<string,mixed> $user
     */
    private function asUser(Request $request, array $user): Request
    {
        return $request
            ->withoutAttribute(AuthMiddleware::ATTR_API_TOKEN)
            ->withAttribute(AuthMiddleware::ATTR_USER, $this->roleProfile->enrich([
                'id' => (int) $user['id'],
                'email' => (string) $user['email'],
                'is_active' => true,
            ]));
    }

    /** Apple pošle jméno jen aplikaci a jen při prvním přihlášení; slouží jen pro přehled propojení. */
    private function withAppleName(ExternalIdentity $identity, string $fullName): ExternalIdentity
    {
        $fullName = trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $fullName) ?? '');
        if ($identity->provider !== 'apple' || $identity->name !== null || $fullName === '') {
            return $identity;
        }
        return new ExternalIdentity(
            provider: $identity->provider,
            issuer: $identity->issuer,
            tenantId: $identity->tenantId,
            subject: $identity->subject,
            email: $identity->email,
            name: mb_substr($fullName, 0, 190),
            isGuest: $identity->isGuest,
            authTime: $identity->authTime,
            alternateEmails: $identity->alternateEmails,
        );
    }

    private function rejected(Response $response, string $provider, string $code, string $ip, string $userAgent): Response
    {
        $this->activity->log('auth.login_failed', null, null, null, [
            'login_method' => 'oidc:' . $provider,
            'purpose' => 'mobile_native',
            'reason' => $code,
        ], $ip, $userAgent);
        return self::error($response, $code);
    }

    /**
     * Účet, jehož druhý faktor aplikace nativně neověří: přihlášení dokončí webový tok.
     *
     * @param list<string> $methods
     */
    private function refused(Response $response, int $userId, string $provider, string $code, array $methods, string $ip, string $userAgent): Response
    {
        $this->activity->log('auth.login_failed', $userId, 'user', $userId, [
            'login_method' => 'oidc:' . $provider,
            'purpose' => 'mobile_native',
            'reason' => $code,
        ], $ip, $userAgent);
        return self::error($response, $code, $methods !== [] ? ['methods' => $methods] : []);
    }

    private function retryExpired(Response $response, string $ip, string $userAgent): Response
    {
        $this->activity->log('auth.login_failed', null, null, null, [
            'purpose' => 'mobile_native_retry',
            'reason' => 'mobile_retry_expired',
        ], $ip, $userAgent);
        return self::error($response, 'mobile_retry_expired');
    }

    private function unavailable(Response $response): Response
    {
        return self::error($response, 'mobile_sign_in_unavailable');
    }

    /** @param array<string,mixed> $extra */
    private static function error(Response $response, string $code, array $extra = []): Response
    {
        [$status, $message] = match ($code) {
            'mobile_sign_in_unavailable' => [404, MobileOidcAction::UNAVAILABLE],
            'id_token_invalid' => [400, 'Přihlášení u poskytovatele se nepodařilo ověřit. Zkuste to znovu.'],
            'nonce_invalid' => [400, 'Přihlášení vypršelo. Zkuste to znovu.'],
            'account_not_found' => [404, 'Tento účet ještě nebyl aktivován. Kontaktujte prosím podporu MyÚčto.'],
            'sign_in_method_not_allowed' => [403, 'Tímto způsobem se k účtu přihlásit nelze.'],
            'myeet_license_expired' => [402, MobileOidcAction::LICENSE_EXPIRED],
            'mobile_company_unavailable' => [403, MobileOidcAction::COMPANY_UNAVAILABLE],
            'mobile_company_invalid' => [400, 'Vyberte firmu ze seznamu.'],
            'mfa_setup_required' => [403, 'Instalace vyžaduje dvoufázové ověření. Přihlaste se přes prohlížeč a nastavte si ho.'],
            'second_factor_unsupported' => [403, 'Účet se ověřuje způsobem, který přihlášení v aplikaci nepodporuje. Přihlaste se přes prohlížeč.'],
            'step_up_required' => [403, 'Potvrďte přihlášení dalším ověřením.'],
            'step_up_proof_invalid' => [400, 'Ověření se nepodařilo. Zkontrolujte kód a zkuste to znovu.'],
            'mobile_authorization_used' => [409, 'Přihlášení už bylo použito. Začněte znovu.'],
            'mobile_authorization_expired' => [410, 'Přihlášení vypršelo. Začněte znovu.'],
            'mobile_retry_expired' => [410, 'Ověření vypršelo. Přihlaste se znovu.'],
            default => throw new \LogicException('Neznámý kód chyby.'),
        };
        return Json::error($response, $code, $message, $status, $extra)->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** @param array<string,mixed> $data */
    private static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }
}
