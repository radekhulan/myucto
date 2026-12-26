<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\PermissionChecker;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Service\Auth\Oidc\OidcProviderRegistry;
use MyInvoice\Service\Tenant\MyeetCompanyAccess;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Společná pravidla mobilního přihlášení přes Google a Apple pro webový tok
 * (sezení v systémovém prohlížeči) i nativní tok (id_token z aplikace): kde je
 * zapnuté, které firmy lze připojit a jaké dodatečné ověření se před vydáním
 * tokenu vyžaduje. Obě cesty tak nemohou mít rozdílné kontroly.
 */
final class MobileOidcAccess
{
    private const INSTANCE = 'https://eet.myucto.online';
    public const PROVIDERS = ['google', 'apple'];
    private const GOOGLE_CLIENT_ID = '/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/D';
    private const APPLE_BUNDLE_ID = '/^[A-Za-z0-9.\-]{3,200}$/D';

    public function __construct(
        private readonly Config $config,
        private readonly OidcProviderRegistry $providers,
        private readonly LoginPolicyService $loginPolicy,
        private readonly UserSupplierRepository $memberships,
        private readonly SupplierAccessResolver $supplierAccess,
        private readonly PermissionResolver $roles,
        private readonly PermissionChecker $permissions,
        private readonly ApiTokenStepUpPolicy $verification,
        private readonly MfaPolicyService $mfaPolicy,
        private readonly MyeetCompanyAccess $myeet,
        private readonly ApiTokenService $tokens,
    ) {}

    /** Mobilní přihlášení běží jen na instanci MyEET a jen když je zapnuté. */
    public function instanceEnabled(Request $request): bool
    {
        return $this->config->get('auth.mobile_oidc.enabled', false) === true
            && $this->config->get('app.url') === self::INSTANCE
            && strtolower($request->getUri()->getHost()) === 'eet.myucto.online';
    }

    /** @return list<string> */
    public function providers(Request $request): array
    {
        if (!$this->instanceEnabled($request)) {
            return [];
        }
        return array_values(array_filter(
            self::PROVIDERS,
            fn (string $id): bool => $this->providers->get($id) !== null && $this->loginPolicy->authMethodAllowed('oidc:' . $id),
        ));
    }

    /**
     * Nativní přihlášení poskytovatele nabídne aplikaci, když běží webové a konfigurace
     * zná aspoň jednoho příjemce tokenu z aplikace.
     *
     * @return array{google:bool,apple:bool}
     */
    public function nativeProviders(Request $request): array
    {
        $web = $this->providers($request);
        $native = [];
        foreach (self::PROVIDERS as $id) {
            $native[$id] = in_array($id, $web, true) && $this->nativeReady($id);
        }
        return $native;
    }

    /**
     * Je nativní přihlášení poskytovatele nastavené? Politiku přihlášení (vynucený
     * poskytovatel) posuzuje volající zvlášť, aby ji mohl aplikaci nahlásit.
     */
    public function nativeConfigured(Request $request, string $provider): bool
    {
        return in_array($provider, self::PROVIDERS, true) && $this->instanceEnabled($request)
            && $this->providers->get($provider) !== null && $this->nativeReady($provider);
    }

    /** Google potřebuje i ID klientů aplikací (`azp`), jinak by stačil token pro web. */
    private function nativeReady(string $provider): bool
    {
        return $this->nativeAudiences($provider) !== []
            && ($provider !== 'google' || $this->nativeAuthorizedParties('google') !== []);
    }

    /**
     * Aplikace, které si u poskytovatele token vyžádaly (`azp`): u Googlu Android
     * client ID z `auth.mobile_oidc.native.google_android_client_ids`. Webový client
     * ID tu být nemá, token pro web by jinak prošel jako token z aplikace. Apple `azp`
     * neověřuje (null).
     *
     * @return list<string>|null
     */
    public function nativeAuthorizedParties(string $provider): ?array
    {
        if ($provider !== 'google') {
            return null;
        }
        return $this->configuredIds('auth.mobile_oidc.native.google_android_client_ids', self::GOOGLE_CLIENT_ID);
    }

    /**
     * Povolení příjemci id_tokenu z aplikace: u Googlu ID klientů (Android a webový
     * jako server client ID), u Applu bundle ID aplikací.
     *
     * @return list<string>
     */
    public function nativeAudiences(string $provider): array
    {
        [$key, $pattern] = match ($provider) {
            'google' => ['auth.mobile_oidc.native.google_client_ids', self::GOOGLE_CLIENT_ID],
            'apple' => ['auth.mobile_oidc.native.apple_bundle_ids', self::APPLE_BUNDLE_ID],
            default => [null, null],
        };
        if ($key === null) {
            return [];
        }
        return $this->configuredIds($key, $pattern);
    }

    /** @return list<string> */
    private function configuredIds(string $key, string $pattern): array
    {
        $values = $this->config->get($key, []);
        if (!is_array($values)) {
            return [];
        }
        $audiences = [];
        foreach ($values as $value) {
            $value = is_string($value) ? trim($value) : '';
            if (preg_match($pattern, $value) === 1 && !in_array($value, $audiences, true)) {
                $audiences[] = $value;
            }
        }
        return $audiences;
    }

    /**
     * Firmy, které lze připojit do mobilní aplikace: členství s přístupem, role mimo
     * klientské a právo `profile.tokens`. Firmy s prošlou licencí MyEET se vynechají.
     * Požadavek musí nést přihlášeného uživatele (AuthMiddleware::ATTR_USER).
     *
     * @return array{choices:array<int,string>,license_ended:bool}
     */
    public function companies(Request $request, int $userId): array
    {
        $choices = [];
        $licenseEnded = false;
        foreach ($this->memberships->listForUser($userId) as $company) {
            $supplier = $company['supplier_id'];
            $scoped = $request->withoutHeader('X-Supplier-Id')->withQueryParams(['supplier_id' => $supplier]);
            $access = $this->supplierAccess->resolve($scoped);
            if (($access->myeetLicense['state'] ?? null) === 'expired') {
                $licenseEnded = true;
                continue;
            }
            $role = $this->roles->resolve($scoped);
            if (($access->myeetLicense['state'] ?? null) === 'readonly') {
                $role = $this->roles->forRoleId($role->id);
            }
            if (!$access->denied && $access->supplierId === $supplier && !$role->isClientType()
                && $this->permissions->allows($role, 'profile.tokens', AccessLevel::WRITE)) {
                $choices[$supplier] = $company['name'];
            }
        }
        return ['choices' => $choices, 'license_ended' => $licenseEnded];
    }

    /**
     * Dodatečné ověření před vydáním tokenu: passkey a TOTP účtu, případně heslo
     * u účtu bez MFA (`auth.mobile_oidc.require_password_without_mfa`).
     *
     * @param array<string,mixed> $account  `totp_enabled`, `totp_secret`
     * @return list<string>
     */
    public function authorizationMethods(int $userId, array $account): array
    {
        $methods = $this->verification->localMethods($userId, $account);
        if ($methods === [] && $this->config->get('auth.mobile_oidc.require_password_without_mfa', false) === true
            && !$this->mfaPolicy->isRequired() && !$this->loginPolicy->isEnforced()) {
            return ['password'];
        }
        return $methods;
    }

    /**
     * Dodatečné ověření nativního toku. Bez sezení z webu tu nic nezaručilo druhý
     * faktor, který by web vyžadoval, proto pravidla jako výměna hesla za token
     * (PasswordTokenAction):
     *  - vynucené MFA potřebuje povolený silný faktor, jinak `mfa_setup_required`,
     *  - TOTP mimo povolené metody u účtu s passkey nestačí (web by chtěl passkey),
     *  - kód z e-mailu aplikace neumí, účet bez faktoru dostane `second_factor_unsupported`.
     * Odmítnutí posílá aplikaci na webový tok.
     *
     * @param array<string,mixed> $account  `totp_enabled`, `totp_secret`
     * @return array{methods:list<string>,refusal:?string}
     */
    public function nativeMethods(int $userId, array $account): array
    {
        $methods = $this->verification->localMethods($userId, $account);
        if (in_array('passkey', $methods, true) && !$this->mfaPolicy->isMethodAllowed('totp')) {
            $methods = ['passkey'];
        }
        $strong = array_filter($methods, fn (string $method): bool => $this->mfaPolicy->isMethodAllowed($method));
        if ($this->mfaPolicy->isRequired() && $strong === []) {
            return ['methods' => [], 'refusal' => 'mfa_setup_required'];
        }
        if ($methods === [] && (bool) $this->config->get('auth.email_otp.enabled', false)) {
            return ['methods' => ['email_otp'], 'refusal' => 'second_factor_unsupported'];
        }
        if ($methods === [] && $this->config->get('auth.mobile_oidc.require_password_without_mfa', false) === true
            && !$this->loginPolicy->isEnforced()) {
            $methods = ['password'];
        }
        return ['methods' => $methods, 'refusal' => null];
    }

    /**
     * Role, se kterou se token vydá: výchozí role účtu, nebo role členství stejného
     * typu. Klientská role ani role bez práva `profile.tokens` token nedostane.
     */
    public function grantRoleAllowed(int $effectiveRoleId, string $defaultRoleType): bool
    {
        $role = $this->roles->forRoleId($effectiveRoleId);
        return $role->type === $defaultRoleType && !$role->isClientType()
            && $this->permissions->allows($role, 'profile.tokens', AccessLevel::WRITE);
    }

    /**
     * API token pro mobilní aplikaci: vázaný na firmu, s metodou přihlášení
     * a propojenou identitou, aby ho zrušilo odpojení identity i vynucení přihlášení.
     *
     * @param array<string,mixed> $grant  `user_id`, `supplier_id`, `provider`, `external_identity_id`
     */
    public function issueToken(\PDO $pdo, array $grant, string $device): string
    {
        $expires = (new \DateTimeImmutable())->modify('+' . ApiTokenService::DEFAULT_EXPIRY_DAYS . ' days');
        $token = $this->tokens->generateInTransaction(
            $pdo, (int) $grant['user_id'], (int) $grant['supplier_id'], $device, 'read_write', $expires,
            createdInProfile: false,
        );
        $pdo->prepare('UPDATE api_tokens SET issued_auth_method = ?, issued_external_identity_id = ? WHERE id = ?')
            ->execute(['oidc:' . $grant['provider'], (int) $grant['external_identity_id'], $token['id']]);
        return $token['plaintext'];
    }

    public function licenseEnded(int $supplierId): bool
    {
        return ($this->myeet->license($supplierId)['state'] ?? null) === 'expired';
    }
}
