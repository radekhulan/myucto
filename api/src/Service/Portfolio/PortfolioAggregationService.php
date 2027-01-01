<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientDocumentCollectionRepository;
use MyInvoice\Repository\CompanyMessageRepository;
use MyInvoice\Repository\CompanyMessageWorkloadRepository;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ServerRequestInterface;
use MyInvoice\Service\Accounting\UnbookedDocumentsCounter;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Service\Supplier\SupplierDirectory;
use MyInvoice\Service\Supplier\SupplierDirectoryQuery;

/**
 * Přehled firem pro účetní kancelář — cross-supplier dashboard (Fáze F,
 * audit 2026-07, finding "Účetní kancelář nemá pohled přes firmy" ~ř.1167,
 * návrh "Přehled firem pro účetní kancelář" ~ř.1217).
 *
 * Agreguje PŘES `user_suppliers` — jen firmy, ke kterým má přihlášený uživatel
 * přístup. Membership sémantika je stejná jako u SupplierAccessResolver (F0):
 *   - globální admin: bez omezení (vidí všechny firmy)
 *   - uživatel BEZ membership řádků: bez omezení (BC, stejné jako dnešní
 *     chování zbytku appky)
 *   - uživatel S membership: jen přiřazené firmy
 * Role 'client' se sem vůbec nedostane — PermissionMiddleware ji na /api/portfolio
 * nepustí (terminální client permission rules větev bez fallbacku).
 */
final class PortfolioAggregationService
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserSupplierRepository $memberships,
        private readonly CrmAggregationService $crm,
        private readonly SupplierDirectory $directory,
        private readonly \MyInvoice\Service\Tenant\SupplierAccessResolver $supplierAccess,
        private readonly CompanyMessageRepository $messages,
        private readonly CompanyMessageWorkloadRepository $messageWorkload,
        private readonly ClientDocumentCollectionRepository $documentCollection,
        private readonly CrossSupplierAuthorization $supplierAuthorization,
    ) {}

    /**
     * @return array{companies: list<array<string,mixed>>, total: int, generated_at: string}
     */
    public function overview(int $userId, bool $isSuperadmin, \DateTimeImmutable $now, ?int $boundSupplierId = null, ?\Psr\Http\Message\ServerRequestInterface $request = null): array
    {
        $supplierIds = $this->allowedSupplierIds($userId, $isSuperadmin, $boundSupplierId, $request);
        $volumes = (new PortfolioVolumeCounter($this->db))->countsFor($supplierIds);
        $collaboration = $this->collaborationCounts($request, $supplierIds, $userId);
        // Urgenci počítá jediné místo, totéž co ve správě firem. Vlastní varianta by se
        // od ní rozešla v predikátech (schvalované koncepty, pohyby mimo faktury).
        $directory = [];
        if ($supplierIds !== []) {
            foreach ($this->directory->list($supplierIds, new SupplierDirectoryQuery(), $now) as $entry) {
                $directory[(int) $entry['id']] = $entry;
            }
        }
        $companies = [];
        $base = $this->baseRows($supplierIds);
        $unbooked = (new UnbookedDocumentsCounter($this->db))->breakdownFor(array_keys(array_filter($base, static fn (array $r): bool => $r['accounting_mode'] === 'double_entry')));
        $bank = $this->bankCounts($supplierIds, $now);
        $drafts = $this->countBySupplier("SELECT supplier_id, COUNT(*) FROM purchase_invoices WHERE supplier_id IN ({in}) AND status = 'draft' GROUP BY supplier_id", $supplierIds);
        // Doklady v příchozích dokladech, které čekají na vytěžení. Patří sem i podání, jehož vytěžení
        // selhalo: vrací se do stavu `submitted` a čeká na další pokus.
        $inbox = $this->countBySupplier("SELECT supplier_id, COUNT(*) FROM purchase_invoice_submissions WHERE supplier_id IN ({in}) AND status = 'submitted' GROUP BY supplier_id", $supplierIds);
        $periods = $this->periodStatuses($supplierIds);
        foreach ($supplierIds as $sid) {
            $row = isset($base[$sid]) ? $this->buildRow($sid, $now, $base[$sid], $volumes[$sid] ?? array_fill_keys(PortfolioVolumeCounter::KEYS, 0), $unbooked[$sid] ?? [], [
                'unmatched_bank_transactions' => $bank[$sid]['unmatched'] ?? 0,
                'purchase_drafts'     => $drafts[$sid] ?? 0,
                'inbox_pending'       => $inbox[$sid] ?? 0,
                'period_status'       => $periods[$sid] ?? null,
                'last_bank_import_at' => $bank[$sid]['last_import'] ?? null,
            ]) : null;
            if ($row !== null) {
                $row['unread_message_topics'] = $collaboration[$sid]['unread'] ?? 0;
                $row['message_workload'] = $collaboration[$sid]['workload'] ?? null;
                $row['document_collection'] = $collaboration[$sid]['collection'] ?? null;
                $row['urgency'] = $directory[$sid]['urgency'] ?? null;
                $row['last_invoice_date'] = $directory[$sid]['last_invoice_date'] ?? null;
                $row['last_activity_at'] = $directory[$sid]['last_activity_at'] ?? null;
                $companies[] = $row;
            }
        }

        // Urgence: nejbližší termín nahoře (nejmenší `days`, i záporné/po termínu),
        // firmy bez termínu (neplátci DPH) na konec, sekundárně dle jména.
        usort($companies, static function (array $a, array $b): int {
            $ad = $a['next_deadline']['days'] ?? null;
            $bd = $b['next_deadline']['days'] ?? null;
            if ($ad === null && $bd === null) {
                return strcmp((string) $a['company_name'], (string) $b['company_name']);
            }
            if ($ad === null) {
                return 1;
            }
            if ($bd === null) {
                return -1;
            }
            return $ad <=> $bd;
        });

        return [
            'companies'    => $companies,
            'total'        => count($companies),
            'generated_at' => $now->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Smí uživatel vidět tuhle firmu v přehledu? Táž membership sémantika jako
     * {@see overview()} — endpointy, které berou `supplier_id` z URL, se musí ptát
     * TADY, ne skládat vlastní variantu pravidla.
     */
    public function userCanAccess(int $userId, bool $isSuperadmin, int $supplierId, ?int $boundSupplierId = null, ?\Psr\Http\Message\ServerRequestInterface $request = null): bool
    {
        return $supplierId > 0
            && in_array($supplierId, $this->allowedSupplierIds($userId, $isSuperadmin, $boundSupplierId, $request), true);
    }

    /**
     * Vázaný požadavek (token pro jednu firmu, vlastní doména) dostane nejvýš tuto
     * firmu, i když je vlastník globální admin nebo člen více firem.
     *
     * @return list<int>
     */
    private function allowedSupplierIds(int $userId, bool $isSuperadmin, ?int $boundSupplierId = null, ?\Psr\Http\Message\ServerRequestInterface $request = null): array
    {
        if ($isSuperadmin) {
            $ids = $this->allSupplierIds();
        } else {
            $ids = array_map('intval', array_keys($this->memberships->assignmentsForUser($userId)));
            sort($ids);
        }
        if ($boundSupplierId !== null) $ids = in_array($boundSupplierId, $ids, true) ? [$boundSupplierId] : [];
        return $request !== null ? $this->supplierAccess->filterAllowedSupplierIds($request, $ids) : $ids;
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int,array{unread:int,workload:?array<string,int>,collection:?array<string,int>}>
     */
    private function collaborationCounts(?ServerRequestInterface $request, array $supplierIds, int $userId): array
    {
        if ($request === null || !RequestAuthorization::isSessionAuth($request) || $userId < 1) return [];

        $staff = $this->messages->unreadCounts($supplierIds, $userId, false);
        $clients = $this->messages->unreadCounts($supplierIds, $userId, true);
        $workload = $this->messageWorkload->counts($supplierIds, $userId);
        $collection = $this->documentCollection->counts($supplierIds);
        $counts = [];
        foreach (array_keys($staff + $clients + $workload + $collection) as $supplierId) {
            $scoped = $this->supplierAuthorization->scopedRequest($request, $supplierId);
            if ($scoped === null) continue;

            $isClient = RequestAuthorization::isClientType($scoped);
            $hasMessages = RequestAuthorization::allows($scoped, 'documents.messages');
            $hasCollection = !$isClient && RequestAuthorization::allows($scoped, 'documents.requests');
            $counts[$supplierId] = [
                'unread' => $hasMessages ? (($isClient ? $clients : $staff)[$supplierId] ?? 0) : 0,
                'workload' => $hasMessages && !$isClient ? ($workload[$supplierId] ?? null) : null,
                'collection' => $hasCollection ? ($collection[$supplierId] ?? null) : null,
            ];
        }
        return $counts;
    }

    /** @return list<int> */
    private function allSupplierIds(): array
    {
        return array_map('intval', $this->db->pdo()->query('SELECT id FROM supplier ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int,array<string,mixed>>
     */
    private function baseRows(array $supplierIds): array
    {
        if ($supplierIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, company_name, display_name, ic, accounting_mode, is_vat_payer FROM supplier WHERE id IN (' . implode(',', array_fill(0, count($supplierIds), '?')) . ')'
        );
        $stmt->execute($supplierIds);
        return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), null, 'id');
    }

    /**
     * @param array<string,mixed> $sup
     * @param array<string,int> $volume
     * @param list<array{key:string, count:int, link:string}> $unbookedBreakdown rozpad jde i do UI: součet
     *        míchá tři různé entity a bez něj se nedá proklik nasměrovat tam, kde položky opravdu leží
     * @param array<string,mixed> $counts
     * @return array<string,mixed>
     */
    private function buildRow(int $supplierId, \DateTimeImmutable $now, array $sup, array $volume, array $unbookedBreakdown, array $counts): array
    {
        return [
            'supplier_id'     => $supplierId,
            'company_name'    => (string) ($sup['display_name'] !== null && $sup['display_name'] !== '' ? $sup['display_name'] : $sup['company_name']),
            'ic'              => $sup['ic'] !== null ? (string) $sup['ic'] : null,
            'is_vat_payer'    => (bool) $sup['is_vat_payer'],
            'accounting_mode' => (string) $sup['accounting_mode'],
            'next_deadline'   => $this->crm->nextTaxDeadline($supplierId, $now),
            'unbooked_documents' => UnbookedDocumentsCounter::totalOf($unbookedBreakdown),
            'unbooked_breakdown' => $unbookedBreakdown,
            'volume'             => $volume,
        ] + $counts;
    }

    /**
     * Nespárované příchozí platby za 90 dní (stejný scope jako action item `bank_unmatched`,
     * BankStatementOwnershipResolver, SEC-01) a čas posledního importu výpisu.
     *
     * @param list<int> $supplierIds
     * @return array<int,array{unmatched?:int, last_import?:string}>
     */
    private function bankCounts(array $supplierIds, \DateTimeImmutable $now): array
    {
        if ($supplierIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($supplierIds), '?'));
        // `bs.supplier_id = s.id OR bs.supplier_id IS NULL` je důsledek predikátu vlastnictví a drží
        // přístup přes index výpisů podle firmy.
        $owned = "FROM supplier s JOIN bank_statements bs ON (bs.supplier_id = s.id OR bs.supplier_id IS NULL)
                   AND " . \MyInvoice\Repository\BankStatementOwnershipResolver::sqlForColumn('s.id');
        $out = [];
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, COUNT(*) AS n $owned
               JOIN bank_transactions bt ON bt.statement_id = bs.id AND bt.match_status = 'unmatched'
                AND " . \MyInvoice\Service\Bank\BankNoticeLifecycle::activeSql('bt') . "
                AND bt.amount > 0 AND bt.posted_at >= DATE_SUB(?, INTERVAL 90 DAY)
              WHERE s.id IN ($in) GROUP BY s.id"
        );
        $stmt->execute([$now->format('Y-m-d'), ...$supplierIds]);
        foreach ($stmt->fetchAll(\PDO::FETCH_KEY_PAIR) as $id => $count) {
            $out[(int) $id]['unmatched'] = (int) $count;
        }
        $stmt = $this->db->pdo()->prepare("SELECT s.id, MAX(bs.imported_at) AS last_at $owned WHERE s.id IN ($in) GROUP BY s.id");
        $stmt->execute($supplierIds);
        foreach ($stmt->fetchAll(\PDO::FETCH_KEY_PAIR) as $id => $last) {
            if ($last !== null) {
                $out[(int) $id]['last_import'] = (string) $last;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int,int>
     */
    private function countBySupplier(string $sql, array $supplierIds): array
    {
        if ($supplierIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(str_replace('{in}', implode(',', array_fill(0, count($supplierIds), '?')), $sql));
        $stmt->execute($supplierIds);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /**
     * Stav posledního účetního období firem. Firma bez období (daňová evidence) ve výsledku chybí.
     *
     * @param list<int> $supplierIds
     * @return array<int,array{fiscal_year:int, status:string}>
     */
    private function periodStatuses(array $supplierIds): array
    {
        if ($supplierIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT supplier_id, fiscal_year, status FROM accounting_periods
              WHERE supplier_id IN (' . implode(',', array_fill(0, count($supplierIds), '?')) . ') ORDER BY starts_on'
        );
        $stmt->execute($supplierIds);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['supplier_id']] = ['fiscal_year' => (int) $row['fiscal_year'], 'status' => (string) $row['status']];
        }
        return $out;
    }
}
