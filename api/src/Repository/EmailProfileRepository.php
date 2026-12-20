<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Mail\EmailProfileSecretRequiredException;
use MyInvoice\Service\Mail\Imap\ImapAuthSettings;
use PDO;

/**
 * Per-supplier odesílací e-mailové profily.
 *
 * Profil řeší hlavičky From/Reply-To, volitelné napojení na DKIM/S/MIME
 * metadata a volitelný odchozí transport.
 */
final class EmailProfileRepository
{
    private const TRANSPORT_TYPES = ['global', 'smtp', 'sendmail'];
    private const SMTP_ENCRYPTIONS = ['none', 'tls', 'ssl'];
    private const IMAP_ENCRYPTIONS = ['none', 'tls', 'ssl'];
    private const IMAP_ON_FAILURES = ['log_only', 'fail_send'];
    private const SMTP_AUTH_TYPES = ['LOGIN', 'PLAIN', 'CRAM-MD5', 'XOAUTH2'];

    /**
     * Strop pro `smtp_password`. Není to jen heslo: při autentizaci XOAUTH2 se do
     * téhož pole vkládá přístupový token, a ten má u Microsoftu 365 běžně jednotky
     * tisíc znaků (roste s počtem rolí a skupin účtu). Původních 255 znaků token
     * odmítlo dřív, než se vůbec dostal k odeslání (issue #70).
     */
    private const SMTP_SECRET_MAX_LENGTH = 8192;

    /**
     * Údaje, které určují, KAM se uložené heslo pošle. Změní-li se kterýkoli
     * z nich, přestává být domergování uloženého tajemství bezpečné.
     *
     * @var list<string>
     */
    private const SMTP_SECRET_TARGET = ['smtp_host', 'smtp_port', 'smtp_username', 'smtp_encryption', 'smtp_auth_type'];

    /** @var list<string> */
    private const IMAP_SECRET_TARGET = ['imap_host', 'imap_port', 'imap_username', 'imap_encryption'];

    /**
     * Kontroly TLS a jejich bezpečná hodnota. Oslabení (bezpečná → jiná) by
     * uložené heslo vydalo komukoli uprostřed spojení, proto se posuzuje stejně
     * jako změna cíle. Zpřísnění heslo znovu nevyžaduje.
     *
     * @var array<string,bool>
     */
    private const SMTP_SECRET_TLS = ['smtp_verify_peer' => true, 'smtp_verify_peer_name' => true, 'smtp_allow_self_signed' => false];

    /** @var array<string,bool> */
    private const IMAP_SECRET_TLS = ['imap_validate_cert' => true];

    public function __construct(
        private readonly Connection $db,
        private readonly SecretEncryption $secrets,
    ) {}

    /**
     * Uložené heslo se smí domergovat jen do PŮVODNÍHO cíle.
     *
     * Bez téhle podmínky stačí poslat `id` existujícího profilu, přepsat host na
     * vlastní server a nechat pole hesla prázdné — server se k cizímu serveru
     * připojí a autentizuje uloženým tajemstvím, které API samo nikdy nevrátí.
     * Zápis i testovací odeslání tak obchází „write-only" povahu hesla.
     *
     * Kontrola platí pro každou roli: právo upravit profil (`settings.email_profiles`)
     * jde přidělit samostatně a samo nedává právo heslo vynést. Porovnávají se
     * efektivní hodnoty (uložené + změny) kanonizované stejně jako v `normalize()`.
     * Stejný invariant drží bankovní IMAP v `ImapAuthSettings::assertPasswordTargetUnchanged()`.
     *
     * @param array<string,mixed> $current Uložený profil.
     * @param array<string,mixed> $next Efektivní profil, se kterým se tajemství použije.
     * @param list<string> $targetFields
     * @param array<string,bool> $tlsFields
     */
    private function assertSecretTargetUnchanged(
        array $current,
        array $next,
        array $targetFields,
        array $tlsFields,
        string $passwordField,
        string $targetMessage,
        string $tlsMessage,
    ): void {
        foreach ($targetFields as $field) {
            if ($this->secretTargetValue($field, $next[$field] ?? null) !== $this->secretTargetValue($field, $current[$field] ?? null)) {
                throw new EmailProfileSecretRequiredException($passwordField, $targetMessage);
            }
        }
        foreach ($tlsFields as $field => $safe) {
            if ((bool) ($current[$field] ?? $safe) === $safe && (bool) ($next[$field] ?? $safe) !== $safe) {
                throw new EmailProfileSecretRequiredException($passwordField, $tlsMessage);
            }
        }
    }

    /** Kanonická podoba údaje cíle — se stejnými výchozími hodnotami jako `normalize()`. */
    private function secretTargetValue(string $field, mixed $value): string
    {
        return match ($field) {
            'smtp_host', 'imap_host' => strtolower(trim((string) ($value ?? ''))),
            'smtp_port' => (string) $this->smtpPort($value),
            'imap_port' => (string) $this->imapPort($value),
            'smtp_encryption' => trim((string) ($value ?? 'tls')),
            'imap_encryption' => trim((string) ($value ?? 'ssl')),
            'smtp_auth_type' => strtoupper(trim((string) ($value ?? 'PLAIN'))),
            default => trim((string) ($value ?? '')),
        };
    }

    private function smtpPort(mixed $value): int
    {
        return max(1, min(65535, (int) ($value ?? 587)));
    }

    private function imapPort(mixed $value): int
    {
        return max(1, min(65535, (int) ($value ?? 993)));
    }

    /** @param array<string,mixed> $data */
    private function secretProvided(array $data, string $field): bool
    {
        return array_key_exists($field, $data) && trim((string) ($data[$field] ?? '')) !== '';
    }

    /**
     * Doplní do efektivního profilu uložená tajemství — ale jen ta, která se
     * opravdu použijí, a jen do nezměněného cíle. Nepoužité tajemství se
     * nedoplní, takže ho `normalize()` smaže (přepnutí na `global`, vypnutí
     * ověření). Nové heslo z požadavku má vždy přednost a kontrolu nepotřebuje.
     *
     * @param array<string,mixed> $draft Uložený profil sloučený se změnami.
     * @param array<string,mixed> $changes Jen hodnoty z požadavku.
     * @param array<string,mixed> $current Uložený profil bez tajemství.
     * @param array<string,mixed>|null $currentWithSecret Uložený profil s tajemstvím.
     * @return array<string,mixed>
     */
    private function withStoredSecrets(
        array $draft,
        array $changes,
        array $current,
        ?array $currentWithSecret,
        bool $imapProbe = false,
    ): array {
        if ($currentWithSecret === null) {
            return $draft;
        }

        $storedSmtp = trim((string) ($currentWithSecret['smtp_password'] ?? ''));
        if (!$imapProbe
            && $storedSmtp !== ''
            && (string) ($draft['transport_type'] ?? 'global') === 'smtp'
            && (bool) ($draft['smtp_auth_enabled'] ?? false)
            && !$this->secretProvided($changes, 'smtp_password')
        ) {
            $this->assertSecretTargetUnchanged(
                $current,
                $draft,
                self::SMTP_SECRET_TARGET,
                self::SMTP_SECRET_TLS,
                'smtp_password',
                'Měníte server, port, šifrování, přihlašovací jméno nebo typ ověření SMTP. Uložené heslo proto nelze použít, vyplňte znovu SMTP heslo.',
                'Vypínáte ověření certifikátu SMTP serveru. Uložené heslo proto nelze použít, vyplňte znovu SMTP heslo.',
            );
            $draft['smtp_password'] = $currentWithSecret['smtp_password'];
        }

        $storedImap = trim((string) ($currentWithSecret['imap_password'] ?? ''));
        if ($storedImap !== ''
            && ($imapProbe || (bool) ($draft['imap_sent_enabled'] ?? false))
            && ($draft['imap_auth_mode'] ?? ImapAuthSettings::PASSWORD) === ImapAuthSettings::PASSWORD
            && !$this->secretProvided($changes, 'imap_password')
        ) {
            $this->assertSecretTargetUnchanged(
                $current,
                $draft,
                self::IMAP_SECRET_TARGET,
                self::IMAP_SECRET_TLS,
                'imap_password',
                'Měníte server, port, šifrování nebo uživatele IMAP. Uložené heslo proto nelze použít, vyplňte znovu heslo IMAP.',
                'Vypínáte ověření certifikátu IMAP serveru. Uložené heslo proto nelze použít, vyplňte znovu heslo IMAP.',
            );
            $draft['imap_password'] = $currentWithSecret['imap_password'];
        }

        return $draft;
    }

    /** @return list<string> */
    public function brandingProfileUsages(int $supplierId, int $profileId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT name FROM branding_profiles WHERE supplier_id = ? AND email_profile_id = ? ORDER BY name'
        );
        $stmt->execute([$supplierId, $profileId]);
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listProfiles(int $supplierId, bool $includeDeleted = false, bool $includeSecret = false): array
    {
        $sql = 'SELECT ep.*, sp.name AS signing_profile_name, sp.code AS signing_profile_code
                  FROM email_profiles ep
             LEFT JOIN signing_profiles sp ON sp.id = ep.signing_profile_id
                 WHERE ep.supplier_id = ?'
             . ($includeDeleted ? '' : ' AND ep.deleted_at IS NULL')
             . ' ORDER BY ep.is_default DESC, ep.is_active DESC, ep.name, ep.id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId]);

        return array_map(fn (array $row): array => $this->hydrate($row, $includeSecret), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findProfile(int $supplierId, int $profileId, bool $includeDeleted = false, bool $includeSecret = false): ?array
    {
        $row = $this->profileRow($supplierId, $profileId, $includeDeleted);
        return $row !== null ? $this->hydrate($row, $includeSecret) : null;
    }

    /** @return array<string,mixed>|null */
    private function profileRow(int $supplierId, int $profileId, bool $includeDeleted = false, bool $lock = false): ?array
    {
        $sql = 'SELECT ep.*, sp.name AS signing_profile_name, sp.code AS signing_profile_code
                  FROM email_profiles ep
             LEFT JOIN signing_profiles sp ON sp.id = ep.signing_profile_id
                 WHERE ep.supplier_id = ? AND ep.id = ?'
             . ($includeDeleted ? '' : ' AND ep.deleted_at IS NULL')
             . ' LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function defaultProfile(int $supplierId, bool $includeSecret = false): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ep.*, sp.name AS signing_profile_name, sp.code AS signing_profile_code
               FROM email_profiles ep
          LEFT JOIN signing_profiles sp ON sp.id = ep.signing_profile_id
              WHERE ep.supplier_id = ?
                AND ep.deleted_at IS NULL
                AND ep.is_active = 1
                AND ep.is_default = 1
           ORDER BY ep.id
              LIMIT 1'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row, $includeSecret) : null;
    }

    /**
     * Jediný správcem povolený profil firmy pro adresu přihlášeného uživatele.
     * Pojistka navíc: uživatel musí být členem firmy (user_suppliers), jinak se použije
     * běžný firemní odesílatel.
     *
     * @return array<string,mixed>|null
     */
    public function invoiceSenderProfile(int $supplierId, int $userId, bool $includeSecret = false): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ep.*, sp.name AS signing_profile_name, sp.code AS signing_profile_code
               FROM email_profiles ep
               JOIN users u ON u.id = ? AND u.is_active = 1
               JOIN user_suppliers us ON us.user_id = u.id AND us.supplier_id = ep.supplier_id
          LEFT JOIN signing_profiles sp ON sp.id = ep.signing_profile_id
              WHERE ep.supplier_id = ? AND ep.deleted_at IS NULL AND ep.is_active = 1
                AND ep.invoice_sender_by_login = 1
                AND BINARY LOWER(ep.from_email) = BINARY LOWER(u.email)
              LIMIT 2'
        );
        $stmt->execute([$userId, $supplierId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return count($rows) === 1 ? $this->hydrate($rows[0], $includeSecret) : null;
    }

    /**
     * Aktivní profil firmy, jehož odesílací adresa odpovídá odesílateli dokladu (#581).
     * Adresy se zkoušejí v pořadí, jak přišly (e-mail a reply-to brandingového profilu),
     * poslední kandidát je vždy e-mail firmy. Při shodě více profilů na stejné adrese
     * vyhraje firemní profil před osobním (odesílání podle přihlášení) a pak nižší ID.
     *
     * @param list<?string> $addresses
     * @return array<string,mixed>|null
     */
    public function senderAddressProfile(int $supplierId, array $addresses, bool $includeSecret = false): ?array
    {
        $companyEmail = $this->db->pdo()->prepare('SELECT email FROM supplier WHERE id = ?');
        $companyEmail->execute([$supplierId]);
        $addresses[] = $companyEmail->fetchColumn() ?: null;

        $candidates = [];
        foreach ($addresses as $address) {
            $address = strtolower(trim((string) $address));
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) && !in_array($address, $candidates, true)) {
                $candidates[] = $address;
            }
        }
        if ($candidates === []) return null;

        $stmt = $this->db->pdo()->prepare(
            'SELECT ep.*, sp.name AS signing_profile_name, sp.code AS signing_profile_code
               FROM email_profiles ep
          LEFT JOIN signing_profiles sp ON sp.id = ep.signing_profile_id
              WHERE ep.supplier_id = ? AND ep.deleted_at IS NULL AND ep.is_active = 1
                AND LOWER(ep.from_email) IN (' . implode(',', array_fill(0, count($candidates), '?')) . ')
           ORDER BY ep.invoice_sender_by_login, ep.id'
        );
        $stmt->execute([$supplierId, ...$candidates]);
        $byAddress = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $byAddress[strtolower((string) $row['from_email'])] ??= $row;
        }
        foreach ($candidates as $address) {
            if (isset($byAddress[$address])) return $this->hydrate($byAddress[$address], $includeSecret);
        }

        return null;
    }

    /**
     * Jediný aktivní profil firmy jako náhradní odesílatel (#581). Má-li firma aktivních
     * profilů víc, bez výchozího ani přiřazeného profilu se mezi nimi nehádá.
     *
     * @return array<string,mixed>|null
     */
    public function soleActiveProfile(int $supplierId, bool $includeSecret = false): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ep.*, sp.name AS signing_profile_name, sp.code AS signing_profile_code
               FROM email_profiles ep
          LEFT JOIN signing_profiles sp ON sp.id = ep.signing_profile_id
              WHERE ep.supplier_id = ? AND ep.deleted_at IS NULL AND ep.is_active = 1
              LIMIT 2'
        );
        $stmt->execute([$supplierId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return count($rows) === 1 ? $this->hydrate($rows[0], $includeSecret) : null;
    }

    /**
     * Aktivní profil dané firmy, nebo null. Kontrola firmy je tenantová pojistka
     * pro profil zvolený volajícím (API `email_profile_id`).
     *
     * @return array<string,mixed>|null
     */
    public function activeProfile(int $supplierId, int $profileId, bool $includeSecret = false): ?array
    {
        if ($profileId <= 0) return null;
        $profile = $this->findProfile($supplierId, $profileId, false, $includeSecret);

        return $profile !== null && !empty($profile['is_active']) ? $profile : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function createProfile(int $supplierId, array $data, ?int $createdBy = null): int
    {
        $normalized = $this->normalize($supplierId, $data, false);
        return $this->writeProfile(fn (): int => $this->insertProfile($supplierId, $normalized, $createdBy));
    }

    /** @param array<string,mixed> $normalized */
    private function insertProfile(int $supplierId, array $normalized, ?int $createdBy): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO email_profiles
                (supplier_id, name, code, from_email, from_name, reply_to_email, reply_to_name,
                 reply_to_enabled, signing_profile_id, dkim_domain, dkim_selector, dkim_enabled,
                 transport_type, smtp_host, smtp_port, smtp_encryption, smtp_auth_enabled,
                 smtp_auth_type, smtp_username, smtp_password_enc, smtp_verify_peer,
                 smtp_verify_peer_name, smtp_allow_self_signed, smtp_timeout, smtp_keepalive,
                 sendmail_command, imap_sent_enabled, imap_host, imap_port, imap_encryption,
                 imap_validate_cert, imap_username, imap_password_enc, imap_folder, imap_create_folder,
                 imap_mark_seen, imap_timeout, imap_on_failure, imap_auth_mode, imap_oauth_tenant_id, imap_oauth_client_id,
                 invoice_sender_by_login, is_default, is_active, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId,
            $normalized['name'],
            $normalized['code'],
            $normalized['from_email'],
            $normalized['from_name'],
            $normalized['reply_to_email'],
            $normalized['reply_to_name'],
            $normalized['reply_to_enabled'] ? 1 : 0,
            $normalized['signing_profile_id'],
            $normalized['dkim_domain'],
            $normalized['dkim_selector'],
            $normalized['dkim_enabled'] ? 1 : 0,
            $normalized['transport_type'],
            $normalized['smtp_host'],
            $normalized['smtp_port'],
            $normalized['smtp_encryption'],
            $normalized['smtp_auth_enabled'] ? 1 : 0,
            $normalized['smtp_auth_type'],
            $normalized['smtp_username'],
            $normalized['smtp_password_enc'],
            $normalized['smtp_verify_peer'] ? 1 : 0,
            $normalized['smtp_verify_peer_name'] ? 1 : 0,
            $normalized['smtp_allow_self_signed'] ? 1 : 0,
            $normalized['smtp_timeout'],
            $normalized['smtp_keepalive'] ? 1 : 0,
            $normalized['sendmail_command'],
            $normalized['imap_sent_enabled'] ? 1 : 0,
            $normalized['imap_host'],
            $normalized['imap_port'],
            $normalized['imap_encryption'],
            $normalized['imap_validate_cert'] ? 1 : 0,
            $normalized['imap_username'],
            $normalized['imap_password_enc'],
            $normalized['imap_folder'],
            $normalized['imap_create_folder'] ? 1 : 0,
            $normalized['imap_mark_seen'] ? 1 : 0,
            $normalized['imap_timeout'],
            $normalized['imap_on_failure'],
            $normalized['imap_auth_mode'],
            $normalized['imap_oauth_tenant_id'],
            $normalized['imap_oauth_client_id'],
            $normalized['invoice_sender_by_login'] ? 1 : 0,
            $normalized['is_default'] ? 1 : 0,
            $normalized['is_active'] ? 1 : 0,
            $createdBy,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();
        if ($normalized['imap_auth_mode'] === ImapAuthSettings::MICROSOFT) {
            $this->db->pdo()->prepare(
                'UPDATE email_profiles SET imap_oauth_client_secret_enc = ? WHERE supplier_id = ? AND id = ?'
            )->execute([
                ImapAuthSettings::encryptedSecret($this->secrets, $normalized, $supplierId, $id, ImapAuthSettings::SENT, 'imap_'),
                $supplierId, $id,
            ]);
        }

        if ($normalized['is_default']) {
            $this->clearOtherDefaults($supplierId, $id);
        }

        return $id;
    }

    /**
     * @param array<string,mixed> $changes
     */
    public function updateProfile(int $supplierId, int $profileId, array $changes): bool
    {
        return $this->writeProfile(fn (): bool => $this->persistProfileChanges($supplierId, $profileId, $changes));
    }

    /** @param array<string,mixed> $changes */
    private function persistProfileChanges(int $supplierId, int $profileId, array $changes): bool
    {
        $row = $this->profileRow($supplierId, $profileId, lock: true);
        if ($row === null) {
            return false;
        }
        $current = $this->hydrate($row);
        $currentWithSecret = $this->hydrate($row, true);

        $merged = $current;
        foreach ($changes as $key => $value) {
            $merged[$key] = $value;
        }
        $merged = $this->withStoredSecrets($merged, $changes, $current, $currentWithSecret);
        if (!array_key_exists('reply_to_enabled', $changes) && array_key_exists('reply_to_email', $changes)) {
            $merged['reply_to_enabled'] = trim((string) ($changes['reply_to_email'] ?? '')) !== '';
        }
        if (!array_key_exists('dkim_enabled', $changes)
            && (array_key_exists('dkim_domain', $changes) || array_key_exists('dkim_selector', $changes))
        ) {
            $merged['dkim_enabled'] = trim((string) ($merged['dkim_domain'] ?? '')) !== ''
                || trim((string) ($merged['dkim_selector'] ?? '')) !== '';
        }
        $normalized = $this->normalize($supplierId, $merged, true, $profileId, $currentWithSecret);

        $stmt = $this->db->pdo()->prepare(
            'UPDATE email_profiles
                SET name = ?, code = ?, from_email = ?, from_name = ?,
                    reply_to_email = ?, reply_to_name = ?, reply_to_enabled = ?, signing_profile_id = ?,
                    dkim_domain = ?, dkim_selector = ?, dkim_enabled = ?,
                    transport_type = ?, smtp_host = ?, smtp_port = ?, smtp_encryption = ?,
                    smtp_auth_enabled = ?, smtp_auth_type = ?, smtp_username = ?, smtp_password_enc = ?,
                    smtp_verify_peer = ?, smtp_verify_peer_name = ?, smtp_allow_self_signed = ?,
                    smtp_timeout = ?, smtp_keepalive = ?, sendmail_command = ?,
                    imap_sent_enabled = ?, imap_host = ?, imap_port = ?, imap_encryption = ?,
                    imap_validate_cert = ?, imap_username = ?, imap_password_enc = ?,
                    imap_folder = ?, imap_create_folder = ?, imap_mark_seen = ?,
                    imap_timeout = ?, imap_on_failure = ?, imap_auth_mode = ?,
                    imap_oauth_tenant_id = ?, imap_oauth_client_id = ?, imap_oauth_client_secret_enc = ?,
                    invoice_sender_by_login = ?, is_default = ?, is_active = ?
              WHERE supplier_id = ? AND id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([
            $normalized['name'],
            $normalized['code'],
            $normalized['from_email'],
            $normalized['from_name'],
            $normalized['reply_to_email'],
            $normalized['reply_to_name'],
            $normalized['reply_to_enabled'] ? 1 : 0,
            $normalized['signing_profile_id'],
            $normalized['dkim_domain'],
            $normalized['dkim_selector'],
            $normalized['dkim_enabled'] ? 1 : 0,
            $normalized['transport_type'],
            $normalized['smtp_host'],
            $normalized['smtp_port'],
            $normalized['smtp_encryption'],
            $normalized['smtp_auth_enabled'] ? 1 : 0,
            $normalized['smtp_auth_type'],
            $normalized['smtp_username'],
            $normalized['smtp_password_enc'],
            $normalized['smtp_verify_peer'] ? 1 : 0,
            $normalized['smtp_verify_peer_name'] ? 1 : 0,
            $normalized['smtp_allow_self_signed'] ? 1 : 0,
            $normalized['smtp_timeout'],
            $normalized['smtp_keepalive'] ? 1 : 0,
            $normalized['sendmail_command'],
            $normalized['imap_sent_enabled'] ? 1 : 0,
            $normalized['imap_host'],
            $normalized['imap_port'],
            $normalized['imap_encryption'],
            $normalized['imap_validate_cert'] ? 1 : 0,
            $normalized['imap_username'],
            $normalized['imap_password_enc'],
            $normalized['imap_folder'],
            $normalized['imap_create_folder'] ? 1 : 0,
            $normalized['imap_mark_seen'] ? 1 : 0,
            $normalized['imap_timeout'],
            $normalized['imap_on_failure'],
            $normalized['imap_auth_mode'],
            $normalized['imap_oauth_tenant_id'],
            $normalized['imap_oauth_client_id'],
            ImapAuthSettings::encryptedSecret($this->secrets, $normalized, $supplierId, $profileId, ImapAuthSettings::SENT, 'imap_'),
            $normalized['invoice_sender_by_login'] ? 1 : 0,
            $normalized['is_default'] ? 1 : 0,
            $normalized['is_active'] ? 1 : 0,
            $supplierId,
            $profileId,
        ]);

        if ($normalized['is_default']) {
            $this->clearOtherDefaults($supplierId, $profileId);
        }

        return $stmt->rowCount() > 0;
    }

    /** @template T @param callable():T $operation @return T */
    private function writeProfile(callable $operation): mixed
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Připraví runtime profil z neuloženého formuláře. Slouží pro test odeslání
     * bez zápisu do `email_profiles`.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function profileForDraftTest(int $supplierId, array $data, ?int $profileId = null): array
    {
        $draft = $data;
        if ($profileId !== null) {
            $current = $this->findProfile($supplierId, $profileId);
            if ($current === null) {
                throw new \InvalidArgumentException('E-mailový profil nenalezen.');
            }
            $currentWithSecret = $this->findProfile($supplierId, $profileId, false, true);

            $draft = $current;
            foreach ($data as $key => $value) {
                $draft[$key] = $value;
            }
            $draft = $this->withStoredSecrets($draft, $data, $current, $currentWithSecret);
        }

        if (!array_key_exists('reply_to_enabled', $data) && array_key_exists('reply_to_email', $data)) {
            $draft['reply_to_enabled'] = trim((string) ($data['reply_to_email'] ?? '')) !== '';
        }
        if (!array_key_exists('dkim_enabled', $data)
            && (array_key_exists('dkim_domain', $data) || array_key_exists('dkim_selector', $data))
        ) {
            $draft['dkim_enabled'] = trim((string) ($draft['dkim_domain'] ?? '')) !== ''
                || trim((string) ($draft['dkim_selector'] ?? '')) !== '';
        }

        $normalized = $this->normalize($supplierId, $draft, $profileId !== null, $profileId, $currentWithSecret ?? []);
        $normalized['id'] = $profileId;
        $normalized['supplier_id'] = $supplierId;

        return $normalized;
    }

    /**
     * Připraví IMAP nastavení z rozpracovaného formuláře pro procházení složek.
     * Nevyžaduje vyplněný celý odesílací profil, pouze údaje nutné pro IMAP.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function imapProbeSettingsForDraft(int $supplierId, array $data, ?int $profileId = null): array
    {
        $draft = $data;
        if ($profileId !== null) {
            $current = $this->findProfile($supplierId, $profileId);
            if ($current === null) {
                throw new \InvalidArgumentException('E-mailový profil nenalezen.');
            }
            $currentWithSecret = $this->findProfile($supplierId, $profileId, false, true);
            $draft = $current;
            foreach ($data as $key => $value) {
                $draft[$key] = $value;
            }
            $draft = $this->withStoredSecrets($draft, $data, $current, $currentWithSecret, imapProbe: true);
        }

        $auth = ImapAuthSettings::normalize($draft, $currentWithSecret ?? [], 'imap_');
        $draft = array_replace($draft, $auth);
        $password = $this->nullableString($draft['imap_password'] ?? null, 'imap_password', 255);
        if ($auth['imap_auth_mode'] === ImapAuthSettings::PASSWORD && $password === null) {
            throw new \InvalidArgumentException('Pole imap_password je pro načtení složek povinné.');
        }

        return [
            'supplier_id' => $supplierId,
            'id' => $profileId,
            'imap_sent_enabled' => true,
            'imap_host' => $this->nonEmpty((string) ($draft['imap_host'] ?? ''), 'imap_host', 190),
            'imap_port' => $this->imapPort($draft['imap_port'] ?? null),
            'imap_encryption' => $this->oneOf((string) ($draft['imap_encryption'] ?? 'ssl'), self::IMAP_ENCRYPTIONS, 'imap_encryption'),
            'imap_validate_cert' => (bool) ($draft['imap_validate_cert'] ?? true),
            'imap_username' => $this->nonEmpty((string) ($draft['imap_username'] ?? ''), 'imap_username', 190),
            'imap_password' => $password,
            'imap_folder' => $this->nonEmpty((string) ($draft['imap_folder'] ?? 'Sent'), 'imap_folder', 190),
            'imap_create_folder' => (bool) ($draft['imap_create_folder'] ?? false),
            'imap_mark_seen' => (bool) ($draft['imap_mark_seen'] ?? true),
            'imap_timeout' => max(1, min(300, (int) ($draft['imap_timeout'] ?? 30))),
            'imap_on_failure' => $this->oneOf((string) ($draft['imap_on_failure'] ?? 'log_only'), self::IMAP_ON_FAILURES, 'imap_on_failure'),
        ] + $auth;
    }

    public function softDeleteProfile(int $supplierId, int $profileId): bool
    {
        $code = $this->deletedProfileCode($supplierId, $profileId);
        $stmt = $this->db->pdo()->prepare(
            'UPDATE email_profiles
                SET code = ?, deleted_at = CURRENT_TIMESTAMP, is_active = 0, is_default = 0, imap_oauth_client_secret_enc = NULL
              WHERE supplier_id = ? AND id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$code, $supplierId, $profileId]);

        return $stmt->rowCount() > 0;
    }

    private function clearOtherDefaults(int $supplierId, int $profileId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE email_profiles
                SET is_default = 0
              WHERE supplier_id = ? AND id <> ? AND deleted_at IS NULL'
        );
        $stmt->execute([$supplierId, $profileId]);
    }

    /**
     * @param array<string,mixed> $data
     * @return array{
     *   name:string,code:string,from_email:string,from_name:?string,
     *   reply_to_email:?string,reply_to_name:?string,reply_to_enabled:bool,signing_profile_id:?int,
     *   dkim_domain:?string,dkim_selector:?string,dkim_enabled:bool,
     *   transport_type:string,smtp_host:?string,smtp_port:?int,smtp_encryption:string,
     *   smtp_auth_enabled:bool,smtp_auth_type:string,smtp_username:?string,smtp_password_enc:?string,
     *   smtp_password:?string,
     *   smtp_verify_peer:bool,smtp_verify_peer_name:bool,smtp_allow_self_signed:bool,
     *   smtp_timeout:?int,smtp_keepalive:bool,sendmail_command:?string,
     *   imap_sent_enabled:bool,imap_host:?string,imap_port:?int,imap_encryption:string,
     *   imap_validate_cert:bool,imap_username:?string,imap_password_enc:?string,
     *   imap_password:?string,imap_folder:?string,imap_create_folder:bool,
     *   imap_mark_seen:bool,imap_timeout:int,imap_on_failure:string,
     *   invoice_sender_by_login:bool,is_default:bool,is_active:bool
     * }
     */
    private function normalize(int $supplierId, array $data, bool $updating, ?int $profileId = null, array $current = []): array
    {
        $name = $this->nonEmpty((string) ($data['name'] ?? ''), 'name', 120);
        $code = $this->code((string) ($data['code'] ?? ''));
        $fromEmail = $this->email((string) ($data['from_email'] ?? ''), 'from_email');
        $fromName = $this->nullableString($data['from_name'] ?? null, 'from_name', 120);
        $replyToEmail = $this->nullableEmail($data['reply_to_email'] ?? null, 'reply_to_email');
        $replyToName = $this->nullableString($data['reply_to_name'] ?? null, 'reply_to_name', 120);
        $replyToEnabled = (bool) ($data['reply_to_enabled'] ?? ($replyToEmail !== null));
        if (!$replyToEnabled) {
            $replyToEmail = null;
            $replyToName = null;
        } elseif ($replyToEmail === null) {
            throw new \InvalidArgumentException('Při zapnutém Reply-To je pole reply_to_email povinné.');
        }
        $signingProfileId = $this->nullableInt($data['signing_profile_id'] ?? null);
        if ($signingProfileId !== null) {
            $this->assertSigningProfile($supplierId, $signingProfileId);
        }

        $dkimDomain = $this->nullableDomain($data['dkim_domain'] ?? null, 'dkim_domain', 190);
        $dkimSelector = $this->nullableToken($data['dkim_selector'] ?? null, 'dkim_selector', 80);
        $dkimEnabled = (bool) ($data['dkim_enabled'] ?? ($dkimDomain !== null || $dkimSelector !== null));
        if (!$dkimEnabled) {
            $dkimDomain = null;
            $dkimSelector = null;
        } elseif ($dkimDomain === null || $dkimSelector === null) {
            throw new \InvalidArgumentException('Při zapnutém DKIM jsou pole dkim_domain a dkim_selector povinná.');
        }

        $transportType = $this->oneOf((string) ($data['transport_type'] ?? 'global'), self::TRANSPORT_TYPES, 'transport_type');
        $smtpHost = null;
        $smtpPort = null;
        $smtpEncryption = 'tls';
        $smtpAuthEnabled = false;
        $smtpAuthType = 'PLAIN';
        $smtpUsername = null;
        $smtpPassword = null;
        $smtpPasswordEnc = null;
        $smtpVerifyPeer = true;
        $smtpVerifyPeerName = true;
        $smtpAllowSelfSigned = false;
        $smtpTimeout = null;
        $smtpKeepalive = false;
        $sendmailCommand = null;
        $imapSentEnabled = (bool) ($data['imap_sent_enabled'] ?? false);
        $imapAuth = ImapAuthSettings::normalize($imapSentEnabled ? $data : [], $current, 'imap_');
        $data = array_replace($data, $imapAuth);
        $imapHost = null;
        $imapPort = null;
        $imapEncryption = 'ssl';
        $imapValidateCert = true;
        $imapUsername = null;
        $imapPassword = null;
        $imapPasswordEnc = null;
        $imapFolder = null;
        $imapCreateFolder = false;
        $imapMarkSeen = true;
        $imapTimeout = 30;
        $imapOnFailure = 'log_only';

        if ($transportType === 'smtp') {
            $smtpHost = $this->nonEmpty((string) ($data['smtp_host'] ?? ''), 'smtp_host', 190);
            $smtpPort = $this->smtpPort($data['smtp_port'] ?? null);
            $smtpEncryption = $this->oneOf((string) ($data['smtp_encryption'] ?? 'tls'), self::SMTP_ENCRYPTIONS, 'smtp_encryption');
            $smtpAuthEnabled = (bool) ($data['smtp_auth_enabled'] ?? false);
            $smtpAuthType = $this->oneOf(strtoupper((string) ($data['smtp_auth_type'] ?? 'PLAIN')), self::SMTP_AUTH_TYPES, 'smtp_auth_type');
            $smtpVerifyPeer = (bool) ($data['smtp_verify_peer'] ?? true);
            $smtpVerifyPeerName = (bool) ($data['smtp_verify_peer_name'] ?? true);
            $smtpAllowSelfSigned = (bool) ($data['smtp_allow_self_signed'] ?? false);
            $smtpTimeout = max(1, min(300, (int) ($data['smtp_timeout'] ?? 30)));
            $smtpKeepalive = (bool) ($data['smtp_keepalive'] ?? false);
            if ($smtpAuthEnabled) {
                $smtpUsername = $this->nonEmpty((string) ($data['smtp_username'] ?? ''), 'smtp_username', 190);
                $smtpPassword = $this->nullableString($data['smtp_password'] ?? null, 'smtp_password', self::SMTP_SECRET_MAX_LENGTH);
                if ($smtpPassword === null) {
                    throw new \InvalidArgumentException('Při zapnutém SMTP ověření je pole smtp_password povinné.');
                }
                $smtpPasswordEnc = $this->secrets->encrypt($smtpPassword);
            }
        } elseif ($transportType === 'sendmail') {
            $sendmailCommand = $this->nullableString($data['sendmail_command'] ?? null, 'sendmail_command', 255);
            if ($sendmailCommand !== null) {
                $sendmailCommand = $this->validateSendmailCommand($sendmailCommand);
            }
        }

        if ($imapSentEnabled) {
            $imapHost = $this->nonEmpty((string) ($data['imap_host'] ?? ''), 'imap_host', 190);
            $imapPort = $this->imapPort($data['imap_port'] ?? null);
            $imapEncryption = $this->oneOf((string) ($data['imap_encryption'] ?? 'ssl'), self::IMAP_ENCRYPTIONS, 'imap_encryption');
            $imapValidateCert = (bool) ($data['imap_validate_cert'] ?? true);
            $imapUsername = $this->nonEmpty((string) ($data['imap_username'] ?? ''), 'imap_username', 190);
            $imapPassword = $this->nullableString($data['imap_password'] ?? null, 'imap_password', 255);
            if ($imapAuth['imap_auth_mode'] === ImapAuthSettings::PASSWORD) {
                if ($imapPassword === null) {
                    throw new \InvalidArgumentException('Při zapnutém ukládání do IMAP je pole imap_password povinné.');
                }
                $imapPasswordEnc = $this->secrets->encrypt($imapPassword);
            }
            $imapFolder = $this->nonEmpty((string) ($data['imap_folder'] ?? 'Sent'), 'imap_folder', 190);
            $imapCreateFolder = (bool) ($data['imap_create_folder'] ?? false);
            $imapMarkSeen = (bool) ($data['imap_mark_seen'] ?? true);
            $imapTimeout = max(1, min(300, (int) ($data['imap_timeout'] ?? 30)));
            $imapOnFailure = $this->oneOf((string) ($data['imap_on_failure'] ?? 'log_only'), self::IMAP_ON_FAILURES, 'imap_on_failure');
        }

        $isActive = (bool) ($data['is_active'] ?? true);
        $byLogin = filter_var($data['invoice_sender_by_login'] ?? false, FILTER_VALIDATE_BOOL);
        $isDefault = (bool) ($data['is_default'] ?? (!$byLogin && !$updating && $isActive && !$this->hasAnyActiveProfile($supplierId)));
        // Výchozí profil nese upomínky a automatické e-maily firmy. Kdyby se přepnul na osobní,
        // firma by zůstala bez výchozího profilu a pošta by tiše přešla na globální SMTP.
        if ($byLogin && $updating && !empty($current['is_default'])) {
            throw new \InvalidArgumentException('Profil je výchozí pro celou firmu. Nejdřív nastavte jako výchozí jiný profil, potom u tohoto zapněte odesílání faktur podle přihlášení.');
        }
        if ($byLogin && $isDefault) {
            throw new \InvalidArgumentException('Osobní profil pro odesílání faktur nemůže být výchozí pro celou firmu.');
        }
        if ($isDefault && !$isActive) {
            throw new \InvalidArgumentException('Neaktivní e-mailový profil nemůže být výchozí.');
        }

        return [
            'name' => $name,
            'code' => $code,
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'reply_to_email' => $replyToEmail,
            'reply_to_name' => $replyToName,
            'reply_to_enabled' => $replyToEnabled,
            'signing_profile_id' => $signingProfileId,
            'dkim_domain' => $dkimDomain,
            'dkim_selector' => $dkimSelector,
            'dkim_enabled' => $dkimEnabled,
            'transport_type' => $transportType,
            'smtp_host' => $smtpHost,
            'smtp_port' => $smtpPort,
            'smtp_encryption' => $smtpEncryption,
            'smtp_auth_enabled' => $smtpAuthEnabled,
            'smtp_auth_type' => $smtpAuthType,
            'smtp_username' => $smtpUsername,
            'smtp_password' => $smtpPassword,
            'smtp_password_enc' => $smtpPasswordEnc,
            'smtp_verify_peer' => $smtpVerifyPeer,
            'smtp_verify_peer_name' => $smtpVerifyPeerName,
            'smtp_allow_self_signed' => $smtpAllowSelfSigned,
            'smtp_timeout' => $smtpTimeout,
            'smtp_keepalive' => $smtpKeepalive,
            'sendmail_command' => $sendmailCommand,
            'imap_sent_enabled' => $imapSentEnabled,
            'imap_host' => $imapHost,
            'imap_port' => $imapPort,
            'imap_encryption' => $imapEncryption,
            'imap_validate_cert' => $imapValidateCert,
            'imap_username' => $imapUsername,
            'imap_password' => $imapPassword,
            'imap_password_enc' => $imapPasswordEnc,
            'imap_folder' => $imapFolder,
            'imap_create_folder' => $imapCreateFolder,
            'imap_mark_seen' => $imapMarkSeen,
            'imap_timeout' => $imapTimeout,
            'imap_on_failure' => $imapOnFailure,
            'invoice_sender_by_login' => $byLogin,
            'is_default' => $isDefault,
            'is_active' => $isActive,
        ] + $imapAuth;
    }

    private function assertSigningProfile(int $supplierId, int $profileId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT allowed_usages_json, owner_user_id, is_active
               FROM signing_profiles
              WHERE supplier_id = ? AND id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$supplierId, $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['is_active'] !== 1 || $row['owner_user_id'] !== null) {
            throw new \InvalidArgumentException('S/MIME podpisový profil není dostupný pro tohoto dodavatele.');
        }
        $usages = json_decode((string) $row['allowed_usages_json'], true);
        if (!is_array($usages) || !in_array('email_smime', $usages, true)) {
            throw new \InvalidArgumentException('Vybraný podpisový profil nepodporuje S/MIME e-mail.');
        }
    }

    private function hasAnyActiveProfile(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM email_profiles
              WHERE supplier_id = ? AND deleted_at IS NULL AND is_active = 1
              LIMIT 1'
        );
        $stmt->execute([$supplierId]);

        return $stmt->fetchColumn() !== false;
    }

    private function deletedProfileCode(int $supplierId, int $profileId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT code FROM email_profiles WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $profileId]);
        $code = (string) ($stmt->fetchColumn() ?: ('profile-' . $profileId));
        $suffix = '__deleted_' . bin2hex(random_bytes(4));
        $prefixLength = max(0, 80 - strlen($suffix));

        return substr($code, 0, $prefixLength) . $suffix;
    }

    private function nonEmpty(string $value, string $field, int $max): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new \InvalidArgumentException("Pole '{$field}' je povinné.");
        }
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException("Pole '{$field}' je příliš dlouhé.");
        }

        return $value;
    }

    private function code(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{1,79}$/', $value)) {
            throw new \InvalidArgumentException('Kód profilu smí obsahovat jen malá písmena, číslice, pomlčku a podtržítko.');
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     */
    private function oneOf(string $value, array $allowed, string $field): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException("Pole '{$field}' má neplatnou hodnotu.");
        }

        return $value;
    }

    private function email(string $value, string $field): string
    {
        $value = trim($value);
        if ($value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException("Pole '{$field}' musí být platný e-mail.");
        }

        return strtolower($value);
    }

    /**
     * Přísná validace vlastního sendmail příkazu. Symfony SendmailTransport spouští
     * příkaz přes proc_open — volný text = riziko RCE (např. „/bin/sh -c '…|sh' -bs").
     * Proto: žádné shell metaznaky, absolutní cesta na sendmail-kompatibilní binárku,
     * povinné -bs/-t a jen jednoduché přepínače/hodnoty jako argumenty.
     */
    private function validateSendmailCommand(string $command): string
    {
        $command = trim($command);

        if (preg_match('/[;|&$><`(){}\\\\\'"\r\n]/', $command) === 1) {
            throw new \InvalidArgumentException('Pole \'sendmail_command\' obsahuje nepovolené znaky.');
        }

        $parts = preg_split('/\s+/', $command) ?: [];
        $binary = $parts[0] ?? '';
        if ($binary === '' || $binary[0] !== '/') {
            throw new \InvalidArgumentException('Pole \'sendmail_command\' musí začínat absolutní cestou k binárce (např. /usr/sbin/sendmail -bs).');
        }

        $basename = strtolower(basename($binary));
        if (preg_match('/^(sendmail|msmtp|ssmtp|exim|postfix)$/', $basename) !== 1) {
            throw new \InvalidArgumentException('Pole \'sendmail_command\' musí ukazovat na sendmail-kompatibilní binárku (sendmail/msmtp/ssmtp).');
        }

        // Symfony SendmailTransport vyžaduje -bs nebo -t; zároveň to vyloučí příkazy,
        // které nejsou skutečný sendmail transport.
        if (!in_array('-bs', $parts, true) && !in_array('-t', $parts, true)) {
            throw new \InvalidArgumentException('Pole \'sendmail_command\' musí obsahovat -bs nebo -t.');
        }

        foreach (array_slice($parts, 1) as $arg) {
            if (preg_match('/^-{1,2}[A-Za-z0-9][A-Za-z0-9_-]*$/', $arg) !== 1
                && preg_match('/^[A-Za-z0-9@._\/-]+$/', $arg) !== 1) {
                throw new \InvalidArgumentException('Pole \'sendmail_command\' obsahuje neplatný argument: ' . $arg);
            }
        }

        return $command;
    }

    private function nullableEmail(mixed $value, string $field): ?string
    {
        $value = $this->nullableString($value, $field, 190);
        return $value !== null ? $this->email($value, $field) : null;
    }

    private function nullableString(mixed $value, string $field, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException("Pole '{$field}' je příliš dlouhé.");
        }

        return $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $int = (int) $value;
        return $int > 0 ? $int : null;
    }

    private function nullableDomain(mixed $value, string $field, int $max): ?string
    {
        $value = $this->nullableString($value, $field, $max);
        if ($value === null) {
            return null;
        }
        $value = strtolower($value);
        if (!preg_match('/^(?=.{1,190}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $value)) {
            throw new \InvalidArgumentException("Pole '{$field}' musí být platná doména.");
        }

        return $value;
    }

    private function nullableToken(mixed $value, string $field, int $max): ?string
    {
        $value = $this->nullableString($value, $field, $max);
        if ($value === null) {
            return null;
        }
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $value)) {
            throw new \InvalidArgumentException("Pole '{$field}' obsahuje nepovolené znaky.");
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function hydrate(array $row, bool $includeSecret = false): array
    {
        $passwordEnc = trim((string) ($row['smtp_password_enc'] ?? ''));
        $imapPasswordEnc = trim((string) ($row['imap_password_enc'] ?? ''));
        $profile = [
            'id' => (int) $row['id'],
            'supplier_id' => (int) $row['supplier_id'],
            'name' => (string) $row['name'],
            'code' => (string) $row['code'],
            'from_email' => (string) $row['from_email'],
            'from_name' => $row['from_name'] !== null ? (string) $row['from_name'] : null,
            'reply_to_email' => $row['reply_to_email'] !== null ? (string) $row['reply_to_email'] : null,
            'reply_to_name' => $row['reply_to_name'] !== null ? (string) $row['reply_to_name'] : null,
            'reply_to_enabled' => (int) ($row['reply_to_enabled'] ?? 0) === 1,
            'signing_profile_id' => $row['signing_profile_id'] !== null ? (int) $row['signing_profile_id'] : null,
            'signing_profile_name' => $row['signing_profile_name'] !== null ? (string) $row['signing_profile_name'] : null,
            'signing_profile_code' => $row['signing_profile_code'] !== null ? (string) $row['signing_profile_code'] : null,
            'dkim_domain' => $row['dkim_domain'] !== null ? (string) $row['dkim_domain'] : null,
            'dkim_selector' => $row['dkim_selector'] !== null ? (string) $row['dkim_selector'] : null,
            'dkim_enabled' => (int) ($row['dkim_enabled'] ?? 0) === 1,
            'transport_type' => (string) ($row['transport_type'] ?? 'global'),
            'smtp_host' => ($row['smtp_host'] ?? null) !== null ? (string) $row['smtp_host'] : null,
            'smtp_port' => ($row['smtp_port'] ?? null) !== null ? (int) $row['smtp_port'] : null,
            'smtp_encryption' => (string) ($row['smtp_encryption'] ?? 'tls'),
            'smtp_auth_enabled' => (int) ($row['smtp_auth_enabled'] ?? 0) === 1,
            'smtp_auth_type' => (string) ($row['smtp_auth_type'] ?? 'PLAIN'),
            'smtp_username' => ($row['smtp_username'] ?? null) !== null ? (string) $row['smtp_username'] : null,
            'has_smtp_password' => $passwordEnc !== '',
            'smtp_verify_peer' => (int) ($row['smtp_verify_peer'] ?? 1) === 1,
            'smtp_verify_peer_name' => (int) ($row['smtp_verify_peer_name'] ?? 1) === 1,
            'smtp_allow_self_signed' => (int) ($row['smtp_allow_self_signed'] ?? 0) === 1,
            'smtp_timeout' => ($row['smtp_timeout'] ?? null) !== null ? (int) $row['smtp_timeout'] : null,
            'smtp_keepalive' => (int) ($row['smtp_keepalive'] ?? 0) === 1,
            'sendmail_command' => ($row['sendmail_command'] ?? null) !== null ? (string) $row['sendmail_command'] : null,
            'imap_sent_enabled' => (int) ($row['imap_sent_enabled'] ?? 0) === 1,
            'imap_host' => ($row['imap_host'] ?? null) !== null ? (string) $row['imap_host'] : null,
            'imap_port' => ($row['imap_port'] ?? null) !== null ? (int) $row['imap_port'] : null,
            'imap_encryption' => (string) ($row['imap_encryption'] ?? 'ssl'),
            'imap_validate_cert' => (int) ($row['imap_validate_cert'] ?? 1) === 1,
            'imap_username' => ($row['imap_username'] ?? null) !== null ? (string) $row['imap_username'] : null,
            'has_imap_password' => $imapPasswordEnc !== '',
            'imap_auth_mode' => (string) ($row['imap_auth_mode'] ?? ImapAuthSettings::PASSWORD),
            'imap_oauth_tenant_id' => $row['imap_oauth_tenant_id'] ?? null,
            'imap_oauth_client_id' => $row['imap_oauth_client_id'] ?? null,
            'has_imap_oauth_client_secret' => !empty($row['imap_oauth_client_secret_enc']),
            'imap_folder' => ($row['imap_folder'] ?? null) !== null ? (string) $row['imap_folder'] : null,
            'imap_create_folder' => (int) ($row['imap_create_folder'] ?? 0) === 1,
            'imap_mark_seen' => (int) ($row['imap_mark_seen'] ?? 1) === 1,
            'imap_timeout' => (int) ($row['imap_timeout'] ?? 30),
            'imap_on_failure' => (string) ($row['imap_on_failure'] ?? 'log_only'),
            'invoice_sender_by_login' => !empty($row['invoice_sender_by_login']),
            'is_default' => (int) $row['is_default'] === 1,
            'is_active' => (int) $row['is_active'] === 1,
            'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'deleted_at' => $row['deleted_at'] !== null ? (string) $row['deleted_at'] : null,
        ];

        if ($includeSecret && $passwordEnc !== '') {
            $profile['smtp_password'] = $this->secrets->decrypt($passwordEnc);
        }
        if ($includeSecret && $imapPasswordEnc !== '') {
            $profile['imap_password'] = $this->secrets->decrypt($imapPasswordEnc);
        }

        if ($includeSecret) {
            $profile['imap_oauth_client_secret_enc'] = $row['imap_oauth_client_secret_enc'] ?? null;
        }

        return $profile;
    }
}
