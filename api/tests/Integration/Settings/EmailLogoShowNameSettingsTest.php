<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Settings;

use MyInvoice\Action\Settings\ClientBrandingSettingsAction;
use MyInvoice\Action\Settings\EmailBrandingAction;
use MyInvoice\Action\Settings\EmailProfilesAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\BrandingProfileRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Invoice\RecurringDraftReminder;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\SupplierEmailContext;
use MyInvoice\Service\WorkReport\WorkReportLinkService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Volba `email_logo_show_name` od uložení až po kontext jednotlivých druhů e-mailů. */
#[Group('integration')]
final class EmailLogoShowNameSettingsTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private \PDO $pdo;
    private int $supplierId;
    private ?string $logoFile = null;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, 1);
        $this->pdo->exec("UPDATE supplier SET email_logo_show_name = DEFAULT WHERE id = {$this->supplierId}");
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        if ($this->logoFile !== null) @unlink($this->logoFile);
    }

    public function testDefaultsOnAndRoundTripsThroughBothEndpoints(): void
    {
        $settings = $this->container->get(SettingsAction::class);
        $branding = $this->container->get(ClientBrandingSettingsAction::class);
        self::assertTrue($this->read($branding->get($this->request(), new Response()))['email_logo_show_name']);

        $response = $branding->update($this->request()->withParsedBody(['email_logo_show_name' => false]), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse($this->read($response)['email_logo_show_name']);
        self::assertFalse($this->read($settings->getSupplier($this->request(), new Response()))['email_logo_show_name']);

        $response = $settings->updateSupplier($this->request()->withParsedBody(['email_logo_show_name' => true]), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertTrue($this->read($branding->get($this->request(), new Response()))['email_logo_show_name']);
    }

    public function testSupplierOptionReachesEveryEmailContext(): void
    {
        $this->pdo->exec("UPDATE supplier SET email_logo_show_name = 0 WHERE id = {$this->supplierId}");
        foreach ($this->contexts(['supplier_id' => $this->supplierId]) as $name => $context) {
            self::assertFalse((bool) $context['email_logo_show_name'], $name);
        }
    }

    public function testDefaultProfileOverridesSupplierInEveryEmailContext(): void
    {
        $profileId = $this->profile(false);
        $invoice = ['supplier_id' => $this->supplierId, 'branding_profile_id' => $profileId];
        foreach ($this->contexts($invoice) as $name => $context) {
            self::assertFalse((bool) $context['email_logo_show_name'], $name);
        }
        $this->setProfileOption($profileId, true);
        $this->pdo->exec("UPDATE supplier SET email_logo_show_name = 0 WHERE id = {$this->supplierId}");
        foreach ($this->contexts($invoice) as $name => $context) {
            self::assertTrue((bool) $context['email_logo_show_name'], $name);
        }
    }

    /** Od uložené volby přes rozměry loga v Maileru až po hotovou hlavičku. */
    public function testRenderedHeaderFollowsOptionAndRealLogoFile(): void
    {
        $this->pdo->exec("UPDATE supplier SET display_name = 'Firemni znacka', email_branding_enabled = 1,
            email_logo_show_name = 0, logo_path = '{$this->logo()}' WHERE id = {$this->supplierId}");
        $contexts = $this->contexts(['supplier_id' => $this->supplierId]);
        foreach ($contexts as $name => $context) {
            self::assertFalse($this->headerShowsName($context), $name);
        }
        unlink((string) $this->logoFile);
        foreach ($contexts as $name => $context) {
            self::assertTrue($this->headerShowsName($context), $name . ' bez souboru loga');
        }
    }

    public function testDelegatedRoleNeedsBrandingPermission(): void
    {
        $branding = $this->container->get(ClientBrandingSettingsAction::class);
        $request = $this->request()->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1])
            ->withParsedBody(['email_logo_show_name' => false]);
        $denied = $request->withAttribute('auth.effective_role', new EffectiveRole(101, 'Bez brandingu', 'client', true, ['settings.company' => 2]));
        self::assertSame(403, $branding->update($denied, new Response())->getStatusCode());

        $allowed = $request->withAttribute('auth.effective_role', new EffectiveRole(100, 'Branding', 'client', true, ['settings.branding' => 2]));
        $response = $branding->update($allowed, new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse($this->read($response)['email_logo_show_name']);
    }

    /** E-maily bez předané firmy (obnova hesla) berou firmu s nejnižším id. */
    public function testMailerFallbackUsesSupplierAndDefaultProfile(): void
    {
        $this->supplierId = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->pdo->exec("UPDATE supplier SET email_logo_show_name = 0, branding_profiles_enabled = 0 WHERE id = {$this->supplierId}");
        self::assertFalse((bool) $this->mailerFallback()['email_logo_show_name']);

        $profileId = $this->profile(true);
        self::assertTrue((bool) $this->mailerFallback()['email_logo_show_name']);
        $this->pdo->exec("UPDATE supplier SET email_logo_show_name = 1 WHERE id = {$this->supplierId}");
        $this->setProfileOption($profileId, false);
        self::assertFalse((bool) $this->mailerFallback()['email_logo_show_name']);
    }

    /** update() otevírá vlastní transakci, proto běží mimo transakci testu a data po sobě uklidí. */
    public function testProfileUpdateStoresOption(): void
    {
        $this->pdo->rollBack();
        $profiles = $this->container->get(BrandingProfileRepository::class);
        $supplierId = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $id = $profiles->create($supplierId, ['name' => 'Synteticky profil volby']);
        try {
            self::assertTrue($profiles->findForSupplier($id, $supplierId)['email_logo_show_name']);
            self::assertTrue($profiles->update($id, $supplierId, ['email_logo_show_name' => false]));
            self::assertFalse($profiles->findForSupplier($id, $supplierId)['email_logo_show_name']);
        } finally {
            $this->pdo->prepare('DELETE FROM branding_profiles WHERE id = ?')->execute([$id]);
        }
    }

    public function testIssuedInvoiceKeepsProfileOptionFromSnapshot(): void
    {
        $profileId = $this->profile(false);
        $method = new \ReflectionMethod(SnapshotBuilder::class, 'supplierSnapshot');
        $snapshot = $method->invoke($this->container->get(SnapshotBuilder::class), $this->supplierId, $profileId, null);
        $this->setProfileOption($profileId, true);

        $context = $this->container->get(SupplierEmailContext::class);
        $invoice = ['supplier_id' => $this->supplierId, 'branding_profile_id' => $profileId];
        self::assertFalse($context->forInvoice($invoice + ['supplier_snapshot' => $snapshot])['email_logo_show_name']);

        // Doklad vystavený před zavedením volby zůstává s názvem.
        unset($snapshot['email_logo_show_name']);
        self::assertTrue($context->forInvoice($invoice + ['supplier_snapshot' => $snapshot])['email_logo_show_name']);
    }

    public function testPreviewHidesNameForSupplierAndProfile(): void
    {
        $this->pdo->exec("UPDATE supplier SET display_name = 'Firemni znacka', email_branding_enabled = 1,
            logo_path = '{$this->logo()}' WHERE id = {$this->supplierId}");
        self::assertTrue($this->previewShowsName('Firemni znacka'));
        $this->pdo->exec("UPDATE supplier SET email_logo_show_name = 0 WHERE id = {$this->supplierId}");
        self::assertFalse($this->previewShowsName('Firemni znacka'));

        $profileId = $this->profile(true);
        self::assertTrue($this->previewShowsName('Profilova znacka'));
        $this->setProfileOption($profileId, false);
        self::assertFalse($this->previewShowsName('Profilova znacka'));
    }

    /** @param array<string,mixed> $invoice @return array<string,array<string,mixed>> */
    private function contexts(array $invoice): array
    {
        $context = $this->container->get(SupplierEmailContext::class);
        $reminder = new \ReflectionMethod(RecurringDraftReminder::class, 'loadSupplierFooter');
        $profileTest = new \ReflectionMethod(EmailProfilesAction::class, 'supplierForEmail');
        return [
            'e-mail bez dokladu' => $context->forSupplier($this->supplierId) ?? [],
            'e-mail k dokladu' => $context->forInvoice($invoice) ?? [],
            'připomínka konceptu' => $reminder->invoke($this->container->get(RecurringDraftReminder::class), $this->supplierId),
            'výkaz práce' => (new \ReflectionMethod(WorkReportLinkService::class, 'loadSupplierVars'))
                ->invoke($this->container->get(WorkReportLinkService::class), $this->supplierId),
            'zkušební e-mail' => $profileTest->invoke($this->container->get(EmailProfilesAction::class), $this->supplierId),
        ];
    }

    /** @param array<string,mixed> $supplier */
    private function headerShowsName(array $supplier): bool
    {
        $mailer = (new \ReflectionClass(Mailer::class))->newInstanceWithoutConstructor();
        $supplier = (new \ReflectionMethod(Mailer::class, 'addLogoDisplaySize'))->invoke($mailer, $supplier);
        $html = (new \ReflectionMethod(Mailer::class, 'sandboxedTwig'))->invoke($mailer)
            ->createTemplate("{% extends '_layout.html.twig' %}{% block content %}Obsah{% endblock %}")
            ->render(['locale' => 'cs', 'subject' => 'Test', 'supplier' => $supplier]);
        return str_contains($html, 'line-height:1.2;">Firemni znacka</div>');
    }

    /** @return array<string,mixed> */
    private function mailerFallback(): array
    {
        // Mailer si patičku drží v paměti, proto pokaždé nová instance.
        $mailer = (new \ReflectionClass(Mailer::class))->newInstanceWithoutConstructor();
        foreach (['db' => $this->container->get(Connection::class), 'logger' => new \Psr\Log\NullLogger()] as $name => $value) {
            (new \ReflectionProperty(Mailer::class, $name))->setValue($mailer, $value);
        }
        return (new \ReflectionMethod(Mailer::class, 'loadSupplierFooter'))->invoke($mailer) ?? [];
    }

    private function profile(bool $showName): int
    {
        $id = $this->container->get(BrandingProfileRepository::class)->create($this->supplierId, [
            'name' => 'Synteticky profil', 'display_name' => 'Profilova znacka', 'email_logo_show_name' => $showName,
        ]);
        $this->pdo->exec("UPDATE supplier SET branding_profiles_enabled = 1, default_branding_profile_id = {$id} WHERE id = {$this->supplierId}");
        return $id;
    }

    /** Přímo v SQL: update() repozitáře si otevírá vlastní transakci a test už v jedné běží. */
    private function setProfileOption(int $profileId, bool $showName): void
    {
        $this->pdo->prepare('UPDATE branding_profiles SET email_logo_show_name = ? WHERE id = ?')
            ->execute([(int) $showName, $profileId]);
    }

    private function logo(): string
    {
        $dir = RuntimePaths::storage('supplier-logos');
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $this->logoFile = $dir . "/sup-{$this->supplierId}.png";
        file_put_contents($this->logoFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        return "storage/supplier-logos/sup-{$this->supplierId}.png";
    }

    private function previewShowsName(string $name): bool
    {
        $response = $this->container->get(EmailBrandingAction::class)->preview($this->request(), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return str_contains((string) $response->getBody(), 'line-height:1.2;">' . $name . '</div>');
    }

    private function request(): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('PUT', '/api/settings/supplier')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin']);
    }

    /** @return array<string,mixed> */
    private function read(\Psr\Http\Message\ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        return (array) ($data['data'] ?? $data);
    }
}
