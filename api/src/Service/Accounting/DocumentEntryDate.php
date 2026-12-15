<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Report\VatLedgerService;

/**
 * Datum zápisu dokladu, se kterým účtuje „Zaúčtovat" bez vlastního data, návrh
 * zaúčtování i automatické zaúčtování. JEDINÉ místo, kde se rozhoduje: dřív si ho
 * náhled a automatické zaúčtování skládaly každý zvlášť.
 *
 * Vydaná faktura: DUZP, jinak datum vystavení. Přijatý doklad podle firemní volby
 * `supplier.purchase_entry_date_basis` (migrace 2459):
 *  - `tax_date` (výchozí) … DUZP, jinak datum vystavení, jako dosud,
 *  - `received` … datum přijetí dokladu (`received_at`).
 *
 * Období DPH se tím NEMĚNÍ: odpočet a samovyměření zařazuje dál
 * {@see VatLedgerService::purchaseClaimDateExpr()} (zahraniční RC podle DUZP).
 * Když datum přijetí padne do jiného měsíce než období DPH, náhled na to jen upozorní
 * ({@see vatMonthMismatch()}).
 */
final class DocumentEntryDate
{
    public const BASIS_TAX_DATE = 'tax_date';
    public const BASIS_RECEIVED = 'received';
    public const BASES = [self::BASIS_TAX_DATE, self::BASIS_RECEIVED];

    public function __construct(private readonly Connection $db) {}

    /**
     * @param 'invoice'|'purchase_invoice' $sourceType
     * @return string|null NULL = doklad ve firmě neexistuje
     */
    public function forDocument(int $supplierId, string $sourceType, int $docId): ?string
    {
        if ($sourceType === 'invoice') {
            $stmt = $this->db->pdo()->prepare(
                'SELECT COALESCE(tax_date, issue_date) AS d FROM invoices WHERE id = ? AND supplier_id = ?'
            );
        } else {
            $stmt = $this->db->pdo()->prepare(
                "SELECT CASE WHEN s.purchase_entry_date_basis = 'received' AND pi.received_at IS NOT NULL
                             THEN pi.received_at
                             ELSE COALESCE(pi.tax_date, pi.issue_date) END AS d
                   FROM purchase_invoices pi
                   JOIN supplier s ON s.id = pi.supplier_id
                  WHERE pi.id = ? AND pi.supplier_id = ?"
            );
        }
        $stmt->execute([$docId, $supplierId]);
        $d = $stmt->fetchColumn();

        return $d === false || $d === null ? null : substr((string) $d, 0, 10);
    }

    public function basis(int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT purchase_entry_date_basis FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $value = $stmt->fetchColumn();

        return in_array($value, self::BASES, true) ? (string) $value : self::BASIS_TAX_DATE;
    }

    /**
     * Upozornění do náhledu jen pro firmu, která zapisuje ke dni přijetí: u výchozího DUZP
     * se měsíc zápisu s obdobím DPH rozchází jen výjimečně a varování by bylo šumem.
     *
     * @return array{entry_date:string, vat_date:string}|null
     */
    public function previewVatMismatch(int $supplierId, int $purchaseId, string $entryDate): ?array
    {
        return $this->basis($supplierId) === self::BASIS_RECEIVED
            ? $this->vatMonthMismatch($supplierId, $purchaseId, $entryDate)
            : null;
    }

    /**
     * Upozornění pro náhled přijatého dokladu s DPH: zápis v jiném měsíci, než do kterého
     * doklad patří v evidenci DPH. Jen informace, zařazení DPH se nemění.
     *
     * @return array{entry_date:string, vat_date:string}|null
     */
    public function vatMonthMismatch(int $supplierId, int $purchaseId, string $entryDate): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . VatLedgerService::purchaseClaimDateExpr() . ' AS claim_date,
                    pi.total_vat, pi.reverse_charge, s.is_vat_payer
               FROM purchase_invoices pi
               JOIN supplier s ON s.id = pi.supplier_id
          LEFT JOIN clients c ON c.id = pi.vendor_id
          LEFT JOIN countries co ON co.id = c.country_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $stmt->execute([$purchaseId, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || $row['claim_date'] === null) {
            return null;
        }
        $claimsVat = (int) $row['is_vat_payer'] === 1 && abs((float) $row['total_vat']) >= 0.005;
        if ((int) $row['reverse_charge'] !== 1 && !$claimsVat) {
            return null;
        }
        $vatDate = substr((string) $row['claim_date'], 0, 10);

        return substr($vatDate, 0, 7) === substr($entryDate, 0, 7)
            ? null
            : ['entry_date' => $entryDate, 'vat_date' => $vatDate];
    }
}
