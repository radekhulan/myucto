<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

/**
 * Kontrola 341 (obecná povinnost vyplnění položek) nad strojově převedenou
 * maticí datových scénářů a interakcí ČSSZ.
 *
 * Katalog kontrolu vede jen pro ePortál; povinnost položky tam řídí matice
 * scénáře (P/N/NSP), kterou interakce (INxx, Mxx) doplňují nebo odebírají.
 * Vyhodnocuje se jen to, co z XML jde rozhodnout:
 *
 * - nepodmíněně povinné položky scénáře (CORE DATA),
 * - položky povinné jen při aktivní interakci, jejíž spouštěč je atribut nebo
 *   měsíc hlášení,
 * - dvojice „nepovinný, pokud je vyplněn X" (aspoň jedna z nich),
 * - položky, které aktivní interakce odebírá (musí chybět).
 *
 * Interakce řízené jen zaškrtávátkem na ePortálu (`virtual_raw`, `compound_raw`)
 * a spouštěče, které text nepopisuje jednoduchou podmínkou, se nevyhodnocují.
 * Položka, kterou taková interakce může přidat nebo odebrat, se proto
 * nevynucuje ani nezakazuje.
 */
final class JmhzMatrixRequirementCheck
{
    private const PINS = [
        '2026' => [
            'directory' => 'dictionary-1.4.1.6',
            'manifest_sha256' => JmhzScenarioRequirementSourceCatalog::MANIFEST_SHA256,
        ],
        '2027' => [
            'directory' => 'dictionary-1.5.0.4',
            'manifest_sha256' => '9df1282056e3634881c8f38e484c39c82f84a4ecb8d7b811ca219d47c953d65f',
        ],
    ];

    private const MONTHS = [
        'leden' => 1, 'únor' => 2, 'březen' => 3, 'duben' => 4, 'květen' => 5, 'červen' => 6,
        'červenec' => 7, 'srpen' => 8, 'září' => 9, 'říjen' => 10, 'listopad' => 11, 'prosinec' => 12,
    ];

    private const NAMES_IN_MESSAGE = 6;

    /** @var array<string, self> */
    private static array $loaded = [];

    /**
     * @param array<string, string> $scenarioByBody tělo formuláře => klíč scénáře
     * @param array<string, array<string, array<string, mixed>>> $scenarioRows scénář => atribut => řádek matice
     * @param array<string, array<string, mixed>> $interactions klíč interakce => definice
     * @param array<string, list<array<string, mixed>>> $interactionRows klíč interakce => řádky její matice
     */
    private function __construct(
        private readonly array $scenarioByBody,
        private readonly array $scenarioRows,
        private readonly array $interactions,
        private readonly array $interactionRows,
    ) {}

    public static function forVersion(JmhzSpecVersion $version, ?string $resourceRoot = null): self
    {
        $cacheKey = $version->value . "\0" . ($resourceRoot ?? '');
        if (isset(self::$loaded[$cacheKey])) {
            return self::$loaded[$cacheKey];
        }
        $pin = self::PINS[$version->value] ?? throw new \UnexpectedValueException(
            "Matice datových scénářů JMHZ pro ročník {$version->value} není předepsaná.",
        );
        $root = $resourceRoot ?? dirname(__DIR__, 5) . '/resources/payroll/jmhz';
        $path = $root . DIRECTORY_SEPARATOR . $pin['directory'] . DIRECTORY_SEPARATOR . 'scenario-requirement-manifest.json';
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new \UnexpectedValueException('Matici datových scénářů JMHZ nelze načíst.');
        }
        $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !hash_equals($pin['manifest_sha256'], (string) ($manifest['manifest_sha256'] ?? ''))) {
            throw new \UnexpectedValueException('Matice datových scénářů JMHZ nemá předepsaný hash soupisu.');
        }
        $payload = $manifest['payload'] ?? [];

        $matrices = [];
        foreach ($payload['matrices'] ?? [] as $matrix) {
            $matrices[(string) $matrix['matrix_key']] = $matrix;
        }
        $scenarioByBody = [];
        $scenarioRows = [];
        foreach ($payload['scenarios'] ?? [] as $scenario) {
            $key = (string) $scenario['scenario_key'];
            if (preg_match('/^form(\w+)\.xsd$/D', (string) $scenario['xsd_entrypoint'], $entry) !== 1) {
                continue;
            }
            $scenarioByBody[lcfirst($entry[1])] = $key;
            foreach ($matrices[(string) $scenario['matrix_key']]['requirements'] ?? [] as $row) {
                $scenarioRows[$key][(string) $row['attribute_id']] = $row;
            }
        }
        $interactions = [];
        $interactionRows = [];
        foreach ($payload['interactions'] ?? [] as $interaction) {
            $key = (string) $interaction['interaction_key'];
            $interactions[$key] = $interaction;
            $interactionRows[$key] = array_values($matrices[(string) $interaction['matrix_key']]['requirements'] ?? []);
        }

        return self::$loaded[$cacheKey] = new self($scenarioByBody, $scenarioRows, $interactions, $interactionRows);
    }

    /** @return list<JmhzControlVerdict> */
    public function evaluate(JmhzAttributeProjection $projection): array
    {
        $verdicts = [];
        $evaluated = 0;
        foreach ($projection->forms() as $form) {
            $bodies = $form->bodies();
            $scenario = count($bodies) === 1 ? ($this->scenarioByBody[$bodies[0]] ?? null) : null;
            if ($scenario === null) {
                continue;
            }
            ++$evaluated;
            $message = $this->formMessage($scenario, $form, $projection);
            if ($message !== null) {
                $verdicts[] = JmhzControlVerdict::failed(JmhzAttributeProjection::PART_FORM, $form->ordinal, $message);
            }
        }
        if ($evaluated === 0) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Podání neobsahuje součást se známým datovým scénářem.',
            )];
        }

        return $verdicts === [] ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)] : $verdicts;
    }

    private function formMessage(string $scenario, JmhzAttributeScope $form, JmhzAttributeProjection $projection): ?string
    {
        $rows = $this->scenarioRows[$scenario] ?? [];
        if ($form->boolean('10495') === false) {
            $rows = array_filter(
                $rows,
                static fn (array $row): bool => !str_starts_with((string) ($row['xsd_mapping_raw'] ?? ''), 'souhrnDataZec.'),
            );
        }
        $states = [];
        foreach ($this->interactions as $key => $interaction) {
            $states[$key] = $this->interactionState($interaction, $form, $projection);
        }

        $forbidden = [];
        $requiredByInteraction = [];
        $undecided = [];
        foreach ($this->interactionRows as $key => $interactionRows) {
            foreach ($interactionRows as $row) {
                $attributeId = (string) $row['attribute_id'];
                if (!isset($rows[$attributeId])) {
                    continue;
                }
                $effect = $row['effect_kind'] ?? 'none';
                if ($effect !== 'add' && $effect !== 'remove') {
                    continue;
                }
                if ($states[$key] === null) {
                    $undecided[$attributeId] = true;
                } elseif ($states[$key] && $effect === 'remove') {
                    $forbidden[$attributeId] = $key;
                } elseif ($states[$key] && ($row['requirement_kind'] ?? null) === 'required') {
                    $requiredByInteraction[$attributeId] = $key;
                }
            }
        }

        $missing = [];
        $alternatives = [];
        foreach ($rows as $attributeId => $row) {
            $attributeId = (string) $attributeId;
            if (isset($forbidden[$attributeId]) || isset($undecided[$attributeId])) {
                continue;
            }
            $translation = (string) ($row['translation_raw'] ?? '');
            $active = $translation === 'CORE DATA' || ($states[$translation] ?? null) === true;
            $kind = $row['requirement_kind'] ?? null;
            if ($kind === 'required' && ($active || isset($requiredByInteraction[$attributeId]))) {
                if ($this->scopeOf($attributeId, $form, $projection) === null) {
                    $missing[$attributeId] = self::label($row);
                }
            } elseif ($kind === 'conditional' && $active) {
                $others = self::alternativesFromNote((string) ($row['condition_note_raw'] ?? ''));
                if ($others === null || $this->scopeOf($attributeId, $form, $projection) !== null) {
                    continue;
                }
                $filled = array_filter($others, fn (string $id): bool => $this->scopeOf($id, $form, $projection) !== null);
                if ($filled === []) {
                    $alternatives[$attributeId] = self::label($row) . ' (nebo ' . implode(', ', $others) . ')';
                }
            }
        }
        foreach ($requiredByInteraction as $attributeId => $key) {
            $attributeId = (string) $attributeId;
            if (!isset($forbidden[$attributeId]) && !isset($undecided[$attributeId]) && $this->scopeOf($attributeId, $form, $projection) === null) {
                $missing[$attributeId] ??= self::label($rows[$attributeId]) . " ({$key})";
            }
        }
        $present = [];
        foreach ($forbidden as $attributeId => $key) {
            if ($form->has((string) $attributeId)) {
                $present[$attributeId] = self::label($rows[$attributeId]) . " ({$key})";
            }
        }

        $parts = [];
        if ($missing !== []) {
            $parts[] = 'chybí povinné položky ' . self::listed($missing);
        }
        if ($alternatives !== []) {
            $parts[] = 'chybí aspoň jedna z dvojice ' . self::listed($alternatives);
        }
        if ($present !== []) {
            $parts[] = 'vyplněny položky, které interakce odebírá: ' . self::listed($present);
        }

        return $parts === [] ? null : 'Matice datového scénáře ' . $scenario . ': ' . implode('; ', $parts) . '.';
    }

    /**
     * Stav interakce: `true` aktivní, `false` neaktivní, `null` z XML
     * nerozhodnutelná (zaškrtávátko ePortálu nebo složená podmínka).
     *
     * @param array<string, mixed> $interaction
     */
    private function interactionState(array $interaction, JmhzAttributeScope $form, JmhzAttributeProjection $projection): ?bool
    {
        $condition = trim((string) ($interaction['condition_raw'] ?? ''));
        switch ($interaction['trigger_kind'] ?? null) {
            case 'month_raw':
                if (preg_match_all('/\b(' . implode('|', array_keys(self::MONTHS)) . ')\b/u', $condition, $names) < 1) {
                    return null;
                }
                $month = $projection->submission()->integer('10010');
                if ($month === null) {
                    return null;
                }
                foreach ($names[1] as $name) {
                    if (self::MONTHS[$name] === $month) {
                        return true;
                    }
                }

                return false;
            case 'attribute_raw':
                if (preg_match('/^(\d{5})\b(.*)$/u', $condition, $match) !== 1
                    || preg_match('/a zároveň|\b\d{5}\b/u', $match[2]) === 1
                ) {
                    return null;
                }
                $scope = $this->scopeOf($match[1], $form, $projection);
                $tail = trim($match[2]);
                if (preg_match('/je vyplněn$/u', $tail) === 1) {
                    return $scope !== null;
                }
                if (preg_match('/(=|>)\s*(\S+)$/u', $tail, $comparison) !== 1) {
                    return null;
                }
                if ($scope === null) {
                    return false;
                }
                [$operator, $expected] = [$comparison[1], $comparison[2]];
                if ($expected === 'ANO' || $expected === 'NE') {
                    return $operator === '=' && $scope->boolean($match[1]) === ($expected === 'ANO');
                }
                if ($expected === '0') {
                    $value = $scope->scaled($match[1]);
                    if ($value === null) {
                        return null;
                    }

                    return $operator === '=' ? $value[0] === 0 : $value[0] > 0;
                }

                return $operator === '=' ? $scope->value($match[1]) === $expected : null;
            default:
                return null;
        }
    }

    private function scopeOf(string $attributeId, JmhzAttributeScope $form, JmhzAttributeProjection $projection): ?JmhzAttributeScope
    {
        foreach ([$form, $projection->submission(), $projection->summary(), $projection->pvpoj()] as $scope) {
            if ($scope->has($attributeId)) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * Druhé položky z poznámky „nepovinný, pokud je vyplněn X [nebo Y]"
     * a „… alespoň jeden z atributů X, Y". Jiné poznámky se nevyhodnocují.
     *
     * @return list<string>|null
     */
    private static function alternativesFromNote(string $note): ?array
    {
        $note = trim($note);
        if (preg_match('/^nepovinný, pokud je vyplněn (?:alespoň jeden z atributů )?(\d{5}(?:(?:, | nebo )\d{5})*)$/u', $note, $match) !== 1) {
            return null;
        }
        preg_match_all('/\d{5}/', $match[1], $ids);

        return $ids[0];
    }

    /** @param array<string, mixed> $row */
    private static function label(array $row): string
    {
        return $row['attribute_id'] . ' ' . trim((string) ($row['name_raw'] ?? ''));
    }

    /** @param array<string, string> $labels */
    private static function listed(array $labels): string
    {
        $shown = array_slice(array_values($labels), 0, self::NAMES_IN_MESSAGE);
        $rest = count($labels) - count($shown);

        return implode(', ', $shown) . ($rest > 0 ? " a dalších {$rest}" : '');
    }
}
