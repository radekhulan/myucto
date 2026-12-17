<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Service\Ares\CrpDphClient;
use MyInvoice\Service\Ares\VendorVatPayerResolver;
use MyInvoice\Service\Ares\ViesClient;
use MyInvoice\Service\Import\ClientResolver;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Odběratel fyzická osoba (OSVČ) při importu vydaných dokladů v přísném režimu:
 *
 *  - akademický titul před jménem i za ním („Ing. Marek Pokusný", „Pokusný Marek, Ph.D.")
 *    nesmí bránit spárování se stávající kartou podle čísla zákazníka ani podle jména,
 *  - stejné IČO a jiné DIČ (DIČ z rodného čísla na kartě, „CZ + IČO" na dokladu) spáruje
 *    stávající kartu s varováním, místo aby se založila duplicitní karta,
 *  - jiné IČO nebo DIČ cizího subjektu dál stávající kartu nespárují.
 *
 * ARES a VIES jsou offline, data jsou syntetická (IČO s platným kontrolním součtem),
 * všechno běží v transakci, kterou tearDown vrátí.
 */
#[Group('integration')]
final class ClientResolverPersonIdentityTest extends BankPostingTestCase
{
    private const KEY = '900222';
    private const IC = '91000017';
    private const OTHER_IC = '91000025';
    private const PERSON_DIC = 'CZ8001010006';

    private ClientResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $offline = new Config([
            'ares'   => ['api' => '', 'timeout' => 5, 'cache_ttl' => 86400],
            'vies'   => ['rest_api' => '', 'wsdl' => '', 'timeout' => 8, 'cache_ttl' => 86400],
            'crpdph' => ['endpoint' => '', 'timeout' => 8, 'cache_ttl' => 86400],
        ]);
        $ares = new AresClient($offline, $this->db, new NullLogger());
        $crpdph = new CrpDphClient($offline, $this->db, new NullLogger());
        $vies = new ViesClient($offline, $this->db, new NullLogger(), $ares, $crpdph);
        $clients = $this->container->get(ClientRepository::class);
        $this->resolver = new ClientResolver($this->db, $clients, $ares, $vies, new VendorVatPayerResolver($ares, $vies, $clients));
    }

    public function testTitleBeforeNameMatchesCardByCustomerNumber(): void
    {
        $card = $this->card('Pokusný Marek', city: 'Brno', zip: '60200');
        $this->saleInvoice(self::KEY, $card, 1000.0, 'proforma');

        $r = $this->resolver->resolve(
            ['company_name' => 'Ing. Marek Pokusný', 'city' => 'Olomouc', 'zip' => '77900'],
            $this->supplierId,
            strict: true,
            pairingKey: self::KEY,
        );

        self::assertFalse($r['created'], implode(' ', $r['warnings'] ?? []));
        self::assertSame($card, $r['id']);
        self::assertSame('pairing_key', $r['matched_by'] ?? null);
    }

    public function testTitleAfterNameMatchesPersonCardByName(): void
    {
        $card = $this->card('Marek Pokusný', city: 'Brno', zip: '60200');

        foreach (['Pokusný Marek, Ph.D.', 'doc. Ing. Marek Pokusný, CSc., MBA'] as $name) {
            $r = $this->resolver->resolve(['company_name' => $name, 'city' => 'Brno', 'zip' => '60200'], $this->supplierId, strict: true);
            self::assertFalse($r['created'], $name . ': ' . implode(' ', $r['warnings'] ?? []));
            self::assertSame($card, $r['id'], $name);
        }
    }

    public function testTitledCardMatchesDocumentWithoutTitle(): void
    {
        $card = $this->card('Ing. Marek Pokusný', city: 'Brno', zip: '60200');

        $r = $this->resolver->resolve(['company_name' => 'Pokusný Marek', 'city' => 'Brno', 'zip' => '60200'], $this->supplierId, strict: true);

        self::assertFalse($r['created']);
        self::assertSame($card, $r['id']);
    }

    public function testSameIcWithPersonDicMatchesExistingCardWithWarning(): void
    {
        $card = $this->card('Ing. Lukáš Pokus', ic: self::IC, dic: self::PERSON_DIC);

        $r = $this->resolver->resolve(
            ['company_name' => 'Ing. Lukáš Pokus', 'ic' => self::IC, 'dic' => 'CZ' . self::IC, 'country_iso2' => 'CZ'],
            $this->supplierId,
            strict: true,
        );

        self::assertFalse($r['created'], 'Stejné IČO a jiné DIČ OSVČ nesmí založit novou kartu.');
        self::assertSame($card, $r['id']);
        $warnings = implode(' ', $r['warnings'] ?? []);
        self::assertStringContainsString(self::PERSON_DIC, $warnings);
        self::assertStringContainsString('CZ' . self::IC, $warnings);
    }

    public function testSameIcWithPersonDicOnDocumentAndReorderedNameMatchesCard(): void
    {
        $card = $this->card('Pokus Lukáš', ic: self::IC, dic: 'CZ' . self::IC);

        $r = $this->resolver->resolve(
            ['company_name' => 'Ing. Lukáš Pokus', 'ic' => self::IC, 'dic' => self::PERSON_DIC],
            $this->supplierId,
            strict: true,
        );

        self::assertFalse($r['created']);
        self::assertSame($card, $r['id']);
        self::assertNotSame([], $r['warnings'] ?? []);
    }

    public function testCardWithMatchingDicWinsOverPersonDicVariant(): void
    {
        $this->card('Ing. Lukáš Pokus', ic: self::IC, dic: self::PERSON_DIC);
        $exact = $this->card('Ing. Lukáš Pokus', ic: self::IC, dic: 'CZ' . self::IC);

        $r = $this->resolver->resolve(
            ['company_name' => 'Ing. Lukáš Pokus', 'ic' => self::IC, 'dic' => 'CZ' . self::IC],
            $this->supplierId,
            strict: true,
        );

        self::assertSame($exact, $r['id']);
        self::assertSame([], $r['warnings'] ?? []);
    }

    public function testSameIcWithForeignSubjectDicStaysConflict(): void
    {
        $card = $this->card('Ing. Lukáš Pokus', ic: self::IC, dic: self::PERSON_DIC);

        $r = $this->resolver->resolve(
            ['company_name' => 'Ing. Lukáš Pokus', 'ic' => self::IC, 'dic' => 'CZ' . self::OTHER_IC],
            $this->supplierId,
            strict: true,
        );

        self::assertNotSame($card, $r['id'], 'DIČ jiného subjektu je dál rozpor.');
        self::assertStringContainsString('Nesoulad IČO', implode(' ', $r['warnings'] ?? []));
    }

    public function testSameIcWithPersonDicButDifferentNameStaysConflict(): void
    {
        $card = $this->card('Ing. Lukáš Pokus', ic: self::IC, dic: self::PERSON_DIC);

        $r = $this->resolver->resolve(
            ['company_name' => 'Jiná Osoba', 'ic' => self::IC, 'dic' => 'CZ' . self::IC],
            $this->supplierId,
            strict: true,
        );

        self::assertNotSame($card, $r['id'], 'Jiné DIČ bez shody jména identitu nepotvrzuje.');
    }

    public function testDifferentIcDoesNotMatch(): void
    {
        $card = $this->card('Ing. Lukáš Pokus', ic: self::IC, dic: self::PERSON_DIC);

        $r = $this->resolver->resolve(
            ['company_name' => 'Ing. Lukáš Pokus', 'ic' => self::OTHER_IC, 'dic' => 'CZ' . self::OTHER_IC],
            $this->supplierId,
            strict: true,
        );

        self::assertNotSame($card, $r['id'], 'Jiné IČO je jiný subjekt.');
        self::assertTrue($r['created']);
    }

    public function testPersonDicVariantRules(): void
    {
        $doc = ['ic' => self::IC, 'dic' => 'CZ' . self::IC];
        self::assertTrue(ClientResolver::personDicVariant($doc, ['ic' => self::IC, 'dic' => self::PERSON_DIC]));
        self::assertTrue(ClientResolver::personDicVariant($doc, ['ic' => self::IC, 'dic' => '520101123']), 'Rodné číslo do roku 1953 má 9 číslic.');
        self::assertTrue(ClientResolver::personDicVariant($doc, ['ic' => self::IC, 'dic' => 'CZ8001010040']), 'Zbytek 10 má kontrolní číslici 0.');
        self::assertFalse(ClientResolver::personDicVariant($doc, ['ic' => self::OTHER_IC, 'dic' => self::PERSON_DIC]), 'Jiné IČO.');
        self::assertFalse(ClientResolver::personDicVariant($doc, ['dic' => self::PERSON_DIC]), 'Karta bez IČO.');
        self::assertFalse(ClientResolver::personDicVariant($doc, ['ic' => self::IC, 'dic' => 'CZ8001010007']), 'Neplatné rodné číslo.');
        self::assertFalse(ClientResolver::personDicVariant($doc, ['ic' => self::IC, 'dic' => 'CZ699000123']), 'Skupinové DIČ.');
        self::assertFalse(ClientResolver::personDicVariant($doc, ['ic' => self::IC, 'dic' => 'SK8001010006']), 'Zahraniční DIČ.');
        self::assertFalse(
            ClientResolver::personDicVariant(['ic' => self::IC, 'dic' => 'CZ8001010017'], ['ic' => self::IC, 'dic' => self::PERSON_DIC]),
            'Dvě různá DIČ z rodného čísla.',
        );
    }

    private function card(string $name, ?string $ic = null, ?string $dic = null, string $city = 'Praha', string $zip = '11000'): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, ic, dic, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, ?, ?, "Ulice 1", ?, ?, ?, "odberatel@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $name, $ic, $dic, $city, $zip, $this->czId, $this->currencyId]);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
