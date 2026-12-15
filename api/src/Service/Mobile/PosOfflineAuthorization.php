<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use MyInvoice\Service\Auth\SecretEncryption;
use Psr\Clock\ClockInterface;

final class PosOfflineAuthorization
{
    private const VALID_SECONDS = 86400;

    public function __construct(
        private readonly SecretEncryption $encryption,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{offline_cash_token:string, offline_cash_token_expires_at:string}|array{} */
    public function issue(int $supplierId, int $userId, int $deviceId, int $registerId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $now = $this->clock->now();
        try {
            $token = $this->encryption->encryptFor((string) $now->getTimestamp(),
                self::context($supplierId, $userId, $deviceId, $registerId));
        } catch (\RuntimeException) {
            return [];
        }
        return [
            'offline_cash_token' => $token,
            'offline_cash_token_expires_at' => $now->modify('+' . self::VALID_SECONDS . ' seconds')->format(DATE_ATOM),
        ];
    }

    public function permits(string $token, int $supplierId, int $userId, int $deviceId, int $registerId,
        DateTimeImmutable $saleTime, DateTimeImmutable $profileChangedAt): bool
    {
        if ($userId <= 0 || $this->encryption->keyIdOf($token) === null || $saleTime >= $profileChangedAt) {
            return false;
        }
        try {
            $issued = $this->encryption->decryptFor($token, self::context($supplierId, $userId, $deviceId, $registerId));
        } catch (\RuntimeException) {
            return false;
        }
        return ctype_digit($issued)
            && (int) $issued < $profileChangedAt->getTimestamp()
            && $saleTime->getTimestamp() >= (int) $issued - 300
            && $saleTime->getTimestamp() < (int) $issued + self::VALID_SECONDS;
    }

    private static function context(int $supplierId, int $userId, int $deviceId, int $registerId): string
    {
        return "pos.offline-cash:$supplierId:$userId:$deviceId:$registerId";
    }
}
