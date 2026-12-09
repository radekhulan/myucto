<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Ai;

use MyInvoice\Repository\BankPostingRuleRepository;
use MyInvoice\Repository\BankPostingSuggestionRepository;
use MyInvoice\Service\Accounting\Bank\BankAnalyticAssigner;
use MyInvoice\Service\Accounting\Bank\BankPostingPreview;
use MyInvoice\Service\Accounting\Bank\BankRuleMatcher;
use MyInvoice\Service\Ai\AiAccountingScope;
use MyInvoice\Service\Ai\AiConfidence;
use MyInvoice\Service\Ai\AiJobService;
use MyInvoice\Service\Ai\AiKillSwitchService;
use MyInvoice\Service\Ai\AiPayloadSanitizer;
use MyInvoice\Service\Ai\AiSuggestionRepository;
use MyInvoice\Service\Ai\AiSuggestionService;
use MyInvoice\Service\Ai\AiWorker;
use MyInvoice\Service\Ai\AiDpaGate;
use MyInvoice\Service\Ai\BankSettlementCaseDetector;
use MyInvoice\Service\Ai\EmbeddingGatewayInterface;
use MyInvoice\Service\Ai\EmbeddingWriter;
use MyInvoice\Service\Ai\KnnSuggester;
use MyInvoice\Service\Ai\LlmClassifierInterface;
use MyInvoice\Service\Cron\CronPreflight;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * Brány AI klasifikace bankovních pohybů a diagnostika fronty (hodnocení AI vrstvy
 * 9. 12. 2026): AI se nesmí ptát na pohyby mimo vedené účetnictví ani na zúčtovací
 * případy, bankovní stranu určuje výpis, práh jistoty je jeden v raw jednotkách a fronta
 * nesmí hromadit joby firem s vypnutou AI.
 */
#[Group('integration')]
final class AiBankPipelineGatesTest extends BankPostingTestCase
{
    private FakeBankClassifier $classifier;
    private AiSuggestionService $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "UPDATE supplier SET ai_assist_enabled=1, ai_assist_scope='bank_tx,purchase_invoices',
                    ai_pseudo_salt=RANDOM_BYTES(32), accounting_activation_status='completed',
                    accounting_starts_on=?
              WHERE id=?"
        )->execute([self::YEAR . '-01-01', $this->supplierId]);
        $pdo->prepare('DELETE FROM ai_source_mutes WHERE supplier_id=?')->execute([$this->supplierId]);
        $pdo->prepare('DELETE FROM ai_daily_usage WHERE supplier_id=?')->execute([$this->supplierId]);
        $this->classifier = new FakeBankClassifier();
        $this->ai = $this->service($this->classifier);
    }

    private function service(LlmClassifierInterface $classifier): AiSuggestionService
    {
        $c = $this->container;
        return new AiSuggestionService(
            $this->db,
            $c->get(AiPayloadSanitizer::class),
            new UnavailableEmbeddings(),
            $c->get(KnnSuggester::class),
            $classifier,
            $c->get(BankPostingSuggestionRepository::class),
            $c->get(AiSuggestionRepository::class),
            $c->get(AiKillSwitchService::class),
            $c->get(AiJobService::class),
            $c->get(BankPostingRuleRepository::class),
            $c->get(BankRuleMatcher::class),
            $c->get(AiAccountingScope::class),
            $c->get(BankSettlementCaseDetector::class),
            $c->get(BankPostingPreview::class),
        );
    }

    private function jobCount(int $txId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM ai_jobs WHERE supplier_id=? AND entity_type='bank_transaction' AND entity_id=? AND job_type='classify_bank_tx'"
        );
        $stmt->execute([$this->supplierId, $txId]);
        return (int) $stmt->fetchColumn();
    }

    private function usedToday(): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(SUM(classification_count),0) FROM ai_daily_usage WHERE supplier_id=?');
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    public function testTransactionBeforeAccountingStartIsNeitherQueuedNorClassified(): void
    {
        $tx = $this->transaction($this->statement(), -500, ['posted_at' => (self::YEAR - 3) . '-05-10', 'description' => 'SYNTH STARY POHYB']);

        self::assertFalse($this->ai->enqueueBank($this->supplierId, $tx));
        self::assertSame(0, $this->jobCount($tx));

        $result = $this->ai->suggestBankNow($this->supplierId, $tx);
        self::assertSame(AiAccountingScope::BEFORE_START, $result['error'] ?? null);
        self::assertSame(0, $this->classifier->calls, 'Pohyb před začátkem účetnictví nesmí stát volání modelu.');
        self::assertSame(0, $this->usedToday(), 'Ani nesmí ubrat z denního limitu.');
    }

    public function testFirmWithoutAccountingIsNotClassified(): void
    {
        $pdo = $this->db->pdo();
        $tx = $this->transaction($this->statement(), -500, ['description' => 'SYNTH NEAKTIVNI']);
        $pdo->prepare("UPDATE supplier SET accounting_activation_status='none' WHERE id=?")->execute([$this->supplierId]);
        $pdo->prepare('DELETE FROM journal_entries WHERE supplier_id=?')->execute([$this->supplierId]);
        $ai = $this->service($this->classifier); // nová instance bez cache stavu firmy

        self::assertFalse($ai->enqueueBank($this->supplierId, $tx));
        self::assertSame(AiAccountingScope::NOT_ACTIVE, $ai->suggestBankNow($this->supplierId, $tx)['error'] ?? null);
        self::assertSame(0, $this->classifier->calls);
    }

    public function testExplicitQuestionIsAnsweredEvenBeforeAccountingStart(): void
    {
        $tx = $this->transaction($this->statement(), -500, ['posted_at' => (self::YEAR - 3) . '-05-10']);
        $this->classifier->next = ['debit' => '518', 'credit' => '221', 'raw' => 0.97];

        $result = $this->ai->suggestBankNow($this->supplierId, $tx, 'poplatek za vedení účtu');

        self::assertTrue($result['ok'] ?? false, json_encode($result) ?: '');
        self::assertSame(1, $this->classifier->calls);
    }

    public function testPaymentToCentralBankAccountIsSettlementCaseNotLlm(): void
    {
        $tx = $this->transaction($this->statement(), -3200, [
            'counterparty_account' => '7720-77628031', 'counterparty_bank' => '0710', 'description' => 'SYNTH ODVOD',
        ]);

        $result = $this->ai->suggestBankNow($this->supplierId, $tx);

        self::assertSame('settlement_case:institution', $result['error'] ?? null);
        self::assertSame(0, $this->classifier->calls);
        self::assertSame(0, $this->usedToday());
    }

    public function testPaymentToKnownVendorAccountIsSettlementCase(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, currency_default_id)
             VALUES (?, 'Synth dodavatel s.r.o.', 'Testovací 1', 'Praha', '11000', ?, ?)"
        )->execute([$this->supplierId, $this->czId, $this->currencyId]);
        $clientId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO client_bank_accounts (supplier_id, client_id, account_number, bank_code, account_key, bank_key, source_manual, is_active)
             VALUES (?, ?, '1000000005', '0100', '1000000005', '0100', 1, 1)"
        )->execute([$this->supplierId, $clientId]);
        $tx = $this->transaction($this->statement(), -1500, [
            'counterparty_account' => '0000001000000005', 'counterparty_bank' => '0100', 'description' => 'SYNTH FAKTURA',
        ]);

        self::assertSame('settlement_case:known_partner', $this->ai->suggestBankNow($this->supplierId, $tx)['error'] ?? null);
        self::assertSame(0, $this->classifier->calls);
    }

    public function testCounterpartyPostedToExpenseBeforeIsStillClassified(): void
    {
        $statement = $this->statement();
        $earlier = $this->transaction($statement, -900, ['counterparty_account' => '1000000005', 'counterparty_bank' => '0100']);
        $this->service->postManual($this->supplierId, $earlier, ['debit_account_code' => '518', 'credit_account_code' => '221'], $this->meta());
        $tx = $this->transaction($statement, -900, ['counterparty_account' => '1000000005', 'counterparty_bank' => '0100', 'description' => 'SYNTH NAJEM']);
        $this->classifier->next = ['debit' => '518', 'credit' => '221', 'raw' => 0.97];

        $result = $this->ai->suggestBankNow($this->supplierId, $tx);

        self::assertNotSame('settlement_case:history', $result['error'] ?? null, 'Historie na nákladový účet zúčtovací případ nedělá.');
        self::assertSame(1, $this->classifier->calls);
    }

    public function testBankSideComesFromStatementAndRawConfidenceIsStored(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO supplier_bank_accounts (supplier_id, label, account_number, bank_code, bank_code_norm, currency, account_canonical, kind, source, is_active, analytic_suffix)
             VALUES (?, '__test výpis', ?, ?, ?, 'CZK', ?, 'current', 'manual', 1, '100')
             ON DUPLICATE KEY UPDATE analytic_suffix = '100'"
        )->execute([$this->supplierId, self::ACCOUNT, self::BANK_CODE, self::BANK_CODE, self::ACCOUNT]);
        $this->container->get(BankAnalyticAssigner::class)->ensureChartAccount($this->supplierId, '100');
        $tx = $this->transaction($this->statement(), -250, ['description' => 'SYNTH POPLATEK']);
        // Model zvolí jinou bankovní analytiku, než je účet výpisu — rozhoduje výpis.
        $this->classifier->next = ['debit' => '518', 'credit' => '221', 'raw' => 0.96];

        $result = $this->ai->suggestBankNow($this->supplierId, $tx);

        self::assertTrue($result['ok'] ?? false, json_encode($result) ?: '');
        $row = $this->suggestionRepo->find($this->supplierId, (int) $result['suggestion']['id']);
        self::assertSame('221.100', $row['credit_account_code']);
        self::assertSame(0.96, $row['ai_raw_confidence']);
        self::assertSame(AiConfidence::stored(0.96), $row['confidence'], 'Škálovaná jistota drží AI pod prahy automatiky.');
        self::assertLessThanOrEqual(AiConfidence::STORED_CAP, $row['confidence']);
    }

    public function testLowRawConfidenceIsDroppedWithDiagnosticAndCostCounted(): void
    {
        $tx = $this->transaction($this->statement(), -250, ['description' => 'SYNTH NEJASNE']);
        $this->classifier->next = ['debit' => '518', 'credit' => '221', 'raw' => 0.45];

        $result = $this->ai->suggestBankNow($this->supplierId, $tx);

        self::assertSame('low_confidence:0.45', $result['error'] ?? null);
        $cost = $this->db->pdo()->prepare("SELECT COALESCE(SUM(cost_czk),0) FROM ai_metrics WHERE supplier_id=? AND source='llm'");
        $cost->execute([$this->supplierId]);
        self::assertGreaterThan(0.0, (float) $cost->fetchColumn(), 'Náklad se počítá i u odpovědi, která se neuložila.');
    }

    public function testEmbeddingJobIsNotQueuedForFirmWithAiDisabled(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET ai_assist_enabled=0 WHERE id=?')->execute([$this->supplierId]);
        $writer = $this->container->get(EmbeddingWriter::class);

        $writer->enqueueFromDecision($this->supplierId, 'bank_transaction', 999999901);

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM ai_jobs WHERE supplier_id=? AND job_type='embed_write' AND entity_id=999999901");
        $stmt->execute([$this->supplierId]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testCronPreflightIgnoresJobsOfFirmsWithAiDisabled(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("UPDATE ai_jobs SET status='done' WHERE status IN ('queued','running')");
        $pdo->prepare('UPDATE supplier SET ai_assist_enabled=0 WHERE id=?')->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO ai_jobs (supplier_id,job_type,entity_type,entity_id,available_at) VALUES (?,'embed_write','bank_transaction',999999902,NOW())")
            ->execute([$this->supplierId]);
        self::assertFalse(CronPreflight::hasAiWork($pdo), 'Job vypnuté firmy cron nebudí.');

        $pdo->prepare('UPDATE supplier SET ai_assist_enabled=1 WHERE id=?')->execute([$this->supplierId]);
        self::assertTrue(CronPreflight::hasAiWork($pdo));
    }

    public function testProviderNotConfiguredIsDeferredAndReleasedAfterSettingsSave(): void
    {
        $pdo = $this->db->pdo();
        $jobs = $this->container->get(AiJobService::class);
        $pdo->prepare("DELETE FROM ai_jobs WHERE supplier_id=?")->execute([$this->supplierId]);
        $jobs->enqueue($this->supplierId, 'embed_write', 'bank_transaction', 999999903);
        $failing = new class implements EmbeddingGatewayInterface {
            public function embed(int $supplierId, array $texts): array { return ['ok' => false, 'error' => 'provider_not_configured']; }
            public function isAvailable(int $supplierId): bool { return false; }
        };
        $stmt = $pdo->prepare("SELECT id FROM ai_jobs WHERE supplier_id=? AND entity_id=999999903");
        $stmt->execute([$this->supplierId]);
        $jobId = (int) $stmt->fetchColumn();
        $pdo->prepare("UPDATE ai_jobs SET status='running', attempts=1 WHERE id=?")->execute([$jobId]);

        $jobs->deferUntilProviderConfigured($jobId);
        $row = $pdo->query("SELECT status, attempts, last_error, available_at > NOW() deferred FROM ai_jobs WHERE id={$jobId}")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['status' => 'queued', 'attempts' => 0, 'last_error' => 'provider_not_configured', 'deferred' => 1],
            ['status' => $row['status'], 'attempts' => (int) $row['attempts'], 'last_error' => $row['last_error'], 'deferred' => (int) $row['deferred']]);

        $jobs->resumeAfterProviderConfigured($this->supplierId);
        self::assertSame(0, (int) $pdo->query("SELECT available_at > NOW() FROM ai_jobs WHERE id={$jobId}")->fetchColumn());
        $backfills = $pdo->prepare("SELECT COUNT(*) FROM ai_jobs WHERE supplier_id=? AND job_type='embed_backfill' AND status='queued'");
        $backfills->execute([$this->supplierId]);
        self::assertSame(2, (int) $backfills->fetchColumn(), 'Po uložení nastavení se znovu zařadí backfill obou rozsahů.');
        unset($failing);
    }

    public function testWorkerDefersProviderNotConfiguredAndKeepsDiagnosticInLastError(): void
    {
        $pdo = $this->db->pdo();
        $jobs = $this->container->get(AiJobService::class);
        $worker = $this->container->get(AiWorker::class);
        $job = function (int $entityId) use ($pdo, $jobs): array {
            $jobs->enqueue($this->supplierId, 'classify_bank_tx', 'bank_transaction', $entityId);
            $pdo->prepare("UPDATE ai_jobs SET status='running', attempts=1 WHERE supplier_id=? AND entity_id=?")
                ->execute([$this->supplierId, $entityId]);
            $stmt = $pdo->prepare('SELECT * FROM ai_jobs WHERE supplier_id=? AND entity_id=?');
            $stmt->execute([$this->supplierId, $entityId]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        };
        $row = fn (int $entityId): array => $pdo->query(
            "SELECT status,last_error FROM ai_jobs WHERE supplier_id={$this->supplierId} AND entity_id={$entityId}"
        )->fetch(PDO::FETCH_ASSOC);

        self::assertSame('skipped', $worker->settle($this->supplierId, $job(999999911), ['ok' => false, 'error' => 'provider_not_configured']));
        self::assertSame(['status' => 'queued', 'last_error' => 'provider_not_configured'], $row(999999911));

        self::assertSame('failed', $worker->settle($this->supplierId, $job(999999912), ['ok' => false, 'error' => 'invalid_accounts:518.100/221']));
        self::assertSame(['status' => 'failed', 'last_error' => 'invalid_accounts:518.100/221'], $row(999999912));

        self::assertSame('skipped', $worker->settle($this->supplierId, $job(999999913), ['ok' => false, 'error' => 'settlement_case:institution']));
        self::assertSame(['status' => 'skipped', 'last_error' => 'settlement_case:institution'], $row(999999913));
    }
}

/** Falešný klasifikátor: počítá volání a vrací připravenou odpověď. Externí API se nevolá. */
final class FakeBankClassifier implements LlmClassifierInterface
{
    public int $calls = 0;
    /** @var array<string,mixed> */
    public array $next = ['debit' => '518', 'credit' => '221', 'raw' => 0.97];

    public function classifyBankTransaction(int $supplierId, array $sanitizedTx, array $fewShot): array
    {
        $this->calls++;
        if (isset($this->next['error'])) {
            return ['ok' => false, 'error' => $this->next['error']];
        }
        $raw = (float) $this->next['raw'];
        return [
            'ok' => true, 'debit' => $this->next['debit'], 'credit' => $this->next['credit'],
            'operation_type' => 'fee', 'confidence' => AiConfidence::stored($raw), 'raw_confidence' => $raw,
            'reasoning' => 'syntetické zdůvodnění', 'model' => 'fake', 'provider' => 'fake',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
        ];
    }

    public function suggestPurchasePosting(int $supplierId, array $sanitizedPf, array $fewShot, array $tenantCategories): array
    {
        $this->calls++;
        $raw = (float) ($this->next['raw'] ?? 0.97);
        return [
            'ok' => true, 'debit' => (string) ($this->next['debit'] ?? '518'), 'expense_category_id' => null,
            'confidence' => AiConfidence::stored($raw), 'raw_confidence' => $raw,
            'reasoning' => 'syntetické zdůvodnění', 'model' => 'fake', 'provider' => 'fake',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
        ];
    }
}

final class UnavailableEmbeddings implements EmbeddingGatewayInterface
{
    public function embed(int $supplierId, array $texts): array
    {
        return ['ok' => false, 'error' => 'embedding_unavailable'];
    }

    public function isAvailable(int $supplierId): bool
    {
        return false;
    }
}
