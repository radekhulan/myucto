<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Tests\Support\SourceCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Náhled zápisu musí ukazovat účty, jak je zaúčtování uloží. Zápis přesměruje syntetiku
 * s jedinou analytikou na tu analytiku (PostingService::resolveLines), náhled se syrovými
 * kódy z pravidla nebo položky pak sliboval jiný zápis (časové rozlišení, podíl
 * společníků, zápočet ostatní položky).
 *
 * Brána hledá v `api/src/Service/Accounting` veřejné metody, jejichž název obsahuje
 * „preview" a které vracejí řádky (`'lines'`) nebo kódy účtů (`account_code`). Taková
 * metoda musí jít přes sdílené přesměrování: `PostingService::previewLines()`,
 * `redirectedAccountCode()`, `prepareDocumentLines()` nebo náhled banky
 * (`BankPostingPreview::code()`). Výjimku má jen METODA z ALLOWED s důvodem.
 * Skenují se tokeny, ne text.
 */
final class PreviewLinesRedirectGuardTest extends TestCase
{
    private const MARKERS = [
        'previewLines(',
        'redirectedAccountCode(',
        'prepareDocumentLines(',
        'redirectDeferralPreview(',
        '->previews?->code(',
        '->previews->code(',
    ];

    /** soubor (pod api/src/Service/Accounting) => metoda => důvod výjimky. */
    private const ALLOWED = [
        'Cash/CashDocumentService.php' => [
            'previewBackfillLines' => 'suchý běh doúčtování (CashBackfill --dry-run) jen ověřuje vyváženost a počet řádků, kódy nezobrazuje',
        ],
        'Closing/Fx504Builder.php' => [
            'preview' => 'čistý výpočet nad pozicemi z deníku, kódy jsou už zaúčtované účty',
        ],
        'Closing/FxRevaluationService.php' => [
            'preview' => 'řádky jsou zůstatky účtů z hlavní knihy (už zaúčtované kódy), výsledkový účet 563/663 náhled neukazuje',
        ],
        'Closing/SecuritiesValuation504Evidence.php' => [
            'preview' => 'čistý výpočet nad snímkem pozic z deníku, kódy jsou už zaúčtované účty',
        ],
        'Dimension/DimensionService.php' => [
            'previewDocument' => 'počítá touž cestou jako uložení (zápis a rollback), vrací dimenze živých zápisů',
        ],
        'PostingRuleChartAlignmentService.php' => [
            'preview' => 'náhled úpravy předkontací, ne zápisu; sám vyhodnocuje přesměrování osnovy',
        ],
        'PostingService.php' => [
            'dimensionRoutingPreview' => 'počítá touž cestou jako postDocument(); návrh zůstává na syntetice schválně (viz docblock)',
        ],
        'Setup/AccountingSetupApprovalService.php' => [
            'preview' => 'souhrn schválení předkontací v průvodci, ne zápis',
        ],
    ];

    public function testPreviewMethodsReturningLinesRedirectAccounts(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Service/Accounting';
        $violations = [];
        $seen = [];
        foreach (SourceCorpus::sources($root) as $relative => $source) {
            foreach (self::previewMethods($source) as [$method, $line, $body]) {
                if (!self::returnsAccounts($body)) {
                    continue;
                }
                if (isset(self::ALLOWED[$relative][$method])) {
                    $seen[$relative . '::' . $method] = true;
                    continue;
                }
                if (!self::redirects($body)) {
                    $violations[] = $relative . ':' . $line . ' (' . $method . ')';
                }
            }
        }
        self::assertSame([], $violations, 'Veřejný náhled vrací kódy účtů bez přesměrování syntetiky (PostingService::previewLines()).');

        $stale = [];
        foreach (self::ALLOWED as $file => $methods) {
            foreach (array_keys($methods) as $method) {
                if (!isset($seen[$file . '::' . $method])) {
                    $stale[] = $file . '::' . $method;
                }
            }
        }
        self::assertSame([], $stale, 'Výjimka v ALLOWED už nemá metodu, které by se týkala: smažte ji.');
    }

    public function testDetectorFindsPublicPreviewWithoutRedirect(): void
    {
        $source = <<<'PHP'
            <?php
            final class X {
                public function rowPreview(): array { return ['lines' => [['account_code' => '602']]]; }
                public function okPreview(): array { return ['lines' => $this->posting->previewLines(1, [], null)]; }
                private function hiddenPreview(): array { return ['lines' => []]; }
                public function totalsPreview(): array { return ['total' => 1]; }
            }
            PHP;
        $found = [];
        foreach (self::previewMethods($source) as [$method, , $body]) {
            $found[$method] = [self::returnsAccounts($body), self::redirects($body)];
        }
        self::assertSame(['rowPreview' => [true, false], 'okPreview' => [true, true], 'totalsPreview' => [false, false]], $found);
    }

    private static function returnsAccounts(string $body): bool
    {
        return str_contains($body, "'lines'") || str_contains($body, 'account_code');
    }

    private static function redirects(string $body): bool
    {
        foreach (self::MARKERS as $marker) {
            if (str_contains($body, $marker)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{0:string, 1:int, 2:string}> metoda, řádek, tělo */
    private static function previewMethods(string $source): array
    {
        $tokens = \PhpToken::tokenize($source);
        $n = count($tokens);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if (!$tokens[$i]->is(T_FUNCTION)) {
                continue;
            }
            $j = $i - 1;
            while ($j >= 0 && $tokens[$j]->is([T_WHITESPACE, T_STATIC, T_FINAL, T_ABSTRACT, T_COMMENT, T_DOC_COMMENT])) {
                $j--;
            }
            if ($j < 0 || !$tokens[$j]->is(T_PUBLIC)) {
                continue;
            }
            $k = $i + 1;
            while ($k < $n && $tokens[$k]->is(T_WHITESPACE)) {
                $k++;
            }
            if ($k >= $n || !$tokens[$k]->is(T_STRING) || stripos($tokens[$k]->text, 'preview') === false) {
                continue;
            }
            $name = $tokens[$k]->text;
            $line = $tokens[$k]->line;
            while ($k < $n && $tokens[$k]->text !== '{' && $tokens[$k]->text !== ';') {
                $k++;
            }
            if ($k >= $n || $tokens[$k]->text === ';') {
                continue;
            }
            $depth = 0;
            $body = '';
            for (; $k < $n; $k++) {
                $t = $tokens[$k];
                if ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif ($t->text === '}') {
                    $depth--;
                }
                if (!$t->is([T_COMMENT, T_DOC_COMMENT])) {
                    $body .= $t->text;
                }
                if ($depth === 0) {
                    break;
                }
            }
            $out[] = [$name, $line, $body];
        }
        return $out;
    }
}
