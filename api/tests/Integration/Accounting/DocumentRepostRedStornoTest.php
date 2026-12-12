<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\JournalAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class DocumentRepostRedStornoTest extends BankPostingTestCase
{
    private function redPurchase(): array
    {
        $docId = $this->purchaseInvoice('SYN-RED-REPOST', $this->client('Syntetický dodavatel'), -1000.0, 'credit_note');
        $entryId = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $docId, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1000.0, 'is_red_storno' => true],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000.0, 'is_red_storno' => true],
        ], ['entry_date' => self::YEAR . '-06-10', 'user_id' => $this->userId]);
        return [$docId, $entryId];
    }

    private function request(string $method, array $lines = []): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, '/api/accounting/journal/repost')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(9, 'Test', 'staff', true, ['accounting' => 2]))
            ->withParsedBody(['lines' => $lines]);
    }

    private function correctedLines(): array
    {
        return [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 1000.0, 'is_red_storno' => true],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000.0, 'is_red_storno' => true],
        ];
    }

    public function testPlanPreservesRedStornoInOriginalLines(): void
    {
        [$docId] = $this->redPurchase();
        $response = $this->container->get(JournalAction::class)->repostPlan(
            $this->request('GET'), new Response(), ['source' => 'purchase-invoices', 'id' => (string) $docId],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $plan = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([true, true], array_column($plan['lines'], 'is_red_storno'));
    }

    public function testRepostPreservesNegativeAccountingAndForeignEffect(): void
    {
        [$docId, $entryId] = $this->redPurchase();
        $this->db->pdo()->prepare("UPDATE journal_entry_lines SET currency_code = 'EUR', fx_rate = 25, amount_foreign = 40 WHERE entry_id = ? AND side = 'credit'")->execute([$entryId]);
        $response = $this->container->get(JournalAction::class)->repost(
            $this->request('POST', $this->correctedLines()), new Response(), ['source' => 'purchase-invoices', 'id' => (string) $docId],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $lines = $this->journal->linesForEntry($entryId, $this->supplierId);
        self::assertSame([true, true], array_column($lines, 'is_red_storno'));
        $stmt = $this->db->pdo()->prepare('SELECT side, signed_amount, signed_amount_foreign FROM journal_entry_lines WHERE entry_id = ? ORDER BY line_no');
        $stmt->execute([$entryId]);
        $saved = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame(['debit', 'credit'], array_column($saved, 'side'));
        self::assertSame([-1000.0, -1000.0], array_map('floatval', array_column($saved, 'signed_amount')));
        self::assertSame(-40.0, (float) $saved[1]['signed_amount_foreign']);
    }

    public function testLockedPlanAllowsNeutralRedReclassification(): void
    {
        [$docId] = $this->redPurchase();
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?) ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)')
            ->execute([$this->supplierId, self::YEAR . '-06-30']);
        $response = $this->container->get(JournalAction::class)->repostPlan(
            $this->request('POST', $this->correctedLines()), new Response(), ['source' => 'purchase-invoices', 'id' => (string) $docId],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $plan = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('replace', $plan['strategy']);
        self::assertSame('tax_neutral_rewrite', $plan['reason_code']);
        self::assertNull($plan['tax_neutral_violation']);
        self::assertFalse($plan['date_shifted']);
    }

    public function testRepostRejectsNonBooleanStornoFlag(): void
    {
        [$docId] = $this->redPurchase();
        $lines = $this->correctedLines();
        $lines[0]['is_red_storno'] = 'false';
        $response = $this->container->get(JournalAction::class)->repost(
            $this->request('POST', $lines), new Response(), ['source' => 'purchase-invoices', 'id' => (string) $docId],
        );
        self::assertSame(422, $response->getStatusCode());
    }

    public function testRepostPlanRejectsExplicitPairsForACompositeDate(): void
    {
        [$docId] = $this->redPurchase();
        $lines = array_map(static fn (array $line): array => $line + ['pair_no' => 1], $this->correctedLines());
        $response = $this->container->get(JournalAction::class)->repostPlan(
            $this->request('POST', $lines), new Response(), ['source' => 'purchase-invoices', 'id' => (string) $docId],
        );
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('pair_in_composite_form', $body['error']['code']);
    }

    public function testBankRepostPreservesExplicitPairsAndMetadata(): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form, created_by) VALUES (?, ?, 'single', ?)"
        )->execute([$this->supplierId, self::YEAR . '-01-01', $this->userId]);
        $tx = $this->transaction($this->statement(), -200.0);
        $entryId = $this->posting->postDocument($this->supplierId, 'bank', $tx, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 200.0],
            ['account_code' => '221', 'side' => 'credit', 'amount' => 200.0],
        ], ['entry_date' => self::YEAR . '-06-15', 'user_id' => $this->userId]);
        $lines = [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 100, 'pair_no' => 1, 'cost_center' => 'Služby', 'line_text' => 'Poplatek'],
            ['account_code' => '221', 'side' => 'credit', 'amount' => 100, 'pair_no' => 2, 'cost_center' => 'Banka B'],
            ['account_code' => '501', 'side' => 'debit', 'amount' => 100, 'pair_no' => 2, 'cost_center' => 'Materiál'],
            ['account_code' => '221', 'side' => 'credit', 'amount' => 100, 'pair_no' => 1, 'cost_center' => 'Banka A'],
        ];
        $action = $this->container->get(JournalAction::class);
        $args = ['source' => 'bank-transactions', 'id' => (string) $tx];
        $original = $this->journal->find($entryId, $this->supplierId);
        $stale = $action->repost($this->request('POST', $lines)->withParsedBody([
            'lines' => $lines, 'expected_posting_entries' => [['id' => $entryId, 'row_version' => (int) $original['row_version'] + 1]],
        ]), new Response(), $args);
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        $response = $action->repost($this->request('POST', $lines), new Response(), $args);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $saved = $this->journal->linesForEntry($entryId, $this->supplierId);
        self::assertSame([1, 1, 2, 2], array_column($saved, 'pair_no'));
        self::assertSame(['Služby', 'Banka A', 'Materiál', 'Banka B'], array_column($saved, 'cost_center'));
        self::assertSame(['Poplatek', 'Poplatek'], array_slice(array_column($saved, 'line_text'), 0, 2));
    }
}
