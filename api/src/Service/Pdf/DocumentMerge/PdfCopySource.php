<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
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
    /** Malý vstup, protože se může rozbalit na tisícinásobek. */
    private const CHUNK = 8192;
    private const TICK_OBJECTS = 200;
    private const TICK_BYTES = 16 * 1024 * 1024;
    /** Kolik údajů jednoho souboru se vypíše slovy. */
    private const MAX_VALUES = 500;
    /** Čísla nových objektů začínají vysoko nad velikostí, kterou soubor uvádí (nemusí být pravdivá). */
    private const OBJECT_GAP = 1_000_000;

    private PdfParser $parser;
    /** @var array<int,true> */
    private array $seen = [];
    /** @var list<string> */
    private array $values = [];
    /** @var list<string> */
    private array $missing = [];
    /** @var array<int, array{0:int,1:int,2:bool}> proud obsahu → [velikost, velikost po rozbalení, jde rozbalit] */
    private array $measured = [];
    private int $inflated = 0;
    private int $untilTick = self::TICK_BYTES;
    private int $joinedBytes = 0;
    /** Obsah společný víc stranám se do výsledku zapíše u každé z nich. */
    private int $repeatedBytes = 0;

    /** @param \Closure():void $tick */
    private function __construct(private readonly string $path, private readonly \Closure $tick)
    {
        $this->parser = new PdfParser(PdfStreamReader::open($path));
    }

    /**
     * @param int $maxCost nejdražší soubor, který se ještě vejde do dílu
     * @param \Closure():string $tempFile
     * @param \Closure():void $tick
     * @throws CrossReferenceException COMPRESSED_XREF: soubor může zpřístupnit převod
     */
    public static function prepare(string $path, bool $signed, int $maxCost, \Closure $tempFile, \Closure $tick): MergeSource
    {
        try {
            return (new self($path, $tick))->read($signed, $maxCost, $tempFile);
        } catch (CrossReferenceException $e) {
            if ($e->getCode() === CrossReferenceException::COMPRESSED_XREF) {
                throw $e;
            }
            return MergeSource::skipped($e->getCode() === CrossReferenceException::ENCRYPTED ? MergeSource::ENCRYPTED : MergeSource::DAMAGED);
        } catch (DocumentMergeException $e) {
            throw $e;
        } catch (\OverflowException) {
            return MergeSource::skipped(MergeSource::TOO_LARGE);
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
        $numbers = $this->pageNumbers($count);
        if (count($numbers) !== $count) {
            return MergeSource::skipped(MergeSource::DAMAGED);
        }
        $form = $this->resolve(PdfDictionary::get($this->parser->getCatalog(), 'AcroForm'));
        $stale = $form instanceof PdfDictionary && $this->isTrue($form, 'NeedAppearances');
        if ($this->isTrue($this->parser->getCatalog(), 'NeedsRendering')) {
            $this->missing[] = 'obsah dynamického formuláře XFA, na stranách je jen výzva k otevření v jiném programu';
        }
        $layers = PdfLayers::of($this->parser->getCatalog(), $this->resolve(...));
        $overlays = [];
        $joined = [];
        $drawn = $entries = 0;
        $maxObjects = intdiv($maxCost, DocumentMergeLimits::OBJECT_COST);
        for ($n = 1; $n <= $count; $n++) {
            ($this->tick)();
            $page = $reader->getPage($n);
            // Při nesprávných počtech ve stromu stran FPDI některou stranu vynechá a jinou zopakuje.
            if ($page->getPageObject()->objectNumber !== $numbers[$n - 1]) {
                return MergeSource::skipped(MergeSource::DAMAGED);
            }
            $size = $page->getWidthAndHeight();
            if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
                return MergeSource::skipped(MergeSource::DAMAGED);
            }
            $this->countObjects($page->getAttribute('Resources'));
            if ($this->checkContents($page, $n)) {
                $joined[$n] = $page;
            }
            $annotations = PdfAnnotations::of($page, $n, $this->parser, $stale, $layers, self::MAX_VALUES - count($this->values), $maxObjects - $drawn, $maxObjects - $entries, $this->tick);
            $drawn += count($annotations->drawings);
            $entries += $annotations->entries;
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
            if (count($this->seen) + $drawn > $maxObjects) {
                return MergeSource::skipped(MergeSource::TOO_LARGE);
            }
        }
        if (array_intersect_key($layers->hidden, $this->seen) !== []) {
            $this->missing[] = 'obsah vypnuté vrstvy, který originál neukazuje, je na kopii vidět';
        }
        $path = $this->path;
        $map = [];
        if ($overlays !== [] || $joined !== []) {
            $copy = $tempFile();
            try {
                $map = $this->writeCopy($copy, $reader, $count, $overlays, $joined, $maxCost);
                $path = $copy;
            } catch (DocumentMergeException | \OverflowException $e) {
                throw $e;
            } catch (\Exception $e) {
                if ($joined !== []) {
                    throw $e;
                }
                $pages = array_keys($overlays);
                $this->missing[] = 'vyplněná pole, razítka a poznámky (strana ' . implode(', ', array_slice($pages, 0, 20)) . (count($pages) > 20 ? ' a další' : '') . ')';
            }
        }
        $source = MergeSource::copy($path, $count, $signed, count($this->seen) + $drawn, $map, $this->values, array_values(array_unique($this->missing)), $this->repeatedBytes);
        return $source->cost > $maxCost ? MergeSource::skipped(MergeSource::TOO_LARGE) : $source;
    }

    /**
     * Čísla objektů stran v pořadí podle stromu, bez ohledu na počty, které soubor uvádí.
     *
     * @return list<int> nejvýš o jednu víc než očekávaný počet
     */
    private function pageNumbers(int $expected): array
    {
        $pages = [];
        $nodes = [];
        $stack = [PdfDictionary::get($this->parser->getCatalog(), 'Pages')];
        while (($value = array_pop($stack)) !== null && count($pages) <= $expected) {
            ($this->tick)();
            $number = $value instanceof PdfIndirectObjectReference ? $value->value : null;
            $node = PdfDictionary::ensure($this->resolve($value));
            if (!isset($node->value['Kids'])) {
                $pages[] = (int) $number;
                continue;
            }
            if ($number !== null && isset($nodes[$number])) {
                throw new \LengthException('Strom stran je zacyklený.');
            }
            $nodes[(int) $number] = true;
            array_push($stack, ...array_reverse(PdfArray::ensure($this->resolve($node->value['Kids']))->value));
        }
        return $pages;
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
        $complete = true;
        foreach ($streams as [$id, $stream]) {
            $known = $id !== null && isset($this->measured[$id]);
            [$raw, $size, $ok] = $known ? $this->measured[$id] : $this->measure($stream);
            if ($id !== null) {
                $this->measured[$id] = [$raw, $size, $ok];
            }
            if ($known) {
                $this->repeatedBytes += $raw;
            }
            $bytes += $size;
            $complete = $complete && $ok;
        }
        if (!$complete) {
            $this->missing[] = 'strana ' . $number . ', část obsahu, kterou nejde rozbalit';
        }
        if (count($streams) < 2) {
            return false;
        }
        $this->joinedBytes += $bytes;
        return $this->joinedBytes > DocumentMergeLimits::JOIN_BYTES;
    }

    /** @return array{0:int,1:int,2:bool} [velikost, velikost po rozbalení, jde rozbalit] */
    private function measure(PdfStream $stream): array
    {
        // Proud, který nejde ani přečíst, znamená poškozený soubor; ten by nezkopírovalo ani FPDI.
        $raw = strlen($stream->getStream());
        $size = 0;
        $ok = $this->inflate($stream, static function (string $chunk) use (&$size): void {
            $size += strlen($chunk);
        });
        return [$raw, $size, $ok];
    }

    /** @return list<array{0:?int, 1:PdfStream}> čísla objektů a proudy obsahu strany */
    private function contents(Page $page): array
    {
        $contents = PdfDictionary::get($page->getPageDictionary(), 'Contents');
        $value = $this->resolve($contents);
        $streams = [];
        foreach ($value instanceof PdfArray ? $value->value : [$contents] as $item) {
            $stream = $this->resolve($item);
            if (!$stream instanceof PdfNull) {
                $streams[] = [$item instanceof PdfIndirectObjectReference ? $item->value : null, PdfStream::ensure($stream)];
            }
        }
        return $streams;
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
        $plain = $this->hasNoPredictor(PdfDictionary::get($stream->value, 'DecodeParms'));
        if ($plain && $filter instanceof PdfName && in_array($filter->value, ['FlateDecode', 'Fl'], true)) {
            $data = $stream->getStream();
            $context = inflate_init(ZLIB_ENCODING_DEFLATE);
            for ($offset = 0, $length = strlen($data); $offset < $length && inflate_get_status($context) !== ZLIB_STREAM_END; $offset += self::CHUNK) {
                $chunk = @inflate_add($context, substr($data, $offset, self::CHUNK));
                if ($chunk === false) {
                    return false;
                }
                $this->count(strlen($chunk));
                $write($chunk);
            }
            return inflate_get_status($context) === ZLIB_STREAM_END;
        }
        $data = $stream->getStream();
        if ($filter instanceof PdfNull || strlen($data) > DocumentMergeLimits::OTHER_FILTER_BYTES) {
            $this->count(strlen($data));
            $write($data);
            return $filter instanceof PdfNull || $plain;
        }
        try {
            $data = $stream->getUnfilteredStream();
        } catch (\Exception) {
            return false;
        }
        $this->count(strlen($data));
        $write($data);
        return $plain;
    }

    private function count(int $bytes): void
    {
        $this->inflated += $bytes;
        if ($this->inflated > DocumentMergeLimits::INFLATED_BYTES) {
            throw new \OverflowException('Obsah stran je po rozbalení příliš velký.');
        }
        $this->untilTick -= $bytes;
        if ($this->untilTick <= 0) {
            $this->untilTick = self::TICK_BYTES;
            ($this->tick)();
        }
    }

    /** Parametry komprese, které na obsahu nic nemění. */
    private function hasNoPredictor(PdfType $parameters): bool
    {
        $parameters = $this->resolve($parameters);
        if ($parameters instanceof PdfArray) {
            return array_all($parameters->value, $this->hasNoPredictor(...));
        }
        if (!$parameters instanceof PdfDictionary) {
            return true;
        }
        $predictor = $this->resolve(PdfDictionary::get($parameters, 'Predictor'));
        return !$predictor instanceof PdfNumeric || (int) $predictor->value === 1;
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
                if (count($this->seen) % self::TICK_OBJECTS === 0) {
                    ($this->tick)();
                }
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
    private function writeCopy(string $target, PdfReader $reader, int $count, array $overlays, array $joined, int $maxBytes): array
    {
        $header = max(0, (int) strpos((string) file_get_contents($this->path, false, null, 0, 1024), '%PDF-'));
        // Odkazy se počítají od hlavičky PDF, některé soubory s bajty před ní je ale počítají od začátku.
        foreach (array_unique([$header, 0]) as $base) {
            if (!@copy($this->path, $target)) {
                throw DocumentMergeException::failed('Pracovní kopii PDF nelze uložit.');
            }
            $map = $this->append($target, $base, $reader, $count, $overlays, $joined, $maxBytes);
            try {
                $check = new PdfReader(new PdfParser(PdfStreamReader::open($target)));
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
    private function append(string $target, int $base, PdfReader $reader, int $count, array $overlays, array $joined, int $maxBytes): array
    {
        $trailer = $this->parser->getCrossReference()->getTrailer();
        $size = $this->resolve(PdfDictionary::get($trailer, 'Size'));
        $size = $size instanceof PdfNumeric ? (int) $size->value : 0;
        $tail = (string) file_get_contents($this->path, false, null, max(0, (int) filesize($this->path) - 5500));
        if (preg_match_all('/startxref\s+(\d+)/', $tail, $m) < 1) {
            throw new \RuntimeException('PDF nemá startxref.');
        }
        $previous = (int) end($m[1]);
        $file = fopen($target, 'ab');
        if ($file === false) {
            throw DocumentMergeException::failed('Pracovní kopii PDF nelze uložit.');
        }
        $offsets = [];
        $next = max($size, max(array_keys($this->seen) ?: [0])) + self::OBJECT_GAP;
        $position = (int) filesize($this->path);
        $write = static function (string $bytes) use ($file, &$position, $maxBytes): void {
            if ($position + strlen($bytes) > $maxBytes) {
                throw new \OverflowException('Pracovní kopie PDF je příliš velká.');
            }
            if (@fwrite($file, $bytes) !== strlen($bytes)) {
                throw DocumentMergeException::failed('Pracovní kopii PDF nelze uložit.');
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
                foreach ($this->contents($page) as [, $part]) {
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
                $object($page->getPageObject()->objectNumber, PdfSyntax::serialize($dictionary));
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
                    $commands .= 'q ' . implode(' ', array_map(PdfSyntax::number(...), $matrix)) . " cm /A{$i} Do Q\n";
                }
                $contents = $next++;
                $object($contents, '<</Length ' . strlen($commands) . ">>\nstream\n" . $commands . "\nendstream");
                $corners = '[' . implode(' ', array_map(PdfSyntax::number(...), [$box->getLlx(), $box->getLly(), $box->getUrx(), $box->getUry()])) . ']';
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
                $object($rootReference->value, PdfSyntax::serialize($root));
            }
            ksort($offsets);
            $xref = $position - $base;
            $write("xref\n");
            foreach ($offsets as $number => $offset) {
                $write(sprintf("%d 1\n%010d 00000 n \n", $number, $offset));
            }
            $write("trailer\n<</Size {$next}/Prev {$previous}/Root " . PdfSyntax::serialize(PdfDictionary::get($trailer, 'Root')) . ">>\nstartxref\n{$xref}\n%%EOF\n");
            return $map;
        } finally {
            fclose($file);
        }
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
