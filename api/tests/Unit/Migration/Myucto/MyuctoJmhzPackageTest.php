<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Myucto;

use MyInvoice\Service\Migration\Myucto\MyuctoJmhzPackage;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecPackageCatalog;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class MyuctoJmhzPackageTest extends TestCase
{
    private const KEY = 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.11_manifest-v1';
    private const HASH = '39bb516b4fff204c44f0b8a6b9e0ec40601ef73af79460bdf937777e046c00d8';

    public function testBackupWithOriginalDecemberCatalogStillLoads(): void
    {
        $catalog = new JmhzSpecPackageCatalog();
        $key = 'jmhz-xsd-1.4.3.6_dictionary-1.4.1.6_controls-source-1.4.2.12_manifest-v1';
        $hash = '2d73a43d98d8d6954fbaa54e718eaddc8578dba9a698911895c0f9886e8e4350';
        $payload = $catalog->load(JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY)['payload'];
        $payload['package_key'] = $key;
        $payload['sources'][1]['sha256'] = '68922dbe2b92046b0e69baaa3619e5227c3ab90c5a3275b254eadd11ae7d0ed4';
        $manifest = ['manifest_sha256' => $hash, 'payload' => $payload];

        $restored = MyuctoJmhzPackage::load($key, $hash, CanonicalJson::encode($manifest));
        self::assertSame(CanonicalJson::encode($manifest), CanonicalJson::encode($restored));
    }

    public function testRestoresTheOriginalManifestWithoutRepinningTheApplication(): void
    {
        $manifest = self::previous();
        $restored = MyuctoJmhzPackage::load(self::KEY, self::HASH, CanonicalJson::encode($manifest));
        self::assertSame(CanonicalJson::encode($manifest), CanonicalJson::encode($restored));
        self::assertNotSame(self::KEY, JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY);
    }

    public function testChangedPayloadCannotUseTheOriginalDigest(): void
    {
        $manifest = self::previous();
        $manifest['payload']['versions']['instructions'] = 'tampered';
        $this->expectException(UnexpectedValueException::class);
        MyuctoJmhzPackage::load(self::KEY, self::HASH, CanonicalJson::encode($manifest));
    }

    public function testArchiveCannotChooseItsOwnDigest(): void
    {
        $manifest = self::previous();
        $manifest['payload']['versions']['instructions'] = 'tampered';
        $manifest['manifest_sha256'] = hash('sha256', CanonicalJson::encode($manifest['payload']));
        $this->expectException(UnexpectedValueException::class);
        MyuctoJmhzPackage::load(self::KEY, $manifest['manifest_sha256'], CanonicalJson::encode($manifest));
    }

    public function testCurrentPackageStillUsesBundledSources(): void
    {
        $current = MyuctoJmhzPackage::load(
            JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY,
            JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
            null,
        );
        self::assertSame(JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256, $current['manifest_sha256']);
    }

    private static function previous(): array
    {
        $payload = (new JmhzSpecPackageCatalog())->load(JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY)['payload'];
        $payload['package_key'] = self::KEY;
        $payload['versions']['control_catalog'] = '1.4.2.11';
        $payload['versions']['instructions'] = '1.4.13';
        $payload['sources'][1] = [
            'role' => 'control_catalog_source',
            'filename' => 'Katalog kontrol MH(public)_1.4.2.11.xlsx',
            'sha256' => 'e5b664c135b63774b555e067c5ed83991bd919f023f3f577bcfafd030b441b62',
        ];

        return ['manifest_sha256' => self::HASH, 'payload' => $payload];
    }
}
