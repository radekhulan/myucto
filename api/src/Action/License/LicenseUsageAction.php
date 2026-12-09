<?php

declare(strict_types=1);

namespace MyInvoice\Action\License;

use MyInvoice\Http\Json;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\License\LicenseUsageOverview;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/admin/users/license-usage (záložka Licence v Uživatelích)
 * a GET /api/license-usage (veřejné API, MCP): přehled využití licence.
 *
 * Jen pro superadmina, stejně jako správa uživatelů: počty míst a seznam
 * uživatelů jsou věc majitele instalace.
 */
final class LicenseUsageAction
{
    public function __construct(private readonly LicenseUsageOverview $overview) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSuperadmin($request)) {
            return Json::error($response, 'forbidden_permission', 'Pouze superadmin.', 403);
        }

        return Json::ok($response, $this->overview->overview());
    }
}
