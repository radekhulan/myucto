<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use MyInvoice\Infrastructure\Config\RuntimePaths;

/**
 * Pojistka proti výpadku serverů ČNB sdílená všemi procesy instance (web, cron, migrate.php).
 *
 * Když server ČNB neodpovídá, každý dotaz dřív spálil celý síťový timeout: denní kurz
 * až osmkrát po 5 s (zpětné dohledání dne), roční soubor 30 s. Při nasazení na flotilu
 * se to násobilo počtem instancí (prosinec 2026: 34 s místo 5 s na instanci). Po prvním
 * selhání spojení se proto na {@see self::PAUSE_SECONDS} na daný server vůbec nesahá.
 *
 * Pauza se vede zvlášť pro každý zdroj ({@see self::API}, {@see self::WEB}): v prosinci
 * 2026 byl www.cnb.cz z adres hostingu SaaS nedostupný, zatímco api.cnb.cz běžel.
 */
final class CnbOutage
{
    public const PAUSE_SECONDS = 600;

    public const API = 'api';
    public const WEB = 'www';

    private readonly string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? RuntimePaths::storage('cache/cnb-outage.json');
    }

    /** Trvá pauza zdroje po nedávném výpadku? */
    public function active(string $source, ?int $now = null): bool
    {
        return (int) ($this->state()[$source]['until'] ?? 0) > ($now ?? time());
    }

    /** Server ČNB neodpověděl (spojení, timeout, chyba serveru): pauza pro všechny procesy instance. */
    public function trip(string $source, string $reason, ?int $now = null): void
    {
        $now ??= time();
        $state = $this->state();
        $state[$source] = [
            'since' => gmdate('c', $now),
            'until' => $now + self::PAUSE_SECONDS,
            'reason' => mb_substr($reason, 0, 300),
        ];
        $this->write($state);
    }

    /** Server ČNB odpověděl: pauzu zdroje zrušit. */
    public function clear(string $source): void
    {
        $state = $this->state();
        if (!isset($state[$source])) {
            return;
        }
        unset($state[$source]);
        if ($state === []) {
            @unlink($this->file);
            return;
        }
        $this->write($state);
    }

    /** @return array<string,array{since?:string,until?:int,reason?:string}> */
    private function state(): array
    {
        $raw = @file_get_contents($this->file);
        $state = $raw === false ? null : json_decode($raw, true);
        return is_array($state) ? $state : [];
    }

    /** @param array<string,mixed> $state */
    private function write(array $state): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->file, (string) json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}
