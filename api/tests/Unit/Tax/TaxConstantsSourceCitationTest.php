<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax;

use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Každý klíč ročníku od 2027 musí v TaxConstants.php nést zdroj: komentář na svém
 * řádku nebo nejbližší blok komentářů nad ním ve stejném odstavci (bez prázdného
 * řádku mezi). Společný komentář smí krýt nejvýš skupinu {@see self::MAX_GROUP}
 * klíčů, jinak by jedna citace nahoře „pokryla" celý ročník. Komentář se počítá
 * jako zdroj, jen když obsahuje citaci (§, Sb., URL), odkaz na mzdový ruleset,
 * nebo výslovné NEZVEŘEJNĚNO / NEOVĚŘENO.
 *
 * Test čte zdrojový text, ne hodnoty: hlídá, aby se nový ročník nedal doplnit
 * zkopírováním čísel bez uvedení, kde se vzala.
 */
final class TaxConstantsSourceCitationTest extends TestCase
{
    private const FIRST_CITED_YEAR = 2027;

    private const SOURCE_MARKER = '/§|\bSb\.|https?:\/\/|NEZVEŘEJNĚNO|NEOVĚŘENO|CzechPayrollRulesets/u';

    private const MAX_GROUP = 5;

    /** Klíče bez zákonné hodnoty. */
    private const EXEMPT_KEYS = ['year'];

    public function testEveryKeyOfCitedYearsHasSourceComment(): void
    {
        $blocks = $this->yearBlocks();
        self::assertArrayHasKey(self::FIRST_CITED_YEAR, $blocks);

        $missing = [];
        foreach ($blocks as $year => $lines) {
            if ($year < self::FIRST_CITED_YEAR) {
                continue;
            }
            foreach ($lines as $i => $line) {
                $key = $this->topLevelKey($line);
                if ($key === null || in_array($key, self::EXEMPT_KEYS, true)) {
                    continue;
                }
                if (!$this->hasSource($lines, $i)) {
                    $missing[] = $year . ': ' . $key;
                }
            }
        }

        self::assertSame([], $missing, 'Klíče bez uvedeného zdroje (citace u klíče nebo nad ním).');
    }

    public function testEveryKeyOfCitedYearsIsChecked(): void
    {
        $blocks = $this->yearBlocks();
        foreach ($blocks as $year => $lines) {
            if ($year < self::FIRST_CITED_YEAR) {
                continue;
            }
            $found = [];
            foreach ($lines as $line) {
                $key = $this->topLevelKey($line);
                if ($key !== null && !str_starts_with($key, '...')) {
                    $found[] = $key;
                }
            }
            $expected = array_keys((new \ReflectionClassConstant(TaxConstants::class, 'TABLE'))->getValue()[$year]);
            $spread = array_keys((new \ReflectionClassConstant(TaxConstants::class, 'NONPROFIT_REDUCTION_V1'))->getValue());
            self::assertSame(
                [],
                array_values(array_diff($expected, $found, $spread)),
                "Parser ročníku {$year} nenašel všechny klíče; test by je tiše přeskočil.",
            );
        }
    }

    /**
     * @return array<int, list<string>>
     */
    private function yearBlocks(): array
    {
        $path = (new \ReflectionClass(TaxConstants::class))->getFileName();
        self::assertIsString($path);
        $source = file($path, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($source);

        $blocks = [];
        $year = null;
        foreach ($source as $line) {
            if (preg_match('/^ {8}(\d{4}) => \[$/', $line, $m) === 1) {
                $year = (int) $m[1];
                $blocks[$year] = [];
                continue;
            }
            if ($year !== null && $line === '        ],') {
                $year = null;
                continue;
            }
            if ($year !== null) {
                $blocks[$year][] = $line;
            }
        }
        return $blocks;
    }

    private function topLevelKey(string $line): ?string
    {
        if (preg_match("/^ {12}'([a-z0-9_]+)'\s*=>/", $line, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^ {12}(\.\.\.self::[A-Z0-9_]+),/', $line, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /**
     * @param list<string> $lines
     */
    private function hasSource(array $lines, int $index): bool
    {
        $inline = strpos($lines[$index], '//');
        if ($inline !== false && preg_match(self::SOURCE_MARKER, substr($lines[$index], $inline)) === 1) {
            return true;
        }
        $keysAbove = 0;
        for ($i = $index - 1; $i >= 0; $i--) {
            $trimmed = trim($lines[$i]);
            if ($trimmed === '') {
                return false;
            }
            if (!str_starts_with($trimmed, '//')) {
                if ($this->topLevelKey($lines[$i]) !== null && ++$keysAbove >= self::MAX_GROUP) {
                    return false;
                }
                continue;
            }
            $comment = '';
            for (; $i >= 0 && str_starts_with(trim($lines[$i]), '//'); $i--) {
                $comment = trim($lines[$i]) . "\n" . $comment;
            }
            return preg_match(self::SOURCE_MARKER, $comment) === 1;
        }
        return false;
    }
}
