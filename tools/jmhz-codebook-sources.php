<?php

declare(strict_types=1);

/**
 * Připnuté zdroje číselníků a datového slovníku JMHZ.
 *
 * `sources` popisuje soubory, ze kterých se katalogy staví; `catalogs` připíná výsledné
 * manifesty včetně počtů položek a číselníků, které musí zůstat prázdnou externí referencí.
 * Zdroj bez `url` se obnovuje ručně — downloader ho nikdy nestahuje, jen ověřuje bajty.
 *
 * @return array{
 *     sources:array<string,array{
 *         target:string,
 *         filename:string,
 *         version:string,
 *         url:string|null,
 *         sha256:string,
 *         byte_length:int,
 *         content_types:list<string>,
 *         signature:string
 *     }>,
 *     catalogs:array<string,array{
 *         source_directory?:string,
 *         schema_version:string,
 *         identity_key:string,
 *         identity:string,
 *         manifest_sha256:string,
 *         counts:array<string,int>,
 *         external_reference_codebooks:list<string>,
 *         base_manifest_sha256:string|null
 *     }>
 * }
 */
return [
    'sources' => [
        'dictionary' => [
            'target' => 'dictionary-1.4.1.6',
            'filename' => 'datovy_slovnik_1.4.1.6.xlsx',
            'version' => '1.4.1.6',
            'url' => 'https://developers.mpsv.cz/assets/documents/'
                . 'f389e547-8bc0-4470-9531-f8319ff4d11e/datovy_slovnik_1.4.1.6.xlsx',
            'sha256' => 'e794a56d3baa48dd876ad45a0deb5b1bb77c17a0cb44a3511e8ef4028be69743',
            'byte_length' => 348845,
            'content_types' => [
                'application/octet-stream',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'signature' => 'zip',
        ],
        'control-catalog' => [
            'target' => 'dictionary-1.4.1.6',
            'filename' => 'Katalog kontrol MH(public)_1.4.2.12.xlsx',
            'version' => '1.4.2.12',
            'url' => 'https://developers.mpsv.cz/assets/documents/'
                . '67e01d1b-4b17-4f39-88c3-0e54ef475fd1/Katalog kontrol MH(public)_1.4.2.12.xlsx',
            'sha256' => '9f6f9533f00d754a684c7d8c19d73570a05b2a2c9cf4fa53c6842e5bdf09debd',
            'byte_length' => 200281,
            'content_types' => [
                'application/octet-stream',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'signature' => 'zip',
        ],
        'scenario-matrix' => [
            'target' => 'dictionary-1.4.1.6',
            'filename' => 'datove_scenare_interakce_povinnosti_MH_1.4.0.2.xlsx',
            'version' => '1.4.0.2',
            'url' => 'https://developers.mpsv.cz/assets/documents/'
                . '9fad6021-73d0-4914-80c8-609716b5697d/datove_scenare_interakce_povinnosti_MH_1.4.0.2.xlsx',
            'sha256' => 'cc282115d58a3744348b500a2dcc6eec4a5899b12753ec756f01fe261fd7ff37',
            'byte_length' => 1404300,
            'content_types' => [
                'application/octet-stream',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'signature' => 'zip',
        ],
        'cisob-511-legal-coverage' => [
            'target' => 'external-codebooks-2026-08-31',
            'filename' => 'sb-2025-511-priloha-2-fragment-1093782.ttl',
            'version' => '2026-01-01-2026-08-31',
            'url' => null,
            'sha256' => 'b4f130984c94904d083306b19e47f146e6e703847d315219daf97589a7526d44',
            'byte_length' => 4485761,
            'content_types' => [],
            'signature' => 'utf8-text',
        ],
        'czemalfa-august-coverage' => [
            'target' => 'external-codebooks-2026-08-31',
            'filename' => 'CIS1186_CS_2026-08-13.csv',
            'version' => '2026-08-13',
            'url' => null,
            'sha256' => '940d3ebef6d42294da79c7611654a59aef5beead3a48ffbdffdac9d0f1c58886',
            'byte_length' => 24645,
            'content_types' => [],
            'signature' => 'utf8-text',
        ],
        'cisob-145-2026' => [
            'target' => 'external-codebooks-2026-09-01',
            'filename' => 'sb-2026-145-priloha-2-fragment-1836642.ttl',
            'version' => '2026-09-01',
            'url' => null,
            'sha256' => '2263cd58c4dc589e42bc48f13f30db464ffce16e611762364c73f6a1c5bbc003',
            'byte_length' => 3003386,
            'content_types' => [],
            'signature' => 'utf8-text',
        ],
        'czemalfa-2026-08-26' => [
            'target' => 'external-codebooks-2026-09-01',
            'filename' => 'CIS1186_CS_2026-08-26.csv',
            'version' => '2026-08-26',
            'url' => null,
            'sha256' => '940d3ebef6d42294da79c7611654a59aef5beead3a48ffbdffdac9d0f1c58886',
            'byte_length' => 24645,
            'content_types' => [],
            'signature' => 'utf8-text',
        ],
    ],
    'catalogs' => [
        'dictionary-1.4.1.6/manifest.json' => [
            'schema_version' => 'jmhz-spec-package.v1',
            'identity_key' => 'package_key',
            'identity' => 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.12-rev20261217_manifest-v1',
            'manifest_sha256' => 'f5ca58736eb35747b1a8b30bb79e474363bece7b2b4269d16028d2a183c0e9df',
            'counts' => [
                'attributes' => 442,
                'monthly_attributes' => 234,
                'codebooks' => 46,
                'embedded_codebooks' => 40,
                'external_reference_codebooks' => 6,
                'codebook_entries' => 783,
            ],
            'external_reference_codebooks' => [
                'klasifikace_ekonomickych_ci',
                'klasifikace_v_zamestnani',
                'kody_bank',
                'obce',
                'stat',
                'zdravotni_pojistovny',
            ],
            'base_manifest_sha256' => null,
        ],
        'external-codebooks-2026-08-31/manifest.json' => [
            'schema_version' => 'jmhz-external-codebook-overlay.v1',
            'identity_key' => 'overlay_key',
            'identity' => 'jmhz-external-codebooks-cisob-511-2025-through-2026-08-31_czemalfa-2026-08-13-v1',
            'manifest_sha256' => '4f974e3de74e82dfeb381b37c884d15668a7bd4f9b91281f5d765bb79627a432',
            'counts' => [
                'codebooks' => 2,
                'municipalities' => 6254,
                'countries' => 250,
                'entries' => 6504,
            ],
            'external_reference_codebooks' => [],
            'base_manifest_sha256' => 'f5ca58736eb35747b1a8b30bb79e474363bece7b2b4269d16028d2a183c0e9df',
        ],
        'external-codebooks-2026-09-01/manifest.json' => [
            'schema_version' => 'jmhz-external-codebook-overlay.v1',
            'identity_key' => 'overlay_key',
            'identity' => 'jmhz-external-codebooks-cisob-145-2026_czemalfa-2026-08-26-v1',
            'manifest_sha256' => 'e6ade447d3fbde4c7b8854a843d1d4caa3bd031dbd309e8ef028cfa84879d780',
            'counts' => [
                'codebooks' => 2,
                'municipalities' => 6254,
                'countries' => 250,
                'entries' => 6504,
            ],
            'external_reference_codebooks' => [],
            'base_manifest_sha256' => 'f5ca58736eb35747b1a8b30bb79e474363bece7b2b4269d16028d2a183c0e9df',
        ],
        'external-codebooks-2027-01-01/manifest.json' => [
            'source_directory' => 'external-codebooks-2026-09-01',
            'schema_version' => 'jmhz-external-codebook-overlay.v1',
            'identity_key' => 'overlay_key',
            'identity' => 'jmhz-external-codebooks-cisob-145-2026_czemalfa-2027-01-01-v1',
            'manifest_sha256' => 'b05f98079feb2b6594243b48c10099ca2adb8f1b8a978ac2d26fa074c1a9c40e',
            'counts' => [
                'codebooks' => 2,
                'municipalities' => 6254,
                'countries' => 250,
                'entries' => 6504,
            ],
            'external_reference_codebooks' => [],
            'base_manifest_sha256' => 'a14b6e05f548baf92c2e08bbd785f860340c7cb0c1a733c5da26b921fccd1d36',
        ],
        'external-codebooks-2027-02-01/manifest.json' => [
            'source_directory' => 'external-codebooks-2026-09-01',
            'schema_version' => 'jmhz-external-codebook-overlay.v1',
            'identity_key' => 'overlay_key',
            'identity' => 'jmhz-external-codebooks-cisob-145-2026_czemalfa-2027-02-01-v1',
            'manifest_sha256' => 'b20c57f162d58ab63ad3247aaf241bd1b1e1fc2681ba08a2050fcf7144c443f3',
            'counts' => [
                'codebooks' => 2,
                'municipalities' => 6254,
                'countries' => 250,
                'entries' => 6504,
            ],
            'external_reference_codebooks' => [],
            'base_manifest_sha256' => 'a14b6e05f548baf92c2e08bbd785f860340c7cb0c1a733c5da26b921fccd1d36',
        ],
    ],
];
