<?php
declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class ProcurementReport
{
    public function __construct(private readonly Connection $db) {}

    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private const PERIOD = "IF(d.contract_type IN ('recurring','milestone'),COALESCE(l.due_date,d.document_date),d.document_date)";

    private static function invoiceParts(): string
    {
        return "WITH company AS (SELECT ? AS sid), parts AS (
            SELECT a.line_id,a.quantity,a.net_amount,a.gross_amount,pi.id,pi.vendor_invoice_number AS number
              FROM procurement_allocations a
              JOIN purchase_invoices pi ON pi.supplier_id=a.supplier_id AND pi.id=a.purchase_invoice_id
             WHERE a.supplier_id=(SELECT sid FROM company) AND pi.status IN ('received','booked','paid') AND a.consumed_at IS NOT NULL
            UNION ALL
            SELECT l.id,i.quantity,i.total_without_vat,i.total_with_vat,pi.id,pi.vendor_invoice_number
              FROM procurement_lines l
              JOIN procurement_documents d ON d.id=l.document_id AND d.supplier_id=l.supplier_id
              JOIN purchase_invoice_items i ON i.purchase_order_line_id=l.purchase_order_line_id
              JOIN purchase_invoices pi ON pi.id=i.purchase_invoice_id AND pi.supplier_id=l.supplier_id
             WHERE l.supplier_id=(SELECT sid FROM company) AND pi.status IN ('received','booked','paid')
               AND pi.vendor_id=d.vendor_id AND pi.currency_id=d.currency_id AND pi.document_kind IN ('invoice','receipt')
               AND i.quantity>0 AND i.total_without_vat>0 AND NOT EXISTS (
                   SELECT 1 FROM procurement_allocations a WHERE a.supplier_id=l.supplier_id AND a.purchase_invoice_item_id=i.id)
        ) ";
    }

    private static function sources(string $where): string
    {
        $period = self::PERIOD;
        $share = "IF(po.state='closed',LEAST(1,GREATEST(0,COALESCE(pol.qty_confirmed,pol.qty_ordered)-pol.qty_cancelled)/l.quantity),1)";
        return self::invoiceParts().", billed AS (
            SELECT line_id, SUM(quantity) AS qty, SUM(net_amount) AS net, SUM(gross_amount) AS gross
              FROM parts GROUP BY line_id
        ), facts AS (
            SELECT d.id AS document_id,$period AS budget_date,d.supplier_id,d.vendor_id,d.parent_id,d.total_net,l.closed_at,l.stock_item_id,l.purchase_order_line_id,
                   COALESCE(b.qty,0) billed_qty, d.status,d.number,d.title,d.kind,d.contract_type,d.document_date,d.valid_until,
                   d.currency_id,d.exchange_rate,c.code AS currency,l.id AS line_id,l.description,l.due_date,l.delivery_date,l.dimension_ids,
                   COALESCE(NULLIF(v.company_name,''), CONCAT_WS(' ',v.first_name,v.last_name)) AS vendor_name,
                   COALESCE(NULLIF(u.name,''),u.email) AS requester_name,
                   IF(l.closed_at IS NULL AND d.status='approved',GREATEST(0,ROUND(l.net_amount*$share,2)-COALESCE(b.net,0)),0) AS remaining_amount,
                   COALESCE(b.net,0) AS billed_amount, ROUND(l.net_amount*d.exchange_rate,2) AS ordered_czk,
                   ROUND(COALESCE(b.net,0)*d.exchange_rate,2) AS billed_czk,
                   IF(l.closed_at IS NULL AND d.status='approved',ROUND(GREATEST(0,ROUND(l.net_amount*$share,2)-COALESCE(b.net,0))*d.exchange_rate,2),0) AS remaining_czk,
                   IF(l.closed_at IS NULL AND d.status='approved' AND d.contract_type<>'framework',GREATEST(0,ROUND(l.gross_amount*$share,2)-COALESCE(b.gross,0)),0) AS forecast_amount,
                   IF(l.closed_at IS NULL AND d.status='approved' AND d.contract_type<>'framework',ROUND(GREATEST(0,ROUND(l.gross_amount*$share,2)-COALESCE(b.gross,0))*d.exchange_rate,2),0) AS forecast_czk
              FROM procurement_documents d
              JOIN procurement_lines l ON l.supplier_id=d.supplier_id AND l.document_id=d.id
              JOIN currencies c ON c.supplier_id=d.supplier_id AND c.id=d.currency_id
              JOIN clients v ON v.supplier_id=d.supplier_id AND v.id=d.vendor_id
              JOIN users u ON u.id=l.requester_id
              LEFT JOIN purchase_order_lines pol ON pol.supplier_id=d.supplier_id AND pol.id=l.purchase_order_line_id AND pol.order_id=d.purchase_order_id
              LEFT JOIN purchase_orders po ON po.supplier_id=d.supplier_id AND po.id=d.purchase_order_id
              LEFT JOIN billed b ON b.line_id=l.id
             WHERE d.supplier_id=? AND $where
        ) ";
    }

    private static function receiptChecks(): string
    {
        return ", drafts AS (
            SELECT a.line_id,i.id,i.vendor_invoice_number AS number,SUM(a.net_amount) AS net_amount,
                   SUM(COALESCE(a.quantity,0)) AS qty, MAX(a.confirmed_at IS NULL) AS unconfirmed
              FROM procurement_allocations a
              JOIN purchase_invoices i ON i.id=a.purchase_invoice_id AND i.supplier_id=a.supplier_id
             WHERE a.supplier_id=(SELECT sid FROM company) AND i.status='draft'
             GROUP BY a.line_id,i.id,i.vendor_invoice_number
        ), missing_receipt AS (
            SELECT a.line_id,a.id,a.number,a.net_amount FROM drafts a JOIN facts f ON f.line_id=a.line_id
             WHERE (f.stock_item_id IS NULL AND a.unconfirmed)
                OR (f.stock_item_id IS NOT NULL AND f.billed_qty+a.qty > COALESCE((
                     SELECT SUM(IF(sd.doc_type='receipt',sl.qty,-sl.qty))
                     FROM stock_document_lines sl JOIN stock_documents sd ON sd.supplier_id=sl.supplier_id AND sd.id=sl.document_id
                     WHERE sl.supplier_id=f.supplier_id AND sl.purchase_order_line_id=f.purchase_order_line_id
                       AND sd.status IN ('posted','reversed')),0))
        ) ";
    }

    private static function exceptions(): string
    {
        return "WHEN EXISTS (SELECT 1 FROM missing_receipt m WHERE m.line_id=facts.line_id)
            THEN 'invoice_before_receipt'
            WHEN kind='order' AND forecast_czk>0 AND document_date>=CURDATE()-INTERVAL 30 DAY AND EXISTS (
              SELECT 1 FROM purchase_approval_workflow_settings w
              JOIN JSON_TABLE(w.configuration, '$.rules[*]' COLUMNS(
                   threshold_value DECIMAL(18,2) PATH '$.min_amount_czk',
                   rule_kind VARCHAR(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.document_kind', vendor BIGINT PATH '$.vendor_id',
                   dim BIGINT PATH '$.dimension_value_id', typ BIGINT PATH '$.dimension_type_id')) r
              JOIN procurement_documents prior ON prior.supplier_id=w.supplier_id AND prior.vendor_id=facts.vendor_id
               AND prior.id<>facts.document_id AND prior.kind='order' AND prior.status IN ('approved','closed')
               AND prior.document_date BETWEEN facts.document_date-INTERVAL 30 DAY AND facts.document_date
             WHERE w.supplier_id=facts.supplier_id AND (r.rule_kind IS NULL OR r.rule_kind='order')
               AND (r.vendor IS NULL OR r.vendor=facts.vendor_id) AND r.dim IS NULL AND r.typ IS NULL
               AND facts.total_net*facts.exchange_rate >= r.threshold_value*0.9 AND facts.total_net*facts.exchange_rate < r.threshold_value
               AND prior.total_net*prior.exchange_rate >= r.threshold_value*0.9 AND prior.total_net*prior.exchange_rate < r.threshold_value)
            THEN 'repeated_below_limit'";
    }

    public function report(int $sid, array $q, bool $export = false): array
    {
        $view = $q['view'] ?? 'balances';
        if (!in_array($view, ['balances','alerts','forecast'], true)) throw new ProcurementException('bad_view','Zvolte platný přehled.');
        $where = [$view === 'alerts' ? "d.status IN ('approved','pending')" : "d.status IN ('approved','closed') AND d.contract_type <> 'framework'"];
        $params = [$sid,$sid];
        foreach (['vendor_id'=>'d.vendor_id','requester_id'=>'l.requester_id','document_id'=>'d.id'] as $name=>$column) {
            if ((int) ($q[$name] ?? 0) > 0) {
                $where[] = "$column=?";
                $params[] = (int) $q[$name];
            }
        }
        if (!empty($q['dimension_id'])) {
            $where[] = 'JSON_CONTAINS(l.dimension_ids,?)';
            $params[] = (string) (int) $q['dimension_id'];
        }
        if (trim((string) ($q['q'] ?? '')) !== '') {
            $where[] = "(d.number LIKE ? OR d.title LIKE ? OR l.description LIKE ? OR v.company_name LIKE ?)";
            array_push($params, ...array_fill(0,4,'%'.trim($q['q']).'%'));
        }
        foreach (['from'=>'>=','to'=>'<='] as $key=>$op) {
            if (empty($q[$key])) continue;
            $where[] = ($view === 'forecast' ? 'l.due_date' : 'd.document_date')." $op ?";
            $params[] = ProcurementDocuments::date($q[$key]);
        }
        $alerts = $view === 'alerts' ? self::exceptions() : '';
        $sources = self::sources(implode(' AND ', $where)).($view === 'alerts' ? self::receiptChecks() : '');
        $sql = $sources.", notices AS (
            SELECT facts.*, CASE
                WHEN status='pending' THEN 'pending_approval'
                WHEN status<>'approved' THEN NULL
                WHEN closed_at IS NOT NULL THEN NULL
                $alerts
                WHEN kind='contract' AND valid_until<=DATE_ADD(CURDATE(), INTERVAL 30 DAY) THEN 'expiring_contract'
                WHEN forecast_czk<=0 THEN NULL
                WHEN due_date < CURDATE() THEN 'overdue_payment_plan'
                WHEN delivery_date < CURDATE() THEN 'delivery_due'
                WHEN due_date IS NULL THEN 'missing_due_date'
                WHEN billed_czk=0 AND document_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY) THEN 'unused_balance'
                END AS alert FROM facts
        ) ";
        $filter = match ($view) {
            'forecast' => 'forecast_czk>0', 'alerts' => 'alert IS NOT NULL', default => '1=1',
        };
        $limit = $export ? 10000 : max(1,min(200,(int) ($q['limit'] ?? 50)));
        $offset = $export ? 0 : max(0,(int) ($q['offset'] ?? 0));
        $sums = $this->rows($sql."SELECT COUNT(*) AS n, COALESCE(SUM(ordered_czk),0) ordered_czk,
            COALESCE(SUM(billed_czk),0) billed_czk, COALESCE(SUM(remaining_czk),0) remaining_czk,
            COALESCE(SUM(forecast_czk),0) forecast_czk,COALESCE(SUM(IF(due_date IS NULL,forecast_czk,0)),0) forecast_unscheduled_czk FROM notices WHERE $filter", $params)[0];
        $total = (int) $sums['n'];
        unset($sums['n']);
        if ($export && $total > $limit) throw new ProcurementException('too_many_lines','Upřesněte filtr pro export nejvýše 10 000 položek.');
        $items = $this->rows($sql."SELECT * FROM notices WHERE $filter ORDER BY due_date IS NULL,due_date,document_id,line_id LIMIT $limit OFFSET $offset", $params);
        $linked = [];
        if ($items && !$export) {
            $placeholders = implode(',',array_fill(0,count($items),'?'));
            $invoices = $this->rows(self::invoiceParts()."SELECT line_id,id,number,SUM(net_amount) net_amount
                   FROM parts WHERE line_id IN ($placeholders) GROUP BY line_id,id,number", [$sid,...array_column($items,'line_id')]);
            foreach ($invoices as $i) $linked[$i['line_id']][] = $i;
            if ($view === 'alerts') {
                $missing = array_column(array_filter($items, static fn(array $row): bool => $row['alert']==='invoice_before_receipt'),'line_id');
                if ($missing) {
                    foreach ($missing as $line) $linked[$line] = [];
                    $marks = implode(',',array_fill(0,count($missing),'?'));
                    $drafts = $this->rows($sources."SELECT * FROM missing_receipt WHERE line_id IN ($marks)", [...$params,...$missing]);
                    foreach ($drafts as $i) $linked[$i['line_id']][] = $i;
                }
            }
        }
        foreach ($items as &$row) {
            $row['dimension_ids'] = json_decode($row['dimension_ids'],true,flags: JSON_THROW_ON_ERROR);
            $row['invoices'] = $linked[$row['line_id']] ?? [];
        }
        return ['items'=>$items,'total'=>$total,'totals'=>$sums];
    }

    public function forecast(int $sid, string $from, string $to, string $currency): array
    {
        if (!$this->rows("SELECT 1 FROM procurement_settings s
            JOIN purchase_approval_workflow_settings w ON w.supplier_id=s.supplier_id
            WHERE s.supplier_id=? AND s.enabled AND s.forecast_enabled AND w.enabled
            AND JSON_VALUE(w.configuration,'$.managed')=1",[$sid])) return [];
        $where = "d.status='approved' AND d.contract_type<>'framework' AND l.due_date BETWEEN ? AND ? AND c.code=?";
        return $this->rows(self::sources($where)." SELECT due_date,SUM(forecast_amount) amount FROM facts GROUP BY due_date HAVING SUM(forecast_amount)>0", [$sid,$sid,$from,$to,$currency]);
    }

    public function frameworkUsed(int $sid, int $parent): string
    {
        $row = $this->rows(self::sources("d.parent_id=? AND d.status IN ('approved','closed')")
            ."SELECT COALESCE(SUM(remaining_amount+billed_amount),0) AS used FROM facts",[$sid,$sid,$parent])[0];
        return (string)$row['used'];
    }

    public function budgets(int $sid, int $year, ?int $documentId = null): array
    {
        if ($documentId === null && ($year<1900 || $year>9998)) throw new ProcurementException('bad_year','Neplatný rok rozpočtu.');
        $period = self::PERIOD;
        $where = "d.status IN ('approved','closed') AND d.contract_type <> 'framework'";
        if ($documentId===null) {
            $sql = self::sources("$where AND $period>=? AND $period<?");
            $params = [$sid,$sid,"$year-01-01",($year+1).'-01-01',$sid,"$year-01","$year-12"];
            $filter = 'b.period BETWEEN ? AND ?';
        } else {
            $sql = self::sources($where);
            $params = [$sid,$sid,$sid,$documentId];
            $filter = "EXISTS (SELECT 1 FROM facts x WHERE x.document_id=? AND DATE_FORMAT(x.budget_date,'%Y-%m')=b.period
                AND (b.dimension_id=0 OR JSON_CONTAINS(x.dimension_ids,CAST(b.dimension_id AS CHAR))))";
        }
        return $this->rows($sql."SELECT b.id,NULLIF(b.dimension_id,0) dimension_id,b.period,b.limit_czk,b.revision,b.owner_id,MAX(COALESCE(NULLIF(o.name,''),o.email)) owner_name,
                        COALESCE(SUM(f.remaining_czk),0) reserved_czk,COALESCE(SUM(f.billed_czk),0) spent_czk,
                        b.limit_czk-COALESCE(SUM(f.remaining_czk+f.billed_czk),0) available_czk
                   FROM procurement_budgets b LEFT JOIN users o ON o.id=b.owner_id LEFT JOIN facts f ON DATE_FORMAT(f.budget_date,'%Y-%m')=b.period
                    AND (b.dimension_id=0 OR JSON_CONTAINS(f.dimension_ids,CAST(b.dimension_id AS CHAR)))
                  WHERE b.supplier_id=? AND $filter
                  GROUP BY b.id,b.dimension_id,b.period,b.limit_czk,b.revision,b.owner_id ORDER BY b.period,b.dimension_id",$params);
    }

    public function assertLimits(int $sid, array $doc, bool $budget): void
    {
        if ($doc['parent_id'] !== null && $doc['kind']==='order') {
            $parent = $this->rows("SELECT total_net FROM procurement_documents WHERE supplier_id=? AND id=? AND status='approved'
                AND contract_type='framework' AND vendor_id=? AND currency_id=? AND document_date <= ? AND (valid_until IS NULL OR valid_until >= ?) FOR UPDATE",
                [$sid,$doc['parent_id'],$doc['vendor_id'],$doc['currency_id'],$doc['document_date'],$doc['document_date']]);
            $used = $this->frameworkUsed($sid,(int)$doc['parent_id']);
            if (!$parent || bccomp($used, (string) $parent[0]['total_net'], 2)>0) {
                throw new ProcurementException('framework_exceeded','Rámcová smlouva není platná nebo by došlo k překročení limitu.',409);
            }
        }
        if (!$budget || $doc['contract_type']==='framework') return;
        foreach ($this->budgets($sid,0,(int)$doc['id']) as $row) {
            if (bccomp($row['available_czk'],'0',2)<0) {
                throw new ProcurementException('budget_exceeded','Schválením by byl překročen rozpočet za '.$row['period'].'.',409);
            }
        }
    }
}
