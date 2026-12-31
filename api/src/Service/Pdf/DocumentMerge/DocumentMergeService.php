<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Pdf\MpdfFontConfig;

/**
 * Sloučené PDF z připravených souborů (#356): titulní strana s kontrolním seznamem, potom u každého
 * dokladu oddělovací strana a kopie stran jeho souborů v pořadí, v jakém je volající předá.
 *
 * Soubor, ze kterého kopie nejde vytvořit, má zástupnou stranu s důvodem a cestou k originálu. Vyplněná
 * pole, razítka a poznámky se na kopii nakreslí; co nakreslit nejde, vypíše oddělovací strana dokladu.
 * Elektronický podpis platí jen v původním souboru, strany podepsaného PDF proto nesou označení.
 *
 * Služba nerozhoduje o právech ani nic nedohledává: v PDF je jen to, co dostane na vstupu. Přesáhne-li
 * výsledek strop dílu ({@see DocumentMergeLimits}), vznikne víc dílů. Nepodaří-li se některý složit,
 * nevrátí se žádný: chybějící díl by se snadno přehlédl.
 */
final class DocumentMergeService
{
    private const CREATOR = 'MyÚčto.cz';
    /** Pruh s označením kopie nad stranou podepsaného PDF (mm); obsah strany nepřekrývá. */
    private const STRIP_MM = 6;
    /** Zrušení úlohy se ověřuje i uvnitř dlouhých souborů. */
    private const TICK_PAGES = 25;
    /** Nejdelší výčet na titulní straně; úplný stav nesou oddělovací strany. */
    private const MAX_LISTED = 300;
    private const MAX_TEXT = 4000;
    /** mPDF odmítne víc než 1 000 000 bajtů HTML najednou. */
    private const HTML_CHUNK = 200_000;

    public function __construct(private readonly MergeSourcePreparer $preparer) {}

    /**
     * @param array{title:string, lines?:list<array{0:string,1:string}>, checklist?:list<array{0:string,1:int,2:string}>} $cover
     * @param list<array{folder:string, title:string, lines?:list<array{0:string,1:string}>, empty?:string, files:list<array{path:string, entry:string}>, repeated?:list<array{entry:string, first:string}>}> $documents
     *        `empty` = věta u dokladu bez souborů,
     *        `entry` = cesta souboru v ZIPu, v celém vstupu jedinečná,
     *        `repeated` = soubory se stejným obsahem jako `first` jiného dokladu; vloží se jen jednou
     * @param string $directory složka pro díly a dočasné soubory
     * @param int $maxBytes kolik smí mít všechny díly dohromady
     * @param \Closure():bool $alive volá se průběžně a často; false = úloha je zrušená
     * @return array{parts:list<array{path:string, name:string, pages:int, bytes:int}>, files:array<string, array{reason:?string, signed:bool, missing:list<string>, part:int, from:int, to:int}>}
     *         díly uklidí volající; `from`–`to` strany v dílu, u nevloženého souboru zástupná strana
     * @throws DocumentMergeException žádný díl nevznikl, dočasné soubory jsou uklizené
     */
    public function merge(array $cover, array $documents, string $directory, int $maxBytes, \Closure $alive, DocumentMergeLimits $limits = new DocumentMergeLimits()): array
    {
        $temp = [];
        $outputs = [];
        $done = false;
        $stop = null;
        // Zrušení ani chyba dotazu na úlohu není vada souboru: i kdyby ji čtení PDF zachytilo, další krok ji ohlásí znovu.
        $tick = static function () use ($alive, &$stop): void {
            if ($stop === null) {
                try {
                    $stop = $alive() ? null : DocumentMergeException::cancelled();
                } catch (\Throwable $e) {
                    $stop = DocumentMergeException::failed(self::detail($e));
                }
            }
            if ($stop !== null) {
                throw $stop;
            }
        };
        try {
            $limits = $limits->within(DocumentMergeLimits::freeMemory())
                ?? throw new DocumentMergeException(DocumentMergeException::NOT_ENOUGH_MEMORY,
                    'Sloučené PDF se nevytvořilo: server nemá pro úlohu dost volné paměti.');
            $sources = $this->prepare($documents, $limits, $directory, $temp, $tick);
            $parts = DocumentMergePlan::split($sources, $limits);
            $files = [];
            $bytes = 0;
            $result = [];
            foreach (array_keys($parts) as $n) {
                $output = self::tempFile($directory, $outputs);
                $pages = $this->compose($output, $n, $parts, $cover, $documents, $sources, $files, $tick);
                // mPDF drží cyklické odkazy: bez úklidu by se paměť a otevřené zdroje dílů sčítaly.
                gc_collect_cycles();
                clearstatcache(true, $output);
                $size = (int) filesize($output);
                $bytes += $size;
                if ($bytes > $maxBytes) {
                    throw self::tooLarge();
                }
                $result[] = ['path' => $output, 'name' => self::partName($n, count($parts)), 'pages' => $pages, 'bytes' => $size];
            }
            foreach ($documents as $document) {
                foreach ($document['repeated'] ?? [] as $file) {
                    $files[$file['entry']] = $files[$file['first']];
                }
            }
            $tick();
            $done = true;
            return ['parts' => $result, 'files' => $files];
        } catch (DocumentMergeException $e) {
            // Nová výjimka: původní drží přes zásobník volání rozečtené soubory a ty by na Windows nešly smazat.
            $previous = $e->getPrevious();
            throw $e = new DocumentMergeException($e->reason, $e->getMessage(), $previous === null ? null : $previous = new \RuntimeException($previous->getMessage()));
        } catch (\Throwable $e) {
            throw $e = DocumentMergeException::failed(self::detail($e));
        } finally {
            $stop = null;
            // Uvolní zdroje, které mPDF a FPDI drží otevřené přes cyklické odkazy.
            gc_collect_cycles();
            foreach ($done ? $temp : [...$temp, ...$outputs] as $file) {
                @unlink($file);
            }
        }
    }

    private static function detail(\Throwable $e): string
    {
        return get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }

    /**
     * @param list<array<string,mixed>> $documents
     * @param list<string> $temp
     * @param \Closure():void $tick
     * @return list<list<MergeSource>>
     */
    private function prepare(array $documents, DocumentMergeLimits $limits, string $directory, array &$temp, \Closure $tick): array
    {
        $convertSeconds = $limits->convertTotalSeconds;
        $tempFile = static function () use ($directory, &$temp): string {
            return self::tempFile($directory, $temp);
        };
        $out = [];
        $text = 0;
        foreach ($documents as $document) {
            $sources = [];
            foreach ($document['files'] as $file) {
                $tick();
                $source = $this->preparer->prepare($file['path'], $limits, $convertSeconds, $tempFile, $tick);
                $bytes = $source->textBytes();
                $sources[] = $text + $bytes > DocumentMergeLimits::TEXT_BYTES ? $source->withoutValues() : $source;
                $text = min(DocumentMergeLimits::TEXT_BYTES, $text + $bytes);
            }
            $out[] = $sources;
        }
        return $out;
    }

    /**
     * Složí a uloží jeden díl.
     *
     * @param list<list<array{document:int, files:list<int>, continued:bool, last:bool}>> $parts
     * @param array<string,mixed> $cover
     * @param list<array<string,mixed>> $documents
     * @param list<list<MergeSource>> $sources
     * @param array<string,array<string,mixed>> $files
     * @param \Closure():void $tick
     * @return int počet stran
     */
    private function compose(string $output, int $n, array $parts, array $cover, array $documents, array $sources, array &$files, \Closure $tick): int
    {
        $pdf = $this->mpdf();
        $pdf->SetTitle($cover['title'] . (count($parts) > 1 ? ' – díl ' . ($n + 1) : ''));
        self::textPage($pdf);
        $pdf->Bookmark('Kontrolní seznam', 0);
        self::writeHtml($pdf, $n === 0 ? self::coverHtml($cover, $parts, $documents, $sources)
            : ['<h1>' . self::h($cover['title']) . '</h1><p>Díl ' . ($n + 1) . ' z ' . count($parts) . '. Kontrolní seznam je v prvním dílu '
                . self::h(self::partName(0, count($parts))) . '.</p>']);
        $placed = self::placed($parts, $documents, $sources);
        foreach ($parts[$n] as $segment) {
            $tick();
            $document = $documents[$segment['document']];
            self::textPage($pdf);
            $pdf->Bookmark($document['folder'] . ($segment['continued'] ? ' (pokračování)' : ''), 0);
            self::writeHtml($pdf, self::documentHtml($document, $segment, $sources[$segment['document']], self::partName($n + 1, count($parts)), $placed));
            foreach ($segment['files'] as $index) {
                $tick();
                $entry = $document['files'][$index]['entry'];
                $source = $sources[$segment['document']][$index];
                $from = $pdf->page + 1;
                if ($source->path === null) {
                    self::textPage($pdf);
                    $pdf->Bookmark(basename($entry) . ' (nevloženo)', 1);
                    $pdf->WriteHTML('<h2>Soubor není ve sloučeném PDF</h2><p class="path">' . self::h($entry) . '</p><p>Důvod: '
                        . self::h(MergeSource::REASONS[$source->reason]) . '.</p><p>Originál najdete v balíčku ZIP ve složce ' . self::h(dirname($entry)) . ' pod názvem ' . self::h(basename($entry)) . '.</p>');
                } else {
                    self::copyPages($pdf, $source, $entry, $tick);
                }
                $files[$entry] = ['reason' => $source->reason, 'signed' => $source->signed, 'missing' => $source->missing, 'part' => $n + 1, 'from' => $from, 'to' => $pdf->page];
            }
        }
        $tick();
        $pages = $pdf->page;
        // Hlášení o neúplném zápisu nahrazuje vlastní kontrola.
        @$pdf->Output($output, Destination::FILE);
        if (!self::isComplete($output)) {
            throw DocumentMergeException::failed('Díl sloučeného PDF se neuložil celý.');
        }
        return $pages;
    }

    /**
     * @param list<list<array{document:int, files:list<int>, continued:bool, last:bool}>> $parts
     * @param list<array<string,mixed>> $documents
     * @param list<list<MergeSource>> $sources
     * @return array<string, array{source:MergeSource, part:string}> soubor → výsledek a díl, ve kterém je
     */
    private static function placed(array $parts, array $documents, array $sources): array
    {
        $placed = [];
        foreach ($parts as $n => $segments) {
            foreach ($segments as $segment) {
                foreach ($segment['files'] as $index) {
                    $placed[$documents[$segment['document']]['files'][$index]['entry']] = ['source' => $sources[$segment['document']][$index], 'part' => self::partName($n, count($parts))];
                }
            }
        }
        return $placed;
    }

    /** mPDF neúplný zápis (plný disk) nehlásí: konec souboru musí ukazovat na tabulku odkazů. */
    private static function isComplete(string $path): bool
    {
        clearstatcache(true, $path);
        $size = (int) @filesize($path);
        return $size > 0
            && preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', (string) @file_get_contents($path, false, null, max(0, $size - 64)), $m) === 1
            && @file_get_contents($path, false, null, (int) $m[1], 4) === 'xref';
    }

    /** @param \Closure():void $tick */
    private static function copyPages(Mpdf $pdf, MergeSource $source, string $entry, \Closure $tick): void
    {
        if (!is_file((string) $source->path)) {
            throw new \RuntimeException('Soubor během skládání zmizel.');
        }
        $count = $pdf->setSourceFile(PdfStreamReader::open((string) $source->path));
        if ($count !== $source->pages + count($source->overlays)) {
            throw new \RuntimeException('Soubor se během skládání změnil.');
        }
        $strip = $source->signed ? self::STRIP_MM : 0;
        for ($page = 1; $page <= $source->pages; $page++) {
            if ($page % self::TICK_PAGES === 0) {
                $tick();
            }
            // Odkazy se nepřenášejí: vedly by z cizího dokumentu na libovolnou adresu.
            $template = $pdf->importPage($page, importExternalLinks: false);
            $size = $pdf->getTemplateSize($template);
            // Skutečný rozměr s orientací P: u L by mPDF šířku a výšku prohodil.
            $pdf->AddPageByArray(['orientation' => 'P', 'sheet-size' => [$size['width'], $size['height'] + $strip],
                'margin-left' => 0, 'margin-right' => 0, 'margin-top' => 0, 'margin-bottom' => 0]);
            if ($page === 1) {
                $pdf->Bookmark(basename($entry), 1);
            }
            $pdf->useTemplate($template, 0, $strip, $size['width'], $size['height']);
            if (isset($source->overlays[$page])) {
                $pdf->useTemplate($pdf->importPage($source->overlays[$page], importExternalLinks: false), 0, $strip, $size['width'], $size['height']);
            }
            if ($strip > 0) {
                $pdf->SetFont(MpdfFontConfig::DEFAULT_FONT, '', 6);
                // Označení na začátku, aby ho dlouhá cesta u úzké strany nevytlačila.
                $pdf->WriteText(2, 4, mb_strimwidth('Kopie. Platný elektronický podpis má jen originál: ' . $entry, 0, max(20, (int) ($size['width'] / 1.2)), '…'));
            }
        }
    }

    private function mpdf(): Mpdf
    {
        $tmpDir = RuntimePaths::storage('cache/mpdf');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        // Kopírované strany archivní formát nesplňují, výsledek ho proto nesmí deklarovat.
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $tmpDir, 'PDFA' => false, 'PDFAauto' => false] + MpdfFontConfig::options());
        $pdf->SetCreator(self::CREATOR);
        $pdf->SetCompression(true);
        // Text dokladu, který vypadá jako zástupný znak pro počet stran, se nesmí nahradit.
        $pdf->aliasNbPg = $pdf->aliasNbPgGp = '{' . bin2hex(random_bytes(8)) . '}';
        $pdf->WriteHTML('body{font-size:9pt} h1{font-size:15pt} h2{font-size:12pt} td{vertical-align:top;padding:1mm 3mm 1mm 0} .path{font-family:geistmono} .item{margin-bottom:1.5mm} .warn{border:0.4mm solid #000;padding:2mm;font-weight:bold}',
            \Mpdf\HTMLParserMode::HEADER_CSS);
        return $pdf;
    }

    private static function textPage(Mpdf $pdf): void
    {
        $pdf->AddPageByArray(['orientation' => 'P', 'sheet-size' => [210, 297],
            'margin-left' => 16, 'margin-right' => 16, 'margin-top' => 16, 'margin-bottom' => 16]);
    }

    /**
     * @param array<string,mixed> $cover
     * @param list<list<array{document:int, files:list<int>, continued:bool, last:bool}>> $parts
     * @param list<array<string,mixed>> $documents
     * @param list<list<MergeSource>> $sources
     * @return list<string> samostatné bloky HTML
     */
    private static function coverHtml(array $cover, array $parts, array $documents, array $sources): array
    {
        $html[] = '<h1>' . self::h($cover['title']) . '</h1>' . self::linesHtml($cover['lines'] ?? [])
            . '<p>Kopie souborů balíčku pro prohlížení a tisk. Rozhodující jsou původní soubory v balíčku; elektronický podpis platí jen v nich.</p>';
        $skipped = [];
        $incomplete = [];
        $placed = self::placed($parts, $documents, $sources);
        foreach ($documents as $document) {
            foreach ([...$document['files'], ...$document['repeated'] ?? []] as $file) {
                $source = $placed[$file['first'] ?? $file['entry']]['source'];
                if ($source->reason !== null) {
                    $skipped[] = $file['entry'] . ' – ' . MergeSource::REASONS[$source->reason];
                } elseif ($source->missing !== []) {
                    $incomplete[] = $file['entry'] . ' – ' . self::shorten(implode('; ', $source->missing), 300);
                }
            }
        }
        $html[] = '<h2>Kontrolní seznam</h2>';
        foreach ($cover['checklist'] ?? [] as [$text, $count, $labels]) {
            $html[] = '<div class="item"><b>' . (int) $count . '×</b> ' . self::h($text)
                . ($labels !== '' ? ': ' . self::h(self::shorten($labels)) : '') . '</div>';
        }
        foreach ([['Soubory, které nejsou ve sloučeném PDF (jsou jen v balíčku)', $skipped], ['Soubory, jejichž kopie se od originálu liší', $incomplete]] as [$text, $lines]) {
            $html[] = '<div class="item"><b>' . count($lines) . '×</b> ' . $text . '</div>';
            foreach (array_slice($lines, 0, self::MAX_LISTED) as $line) {
                $html[] = '<div class="path">' . self::h($line) . '</div>';
            }
            if (count($lines) > self::MAX_LISTED) {
                $html[] = '<div>… a další ' . (count($lines) - self::MAX_LISTED) . ', viz oddělovací strany dokladů</div>';
            }
        }
        if (count($parts) > 1) {
            $html[] = '<h2>Počet dílů: ' . count($parts) . '</h2>';
            foreach ($parts as $n => $segments) {
                $folders = array_map(static fn (array $s): string => $documents[$s['document']]['folder'] . ($s['continued'] || !$s['last'] ? ' (část)' : ''), $segments);
                $html[] = '<div class="item"><b>Díl ' . ($n + 1) . '</b> (' . self::h(self::partName($n, count($parts))) . '): ' . self::h(implode(', ', $folders)) . '</div>';
            }
        }
        return $html;
    }

    /**
     * @param array<string,mixed> $document
     * @param array{document:int, files:list<int>, continued:bool, last:bool} $segment
     * @param list<MergeSource> $sources
     * @param array<string, array{source:MergeSource, part:string}> $placed
     * @return list<string> samostatné bloky HTML
     */
    private static function documentHtml(array $document, array $segment, array $sources, string $nextPart, array $placed): array
    {
        $html[] = '<h1>' . self::h($document['title']) . ($segment['continued'] ? ' (pokračování z předchozího dílu)' : '') . '</h1>'
            . '<p class="path">' . self::h($document['folder']) . '</p>' . self::linesHtml($document['lines'] ?? []);
        $repeated = $document['repeated'] ?? [];
        if ($document['files'] === [] && $repeated === []) {
            return [...$html, '<p>' . self::h($document['empty'] ?? 'K dokladu není v balíčku žádný soubor.') . '</p>'];
        }
        $html[] = '<h2>Soubory</h2>';
        foreach ($segment['files'] as $index) {
            $source = $sources[$index];
            $html[] = '<div class="item"><span class="path">' . self::h($document['files'][$index]['entry']) . '</span> – ' . self::h(match (true) {
                $source->reason !== null => 'nevloženo: ' . MergeSource::REASONS[$source->reason],
                $source->signed          => 'počet stran: ' . $source->pages . ', kopie podepsaného PDF (platný podpis má jen originál)',
                default                  => 'počet stran: ' . $source->pages,
            }) . '</div>';
            if ($source->missing !== []) {
                $html[] = '<div class="warn">Na kopii chybí nebo je jinak: ' . self::h(self::shorten(implode('; ', $source->missing))) . '. Úplný je jen původní soubor.</div>';
            }
            if ($source->values !== []) {
                $html[] = '<div>Údaje z polí a poznámek, které na kopii strany nejsou vidět:</div>';
                foreach ($source->values as $value) {
                    $html[] = '<div>– ' . self::h(self::shorten($value, 1000)) . '</div>';
                }
            }
        }
        foreach ($segment['last'] ? $repeated : [] as $file) {
            ['source' => $source, 'part' => $part] = $placed[$file['first']];
            $html[] = '<div class="item"><span class="path">' . self::h($file['entry']) . '</span> – '
                . self::h($source->reason !== null ? 'nevloženo: ' . MergeSource::REASONS[$source->reason] : ($file['entry'] === $file['first'] ? 'soubor společný pro víc dokladů' : 'stejný soubor jako ' . $file['first']) . ', je jen tam (' . $part . ')') . '</div>';
        }
        return $segment['last'] ? $html : [...$html, '<p><b>Další soubory dokladu jsou v dílu ' . self::h($nextPart) . '.</b></p>'];
    }

    /** @param list<string> $blocks */
    private static function writeHtml(Mpdf $pdf, array $blocks): void
    {
        $html = '';
        foreach ($blocks as $block) {
            if (strlen($html) + strlen($block) > self::HTML_CHUNK) {
                $pdf->WriteHTML($html);
                $html = '';
            }
            $html .= $block;
        }
        $pdf->WriteHTML($html);
    }

    /** @param list<array{0:string,1:string}> $lines */
    private static function linesHtml(array $lines): string
    {
        $html = '';
        foreach ($lines as [$label, $value]) {
            $html .= '<tr><td>' . self::h($label) . '</td><td>' . self::h(self::shorten($value, 1000)) . '</td></tr>';
        }
        return $html === '' ? '' : '<table>' . $html . '</table>';
    }

    private static function shorten(string $text, int $max = self::MAX_TEXT): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '… (zkráceno)' : $text;
    }

    private static function h(string $text): string
    {
        // Rozdělená závorka: {PAGENO} a {DATE …} by mPDF nahradilo číslem strany a datem.
        return str_replace('{', '{<span></span>', htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    private static function partName(int $index, int $count): string
    {
        return $count > 1 ? 'podklady-' . ($index + 1) . '.pdf' : 'podklady.pdf';
    }

    private static function tooLarge(): DocumentMergeException
    {
        return new DocumentMergeException(DocumentMergeException::TOO_LARGE, 'Sloučené PDF se nevytvořilo: balíček by s ním překročil povolenou velikost.');
    }

    /** @param list<string> $files */
    private static function tempFile(string $directory, array &$files): string
    {
        $file = @tempnam($directory, 'jdp_');
        if ($file === false) {
            throw DocumentMergeException::failed('Nelze založit dočasný soubor sloučeného PDF.');
        }
        $files[] = $file;
        return $file;
    }
}
