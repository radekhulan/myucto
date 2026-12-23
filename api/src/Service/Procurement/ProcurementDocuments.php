<?php
declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseOrderRepository;
use PDO;

final class ProcurementDocuments
{
    private const SELECT = "SELECT d.*,c.code currency,COALESCE(NULLIF(u.name,''),u.email) requester_name,
        COALESCE(NULLIF(v.company_name,''),CONCAT_WS(' ',v.first_name,v.last_name)) vendor_name,
        COALESCE(NULLIF(author.name,''),author.email) created_by_name,
        COALESCE(NULLIF(buyer.name,''),buyer.email) buyer_name,
        p.number parent_number, po.order_number original_order_number, po.state stock_state
        FROM procurement_documents d
        JOIN currencies c ON c.supplier_id=d.supplier_id AND c.id=d.currency_id
        JOIN users u ON u.id=d.requester_id
        LEFT JOIN users author ON author.id=d.created_by
        LEFT JOIN users buyer ON buyer.id=d.buyer_id
        JOIN clients v ON v.supplier_id=d.supplier_id AND v.id=d.vendor_id
        LEFT JOIN procurement_documents p ON p.supplier_id=d.supplier_id AND p.id=d.parent_id
        LEFT JOIN purchase_orders po ON po.supplier_id=d.supplier_id AND po.id=d.purchase_order_id
        WHERE d.supplier_id=? ";

    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $flow,
        private readonly PurchaseOrderRepository $orders,
        private readonly ProcurementReport $report,
        private readonly ProcurementApproval $approval,
    ) {}

    private function query(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function get(int $sid, int $id, bool $lock = false): array
    {
        return $this->query(self::SELECT . ' AND d.id=?' . ($lock ? ' FOR UPDATE' : ''), [$sid,$id])->fetch(PDO::FETCH_ASSOC)
            ?: throw new ProcurementException('not_found','Nákup nebyl nalezen.',404);
    }

    public function lookups(int $sid): array
    {
        return [
            'users'=>array_values($this->flow->approvers($sid)),
            'dimensions'=>array_values($this->flow->dimensionValues($sid)),
            'currencies'=>$this->query('SELECT id,code FROM currencies WHERE supplier_id=? AND is_active=1 ORDER BY code',[$sid])->fetchAll(PDO::FETCH_ASSOC),
            'contracts'=>$this->query("SELECT id,number,title,vendor_id,currency_id FROM procurement_documents WHERE supplier_id=? AND status='approved' AND kind='contract' AND contract_type<>'framework' AND parent_id IS NULL ORDER BY id DESC LIMIT 1000",[$sid])->fetchAll(PDO::FETCH_ASSOC),
            'frameworks'=>$this->query("SELECT id,number,title,vendor_id,currency_id FROM procurement_documents WHERE supplier_id=? AND status='approved' AND contract_type='framework' ORDER BY id DESC LIMIT 1000",[$sid])->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function listing(int $sid, array $q): array
    {
        $where = '';
        $params = [$sid];
        foreach (['kind','status','vendor_id','purchase_order_id'] as $name) {
            if (empty($q[$name])) continue;
            $where .= " AND d.$name=?";
            $params[] = $q[$name];
        }
        if (!empty($q['dimension_id'])) {
            $where .= ' AND EXISTS (SELECT 1 FROM procurement_lines l WHERE l.supplier_id=d.supplier_id AND l.document_id=d.id AND JSON_CONTAINS(l.dimension_ids,?))';
            $params[] = (string) (int) $q['dimension_id'];
        }
        if (trim((string) ($q['q'] ?? '')) !== '') {
            $where .= " AND (d.number LIKE ? OR d.title LIKE ? OR v.company_name LIKE ? OR po.order_number LIKE ?)";
            array_push($params,...array_fill(0,4,'%'.trim($q['q']).'%'));
        }
        $limit = max(1,min(200,(int) ($q['limit'] ?? 50)));
        $offset = max(0,(int) ($q['offset'] ?? 0));
        $sql = self::SELECT.$where;
        $total = (int) $this->query("SELECT COUNT(*) FROM ($sql) docs",$params)->fetchColumn();
        return ['total'=>$total,'items'=>$this->query("$sql ORDER BY d.id DESC LIMIT $limit OFFSET $offset",$params)->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function lines(int $sid, int $id): array
    {
        $rows = $this->query("SELECT l.*,COALESCE(NULLIF(u.name,''),u.email) requester_name FROM procurement_lines l
             JOIN users u ON u.id=l.requester_id WHERE l.supplier_id=? AND l.document_id=? ORDER BY l.line_no",[$sid,$id])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['dimension_ids'] = json_decode($row['dimension_ids'],true,flags: JSON_THROW_ON_ERROR);
        return $rows;
    }

    public function detail(int $sid, int $id): array
    {
        $doc = $this->get($sid,$id);
        $doc['lines'] = $this->lines($sid,$id);
        $doc['children'] = $doc['kind']==='contract' ? $this->query("SELECT id,number,title,status,total_net FROM procurement_documents
            WHERE supplier_id=? AND parent_id=? ORDER BY id DESC LIMIT 500",[$sid,$id])->fetchAll(PDO::FETCH_ASSOC) : [];
        $doc['history'] = $this->approval->history($sid,$id)['data'];
        $doc['changes'] = $this->query("SELECT a.revision,a.action,a.note,a.created_at,IF(a.action IN ('create','update'),a.snapshot,NULL) snapshot,COALESCE(NULLIF(u.name,''),u.email) actor_name
            FROM procurement_changes a LEFT JOIN users u ON u.id=a.actor_id WHERE a.supplier_id=? AND a.document_id=? ORDER BY a.id DESC LIMIT 100",[$sid,$id])->fetchAll(PDO::FETCH_ASSOC);
        $dimensions = $this->flow->dimensionValues($sid);
        foreach ($doc['lines'] as &$line) {
            $line['dimensions'] = array_values(array_intersect_key($dimensions,array_flip($line['dimension_ids'])));
        }
        foreach ($doc['changes'] as &$change) {
            if ($change['snapshot'] !== null) $change['snapshot'] = json_decode($change['snapshot'],true,flags: JSON_THROW_ON_ERROR);
        }
        if ($doc['contract_type']==='framework') {
            $doc['framework_used'] = $this->report->frameworkUsed($sid,$id);
            $doc['framework_available'] = bcsub((string)$doc['total_net'],$doc['framework_used'],2);
        }
        $unused = !$this->inUse($sid,$id);
        $editable = $doc['stock_state'] === null || $doc['stock_state'] === 'draft';
        $doc['can_edit'] = $editable && $unused && in_array($doc['status'],['draft','rejected'],true);
        $doc['can_amend'] = !array_filter(array_column($doc['lines'],'closed_at')) && $editable && $unused && $doc['status']==='approved';
        $doc['can_close'] = $doc['status']==='approved' && ($doc['stock_state']===null || in_array($doc['stock_state'],['closed','received'],true));
        $doc['can_cancel'] = $unused && $editable && !in_array($doc['status'],['cancelled','closed'],true);
        return $doc;
    }

    public static function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)$/D',$value,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) {
            throw new ProcurementException('bad_date','Zkontrolujte data nákupu a plnění.');
        }
        return $value;
    }

    private static function amount(mixed $input, int $scale, bool $zero = false): string
    {
        if (!is_scalar($input) || is_bool($input) || !preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D',(string)$input)
            || (!$zero && bccomp((string)$input,'0',$scale) <= 0)) throw new ProcurementException('bad_amount','Zkontrolujte kladné množství, cenu a kurz.');
        return (string)$input;
    }

    private static function text(mixed $input, int $max, bool $required=true): string
    {
        $text = is_string($input) ? trim($input) : '';
        if (($required && $text==='') || mb_strlen($text)>$max) throw new ProcurementException('bad_text','Doplňte povinné hodnoty a ověřte délku textu.');
        return $text;
    }

    private function inUse(int $sid,int $id): bool
    {
        return (bool) $this->query("SELECT 1 FROM procurement_allocations a
                  WHERE a.supplier_id=? AND a.document_id=? LIMIT 1",[$sid,$id])->fetchColumn()
            || (bool) $this->query("SELECT 1 FROM procurement_documents WHERE supplier_id=? AND parent_id=? AND status<>'cancelled' LIMIT 1",[$sid,$id])->fetchColumn();
    }

    private function version(int $sid,int $id,array $body): array
    {
        $doc = $this->get($sid,$id,true);
        if ((int)($body['revision'] ?? -1)!==(int)$doc['revision']) throw new ProcurementException('stale_document','Doklad se mezitím změnil. Obnovte stránku.',409);
        return $doc;
    }

    private function record(int $sid,int $id,int $actor,string $action,?string $note=null): void
    {
        $doc = $this->get($sid,$id);
        $doc['lines'] = $this->lines($sid,$id);
        $this->query('INSERT INTO procurement_changes(supplier_id,document_id,revision,actor_id,action,note,snapshot) VALUES (?,?,?,?,?,?,?)',
            [$sid,$id,$doc['revision'],$actor,$action,$note,json_encode($doc,JSON_THROW_ON_ERROR)]);
    }

    public function fromStock(int $sid,int $stockId,int $actor,array $settings): int
    {
        $order = $this->query("SELECT o.*,c.code currency FROM purchase_orders o JOIN currencies c ON c.supplier_id=o.supplier_id AND c.id=o.currency_id
            WHERE o.supplier_id=? AND o.id=? FOR UPDATE",[$sid,$stockId])->fetch(PDO::FETCH_ASSOC);
        if (!$order) throw new ProcurementException('not_found','Objednávka nebyla nalezena.',404);
        $existing = $this->query('SELECT id FROM procurement_documents WHERE supplier_id=? AND purchase_order_id=?',[$sid,$stockId])->fetchColumn();
        if ($existing) return (int)$existing;
        if ($order['state']!=='draft' || in_array($order['approval_status'],['pending','approved'],true)) throw new ProcurementException('stock_state','Převzít lze jen neschválený koncept objednávky.',409);
        $lines = $this->query("SELECT l.id purchase_order_line_id,l.stock_item_id,l.description,l.unit,l.qty_ordered quantity,l.unit_price,
            COALESCE(r.rate_percent,0) vat_rate,COALESCE(l.expected_date,?) delivery_date,'quantity' mode
            FROM purchase_order_lines l LEFT JOIN vat_rates r ON r.id=l.vat_rate_id WHERE l.supplier_id=? AND l.order_id=? ORDER BY l.line_no",
            [$order['expected_date'],$sid,$stockId])->fetchAll(PDO::FETCH_ASSOC);
        return $this->save($sid,0,$actor,[
            'kind'=>'order','title'=>$order['vendor_reference'] ?: 'Objednávka #'.$stockId,'vendor_id'=>$order['vendor_id'],
            'requester_id'=>$actor,'document_date'=>$order['order_date'],'currency_id'=>$order['currency_id'],
            'exchange_rate'=>$order['exchange_rate'],'lines'=>$lines,'note'=>$order['note'],
        ],$settings,$stockId);
    }

    public function save(int $sid,int $id,int $actor,array $body,array $settings,?int $stockId=null): int
    {
        $doc = $id ? $this->version($sid,$id,$body) : null;
        if ($doc && (!in_array($doc['status'],['draft','rejected'],true) || $this->inUse($sid,$id))) {
            throw new ProcurementException('not_editable','Upravovat lze pouze nepoužitý koncept.',409);
        }
        $kind = $doc['kind'] ?? ($body['kind'] ?? '');
        if (!in_array($kind,['order','contract'],true) || ($kind==='contract' && !$settings['contracts_enabled'])) {
            throw new ProcurementException('bad_kind','Zvolte povolený druh nákupu.');
        }
        $type = $kind==='contract' ? ($body['contract_type'] ?? 'fixed') : 'fixed';
        if (!in_array($type,['fixed','recurring','milestone','framework'],true)) throw new ProcurementException('bad_contract','Neplatný druh smlouvy.');
        $lines = $body['lines'] ?? [];
        if (!is_array($lines) || !array_is_list($lines) || !$lines || count($lines)>500) throw new ProcurementException('invalid_lines','Zadejte jednu až 500 položek.');
        if (!empty($doc['purchase_order_id'])) {
            $stockId = (int)$doc['purchase_order_id'];
            $original = $this->lines($sid,$id);
            if (count($original)!==count($lines)) throw new ProcurementException('stock_changed','Řádky skladové objednávky nelze měnit.');
            foreach ($original as $i=>$source) {
                if ((int)$source['purchase_order_line_id'] !== (int)($lines[$i]['purchase_order_line_id'] ?? 0)) throw new ProcurementException('stock_changed','Změnilo se pořadí položek.');
                $lines[$i] = array_replace($lines[$i],array_intersect_key($source,array_flip(['quantity','unit_price','unit','description','vat_rate','stock_item_id','purchase_order_line_id','mode'])));
            }
            $body = array_replace($body,array_intersect_key($doc,array_flip(['number','vendor_id','currency_id','exchange_rate','document_date'])));
        }
        $vendor = (int)($body['vendor_id'] ?? 0);
        $cid = (int)($body['currency_id'] ?? 0);
        $requester = (int)($body['requester_id'] ?? 0);
        $buyer = (int)($body['buyer_id'] ?? $doc['buyer_id'] ?? $actor);
        $valid = $this->flow->approvers($sid);
        if (!isset($valid[$buyer]) && $buyer!==$actor && $buyer!==(int)($doc['buyer_id'] ?? 0)) throw new ProcurementException('bad_buyer','Zvolte nákupčího této firmy.');
        $dimensions = $this->flow->dimensionValues($sid);
        $currency = $this->query('SELECT code FROM currencies WHERE supplier_id=? AND id=? AND is_active=1',[$sid,$cid])->fetchColumn();
        if (!$currency || !$this->flow->vendorIds($sid,[$vendor]) || !isset($valid[$requester])) {
            throw new ProcurementException('bad_party','Vyberte platného dodavatele, žadatele a měnu této firmy.');
        }
        $rate = $currency==='CZK' ? '1' : self::amount($body['exchange_rate'] ?? null,8);
        $date = self::date($body['document_date'] ?? null);
        $until = empty($body['valid_until']) ? null : self::date($body['valid_until']);
        if ($until && $until < $date) throw new ProcurementException('contract_dates','Konec platnosti předchází datu dokladu.');
        $parent = empty($body['parent_id']) ? null : (int)$body['parent_id'];
        if ($parent!==null) {
            $source = $this->query("SELECT contract_type, document_date FROM procurement_documents
                WHERE supplier_id=? AND id=? AND vendor_id=? AND currency_id=? AND kind='contract' AND parent_id IS NULL AND status='approved' FOR UPDATE",
                [$sid,$parent,$vendor,$cid])->fetch(PDO::FETCH_ASSOC);
            if (!$settings['contracts_enabled'] || !$source || $parent===$id || $type==='framework' || $date<$source['document_date']
                || ($kind==='order')!==($source['contract_type']==='framework')) {
                throw new ProcurementException('bad_framework','Zkontrolujte druh smlouvy, její platnost, dodavatele a měnu.');
            }
        }
        $number = self::text($body['number'] ?? '',80,false);
        if ($number==='') $number = $doc['number'] ?? (($kind==='order'?'OBJ':'SML').'-'.substr($date,0,4).'-'.strtoupper(bin2hex(random_bytes(4))));
        $net = $gross = '0';
        $params = [];
        foreach ($lines as $index=>$line) {
            if (!is_array($line)) throw new ProcurementException('invalid_line','Neplatná položka.');
            $qty = self::amount($line['quantity'] ?? null,4);
            $price = self::amount($line['unit_price'] ?? null,6,true);
            $vat = self::amount($line['vat_rate'] ?? '0',2,true);
            $mode = $line['mode'] ?? 'amount';
            if (!in_array($mode,['quantity','amount'],true) || (float)$vat>100) throw new ProcurementException('bad_line','Zkontrolujte sazbu DPH a způsob čerpání.');
            $who = (int)($line['requester_id'] ?? $requester);
            if (!isset($valid[$who])) throw new ProcurementException('bad_requester','Na položce chybí oprávněný žadatel.');
            $ids = $line['dimension_ids'] ?? [];
            if (!is_array($ids)) throw new ProcurementException('bad_dimension','Neplatný seznam dimenzí.');
            $byType = [];
            foreach ($ids as $value) {
                $dim = $dimensions[(int)$value] ?? null;
                if (!$dim || isset($byType[$dim['type_id']])) throw new ProcurementException('bad_dimension','Uveďte nejvýše jednu platnou hodnotu každé dimenze na řádku.');
                $byType[$dim['type_id']] = (int)$value;
            }
            ksort($byType);
            $base = bcadd(bcmul($qty,$price,10),'0.005',2);
            $with = bcadd($base,bcadd(bcdiv(bcmul($base,$vat,4),'100',6),'0.005',2),2);
            $net = bcadd($net,$base,2);
            $gross = bcadd($gross,$with,2);
            if (bccomp($gross,'10000000000000',2)>=0) throw new ProcurementException('total_limit','Překročen maximální součet nákupu.');
            $params[] = [$sid,$index+1,self::text($line['description'] ?? '',500),self::text($line['unit'] ?? '',32,false),$qty,$price,$vat,$base,$with,$who,
                json_encode(array_values($byType),JSON_THROW_ON_ERROR),empty($line['due_date'])?null:self::date($line['due_date']),
                empty($line['delivery_date'])?null:self::date($line['delivery_date']),$stockId ? $line['stock_item_id'] : null,$stockId ? $line['purchase_order_line_id'] : null,$mode];
        }
        $url = self::text($body['attachment_url'] ?? '',1000,false);
        if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https'
            || parse_url($url,PHP_URL_USER)!==null)) throw new ProcurementException('bad_url','Odkaz na přílohu musí být platná HTTPS adresa bez přihlašovacích údajů.');
        $fields = 'kind=?,number=?,title=?,vendor_id=?,requester_id=?,buyer_id=?,currency_id=?,exchange_rate=?,document_date=?,valid_until=?,contract_type=?,parent_id=?,purchase_order_id=?,note=?,attachment_url=?,total_net=?,total_gross=?';
        $values = [$kind,$number,self::text($body['title'] ?? '',240),$vendor,$requester,$buyer,$cid,$rate,$date,$until,$type,$parent,$stockId,self::text($body['note'] ?? '',10000,false),$url ?: null,$net,$gross];
        if ($id) {
            $this->query("UPDATE procurement_documents SET $fields,status='draft',revision=revision+1 WHERE supplier_id=? AND id=?",[...$values,$sid,$id]);
            $this->query('DELETE FROM procurement_lines WHERE supplier_id=? AND document_id=?',[$sid,$id]);
        } else {
            $this->query("INSERT INTO procurement_documents SET $fields,supplier_id=?,created_by=?",[...$values,$sid,$actor]);
            $id = (int)$this->db->pdo()->lastInsertId();
        }
        foreach (array_chunk($params,100) as $chunk) {
            $data = [];
            foreach ($chunk as $line) array_push($data,$id,...$line);
            $this->query('INSERT INTO procurement_lines(document_id,supplier_id,line_no,description,unit,quantity,unit_price,vat_rate,net_amount,gross_amount,requester_id,dimension_ids,due_date,delivery_date,stock_item_id,purchase_order_line_id,mode) VALUES '.
                implode(',', array_fill(0,count($chunk),'(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')),$data);
        }
        $this->record($sid,$id,$actor,$doc?'update':'create');
        return $id;
    }

    public function transition(int $sid,int $id,int $actor,string $action,array $body,array $settings): array
    {
        $doc = $this->version($sid,$id,$body);
        $comment = self::text($body['comment'] ?? '',2000,false);
        $status = $doc['status'];
        if ($action==='close-line') {
            $lineId = (int)($body['line_id'] ?? 0);
            if ($status!=='approved' || $doc['purchase_order_id'] || $doc['contract_type']==='framework' || $comment==='') {
                throw new ProcurementException('state_conflict','Zadejte důvod ukončení schválené položky.',409);
            }
            $line = $this->query('SELECT line_no FROM procurement_lines WHERE supplier_id=? AND document_id=? AND id=? AND closed_at IS NULL FOR UPDATE',[$sid,$id,$lineId])->fetchColumn();
            if (!$line || $this->query("SELECT 1 FROM procurement_allocations a JOIN purchase_invoices i ON i.id=a.purchase_invoice_id AND i.supplier_id=a.supplier_id
                WHERE a.supplier_id=? AND a.line_id=? AND i.status='draft' LIMIT 1 FOR UPDATE",[$sid,$lineId])->fetchColumn()) {
                throw new ProcurementException('allocation_open','Ověřte stav položky a vyřešte případné přiřazené koncepty faktur.',409);
            }
            $this->query('UPDATE procurement_lines SET closed_at=NOW() WHERE supplier_id=? AND document_id=? AND id=?',[$sid,$id,$lineId]);
            $this->record($sid,$id,$actor,$action,"#".$line." ".$comment);
            return $this->detail($sid,$id);
        }
        if ($action==='preview') return $this->approval->preview($sid,$id,$actor);
        if ($action==='submit' || $action==='decide') {
            if ($doc['kind']==='contract' && !$settings['contracts_enabled']) throw new ProcurementException('disabled','Správa smluv je vypnutá.',409);
            if ($action==='submit') $this->approval->submit($sid,$id,$actor);
            else $this->approval->decide($sid,$id,(int) ($body['task_id'] ?? 0),$actor,(string) ($body['decision'] ?? ''),$comment);
            $new = $this->get($sid,$id,true);
            if ($new['status']==='approved' && $status!=='approved') {
                $this->report->assertLimits($sid,$new,$settings['budget_enabled']);
                if ($doc['purchase_order_id']) $this->orders->putApproval($sid,(int)$doc['purchase_order_id'],'approved',(int)$doc['created_by'],$actor,null);
            }
        } else {
            $stockEditable = !$doc['purchase_order_id'] || $doc['stock_state']==='draft';
            $next = match ($action) {
                'close' => $status==='approved' && (!$doc['purchase_order_id'] || in_array($doc['stock_state'],['closed','received'],true)) ? 'closed' : null,
                'cancel' => $stockEditable && !in_array($status,['cancelled','closed'],true) && !$this->inUse($sid,$id) ? 'cancelled' : null,
                'amend' => $status==='approved' && $stockEditable && !array_filter(array_column($this->lines($sid,$id),'closed_at')) && !$this->inUse($sid,$id) ? 'draft' : null,
                default => null,
            };
            if (!$next || !$comment) throw new ProcurementException('state_conflict','Zadejte důvod a ověřte, zda nákup nemá navazující plnění.',409);
            if ($next==='closed' && $doc['kind']==='contract' && $this->query("SELECT 1 FROM procurement_documents
                WHERE supplier_id=? AND parent_id=? AND status NOT IN ('closed','cancelled') LIMIT 1 FOR UPDATE",[$sid,$id])->fetchColumn()) {
                throw new ProcurementException('active_children','Nejdříve ukončete navázané objednávky a dodatky.',409);
            }
            if ($next==='closed' && $this->query("SELECT 1 FROM procurement_allocations a JOIN purchase_invoices i ON i.supplier_id=a.supplier_id AND i.id=a.purchase_invoice_id WHERE a.supplier_id=? AND a.document_id=? AND i.status='draft' LIMIT 1",[$sid,$id])->fetchColumn()) {
                throw new ProcurementException('allocation_open','Nejprve vyřešte přiřazené koncepty faktur.',409);
            }
            $this->query("UPDATE procurement_documents SET status=?,revision=revision+1,approved_at=IF(?='draft',NULL,approved_at),purchase_order_id=IF(?='cancelled',NULL,purchase_order_id) WHERE supplier_id=? AND id=?",[$next,$next,$next,$sid,$id]);
            if ($doc['purchase_order_id'] && $stockEditable) $this->orders->putApproval($sid,(int)$doc['purchase_order_id'],'none',null,null,null);
        }
        $this->record($sid,$id,$actor,$action,$comment);
        return $this->detail($sid,$id);
    }

    public function saveBudget(int $sid,int $actor,array $body): int
    {
        $period = (string) ($body['period'] ?? '');
        self::date($period.'-01');
        $dimension = (int) ($body['dimension_id'] ?? 0);
        if ($dimension && !isset($this->flow->dimensionValues($sid)[$dimension])) throw new ProcurementException('bad_dimension','Dimenze není aktivní.');
        $owner = empty($body['owner_id']) ? null : (int)$body['owner_id'];
        if ($owner!==null && !isset($this->flow->approvers($sid,[$owner])[$owner])) throw new ProcurementException('bad_owner','Vyberte odpovědnou osobu této firmy.');
        $limit = self::amount($body['limit_czk'] ?? null,2,true);
        $rev = (int)($body['revision'] ?? -1);
        $stmt = $rev===0
            ? $this->query('INSERT INTO procurement_budgets(owner_id,limit_czk,supplier_id,period,dimension_id) VALUES (?,?,?,?,?)',[$owner,$limit,$sid,$period,$dimension])
            : $this->query('UPDATE procurement_budgets SET owner_id=?,limit_czk=?,revision=revision+1 WHERE supplier_id=? AND period=? AND dimension_id=? AND revision=?',[$owner,$limit,$sid,$period,$dimension,$rev]);
        if ($stmt->rowCount()!==1) throw new ProcurementException('budget_changed','Obnovte rozpočty a změnu zopakujte.',409);
        $this->query("INSERT INTO procurement_changes(supplier_id,revision,actor_id,action,snapshot) VALUES (?,?,?,'budget',?)",
            [$sid,$rev+1,$actor,json_encode(compact('dimension','limit','period','owner'),JSON_THROW_ON_ERROR)]);
        return (int)$period;
    }
}
