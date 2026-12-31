<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use MyInvoice\Service\Import\PdfStandardDecryptor;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObject;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfToken;
use setasign\Fpdi\PdfParser\Type\PdfType;

/**
 * Pracovní kopie PDF, které bezplatné FPDI nepřečte: s komprimovanou nebo hybridní tabulkou odkazů
 * (PDF 1.5 a novější) a zašifrované, které jde otevřít bez hesla. Heslo vlastníka totiž jen omezuje
 * oprávnění a faktury tak zamykají některé fakturační systémy. Klíč z prázdného hesla počítá
 * {@see PdfStandardDecryptor}, jiné heslo se nezkouší.
 *
 * Tabulku odkazů si třída čte sama a objekty potřebné ke kopírování stran zapíše do nového PDF
 * beze změny obsahu, takže se nic neztratí ani z formulářových polí.
 */
final class PdfRewriter
{
    /** Z katalogu se přenáší jen to, co ovlivní vzhled stran; přílohy ani metadata ne. */
    private const CATALOG_KEYS = ['Type', 'Pages', 'AcroForm', 'NeedsRendering', 'OCProperties'];
    private const MAX_REFERENCES = 32;
    /** Nejdelší řádek tabulky odkazů: tři osmibajtová čísla a prediktor, v textové podobě 20 bajtů. */
    private const XREF_ROW_BYTES = 25;
    private const MAX_TREE_DEPTH = 100;
    /** Paměť na záznam o poloze objektu v object streamu. */
    private const POSITION_BYTES = 64;
    /** Rychlost RC4 v PHP (B/s), opatrně; uvnitř jednoho proudu se čas ani zrušení ověřit nedá. */
    private const RC4_SPEED = 4 * 1024 * 1024;
    /** Data proudu při čtení; u šifrovaného i kopie bez inicializačního vektoru a výsledek. S rezervou. */
    private const MEMORY_PER_BYTE = 2.2;
    private const MEMORY_PER_ENCRYPTED_BYTE = 3.5;
    private const MEMORY_RESERVE = 32 * 1024 * 1024;

    private PdfParser $parser;
    private int $base = 0;
    /** @var array<int, array{0:int,1:int,2:int}> objekt → [druh 1 = v souboru, 2 = v object streamu; pozice; generace nebo pořadí] */
    private array $entries = [];
    private ?PdfDictionary $trailer = null;
    /** @var array<int, array{0:PdfParser, 1:array<int,int>, 2:int}> obsah, pozice objektů a velikost v paměti */
    private array $objectStreams = [];
    /** @var array<int,true> object streamy, které se právě čtou */
    private array $opening = [];
    private ?PdfStandardDecryptor $decryptor = null;
    private bool $rc4 = false;

    /** @param \Closure():void $tick */
    private function __construct(
        private readonly string $path,
        private readonly float $deadline,
        private readonly int $maxObjects,
        private readonly \Closure $tick,
    ) {
        $this->parser = new PdfParser(PdfStreamReader::open($path));
    }

    /**
     * @param float $seconds nejdelší doba; RC4 počítá PHP, řádově jednotky MB za sekundu
     * @param int $maxObjects víc objektů by se nevešlo do paměti
     * @param \Closure():void $tick
     * @return ?string null = v cílovém souboru je kopie, jinak důvod {@see MergeSource::REASONS}
     */
    public static function rewrite(string $source, string $target, float $seconds, int $maxObjects, \Closure $tick): ?string
    {
        try {
            return (new self($source, microtime(true) + $seconds, $maxObjects, $tick))->write($target);
        } catch (DocumentMergeException $e) {
            throw $e;
        } catch (\OverflowException) {
            return MergeSource::TOO_LARGE;
        } catch (\Exception | \TypeError | \ValueError) {
            return MergeSource::DAMAGED;
        }
    }

    /** Zrušení a čas; víc než povolenou dobu soubor nedostane. */
    private function check(): void
    {
        ($this->tick)();
        if (microtime(true) > $this->deadline) {
            throw new \OverflowException('Převod PDF trvá příliš dlouho.');
        }
    }

    private function write(string $target): ?string
    {
        $this->readEntries();
        $trailer = $this->trailer ?? throw new \UnexpectedValueException('PDF nemá trailer.');
        if (isset($trailer->value['Encrypt'])) {
            $encryption = $this->resolve($trailer->value['Encrypt']);
            if (!$encryption instanceof PdfDictionary || !$this->isSupported($encryption)) {
                return MergeSource::UNKNOWN_ENCRYPTION;
            }
            // Dešifrátor hledá slovník a identifikátor v celém souboru; dostane jen je, aby se velké PDF nečetlo do paměti.
            $id = $this->resolve(PdfDictionary::get($trailer, 'ID'));
            $this->decryptor = PdfStandardDecryptor::fromPdf("%PDF-1.7\n1 0 obj\n" . $this->direct($encryption) . "\nendobj\ntrailer\n<</ID "
                . ($id instanceof PdfArray ? $this->direct($id) : '[]') . '/Encrypt 1 0 R>>');
            if ($this->decryptor === null) {
                return MergeSource::ENCRYPTED;
            }
        }
        $perByte = $this->decryptor === null ? self::MEMORY_PER_BYTE : self::MEMORY_PER_ENCRYPTED_BYTE;

        $file = fopen($target, 'wb');
        if ($file === false) {
            throw DocumentMergeException::failed('Pracovní kopii PDF nelze uložit.');
        }
        $position = 0;
        $write = static function (string $bytes) use ($file, &$position): void {
            if (@fwrite($file, $bytes) !== strlen($bytes)) {
                throw DocumentMergeException::failed('Pracovní kopii PDF nelze uložit.');
            }
            $position += strlen($bytes);
        };
        try {
            $write("%PDF-1.7\n%\xE2\xE3\xCF\xD3\n");
            $root = PdfDictionary::get($trailer, 'Root');
            if (!$root instanceof PdfIndirectObjectReference) {
                throw new \UnexpectedValueException('PDF nemá katalog.');
            }
            $tree = [];
            $pages = PdfDictionary::get(PdfDictionary::ensure($this->object($root->value)[0]), 'Pages');
            if ($pages instanceof PdfIndirectObjectReference) {
                $this->countLeaves($pages->value, $tree, 0);
            }
            $offsets = [];
            $queue = [$root->value];
            // Souvislá nová čísla: s tabulkou odkazů o mnoha částech pracuje FPDI velmi pomalu.
            $numbers = [$root->value => 1];
            while (($number = array_pop($queue)) !== null) {
                $this->check();
                [$value, $generation, $encrypted] = $this->object($number);
                if ($number === $root->value) {
                    $value = PdfDictionary::create(array_intersect_key(PdfDictionary::ensure($value)->value, array_flip(self::CATALOG_KEYS)));
                }
                $dictionary = $value instanceof PdfStream ? $value->value : $value;
                if ($dictionary instanceof PdfDictionary) {
                    $this->strip($dictionary);
                    if (isset($tree[$number])) {
                        $dictionary->value['Kids'] = PdfArray::create($tree[$number][0]);
                        $dictionary->value['Count'] = PdfNumeric::create($tree[$number][1]);
                    }
                }
                foreach (self::references($dictionary) as $reference) {
                    if (!isset($numbers[$reference])) {
                        $numbers[$reference] = count($numbers) + 1;
                        $queue[] = $reference;
                        if (count($numbers) > $this->maxObjects) {
                            throw new \OverflowException('PDF má příliš mnoho objektů.');
                        }
                    }
                }
                $decrypt = fn (string $bytes): string => $encrypted ? $this->decrypt($bytes, $number, $generation) : $bytes;
                if ($dictionary instanceof PdfDictionary && isset($dictionary->value['ByteRange'])) {
                    // Hodnota podpisu se nešifruje a na straně není vidět.
                    unset($dictionary->value['Contents']);
                }
                $offsets[$numbers[$number]] = $position;
                $write($numbers[$number] . " 0 obj\n");
                if ($value instanceof PdfStream) {
                    if ($this->decryptor !== null && $this->usesCryptFilter($dictionary)) {
                        return MergeSource::UNKNOWN_ENCRYPTION;
                    }
                    $length = $this->length($value);
                    if ($this->rc4 && $length / self::RC4_SPEED > $this->deadline - microtime(true)) {
                        return MergeSource::TOO_LARGE;
                    }
                    $free = DocumentMergeLimits::freeMemory();
                    if ($free !== null && $length * $perByte + self::MEMORY_RESERVE > $free) {
                        return MergeSource::TOO_LARGE;
                    }
                    $data = $value->getStream();
                    // Nepravdivou délku pozná až načtení proudu.
                    if ($free !== null && strlen($data) > $length && strlen($data) * $perByte + self::MEMORY_RESERVE > $free) {
                        return MergeSource::TOO_LARGE;
                    }
                    $data = $decrypt($data);
                    $dictionary->value['Length'] = PdfNumeric::create(strlen($data));
                    $write(PdfSyntax::serialize($dictionary, $decrypt, $numbers) . "\nstream\n");
                    $write($data);
                    unset($data);
                    $write("\nendstream\nendobj\n");
                } else {
                    $write(PdfSyntax::serialize($value, $decrypt, $numbers) . "\nendobj\n");
                }
            }
            ksort($offsets);
            $xref = $position;
            $write("xref\n0 " . (count($offsets) + 1) . "\n0000000000 65535 f \n");
            foreach ($offsets as $offset) {
                $write(sprintf("%010d 00000 n \n", $offset));
            }
            $write("trailer\n<</Size " . (count($offsets) + 1) . "/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF\n");
            return null;
        } finally {
            fclose($file);
        }
    }

    /**
     * Vynechá, co na vzhled nemá vliv a může mít vlastní šifrování: metadata, přiložený soubor a data
     * formuláře XFA. Ve slovníku zdrojů jsou klíče libovolná jména, rozhoduje proto druh slovníku.
     */
    private function strip(PdfDictionary $dictionary): void
    {
        $values = &$dictionary->value;
        if (isset($values['Fields'])) {
            unset($values['XFA']);
        }
        if (isset($values['FS']) && $this->name(PdfDictionary::get($dictionary, 'Subtype')) === 'FileAttachment') {
            unset($values['FS']);
        }
        if (isset($values['Metadata'])) {
            $target = isset($values['Type']) ? null : $this->resolve($values['Metadata']);
            if ($target === null || ($target instanceof PdfStream && $this->name(PdfDictionary::get($target->value, 'Type')) === 'Metadata')) {
                unset($values['Metadata']);
            }
        }
    }

    /**
     * Strom stran bez prázdných uzlů a se skutečnými počty; podle nesprávných by FPDI některé strany
     * vynechalo a jiné zopakovalo.
     *
     * @param array<int, array{0:list<PdfType>, 1:int}> $tree uzel → potomci a počet stran
     */
    private function countLeaves(int $number, array &$tree, int $depth): int
    {
        $this->check();
        $node = PdfDictionary::ensure($this->object($number)[0]);
        if (!isset($node->value['Kids'])) {
            return 1;
        }
        if (isset($tree[$number]) || $depth > self::MAX_TREE_DEPTH) {
            throw new \LengthException('Strom stran je zacyklený.');
        }
        $tree[$number] = [[], 0];
        foreach (PdfArray::ensure($this->resolve($node->value['Kids']))->value as $kid) {
            $leaves = $this->countLeaves(PdfIndirectObjectReference::ensure($kid)->value, $tree, $depth + 1);
            if ($leaves > 0) {
                $tree[$number][0][] = $kid;
                $tree[$number][1] += $leaves;
            }
        }
        return $tree[$number][1];
    }

    private function decrypt(string $bytes, int $number, int $generation): string
    {
        return $this->decryptor === null || $bytes === '' ? $bytes
            : ($this->decryptor->decryptStream($bytes, $number, $generation) ?? throw new \UnexpectedValueException('Data PDF nejde dešifrovat.'));
    }

    /** Proudy i řetězce musí mít stejné šifrování, které dešifrátor umí. */
    private function isSupported(PdfDictionary $encryption): bool
    {
        $version = $this->resolve(PdfDictionary::get($encryption, 'V'));
        $version = $version instanceof PdfNumeric ? (int) $version->value : 0;
        $revision = $this->resolve(PdfDictionary::get($encryption, 'R'));
        $revision = $revision instanceof PdfNumeric ? (int) $revision->value : 0;
        $revisions = [1 => [2, 3], 2 => [2, 3], 4 => [4], 5 => [5, 6]];
        if ($this->name(PdfDictionary::get($encryption, 'Filter')) !== 'Standard' || !in_array($revision, $revisions[$version] ?? [], true)) {
            return false;
        }
        if ($version < 4) {
            $this->rc4 = true;
            return true;
        }
        $filter = $this->name(PdfDictionary::get($encryption, 'StmF'));
        $filters = $this->resolve(PdfDictionary::get($encryption, 'CF'));
        if ($filter === null || $filter !== $this->name(PdfDictionary::get($encryption, 'StrF')) || !$filters instanceof PdfDictionary) {
            return false;
        }
        $filter = $this->resolve(PdfDictionary::get($filters, $filter));
        $method = $filter instanceof PdfDictionary ? $this->name(PdfDictionary::get($filter, 'CFM')) : null;
        $this->rc4 = $method === 'V2';
        return in_array($method, $version === 4 ? ['V2', 'AESV2'] : ['AESV3'], true);
    }

    /** Vlastní šifrování jednoho proudu dešifrátor neumí. */
    private function usesCryptFilter(PdfDictionary $dictionary): bool
    {
        $filter = $this->resolve(PdfDictionary::get($dictionary, 'Filter'));
        foreach ($filter instanceof PdfArray ? $filter->value : [$filter] as $name) {
            if ($this->name($name) === 'Crypt') {
                return true;
            }
        }
        return false;
    }

    private function readEntries(): void
    {
        $size = (int) filesize($this->path);
        $tail = (string) file_get_contents($this->path, false, null, max(0, $size - 5500));
        if (preg_match_all('/startxref\s+(\d+)/', $tail, $m) < 1) {
            throw new \UnexpectedValueException('PDF nemá startxref.');
        }
        $start = (int) end($m[1]);
        $header = max(0, (int) strpos((string) file_get_contents($this->path, false, null, 0, 1024), '%PDF-'));
        foreach (array_unique([$header, 0]) as $base) {
            $this->base = $base;
            $this->entries = [];
            $this->trailer = null;
            try {
                $this->readSections($start);
                return;
            } catch (DocumentMergeException | \OverflowException $e) {
                throw $e;
            } catch (\Exception | \TypeError $e) {
                // Odkazy mohou být počítané i od začátku souboru, ne od hlavičky PDF.
            }
        }
        throw $e;
    }

    private function readSections(int $start): void
    {
        $queue = [$start];
        $seen = [];
        while (($offset = array_shift($queue)) !== null) {
            if (isset($seen[$offset])) {
                continue;
            }
            $seen[$offset] = true;
            $this->check();
            if (count($seen) > DocumentMergeLimits::XREF_SECTIONS) {
                throw new \LengthException('Tabulka odkazů má příliš mnoho částí.');
            }
            [$entries, $dictionary] = $this->readSection($offset);
            $this->trailer ??= $dictionary;
            $hybrid = PdfDictionary::get($dictionary, 'XRefStm');
            if ($hybrid instanceof PdfNumeric) {
                // Objekty z komprimované části uvádí hybridní tabulka jako volné, skutečnou pozici má až tato část.
                $used = array_filter($entries, static fn (array $e): bool => $e[0] !== 0);
                $entries = $used + $this->readSection((int) $hybrid->value)[0] + $entries;
            }
            $this->entries += $entries;
            $this->limitEntries(count($this->entries));
            $next = PdfDictionary::get($dictionary, 'Prev');
            if ($next instanceof PdfNumeric) {
                $queue[] = (int) $next->value;
            }
        }
    }

    private function limitEntries(int $count): void
    {
        if ($count > $this->maxObjects) {
            throw new \OverflowException('PDF má příliš mnoho objektů.');
        }
    }

    /** @return array{0:array<int, array{0:int,1:int,2:int}>, 1:PdfDictionary} */
    private function readSection(int $offset): array
    {
        $value = $this->valueAt($this->parser, $offset + $this->base);
        return match (true) {
            $value instanceof PdfToken && $value->value === 'xref'                    => $this->readTable($offset + $this->base),
            $value instanceof PdfIndirectObject && $value->value instanceof PdfStream => $this->readXrefStream($value->value),
            default => throw new \UnexpectedValueException('Tabulka odkazů na uvedené pozici není.'),
        };
    }

    /** @return array{0:array<int, array{0:int,1:int,2:int}>, 1:PdfDictionary} */
    private function readTable(int $position): array
    {
        $text = (string) file_get_contents($this->path, false, null, $position, $this->maxObjects * self::XREF_ROW_BYTES);
        $at = 4;
        $entries = [];
        while (preg_match('/\G\s*(\d+)\s+(\d+)\s+(?=\d|t)/', $text, $m, 0, $at) === 1) {
            $at += strlen($m[0]);
            for ($number = (int) $m[1], $end = $number + (int) $m[2]; $number < $end; $number++) {
                if (preg_match('/\G\s*(\d+)\s+(\d+)\s+([nf])/', $text, $entry, 0, $at) !== 1) {
                    throw new \UnexpectedValueException('Tabulka odkazů je neúplná.');
                }
                $at += strlen($entry[0]);
                $entries[$number] ??= [$entry[3] === 'n' ? 1 : 0, (int) $entry[1], (int) $entry[2]];
                $this->limitEntries(count($entries));
            }
        }
        if (preg_match('/\G\s*trailer/', $text, $m, 0, $at) !== 1) {
            throw new \UnexpectedValueException('PDF nemá trailer.');
        }
        return [$entries, PdfDictionary::ensure($this->valueAt($this->parser, $position + $at + strlen($m[0])))];
    }

    /** @return array{0:array<int, array{0:int,1:int,2:int}>, 1:PdfDictionary} */
    private function readXrefStream(PdfStream $stream): array
    {
        $dictionary = $stream->value;
        if ($this->name(PdfDictionary::get($dictionary, 'Type')) !== 'XRef') {
            throw new \UnexpectedValueException('Tabulka odkazů na uvedené pozici není.');
        }
        $integers = static fn (PdfType $list): array => array_map(static fn (PdfType $n): int => (int) PdfNumeric::ensure($n)->value, PdfArray::ensure($list)->value);
        $widths = $integers(PdfDictionary::get($dictionary, 'W'));
        $index = PdfDictionary::get($dictionary, 'Index');
        $index = $index instanceof PdfArray ? $integers($index) : [0, (int) PdfNumeric::ensure(PdfDictionary::get($dictionary, 'Size'))->value];
        $row = array_sum($widths);
        if (count($widths) !== 3 || min($widths) < 0 || max($widths) > 8 || $row < 1 || count($index) % 2 !== 0) {
            throw new \UnexpectedValueException('Tabulka odkazů má neznámou stavbu.');
        }
        $data = $this->inflate($dictionary, $stream->getStream(), $this->maxObjects * self::XREF_ROW_BYTES);
        $at = 0;
        $entries = [];
        $read = static function (int $width) use ($data, &$at): int {
            $value = 0;
            for ($i = 0; $i < $width; $i++) {
                $value = $value << 8 | ord($data[$at++]);
            }
            return $value;
        };
        foreach (array_chunk($index, 2) as [$first, $count]) {
            for ($number = $first; $number < $first + $count && $at + $row <= strlen($data); $number++) {
                $kind = $widths[0] === 0 ? 1 : $read($widths[0]);
                $entries[$number] ??= [$kind, $read($widths[1]), $read($widths[2])];
                $this->limitEntries(count($entries));
            }
        }
        return [$entries, $dictionary];
    }

    /** @return array{0:PdfType, 1:int, 2:bool} [hodnota, generace, je zašifrovaná sama] */
    private function object(int $number): array
    {
        [$kind, $offset, $extra] = $this->entries[$number] ?? [0, 0, 0];
        if ($kind === 1) {
            $object = PdfIndirectObject::ensure($this->valueAt($this->parser, $offset + $this->base));
            if ($object->objectNumber !== $number) {
                throw new \UnexpectedValueException('Na uvedené pozici je jiný objekt.');
            }
            return [$object->value, $object->generationNumber, true];
        }
        if ($kind === 2) {
            [$parser, $positions] = $this->objectStream($offset);
            // Objekty v object streamu se zvlášť nešifrují, zašifrovaný je celý proud.
            return [isset($positions[$number]) ? $this->valueAt($parser, $positions[$number]) : new PdfNull(), 0, false];
        }
        // Odkaz na neexistující objekt je podle normy null.
        return [new PdfNull(), 0, false];
    }

    /** @return array{0:PdfParser, 1:array<int,int>, 2:int} obsah object streamu a pozice jeho objektů */
    private function objectStream(int $number): array
    {
        if (isset($this->objectStreams[$number])) {
            return $this->objectStreams[$number];
        }
        if (($this->entries[$number][0] ?? 0) !== 1) {
            throw new \UnexpectedValueException('Object stream chybí.');
        }
        if (isset($this->opening[$number])) {
            // Délka nebo filtr proudu leží v něm samém.
            throw new \LengthException('Object stream odkazuje sám na sebe.');
        }
        $this->opening[$number] = true;
        try {
            return $this->readObjectStream($number);
        } finally {
            unset($this->opening[$number]);
        }
    }

    /** @return array{0:PdfParser, 1:array<int,int>, 2:int} */
    private function readObjectStream(int $number): array
    {
        [$stream, $generation] = $this->object($number);
        $stream = PdfStream::ensure($stream);
        if ($this->usesCryptFilter($stream->value)) {
            throw new \UnexpectedValueException('Object stream nejde přečíst.');
        }
        $used = array_sum(array_column($this->objectStreams, 2));
        $free = DocumentMergeLimits::freeMemory();
        $limit = $free === null ? DocumentMergeLimits::OBJECT_STREAM_BYTES : min(DocumentMergeLimits::OBJECT_STREAM_BYTES, intdiv($free + $used, 4));
        if ($this->length($stream) > $limit) {
            throw new \OverflowException('Object stream je příliš velký.');
        }
        $data = $this->decrypt($stream->getStream(), $number, $generation);
        $data = $this->inflate($stream->value, $data, $limit);
        $first = (int) PdfNumeric::ensure($this->resolve(PdfDictionary::get($stream->value, 'First')))->value;
        $positions = [];
        for ($at = $pairs = 0; $at < $first && preg_match('/\G\s*(\d+)\s+(\d+)/', $data, $m, 0, $at) === 1; $at += strlen($m[0])) {
            $positions[(int) $m[1]] = $first + (int) $m[2];
            $this->limitEntries(++$pairs);
        }
        $size = strlen($data) + count($positions) * self::POSITION_BYTES;
        while ($this->objectStreams !== [] && $used + $size > $limit) {
            $used -= $this->objectStreams[array_key_first($this->objectStreams)][2];
            unset($this->objectStreams[array_key_first($this->objectStreams)]);
        }
        return $this->objectStreams[$number] = [new PdfParser(PdfStreamReader::of($data . ' ')), $positions, $size];
    }

    /** Hodnota na pozici v souboru nebo v rozbaleném object streamu. */
    private function valueAt(PdfParser $parser, int $position): PdfType
    {
        $parser->getStreamReader()->reset($position);
        $parser->getTokenizer()->clearStack();
        $value = $parser->readValue();
        return $value instanceof PdfType ? $value : throw new \UnexpectedValueException('Na uvedené pozici žádný objekt není.');
    }

    private function resolve(PdfType $value): PdfType
    {
        for ($depth = 0; $value instanceof PdfIndirectObjectReference; $depth++) {
            if ($depth > self::MAX_REFERENCES) {
                throw new \LengthException('Odkazy v PDF jsou zacyklené.');
            }
            $value = $this->object($value->value)[0];
        }
        return $value;
    }

    private function name(PdfType $value): ?string
    {
        $value = $this->resolve($value);
        return $value instanceof PdfName ? PdfName::unescape($value->value) : null;
    }

    /** Zápis hodnoty bez nepřímých odkazů a s řetězci v šestnáctkové podobě. */
    private function direct(PdfType $value, int $depth = 0): string
    {
        if ($depth > self::MAX_REFERENCES) {
            throw new \LengthException('Hodnota v PDF je zanořená příliš hluboko.');
        }
        $value = $this->resolve($value);
        if ($value instanceof PdfArray) {
            return '[' . implode(' ', array_map(fn (PdfType $v): string => $this->direct($v, $depth + 1), $value->value)) . ']';
        }
        if ($value instanceof PdfDictionary) {
            $text = '';
            foreach ($value->value as $key => $item) {
                $text .= '/' . $key . ' ' . $this->direct($item, $depth + 1) . ' ';
            }
            return '<<' . $text . '>>';
        }
        return PdfSyntax::serialize($value, static fn (string $bytes): string => $bytes);
    }

    /** Délka dat proudu; do slovníku se zapíše přímo, protože nepřímou by FPDI v zašifrovaném souboru nedohledalo. */
    private function length(PdfStream $stream): int
    {
        $length = $this->resolve(PdfDictionary::get($stream->value, 'Length'));
        $length = $length instanceof PdfNumeric ? max(0, (int) $length->value) : 0;
        $stream->value->value['Length'] = PdfNumeric::create($length);
        return $length;
    }

    /** @return list<int> čísla objektů, na které hodnota odkazuje */
    private static function references(PdfType $value): array
    {
        $found = [];
        $stack = [$value];
        while (($value = array_pop($stack)) !== null) {
            if ($value instanceof PdfIndirectObjectReference) {
                $found[] = $value->value;
            } elseif ($value instanceof PdfDictionary || $value instanceof PdfArray) {
                array_push($stack, ...array_values($value->value));
            }
        }
        return $found;
    }

    /** Rozbalí tabulku odkazů nebo object stream; jiné filtry se u nich nepoužívají. */
    private function inflate(PdfDictionary $dictionary, string $data, int $maxBytes): string
    {
        $first = fn (string $key): PdfType => ($value = $this->resolve(PdfDictionary::get($dictionary, $key))) instanceof PdfArray && count($value->value) === 1
            ? $this->resolve($value->value[0]) : $value;
        $filter = $first('Filter');
        if ($filter instanceof PdfNull) {
            return $data;
        }
        if (!in_array($this->name($filter), ['FlateDecode', 'Fl'], true)) {
            throw new \UnexpectedValueException('Neznámá komprese tabulky odkazů.');
        }
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        $out = '';
        foreach (str_split($data, 8192) as $chunk) {
            $part = @inflate_add($context, $chunk);
            if ($part === false) {
                throw new \UnexpectedValueException('Tabulku odkazů nejde rozbalit.');
            }
            if (strlen($out) + strlen($part) > $maxBytes) {
                throw new \OverflowException('Tabulka odkazů je po rozbalení příliš velká.');
            }
            $out .= $part;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }
        $parameters = $first('DecodeParms');
        $number = fn (string $key, int $default): int => $parameters instanceof PdfDictionary
            && ($value = $this->resolve(PdfDictionary::get($parameters, $key))) instanceof PdfNumeric ? (int) $value->value : $default;
        $predictor = $number('Predictor', 1);
        if ($predictor === 1) {
            return $out;
        }
        $pixel = max(1, intdiv($number('Colors', 1) * $number('BitsPerComponent', 8) + 7, 8));
        $columns = intdiv($number('Colors', 1) * $number('BitsPerComponent', 8) * $number('Columns', 1) + 7, 8);
        if ($predictor < 10 || $columns < 1 || $columns > 65536) {
            throw new \UnexpectedValueException('Neznámý prediktor tabulky odkazů.');
        }
        return self::undoPngPredictor($out, $columns, $pixel);
    }

    private static function undoPngPredictor(string $data, int $columns, int $pixel): string
    {
        $out = '';
        $above = array_fill(0, $columns, 0);
        for ($at = 0; $at + $columns < strlen($data); $at += $columns + 1) {
            $filter = ord($data[$at]);
            $row = [];
            for ($i = 0; $i < $columns; $i++) {
                $left = $row[$i - $pixel] ?? 0;
                $up = $above[$i];
                $corner = $above[$i - $pixel] ?? 0;
                [$a, $b, $c] = [abs($up - $corner), abs($left - $corner), abs($left + $up - 2 * $corner)];
                $row[$i] = (ord($data[$at + 1 + $i]) + match ($filter) {
                    0       => 0,
                    1       => $left,
                    2       => $up,
                    3       => intdiv($left + $up, 2),
                    4       => $a <= $b && $a <= $c ? $left : ($b <= $c ? $up : $corner),
                    default => throw new \UnexpectedValueException('Neznámý prediktor tabulky odkazů.'),
                }) & 255;
            }
            $out .= pack('C*', ...$row);
            $above = $row;
        }
        return $out;
    }
}
