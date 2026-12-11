<?php

declare(strict_types=1);

namespace MyInvoice\Service;

/**
 * Smí webové PHP vůbec spouštět procesy?
 *
 * Na hostingu bývá v php.ini pro PHP-FPM `disable_functions = exec,system,…`,
 * zatímco CLI php.ini `exec` povoluje. Crony z crontabu pak běží, ale nic, co
 * web spouští na pozadí (importy, exporty, ruční spuštění cronu, aktualizace),
 * se nerozběhne. Bez rozlišení se to hlásilo jako „PHP CLI binárka nenalezena",
 * a správce pak hledal chybu v cestě k binárce místo v php.ini.
 *
 * Potřebné funkce:
 *  - `exec` všude: {@see PhpCliLocator} jím ověřuje kandidáty, aktualizace jím
 *    pouští migrace a na Linuxu jím {@see BackgroundProcess} spouští workery;
 *  - `popen` navíc na Windows, kde přes něj {@see BackgroundProcess} odpojí worker.
 */
final class ProcessSpawnSupport
{
    public const CODE = 'process_spawn_disabled';

    public const MESSAGE_POSIX = 'Webové PHP nesmí spouštět procesy na pozadí: v php.ini je v direktivě disable_functions zakázaná '
        . 'funkce exec. Povolte prosím exec v php.ini, který používá web (PHP-FPM), a PHP-FPM restartujte. '
        . 'Ostatní funkce (system, shell_exec, passthru, popen, proc_open) mohou zůstat zakázané.';

    public const MESSAGE_WINDOWS = 'Webové PHP nesmí spouštět procesy na pozadí: v php.ini je v direktivě disable_functions zakázaná '
        . 'funkce exec nebo popen. Povolte prosím obě funkce v php.ini, který používá web (FastCGI), '
        . 'a recyklujte aplikační pool IIS.';

    /** Hodnota `disable_functions` a OS podstrčené testem; null = skutečné prostředí. */
    private static ?string $disableFunctionsOverride = null;
    private static ?string $osFamilyOverride = null;

    /** @return list<string> */
    public static function requiredFunctions(?string $osFamily = null): array
    {
        return ($osFamily ?? self::osFamily()) === 'Windows' ? ['exec', 'popen'] : ['exec'];
    }

    /**
     * Potřebné funkce, které jsou v tomto prostředí zakázané nebo chybí.
     *
     * @return list<string>
     */
    public static function disabledFunctions(): array
    {
        if (self::$disableFunctionsOverride !== null) {
            return self::disabledIn(self::$disableFunctionsOverride, self::osFamily(), static fn (): bool => true);
        }

        return self::disabledIn((string) ini_get('disable_functions'), self::osFamily());
    }

    /**
     * Čisté vyhodnocení nad hodnotou direktivy `disable_functions`.
     *
     * @param (callable(string):bool)|null $exists zjištění, zda funkce existuje (výchozí `function_exists`)
     * @return list<string>
     */
    public static function disabledIn(string $disableFunctions, string $osFamily, ?callable $exists = null): array
    {
        $exists ??= static fn (string $name): bool => function_exists($name);
        $listed = array_filter(array_map(
            static fn (string $name): string => strtolower(trim($name)),
            explode(',', $disableFunctions),
        ), static fn (string $name): bool => $name !== '');

        $out = [];
        foreach (self::requiredFunctions($osFamily) as $function) {
            if (in_array($function, $listed, true) || !$exists($function)) {
                $out[] = $function;
            }
        }

        return $out;
    }

    public static function isDisabled(): bool
    {
        return self::disabledFunctions() !== [];
    }

    /**
     * Hláška pro správce: kterou direktivu a kde upravit. Text je pevný pro daný
     * OS (bez proměnných částí), aby ho šlo přeložit v ErrorCatalogu.
     */
    public static function message(?string $osFamily = null): string
    {
        return ($osFamily ?? self::osFamily()) === 'Windows' ? self::MESSAGE_WINDOWS : self::MESSAGE_POSIX;
    }

    /** Krátký technický popis pro log a diagnostiku. */
    public static function diag(): string
    {
        return 'process spawn disabled (disable_functions: ' . implode(', ', self::disabledFunctions()) . ')';
    }

    /**
     * Jen pro testy: podstrčí hodnotu `disable_functions` (a případně OS).
     * Volání s null vrátí skutečné prostředí.
     */
    public static function overrideForTests(?string $disableFunctions, ?string $osFamily = null): void
    {
        self::$disableFunctionsOverride = $disableFunctions;
        self::$osFamilyOverride = $disableFunctions === null ? null : $osFamily;
        PhpCliLocator::forget();
    }

    public static function osFamily(): string
    {
        return self::$osFamilyOverride ?? PHP_OS_FAMILY;
    }
}
