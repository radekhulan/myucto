<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Údaje ze struktury souboru obrázku, které GD nehlásí: jestli má obrázek konec, jak je otočený
 * a jestli má obrácené CMYK. Soubor se čte po částech, na jeho velikosti nezáleží.
 *
 * Bajty se nehledají kdekoli v souboru: za obrázkem mohou být další data (video u pohyblivé fotky)
 * a před ním náhled nebo barevný profil.
 */
final class ImageStructure
{
    private const CHUNK = 65_536;
    /** Progresivní JPEG má běžně kolem deseti částí. */
    private const MAX_SCANS = 100;
    private const MAX_CHUNKS = 100_000;
    /** Značky, které smějí následovat za obrazovými daty: tabulky, další část, počet řádků, údaje programů a konec. */
    private const AFTER_SCAN = '/[\xC4\xCC\xD9-\xDD\xE0-\xEF\xFE]/';

    /**
     * @param bool $complete obrázek má koncovou značku
     * @param int $orientation orientace podle EXIF (1–8)
     * @param bool $adobe značka programů Adobe: CMYK je uložené obráceně
     * @param bool $endless tolik částí nebo segmentů, že by se obrázek dekódoval neúměrně dlouho (i v prohlížeči PDF)
     * @param ?int $end kde obrázek JPEG končí; za ním může být třeba video
     * @param bool $damaged stavba obrazových dat JPEG je porušená: dekodér část obrázku vynechá.
     *        Vadu, která značky nezasáhne, pozná jen dekodér
     * @param bool $standard JPEG v kompresi, kterou zná PDF (základní, rozšířená a progresivní); aritmetickou prohlížeče nevykreslí
     */
    private function __construct(public readonly bool $complete, public readonly int $orientation = 1, public readonly bool $adobe = false, public readonly ?int $end = null, public readonly bool $endless = false, public readonly bool $damaged = false, public readonly bool $standard = true) {}

    public static function of(string $path, string $coder): self
    {
        $file = in_array($coder, ['jpeg', 'gif', 'png', 'webp'], true) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            return new self(true);
        }
        try {
            return match ($coder) {
                'jpeg'  => self::jpeg($file),
                'gif'   => new self(self::isGifComplete($file)),
                default => new self(true, self::chunkOrientation($file, $coder)),
            };
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function jpeg($file): self
    {
        $orientation = 1;
        $adobe = $damaged = false;
        $standard = true;
        $result = static function (bool $complete, ?int $end = null, bool $endless = false, bool $damaged = false) use (&$orientation, &$adobe, &$standard): self {
            return new self($complete, $orientation, $adobe, $end, $endless, $damaged, $standard);
        };
        $scans = $segments = $interval = 0;
        $frame = [];
        fseek($file, 2);
        while (true) {
            // Bajty navíc před značkou přeskakují i prohlížeče; před samotnou značkou smí být výplň z bajtů FF.
            $extra = -1;
            do {
                $byte = fgetc($file);
                $extra++;
            } while ($byte !== false && $byte !== "\xFF");
            while ($byte === "\xFF") {
                $byte = fgetc($file);
            }
            if ($byte === false) {
                return $result(false);
            }
            $code = ord($byte);
            // Bajty navíc nebo jiná značka mezi částmi obrázku jsou obrazová data, ve kterých vada vytvořila hlavičku.
            $damaged = $damaged || ($scans > 0 && ($extra > 0 || preg_match(self::AFTER_SCAN, $byte) !== 1));
            if ($code === 0xD9) {
                $end = (int) ftell($file);
                return $result(true, $end, damaged: $damaged || ($scans > 0 && self::continuesAfterEnd($file)));
            }
            if ($code <= 0x01 || ($code >= 0xD0 && $code <= 0xD7)) {
                continue;
            }
            $length = unpack('n', str_pad((string) fread($file, 2), 2, "\0"))[1] - 2;
            if ($length < 0) {
                return $result(false);
            }
            if (++$segments > self::MAX_CHUNKS) {
                return $result(false, endless: true);
            }
            $next = ftell($file) + $length;
            $scan = [];
            if ($code === 0xE1 && $length > 0) {
                $orientation = self::orientation((string) fread($file, $length)) ?? $orientation;
            } elseif ($code === 0xEE) {
                $adobe = $adobe || ($length >= 5 && fread($file, 5) === 'Adobe');
            } elseif ($code === 0xDD && $length >= 2) {
                $interval = unpack('n', str_pad((string) fread($file, 2), 2, "\0"))[1];
            } elseif ($scans === 0 && $code >= 0xC0 && $code <= 0xCF && !in_array($code, [0xC4, 0xC8, 0xCC], true) && $length > 0) {
                $standard = $standard && $code <= 0xC2;
                $frame = self::frame((string) fread($file, $length));
            } elseif ($code === 0xDA && $length > 0) {
                $scan = self::scanComponents((string) fread($file, min($length, 256)), $length);
            }
            fseek($file, $next);
            if ($code === 0xDA) {
                if (++$scans > self::MAX_SCANS) {
                    return $result(false, endless: true);
                }
                $intact = self::skipScan($file, $interval, self::restarts($frame, $scan, $interval));
                if ($intact === null) {
                    return $result(false);
                }
                $damaged = $damaged || !$intact || $scan === [];
            }
        }
    }

    /** @return array{0?:int, 1?:int, 2?:array<int,array{0:int,1:int}>} šířka, výška a vzorkování složek podle hlavičky obrázku */
    private static function frame(string $segment): array
    {
        $components = [];
        for ($i = 6; $i + 3 <= strlen($segment); $i += 3) {
            $sampling = ord($segment[$i + 1]);
            $components[ord($segment[$i])] = [$sampling >> 4, $sampling & 15];
        }
        $valid = $components !== [] && min(array_map(min(...), $components)) > 0;
        return $valid ? [unpack('n', $segment, 3)[1], unpack('n', $segment, 1)[1], $components] : [];
    }

    /** @return list<int> složky v části obrázku; prázdné = hlavička SOS neplatí, vznikla vadou dat */
    private static function scanComponents(string $segment, int $length): array
    {
        $count = ord($segment[0] ?? "\0");
        if ($count < 1 || $count > 4 || $length !== 4 + 2 * $count || strlen($segment) !== $length) {
            return [];
        }
        return array_map(static fn (int $i): int => ord($segment[1 + 2 * $i]), range(0, $count - 1));
    }

    /**
     * Kolik restart značek má část obrázku mít; null = z hlaviček to určit nejde.
     *
     * @param array{0?:int, 1?:int, 2?:array<int,array{0:int,1:int}>} $frame
     * @param list<int> $scan
     */
    private static function restarts(array $frame, array $scan, int $interval): ?int
    {
        [$width, $height, $components] = $frame + [0, 0, []];
        if ($interval === 0 || $width === 0 || $height === 0 || $scan === [] || array_diff($scan, array_keys($components)) !== []) {
            return null;
        }
        [$h, $v] = [max(array_column($components, 0)), max(array_column($components, 1))];
        $blocks = static fn (int $size, int $sampling, int $max): int => (int) ceil(ceil($size * $sampling / $max) / 8);
        // Jedna složka se ukládá po vlastních blocích, víc složek po společných.
        $units = count($scan) === 1
            ? $blocks($width, $components[$scan[0]][0], $h) * $blocks($height, $components[$scan[0]][1], $v)
            : (int) (ceil($width / (8 * $h)) * ceil($height / (8 * $v)));
        return intdiv($units - 1, $interval);
    }

    /**
     * Orientace z EXIF v PNG (část eXIf) a WebP (část EXIF).
     *
     * @param resource $file
     */
    private static function chunkOrientation($file, string $coder): int
    {
        [$offset, $format, $name] = $coder === 'png' ? [8, 'Nlength/a4type', 'eXIf'] : [12, 'a4type/Vlength', 'EXIF'];
        for ($i = 0; $i < self::MAX_CHUNKS; $i++) {
            fseek($file, $offset);
            $head = (string) fread($file, 8);
            if (strlen($head) < 8) {
                break;
            }
            ['type' => $type, 'length' => $length] = unpack($format, $head);
            if ($type === $name && $length > 0) {
                $exif = (string) fread($file, min($length, 65_536));
                return self::orientation(str_starts_with($exif, "Exif\0\0") ? $exif : "Exif\0\0" . $exif) ?? 1;
            }
            // Části WebP jsou zarovnané na sudý počet bajtů, PNG má za každou kontrolní součet.
            $offset += 8 + $length + ($coder === 'png' ? 4 : $length % 2);
        }
        return 1;
    }

    /**
     * Přeskočí obrazová data za hlavičkou SOS až před další značku; progresivní JPEG má takových částí víc.
     *
     * FF 00 je bajt dat. Restart značky FF D0–D7 dělí data na očíslované úseky, mimo pořadí nebo v jiném počtu jsou známkou ztráty.
     * Za neplatnou značkou (FF 01–BF) dekodér úsek nedokreslí a bez restart značek ani zbytek obrázku.
     *
     * @param resource $file
     * @param int $interval ohlášená délka úseku, 0 = soubor restart značky nemá
     * @param ?int $expected počet restart značek, null = neznámý
     * @return ?bool jsou data v pořádku; null = další značka chybí
     */
    private static function skipScan($file, int $interval, ?int $expected): ?bool
    {
        $start = ftell($file);
        $carry = '';
        $intact = true;
        $restarts = 0;
        while (!feof($file)) {
            $bytes = $carry . fread($file, self::CHUNK);
            $found = preg_match('/\xFF[\xC0-\xCF\xD8-\xFE]/', $bytes, $m, PREG_OFFSET_CAPTURE) === 1;
            if ($intact) {
                preg_match_all('/\xFF[\x01-\xBF\xD0-\xD7]/', $found ? substr($bytes, 0, $m[0][1]) : $bytes, $marks);
                foreach ($marks[0] as $mark) {
                    if ($interval === 0 || ord($mark[1]) !== 0xD0 + $restarts % 8) {
                        $intact = false;
                        break;
                    }
                    $restarts++;
                }
            }
            if ($found) {
                fseek($file, $start + $m[0][1]);
                return $intact && ($expected === null || $restarts === $expected);
            }
            $carry = substr($bytes, -1);
            $start += strlen($bytes) - strlen($carry);
        }
        return null;
    }

    /**
     * Pokračují za koncovou značkou obrazová data? Potom značka vznikla vadou dat a obrázek na ní skončí předčasně.
     * Pozná se to podle první další značky: platná hlavička tabulky nebo části obrázku, případně skutečný konec souboru.
     * Video ani druhá fotka za obrázkem tuto stavbu nemají, zdvojená koncová značka nemá mezi sebou žádná data.
     *
     * @param resource $file
     */
    private static function continuesAfterEnd($file): bool
    {
        $start = ftell($file);
        $carry = '';
        $data = false;
        while (!feof($file)) {
            $bytes = $carry . fread($file, self::CHUNK);
            $found = preg_match('/\xFF[\x01-\xCF\xD8-\xFE]/', $bytes, $m, PREG_OFFSET_CAPTURE) === 1;
            $data = $data || trim($found ? substr($bytes, 0, $m[0][1]) : $bytes, "\0\xFF") !== '';
            if ($found) {
                fseek($file, $start + $m[0][1] + 2);
                $head = str_pad((string) fread($file, 14), 14, "\0");
                $length = unpack('n', $head)[1] - 2;
                return match ($m[0][0][1]) {
                    "\xD9"  => $data && $head === str_repeat("\0", 14),
                    "\xDA"  => self::scanComponents(substr($head, 2, max(0, $length)), $length) !== [],
                    "\xC4"  => $length >= 17 && $length <= 1100 && (ord($head[2]) & 0xEC) === 0,
                    "\xCC"  => $length >= 2 && $length <= 64 && $length % 2 === 0,
                    "\xDD"  => $length === 2,
                    default => false,
                };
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
        // Počet položek je jen údaj ze souboru, skutečný strop je délka dat.
        $count = min($read($short, $directory, 2), intdiv(max(0, strlen($tiff) - $directory - 2), 12));
        for ($i = 0; $i < $count; $i++) {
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
                // Bajty navíc mezi bloky přeskakují i prohlížeče.
                continue;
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
