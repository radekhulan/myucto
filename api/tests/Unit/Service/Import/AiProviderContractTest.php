<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Ai\OllamaEndpointGuard;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Import\AiModelCatalog;
use MyInvoice\Service\Import\AnthropicClient;
use MyInvoice\Service\Import\AzureOpenAiClient;
use MyInvoice\Service\Import\GeminiClient;
use MyInvoice\Service\Import\InvoiceExtractionPrompt;
use MyInvoice\Service\Import\LlmGatewayRouter;
use MyInvoice\Service\Import\LlmProviderCapabilities;
use MyInvoice\Service\Import\LlmProviderRegistry;
use MyInvoice\Service\Import\OllamaClient;
use MyInvoice\Service\Import\OpenAiClient;
use MyInvoice\Service\Import\PdfIsdocExtractor;
use MyInvoice\Service\Import\PdfPageRasterizer;
use MyInvoice\Service\Import\PdfTotalExtractor;
use MyInvoice\Service\Import\ResidencyPolicy;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * F7 §11.1 — golden-schema kontraktní test čtyř providerů + ResidencyPolicy
 * (fail-closed pro všechny 4 vč. strongerModel/testConnection) + per-provider
 * validateKey + inkrement čítače přesně 1× (žádné dvojí počítání).
 */
#[AllowMockObjectsWithoutExpectations]
final class AiProviderContractTest extends TestCase
{
    /**
     * Reprezentativní extrahovaná faktura — IDENTICKÁ napříč providery.
     * Vrací se v JSON-round-trip kanonické podobě (celá čísla bez desetinné části
     * se přes JSON dekódují jako int) — to je přesně ten normalizovaný tvar, který
     * všechny 4 klienty vyprodukují.
     */
    private function goldenData(): array
    {
        return (array) json_decode((string) json_encode([
            'vendor'   => ['company_name' => 'ACME s.r.o.', 'ic' => '12345678', 'dic' => 'CZ12345678', 'is_vat_payer' => true],
            'customer' => ['company_name' => 'Vzorová firma s.r.o.', 'ic' => '12345679', 'dic' => 'CZ12345679'],
            'payment'  => ['bank_account' => '2900123456/2010', 'iban' => null, 'variable_symbol' => '2026001'],
            'vendor_invoice_number' => '2026001',
            'document_kind' => 'invoice',
            'issue_date'    => '2026-01-15',
            'tax_date'      => '2026-01-15',
            'due_date'      => '2026-01-29',
            'currency'      => 'CZK',
            'items'         => [
                ['description' => 'Konzultace', 'quantity' => 2, 'unit' => 'h', 'unit_price_without_vat' => 1000.0, 'line_total_without_vat' => 2000.0, 'vat_rate' => 21.0],
            ],
            'unit_prices_include_vat' => false,
            'total_without_vat'       => 2000.0,
            'total_with_vat'          => 2420.0,
            'vat_recap'               => [['rate' => 21.0, 'base' => 2000.0, 'vat' => 420.0]],
            'already_paid'            => false,
            'supply_nature'           => 'services',
        ]), true);
    }

    // ── Golden-schema kontrakt: všechny 4 dekódují na IDENTICKÝ tvar ──────────

    public function testGoldenSchema_allFourProvidersDecodeIdentically(): void
    {
        $golden = $this->goldenData();
        $text   = (string) json_encode($golden, JSON_UNESCAPED_UNICODE);

        // Provider-nativní raw HTTP obálky se STEJNÝM vnitřním JSON textem.
        $anthropicBody = ['content' => [['type' => 'text', 'text' => $text]], 'model' => 'claude-haiku-4-5'];
        // OpenAI/Azure sdílejí chat-completions obálku; přidáme markdown fences,
        // ať se ověří i strip-normalizace.
        $openaiBody = ['choices' => [['message' => ['content' => "```json\n" . $text . "\n```"]]], 'model' => 'gpt-4o-mini'];
        $azureBody  = ['choices' => [['message' => ['content' => $text]]], 'model' => 'gpt-4o'];
        $geminiBody = ['candidates' => [['content' => ['parts' => [['text' => $text]]]]]];

        $decAnthropic = InvoiceExtractionPrompt::decodeJsonText((string) $anthropicBody['content'][0]['text']);
        $decOpenai    = InvoiceExtractionPrompt::decodeJsonText((string) AzureOpenAiClient::extractText($openaiBody));
        $decAzure     = InvoiceExtractionPrompt::decodeJsonText((string) AzureOpenAiClient::extractText($azureBody));
        $decGemini    = InvoiceExtractionPrompt::decodeJsonText((string) GeminiClient::extractText($geminiBody));

        self::assertSame($golden, $decAnthropic, 'Anthropic decode');
        self::assertSame($golden, $decOpenai, 'OpenAI decode (fenced)');
        self::assertSame($golden, $decAzure, 'Azure decode');
        self::assertSame($golden, $decGemini, 'Gemini decode');

        // A všechny čtyři jsou navzájem identické — golden-schema kontrakt splněn.
        self::assertSame($decAnthropic, $decOpenai);
        self::assertSame($decAnthropic, $decAzure);
        self::assertSame($decAnthropic, $decGemini);
        // Kontraktní podmnožina explicitně.
        foreach (['vendor', 'customer', 'items', 'vat_recap', 'document_kind'] as $k) {
            self::assertSame($golden[$k], $decGemini[$k], "kontraktní klíč $k musí být identický");
        }
    }

    // ── ResidencyPolicy: EU-required → us = konflikt pro všechny 4 providery ──

    public function testResidencyPolicy_blocksEuRequiredToUs_allProviders(): void
    {
        $policy = new ResidencyPolicy();
        foreach (['anthropic', 'azure_openai', 'openai', 'gemini', 'ollama'] as $provider) {
            // us + eu-required → výjimka.
            try {
                $policy->assertAllowed($provider, 'us', true);
                self::fail("očekáván residency conflict pro $provider/us");
            } catch (\MyInvoice\Service\Import\ResidencyViolationException) {
                self::assertTrue(true);
            }
            // eu + eu-required → prochází.
            $policy->assertAllowed($provider, 'eu', true);
            // us + NEvyžadováno → prochází.
            $policy->assertAllowed($provider, 'us', false);
        }
    }

    /** Reálný region pochází z capabilities() — single source of truth (§13.2). */
    public function testCapabilities_dataRegionSourceOfTruth(): void
    {
        self::assertSame('us', LlmProviderCapabilities::anthropic('us')->dataRegion);
        self::assertSame('us', LlmProviderCapabilities::gemini(null)->dataRegion);
        self::assertSame('eu', LlmProviderCapabilities::openai('https://eu.api.openai.com', null)->dataRegion);
        self::assertSame('us', LlmProviderCapabilities::openai(null, null)->dataRegion);
        // Azure (security audit MEDIUM): rezidence jen pro OVĚŘENÝ Azure host (allowlist).
        // Standardní Azure OpenAI endpoint region v hostname nenese → rezidence z deklarace.
        self::assertSame('eu', LlmProviderCapabilities::azureOpenai('https://myres.openai.azure.com', 'dep', 'eu')->dataRegion);
        self::assertSame('us', LlmProviderCapabilities::azureOpenai('https://myres.openai.azure.com', 'dep', 'us')->dataRegion);
        // Hostname s EU region-tokenem (na Azure hostu) → 'eu' i při deklaraci 'us'.
        self::assertSame('eu', LlmProviderCapabilities::azureOpenai('https://westeurope.cognitiveservices.azure.com', 'dep', 'us')->dataRegion);
        // NeAzure / crafted host → fail-closed 'us' i s deklarací 'eu' (spoof blokován).
        self::assertSame('us', LlmProviderCapabilities::azureOpenai('https://custom.example.com', 'dep', 'eu')->dataRegion);
        self::assertSame('us', LlmProviderCapabilities::azureOpenai('https://x-swedencentral.attacker.tld', 'dep', 'eu')->dataRegion);
        // M2: OpenAI base_url exact-host — spoofed/foreign host NIKDY 'eu' (žádný substring match).
        self::assertSame('us', LlmProviderCapabilities::openai('https://eu.api.openai.com.attacker.tld', null)->dataRegion);
        self::assertSame('us', LlmProviderCapabilities::openai('https://api.openai.com', null)->dataRegion);
        self::assertSame('us', LlmProviderCapabilities::openai('https://evil.tld/eu.api.openai.com', null)->dataRegion);
    }

    /**
     * Router-level fail-closed: EU-required tenant s us-resolving providerem NIKDY
     * neprojde na extrakci / testConnection / strongerModel (§3.5).
     */
    public function testRouter_euRequiredBlocksAllDelegatedMethods_allProviders(): void
    {
        foreach (['anthropic', 'azure_openai', 'openai', 'gemini', 'ollama'] as $provider) {
            $router = $this->makeRouter($provider, true, 'eu');
            // extrakce — všechny 4 metody vrací residency_conflict (žádný HTTP call).
            self::assertSame(['ok' => false, 'error' => 'residency_conflict'], $router->extractInvoice(1, '%PDF-1.4 x'), "$provider extractInvoice");
            self::assertSame(['ok' => false, 'error' => 'residency_conflict'], $router->extractFuelTransactions(1, '%PDF-1.4 x'), "$provider extractFuel");
            self::assertSame(['ok' => false, 'error' => 'residency_conflict'], $router->extractPdfTotal(1, '%PDF-1.4 x'), "$provider extractTotal");
            self::assertSame(['ok' => false, 'error' => 'residency_conflict'], $router->extractPaymentAccount(1, '%PDF-1.4 x'), "$provider extractPayment");
            // testConnection také konflikt.
            self::assertSame(['ok' => false, 'error' => 'residency_conflict'], $router->testConnection(1), "$provider testConnection");
            // strongerModel fail-closed → null (žádný upgrade na us endpoint).
            self::assertNull($router->strongerModel(1, 'claude-haiku-4-5'), "$provider strongerModel");
        }
    }

    // ── Per-provider validateKey ─────────────────────────────────────────────

    public function testValidateKey_perProvider(): void
    {
        self::assertNull(LlmProviderCapabilities::anthropic()->validateKey('sk-ant-' . str_repeat('a', 40)));
        self::assertNotNull(LlmProviderCapabilities::anthropic()->validateKey('nope'));

        self::assertNull(LlmProviderCapabilities::openai(null, null)->validateKey('sk-' . str_repeat('a', 40)));
        self::assertNotNull(LlmProviderCapabilities::openai(null, null)->validateKey('AIza' . str_repeat('a', 40)));

        self::assertNull(LlmProviderCapabilities::gemini(null)->validateKey('AIza' . str_repeat('a', 35)));
        self::assertNull(LlmProviderCapabilities::gemini(null)->validateKey('AQ.' . str_repeat('a', 40)));
        self::assertNotNull(LlmProviderCapabilities::gemini(null)->validateKey('sk-short'));
        self::assertNotNull(LlmProviderCapabilities::gemini(null)->validateKey('AQ.' . str_repeat('a', 20) . ' '));

        self::assertNull(LlmProviderCapabilities::azureOpenai('https://x.openai.azure.com', 'dep', 'eu')->validateKey('some-azure-key'));
        self::assertNotNull(LlmProviderCapabilities::azureOpenai('https://x', 'dep', 'eu')->validateKey(''));
    }

    public function testGeminiInvoiceRequest_requiresCompleteSharedSchema(): void
    {
        $golden = $this->goldenData();
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode([
                'candidates' => [['content' => ['parts' => [[
                    'text' => (string) json_encode($golden, JSON_UNESCAPED_UNICODE),
                ]]]]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'gemini_api_key_enc')) {
                $stmt->method('fetch')->willReturn([
                    'gemini_api_key_enc' => 'ENC',
                    'gemini_default_model' => 'gemini-4-hydrogen',
                ]);
            } elseif (str_contains($sql, 'company_name')) {
                $stmt->method('fetch')->willReturn(false);
            } else {
                $stmt->method('fetch')->willReturn([]);
            }
            return $stmt;
        });
        $conn = $this->createMock(Connection::class);
        $conn->method('pdo')->willReturn($pdo);

        $crypto = $this->createMock(SecretEncryption::class);
        $crypto->method('decrypt')->willReturn('AQ.' . str_repeat('a', 40));

        $result = (new GeminiClient($conn, $crypto, new NullLogger(), $http))
            ->extractInvoice(1, "%PDF-1.4\nfake");

        self::assertTrue($result['ok']);
        self::assertCount(1, $history);
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertIsArray($payload);
        $schema = $payload['generationConfig']['responseSchema'];
        self::assertSame(array_keys($schema['properties']), $schema['required']);
        self::assertSame(
            array_keys($schema['properties']['items']['items']['properties']),
            $schema['properties']['items']['items']['required'],
        );
        self::assertArrayHasKey('corrected_invoice_number', $schema['properties']);
        self::assertArrayHasKey('expense_kind', $schema['properties']['items']['items']['properties']);
        self::assertSame(16384, $payload['generationConfig']['maxOutputTokens']);
        self::assertSame('low', $payload['generationConfig']['thinkingConfig']['thinkingLevel']);
        self::assertStringContainsString(
            '/models/gemini-4-hydrogen:generateContent',
            (string) $history[0]['request']->getUri(),
        );
    }

    public function testGeminiCapabilities_useCurrentStableDefault(): void
    {
        $caps = LlmProviderCapabilities::gemini(null);

        self::assertSame(LlmProviderCapabilities::GEMINI_DEFAULT_MODEL, $caps->defaultModel);
        self::assertContains(LlmProviderCapabilities::GEMINI_DEFAULT_MODEL, $caps->models);
        // Modely, které provider už novým účtům nevydá (404), do whitelistu nepatří.
        self::assertNotContains('gemini-2.0-flash', $caps->models);
        self::assertNotContains('gemini-2.5-flash', $caps->models);
        // Neznámý / vyřazený uložený model spadne zpět na aktuální default.
        self::assertSame(
            LlmProviderCapabilities::GEMINI_DEFAULT_MODEL,
            LlmProviderCapabilities::gemini('gemini-3-flash')->defaultModel,
        );
        self::assertSame(
            LlmProviderCapabilities::GEMINI_DEFAULT_MODEL,
            LlmProviderCapabilities::gemini('gemini-2.5-flash')->defaultModel,
        );
    }

    /**
     * Žebříček eskalace anthropic je haiku → sonnet → opus → fable. Fable je VRCHOL,
     * ne levný tier — dřívější token heuristika ho posílala zpátky na sonnet.
     * Test jde celý řetěz krok po kroku a hlídá, že končí a nezacyklí se.
     */
    public function testStrongerModel_anthropicLadderEndsAtFable(): void
    {
        $caps = LlmProviderCapabilities::anthropic();

        self::assertSame('claude-sonnet-5-5', $caps->strongerModel('claude-haiku-4-5'));
        self::assertSame('claude-opus-5-5', $caps->strongerModel('claude-sonnet-5'));
        self::assertSame('claude-opus-5-5', $caps->strongerModel('claude-sonnet-4-6'));
        self::assertSame('claude-fable-5-2', $caps->strongerModel('claude-opus-5'));
        self::assertSame('claude-fable-5-2', $caps->strongerModel('claude-opus-4-7'));
        // Vrchol žebříčku — dál už není kam.
        self::assertNull($caps->strongerModel('claude-fable-5-2'));
        self::assertNull($caps->strongerModel(null));

        // Celý řetěz z defaultu doběhne na vrchol a nezacyklí se.
        $seen  = [];
        $model = LlmProviderCapabilities::ANTHROPIC_DEFAULT_MODEL;
        while ($model !== null) {
            self::assertNotContains($model, $seen, 'eskalace se zacyklila');
            self::assertContains($model, $caps->models);
            $seen[] = $model;
            $model  = $caps->strongerModel($model);
        }
        self::assertSame(
            ['claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-2'],
            $seen,
        );
    }

    /**
     * Escalace „slabý model → silnější" musí přežít každý bump whitelistu — když
     * extrakce neprojde, router na tomhle stojí. Cíl musí být jiný model, který je
     * zároveň ve whitelistu, a model na vrcholu žebříčku už neeskaluje.
     */
    public function testStrongerModel_escalationChainSurvivesWhitelistBumps(): void
    {
        $openai = LlmProviderCapabilities::openai(null, null);
        self::assertSame('gpt-6-luna', $openai->strongerModel('gpt-5.4-nano'));
        foreach (['gpt-5.4-mini', 'gpt-6-luna', 'gpt-6.1-terra'] as $weak) {
            $up = $openai->strongerModel($weak);
            self::assertNotNull($up, "openai $weak neeskaluje");
            self::assertContains($up, $openai->models);
            self::assertStringNotContainsString('mini', $up);
            self::assertStringNotContainsString('nano', $up);
        }
        self::assertSame('gpt-6.2-sol', $openai->strongerModel('gpt-6-luna'));
        self::assertSame('gpt-6.2-astra', $openai->strongerModel('gpt-6.2-sol'));
        self::assertNull($openai->strongerModel('gpt-6.2-astra'));

        $gemini = LlmProviderCapabilities::gemini(null);
        // flash-lite nesmí spadnout do tieru flash — jinak by eskaloval sám na sebe.
        self::assertSame('gemini-3.8-flash', $gemini->strongerModel('gemini-3.5-flash-lite'));
        foreach (['gemini-3.6-flash', 'gemini-4-hydrogen'] as $weak) {
            $up = $gemini->strongerModel($weak);
            self::assertNotNull($up, "gemini $weak neeskaluje");
            self::assertContains($up, $gemini->models);
            self::assertSame('gemini-4-carbon', $up);
        }
        self::assertNull($gemini->strongerModel('gemini-4-carbon'));
        self::assertNotNull($gemini->strongerModel(LlmProviderCapabilities::GEMINI_DEFAULT_MODEL));

        // Model mimo žebříček providera neeskaluje (fail-closed, žádný náhodný upgrade).
        self::assertNull($gemini->strongerModel('gemini-nesmysl-x'));
    }

    public function testOpenAiModelDiscoveryReturnsOnlyPdfModelFamiliesFromProject(): void
    {
        $ids = ['gpt-4.1-mini', 'gpt-6.2-sol', 'gpt-6.2-sol', 'gpt-6.2-sol-2026-11-12',
            'gpt-6.2-astra', 'gpt-5.5-pro', 'gpt-5.4-pro', 'gpt-5.2-pro', 'gpt-5.4-pro-2026-03-05',
            'gpt-5-mini', 'gpt-5.4-codex',
            'gpt-4o-realtime-preview', 'gpt-image-1', 'gpt-audio', 'gpt-oss-120b', 'gpt-5.5-cyber',
            'gpt-5.5-chat-latest', 'chat-latest', 'text-embedding-3-small', 'omni-moderation-latest', 'whisper-1'];
        $body = ['data' => array_map(static fn (string $id) => ['id' => $id], $ids)];
        $sent = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], (string) json_encode($body))]));
        $handler->push(Middleware::history($sent));
        $client = new OpenAiClient(
            $this->createStub(Connection::class),
            $this->createStub(SecretEncryption::class),
            new NullLogger(),
            new Client(['handler' => $handler]),
        );

        $models = $client->listModels('sk-test-fixture', 'https://eu.api.openai.com/');
        self::assertSame([
            'models' => ['gpt-6.2-sol', 'gpt-6.2-astra', 'gpt-6.2-sol-2026-11-12', 'gpt-5-mini', 'gpt-4.1-mini'],
            'error' => null,
        ], $models);
        self::assertCount(1, $sent);
        $request = $sent[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://eu.api.openai.com/v1/models', (string) $request->getUri());
        self::assertSame('Bearer sk-test-fixture', $request->getHeaderLine('Authorization'));
        self::assertSame('', (string) $request->getBody());
    }

    public function testSavedOpenAiModelIsAvailableInExtractionWithoutDiscovery(): void
    {
        $snapshot = 'gpt-6.2-sol-2026-11-12';
        $caps = LlmProviderCapabilities::openai(null, $snapshot);
        self::assertSame($snapshot, $caps->defaultModel);
        self::assertContains($snapshot, $caps->models);
        self::assertNotContains($snapshot, LlmProviderCapabilities::openai(null, null)->models);
        self::assertSame('gpt-6.2-sol', $caps->strongerModel('gpt-5.4-mini'));
    }

    public function testSavedOpenAiProModelFallsBackToAChatModel(): void
    {
        $caps = LlmProviderCapabilities::openai(null, 'gpt-5.5-pro');
        self::assertSame(LlmProviderCapabilities::OPENAI_DEFAULT_MODEL, $caps->defaultModel);
        self::assertNotContains('gpt-5.5-pro', $caps->models);
        self::assertNotContains('gpt-5.4-pro', $caps->models);
        self::assertNotContains('gpt-5.2-pro', $caps->models);
    }

    public function testEmptyModelUsesTheProviderDefault(): void
    {
        foreach ([null, ''] as $model) {
            $openai = LlmProviderCapabilities::openai(null, $model);
            self::assertSame('gpt-6-luna', $openai->defaultModel);
            self::assertTrue(LlmProviderCapabilities::isOpenaiPdfModel($openai->defaultModel));
            self::assertSame('claude-sonnet-5-5', LlmProviderCapabilities::anthropic(defaultModel: $model)->defaultModel);
            self::assertSame('gemini-3.5-flash-lite', LlmProviderCapabilities::gemini($model)->defaultModel);
        }
    }

    public function testRetiredModelsAreReplacedWithoutMovingToAMoreExpensiveTier(): void
    {
        foreach ([
            ['anthropic', 'claude-3-5-haiku-20241022', 'claude-haiku-5-5'],
            ['anthropic', 'claude-sonnet-4-20250514', 'claude-sonnet-5-5'],
            ['anthropic', 'claude-opus-4-1-20250805', 'claude-opus-5-5'],
            ['openai', 'gpt-4-turbo-preview', 'gpt-6-luna'],
            ['openai', 'o1-pro', 'gpt-6-luna'],
            ['openai', 'o4-mini', 'gpt-6-luna'],
            ['openai', 'gpt-5.3-codex', 'gpt-6-luna'],
            ['openai', 'gpt-5.2-chat-latest', 'gpt-6-luna'],
            ['gemini', 'gemini-3.1-flash-lite-preview', 'gemini-3.5-flash-lite'],
            ['gemini', 'gemini-3.7-flash', 'gemini-3.5-flash-lite'],
            ['gemini', 'gemini-2.5-pro-preview-06-05', 'gemini-3.5-flash-lite'],
            ['gemini', 'gemini-2.5-flash-preview-05-20', 'gemini-3.5-flash-lite'],
        ] as [$provider, $model, $replacement]) {
            self::assertSame($replacement, LlmProviderCapabilities::resolveModel($provider, $model, '2026-11-26'), $model);
        }

        self::assertSame('gpt-4o-mini', LlmProviderCapabilities::resolveModel('openai', 'gpt-4o-mini'));
        self::assertSame('gemini-2.5-flash-lite', LlmProviderCapabilities::resolveModel('gemini', 'gemini-2.5-flash-lite'));
        self::assertSame('gpt-4-turbo', LlmProviderCapabilities::resolveModel('azure_openai', 'gpt-4-turbo'));
        self::assertSame('o4-mini', LlmProviderCapabilities::resolveModel('ollama', 'o4-mini'));
    }

    public function testUnknownSavedModelsArePreserved(): void
    {
        self::assertSame('gpt-test', LlmProviderCapabilities::openai(null, 'gpt-test')->defaultModel);
        self::assertSame('gemini-unknown-legacy', LlmProviderCapabilities::gemini('gemini-unknown-legacy')->defaultModel);
    }

    public function testScheduledRetirementsApplyFromThePublishedUtcDate(): void
    {
        $claude = 'claude-sonnet-4-5-20250929';
        self::assertTrue(LlmProviderCapabilities::isAnthropicPdfModel($claude, '2026-11-29'));
        self::assertSame($claude, LlmProviderCapabilities::resolveModel('anthropic', $claude, '2026-11-29'));
        self::assertFalse(LlmProviderCapabilities::isAnthropicPdfModel($claude, '2026-11-30'));
        self::assertSame('claude-sonnet-5-5', LlmProviderCapabilities::resolveModel('anthropic', $claude, '2026-11-30'));

        $gemini = 'gemini-3.1-flash-lite';
        self::assertTrue(LlmProviderCapabilities::isGeminiPdfModel($gemini, '2027-05-06'));
        self::assertSame($gemini, LlmProviderCapabilities::resolveModel('gemini', $gemini, '2027-05-06'));
        self::assertFalse(LlmProviderCapabilities::isGeminiPdfModel($gemini, '2027-05-07'));
        self::assertSame('gemini-3.5-flash-lite', LlmProviderCapabilities::resolveModel('gemini', $gemini, '2027-05-07'));
    }

    public function testOpenAiModelDiscoveryStopsAtRedirect(): void
    {
        $sent = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'https://example.test/v1/models']),
        ]));
        $handler->push(Middleware::history($sent));
        $client = new OpenAiClient(
            $this->createStub(Connection::class),
            $this->createStub(SecretEncryption::class),
            new NullLogger(),
            new Client(['handler' => $handler]),
        );

        self::assertSame(AiModelCatalog::UNAVAILABLE, $client->listModels('sk-test-fixture', 'https://example.test')['error']);
        self::assertSame([], $sent);
        self::assertSame(AiModelCatalog::UNAVAILABLE, $client->listModels('sk-test-fixture', '')['error']);
        self::assertCount(1, $sent);
        self::assertSame('https://api.openai.com/v1/models', (string) $sent[0]['request']->getUri());
    }

    /**
     * Volba rychle/přesně se překládá na provider-nativní knob a hlavně se NEPOSÍLÁ
     * modelům, které ho neumí — tam je to tvrdá 400, ne degradace. Matice ověřena
     * živě proti API (private/scripts/probe_llm_effort.php).
     */
    public function testEffortPayload_onlyForModelsThatSupportIt(): void
    {
        $anthropic = LlmProviderCapabilities::anthropic();
        // haiku effort parametr nezná.
        self::assertSame([], $anthropic->effortPayload('claude-haiku-4-5', LlmProviderCapabilities::EFFORT_ACCURATE));
        self::assertSame(
            ['output_config' => ['effort' => 'high']],
            $anthropic->effortPayload('claude-sonnet-5', LlmProviderCapabilities::EFFORT_ACCURATE),
        );
        self::assertSame(
            ['output_config' => ['effort' => 'low']],
            $anthropic->effortPayload('claude-opus-4-7', LlmProviderCapabilities::EFFORT_FAST),
        );

        $openai = LlmProviderCapabilities::openai(null, null);
        foreach (['gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna', 'gpt-5.6-sol'] as $model) {
            self::assertSame(
                ['reasoning_effort' => 'high'],
                $openai->effortPayload($model, LlmProviderCapabilities::EFFORT_ACCURATE),
            );
        }
        self::assertSame(
            ['reasoning_effort' => 'low'],
            $openai->effortPayload('gpt-5.4-mini', LlmProviderCapabilities::EFFORT_FAST),
        );
        self::assertSame(['reasoning_effort' => 'low'], $openai->effortPayload('o3-mini', LlmProviderCapabilities::EFFORT_FAST));
        // gpt-4.x hlásí „Unrecognized request argument" — nesmí ho dostat.
        foreach (['gpt-4.1', 'gpt-4.1-mini', 'gpt-4o', 'gpt-4o-mini'] as $legacy) {
            self::assertSame([], $openai->effortPayload($legacy, LlmProviderCapabilities::EFFORT_ACCURATE), $legacy);
        }

        $gemini = LlmProviderCapabilities::gemini(null);
        self::assertSame(
            ['thinkingConfig' => ['thinkingLevel' => 'high']],
            $gemini->effortPayload('gemini-4-hydrogen', LlmProviderCapabilities::EFFORT_ACCURATE),
        );
        // gemini-2.5 zná jen starší thinkingBudget.
        self::assertSame(
            ['thinkingConfig' => ['thinkingBudget' => 8192]],
            $gemini->effortPayload('gemini-2.5-flash-lite', LlmProviderCapabilities::EFFORT_ACCURATE),
        );
        // Azure deployment může nést cokoliv → fail-safe mlčíme.
        self::assertSame([], LlmProviderCapabilities::azureOpenai('https://x.openai.azure.com', 'gpt-5')
            ->effortPayload('gpt-5', LlmProviderCapabilities::EFFORT_ACCURATE));
    }

    public function testOllamaCapabilities(): void
    {
        $local = LlmProviderCapabilities::ollama('vision-model:7b', 'eu');
        self::assertSame('ollama', $local->id);
        self::assertSame(['vision-model:7b'], $local->models);
        self::assertSame('vision-model:7b', $local->defaultModel);
        self::assertSame('eu', $local->dataRegion);
        self::assertSame('Lokální (Ollama)', $local->residencyLabel);
        self::assertNull($local->strongerModel('vision-model:7b'), 'Ollama nemá žebříček eskalace');

        $remote = LlmProviderCapabilities::ollama(null, 'cokoliv');
        self::assertSame([], $remote->models);
        self::assertSame('', $remote->defaultModel);
        self::assertSame('us', $remote->dataRegion, 'neznámý region = fail-closed us');
        self::assertSame('Vzdálená (Ollama)', $remote->residencyLabel);
    }

    public function testOllamaEffortAndKey(): void
    {
        $caps = LlmProviderCapabilities::ollama('vision-model:7b', 'eu');
        self::assertSame(['think' => false], $caps->effortPayload('vision-model:7b', LlmProviderCapabilities::EFFORT_FAST));
        self::assertSame(['think' => true], $caps->effortPayload('vision-model:7b', LlmProviderCapabilities::EFFORT_ACCURATE));
        self::assertSame([], $caps->effortPayload('vision-model:7b', LlmProviderCapabilities::EFFORT_DEFAULT));

        self::assertNull($caps->validateKey('tok-' . str_repeat('a', 30)));
        self::assertNotNull($caps->validateKey('má mezeru'));
        self::assertNotNull($caps->validateKey(str_repeat('a', 513)));
    }

    /**
     * `default` znamená „chovej se jako před zavedením volby" — žádnému providerovi
     * se nesmí poslat nic navíc. Totéž pro nesmyslnou hodnotu (fail-safe).
     */
    public function testEffortPayload_defaultSendsNothingAnywhere(): void
    {
        $all = [
            LlmProviderCapabilities::anthropic(),
            LlmProviderCapabilities::openai(null, null),
            LlmProviderCapabilities::gemini(null),
            LlmProviderCapabilities::azureOpenai('https://x.openai.azure.com', 'dep'),
        ];
        foreach ($all as $caps) {
            foreach (['claude-sonnet-5', 'gpt-5.6-sol', 'gemini-3.7-flash', 'dep'] as $model) {
                self::assertSame([], $caps->effortPayload($model, LlmProviderCapabilities::EFFORT_DEFAULT), "$caps->id/$model default");
                self::assertSame([], $caps->effortPayload($model, 'nesmysl'), "$caps->id/$model nesmysl");
            }
        }
    }

    /**
     * Poznámky účtárny jdou do promptu jako DATA v oddělené sekci, ne jako pravidla,
     * a jsou useknuté na strop — jinak by šlo prompt utopit nebo přebít schéma.
     */
    public function testTenantNotes_isolatedSectionAndCapped(): void
    {
        self::assertSame('', InvoiceExtractionPrompt::tenantNotes(null));
        self::assertSame('', InvoiceExtractionPrompt::tenantNotes('   '));
        self::assertSame('', InvoiceExtractionPrompt::tenantNotes(123));

        $block = InvoiceExtractionPrompt::tenantNotes('ACME píše VS do pole Reference.');
        self::assertStringContainsString('ACME píše VS do pole Reference.', $block);
        // Sekce musí sama říct, že nepřebíjí pravidla výše.
        self::assertStringContainsString('NE pravidla', $block);
        self::assertStringContainsString('platí pravidla výše', $block);

        // Vyplň znakem, který hlavička sekce sama neobsahuje, jinak by se počítala i ona.
        $long = str_repeat('ü', InvoiceExtractionPrompt::TENANT_NOTES_MAX + 500);
        $capped = InvoiceExtractionPrompt::tenantNotes($long);
        self::assertSame(
            InvoiceExtractionPrompt::TENANT_NOTES_MAX,
            mb_substr_count($capped, 'ü'),
            'poznámky se musí useknout na strop',
        );
    }

    /**
     * Allowlist v credentials akci a whitelist v capabilities nesmí dřív nezaležely
     * na sobě divergovat — dnes oba čtou týž zdroj pravdy.
     */
    public function testAnthropicAllowlist_isSingleSourceOfTruth(): void
    {
        self::assertSame(
            LlmProviderCapabilities::ANTHROPIC_MODELS,
            LlmProviderCapabilities::anthropic()->models,
        );
        self::assertContains(
            LlmProviderCapabilities::ANTHROPIC_DEFAULT_MODEL,
            LlmProviderCapabilities::ANTHROPIC_MODELS,
        );
        self::assertContains(
            LlmProviderCapabilities::OPENAI_DEFAULT_MODEL,
            LlmProviderCapabilities::OPENAI_MODELS,
        );
        self::assertContains(
            LlmProviderCapabilities::GEMINI_DEFAULT_MODEL,
            LlmProviderCapabilities::GEMINI_MODELS,
        );
    }

    // ── Inkrement čítače přesně 1× (per-client counter model, žádné dvojí) ────

    public function testExtractionCounter_incrementsExactlyOnce(): void
    {
        $golden = $this->goldenData();
        $text   = (string) json_encode($golden, JSON_UNESCAPED_UNICODE);

        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode([
                'choices' => [['message' => ['content' => $text]]],
                'model'   => 'gpt-4o-mini',
                'usage'   => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        $updateCount = 0;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$updateCount) {
            $s = $this->createMock(PDOStatement::class);
            if (str_contains($sql, 'extractions_count')) {
                $s->method('execute')->willReturnCallback(function () use (&$updateCount) { $updateCount++; return true; });
            } else {
                $s->method('execute')->willReturn(true);
            }
            if (str_contains($sql, 'openai_api_key_enc')) {
                $s->method('fetch')->willReturn(['openai_api_key_enc' => 'ENC', 'openai_default_model' => 'gpt-6.2-sol', 'openai_base_url' => null]);
            } elseif (str_contains($sql, 'company_name')) {
                $s->method('fetch')->willReturn(false); // tenantContext → prázdný blok
            } else {
                $s->method('fetch')->willReturn([]);
            }
            return $s;
        });
        $conn = $this->createMock(Connection::class);
        $conn->method('pdo')->willReturn($pdo);

        $crypto = $this->createMock(SecretEncryption::class);
        $crypto->method('decrypt')->willReturn('sk-' . str_repeat('a', 40));

        $client = new OpenAiClient($conn, $crypto, new NullLogger(), $http);
        $result = $client->extractInvoice(1, "%PDF-1.4\nfake");

        self::assertTrue($result['ok'], 'extrakce má uspět');
        self::assertSame($golden, $result['data'], 'data normalizovaná dle golden schema');
        self::assertSame(1, $updateCount, 'čítač se smí inkrementovat právě jednou (žádné dvojí počítání)');
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('gpt-6.2-sol', $payload['model']);
        self::assertSame(16384, $payload['max_completion_tokens']);
        self::assertArrayNotHasKey('max_tokens', $payload);
        self::assertTrue($payload['response_format']['json_schema']['strict']);
    }

    public function testAzureInvoiceRequest_usesCurrentCompletionTokenParameter(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode([
                'choices' => [['message' => ['content' => (string) json_encode($this->goldenData())]]],
                'model'   => 'gpt-5',
                'usage'   => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'azure_openai_api_key_enc')) {
                $stmt->method('fetch')->willReturn([
                    'azure_openai_api_key_enc' => 'ENC',
                    'azure_openai_endpoint' => 'https://example.openai.azure.com',
                    'azure_openai_deployment' => 'gpt-5',
                    'azure_openai_api_version' => '2024-10-21',
                ]);
            } elseif (str_contains($sql, 'company_name')) {
                $stmt->method('fetch')->willReturn(false);
            } else {
                $stmt->method('fetch')->willReturn([]);
            }
            return $stmt;
        });
        $conn = $this->createMock(Connection::class);
        $conn->method('pdo')->willReturn($pdo);

        $crypto = $this->createMock(SecretEncryption::class);
        $crypto->method('decrypt')->willReturn('synthetic-azure-key');

        $result = (new AzureOpenAiClient($conn, $crypto, new NullLogger(), $http))
            ->extractInvoice(1, "%PDF-1.4\nfake");

        self::assertTrue($result['ok']);
        self::assertCount(1, $history);
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame(16384, $payload['max_completion_tokens']);
        self::assertArrayNotHasKey('max_tokens', $payload);
        self::assertTrue($payload['response_format']['json_schema']['strict']);
    }

    /**
     * Faktura se 40+ položkami potřebuje přes 8k výstupních tokenů. Se starým
     * stropem 4096 se JSON usekl a uživatel viděl jen „Claude vrátil invalid JSON".
     */
    public function testAnthropicInvoiceRequest_hasSameOutputLimitAsOtherProviders(): void
    {
        [$client, $history] = $this->anthropicClient([
            'content'     => [['type' => 'text', 'text' => (string) json_encode($this->goldenData())]],
            'model'       => 'claude-haiku-4-5',
            'stop_reason' => 'end_turn',
        ]);

        $result = $client->extractInvoice(1, "%PDF-1.4\nfake");

        self::assertTrue($result['ok']);
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame(16384, $payload['max_tokens']);
    }

    public function testClaude56ModelsAreOptionalAndReadSplitTextBlocks(): void
    {
        foreach (['claude-sonnet-5-6', 'claude-opus-5-6'] as $model) {
            self::assertContains($model, LlmProviderCapabilities::anthropic()->models);
            self::assertSame($model, LlmProviderCapabilities::resolveModel('anthropic', $model));
            [$client, $history] = $this->anthropicClient([
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'ignored'],
                    ['type' => 'text', 'text' => '{"total_with_vat":15'],
                    ['type' => 'tool_use', 'text' => 'ignored'],
                    ['type' => 'text', 'text' => '02.5}'],
                ],
                'stop_reason' => 'end_turn',
            ]);
            $result = $client->extractPdfTotal(1, '%PDF-1.4', $model);
            self::assertSame(1502.5, $result['total'] ?? null);
            $payload = json_decode((string) $history[0]['request']->getBody(), true);
            self::assertSame($model, $payload['model']);
            self::assertSame(4000, $payload['max_tokens']);
            self::assertSame('low', $payload['output_config']['effort']);
        }
    }

    public function testClaudeFuelStatementAndLegacyAccountExtraction(): void
    {
        [$client, $history] = $this->anthropicClient(['content' => [
            ['type' => 'text', 'text' => '{"transactions":[{"litres":13}],"bank_account":"123'],
            ['type' => 'text', 'text' => '456/0100"}'],
        ]]);
        $fuel = $client->extractFuelTransactions(1, '%PDF-1.4', 'claude-sonnet-5-6');
        self::assertSame([['litres' => 13]], $fuel['transactions'] ?? null);
        self::assertSame(16384, json_decode((string) $history[0]['request']->getBody(), true)['max_tokens']);
        $account = $client->extractPaymentAccount(1, '%PDF-1.4', 'claude-haiku-4-5-20251001');
        self::assertSame('123456/0100', $account['bank_account'] ?? null);
        $legacy = json_decode((string) $history[1]['request']->getBody(), true);
        self::assertSame(200, $legacy['max_tokens']);
        self::assertArrayNotHasKey('output_config', $legacy);
    }

    public function testClaudeNeverAcceptsTruncatedOrRefusedExtractionEvenWithValidJson(): void
    {
        foreach (['max_tokens' => 'limit', 'refusal' => 'odmítl'] as $stop => $message) {
            foreach (['extractInvoice', 'extractFuelTransactions', 'extractPaymentAccount', 'extractPdfTotal'] as $method) {
                [$client] = $this->anthropicClient([
                    'content' => [['type' => 'text', 'text' => '{"transactions":[],"total_with_vat":20}']],
                    'stop_reason' => $stop,
                ]);
                $result = $client->$method(1, '%PDF-1.4', 'claude-sonnet-5-6');
                self::assertFalse($result['ok'], $method);
                self::assertStringContainsString($message, $result['error']);
            }
        }
    }

    public function testAnthropicInvoice_truncatedOutputReportsLimitInsteadOfInvalidJson(): void
    {
        [$client] = $this->anthropicClient([
            'content'     => [['type' => 'text', 'text' => "{\n  \"vendor\": {\n    \"company_name\": \"ACME s.r.o.\",\n"]],
            'model'       => 'claude-haiku-4-5',
            'stop_reason' => 'max_tokens',
        ]);

        $result = $client->extractInvoice(1, "%PDF-1.4\nfake");

        self::assertFalse($result['ok']);
        self::assertStringContainsString('nestihl vrátit celý doklad', $result['error']);
    }

    /**
     * Klíč bez přiřazeného workspace Anthropic odmítne bez hlavičky anthropic-workspace-id.
     * S uloženým ID ji nese každý požadavek, bez něj se hlavičky nemění.
     */
    public function testAnthropicRequests_sendWorkspaceHeaderOnlyWhenConfigured(): void
    {
        $body = [
            'content'     => [['type' => 'text', 'text' => (string) json_encode($this->goldenData())]],
            'model'       => 'claude-haiku-4-5',
            'stop_reason' => 'end_turn',
        ];

        [$client, $history] = $this->anthropicClient($body, 'wrkspc_01AbC-x_9');
        self::assertTrue($client->extractInvoice(1, "%PDF-1.4\nfake")['ok']);
        self::assertTrue($client->testConnection(1)['ok']);
        self::assertCount(2, $history);
        foreach ($history as $entry) {
            self::assertSame('wrkspc_01AbC-x_9', $entry['request']->getHeaderLine('anthropic-workspace-id'));
        }

        [$client, $history] = $this->anthropicClient($body);
        self::assertTrue($client->extractInvoice(1, "%PDF-1.4\nfake")['ok']);
        self::assertTrue($client->testConnection(1)['ok']);
        foreach ($history as $entry) {
            self::assertFalse($entry['request']->hasHeader('anthropic-workspace-id'));
            self::assertSame('2023-06-01', $entry['request']->getHeaderLine('anthropic-version'));
        }
        self::assertSame(
            ['x-api-key' => 'k', 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'],
            AnthropicClient::requestHeaders('k', null),
        );
        self::assertSame(AnthropicClient::requestHeaders('k', null), AnthropicClient::requestHeaders('k', ''));
    }

    public function testAnthropicWorkspaceId_validation(): void
    {
        self::assertNull(AnthropicClient::workspaceIdError(''));
        self::assertNull(AnthropicClient::workspaceIdError('wrkspc_01ABCdef-ghi'));
        self::assertNull(AnthropicClient::workspaceIdError(str_repeat('a', 128)));
        self::assertNotNull(AnthropicClient::workspaceIdError(str_repeat('a', 129)));
        self::assertNotNull(AnthropicClient::workspaceIdError('wrkspc 01'));
        self::assertNotNull(AnthropicClient::workspaceIdError("wrkspc_01\r\nX-Injected: 1"));
        self::assertNotNull(AnthropicClient::workspaceIdError('wrkspc_01;drop'));
        self::assertNotNull(AnthropicClient::workspaceIdError('wrkspč'));
    }

    // ── Harness ──────────────────────────────────────────────────────────────

    /** @return array{0: AnthropicClient, 1: \ArrayObject<int, array<string, mixed>>} */
    private function anthropicClient(array $responseBody, ?string $workspaceId = null): array
    {
        $history = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], (string) json_encode($responseBody)),
            new Response(200, [], (string) json_encode($responseBody)),
        ]));
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack, 'http_errors' => false]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($workspaceId) {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'anthropic_api_key_enc')) {
                $stmt->method('fetch')->willReturn([
                    'anthropic_api_key_enc' => 'ENC', 'anthropic_default_model' => 'claude-haiku-4-5', 'anthropic_workspace_id' => $workspaceId,
                ]);
            } else {
                $stmt->method('fetch')->willReturn(false);
            }
            return $stmt;
        });
        $conn = $this->createMock(Connection::class);
        $conn->method('pdo')->willReturn($pdo);

        $crypto = $this->createMock(SecretEncryption::class);
        $crypto->method('decrypt')->willReturn('sk-ant-' . str_repeat('a', 40));

        return [new AnthropicClient($conn, $crypto, new NullLogger(), $http), $history];
    }

    private function makeRouter(string $provider, bool $euRequired, string $declaredRegion): LlmGatewayRouter
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('query')->willReturnCallback(function () {
            $s = $this->createMock(PDOStatement::class);
            $s->method('fetchColumn')->willReturn(1); // information_schema: sloupce existují
            return $s;
        });
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($provider, $declaredRegion, $euRequired) {
            $s = $this->createMock(PDOStatement::class);
            $s->method('execute')->willReturn(true);
            if (str_contains($sql, 'ai_eu_residency_required')) {
                $s->method('fetch')->willReturn([
                    'ai_provider'              => $provider,
                    'ai_data_region'           => $declaredRegion,
                    'ai_eu_residency_required' => $euRequired ? 1 : 0,
                ]);
            } else {
                // capabilities SELECTy — vrať us-resolving konfiguraci (žádný EU endpoint/base_url).
                $s->method('fetch')->willReturn(['ai_data_region' => 'us']);
            }
            return $s;
        });
        $conn = $this->createMock(Connection::class);
        $conn->method('pdo')->willReturn($pdo);
        $crypto = $this->createMock(SecretEncryption::class);
        $logger = new NullLogger();

        $registry = new LlmProviderRegistry(
            new AnthropicClient($conn, $crypto, $logger),
            new AzureOpenAiClient($conn, $crypto, $logger),
            new OpenAiClient($conn, $crypto, $logger),
            new GeminiClient($conn, $crypto, $logger),
            new OllamaClient($conn, $crypto, $logger, new OllamaEndpointGuard(static fn (): array => [], ''),
                new PdfPageRasterizer($logger, false, ''), new PdfTotalExtractor(new PdfIsdocExtractor())),
        );

        return new LlmGatewayRouter($conn, $registry, new ResidencyPolicy(), $logger);
    }
}
