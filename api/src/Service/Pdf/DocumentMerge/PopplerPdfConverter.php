<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Oprava poškozeného PDF nástrojem `pdfunite` z Poppleru. Poppler je volitelný: bez něj se oprava
 * nepovede. Zdravé soubory jím nechodí ({@see PdfRewriter}), protože zahazuje část údajů formulářů.
 *
 * `pdftocairo` se nepoužívá: stránky překresluje a bez nainstalovaných písem z nich text tiše vypustí.
 */
final class PopplerPdfConverter
{
    private const POLL_MICROSECONDS = 25_000;
    /** Převedené PDF smí být nejvýš tolikrát větší než původní (rozbalené objekty). */
    private const GROWTH_LIMIT = 4;
    private const GROWTH_FREE = 16 * 1024 * 1024;

    public function __construct(private readonly ?string $binary = null) {}

    /**
     * @param \Closure():void $tick volá se během čekání; výjimka převod ukončí
     * @return bool cílový soubor je celý převedený dokument
     */
    public function convert(string $source, string $target, float $seconds, \Closure $tick): bool
    {
        $binary = $this->binary ?? self::find();
        if ($binary === null || $seconds <= 0 || !function_exists('proc_open')) {
            return false;
        }
        $errors = $target . '.err';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $maxBytes = self::GROWTH_FREE + self::GROWTH_LIMIT * (int) filesize($source);
        try {
            $process = @proc_open([$binary, $source, $target],
                [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $errors, 'w']], $pipes, options: ['bypass_shell' => true]);
            if (!is_resource($process)) {
                return false;
            }
            $exit = null;
            try {
                $deadline = microtime(true) + $seconds;
                while (true) {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        $exit = $status['exitcode'];
                        break;
                    }
                    clearstatcache(true, $target);
                    if (microtime(true) >= $deadline || (int) @filesize($target) > $maxBytes) {
                        break;
                    }
                    $tick();
                    usleep(self::POLL_MICROSECONDS);
                }
            } finally {
                if ($exit === null) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
            }
            clearstatcache(true, $target);
            // Poškozené PDF Poppler opraví jen zčásti a skončí úspěchem; chybějící strany by nikdo nepoznal.
            return $exit === 0 && (int) @filesize($target) > 0
                && !str_contains((string) @file_get_contents($errors, false, null, 0, 65536), 'Error');
        } finally {
            @unlink($errors);
        }
    }

    private static function find(): ?string
    {
        $name = 'pdfunite' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
}
