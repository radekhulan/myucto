<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Upozornění k napojení, které se ukazuje vedle stavu synchronizace.
 *
 * Uložené upozornění z posledního úspěšného načtení ({@see BankSyncNoticeProvider}) má přednost.
 * Jinak se u ČSOB hlásí dlouhé ticho: od připojení uplynulo aspoň {@see QUIET_WORKING_DAYS}
 * pracovních dní a banka zatím nedodala žádný výpis ani avízo. ČSOB bez pohybu soubor nevytváří,
 * proto jde jen o upozornění, a jakmile data jednou přijdou, ticho se už nehlásí.
 */
final class BankSyncNotice
{
    public const QUIET_WORKING_DAYS = 5;
    public const CSOB_FORMAT_UNSUPPORTED = 'csob_format_unsupported';
    public const CSOB_NO_FILES_SINCE_CONNECT = 'csob_no_files_since_connect';

    /** @return array{code:string,detail:?string}|null */
    public static function resolve(array $row, \DateTimeImmutable $today): ?array
    {
        $code = trim((string) ($row['last_sync_notice_code'] ?? ''));
        if ($code !== '') {
            $detail = trim((string) ($row['last_sync_notice_detail'] ?? ''));
            return ['code' => $code, 'detail' => $detail !== '' ? $detail : null];
        }
        if (($row['provider'] ?? null) !== 'csob' || empty($row['enabled']) || empty($row['has_token'])
            || trim((string) ($row['data_received_at'] ?? '')) !== '' || ($row['last_sync_status'] ?? null) === 'error') {
            return null;
        }
        $validated = substr(trim((string) ($row['validated_at'] ?? '')), 0, 10);
        $since = \DateTimeImmutable::createFromFormat('!Y-m-d', $validated, $today->getTimezone());
        if ($since === false || $since->format('Y-m-d') !== $validated) return null;
        if (self::workingDaysAfter($since, $today) < self::QUIET_WORKING_DAYS) return null;
        return ['code' => self::CSOB_NO_FILES_SINCE_CONNECT, 'detail' => $validated];
    }

    /** Pracovní dny po dni `$since` až do `$today` včetně. */
    private static function workingDaysAfter(\DateTimeImmutable $since, \DateTimeImmutable $today): int
    {
        $day = $since;
        $end = $today->setTime(0, 0);
        $count = 0;
        for ($i = 0; $i < 60 && $count < self::QUIET_WORKING_DAYS; $i++) {
            $day = $day->modify('+1 day');
            if ($day > $end) break;
            if (CzechWorkingDays::isWorkingDay($day)) $count++;
        }
        return $count;
    }
}
