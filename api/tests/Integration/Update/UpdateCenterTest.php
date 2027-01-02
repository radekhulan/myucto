<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Update;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\System\ManagedModeGuard;
use MyInvoice\Service\Update\AutoUpdateService;
use MyInvoice\Service\Update\NativeUpdateService;
use MyInvoice\Service\Update\PreUpdateBackup;
use MyInvoice\Service\Update\ReleaseHistoryService;
use MyInvoice\Service\Update\UpdateCenter;
use MyInvoice\Service\Update\UpdateNotifier;
use MyInvoice\Service\Update\UpdateRunService;
use MyInvoice\Service\Update\UpdateSettings;
use MyInvoice\Service\Update\VersionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Historie aktualizací, upozornění po příjemcích a automatická aktualizace (#691). */
#[Group('integration')]
final class UpdateCenterTest extends TestCase
{
    private Connection $db;
    private Config $config;
    private UpdateSettings $settings;
    private VersionService $version;
    private UpdateRunService $runs;
    private UpdateNotifier $notifier;
    private string $dataDir;
    private string|false $previousDataDir;
    private string $current;
    /** @var list<array{to:string,subject:string,vars:array<string,mixed>}> */
    private array $mails = [];
    /** @var array<string,int> adresa => kolikrát má odeslání ještě selhat */
    private array $failFor = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) self::markTestSkipped('cfg.php neexistuje.');
        $this->previousDataDir = getenv('MYINVOICE_DATA_DIR');
        $this->dataDir = sys_get_temp_dir() . '/myucto-update-' . bin2hex(random_bytes(6));
        mkdir($this->dataDir . '/storage', 0775, true);

        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->config = $container->get(Config::class);
        $this->db->pdo()->beginTransaction();
        $this->db->pdo()->exec('DELETE FROM system_update_notifications');
        $this->db->pdo()->exec('DELETE FROM system_update_runs');
        $this->db->pdo()->exec("DELETE FROM app_meta WHERE k = 'update_last_seen_version' OR k LIKE 'latest_%' OR k LIKE 'last_check%'");
        putenv('MYINVOICE_DATA_DIR=' . $this->dataDir);

        $this->settings = new UpdateSettings($this->db);
        $this->version = new VersionService($this->db, new NativeUpdateService());
        $this->runs = new UpdateRunService($this->db, $this->version);
        $this->current = $this->version->getCurrentVersion();
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('sendTemplate')->willReturnCallback(function (string $code, string $locale, array $to, array $vars, ?string $subject): string {
            if (($this->failFor[$to[0]] ?? 0) > 0) {
                $this->failFor[$to[0]]--;
                throw new \RuntimeException('SMTP neodpovídá');
            }
            $this->mails[] = ['to' => $to[0], 'subject' => (string) $subject, 'vars' => $vars];
            return '250 ok';
        });
        $this->notifier = new UpdateNotifier($this->db, $this->settings, new ReleaseHistoryService(), $this->version, $mailer, $this->config);
        $this->settings->save([
            'notify_available' => true, 'notify_manual_success' => true, 'notify_auto_success' => true, 'notify_failed' => true,
            'recipients' => ['a@example.test', 'b@example.test'],
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
            $this->db->close();
        }
        if (isset($this->dataDir)) {
            foreach (glob($this->dataDir . '/storage/*') ?: [] as $f) @unlink($f);
            @rmdir($this->dataDir . '/storage');
            @rmdir($this->dataDir);
            putenv($this->previousDataDir === false ? 'MYINVOICE_DATA_DIR' : 'MYINVOICE_DATA_DIR=' . $this->previousDataDir);
        }
    }

    private function center(?PreUpdateBackup $backup = null): UpdateCenter
    {
        $managed = new ManagedModeGuard($this->config);

        return new UpdateCenter($this->version, new ReleaseHistoryService(), $this->runs, $this->notifier,
            new AutoUpdateService($this->settings, $this->version, $this->runs, $backup ?? new PreUpdateBackup($this->config), $managed), $managed);
    }

    private function setLastSeen(string $version): void
    {
        $this->db->pdo()->prepare("REPLACE INTO app_meta (k, v) VALUES ('update_last_seen_version', ?)")->execute([$version]);
    }

    private function running(string $from, string $target, string $method = 'manual'): int
    {
        $id = $this->runs->begin($target, $method, null, 'spravce@example.test');
        $this->db->pdo()->prepare('UPDATE system_update_runs SET from_version = ? WHERE id = ?')->execute([$from, $id]);

        return $id;
    }

    public function testFirstRunOnlyRemembersVersionWithoutRecord(): void
    {
        self::assertSame(0, $this->center()->reconcile());
        self::assertSame(0, $this->runs->history(10, 0)['total']);
        self::assertSame([], $this->mails);
    }

    public function testVersionDeployedOutsideApplicationIsRecordedOnceAndAnnounced(): void
    {
        $this->setLastSeen('7.18.0');
        $center = $this->center();
        self::assertSame(1, $center->reconcile());
        self::assertSame(0, $center->reconcile());

        $run = $this->runs->history(10, 0)['items'][0];
        self::assertSame(['external', 'success', '7.18.0', $this->current], [$run['method'], $run['status'], $run['from_version'], $run['result_version']]);
        self::assertSame(['a@example.test', 'b@example.test'], array_column($this->mails, 'to'));
        self::assertContains('7.18.1', array_column($this->mails[0]['vars']['releases'], 'version'));
        self::assertNotContains('7.18.0', array_column($this->mails[0]['vars']['releases'], 'version'));
    }

    public function testMissingHistoryTablesDoNotBlockUpdateStatus(): void
    {
        // Dočasná tabulka by chybějící nenapodobila, proto jen chyba, kterou vrací databáze před migrací.
        $missing = new \PDOException('Base table or view not found');
        $missing->errorInfo = ['42S02', 1146, ''];
        $call = new \ReflectionMethod(UpdateCenter::class, 'beforeMigration');
        self::assertNull($call->invoke($this->center(), static fn () => throw $missing));

        $other = new \PDOException('Deadlock');
        $other->errorInfo = ['40001', 1213, ''];
        $this->expectExceptionMessage('Deadlock');
        $call->invoke($this->center(), static fn () => throw $other);
    }

    public function testSuccessIsConfirmedOnlyByRunningVersion(): void
    {
        $id = $this->running('7.17.0', '999.0.0');
        self::assertSame(0, $this->center()->reconcile(), 'Bez výsledku se čeká.');

        file_put_contents($this->dataDir . '/storage/upgrade-result.json', json_encode(['status' => 'applied', 'target_version' => '999.0.0']));
        $this->center()->reconcile();
        self::assertSame('failed', $this->runs->find($id)['status'], 'Hlášení bez běžící nové verze není úspěch.');
        self::assertStringContainsString('se nezdařila', $this->mails[0]['subject']);
    }

    public function testFailedMigrationWinsOverNewVersion(): void
    {
        $id = $this->running('7.17.0', $this->current);
        file_put_contents($this->dataDir . '/storage/upgrade-result.json', json_encode(['status' => 'failed', 'target_version' => $this->current, 'message' => 'Migrace 1 selhala']));
        $this->center()->reconcile();
        self::assertSame(['failed', 'Migrace 1 selhala'], [$this->runs->find($id)['status'], $this->runs->find($id)['message']]);
    }

    public function testCompletedRunKeepsMethodAndCancelledStaysSilent(): void
    {
        $id = $this->running('7.17.0', $this->current, 'automatic');
        $this->center()->reconcile();
        self::assertSame('success', $this->runs->find($id)['status']);
        self::assertSame('automatic', $this->mails[0]['vars']['method']);

        $this->mails = [];
        $cancelled = $this->running($this->current, '999.0.0');
        $this->center()->cancel();
        $this->center()->reconcile();
        self::assertSame('cancelled', $this->runs->find($cancelled)['status']);
        self::assertSame([], $this->mails);
    }

    public function testOnlyFailedRecipientIsRetriedAndVersionIsAnnouncedOnce(): void
    {
        $this->failFor = ['b@example.test' => 1];
        self::assertSame(2, $this->notifier->announceAvailable('999.0.0'));
        self::assertSame(['sent' => 1, 'failed' => 1, 'skipped' => 0], $this->notifier->dispatch());
        self::assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 0], $this->notifier->dispatch(), 'Opakuje se až po rozestupu.');
        self::assertSame(0, $this->notifier->announceAvailable('999.0.0'));

        $this->db->pdo()->exec("UPDATE system_update_notifications SET next_attempt_at = '2020-01-01' WHERE status = 'pending'");
        self::assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0], $this->notifier->dispatch());
        self::assertSame(['a@example.test', 'b@example.test'], array_column($this->mails, 'to'));
    }

    public function testAnnouncementOfInstalledVersionIsSkippedAndDisabledEventSendsNothing(): void
    {
        $this->notifier->announceAvailable($this->current);
        self::assertSame(1, min(1, $this->notifier->dispatch()['skipped']));
        self::assertSame([], $this->mails);

        $this->settings->save(['notify_available' => false]);
        self::assertSame(0, $this->notifier->announceAvailable('999.0.0'));
    }

    public function testInterruptedDeliveryIsNotSentTwice(): void
    {
        $this->notifier->announceAvailable('999.0.0');
        $this->db->pdo()->exec("UPDATE system_update_notifications SET status = 'sending', claimed_at = '2020-01-01'");
        $this->notifier->dispatch();
        self::assertSame([], $this->mails);
        self::assertSame(2, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM system_update_notifications WHERE status = 'failed'")->fetchColumn());
    }

    public function testResendFromHistoryIgnoresDisabledEvents(): void
    {
        $this->settings->save(['notify_manual_success' => false]);
        $id = $this->running('7.17.0', $this->current);
        $this->center()->reconcile();
        self::assertSame([], $this->mails);

        $this->failFor = ['y@example.test' => 1];
        $result = $this->notifier->resend($this->runs->find($id), ['x@example.test', 'y@example.test']);
        self::assertSame(['x@example.test'], $result['sent']);
        self::assertSame(['y@example.test' => 'SMTP neodpovídá'], $result['failed']);
        self::assertCount(2, $this->runs->history(1, 0)['items'][0]['deliveries']);
    }

    public function testSettingsValidateRecipientsAndTime(): void
    {
        foreach ([['recipients' => []], ['recipients' => ['neplatna']], ['auto_time' => '25:00']] as $bad) {
            try {
                $this->settings->save($bad);
                self::fail('Neplatné nastavení prošlo: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
        $this->settings->save(['recipients' => [' A@Example.test ', 'a@example.test']]);
        self::assertSame(['a@example.test'], $this->settings->get()['recipients']);
    }

    public function testAutomaticUpdateRunsOncePerDayInsideItsWindow(): void
    {
        $auto = new AutoUpdateService($this->settings, $this->version, $this->runs, new PreUpdateBackup($this->config), new ManagedModeGuard($this->config));
        $at = static fn (string $t): \DateTimeImmutable => new \DateTimeImmutable($t, new \DateTimeZone('Europe/Prague'));
        self::assertNull($auto->dueDay($at('2027-01-10 23:45')), 'Výchozí stav je vypnuto.');

        $this->settings->save(['auto_enabled' => true, 'auto_time' => '23:30']);
        self::assertNull($auto->dueDay($at('2027-01-10 23:29')));
        self::assertSame('2027-01-10', $auto->dueDay($at('2027-01-10 23:30')));
        self::assertSame('2027-01-10', $auto->dueDay($at('2027-01-11 00:10')));
        self::assertNull($auto->dueDay($at('2027-01-11 00:31')));

        self::assertTrue($this->settings->claimAutoDay('2027-01-10'));
        self::assertFalse($this->settings->claimAutoDay('2027-01-10'));
        self::assertNull($auto->dueDay($at('2027-01-11 00:10')), 'Po půlnoci jde pořád o tentýž pokus.');
        self::assertSame('2027-01-11', $auto->dueDay($at('2027-01-11 23:30')));
    }

    public function testAutomaticUpdateSkipsVersionThatAlreadyFailed(): void
    {
        $this->db->pdo()->prepare("REPLACE INTO app_meta (k, v) VALUES ('latest_version', '999.0.0'), ('last_check_at', ?)")->execute([date(DATE_ATOM)]);
        $this->settings->save(['auto_enabled' => true]);
        $this->runs->recordFailure('999.0.0', 'automatic', 'x');
        $backup = $this->createMock(PreUpdateBackup::class);
        $backup->expects(self::never())->method('create');
        $auto = new AutoUpdateService($this->settings, $this->version, $this->runs, $backup, new ManagedModeGuard($this->config));
        self::assertSame('skipped_failed', $auto->run('2027-01-10'));
        self::assertSame('skipped_failed', $this->settings->get()['auto_last_result']);
    }

    public function testBackupVerificationRejectsTruncatedDump(): void
    {
        $make = function (string $sql): string {
            $file = $this->dataDir . '/storage/' . bin2hex(random_bytes(4)) . '.zip';
            $zip = new \ZipArchive();
            $zip->open($file, \ZipArchive::CREATE);
            $zip->addFromString('db.sql', $sql);
            $zip->close();
            return $file;
        };
        PreUpdateBackup::verify($make("CREATE TABLE x (id INT);\n-- Dump completed on 2027-01-02\n"));
        $this->expectException(\RuntimeException::class);
        PreUpdateBackup::verify($make('CREATE TABLE x (id INT);'));
    }

    public function testEmailTemplatesRenderInBothLanguages(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 3) . '/templates/email'), ['strict_variables' => false]);
        $this->setLastSeen('7.17.0');
        $this->center()->reconcile();
        $vars = $this->mails[0]['vars'];
        foreach (['available', 'manual_success', 'auto_success', 'failed', 'test'] as $event) {
            foreach (['cs' => 'Přehled změn', 'en' => 'What changed'] as $locale => $heading) {
                foreach (['html', 'txt'] as $format) {
                    $out = $twig->render("app_update.$locale.$format.twig", ['event' => $event, 'locale' => $locale, 'supplier' => null] + $vars);
                    self::assertStringContainsString($heading, $out);
                    self::assertStringContainsString('/admin/update', $out);
                }
            }
        }
    }
}
