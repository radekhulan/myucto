<?php

declare(strict_types=1);

/**
 * Doplní dobropisům převedeným z POHODY vazbu na opravovanou fakturu podle čísla v textu
 * („k daňovému dokladu č. …", „Storno přijaté faktury č. …"). Bez vazby nejde dobropis
 * započíst s fakturou. Nový převod vazbu doplňuje sám, skript je pro firmy převedené dřív.
 * Pravidla výběru jsou v {@see \MyInvoice\Service\Migration\Pohoda\PohodaCreditNoteParents}.
 *
 * Mění jen vazbu, ne zaúčtování, DPH ani úhrady. Idempotentní.
 *
 * Použití:
 *   php api/bin/repair-pohoda-credit-note-parents.php                    # nanečisto, všechny firmy
 *   php api/bin/repair-pohoda-credit-note-parents.php --supplier=12      # nanečisto, jedna firma
 *   php api/bin/repair-pohoda-credit-note-parents.php --supplier=12 --apply
 *   php api/bin/repair-pohoda-credit-note-parents.php --quiet            # jen souhrn
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Service\Migration\Pohoda\PohodaCreditNoteParents;

$apply = in_array('--apply', $argv, true);
$quiet = in_array('--quiet', $argv, true);
$supplierId = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--supplier=')) {
        $supplierId = (int) substr($arg, 11);
        if ($supplierId < 1) {
            fwrite(STDERR, "Neplatné --supplier.\n");
            exit(2);
        }
    } elseif (!in_array($arg, ['--apply', '--quiet'], true)) {
        fwrite(STDERR, "Neznámý parametr {$arg}.\n");
        exit(2);
    }
}

$rows = Bootstrap::buildContainer()->get(PohodaCreditNoteParents::class)->run($supplierId, $apply);

echo ($apply ? '' : '[NANEČISTO] ') . 'Dobropisy z POHODY s číslem opravované faktury v textu: ' . count($rows) . PHP_EOL;
$counts = [];
foreach ($rows as $r) {
    $counts[$r['supplier_id']][$r['status']] = ($counts[$r['supplier_id']][$r['status']] ?? 0) + 1;
    if (!$quiet) {
        printf("  firma %d  %-16s #%d  %-16s -> %-16s  %s%s\n", $r['supplier_id'], $r['doc_type'], $r['id'], $r['number'],
            $r['parent_number'], $r['status'], $r['parent_id'] !== null ? ' #' . $r['parent_id'] : '');
    }
}
foreach ($counts as $sid => $byStatus) {
    ksort($byStatus);
    echo "Firma {$sid}: " . implode(', ', array_map(static fn (string $s, int $n): string => "{$s} {$n}", array_keys($byStatus), $byStatus)) . PHP_EOL;
}
if (!$apply && $rows !== []) {
    echo PHP_EOL . 'Nic nezměněno. Vazby doplní spuštění s --apply.' . PHP_EOL;
}
