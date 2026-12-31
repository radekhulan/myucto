<?php

declare(strict_types=1);

use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzExternalCodebookCatalog;

require dirname(__DIR__) . '/api/vendor/autoload.php';

/**
 * Hlídá, jak daleko sahá číselník obcí a států pro měsíční hlášení. Po jeho
 * konci se hlášení nesestaví žádnému zaměstnavateli, proto se blížící se konec
 * hlásí v CI dřív, než na něj narazí uživatelé.
 */
const WARN_DAYS = 90;
const FAIL_DAYS = 10;

$today = new DateTimeImmutable($argv[1] ?? 'today');
$through = JmhzExternalCodebookCatalog::publishedThrough();
$days = (int) $today->diff(new DateTimeImmutable($through))->format('%r%a');
$message = "Číselník obcí a států pro JMHZ sahá do {$through} (zbývá dní: {$days}). "
    . 'Postup doplnění je v api/resources/payroll/jmhz/README.md.';

if ($days < FAIL_DAYS) {
    fwrite(STDERR, "::error::{$message}\n");
    exit(1);
}
echo $days < WARN_DAYS ? "::warning::{$message}\n" : $message . "\n";
