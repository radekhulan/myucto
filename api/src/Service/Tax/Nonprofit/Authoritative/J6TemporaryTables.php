<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use PDO;

/**
 * Úklid dočasných tabulek pracovních úložišť J6. Destruktor spuštěný úklidem paměti PHP nesmí poslat SQL:
 * vklínilo by se mezi cizí INSERT a jeho lastInsertId(). Tabulky pak zruší další úložiště téhož spojení nebo jeho konec.
 */
final class J6TemporaryTables
{
    /** @var \WeakMap<PDO,list<string>>|null */
    private static ?\WeakMap $pending = null;

    /** @param list<string> $names */
    public static function drop(PDO $pdo, array $names): void
    {
        self::$pending ??= new \WeakMap();
        $names = [...(self::$pending[$pdo] ?? []), ...$names];
        if (gc_status()['running']) {
            self::$pending[$pdo] = $names;
            return;
        }
        unset(self::$pending[$pdo]);
        $failure = null;
        foreach ($names as $name) {
            try {
                $pdo->exec('DROP TEMPORARY TABLE IF EXISTS `' . $name . '`');
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) throw $failure;
    }
}
