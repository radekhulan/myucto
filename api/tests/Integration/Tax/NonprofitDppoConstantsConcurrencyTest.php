<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsService;
use MyInvoice\Service\Tax\Return\TaxLossService;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\CloneSandbox;
use MyInvoice\Tests\Support\NonprofitDppoAcceptanceFixture;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Souběh přiznání 504 se změnou daňových konstant. Řádek konstant je společný všem firmám: zamyká ho jen zápis
 * přiznání, čtení ne, a konflikt je opakovatelná odpověď 409, ne chyba serveru. Druhý účastník je skutečné druhé
 * spojení, test proto zapisuje potvrzené transakce do vlastní kopie testovací databáze.
 */
final class NonprofitDppoConstantsConcurrencyTest extends TestCase
{
    private NonprofitDppoDataProviderTest $fixture;
    private PDO $server;
    private string $previous;
    private Connection $db;
    private \Slim\App $app;
    private TaxReturnService $returns;
    private int $supplier;
    private int $actor;

    protected function setUp(): void
    {
        $this->previous = (string) getenv('MYINVOICE_DB_NAME');
        $config = Config::load(Bootstrap::rootDir());
        $source = (string) $config->get('db.name');
        self::assertStringEndsWith('_test', $source);
        $this->server = new PDO('mysql:host=' . $config->get('db.host') . ';port=' . $config->get('db.port', 3306) . ';charset=utf8mb4',
            $config->get('db.user'), $config->get('db.pass', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->select(CloneSandbox::acquire($this->server, $source, true));
        // Trigger se zakládá z druhého spojení: zapomenutá transakce testu má skončit chybou, ne čekáním na zámek
        // metadat. Až po acquire(), obnova sandboxu limit vrací na výchozí hodnotu.
        $this->server->exec('SET SESSION lock_wait_timeout = 20');

        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
        [$this->db, $this->supplier, $this->actor] = [$this->property('db'), $this->property('supplier'), $this->property('actor')];
    }

    /** Hotové podklady přiznání 2026 zapsané potvrzenou transakcí. */
    private function prepareReturn(string $from = '2026-01-01', string $to = '2026-12-31'): void
    {
        $this->db->pdo()->prepare('UPDATE accounting_periods SET starts_on = ?, ends_on = ? WHERE id = ?')->execute([$from, $to, $this->property('period')]);
        $this->invoke('profile');
        $this->invoke('post', '602', '800000.00', '2026-08-01');
        $this->invoke('confirm');
        $container = $this->property('container');
        foreach (['dppdp9', 'dppd10'] as $form) {
            NonprofitDppoAcceptanceFixture::accept($this->db, $this->supplier, $this->actor, $form);
        }
        $notes = $container->get(StatementNotesService::class);
        foreach ($notes->build($this->supplier, $this->property('period'))['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }
        // Kontrola zámku potřebuje existující řádek.
        foreach ([2025, 2026] as $year) {
            $this->db->pdo()->exec("INSERT INTO tax_constants (year, data) VALUES ({$year}, '{\"year\":{$year}}') ON DUPLICATE KEY UPDATE data=data");
        }
        $this->db->pdo()->commit();
        $this->returns = $container->get(TaxReturnService::class);
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->fixture)) {
                $this->invoke('tearDown');
            }
        } finally {
            if ($this->server->inTransaction()) {
                $this->server->rollBack();
            }
            $this->select($this->previous);
            CloneSandbox::releaseAll($this->server);
        }
    }

    /** @return array<string,array{0:string,1:int}> */
    public static function conflicts(): array
    {
        return ['uložení 1020' => ['save', 1020], 'uložení 1205' => ['save', 1205], 'finalizace 1020' => ['finalize', 1020], 'finalizace 1205' => ['finalize', 1205]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('conflicts')]
    public function testChangedConstantsAreARetryableConflict(string $action, int $code): void
    {
        $this->prepareReturn();
        $read = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $version = $read['return']['row_version'];
        [$method, $path, $body] = $action === 'save'
            ? ['PUT', '/api/tax-return/po/2026/inputs', ['row_version' => $version, 'inputs' => ['notes' => 'Synthetic note']]]
            : ['POST', '/api/tax-return/po/2026/finalize', ['row_version' => $version, 'nonprofit_filing_proof_hash' => $read['nonprofit_filing_proof_hash']]];
        $pdo = $this->db->pdo();
        $this->useCloneOnServer();
        if ($code === 1020) {
            // Změna konstant potvrzená po začátku transakce, tedy po jejím snímku dat.
            $pdo->beginTransaction();
            $pdo->query('SELECT COUNT(*) FROM tax_constants')->fetchColumn();
            $this->server->exec("UPDATE tax_constants SET data = JSON_SET(data, '$.donation_min_po', 2001) WHERE year = 2026");
        } else {
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $this->server->beginTransaction();
            $this->server->query('SELECT year FROM tax_constants WHERE year = 2026 FOR UPDATE')->fetchAll();
        }

        [$status, $answer] = $this->http($method, $path, $body);

        self::assertSame([409, 'tax_return_busy'], [$status, $answer['error']['code'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertFalse($pdo->inTransaction());
        if ($this->server->inTransaction()) {
            $this->server->rollBack();
        }
        $after = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        self::assertSame([$version, 'draft'], [$after['return']['row_version'], $after['return']['status']], 'nic se neuložilo');
        if ($action === 'finalize') {
            $body['nonprofit_filing_proof_hash'] = $after['nonprofit_filing_proof_hash'];
        }
        self::assertSame(200, $this->http($method, $path, $body)[0], 'stejnou akci jde zopakovat');
    }

    /** Čtení konstanty nezamyká ani uvnitř transakce, uložení, finalizace a brána podání ano. */
    public function testOnlyWritesLockTaxConstants(): void
    {
        $this->prepareReturn();
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $read = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        self::assertSame([], $this->lockedYears(), 'načtení');
        $pdo->commit();

        $pdo->beginTransaction();
        $draft = $this->returns->saveInputs($this->supplier, 2026, 'po', [], $read['return']['row_version'], $this->actor, partial: true);
        self::assertSame([2026], $this->lockedYears(), 'uložení vstupů');
        $pdo->commit();

        $pdo->beginTransaction();
        $this->returns->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame([2026], $this->lockedYears(), 'finalizace');
        $pdo->commit();

        $xml = $this->returns->buildXml($this->supplier, 2026, 'po')['xml'];
        $pdo->beginTransaction();
        (new NonprofitDppoFilingGate($this->db))->submission($this->supplier, ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml], true);
        self::assertSame([2026], $this->lockedYears(), 'brána podání');
        $pdo->commit();
        self::assertSame([], $this->lockedYears(), 'po potvrzení');
    }

    /** Prodloužené období: daň i pravidla ztráty jsou z roku prvního dne, zamyká se jen ten. Dva řádky by různé firmy zamykaly v opačném pořadí. */
    public function testProlongedPeriodLocksTheYearTheTaxIsComputedFrom(): void
    {
        $this->prepareReturn('2025-11-10', '2026-12-31');
        $read = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $draft = $this->returns->saveInputs($this->supplier, 2026, 'po', [], $read['return']['row_version'], $this->actor, partial: true);
        self::assertSame([2025], $this->lockedYears(), 'uložení vstupů');
        $pdo->commit();
        $pdo->beginTransaction();
        $this->returns->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame([2025], $this->lockedYears(), 'finalizace');
        $pdo->commit();
    }

    /** Potvrzení zálohy a předvyplnění přiznání je jedna akce: po 409 zůstane předpis nepotvrzený a jde to zopakovat. */
    #[\PHPUnit\Framework\Attributes\TestWith(['confirm'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['confirm-all'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['match'])]
    public function testBlockedPrefillLeavesTheAdvanceUnconfirmed(string $action): void
    {
        $this->prepareReturn();
        $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $id = $this->advance(2026, '2026-06-15');
        $status = fn (): string => (string) $this->db->pdo()->query('SELECT status FROM tax_advance_schedules WHERE id = ' . $id)->fetchColumn();
        $path = '/api/tax-return/po/2026/advances/' . ($action === 'confirm' ? $id . '/confirm' : $action);
        if ($action === 'match') {
            $this->payment('2026-06-15', 1000.0);
        }
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->useCloneOnServer();
        $this->server->beginTransaction();
        $this->server->query('SELECT id FROM income_tax_returns WHERE supplier_id = ' . $this->supplier . ' FOR UPDATE')->fetchAll();

        [$code, $answer] = $this->http('POST', $path, []);

        $this->server->rollBack();
        self::assertSame([409, 'tax_return_busy'], [$code, $answer['error']['code'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertSame('planned', $status());
        self::assertSame(200, $this->http('POST', $path, [])[0]);
        self::assertSame('paid', $status());
    }

    /** Selže-li předvyplnění až po zápisu předpisu, vrátí se i ten; předpis se zamyká až po přiznání, jako při jeho uložení. */
    #[\PHPUnit\Framework\Attributes\TestWith(['confirm'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['confirm-all'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['match'])]
    public function testAdvanceAndPrefillAreOneActionLockedFromTheReturn(string $action): void
    {
        $this->prepareReturn();
        $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $id = $this->advance(2026, '2026-06-15');
        $path = '/api/tax-return/po/2026/advances/' . ($action === 'confirm' ? $id . '/confirm' : $action);
        if ($action === 'match') {
            $this->payment('2026-06-15', 1000.0);
        }
        $pdo = $this->db->pdo();
        $this->useCloneOnServer();
        // Blokované přiznání: akce skončí na něm a předpis zůstane volný. Zámky drží vnější transakce i po návratu
        // k savepointu, ale jen když před ním něco četla; jinak by se vrátila celá a zámek předpisu by nebyl vidět.
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->server->beginTransaction();
        $this->server->query('SELECT id FROM income_tax_returns WHERE supplier_id = ' . $this->supplier . ' FOR UPDATE')->fetchAll();
        $pdo->beginTransaction();
        $pdo->query('SELECT COUNT(*) FROM tax_advance_schedules')->fetchColumn();
        self::assertSame(409, $this->http('POST', $path, [])[0]);
        self::assertCount(1, $this->server->query('SELECT id FROM tax_advance_schedules WHERE id = ' . $id . ' FOR UPDATE NOWAIT')->fetchAll());
        $pdo->rollBack();
        $this->server->rollBack();

        $this->server->exec("CREATE TRIGGER synthetic_prefill_timeout BEFORE UPDATE ON income_tax_returns FOR EACH ROW SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1205, MESSAGE_TEXT = 'Synthetic timeout'");
        try {
            self::assertSame(409, $this->http('POST', $path, [])[0]);
        } finally {
            $this->server->exec('DROP TRIGGER synthetic_prefill_timeout');
        }
        self::assertSame('planned', $pdo->query('SELECT status FROM tax_advance_schedules WHERE id = ' . $id)->fetchColumn());
    }

    /** Otevření přiznání a karty záloh nečeká na řádek přiznání, který drží jiná operace. */
    public function testReadingDoesNotWaitForALockedReturn(): void
    {
        $this->prepareReturn();
        $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $id = $this->advance(2026, '2026-06-15');
        $this->payment('2026-06-15', 1000.0);
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $this->useCloneOnServer();
        $this->server->beginTransaction();
        $this->server->query('SELECT id FROM income_tax_returns WHERE supplier_id = ' . $this->supplier . ' FOR UPDATE')->fetchAll();
        $start = microtime(true);
        $schedules = $this->returns->advanceScheduleList($this->supplier, 2026, 'po')['schedules'];
        $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $elapsed = microtime(true) - $start;
        $this->server->rollBack();
        self::assertLessThan(10.0, $elapsed, 'čtení čekalo na zámek');
        self::assertSame(['planned'], array_column($schedules, 'status'));
        self::assertSame(['paid'], array_column($this->returns->advanceScheduleList($this->supplier, 2026, 'po')['schedules'], 'status'), 'další čtení platbu spáruje');
    }

    /** Odvolanou transakci nesmí spolknout pomocný krok (předpisy záloh, párování plateb), jinak akce skončí chybou serveru. */
    #[\PHPUnit\Framework\Attributes\TestWith(['save'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['finalize'])]
    public function testAbortedTransactionInAdvancesIsARetryableConflict(string $action): void
    {
        $this->prepareReturn();
        $read = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $pdo = $this->db->pdo();
        if ($action === 'save') {
            $id = $this->advance(2026, '2026-06-15');
            $this->payment('2026-06-15', 1000.0);
        } else {
            $id = $this->advance(2027, '2027-03-15');
        }
        $pdo->beginTransaction();
        $pdo->query('SELECT COUNT(*) FROM tax_advance_schedules')->fetchColumn();
        $this->useCloneOnServer();
        self::assertSame(1, $this->server->exec("UPDATE tax_advance_schedules SET variable_symbol = '1' WHERE id = {$id}"));

        [$code, $answer] = $action === 'save'
            ? $this->http('PUT', '/api/tax-return/po/2026/inputs', ['row_version' => $read['return']['row_version'], 'inputs' => ['notes' => 'Synthetic note']])
            : $this->http('POST', '/api/tax-return/po/2026/finalize', ['row_version' => $read['return']['row_version'], 'nonprofit_filing_proof_hash' => $read['nonprofit_filing_proof_hash']]);

        self::assertSame([409, 'tax_return_busy'], [$code, $answer['error']['code'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertFalse($pdo->inTransaction());
        self::assertSame([$read['return']['row_version'], 'draft'], array_values($pdo->query('SELECT row_version, status FROM income_tax_returns WHERE supplier_id = ' . $this->supplier)->fetch(PDO::FETCH_ASSOC)));
    }

    /** Selže-li při finalizaci vložení nových předpisů záloh, přiznání se dokončí a původní předpisy zůstanou. */
    public function testFailedAdvanceGenerationKeepsTheOriginalSchedules(): void
    {
        $this->prepareReturn();
        $read = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $id = $this->advance(2027, '2027-03-15');
        $this->useCloneOnServer();
        $this->server->exec("CREATE TRIGGER synthetic_advance_timeout BEFORE INSERT ON tax_advance_schedules FOR EACH ROW SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1205, MESSAGE_TEXT = 'Synthetic timeout'");
        try {
            [$code, $answer] = $this->http('POST', '/api/tax-return/po/2026/finalize', ['row_version' => $read['return']['row_version'], 'nonprofit_filing_proof_hash' => $read['nonprofit_filing_proof_hash']]);
        } finally {
            $this->server->exec('DROP TRIGGER synthetic_advance_timeout');
        }
        self::assertSame(200, $code, json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertSame([$id], array_map('intval', $this->db->pdo()->query('SELECT id FROM tax_advance_schedules WHERE period_year = 2027 AND supplier_id = ' . $this->supplier)->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Fyzická osoba má předpisy tří druhů: selže-li sociální pojištění, zůstanou původní i předpisy daně. */
    #[\PHPUnit\Framework\Attributes\TestWith(['DELETE', 'OLD'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['INSERT', 'NEW'])]
    public function testAdvancesOfAPersonAreReplacedTogether(string $event, string $row): void
    {
        $this->prepareReturn();
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET taxpayer_type = 'fo', accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplier]);
        $computed = json_encode(['computed' => ['summary' => ['total_tax' => 200000]]], JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status, inputs, computed) VALUES (?, 2025, 'fo', 'final', '{}', ?)")
            ->execute([$this->supplier, $computed]);
        foreach (['tax', 'social', 'health'] as $kind) {
            $pdo->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date) VALUES (?, 'fo', ?, 2026, 1, 1234, '2026-06-15')")
                ->execute([$this->supplier, $kind]);
        }
        $schedules = fn (): array => $pdo->query('SELECT id, advance_kind, amount FROM tax_advance_schedules WHERE supplier_id = ' . $this->supplier . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $before = $schedules();
        $path = '/api/tax-return/fo/2025/advances/generate';
        $this->useCloneOnServer();
        $this->server->exec("CREATE TRIGGER synthetic_social_timeout BEFORE {$event} ON tax_advance_schedules FOR EACH ROW
            IF {$row}.advance_kind = 'social' THEN SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1205, MESSAGE_TEXT = 'Synthetic timeout'; END IF");
        try {
            [$code, $answer] = $this->http('POST', $path, []);
        } finally {
            $this->server->exec('DROP TRIGGER synthetic_social_timeout');
        }
        self::assertSame([409, 'tax_return_busy'], [$code, $answer['error']['code'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertSame($before, $schedules());
        self::assertSame(200, $this->http('POST', $path, [])[0]);
        self::assertNotSame($before, $schedules());
    }

    public function testConcurrentOfficeDecisionsCheckOverlapAndPartialUpdateAfterLockingTheCompany(): void
    {
        $this->prepareReturn();
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $path = '/api/tax-return/po/2026/advances/overrides';
        $decision = ['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'amount' => 20000, 'periodicity' => 'semiannual'];
        $overlap = ['effective_from' => '2026-03-01'] + $decision;
        $other = Bootstrap::buildContainer();
        $connection = Connection::withoutSharedTestConnection(static fn (): Connection => $other->get(Connection::class));
        $pdo = $connection->pdo();
        self::assertNotSame($this->db->pdo(), $pdo);
        $pdo->beginTransaction();
        try {
            $first = $other->get(TaxReturnService::class)->createAdvanceOverrideEntry($this->supplier, 'po', $decision);
            $target = $path . '/' . $first['override']['id'];
            $independent = (int) $pdo->query("SELECT id FROM supplier WHERE id <> {$this->supplier} ORDER BY id LIMIT 1")->fetchColumn();
            self::assertGreaterThan(0, $independent);
            $this->db->pdo()->beginTransaction();
            self::assertSame($independent, (int) $this->db->pdo()->query("SELECT id FROM supplier WHERE id = {$independent} FOR UPDATE NOWAIT")->fetchColumn());
            $this->db->pdo()->rollBack();
            foreach ([['POST', $path, $overlap], ['PUT', $target, ['note' => 'Doplnění']], ['DELETE', $target, []]] as [$method, $url, $body]) {
                [$code, $answer] = $this->http($method, $url, $body);
                self::assertSame([409, 'tax_return_busy'], [$code, $answer['error']['code'] ?? null], $method);
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $connection->close();
        }

        [$code, $answer] = $this->http('POST', $path, $overlap);
        self::assertSame([409, 'override_overlap'], [$code, $answer['error']['code'] ?? null]);
        [$code, $answer] = $this->http('PUT', $target, ['note' => 'Doplnění']);
        self::assertSame(200, $code);
        self::assertSame($decision + ['note' => 'Doplnění'], array_intersect_key($answer['override'], $decision + ['note' => true]));
        self::assertSame(200, $this->http('DELETE', $target, [])[0]);
    }

    /** Rozhodnutí FÚ a přepočet předpisů: souběh vrátí obojí a jde zopakovat, jiná chyba přepočtu uložení nebrání. */
    #[\PHPUnit\Framework\Attributes\TestWith(['POST', 'fo'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['PUT', 'fo'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['DELETE', 'fo'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['PUT', 'po'])]
    public function testOfficeDecisionIsStoredTogetherWithTheAdvances(string $method, string $type): void
    {
        $this->prepareReturn();
        $pdo = $this->db->pdo();
        if ($type === 'fo') {
            $pdo->prepare("UPDATE supplier SET taxpayer_type = 'fo', accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplier]);
        }
        $path = "/api/tax-return/{$type}/2026/advances/overrides";
        $decision = ['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'amount' => 20000, 'periodicity' => 'semiannual'];
        if ($method === 'POST') {
            $pdo->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date) VALUES (?, 'fo', 'tax', 2026, 1, 1234, '2026-06-15')")
                ->execute([$this->supplier]);
        } else {
            [$code, $answer] = $this->http('POST', $path, $decision);
            self::assertSame(200, $code, json_encode($answer, JSON_UNESCAPED_UNICODE));
            $path .= '/' . $answer['override']['id'];
            $decision['amount'] = 30000;
        }
        $rows = fn (string $table): array => $pdo->query("SELECT id, amount FROM {$table} WHERE supplier_id = {$this->supplier} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        [$decisions, $schedules] = [$rows('tax_advance_overrides'), $rows('tax_advance_schedules')];
        self::assertNotSame([], $schedules);
        $this->useCloneOnServer();
        $attempt = function (int $errno, string $event) use ($method, $path, $decision): array {
            $this->server->exec("CREATE TRIGGER synthetic_advance_failure BEFORE {$event} ON tax_advance_schedules FOR EACH ROW
                SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = {$errno}, MESSAGE_TEXT = 'Synthetic failure'");
            try {
                return $this->http($method, $path, $decision);
            } finally {
                $this->server->exec('DROP TRIGGER synthetic_advance_failure');
            }
        };

        foreach ([1205, 1213, 1020] as $errno) {
            [$code, $answer] = $attempt($errno, 'DELETE');
            self::assertSame([409, 'tax_return_busy'], [$code, $answer['error']['code'] ?? null], $errno . ' ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
            self::assertSame([$decisions, $schedules], [$rows('tax_advance_overrides'), $rows('tax_advance_schedules')], (string) $errno);
        }

        // Chyba až při vkládání nesmí nechat původní předpisy smazané; po smazání rozhodnutí se nic nevkládá.
        [$code, $answer] = $attempt(1644, $method === 'DELETE' ? 'DELETE' : 'INSERT');
        self::assertSame(200, $code, json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertNotSame($decisions, $rows('tax_advance_overrides'));
        self::assertSame($schedules, $rows('tax_advance_schedules'));
    }

    /** Uložení přiznání jedné firmy nečeká na jinou firmu, která konstanty téhož roku drží kvůli svému přiznání. */
    public function testSavesOfDifferentCompaniesShareTheConstants(): void
    {
        $this->prepareReturn();
        $version = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor)['return']['row_version'];
        $other = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other->pdo()->beginTransaction();
        try {
            (new TaxConstantsRepository($other))->forExactYear(2026, true);
            self::assertSame([2026], $this->lockedYears(), 'změna konstant čeká');
            [$code, $answer] = $this->http('PUT', '/api/tax-return/po/2026/inputs', ['row_version' => $version, 'inputs' => ['notes' => 'Synthetic note']]);
        } finally {
            $other->pdo()->rollBack();
            $other->close();
        }
        self::assertSame(200, $code, json_encode($answer, JSON_UNESCAPED_UNICODE));
    }

    /** Druhá strana souběhu: uložení a vrácení konstant čeká na finalizaci, která jejich řádek drží. */
    #[\PHPUnit\Framework\Attributes\TestWith(['PUT'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['DELETE'])]
    public function testConstantsHeldByAReturnAreARetryableConflict(string $method): void
    {
        $this->prepareReturn();
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->useCloneOnServer();
        $this->server->beginTransaction();
        $this->server->query('SELECT year FROM tax_constants WHERE year = 2026 FOR UPDATE')->fetchAll();

        [$code, $answer] = $this->http($method, '/api/codebooks/tax-constants/2026', ['data' => ['donation_min_po' => 2001]], 'admin');

        $this->server->rollBack();
        self::assertSame([409, 'tax_constants_busy'], [$code, $answer['error']['code'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertSame(200, $this->http($method, '/api/codebooks/tax-constants/2026', ['data' => ['donation_min_po' => 2001]], 'admin')[0]);
    }

    /** Dvě firmy čtou přílohu ztrát v jedné transakci pro stejné roky v opačném pořadí: jedna na druhou nesmí čekat. */
    public function testReadsInOppositeYearOrderDoNotWaitForEachOther(): void
    {
        $this->prepareReturn();
        $other = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        self::assertNotSame($this->db->pdo(), $other->pdo());
        $read = static fn (Connection $db, int $supplier, int $year): array => (new TaxLossService($db, new TaxConstantsRepository($db)))
            ->dppoAppendixCard($supplier, $year, ['starts_on' => $year . '-01-01', 'ends_on' => $year . '-12-31'], 0.0, 0.0);
        foreach ([$this->db, $other] as $db) {
            $db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $db->pdo()->beginTransaction();
        }
        try {
            $read($this->db, $this->supplier, 2025);
            $read($other, 1, 2026);
            $waits = 0;
            foreach ([[$this->db, $this->supplier, 2026], [$other, 1, 2025]] as $step) {
                try {
                    $read(...$step);
                } catch (\PDOException $e) {
                    self::assertSame(1205, $e->errorInfo[1] ?? null, $e->getMessage());
                    $waits++;
                }
            }
            self::assertSame(0, $waits, 'Vzájemné čekání obou firem je deadlock.');
        } finally {
            foreach ([$this->db, $other] as $db) {
                if ($db->pdo()->inTransaction()) {
                    $db->pdo()->rollBack();
                }
            }
            $other->close();
        }
    }

    /** Přehled a náhled použití daňové úspory konstanty nezamykají, potvrzení použití ano. */
    public function testSavingsOverviewDoesNotLockTaxConstants(): void
    {
        $this->prepareReturn();
        $read = $this->returns->getReturn($this->supplier, 2026, 'po', $this->actor);
        $draft = $this->returns->saveInputs($this->supplier, 2026, 'po', ['nonprofit' => ['reduction_kc' => 300000, 'reduction_evidence' => 'Synthetic explicit next-period cost election']],
            $read['return']['row_version'], $this->actor, partial: true);
        $this->returns->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        $savings = new NonprofitTaxSavingsService($this->db);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $sources = $savings->context($this->supplier)['sources'];
        self::assertCount(1, $sources);
        self::assertSame('nonprofit_tax_saving_next_period_required', $sources[0]['eligibility']['code']);
        self::assertSame([], $this->lockedYears(), 'přehled úspor');
        // Bez navazujícího období použití skončí odmítnutím, zdroj úspory se ale ověří ještě před ním.
        $source = $sources[0]['source']['id'];
        $input = ['cost_line_id' => 1, 'amount_cents' => '100', 'purpose' => 'nonbusiness', 'evidence' => 'Synthetic proven cost-use'];
        $this->assertRejected(fn () => $savings->previewUse($this->supplier, $source, $input));
        self::assertSame([], $this->lockedYears(), 'náhled použití');
        $this->assertRejected(fn () => $savings->confirmUse($this->supplier, $source, $input, '', '', 'synthetic-use', $this->actor));
        self::assertSame([2026], $this->lockedYears(), 'potvrzení použití');
        $pdo->rollBack();

        // Čekání na zámek konstant při potvrzení je opakovatelný konflikt i tady.
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->useCloneOnServer();
        $this->server->beginTransaction();
        $this->server->query('SELECT year FROM tax_constants WHERE year = 2026 FOR UPDATE')->fetchAll();
        [$status, $answer] = $this->http('POST', '/api/accounting/nonprofit-tax-savings/sources/' . $source . '/confirm',
            ['input' => $input, 'preview_hash' => str_repeat('0', 64), 'expected_head_hash' => str_repeat('0', 64), 'idempotency_key' => 'synthetic-use']);
        $this->server->rollBack();
        self::assertSame([409, 'tax_return_busy'], [$status, $answer['error']['code'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
    }

    private function assertRejected(\Closure $work): void
    {
        try {
            $work();
        } catch (TaxReturnException $e) {
            // Tento kód vzniká až za ověřením zdroje bránou.
            self::assertSame('nonprofit_tax_saving_next_period_required', $e->errorCode);
            return;
        }
        self::fail('Použití úspory bez navazujícího období musí být odmítnuté.');
    }

    /** @param array<string,mixed> $body @return array{0:int,1:array<string,mixed>} */
    private function http(string $method, string $path, array $body, string $role = 'accountant'): array
    {
        $response = $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => $role])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic DPPO', $role === 'admin' ? 'superadmin' : 'staff', true,
                ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2, 'reports.finalize' => 2, 'reports.export' => 2], $role === 'admin' ? 'superadmin' : null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test')));
        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    private function advance(int $year, string $due): int
    {
        $this->db->pdo()->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date) VALUES (?, 'po', 'tax', ?, 1, 1000, ?)")
            ->execute([$this->supplier, $year, $due]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Odchozí platba na účet FÚ, která jistě odpovídá předpisu zálohy. */
    private function payment(string $date, float $amount): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET dic = 'CZ12345679' WHERE id = ?")->execute([$this->supplier]);
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, name_cs, name_en, symbol, account_number, bank_code) VALUES (?, 'CZK', 'Synthetic', 'Synthetic', 'Synthetic', 'Kč', '1000000005', '0100')")->execute([$this->supplier]);
        $pdo->prepare("INSERT INTO bank_statements (file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count) VALUES ('test.gpc', ?, '1000000005', '0100', 'CZK', ?, 1)")
            ->execute([hash('sha256', 'synthetic-advance'), $date]);
        $pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol, counterparty_account) VALUES (?, ?, ?, 'CZK', '12345679', '7704-77628031/0710')")
            ->execute([(int) $pdo->lastInsertId(), $date, -$amount]);
    }

    private function useCloneOnServer(): void
    {
        self::assertSame(20, (int) $this->server->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn());
        $this->server->exec('USE `' . $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn() . '`');
    }

    /** @return list<int> roky konstant, které druhé spojení nemůže zamknout */
    private function lockedYears(): array
    {
        $this->useCloneOnServer();
        $locked = [];
        foreach ([2025, 2026] as $year) {
            $this->server->beginTransaction();
            try {
                $this->server->query('SELECT year FROM tax_constants WHERE year = ' . $year . ' FOR UPDATE NOWAIT')->fetchAll();
            } catch (\PDOException $e) {
                self::assertSame(1205, $e->errorInfo[1] ?? null, $e->getMessage());
                $locked[] = $year;
            } finally {
                if ($this->server->inTransaction()) {
                    $this->server->rollBack();
                }
            }
        }
        return $locked;
    }

    private function select(string $database): void
    {
        if ($database === '') {
            putenv('MYINVOICE_DB_NAME');
            unset($_ENV['MYINVOICE_DB_NAME'], $_SERVER['MYINVOICE_DB_NAME']);
            return;
        }
        putenv('MYINVOICE_DB_NAME=' . $database);
        $_ENV['MYINVOICE_DB_NAME'] = $_SERVER['MYINVOICE_DB_NAME'] = $database;
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }
}
