<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Abra;

use MyInvoice\Service\Http\OutboundUrlGuard;

/**
 * Čtecí klient ABRA Flexi s úplnou souborovou cache odpovědí pro ladění převodu
 * (CLI `api/bin/abra-flexi-run.php`). Každý požadavek se uloží podle evidence a dotazu,
 * opakovaný běh ho přehraje bez dotazu na zdroj, který má denní limit požadavků.
 * V režimu offline chybějící odpověď převod zastaví místo dotazu na zdroj.
 */
final class AbraRecordingClient extends AbraReadOnlyClient
{
    private int $hits = 0;
    private int $misses = 0;

    public function __construct(OutboundUrlGuard $http, private readonly string $directory, private readonly bool $offline = false)
    {
        parent::__construct($http);
        if ($directory === '' || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) {
            throw new \InvalidArgumentException('Adresář cache ABRA Flexi nelze vytvořit.');
        }
    }

    public function get(array $credentials, string $evidence, array $query = []): array
    {
        return $this->remember('get', $evidence, $query, fn (): array => parent::get($credentials, $evidence, $query));
    }

    /** Bloky se cachují celé zde, kontrola aktuálnosti stránkové cache by přidala neopakovatelné dotazy. */
    public function usePageCache(?AbraPageCache $cache): void
    {
        parent::usePageCache(null);
    }

    public function changesStatus(array $credentials): bool
    {
        $payload = $this->remember('changes-status', '', [], fn (): array => ['success' => parent::changesStatus($credentials)]);
        return (bool) ($payload['success'] ?? false);
    }

    public function changes(array $credentials, int|string $cursor): array
    {
        return $this->remember('changes', '', ['start' => (string) $cursor], fn (): array => parent::changes($credentials, $cursor));
    }

    /** @return array{hits:int,misses:int} */
    public function stats(): array
    {
        return ['hits' => $this->hits, 'misses' => $this->misses];
    }

    /** @param \Closure():array<mixed> $fetch @return array<mixed> */
    private function remember(string $kind, string $evidence, array $query, \Closure $fetch): array
    {
        $name = preg_replace('/[^a-z0-9-]+/', '-', $kind . '-' . str_replace('/', '-', $evidence));
        $path = $this->directory . DIRECTORY_SEPARATOR . trim((string) $name, '-') . '-'
            . hash('sha256', json_encode([$kind, $evidence, $query], JSON_THROW_ON_ERROR)) . '.json';
        $bytes = @file_get_contents($path);
        if (is_string($bytes)) {
            $cached = json_decode($bytes, true);
            if (is_array($cached) && isset($cached['response']) && is_array($cached['response'])) {
                $this->hits++;
                return $cached['response'];
            }
            if (is_array($cached) && isset($cached['error']['code'])) {
                $this->hits++;
                throw new AbraException((string) $cached['error']['code'], (string) ($cached['error']['message'] ?? ''), [], 422);
            }
        }
        if ($this->offline) {
            throw new AbraException('offline_cache_miss', 'Odpověď ABRA Flexi není v lokální cache: ' . $kind . ' ' . $evidence . ' ' . json_encode($query, JSON_UNESCAPED_UNICODE));
        }
        $this->misses++;
        try {
            $response = $fetch();
        } catch (AbraException $error) {
            if (in_array($error->errorCode, ['abra_http_400', 'abra_http_404'], true)) {
                $this->write($path, ['request' => [$kind, $evidence, $query], 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]]);
            }
            throw $error;
        }
        $this->write($path, ['request' => [$kind, $evidence, $query], 'response' => $response]);
        return $response;
    }

    /** @param array<string,mixed> $payload */
    private function write(string $path, array $payload): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $path);
    }
}
