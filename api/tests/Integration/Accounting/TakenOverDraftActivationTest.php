<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AssetRepository;
use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\Assets\TakenOverDraftActivation;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tax\Return\BookedAccountingDepreciation;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Hromadné zařazení převzatých karet majetku, které převod nechal v konceptu. Odpisy roku
 * jsou v převzatém deníku (551 s inventárním číslem karty), počáteční stav karty je pokrývá.
 * Zařazení nesmí vytvořit žádný odpis ani zápis, DPPO pak kartu odpisuje daňově podle plánu
 * a blokace `draft_assets_551` zmizí. Karta, u které by modul odepsal měsíc z převzatého
 * deníku podruhé, se automaticky nezařadí.
 */
#[Group('integration')]
final class TakenOverDraftActivationTest extends TestCase
{
    private const YEAR = 2026;

    private Connection $db;
    private TakenOverDraftActivation $activation;
    private AssetService $assets;
    private AccountingPeriodRepository $periods;
    private DepreciationPostingService $depreciation;
    private TaxReturnService $returns;
    private ChartOfAccountsSeeder $seeder;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->activation = $container->get(TakenOverDraftActivation::class);
            $this->assets = $container->get(AssetService::class);
            $this->periods = $container->get(AccountingPeriodRepository::class);
            $this->depreciation = $container->get(DepreciationPostingService::class);
            $this->returns = $container->get(TaxReturnService::class);
            $this->seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0 || $czId === 0 || $currencyId === 0 || $vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                                   taxpayer_type, ic, dic, accounting_mode)
             VALUES ("Převzaté koncepty s.r.o.", "Zkušební 1", "Vzorov", "10000", ?, "koncepty@example.com", ?, ?, "po", "12345678", "CZ12345678", "double_entry")'
        )->execute([$czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->seeder->seedForSupplier($this->supplierId);
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->post(self::YEAR . '-03-15', [['311', 'debit', 1000000], ['602', 'credit', 1000000]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testActivationKeepsTakenOverDepreciationAndUnblocksDppo(): void
    {
        // 2. skupina rovnoměrně, VC 120 000, zařazení 12/2024: daňově odepsáno 2024 a 2025
        // (13 200 + 26 700), účetní plán 60 měsíců po 2 000; počáteční stav do 12/2026.
        $id = $this->draft('PREV-01', 120000, '2024-12-10', 2, 39900, 24, 48000);
        $this->takeOver($this->monthly(1, 12, ['PREV-01' => 2000]));
        $native = $this->assets->create($this->supplierId, [
            'inventory_number' => 'NOVY-01', 'name' => 'Nový stroj', 'input_price' => 80000.00,
            'acquisition_date' => self::YEAR . '-05-10', 'status' => 'draft', 'tax_method' => 'straight', 'tax_group' => 2,
            'acc_useful_life_months' => 60,
        ], ['user_id' => $this->userId]);
        $nativeId = (int) $native['asset']['id'];

        self::assertFalse($this->draftCheck()['ok']);
        self::assertSame([$id], array_column($this->listTakenOverDrafts(), 'id'), 'Filtr seznamu bere jen koncepty s převzatou historií.');

        $preview = $this->activation->preview($this->supplierId, self::YEAR);
        self::assertSame(['ready' => 1, 'review' => 0, 'blocked' => 0, 'booked_551' => 24000.0, 'taken_over_551' => 24000.0], $preview['summary']);
        $card = $preview['cards'][0];
        self::assertSame([$id, 'ready', '2026-12', '2026-12', 26700.0, null, []],
            [$card['id'], $card['state'], $card['covered_to'], $card['last_booked_month'], $card['tax_in_year'], $card['accounting_in_year'], $card['issues']]);
        self::assertNotContains($nativeId, array_column($preview['cards'], 'id'), 'Vlastní koncept bez převzaté historie se nezařazuje bez zápisu.');

        $entries = $this->rowCount('journal_entries');
        $result = $this->activation->activate($this->supplierId, self::YEAR, [$id], ['user_id' => $this->userId]);
        self::assertSame(['activated' => [$id], 'disposed' => [], 'failed' => []], $result);

        self::assertSame('in_use', $this->assets->get($this->supplierId, $id)['status']);
        self::assertSame($entries, $this->rowCount('journal_entries'), 'Zařazení převzaté karty nic neúčtuje.');
        self::assertSame(0, $this->rowCount('depreciation_entries'));
        $plan = $this->depreciation->previewYear($this->supplierId, self::YEAR);
        self::assertSame([0.0, 26700.0], [$plan['pending_accounting'], $plan['pending_tax']], 'Měsíce v převzatém deníku se znovu neodpisují, daňový odpis roku ano.');

        $booked = (new BookedAccountingDepreciation($this->db))->forPeriod($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        self::assertSame(['assets' => 1, 'amount' => 0.0, 'taken_over' => 0.0], $booked['drafts'], 'Zbývá jen vlastní koncept bez odpisů.');
        self::assertSame([24000.0, 0.0], [$booked['taken_over'], $booked['outside_cards']]);
        self::assertTrue($this->draftCheck()['ok']);
        self::assertSame(1, $this->rowCount('activity_log', "action = '" . TakenOverDraftActivation::AUDIT_ACTION . "'"));
    }

    /**
     * Převzatý deník odpisuje kartu až do prosince, počáteční stav ale končí v říjnu: modul by
     * listopad a prosinec odepsal podruhé. Karta se nezařadí a důvod je u ní.
     */
    public function testCardWhoseJournalRunsPastOpeningIsNotActivated(): void
    {
        $id = $this->draft('PREV-02', 120000, '2024-12-10', 2, 39900, 22, 44000);
        $this->takeOver($this->monthly(1, 12, ['PREV-02' => 2000]));

        $card = $this->activation->preview($this->supplierId, self::YEAR)['cards'][0];
        self::assertSame(['blocked', '2026-10'], [$card['state'], $card['covered_to']]);
        self::assertSame(['journal_beyond_opening'], array_column($card['issues'], 'code'));

        $result = $this->activation->activate($this->supplierId, self::YEAR, [$id], ['user_id' => $this->userId]);
        self::assertSame([], $result['activated']);
        self::assertSame('journal_beyond_opening', $result['failed'][0]['code']);
        self::assertSame('draft', $this->assets->get($this->supplierId, $id)['status']);
    }

    /**
     * Karta vyřazená v převzatém deníku s poznámkou převodu ke kontrole: po potvrzení se zařadí,
     * vyřadí bez zaúčtování a poznámka z popisu zmizí (zůstane v auditu).
     */
    public function testReviewedCardDisposedInJournalIsActivatedAndDisposedWithoutPosting(): void
    {
        $id = $this->draft('PREV-03', 60000, '2020-02-10', 1, 60000, 36, 60000,
            'Převod z POHODY - ke kontrole: majetek je v POHODĚ vyřazený 2026-03-31 a vyřazení je v převedeném deníku: po kontrole kartu zařaďte a vyřaďte bez zaúčtování.');
        $this->takeOver([$this->post(self::YEAR . '-03-31', [['082', 'debit', 60000], ['022', 'credit', 60000]], 'PREV-03')]);

        $card = $this->activation->preview($this->supplierId, self::YEAR)['cards'][0];
        self::assertSame('review', $card['state']);
        self::assertSame('2026-03-31', $card['disposal']['date']);
        self::assertCount(1, $card['review_notes']);

        $entries = $this->rowCount('journal_entries');
        $result = $this->activation->activate($this->supplierId, self::YEAR, [$id], ['user_id' => $this->userId]);
        self::assertSame(['activated' => [$id], 'disposed' => [$id], 'failed' => []], $result);
        $asset = $this->assets->get($this->supplierId, $id);
        self::assertSame(['disposed', '2026-03-31', null], [$asset['status'], $asset['disposal_date'], $asset['description']]);
        self::assertSame($entries, $this->rowCount('journal_entries'), 'Vyřazení nese převzatý deník.');
    }

    private function draft(string $number, float $price, string $inUse, int $taxYears, float $taxAmount, int $accMonths, float $accAmount, ?string $description = null): int
    {
        $created = $this->assets->create($this->supplierId, [
            'inventory_number' => $number, 'name' => 'Karta ' . $number, 'description' => $description, 'input_price' => $price,
            'acquisition_date' => $inUse, 'put_into_use_date' => $inUse, 'status' => 'draft',
            'tax_method' => 'straight', 'tax_group' => 2,
            'opening_tax_years' => $taxYears, 'opening_tax_amount' => $taxAmount,
            'opening_acc_months' => $accMonths, 'opening_acc_amount' => $accAmount,
            'acc_method' => 'straight_line', 'acc_useful_life_months' => 60,
        ], ['user_id' => $this->userId]);
        return (int) $created['asset']['id'];
    }

    /** @return array<string,mixed> */
    private function draftCheck(): array
    {
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        return array_column($state['prefinalize_check']['checks'], null, 'key')['draft_assets_551'];
    }

    /** @return list<array<string,mixed>> */
    private function listTakenOverDrafts(): array
    {
        return Bootstrap::buildContainer()->get(AssetRepository::class)->list($this->supplierId, ['taken_over_draft' => true])['items'];
    }

    private function rowCount(string $table, string $where = '1=1'): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ? AND {$where}");
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string,int> $amounts inventární číslo => měsíční odpis
     * @return list<int>
     */
    private function monthly(int $from, int $to, array $amounts): array
    {
        $ids = [];
        for ($month = $from; $month <= $to; $month++) {
            $date = date('Y-m-t', (int) strtotime(sprintf('%d-%02d-01', self::YEAR, $month)));
            foreach ($amounts as $number => $amount) {
                $ids[] = $this->post($date, [['551', 'debit', $amount], ['082', 'credit', $amount]], (string) $number);
            }
        }
        return $ids;
    }

    /** @param list<int> $ids */
    private function takeOver(array $ids): void
    {
        $stmt = $this->db->pdo()->prepare("INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, 'journal_entry', ?, ?)");
        foreach ($ids as $id) {
            $stmt->execute([$this->supplierId, 'test|' . $id, $id]);
        }
    }

    /** @param list<array{0:string,1:string,2:float|int}> $lines */
    private function post(string $date, array $lines, ?string $documentNo = null): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, posted_at, source_type) VALUES (?, ?, ?, ?, NOW(), 'manual')"
        )->execute([$this->supplierId, $this->periodId, $date, $documentNo]);
        $entryId = (int) $pdo->lastInsertId();
        $ids = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $ins = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount) VALUES (?, ?, ?, ?, ?)');
        foreach ($lines as [$code, $side, $amount]) {
            $ids->execute([$this->supplierId, $code]);
            $ins->execute([$entryId, $this->supplierId, (int) $ids->fetchColumn(), $side, $amount]);
        }
        return $entryId;
    }
}
