<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 5: zákonné rezervy a opravné položky (zákon č. 593/1992 Sb.) proti
 * účetním (daňově neuznatelným § 25 odst. 1 písm. i) ZDP).
 *
 * - zákonná OP k pohledávce (558, § 8a: 50 % po 18 měsících; § 8c: drobná pohledávka
 *   do 30 000 Kč, od 1. 1. 2026 do 50 000 Kč, 100 % po 12 měsících) a zákonná rezerva
 *   na opravy (552, § 7) jsou daňovým nákladem;
 * - účetní OP (559) a účetní rezerva (554) jsou nedaňové a jdou na ř. 40;
 * - jejich rozpuštění v dalším roce snižuje VH podle § 23 odst. 3 písm. c) bodu 3 ZDP
 *   a patří na ř. 112 (pokyny: částky podle § 23 odst. 3 písm. c), zvláštní příloha
 *   podle bodů), ne jako záporná částka na ř. 40 („Částky na řádcích 20 až 170 nemohou
 *   nabývat záporných hodnot").
 */
#[Group('integration')]
final class DppoGoldenProvisionsTest extends DppoGoldenTestCase
{
    /** @var array<int,int> */
    private array $periodIds = [];

    /**
     * Pohledávky z roku 2024: R1 25 000 (splatná 30. 6. 2024), R2 200 000 (splatná 31. 5. 2024).
     * Uzávěrkový krok Opravné položky k 31. 12. 2025:
     *   R1 § 8c 100 % = 25 000 (18 měsíců po splatnosti, do 30 000 Kč) → 558
     *   R2 § 8a 50 % = 100 000 (19 měsíců po splatnosti) → 558, k tomu účetní OP 50 000 → 559P
     * Zaúčtováno 2025: 602 1 800 000, 518 1 000 000, 552/451 zákonná rezerva 80 000,
     *   554/459 účetní rezerva 40 000.
     *
     * ř. 10 = 1 800 000 − 1 000 000 − 80 000 − 40 000 − 125 000 − 50 000 = 505 000
     * ř. 40 = 554 40 000 + 559P 50 000 = 90 000
     * ř. 200 = 595 000, ř. 270 = 595 000, ř. 290 = 124 950
     * Tabulka C (VetaG): § 8a tvorba i stav 100 000, § 8c tvorba i stav 25 000,
     *   rezerva § 7 tvorba i stav 80 000.
     */
    public function testLegalAndAccountingProvisionsInCreationYear(): void
    {
        [$r1, $r2] = $this->createProvisionsIn2025();

        $return = $this->draft(2025);
        $xml = $this->xml(2025);
        self::assertLines($return, $xml['vetaO'], [10 => 505000, 40 => 90000, 70 => 90000, 200 => 595000, 270 => 595000, 290 => 124950]);
        self::assertSame('passed', $xml['xsd_status']);
        $vetaG = $xml['dom']->getElementsByTagName('VetaG')->item(0);
        self::assertSame('100000', $vetaG?->getAttribute('kc_dpp_c6'), '§ 8a tvorba');
        self::assertSame('100000', $vetaG?->getAttribute('kc_dpp_c7'), '§ 8a stav');
        self::assertSame('25000', $vetaG?->getAttribute('kc_op8c'), '§ 8c tvorba');
        self::assertSame('25000', $vetaG?->getAttribute('kc_sop8c'), '§ 8c stav');
        self::assertSame('80000', $vetaG?->getAttribute('kc_dpp_c18'), 'rezerva § 7 tvorba');
        self::assertSame('80000', $vetaG?->getAttribute('kc_dpp_c19'), 'rezerva § 7 stav');
        self::assertNotSame(0, $r1 + $r2);
    }

    /**
     * Rok 2026: R2 je zaplacená, krok Opravné položky rozpustí obě OP k R2 (558 i 559P),
     * OP k R1 (§ 8c) zůstává beze změny,
     * účetní rezerva 554 se vyčerpá. Zaúčtováno navíc 602 500 000, 518 300 000, 513 20 000.
     *
     * ř. 10 = 500 000 − 300 000 − 20 000 + 100 000 (558) + 50 000 (559P) + 40 000 (554) = 370 000
     * ř. 40 = 513 20 000 (rozpuštění nedaňových OP a rezerv ho nesnižuje)
     * ř. 112 = 559P 50 000 + 554 40 000 = 90 000 (§ 23 odst. 3 písm. c) bod 3)
     * ř. 200 = 370 000 + 20 000 − 90 000 = 300 000, ř. 290 = 63 000
     */
    public function testReleaseOfNonDeductibleProvisionsGoesToLine112NotNegativeLine40(): void
    {
        [$r1, $r2] = $this->createProvisionsIn2025();
        $this->periodIds[2026] = $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->post('2026-03-10', [['221', '311', 200000]], 'Úhrada R2');
        $this->post('2026-03-31', [['311', '602', 500000]]);
        $this->post('2026-04-30', [['518', '321', 300000]]);
        $this->post('2026-05-31', [['513', '321', 20000]]);
        $this->post('2026-06-30', [['459', '554', 40000]], 'Čerpání účetní rezervy');
        $this->markClosed(2025);
        $this->closing->start($this->supplierId, $this->periodIds[2026], $this->periodRowVersion($this->periodIds[2026]), $this->meta());
        $this->closing->runProvisions($this->supplierId, $this->periodIds[2026], [
            ['invoice_id' => $r1, 'legal_amount' => 25000, 'acct_amount' => 0, 'legal_section' => '8c'],
        ], $this->periodRowVersion($this->periodIds[2026]), $this->meta());

        $return = $this->draft(2026);
        $xml = $this->xml(2026);
        self::assertLines($return, $xml['vetaO'], [10 => 370000, 40 => 20000, 112 => 90000, 170 => 90000, 200 => 300000, 290 => 63000]);
        $lines = self::lines($return);
        foreach ($lines as $line => $value) {
            if ($line >= 20 && $line <= 170) {
                self::assertGreaterThanOrEqual(0.0, $value, 'Ř. ' . $line . ' nesmí být záporný (pokyny k DPPDP9).');
            }
        }
        $appendix = [];
        foreach ($xml['dom']->getElementsByTagName('VetaR') as $row) {
            $appendix[$row->getAttribute('c_radku')][] = $row->getAttribute('t_prilohy');
        }
        self::assertStringContainsString('90 000 Kč', implode(' ', $appendix['112'] ?? []), 'Ř. 112 potřebuje zvláštní přílohu.');
        self::assertNotSame(0, $r1 + $r2);
    }

    /** @return array{0:int,1:int} */
    private function createProvisionsIn2025(): array
    {
        $this->periodIds = $this->company('Kontrolní opravné položky s.r.o.', '112', [
            [2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'],
        ]);
        $r1 = $this->receivable(25000, '2024-05-01', '2024-06-30');
        $r2 = $this->receivable(200000, '2024-04-01', '2024-05-31');
        $this->post('2025-03-31', [['311', '602', 1800000]]);
        $this->post('2025-04-30', [['518', '321', 1000000]]);
        $this->post('2025-12-31', [['552', '451', 80000]], 'Zákonná rezerva na opravu');
        $this->post('2025-12-31', [['554', '459', 40000]], 'Účetní rezerva');

        $this->markClosed(2024);
        $preview = $this->closing->provisionsPreview($this->supplierId, $this->periodIds[2025]);
        $sections = array_column($preview['items'], 'legal_section', 'invoice_id');
        self::assertSame('8c', $sections[$r1]);
        self::assertSame('8a', $sections[$r2]);

        $this->closing->start($this->supplierId, $this->periodIds[2025], $this->periodRowVersion($this->periodIds[2025]), $this->meta());
        $this->closing->runProvisions($this->supplierId, $this->periodIds[2025], [
            ['invoice_id' => $r1, 'legal_amount' => 25000, 'acct_amount' => 0, 'legal_section' => '8c'],
            ['invoice_id' => $r2, 'legal_amount' => 100000, 'acct_amount' => 50000, 'legal_section' => '8a'],
        ], $this->periodRowVersion($this->periodIds[2025]), $this->meta());
        return [$r1, $r2];
    }

    /** Předchozí rok uzavřený mimo test (uzávěrka postupuje chronologicky). */
    private function markClosed(int $year): void
    {
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'approved', approved_at = NOW() WHERE id = ? AND supplier_id = ?")
            ->execute([$this->periodIds[$year], $this->supplierId]);
    }

    private function receivable(float $total, string $issue, string $due): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
                       VALUES (?, ?, "Ulice 1", "Vzorov", "10000", ?, ?, ?)')
            ->execute([$this->supplierId, 'Odběratel ' . uniqid(), $this->czId, 'o' . uniqid() . '@example.com', $this->currencyId]);
        $clientId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO invoices (supplier_id, varsymbol, client_id, issue_date, due_date, currency_id, created_by, total_with_vat, status)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, "issued")')
            ->execute([$this->supplierId, (string) random_int(1000000000, 1999999999), $clientId, $issue, $due, $this->currencyId, $this->userId, $total]);
        $invoiceId = (int) $pdo->lastInsertId();
        $this->posting->postDocument($this->supplierId, 'invoice', $invoiceId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => $total],
            ['account_code' => '602', 'side' => 'credit', 'amount' => $total],
        ], ['entry_date' => $issue, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        return $invoiceId;
    }
}
