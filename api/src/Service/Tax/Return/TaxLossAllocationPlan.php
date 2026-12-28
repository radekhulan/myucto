<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

final class TaxLossAllocationPlan
{
    /** Zpětně jde odečíst jen ztráta za období skončené ode dne účinnosti (čl. III zák. č. 299/2020 Sb.). */
    private const CARRYBACK_ENDS_FROM = '2020-06-30';

    public static function build(array $rows, int $year, float $requested, int $carryYears, int $carrybackYears, float $carrybackLimit, ?int $transitional = null): array
    {
        $requestedCents = self::cents($requested);
        if (bccomp($requestedCents, '0', 0) < 0) throw new \InvalidArgumentException('Loss allocation cannot be negative.');
        usort($rows, static fn (array $a, array $b): int => [(int) $a['origin_year'], (int) $a['id']] <=> [(int) $b['origin_year'], (int) $b['id']]);
        $available = '0'; $left = $requestedCents; $chunks = [];
        foreach ($rows as $row) {
            $origin = (int) $row['origin_year'];
            if (!self::eligibleLoss($row, $year, $carryYears, $carrybackYears, $transitional)) continue;
            $remaining = bcsub(self::cents($row['amount']), self::cents($row['applied']), 0);
            if ($origin > $year) {
                $room = bcsub(self::cents($carrybackLimit), self::cents($row['carried_back']), 0);
                if (bccomp($room, $remaining, 0) < 0) $remaining = $room;
            }
            if (bccomp($remaining, '0', 0) <= 0) continue;
            $available = bcadd($available, $remaining, 0);
            $chunk = bccomp($remaining, $left, 0) < 0 ? $remaining : $left;
            if (bccomp($chunk, '0', 0) > 0) {
                $chunks[] = ['loss_id' => (int) $row['id'], 'origin_year' => $origin, 'amount_cents' => $chunk];
                $left = bcsub($left, $chunk, 0);
            }
        }
        return ['requested_cents' => $requestedCents, 'available_cents' => $available, 'allocated_cents' => bcsub($requestedCents, $left, 0), 'unallocated_cents' => $left, 'chunks' => $chunks];
    }

    /**
     * Ztráta jde odečíst jen ve zdaňovacích obdobích (§ 34 odst. 1 ZDP). Období před změnou zdaňovacího období
     * ($transitional, § 38ma odst. 1 písm. c)) jím není: odečíst v něm nejde a do lhůty se nepočítá.
     */
    public static function eligibleOrigin(int $originYear, int $appliedYear, int $carryYears, int $carrybackYears, ?int $transitional = null): bool
    {
        if ($originYear === $appliedYear || $appliedYear === $transitional) {
            return false;
        }
        $distance = self::distance($originYear, $appliedYear, $transitional);
        return $distance >= -$carrybackYears && $distance <= $carryYears;
    }

    /**
     * {@see eligibleOrigin()} pro řádek evidence: zpětný odečet navíc vylučuje ztráta za období, které skončilo
     * před účinností novely. O tom rozhoduje skutečný konec období ({@see carrybackExcluded()}), ne jeho označení.
     *
     * @param array<string,mixed> $loss
     */
    public static function eligibleLoss(array $loss, int $appliedYear, int $carryYears, int $carrybackYears, ?int $transitional = null): bool
    {
        $origin = (int) ($loss['origin_year'] ?? 0);
        return self::eligibleOrigin($origin, $appliedYear, $carryYears, $carrybackYears, $transitional)
            && !($origin > $appliedYear && ($loss['carryback_excluded'] ?? false) === true);
    }

    /** Období vzniku ztráty skončilo dřív, než šlo ztrátu odečíst zpětně. */
    public static function carrybackExcluded(string $endsOn): bool
    {
        return substr($endsOn, 0, 10) < self::CARRYBACK_ENDS_FROM;
    }

    /** Poslední zdaňovací období, ve kterém jde ztrátu odečíst dopředu. */
    public static function lastForwardYear(int $originYear, int $carryYears, ?int $transitional = null): int
    {
        return $originYear + $carryYears + ($transitional !== null && $transitional > $originYear && $transitional <= $originYear + $carryYears ? 1 : 0);
    }

    /** Počet zdaňovacích období od vzniku ztráty k jejímu uplatnění, zpětné uplatnění záporně. */
    private static function distance(int $originYear, int $appliedYear, ?int $transitional): int
    {
        $distance = $appliedYear - $originYear;
        if ($transitional !== null && $transitional > min($originYear, $appliedYear) && $transitional < max($originYear, $appliedYear)) {
            $distance -= $distance <=> 0;
        }
        return $distance;
    }

    public static function cents(float|string $amount): string
    {
        if (is_float($amount)) {
            if (!is_finite($amount)) throw new \InvalidArgumentException('Invalid loss amount.');
            $amount = sprintf('%.2F', $amount);
        }
        if (preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/D', $amount) !== 1) throw new \InvalidArgumentException('Invalid loss amount.');
        return bcmul($amount, '100', 0);
    }

    public static function amount(string $cents): string
    {
        return bcdiv($cents, '100', 2);
    }
}
