<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use DateTimeImmutable;
use MyInvoice\Action\Document\ClientDocumentCollectionAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientDocumentCollectionRepository;
use MyInvoice\Security\EffectiveRole;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

#[Group('integration')]
final class ClientDocumentCollectionTest extends TestCase
{
    private Connection $db;
    private ClientDocumentCollectionRepository $collections;
    private ClientDocumentCollectionAction $action;
    private int $companyA;
    private int $companyB;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 3) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->collections = $container->get(ClientDocumentCollectionRepository::class);
        $this->action = $container->get(ClientDocumentCollectionAction::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();

        $insert = $pdo->prepare(
            "INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             VALUES (?, 'Testovací', 'Praha', '11000', (SELECT MIN(id) FROM countries), 'podklady@example.invalid',
                     (SELECT MIN(id) FROM currencies WHERE code = 'CZK'), (SELECT MIN(id) FROM vat_rates))",
        );
        $insert->execute(['Test podkladů A']);
        $this->companyA = (int) $pdo->lastInsertId();
        $insert->execute(['Test podkladů B']);
        $this->companyB = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
    }

    public function testQuarterlySchedulePreservesHistoricalChecklistAndDoesNotDuplicatePeriods(): void
    {
        $this->collections->saveSettings($this->companyA, true, 3, 10, ['Banka', 'Přijaté faktury'], false, new DateTimeImmutable('2026-04-04'));
        $first = $this->collections->periods($this->companyA, null)[0];
        self::assertSame(['2026-01-01', '2026-03-31', '2026-04-10'], [$first['period_start'], $first['period_end'], $first['due_date']]);

        $this->collections->saveSettings($this->companyA, true, 3, 12, ['Pokladna'], false, new DateTimeImmutable('2026-05-01'));
        $this->collections->createDue(new DateTimeImmutable('2026-07-01'));
        $this->collections->createDue(new DateTimeImmutable('2026-07-01'));
        $periods = $this->collections->periods($this->companyA, null);
        self::assertCount(2, $periods);
        self::assertSame(['2026-04-01', '2026-06-30', '2026-07-12'], [$periods[0]['period_start'], $periods[0]['period_end'], $periods[0]['due_date']]);
        self::assertSame(['Pokladna'], array_column($this->collections->period($this->companyA, $periods[0]['id'])['items'], 'label'));
        self::assertSame(['Banka', 'Přijaté faktury'], array_column($this->collections->period($this->companyA, $first['id'])['items'], 'label'));
        self::assertSame([], $this->collections->periods($this->companyB, null));
    }

    public function testClientHandoffReusesSubmissionAndRequiresOtherItems(): void
    {
        $this->collections->saveSettings($this->companyA, true, 1, 10, ['Faktury', 'Banka'], false, new DateTimeImmutable('2026-03-01'));
        $id = $this->collections->periods($this->companyA, null)[0]['id'];
        $args = ['id' => $id];
        $firstItem = $this->collections->period($this->companyA, $id)['items'][0]['id'];
        $secondItem = $this->collections->period($this->companyA, $id)['items'][1]['id'];
        $submission = $this->submission($this->companyA);
        $foreign = $this->submission($this->companyB);

        self::assertSame(404, $this->action->get($this->request($this->companyB), $this->response(), $args)->getStatusCode());
        self::assertSame(404, $this->action->setItem($this->request($this->companyA, ['submission_id' => $foreign]), $this->response(), $args + ['itemId' => $firstItem])->getStatusCode());
        self::assertSame(403, $this->action->setItem($this->request($this->companyA, ['submission_id' => $submission], 'read_only'), $this->response(), $args + ['itemId' => $firstItem])->getStatusCode());
        foreach ([1, 2] as $attempt) {
            $linked = $this->action->setItem($this->request($this->companyA, ['submission_id' => $submission]), $this->response(), $args + ['itemId' => $firstItem]);
            self::assertSame(200, $linked->getStatusCode());
            $period = json_decode((string) $linked->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$submission], array_column($period['items'][0]['uploads'], 'id'));
        }
        self::assertSame(409, $this->action->submit($this->request($this->companyA), $this->response(), $args)->getStatusCode());
        self::assertSame(409, $this->action->submit($this->request($this->companyA, ['no_documents' => true]), $this->response(), $args)->getStatusCode());
        self::assertSame(200, $this->action->setItem($this->request($this->companyA, ['state' => 'not_applicable']), $this->response(), $args + ['itemId' => $secondItem])->getStatusCode());
        self::assertSame(200, $this->action->submit($this->request($this->companyA), $this->response(), $args)->getStatusCode());
        self::assertSame(403, $this->action->review($this->request($this->companyA, ['received' => true]), $this->response(), $args)->getStatusCode());

        self::assertSame(1, $this->collections->counts([$this->companyA])[$this->companyA]['submitted']);
        self::assertSame(200, $this->action->review($this->request($this->companyA, ['received' => true], 'staff'), $this->response(), $args)->getStatusCode());
        self::assertSame(1, $this->collections->counts([$this->companyA])[$this->companyA]['received']);
        self::assertSame('received', $this->collections->period($this->companyA, $id)['state']);
    }

    public function testOptInRemindersStopWhenNoItemIsMissingAndNoDocumentsIsAnExplicitHandoff(): void
    {
        $today = new DateTimeImmutable('today');
        $this->collections->saveSettings($this->companyA, true, 1, 1, ['Faktury'], true, $today->modify('-1 month'));
        $this->collections->saveSettings($this->companyB, true, 1, 1, ['Faktury'], false, $today->modify('-1 month'));
        $id = $this->collections->periods($this->companyA, null)[0]['id'];
        $day = $today->format('Y-m-d');
        $cutoff = $today->modify('-7 days')->format('Y-m-d H:i:s');
        $candidates = $this->collections->reminderCandidates($day, $cutoff);

        self::assertContains($id, array_map('intval', array_column($candidates, 'id')));
        self::assertNotContains($this->companyB, array_map('intval', array_column($candidates, 'supplier_id')));
        self::assertTrue($this->collections->claimReminder($this->companyA, $id, $day, $cutoff));
        self::assertFalse($this->collections->claimReminder($this->companyA, $id, $day, $cutoff));

        $item = $this->collections->period($this->companyA, $id)['items'][0]['id'];
        self::assertSame(200, $this->action->setItem($this->request($this->companyA, ['state' => 'not_applicable']), $this->response(), ['id' => $id, 'itemId' => $item])->getStatusCode());
        $nextWeek = $today->modify('+8 days')->format('Y-m-d');
        self::assertNotContains($id, array_map('intval', array_column($this->collections->reminderCandidates($nextWeek, $nextWeek), 'id')));
        self::assertSame(200, $this->action->submit($this->request($this->companyA, ['no_documents' => true]), $this->response(), ['id' => $id])->getStatusCode());
        self::assertTrue($this->collections->period($this->companyA, $id)['no_documents']);
    }

    private function submission(int $supplierId): int
    {
        $pdo = $this->db->pdo();
        $hash = hash('sha256', random_bytes(20));
        $pdo->prepare(
            "INSERT INTO documents (supplier_id, title, original_name, filename, sha256, mime_type, size_bytes)
             VALUES (?, 'Test', 'test.pdf', 'test.pdf', ?, 'application/pdf', 30)",
        )->execute([$supplierId, $hash]);
        $documentId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO purchase_invoice_submissions (supplier_id, document_id, document_sha256) VALUES (?, ?, ?)')
            ->execute([$supplierId, $documentId, $hash]);
        return (int) $pdo->lastInsertId();
    }

    private function request(int $supplierId, array $body = [], string $role = 'client'): ServerRequestInterface
    {
        $permissions = match ($role) {
            'staff' => ['documents.requests' => 2],
            'read_only' => ['documents.submit' => 1],
            default => ['documents.submit' => 2],
        };
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/document-collections')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, $role, $role === 'staff' ? 'staff' : 'client', true, $permissions))
            ->withParsedBody($body);
    }

    private function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }
}
