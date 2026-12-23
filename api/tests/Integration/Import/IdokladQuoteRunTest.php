<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\License\CommercialFeatureAccess;
use PHPUnit\Framework\Attributes\Group;

/** Nabídky v celém běhu importu: samostatná volba, náhled a opakování bez duplicit. Syntetická data. */
#[Group('integration')]
final class IdokladQuoteRunTest extends IdokladImportTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->supplierIds as $sid) {
                $this->db->pdo()->prepare('DELETE FROM sales_quotes WHERE supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    public function testQuotesAreImportedOnceAndOnlyWhenSelected(): void
    {
        if (!$this->container->get(CommercialFeatureAccess::class)->isAvailable()) {
            $this->markTestSkipped('Testovací instalace nemá komerční moduly.');
        }
        $this->api['SalesOrders'] = [self::document(1, 'CN1', [self::line('Zboží', 1.0, 100.0)], ['State' => 1])];

        $valid = $this->api['SalesOrders'][0];
        $this->api['SalesOrders'][0]['Prices']['TotalWithVat'] = 999;
        $preview = $this->runImport(['include_quotes' => true, 'dry_run' => true]);
        self::assertStringContainsString('nesouhlasí', $preview);
        self::assertStringContainsString('odeslané 0', $preview);
        $this->api['SalesOrders'] = [$valid];
        $this->runImport();
        self::assertSame([], $this->rows('sales_quotes'));

        $preview = $this->runImport(['include_quotes' => true, 'dry_run' => true]);
        self::assertStringContainsString('Náhled stavů: koncept 0, odeslané 1', $preview);
        self::assertSame([], $this->rows('sales_quotes'));

        $first = $this->runImport(['include_quotes' => true]);
        $second = $this->runImport(['include_quotes' => true, 'incremental' => true]);

        self::assertStringContainsString('ověřte, jestli ji odběratel přijal', $first);
        self::assertStringContainsString('Cenové nabídky: vytvořeno 0, přeskočeno 1', $second);
        self::assertCount(1, $this->rows('sales_quotes'));
    }
}
