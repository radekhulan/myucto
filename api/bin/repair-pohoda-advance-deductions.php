<?php

declare(strict_types=1);

/**
 * Přepočet čerpání přijatých záloh (324) vydanými fakturami převzatými z POHODY.
 *
 * Dřívější převod přiřazoval čerpání podle data od nejstarší zálohy odběratele, bez ohledu
 * na číslo zálohy v položce „Odpočet zálohy …" a na datum vystavení zálohy. Nástroj
 * přepočítá importovaná čerpání (`invoice_advance_deductions`, zdroj `import`) pravidlem
 * převodu a nahradí jen ta, která nesouhlasí. Čerpání zadané v saldokontu nemění.
 * Pravidla jsou v {@see \MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductionRepair}.
 *
 * Vypíše řádky ke smazání a k zapsání, faktury s nepřiřazeným čerpáním (a proč) a kontrolní
 * součty před a po: součet čerpání, nevyčerpané zálohy podle saldokonta 324 a přečerpané
 * zálohy (čerpání převzatými fakturami nad zůstatek zálohy v saldokontu). Změnu, která by
 * některou zálohu přečerpala, nezapíše ani s --commit a zálohy vypíše.
 *
 * Použití:
 *   php api/bin/repair-pohoda-advance-deductions.php --supplier=45                  # nanečisto
 *   php api/bin/repair-pohoda-advance-deductions.php --supplier=45 --commit
 *   php api/bin/repair-pohoda-advance-deductions.php --supplier=45 --include-closed # i uzavřená účetní období
 *   php api/bin/repair-pohoda-advance-deductions.php --supplier=45 --quiet          # jen souhrn
 */

if (PHP_SAPI !== 'cli') {
    exit("Pouze z příkazové řádky.\n");
}

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductionRepair;
use MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductions;

$commit = in_array('--commit', $argv, true);
$quiet = in_array('--quiet', $argv, true);
$includeClosed = in_array('--include-closed', $argv, true);
$supplierId = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--supplier=')) {
        $id = filter_var(substr($arg, 11), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            fwrite(STDERR, "Neplatné --supplier.\n");
            exit(2);
        }
        $supplierId = $id;
    } elseif (!in_array($arg, ['--commit', '--quiet', '--include-closed'], true)) {
        fwrite(STDERR, "Neznámý parametr {$arg}.\n");
        exit(2);
    }
}
if ($supplierId === null) {
    fwrite(STDERR, "Zadejte --supplier=ID.\n");
    exit(2);
}

$money = static fn (float $v): string => number_format($v, 2, ',', ' ');
$methods = [
    PohodaIssuedAdvanceDeductions::METHOD_SYMBOL => 'symbol',
    PohodaIssuedAdvanceDeductions::METHOD_TEXT   => 'text položky',
    PohodaIssuedAdvanceDeductions::METHOD_DATE   => 'podle data',
];
$reasons = [
    PohodaIssuedAdvanceDeductions::UNMATCHED_SYMBOL => 'zálohy podle párovacího symbolu nemají zůstatek',
    PohodaIssuedAdvanceDeductions::UNMATCHED_TEXT   => 'zálohy uvedené v textu položek nemají zůstatek nebo jsou vystavené po faktuře',
    PohodaIssuedAdvanceDeductions::UNMATCHED_DATE   => 'odběratel nemá zálohu se zůstatkem vystavenou do DUZP',
    PohodaIssuedAdvanceDeductions::UNMATCHED_SETTLED => 'už vyrovnáno: zálohy uvedené v textu saldokonto vede jako vyrovnané (deník, jiné čerpání)',
    'pair_exists'                                   => 'dvojici už spojuje čerpání v saldokontu',
];

$report = Bootstrap::buildContainer()->get(PohodaIssuedAdvanceDeductionRepair::class)->run($supplierId, $commit, $includeClosed);

echo ($commit ? '' : '[NANEČISTO] ') . "Čerpání přijatých záloh převzatá z POHODY, firma {$supplierId}" . PHP_EOL;
$counts = ['changed' => 0, 'unchanged' => 0, 'skipped' => 0];
foreach ($report['finals'] as $f) {
    $counts[$f['status']]++;
}
printf("Konečné faktury s převzatým čerpáním: %d (ke změně %d, beze změny %d, ponecháno %d)\n",
    count($report['finals']), $counts['changed'], $counts['unchanged'], $counts['skipped']);

$pairs = static fn (array $list): string => $list === [] ? '-' : implode(', ', array_map(
    static fn (array $p): string => $p['advance_no'] . ' ' . number_format($p['amount'], 2, ',', ' '), $list));
if (!$quiet) {
    foreach ($report['finals'] as $f) {
        if ($f['status'] === 'unchanged' && $f['warnings'] === []) {
            continue;
        }
        printf("\nFaktura %s (#%d, DUZP %s): %s\n", $f['final_no'], $f['final_id'], $f['tax_date'] ?? '-',
            $f['status'] === 'changed' ? 'ZMĚNA' : ($f['status'] === 'skipped' ? 'ponecháno, ' . $f['reason'] : 'beze změny'));
        printf("  před: %s\n", $pairs($f['before']));
        if ($f['status'] === 'changed') {
            printf("  po:   %s\n", $pairs($f['after']));
        }
        foreach ($f['warnings'] as $w) {
            echo "  UPOZORNĚNÍ: {$w}\n";
        }
    }
    if ($report['delete'] !== []) {
        echo PHP_EOL . 'Řádky ke smazání (' . count($report['delete']) . '):' . PHP_EOL;
        foreach ($report['delete'] as $r) {
            printf("  - #%d  faktura %-14s záloha %-14s %14s Kč\n", $r['id'], $r['final_no'], $r['advance_no'], $money($r['amount']));
        }
    }
    if ($report['insert'] !== []) {
        echo PHP_EOL . 'Řádky k zapsání (' . count($report['insert']) . '):' . PHP_EOL;
        foreach ($report['insert'] as $r) {
            printf("  + faktura %-14s záloha %-14s %14s Kč  (%s)\n", $r['final_no'], $r['advance_no'], $money($r['amount']), $methods[$r['method']] ?? $r['method']);
        }
    }
}
if ($report['unmatched'] !== []) {
    echo PHP_EOL . 'Nepřiřazené čerpání (' . count($report['unmatched']) . ' faktur):' . PHP_EOL;
    foreach ($report['unmatched'] as $u) {
        printf("  faktura %-14s %14s Kč  %s\n", $u['final_no'], $money($u['amount']), $reasons[$u['reason']] ?? $u['reason']);
    }
}

if ($report['overdrawn_before'] !== []) {
    echo PHP_EOL . 'Přečerpané zálohy před změnou (' . count($report['overdrawn_before']) . '):' . PHP_EOL;
    foreach ($report['overdrawn_before'] as $o) {
        printf("  záloha %-14s čerpáno %14s Kč, zůstatek v saldokontu %14s Kč, přečerpáno %14s Kč\n", $o['advance_no'], $money($o['drawn']), $money($o['capacity']), $money($o['excess']));
    }
}
if ($report['refused']) {
    echo PHP_EOL . 'ZMĚNA ODMÍTNUTA, nic se nezapíše: přečerpala by zálohy (' . count($report['overdrawn_after']) . '):' . PHP_EOL;
    foreach ($report['overdrawn_after'] as $o) {
        printf("  záloha %-14s čerpáno %14s Kč, zůstatek v saldokontu %14s Kč, přečerpáno %14s Kč\n", $o['advance_no'], $money($o['drawn']), $money($o['capacity']), $money($o['excess']));
    }
}

$b = $report['totals']['before'];
$a = $report['totals']['after'];
printf("\n  %s %s  %14s  %s\n", mb_str_pad('Kontrolní součty', 22), mb_str_pad('před', 14, ' ', STR_PAD_LEFT), 'po', mb_str_pad('rozdíl', 13, ' ', STR_PAD_LEFT));
$line = static fn (string $label, float $x, float $y) => printf("  %s %14s  %14s  %13s\n", mb_str_pad($label, 22), $money($x), $money($y), $money(round($y - $x, 2)));
$line('čerpání celkem', (float) $b['deductions'], (float) $a['deductions']);
$line('z toho převzaté', (float) $b['imported'], (float) $a['imported']);
$line('nevyčerpané zálohy 324', (float) $b['open_advances'], (float) $a['open_advances']);
$line('přečerpané zálohy', (float) $b['overdrawn'], (float) $a['overdrawn']);
printf("  %s %14d  %14d\n", mb_str_pad('přečerpaných záloh', 22), $b['overdrawn_count'], $a['overdrawn_count']);
printf("  %s %14d  %14d\n", mb_str_pad('otevřených záloh', 22), $b['open_count'], $a['open_count']);
printf("  %s %14d  %14d\n", mb_str_pad('přečerpaných faktur', 22), $b['overdeducted_finals'], $a['overdeducted_finals']);

$diff = round((float) $a['deductions'] - (float) $b['deductions'], 2);
if (abs($diff) >= 0.005) {
    $lost = array_sum(array_column($report['unmatched'], 'amount'));
    echo PHP_EOL . 'Součet čerpání se mění o ' . $money($diff) . ' Kč: '
        . ($diff < 0
            ? 'část převzatého čerpání nemá podle pravidla zálohu (viz Nepřiřazené čerpání, celkem ' . $money($lost) . ' Kč); dřív čerpala zálohu jiné faktury nebo vystavenou po DUZP.'
            : 'faktury dostaly čerpání, které jim převod dřív nepřiřadil, protože jejich zálohy čerpala jiná faktura.')
        . PHP_EOL;
}
if (!$commit && $report['delete'] !== [] && !$report['refused']) {
    echo PHP_EOL . 'Nic nezměněno. Změny zapíše spuštění s --commit.' . PHP_EOL;
}
