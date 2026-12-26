<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use MyInvoice\Action\TaxEvidence\AnnualClosingAction;
use MyInvoice\Action\TaxEvidence\CashJournalOpeningAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Tax\Return\DpfoReturnDataProvider;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningService;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

#[Group('integration')]
final class CashJournalOpeningActionTest extends CashJournalTestCase
{
    private const DAY = '2099-01-01';
    private const PDF = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n";

    private function request(string $role = 'admin', ?int $sid = null): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/tax-evidence/cash-journal/openings')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $sid ?? $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withQueryParams(['effective_on' => self::DAY]);
    }

    private function file(string $bytes, string $name): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream($bytes), $name, 'text/plain', strlen($bytes), 0);
    }

    private function state(): array
    {
        $r = $this->container->get(CashJournalOpeningAction::class)->get($this->request('readonly'), new Response());
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        return json_decode((string) $r->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function save(array $rows, int $revision = 0, int $status = 200, array $files = [], string $day = self::DAY): void
    {
        $r = $this->container->get(CashJournalOpeningAction::class)->save($this->request()->withParsedBody([
            'revision' => (string) $revision, 'rows' => json_encode($rows), 'effective_on' => $day, 'proof_count' => count($files),
        ])->withUploadedFiles($files), new Response());
        self::assertSame($status, $r->getStatusCode(), (string) $r->getBody());
    }

    public function testParallelRunPreviewAndCorrectionWithRetainedProof(): void
    {
        $action = $this->container->get(CashJournalOpeningAction::class);
        $sid = $this->supplierId;
        $id = $this->statement($sid, $this->accountA);
        $this->db->pdo()->prepare("UPDATE bank_statements SET source = 'gpc', statement_date = '2098-12-31', curr_balance = 12000 WHERE id = ?")->execute([$id]);
        $this->bankTx($id, 2000, ['posted_at' => '2098-12-31']);
        $this->bankTx($this->statement($sid, $this->accountA), 500, ['posted_at' => self::DAY]);
        $before = $this->fullYear($sid);
        $state = $this->state();
        self::assertEquals(2000, $state['accounts'][0]['previous_czk']);
        self::assertEquals(12000, $state['accounts'][0]['statement_amount']);
        $csv = "Typ;Účet/pokladna;Měna;Zůstatek\nBanka;0{$this->accountA}/2010;CZK;12000,00";
        $r = $action->preview($this->request()->withParsedBody(['effective_on' => self::DAY])
            ->withUploadedFiles(['file' => $this->file($csv, 'stavy.csv')]), new Response());
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $rows = json_decode((string) $r->getBody(), true)['rows'];
        self::assertSame([], $this->state()['history']);
        $this->save($rows, files: ['proof_0' => $this->file(self::PDF, 'výpis.pdf')]);
        $after = $this->fullYear($sid);
        self::assertSame(12000.0, $after['opening_balance']);
        self::assertSame(12500.0, $after['closing_balance']);
        self::assertSame($before['totals'], $after['totals']);
        self::assertSame($before['checks'], $after['checks']);
        self::assertCount(1, $after['rows']);
        $revision = $this->state()['revision'];
        $this->save($rows, 0, 409);
        $rows[0]['note'] = 'Zkontrolováno';
        $this->save($rows, $revision);
        $next = $this->state()['revision'];
        self::assertGreaterThan($revision, $next);
        $proof = $action->proof($this->request('readonly'), new Response(), ['id' => $next]);
        self::assertSame(self::PDF, (string) $proof->getBody());
        self::assertSame('application/pdf', $proof->getHeaderLine('Content-Type'));
        $other = $this->cloneSupplier('tax_evidence', false);
        self::assertSame(404, $action->proof($this->request(sid: $other), new Response(), ['id' => $next])->getStatusCode());
        $this->save([['account_key' => $rows[0]['account_key'], 'cancel' => true]], $next);
        self::assertSame($before, $this->fullYear($sid));
        $history = $this->state()['history'];
        self::assertCount(3, $history);
        self::assertTrue($history[0]['cancelled']);
        self::assertSame([false, false, false], array_column($history, 'active'));
        self::assertSame(self::PDF, (string) $action->proof($this->request(), new Response(), ['id' => $revision])->getBody());
    }

    public function testMaskedAndIncompleteAccountNumbersMustBeUnambiguous(): void
    {
        $sid = $this->supplierId;
        $masked = $this->statement($sid, '990***111');
        $incomplete = $this->statement($sid, '0000000990000111', '0000');
        $other = $this->statement($sid, $this->accountA, '0800');
        foreach ([$masked, $incomplete, $other] as $i => $id) {
            $this->db->pdo()->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = ?')->execute([$sid, $id]);
            $this->bankTx($id, 100 * ($i + 1), ['posted_at' => '2098-12-20']);
        }
        $accounts = array_column($this->state()['accounts'], null, 'label');
        $bank = $accounts[$this->accountA . '/2010'];
        self::assertEquals(100, $bank['previous_czk']);
        self::assertEquals(300, $accounts[$this->accountA . '/0800']['previous_czk']);
        $this->save([['account_key' => $bank['account_key'], 'amount' => 1000]]);
        self::assertSame(1500.0, $this->fullYear($sid)['opening_balance']);
    }

    public function testGuardsAndLockedYears(): void
    {
        $action = $this->container->get(CashJournalOpeningAction::class);
        self::assertSame(403, $action->save($this->request('readonly'), new Response())->getStatusCode());
        self::assertSame(403, $action->get($this->request(sid: $this->cloneSupplier('double_entry', false)), new Response())->getStatusCode());
        $row = ['account_key' => 'cash:' . $this->registerId, 'amount' => '1'];
        $this->save([$row], status: 422, day: '2099-02-29');
        $this->save([['account_key' => 'cash:0', 'amount' => 100]], status: 422);
        $this->save([$row + ['amount_czk' => '2']], status: 422);
        $this->save([$row, $row], status: 422);
        $this->db->pdo()->prepare("INSERT INTO tax_evidence_closings (supplier_id, year, status, closing_balances) VALUES (?,2098,'final',?)")
            ->execute([$this->supplierId, '{"cash":5,"bank":3}']);
        self::assertSame(['bank' => 3, 'cash' => 5], $this->state()['prior_closing']);
        $this->save([$row], status: 409, day: '2097-12-01');
        $this->save([$row], status: 409, day: '2098-12-31');
        self::assertSame(0, $this->state()['revision']);
        $this->save([$row]);
    }

    public function testOpeningWithinMonthDoesNotChangeTaxableBaseOrVatFilings(): void
    {
        $sid = $this->supplierId;
        $this->cashDoc('in', 'sale', 1210, vat: ['base' => 1000, 'vat' => 210], date: '2025-01-03');
        $this->cashDoc('out', 'purchase', 121, vat: ['base' => 100, 'vat' => 21], date: '2025-01-20');
        $taxes = fn () => [
            array_intersect_key($this->container->get(DpfoReturnDataProvider::class)->gather($sid, 2025, [], 'actual'),
                array_flip(['s7_income', 's7_expenses', 's7_base'])),
            $this->container->get(DphPriznaniBuilder::class)->build($sid, 2025, 1)['xml'],
            $this->container->get(KontrolniHlaseniBuilder::class)->build($sid, 2025, 1)['xml'],
        ];
        $before = $taxes();
        self::assertEquals(1000, $before[0]['s7_income']);
        self::assertEquals(100, $before[0]['s7_expenses']);
        self::assertNotEmpty($before[1]);
        self::assertNotEmpty($before[2]);
        $this->save([['account_key' => 'cash:' . $this->registerId, 'amount' => '12345']], day: '2025-01-15');
        self::assertSame($before, $taxes());
    }

    public function testDraftShowsOnlyApplicableSuggestionsAndDoesNotMutateBalances(): void
    {
        $key = 'cash:' . $this->registerId;
        $this->save([['account_key' => $key, 'amount' => '800']], day: '2024-06-01');
        $this->cashDoc('in', 'sale', 200, date: '2024-12-31');
        $this->save([['account_key' => $key, 'amount' => '1500']], $this->state()['revision'], day: '2025-01-01');
        $r = $this->container->get(AnnualClosingAction::class)->get($this->request(), new Response(), ['year' => 2024]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        $closing = json_decode((string) $r->getBody(), true);
        self::assertSame([['field' => 'closing_balances', 'instrument' => 'cash', 'value' => 1000]], $closing['journal_suggestions']);
        self::assertArrayNotHasKey('cash', $closing['closing_balances']);
        $svc = $this->container->get(CashJournalOpeningService::class);
        self::assertSame([1500.0, 1500.0], array_column($svc->closingSuggestions($this->supplierId, 2025), 'value'));
    }
}
