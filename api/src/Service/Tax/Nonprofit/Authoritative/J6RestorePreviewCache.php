<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Souborový spool náhledu obnovy konceptu J6 (#451) podle vzoru J6PreviewCache: náhled do DB
 * nezapisuje, stránky tříd plánu leží v adresáři tokenu s identitou (uživatel, firma, období,
 * koncept, revize) a omezenou platností. Obnova sama plán počítá znovu a porovná plan_hash.
 */
final class J6RestorePreviewCache
{
    public const int TTL_SECONDS = 900;
    public const int MAX_PER_DRAFT = 3;

    private string $base;

    public function __construct(?string $base = null)
    {
        $base ??= RuntimePaths::storage('cache/j6-restore');
        if (!is_dir($base) && !mkdir($base, 0700, true) && !is_dir($base)) throw new \RuntimeException('J6 restore cache cannot be created.');
        $real = realpath($base);
        if ($real === false) throw new \RuntimeException('J6 restore cache cannot be resolved.');
        $this->base = rtrim($real, '/\\');
    }

    /** Uloží náhled plánu a vrátí token. */
    public function store(array $identity, J6DraftRestorePlan $plan, ?int $now = null): string
    {
        $now ??= time();
        $this->cleanup($now);
        $token = bin2hex(random_bytes(32));
        $work = $this->base . DIRECTORY_SEPARATOR . 'work-' . $token;
        if (!mkdir($work, 0700)) throw new \RuntimeException('J6 restore workspace cannot be created.');
        try {
            $this->write($work, '.j6-restore-owner', ['token' => $token, 'created_at' => $now]);
            foreach (J6DraftRestorePlanner::PAGE_KINDS as $kind) {
                $page = 0;
                foreach ($plan->pages($kind) as $rows) {
                    $this->write($work, sprintf('%s-%08d.json', $kind, $page), ['kind' => $kind, 'page' => $page, 'rows' => $rows]);
                    ++$page;
                }
            }
            $this->write($work, 'metadata.json', ['token' => $token, 'identity' => $identity, 'plan_hash' => $plan->planHash,
                'counts' => $plan->counts, 'created_at' => $now, 'expires_at' => $now + self::TTL_SECONDS]);
            $target = $this->path($token, false);
            if (!rename($work, $target)) throw new \RuntimeException('J6 restore preview cannot be published.');
        } catch (\Throwable $failure) {
            if (is_dir($work)) $this->remove($work);
            throw $failure;
        }
        $this->retain($identity);
        return $token;
    }

    /** Stránka třídy; neplatný, cizí nebo prošlý token = UnexpectedValueException. */
    public function read(string $token, array $identity, string $kind, int $page, ?int $now = null): array
    {
        if (!in_array($kind, J6DraftRestorePlanner::PAGE_KINDS, true) || $page < 0) throw new \InvalidArgumentException('Restore page is invalid.');
        $directory = $this->path($token, true);
        $metadata = $this->json($directory, 'metadata.json');
        if (!is_array($metadata['identity'] ?? null) || !hash_equals(NonprofitTaxRules::canonicalJson($metadata['identity']), NonprofitTaxRules::canonicalJson($identity))
            || !is_int($metadata['expires_at'] ?? null) || $metadata['expires_at'] < ($now ?? time())) {
            throw new \UnexpectedValueException('J6 restore preview was not found.');
        }
        $file = sprintf('%s-%08d.json', $kind, $page);
        if (!is_file($directory . DIRECTORY_SEPARATOR . $file)) return ['rows' => [], 'next_page' => null];
        $stored = $this->json($directory, $file);
        if (($stored['kind'] ?? null) !== $kind || ($stored['page'] ?? null) !== $page || !is_array($stored['rows'] ?? null)) {
            throw new \UnexpectedValueException('J6 restore preview page is invalid.');
        }
        $next = is_file($directory . DIRECTORY_SEPARATOR . sprintf('%s-%08d.json', $kind, $page + 1)) ? $page + 1 : null;
        return ['rows' => $stored['rows'], 'next_page' => $next];
    }

    public function cleanup(?int $now = null): int
    {
        $now ??= time();
        $removed = 0;
        foreach (new \DirectoryIterator($this->base) as $entry) {
            if ($entry->isDot() || !$entry->isDir() || preg_match('/^(restore|work)-[a-f0-9]{64}$/D', $entry->getFilename()) !== 1) continue;
            try {
                $owner = $this->json($entry->getPathname(), '.j6-restore-owner');
                if (($owner['created_at'] ?? PHP_INT_MAX) + self::TTL_SECONDS < $now) {
                    $this->remove($entry->getPathname());
                    ++$removed;
                }
            } catch (\Throwable) {}
        }
        return $removed;
    }

    /** Pro jeden koncept nejvýše MAX_PER_DRAFT náhledů; starší se smažou. */
    private function retain(array $identity): void
    {
        $matches = [];
        foreach (new \DirectoryIterator($this->base) as $entry) {
            if ($entry->isDot() || !$entry->isDir() || preg_match('/^restore-[a-f0-9]{64}$/D', $entry->getFilename()) !== 1) continue;
            try {
                $meta = $this->json($entry->getPathname(), 'metadata.json');
                $same = ($meta['identity']['draft_id'] ?? null) === ($identity['draft_id'] ?? null)
                    && ($meta['identity']['supplier_id'] ?? null) === ($identity['supplier_id'] ?? null);
                if ($same) $matches[] = [$entry->getPathname(), (int) ($meta['created_at'] ?? 0)];
            } catch (\Throwable) {}
        }
        usort($matches, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
        foreach (array_slice($matches, self::MAX_PER_DRAFT) as [$path]) {
            try { $this->remove($path); } catch (\Throwable) {}
        }
    }

    private function path(string $token, bool $mustExist): string
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) throw new \UnexpectedValueException('J6 restore preview was not found.');
        $path = $this->base . DIRECTORY_SEPARATOR . 'restore-' . $token;
        if ($mustExist && !is_dir($path)) throw new \UnexpectedValueException('J6 restore preview was not found.');
        return $path;
    }

    private function write(string $directory, string $name, array $payload): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        $part = $path . '.part';
        if (file_put_contents($part, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false
            || !rename($part, $path)) {
            throw new \RuntimeException('J6 restore preview file cannot be written.');
        }
    }

    private function json(string $directory, string $name): array
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        $real = realpath($path);
        $parent = realpath($directory);
        if ($real === false || $parent === false || strtolower(dirname($real)) !== strtolower($parent)) {
            throw new \UnexpectedValueException('J6 restore preview file is invalid.');
        }
        $data = json_decode((string) file_get_contents($real), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new \UnexpectedValueException('J6 restore preview file is invalid.');
        return $data;
    }

    private function remove(string $directory): void
    {
        $parent = realpath(dirname($directory));
        if ($parent === false || strtolower($parent) !== strtolower($this->base)
            || preg_match('/^(restore|work)-[a-f0-9]{64}$/D', basename($directory)) !== 1) {
            throw new \RuntimeException('J6 restore directory is not owned.');
        }
        foreach (new \DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) continue;
            if ($entry->isLink() || !$entry->isFile()) throw new \RuntimeException('J6 restore directory contains an unsupported entry.');
            if (!unlink($entry->getPathname())) throw new \RuntimeException('J6 restore cleanup failed.');
        }
        if (!rmdir($directory)) throw new \RuntimeException('J6 restore cleanup failed.');
    }
}
