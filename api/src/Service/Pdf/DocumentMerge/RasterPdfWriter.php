<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Obrázek JPEG nebo PNG jako jedna strana PDF bez dekódování: data se do PDF přenesou tak, jak jsou.
 * Pro obrázky, jejichž bitmapa by se nevešla do paměti ({@see \MyInvoice\Service\Import\ImageToPdfConverter} je dekóduje).
 */
final class RasterPdfWriter
{
    private const LONG_EDGE = 841.89;
    /** Víc částí PNG skutečný obrázek nemá; každá zabírá paměť. */
    private const MAX_PNG_CHUNKS = 100_000;
    private const PALETTE_BYTES = 768;

    /**
     * @param array<int|string,mixed> $info výsledek getimagesize()
     * @return bool false = tuto variantu formátu přímo vložit nejde
     */
    public static function write(string $source, array $info, string $target): bool
    {
        return match ($info[2]) {
            IMAGETYPE_JPEG => self::jpeg($source, $info, $target),
            IMAGETYPE_PNG  => self::png($source, $target),
            default        => false,
        };
    }

    /** @param array<int|string,mixed> $info */
    private static function jpeg(string $source, array $info, string $target): bool
    {
        $space = [1 => '/DeviceGray', 3 => '/DeviceRGB', 4 => '/DeviceCMYK'][$info['channels'] ?? 3] ?? null;
        if ($space === null || ($info['bits'] ?? 8) !== 8) {
            return false;
        }
        // Programy Adobe ukládají CMYK v JPEG obráceně.
        $inverted = $space === '/DeviceCMYK' && str_contains((string) file_get_contents($source, false, null, 0, 65536), "Adobe\0");
        $exif = function_exists('exif_read_data') ? @exif_read_data($source) : false;
        $rotate = [3 => 180, 6 => 90, 8 => 270][(int) ($exif['Orientation'] ?? 0)] ?? 0;
        return self::page($target, $info[0], $info[1], $rotate, "/ColorSpace{$space}/BitsPerComponent 8/Filter/DCTDecode"
            . ($inverted ? '/Decode[1 0 1 0 1 0 1 0]' : ''), [[$source, 0, (int) filesize($source)]]);
    }

    private static function png(string $source, string $target): bool
    {
        $file = fopen($source, 'rb');
        if ($file === false) {
            return false;
        }
        try {
            $size = (int) filesize($source);
            $header = null;
            $palette = '';
            $data = [];
            $chunks = 0;
            for ($offset = 8; $offset + 12 <= $size; $offset += $length + 12) {
                fseek($file, $offset);
                $chunk = unpack('Nlength/a4type', (string) fread($file, 8));
                $length = $chunk['length'];
                if ($offset + 12 + $length > $size || ++$chunks > self::MAX_PNG_CHUNKS || ($chunk['type'] === 'PLTE' && $length > self::PALETTE_BYTES)) {
                    return false;
                }
                if ($chunk['type'] === 'IHDR' && $length === 13) {
                    $header = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', (string) fread($file, 13));
                } elseif ($chunk['type'] === 'PLTE' && $length > 0) {
                    $palette = (string) fread($file, $length);
                } elseif ($chunk['type'] === 'tRNS') {
                    return false;
                } elseif ($chunk['type'] === 'IDAT') {
                    $data[] = [$source, $offset + 8, $length];
                } elseif ($chunk['type'] === 'IEND') {
                    break;
                }
            }
        } finally {
            fclose($file);
        }
        // Průhlednost a prokládané řádky PDF v této podobě neumí.
        $colors = [0 => 1, 2 => 3, 3 => 1][$header['color'] ?? -1] ?? null;
        if ($colors === null || $header['interlace'] !== 0 || $data === [] || ($header['color'] === 3 && $palette === '')) {
            return false;
        }
        $space = match ($header['color']) {
            0       => '/DeviceGray',
            2       => '/DeviceRGB',
            default => '[/Indexed/DeviceRGB ' . (intdiv(strlen($palette), 3) - 1) . '<' . bin2hex($palette) . '>]',
        };
        return self::page($target, $header['width'], $header['height'], 0, "/ColorSpace{$space}/BitsPerComponent {$header['depth']}/Filter/FlateDecode"
            . "/DecodeParms<</Predictor 15/Colors {$colors}/BitsPerComponent {$header['depth']}/Columns {$header['width']}>>", $data);
    }

    /** @param list<array{0:string,1:int,2:int}> $data části souborů [cesta, začátek, délka] */
    private static function page(string $target, int $width, int $height, int $rotate, string $image, array $data): bool
    {
        $scale = self::LONG_EDGE / max($width, $height);
        [$w, $h] = [sprintf('%.2F', max(1, $width * $scale)), sprintf('%.2F', max(1, $height * $scale))];
        $contents = "q {$w} 0 0 {$h} 0 0 cm /I Do Q";
        $objects = [
            '<</Type/Catalog/Pages 2 0 R>>',
            '<</Type/Pages/Kids[3 0 R]/Count 1>>',
            "<</Type/Page/Parent 2 0 R/MediaBox[0 0 {$w} {$h}]/Rotate {$rotate}/Resources<</XObject<</I 5 0 R>>>>/Contents 4 0 R>>",
            '<</Length ' . strlen($contents) . ">>\nstream\n{$contents}\nendstream",
        ];
        $out = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $xref = '';
        foreach ($objects as $i => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($out));
            $out .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
        }
        $xref .= sprintf("%010d 00000 n \n", strlen($out));
        $length = array_sum(array_column($data, 2));
        $out .= "5 0 obj\n<</Type/XObject/Subtype/Image/Width {$width}/Height {$height}{$image}/Length {$length}>>\nstream\n";
        $end = "\nendstream\nendobj\n";
        $start = strlen($out) + $length + strlen($end);
        $file = fopen($target, 'wb');
        if ($file === false || fwrite($file, $out) !== strlen($out)) {
            throw new \RuntimeException('Dočasný soubor obrázku nelze uložit.');
        }
        foreach ($data as [$path, $offset, $bytes]) {
            $source = fopen($path, 'rb');
            if ($source === false || stream_copy_to_stream($source, $file, $bytes, $offset) !== $bytes) {
                throw new \RuntimeException('Dočasný soubor obrázku nelze uložit.');
            }
            fclose($source);
        }
        $tail = $end . "xref\n0 6\n0000000000 65535 f \n{$xref}trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n{$start}\n%%EOF\n";
        if (fwrite($file, $tail) !== strlen($tail) || !fclose($file)) {
            throw new \RuntimeException('Dočasný soubor obrázku nelze uložit.');
        }
        return true;
    }
}
