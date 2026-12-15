<?php

declare(strict_types=1);

namespace MyInvoice\Middleware;

use MyInvoice\Http\Json;
use MyInvoice\Http\RequestPath;
use Slim\Psr7\Factory\ResponseFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class PosGuestBodyLimitMiddleware implements MiddlewareInterface
{
    private const MAX_BYTES = 8192;

    public function __construct(private readonly ResponseFactory $responseFactory) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = RequestPath::normalize($request->getUri()->getPath());
        if (strtoupper($request->getMethod()) !== 'POST'
            || ($path !== '/api/public/pos-order/submit' && preg_match('#^/api/pos/gastro/tables/[0-9]+/guest-orders$#D', $path) !== 1)
            || !self::oversize($request)) {
            return $handler->handle($request);
        }

        return Json::error($this->responseFactory->createResponse(413), 'pos_guest_payload', 'Objednávka je příliš velká.', 413);
    }

    public static function oversize(ServerRequestInterface $request): bool
    {
        if ((int) $request->getHeaderLine('Content-Length') > self::MAX_BYTES) {
            return true;
        }

        $body = $request->getBody();
        $size = $body->getSize();
        if ($size !== null) {
            return $size > self::MAX_BYTES;
        }
        if (!$body->isSeekable()) {
            return true;
        }

        $position = $body->tell();
        $body->rewind();
        try {
            return strlen($body->read(self::MAX_BYTES + 1)) > self::MAX_BYTES;
        } finally {
            $body->seek($position);
        }
    }
}
