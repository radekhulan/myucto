<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Repository\PasskeyCredentialRepository;
use PDO;

final class MfaStepUpService
{
    public const OPERATION_API_TOKEN_CREATE = 'api_token.create';
    private const MOBILE_AUTHORIZATION_PREFIX = 'mobile_oidc.authorize:';
    public const OPERATION_PASSKEY_REGISTER = 'passkey.register';
    /**
     * Zřízení TOTP (`POST /api/auth/totp/setup`). Přidání druhého faktoru je stejně
     * citlivé jako registrace passkey: kdo má aktivní passkey, potvrdí ho jím; kdo
     * silný faktor nemá, prokáže se heslem (řeší {@see \MyInvoice\Action\Auth\TotpAction}).
     * Záložní kód sem záměrně NEpatří — čerstvě zřízený TOTP by hned uspokojil
     * vydání API tokenu, které je záložnímu kódu odepřené.
     */
    public const OPERATION_TOTP_ENABLE = 'totp.enable';
    /**
     * MyÚčto: správa osobního kvalifikovaného certifikátu pro EPO a přímé podání.
     * Soukromý klíč podepisuje daňová podání jménem uživatele, takže sem patří
     * stejně účelový jednorázový proof jako k vydání API tokenu.
     */
    public const OPERATION_EPO_CERTIFICATE = 'epo.certificate';

    /** Vygenerování nové sady záložních kódů — stará se tím nevratně zahodí. */
    public const OPERATION_RECOVERY_CODES = 'mfa.recovery_codes';

    /**
     * MyÚčto: zobrazení hesla, kterým jsou šifrované zálohy (`cron.backup.password`).
     * Kdo ho zná, otevře dump celé databáze i archiv všech dokladů — takže sem
     * patří stejný jednorázový proof jako k podpisovému certifikátu. Heslo se
     * neukazuje samo od sebe ani přihlášenému správci.
     */
    public const OPERATION_BACKUP_PASSWORD = 'backup.password';

    /**
     * Propojení nebo odpojení identity u poskytovatele. Přidává (nebo bere)
     * účtu cestu dovnitř, proto stejné ověření jako registrace passkey.
     */
    public const OPERATION_OIDC_LINK = 'oidc.link';

    public static function mobileAuthorizationOperation(
        string $provider,
        string $state,
        string $challenge,
        string $redirect,
        int $supplierId,
    ): string {
        return self::MOBILE_AUTHORIZATION_PREFIX . hash('sha256', implode("\n", [$provider, $state, $challenge, $redirect, $supplierId]));
    }

    public static function domainActivationOperation(int $domainId): string
    {
        if ($domainId < 1) throw new \InvalidArgumentException('Neplatné ID domény.');
        return 'domain.activate:' . $domainId;
    }

    /**
     * Reset MFA jiného uživatele superadminem. Proof je vázaný na konkrétní účet,
     * takže potvrzení jednoho resetu nejde použít na jiný. Záložní kód ho
     * potvrdit nesmí (není v RECOVERY_OPERATIONS): odebírá cizímu účtu faktory.
     */
    public static function userMfaResetOperation(int $userId): string
    {
        if ($userId < 1) throw new \InvalidArgumentException('Neplatné ID uživatele.');
        return 'user.mfa_reset:' . $userId;
    }

    /**
     * `oidc` = čerstvé přihlášení u poskytovatele identity s `prompt=login`
     * (OidcLoginService). U poskytovatele, kterému instalace svěřuje celé
     * přihlášení včetně MFA, je to rovnocenné passkey. Neprochází
     * `allowed_mfa_methods`, ten seznam se týká místních faktorů.
     */
    private const METHODS = ['passkey', 'totp', 'recovery', 'oidc'];

    /**
     * Co smí autorizovat ZÁLOŽNÍ KÓD. Úmyslně užší množina než u skutečných faktorů:
     * kód neprokazuje držení zařízení, jen znalost tajemství z papíru, takže smí
     * posloužit výhradně k obnově přístupu — odebrat ztracený klíč a zřídit nový
     * faktor (passkey nebo TOTP). Vydání API tokenu ani práci s podpisovým
     * certifikátem pro daňová podání s ním potvrdit nelze; na to musí uživatel
     * nejdřív obnovit reálný faktor.
     *
     * TOTP tu je ze stejného důvodu jako passkey: obnovený faktor pak sice potvrdí
     * i vydání API tokenu, ale to platí pro nový passkey úplně stejně. Bez TOTP
     * zůstal uživatel, kterému správce klíčů vrací neplatné ověření, bez cesty ven —
     * nový passkey by uložil do téhož rozbitého správce.
     *
     * Regenerace sady tu schválně NENÍ: kdo se dostal dovnitř papírovým kódem, si
     * jím nesmí vyrobit novou sadu donekonečna. Nejdřív reálný faktor, pak nové kódy.
     */
    private const RECOVERY_OPERATIONS = [self::OPERATION_PASSKEY_REGISTER, self::OPERATION_TOTP_ENABLE];

    public function __construct(
        private readonly MfaStepUpProofStore $proofs,
        private readonly MfaPolicyService $policy,
        private readonly PasskeyCredentialRepository $credentials,
        private readonly ?LoginPolicyService $loginPolicy = null,
    ) {}

    public function assertAllowed(int $userId, string $operation, string $authMethod): string
    {
        $operation = trim($operation);
        if (!in_array($authMethod, self::METHODS, true)) {
            throw new StepUpOperationException('Nepodporovaná metoda step-up ověření.');
        }
        // Instalace s vynuceným poskytovatelem identity potvrzuje operace jen
        // jím (viz LoginPolicyService::stepUpMethodAllowed()).
        if ($this->loginPolicy !== null && !$this->loginPolicy->stepUpMethodAllowed($authMethod)) {
            throw new StepUpOperationException('Operaci potvrďte přihlášením přes poskytovatele identity organizace.');
        }
        $isPasskeyRevoke = preg_match('/^passkey\.revoke:([1-9][0-9]*)$/D', $operation, $passkeyMatches) === 1;
        $isDomainActivation = preg_match('/^domain\.activate:([1-9][0-9]*)$/D', $operation) === 1;
        $isUserMfaReset = preg_match('/^user\.mfa_reset:([1-9][0-9]*)$/D', $operation) === 1;
        $isMobileAuthorization = str_starts_with($operation, self::MOBILE_AUTHORIZATION_PREFIX)
            && preg_match('/^[a-f0-9]{64}$/D', substr($operation, strlen(self::MOBILE_AUTHORIZATION_PREFIX))) === 1;
        if ($operation !== self::OPERATION_API_TOKEN_CREATE
            && $operation !== self::OPERATION_PASSKEY_REGISTER
            && $operation !== self::OPERATION_TOTP_ENABLE
            && $operation !== self::OPERATION_EPO_CERTIFICATE
            && $operation !== self::OPERATION_RECOVERY_CODES
            && $operation !== self::OPERATION_BACKUP_PASSWORD
            && $operation !== self::OPERATION_OIDC_LINK
            && !$isPasskeyRevoke
            && !$isDomainActivation
            && !$isUserMfaReset
            && !$isMobileAuthorization
        ) {
            throw new StepUpOperationException('Nepovolený účel step-up ověření.');
        }
        if ($isMobileAuthorization && !in_array($authMethod, ['passkey', 'totp'], true)) {
            throw new StepUpOperationException('Tato metoda není pro připojení mobilní aplikace povolená.');
        }

        if ($authMethod === 'recovery') {
            // Odebrání klíče je hlavní důvod, proč kód existuje — bez něj by uživatel
            // sice byl přihlášený, ale ztracený passkey by ze seznamu neodstranil.
            if (!$isPasskeyRevoke && !in_array($operation, self::RECOVERY_OPERATIONS, true)) {
                throw new StepUpOperationException('Záložní kód tuhle operaci potvrdit nemůže.');
            }
        }

        if ($isPasskeyRevoke) {
            $credentialId = filter_var(
                $passkeyMatches[1],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]],
            );
            if (!is_int($credentialId)
                || $this->credentials->findActiveForUserById($userId, $credentialId) === null
            ) {
                throw new StepUpOperationException('Nepovolený účel step-up ověření.');
            }
        }

        // Záložní kód schválně NEprochází `allowed_mfa_methods`. Ten seznam říká,
        // čím lze splnit POVINNÉ MFA, ne čím se lze zachránit — a kdyby ho kód musel
        // splnit, byl by k nepotřebě přesně v konfiguraci, která uživatele zamkla ven
        // (`allowed_mfa_methods = ['passkey']` + ztracený klíč). Rozsah operací mu
        // omezuje RECOVERY_OPERATIONS výš.
        if ($authMethod === 'recovery') {
            return $operation;
        }
        if ($authMethod === 'oidc') {
            if (($operation === self::OPERATION_PASSKEY_REGISTER && !$this->policy->isMethodAllowed('passkey'))
                || ($operation === self::OPERATION_TOTP_ENABLE && !$this->policy->isMethodAllowed('totp'))
            ) {
                throw new StepUpOperationException('Tato metoda není pro operaci povolená.');
            }
            return $operation;
        }

        $methodAllowed = $this->policy->isMethodAllowed($authMethod);
        if ($operation === self::OPERATION_PASSKEY_REGISTER) {
            $passkeyAllowed = $authMethod === 'passkey'
                ? $methodAllowed
                : $this->policy->isMethodAllowed('passkey');
            $firstPasskeyTransition = !$methodAllowed
                && $authMethod === 'totp'
                && $passkeyAllowed
                && $this->credentials->countActiveForUser($userId) === 0;
            if (!$passkeyAllowed || (!$methodAllowed && !$firstPasskeyTransition)) {
                throw new StepUpOperationException('Tato metoda není pro operaci povolená.');
            }
        } elseif ($operation === self::OPERATION_TOTP_ENABLE) {
            $totpAllowed = $authMethod === 'totp'
                ? $methodAllowed
                : $this->policy->isMethodAllowed('totp');
            $firstTotpTransition = !$methodAllowed
                && $authMethod === 'passkey'
                && $totpAllowed
                && $this->credentials->countActiveForUser($userId) > 0;
            if (!$totpAllowed || (!$methodAllowed && !$firstTotpTransition)) {
                throw new StepUpOperationException('Tato metoda není pro operaci povolená.');
            }
        } elseif (!$methodAllowed) {
            throw new StepUpOperationException('Tato metoda není pro operaci povolená.');
        }

        return $operation;
    }

    public function issueTotpEnrollment(
        int $userId,
        string $sessionToken,
        string $passwordHash,
        ?MfaPolicyService $enrollmentPolicy = null,
    ): ?string
    {
        if ($passwordHash === '' || !($enrollmentPolicy ?? $this->policy)->isMethodAllowed('totp')
            || $this->credentials->countActiveForUser($userId) > 0
        ) {
            return null;
        }
        return $this->proofs->issue(
            $userId,
            $sessionToken,
            'totp.enroll:' . hash('sha256', $passwordHash),
            'password',
        );
    }

    public function consumeTotpEnrollmentInTransaction(
        PDO $pdo,
        SecurityTime $cutoff,
        string $token,
        int $userId,
        string $sessionToken,
        string $passwordHash,
    ): void {
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Spotřeba oprávnění vyžaduje aktivní transakci.');
        }
        $proof = $this->proofs->consumeInTransaction(
            $pdo, $cutoff, $token, $userId, $sessionToken,
            'totp.enroll:' . hash('sha256', $passwordHash),
        );
        if ($proof->authMethod !== 'password' || !$this->policy->isMethodAllowed('totp')) {
            throw new OneTimeTokenException('Neplatné oprávnění pro zřízení TOTP.');
        }
    }

    public function issue(
        int $userId,
        string $sessionToken,
        string $operation,
        string $authMethod,
        ?int $authCredentialId = null,
    ): string {
        $operation = $this->assertAllowed($userId, $operation, $authMethod);
        if ($authMethod === 'passkey'
            && ($authCredentialId === null
                || $this->credentials->findActiveForUserById($userId, $authCredentialId) === null)
        ) {
            throw new StepUpOperationException('Passkey pro step-up není aktivní.');
        }
        return $this->proofs->issue(
            $userId,
            $sessionToken,
            $operation,
            $authMethod,
            $authCredentialId,
        );
    }

    public function issueInTransaction(
        PDO $pdo,
        SecurityTime $cutoff,
        int $userId,
        string $sessionToken,
        string $operation,
        string $authMethod,
        ?int $authCredentialId = null,
    ): string {
        if (!$pdo->inTransaction()) throw new \LogicException('Vydání proofu vyžaduje aktivní transakci.');
        $operation = $this->assertAllowed($userId, $operation, $authMethod);
        if ($authMethod === 'passkey' && ($authCredentialId === null
            || $this->credentials->findActiveForUserByIdForUpdate($pdo, $userId, $authCredentialId) === null)
        ) {
            throw new StepUpOperationException('Passkey pro step-up není aktivní.');
        }
        return $this->proofs->issueInTransaction($pdo, $cutoff, $userId, $sessionToken, $operation, $authMethod, $authCredentialId);
    }

    public function consume(
        string $proofToken,
        int $userId,
        string $sessionToken,
        string $operation,
    ): MfaStepUpProof {
        $operation = trim($operation);
        $proof = $this->proofs->consume($proofToken, $userId, $sessionToken, $operation);
        $this->assertAllowed($userId, $operation, $proof->authMethod);
        if ($proof->authMethod === 'passkey'
            && ($proof->authCredentialId === null
                || $this->credentials->findActiveForUserById($userId, $proof->authCredentialId) === null)
        ) {
            throw new StepUpOperationException('Passkey pro step-up už není aktivní.');
        }
        return $proof;
    }

    public function consumeInTransaction(
        PDO $pdo,
        SecurityTime $cutoff,
        string $proofToken,
        int $userId,
        string $sessionToken,
        string $operation,
    ): MfaStepUpProof {
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Spotřeba step-up proofu vyžaduje aktivní transakci.');
        }

        $operation = trim($operation);
        $proof = $this->proofs->consumeInTransaction(
            $pdo,
            $cutoff,
            $proofToken,
            $userId,
            $sessionToken,
            $operation,
        );
        $this->assertAllowed($userId, $operation, $proof->authMethod);
        if ($proof->authMethod === 'passkey'
            && ($proof->authCredentialId === null
                || $this->credentials->findActiveForUserByIdForUpdate(
                    $pdo,
                    $userId,
                    $proof->authCredentialId,
                ) === null)
        ) {
            throw new StepUpOperationException('Passkey pro step-up už není aktivní.');
        }
        return $proof;
    }
}
