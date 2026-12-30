<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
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
use setasign\Fpdi\PdfParser\Type\PdfToken;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\Page;
use setasign\Fpdi\PdfReader\PdfReader;

/**
 * Zkontroluje PDF a připraví ho ke kopírování stran přes FPDI beze ztráty viditelného obsahu.
 *
 * FPDI dvě ztráty nehlásí: anotace zahodí a obsah strany složený z víc proudů, který nerozbalí,
 * vynechá. Anotace proto dostanou vlastní strany na konci pracovní kopie souboru (přírůstková
 * aktualizace, původní bajty se nemění) a složené PDF je položí přes původní stranu. Velký obsah
 * z víc proudů se tam spojí do jednoho, který už FPDI kopíruje bez rozbalení.
 */
final class PdfCopySource
{
    /** Obsah z víc proudů, který se ještě nechá spojit FPDI v paměti. */
    private const JOIN_BYTES = 16 * 1024 * 1024;
    private const CHUNK = 65536;
    /** Čísla nových objektů začínají vysoko nad velikostí, kterou soubor uvádí (nemusí být pravdivá). */
    private const OBJECT_GAP = 1_000_000;

    private PdfParser $parser;
    /** @var array<int,true> */
    private array $seen = [];
    /** @var list<string> */
    private array $values = [];
    /** @var list<string> */
    private array $missing = [];

    private function __construct(private readonly string $path)
    {
        $this->parser = new PdfParser(StreamReader::createByFile($path));
    }

    /**
     * @param int $maxCost nejdražší soubor, který se ještě vejde do dílu
     * @param \Closure():string $tempFile
     * @throws CrossReferenceException COMPRESSED_XREF: soubor může zpřístupnit převod
     */
    public static function prepare(string $path, bool $signed, int $maxCost, \Closure $tempFile): MergeSource
    {
        try {
            return (new self($path))->read($signed, $maxCost, $tempFile);
        } catch (CrossReferenceException $e) {
            if ($e->getCode() === CrossReferenceException::COMPRESSED_XREF) {
                throw $e;
            }
            return MergeSource::skipped($e->getCode() === CrossReferenceException::ENCRYPTED ? MergeSource::ENCRYPTED : MergeSource::DAMAGED);
        } catch (\Exception | \TypeError) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
    }

    /** @param \Closure():string $tempFile */
    private function read(bool $signed, int $maxCost, \Closure $tempFile): MergeSource
    {
        $reader = new PdfReader($this->parser);
        $count = $reader->getPageCount();
        if ($count < 1) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        if ($count * DocumentMergeLimits::PAGE_COST > $maxCost) {
            return MergeSource::skipped(MergeSource::TOO_LARGE);
        }
        $form = $this->resolve(PdfDictionary::get($this->parser->getCatalog(), 'AcroForm'));
        $stale = $form instanceof PdfDictionary && $this->isTrue($form, 'NeedAppearances');
        if ($this->isTrue($this->parser->getCatalog(), 'NeedsRendering')) {
            $this->missing[] = 'obsah dynamického formuláře XFA, na stranách je jen výzva k otevření v jiném programu';
        }
        $overlays = [];
        $joined = [];
        for ($n = 1; $n <= $count; $n++) {
            $page = $reader->getPage($n);
            $size = $page->getWidthAndHeight();
            if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
                return MergeSource::skipped(MergeSource::DAMAGED);
            }
            $this->countObjects($page->getAttribute('Resources'));
            if ($this->checkContents($page, $n)) {
                $joined[$n] = $page;
            }
            $annotations = PdfAnnotations::of($page, $n, $this->parser, $stale);
            array_push($this->values, ...$annotations->values);
            array_push($this->missing, ...$annotations->missing);
            foreach ($annotations->drawings as $drawing) {
                try {
                    $this->countObjects(PdfIndirectObjectReference::create($drawing[0], 0));
                    $overlays[$n][] = $drawing;
                } catch (\Exception) {
                    $this->missing[] = 'strana ' . $n . ', anotace s nečitelným vzhledem';
                }
            }
            if (count($this->seen) * DocumentMergeLimits::OBJECT_COST > $maxCost) {
                return MergeSource::skipped(MergeSource::TOO_LARGE);
            }
        }
        $path = $this->path;
        $map = [];
        if ($overlays !== [] || $joined !== []) {
            $path = $tempFile();
            $map = $this->writeCopy($path, $reader, $count, $overlays, $joined);
        }
        $source = MergeSource::copy($path, $count, $signed, count($this->seen), $map, $this->values, $this->missing);
        return $source->cost > $maxCost ? MergeSource::skipped(MergeSource::TOO_LARGE) : $source;
    }

    /**
     * Ověří, že obsah strany jde rozbalit.
     *
     * @return bool obsah je z víc proudů a na spojení v paměti moc velký
     */
    private function checkContents(Page $page, int $number): bool
    {
        $streams = $this->contents($page);
        $bytes = 0;
        foreach ($streams as $stream) {
            // Proud, který nejde ani přečíst, znamená poškozený soubor; ten by nezkopírovalo ani FPDI.
            $stream->getStream();
            if (!$this->inflate($stream, static function (string $chunk) use (&$bytes): void {
                $bytes += strlen($chunk);
            })) {
                $this->missing[] = 'strana ' . $number . ', část obsahu, kterou nejde rozbalit';
            }
        }
        return count($streams) > 1 && $bytes > self::JOIN_BYTES;
    }

    /** @return list<PdfStream> */
    private function contents(Page $page): array
    {
        $contents = $this->resolve(PdfDictionary::get($page->getPageDictionary(), 'Contents'));
        if ($contents instanceof PdfNull) {
            return [];
        }
        $streams = array_map($this->resolve(...), $contents instanceof PdfArray ? $contents->value : [$contents]);
        return array_map(PdfStream::ensure(...), array_values(array_filter($streams, static fn (PdfType $s): bool => !$s instanceof PdfNull)));
    }

    /**
     * Rozbalí proud po částech, takže velikost obsahu neomezuje paměť.
     *
     * @param \Closure(string):void $write
     */
    private function inflate(PdfStream $stream, \Closure $write): bool
    {
        $filter = $this->resolve(PdfDictionary::get($stream->value, 'Filter'));
        if ($filter instanceof PdfArray && count($filter->value) === 1) {
            $filter = $this->resolve($filter->value[0]);
        }
        $parameters = $this->resolve(PdfDictionary::get($stream->value, 'DecodeParms'));
        if ($filter instanceof PdfName && in_array($filter->value, ['FlateDecode', 'Fl'], true) && $parameters instanceof PdfNull) {
            $data = $stream->getStream();
            $context = inflate_init(ZLIB_ENCODING_DEFLATE);
            for ($offset = 0, $length = strlen($data); $offset < $length && inflate_get_status($context) !== ZLIB_STREAM_END; $offset += self::CHUNK) {
                $chunk = @inflate_add($context, substr($data, $offset, self::CHUNK));
                if ($chunk === false) {
                    return false;
                }
                $write($chunk);
            }
            return inflate_get_status($context) === ZLIB_STREAM_END;
        }
        try {
            $write($stream->getUnfilteredStream());
            return $parameters instanceof PdfNull;
        } catch (\Exception) {
            return false;
        }
    }

    /** Přečte všechny objekty, které se se stranou kopírují (písma, obrázky); nečitelný objekt je výjimka. */
    private function countObjects(?PdfType $value): void
    {
        $stack = $value === null ? [] : [$value];
        while (($value = array_pop($stack)) !== null) {
            if ($value instanceof PdfIndirectObjectReference) {
                if (isset($this->seen[$value->value])) {
                    continue;
                }
                $this->seen[$value->value] = true;
                try {
                    $stack[] = $this->parser->getIndirectObject($value->value)->value;
                } catch (CrossReferenceException $e) {
                    // Odkaz na neexistující objekt je podle normy null a FPDI ho tak i zapíše.
                    if ($e->getCode() !== CrossReferenceException::OBJECT_NOT_FOUND) {
                        throw $e;
                    }
                }
            } elseif ($value instanceof PdfStream) {
                $value->getStream();
                $stack[] = $value->value;
            } elseif ($value instanceof PdfDictionary || $value instanceof PdfArray) {
                foreach ($value->value as $item) {
                    if ($item instanceof PdfType) {
                        $stack[] = $item;
                    }
                }
            }
        }
    }

    /**
     * Pracovní kopie s přírůstkovou aktualizací: strany anotací na konci dokumentu a spojené obsahy.
     *
     * @param array<int, list<array{0:int,1:list<float>}>> $overlays
     * @param array<int, Page> $joined
     * @return array<int,int> strana → strana s jejími anotacemi
     */
    private function writeCopy(string $target, PdfReader $reader, int $count, array $overlays, array $joined): array
    {
        $header = max(0, (int) strpos((string) file_get_contents($this->path, false, null, 0, 1024), '%PDF-'));
        // Odkazy se počítají od hlavičky PDF, některé soubory s bajty před ní je ale počítají od začátku.
        foreach (array_unique([$header, 0]) as $base) {
            if (!copy($this->path, $target)) {
                throw new \RuntimeException('Pracovní kopii PDF nelze uložit.');
            }
            $map = $this->append($target, $base, $reader, $count, $overlays, $joined);
            try {
                $check = new PdfReader(new PdfParser(StreamReader::createByFile($target)));
                if ($check->getPageCount() === $count + count($map)) {
                    foreach ($map as $page) {
                        $check->getPage($page)->getWidthAndHeight();
                    }
                    return $map;
                }
            } catch (\Exception) {
                // Zkusí se druhý způsob počítání odkazů.
            } finally {
                unset($check);
                gc_collect_cycles();
            }
        }
        throw new \RuntimeException('Pracovní kopii PDF nejde přečíst.');
    }

    /**
     * @param array<int, list<array{0:int,1:list<float>}>> $overlays
     * @param array<int, Page> $joined
     * @return array<int,int>
     */
    private function append(string $target, int $base, PdfReader $reader, int $count, array $overlays, array $joined): array
    {
        $trailer = $this->parser->getCrossReference()->getTrailer();
        $size = PdfNumeric::ensure($this->resolve(PdfDictionary::get($trailer, 'Size')))->value;
        $tail = (string) file_get_contents($this->path, false, null, max(0, (int) filesize($this->path) - 5500));
        if (preg_match_all('/startxref\s+(\d+)/', $tail, $m) < 1) {
            throw new \RuntimeException('PDF nemá startxref.');
        }
        $previous = (int) end($m[1]);
        $file = fopen($target, 'ab');
        if ($file === false) {
            throw new \RuntimeException('Pracovní kopii PDF nelze uložit.');
        }
        $offsets = [];
        $next = max((int) $size, max(array_keys($this->seen) ?: [0])) + self::OBJECT_GAP;
        $position = (int) filesize($this->path);
        $write = static function (string $bytes) use ($file, &$position): void {
            if (fwrite($file, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Pracovní kopii PDF nelze uložit.');
            }
            $position += strlen($bytes);
        };
        $object = static function (int $number, string $body) use ($write, &$offsets, &$position, $base): void {
            $offsets[$number] = $position - $base;
            $write($number . " 0 obj\n" . $body . "\nendobj\n");
        };
        try {
            $write("\n");
            foreach ($joined as $page) {
                $stream = $next++;
                $length = $next++;
                $offsets[$stream] = $position - $base;
                $write($stream . " 0 obj\n<</Filter/FlateDecode/Length {$length} 0 R>>\nstream\n");
                $start = $position;
                $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
                foreach ($this->contents($page) as $part) {
                    $this->inflate($part, static fn (string $chunk) => $write(deflate_add($deflate, $chunk, ZLIB_NO_FLUSH)));
                    // Proudy odděluje mezera, příkaz přes hranici dvou proudů jít nesmí.
                    $write(deflate_add($deflate, "\n", ZLIB_NO_FLUSH));
                }
                $write(deflate_add($deflate, '', ZLIB_FINISH));
                $bytes = $position - $start;
                $write("\nendstream\nendobj\n");
                $object($length, (string) $bytes);
                $dictionary = clone $page->getPageDictionary();
                $dictionary->value['Contents'] = PdfIndirectObjectReference::create($stream, 0);
                $object($page->getPageObject()->objectNumber, self::serialize($dictionary));
            }
            $map = [];
            $kids = [];
            $rootReference = PdfDictionary::get($this->parser->getCatalog(), 'Pages');
            if ($overlays !== [] && !$rootReference instanceof PdfIndirectObjectReference) {
                throw new \RuntimeException('Strom stran není samostatný objekt.');
            }
            foreach ($overlays as $n => $drawings) {
                $page = $reader->getPage($n);
                $box = $page->getBoundary();
                $names = $commands = '';
                foreach ($drawings as $i => [$number, $matrix]) {
                    $names .= "/A{$i} {$number} 0 R";
                    $commands .= 'q ' . implode(' ', array_map(self::number(...), $matrix)) . " cm /A{$i} Do Q\n";
                }
                $contents = $next++;
                $object($contents, '<</Length ' . strlen($commands) . ">>\nstream\n" . $commands . "\nendstream");
                $corners = '[' . implode(' ', array_map(self::number(...), [$box->getLlx(), $box->getLly(), $box->getUrx(), $box->getUry()])) . ']';
                $object($next, '<</Type/Page/Parent ' . $rootReference->value . ' 0 R/MediaBox' . $corners . '/CropBox' . $corners
                    . '/Rotate ' . $page->getRotation() . '/Resources<</XObject<<' . $names . '>>>>/Contents ' . $contents . ' 0 R>>');
                $kids[] = PdfIndirectObjectReference::create($next++, 0);
                $map[$n] = $count + count($kids);
            }
            if ($kids !== []) {
                $root = clone PdfDictionary::ensure($this->resolve($rootReference));
                $children = PdfArray::ensure($this->resolve(PdfDictionary::get($root, 'Kids')))->value;
                $root->value['Kids'] = PdfArray::create([...$children, ...$kids]);
                $root->value['Count'] = PdfNumeric::create($count + count($kids));
                $object($rootReference->value, self::serialize($root));
            }
            ksort($offsets);
            $xref = $position - $base;
            $write("xref\n");
            foreach ($offsets as $number => $offset) {
                $write(sprintf("%d 1\n%010d 00000 n \n", $number, $offset));
            }
            $write("trailer\n<</Size {$next}/Prev {$previous}/Root " . self::serialize(PdfDictionary::get($trailer, 'Root')) . ">>\nstartxref\n{$xref}\n%%EOF\n");
            return $map;
        } finally {
            fclose($file);
        }
    }

    private static function serialize(PdfType $value): string
    {
        return match (true) {
            $value instanceof PdfNumeric                 => self::number($value->value),
            $value instanceof PdfName                    => '/' . $value->value,
            $value instanceof PdfString                  => '(' . $value->value . ')',
            $value instanceof PdfHexString               => '<' . $value->value . '>',
            $value instanceof PdfBoolean                 => $value->value ? 'true' : 'false',
            $value instanceof PdfNull                    => 'null',
            $value instanceof PdfIndirectObjectReference => $value->value . ' ' . $value->generationNumber . ' R',
            $value instanceof PdfToken                   => $value->value,
            $value instanceof PdfArray                   => '[' . implode(' ', array_map(self::serialize(...), $value->value)) . ']',
            $value instanceof PdfDictionary              => '<<' . implode(' ', array_map(static fn (string|int $k, PdfType $v): string => '/' . $k . ' ' . self::serialize($v),
                array_keys($value->value), $value->value)) . '>>',
            default                                      => throw new \UnexpectedValueException('Neočekávaný typ objektu PDF.'),
        };
    }

    private static function number(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    private function isTrue(PdfDictionary $dictionary, string $key): bool
    {
        $value = $this->resolve(PdfDictionary::get($dictionary, $key));
        return $value instanceof PdfBoolean && $value->value;
    }

    private function resolve(PdfType $value): PdfType
    {
        return PdfType::resolve($value, $this->parser);
    }
}
