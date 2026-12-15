<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\License\LicenseConsistency;
use MyInvoice\Service\Mobile\QuickReceiptException;

final class PosCommercialLicense
{
    public function __construct(
        private readonly CommercialFeatureAccess $commercial,
        private readonly LicenseConsistency $consistency,
    ) {}

    public function requireNewSale(): void
    {
        if (!$this->commercial->isAvailable() || !$this->consistency->allowsCommercial()) {
            throw new QuickReceiptException(
                'license_commercial_feature_unavailable',
                'Prodejní pokladna vyžaduje aktivní komerční licenci MyÚčto.',
                403,
            );
        }
    }
}
