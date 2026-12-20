<?php

declare(strict_types=1);

/**
 * Vytvoří číselník KN8 `api/resources/ciselniky/kn{rok}.tsv` z Formex XML přílohy
 * prováděcího nařízení Komise, kterým se pro daný rok mění příloha I nařízení Rady (EHS)
 * č. 2658/87 (kombinovaná nomenklatura).
 *
 * Postup roční aktualizace:
 *   1. Najděte nařízení pro nový rok (vychází koncem října, ČSÚ ho odkazuje na
 *      https://csu.gov.cz/intrastat_combined_nomenclature) a jeho CELEX (např. 32026R2163).
 *   2. Stáhněte notici: curl -H "Accept: application/xml;notice=branch" -H "Accept-Language: ces"
 *      http://publications.europa.eu/resource/celex/<CELEX> a v ní najděte manifestaci
 *      `cellar/<id>.0002.02/DOC_1` (Formex ZIP, čeština). Stáhněte ji a rozbalte do prázdného adresáře.
 *   3. php tools/buildCombinedNomenclature.php <příloha .fmx.xml> <rok> <popis zdroje> <URL> <SHA-256 ZIPu>
 *      > api/resources/ciselniky/kn<rok>.tsv
 *   4. Upravte očekávané počty v IntrastatCodebooksTest a pusťte testy Intrastatu.
 *
 * Bere se jen Část druhá přílohy (celní sazebník). Popis kódu skládá odrážkové úrovně pod
 * čtyřmístným číslem; poznámky pod čarou se vynechávají.
 */

if ($argc < 6) {
    fwrite(STDERR, "Použití: php tools/buildCombinedNomenclature.php <annex.fmx.xml> <rok> <popis zdroje> <URL Formex> <SHA-256>\n");
    exit(2);
}
[, $file, $year, $sourceTitle, $sourceUrl, $sha256] = $argv;
if (preg_match('/^20[0-9]{2}$/D', $year) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1) {
    fwrite(STDERR, "Neplatný rok nebo otisk SHA-256.\n");
    exit(2);
}

$dom = new DOMDocument();
if (!$dom->load($file, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
    fwrite(STDERR, "Soubor Formex nejde načíst.\n");
    exit(1);
}

$text = static function (DOMNode $node, bool $root = true) use (&$text): string {
    if ($node instanceof DOMText) {
        return $node->data;
    }
    if (!$node instanceof DOMElement) {
        return '';
    }
    $name = $node->tagName;
    if ($name === 'NOTE') {
        return '';
    }
    if ($name === 'QUOT.START') {
        return '„';
    }
    if ($name === 'QUOT.END') {
        return '“';
    }
    if (!$root && $name === 'FT' && $node->getAttribute('TYPE') === 'CN' && $node->childElementCount === 0) {
        $digits = trim($node->textContent);
        $groups = [substr($digits, 0, 4)];
        for ($i = 4; $i < strlen($digits); $i += 2) {
            $groups[] = substr($digits, $i, 2);
        }
        return implode(' ', $groups);
    }
    $out = '';
    foreach ($node->childNodes as $child) {
        $out .= $text($child, false);
    }
    return $root ? trim((string) preg_replace('/\s+/u', ' ', $out)) : $out;
};

$partTwo = null;
foreach ($dom->getElementsByTagName('GR.SEQ') as $seq) {
    $title = null;
    foreach ($seq->childNodes as $child) {
        if ($child instanceof DOMElement && $child->tagName === 'TITLE') {
            foreach ($child->childNodes as $ti) {
                if ($ti instanceof DOMElement && $ti->tagName === 'TI') {
                    $title = $text($ti);
                }
            }
        }
    }
    if ($title === 'ČÁST DRUHÁ') {
        $partTwo = $seq;
        break;
    }
}
if ($partTwo === null) {
    fwrite(STDERR, "Část druhá přílohy nebyla nalezena.\n");
    exit(1);
}

$rows = [];
$seen = [];
$headings = [];
$heading = null;
$stack = [];
foreach ($partTwo->getElementsByTagName('ROW') as $row) {
    if ($row->getAttribute('TYPE') === 'HEADER') {
        continue;
    }
    $cells = [];
    foreach ($row->childNodes as $cell) {
        if ($cell instanceof DOMElement && $cell->tagName === 'CELL') {
            $cells[$cell->getAttribute('COL')] = $cell;
        }
    }
    if (!isset($cells['2'])) {
        continue;
    }
    $code = isset($cells['1']) ? (string) preg_replace('/\D/', '', $cells['1']->textContent) : '';
    if ($code === '9880' || ($code !== '' && !in_array(strlen($code), [4, 6, 8], true))) {
        continue;
    }
    $description = $text($cells['2']);
    $level = 0;
    if (preg_match('/^((?:–\s*)+)(.*)$/u', $description, $m) === 1) {
        $level = substr_count($m[1], '–');
        $description = $m[2];
    }
    $description = trim(rtrim(trim($description), ':'));

    if ($code !== '' && $level === 0) {
        $heading = substr($code, 0, 4);
        $stack = [];
        if (!isset($headings[$heading]) && $description !== '') {
            $headings[$heading] = true;
            $rows[] = [$heading, $description];
        }
        if (strlen($code) === 8 && !isset($seen[$code])) {
            $seen[$code] = true;
            $rows[] = [$code, $description];
        }
        continue;
    }
    if ($level === 0) {
        continue;
    }
    $stack = array_filter($stack, static fn (int $key): bool => $key < $level, ARRAY_FILTER_USE_KEY);
    $stack[$level] = $description;
    if (strlen($code) === 8 && !isset($seen[$code])) {
        ksort($stack);
        $seen[$code] = true;
        $rows[] = [$code, implode(' / ', $stack)];
    }
}

$count = count($seen);
echo "# Kombinovaná nomenklatura (KN) {$year} - platné osmimístné kódy zboží pro Intrastat\n";
echo "# Zdroj: {$sourceTitle}\n";
echo "# Strojově čitelná podoba: Formex XML (čeština) z Cellar Úřadu pro publikace EU,\n";
echo "#   {$sourceUrl} (SHA-256 {$sha256})\n";
echo '# Staženo ' . date('Y-m-d') . ". Platí pro referenční období leden až prosinec {$year}.\n";
echo "# Obsah: Část druhá přílohy I (celní sazebník, kapitoly 1-97 a 99), {$count} kódů KN8. Kapitola 98 (kompletní průmyslový celek 9880XX00) není součástí.\n";
echo "# Formát: kód<TAB>popis. Čtyřmístné řádky jsou čísla (nadpisy), osmimístné řádky platné kódy KN8; popis kódu skládá odrážkové úrovně pod číslem oddělené \" / \".\n";
foreach ($rows as [$code, $description]) {
    echo $code, "\t", str_replace("\t", ' ', $description), "\n";
}
fwrite(STDERR, "Kódů KN8: {$count}\n");
