<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Auth;

use MyInvoice\Action\Auth\LoginAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PasskeyCredentialRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\BruteForceGuard;
use MyInvoice\Service\Auth\EmailOtpService;
use MyInvoice\Service\Auth\LoginSessionIssuer;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\MfaRecoveryCodeNotifier;
use MyInvoice\Service\Auth\MfaRecoveryCodeService;
use MyInvoice\Service\Auth\PasskeyService;
use MyInvoice\Service\Auth\PasswordHasher;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\TotpService;
use MyInvoice\Service\Auth\TrustedDeviceService;
use MyInvoice\Service\Auth\WebAuthnCeremonyStore;
use MyInvoice\Service\Captcha\TurnstileVerifier;
use MyInvoice\Service\IpMatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Přihlášení záložním kódem předá řízení notifikaci docházející sady, a to až
 * po vydání session. Neplatný kód ani jiné přihlášení e-mail nespustí.
 */
#[AllowMockObjectsWithoutExpectations]
final class LoginActionRecoveryNotificationTest extends TestCase
{
    public function testSuccessfulRecoveryLoginNotifiesAfterSessionIsIssued(): void
    {
        $order = [];
        $notifier = $this->createMock(MfaRecoveryCodeNotifier::class);
        $notifier->expects(self::once())->method('afterRecoveryLogin')
            ->with(self::callback(static fn (array $user): bool => (int) $user['id'] === 17), '127.0.0.1', 'PHPUnit')
            ->willReturnCallback(static function () use (&$order): bool {
                $order[] = 'notify';
                return true;
            });

        $response = $this->login(true, $notifier, $order);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['issue', 'notify'], $order);
    }

    public function testRejectedRecoveryCodeDoesNotNotify(): void
    {
        $order = [];
        $notifier = $this->createMock(MfaRecoveryCodeNotifier::class);
        $notifier->expects(self::never())->method('afterRecoveryLogin');

        $response = $this->login(false, $notifier, $order);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], $order);
    }

    /**
     * @param list<string> $order
     */
    private function login(bool $codeAccepted, MfaRecoveryCodeNotifier $notifier, array &$order): ResponseInterface
    {
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn([
            'id' => 17,
            'email' => 'user@example.invalid',
            'name' => 'Synthetic User',
            'role' => 'admin',
            'locale' => 'cs',
            'password_hash' => 'synthetic-hash',
            'is_active' => 1,
            'totp_secret' => null,
            'totp_enabled' => 0,
            'session_lock_after_minutes' => null,
        ]);
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $db = $this->createMock(Connection::class);
        $db->method('pdo')->willReturn($pdo);

        $hasher = $this->createMock(PasswordHasher::class);
        $hasher->method('verify')->willReturn(true);
        $hasher->method('needsRehash')->willReturn(false);
        $bruteForce = $this->createMock(BruteForceGuard::class);
        $bruteForce->method('check')->willReturn(BruteForceGuard::STATE_OK);
        $bruteForce->method('isTotpLocked')->willReturn(false);
        $turnstile = $this->createMock(TurnstileVerifier::class);
        $turnstile->method('verify')->willReturn(true);
        $ipMatcher = $this->createMock(IpMatcher::class);
        $ipMatcher->method('clientIpFromRequest')->willReturn('127.0.0.1');

        $credentials = $this->createMock(PasskeyCredentialRepository::class);
        $credentials->method('findAllForUser')->willReturn([]);
        $credentials->method('countActiveForUser')->willReturn(1);
        $passkeys = $this->createMock(PasskeyService::class);
        $passkeys->method('isAvailable')->willReturn(true);
        $recoveryCodes = $this->createMock(MfaRecoveryCodeService::class);
        $recoveryCodes->method('hasUsable')->willReturn(true);
        $recoveryCodes->method('consume')->willReturn($codeAccepted);
        $recoveryCodes->method('remaining')->willReturn(2);
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-01-15 10:00:00', new \DateTimeZone('UTC')));
        $issuer = $this->createMock(LoginSessionIssuer::class);
        $issuer->method('issue')->willReturnCallback(
            static function (ResponseInterface $response, array $user, string $ip, string $ua, SessionAuthContext $context) use (&$order): ResponseInterface {
                self::assertSame('recovery', $context->authMethod);
                $order[] = 'issue';
                return $response->withStatus(200);
            },
        );

        $action = new LoginAction(
            $db,
            $hasher,
            $bruteForce,
            $turnstile,
            $this->createMock(ActivityLogger::class),
            $ipMatcher,
            new Config(['auth' => ['email_otp' => ['enabled' => false]]]),
            $this->createMock(TotpService::class),
            $this->createMock(SecretEncryption::class),
            $this->createMock(EmailOtpService::class),
            $this->createMock(TrustedDeviceService::class),
            $credentials,
            $passkeys,
            $this->createMock(WebAuthnCeremonyStore::class),
            new MfaPolicyService(new Config(['auth' => ['require_mfa' => false, 'allowed_mfa_methods' => ['passkey', 'totp']]])),
            $issuer,
            $clock,
            $recoveryCodes,
            $this->createMock(\MyInvoice\Service\Auth\LoginPolicyService::class),
            $this->createMock(\MyInvoice\Service\Auth\Oidc\OidcFlowStore::class),
            null,
            $notifier,
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/auth/login')
            ->withHeader('User-Agent', 'PHPUnit')
            ->withParsedBody([
                'email' => 'user@example.invalid',
                'password' => 'Synthetic-password-42',
                'recovery_code' => 'ABCDE-FGHJK',
            ]);

        return $action($request, (new ResponseFactory())->createResponse());
    }
}
