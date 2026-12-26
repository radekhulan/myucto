<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth\Tokens;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\ApiTokenStepUpPolicy;
use MyInvoice\Service\Auth\ReauthException;
use MyInvoice\Service\Auth\BruteForceGuard;
use MyInvoice\Service\Auth\MfaProtectedOperationService;
use MyInvoice\Service\Auth\OneTimeTokenException;
use MyInvoice\Service\Auth\PasswordHasher;
use MyInvoice\Service\Auth\StepUpOperationException;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\License\LicensePayrollLimitExceeded;
use MyInvoice\Service\License\LicenseSeatLimitExceeded;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/auth/tokens — vytvoří nový API token.
 *
 * Body: { name, password, supplier_id?, role_id?, scope: 'read'|'read_write',
 *         expires_at?, never_expires?, allow_payroll_submission_docs?,
 *         allow_issued_invoice_edit?, allow_system_write?, totp_code? }
 *
 * Vyžaduje:
 *   - aktivní session (NE bearer — token by si nemohl vytvořit další token)
 *   - re-auth SOUČASNÝM HESLEM — samotná session nestačí. Bez toho šla ukradená
 *     session (XSS, nezamčený počítač) vyměnit za dlouhodobý bearer token, který
 *     přežije i odhlášení a změnu hesla.
 *   - navíc `totp_code`, pokud má user `totp_enabled=1` (step-up auth)
 *
 * Chybné heslo i chybný TOTP se počítají do BruteForceGuard (sdílený lockout
 * s /login), takže se tenhle endpoint nedá použít jako orákulum na hádání hesla.
 *
 * Response: plaintext token JEN v této response, nikdy už znovu.
 */
final class CreateTokenAction
{
    /** Horní strop explicitní expirace — delší = fakticky věčný token. */
    private const MAX_EXPIRY_DAYS = 730;

    public function __construct(
        private readonly Connection $db,
        private readonly ApiTokenService $tokens,
        private readonly ApiTokenStepUpPolicy $verification,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
        private readonly UserSupplierRepository $memberships,
        private readonly PasswordHasher $hasher,
        private readonly BruteForceGuard $bruteForce,
        private readonly MfaProtectedOperationService $protectedOperations,
        private readonly \MyInvoice\Service\Auth\LoginPolicyService $loginPolicy,
        private readonly \MyInvoice\Security\CrossSupplierAuthorization $crossSupplier,
        private readonly \MyInvoice\Service\Auth\SystemWriteTokenFeature $systemWrite,
        private readonly ?SupplierAccessResolver $supplierAccess = null,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        // Bearer auth nesmí vytvářet další tokeny (escalation guard)
        if (!RequestAuthorization::isSessionAuth($request)) {
            return Json::sessionRequired($response, 'API tokeny lze spravovat jen z webového rozhraní.');
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) {
            return Json::error($response, 'unauthenticated', 'Nepřihlášený uživatel.', 401);
        }

        // Epic F6: klient nesmí razit API tokeny (PermissionMiddleware to už blokuje —
        // defense-in-depth pro případ změny pravidel; fail-open BC větev membershipu
        // níže by jinak pro klienta bez řádků byla eskalace).
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $name = trim((string) ($body['name'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $supplierId = isset($body['supplier_id']) && $body['supplier_id'] !== ''
            ? (int) $body['supplier_id']
            : null;
        // Default least-privilege: bez explicitního scope je token jen pro čtení.
        $scope = (string) ($body['scope'] ?? 'read');
        // ⚠️ Také least-privilege: mzdovou evidenci podání token nedostane, dokud
        // ji člověk výslovně nezaškrtne. Zbytek mzdové evidence nejde odemknout
        // vůbec — viz RequestAuthorization::tokenAllowsPayrollSubmissionDocs().
        $allowPayrollSubmissionDocs = \MyInvoice\Service\Payroll\PayrollInstanceAvailability::allowsRequest($request)
            && !empty($body['allow_payroll_submission_docs']);
        $allowIssuedInvoiceEdit = !empty($body['allow_issued_invoice_edit']);
        $allowSystemWrite = !empty($body['allow_system_write']);
        $roleId = null;
        if (isset($body['role_id'])) {
            $rawRoleId = $body['role_id'];
            $roleId = is_int($rawRoleId) || is_string($rawRoleId)
                ? filter_var($rawRoleId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($roleId === false || !in_array($roleId, array_column($this->tokens->assignableRoles(), 'id'), true)) {
                return Json::error($response, 'validation_failed', 'Vybraná role není pro API token dostupná.', 400);
            }
            $scope = 'read_write';
            $allowPayrollSubmissionDocs = $allowIssuedInvoiceEdit = $allowSystemWrite = false;
        }
        $expiresRaw = trim((string) ($body['expires_at'] ?? ''));
        $neverExpires = ($body['never_expires'] ?? false) === true;
        $totpCode = trim((string) ($body['totp_code'] ?? ''));
        $stepUpToken = trim((string) ($body['step_up_token'] ?? ''));

        if ($name === '' || mb_strlen($name) > 100) {
            return Json::error($response, 'validation_failed', 'Název tokenu musí mít 1–100 znaků.', 400);
        }
        if (!in_array($scope, ['read', 'read_write'], true)) {
            return Json::error($response, 'validation_failed', 'Neplatný scope.', 400);
        }

        $ip = $this->ipMatcher->clientIp($request->getServerParams(), [], 'X-Forwarded-For');
        $userAgent = $request->getHeaderLine('User-Agent');

        // Validace supplier_id musí předcházet spotřebě jednorázového proofu.
        if ($supplierId !== null) {
            $check = $this->db->pdo()->prepare('SELECT id FROM supplier WHERE id = ?');
            $check->execute([$supplierId]);
            if ($check->fetchColumn() === false) {
                return Json::error($response, 'validation_failed', 'Supplier nenalezen.', 400);
            }

            // Epic F0 bezpečnost: uživatel s membershipem nesmí vytvořit token bound
            // na firmu mimo své přiřazení — jinak by tím obešel supplier scope
            // (bound PAT jinak firmu forcuje). Bez membershipu = BC (bez omezení).
            $allowed = $this->memberships->allowedSupplierIds($userId);
            if ((($user['is_superadmin'] ?? false) !== true && !in_array($supplierId, $allowed, true))
                || $this->supplierAccess?->filterAllowedSupplierIds($request, [$supplierId]) === []) {
                return Json::error($response, 'forbidden_supplier', 'K této firmě nemáte oprávnění.', 403);
            }
        }

        // Vynucená úprava vystavené faktury přes token (#355): jen token vázaný na firmu,
        // se zápisem, a jen od toho, kdo ji ve firmě smí provést sám. Před spotřebou proofu.
        if ($allowIssuedInvoiceEdit) {
            if ($supplierId === null || $scope !== 'read_write') {
                return Json::error(
                    $response,
                    'issued_invoice_edit_not_allowed',
                    'Úpravu vystavených faktur lze povolit jen tokenu vázanému na jednu firmu s právem zápisu.',
                    422,
                );
            }
            $scoped = $this->crossSupplier->scopedRequest($request, $supplierId);
            if ($scoped === null || !RequestAuthorization::canEditIssuedInvoice($scoped)) {
                return Json::error(
                    $response,
                    'issued_invoice_edit_not_allowed',
                    'Úpravu vystavených faktur může tokenu povolit jen správce firmy nebo role s právem upravit vystavenou fakturu.',
                    422,
                );
            }
        }

        // Plný zápis (#371): jen na instanci, která ho povoluje, jen se zápisem a jen od toho,
        // kdo za firmu rozhoduje (RequestAuthorization::canGrantSystemWriteToken()). Před
        // spotřebou proofu.
        if ($allowSystemWrite) {
            if (!$this->systemWrite->isEnabled()) {
                return Json::error(
                    $response,
                    'system_write_disabled',
                    'Plný zápis přes API token tato instalace nepovoluje.',
                    422,
                );
            }
            if ($scope !== 'read_write') {
                return Json::error(
                    $response,
                    'system_write_not_allowed',
                    'Plný zápis lze povolit jen tokenu s právem zápisu.',
                    422,
                );
            }
            $scoped = $supplierId !== null ? $this->crossSupplier->scopedRequest($request, $supplierId) : $request;
            $mayGrant = $scoped !== null && RequestAuthorization::canGrantSystemWriteToken($scoped, $supplierId !== null);
            if (!$mayGrant) {
                return Json::error(
                    $response,
                    'system_write_not_allowed',
                    $supplierId !== null
                        ? 'Plný zápis může tokenu vázanému na firmu povolit jen správce této firmy.'
                        : 'Plný zápis tokenu bez vazby na firmu může povolit jen superadmin; ostatní ho vážou na firmu, kterou spravují.',
                    422,
                );
            }
        }

        // Expirace. Default je konečná — dřív token bez `expires_at` platil věčně,
        // takže typický "klikni a vytvoř" scénář razil nesmrtelné read_write klíče.
        // Věčný token je teď vědomá volba (`never_expires`) a pro read_write ho
        // smí zvolit jen superadmin. Formát: ISO-8601 nebo YYYY-MM-DD.
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify('+' . ApiTokenService::DEFAULT_EXPIRY_DAYS . ' days');

        if ($expiresRaw !== '') {
            try {
                $expiresAt = new \DateTimeImmutable($expiresRaw);
            } catch (\Exception) {
                return Json::error($response, 'validation_failed', 'Neplatný formát expires_at.', 400);
            }
            if ($expiresAt <= $now) {
                return Json::error($response, 'validation_failed', 'expires_at musí být v budoucnu.', 400);
            }
            if ($expiresAt > $now->modify('+' . self::MAX_EXPIRY_DAYS . ' days')) {
                return Json::error($response, 'validation_failed', sprintf(
                    'Expirace tokenu smí být nejvýš %d dní v budoucnu.', self::MAX_EXPIRY_DAYS
                ), 400);
            }
        } elseif ($neverExpires) {
            // Věčný token smí razit JEN superadmin — a to bez ohledu na scope.
            // Dřív se omezení vztahovalo jen na `read_write`, takže si běžný
            // uživatel pořád vyrobil nesmrtelný `read` token: kompletní čtecí
            // přístup k účetnictví firmy, který přežije odhlášení i změnu hesla
            // a nedá se odvolat ničím jiným než ruční revokací.
            if (($user['is_superadmin'] ?? false) !== true) {
                return Json::error(
                    $response,
                    'expiry_required',
                    'Token bez expirace smí vytvořit jen superadmin. Zadej expires_at.',
                    403,
                );
            }
            $expiresAt = null;
        }

        // Účelový step-up: jednorázový passkey/TOTP proof, nebo kompatibilní
        // přímé TOTP ověření v tomto requestu.
        $stmt = $this->db->pdo()->prepare(
            'SELECT email, password_hash, totp_secret, totp_enabled FROM users WHERE id = ?'
        );
        $stmt->execute([$userId]);
        $u = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $methods = $this->verification->localMethods($userId, $u);
        $passkeyAvailable = in_array('passkey', $methods, true);

        $out = null;
        if ($stepUpToken !== '') {
            try {
                $out = $this->protectedOperations->createApiToken(
                    $userId,
                    (string) $request->getAttribute(AuthMiddleware::ATTR_TOKEN, ''),
                    $stepUpToken,
                    $supplierId,
                    $name,
                    $scope,
                    $expiresAt,
                    $allowPayrollSubmissionDocs,
                    $allowIssuedInvoiceEdit,
                    $allowSystemWrite,
                    $roleId,
                );
            } catch (OneTimeTokenException|StepUpOperationException) {
                return Json::error(
                    $response,
                    'step_up_proof_invalid',
                    'Step-up ověření je neplatné nebo již bylo použito.',
                    403,
                );
            } catch (LicenseSeatLimitExceeded|LicensePayrollLimitExceeded $e) {
                return self::seatLimitError($response, $e);
            } catch (\DomainException) {
                return Json::error($response, 'session_expired', 'Session vypršela.', 401);
            }
        } elseif ($this->loginPolicy->isEnforced()) {
            // Vynucený poskytovatel identity: heslo ani přímý TOTP kód neplatí,
            // token vznikne jen s jednorázovým step-up proofem.
            return Json::error(
                $response,
                'step_up_required',
                'Pro vytvoření tokenu je vyžadováno ověření přes poskytovatele identity organizace.',
                401,
                ['methods' => ['sso']],
            );
        } elseif (in_array('totp', $methods, true)) {
            if ($totpCode === '') {
                return Json::error(
                    $response,
                    $passkeyAvailable ? 'step_up_required' : 'totp_required',
                    'Pro vytvoření tokenu je vyžadováno nové ověření.',
                    401,
                    ['methods' => $methods],
                );
            }
            try {
                $this->verification->verifyTotp($userId, (string) $u['totp_secret'], $totpCode);
            } catch (ReauthException $e) {
                return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
            }
        } elseif ($passkeyAvailable) {
            return Json::error(
                $response,
                'step_up_required',
                'Pro vytvoření tokenu je vyžadováno nové ověření.',
                401,
                ['methods' => ['passkey']],
            );
        } else {
            // Účet bez jakéhokoli silného faktoru: upstream by token vydal ze
            // samotné session. MyÚčto tuhle mezeru zavřelo re-authem heslem —
            // jinak stačí unesená session na vyražení trvalého read_write klíče.
            $email = (string) ($u['email'] ?? '');
            $bfState = $this->bruteForce->check($email, $ip);
            if (in_array($bfState, [BruteForceGuard::STATE_LOCKED_15M, BruteForceGuard::STATE_LOCKED_24H], true)) {
                return Json::error($response, 'too_many_attempts', 'Příliš mnoho pokusů. Zkus to později.', 429);
            }
            if ($password === '' || !$this->hasher->verify($password, (string) ($u['password_hash'] ?? ''))) {
                $this->hasher->dummyVerify();
                $this->bruteForce->recordFailure($email, $ip);
                $this->activity->log('api_token.reauth_failed', $userId, 'user', $userId, [
                    'reason' => 'password',
                ], $ip, $userAgent);
                return Json::error($response, 'invalid_password', 'Neplatné heslo.', 401);
            }
        }

        try {
            $out ??= $this->tokens->generate(
                $userId,
                $supplierId,
                $name,
                $scope,
                $expiresAt,
                $allowPayrollSubmissionDocs,
                $allowIssuedInvoiceEdit,
                $allowSystemWrite,
                $roleId,
            );
        } catch (LicenseSeatLimitExceeded|LicensePayrollLimitExceeded $e) {
            return self::seatLimitError($response, $e);
        }

        // Firma vyžadující poskytovatele identity přijme jen token vydaný ze sezení
        // tohoto poskytovatele (SupplierScopeMiddleware).
        $session = (array) $request->getAttribute(AuthMiddleware::ATTR_SESSION, []);
        $this->db->pdo()->prepare('UPDATE api_tokens SET issued_auth_method = ? WHERE id = ?')
            ->execute([isset($session['auth_method']) ? (string) $session['auth_method'] : null, $out['id']]);

        $this->activity->log(
            'api_token.created',
            $userId,
            'api_token',
            $out['id'],
            [
                'name' => $name,
                'scope' => $scope,
                'supplier_id' => $supplierId,
                'role_id' => $roleId,
                'prefix' => $out['prefix'],
                'expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
                'never_expires' => $expiresAt === null,
                'allow_payroll_submission_docs' => $allowPayrollSubmissionDocs,
                'allow_issued_invoice_edit' => $allowIssuedInvoiceEdit,
                'allow_system_write' => $allowSystemWrite,
            ],
            $ip,
            $userAgent,
        );

        return Json::ok($response, [
            'token' => $out['plaintext'],
            'id'    => $out['id'],
            'prefix' => $out['prefix'],
            'warning' => 'Plain-text token se zobrazí pouze jednou. Ulož si ho — později už ho znovu neuvidíš.',
        ], 201);
    }

    /**
     * Token se zápisem by podle parametru licence zabral další licenční místo.
     * Token jen pro čtení jde vytvořit vždy.
     */
    private static function seatLimitError(Response $response, LicenseSeatLimitExceeded|LicensePayrollLimitExceeded $e): Response
    {
        if ($e instanceof LicensePayrollLimitExceeded) {
            return Json::error($response, 'license_payroll_user_limit',
                'Token by obsadil další místo ve Mzdách. Zvolte roli bez zápisu do Mezd nebo rozšiřte mzdový doplněk.', 403);
        }
        return Json::error(
            $response,
            'license_user_limit',
            'Pro tento rozsah už není volné licenční místo. Vytvořte token jen pro čtení, '
                . 'vyberte firmu, která už má token se zápisem, nebo rozšiřte předplatné.',
            403,
        );
    }
}
