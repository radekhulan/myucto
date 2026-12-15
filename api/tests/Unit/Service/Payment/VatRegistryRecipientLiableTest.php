<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Payment;

use MyInvoice\Service\Payment\VatRegistryAccountCheck;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Ručení za daň dodavatele (§ 109) a zvláštní způsob zajištění daně (§ 109a) se týká
 * jen příjemce, který byl k DUZP plátcem. Platební příkaz i QR podle toho nabízí
 * potvrzení rizika účtu a dělenou úhradu.
 */
final class VatRegistryRecipientLiableTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE supplier (id INT, is_vat_payer INT, is_identified INT)');
        $this->pdo->exec('CREATE TABLE supplier_vat_status_history (id INT, supplier_id INT, effective_from TEXT, is_vat_payer INT, is_identified INT)');
        // Dnes plátce, do konce roku 2026 identifikovaná osoba.
        $this->pdo->exec('INSERT INTO supplier VALUES (7, 1, 0)');
        $this->pdo->exec("INSERT INTO supplier_vat_status_history VALUES (1, 7, '1900-01-01', 0, 1), (2, 7, '2027-01-01', 1, 0)");
    }

    public function testRecipientNotPayerAtTaxDateIsNotLiable(): void
    {
        self::assertFalse(VatRegistryAccountCheck::recipientLiable($this->pdo, 7, ['tax_date' => '2026-11-30', 'issue_date' => '2027-01-05']));
    }

    public function testRecipientPayerAtTaxDateIsLiable(): void
    {
        self::assertTrue(VatRegistryAccountCheck::recipientLiable($this->pdo, 7, ['tax_date' => '2027-01-02', 'issue_date' => '2026-12-28']));
    }

    public function testIssueDateIsFallbackWithoutTaxDate(): void
    {
        self::assertFalse(VatRegistryAccountCheck::recipientLiable($this->pdo, 7, ['tax_date' => null, 'issue_date' => '2026-06-01']));
    }
}
