<?php

declare(strict_types=1);

namespace MyInvoice\Action\Eet;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Demo\AppDemoAccess;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Eet\EetCertificateVault;
use MyInvoice\Service\Eet\EetDeviceRepository;
use MyInvoice\Service\Eet\EetSettingsService;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\Mobile\PosOfflineAuthorization;
use MyInvoice\Service\Mobile\PosStockWarehouses;
use MyInvoice\Service\Mobile\QuickReceiptService;
use MyInvoice\Service\Pos\PosDeviceProfile;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Schopnosti modulu EET pro web i budoucí mobil: stav, režim, podporované
 * a nepodporované scénáře, verze kontraktu a efektivní práva uživatele.
 * Starší klient podle `contract_version` a seznamů pozná, co neumí.
 */
final class EetCapabilitiesAction
{
    public const CONTRACT_VERSION = '2026-10.7';
    public const SUPPORTED_SCENARIOS = ['cash', 'card_terminal_confirmed', 'qr_in_person', 'refund', 'correction', 'foreign_currency', 'credit_note_refund',
        'credit', 'external_recording', 'delegation'];
    public const UNSUPPORTED_SCENARIOS = ['security_deposit'];

    public function __construct(
        private readonly EetSettingsService $settings,
        private readonly EetCertificateVault $certificates,
        private readonly CommercialFeatureAccess $commercial,
        private readonly EetDeviceRepository $devices,
        private readonly AppDemoAccess $appDemo,
        private readonly QuickReceiptService $receipts,
        private readonly PosStockWarehouses $warehouses,
        private readonly PosOfflineAuthorization $offline,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $canReadEet = RequestAuthorization::allows($request, 'eet', AccessLevel::READ);
        $canUsePosSession = RequestAuthorization::canUsePosSession($request);
        $canReadGastro = $canUsePosSession && RequestAuthorization::allows($request, 'pos.gastro', AccessLevel::READ);
        $canReadKitchen = $canUsePosSession && RequestAuthorization::allows($request, 'pos.kitchen', AccessLevel::READ);
        if (!$canReadEet && !$canReadGastro && !$canReadKitchen) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $settings = $canReadEet ? $this->settings->get($supplierId) : [
            'enabled' => false, 'environment' => 'playground', 'regime' => 'eet_off',
            'eic' => null, 'active_from' => null, 'default_device_id' => null,
        ];
        $certificate = $canReadEet ? $this->certificates->activeMetadata(
            $supplierId,
            (string) $settings['environment'],
            is_string($settings['eic']) ? $settings['eic'] : null,
        ) : null;

        $active = array_values(array_filter($this->devices->listFor($supplierId),
            static fn (array $d): bool => $d['active'] && ($canReadEet
                || ($canReadKitchen && $d['pos_profile'] === PosDeviceProfile::Kitchen->value)
                || ($canReadGastro && $d['pos_profile'] === PosDeviceProfile::Gastro->value)),
        ));
        $lastSales = $canReadEet ? $this->devices->lastSales(
            $supplierId, array_map(static fn (array $d): int => (int) $d['id'], $active),
        ) : [];
        $isAppDemo = EetActionSupport::userId($request) === $this->appDemo->accountId();
        $canIssueReceipt = $canReadEet && RequestAuthorization::canIssueQuickReceipt($request);
        $canManageReceiptQr = $canReadEet && !$isAppDemo && RequestAuthorization::canManageQuickReceiptQr($request);
        $canOfferReceiptQr = $canManageReceiptQr && $this->receipts->hasQrBankAccount($supplierId);
        $receiptChannels = $canIssueReceipt ? array_values(array_filter(QuickReceiptService::CHANNELS,
            static fn (string $channel): bool => $channel !== QuickReceiptService::QR_CHANNEL || $canOfferReceiptQr,
        )) : [];

        $canAuthorizeOffline = $canIssueReceipt && $canUsePosSession;
        $canLeaseWarehouse = $canAuthorizeOffline && $this->warehouses->stockEnabled($supplierId);
        $userId = EetActionSupport::userId($request);

        return Json::ok($response, [
            'contract_version' => self::CONTRACT_VERSION,
            'enabled' => $settings['enabled'],
            'environment' => $settings['environment'],
            'regime' => $settings['regime'],
            'eic' => $settings['eic'],
            'active_from' => $settings['active_from'],
            'active_to' => $settings['active_to'] ?? null,
            'supported_scenarios' => self::SUPPORTED_SCENARIOS,
            'mobile_receipt_channels' => $receiptChannels,
            'mobile_receipt_cancel' => $canManageReceiptQr,
            'mobile_receipt_recovery' => $canReadEet,
            'unsupported_scenarios' => self::UNSUPPORTED_SCENARIOS,
            'permissions' => EetActionSupport::permissions($request),
            'default_device_id' => $settings['default_device_id'],
            // Výběr zařízení pro obsluhu bez práva `eet.settings`: jen aktivní a bez čítače řady
            // (`next_sequence`). Poslední přidělené číslo a čas té tržby vidí tentýž uživatel
            // i v seznamu tržeb (`GET /api/eet/records`, stejné právo `eet` ke čtení).
            'devices' => array_map(
                fn (array $d): array => [
                    'id' => $d['id'], 'code' => $d['code'], 'name' => $d['name'],
                    'unit_id' => $d['unit_id'], 'unit_number' => $d['unit_number'], 'unit_name' => $d['unit_name'],
                    'unit_valid_from' => $d['unit_valid_from'], 'unit_valid_to' => $d['unit_valid_to'],
                    'pos_profile' => $d['pos_profile'],
                    'cash_register_id' => $canReadEet ? $d['cash_register_id'] : null,
                    'stock_warehouse_id' => $canReadEet ? $d['stock_warehouse_id'] : null,
                    'stock_warehouse_name' => $canReadEet ? $d['stock_warehouse_name'] : null,
                    'stock_warehouse_available' => $canReadEet && $d['stock_warehouse_available'],
                    'delegation' => $canReadEet ? $d['delegation'] : 'none',
                    'delegating_eic' => $canReadEet ? $d['delegating_eic'] : null,
                    'last_sequence_number' => $lastSales[$d['id']]['sequence_number'] ?? null,
                    'last_sale_at' => $lastSales[$d['id']]['sale_at'] ?? null,
                ] + ($canLeaseWarehouse && $d['pos_profile'] !== PosDeviceProfile::Kitchen->value && $d['stock_warehouse_available']
                    ? $this->warehouses->lease($supplierId, (int) $userId, $d['id'], $d['stock_warehouse_id'])
                    : [])
                  + ($canAuthorizeOffline && $d['pos_profile'] !== PosDeviceProfile::Kitchen->value && $d['cash_register_id'] !== null
                    ? $this->offline->issue($supplierId, (int) $userId, $d['id'], $d['cash_register_id'])
                    : []),
                $active,
            ),
            'has_active_certificate' => $certificate !== null,
            'certificate_expires_at' => $certificate['not_after'] ?? null,
            'commercial_license' => $this->commercial->isAvailable(),
        ]);
    }
}
