<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Auth;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\MfaRecoveryCodeNotifier;
use MyInvoice\Service\Auth\MfaRecoveryCodeService;
use MyInvoice\Service\Mail\Mailer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * E-mail po přihlášení záložním kódem, které nechalo nejvýš tři kódy.
 *
 * Práh je stejný jako u varování v aplikaci a zahrnuje nulu: kdo se přihlásil
 * posledním kódem, potřebuje upozornění nejvíc. Chyba pošty přihlášení nesmí
 * shodit, jen se zapíše do auditu.
 */
#[AllowMockObjectsWithoutExpectations]
final class MfaRecoveryCodeNotifierTest extends TestCase
{
    private const USER = ['id' => 42, 'email' => 'user@example.test', 'name' => 'Syntetický uživatel', 'locale' => 'en'];

    #[TestWith([3])]
    #[TestWith([1])]
    #[TestWith([0])]
    public function testSendsWhenAtMostThreeCodesRemain(int $remaining): void
    {
        $codes = $this->createMock(MfaRecoveryCodeService::class);
        $codes->expects(self::atLeastOnce())->method('remaining')->with(42)->willReturn($remaining);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())->method('sendTemplate')
            ->with(
                'mfa_recovery_codes_low',
                'en',
                ['user@example.test'],
                self::callback(static fn (array $vars): bool => $vars['remaining'] === $remaining
                    && $vars['ip'] === '192.0.2.10'
                    && $vars['securityUrl'] === 'https://app.example.test/profile/password?tab=passkeys'),
            )
            ->willReturn('250 OK');
        $logger = $this->createMock(ActivityLogger::class);
        $logger->expects(self::once())->method('log')
            ->with('auth.recovery_codes_low_notice', 42, 'user', 42, ['remaining' => $remaining, 'sent' => true]);

        $sent = $this->notifier($codes, $mailer, $logger)->afterRecoveryLogin(self::USER, '192.0.2.10', 'PHPUnit');

        self::assertTrue($sent);
    }

    #[TestWith([4])]
    #[TestWith([9])]
    public function testStaysQuietWhileEnoughCodesRemain(int $remaining): void
    {
        $codes = $this->createMock(MfaRecoveryCodeService::class);
        $codes->method('remaining')->willReturn($remaining);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('sendTemplate');
        $logger = $this->createMock(ActivityLogger::class);
        $logger->expects(self::never())->method('log');

        self::assertFalse($this->notifier($codes, $mailer, $logger)->afterRecoveryLogin(self::USER, '192.0.2.10', 'PHPUnit'));
    }

    public function testMailFailureIsAuditedAndNeverThrown(): void
    {
        $codes = $this->createMock(MfaRecoveryCodeService::class);
        $codes->method('remaining')->willReturn(2);
        $mailer = $this->createMock(Mailer::class);
        $mailer->method('sendTemplate')->willThrowException(new \RuntimeException('SMTP nedostupné'));
        $logger = $this->createMock(ActivityLogger::class);
        $logger->expects(self::once())->method('log')
            ->with('auth.recovery_codes_low_notice', 42, 'user', 42, [
                'remaining' => 2, 'sent' => false, 'error' => 'SMTP nedostupné',
            ]);

        self::assertFalse($this->notifier($codes, $mailer, $logger)->afterRecoveryLogin(self::USER, '192.0.2.10', 'PHPUnit'));
    }

    public function testUnsupportedLocaleFallsBackToCzech(): void
    {
        $codes = $this->createMock(MfaRecoveryCodeService::class);
        $codes->method('remaining')->willReturn(1);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())->method('sendTemplate')
            ->with('mfa_recovery_codes_low', 'cs', self::anything(), self::anything())
            ->willReturn('250 OK');

        $this->notifier($codes, $mailer, $this->createMock(ActivityLogger::class))
            ->afterRecoveryLogin(['locale' => 'de'] + self::USER, '192.0.2.10', 'PHPUnit');
    }

    public function testDatabaseFailureDoesNotEscape(): void
    {
        $codes = $this->createMock(MfaRecoveryCodeService::class);
        $codes->method('remaining')->willThrowException(new \PDOException('spojení ztraceno'));
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('sendTemplate');

        self::assertFalse($this->notifier($codes, $mailer, $this->createMock(ActivityLogger::class))
            ->afterRecoveryLogin(self::USER, '192.0.2.10', 'PHPUnit'));
    }

    private function notifier(MfaRecoveryCodeService $codes, Mailer $mailer, ActivityLogger $logger): MfaRecoveryCodeNotifier
    {
        return new MfaRecoveryCodeNotifier(
            $codes,
            $mailer,
            new Config(['app' => ['url' => 'https://app.example.test/', 'timezone' => 'Europe/Prague']]),
            $logger,
        );
    }
}
