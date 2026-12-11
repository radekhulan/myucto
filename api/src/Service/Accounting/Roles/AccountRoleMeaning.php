<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Roles;

use MyInvoice\Service\Migration\Shared\ChartAccountCreator;

/**
 * Odpovídá název účtu roli? Pravidlo je záměrně konzervativní, raději nález přejde
 * než aby Diagnostika i převod hlásily falešný poplach:
 *
 * - název ze šablony MyÚčta pod týmž kódem roli odpovídá vždy (šablona roli zavedla),
 * - `require`: role s úzkým významem (PHM, OSS, srážky…) chce v názvu své slovo,
 *   účet „Drobný hmotný majetek" pro PHM tedy neodpovídá,
 * - `conflict`: role s obecným názvem účtu (DPH, pojištění) se posuzuje jen podle
 *   slova OPAČNÉHO významu (vstup u výstupu, zdravotní u sociálního). Když název nese
 *   i slovo vlastního významu (`own`, třeba „sociální a zdravotní"), konflikt neplatí,
 * - prázdný nebo neurčitý název („DPH", „Analytika 343200") se neposuzuje.
 */
final class AccountRoleMeaning
{
    public const CONSISTENT = 'consistent';
    public const CONFLICT = 'conflict';
    public const UNKNOWN = 'unknown';

    public static function verdict(AccountRole $role, string $code, string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return self::UNKNOWN;
        }
        if (ChartAccountCreator::isTemplateName($code, $name)) {
            return self::CONSISTENT;
        }
        $text = self::normalize($name);
        if ($role->requires !== null ? !($role->requires)($name) : ($role->require !== null && preg_match($role->require, $text) !== 1)) {
            return self::CONFLICT;
        }
        $own = $role->own !== null && preg_match($role->own, $text) === 1;
        if ($role->conflict !== null && preg_match($role->conflict, $text) === 1 && !$own) {
            return self::CONFLICT;
        }
        return $own || $role->require !== null || $role->requires !== null ? self::CONSISTENT : self::UNKNOWN;
    }

    /** Název prokazatelně nese význam role (ne jen „neodporuje"), vhodný jako cíl přesměrování. */
    public static function supports(AccountRole $role, string $code, string $name): bool
    {
        return self::verdict($role, $code, $name) === self::CONSISTENT;
    }

    public static function normalize(string $name): string
    {
        return strtr(mb_strtolower($name, 'UTF-8'), [
            'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o',
            'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ľ' => 'l', 'ĺ' => 'l', 'ŕ' => 'r', 'ô' => 'o',
        ]);
    }
}
