<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\License\SeatPolicy;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/v1/auth/api-me — connection-test pro API klienty (Make, Zapier, vlastní skripty).
 *
 * Funguje pro bearer i session auth. Vrátí:
 *   - user: { id, email, name, role, is_superadmin }
 *   - supplier: { id, company_name, display_name } — efektivní scope tokenu/session
 *   - auth_method: 'bearer' | 'session'
 *   - token: { id, name, prefix, scope, supplier_id, allow_payroll_submission_docs, allow_issued_invoice_edit,
 *              system_write, license_read_only, license_read_only_from, expires_at } | null
 *     (jen pro bearer)
 *   - myeet_license: { state, valid_until, readonly_until } | null — licence MyEET aktuální firmy
 */
final class ApiMeAction
{
    public function __construct(private readonly Connection $db) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (empty($user)) {
            return Json::error($response, 'unauthenticated', 'Nepřihlášený uživatel.', 401);
        }

        $supplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $supplier = null;
        if ($supplierId > 0) {
            $stmt = $this->db->pdo()->prepare('SELECT id, company_name, display_name FROM supplier WHERE id = ?');
            $stmt->execute([$supplierId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row) {
                $supplier = [
                    'id'           => (int) $row['id'],
                    'company_name' => $row['company_name'],
                    'display_name' => $row['display_name'],
                ];
            }
        }

        $method = RequestAuthorization::authMethod($request);
        $tokenOut = null;
        if ($method === 'bearer') {
            $tok = (array) $request->getAttribute(AuthMiddleware::ATTR_API_TOKEN, []);
            $tokenOut = [
                'id'         => (int) ($tok['id'] ?? 0),
                'name'       => $tok['name'] ?? null,
                'prefix'     => $tok['prefix'] ?? null,
                'scope'      => $tok['scope'] ?? null,
                'supplier_id' => $tok['supplier_id'] ?? null,
                'role_id'    => $tok['role_id'] ?? null,
                'role_name'  => $tok['role_name'] ?? null,
                // Volitelné schopnosti musí být vidět zvenčí. Bez nich se skript,
                // kterému chybí přístup, nemá čeho chytit — vypadá to jako prázdná
                // data, ne jako zavřený kanál.
                'allow_payroll_submission_docs' =>
                    RequestAuthorization::tokenAllowsPayrollSubmissionDocs($request),
                'allow_issued_invoice_edit' =>
                    RequestAuthorization::tokenAllowsIssuedInvoiceEdit($request),
                // Plný zápis platí, jen když ho token má a instance ho povoluje.
                'system_write' => RequestAuthorization::isSystemWriteToken($request),
                // Zápis pozastavený kvůli překročenému počtu uživatelů a termín,
                // od kterého k tomu dojde (unix timestamp).
                'license_read_only' => ($tok['license_read_only'] ?? false) === true,
                'license_read_only_from' => $this->licenseReadOnlyFrom($request, $tok),
                'expires_at' => $tok['expires_at'] ?? null,
            ];
        }

        return Json::ok($response, [
            'user' => [
                'id'    => (int) $user['id'],
                'email' => $user['email'],
                'name'  => $user['name'],
                'role'  => $user['role_summary'] ?? null,
                'is_superadmin' => (bool) ($user['is_superadmin'] ?? false),
            ],
            'supplier'    => $supplier,
            'auth_method' => $method,
            'token'       => $tokenOut,
            'myeet_license' => $this->myeetLicense($request),
        ]);
    }

    /** @param array<string,mixed> $token */
    private function licenseReadOnlyFrom(Request $request, array $token): ?int
    {
        return ($token['license_read_only'] ?? false) === true || SeatPolicy::isCountableToken($token)
            ? LicenseMiddleware::state($request)?->writeTokensReadOnlyFrom
            : null;
    }

    /** @return array{state: string, valid_until: int, readonly_until: int}|null */
    private function myeetLicense(Request $request): ?array
    {
        $license = $request->getAttribute(SupplierScopeMiddleware::ATTR_MYEET_LICENSE);
        return is_array($license) ? [
            'state' => (string) $license['state'],
            'valid_until' => (int) $license['valid_until'],
            'readonly_until' => (int) $license['readonly_until'],
        ] : null;
    }
}
