<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollLeaveCarryoverAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollEmploymentTerminationRepository;
use MyInvoice\Repository\Payroll\PayrollLeaveRepository;
use MyInvoice\Service\Payroll\Document\PayslipSupplementReader;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Převod nevyčerpané dovolené do dalšího roku a zůstatek bez stanoveného nároku. */
#[Group('integration')]
final class PayrollLeaveCarryoverTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private \DI\Container $container;
    private PayrollLeaveRepository $leave;
    private int $supplierId;
    private int $otherSupplierId;
    private int $userId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
            $this->db = $this->container->get(Connection::class);
            $this->leave = $this->container->get(PayrollLeaveRepository::class);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $exception->getMessage());
        }
        $pdo = $this->db->pdo();
        $sourceSupplier = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($sourceSupplier === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí výchozí firma nebo uživatel.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplier);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplier);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id IN (?, ?)')
            ->execute([$this->supplierId, $this->otherSupplierId]);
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

    public function testUnusedLeaveIsCarriedOverOnceForTheWholeCompany(): void
    {
        $ready = $this->employment('A');
        $this->ledger($ready, 'entitlement', 9_600);
        $this->ledger($ready, 'taken', -3_840);
        $overdrawn = $this->employment('B');
        $this->ledger($overdrawn, 'entitlement', 960);
        $this->ledger($overdrawn, 'taken', -1_440);
        $undetermined = $this->employment('C');
        $this->ledger($undetermined, 'taken', -480);
        $ended = $this->employment('D', '2026-12-31');
        $this->ledger($ended, 'entitlement', 4_800);
        $this->employment('E');

        $foreign = $this->employment('X', null, $this->otherSupplierId);
        $this->ledger($foreign, 'entitlement', 4_800, 2026, $this->otherSupplierId);

        $items = $this->candidates();
        self::assertSame([
            [$ready, 5_760, 'ready'],
            [$overdrawn, -480, 'overdrawn'],
            [$undetermined, -480, 'entitlement_missing'],
        ], array_map(static fn (array $item): array => [$item['employment_id'], $item['minutes'], $item['state']], $items));

        self::assertSame(409, $this->apply([['employment_id' => $ready, 'minutes' => 5_000]])->getStatusCode());
        self::assertSame(409, $this->apply([['employment_id' => $overdrawn, 'minutes' => -480]])->getStatusCode());
        self::assertSame(409, $this->apply([['employment_id' => $foreign, 'minutes' => 4_800]])->getStatusCode());
        self::assertSame(0, $this->leave->balance($this->supplierId, $ready, 2027));

        self::assertSame(201, $this->apply([['employment_id' => $ready, 'minutes' => 5_760]])->getStatusCode());
        self::assertSame(5_760, $this->leave->balance($this->supplierId, $ready, 2027, '2027-01-01'));
        self::assertSame('done', $this->candidates()[0]['state']);
        self::assertSame(409, $this->apply([['employment_id' => $ready, 'minutes' => 5_760]])->getStatusCode());
        self::assertSame(5_760, $this->leave->balance($this->supplierId, $ready, 2027));
    }

    public function testBalanceWithoutEntitlementIsUnknownOnPayslipAndForTermination(): void
    {
        $id = $this->employment('A');
        $this->ledger($id, 'taken', -960, 2027);
        self::assertFalse($this->leave->balanceIsKnown($this->supplierId, $id, 2027));
        self::assertNull($this->payslipBalance($id));

        $this->ledger($id, 'entitlement', 4_800);
        self::assertSame(201, $this->apply([['employment_id' => $id, 'minutes' => 4_800]])->getStatusCode());
        // Převod z minulého roku nárok nového roku nestanoví.
        self::assertFalse($this->leave->balanceIsKnown($this->supplierId, $id, 2027));
        self::assertNull($this->payslipBalance($id));
        $terminations = $this->container->get(PayrollEmploymentTerminationRepository::class);
        self::assertFalse($terminations->hasLeaveEntitlement($this->supplierId, $id, 2027));

        $this->ledger($id, 'entitlement', 9_600, 2027);
        self::assertTrue($this->leave->balanceIsKnown($this->supplierId, $id, 2027));
        self::assertTrue($terminations->hasLeaveEntitlement($this->supplierId, $id, 2027));
        self::assertSame(4_800 + 9_600 - 960, $this->payslipBalance($id));
    }

    public function testBalanceTakenOverFromPreviousProgramIsKnown(): void
    {
        $id = $this->employment('A');
        $this->leave->appendManual($this->supplierId, $id, 2027, '2027-01-01', 'carryover', 4_800, 'Převzato z předchozího programu', $this->userId);

        self::assertTrue($this->leave->balanceIsKnown($this->supplierId, $id, 2027));
        self::assertSame(4_800, $this->payslipBalance($id));
    }

    private function payslipBalance(int $employmentId): ?int
    {
        return (new \ReflectionMethod(PayslipSupplementReader::class, 'remainingVacation'))
            ->invoke(new PayslipSupplementReader($this->db), $this->supplierId, [$employmentId], 2027, '2027-01-31');
    }

    /** @return list<array<string,mixed>> */
    private function candidates(): array
    {
        $response = $this->container->get(PayrollLeaveCarryoverAction::class)->candidates(
            $this->request('GET')->withQueryParams(['year' => '2027']),
            new Response(),
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['items'];
    }

    /** @param list<array{employment_id:int,minutes:int}> $items */
    private function apply(array $items): \Psr\Http\Message\ResponseInterface
    {
        return $this->container->get(PayrollLeaveCarryoverAction::class)->apply(
            $this->request('POST')->withParsedBody(['year' => 2027, 'items' => $items]),
            new Response(),
        );
    }

    private function request(string $method): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, '/api/payroll/time/leave-carryover')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
    }

    private function employment(string $code, ?string $endDate = null, ?int $supplierId = null): int
    {
        $supplierId ??= $this->supplierId;
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_employees (supplier_id, full_name, taxpayer_type, is_active) VALUES (?, ?, "employee", 1)',
        )->execute([$supplierId, 'Syntetická osoba ' . $code]);
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status, start_date, end_date, is_legacy_projection)
             VALUES (?, ?, ?, "employment", ?, "2026-01-01", ?, 0)',
        )->execute([$supplierId, (int) $pdo->lastInsertId(), $code, $endDate === null ? 'active' : 'ended', $endDate]);

        return (int) $pdo->lastInsertId();
    }

    private function ledger(int $employmentId, string $type, int $minutes, int $year = 2026, ?int $supplierId = null): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_leave_ledger
                (supplier_id, employment_id, leave_year, effective_date, entry_type, minutes_delta, reason, support_status, source_hash)
             VALUES (?, ?, ?, ?, ?, ?, "Syntetická položka", "supported", UNHEX(SHA2(UUID(), 256)))',
        )->execute([$supplierId ?? $this->supplierId, $employmentId, $year, "{$year}-01-01", $type, $minutes]);
    }
}
