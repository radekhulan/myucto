<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\IdokladImportService;
use PHPUnit\Framework\TestCase;

final class IdokladBankAccountMappingTest extends TestCase
{
    public function testMatchesSingleAccountByNumberAndIbanBankCode(): void
    {
        $external = [
            'AccountNumber' => '1000000005',
            'Iban' => 'CZ0001000000001000000005',
        ];
        $candidates = [
            ['id' => 10, 'account_number' => '1000000005', 'bank_code' => '0100', 'iban' => null],
            ['id' => 20, 'account_number' => '1000000005', 'bank_code' => '2010', 'iban' => null],
        ];

        self::assertSame(
            ['currency_id' => 10, 'status' => 'matched'],
            IdokladImportService::matchExternalBankAccount($external, $candidates),
        );
    }

    public function testReportsAmbiguousNumberWithoutBankIdentification(): void
    {
        $external = ['AccountNumber' => '1000000005', 'Iban' => ''];
        $candidates = [
            ['id' => 10, 'account_number' => '1000000005', 'bank_code' => '0100', 'iban' => null],
            ['id' => 20, 'account_number' => '1000000005', 'bank_code' => '2010', 'iban' => null],
        ];

        self::assertSame(
            ['currency_id' => null, 'status' => 'ambiguous'],
            IdokladImportService::matchExternalBankAccount($external, $candidates),
        );
    }

    public function testReportsUnmatchedAccount(): void
    {
        self::assertSame(
            ['currency_id' => null, 'status' => 'unmatched'],
            IdokladImportService::matchExternalBankAccount(
                ['AccountNumber' => '1000000005'],
                [['id' => 10, 'account_number' => '1000000006', 'bank_code' => '0100', 'iban' => null]],
            ),
        );
    }

    /**
     * Název účtu z iDokladu je volný text bez délky; zápis do `external_bank_account_mappings`
     * (name VARCHAR(100), account_number/iban VARCHAR(50)) nesmí skončit chybou 1406.
     */
    public function testMappingTextsFitColumnsWithoutTruncatingIdentifiers(): void
    {
        $texts = IdokladImportService::bankAccountMappingTexts([
            'Name' => 'Provozní účet ' . str_repeat('pro platby dodavatelům ', 10),
            'AccountNumber' => str_repeat('1', 51),
            'Iban' => ' CZ0001000000001000000005 ',
        ]);

        self::assertSame(100, mb_strlen((string) $texts['name']));
        self::assertStringStartsWith('Provozní účet pro platby', (string) $texts['name']);
        self::assertNull($texts['account_number'], 'useknuté číslo účtu by patřilo jinému účtu');
        self::assertSame('CZ0001000000001000000005', $texts['iban']);
        self::assertSame(['account_number' => null, 'iban' => null, 'name' => null], IdokladImportService::bankAccountMappingTexts([]));
    }
}
