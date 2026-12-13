<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use MyInvoice\Infrastructure\Config\RuntimePaths;

/**
 * Pojistka proti výpadku webu ČNB sdílená všemi procesy instance (web, cron, migrate.php).
 *
 * Když www.cnb.cz neodpovídá, každý dotaz dřív spálil celý síťový timeout: denní kurz
 * až osmkrát po 5 s (zpětné dohledání dne), roční soubor 30 s. Při nasazení na flotilu
 * se to násobilo počtem instancí (prosinec 2026: 34 s místo 5 s na instanci). Po prvním
 * selhání spojení se proto na {@see self::PAUSE_SECONDS} na ČNB vůbec nesahá a volající
 * rovnou dostane „kurz nestažen", jako by feed nebyl dostupný.
 */
final class CnbOutage
{
    public const PAUSE_SECONDS = 600;

    private readonly string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? RuntimePaths::storage('cache/cnb-outage.json');
    }

    /** Trvá pauza po nedávném výpadku? */
    public function active(?int $now = null): bool
    {
        $raw = @file_get_contents($this->file);
        if ($raw === false) {
            return false;
        }
        $state = json_decode($raw, true);
        return is_array($state) && (int) ($state['until'] ?? 0) > ($now ?? time());
    }

    /** ČNB neodpověděla (spojení, timeout, chyba serveru): pauza pro všechny procesy instance. */
    public function trip(string $reason, ?int $now = null): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $now ??= time();
        @file_put_contents($this->file, (string) json_encode([
            'since' => gmdate('c', $now),
            'until' => $now + self::PAUSE_SECONDS,
            'reason' => mb_substr($reason, 0, 300),
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** ČNB odpověděla: pauzu zrušit. */
    public function clear(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }
}
