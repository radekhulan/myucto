<?php

declare(strict_types=1);

namespace MyInvoice\Service\Epo;

use MyInvoice\Service\Xml\SafeXmlLoader;
use MyInvoice\Service\Xml\UnsafeXmlException;
use RuntimeException;

final class EpoSchemaCatalog
{
    private const DIR = __DIR__ . '/../../../xsd/';
    public const MAX_BYTES = 16 * 1024 * 1024;

    public static function entries(): array
    {
        return json_decode(file_get_contents(self::DIR . 'epo-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function schema(string $code): string
    {
        $entry = self::entries()[$code] ?? null;
        if (!isset($entry['file'])) {
            throw new RuntimeException('Pro písemnost není dostupné schéma.');
        }
        $bytes = file_get_contents(self::DIR . $entry['file']);
        if (str_ends_with($entry['file'], '.gz')) {
            $bytes = gzdecode($bytes, 4 * 1024 * 1024);
        }
        $source = str_replace("\r\n", "\n", (string) $bytes);
        if (!hash_equals($entry['sha256'], hash('sha256', $source))) {
            throw new RuntimeException('Otisk schématu EPO neodpovídá katalogu.');
        }
        return $source;
    }

    public static function check(string $xml): array
    {
        $failure = ['status' => 'invalid_xml', 'code' => null, 'errors' => []];
        try {
            $dom = SafeXmlLoader::load($xml, self::MAX_BYTES, LIBXML_NO_XXE, 500_000);
        } catch (UnsafeXmlException) {
            return $failure;
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $root = $dom->documentElement;
            if ($root?->tagName !== 'Pisemnost' || $root->childElementCount !== 1) {
                return $failure;
            }
            $code = $root->firstElementChild->tagName;
            $entry = self::entries()[$code] ?? null;
            if (!isset($entry['file'])) {
                return ['status' => 'unsupported', 'code' => $code, 'errors' => []];
            }

            libxml_clear_errors();
            $valid = $dom->schemaValidateSource(self::schema($code));
            $errors = [];
            if (!$valid) {
                foreach (array_slice(libxml_get_errors(), 0, 20) as $error) {
                    $errors[] = $error->line . ' · ' . mb_substr(trim($error->message), 0, 350);
                }
            }
            return [
                'status' => $valid ? 'passed' : 'failed', 'code' => $code,
                'title' => $entry['title'], 'version' => $entry['version'], 'date' => $entry['date'],
                'errors' => $errors,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
