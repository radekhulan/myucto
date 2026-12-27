<?php

declare(strict_types=1);

use MyInvoice\Service\Ai\Assistant\AssistantRuleCatalog;
use MyInvoice\Service\Ai\Assistant\AssistantCodeMessages;

$root = dirname(__DIR__);
require $root . '/api/vendor/autoload.php';

$resourceDir = $root . '/api/resources/assistant';
$sources = AssistantCodeMessages::fingerprints($root);
if (in_array(null, $sources, true)) exit(1);
if (in_array('--print-messages', $argv, true)) {
    echo "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($sources, true) . ";\n";
    exit(0);
}
if ($sources !== require $resourceDir . '/message-sources.php') {
    fwrite(STDERR, "Změnily se podklady chybových hlášení. Po ověření obnovte otisky pomocí --print-messages.\n");
    exit(1);
}
$definitions = require $resourceDir . '/rule-definitions.php';
$fingerprints = AssistantRuleCatalog::fingerprints($root, $definitions, true);

foreach ($fingerprints as $id => $fingerprint) {
    if (in_array(null, $fingerprint, true)) {
        fwrite(STDERR, 'Neplatný zdroj pravidla ' . $id . ': ' . implode(', ', array_keys($fingerprint, null, true)) . PHP_EOL);
        exit(1);
    }
}
if (in_array('--print', $argv, true)) {
    echo "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($fingerprints, true) . ";\n";
    exit(0);
}
$reviewed = require $resourceDir . '/rule-attestation.php';
if ($reviewed !== $fingerprints) {
    fwrite(STDERR, "Změnily se podklady katalogu AI asistenta. Po kontrole pravidel, zdrojů a testů obnovte otisky pomocí --print.\n");
    exit(1);
}
echo 'Katalog pravidel odpovídá verzi ' . trim((string) file_get_contents($root . '/VERSION')) . ".\n";
