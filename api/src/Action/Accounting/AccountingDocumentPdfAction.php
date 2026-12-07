<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentNotFound;
use MyInvoice\Service\Accounting\AccountingDocument\AccountingDocumentService;
use MyInvoice\Service\Pdf\AccountingDocumentPdfRenderer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/accounting/journal/for-document/{source}/{id}/accounting-document.pdf — strana
 * „Účetní doklad": souhrn přijaté faktury, interního či pokladního dokladu nebo ostatní
 * pohledávky či závazku s předkontací a dimenzemi a se souhrnem úhrad. Přikládá se ke
 * skenu dokladu (např. k vyúčtování dotace).
 *
 * Ukazuje zaúčtování, proto stejné právo jako sekce „Zaúčtování" ({@see JournalForDocumentAction}):
 * RoutePermissionMap GET /api/accounting/journal(/|$) → 'accounting' READ, navíc čtení modulu
 * dokladu ({@see RequestAuthorization::canPrintAccountingDocument()}). Doklad se čte
 * s omezením na firmu ze session, cizí doklad vrátí 404. V daňové evidenci deník
 * neexistuje, proto sdílený guard režimu (403 wrong_accounting_mode).
 */
final class AccountingDocumentPdfAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly AccountingDocumentService $service,
        private readonly AccountingDocumentPdfRenderer $renderer,
        private readonly Connection $db,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        $type = AccountingDocumentService::TYPES[(string) ($args['source'] ?? '')] ?? null;
        $id = (int) ($args['id'] ?? 0);
        if ($type === null || $id <= 0) {
            return Json::error($response, 'validation_failed', 'Neznámý typ dokladu.', 422);
        }
        if (!RequestAuthorization::canPrintAccountingDocument($request, $type)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění číst tento doklad.', 403);
        }
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) {
            return $err;
        }

        try {
            $data = $this->service->build($supplierId, $type, $id);
        } catch (AccountingDocumentNotFound $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        }
        $bytes = $this->renderer->render($data);

        $number = (string) ($data['our_number'] ?? '') !== '' ? (string) $data['our_number'] : (string) $id;
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', 'ucetni-doklad-' . $number) . '.pdf';
        $disposition = !empty($request->getQueryParams()['download']) ? 'attachment' : 'inline';

        $response->getBody()->write($bytes);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', $disposition . '; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
