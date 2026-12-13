<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank\Connector;

use MyInvoice\Service\Bank\Connector\BankSyncNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankSyncNoticeTest extends TestCase
{
    public function testStoredNoticeWinsAndCarriesDetail(): void
    {
        self::assertSame(['code' => 'csob_format_unsupported', 'detail' => 'VYPIS MT940'], BankSyncNotice::resolve(
            $this->row(['last_sync_notice_code' => 'csob_format_unsupported', 'last_sync_notice_detail' => 'VYPIS MT940']),
            $this->day('2026-11-03'),
        ));
        self::assertSame(['code' => 'csob_format_unsupported', 'detail' => null], BankSyncNotice::resolve(
            $this->row(['last_sync_notice_code' => 'csob_format_unsupported']), $this->day('2026-11-03'),
        ));
    }

    public function testCsobSilenceIsReportedAfterFiveWorkingDays(): void
    {
        // Připojeno v pondělí 2. 11.: do pátku 6. 11. jsou to 4 pracovní dny, v pondělí 9. 11. pět.
        self::assertNull(BankSyncNotice::resolve($this->row(), $this->day('2026-11-06')));
        self::assertNull(BankSyncNotice::resolve($this->row(), $this->day('2026-11-08')));
        self::assertSame(['code' => 'csob_no_files_since_connect', 'detail' => '2026-11-02'],
            BankSyncNotice::resolve($this->row(), $this->day('2026-11-09')));
    }

    public function testPublicHolidaysDoNotCountAsWorkingDays(): void
    {
        // Připojeno v pondělí 21. 12.: 24.–26. 12. jsou svátky, pátý pracovní den je až 30. 12.
        $row = $this->row(['validated_at' => '2026-12-21 10:00:00']);
        self::assertNull(BankSyncNotice::resolve($row, $this->day('2026-12-29')));
        self::assertSame('csob_no_files_since_connect', BankSyncNotice::resolve($row, $this->day('2026-12-30'))['code'] ?? null);
    }

    #[DataProvider('quietCases')]
    public function testSilenceIsNotReportedWhenItIsNotTheCaseOrNotCsob(array $override): void
    {
        self::assertNull(BankSyncNotice::resolve($this->row($override), $this->day('2026-11-20')));
    }

    public static function quietCases(): iterable
    {
        yield 'data už přišla' => [['data_received_at' => '2026-11-03 06:00:00']];
        yield 'jiná banka' => [['provider' => 'fio']];
        yield 'pozastaveno' => [['enabled' => false]];
        yield 'odpojeno' => [['has_token' => false]];
        yield 'poslední načtení selhalo' => [['last_sync_status' => 'error']];
        yield 'bez ověření' => [['validated_at' => null]];
    }

    private function row(array $override = []): array
    {
        return array_replace([
            'provider' => 'csob', 'enabled' => true, 'has_token' => true, 'validated_at' => '2026-11-02 14:40:14',
            'data_received_at' => null, 'last_sync_status' => 'success',
            'last_sync_notice_code' => null, 'last_sync_notice_detail' => null,
        ], $override);
    }

    private function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('Europe/Prague'));
    }
}
