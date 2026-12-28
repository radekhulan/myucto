<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Tax\Return\TaxLossService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Finalizace přiznání jedné firmy nesmí zamknout uplatněné ztráty ostatních firem. */
#[Group('integration')]
final class TaxLossLockScopeTest extends TestCase
{
    private Connection $db;
    private ?Connection $other = null;
    /** @var list<array{supplier:int,application:int}> */
    private array $firms = [];

    protected function setUp(): void
    {
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        for ($i = 0; $i < 3; $i++) {
            $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,taxpayer_type)
                SELECT 'Synthetic loss','Test 1','Test','10000','loss-scope@example.com',country_id,default_currency_id,default_vat_rate_id,'po' FROM supplier ORDER BY id LIMIT 1");
            $supplier = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO tax_losses(supplier_id,taxpayer_type,origin_year,amount) VALUES (?,'po',2023,100000)")->execute([$supplier]);
            $pdo->prepare("INSERT INTO tax_loss_applications(supplier_id,taxpayer_type,loss_id,applied_year,amount) VALUES (?,'po',?,2024,1000)")
                ->execute([$supplier, (int) $pdo->lastInsertId()]);
            $this->firms[] = ['supplier' => $supplier, 'application' => (int) $pdo->lastInsertId()];
        }
        $pdo->commit();
        $this->other = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        $this->other->pdo()->exec('SET SESSION innodb_lock_wait_timeout=1');
    }

    protected function tearDown(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($this->other !== null) {
            if ($this->other->pdo()->inTransaction()) $this->other->pdo()->rollBack();
            $this->other->close();
        }
        foreach ($this->firms as $firm) {
            foreach (['tax_loss_applications', 'tax_losses'] as $table) {
                $pdo->prepare('DELETE FROM ' . $table . ' WHERE supplier_id=?')->execute([$firm['supplier']]);
            }
            $pdo->prepare('DELETE FROM supplier WHERE id=?')->execute([$firm['supplier']]);
        }
    }

    public function testAllocationOfOneCompanyLeavesTheOthersWritable(): void
    {
        [$reader, , $writer] = $this->firms;
        $this->db->pdo()->beginTransaction();
        $losses = new TaxLossService($this->db, new TaxConstantsRepository($this->db));
        $plan = $losses->allocationPlan($reader['supplier'], 'po', 2025, 0, null, null);
        self::assertSame($reader['supplier'], $plan['supplier_id']);

        $pdo = $this->other->pdo();
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE tax_loss_applications SET amount=2000 WHERE id=?');
        $update->execute([$writer['application']]);
        self::assertSame(1, $update->rowCount());
    }

    /** Uzamčení přiznání dvou firem se nesmí potkat: obě by držely stejnou mezeru indexu ztrát a skončily deadlockem. */
    public function testReturnsAreLockedOneAtATimeAcrossCompanies(): void
    {
        $service = Bootstrap::buildContainer()->get(TaxReturnService::class);
        $run = new \ReflectionMethod($service, 'oneAtATime');
        $used = $this->other->pdo()->prepare('SELECT IS_USED_LOCK(?) IS NOT NULL');
        $held = function () use ($used): bool {
            $used->execute([NamedLockName::for($this->other, 'tax_return_lock')]);
            $value = (bool) $used->fetchColumn();
            $used->closeCursor();
            return $value;
        };
        self::assertTrue($run->invoke($service, $held));
        self::assertFalse($held());
        try {
            $run->invoke($service, static fn () => throw new \DomainException('stop'));
            self::fail('Chyba operace se má předat dál.');
        } catch (\DomainException) {
            self::assertFalse($held());
        }
    }
}
