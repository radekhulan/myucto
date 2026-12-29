<?php

declare(strict_types=1);

/**
 * Doplní uhrazenou zálohu konečným přijatým fakturám, které se se zálohou propojily dřív,
 * než se záloha spárovala s platbou. Faktura pak dál chtěla doplatit i zálohu (issue #313).
 * Logika: MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount. Mění jen
 * advance_paid_amount (z něj generovaný amount_to_pay) a stav „uhrazeno"; zápisy deníku ne.
 *
 * Idempotentní, bezpečné pouštět opakovaně. Spouští ho i auto-backfill v api/bin/migrate.php.
 *
 * Použití:
 *   php api/bin/backfill-linked-advance-amount.php                     # dry-run (jen vypíše)
 *   php api/bin/backfill-linked-advance-amount.php --apply             # skutečně zapíše
 *   php api/bin/backfill-linked-advance-amount.php --supplier=1 --apply
 *   php api/bin/backfill-linked-advance-amount.php --taken-over --apply  # opačně: převzaté faktury
 *       s částkou už po odpočtu, kterým úhrada spárovaná po převodu zálohu odečetla podruhé
 *   php api/bin/backfill-linked-advance-amount.php --taken-over --final=123 --advance=1195 --apply  # jedna
 *       faktura ke kontrole: uhrazená záloha, kterou má faktura odečítat a kterou jste ověřili podle dokladů
 */

require __DIR__ . '/../vendor/autoload.php';

$apply = in_array('--apply', $argv, true) && !in_array('--dry-run', $argv, true);
$takenOver = in_array('--taken-over', $argv, true);
$supplierId = $finalId = $verified = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--supplier=')) {
        $supplierId = (int) substr($arg, strlen('--supplier='));
    } elseif (str_starts_with($arg, '--final=')) {
        $finalId = (int) substr($arg, strlen('--final='));
    } elseif (str_starts_with($arg, '--advance=')) {
        $value = str_replace(',', '.', substr($arg, strlen('--advance=')));
        $verified = preg_match('/^\d+(\.\d{1,2})?$/D', $value) === 1 ? (float) $value : -1.0;
    }
}
if (($finalId !== null || $verified !== null) && (!$takenOver || (int) $finalId <= 0 || $verified === null || $verified < 0.0)) {
    fwrite(STDERR, "K --taken-over patří --final=ID a --advance=ČÁSTKA vždy společně: číslo faktury v databázi a uhrazená záloha v její měně, i nula.\n");
    exit(1);
}

$container = \MyInvoice\Bootstrap::buildApp()->getContainer();
$db = $container->get(\MyInvoice\Infrastructure\Database\Connection::class);
$pdo = $db->pdo();
$mode = $apply ? '' : '[DRY-RUN] ';

if ($takenOver) {
    // Bez společné transakce: každá faktura se zamkne, znovu ověří a zapíše samostatně.
    try {
        $rows = $container->get(\MyInvoice\Service\PurchaseInvoice\TakenOverAdvanceRepair::class)->run($supplierId, $apply, $finalId, $verified);
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    if ($finalId !== null && $rows === []) {
        echo "Faktura #{$finalId} není převzatá faktura s nedoloženým odpočtem zálohy, je celá uhrazená bez něj, nebo se mezitím změnila. Beze změny.\n";
        exit(0);
    }
    $review = 0;
    foreach ($rows as $row) {
        $review += (int) $row['review'];
        printf("  %sfirma #%d převzatá faktura #%d (záloha #%d): uhrazená záloha %s%s\n", $mode, $row['supplier_id'],
            $row['final_id'], $row['advance_id'], number_format($row['amount'], 2, ',', ' '),
            $row['review'] ? ", beze změny, ověřte ji podle dokladů a zadejte --final={$row['final_id']} --advance="
                . ($row['target'] !== null ? number_format($row['target'], 2, '.', '') . ' (podle zápisu)' : 'ČÁSTKA') : ' → ' . number_format($row['target'], 2, ',', ' ') . ($row['reopened'] ? ', znovu k úhradě' : ''));
    }
    echo "{$mode}Převzatých faktur se zálohou odečtenou nad odpočet ze zdroje: " . (count($rows) - $review) . ", ke kontrole: {$review}.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $rows = (new \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount($db))->backfill($supplierId, $apply);
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Doplnění uhrazené zálohy selhalo, beze změny: ' . $e->getMessage() . "\n");
    exit(1);
}

foreach ($rows as $row) {
    printf("  %sfirma #%d konečná faktura #%d (záloha #%d): uhrazená záloha 0,00 → %s\n",
        $mode, $row['supplier_id'], $row['final_id'], $row['advance_id'], number_format($row['amount'], 2, ',', ' '));
}
if ($rows === []) {
    echo "Žádná konečná faktura s chybějící uhrazenou zálohou.\n";
    exit(0);
}
echo "\n{$mode}Konečných faktur " . ($apply ? 'doplněno' : 'k doplnění') . ': ' . count($rows) . ".\n";
if (!$apply) {
    echo "Spusť znovu s --apply pro skutečný zápis.\n";
}
