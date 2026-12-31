<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Obrázek jako jedna strana PDF: data JPEG a PNG se do PDF přenesou tak, jak jsou, ostatní převede {@see flatten()}.
 * Převodník importu {@see \MyInvoice\Service\Import\ImageToPdfConverter} se nehodí: zmenšuje pro AI vytěžení a na tisk by drobný text nestačil.
 */
final class RasterPdfWriter
{
    /** Kolik pixelů zůstane po převodu; strana A4 v 300 bodech na palec se vejde celá, dlouhá účtenka také. */
    public const PIXELS = 9_000_000;
    private const QUALITY = 80;
    private const LONG_EDGE = 841.89;
    /** Víc částí PNG skutečný obrázek nemá; každá zabírá paměť. */
    private const MAX_PNG_CHUNKS = 100_000;
    private const PALETTE_BYTES = 768;

    /**
     * @param array<int|string,mixed> $info výsledek getimagesize()
     * @return ?array{width:int, height:int, rotate:int, image:string, data:list<array{0:string,1:int,2:int}>} podklad pro {@see save()}; null = tuto variantu formátu přímo vložit nejde
     */
    public static function describe(string $source, array $info, ImageStructure $structure): ?array
    {
        return match ($info[2]) {
            IMAGETYPE_JPEG => self::jpeg($source, $info, $structure),
            IMAGETYPE_PNG  => self::png($source, $structure),
            default        => null,
        };
    }

    /**
     * Otočení strany podle EXIF. Zrcadlí se uložený obraz a teprve potom se strana otočí.
     *
     * @return array{rotate:int, mirror:bool}
     */
    private static function turn(ImageStructure $structure): array
    {
        [$rotate, $mirror] = [2 => [0, true], 3 => [180, false], 4 => [180, true], 5 => [270, true], 6 => [90, false], 7 => [90, true], 8 => [270, false]][$structure->orientation] ?? [0, false];
        return ['rotate' => $rotate, 'mirror' => $mirror];
    }

    /**
     * Obrázek na bílém pozadí jako JPEG v souboru $file, nejvýš {@see PIXELS} pixelů.
     *
     * @return array{width:int, height:int, rotate:int, mirror:bool, image:string, data:list<array{0:string,1:int,2:int}>}
     */
    public static function flatten(\GdImage $image, string $file, ImageStructure $structure): array
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = min(1.0, sqrt(self::PIXELS / ($width * $height)));
        [$w, $h] = [max(1, (int) ($width * $scale)), max(1, (int) ($height * $scale))];
        $page = imagecreatetruecolor($w, $h);
        imagefilledrectangle($page, 0, 0, $w, $h, 0xFFFFFF);
        imagecopyresampled($page, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        imagejpeg($page, null, self::QUALITY);
        $bytes = (string) ob_get_clean();
        if ($bytes === '' || @file_put_contents($file, $bytes) !== strlen($bytes)) {
            throw DocumentMergeException::failed('Dočasný soubor obrázku nelze uložit.');
        }
        return ['width' => $w, 'height' => $h, ...self::turn($structure), 'image' => '/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode', 'data' => [[$file, 0, strlen($bytes)]]];
    }

    /**
     * @param array<int|string,mixed> $info
     * @return ?array<string,mixed>
     */
    private static function jpeg(string $source, array $info, ImageStructure $structure): ?array
    {
        $space = [1 => '/DeviceGray', 3 => '/DeviceRGB', 4 => '/DeviceCMYK'][$info['channels'] ?? 3] ?? null;
        if ($space === null || ($info['bits'] ?? 8) !== 8 || !$structure->standard) {
            return null;
        }
        // Programy Adobe ukládají CMYK v JPEG obráceně.
        $inverted = $space === '/DeviceCMYK' && $structure->adobe;
        return ['width' => $info[0], 'height' => $info[1], ...self::turn($structure), 'image' => "/ColorSpace{$space}/BitsPerComponent 8/Filter/DCTDecode"
            . ($inverted ? '/Decode[1 0 1 0 1 0 1 0]' : ''), 'data' => [[$source, 0, $structure->end ?? (int) filesize($source)]]];
    }

    /** @return ?array<string,mixed> */
    private static function png(string $source, ImageStructure $structure): ?array
    {
        $file = fopen($source, 'rb');
        if ($file === false) {
            return null;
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
                    return null;
                }
                if ($chunk['type'] === 'IHDR' && $length === 13) {
                    $header = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', (string) fread($file, 13));
                } elseif ($chunk['type'] === 'PLTE' && $length > 0) {
                    $palette = (string) fread($file, $length);
                } elseif ($chunk['type'] === 'tRNS') {
                    return null;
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
            return null;
        }
        $space = match ($header['color']) {
            0       => '/DeviceGray',
            2       => '/DeviceRGB',
            default => '[/Indexed/DeviceRGB ' . (intdiv(strlen($palette), 3) - 1) . '<' . bin2hex($palette) . '>]',
        };
        return ['width' => $header['width'], 'height' => $header['height'], ...self::turn($structure), 'image' => "/ColorSpace{$space}/BitsPerComponent {$header['depth']}/Filter/FlateDecode"
            . "/DecodeParms<</Predictor 15/Colors {$colors}/BitsPerComponent {$header['depth']}/Columns {$header['width']}>>", 'data' => $data];
    }

    /**
     * @param list<array{width:int, height:int, rotate:int, image:string, data:list<array{0:string,1:int,2:int}>, mirror?:bool, points?:?array{0:float,1:float}}> $pages
     *        `data` = části souborů [cesta, začátek, délka], `points` = velikost strany, bez ní se obrázek vejde na A4
     */
    public static function save(array $pages, string $target): void
    {
        $file = fopen($target, 'wb');
        if ($file === false) {
            throw DocumentMergeException::failed('Dočasný soubor obrázku nelze uložit.');
        }
        $position = 0;
        $offsets = [];
        $write = static function (string $bytes) use ($file, &$position): void {
            if (@fwrite($file, $bytes) !== strlen($bytes)) {
                throw DocumentMergeException::failed('Dočasný soubor obrázku nelze uložit.');
            }
            $position += strlen($bytes);
        };
        $begin = static function (int $number) use ($write, &$offsets, &$position): void {
            $offsets[$number] = $position;
            $write($number . " 0 obj\n");
        };
        try {
            $write("%PDF-1.5\n%\xE2\xE3\xCF\xD3\n");
            $begin(1);
            $write("<</Type/Catalog/Pages 2 0 R>>\nendobj\n");
            $begin(2);
            $write('<</Type/Pages/Kids[' . implode(' ', array_map(static fn (int $i): string => (3 + 3 * $i) . ' 0 R', array_keys($pages))) . ']/Count ' . count($pages) . ">>\nendobj\n");
            foreach ($pages as $i => $page) {
                $number = 3 + 3 * $i;
                $scale = self::LONG_EDGE / max($page['width'], $page['height']);
                [$w, $h] = $page['points'] ?? [$page['width'] * $scale, $page['height'] * $scale];
                [$w, $h] = [sprintf('%.2F', max(1, $w)), sprintf('%.2F', max(1, $h))];
                $begin($number);
                $write("<</Type/Page/Parent 2 0 R/MediaBox[0 0 {$w} {$h}]/Rotate {$page['rotate']}/Resources<</XObject<</I " . ($number + 2) . ' 0 R>>>>/Contents ' . ($number + 1) . " 0 R>>\nendobj\n");
                $contents = ($page['mirror'] ?? false) ? "q -{$w} 0 0 {$h} {$w} 0 cm /I Do Q" : "q {$w} 0 0 {$h} 0 0 cm /I Do Q";
                $begin($number + 1);
                $write('<</Length ' . strlen($contents) . ">>\nstream\n{$contents}\nendstream\nendobj\n");
                $begin($number + 2);
                $write("<</Type/XObject/Subtype/Image/Width {$page['width']}/Height {$page['height']}{$page['image']}/Length " . array_sum(array_column($page['data'], 2)) . ">>\nstream\n");
                foreach ($page['data'] as [$path, $offset, $bytes]) {
                    $source = fopen($path, 'rb');
                    if ($source === false || @stream_copy_to_stream($source, $file, $bytes, $offset) !== $bytes) {
                        throw DocumentMergeException::failed('Dočasný soubor obrázku nelze uložit.');
                    }
                    $position += $bytes;
                    fclose($source);
                }
                $write("\nendstream\nendobj\n");
            }
            $start = $position;
            $write("xref\n0 " . (count($offsets) + 1) . "\n0000000000 65535 f \n");
            foreach ($offsets as $offset) {
                $write(sprintf("%010d 00000 n \n", $offset));
            }
            $write('trailer' . "\n<</Size " . (count($offsets) + 1) . "/Root 1 0 R>>\nstartxref\n{$start}\n%%EOF\n");
        } finally {
            fclose($file);
        }
    }
}
