<?php

declare(strict_types=1);

namespace MyInvoice\Action\System;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\System\ManagedModeGuard;
use MyInvoice\Service\Update\ReleaseHistoryService;
use MyInvoice\Service\Update\ReleaseNotes;
use MyInvoice\Service\Update\VersionService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * „Co je nového“ pro přihlášeného uživatele.
 *
 *   GET  /api/whats-new       — vydání do běžící verze a počet těch, která uživatel ještě neviděl
 *   POST /api/whats-new/seen  — uživatel novinky běžící verze viděl
 *
 * Nový uživatel začíná bez upozornění: bez uložené verze se za viděnou bere běžící.
 */
final class WhatsNewAction
{
    private const PREFERENCE_KEY = 'whats_new.seen';

    public function __construct(
        private readonly Connection $db,
        private readonly VersionService $version,
        private readonly ReleaseHistoryService $history,
        private readonly ManagedModeGuard $managed,
    ) {}

    public function show(Request $request, Response $response): Response
    {
        $current = $this->version->getCurrentVersion();
        $userId = $this->userId($request);
        $seen = $this->seenVersion($userId);
        if ($seen === null && ReleaseNotes::isVersion($current)) {
            $this->remember($userId, $current);
            $seen = $current;
        }

        $releases = array_values(array_filter(
            $this->history->all(),
            static fn (array $r): bool => version_compare($r['version'], $current, '<='),
        ));
        $unseen = $seen === null ? 0 : count(array_filter(
            $releases,
            static fn (array $r): bool => version_compare($r['version'], $seen, '>'),
        ));
        $query = $request->getQueryParams();
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        // Postup aktualizace patří jen tomu, kdo ji opravdu dělá.
        $forAdmin = RequestAuthorization::isSuperadmin($request)
            && !$this->managed->isLocked(ManagedModeGuard::CAPABILITY_SELF_UPDATE);

        return Json::ok($response, [
            'current'      => $current,
            'seen'         => $seen,
            'unseen_count' => $unseen,
            'total'        => count($releases),
            'releases'     => array_map(static fn (array $r): array => [
                'version'      => $r['version'],
                'published_at' => $r['published_at'],
                'summary'      => $r['summary'],
                'notes_md'     => $forAdmin ? $r['notes_md'] : ReleaseNotes::forUsers($r['notes_md']),
                'url'          => $r['url'],
            ], array_slice($releases, $offset, $limit)),
        ]);
    }

    public function seen(Request $request, Response $response): Response
    {
        $current = $this->version->getCurrentVersion();
        if (ReleaseNotes::isVersion($current)) $this->remember($this->userId($request), $current);

        return Json::ok($response, ['seen' => $current]);
    }

    private function seenVersion(int $userId): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT payload FROM user_preferences WHERE user_id = ? AND pref_key = ?');
        $stmt->execute([$userId, self::PREFERENCE_KEY]);
        $version = json_decode((string) $stmt->fetchColumn(), true)['version'] ?? null;

        return is_string($version) && ReleaseNotes::isVersion($version) ? $version : null;
    }

    private function remember(int $userId, string $version): void
    {
        $this->db->pdo()->prepare('INSERT INTO user_preferences (user_id, pref_key, payload) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE payload = VALUES(payload)')
            ->execute([$userId, self::PREFERENCE_KEY, json_encode(['version' => $version])]);
    }

    private function userId(Request $request): int
    {
        return (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER))['id'] ?? 0);
    }
}
