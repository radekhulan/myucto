<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\AdvanceSettlementSync;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/purchase-invoices/{id}/link-advance  body: {advance_id, append?}
 *
 * `append: true` přidá zálohu k zálohám, které faktura už vyúčtovává
 * ({@see PurchaseAdvanceLinks}: vyúčtování víc záloh jednou fakturou).
 *
 * Propojí finální přijatou fakturu se zálohovou (advance), aby se náklad
 * nepočítal dvakrát (záloha + vyúčtovací faktura). Vazba se ukládá na finální
 * fakturu; spárovaná záloha pak vypadne z nákladů/CRM/daně z příjmů.
 *
 * Vrací aktualizovaný invoice payload (vč. linked_advance) a `_warnings` ve stejném
 * tvaru jako create/update — zejména `advance_has_tax_document`. Bez něj by uživatel,
 * který nejdřív založí vyúčtovací fakturu v plné výši a AŽ POTOM na ni naváže zálohu
 * s DDKP, varování o dvojím odpočtu DPH nikdy neviděl (create/update už proběhly).
 *
 * Zaúčtované faktuře doplní zúčtování uhrazené zálohy do zápisu. Nejde-li to (úhrada
 * v pozdějším období, ručně rozdělený zápis), vazba platí a odpověď nese `advance_settlement_stale`.
 */
final class LinkAdvancePurchaseInvoiceAction
{
    use GuardsDocumentLock;

    public function __construct(
        private readonly PurchaseInvoiceRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly DocumentLockService $locks,
        private readonly Connection $db,
        private readonly AdvanceSettlementSync $advanceSync,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return Json::error($response, 'invalid_id', 'Neplatné ID', 400);
        }
        $supplierId = SupplierGuard::currentId($request);
        $existing = $this->repo->find($id, $supplierId);
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404);
        }

        // Zámek dokladu (Epic F6): vazba na zálohu mění doklad.
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forPurchaseInvoice($existing), 'purchase_invoice', $id)) {
            return $deny;
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $advanceId = (int) ($body['advance_id'] ?? 0);
        if ($advanceId <= 0) {
            return Json::error($response, 'invalid_advance', 'Chybí advance_id.', 400);
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        // `append` přidá zálohu k už vyúčtovaným (faktura s víc zálohami). Bez něj zůstává
        // vazba jedinou zálohou; faktuře s víc zálohami by ostatní nahradila, proto ji odmítne.
        $append = filter_var($body['append'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $links = new PurchaseAdvanceLinks($this->db);
        // Zálohu, kterou vyúčtovává jiná faktura, čerpá tahle ze zbytku řádkem čerpání
        // (PurchaseAdvanceDraw); vazba hlavičkou je jen jedna na zálohu (uq_pi_advance_link).
        $shared = (new PurchaseAdvanceDraw($this->db))->isShared($supplierId, $advanceId, $id);
        $userId = isset($user['id']) ? (int) $user['id'] : null;
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $covered = (new AdvanceCoveredPaidStatus($this->db))->coveredByOwnPayments($supplierId, $id);
            if (($append && $links->advanceIds($supplierId, $id) !== []) || $shared) {
                $links->append($supplierId, $id, $advanceId, $userId);
            } else {
                $this->repo->linkAdvance($id, $advanceId, $supplierId);
            }
            $settled = $this->advanceSync->afterPurchaseAdvanceLinked($supplierId, $id, $advanceId, $covered, $userId);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (PurchaseAdvanceLinkException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->status);
        } catch (\PDOException $e) {
            if (TransactionFailure::aborted($e) || (string) $e->getCode() !== '23000') {
                throw $e;
            }
            // Souběh dvou vazeb téže zálohy: unikátní klíč vazby se uživateli neukazuje.
            return Json::error($response, 'advance_settled', 'Zálohu mezitím navázala jiná faktura. Obnovte stránku a zkuste to znovu.', 409);
        } catch (\RuntimeException $e) {
            return Json::error($response, 'link_failed', $e->getMessage(), 409);
        } finally {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('purchase_invoice.advance_linked', $user['id'] ?? null, 'purchase_invoice', $id, [
            'advance_id' => $advanceId,
        ], $ip, $request->getHeaderLine('User-Agent'));

        $invoice = $this->repo->find($id, $supplierId);
        if (is_array($invoice)) {
            $warnings = array_merge(
                CreatePurchaseInvoiceAction::finalRisksDoubleVatDeduction($this->db, $invoice, $supplierId) ? ['advance_has_tax_document'] : [],
                $settled ? [] : ['advance_settlement_stale'],
            );
            if ($warnings !== []) {
                $invoice['_warnings'] = $warnings;
            }
        }

        return Json::ok($response, $invoice);
    }
}
