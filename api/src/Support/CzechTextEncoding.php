<?php

declare(strict_types=1);

namespace MyInvoice\Support;

final class CzechTextEncoding
{
    public static function toUtf8(string $bytes): ?string
    {
        $encoding = match (substr($bytes, 0, 2)) {
            "\xff\xfe" => 'UTF-16LE',
            "\xfe\xff" => 'UTF-16BE',
            default => null,
        };
        if ($encoding !== null) {
            $bytes = substr($bytes, 2);
            return mb_check_encoding($bytes, $encoding) ? mb_convert_encoding($bytes, 'UTF-8', $encoding) : null;
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return str_starts_with($bytes, "\xef\xbb\xbf") ? substr($bytes, 3) : $bytes;
        }
        if (str_starts_with($bytes, "\xef\xbb\xbf") || strpbrk($bytes, "\x81\x83\x88\x90\x98") !== false) {
            return null;
        }
        $text = @iconv('Windows-1250', 'UTF-8', $bytes);
        return $text === false ? null : $text;
    }
}
