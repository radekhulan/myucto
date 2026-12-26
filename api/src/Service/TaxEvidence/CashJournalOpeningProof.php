<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use InvalidArgumentException;
use MyInvoice\Support\PdfBytes;
use Psr\Http\Message\UploadedFileInterface;

final class CashJournalOpeningProof
{
    public static function read(UploadedFileInterface $file): array
    {
        $bytes = CashJournalOpeningUpload::bytes($file);
        $name = basename(str_replace('\\', '/', (string) $file->getClientFilename()));
        $mime = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => throw new InvalidArgumentException('Přílohu nahrajte jako PDF, JPG nebo PNG.'),
        };
        if (strlen($name) > 255 || preg_match('/^[^."\s\p{C}][^"\p{C}]*$/uD', $name) !== 1) {
            throw new InvalidArgumentException('Zvolte přílohu s platným názvem do 255 bajtů.');
        }

        $content = $mime === 'application/pdf' ? PdfBytes::normalize($bytes) : $bytes;
        if ((new \finfo(FILEINFO_MIME_TYPE))->buffer($content) !== $mime || !self::hasValidFormat($bytes, $mime)) {
            throw new InvalidArgumentException('Příloha je poškozená nebo její obsah neodpovídá příponě.');
        }
        return ['name' => $name, 'mime' => $mime, 'bytes' => $bytes];
    }

    private static function hasValidFormat(string $bytes, string $mime): bool
    {
        if ($mime === 'application/pdf') {
            return preg_match('/^(?:\xEF\xBB\xBF)?\s*%PDF-\d\.\d\b/', substr($bytes, 0, 1024)) === 1
                && str_ends_with(rtrim($bytes), '%%EOF');
        }
        $info = @getimagesizefromstring($bytes);
        return $info !== false && $info['mime'] === $mime && $info[0] > 0 && $info[1] > 0
            && str_ends_with($bytes, $mime === 'image/png' ? "IEND\xAE\x42\x60\x82" : "\xFF\xD9");
    }
}
