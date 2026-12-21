<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Finalizované DPPO nese otisk účetnictví období. Průvodce uzávěrkou ho jako známou daň
 * použije, jen dokud účetnictví otisku odpovídá; zaúčtování samotné daně z příjmů (591/341)
 * otisk nemění. Přiznání finalizované před zavedením otisku se bere jako dosud.
 */
#[Group('integration')]
final class DppoBooksFingerprintTest extends TestCase
{
    private const YEAR = 2048;

    private Connection $db;
    private TaxReturnService $returns;
    private TaxReturnRepository $repo;
    private ClosingService $closing;
    private int $supplierId = 0;
    private int $periodId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->returns = $container->get(TaxReturnService::class);
        $this->repo = $container->get(TaxReturnRepository::class);
        $this->closing = $container->get(ClosingService::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $this->userId);

        $pdo->beginTransaction();
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $constants['year'] = self::YEAR;
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode)
            SELECT 'Otisk DPPO test s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'otisk-dppo@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345678', 'CZ12345678', 'double_entry'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->periodId = $container->get(AccountingPeriodRepository::class)
            ->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->post(self::YEAR . '-03-15', [['311', 'debit', 1000000], ['602', 'credit', 1000000]]);
        $this->post(self::YEAR . '-04-10', [['518', 'debit', 300000], ['321', 'credit', 300000]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testChangedBooksMakeFinalizedReturnStaleButIncomeTaxEntryDoesNot(): void
    {
        $tax = $this->finalize();
        self::assertSame(147000.0, $tax);
        self::assertTrue($this->current());
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
        $preview = $this->closing->incomeTaxPreview($this->supplierId, $this->periodId);
        self::assertSame('finalized_return', $preview['suggested_source']);

        // Zaúčtování daně z finalizovaného přiznání otisk nemění.
        $this->post(self::YEAR . '-12-31', [['591', 'debit', 147000], ['341', 'credit', 147000]], 'income_tax');
        self::assertTrue($this->current());
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));

        // Výnos zaúčtovaný po finalizaci: přiznání už účetnictví neodpovídá.
        $this->post(self::YEAR . '-11-20', [['311', 'debit', 50000], ['602', 'credit', 50000]]);
        self::assertFalse($this->current());
        self::assertNull($this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
        $preview = $this->closing->incomeTaxPreview($this->supplierId, $this->periodId);
        self::assertFalse($preview['has_finalized_return']);
        self::assertNotSame('finalized_return', $preview['suggested_source']);
        // Dodatečné přiznání (§ 141 DŘ) potřebuje naposledy stanovenou daň i po změně účetnictví.
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po', false));
    }

    public function testReclassificationBetweenRevenueAccountsMakesReturnStale(): void
    {
        $this->finalize();
        $this->post(self::YEAR . '-06-30', [['602', 'debit', 1000], ['604', 'credit', 1000]]);
        self::assertFalse($this->current());
    }

    /** Přiznání bez otisku se stejným VH jako účetnictví je aktuální a průvodce ho použije. */
    public function testLegacyReturnWithSameProfitIsCurrent(): void
    {
        $tax = $this->finalizeLegacy();
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        self::assertTrue($state['books_current']);
        self::assertSame('vh_match', $state['books_current_reason']);
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
    }

    /**
     * Přiznání bez otisku, VH se od finalizace změnil o pár korun, zaokrouhlený základ daně
     * i daň ale zůstávají: přiznání není aktuální, průvodce však jeho daň dál navrhne
     * a rozdíl jen ukáže.
     */
    public function testLegacyReturnWithSmallProfitDifferenceKeepsTax(): void
    {
        $tax = $this->finalizeLegacy();
        $this->post(self::YEAR . '-11-20', [['311', 'debit', 7.95], ['602', 'credit', 7.95]]);
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        self::assertFalse($state['books_current']);
        self::assertSame('vh_differs_tax_same', $state['books_current_reason']);
        self::assertSame(7.95, $state['books_vh']['difference']);
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
        $preview = $this->closing->incomeTaxPreview($this->supplierId, $this->periodId);
        self::assertSame('finalized_return', $preview['suggested_source']);
        self::assertSame('vh_differs_tax_same', $preview['return_books']['reason']);
    }

    /** Přiznání bez otisku, změna VH mění základ daně: zastaralé, průvodce daň dopočte. */
    public function testLegacyReturnWithChangedTaxBaseIsStale(): void
    {
        $tax = $this->finalizeLegacy();
        $this->post(self::YEAR . '-11-20', [['311', 'debit', 50000], ['602', 'credit', 50000]]);
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        self::assertFalse($state['books_current']);
        self::assertSame('vh_differs_tax_changed', $state['books_current_reason']);
        self::assertNull($this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
        self::assertNotSame('finalized_return', $this->closing->incomeTaxPreview($this->supplierId, $this->periodId)['suggested_source']);
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po', false));
    }

    /** Přiznání bez otisku i bez uloženého VH nejde posoudit a bere se jako dosud. */
    public function testLegacyReturnWithoutStoredProfitIsNotAssessed(): void
    {
        $tax = $this->finalizeLegacy();
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET computed = JSON_REMOVE(computed, '$.podklady.vh') WHERE supplier_id = ?")
            ->execute([$this->supplierId]);
        $this->post(self::YEAR . '-11-20', [['311', 'debit', 50000], ['602', 'credit', 50000]]);
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        self::assertNull($state['books_current']);
        self::assertSame('not_assessable', $state['books_current_reason']);
        self::assertSame($tax, $this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
    }

    /** Nové přiznání s otiskem: drobný rozdíl VH ho zneplatní jako dosud (rozhoduje otisk). */
    public function testFingerprintDecidesEvenWhenTaxIsSame(): void
    {
        $this->finalize();
        $this->post(self::YEAR . '-11-20', [['311', 'debit', 7.95], ['602', 'credit', 7.95]]);
        $state = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        self::assertFalse($state['books_current']);
        self::assertSame('fingerprint_mismatch', $state['books_current_reason']);
        self::assertNull($this->repo->findLastKnownTax($this->supplierId, self::YEAR, 'po'));
    }

    /**
     * Návrh splatné daně v uzávěrce počítá s volbami rozpracovaného přiznání: ztráta, VaV, dary
     * a slevy. 700 000 − 100 000 − 50 000 − 20 000 = 530 000 × 21 % − 18 000 = 93 300 Kč.
     */
    public function testClosingSuggestionUsesSavedChoicesOfTheWorkingVariant(): void
    {
        $this->loss();
        $draft = $this->saveChoices(['donations' => 20000]);
        self::assertSame(93300, (int) $draft['computed']['tax']);
        $preview = $this->preview();
        self::assertSame([93300.0, 'computed_from_ledger'], [$preview['suggested_amount'], $preview['suggested_source']]);
        self::assertSame(['variant' => 'radne', 'variant_seq' => 1, 'status' => 'draft', 'problem' => null], $preview['suggested_inputs']);

        // Daň 591 je pod ř. 10: její zaúčtování návrh nemění.
        $this->post(self::YEAR . '-12-31', [['591', 'debit', 93300], ['341', 'credit', 93300]], 'income_tax');
        self::assertSame(93300.0, $this->preview()['suggested_amount']);

        // Pouhé otevření opravného přiznání založí prázdný koncept, volby řádného tím nezmizí.
        $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId, 'opravne');
        self::assertSame([93300.0, 'radne'], [$this->preview()['suggested_amount'], $this->preview()['suggested_inputs']['variant']]);

        // Uložené opravné přiznání řádné nahrazuje: bez daru 550 000 × 21 % − 18 000.
        $corrective = $this->saveChoices(['donations' => 0], 'opravne');
        self::assertSame([(float) $corrective['computed']['tax'], 'opravne'], [$this->preview()['suggested_amount'], $this->preview()['suggested_inputs']['variant']]);
        self::assertSame(97500.0, $this->preview()['suggested_amount']);
    }

    /** Knihy změněné po finalizaci: dopočet drží volby finalizovaného přiznání, jen s novým VH. */
    public function testStaleFinalizedReturnKeepsItsChoicesInClosingSuggestion(): void
    {
        $this->loss();
        $this->saveChoices(['donations' => 20000]);
        self::assertSame(93300.0, $this->finalize());
        $this->post(self::YEAR . '-11-20', [['311', 'debit', 50000], ['602', 'credit', 50000]]);
        $preview = $this->preview();
        self::assertFalse($preview['has_finalized_return']);
        self::assertSame(103800.0, $preview['suggested_amount'], '580 000 × 21 % − 18 000');
        self::assertSame(['radne', 'final'], [$preview['suggested_inputs']['variant'], $preview['suggested_inputs']['status']]);
    }

    /** Ztráta mimo evidenci: návrh ji počítá jako náhled přiznání, finalizace by ji ale odmítla. */
    public function testClosingSuggestionReportsLossMissingInTheLedger(): void
    {
        $this->saveChoices(['donations' => 20000]);
        $preview = $this->preview();
        self::assertSame(93300.0, $preview['suggested_amount']);
        self::assertSame('loss_allocation_insufficient', $preview['suggested_inputs']['problem']['code'] ?? null);
    }

    /**
     * Náhled přiznání (GET) i návrh v uzávěrce běží mimo transakci: kontrola ztráty proti evidenci
     * nesmí vyžadovat zamykací čtení, to patří jen finalizaci.
     */
    public function testLossPreviewWorksOutsideTransaction(): void
    {
        $this->db->pdo()->rollBack();
        $losses = new \MyInvoice\Service\Tax\Return\TaxLossService($this->db, new \MyInvoice\Repository\TaxConstantsRepository($this->db));
        $problem = $losses->previewAllocationProblem($this->supplierId, 'po', 2025, 1000.0, null, null);
        self::assertSame('loss_allocation_insufficient', $problem['code'] ?? null);
        try {
            $losses->allocationPlan($this->supplierId, 'po', 2025, 1000.0, null, null);
            self::fail('Alokace pro finalizaci prošla bez transakce.');
        } catch (\LogicException) {
            self::assertFalse($this->db->pdo()->inTransaction());
        }
    }

    /** Podíl komplementářů z uloženého přiznání platí i pro návrh daně komanditní společnosti. */
    public function testClosingSuggestionUsesGeneralPartnerShare(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET legal_form = '113' WHERE id = ?")->execute([$this->supplierId]);
        $draft = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        $this->returns->saveInputs($this->supplierId, self::YEAR, 'po', ['general_partner_share_pct' => 25],
            $draft['return']['row_version'], $this->userId, partial: true);
        self::assertSame(110250.0, $this->preview()['suggested_amount'], '525 000 × 21 %');
    }

    /** @return array<string,mixed> */
    private function preview(): array
    {
        return $this->closing->incomeTaxPreview($this->supplierId, $this->periodId);
    }

    private function loss(): void
    {
        $losses = new \MyInvoice\Service\Tax\Return\TaxLossService($this->db, new \MyInvoice\Repository\TaxConstantsRepository($this->db));
        $losses->registerOpeningLoss($this->supplierId, 'po', self::YEAR - 1, 100000);
    }

    /** @param array<string,mixed> $inputs @return array<string,mixed> */
    private function saveChoices(array $inputs, string $variant = 'radne'): array
    {
        $draft = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId, $variant);
        return $this->returns->saveInputs($this->supplierId, self::YEAR, 'po', $inputs + [
            'loss_carryforward' => 100000, 'rnd_deduction' => 50000, 'disabled_employees_avg' => 1,
        ], $draft['return']['row_version'], $this->userId, $variant, 1, true);
    }

    private function finalizeLegacy(): float
    {
        $tax = $this->finalize();
        $this->db->pdo()->prepare('UPDATE income_tax_returns SET books_fingerprint = NULL WHERE supplier_id = ?')->execute([$this->supplierId]);
        return $tax;
    }

    public function testReopenClearsFingerprint(): void
    {
        $this->finalize();
        $row = $this->repo->find($this->supplierId, self::YEAR, 'po');
        self::assertNotNull($row['books_fingerprint']);
        $this->returns->reopen($this->supplierId, self::YEAR, 'po', (int) $row['row_version'], $this->userId);
        self::assertNull($this->repo->find($this->supplierId, self::YEAR, 'po')['books_fingerprint']);
        self::assertNull($this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId)['books_current']);
    }

    private function finalize(): float
    {
        $draft = $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId);
        self::assertNull($draft['books_current'], 'Koncept se proti účetnictví neposuzuje.');
        $final = $this->returns->finalize($this->supplierId, self::YEAR, 'po', (int) $draft['return']['row_version'], $this->userId);
        self::assertSame('final', $final['return']['status']);
        return (float) $final['computed']['summary']['total_tax'];
    }

    private function current(): ?bool
    {
        return $this->returns->getReturn($this->supplierId, self::YEAR, 'po', $this->userId)['books_current'];
    }

    /** @param list<array{0:string,1:string,2:float|int}> $lines */
    private function post(string $date, array $lines, string $sourceType = 'manual'): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type) VALUES (?, ?, ?, NOW(), ?)')
            ->execute([$this->supplierId, $this->periodId, $date, $sourceType]);
        $entryId = (int) $pdo->lastInsertId();
        $ids = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $ins = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount) VALUES (?, ?, ?, ?, ?)');
        foreach ($lines as [$code, $side, $amount]) {
            $ids->execute([$this->supplierId, $code]);
            $ins->execute([$entryId, $this->supplierId, (int) $ids->fetchColumn(), $side, $amount]);
        }
    }
}
