<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfToken;
use setasign\Fpdi\PdfParser\Type\PdfType;

/** Zápis hodnot přečtených přes FPDI zpět do souboru PDF. */
final class PdfSyntax
{
    /**
     * @param ?\Closure(string):string $string převod obsahu řetězce (dešifrování)
     * @param ?array<int,int> $numbers nová čísla objektů, na které hodnota odkazuje
     */
    public static function serialize(PdfType $value, ?\Closure $string = null, ?array $numbers = null): string
    {
        return match (true) {
            $value instanceof PdfString, $value instanceof PdfHexString => $string !== null ? '<' . bin2hex($string(self::bytes($value))) . '>'
                : ($value instanceof PdfString ? '(' . $value->value . ')' : '<' . $value->value . '>'),
            $value instanceof PdfNumeric                 => self::number($value->value),
            $value instanceof PdfName                    => '/' . $value->value,
            $value instanceof PdfBoolean                 => $value->value ? 'true' : 'false',
            $value instanceof PdfNull                    => 'null',
            $value instanceof PdfIndirectObjectReference => $numbers !== null ? $numbers[$value->value] . ' 0 R' : $value->value . ' ' . $value->generationNumber . ' R',
            $value instanceof PdfToken                   => $value->value,
            $value instanceof PdfArray                   => '[' . implode(' ', array_map(static fn (PdfType $v): string => self::serialize($v, $string, $numbers), $value->value)) . ']',
            $value instanceof PdfDictionary              => '<<' . implode(' ', array_map(static fn (string|int $k, PdfType $v): string => '/' . $k . ' ' . self::serialize($v, $string, $numbers),
                array_keys($value->value), $value->value)) . '>>',
            default                                      => throw new \UnexpectedValueException('Neočekávaný typ objektu PDF.'),
        };
    }

    public static function number(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    /** Obsah řetězce PDF bez ohledu na způsob zápisu. */
    public static function bytes(PdfString|PdfHexString $value): string
    {
        if ($value instanceof PdfString) {
            return PdfString::unescape($value->value);
        }
        $hex = (string) preg_replace('/[^0-9a-f]/i', '', $value->value);
        return (string) hex2bin(strlen($hex) % 2 === 0 ? $hex : $hex . '0');
    }
}
