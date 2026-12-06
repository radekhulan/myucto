<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eet;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Údaje evidence tržeb pro doklad, který dostává zákazník: účtenka /r/{token},
 * PDF faktury a PDF příjmového pokladního dokladu. Jedno místo pro dotaz i pro
 * výběr polí, aby všechny tři výstupy ukazovaly totéž.
 *
 * Tržby (prodej i opravy) se hledají přes alokace platebních událostí na doklad;
 * index alokací (supplier_id, invoice_id), resp. (cash_document_id, payment_event_id),
 * žádný průchod celou evidencí.
 */
final class EetReceiptRecords
{
    private const FROM = "FROM payment_event_allocations a
               JOIN eet_records r ON r.payment_event_id = a.payment_event_id AND r.supplier_id = a.supplier_id
              WHERE a.supplier_id = ? AND a.%s = ? AND r.kind IN ('sale', 'correction')";

    public function __construct(private readonly Connection $db) {}

    /** @return list<array<string,mixed>> */
    public function forInvoice(int $supplierId, int $invoiceId): array
    {
        return $this->records('invoice_id', $supplierId, $invoiceId);
    }

    /** @return list<array<string,mixed>> */
    public function forCashDocument(int $supplierId, int $cashDocumentId): array
    {
        return $this->records('cash_document_id', $supplierId, $cashDocumentId);
    }

    /**
     * Poslední změna tržeb faktury (unix čas, 0 bez tržeb). Uložené PDF faktury je s ní
     * starší, když mezitím dorazil POK nebo přibyla oprava.
     */
    public function lastChangeForInvoice(int $supplierId, int $invoiceId): float
    {
        $stmt = $this->db->pdo()->prepare('SELECT UNIX_TIMESTAMP(MAX(r.updated_at)) ' . sprintf(self::FROM, 'invoice_id'));
        $stmt->execute([$supplierId, $invoiceId]);
        return (float) $stmt->fetchColumn();
    }

    /**
     * Whitelist polí: žádné ID záznamů, stavové kódy ani chyby odeslání.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function present(array $r): array
    {
        return [
            'kind' => (string) $r['kind'],
            'eic' => (string) $r['eic'],
            'premises' => $r['unit_number'] !== null ? (int) $r['unit_number'] : null,
            'cash_register' => $r['device_code'],
            'sequence_number' => $r['sequence_number'],
            'sale_at' => (new \DateTimeImmutable((string) $r['sale_at'] . (string) $r['sale_at_offset']))->format(DATE_ATOM),
            'total_amount' => (string) $r['total_amount'],
            // POK na účtence povinný není; ukáže se, jakmile ho FS potvrdí.
            'pok' => $r['pok'] ?? null,
            // Tržbu evidovanou jiným systémem (e-shop) potvrdila FS jemu, MyÚčto na nic nečeká.
            'confirmed' => in_array((string) $r['status'], ['confirmed', 'confirmed_warning', 'external'], true),
            'playground' => (string) $r['environment'] === 'playground',
        ];
    }

    /** @return list<array<string,mixed>> */
    private function records(string $column, int $supplierId, int $documentId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT r.id, r.kind, r.environment, r.eic, r.unit_number, r.device_code, r.sequence_number,
                    r.sale_at, r.sale_at_offset, r.total_amount, r.pok, r.status '
            . sprintf(self::FROM, $column) . ' ORDER BY r.id'
        );
        $stmt->execute([$supplierId, $documentId]);
        return array_map(self::present(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }
}
