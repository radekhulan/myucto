<?php

declare(strict_types=1);

namespace MyInvoice\Action\Document;

use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Vat\DocumentCounterpartyDicService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Převzetí údajů partnera z karty na doklad:
 *
 *   GET  /api/purchase-invoices/{id}/vendor-from-card  porovnání dokladu s kartou dodavatele
 *   POST /api/purchase-invoices/{id}/vendor-from-card  přepíše `vendor_snapshot` kartou
 *   GET  /api/invoices/{id}/client-from-card           porovnání dokladu s kartou odběratele
 *   POST /api/invoices/{id}/client-from-card           přepíše `client_snapshot` kartou
 *
 * Kniha DPH a KH berou DIČ protistrany ze snapshotu dokladu. Oprava DIČ na kartě se proto
 * do hotového dokladu nepropíše a uživatel neměl, jak ho na dokladu opravit. Funguje i na
 * přijatém nebo zaúčtovaném dokladu: zápis v deníku DIČ nenese, mění se jen evidence DPH.
 *
 * Doklad v podaném období DPH (přiznání, KH, u vydaného i souhrnné hlášení) ani
 * v uzavřeném účetním období se nemění; opravu podaného KH řeší následné nebo opravné KH.
 */
final class PartnerFromCardAction
{
    use GuardsDocumentLock;

    public function __construct(
        private readonly PurchaseInvoiceRepository $purchases,
        private readonly InvoiceRepository $invoices,
        private readonly DocumentCounterpartyDicService $documentDic,
        private readonly DocumentLockService $locks,
        private readonly InvoicePdfRenderer $pdf,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    /** @param array<string,string> $args */
    public function purchasePreview(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $invoice = $this->purchases->find((int) ($args['id'] ?? 0), $supplierId);
        if ($invoice === null) {
            return Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404);
        }

        return Json::ok($response, self::publicComparison($this->documentDic->purchaseCardComparison($supplierId, $invoice)));
    }

    /** @param array<string,string> $args */
    public function purchaseApply(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->purchases->find($id, $supplierId);
        if ($invoice === null) {
            return Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404);
        }
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forPurchaseInvoice($invoice), 'purchase_invoice', $id, true)) {
            return $deny;
        }
        $comparison = $this->documentDic->purchaseCardComparison($supplierId, $invoice);
        if ($deny = self::denyBlocked($response, $comparison['blocked'])) {
            return $deny;
        }
        if ($comparison['same']) {
            return Json::ok($response, ['changed' => false, 'message' => self::sameMessage('vendor')]);
        }

        $this->purchases->replaceVendorSnapshot($id, $supplierId, $comparison['card_snapshot']);
        $this->log($request, 'purchase_invoice.vendor_taken_from_card', 'purchase_invoice', $id, $comparison);

        return Json::ok($response, ['changed' => true, 'invoice' => $this->purchases->find($id, $supplierId)]);
    }

    /** @param array<string,string> $args */
    public function salePreview(Request $request, Response $response, array $args): Response
    {
        $invoice = $this->ownedInvoice($request, (int) ($args['id'] ?? 0));
        if ($invoice === null) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }

        return Json::ok($response, self::publicComparison(
            $this->documentDic->saleCardComparison(SupplierGuard::currentId($request), $invoice),
        ));
    }

    /** @param array<string,string> $args */
    public function saleApply(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->ownedInvoice($request, $id);
        if ($invoice === null) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forInvoice($invoice), 'invoice', $id, true)) {
            return $deny;
        }
        $supplierId = SupplierGuard::currentId($request);
        $comparison = $this->documentDic->saleCardComparison($supplierId, $invoice);
        if ($deny = self::denyBlocked($response, $comparison['blocked'])) {
            return $deny;
        }
        // Koncept snapshot nemá, údaje odběratele bere z karty až při vystavení.
        if ($comparison['same'] || ($invoice['status'] ?? '') === 'draft') {
            return Json::ok($response, ['changed' => false, 'message' => self::sameMessage('client')]);
        }

        $this->invoices->replaceClientSnapshot($id, $supplierId, $comparison['card_snapshot']);
        // Vygenerované PDF nese původní údaje odběratele, vyrobí se znovu.
        $this->pdf->invalidate($id, 'invalidate_update');
        $this->log($request, 'invoice.client_taken_from_card', 'invoice', $id, $comparison);

        return Json::ok($response, ['changed' => true]);
    }

    /** @return array<string,mixed>|null */
    private function ownedInvoice(Request $request, int $id): ?array
    {
        $invoice = $this->invoices->find($id);
        return SupplierGuard::owns($request, $invoice) ? $invoice : null;
    }

    /**
     * @param array<string,mixed> $comparison
     * @return array<string,mixed>
     */
    private static function publicComparison(array $comparison): array
    {
        unset($comparison['card_snapshot']);
        $comparison['blocked_message'] = $comparison['blocked'] !== null ? self::blockedMessage($comparison['blocked']) : null;

        return $comparison;
    }

    /** @param array{reason:string, filed:?string}|null $blocked */
    private static function denyBlocked(Response $response, ?array $blocked): ?Response
    {
        if ($blocked === null) {
            return null;
        }
        $code = match ($blocked['reason']) {
            'filed'         => 'period_filed',
            'period_closed' => 'period_closed',
            default         => 'not_editable',
        };

        return Json::error($response, $code, self::blockedMessage($blocked), 409, ['blocked' => $blocked]);
    }

    /** @param array{reason:string, filed:?string} $blocked */
    public static function blockedMessage(array $blocked): string
    {
        return match ($blocked['reason']) {
            'cancelled' => 'Stornovaný doklad nelze měnit.',
            'filed' => 'DPH období dokladu je už podané (' . $blocked['filed'] . '). Údaje na dokladu se nemění. '
                . 'Opravte DIČ protistrany na kartě a podejte následné kontrolní hlášení (před uplynutím lhůty '
                . 'řádného hlášení opravné).',
            default => 'Doklad je v uzavřeném účetním období, údaje na něm se nemění.',
        };
    }

    private static function sameMessage(string $party): string
    {
        return $party === 'vendor'
            ? 'Údaje na dokladu odpovídají kartě dodavatele.'
            : 'Údaje na dokladu odpovídají kartě odběratele.';
    }

    /** @param array<string,mixed> $comparison */
    private function log(Request $request, string $action, string $entityType, int $id, array $comparison): void
    {
        $changed = [];
        foreach ($comparison['fields'] as $f) {
            if ($f['differs']) {
                $changed[$f['field']] = ['from' => $f['document'], 'to' => $f['card']];
            }
        }
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $this->logger->log(
            $action,
            isset($user['id']) ? (int) $user['id'] : null,
            $entityType,
            $id,
            ['changed' => $changed],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            SupplierGuard::currentId($request),
        );
    }
}
