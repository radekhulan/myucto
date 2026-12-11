<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\UnbalancedEntryException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Accounting\DocumentLock;
use MyInvoice\Service\Invoice\AdvanceOverpaymentPolicy;
use MyInvoice\Service\Invoice\AdvancePartialDrawdown;
use MyInvoice\Service\Invoice\AdvanceVsDrawdown;
use MyInvoice\Service\Invoice\AdvanceReceiptNotPostedException;
use MyInvoice\Service\Invoice\IssuedInvoiceAdvanceDrawdown;
use MyInvoice\Service\Invoice\RefundNotAllowedException;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Čerpání záloh konceptem faktury (víc záloh na jedné faktuře i postupné čerpání jedné zálohy
 * víc fakturami), viz {@see AdvancePartialDrawdown}.
 *
 *   GET    /api/invoices/{id}/advance-drawdown  zálohy odběratele s nevyčerpanou částkou a čerpáním konceptu
 *   POST   /api/invoices/{id}/advance-drawdown  body: {proforma_id, amount | percent, basis?}: nastaví čerpání
 *          zálohy (částka nebo procento plnění faktury, basis gross = s DPH, net = bez DPH); na vystavené
 *          faktuře doplní odpočet a přeúčtuje ji ({@see IssuedInvoiceAdvanceDrawdown})
 *   DELETE /api/invoices/{id}/advance-drawdown  odebere čerpání zálohy `?proforma_id=`, bez něj všech záloh;
 *          na vystavené faktuře ji přeúčtuje
 *   POST   /api/invoices/{id}/advance-drawdown/full  body: {proforma_ids, replace_header_advance?}: odečte celé zbytky
 *          záloh v jedné transakci; vyúčtování smí skončit přeplatkem ({@see AdvanceOverpaymentPolicy})
 *   GET    /api/invoices/{id}/advance-drawdown/suggestions  návrh záloh podle variabilního symbolu ({@see AdvanceVsDrawdown})
 *   POST   /api/invoices/advance-drawdown/by-vs/preview  body: {invoice_ids}: náhled hromadného odečtení podle VS
 *   POST   /api/invoices/advance-drawdown/by-vs/apply    body: {invoice_ids}: odečte zálohy podle VS, každou fakturu
 *          ve vlastní transakci, s výsledkem po fakturách
 */
final class AdvanceDrawdownAction
{
    use GuardsDocumentLock;

    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly AdvancePartialDrawdown $drawdown,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly DocumentLockService $locks,
        private readonly IssuedInvoiceAdvanceDrawdown $issued,
        private readonly FiledVatPeriodLookup $filedPeriods,
        private readonly AdvanceVsDrawdown $vsDrawdown,
    ) {}

    public function candidates(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if (!SupplierGuard::owns($request, $this->repo->find($id))) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        try {
            return Json::ok($response, $this->drawdown->candidates(SupplierGuard::currentId($request), $id));
        } catch (\DomainException $e) {
            return Json::error($response, 'drawdown_failed', $e->getMessage(), 409);
        }
    }

    public function apply(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forInvoice($invoice), 'invoice', $id)) {
            return $deny;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $proformaId = (int) ($body['proforma_id'] ?? 0);
        $amount = is_numeric($body['amount'] ?? null) ? (float) $body['amount'] : null;
        $percent = is_numeric($body['percent'] ?? null) ? (float) $body['percent'] : null;
        $basis = (string) ($body['basis'] ?? AdvancePartialDrawdown::BASIS_GROSS);
        if ($proformaId <= 0 || ($amount === null) === ($percent === null) || ($amount ?? $percent) <= 0.0) {
            return Json::error($response, 'invalid_input', 'Zadejte zálohu (proforma_id) a kladnou čerpanou částku (amount), nebo procento plnění faktury (percent).', 400);
        }

        try {
            $supplierId = SupplierGuard::currentId($request);
            if ((string) ($invoice['status'] ?? '') !== 'draft') {
                if ($deny = $this->denyIssuedChange($request, $response, $invoice, $supplierId)) {
                    return $deny;
                }
                $result = $this->issued->apply($supplierId, $id, $proformaId, $amount, $percent, $basis, $this->meta($request));
            } else {
                $result = $percent !== null
                    ? $this->drawdown->applyPercent($supplierId, $id, $proformaId, $percent, $basis)
                    : $this->drawdown->apply($supplierId, $id, $proformaId, (float) $amount, $basis);
            }
        } catch (PostingException | UnbalancedEntryException $e) {
            return Json::error(
                $response,
                $e instanceof PostingException ? $e->errorCode : 'unbalanced_entry',
                'Zálohu nešlo odečíst, protože zápis faktury v deníku nejde přeúčtovat: ' . $e->getMessage(),
                $e instanceof PostingException ? $e->httpStatus : 422,
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'invalid_input', $e->getMessage(), 400);
        } catch (AdvanceReceiptNotPostedException $e) {
            return Json::error($response, AdvanceReceiptNotPostedException::ERROR_CODE, $e->getMessage(), 409);
        } catch (RefundNotAllowedException $e) {
            return Json::error($response, RefundNotAllowedException::ERROR_CODE, $e->getMessage(), 409);
        } catch (\DomainException $e) {
            return Json::error($response, 'drawdown_failed', $e->getMessage(), 409);
        } catch (\RuntimeException $e) {
            // Kolize s čerpáním v saldokontu (AdvanceDeductionRepository::assertLinkAllowed);
            // chyba databáze zůstává chybou serveru.
            if ($e instanceof \PDOException) {
                throw $e;
            }
            return Json::error($response, 'drawdown_failed', $e->getMessage(), 409);
        }

        $this->log($request, 'invoice.advance_drawn', $id, $result);
        return Json::ok($response, ['drawdown' => $result, 'invoice' => $this->repo->find($id)]);
    }

    public function applyFull(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forInvoice($invoice), 'invoice', $id)) {
            return $deny;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $ids = is_array($body['proforma_ids'] ?? null) ? $body['proforma_ids'] : [];
        $proformaIds = [];
        foreach ($ids as $pid) {
            if (!is_numeric($pid) || (int) $pid <= 0) {
                return Json::error($response, 'invalid_input', 'Neplatná záloha v proforma_ids.', 400);
            }
            $proformaIds[] = (int) $pid;
        }
        if ($proformaIds === [] || count($proformaIds) > 200) {
            return Json::error($response, 'invalid_input', 'Zadejte 1 až 200 záloh (proforma_ids).', 400);
        }
        $replaceHeader = filter_var($body['replace_header_advance'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $supplierId = SupplierGuard::currentId($request);
        if ((string) ($invoice['status'] ?? '') !== 'draft' && ($deny = $this->denyIssuedChange($request, $response, $invoice, $supplierId))) {
            return $deny;
        }
        try {
            $result = $this->drawFull($supplierId, $invoice, $proformaIds, $replaceHeader, $this->meta($request));
        } catch (\Throwable $e) {
            return $this->drawdownError($response, $e, 'Zálohy nešlo odečíst');
        }

        $this->log($request, 'invoice.advance_drawn', $id, ['proforma_ids' => $proformaIds, 'drawdowns' => $result, 'full' => true]);
        return Json::ok($response, ['drawdowns' => $result, 'invoice' => $this->repo->find($id)]);
    }

    public function suggestions(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if (!SupplierGuard::owns($request, $this->repo->find($id))) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        try {
            return Json::ok($response, $this->vsDrawdown->suggestions(SupplierGuard::currentId($request), $id));
        } catch (\DomainException $e) {
            return Json::error($response, 'drawdown_failed', $e->getMessage(), 409);
        }
    }

    public function bulkPreview(Request $request, Response $response): Response
    {
        try {
            $ids = AdvanceVsDrawdown::normalizeIds($this->invoiceIds($request));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'invalid_input', $e->getMessage(), 400);
        }
        if ($ids === []) {
            return Json::error($response, 'invalid_input', 'Vyberte aspoň jednu fakturu (invoice_ids).', 400);
        }
        $supplierId = SupplierGuard::currentId($request);
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = $this->previewRow($request, $supplierId, $id);
        }
        return Json::ok($response, ['invoices' => $rows, 'summary' => self::bulkSummary($rows)]);
    }

    public function bulkApply(Request $request, Response $response): Response
    {
        try {
            $ids = AdvanceVsDrawdown::normalizeIds($this->invoiceIds($request));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'invalid_input', $e->getMessage(), 400);
        }
        if ($ids === []) {
            return Json::error($response, 'invalid_input', 'Vyberte aspoň jednu fakturu (invoice_ids).', 400);
        }
        $supplierId = SupplierGuard::currentId($request);
        $meta = $this->meta($request);
        $rows = [];
        foreach ($ids as $id) {
            $row = $this->previewRow($request, $supplierId, $id);
            if (!$row['ready']) {
                $rows[] = $row + ['applied' => false];
                continue;
            }
            $invoice = (array) $this->repo->find($id);
            $proformaIds = array_column($row['advances'], 'id');
            try {
                $result = $this->drawFull($supplierId, $invoice, $proformaIds, (bool) $row['replace_header_advance'], $meta);
            } catch (\Throwable $e) {
                // Každá faktura má vlastní transakci (služba ji při chybě odvolá): neočekávaná
                // chyba (deadlock, Error) nesmí zahodit výsledky už zpracovaných faktur.
                [$code, $message] = self::bulkErrorInfo($e, $id);
                $rows[] = ['ready' => false, 'applied' => false, 'reason' => $code, 'message' => $message] + $row;
                continue;
            }
            $this->log($request, 'invoice.advance_drawn', $id, ['proforma_ids' => $proformaIds, 'drawdowns' => $result, 'full' => true, 'by_vs' => true]);
            $after = (array) $this->repo->find($id);
            $amount = round((float) ($after['amount_to_pay'] ?? 0), 2);
            $rows[] = ['applied' => true, 'amount_to_pay_after' => $amount, 'overpayment' => $amount < 0 ? -$amount : 0.0] + $row;
        }
        return Json::ok($response, ['invoices' => $rows, 'summary' => self::bulkSummary($rows)]);
    }

    /**
     * Odečte celé zálohy na konceptu nebo vystavené faktuře (oprávnění a zámky ověřil volající).
     *
     * @param array<string,mixed> $invoice
     * @param list<int> $proformaIds
     * @param array{user_id:?int, ip:?string, user_agent:string} $meta
     * @return list<array<string,mixed>>
     */
    private function drawFull(int $supplierId, array $invoice, array $proformaIds, bool $replaceHeader, array $meta): array
    {
        $id = (int) $invoice['id'];
        if ((string) ($invoice['status'] ?? '') !== 'draft') {
            return $this->issued->applyFull($supplierId, $id, $proformaIds, $meta, $replaceHeader)['drawdowns'];
        }
        return $this->drawdown->applyFull($supplierId, $id, $proformaIds, false, $replaceHeader);
    }

    /**
     * Řádek hromadného náhledu: náhled podle VS doplněný o pojistky akce (zámek dokladu,
     * právo přeúčtovat vystavenou fakturu, podané období DPH), které v hromadné akci nejdou
     * přebít (`?force=1`), takže se faktura s důvodem přeskočí.
     *
     * @return array<string,mixed>
     */
    private function previewRow(Request $request, int $supplierId, int $id): array
    {
        $invoice = $this->repo->find($id);
        $row = $this->vsDrawdown->previewOne($supplierId, SupplierGuard::owns($request, $invoice) ? $id : 0);
        $row['invoice_id'] = $id;
        if (!$row['ready']) {
            return $row;
        }
        if (($reason = $this->bulkLockReason($request, $this->locks->forInvoice($invoice))) !== null) {
            return ['ready' => false, 'reason' => $reason[0], 'message' => $reason[1]] + $row;
        }
        if ((string) ($invoice['status'] ?? '') !== 'draft'
            && ($denial = $this->issuedChangeDenial($request, (array) $invoice, $supplierId)) !== null) {
            return ['ready' => false, 'reason' => $denial[0], 'message' => $denial[1]] + $row;
        }
        return $row;
    }

    /** @return ?array{0:string, 1:string} */
    private function bulkLockReason(Request $request, DocumentLock $lock): ?array
    {
        if (RequestAuthorization::isClientType($request)) {
            return $lock->lockedForClient()
                ? ['document_locked', 'Doklad je uzamčený účetními pravidly — změny vyřídí vaše účetní.']
                : null;
        }
        if ($lock->inClosedPeriod) {
            return ['period_closed', 'Doklad je v uzavřeném účetním období. Hromadná akce ho nemění, odečtěte zálohy v detailu faktury.'];
        }
        return null;
    }

    /** @return list<mixed> */
    private function invoiceIds(Request $request): array
    {
        $body = (array) ($request->getParsedBody() ?? []);
        return is_array($body['invoice_ids'] ?? null) ? array_values($body['invoice_ids']) : [];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{invoices:int, ready:int, applied:int, skipped:int, advances:int, advances_gross:float, overpayments:int}
     */
    private static function bulkSummary(array $rows): array
    {
        $ready = array_values(array_filter($rows, static fn (array $r): bool => (bool) $r['ready']));
        return [
            'invoices'       => count($rows),
            'ready'          => count($ready),
            'applied'        => count(array_filter($rows, static fn (array $r): bool => !empty($r['applied']))),
            'skipped'        => count($rows) - count($ready),
            'advances'       => array_sum(array_map(static fn (array $r): int => count($r['advances']), $ready)),
            'advances_gross' => round(array_sum(array_column($ready, 'advances_gross')), 2),
            'overpayments'   => count(array_filter($ready, static fn (array $r): bool => (float) $r['overpayment'] > 0.0)),
        ];
    }

    /**
     * Chyba jedné faktury hromadné akce: známé chyby jako {@see errorInfo()}, ostatní se
     * zalogují a faktura dostane důvod `internal_error`.
     *
     * @return array{0:string, 1:string}
     */
    private static function bulkErrorInfo(\Throwable $e, int $invoiceId): array
    {
        try {
            [$code, $message] = self::errorInfo($e, 'Zálohy nešlo odečíst');
            return [$code, $message];
        } catch (\Throwable) {
            error_log(sprintf('invoice.advance_drawdown.by_vs: faktura #%d: %s: %s', $invoiceId, $e::class, $e->getMessage()));
            return ['internal_error', 'Nastala neočekávaná chyba, faktura zůstala beze změny. Zkuste akci zopakovat, případně odečtěte zálohy v detailu faktury.'];
        }
    }

    /** Odpověď na chybu čerpání ({@see errorInfo()}). */
    private function drawdownError(Response $response, \Throwable $e, string $what): Response
    {
        [$code, $message, $status] = self::errorInfo($e, $what);
        return Json::error($response, $code, $message, $status);
    }

    /**
     * Chyby zaúčtování, vstupu a pravidel čerpání jsou 4xx s hláškou; ostatní (databáze,
     * odvolaná transakce) se propagují.
     *
     * @return array{0:string, 1:string, 2:int}
     */
    private static function errorInfo(\Throwable $e, string $what): array
    {
        if ($e instanceof PostingException || $e instanceof UnbalancedEntryException) {
            return [
                $e instanceof PostingException ? $e->errorCode : 'unbalanced_entry',
                $what . ', protože zápis faktury v deníku nejde přeúčtovat: ' . $e->getMessage(),
                $e instanceof PostingException ? $e->httpStatus : 422,
            ];
        }
        if ($e instanceof \InvalidArgumentException) {
            return ['invalid_input', $e->getMessage(), 400];
        }
        if ($e instanceof RefundNotAllowedException) {
            return [RefundNotAllowedException::ERROR_CODE, $e->getMessage(), 409];
        }
        if ($e instanceof AdvanceReceiptNotPostedException) {
            return [AdvanceReceiptNotPostedException::ERROR_CODE, $e->getMessage(), 409];
        }
        if ($e instanceof \DomainException || ($e instanceof \RuntimeException && !$e instanceof \PDOException)) {
            return ['drawdown_failed', $e->getMessage(), 409];
        }
        throw $e;
    }

    public function remove(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forInvoice($invoice), 'invoice', $id)) {
            return $deny;
        }
        $query = $request->getQueryParams();
        $proformaId = isset($query['proforma_id']) && is_numeric($query['proforma_id']) ? (int) $query['proforma_id'] : null;
        if ($proformaId !== null && $proformaId <= 0) {
            return Json::error($response, 'invalid_input', 'Neplatná záloha (proforma_id).', 400);
        }
        try {
            $supplierId = SupplierGuard::currentId($request);
            if ((string) ($invoice['status'] ?? '') !== 'draft') {
                if ($deny = $this->denyIssuedChange($request, $response, $invoice, $supplierId)) {
                    return $deny;
                }
                $removed = $this->issued->remove($supplierId, $id, $proformaId, $this->meta($request))['removed'];
            } else {
                $removed = $this->drawdown->remove($supplierId, $id, $proformaId);
            }
        } catch (PostingException | UnbalancedEntryException $e) {
            return Json::error(
                $response,
                $e instanceof PostingException ? $e->errorCode : 'unbalanced_entry',
                'Čerpání zálohy nešlo odebrat, protože zápis faktury v deníku nejde přeúčtovat: ' . $e->getMessage(),
                $e instanceof PostingException ? $e->httpStatus : 422,
            );
        } catch (\DomainException $e) {
            return Json::error($response, 'drawdown_failed', $e->getMessage(), 409);
        }

        $this->log($request, 'invoice.advance_drawdown_removed', $id, [
            'proforma_id'  => $proformaId ?? ($removed[0] ?? null),
            'proforma_ids' => $removed,
        ]);
        return Json::ok($response, $this->repo->find($id));
    }

    /**
     * Změna čerpání na vystavené faktuře: stejné brány jako finanční oprava vystavené faktury
     * (UpdateInvoiceAction), tedy právo upravit vystavenou fakturu i přeúčtovat ji a u podaného
     * období DPH správce (ne přes API token).
     *
     * @param array<string,mixed> $invoice
     */
    private function denyIssuedChange(Request $request, Response $response, array $invoice, int $supplierId): ?Response
    {
        $denial = $this->issuedChangeDenial($request, $invoice, $supplierId);
        return $denial === null ? null : Json::error($response, $denial[0], $denial[1], $denial[2]);
    }

    /**
     * @param array<string,mixed> $invoice
     * @return ?array{0:string, 1:string, 2:int}
     */
    private function issuedChangeDenial(Request $request, array $invoice, int $supplierId): ?array
    {
        if (!RequestAuthorization::canRepostIssuedInvoice($request)) {
            return [
                'journal_post_forbidden',
                'Změna odpočtu zálohy na vystavené faktuře přeúčtuje deník. K tomu je potřeba právo upravit vystavenou fakturu i „Zaúčtovat doklad“.',
                403,
            ];
        }
        $refDate = DocumentLockService::invoiceRefDate($invoice);
        if ($refDate !== null
            && (!RequestAuthorization::mayOverridePeriodProtection($request) || !RequestAuthorization::canChangeFiledVatPeriod($request))
            && ($filed = $this->filedPeriods->describe($supplierId, $refDate)) !== null) {
            return [
                'period_filed',
                'Období faktury už bylo podáno (' . $filed . '). Odpočet zálohy v něm může změnit jen správce firmy; '
                    . 'opravu podaného období řešte opravným nebo dodatečným tvrzením.',
                409,
            ];
        }
        return null;
    }

    /** @return array{user_id:?int, ip:?string, user_agent:string} */
    private function meta(Request $request): array
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        return [
            'user_id'    => isset($user['id']) ? (int) $user['id'] : null,
            'ip'         => $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            'user_agent' => $request->getHeaderLine('User-Agent'),
        ];
    }

    /** @param array<string,mixed> $context */
    private function log(Request $request, string $action, int $id, array $context): void
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log($action, $user['id'] ?? null, 'invoice', $id, $context, $ip, $request->getHeaderLine('User-Agent'));
    }
}
