<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\UnitPricePrecision;

/**
 * Prodejní cena skladové karty zadaná s DPH nebo bez DPH (migrace 2470).
 *
 * Zadaná cena s DPH je zdroj pravdy (`sale_price_with_vat`), cena bez DPH se z ní
 * dopočte na šest míst a dál ji čtou všechna místa, která pracují s cenou bez DPH
 * (cenotvorba, akce, hladiny, nacenění). Opačný směr nejde: 149,90 / 1,21 =
 * 123,884298 a zpět 149,900001, takže doklad s cenami včetně DPH by bez uložené
 * ceny s DPH dostal jinou cenu, než uživatel zadal. NULL = zadaná je cena bez DPH.
 *
 * Kdo zapisuje cenu bez DPH a cenu s DPH nepošle, cenu s DPH ruší
 * ({@see \MyInvoice\Repository\StockItemRepository}), aby nezůstala zastaralá.
 */
final class StockSalePrice
{
    private const SCALE = UnitPricePrecision::DECIMALS;

    /** Cena bez DPH z ceny s DPH podle sazby (procenta); bez sazby je stejná. */
    public static function netFromGross(string $gross, ?string $ratePercent): string
    {
        $gross = self::decimal($gross);
        $rate = $ratePercent === null || trim($ratePercent) === '' ? '0' : self::decimal($ratePercent);
        if (bccomp($rate, '0', 4) === 0) {
            return self::round($gross);
        }
        return self::round(bcdiv(bcmul($gross, '100', 12), bcadd('100', $rate, 12), 12));
    }

    /** Sazba DPH karty v procentech; NULL = karta bez sazby (cena s DPH = bez DPH). */
    public static function ratePercent(Connection $db, ?int $vatRateId): ?string
    {
        if ($vatRateId === null) {
            return null;
        }
        $stmt = $db->pdo()->prepare('SELECT rate_percent FROM vat_rates WHERE id = ?');
        $stmt->execute([$vatRateId]);
        $rate = $stmt->fetchColumn();
        return $rate === false ? null : (string) $rate;
    }

    /**
     * Ověří vstup ceny s DPH. Vrací normalizovaný řetězec, NULL pro prázdnou hodnotu.
     *
     * @throws \InvalidArgumentException
     */
    public static function parseGross(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = str_replace(',', '.', trim((string) $value));
        if (!is_numeric($text) || preg_match('/^\d{1,10}(?:\.\d+)?$/D', $text) !== 1
            || !UnitPricePrecision::isWithinPrecision($text)) {
            throw new \InvalidArgumentException('Prodejní cena s DPH musí být nezáporné číslo s nejvýše šesti desetinnými místy.');
        }
        return self::round($text);
    }

    /**
     * Doplní do dat karty dvojici cen podle toho, která je zadaná. `sale_price_with_vat`
     * v datech jen tehdy, když ho volající poslal: chybějící klíč nechává rozhodnutí
     * na repozitáři (cena s DPH zůstane, dokud se nezmění cena bez DPH ani sazba).
     *
     * @param array<string,mixed> $data už připravená data karty (vat_rate_id, sale_price_without_vat)
     * @param array<string,mixed> $body tělo požadavku
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     */
    public static function apply(Connection $db, array $data, array $body): array
    {
        if (!array_key_exists('sale_price_with_vat', $body)) {
            return $data;
        }
        $gross = self::parseGross($body['sale_price_with_vat']);
        $data['sale_price_with_vat'] = $gross;
        if ($gross !== null) {
            $vatRateId = isset($data['vat_rate_id']) ? (int) $data['vat_rate_id'] : null;
            $data['sale_price_without_vat'] = self::netFromGross($gross, self::ratePercent($db, $vatRateId));
        }
        return $data;
    }

    /**
     * Zadaná cena s DPH karty pro řádek s cenou bez DPH `$net` (CZK, sazba karty).
     * Jen když řádek nese přesně standardní cenu karty; akce, sleva hladiny, balení
     * nebo cizí měna cenu mění, ty se dál přepočítávají z ceny bez DPH. NULL = nelze.
     *
     * @param array<string,mixed> $card řádek stock_items se sale_price_without_vat a sale_price_with_vat
     */
    public static function enteredGross(array $card, string $net): ?string
    {
        $gross = $card['sale_price_with_vat'] ?? null;
        $cardNet = $card['sale_price_without_vat'] ?? null;
        if ($gross === null || $gross === '' || $cardNet === null || $cardNet === '' || !is_numeric($net)) {
            return null;
        }
        return bccomp(self::round(self::decimal($net)), self::round(self::decimal((string) $cardNet)), self::SCALE) === 0
            ? self::round(self::decimal((string) $gross))
            : null;
    }

    private static function decimal(string $value): string
    {
        $value = str_replace(',', '.', trim($value));
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException('Neplatná cena.');
        }
        return $value;
    }

    private static function round(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;
        $rounded = bcadd($abs, '0.' . str_repeat('0', self::SCALE) . '5', self::SCALE);
        return $negative && bccomp($rounded, '0', self::SCALE) !== 0 ? '-' . $rounded : $rounded;
    }
}
