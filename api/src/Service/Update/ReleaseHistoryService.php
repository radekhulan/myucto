<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;

/**
 * Historie publikovaných vydání s poznámkami.
 *
 * `releases.json` vzniká při vydání (`tools/build-releases-json.php`), je přílohou
 * releasu a zároveň součástí Docker image i nativního balíčku. Novější verze než
 * běžící zná aplikace jen ze staženého souboru, proto se oba zdroje slučují.
 * Ve vývojové kopii bez sestaveného souboru se čtou přímo `.github/release-notes`.
 */
final class ReleaseHistoryService
{
    public const SCHEMA = 1;
    public const FILE = 'releases.json';
    private const DOWNLOAD_URL = 'https://github.com/radekhulan/myucto/releases/download/v%s/releases.json';
    private const RELEASE_PAGE = 'https://github.com/radekhulan/myucto/releases/tag/v';
    private const MAX_BYTES = 8_388_608;
    private const MAX_NOTES = 200_000;
    private const TIMEOUT = 15;

    private readonly string $rootDir;
    private readonly string $cachePath;

    /** @var array<string,array{version:string,published_at:?string,summary:string,notes_md:string,url:string}>|null */
    private ?array $releases = null;

    /** @param (\Closure(string):?string)|null $fetch jen pro testy */
    public function __construct(?string $rootDir = null, ?string $cachePath = null, private readonly ?\Closure $fetch = null)
    {
        $this->rootDir = $rootDir ?? Bootstrap::rootDir();
        $this->cachePath = $cachePath ?? RuntimePaths::storage(self::FILE);
    }

    /**
     * Stáhne historii přiloženou k vydání `$latest`, pokud ji místně ještě nemáme.
     *
     * @return bool true = historie vydání `$latest` obsahuje
     */
    public function refresh(string $latest): bool
    {
        if (!ReleaseNotes::isVersion($latest)) return false;
        if (isset($this->all()[$latest])) return true;

        $raw = $this->download(sprintf(self::DOWNLOAD_URL, $latest));
        if ($raw === null || !isset(self::parse($raw)[$latest])) return false;

        $dir = dirname($this->cachePath);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $tmp = $this->cachePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $raw) !== strlen($raw) || !@rename($tmp, $this->cachePath)) {
            @unlink($tmp);
            return false;
        }
        $this->releases = null;

        return isset($this->all()[$latest]);
    }

    /**
     * Vydání novější než `$from` až po `$to` včetně, od nejnovějšího.
     *
     * `complete = false`: cílové vydání v historii chybí, nebo historie nesahá
     * k výchozí verzi. Seznam pak může mít mezeru a volající na to upozorní.
     *
     * @param array{notes_md?:?string,url?:?string,published_at?:?string} $target známé údaje o cílovém vydání
     * @return array{from:string,to:string,count:int,complete:bool,releases:list<array{version:string,published_at:?string,summary:string,notes_md:string,url:string}>}
     */
    public function between(string $from, string $to, array $target = []): array
    {
        $all = $this->all();
        $complete = isset($all[$to]) && $all !== []
            && version_compare((string) array_key_last($all), $from, '<=');
        if (!isset($all[$to]) && ReleaseNotes::isVersion($to)) {
            $all[$to] = self::entry($to, $target['published_at'] ?? null, (string) ($target['notes_md'] ?? ''), null);
            uksort($all, static fn ($a, $b): int => version_compare((string) $b, (string) $a));
        }
        $list = array_values(array_filter($all, static fn (array $r): bool =>
            version_compare($r['version'], $from, '>') && version_compare($r['version'], $to, '<=')));

        return ['from' => $from, 'to' => $to, 'count' => count($list), 'complete' => $complete, 'releases' => $list];
    }

    /**
     * Všechna známá vydání od nejnovějšího.
     *
     * @return array<string,array{version:string,published_at:?string,summary:string,notes_md:string,url:string}>
     */
    public function all(): array
    {
        if ($this->releases !== null) return $this->releases;

        $bundled = $this->readFile($this->rootDir . '/api/resources/releases/' . self::FILE);
        $all = $this->readFile($this->cachePath) + $bundled;
        if ($bundled === []) $all += $this->fromSourceNotes();
        uksort($all, static fn ($a, $b): int => version_compare((string) $b, (string) $a));

        return $this->releases = $all;
    }

    /** @return array<string,array{version:string,published_at:?string,summary:string,notes_md:string,url:string}> */
    private static function parse(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES) return [];
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['schema'] ?? null) !== self::SCHEMA || !is_array($data['releases'] ?? null)) return [];
        $out = [];
        foreach ($data['releases'] as $row) {
            if (!is_array($row) || !is_string($row['version'] ?? null) || !ReleaseNotes::isVersion($row['version'])) continue;
            $notes = is_string($row['notes_md'] ?? null) ? $row['notes_md'] : '';
            $out[$row['version']] = self::entry(
                $row['version'],
                is_string($row['published_at'] ?? null) ? $row['published_at'] : null,
                mb_strcut($notes, 0, self::MAX_NOTES),
                is_string($row['summary'] ?? null) ? mb_substr($row['summary'], 0, 400) : null,
            );
        }

        return $out;
    }

    /** @return array{version:string,published_at:?string,summary:string,notes_md:string,url:string} */
    private static function entry(string $version, ?string $publishedAt, string $notes, ?string $summary): array
    {
        $ts = $publishedAt !== null && $publishedAt !== '' ? strtotime($publishedAt) : false;

        return [
            'version'      => $version,
            'published_at' => $ts !== false ? date(\DateTimeInterface::ATOM, $ts) : null,
            'summary'      => $summary ?? ReleaseNotes::summary($notes),
            'notes_md'     => ReleaseNotes::body($notes),
            // Odkaz se skládá z ověřené verze, adresa ze staženého souboru se nepoužívá.
            'url'          => self::RELEASE_PAGE . $version,
        ];
    }

    /** @return array<string,array{version:string,published_at:?string,summary:string,notes_md:string,url:string}> */
    private function readFile(string $path): array
    {
        if (!is_file($path)) return [];
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);

        return is_string($raw) ? self::parse($raw) : [];
    }

    /** @return array<string,array{version:string,published_at:?string,summary:string,notes_md:string,url:string}> */
    private function fromSourceNotes(): array
    {
        $current = trim((string) @file_get_contents($this->rootDir . '/VERSION'));
        $out = [];
        foreach (glob($this->rootDir . '/.github/release-notes/v*.md') ?: [] as $file) {
            $version = substr(basename($file, '.md'), 1);
            if (!ReleaseNotes::isVersion($version) || version_compare($version, $current, '>')) continue;
            $out[$version] = self::entry($version, null, (string) @file_get_contents($file), null);
        }

        return $out;
    }

    private function download(string $url): ?string
    {
        if ($this->fetch !== null) return ($this->fetch)($url);
        $ctx = stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => "User-Agent: MyUcto.cz/version-check\r\n",
            'timeout'       => self::TIMEOUT,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES + 1);
        $ok = false;
        foreach (http_get_last_response_headers() ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m) === 1) $ok = (int) $m[1] === 200;
        }

        return $ok && is_string($raw) ? $raw : null;
    }
}
