<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission\Jmhz;

use MyInvoice\Action\Payroll\PayrollJmhzTransportAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollImportedJmhzProtocolRepository;
use MyInvoice\Repository\Payroll\PayrollObligationSubjectRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionManualAcceptanceRepository;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionManualAcceptanceReader;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionInboxRepository;
use MyInvoice\Repository\Payroll\PayrollModuleStateRepository;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollProductionGate;
use MyInvoice\Service\Payroll\PayrollProductionGateException;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchService;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolExplainer;
use MyInvoice\Service\Payroll\Submission\PayrollObligationSubjectResolver;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationTransportService;
use MyInvoice\Service\Payroll\Submission\Vrep\CsszFormVrepTransportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchOutcome;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionAttemptDeletionService;

final class PayrollJmhzTransportQualificationGateTest extends TestCase
{
    public function testUnqualifiedProductionJmhzDispatchIsRejected(): void
    {
        $dispatch = $this->createMock(JmhzDispatchService::class);
        $dispatch->expects(self::never())->method('send');
        $access = $this->createStub(PayrollModuleAccess::class);
        $access->method('isEnabled')->willReturn(true);
        // SKUTEČNÁ brána, ne mock: `PayrollProductionGate` je final a BypassFinals
        // odstraňuje `final` jen při načtení třídy. V plné sadě ji stihne načíst
        // dřívější test, takže `allowPaths()` tady přijde pozdě a zdvojení skončí
        // na ClassIsFinalException — což se při běhu s `--filter` neprojeví.
        // Nepotřebujeme ho: firma s nedokončeným nastavením zamítne produkční
        // prostředí sama.
        $states = $this->createStub(PayrollModuleStateRepository::class);
        $states->method('get')->willReturn(['status' => 'setup']);
        $gate = new PayrollProductionGate($states);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/payroll/submissions/42/transport/send')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 11)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 9, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withHeader('Idempotency-Key', 'production-must-not-run')
            ->withParsedBody([
                'environment' => 'production',
                'variable_symbol' => '1234567890',
            ]);
        $action = new PayrollJmhzTransportAction(
            $dispatch,
            new JmhzProtocolExplainer(),
            $this->createStub(PayrollSubmissionTransportAttemptRepository::class),
            $access,
            $gate,
            // Mazání pokusu i audit test nezajímají — brána kvalifikace se ptá
            // dřív, než se na ně vůbec dojde. Skutečná instance nad atrapami,
            // aby kvůli testu nemusela služba do seznamu bypass-finals.
            new PayrollSubmissionAttemptDeletionService(
                $this->createStub(PayrollSubmissionTransportAttemptRepository::class),
            ),
            $this->createStub(ActivityLogger::class),
            $this->createStub(IpMatcher::class),
            // Stejný důvod jako u mazání pokusu: skutečná instance nad atrapou
            // spojení, aby kvůli testu nemusel repozitář do seznamu bypass-finals.
            new PayrollImportedJmhzProtocolRepository($this->createStub(Connection::class)),
            new PayrollSubmissionManualAcceptanceReader(
                new PayrollSubmissionManualAcceptanceRepository($this->createStub(Connection::class)),
            ),
            new SubmissionInboxRepository($this->createStub(Connection::class)),
            new PayrollObligationSubjectResolver(
                new PayrollObligationSubjectRepository($this->createStub(Connection::class)),
            ),
            $this->createStub(PayrollRegistrationTransportService::class),
            $this->createStub(CsszFormVrepTransportService::class),
        );

        $response = $action->send(
            $request,
            new Response(),
            ['submissionId' => '42'],
        );
        $payload = json_decode((string) $response->getBody(), true);

        self::assertSame(409, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertSame(
            PayrollProductionGateException::ERROR_CODE,
            $payload['error']['code'] ?? null,
        );
    }

    public function testJmhzDispatchWithoutEnvironmentIsRejected(): void
    {
        $dispatch = $this->createMock(JmhzDispatchService::class);
        $dispatch->expects(self::never())->method('send');
        $access = $this->createStub(PayrollModuleAccess::class);
        $access->method('isEnabled')->willReturn(true);
        $states = $this->createStub(PayrollModuleStateRepository::class);
        $states->method('get')->willReturn(['status' => 'active']);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/payroll/submissions/42/transport/send')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 11)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 9, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withHeader('Idempotency-Key', 'environment-must-be-explicit')
            ->withParsedBody(['variable_symbol' => '1234567890']);
        $action = new PayrollJmhzTransportAction(
            $dispatch,
            new JmhzProtocolExplainer(),
            $this->createStub(PayrollSubmissionTransportAttemptRepository::class),
            $access,
            new PayrollProductionGate($states),
            new PayrollSubmissionAttemptDeletionService(
                $this->createStub(PayrollSubmissionTransportAttemptRepository::class),
            ),
            $this->createStub(ActivityLogger::class),
            $this->createStub(IpMatcher::class),
            new PayrollImportedJmhzProtocolRepository($this->createStub(Connection::class)),
            new PayrollSubmissionManualAcceptanceReader(
                new PayrollSubmissionManualAcceptanceRepository($this->createStub(Connection::class)),
            ),
            new SubmissionInboxRepository($this->createStub(Connection::class)),
            new PayrollObligationSubjectResolver(
                new PayrollObligationSubjectRepository($this->createStub(Connection::class)),
            ),
            $this->createStub(PayrollRegistrationTransportService::class),
            $this->createStub(CsszFormVrepTransportService::class),
        );

        $response = $action->send($request, new Response(), ['submissionId' => '42']);
        $payload = json_decode((string) $response->getBody(), true);

        self::assertSame(400, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertSame('environment_required', $payload['error']['code'] ?? null);
    }

    /**
     * Historie slévá pokusy všech agend. Kdyby se na výsledek registrace ptala
     * služba JMHZ, hledala by variabilní symbol v jiné datové větě a skončila chybou.
     *
     * @return iterable<string,array{?string,string}>
     */
    public static function agendaTransports(): iterable
    {
        yield 'měsíční hlášení' => ['JMHZ25', 'jmhz'];
        yield 'přihláška zaměstnance' => ['REGZEC25', 'registration'];
        yield 'částečné přihlášení' => ['PREZEC26', 'registration'];
        yield 'nemocenské' => ['NEMPRI', 'form'];
        yield 'hlášení o ukončení neschopnosti' => ['HZUPN', 'form'];
        yield 'sleva na pojistném' => ['OZUSPOJ', 'form'];
        yield 'osiřelý pokus' => [null, 'jmhz'];
    }

    #[DataProvider('agendaTransports')]
    public function testResultIsAskedThroughTheTransportOfTheAgenda(?string $agenda, string $expected): void
    {
        $services = [
            'jmhz' => $this->createMock(JmhzDispatchService::class),
            'registration' => $this->createMock(PayrollRegistrationTransportService::class),
            'form' => $this->createMock(CsszFormVrepTransportService::class),
        ];
        foreach ($services as $name => $service) {
            $service->expects($name === $expected ? self::once() : self::never())
                ->method('poll')
                ->willReturn(new JmhzDispatchOutcome(['id' => 5, 'status' => 'awaiting_protocol']));
            $service->expects($name === $expected ? self::once() : self::never())
                ->method('close')
                ->willReturn(['closed' => true, 'already_closed' => false, 'attempt' => ['id' => 5]]);
        }
        $attempts = $this->createStub(PayrollSubmissionTransportAttemptRepository::class);
        $attempts->method('agendaCode')->willReturn($agenda);
        $access = $this->createStub(PayrollModuleAccess::class);
        $access->method('isEnabled')->willReturn(true);
        $states = $this->createStub(PayrollModuleStateRepository::class);
        $states->method('get')->willReturn(['status' => 'active']);
        $connection = $this->createStub(Connection::class);
        $action = new PayrollJmhzTransportAction(
            $services['jmhz'],
            new JmhzProtocolExplainer(),
            $attempts,
            $access,
            new PayrollProductionGate($states),
            new PayrollSubmissionAttemptDeletionService($attempts),
            $this->createStub(ActivityLogger::class),
            $this->createStub(IpMatcher::class),
            new PayrollImportedJmhzProtocolRepository($connection),
            new PayrollSubmissionManualAcceptanceReader(
                new PayrollSubmissionManualAcceptanceRepository($connection),
            ),
            new SubmissionInboxRepository($connection),
            new PayrollObligationSubjectResolver(new PayrollObligationSubjectRepository($connection)),
            $services['registration'],
            $services['form'],
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/payroll/submissions/transport/5/poll')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 11)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 9, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody(['environment' => 'test']);

        self::assertSame(200, $action->poll($request, new Response(), ['attemptId' => '5'])->getStatusCode());
        self::assertSame(200, $action->close($request, new Response(), ['attemptId' => '5'])->getStatusCode());
    }
}
