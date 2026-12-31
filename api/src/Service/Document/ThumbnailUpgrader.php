<?php

declare(strict_types=1);

namespace MyInvoice\Service\Document;

use MyInvoice\Repository\DocumentRepository;
use Psr\Log\LoggerInterface;

/**
 * Jednorázová oprava uloženého náhledu při zobrazení. Náhled vzniká jen při nahrání, takže
 * průhledné obrázky nahrané dřív by zůstaly na černém podkladu natrvalo. Starý náhled se pozná
 * podle názvu, viz {@see ThumbnailGenerator::fileName()}.
 */
final class ThumbnailUpgrader
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentStorage $storage,
        private readonly ThumbnailGenerator $thumbnails,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Název náhledu, který se má poslat. Volej až po kontrole, že uživatel dokument smí vidět.
     * Nevyhodí výjimku: když se oprava nepovede, vrátí dosavadní název.
     *
     * @param array<string, mixed> $doc řádek documents s vygenerovaným náhledem
     */
    public function currentName(int $supplierId, array $doc): string
    {
        $old = basename((string) $doc['thumb_path']);
        $sha256 = (string) $doc['sha256'];
        if ($doc['doc_type'] !== 'image' || $old !== ThumbnailGenerator::fileNames($sha256)[0]) {
            return $old;
        }

        $dir = DocumentStorage::thumbsDir($supplierId);
        try {
            $source = $this->storage->pathFor($supplierId, $sha256, (string) $doc['filename']);
            $new = ThumbnailGenerator::fileName($source, 'image', $sha256);
            if ($new === $old) {
                return $old; // JPEG, nečitelný obsah nebo chybějící originál
            }
            // Chybějící náhled se tu nevytváří, jen se opravuje existující.
            $repair = !is_file($dir . '/' . $new) && is_file($dir . '/' . $old);
            if ($repair) {
                $this->thumbnails->generate($source, 'image', $sha256, $supplierId);
            }
            // Rozhoduje soubor, ne výsledek: nový mohl mezitím uložit souběžný požadavek a starý smazat.
            if (!is_file($dir . '/' . $new)) {
                if ($repair) {
                    $this->warn($supplierId, $doc, 'náhled se nepodařilo vytvořit znovu');
                }
                return $old;
            }
        } catch (\Throwable $e) {
            $this->warn($supplierId, $doc, $e->getMessage());
            return $old;
        }

        try {
            $this->documents->replaceThumb($supplierId, $sha256, $old, $new);
            if (!$this->documents->hasContent($supplierId, $sha256)) {
                // Dokument mezitím někdo smazal, nový náhled po něm nesmí zůstat.
                @unlink($dir . '/' . $new);
                return $old;
            }
            if (!$this->documents->isThumbUsedByOtherContent($supplierId, $sha256, $old)) {
                @unlink($dir . '/' . $old);
            }
        } catch (\Throwable $e) {
            // Nový náhled je hotový, název zapíše příští zobrazení.
            $this->warn($supplierId, $doc, $e->getMessage());
        }
        return $new;
    }

    /** @param array<string, mixed> $doc */
    private function warn(int $supplierId, array $doc, string $error): void
    {
        $this->logger->warning('Document thumbnail upgrade failed', [
            'document_id' => $doc['id'] ?? null,
            'supplier_id' => $supplierId,
            'error'       => $error,
        ]);
    }
}
