<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Bootstrap;

final class AssistantRuleCatalog
{
    /** @var array<string,mixed>|null */
    private ?array $catalog = null;

    /** @param (\Closure(string):(?array))|null $diagnose */
    public function __construct(
        private readonly ?string $rootDir = null,
        private readonly ?\Closure $diagnose = null,
    ) {}

    /** @return array{available:bool,version:?string,manual_version:?string,reason:?string} */
    public function status(): array
    {
        return $this->load()['status'];
    }

    /** @return list<array<string,mixed>> */
    public function search(string $query, int $limit = 3, bool $verifyState = true): array
    {
        $catalog = $this->load();
        if (!$catalog['status']['available']) {
            return [];
        }
        $query = trim(mb_substr($query, 0, 1000));
        $words = array_unique(ManualSearchService::tokens($query));
        $matches = [];
        foreach ($catalog['definitions'] as $id => $rule) {
            $score = 0;
            foreach ([$id, ...$rule['aliases']] as $alias) {
                if (preg_match('/(?<![\\pL\\pN_])' . preg_quote($alias, '/') . '(?![\\pL\\pN_])/iu', $query) === 1) {
                    $score = max($score, 100 + mb_strlen($alias));
                    continue;
                }
                $aliasWords = array_unique(ManualSearchService::tokens($alias));
                if (count($aliasWords) >= 2 && array_diff($aliasWords, $words) === []) {
                    $score = max($score, count($aliasWords));
                }
            }
            if ($score > 0) $matches[$id] = $score;
        }
        arsort($matches, SORT_NUMERIC);
        $results = [];
        foreach (array_slice(array_keys($matches), 0, max(1, min(5, $limit))) as $id) {
            $rule = $catalog['definitions'][$id];
            $results[] = [
                'id' => $id,
                'title' => $rule['title'],
                'requirements' => $rule['requirements'],
                'reason' => $rule['reason'],
                'remedy' => $rule['remedy'],
                'manual_section_id' => $rule['manual_section_id'],
                'route' => $rule['route'],
                'application_version' => $catalog['status']['version'],
                'manual_version' => $catalog['status']['manual_version'],
            ];
            if ($verifyState && $this->diagnose !== null) {
                $verification = ($this->diagnose)($id);
                if ($verification !== null) {
                    $results[array_key_last($results)]['verification'] = $verification;
                }
            }
        }
        return $results;
    }

    /** @return array<string,mixed> */
    private function load(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }
        $root = $this->rootDir ?? Bootstrap::rootDir();
        $version = trim((string) @file_get_contents($root . '/VERSION'));
        $definitions = require __DIR__ . '/../../../../resources/assistant/rule-definitions.php';
        $expected = require __DIR__ . '/../../../../resources/assistant/rule-attestation.php';
        $actual = self::fingerprints($root, $definitions, false);
        $verified = [];
        foreach ($actual as $id => $digest) {
            if ($version !== '' && $digest['manual_hash'] !== null && $digest['runtime_hash'] !== null
                && $digest['manual_hash'] === ($expected[$id]['manual_hash'] ?? null)
                && $digest['runtime_hash'] === ($expected[$id]['runtime_hash'] ?? null)) {
                $verified[$id] = $definitions[$id];
            }
        }
        $manual = array_column(array_intersect_key($actual, $verified), 'manual_hash');
        $complete = $verified !== [] && count($verified) === count($definitions) && count($verified) === count($expected);
        return $this->catalog = [
            'definitions' => $verified,
            'status' => [
                'available' => $verified !== [],
                'version' => $version !== '' ? $version : null,
                'manual_version' => $manual === [] ? null : hash('sha256', implode('', $manual)),
                'reason' => $complete ? null : 'Pravidla, jejichž zdroje nebo oddíl manuálu nelze ověřit, nejsou dostupná.',
            ],
        ];
    }

    /**
     * Porovnává otisky pouze u cest uvedených v katalogu. Produkční balíček
     * nemusí obsahovat zdrojové soubory webu ani testy.
     *
     * @param array<string,mixed> $definitions
     * @return array<string,array{manual_hash:?string,runtime_hash:?string,review_hash:?string}>
     */
    public static function fingerprints(string $root, array $definitions, bool $includeReview): array
    {
        $results = [];
        foreach ($definitions as $id => $rule) {
            [$chapter, $anchor] = explode('#', $rule['manual_section_id'], 2);
            $manual = self::read($root . '/manual/' . $chapter . '.md');
            $section = $manual === null ? null : self::manualSection($manual, $anchor);
            $runtime = [];
            $review = [];
            foreach ($rule['sources'] as $path => $markers) {
                $live = str_starts_with($path, 'api/src/');
                if (!$live && !$includeReview) {
                    continue;
                }
                $content = self::read($root . '/' . $path);
                $matches = $content !== null;
                foreach ($markers as $marker) {
                    $matches = $matches && str_contains($content, $marker);
                }
                $hash = $matches ? hash('sha256', $content) : null;
                if ($live) $runtime[$path] = $hash;
                $review[$path] = $hash;
            }
            $runtime['route'] = AssistantAppRoutes::allows($rule['route']) ? $rule['route'] : null;
            if ($includeReview) {
                $router = self::read($root . '/web/src/router/workspaceRoutes.ts');
                $route = ltrim(explode('?', $rule['route'], 2)[0], '/');
                $review['route'] = $router !== null && str_contains($router, "path: '" . $route . "'") ? $route : null;
                $review['definitions'] = json_encode($rule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $results[$id] = [
                'manual_hash' => $section === null ? null : hash('sha256', $section),
                'runtime_hash' => self::digest($runtime),
                'review_hash' => $includeReview ? self::digest($review) : null,
            ];
        }
        return $results;
    }

    private static function manualSection(string $manual, string $anchor): ?string
    {
        $start = $end = $level = $fence = null;
        $lines = explode("\n", $manual);
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($fence !== null) {
                if (str_starts_with($line, $fence) && trim($line, $fence[0]) === '') {
                    $fence = null;
                }
                continue;
            }
            if (preg_match('/^(`{3,}|~{3,})/', $line, $match)) {
                $fence = $match[1];
                continue;
            }
            if (!preg_match('/^(#{1,6})\s+(.+)$/', $line, $match)) {
                continue;
            }
            $depth = strlen($match[1]);
            if ($start !== null && $end === null && $depth <= $level) {
                $end = $i;
            }
            if (ManualSearchService::slug($match[2]) === $anchor) {
                if ($start !== null) return null;
                $start = $i;
                $level = $depth;
            }
        }
        if ($start === null) return null;
        return rtrim(implode("\n", array_slice($lines, $start, ($end ?? count($lines)) - $start)));
    }

    private static function read(string $path): ?string
    {
        $stream = @fopen($path, 'r');
        if ($stream === false) {
            return null;
        }
        try {
            $content = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
        return $content === false ? null : str_replace("\r\n", "\n", $content);
    }

    /** @param array<string,string|null> $parts */
    private static function digest(array $parts): ?string
    {
        return in_array(null, $parts, true) ? null : hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }
}
