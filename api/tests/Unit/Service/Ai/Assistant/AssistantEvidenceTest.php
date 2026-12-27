<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ai\Assistant;

use MyInvoice\Service\Ai\AccountingAssistantException;
use MyInvoice\Service\Ai\Assistant\AssistantContext;
use MyInvoice\Service\Ai\Assistant\AssistantDataSource;
use MyInvoice\Service\Ai\Assistant\AssistantEvidence;
use MyInvoice\Service\Ai\Assistant\AssistantProgress;
use PHPUnit\Framework\TestCase;

final class AssistantEvidenceTest extends TestCase
{
    private function source(array $tools): AssistantDataSource
    {
        return new class($tools) implements AssistantDataSource {
            public array $calls = [];
            public function __construct(private array $tools) {}
            public function catalog(): array
            {
                return array_map(static fn ($name) => ['name'=>$name], array_keys($this->tools));
            }
            public function call(string $name, array $arguments): array
            {
                $this->calls[] = [$name, $arguments];
                $payload = $this->tools[$name];
                if (is_callable($payload)) $payload = $payload($arguments);
                return ['ok'=>$payload !== null, 'text'=>json_encode($payload, JSON_THROW_ON_ERROR)];
            }
        };
    }

    public function testFullReportKeepsExactCurrenciesAndDoesNotInventValues(): void
    {
        $source = $this->source(['list_unpaid_invoices'=>static function (array $args): array {
            $page = $args['page'] ?? 1;
            $rows = [];
            foreach (range(200 * ($page - 1) + 1, min(438, 200 * $page)) as $id) {
                $rows[] = ['id'=>$id,'remaining_amount'=>$id === 1 ? '987654321012345.67' : '0.01',
                    'currency'=>($id % 2 ? 'CZK' : 'EUR'), 'secret'=>'should not appear'];
            }
            return ['data'=>[['invoices'=>$rows]],'meta'=>['total'=>438,'page'=>$page,'pages'=>3]];
        }]);
        $e = new AssistantEvidence($source);
        $r = $e->call('list_unpaid_invoices', ['client_id'=>6]);
        $data = json_decode($r['text'], true);
        self::assertSame(['CZK'=>'987654321012347.85', 'EUR'=>'2.19'], $data['totals_by_currency']);
        self::assertSame(20, $data['shown']);
        self::assertTrue($data['complete']);
        self::assertStringNotContainsString('secret', $r['text']);
        self::assertSame(['client_id'=>6,'page'=>3], $source->calls[2][1]);
        self::assertTrue($e->supportsAmounts('987 654 321 012 347,85 Kč a 2.19 EUR.'));
        self::assertFalse($e->supportsAmounts('987 654 321 012 347,85 EUR'));
        self::assertFalse($e->supportsAmounts('2,18 EUR'));
    }

    public function testDuplicatedPageOrFailedReadNeverBecomesTotal(): void
    {
        foreach ([null,1] as $duplicate) {
            $e = new AssistantEvidence($this->source(['list_unpaid_invoices'=>static function ($args) use ($duplicate) {
                $page = $args['page'] ?? 1;
                if ($page === 2 && !$duplicate) return null;
                return ['data'=>[['invoices'=>[['id'=>1,'currency'=>'EUR','remaining_amount'=>'20']]]],
                    'meta'=>['total'=>2,'page'=>$page,'pages'=>2]];
            }]));
            $data = json_decode($e->call('list_unpaid_invoices', [])['text'], true);
            self::assertNull($data['totals_by_currency']);
            self::assertTrue($e->partial);
            self::assertFalse($e->supportsAmounts('Celkem 20 EUR'));
        }
    }

    public function testBankRetainsOriginalCurrencyAndUsesRealPostingWhenPresent(): void
    {
        $bank = ['id'=>36,'posted_at'=>'2026-11-13','statement_id'=>5,'amount'=>'-23.42','currency'=>'EUR',
            'original_amount'=>'569.99','original_currency'=>'CZK'];
        foreach ([true,false] as $posted) {
            $source = $this->source(['get_bank_transaction'=>$bank + ['posting'=>$posted ? ['journal_entry_id'=>381] : null],
                'bank_transaction_posting_preview'=>['resolved'=>false, 'reason'=>'cross_currency']]);
            $e = new AssistantEvidence($source);
            $text = $e->prepare(['kind'=>'bank_transaction','id'=>36]);
            self::assertStringContainsString($posted ? '#381' : 'cross_currency', $text);
            self::assertCount($posted ? 1 : 2, $source->calls);
            self::assertSame('2026-11-13', $e->documentDate);
            self::assertTrue($e->supportsAmounts('−23,42 EUR a 569,99 Kč'));
            if ($posted) {
                $rendered = $e->renderReferences('Platba {{f1}} má zápis {{f5}} a částky {{f3}}, {{f4}}.');
                self::assertStringContainsString('Bankovní pohyb #36', $rendered);
                self::assertStringContainsString('[Zápis v deníku #381](/accounting/journal?entry_id=381)', $rendered);
                self::assertTrue($e->supportsAmounts($rendered));
            }
            self::assertTrue($e->sourceDocument);
        }
    }

    public function testSaldoDifferenceAndRestrictedScope(): void
    {
        $args = ['kind'=>'saldo','period_id'=>4,'account'=>'324','as_of'=>'2026-11-30'];
        $source = $this->source(['saldo'=>['as_of'=>'2026-11-30','accounts'=>[['account'=>['code'=>'324'],'matches'=>false,
            'gl_balance'=>'150000','open_items_total'=>'140000','difference'=>'10000']]],
            'list_saldo_settlements_residual_lines'=>['items'=>[['entry_id'=>381,'side'=>'credit','account_code'=>'324.1',
                'free_amount'=>'10000','entry_date'=>'2026-11-01']]],
            'unsettled_advances'=>['reconciliation'=>['account_code'=>'324','missing_rate_count'=>1,'balance'=>999]]]);
        $e = new AssistantEvidence($source);
        $e->prepare($args);
        self::assertTrue($e->supportsAmounts('Rozdíl 10 000 Kč.'));
        self::assertSame('[Rozdíl 10 000,00 CZK](/accounting/saldo?period_id=4&account=324&as_of=2026-11-30)', $e->renderReferences('{{f3}}'));
        self::assertNull($e->renderReferences('{{f999}}'));
        self::assertFalse($e->supportsAmounts('999 Kč'));
        self::assertContains('/accounting/journal?entry_id=381', array_column($e->facts, 'url'));
        $e = new AssistantEvidence($source);
        $e->prepare($args + ['partner_id'=>7]);
        self::assertFalse($e->supportsAmounts('Rozdíl 10 000 Kč.'));
        self::assertCount(4, $source->calls);
        $e = new AssistantEvidence(null);
        $e->prepare($args);
        self::assertTrue($e->missing);
        self::assertSame([], $e->facts);
    }

    public function testContextFollowUpAndSelection(): void
    {
        $context = AssistantContext::resolve(null, 'Proč nesedí saldo 324 k 30. 11. 2026?', '2027-01-03');
        self::assertSame('2026-11-30', $context['as_of']);
        $next = AssistantContext::resolve($context + ['period_id'=>42], 'A ke konci října?', '2027-01-03');
        self::assertSame('2026-10-31', $next['as_of']);
        self::assertArrayNotHasKey('period_id', $next);
        self::assertSame('324', $next['account']);
        $invoice = AssistantContext::resolve(['kind'=>'invoice','ids'=>[8,93]], 'Podívej se na druhý.', '2027-01-03');
        self::assertSame(93, $invoice['id']);
        self::assertTrue(AssistantContext::sourceBound($invoice));
        $this->expectException(AccountingAssistantException::class);
        AssistantContext::parse(['kind'=>'purchase_invoice','ids'=>range(1,11)]);
    }

    public function testMatchingRequiresAnUnambiguousNumberAndRespectsPaymentSources(): void
    {
        $number = '260801598';
        $row = ['id'=>35,'vendor_invoice_number'=>$number,'currency'=>'CZK','issue_date'=>'2026-11-06'];
        $source = $this->source([
            'list_purchase_invoices'=>['meta'=>['total'=>1], 'data'=>[['invoices'=>[$row]]]],
            'list_invoices'=>['meta'=>['total'=>1], 'data'=>[['invoices'=>[['id'=>5, 'varsymbol'=>$number]]]]],
            'get_purchase_invoice'=>$row + ['bank_payments'=>[['posted'=>false,'bank_transaction_id'=>36,
                'statement_id'=>5,'amount'=>'-23.42','currency'=>'EUR','original_amount'=>'569.99','original_currency'=>'CZK']],
                'cash_payments'=>[['journal_entry_id'=>69, 'amount'=>'100', 'currency'=>'CZK']]],
        ]);
        $e = new AssistantEvidence($source);
        self::assertNull($e->locateInvoice("V jakém stavu je faktura $number?"));
        self::assertCount(2, $e->facts);
        self::assertNotNull($e->clarification);
        $e = new AssistantEvidence($source);
        $context = $e->locateInvoice("Proč není uhrazená přijatá faktura $number z roku 2026?");
        self::assertSame(35, $context['id']);
        self::assertSame(2026, $source->calls[2][1]['year']);
        $text = $e->prepare($context);
        self::assertStringContainsString('Spárován bez zápisu', $text);
        self::assertContains('/accounting/journal?entry_id=69', array_column($e->facts, 'url'));
        self::assertContains('/bank/5?tx=36&detail=1', array_column($e->facts, 'url'));
        self::assertTrue($e->supportsAmounts('Původně 569,99 CZK a -23,42 EUR'));
    }

    public function testProgressBoundToBothCompanyAndUser(): void
    {
        $token = bin2hex(random_bytes(16));
        self::assertTrue(AssistantProgress::valid($token));
        self::assertFalse(AssistantProgress::valid('../test'));
        $p = new AssistantProgress(8, 9, $token);
        $p->update('reading_data');
        self::assertSame('reading_data', $p->read()['stage']);
        self::assertSame(0, (new AssistantProgress(9,9,$token))->read()['step']);
        self::assertSame(0, (new AssistantProgress(8,8,$token))->read()['step']);
    }
}
