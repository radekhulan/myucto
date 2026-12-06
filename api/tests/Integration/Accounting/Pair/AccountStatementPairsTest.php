<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Pair;

use MyInvoice\Repository\LedgerReportRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Accounting\Reports\AccountStatementScope;
use MyInvoice\Service\Accounting\Reports\AccountStatementService;
use MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService;
use MyInvoice\Service\Accounting\Reports\GeneralLedgerService;
use MyInvoice\Service\Accounting\Reports\JournalLineContext;
use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\Pdf\AccountStatementPdfRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Opis účtu firmy s jednoduchým zápisem (kritérium d): každý pohyb má jediný protiúčet,
 * filtr a součty jdou podle dvojic. Starší zápis 1 : N se zobrazí rozložený za běhu se
 * stejnými čísly jako po fyzickém rozdělení; M : N zůstane v původním tvaru s označením.
 */
#[Group('integration')]
final class AccountStatementPairsTest extends TestCase
{
    use PairReportFixture;

    private AccountStatementService $statement;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->statement = $this->container->get(AccountStatementService::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
    }

    public function testBulkPaymentHasOneMovementPerPairWithSingleCounterAccount(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        self::assertTrue($this->pairEntryInPlace($entries['bulk']));

        $data = $this->build('221');
        $bulk = array_values(array_filter($data['items'], static fn (array $i): bool => $i['entry_id'] === $entries['bulk']));
        self::assertCount(3, $bulk, 'Hromadná platba = tři pohyby na 221.');
        self::assertSame(['321', '321', '568'], array_column($bulk, 'counter_accounts'));
        self::assertSame([-1210.0, -605.0, -15.0], array_map(static fn (array $i): float => $i['side'] === 'credit' ? -$i['amount'] : $i['amount'], $bulk));
        foreach ($bulk as $item) {
            self::assertSame(JournalLineContext::PAIR_STATUS_PAIRED, $item['pair_status']);
            self::assertNotNull($item['pair_no']);
            self::assertSame($this->accountId($item['counter_accounts']), $item['counter_account_id']);
            self::assertNull($item['pair_piece']);
        }

        $filtered = $this->build('221', '568');
        self::assertSame(1, $filtered['total']);
        self::assertCount(1, $filtered['items']);
        self::assertSame(15.0, $filtered['items'][0]['amount']);
        self::assertSame(['md' => 0.0, 'd' => 15.0], ['md' => $filtered['counter_filter']['md'], 'd' => $filtered['counter_filter']['d']]);

        $this->assertCounterTotalsMatchTurnover($data);
        $totals = $this->totalsByCode($data);
        self::assertSame(['md' => 0, 'd' => 2181500], $totals['321'], '321 = 1 210 + 605 + 20 000 (stroj).');
        self::assertSame(['md' => 0, 'd' => 1500], $totals['568']);
    }

    public function testOlderOneToManyEntryIsExpandedLikePhysicalPairs(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');

        $derived = $this->build('221');
        $derivedFiltered = $this->build('221', '568');
        $bulk = array_values(array_filter($derived['items'], static fn (array $i): bool => $i['entry_id'] === $entries['bulk']));
        self::assertCount(3, $bulk, 'Řádek 221 hromadné platby se rozbalí na tři díly.');
        self::assertSame([1, 2, 3], array_column($bulk, 'pair_piece'));
        self::assertSame(['321', '321', '568'], array_column($bulk, 'counter_accounts'));
        self::assertSame(array_fill(0, 3, JournalLineContext::PAIR_STATUS_DERIVED), array_column($bulk, 'pair_status'));
        self::assertSame([1210.0, 605.0, 15.0], array_column($bulk, 'amount'));
        // Zůstatek po dílech: před platbou 1 210, po ní -620.
        self::assertSame([0.0, -605.0, -620.0], array_column($bulk, 'balance'));
        self::assertSame(1, $derivedFiltered['total'], 'Stránkování a počet jdou dál po řádcích deníku.');
        self::assertCount(1, $derivedFiltered['items']);
        self::assertSame(15.0, $derivedFiltered['items'][0]['amount']);
        self::assertSame(-620.0, $derivedFiltered['items'][0]['balance'], 'Zůstatek po dílu, ne součet vybraných dílů.');
        // Od nejnovějšího (pokladní kniha): tytéž pohyby i díly se stejnými zůstatky, jen obráceně.
        self::assertSame(array_reverse(self::movements($derived)), self::movements($this->build('221', null, true)));

        // Totéž po fyzickém rozdělení: pohyby, protiúčty, zůstatky i součty se nezmění.
        $this->pairAllInPlace($entries);
        $paired = $this->build('221');
        $pairedFiltered = $this->build('221', '568');
        self::assertSame(self::movements($derived), self::movements($paired));
        self::assertSame(self::movements($derivedFiltered), self::movements($pairedFiltered));
        self::assertSame($derived['counter_totals'], $paired['counter_totals']);
        self::assertSame($derivedFiltered['counter_filter'], $pairedFiltered['counter_filter']);
        self::assertSame($derived['closing_balance'], $paired['closing_balance']);
    }

    public function testInvoiceHubAndRedStornoOnReceivableAccount(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');

        $data = $this->build('311');
        $invoice = array_values(array_filter($data['items'], static fn (array $i): bool => $i['entry_id'] === $entries['sale2']));
        self::assertSame(['602', '343.200', '604', '343.200'], array_column($invoice, 'counter_accounts'));
        self::assertSame([10000.0, 2100.0, 1000.0, 120.0], array_column($invoice, 'amount'));

        $storno = array_values(array_filter($data['items'], static fn (array $i): bool => $i['entry_id'] === $entries['storno']));
        self::assertSame(['602', '343.200'], array_column($storno, 'counter_accounts'));
        self::assertSame([-100.0, -21.0], array_column($storno, 'amount'), 'Červené storno zůstává záporné i po dílech.');

        $filtered = $this->build('311', '343');
        $filteredInvoice = array_values(array_filter($filtered['items'], static fn (array $i): bool => $i['entry_id'] === $entries['sale2']));
        self::assertSame([2100.0, 120.0], array_column($filteredInvoice, 'amount'), 'Filtr syntetiky 343 vybere díly analytiky 343.200.');
        self::assertSame(['md' => 2409.0, 'd' => 0.0], ['md' => $filtered['counter_filter']['md'], 'd' => $filtered['counter_filter']['d']]);
        $this->assertCounterTotalsMatchTurnover($data);
    }

    public function testManyToManyAndAmbiguousEntriesStayCompositeUntilPaired(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');

        $data = $this->build('211');
        $byEntry = [];
        foreach ($data['items'] as $item) {
            $byEntry[$item['entry_id']][] = $item;
        }
        foreach ($byEntry[$entries['mn']] as $item) {
            self::assertSame(JournalLineContext::PAIR_STATUS_COMPOSITE, $item['pair_status']);
            self::assertNull($item['counter_account_id']);
            self::assertSame('512, 513', $item['counter_accounts'], 'M : N zůstává v původním tvaru.');
        }
        // Dvě dvojice se shodnou částkou 100: dvojici řádků nejde jednoznačně určit bez převodu.
        foreach ($byEntry[$entries['cash']] as $item) {
            self::assertSame(JournalLineContext::PAIR_STATUS_COMPOSITE, $item['pair_status']);
            self::assertSame('512, 513', $item['counter_accounts']);
        }

        self::assertTrue($this->pairEntryInPlace($entries['cash']));
        self::assertFalse($this->pairEntryInPlace($entries['mn']), 'M : N převod nerozdělí.');
        $after = $this->build('211');
        $cash = array_values(array_filter($after['items'], static fn (array $i): bool => $i['entry_id'] === $entries['cash']));
        self::assertSame(['512', '513'], array_column($cash, 'counter_accounts'));
        self::assertSame([JournalLineContext::PAIR_STATUS_PAIRED, JournalLineContext::PAIR_STATUS_PAIRED], array_column($cash, 'pair_status'));
        $filtered = $this->build('211', '512');
        $filteredCash = array_values(array_filter($filtered['items'], static fn (array $i): bool => $i['entry_id'] === $entries['cash']));
        self::assertCount(1, $filteredCash, 'Filtr 512 vybere jen řádek své dvojice.');
        self::assertSame($data['counter_totals'], $after['counter_totals'], 'Součty po protiúčtech se rozdělením nemění.');
        $this->assertCounterTotalsMatchTurnover($after);
    }

    public function testAccountStatementOfPairedFirmCarriesPairFieldsOnEveryMovement(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        $this->pairAllInPlace($entries);

        foreach (['221', '311', '321', '211', '343', '602'] as $code) {
            $data = $this->build($code);
            self::assertNotSame([], $data['items']);
            foreach ($data['items'] as $item) {
                self::assertArrayHasKey('pair_no', $item);
                self::assertArrayHasKey('counter_account_id', $item);
                self::assertArrayHasKey('pair_status', $item);
                if ($item['entry_id'] === $entries['mn']) {
                    continue;
                }
                self::assertSame(JournalLineContext::PAIR_STATUS_PAIRED, $item['pair_status'], $code . ' ' . $item['document_no']);
                self::assertStringNotContainsString(',', (string) $item['counter_accounts'], 'Jediný protiúčet: ' . $code);
            }
            $this->assertCounterTotalsMatchTurnover($data);
        }
    }

    public function testStatementExportsShowSingleCounterAndMarkManyToMany(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        $this->pairEntryInPlace($entries['cash']);
        $data = $this->build('211');
        $data['from'] = self::YEAR . '-01-01';
        $data['to'] = self::YEAR . '-12-31';
        self::assertSame('pairs', $data['layout']);

        $renderer = $this->container->get(AccountStatementPdfRenderer::class);
        $html = (string) (new \ReflectionMethod($renderer, 'renderTemplate'))->invoke($renderer, 'account_statement.twig', $data);
        self::assertSame(1, substr_count($html, '512, 513 (M : N)'), 'Řádek zápisu M : N nese značku.');
        self::assertStringContainsString('<td class="col-counter">512</td>', $html);
        self::assertStringStartsWith('%PDF', $renderer->render($data));

        $bytes = $this->container->get(ReportXlsxExporter::class)->accountStatement($data)['bytes'];
        $tmp = tempnam(sys_get_temp_dir(), 'pairstmt_');
        file_put_contents($tmp, $bytes);
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
        @unlink($tmp);
        $counters = [];
        foreach ($sheet->getRowIterator(6) as $row) {
            $value = (string) $sheet->getCell('F' . $row->getRowIndex())->getValue();
            if ($value !== '') {
                $counters[] = $value;
            }
        }
        self::assertContains('512, 513 (M : N)', $counters);
        self::assertContains('512', $counters);
        self::assertContains('221', $counters);
    }

    public function testGeneralLedgerDetailShowsSingleCounterAccountForPairs(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        $this->pairAllInPlace($entries);
        $this->entryForms->forget();

        $ledger = $this->container->get(GeneralLedgerService::class)->build($this->supplierId, $this->periodId, null, null, false, [], false, true);
        $lines = [];
        foreach ($this->container->get(GeneralLedgerDetailService::class)->events($this->supplierId, $ledger, [], false) as $event) {
            if ($event['kind'] === 'line') {
                $lines[] = $event['item'];
            }
        }
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            if ($line['entry_id'] === $entries['mn']) {
                continue;
            }
            self::assertStringNotContainsString(',', (string) $line['counter_accounts'], 'Rozpis hlavní knihy: jediný protiúčet u dvojice.');
        }
        $bulk = array_values(array_filter($lines, static fn (array $l): bool => $l['entry_id'] === $entries['bulk'] && $l['account_code'] === '221'));
        self::assertSame(['321', '321', '568'], array_column($bulk, 'counter_accounts'));
        self::assertSame(array_fill(0, 3, JournalLineContext::PAIR_STATUS_PAIRED), array_column($bulk, 'pair_status'));
    }

    public function testGeneralLedgerDetailExpandsOlderOneToManyLikeStatement(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        $derived = $this->ledgerDetailLines();
        $bulk = array_values(array_filter($derived, static fn (array $l): bool => $l['entry_id'] === $entries['bulk'] && $l['account_code'] === '221'));
        self::assertSame(['321', '321', '568'], array_column($bulk, 'counter_accounts'), 'Řádek 221 hromadné platby se rozloží na díly jako v opisu.');
        self::assertSame([1, 2, 3], array_column($bulk, 'pair_piece'));
        self::assertSame(array_fill(0, 3, JournalLineContext::PAIR_STATUS_DERIVED), array_column($bulk, 'pair_status'));
        self::assertSame([1210.0, 605.0, 15.0], array_column($bulk, 'amount'));
        self::assertSame(['credit', 'credit', 'credit'], array_column($bulk, 'side'));
        $mn = array_values(array_filter($derived, static fn (array $l): bool => $l['entry_id'] === $entries['mn']));
        self::assertNotSame([], $mn);
        self::assertSame([JournalLineContext::PAIR_STATUS_COMPOSITE], array_values(array_unique(array_column($mn, 'pair_status'))));

        // Po fyzickém rozdělení stejné pohyby, protiúčty a zůstatky.
        $this->pairAllInPlace($entries);
        $paired = $this->ledgerDetailLines();
        $keep = static fn (array $lines): array => array_map(static fn (array $l): array => [
            $l['entry_id'], $l['account_code'], $l['counter_accounts'], (float) $l['amount'], $l['balance'],
        ], array_values(array_filter($lines, static fn (array $l): bool => $l['entry_id'] === $entries['bulk'])));
        self::assertSame($keep($derived), $keep($paired));
    }

    /**
     * Rozbalený měsíc hlavní knihy s filtrem dimenze u firmy s jednoduchým zápisem: řádky
     * jdou z dimenzního zdroje (díl rozpadu), dvojice a protiúčet se berou ze základního řádku.
     */
    public function testLedgerScopeWithDimensionKeepsPairsOfBaseLine(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        $this->pairAllInPlace($entries);
        [$type, $values] = $this->dimensionType();
        $pdo = $this->db->pdo();
        $line = static function (int $entryId, string $amount) use ($pdo): int {
            $stmt = $pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
                                    WHERE l.entry_id = ? AND a.account_code = '221' AND l.amount = ?");
            $stmt->execute([$entryId, $amount]);
            return (int) $stmt->fetchColumn();
        };
        // Hromadná platba po dvojicích: 1 210 rozpad 60 / 40, 605 celé na hodnotě a, 15 bez dimenze.
        foreach (['a' => '0.6', 'b' => '0.4'] as $value => $share) {
            $pdo->prepare('INSERT INTO journal_entry_line_dimension_splits (line_id,dimension_type_id,dimension_value_id,supplier_id,share) VALUES (?,?,?,?,?)')
                ->execute([$line($entries['bulk'], '1210.00'), $type, $values[$value], $this->supplierId, $share]);
        }
        $pdo->prepare('INSERT INTO journal_entry_line_dimensions (supplier_id,line_id,dimension_type_id,dimension_value_id) VALUES (?,?,?,?)')
            ->execute([$this->supplierId, $line($entries['bulk'], '605.00'), $type, $values['a']]);

        $data = $this->buildScoped('221', new AccountStatementScope(
            ['dimension' => new DimensionFilter($type, $values['a'], [$values['a']])],
            self::YEAR . '-01-01',
        ));
        self::assertSame('pairs', $data['layout']);
        self::assertSame(2, $data['total']);
        self::assertNull($data['counter_totals'], 'Součty podle protiúčtu se s filtrem knihy nepočítají.');
        self::assertSame([726.0, 605.0], array_column($data['items'], 'amount'), 'Díl rozpadu 60 % a celý řádek s hodnotou.');
        self::assertSame(['321', '321'], array_column($data['items'], 'counter_accounts'));
        self::assertSame([JournalLineContext::PAIR_STATUS_PAIRED, JournalLineContext::PAIR_STATUS_PAIRED], array_column($data['items'], 'pair_status'));
        self::assertSame([null, null], array_column($data['items'], 'pair_piece'));
        self::assertNotContains(null, array_column($data['items'], 'pair_no'));
        self::assertSame(['md' => 0.0, 'd' => 1331.0], ['md' => $data['turnover_md'], 'd' => $data['turnover_d']]);
        self::assertSame(-1331.0, $data['closing_balance'] - $data['opening_balance']);

        $repo = $this->container->get(LedgerReportRepository::class);
        $rows = $repo->accountLines($this->supplierId, $this->accountId('221'), self::YEAR . '-01-01', self::YEAR . '-01-31', 50, 0, true, null, true, new AccountStatementScope(
            ['dimension' => new DimensionFilter($type, $values['a'], [$values['a']])],
        ));
        $pairNos = array_column($rows, 'pair_no');
        self::assertCount(2, $pairNos);
        self::assertNotContains(null, $pairNos, 'pair_no ze základního řádku, dimenzní zdroj ho nenese.');
    }

    /**
     * Řádek staršího zápisu 1 : N s dílem rozpadu dimenze se na díly dvojic nerozkládá
     * (díly by nedaly částku dílu rozpadu) a zůstává jedním pohybem.
     */
    public function testLedgerScopeWithDimensionShareDoesNotExpandDerivedPieces(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        [$type, $values] = $this->dimensionType();
        foreach (['a' => '0.5', 'b' => '0.5'] as $value => $share) {
            $this->db->pdo()->prepare("INSERT INTO journal_entry_line_dimension_splits (line_id,dimension_type_id,dimension_value_id,supplier_id,share)
                SELECT l.id, ?, ?, l.supplier_id, ? FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
                 WHERE l.entry_id = ? AND a.account_code = '221'")
                ->execute([$type, $values[$value], $share, $entries['bulk']]);
        }

        $data = $this->buildScoped('221', new AccountStatementScope(['dimension' => new DimensionFilter($type, $values['a'], [$values['a']])]));
        self::assertSame([915.0], array_column($data['items'], 'amount'));
        self::assertSame([null], array_column($data['items'], 'pair_piece'));
        self::assertSame([JournalLineContext::PAIR_STATUS_DERIVED], array_column($data['items'], 'pair_status'));
    }

    /**
     * Den PS a bez analytik (zúžení bez filtrů) jdou s filtrem protiúčtu po dvojicích:
     * pořadí parametrů technického filtru, zúžení a partnera dvojice musí sedět.
     */
    public function testLedgerScopeOpeningDayWithPairCounterFilter(): void
    {
        $entries = $this->postScenario();
        $this->switchToSingle(self::YEAR . '-01-01');
        $this->pairAllInPlace($entries);

        $filtered = $this->buildScoped('221', new AccountStatementScope([], self::YEAR . '-01-01', false), '568');
        self::assertSame(1, $filtered['total']);
        self::assertSame([15.0], array_column($filtered['items'], 'amount'));
        self::assertSame(['md' => 0.0, 'd' => 15.0], ['md' => $filtered['counter_filter']['md'], 'd' => $filtered['counter_filter']['d']]);
        self::assertNotNull($filtered['counter_totals'], 'Bez filtrů knihy součty podle protiúčtu zůstávají.');

        $synthetic = $this->buildScoped('343', new AccountStatementScope([], self::YEAR . '-01-01', false));
        self::assertSame(0, $synthetic['total'], 'Bez analytik: syntetika 343 vlastní pohyby nemá.');
        self::assertSame([], $synthetic['counter_totals']);
    }

    /** @return array{0:int, 1:array<string,int>} */
    private function dimensionType(): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,'test_pairs','Synthetic pairs','custom')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $values = [];
        foreach (['a', 'b'] as $code) {
            $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')->execute([$type, $this->supplierId, $code, 'Synthetic ' . $code]);
            $values[$code] = (int) $pdo->lastInsertId();
        }
        return [$type, $values];
    }

    /** @return array<string,mixed> */
    private function buildScoped(string $code, AccountStatementScope $scope, ?string $counter = null): array
    {
        $this->entryForms->forget();
        return $this->statement->build(
            $this->supplierId,
            $this->accountId($code),
            self::YEAR . '-01-01',
            self::YEAR . '-01-31',
            1,
            200,
            false,
            $counter === null ? null : $this->accountId($counter),
            $scope,
        );
    }

    /** @return list<array<string,mixed>> */
    private function ledgerDetailLines(): array
    {
        $this->entryForms->forget();
        $ledger = $this->container->get(GeneralLedgerService::class)->build($this->supplierId, $this->periodId, null, null, false, [], false, true);
        $lines = [];
        foreach ($this->container->get(GeneralLedgerDetailService::class)->events($this->supplierId, $ledger, [], false) as $event) {
            if ($event['kind'] === 'line') {
                $lines[] = $event['item'];
            }
        }
        return $lines;
    }

    /** @return array<string,mixed> */
    private function build(string $code, ?string $counter = null, bool $newestFirst = false): array
    {
        $this->entryForms->forget();
        return $this->statement->build(
            $this->supplierId,
            $this->accountId($code),
            self::YEAR . '-01-01',
            self::YEAR . '-12-31',
            1,
            200,
            false,
            $counter === null ? null : $this->accountId($counter),
            newestFirst: $newestFirst,
        );
    }

    /** @param array<string,mixed> $data */
    private function assertCounterTotalsMatchTurnover(array $data): void
    {
        $md = 0;
        $d = 0;
        foreach ($data['counter_totals'] as $row) {
            $md += self::cents($row['md']);
            $d += self::cents($row['d']);
        }
        self::assertSame(self::cents($data['turnover_md']), $md, 'Σ protiúčtů MD = obrat MD');
        self::assertSame(self::cents($data['turnover_d']), $d, 'Σ protiúčtů D = obrat D');
        // Součet pohybů opisu (po dílech) = obrat.
        $itemsMd = 0;
        $itemsD = 0;
        foreach ($data['items'] as $item) {
            if ($item['side'] === 'debit') {
                $itemsMd += self::cents($item['amount']);
            } else {
                $itemsD += self::cents($item['amount']);
            }
        }
        self::assertSame([$md, $d], [$itemsMd, $itemsD], 'Σ pohybů opisu = obrat');
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,array{md:int,d:int}>
     */
    private function totalsByCode(array $data): array
    {
        $out = [];
        foreach ($data['counter_totals'] as $row) {
            $out[(string) $row['account_code']] = ['md' => self::cents($row['md']), 'd' => self::cents($row['d'])];
        }
        return $out;
    }

    /**
     * Pohyby bez identity řádku (id, číslo dvojice, stav): co uživatel vidí.
     *
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function movements(array $data): array
    {
        return array_map(static fn (array $i): array => [
            'entry_id' => $i['entry_id'],
            'side'     => $i['side'],
            'amount'   => $i['amount'],
            'balance'  => $i['balance'],
            'counter'  => $i['counter_accounts'],
            'counter_id' => $i['counter_account_id'],
        ], $data['items']);
    }
}
