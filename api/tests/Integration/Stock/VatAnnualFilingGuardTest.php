<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use MyInvoice\Action\Report\TaxSubmissionAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\TaxSubmissionEpoRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Epo\EpoClient;
use MyInvoice\Service\Epo\EpoDirectSubmissionService;
use MyInvoice\Service\Epo\EpoSubmissionException;
use MyInvoice\Service\Epo\EpoSubmissionService;
use MyInvoice\Service\Epo\Isds\TaxSubmissionIsdsService;
use MyInvoice\Service\Epo\TaxSubmissionDocumentService;
use MyInvoice\Service\Report\VatAnnualFilingGuard;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\DefaultSubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class VatAnnualFilingGuardTest extends StockTestCase
{
    public function testAnotherPeriodsFilingInvalidatesOnlyPreparedAnnualAmendments(): void
    {
        [$supplier, $february, $march, $originalMarch] = $this->drafts();
        $guard = $this->container->get(VatAnnualFilingGuard::class);
        $repo = $this->container->get(TaxSubmissionRepository::class);
        self::assertTrue($guard->isCurrent($supplier, $repo->find($february, $supplier)));
        $repo->markSubmitted($originalMarch, $supplier, '2100-02-01 09:00:00', 'SYNTH-MARCH-REGULAR', $this->userId);
        self::assertTrue($guard->isCurrent($supplier, $repo->find($february, $supplier)));
        $repo->markSubmitted($march, $supplier, '2100-02-03 09:00:00', 'SYNTH-MARCH-AMENDED', $this->userId);
        self::assertFalse($guard->isCurrent($supplier, $repo->find($february, $supplier)));
        self::assertTrue($guard->isCurrent($supplier, $repo->find($march, $supplier)));
        $current = $this->archive($supplier, 2, 'D', [VatAnnualFilingGuard::SUMMARY_KEY => $guard->signature($supplier, 2099, false, 2)]);
        self::assertTrue($guard->isCurrent($supplier, $repo->find($current, $supplier)));
        $legacy = $this->archive($supplier, 2, 'D');
        self::assertTrue($guard->isCurrent($supplier, $repo->find($legacy, $supplier)));
    }

    public function testArchiveMarkRequiresExternalFilingDetailsForStaleSnapshot(): void
    {
        [$supplier, $february, $march] = $this->drafts();
        $repo = $this->container->get(TaxSubmissionRepository::class);
        $repo->markSubmitted($march, $supplier, '2100-02-03 09:00:00', 'SYNTH-MARCH-AMENDED', $this->userId);
        $action = $this->container->get(TaxSubmissionAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/reports/submissions/' . $february . '/submit')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $unauthorized = $action->submit($request->withoutAttribute(AuthMiddleware::ATTR_USER), new Response(), ['id' => $february]);
        self::assertSame(403, $unauthorized->getStatusCode());
        $denied = $action->submit($request, new Response(), ['id' => $february]);
        self::assertSame(409, $denied->getStatusCode());
        self::assertStringContainsString(VatAnnualFilingGuard::ERROR_CODE, (string) $denied->getBody());
        self::assertSame('downloaded', $repo->find($february, $supplier)['status']);
        self::assertSame(200, $action->downloadXml($request->withMethod('GET'), new Response(), ['id' => $february])->getStatusCode());

        $external = $action->submit($request->withParsedBody([
            'submitted_at' => '2100-02-02 09:00:00', 'submission_ref' => 'SYNTH-FEBRUARY-AMENDED',
        ]), new Response(), ['id' => $february]);
        self::assertSame(200, $external->getStatusCode(), (string) $external->getBody());
        self::assertSame('submitted', $repo->find($february, $supplier)['status']);
    }

    public function testStaleSnapshotCannotStartEpoOrIsdsTransport(): void
    {
        [$supplier, $february, $march] = $this->drafts();
        $repo = $this->container->get(TaxSubmissionRepository::class);
        $epo = $this->container->get(TaxSubmissionEpoRepository::class);
        $client = new EpoClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]));
        $handoff = new EpoSubmissionService($this->db, $epo, $this->container->get(TaxSubmissionDocumentService::class), $client);
        $direct = $this->container->get(EpoDirectSubmissionService::class);
        $isds = $this->container->get(TaxSubmissionIsdsService::class);
        $artifacts = $this->container->get(DefaultSubmissionArtifactResolver::class);
        $validator = $this->container->get(SubmissionArtifactValidator::class);
        $sendAuthority = static fn () => $validator->assertTransportAuthority('tax_submission',
            $artifacts->resolve($supplier, 'tax_submission', $february), 'production', 'DPHDP3');
        $sendAuthority();
        $repo->markSubmitted($march, $supplier, '2100-02-03 09:00:00', 'SYNTH-MARCH-AMENDED', $this->userId);

        foreach ([
            fn () => $handoff->createHandoff($february, $supplier, $this->userId),
            fn () => $direct->test($february, $supplier, $this->userId, 0),
            fn () => $isds->enqueue($supplier, $february, $this->userId),
            $sendAuthority,
        ] as $dispatch) {
            try {
                $dispatch();
                self::fail('Připravené podání se zastaralým ročním podkladem nesmí k odeslání.');
            } catch (EpoSubmissionException|SubmissionChannelException $error) {
                self::assertSame(VatAnnualFilingGuard::ERROR_CODE, $error->errorCode);
            }
        }
    }

    private function drafts(): array
    {
        $supplier = $this->createSupplier();
        $guard = $this->container->get(VatAnnualFilingGuard::class);
        $repo = $this->container->get(TaxSubmissionRepository::class);
        $originalFebruary = $this->archive($supplier, 2, 'B');
        $originalMarch = $this->archive($supplier, 3, 'B');
        $repo->markSubmitted($originalFebruary, $supplier, '2099-03-24 09:00:00', 'SYNTH-FEBRUARY-REGULAR', $this->userId);
        $repo->markSubmitted($originalMarch, $supplier, '2100-02-01 09:00:00', 'SYNTH-MARCH-REGULAR', $this->userId);
        $february = $this->archive($supplier, 2, 'D', ['reference_submission_id' => $originalFebruary,
            VatAnnualFilingGuard::SUMMARY_KEY => $guard->signature($supplier, 2099, false, 2)]);
        $march = $this->archive($supplier, 3, 'D', ['reference_submission_id' => $originalMarch,
            VatAnnualFilingGuard::SUMMARY_KEY => $guard->signature($supplier, 2099, false, 3)]);
        return [$supplier, $february, $march, $originalMarch];
    }

    private function archive(int $supplier, int $month, string $variant, array $summary = []): int
    {
        $xml = '<Pisemnost><DPHDP3><Veta6 dan_zocelk="0" odp_zocelk="0"/></DPHDP3></Pisemnost>';
        return $this->container->get(TaxSubmissionRepository::class)->archive(
            $supplier, 'dphdp3', 2099, $month, null, $xml, $summary, 'passed', [], $this->userId, $variant, 'downloaded',
        );
    }
}
