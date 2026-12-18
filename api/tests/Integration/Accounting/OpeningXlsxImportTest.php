<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\SaldoRepository;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceService;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceXlsx;
use MyInvoice\Service\Accounting\Activation\OpeningItemsXlsx;
use MyInvoice\Service\Accounting\Activation\OpeningXlsx;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Service\Bank\StatementMatcher;
use MyInvoice\Service\Invoice\FinalFromProformaCreator;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class OpeningXlsxImportTest extends BankPostingTestCase
{
    private const ISSUE = '2098-12-10';
    private const OPENING = '2099-01-01';

    public function testTwoSheetsSupplyFiftyItemsAndBothBankPaymentsClearTheirOwnAnalytic(): void
    {
        $pdo = $this->db->pdo();
        $this->prepareOpeningDate();
        $this->analytic('311.018');
        $this->analytic('311.019');
        $this->analytic('321.018');
        $this->analytic('321.019');
        $this->analytic('314.018');
        $this->analytic('324.018');

        $dimensionRepo = $this->container->get(DimensionRepository::class);
        $type = $dimensionRepo->createType($this->supplierId, false, ['code' => 'PSX', 'name' => 'Testovací dimenze', 'kind' => 'custom']);
        $value = $dimensionRepo->createValue($dimensionRepo->findType($this->supplierId, $type), ['code' => 'A', 'name' => 'Testovací hodnota']);

        $balanceData = $this->workbook('balance', [
            ['311.018', '', 1000, '', 'PSX=A'],
            ['311.019', '', 1000, '', ''],
            ['321.018', '', '', 990, ''],
            ['321.019', '', '', 1080, ''],
            ['314.018', '', 150, '', ''],
            ['324.018', '', '', 80, ''],
        ]);
        $balance = $this->container->get(OpeningBalanceXlsx::class)->preview($this->supplierId, self::OPENING, $balanceData);
        self::assertSame([], $balance['errors']);
        self::assertTrue($balance['totals']['balanced']);

        $opening = $this->container->get(OpeningBalanceService::class);
        $draft = $opening->saveDraft($this->supplierId, $balance['rows'], $balance['file_hash'], self::OPENING);
        self::assertSame([$type => $value], $draft['rows'][0]['dimensions']);
        $entry = $opening->post($this->supplierId, self::OPENING, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        $dimensions = $pdo->prepare(
            'SELECT COUNT(*) FROM journal_entry_line_dimensions d JOIN journal_entry_lines l ON l.id = d.line_id WHERE l.entry_id = ? AND d.dimension_value_id = ?'
        );
        $dimensions->execute([$entry['journal_entry_id'], $value]);
        self::assertGreaterThanOrEqual(1, (int) $dimensions->fetchColumn());

        $partner = [
            'normalization_version' => AresClient::NORMALIZATION_VERSION, 'found' => true,
            'data' => ['ic' => '99999999', 'company_name' => 'Syntetický partner testu', 'street' => 'Test 1', 'city' => 'Test', 'zip' => '111 11', 'country_iso2' => 'CZ'],
        ];
        $pdo->prepare('INSERT INTO ares_cache (ic, payload) VALUES (?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = NOW()')
            ->execute(['99999999', json_encode($partner, JSON_THROW_ON_ERROR)]);

        $sales = $purchases = [];
        for ($i = 1; $i <= 24; $i++) {
            $sales[] = $this->document('vydaná', 'FV-PSX-' . $i, $i, 125, 83, $i <= 12 ? '311.018' : '311.019');
            $purchases[] = $this->document('přijatá', 'PF-PSX-' . $i, $i + 100, 125, $i <= 12 ? 82.50 : 90, $i <= 12 ? '321.018' : '321.019');
        }
        $sales[0][10] = $sales[12][10] = 87;
        $sales[] = $this->document('záloha', 'ZL-PSX-S', 90, 100, 20, '324.018');
        $purchases[] = $this->document('záloha', 'ZL-PSX-P', 190, 150, 0, '314.018');

        $imports = $this->container->get(OpeningItemsXlsx::class);
        $saleData = $this->workbook('issued', $sales);
        $salePlan = $imports->preview($this->supplierId, 'issued', $saleData, true, true);
        self::assertSame([], $salePlan['errors']);
        self::assertSame('ares', $salePlan['partners']['99999999']['source']);
        self::assertSame([0.0, 0.0], array_column($salePlan['coverage'], 'difference'));
        $sale = $imports->apply($this->supplierId, 'issued', $saleData, $salePlan['preview_hash'], $this->userId, true, true);
        $purchaseData = $this->workbook('purchase', $purchases);
        $purchasePlan = $imports->preview($this->supplierId, 'purchase', $purchaseData, true, true);
        self::assertSame([], $purchasePlan['errors']);
        self::assertSame('existing', $purchasePlan['partners']['99999999']['source']);
        self::assertSame([0.0, 0.0], array_column($purchasePlan['coverage'], 'difference'));
        $purchase = $imports->apply($this->supplierId, 'purchase', $purchaseData, $purchasePlan['preview_hash'], $this->userId, true, true);
        self::assertCount(25, $sale['documents']);
        self::assertCount(25, $purchase['documents']);

        $accounts = $this->accounts->codeToIdMap($this->supplierId);
        $saldo = $this->container->get(SaldoRepository::class);
        $this->assertSaldo($saldo, $accounts['311.018']['id'], '311.018', self::OPENING, 1000.0, 12);
        $this->assertSaldo($saldo, $accounts['321.018']['id'], '321.018', self::OPENING, -990.0, 12);
        $this->assertSaldo($saldo, $accounts['324.018']['id'], '324.018', self::OPENING, -80.0, 1);
        $this->assertSaldo($saldo, $accounts['314.018']['id'], '314.018', self::OPENING, 150.0, 1);

        $saleId = $sale['documents'][0]['id'];
        $purchaseId = $purchase['documents'][0]['id'];
        $statement = $this->statement();
        $matcher = new StatementMatcher(
            $this->db, $this->container->get(FinalFromProformaCreator::class),
            payments: $this->container->get(InvoicePaymentService::class),
        );
        $income = $this->transaction($statement, 87.0, ['variable_symbol' => '1']);
        $saleMatch = $matcher->match($income);
        self::assertSame($saleId, $saleMatch['invoice_id'] ?? null, json_encode($saleMatch, JSON_THROW_ON_ERROR));
        $expense = $this->transaction($statement, -82.50, ['variable_symbol' => '101']);
        $purchaseMatch = $matcher->match($expense);
        self::assertSame($purchaseId, $purchaseMatch['purchase_invoice_id'] ?? null, json_encode($purchaseMatch, JSON_THROW_ON_ERROR));
        foreach ([$income => '311.018', $expense => '321.018'] as $tx => $code) {
            $result = $this->service->handleTransaction($tx, $this->userId);
            self::assertSame('posted', $result['action'], json_encode($result, JSON_THROW_ON_ERROR));
            $lines = $this->journal->find((int) $result['entry_id'], $this->supplierId)['lines'];
            self::assertContains($accounts[$code]['id'], array_map('intval', array_column($lines, 'account_id')));
        }
        $this->assertSaldo($saldo, $accounts['311.018']['id'], '311.018', '2099-12-31', 913.0, 11);
        $this->assertSaldo($saldo, $accounts['321.018']['id'], '321.018', '2099-12-31', -907.5, 11);
        $advanceTx = $this->transaction($statement, 20.0, ['variable_symbol' => '90']);
        $advanceMatch = $matcher->match($advanceTx);
        self::assertSame($sale['documents'][24]['id'], $advanceMatch['invoice_id'] ?? null, json_encode($advanceMatch, JSON_THROW_ON_ERROR));
        self::assertSame('posted', $this->service->handleTransaction($advanceTx, $this->userId)['action']);
        $this->assertSaldo($saldo, $accounts['324.018']['id'], '324.018', '2099-12-31', -100.0, 1);

        try {
            $imports->preview($this->supplierId, 'issued', $saleData, true, true);
            self::fail('Soubor se stejným otiskem musí být odmítnut.');
        } catch (PostingException $e) {
            self::assertSame('opening_xlsx_duplicate', $e->errorCode);
        }
    }

    public function testBalancePreviewShowsMissingAnalyticsAndRejectsCounterAccount(): void
    {
        $this->prepareOpeningDate();
        $content = $this->workbook('balance', [
            ['311.970', 'Testovací pohledávka', 124, '', ''],
            ['701', '', '', 124, ''],
        ]);
        $preview = $this->container->get(OpeningBalanceXlsx::class)->preview($this->supplierId, self::OPENING, $content);
        self::assertSame(['account_missing', 'balance_account'], array_column($preview['errors'], 'code'));
        self::assertSame(['311.970'], array_column($preview['missing_accounts'], 'account_code'));
        self::assertFalse($preview['totals']['balanced']);
    }

    private function prepareOpeningDate(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET accounting_starts_on = ? WHERE id = ?')->execute([self::OPENING, $this->supplierId]);
    }

    private function workbook(string $scope, array $rows): string
    {
        $book = $this->container->get(OpeningXlsx::class)->template($scope);
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($rows, null, 'A2', true);
        foreach ($rows as $offset => $row) {
            $line = $offset + 2;
            if ($scope === 'balance') {
                $sheet->setCellValueExplicit('A' . $line, $row[0], DataType::TYPE_STRING);
            } else {
                $sheet->setCellValueExplicit('C' . $line, $row[2], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('M' . $line, $row[12], DataType::TYPE_STRING);
            }
        }
        $tmp = tempnam(sys_get_temp_dir(), 'opening-xlsx-test-');
        try {
            (new Xlsx($book))->save($tmp);
            return file_get_contents($tmp);
        } finally {
            $book->disconnectWorksheets();
            unlink($tmp);
        }
    }

    private function document(string $type, string $number, int $vs, float $total, float $remaining, string $account): array
    {
        return [$type, $number, str_pad((string) $vs, 10, '0', STR_PAD_LEFT), '99999999', '', self::ISSUE, '', '2099-01-10', 'CZK', $total, $remaining, '', $account];
    }

    private function analytic(string $code): void
    {
        $parent = $this->accounts->findByCode($this->supplierId, substr($code, 0, 3));
        self::assertNotNull($parent);
        $this->accounts->insert($this->supplierId, [
            'account_code' => $code, 'parent_id' => $parent['id'], 'name' => 'Test ' . $code,
            'account_type' => $parent['account_type'], 'normal_side' => $parent['normal_side'],
            'is_synthetic' => false,
        ]);
    }

    private function assertSaldo(SaldoRepository $saldo, int $id, string $code, string $date, float $expected, int $count): void
    {
        $items = $saldo->openItems($this->supplierId, $id, $date, $code);
        self::assertCount($count, $items);
        $total = array_sum(array_map(static fn (array $row): float => round($row['booked_signed'] * (1.0 - $row['paid_ratio']), 2), $items));
        self::assertEqualsWithDelta($expected, $total, 0.001);
    }
}
