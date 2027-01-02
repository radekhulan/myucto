<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use League\CommonMark\CommonMarkConverter;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Mail\DemoModeMailBlockedException;
use MyInvoice\Service\Mail\Mailer;
use PDO;

/**
 * E-mailová upozornění na aktualizace.
 *
 * Událost se nejdřív zapíše za každého příjemce zvlášť (unikátní klíč událost + příjemce),
 * teprve pak se odesílá. Zprávu si před odesláním zabere jediný proces, takže souběh
 * cronu a webu nepošle totéž dvakrát a po chybě se opakuje jen nedoručená adresa.
 */
final class UpdateNotifier
{
    private const TEMPLATE = 'app_update';
    private const MAX_DETAILED_RELEASES = 10;
    /** Rozestupy opakování v minutách; po vyčerpání zůstane zpráva jako nedoručená. */
    private const RETRY_MINUTES = [5, 30, 120, 720, 1440];
    /** Zabraná zpráva bez výsledku: proces spadl během odesílání a doručení není jisté. */
    private const STUCK_MINUTES = 30;

    public function __construct(
        private readonly Connection $db,
        private readonly UpdateSettings $settings,
        private readonly ReleaseHistoryService $history,
        private readonly VersionService $version,
        private readonly Mailer $mailer,
        private readonly Config $config,
    ) {}

    /** Dostupná nová verze. Na každou verzi dostane příjemce nejvýš jedno upozornění. */
    public function announceAvailable(string $latest): int
    {
        return $this->enqueue('available', 'available:' . $latest, $latest, null);
    }

    /** @param array<string,mixed> $run dokončený záznam historie */
    public function announceRun(array $run): int
    {
        $event = match ((string) $run['status']) {
            'success' => $run['method'] === UpdateRunService::METHOD_AUTOMATIC ? 'auto_success' : 'manual_success',
            'failed', 'unknown' => 'failed',
            default => null,
        };
        if ($event === null) return 0;
        // Návrat na starší verzi mimo aplikaci není „úspěšná aktualizace“.
        if ($event !== 'failed' && version_compare((string) $run['target_version'], (string) $run['from_version'], '<=')) return 0;

        return $this->enqueue($event, 'run:' . (int) $run['id'], (string) $run['target_version'], (int) $run['id']);
    }

    /**
     * Ruční odeslání přehledu z historie. Posílá se hned, nezávisle na zapnutých událostech.
     *
     * @param array<string,mixed> $run
     * @param list<string> $recipients
     * @return array{sent:list<string>,failed:array<string,string>}
     */
    public function resend(array $run, array $recipients): array
    {
        $event = match (true) {
            $run['status'] !== 'success' => 'failed',
            $run['method'] === UpdateRunService::METHOD_AUTOMATIC => 'auto_success',
            default => 'manual_success',
        };
        $key = 'resend:' . (int) $run['id'] . ':' . bin2hex(random_bytes(6));
        $this->insert($event, $key, (string) $run['target_version'], (int) $run['id'], $recipients, $this->settings->get()['locale']);
        $stmt = $this->db->pdo()->prepare('SELECT * FROM system_update_notifications WHERE event_key = ?');
        $stmt->execute([$key]);
        $sent = [];
        $failed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $error = $this->deliver($row);
            if ($error === null) $sent[] = (string) $row['recipient'];
            else $failed[(string) $row['recipient']] = $error;
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Zkušební zpráva s přehledem právě běžící verze.
     *
     * @param list<string> $recipients
     * @return array{sent:list<string>,failed:array<string,string>}
     */
    public function sendTest(array $recipients, string $locale): array
    {
        $current = $this->version->getCurrentVersion();
        $cs = $locale !== 'en';
        $vars = [
            'event'       => 'test',
            'heading'     => $cs ? 'Zkušební zpráva k aktualizacím' : 'Update notification test',
            'fromVersion' => $current, 'toVersion' => $current, 'current' => $current,
            'method' => null, 'message' => null, 'finishedAt' => null, 'count' => 0, 'complete' => true, 'hiddenCount' => 0,
            'releases'    => array_map(fn (array $r): array => $this->releaseVars($r, $cs),
                array_slice(array_values(array_filter($this->history->all(), static fn (array $r): bool => $r['version'] === $current)), 0, 1)),
            'updateUrl'   => $this->updateUrl(),
        ];
        $subject = $vars['heading'] . ' - ' . $this->config->get('app.name', 'MyÚčto.cz');
        $sent = [];
        $failed = [];
        foreach ($recipients as $recipient) {
            try {
                $this->mailer->sendTemplate(self::TEMPLATE, $locale, [$recipient], $vars, $subject);
                $sent[] = $recipient;
            } catch (\Throwable $e) {
                $failed[$recipient] = $e->getMessage();
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    private function updateUrl(): string
    {
        return rtrim((string) $this->config->get('app.url', ''), '/') . '/admin/update';
    }

    /**
     * Odešle čekající upozornění.
     *
     * @return array{sent:int,failed:int,skipped:int}
     */
    public function dispatch(int $limit = 50): array
    {
        $report = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE system_update_notifications SET status = 'failed', last_error = ? WHERE status = 'sending' AND claimed_at < ?")
            ->execute(['Odesílání se přerušilo a doručení nejde potvrdit. Zprávu lze znovu odeslat z historie aktualizací.',
                date('Y-m-d H:i:s', time() - self::STUCK_MINUTES * 60)]);

        $stmt = $pdo->prepare("SELECT * FROM system_update_notifications WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY id LIMIT ?");
        $stmt->bindValue(1, date('Y-m-d H:i:s'));
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Mezitím nasazenou verzi už není proč ohlašovat jako dostupnou.
            if ($row['event'] === 'available' && version_compare($this->version->getCurrentVersion(), (string) $row['target_version'], '>=')) {
                $pdo->prepare("UPDATE system_update_notifications SET status = 'skipped' WHERE id = ? AND status = 'pending'")->execute([$row['id']]);
                $report['skipped']++;
                continue;
            }
            $error = $this->deliver($row);
            if ($error !== '') $report[$error === null ? 'sent' : 'failed']++;
        }

        return $report;
    }

    private function enqueue(string $event, string $key, string $target, ?int $runId): int
    {
        $settings = $this->settings->get();
        if (!$settings[UpdateSettings::EVENTS[$event]] || $settings['recipients'] === []) return 0;

        return $this->insert($event, $key, $target, $runId, $settings['recipients'], $settings['locale']);
    }

    /** @param list<string> $recipients */
    private function insert(string $event, string $key, string $target, ?int $runId, array $recipients, string $locale): int
    {
        $stmt = $this->db->pdo()->prepare('INSERT INTO system_update_notifications
                (event_key, event, run_id, target_version, recipient, locale, next_attempt_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id');
        $now = date('Y-m-d H:i:s');
        $count = 0;
        foreach ($recipients as $recipient) {
            $stmt->execute([$key, $event, $runId, $target, $recipient, $locale, $now, $now]);
            $count += $stmt->rowCount() === 1 ? 1 : 0;
        }

        return $count;
    }

    /**
     * @param array<string,mixed> $row
     * @return string|null null = odesláno, '' = zprávu si zabral jiný proces, jinak text chyby
     */
    private function deliver(array $row): ?string
    {
        $pdo = $this->db->pdo();
        $claim = $pdo->prepare("UPDATE system_update_notifications SET status = 'sending', claimed_at = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
        $claim->execute([date('Y-m-d H:i:s'), $row['id']]);
        if ($claim->rowCount() !== 1) return '';

        try {
            [$subject, $vars] = $this->message($row);
            $this->mailer->sendTemplate(self::TEMPLATE, (string) $row['locale'], [(string) $row['recipient']], $vars, $subject);
        } catch (\Throwable $e) {
            $attempts = (int) $row['attempts'] + 1;
            $retry = $e instanceof DemoModeMailBlockedException || str_starts_with((string) $row['event_key'], 'resend:')
                ? null : (self::RETRY_MINUTES[$attempts - 1] ?? null);
            $pdo->prepare('UPDATE system_update_notifications SET status = ?, last_error = ?, next_attempt_at = ? WHERE id = ?')
                ->execute([$retry === null ? 'failed' : 'pending', mb_substr($e->getMessage(), 0, 1000),
                    date('Y-m-d H:i:s', time() + ($retry ?? 0) * 60), $row['id']]);

            return $e->getMessage() !== '' ? $e->getMessage() : $e::class;
        }
        $pdo->prepare("UPDATE system_update_notifications SET status = 'sent', sent_at = ?, last_error = NULL WHERE id = ?")
            ->execute([date('Y-m-d H:i:s'), $row['id']]);

        return null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{0:string,1:array<string,mixed>}
     */
    private function message(array $row): array
    {
        $cs = $row['locale'] !== 'en';
        $app = (string) $this->config->get('app.name', 'MyÚčto.cz');
        $status = $this->version->getStatus();
        $from = (string) $status['current'];
        $to = (string) $row['target_version'];
        $run = null;
        if ($row['run_id'] !== null) {
            $stmt = $this->db->pdo()->prepare('SELECT * FROM system_update_runs WHERE id = ?');
            $stmt->execute([$row['run_id']]);
            $run = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($run !== null) $from = (string) $run['from_version'];
        }
        $known = $status['latest'] === $to ? ['notes_md' => $status['release_notes_md'], 'published_at' => $status['published_at']] : [];
        $changes = $this->history->between($from, $to, $known);
        $event = (string) $row['event'];
        $subject = match (($run['status'] ?? null) === 'unknown' ? 'unknown' : $event) {
            'unknown'   => $cs ? "Dokončení aktualizace na verzi $to se nepodařilo potvrdit" : "The update to version $to could not be confirmed",
            'available' => $cs ? "Je dostupná nová verze $to" : "Version $to is available",
            'failed'    => $cs ? "Aktualizace na verzi $to se nezdařila" : "The update to version $to did not succeed",
            default     => $cs ? "Aplikace byla aktualizována na verzi $to" : "The application was updated to version $to",
        };

        return ["$subject - $app", [
            'event'       => $event,
            'heading'     => $subject,
            'fromVersion' => $from,
            'toVersion'   => $to,
            'current'     => (string) $status['current'],
            'method'      => $run['method'] ?? null,
            'message'     => $run['message'] ?? null,
            'finishedAt'  => isset($run['finished_at']) ? date($cs ? 'j. n. Y H:i' : 'Y-m-d H:i', (int) strtotime((string) $run['finished_at'])) : null,
            'count'       => $changes['count'],
            'complete'    => $changes['complete'],
            'releases'    => array_map(fn (array $r): array => $this->releaseVars($r, $cs), array_slice($changes['releases'], 0, self::MAX_DETAILED_RELEASES)),
            'hiddenCount' => max(0, $changes['count'] - self::MAX_DETAILED_RELEASES),
            'updateUrl'   => $this->updateUrl(),
        ]];
    }

    /**
     * @param array{version:string,published_at:?string,summary:string,notes_md:string,url:string} $release
     * @return array<string,mixed>
     */
    private function releaseVars(array $release, bool $cs): array
    {
        $html = (new CommonMarkConverter(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 30]))
            ->convert($release['notes_md'])->getContent();

        return [
            'version' => $release['version'],
            'date'    => $release['published_at'] !== null ? date($cs ? 'j. n. Y' : 'Y-m-d', (int) strtotime($release['published_at'])) : null,
            'summary' => $release['summary'],
            'html'    => $html,
            'text'    => $release['notes_md'],
            'url'     => $release['url'],
        ];
    }
}
