<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

use MyInvoice\Repository\BankConnectionRepository;
use MyInvoice\Repository\KbPlusOAuthRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Bank\AccountNumberNormalizer;

/**
 * Propojí ostatní účty KB, které pokrývá tentýž souhlas KB+.
 *
 * Souhlas v KB+ vydává klient pro všechny účty, které v něm povolí, často i pro účty dalších
 * firem (účetní kancelář, skupina firem). Po připojení jednoho účtu proto dostanou vlastní kopii
 * přístupu i ostatní aktivní účty KB (0100), pokud je souhlas vrací se stejným IBAN a měnou a
 * dosud napojené nejsou. Jedna registrace a jeden souhlas tak obslouží i desítky účtů.
 * Obnovené tokeny pak {@see KbPlusCredentialVault::access()} uloží všem kopiím najednou.
 *
 * Účty jiné firmy se propojí jen tam, kde smí uživatel, který souhlas udělil, spravovat bankovní
 * účty (`settings.bank_accounts` pro zápis). KB u účtu nevrací majitele, takže bez téhle pojistky
 * by si správce kterékoli firmy instalace zapsáním cizího čísla účtu otevřel cizí pohyby.
 *
 * Nepropojí se účet napojený vlastním souhlasem, ani účet, který uživatel odpojil. Účet napojený
 * dřívějším souhlasem téže registrace se převezme na nový souhlas.
 */
final class KbPlusAccountLinker
{
    public const LINKED = 'linked';
    public const RELINKED = 'relinked';
    public const ALREADY_LINKED = 'already_linked';
    public const SEPARATE_CONSENT = 'separate_consent';
    public const DISCONNECTED = 'disconnected';
    public const NOT_IN_CONSENT = 'not_in_consent';
    public const FAILED = 'failed';

    public function __construct(
        private readonly KbPlusOAuthRepository $oauth,
        private readonly BankConnectionRepository $connections,
        private readonly KbPlusCredentialVault $vault,
        private readonly SecretEncryption $secrets,
        private readonly BankConnectorCallGuard $calls,
        private readonly CrossSupplierAuthorization $authorization,
    ) {}

    /**
     * @param array<string,mixed> $primary právě připojený přístup ({@see KbPlusCredentialVault::decode()})
     * @param list<array<string,mixed>> $remoteAccounts účty souhlasu ({@see KbPlusApiClient::accounts()} / statementAccounts())
     * @return list<array{supplier_id:int,currency_id:int,status:string,connection_id?:int}>
     */
    public function link(#[\SensitiveParameter] array $primary, array $remoteAccounts, int $userId): array
    {
        $owner = (int) $primary['supplier_id'];
        $suppliers = $this->authorization->suppliersAllowingForUser($userId, ['settings.bank_accounts'], AccessLevel::WRITE);
        $suppliers = array_values(array_unique(array_merge([$owner], array_map('intval', $suppliers))));
        $results = [];
        foreach ($this->oauth->linkableAccounts($suppliers) as $local) {
            if ($local['supplier_id'] === $owner && $local['connection_id'] === (int) $primary['connection_id']) continue;
            $results[] = ['supplier_id' => $local['supplier_id'], 'currency_id' => $local['currency_id']]
                + $this->linkOne($local, $primary, $remoteAccounts);
        }
        return $results;
    }

    /** @return array{status:string,connection_id?:int} */
    private function linkOne(array $local, #[\SensitiveParameter] array $primary, array $remoteAccounts): array
    {
        try {
            $status = $this->candidateStatus($local, $primary);
            if ($status !== null) return ['status' => $status];
            $remote = $this->remoteMatch($local, $primary, $remoteAccounts);
            if ($remote === null) return ['status' => self::NOT_IN_CONSENT];
            $relink = $local['token_ciphertext'] !== null;
            $connectionId = $this->calls->withConnectionLock($local['supplier_id'], $local['currency_id'],
                fn (): ?int => $this->save($local, $primary, $remote));
            return $connectionId === null ? ['status' => self::FAILED]
                : ['status' => $relink ? self::RELINKED : self::LINKED, 'connection_id' => $connectionId];
        } catch (\Throwable) {
            return ['status' => self::FAILED];
        }
    }

    /** Důvod, proč účet nepropojit, nebo null, když se propojit má. */
    private function candidateStatus(array $local, #[\SensitiveParameter] array $primary): ?string
    {
        if ($local['token_ciphertext'] === null) return $local['disconnected'] ? self::DISCONNECTED : null;
        if ($local['provider'] !== KbPlusOnboardingService::PROVIDER || $local['connection_id'] === null) return self::SEPARATE_CONSENT;
        try {
            $current = $this->vault->decode($this->secrets->decryptFor($local['token_ciphertext'],
                KbPlusCredentialVault::context($local['supplier_id'], $local['connection_id'])));
        } catch (\Throwable) {
            return self::SEPARATE_CONSENT;
        }
        if ($current['connection_id'] !== $local['connection_id']) return self::SEPARATE_CONSENT;
        if (KbPlusCredentialVault::sameConsent($current, $primary)) return self::ALREADY_LINKED;
        // Starší souhlas téže registrace téže nosné firmy nahradí nový; vlastní souhlas účtu zůstává.
        return KbPlusCredentialVault::consentOwner($current) === KbPlusCredentialVault::consentOwner($primary)
            && hash_equals((string) $current['client_id'], (string) $primary['client_id'])
            ? null : self::SEPARATE_CONSENT;
    }

    /** @return array<string,mixed>|null jediný účet souhlasu se stejným číslem a měnou */
    private function remoteMatch(array $local, #[\SensitiveParameter] array $primary, array $remoteAccounts): ?array
    {
        if ($local['account_number'] === '') return null;
        $matches = array_values(array_filter($remoteAccounts, static fn (array $remote): bool =>
            is_string($remote['accountId'] ?? null) && $remote['accountId'] !== ''
            && is_string($remote['iban'] ?? null) && strtoupper($remote['iban']) !== strtoupper((string) $primary['account_iban'])
            && (!isset($remote['currency']) || strtoupper((string) $remote['currency']) === $local['code'])
            && AccountNumberNormalizer::equalsCzech(strtoupper($remote['iban']), $local['account_number'])));
        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Uloží kopii přístupu pod zámkem účtu. Stav napojení se ověří znovu: mezitím ho mohl
     * připojit nebo změnit jiný požadavek, a pak se nepřepisuje.
     */
    private function save(array $local, #[\SensitiveParameter] array $primary, array $remote): ?int
    {
        $supplierId = $local['supplier_id'];
        $current = $this->connections->findWithCredentialByCurrency($supplierId, $local['currency_id']);
        $currentCiphertext = $current !== null && $current['has_token'] ? (string) $current['token_ciphertext'] : null;
        if ($currentCiphertext !== $local['token_ciphertext']) return null;
        $connectionId = $this->connections->ensure($supplierId, $local['currency_id'], KbPlusOnboardingService::PROVIDER);
        $credentials = $primary;
        $credentials['supplier_id'] = $supplierId;
        $credentials['connection_id'] = $connectionId;
        $credentials['account_id'] = (string) $remote['accountId'];
        $credentials['account_iban'] = strtoupper((string) $remote['iban']);
        $credentials['account_currency'] = strtoupper((string) ($remote['currency'] ?? $local['code']));
        $credentials['call_guard_key'] = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        unset($credentials['consent_supplier_id']);
        $owner = KbPlusCredentialVault::consentOwner($primary);
        if ($owner !== $supplierId) $credentials['consent_supplier_id'] = $owner;
        $ciphertext = $this->secrets->encryptFor($this->vault->encode($credentials), KbPlusCredentialVault::context($supplierId, $connectionId));
        if (!str_starts_with($ciphertext, 'enc:v2:')) throw new BankConnectorOperationException('encryption_failed');
        // Převzaté napojení si nechá stav zapnutí, který mu dal uživatel; nové se zapne.
        $enabled = $currentCiphertext === null || (bool) $current['enabled'];
        $this->connections->saveValidated($supplierId, $connectionId, KbPlusOnboardingService::PROVIDER, $ciphertext, $enabled,
            $credentials['account_iban'], '0100', $credentials['account_currency']);
        return $connectionId;
    }
}
