<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use InvalidArgumentException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use MyInvoice\Support\PdfBytes;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;
use Smalot\PdfParser\Config as PdfTextConfig;
use Smalot\PdfParser\Parser as PdfTextParser;

final class PurchaseInvoicePdfSplitter
{
    private const MAX_PAGES = 80;
    private const MAX_PARTS = 12;
    private const MAX_PART_BYTES = 32 * 1024 * 1024;
    private const MAX_TOTAL_BYTES = 64 * 1024 * 1024;
    private const MAX_TEMP_BYTES = 160 * 1024 * 1024;

    public function __construct(private readonly PdfIsdocExtractor $isdoc) {}

    /** @return array{page_count:int,ranges:list<string>,uncertain:bool,splittable:bool} */
    public function plan(string $bytes): array
    {
        $fpdiCount = $this->pageCount($bytes);
        $pages = $fpdiCount <= self::MAX_PAGES ? $this->textPages($bytes) : [];
        $count = $fpdiCount ?: count($pages);
        $ranges = $count > 0 ? [$this->range(1, $count)] : [];
        if (!$this->canSplit($bytes, $count, $fpdiCount)) {
            return ['page_count' => $count, 'ranges' => $ranges, 'uncertain' => false, 'splittable' => false];
        }

        try {
            if (count($pages) !== $count) {
                return ['page_count' => $count, 'ranges' => $ranges, 'uncertain' => true, 'splittable' => true];
            }
            $starts = [1];
            $current = null;
            $uncertain = false;
            foreach ($pages as $index => $page) {
                $text = trim($page->getText());
                if ($text === '') {
                    $uncertain = true;
                    continue;
                }
                [$number, $opening, $continuation] = $this->pageEvidence($text);
                if ($index === 0) {
                    $current = $number;
                    $uncertain = $number === null;
                } elseif (!$continuation && $opening && $number !== null && $current !== null && $number !== $current) {
                    $starts[] = $index + 1;
                    $current = $number;
                } elseif (!$continuation && (($opening && ($current === null || $number === null))
                    || ($number !== null && $current !== null && $number !== $current))) {
                    $uncertain = true;
                }
            }
            if (count($starts) > self::MAX_PARTS) {
                return ['page_count' => $count, 'ranges' => $ranges, 'uncertain' => true, 'splittable' => true];
            }
            $ranges = [];
            foreach ($starts as $index => $start) {
                $ranges[] = $this->range($start, ($starts[$index + 1] ?? ($count + 1)) - 1);
            }
            return ['page_count' => $count, 'ranges' => $ranges, 'uncertain' => $uncertain, 'splittable' => true];
        } catch (\Throwable) {
            return ['page_count' => $count, 'ranges' => $ranges, 'uncertain' => true, 'splittable' => true];
        }
    }

    /** @param list<string> $ranges @return array<int|string,string> */
    public function split(string $bytes, array $ranges): array
    {
        $fpdiCount = $this->pageCount($bytes);
        $count = $fpdiCount ?: count($this->textPages($bytes));
        if (!$this->canSplit($bytes, $count, $fpdiCount)) {
            throw new InvalidArgumentException('Tento soubor nelze rozdělit na samostatné PDF doklady.');
        }
        $verified = $this->verifyRanges($ranges, $count);
        if ($fpdiCount === 0) {
            return $this->splitWithPoppler($bytes, $verified, $count);
        }

        $options = ['tempDir' => RuntimePaths::storage('cache/mpdf'), ...MpdfFontConfig::options()];
        $parts = [];
        $total = 0;
        try {
            foreach ($verified as $range => [$first, $last]) {
                $pdf = new Mpdf($options);
                $pdf->setSourceFile(StreamReader::createByString($bytes));
                for ($page = $first; $page <= $last; ++$page) {
                    $template = $pdf->importPage($page);
                    if ($page > $first) {
                        $pdf->AddPage();
                    }
                    $pdf->useTemplate($template, 0, 0, null, null, true);
                }
                $part = $pdf->Output('', Destination::STRING_RETURN);
                $total += strlen($part);
                if (strlen($part) > self::MAX_PART_BYTES || $total > self::MAX_TOTAL_BYTES) {
                    throw new InvalidArgumentException('Rozdělená PDF překračují povolenou velikost.');
                }
                $parts[$range] = $part;
            }
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Vybrané stránky se nepodařilo uložit jako samostatné PDF.', previous: $e);
        }
        return $parts;
    }

    /** @return list<string> */
    public function normalizedRanges(array $ranges, int $pageCount): array
    {
        return array_map(strval(...), array_keys($this->verifyRanges($ranges, $pageCount)));
    }

    private function verifyRanges(array $ranges, int $count): array
    {
        if (!array_is_list($ranges) || count($ranges) < 2 || count($ranges) > self::MAX_PARTS) {
            throw new InvalidArgumentException('Zadejte 2 až ' . self::MAX_PARTS . ' rozsahů stránek.');
        }
        $next = 1;
        $verified = [];
        foreach ($ranges as $range) {
            if (!is_string($range) || preg_match('/^([1-9][0-9]{0,2})(?:\s*[-–]\s*([1-9][0-9]{0,2}))?$/uD', trim($range), $matches) !== 1) {
                throw new InvalidArgumentException('Očekáván je rozsah jako 1–2 nebo číslo stránky jako 3.');
            }
            $first = (int) $matches[1];
            $last = (int) ($matches[2] ?? $first);
            if ($first !== $next || $last < $first || $last > $count) {
                throw new InvalidArgumentException('Rozsahy musí pokrývat všechny stránky po řadě a bez překrytí.');
            }
            $verified[$this->range($first, $last)] = [$first, $last];
            $next = $last + 1;
        }
        if ($next !== $count + 1) {
            throw new InvalidArgumentException('Rozsahy musí pokrývat všechny stránky po řadě a bez překrytí.');
        }
        return $verified;
    }

    public static function partIdentity(string $originalBytes, string $range): string
    {
        return hash('sha256', "purchase-invoice-pdf-part\0" . hash('sha256', $originalBytes) . ':' . $range);
    }

    private function pageCount(string $bytes): int
    {
        if (strlen($bytes) > self::MAX_PART_BYTES || !PdfBytes::isPdf($bytes)) {
            return 0;
        }
        try {
            return (new PdfReader(new PdfParser(StreamReader::createByString($bytes))))->getPageCount();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function textPages(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_PART_BYTES || !PdfBytes::isPdf($bytes)) {
            return [];
        }
        try {
            $config = new PdfTextConfig();
            $config->setRetainImageContent(false);
            return (new PdfTextParser([], $config))->parseContent($bytes)->getPages();
        } catch (\Throwable) {
            return [];
        }
    }

    private function canSplit(string $bytes, int $count, int $fpdiCount): bool
    {
        return $count >= 2 && $count <= self::MAX_PAGES
            && ($fpdiCount > 0 || (function_exists('proc_open') && $this->binary('pdfseparate') !== null && $this->binary('pdfunite') !== null))
            && $this->isdoc->extract(PdfBytes::normalize($bytes)) === null;
    }

    private function splitWithPoppler(string $bytes, array $ranges, int $count): array
    {
        $separate = $this->binary('pdfseparate');
        $unite = $this->binary('pdfunite');
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'myucto-pdf-split-' . bin2hex(random_bytes(12));
        if ($separate === null || $unite === null || !mkdir($directory, 0700)) {
            throw new InvalidArgumentException('Nelze připravit rozdělení tohoto PDF.');
        }
        try {
            $source = $directory . DIRECTORY_SEPARATOR . 'source.pdf';
            $pattern = $directory . DIRECTORY_SEPARATOR . 'page-%d.pdf';
            $deadline = microtime(true) + 20;
            if (file_put_contents($source, $bytes) !== strlen($bytes)) {
                throw new InvalidArgumentException('Nelze připravit rozdělení tohoto PDF.');
            }
            $this->run([$separate, '-f', '1', '-l', (string) $count, $source, $pattern], $deadline, $directory);
            $parts = [];
            $total = 0;
            foreach ($ranges as $range => [$first, $last]) {
                $paths = array_map(static fn (int $page): string => sprintf($pattern, $page), range($first, $last));
                $path = $paths[0];
                if (count($paths) > 1) {
                    $path = $directory . DIRECTORY_SEPARATOR . 'part-' . $range . '.pdf';
                    $this->run([$unite, ...$paths, $path], $deadline, $directory);
                }
                $part = file_get_contents($path, false, null, 0, self::MAX_PART_BYTES + 1);
                if (!is_string($part) || !PdfBytes::isPdf($part)) {
                    throw new InvalidArgumentException('Vybrané stránky se nepodařilo uložit jako samostatné PDF.');
                }
                $total += strlen($part);
                if (strlen($part) > self::MAX_PART_BYTES || $total > self::MAX_TOTAL_BYTES) {
                    throw new InvalidArgumentException('Rozdělená PDF překračují povolenou velikost.');
                }
                $parts[$range] = $part;
            }
            return $parts;
        } finally {
            foreach (glob($directory . DIRECTORY_SEPARATOR . '*.pdf') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function binary(string $name): ?string
    {
        $suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir === '') continue;
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name . $suffix;
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        return null;
    }

    private function run(array $command, float $deadline, string $directory): void
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, options: ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new InvalidArgumentException('Spuštění nástroje pro dělení PDF selhalo.');
        }
        try {
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    if ($status['exitcode'] === 0 && $this->withinTempLimit($directory)) return;
                    break;
                }
                usleep(25_000);
            } while (microtime(true) < $deadline && $this->withinTempLimit($directory));
            if ($status['running']) proc_terminate($process, 9);
        } finally {
            proc_close($process);
        }
        throw new InvalidArgumentException('Vybrané stránky se nepodařilo uložit jako samostatné PDF.');
    }

    private function withinTempLimit(string $directory): bool
    {
        $total = 0;
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.pdf') ?: [] as $path) {
            clearstatcache(true, $path);
            $total += (int) filesize($path);
            if ($total > self::MAX_TEMP_BYTES) {
                return false;
            }
        }
        return true;
    }

    private function range(int $first, int $last): string
    {
        return $first === $last ? (string) $first : $first . '-' . $last;
    }

    /** @return array{?string,bool,bool} */
    private function pageEvidence(string $text): array
    {
        $head = mb_substr($text, 0, 2400);
        $lines = preg_split('/\R/u', $head, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $top = implode("\n", array_slice($lines, 0, 16));
        $opening = preg_match('/^\h*(?:faktura\b|daňový\h+doklad\b|vyúčtování\b|dobropis\b|účtenka\b|paragon\b|invoice\b|receipt\b)/imu', $top) === 1;
        $annex = preg_match('/^\h*(?:(?:faktura|vyúčtování)\h*[-–—:]\h*)?(?:příloha\b|soupis\b|podrobný\h+výpis\b|přehled\b|rozpis\b|pokračování\b)/imu', implode("\n", array_slice($lines, 0, 4))) === 1;
        $pagination = preg_match('/\b(?:strana|stránka|list|page)\h*([2-9][0-9]*|1[0-9]+)\h*(?:\/|z\b|of\b)\h*[0-9]+/iu', $head) === 1;
        $number = null;
        if (preg_match('/(?:číslo\h+(?:faktury|vyúčtování|daňového\h+dokladu|dobropisu|účtenky|paragonu|dokladu)|(?:invoice|receipt)\h+(?:no\.?|number)|(?:faktura|vyúčtování|daňový\h+doklad|dobropis|účtenka|paragon)\h+(?:(?:č(?:íslo)?\.?|no\.?)\h*)?)\h*[:#]?\h*([a-z0-9][a-z0-9\/_-]{2,35})/iu', $head, $matches) === 1
            && preg_match('/(?:\D*\d){3}/', $matches[1]) === 1) {
            $number = mb_strtoupper($matches[1]);
        }
        return [$number, $opening, $annex || $pagination];
    }
}
