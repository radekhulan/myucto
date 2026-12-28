<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Celá cesta přiznání tak, jak jí prochází formulář: vyplnění všech polí, uložení, načtení, finalizace, XML, podání,
 * opravné a dodatečné. Očekávaná daň je spočítaná ručně z podkladů, ne z výstupu aplikace.
 */
#[Group('integration')]
final class IncomeTaxReturnProcessHttpTest extends TestCase
{
    /** Údaje, které patří jedinému podání. */
    private const OWN = ['amend_reason', 'd_zjist', 'last_known_tax', 'last_known_loss', 'inherited_from'];

    private Connection $db;
    private \Slim\App $app;
    private TaxSubmissionRepository $submissions;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->submissions = $container->get(TaxSubmissionRepository::class);
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM tax_constants WHERE year BETWEEN 2023 AND 2027');
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode, financial_office_code, cz_nace_code, opr_jmeno, opr_prijmeni, opr_postaveni)
            SELECT 'Syntetická firma s.r.o.', 'Zkušební 123/4', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'proces-priznani@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345679', 'CZ12345679', 'double_entry', '451', '62020', 'Jan', 'Novák', 'jednatel'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @return array<string,array{0:int,1:string,2:string,3:string,4:string,5:bool}> označení, začátek, konec, typ přiznání, struktura, uplatnit ztrátu */
    public static function periods(): array
    {
        return [
            'kalendářní rok 2025' => [2025, '2025-01-01', '2025-12-31', 'A', 'dppdp9', true],
            'hospodářský rok 7/2025 až 6/2026' => [2025, '2025-07-01', '2026-06-30', 'A', 'dppdp9', true],
            'zkrácené první období' => [2025, '2025-04-10', '2025-12-31', 'M', 'dppdp9', false],
            'prodloužené první období' => [2025, '2024-11-10', '2025-12-31', 'M', 'dppdp9', false],
            'období před změnou zdaňovacího období' => [2025, '2025-01-01', '2025-06-30', 'L', 'dppdp9', false],
            'kalendářní rok 2026' => [2026, '2026-01-01', '2026-12-31', 'A', 'dppd10', true],
        ];
    }

    #[DataProvider('periods')]
    public function testCorporateReturnFromFormToAdditionalReturn(int $year, string $from, string $to, string $returnType, string $form, bool $loss): void
    {
        // VH 1 000 000 − 300 000 = 700 000.
        $this->period($year, $from, $to);
        if ($loss) {
            self::assertSame(200, $this->request('PUT', "po/{$year}/losses/" . ($year - 1), ['amount' => 100000, 'reason' => 'Podané přiznání'])[0]);
        }
        $inputs = [
            'return_type' => $returnType,
            'manual_increase_items' => [['text' => 'Reprezentace', 'amount' => 25500.4, 'line' => 40]],
            'manual_decrease_items' => [['text' => 'Osvobozený příjem', 'amount' => 1300, 'line' => 110]],
            'donation_items' => [['text' => 'Dar obci', 'amount' => 20000]],
            'loss_carryforward' => $loss ? 100000 : 0,
            'disabled_employees_avg' => 1.0,
            'tax_paid_advances' => 30000,
            'filing_deadline' => ($year + 2) . '-01-02',
            'notes' => 'Poznámka účetní',
            'puz_to_registry' => false,
        ];
        // 700 000 + 25 500 − 1 300 = 724 200; po ztrátě a daru dolů na tisíce × 21 % − 18 000 (§ 35).
        $tax = static fn (int $base): int => intdiv($base - ($loss ? 100000 : 0) - 20000, 1000) * 210 - 18000;

        $saved = $this->save('po', $year, 'radne', 1, $inputs);
        $loaded = $this->state('po', $year);
        self::assertSame($saved['return'], $loaded['return'], 'Načtení vrací přesně to, co uložení.');
        foreach (['return_type', 'loss_carryforward', 'disabled_employees_avg', 'tax_paid_advances', 'filing_deadline', 'notes', 'puz_to_registry'] as $field) {
            self::assertEquals($inputs[$field], $loaded['return']['inputs'][$field], $field);
        }
        self::assertEquals([25500.4, 1300, 20000], [
            $loaded['return']['inputs']['manual_increase_items'][0]['amount'],
            $loaded['return']['inputs']['manual_decrease_items'][0]['amount'],
            $loaded['return']['inputs']['donation_items'][0]['amount'],
        ]);
        self::assertEquals($tax(724200), $loaded['computed']['tax']);

        $regular = $this->finalize('po', $year, 'radne', 1);
        self::assertEquals($tax(724200), $regular['computed']['tax'], 'Finalizace daň nemění.');
        [$code, $error] = $this->request('PUT', "po/{$year}/inputs", ['row_version' => $regular['return']['row_version'], 'inputs' => ['donations' => 1]]);
        self::assertSame([409, 'return_finalized'], [$code, $error['error']['code'] ?? null]);
        self::assertSame($form === 'dppd10' ? 'DPPD10' : 'DPPDP9', $this->xml('po', $year, 'radne', 1, $form)->documentElement->firstElementChild->nodeName);
        $this->file('po', $year, 'radne', 1);

        // Opravné: stejné údaje, tedy stejná daň, bez jediného zásahu uživatele.
        $this->assertInherited('po', $year, 'opravne', 1, $regular, 'radne', 1);
        $this->save('po', $year, 'opravne', 1, ['amend_reason' => 'Oprava názvu daru.']);
        $corrective = $this->finalize('po', $year, 'opravne', 1);
        self::assertArrayNotHasKey('inherited_from', $corrective['return']['inputs']);
        self::assertEquals($tax(724200), $corrective['computed']['tax']);
        $this->xml('po', $year, 'opravne', 1, $form);

        // Dodatečné: mění se jen úprava ř. 40, rozdíl je 10 000 × 21 %.
        $draft = $this->assertInherited('po', $year, 'dodatecne', 1, $corrective, 'opravne', 1);
        self::assertEquals(0, $draft['computed']['amendment']['tax_difference']);
        $this->save('po', $year, 'dodatecne', 1, [
            'd_zjist' => ($year + 2) . '-02-01', 'amend_reason' => 'Neuznaný výdaj.',
            'manual_increase_items' => [['text' => 'Reprezentace', 'amount' => 35500.4, 'line' => 40]],
        ]);
        $first = $this->finalize('po', $year, 'dodatecne', 1);
        self::assertEquals([$tax(734200), 2100], [$first['computed']['tax'], $first['computed']['amendment']['tax_difference']]);
        $this->xml('po', $year, 'dodatecne', 1, $form);

        $second = $this->assertInherited('po', $year, 'dodatecne', 2, $first, 'dodatecne', 1);
        self::assertEquals(35500.4, $second['return']['inputs']['manual_increase_items'][0]['amount']);
    }

    public function testPersonalReturnFromFormToAdditionalReturn(): void
    {
        $year = 2025;
        $this->person($year);
        $inputs = [
            's6_employment' => ['income' => 400000, 'withholding' => 12000],
            's8_capital' => ['base' => 5000],
            's9_rental' => ['income' => 200000, 'expenses' => 50000, 'expense_mode' => 'actual'],
            'tax_paid_advances' => 1000,
            'social_paid_advances' => 2000,
            'health_paid_advances' => 3000,
            'notes' => 'Poznámka',
        ];
        $saved = $this->save('fo', $year, 'radne', 1, $inputs);
        $loaded = $this->state('fo', $year);
        self::assertSame($saved['return'], $loaded['return']);
        foreach ($inputs as $field => $value) {
            self::assertEquals($value, $loaded['return']['inputs'][$field], $field);
        }
        // 400 000 + 5 000 + 150 000 = 555 000 × 15 % − 30 840 (sleva na poplatníka).
        self::assertEquals(52410, $loaded['computed']['tax']);

        $regular = $this->finalize('fo', $year, 'radne', 1);
        $this->xml('fo', $year, 'radne', 1, 'dpfdp7');
        $this->file('fo', $year, 'radne', 1);

        $this->assertInherited('fo', $year, 'opravne', 1, $regular, 'radne', 1);
        $draft = $this->assertInherited('fo', $year, 'dodatecne', 1, $regular, 'radne', 1);
        self::assertEquals(0, $draft['computed']['amendment']['tax_difference']);
        $this->save('fo', $year, 'dodatecne', 1, ['d_zjist' => '2026-09-01', 'amend_reason' => 'Vyšší nájem.', 's9_rental' => ['income' => 210000]]);
        $first = $this->finalize('fo', $year, 'dodatecne', 1);
        self::assertEquals([53910, 1500], [$first['computed']['tax'], $first['computed']['amendment']['tax_difference']]);
        $this->xml('fo', $year, 'dodatecne', 1, 'dpfdp7');
    }

    /** Ztrátová firma: znovuotevření nesmí ztrátu zdvojit a dodatečné přiznání ji v evidenci sníží. */
    #[DataProvider('lossPeriods')]
    public function testLossReturnFromReopeningToAdditionalReturn(string $from, string $to): void
    {
        $this->period(2025, $from, $to);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 1200000 WHERE supplier_id = ? AND amount = 300000')->execute([$this->supplierId]);
        $losses = function (): array {
            $q = $this->db->pdo()->prepare('SELECT origin_year, amount FROM tax_losses WHERE supplier_id = ?');
            $q->execute([$this->supplierId]);

            return array_map(static fn (array $row): array => [(int) $row[0], (float) $row[1]], $q->fetchAll(\PDO::FETCH_NUM));
        };

        // 1 000 000 − 1 200 000 = −200 000.
        $this->save('po', 2025, 'radne', 1, ['notes' => 'Ztráta']);
        $first = $this->finalize('po', 2025, 'radne', 1);
        self::assertEquals(0, $first['computed']['tax']);
        self::assertSame([[2025, 200000.0]], $losses());
        [$code, $reopened] = $this->request('POST', 'po/2025/reopen', ['row_version' => $first['return']['row_version']]);
        self::assertSame([200, 'draft'], [$code, $reopened['return']['status'] ?? null]);
        $regular = $this->finalize('po', 2025, 'radne', 1);
        self::assertSame([[2025, 200000.0]], $losses());
        $this->xml('po', 2025, 'radne', 1, 'dppdp9');
        $this->file('po', 2025, 'radne', 1);

        $draft = $this->assertInherited('po', 2025, 'dodatecne', 1, $regular, 'radne', 1);
        self::assertEquals(200000, $draft['return']['inputs']['last_known_loss'] ?? $draft['computed']['amendment']['last_known_loss'] ?? null);
        $this->save('po', 2025, 'dodatecne', 1, ['d_zjist' => '2027-02-01', 'amend_reason' => 'Neuznaný výdaj.',
            'manual_increase_items' => [['text' => 'Neuznaný výdaj', 'amount' => 50000, 'line' => 62]]]);
        self::assertEquals(0, $this->finalize('po', 2025, 'dodatecne', 1)['computed']['tax']);
        self::assertSame([[2025, 150000.0]], $losses());
        $xml = $this->xml('po', 2025, 'dodatecne', 1, 'dppdp9');
        self::assertSame('-150000', $xml->getElementsByTagName('VetaO')->item(0)?->getAttribute('kc_ii200_200'));
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function lossPeriods(): array
    {
        return ['kalendářní rok' => ['2025-01-01', '2025-12-31'], 'hospodářský rok' => ['2025-07-01', '2026-06-30']];
    }

    /** Období ztráty, které nejde přečíst, se neuloží jako kalendářní rok: na jeho konci závisí lhůta i zpětný odečet. */
    public function testOpeningLossWithUnreadablePeriodIsRefused(): void
    {
        $this->period(2025, '2025-07-01', '2026-06-30');
        $loss = ['amount' => 100000, 'reason' => 'Podané přiznání'];
        foreach ([
            ['starts_on' => '2024-07-01'], ['ends_on' => '2025-06-30'], ['starts_on' => '1. 7. 2024', 'ends_on' => '30. 6. 2025'],
            ['starts_on' => '2024-07-01', 'ends_on' => '2025-06-31'], ['starts_on' => ['2024-07-01'], 'ends_on' => '2025-06-30'],
            ['applied_before' => 1000, 'applied_until_year' => 'loni'],
        ] as $bad) {
            [$code, $error] = $this->request('PUT', 'po/2025/losses/2024', $bad + $loss);
            self::assertSame([422, 'loss_opening_invalid'], [$code, $error['error']['code'] ?? null], json_encode($bad) ?: '');
        }
        $q = $this->db->pdo()->prepare('SELECT origin_starts_on, origin_ends_on FROM tax_losses WHERE supplier_id = ?');
        $q->execute([$this->supplierId]);
        self::assertSame([], $q->fetchAll(\PDO::FETCH_NUM));

        self::assertSame(200, $this->request('PUT', 'po/2025/losses/2024', ['starts_on' => '2024-07-01', 'ends_on' => '2025-06-30'] + $loss)[0]);
        $q->execute([$this->supplierId]);
        self::assertSame([['2024-07-01', '2025-06-30']], $q->fetchAll(\PDO::FETCH_NUM));
        self::assertSame(200, $this->request('PUT', 'po/2025/losses/2023', ['starts_on' => '', 'ends_on' => null] + $loss)[0]);
    }

    /** Otevřené a neuložené opravné přiznání sleduje řádné, uložené už ne. */
    public function testOpenedCorrectiveFollowsTheRegularUntilSaved(): void
    {
        $this->period(2025, '2025-01-01', '2025-12-31');
        self::assertArrayNotHasKey('inherited_from', $this->state('po', 2025, 'opravne')['return']['inputs'], 'Řádné přiznání ještě není.');
        $this->save('po', 2025, 'radne', 1, ['donation_items' => [['text' => 'Dar', 'amount' => 20000]]]);
        self::assertEquals(142800, $this->state('po', 2025, 'opravne')['computed']['tax'], '680 000 × 21 %');
        $this->save('po', 2025, 'radne', 1, ['donation_items' => [['text' => 'Dar', 'amount' => 30000]]]);
        self::assertEquals(140700, $this->state('po', 2025, 'opravne')['computed']['tax'], '670 000 × 21 %');

        $this->save('po', 2025, 'opravne', 1, ['notes' => 'Uloženo']);
        $this->save('po', 2025, 'radne', 1, ['donation_items' => []]);
        self::assertEquals(140700, $this->state('po', 2025, 'opravne')['computed']['tax']);
        self::assertSame('opravne', (new TaxReturnRepository($this->db))->findWorking($this->supplierId, 2025, 'po')['variant']);
    }

    /** Omylem založený koncept jde smazat, použité přiznání ne. */
    public function testDraftOfCorrectiveAndAdditionalReturnCanBeDeleted(): void
    {
        $this->period(2025, '2025-01-01', '2025-12-31');
        $regular = $this->save('po', 2025, 'radne', 1, ['donation_items' => [['text' => 'Dar', 'amount' => 20000]]]);
        self::assertSame([409, 'return_delete_regular'], $this->delete(2025, 'radne', 1, $regular['return']['row_version']));

        $corrective = $this->state('po', 2025, 'opravne')['return']['row_version'];
        self::assertSame([409, 'version_conflict'], $this->delete(2025, 'opravne', 1, $corrective + 1));
        self::assertSame([200, null], $this->delete(2025, 'opravne', 1, $corrective));
        self::assertSame([404, 'return_not_found'], $this->delete(2025, 'opravne', 1, $corrective));
        self::assertSame($regular['return']['inputs'], $this->state('po', 2025)['return']['inputs'], 'Řádné přiznání zůstává.');

        $this->finalize('po', 2025, 'radne', 1);
        $this->xml('po', 2025, 'radne', 1, 'dppdp9');
        $this->file('po', 2025, 'radne', 1);
        $first = $this->state('po', 2025, 'dodatecne', 1)['return']['row_version'];
        $second = $this->state('po', 2025, 'dodatecne', 2)['return']['row_version'];
        self::assertSame([409, 'return_delete_order'], $this->delete(2025, 'dodatecne', 1, $first));
        self::assertSame([200, null], $this->delete(2025, 'dodatecne', 2, $second));

        $this->save('po', 2025, 'dodatecne', 1, ['d_zjist' => '2027-02-01', 'amend_reason' => 'Neuznaný výdaj.',
            'manual_increase_items' => [['text' => 'Reprezentace', 'amount' => 10000, 'line' => 40]]]);
        $final = $this->finalize('po', 2025, 'dodatecne', 1);
        [$code, $reopened] = $this->request('POST', 'po/2025/reopen', ['row_version' => $final['return']['row_version']], 'dodatecne', 1);
        self::assertSame(200, $code, json_encode($reopened, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame([409, 'return_delete_used'], $this->delete(2025, 'dodatecne', 1, $this->state('po', 2025, 'dodatecne', 1)['return']['row_version']));
    }

    /** Neznámé vstupy uložení neodmítne, vrátí je v `ignored_inputs` a zapíše do logu bez hodnot. */
    public function testUnknownInputsAreReportedAndLogged(): void
    {
        $this->period(2025, '2025-01-01', '2025-12-31');
        $saved = $this->save('po', 2025, 'radne', 1, ['donations' => 5000, 'donation' => 7000, 'rezerva' => 'tajná poznámka', 's9_rental' => ['income' => 1]]);
        self::assertSame(['donation', 'rezerva', 's9_rental'], $saved['ignored_inputs']);
        self::assertEquals(5000, $saved['return']['inputs']['donations']);
        self::assertArrayNotHasKey('donation', $saved['return']['inputs']);
        $log = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'tax_return.inputs_ignored'");
        $log->execute([$this->supplierId]);
        $rows = $log->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $rows);
        self::assertSame(['donation', 'rezerva', 's9_rental'], json_decode((string) $rows[0], true)['keys']);
        self::assertStringNotContainsString('tajná', json_encode(json_decode((string) $rows[0]), JSON_UNESCAPED_UNICODE) ?: '');

        // Klient, který vrátí celou odpověď zpátky, nic neznámého neposílá.
        self::assertSame([], $this->save('po', 2025, 'radne', 1, $saved['return']['inputs'])['ignored_inputs']);
        self::assertSame([], $this->save('po', 2025, 'opravne', 1, $this->state('po', 2025, 'opravne')['return']['inputs'])['ignored_inputs']);
        $log->execute([$this->supplierId]);
        self::assertCount(1, $log->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testUnknownPersonalInputsAreReported(): void
    {
        $this->person(2025);
        $saved = $this->save('fo', 2025, 'radne', 1, ['s9_rental' => ['income' => 100, 'vydaje' => 5], 'donations' => 1]);
        self::assertSame(['s9_rental.vydaje', 'donations'], $saved['ignored_inputs']);
        self::assertSame([], $this->save('fo', 2025, 'radne', 1, $saved['return']['inputs'])['ignored_inputs']);
    }

    /** @return array{0:int,1:?string} */
    private function delete(int $year, string $variant, int $seq, int $version): array
    {
        [$code, $body] = $this->request('DELETE', "po/{$year}", [], $variant, $seq, ['row_version' => (string) $version]);

        return [$code, $body['error']['code'] ?? null];
    }

    /** @return array<string,mixed> koncept nového přiznání */
    private function assertInherited(string $type, int $year, string $variant, int $seq, array $source, string $fromVariant, int $fromSeq): array
    {
        $draft = $this->state($type, $year, $variant, $seq);
        $inputs = $draft['return']['inputs'];
        self::assertSame(['variant' => $fromVariant, 'variant_seq' => $fromSeq], $inputs['inherited_from'] ?? null);
        $own = array_flip(self::OWN);
        self::assertEquals(array_diff_key($source['return']['inputs'], $own), array_diff_key($inputs, $own));
        self::assertSame(['inherited_from'], array_keys(array_intersect_key($inputs, $own)));
        self::assertEquals($source['computed']['tax'], $draft['computed']['tax'], 'Nezměněné údaje dávají stejnou daň.');

        return $draft;
    }

    private function person(int $year): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET taxpayer_type = 'fo', accounting_mode = 'tax_evidence', company_name = 'Jan Novák', dic = 'CZ7801011234' WHERE id = ?")
            ->execute([$this->supplierId]);
        $snapshot = json_encode(['year' => $year, 'journal' => ['totals' => [], 'rows' => []]], JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO tax_evidence_closings (supplier_id, year, status, checklist, source_snapshot, source_hash, row_version, finalized_at, finalized_by)
             VALUES (?, ?, 'final', '{}', ?, ?, 1, NOW(), ?)")
            ->execute([$this->supplierId, $year, $snapshot, hash('sha256', $snapshot), $this->userId]);
    }

    private function period(int $year, string $from, string $to): void
    {
        $pdo = $this->db->pdo();
        $period = (new AccountingPeriodRepository($this->db))->create($this->supplierId, $year, $from, $to);
        foreach ([['311', '602', 1000000], ['518', '321', 300000]] as [$debit, $credit, $amount]) {
            $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type) VALUES (?, ?, ?, NOW(), 'manual')")
                ->execute([$this->supplierId, $period, $to]);
            $entry = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount)
                SELECT ?, supplier_id, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
            $insert->execute([$entry, 'debit', $amount, $this->supplierId, $debit]);
            $insert->execute([$entry, 'credit', $amount, $this->supplierId, $credit]);
        }
    }

    /** @return array<string,mixed> */
    private function state(string $type, int $year, string $variant = 'radne', int $seq = 1): array
    {
        return $this->ok($this->request('GET', "{$type}/{$year}", [], $variant, $seq));
    }

    /** @return array<string,mixed> */
    private function save(string $type, int $year, string $variant, int $seq, array $inputs): array
    {
        $version = $this->state($type, $year, $variant, $seq)['return']['row_version'];

        return $this->ok($this->request('PUT', "{$type}/{$year}/inputs", ['row_version' => $version, 'inputs' => $inputs], $variant, $seq));
    }

    /** @return array<string,mixed> */
    private function finalize(string $type, int $year, string $variant, int $seq): array
    {
        $version = $this->state($type, $year, $variant, $seq)['return']['row_version'];
        $final = $this->ok($this->request('POST', "{$type}/{$year}/finalize", ['row_version' => $version], $variant, $seq));
        self::assertSame('final', $final['return']['status']);

        return $final;
    }

    private function xml(string $type, int $year, string $variant, int $seq, string $form): \DOMDocument
    {
        $response = $this->send('GET', "{$type}/{$year}/xml", [], $variant, $seq);
        $xml = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $xml);
        $result = (new XmlSchemaValidator())->validate($xml, $form);
        self::assertSame('passed', $result['status'], json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));

        return $dom;
    }

    private function file(string $type, int $year, string $variant, int $seq): void
    {
        $id = (int) (new TaxReturnRepository($this->db))->find($this->supplierId, $year, $type, $variant, $seq)['last_submission_id'];
        self::assertNotNull($this->submissions->markSubmitted($id, $this->supplierId, ($year + 1) . '-03-01 10:00:00', 'TEST-' . $id, $this->userId));
    }

    /** @param array{0:int,1:array<string,mixed>} $result @return array<string,mixed> */
    private function ok(array $result): array
    {
        self::assertSame(200, $result[0], json_encode($result[1], JSON_UNESCAPED_UNICODE) ?: '');

        return $result[1];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function request(string $method, string $path, array $body = [], string $variant = 'radne', int $seq = 1, array $query = []): array
    {
        $response = $this->send($method, $path, $body, $variant, $seq, $query);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    private function send(string $method, string $path, array $body, string $variant, int $seq, array $query = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, "/api/tax-return/{$path}")
            ->withQueryParams(['variant' => $variant] + ($variant === 'dodatecne' ? ['seq' => (string) $seq] : []) + $query)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic return', 'staff', true, ['accounting' => 2, 'reports' => 2, 'reports.finalize' => 2, 'reports.reopen' => 2, 'reports.export' => 1], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test')));
    }
}
