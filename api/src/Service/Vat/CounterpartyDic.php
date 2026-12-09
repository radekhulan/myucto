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
