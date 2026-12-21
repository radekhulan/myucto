<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

final class DppoStatementPdf
{
    public const MAX_BYTES = 10_240 * 1024;

    public static function inspect(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new TaxReturnException('statement_pdf_too_large', 'Soubor překračuje limit 10 MiB pro e-přílohy.', 413);
        }
        if (!preg_match('/\A%PDF-\d\.\d\b/', $bytes)
            || !preg_match('/%%EOF\s*\z/', substr($bytes, -1024))
            || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'application/pdf'
            || preg_match('~/(?:Encrypt|JavaScript|JS|Launch|EmbeddedFile|RichMedia|XFA)\b~i', $bytes)) {
            throw self::invalid();
        }
        try {
            $config = new Config();
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(16 * 1024 * 1024);
            $document = (new Parser([], $config))->parseContent($bytes);
            $pages = count($document->getPages());
        } catch (\Throwable) {
            throw self::invalid();
        }
        if ($pages < 1) {
            throw self::invalid();
        }
        return ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'pages' => $pages];
    }

    private static function invalid(): TaxReturnException
    {
        return new TaxReturnException('invalid_statement_pdf', 'Vyberte čitelné PDF bez hesla, vložených souborů a aktivního obsahu.');
    }

    public static function attachment(int $year, ?string $bytes, array $metadata): array
    {
        if ($bytes === null || strlen($bytes) !== ($metadata['bytes'] ?? null)
            || !hash_equals(hash('sha256', $bytes), (string) ($metadata['sha256'] ?? ''))) {
            throw new TaxReturnException('statement_pdf_changed', 'Příloha se změnila nebo není dostupná. Načtěte přiznání znovu a ověřte PDF.', 409);
        }
        return [
            'content' => $bytes,
            'filename' => sprintf('priloha-ucetni-zaverky-%d.pdf', $year),
            'label' => sprintf('Příloha v účetní závěrce za rok %d', $year),
        ];
    }
}
