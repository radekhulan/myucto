<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

/**
 * Úpravy textu poznámek k vydání. Bez závislostí: používá ji aplikace i nástroj
 * `tools/build-releases-json.php`, který běží při vydání bez Composeru.
 */
final class ReleaseNotes
{
    private const SUMMARY_LENGTH = 240;

    /** Oddíly určené správci instalace. Běžnému uživateli se neukazují. */
    private const ADMIN_SECTION = '/^(?:⚠️\s*)?(?:Aktualizace(?: vlastní instalace)?|Instalace(?: a aktualizace)?(?: v Dockeru)?'
        . '|Spravovaná instalace|Pro správce instalace|Instalační skripty pro Windows|Nativní aktualizace z UI)$/u';

    /** Přesné `X.Y.Z`; cokoli jiného do historie vydání nepatří. */
    public static function isVersion(string $version): bool
    {
        return preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', $version) === 1;
    }

    /** Poznámky bez úvodního nadpisu s verzí, kterou zobrazení uvádí samo. */
    public static function body(string $markdown): string
    {
        $text = trim(str_replace("\r\n", "\n", $markdown));
        $text = preg_replace('/^#{1,2}\s+[^\n]*\d+\.\d+\.\d+[^\n]*(?:\n|$)/u', '', $text, 1) ?? $text;

        return trim($text);
    }

    /** Stručný popis: úvodní odstavec, jinak názvy prvních oddílů. */
    public static function summary(string $markdown): string
    {
        $body = self::body($markdown);
        $first = [];
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                if ($first !== []) break;
                continue;
            }
            if (preg_match('/^(?:#|[-*]\s|\d+\.\s|\||>|```)/', $line) === 1) break;
            $first[] = $line;
        }
        $summary = implode(' ', $first);
        if ($summary === '') {
            preg_match_all('/^#{2,4}\s+(.+)$/mu', $body, $m);
            $headings = array_values(array_filter(
                array_map('trim', $m[1]),
                static fn (string $h): bool => preg_match(self::ADMIN_SECTION, $h) !== 1,
            ));
            $summary = implode(', ', array_slice($headings, 0, 4));
        }
        $summary = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $summary) ?? $summary;
        $summary = str_replace(['**', '`'], '', $summary);
        if (mb_strlen($summary) > self::SUMMARY_LENGTH) {
            $summary = rtrim(mb_substr($summary, 0, self::SUMMARY_LENGTH - 1), " ,.;") . '…';
        }

        return $summary;
    }

    /** Poznámky bez oddílů pro správce instalace. */
    public static function forUsers(string $markdown): string
    {
        $out = [];
        $skipLevel = 0;
        $fence = false;
        foreach (explode("\n", str_replace("\r\n", "\n", $markdown)) as $line) {
            if (str_starts_with(trim($line), '```')) $fence = !$fence;
            if (!$fence && preg_match('/^(#{1,6})\s+(.+?)\s*$/u', $line, $m) === 1) {
                $level = strlen($m[1]);
                if ($skipLevel > 0 && $level <= $skipLevel) $skipLevel = 0;
                if ($skipLevel === 0 && preg_match(self::ADMIN_SECTION, $m[2]) === 1) $skipLevel = $level;
            }
            if ($skipLevel === 0) $out[] = $line;
        }

        return trim(implode("\n", $out));
    }
}
