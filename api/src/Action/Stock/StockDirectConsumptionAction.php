<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockAccountingMethod;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockDirectConsumptionAction
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly ActivityLogger $audit,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canAccessStockAccountingMethod($request, AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Přístup vyžaduje oprávnění ke skladu a účetnictví.', 403);
        }
        $supplier = SupplierGuard::currentId($request);
        $date = $request->getQueryParams()['date'] ?? null;
        if ($supplier <= 0 || !IsoDate::isValidOptional($date)) {
            return Json::error($response, 'stock_direct_consumption_invalid', 'Zkontrolujte firmu a datum.', 422);
        }
        $pdo = $this->db->pdo();
        $enabled = StockAccountingFeatures::enabled($pdo, $supplier, 'consumption');
        if (!$enabled || ($date !== null && !StockAccountingMethod::isA($pdo, $supplier, $date))) {
            return Json::ok($response, ['rules' => []]);
        }
        $query = $pdo->prepare("SELECT r.id,r.stock_item_id,i.name,i.sku,r.starts_on,r.ends_on,r.policy_ref,r.reason,r.approved_at
            FROM stock_direct_consumption_rules r JOIN stock_items i ON i.id=r.stock_item_id AND i.supplier_id=r.supplier_id
            WHERE r.supplier_id=? AND (? IS NULL OR (? BETWEEN r.starts_on AND r.ends_on AND i.item_type='material'))
            ORDER BY r.starts_on DESC,r.id DESC");
        $query->execute([$supplier, $date, $date]);
        return Json::ok($response, ['rules' => $query->fetchAll(\PDO::FETCH_ASSOC)]);
    }

    public function approve(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canAccessStockAccountingMethod($request, AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Schválení vyžaduje právo měnit nastavení firmy, sklad a účetnictví.', 403);
        }
        $supplier = SupplierGuard::currentId($request);
        $input = (array) $request->getParsedBody();
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $actor = (int) ($user['id'] ?? 0);
        $item = $input['stock_item_id'] ?? null;
        $starts = $input['starts_on'] ?? '';
        $ends = $input['ends_on'] ?? '';
        $policy = is_string($input['policy_ref'] ?? null) ? trim($input['policy_ref']) : '';
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($supplier <= 0 || $actor <= 0 || !is_int($item) || $item <= 0 || !is_string($starts) || !is_string($ends)
            || !IsoDate::isValid($starts) || !IsoDate::isValid($ends) || $starts > $ends
            || $policy === '' || mb_strlen($policy) > 255 || $reason === '' || mb_strlen($reason) > 1000) {
            return Json::error($response, 'stock_direct_consumption_invalid', 'Zkontrolujte materiál, účinnost, důvod a směrnici.', 422);
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->periods->fiscalCalendarSnapshot($supplier, true);
            $lock = $pdo->prepare('SELECT id FROM supplier WHERE id=? FOR UPDATE');
            $lock->execute([$supplier]);
            $lock->fetchColumn();
            $period = $this->periods->findForDateForUpdate($supplier, $starts);
            $check = $pdo->prepare("SELECT id FROM stock_items WHERE supplier_id=? AND id=? AND item_type='material' LOCK IN SHARE MODE");
            $check->execute([$supplier, $item]);
            $change = $pdo->prepare("SELECT id FROM stock_accounting_methods WHERE supplier_id=? AND method='B' AND starts_on>? AND starts_on<=? LIMIT 1 LOCK IN SHARE MODE");
            $change->execute([$supplier, $starts, $ends]);
            if ($period === null || $period['status'] !== 'open' || $period['approved_at'] !== null
                || !StockAccountingFeatures::enabled($pdo, $supplier, 'consumption')
                || !StockAccountingMethod::isA($pdo, $supplier, $starts, true)
                || $change->fetchColumn() !== false || $check->fetchColumn() === false) {
                $pdo->rollBack();
                return Json::error($response, 'stock_direct_consumption_unavailable', 'Pravidlo vyžaduje kartu materiálu a způsob A po celou dobu účinnosti. Začátek musí být v otevřeném období.', 409);
            }
            $overlap = $pdo->prepare('SELECT id,starts_on,ends_on,policy_ref,reason FROM stock_direct_consumption_rules
                WHERE supplier_id=? AND stock_item_id=? AND starts_on<=? AND ends_on>=? FOR UPDATE');
            $overlap->execute([$supplier, $item, $ends, $starts]);
            $previous = $overlap->fetch(\PDO::FETCH_ASSOC);
            if ($previous) {
                $pdo->rollBack();
                if ($previous['starts_on'] === $starts && $previous['ends_on'] === $ends && $previous['policy_ref'] === $policy && $previous['reason'] === $reason) {
                    return Json::ok($response, ['id' => (int) $previous['id']]);
                }
                return Json::error($response, 'stock_direct_consumption_overlap', 'Účinnost se překrývá s již schváleným pravidlem.', 409);
            }
            $pdo->prepare('INSERT INTO stock_direct_consumption_rules (supplier_id,stock_item_id,starts_on,ends_on,policy_ref,reason,approved_by) VALUES (?,?,?,?,?,?,?)')
                ->execute([$supplier, $item, $starts, $ends, $policy, $reason, $actor]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('stock.direct_consumption.approved', $actor, 'stock_direct_consumption_rule', $id, ['stock_item_id' => $item], supplierId: $supplier);
            $pdo->commit();
            return Json::ok($response, ['id' => $id]);
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
}
