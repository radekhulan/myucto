<?php

declare(strict_types=1);

/**
 * Doplní cizí měnu na bankovní řádek zápisů plateb z devizového účtu, které ji nemají.
 * Zdůvodnění: MyInvoice\Service\Accounting\Bank\BankForeignTraceBackfill.
 *
 * Idempotentní. Spouští ho i auto-backfill v api/bin/migrate.php.
 *
 * Použití:
 *   php api/bin/backfill-bank-foreign-trace.php           # dry-run (jen vypíše počet)
 *   php api/bin/backfill-bank-foreign-trace.php --apply   # skutečně zapíše
 */

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

$apply = in_array('--apply', $argv, true);
$pdo = \MyInvoice\Bootstrap::buildContainer()->get(\MyInvoice\Infrastructure\Database\Connection::class)->pdo();
$result = (new \MyInvoice\Service\Accounting\Bank\BankForeignTraceBackfill($pdo))->run($apply);

echo $apply
    ? "Hotovo. Nalezeno: {$result['found']}, doplněno: {$result['updated']}\n"
    : "[DRY-RUN] Nalezeno {$result['found']} bankovních zápisů bez částky v cizí měně. Spusťte znovu s --apply.\n";
