<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Ai;

use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Ai\Assistant\AssistantRuleDiagnostics;
use MyInvoice\Service\Automation\UnevaluatedBankMovements;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AssistantRuleDiagnosticsTest extends BankPostingTestCase
{
    public function testBankCheckReadsOnlyCurrentCompanyAndStartsNoEvaluation(): void
    {
        $other = $this->createIsolatedSupplier($this->db->pdo(), $this->supplierId);
        $this->periods->create($other, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $movements = $this->container->get(UnevaluatedBankMovements::class);
        $before = $movements->countBySupplier([$this->supplierId])[$this->supplierId]['count'];
        $this->transaction($this->statement(), 100.0);
        $this->transaction($this->statement(supplierId: $other), 100.0);
        $this->transaction($this->statement(supplierId: $other), 200.0);

        $readCounts = $this->db->pdo()->prepare('SELECT
            (SELECT COUNT(*) FROM import_jobs WHERE supplier_id = ? AND source = ?) AS jobs,
            (SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND source_type = ?) AS entries,
            (SELECT COUNT(*) FROM bank_posting_suggestions WHERE supplier_id = ?) AS suggestions');
        $args = [$this->supplierId, 'automation_recommendations', $this->supplierId, 'bank', $this->supplierId];
        $readCounts->execute($args);
        $beforeRows = $readCounts->fetch();
        $catalog = $this->container->get(AssistantRuleDiagnostics::class)->catalogForRequest($this->sessionRequest());
        $verification = $catalog->search('Co udělá Vyhodnotit?')[0]['verification'];
        $readCounts->execute($args);

        self::assertTrue($verification['available']);
        self::assertSame($before + 1, $verification['candidate_count']);
        self::assertTrue($verification['checks'][2]['passed']);
        self::assertSame($beforeRows, $readCounts->fetch());
    }

    public function testInsufficientScopesAndMissingWebSessionDoNotRevealFirmState(): void
    {
        $service = $this->container->get(AssistantRuleDiagnostics::class);
        $request = $this->sessionRequest()
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Čtenář dokumentů', 'staff', true, ['documents' => 1]));
        $catalog = $service->catalogForRequest($request);

        $automation = $catalog->search('Vyhodnotit')[0]['verification'];
        self::assertFalse($automation['available']);
        self::assertArrayNotHasKey('candidate_count', $automation);
        $cash = $catalog->search('AI účtenky')[0]['verification'];
        self::assertSame([false, false], array_column($cash['checks'], 'passed'));

        $withoutSession = $service->catalogForRequest($this->sessionRequest()->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer'));
        self::assertArrayNotHasKey('verification', $withoutSession->search('Vyhodnotit')[0]);
    }

    private function sessionRequest(): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/ai/assistant')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId);
    }
}
