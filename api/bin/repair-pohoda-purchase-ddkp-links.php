<?php

declare(strict_types=1);

/**
 * Doplní přijatým daňovým dokladům k platbě (DDKP) převedeným z POHODY vazbu na zálohu
 * (`parent_purchase_invoice_id`), kterou převod nevytvořil (zastaralé číslo zálohy v textu
 * DDKP, export bez vazby úhrady na DDKP). Bez vazby se DDKP nabízí v odpočtu samostatně,
 * záloha nevypadá vyúčtovaná a zaúčtování konečné faktury padá.
 * Pravidlo (klíče a jednoznačnost) je v {@see \MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher},
 * zápis a dopady v {@see \MyInvoice\Service\Migration\Pohoda\PohodaPurchaseTaxDocumentLinkRepair}.
 *
 * Vazba nemění zápis DDKP ani DPH. Nanečisto se vazby provedou v transakci a odvolají,
 * dopady na konečné faktury záloh se tak vypíšou stejné jako při zápisu. Idempotentní.
 *
 * Použití:
 *   php api/bin/repair-pohoda-purchase-ddkp-links.php --supplier=12             # nanečisto
 *   php api/bin/repair-pohoda-purchase-ddkp-links.php --supplier=12 --commit    # zapíše
 *   php api/bin/repair-pohoda-purchase-ddkp-links.php --all                     # nanečisto, souhrn všech převedených firem
 *   --quiet   jen souhrn
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Service\Migration\Pohoda\PohodaPurchaseTaxDocumentLinkRepair;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher;

$commit = in_array('--commit', $argv, true);
$quiet = in_array('--quiet', $argv, true);
$all = in_array('--all', $argv, true);
$supplierId = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--supplier=')) {
        $supplierId = (int) substr($arg, 11);
        if ($supplierId < 1) {
            fwrite(STDERR, "Neplatné --supplier.\n");
            exit(2);
        }
    } elseif (!in_array($arg, ['--commit', '--quiet', '--all'], true)) {
        fwrite(STDERR, "Neznámý parametr {$arg}.\n");
        exit(2);
    }
}
if (($supplierId === null) === !$all || ($all && $commit)) {
    fwrite(STDERR, "Použití: --supplier=ID [--commit] [--quiet], nebo --all (jen nanečisto).\n");
    exit(2);
}

$repair = Bootstrap::buildContainer()->get(PohodaPurchaseTaxDocumentLinkRepair::class);
$money = static fn (float $v): string => number_format($v, 2, ',', ' ');
$doc = static fn (array $r): string => sprintf('%s (%s, %s, %s Kč, %s)', $r['number'], $r['vendor_invoice_number'] ?? '-', $r['tax_date'] ?? '-', $money((float) $r['total']), $r['vendor']);
$totals = ['candidates' => 0, 'links' => 0, 'skipped' => 0, 'ambiguous' => 0, 'negative' => 0, 'unmatched' => 0];

foreach ($all ? $repair->convertedSuppliers() : [$supplierId] as $sid) {
    $r = $repair->run($sid, $commit);
    foreach ($totals as $k => $_) {
        $totals[$k] += $k === 'candidates' ? $r['candidates'] : count($r[$k]);
    }
    if ($all && $r['links'] === [] && $r['skipped'] === [] && $r['ambiguous'] === [] && $r['negative'] === []) {
        continue;
    }
    printf("%sFirma %d: samostatných DDKP z POHODY %d, vazby %d, k ruční kontrole %d, nejednoznačné %d, záporné %d, bez klíče %d\n",
        $r['committed'] ? '' : '[NANEČISTO] ', $sid, $r['candidates'], count($r['links']), count($r['skipped']),
        count($r['ambiguous']), count($r['negative']), count($r['unmatched']));
    if ($quiet) {
        continue;
    }
    foreach ($r['links'] as $l) {
        printf("  %s %s -> záloha %s (#%d, %s Kč) [%s]%s\n", $r['committed'] ? 'navázáno' : 'navrženo', $doc($l), $l['advance'], $l['advance_id'],
            $money((float) $l['advance_total']), PurchaseTaxDocumentAdvanceMatcher::describe($l['key']),
            $l['notes'] !== [] ? PHP_EOL . '      pozn.: ' . implode('; ', $l['notes']) : '');
    }
    foreach ($r['skipped'] as $l) {
        printf("  NEZAPSÁNO %s -> záloha %s [%s]: %s\n", $doc($l), $l['advance'], PurchaseTaxDocumentAdvanceMatcher::describe($l['key']), $l['reason']);
    }
    foreach ($r['ambiguous'] as $a) {
        printf("  NEJEDNOZNAČNÉ %s: %s (%s)\n", $doc($a), $a['reason'], implode(', ', $a['advances']));
    }
    foreach ($r['negative'] as $n) {
        printf("  ZÁPORNÝ %s%s\n", $doc($n), $n['hints'] !== [] ? ' - nápověda: ' . implode(', ', $n['hints']) : ($n['text_advance'] !== null ? " - text: {$n['text_advance']}" : ''));
    }
    foreach ($r['unmatched'] as $u) {
        printf("  BEZ KLÍČE %s%s\n", $doc($u), $u['text_advance'] !== null ? " - text: {$u['text_advance']}" : '');
    }
}
if ($all) {
    echo 'Souhrn: ' . implode(', ', array_map(static fn (string $k, int $v): string => "{$k} {$v}", array_keys($totals), $totals)) . PHP_EOL;
}
if (!$commit && $totals['links'] > 0) {
    echo PHP_EOL . 'Nic nezměněno. Vazby zapíše spuštění s --supplier=ID --commit.' . PHP_EOL;
}
