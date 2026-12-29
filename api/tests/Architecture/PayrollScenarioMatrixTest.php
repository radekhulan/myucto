<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Matice mzdových scénářů: oblast × životní situace, ve které mzdy opakovaně selhávaly.
 *
 * Audity po jednotlivých modulech tyhle situace přecházely, protože žádná z nich nepatří
 * jednomu modulu. Každá buňka proto jmenuje test, přiznanou mezeru, nebo důvod, proč
 * situace nenastává. Nová oblast bez vyplněného řádku neprojde a mezer nesmí přibývat.
 */
final class PayrollScenarioMatrixTest extends TestCase
{
    private const MATRIX = __DIR__ . '/../Fixtures/Payroll/scenario-matrix.json';

    public function testEveryCellNamesATestAGapOrAReason(): void
    {
        $matrix = self::matrix();
        $problems = [];
        foreach ($matrix['areas'] as $area => $row) {
            if (array_keys($row['cells']) !== array_keys($matrix['axes'])) {
                $problems[] = "{$area}: řádek nemá přesně osy z matice";
            }
            foreach ($row['cells'] as $axis => $cell) {
                $value = array_values($cell)[0] ?? null;
                if (count($cell) !== 1 || !in_array(array_key_first($cell), ['tests', 'gap', 'na'], true) || $value === '' || $value === []) {
                    $problems[] = "{$area}/{$axis}: uveďte právě jedno z tests, gap, na";
                }
            }
        }

        self::assertSame([], $problems);
    }

    public function testReferencedTestsExist(): void
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[$file->getBasename('.php')] = $file->getPathname();
        }
        $missing = [];
        foreach (self::matrix()['areas'] as $area => $row) {
            foreach ($row['cells'] as $axis => $cell) {
                foreach ($cell['tests'] ?? [] as $reference) {
                    [$class, $method] = explode('::', $reference) + [1 => ''];
                    $source = isset($files[$class]) ? (string) file_get_contents($files[$class]) : '';
                    if ($method === '' || !str_contains($source, "function {$method}(")) {
                        $missing[] = "{$area}/{$axis}: {$reference}";
                    }
                }
            }
        }

        self::assertSame([], $missing, 'Matice odkazuje na test, který v repozitáři není.');
    }

    public function testGapsDoNotGrow(): void
    {
        $matrix = self::matrix();
        $gaps = 0;
        foreach ($matrix['areas'] as $row) {
            $gaps += count(array_filter($row['cells'], static fn (array $cell): bool => isset($cell['gap'])));
        }

        self::assertSame(
            $matrix['max_gaps'],
            $gaps,
            'Mezer přibylo, nebo jste některou zavřeli a zbývá snížit max_gaps.',
        );
    }

    /** @return array{max_gaps:int,axes:array<string,string>,areas:array<string,array{title:string,cells:array<string,array<string,mixed>>}>} */
    private static function matrix(): array
    {
        return json_decode((string) file_get_contents(self::MATRIX), true, flags: JSON_THROW_ON_ERROR);
    }
}
