<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth\Tokens;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\SystemWriteTokenFeature;
use MyInvoice\Service\License\LicenseState;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/auth/tokens — výpis vlastních API tokenů (bez plaintextu).
 *
 * `system_write_available` říká formuláři, zda instance povoluje plný zápis (#371).
 */
final class ListTokensAction
{
    public function __construct(
        private readonly ApiTokenService $tokens,
        private readonly SystemWriteTokenFeature $systemWrite,
        private readonly SupplierAccessResolver $access,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) {
            return Json::error($response, 'unauthenticated', 'Nepřihlášený uživatel.', 401);
        }

        $tokens = $this->tokens->listForUser($userId);
        // Token firmy se skončenou licencí MyEET nefunguje, ale zůstává v seznamu, aby ho šlo
        // zrušit; po obnově licence by jinak tiše začal znovu platit.
        $ids = $this->access->expiredMyeetSupplierIds($request, array_map('intval', array_column($tokens, 'supplier_id')));
        foreach ($tokens as &$token) {
            $token['supplier_blocked'] = $token['supplier_id'] !== null && in_array((int) $token['supplier_id'], $ids, true);
        }
        unset($token);
        return Json::ok($response, [
            'tokens' => $tokens,
            'system_write_available' => $this->systemWrite->isEnabled(),
            'write_tokens_counted' => LicenseMiddleware::state($request)?->boolParam(LicenseState::PARAM_COUNT_WRITE_TOKENS_AS_SEATS) ?? false,
            'write_tokens_read_only_from' => LicenseMiddleware::state($request)?->writeTokensReadOnlyFrom,
            'roles' => RequestAuthorization::allows($request, 'profile.tokens', AccessLevel::WRITE)
                ? $this->tokens->assignableRoles() : [],
        ]);
    }
}
