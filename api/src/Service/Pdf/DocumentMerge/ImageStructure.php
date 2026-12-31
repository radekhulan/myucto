<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Údaje ze struktury souboru JPEG a GIF, které GD nehlásí: jestli má obrázek konec, jak je otočený
 * a jestli má obrácené CMYK. Soubor se čte po částech, na jeho velikosti nezáleží.
 *
 * Bajty se nehledají kdekoli v souboru: za obrázkem mohou být další data (video u pohyblivé fotky)
 * a před ním náhled nebo barevný profil.
 */
final class ImageStructure
{
    private const CHUNK = 1024 * 1024;

    /**
     * @param bool $complete obrázek má koncovou značku
     * @param int $orientation orientace podle EXIF (1–8)
     * @param bool $adobe značka programů Adobe: CMYK je uložené obráceně
     */
    private function __construct(public readonly bool $complete, public readonly int $orientation = 1, public readonly bool $adobe = false) {}

    public static function of(string $path, string $coder): self
    {
        $file = in_array($coder, ['jpeg', 'gif'], true) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            return new self(true);
        }
        try {
            return $coder === 'jpeg' ? self::jpeg($file) : new self(self::isGifComplete($file));
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function jpeg($file): self
    {
        $orientation = 1;
        $adobe = false;
        fseek($file, 2);
        while (true) {
            // Před značkou smí být výplň z bajtů FF.
            for ($byte = fgetc($file); $byte === "\xFF"; $byte = fgetc($file)) {
                $marker = true;
            }
            if ($byte === false || !($marker ?? false)) {
                return new self(false, $orientation, $adobe);
            }
            $marker = false;
            $code = ord($byte);
            if ($code === 0xD9) {
                return new self(true, $orientation, $adobe);
            }
            if ($code === 0x01 || ($code >= 0xD0 && $code <= 0xD7)) {
                continue;
            }
            $length = unpack('n', str_pad((string) fread($file, 2), 2, "\0"))[1] - 2;
            if ($length < 0) {
                return new self(false, $orientation, $adobe);
            }
            $next = ftell($file) + $length;
            if ($code === 0xE1 && $length > 0) {
                $orientation = self::orientation((string) fread($file, $length)) ?? $orientation;
            } elseif ($code === 0xEE) {
                $adobe = $adobe || fread($file, 5) === 'Adobe';
            }
            fseek($file, $next);
            if ($code === 0xDA && !self::skipScan($file)) {
                return new self(false, $orientation, $adobe);
            }
        }
    }

    /**
     * Přeskočí obrazová data za hlavičkou SOS až před další značku; progresivní JPEG má takových částí víc.
     *
     * @param resource $file
     */
    private static function skipScan($file): bool
    {
        $start = ftell($file);
        $carry = '';
        while (!feof($file)) {
            $bytes = $carry . fread($file, self::CHUNK);
            // FF 00 je bajt dat a FF D0–D7 dělí data na úseky.
            if (preg_match('/\xFF[^\x00\xFF\xD0-\xD7]/s', $bytes, $m, PREG_OFFSET_CAPTURE) === 1) {
                fseek($file, $start + $m[0][1]);
                return true;
            }
            $carry = substr($bytes, -1);
            $start += strlen($bytes) - strlen($carry);
        }
        return false;
    }

    private static function orientation(string $segment): ?int
    {
        if (!str_starts_with($segment, "Exif\0\0") || !in_array($order = substr($segment, 6, 2), ['II', 'MM'], true)) {
            return null;
        }
        $tiff = substr($segment, 6);
        [$short, $long] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];
        $read = static fn (string $format, int $offset, int $size): int => strlen($part = substr($tiff, $offset, $size)) === $size ? unpack($format, $part)[1] : 0;
        $directory = $read($long, 4, 4);
        for ($i = 0, $count = $read($short, $directory, 2); $i < $count; $i++) {
            $entry = $directory + 2 + 12 * $i;
            if ($read($short, $entry, 2) === 0x0112) {
                $value = $read($short, $entry + 8, 2);
                return $value >= 1 && $value <= 8 ? $value : null;
            }
        }
        return null;
    }

    /** @param resource $file */
    private static function isGifComplete($file): bool
    {
        $colors = static fn (string $flags): int => ord($flags) & 0x80 ? 3 << ((ord($flags) & 7) + 1) : 0;
        $head = (string) fread($file, 13);
        if (strlen($head) < 13) {
            return false;
        }
        fseek($file, $colors($head[10]), SEEK_CUR);
        while (($type = fgetc($file)) !== false) {
            if ($type === ';') {
                return true;
            }
            if ($type === '!') {
                fseek($file, 1, SEEK_CUR);
            } elseif ($type === ',') {
                $image = (string) fread($file, 9);
                if (strlen($image) < 9) {
                    return false;
                }
                fseek($file, $colors($image[8]) + 1, SEEK_CUR);
            } else {
                return false;
            }
            do {
                $length = fgetc($file);
                if ($length === false || ($length !== "\0" && strlen((string) fread($file, ord($length))) < ord($length))) {
                    return false;
                }
            } while ($length !== "\0");
        }
        return false;
    }
}
