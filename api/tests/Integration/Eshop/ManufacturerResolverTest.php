<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Eshop;

use MyInvoice\Service\Eshop\ManufacturerResolver;
use MyInvoice\Tests\Integration\Stock\StockTestCase;

final class ManufacturerResolverTest extends StockTestCase
{
    private function manufacturer(int $supplierId, string $code, string $name): int
    {
        $this->db->pdo()->prepare('INSERT INTO manufacturers (supplier_id, code, name) VALUES (?, ?, ?)')->execute([$supplierId, $code, $name]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function testFindsByNameIgnoringCaseAndSurroundingSpaces(): void
    {
        $sid = $this->createSupplier();
        $id = $this->manufacturer($sid, 'FIKTIVNI-MODA', 'Fiktivní Móda');
        $resolver = $this->container->get(ManufacturerResolver::class);

        $found = $resolver->findByNames($sid, ['  fiktivní MÓDA ', 'Neznámý výrobce']);

        self::assertSame([ManufacturerResolver::key('Fiktivní Móda') => $id], $found);
        self::assertSame(['FIKTIVNI-MODA' => $id], $resolver->findByCodes($sid, [' FIKTIVNI-MODA ', 'JINY']));
    }

    public function testNameDifferingOnlyInDiacriticsReusesExistingManufacturer(): void
    {
        $sid = $this->createSupplier();
        $id = $this->manufacturer($sid, 'FIKTIVNI-MODA', 'Fiktivni Moda');
        $resolver = $this->container->get(ManufacturerResolver::class);

        self::assertSame([ManufacturerResolver::key('Fiktivní Móda') => $id], $resolver->resolveNames($sid, ['Fiktivní Móda'], true));
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM manufacturers WHERE supplier_id = ?');
        $stmt->execute([$sid]);
        self::assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testCreatesMissingManufacturerWithUniqueCodeOnlyWhenAllowed(): void
    {
        $sid = $this->createSupplier();
        $taken = $this->manufacturer($sid, 'NOVA-ZNACKA', 'Úplně jiná značka');
        $resolver = $this->container->get(ManufacturerResolver::class);

        self::assertSame([], $resolver->resolveNames($sid, ['Nová značka'], false));

        $created = $resolver->resolveNames($sid, ['Nová značka', 'nová ZNAČKA'], true);
        self::assertCount(1, $created);
        $id = $created[ManufacturerResolver::key('Nová značka')];
        self::assertNotSame($taken, $id);
        $stmt = $this->db->pdo()->prepare('SELECT code, name FROM manufacturers WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$sid, $id]);
        self::assertSame(['code' => 'NOVA-ZNACKA-2', 'name' => 'Nová značka'], $stmt->fetch(\PDO::FETCH_ASSOC));

        self::assertSame($created, $resolver->resolveNames($sid, ['NOVÁ ZNAČKA'], true));
    }

    public function testManufacturersOfOtherCompanyAreInvisible(): void
    {
        $own = $this->createSupplier();
        $foreign = $this->createSupplier();
        $foreignId = $this->manufacturer($foreign, 'SDILENA', 'Sdílená značka');
        $resolver = $this->container->get(ManufacturerResolver::class);

        self::assertSame([], $resolver->findByNames($own, ['Sdílená značka']));
        self::assertSame([], $resolver->findByCodes($own, ['SDILENA']));

        $created = $resolver->resolveNames($own, ['Sdílená značka'], true);
        $ownId = $created[ManufacturerResolver::key('Sdílená značka')];
        self::assertNotSame($foreignId, $ownId);
        $stmt = $this->db->pdo()->prepare('SELECT supplier_id, code FROM manufacturers WHERE id = ?');
        $stmt->execute([$ownId]);
        self::assertSame(['supplier_id' => $own, 'code' => 'SDILENA-ZNACKA'], array_map(
            static fn ($value) => is_numeric($value) ? (int) $value : $value, $stmt->fetch(\PDO::FETCH_ASSOC)));
    }
}
