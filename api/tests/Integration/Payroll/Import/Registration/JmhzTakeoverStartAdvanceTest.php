<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll\Import\Registration;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzExternalSubmissionStore;
use MyInvoice\Service\Payroll\Import\Registration\RegistrationImportService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Unit\Payroll\Import\Registration\JmhzReportFixtures;
use MyInvoice\Tests\Unit\Payroll\Import\Registration\RegistrationXmlFixtures;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Mzdy za měsíce na začátku vedení mezd nebo za ním zpracoval a podal ještě
 * předchozí program. Import hlášení nabídne „Posunout začátek a převést" jako
 * převod z POHODY a převezme mzdy i z hlášení uložených v historii podání,
 * bez nového nahrání souboru.
 */
#[Group('integration')]
final class JmhzTakeoverStartAdvanceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const PPV_A = '200000000000000000211';
    private const PPV_B = '200000000000000000212';

    private Connection $db;
    private RegistrationImportService $imports;
    private JmhzExternalSubmissionStore $store;
    private int $supplierId;
    private int $userId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 6) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->db = $container->get(Connection::class);
        $this->imports = $container->get(RegistrationImportService::class);
        $this->store = $container->get(JmhzExternalSubmissionStore::class);
        if (!$this->db->hasTable('payroll_migration_reference_totals') || !$this->db->hasTable('payroll_external_jmhz_submissions')) {
            self::markTestSkipped('Tabulky převzatých mezd v testovací DB nejsou.');
        }
        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query('SELECT MIN(id) FROM supplier')?->fetchColumn() ?: 0);
        if ($sourceSupplierId <= 0) {
            self::markTestSkipped('Chybí výchozí firma.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id = ?')->execute([$this->supplierId]);
        $pdo->prepare(
            'INSERT INTO users (email, password_hash, name, role, locale, is_active)
             VALUES (?, ?, "Syntetická účetní", "readonly", "cs", 1)'
        )->execute([
            'jmhz-advance-' . bin2hex(random_bytes(4)) . '@invalid.example',
            '$2y$10$uses.only.synthetic.placeholder.hash00000000000000000',
        ]);
        $this->userId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO payroll_offices (supplier_id, code, name, social_security_variable_symbol, is_active)
             VALUES (?, 'IMPORT', 'Syntetická účtárna', '1234567890', 1)"
        )->execute([$this->supplierId]);
        $pdo->prepare(
            'INSERT INTO payroll_employer_settings (supplier_id, default_office_id) VALUES (?, ?)'
        )->execute([$this->supplierId, (int) $pdo->lastInsertId()]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    /**
     * Začátek vedení mezd je únor, hlášení za únor a březen ale podal předchozí
     * program. Bez posunu se převezme jen leden; s posunem začátek přejde na duben
     * a převezmou se všechny tři měsíce.
     */
    public function testAdvanceStartTakesOverMonthsFiledByThePreviousProgram(): void
    {
        $this->startAt('2026-02-01');
        $files = $this->reports([1, 2, 3]);

        $preview = $this->imports->preview($this->supplierId, 'test', $files, mayAdvanceStart: true);
        $takeover = $preview['takeover'];
        // Osoby ještě nejsou v evidenci (založí je tentýž import), proto se hlídá jen, co počítá MyÚčto.
        self::assertSame(['2026-02', '2026-03'], $this->computedPeriods($takeover['months']), $this->dump($takeover['months']));
        $advance = $takeover['start_advance'];
        self::assertIsArray($advance, $this->dump($takeover));
        self::assertSame(['from' => '2026-02', 'to' => '2026-04', 'last' => '2026-03'], [
            'from' => $advance['from'], 'to' => $advance['to'], 'last' => $advance['last'],
        ]);
        self::assertNull($advance['problem']);
        self::assertTrue($advance['permitted']);
        self::assertSame(['2026-01', '2026-02', '2026-03'], array_column($advance['months'], 'period'));
        self::assertSame([], $this->computedPeriods($advance['months']), $this->dump($advance['months']));

        // Bez práva na nastavení mezd se posun neprovede, i kdyby ho klient poslal.
        try {
            $this->apply($files, $this->selectable($preview), advance: true, mayAdvance: false);
            self::fail('Posun začátku bez práva na nastavení mezd musí selhat.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('nastavení mezd', $e->getMessage());
        }
        self::assertSame('2026-02-01', $this->startPeriod());

        $result = $this->apply($files, $this->selectable($preview), advance: true, mayAdvance: true);

        self::assertSame(0, $result['summary']['failed'], $this->dump($result['results']));
        self::assertSame(['from' => '2026-02', 'to' => '2026-04', 'last' => '2026-03', 'error' => null], $result['start_advance']);
        self::assertSame('2026-04-01', $this->startPeriod());
        self::assertSame(['2026-01', '2026-02', '2026-03'], $result['takeover']['periods'], $this->dump($result['takeover']));
        self::assertSame(5, $this->rowCount('payroll_migration_reference_totals', "source = 'jmhz'"));
    }

    /** Přeskočený měsíc bez hlášení i bez převzatých mezd posun zastaví dřív, než import cokoli zapíše. */
    public function testAdvanceIsRefusedWhenASkippedMonthHasNoReport(): void
    {
        $this->startAt('2026-02-01');
        $files = $this->reports([1, 3]);

        $preview = $this->imports->preview($this->supplierId, 'test', $files, mayAdvanceStart: true);
        $advance = $preview['takeover']['start_advance'];
        self::assertIsArray($advance);
        self::assertSame(['2026-02'], $advance['missing']);
        self::assertStringContainsString('2/2026', (string) $advance['problem']);

        try {
            $this->apply($files, $this->selectable($preview), advance: true, mayAdvance: true);
            self::fail('Posun přes měsíc bez hlášení musí selhat.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('2/2026', $e->getMessage());
        }
        self::assertSame('2026-02-01', $this->startPeriod());
        self::assertSame(0, $this->rowCount('payroll_employees'));
    }

    /**
     * Hlášení nahraná, když jejich měsíce ležely za začátkem vedení mezd, zůstala
     * jen v historii podání. Po pozdějším posunu začátku se z nich mzdy převezmou
     * bez původních souborů.
     */
    public function testStoredReportsAreTakenOverWithoutUploadingTheFilesAgain(): void
    {
        $this->startAt('2026-01-01');
        $files = $this->reports([1, 2, 3]);
        $first = $this->imports->preview($this->supplierId, 'test', $files);
        $this->apply($files, $this->selectable($first));
        self::assertSame(0, $this->rowCount('payroll_migration_reference_totals'));

        $this->startAt('2026-04-01');
        $stored = $this->imports->storedReports($this->supplierId, 'test');
        self::assertSame(['2026-01', '2026-02', '2026-03'], array_column($stored, 'period'), $this->dump($stored));
        self::assertSame([true, true, true], array_column($stored, 'usable'));
        $ids = array_column($stored, 'id');

        $preview = $this->imports->preview($this->supplierId, 'test', null, storedSubmissions: $ids);
        self::assertSame($ids, array_column($preview['files'], 'stored_submission_id'), $this->dump($preview['files']));
        self::assertSame(['2026-01', '2026-02', '2026-03'], $this->readyPeriods($preview['takeover']['months']), $this->dump($preview['takeover']));

        $result = $this->imports->apply(
            $this->supplierId, 'test', null, [], true, null, $this->userId, null, 'jmhz-advance-test',
            applyTakeover: true, storedSubmissions: $ids,
        );

        self::assertSame(['2026-01', '2026-02', '2026-03'], $result['takeover']['periods'], $this->dump($result['takeover']));
        self::assertSame(5, $this->rowCount('payroll_migration_reference_totals', "source = 'jmhz'"));
        self::assertSame([], $this->imports->storedReports($this->supplierId, 'test'), 'Převzaté měsíce už se nenabízejí.');
        self::assertSame(3, $this->rowCount('payroll_external_jmhz_submissions'), 'Historie podání se nezdvojí.');
    }

    /** Posun začátku vidí i měsíce z uložených hlášení. */
    public function testAdvanceSeesMonthsOfStoredReports(): void
    {
        $this->startAt('2026-01-01');
        $files = $this->reports([1, 2, 3]);
        $this->apply($files, $this->selectable($this->imports->preview($this->supplierId, 'test', $files)));
        $ids = array_column($this->imports->storedReports($this->supplierId, 'test'), 'id');

        $preview = $this->imports->preview($this->supplierId, 'test', null, storedSubmissions: $ids, mayAdvanceStart: true);
        $advance = $preview['takeover']['start_advance'];
        self::assertIsArray($advance, $this->dump($preview['takeover']));
        self::assertSame(['2026-01', '2026-04'], [$advance['from'], $advance['to']]);
        self::assertNull($advance['problem']);

        $result = $this->imports->apply(
            $this->supplierId, 'test', null, [], true, null, $this->userId, null, 'jmhz-advance-test',
            applyTakeover: true, storedSubmissions: $ids, advanceStart: true, mayAdvanceStart: true,
        );

        self::assertSame('2026-04', $result['start_advance']['to']);
        self::assertSame('2026-04-01', $this->startPeriod());
        self::assertSame(5, $this->rowCount('payroll_migration_reference_totals', "source = 'jmhz'"));
    }

    /** Potvrzení podání mimo MyÚčto obsah hlášení nenese: nic se nedomýšlí, import radí nahrát soubor. */
    public function testAttestationWithoutContentAsksForTheOriginalFile(): void
    {
        $this->startAt('2026-04-01');
        $this->store->attestMonthly($this->supplierId, 'test', '2026-03', '2026-04-15', null, $this->userId);
        $stored = $this->imports->storedReports($this->supplierId, 'test');
        self::assertCount(1, $stored);
        self::assertFalse($stored[0]['usable']);

        $preview = $this->imports->preview($this->supplierId, 'test', null, storedSubmissions: [$stored[0]['id']]);

        self::assertCount(1, $preview['files']);
        self::assertStringContainsString('Nahrajte původní XML', (string) $preview['files'][0]['error']);
        self::assertSame([], $preview['records']);
    }

    private function startAt(string $start): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO payroll_module_state (supplier_id, status, start_period) VALUES (?, 'active', ?)
             ON DUPLICATE KEY UPDATE start_period = VALUES(start_period), row_version = row_version + 1"
        )->execute([$this->supplierId, $start]);
    }

    private function startPeriod(): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT start_period FROM payroll_module_state WHERE supplier_id = ?');
        $stmt->execute([$this->supplierId]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? substr($value, 0, 10) : null;
    }

    /**
     * @param list<int> $months
     * @return list<array{name:string,content_base64:string}>
     */
    private function reports(array $months): array
    {
        $a = static fn (): array => JmhzReportFixtures::person([
            'employment_id' => 211, 'id_ppv' => self::PPV_A, 'oic' => RegistrationXmlFixtures::oic(41), 'children' => [],
        ]);
        $b = static fn (): array => JmhzReportFixtures::person([
            'employment_id' => 212, 'id_ppv' => self::PPV_B, 'oic' => RegistrationXmlFixtures::oic(42), 'children' => [],
        ]);
        $people = [1 => [$a(), $b()], 2 => [$a(), $b()], 3 => [$a()]];
        $files = [];
        foreach ($months as $month) {
            $xml = JmhzReportFixtures::report($people[$month], 2026, $month, ['guid_seed' => 80 + $month]);
            $files[] = ['name' => "jmhz-{$month}.xml", 'content_base64' => base64_encode($xml)];
        }

        return $files;
    }

    /**
     * @param list<array{name:string,content_base64:string}> $files
     * @param list<string> $keys
     * @return array<string,mixed>
     */
    private function apply(array $files, array $keys, bool $advance = false, bool $mayAdvance = false): array
    {
        return $this->imports->apply(
            $this->supplierId, 'test', $files, $keys, true, null, $this->userId, null, 'jmhz-advance-test',
            applyTakeover: true, advanceStart: $advance, mayAdvanceStart: $mayAdvance,
        );
    }

    /**
     * @param array<string,mixed> $preview
     * @return list<string>
     */
    private function selectable(array $preview): array
    {
        return array_values(array_map(
            static fn (array $record): string => $record['key'],
            array_filter($preview['records'], static fn (array $record): bool => $record['selectable']),
        ));
    }

    /**
     * @param list<array<string,mixed>> $months
     * @return list<string>
     */
    private function readyPeriods(array $months): array
    {
        return array_values(array_map(
            static fn (array $month): string => $month['period'],
            array_filter($months, static fn (array $month): bool => $month['status'] === 'ready'),
        ));
    }

    /**
     * @param list<array<string,mixed>> $months
     * @return list<string>
     */
    private function computedPeriods(array $months): array
    {
        return array_values(array_map(
            static fn (array $month): string => $month['period'],
            array_filter($months, static fn (array $month): bool => $month['status'] === 'computed'),
        ));
    }

    private function rowCount(string $table, string $where = '1 = 1'): int
    {
        $statement = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ? AND {$where}");
        $statement->execute([$this->supplierId]);

        return (int) $statement->fetchColumn();
    }

    private function dump(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
