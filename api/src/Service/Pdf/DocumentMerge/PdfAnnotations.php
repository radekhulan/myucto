<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\DataStructure\Rectangle;
use setasign\Fpdi\PdfReader\Page;

/**
 * Anotace jedné strany PDF: pole formulářů, razítka, poznámky a viditelné podpisy.
 *
 * FPDI při kopírování strany anotace bez hlášení zahodí. Tady se z nich vybere vzhled, který se má
 * na kopii nakreslit (ISO 32000-1, 12.5.5), a co nakreslit nejde, se vrátí slovy.
 */
final class PdfAnnotations
{
    private const HIDDEN = 2;
    private const PRINT = 4;
    private const NO_ROTATE = 16;
    private const NO_VIEW = 32;

    private const FIELD_PASSWORD = 1 << 13;
    private const FIELD_PUSH_BUTTON = 1 << 16;

    /** Na straně nic nezobrazují. */
    private const SILENT = ['Link', 'Popup', 'PrinterMark', 'TrapNet'];
    /** Obsah je vidět až po otevření, na straně jen značka. */
    private const ICONS = ['Text', 'FileAttachment'];
    private const LABELS = [
        'Text' => 'poznámka', 'FreeText' => 'text', 'Stamp' => 'razítko', 'Highlight' => 'zvýraznění', 'Underline' => 'podtržení',
        'Squiggly' => 'podtržení', 'StrikeOut' => 'přeškrtnutí', 'Ink' => 'kresba', 'Line' => 'čára', 'Square' => 'obdélník', 'Circle' => 'elipsa',
        'Polygon' => 'mnohoúhelník', 'PolyLine' => 'lomená čára', 'Caret' => 'značka vložení', 'FileAttachment' => 'přiložený soubor',
        'Watermark' => 'vodoznak', 'Redact' => 'začernění',
    ];
    private const PARENT_DEPTH = 32;

    /** @var list<array{0:int,1:list<float>}> vzhledy k nakreslení v pořadí: číslo objektu a matice */
    public private(set) array $drawings = [];
    /** @var list<string> */
    public private(set) array $values = [];
    /** @var list<string> */
    public private(set) array $missing = [];

    private function __construct(
        private readonly PdfParser $parser,
        private readonly int $page,
        private readonly int $rotation,
        private readonly bool $staleAppearances,
    ) {}

    /** @param bool $staleAppearances formulář žádá prohlížeč o překreslení polí, uložený vzhled nemusí platit */
    public static function of(Page $page, int $number, PdfParser $parser, bool $staleAppearances): self
    {
        $result = new self($parser, $number, $page->getRotation(), $staleAppearances);
        try {
            $list = $result->get($page->getPageDictionary(), 'Annots');
            $entries = $list instanceof PdfNull ? [] : PdfArray::ensure($list)->value;
        } catch (\Exception) {
            $entries = [new PdfArray()];
        }
        foreach ($entries as $entry) {
            try {
                $annotation = $result->resolve($entry);
                if (!$annotation instanceof PdfNull) {
                    $result->add(PdfDictionary::ensure($annotation));
                }
            } catch (\Exception) {
                $result->missing[] = $result->at('anotace, kterou nejde přečíst');
            }
        }
        $result->values = array_values(array_unique($result->values));
        $result->missing = array_values(array_unique($result->missing));
        return $result;
    }

    private function add(PdfDictionary $annotation): void
    {
        $subtype = self::name($this->get($annotation, 'Subtype'));
        $flags = $this->integer($annotation, 'F');
        if (in_array($subtype, self::SILENT, true) || ($flags & self::HIDDEN) !== 0) {
            return;
        }
        $rectangle = Rectangle::byPdfArray($this->get($annotation, 'Rect'), $this->parser);
        if ($rectangle->getWidth() <= 0 || $rectangle->getHeight() <= 0) {
            return;
        }
        // Kreslí se jen to, co je vidět na obrazovce i na papíře; zbytek se vypíše slovy.
        $printed = ($flags & self::PRINT) !== 0 && ($flags & self::NO_VIEW) === 0;
        $complete = false;
        $drawn = $printed && $this->draw($annotation, $rectangle, ($flags & self::NO_ROTATE) !== 0, $complete);
        if ($subtype === 'Widget') {
            $this->describeField($annotation, $drawn && $complete && !$this->staleAppearances, $drawn);
            return;
        }
        $label = self::LABELS[$subtype] ?? 'anotace ' . $subtype;
        $text = $this->text($this->get($annotation, 'Contents'));
        if ($text !== '' && (!$drawn || !$complete || in_array($subtype, self::ICONS, true))) {
            $this->values[] = $this->at($label . ': ' . $text);
        }
        if ((!$drawn && !($text !== '' && in_array($subtype, ['Text', 'FreeText'], true))) || $subtype === 'FileAttachment') {
            $this->missing[] = $this->at($label . ($printed ? '' : ' (netisknutelné)'));
        }
    }

    /**
     * Zařadí vzhled anotace ke kreslení.
     *
     * @param bool $complete vzhled má vlastní písma, takže se vykreslí celý
     */
    private function draw(PdfDictionary $annotation, Rectangle $rectangle, bool $noRotate, bool &$complete): bool
    {
        $appearances = $this->get($annotation, 'AP');
        if (!$appearances instanceof PdfDictionary) {
            return false;
        }
        [$number, $appearance] = $this->follow(PdfDictionary::get($appearances, 'N'));
        if ($appearance instanceof PdfDictionary) {
            $state = self::name($this->get($annotation, 'AS')) ?? self::name($this->inherited($annotation, 'V'));
            if ($state === null) {
                return false;
            }
            $states = $appearance->value;
            foreach ($states as $key => $value) {
                if (PdfName::unescape((string) $key) === $state) {
                    [$number, $appearance] = $this->follow($value);
                }
            }
            // Nezaškrtnuté políčko vzhled mít nemusí, na straně pak nic není.
            if ($appearance instanceof PdfDictionary) {
                return $state === 'Off';
            }
        }
        if ($number === null || !$appearance instanceof PdfStream || self::name($this->get($appearance->value, 'Subtype')) !== 'Form') {
            return false;
        }
        $complete = $this->get($appearance->value, 'Resources') instanceof PdfDictionary;
        $box = Rectangle::byPdfArray($this->get($appearance->value, 'BBox'), $this->parser);
        $matrix = $this->get($appearance->value, 'Matrix');
        $matrix = $matrix instanceof PdfArray && count($matrix->value) === 6
            ? array_map(fn (PdfType $n): float => (float) PdfNumeric::ensure($this->resolve($n))->value, $matrix->value) : [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        // BBox převedený maticí vzhledu se natáhne na obdélník anotace; samotnou matici použije až operátor Do.
        $x = $y = [];
        foreach ([[$box->getLlx(), $box->getLly()], [$box->getUrx(), $box->getLly()], [$box->getLlx(), $box->getUry()], [$box->getUrx(), $box->getUry()]] as [$px, $py]) {
            $x[] = $matrix[0] * $px + $matrix[2] * $py + $matrix[4];
            $y[] = $matrix[1] * $px + $matrix[3] * $py + $matrix[5];
        }
        $width = max($x) - min($x);
        $height = max($y) - min($y);
        if ($width <= 0 || $height <= 0) {
            return false;
        }
        $sx = $rectangle->getWidth() / $width;
        $sy = $rectangle->getHeight() / $height;
        $place = [$sx, 0.0, 0.0, $sy, $rectangle->getLlx() - $sx * min($x), $rectangle->getLly() - $sy * min($y)];
        if ($noRotate && $this->rotation !== 0) {
            // Značka zůstává i na otočené straně svisle: otočí se zpět kolem levého horního rohu.
            $cos = round(cos(deg2rad($this->rotation)));
            $sin = round(sin(deg2rad($this->rotation)));
            [$px, $py] = [$rectangle->getLlx(), $rectangle->getUry()];
            $place = self::multiply($place, [$cos, $sin, -$sin, $cos, $px - $cos * $px + $sin * $py, $py - $sin * $px - $cos * $py]);
        }
        $this->drawings[] = [$number, $place];
        return true;
    }

    private function describeField(PdfDictionary $widget, bool $shown, bool $drawn): void
    {
        $type = self::name($this->inherited($widget, 'FT'));
        $flags = $this->inherited($widget, 'Ff');
        $flags = $flags instanceof PdfNumeric ? (int) $flags->value : 0;
        // Podpis se u kopie označí zvlášť; tlačítko údaj nenese.
        if ($shown || $type === 'Sig' || ($type === 'Btn' && ($flags & self::FIELD_PUSH_BUTTON) !== 0)) {
            return;
        }
        if ($type === 'Btn') {
            $state = self::name($this->get($widget, 'AS')) ?? self::name($this->inherited($widget, 'V'));
            $value = $state === null || $state === 'Off' || $drawn ? '' : 'zaškrtnuto (' . $state . ')';
        } else {
            $raw = $this->inherited($widget, 'V');
            $value = $raw instanceof PdfStream ? $this->decode($raw->getUnfilteredStream()) : $this->text($raw);
            if ($value !== '' && ($flags & self::FIELD_PASSWORD) !== 0) {
                $value = '(heslo se nevypisuje)';
            }
        }
        if ($value !== '') {
            $name = $this->fieldName($widget);
            $this->values[] = $this->at('pole' . ($name !== '' ? ' „' . $name . '“' : '') . ': ' . $value);
        }
    }

    private function fieldName(PdfDictionary $field): string
    {
        $parts = [];
        for ($depth = 0; $depth < self::PARENT_DEPTH; $depth++) {
            $name = $this->text($this->get($field, 'T'));
            if ($name !== '') {
                array_unshift($parts, $name);
            }
            $parent = $this->get($field, 'Parent');
            if (!$parent instanceof PdfDictionary) {
                break;
            }
            $field = $parent;
        }
        return implode('.', $parts);
    }

    /** Vlastnost pole, případně zděděná z nadřazeného pole. */
    private function inherited(PdfDictionary $field, string $key): PdfType
    {
        for ($depth = 0; $depth < self::PARENT_DEPTH; $depth++) {
            $value = $this->get($field, $key);
            $parent = $value instanceof PdfNull ? $this->get($field, 'Parent') : null;
            if (!$parent instanceof PdfDictionary) {
                return $value;
            }
            $field = $parent;
        }
        throw new \LengthException('Pole formuláře jsou zanořená příliš hluboko.');
    }

    /** @return array{0:?int, 1:PdfType} číslo posledního objektu, na který se odkazuje, a hodnota */
    private function follow(PdfType $value): array
    {
        $number = null;
        for ($depth = 0; $value instanceof PdfIndirectObjectReference && $depth < self::PARENT_DEPTH; $depth++) {
            $number = $value->value;
            $value = $this->parser->getIndirectObject($number)->value;
        }
        return [$number, $value];
    }

    private function get(PdfDictionary $dictionary, string $key): PdfType
    {
        return $this->resolve(PdfDictionary::get($dictionary, $key));
    }

    /** Odkaz na neexistující objekt (smazaná anotace) je podle normy null; FPDI místo něj hlásí chybu. */
    private function resolve(PdfType $value): PdfType
    {
        try {
            return PdfType::resolve($value, $this->parser);
        } catch (CrossReferenceException $e) {
            if ($e->getCode() === CrossReferenceException::OBJECT_NOT_FOUND) {
                return new PdfNull();
            }
            throw $e;
        }
    }

    private function integer(PdfDictionary $dictionary, string $key): int
    {
        $value = $this->get($dictionary, $key);
        return $value instanceof PdfNumeric ? (int) $value->value : 0;
    }

    private static function name(PdfType $value): ?string
    {
        return $value instanceof PdfName ? PdfName::unescape($value->value) : null;
    }

    private function text(PdfType $value): string
    {
        return match (true) {
            $value instanceof PdfString    => $this->decode(PdfString::unescape($value->value)),
            $value instanceof PdfHexString => $this->decode((string) hex2bin(self::evenHex($value->value))),
            $value instanceof PdfArray     => implode(', ', array_filter(array_map(fn (PdfType $v): string => $this->text($this->resolve($v)), $value->value), static fn (string $v): bool => $v !== '')),
            $value instanceof PdfName      => PdfName::unescape($value->value),
            $value instanceof PdfNumeric   => (string) $value->value,
            $value instanceof PdfBoolean   => $value->value ? 'ano' : 'ne',
            default                        => '',
        };
    }

    private static function evenHex(string $hex): string
    {
        $hex = (string) preg_replace('/[^0-9a-f]/i', '', $hex);
        return strlen($hex) % 2 === 0 ? $hex : $hex . '0';
    }

    /** Text PDF: UTF-16BE nebo UTF-8 se značkou, jinak PDFDocEncoding. */
    private function decode(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            $text = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $text = mb_scrub(substr($bytes, 3), 'UTF-8');
        } else {
            // Znaky 0x80–0xA0 se od ISO 8859-1 liší, jsou mezi nimi š a ž.
            $special = [0x2022, 0x2020, 0x2021, 0x2026, 0x2014, 0x2013, 0x0192, 0x2044, 0x2039, 0x203A, 0x2212, 0x2030, 0x201E, 0x201C, 0x201D, 0x2018, 0x2019,
                0x201A, 0x2122, 0xFB01, 0xFB02, 0x0141, 0x0152, 0x0160, 0x0178, 0x017D, 0x0131, 0x0142, 0x0153, 0x0161, 0x017E, 0xFFFD, 0x20AC];
            $text = '';
            foreach (str_split($bytes) as $byte) {
                $code = ord($byte);
                $text .= mb_chr($code >= 0x80 && $code <= 0xA0 ? $special[$code - 0x80] : $code, 'UTF-8');
            }
        }
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     * @return list<float> nejdřív $a, potom $b
     */
    private static function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    private function at(string $text): string
    {
        return 'strana ' . $this->page . ', ' . $text;
    }
}
