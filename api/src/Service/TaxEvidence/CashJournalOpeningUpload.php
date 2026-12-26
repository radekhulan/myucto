<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

final class CashJournalOpeningUpload
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public static function bytes(UploadedFileInterface $file): string
    {
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || $file->getSize() > self::MAX_BYTES) {
            throw new InvalidArgumentException('Soubor smí mít nejvýše 5 MiB.');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Nahrání souboru se nezdařilo.');
        }

        $bytes = '';
        try {
            $stream = $file->getStream();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            while (!$stream->eof() && strlen($bytes) <= self::MAX_BYTES) {
                $chunk = $stream->read(min(65536, self::MAX_BYTES + 1 - strlen($bytes)));
                if ($chunk === '') {
                    break;
                }
                $bytes .= $chunk;
            }
        } catch (\RuntimeException $e) {
            throw new InvalidArgumentException('Soubor nelze přečíst.', 0, $e);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Soubor smí mít nejvýše 5 MiB.');
        }
        if ($bytes === '' || !$stream->eof() || ($file->getSize() !== null && $file->getSize() !== strlen($bytes))) {
            throw new InvalidArgumentException('Soubor je prázdný nebo neúplný.');
        }
        return $bytes;
    }
}
