<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Myucto;

use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecPackageCatalog;
use UnexpectedValueException;

final class MyuctoJmhzPackage
{
    private const HISTORICAL = [
        'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.12_manifest-v1' =>
            '2d73a43d98d8d6954fbaa54e718eaddc8578dba9a698911895c0f9886e8e4350',
        'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.11_manifest-v1' =>
            '39bb516b4fff204c44f0b8a6b9e0ec40601ef73af79460bdf937777e046c00d8',
        'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.10_manifest-v1' =>
            'de478274906eac47d5d51c3a5837a8278ade1fa0dba3fc5dcde6c86d5d05113d',
        'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.9_manifest-v1' =>
            '3d8b45317198db8d21d1eda6aed304ad70bdf8448bc4a118d7092c7bd5a05fe3',
        'jmhz-xsd-1.4.3.4_dictionary-1.4.1.6_controls-source-1.4.2.8_manifest-v1' =>
            '429e3de56e37442f35fdf8a79aab4bdff49a99beb8b3ac06afa8306312c1d205',
        'jmhz-xsd-1.4.3.4_dictionary-1.4.1.6_controls-source-1.4.2.7_manifest-v1' =>
            'f449e605be6f1ee293f3ac359ab4921604c5fc9a225d71fee51b4f94584a0a6b',
        'jmhz-xsd-1.5.0.3_dictionary-1.5.0.3_controls-source-1.5.0.4_manifest-v1' =>
            'fc244e34b74117cfc332b62d787738754562b91c61f33ee29370197967f8e5b0',
    ];

    /** @return array{manifest_sha256:string,payload:array<string,mixed>} */
    public static function load(string $key, ?string $hash, ?string $json): array
    {
        $trusted = self::HISTORICAL[$key] ?? null;
        if ($trusted === null) {
            return (new JmhzSpecPackageCatalog())->load($key, $hash);
        }
        if ($hash !== $trusted || $json === null) {
            throw new UnexpectedValueException('V záloze chybí ověřený historický balík JMHZ.');
        }

        $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)
            || ($manifest['manifest_sha256'] ?? null) !== $trusted
            || !is_array($manifest['payload'] ?? null)
            || ($manifest['payload']['package_key'] ?? null) !== $key
        ) {
            throw new UnexpectedValueException('Historický balík JMHZ v záloze neodpovídá původní verzi.');
        }
        $verified = ['manifest_sha256' => $trusted, 'payload' => $manifest['payload']];
        JmhzSpecPackageCatalog::validateManifest($verified);

        return $verified;
    }
}
