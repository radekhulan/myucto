<?php

declare(strict_types=1);

namespace MyInvoice\Support\Imaging;

/**
 * Bílý podklad pod průhledný obrázek před uložením do JPEG. JPEG průhlednost nemá a bez podkladu
 * by průhledná místa zčernala. Jediné místo tohoto pravidla pro GD i Imagick.
 */
final class WhiteBackground
{
    /** Výška pruhu, po kterém se obrázek v GD pokládá na bílou. */
    private const STRIP_ROWS = 64;

    /**
     * Smíchá průhledné a poloprůhledné pixely s bílou přímo v obrázku, bez jeho druhé kopie v paměti.
     * Neprůhledné pixely se nemění. Musí proběhnout před zmenšením: to u PNG s jednou průhlednou barvou
     * (tRNS bez alfa kanálu) průhlednost ignoruje.
     */
    public static function applyToGd(\GdImage $img): void
    {
        if (!imageistruecolor($img)) {
            // Šedé PNG s tRNS má průhlednou barvu jen jako index, její alfa zůstává nulová.
            $transparent = imagecolortransparent($img);
            for ($i = imagecolorstotal($img) - 1; $i >= 0; $i--) {
                ['red' => $r, 'green' => $g, 'blue' => $b, 'alpha' => $alpha] = imagecolorsforindex($img, $i);
                $alpha = $i === $transparent ? 127 : $alpha;
                if ($alpha > 0) {
                    $mix = static fn (int $c): int => (int) round(($c * (127 - $alpha) + 255 * $alpha) / 127);
                    imagecolorset($img, $i, $mix($r), $mix($g), $mix($b));
                }
            }
            return;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $rows = min(self::STRIP_ROWS, $h);
        $strip = imagecreatetruecolor($w, $rows);
        $white = imagecolorallocate($strip, 255, 255, 255);
        for ($y = 0; $y < $h; $y += $rows) {
            $n = min($rows, $h - $y);
            imagefilledrectangle($strip, 0, 0, $w, $n, $white);
            imagecopy($strip, $img, 0, 0, 0, $y, $w, $n);
            imagecopy($img, $strip, 0, $y, 0, 0, $w, $n);
        }
    }

    /** Totéž pro Imagick. Obrázek bez alfa kanálu se nemění. */
    public static function applyToImagick(\Imagick $im): void
    {
        if ($im->getImageAlphaChannel()) {
            $im->setImageBackgroundColor('white');
            $im->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
        }
    }
}
