<?php

declare(strict_types=1);

namespace MyInvoice\Action\Admin;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\System\ManagedModeGuard;
use MyInvoice\Service\Update\AutoUpdateService;
use MyInvoice\Service\Update\ReleaseHistoryService;
use MyInvoice\Service\Update\ReleaseNotes;
use MyInvoice\Service\Update\UpdateCenter;
use MyInvoice\Service\Update\UpdateNotifier;
use MyInvoice\Service\Update\UpdateRunService;
use MyInvoice\Service\Update\UpdateSettings;
use MyInvoice\Service\Update\VersionService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Admin endpointy pro správu upgradu:
 *   GET  /api/admin/update/status     — plný stav (s release notes)
 *   GET  /api/admin/update/preflight  — může nativní instalace updatovat sama?
 *   POST /api/admin/update/refresh    — fresh fetch z GitHub Releases API
 *   POST /api/admin/update/trigger    — zařadit upgrade do fronty (Docker)
 *                                       nebo spustit nativní worker
 *   GET  /api/admin/update/changes    — vydání mezi dvěma verzemi (výchozí běžící → dostupná)
 *   GET  /api/admin/update/history    — historie aktualizací, POST …/{id}/send pošle přehled e-mailem
 *   GET|PUT /api/admin/update/settings — upozornění a automatická aktualizace, POST …/test zkušební zpráva
 */
final class UpdateAction
{
    public function __construct(
        private readonly VersionService $version,
        private readonly ActivityLogger $logger,
        // H-02: na spravované flotile nasazuje verzi provozovatel. Self-update
        // by ji rozešel, proto tady končí všechno kromě čtení stavu — a končí
        // to na endpointu, ne až v UI.
        private readonly ManagedModeGuard $managed,
        private readonly UpdateCenter $center,
        private readonly ReleaseHistoryService $history,
        private readonly UpdateRunService $runs,
        private readonly UpdateSettings $settings,
        private readonly UpdateNotifier $notifier,
        private readonly AutoUpdateService $auto,
        private readonly Connection $db,
    ) {}

    /**
     * Stav zůstává čitelný i ve spravované instalaci — UI z něj skládá větu
     * „běží verze X, aktualizuje provozovatel". Skrytá obrazovka by vypadala
     * jako rozbitá funkce.
     */
    public function status(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        $this->center->reconcile();
        return Json::ok($response, $this->version->getStatus());
    }

    /**
     * Preflight nativního upgradu. Samostatný endpoint (ne součást `status`),
     * protože zapisuje probe soubory pro kontrolu práv — nemá běžet při
     * každém 5s pollu.
     */
    public function preflight(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        if (($locked = $this->denyManaged($response)) !== null) return $locked;
        $target = $request->getQueryParams()['target_version'] ?? null;
        return Json::ok($response, $this->version->nativePreflight(
            is_string($target) && $target !== '' ? $target : null
        ));
    }

    public function refresh(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        if (($locked = $this->denyManaged($response)) !== null) return $locked;
        $status = $this->center->check();
        return Json::ok($response, $status);
    }

    public function trigger(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        if (($locked = $this->denyManaged($response)) !== null) return $locked;
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER);
        $body = (array) ($request->getParsedBody() ?? []);
        $target = isset($body['target_version']) ? (string) $body['target_version'] : null;

        $result = $this->center->trigger($target, (int) ($user['id'] ?? 0), (string) ($user['email'] ?? 'unknown'));

        $this->logger->log(
            'system.upgrade.trigger',
            (int) ($user['id'] ?? 0),
            null,
            null,
            [
                'environment'    => $result['environment'] ?? null,
                'target_version' => $result['target_version'] ?? null,
                'status'         => $result['status'] ?? null,
            ]
        );

        return Json::ok($response, $result);
    }

    public function cancel(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        if (($locked = $this->denyManaged($response)) !== null) return $locked;
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER);
        $result = $this->center->cancel();
        $this->logger->log('system.upgrade.cancel', (int) ($user['id'] ?? 0), null, null, [
            'cleared' => $result['cleared'] ?? false,
        ]);
        return Json::ok($response, $result);
    }

    /** Vydání mezi dvěma verzemi. Bez parametrů od běžící verze k poslední dostupné. */
    public function changes(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        $status = $this->version->getStatus();
        $query = $request->getQueryParams();
        $from = (string) ($query['from'] ?? $status['current']);
        $to = (string) ($query['to'] ?? ($status['latest'] ?? $status['current']));
        if (!ReleaseNotes::isVersion($from) || !ReleaseNotes::isVersion($to)) {
            return Json::error($response, 'validation_failed', 'Neplatné označení verze.', 422);
        }
        $known = $to === $status['latest']
            ? ['notes_md' => $status['release_notes_md'], 'published_at' => $status['published_at']] : [];

        return Json::ok($response, $this->history->between($from, $to, $known));
    }

    public function history(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        $query = $request->getQueryParams();
        $this->center->reconcile();

        return Json::ok($response, $this->runs->history(
            max(1, min(100, (int) ($query['limit'] ?? 20))),
            max(0, (int) ($query['offset'] ?? 0)),
        ));
    }

    /** @param array<string,string> $args */
    public function sendRun(Request $request, Response $response, array $args): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        $run = $this->runs->find((int) ($args['id'] ?? 0));
        if ($run === null) return Json::error($response, 'not_found', 'Záznam o aktualizaci neexistuje.', 404);
        if ($run['status'] === 'running') {
            return Json::error($response, 'validation_failed', 'Aktualizace ještě běží, přehled odešlete po jejím dokončení.', 422);
        }
        $result = $this->deliver($request, $response, fn (array $recipients): array => $this->notifier->resend($run, $recipients));
        $this->audit($request, 'system.upgrade.notify', ['run_id' => (int) $run['id']]);

        return $result;
    }

    public function settings(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;

        return Json::ok($response, $this->settingsPayload());
    }

    public function saveSettings(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        $body = (array) ($request->getParsedBody() ?? []);
        if (filter_var($body['auto_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) && !$this->settings->get()['auto_enabled']) {
            if (($locked = $this->denyManaged($response)) !== null) return $locked;
            if ($this->auto->unavailableReason() === 'not_docker') {
                return Json::error($response, 'validation_failed', 'Automatická aktualizace je dostupná jen v instalaci v Dockeru.', 422);
            }
        }
        try {
            $this->settings->save($body);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        $saved = $this->settings->get();
        $this->audit($request, 'system.upgrade.settings', array_intersect_key($saved, array_flip([
            'notify_available', 'notify_manual_success', 'notify_auto_success', 'notify_failed', 'auto_enabled', 'auto_time',
        ])) + ['recipient_count' => count($saved['recipients'])]);

        return Json::ok($response, $this->settingsPayload());
    }

    public function testSettings(Request $request, Response $response): Response
    {
        if (!$this->isAdmin($request, $response, $err)) return $err;
        $locale = (($request->getParsedBody() ?? [])['locale'] ?? null) === 'en' ? 'en' : 'cs';

        return $this->deliver($request, $response, fn (array $recipients): array => $this->notifier->sendTest($recipients, $locale));
    }

    /** @param \Closure(list<string>):array{sent:list<string>,failed:array<string,string>} $send */
    private function deliver(Request $request, Response $response, \Closure $send): Response
    {
        $raw = ((array) ($request->getParsedBody() ?? []))['recipients'] ?? $this->settings->get()['recipients'];
        try {
            $recipients = UpdateSettings::normalizeRecipients(is_array($raw) ? $raw : []);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        if ($recipients === []) return Json::error($response, 'validation_failed', 'Zadejte aspoň jednoho příjemce.', 422);
        $result = $send($recipients);

        return Json::ok($response, ['sent' => $result['sent'], 'failed' => array_map(
            static fn (string $recipient, string $error): array => ['recipient' => $recipient, 'error' => $error],
            array_map('strval', array_keys($result['failed'])),
            array_values($result['failed']),
        )]);
    }

    /** @return array<string,mixed> */
    private function settingsPayload(): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT last_tick_at FROM cron_heartbeat WHERE script = ?');
        $stmt->execute(['cron-update-tasks']);
        $last = $stmt->fetchColumn();
        $lastTs = is_string($last) ? (int) strtotime($last) : null;

        return $this->settings->get() + [
            'managed'               => $this->managed->isLocked(ManagedModeGuard::CAPABILITY_SELF_UPDATE),
            'auto_unavailable'      => $this->auto->unavailableReason(),
            'timezone'              => date_default_timezone_get(),
            // Bez pravidelné úlohy se zprávy neopakují a automatická aktualizace se nespustí.
            'task_last_run_at'      => $lastTs !== null ? date(\DateTimeInterface::ATOM, $lastTs) : null,
            'task_running'          => $lastTs !== null && time() - $lastTs < 3600,
        ];
    }

    /** @param array<string,mixed> $payload */
    private function audit(Request $request, string $action, array $payload): void
    {
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER);
        $this->logger->log($action, (int) ($user['id'] ?? 0), null, null, $payload);
    }

    private function denyManaged(Response $response): ?Response
    {
        return $this->managed->deny($response, ManagedModeGuard::CAPABILITY_SELF_UPDATE);
    }

    private function isAdmin(Request $request, Response $response, ?Response &$err): bool
    {
        if (!RequestAuthorization::isSuperadmin($request)) {
            $err = Json::error($response, 'forbidden', 'Pouze admin.', 403);
            return false;
        }
        $err = null;
        return true;
    }
}
