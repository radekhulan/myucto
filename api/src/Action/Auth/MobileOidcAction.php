<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Action\Auth\Tokens\CreateTokenAction;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PasskeyCredentialRepository;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\PermissionChecker;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\MfaStepUpService;
use MyInvoice\Service\Auth\Oidc\OidcProviderRegistry;
use MyInvoice\Service\Auth\OneTimeTokenException;
use MyInvoice\Service\Auth\ReauthException;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\SensitiveOperationReauth;
use MyInvoice\Service\Auth\SessionLockService;
use MyInvoice\Service\Auth\StepUpOperationException;
use MyInvoice\Service\License\LicenseSeatLimitExceeded;
use MyInvoice\Service\OAuth\Pkce;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MobileOidcAction
{
    private const INSTANCE = 'https://eet.myucto.online';
    private const REDIRECTS = ['myucto://oauth/callback', 'myucto-dev://oauth/callback'];

    public function __construct(
        private readonly Config $config,
        private readonly Connection $db,
        private readonly OidcProviderRegistry $providers,
        private readonly UserSupplierRepository $memberships,
        private readonly SupplierAccessResolver $supplierAccess,
        private readonly PermissionResolver $roles,
        private readonly PermissionChecker $permissions,
        private readonly ApiTokenService $tokens,
        private readonly LoginPolicyService $loginPolicy,
        private readonly MfaPolicyService $mfaPolicy,
        private readonly PasskeyCredentialRepository $passkeys,
        private readonly MfaStepUpService $stepUp,
        private readonly SensitiveOperationReauth $reauth,
        private readonly SecurityClock $securityClock,
        private readonly SessionLockService $sessionLocks,
    ) {}

    public function providers(Request $request, Response $response): Response
    {
        return Json::ok($response, ['providers' => $this->availableProviders($request)]);
    }

    public function authorize(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Referrer-Policy', 'no-referrer');
        $isPost = $request->getMethod() === 'POST';
        $params = $isPost ? (array) $request->getParsedBody() : $request->getQueryParams();
        $provider = $this->field($params, 'provider');
        $state = $this->field($params, 'state');
        $challenge = $this->field($params, 'code_challenge');
        $redirect = $this->field($params, 'redirect_uri');
        if (!in_array($provider, $this->availableProviders($request), true) || !in_array($redirect, self::REDIRECTS, true)
            || preg_match('/^[a-f0-9]{64}$/D', $state) !== 1 || preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) !== 1) {
            return Json::error($response, 'mobile_authorization_invalid', 'Připojení aplikace vypršelo. Začněte znovu v aplikaci.');
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $session = (array) $request->getAttribute(AuthMiddleware::ATTR_SESSION, []);
        $userId = (int) ($user['id'] ?? 0);
        $identity = (int) ($session['external_identity_id'] ?? 0);
        $sessionToken = (string) $request->getAttribute(AuthMiddleware::ATTR_TOKEN, '');
        if (!RequestAuthorization::isSessionAuth($request) || $sessionToken === '' || $userId <= 0 || $identity <= 0
            || ($session['auth_method'] ?? null) !== 'oidc:' . $provider || (int) ($session['created_at'] ?? 0) < time() - 600) {
            return Json::error($response, 'mobile_session_required', 'Ověřte se znovu stejným poskytovatelem z mobilní aplikace.', 403);
        }

        $choices = [];
        foreach ($this->memberships->listForUser($userId) as $company) {
            $supplier = $company['supplier_id'];
            $scoped = $request->withoutHeader('X-Supplier-Id')->withQueryParams(['supplier_id' => $supplier]);
            $access = $this->supplierAccess->resolve($scoped);
            $role = $this->roles->resolve($scoped);
            if (!$access->denied && $access->supplierId === $supplier && !$role->isClientType()
                && $this->permissions->allows($role, 'profile.tokens', AccessLevel::WRITE)) {
                $choices[$supplier] = [
                    'id' => $supplier,
                    'name' => $company['name'],
                    'operation' => MfaStepUpService::mobileAuthorizationOperation($provider, $state, $challenge, $redirect, $supplier),
                ];
            }
        }
        if ($choices === []) {
            return Json::error($response, 'mobile_company_unavailable', 'Účet nemá přístup k firmě, kterou lze připojit do mobilní aplikace.', 403);
        }

        $methods = $this->authorizationMethods($userId);
        if (!$isPost) {
            if (!str_contains($request->getHeaderLine('Accept'), 'application/json')) {
                $target = '/api/auth/mobile/authorize?' . http_build_query([
                    'provider' => $provider, 'state' => $state, 'code_challenge' => $challenge, 'redirect_uri' => $redirect,
                ], '', '&', PHP_QUERY_RFC3986);
                return $response->withStatus(303)->withHeader('Cache-Control', 'no-store')
                    ->withHeader('Location', '/oauth/continue?target=' . rawurlencode($target));
            }
            return Json::ok($response, [
                'email' => (string) ($user['email'] ?? ''),
                'companies' => array_values($choices),
                'methods' => $methods,
            ]);
        }

        $supplier = filter_var($params['supplier_id'] ?? null, FILTER_VALIDATE_INT);
        if (!isset($choices[$supplier])) {
            return Json::error($response, 'mobile_company_invalid', 'Vyberte firmu ze seznamu.');
        }
        $operation = $choices[$supplier]['operation'];
        $proofToken = $this->field($params, 'step_up_token');
        if ($proofToken === '') {
            $password = $this->field($params, 'password');
            if (!in_array('password', $methods, true) || $password === '') {
                return Json::error($response, 'step_up_required', 'Připojení aplikace vyžaduje dodatečné ověření.', 401);
            }
            try {
                $this->reauth->verify($request, $userId, ['password' => $password],
                    'mobile_oidc.authorize', $operation, 'mobile_oidc.reauth_failed');
            } catch (ReauthException $e) {
                return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
            }
        }

        $pdo = $this->db->pdo();
        $code = bin2hex(random_bytes(32));
        $pdo->beginTransaction();
        try {
            $cutoff = $this->securityClock->capture($pdo);
            if (!$this->sessionLocks->isActiveInTransaction($pdo, $cutoff, $sessionToken, $userId)) {
                return Json::error($response, 'mobile_session_required', 'Přihlášení vypršelo. Začněte znovu v aplikaci.', 403);
            }
            if ($proofToken !== '') {
                $proof = $this->stepUp->consumeInTransaction($pdo, $cutoff, $proofToken,
                    $userId, $sessionToken, $operation);
                if (!in_array($proof->authMethod, $methods, true)) {
                    throw new StepUpOperationException('Method no longer available');
                }
            }
            $pdo->exec('DELETE FROM mobile_oidc_codes WHERE expires_at <= UTC_TIMESTAMP(6) LIMIT 100');
            $stmt = $pdo->prepare(
                'INSERT INTO mobile_oidc_codes (code_hash, code_challenge, user_id, supplier_id, external_identity_id, provider, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 3 MINUTE)'
            );
            $stmt->execute([hash('sha256', $code), $challenge, $userId, $supplier, $identity, $provider]);
            $pdo->commit();
        } catch (OneTimeTokenException|StepUpOperationException) {
            return Json::error($response, 'step_up_proof_invalid', 'Ověření je neplatné, vypršelo nebo už bylo použito.', 403);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return Json::error($response, 'mobile_authorization_used', 'Tento požadavek už byl potvrzený. Začněte znovu v mobilní aplikaci.', 409);
            }
            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        return Json::ok($response, [
            'redirect_url' => $redirect . '?' . http_build_query(['state' => $state, 'code' => $code], '', '&', PHP_QUERY_RFC3986),
        ]);
    }

    public function token(Request $request, Response $response): Response
    {
        if ($this->availableProviders($request) === []) {
            return Json::error($response, 'mobile_sign_in_unavailable', 'Mobilní přihlášení přes Apple a Google není dostupné.', 404);
        }
        $body = (array) $request->getParsedBody();
        $code = $this->field($body, 'code');
        $verifier = $this->field($body, 'code_verifier');
        $device = trim($this->field($body, 'device_name'));
        if (preg_match('/^[a-f0-9]{64}$/D', $code) !== 1 || !Pkce::isValidVerifier($verifier)
            || $device === '' || mb_strlen($device) > 100) {
            return $this->invalidGrant($response);
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT c.*, COALESCE(m.role_id, u.role_id) AS effective_role, r.role_type AS default_role_type
                   FROM mobile_oidc_codes c
                   JOIN user_external_identities i ON i.id = c.external_identity_id AND i.user_id = c.user_id AND i.provider = c.provider
                   JOIN users u ON u.id = c.user_id AND u.is_active = 1
                   JOIN roles r ON r.id = u.role_id AND r.is_active = 1
                   JOIN user_suppliers m ON m.user_id = c.user_id AND m.supplier_id = c.supplier_id

                  WHERE c.code_hash = ? AND c.used_at IS NULL AND c.expires_at > UTC_TIMESTAMP(6)
                  FOR UPDATE'
            );
            $hash = hash('sha256', $code);
            $stmt->execute([$hash]);
            $grant = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($grant) || !hash_equals($grant['code_challenge'], Pkce::challenge($verifier))
                || !in_array($grant['provider'], $this->availableProviders($request), true)
                || !$this->loginPolicy->authMethodAllowed('oidc:' . $grant['provider'])) {
                return $this->invalidGrant($response);
            }
            $role = $this->roles->forRoleId((int) $grant['effective_role']);
            if ($role->type !== $grant['default_role_type'] || $role->isClientType()
                || !$this->permissions->allows($role, 'profile.tokens', AccessLevel::WRITE)) {
                return $this->invalidGrant($response);
            }
            $expires = (new \DateTimeImmutable())->modify('+' . ApiTokenService::DEFAULT_EXPIRY_DAYS . ' days');
            $token = $this->tokens->generateInTransaction($pdo, (int) $grant['user_id'], (int) $grant['supplier_id'], $device, 'read_write', $expires);
            $pdo->prepare('UPDATE api_tokens SET issued_auth_method = ?, issued_external_identity_id = ? WHERE id = ?')
                ->execute(['oidc:' . $grant['provider'], (int) $grant['external_identity_id'], $token['id']]);
            $pdo->prepare('UPDATE mobile_oidc_codes SET used_at = UTC_TIMESTAMP(6) WHERE code_hash = ?')->execute([$hash]);
            $pdo->commit();
            return Json::ok($response, ['token' => $token['plaintext']], 201);
        } catch (LicenseSeatLimitExceeded) {
            return CreateTokenAction::seatLimitError($response);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function availableProviders(Request $request): array
    {
        if ($this->config->get('auth.mobile_oidc.enabled', false) !== true
            || $this->config->get('app.url') !== self::INSTANCE
            || strtolower($request->getUri()->getHost()) !== 'eet.myucto.online') {
            return [];
        }
        return array_values(array_filter(
            ['google', 'apple'],
            fn (string $id): bool => $this->providers->get($id) !== null && $this->loginPolicy->authMethodAllowed('oidc:' . $id),
        ));
    }

    private function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    private function invalidGrant(Response $response): Response
    {
        return Json::error($response, 'invalid_grant', 'Přihlášení do mobilní aplikace vypršelo. Zkuste to znovu.', 400);
    }

    /** @return list<string> */
    private function authorizationMethods(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT totp_enabled, totp_secret IS NOT NULL AND totp_secret <> '' AS has_secret FROM users WHERE id = ? AND is_active = 1"
        );
        $stmt->execute([$userId]);
        $account = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$account) return [];

        $totp = (bool) $account['totp_enabled'] && (bool) $account['has_secret'];
        $passkey = $this->mfaPolicy->isMethodAllowed('passkey') && $this->passkeys->countActiveForUser($userId) > 0;
        $methods = [];
        if ($passkey && $this->loginPolicy->stepUpMethodAllowed('passkey')) $methods[] = 'passkey';
        if ($totp && $this->mfaPolicy->isMethodAllowed('totp') && $this->loginPolicy->stepUpMethodAllowed('totp')) $methods[] = 'totp';
        if (!$totp && !$passkey && !$this->mfaPolicy->isRequired() && !$this->loginPolicy->isEnforced()) $methods[] = 'password';
        return $methods;
    }
}
