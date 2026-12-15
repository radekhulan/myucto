<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\DemoReadOnlyMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Currency\ExchangeRateApplier;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Pdf\PosThermalReceiptPdf;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Stream;

final class PdfAction
{
    public function __construct(
        private readonly InvoicePdfRenderer $renderer,
        private readonly InvoiceRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly ExchangeRateApplier $rateApplier,
        private readonly PosThermalReceiptPdf $thermalReceipt,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        // Vypni HTML error output (deprecation warnings z 3rd party libs by jinak
        // skončily v PDF binary streamu).
        ini_set('display_errors', '0');
        ini_set('html_errors', '0');

        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id, includeImportedCzk: true);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }

        $q = $request->getQueryParams();
        if (array_key_exists('paper', $q)) {
            return $this->thermal($request, $response, $invoice, $q);
        }

        // Backfill kurzu (cache → ČNB → last known) pro EUR / cizí měnu bez kurzu —
        // PDF musí přepočet vždy obsahovat, pokud je kurz dostupný.
        $readOnly = DemoReadOnlyMiddleware::enabled($request)
            || $request->getAttribute(SupplierScopeMiddleware::ATTR_MYEET_READONLY_SUPPLIER_ID) !== null;
        if (
            (string) ($invoice['currency'] ?? 'CZK') !== 'CZK'
            && empty($invoice['exchange_rate'])
        ) {
            $resolved = $this->rateApplier->ensureRate($id, persist: !$readOnly);
            if ($readOnly) {
                $invoice = $this->rateApplier->applyResolvedToInvoiceData($invoice, $resolved);
            }
        }

        $regenerate = !$readOnly && !empty($q['regenerate']);
        $download   = !empty($q['download']);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = isset($user['id']) ? (int) $user['id'] : null;

        // Zachyť případné echo/warning z 3rd party libs během renderu.
        ob_start();
        try {
            $path = $this->renderer->render($id, $regenerate, $userId, $readOnly ? $invoice : null, persist: !$readOnly);
        } catch (\Throwable $e) {
            ob_end_clean();
            return Json::internalError($response, 'pdf_failed', $e->getMessage(), 500);
        }
        ob_end_clean();

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('pdf.generated', $user['id'] ?? null, 'invoice', $id, [
            'regenerate' => $regenerate,
            'path' => basename($path),
        ], $ip, $request->getHeaderLine('User-Agent'));

        $filename = basename($path);
        $disposition = $download ? "attachment; filename=\"{$filename}\"" : "inline; filename=\"{$filename}\"";

        $stream = new Stream(fopen($path, 'rb'));
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', $disposition)
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($stream);
    }

    private function thermal(Request $request, Response $response, array $invoice, array $query): Response
    {
        if (!RequestAuthorization::canUsePosSession($request)
            || !RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Tisk pokladní účtenky je dostupný přihlášené obsluze.', 403);
        }
        if (!in_array($query['paper'], ['58', '80'], true)) {
            return Json::error($response, 'validation', 'Vyberte šířku papíru 58 nebo 80 mm.', 422, ['field' => 'paper']);
        }

        $width = (int) $query['paper'];
        ob_start();
        try {
            $bytes = $this->thermalReceipt->render($invoice, $width);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'pdf_failed', $e->getMessage(), 500);
        } finally {
            ob_end_clean();
        }
        if ($bytes === null) {
            return Json::error($response, 'pos_receipt_not_printable', 'Termotisk je dostupný pro uhrazenou pokladní účtenku nebo dokončenou vratku.', 404);
        }

        $filename = 'uctenka-' . (int) $invoice['id'] . '-' . $width . 'mm.pdf';
        $disposition = empty($query['download']) ? 'inline' : 'attachment';
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', $disposition . '; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'no-store')
            ->withBody((new StreamFactory())->createStream($bytes));
    }
}
