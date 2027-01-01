<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Mail;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Service\InstanceAdmin\NeutralSmtpTestSender;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\SmtpGreeting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

/** Server jako smtp-relay.gmail.com odmítne spojení, které se představí výchozím `[127.0.0.1]`. */
final class SmtpGreetingTest extends TestCase
{
    #[DataProvider('urls')]
    public function testDomainComesFromAppUrl(string $url, ?string $expected): void
    {
        self::assertSame($expected, SmtpGreeting::domainFromUrl($url));
    }

    public static function urls(): iterable
    {
        yield 'doména' => ['https://ucto.example.test', 'ucto.example.test'];
        yield 'port, cesta a velká písmena' => ['https://UCTO.Example.test:8443/app', 'ucto.example.test'];
        yield 'diakritika' => ['https://účto.example.test', 'xn--to-qka0f.example.test'];
        yield 'vnitřní síť .local' => ['http://ucto.local', null];
        yield 'vnitřní síť .lan' => ['http://nas.lan:8080', null];
        yield 'localhost.localdomain' => ['http://localhost.localdomain', null];
        yield 'adresa bez schématu' => ['ucto.example.test', null];
        yield 'localhost' => ['http://localhost:8080', null];
        yield 'IPv4' => ['http://192.0.2.10', null];
        yield 'IPv6' => ['http://[2001:db8::1]', null];
        yield 'nepovolený znak' => ['https://ucto_x.example.test', null];
        yield 'prázdná adresa' => ['', null];
    }

    public function testExplicitNameHasPriorityOverAppUrl(): void
    {
        $domain = static fn (string $explicit, string $url): ?string => SmtpGreeting::domain(
            new Config(['app' => ['url' => $url], 'smtp' => ['local_domain' => $explicit]]));

        self::assertSame('mail.example.test', $domain(' Mail.example.test ', 'https://ucto.example.test'));
        self::assertSame('mail.example.test', $domain('mail.example.test', 'http://localhost'));
        self::assertSame('ucto.local', $domain('ucto.local', 'http://localhost'));
        self::assertSame('ucto.example.test', $domain('', 'https://ucto.example.test'));
        self::assertSame('ucto.example.test', $domain("x.test\r\nMAIL FROM", 'https://ucto.example.test'));
        self::assertNull($domain('', 'http://localhost'));
    }

    #[DataProvider('profiles')]
    public function testEverySmtpPathIntroducesItselfByAppDomain(?array $profile, ?array $instance): void
    {
        self::assertSame('ucto.example.test', $this->transport('https://ucto.example.test', $profile, $instance)->getLocalDomain());
    }

    public static function profiles(): iterable
    {
        yield 'profil s vlastním SMTP' => [
            ['transport_type' => 'smtp', 'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'tls'], null];
        yield 'globální konfigurace' => [null, null];
        yield 'SMTP instance' => [null, [
            'host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => 'synthetic']];
    }

    public function testWithoutUsableDomainLibraryDefaultStays(): void
    {
        self::assertSame('[127.0.0.1]', $this->transport('http://localhost', null, null)->getLocalDomain());
        self::assertSame('[127.0.0.1]', NeutralSmtpTestSender::transport([
            'host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => 'synthetic',
        ])->getLocalDomain());
    }

    /** Odeslání pošty musí vyhodit výjimku i s odpovědí serveru, ať ji volající vypíše jakkoli. */
    public function testSendingErrorKeepsOriginalServerReply(): void
    {
        $reply = new TransportException('Expected response code "250" but got code "421", with message "421-4.7.0 Try again later".', 421);
        $wrapped = new TransportException('TLS required but neither TLS or STARTTLS are in use.', 5, $reply);
        $wrapped->appendDebug('přepis komunikace');

        $thrown = $this->sendFailingWith($wrapped);

        self::assertStringContainsString('TLS required', $thrown->getMessage());
        self::assertStringContainsString('421-4.7.0 Try again later', $thrown->getMessage());
        self::assertSame($wrapped, $thrown->getPrevious());
        self::assertSame(5, $thrown->getCode());
        self::assertSame('přepis komunikace', $thrown->getDebug());
    }

    public function testErrorWithoutTransportCauseIsUnchanged(): void
    {
        $plain = new TransportException('Connection refused');
        self::assertSame($plain, $this->sendFailingWith($plain));

        // Text výjimky mimo odesílání pošty se k hlášce nepřidává.
        $unrelated = new TransportException('Odeslání selhalo.', 0, new \RuntimeException('interní podrobnost'));
        self::assertSame($unrelated, $this->sendFailingWith($unrelated));
    }

    /** Upozornění na limit chybu nevyhazuje, odpověď serveru musí být v logu. */
    public function testPlainAlertLogsOriginalServerReply(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('mail.rate_limit_alert_failed',
            self::callback(static fn (array $context): bool => str_contains($context['error'], '421-4.7.0 Try again later')));
        $mailer = $this->failingMailer(new TransportException('TLS required', 0, new TransportException('421-4.7.0 Try again later')), $logger);

        self::assertFalse((new \ReflectionMethod($mailer, 'sendPlainAlert'))->invoke($mailer, 'admin@example.test', 'Test', 'Test'));
    }

    private function failingMailer(TransportException $failure, LoggerInterface $logger): Mailer
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willThrowException($failure);
        $templates = $this->createStub(EmailTemplateRepository::class);
        $templates->method('find')->willReturn(['id' => 1, 'code' => 'invoice_send', 'locale' => 'cs', 'subject' => 'Test',
            'body_html' => '<p>Test</p>', 'body_text' => 'Test', 'updated_at' => '2026-06-02 12:00:00']);
        $mailer = new Mailer(new Config(['smtp' => ['host' => 'smtp.example.test', 'from_email' => 'noreply@example.test',
            'from_name' => 'Test', 'dkim' => ['enabled' => false]]]), $logger, $this->createStub(Connection::class), $templates);
        (new \ReflectionProperty(Mailer::class, 'transport'))->setValue($mailer, $transport);

        return $mailer;
    }

    private function sendFailingWith(TransportException $failure): TransportException
    {
        $mailer = $this->failingMailer($failure, new NullLogger());
        try {
            $mailer->sendTemplate('invoice_send', 'cs', ['client@example.test'], [
                'supplier' => ['id' => 1, 'company_name' => 'Syntetická firma', 'display_name' => 'Syntetická firma', 'email_branding_enabled' => false],
            ]);
        } catch (TransportException $e) {
            return $e;
        }
        self::fail('Odeslání mělo skončit chybou transportu.');
    }

    private function transport(string $appUrl, ?array $profile, ?array $instance): EsmtpTransport
    {
        $class = new \ReflectionClass(Mailer::class);
        $mailer = $class->newInstanceWithoutConstructor();
        $class->getProperty('config')->setValue($mailer, new Config([
            'app' => ['url' => $appUrl],
            'smtp' => ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls'],
        ]));
        $class->getProperty('logger')->setValue($mailer, new NullLogger());
        $class->getProperty('instanceSmtpLoaded')->setValue($mailer, true);
        $class->getProperty('instanceSmtp')->setValue($mailer, $instance);
        $transport = $class->getMethod('buildTransport')->invoke($mailer, $profile);
        self::assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }
}
