<?php

declare(strict_types=1);

/**
 * Oprava firem, jejichž agendu daňové evidence z rychlého exportu POHODY (MDB) převod do verze
 * 7.1.1 převedl postupem podvojného účetnictví (firma přešla do podvojného účetnictví, doklady
 * se označily jako zaúčtované, úhrady se navázaly pravidly podvojného převodu).
 *
 * Vrátí firmu do stavu po převodu daňové evidence bez nového exportu: daňová evidence od 1. 1.
 * roku agendy, bez účetního období a zaúčtování, úhrady jen z navázaných pohybů. Pravidla
 * a pojistky jsou v {@see \MyInvoice\Service\Migration\Pohoda\PohodaTaxEvidenceModeRepair}.
 * Vypíše doklady, které po opravě zůstanou neuhrazené (úhrada bez pohybu, pokladní doklad
 * s jinou částkou, doklad v cizí měně): úhrady k nim účetní doplní ručně.
 *
 * Výchozí je zkouška nanečisto (celá oprava v transakci, která se vrátí), zápis jen s --commit.
 * Opakované spuštění nic nezmění. Kód návratu: 0 = v pořádku, 1 = některá firma odmítnuta, 2 = neplatné zadání.
 *
 * Použití:
 *   php api/bin/repair-pohoda-tax-evidence-mode.php --supplier=12 --supplier=14   # nanečisto
 *   php api/bin/repair-pohoda-tax-evidence-mode.php --supplier=12 --commit --user=1
 *   volitelně --quiet (bez seznamu dokladů, které zůstanou neuhrazené)
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Service\Migration\Pohoda\PohodaTaxEvidenceModeRepair;

$usage = "Použití: php api/bin/repair-pohoda-tax-evidence-mode.php --supplier=ID [--supplier=ID …] [--user=ID] [--quiet] [--commit]\n";
$suppliers = [];
$userId = null;
$commit = false;
$quiet = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--commit') {
        $commit = true;
    } elseif ($arg === '--quiet') {
        $quiet = true;
    } elseif (preg_match('/^--supplier=(\d+)$/', $arg, $m) === 1 && (int) $m[1] > 0) {
        $suppliers[(int) $m[1]] = (int) $m[1];
    } elseif (preg_match('/^--user=(\d+)$/', $arg, $m) === 1 && (int) $m[1] > 0) {
        $userId = (int) $m[1];
    } else {
        fwrite(STDERR, "Neznámý nebo neplatný parametr {$arg}.\n" . $usage);
        exit(2);
    }
}
if ($suppliers === []) {
    fwrite(STDERR, $usage);
    exit(2);
}

$labels = [
    'mode' => 'režim přepnut na daňovou evidenci',
    'accounting_periods' => 'smazaná účetní období',
    'journal_entries' => 'smazané zápisy deníku zaúčtované převodem',
    'derived_matches' => 'zrušená odvozená spárování banky',
    'asset_drafts' => 'smazané koncepty karet majetku',
    'invoices_unbooked' => 'vydané doklady bez zaúčtování',
    'purchase_invoices_unbooked' => 'přijaté doklady bez zaúčtování',
    'invoices_review' => 'vydané doklady minulého období jako koncept k ruční kontrole',
    'purchase_invoices_review' => 'přijaté doklady minulého období jako koncept k ruční kontrole',
    'invoices_notes' => 'upravené poznámky vydaných dokladů',
    'purchase_invoices_notes' => 'upravené poznámky přijatých dokladů',
    'cash_rule_keys' => 'pokladní doklady bez předkontace',
    'other_item_notes' => 'upravené poznámky ostatních položek',
    'remainder_payments' => 'smazané zbytky úhrad bez pohybu',
    'foreign_bank_matches' => 'zrušená spárování banky v cizí měně',
    'cash_links_removed' => 'odpojené pokladní doklady s jinou částkou nebo k dokladu v cizí měně',
    'cash_multi_removed' => 'odpojené pokladní doklady hradící víc dokladů',
    'cash_overpayments' => 'přeplatky v hotovosti navázané celou částkou',
    'purchase_coverage_removed' => 'upravené krytí přijatých dokladů mimo evidenci',
    'transactions_released' => 'pohyby vrácené mezi nespárované',
];

$repair = Bootstrap::buildContainer()->get(PohodaTaxEvidenceModeRepair::class);
echo ($commit ? '' : '[NANEČISTO] ') . 'Oprava firem převedených z POHODY postupem podvojného účetnictví místo daňové evidence' . PHP_EOL;
$exit = 0;
foreach ($suppliers as $supplierId) {
    $r = $repair->run($supplierId, $commit, $userId);
    echo PHP_EOL . sprintf('Firma %d %s%s: ', $r['supplier_id'], $r['company'], $r['year'] !== null ? ", rok {$r['year']}" : '');
    if ($r['status'] === 'refused') {
        echo 'ODMÍTNUTO, ' . $r['reason'] . PHP_EOL;
        $exit = 1;
        continue;
    }
    if ($r['status'] === 'nothing') {
        echo $r['reason'] . PHP_EOL;
        continue;
    }
    echo ($r['status'] === 'repaired' ? 'opraveno' : 'k opravě') . PHP_EOL;
    foreach ($r['counts'] as $key => $count) {
        echo '  ' . mb_str_pad($labels[$key] ?? $key, 75) . ' ' . $count . PHP_EOL;
    }
    foreach ($r['own_records'] as $label => $count) {
        printf("  Zadáno v MyÚčtu po převodu, beze změny: %s %d\n", $label, $count);
    }
    foreach ($r['manual'] as $text) {
        echo '  Ručně: ' . $text . PHP_EOL;
    }
    printf("  Uhrazené před opravou, po opravě neuhrazené: %d dokladů\n", count($r['unpaid']));
    if (!$quiet) {
        foreach (array_chunk($r['unpaid'], 8) as $chunk) {
            echo '    ' . implode(', ', $chunk) . PHP_EOL;
        }
    }
}
if (!$commit) {
    echo PHP_EOL . 'Nic nezměněno. Zápis provede spuštění s --commit.' . PHP_EOL;
}
exit($exit);
