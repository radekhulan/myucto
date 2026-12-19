<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\InvoiceTexts;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/invoices/{id}/texts — popis faktury (#522) a interní poznámka (#389)
 * v libovolném stavu dokladu.
 *
 * Protějšek {@see SetInvoiceTagsAction}: oba texty jsou interní, bez vlivu na částky,
 * deník, DPH, PDF i ISDOC, proto je lze měnit i u vystaveného, zaúčtovaného nebo
 * stornovaného dokladu a v uzavřeném období, bez vynucené úpravy. Stačí zápis do faktur.
 * Interní poznámku API přijímá i u firmy, která ji v aplikaci nemá zapnutou (stejně
 * jako štítky); volba firmy řídí jen zobrazení v aplikaci.
 *
 * Body: { invoice_description?: string|null, internal_note?: string|null }. Mění se jen
 * poslané klíče, prázdný text pole vymaže. Tělo bez známého klíče je chyba, ne tichý no-op.
 * Do auditní stopy jdou jen názvy změněných polí, ne jejich text.
 */
final class SetInvoiceTextsAction
{
    /** Pole => normalizátor v {@see InvoiceTexts}. */
    private const FIELDS = [
        'invoice_description' => 'description',
        'internal_note'       => 'internalNote',
    ];

    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return Json::error($response, 'invalid_id', 'Neplatné ID', 400);
        }
        $existing = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $existing)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $changes = [];
        foreach (self::FIELDS as $field => $normalize) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            try {
                $changes[$field] = InvoiceTexts::$normalize($body[$field]);
            } catch (\InvalidArgumentException $e) {
                return Json::error($response, 'validation_failed', $e->getMessage(), 400, [
                    'fields' => [$field => [$e->getMessage()]],
                ]);
            }
        }
        if ($changes === []) {
            $fields = implode(', ', array_keys(self::FIELDS));
            return Json::error($response, 'validation_failed', "Chybí pole k uložení ({$fields}).", 400);
        }
        if (!$this->repo->supportsInvoiceDescription() || !$this->repo->supportsInternalNote()) {
            return Json::error($response, 'schema_outdated', 'Databáze ještě nemá sloupce pro texty faktury, spusťte migrace.', 409);
        }

        $changed = array_keys(array_filter(
            $changes,
            static fn (?string $value, string $field): bool
                => $value !== (isset($existing[$field]) && $existing[$field] !== '' ? (string) $existing[$field] : null),
            ARRAY_FILTER_USE_BOTH,
        ));
        if ($changed !== []) {
            $this->repo->updateTexts($id, (int) $existing['supplier_id'], array_intersect_key($changes, array_flip($changed)));
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
            $this->logger->log('invoice.texts_changed', $user['id'] ?? null, 'invoice', $id, [
                'fields' => $changed,
            ], $ip, $request->getHeaderLine('User-Agent'));
        }

        return Json::ok($response, $this->repo->find($id) ?? $existing);
    }
}
