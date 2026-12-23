<?php
declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Procurement\ProcurementApproval;
use MyInvoice\Service\Procurement\ProcurementDocuments;
use MyInvoice\Service\Procurement\ProcurementException;
use MyInvoice\Service\Procurement\ProcurementReport;
use MyInvoice\Service\Procurement\ProcurementSettings;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProcurementAction
{
    public function __construct(
        private readonly Connection $db,
        private readonly ProcurementSettings $settings,
        private readonly ProcurementDocuments $documents,
        private readonly ProcurementReport $report,
        private readonly ProcurementApproval $approval,
    ) {}

    public function handle(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response);
        $sid = SupplierGuard::currentId($request);
        $actor = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER)['id'] ?? 0);
        if (!$sid || !$actor || RequestAuthorization::isClientType($request)) {
            return Json::error($response,'forbidden_permission','Nákupy jsou dostupné jen interním uživatelům firmy.',403);
        }
        $op = basename($request->getUri()->getPath());
        $id = (int) ($args['id'] ?? 0);
        $read = in_array($request->getMethod(),['GET','HEAD'],true);
        $q = $request->getQueryParams();
        $body = (array) $request->getParsedBody();
        $canManage = RequestAuthorization::allows($request,'settings.company.write',AccessLevel::WRITE);
        $canWrite = RequestAuthorization::allows($request,'purchase_invoices',AccessLevel::WRITE);
        $canRead = RequestAuthorization::allows($request,'purchase_invoices',AccessLevel::READ);
        $canApprove = RequestAuthorization::allows($request,'purchase_invoices.approve',AccessLevel::READ);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        try {
            if ($own) $pdo->beginTransaction();
            $config = $this->settings->get($sid,!$read);
            $result = match (true) {
                $op==='settings' && $read && ($canRead || $canManage || $canApprove) => $config+['can_manage'=>$canManage],
                $op==='settings' && !$read && $canManage => $this->settings->save($sid,$actor,$body)+['can_manage'=>true],
                !$config['enabled'] => throw new ProcurementException('not_found','Řízený nákup není zapnutý.',404),
                $op==='lookups' && $canRead => $this->documents->lookups($sid)+['can_write'=>$canWrite,'can_manage'=>$canManage],
                $op==='tasks' && $canApprove => $this->approval->tasks($sid,$actor,max(1,min(100,(int)($q['limit'] ?? 50))),max(0,(int)($q['offset'] ?? 0))),
                $op==='budgets' && $read && $canRead && $config['budget_enabled'] => ['items'=>$this->report->budgets($sid,(int)($q['year'] ?? date('Y')))],
                $op==='budgets' && !$read && $canManage && $config['budget_enabled'] => ['items'=>$this->report->budgets($sid,$this->documents->saveBudget($sid,$actor,$body))],
                $op==='report' && $canRead && match ($q['view'] ?? '') {
                    'forecast'=>$config['forecast_enabled'], 'alerts'=>$config['alerts_enabled'], default=>true,
                } => $this->report->report($sid,$q,($q['format'] ?? '')==='csv'),
                $op==='documents' && $read && $canRead => $this->documents->listing($sid,$q),
                isset($args['stockId']) && $canWrite && RequestAuthorization::allows($request,'stock.orders.write',AccessLevel::WRITE)
                    => ['id'=>$this->documents->fromStock($sid,(int)$args['stockId'],$actor,$config)],
                $id && $read && ($canRead || ($canApprove && $this->approval->hasTask($sid,$id,$actor))) => $this->documents->detail($sid,$id),
                !$read && ($op==='documents' || ($id && ctype_digit($op))) && $canWrite =>
                    $this->documents->detail($sid,$this->documents->save($sid,$id,$actor,$body,$config)),
                $id && !$read && ($op==='decide' ? $canApprove : $canWrite) =>
                    $this->documents->transition($sid,$id,$actor,$op,$body,$config),
                default=>throw new ProcurementException('forbidden_permission','Pro tuto akci nemáte oprávnění.',403),
            };
            if ($own) $pdo->commit();
            if ($op==='report' && ($q['format'] ?? '')==='csv') return $this->csv($response,$result['items']);
            return Json::ok($response,$result);
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof ProcurementException || $e instanceof PurchaseApprovalException) return Json::error($response,$e->errorCode,$e->getMessage(),$e->httpStatus);
            if ($e instanceof \PDOException && ($e->errorInfo[1] ?? null)===1062) return Json::error($response,'duplicate','Záznam již existuje. Obnovte seznam a ověřte číslo dokladu.',409);
            throw $e;
        }
    }

    private function csv(Response $response, array $rows): Response
    {
        $fp = fopen('php://temp','w+');
        fwrite($fp,"\xEF\xBB\xBF");
        fputcsv($fp,['Číslo','Název','Dodavatel','Žadatel','Položka','Termín platby','Objednáno bez DPH (Kč)','Fakturováno bez DPH (Kč)','Zbývá bez DPH (Kč)','Výhled s DPH (Kč)'],';','"','');
        foreach ($rows as $row) {
            $cells = [];
            foreach (['number','title','vendor_name','requester_name','description','due_date'] as $name) {
                $text = (string) $row[$name];
                $cells[] = preg_match('/^\s*[=+@-]/u',$text) ? "'".$text : $text;
            }
            foreach (['ordered_czk','billed_czk','remaining_czk','forecast_czk'] as $name) $cells[] = str_replace('.',',',(string)$row[$name]);
            fputcsv($fp,$cells,';','"','');
        }
        rewind($fp);
        $response->getBody()->write(stream_get_contents($fp));
        fclose($fp);
        return $response->withHeader('Content-Type','text/csv; charset=utf-8')->withHeader('Content-Disposition','attachment; filename="nakupy.csv"')->withHeader('Cache-Control','no-store');
    }
}
