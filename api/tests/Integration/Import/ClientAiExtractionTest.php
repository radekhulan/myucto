<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Action\Admin\Import\AiExtractPdfAction;
use MyInvoice\Action\Admin\Import\AiProviderCredentialsAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Action\Auth\MeAction;
use MyInvoice\Infrastructure\Cache\EntityCache;
use MyInvoice\Infrastructure\Cache\RedisFactory;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\WriteWatcher;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\PermissionCatalog;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Service\Import\ClientAiExtractionPolicy;
use MyInvoice\Service\Import\ClientAiExtractionQuota;
use MyInvoice\Service\Import\LlmGatewayInterface;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\Stream;
use Slim\Psr7\UploadedFile;

#[Group('integration')]
final class ClientAiExtractionTest extends StockTestCase
{
    private int $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sid = $this->createSupplier();
        $this->db->pdo()->prepare("UPDATE supplier SET ai_provider = 'gemini', client_ai_extraction_enabled = 0, gemini_api_key_enc = NULL, ic = '12345679' WHERE id = ?")
            ->execute([$this->sid]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->supplierIds as $sid) {
                $this->db->pdo()->prepare('DELETE FROM purchase_invoice_counters WHERE supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    public function testClientCannotExtractUntilCompanyEnablesOwnSelectedProvider(): void
    {
        $request = $this->request();
        $action = $this->container->get(AiExtractPdfAction::class);
        self::assertSame(403, $action($request, new Response())->getStatusCode());
        $this->enable();
        self::assertSame(422, $action($request, new Response())->getStatusCode(), 'Zapnutí bez vlastního klíče nestačí.');
        $other = $this->createSupplier();
        $this->db->pdo()->prepare('UPDATE supplier SET gemini_api_key_enc = ? WHERE id = ?')->execute([
            $this->container->get(SecretEncryption::class)->encrypt('synthetic-other-company-key'), $other,
        ]);
        self::assertSame(422, $action($request, new Response())->getStatusCode(), 'Klíč jiné firmy se nepoužije.');
        $this->configure();
        self::assertSame(400, $action($request, new Response())->getStatusCode(), 'Oprávněný klient projde až na validaci souboru.');
    }

    public function testSupplierClientRoleOverrideStillRequiresCompanyOptIn(): void
    {
        $request = $this->request()->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
        $res = ($this->container->get(AiExtractPdfAction::class))($request, new Response());
        self::assertSame(403, $res->getStatusCode());
        self::assertSame('client_ai_extraction_disabled', json_decode((string) $res->getBody(), true)['error']['code']);
    }

    #[DataProvider('missingPermissions')]
    public function testClientNeedsWriteRightsToExtractCreateAndReview(string $permission, int $level): void
    {
        $this->configure();
        $permissions = (new PermissionCatalog())->legacyPreset('client');
        $permissions[$permission] = $level;
        $request = $this->request(new EffectiveRole(101, 'Synthetic client', 'client', true, $permissions));
        self::assertSame(403, ($this->container->get(AiExtractPdfAction::class))($request, new Response())->getStatusCode());
        self::assertSame(403, $this->container->get(AiProviderCredentialsAction::class)->extractionStatus($request, new Response())->getStatusCode());
    }

    public static function missingPermissions(): iterable
    {
        yield 'extraction read only' => ['purchase_invoices.extract', 1];
        yield 'create read only' => ['purchase_invoices.create', 1];
        yield 'review read only' => ['purchase_invoices', 1];
    }

    public function testSafeStatusShowsDisabledWithoutReturningCredentials(): void
    {
        $res = $this->container->get(AiProviderCredentialsAction::class)->extractionStatus($this->request(), new Response());
        self::assertSame(200, $res->getStatusCode());
        $body = json_decode((string) $res->getBody(), true);
        self::assertFalse($body['client_ai_extraction_enabled']);
        self::assertSame(['configured', 'default_model', 'models', 'allowed_models'], array_keys($body['providers']['gemini']));
        self::assertFalse($body['providers']['gemini']['configured']);
    }

    public function testIssuedStatusRetainsIndependentInvoiceCreatePermission(): void
    {
        $request = $this->request(new EffectiveRole(106, 'Issued client', 'client', true, ['invoices' => 2, 'invoices.create' => 2]));
        $action = $this->container->get(AiProviderCredentialsAction::class);
        self::assertSame(403, $action->extractionStatus($request, new Response())->getStatusCode());
        $issued = $request->withUri($request->getUri()->withPath('/api/admin/imports/ai-extract-pdf-issued/status'));
        self::assertSame(200, $action->issuedExtractionStatus($issued, new Response())->getStatusCode());
        self::assertSame(403, $action->extractionStatus($issued, new Response())->getStatusCode(), 'URL nesmí měnit oprávnění routované metody.');
    }

    public function testClientCannotEnableItselfEvenWithDelegatedSettingsWrite(): void
    {
        $permissions = (new PermissionCatalog())->legacyPreset('client');
        $permissions['settings.company.write'] = 2;
        $permissions['settings.ai_provider'] = 2;
        $req = $this->request(new EffectiveRole(102, 'Delegated client', 'client', true, $permissions))
            ->withParsedBody(['client_ai_extraction_enabled' => true]);
        $res = $this->container->get(SettingsAction::class)->updateSupplier($req, new Response());
        self::assertSame(403, $res->getStatusCode());
        self::assertFalse($this->container->get(ClientAiExtractionPolicy::class)->supplierState($this->sid)['client_ai_extraction_enabled']);
    }

    public function testStaffCanEnableAndDisableClientExtraction(): void
    {
        $action = $this->container->get(SettingsAction::class);
        $req = $this->request(new EffectiveRole(103, 'Superadmin', 'superadmin', true, [], 'superadmin'));
        foreach ([true, false] as $value) {
            $res = $action->updateSupplier($req->withParsedBody(['client_ai_extraction_enabled' => $value]), new Response());
            self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
            self::assertSame($value, json_decode((string) $res->getBody(), true)['client_ai_extraction_enabled']);
        }
    }

    public function testAccountantRetainsAccessWithoutClientEnableOrKey(): void
    {
        $request = $this->request(new EffectiveRole(104, 'Accountant', 'staff', true, (new PermissionCatalog())->legacyPreset('accountant')));
        self::assertSame(400, ($this->container->get(AiExtractPdfAction::class))($request, new Response())->getStatusCode());
    }

    #[DataProvider('invalidLimits')]
    public function testMonthlyLimitRequiresIntegerWithinRange(mixed $value): void
    {
        $req = $this->request(new EffectiveRole(103, 'Superadmin', 'superadmin', true, [], 'superadmin'))
            ->withParsedBody(['client_ai_extraction_monthly_limit' => $value]);
        self::assertSame(400, $this->container->get(SettingsAction::class)->updateSupplier($req, new Response())->getStatusCode());
    }

    public static function invalidLimits(): iterable
    {
        foreach ([-1, 100001, 1.5, '100', null, true] as $value) {
            yield [ $value ];
        }
    }

    public function testMonthlyLimitCanBeSetToZeroButClientAndStaffWithoutAiWriteCannotChangeIt(): void
    {
        $action = $this->container->get(SettingsAction::class);
        $req = $this->request(new EffectiveRole(103, 'Superadmin', 'superadmin', true, [], 'superadmin'));
        foreach ([0, 100000] as $limit) {
            $res = $action->updateSupplier($req->withParsedBody(['client_ai_extraction_monthly_limit' => $limit]), new Response());
            self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
            self::assertSame($limit, json_decode((string) $res->getBody(), true)['client_ai_extraction_monthly_limit']);
        }
        foreach (['client', 'staff'] as $type) {
            $permissions = ['settings.company.write' => 2, 'settings.ai_provider' => $type === 'client' ? 2 : 1];
            $req = $this->request(new EffectiveRole(107, 'Delegated role', $type, true, $permissions))
                ->withParsedBody(['client_ai_extraction_monthly_limit' => 50]);
            self::assertSame(403, $action->updateSupplier($req, new Response())->getStatusCode());
        }
    }

    public function testEnabledSettingInvalidatesActiveMeSupplierCache(): void
    {
        $reflection = new \ReflectionClass(EntityCache::class);
        $cache = $reflection->newInstanceWithoutConstructor();
        $config = new Config(['redis' => ['enabled' => false]]);
        foreach (['enabled' => true, 'ttl' => 300, 'redis' => new RedisFactory($config), 'config' => $config] as $name => $value) {
            $reflection->getProperty($name)->setValue($cache, $value);
        }
        $me = $this->rebuild($this->container->get(MeAction::class), ['cache' => $cache]);
        $request = $this->request()->withAttribute(AuthMiddleware::ATTR_USER, [
            'id' => $this->userId, 'role' => 'admin', 'is_superadmin' => true,
        ]);
        $read = function () use ($me, $request): array {
            $body = json_decode((string) $me($request, new Response())->getBody(), true);
            return array_values(array_filter($body['suppliers'], fn (array $s): bool => $s['id'] === $this->sid))[0];
        };
        WriteWatcher::attach($cache);
        try {
            self::assertFalse($read()['client_ai_extraction_enabled']);
            self::assertNotEmpty($reflection->getProperty('memo')->getValue($cache), 'Test musí používat aktivní cache.');
            $req = $this->request(new EffectiveRole(103, 'Superadmin', 'superadmin', true, [], 'superadmin'));
            $res = $this->container->get(SettingsAction::class)->updateSupplier($req->withParsedBody(['client_ai_extraction_enabled' => true]), new Response());
            self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
            self::assertTrue($read()['client_ai_extraction_enabled']);
            $res = $this->container->get(SettingsAction::class)->updateSupplier($req->withParsedBody(['client_ai_extraction_enabled' => false]), new Response());
            self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
            self::assertFalse($read()['client_ai_extraction_enabled']);
        } finally {
            WriteWatcher::detach();
        }
    }

    public function testInvalidUploadAndDeniedRequestDoNotConsumeQuota(): void
    {
        $this->configure();
        $action = $this->container->get(AiExtractPdfAction::class);
        self::assertSame(400, $action($this->request(), new Response())->getStatusCode());
        $stream = new Stream(fopen('php://temp', 'w+'));
        $stream->write('this is not a document');
        $stream->rewind();
        $invalid = $this->request()->withUploadedFiles(['pdf' => new UploadedFile($stream, 'invalid.pdf', 'application/pdf', $stream->getSize(), UPLOAD_ERR_OK)]);
        self::assertSame(400, $action($invalid, new Response())->getStatusCode());
        $denied = $this->request(new EffectiveRole(108, 'Denied client', 'client', true, []));
        self::assertSame(403, $action($this->upload($denied), new Response())->getStatusCode());
        self::assertSame(0, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
    }

    public function testScannedBundleCallsBoundaryModelOnlyWhenExplicitlyRequested(): void
    {
        $this->configure();
        $pdf = new \Mpdf\Mpdf(['tempDir' => sys_get_temp_dir(), ...\MyInvoice\Service\Pdf\MpdfFontConfig::options()]);
        foreach (['Faktura A', 'Detail tankovani', 'Faktura B'] as $index => $heading) {
            $scan = imagecreatetruecolor(480, 160);
            imagefill($scan, 0, 0, imagecolorallocate($scan, 255, 255, 255));
            imagestring($scan, 5, 20, 40, $heading, imagecolorallocate($scan, 0, 0, 0));
            ob_start();
            imagepng($scan);
            $image = base64_encode((string) ob_get_clean());
            if ($index > 0) $pdf->AddPage();
            $pdf->WriteHTML('<img src="data:image/png;base64,' . $image . '">');
        }
        $bytes = $pdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        $gateway = $this->createMock(\MyInvoice\Service\Import\PdfBundleBoundaryGateway::class);
        $gateway->expects(self::once())->method('detectPdfBundle')->with($this->sid, $bytes, 3)
            ->willReturn(['ok' => true, 'text' => '{"starts":[1,3],"uncertain":false}']);
        $detector = new \MyInvoice\Service\Import\AiPdfBundleBoundaryDetector(
            $this->container->get(\MyInvoice\Service\Import\PurchaseInvoicePdfSplitter::class), $gateway,
        );
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['bundleDetector' => $detector]);
        $upload = function (array $query) use ($bytes) {
            $stream = new Stream(fopen('php://temp', 'w+'));
            $stream->write($bytes);
            $stream->rewind();
            return $this->request()->withQueryParams($query)->withUploadedFiles([
                'pdf' => new UploadedFile($stream, 'synthetic-scan.pdf', 'application/pdf', strlen($bytes), UPLOAD_ERR_OK),
            ]);
        };
        $local = $action($upload(['pdf_page_plan' => '1']), new Response());
        self::assertTrue(json_decode((string) $local->getBody(), true)['uncertain']);
        self::assertSame(0, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
        $ai = $action($upload(['pdf_page_plan' => '1', 'pdf_page_ai' => '1']), new Response());
        self::assertSame(200, $ai->getStatusCode());
        self::assertSame(['page_count' => 3, 'ranges' => ['1-2', '3'], 'uncertain' => false, 'splittable' => true],
            json_decode((string) $ai->getBody(), true));
        self::assertSame(1, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM purchase_invoices WHERE supplier_id = ' . $this->sid)->fetchColumn());
    }

    public function testPdfPlanIsLocalAndSplitRetrySkipsTheCompletedPart(): void
    {
        $this->configure();
        $this->client($this->sid, 'Synthetic AI vendor');
        $pdf = new \Mpdf\Mpdf(['tempDir' => sys_get_temp_dir(), ...\MyInvoice\Service\Pdf\MpdfFontConfig::options()]);
        foreach (['Faktura SYN-1001', 'Soupis tankování', 'Faktura SYN-1002'] as $index => $heading) {
            if ($index > 0) $pdf->AddPage();
            $pdf->WriteHTML('<p>' . $heading . '</p>');
        }
        $bytes = $pdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        $upload = function (array $query = [], array $body = []) use ($bytes) {
            $stream = new Stream(fopen('php://temp', 'w+'));
            $stream->write($bytes);
            $stream->rewind();
            return $this->request()->withQueryParams($query)->withParsedBody($body)
                ->withUploadedFiles(['pdf' => new UploadedFile($stream, 'synthetic-bundle.pdf', 'application/pdf', strlen($bytes), UPLOAD_ERR_OK)]);
        };

        $provider = $this->createMock(LlmGatewayInterface::class);
        $provider->method('strongerModel')->willReturn(null);
        $call = 0;
        $provider->expects(self::exactly(3))->method('extractInvoice')->willReturnCallback(function (int $_, string $part) use (&$call): array {
            $parsed = (new \Smalot\PdfParser\Parser())->parseContent($part);
            ++$call;
            self::assertCount($call === 1 ? 2 : 1, $parsed->getPages());
            self::assertStringContainsString($call === 1 ? 'Soupis tankování' : 'SYN-1002', $parsed->getText());
            if ($call === 2) return ['ok' => false, 'error' => 'Synthetic retryable failure'];
            $data = $this->data();
            $data['vendor_invoice_number'] = $call === 1 ? 'SYN-1001' : 'SYN-1002';
            return ['ok' => true, 'data' => $data];
        });
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $provider]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);

        $preview = $action($upload(['pdf_page_plan' => '1']), new Response());
        self::assertSame(200, $preview->getStatusCode());
        self::assertSame(['1-2', '3'], json_decode((string) $preview->getBody(), true)['ranges']);
        self::assertSame(0, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
        self::assertSame(422, $action($upload(body: ['pdf_page_ranges' => '["1","3"]']), new Response())->getStatusCode());

        $body = ['pdf_page_ranges' => '["1-2","3"]'];
        $this->db->pdo()->prepare('UPDATE supplier SET client_ai_extraction_monthly_limit = 0 WHERE id = ?')->execute([$this->sid]);
        self::assertSame(429, $action($upload(body: $body), new Response())->getStatusCode());
        self::assertNull($this->container->get(\MyInvoice\Repository\PurchaseInvoiceSubmissionRepository::class)
            ->findByHash($this->sid, hash('sha256', $bytes)));
        $this->db->pdo()->prepare('UPDATE supplier SET client_ai_extraction_monthly_limit = 100 WHERE id = ?')->execute([$this->sid]);
        $response = $action($upload(body: $body), new Response());
        self::assertSame(200, $response->getStatusCode());
        $parts = json_decode((string) $response->getBody(), true)['pdf_parts'];
        self::assertGreaterThan(0, $parts[0]['purchase_invoice_id']);
        self::assertArrayHasKey('error', $parts[1]);
        $second = $action($upload(body: $body), new Response());
        self::assertSame(200, $second->getStatusCode());
        $retried = json_decode((string) $second->getBody(), true)['pdf_parts'];
        self::assertTrue($retried[0]['duplicate']);
        self::assertSame($parts[0]['purchase_invoice_id'], $retried[0]['purchase_invoice_id']);
        self::assertNotSame($retried[0]['purchase_invoice_id'], $retried[1]['purchase_invoice_id']);
        foreach ($retried as $part) {
            $invoice = $this->invoice((int) $part['purchase_invoice_id']);
            self::assertNotSame(hash('sha256', $bytes), $invoice['source_hash']);
            self::assertSame('draft', $invoice['status']);
        }
        $archive = $this->container->get(\MyInvoice\Repository\PurchaseInvoiceSubmissionRepository::class)
            ->findByHash($this->sid, hash('sha256', $bytes));
        self::assertSame('pdf_split_manual', $archive['extraction_source']);
        self::assertSame('1-2,3', $archive['split_page_plan']);
        self::assertSame(409, $action($upload(body: ['pdf_page_ranges' => '["1","2-3"]']), new Response())->getStatusCode());
        self::assertSame(409, $action($upload(), new Response())->getStatusCode());
        self::assertSame(3, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
    }

    public function testClientUsesCompanyModelAndFailedAttemptConsumesQuota(): void
    {
        $this->configure();
        $this->db->pdo()->prepare('UPDATE supplier SET client_ai_extraction_monthly_limit = 1 WHERE id = ?')->execute([$this->sid]);
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->expects(self::once())->method('extractInvoice')->with($this->sid, self::anything(), null, LlmGatewayInterface::TENANT_ROLE_BUYER)
            ->willReturnCallback(function (): array {
                self::assertFalse($this->db->pdo()->inTransaction(), 'Žádný quota lock nesmí trvat přes síťové volání.');
                return ['ok' => false, 'error' => 'Synthetic extraction failure'];
            });
        $gateway->method('strongerModel')->willReturn(null);
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);
        $request = $this->request()->withQueryParams(['model' => 'invalid-client-override']);
        self::assertSame(422, $action($this->upload($request), new Response())->getStatusCode());
        $res = $action($this->upload($request), new Response());
        self::assertSame(429, $res->getStatusCode());
        $body = json_decode((string) $res->getBody(), true);
        self::assertSame('client_ai_extraction_limit_reached', $body['error']['code']);
        self::assertSame(1, $body['error']['client_ai_extraction_usage']['used']);
        self::assertSame(0, $body['error']['client_ai_extraction_usage']['remaining']);
        self::assertFalse($this->db->pdo()->inTransaction(), 'Quota nesmí držet transakci přes AI volání.');
    }

    public function testStaffModelOverrideRemainsValidatedAndDoesNotUseClientQuota(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET client_ai_extraction_monthly_limit = 0 WHERE id = ?')->execute([$this->sid]);
        $caps = $this->container->get(AiPdfExtractor::class)->capabilities($this->sid);
        $model = $caps->models[0];
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->method('capabilities')->willReturn($caps);
        $gateway->expects(self::once())->method('extractInvoice')->with($this->sid, self::anything(), $model, LlmGatewayInterface::TENANT_ROLE_BUYER)
            ->willReturn(['ok' => false, 'error' => 'Synthetic extraction failure']);
        $gateway->method('strongerModel')->willReturn(null);
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);
        $staff = $this->request(new EffectiveRole(104, 'Accountant', 'staff', true, (new PermissionCatalog())->legacyPreset('accountant')));
        self::assertSame(400, $action($this->upload($staff->withQueryParams(['model' => 'invalid-staff-model'])), new Response())->getStatusCode());
        self::assertSame(422, $action($this->upload($staff->withQueryParams(['model' => $model])), new Response())->getStatusCode());
        self::assertSame(0, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
    }

    public function testClientWeakExtractionCannotUpgradeCompanyDefaultModel(): void
    {
        $this->configure();
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->expects(self::once())->method('extractInvoice')->with($this->sid, self::anything(), null, LlmGatewayInterface::TENANT_ROLE_BUYER)
            ->willReturn(['ok' => true, 'model' => 'synthetic-default', 'data' => ['vendor' => ['ic' => '12345679']]]);
        $gateway->expects(self::never())->method('strongerModel');
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);
        $res = $action($this->upload($this->request()), new Response());
        self::assertSame(422, $res->getStatusCode());
        self::assertSame('ai_invalid', json_decode((string) $res->getBody(), true)['error']['source']);
        self::assertSame(1, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used']);
    }

    public function testClientAndLockedDomainCannotRouteAcrossCompanies(): void
    {
        self::assertFalse(ClientAiExtractionPolicy::canRouteAcrossSuppliers($this->request()));
        $staff = $this->request(new EffectiveRole(105, 'Staff', 'staff', true, ['purchase_invoices.extract' => 2]));
        self::assertTrue(ClientAiExtractionPolicy::canRouteAcrossSuppliers($staff));
        self::assertFalse(ClientAiExtractionPolicy::canRouteAcrossSuppliers($staff->withAttribute(
            TenantDomainMiddleware::ATTR_CONTEXT,
            new TenantDomainContext(TenantDomainContext::CUSTOM, 'portal.example.test', 'https://portal.example.test', supplierId: $this->sid, purpose: 'portal'),
        )));
    }

    public function testClientUploadCreatesReviewableDraftAndKeepsCurrentCompany(): void
    {
        $this->configure();
        $vendor = $this->client($this->sid, 'Synthetic AI vendor');
        $this->container->get(\MyInvoice\Repository\CardClearingSettingsRepository::class)->save($this->sid, ['enabled' => true], $this->userId);
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->expects(self::once())->method('extractInvoice')->with($this->sid, self::anything(), null, LlmGatewayInterface::TENANT_ROLE_BUYER)
            ->willReturn(['ok' => true, 'data' => $this->data(), 'model' => 'synthetic-model']);
        $gateway->method('strongerModel')->willReturn(null);
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);
        $res = $action($this->upload($this->request()), new Response());
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (int) json_decode((string) $res->getBody(), true)['purchase_invoice_id'];
        $duplicate = $action($this->upload($this->request()), new Response());
        self::assertSame(201, $duplicate->getStatusCode(), (string) $duplicate->getBody());
        self::assertSame('duplicate', json_decode((string) $duplicate->getBody(), true)['source']);
        self::assertSame(2, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used'], 'Duplicitní pokus také spotřebuje jednotku.');
        $row = $this->invoice($id);
        self::assertSame($this->sid, (int) $row['supplier_id']);
        self::assertSame('draft', $row['status']);
        self::assertNull($row['paid_at']);
        self::assertTrue((bool) $row['prices_include_vat']);
        self::assertSame($vendor, (int) $row['vendor_id']);
        $edit = $this->request()->withParsedBody(['note_above_items' => 'Synthetic client review completed']);
        $updated = ($this->container->get(\MyInvoice\Action\PurchaseInvoice\UpdatePurchaseInvoiceAction::class))($edit, new Response(), ['id' => (string) $id]);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
        self::assertSame('Synthetic client review completed', $this->invoice($id)['note_above_items']);
        $receive = $this->request()->withParsedBody(['target' => 'received']);
        $received = ($this->container->get(\MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction::class))($receive, new Response(), ['id' => (string) $id]);
        self::assertSame(200, $received->getStatusCode(), (string) $received->getBody());
        self::assertSame('received', $this->invoice($id)['status']);
    }

    #[DataProvider('structuredSources')]
    public function testStructuredDocumentsAlsoStayDraft(string $source): void
    {
        $this->configure();
        $this->client($this->sid, 'Synthetic AI vendor');
        $this->container->get(\MyInvoice\Repository\CardClearingSettingsRepository::class)->save($this->sid, ['enabled' => true], $this->userId);
        $xml = '<Invoice xmlns="http://isdoc.cz/namespace/2013"><DocumentType>1</DocumentType><ID>991001</ID>'
            . '<IssueDate>2026-09-01</IssueDate><TaxPointDate>2026-09-01</TaxPointDate><LocalCurrencyCode>CZK</LocalCurrencyCode>'
            . '<AccountingSupplierParty><Party><PartyName><Name>Synthetic AI vendor</Name></PartyName></Party></AccountingSupplierParty>'
            . '<AccountingCustomerParty><Party><PartyIdentification><ID>12345679</ID></PartyIdentification></Party></AccountingCustomerParty>'
            . '<InvoiceLines><InvoiceLine><Item><Description>Synthetic service</Description></Item>'
            . '<InvoicedQuantity unitCode="ks">1</InvoicedQuantity><UnitPrice>100</UnitPrice>'
            . '<ClassifiedTaxCategory><Percent>21</Percent></ClassifiedTaxCategory></InvoiceLine></InvoiceLines></Invoice>';
        if ($source === 'isdocx') {
            $path = tempnam(sys_get_temp_dir(), 'client-isdocx-');
            try {
                $zip = new \ZipArchive();
                self::assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
                $zip->addFromString('document.isdoc', $xml);
                $zip->addFromString('document.pdf', '%PDF-1.4 synthetic-readable-document');
                $zip->setCompressionName('document.pdf', \ZipArchive::CM_DEFLATE);
                $zip->close();
                $bytes = file_get_contents($path);
            } finally {
                unlink($path);
            }
        } else {
            $compressed = gzcompress($xml);
            $bytes = "%PDF-1.7\n1 0 obj\n<< /Type /Filespec /F (document.isdoc) /EF << /F 2 0 R >> >>\nendobj\n"
                . '2 0 obj << /Type /EmbeddedFile /Filter /FlateDecode /Length ' . strlen($compressed) . ">>\nstream\n"
                . $compressed . "\nendstream\nendobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        }
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->expects(self::never())->method('extractInvoice');
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);
        $stream = new Stream(fopen('php://temp', 'w+'));
        $stream->write($bytes);
        $stream->rewind();
        $req = $this->request()->withUploadedFiles(['pdf' => new UploadedFile($stream, $source === 'isdocx' ? 'document.isdocx' : 'document.pdf', 'application/octet-stream', $stream->getSize(), UPLOAD_ERR_OK)]);
        $res = $action($req, new Response());
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $body = json_decode((string) $res->getBody(), true);
        self::assertSame($source, $body['source']);
        self::assertSame(1, $this->container->get(ClientAiExtractionQuota::class)->usage($this->sid)['used'], 'ISDOC pokus se počítá stejně jako AI.');
        $invoice = $this->invoice((int) $body['purchase_invoice_id']);
        self::assertSame('draft', $invoice['status']);
        self::assertNull($invoice['paid_at']);
    }

    public static function structuredSources(): iterable
    {
        yield 'PDF with embedded ISDOC' => ['isdoc_embedded'];
        yield 'ISDOCX package' => ['isdocx'];
    }

    public static function buyerCases(): iterable
    {
        yield 'bez odběratele' => [[], null];
        yield 'odlišný zápis názvu' => [['company_name' => 'FIKTIVNI SPOLECNOST'], null];
        yield 'jiný název' => [['company_name' => 'Odlišná společnost s.r.o.'], 'odběratele'];
        yield 'DIČ bez předpony' => [['dic' => '12345679'], null];
        yield 'jiné DIČ' => [['dic' => 'CZ25596641'], 'DIČ'];
        yield 'prohozené strany' => [['ic' => '25596641', 'company_name' => 'Synthetic AI vendor'], 'prohodil', true];
        yield 'shodné IČO' => [['ic' => '12345679'], null];
        yield 'AI opsala údaje firmy' => [['ic' => '12345679'], 'odběratele', false, 'Odběratel: Odlišná společnost s.r.o.'];
        yield 'AI přehlédla jiné IČO' => [['ic' => '12345679'], 'odběratele', false, 'Odběratel IČO: 25596641'];
        yield 'jiný dodavatel je správně' => [['ic' => '12345679'], null, false, 'Dodavatel: Odlišná společnost s.r.o.'];
    }

    #[DataProvider('buyerCases')]
    public function testIdentityControlsAutomaticSettlement(array $buyer, ?string $warning, bool $swap = false, ?string $text = null): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET company_name = 'Fiktivní společnost s.r.o.', dic = 'CZ12345679' WHERE id = ?")
            ->execute([$this->sid]);
        $data = $this->data();
        $data['customer'] = $buyer;
        if ($swap) {
            $data['vendor'] = ['ic' => '12345679'];
        }
        $this->client($this->sid, 'Synthetic AI vendor');
        $this->container->get(\MyInvoice\Repository\CardClearingSettingsRepository::class)->save($this->sid, ['enabled' => true], $this->userId);
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->expects(self::once())->method('extractInvoice')->willReturn(['ok' => true, 'data' => $data]);
        $gateway->method('strongerModel')->willReturn(null);
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $bytes = '%PDF-1.4 synthetic-staff-document';
        if ($text !== null) {
            $pdf = new \Mpdf\Mpdf(['tempDir' => sys_get_temp_dir(), 'default_font' => 'dejavusans']);
            $pdf->WriteHTML($text);
            $bytes = $pdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        }
        $res = $extractor->extractAndCreate($this->sid, $this->userId, $bytes);
        self::assertTrue($res['ok'], json_encode($res));
        $invoice = $this->invoice((int) $res['purchase_invoice_id']);
        self::assertSame($warning === null ? 'paid' : 'draft', $invoice['status']);
        if ($warning !== null) {
            self::assertStringContainsString($warning, (string) $invoice['extraction_warning']);
        }
    }

    public function testForeignBuyerIsRejectedInsteadOfBeingHandedToAnotherCompany(): void
    {
        $this->configure();
        $other = $this->createSupplier();
        $this->db->pdo()->prepare("UPDATE supplier SET ic = '87654321' WHERE id = ?")->execute([$other]);
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $data = $this->data();
        $data['customer'] = ['ic' => '87654321'];
        $gateway->expects(self::once())->method('extractInvoice')->willReturn(['ok' => true, 'data' => $data]);
        $gateway->method('strongerModel')->willReturn(null);
        $extractor = $this->rebuild($this->container->get(AiPdfExtractor::class), ['anthropic' => $gateway]);
        $action = $this->rebuild($this->container->get(AiExtractPdfAction::class), ['extractor' => $extractor]);
        $res = $action($this->upload($this->request()), new Response());
        self::assertSame(422, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('wrong_tenant', json_decode((string) $res->getBody(), true)['error']['source'] ?? null);
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM purchase_invoices WHERE supplier_id IN (' . $this->sid . ',' . $other . ')')->fetchColumn());
    }

    private function request(?EffectiveRole $role = null): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/admin/imports/ai-extract-pdf')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'client'])
            ->withAttribute('auth.effective_role', $role ?? new EffectiveRole(100, 'Client', 'client', true, (new PermissionCatalog())->legacyPreset('client')))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->sid);
    }

    private function enable(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET client_ai_extraction_enabled = 1 WHERE id = ?')->execute([$this->sid]);
    }

    private function configure(): void
    {
        $this->enable();
        $this->db->pdo()->prepare('UPDATE supplier SET gemini_api_key_enc = ? WHERE id = ?')->execute([
            $this->container->get(SecretEncryption::class)->encrypt('synthetic-fixture-key'), $this->sid,
        ]);
    }

    private function upload(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ServerRequestInterface
    {
        $stream = new Stream(fopen('php://temp', 'w+'));
        $stream->write('%PDF-1.4 synthetic-client-document');
        $stream->rewind();
        return $request->withUploadedFiles(['pdf' => new UploadedFile($stream, 'synthetic.pdf', 'application/pdf', $stream->getSize(), UPLOAD_ERR_OK)]);
    }

    /** @return array<string,mixed> */
    private function data(): array
    {
        return [
            'vendor' => ['company_name' => 'Synthetic AI vendor'], 'customer' => ['ic' => '12345679'],
            'document_kind' => 'receipt', 'vendor_invoice_number' => 'SYNTHETIC-CLIENT-1',
            'currency' => 'CZK', 'issue_date' => '2026-09-01', 'tax_date' => '2026-09-01', 'due_date' => '2026-09-01',
            'already_paid' => true, 'payment' => ['method' => 'card', 'method_confidence' => 1], 'card_last4' => '4242',
            'items' => [['description' => 'Synthetic service', 'quantity' => 1, 'unit_price_without_vat' => 121, 'vat_rate' => 21]],
            'total_without_vat' => 100, 'total_with_vat' => 121, 'unit_prices_include_vat' => true,
        ];
    }

    private function invoice(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM purchase_invoices WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /** Reuse real dependencies, replacing only the AI gateway with a deterministic fake. */
    private function rebuild(object $service, array $replace): object
    {
        $reflection = new \ReflectionClass($service);
        $args = [];
        foreach ($reflection->getConstructor()->getParameters() as $parameter) {
            $name = $parameter->getName();
            $args[] = array_key_exists($name, $replace) ? $replace[$name] : $reflection->getProperty($name)->getValue($service);
        }
        return $reflection->newInstanceArgs($args);
    }
}
