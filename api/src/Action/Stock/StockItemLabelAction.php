<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Service\Pdf\StockItemLabelsPdf;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\StreamFactory;

final class StockItemLabelAction
{
    use GuardsStockEnabled;

    public function __construct(
        private readonly Connection $db,
        private readonly StockItemRepository $items,
        private readonly StockItemLabelsPdf $pdf,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $error)) {
            return $error;
        }
        $id = (int) $args['id'];
        $item = $this->items->find($supplierId, $id);
        if ($item === null) {
            return Json::error($response, 'not_found', 'Skladová karta nebyla nalezena.', 404);
        }
        if (!$item['is_active']) {
            return Json::error($response, 'stock_item_inactive', 'Etikety lze vytisknout jen pro aktivní skladovou kartu.', 409);
        }
        $query = $request->getQueryParams();
        $paper = $query['paper'] ?? 'A4';
        $copies = filter_var($query['copies'] ?? 1, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => StockItemLabelsPdf::MAX_COPIES],
        ]);
        if (!in_array($paper, ['A4', '58'], true) || $copies === false) {
            return Json::error($response, 'validation_failed', 'Zvolte papír A4 nebo 58 mm a počet etiket od 1 do 42.', 400);
        }

        $bytes = $this->pdf->render($item, $paper, $copies);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="etikety-' . $id . '.pdf"')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'no-store')
            ->withBody(new StreamFactory()->createStream($bytes));
    }
}
