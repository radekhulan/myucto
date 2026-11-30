<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PasskeyCredentialRepository;

final class ApiTokenStepUpPolicy
{
    public function __construct(
        private readonly MfaPolicyService $policy,
        private readonly PasskeyCredentialRepository $credentials,
        private readonly BruteForceGuard $bruteForce,
        private readonly SecretEncryption $crypto,
        private readonly TotpService $totp,
        private readonly Connection $db,
    ) {}

    /** @return list<string> */
    public function localMethods(int $userId, array $user): array
    {
        $methods = [];
        if ($this->policy->isMethodAllowed('passkey') && $this->credentials->countActiveForUser($userId) > 0) {
            $methods[] = 'passkey';
        }
        // Zúžení allowed_mfa_methods nesmí uživateli se zřízeným TOTP odstranit ověření při vydání tokenu.
        if ((int) ($user['totp_enabled'] ?? 0) === 1 && !empty($user['totp_secret'])) {
            $methods[] = 'totp';
        }
        return $methods;
    }

    public function verifyTotp(int $userId, string $encryptedSecret, string $code): void
    {
        if ($this->bruteForce->isTotpLocked($userId)) {
            throw new ReauthException('too_many_attempts', 'Příliš mnoho TOTP pokusů. Zkus to později.', 429);
        }
        try {
            $secret = $this->crypto->decrypt($encryptedSecret);
        } catch (\RuntimeException) {
            throw new ReauthException('server_error', 'Chyba konfigurace serveru.', 500);
        }
        if (!$this->totp->verifyAndConsume($this->db, $secret, $code)) {
            $this->bruteForce->recordTotpFailure($userId);
            throw new ReauthException('invalid_code', 'Neplatný TOTP kód.', 401);
        }
        $this->bruteForce->recordTotpSuccess($userId);
    }
}
