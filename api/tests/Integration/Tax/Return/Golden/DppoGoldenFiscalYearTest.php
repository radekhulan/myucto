<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use PHPUnit\Framework\Attributes\Group;

/**
 * Kontrolní příklad 8: hospodářský rok (§ 17a odst. 1 písm. b) ZoÚ, § 21a ZDP).
 *
 * - sazba daně: znění účinné k prvnímu dni zdaňovacího období (§ 21 odst. 7 ZDP);
 * - vzor tiskopisu a struktura EPO: podle začátku období;
 * - limit § 8c zákona o rezervách (od 1. 1. 2026 50 000 Kč, zák. č. 360/2025 Sb. bez
 *   přechodného ustanovení): podle dne zaúčtování opravné položky, tj. rozvahového dne;
 * - strop odečtu darů 30 % platí pro zdaňovací období SKONČENÁ od 1. 3. 2022 do 28. 2. 2027
 *   (§ 1 odst. 2 zák. č. 128/2022 Sb.), jinak 10 % (§ 20 odst. 8 ZDP); rozhoduje konec období;
 * - zálohy § 38a: splatné 15. dne 6. a 12. (pololetní) měsíce zálohového období.
 */
#[Group('integration')]
final class DppoGoldenFiscalYearTest extends DppoGoldenTestCase
{
    /**
     * Období 1. 9. 2025 – 31. 8. 2026 (účetní rok 2025, předchozí 1. 9. 2024 – 31. 8. 2025 uzavřené).
     * Pohledávka 40 000 vystavená 1. 3. 2025, splatná 30. 6. 2025; k 31. 8. 2026 je 14 měsíců
     * po splatnosti → § 8c 100 % (limit 50 000 Kč platný k rozvahovému dni) → 558 40 000.
     * Zaúčtováno v období: 602 1 200 000 (10/2025), 518 500 000 (2/2026), 513 23 456 (5/2026).
     *
     * ř. 10 = 1 200 000 − 500 000 − 23 456 − 40 000 = 636 544
     * ř. 40 = 23 456, ř. 200 = 660 000, ř. 270 = 660 000
     * ř. 290 = 660 000 × 21 % = 138 600 (sazba k 1. 9. 2025)
     * Zálohy: 138 600 ≤ 150 000 → dvě pololetní po 40 % = 55 440 → 55 500, splatné
     *   15. 2. a 15. 8. (6. a 12. měsíc období od 1. 9. 2026).
     */
    public function testFiscalYearRateFormProvisionLimitAndAdvances(): void
    {
        $ids = $this->company('Kontrolní hospodářský rok s.r.o.', '112', [
            [2024, '2024-09-01', '2025-08-31'], [2025, '2025-09-01', '2026-08-31'],
        ]);
        $invoice = $this->receivable(40000, '2025-03-01', '2025-06-30');
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'approved', approved_at = NOW() WHERE id = ?")->execute([$ids[2024]]);
        $this->post('2025-10-31', [['311', '602', 1200000]]);
        $this->post('2026-02-28', [['518', '321', 500000]]);
        $this->post('2026-05-31', [['513', '321', 23456]]);

        $preview = $this->closing->provisionsPreview($this->supplierId, $ids[2025]);
        $item = array_column($preview['items'], null, 'invoice_id')[$invoice];
        self::assertSame('8c', $item['legal_section'], 'Limit § 8c k rozvahovému dni 31. 8. 2026 je 50 000 Kč.');
        self::assertSame(50000.0, (float) $preview['rules']['legal_8c_limit']);
        $this->closing->start($this->supplierId, $ids[2025], $this->periodRowVersion($ids[2025]), $this->meta());
        $this->closing->runProvisions($this->supplierId, $ids[2025], [
            ['invoice_id' => $invoice, 'legal_amount' => 40000, 'acct_amount' => 0, 'legal_section' => '8c'],
        ], $this->periodRowVersion($ids[2025]), $this->meta());

        $return = $this->draft(2025);
        $xml = $this->xml(2025);
        self::assertLines($return, $xml['vetaO'], [10 => 636544, 40 => 23456, 200 => 660000, 270 => 660000, 290 => 138600]);
        self::assertSame('21', $xml['vetaO']['kc_ii270_280']);
        $vetaD = $xml['dom']->getElementsByTagName('VetaD')->item(0);
        self::assertSame('01.09.2025', $vetaD?->getAttribute('zdobd_od'));
        self::assertSame('31.08.2026', $vetaD?->getAttribute('zdobd_do'));
        self::assertSame('passed', $xml['xsd_status'], 'Období začínající v roce 2025 přijímá připnutá struktura DPPDP9.');
        $vetaG = $xml['dom']->getElementsByTagName('VetaG')->item(0);
        self::assertSame('40000', $vetaG?->getAttribute('kc_op8c'));

        $advances = $return['computed']['next_advances'];
        self::assertSame('semiannual', $advances['regime']);
        self::assertSame(55500.0, (float) $advances['amount']);
        self::assertStringContainsString('15. 2. a 15. 8.', $advances['note']);
    }

    /**
     * Období 1. 9. 2026 – 31. 8. 2027 (účetní rok 2026) skončí po 28. 2. 2027, zvýšený strop
     * darů 30 % se na něj nevztahuje: strop je 10 %.
     *   602 1 000 000 → ř. 200 = ř. 250 = 1 000 000, dary 200 000
     *   ř. 260 = 10 % × 1 000 000 = 100 000, ř. 270 = 900 000, ř. 290 = 189 000
     * Kontrola: kalendářní rok 2026 (konec 31. 12. 2026) má strop 30 % → ř. 260 = 200 000.
     */
    public function testDonationCapFollowsPeriodEndNotFiscalYearLabel(): void
    {
        $this->company('Kontrolní dary hospodářský rok s.r.o.', '112', [[2026, '2026-09-01', '2027-08-31']]);
        $this->post('2026-10-31', [['311', '602', 1000000]]);
        $return = $this->draft(2026, ['donation_items' => [['text' => 'Dar nemocnici', 'amount' => 200000]]]);
        $lines = self::lines($return);
        self::assertSame(1000000.0, $lines[250]);
        self::assertSame(100000.0, $lines[260], 'Období končící 31. 8. 2027: strop 10 % (§ 20 odst. 8 ZDP).');
        self::assertSame(900000.0, $lines[270]);
        self::assertSame(189000.0, $lines[290]);

        $this->company('Kontrolní dary kalendářní rok s.r.o.', '112', [[2026, '2026-01-01', '2026-12-31']]);
        $this->post('2026-10-31', [['311', '602', 1000000]]);
        $calendar = self::lines($this->draft(2026, ['donation_items' => [['text' => 'Dar nemocnici', 'amount' => 200000]]]));
        self::assertSame(200000.0, $calendar[260], 'Období končící 31. 12. 2026: strop 30 % (§ 1 odst. 2 zák. č. 128/2022 Sb.).');
    }

    private function receivable(float $total, string $issue, string $due): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
                       VALUES (?, "Odběratel HR", "Ulice 1", "Vzorov", "10000", ?, "odberatel-hr@example.com", ?)')
            ->execute([$this->supplierId, $this->czId, $this->currencyId]);
        $clientId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO invoices (supplier_id, varsymbol, client_id, issue_date, due_date, currency_id, created_by, total_with_vat, status)
                       VALUES (?, "2025000001", ?, ?, ?, ?, ?, ?, "issued")')
            ->execute([$this->supplierId, $clientId, $issue, $due, $this->currencyId, $this->userId, $total]);
        $invoiceId = (int) $pdo->lastInsertId();
        $this->posting->postDocument($this->supplierId, 'invoice', $invoiceId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => $total],
            ['account_code' => '602', 'side' => 'credit', 'amount' => $total],
        ], ['entry_date' => $issue, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        return $invoiceId;
    }
}
