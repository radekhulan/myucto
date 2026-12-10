<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Mail\Mailer;

/**
 * E-mail po přihlášení záložním kódem, které nechalo sadu skoro prázdnou.
 *
 * Uživatel, kterému nefunguje přístupový klíč, se umí přihlašovat záložními
 * kódy, dokud mu nedojdou, a v aplikaci si varování nemusí všimnout. E-mail
 * přijde do schránky, kterou čte i mimo aplikaci, a zároveň ho upozorní na
 * přihlášení, které neudělal on.
 *
 * ⚠️ NIKDY nevyhodí výjimku. Přihlášení už proběhlo; chyba pošty nesmí změnit
 * odpověď ani uživatele odhlásit. Výsledek jde jen do auditu.
 */
final class MfaRecoveryCodeNotifier
{
    public function __construct(
        private readonly MfaRecoveryCodeService $codes,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly ActivityLogger $logger,
    ) {}

    /**
     * Pošle upozornění, když po přihlášení zbývá nejvýš
     * {@see MfaRecoveryCodeService::LOW_WATERMARK} kódů.
     *
     * @param array<string,mixed> $user
     * @return bool true = e-mail odešel
     */
    public function afterRecoveryLogin(array $user, string $ip, string $userAgent): bool
    {
        try {
            $userId = (int) ($user['id'] ?? 0);
            $email = trim((string) ($user['email'] ?? ''));
            if ($userId < 1 || $email === '') {
                return false;
            }
            $remaining = $this->codes->remaining($userId);
            if (!MfaRecoveryInsight::isLow($remaining)) {
                return false;
            }

            $locale = in_array($user['locale'] ?? 'cs', ['cs', 'en'], true) ? (string) $user['locale'] : 'cs';
            $timezone = (string) $this->config->get('app.timezone', 'Europe/Prague');
            try {
                $now = new \DateTimeImmutable('now', new \DateTimeZone($timezone !== '' ? $timezone : 'Europe/Prague'));
            } catch (\Throwable) {
                $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Prague'));
            }
            $appUrl = rtrim((string) $this->config->get('app.url', ''), '/');

            $sent = false;
            $error = null;
            try {
                $this->mailer->sendTemplate('mfa_recovery_codes_low', $locale, [$email], [
                    'name' => (string) ($user['name'] ?? ''),
                    'remaining' => $remaining,
                    'loginAt' => $now->format('j. n. Y H:i'),
                    'ip' => $ip,
                    'securityUrl' => $appUrl . '/profile/password?tab=passkeys',
                    'totpUrl' => $appUrl . '/profile/password?tab=totp',
                ]);
                $sent = true;
            } catch (\Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 300);
            }

            $this->logger->log(
                'auth.recovery_codes_low_notice',
                $userId,
                'user',
                $userId,
                ['remaining' => $remaining, 'sent' => $sent] + ($error !== null ? ['error' => $error] : []),
                $ip,
                $userAgent,
            );

            return $sent;
        } catch (\Throwable) {
            return false;
        }
    }
}
