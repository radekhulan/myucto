<?php

declare(strict_types=1);

namespace MyInvoice\Service\Export;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use PDO;

/**
 * Úklid exportů na pozadí s omezenou dobou uchování (cron-cleanup): skončené úlohy
 * starší {@see RETENTION_DAYS} dní se smažou i se svým ZIPem. Do té doby je uživatel
 * může stáhnout nebo smazat ručně.
 *
 * Řádek úlohy se smaže vždy (jako dřív u měsíčních exportů). Balíčky podkladů úklid navíc
 * hledá i bez úlohy (pád workeru, dočasné soubory libzip, soubor, který při mazání úlohy
 * nešel smazat), aby doklady nezůstaly na disku natrvalo.
 */
final class RetainedExportCleaner
{
    /** Doba uchování hotových exportů ve dnech; UI z ní počítá datum expirace. */
    public const RETENTION_DAYS = 7;

    public function __construct(
        private readonly Connection $db,
        private readonly ?Config $config = null,
    ) {}

    /**
     * Zdroj úlohy → kořen úložiště, klíč do reportu cronu, uklízené stavy a zda uklízet
     * i soubory bez úlohy.
     *
     * @return array<string, array{base:string, key:string, statuses:list<string>, orphans:bool}>
     */
    public function sources(): array
    {
        return [
            // Měsíční export: stavy beze změny proti dřívějšímu kroku cron-cleanup.
            'monthly_export' => [
                'base'     => MonthlyExportService::storageBaseFor($this->config?->dataDir()),
                'key'      => 'monthly_export',
                'statuses' => ['completed', 'failed', 'cancelled'],
                'orphans'  => false,
            ],
            JournalDocumentPackageService::SOURCE => [
                'base'     => JournalDocumentPackageService::storageBase(),
                'key'      => 'document_package',
                // queued/running po 7 dnech = mrtvý worker (balíček se skládá minuty), autor se
                // k dialogu, kde je reaper, už nevrátil; jinak by řádek blokoval limit navždy.
                'statuses' => ['completed', 'completed_with_warnings', 'failed', 'cancelled', 'queued', 'running'],
                'orphans'  => true,
            ],
        ];
    }

    /**
     * @return array<string,int> `<klíč>_jobs` a `<klíč>_files` pro každý zdroj
     */
    public function purge(): array
    {
        $report = [];
        foreach ($this->sources() as $source => $def) {
            $in = implode(',', array_fill(0, count($def['statuses']), '?'));
            $stmt = $this->db->pdo()->prepare(
                // Přes firmy: indexy import_jobs začínají supplier_id, dotaz tak jde po indexu, ne přes celou tabulku.
                "SELECT j.id, j.result_path FROM supplier s
                   JOIN import_jobs j ON j.supplier_id = s.id AND j.source = ?
                  WHERE j.status IN ({$in})
                    AND COALESCE(j.finished_at, j.created_at) < NOW() - INTERVAL " . self::RETENTION_DAYS . ' DAY'
            );
            $stmt->execute([$source, ...$def['statuses']]);
            $baseReal = realpath($def['base']);
            $files = 0;
            $ids = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                // Řádek úlohy se maže vždy (jako dřív u měsíčních exportů). Soubor balíčku, který se
                // teď smazat nepodařilo, uklidí při dalším běhu purgeOrphans jako soubor bez úlohy.
                $ids[] = (int) $row['id'];
                $abs = $this->inside($baseReal, (string) ($row['result_path'] ?? ''));
                if ($abs !== null && @unlink($abs)) {
                    $files++;
                }
            }
            if ($ids !== []) {
                $inIds = implode(',', array_fill(0, count($ids), '?'));
                $this->db->pdo()->prepare("DELETE FROM import_jobs WHERE id IN ({$inIds})")->execute($ids);
            }
            if ($def['orphans'] && $baseReal !== false) {
                $files += $this->purgeOrphans($source, $baseReal);
            }
            $report[$def['key'] . '_jobs'] = count($ids);
            $report[$def['key'] . '_files'] = $files;
        }
        // Balíček s mrtvým workerem ukončí jinak jen dialog autora; do té doby by běžící úloha
        // blokovala nasazení (InstanceHealthProbe). Až po úklidu, aby se stará uvízlá úloha smazala hned.
        $stale = $this->db->pdo()->prepare(
            "UPDATE import_jobs j JOIN supplier s ON s.id = j.supplier_id
                SET j.status = 'failed', j.finished_at = NOW(), j.last_error = ?
              WHERE j.source = ? AND j.status IN ('queued', 'running')
                AND j.updated_at < NOW() - INTERVAL " . ImportJobRepository::STALE_MINUTES . ' MINUTE'
        );
        $stale->execute([JournalDocumentPackageService::STALE_MESSAGE, JournalDocumentPackageService::SOURCE]);
        $report['document_package_stale'] = $stale->rowCount();
        return $report;
    }

    /**
     * Soubory starší než doba uchování, ke kterým už žádná úloha nepatří.
     * Úložiště balíčků patří jedné instalaci (data_dir); sdílené úložiště více databází úklid
     * sirotků nepodporuje (cizí soubor by považoval za sirotka). Náhodná část názvu brání jen kolizi.
     */
    private function purgeOrphans(string $source, string $baseReal): int
    {
        // Soubory leží ve složkách sup-<firma>; známé cesty se čtou jen pro tyto firmy (jedním dotazem).
        $supplierIds = [];
        foreach (glob($baseReal . DIRECTORY_SEPARATOR . 'sup-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^sup-(\d+)$/', basename($dir), $m) === 1) {
                $supplierIds[(int) $m[1]] = true;
            }
        }
        if ($supplierIds === []) {
            return 0;
        }
        $ids = array_keys($supplierIds);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT result_path FROM import_jobs WHERE supplier_id IN ({$in}) AND source = ? AND result_path IS NOT NULL"
        );
        $stmt->execute([...$ids, $source]);
        $known = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rel) {
            $abs = $this->inside($baseReal, (string) $rel);
            if ($abs !== null) {
                $known[strtolower($abs)] = true;
            }
        }
        $limit = time() - self::RETENTION_DAYS * 86400;
        $deleted = 0;
        foreach (glob($baseReal . DIRECTORY_SEPARATOR . 'sup-*' . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            $real = realpath($path);
            if ($real === false || !is_file($real) || isset($known[strtolower($real)])
                || (int) @filemtime($real) >= $limit
                || !str_starts_with(strtolower($real), strtolower($baseReal) . DIRECTORY_SEPARATOR)) {
                continue;
            }
            if (@unlink($real)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /** Soubor úlohy, jen pokud leží pod kořenem úložiště (bez ohledu na velikost písmen). */
    private function inside(string|false $baseReal, string $rel): ?string
    {
        if ($baseReal === false || $rel === '') {
            return null;
        }
        $abs = realpath($baseReal . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rel));
        return $abs !== false && is_file($abs)
            && str_starts_with(strtolower($abs), strtolower($baseReal) . DIRECTORY_SEPARATOR) ? $abs : null;
    }
}
