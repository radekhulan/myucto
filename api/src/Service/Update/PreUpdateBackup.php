<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Backup\BackupLocation;
use MyInvoice\Service\Cron\BackupEncryption;
use MyInvoice\Service\PhpCliLocator;
use ZipArchive;

/**
 * Záloha databáze před automatickou aktualizací. Ověřuje se obsah archivu,
 * ne jen návratový kód: bez čitelné a úplné zálohy se aktualizace nespustí.
 */
class PreUpdateBackup
{
    private const DUMP_END = '-- Dump completed';

    public function __construct(private readonly Config $config) {}

    /**
     * @return string název ověřené zálohy
     * @throws \RuntimeException záloha nevznikla nebo není v pořádku
     */
    public function create(): string
    {
        $php = PhpCliLocator::resolve();
        if ($php === null) throw new \RuntimeException('Nenašlo se PHP pro spuštění zálohy.');
        $startedAt = time();
        $output = [];
        exec(escapeshellarg($php) . ' ' . escapeshellarg(Bootstrap::rootDir() . '/api/bin/cron-backup.php') . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException('Zálohu databáze se nepodařilo vytvořit: ' . mb_substr(trim(implode(' ', array_slice($output, -3))), 0, 500));
        }

        $newest = null;
        clearstatcache();
        foreach (glob(BackupLocation::resolve($this->config) . '/' . $this->config->get('db.name') . '-2*.zip') ?: [] as $file) {
            if ((int) filemtime($file) >= $startedAt - 1 && ($newest === null || filemtime($file) >= filemtime($newest))) $newest = $file;
        }
        if ($newest === null) throw new \RuntimeException('Záloha databáze skončila bez chyby, ale soubor zálohy chybí.');
        self::verify($newest, BackupEncryption::passwordFromConfig($this->config));

        return basename($newest);
    }

    /** @throws \RuntimeException */
    public static function verify(string $file, string $password = ''): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CHECKCONS) !== true) throw new \RuntimeException('Zálohu databáze nejde otevřít.');
        try {
            if ($password !== '') $zip->setPassword($password);
            $stat = $zip->statIndex(0);
            $stream = $stat !== false ? $zip->getStream($stat['name']) : false;
            if ($stream === false) throw new \RuntimeException('Zálohu databáze nejde přečíst.');
            $read = 0;
            $tail = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 1 << 20);
                if ($chunk === false || $chunk === '') break;
                $read += strlen($chunk);
                $tail = substr($tail . $chunk, -4096);
            }
            fclose($stream);
            if ($read === 0 || $read !== (int) $stat['size'] || !str_contains($tail, self::DUMP_END)) {
                throw new \RuntimeException('Záloha databáze není úplná.');
            }
        } finally {
            $zip->close();
        }
    }
}
