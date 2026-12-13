<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Vazba dobropisu převedeného z POHODY na opravovanou fakturu.
 *
 * POHODA vazbu v exportu nenese, číslo opravované faktury ale napíše do textu dokladu:
 * „Opravný daňový doklad k daňovému dokladu č. 26FP0503", „Storno daňový doklad
 * k daňovému dokladu č. 1055", „*** Storno přijaté faktury č. 26FP0386 ***". Bez vazby
 * nejde dobropis v MyÚčtu započíst s fakturou ({@see \MyInvoice\Service\Invoice\CreditNoteOffsetService}).
 *
 * Číslo se hledá u faktur téhož partnera (přijaté i jako číslo dokladu dodavatele),
 * vystavených nejpozději v den dobropisu. Vazba se doplní jen při jediné shodě a jen
 * dobropisu bez vazby, ruční vazbu nic nepřepíše. Opakované spuštění nic nezmění.
 * Vazba nemění zaúčtování, DPH ani úhrady, proto nevadí podané období ani uzávěrka.
 */
final class PohodaCreditNoteParents
{
    private const NUMBER = '/(?:k\s+daňovému\s+dokladu|k\s+faktuře|(?:přijaté|vydané)\s+faktury)\s+(?:č\.|číslo)\s*([\p{L}\d][\p{L}\d\/\-]*)/iu';

    public function __construct(private readonly Connection $db) {}

    /** Číslo opravované faktury z textu dobropisu, nebo null. */
    public static function numberFromText(?string $text): ?string
    {
        if ($text === null || preg_match(self::NUMBER, $text, $m) !== 1 || preg_match('/\d/', $m[1]) !== 1) {
            return null;
        }
        return rtrim($m[1], '/-');
    }

    /**
     * @return list<array{supplier_id:int,doc_type:string,id:int,number:string,parent_number:string,
     *                    status:'linked'|'would_link'|'not_found'|'ambiguous',parent_id:?int}>
     */
    public function run(?int $supplierId, bool $apply): array
    {
        $rows = [];
        foreach (self::TYPES as $type => $t) {
            foreach ($this->creditNotes($t, $supplierId) as $note) {
                $number = self::numberFromText($note['text']);
                if ($number === null) {
                    continue;
                }
                $parents = $this->parents($t, $note, $number);
                $parentId = count($parents) === 1 ? $parents[0] : null;
                $status = match (true) {
                    $parents === [] => 'not_found',
                    $parentId === null => 'ambiguous',
                    $apply => 'linked',
                    default => 'would_link',
                };
                if ($status === 'linked') {
                    $this->db->pdo()->prepare(
                        "UPDATE {$t['table']} SET {$t['parent']} = ? WHERE id = ? AND supplier_id = ? AND {$t['parent']} IS NULL"
                    )->execute([$parentId, $note['id'], $note['supplier_id']]);
                }
                $rows[] = [
                    'supplier_id' => (int) $note['supplier_id'], 'doc_type' => $type, 'id' => (int) $note['id'],
                    'number' => (string) $note['number'], 'parent_number' => $number, 'status' => $status, 'parent_id' => $parentId,
                ];
            }
        }
        return $rows;
    }

    private const TYPES = [
        'purchase_invoice' => [
            'table' => 'purchase_invoices', 'parent' => 'parent_purchase_invoice_id', 'kind' => 'document_kind',
            'partner' => 'vendor_id', 'invoice_kinds' => "'invoice', 'receipt'",
            'numbers' => ['varsymbol', 'vendor_invoice_number', 'payment_variable_symbol'],
        ],
        'invoice' => [
            'table' => 'invoices', 'parent' => 'parent_invoice_id', 'kind' => 'invoice_type',
            'partner' => 'client_id', 'invoice_kinds' => "'invoice'",
            'numbers' => ['varsymbol', 'payment_variable_symbol'],
        ],
    ];

    /**
     * @param array<string,mixed> $t
     * @return list<array<string,mixed>>
     */
    private function creditNotes(array $t, ?int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, supplier_id, {$t['partner']} AS partner_id, issue_date, varsymbol AS number, note_above_items AS text
               FROM {$t['table']}
              WHERE {$t['kind']} = 'credit_note' AND {$t['parent']} IS NULL AND {$t['partner']} IS NOT NULL
                AND note_below_items LIKE 'Převzato z Pohody%' AND note_above_items IS NOT NULL"
            . ($supplierId !== null ? ' AND supplier_id = ?' : '') . ' ORDER BY supplier_id, id'
        );
        $stmt->execute($supplierId !== null ? [$supplierId] : []);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $t
     * @param array<string,mixed> $note
     * @return list<int>
     */
    private function parents(array $t, array $note, string $number): array
    {
        $match = implode(' OR ', array_map(static fn (string $c): string => "{$c} = ?", $t['numbers']));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM {$t['table']}
              WHERE supplier_id = ? AND {$t['partner']} = ? AND {$t['kind']} IN ({$t['invoice_kinds']})
                AND issue_date <= ? AND ({$match})"
        );
        $stmt->execute([$note['supplier_id'], $note['partner_id'], $note['issue_date'], ...array_fill(0, count($t['numbers']), $number)]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
