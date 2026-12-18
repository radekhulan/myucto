<?php

declare(strict_types=1);

namespace MyInvoice\Action\License;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Middleware\RateLimitMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\System\ManagedModeGuard;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class LicenseSummaryAction
{
    public function __construct(
        private readonly LicenseService $license,
        private readonly ManagedModeGuard $managed,
        private readonly RateLimitMiddleware $rateLimit,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)
            || !RequestAuthorization::isSuperadmin($request)
            || !$this->managed->isManaged()) {
            return Json::error($response, 'forbidden', 'Pouze správce hostované instalace.', 403);
        }

        if ($this->rateLimit->consume('rl:license:paid-capacity-watch', 1, 60) === null) {
            $this->license->refreshPaidCapacityIfChanged();
            $state = $this->license->current();
        } else {
            $state = LicenseMiddleware::state($request) ?? $this->license->current();
        }

        return Json::ok($response, $state->toMeSummary());
    }
}
