<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MyeetRenewal
{
    private const PRODUCTION_ORIGIN = 'https://myucto.cz';

    public function __construct(
        private readonly Connection $db,
        private readonly Config $config,
        private readonly UserSupplierRepository $memberships,
        private readonly SupplierAccessResolver $access,
    ) {}

    /** @param list<int> $supplierIds @return array{order_id: string, user_id: int, supplier_id: int, sandbox: bool}|null */
    public function order(Request $request, ?array $supplierIds = null): ?array
    {
        $orders = $this->orders($request, $supplierIds);
        return count($orders) === 1 ? reset($orders) : null;
    }

    /** @param list<int>|null $supplierIds @return array<int, array{order_id: string, user_id: int, supplier_id: int, sandbox: bool}> */
    public function orders(Request $request, ?array $supplierIds = null): array
    {
        $userId = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
        if (!$this->available($request) || $userId <= 0) {
            return [];
        }
        $allowedIds = $this->memberships->allowedSupplierIds($userId);
        $supplierIds = $supplierIds === null ? $allowedIds : array_values(array_intersect($supplierIds, $allowedIds));
        // Obnovit jde zablokovanou firmu i firmu v ochranné lhůtě jen pro čtení.
        $supplierIds = $this->access->renewableMyeetSupplierIds($request, $supplierIds);
        if ($supplierIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($supplierIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT order_id, supplier_id FROM myeet_checkouts
               WHERE user_id = ? AND supplier_id IN ($marks) AND sale_managed = 1
               ORDER BY created_at DESC, order_id DESC"
        );
        $stmt->execute([$userId, ...$supplierIds]);
        $orders = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $order) {
            $supplierId = (int) $order['supplier_id'];
            $orders[$supplierId] ??= [
                'order_id' => $order['order_id'],
                'user_id' => $userId,
                'supplier_id' => $supplierId,
                'sandbox' => $this->config->get('myeet.sandbox', true),
            ];
        }
        return $orders;
    }

    private function available(Request $request): bool
    {
        $host = strtolower((string) parse_url((string) $this->config->get('app.url', ''), PHP_URL_HOST));
        $sandbox = $this->config->get('myeet.sandbox', true);
        return RequestAuthorization::isSessionAuth($request)
            && $this->config->get('myeet.sale_managed', false) === true
            && is_bool($sandbox) && ($sandbox ? $host !== 'eet.myucto.online' : $host === 'eet.myucto.online')
            && $host !== '' && strtolower($request->getUri()->getHost()) === $host
            && strlen((string) $this->config->get('myeet.license_sync_token', '')) >= 32
            && $this->saleOrigin() !== null;
    }

    /** @param array{order_id: string, user_id: int, supplier_id: int, sandbox: bool} $order */
    public function paymentUrl(array $order): ?string
    {
        $origin = $this->saleOrigin();
        if ($origin === null) {
            return null;
        }
        $curl = curl_init($origin . '/ajax/myeet-renewal.php');
        curl_setopt_array($curl, [
            CURLOPT_POSTFIELDS => json_encode($order, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'Accept: application/json', 'Content-Type: application/json',
                'X-Myeet-License-Token: ' . $this->config->get('myeet.license_sync_token'),
            ],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        $json = curl_exec($curl);
        if (!is_string($json) || (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return null;
        }
        $url = json_decode($json, true)['data']['url'] ?? null;
        return is_string($url) && preg_match('~^' . preg_quote($origin, '~') . '/akce\\?t=[a-f0-9]{48}$~D', $url) === 1
            ? $url : null;
    }

    private function saleOrigin(): ?string
    {
        if ($this->config->get('myeet.sandbox', true) === false) {
            return self::PRODUCTION_ORIGIN;
        }
        $origin = strtolower((string) $this->config->get('myeet.renewal_sandbox_origin', ''));
        if (preg_match('~^https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?$~D', $origin) !== 1
            || in_array(parse_url($origin, PHP_URL_HOST), ['myucto.cz', 'www.myucto.cz'], true)) {
            return null;
        }
        return $origin;
    }
}
