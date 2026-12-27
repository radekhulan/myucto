<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;

/**
 * Vyhledávání v uživatelském manuálu (`manual/*.md`) pro AI asistenta.
 *
 * Manuál se rozdělí podle nadpisů a hledá se v něm podle čísla oddílu, paragrafu,
 * odkazu nebo skórováním BM25 s názvy kapitol, nadpisy a synonymy. Slova se
 * převedou bez diakritiky na malá písmena a zkrátí o běžné české koncovky, aby se
 * „faktura“, „faktury“ i „fakturu“ potkaly. Bez externích služeb a bez databáze;
 * index se drží v `storage/cache/ai-assistant` a přestaví se po změně manuálu.
 *
 * Odkaz na oddíl má stejný tvar jako v generovaném HTML manuálu
 * (`tools/generateManualHtml.php`): `/manual?ch=<soubor>#<kotva>`.
 */
final class ManualSearchService
{
    public const MAX_RESULTS = 8;
    public const MAX_SECTION_CHARS = 9000;
    private const SNIPPET_CHARS = 280;
    private const TITLE_WEIGHT = 3;
    private const K1 = 1.2;
    private const B = 0.75;
    private const CACHE_VERSION = 4;

    private const NAVIGATION = [
        '/accounting/cash' => ['32'],
        '/purchase-invoices/ai-import?cash=1' => ['32.9.1', '96.16.15'],
        '/purchase-invoices' => ['23'],
        '/bank' => ['29'],
        '/accounting/saldo' => ['60'],
        '/accounting/journal' => ['52'],
        '/accounting/periods' => ['72'],
        '/admin/settings' => ['96'],
        '/admin/settings?tab=cash-intake' => ['96.16.15'],
        '/admin/settings?tab=accounting' => ['96.16', '37.12.1'],
        '/admin/settings?tab=number-series' => ['95.6.1'],
        '/admin/users' => ['96.4'],
        '/stock/items' => ['37'],
        '/payroll/settings' => ['90'],
        '/payroll/people' => ['86'],
        '/reports/dph' => ['41'],
    ];

    private const ALIASES = [
        '32.9.1' => ['účtenka výdajový pokladní doklad', 'paragon proplatit', 'účtenka VPD', 'AI účtenky'],
        '23.6.5' => ['hromadná úhrada z pokladny', 'hromadně uhradit faktury'],
        '96.16.15' => ['nastavení AI účtenky', 'konfigurace AI pokladna'],
        '29.13.13.2' => ['cross_currency', 'křížová měna', 'faktura CZK zaplacená EUR', 'korunová faktura v eurech'],
        '60.7.4' => ['saldo 324', 'saldo 314', 'nesedí účet 324', 'nesedí účet 314'],
        '37.12.1' => ['zapnout způsob A', 'nastavení způsob A', 'zapnutí skladu', 'zapnout skladovou evidenci'],
        '95.6.1' => ['číselník řad', 'číselné řady', 'dokladové řady'],
        '96.4' => ['přístup do firmy', 'uživatelské role', 'pozvat účetní', 'oprávnění firmy'],
        '15.7' => ['vystavit dobropis', 'vytvořit dobropis', 'storno faktury', 'opravný daňový doklad'],
        '72.4.8' => ['uzávěrka skladu', 'uzavření zásob', 'blokace skladu', 'blokovaná uzávěrka zásob'],
        '86.2.2' => ['souběh HPP a DPP', 'HPP DPP', 'pracovní poměr a dohoda', 'přidat pracovní vztah', 'více pracovních vztahů'],
        '90.7.1' => ['účty společníků', 'mzdy společníků', 'zaúčtování odměn společníků'],
        '52.4' => ['řádek deníku', 'přidat zápis do deníku', 'ruční zaúčtování', 'nový účetní zápis'],
    ];

    private const STOPWORDS = [
        'a', 'aby', 'ale', 'ani', 'az', 'bez', 'byt', 'by', 'co', 'do', 'i', 'jak', 'jako', 'je', 'jen', 'jeho',
        'jsou', 'k', 'kde', 'kdy', 'ke', 'ktera', 'ktere', 'ktery', 'mi', 'mu', 'na', 'nad', 'neni', 'nebo', 'o',
        'od', 'po', 'pod', 'pro', 'pri', 's', 'se', 'si', 'so', 'ta', 'tak', 'take', 'te', 'to', 'tu', 'u', 'v',
        've', 'z', 'za', 'ze', 'zde', 'the', 'and', 'of', 'mam', 'muzu', 'jde', 'nas', 'vas', 'svuj', 'jeji',
    ];
    private const ENDINGS = [
        'ovani', 'ovat', 'ach', 'ami', 'ech', 'emi', 'ich', 'ych', 'ymi', 'imi', 'ove', 'ovi', 'ova',
        'eho', 'emu', 'ou', 'em', 'um', 'ho', 'mu', 'a', 'e', 'i', 'o', 'u', 'y',
    ];
    private const ACCENTS = [
        'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o',
        'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z', 'ä' => 'a',
        'ö' => 'o', 'ü' => 'u', 'ľ' => 'l', 'ĺ' => 'l', 'ŕ' => 'r', 'ô' => 'o',
    ];

    /** @var array<string,mixed>|null */
    private ?array $index = null;

    public function __construct(
        private readonly ?string $manualDir = null,
        private readonly ?string $cacheDir = null,
    ) {}

    /** @return list<array{section_id:string, chapter:string, title:string, url:string, snippet:string, score:float, section_number:?string}> */
    public function search(string $query, int $limit = 5, ?string $agenda = null): array
    {
        $query = trim(mb_substr($query, 0, 1000));
        $index = $this->index();
        $sections = $index['sections'];
        $n = count($sections);
        $terms = array_values(array_unique(self::tokens($query)));
        $exact = $this->exactSections($query, $index);
        if (($terms === [] && $exact === []) || $n === 0) {
            return [];
        }
        $scores = [];
        foreach ($terms as $term) {
            $postings = $index['postings'][$term] ?? [];
            $idf = log(1 + ($n - count($postings) + 0.5) / (count($postings) + 0.5));
            foreach ($postings as $doc => $tf) {
                $len = (int) $sections[$doc]['len'];
                $scores[$doc] = ($scores[$doc] ?? 0.0)
                    + $idf * ($tf * (self::K1 + 1)) / ($tf + self::K1 * (1 - self::B + self::B * $len / max(1.0, $index['avgdl'])));
            }
        }
        foreach ($scores as $doc => &$score) {
            $s = $sections[$doc];
            $score += $this->aliasScore($query, $terms, self::ALIASES[$s['number'] ?? ''] ?? []);
            $titleTerms = self::tokens($s['title']);
            $score += count(array_intersect($terms, $titleTerms)) * 0.55;
            if (isset($terms[0]) && in_array($terms[0], $titleTerms, true)) $score += 2.5;
            if ($agenda !== null && $this->matchesAgenda($s['number'], $agenda)) {
                $score += 1.75;
            }
            if ($s['overview']) {
                $score *= 0.72;
            }
        }
        unset($score);
        foreach ($exact as $doc => $boost) {
            $scores[$doc] = ($scores[$doc] ?? 0.0) + $boost;
        }
        arsort($scores, SORT_NUMERIC);
        $out = [];
        foreach (array_slice($scores, 0, max(1, min(self::MAX_RESULTS, $limit)), true) as $doc => $score) {
            $s = $sections[$doc];
            $out[] = [
                'section_id' => $s['id'],
                'chapter' => $s['chapter'],
                'title' => $s['title'],
                'url' => self::url($s['file'], $s['slug']),
                'snippet' => $this->snippet($s['text'], $terms),
                'score' => round($score, 3),
                'section_number' => $s['number'],
            ];
        }
        return $out;
    }

    /** @param array<string,mixed> $index @return array<int,float> */
    private function exactSections(string $query, array $index): array
    {
        $exact = [];
        $query = self::normalize($query);
        preg_match_all('/(?<![\d.])\d{1,3}(?:\.\d{1,3}){1,6}(?!\d|\.\d)/', $query, $dotted);
        if (preg_match('/^(?:kapitola|kap\.|oddil)\s+(\d{1,3})[.]?$/', $query, $chapter) === 1) {
            $dotted[0][] = $chapter[1];
        }
        foreach ($dotted[0] as $number) {
            foreach ($index['numbers'][$number] ?? [] as $doc) {
                $exact[$doc] = 1000.0;
            }
        }
        preg_match_all('~(?:^|[\s(\x22\x27]|https?://[a-z0-9.-]+)(/[a-z0-9_/?#=&-]+)~', $query, $paths);
        foreach ($paths[1] as $path) {
            $doc = $index['targets'][$path] ?? null;
            if ($doc !== null) {
                $exact[$doc] = 1500.0;
            }
            foreach (self::NAVIGATION[$path] ?? [] as $order => $number) {
                foreach ($index['numbers'][$number] ?? [] as $routeDoc) {
                    $exact[$routeDoc] = 1500.0 - 20 * $order;
                }
            }
        }
        foreach (self::statuteRefs($query) as $reference) {
            foreach ($index['statutes'][$reference] ?? [] as $doc => $weight) {
                $exact[$doc] = max($exact[$doc] ?? 0.0, $weight);
            }
        }
        return $exact;
    }

    /** @return list<string> */
    private static function statuteRefs(string $text): array
    {
        preg_match_all('/§\s*(\d{1,3}[a-z]?)(?![a-z0-9.]|\d)/u', self::normalize($text), $matches);
        return array_values(array_unique($matches[1]));
    }

    /** @param list<string> $terms @param list<string> $aliases */
    private function aliasScore(string $query, array $terms, array $aliases): float
    {
        $normalized = self::normalize($query);
        $score = 0.0;
        foreach ($aliases as $alias) {
            if (preg_match('/(?<![a-z0-9_])' . preg_quote(self::normalize($alias), '/') . '(?![a-z0-9_])/', $normalized) === 1) {
                $score = max($score, 24.0);
                continue;
            }
            $words = array_values(array_unique(self::tokens($alias)));
            if (count($words) >= 2 && array_diff($words, $terms) === []) {
                $score = max($score, 11.0 + count($words));
            }
        }
        return $score;
    }

    private function matchesAgenda(?string $number, string $agenda): bool
    {
        foreach (self::NAVIGATION[$agenda] ?? [] as $prefix) {
            if ($number === $prefix || str_starts_with($number ?? '', $prefix . '.')) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $terms */
    private function snippet(string $text, array $terms): string
    {
        $best = '';
        $score = -1;
        foreach (preg_split('/\n+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $line = trim($line);
            $matches = count(array_intersect($terms, self::tokens($line)));
            if ($line !== '' && $matches > $score) {
                $best = $line;
                $score = $matches;
            }
        }
        if (mb_strlen($best) <= self::SNIPPET_CHARS) {
            return $best;
        }
        $words = preg_split('/\s+/u', $best, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $offset = 0;
        foreach ($words as $word) {
            if (array_intersect($terms, self::tokens($word)) !== []) {
                break;
            }
            $offset += mb_strlen($word) + 1;
        }
        $start = min(max(0, $offset - 80), mb_strlen($best) - self::SNIPPET_CHARS);
        $end = $start + self::SNIPPET_CHARS;
        return ($start > 0 ? '…' : '') . mb_substr($best, $start, self::SNIPPET_CHARS) . ($end < mb_strlen($best) ? '…' : '');
    }

    /** @return array{section_id:string, chapter:string, title:string, url:string, text:string, truncated:bool, offset:int, next_offset:?int, total_chars:int}|null */
    public function section(string $sectionId, int $offset = 0): ?array
    {
        $index = $this->index();
        $doc = $index['ids'][$sectionId] ?? null;
        if ($doc === null || $offset < 0) {
            return null;
        }
        $s = $index['sections'][$doc];
        $raw = @file_get_contents($this->dir() . '/' . $s['file'] . '.md');
        if ($raw === false) {
            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $chunk = [];
        $inFence = false;
        for ($i = (int) $s['line']; $i < count($lines); $i++) {
            $line = $lines[$i];
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) $inFence = !$inFence;
            if ($i > (int) $s['line'] && !$inFence && preg_match('/^(#{1,6})\s+/', $line, $m) === 1
                && strlen($m[1]) <= (int) $s['level']) {
                break;
            }
            $chunk[] = $line;
        }
        $text = $this->cleanMarkdown(implode("\n", $chunk), (string) $s['file']);
        $total = mb_strlen($text);
        if ($offset >= $total) {
            return null;
        }
        $next = $offset + self::MAX_SECTION_CHARS;
        $part = mb_substr($text, $offset, self::MAX_SECTION_CHARS);
        if ($next < $total) {
            $boundary = mb_strrpos($part, "\n");
            if ($boundary !== false && $boundary >= (int) (self::MAX_SECTION_CHARS * 0.7)) {
                $next = $offset + $boundary + 1;
                $part = mb_substr($part, 0, $boundary + 1);
            }
        }
        return [
            'section_id' => $s['id'],
            'chapter' => $s['chapter'],
            'title' => $s['title'],
            'url' => self::url($s['file'], $s['slug']),
            'text' => $part,
            'truncated' => $next < $total,
            'offset' => $offset,
            'next_offset' => $next < $total ? $next : null,
            'total_chars' => $total,
        ];
    }

    public static function url(string $file, string $slug): string
    {
        return '/manual?ch=' . rawurlencode($file) . ($slug !== '' ? '#' . $slug : '');
    }

    /** Kotva nadpisu, shodná s `mdSlug()` v `tools/generateManualHtml.php`. */
    public static function slug(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        if (function_exists('iconv')) {
            $tr = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($tr !== false) $s = $tr;
        }
        $s = (string) preg_replace('/[^a-z0-9\s-]/', '', $s);
        $s = (string) preg_replace('/[\s_]+/', '-', $s);
        $s = (string) preg_replace('/-+/', '-', $s);
        return trim($s, '-');
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $text = self::normalize($text);
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (strlen($word) < 2 || in_array($word, self::STOPWORDS, true)) continue;
            $out[] = self::stem($word);
        }
        return $out;
    }

    private static function normalize(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), self::ACCENTS);
    }

    private static function stem(string $word): string
    {
        if (ctype_digit($word)) return $word;
        $canonical = match ($word) {
            'czk', 'kc', 'korun', 'korunach', 'korunova', 'korunovy', 'korunove' => 'czk',
            'eur', 'euro', 'eura', 'eurech', 'eure', 'eurovy', 'eurova' => 'eur',
            'hromadne', 'hromadna', 'hromadny' => 'hromadn',
            'zapnout', 'zapnu', 'zapnuti', 'zapnete' => 'zapnout',
            'uhradim', 'uhradit', 'uhrada', 'uhrady', 'uhradou', 'uhrade' => 'uhrad',
            'nastavim', 'nastavit', 'nastaveni' => 'nastav',
            'vystavim', 'vystavit', 'vystaveni' => 'vystav',
            'radek', 'radku', 'radky' => 'radek',
            'spolecniku', 'spolecnik', 'spolecniky' => 'spolecn',
            'zaloha', 'zalohy', 'zalohu', 'zaloh' => 'zaloh',
            'zasob', 'zasoba', 'zasoby' => 'zasob',
            'ctenky', 'uctenka', 'uctenku', 'uctenky', 'uctenkych', 'paragon', 'paragony' => 'uctenk',
            'zpusob', 'zpusobu', 'zpusobem' => 'zpusob',
            default => null,
        };
        if ($canonical !== null) return $canonical;
        foreach (self::ENDINGS as $ending) {
            if (str_ends_with($word, $ending) && strlen($word) - strlen($ending) >= 4) {
                $word = substr($word, 0, -strlen($ending));
                break;
            }
        }
        return substr($word, 0, 7);
    }

    private function dir(): string
    {
        return $this->manualDir ?? Bootstrap::rootDir() . '/manual';
    }

    /** @return array<string,mixed> */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $files = glob($this->dir() . '/*.md') ?: [];
        $files = array_values(array_filter($files, static fn (string $f): bool => preg_match('/^\d+[a-z]?_/i', basename($f)) === 1));
        sort($files, SORT_NATURAL);
        $signature = self::CACHE_VERSION . '|';
        foreach ($files as $f) {
            $signature .= basename($f) . ':' . (int) @filemtime($f) . ':' . (int) @filesize($f) . ';';
        }
        $cacheFile = ($this->cacheDir ?? RuntimePaths::storage('cache/ai-assistant')) . '/manual-index-' . sha1($signature) . '.ser';
        if (is_file($cacheFile)) {
            $cached = @unserialize((string) file_get_contents($cacheFile), ['allowed_classes' => false]);
            if (is_array($cached) && isset($cached['sections'], $cached['postings'], $cached['avgdl'], $cached['ids'], $cached['targets'], $cached['numbers'], $cached['statutes'])) {
                return $this->index = $cached;
            }
        }
        $this->index = $this->build($files);
        $dir = dirname($cacheFile);
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            $tmp = $cacheFile . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, serialize($this->index)) !== false && @rename($tmp, $cacheFile)) {
                foreach (glob($dir . '/manual-index-*.ser') ?: [] as $old) {
                    if ($old !== $cacheFile) @unlink($old);
                }
            }
            if (is_file($tmp)) @unlink($tmp);
        }
        return $this->index;
    }

    /** @param list<string> $files @return array<string,mixed> */
    private function build(array $files): array
    {
        $sections = [];
        $postings = [];
        $ids = [];
        $numbers = [];
        $targets = [];
        $statutes = [];
        $total = 0;
        foreach ($files as $path) {
            $file = pathinfo($path, PATHINFO_FILENAME);
            $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($path)) ?: [];
            $chapter = $file;
            $headings = [];
            $current = null;
            $body = [];
            $inFence = false;
            $flush = function () use (&$current, &$body, &$sections, &$postings, &$total, &$ids, &$numbers, &$targets, &$statutes, &$chapter, $file): void {
                if ($current === null) return;
                $text = $this->cleanMarkdown(implode("\n", $body), $file);
                $searchText = (string) preg_replace('/\]\([^)]*\)/', ']', $text);
                $searchText = (string) preg_replace('/^\s*[`~]{3,}.*?^\s*[`~]{3,}[^\n]*$/ms', '', $searchText);
                $tf = [];
                foreach (self::tokens($current['title']) as $t) $tf[$t] = ($tf[$t] ?? 0) + self::TITLE_WEIGHT;
                foreach (array_unique(self::tokens($current['parent'] . ' ' . $chapter)) as $t) $tf[$t] = ($tf[$t] ?? 0) + 1;
                foreach (self::tokens($searchText) as $t) $tf[$t] = ($tf[$t] ?? 0) + 1;
                foreach (self::ALIASES[$current['number'] ?? ''] ?? [] as $alias) {
                    foreach (array_unique(self::tokens($alias)) as $t) $tf[$t] = ($tf[$t] ?? 0) + 1;
                }
                $doc = count($sections);
                $len = array_sum($tf);
                $total += $len;
                foreach ($tf as $t => $n) $postings[$t][$doc] = $n;
                $ids[$current['id']] ??= $doc;
                if ($current['number'] !== null) {
                    $numbers[$current['number']][] = $doc;
                }
                $targets[strtolower(self::url($file, $current['slug']))] ??= $doc;
                foreach (self::statuteRefs($searchText) as $reference) $statutes[$reference][$doc] = 8.0;
                foreach (self::statuteRefs($current['title']) as $reference) $statutes[$reference][$doc] = 35.0;
                $sections[] = $current + [
                    'chapter' => $chapter,
                    'len' => $len,
                    'text' => $searchText,
                    'overview' => $current['level'] === 1
                        || preg_match('/souvisejici kapitoly|cast[eé] dotazy|priklady dotazu|co dal|rozcestnik/u', self::normalize($current['title'])) === 1,
                ];
                $current = null;
                $body = [];
            };
            foreach ($lines as $no => $line) {
                if (preg_match('/^\s*(```|~~~)/', $line) === 1) $inFence = !$inFence;
                if (!$inFence && preg_match('/^(#{1,6})\s+(.*)$/', trim($line), $m) === 1) {
                    $level = strlen($m[1]);
                    $flush();
                    $title = trim(str_replace('`', '', $m[2]));
                    $slug = $level === 1 ? '' : self::slug(trim($m[2]));
                    if ($level === 1) $chapter = $title;
                    foreach (array_keys($headings) as $headingLevel) {
                        if ($headingLevel >= $level) unset($headings[$headingLevel]);
                    }
                    preg_match('/^(\d+(?:\.\d+)*)(?:[.\s]|$)/', $title, $number);
                    $current = [
                        'id' => $file . ($slug === '' ? '' : '#' . $slug),
                        'file' => $file,
                        'slug' => $slug,
                        'title' => $title,
                        'level' => $level,
                        'line' => $no,
                        'number' => $number[1] ?? null,
                        'parent' => implode(' ', array_slice($headings, -1)),
                    ];
                    $headings[$level] = $title;
                    continue;
                }
                if ($current !== null) $body[] = $line;
            }
            $flush();
        }
        return [
            'sections' => $sections,
            'postings' => $postings,
            'avgdl' => $sections === [] ? 0.0 : $total / count($sections),
            'ids' => $ids,
            'numbers' => $numbers,
            'targets' => $targets,
            'statutes' => $statutes,
        ];
    }

    /** Odstraní obrázky a komentáře a přepíše odkazy na kapitoly na URL manuálu. */
    private function cleanMarkdown(string $md, string $file): string
    {
        $md = (string) preg_replace('/<!--.*?-->/s', '', $md);
        $md = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $md);
        $md = (string) preg_replace_callback('/\]\(([^)\s]+)\)/', static function (array $m) use ($file): string {
            $href = $m[1];
            if (preg_match('~^([0-9]{2,3}[a-z]?_[^/#]+)\.md(#.+)?$~i', $href, $hm) === 1) {
                $href = '/manual?ch=' . $hm[1] . ($hm[2] ?? '');
            } elseif (str_starts_with($href, '#')) {
                $href = '/manual?ch=' . $file . $href;
            }
            return '](' . $href . ')';
        }, $md);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $md));
    }
}
