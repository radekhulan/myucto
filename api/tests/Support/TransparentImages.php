<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

/** Syntetické obrázky s průhledností, výška 200 px. Průhledná barva je černá, bez podkladu by v JPEG zůstala vidět. */
trait TransparentImages
{
    /** Třetiny zleva: průhledná, poloprůhledná červená (GIF poloprůhlednost nemá, tam plná), neprůhledná modrá. */
    private static function transparentImage(int $width, string $format): string
    {
        $truecolor = in_array($format, ['png', 'webp'], true);
        $image = $truecolor ? imagecreatetruecolor($width, 200) : imagecreate($width, 200);
        if ($truecolor) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        $clear = imagecolorallocatealpha($image, 0, 0, 0, 127);
        $red = $format === 'gif' ? imagecolorallocate($image, 255, 0, 0) : imagecolorallocatealpha($image, 255, 0, 0, 64);
        $blue = imagecolorallocate($image, 0, 0, 255);
        if ($format === 'gif') {
            imagecolortransparent($image, $clear);
        } elseif (!$truecolor) {
            imagesavealpha($image, true);
        }
        $third = intdiv($width, 3);
        imagefilledrectangle($image, 0, 0, $third - 1, 199, $clear);
        imagefilledrectangle($image, $third, 0, 2 * $third - 1, 199, $red);
        imagefilledrectangle($image, 2 * $third, 0, $width - 1, 199, $blue);
        ob_start();
        match ($format) {
            'webp' => imagewebp($image, null, 100),
            'gif' => imagegif($image),
            default => imagepng($image),
        };
        return (string) ob_get_clean();
    }

    /** Barevné PNG bez alfa kanálu s jednou průhlednou barvou (tRNS): levá polovina průhledná, pravá modrá. */
    private static function transparentColorPng(int $width): string
    {
        $image = imagecreatetruecolor($width, 200);
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, 199, imagecolorallocate($image, 0, 0, 255));
        imagecolortransparent($image, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** Šedé PNG s tRNS (GD ho zapsat neumí): levá polovina průhledná, pravá střední šedá, u 1 bitu bílá. */
    private static function transparentGrayscalePng(int $width, int $bits): string
    {
        $white = (1 << $bits) - 1;
        $gray = $bits === 1 ? $white : intdiv($white, 2);
        $row = '';
        for ($x = 0; $x < $width; $x++) {
            $row .= sprintf('%0' . $bits . 'b', $x < intdiv($width, 2) ? 0 : $gray);
        }
        $row = "\0" . implode('', array_map(static fn (string $byte): string => chr((int) bindec(str_pad($byte, 8, '0'))), str_split($row, 8)));
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, 200, $bits, 0, 0, 0, 0))
            . $chunk('tRNS', pack('n', 0)) . $chunk('IDAT', (string) gzcompress(str_repeat($row, 200))) . $chunk('IEND', '');
    }
}
