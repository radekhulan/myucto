<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use MyInvoice\Service\Stock\StockDeliveryCases;
use MyInvoice\Service\Stock\StockException;

final class StockDeliveryCasesTest extends StockTestCase
{
    public function testHoldLimitsIssuesAndReplayUntilExplicitResolution(): void
    {
        $sid = $this->createSupplier('double_entry');
        $settings = $this->container->get(StockAccountingMethodSettings::class);
        $cases = $this->container->get(StockDeliveryCases::class);
        $this->rejects('delivery_disabled', fn () => $cases->list($sid, []));
        $this->container->get(AccountingPeriodRepository::class)->create($sid, 2024, '2024-01-01', '2024-12-31');
        $preview = $settings->preview($sid, '2024-01-01', 'A');
        $state = $settings->configure($sid, '2024-01-01', 'A', $settings->state($sid)['revision'], $this->userId, hash: $preview['hash']);
        $this->rejects('delivery_disabled', fn () => $cases->list($sid, []));
        $features = $state['features'];
        $features['fulfillment'] = true;
        $state = $settings->configure($sid, '2024-01-01', 'A', $state['revision'], $this->userId, $features);
        $this->container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($sid, '2024-01-01');
        $warehouse = $this->warehouse($sid);
        $item = $this->item($sid, 'KAR');
        $receipt = $this->receiveStock($sid, $warehouse, $item, '10', 17, '2024-01-04');
        $line = $cases->list($sid, ['document' => $receipt['doc_number']])['items'][0];
        $data = ['line_id' => (int) $line['id'], 'kind' => 'quarantine', 'quantity' => '4,5',
            'opened_on' => '2024-01-06', 'due_on' => '2024-01-31', 'owner_name' => 'Kontrola kvality',
            'evidence' => 'Zápis K1', 'request_key' => '55556666-0000-0000-0000-000000000001'];
        $case = $cases->write($sid, $data, $this->userId);
        self::assertSame($case, $cases->write($sid, $data, $this->userId));
        $this->rejects('delivery_duplicate', fn () => $cases->write($sid, array_replace($data, ['quantity' => '1']), $this->userId));
        $this->rejects('delivery_qty', fn () => $cases->write($sid, array_replace($data, ['quantity' => '6',
            'request_key' => '55556666-0000-0000-0000-000000000002']), $this->userId));
        self::assertSame(1, $cases->list($sid, [])['total']);
        $features['fulfillment'] = false;
        $this->rejects('stock_method_active_fulfillment', fn () =>
            $settings->configure($sid, '2024-01-01', 'A', $state['revision'], $this->userId, $features));
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->levels->lockLevels($sid, [['warehouse_id' => $warehouse, 'stock_item_id' => $item]]);
            $this->rejects('stock_quarantine_balance', fn () => $this->levels->applyIssue($sid, $warehouse, $item, 5501));
            $this->rejects('stock_quarantine_balance', fn () => $this->levels->setLevel($sid, $warehouse, $item, 4499, 7648));
            self::assertSame(4500, $this->levels->applyIssue($sid, $warehouse, $item, 5500)['qtyT']);
        } finally {
            $pdo->rollBack();
        }
        $close = ['case_id' => $case['id'], 'closed_on' => '2024-01-23', 'resolution' => 'Uvolněno po zkoušce'];
        self::assertSame($case, $cases->write($sid, $close, $this->userId));
        $this->rejects('delivery_closed', fn () => $cases->write($sid, $close, $this->userId));
        self::assertSame(1, $cases->list($sid, ['closed' => '1'])['total']);
        self::assertSame(0, $cases->list($sid, [])['total']);
        $settings->configure($sid, '2024-01-01', 'A', $state['revision'], $this->userId, $features);
        $this->rejects('delivery_disabled', fn () => $cases->list($sid, []));
    }

    private function rejects(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Očekáváno ' . $code);
        } catch (StockException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }
}
