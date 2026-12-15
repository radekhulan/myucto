<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Repository\Nonprofit\Membership\MembershipRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\RecipientResolver;
use MyInvoice\Service\Nonprofit\Membership\MembershipAutoReminderService;
use MyInvoice\Service\Nonprofit\Membership\MembershipException;
use MyInvoice\Service\Nonprofit\Membership\MembershipReminderService;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use MyInvoice\Tests\Support\MembershipBatchReviewFixture;
use Psr\Log\NullLogger;

/** Automatické upomínky členských předpisů: nastavení firmy a běh cronu (práh, interval, nejvyšší počet). */
final class MembershipAutoReminderTest extends MembershipBatchReviewFixture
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

    public function testSettingsDefaultToOffAreValidatedAuditedAndPerSupplier(): void
    {
        $service = $this->service();
        self::assertSame(MembershipAutoReminderService::DEFAULTS, $service->settings($this->supplier));
        foreach ([
            ['auto_enabled' => true, 'days_after_due' => 0, 'interval_days' => 14, 'max_count' => 3],
            ['auto_enabled' => true, 'days_after_due' => 10, 'interval_days' => 14, 'max_count' => 11],
            ['auto_enabled' => 1, 'days_after_due' => 10, 'interval_days' => 14, 'max_count' => 3],
            ['auto_enabled' => true, 'days_after_due' => '10', 'interval_days' => 14, 'max_count' => 3],
            ['auto_enabled' => true, 'days_after_due' => 10, 'interval_days' => 14],
            ['auto_enabled' => true, 'days_after_due' => 10, 'interval_days' => 14, 'max_count' => 3, 'supplier_id' => 1],
        ] as $invalid) {
            try {
                $service->saveSettings($this->supplier, $invalid, $this->actor);
                self::fail('Neplatné nastavení prošlo: ' . json_encode($invalid));
            } catch (MembershipException $e) {
                self::assertSame('nonprofit_membership_reminder_settings_invalid', $e->errorCode);
            }
        }
        $saved = ['auto_enabled' => true, 'days_after_due' => 30, 'interval_days' => 10, 'max_count' => 2];
        self::assertSame($saved, $service->saveSettings($this->supplier, $saved, $this->actor));
        self::assertSame($saved, $service->settings($this->supplier));
        self::assertSame(1, $this->auditCount(MembershipAutoReminderService::AUDIT_SETTINGS));
        self::assertSame(MembershipAutoReminderService::DEFAULTS, $service->settings($this->supplier + 1000000), 'Nastavení jedné firmy jiná nevidí.');
    }

    public function testRunRemindsAfterThresholdThenRespectsIntervalAndMaximum(): void
    {
        $late = $this->charged('AUTO-LATE');                                 // splatnost 31. 1., 121 dní po splatnosti
        $fresh = $this->charged('AUTO-FRESH', ['due_date' => '2026-05-20']); // 12 dní, pod prahem
        $noMail = $this->charged('AUTO-NOMAIL');
        $this->setEmail($noMail, null);

        // Vypnuto (výchozí stav): cron nic neposílá.
        self::assertSame(0, $this->service()->runSupplier($this->supplier)['sent']);
        self::assertCount(0, $this->transport->messages);

        $this->service()->saveSettings($this->supplier, ['auto_enabled' => true, 'days_after_due' => 30, 'interval_days' => 14, 'max_count' => 2], $this->actor);

        $dry = $this->service()->runSupplier($this->supplier, true);
        self::assertSame([$late, $noMail], $dry['eligible']);
        self::assertCount(0, $this->transport->messages, 'Zkušební běh nic neposílá.');

        $first = $this->service()->runSupplier($this->supplier);
        self::assertSame(['candidates' => 2, 'sent' => 1, 'skipped' => ['no_email' => 1], 'failed' => 0], array_diff_key($first, ['eligible' => true]));
        self::assertNotContains($fresh, $first['eligible']);
        self::assertCount(1, $this->transport->messages);
        self::assertSame(['auto-late@example.test'], array_map(static fn ($a) => $a->getAddress(), $this->transport->messages[0]->getTo()));
        $q = $this->pdo->prepare('SELECT is_automatic,sent_by FROM nonprofit_membership_reminders WHERE supplier_id=? AND member_id=?');
        $q->execute([$this->supplier, $late]);
        self::assertSame(['is_automatic' => 1, 'sent_by' => null], array_map(static fn ($v) => $v === null ? null : (int) $v, $q->fetch(\PDO::FETCH_ASSOC)));
        self::assertSame(1, $this->auditCount(MembershipReminderService::AUDIT_SENT));
        self::assertSame(1, $this->auditCount(MembershipAutoReminderService::AUDIT_RUN));

        // Hned další běh: interval od poslední upomínky ještě neuplynul.
        $second = $this->service()->runSupplier($this->supplier);
        self::assertSame(['interval' => 1, 'no_email' => 1], $second['skipped']);
        self::assertCount(1, $this->transport->messages);

        // Poslední upomínka před 31 dny (po splatnosti): interval uplynul, jde druhá.
        $this->pdo->prepare('UPDATE nonprofit_membership_reminders SET sent_at=? WHERE supplier_id=? AND member_id=?')->execute(['2026-05-01 09:00:00', $this->supplier, $late]);
        self::assertSame(1, $this->service()->runSupplier($this->supplier)['sent']);
        self::assertCount(2, $this->transport->messages);

        // Dvě upomínky na tento dluh (max_count=2), i když interval uplynul: další už ne.
        $this->pdo->prepare('UPDATE nonprofit_membership_reminders SET sent_at=? WHERE supplier_id=? AND member_id=? AND sent_at>?')->execute(['2026-05-10 09:00:00', $this->supplier, $late, '2026-05-02']);
        $max = $this->service()->runSupplier($this->supplier);
        self::assertSame(['max_reached' => 1, 'no_email' => 1], $max['skipped']);
        self::assertCount(2, $this->transport->messages);

        // Běh omezený na cizí firmu nastavení této firmy nepoužije.
        $all = $this->service()->run($this->supplier + 1000000);
        self::assertSame(0, $all['suppliers']);
    }

    public function testManualReminderAfterDueCountsTowardMaximum(): void
    {
        $member = $this->charged('AUTO-MANUAL');
        $this->service()->saveSettings($this->supplier, ['auto_enabled' => true, 'days_after_due' => 1, 'interval_days' => 1, 'max_count' => 1], $this->actor);
        $this->pdo->prepare('INSERT INTO nonprofit_membership_reminders(supplier_id,member_id,sent_by,claim_count,open_cents,recipient_count,sent_at) VALUES(?,?,?,1,50000,1,?)')
            ->execute([$this->supplier, $member, $this->actor, '2026-03-01 08:00:00']);
        $result = $this->service()->runSupplier($this->supplier);
        self::assertSame(['max_reached' => 1], $result['skipped']);
        self::assertCount(0, $this->transport->messages);

        // Upomínka z doby před splatností nejstaršího otevřeného předpisu (předchozí dluh) se nepočítá.
        $this->pdo->prepare('UPDATE nonprofit_membership_reminders SET sent_at=? WHERE supplier_id=? AND member_id=?')->execute(['2026-01-10 08:00:00', $this->supplier, $member]);
        self::assertSame(1, $this->service()->runSupplier($this->supplier)['sent']);
    }

    public function testCronScriptRunsMembershipStepInDryRun(): void
    {
        $env = getenv();
        $env['MYINVOICE_DB_NAME'] = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $child = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/bin/cron-send-reminders.php', '--dry-run'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
        self::assertIsResource($child);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($child), $err);
        self::assertMatchesRegularExpression('/membership reminders: \{"suppliers":\d+,.*"dry_run":true\}/', (string) $out);
    }

    private function service(): MembershipAutoReminderService
    {
        $config = new Config([]);
        $activity = new ActivityLogger($this->db);
        $reminders = new MembershipReminderService($this->db, $this->mailer, new RecipientResolver($this->db, $config), new QrPaymentGenerator($config, new NullLogger()), $activity, self::TODAY);
        return new MembershipAutoReminderService($this->db, $reminders, $activity, self::TODAY);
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
}
