<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Mail;

use MyInvoice\Action\Invoice\SendEmailAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\EmailProfileRepository;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\NoEmailProfileException;
use MyInvoice\Service\Mail\RateLimit\MailRateLimiter;
use MyInvoice\Service\Mail\RateLimit\MailSendCounterInterface;
use MyInvoice\Service\Supplier\SupplierCreator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * #581: odeslání bez přiřazeného a výchozího profilu (typicky přes API token) nesmí
 * spadnout na ukázkové globální SMTP, když firma má vhodný odesílací profil.
 */
#[Group('integration')]
final class EmailProfileFallbackTest extends TestCase
{
    private const COMPANY_EMAIL = 'info-581@example.test';
    private const GLOBAL_FROM = 'noreply-581@example.test';

    private ContainerInterface $container;
    private \PDO $pdo;
    private EmailProfileRepository $profiles;
    private int $supplierId;
    private int $otherSupplierId;
    private int $userId;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->profiles = $this->container->get(EmailProfileRepository::class);
        $this->pdo->beginTransaction();
        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role) VALUES (?, ?, ?, ?)')->execute([
            'profile-581-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'Profil 581', 'admin',
        ]);
        $this->userId = (int) $this->pdo->lastInsertId();
        $creator = $this->container->get(SupplierCreator::class);
        $this->supplierId = $creator->create([
            'company_name' => 'Syntetická firma 581', 'street' => 'Testovací 1',
            'city' => 'Testov', 'zip' => '10000', 'email' => self::COMPANY_EMAIL,
        ], $this->userId, false);
        $this->otherSupplierId = $creator->create([
            'company_name' => 'Cizí syntetická firma 581', 'street' => 'Testovací 2',
            'city' => 'Testov', 'zip' => '10000', 'email' => 'foreign-581@example.test',
        ], $this->userId, false);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testProfileMatchingDocumentSenderIsUsedWithoutDefaultOrBrandingProfile(): void
    {
        $other = $this->profile('other-581@example.test');
        $company = $this->profile(self::COMPANY_EMAIL);
        // Repozitář adresu normalizuje, starší řádky ale můžou mít velká písmena.
        $this->pdo->prepare('UPDATE email_profiles SET from_email = ? WHERE id = ?')->execute(['INFO-581@Example.Test', $company]);
        $brand = $this->profile('brand-581@example.test');
        self::assertNull($this->profiles->defaultProfile($this->supplierId));

        // E-mail brandingu (v kontextu `supplier.email`) má přednost, porovnání bez ohledu na velikost písmen.
        self::assertSame('brand-581@example.test', $this->sentFrom(['email' => 'BRAND-581@example.test']));
        // Jinak reply-to brandingu.
        self::assertSame('other-581@example.test', $this->sentFrom(['email' => 'nomatch@example.test', 'reply_to' => 'other-581@example.test']));
        // Jinak e-mail firmy z karty dodavatele.
        self::assertSame('INFO-581@Example.Test', $this->sentFrom(['email' => 'nomatch@example.test']));
        self::assertSame($company, $this->profiles->senderAddressProfile($this->supplierId, [])['id'] ?? null);

        // Neaktivní profil se nevybere, ani když adresa sedí.
        $this->profiles->updateProfile($this->supplierId, $company, ['is_active' => false]);
        self::assertNull($this->profiles->senderAddressProfile($this->supplierId, ['nomatch@example.test']));
        self::assertSame(self::GLOBAL_FROM, $this->sentFrom(['email' => 'nomatch@example.test']));
        self::assertNotSame($other, $brand);
    }

    public function testSoleActiveProfileReplacesGlobalSmtp(): void
    {
        $only = $this->profile('only-581@example.test');
        self::assertSame($only, $this->profiles->soleActiveProfile($this->supplierId)['id'] ?? null);
        self::assertSame('only-581@example.test', $this->sentFrom(['email' => 'nomatch@example.test']));

        // Se dvěma aktivními profily bez výchozího se nehádá, platí globální SMTP.
        $this->profile('second-581@example.test');
        self::assertNull($this->profiles->soleActiveProfile($this->supplierId));
        self::assertSame(self::GLOBAL_FROM, $this->sentFrom(['email' => 'nomatch@example.test']));
    }

    public function testRequestedProfileHasPriorityButOnlyWithinCompany(): void
    {
        $this->profile(self::COMPANY_EMAIL);
        $requested = $this->profile('requested-581@example.test');
        $foreign = $this->profile('foreign-profile-581@example.test', $this->otherSupplierId);

        self::assertSame('requested-581@example.test', $this->sentFrom([], ['requested_email_profile_id' => $requested]));
        self::assertNull($this->profiles->activeProfile($this->supplierId, $foreign));
        self::assertSame(self::COMPANY_EMAIL, $this->sentFrom([], ['requested_email_profile_id' => $foreign]));

        $this->profiles->updateProfile($this->supplierId, $requested, ['is_active' => false]);
        self::assertNull($this->profiles->activeProfile($this->supplierId, $requested));
        self::assertSame(self::COMPANY_EMAIL, $this->sentFrom([], ['requested_email_profile_id' => $requested]));
    }

    public function testSendActionRejectsForeignInactiveAndInvalidEmailProfile(): void
    {
        $inactive = $this->profile('inactive-581@example.test');
        $this->profiles->updateProfile($this->supplierId, $inactive, ['is_active' => false]);
        $foreign = $this->profile('foreign-profile-581@example.test', $this->otherSupplierId);
        $invoiceId = $this->issuedInvoice();

        foreach ([$foreign, $inactive, 'abc', -1, 999999999, ['x']] as $value) {
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/invoices/' . $invoiceId . '/send')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
                ->withParsedBody(['to' => ['client-581@example.test'], 'email_profile_id' => $value]);
            $response = ($this->container->get(SendEmailAction::class))($request, new Response(), ['id' => $invoiceId]);
            $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('validation_failed', $body['error']['code'] ?? null);
            self::assertArrayHasKey('email_profile_id', $body['error']['fields'] ?? []);
        }
        $status = $this->pdo->prepare('SELECT status FROM invoices WHERE id = ?');
        $status->execute([$invoiceId]);
        self::assertSame('issued', $status->fetchColumn());
    }

    public function testMissingProfileWithSampleGlobalSmtpFailsWithClearError(): void
    {
        // Dva aktivní profily bez výchozího a bez shody adresy: profil se nevybere.
        $this->profile('a-581@example.test');
        $this->profile('b-581@example.test');
        foreach (['smtp.example.com', 'SMTP.EXAMPLE.COM', '', null] as $host) {
            $mailer = $this->mailer($host, false);
            try {
                $this->send($mailer, ['email' => 'nomatch@example.test']);
                self::fail('Bez profilu a s ukázkovým SMTP se nesmí zkoušet připojení.');
            } catch (NoEmailProfileException $e) {
                self::assertSame(NoEmailProfileException::COMPANY_MESSAGE, $e->getMessage());
            }
        }

        // Skutečně nastavený globální SMTP i profil s vlastním SMTP pojistka nezastaví.
        $guard = new \ReflectionMethod(Mailer::class, 'assertTransportConfigured');
        $guard->invoke($this->mailer('mail.provider.example', false), null, true);
        $guard->invoke($this->mailer('smtp.example.com', false), ['transport_type' => 'smtp'], true);
        try {
            $guard->invoke($this->mailer('smtp.example.com', false), ['transport_type' => 'global'], true);
            self::fail('Profil jen s adresou odesílatele potřebuje globální SMTP.');
        } catch (NoEmailProfileException $e) {
            self::assertSame(NoEmailProfileException::GLOBAL_MESSAGE, $e->getMessage());
        }
    }

    /** @param array<string,mixed> $supplier @param array<string,mixed> $extraVars */
    private function sentFrom(array $supplier, array $extraVars = []): string
    {
        $mailer = $this->mailer('mail.provider.example', true);
        $this->send($mailer, $supplier, $extraVars);
        $transport = (new \ReflectionProperty(Mailer::class, 'transport'))->getValue($mailer);
        self::assertInstanceOf(Email::class, $transport->message);

        return $transport->message->getFrom()[0]->getAddress();
    }

    /** @param array<string,mixed> $supplier @param array<string,mixed> $extraVars */
    private function send(Mailer $mailer, array $supplier, array $extraVars = []): void
    {
        $mailer->sendTemplate('email_profile_test', 'cs', ['client-581@example.test'], [
            'supplier' => ['id' => $this->supplierId, 'company_name' => 'Syntetická firma 581'] + $supplier,
            'profile' => ['name' => 'Test', 'code' => 'test', 'from' => '-', 'reply_to' => '-', 'transport' => '-'],
        ] + $extraVars);
    }

    private function mailer(?string $host, bool $captureTransport): Mailer
    {
        $data = $this->container->get(Config::class)->all();
        $data['smtp'] = [
            'from_email' => self::GLOBAL_FROM, 'from_name' => 'Globální',
            'dkim' => ['enabled' => false], 'rate_limit' => ['enabled' => false, 'drain_on_cli' => false],
        ] + ($host !== null ? ['host' => $host, 'port' => 587] : []);
        $data['demo'] = ['enabled' => false];
        $data['app'] = ['managed' => false] + (array) ($data['app'] ?? []);
        $config = new Config($data);
        $mailer = new Mailer($config, new NullLogger(), $this->container->get(Connection::class),
            $this->container->get(EmailTemplateRepository::class), null, $this->profiles, null,
            new MailRateLimiter($config, $this->createStub(MailSendCounterInterface::class), new NullLogger()));
        // Instance bez schváleného SMTP cíle, nezávisle na stavu testovací DB.
        (new \ReflectionProperty(Mailer::class, 'instanceSmtpLoaded'))->setValue($mailer, true);
        if ($captureTransport) {
            (new \ReflectionProperty(Mailer::class, 'transport'))->setValue($mailer, new class implements TransportInterface {
                public ?Email $message = null;
                public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
                {
                    $this->message = $message instanceof Email ? $message : null;
                    return new SentMessage($message, $envelope ?? Envelope::create($message));
                }
                public function __toString(): string { return 'capture://'; }
            });
        }

        return $mailer;
    }

    private function profile(string $fromEmail, ?int $supplierId = null): int
    {
        return $this->profiles->createProfile($supplierId ?? $this->supplierId, [
            'name' => 'Profil ' . bin2hex(random_bytes(3)),
            'code' => 'itest_581_' . bin2hex(random_bytes(5)),
            'from_email' => $fromEmail,
            'is_default' => false,
        ]);
    }

    private function issuedInvoice(): int
    {
        $clientId = $this->container->get(ClientRepository::class)->create([
            'company_name' => 'Syntetický odběratel 581', 'main_email' => 'client-581@example.test',
        ], $this->supplierId);
        $currencyId = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO invoices (supplier_id, invoice_type, client_id, varsymbol, issue_date, tax_date, due_date,
                                   currency_id, language, reverse_charge, total_without_vat, total_vat, total_with_vat,
                                   status, created_by)
             VALUES (?, "invoice", ?, ?, CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), ?, "cs", 0,
                     1000, 0, 1000, "issued", ?)'
        )->execute([$this->supplierId, $clientId, 'T581' . random_int(100000, 999999), $currencyId, $this->userId]);

        return (int) $this->pdo->lastInsertId();
    }
}
