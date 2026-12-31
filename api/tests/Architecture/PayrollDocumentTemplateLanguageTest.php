<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mzdové doklady čte zaměstnanec, úřad a soud. Nesmí v nich být interní
 * označení programu ani kódy vztahů z databáze.
 */
final class PayrollDocumentTemplateLanguageTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function templates(): iterable
    {
        foreach (glob(dirname(__DIR__, 2) . '/templates/payroll/*.twig') ?: [] as $path) {
            yield basename($path) => [$path];
        }
    }

    #[DataProvider('templates')]
    public function testPrintedTextHasNoInternalTerms(string $path): void
    {
        $source = (string) file_get_contents($path);
        self::assertStringNotContainsString('{{ renderer_version', $source);

        $printed = (string) preg_replace(['/\{#.*?#\}/s', '/\{%.*?%\}/s', '/\{\{.*?\}\}/s', '/<style.*?<\/style>/s'], '', $source);
        self::assertDoesNotMatchRegularExpression(
            '/\b(renderer|snapshot\w*|manifest|SHA-256|payload|hash)\b/iu',
            strip_tags($printed),
        );
    }
}
