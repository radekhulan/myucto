<?php

declare(strict_types=1);

namespace MyInvoice\Action\Tag;

use MyInvoice\Http\EntityTagInput;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\EntityTagRepository;
use MyInvoice\Repository\TagTarget;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Bulk\BulkTransaction;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/{clients|projects|sales-quotes}/{id}/tags — jen štítky záznamu, bez úpravy
 * ostatních polí. Nabídka mimo koncept se upravit nedá, štítky jsou ale interní třídění,
 * proto je lze měnit v libovolném stavu (protějšek {@see \MyInvoice\Action\Invoice\SetInvoiceTagsAction}).
 * Druh záznamu určuje argument routy `tag_category`.
 *
 * Body: { tags: string[] } — klíč je povinný, prázdné pole štítky odebere.
 */
final class SetEntityTagsAction
{
    private const AUDIT_ENTITY = [
        'clients' => 'client',
        'projects' => 'project',
        'sales_quotes' => 'sales_quote',
    ];

    public function __construct(
        private readonly EntityTagRepository $tags,
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $target = TagTarget::fromCategory((string) ($args['tag_category'] ?? ''));
        $entity = $target !== null ? (self::AUDIT_ENTITY[$target->category()] ?? null) : null;
        if ($target === null || $entity === null) {
            throw new \LogicException('Routa štítků záznamu nemá podporovanou kategorii.');
        }
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Štítky jsou interní.', 403);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if (!array_key_exists('tags', $body)) {
            return Json::error($response, 'validation_failed', 'Chybí tags (prázdné pole štítky odebere).', 400, [
                'fields' => ['tags' => ['Pole tags je povinné.']],
            ]);
        }
        if ($error = EntityTagInput::rejectInvalid($request, $response, $body)) {
            return $error;
        }

        $id = (int) $args['id'];
        $supplierId = SupplierGuard::currentId($request);
        $before = array_column($this->tags->forEntities($target, $supplierId, [$id])[$id] ?? [], 'name');
        $pdo = $this->db->pdo();
        try {
            TransactionFailure::retrying($pdo, fn () => BulkTransaction::run(
                $pdo,
                fn () => $this->tags->replace($target, $supplierId, $id, $body['tags']),
            ));
        } catch (\InvalidArgumentException) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }
        $current = $this->tags->forEntities($target, $supplierId, [$id])[$id] ?? [];
        $after = array_column($current, 'name');

        if ($before !== $after) {
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            $this->logger->log("$entity.tags_changed", isset($user['id']) ? (int) $user['id'] : null, $entity, $id, [
                'from' => $before,
                'to'   => $after,
            ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId);
        }
        return Json::ok($response, ['id' => $id, 'tags' => $current]);
    }
}
