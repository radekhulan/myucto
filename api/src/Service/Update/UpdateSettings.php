<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/** Nastavení upozornění na aktualizace a automatické aktualizace. Platí pro celou instalaci. */
final class UpdateSettings
{
    public const MAX_RECIPIENTS = 20;
    public const EVENTS = [
        'available'      => 'notify_available',
        'manual_success' => 'notify_manual_success',
        'auto_success'   => 'notify_auto_success',
        'failed'         => 'notify_failed',
    ];

    public function __construct(private readonly Connection $db) {}

    /**
     * @return array{notify_available:bool,notify_manual_success:bool,notify_auto_success:bool,notify_failed:bool,
     *   recipients:list<string>,locale:string,auto_enabled:bool,auto_time:string,auto_last_date:?string,
     *   auto_last_at:?string,auto_last_result:?string,auto_last_message:?string}
     */
    public function get(): array
    {
        $r = $this->db->pdo()->query('SELECT * FROM system_update_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $recipients = json_decode((string) ($r['recipients'] ?? '[]'), true);

        return [
            'notify_available'      => (bool) ($r['notify_available'] ?? false),
            'notify_manual_success' => (bool) ($r['notify_manual_success'] ?? false),
            'notify_auto_success'   => (bool) ($r['notify_auto_success'] ?? false),
            'notify_failed'         => (bool) ($r['notify_failed'] ?? false),
            'recipients'            => array_values(array_filter(is_array($recipients) ? $recipients : [], 'is_string')),
            'locale'                => (string) ($r['locale'] ?? 'cs'),
            'auto_enabled'          => (bool) ($r['auto_enabled'] ?? false),
            'auto_time'             => (string) ($r['auto_time'] ?? '02:30'),
            'auto_last_date'        => $r['auto_last_date'] ?? null,
            'auto_last_at'          => isset($r['auto_last_at']) ? date(\DateTimeInterface::ATOM, (int) strtotime((string) $r['auto_last_at'])) : null,
            'auto_last_result'      => $r['auto_last_result'] ?? null,
            'auto_last_message'     => $r['auto_last_message'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $in
     * @throws \InvalidArgumentException s hláškou pro uživatele
     */
    public function save(array $in): void
    {
        $now = $this->get();
        $flag = static fn (string $key): int => (int) filter_var($in[$key] ?? $now[$key], FILTER_VALIDATE_BOOLEAN);
        $recipients = $now['recipients'];
        if (array_key_exists('recipients', $in)) {
            if (!is_array($in['recipients'])) throw new \InvalidArgumentException('Příjemci mají neplatný formát.');
            $recipients = self::normalizeRecipients($in['recipients']);
        }
        $flags = array_map($flag, self::EVENTS);
        if (array_sum($flags) > 0 && $recipients === []) {
            throw new \InvalidArgumentException('Zadejte aspoň jednoho příjemce upozornění.');
        }
        $time = (string) ($in['auto_time'] ?? $now['auto_time']);
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
            throw new \InvalidArgumentException('Čas automatické aktualizace zadejte ve tvaru HH:MM.');
        }
        $locale = (string) ($in['locale'] ?? $now['locale']);
        if (!in_array($locale, ['cs', 'en'], true)) throw new \InvalidArgumentException('Neplatný jazyk zpráv.');

        $this->db->pdo()->prepare('INSERT INTO system_update_settings
                (id, notify_available, notify_manual_success, notify_auto_success, notify_failed, recipients, locale, auto_enabled, auto_time)
             VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE notify_available = VALUES(notify_available), notify_manual_success = VALUES(notify_manual_success),
                notify_auto_success = VALUES(notify_auto_success), notify_failed = VALUES(notify_failed), recipients = VALUES(recipients),
                locale = VALUES(locale), auto_enabled = VALUES(auto_enabled), auto_time = VALUES(auto_time)')
            ->execute([...array_values($flags), json_encode($recipients, JSON_UNESCAPED_UNICODE), $locale, $flag('auto_enabled'), $time]);
    }

    /**
     * Zabere dnešní pokus o automatickou aktualizaci. Při souběhu uspěje jen jeden proces.
     */
    public function claimAutoDay(string $date): bool
    {
        $stmt = $this->db->pdo()->prepare('UPDATE system_update_settings SET auto_last_date = ?
            WHERE id = 1 AND auto_enabled = 1 AND (auto_last_date IS NULL OR auto_last_date < ?)');
        $stmt->execute([$date, $date]);

        return $stmt->rowCount() === 1;
    }

    public function recordAuto(string $result, ?string $message): void
    {
        $this->db->pdo()->prepare('UPDATE system_update_settings SET auto_last_at = ?, auto_last_result = ?, auto_last_message = ? WHERE id = 1')
            ->execute([date('Y-m-d H:i:s'), $result, $message]);
    }

    /**
     * @param array<mixed> $raw
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    public static function normalizeRecipients(array $raw): array
    {
        $out = [];
        foreach ($raw as $value) {
            $email = is_string($value) ? mb_strtolower(trim($value)) : '';
            if ($email === '') continue;
            if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new \InvalidArgumentException('Neplatná e-mailová adresa: ' . mb_substr(is_string($value) ? $value : '', 0, 100));
            }
            $out[$email] = true;
        }
        if (count($out) > self::MAX_RECIPIENTS) {
            throw new \InvalidArgumentException('Příjemců může být nejvýš ' . self::MAX_RECIPIENTS . '.');
        }

        return array_map('strval', array_keys($out));
    }
}
