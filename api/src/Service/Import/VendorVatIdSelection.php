<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Service\Vat\CounterpartyDic;
use MyInvoice\Support\CompanyIdNormalizer;

/**
 * Které DIČ dodavatele z vytěženého dokladu použít pro kartu dodavatele a snapshot dokladu.
 *
 * Zahraniční firma registrovaná k DPH v ČR uvádí na faktuře DIČ svého státu (DE…) i české
 * DIČ (CZ…). Model z takové faktury vybírá DIČ nekonzistentně, proto vrací všechna DIČ
 * (`vendor.vat_ids`) a výběr dělá tohle deterministické pravidlo: u tuzemského plnění
 * (české sazby DPH, bez přenesení daně, odběratel bez cizího DIČ) má přednost české DIČ,
 * protože pod ním se plnění vykazuje v KH B.2/B.3. Jinak zůstává DIČ, které model dal do
 * `dic`.
 */
final class VendorVatIdSelection
{
    /** Sazby tuzemské DPH, podle kterých se pozná plnění s českou daní. */
    private const CZECH_RATES = [21.0, 15.0, 12.0, 10.0];

    /**
     * Všechna DIČ dodavatele z vytěžení (`dic`, `vat_dic`, `vat_ids`), normalizovaná,
     * bez duplicit, v pořadí `dic` → `vat_dic` → `vat_ids`. Hodnota s více DIČ v jednom
     * řetězci („DE123456789, CZ12345678") se rozdělí.
     *
     * @param array<string,mixed> $vendor
     * @return list<string>
     */
    public static function candidates(array $vendor): array
    {
        $raw = [$vendor['dic'] ?? null, $vendor['vat_dic'] ?? null];
        foreach ((array) ($vendor['vat_ids'] ?? []) as $id) {
            $raw[] = $id;
        }
        $out = [];
        foreach ($raw as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            foreach (self::split((string) $value) as $id) {
                $out[$id] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Vendor s vybraným DIČ v `dic` a se všemi DIČ v `vat_ids` (párování karty zkouší všechna).
     *
     * @param array<string,mixed> $data celé vytěžení (vendor, customer, items, vat_recap, reverse_charge)
     * @return array<string,mixed>
     */
    public static function vendor(array $data): array
    {
        $vendor = is_array($data['vendor'] ?? null) ? $data['vendor'] : [];
        $candidates = self::candidates($vendor);
        $vendor['vat_ids'] = $candidates;
        if (CounterpartyDic::isCzech(self::prefixed($vendor['dic'] ?? null)) || !self::isDomesticSupply($data)) {
            return $vendor;
        }
        $czech = array_values(array_filter($candidates, static fn (string $id): bool => str_starts_with($id, 'CZ') && CounterpartyDic::isCzech($id)));
        if ($czech === []) {
            return $vendor;
        }
        // DIČ skupiny (CZ699…) je DIČ k DPH, ne DIČ subjektu; to patří do `vat_dic`.
        $subject = array_values(array_filter($czech, static fn (string $id): bool => !str_starts_with($id, 'CZ699')));
        $vendor['dic'] = $subject[0] ?? $czech[0];
        if (!CounterpartyDic::isCzech(self::prefixed($vendor['vat_dic'] ?? null))) {
            $vendor['vat_dic'] = $czech[0];
        }

        return $vendor;
    }

    /**
     * Tuzemské plnění s českou daní: aspoň jedna kladná sazba, všechny kladné sazby české,
     * bez přenesení daňové povinnosti a odběratel bez DIČ jiného státu.
     *
     * @param array<string,mixed> $data
     */
    public static function isDomesticSupply(array $data): bool
    {
        if (!empty($data['reverse_charge'])) {
            return false;
        }
        $customerDic = CompanyIdNormalizer::dic(isset($data['customer']['dic']) ? (string) $data['customer']['dic'] : null);
        if ($customerDic !== null && preg_match('/^[A-Z]{2}/', $customerDic) === 1 && !str_starts_with($customerDic, 'CZ')) {
            return false;
        }
        $rates = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item) && is_numeric($item['vat_rate'] ?? null)) {
                $rates[] = (float) $item['vat_rate'];
            }
        }
        foreach ((array) ($data['vat_recap'] ?? []) as $line) {
            if (is_array($line) && is_numeric($line['rate'] ?? null) && (float) ($line['vat'] ?? 1) != 0.0) {
                $rates[] = (float) $line['rate'];
            }
        }
        $positive = array_values(array_filter($rates, static fn (float $r): bool => $r > 0.0));
        if ($positive === []) {
            return false;
        }
        foreach ($positive as $rate) {
            if (!in_array(round($rate, 2), self::CZECH_RATES, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function split(string $value): array
    {
        $out = [];
        foreach (preg_split('/[,;\/|]+|\s{2,}/', $value) ?: [] as $part) {
            $id = CompanyIdNormalizer::dic($part);
            if ($id !== null && preg_match('/^(?:[A-Z]{2}[0-9A-Z]{2,13}|[0-9]{6,12})$/', $id) === 1) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** DIČ bez prefixu z vytěžení se za české považuje jen s prefixem CZ (může jít o cizí číslo). */
    private static function prefixed(mixed $dic): ?string
    {
        $id = CompanyIdNormalizer::dic(is_scalar($dic) ? (string) $dic : null);

        return $id !== null && preg_match('/^[A-Z]{2}/', $id) === 1 ? $id : null;
    }
}
