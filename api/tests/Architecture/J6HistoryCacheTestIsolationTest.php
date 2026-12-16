<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Nabídka přijetí (route `receipt-candidates`, J6ReceiptCandidates, NonprofitGiftElectionGuard::receiptCandidates) zapisuje
 * řádky potvrzené historie do mezipaměti J6HistoryProjectionCache v úložišti. Test, který nabídku spouští, musí mezipaměť
 * přesměrovat do dočasného adresáře (`new J6HistoryProjectionCache($adresář)` v kontejneru testu), jinak zapisuje do
 * skutečného `storage/`. Kontrola jde po tokenech kódu (komentář ji nesplní ani nespustí).
 */
final class J6HistoryCacheTestIsolationTest extends TestCase
{
    public function testTestsRunningTheReceiptOfferRedirectTheHistoryCache(): void
    {
        $root = dirname(__DIR__);
        $offending = [];
        $checked = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (!str_ends_with($path, '.php') || str_contains($path, DIRECTORY_SEPARATOR . 'Architecture' . DIRECTORY_SEPARATOR)) continue;
            $tokens = self::tokens((string) file_get_contents($path));
            if (!self::runsOffer($tokens)) continue;
            ++$checked;
            if (!self::redirectsCache($tokens)) $offending[] = substr($path, strlen($root) + 1);
        }
        self::assertGreaterThan(0, $checked, 'Kontrola nenašla žádný test nabídky přijetí.');
        self::assertSame([], $offending, 'Testy nabídky přijetí bez dočasné mezipaměti historie (J6HistoryProjectionCache).');
    }

    public function testDetectorRecognisesOfferAndRedirect(): void
    {
        $offer = '<?php $this->http("GET", $path . "/receipt-candidates");';
        self::assertTrue(self::runsOffer(self::tokens($offer)));
        self::assertTrue(self::runsOffer(self::tokens('<?php $c->get(\X\J6ReceiptCandidates::class)->page();')));
        self::assertTrue(self::runsOffer(self::tokens('<?php $guard->receiptCandidates(1);')));
        self::assertFalse(self::runsOffer(self::tokens('<?php $this->receiptCandidates(1); J6ReceiptCandidates::rows([]); // receipt-candidates')));
        self::assertTrue(self::redirectsCache(self::tokens('<?php new \X\J6HistoryProjectionCache($dir);')));
        self::assertFalse(self::redirectsCache(self::tokens('<?php new J6HistoryProjectionCache(); /* new J6HistoryProjectionCache($d) */')));
    }

    /** @return list<array{int,string}|string> tokeny bez mezer a komentářů */
    private static function tokens(string $source): array
    {
        return array_values(array_filter(token_get_all($source),
            static fn (mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    }

    private static function runsOffer(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) continue;
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING && str_contains($token[1], 'receipt-candidates')) return true;
            if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && str_ends_with($token[1], 'J6ReceiptCandidates')
                && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_COLON && is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_CLASS) return true;
            // Volání strážce mimo vlastní pomocnou metodu testu (`$this->receiptCandidates()` už pokryje některá z podmínek výše).
            if ($token[0] === T_STRING && $token[1] === 'receiptCandidates' && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_OBJECT_OPERATOR
                && !(is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][1] === '$this') && ($tokens[$i + 1] ?? null) === '(') return true;
        }
        return false;
    }

    private static function redirectsCache(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_NEW) continue;
            $name = $tokens[$i + 1] ?? null;
            if (is_array($name) && str_ends_with($name[1], 'J6HistoryProjectionCache') && ($tokens[$i + 2] ?? null) === '(' && ($tokens[$i + 3] ?? null) !== ')') return true;
        }
        return false;
    }
}
