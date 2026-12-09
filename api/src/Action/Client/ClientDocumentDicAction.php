<?php

declare(strict_types=1);

namespace MyInvoice\Action\Client;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Vat\DocumentCounterpartyDicService;
use MyInvoice\Support\CompanyIdNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * DIČ partnera na dokladech po změně DIČ na kartě:
 *
 *   GET  /api/clients/{id}/document-dic?old_dic=…   doklady, které nesou původní DIČ karty
 *   POST /api/clients/{id}/document-dic             { old_dic, ids?: {purchase:[], sale:[]} }
 *
 * Doklad si drží snapshot partnera a Kniha DPH i KH berou DIČ z něj, takže oprava karty
 * hotové doklady nezmění. Po uložení karty se nabídne aktualizace jedním krokem; nic se
 * nemění bez potvrzení. Doklady v podaném období DPH nebo v uzavřeném účetním období se
 * přeskočí ({@see DocumentCounterpartyDicService::documentsWithOldDic()}).
 */
final class ClientDocumentDicAction
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly DocumentCounterpartyDicService $documentDic,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    /** @param array<string,string> $args */
    public function preview(Request $request, Response $response, array $args): Response
    {
        $client = $this->clients->find((int) ($args['id'] ?? 0));
        if (!SupplierGuard::owns($request, $client)) {
            return Json::error($response, 'not_found', 'Klient nenalezen.', 404);
        }
        $oldDic = trim((string) ($request->getQueryParams()['old_dic'] ?? ''));
        if (CompanyIdNormalizer::dic($oldDic) === null) {
            return Json::error($response, 'validation_failed', 'Chybí původní DIČ (old_dic).', 400);
        }
        $documents = $this->visible($request, $this->documentDic->documentsWithOldDic(
            SupplierGuard::currentId($request),
            (int) $client['id'],
            $oldDic,
        ));

        return Json::ok($response, [
            'old_dic'   => $oldDic,
            'new_dic'   => $client['dic'] ?? null,
            'documents' => $documents,
            'updatable' => count(array_filter($documents, static fn (array $d): bool => $d['blocked_reason'] === null)),
        ]);
    }

    /** @param array<string,string> $args */
    public function apply(Request $request, Response $response, array $args): Response
    {
        $client = $this->clients->find((int) ($args['id'] ?? 0));
        if (!SupplierGuard::owns($request, $client)) {
            return Json::error($response, 'not_found', 'Klient nenalezen.', 404);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $oldDic = trim((string) ($body['old_dic'] ?? ''));
        $newDic = trim((string) ($client['dic'] ?? ''));
        if (CompanyIdNormalizer::dic($oldDic) === null) {
            return Json::error($response, 'validation_failed', 'Chybí původní DIČ (old_dic).', 400);
        }
        if ($newDic === '') {
            return Json::error($response, 'validation_failed', 'Karta partnera DIČ nemá, na doklady není co převzít.', 400);
        }

        // Zapisuje se jen na strany, které uživatel smí upravit; ostatní doklady se nevybírají.
        $allowed = [
            'purchase' => RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE),
            'sale'     => RequestAuthorization::allows($request, 'invoices', AccessLevel::WRITE),
        ];
        $ids = ['purchase' => [], 'sale' => []];
        $requested = is_array($body['ids'] ?? null) ? $body['ids'] : null;
        foreach ($this->documentDic->documentsWithOldDic(SupplierGuard::currentId($request), (int) $client['id'], $oldDic) as $doc) {
            $source = (string) $doc['source'];
            if (!$allowed[$source]) {
                continue;
            }
            if ($requested !== null && !in_array((int) $doc['invoice_id'], array_map('intval', (array) ($requested[$source] ?? [])), true)) {
                continue;
            }
            $ids[$source][] = (int) $doc['invoice_id'];
        }

        $result = $this->documentDic->applyCardDic(
            SupplierGuard::currentId($request),
            (int) $client['id'],
            $oldDic,
            $newDic,
            $ids,
        );

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = isset($user['id']) ? (int) $user['id'] : null;
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $ua = $request->getHeaderLine('User-Agent');
        $supplierId = SupplierGuard::currentId($request);
        foreach (['purchase' => 'purchase_invoice', 'sale' => 'invoice'] as $source => $entity) {
            foreach ($result[$source] as $doc) {
                $this->logger->log($entity . '.partner_dic_synced', $userId, $entity, $doc['invoice_id'], [
                    'client_id' => (int) $client['id'], 'from' => $doc['from'], 'to' => $newDic,
                ], $ip, $ua, $supplierId);
            }
        }
        $this->logger->log('client.document_dic_synced', $userId, 'client', (int) $client['id'], [
            'old_dic'   => $oldDic,
            'new_dic'   => $newDic,
            'purchase'  => array_column($result['purchase'], 'invoice_id'),
            'sale'      => array_column($result['sale'], 'invoice_id'),
            'skipped'   => $result['skipped'],
        ], $ip, $ua, $supplierId);

        return Json::ok($response, [
            'updated' => count($result['purchase']) + count($result['sale']),
            'skipped' => $result['skipped'],
        ]);
    }

    /**
     * Strany, ke kterým uživatel nemá čtecí právo, v seznamu neukazovat.
     *
     * @param list<array<string,mixed>> $documents
     * @return list<array<string,mixed>>
     */
    private function visible(Request $request, array $documents): array
    {
        $canRead = [
            'purchase' => RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ),
            'sale'     => RequestAuthorization::allows($request, 'invoices', AccessLevel::READ),
        ];

        return array_values(array_filter($documents, static fn (array $d): bool => $canRead[(string) $d['source']] ?? false));
    }
}
