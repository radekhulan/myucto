<?php

declare(strict_types=1);

namespace MyInvoice\Service\Vat;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Support\CompanyIdNormalizer;

/**
 * DIČ protistrany tak, jak ho doklad nese do Knihy DPH a KH, proti kartě partnera.
 *
 * Doklad má vlastní snapshot partnera (`vendor_snapshot` / `client_snapshot`) a evidence
 * DPH bere DIČ z něj ({@see VatLedgerService::purchaseCounterpartyDicExpr()},
 * {@see VatLedgerService::saleCounterpartyDicExpr()}). Oprava DIČ na kartě se proto do
 * hotového dokladu nepropíše; tahle služba rozdíl ukáže a nabídne převzetí z karty.
 * Doklad v podaném období DPH se nemění, opravu tam řeší opravné nebo následné KH.
 */
final class DocumentCounterpartyDicService
{
    private const CHUNK = 500;

    /** @var array<string, ?string> datum → popis podaného výkazu */
    private array $filedMemo = [];

    public function __construct(
        private readonly Connection $db,
        private readonly FiledVatPeriodLookup $filed,
        private readonly VatLedgerService $ledger,
        private readonly DocumentLockService $locks,
        private readonly PurchaseInvoiceRepository $purchases,
        private readonly SnapshotBuilder $snapshots,
        private readonly InvoiceRepository $invoices,
    ) {}

    /**
     * Proč na dokladu nejde převzít údaje z karty (`null` = jde), pro výpis v kontrole KH.
     *
     * @return array{reason:string, filed:?string}|null
     */
    public function blockedFor(int $supplierId, string $source, int $id): ?array
    {
        if ($source === 'purchase') {
            $invoice = $this->purchases->find($id, $supplierId);
            return $invoice === null ? null : ($this->purchaseCheck($supplierId, $invoice)['blocked'] ?? null);
        }
        $invoice = $this->invoices->find($id);
        if ($invoice === null || (int) ($invoice['supplier_id'] ?? 0) !== $supplierId) {
            return null;
        }

        return $this->saleCheck($supplierId, $invoice)['blocked'] ?? null;
    }

    /**
     * Stav DIČ přijatých dokladů: `document_dic` (jde do evidence DPH), `card_dic`,
     * `issue` ({@see CounterpartyDic::issue()}), `differs_from_card` a `can_take_card`.
     *
     * @param list<int> $ids
     * @return array<int, array<string,mixed>>
     */
    public function purchaseStates(int $supplierId, array $ids): array
    {
        $dicExpr = VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'pi', 'c');
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT pi.id, pi.vendor_id AS partner_id, pi.vendor_invoice_number AS doc_number,
                        pi.varsymbol AS internal_number, pi.status, pi.tax_date,
                        COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS partner_name,
                        ({$dicExpr}) AS document_dic, c.dic AS card_dic, co.iso2 AS card_country,
                        CASE WHEN JSON_VALUE(pi.vendor_snapshot, '$.id') IS NULL
                                  OR JSON_VALUE(pi.vendor_snapshot, '$.id') = pi.vendor_id
                             THEN JSON_VALUE(pi.vendor_snapshot, '$.country_iso2') END AS snapshot_country,
                        CASE WHEN JSON_VALUE(pi.vendor_snapshot, '$.id') IS NULL
                                  OR JSON_VALUE(pi.vendor_snapshot, '$.id') = pi.vendor_id
                             THEN NULLIF(TRIM(JSON_VALUE(pi.vendor_snapshot, '$.dic')), '') END AS snapshot_dic,
                        CASE WHEN pi.vendor_snapshot IS NOT NULL
                                  AND (JSON_VALUE(pi.vendor_snapshot, '$.id') IS NULL
                                       OR JSON_VALUE(pi.vendor_snapshot, '$.id') = pi.vendor_id)
                             THEN 1 ELSE 0 END AS has_snapshot,
                        CASE WHEN pi.vendor_snapshot IS NOT NULL
                                  AND (JSON_VALUE(pi.vendor_snapshot, '$.id') IS NULL
                                       OR JSON_VALUE(pi.vendor_snapshot, '$.id') = pi.vendor_id)
                             THEN NULLIF(TRIM(JSON_VALUE(pi.vendor_snapshot, '$.ic')), '')
                             ELSE c.ic END AS document_ic,
                        c.ic AS card_ic
                   FROM purchase_invoices pi
                   JOIN clients c ON c.id = pi.vendor_id
              LEFT JOIN countries co ON co.id = c.country_id
                  WHERE pi.supplier_id = ? AND pi.id IN ({$in})"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['id']] = self::state($r, 'purchase');
            }
        }

        return $out;
    }

    /**
     * Stav DIČ vydaných dokladů, protějšek {@see purchaseStates()}.
     *
     * @param list<int> $ids
     * @return array<int, array<string,mixed>>
     */
    public function saleStates(int $supplierId, array $ids): array
    {
        $dicExpr = VatLedgerService::saleCounterpartyDicExpr($this->db, 'i', 'c');
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), self::CHUNK) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT i.id, i.client_id AS partner_id, i.varsymbol AS doc_number, i.varsymbol AS internal_number,
                        i.status, i.tax_date,
                        COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS partner_name,
                        ({$dicExpr}) AS document_dic, c.dic AS card_dic, co.iso2 AS card_country,
                        JSON_VALUE(i.client_snapshot, '$.country_iso2') AS snapshot_country,
                        NULLIF(TRIM(JSON_VALUE(i.client_snapshot, '$.dic')), '') AS snapshot_dic,
                        CASE WHEN i.status <> 'draft' AND i.client_snapshot IS NOT NULL
                                  AND JSON_LENGTH(i.client_snapshot) > 0 THEN 1 ELSE 0 END AS has_snapshot,
                        CASE WHEN i.client_snapshot IS NULL THEN c.ic
                             WHEN JSON_CONTAINS_PATH(i.client_snapshot, 'one', '$.ic')
                                  THEN NULLIF(TRIM(JSON_VALUE(i.client_snapshot, '$.ic')), '')
                             ELSE c.ic END AS document_ic,
                        c.ic AS card_ic
                   FROM invoices i
                   JOIN clients c ON c.id = i.client_id
              LEFT JOIN countries co ON co.id = c.country_id
                  WHERE i.supplier_id = ? AND i.id IN ({$in})"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['id']] = self::state($r, 'sale');
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function state(array $r, string $source): array
    {
        $documentDic = self::nullable($r['document_dic'] ?? null);
        $cardDic = self::nullable($r['card_dic'] ?? null);
        // Země patří k tomu DIČ, které doklad opravdu nese: ze snapshotu, jinak z karty.
        $fromSnapshot = $documentDic !== null && CounterpartyDic::same($documentDic, self::nullable($r['snapshot_dic'] ?? null));
        $country = $fromSnapshot && self::nullable($r['snapshot_country'] ?? null) !== null
            ? (string) $r['snapshot_country']
            : self::nullable($r['card_country'] ?? null);
        $differs = $cardDic !== null && !CounterpartyDic::same($documentDic, $cardDic);
        $documentIc = self::nullable($r['document_ic'] ?? null);
        $cardIc = self::nullable($r['card_ic'] ?? null);
        $hasSnapshot = (int) ($r['has_snapshot'] ?? 0) === 1;
        $icDiffers = $hasSnapshot && CompanyIdNormalizer::ic($documentIc) !== CompanyIdNormalizer::ic($cardIc);
        $issue = CounterpartyDic::issue($documentDic, $country);

        return [
            'invoice_id'        => (int) $r['id'],
            'source'            => $source,
            'doc_number'        => self::nullable($r['doc_number'] ?? null),
            'internal_number'   => self::nullable($r['internal_number'] ?? null),
            'status'            => (string) ($r['status'] ?? ''),
            'tax_date'          => self::nullable($r['tax_date'] ?? null),
            'partner_id'        => (int) $r['partner_id'],
            'partner_name'      => (string) ($r['partner_name'] ?? ''),
            'document_dic'      => $documentDic,
            'card_dic'          => $cardDic,
            'country_iso2'      => $country,
            'issue'             => $issue,
            // Tvar sedí, ale EPO odmítne kontrolní číslici / rodné číslo ({@see CounterpartyDic::checksumValid()}).
            'checksum_invalid'  => $issue === null && $documentDic !== null && !CounterpartyDic::checksumValid($documentDic),
            'document_ic'       => $documentIc,
            'card_ic'           => $cardIc,
            'has_snapshot'      => $hasSnapshot,
            'differs_from_card' => $differs,
            // Doklad (snapshot) nese jiné IČ nebo DIČ než karta: upozornění pod partnerem.
            'identity_differs'  => $hasSnapshot && ($icDiffers || !CounterpartyDic::same($documentDic, $cardDic)),
            // Převzetí z karty má smysl, jen když karta nese jiné a platné české DIČ.
            'can_take_card'     => $differs && CounterpartyDic::isCzech($cardDic),
        ];
    }

    /**
     * Stav DIČ přijatého dokladu pro detail: stav ({@see purchaseStates()}) a `blocked`, proč
     * převzetí z karty nejde (stornovaný doklad, podané období DPH, uzavřené účetní období).
     *
     * @param array<string,mixed> $invoice řádek z PurchaseInvoiceRepository::find()
     * @return array<string,mixed>|null
     */
    public function purchaseCheck(int $supplierId, array $invoice): ?array
    {
        $id = (int) ($invoice['id'] ?? 0);
        $state = $this->purchaseStates($supplierId, [$id])[$id] ?? null;
        if ($state === null) {
            return null;
        }
        $state['blocked'] = $this->blocker(
            (string) ($invoice['status'] ?? ''),
            fn (): ?string => $this->purchaseFiledPeriod($supplierId, $id),
            fn (): bool => $this->locks->forPurchaseInvoice($invoice)->inClosedPeriod,
        );

        return $state;
    }

    /**
     * Protějšek {@see purchaseCheck()} pro vydaný doklad.
     *
     * @param array<string,mixed> $invoice řádek vydaného dokladu (id, status, datumy)
     * @return array<string,mixed>|null
     */
    public function saleCheck(int $supplierId, array $invoice): ?array
    {
        $id = (int) ($invoice['id'] ?? 0);
        $state = $this->saleStates($supplierId, [$id])[$id] ?? null;
        if ($state === null) {
            return null;
        }
        $invoice['supplier_id'] ??= $supplierId;
        $state['blocked'] = $this->blocker(
            (string) ($invoice['status'] ?? ''),
            fn (): ?string => $this->saleFiledPeriod($supplierId, $invoice),
            fn (): bool => $this->locks->forInvoice($invoice)->inClosedPeriod,
        );

        return $state;
    }

    /**
     * @param callable(): ?string $filed
     * @param callable(): bool $closed
     * @return array{reason:string, filed:?string}|null
     */
    private function blocker(string $status, callable $filed, callable $closed): ?array
    {
        if ($status === 'cancelled') {
            return ['reason' => 'cancelled', 'filed' => null];
        }
        if ($status === 'draft') {
            return null;
        }
        if (($description = $filed()) !== null) {
            return ['reason' => 'filed', 'filed' => $description];
        }
        if ($closed()) {
            return ['reason' => 'period_closed', 'filed' => null];
        }

        return null;
    }

    /**
     * Podaný výkaz DPH, do kterého přijatý doklad spadá obdobím odpočtu, nebo `null`.
     * Souhrnné hlášení se přijatých dokladů netýká.
     */
    public function purchaseFiledPeriod(int $supplierId, int $id): ?string
    {
        $claim = $this->ledger->purchaseClaimInfo($supplierId, [$id])[$id]['claim_date'] ?? null;

        return $this->filedAt($supplierId, $claim, false);
    }

    /**
     * Podaný výkaz DPH, do kterého vydaný doklad spadá datem plnění, nebo `null`. DIČ
     * odběratele nese i souhrnné hlášení, proto se počítá i to.
     *
     * @param array<string,mixed> $invoice
     */
    public function saleFiledPeriod(int $supplierId, array $invoice): ?string
    {
        return $this->filedAt($supplierId, DocumentLockService::invoiceRefDate($invoice), true);
    }

    private function filedAt(int $supplierId, ?string $date, bool $includeSummaryReport): ?string
    {
        $date = substr(trim((string) $date), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }
        $key = $supplierId . '|' . substr($date, 0, 7) . '|' . ($includeSummaryReport ? 1 : 0);
        if (!array_key_exists($key, $this->filedMemo)) {
            $this->filedMemo[$key] = $this->filed->describe($supplierId, $date, false, $includeSummaryReport);
        }

        return $this->filedMemo[$key];
    }

    /**
     * Doklady partnera, které nesou původní DIČ karty: přijaté se snapshotem téže karty
     * (`vendor_snapshot.id`) a vydané téhož odběratele. Stornované se nenabízejí. Každý
     * doklad nese `blocked_reason` (podané období DPH nebo uzavřené účetní období), takový
     * se při aktualizaci přeskočí.
     *
     * @return list<array<string,mixed>>
     */
    public function documentsWithOldDic(int $supplierId, int $clientId, string $oldDic): array
    {
        if (CompanyIdNormalizer::dic($oldDic) === null) {
            return [];
        }
        $pdo = $this->db->pdo();
        $out = [];

        $stmt = $pdo->prepare(
            "SELECT pi.id, pi.supplier_id, pi.vendor_invoice_number AS doc_number, pi.status,
                    pi.issue_date, pi.tax_date, pi.effective_cost_date, pi.booked_at,
                    NULLIF(TRIM(JSON_VALUE(pi.vendor_snapshot, '$.dic')), '') AS snapshot_dic
               FROM purchase_invoices pi
              WHERE pi.supplier_id = ? AND pi.vendor_id = ? AND pi.status <> 'cancelled'
                AND pi.vendor_snapshot IS NOT NULL
                AND JSON_VALUE(pi.vendor_snapshot, '$.id') = pi.vendor_id
              ORDER BY pi.issue_date, pi.id"
        );
        $stmt->execute([$supplierId, $clientId]);
        $purchases = array_values(array_filter(
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
            static fn (array $r): bool => CounterpartyDic::same($r['snapshot_dic'], $oldDic),
        ));
        $claims = $this->ledger->purchaseClaimInfo($supplierId, array_map(static fn (array $r): int => (int) $r['id'], $purchases));
        foreach ($purchases as $r) {
            $id = (int) $r['id'];
            $blocked = null;
            if ((string) $r['status'] !== 'draft') {
                $filed = $this->filedAt($supplierId, $claims[$id]['claim_date'] ?? null, false);
                if ($filed !== null) {
                    $blocked = 'filed:' . $filed;
                } else {
                    $refDate = DocumentLockService::purchaseRefDate($r);
                    if ($refDate !== null && $this->locks->forDate($supplierId, $refDate)->inClosedPeriod) {
                        $blocked = 'period_closed';
                    }
                }
            }
            $out[] = [
                'source' => 'purchase', 'invoice_id' => $id, 'doc_number' => (string) ($r['doc_number'] ?? ''),
                'status' => (string) $r['status'], 'tax_date' => $r['tax_date'] ?? $r['issue_date'],
                'document_dic' => $r['snapshot_dic'], 'blocked_reason' => $blocked,
            ];
        }

        // Vydané doklady: koncept snapshot nemá (bere živou kartu), proto jen vystavené.
        $hasEffective = $this->db->hasColumn('invoices', 'effective_tax_date');
        $stmt = $pdo->prepare(
            "SELECT i.id, i.supplier_id, i.varsymbol AS doc_number, i.status, i.issue_date, i.tax_date,
                    " . ($hasEffective ? 'i.effective_tax_date' : 'NULL AS effective_tax_date') . ",
                    NULLIF(TRIM(JSON_VALUE(i.client_snapshot, '$.dic')), '') AS snapshot_dic
               FROM invoices i
              WHERE i.supplier_id = ? AND i.client_id = ? AND i.status NOT IN ('draft', 'cancelled')
                AND i.client_snapshot IS NOT NULL
              ORDER BY i.issue_date, i.id"
        );
        $stmt->execute([$supplierId, $clientId]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (!CounterpartyDic::same($r['snapshot_dic'], $oldDic)) {
                continue;
            }
            $blocked = null;
            $filed = $this->saleFiledPeriod($supplierId, $r);
            if ($filed !== null) {
                $blocked = 'filed:' . $filed;
            } else {
                $refDate = DocumentLockService::invoiceRefDate($r);
                if ($refDate !== null && $this->locks->forDate($supplierId, $refDate)->inClosedPeriod) {
                    $blocked = 'period_closed';
                }
            }
            $out[] = [
                'source' => 'sale', 'invoice_id' => (int) $r['id'], 'doc_number' => (string) ($r['doc_number'] ?? ''),
                'status' => (string) $r['status'], 'tax_date' => $r['tax_date'] ?? $r['issue_date'],
                'document_dic' => $r['snapshot_dic'], 'blocked_reason' => $blocked,
            ];
        }

        return $out;
    }

    /**
     * Přepíše DIČ ve snapshotu dokladů partnera z původního na aktuální DIČ karty. Kandidáty
     * určí znovu ({@see documentsWithOldDic()}), takže doklad, který mezitím spadl do podaného
     * nebo uzavřeného období, se nezmění. `$onlyIds` omezí změnu na vybrané doklady.
     *
     * @param array{purchase?:list<int>, sale?:list<int>}|null $onlyIds
     * @return array{purchase:list<array<string,mixed>>, sale:list<array<string,mixed>>, skipped:int}
     */
    public function applyCardDic(int $supplierId, int $clientId, string $oldDic, string $newDic, ?array $onlyIds = null): array
    {
        $pdo = $this->db->pdo();
        $result = ['purchase' => [], 'sale' => [], 'skipped' => 0];
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            foreach ($this->documentsWithOldDic($supplierId, $clientId, $oldDic) as $doc) {
                $source = (string) $doc['source'];
                if ($onlyIds !== null && !in_array((int) $doc['invoice_id'], array_map('intval', $onlyIds[$source] ?? []), true)) {
                    continue;
                }
                if ($doc['blocked_reason'] !== null) {
                    $result['skipped']++;
                    continue;
                }
                $sql = $source === 'purchase'
                    ? "UPDATE purchase_invoices SET vendor_snapshot = JSON_SET(vendor_snapshot, '$.dic', ?)
                        WHERE id = ? AND supplier_id = ? AND vendor_id = ?"
                    : "UPDATE invoices SET client_snapshot = JSON_SET(client_snapshot, '$.dic', ?)
                        WHERE id = ? AND supplier_id = ? AND client_id = ?";
                $pdo->prepare($sql)->execute([$newDic, (int) $doc['invoice_id'], $supplierId, $clientId]);
                $result[$source][] = ['invoice_id' => (int) $doc['invoice_id'], 'doc_number' => $doc['doc_number'], 'from' => $doc['document_dic']];
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $result;
    }

    /** Údaje partnera, které se na dokladu porovnávají s kartou (a v dialogu ukazují). */
    public const PARTNER_FIELDS = ['company_name', 'first_name', 'last_name', 'ic', 'dic', 'street', 'city', 'zip', 'country_iso2'];

    /**
     * Porovnání údajů dodavatele na přijatém dokladu (`vendor_snapshot`) s kartou dodavatele.
     *
     * @param array<string,mixed> $invoice řádek z PurchaseInvoiceRepository::find()
     * @return array{document:array<string,?string>, card:array<string,?string>, fields:list<array<string,mixed>>, same:bool, blocked:?array, card_snapshot:array<string,mixed>}
     */
    public function purchaseCardComparison(int $supplierId, array $invoice): array
    {
        $vendorId = (int) ($invoice['vendor_id'] ?? 0);
        $snapshot = is_array($invoice['vendor_snapshot'] ?? null) ? $invoice['vendor_snapshot'] : [];
        // Snapshot jiného kontaktu dodavatele nepopisuje (dodavatel se po pořízení přehodil).
        if (isset($snapshot['id']) && (int) $snapshot['id'] !== $vendorId) {
            $snapshot = [];
        }
        $card = $this->purchases->cardVendorSnapshot($vendorId);
        $comparison = self::compare($snapshot, $card);
        $comparison['blocked'] = $this->blocker(
            (string) ($invoice['status'] ?? ''),
            fn (): ?string => $this->purchaseFiledPeriod($supplierId, (int) $invoice['id']),
            fn (): bool => $this->locks->forPurchaseInvoice($invoice)->inClosedPeriod,
        );
        $comparison['card_snapshot'] = $card;

        return $comparison;
    }

    /**
     * Porovnání údajů odběratele na vydaném dokladu (`client_snapshot`) s kartou odběratele.
     * Koncept snapshot nemá (vystavení ho teprve zapíše), tam karta platí vždy.
     *
     * @param array<string,mixed> $invoice řádek vydaného dokladu
     * @return array{document:array<string,?string>, card:array<string,?string>, fields:list<array<string,mixed>>, same:bool, blocked:?array, card_snapshot:array<string,mixed>}
     */
    public function saleCardComparison(int $supplierId, array $invoice): array
    {
        $raw = $invoice['client_snapshot'] ?? null;
        $snapshot = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? (array) json_decode($raw, true) : []);
        $card = $this->snapshots->clientSnapshotFor((int) ($invoice['client_id'] ?? 0));
        if (($invoice['status'] ?? '') === 'draft' || $snapshot === []) {
            $snapshot = $card;
        }
        // Plátcovství odběratele zůstává ve stavu z vystavení, karta historii nemá
        // (stejně jako obnova údajů stran v InvoicePdfRenderer::writeSnapshots()).
        if (array_key_exists('is_vat_payer', $snapshot)) {
            $card['is_vat_payer'] = $snapshot['is_vat_payer'];
        }
        $comparison = self::compare($snapshot, $card);
        $invoice['supplier_id'] ??= $supplierId;
        $comparison['blocked'] = $this->blocker(
            (string) ($invoice['status'] ?? ''),
            fn (): ?string => $this->saleFiledPeriod($supplierId, $invoice),
            fn (): bool => $this->locks->forInvoice($invoice)->inClosedPeriod,
        );
        $comparison['card_snapshot'] = $card;

        return $comparison;
    }

    /**
     * @param array<string,mixed> $document
     * @param array<string,mixed> $card
     * @return array{document:array<string,?string>, card:array<string,?string>, fields:list<array<string,mixed>>, same:bool}
     */
    public static function compare(array $document, array $card): array
    {
        $doc = [];
        $crd = [];
        $fields = [];
        $same = true;
        foreach (self::PARTNER_FIELDS as $field) {
            $d = self::nullable($document[$field] ?? null);
            $c = self::nullable($card[$field] ?? null);
            $differs = $field === 'dic'
                ? !CounterpartyDic::same($d, $c)
                : mb_strtolower((string) $d) !== mb_strtolower((string) $c);
            $doc[$field] = $d;
            $crd[$field] = $c;
            $fields[] = ['field' => $field, 'document' => $d, 'card' => $c, 'differs' => $differs];
            $same = $same && !$differs;
        }

        return ['document' => $doc, 'card' => $crd, 'fields' => $fields, 'same' => $same];
    }

    private static function nullable(mixed $v): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : $s;
    }
}
