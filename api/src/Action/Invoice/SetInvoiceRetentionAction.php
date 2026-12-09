<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\InvoiceRetention;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * PUT /api/invoices/{id}/retention — splatnost a poznámka pozastávky vystavené faktury.
 *
 * Typický případ: dílo je dokončené a pozastávka „do dokončení díla" dostane datum
 * splatnosti. Splatnost pozastávky je platební podmínka, ne účetní ani daňový údaj
 * (částky, DPH ani deník se nemění), proto jde i u vystaveného a zaúčtovaného dokladu
 * bez vynucené úpravy. Výši pozastávky tahle cesta nemění, ta patří do úpravy dokladu.
 *
 * Body: { retention_due_date: "RRRR-MM-DD"|null, retention_note?: string|null }
 * Vynechaný klíč drží uloženou hodnotu.
 */
final class SetInvoiceRetentionAction
{
    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly InvoicePdfRenderer $pdf,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $existing = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $existing)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if (!InvoiceRetention::has($existing)) {
            return Json::error($response, 'no_retention', 'Faktura nemá pozastávku.', 409);
        }
        if (in_array((string) $existing['status'], ['draft', 'cancelled'], true)) {
            return Json::error($response, 'not_editable', 'Pozastávku konceptu upravte v editoru faktury.', 409);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $due = array_key_exists('retention_due_date', $body) ? $body['retention_due_date'] : $existing['retention_due_date'];
        $due = $due === null || $due === '' ? null : (string) $due;
        $note = array_key_exists('retention_note', $body) ? $body['retention_note'] : $existing['retention_note'];
        $errors = [];
        if ($due !== null && !IsoDate::isValid($due)) {
            $errors['retention_due_date'][] = 'Neplatné datum splatnosti pozastávky';
        } elseif ($due !== null && $due < substr((string) $existing['due_date'], 0, 10)) {
            $errors['retention_due_date'][] = 'Splatnost pozastávky nesmí předcházet splatnosti faktury';
        }
        if ($note !== null && (!is_string($note) || mb_strlen(trim($note)) > InvoiceRetention::NOTE_MAX_LENGTH)) {
            $errors['retention_note'][] = 'Poznámka k pozastávce má nejvýše ' . InvoiceRetention::NOTE_MAX_LENGTH . ' znaků';
        }
        if ($errors !== []) {
            return Json::error($response, 'validation_failed', 'Validace selhala', 400, ['fields' => $errors]);
        }
        $note = $note === null || trim((string) $note) === '' ? null : trim((string) $note);

        $before = ['due_date' => $existing['retention_due_date'] ?? null, 'note' => $existing['retention_note'] ?? null];
        $this->repo->saveRetention($id, [
            'mode'     => (string) $existing['retention_mode'],
            'percent'  => $existing['retention_percent'] !== null ? (float) $existing['retention_percent'] : null,
            'amount'   => InvoiceRetention::amount($existing),
            'due_date' => $due,
            'note'     => $note,
        ]);
        if ($before !== ['due_date' => $due, 'note' => $note]) {
            // Výzva k platbě a QR v PDF závisí na splatnosti pozastávky.
            $this->pdf->invalidate($id, 'invalidate_retention');
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            $this->logger->log('invoice.retention_changed', $user['id'] ?? null, 'invoice', $id, [
                'from' => $before,
                'to'   => ['due_date' => $due, 'note' => $note],
            ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
        }

        return Json::ok($response, $this->repo->find($id));
    }
}
