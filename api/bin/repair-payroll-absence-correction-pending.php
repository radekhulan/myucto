<?php

declare(strict_types=1);

/**
 * Zhasnutí příznaku „absence čeká na opravu mzdového běhu“ tam, kde už oprava
 * PROBĚHLA.
 *
 * ── Co je špatně ────────────────────────────────────────────────────────────
 * `payroll_absences.correction_pending` se rozsvítí, když se zruší (nebo změní)
 * absence, která už byla ve schváleném mzdovém běhu — je to poznámka „tenhle
 * měsíc se musí přepočítat“. Nikde se ale nezhasínal, ani po opravné revizi,
 * která přesně tohle udělala.
 *
 * Následek byl trvalý: uzávěrka mzdového roku počítá nevyřízenou dovolenou přes
 * `status = 'requested' OR correction_pending = 1`
 * ({@see \MyInvoice\Repository\Payroll\PayrollYearCloseRepository::openLeaveCount()}),
 * takže jedna zrušená dovolená držela rok neuzavíratelný napořád — a shodit ten
 * příznak nešlo odnikud, protože zrušená absence se už znovu rozhodnout nedá.
 * Týž příznak navíc vyřazuje absenci z podkladů JMHZ.
 *
 * Nově ho zhasíná schválení revize
 * ({@see \MyInvoice\Repository\Payroll\PayrollRunRepository::clearAbsenceCorrectionPending()}).
 * Tenhle skript dorovná HISTORICKÁ data — období, která už schválená jsou
 * a znovu se schvalovat nebudou.
 *
 * ── Co skript dělá ──────────────────────────────────────────────────────────
 * Zhasne příznak u zrušených absencí, které už neobsahuje žádná platná schválená
 * revize měsíců, do kterých zasahují: oprava buď proběhla, nebo jde o měsíc
 * převzatý z předchozího programu, kde nebylo co opravovat. Absence, kterou
 * platná mzda pořád obsahuje, zůstává beze změny. Nic jiného nemění.
 *
 * Použití:
 *   php api/bin/repair-payroll-absence-correction-pending.php            # DRY-RUN
 *   php api/bin/repair-payroll-absence-correction-pending.php --apply
 *   php api/bin/repair-payroll-absence-correction-pending.php --supplier=1 --apply
 *
 * Cílovou databázi lze přepnout přes MYINVOICE_DB_NAME.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}
require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollRunRepository;

$opts = getopt('', ['apply', 'supplier::']);
$apply = array_key_exists('apply', $opts);
$supplierFilter = isset($opts['supplier']) ? (int) $opts['supplier'] : null;

$container = Bootstrap::buildApp()->getContainer();
$db = $container->get(Connection::class);
$runs = $container->get(PayrollRunRepository::class);
$pdo = $db->pdo();

$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
echo "Nevyřízené opravy absencí — databáze: {$dbName} · "
    . ($apply ? 'ZÁPIS' : 'DRY-RUN') . "\n\n";

$rows = $runs->settledAbsenceCorrections($supplierFilter);

if ($rows === []) {
    echo "Nic k uzavření.\n";
    exit(0);
}

foreach ($rows as $row) {
    printf(
        "  firma %d · absence %d (%s) %s–%s\n",
        $row['supplier_id'],
        $row['id'],
        $row['absence_type'],
        $row['date_from'],
        $row['date_to'],
    );
}

printf("\nCelkem %d absencí.\n", count($rows));

if (!$apply) {
    echo "DRY-RUN — nic se nezapsalo. Spusť s --apply.\n";
    exit(0);
}

$cleared = 0;
$pdo->beginTransaction();
try {
    foreach ($rows as $row) {
        if ($runs->clearSettledAbsenceCorrection($row['supplier_id'], $row['id'], $row['row_version'])) {
            $cleared++;
        }
    }
    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'CHYBA: ' . $e->getMessage() . "\n");
    exit(1);
}

printf("Uzavřeno %d absencí.\n", $cleared);
