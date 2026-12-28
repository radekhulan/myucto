<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Service\Accounting\FiscalPeriodKey;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

final class DppoStatementPdf
{
    public const MAX_BYTES = 10_240 * 1024;
    private const OBJECT_STREAM_BYTES = 16 * 1024 * 1024;

    public static function inspect(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new TaxReturnException('statement_pdf_too_large', 'Soubor překračuje limit 10 MiB pro e-přílohy.', 413);
        }
        if (!preg_match('/\A%PDF-\d\.\d\b/', $bytes)
            || !preg_match('/%%EOF\s*\z/', substr($bytes, -1024))
            || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'application/pdf') {
            throw self::invalid('Soubor není úplné PDF. Uložte dokument znovu jako PDF a nahrajte ho.');
        }
        self::rejectUnsafeContent($bytes);
        try {
            $config = new Config();
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(self::OBJECT_STREAM_BYTES);
            $document = (new Parser([], $config))->parseContent($bytes);
            $pages = count($document->getPages());
        } catch (\Throwable) {
            throw self::unreadable();
        }
        if ($pages < 1) {
            throw self::invalid('PDF neobsahuje žádnou stránku. Uložte dokument znovu jako PDF a nahrajte ho.');
        }
        return ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'pages' => $pages];
    }

    /** Prochází jen slovníky objektů; obsah streamů (obrázky, písma) může obsahovat libovolné bajty. */
    private static function rejectUnsafeContent(string $bytes): void
    {
        $objectStreams = [];
        self::rejectUnsafeNames(self::names($bytes, $objectStreams));
        $expanded = 0;
        foreach ($objectStreams as [$names, $start, $length]) {
            $data = substr($bytes, $start, $length);
            if (in_array('Filter', $names, true)) {
                // Jiný filtr ani predictor běžné programy u objektových proudů nepoužívají a obsah by nešel ověřit.
                $filters = array_filter($names, static fn(string $name): bool => str_ends_with($name, 'Decode')
                    || $name === 'Crypt' || $name === 'Predictor');
                $data = array_values($filters) === ['FlateDecode'] ? @gzuncompress($data, self::OBJECT_STREAM_BYTES) : false;
            }
            if ($data === false || ($expanded += strlen($data)) > 4 * self::OBJECT_STREAM_BYTES) {
                throw self::unreadable();
            }
            self::rejectUnsafeNames(self::names($data));
        }
    }

    /**
     * Jména ze slovníků mimo řetězce, komentáře a streamy, s rozepsaným zápisem #xx.
     *
     * @param ?list<array{0:list<string>,1:int,2:int}> $objectStreams jména ze slovníku, začátek a délka objektového proudu
     * @return array<string,true>
     */
    private static function names(string $data, ?array &$objectStreams = null): array
    {
        $all = $object = [];
        $body = $objectStreams !== null;
        $offset = 0;
        while (preg_match('~[(<%/]|\bobj\b|\bstream(?=[ \t]*[\r\n])~', $data, $match, PREG_OFFSET_CAPTURE, $offset)) {
            [$token, $at] = $match[0];
            $offset = $at + strlen($token);
            if ($token === '/') {
                $length = strcspn($data, "\0\t\n\f\r ()<>[]{}/%", $offset);
                $name = (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn(array $m): string => chr((int) hexdec($m[1])), substr($data, $offset, $length));
                $all[$name] = true;
                $object[] = $name;
                $offset += $length;
            } elseif ($token === '%') {
                $offset += strcspn($data, "\r\n", $offset);
            } elseif ($token === '<') {
                $offset = ($data[$offset] ?? '') === '<' ? $offset + 1 : self::after($data, '>', $offset);
            } elseif ($token === '(') {
                $offset = self::afterString($data, $offset);
            } elseif ($token === 'obj') {
                $object = [];
            } elseif ($body) {
                $end = self::after($data, 'endstream', $offset);
                if (in_array('ObjStm', $object, true) || !array_diff(['N', 'First'], $object)) {
                    $start = $offset + strspn($data, " \t", $offset);
                    $start += substr($data, $start, 2) === "\r\n" ? 2 : 1;
                    $objectStreams[] = [$object, $start, max(0, $end - strlen('endstream') - $start)];
                }
                $offset = $end;
            }
        }
        return $all;
    }

    private static function after(string $data, string $needle, int $offset): int
    {
        $position = strpos($data, $needle, $offset);
        return $position === false ? throw self::unreadable() : $position + strlen($needle);
    }

    private static function afterString(string $data, int $offset): int
    {
        for ($depth = 1, $size = strlen($data); $depth > 0; $offset++) {
            $offset += strcspn($data, '()\\', $offset);
            if ($offset >= $size) {
                throw self::unreadable();
            }
            match ($data[$offset]) {
                '(' => $depth++,
                ')' => $depth--,
                default => $offset++,
            };
        }
        return $offset;
    }

    /** @param array<string,true> $names */
    private static function rejectUnsafeNames(array $names): void
    {
        if (isset($names['Encrypt'])) {
            throw self::invalid('PDF je chráněné heslem nebo má omezená oprávnění. Uložte ho bez zabezpečení a nahrajte znovu.');
        }
        if (array_intersect_key($names, ['EmbeddedFile' => 1, 'EmbeddedFiles' => 1, 'EF' => 1])) {
            throw self::invalid('PDF obsahuje vložené soubory. Uložte ho bez příloh, například tiskem do PDF, a nahrajte znovu.');
        }
        if (array_intersect_key($names, ['JavaScript' => 1, 'JS' => 1, 'Launch' => 1, 'RichMedia' => 1, 'XFA' => 1])) {
            throw self::invalid('PDF obsahuje skript, spouštění programů, multimédia nebo formulář XFA. Uložte ho tiskem do PDF a nahrajte znovu.');
        }
    }

    private static function unreadable(): TaxReturnException
    {
        return self::invalid('Obsah PDF se nepodařilo přečíst a ověřit. Uložte ho znovu tiskem do PDF a nahrajte.');
    }

    private static function invalid(string $message): TaxReturnException
    {
        return new TaxReturnException('invalid_statement_pdf', $message);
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
            'label' => 'Příloha v účetní závěrce za rok ' . FiscalPeriodKey::label($year),
        ];
    }
}
