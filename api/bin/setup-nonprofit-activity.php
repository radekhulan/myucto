<?php

declare(strict_types=1);

/**
 * Nastavení Činnosti spolku účtujícího podle vyhlášky 504 (jedna firma).
 *
 * Výkaz zisku a ztráty 504 potřebuje na každém zaúčtovaném řádku tříd 5 a 6 systémovou
 * dimenzi Činnost (hlavní / hospodářská). Skript:
 *   1. založí chybějící systémové dimenze (Činnost, Druh činnosti, Daňový režim),
 *   2. hodnotám vlastní dimenze (výchozí Středisko) nastaví odvozenou Činnost podle kódu
 *      (--map) nebo předpony kódu (--map-prefix); nové doklady i mzdy ji pak dostanou samy,
 *   3. zaúčtovaným řádkům bez Činnosti ji doplní (hromadné doplnění členění, režim
 *      „odvodit z implikací", dávka s odůvodněním v auditní stopě, původ `derived`),
 *   4. ověří, že řádky bez Činnosti nezbyly a výkaz 504 se spočítá.
 *
 * Bez --apply běží vše v transakci, která se vrátí zpět (náhled přesně toho, co se stane).
 * S --apply se kroky 1 až 3 potvrdí v jedné transakci. Opakovaný běh nic nezmění.
 *
 * Použití:
 *   php api/bin/setup-nonprofit-activity.php --supplier=12 --map-prefix=1=main,2=economic,0=main
 *   php api/bin/setup-nonprofit-activity.php --supplier=12 --map=HC=main,VC=economic --from=2025-01-01 --apply
 * Volby:
 *   --supplier=ID          firma (povinné)
 *   --map=KOD=main|economic,...         Činnost podle přesného kódu hodnoty
 *   --map-prefix=PREDPONA=main|economic,...  Činnost podle předpony kódu (vyhrává nejdelší)
 *   --fallback=main|economic             Činnost pro hodnoty, které --map ani --map-prefix nepokryje
 *   --type=KOD             kód vlastního typu dimenze (výchozí typ Středisko)
 *   --from=YYYY-MM-DD      doplnit jen řádky od data (výchozí všechna otevřená období)
 *   --user=ID              uživatel zapsaný jako autor změn (výchozí bez autora)
 *   --json                 výstup jako JSON
 *   --apply                provést (jinak jen náhled)
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Service\Accounting\Dimension\NonprofitActivitySetup;

$options = getopt('', ['supplier:', 'map:', 'map-prefix:', 'fallback:', 'type:', 'from:', 'user:', 'json', 'apply', 'help']);
if (isset($options['help']) || !isset($options['supplier'])) {
    fwrite(STDERR, "Použití: php api/bin/setup-nonprofit-activity.php --supplier=ID [--map=KOD=main|economic,...] [--map-prefix=1=main,2=economic]\n"
        . "         [--fallback=main|economic] [--type=KOD] [--from=YYYY-MM-DD] [--user=ID] [--json] [--apply]\n");
    exit(isset($options['help']) ? 0 : 2);
}

/** @return array<string,string> */
$pairs = static function (?string $raw, string $option): array {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', (string) $raw)), static fn (string $part): bool => $part !== '') as $part) {
        $pos = strrpos($part, '=');
        if ($pos === false || $pos === 0) {
            fwrite(STDERR, "Neplatná položka {$option}: {$part} (čekám KOD=main|economic)\n");
            exit(2);
        }
        $out[substr($part, 0, $pos)] = strtolower(substr($part, $pos + 1));
    }
    return $out;
};

$supplierId = (int) $options['supplier'];
$map = $pairs($options['map'] ?? null, '--map');
$prefixes = $pairs($options['map-prefix'] ?? null, '--map-prefix');
$fallback = isset($options['fallback']) ? strtolower((string) $options['fallback']) : null;
$apply = isset($options['apply']);
if ($supplierId <= 0) {
    fwrite(STDERR, "--supplier musí být kladné ID firmy.\n");
    exit(2);
}

$container = Bootstrap::buildContainer();
try {
    $report = $container->get(NonprofitActivitySetup::class)->run(
        $supplierId,
        $map,
        $prefixes,
        isset($options['type']) ? (string) $options['type'] : null,
        isset($options['from']) ? (string) $options['from'] : null,
        $apply,
        isset($options['user']) ? (int) $options['user'] : null,
        $fallback,
    );
} catch (\Throwable $e) {
    fwrite(STDERR, 'Chyba: ' . $e->getMessage() . "\n");
    exit(1);
}

if (isset($options['json'])) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

$label = static fn (?string $activity): string => ['main' => 'hlavní', 'economic' => 'hospodářská'][$activity ?? ''] ?? '-';
echo ($apply ? 'PROVEDENÍ' : 'NÁHLED (nic se nezapíše, spusťte s --apply)') . " - firma #{$report['supplier_id']} {$report['supplier']}\n\n";
echo '1. Systémové dimenze: ' . ($report['system']['created'] === [] ? 'už existují' : 'založí se ' . implode(', ', $report['system']['created'])) . "\n";
echo "2. Odvozená Činnost z dimenze {$report['type']['name']} ({$report['type']['code']}):\n";
$counts = array_count_values(array_column($report['implications'], 'action'));
foreach ($report['implications'] as $row) {
    $text = match ($row['action']) {
        'set' => 'nastaví se ' . $label($row['activity']),
        'change' => 'změní se ' . $label($row['before']) . ' → ' . $label($row['activity']),
        'keep' => 'beze změny (' . $label($row['activity']) . ')',
        default => 'bez Činnosti (kód nepokrývá --map ani --map-prefix)',
    };
    printf("   %-20s %s\n", $row['code'], $text);
}
printf("   celkem: nastaví %d, změní %d, beze změny %d, bez Činnosti %d\n", $counts['set'] ?? 0, $counts['change'] ?? 0, $counts['keep'] ?? 0, $counts['skip'] ?? 0);
echo '3. Doplnění Činnosti zaúčtovaným řádkům' . ($report['from'] !== null ? " od {$report['from']}" : '') . ":\n";
foreach ($report['periods'] as $row) {
    $text = match ($row['status']) {
        'applied', 'preview' => sprintf('%s %d řádků (k doplnění %d, přeskočeno %d)', $row['status'] === 'applied' ? 'doplněno' : 'doplní se',
            $row['changed_lines'], $row['derived'], $row['skipped_lines']) . ($row['batch_id'] !== null ? ", dávka #{$row['batch_id']}" : ''),
        'nothing' => 'není co doplnit' . ($row['line_count'] > 0 ? " ({$row['line_count']} řádků se zjištěním čeká na ruční rozhodnutí)" : ''),
        'closed' => 'uzavřené období, beze změny',
        default => (string) $row['note'],
    };
    printf("   %s - %s: %s\n", $row['starts_on'], $row['ends_on'], $text);
}
if ($report['check'] !== null) {
    echo "4. Kontrola:\n";
    echo '   řádky tříd 5 a 6 bez Činnosti: ' . $report['check']['missing_lines'] . "\n";
    foreach ($report['check']['periods'] as $row) {
        echo "   výkaz 504 období #{$row['period_id']}: " . ($row['ok'] ? 'OK' : 'CHYBA - ' . $row['message']) . "\n";
    }
}
