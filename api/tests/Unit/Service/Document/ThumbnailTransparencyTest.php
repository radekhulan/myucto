<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Document;

use MyInvoice\Service\Document\ThumbnailGenerator;
use MyInvoice\Tests\Support\TransparentImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Náhled je JPEG bez průhlednosti: průhledná místa musí být bílá cestou přes Imagick i přes GD. */
final class ThumbnailTransparencyTest extends TestCase
{
    use TransparentImages;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/thumb_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function transparentImages(): iterable
    {
        foreach (['viaImagick', 'viaGd'] as $method) {
            foreach (['png', 'paletové png', 'webp', 'gif', 'png s průhlednou barvou', 'šedé png 1', 'šedé png 8'] as $format) {
                yield "{$method}, {$format}, malý" => [$method, $format, 300];
                yield "{$method}, {$format}, zmenšený" => [$method, $format, 1200];
            }
        }
    }

    #[DataProvider('transparentImages')]
    public function testTransparentPixelsAreOnWhiteBackground(string $method, string $format, int $width): void
    {
        [$bytes, $expected] = match ($format) {
            'png s průhlednou barvou' => [self::transparentColorPng($width), [[0.25, 0xFFFFFF], [0.75, 0x0000FF]]],
            'šedé png 1' => [self::transparentGrayscalePng($width, 1), [[0.25, 0xFFFFFF], [0.75, 0xFFFFFF]]],
            'šedé png 8' => [self::transparentGrayscalePng($width, 8), [[0.25, 0xFFFFFF], [0.75, 0x7F7F7F]]],
            default => [self::transparentImage($width, $format), [[1 / 6, 0xFFFFFF], [0.5, $format === 'gif' ? 0xFF0000 : 0xFF8080], [5 / 6, 0x0000FF]]],
        };
        $image = imagecreatefromstring($this->thumbnail($method, $bytes));
        self::assertInstanceOf(\GdImage::class, $image);
        foreach ($expected as [$position, $color]) {
            $actual = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) * $position), intdiv(imagesy($image), 2)));
            foreach (['red' => 16, 'green' => 8, 'blue' => 0] as $channel => $shift) {
                self::assertEqualsWithDelta($color >> $shift & 0xFF, $actual[$channel], 6, "Kanál {$channel} na pozici {$position}.");
            }
        }
    }

    /** Neprůhledný obrázek má stejný náhled, ať alfa kanál má, nebo nemá. */
    #[DataProvider('methods')]
    public function testOpaqueThumbnailIsUnchanged(string $method): void
    {
        $image = imagecreatetruecolor(1200, 200);
        for ($x = 0; $x < 1200; $x += 100) {
            imagefilledrectangle($image, $x, 0, $x + 99, 199, imagecolorallocate($image, $x % 256, 255 - $x % 256, 90));
        }
        ob_start();
        imagepng($image);
        $plain = (string) ob_get_clean();
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $alpha = (string) ob_get_clean();
        self::assertSame([2, 6], [ord($plain[25]), ord($alpha[25])], 'PNG bez alfa kanálu a s ním.');
        self::assertSame($this->thumbnail($method, $plain), $this->thumbnail($method, $alpha));

        if ($method === 'viaGd') {
            // Zmenšení bez jakéhokoli zásahu do barev.
            $expected = imagecreatetruecolor(480, 80);
            imagecopyresampled($expected, imagecreatefromstring($plain), 0, 0, 0, 0, 480, 80, 1200, 200);
            ob_start();
            imagejpeg($expected, null, 82);
            self::assertSame(ob_get_clean(), $this->thumbnail($method, $plain));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function methods(): iterable
    {
        yield 'Imagick' => ['viaImagick'];
        yield 'GD' => ['viaGd'];
    }

    private function thumbnail(string $method, string $bytes): string
    {
        if ($method === 'viaImagick' && !class_exists(\Imagick::class)) {
            self::markTestSkipped('Imagick není k dispozici.');
        }
        file_put_contents($this->dir . '/zdroj', $bytes);
        $arguments = $method === 'viaImagick' ? ['image', $this->dir . '/nahled.jpg'] : [$this->dir . '/nahled.jpg'];
        self::assertTrue((new \ReflectionMethod(ThumbnailGenerator::class, $method))->invoke(new ThumbnailGenerator(), $this->dir . '/zdroj', ...$arguments));
        return (string) file_get_contents($this->dir . '/nahled.jpg');
    }
}
