<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

final class BankEmailTextPreview
{
    private const MAX_BODY_BYTES = 131_072;
    private const MAX_TEXT_BYTES = 8_192;

    public static function fromBody(string $plain, string $html): string
    {
        if (trim($plain) !== '') return $plain;
        if ($html === '') return '';

        $html = EmailCharsetNormalizer::toUtf8(substr($html, 0, self::MAX_BODY_BYTES));
        $html = preg_replace('~<(head|script|style|template|svg|iframe|object)\b[^>]*>.*?(?:</\1\s*>|$)~is', '', $html) ?? '';
        $html = preg_replace('~</?(?:br|p|div|h[1-6]|tr|li|blockquote|section|table)\b[^>]*>~i', "\n", $html) ?? '';
        $html = preg_replace('~</(?:td|th)\s*>~i', ' ', $html) ?? '';
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return array{text:?string,truncated:bool} */
    public static function limit(string $text): array
    {
        $truncated = strlen($text) > self::MAX_TEXT_BYTES;
        $text = EmailCharsetNormalizer::toUtf8(substr($text, 0, self::MAX_BODY_BYTES));
        $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/(?![\n\t])[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text) ?? '';
        $text = preg_replace('/\h+(?=\R)|(?<=\R)\h+/u', '', $text) ?? '';
        $text = trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? '');
        $truncated = $truncated || strlen($text) > self::MAX_TEXT_BYTES;
        $text = mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
        return ['text' => $text === '' ? null : $text, 'truncated' => $text !== '' && $truncated];
    }
}
