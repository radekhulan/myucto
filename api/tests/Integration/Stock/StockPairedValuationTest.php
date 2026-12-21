<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class StockPairedValuationTest extends StockTestCase
{
    public static function journalFormats(): iterable
    {
        yield 'současné označení stran' => [false];
        yield 'starší dvojice se stejnou značkou' => [true];
    }

    #[DataProvider('journalFormats')]
    public function testPairedReceiptCorrectionsAndReversalKeepOriginalAccounts(bool $oldPairText): void
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A' WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")->execute([$supplier]);
        $pdo->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, '2099-01-01', 'single')")->execute([$supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $warehouse = $this->warehouse($supplier);
        $card = $this->item($supplier, 'PAROVA-PRIJEMKA');
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '5', 100);
        $line = (int) $receipt['lines'][0]['id'];
        $id = (int) $receipt['id'];
        self::assertSame([
            ['code' => '132', 'side' => 'debit', 'amount' => '500.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:debit'],
            ['code' => '131', 'side' => 'credit', 'amount' => '500.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:credit'],
        ], $this->entry($supplier, (int) $receipt['journal_entry_id']));
        if ($oldPairText) {
            $this->legacyText($supplier, (int) $receipt['journal_entry_id']);
        }
        $this->documents->correctReceiptBase($supplier, $id, [$line => '450.00'], $this->userId);
        $negative = $this->adjustmentEntry($supplier, $id, 1);
        self::assertSame([
            ['code' => '131', 'side' => 'debit', 'amount' => '50.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:credit'],
            ['code' => '132', 'side' => 'credit', 'amount' => '50.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:debit'],
        ], $this->entry($supplier, $negative));
        if ($oldPairText) {
            $this->legacyText($supplier, $negative);
        }
        $this->documents->correctReceiptBase($supplier, $id, [$line => '470.00'], $this->userId);
        self::assertSame([
            ['code' => '132', 'side' => 'debit', 'amount' => '20.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:debit'],
            ['code' => '131', 'side' => 'credit', 'amount' => '20.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:credit'],
        ], $this->entry($supplier, $this->adjustmentEntry($supplier, $id, 2)));
        $counter = $this->documents->reverse($supplier, $id, [], $this->userId)['reversal'];
        self::assertSame([
            ['code' => '131', 'side' => 'debit', 'amount' => '470.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:credit'],
            ['code' => '132', 'side' => 'credit', 'amount' => '470.00', 'pair_no' => 1, 'line_text' => 'stock.line.1:debit'],
        ], $this->entry($supplier, (int) $counter['journal_entry_id']));
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $card));
    }

    private function legacyText(int $supplier, int $entry): void
    {
        $this->db->pdo()->prepare("UPDATE journal_entry_lines credit JOIN journal_entry_lines debit
            ON debit.supplier_id = credit.supplier_id AND debit.entry_id = credit.entry_id AND debit.pair_no = credit.pair_no AND debit.side = 'debit'
            SET credit.line_text = debit.line_text WHERE credit.supplier_id = ? AND credit.entry_id = ? AND credit.side = 'credit'")
            ->execute([$supplier, $entry]);
    }

    private function adjustmentEntry(int $supplier, int $document, int $revision): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT journal_entry_id FROM stock_accounting_adjustments WHERE supplier_id = ? AND document_id = ? AND revision = ?');
        $stmt->execute([$supplier, $document, $revision]);
        return (int) $stmt->fetchColumn();
    }

    private function entry(int $supplier, int $entry): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT a.account_code AS code, l.side, l.amount, l.pair_no, l.line_text
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? ORDER BY l.line_no');
        $stmt->execute([$supplier, $entry]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
