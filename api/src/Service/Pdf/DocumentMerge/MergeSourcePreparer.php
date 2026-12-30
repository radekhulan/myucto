<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use MyInvoice\Service\Import\ImageToPdfConverter;
use MyInvoice\Support\Imaging\ImagickGuard;
use MyInvoice\Support\PdfBytes;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;

/** Připraví soubor k vložení: rozpozná typ podle obsahu, obrázek převede na PDF a PDF zkontroluje. */
final class MergeSourcePreparer
{
    /** Bitmapa a její otočená kopie podle EXIF, 4 bajty na pixel. */
    private const IMAGE_BYTES_PER_PIXEL = 8;
    /** Převodník drží soubor i jeho kopie pro čtení EXIF. */
    private const IMAGE_COPIES = 5;
    private const IMAGE_RESERVE = 32 * 1024 * 1024;
    /** Delší hrana obrázku zmenšeného přes Imagick (px). */
    private const IMAGE_EDGE = 3200;
    private const SCAN_CHUNK = 1024 * 1024;
    private const SCAN_OVERLAP = 512;

    public function __construct(
        private readonly PopplerPdfConverter $converter,
        private readonly ImageToPdfConverter $images,
    ) {}

    /**
     * @param float $convertSeconds zbývající čas na převody Popplerem a dešifrování; sníží se o spotřebovaný
     * @param \Closure():string $tempFile založí dočasný soubor, který uklidí volající
     * @param \Closure():void $tick
     */
    public function prepare(string $path, DocumentMergeLimits $limits, float &$convertSeconds, \Closure $tempFile, \Closure $tick): MergeSource
    {
        $size = @filesize($path);
        $head = $size > 0 ? @file_get_contents($path, false, null, 0, 1024) : false;
        if ($head === false) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        if ($size > $limits->fileCost) {
            return MergeSource::skipped(MergeSource::TOO_LARGE);
        }
        if (!PdfBytes::isPdf($head)) {
            return $this->image($path, $head, $size, $limits, $tempFile);
        }
        [$signed, $rewrite] = self::scan($path);
        if (!$rewrite) {
            $source = $this->copy($path, $signed, $limits, $tempFile, $tick);
            if ($source !== null && in_array($source->reason, [null, MergeSource::TOO_LARGE], true)) {
                return $source;
            }
        }
        $timed = static function (\Closure $work) use (&$convertSeconds, $limits): mixed {
            $started = microtime(true);
            try {
                return $work(min($limits->convertFileSeconds, $convertSeconds));
            } finally {
                $convertSeconds -= microtime(true) - $started;
                gc_collect_cycles();
            }
        };
        $target = $tempFile();
        $reason = $timed(static fn (float $seconds): ?string => PdfRewriter::rewrite($path, $target, $seconds, $tick));
        $source = $reason === null ? $this->copy($target, $signed, $limits, $tempFile, $tick) : MergeSource::skipped($reason);
        if ($source !== null && $source->reason !== MergeSource::DAMAGED) {
            return $source;
        }
        // Poškozený soubor umí opravit Poppler, část údajů z formulářů ale při tom zahodí.
        $target = $tempFile();
        $converted = $timed(fn (float $seconds): bool => $this->converter->convert($path, $target, $seconds, $tick));
        $source = $converted ? $this->copy($target, $signed, $limits, $tempFile, $tick) : null;
        return match (true) {
            $source === null         => MergeSource::skipped(MergeSource::DAMAGED),
            $source->reason !== null => $source,
            default                  => $source->withMissing('soubor byl poškozený a před vložením se opravil, údaje z polí a poznámky nemusí být úplné'),
        };
    }

    /**
     * @param \Closure():string $tempFile
     * @param \Closure():void $tick
     * @return ?MergeSource null = FPDI tabulku odkazů nepřečte
     */
    private function copy(string $path, bool $signed, DocumentMergeLimits $limits, \Closure $tempFile, \Closure $tick): ?MergeSource
    {
        try {
            return PdfCopySource::prepare($path, $signed, $limits->fileCost, $tempFile, $tick);
        } catch (CrossReferenceException) {
            return null;
        } finally {
            // FPDI drží zdroj otevřený přes cyklické odkazy; u stovek souborů by došly popisovače.
            gc_collect_cycles();
        }
    }

    /** @return array{0:bool, 1:bool} [podepsané, FPDI ho samo úplně nepřečte: šifrované nebo hybridní]; soubor se čte po částech */
    private static function scan(string $path): array
    {
        $signed = $rewrite = false;
        $file = fopen($path, 'rb');
        $carry = '';
        while ($file !== false && !feof($file)) {
            $bytes = $carry . fread($file, self::SCAN_CHUNK);
            $signed = $signed || preg_match('~/ByteRange\s*\[\s*\d+\s+\d+\s+\d+\s+\d+\s*\]~', $bytes) === 1;
            $rewrite = $rewrite || preg_match('~/Encrypt\s*(?:<<|\d+\s+\d+\s+R)|/XRefStm\s+\d~', $bytes) === 1;
            $carry = substr($bytes, -self::SCAN_OVERLAP);
        }
        if ($file !== false) {
            fclose($file);
        }
        return [$signed, $rewrite];
    }

    /** @param \Closure():string $tempFile */
    private function image(string $path, string $head, int $size, DocumentMergeLimits $limits, \Closure $tempFile): MergeSource
    {
        $mime = $this->images->detectImageMime($head);
        if ($mime === null || !$this->images->isSupportedImage($mime)) {
            return MergeSource::skipped(MergeSource::UNSUPPORTED_TYPE);
        }
        // Rozměry z hlavičky, ještě před dekódováním: malý soubor může mít obří bitmapu.
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        $pixels = $info[0] * $info[1];
        $free = DocumentMergeLimits::freeMemory();
        $target = $tempFile();
        if ($pixels > $limits->imagePixels || ($free !== null && $pixels * self::IMAGE_BYTES_PER_PIXEL + $size * self::IMAGE_COPIES + self::IMAGE_RESERVE > $free)) {
            return RasterPdfWriter::write($path, $info, $target) || $this->shrink($path, $target, $tempFile)
                ? MergeSource::copy($target, 1) : MergeSource::skipped(MergeSource::TOO_LARGE);
        }
        try {
            $pdf = $this->images->convert((string) file_get_contents($path), $mime);
        } catch (\Exception) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        if (file_put_contents($target, $pdf) !== strlen($pdf)) {
            throw new \RuntimeException('Dočasný soubor obrázku nelze uložit.');
        }
        return MergeSource::copy($target, 1);
    }

    /**
     * Zmenšená kopie přes Imagick, který velkou bitmapu odkládá mimo paměť PHP.
     *
     * @param \Closure():string $tempFile
     */
    private function shrink(string $path, string $target, \Closure $tempFile): bool
    {
        $coder = class_exists(\Imagick::class) ? ImagickGuard::rasterCoder($path) : null;
        if ($coder === null) {
            return false;
        }
        try {
            $jpeg = $tempFile();
            $done = ImagickGuard::withLimits(static function () use ($coder, $path, $jpeg): bool {
                $size = ImagickGuard::ping($coder . ':' . $path . '[0]');
                if ($size === null || !ImagickGuard::withinPixelLimit(...$size)) {
                    return false;
                }
                $image = new \Imagick($coder . ':' . $path . '[0]');
                try {
                    $image->setImageBackgroundColor('white');
                    $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
                    $image->thumbnailImage(self::IMAGE_EDGE, self::IMAGE_EDGE, true);
                    $image->setImageFormat('jpeg');
                    $image->setImageCompressionQuality(80);
                    return $image->writeImage('jpeg:' . $jpeg);
                } finally {
                    $image->clear();
                }
            });
            $info = $done ? getimagesize($jpeg) : false;
            return $info !== false && RasterPdfWriter::write($jpeg, $info, $target);
        } catch (\ImagickException) {
            return false;
        }
    }
}
