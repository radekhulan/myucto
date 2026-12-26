<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class InboxProcessedFiles
{
    private readonly string $destination;
    private array $groups = [];

    public function __construct(private readonly string $root, string $subdir)
    {
        $parts = explode('/', rtrim(str_replace('\\', '/', $subdir), '/'));
        $path = $root;
        foreach ($parts as $part) {
            if ($part === '' || preg_match('/[:\x00-\x1f]|[. ]$/D', $part)) {
                throw new \InvalidArgumentException('purchase_invoice.move_processed_to musí být relativní podadresář inboxu bez .. a bez odkazu.');
            }
            $path .= DIRECTORY_SEPARATOR . $part;
            if (is_link($path) || (file_exists($path) && (!is_dir($path) || !self::canonical($path)))) {
                throw new \InvalidArgumentException('purchase_invoice.move_processed_to nesmí vést přes odkaz ani soubor.');
            }
        }
        $this->destination = $path;
    }

    private static function samePath(string $a, string $b): bool
    {
        return DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($a) === mb_strtolower($b) : $a === $b;
    }

    public static function canonical(string $path): bool
    {
        $real = realpath($path);
        return $real !== false && !is_link($path) && self::samePath($path, $real);
    }

    public function excludes(string $path): bool
    {
        return self::samePath($path, $this->destination);
    }

    public function remember(string $primary, array $members): void
    {
        $this->groups[$primary] = $members;
    }

    public function moveImported(Connection $db, int $supplierId, PurchaseInvoicePdfArchiver $archive, array &$details): int
    {
        $ids = [];
        $results = [];
        foreach ($details as $index => $detail) {
            $file = $detail['file'];
            if (!isset($this->groups[$file])) continue;
            $results[$file][] = $index;
            if (!empty($detail['purchase_invoice_id'])) {
                $ids[(int) $detail['purchase_invoice_id']] = true;
            }
        }
        if (!$ids) return 0;

        $params = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->pdo()->prepare(
            "SELECT id, source_path, source_hash, pdf_path, pdf_hash FROM purchase_invoices
             WHERE supplier_id = ? AND status <> 'cancelled' AND id IN ($params)"
        );
        $stmt->execute([$supplierId, ...array_keys($ids)]);
        $invoices = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $moved = 0;
        foreach ($results as $file => $indexes) {
            $members = $this->groups[$file];
            foreach ($indexes as $index) {
                $detail = $details[$index];
                if (empty($detail['purchase_invoice_id']) || !in_array($detail['status'], ['created', 'imported', 'skipped'], true)) {
                    continue 2;
                }
                $invoice = $invoices[$detail['purchase_invoice_id']] ?? null;
                foreach ($members as $member) {
                    if (!$invoice || !$this->stored($archive, $invoice, $member)) {
                        self::warn($details[$index], 'V archivu faktury chybí ověřená kopie souboru ' . basename($member['real']) . '. Zásilka zůstala v inboxu.');
                        continue 3;
                    }
                }
            }

            try {
                $destinations = [];
                foreach ($members as $source => $member) {
                    $destinations[$source] = $this->copy($source, $member['sha']);
                }
                foreach ($destinations as $source => $dest) {
                    clearstatcache(true);
                    if (!self::canonical($source) || !self::canonical($dest)
                        || @hash_file('sha256', $source) !== $members[$source]['sha']
                        || @hash_file('sha256', $dest) !== $members[$source]['sha']
                        || !@unlink($source)) {
                        throw new \RuntimeException('Nelze bezpečně dokončit přesun ' . basename($source) . '. Zkontrolujte obsah a oprávnění složek.');
                    }
                    $moved++;
                }
            } catch (\RuntimeException $e) {
                self::warn($details[$indexes[0]], $e->getMessage());
            }
        }
        return $moved;
    }

    private static function warn(array &$detail, string $message): void
    {
        $detail['warning'] = trim(($detail['warning'] ?? '') . ' ' . $message);
    }

    private function stored(PurchaseInvoicePdfArchiver $archive, array $invoice, array $member): bool
    {
        $ext = strtolower(pathinfo($member['real'], PATHINFO_EXTENSION));
        $key = in_array($ext, ['isdoc', 'isdocx', 'xml'], true) ? 'source' : 'pdf';
        if ($invoice[$key . '_hash'] !== $member['sha']) return false;
        $path = $archive->resolveAbsolutePath((string) $invoice[$key . '_path']);
        if (!$path || self::samePath($path, $member['real'])) return false;
        $sha = @hash_file('sha256', $path);
        if ($sha === $member['sha']) return true;
        return $key === 'pdf' && $ext !== 'pdf'
            && $sha !== false && basename($path) === substr($sha, 0, 16) . '.pdf';
    }

    private function copy(string $source, string $sha): string
    {
        clearstatcache(true);
        if (!self::canonical($source) || @hash_file('sha256', $source) !== $sha) {
            throw new \RuntimeException('Soubor se během skenu změnil, přesun vynechán.');
        }
        $dest = $this->destination . substr($source, strlen($this->root));
        $dir = $this->root;
        foreach (explode(DIRECTORY_SEPARATOR, substr(dirname($dest), strlen($this->root) + 1)) as $part) {
            $dir .= DIRECTORY_SEPARATOR . $part;
            if ((!is_dir($dir) && !@mkdir($dir, 0750) && !is_dir($dir)) || !self::canonical($dir)) {
                throw new \RuntimeException('Nelze bezpečně vytvořit cílový podadresář pro přesun.');
            }
        }
        if (is_link($dest) || file_exists($dest)) {
            if (is_file($dest) && self::canonical($dest) && @hash_file('sha256', $dest) === $sha) {
                return $dest;
            }
            throw new \RuntimeException('V cíli už existuje jiný soubor ' . basename($dest) . '. Nebyl přepsán.');
        }
        $input = @fopen($source, 'rb');
        if (!$input) throw new \RuntimeException('Nelze otevřít zdroj pro přesun.');
        try {
            $output = @fopen($dest, 'xb');
            if (!$output) throw new \RuntimeException('Nelze založit cílový soubor pro přesun.');
            try {
                if (@stream_copy_to_stream($input, $output) === false || !@fflush($output)) {
                    throw new \RuntimeException('Chyba při kopírování, zkontrolujte místo v cílové složce.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
        if (@hash_file('sha256', $dest) !== $sha) {
            throw new \RuntimeException('Cílová kopie neodpovídá originálu. Zásilka zůstala v inboxu.');
        }
        return $dest;
    }
}
