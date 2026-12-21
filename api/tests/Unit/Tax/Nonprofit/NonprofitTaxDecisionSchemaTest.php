<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionFields;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionSchema;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Schéma polí rozhodnutí (NonprofitTaxDecisionSchema) proti pravidlům výpočtu (J6AuthoritativeCalculator::classifyDecision
 * a doložení `evidence` jako classifySource) pro každé postavení, druh řádku a titul. Prochází všechny kombinace
 * hodnot výběrových polí (boolean, enum, konečný režim a způsob), které schéma připouští, a ověřuje:
 * - každá kombinace, kterou schéma nabízí (`requires`, `values`, `values_by`, `zero_when`), projde pravidly,
 * - každá hodnota každého výběrového pole má aspoň jedno vyplnění povinných polí, které pravidla přijmou,
 * - vynechání kteréhokoli povinného pole z přijatého rozhodnutí skončí `nonprofit_tax_facts_incomplete`, nepovinného projde,
 * - pole mimo schéma pravidla odmítnou, nebo nezmění výsledek,
 * - hodnota mimo `values` (boolean, částka, konečný režim a způsob) skončí odmítnutím.
 * - každá dvojice konečného režimu a způsobu, kterou schéma nabízí (`values_by`), jde vyplnit tak, aby prošla, a hodnotu
 *   mimo `values_by` ke zvolené hodnotě řídicího pole pravidla odmítnou; dvojice polí mimo schéma výsledek nezmění,
 * - prázdný řetězec nebo null u neuvedeného pole nejvyšší úrovně (tvar formuláře editoru) je totéž jako pole neuvedené,
 * - pole s alternativami `when` (výsledek testu roku přijetí `facts.receipt.regime`) je povinné jen v alternativě
 *   s `required: true` a mimo všechny alternativy pravidla odmítnou, nebo nezmění výsledek,
 * - kohorta je povinná právě tehdy, když druh činnosti má doložené kohorty, a jen tam, kde ji výpočet čte,
 * - nenulová uznatelná část projde právě tehdy, když ji `zero_when` ani nula daná řádkem nezakazuje.
 * Řádek se počítá jako ve výpočtu (J6AuthoritativeCalculator::classifyRow, včetně skupiny činnosti).
 */
final class NonprofitTaxDecisionSchemaTest extends TestCase
{
    private const EVIDENCE = 'Syntetický doklad';
    private const AMOUNT = 10000;
    private const REGIMES = ['subject', 'exempt', 'out_of_scope', 'pending'];
    private const METHODS = ['return', 'final_withholding', 'none', 'unbooked_addition', 'deferred', 'already_taxed', 'annual_activity_test'];

    /** @return iterable<string, array{string, bool, string}> */
    public static function postures(): iterable
    {
        foreach (NonprofitTaxRules::PROFILES as $profile) yield 'pravidla ' . $profile => [$profile, false, $profile];
        foreach ([...NonprofitTaxRules::PROFILES, 'documented'] as $asserted) yield 'ruční ' . $asserted => ['documented', true, $asserted];
    }

    #[DataProvider('postures')]
    public function testSchemaMatchesTheRules(string $profile, bool $manual, string $asserted): void
    {
        $schema = NonprofitTaxDecisionSchema::forPosture($profile, $manual, $asserted);
        $base = ['id' => 'line:1', 'line_id' => 1, 'amount_cents' => self::AMOUNT, 'activity_kind_id' => '5'];
        // Větev schématu pro řádek určí táž funkce jako validace (NonprofitTaxRules::decisionBranch, decision_kinds v odpovědích).
        $sources = [$base + ['kind' => 'revenue'], $base + ['kind' => 'expense'], $base + ['kind' => 'receipt'], $base + ['kind' => 'fund_decrease'],
            $base + ['kind' => 'revenue', 'fund_release' => ['mode' => 'manual']],
            $base + ['kind' => 'revenue', 'fund_release' => ['mode' => 'capital', 'receipt_line_id' => 7]],
            // Storno zúčtování z dřívějšího roku: výsledek testu roku zúčtování (`receipt.regime`) povinný u daru na majetek.
            $base + ['kind' => 'revenue', 'amount_cents' => -self::AMOUNT, 'fund_release' => ['mode' => 'capital', 'receipt_line_id' => 7, 'prior_period_reversal' => true]]];
        foreach (array_keys(NonprofitTaxRules::SVJ_OWNER_TITLES) as $legal) {
            $sources[] = $base + ['kind' => 'revenue', 'svj_owner_facts' => ['kind' => 'revenue', 'legal_basis' => $legal]];
        }
        // Náklad s nulovou uznatelnou částí danou řádkem: neuznatelný zdrojový náklad a náklad SVJ s nativním podkladem.
        $sources[] = $base + ['kind' => 'expense', 'mandatory_non_deductible' => true];
        $svjCost = $base + ['kind' => 'expense', 'svj_owner_facts' => ['kind' => 'expense', 'legal_basis' => 'zdp_18_2f_2']];
        if ($asserted === 'svj') $sources[] = $svjCost;
        else self::assertNull(self::classify($svjCost, ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => self::EVIDENCE,
            'deductible_cents' => 0, 'final_regime' => 'out_of_scope', 'facts' => []], $profile, $manual, $asserted), 'Náklad SVJ mimo SVJ pravidla odmítnou.');
        $cases = [];
        foreach ($sources as $source) {
            $branch = NonprofitTaxRules::decisionBranch($source);
            $kind = $branch['decision_kind'];
            if ($kind === 'svj_owner') {
                $title = $branch['decision_title_fixed'];
                $fields = (array) $schema['svj_owner']['title_fields'];
                // Mimo SVJ schéma platbu SVJ nenabízí a pravidla ji odmítnou.
                if (!isset($fields[$title])) {
                    self::assertNull(self::classify($source, ['title' => $title, 'evidence' => self::EVIDENCE, 'legal_basis' => self::EVIDENCE,
                        'final_regime' => 'out_of_scope', 'final_method' => 'none', 'facts' => []], $profile, $manual, $asserted));
                    continue;
                }
                $cases[] = [$kind, $title, $fields[$title], $source];
                continue;
            }
            foreach ($schema[$kind]['title_fields'] as $title => $fields) {
                // Nula daná řádkem (decision_kinds[*].deductible_fixed_zero): uznatelná část jen 0.
                if ($branch['deductible_fixed_zero'] ?? false) $fields['top']['deductible_cents']['values'] = [0];
                $cases[] = [$kind, $title, $fields, $source];
            }
        }
        self::assertNotEmpty($cases);
        foreach ($cases as [$kind, $title, $fields, $source]) {
            $this->checkTitle("{$profile}/{$asserted}/{$kind}/{$title}" . (isset($source['fund_release']) ? '/' . $source['fund_release']['mode']
                . (($source['fund_release']['prior_period_reversal'] ?? false) ? '/storno' : '') : ''),
                $source, $title, $fields, $profile, $manual, $asserted);
        }
    }

    public function testSchemaUsesOnlyKnownDecisionFields(): void
    {
        foreach (self::postures() as [$profile, $manual, $asserted]) {
            foreach (NonprofitTaxDecisionSchema::forPosture($profile, $manual, $asserted) as $kind) {
                foreach ($kind['title_fields'] as $fields) {
                    // Vnořené pole (`receipt.regime`) patří pod fakt `receipt`.
                    foreach ($fields['facts'] as $fact) self::assertArrayHasKey(explode('.', $fact['key'])[0], NonprofitTaxDecisionFields::FACTS);
                    foreach (array_keys($fields['top']) as $key) self::assertArrayHasKey($key, NonprofitTaxDecisionFields::TOP);
                }
            }
        }
    }

    private function checkTitle(string $label, array $source, string $title, array $fields, string $profile, bool $manual, string $asserted): void
    {
        // Pole schématu: fakta pod `facts.`, pole nejvyšší úrovně pod `top.` (jen přípustná).
        $schemaFields = [];
        foreach ($fields['facts'] as $fact) $schemaFields['facts.' . $fact['key']] = $fact;
        foreach ($fields['top'] as $key => $top) if ($top['allowed'] && $key !== 'cohort') $schemaFields['top.' . $key] = ['key' => $key] + $top;
        $cohort = $fields['top']['cohort'];
        // Výběrová pole: boolean, enum a uznatelná část nákladu (nula, nebo celá částka).
        $choices = array_filter($schemaFields, static fn (array $field): bool => in_array($field['type'], ['boolean', 'enum'], true)
            || $field['key'] === 'deductible_cents');
        $accepted = [];
        $seen = [];
        foreach (self::combinations($choices) as $choice) {
            $decision = $this->fill($title, $schemaFields, $choice, $source);
            if ($decision === null) continue;
            $result = self::classify($source, $decision, $profile, $manual, $asserted);
            // Každou kombinaci, kterou schéma nabízí (requires, values, values_by, zero_when), pravidla přijmou.
            if (self::admissible($schemaFields, $decision)) {
                self::assertNotNull($result, "{$label}: kombinaci " . json_encode($decision) . ' schéma nabízí, pravidla ji nepřijmou.');
            }
            if ($result === null) continue;
            $accepted[] = [$decision, $result];
            foreach ($choice as $path => $value) $seen[$path][json_encode($value)] = true;
        }
        self::assertNotEmpty($accepted, "{$label}: žádné vyplnění podle schématu pravidla nepřijmou.");
        // Každou dvojici režimu a způsobu, kterou schéma nabízí (způsoby podle `values_by`, bez něj všechny), jde vyplnit.
        if (isset($schemaFields['top.final_regime']['values'], $schemaFields['top.final_method']['values'])) {
            $pairs = [];
            foreach ($accepted as [$decision]) if (isset($decision['final_regime'], $decision['final_method'])) $pairs[$decision['final_regime'] . '/' . $decision['final_method']] = true;
            foreach ($schemaFields['top.final_regime']['values'] as $regime) {
                foreach ($schemaFields['top.final_method']['values_by']['final_regime'][$regime] ?? $schemaFields['top.final_method']['values'] as $method) {
                    self::assertArrayHasKey($regime . '/' . $method, $pairs, "{$label}: dvojici {$regime}/{$method} schéma nabízí, pravidla ji nepřijmou.");
                }
            }
        }
        foreach ($choices as $path => $field) {
            foreach (self::domain($field) as $value) {
                if ($value === null) continue;
                self::assertArrayHasKey(json_encode($value), $seen[$path] ?? [], "{$label}: hodnotu {$path} = " . json_encode($value) . ' nejde podle schématu vyplnit tak, aby prošla.');
            }
        }
        foreach ($accepted as [$decision, $result]) {
            foreach ($schemaFields as $path => $field) {
                if (!self::required($field, $decision, $source) || !self::has($decision, $path)) continue;
                $without = self::without($decision, $path);
                $error = self::error($source, $without, $profile, $manual, $asserted);
                self::assertSame('nonprofit_tax_facts_incomplete', $error, "{$label}: vynechání povinného {$path} pravidla nezastaví (" . json_encode($decision) . ').');
            }
            // Nepovinné pole jde vynechat (jinak by schéma tajilo povinnost); pole, která tím schéma přestane nabízet
            // (`requires` na vynechané pole), editor neposílá; textová a částková pole, která tím naopak začne vyžadovat, vyplní.
            foreach ($schemaFields as $path => $field) {
                if (self::required($field, $decision, $source) || !self::has($decision, $path)) continue;
                self::assertNull(self::error($source, self::complete(self::prune(self::without($decision, $path), $schemaFields, $source), $schemaFields, $source), $profile, $manual, $asserted),
                    "{$label}: nepovinné {$path} pravidla vyžadují (" . json_encode($decision) . ').');
            }
            foreach ([...array_keys(NonprofitTaxDecisionFields::FACTS)] as $key) {
                if (isset($schemaFields['facts.' . $key])) continue;
                foreach (self::probes($key) as $probe) {
                    $extra = $decision;
                    $extra['facts'][$key] = $probe;
                    $other = self::classify($source, $extra, $profile, $manual, $asserted);
                    self::assertTrue($other === null || $other === $result, "{$label}: pole facts.{$key} mimo schéma mění výsledek.");
                }
            }
            // Výsledek testu roku přijetí tam, kde ho schéma nenabízí (`when` nesplněné nebo jiný řádek): pravidla ho odmítnou,
            // nebo nezmění výsledek.
            $regimeField = $schemaFields['facts.receipt.regime'] ?? null;
            if (self::has($decision, 'facts.receipt') && ($regimeField === null || !self::active($regimeField, $decision, $source))) {
                foreach (NonprofitTaxRules::RECEIPT_TEST_REGIMES as $probe) {
                    $other = self::classify($source, self::with($decision, 'facts.receipt.regime', $probe), $profile, $manual, $asserted);
                    self::assertTrue($other === null || $other === $result, "{$label}: facts.receipt.regime mimo schéma mění výsledek.");
                }
            }
            foreach (['legal_basis', 'deductible_cents', 'final_regime', 'final_method'] as $key) {
                if (isset($schemaFields['top.' . $key])) continue;
                foreach (self::topProbes($key) as $probe) {
                    $other = self::classify($source, [$key => $probe] + $decision, $profile, $manual, $asserted);
                    self::assertTrue($other === null || $other === $result, "{$label}: pole {$key} mimo schéma mění výsledek.");
                }
            }
            // Dvojice konečného režimu a způsobu, z nichž schéma u tohoto rozhodnutí nenabízí ani jedno: pravidla ji odmítnou,
            // nebo nezmění výsledek (jednotlivě uvedené pole by kombinaci nezachytilo).
            $offered = static fn (string $key): bool => isset($schemaFields['top.' . $key]) && self::active($schemaFields['top.' . $key], $decision, $source);
            if (!$offered('final_regime') && !$offered('final_method')) {
                foreach (self::topProbes('final_regime') as $regime) {
                    foreach (self::topProbes('final_method') as $method) {
                        $other = self::classify($source, ['final_regime' => $regime, 'final_method' => $method] + $decision, $profile, $manual, $asserted);
                        self::assertTrue($other === null || $other === $result, "{$label}: dvojice {$regime}/{$method} mimo schéma mění výsledek.");
                    }
                }
            }
            // Hodnotu pole mimo `values_by` ke zvolené hodnotě řídicího pole (způsob k režimu, režim daru k volbě osvobození)
            // pravidla odmítnou.
            foreach ($schemaFields as $path => $field) {
                if (!isset($field['values_by']) || !self::has($decision, $path)) continue;
                foreach ($field['values_by'] as $control => $byValue) {
                    $controlValue = self::value($decision, $control);
                    if ($controlValue === null) continue;
                    foreach (self::outside(['values' => $byValue[self::valueKey($controlValue)] ?? []] + $field) as $value) {
                        self::assertNull(self::classify($source, self::with($decision, $path, $value), $profile, $manual, $asserted),
                            "{$label}: {$path} = {$value} k {$control} = " . json_encode($controlValue) . ' mimo values_by pravidla přijmou.');
                    }
                }
            }
            // Prázdné pole nejvyšší úrovně (editor posílá '' u polí, která nevyplnil) je totéž jako neuvedené.
            foreach (array_keys(NonprofitTaxDecisionFields::TOP) as $key) {
                if (array_key_exists($key, $decision)) continue;
                foreach (['', null] as $blank) {
                    self::assertSame($result, self::classify($source, [$key => $blank] + $decision, $profile, $manual, $asserted),
                        "{$label}: prázdné {$key} = " . json_encode($blank) . ' pravidla neberou jako neuvedené.');
                }
            }
            foreach ($schemaFields as $path => $field) {
                if (!isset($field['values']) || $field['type'] === 'enum' && !str_starts_with($path, 'top.') && $path !== 'facts.receipt.regime'
                    || !self::has($decision, $path)) continue;
                foreach (self::outside($field) as $value) {
                    self::assertNull(self::classify($source, self::with($decision, $path, $value), $profile, $manual, $asserted),
                        "{$label}: hodnotu {$path} = " . json_encode($value) . ' mimo schéma pravidla přijmou.');
                }
            }
            // Kohorta: povinná právě tehdy, když druh činnosti má doložené kohorty (jen kde ji výpočet čte), jinak zakázaná.
            $reads = $cohort['allowed'] && self::active($cohort, $decision, $source);
            $withCohort = ['cohort' => 'member'] + $decision;
            if ($reads) {
                self::assertSame('nonprofit_tax_facts_incomplete', self::error($source, $decision, $profile, $manual, $asserted, true), "{$label}: bez kohorty u činnosti s kohortami projde.");
                self::assertNull(self::error($source, $withCohort, $profile, $manual, $asserted, true), "{$label}: s doloženou kohortou neprojde.");
                self::assertNotNull(self::error($source, $withCohort, $profile, $manual, $asserted), "{$label}: kohorta u činnosti bez kohort projde.");
            } else {
                self::assertNull(self::error($source, $decision, $profile, $manual, $asserted, true), "{$label}: kohortu výpočet čte, schéma ji nenabízí.");
            }
            // Nulová uznatelná část podle konečného režimu (zero_when).
            $deductible = $fields['top']['deductible_cents'];
            if ($deductible['allowed'] && !isset($deductible['values'])) {
                $zero = false;
                foreach ($deductible['zero_when'] ?? [] as $key => $values) $zero = $zero || in_array($decision[$key] ?? null, $values, true);
                $error = self::error($source, ['deductible_cents' => self::AMOUNT] + $decision, $profile, $manual, $asserted);
                if ($zero) self::assertNotNull($error, "{$label}: nenulová uznatelná část projde, ač ji zero_when zakazuje.");
                else self::assertNull($error, "{$label}: nenulovou uznatelnou část pravidla odmítnou, schéma ji nezakazuje.");
            }
        }
    }

    /** Rozhodnutí: zvolené hodnoty výběrových polí a hodnota každého jiného aktivního pole. Null = nekonzistentní kombinace. */
    private function fill(string $title, array $fields, array $choice, array $source): ?array
    {
        $decision = ['title' => $title, 'facts' => []];
        foreach ($choice as $path => $value) if ($value !== null) $decision = self::with($decision, $path, $value);
        foreach ($fields as $path => $field) {
            $active = self::active($field, $decision, $source);
            if (array_key_exists($path, $choice)) {
                if ($choice[$path] !== null && !$active) return null;
                if ($choice[$path] === null && self::required($field, $decision, $source)) return null;
                continue;
            }
            if (!$active) continue;
            $decision = self::with($decision, $path, match ($field['type']) {
                'text' => self::EVIDENCE,
                'cents' => self::cents($field),
                // Odkaz na přijetí doplní vnořený výsledek testu, zvolený dřív (`facts.receipt.regime`).
                'receipt' => ['line_id' => 7] + (self::dig($decision['facts'], 'receipt') ?? []),
            });
        }
        return $decision;
    }

    private static function cents(array $field): int
    {
        return $field['values'][0] ?? (in_array($field['key'], ['withholding_cents', 'deductible_cents'], true) ? 0 : self::AMOUNT);
    }

    /** Rozhodnutí s doplněnými povinnými textovými a částkovými poli, která schéma při jeho hodnotách nabízí. */
    private static function complete(array $decision, array $fields, array $source): array
    {
        foreach ($fields as $path => $field) {
            if (!in_array($field['type'], ['text', 'cents'], true) || self::has($decision, $path) || !self::required($field, $decision, $source)) continue;
            $decision = self::with($decision, $path, $field['type'] === 'text' ? self::EVIDENCE : self::cents($field));
        }
        return $decision;
    }

    /** Rozhodnutí respektuje `values_by` (řídicí pole vyplněné a hodnota v jeho seznamu) a `zero_when` všech polí. */
    private static function admissible(array $fields, array $decision): bool
    {
        foreach ($fields as $path => $field) {
            if (!self::has($decision, $path)) continue;
            $value = self::value($decision, $field['key']);
            foreach ($field['values_by'] ?? [] as $control => $byValue) {
                $controlValue = self::value($decision, $control);
                if ($controlValue === null || !in_array($value, $byValue[self::valueKey($controlValue)] ?? [], true)) return false;
            }
            foreach ($field['zero_when'] ?? [] as $control => $values) {
                if ($value !== 0 && in_array(self::value($decision, $control), $values, true)) return false;
            }
        }
        return true;
    }

    /** Hodnota faktu, nebo pole nejvyšší úrovně (stejné jmenné prostory jako `requires`). */
    private static function value(array $decision, string $key): mixed
    {
        return array_key_exists($key, $decision['facts']) ? $decision['facts'][$key] : ($decision[$key] ?? null);
    }

    /** Klíč mapy `values_by`: hodnota řídicího pole jako v JSON (boolean `true`/`false`). */
    private static function valueKey(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /** Pole schéma nabízí: splněné `requires`, u pole s `when` aspoň jedna alternativa. */
    private static function active(array $field, array $decision, array $source): bool
    {
        if (isset($field['when'])) return self::alternative($field, $decision, $source) !== null;
        return self::met($field['requires'] ?? [], $decision, $source);
    }

    /** Pole je povinné: nabízené a `required`, u pole s `when` podle splněné alternativy. */
    private static function required(array $field, array $decision, array $source): bool
    {
        if (isset($field['when'])) return self::alternative($field, $decision, $source)['required'] ?? false;
        return $field['required'] && self::active($field, $decision, $source);
    }

    /** První splněná alternativa `when` (alternativy se vzájemně vylučují). */
    private static function alternative(array $field, array $decision, array $source): ?array
    {
        foreach ($field['when'] as $alternative) if (self::met($alternative['requires'], $decision, $source)) return $alternative;
        return null;
    }

    private static function met(array $requires, array $decision, array $source): bool
    {
        foreach ($requires as $key => $value) {
            $actual = str_starts_with($key, 'source.') ? self::dig($source, substr($key, 7))
                : (array_key_exists($key, $decision['facts']) ? $decision['facts'][$key] : ($decision[$key] ?? null));
            if ($actual !== $value) return false;
        }
        return true;
    }

    /** Rozhodnutí bez polí, která schéma při ostatních hodnotách nenabízí (`requires` nesplněné), až do ustálení. */
    private static function prune(array $decision, array $fields, array $source): array
    {
        do {
            $changed = false;
            foreach ($fields as $path => $field) {
                if (self::has($decision, $path) && !self::active($field, $decision, $source)) {
                    $decision = self::without($decision, $path);
                    $changed = true;
                }
            }
        } while ($changed);
        return $decision;
    }

    private static function dig(array $value, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) return null;
            $value = $value[$key];
        }
        return $value;
    }

    /** @return iterable<array<string,mixed>> */
    private static function combinations(array $choices): iterable
    {
        $paths = array_keys($choices);
        $walk = static function (int $i, array $chosen) use (&$walk, $paths, $choices): iterable {
            if ($i === count($paths)) { yield $chosen; return; }
            foreach (self::domain($choices[$paths[$i]]) as $value) yield from $walk($i + 1, $chosen + [$paths[$i] => $value]);
        };
        yield from $walk(0, []);
    }

    private static function domain(array $field): array
    {
        return [...($field['values'] ?? match ($field['type']) { 'boolean' => [true, false], 'cents' => [0, self::AMOUNT], default => [] }), null];
    }

    private static function outside(array $field): array
    {
        $universe = match ($field['type']) {
            'boolean' => [true, false],
            'cents' => [0, self::AMOUNT],
            'enum' => $field['key'] === 'final_method' ? self::METHODS : self::REGIMES,
            default => [],
        };
        return array_values(array_filter($universe, static fn (mixed $value): bool => !in_array($value, $field['values'], true)));
    }

    private static function probes(string $key): array
    {
        return match ($key) {
            'receipt' => [['line_id' => 7]],
            'gross_interest_cents' => [self::AMOUNT],
            'withholding_cents' => [0],
            'income_treatment' => ['nonbusiness_activity', 'separate_taxable_income'],
            'election_evidence', 'income_attribution_evidence' => [self::EVIDENCE],
            default => [true, false],
        };
    }

    private static function topProbes(string $key): array
    {
        return match ($key) {
            'legal_basis' => [self::EVIDENCE],
            'deductible_cents' => [0, self::AMOUNT],
            'final_regime' => self::REGIMES,
            'final_method' => self::METHODS,
        };
    }

    /** Cesty `facts.<fakt>`, `facts.<fakt>.<vnořené pole>` (`facts.receipt.regime`) a `top.<pole>`. */
    private static function has(array $decision, string $path): bool
    {
        [$where, $key] = explode('.', $path, 2);
        if ($where !== 'facts') return array_key_exists($key, $decision);
        [$fact, $nested] = explode('.', $key, 2) + [1 => null];
        if ($nested === null) return array_key_exists($fact, $decision['facts']);
        return is_array($decision['facts'][$fact] ?? null) && array_key_exists($nested, $decision['facts'][$fact]);
    }

    private static function with(array $decision, string $path, mixed $value): array
    {
        [$where, $key] = explode('.', $path, 2);
        if ($where !== 'facts') {
            $decision[$key] = $value;
            return $decision;
        }
        [$fact, $nested] = explode('.', $key, 2) + [1 => null];
        if ($nested === null) $decision['facts'][$fact] = $value;
        else $decision['facts'][$fact] = [$nested => $value] + (is_array($decision['facts'][$fact] ?? null) ? $decision['facts'][$fact] : []);
        return $decision;
    }

    private static function without(array $decision, string $path): array
    {
        [$where, $key] = explode('.', $path, 2);
        if ($where !== 'facts') {
            unset($decision[$key]);
            return $decision;
        }
        [$fact, $nested] = explode('.', $key, 2) + [1 => null];
        if ($nested === null) unset($decision['facts'][$fact]);
        elseif (is_array($decision['facts'][$fact] ?? null)) unset($decision['facts'][$fact][$nested]);
        return $decision;
    }

    private static function classify(array $source, array $decision, string $profile, bool $manual, string $asserted): ?array
    {
        try {
            // Výsledek bez opsaného rozhodnutí: zařazení, uznatelná část a skupina činnosti.
            $row = J6AuthoritativeCalculator::classifyRow($source, $decision, $profile, $manual, $asserted, self::activity(false));
            unset($row['decision']);
            return $row;
        } catch (NonprofitTaxAssessmentException) {
            return null;
        }
    }

    /** Kód chyby výpočtu řádku (J6AuthoritativeCalculator::classifyRow), null = přijato; $cohorts = druh činnosti s kohortami. */
    private static function error(array $source, array $decision, string $profile, bool $manual, string $asserted, bool $cohorts = false): ?string
    {
        try {
            J6AuthoritativeCalculator::classifyRow($source, $decision, $profile, $manual, $asserted, self::activity($cohorts));
            return null;
        } catch (NonprofitTaxAssessmentException $error) {
            return $error->errorCode;
        }
    }

    private static function activity(bool $cohorts): callable
    {
        return static fn (string $kind): array => ['evidence' => self::EVIDENCE] + ($cohorts ? ['cohorts' => ['member' => self::EVIDENCE]] : []);
    }
}
