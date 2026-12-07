<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollAgreementTemplateAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Payroll\PayrollPersonCreateService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\PayrollTestContainer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PayrollAgreementTemplateApiTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PayrollAgreementTemplateAction $action;
    private PayrollPersonCreateService $people;
    private int $supplierId;
    private int $otherSupplierId;
    private int $userId;

    protected function setUp(): void
    {
        $container = PayrollTestContainer::build();
        $this->db = $container->get(Connection::class);
        $this->action = $container->get(PayrollAgreementTemplateAction::class);
        $this->people = $container->get(PayrollPersonCreateService::class);
        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        if ($sourceSupplierId === 0 || $this->userId === 0) {
            self::markTestSkipped('Chybí výchozí dodavatel nebo uživatel.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id IN (?, ?)')
            ->execute([$this->supplierId, $this->otherSupplierId]);
        $pdo->prepare('INSERT INTO payroll_offices (supplier_id, code, name, is_active) VALUES (?, ?, ?, 1)')
            ->execute([$this->supplierId, 'HLAVNI', 'Hlavní účtárna']);
        $pdo->prepare('INSERT INTO payroll_employer_settings (supplier_id, default_office_id) VALUES (?, ?)')
            ->execute([$this->supplierId, (int) $pdo->lastInsertId()]);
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

    public function testCatalogIsIsolatedVersionedAndKeepsInactiveTemplates(): void
    {
        $payload = $this->hourlyTemplate();
        $created = $this->action->create($this->request('POST', $this->supplierId, $payload), new Response());
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $template = $this->json($created)['template'];
        $args = ['id' => (string) $template['id']];
        self::assertSame(1, $template['row_version']);
        self::assertSame('Večerní sklad', $template['name']);
        self::assertSame(35005, $template['hourly_rate_minor']);
        self::assertSame('12.50', $template['weekly_hours']);
        self::assertTrue($template['active']);

        $sameCompany = $this->action->create($this->request('POST', $this->supplierId, $payload), new Response());
        self::assertSame(409, $sameCompany->getStatusCode());
        self::assertSame('agreement_template_name_conflict', $this->json($sameCompany)['error']['code']);
        $otherList = $this->action->list($this->request('GET', $this->otherSupplierId), new Response());
        self::assertSame([], $this->json($otherList)['templates']);
        $otherCompany = $this->action->create($this->request('POST', $this->otherSupplierId, $payload), new Response());
        self::assertSame(201, $otherCompany->getStatusCode());

        $changes = array_replace($payload, ['hourly_rate_minor' => 42000, 'active' => false, 'row_version' => 1]);
        $crossTenant = $this->action->update($this->request('PUT', $this->otherSupplierId, $changes), new Response(), $args);
        self::assertSame(404, $crossTenant->getStatusCode());
        $updated = $this->action->update($this->request('PUT', $this->supplierId, $changes), new Response(), $args);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
        self::assertSame(2, $this->json($updated)['template']['row_version']);
        $stale = $this->action->update($this->request('PUT', $this->supplierId, $changes), new Response(), $args);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame(2, $this->json($stale)['error']['current_row_version']);
        $list = $this->action->list($this->request('GET', $this->supplierId, editable: false), new Response());
        $items = $this->json($list)['templates'];
        self::assertCount(1, $items);
        self::assertFalse($items[0]['active']);
        self::assertSame(42000, $items[0]['hourly_rate_minor']);

        $delete = $this->request('DELETE', $this->supplierId)->withQueryParams(['row_version' => '1']);
        self::assertSame(409, $this->action->delete($delete, new Response(), $args)->getStatusCode());
        $foreignDelete = $this->request('DELETE', $this->otherSupplierId)->withQueryParams(['row_version' => '2']);
        self::assertSame(404, $this->action->delete($foreignDelete, new Response(), $args)->getStatusCode());
        $delete = $delete->withQueryParams(['row_version' => '2']);
        self::assertSame(204, $this->action->delete($delete, new Response(), $args)->getStatusCode());
        self::assertSame([], $this->json($this->action->list($this->request('GET', $this->supplierId), new Response()))['templates']);

        $activity = $this->db->pdo()->prepare('SELECT action FROM activity_log WHERE supplier_id = ? AND entity_type = ? AND entity_id = ? ORDER BY id');
        $activity->execute([$this->supplierId, 'payroll_agreement_template', $template['id']]);
        self::assertSame(['payroll.agreement_template.created', 'payroll.agreement_template.updated', 'payroll.agreement_template.deleted'], $activity->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testCatalogChecksPermissionsAndValidatesRemuneration(): void
    {
        $payload = $this->hourlyTemplate();
        $readOnly = $this->action->create($this->request('POST', $this->supplierId, $payload, editable: false), new Response());
        self::assertSame(403, $readOnly->getStatusCode());
        $token = $this->request('GET', $this->supplierId)->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertSame(403, $this->action->list($token, new Response())->getStatusCode());
        foreach ([['hourly_rate_minor' => 0], ['monthly_gross_minor' => 1200], ['relation_type' => 'employment'], ['weekly_hours' => '169'], ['active' => 'true']] as $invalid) {
            $request = $this->request('POST', $this->supplierId, array_replace($payload, $invalid));
            self::assertSame(422, $this->action->create($request, new Response())->getStatusCode());
        }
        $monthly = $this->action->create($this->request('POST', $this->supplierId, array_replace($payload, [
            'relation_type' => 'dpc', 'remuneration_type' => 'monthly', 'hourly_rate_minor' => null,
            'monthly_gross_minor' => 120005,
        ])), new Response());
        self::assertSame(201, $monthly->getStatusCode(), (string) $monthly->getBody());
        self::assertSame(120005, $this->json($monthly)['template']['monthly_gross_minor']);
    }

    public function testTermsCopiedFromCatalogAreIndependentOfLaterChanges(): void
    {
        $payload = $this->hourlyTemplate();
        $created = $this->action->create($this->request('POST', $this->supplierId, $payload), new Response());
        $template = $this->json($created)['template'];
        $person = $this->people->create($this->supplierId, [
            'full_name' => 'Syntetická Osoba',
            'relation_type' => $template['relation_type'],
            'planned_start_on' => '2026-11-01',
            'remuneration_type' => $template['remuneration_type'],
            'hourly_rate_minor' => $template['hourly_rate_minor'],
            'weekly_hours' => $template['weekly_hours'],
            'work_place' => $template['work_place'],
            'regular_workplace' => $template['regular_workplace'],
            'remuneration_basis_kind' => 'agreement',
            'remuneration_basis' => 'Syntetická dohoda č. 1',
        ], $this->userId, null, null);
        $terms = $person['employments'][0]['terms'][0];
        self::assertSame(35005, $terms['hourly_rate_minor']);
        self::assertSame('agreement', $terms['remuneration_basis_kind']);
        self::assertSame('Testovací pracoviště', $terms['work_place']);
        $args = ['id' => (string) $template['id']];
        $changes = array_replace($payload, ['hourly_rate_minor' => 45000, 'active' => true, 'row_version' => 1]);
        $updated = $this->action->update($this->request('PUT', $this->supplierId, $changes), new Response(), $args);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
        self::assertSame(204, $this->action->delete($this->request('DELETE', $this->supplierId)->withQueryParams(['row_version' => '2']), new Response(), $args)->getStatusCode());
        $stmt = $this->db->pdo()->prepare('SELECT hourly_rate_minor FROM payroll_employment_terms WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$this->supplierId, $terms['id']]);
        self::assertSame(35005, (int) $stmt->fetchColumn());
    }

    /** @param array<string,mixed>|null $body */
    private function request(string $method, int $supplierId, ?array $body = null, bool $editable = true): ServerRequestInterface
    {
        $permissions = ['payroll' => AccessLevel::READ->value];
        if ($editable) {
            $permissions['payroll.employment.write'] = AccessLevel::WRITE->value;
        }
        return (new ServerRequestFactory())->createServerRequest($method, '/api/payroll/agreement-templates')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'readonly'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', new EffectiveRole(42, 'Mzdový test', 'staff', true, $permissions))
            ->withParsedBody($body);
    }

    /** @return array<string,mixed> */
    private function hourlyTemplate(): array
    {
        return [
            'name' => ' Večerní sklad ', 'relation_type' => 'dpp', 'remuneration_type' => 'hourly',
            'hourly_rate_minor' => 35005, 'weekly_hours' => '12.5', 'work_place' => 'Testovací pracoviště',
            'regular_workplace' => 'Testovací provozovna',
        ];
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
