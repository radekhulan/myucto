<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use MyInvoice\Support\Imaging\ImagickGuard;

/**
 * Obrázky, které GD neumí nebo by se mu nevešly do paměti, jako PDF: TIFF se všemi stranami, HEIC
 * a velké bitmapy. Imagick je volitelný (na Windows často chybí).
 *
 * Každá strana se zpracuje zvlášť, takže počet stran neomezuje paměť. Černobílý sken zůstává
 * v plném rozlišení bez ztráty, ostatní se uloží jako JPEG.
 */
final class ImagickPdfWriter
{
    private const QUALITY = 80;
    private const MAX_PAGES = 1000;
    /** Rozlišení, podle kterého se ještě určí velikost strany; mimo rozsah bývá údaj nesmyslný. */
    private const DPI = [50, 2400];
    private const MAX_POINTS = 14_400;
    /** Nízké rozlišení uvádějí programy i tam, kde ho neznají; věří se mu jen u strany do A3 (body). */
    private const LOW_DPI = 100;
    private const LOW_DPI_POINTS = 1200;
    /** Časový limit Imagicku pro řadu 6 v sekundách, viz {@see guarded()}. */
    private const LEGACY_TIMEOUT = 315_360_000;

    private readonly bool $available;

    public function __construct(?bool $available = null)
    {
        $this->available = ($available ?? true) && class_exists(\Imagick::class);
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    /**
     * @param string $coder formát podle {@see ImagickGuard::rasterCoder()}
     * @param \Closure():string $tempFile
     * @param \Closure():void $tick
     */
    public function write(string $source, string $coder, string $target, float $seconds, int $maxBytes, \Closure $tempFile, \Closure $tick): MergeSource
    {
        $deadline = microtime(true) + $seconds;
        if (!$this->available) {
            return MergeSource::skipped(MergeSource::UNSUPPORTED_TYPE);
        }
        try {
            $sizes = $coder === 'tiff' ? self::guarded(static fn (): array => self::sizes($coder . ':' . $source)) : [null];
        } catch (\ImagickException) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        if (count($sizes) > self::MAX_PAGES) {
            return MergeSource::skipped(MergeSource::TOO_LARGE);
        }
        $pages = [];
        $missing = [];
        $structure = $coder === 'tiff' ? TiffStructure::of($source) : null;
        $reason = MergeSource::DAMAGED;
        $bytes = 0;
        foreach ($sizes as $n => $size) {
            $tick();
            if (microtime(true) >= $deadline) {
                return MergeSource::skipped(MergeSource::TOO_LARGE);
            }
            $file = $tempFile();
            try {
                $page = self::guarded(static fn (): ?array => self::page($coder . ':' . $source . '[' . $n . ']', $size, $file));
            } catch (\ImagickException) {
                $missing[] = 'strana ' . ($n + 1) . ', kterou nejde přečíst';
                continue;
            }
            if ($page === null) {
                $missing[] = 'strana ' . ($n + 1) . ', která je příliš velká';
                $reason = MergeSource::TOO_LARGE;
                continue;
            }
            clearstatcache(true, $file);
            $bytes += (int) filesize($file);
            if ($bytes > $maxBytes) {
                return MergeSource::skipped(MergeSource::TOO_LARGE);
            }
            $pages[] = $page;
            if (in_array($n, $structure->cut ?? [], true)) {
                $missing[] = 'část strany ' . ($n + 1) . ', soubor není celý';
            }
        }
        if ($structure !== null && !$structure->complete) {
            $missing[] = 'další strany, soubor není celý';
        }
        if ($pages === []) {
            return MergeSource::skipped($reason);
        }
        RasterPdfWriter::save($pages, $target);
        return MergeSource::copy($target, count($pages), missing: $missing);
    }

    /**
     * Lhůtu souboru hlídá {@see write()} mezi stranami. Limit Imagicku je pojistka jedné strany a nesmí se zkracovat
     * podle zbývajícího času. V řadě 6 ho použít nejde: měří se od začátku procesu (6.9.12) nebo jeho překročení
     * ukončí celé PHP bez výjimky (6.9.11). Velikost strany tam omezuje jen strop pixelů.
     *
     * @template T
     * @param \Closure():T $work
     * @return T
     */
    private static function guarded(\Closure $work): mixed
    {
        return ImagickGuard::withLimits(static function () use ($work): mixed {
            // TIFF se čte po jedné straně, do délky seznamu se ale počítá i její pořadí. Původní hodnotu vrátí withLimits().
            if (defined('Imagick::RESOURCETYPE_LISTLENGTH')) {
                \Imagick::setResourceLimit((int) constant('Imagick::RESOURCETYPE_LISTLENGTH'), self::MAX_PAGES + 2);
            }
            return $work();
        }, self::timeout((int) \Imagick::getVersion()['versionNumber']));
    }

    private static function timeout(int $version): int
    {
        return $version >= 0x700 ? ImagickGuard::TIMEOUT : self::LEGACY_TIMEOUT;
    }

    /** @return list<array{0:int,1:int}> rozměry všech stran bez dekódování */
    private static function sizes(string $spec): array
    {
        $probe = new \Imagick();
        try {
            $probe->pingImage($spec);
            $sizes = [];
            foreach ($probe as $page) {
                $sizes[] = [$page->getImageWidth(), $page->getImageHeight()];
            }
            return $sizes;
        } finally {
            $probe->clear();
        }
    }

    /**
     * @param ?array{0:int,1:int} $size
     * @return ?array{width:int, height:int, rotate:int, image:string, data:list<array{0:string,1:int,2:int}>, points:?array{0:float,1:float}} null = příliš velká
     */
    private static function page(string $spec, ?array $size, string $file): ?array
    {
        $size ??= ImagickGuard::ping($spec);
        if ($size === null || !ImagickGuard::withinPixelLimit(...$size)) {
            return null;
        }
        $image = new \Imagick($spec);
        try {
            self::orient($image);
            $points = self::points($image);
            $scan = $image->getImageType() === \Imagick::IMGTYPE_BILEVEL && !$image->getImageAlphaChannel();
            if ($scan) {
                $image->setImageFormat('png');
                foreach (['png:bit-depth' => '1', 'png:color-type' => '0', 'png:compression-level' => '3', 'png:exclude-chunks' => 'all'] as $option => $value) {
                    $image->setOption($option, $value);
                }
                $image->setInterlaceScheme(\Imagick::INTERLACE_NO);
            } else {
                $image->setImageBackgroundColor('white');
                $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
                [$width, $height] = [$image->getImageWidth(), $image->getImageHeight()];
                if ($width * $height > RasterPdfWriter::PIXELS) {
                    $scale = sqrt(RasterPdfWriter::PIXELS / ($width * $height));
                    $image->thumbnailImage(max(1, (int) ($width * $scale)), max(1, (int) ($height * $scale)));
                }
                $image->setImageFormat('jpeg');
                $image->setImageCompression(\Imagick::COMPRESSION_JPEG);
                $image->setImageCompressionQuality(self::QUALITY);
            }
            $image->stripImage();
            $bytes = $image->getImageBlob();
        } finally {
            $image->clear();
        }
        // Zápis zvlášť: plný disk není vada obrázku.
        if (@file_put_contents($file, $bytes) !== strlen($bytes)) {
            throw DocumentMergeException::failed('Dočasný soubor obrázku nelze uložit.');
        }
        $info = getimagesize($file);
        $page = $info === false ? null : RasterPdfWriter::describe($file, $info, ImageStructure::of($file, $scan ? 'png' : 'jpeg'));
        return $page === null ? throw new \ImagickException('Převedenou stranu nejde přečíst.') : ['points' => $points] + $page;
    }

    /** Otočí obraz podle údaje v souboru; u stran na výšku prohodí i rozlišení. */
    private static function orient(\Imagick $image): void
    {
        $orientation = $image->getImageOrientation();
        match ($orientation) {
            2       => $image->flopImage(),
            3       => $image->rotateImage('white', 180),
            4       => $image->flipImage(),
            5       => $image->transposeImage(),
            6       => $image->rotateImage('white', 90),
            7       => $image->transverseImage(),
            8       => $image->rotateImage('white', 270),
            default => true,
        };
        if ($orientation >= 5) {
            ['x' => $x, 'y' => $y] = $image->getImageResolution();
            $image->setImageResolution($y, $x);
        }
        $image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
    }

    /** @return ?array{0:float,1:float} velikost strany v bodech podle rozlišení; null = soubor ho neuvádí */
    private static function points(\Imagick $image): ?array
    {
        ['x' => $x, 'y' => $y] = $image->getImageResolution();
        $unit = match ($image->getImageUnits()) {
            \Imagick::RESOLUTION_PIXELSPERINCH       => 1.0,
            \Imagick::RESOLUTION_PIXELSPERCENTIMETER => 2.54,
            default                                  => 0.0,
        };
        if (min($x, $y) * $unit < self::DPI[0] || max($x, $y) * $unit > self::DPI[1]) {
            return null;
        }
        $points = [$image->getImageWidth() / ($x * $unit) * 72, $image->getImageHeight() / ($y * $unit) * 72];
        $limit = min($x, $y) * $unit < self::LOW_DPI ? self::LOW_DPI_POINTS : self::MAX_POINTS;
        return max($points) > $limit || min($points) < 1 ? null : $points;
    }
}
