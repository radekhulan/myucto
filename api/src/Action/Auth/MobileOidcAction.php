<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Action\Auth\Tokens\CreateTokenAction;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Auth\ApiTokenStepUpPolicy;
use MyInvoice\Service\Auth\MobileOidcAccess;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\MobileOidcAuthorizationStore;
use MyInvoice\Service\Auth\MobileOidcIdentityStore;
use MyInvoice\Service\Auth\MobileOidcReturn;
use MyInvoice\Service\Auth\MfaStepUpService;
use MyInvoice\Service\Auth\OneTimeTokenException;
use MyInvoice\Service\Auth\ReauthException;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\SensitiveOperationReauth;
use MyInvoice\Service\Auth\StepUpOperationException;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\License\LicenseSeatLimitExceeded;
use MyInvoice\Service\OAuth\Pkce;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MobileOidcAction
{
    public const UNAVAILABLE = 'Mobilní přihlášení přes Apple a Google není dostupné.';
    public const LICENSE_EXPIRED = 'Platnost licence MyEET pro firmu skončila. Předplatné lze obnovit po přihlášení do webového MyEET.';
    public const COMPANY_UNAVAILABLE = 'Účet nemá přístup k firmě, kterou lze připojit do mobilní aplikace.';

    public function __construct(
        private readonly Connection $db,
        private readonly MobileOidcAccess $access,
        private readonly LoginPolicyService $loginPolicy,
        private readonly ApiTokenStepUpPolicy $verification,
        private readonly MobileOidcAuthorizationStore $authorizations,
        private readonly MfaStepUpService $stepUp,
        private readonly SecurityClock $clock,
        private readonly SensitiveOperationReauth $reauth,
        private readonly MobileOidcIdentityStore $identities,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function providers(Request $request, Response $response): Response
    {
        return Json::ok($response, [
            'providers' => $this->access->providers($request),
            'native' => $this->access->nativeProviders($request),
        ]);
    }

    public function authorize(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Referrer-Policy', 'no-referrer')->withHeader('Vary', 'Accept');
        $accept = $request->getHeaderLine('Accept');
        $json = str_contains($accept, 'application/json');
        $isPost = $request->getMethod() === 'POST';
        $params = $isPost ? (array) $request->getParsedBody() : $request->getQueryParams();
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $session = (array) $request->getAttribute(AuthMiddleware::ATTR_SESSION, []);
        $userId = (int) ($user['id'] ?? 0);
        $identity = (int) ($session['external_identity_id'] ?? 0);
        $sessionToken = (string) $request->getAttribute(AuthMiddleware::ATTR_TOKEN, '');
        if (!RequestAuthorization::isSessionAuth($request) || $userId <= 0 || $identity <= 0 || $sessionToken === ''
            || (int) ($session['created_at'] ?? 0) < time() - 600) {
            return $this->authorizationError($response, $json, 'mobile_session_required', 'Ověřte se znovu stejným poskytovatelem z mobilní aplikace.', 403);
        }

        $form = $params;
        $authorization = $isPost && array_key_exists('authorization', $form) ? $this->field($form, 'authorization') : null;
        if ($authorization !== null) {
            $params = $this->authorizations->take($authorization, $sessionToken, $userId, $identity);
            if ($params === null) {
                return $this->authorizationError($response, $json, 'mobile_authorization_expired', 'Ověření vypršelo nebo již bylo použito. Začněte znovu v aplikaci.', 403);
            }
        }
        $provider = $this->field($params, 'provider');
        $state = $this->field($params, 'state');
        $challenge = $this->field($params, 'code_challenge');
        $redirect = $this->field($params, 'redirect_uri');
        if (!in_array($provider, $this->access->providers($request), true) || !MobileOidcReturn::isAllowedTarget($redirect, $state)
            || preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) !== 1) {
            return $this->authorizationError($response, $json, 'mobile_authorization_invalid', 'Připojení aplikace vypršelo. Začněte znovu v aplikaci.', 400);
        }
        if (($session['auth_method'] ?? null) !== 'oidc:' . $provider) {
            return $this->authorizationError($response, $json, 'mobile_session_required', 'Ověřte se znovu stejným poskytovatelem z mobilní aplikace.', 403);
        }
        // Od tohoto místa je `redirect_uri` z povoleného seznamu a `state` platný:
        // chyby, se kterými uživatel v prohlížeči nic neudělá, se vrací do aplikace.
        $toApp = fn (string $code, string $message, int $status): Response
            => $this->appError($response, $json, $redirect, $state, $code, $message, $status);
        if ($isPost && ($form['decision'] ?? 'approve') !== 'approve') {
            if ($authorization !== null) {
                return $toApp('step_up_required', 'Ověření bylo zrušeno. Začněte znovu v aplikaci.', 403);
            }
            return $json ? Json::ok($response, ['cancelled' => true]) : $this->html($response, 'Připojení zařízení bylo zrušeno.');
        }

        ['choices' => $choices, 'license_ended' => $licenseEnded] = $this->access->companies($request, $userId);
        if ($choices === [] && $licenseEnded) {
            return $toApp('myeet_license_expired', self::LICENSE_EXPIRED, 402);
        }
        if ($choices === []) {
            return $toApp('mobile_company_unavailable', self::COMPANY_UNAVAILABLE, 403);
        }

        if (!$isPost) {
            if ($json) {
                $companies = [];
                foreach ($choices as $id => $name) {
                    $companies[] = ['id' => $id, 'name' => $name];
                }
                return Json::ok($response, ['email' => (string) ($user['email'] ?? ''), 'companies' => $companies]);
            }
            if (str_contains($accept, 'text/html')) {
                $target = '/api/auth/mobile/authorize?' . http_build_query([
                    'provider' => $provider, 'state' => $state, 'code_challenge' => $challenge, 'redirect_uri' => $redirect,
                ], '', '&', PHP_QUERY_RFC3986);
                return $response->withStatus(303)->withHeader('Cache-Control', 'no-store')
                    ->withHeader('Location', '/oauth/continue?target=' . rawurlencode($target));
            }
            $fields = '';
            foreach ([
                'provider' => $provider, 'state' => $state, 'code_challenge' => $challenge, 'redirect_uri' => $redirect,
                'csrf_token' => (string) ($session['csrf_token'] ?? ''),
            ] as $name => $value) {
                $fields .= '<input type="hidden" name="' . $name . '" value="' . self::escape($value) . '">';
            }
            $options = '';
            foreach ($choices as $id => $name) {
                $options .= '<option value="' . $id . '">' . self::escape($name) . '</option>';
            }
            return $this->html($response, 'Připojit aplikaci MyÚčto', content:
                '<p>Účet ' . self::escape((string) ($user['email'] ?? '')) . '</p>'
                . '<form method="post" action="/api/auth/mobile/authorize">'
                . $fields . '<label>Firma <select name="supplier_id">' . $options . '</select></label>'
                . '<p>Aplikace dostane přístup k vybrané firmě v rozsahu vašich oprávnění.</p>'
                . '<button type="submit">Připojit zařízení</button></form>');
        }

        $supplier = $authorization === null ? filter_var($params['supplier_id'] ?? null, FILTER_VALIDATE_INT)
            : (int) $params['supplier_id'];
        if (!isset($choices[$supplier])) {
            return $this->authorizationError($response, $json, 'mobile_company_invalid', 'Vyberte firmu ze seznamu.', 400);
        }
        $pdo = $this->db->pdo();
        $pdo->exec('DELETE FROM mobile_oidc_codes WHERE expires_at <= UTC_TIMESTAMP(6) LIMIT 100');
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT totp_enabled, totp_secret FROM users WHERE id = ? AND is_active = 1 FOR UPDATE');
            $stmt->execute([$userId]);
            $account = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($account === false) {
                return $this->authorizationError($response, $json, 'mobile_session_required', 'Účet není aktivní.', 403);
            }
            $stmt = $pdo->prepare('SELECT id FROM sessions WHERE id = ? AND user_id = ? AND external_identity_id = ?
                AND auth_method = ? AND created_at >= NOW() - INTERVAL 10 MINUTE AND expires_at > NOW()
                AND locked_at IS NULL AND revoked_at IS NULL AND replaced_at IS NULL FOR UPDATE');
            $stmt->execute([$sessionToken, $userId, $identity, 'oidc:' . $provider]);
            if (!$stmt->fetchColumn()) {
                return $this->authorizationError($response, $json, 'mobile_session_required', 'Přihlášení vypršelo. Začněte znovu v aplikaci.', 403);
            }
            $methods = $this->access->authorizationMethods($userId, $account);
            $verifiedMethod = null;
            if ($authorization !== null) {
                $cutoff = $this->clock->capture($pdo);
                if ($params['expires_at'] <= $cutoff->utcSql) {
                    return $this->authorizationError($response, $json, 'mobile_authorization_expired', 'Ověření vypršelo. Začněte znovu v aplikaci.', 403);
                }
                $proof = $this->field($form, 'step_up_token');
                $totp = $this->field($form, 'totp_code');
                if ($proof !== '' && in_array('passkey', $methods, true)) {
                    $this->stepUp->consumeInTransaction(
                        $pdo, $cutoff, $proof, $userId, $sessionToken,
                        MfaStepUpService::mobileAuthorizationOperation($authorization),
                    );
                    $verifiedMethod = 'passkey';
                } elseif ($totp !== '' && in_array('totp', $methods, true)) {
                    $this->verification->verifyTotp($userId, (string) $account['totp_secret'], $totp);
                    $verifiedMethod = 'totp';
                } elseif (in_array('password', $methods, true)) {
                    $this->reauth->verify($request, $userId, ['password' => $this->field($form, 'password')],
                        'mobile_oidc.authorize', MfaStepUpService::mobileAuthorizationOperation($authorization), 'mobile_oidc.reauth_failed');
                    $verifiedMethod = 'password';
                } else {
                    return $toApp('step_up_required', 'Ověření nebylo dokončeno. Začněte znovu v aplikaci.', 403);
                }
            } elseif ($methods !== []) {
                $id = $this->authorizations->start($sessionToken, $userId, $identity, $supplier, $provider, $state, $challenge, $redirect);
                $pdo->commit();
                return $json ? Json::ok($response, [
                    'authorization' => $id,
                    'methods' => $methods,
                    'operation' => MfaStepUpService::mobileAuthorizationOperation($id),
                ]) : $this->verificationForm($response, $id, (string) $session['csrf_token'], $choices[$supplier], $methods);
            }

            $code = bin2hex(random_bytes(32));
            $stmt = $pdo->prepare(
                'INSERT INTO mobile_oidc_codes (code_hash, code_challenge, user_id, supplier_id, external_identity_id, provider, step_up_method, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 3 MINUTE)'
            );
            $stmt->execute([hash('sha256', $code), $challenge, $userId, $supplier, $identity, $provider, $verifiedMethod]);
            $pdo->commit();
        } catch (ReauthException $e) {
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
            return $this->authorizationError($response, $json, $e->errorCode, $e->getMessage() . ' Začněte znovu v aplikaci.', $e->httpStatus);
        } catch (OneTimeTokenException|StepUpOperationException) {
            $pdo->commit();
            return $this->authorizationError($response, $json, 'step_up_proof_invalid', 'Ověření passkey již neplatí. Začněte znovu v aplikaci.', 403);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return $toApp('mobile_authorization_used', 'Tento požadavek už byl potvrzený. Začněte znovu v mobilní aplikaci.', 409);
            }
            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $location = $redirect . '?' . http_build_query(['state' => $state, 'code' => $code], '', '&', PHP_QUERY_RFC3986);
        return $json ? Json::ok($response, ['redirect_url' => $location]) : $response->withStatus(303)
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * POST /api/public/mobile-auth/identity
     *
     * Výměna kódu identity z návratu `account_not_found` webového toku za poskytovatele,
     * ověřený e-mail a jméno, které aplikace ukáže na obrazovce „Účet není aktivní“.
     * Jen s PKCE verifierem aplikace, jednou a do 180 s. Údaj pro opakované ověření
     * (`retry_token`) se tu nevydává: návratovou cestu webového toku i s `code_challenge`
     * může sestavit kdokoli a bez souhlasu uživatele by šlo identitu převzít.
     */
    public function identity(Request $request, Response $response): Response
    {
        $providers = $this->access->providers($request);
        if ($providers === []) {
            return Json::error($response, 'mobile_sign_in_unavailable', self::UNAVAILABLE, 404);
        }
        $body = (array) $request->getParsedBody();
        $identity = $this->identities->takeIdentity($this->field($body, 'identity_code'), $this->field($body, 'code_verifier'));
        $valid = $identity !== null && in_array($identity['provider'], $providers, true);
        $this->activity->log('auth.mobile_identity', null, null, null, [
            'login_method' => $valid ? 'oidc:' . $identity['provider'] : null,
            'result' => $valid ? 'exchanged' : 'identity_code_invalid',
        ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
        if (!$valid) {
            return Json::error($response, 'identity_code_invalid', 'Údaje o přihlášení vypršely. Přihlaste se znovu.', 400)
                ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
        }
        return Json::ok($response, [
            'provider' => $identity['provider'],
            'email' => $identity['email'],
            'name' => $identity['name'],
            'is_private_email' => MobileOidcIdentityStore::isPrivateEmail($identity['provider'], $identity['email']),
        ])->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function token(Request $request, Response $response): Response
    {
        if ($this->access->providers($request) === []) {
            return Json::error($response, 'mobile_sign_in_unavailable', self::UNAVAILABLE, 404);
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
                'SELECT c.*, u.totp_enabled, u.totp_secret, COALESCE(m.role_id, u.role_id) AS effective_role, r.role_type AS default_role_type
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
                || !in_array($grant['provider'], $this->access->providers($request), true)
                || !$this->loginPolicy->authMethodAllowed('oidc:' . $grant['provider'])) {
                return $this->invalidGrant($response);
            }
            $methods = $this->access->authorizationMethods((int) $grant['user_id'], $grant);
            if ($methods !== [] && !in_array($grant['step_up_method'], $methods, true)) {
                return $this->invalidGrant($response);
            }
            if (!$this->access->grantRoleAllowed((int) $grant['effective_role'], (string) $grant['default_role_type'])) {
                return $this->invalidGrant($response);
            }
            if ($grant['default_role_type'] !== 'superadmin' && $this->access->licenseEnded((int) $grant['supplier_id'])) {
                return Json::error($response, 'myeet_license_expired', self::LICENSE_EXPIRED, 402);
            }
            $token = $this->access->issueToken($pdo, $grant, $device);
            $pdo->prepare('UPDATE mobile_oidc_codes SET used_at = UTC_TIMESTAMP(6) WHERE code_hash = ?')->execute([$hash]);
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

    /**
     * Chyba, která patří aplikaci: prohlížeč se vrátí na její adresu s kódem chyby
     * (303), XHR z McpOAuthContinue.vue dostane stejnou adresu v `redirect_url`.
     */
    private function appError(Response $response, bool $json, string $redirect, string $state, string $code, string $message, int $status): Response
    {
        $location = MobileOidcReturn::errorLocation($redirect, $state, $code);
        if ($json) {
            return Json::error($response, $code, $message, $status, ['redirect_url' => $location]);
        }
        return $response->withStatus(303)->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function authorizationError(Response $response, bool $json, string $code, string $message, int $status): Response
    {
        return $json ? Json::error($response, $code, $message, $status) : $this->html($response, $message, $status);
    }

    private function verificationForm(Response $response, string $id, string $csrf, string $company, array $methods): Response
    {
        $verification = '';
        if (in_array('passkey', $methods, true)) {
            $verification .= '<input type="hidden" name="step_up_token" id="mcp-step-up-token">'
                . '<button type="button" id="mcp-passkey-button">Ověřit passkey</button>';
        }
        if (in_array('totp', $methods, true)) {
            $verification .= '<label>Nový kód z ověřovací aplikace '
                . '<input name="totp_code" autocomplete="one-time-code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}"'
                . ($methods === ['totp'] ? ' required' : '') . '></label>';
        }
        if (in_array('password', $methods, true)) {
            $verification .= '<label>Současné heslo <input type="password" name="password" autocomplete="current-password" required></label>';
        }
        return $this->html($response, 'Ověřit připojení zařízení', content:
            '<p>Firma: <strong>' . self::escape($company) . '</strong></p>'
            . '<form id="mcp-consent-form" method="post" action="/api/auth/mobile/authorize" data-operation="'
            . MfaStepUpService::mobileAuthorizationOperation($id) . '">'
            . '<input type="hidden" name="authorization" value="' . $id . '">'
            . '<input type="hidden" name="csrf_token" value="' . self::escape($csrf) . '">'
            . $verification . '<p id="mcp-form-status" role="status" aria-live="polite"></p>'
            . '<button type="submit" name="decision" value="approve">Připojit zařízení</button> '
            . '<button type="submit" name="decision" value="deny" formnovalidate>Zrušit</button></form>'
            . '<script src="/assets/mcp-consent-v3.js?v=mobile1" defer></script>');
    }

    private function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    private function invalidGrant(Response $response): Response
    {
        return Json::error($response, 'invalid_grant', 'Přihlášení do mobilní aplikace vypršelo. Zkuste to znovu.', 400);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function html(Response $response, string $heading, int $status = 200, string $content = ''): Response
    {
        $response->getBody()->write('<!doctype html><html lang="cs"><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>MyÚčto</title>'
            . '<style>body{font:16px system-ui;color:#211743;background:#f5f3fc;margin:0;padding:2rem}'
            . 'main{max-width:30rem;margin:auto}select,button{font:inherit;padding:.7rem;max-width:100%}'
            . 'button{background:#3b2d83;color:white;border:0;border-radius:.5rem}</style>'
            . '<main><h1>' . self::escape($heading) . '</h1>' . $content . '</main></html>');
        return $response->withStatus($status)->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'unsafe-inline'; form-action 'self' myucto: myucto-dev:; frame-ancestors 'none'; base-uri 'none'");
    }
}
