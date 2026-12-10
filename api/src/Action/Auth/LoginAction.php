<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PasskeyCredentialRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\BruteForceGuard;
use MyInvoice\Service\Auth\EmailOtpService;
use MyInvoice\Service\Auth\LoginSessionIssuer;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\MfaRecoveryCodeNotifier;
use MyInvoice\Service\Auth\Oidc\OidcFlowStore;
use MyInvoice\Service\Auth\PasskeyService;
use MyInvoice\Service\Auth\LoginFailure;
use MyInvoice\Service\Auth\PasswordHasher;
use MyInvoice\Service\Auth\PasswordLoginVerifier;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\StoredPasskeyCredential;
use MyInvoice\Service\Auth\TotpService;
use MyInvoice\Service\Auth\TrustedDeviceService;
use MyInvoice\Service\Auth\WebAuthnCeremonyStore;
use MyInvoice\Service\Captcha\TurnstileVerifier;
use MyInvoice\Service\IpMatcher;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class LoginAction
{
    private readonly PasswordLoginVerifier $passwordLogin;

    public function __construct(
        private readonly Connection $db,
        PasswordHasher $hasher,
        private readonly BruteForceGuard $bf,
        private readonly TurnstileVerifier $turnstile,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly Config $config,
        TotpService $totp,
        SecretEncryption $crypto,
        private readonly EmailOtpService $emailOtp,
        private readonly TrustedDeviceService $trustedDevices,
        private readonly PasskeyCredentialRepository $credentials,
        private readonly PasskeyService $passkeys,
        private readonly WebAuthnCeremonyStore $ceremonies,
        private readonly MfaPolicyService $mfaPolicy,
        private readonly LoginSessionIssuer $loginIssuer,
        private readonly ClockInterface $clock,
        private readonly \MyInvoice\Service\Auth\MfaRecoveryCodeService $recoveryCodes,
        private readonly \MyInvoice\Service\Auth\LoginPolicyService $loginPolicy,
        private readonly OidcFlowStore $oidcFlows,
        ?PasswordLoginVerifier $passwordLogin = null,
        private readonly ?MfaRecoveryCodeNotifier $recoveryNotifier = null,
    ) {
        // Ověření hesla, TOTP a záložního kódu sdílí s výměnou hesla za API token
        // (PasswordTokenAction). Bez předané instance vznikne ze stejných služeb.
        $this->passwordLogin = $passwordLogin ?? new PasswordLoginVerifier(
            $db, $hasher, $bf, $logger, $totp, $crypto, $recoveryCodes,
        );
    }

    public function passkeyOptions(Request $request, Response $response): Response
    {
        if (!(bool) $this->config->get('auth.passwordless_login.enabled', false)) {
            return Json::error(
                $response,
                'passwordless_login_disabled',
                'Přihlášení pouze pomocí passkey není v této instalaci povolené.',
                403,
            );
        }
        if (!$this->mfaPolicy->isMethodAllowed('passkey')) {
            return Json::error(
                $response,
                'mfa_method_not_allowed',
                'Přihlášení pomocí passkey není v této instalaci povolené.',
                403,
            );
        }
        if (!$this->passkeys->isAvailable()) {
            return Json::error(
                $response,
                'passkeys_unavailable',
                'Passkeys nejsou kvůli konfiguraci této instalace dostupné.',
                503,
            );
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $turnstileToken = isset($body['cf_turnstile_response'])
            ? (string) $body['cf_turnstile_response']
            : '';
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $userAgent = $request->getHeaderLine('User-Agent');
        if (!$this->turnstile->verify($turnstileToken, $ip, 'login')) {
            $this->logger->log('auth.captcha_failed', null, null, null, [
                'ip' => $ip,
                'login_method' => 'passkey',
            ], $ip, $userAgent);
            return Json::error($response, 'captcha_failed', 'CAPTCHA selhala.', 400);
        }

        $challenge = random_bytes(32);
        $options = $this->passkeys->discoverableAssertionOptions($challenge);
        $flowToken = $this->ceremonies->create(
            WebAuthnCeremonyStore::PURPOSE_DISCOVERABLE_LOGIN,
            null,
            null,
            null,
            $challenge,
            $options,
            $ip,
            $userAgent,
        );

        return Json::ok($response, [
            'flow_token' => $flowToken,
            'public_key' => $options,
        ]);
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $email = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $totpCode = isset($body['totp']) ? trim((string) $body['totp']) : '';
        $recoveryCode = isset($body['recovery_code']) ? trim((string) $body['recovery_code']) : '';
        $emailOtpCode = isset($body['email_otp']) ? trim((string) $body['email_otp']) : '';
        $resendOtp = !empty($body['resend_otp']);
        $rememberDevice = !empty($body['remember_device']);
        $turnstileToken = isset($body['cf_turnstile_response']) ? (string) $body['cf_turnstile_response'] : null;

        $ip        = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $userAgent = $request->getHeaderLine('User-Agent');

        // Lístek z přihlášení u poskytovatele, který nahrazuje jen heslo (Google,
        // Apple, Seznam). Platí místo e-mailu a hesla; zbytek přihlášení (druhý
        // faktor, vynucené MFA, politika firmy) běží stejně jako po hesle.
        $ssoTicketRaw = isset($body['sso_ticket']) ? trim((string) $body['sso_ticket']) : '';
        $ssoTicket = null;
        if ($ssoTicketRaw !== '') {
            $binding = $request->getCookieParams()[OidcFlowStore::bindingCookieName(
                (string) $this->config->get('session.cookie_name', '__Host-myinvoice_session'),
            )] ?? null;
            $ssoTicket = $this->oidcFlows->peekTicket($ssoTicketRaw, is_string($binding) ? $binding : null);
            if ($ssoTicket === null) {
                return Json::error($response, 'sso_flow_invalid', 'Přihlášení vypršelo, zkuste to znovu.', 401);
            }
            $emailStmt = $this->db->pdo()->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
            $emailStmt->execute([$ssoTicket['user_id']]);
            $email = (string) ($emailStmt->fetchColumn() ?: '');
            $password = '';
        }

        // Instalace s vynuceným poskytovatelem heslo vůbec nepřijímá, ani od
        // technického správce. Vynucení je veřejné (setup-status), odmítnutí před
        // ověřením hesla proto nic neprozradí.
        $requiredProvider = $this->loginPolicy->requiredProvider();
        if ($requiredProvider !== null && ($ssoTicket['provider'] ?? null) !== $requiredProvider) {
            return Json::error(
                $response,
                'sso_required',
                'Přihlaste se přes poskytovatele identity organizace.',
                403,
                ['provider' => $requiredProvider],
            );
        }

        if ($email === '' || ($password === '' && $ssoTicket === null)) {
            return Json::error($response, 'invalid_credentials', 'Neplatné přihlašovací údaje.', 401);
        }

        // Brute-force check
        $state = $this->bf->check($email, $ip);

        if ($state === BruteForceGuard::STATE_LOCKED_24H || $state === BruteForceGuard::STATE_LOCKED_15M) {
            $this->logger->log('auth.login_locked', null, null, null, [
                'email' => $email, 'ip' => $ip, 'state' => $state,
            ], $ip, $userAgent);
            return Json::error(
                $response,
                'too_many_attempts',
                $state === BruteForceGuard::STATE_LOCKED_24H
                    ? 'Účet je zablokovaný na 24 hodin kvůli mnoha selháním.'
                    : 'Účet je zablokovaný na 15 minut kvůli mnoha selháním.',
                429,
            );
        }

        // Turnstile vždy aktivní — Cloudflare sám rozhoduje (auto-pass nebo interactive challenge).
        // No-op pokud captcha.provider != 'turnstile' nebo chybí secret_key (TurnstileVerifier).
        // Lidskost už ověřil poskytovatel identity; lístek se navíc nedá hádat.
        if ($ssoTicket === null && !$this->turnstile->verify($turnstileToken ?? '', $ip, 'login')) {
            $this->logger->log('auth.captcha_failed', null, null, null, [
                'email' => $email, 'ip' => $ip,
            ], $ip, $userAgent);
            $this->bf->recordFailure($email, $ip);
            return Json::error($response, 'captcha_failed', 'CAPTCHA selhala.', 400);
        }

        // Načti usera (neexistující i neaktivní účet projde dummyVerify → konstantní timing)
        $user = $this->passwordLogin->findUser($email);
        $failure = $ssoTicket === null
            ? $this->passwordLogin->verifyPassword($user, $email, $password, $ip, $userAgent)
            : $this->passwordLogin->verifyActiveAccount($user, $email, $ip, $userAgent);
        if ($failure !== null || $user === null) {
            return self::failureResponse($response, $failure ?? LoginFailure::invalidCredentials());
        }

        if ($ssoTicket !== null && (int) $user['id'] !== $ssoTicket['user_id']) {
            return Json::error($response, 'sso_flow_invalid', 'Přihlášení vypršelo, zkuste to znovu.', 401);
        }

        $totpActive = (int) $user['totp_enabled'] === 1 && !empty($user['totp_secret']);
        $totpAllowed = $this->mfaPolicy->isMethodAllowed('totp');

        // Záložní kód se uplatní PŘED výběrem faktoru. Je to break-glass pro člověka,
        // který zrovna žádný faktor po ruce nemá, takže nesmí být schovaný za výzvou
        // k passkey ceremonii, kterou nedokončí, ani za TOTP, které ztratil.
        // Neprochází `allowed_mfa_methods` — ten seznam říká, čím se plní povinné MFA,
        // ne čím se lze zachránit; kdyby ho musel splnit, byl by k nepotřebě přesně
        // v konfiguraci, která uživatele zamkla ven.
        if ($recoveryCode !== '' && $this->recoveryCodes->hasUsable((int) $user['id'])) {
            $failure = $this->passwordLogin->useRecoveryCode($user, $email, $recoveryCode, $ip, $userAgent);
            if ($failure !== null) {
                return self::failureResponse($response, $failure);
            }
            $this->passwordLogin->rehashPasswordIfNeeded($user, $password);

            // Session je STRONG schválně: uživatel se hlásí právě proto, aby si pořádek
            // ve faktorech udělal, a `basic` session by ho při povinném MFA uvěznila
            // v enrollmentu, kde ztracený klíč odebrat nejde. Jednorázovost kódu,
            // zámek pokusů a auditní stopa jsou to, co tuhle výjimku drží v mezích.
            if ($ssoTicket !== null && !$this->oidcFlows->consumeTicket($ssoTicketRaw)) {
                return Json::error($response, 'sso_flow_invalid', 'Přihlášení vypršelo, zkuste to znovu.', 401);
            }
            $issued = $this->loginIssuer->issue(
                $response,
                $user,
                $ip,
                $userAgent,
                $ssoTicket !== null
                    ? SessionAuthContext::strong('recovery', $this->clock->now())->withExternalIdentity(
                        $ssoTicket['provider'], $ssoTicket['external_identity_id'],
                    )
                    : SessionAuthContext::strong('recovery', $this->clock->now()),
            );
            // Až po vydání session: upozornění na docházející sadu je vedlejší
            // a jeho chyba přihlášení nezmění (notifier nikdy nevyhodí výjimku).
            if ($issued->getStatusCode() < 300) {
                $this->recoveryNotifier?->afterRecoveryLogin($user, $ip, $userAgent);
            }
            return $issued;
        }
        $passkeysUsable = $this->mfaPolicy->isMethodAllowed('passkey')
            && $this->passkeys->isAvailable();
        $storedPasskeys = $passkeysUsable
            ? $this->credentials->findAllForUser((int) $user['id'])
            : [];
        if ($storedPasskeys !== []
            && !($totpCode !== '' && $totpActive && $totpAllowed)
        ) {
            $this->passwordLogin->rehashPasswordIfNeeded($user, $password);
            $challenge = random_bytes(32);
            $options = $this->passkeys->assertionOptions(
                array_map(
                    static fn (StoredPasskeyCredential $credential) => $credential->record,
                    $storedPasskeys,
                ),
                $challenge,
            );
            $flowToken = $this->ceremonies->create(
                WebAuthnCeremonyStore::PURPOSE_LOGIN,
                (int) $user['id'],
                null,
                null,
                $challenge,
                $options,
                $ip,
                $userAgent,
            );
            $methods = ['passkey'];
            if ($totpActive && $totpAllowed) {
                $methods[] = 'totp';
            }
            // Bez tohohle by uživatel se ztraceným klíčem viděl jen výzvu k ceremonii,
            // kterou nemá čím dokončit, a o existenci záložních kódů by se z UI nedozvěděl.
            if ($this->recoveryCodes->hasUsable((int) $user['id'])) {
                $methods[] = 'recovery';
            }

            return Json::error(
                $response,
                'mfa_required',
                'Je vyžadováno ověření silným faktorem.',
                401,
                [
                    'flow_token' => $flowToken,
                    'methods' => $methods,
                    'public_key' => $options,
                ],
            );
        }

        // Default OFF — opt-in feature, ať to není breaking change pro existující
        // instalace (jinak by se uživatelům bez TOTP náhle vyžadoval e-mailový kód).
        $emailOtpOn     = (bool) $this->config->get('auth.email_otp.enabled', false);
        $issueTrustedTd = false;  // vystavit trusted-device cookie po úspěšném loginu?
        $authContext = $ssoTicket !== null
            ? new SessionAuthContext(
                SessionAuthContext::EXTERNAL_PREFIX . $ssoTicket['provider'],
                'basic',
                externalIdentityId: $ssoTicket['external_identity_id'],
            )
            : SessionAuthContext::basic('password');

        // Uživatele s passkey nesmí prosté heslo pustit dovnitř jen proto, že se
        // WebAuthn stal nedostupným (rozbité app.url) nebo že správce metodu
        // zakázal. Připustíme jen jiný skutečný druhý faktor; countActive se díky
        // short-circuitu ptá jen v této výjimečné konfiguraci.
        if (!$passkeysUsable
            && !$totpActive
            && !$emailOtpOn
            && $this->credentials->countActiveForUser((int) $user['id']) > 0
        ) {
            $this->passwordLogin->rehashPasswordIfNeeded($user, $password);
            $this->logger->log('auth.login_failed', (int) $user['id'], 'user', (int) $user['id'], [
                'email' => $email, 'reason' => 'passkeys_unavailable',
            ], $ip, $userAgent);
            return Json::error(
                $response,
                'passkeys_unavailable',
                'Passkeys nejsou kvůli konfiguraci této instalace dostupné.',
                503,
            );
        }

        // Faktor, který uživatel reálně má, se nikdy nepřeskakuje. `allowed_mfa_methods`
        // řídí jen to, co splní povinné MFA (assurance), ne jestli se na faktor zeptáme —
        // jinak by zúžení seznamu na ['passkey'] tiše zrušilo TOTP všem, kdo passkey nemají.
        if ($totpActive) {
            if ($totpCode === '') {
                // Nepočítej jako fail — uživatel zadal heslo OK, jen čekáme na 2FA
                return Json::error($response, 'totp_required', 'TOTP kód požadován.', 401, [
                    'methods' => $this->passwordLogin->totpStepMethods((int) $user['id']),
                ]);
            }
            $failure = $this->passwordLogin->verifyTotp($user, $email, $totpCode, $ip, $userAgent);
            if ($failure !== null) {
                return self::failureResponse($response, $failure, $failure->code === 'invalid_totp' ? [
                    'methods' => $this->passwordLogin->totpStepMethods((int) $user['id']),
                ] : []);
            }
            $authContext = $totpAllowed
                ? SessionAuthContext::strong('totp', $this->clock->now())
                : SessionAuthContext::basic('totp');
        } elseif ($emailOtpOn) {
            $tdCookieName = $this->trustedDevices->cookieName();
            $tdToken = $request->getCookieParams()[$tdCookieName] ?? null;
            $deviceTrusted = $this->trustedDevices->verify(is_string($tdToken) ? $tdToken : null, (int) $user['id']);

            if (!$deviceTrusted) {
                if ($emailOtpCode === '') {
                    // Heslo OK → pošli (nebo přeresetuj) kód a vyžádej ho. Není to fail.
                    $issued = $this->emailOtp->issue($user, $ip, $resendOtp);
                    $this->logger->log('auth.email_otp_sent', (int) $user['id'], 'user', (int) $user['id'], [
                        'email' => $email, 'sent' => $issued['sent'], 'resend' => $resendOtp,
                    ], $ip, $userAgent);
                    return Json::error($response, 'email_otp_required', 'Zadejte kód, který jsme poslali na váš e-mail.', 401, [
                        'otp_sent'           => $issued['sent'],
                        'cooldown_remaining' => $issued['cooldown_remaining'],
                        'email_masked'       => $this->maskEmail((string) $user['email']),
                    ]);
                }
                // Per-user lockout — stejná ochrana jako u TOTP (6místný kód).
                if ($this->bf->isEmailOtpLocked((int) $user['id'])) {
                    $this->logger->log('auth.email_otp_locked', (int) $user['id'], 'user', (int) $user['id'], [
                        'email' => $email,
                    ], $ip, $userAgent);
                    return Json::error($response, 'too_many_attempts', 'Příliš mnoho pokusů o ověření kódu. Zkus to později.', 429);
                }
                if (!$this->emailOtp->verify((int) $user['id'], $emailOtpCode)) {
                    $this->bf->recordEmailOtpFailure((int) $user['id']);
                    $this->bf->recordFailure($email, $ip);
                    $this->logger->log('auth.login_failed', (int) $user['id'], 'user', (int) $user['id'], [
                        'email' => $email, 'reason' => 'email_otp_invalid',
                    ], $ip, $userAgent);
                    return Json::error($response, 'invalid_email_otp', 'Neplatný nebo expirovaný kód.', 401);
                }
                $this->bf->recordEmailOtpSuccess((int) $user['id']);
                $issueTrustedTd = $rememberDevice;
                $authContext = SessionAuthContext::basic('email_otp');
            } else {
                $authContext = SessionAuthContext::basic('trusted_device');
            }
        }

        if ($this->mfaPolicy->isRequired()
            && $authContext->assuranceLevel !== 'strong'
        ) {
            $authContext = SessionAuthContext::setup($authContext->authMethod);
        }

        $this->passwordLogin->rehashPasswordIfNeeded($user, $password);
        if ($ssoTicket !== null) {
            // Sezení si nese identitu, ze které přihlášení vzniklo, i když ho
            // dokončil TOTP nebo e-mailový kód: odpojení identity ho pak zruší.
            $authContext = $authContext->withExternalIdentity($ssoTicket['provider'], $ssoTicket['external_identity_id']);
            if (!$this->oidcFlows->consumeTicket($ssoTicketRaw)) {
                return Json::error($response, 'sso_flow_invalid', 'Přihlášení vypršelo, zkuste to znovu.', 401);
            }
            $this->revokePresentedSession($request, (int) $user['id']);
        }
        return $this->loginIssuer->issue(
            $response,
            $user,
            $ip,
            $userAgent,
            $authContext,
            $issueTrustedTd,
            // Lístek je rovnocenný ověřenému heslu: bez enrollment tokenu by uživatel
            // jen s Googlem při povinném MFA nezřídil první faktor a zůstal v setupu.
            (string) $user['password_hash'],
        );
    }

    /**
     * Přihlášení přes poskytovatele nahrazuje sezení, se kterým prohlížeč přišel
     * (typicky zamčené, odemknuté přes Google či Apple). Stejně jako návrat od
     * Entra ID (OidcAction::callback) se zruší celá jeho lineage, jen pro téhož
     * uživatele; cizí sezení zůstane na pokoji.
     */
    private function revokePresentedSession(Request $request, int $userId): void
    {
        $token = $request->getCookieParams()[(string) $this->config->get('session.cookie_name', '__Host-myinvoice_session')] ?? null;
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return;
        }
        $family = $this->db->pdo()->prepare('SELECT session_family_id FROM sessions WHERE id = ? AND user_id = ? LIMIT 1');
        $family->execute([$token, $userId]);
        $familyId = $family->fetchColumn();
        if (!is_string($familyId) || $familyId === '') {
            return;
        }
        $this->db->pdo()->prepare(
            'UPDATE sessions SET revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP(6))
              WHERE session_family_id = ? AND user_id = ?'
        )->execute([$familyId, $userId]);
    }

    /**
     * @param array<string,mixed> $extra
     */
    private static function failureResponse(Response $response, LoginFailure $failure, array $extra = []): Response
    {
        return Json::error($response, $failure->code, $failure->message, $failure->status, $extra + $failure->extra);
    }

    /** p***@example.cz — náznak adresy pro UI, bez prozrazení celého e-mailu. */
    private function maskEmail(string $email): string
    {
        $at = strpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        $local = substr($email, 0, $at);
        $domain = substr($email, $at);
        $first = mb_substr($local, 0, 1);
        return $first . str_repeat('*', max(1, mb_strlen($local) - 1)) . $domain;
    }
}
