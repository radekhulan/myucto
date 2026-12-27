<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Service\Migration\MoneyS3\ImportOptions;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Tests\Fixtures\MoneyS3\SyntheticAgenda;
use PHPUnit\Framework\Attributes\Group;

/**
 * Aktualizace otevřeného období ve více otevřených letech a u dokladu s více zápisy:
 * rozhodnutí o dokladu je v každém roce stejné a doklad se nerozejde s žádným svým zápisem.
 */
#[Group('integration')]
final class MoneyS3RefreshSafety3Test extends MoneyS3ImportTestCase
{
    /**
     * Oba roky 2024 a 2025 jsou otevřené (převod bez uzavření historie). Money změní zápis
     * FV24001 (doklad ne) a doklad i zápis FV25001. Kontrola dokladu v kroku deníku musí
     * znát i doklady roku 2025, přestože se poprvé ptá už v roce 2024.
     */
    public function testDocumentDecisionIsSameForLaterOpenYear(): void
    {
        $supplierId = $this->supplier();
        $options = new ImportOptions(ImportOptions::MODE_IMPORT, false);
        self::assertFalse($this->importer->run($supplierId, $this->userId, $this->backup(), $options)->hasErrors());

        $files = SyntheticAgenda::patch(SyntheticAgenda::files(), 'ROK.001/UcDenik.DAT',
            static fn (array $r): array => trim((string) $r['Doklad']) === 'FV24001' && (string) $r['UcD'] === '602000' ? ['UcD' => '501100'] + $r : $r);
        $files = SyntheticAgenda::patch($files, 'ROK.002/VFaktury.DAT',
            static fn (array $r): array => trim((string) $r['Doklad']) === 'FV25001' ? ['Zaklad_2' => 1100.0, 'DPH_2' => 231.0, 'CelkemSDPH' => 1331.0] + $r : $r);
        $files = SyntheticAgenda::patch($files, 'ROK.002/UcDenik.DAT', static fn (array $r): array => trim((string) $r['Doklad']) !== 'FV25001' ? $r
            : ['Castka' => (string) $r['UcD'] === '602000' ? 1100.0 : 231.0] + $r);
        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', $files);

        $protocol = $this->importer->run($supplierId, $this->userId, $this->backup(), $options);

        $counts = $this->counts($protocol);
        self::assertSame(1331.0, $this->documentTotal($supplierId), 'Platná změna dokladu z Money se převezme. ' . json_encode($counts));
        self::assertSame(1331.0, $this->entry311($supplierId), json_encode($counts));
        self::assertSame(1, $counts['issued_invoices']['updated'] ?? 0, json_encode($counts));
        self::assertArrayNotHasKey('changed_kept', $counts['journal'], json_encode($counts));
    }

    /**
     * Doklad FV25001 má v Money dva zápisy (vystavení a pozdější přeúčtování tržby). Money
     * změní oba i doklad; pozdější zápis má v MyÚčtu poznámku, takže se ponechá. Ponechá se
     * proto i dřívější zápis a doklad - jinak by se dřívější zápis přepsal, doklad zůstal
     * a doklad s deníkem by se rozešly.
     */
    public function testDocumentWithTwoEntriesKeepsBothWhenOneIsKept(): void
    {
        $reclass = static fn (float $amount): array => [
            'Cislo' => 501, 'Zdroj' => 'FV', 'Doklad' => 'FV25001', 'Datum' => '2025-06-30', 'Popis' => 'Přeúčtování tržby',
            'UcMD' => '602000', 'UcD' => '613000', 'Castka' => $amount,
        ];
        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', SyntheticAgenda::patch(SyntheticAgenda::files(), 'ROK.002/UcDenik.DAT', null, [$reclass(50.0)]));
        $supplierId = $this->supplier();
        self::assertFalse($this->import($supplierId)->hasErrors());
        $pdo = $this->db->pdo();
        $later = (int) $pdo->query("SELECT id FROM journal_entries WHERE supplier_id = {$supplierId} AND document_no = 'FV25001' AND entry_date = '2025-06-30'")->fetchColumn();
        self::assertGreaterThan(0, $later);
        $pdo->prepare("INSERT INTO journal_entry_notes (supplier_id, entry_id, body, created_by) VALUES (?, ?, 'Přeúčtování ověřeno', ?)")
            ->execute([$supplierId, $later, $this->userId]);

        $files = SyntheticAgenda::patch(SyntheticAgenda::files(), 'ROK.002/VFaktury.DAT',
            static fn (array $r): array => trim((string) $r['Doklad']) === 'FV25001' ? ['Zaklad_2' => 1100.0, 'DPH_2' => 231.0, 'CelkemSDPH' => 1331.0] + $r : $r);
        $files = SyntheticAgenda::patch($files, 'ROK.002/UcDenik.DAT', static fn (array $r): array => trim((string) $r['Doklad']) !== 'FV25001' ? $r
            : ['Castka' => (string) $r['UcD'] === '602000' ? 1100.0 : 231.0] + $r, [$reclass(60.0)]);
        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', $files);

        $protocol = $this->import($supplierId);

        $counts = $this->counts($protocol);
        self::assertSame($this->documentTotal($supplierId), $this->entry311($supplierId), 'Doklad a jeho zápisy se nerozejdou. ' . json_encode($counts));
        self::assertSame(1210.0, $this->documentTotal($supplierId), json_encode($counts));
        self::assertSame(2, $counts['journal']['changed_kept'] ?? 0, json_encode($counts));
    }

    public function testBankMovementKeepsItsAccountWhenEarlierAccountAddsSameNumber(): void
    {
        $files = SyntheticAgenda::files();
        $initial = SyntheticAgenda::patch($files, 'ROK.002/BankKnih.DAT', static fn (array $row): ?array =>
            $row['Doklad'] === 'BV25001' && $row['Ucet'] === 'BU' ? null : $row);
        $initial = SyntheticAgenda::patch($initial, 'ROK.002/UcDenik.DAT', static fn (array $row): ?array =>
            $row['Doklad'] === 'BV25001' && $row['UcD'] === '221001' ? null : $row);
        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', $initial);
        $supplierId = $this->supplier();
        $first = $this->import($supplierId);
        self::assertFalse($first->hasErrors(), $this->explain($first));

        $movements = $this->db->pdo()->prepare(
            "SELECT t.id, s.account_number, t.amount, e.entry_date
               FROM bank_statements s
               JOIN bank_transactions t ON t.statement_id = s.id
               JOIN journal_entry_document_links l ON l.supplier_id = s.supplier_id AND l.doc_type = 'bank' AND l.doc_id = t.id
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE s.supplier_id = ? AND t.source_ref = 'BV25001' ORDER BY s.account_number, e.entry_date"
        );
        $movements->execute([$supplierId]);
        $before = $movements->fetchAll(\PDO::FETCH_NUM);
        self::assertCount(1, $before);
        self::assertSame(['1000000005', '-40.00', '2025-11-30'], array_slice($before[0], 1));

        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', $files);
        $updated = $this->import($supplierId);
        self::assertFalse($updated->hasErrors(), $this->explain($updated));
        $movements->execute([$supplierId]);
        $after = $movements->fetchAll(\PDO::FETCH_NUM);
        self::assertCount(2, $after);
        self::assertContains($before[0], $after);
        self::assertContains(['3000000004', '-100.00', '2025-12-31'], array_map(static fn (array $row): array => array_slice($row, 1), $after));

        $again = $this->import($supplierId);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        $movements->execute([$supplierId]);
        self::assertSame($after, $movements->fetchAll(\PDO::FETCH_NUM));
    }

    public function testCashDocumentKeepsItsRegisterWhenEarlierRowAddsSameNumber(): void
    {
        $files = SyntheticAgenda::files();
        $supplierId = $this->supplier();
        $first = $this->import($supplierId);
        self::assertFalse($first->hasErrors(), $this->explain($first));

        $documents = $this->db->pdo()->prepare(
            'SELECT d.id, r.account_code, d.total_amount, e.entry_date
               FROM cash_documents d
               JOIN cash_registers r ON r.supplier_id = d.supplier_id AND r.id = d.register_id
               JOIN journal_entry_document_links l ON l.supplier_id = d.supplier_id AND l.doc_type = "cash" AND l.doc_id = d.id
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE d.supplier_id = ? AND e.document_no = "PV25001" ORDER BY r.account_code, e.entry_date'
        );
        $documents->execute([$supplierId]);
        $before = $documents->fetchAll(\PDO::FETCH_NUM);
        self::assertCount(1, $before);

        $old = ['Doklad' => 'PV25001', 'Pokl' => 'PO', 'Vydej' => 1, 'PrKont' => 'PV001',
            'DatVyst' => '2025-02-01', 'DatUcPr' => '2025-02-01', 'Popis' => 'Kancelářské potřeby', 'Celkem' => 800.0];
        $new = ['Pokl' => 'PO2', 'DatVyst' => '2025-02-02', 'DatUcPr' => '2025-02-02', 'Popis' => 'Druhá pokladna', 'Celkem' => 57.0] + $old;
        $files = SyntheticAgenda::patch($files, 'ROK.002/SzUcPokl.DAT', null,
            [['Zkrat' => 'PO2', 'UcPokl' => 'P', 'PrimUcet' => '211002', 'Popis' => 'Druhá pokladna']]);
        $files = SyntheticAgenda::patch($files, 'ROK.002/PoklKnih.DAT', static fn (array $row): array =>
            $row['Doklad'] === 'PV25001' ? $new : $row, [$old]);
        $files = SyntheticAgenda::patch($files, 'ROK.002/UcDenik.DAT', null, [
            ['Cislo' => 501, 'Zdroj' => 'PK', 'Doklad' => 'PV25001', 'Datum' => '2025-02-02',
                'Popis' => 'Druhá pokladna', 'UcMD' => '501100', 'UcD' => '211002', 'Castka' => 57.0],
        ]);
        SyntheticAgenda::writeLzFiles($this->tmp . '/agenda.lz', $files);

        $updated = $this->import($supplierId);
        self::assertFalse($updated->hasErrors(), $this->explain($updated));
        $documents->execute([$supplierId]);
        $after = $documents->fetchAll(\PDO::FETCH_NUM);
        self::assertCount(2, $after);
        self::assertSame($before[0], $after[0]);
        self::assertSame(['211.002', '57.00', '2025-02-02'], array_slice($after[1], 1));

        $again = $this->import($supplierId);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        $documents->execute([$supplierId]);
        self::assertSame($after, $documents->fetchAll(\PDO::FETCH_NUM));
    }

    public function testBankJournalDescriptionAlreadyReflectsPaymentInFirstImport(): void
    {
        $supplierId = $this->supplier();
        $options = new ImportOptions(ImportOptions::MODE_IMPORT, false);
        $first = $this->importer->run($supplierId, $this->userId, $this->backup(), $options);
        self::assertFalse($first->hasErrors(), $this->explain($first));
        $description = $this->db->pdo()->prepare(
            'SELECT description FROM journal_entries WHERE supplier_id = ? AND source_type = "bank" AND document_no = "BP24002"'
        );
        $description->execute([$supplierId]);
        $original = $description->fetchColumn();
        self::assertIsString($original);

        $again = $this->importer->run($supplierId, $this->userId, $this->backup(), $options);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        $description->execute([$supplierId]);
        self::assertSame($original, $description->fetchColumn());
    }

    /** @return array<string,array<string,int|float>> */
    private function counts(ImportProtocol $protocol): array
    {
        return array_map(static fn (array $s): array => $s['counts'] ?? [],
            array_intersect_key(array_column($protocol->toArray()['steps'], null, 'key'), ['journal' => 1, 'issued_invoices' => 1]));
    }

    private function documentTotal(int $supplierId): float
    {
        return (float) $this->db->pdo()->query("SELECT total_with_vat FROM invoices WHERE supplier_id = {$supplierId} AND varsymbol = 'FV25001'")->fetchColumn();
    }

    private function entry311(int $supplierId): float
    {
        return (float) $this->db->pdo()->query("SELECT SUM(CASE WHEN l.side = 'debit' THEN l.amount ELSE -l.amount END) FROM journal_entry_lines l
            JOIN journal_entries e ON e.id = l.entry_id JOIN chart_of_accounts a ON a.id = l.account_id
           WHERE e.supplier_id = {$supplierId} AND e.document_no = 'FV25001' AND a.account_code LIKE '311%'")->fetchColumn();
    }
}
