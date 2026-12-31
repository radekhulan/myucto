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
    private const GD_TYPES = ['jpeg' => IMG_JPG, 'png' => IMG_PNG, 'gif' => IMG_GIF, 'webp' => IMG_WEBP, 'bmp' => IMG_BMP];
    private const IMAGE_RESERVE = 32 * 1024 * 1024;
    /** V této části souboru se hledá druhý snímek animace. */
    private const ANIMATION_SCAN = 32 * 1024 * 1024;
    private const SCAN_CHUNK = 1024 * 1024;
    private const SCAN_OVERLAP = 512;

    /** @param ?int $gdTypes formáty, které umí GD ({@see imagetypes()}); test je nahrazuje */
    public function __construct(
        private readonly PopplerPdfConverter $converter,
        private readonly ImagickPdfWriter $imagick,
        private readonly ?int $gdTypes = null,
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
        $sections = $rows = $tables = 0;
        $file = fopen($path, 'rb');
        $carry = '';
        while ($file !== false && !feof($file)) {
            $bytes = $carry . fread($file, self::SCAN_CHUNK);
            $signed = $signed || preg_match('~/ByteRange\s*\[\s*\d+\s+\d+\s+\d+\s+\d+\s*\]~', $bytes) === 1;
            $rewrite = $rewrite || preg_match('~/Encrypt\s*(?:<<|\d+\s+\d+\s+R)|/XRefStm\s+\d~', $bytes) === 1;
            $sections += preg_match_all('~[\r\n]\d+ \d+ *[\r\n]+(?=\d+ \d+ [nf]\s)~', $bytes);
            $rows += preg_match_all('~\d \d+ [nf]\s~', $bytes);
            // I prázdná tabulka je článek řetězu, který FPDI prochází.
            $tables += preg_match_all('~[\r\n\s]xref\s~', $bytes);
            $carry = substr($bytes, -self::SCAN_OVERLAP);
        }
        if ($file !== false) {
            fclose($file);
        }
        return [$signed, $rewrite || max($sections, $tables) > DocumentMergeLimits::PLAIN_XREF_SECTIONS || $rows > DocumentMergeLimits::PLAIN_XREF_ROWS];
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
        $structure = ImageStructure::of($path, $coder);
        if ($structure->endless) {
            return MergeSource::skipped(MergeSource::TOO_LARGE);
        }
        $page = RasterPdfWriter::describe($path, $info, $structure);
        $free = DocumentMergeLimits::freeMemory();
        $huge = $pixels > $limits->imagePixels || ($free !== null && $pixels * self::IMAGE_BYTES_PER_PIXEL + $size * self::IMAGE_COPIES + self::IMAGE_RESERVE > $free);
        $gd = (($this->gdTypes ?? imagetypes()) & (self::GD_TYPES[$coder] ?? 0)) !== 0;
        // Dekódování ověří i soubor, který se vloží beze změny.
        [$image, $damaged] = !$huge && $gd ? self::decode($path, $coder, $tempFile) : [false, null];
        if ($damaged === null || !$structure->standard) {
            // Bez dekodéru rozhodne stavba souboru, u aritmetické komprese také: vady v ní dekodér nehlásí.
            $damaged = $damaged || $structure->damaged;
        }
        if ($image === false && ($page === null || (!$huge && $gd))) {
            // GD nezná všechny varianty formátů (animované WebP, komprimované BMP).
            $source = $viaImagick();
            if ($source->reason !== null && $huge) {
                // Obrázek nad stropem Imagicku od poškozeného odlišit nejde.
                $source = MergeSource::skipped(MergeSource::TOO_LARGE);
            } elseif ($source->reason === MergeSource::UNSUPPORTED_TYPE && $gd && !self::isAnimatedWebp($path, $coder)) {
                $source = MergeSource::skipped(MergeSource::DAMAGED);
            }
        } else {
            if ($image !== false && ($page === null || ($pixels > RasterPdfWriter::PIXELS && $size > self::DIRECT_BYTES))) {
                $page = RasterPdfWriter::flatten($image, $tempFile(), $structure);
            }
            unset($image);
            RasterPdfWriter::save([$page], $target);
            $source = MergeSource::copy($target, 1);
        }
        if ($source->reason !== null) {
            return $source;
        }
        if (!$structure->complete) {
            $source = $source->withMissing('konec obrázku, soubor není celý');
        } elseif ($damaged) {
            // Dekodér hlásí i odchylku od normy, která obrázku neubrala nic; jistá je ztráta až podle stavby.
            $source = $source->withMissing($structure->damaged ? 'část obrázku, soubor je poškozený' : 'možná část obrázku, soubor není v pořádku');
        }
        return self::withAnimationNote($source, $path, $coder);
    }

    /**
     * Poškozený JPEG GD běžně načte a chybějící část nechá šedou bez hlášení. S vypnutým `gd.jpeg_ignore_warning`
     * vadu ohlásí, viz {@see strictJpeg()}.
     *
     * @param \Closure():string $tempFile
     * @return array{0:\GdImage|false, 1:?bool} [obrázek, je v něm vada; null = GD ho nepřečetlo]
     */
    private static function decode(string $path, string $coder, \Closure $tempFile): array
    {
        $image = $coder === 'jpeg' ? self::strictJpeg($path) : false;
        if ($image !== false) {
            return [$image, false];
        }
        $bytes = (string) file_get_contents($path);
        $image = @imagecreatefromstring($bytes);
        if ($image === false || $coder !== 'jpeg') {
            return [$image, $image === false ? null : false];
        }
        // Některé programy nechávají v hlavičce dat (i u náhledu v EXIF) nuly místo rozsahu 0–63. Dekodér je hlásí, obrázek je ale celý.
        $fixed = preg_replace('/(\xFF\xDA\x00(?:\x08\x01.{2}|\x0C\x03.{6}|\x0E\x04.{8}))\x00\x00\x00/s', "\$1\x00\x3F\x00", $bytes, -1, $count);
        unset($bytes);
        if ($count > 0) {
            $copy = $tempFile();
            if (@file_put_contents($copy, $fixed) !== strlen($fixed)) {
                throw DocumentMergeException::failed('Dočasný soubor obrázku nelze uložit.');
            }
            unset($fixed);
            return [$image, self::strictJpeg($copy) === false];
        }
        return [$image, true];
    }

    /**
     * JPEG jen bez výhrad dekodéru. GD vestavěná v PHP soubor s vadou odmítne, systémová libgd (balíčky Debianu
     * a Ubuntu) obrázek vrátí a vadu ohlásí jen varováním PHP.
     */
    private static function strictJpeg(string $path): \GdImage|false
    {
        $previous = ini_set('gd.jpeg_ignore_warning', '0');
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            return $warned = true;
        });
        try {
            $image = imagecreatefromjpeg($path);
            return $warned ? false : $image;
        } finally {
            restore_error_handler();
            ini_set('gd.jpeg_ignore_warning', $previous === false ? '1' : $previous);
        }
    }

    /** Animované WebP GD nepřečte, ani když je v pořádku. */
    private static function isAnimatedWebp(string $path, string $coder): bool
    {
        // Příznak animace je v rozšířené hlavičce VP8X.
        $head = $coder === 'webp' ? (string) file_get_contents($path, false, null, 0, 21) : '';
        return substr($head, 12, 4) === 'VP8X' && (ord($head[20] ?? "\0") & 0x02) !== 0;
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
