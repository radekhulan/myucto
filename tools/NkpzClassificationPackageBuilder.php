<?php

declare(strict_types=1);

use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationNkpzClassification;

require dirname(__DIR__) . '/api/vendor/autoload.php';

/**
 * Staví deterministický manifest Národní klasifikace postavení v zaměstnání
 * (NKPZ) z dat iSMS ČSÚ. Jde o referenci a zdroj názvů, kódy pro REGZEC určuje EDV.
 * Export je připnutý otiskem i počtem bajtů; jiný soubor znamená jiné vydání
 * a builder musí spadnout, ne tiše postavit jiný manifest.
 */
final class NkpzClassificationPackageBuilder
{
    public const SOURCE_FILENAME = 'CIS80145_CS_2026-11-03.csv';
    public const SOURCE_SHA256 =
        '9a82d70e812b520b348f2e638f7cd506b5915c2f63c79e6b43f9416b8ecabf4c';
    public const SOURCE_BYTES = 11168;
    public const RETRIEVED_ON = '2026-11-03';
    public const EXPORT_URL =
        'https://apl2.czso.cz/iSMS/do_cis_export?kodcis=80145&typdat=0&datpohl=01.01.2027&cisjaz=203&format=2';
    public const SOURCE_URL = 'https://apl2.czso.cz/iSMS/klasstru.jsp?kodcis=80145';
    public const EXPECTED_COUNT = 65;
    public const REVISION_SOURCE_FILENAME = 'CIS80155_CS_2026-12-01.csv';
    public const REVISION_SOURCE_SHA256 =
        'd5914cc1751a3f9757dce8fb6dfd50e1d3a5d3331a70e89909ff34e4b8094923';
    public const REVISION_SOURCE_BYTES = 11222;

    private const HEADER = [
        'kodjaz', 'akrcis', 'kodcis', 'uroven', 'chodnota', 'zkrtext', 'text', 'admplod', 'admnepo', 'nadvaz',
    ];

    public function build(string $sourceDirectory, string $outputPath, bool $revision = false): void
    {
        $catalogCode = $revision ? 80155 : 80145;
        $filename = $revision ? self::REVISION_SOURCE_FILENAME : self::SOURCE_FILENAME;
        $sha256 = $revision ? self::REVISION_SOURCE_SHA256 : self::SOURCE_SHA256;
        $length = $revision ? self::REVISION_SOURCE_BYTES : self::SOURCE_BYTES;
        $path = $sourceDirectory . DIRECTORY_SEPARATOR . $filename;
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false
            || strlen($bytes) !== $length
            || !hash_equals($sha256, hash('sha256', $bytes))
        ) {
            throw new RuntimeException('Export NKPZ neodpovídá připnutému otisku nebo velikosti.');
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF") || !mb_check_encoding($bytes, 'UTF-8')) {
            throw new RuntimeException('Export NKPZ není čisté UTF-8 bez BOM.');
        }

        $lines = preg_split('/\r?\n/', rtrim($bytes, "\r\n"));
        if (!is_array($lines) || str_getcsv((string) array_shift($lines), ',', '"', '') !== self::HEADER) {
            throw new RuntimeException('Export NKPZ má jinou hlavičku, než builder zná.');
        }
        $entries = [];
        $byLevel = [];
        foreach ($lines as $index => $line) {
            $cells = str_getcsv($line, ',', '"', '');
            if (count($cells) !== count(self::HEADER)) {
                throw new RuntimeException('Řádek ' . ($index + 2) . ' exportu NKPZ nemá očekávaný počet sloupců.');
            }
            $row = array_combine(self::HEADER, $cells);
            if ($row['kodjaz'] !== 'CS' || $row['akrcis'] !== 'NKPZ_KL' || $row['kodcis'] !== (string) $catalogCode) {
                throw new RuntimeException('Řádek ' . ($index + 2) . ' nepatří do číselníku NKPZ.');
            }
            $level = (int) $row['uroven'];
            $entry = [
                'ordinal' => $index + 1,
                'code' => $row['chodnota'],
                'level' => $level,
                'parent_code' => $row['nadvaz'] === '' ? null : $row['nadvaz'],
                'label' => trim($row['text']),
                'short_label' => trim($row['zkrtext']),
                'valid_from' => $row['admplod'],
                'valid_to' => $row['admnepo'] === '9999-09-09' ? null : $row['admnepo'],
                'source_locator' => $filename . ', řádek ' . ($index + 2),
            ];
            $entry['row_hash'] = hash('sha256', CanonicalJson::encode($entry));
            $entries[] = $entry;
            $byLevel[(string) $level] = ($byLevel[(string) $level] ?? 0) + 1;
        }
        if (count($entries) !== self::EXPECTED_COUNT) {
            throw new RuntimeException('Export NKPZ má ' . count($entries) . ' položek, připnuto je ' . self::EXPECTED_COUNT . '.');
        }
        ksort($byLevel, SORT_STRING);

        $payload = [
            'schema_version' => PayrollRegistrationNkpzClassification::SCHEMA_VERSION,
            'package_key' => $revision
                ? PayrollRegistrationNkpzClassification::REVISION_PACKAGE_KEY
                : PayrollRegistrationNkpzClassification::PACKAGE_KEY,
            'parser_version' => 1,
            'publisher' => 'Český statistický úřad',
            'usage_policy' => 'authoritative_validation_only',
            'source' => [
                'filename' => $filename,
                'sha256' => $sha256,
                'byte_length' => $length,
                'media_type' => 'text/csv; charset=UTF-8; header=present',
                'url' => str_replace('80145', (string) $catalogCode, self::SOURCE_URL),
                'export_url' => str_replace('80145', (string) $catalogCode, self::EXPORT_URL),
                'retrieved_on' => $revision ? '2026-12-06' : self::RETRIEVED_ON,
            ],
            'classification' => [
                'catalog_code' => $catalogCode,
                'catalog_acronym' => 'NKPZ_KL',
                'legal_basis' => $revision
                    ? 'Sdělení ČSÚ č. 228/2026 Sb., o aktualizaci Národní klasifikace postavení v zaměstnání (NKPZ)'
                    : 'Sdělení ČSÚ č. 401/2024 Sb., o zavedení Národní klasifikace postavení v zaměstnání (NKPZ)',
                'classification_effective_from' => $revision
                    ? PayrollRegistrationNkpzClassification::REVISION_EFFECTIVE_FROM : '2025-01-01',
                'snapshot_for' => '2027-01-01',
            ],
            'applies_from' => $revision
                ? PayrollRegistrationNkpzClassification::REVISION_EFFECTIVE_FROM
                : PayrollRegistrationNkpzClassification::APPLIES_FROM,
            'counts' => [
                'entries' => count($entries),
                'by_level' => $byLevel,
            ],
            'content_hash' => hash('sha256', CanonicalJson::encode(['entries' => $entries])),
            'entries' => $entries,
        ];
        $manifest = [
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            'payload' => $payload,
        ];
        PayrollRegistrationNkpzClassification::validateManifest($manifest);

        $json = json_encode(
            $manifest,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
        );
        if (file_put_contents($outputPath, $json . "\n") === false) {
            throw new RuntimeException('Manifest NKPZ nelze zapsat.');
        }
        fwrite(STDOUT, sprintf(
            "NKPZ: %d položek %s, manifest_sha256=%s\n",
            count($entries),
            json_encode($byLevel, JSON_THROW_ON_ERROR),
            $manifest['manifest_sha256'],
        ));
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $root = dirname(__DIR__) . '/api/resources/payroll/nkpz/';
    $original = $root . PayrollRegistrationNkpzClassification::DIRECTORY;
    $revision = $root . PayrollRegistrationNkpzClassification::REVISION_DIRECTORY;
    $builder = new NkpzClassificationPackageBuilder();
    $builder->build($original, $original . '/manifest.json');
    $builder->build($revision, $revision . '/manifest.json', true);
}
