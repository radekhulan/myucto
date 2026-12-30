<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use MyInvoice\Support\Imaging\ImagickGuard;
use MyInvoice\Support\PdfBytes;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;

/** Připraví soubor k vložení: rozpozná typ podle obsahu, obrázek převede na PDF a PDF zkontroluje. */
final class MergeSourcePreparer
{
    /** Bitmapa a její kopie bez průhlednosti, 4 bajty na pixel. */
    private const IMAGE_BYTES_PER_PIXEL = 8;
    /** Soubor a výsledný JPEG. */
    private const IMAGE_COPIES = 2;
    /** Do této velikosti se JPEG a PNG vloží beze změny i s větším počtem pixelů. */
    private const DIRECT_BYTES = 3 * 1024 * 1024;
    private const IMAGE_RESERVE = 32 * 1024 * 1024;
    /** V této části souboru se hledá druhý snímek animace. */
    private const ANIMATION_SCAN = 32 * 1024 * 1024;
    private const SCAN_CHUNK = 1024 * 1024;
    private const SCAN_OVERLAP = 512;

    public function __construct(
        private readonly PopplerPdfConverter $converter,
        private readonly ImagickPdfWriter $imagick,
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
            return $this->image($path, $size, $convertSeconds, $limits, $tempFile, $tick);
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
        $reason = $timed(static fn (float $seconds): ?string => PdfRewriter::rewrite($path, $target, $seconds, $limits->maxObjects(), $tick));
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

    /** @return array{0:bool, 1:bool} [podepsané, FPDI ho samo nepřečte úplně nebo dost rychle: šifrované, hybridní, s rozsáhlou tabulkou odkazů]; soubor se čte po částech */
    private static function scan(string $path): array
    {
        $signed = $rewrite = false;
        $sections = $rows = 0;
        $file = fopen($path, 'rb');
        $carry = '';
        while ($file !== false && !feof($file)) {
            $bytes = $carry . fread($file, self::SCAN_CHUNK);
            $signed = $signed || preg_match('~/ByteRange\s*\[\s*\d+\s+\d+\s+\d+\s+\d+\s*\]~', $bytes) === 1;
            $rewrite = $rewrite || preg_match('~/Encrypt\s*(?:<<|\d+\s+\d+\s+R)|/XRefStm\s+\d~', $bytes) === 1;
            $sections += preg_match_all('~[\r\n]\d+ \d+ *[\r\n]+(?=\d+ \d+ [nf]\s)~', $bytes);
            $rows += preg_match_all('~\d \d+ [nf]\s~', $bytes);
            $carry = substr($bytes, -self::SCAN_OVERLAP);
        }
        if ($file !== false) {
            fclose($file);
        }
        return [$signed, $rewrite || $sections > DocumentMergeLimits::PLAIN_XREF_SECTIONS || $rows > DocumentMergeLimits::PLAIN_XREF_ROWS];
    }

    /**
     * @param \Closure():string $tempFile
     * @param \Closure():void $tick
     */
    private function image(string $path, int $size, float &$convertSeconds, DocumentMergeLimits $limits, \Closure $tempFile, \Closure $tick): MergeSource
    {
        $coder = ImagickGuard::rasterCoder($path);
        if ($coder === null) {
            return MergeSource::skipped(MergeSource::UNSUPPORTED_TYPE);
        }
        $target = $tempFile();
        $viaImagick = function () use ($path, $coder, $target, &$convertSeconds, $limits, $tempFile, $tick): MergeSource {
            $started = microtime(true);
            try {
                return $this->imagick->write($path, $coder, $target, min($limits->scanFileSeconds, $convertSeconds), $limits->fileCost, $tempFile, $tick);
            } finally {
                $convertSeconds -= microtime(true) - $started;
            }
        };
        if (in_array($coder, ['tiff', 'heic'], true)) {
            return $viaImagick();
        }
        // Rozměry z hlavičky, ještě před dekódováním: malý soubor může mít obří bitmapu.
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        $pixels = $info[0] * $info[1];
        $page = RasterPdfWriter::describe($path, $info);
        $free = DocumentMergeLimits::freeMemory();
        if ($pixels > $limits->imagePixels || ($free !== null && $pixels * self::IMAGE_BYTES_PER_PIXEL + $size * self::IMAGE_COPIES + self::IMAGE_RESERVE > $free)) {
            if ($page === null) {
                $source = $viaImagick();
                return $source->reason === null ? self::withAnimationNote($source, $path, $coder) : MergeSource::skipped(MergeSource::TOO_LARGE);
            }
            RasterPdfWriter::save([$page], $target);
            return MergeSource::copy($target, 1);
        }
        // Dekódování ověří i soubor, který se vloží beze změny.
        [$image, $damaged] = self::decode($path, $coder);
        if ($image === null || ($page === null && $coder === 'jpeg')) {
            // GD nezná všechny varianty formátů (animované WebP, komprimované BMP).
            $source = $this->imagick->isAvailable() ? $viaImagick() : MergeSource::skipped(MergeSource::DAMAGED);
            return $source->reason === null ? self::withAnimationNote($source, $path, $coder) : $source;
        }
        if ($page === null || ($pixels > RasterPdfWriter::PIXELS && $size > self::DIRECT_BYTES)) {
            $page = ['rotate' => $page['rotate'] ?? 0] + RasterPdfWriter::flatten($image, $tempFile());
        }
        unset($image);
        RasterPdfWriter::save([$page], $target);
        if ($damaged) {
            return MergeSource::copy($target, 1, missing: ['konec obrázku, soubor není celý']);
        }
        return self::withAnimationNote(MergeSource::copy($target, 1), $path, $coder);
    }

    /** @return array{0:?\GdImage, 1:bool} [obrázek, null = GD ho nepřečte; soubor je useknutý] */
    private static function decode(string $path, string $coder): array
    {
        $bytes = (string) file_get_contents($path);
        $image = @imagecreatefromstring($bytes);
        // Useknutý JPEG a GIF GD přečte bez hlášení a zbytek obrázku nechá prázdný; chybí jim ale koncová značka.
        $cut = match ($coder) {
            'jpeg'  => (int) strrpos($bytes, "\xFF\xD9") < (int) strrpos($bytes, "\xFF\xDA"),
            'gif'   => !str_contains($bytes, "\x00;"),
            default => false,
        };
        return [$image ?: null, $cut];
    }

    /** Z animace se na stranu vejde jen první snímek. */
    private static function withAnimationNote(MergeSource $source, string $path, string $coder): MergeSource
    {
        $pattern = ['gif' => '/\x21\xF9\x04.{4}\x00/s', 'webp' => '/ANMF/'][$coder] ?? null;
        if ($pattern === null) {
            return $source;
        }
        $frames = preg_match_all($pattern, (string) file_get_contents($path, false, null, 0, self::ANIMATION_SCAN));
        return $frames > 1 ? $source->withMissing('další snímky animace, vložený je jen první') : $source;
    }
}
