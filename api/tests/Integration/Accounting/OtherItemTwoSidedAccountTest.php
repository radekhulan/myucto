<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\OtherItemBankMatchService;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemPostingProfileService;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\Migration\Abra\AbraOtherItemWriter;
use MyInvoice\Service\Migration\Pohoda\OtherItemImporter;
use MyInvoice\Service\Migration\Shared\MigratedOtherItemPolicy;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Ostatní položka na oboustranném účtu osnovy 504 (normal_side NULL): nárok na dotaci
 * MD 346 / D 691 jako pohledávka, vratka na účtu aktiv bez normální strany jako závazek.
 * Jednostranné účty dál přijímají jen svou stranu. Syntetická firma, období 2099.
 */
#[Group('integration')]
final class OtherItemTwoSidedAccountTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private OtherItemService $items;
    private OtherItemPostingProfileService $profiles;
    private OtherItemBankMatchService $bankMatch;
    private SaldoService $saldo;
    private PostingService $posting;
    private OtherItemImporter $pohoda;
    private int $supplierId;
    private int $periodId;
    private int $statementId;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->items = $container->get(OtherItemService::class);
        $this->profiles = $container->get(OtherItemPostingProfileService::class);
        $this->bankMatch = $container->get(OtherItemBankMatchService::class);
        $this->saldo = $container->get(SaldoService::class);
        $this->posting = $container->get(PostingService::class);
        $this->pohoda = $container->get(OtherItemImporter::class);
        $this->pdo = $this->db->pdo();
        $this->pdo->beginTransaction();
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->supplierId]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework)
                             VALUES (?, '2000-01-01', 'cz_504')")->execute([$this->supplierId]);
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId, '2099-01-01');
        $this->periodId = $container->get(AccountingPeriodRepository::class)
            ->create($this->supplierId, 2099, '2099-01-01', '2099-12-31');
        $this->pdo->prepare(
            'INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, statement_date, currency)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, 'synteticky-vypis', hash('sha256', uniqid('', true)),
            '1000000005', '0100', '2099-02-10', 'CZK']);
        $this->statementId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testChartMarksSubsidyAccountsAsTwoSidedLiabilities(): void
    {
        foreach (['346', '348'] as $code) {
            self::assertSame(['liability', null], $this->definition($code), 'Předpoklad testu: ' . $code . ' je oboustranný.');
        }
        self::assertSame(['asset', null], $this->definition('395'));
        self::assertSame(['asset', 'debit'], $this->definition('378'));
        self::assertSame(['liability', 'credit'], $this->definition('379'));
    }

    public function testSubsidyClaimOn346IsPostedPaidFromBankAndMatchesSaldo(): void
    {
        $id = $this->posted(['side' => 'receivable', 'kind' => 'claim', 'title' => 'Syntetický nárok na dotaci',
            'account_code' => '346', 'counter_account_code' => '691']);
        self::assertSame(['346:debit:1200.00', '691:credit:1200.00'], $this->entryLines($id));

        $before = $this->saldoAccount('346', '2099-01-31');
        self::assertTrue($before['matches'], 'Saldokonto 346 musí sedět s hlavní knihou i s pohledávkou na oboustranném účtu.');
        self::assertSame(-120000, $this->cents($before['open_items_total']), 'Oboustranný 346 se orientuje na pasiva.');
        self::assertSame(-120000, $this->cents($before['gl_balance']));

        $txId = $this->transaction(1200.0);
        $this->bankMatch->match($this->supplierId, $txId, $id, null, [], true);
        self::assertSame(['221:debit:1200.00', '346:credit:1200.00'], $this->bankLines($txId));
        $paid = $this->items->get($this->supplierId, $id);
        self::assertSame(0, $this->cents($paid['remaining_amount']));

        $after = $this->saldoAccount('346', '2099-02-28');
        self::assertTrue($after['matches']);
        self::assertSame(0, $this->cents($after['gl_balance']));
        self::assertSame(0, $this->cents($after['open_items_total']));
    }

    public function testRegionalSubsidyRefundOn348IsPayable(): void
    {
        $id = $this->posted(['side' => 'payable', 'kind' => 'claim', 'title' => 'Syntetická vratka dotace',
            'account_code' => '348', 'counter_account_code' => '691']);
        self::assertSame(['348:credit:1200.00', '691:debit:1200.00'], $this->entryLines($id));
    }

    public function testTwoSidedAssetAccountCarriesPayable(): void
    {
        $id = $this->posted(['side' => 'payable', 'kind' => 'claim', 'title' => 'Syntetické vnitřní zúčtování',
            'account_code' => '395', 'counter_account_code' => '518']);
        self::assertSame(['395:credit:1200.00', '518:debit:1200.00'], $this->entryLines($id));
    }

    public function testOneSidedAccountsStillRejectTheOppositeSide(): void
    {
        // 343 vlastní daňový modul a 261 není saldokontní: oba bez normální strany, přesto jen podle typu.
        foreach ([['receivable', '379', '691'], ['payable', '378', '518'], ['receivable', '343', '691'],
            ['payable', '261', '518']] as [$side, $account, $counter]) {
            $draft = $this->items->create($this->supplierId, $this->input(['side' => $side, 'kind' => 'claim',
                'account_code' => $account, 'counter_account_code' => $counter]), null);
            try {
                $this->items->post($this->supplierId, (int) $draft['id'], null);
                self::fail($account . ' nesmí nést opačnou stranu (' . $side . ').');
            } catch (OtherItemException $e) {
                self::assertSame('invalid_account_side', $e->errorCode);
            }
        }
    }

    public function testDefinitionValidOnTheEntryDateDecides(): void
    {
        $this->oneSided346From('2099-07-01');

        $january = $this->posted(['side' => 'receivable', 'kind' => 'claim', 'account_code' => '346', 'counter_account_code' => '691']);
        self::assertSame(['346:debit:1200.00', '691:credit:1200.00'], $this->entryLines($january));

        $draft = $this->items->create($this->supplierId, $this->input(['side' => 'receivable', 'kind' => 'claim',
            'issued_on' => '2099-07-10', 'accounting_on' => '2099-07-10', 'due_on' => '2099-08-10',
            'account_code' => '346', 'counter_account_code' => '691']), null);
        try {
            $this->items->post($this->supplierId, (int) $draft['id'], null);
            self::fail('K 10. 7. je 346 jednostranný pasivní účet, pohledávku nenese.');
        } catch (OtherItemException $e) {
            self::assertSame('invalid_account_side', $e->errorCode);
        }

        $moved = $this->posted(['side' => 'receivable', 'kind' => 'claim', 'account_code' => '378', 'counter_account_code' => '691']);
        try {
            $this->items->repost($this->supplierId, $moved, ['account_code' => '346', 'counter_account_code' => '691',
                'reason' => 'Přeúčtování po změně definice', 'entry_date' => '2099-07-15'], null);
            self::fail('Přeúčtování k 15. 7. posuzuje definici 346 platnou k tomu dni.');
        } catch (OtherItemException $e) {
            self::assertSame('invalid_account_side', $e->errorCode);
        }
    }

    public function testPohodaTakeoverReadsDefinitionValidOnTheEntryDate(): void
    {
        $this->oneSided346From('2099-07-01');
        $importer = $this->pohoda;
        $posting = new \ReflectionMethod($importer, 'posting');
        $january = $this->manualEntry('2099-01-10');
        $july = $this->manualEntry('2099-07-10');

        self::assertSame('346', $posting->invoke($importer, $this->supplierId, $january, 'receivable', 500.0)['account'] ?? null);
        self::assertNull($posting->invoke($importer, $this->supplierId, $july, 'receivable', 500.0),
            'K 10. 7. je 346 jednostranný pasivní, převod ho jako pohledávku nepřevezme.');
    }

    public function testAbraTakeoverReadsDefinitionValidOnTheEntryDate(): void
    {
        $this->oneSided346From('2099-07-01');
        $writer = new AbraOtherItemWriter($this->db);
        $lines = new \ReflectionMethod($writer, 'lines');
        $january = $lines->invoke($writer, $this->supplierId, [$this->manualEntry('2099-01-10')]);
        $july = $lines->invoke($writer, $this->supplierId, [$this->manualEntry('2099-07-10')]);

        self::assertSame('346', MigratedOtherItemPolicy::postingLines($january, 'receivable', 500.0)['account'] ?? null);
        self::assertNull(MigratedOtherItemPolicy::postingLines($july, 'receivable', 500.0));
    }

    public function testRepostingMovesClaimToTwoSidedAccount(): void
    {
        $id = $this->posted(['side' => 'receivable', 'kind' => 'claim', 'account_code' => '378', 'counter_account_code' => '691']);
        $this->items->repost($this->supplierId, $id, ['account_code' => '346', 'counter_account_code' => '691',
            'reason' => 'Nárok na dotaci patří na 346', 'entry_date' => '2099-01-15'], null);
        self::assertSame(['346:debit:1200.00', '691:credit:1200.00'], $this->entryLines($id));
    }

    public function testKindProfileAcceptsTwoSidedItemAccountAndRejectsOneSidedOpposite(): void
    {
        $this->profiles->saveForKind($this->supplierId, null, 'receivable', 'claim', [
            'origin' => ['debit_account_code' => '346', 'credit_account_code' => '691'],
        ], null);
        $draft = $this->items->create($this->supplierId, $this->input(['side' => 'receivable', 'kind' => 'claim',
            'counter_account_code' => null]), null);
        $this->items->post($this->supplierId, (int) $draft['id'], null);
        self::assertSame(['346:debit:1200.00', '691:credit:1200.00'], $this->entryLines((int) $draft['id']));

        try {
            $this->profiles->saveForKind($this->supplierId, null, 'payable', 'claim', [
                'origin' => ['debit_account_code' => '518', 'credit_account_code' => '378'],
            ], null);
            self::fail('Profil závazku nesmí přijmout jednostranný účet aktiv.');
        } catch (OtherItemException $e) {
            self::assertSame('invalid_account_side', $e->errorCode);
        }
    }

    /** Historie definice: 346 od zadaného dne jednostranný pasivní (základní řádek osnovy zůstává NULL). */
    private function oneSided346From(string $date): void
    {
        $definitions = new AccountDefinitionRepository($this->db);
        $id = (int) (new ChartOfAccountsRepository($this->db))->findByCode($this->supplierId, '346')['id'];
        $definitions->change($this->supplierId, $id, $date, ['normal_side' => 'credit'],
            $definitions->stateHash($this->supplierId, $id), null, 'syntetický test');
    }

    /** Ruční zápis MD 346 / D 691 na 500 Kč, jak ho zanechá převzatý deník. */
    private function manualEntry(string $date): int
    {
        return $this->posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '346', 'side' => 'debit', 'amount' => 500.0],
            ['account_code' => '691', 'side' => 'credit', 'amount' => 500.0],
        ], ['entry_date' => $date, 'posted' => true, 'description' => 'Syntetický převzatý zápis']);
    }

    /** @return array{string,?string} */
    private function definition(string $code): array
    {
        $stmt = $this->pdo->prepare('SELECT account_type, normal_side FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $stmt->execute([$this->supplierId, $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, 'Účet ' . $code . ' chybí v osnově 504.');
        return [(string) $row['account_type'], $row['normal_side'] === null ? null : (string) $row['normal_side']];
    }

    /** @param array<string,mixed> $changes */
    private function input(array $changes = []): array
    {
        return array_replace([
            'side' => 'payable', 'kind' => 'rent', 'title' => 'Syntetická položka', 'partner_name' => 'Syntetický poskytovatel',
            'issued_on' => '2099-01-10', 'accounting_on' => '2099-01-10',
            'due_on' => '2099-02-20', 'currency' => 'CZK', 'amount' => 1200,
            'counter_account_code' => '518',
        ], $changes);
    }

    /** @param array<string,mixed> $changes */
    private function posted(array $changes): int
    {
        $draft = $this->items->create($this->supplierId, $this->input($changes), null);
        $this->items->post($this->supplierId, (int) $draft['id'], null);
        return (int) $draft['id'];
    }

    private function transaction(float $amount): int
    {
        $this->pdo->prepare(
            'INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, match_status, counterparty_name, description)
             VALUES (?, ?, ?, ?, "unmatched", "Syntetický poskytovatel", "Syntetická dotace")'
        )->execute([$this->statementId, '2099-02-10', $amount, 'CZK']);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<string> */
    private function entryLines(int $itemId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT CONCAT(a.account_code, ":", l.side, ":", CAST(l.amount AS CHAR))
               FROM other_items oi
               JOIN journal_entry_lines l ON l.entry_id = oi.journal_entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE oi.id = ? AND oi.supplier_id = ?'
        );
        $stmt->execute([$itemId, $this->supplierId]);
        $lines = $stmt->fetchAll(PDO::FETCH_COLUMN);
        sort($lines);
        return $lines;
    }

    /** @return list<string> */
    private function bankLines(int $txId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT CONCAT(a.account_code, ':', l.side, ':', CAST(l.amount AS CHAR))
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.supplier_id = ? AND e.source_type = 'bank' AND e.source_id = ? AND e.reversed_by IS NULL"
        );
        $stmt->execute([$this->supplierId, $txId]);
        $lines = $stmt->fetchAll(PDO::FETCH_COLUMN);
        sort($lines);
        return $lines;
    }

    private function saldoAccount(string $code, string $date): array
    {
        foreach ($this->saldo->build($this->supplierId, $this->periodId, $date, $code)['accounts'] as $block) {
            if ($block['account']['code'] === $code) return $block;
        }
        self::fail('Účet ' . $code . ' nebyl v saldokontu.');
    }

    private function cents(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
