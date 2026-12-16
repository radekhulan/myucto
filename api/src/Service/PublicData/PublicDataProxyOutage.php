<?php

declare(strict_types=1);

namespace MyInvoice\Service\PublicData;

use MyInvoice\Infrastructure\Config\RuntimePaths;

/**
 * Pauza sdílené cache veřejných zdrojů po jejím selhání, sdílená všemi procesy instance.
 *
 * Stejný vzor jako {@see \MyInvoice\Service\Currency\CnbOutage}, ale samostatný soubor:
 * výpadek cache nic neříká o dostupnosti ČNB nebo ARES a naopak. Během pauzy jdou
 * požadavky rovnou na zdroj, takže nefunkční cache stojí nejvýš jeden krátký timeout
 * za {@see self::PAUSE_SECONDS}.
 */
final class PublicDataProxyOutage
{
    public const PAUSE_SECONDS = 600;

    private readonly string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? RuntimePaths::storage('cache/public-data-proxy-outage.json');
    }

    /** Trvá pauza cache po nedávném selhání? */
    public function active(?int $now = null): bool
    {
        return (int) ($this->state()['until'] ?? 0) > ($now ?? time());
    }

    /** Cache selhala (spojení, timeout, chyba serveru, nepoužitelná odpověď): pauza pro všechny procesy instance. */
    public function trip(string $reason, ?int $now = null): void
    {
        $now ??= time();
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->file, (string) json_encode([
            'since' => gmdate('c', $now),
            'until' => $now + self::PAUSE_SECONDS,
            'reason' => mb_substr($reason, 0, 300),
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** Cache odpověděla: pauzu zrušit. */
    public function clear(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    /** @return array{since?:string,until?:int,reason?:string} */
    private function state(): array
    {
        $raw = @file_get_contents($this->file);
        $state = $raw === false ? null : json_decode($raw, true);
        return is_array($state) ? $state : [];
    }
}
