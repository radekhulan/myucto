<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Update;

use MyInvoice\Action\Admin\UpdateAction;
use MyInvoice\Action\System\WhatsNewAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class UpdateApiTest extends TestCase
{
    private Connection $db;
    private UpdateAction $update;
    private WhatsNewAction $news;
    private int $userId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) self::markTestSkipped('cfg.php neexistuje.');
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->update = $container->get(UpdateAction::class);
        $this->news = $container->get(WhatsNewAction::class);
        $this->userId = (int) $this->db->pdo()->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        if ($this->userId === 0) self::markTestSkipped('Chybí uživatel.');
        $this->db->pdo()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
            $this->db->close();
        }
    }

    /** @param array<string,mixed> $query */
    private function request(bool $superadmin, array $query = [], mixed $body = null): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withQueryParams($query)->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $superadmin ? 'admin' : 'accountant',
                'role_type' => $superadmin ? 'superadmin' : 'staff', 'email' => 'x@example.test']);
    }

    /** @return array<string,mixed> */
    private static function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    public function testAdministrationIsSuperadminOnly(): void
    {
        foreach (['changes', 'history', 'settings', 'saveSettings', 'testSettings'] as $method) {
            self::assertSame(403, $this->update->$method($this->request(false), new Response())->getStatusCode(), $method);
        }
        self::assertSame(403, $this->update->sendRun($this->request(false), new Response(), ['id' => '1'])->getStatusCode());
    }

    public function testChangesAndSettings(): void
    {
        $changes = self::body($this->update->changes($this->request(true, ['from' => '7.18.0', 'to' => '7.18.3']), new Response()));
        self::assertSame(['7.18.3', '7.18.2', '7.18.1'], array_column($changes['releases'], 'version'));
        self::assertSame(422, $this->update->changes($this->request(true, ['from' => '../x']), new Response())->getStatusCode());

        $settings = self::body($this->update->settings($this->request(true), new Response()));
        self::assertFalse($settings['notify_available']);
        self::assertFalse($settings['auto_enabled']);
        self::assertSame(422, $this->update->saveSettings($this->request(true, [], ['notify_failed' => true, 'recipients' => []]), new Response())->getStatusCode());
        self::assertSame(422, $this->update->saveSettings($this->request(true, [], ['auto_enabled' => true]), new Response())->getStatusCode(), 'Mimo Docker automatiku zapnout nejde.');
        $saved = self::body($this->update->saveSettings($this->request(true, [], ['notify_failed' => true, 'recipients' => ['it@example.test']]), new Response()));
        self::assertSame(['it@example.test'], $saved['recipients']);
        self::assertSame(404, $this->update->sendRun($this->request(true, [], []), new Response(), ['id' => '999999999'])->getStatusCode());
    }

    public function testWhatsNewStartsQuietForNewUserAndCountsReleasesSinceLastSeen(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("DELETE FROM user_preferences WHERE user_id = ? AND pref_key = 'whats_new.seen'")->execute([$this->userId]);
        $first = self::body($this->news->show($this->request(false), new Response()));
        self::assertSame(0, $first['unseen_count']);
        self::assertSame($first['current'], $first['seen']);

        $pdo->prepare("UPDATE user_preferences SET payload = '{\"version\":\"7.18.1\"}' WHERE user_id = ? AND pref_key = 'whats_new.seen'")->execute([$this->userId]);
        $next = self::body($this->news->show($this->request(false, ['limit' => '1']), new Response()));
        self::assertGreaterThanOrEqual(2, $next['unseen_count']);
        self::assertCount(1, $next['releases']);

        $this->news->seen($this->request(false), new Response());
        self::assertSame(0, self::body($this->news->show($this->request(false), new Response()))['unseen_count']);
    }

    public function testInstallationInstructionsAreOnlyForAdministrator(): void
    {
        $notes = fn (bool $admin): string => implode("\n", array_column(
            self::body($this->news->show($this->request($admin, ['limit' => '100']), new Response()))['releases'], 'notes_md'));
        self::assertStringContainsString('### Aktualizace vlastní instalace', $notes(true));
        self::assertStringNotContainsString('### Aktualizace vlastní instalace', $notes(false));
    }
}
