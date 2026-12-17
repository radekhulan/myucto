<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Repository\PohodaImportRepository;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Pohoda\DocumentLinker;
use MyInvoice\Service\Migration\Pohoda\PohodaContext;
use MyInvoice\Service\Migration\Pohoda\PohodaExport;
use MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductionRepair;
use MyInvoice\Service\Migration\Pohoda\PohodaVat;
use MyInvoice\Tests\Fixtures\Pohoda\SyntheticPohodaExport as X;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Čerpání přijatých záloh (324) vydanými fakturami převzatými z POHODY
 * ({@see \MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductions}): číslo zálohy
 * v položce „Odpočet zálohy …" má přednost, podle data se čerpá jen bez odkazu a nikdy
 * záloha vystavená po DUZP. Opravný nástroj přepočítá dřív převzatá čerpání stejným pravidlem.
 *
 * Scénář (syntetická čísla): faktura FV-TXT s DUZP 29. 5. odečítá položkami zálohy A1, A2,
 * B1, B2; dřívější faktura FV-EARLY (DUZP 15. 3.) žádnou zálohu neuvádí. Dřívější převod
 * dal FV-EARLY nejstarší zálohy A1, A2 a FV-TXT zbytek včetně říjnových záloh L1, L2.
 */
#[Group('integration')]
final class PohodaIssuedAdvanceDeductionsTest extends BankPostingTestCase
{
    private int $statementId = 0;
    private int $client = 0;
    /** @var array<string,int> */
    private array $docs = [];
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->client('Syntetický odběratel záloh POHODA');
        foreach ([
            'A1' => ['25V900016', '01-10', 1000.0], 'A2' => ['25V900017', '01-20', 1000.0],
            'B1' => ['26V900037', '02-10', 500.0], 'B2' => ['26V900038', '02-11', 500.0],
            'C1' => ['26V900050', '03-01', 1000.0], 'C2' => ['26V900051', '03-02', 1000.0],
            'L1' => ['26V900105', '10-05', 1000.0], 'L2' => ['26V900106', '10-06', 1000.0],
        ] as $key => [$number, $date, $amount]) {
            $this->docs[$key] = $this->paidProforma($number, $date, $amount);
        }
        $this->docs['EARLY'] = $this->final('FV-EARLY', '03-15', 2000.0, ['Servis za 1. čtvrtletí']);
        $this->docs['TXT'] = $this->final('FV-TXT', '05-29', 3000.0, ['Dílo podle smlouvy', 'Odpočet zálohy 25V900016', 'Odpočet zálohy 25V900017',
            'Odpočet zálohy 26V900037', 'Odpočet zálohy 26V900038']);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmp);
        }
        parent::tearDown();
    }

    /** Převod: text položek má přednost, podle data jen faktura bez odkazu a jen zálohy do DUZP. */
    public function testConversionDrawsAdvancesNamedInItemsAndNeverAdvanceIssuedAfterDuzp(): void
    {
        $this->docs['JUNE'] = $this->final('FV-JUNE', '06-30', 1000.0, ['Servis za červen']);

        $protocol = $this->runLinker();

        self::assertSame(['A1' => 1000.0, 'A2' => 1000.0, 'B1' => 500.0, 'B2' => 500.0], $this->deductionsOf('TXT'),
            'Faktura čerpá zálohy uvedené v položkách „Odpočet zálohy", ne zálohy podle data.');
        self::assertSame(['C1' => 1000.0, 'C2' => 1000.0], $this->deductionsOf('EARLY'),
            'Faktura bez odkazu čerpá podle data jen zálohy, které nečerpá výslovně jiná faktura.');
        self::assertSame([], $this->deductionsOf('JUNE'),
            'Říjnové zálohy L1, L2 jsou vystavené po DUZP červnové faktury, čerpat je nesmí.');
        $counts = $this->stepCounts($protocol, DocumentLinker::STEP_PAYMENTS);
        self::assertSame(4, $counts['advance_deduction_by_text'] ?? 0);
        self::assertSame(2, $counts['advance_deduction_inferred'] ?? 0);
        self::assertSame(1, $counts['advance_deduction_unmatched'] ?? 0);

        $before = $this->rows();
        $this->runLinker();
        self::assertSame($before, $this->rows(), 'Opakovaný převod čerpání nezdvojí.');
    }

    /** Opravný nástroj: nanečisto nic nemění, s commitem přepíše jen nesouhlasná čerpání, součet zůstane. */
    public function testRepairRedistributesImportedDeductionsOfScenarioFv3924(): void
    {
        $this->imported('EARLY', ['A1' => 1000.0, 'A2' => 1000.0]);
        $this->imported('TXT', ['B1' => 500.0, 'B2' => 500.0, 'L1' => 1000.0, 'L2' => 1000.0]);
        // Ruční čerpání v saldokontu se nemění.
        $manualAdvance = $this->paidProforma('26V900070', '01-02', 700.0);
        $manualFinal = $this->final('FV-MANUAL', '04-01', 700.0, ['Servis']);
        $this->db->pdo()->prepare("INSERT INTO invoice_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, 700, 'saldo')")
            ->execute([$this->supplierId, $manualFinal, $manualAdvance]);
        $snapshot = $this->rows();

        $repair = $this->container->get(PohodaIssuedAdvanceDeductionRepair::class);
        $dry = $repair->run($this->supplierId, false);
        self::assertFalse($dry['committed']);
        self::assertSame($snapshot, $this->rows(), 'Nanečisto se nic nezmění.');
        self::assertCount(6, $dry['delete']);
        self::assertSame([['FV-EARLY', '26V900050', 1000.0], ['FV-EARLY', '26V900051', 1000.0],
            ['FV-TXT', '25V900016', 1000.0], ['FV-TXT', '25V900017', 1000.0], ['FV-TXT', '26V900037', 500.0], ['FV-TXT', '26V900038', 500.0]],
            array_map(static fn (array $r): array => [$r['final_no'], $r['advance_no'], $r['amount']], $dry['insert']));
        self::assertSame([], $dry['unmatched']);
        self::assertSame($dry['totals']['before']['deductions'], $dry['totals']['after']['deductions'], 'Mění se rozložení, ne součet čerpání.');
        self::assertSame($dry['totals']['before']['open_advances'], $dry['totals']['after']['open_advances'],
            'Nevyčerpané zálohy 324 se v součtu nemění (L1, L2 se uvolní, C1, C2 vyčerpají).');

        $done = $repair->run($this->supplierId, true);
        self::assertTrue($done['committed']);
        self::assertSame(['A1' => 1000.0, 'A2' => 1000.0, 'B1' => 500.0, 'B2' => 500.0], $this->deductionsOf('TXT'));
        self::assertSame(['C1' => 1000.0, 'C2' => 1000.0], $this->deductionsOf('EARLY'));
        self::assertSame([['saldo', 700.0]], $this->fetchPairs($manualFinal), 'Ruční čerpání zůstalo.');
        self::assertSame(2, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM activity_log WHERE supplier_id = {$this->supplierId}
            AND action = '" . PohodaIssuedAdvanceDeductionRepair::AUDIT_ACTION . "'")->fetchColumn(), 'Každá změněná faktura má auditní záznam.');

        $again = $repair->run($this->supplierId, true);
        self::assertSame([], $again['delete'], 'Opakovaný běh už nic nemění.');
        self::assertSame([], $again['insert']);
    }

    /** Opravný nástroj vypíše čerpání, které podle pravidla nemá zálohu (jen zálohy po DUZP). */
    public function testRepairReportsDeductionWithoutAdvanceIssuedByDuzp(): void
    {
        $june = $this->final('FV-JUNE', '06-30', 1000.0, ['Servis za červen']);
        $this->docs['JUNE'] = $june;
        foreach (['A1', 'A2', 'B1', 'B2', 'C1', 'C2'] as $key) {
            $this->db->pdo()->prepare('UPDATE invoices SET status = "cancelled" WHERE id = ?')->execute([$this->docs[$key]]);
        }
        $this->imported('JUNE', ['L1' => 1000.0]);

        $dry = $this->container->get(PohodaIssuedAdvanceDeductionRepair::class)->run($this->supplierId, false);
        self::assertSame([['FV-JUNE', 1000.0, 'date']], array_map(static fn (array $u): array => [$u['final_no'], $u['amount'], $u['reason']],
            array_values(array_filter($dry['unmatched'], static fn (array $u): bool => $u['final_id'] === $june))));
        self::assertSame(-1000.0, round($dry['totals']['after']['deductions'] - $dry['totals']['before']['deductions'], 2),
            'Součet čerpání klesne jen o čerpání zálohy vystavené po DUZP.');
    }

    /**
     * Záloha, kterou saldokonto 324 nevede jako otevřenou (úhrada převzatá z minulého roku,
     * vyrovnaná v deníku převodu), se podle textu položky znovu nečerpá: převod ani opravný
     * nástroj ji nepřečerpají, odkaz na ni je „už vyrovnáno".
     */
    public function testAdvanceSettledOutsideSaldoIsNeverDrawnAgain(): void
    {
        $this->docs['S1'] = $this->settledProforma('25V900001', '01-05', 1000.0);
        $this->docs['OLD'] = $this->final('FV-OLD', '03-10', 1000.0, ['Servis', 'Odpočet zálohy 25V900001']);

        $this->runLinker();
        self::assertSame([], $this->deductionsOf('OLD'), 'Vyrovnanou zálohu převod znovu nečerpá ani nedoplní podle data.');
        self::assertSame(['C1' => 1000.0, 'C2' => 1000.0], $this->deductionsOf('EARLY'), 'Otevřené zálohy čerpá dál jen faktura bez odkazu.');
        $plan = (new \MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductions($this->db))->plan($this->supplierId, [$this->docs['OLD']], [$this->docs['OLD'] => 1000.0]);
        self::assertSame(['amount' => 1000.0, 'reason' => 'settled'], $plan['unmatched'][$this->docs['OLD']]);

        // Dřívější převod ji čerpal podruhé: nástroj čerpání zruší a přečerpání vypíše.
        $this->db->pdo()->prepare('DELETE FROM invoice_advance_deductions WHERE supplier_id = ? AND final_invoice_id = ?')->execute([$this->supplierId, $this->docs['EARLY']]);
        $this->imported('OLD', ['S1' => 1000.0]);
        $repair = $this->container->get(PohodaIssuedAdvanceDeductionRepair::class);
        $dry = $repair->run($this->supplierId, false);
        self::assertFalse($dry['refused']);
        self::assertSame([['25V900001', 1000.0, 0.0]], array_map(static fn (array $o): array => [$o['advance_no'], $o['drawn'], $o['capacity']], $dry['overdrawn_before']),
            'Přečerpání před změnou nástroj odhalí i u zálohy, kterou saldokonto nevede.');
        self::assertSame([], $dry['overdrawn_after']);
        self::assertSame(0, $dry['totals']['after']['overdrawn_count']);
        self::assertSame([[$this->docs['OLD'], '25V900001', 1000.0]], array_map(static fn (array $r): array => [$r['final_id'], $r['advance_no'], $r['amount']],
            array_values(array_filter($dry['delete'], fn (array $r): bool => $r['final_id'] === $this->docs['OLD']))));
        self::assertSame([], array_values(array_filter($dry['insert'], fn (array $r): bool => $r['advance_id'] === $this->docs['S1'])),
            'Vyrovnanou zálohu nástroj nikomu nepřiřadí.');
        self::assertSame('settled', array_values(array_filter($dry['unmatched'], fn (array $u): bool => $u['final_id'] === $this->docs['OLD']))[0]['reason'] ?? null);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function runLinker(): ImportProtocol
    {
        if ($this->tmp === '') {
            $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pohoda_iad_' . bin2hex(random_bytes(5));
            mkdir($this->tmp, 0755, true);
        }
        $export = PohodaExport::open(X::write($this->tmp));
        $protocol = new ImportProtocol('import');
        $ctx = new PohodaContext($this->supplierId, $this->userId, $export, PohodaVat::fromExport($export), false, $protocol);
        $linker = $this->container->get(DocumentLinker::class);
        (new \ReflectionMethod($linker, 'inferIssuedAdvanceDeductions'))->invoke($linker, $ctx);
        return $protocol;
    }

    private function paidProforma(string $number, string $monthDay, float $amount): int
    {
        $id = $this->saleInvoice($number, $this->client, $amount, 'proforma', 'paid');
        $date = self::YEAR . '-' . $monthDay;
        $this->db->pdo()->prepare('UPDATE invoices SET issue_date = ?, tax_date = ?, due_date = ? WHERE id = ?')->execute([$date, $date, $date, $id]);
        $tx = $this->transaction($this->statementId(), $amount, ['posted_at' => $date]);
        $this->invoicePayment($id, $tx, $amount);
        $this->postEntry('bank', $tx, $date, [['221', 'debit', $amount], ['324', 'credit', $amount]]);
        return $id;
    }

    /** Proforma uhrazená v minulém roce (úhrada převzatá bez zápisu na 324): saldokonto ji nevede. */
    private function settledProforma(string $number, string $monthDay, float $amount): int
    {
        $id = $this->saleInvoice($number, $this->client, $amount, 'proforma', 'paid');
        $date = self::YEAR . '-' . $monthDay;
        $this->db->pdo()->prepare('UPDATE invoices SET issue_date = ?, tax_date = ?, due_date = ?, paid_total = ? WHERE id = ?')->execute([$date, $date, $date, $amount, $id]);
        $this->db->pdo()->prepare("INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source, note)
            VALUES (?, ?, ?, ?, 'CZK', 'settlement', 'Převzato z POHODY, úhrada v minulém roce')")
            ->execute([$this->supplierId, $id, (self::YEAR - 1) . '-12-31', $amount]);
        return $id;
    }

    /** @param list<string> $items texty položek; odpočtové řádky („Odpočet zálohy …") jsou záporné */
    private function final(string $number, string $monthDay, float $deduction, array $items): int
    {
        $total = 5000.0;
        $id = $this->saleInvoice($number, $this->client, $total);
        $date = self::YEAR . '-' . $monthDay;
        $this->db->pdo()->prepare('UPDATE invoices SET issue_date = ?, tax_date = ?, due_date = ? WHERE id = ?')->execute([$date, $date, $date, $id]);
        $vatRate = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $insert = $this->db->pdo()->prepare(
            "INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                                        total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, ?, 1, '', ?, ?, 0, ?, 0, ?, ?)"
        );
        foreach ($items as $i => $text) {
            $amount = str_starts_with($text, 'Odpočet') ? -500.0 : $total;
            $insert->execute([$id, $text, $amount, $vatRate, $amount, $amount, $i]);
        }
        $this->postEntry('invoice', $id, $date, [
            ['311', 'debit', $total], ['602', 'credit', $total],
            ['324', 'debit', $deduction], ['311', 'credit', $deduction],
        ]);
        $this->db->pdo()->prepare('INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, ?, ?, ?)')
            ->execute([$this->supplierId, PohodaImportRepository::KIND_INVOICE, 'issued_invoice|' . $number . '|' . self::YEAR, $id]);
        return $id;
    }

    /** @param array<string,float> $pairs záloha => částka, jak je zapsal dřívější převod */
    private function imported(string $final, array $pairs): void
    {
        $stmt = $this->db->pdo()->prepare("INSERT INTO invoice_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source) VALUES (?, ?, ?, ?, 'import')");
        foreach ($pairs as $advance => $amount) {
            $stmt->execute([$this->supplierId, $this->docs[$final], $this->docs[$advance], $amount]);
        }
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    private function postEntry(string $sourceType, int $sourceId, string $date, array $lines): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        return $this->journal->insert([
            'supplier_id' => $this->supplierId,
            'period_id'   => $this->periodId,
            'entry_date'  => $date,
            'document_no' => 'SYN-' . $sourceType . '-' . $sourceId,
            'description' => 'Syntetický zápis',
            'source_type' => $sourceType,
            'source_id'   => $sourceId,
            'posted_at'   => date('Y-m-d H:i:s'),
            'posted_by'   => $this->userId,
        ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2]], $lines));
    }

    private function statementId(): int
    {
        return $this->statementId > 0 ? $this->statementId : ($this->statementId = $this->statement());
    }

    /** @return array<string,float> klíč zálohy => čerpáno */
    private function deductionsOf(string $final): array
    {
        $keys = array_flip($this->docs);
        $stmt = $this->db->pdo()->prepare('SELECT advance_invoice_id, amount FROM invoice_advance_deductions WHERE supplier_id = ? AND final_invoice_id = ? ORDER BY advance_invoice_id');
        $stmt->execute([$this->supplierId, $this->docs[$final]]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$advance, $amount]) {
            $out[$keys[(int) $advance] ?? '#' . $advance] = (float) $amount;
        }
        ksort($out);
        return $out;
    }

    /** @return list<array{0:string,1:float}> */
    private function fetchPairs(int $final): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT source, amount FROM invoice_advance_deductions WHERE supplier_id = ? AND final_invoice_id = ? ORDER BY id');
        $stmt->execute([$this->supplierId, $final]);
        return array_map(static fn (array $r): array => [(string) $r[0], (float) $r[1]], $stmt->fetchAll(\PDO::FETCH_NUM));
    }

    /** @return list<array<string,mixed>> */
    private function rows(): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, final_invoice_id, advance_invoice_id, amount, source FROM invoice_advance_deductions WHERE supplier_id = ? ORDER BY id');
        $stmt->execute([$this->supplierId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,int|float> */
    private function stepCounts(ImportProtocol $protocol, string $key): array
    {
        foreach ($protocol->toArray()['steps'] ?? [] as $step) {
            if ($step['key'] === $key) {
                return $step['counts'];
            }
        }
        return [];
    }
}
