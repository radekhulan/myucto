<?php

declare(strict_types=1);

namespace MyInvoice\Service\Vat;

use MyInvoice\Support\CompanyIdNormalizer;

/**
 * Je DIČ protistrany tuzemského plnění použitelné v kontrolním hlášení?
 *
 * Tuzemské plnění s českou daní (KH A.4/A.5, B.2/B.3, DAP ř. 1/2 a 40/41) se v KH
 * vykazuje pod českým DIČ protistrany. Dodavatel, který účtuje českou DPH, je v ČR
 * registrovaný a české DIČ má, i když sídlí v cizině. DIČ jiného státu na takovém
 * dokladu (typicky vytěžené z faktury, kde stojí DE i CZ DIČ) je vada dat: KH by z něj
 * oříznutím prefixu vyrobilo neplatné české DIČ.
 *
 * Jediné místo pravidla pro kontrolu před podáním ({@see \MyInvoice\Service\Report\VatCrossCheckService}),
 * směrování v KH ({@see \MyInvoice\Service\Report\KontrolniHlaseniBuilder}) a upozornění
 * v detailu dokladu.
 */
final class CounterpartyDic
{
    /** DIČ nese prefix jiného státu (DE…, SK…). */
    public const FOREIGN_PREFIX = 'foreign_prefix';
    /** DIČ bez prefixu u protistrany se sídlem mimo ČR (pravděpodobně cizí daňové číslo). */
    public const FOREIGN_COUNTRY = 'foreign_country';
    /** České DIČ v neplatném tvaru (jen CZ + 8 až 10 číslic). */
    public const INVALID_FORMAT = 'invalid_format';
    /** České DIČ ve správném tvaru, ale s chybnou kontrolní číslicí nebo rodným číslem ({@see checksumValid()}). */
    public const CHECKSUM = 'checksum';

    /**
     * Vada DIČ protistrany tuzemského plnění, nebo `null`, když je DIČ české a platné
     * (nebo chybí: neplátce patří do A.5/B.3 bez DIČ a vadou to není).
     *
     * @param ?string $countryIso2 země protistrany, ke které DIČ patří (snapshot dokladu, jinak karta)
     */
    public static function issue(?string $dic, ?string $countryIso2 = null): ?string
    {
        $value = CompanyIdNormalizer::dic($dic);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^([A-Z]{2})(.*)$/', $value, $m) === 1) {
            if ($m[1] !== 'CZ') {
                return self::FOREIGN_PREFIX;
            }
            return preg_match('/^[0-9]{8,10}$/', $m[2]) === 1 ? null : self::INVALID_FORMAT;
        }
        $country = strtoupper(trim((string) $countryIso2));
        if ($country !== '' && $country !== 'CZ') {
            return self::FOREIGN_COUNTRY;
        }

        return preg_match('/^[0-9]{8,10}$/', $value) === 1 ? null : self::INVALID_FORMAT;
    }

    /**
     * DIČ pro větu tuzemského oddílu KH (jen číslice), nebo prázdný řetězec. DIČ s prefixem
     * jiného státu se do `dic_odb`/`dic_dod` nikdy nepropíše: doklad pak jde jako plnění
     * bez českého DIČ do A.5/B.3 a kontrola před podáním ho vyjmenuje.
     */
    public static function khDic(?string $dic): string
    {
        if (self::issue($dic) === self::FOREIGN_PREFIX) {
            return '';
        }

        return \MyInvoice\Service\Report\EpoSupplierBlockBuilder::normalizeDic($dic);
    }

    /**
     * Prošlo by platné české DIČ (tvar podle {@see issue()}) kontrolou struktury EPO? Mimo tvar
     * 8 až 10 číslic EPO ověřuje i kontrolní číslici a u DIČ fyzické osoby rodné číslo;
     * jinak odmítne KH kritickou chybou „Chybný formát DIČ odběratele/dodavatele".
     *
     * - 8 číslic (právnická osoba, IČO): vážený součet mod 11 ({@see \MyInvoice\Service\Validation::icChecksumValid()}),
     *   DIČ právnické osoby nezačíná 9.
     * - 9 číslic začínajících 6: vlastní číslo přidělené správcem daně (osoba bez rodného čísla).
     *   Kontrolní číslice z 2. až 8. číslice s vahami 8 až 2: 9 − ((11 − součet mod 11) mod 10).
     * - 9 číslic jinak: rodné číslo přidělené do 31. 12. 1953, bez kontrolní číslice (rok 00 až 53).
     * - 10 číslic: rodné číslo, celé dělitelné 11; výjimkou je zbytek 10 z prvních devíti číslic
     *   s kontrolní číslicí 0 (čísla přidělená do roku 1985). Rodné číslo musí nést existující
     *   datum (měsíc +50 u žen, +20 / +70 při vyčerpání řady od roku 2004).
     *
     * Volá se jen nad DIČ, které {@see issue()} pustí; vadné číslo do KH dál jde (nic se
     * nevyřazuje), kontrola před podáním na něj jen upozorní.
     */
    public static function checksumValid(?string $dic): bool
    {
        $value = CompanyIdNormalizer::dic($dic);
        if ($value === null) {
            return true;
        }
        $digits = (string) preg_replace('/^CZ/', '', $value);
        if (preg_match('/^[0-9]{8,10}$/', $digits) !== 1) {
            return true;
        }
        $len = strlen($digits);
        if ($len === 8) {
            return $digits[0] !== '9' && \MyInvoice\Service\Validation::icChecksumValid($digits);
        }
        if ($len === 9 && $digits[0] === '6') {
            $sum = 0;
            for ($i = 1; $i < 8; $i++) {
                $sum += (int) $digits[$i] * (9 - $i);
            }

            return (int) $digits[8] === 9 - ((11 - $sum % 11) % 10);
        }

        return self::birthNumberValid($digits);
    }

    private static function birthNumberValid(string $digits): bool
    {
        $yy = (int) substr($digits, 0, 2);
        $month = (int) substr($digits, 2, 2) % 50 % 20;
        $day = (int) substr($digits, 4, 2);
        if (strlen($digits) === 9) {
            // Devítimístná rodná čísla jen do konce roku 1953; kontrolní číslici nemají.
            return $yy <= 53 && checkdate($month, $day, 1900 + $yy);
        }
        $year = $yy < 54 ? 2000 + $yy : 1900 + $yy;
        if (!checkdate($month, $day, $year)) {
            return false;
        }
        $remainder = (int) substr($digits, 0, 9) % 11;

        return (int) $digits[9] === ($remainder === 10 ? 0 : $remainder);
    }

    /** Je to totéž DIČ (bez ohledu na mezery, velikost písmen a prefix CZ)? */
    public static function same(?string $a, ?string $b): bool
    {
        $na = CompanyIdNormalizer::dic($a);
        $nb = CompanyIdNormalizer::dic($b);
        if ($na === null || $nb === null) {
            return $na === $nb;
        }
        $strip = static fn (string $v): string => (string) preg_replace('/^CZ(?=[0-9])/', '', $v);

        return $strip($na) === $strip($nb);
    }

    /** Je DIČ české (CZ prefix nebo bez prefixu) a v platném tvaru? */
    public static function isCzech(?string $dic): bool
    {
        $value = CompanyIdNormalizer::dic($dic);

        return $value !== null && self::issue($value, 'CZ') === null;
    }
}
