<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Čtečka FPDI pro soubory neznámého původu. Původní zvětšuje načtenou část po 100 bajtech a pokaždé ji
 * prochází znovu, takže čtyřmegabajtový řetězec by četla desítky sekund, a komentáře čte rekurzivně.
 */
final class PdfStreamReader extends StreamReader
{
    private const MAX_STEP = 4 * 1024 * 1024;
    private const MAX_COMMENTS = 10_000;

    private int $comments = 0;

    public static function open(string $path): self
    {
        $file = @fopen($path, 'rb');
        return new self($file === false ? throw new \RuntimeException('Soubor nejde otevřít.') : $file, true);
    }

    public static function of(string $bytes): self
    {
        $memory = fopen('php://memory', 'r+b');
        fwrite($memory, $bytes);
        return new self($memory, true);
    }

    public function increaseLength($minLength = 100)
    {
        return parent::increaseLength(max($minLength, min($this->bufferLength, self::MAX_STEP)));
    }

    public function reset($pos = 0, $length = 200)
    {
        $this->comments = 0;
        parent::reset($pos, $length);
    }

    /** FPDI takhle čte jen komentáře. */
    public function readLine($length = 1024)
    {
        if (++$this->comments > self::MAX_COMMENTS) {
            throw new \OverflowException('PDF má příliš mnoho komentářů.');
        }
        return parent::readLine($length);
    }
}
