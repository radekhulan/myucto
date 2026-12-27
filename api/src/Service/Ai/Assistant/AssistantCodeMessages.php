<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Bootstrap;

final class AssistantCodeMessages
{
    private const FILES = [
        'Accounting/PostingService.php' => ['PostingException', 'Účetní deník', '/accounting/journal'],
        'Accounting/Bank/BankPostingService.php' => ['PostingException', 'Účtování banky', '/bank'],
        'Accounting/Closing/ClosingService.php' => ['ClosingException', 'Uzávěrka', '/accounting/periods'],
        'Accounting/Cash/CashReceiptConversionService.php' => ['CashException', 'Převod účtenky', '/accounting/cash'],
        'Stock/StockPurchaseMatchingService.php' => ['StockException', 'Párování příjemek', '/stock/documents'],
        'Stock/StockAccountingPosting.php' => ['StockException', 'Účtování skladu', '/stock/documents'],
        'Tax/Return/TaxReturnService.php' => ['TaxReturnException', 'Daň z příjmů', '/reports/income-tax'],
    ];

    public static function lookup(string $question, ?string $root = null): array
    {
        if (!preg_match_all('/(?<![\pL\d_])[a-z][a-z0-9]{1,30}(?:_[a-z0-9]+){1,6}(?![\pL\d_])/iu', mb_substr($question, 0, 1000), $matches)) return [];
        $codes = array_slice(array_diff(array_unique(array_map('strtolower', $matches[0])), [
            'validation_failed', 'not_found', 'version_conflict', 'invalid_type', 'invalid_variant',
        ]), 0, 3);
        if (!$codes) return [];
        $root ??= Bootstrap::rootDir();
        $hashes = require __DIR__ . '/../../../../resources/assistant/message-sources.php';
        $out = [];
        foreach (self::FILES as $file => [$exception, $area, $route]) {
            $source = self::source($root, $file);
            if ($source === null) continue;
            $wanted = array_filter($codes, static fn ($code) => str_contains($source, "'$code'"));
            if (!$wanted || ($hashes[$file] ?? null) !== hash('sha256', $source)) continue;
            $tokens = array_values(array_filter(token_get_all($source), static fn ($t) =>
                !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_THROW || ($tokens[$i+1][0] ?? null) !== T_NEW
                    || ($tokens[$i+2][1] ?? null) !== $exception || ($tokens[$i+3] ?? null) !== '('
                    || ($tokens[$i+4][0] ?? null) !== T_CONSTANT_ENCAPSED_STRING || ($tokens[$i+5] ?? null) !== ','
                    || ($tokens[$i+6][0] ?? null) !== T_CONSTANT_ENCAPSED_STRING
                    || !in_array($tokens[$i+7] ?? null, [',', ')'], true)) continue;
                $code = substr($tokens[$i+4][1], 1, -1);
                $message = substr($tokens[$i+6][1], 1, -1);
                if (!in_array($code, $wanted, true)
                    || !preg_match('/^\p{Lu}[\pL\pN ,.:()„“%+–\/-]{5,178}[.!?]$/uD', $message)) continue;
                $out[$code . $area . $message] = compact('code', 'area', 'message', 'route');
                if (count($out) >= 5) break 2;
            }
            unset($tokens);
        }
        return array_values($out);
    }

    public static function fingerprints(string $root): array
    {
        $hashes = [];
        foreach (array_keys(self::FILES) as $file) {
            $content = self::source($root, $file);
            $hashes[$file] = $content === null ? null : hash('sha256', $content);
        }
        return $hashes;
    }

    private static function source(string $root, string $file): ?string
    {
        $base = realpath($root . '/api/src/Service');
        if (!$base) return null;
        $path = realpath($base . '/' . $file);
        if (!$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) return null;
        $stream = @fopen($path, 'r');
        if ($stream === false) return null;
        try {
            $raw = stream_get_contents($stream, 1048577);
        } finally {
            fclose($stream);
        }
        return $raw === false || strlen($raw) > 1048576 ? null : str_replace("\r\n", "\n", $raw);
    }
}
