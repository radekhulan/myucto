<?php

declare(strict_types=1);

/**
 * Sestaví `releases.json`: přehled publikovaných vydání s poznámkami z `.github/release-notes/`.
 *
 *   php tools/build-releases-json.php [--current=X.Y.Z] [--github=releases.json] [--out=cesta]
 *
 * Publikované vydání = git tag `vX.Y.Z`. S `--github` (výstup `gh api --paginate repos/…/releases`)
 * se vynechají tagy, ke kterým GitHub release nevznikl nebo je v konceptu. Platí to od nejstaršího
 * dochovaného releasu, starší se na GitHubu časem mažou. `--current` je právě vydávaná verze,
 * jejíž release teprve vznikne.
 */

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../api/src/Service/Update/ReleaseNotes.php';

use MyInvoice\Service\Update\ReleaseNotes;

$root = dirname(__DIR__);
$opt = getopt('', ['current:', 'github:', 'out:']);
$current = isset($opt['current']) ? ltrim((string) $opt['current'], 'v') : null;
$out = (string) ($opt['out'] ?? $root . '/api/resources/releases/releases.json');

$fail = static function (string $message): never {
    fwrite(STDERR, "[build-releases-json] {$message}\n");
    exit(1);
};
if ($current !== null && !ReleaseNotes::isVersion($current)) $fail('Neplatná verze --current.');

$lines = [];
exec('git -C ' . escapeshellarg($root) . ' for-each-ref --format=' . escapeshellarg('%(refname:short) %(creatordate:iso-strict)') . ' refs/tags', $lines, $rc);
if ($rc !== 0) $fail('Nelze přečíst tagy z gitu.');
$published = [];
foreach ($lines as $line) {
    [$tag, $date] = explode(' ', $line, 2) + [1 => ''];
    $version = ltrim($tag, 'v');
    if (ReleaseNotes::isVersion($version)) $published[$version] = $date;
}

if (isset($opt['github'])) {
    $raw = (string) @file_get_contents((string) $opt['github']);
    // `gh api --paginate` řadí pole stránek za sebe.
    $rows = json_decode((string) preg_replace('/\]\s*\[/', ',', trim($raw)), true);
    if (!is_array($rows) || $rows === []) $fail('Seznam releasů z GitHubu je prázdný nebo nečitelný.');
    $releases = [];
    foreach ($rows as $row) {
        $version = ltrim((string) ($row['tag_name'] ?? ''), 'v');
        if (!ReleaseNotes::isVersion($version) || ($row['draft'] ?? false) || ($row['prerelease'] ?? false)) continue;
        $releases[$version] = (string) ($row['published_at'] ?? '');
    }
    if ($releases === []) $fail('GitHub nevrátil žádné publikované vydání.');
    uksort($releases, 'version_compare');
    $oldest = (string) array_key_first($releases);
    foreach (array_keys($published) as $version) {
        if (isset($releases[$version])) $published[$version] = $releases[$version];
        elseif (version_compare((string) $version, $oldest, '>')) unset($published[$version]);
    }
}
if ($current !== null) $published[$current] = ($published[$current] ?? '') ?: gmdate('c');
if ($published === []) $fail('Žádné publikované vydání.');
uksort($published, static fn ($a, $b): int => version_compare((string) $b, (string) $a));

$items = [];
foreach ($published as $version => $date) {
    $notes = (string) @file_get_contents("$root/.github/release-notes/v$version.md");
    $items[] = [
        'version'      => (string) $version,
        'published_at' => $date !== '' ? $date : null,
        'summary'      => ReleaseNotes::summary($notes),
        'notes_md'     => ReleaseNotes::body($notes),
        'url'          => "https://github.com/radekhulan/myucto/releases/tag/v$version",
    ];
}
if ($current !== null && ($items[0]['version'] !== $current || $items[0]['notes_md'] === '')) {
    $fail("Vydání $current není nejnovější, nebo k němu chybí poznámky.");
}

if (!is_dir(dirname($out)) && !mkdir(dirname($out), 0775, true)) $fail('Nelze založit cílovou složku.');
$json = json_encode(
    ['schema' => 1, 'generated_at' => gmdate('c'), 'latest' => $items[0]['version'], 'releases' => $items],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
);
if (file_put_contents($out, $json . "\n") === false) $fail("Nelze zapsat $out.");
printf("[build-releases-json] %d vydání, nejnovější %s, %d kB\n", count($items), $items[0]['version'], intdiv(strlen($json), 1024));
