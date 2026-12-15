<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\PosGuestBodyLimitMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Mobile\GuestOrderCatalog;
use MyInvoice\Service\Mobile\GuestOrders;
use MyInvoice\Service\Mobile\QuickReceiptException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosGuestOrderAction
{
    public function __construct(private readonly GuestOrderCatalog $catalog, private readonly GuestOrders $orders) {}

    public function catalog(Request $request, Response $response): Response
    {
        return $this->staff($request, $response, 'pos.gastro.manage', AccessLevel::WRITE, function (int $supplierId, int $userId) use ($request): array {
            $query = $request->getQueryParams()['q'] ?? '';
            if (!is_string($query) || mb_strlen($query) > 80) {
                throw QuickReceiptException::validation('Hledání může mít nejvýše 80 znaků.', 'q');
            }
            $data = $this->catalog->search($supplierId, trim($query));
            self::requireStockIfNeeded($request, $data['source']);
            return $data;
        });
    }

    public function status(Request $request, Response $response, array $args): Response
    {
        return $this->staff($request, $response, 'pos.gastro', AccessLevel::READ,
            fn (int $company, int $user): array => $this->orders->status($company, (int) $args['id']));
    }

    public function issue(Request $request, Response $response, array $args): Response
    {
        return $this->staff($request, $response, 'pos.gastro.manage', AccessLevel::WRITE, function (int $company, int $user) use ($request, $args): array {
            $body = self::smallBody($request);
            self::requireStockIfNeeded($request, $body['source'] ?? null);
            $link = $this->orders->issue($company, (int) $args['id'], $user, $body['source'] ?? null, $body['item_ids'] ?? null);
            $options = new QROptions(['outputInterface' => QRGdImagePNG::class, 'eccLevel' => EccLevel::M,
                'scale' => 6, 'outputBase64' => true, 'quietzoneSize' => 4]);
            $link['qr_data_uri'] = (new QRCode($options))->render($link['url']);
            return $link;
        }, 201);
    }

    public function revoke(Request $request, Response $response, array $args): Response
    {
        return $this->staff($request, $response, 'pos.gastro.manage', AccessLevel::WRITE,
            fn (int $company, int $user): array => $this->orders->revoke($company, (int) $args['id']));
    }

    public function review(Request $request, Response $response, array $args): Response
    {
        return $this->staff($request, $response, 'pos.gastro', AccessLevel::WRITE,
            fn (int $company, int $user): array => $this->orders->review(
                $company, (int) $args['id'], $user, $args['decision'] === 'accept',
                RequestAuthorization::allows($request, 'stock', AccessLevel::READ),
            ));
    }

    public function menu(Request $request, Response $response): Response
    {
        return $this->run($response->withHeader('Referrer-Policy', 'no-referrer'),
            fn (): array => $this->orders->menu($request->getHeaderLine('X-Pos-Guest-Link')));
    }

    public function submit(Request $request, Response $response): Response
    {
        return $this->run($response->withHeader('Referrer-Policy', 'no-referrer'),
            fn (): array => $this->orders->submit($request->getHeaderLine('X-Pos-Guest-Link'), self::smallBody($request)), 201);
    }

    private function staff(Request $request, Response $response, string $permission, AccessLevel $level, callable $work, int $status = 200): Response
    {
        $actor = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
        $company = SupplierGuard::currentId($request);
        if (!RequestAuthorization::canUsePosSession($request)
            || $actor <= 0 || $company <= 0 || !RequestAuthorization::allows($request, $permission, $level)) {
            return Json::error($response, 'forbidden', 'K této operaci nemáte oprávnění.', 403);
        }
        return $this->run($response, fn (): array => $work($company, $actor), $status);
    }

    private function run(Response $response, callable $work, int $status = 200): Response
    {
        try {
            return Json::ok($response, $work(), $status);
        } catch (QuickReceiptException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (\Throwable $e) {
            if (TransactionFailure::lockConflict($e)) {
                return Json::error($response, 'pos_guest_busy', 'Objednávka se právě zpracovává. Zkuste to znovu.', 409);
            }
            throw $e;
        }
    }

    private static function smallBody(Request $request): array
    {
        if (PosGuestBodyLimitMiddleware::oversize($request)) {
            throw new QuickReceiptException('pos_guest_payload', 'Objednávka je příliš velká.', 413);
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            throw QuickReceiptException::validation('Požadavek nemá platný formát.', 'body');
        }
        return $body;
    }

    private static function requireStockIfNeeded(Request $request, mixed $source): void
    {
        if ($source === 'stock' && !RequestAuthorization::allows($request, 'stock', AccessLevel::READ)) {
            throw new QuickReceiptException('forbidden', 'Ke zveřejnění skladové nabídky nemáte oprávnění.', 403);
        }
    }
}
