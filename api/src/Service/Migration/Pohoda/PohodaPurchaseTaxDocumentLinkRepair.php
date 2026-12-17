<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PohodaImportRepository;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceLink;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use PDO;

/**
 * Vazba přijatých DDKP převedených z POHODY na zálohu pro firmy převedené dřív, než převod
 * uměl navázat DDKP se zastaralým textem ({@see DocumentLinker::linkPurchaseTaxDocumentsByKeys()}).
 * Pravidlo je totéž ({@see PurchaseTaxDocumentAdvanceMatcher}), úhrady záloh se berou
 * z databáze (banka, pokladna, zápočet).
 *
 * Vazby se zapisují v jedné transakci; nanečisto se transakce odvolá, takže dopady po vazbě
 * počítají tytéž služby jako aplikace i bez zápisu. Vazba nemění zápis DDKP, zápisy konečných
 * faktur ani evidenci DPH a KH, podané i uzavřené období je proto jen poznámka (stejně jako
 * vazba z detailu DDKP). Mění vyúčtování zálohy konečnými fakturami, které se zaúčtují až
 * po vazbě: konečnou fakturu zálohy bez odpočtového řádku z DDKP
 * ({@see PurchaseTaxDocumentAdvanceLink::impacts()}) vypíše k ruční kontrole.
 * Každá zapsaná vazba má auditní záznam.
 */
final class PohodaPurchaseTaxDocumentLinkRepair
{
    public const SOURCE = 'repair-pohoda-purchase-ddkp-links';

    public function __construct(
        private readonly Connection $db,
        private readonly DocumentLockService $locks,
        private readonly FiledVatPeriodLookup $filed,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Firmy s ostrým převodem z POHODY.
     *
     * @return list<int>
     */
    public function convertedSuppliers(): array
    {
        $rows = $this->db->pdo()->query("SELECT DISTINCT supplier_id FROM pohoda_imports WHERE mode = 'import' ORDER BY supplier_id")->fetchAll(PDO::FETCH_COLUMN);
        return array_map('intval', $rows);
    }

    /**
     * @return array{
     *   supplier_id:int, committed:bool, candidates:int,
     *   links: list<array<string,mixed>>, skipped: list<array<string,mixed>>,
     *   ambiguous: list<array<string,mixed>>, negative: list<array<string,mixed>>, unmatched: list<array<string,mixed>>
     * }
     */
    public function run(int $supplierId, bool $commit, ?int $userId = null): array
    {
        $pdo = $this->db->pdo();
        $links = new PurchaseTaxDocumentAdvanceLink($this->db);
        $stmt = $pdo->prepare(
            "SELECT m.target_id
               FROM pohoda_import_map m
               JOIN purchase_invoices pi ON pi.id = m.target_id AND pi.supplier_id = m.supplier_id
              WHERE m.supplier_id = ? AND m.kind = ? AND pi.document_kind = 'tax_document'
                AND pi.parent_purchase_invoice_id IS NULL AND pi.status NOT IN ('draft', 'cancelled')"
        );
        $stmt->execute([$supplierId, PohodaImportRepository::KIND_PURCHASE_INVOICE]);
        $docs = $links->taxDocuments($supplierId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $report = ['supplier_id' => $supplierId, 'committed' => false, 'candidates' => count($docs),
            'links' => [], 'skipped' => [], 'ambiguous' => [], 'negative' => [], 'unmatched' => []];
        if ($docs === []) {
            return $report;
        }
        $advances = $links->advances($supplierId, array_column($docs, 'vendor_id'));
        $match = (new PurchaseTaxDocumentAdvanceMatcher())->match($docs, $advances);
        $docById = array_column($docs, null, 'id');
        $advanceById = array_column($advances, null, 'id');
        $vendors = $this->vendorNames($supplierId, array_column($docs, 'vendor_id'));
        $row = static fn (array $d): array => [
            'tax_document_id' => $d['id'], 'number' => $d['number'], 'vendor_invoice_number' => $d['vendor_invoice_number'],
            'vendor' => $vendors[$d['vendor_id']] ?? (string) $d['vendor_id'], 'tax_date' => $d['tax_date'], 'total' => $d['total'],
            'text_advance' => $d['text_advance'],
        ];
        $label = static fn (int $id): string => (string) ($advanceById[$id]['number'] ?? $advanceById[$id]['vendor_invoice_number'] ?? ('#' . $id));
        foreach ($match['ambiguous'] as $a) {
            $report['ambiguous'][] = $row($docById[$a['tax_document_id']]) + ['reason' => $a['reason'],
                'advances' => array_map($label, $a['advance_ids'])];
        }
        foreach ($match['negative'] as $n) {
            $report['negative'][] = $row($docById[$n['tax_document_id']]) + ['hints' => array_map($label, $n['hint_advance_ids'])];
        }
        foreach ($match['unmatched'] as $id) {
            $report['unmatched'][] = $row($docById[$id]);
        }

        $this->locks->reset();
        // Uvnitř cizí transakce (test, volající služba) jen savepoint: nanečisto odvolá jen vazby nástroje.
        $nested = $pdo->inTransaction();
        $nested ? $pdo->exec('SAVEPOINT pohoda_ddkp_links') : $pdo->beginTransaction();
        try {
            $linked = [];
            foreach ($match['links'] as $l) {
                $d = $docById[$l['tax_document_id']];
                $a = $advanceById[$l['advance_id']];
                $entry = $row($d) + [
                    'advance_id' => $a['id'], 'advance' => $label($a['id']), 'advance_vendor_invoice_number' => $a['vendor_invoice_number'],
                    'advance_total' => $a['total'], 'key' => $l['key'], 'notes' => [],
                ];
                $date = DocumentLockService::purchaseRefDate(['tax_date' => $d['tax_date'], 'issue_date' => $d['issue_date']]) ?? $d['issue_date'];
                $filed = $this->filed->describe($supplierId, $date, false);
                if ($filed !== null) {
                    $entry['notes'][] = 'podané ' . $filed . ' (vazba DPH ani KH nemění)';
                }
                $lock = $this->locks->forDate($supplierId, $date);
                if ($lock->inClosedPeriod || $lock->inClosingPeriod) {
                    $entry['notes'][] = 'uzavřené účetní období (zápis DDKP se nemění)';
                }
                try {
                    $links->link($supplierId, $d['id'], $a['id']);
                } catch (PurchaseAdvanceLinkException $e) {
                    $report['skipped'][] = $entry + ['reason' => $e->getMessage()];
                    continue;
                }
                $linked[] = $entry;
            }
            $impacts = [];
            foreach ($linked as $entry) {
                $impacts[$entry['advance_id']] ??= $links->impacts($supplierId, $entry['advance_id']);
                foreach ($impacts[$entry['advance_id']] as $f) {
                    if ($f['missing_deduction']) {
                        $entry['notes'][] = "konečná faktura {$f['number']}" . ($f['booked'] ? ' (zaúčtovaná)' : '')
                            . ' nemá odpočtový řádek zálohy z DDKP, zkontrolujte odpočet zálohy';
                    } elseif ($f['booked']) {
                        $entry['notes'][] = "konečná faktura {$f['number']} je zaúčtovaná, její zápis se nemění";
                    }
                }
                if ($commit) {
                    $this->activity->log('purchase_invoice.tax_document_advance_linked', $userId, 'purchase_invoice', $entry['tax_document_id'], [
                        'advance_id' => $entry['advance_id'], 'key' => $entry['key'], 'source' => self::SOURCE,
                    ], supplierId: $supplierId);
                }
                $report['links'][] = $entry;
            }
            if ($commit) {
                $nested ? $pdo->exec('RELEASE SAVEPOINT pohoda_ddkp_links') : $pdo->commit();
                $report['committed'] = true;
            } else {
                $nested ? $pdo->exec('ROLLBACK TO SAVEPOINT pohoda_ddkp_links') : $pdo->rollBack();
            }
        } catch (\Throwable $e) {
            if (!$nested && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $report;
    }

    /**
     * @param list<int> $vendorIds
     * @return array<int,string>
     */
    private function vendorNames(int $supplierId, array $vendorIds): array
    {
        $vendorIds = array_values(array_unique(array_map('intval', $vendorIds)));
        if ($vendorIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, company_name FROM clients WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($vendorIds), '?')) . ')');
        $stmt->execute([$supplierId, ...$vendorIds]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }
}
