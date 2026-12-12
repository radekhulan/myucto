<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use PHPUnit\Framework\TestCase;

/**
 * Odkaz čerpání zdroje modulu fondů v kontrole strážce ({@see NonprofitGiftElectionGuard} releaseError). Výpočet
 * odmítne čerpání cizího přijetí dřív (NonprofitTaxRules::fundReceipt nad příznakem snímku), takže integrační
 * scénář k této větvi nedojde; strážce ji drží nad živým deníkem (příznak převodu z řádků fondu) a test ji hlídá přímo.
 */
final class NonprofitGiftReleaseErrorTest extends TestCase
{
    private static function error(array $release, array $lines): ?string
    {
        $method = new \ReflectionMethod(NonprofitGiftElectionGuard::class, 'releaseError');
        return $method->invoke(null, $release, $lines, []);
    }

    public function testCapitalReleaseMustReferenceTheReceiptOfItsSource(): void
    {
        $lines = [10 => ['carried' => false, 'account_code' => '911', 'entry_date' => '2026-02-01', 'from_profit' => false],
            11 => ['carried' => false, 'account_code' => '911', 'entry_date' => '2026-01-15', 'from_profit' => false],
            12 => ['carried' => true, 'account_code' => '911', 'entry_date' => '2026-01-01', 'from_profit' => false],
            13 => ['carried' => false, 'account_code' => '911', 'entry_date' => '2025-12-01', 'from_profit' => false]];
        $release = ['source_line' => 10, 'fund_line' => null, 'date' => '2026-06-01', 'returned' => false, 'title' => 'gift', 'documented' => true];
        self::assertNull(self::error(['origin' => 10] + $release, $lines), 'Vlastní přijetí zdroje.');
        self::assertSame('Čerpání fondu musí odkazovat na přijetí, ze kterého modul fondů čerpá.', self::error(['origin' => 11] + $release, $lines));
        // Zdroj na převedeném počátečním stavu smí odkazovat na dřívější přijetí téže analytiky.
        self::assertNull(self::error(['origin' => 13, 'source_line' => 12] + $release, $lines));
    }
}
