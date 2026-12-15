<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Action\Client\GetClientAction;
use MyInvoice\Action\Client\UpdateClientAction;
use MyInvoice\Action\Nonprofit\MembershipReminderAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Repository\Nonprofit\Membership\MembershipListRepository;
use MyInvoice\Repository\Nonprofit\Membership\MembershipRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\RecipientResolver;
use MyInvoice\Service\Nonprofit\Membership\MembershipListFilter;
use MyInvoice\Service\Nonprofit\Membership\MembershipReminderService;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use MyInvoice\Service\Validation;
use MyInvoice\Tests\Support\MembershipBatchReviewFixture;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/** Kontakt člena (e-mail, karta bez adresy) a upomínky neuhrazených členských předpisů. */
final class MembershipReminderTest extends MembershipBatchReviewFixture
{
    private const TODAY = '2026-06-01';

    private Mailer $mailer;
    private ReminderCapturingTransport $transport;
    private MembershipRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new MembershipRepository($this->db);
        $config = new Config(['app' => ['name' => 'MyÚčto.cz'], 'smtp' => ['from_email' => 'sender@example.test', 'from_name' => 'Synthetic', 'rate_limit' => ['enabled' => false, 'drain_on_cli' => false]]]);
        $this->mailer = new Mailer($config, new NullLogger(), $this->db, new EmailTemplateRepository($this->db));
        $this->transport = new ReminderCapturingTransport();
        (new \ReflectionProperty(Mailer::class, 'transport'))->setValue($this->mailer, $this->transport);
    }

    public function testPreviewListsOverdueDebtorsAndSkipsMembersWithoutEmail(): void
    {
        $debtor = $this->charged('REM-DEBT');
        $noMail = $this->charged('REM-NOMAIL');
        $this->setEmail($noMail, null);
        $notDue = $this->charged('REM-NOTDUE', ['due_date' => '2026-12-31']);
        $noCharge = $this->member('REM-NONE');

        $preview = $this->service()->preview($this->supplier, null, MembershipListFilter::parse(['year' => '2026']));
        self::assertSame([$debtor], array_column($preview['items'], 'member_id'));
        $item = $preview['items'][0];
        self::assertSame(['rem-debt@example.test', 50000, '2026-01-31', 1], [$item['main_email'], $item['open_cents'], $item['claims'][0]['due_date'], count($item['claims'])]);
        self::assertNotNull($item['claims'][0]['variable_symbol']);
        self::assertSame([['member_id' => $noMail, 'reason' => 'no_email']], array_map(static fn (array $s): array => ['member_id' => $s['member_id'], 'reason' => $s['reason']], $preview['skipped']));
        self::assertSame(50000, $preview['total_open_cents']);
        self::assertFalse($preview['truncated']);

        // Výběr ID (detail člena): člen bez dluhu po splatnosti je přeskočený s důvodem.
        $byId = $this->service()->preview($this->supplier, [$notDue, $noCharge], MembershipListFilter::parse([]));
        self::assertSame([], $byId['items']);
        self::assertSame(['no_overdue_debt', 'no_overdue_debt'], array_column($byId['skipped'], 'reason'));

        // Hledání ze seznamu zužuje hromadný výběr.
        self::assertSame([], $this->service()->preview($this->supplier, null, MembershipListFilter::parse(['year' => '2026', 'search' => 'REM-NOMAIL']))['items']);
    }

    public function testSendEmailsDebtorRecordsHistoryAndDoesNotResendImmediately(): void
    {
        $debtor = $this->charged('REM-SEND');
        $noMail = $this->charged('REM-SEND-NOMAIL');
        $this->setEmail($noMail, '');

        $result = $this->service()->send($this->supplier, [$debtor, $noMail], $this->actor);
        self::assertSame([$debtor], array_column($result['sent'], 'member_id'));
        self::assertSame([['member_id' => $noMail, 'reason' => 'no_email']], $result['skipped']);
        self::assertSame([], $result['failed']);
        self::assertCount(1, $this->transport->messages);
        $message = $this->transport->messages[0];
        self::assertSame(['rem-send@example.test'], array_map(static fn ($a) => $a->getAddress(), $message->getTo()));
        self::assertStringContainsString('Upomínka členského příspěvku', (string) $message->getSubject());
        $text = (string) $message->getTextBody();
        self::assertStringContainsString('500,00 Kč', $text);
        self::assertStringContainsString('1000000005/0100', $text);
        self::assertStringContainsString('31.1.2026', $text);
        $vs = $this->service()->preview($this->supplier, [$debtor], MembershipListFilter::parse([]))['items'][0]['claims'][0]['variable_symbol'];
        self::assertStringContainsString('Variabilní symbol: ' . $vs, $text);
        self::assertStringContainsString('cid:', (string) $message->getHtmlBody(), 'Jeden VS a účet organizace: e-mail nese QR platbu.');

        $q = $this->pdo->prepare('SELECT claim_count,open_cents,recipient_count,sent_by FROM nonprofit_membership_reminders WHERE supplier_id=? AND member_id=?');
        $q->execute([$this->supplier, $debtor]);
        self::assertSame(['claim_count' => 1, 'open_cents' => 50000, 'recipient_count' => 1, 'sent_by' => $this->actor], array_map('intval', $q->fetch(\PDO::FETCH_ASSOC)));
        self::assertSame(1, $this->auditCount(MembershipReminderService::AUDIT_SENT));
        $last = MembershipReminderService::lastReminders($this->db, $this->supplier, [$debtor, $noMail]);
        self::assertArrayHasKey($debtor, $last);
        self::assertArrayNotHasKey($noMail, $last);

        // Seznam členů nese e-mail a datum poslední upomínky.
        $rows = array_column((new MembershipListRepository($this->db))->page($this->supplier, 0, 50, MembershipListFilter::parse(['year' => '2026'])), null, 'id');
        self::assertSame('rem-send@example.test', $rows[$debtor]['main_email']);
        self::assertNotNull($rows[$debtor]['last_reminder_at']);
        self::assertNull($rows[$noMail]['last_reminder_at']);

        // Dvojklik: hned znovu se neposílá.
        $again = $this->service()->send($this->supplier, [$debtor], $this->actor);
        self::assertSame([['member_id' => $debtor, 'reason' => 'recently_reminded']], $again['skipped']);
        self::assertCount(1, $this->transport->messages);

        // Cizí firma člena nevidí.
        $foreign = $this->service()->send($this->supplier + 1000000, [$debtor], $this->actor);
        self::assertSame([['member_id' => $debtor, 'reason' => 'not_found']], $foreign['skipped']);
    }

    public function testFailedDeliveryIsAuditedAndDoesNotStopOthers(): void
    {
        $first = $this->charged('REM-FAIL-A');
        $second = $this->charged('REM-FAIL-B');
        $this->transport->failFor = 'rem-fail-a@example.test';
        $result = $this->service()->send($this->supplier, [$first, $second], $this->actor);
        self::assertSame([$first], array_column($result['failed'], 'member_id'));
        self::assertSame([$second], array_column($result['sent'], 'member_id'));
        self::assertSame(1, $this->auditCount(MembershipReminderService::AUDIT_FAILED));
        self::assertSame([], array_keys(array_intersect_key(MembershipReminderService::lastReminders($this->db, $this->supplier, [$first]), [$first => true])));
    }

    public function testMemberContactIsSavedWithoutAddressButOtherContactStillNeedsIt(): void
    {
        $member = $this->member('REM-ADDR');
        $client = $this->repository->member($this->supplier, $member)['client_id'];
        $this->pdo->prepare("UPDATE clients SET street='',city='',zip='',main_email=NULL WHERE supplier_id=? AND id=?")->execute([$this->supplier, $client]);
        $container = $this->fixtureContainer();
        $update = $container->get(UpdateClientAction::class);
        [$status, $body] = $this->clientCall($update, 'PUT', $client, ['company_name' => 'Synthetic renamed member']);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame('Synthetic renamed member', $body['company_name']);
        [, $detail] = $this->clientCall($container->get(GetClientAction::class), 'GET', $client, []);
        self::assertTrue($detail['is_nonprofit_member']);

        $q = $this->pdo->prepare('SELECT default_currency_id FROM supplier WHERE id=?');
        $q->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,language,currency_default_id,is_customer,is_vendor) VALUES(?,'Synthetic plain contact','','','',203,'cs',?,1,0)")
            ->execute([$this->supplier, (int) $q->fetchColumn()]);
        $plain = (int) $this->pdo->lastInsertId();
        [$status, $body] = $this->clientCall($update, 'PUT', $plain, ['company_name' => 'Synthetic plain renamed']);
        self::assertSame(400, $status, 'Kontakt, který členem není, adresu dál potřebuje.');
        self::assertArrayHasKey('street', $body['error']['fields']);

        self::assertSame([], Validation::client(['company_name' => 'Synthetic member'], true));
        self::assertArrayHasKey('main_email', Validation::client(['company_name' => 'Synthetic member', 'main_email' => 'invalid'], true));
    }

    public function testMemberEmailIsEditedOnContactWithPermissionsAndValidation(): void
    {
        $member = $this->member('REM-EDIT');
        $client = $this->repository->member($this->supplier, $member)['client_id'];
        [$status, $body] = $this->contactCall($member, ['main_email' => 'edited@example.test', 'phone' => '+420 000 000 009']);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(['edited@example.test', '+420 000 000 009'], [$body['data']['main_email'] ?? $body['main_email'], $body['data']['phone'] ?? $body['phone']]);
        $q = $this->pdo->prepare('SELECT main_email FROM clients WHERE supplier_id=? AND id=?');
        $q->execute([$this->supplier, $client]);
        self::assertSame('edited@example.test', $q->fetchColumn());
        self::assertSame(1, $this->auditCount('client.updated'));

        self::assertSame(400, $this->contactCall($member, ['main_email' => 'not-an-email'])[0]);
        self::assertSame(422, $this->contactCall($member, ['street' => 'Synthetic'])[0]);
        self::assertSame(403, $this->contactCall($member, ['main_email' => 'x@example.test'], ['accounting' => 2])[0], 'Bez práva zápisu kontaktů nejde e-mail změnit.');
        // Prázdný e-mail kontakt e-mailu zbaví.
        self::assertSame(200, $this->contactCall($member, ['main_email' => ''])[0]);
        $q->execute([$this->supplier, $client]);
        self::assertNull($q->fetchColumn());
        self::assertSame(404, $this->contactCall($member + 1000000, ['main_email' => 'x@example.test'])[0]);
    }

    private function service(): MembershipReminderService
    {
        $config = new Config([]);
        return new MembershipReminderService($this->db, $this->mailer, new RecipientResolver($this->db, $config), new QrPaymentGenerator($config, new NullLogger()), new ActivityLogger($this->db), self::TODAY);
    }

    private function charged(string $number, array $override = []): int
    {
        $member = $this->member($number);
        $request = ['member_id' => $member] + $override + $this->template;
        $preview = $this->charges->previewIssue($this->supplier, $request);
        $this->charges->confirmIssue($this->supplier, $request, $preview['expected_case_version'], $preview['preview_hash'], 'issue-' . strtolower($number), $this->actor);
        return $member;
    }

    private function setEmail(int $member, ?string $email): void
    {
        $this->pdo->prepare('UPDATE clients SET main_email=? WHERE supplier_id=? AND id=?')->execute([$email, $this->supplier, $this->repository->member($this->supplier, $member)['client_id']]);
    }

    private function auditCount(string $action): int
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM activity_log WHERE supplier_id=? AND action=?');
        $q->execute([$this->supplier, $action]);
        return (int) $q->fetchColumn();
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function clientCall(callable $action, string $method, int $client, array $body): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/clients/' . $client)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'admin'])
            ->withParsedBody($body);
        $response = $action($request, new Response(), ['id' => (string) $client]);
        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function contactCall(int $member, array $body, ?array $permissions = null): array
    {
        $permissions ??= ['accounting' => 1, 'clients' => 2];
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/accounting/nonprofit-membership/members/' . $member . '/contact')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(504, 'Synthetic contact role', 'staff', true, $permissions))
            ->withParsedBody($body);
        $container = $this->fixtureContainer();
        $config = new Config([]);
        $action = new MembershipReminderAction($this->db, $this->mailer, new RecipientResolver($this->db, $config), new QrPaymentGenerator($config, new NullLogger()),
            new ActivityLogger($this->db), $container->get(IpMatcher::class));
        $response = $action->updateContact($request, new Response(), ['id' => (string) $member]);
        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }
}

final class ReminderCapturingTransport implements TransportInterface
{
    /** @var list<Email> */
    public array $messages = [];
    public ?string $failFor = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($this->failFor !== null && $message instanceof Email && in_array($this->failFor, array_map(static fn ($a) => $a->getAddress(), $message->getTo()), true)) {
            throw new \RuntimeException('Synthetic SMTP failure');
        }
        $this->messages[] = $message;
        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }

    public function __toString(): string
    {
        return 'synthetic://reminders';
    }
}
