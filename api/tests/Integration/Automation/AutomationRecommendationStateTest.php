<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Automation;

use MyInvoice\Service\Automation\AutomationFeedService;
use MyInvoice\Service\Automation\AutomationRecommendationApplier;
use MyInvoice\Service\Automation\AutomationRecommendationCache;
use MyInvoice\Service\Automation\AutomationRecommendationService;
use MyInvoice\Service\Automation\BankRuleOrigin;
use MyInvoice\Service\Automation\FeedQuery;
use MyInvoice\Service\Automation\SafeAutoModeService;
use MyInvoice\Service\Automation\UnevaluatedBankMovements;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('automation')]
final class AutomationRecommendationStateTest extends BankPostingTestCase
{
    public function testWeakEvidenceIsNotOffered(): void
    {
        $statement = $this->statement();
        foreach ([740, 760] as $amount) {
            $id = $this->transaction($statement, -$amount, [
                'counterparty_account' => '1000000021', 'counterparty_bank' => '0100',
                'counterparty_name' => '__TEST Slabý vzor', 'description' => '__TEST slabý vzor',
            ]);
            $this->postPredpis('bank', $id, '518', '221', $amount);
        }
        self::assertSame([], $this->bankIdeas(), 'Dva výskyty jsou slabá opora, doporučení se nenabízí.');
    }

    public function testFragmentsWithSameAccountsMergeIntoOnePayrollGroup(): void
    {
        $statement = $this->statement();
        foreach (['1000000039', '1000000047', '1000000055'] as $account) {
            foreach ([20000, 21000, 22000] as $amount) {
                $id = $this->transaction($statement, -$amount, [
                    'counterparty_account' => $account, 'counterparty_bank' => '0100',
                    'counterparty_name' => '__TEST Zaměstnanec ' . $account, 'description' => 'VYPLATA MZDY ' . $account,
                ]);
                $this->postPredpis('bank', $id, '331', '221', $amount);
            }
        }
        $ideas = $this->bankIdeas();
        self::assertCount(1, $ideas, 'Tři návrhy se stejnými účty se sloučí do jedné karty.');
        $group = $ideas[0];
        self::assertStringStartsWith('bank_rule_group:', $group['id']);
        self::assertSame('payroll', $group['group']['kind']);
        self::assertCount(3, $group['group']['members']);
        self::assertSame(9, $group['occurrence_count']);
        self::assertSame('vyplata', $group['rule_payload']['message_contains'], 'Společný text bez jmen potvrzený zpětným testem dá jediné pravidlo.');

        $cache = $this->container->get(AutomationRecommendationCache::class);
        $cache->rebuildSupplier($this->supplierId, null, 5, true);
        $applier = $this->container->get(AutomationRecommendationApplier::class);
        $before = $this->ruleCount();
        $result = $applier->apply($this->supplierId, $this->userId, [$group['id']], [$group['id'] => ['mode' => 'members']]);
        self::assertSame(3, $result['created']);
        self::assertSame($before + 3, $this->ruleCount());
        $origins = $this->container->get(BankRuleOrigin::class)->forRules($this->supplierId, $result['rule_ids']);
        self::assertSame(['recommendation'], array_values(array_unique($origins)));
        self::assertSame([], $this->cached(), 'Použité doporučení zmizí ze seznamu hned.');
    }

    public function testDismissedAndSnoozedRecommendationsSurviveRebuildAndCanBeRestored(): void
    {
        $id = $this->repeatedService('1000000063');
        $cache = $this->container->get(AutomationRecommendationCache::class);
        $cache->rebuildSupplier($this->supplierId, null, 5, true);
        $recommendation = $this->cached()[0]['id'];
        self::assertGreaterThan(0, $id);

        $applier = $this->container->get(AutomationRecommendationApplier::class);
        self::assertSame(1, $applier->dismiss($this->supplierId, $this->userId, [$recommendation], 'dismissed', null));
        $cache->rebuildSupplier($this->supplierId, null, 5, true);
        self::assertSame([], $this->cached(), 'Denní přepočet nevrátí zamítnuté doporučení.');
        $dismissed = $cache->recommendations(0, true, ['suppliers' => [$this->supplierId], 'type' => 'bank_rule', 'state' => 'dismissed']);
        self::assertSame([$recommendation], array_column($dismissed['items'], 'id'));
        self::assertSame(1, $dismissed['state_counts']['dismissed']);

        $applier->dismiss($this->supplierId, $this->userId, [$recommendation], 'snoozed', '2000-01-01');
        self::assertSame([$recommendation], array_column($this->cached(), 'id'), 'Odložení s uplynulým datem samo vyprší.');
        $applier->dismiss($this->supplierId, $this->userId, [$recommendation], 'snoozed', '2999-01-01');
        self::assertSame([], $this->cached());

        self::assertSame(1, $applier->restore($this->supplierId, [$recommendation]));
        self::assertSame([$recommendation], array_column($this->cached(), 'id'));
    }

    public function testUnevaluatedMovementsAreCountedInChecklistAndEvaluated(): void
    {
        $movements = $this->container->get(UnevaluatedBankMovements::class);
        $before = $movements->countBySupplier([$this->supplierId])[$this->supplierId]['count'];
        $statement = $this->statement();
        $this->transaction($statement, -321.0, [
            'counterparty_account' => '1000000071', 'counterparty_bank' => '0100',
            'counterparty_name' => '__TEST Bez návrhu', 'description' => '__TEST bez návrhu',
        ]);
        self::assertSame($before + 1, $movements->countBySupplier([$this->supplierId])[$this->supplierId]['count']);

        $checklist = $this->container->get(AutomationFeedService::class)
            ->checklist($this->userId, true, $this->supplierId, 'month_end', null, null);
        $items = array_column($checklist['items'], null, 'key');
        self::assertFalse($items['unevaluated_bank']['ok']);
        self::assertSame($before + 1, $items['unevaluated_bank']['count']);
        self::assertFalse($items['queue_empty_for_month']['ok'], 'Nevyhodnocené pohyby nejsou prázdná fronta.');

        $this->ruleRepo->insert($this->supplierId, [
            'name' => '__TEST Vyhodnocení', 'direction' => 'outgoing', 'is_active' => true,
            'counterparty_account' => '1000000071', 'counterparty_bank' => '0100', 'counterparty_prefix' => null,
            'variable_symbol' => null, 'message_contains' => null, 'amount_min' => null, 'amount_max' => null,
            'debit_account_code' => '518', 'credit_account_code' => '221', 'priority' => 100,
            'applies_currency' => 'CZK', 'mode' => 'auto',
        ], $this->userId);
        $report = $movements->evaluate($this->supplierId, $this->userId);
        self::assertGreaterThanOrEqual(1, $report['suggested']);
        self::assertSame(0, $report['posted'], 'Vyhodnocení pravidlem jen navrhuje, automaticky nezaúčtuje.');
        self::assertSame($before, $movements->countBySupplier([$this->supplierId])[$this->supplierId]['count']);
    }

    public function testUnevaluatedMatchedPaymentRequiresApprovalEvenWithAutomaticPostingEnabled(): void
    {
        $client = $this->client('__TEST Vyhodnocení úhrady');
        $invoice = $this->saleInvoice('FV-2099-EVALUATE', $client, 879.00);
        $this->postPredpis('invoice', $invoice, '311', '602', 879.00);
        $tx = $this->transaction($this->statement(), 879.00, ['match_status' => 'auto_exact', 'matched_invoice_id' => $invoice]);
        $this->invoicePayment($invoice, $tx, 879.00);

        $movements = $this->container->get(UnevaluatedBankMovements::class);
        $movements->evaluate($this->supplierId, $this->userId);
        self::assertSame(0, $this->entryCountForTx($tx));
        $suggestion = $this->suggestionRepo->pendingForTx($this->supplierId, $tx);
        self::assertSame('payment_match', $suggestion['source'] ?? null);
        self::assertSame('pending', $suggestion['status']);

        $movements->evaluate($this->supplierId, $this->userId, true);
        self::assertSame(0, $this->entryCountForTx($tx), 'Výslovná automatika zpracuje jen pohyby bez uloženého návrhu.');
        $entryId = $this->service->approveSuggestion($this->supplierId, (int) $suggestion['id'], ['user_id' => $this->userId]);
        self::assertSame(1, $this->entryCountForTx($tx));
        self::assertArrayHasKey('311', $this->linesByAccountCode($entryId));
    }

    public function testExplicitAutoEvaluationHonoursMatchedPaymentPolicy(): void
    {
        $client = $this->client('__TEST Potvrzené zaúčtování úhrady');
        $statement = $this->statement();
        $matched = function (string $number, float $amount) use ($client, $statement): int {
            $invoice = $this->saleInvoice($number, $client, $amount);
            $this->postPredpis('invoice', $invoice, '311', '602', $amount);
            $tx = $this->transaction($statement, $amount, ['match_status' => 'auto_exact', 'matched_invoice_id' => $invoice]);
            $this->invoicePayment($invoice, $tx, $amount);
            return $tx;
        };

        $auto = $matched('FV2099-AUTO', 748.00);
        $movements = $this->container->get(UnevaluatedBankMovements::class);
        $movements->evaluate($this->supplierId, $this->userId, true);
        self::assertSame(1, $this->entryCountForTx($auto));

        $suggest = $matched('FV2099-NAVRH', 728.00);
        $this->db->pdo()->prepare("UPDATE auto_posting_policy SET level = 'suggest' WHERE supplier_id = ? AND operation_type = 'bank.payment.matched'")
            ->execute([$this->supplierId]);
        $movements->evaluate($this->supplierId, $this->userId, true);
        self::assertSame(1, $this->entryCountForTx($auto));
        self::assertSame(0, $this->entryCountForTx($suggest));
        self::assertSame('payment_match', $this->suggestionRepo->pendingForTx($this->supplierId, $suggest)['source'] ?? null);
    }

    public function testRuleOriginIsReadFromAuditLog(): void
    {
        $origins = $this->container->get(BankRuleOrigin::class);
        $rule = fn (string $name): int => $this->ruleRepo->insert($this->supplierId, [
            'name' => $name, 'direction' => 'outgoing', 'is_active' => true,
            'counterparty_account' => null, 'counterparty_bank' => null, 'counterparty_prefix' => null,
            'variable_symbol' => null, 'message_contains' => strtolower($name), 'amount_min' => null, 'amount_max' => null,
            'debit_account_code' => '518', 'credit_account_code' => '221', 'priority' => 100,
            'applies_currency' => 'CZK', 'mode' => 'suggest',
        ], $this->userId);
        $before = $origins->maxRuleId($this->supplierId);
        $wizard = $rule('__TEST pruvodce');
        self::assertSame([$wizard], $origins->logCreatedSince($this->supplierId, $before, $this->userId, 'wizard'));
        $learned = $rule('__TEST uceni');
        $this->db->pdo()->prepare("INSERT INTO activity_log (supplier_id,user_id,action,entity_type,entity_id,payload) VALUES (?,NULL,'bank_rule.mined','bank_posting_rule',?,?)")
            ->execute([$this->supplierId, $learned, '{"source":"corrections"}']);
        $fromTx = $rule('__TEST pohyb');
        $this->db->pdo()->prepare("INSERT INTO activity_log (supplier_id,user_id,action,entity_type,entity_id,payload) VALUES (?,?,'bank_rule.created','bank_posting_rule',?,?)")
            ->execute([$this->supplierId, $this->userId, $fromTx, '{"name":"x","source_transaction_id":5}']);
        $unknown = $rule('__TEST neznamy');

        self::assertSame(
            [$wizard => 'wizard', $learned => 'learning', $fromTx => 'transaction'],
            $origins->forRules($this->supplierId, [$wizard, $learned, $fromTx, $unknown]),
        );
    }

    public function testSafeFeeRuleSwitchesToAutoOnlyWhenPolicyAllows(): void
    {
        $ruleId = $this->ruleRepo->insert($this->supplierId, [
            'name' => '__TEST Poplatek', 'direction' => 'outgoing', 'is_active' => true,
            'counterparty_account' => null, 'counterparty_bank' => null, 'counterparty_prefix' => null,
            'variable_symbol' => null, 'message_contains' => '__test poplatek', 'amount_min' => null, 'amount_max' => null,
            'debit_account_code' => '568', 'credit_account_code' => '221', 'priority' => 100,
            'applies_currency' => 'CZK', 'mode' => 'suggest',
        ], $this->userId);
        $this->db->pdo()->prepare('UPDATE bank_posting_rules SET hit_count=5 WHERE id=?')->execute([$ruleId]);
        $policy = $this->db->pdo()->prepare('INSERT INTO auto_posting_policy (supplier_id,operation_type,level) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE level=VALUES(level)');
        $policy->execute([$this->supplierId, 'bank.fee', 'suggest']);
        $safeAuto = $this->container->get(SafeAutoModeService::class);

        $candidate = array_column($safeAuto->candidates($this->supplierId), null, 'rule_id')[$ruleId];
        self::assertSame('bank.fee', $candidate['category']);
        self::assertFalse($candidate['can_enable'], 'Politika firmy má přednost, automatiku nepovolí.');
        try {
            $safeAuto->enable($this->supplierId, $ruleId, $this->userId);
            self::fail('Bez povolené automatiky v politice se pravidlo nepřepne.');
        } catch (\DomainException $e) {
            self::assertSame('policy_not_auto', $e->getMessage());
        }

        $policy->execute([$this->supplierId, 'bank.fee', 'auto']);
        self::assertSame(['rule_id' => $ruleId, 'category' => 'bank.fee'], $safeAuto->enable($this->supplierId, $ruleId, $this->userId));
        $rule = $this->ruleRepo->find($this->supplierId, $ruleId);
        self::assertSame('auto', $rule['mode']);
        self::assertSame('bank.fee', $rule['operation_type']);
        self::assertNotContains($ruleId, array_column($safeAuto->candidates($this->supplierId), 'rule_id'));
    }

    public function testNeedsInputIsGroupedAndFilteredByReason(): void
    {
        $this->ruleRepo->insert($this->supplierId, [
            'name' => '__TEST Vypnuté', 'direction' => 'outgoing', 'is_active' => false,
            'counterparty_account' => null, 'counterparty_bank' => null, 'counterparty_prefix' => null,
            'variable_symbol' => null, 'message_contains' => '__test vypnute', 'amount_min' => null, 'amount_max' => null,
            'debit_account_code' => '518', 'credit_account_code' => '221', 'priority' => 100,
            'applies_currency' => 'CZK', 'mode' => 'suggest',
        ], $this->userId);
        $feed = $this->container->get(AutomationFeedService::class);
        $all = $feed->feed($this->userId, true, new FeedQuery('needs_input', [$this->supplierId], perPage: 200));
        self::assertSame(array_sum($all['reason_counts']), $all['total']);
        foreach ($all['reason_counts'] as $reason => $count) {
            $filtered = $feed->feed($this->userId, true, new FeedQuery('needs_input', [$this->supplierId], perPage: 200, reason: $reason));
            self::assertSame($count, $filtered['total'], "Filtr důvodu {$reason} vrátí právě jeho položky.");
            self::assertSame($all['reason_counts'], $filtered['reason_counts'], 'Počty skupin nezávisí na vybraném důvodu.');
        }
        self::assertSame(0, $feed->feed($this->userId, true, new FeedQuery('needs_input', [$this->supplierId], reason: 'no_such_reason'))['total']);
    }

    private function repeatedService(string $account): int
    {
        $statement = $this->statement();
        $id = 0;
        foreach ([740, 750, 760] as $amount) {
            $id = $this->transaction($statement, -$amount, [
                'counterparty_account' => $account, 'counterparty_bank' => '0100',
                'counterparty_name' => '__TEST Služba ' . $account, 'description' => '__TEST služba',
            ]);
            $this->postPredpis('bank', $id, '518', '221', $amount);
        }
        return $id;
    }

    /** @return list<array<string,mixed>> */
    private function bankIdeas(): array
    {
        return array_values(array_filter(
            $this->container->get(AutomationRecommendationService::class)->snapshotForSupplier($this->supplierId)['items'],
            static fn (array $item): bool => $item['type'] === 'bank_rule',
        ));
    }

    /** @return list<array<string,mixed>> */
    private function cached(): array
    {
        return $this->container->get(AutomationRecommendationCache::class)
            ->recommendations(0, true, ['suppliers' => [$this->supplierId], 'type' => 'bank_rule'])['items'];
    }

    private function ruleCount(): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM bank_posting_rules WHERE supplier_id=?');
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }
}
