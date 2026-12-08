<?php

declare(strict_types=1);

namespace MyInvoice\Action\Bank;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\BankEmailNoticeRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Skryje příliš velkou e-mailovou zprávu, kterou skener schránky přeskočil, jako
 * vyřízenou. Zprávu vidí stránka Doklady z e-mailu i nastavení IMAP schránek v bance,
 * proto akci smí ten, kdo spravuje příchozí doklady nebo import banky.
 */
final class DismissOversizedEmailMessageAction
{
    public function __construct(
        private readonly BankEmailNoticeRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (RequestAuthorization::isClientType($request)
            || (!RequestAuthorization::allows($request, 'documents.inbox', AccessLevel::WRITE)
                && !RequestAuthorization::allows($request, 'bank.import', AccessLevel::WRITE))) {
            return Json::error($response, 'forbidden', 'Ke zprávám ze schránky nemáte oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);
        if (!$this->repo->dismissOversizedMessage($supplierId, $id)) {
            return Json::error($response, 'not_found', 'Přeskočená zpráva nebyla nalezena.', 404);
        }
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $this->logger->log(
            'bank_email.oversized_message_dismissed',
            (int) ($user['id'] ?? 0),
            'supplier',
            $supplierId,
            ['id' => $id],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
        );
        return Json::ok($response, ['dismissed' => true]);
    }
}
