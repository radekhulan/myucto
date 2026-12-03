<?php

declare(strict_types=1);

namespace MyInvoice\Action\Tag;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Repository\EntityTagRepository;
use MyInvoice\Repository\TagTarget;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/{invoices|recurring|clients|sales-quotes|projects}/tags — našeptávač štítků
 * kategorie daného druhu záznamu (`?q=` prefix), nebo popisky uloženého filtru (`?ids=`).
 * Kategorii určuje argument routy `tag_category`.
 */
final class SuggestEntityTagsAction
{
    public function __construct(private readonly EntityTagRepository $tags) {}

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Štítky jsou interní.', 403);
        }
        $ids = $request->getQueryParams()['ids'] ?? null;
        if ($ids !== null) {
            if (!EntityTagRepository::validFilter($ids) || $ids === '' || $ids === 'none') {
                return Json::error($response, 'validation_failed', 'Neplatný výběr štítků.', 422);
            }
            return Json::ok($response, $this->tags->byIds(SupplierGuard::currentId($request), explode(',', $ids)));
        }
        $target = TagTarget::fromCategory((string) ($args['tag_category'] ?? ''));
        if ($target === null) {
            throw new \LogicException('Routa našeptávače štítků nemá kategorii.');
        }
        $prefix = $request->getQueryParams()['q'] ?? '';
        if (!is_string($prefix) || mb_strlen($prefix) > 64) {
            return Json::error($response, 'validation_failed', 'Neplatný hledaný štítek.', 422);
        }
        return Json::ok($response, $this->tags->suggest($target, SupplierGuard::currentId($request), trim($prefix)));
    }
}
