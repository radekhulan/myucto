<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\ImageToPdfConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

/** Převod musí zachovat geometrii vykresleného obrázku, ne jen rozměry PDF stránky. */
final class ImageToPdfConverterTest extends TestCase
{
    /** Syntetický HEIC s alfa kanálem, vyrobený z obrázku transparentImage(192, 'png') výšky 128 px. */
    private const TRANSPARENT_HEIC = 'AAAAHGZ0eXBoZWljAAAAAG1pZjFoZWljbWlhZgAAAjFtZXRhAAAAAAAAACFoZGxyAAAAAAAAAABwaWN0AAAAAAAAAAAAAAAAAAAAADRpbG9jAAAAAERAAAIAAQAAAAACVQ'
        . 'ABAAAAAAAAAMwAAgAAAAADIQABAAAAAAAAAKwAAAA4aWluZgAAAAAAAgAAABVpbmZlAgAAAAABAABodmMxAAAAABVpbmZlAgAAAAACAABodmMxAAAAAA5waXRtAAAAAAAB'
        . 'AAABcGlwcnAAAAFLaXBjbwAAAHdodmNDAQNwAAAAAAAAAAAAHvAA/P34+AAADwNgAAEAGEABDAH//wNwAAADAJAAAAMAAAMAHroCQGEAAQAqQgEBA3AAAAMAkAAAAwAAAw'
        . 'AeoBggIFlupJKa5uAhoMCAAAAMgAAAAwCEYgABAAdEAcFysCJAAAAAFGlzcGUAAAAAAAAAwAAAAIAAAAAQcGl4aQAAAAADCAgIAAAAc2h2Y0MBBAgAAAAAAAAAAAAe8AD8'
        . '/Pj4AAAPA2AAAQAXQAEMAf//BAgAAAMAn/gAAAMAAB66AkBhAAEAJ0IBAQQIAAADAJ/4AAADAAAewGCAgWW6kkprmwIAAAMAMgAAAwACEGIAAQAHRAHBcrAiQAAAAA5waX'
        . 'hpAAAAAAEIAAAAJ2F1eEMAAAAAdXJuOm1wZWc6aGV2YzoyMDE1OmF1eGlkOjEAAAAAHWlwbWEAAAAAAAAAAgABA4ECAwACBIQCBYYAAAAaaXJlZgAAAAAAAAAOYXV4bAAC'
        . 'AAEAAQAAAYBtZGF0AAAAyCgBrxOA5shoU///uuOnlGGgeZNW/IZTv/p1zw/TxgUBfonwkasDI//599iH+FQ7/9aCbh2X/qn5FWbuJuuSPI/HhCted303N97e8oK3sYTINS'
        . 'rgKzdrWbt4F2W0Scji9X8woAIWUBf4U544i4icWjCxWtXQAjmr+3BKF8ANKdLVCAETgAzEvM7gHanSYP7xx4cOwn1/2wSG58AAEInrofbZevvzDNHJN5X/um2pzNxAvUmB'
        . '4Swv3/S9PLbm7n0mtsGrjef/g6F7AAAAqCgBrifD9Cn//91x2X9oVVv3iWtuv/5lRh2Tr9leUmR/0IODHURTfT+phcaxdwcd+K0lh0LmA9Dkgrv1bfgCo3cbOCltpDZl6c'
        . 'KrpR6FtMbmABnGxqdzbVZ/ToERavKZgApARqDgLoD8Tb80kOq1f/mVocc5qo2IDOdJBdviLcefKHIxp/rJsmUG+Sp260iCqfuaTZRnC+1qIyDoU80Ccm/ejsZMfe9WaA==';

    private string $root;
    private string|false $previous;

    protected function setUp(): void
    {
        $this->previous = getenv('MYINVOICE_DATA_DIR');
        $this->root = sys_get_temp_dir() . '/image-to-pdf-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
        putenv('MYINVOICE_DATA_DIR=' . $this->root);
    }

    protected function tearDown(): void
    {
        if ($this->previous === false) putenv('MYINVOICE_DATA_DIR');
        else putenv('MYINVOICE_DATA_DIR=' . $this->previous);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->root);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function images(): iterable
    {
        foreach (['png', 'jpeg'] as $format) {
            yield 'dlouhý portrét ' . $format => [1206, 4499, $format];
            yield 'panorama ' . $format => [4499, 1206, $format];
            yield 'čtverec ' . $format => [2000, 2000, $format];
            yield 'malý obrázek ' . $format => [320, 200, $format];
        }
    }

    #[DataProvider('images')]
    public function testImageFillsOnePageWithoutDistortion(int $width, int $height, string $format): void
    {
        $pdf = (new ImageToPdfConverter())->convert(self::image($width, $height, $format), 'image/' . $format);
        $this->assertGeometry($pdf, $width, $height);
    }

    public function testJpegOrientationIsAppliedBeforePageSizing(): void
    {
        // Syntetický EXIF Orientation=6 (90° po směru hodin); TIFF má jediný IFD záznam.
        $tiff = 'II' . pack('vVv', 42, 8, 1) . pack('vvVvvV', 0x0112, 3, 1, 6, 0, 0);
        $exif = "Exif\0\0" . $tiff;
        $jpeg = self::image(320, 200, 'jpeg');
        $jpeg = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

        $pdf = (new ImageToPdfConverter())->convert($jpeg, 'image/jpeg');
        $this->assertGeometry($pdf, 200, 320);
    }

    /** @return iterable<string, array{int, string}> */
    public static function transparentImages(): iterable
    {
        foreach (['png', 'paletové png', 'webp', 'gif'] as $format) {
            yield $format . ' nezmenšený' => [800, $format];
            yield $format . ' na hranici' => [1600, $format];
            yield $format . ' zmenšený' => [2000, $format];
        }
    }

    /** JPEG v PDF nemá průhlednost: podklad musí být bílý bez ohledu na velikost obrázku. */
    #[DataProvider('transparentImages')]
    public function testTransparentPixelsAreOnWhiteBackground(int $width, string $format): void
    {
        $pdf = (new ImageToPdfConverter())->convert(self::transparentImage($width, $format), 'image/' . ($format === 'paletové png' ? 'png' : $format));
        $this->assertGeometry($pdf, $width, 200);
        // Pruhy zleva: průhledný, poloprůhledná červená (GIF poloprůhlednost nemá), neprůhledná modrá.
        self::assertColor([255, 255, 255], $pdf, 1 / 6);
        self::assertColor($format === 'gif' ? [255, 0, 0] : [255, 128, 128], $pdf, 3 / 6);
        self::assertColor([0, 0, 255], $pdf, 5 / 6);
    }

    /** PNG bez alfa kanálu může mít jednu barvu označenou jako průhlednou. */
    #[DataProvider('widths')]
    public function testTransparentColorOfTruecolorPngIsOnWhiteBackground(int $width): void
    {
        $image = imagecreatetruecolor($width, 200);
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, 199, imagecolorallocate($image, 0, 0, 255));
        imagecolortransparent($image, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        $pdf = (new ImageToPdfConverter())->convert((string) ob_get_clean(), 'image/png');
        self::assertColor([255, 255, 255], $pdf, 0.25);
        self::assertColor([0, 0, 255], $pdf, 0.75);
    }

    /** Paleta s jedinou, a to jen poloprůhlednou barvou. */
    #[DataProvider('widths')]
    public function testSemitransparentPaletteIsOnWhiteBackground(int $width): void
    {
        $image = imagecreate($width, 200);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, $width - 1, 199, imagecolorallocatealpha($image, 255, 0, 0, 64));
        ob_start();
        imagepng($image);
        $pdf = (new ImageToPdfConverter())->convert((string) ob_get_clean(), 'image/png');
        self::assertColor([255, 128, 128], $pdf, 0.5);
    }

    /** @return iterable<string, array{int}> */
    public static function widths(): iterable
    {
        yield 'nezmenšený' => [800];
        yield 'zmenšený' => [2000];
    }

    /** Šedé PNG s jednou průhlednou barvou načte GD jako paletu, ale bez alfy u průhledné barvy. */
    #[DataProvider('grayscaleImages')]
    public function testTransparentColorOfGrayscalePngIsOnWhiteBackground(int $width, int $bits): void
    {
        // Levá polovina průhledná černá, pravá neprůhledná střední šedá.
        $white = (1 << $bits) - 1;
        $gray = $bits === 1 ? $white : intdiv($white, 2);
        $row = '';
        for ($x = 0; $x < $width; $x++) {
            $row .= sprintf('%0' . $bits . 'b', $x < intdiv($width, 2) ? 0 : $gray);
        }
        $row = "\0" . implode('', array_map(static fn (string $byte): string => chr((int) bindec(str_pad($byte, 8, '0'))), str_split($row, 8)));
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, 200, $bits, 0, 0, 0, 0))
            . $chunk('tRNS', pack('n', 0)) . $chunk('IDAT', (string) gzcompress(str_repeat($row, 200))) . $chunk('IEND', '');

        $pdf = (new ImageToPdfConverter())->convert($png, 'image/png');
        self::assertColor([255, 255, 255], $pdf, 0.25);
        $expected = $bits === 1 ? 255 : (int) round(255 * $gray / $white);
        self::assertColor([$expected, $expected, $expected], $pdf, 0.75);
    }

    /** @return iterable<string, array{int, int}> */
    public static function grayscaleImages(): iterable
    {
        foreach ([1, 4, 8, 16] as $bits) {
            yield "{$bits} bitů, nezmenšený" => [800, $bits];
            yield "{$bits} bitů, zmenšený" => [2000, $bits];
        }
    }

    /** HEIC jde přes Imagick, který by průhlednost do JPEG také uložil jako černou. */
    public function testTransparentHeicIsOnWhiteBackground(): void
    {
        if (!(new ImageToPdfConverter())->isSupportedImage('image/heic')) {
            self::markTestSkipped('Imagick bez podpory HEIC.');
        }
        // 192 × 128 px: třetina průhledná černá, třetina poloprůhledná červená, třetina neprůhledná modrá.
        $heic = (string) base64_decode(self::TRANSPARENT_HEIC, true);
        try {
            // Imagick HEIC hlásí i bez dekodéru HEVC (libheif ho má jako samostatný modul).
            $source = new \Imagick();
            $source->readImageBlob($heic);
        } catch (\ImagickException $e) {
            self::markTestSkipped('V systému chybí dekodér HEIC: ' . $e->getMessage());
        }
        self::assertTrue((bool) $source->getImageAlphaChannel(), 'Vzorek musí mít průhlednost.');

        $pdf = (new ImageToPdfConverter())->convert($heic, 'image/heic');
        $this->assertGeometry($pdf, 192, 128);
        self::assertColor([255, 255, 255], $pdf, 1 / 6);
        self::assertColor([255, 128, 128], $pdf, 3 / 6);
        self::assertColor([0, 0, 255], $pdf, 5 / 6);
    }

    /** Podklad se pokládá po pruzích: průhledný sloupec musí být bílý v každém řádku, i v posledním neúplném pruhu. */
    #[DataProvider('heights')]
    public function testEveryRowIsOnWhiteBackground(int $height): void
    {
        $image = imagecreatetruecolor(40, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 39, $height - 1, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $result = imagecreatefromstring(self::embeddedJpeg((new ImageToPdfConverter())->convert((string) ob_get_clean(), 'image/png')));
        self::assertSame($height, imagesy($result));
        for ($y = 0; $y < $height; $y++) {
            self::assertSame([0xFFFFFF, 0xFFFFFF], [imagecolorat($result, 0, $y), imagecolorat($result, 39, $y)], "Řádek {$y}.");
        }
    }

    /** @return iterable<string, array{int}> */
    public static function heights(): iterable
    {
        yield 'nižší než pruh' => [10];
        yield 'celé pruhy' => [128];
        yield 'neúplný poslední pruh' => [150];
    }

    /** JPEG neprůhledného obrázku je stejný jako přímo z originálu. */
    #[DataProvider('opaqueImages')]
    public function testOpaqueImageIsEncodedUnchanged(string $format, int $width): void
    {
        $source = self::image($width, 200, $format === 'jpeg' ? 'jpeg' : 'png');
        if ($format !== 'jpeg' && $format !== 'png') {
            $image = imagecreatefromstring($source);
            if ($format === 'palette') {
                imagetruecolortopalette($image, false, 32);
            }
            ob_start();
            match ($format) {
                'webp' => imagewebp($image, null, 90),
                'gif' => imagegif($image),
                'bmp' => imagebmp($image),
                'palette' => imagepng($image),
            };
            $source = (string) ob_get_clean();
        }
        $image = imagecreatefromstring($source);
        if ($format === 'palette' || $format === 'gif') {
            self::assertFalse(imageistruecolor($image));
        }
        if ($width > 1600) {
            $resized = imagecreatetruecolor(1600, (int) round(200 * 1600 / $width));
            imagecopyresampled($resized, $image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, 200);
            $image = $resized;
        }
        ob_start();
        imagejpeg($image, null, 72);
        self::assertSame((string) ob_get_clean(), self::embeddedJpeg((new ImageToPdfConverter())->convert($source, 'image/' . ($format === 'palette' ? 'png' : $format))));
    }

    /** @return iterable<string, array{string, int}> */
    public static function opaqueImages(): iterable
    {
        foreach (['jpeg', 'png', 'palette', 'webp', 'gif', 'bmp'] as $format) {
            yield $format . ' nezmenšený' => [$format, 320];
            yield $format . ' zmenšený' => [$format, 2000];
        }
    }

    private static function embeddedJpeg(string $pdf): string
    {
        $images = array_values((new Parser())->parseContent($pdf)->getObjectsByType('XObject', 'Image'));
        self::assertCount(1, $images);
        return (string) $images[0]->getContent();
    }

    /** @param array{int, int, int} $expected barva s tolerancí na ztrátovou kompresi */
    private static function assertColor(array $expected, string $pdf, float $position): void
    {
        $image = imagecreatefromstring(self::embeddedJpeg($pdf));
        self::assertInstanceOf(\GdImage::class, $image);
        $color = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) * $position), intdiv(imagesy($image), 2)));
        foreach (['red', 'green', 'blue'] as $i => $channel) {
            self::assertEqualsWithDelta($expected[$i], $color[$channel], 6, "Kanál {$channel} na pozici {$position}.");
        }
    }

    private static function transparentImage(int $width, string $format): string
    {
        $truecolor = in_array($format, ['png', 'webp'], true);
        $image = $truecolor ? imagecreatetruecolor($width, 200) : imagecreate($width, 200);
        if ($truecolor) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        // Průhledná barva je černá: bez podkladu by v JPEG zůstala vidět.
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

    private function assertGeometry(string $pdf, int $width, int $height): void
    {
        self::assertStringStartsWith('%PDF-', $pdf);
        $document = (new Parser())->parseContent($pdf);
        $pages = $document->getPages();
        self::assertCount(1, $pages, 'Obrázek musí zůstat na jedné stránce.');
        $box = $pages[0]->getDetails()['MediaBox'];
        $pageWidth = (float) $box[2] - (float) $box[0];
        $pageHeight = (float) $box[3] - (float) $box[1];

        $images = $document->getObjectsByType('XObject', 'Image');
        self::assertCount(1, $images);
        $image = array_values($images)[0]->getDetails();
        $scale = min(1.0, 1600 / max($width, $height));
        $expectedWidth = (int) round($width * $scale);
        $expectedHeight = (int) round($height * $scale);
        self::assertSame($expectedWidth, (int) $image['Width']);
        self::assertSame($expectedHeight, (int) $image['Height']);

        // Čteme skutečnou transformaci vykreslení XObjectu z rozbaleného streamu.
        // Kontrola samotného MediaBoxu dřívější čtvercové zmáčknutí nezachytila.
        $number = '(-?\d+(?:\.\d+)?)';
        $pattern = '/q\s+' . $number . '\s+0\s+0\s+' . $number . '\s+' . $number . '\s+' . $number
            . '\s+cm\s+\/\w+\s+Do\s+Q/';
        $content = $pages[0]->get('Contents')->getContent();
        self::assertIsString($content);
        self::assertSame(1, preg_match_all($pattern, $content, $matches, PREG_SET_ORDER));
        [, $drawWidth, $drawHeight, $left, $bottom] = $matches[0];
        $drawWidth = (float) $drawWidth;
        $drawHeight = (float) $drawHeight;
        self::assertEqualsWithDelta(0.0, (float) $left, 0.03);
        self::assertEqualsWithDelta(0.0, (float) $bottom, 0.03);
        self::assertEqualsWithDelta($pageWidth, $drawWidth, 0.03);
        self::assertEqualsWithDelta($pageHeight, $drawHeight, 0.03);
        $ratio = $expectedWidth / $expectedHeight;
        self::assertEqualsWithDelta($ratio, $drawWidth / $drawHeight, $ratio * 0.001);
        self::assertEqualsWithDelta(297 * 72 / 25.4, max($pageWidth, $pageHeight), 0.03);
    }

    private static function image(int $width, int $height, string $format): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $size = max(20, (int) (min($width, $height) / 5));
        foreach ([[0, 0, 220, 30, 30], [$width - $size, 0, 30, 160, 30],
            [0, $height - $size, 30, 30, 220], [$width - $size, $height - $size, 220, 160, 30]] as $corner) {
            [$x, $y, $r, $g, $b] = $corner;
            imagefilledrectangle($image, $x, $y, $x + $size - 1, $y + $size - 1, imagecolorallocate($image, $r, $g, $b));
        }
        imagestring($image, 5, 5, $size + 5, 'TEST ' . $width . 'x' . $height, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        if ($format === 'png') imagepng($image);
        else imagejpeg($image, null, 95);
        return (string) ob_get_clean();
    }
}
