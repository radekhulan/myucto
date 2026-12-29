<?php

declare(strict_types=1);

/**
 * Profily balíku specifikace JMHZ pro buildery
 * (`JmhzDictionaryPackageBuilder`, `JmhzControlCatalogPackageBuilder`,
 * `JmhzScenarioRequirementPackageBuilder`).
 *
 * Každý profil připíná zdrojové sešity (SHA-256), verze a identitu balíku.
 * Profil `2026` odpovídá dosud nasazenému balíku (XSD 1.4.3.6), profil `2027`
 * balíku pro rok 2027 (XSD 1.5.0.4). Builder bez volby `--profile=` používá
 * profil `2026`, takže stávající výstup zůstává bajtově stejný.
 *
 * `manifest_sha256` je otisk manifestu slovníku (`manifest.json`) daného
 * balíku; control a scenario builder ho zapisují do svých katalogů jako
 * `spec_manifest_sha256`.
 *
 * @return array<string,array<string,mixed>>
 */
return [
    '2026' => [
        'directory' => 'dictionary-1.4.1.6',
        'package_key' => 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.12-rev20261217_manifest-v1',
        'manifest_sha256' => 'f5ca58736eb35747b1a8b30bb79e474363bece7b2b4269d16028d2a183c0e9df',
        'versions' => [
            'xsd' => '1.4.3.6',
            'dictionary' => '1.4.1.6',
            'control_catalog' => '1.4.2.12',
            'process' => '1.4.0.2',
            'instructions' => '1.4.14',
        ],
        'dictionary_sha256' => 'e794a56d3baa48dd876ad45a0deb5b1bb77c17a0cb44a3511e8ef4028be69743',
        'control_catalog_sha256' => '9f6f9533f00d754a684c7d8c19d73570a05b2a2c9cf4fa53c6842e5bdf09debd',
        'scenario_sha256' => 'cc282115d58a3744348b500a2dcc6eec4a5899b12753ec756f01fe261fd7ff37',
        'control_catalog_key' => 'jmhz-controls-1.4.2.12-rev20261217-source-v4',
        'control_catalog_version' => '1.4.2.12',
        'scenario_catalog_key' => 'jmhz-scenario-requirements-1.4.0.2-source-v1',
        'scenario_catalog_version' => '1.4.0.2',
        'scenario_workbook_version' => '1.4.0.2',
        'master_dimensions' => ['rows' => 443, 'column' => 'CY'],
        'master_axes' => [['T', 'BJ', 'reconciliation'], ['BK', 'CY', 'derived_binary']],
        'interaction_keys' => [
            'M01', 'M01,M02', 'M01,M02,M03', 'M12', 'IN01', 'IN02', 'IN03', 'IN04', 'IN05',
            'IN06', 'IN07', 'IN08', 'IN09', 'IN10', 'IN11', 'IN12', 'IN13', 'IN14', 'IN15',
            'IN16', 'IN19', 'IN20', 'IN21', 'IN22', 'IN23', 'IN24', 'IN25', 'IN28', 'IN29',
            'IN30', 'IN31', 'IN32', 'IN33', 'IN34', 'IN35', 'IN36', 'IN37',
        ],
        'interaction_matrix_sheets' => [
            'IN01', 'IN02', 'IN03', 'IN04', 'IN05', 'IN06', 'IN07', 'IN08', 'IN09', 'IN10',
            'IN11', 'IN12', 'IN13', 'IN15', 'IN16', 'IN19', 'IN20', 'IN21', 'IN22', 'IN23',
            'IN24', 'IN25', 'IN28', 'IN29', 'IN30', 'IN31', 'IN32', 'IN33', 'IN34', 'IN35',
            'IN36', 'IN37', 'M01', 'M01,M02', 'M01,M02,M03', 'M12',
        ],
        'scenario_expected_counts' => [
            'scenarios' => 8, 'interactions' => 37, 'interaction_attribute_refs' => 22,
            'unique_interaction_attributes' => 19, 'matrices' => 48, 'part_matrices' => 2,
            'scenario_matrices' => 8, 'foundation_matrices' => 2, 'interaction_matrices' => 36,
            'requirements' => 1181, 'required_requirements' => 595, 'optional_requirements' => 350,
            'conditional_requirements' => 236, 'add_effects' => 147, 'remove_effects' => 28,
            'master_attributes' => 442, 'reconciliation_axes' => 43,
            'reconciliation_nonempty_cells' => 250, 'derived_axes' => 41,
            'derived_one_cells' => 159, 'derived_zero_cells' => 17963,
            'derived_blank_cells' => 0, 'derived_zero_axes' => 15,
        ],
        'anomaly_layout' => [
            'shifted_interaction_columns' => true,
            'empty_interaction_matrix' => true,
            'generated_empty_column_header' => true,
            'whitespace_column' => 'CY',
            'materialized_rows' => [49, 50, 51],
            'trailing_digit_headers' => [
                ['CK', 'IN35(-)/IN04(+) 1 až 9 s příznakem 10502 = výkon trestu odnětí svobody2'],
                ['CM', 'IN35(-)/CORE DATA(+) 1 až 9 s příznakem 10502 = výkon trestu odnětí svobody2'],
            ],
        ],
    ],
    '2027' => [
        'directory' => 'dictionary-1.5.0.4',
        'package_key' => 'jmhz-xsd-1.5.0.4_dictionary-1.5.0.4_controls-source-1.5.0.5_manifest-v1',
        'manifest_sha256' => 'a14b6e05f548baf92c2e08bbd785f860340c7cb0c1a733c5da26b921fccd1d36',
        'versions' => [
            'xsd' => '1.5.0.4',
            'dictionary' => '1.5.0.4',
            'control_catalog' => '1.5.0.5',
            'process' => '1.5.0.4',
            'instructions' => '1.5.0.1',
        ],
        'dictionary_sha256' => 'ac278ac5c4c950d871beedb5d69ca52530e0b6363252a9070f0b226876ee456d',
        'control_catalog_sha256' => '6acb2b081dfb02c7ab74ea4be08b673b725bb32d0c6f83550a221472cab1a1f3',
        'scenario_sha256' => 'ec68ad8660073da8955d9b003d6d188e47515991c49851c5eebb9ec89a35c043',
        'control_catalog_key' => 'jmhz-controls-1.5.0.5-source-v4',
        'control_catalog_version' => '1.5.0.5',
        'scenario_catalog_key' => 'jmhz-scenario-requirements-1.5.0.4-source-v1',
        'scenario_catalog_version' => '1.5.0.4',
        'scenario_workbook_version' => '1.5.0.4',
        'scenario_workbook_version_cell' => 'A8',
        'master_dimensions' => ['rows' => 455, 'column' => 'DK'],
        'master_axes' => [
            ['T', 'BJ', 'reconciliation'],
            ['BK', 'DD', 'derived_binary'],
            ['DE', 'DK', 'reconciliation'],
        ],
        'interaction_keys' => [
            'M01', 'M01,M02', 'M01,M02,M03', 'M12', 'IN01', 'IN02', 'IN03', 'IN04', 'IN05',
            'IN06', 'IN07', 'IN08', 'IN09', 'IN10', 'IN11', 'IN12', 'IN13', 'IN14', 'IN15',
            'IN16', 'IN19', 'IN20', 'IN21', 'IN22', 'IN23', 'IN24', 'IN25', 'IN28', 'IN29',
            'IN30', 'IN31', 'IN32', 'IN33', 'IN34', 'IN35', 'IN36', 'IN37', 'IN38', 'IN39',
            'IN40', 'IN41', 'IN42', 'IN43',
        ],
        'interaction_matrix_sheets' => [
            'IN01', 'IN02', 'IN03', 'IN04', 'IN05', 'IN06', 'IN07', 'IN08', 'IN09', 'IN10',
            'IN11', 'IN12', 'IN13', 'IN15', 'IN16', 'IN19', 'IN20', 'IN21', 'IN22', 'IN23',
            'IN24', 'IN25', 'IN28', 'IN29', 'IN30', 'IN31', 'IN32', 'IN33', 'IN34', 'IN35',
            'IN36', 'IN37', 'IN38', 'IN39', 'IN40', 'IN41', 'IN42', 'IN43', 'M01', 'M01,M02',
            'M01,M02,M03', 'M12',
        ],
        'allow_blank_requirement' => true,
        'scenario_expected_counts' => [
            'scenarios' => 8, 'interactions' => 43, 'interaction_attribute_refs' => 27,
            'unique_interaction_attributes' => 24, 'matrices' => 54, 'part_matrices' => 2,
            'scenario_matrices' => 8, 'foundation_matrices' => 2, 'interaction_matrices' => 42,
            'requirements' => 1423, 'required_requirements' => 753, 'optional_requirements' => 409,
            'conditional_requirements' => 252, 'unspecified_requirements' => 9,
            'add_effects' => 157, 'remove_effects' => 11,
            'master_attributes' => 454, 'reconciliation_axes' => 50,
            'reconciliation_nonempty_cells' => 253, 'derived_axes' => 46,
            'derived_one_cells' => 143, 'derived_zero_cells' => 20741,
            'derived_blank_cells' => 0, 'derived_zero_axes' => 23,
        ],
        'anomaly_layout' => [
            'shifted_interaction_columns' => false,
            'empty_interaction_matrix' => false,
            'generated_empty_column_header' => false,
            'whitespace_column' => 'DD',
            'materialized_rows' => [52, 53, 54],
            'trailing_digit_headers' => [
                ['CN', 'IN35(-)/IN04(+) 1 až 9 s příznakem 10502 = výkon trestu odnětí svobody2'],
                ['CP', 'IN35(-)/CORE DATA(+) 1 až 9 s příznakem 10502 = výkon trestu odnětí svobody2'],
            ],
        ],
    ],
];
