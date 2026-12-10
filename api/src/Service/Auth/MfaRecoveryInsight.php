<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Přehled o tom, jak uživatel záložní kódy používá, pro UI a správce.
 *
 * Záložní kód je break-glass, ne druhý faktor na každý den. Uživatel, kterému
 * přestane fungovat přístupový klíč, se ale umí záložními kódy přihlašovat
 * týdny, aniž by si zřídil nový faktor, dokud mu kódy nedojdou. Tahle služba
 * dává aplikaci data, podle kterých ho po přihlášení navede k obnově faktoru,
 * upozorní na docházející sadu a ukáže správci, komu pomoct.
 *
 * Nic tu nerozhoduje o přístupu. Pravidla ověření drží {@see MfaStepUpService}
 * a {@see MfaRecoveryCodeService}; tady se jen čte stav.
 */
final class MfaRecoveryInsight
{
    /** Akce v auditu, kterou zapisuje přihlášení záložním kódem ({@see PasswordLoginVerifier::useRecoveryCode()}). */
    public const LOGIN_ACTION = 'auth.recovery_code_login';

    /** Okno, ve kterém se přihlášení záložním kódem počítá jako „nedávné". */
    public const RECENT_DAYS = 30;

    /** Klíč nepoužitý déle než tolik dní při přihlašování záložními kódy UI označí jako zřejmě nefunkční. */
    public const STALE_PASSKEY_DAYS = 14;

    public function __construct(
        private readonly Connection $db,
        private readonly MfaRecoveryCodeService $codes,
    ) {}

    /**
     * Pole pro `/api/auth/me`. Dotaz na sadu kódů běží jen u uživatele s MFA,
     * dotazy kolem přihlášení záložním kódem jen v session, která tak vznikla.
     *
     * @param array<string,mixed> $session řádek session z AuthMiddleware
     * @return array{
     *     auth_method: ?string,
     *     recovery_codes_remaining: ?int,
     *     recovery_codes_low: bool,
     *     recovery_login: ?array{at: ?string, factor_restored: bool}
     * }
     */
    public function sessionSummary(int $userId, array $session, bool $hasMfa, bool $totpEnabled): array
    {
        $authMethod = isset($session['auth_method']) && $session['auth_method'] !== ''
            ? (string) $session['auth_method']
            : null;
        $viaRecovery = $authMethod === 'recovery';

        $remaining = null;
        $low = false;
        if ($userId > 0 && ($hasMfa || $viaRecovery)) {
            $status = $this->codes->status($userId);
            $remaining = $status['remaining'];
            $low = $hasMfa && self::isLow($status['remaining']);
        }

        $recoveryLogin = null;
        if ($viaRecovery && $userId > 0) {
            $loginAt = self::utc((string) ($session['mfa_verified_at'] ?? ''));
            $recoveryLogin = [
                'at' => $loginAt?->format('Y-m-d\TH:i:s\Z'),
                'factor_restored' => $loginAt !== null && $this->factorAddedSince($userId, $loginAt, $totpEnabled),
            ];
        }

        return [
            'auth_method' => $authMethod,
            'recovery_codes_remaining' => $remaining,
            'recovery_codes_low' => $low,
            'recovery_login' => $recoveryLogin,
        ];
    }

    /**
     * Docházející sada: nejvýš {@see MfaRecoveryCodeService::LOW_WATERMARK} kódů,
     * včetně nuly. Prázdná sada u účtu s MFA je horší než skoro prázdná, proto
     * se na rozdíl od `status()['low']` počítá také.
     */
    public static function isLow(int $remaining): bool
    {
        return $remaining <= MfaRecoveryCodeService::LOW_WATERMARK;
    }

    /**
     * Přihlášení záložním kódem jednoho uživatele za posledních {@see RECENT_DAYS} dní.
     *
     * @return array{count:int, last_at:?string}
     */
    public function recentLogins(int $userId): array
    {
        return $this->recentLoginsByUser($userId)[$userId] ?? ['count' => 0, 'last_at' => null];
    }

    /**
     * Přihlášení záložním kódem za posledních {@see RECENT_DAYS} dní po uživatelích.
     *
     * Jde po indexu `idx_al_action (action, created_at)`: přihlášení záložním
     * kódem je v auditu vzácné, takže rozsah je malý i v instalaci s miliony
     * záznamů. Filtr na uživatele se přidá až nad tímhle rozsahem.
     *
     * @return array<int, array{count:int, last_at:?string}>
     */
    public function recentLoginsByUser(?int $userId = null): array
    {
        $sql = 'SELECT user_id, COUNT(*) AS cnt, UNIX_TIMESTAMP(MAX(created_at)) AS last_epoch
                  FROM activity_log
                 WHERE action = ? AND created_at >= NOW() - INTERVAL ' . self::RECENT_DAYS . ' DAY';
        $params = [self::LOGIN_ACTION];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $stmt = $this->db->pdo()->prepare($sql . ' GROUP BY user_id');
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['user_id'] === null) {
                continue;
            }
            $epoch = $row['last_epoch'] !== null ? (int) $row['last_epoch'] : null;
            $out[(int) $row['user_id']] = [
                'count' => (int) $row['cnt'],
                'last_at' => $epoch !== null ? gmdate('Y-m-d\TH:i:s\Z', $epoch) : null,
            ];
        }

        return $out;
    }

    /**
     * Zřídil si uživatel od přihlášení záložním kódem nový faktor?
     *
     * Passkey se pozná podle aktivního klíče založeného po přihlášení (klíč, který
     * neprošel zkušebním ověřením, server odvolá, takže se nepočítá). TOTP podle
     * auditní stopy zapnutí, protože čas zapnutí se u uživatele neukládá.
     */
    private function factorAddedSince(int $userId, \DateTimeImmutable $since, bool $totpEnabled): bool
    {
        $passkey = $this->db->pdo()->prepare(
            'SELECT 1 FROM webauthn_credentials
              WHERE user_id = ? AND revoked_at IS NULL AND created_at >= ?
              LIMIT 1'
        );
        $passkey->execute([$userId, $since->format('Y-m-d H:i:s.u')]);
        if ($passkey->fetchColumn() !== false) {
            return true;
        }
        if (!$totpEnabled) {
            return false;
        }

        $totp = $this->db->pdo()->prepare(
            "SELECT 1 FROM activity_log
              WHERE user_id = ? AND created_at >= FROM_UNIXTIME(?) AND action = 'auth.totp_enabled'
              LIMIT 1"
        );
        // Audit má TIMESTAMP v zóně spojení, přihlášení je v UTC. Přes epochu
        // porovnání nezávisí na tom, jak je spojení nastavené.
        $totp->execute([$userId, $since->getTimestamp()]);

        return $totp->fetchColumn() !== false;
    }

    private static function utc(string $value): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
            if ($parsed !== false) {
                return $parsed;
            }
        }

        return null;
    }
}
