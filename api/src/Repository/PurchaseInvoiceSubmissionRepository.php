<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Staging fronta dokladů před vznikem přijaté faktury.
 *
 * Tenant filtr je součástí každého čtení i zápisu. Řádek ve frontě je auditní
 * obálka nad neměnným DMS originálem; účetní entity vznikají až metodou complete().
 */
final class PurchaseInvoiceSubmissionRepository
{
    /**
     * Po této době se rozdělané vytěžení považuje za přerušené. Nejdelší řádný běh
     * jsou dvě AI volání po 180 s (slabý výsledek opakuje silnější model) a dotazy
     * do ARES/VIES, tedy zhruba 7 minut. Přerušený požadavek (ukončený proces,
     * výpadek spojení) jinak nechá podání ve stavu `processing`, kde ho fronta
     * neukáže mezi čekajícími a nedá se znovu vytěžit ani smazat.
     */
    public const STALE_PROCESSING_MINUTES = 10;

    private const STALE_PROCESSING_SQL =
        "(s.status = 'processing' AND s.processing_started_at < NOW() - INTERVAL "
        . self::STALE_PROCESSING_MINUTES . ' MINUTE)';

    private const SELECT = <<<'SQL'
        SELECT s.*,
               d.original_name, d.mime_type, d.doc_type, d.size_bytes,
               d.filename AS document_filename, d.thumb_status,
               submitter.name AS submitted_by_name,
               processor.name AS processed_by_name,
               pi.vendor_invoice_number, pi.varsymbol AS purchase_invoice_varsymbol,
               vendor.company_name AS vendor_name,
               conflict.status AS conflict_invoice_status,
               conflict.vendor_invoice_number AS conflict_invoice_number,
               (SELECT COUNT(*) FROM purchase_invoice_submissions part
                 WHERE part.supplier_id = s.supplier_id AND part.intake_parent_id = s.id) AS intake_attachment_count,
               (SELECT COUNT(*)
                  FROM document_requests dr
                 WHERE dr.submission_id = s.id AND dr.supplier_id = s.supplier_id) AS request_count,
               (SELECT COUNT(*) FROM document_links dl
                  JOIN documents linked ON linked.id = dl.document_id AND linked.supplier_id = dl.supplier_id
                 WHERE dl.supplier_id = s.supplier_id
                   AND (linked.id = s.document_id OR linked.parent_document_id = s.document_id)) AS document_link_count,
               (SELECT COUNT(*) FROM document_requests resolved
                 WHERE resolved.submission_id = s.id AND resolved.supplier_id = s.supplier_id
                   AND resolved.status = 'resolved') AS resolved_request_count,
               (SELECT replacement.id
                  FROM purchase_invoice_submissions replacement
                 WHERE replacement.supersedes_submission_id = s.id
                   AND replacement.supplier_id = s.supplier_id
                 ORDER BY replacement.id DESC
                 LIMIT 1) AS replacement_submission_id
          FROM purchase_invoice_submissions s
          JOIN documents d ON d.id = s.document_id AND d.supplier_id = s.supplier_id
        LEFT JOIN users submitter ON submitter.id = s.submitted_by
        LEFT JOIN users processor ON processor.id = s.processed_by
        LEFT JOIN purchase_invoices pi
               ON pi.id = s.purchase_invoice_id AND pi.supplier_id = s.supplier_id
        LEFT JOIN clients vendor ON vendor.id = pi.vendor_id AND vendor.supplier_id = s.supplier_id
        LEFT JOIN purchase_invoices conflict
               ON conflict.id = s.conflict_purchase_invoice_id AND conflict.supplier_id = s.supplier_id
        SQL;

    public function __construct(private readonly Connection $db) {}

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function paginate(int $supplierId, ?string $status, int $limit, int $offset, ?string $via = null): array
    {
        $where = ' WHERE s.supplier_id = ? AND s.intake_parent_id IS NULL';
        $params = [$supplierId];
        if ($status === 'submitted') {
            // Přerušené vytěžení čeká na zpracování stejně jako nové podání.
            $where .= " AND (s.status = 'submitted' OR " . self::STALE_PROCESSING_SQL . ')';
        } elseif ($status !== null && $status !== '') {
            $where .= ' AND s.status = ?';
            $params[] = $status;
        }
        if ($via !== null && $via !== '') {
            $where .= ' AND s.submitted_via = ?';
            $params[] = $via;
        }

        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $stmt = $this->db->pdo()->prepare(
            $this->select() . $where
            . " ORDER BY FIELD(s.status, 'submitted','processing','needs_information','processed','rejected'),"
            . ' s.created_at DESC, s.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($params);

        $count = $this->db->pdo()->prepare('SELECT COUNT(*) FROM purchase_invoice_submissions s' . $where);
        $count->execute($params);
        return [
            'items' => array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []),
            'total' => (int) $count->fetchColumn(),
        ];
    }

    /**
     * Doklady převzaté z e-mailu: kolik jich přišlo od `$since` a kolik čeká na
     * zpracování. Výčet stavů drží dotaz na indexu fronty (firma, stav, převzetí).
     *
     * @return array{received:int,waiting:int}
     */
    public function emailIntakeStats(int $supplierId, string $since): array
    {
        $received = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM purchase_invoice_submissions s
              WHERE s.supplier_id = ?
                AND s.status IN ('submitted','processing','needs_information','processed','rejected')
                AND s.created_at >= ?
                AND s.submitted_via = 'email' AND s.split_parent_id IS NULL"
        );
        $received->execute([$supplierId, $since]);

        $waiting = $this->db->pdo()->prepare(
            "SELECT COUNT(DISTINCT COALESCE(s.split_parent_id,s.id)) FROM purchase_invoice_submissions s
              WHERE s.supplier_id = ?
                AND (s.status = 'submitted' OR " . self::STALE_PROCESSING_SQL . ")
                AND s.submitted_via = 'email' AND s.intake_parent_id IS NULL"
        );
        $waiting->execute([$supplierId]);

        return [
            'received' => (int) $received->fetchColumn(),
            'waiting' => (int) $waiting->fetchColumn(),
        ];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare($this->select() . ' WHERE s.id = ? AND s.supplier_id = ?');
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @return array<string,mixed>|null */
    public function findByHash(int $supplierId, string $sha256): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            $this->select() . ' WHERE s.supplier_id = ? AND s.document_sha256 = ? LIMIT 1'
        );
        $stmt->execute([$supplierId, $sha256]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @param array{document_id:int,document_sha256:string,submitted_by:?int,submitted_via:string,
     *   note:?string,document_kind_hint:?string,bank_transaction_id:?int,supersedes_submission_id:?int} $data
     */
    public function create(int $supplierId, array $data): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_submissions
                (supplier_id, document_id, document_sha256, submitted_by, submitted_via,
                 note, document_kind_hint, bank_transaction_id, supersedes_submission_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId,
            $data['document_id'],
            $data['document_sha256'],
            $data['submitted_by'] ?? null,
            $data['submitted_via'],
            $data['note'] ?? null,
            $data['document_kind_hint'] ?? null,
            $data['bank_transaction_id'] ?? null,
            $data['supersedes_submission_id'] ?? null,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function isSplitOriginal(int $supplierId, string $hash): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM purchase_invoice_submissions WHERE supplier_id = ? AND document_sha256 = ?
            AND extraction_source IN ('pdf_split', 'pdf_split_manual') AND status = 'processed'");
        $stmt->execute([$supplierId, $hash]);
        return $stmt->fetchColumn() !== false;
    }

    public function splitChildren(int $supplierId, int $parentId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, split_page_range, status, purchase_invoice_id, extraction_error
            FROM purchase_invoice_submissions WHERE supplier_id = ? AND split_parent_id = ? ORDER BY id');
        $stmt->execute([$supplierId, $parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function identifySplitChild(int $supplierId, int $id, array $parent, string $range): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE purchase_invoice_submissions SET split_parent_id = ?, split_page_range = ?, created_at = ?
            WHERE supplier_id = ? AND id = ? AND split_parent_id IS NULL')
            ->execute([$parent['id'], $range, $parent['created_at'], $supplierId, $id]);
        $pdo->prepare('INSERT INTO purchase_invoice_submission_dimensions (supplier_id,submission_id,dimension_type_id,dimension_value_id)
            SELECT supplier_id, ?, dimension_type_id, dimension_value_id FROM purchase_invoice_submission_dimensions
            WHERE supplier_id = ? AND submission_id = ?')->execute([$id, $supplierId, $parent['id']]);
    }

    public function finishSplitParent(int $supplierId, int $id, int $userId, ?string $manualPlan = null): bool
    {
        $stmt = $this->db->pdo()->prepare("UPDATE purchase_invoice_submissions SET status = 'processed', processed_at = NOW(),
            processed_by = ?, processing_started_at = NULL, extraction_status = 'succeeded', extraction_source = ?, split_page_plan = ?,
            status_reason = NULL, extraction_error = NULL WHERE supplier_id = ? AND id = ? AND status = 'submitted'
              AND split_parent_id IS NULL AND purchase_invoice_id IS NULL");
        $stmt->execute([$userId, $manualPlan === null ? 'pdf_split' : 'pdf_split_manual', $manualPlan, $supplierId, $id]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Atomicky převezme čekající podání. Přerušené `processing` lze po
     * {@see self::STALE_PROCESSING_MINUTES} minutách převzít znovu, aby pád
     * požadavku nezanechal podání trvale zaseknuté.
     */
    public function claimForExtraction(int $id, int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = 'processing', extraction_status = 'running', extraction_error = NULL,
                    processing_started_at = NOW(), status_reason = NULL
              WHERE id = ? AND supplier_id = ? AND intake_parent_id IS NULL
                AND (status = 'submitted'
                     OR (status = 'processing' AND processing_started_at < NOW() - INTERVAL "
                . self::STALE_PROCESSING_MINUTES . ' MINUTE))'
        );
        $stmt->execute([$id, $supplierId]);
        return $stmt->rowCount() === 1;
    }

    /** Ruční přepis se přebírá až ve stejné transakci, ve které vzniká draft. */
    public function claimForManual(int $id, int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = 'processing', processing_started_at = NOW(), status_reason = NULL
              WHERE id = ? AND supplier_id = ? AND status = 'submitted' AND intake_parent_id IS NULL"
        );
        $stmt->execute([$id, $supplierId]);
        return $stmt->rowCount() === 1;
    }

    /** @param int|null $conflictInvoiceId evidovaná faktura se stejným číslem a datem, ale jinými částkami */
    public function extractionFailed(int $id, int $supplierId, string $source, string $error, ?int $conflictInvoiceId = null): void
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = 'submitted', extraction_status = 'failed', extraction_source = ?,
                    extraction_error = ?, processing_started_at = NULL, conflict_purchase_invoice_id = ?
              WHERE id = ? AND supplier_id = ? AND status = 'processing'"
        );
        $stmt->execute([$source, mb_substr($error, 0, 8000), $conflictInvoiceId, $id, $supplierId]);
    }

    /** Odběratel, kterého na dokladu našel ISDOC nebo AI; podle něj fronta nabízí přesun. */
    public function recordDetectedBuyer(int $id, int $supplierId, ?string $ic, ?string $dic): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_submissions
                SET detected_buyer_ic = ?, detected_buyer_dic = ?
              WHERE id = ? AND supplier_id = ?'
        )->execute([
            $ic !== null && $ic !== '' ? mb_substr($ic, 0, 20) : null,
            $dic !== null && $dic !== '' ? mb_substr($dic, 0, 20) : null,
            $id,
            $supplierId,
        ]);
    }

    public function complete(
        int $id,
        int $supplierId,
        int $purchaseInvoiceId,
        int $processedBy,
        string $source,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = 'processed', status_reason = NULL,
                    extraction_status = 'succeeded', extraction_source = ?, extraction_error = NULL,
                    purchase_invoice_id = ?, processed_by = ?, processed_at = NOW(),
                    processing_started_at = NULL
              WHERE id = ? AND supplier_id = ? AND status = 'processing'"
        );
        $stmt->execute([$source, $purchaseInvoiceId, $processedBy, $id, $supplierId]);
        return $stmt->rowCount() === 1;
    }

    public function needsInformation(int $id, int $supplierId, string $reason): bool
    {
        return $this->setReviewStatus($id, $supplierId, 'needs_information', $reason);
    }

    public function reject(int $id, int $supplierId, string $reason): bool
    {
        return $this->setReviewStatus($id, $supplierId, 'rejected', $reason);
    }

    /** @param list<int> $purchaseInvoiceIds @return array<int,bool> */
    public function accountantManagedMap(int $supplierId, array $purchaseInvoiceIds, bool $currentRead = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $purchaseInvoiceIds))));
        if ($ids === []) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $index = $currentRead ? ' FORCE INDEX (idx_pi_submission_invoice)' : '';
        $stmt = $this->db->pdo()->prepare(
            "SELECT purchase_invoice_id FROM purchase_invoice_submissions{$index}
              WHERE supplier_id = ? AND status = 'processed' AND purchase_invoice_id IN ($in)" . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, ...$ids]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $map[(int) $id] = true;
        return $map;
    }

    public function isAccountantManaged(int $supplierId, int $purchaseInvoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM purchase_invoice_submissions
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND status = 'processed' LIMIT 1"
        );
        $stmt->execute([$supplierId, $purchaseInvoiceId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Smazání výsledného konceptu vrátí podání do fronty místo osiřelého stavu
     * `processed` bez faktury. Vrací ID podání pro audit po commitu.
     *
     * @return list<int>
     */
    public function reopenForDeletedInvoice(int $supplierId, int $purchaseInvoiceId): array
    {
        $find = $this->db->pdo()->prepare(
            "SELECT id FROM purchase_invoice_submissions
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND status = 'processed'
              FOR UPDATE"
        );
        $find->execute([$supplierId, $purchaseInvoiceId]);
        $ids = array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($ids === []) return [];

        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = 'submitted', status_reason = NULL, purchase_invoice_id = NULL,
                    processed_at = NULL, processed_by = NULL, processing_started_at = NULL
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND status = 'processed'"
        );
        $stmt->execute([$supplierId, $purchaseInvoiceId]);
        return $ids;
    }

    public function findForUpdate(int $id, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare($this->select() . ' WHERE s.id = ? AND s.supplier_id = ? FOR UPDATE');
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Vyřadí podání z fronty. Zpracované podání se nemaže — na jeho originálu
     * stojí vazba k existující faktuře; nejdřív musí zmizet ta faktura, což
     * podání vrátí do fronty. Rozdělané `processing` taky ne, doběhlo by do
     * prázdna; přerušené (viz {@see self::STALE_PROCESSING_MINUTES}) už ano.
     * Vrací smazaný řádek pro navazující úklid a auditní zápis.
     *
     * @return array<string,mixed>|null
     */
    public function deleteFromQueue(int $id, int $supplierId, ?int $ownerId = null, bool $clientScope = false): ?array
    {
        $row = $this->find($id, $supplierId);
        if ($row === null || (!in_array((string) $row['status'], ['submitted', 'needs_information', 'rejected'], true)
            && !$row['processing_stale'])) {
            return null;
        }
        $staleProcessing = str_replace('s.', 'purchase_invoice_submissions.', self::STALE_PROCESSING_SQL);
        $sql = "DELETE FROM purchase_invoice_submissions
                  WHERE id = ? AND supplier_id = ? AND purchase_invoice_id IS NULL AND split_parent_id IS NULL AND intake_parent_id IS NULL
                    AND (status IN ('submitted','needs_information','rejected') OR {$staleProcessing})
                    AND NOT EXISTS (
                        SELECT 1 FROM purchase_invoice_submissions child
                        WHERE child.supplier_id = purchase_invoice_submissions.supplier_id
                          AND child.split_parent_id = purchase_invoice_submissions.id
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM purchase_invoice_submissions part
                        WHERE part.supplier_id = purchase_invoice_submissions.supplier_id
                          AND part.intake_parent_id = purchase_invoice_submissions.id
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM document_links dl
                        JOIN documents linked ON linked.id = dl.document_id AND linked.supplier_id = dl.supplier_id
                         WHERE dl.supplier_id = purchase_invoice_submissions.supplier_id
                           AND (linked.id = purchase_invoice_submissions.document_id OR linked.parent_document_id = purchase_invoice_submissions.document_id)
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM document_requests resolved
                         WHERE resolved.supplier_id = purchase_invoice_submissions.supplier_id
                           AND resolved.submission_id = purchase_invoice_submissions.id AND resolved.status = 'resolved'
                    )";
        $params = [$id, $supplierId];
        if ($ownerId !== null) {
            $sql .= ' AND submitted_by = ?';
            $params[] = $ownerId;
        }
        if ($clientScope) {
            $sql .= " AND (status IN ('rejected','needs_information')
                          OR (status = 'submitted' AND processing_started_at IS NULL AND extraction_status <> 'running'))";
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() === 1 ? $row : null;
    }

    private function setReviewStatus(int $id, int $supplierId, string $status, string $reason): bool
    {
        $allowedStatuses = $status === 'rejected' ? "('submitted','needs_information')" : "('submitted')";
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = ?, status_reason = ?, processing_started_at = NULL,
                    extraction_status = IF(extraction_status = 'running', 'failed', extraction_status)
              WHERE id = ? AND supplier_id = ? AND intake_parent_id IS NULL AND status IN $allowedStatuses AND purchase_invoice_id IS NULL"
        );
        $stmt->execute([$status, mb_substr(trim($reason), 0, 8000), $id, $supplierId]);
        return $stmt->rowCount() === 1;
    }

    private function select(): string
    {
        return str_replace('SELECT s.*,', 'SELECT s.*, ' . self::STALE_PROCESSING_SQL . ' AS processing_stale,', self::SELECT);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function hydrate(array $row): array
    {
        $row['processing_stale'] = !empty($row['processing_stale']);
        foreach (['id','supplier_id','document_id','bank_transaction_id','supersedes_submission_id',
            'split_parent_id','intake_parent_id','intake_attachment_count','submitted_by','purchase_invoice_id','processed_by','size_bytes','request_count',
            'replacement_submission_id'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) $row[$key] = (int) $row[$key];
        }
        return $row;
    }
}
