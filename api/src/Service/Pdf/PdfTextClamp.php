<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

/**
 * Zkrátí text v buňce tabulky PDF na nejvýš N řádků a doplní tři tečky.
 *
 * mPDF v buňce tabulky nepodporuje line-clamp, overflow ani max-height, proto se text
 * krátí předem. Šířka se odhaduje po třídách znaků podle písma Montserrat (nejširší znak
 * každé třídy, v em), zalamování po slovech napodobuje mPDF. Odhad je záměrně horní,
 * text se tak spíš zkrátí o pár znaků dřív, než aby přetekl na další řádek. Ruční zalomení
 * řádku zůstává (šablona ho vytiskne přes nl2br) a počítá se jako nový řádek.
 */
final class PdfTextClamp
{
    private const ELLIPSIS = '…';

    public static function lines(string $text, float $widthMm, float $fontPt, int $lines = 2): string
    {
        $paragraphs = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/\s+/u', ' ', $paragraph));
            if ($paragraph !== '') {
                $paragraphs[] = $paragraph;
            }
        }
        $capacity = $widthMm / ($fontPt * 25.4 / 72);
        if ($capacity <= 0 || $lines < 1) {
            return implode("\n", $paragraphs);
        }
        $out = [];
        $left = $lines;
        foreach ($paragraphs as $index => $paragraph) {
            $chars = mb_str_split($paragraph);
            [$used, $lastLine, $cutAt] = self::wrap($chars, $capacity, $left);
            if ($cutAt !== null) {
                $out[] = self::cut($chars, $cutAt, $lastLine, $capacity);
                return implode("\n", $out);
            }
            $left -= $used;
            if ($left === 0 && $index < count($paragraphs) - 1) {
                // Řádky došly a text pokračuje dalším odstavcem: tečky na konec posledního řádku.
                $out[] = self::cut($chars, count($chars), $lastLine, $capacity);
                return implode("\n", $out);
            }
            $out[] = $paragraph;
        }
        return implode("\n", $out);
    }

    /**
     * Zalomí jeden odstavec po slovech (slovo delší než řádek po znacích).
     *
     * @param list<string> $chars
     * @return array{0:int,1:float,2:int|null} použité řádky, šířka posledního řádku,
     *     index prvního znaku, který se do $lines řádků nevešel (null = vešlo se vše)
     */
    private static function wrap(array $chars, float $capacity, int $lines): array
    {
        $count = count($chars);
        $line = 1;
        $used = 0.0;
        $i = 0;
        while ($i < $count) {
            if ($chars[$i] === ' ') {
                $used += $used > 0 ? self::em(' ') : 0.0;
                $i++;
                continue;
            }
            $end = $i;
            $width = 0.0;
            while ($end < $count && $chars[$end] !== ' ') {
                $width += self::em($chars[$end]);
                $end++;
            }
            if ($used + $width <= $capacity) {
                $used += $width;
                $i = $end;
                continue;
            }
            if ($used > 0) {
                // Slovo se nevejde, jde na další řádek (mezera před ním se netiskne).
                if ($line === $lines) {
                    return [$line, $used, $i];
                }
                $line++;
                $used = 0.0;
                continue;
            }
            // Slovo delší než celý řádek láme mPDF po znacích.
            for (; $i < $end; $i++) {
                $charWidth = self::em($chars[$i]);
                if ($used + $charWidth > $capacity) {
                    if ($line === $lines) {
                        return [$line, $used, $i];
                    }
                    $line++;
                    $used = 0.0;
                }
                $used += $charWidth;
            }
        }
        return [$line, $used, null];
    }

    /**
     * Prvních $keep znaků, z konce ubere, dokud se na poslední řádek nevejdou tři tečky.
     *
     * @param list<string> $chars
     */
    private static function cut(array $chars, int $keep, float $lastLine, float $capacity): string
    {
        $kept = array_slice($chars, 0, $keep);
        while ($kept !== [] && $lastLine + self::em(self::ELLIPSIS) > $capacity) {
            $lastLine -= self::em((string) array_pop($kept));
        }
        return rtrim(implode('', $kept), ' ,;:-–') . self::ELLIPSIS;
    }

    /** Horní odhad šířky znaku v em (Montserrat Regular). */
    private static function em(string $char): float
    {
        return match (true) {
            $char === ' ' => 0.27,
            str_contains("ijlfrtIJ1.,:;!|'\"()[]/-*íÍřť", $char) => 0.5,
            str_contains('mwMW%@', $char) => 1.12,
            mb_strtolower($char) !== $char => 0.84,
            default => 0.69,
        };
    }
}
