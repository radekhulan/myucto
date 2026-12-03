<?php

declare(strict_types=1);

namespace MyInvoice\Action\Tag;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\DuplicateEntityTag;
use MyInvoice\Repository\EntityTagRepository;
use MyInvoice\Repository\TagTarget;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Bulk\BulkTransaction;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Nastavení → Štítky: firemní číselník štítků s barvou a kategoriemi.
 *
 *   GET    /api/settings/tags?category=&q=   seznam (category = druh záznamu)
 *   POST   /api/settings/tags                { name, color?, categories[] }
 *   GET    /api/settings/tags/{id}           detail s počty použití podle kategorie
 *   PUT    /api/settings/tags/{id}           částečná změna { name?, color?, categories? }
 *   DELETE /api/settings/tags/{id}           smaže štítek i jeho přiřazení
 *
 * Čtení stačí `settings.company`, změny `settings.company.write` (RoutePermissionMap).
 * Klientská role štítky nevidí, jsou interní.
 */
final class EntityTagSettingsAction
{
    public function __construct(
        private readonly EntityTagRepository $tags,
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if ($deny = self::denyClient($request, $response)) return $deny;
        $query = $request->getQueryParams();
        $category = null;
        if (isset($query['category']) && $query['category'] !== '') {
            $category = is_string($query['category']) ? TagTarget::fromCategory($query['category']) : null;
            if ($category === null) {
                return Json::error($response, 'validation_failed', 'Neznámá kategorie štítků.', 422);
            }
        }
        $search = $query['q'] ?? '';
        if (!is_string($search) || mb_strlen($search) > EntityTagRepository::MAX_NAME_LENGTH) {
            return Json::error($response, 'validation_failed', 'Neplatný hledaný štítek.', 422);
        }
        return Json::ok($response, $this->tags->listAll(SupplierGuard::currentId($request), $category, trim($search)));
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if ($deny = self::denyClient($request, $response)) return $deny;
        $tag = $this->tags->find(SupplierGuard::currentId($request), (int) $args['id']);
        if ($tag === null) {
            return Json::error($response, 'not_found', 'Štítek nenalezen.', 404);
        }
        return Json::ok($response, $tag + ['usage' => $this->tags->usage($tag['id'])]);
    }

    public function create(Request $request, Response $response): Response
    {
        if ($deny = self::denyClient($request, $response)) return $deny;
        $body = (array) ($request->getParsedBody() ?? []);
        $errors = self::validate($body, true);
        if ($errors) {
            return Json::error($response, 'validation_failed', reset($errors)[0], 422, ['fields' => $errors]);
        }
        $supplierId = SupplierGuard::currentId($request);
        $pdo = $this->db->pdo();
        try {
            $id = TransactionFailure::retrying($pdo, fn () => BulkTransaction::run($pdo, fn () => $this->tags->create(
                $supplierId,
                (string) $body['name'],
                (string) ($body['color'] ?? EntityTagRepository::DEFAULT_COLOR),
                EntityTagRepository::normalizeCategories($body['categories']) ?? [],
            )));
        } catch (DuplicateEntityTag $e) {
            return self::duplicate($response, $e);
        }
        $tag = $this->tags->find($supplierId, $id);
        $this->audit($request, 'entity_tag.created', $id, $supplierId, ['tag' => $tag]);
        return Json::ok($response, $tag, 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        if ($deny = self::denyClient($request, $response)) return $deny;
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) $args['id'];
        $before = $this->tags->find($supplierId, $id);
        if ($before === null) {
            return Json::error($response, 'not_found', 'Štítek nenalezen.', 404);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $errors = self::validate($body, false);
        if ($errors) {
            return Json::error($response, 'validation_failed', reset($errors)[0], 422, ['fields' => $errors]);
        }
        $categories = array_key_exists('categories', $body) ? EntityTagRepository::normalizeCategories($body['categories']) : null;
        $pdo = $this->db->pdo();
        try {
            TransactionFailure::retrying($pdo, fn () => BulkTransaction::run($pdo, fn () => $this->tags->update(
                $supplierId,
                $id,
                array_key_exists('name', $body) ? (string) $body['name'] : null,
                array_key_exists('color', $body) ? (string) $body['color'] : null,
                $categories,
            )));
        } catch (DuplicateEntityTag $e) {
            return self::duplicate($response, $e);
        } catch (\InvalidArgumentException) {
            return Json::error($response, 'not_found', 'Štítek nenalezen.', 404);
        }
        $tag = $this->tags->find($supplierId, $id);
        if ($tag !== $before) {
            $this->audit($request, 'entity_tag.updated', $id, $supplierId, ['from' => $before, 'to' => $tag]);
        }
        return Json::ok($response, $tag);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if ($deny = self::denyClient($request, $response)) return $deny;
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) $args['id'];
        $tag = $this->tags->find($supplierId, $id);
        if ($tag === null || !$this->tags->delete($supplierId, $id)) {
            return Json::error($response, 'not_found', 'Štítek nenalezen.', 404);
        }
        $this->audit($request, 'entity_tag.deleted', $id, $supplierId, ['tag' => $tag]);
        return Json::ok($response, ['ok' => true]);
    }

    /** @return array<string, list<string>> */
    private static function validate(array $body, bool $creating): array
    {
        $errors = [];
        if ($creating || array_key_exists('name', $body)) {
            $name = $body['name'] ?? null;
            if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > EntityTagRepository::MAX_NAME_LENGTH) {
                $errors['name'] = ['Zadejte název štítku o nejvýše 64 znacích.'];
            }
        }
        if (array_key_exists('color', $body) && !EntityTagRepository::validColor($body['color'])) {
            $errors['color'] = ['Barva musí být ve tvaru #rrggbb.'];
        }
        if ($creating || array_key_exists('categories', $body)) {
            $categories = EntityTagRepository::normalizeCategories($body['categories'] ?? null);
            if (!$categories) {
                $errors['categories'] = ['Zvolte alespoň jednu kategorii: ' . implode(', ', TagTarget::categories()) . '.'];
            }
        }
        return $errors;
    }

    private static function denyClient(Request $request, Response $response): ?Response
    {
        return RequestAuthorization::isClientType($request)
            ? Json::error($response, 'forbidden', 'Štítky jsou interní.', 403)
            : null;
    }

    private static function duplicate(Response $response, DuplicateEntityTag $e): Response
    {
        return Json::error($response, 'duplicate_tag', $e->getMessage(), 409, ['fields' => ['name' => [$e->getMessage()]]]);
    }

    private function audit(Request $request, string $action, int $id, int $supplierId, array $payload): void
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $this->logger->log(
            $action,
            isset($user['id']) ? (int) $user['id'] : null,
            'entity_tag',
            $id,
            $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );
    }
}
