<?php

declare(strict_types=1);

namespace MyInvoice\Action\Client;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientEmailContactRepository;
use MyInvoice\Repository\ClientBankAccountRepository;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Security\ProjectAssignmentAccess;
use MyInvoice\Service\Invoice\OverduePolicy;
use MyInvoice\Support\Sql\RetentionSql;
use MyInvoice\Support\Sql\CzkAmountExpr;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use MyInvoice\Support\Sql\AdvanceSettledSql;
use MyInvoice\Support\Sql\PurchaseCostSql;

final class GetClientAction
{
    public function __construct(
        private readonly ClientRepository $repo,
        private readonly Connection $db,
        private readonly ClientEmailContactRepository $emailContacts,
        private readonly ClientBankAccountRepository $bankAccounts,
        private readonly OverduePolicy $overduePolicy,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $overdueOperator = $this->overduePolicy->comparisonOperator();
        $id = (int) ($args['id'] ?? 0);
        $sid = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $client = $this->repo->find($id);
        if ($client === null || (int) ($client['supplier_id'] ?? 0) !== $sid) {
            return Json::error($response, 'not_found', 'Klient nenalezen.', 404);
        }
        // Zakázky (názvy, čísla, hodinové sazby) jen s oprávněním `projects`; jinak prázdný
        // seznam a počet, aby UI dál poznalo, že klienta se zakázkami nelze smazat.
        $canReadProjects = ProjectAssignmentAccess::canReadProjects($request);
        $client['projects'] = $canReadProjects ? $this->repo->projectsForClient($id) : [];
        $client['projects_count'] = $this->repo->projectsCountForClient($id);
        $client['email_contacts'] = $this->emailContacts->listForClient($id, $sid);
        $client['bank_accounts'] = $this->bankAccounts->listForClient($id, $sid);
        // Formulář karty u člena spolku nevyžaduje adresu (stejné pravidlo jako UpdateClientAction).
        $client['is_nonprofit_member'] = $this->repo->isNonprofitMember($id, $sid);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE client_id = ?');
        $stmt->execute([$id]);
        $client['invoices_count'] = (int) $stmt->fetchColumn();

        // Pro lock UI v ClientForm: víme-li že klient má vydané/přijaté faktury, nelze
        // vypnout odpovídající role flag (server stejně refusne, ale UI to disable proaktivně).
        $stmtP = $pdo->prepare('SELECT COUNT(*) FROM purchase_invoices WHERE vendor_id = ?');
        $stmtP->execute([$id]);
        $client['purchase_invoices_count'] = (int) $stmtP->fetchColumn();

        // VAT-aware obrat — plátci DPH vidí čísla bez DPH (relevantní pro DPH limit),
        // neplátci s DPH (fakturované částky odpovídají reálnému inkasu).
        $vatStmt = $pdo->prepare('SELECT is_vat_payer FROM supplier WHERE id = ?');
        $vatStmt->execute([$sid]);
        $rev = ((bool) $vatStmt->fetchColumn()) ? 'i.total_without_vat' : 'i.total_with_vat';

        // CZK přepočet: pro klienty s multi-currency obratem chceme graf v jedné měně.
        // i.exchange_rate je CZK / 1 jednotka cizí měny, fixovaná k DUZP (CNB).
        // CZK řádky mají exchange_rate buď NULL nebo 1 → COALESCE(.., 1) ošetří oba případy.
        $revCzk = CzkAmountExpr::issuedRevenue($rev === 'i.total_without_vat');

        // Obrat po měsících za posledních 24 měsíců.
        // Zahrnuje invoice + credit_note (dobropis má záporné částky, automaticky odečte).
        // Vyloučeno: koncepty (draft), zálohovky (proforma), storno (cancelled), interní cancellation.
        $stmtM = $pdo->prepare(
            "SELECT DATE_FORMAT(COALESCE(i.tax_date, i.issue_date), '%Y-%m') AS month,
                    cur.code AS currency, SUM($rev) AS total, SUM($revCzk) AS total_czk
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.client_id = ?
                AND i.status IN ('issued', 'sent', 'reminded', 'paid')
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
                AND COALESCE(i.tax_date, i.issue_date) >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH)
              GROUP BY month, cur.code
              ORDER BY month"
        );
        $stmtM->execute([$id]);
        $client['revenue_by_month'] = array_map(
            fn (array $r) => [
                'month'     => $r['month'],
                'currency'  => $r['currency'],
                'total'     => (float) $r['total'],
                'total_czk' => (float) $r['total_czk'],
            ],
            $stmtM->fetchAll(\PDO::FETCH_ASSOC)
        );

        // Obrat po letech — stejná pravidla jako revenue_by_month: invoice + credit_note,
        // vyloučí draft/proforma/cancelled/cancellation.
        $stmtY = $pdo->prepare(
            "SELECT YEAR(COALESCE(i.tax_date, i.issue_date)) AS year,
                    cur.code AS currency, SUM($rev) AS total, SUM($revCzk) AS total_czk, COUNT(*) AS count
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.client_id = ?
                AND i.status IN ('issued', 'sent', 'reminded', 'paid')
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
              GROUP BY year, cur.code
              ORDER BY year DESC"
        );
        $stmtY->execute([$id]);
        $client['revenue_by_year'] = array_map(
            fn (array $r) => [
                'year'      => (int) $r['year'],
                'currency'  => $r['currency'],
                'total'     => (float) $r['total'],
                'total_czk' => (float) $r['total_czk'],
                'count'     => (int) $r['count'],
            ],
            $stmtY->fetchAll(\PDO::FETCH_ASSOC)
        );

        // Obrat po zakázkách — pro graf "Obrat podle zakázek" v detailu klienta.
        // Stejná pravidla jako revenue_by_month / revenue_by_year.
        // Faktury bez project_id se agregují pod label "(bez zakázky)" (project_id NULL).
        $stmtP = $pdo->prepare(
            "SELECT i.project_id, p.name AS project_name,
                    cur.code AS currency, SUM($rev) AS total, SUM($revCzk) AS total_czk, COUNT(*) AS count
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
          LEFT JOIN projects p ON p.id = i.project_id
              WHERE i.client_id = ?
                AND i.status IN ('issued', 'sent', 'reminded', 'paid')
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
              GROUP BY i.project_id, p.name, cur.code
              ORDER BY total DESC"
        );
        $stmtP->execute([$id]);
        // Obrat po zakázkách nese názvy zakázek, proto platí stejné pravidlo jako u `projects`.
        $client['revenue_by_project'] = !$canReadProjects ? [] : array_map(
            fn (array $r) => [
                'project_id'   => $r['project_id'] !== null ? (int) $r['project_id'] : null,
                'project_name' => $r['project_name'],
                'currency'     => $r['currency'],
                'total'        => (float) $r['total'],
                'total_czk'    => (float) $r['total_czk'],
                'count'        => (int) $r['count'],
            ],
            $stmtP->fetchAll(\PDO::FETCH_ASSOC)
        );

        // Nezaplaceno (issued/sent + invoice/credit_note) + Po splatnosti per měna.
        // _czk fieldy: stejný přepočet jako revenue_by_*, pro UI agregaci v multi-ccy scénáři.
        $remainingCzk = CzkAmountExpr::issuedRemaining();
        // Po splatnosti bez pozastávky, která ještě splatná není ({@see RetentionSql}).
        $isOverdue = "i.due_date {$overdueOperator} CURDATE() AND " . RetentionSql::overdueGuard('i', $overdueOperator);
        $overdueAmount = RetentionSql::overdueAmount('i', $overdueOperator);
        $stmtU = $pdo->prepare(
            "SELECT cur.code AS currency,
                    SUM(i.amount_to_pay - i.paid_total) AS unpaid_total,
                    SUM($remainingCzk) AS unpaid_total_czk,
                    COUNT(*) AS unpaid_count,
                    SUM(CASE WHEN {$isOverdue} THEN {$overdueAmount} ELSE 0 END) AS overdue_total,
                    SUM(CASE WHEN {$isOverdue}
                             THEN (CASE WHEN i.retention_amount = 0 THEN $remainingCzk
                                        ELSE $remainingCzk * {$overdueAmount} / NULLIF(i.amount_to_pay - i.paid_total, 0) END)
                             ELSE 0 END) AS overdue_total_czk,
                    SUM(CASE WHEN {$isOverdue} THEN 1 ELSE 0 END) AS overdue_count
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.client_id = ?
                AND i.status IN ('issued','sent','reminded')
                AND i.invoice_type IN ('invoice','credit_note')
                -- Finální doklad k zaplacené proformě má amount_to_pay = 0 by design;
                -- není pohledávka (dobropisy se záporným totálem ponecháváme).
                -- Částečné úhrady (#89): dluh = amount_to_pay - paid_total.
                AND (i.invoice_type NOT IN ('invoice','proforma') OR i.amount_to_pay - i.paid_total > 0)
              GROUP BY cur.code"
        );
        $stmtU->execute([$id]);
        // Náklady (přijaté faktury od tohoto klienta v roli vendor).
        // Agregujeme server-side aby čísla nebyla závislá na paginaci listu — frontend
        // dříve počítal z prvních N načtených purchase faktur, takže při per_page=20
        // (cfg.php nastavení) ukazoval jen 3 z 11 faktur pro rok 2024.
        //
        // Pravidla: total_with_vat (jak jsme platili), vyloučit draft/cancelled.
        // Spárované/zaplacené zálohy (advance) vyřazujeme — náklad nese vyúčtovací
        // faktura, jinak by se započítaly 2× (shoda s CRM sp_recompute_crm_monthly_summary
        // a CrmAggregationService::topVendors).
        // total_czk přes pi.exchange_rate (CZK fakturám necháme 1 přes COALESCE).
        $stmtCM = $pdo->prepare(
            "SELECT DATE_FORMAT(pi.issue_date, '%Y-%m') AS month,
                    cur.code AS currency,
                    SUM(" . PurchaseCostSql::gross('pi') . ") AS total,
                    SUM(" . PurchaseCostSql::gross('pi') . " * COALESCE(IF(cur.code = 'CZK', 1, pi.exchange_rate), 1)) AS total_czk
               FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $sid) . "
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.vendor_id = ?
                AND pi.supplier_id = ?
                AND pi.status NOT IN ('draft', 'cancelled')
                AND NOT (COALESCE(pi.document_kind, '') = 'advance'
                         AND (pi.status = 'paid'
                              OR " . AdvanceSettledSql::purchase('pi') . "))
                AND COALESCE(pi.document_kind, '') <> 'tax_document'
                AND pi.issue_date >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH)
              GROUP BY month, cur.code
              ORDER BY month"
        );
        $stmtCM->execute([$id, $sid]);
        $client['costs_by_month'] = array_map(
            fn (array $r) => [
                'month'     => $r['month'],
                'currency'  => $r['currency'],
                'total'     => (float) $r['total'],
                'total_czk' => (float) $r['total_czk'],
            ],
            $stmtCM->fetchAll(\PDO::FETCH_ASSOC)
        );

        $stmtCY = $pdo->prepare(
            "SELECT YEAR(pi.issue_date) AS year,
                    cur.code AS currency,
                    SUM(" . PurchaseCostSql::gross('pi') . ") AS total,
                    SUM(" . PurchaseCostSql::gross('pi') . " * COALESCE(IF(cur.code = 'CZK', 1, pi.exchange_rate), 1)) AS total_czk,
                    COUNT(*) AS count
               FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $sid) . "
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.vendor_id = ?
                AND pi.supplier_id = ?
                AND pi.status NOT IN ('draft', 'cancelled')
                AND NOT (COALESCE(pi.document_kind, '') = 'advance'
                         AND (pi.status = 'paid'
                              OR " . AdvanceSettledSql::purchase('pi') . "))
                AND COALESCE(pi.document_kind, '') <> 'tax_document'
              GROUP BY year, cur.code
              ORDER BY year DESC"
        );
        $stmtCY->execute([$id, $sid]);
        $client['costs_by_year'] = array_map(
            fn (array $r) => [
                'year'      => (int) $r['year'],
                'currency'  => $r['currency'],
                'total'     => (float) $r['total'],
                'total_czk' => (float) $r['total_czk'],
                'count'     => (int) $r['count'],
            ],
            $stmtCY->fetchAll(\PDO::FETCH_ASSOC)
        );

        $client['unpaid_summary'] = array_map(
            fn (array $r) => [
                'currency'           => $r['currency'],
                'unpaid_total'       => (float) $r['unpaid_total'],
                'unpaid_total_czk'   => (float) $r['unpaid_total_czk'],
                'unpaid_count'       => (int) $r['unpaid_count'],
                'overdue_total'      => (float) $r['overdue_total'],
                'overdue_total_czk'  => (float) $r['overdue_total_czk'],
                'overdue_count'      => (int) $r['overdue_count'],
            ],
            $stmtU->fetchAll(\PDO::FETCH_ASSOC)
        );

        return Json::ok($response, $client);
    }
}
