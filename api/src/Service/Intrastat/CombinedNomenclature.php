<?php

declare(strict_types=1);

namespace MyInvoice\Service\Intrastat;

/**
 * Platné osmimístné kódy kombinované nomenklatury (KN8) po rocích.
 *
 * Zdroj: `api/resources/ciselniky/kn{rok}.tsv`, vytažené z Formex XML prováděcího
 * nařízení Komise, kterým se pro daný rok mění příloha I nařízení Rady (EHS)
 * č. 2658/87 (zdroj, otisk a datum stažení jsou v hlavičce souboru). Nový ročník =
 * nový soubor; chybí-li, výkaz kód ověří jen formálně a upozorní na to.
 */
final class CombinedNomenclature
{
    private const RESOURCE_PATTERN = __DIR__ . '/../../../resources/ciselniky/kn%d.tsv';

    /** @var array<int, array{codes:array<string,string>,headings:array<string,string>}|null> */
    private static array $cache = [];

    public function hasYear(int $year): bool
    {
        return $this->load($year) !== null;
    }

    public function contains(int $year, string $code): bool
    {
        return isset($this->load($year)['codes'][$code]) || ($this->load($year) !== null && self::industrialPlantCode($code) !== null);
    }

    /** Popis kódu včetně nadpisu čísla, nebo null, když kód v ročníku není. */
    public function describe(int $year, string $code): ?string
    {
        $list = $this->load($year);
        if ($list === null) {
            return null;
        }
        if (!isset($list['codes'][$code])) {
            return self::industrialPlantCode($code);
        }
        $heading = $list['headings'][substr($code, 0, 4)] ?? '';
        $leaf = $list['codes'][$code];
        if ($heading === '' || $heading === $leaf) {
            return $leaf;
        }
        return $leaf === '' ? $heading : $heading . ' / ' . $leaf;
    }

    /**
     * Kompletní průmyslová zařízení (kapitola 98 KN, nařízení Komise (EU) č. 113/2010 a
     * (EU) 2022/1470): kód 9880 XX 00, kde XX je kapitola KN zboží. V příloze I nařízení
     * (EHS) č. 2658/87, ze které je číselník, není, Intrastat ho ale připouští.
     */
    private static function industrialPlantCode(string $code): ?string
    {
        if (preg_match('/^9880(\d{2})00$/D', $code, $m) !== 1 || (int) $m[1] < 1 || (int) $m[1] > 97) {
            return null;
        }
        return sprintf('Kompletní průmyslové zařízení (kapitola 98 KN), zboží kapitoly %s', $m[1]);
    }

    /** @return array{codes:array<string,string>,headings:array<string,string>}|null */
    private function load(int $year): ?array
    {
        if (array_key_exists($year, self::$cache)) {
            return self::$cache[$year];
        }
        $path = sprintf(self::RESOURCE_PATTERN, $year);
        if (!is_file($path)) {
            return self::$cache[$year] = null;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return self::$cache[$year] = null;
        }
        $codes = [];
        $headings = [];
        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            [$code, $description] = array_pad(explode("\t", $line, 2), 2, '');
            if (preg_match('/^[0-9]{8}$/D', $code) === 1) {
                $codes[$code] = $description;
            } elseif (preg_match('/^[0-9]{4}$/D', $code) === 1) {
                $headings[$code] = $description;
            }
        }
        fclose($handle);

        return self::$cache[$year] = $codes === [] ? null : ['codes' => $codes, 'headings' => $headings];
    }
}
